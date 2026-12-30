// Full run of both tests in the engines of Safari, Firefox and Chrome, on desktop and phone sizes.
// Needs a running site: TEST_BASE_URL=http://127.0.0.1:8080 node tests/cross_browser.mjs [name...]
import playwright from "playwright";

const BASE = process.env.TEST_BASE_URL || "http://127.0.0.1:8080";
const { devices } = playwright;
const RUNS = {
  safari: ["webkit", { viewport: { width: 1280, height: 800 } }],
  iphone: ["webkit", devices["iPhone 13"]],
  firefox: ["firefox", { viewport: { width: 1280, height: 800 } }],
  chrome: ["chromium", { viewport: { width: 1280, height: 800 } }],
  android: ["chromium", devices["Pixel 5"]]
};
const names = process.argv.slice(2).length ? process.argv.slice(2) : Object.keys(RUNS);

let failures = 0;
function check(ok, message) {
  console.log(`[${ok ? "PASS" : "FAIL"}] ${message}`);
  if (!ok) failures++;
}

for (const name of names) {
  const [engine, options] = RUNS[name];
  const browser = await playwright[engine].launch();
  try {
    const page = await (await browser.newContext({ ...options, locale: "tr-TR" })).newPage();
    const errors = [];
    page.on("pageerror", (e) => errors.push(String(e)));
    const fits = () => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth);

    await page.goto(BASE + "/");
    check(await fits(), `${name}: the page fits the screen`);
    check(await page.evaluate(() => document.fonts.load("16px Barlow").then((f) => f.length > 0)), `${name}: the site's own font loads`);
    await page.click("#startStopBtn");
    await page.waitForFunction(() => speedtest.getState() === 4, null, { timeout: 90000 });
    const r = await page.evaluate(() => ({ ...uiData, phase: document.getElementById("phaseText").textContent, points: [dlSamples.length, ulSamples.length] }));
    check(
      r.phase === "Test Tamamlandı" && [r.dlStatus, r.ulStatus, r.pingStatus].every((v) => Number(v) > 0) && Number(r.jitterStatus) >= 0,
      `${name}: ${r.phase}, download ${r.dlStatus}, upload ${r.ulStatus}, ping ${r.pingStatus}, jitter ${r.jitterStatus}`
    );
    check(r.points.every((n) => n > 5), `${name}: the graph has points for both directions (${r.points})`);
    await page.click("#shareArea button");
    await page.waitForFunction(() => document.getElementById("resultsImg").naturalWidth > 0);
    await page.click("#copyShareLinkBtn");
    await page.waitForSelector("#toast.show");
    check(await page.evaluate(() => document.getElementById("toast").closest("dialog[open]") !== null), `${name}: the result is shared and the copy message is visible`);
    await page.click("#shareCloseBtn");
    const before = await page.getAttribute("html", "data-theme");
    await page.click("#themeBtn");
    await page.reload();
    check((await page.getAttribute("html", "data-theme")) !== before, `${name}: the chosen theme is remembered`);

    await page.goto(BASE + "/stability.html");
    check(await fits(), `${name}: the stability test fits the screen`);
    await page.click("#startBtn:not([disabled])");
    await page.waitForFunction(() => allPingData.length >= 15, null, { timeout: 20000 });
    await page.click("#startBtn");
    check((await page.textContent("#statLoss")) === "0.0" && Number(await page.textContent("#statAvg")) > 0, `${name}: the stability test measures without loss`);

    await page.goto(BASE + "/admin/");
    await page.fill("[name=username]", "admin");
    await page.fill("[name=password]", process.env.PASSWORD || "StrongTestSecret123");
    await page.click("form.login-card button");
    await page.waitForSelector(".tabs");
    await page.click('a.tab[href*="settings"]');
    await page.waitForSelector("[name=timezone]");
    check(await fits(), `${name}: the admin panel opens and fits the screen`);
    check(errors.length === 0, `${name}: no script errors ${errors.join(" | ")}`);
  } catch (e) {
    check(false, `${name}: ${e.message}`);
  } finally {
    await browser.close();
  }
}
process.exit(failures ? 1 : 0);
