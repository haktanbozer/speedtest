// Runs the setup wizard in a browser on a fresh copy of the project, then checks that the panel settings reach the
// public pages. Needs PHP on the PATH: node tests/setup_wizard.mjs
// WIZARD_DB (optional JSON, e.g. {"db_type":"mysql","db_host":...}) selects a server database instead of SQLite.
import { spawn } from "node:child_process";
import fs from "node:fs";
import net from "node:net";
import os from "node:os";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { chromium } from "playwright";

const ROOT = path.join(path.dirname(fileURLToPath(import.meta.url)), "..");
const DB = process.env.WIZARD_DB ? JSON.parse(process.env.WIZARD_DB) : { db_type: "sqlite" };
const PASSWORD = "Wizard-Test-Secret-1";
const SHOTS = process.env.SCREENSHOT_DIR;

let failures = 0;
function check(ok, message) {
  console.log(`[${ok ? "PASS" : "FAIL"}] ${message}`);
  if (!ok) failures++;
}

const freePort = () =>
  new Promise((resolve) => {
    const s = net.createServer().listen(0, "127.0.0.1", () => {
      const { port } = s.address();
      s.close(() => resolve(port));
    });
  });

async function install(env = {}) {
  const base = fs.mkdtempSync(path.join(os.tmpdir(), "st_wizard_"));
  const site = path.join(base, "public_html");
  fs.mkdirSync(site);
  for (const name of ["admin", "backend", "fonts", "images", "results"]) fs.cpSync(path.join(ROOT, name), path.join(site, name), { recursive: true });
  for (const name of fs.readdirSync(ROOT)) if (/\.(html|js|css|json|php|ico)$/.test(name)) fs.copyFileSync(path.join(ROOT, name), path.join(site, name));
  for (const name of ["setup_key.php", "telemetry_settings.local.php", "idObfuscation_salt.php"]) fs.rmSync(path.join(site, "results", name), { force: true });
  const port = await freePort();
  const clean = { ...process.env };
  for (const key of ["DB_TYPE", "ADMIN_PASSWORD", "PASSWORD", "SQLITE_DB_FILE", "TIMEZONE", "TITLE", "EMAIL"]) delete clean[key];
  const log = path.join(base, "errors.log");
  const php = spawn("php", ["-d", "error_reporting=-1", "-d", "log_errors=1", "-d", "post_max_size=128M", "-d", `error_log=${log}`, "-S", `127.0.0.1:${port}`, "-t", site], {
    env: { ...clean, TMPDIR: base, PHP_CLI_SERVER_WORKERS: "4", ...env },
    stdio: "ignore",
    detached: true
  });
  const url = `http://127.0.0.1:${port}/`;
  for (let i = 0; i < 50; i++) {
    try {
      await fetch(url + "favicon.ico");
      break;
    } catch (e) {
      await new Promise((r) => setTimeout(r, 100));
    }
  }
  return { base, site, url, log, stop: () => { process.kill(-php.pid); fs.chmodSync(path.join(site, "results"), 0o755); fs.rmSync(base, { recursive: true, force: true }); } };
}

const readKey = (app) => fs.readFileSync(path.join(app.site, "results/setup_key.php"), "utf8").match(/^\/\/ ([0-9a-f-]{20,})$/m)[1];
const visible = (page, step) => page.waitForSelector(`[data-step="${step}"]:not([hidden])`);

async function fillWizard(page, key, db) {
  await page.fill("[name=setup_key]", key);
  await page.click("#next");
  await visible(page, 2);
  for (const [name, value] of Object.entries(db)) {
    if (name === "db_type") await page.selectOption("[name=db_type]", value);
    else await page.fill(`[name=${name}]`, value);
  }
  if (SHOTS) await page.screenshot({ path: `${SHOTS}/wizard2.png` });
  await page.click("#next");
  await visible(page, 3);
  await page.fill("[name=admin_user]", "patron");
  await page.fill("[name=admin_pass]", PASSWORD);
  await page.fill("[name=admin_pass2]", "different-value");
  await page.click("#next");
  check((await page.textContent("#msg")) === "Parolalar aynı değil.", "different passwords are refused");
  await page.fill("[name=admin_pass2]", PASSWORD);
  await page.click("#next");
  await visible(page, 4);
  await page.fill("[name=site_title]", "Örnek Ağ Testi");
  await page.fill("[name=privacy_email]", "kvkk@example.com");
  await page.selectOption("[name=timezone]", "Europe/Berlin");
  if (SHOTS) await page.screenshot({ path: `${SHOTS}/wizard4.png`, fullPage: true });
  await page.click("#next");
  await page.waitForSelector("#done:not([hidden]), #msg:not([hidden])");
  check(await page.isVisible("#done"), "wizard finishes" + (await page.textContent("#msg")));
}

const browser = await chromium.launch();
const apps = [];
try {
  const app = await install();
  apps.push(app);
  const context = await browser.newContext({ locale: "tr-TR", colorScheme: "dark", viewport: { width: 1100, height: 850 } });
  const page = await context.newPage();
  const errors = [];
  page.on("pageerror", (e) => errors.push(String(e)));

  await page.goto(app.url + "admin/");
  await page.click('a[href="../install.php"]');
  check((await page.textContent("h1")) === "Kurulum Sihirbazı", "the unconfigured panel links to the wizard");
  const keyBody = await (await fetch(app.url + "results/setup_key.php")).text();
  check(keyBody === "", "the key file reveals nothing over HTTP");
  check(!(await page.content()).includes(readKey(app)), "the wizard page does not contain the key");
  const post = (data) => fetch(app.url + "install.php", { method: "POST", body: new URLSearchParams(data) });
  check((await post({ op: "install", setup_key: "", admin_user: "evil", admin_pass: PASSWORD })).status === 403, "setup without the key is refused");
  await page.fill("[name=setup_key]", "0000-0000-0000-0000");
  await page.click("#next");
  await page.waitForSelector("#msg:not([hidden])");
  check((await page.textContent("#msg")) === "Anahtar yanlış.", "a wrong key is refused");

  await fillWizard(page, readKey(app), DB);
  const local = path.join(app.site, "results/telemetry_settings.local.php");
  check(fs.existsSync(local) && (fs.statSync(local).mode & 0o077) === 0, "configuration is written and only readable by its owner");
  check(!fs.existsSync(path.join(app.site, "results/setup_key.php")), "the key file is deleted");
  if (DB.db_type === "sqlite") check(fs.existsSync(path.join(app.base, "speedtest_data")), "the SQLite file is outside the web root");
  const again = await fetch(app.url + "install.php");
  check(again.status === 403 && (await post({ op: "install" })).status === 403, "the wizard is locked afterwards");

  await page.click('#done a[href="admin/"]');
  await page.fill("[name=username]", "patron");
  await page.fill("[name=password]", PASSWORD);
  await page.click("button[type=submit]");
  await page.waitForSelector(".tabs");
  check(true, "the new admin can sign in");
  await page.click('a.tab[href*="settings"]');
  check((await page.inputValue("[name=site_title]")) === "Örnek Ağ Testi" && (await page.inputValue("[name=timezone]")) === "Europe/Berlin", "wizard values appear in the settings tab");

  await page.fill("[name=retention_days]", "90");
  await page.$eval("[name=accent_color]", (n) => { n.value = "#7c3aed"; n.dispatchEvent(new Event("input", { bubbles: true })); });
  page.once("dialog", (d) => d.accept());
  await page.click('form:has([name=site_title]) button[type=submit]');
  await page.waitForSelector(".alert.ok");
  await page.setInputFiles("[name=logo]", path.join(ROOT, ".logo/logo2.png"));
  await page.click('form:has([name=logo]) button[type=submit]');
  await page.waitForSelector(".logo-box img[src*='logo.php']");
  const add = page.locator("form.stack:has([value=save_server])").last();
  await add.locator("[name=name]").fill("Yedek");
  await add.locator("[name=server]").fill(app.url + "backend/");
  await add.locator("button[type=submit]").click();
  await page.waitForSelector(".srv");
  check((await page.locator(".srv").count()) === 2, "a second server is added next to this site");
  if (SHOTS) {
    await page.evaluate(() => scrollTo(0, 0));
    await page.screenshot({ path: `${SHOTS}/settings.png`, fullPage: true });
    await page.setViewportSize({ width: 360, height: 740 });
    await page.screenshot({ path: `${SHOTS}/settings_phone.png`, fullPage: true });
  }
  await page.setViewportSize({ width: 360, height: 740 });
  check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), "the settings tab fits a phone");
  await page.setViewportSize({ width: 1100, height: 850 });

  await page.goto(app.url);
  await page.waitForFunction(() => document.getElementById("serverSelect").options.length === 2 && document.title === "Örnek Ağ Testi");
  check((await page.textContent("#appTitle")) === "Örnek Ağ Testi", "the site title is shown on the test page");
  const look = await page.evaluate(() => ({
    logo: document.querySelector(".brand-logo-wrap img").naturalWidth,
    accent: getComputedStyle(document.documentElement).getPropertyValue("--dl").trim(),
    mail: document.querySelector("#privacyModalBodyTr .privacy-mail").href,
    keep: document.getElementById("privacyRetentionTr").textContent
  }));
  check(look.logo > 0 && look.accent !== "#38bdf8" && look.accent !== "#7c3aed", `logo and readable accent colour are applied (${look.accent})`);
  check(look.mail === "mailto:kvkk@example.com" && look.keep.includes("90 gün"), "the privacy policy shows the contact and retention period");
  if (SHOTS) await page.screenshot({ path: `${SHOTS}/index.png` });
  await page.click("#startStopBtn");
  await page.waitForFunction(() => speedtest.getState() === 4, null, { timeout: 60000 });
  await page.waitForSelector("#shareArea.visible");
  const id = await page.evaluate(() => uiData.testId);
  check(/^[0-9a-f]{16}[0-9a-z]+$/.test(id), `a test through a listed server is stored with an unguessable ID (${id})`);

  await page.goto(app.url + "stability.html");
  await page.waitForFunction(() => document.getElementById("serverSelect").options.length === 2);
  check((await page.title()).endsWith("Örnek Ağ Testi"), "the stability test uses the same servers and title");
  check(errors.length === 0, "no page errors " + errors.join(" | "));
  // "Request Startup" lines come from PHP trying to parse the random upload data as a form
  const log = fs.existsSync(app.log) ? fs.readFileSync(app.log, "utf8").replace(/.*Request Startup.*/g, "") : "";
  check(!/Warning|Deprecated|Notice|Fatal/.test(log), "no PHP errors " + log.slice(0, 400));

  const configured = await install({ DB_TYPE: "sqlite" });
  apps.push(configured);
  check((await fetch(configured.url + "install.php")).status === 403 && !fs.existsSync(path.join(configured.site, "results/setup_key.php")), "the wizard stays closed when the environment configures the database");

  if (DB.db_type === "sqlite" && process.getuid() !== 0) {
    const ro = await install();
    apps.push(ro);
    const results = path.join(ro.site, "results");
    fs.chmodSync(results, 0o555);
    await page.goto(ro.url + "install.php");
    check((await page.textContent(".card")).includes("yazamıyor"), "an unwritable folder asks for a key file made by hand");
    fs.chmodSync(results, 0o755);
    fs.writeFileSync(path.join(results, "setup_key.php"), "<?php\n// benim-uzun-anahtarim-42\n");
    fs.chmodSync(results, 0o555);
    await page.reload();
    await fillWizard(page, "benim-uzun-anahtarim-42", { db_type: "sqlite" });
    const source = await page.textContent("#manualSrc");
    check(source.startsWith("<?php") && source.includes("db_type"), "the configuration is shown for manual upload");
    fs.chmodSync(results, 0o755);
    fs.writeFileSync(path.join(results, "telemetry_settings.local.php"), source);
    check((await fetch(ro.url + "install.php")).status === 403, "uploading it completes the setup");
  }
} catch (e) {
  check(false, e.stack);
} finally {
  await browser.close();
  apps.forEach((a) => a.stop());
}
process.exit(failures ? 1 : 0);
