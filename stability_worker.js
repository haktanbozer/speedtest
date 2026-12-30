/*
  LibreSpeed - Modernized Stability Test Worker
  Monotonic high-resolution ping, jitter & packet loss sampler
*/

let testState = -1; // -1=idle, 0=starting, 1=running, 4=finished, 5=aborted
let currentPing = 0;
let avgPing = 0;
let minPing = -1;
let maxPing = 0;
let jitter = 0;
let jitterSum = 0;
let jitterCount = 0;
let packetLoss = 0;
let elapsed = 0;
let progress = 0;

let pingData = [];
let lastReportedIndex = 0;
let totalSamples = 0;
let failedSamples = 0;
let pingSum = 0;

let settings = {
  url_ping: "backend/empty.php",
  url_ping_external: "",
  duration: 60,
  ping_interval: 200,
  ping_timeout: 5000,
  ping_allowPerformanceApi: true,
  mpot: false
};

let xhr = null;
let extAbortController = null;
let startTime = 0;
let prevInstspd = 0;
let aborted = false;

function nowMs() {
  return typeof performance !== "undefined" && performance.now
    ? performance.now()
    : Date.now();
}

function url_sep(url) {
  return url.indexOf("?") !== -1 ? "&" : "?";
}

// Resource Timing keeps only 250 entries by default and then silently stops recording, so read the entry
// of this exact request and empty the buffer; otherwise later pings would reuse a stale measurement.
function refineWithResourceTiming(req, measuredMs) {
  let result = measuredMs;
  try {
    const entries = performance.getEntriesByName(req.responseURL);
    if (entries.length > 0) {
      const p = entries[entries.length - 1];
      let d = p.responseStart - p.requestStart;
      if (d <= 0) d = p.duration;
      if (d > 0 && d < measuredMs) result = d;
    }
    performance.clearResourceTimings();
  } catch (e) {}
  return result;
}

self.addEventListener("message", function (e) {
  if (typeof e.data !== "string") return;
  const spaceIdx = e.data.indexOf(" ");
  const cmd = spaceIdx === -1 ? e.data : e.data.substring(0, spaceIdx);

  if (cmd === "status") {
    const newData = pingData.slice(lastReportedIndex);
    lastReportedIndex = pingData.length;
    postMessage(
      JSON.stringify({
        testState: testState,
        currentPing: currentPing,
        avgPing: avgPing,
        minPing: minPing,
        maxPing: maxPing,
        jitter: jitter,
        packetLoss: packetLoss,
        elapsed: elapsed,
        duration: settings.duration,
        progress: progress,
        pingData: newData,
        totalSamples: totalSamples,
        failedSamples: failedSamples
      })
    );
    return;
  }

  if (cmd === "start" && testState === -1) {
    testState = 0;
    try {
      const ss = spaceIdx === -1 ? "" : e.data.substring(spaceIdx + 1).trim();
      const s = ss ? JSON.parse(ss) : {};
      for (const key in s) {
        if (Object.prototype.hasOwnProperty.call(s, key) && typeof settings[key] !== "undefined") {
          settings[key] = s[key];
        }
      }
    } catch (err) {
      console.warn("Error parsing stability worker settings");
    }
    aborted = false;
    startTime = nowMs();
    testState = 1;
    doPing();
    return;
  }

  if (cmd === "abort") {
    if (testState >= 4) return;
    aborted = true;
    testState = 5;
    if (xhr) {
      try {
        xhr.onload = null;
        xhr.onerror = null;
        xhr.ontimeout = null;
        xhr.abort();
      } catch (err) {}
      xhr = null;
    }
    if (extAbortController) {
      try {
        extAbortController.abort();
      } catch (err) {}
      extAbortController = null;
    }
  }
});

function recordPing(instspd) {
  if (instspd < 0.2) instspd = prevInstspd > 0 ? prevInstspd : 0.5;

  totalSamples++;
  currentPing = instspd;
  pingSum += instspd;
  const okCount = Math.max(1, totalSamples - failedSamples);
  avgPing = parseFloat((pingSum / okCount).toFixed(2));

  if (minPing === -1 || instspd < minPing) minPing = instspd;
  if (instspd > maxPing) maxPing = instspd;

  if (okCount > 1 && prevInstspd > 0) {
    // Mean difference between consecutive pings, the same measure as in the speed test
    jitterSum += Math.abs(instspd - prevInstspd);
    jitterCount++;
    jitter = jitterSum / jitterCount;
  }
  prevInstspd = instspd;

  packetLoss = totalSamples > 0 ? parseFloat(((failedSamples / totalSamples) * 100).toFixed(2)) : 0;
  elapsed = (nowMs() - startTime) / 1000;
  pingData.push({ t: elapsed, ping: parseFloat(instspd.toFixed(2)), lost: false });
}

function recordLoss() {
  totalSamples++;
  failedSamples++;
  packetLoss = parseFloat(((failedSamples / totalSamples) * 100).toFixed(2));
  elapsed = (nowMs() - startTime) / 1000;
  pingData.push({ t: elapsed, ping: 0, lost: true });
}

function schedulePing(rtt) {
  const delay = Math.max(0, settings.ping_interval - rtt);
  if (delay > 0) {
    setTimeout(doPing, delay);
  } else {
    doPing();
  }
}

function doPing() {
  if (aborted || testState >= 4) return;

  elapsed = (nowMs() - startTime) / 1000;
  progress = Math.min(1, elapsed / settings.duration);
  if (elapsed >= settings.duration) {
    testState = 4;
    progress = 1;
    return;
  }

  if (settings.url_ping_external) {
    doPingExternal();
    return;
  }

  const prevT = nowMs();
  const req = new XMLHttpRequest();
  xhr = req;
  req.timeout = settings.ping_timeout;
  req.onload = function () {
    if (aborted || testState >= 4) return;
    if (req.status < 200 || req.status >= 300) {
      recordLoss();
      schedulePing(0);
      return;
    }
    let instspd = nowMs() - prevT;
    if (settings.ping_allowPerformanceApi) instspd = refineWithResourceTiming(req, instspd);
    recordPing(instspd);
    schedulePing(instspd);
  };
  req.onerror = req.ontimeout = function () {
    if (aborted || testState >= 4) return;
    recordLoss();
    schedulePing(0);
  };
  req.open(
    "GET",
    settings.url_ping + url_sep(settings.url_ping) + (settings.mpot ? "cors=true&" : "") + "r=" + Math.random(),
    true
  );
  req.send();
}

function doPingExternal() {
  const prevT = nowMs();
  const remainingMs = Math.max(50, settings.duration * 1000 - (prevT - startTime));
  const timeoutMs = Math.min(settings.ping_timeout, remainingMs);
  const url =
    settings.url_ping_external + url_sep(settings.url_ping_external) + "r=" + Math.random();

  let timeoutId = null;
  extAbortController = typeof AbortController !== "undefined" ? new AbortController() : null;
  const fetchOptions = { mode: "no-cors", cache: "no-store" };
  if (extAbortController) fetchOptions.signal = extAbortController.signal;

  const timeoutPromise = new Promise(function (_, reject) {
    timeoutId = setTimeout(function () {
      if (extAbortController) extAbortController.abort();
      reject(new Error("timeout"));
    }, timeoutMs);
  });

  Promise.race([fetch(url, fetchOptions), timeoutPromise])
    .then(function () {
      if (timeoutId) clearTimeout(timeoutId);
      if (aborted || testState >= 4) return;
      const instspd = nowMs() - prevT;
      recordPing(instspd);
      schedulePing(instspd);
    })
    .catch(function () {
      if (timeoutId) clearTimeout(timeoutId);
      if (aborted || testState >= 4) return;
      recordLoss();
      schedulePing(0);
    });
}
