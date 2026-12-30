// Page-level regression tests with a stub backend (no PHP needed): node tests/ui_regression.mjs
import http from "node:http";
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { chromium } from "playwright";

const ROOT = path.join(path.dirname(fileURLToPath(import.meta.url)), "..");
const TYPES = { ".js": "text/javascript", ".css": "text/css", ".svg": "image/svg+xml", ".html": "text/html", ".json": "application/json" };
let serversUp = false;
let trafficLimit = false;

function start(envConfig) {
  const server = http.createServer((req, res) => {
    const { pathname } = new URL(req.url, "http://localhost");
    if (pathname.startsWith("/probe/")) {
      if (!serversUp) return req.socket.destroy();
      return res.end();
    }
    if (pathname === "/backend/garbage.php") {
      res.statusCode = trafficLimit ? 429 : 500; // download is broken, everything else works
      return res.end("Internal Server Error");
    }
    if (pathname === "/backend/getIP.php") return res.end('{"processedString":"203.0.113.5 - Test ISP"}');
    if (pathname === "/backend/empty.php") {
      req.resume();
      return req.on("end", () => res.end());
    }
    const file = path.join(ROOT, pathname === "/" ? "index.html" : path.normalize(pathname));
    if (!fs.existsSync(file) || pathname === "/settings.json") {
      res.statusCode = 404;
      return res.end();
    }
    res.setHeader("Content-Type", TYPES[path.extname(file)] || "application/octet-stream");
    let body = fs.readFileSync(file);
    if (envConfig && pathname === "/") {
      const script = `<script>window.__SPEEDTEST_ENV__ = ${JSON.stringify(envConfig)};</script>`;
      body = String(body).replace("<!-- ENV_CONFIG -->", script);
    }
    res.end(body);
  });
  return new Promise((resolve) => server.listen(0, "127.0.0.1", () => resolve(server)));
}

let failures = 0;
function check(ok, message) {
  console.log(`[${ok ? "PASS" : "FAIL"}] ${message}`);
  if (!ok) failures++;
}
const text = async (page, id) => (await page.textContent("#" + id)).trim();
const url = (server) => `http://127.0.0.1:${server.address().port}/`;

const single = await start(null);
const multi = await start({
  mode: "frontend",
  servers: [{ name: "A", server: "/probe/", dlURL: "dl", ulURL: "ul", pingURL: "ping", getIpURL: "ip" }]
});
const browser = await chromium.launch();
const open = async (server, locale, viewport) => {
  const page = await (await browser.newContext({ locale, viewport })).newPage();
  await page.goto(url(server));
  return page;
};

try {
  const tr = await open(single, "tr-TR");
  const en = await open(single, "en-US");
  check((await text(tr, "startStopBtn")) === "Testi Başlat", "Turkish browsers get Turkish");
  check((await text(en, "startStopBtn")) === "Start Test", "browsers without Turkish get English");
  await en.click("#langTr");
  await en.reload();
  check((await text(en, "startStopBtn")) === "Testi Başlat", "a chosen language is remembered");
  check((await tr.getAttribute("#langTr", "aria-pressed")) === "true", "selected options are exposed to screen readers");

  const phone = await open(single, "tr-TR", { width: 320, height: 568 });
  const layout = await phone.evaluate(() => ({
    overflow: document.documentElement.scrollWidth > innerWidth,
    startBottom: document.getElementById("startStopBtn").getBoundingClientRect().bottom
  }));
  check(!layout.overflow && layout.startBottom < 568, `a 320 px wide phone shows the start button without sideways scrolling (bottom at ${Math.round(layout.startBottom)} of 568 px)`);

  const external = [];
  tr.on("request", (r) => new URL(r.url()).hostname === "127.0.0.1" || external.push(r.url()));
  await tr.reload();
  await tr.click("#startStopBtn");
  await tr.waitForFunction(() => speedtest.getState() === 4, null, { timeout: 60000 });
  check((await text(tr, "phaseText")) === "Test Eksik Tamamlandı", `a failed download is not shown as completed (${await text(tr, "phaseText")})`);
  check((await text(tr, "dlText")) === "Hata" && Number(await text(tr, "ulText")) > 0, "HTTP 500 download is an error, upload result is kept");
  check((await text(tr, "qStreamVal")) === "—", "quality is not rated from incomplete results");
  check((await tr.locator("#historyContainer tbody tr").count()) === 0, "incomplete results are not added to the history");
  check(external.length === 0, `the page contacts no third party (${external[0] || "none"})`);

  const blocked = await (await browser.newContext({ locale: "tr-TR" })).newPage();
  await blocked.addInitScript(() => Object.defineProperty(window, "localStorage", { get() { throw new DOMException("blocked", "SecurityError"); } }));
  const blockedErrors = [];
  blocked.on("pageerror", (e) => blockedErrors.push(String(e)));
  await blocked.goto(url(single));
  await blocked.click("#startStopBtn");
  await blocked.waitForFunction(() => speedtest.getState() === 4, null, { timeout: 60000 });
  await blocked.goto(url(single) + "stability.html");
  await blocked.click("#startBtn:not([disabled])");
  await blocked.waitForFunction(() => document.getElementById("statAvg").textContent !== "—");
  check(blockedErrors.length === 0, `both tests work when site data is blocked (${blockedErrors[0] || "no errors"})`);

  trafficLimit = true;
  const limited = await open(single, "tr-TR");
  await limited.click("#startStopBtn");
  await limited.waitForSelector("#toast.show", { timeout: 60000 });
  check((await text(limited, "toast")).startsWith("Trafik sınırı doldu"), "a reached traffic limit is explained");

  const retry = await open(multi, "tr-TR");
  await retry.waitForFunction(() => document.getElementById("startStopBtn").textContent.trim() === "Tekrar Dene");
  check(await retry.isEnabled("#startStopBtn"), "retry is offered when no server answers");
  serversUp = true;
  await retry.click("#startStopBtn");
  await retry.waitForFunction(() => document.getElementById("startStopBtn").textContent.trim() === "Testi Başlat" && !document.getElementById("startStopBtn").disabled);
  check(true, "the test can be started once a server answers");
} catch (e) {
  check(false, e.message);
} finally {
  await browser.close();
  single.close();
  multi.close();
}
process.exit(failures ? 1 : 0);
