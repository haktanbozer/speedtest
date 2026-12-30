/*
  LibreSpeed - Modernized Web Worker
  Based on LibreSpeed by Federico Dossena (GNU LGPLv3 License)
*/

let testState = -1; // -1=not started, 0=starting, 1=download, 2=ping+jitter, 3=upload, 4=finished, 5=aborted
let dlStatus = "";
let ulStatus = "";
let pingStatus = "";
let jitterStatus = "";
let clientIp = "";
let dlProgress = 0;
let ulProgress = 0;
let pingProgress = 0;
let testId = null;
let abortPending = false;

let log = "";

function nowMs() {
  return typeof performance !== "undefined" && performance.now
    ? performance.now()
    : Date.now();
}

function tlog(s) {
  if (settings.telemetry_level >= 2) {
    log += Date.now() + ": " + s + "\n";
  }
}
function tverb(s) {
  if (settings.telemetry_level >= 3) {
    log += Date.now() + ": " + s + "\n";
  }
}
function twarn(s) {
  if (settings.telemetry_level >= 2) {
    log += Date.now() + " WARN: " + s + "\n";
  }
  console.warn(s);
}

let settings = {
  mpot: false,
  test_order: "IP_D_U",
  time_ul_max: 15,
  time_dl_max: 15,
  time_auto: true,
  time_ulGraceTime: 3,
  time_dlGraceTime: 1.5,
  count_ping: 30,
  time_ping_max: 5, // seconds; slow connections stop earlier, but never below 10 pings
  url_dl: "backend/garbage.php",
  url_ul: "backend/empty.php",
  url_ping: "backend/empty.php",
  url_getIp: "backend/getIP.php",
  getIp_ispInfo: true,
  getIp_ispInfo_distance: "km",
  getIp_lang: "tr",
  xhr_dlMultistream: 6,
  xhr_ulMultistream: 3,
  xhr_multistreamDelay: 300,
  xhr_ignoreErrors: 1,
  xhr_dlUseBlob: false,
  xhr_ul_blob_megabytes: 20,
  garbagePhp_chunkSize: 100,
  enable_quirks: true,
  ping_allowPerformanceApi: true,
  overheadCompensationFactor: 1.06,
  useMebibits: false,
  telemetry_level: 0,
  url_telemetry: "results/telemetry.php",
  telemetry_extra: "",
  forceIE11Workaround: false
};

let xhr = null;
let interval = null;
let test_pointer = 0;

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

function isOk(req) {
  return req.status >= 200 && req.status < 300;
}

function fillRandomBuffer(byteLength) {
  const buf = new Uint8Array(byteLength);
  if (typeof crypto !== "undefined" && crypto.getRandomValues) {
    const maxChunk = 65536;
    for (let offset = 0; offset < byteLength; offset += maxChunk) {
      const len = Math.min(maxChunk, byteLength - offset);
      crypto.getRandomValues(buf.subarray(offset, offset + len));
    }
    return buf.buffer;
  }
  const view = new Uint32Array(buf.buffer);
  const maxInt = 0xffffffff;
  for (let i = 0; i < view.length; i++) {
    view[i] = (Math.random() * maxInt) >>> 0;
  }
  return buf.buffer;
}

self.addEventListener("message", function (e) {
  if (typeof e.data !== "string") return;
  const spaceIdx = e.data.indexOf(" ");
  const cmd = spaceIdx === -1 ? e.data : e.data.substring(0, spaceIdx);

  if (cmd === "status") {
    postMessage(
      JSON.stringify({
        testState: testState,
        dlStatus: dlStatus,
        ulStatus: ulStatus,
        pingStatus: pingStatus,
        clientIp: clientIp,
        jitterStatus: jitterStatus,
        dlProgress: dlProgress,
        ulProgress: ulProgress,
        pingProgress: pingProgress,
        testId: testId,
        abortPending: abortPending,
        trafficLimited: trafficLimited
      })
    );
    return;
  }

  if (cmd === "start" && testState === -1) {
    testState = 0;
    try {
      let s = {};
      try {
        const ss = spaceIdx === -1 ? "" : e.data.substring(spaceIdx + 1).trim();
        if (ss) s = JSON.parse(ss);
      } catch (err) {
        twarn("Error parsing custom settings JSON");
      }

      for (const key in s) {
        if (Object.prototype.hasOwnProperty.call(s, key)) {
          if (typeof settings[key] !== "undefined") settings[key] = s[key];
          else twarn("Unknown setting ignored: " + key);
        }
      }

      const ua = navigator.userAgent || "";
      if (settings.enable_quirks) {
        if (/Firefox\/(\d+\.\d+)/i.test(ua)) {
          if (typeof s.ping_allowPerformanceApi === "undefined") {
            settings.ping_allowPerformanceApi = false;
          }
        }
        if (/Edge\/(\d+\.\d+)/i.test(ua)) {
          if (typeof s.xhr_dlMultistream === "undefined") {
            settings.xhr_dlMultistream = 3;
          }
          if (typeof s.forceIE11Workaround === "undefined") {
            settings.forceIE11Workaround = true;
          }
        }
        if (/PlayStation 4\/(\d+\.\d+)/i.test(ua)) {
          if (typeof s.forceIE11Workaround === "undefined") {
            settings.forceIE11Workaround = true;
          }
        }
        if (/(?:Chrome|CriOS)\/(\d+)/i.test(ua) && !!self.fetch) {
          if (typeof s.xhr_dlMultistream === "undefined") {
            settings.xhr_dlMultistream = 5;
          }
        }
        // Safari, and every browser on iPhones, gets stuck for seconds while it collects large responses. The
        // measurement stops meanwhile and fast connections look slow.
        if (/AppleWebKit/i.test(ua) && !/Chrome|Chromium/i.test(ua)) {
          if (typeof s.garbagePhp_chunkSize === "undefined") {
            settings.garbagePhp_chunkSize = 10;
          }
        }
        if (/Android|iPhone|iPad|iPod/i.test(ua)) {
          if (typeof s.xhr_ul_blob_megabytes === "undefined") {
            settings.xhr_ul_blob_megabytes = 4;
          }
          // Every stream keeps its chunk in memory, which phones have little of
          if (typeof s.garbagePhp_chunkSize === "undefined" && settings.garbagePhp_chunkSize > 25) {
            settings.garbagePhp_chunkSize = 25;
          }
        }
      }

      if (typeof s.telemetry_level !== "undefined") {
        if (typeof s.telemetry_level === "number") {
          settings.telemetry_level = s.telemetry_level;
        } else {
          settings.telemetry_level =
            s.telemetry_level === "basic"
              ? 1
              : s.telemetry_level === "full"
              ? 2
              : s.telemetry_level === "debug"
              ? 3
              : 0;
        }
      }

      settings.test_order = String(settings.test_order || "IP_D_U").toUpperCase();
    } catch (err) {
      twarn("Warning applying custom settings: " + err);
    }

    tverb(JSON.stringify(settings));
    test_pointer = 0;
    let iRun = false;
    let dRun = false;
    let uRun = false;
    let pRun = false;

    const runNextTest = function () {
      if (testState === 5 || abortPending) return;
      if (test_pointer >= settings.test_order.length) {
        if (settings.telemetry_level > 0) {
          sendTelemetry(function (id) {
            testState = 4;
            if (id !== null) testId = id;
          });
        } else {
          testState = 4;
        }
        return;
      }
      switch (settings.test_order.charAt(test_pointer)) {
        case "I":
          test_pointer++;
          if (iRun) {
            runNextTest();
            return;
          }
          iRun = true;
          getIp(runNextTest);
          break;
        case "D":
          test_pointer++;
          if (dRun) {
            runNextTest();
            return;
          }
          dRun = true;
          testState = 1;
          dlTest(runNextTest);
          break;
        case "U":
          test_pointer++;
          if (uRun) {
            runNextTest();
            return;
          }
          uRun = true;
          testState = 3;
          ulTest(runNextTest);
          break;
        case "P":
          test_pointer++;
          if (pRun) {
            runNextTest();
            return;
          }
          pRun = true;
          testState = 2;
          pingTest(runNextTest);
          break;
        case "_":
          test_pointer++;
          setTimeout(runNextTest, 600);
          break;
        default:
          test_pointer++;
          runNextTest();
      }
    };
    runNextTest();
    return;
  }

  if (cmd === "abort") {
    if (testState >= 4 || abortPending) return;
    tlog("manually aborted");
    clearRequests();
    if (interval) {
      clearInterval(interval);
      interval = null;
    }
    abortPending = settings.telemetry_level > 1;
    dlStatus = "";
    ulStatus = "";
    pingStatus = "";
    jitterStatus = "";
    clientIp = "";
    dlProgress = 0;
    ulProgress = 0;
    pingProgress = 0;
    const completeAbort = function () {
      abortPending = false;
      testState = 5;
    };
    if (abortPending) sendTelemetry(completeAbort);
    else completeAbort();
  }
});

function clearRequests() {
  tverb("stopping pending XHRs");
  if (!xhr) return;
  if (Array.isArray(xhr)) {
    for (let i = 0; i < xhr.length; i++) {
      if (!xhr[i]) continue;
      try {
        xhr[i].onprogress = null;
        xhr[i].onload = null;
        xhr[i].onerror = null;
        xhr[i].ontimeout = null;
      } catch (e) {}
      try {
        if (xhr[i].upload) {
          xhr[i].upload.onprogress = null;
          xhr[i].upload.onload = null;
          xhr[i].upload.onerror = null;
        }
      } catch (e) {}
      try {
        xhr[i].abort();
      } catch (e) {}
      delete xhr[i];
    }
  } else {
    try {
      xhr.onload = null;
      xhr.onerror = null;
      xhr.abort();
    } catch (e) {}
  }
  xhr = null;
}

let ipCalled = false;
let ispInfo = "";
function getIp(done) {
  tverb("getIp");
  if (ipCalled) {
    done();
    return;
  }
  ipCalled = true;
  const startT = nowMs();
  const req = new XMLHttpRequest();
  xhr = [req];
  req.timeout = 5000;
  req.onload = function () {
    if (!isOk(req)) {
      req.onerror();
      return;
    }
    tlog("IP: " + req.responseText + ", took " + Math.round(nowMs() - startT) + "ms");
    try {
      const data = JSON.parse(req.responseText);
      clientIp = data.processedString || "";
      ispInfo = data.rawIspInfo || "";
    } catch (e) {
      clientIp = req.responseText || "";
      ispInfo = "";
    }
    done();
  };
  req.onerror = req.ontimeout = function () {
    tlog("getIp failed, took " + Math.round(nowMs() - startT) + "ms");
    done();
  };
  const query =
    (settings.mpot ? "cors=true&" : "") +
    "lang=" + encodeURIComponent(settings.getIp_lang || "tr") + "&" +
    (settings.getIp_ispInfo
      ? "isp=true&" +
        (settings.getIp_ispInfo_distance
          ? "distance=" + encodeURIComponent(settings.getIp_ispInfo_distance) + "&"
          : "")
      : "") +
    "r=" + Math.random();
  req.open("GET", settings.url_getIp + url_sep(settings.url_getIp) + query, true);
  req.send();
}

let dlCalled = false;
let trafficLimited = false; // the server refused a transfer because its traffic limit is reached
function dlTest(done) {
  tverb("dlTest");
  if (dlCalled) return;
  dlCalled = true;
  let totLoaded = 0.0;
  let startT = nowMs();
  let bonusT = 0;
  let graceTimeDone = false;
  let failed = false;
  const streams = [];
  xhr = streams;

  const testStream = function (i, delay) {
    setTimeout(function () {
      // clearRequests() replaces xhr, so a retry that was already scheduled must not revive a finished phase
      if (testState !== 1 || xhr !== streams) return;
      tverb("dl stream started " + i + " delay " + delay);
      let prevLoaded = 0;
      const x = new XMLHttpRequest();
      xhr[i] = x;
      x.onprogress = function (event) {
        if (testState !== 1) {
          try {
            x.abort();
          } catch (e) {}
          return;
        }
        if (!isOk(x)) return; // an error page is not test data
        const loadDiff = event.loaded <= 0 ? 0 : event.loaded - prevLoaded;
        if (isNaN(loadDiff) || !isFinite(loadDiff) || loadDiff < 0) return;
        totLoaded += loadDiff;
        prevLoaded = event.loaded;
      };
      x.onload = function () {
        if (!isOk(x)) {
          if (x.status === 429) trafficLimited = failed = true;
          x.onerror();
          return;
        }
        tverb("dl stream finished " + i);
        try {
          x.abort();
        } catch (e) {}
        if (testState === 1) testStream(i, 0);
      };
      x.onerror = function () {
        tverb("dl stream failed " + i);
        if (settings.xhr_ignoreErrors === 0) failed = true;
        try {
          x.abort();
        } catch (e) {}
        delete xhr[i];
        if (settings.xhr_ignoreErrors === 1 && testState === 1 && !trafficLimited) testStream(i, 100);
      };
      try {
        x.responseType = settings.xhr_dlUseBlob ? "blob" : "arraybuffer";
      } catch (e) {}
      const url =
        settings.url_dl +
        url_sep(settings.url_dl) +
        (settings.mpot ? "cors=true&" : "") +
        "r=" + Math.random() +
        "&ckSize=" + encodeURIComponent(settings.garbagePhp_chunkSize);
      x.open("GET", url, true);
      x.send();
    }, 1 + delay);
  };

  for (let i = 0; i < settings.xhr_dlMultistream; i++) {
    testStream(i, settings.xhr_multistreamDelay * i);
  }

  interval = setInterval(function () {
    const t = nowMs() - startT;
    if (graceTimeDone) {
      dlProgress = Math.min(1, (t + bonusT) / (settings.time_dl_max * 1000));
    }
    if (t < 200) return;
    if (!graceTimeDone) {
      if (t > 1000 * settings.time_dlGraceTime) {
        if (totLoaded > 0) {
          startT = nowMs();
          bonusT = 0;
          totLoaded = 0.0;
        }
        graceTimeDone = true;
      }
    } else {
      const speed = totLoaded / (t / 1000.0);
      if (settings.time_auto) {
        const bonus = (5.0 * speed) / 100000;
        bonusT += bonus > 400 ? 400 : bonus;
      }
      const divisor = settings.useMebibits ? 1048576 : 1000000;
      dlStatus = ((speed * 8 * settings.overheadCompensationFactor) / divisor).toFixed(2);
      if ((t + bonusT) / 1000.0 > settings.time_dl_max || failed) {
        if (failed || totLoaded === 0 || isNaN(Number(dlStatus))) dlStatus = "Fail";
        clearRequests();
        clearInterval(interval);
        interval = null;
        dlProgress = 1;
        tlog("dlTest: " + dlStatus + ", took " + Math.round(nowMs() - startT) + "ms");
        done();
      }
    }
  }, 200);
}

let ulCalled = false;
function ulTest(done) {
  tverb("ulTest");
  if (ulCalled) return;
  ulCalled = true;

  const oneMegChunk = fillRandomBuffer(1048576);
  const chunks = [];
  const mbCount = Math.max(1, Math.min(64, Number(settings.xhr_ul_blob_megabytes) || 20));
  for (let i = 0; i < mbCount; i++) {
    chunks.push(oneMegChunk);
  }
  const reqLarge = new Blob(chunks);
  const reqSmall = new Blob([fillRandomBuffer(262144)]);

  const testFunction = function () {
    let totLoaded = 0.0;
    let startT = nowMs();
    let bonusT = 0;
    let graceTimeDone = false;
    let failed = false;
    let accepted = 0;
    let rejected = 0;
    const streams = [];
    xhr = streams;

    const testStream = function (i, delay) {
      setTimeout(function () {
        if (testState !== 3 || xhr !== streams) return;
        let prevLoaded = 0;
        const x = new XMLHttpRequest();
        xhr[i] = x;

        let ie11workaround = !!settings.forceIE11Workaround;
        if (!ie11workaround) {
          try {
            if (!x.upload) ie11workaround = true;
          } catch (e) {
            ie11workaround = true;
          }
        }

        const targetUrl =
          settings.url_ul +
          url_sep(settings.url_ul) +
          (settings.mpot ? "cors=true&" : "") +
          "r=" + Math.random();

        if (ie11workaround) {
          x.onload = x.onerror = function () {
            totLoaded += reqSmall.size;
            if (testState === 3) testStream(i, 0);
          };
          x.open("POST", targetUrl, true);
          try {
            x.setRequestHeader("Content-Encoding", "identity");
          } catch (e) {}
          x.send(reqSmall);
        } else {
          x.upload.onprogress = function (event) {
            if (testState !== 3) {
              try {
                x.abort();
              } catch (e) {}
              return;
            }
            const loadDiff = event.loaded <= 0 ? 0 : event.loaded - prevLoaded;
            if (isNaN(loadDiff) || !isFinite(loadDiff) || loadDiff < 0) return;
            totLoaded += loadDiff;
            prevLoaded = event.loaded;
          };
          // The next upload starts before the response arrives, so refusals are counted and judged at the end
          x.onload = function () {
            if (isOk(x)) accepted++;
            else rejected++;
            if (x.status === 429) trafficLimited = failed = true;
          };
          x.upload.onload = function () {
            if (testState === 3) testStream(i, 0);
          };
          x.upload.onerror = function () {
            if (settings.xhr_ignoreErrors === 0) failed = true;
            try {
              x.abort();
            } catch (e) {}
            delete xhr[i];
            if (settings.xhr_ignoreErrors === 1 && testState === 3) testStream(i, 100);
          };
          x.open("POST", targetUrl, true);
          try {
            x.setRequestHeader("Content-Encoding", "identity");
          } catch (e) {}
          x.send(reqLarge);
        }
      }, delay);
    };

    for (let i = 0; i < settings.xhr_ulMultistream; i++) {
      testStream(i, settings.xhr_multistreamDelay * i);
    }

    interval = setInterval(function () {
      const t = nowMs() - startT;
      if (graceTimeDone) {
        ulProgress = Math.min(1, (t + bonusT) / (settings.time_ul_max * 1000));
      }
      if (t < 200) return;
      if (!graceTimeDone) {
        if (t > 1000 * settings.time_ulGraceTime) {
          if (totLoaded > 0) {
            startT = nowMs();
            bonusT = 0;
            totLoaded = 0.0;
          }
          graceTimeDone = true;
        }
      } else {
        const speed = totLoaded / (t / 1000.0);
        if (settings.time_auto) {
          const bonus = (5.0 * speed) / 100000;
          bonusT += bonus > 400 ? 400 : bonus;
        }
        const divisor = settings.useMebibits ? 1048576 : 1000000;
        ulStatus = ((speed * 8 * settings.overheadCompensationFactor) / divisor).toFixed(2);
        if ((t + bonusT) / 1000.0 > settings.time_ul_max || failed) {
          if (failed || totLoaded === 0 || (rejected > 0 && accepted === 0) || isNaN(Number(ulStatus))) ulStatus = "Fail";
          clearRequests();
          clearInterval(interval);
          interval = null;
          ulProgress = 1;
          tlog("ulTest: " + ulStatus + ", took " + Math.round(nowMs() - startT) + "ms");
          done();
        }
      }
    }, 200);
  };

  if (settings.mpot) {
    xhr = [];
    xhr[0] = new XMLHttpRequest();
    xhr[0].onload = xhr[0].onerror = function () {
      testFunction();
    };
    xhr[0].open("POST", settings.url_ul + url_sep(settings.url_ul) + "cors=true", true);
    xhr[0].send();
  } else {
    testFunction();
  }
}

const PING_RETRY_DELAY = 500;
const PING_MAX_CONSECUTIVE_ERRORS = 5;
let ptCalled = false;
function pingTest(done) {
  tverb("pingTest");
  if (ptCalled) return;
  ptCalled = true;

  const startT = nowMs();
  let prevT = null;
  let ping = 0.0;
  let jitter = 0.0;
  let jitterSum = 0.0;
  let i = 0;
  let prevInstspd = 0;
  let consecutiveErrors = 0;
  xhr = [];

  const doPing = function () {
    if (testState !== 2) return;
    pingProgress = i / settings.count_ping;
    const reqUrl =
      settings.url_ping +
      url_sep(settings.url_ping) +
      (settings.mpot ? "cors=true&" : "") +
      "r=" + Math.random();
    prevT = nowMs();
    const x = new XMLHttpRequest();
    xhr[0] = x;
    x.timeout = 4000;
    x.onload = function () {
      if (!isOk(x)) {
        x.onerror();
        return;
      }
      consecutiveErrors = 0;
      if (i === 0) {
        prevT = nowMs();
      } else {
        let instspd = nowMs() - prevT;
        if (settings.ping_allowPerformanceApi) instspd = refineWithResourceTiming(x, instspd);
        if (instspd < 0.2) instspd = prevInstspd > 0 ? prevInstspd : 0.5;
        if (i === 1 || instspd < ping) ping = instspd;
        if (i > 1) {
          // Mean difference between consecutive pings: one outlier counts once instead of dominating the result
          jitterSum += Math.abs(instspd - prevInstspd);
          jitter = jitterSum / (i - 1);
        }
        prevInstspd = instspd;
      }
      pingStatus = ping.toFixed(2);
      jitterStatus = jitter.toFixed(2);
      i++;
      const outOfTime = i > 10 && nowMs() - startT > settings.time_ping_max * 1000;
      if (i < settings.count_ping && !outOfTime) {
        doPing();
      } else {
        pingProgress = 1;
        tlog("ping: " + pingStatus + " jitter: " + jitterStatus + ", took " + Math.round(nowMs() - startT) + "ms");
        done();
      }
    };
    x.onerror = x.ontimeout = function () {
      consecutiveErrors++;
      if (settings.xhr_ignoreErrors === 0 || consecutiveErrors >= PING_MAX_CONSECUTIVE_ERRORS) {
        pingStatus = "Fail";
        jitterStatus = "Fail";
        clearRequests();
        pingProgress = 1;
        done();
        return;
      }
      if (settings.xhr_ignoreErrors === 1) {
        setTimeout(doPing, PING_RETRY_DELAY);
        return;
      }
      if (settings.xhr_ignoreErrors === 2) {
        i++;
        if (i < settings.count_ping) doPing();
        else {
          pingProgress = 1;
          done();
        }
      }
    };
    x.open("GET", reqUrl, true);
    x.send();
  };
  doPing();
}

function sendTelemetry(done) {
  if (settings.telemetry_level < 1) {
    done(null);
    return;
  }
  const req = new XMLHttpRequest();
  xhr = [req];
  req.timeout = 5000;
  req.onload = function () {
    try {
      const parts = req.responseText.trim().split(" ");
      if (parts[0] === "id" && parts[1]) {
        done(parts[1]);
      } else {
        done(null);
      }
    } catch (e) {
      done(null);
    }
  };
  req.onerror = req.ontimeout = function () {
    done(null);
  };
  req.open(
    "POST",
    settings.url_telemetry +
      url_sep(settings.url_telemetry) +
      (settings.mpot ? "cors=true&" : "") +
      "r=" + Math.random(),
    true
  );
  const telemetryIspInfo = {
    processedString: clientIp,
    rawIspInfo: typeof ispInfo === "object" ? ispInfo : ""
  };
  try {
    const fd = new FormData();
    fd.append("ispinfo", JSON.stringify(telemetryIspInfo));
    fd.append("dl", dlStatus);
    fd.append("ul", ulStatus);
    fd.append("ping", pingStatus);
    fd.append("jitter", jitterStatus);
    fd.append("log", settings.telemetry_level > 1 ? log : "");
    fd.append("extra", settings.telemetry_extra);
    req.send(fd);
  } catch (ex) {
    const postData =
      "extra=" + encodeURIComponent(settings.telemetry_extra) +
      "&ispinfo=" + encodeURIComponent(JSON.stringify(telemetryIspInfo)) +
      "&dl=" + encodeURIComponent(dlStatus) +
      "&ul=" + encodeURIComponent(ulStatus) +
      "&ping=" + encodeURIComponent(pingStatus) +
      "&jitter=" + encodeURIComponent(jitterStatus) +
      "&log=" + encodeURIComponent(settings.telemetry_level > 1 ? log : "");
    req.setRequestHeader("Content-Type", "application/x-www-form-urlencoded");
    req.send(postData);
  }
}
