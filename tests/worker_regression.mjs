// Regression tests for the measurement workers against a controllable server.
// Runs standalone (no PHP needed): node tests/worker_regression.mjs
import http from "node:http";
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { chromium } from "playwright";

const ROOT = path.join(path.dirname(fileURLToPath(import.meta.url)), "..");
const FAST_PINGS = 300; // more than the browser's 250-entry Resource Timing buffer
const hits = {};

const server = http.createServer((req, res) => {
  const { pathname } = new URL(req.url, "http://localhost");
  if (pathname === "/") return res.setHeader("Content-Type", "text/html").end("<p>worker tests</p>");
  if (/^\/\w+_worker\.js$/.test(pathname)) {
    return res.setHeader("Content-Type", "text/javascript").end(fs.readFileSync(path.join(ROOT, pathname)));
  }
  hits[pathname] = (hits[pathname] || 0) + 1;
  if (pathname === "/slows-down") return setTimeout(() => res.end(), hits[pathname] > FAST_PINGS ? 150 : 5);
  if (pathname === "/one-spike") return setTimeout(() => res.end(), hits[pathname] === 30 ? 120 : 10);
  if (pathname === "/recovers" && hits[pathname] > 3 && hits[pathname] <= 6) return req.socket.destroy();
  if (pathname === "/error") {
    res.statusCode = 500;
    req.resume();
    return req.on("end", () => res.end("Internal Server Error"));
  }
  if (pathname === "/dead-ping") return req.socket.destroy();
  res.end();
});
await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
const base = `http://127.0.0.1:${server.address().port}/`;
// A port that was just released: connections are refused, as when the server is gone
const closed = http.createServer();
await new Promise((resolve) => closed.listen(0, "127.0.0.1", resolve));
const unreachable = `http://127.0.0.1:${closed.address().port}/`;
await new Promise((resolve) => closed.close(resolve));
const browser = await chromium.launch();

async function runWorker(file, settings, timeoutMs) {
  const page = await browser.newPage();
  await page.goto(base);
  return page.evaluate(
    ([file, settings, timeoutMs]) =>
      new Promise((resolve) => {
        const worker = new Worker(file);
        const samples = [];
        const errors = [];
        worker.onerror = (e) => errors.push(e.message);
        const started = performance.now();
        const poll = setInterval(() => worker.postMessage("status"), 50);
        worker.onmessage = (e) => {
          const data = JSON.parse(e.data);
          samples.push(...(data.pingData || []));
          const elapsed = performance.now() - started;
          if (data.testState >= 4 || elapsed > timeoutMs) {
            clearInterval(poll);
            worker.terminate();
            resolve({ data, samples, elapsed, errors });
          }
        };
        worker.postMessage("start " + JSON.stringify(settings));
      }),
    [file, settings, timeoutMs]
  );
}

let failures = 0;
function check(ok, message) {
  console.log(`[${ok ? "PASS" : "FAIL"}] ${message}`);
  if (!ok) failures++;
}

try {
  const short = { time_dl_max: 2, time_ul_max: 2, time_dlGraceTime: 0.5, time_ulGraceTime: 0.5 };
  const [slow, dead, recovered, errorStability, errorSpeed, spike] = await Promise.all([
    runWorker("stability_worker.js", { url_ping: "/slows-down", duration: 10, ping_interval: 5 }, 15000),
    runWorker(
      "speedtest_worker.js",
      { ...short, test_order: "P_D_U_", url_ping: "/dead-ping", url_dl: unreachable, url_ul: unreachable },
      20000
    ),
    runWorker("speedtest_worker.js", { test_order: "P", url_ping: "/recovers" }, 15000),
    runWorker("stability_worker.js", { url_ping: "/error", duration: 2 }, 6000),
    runWorker("speedtest_worker.js", { ...short, test_order: "P_D_U", url_ping: "/error", url_dl: "/error", url_ul: "/error" }, 20000),
    runWorker("speedtest_worker.js", { test_order: "P", url_ping: "/one-spike" }, 15000)
  ]);

  const late = slow.samples.slice(FAST_PINGS + 5).map((s) => s.ping);
  const lateMin = Math.min(...late);
  check(late.length >= 5 && lateMin >= 140, `stability test sees a slowdown after ${FAST_PINGS} pings (${late.length} samples, min ${lateMin} ms)`);

  check(dead.data.testState === 4, `speedtest finishes when the connection is lost (${Math.round(dead.elapsed)} ms)`);
  check(dead.errors.length === 0, `late stream retries do not crash the worker (${dead.errors[0] || "no errors"})`);
  check(hits["/dead-ping"] <= 10, `ping retries are bounded (${hits["/dead-ping"]} requests)`);
  check(
    [dead.data.pingStatus, dead.data.dlStatus, dead.data.ulStatus].every((v) => v === "Fail"),
    `lost connection is reported as Fail (${dead.data.pingStatus}/${dead.data.dlStatus}/${dead.data.ulStatus})`
  );

  check(recovered.data.testState === 4 && Number(recovered.data.pingStatus) > 0, `ping survives a short outage (${recovered.data.pingStatus} ms)`);
  check(hits["/one-spike"] === 30 && Number(spike.data.jitterStatus) < 15, `a single late ping does not dominate the jitter (${spike.data.jitterStatus} ms)`);
  check(errorStability.data.packetLoss === 100, `HTTP 500 counts as loss in the stability test (${errorStability.data.packetLoss}%)`);
  check(
    [errorSpeed.data.pingStatus, errorSpeed.data.dlStatus, errorSpeed.data.ulStatus].every((v) => v === "Fail"),
    `HTTP 500 is reported as Fail (${errorSpeed.data.pingStatus}/${errorSpeed.data.dlStatus}/${errorSpeed.data.ulStatus})`
  );
} finally {
  await browser.close();
  server.close();
}
process.exit(failures ? 1 : 0);
