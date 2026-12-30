import { chromium } from 'playwright';
import assert from 'node:assert/strict';

const BASE_URL = process.env.TEST_BASE_URL || 'http://127.0.0.1:8080';

async function run() {
  console.log(`Launching Headless Chromium against ${BASE_URL}...`);
  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({ locale: 'tr-TR', colorScheme: 'dark' });
  const page = await context.newPage();

  const consoleErrors = [];
  const pageErrors = [];

  page.on('console', (msg) => {
    if (msg.type() === 'error') {
      consoleErrors.push(msg.text());
    }
  });
  page.on('pageerror', (err) => {
    pageErrors.push(String(err));
  });

  await page.goto(BASE_URL, { waitUntil: 'networkidle' });

  // 1. Verify Turkish ('tr') is primary default language
  const initialLang = await page.getAttribute('html', 'lang');
  assert.equal(initialLang, 'tr', 'Primary HTML lang attribute must be "tr"');
  assert.equal(await page.textContent('#appTitle'), 'Hız Testi');
  assert.equal((await page.textContent('#startStopBtn')).trim(), 'Testi Başlat');
  assert.equal(await page.textContent('#lblDownload'), 'İndirme');
  console.log('[PASS] Turkish (TR) primary default UI verified');

  // 2. Verify instant switch to English ('en') secondary language and back to Turkish ('tr')
  await page.click('#langEn');
  assert.equal(await page.getAttribute('html', 'lang'), 'en');
  assert.equal(await page.textContent('#appTitle'), 'Speedtest');
  assert.equal((await page.textContent('#startStopBtn')).trim(), 'Start Test');
  assert.equal(await page.textContent('#lblDownload'), 'Download');
  console.log('[PASS] Instant English (EN) secondary UI switch verified');

  await page.click('#langTr');
  assert.equal(await page.getAttribute('html', 'lang'), 'tr');
  assert.equal((await page.textContent('#startStopBtn')).trim(), 'Testi Başlat');

  // 3. Verify Dark / Light theme switch
  assert.equal(await page.getAttribute('html', 'data-theme'), 'dark');
  await page.click('#themeBtn');
  assert.equal(await page.getAttribute('html', 'data-theme'), 'light');
  await page.click('#themeBtn');
  assert.equal(await page.getAttribute('html', 'data-theme'), 'dark');
  console.log('[PASS] Dark / Light theme toggle verified');

  // 4. Run full live Speedtest (IP -> Ping/Jitter -> Download -> Upload) against PHP 8.6 server
  console.log('Starting live end-to-end speedtest in real browser...');
  await page.click('#startStopBtn');

  await page.waitForFunction(
    () => {
      const txt = document.getElementById('phaseText')?.textContent?.trim();
      return txt === 'Test Tamamlandı';
    },
    { timeout: 45000 }
  );

  const dlMbps = Number(await page.textContent('#dlText'));
  const ulMbps = Number(await page.textContent('#ulText'));
  const pingMs = Number(await page.textContent('#pingText'));
  const jitterMs = Number(await page.textContent('#jitText'));
  const ipInfo = (await page.textContent('#ipText')).trim();

  assert.ok(dlMbps > 0, `Expected Download > 0 Mbps, got ${dlMbps}`);
  assert.ok(ulMbps > 0, `Expected Upload > 0 Mbps, got ${ulMbps}`);
  assert.ok(pingMs > 0, `Expected Ping > 0 ms, got ${pingMs}`);
  assert.ok(jitterMs >= 0, `Expected Jitter >= 0 ms, got ${jitterMs}`);
  assert.ok(ipInfo.includes('127.0.0.1'), `Expected client IP info, got "${ipInfo}"`);
  console.log(`[PASS] Live speedtest completed: DL=${dlMbps} Mbps, UL=${ulMbps} Mbps, Ping=${pingMs} ms, Jitter=${jitterMs} ms`);

  // 5. Verify Connection Quality assessment & Local Test History
  const qStream = (await page.textContent('#qStreamVal')).trim();
  assert.notEqual(qStream, '—', '4K Streaming quality badge must be evaluated');
  const historyRows = await page.locator('#historyContainer tbody tr').count();
  assert.equal(historyRows, 1, 'Completed test must be recorded in local history table');
  console.log('[PASS] Connection Quality insights & Local Test History verified');

  // 6. Verify Mbps <-> MB/s unit conversion accuracy
  await page.click('#unitMBs');
  const dlMBs = Number(await page.textContent('#dlText'));
  assert.ok(dlMBs > 0 && dlMBs < dlMbps, `Expected MB/s (${dlMBs}) < Mbps (${dlMbps})`);
  await page.click('#unitMbps');
  console.log('[PASS] Mbps <-> MB/s live unit conversion verified');

  // 7. Verify IP Privacy Masking & Copy Result fallback
  await page.click('#maskIpBtn');
  const isMasked = await page.locator('#ipText').evaluate((el) => el.classList.contains('masked'));
  assert.equal(isMasked, true, 'IP text must have .masked blur class when privacy toggle clicked');
  await page.click('#copyBtn');
  await page.waitForFunction(() => document.getElementById('toast')?.classList.contains('show'), { timeout: 3000 });
  console.log('[PASS] IP privacy masking & Copy Result toast verified');

  // 8. Verify Telemetry Share Modal & Privacy Policy Modal
  const shareVisible = await page.locator('#shareArea').evaluate((el) => el.classList.contains('visible'));
  assert.equal(shareVisible, true, 'Share Results button must appear when telemetry is active');
  await page.click('#shareArea button');
  const shareImgSrc = await page.getAttribute('#resultsImg', 'src');
  assert.ok(shareImgSrc.includes('/results/?id='), `Expected share image URL, got ${shareImgSrc}`);
  await page.click('#shareCloseBtn');

  await page.click('#footerPrivacyBtn');
  const privacyText = await page.textContent('#privacyModalBodyTr');
  assert.ok(privacyText.includes('admin@haktanbozer.com.tr'), 'Privacy Policy modal must include contact email');
  await page.keyboard.press('Escape');
  console.log('[PASS] Telemetry Share PNG modal & Privacy Policy modal verified');

  // 9. Verify Start -> Stop (Abort) clean worker lifecycle termination
  await page.click('#startStopBtn');
  await page.waitForTimeout(400);
  await page.click('#startStopBtn'); // Abort while running
  await page.waitForFunction(
    () => document.getElementById('phaseText')?.textContent?.trim() === 'Test Durduruldu',
    { timeout: 5000 }
  );
  console.log('[PASS] Mid-run Abort & Web Worker termination verified');

  // 10. Verify modernized bilingual Stability Test (stability.html)
  await page.click('#navStabilityBtn');
  await page.waitForLoadState('networkidle');
  assert.equal(await page.textContent('#pageHeading'), 'Kararlılık Testi');
  await page.click('#langEn');
  assert.equal(await page.textContent('#pageHeading'), 'Stability Test');
  await page.click('#langTr');
  assert.equal(await page.textContent('#pageHeading'), 'Kararlılık Testi');
  await page.waitForFunction(() => !document.getElementById('startBtn')?.disabled, { timeout: 5000 });
  await page.click('#startBtn');
  await page.waitForFunction(
    () => {
      const v = document.getElementById('statCurrent')?.textContent?.trim();
      return v && v !== '—';
    },
    { timeout: 5000 }
  );
  await page.click('#startBtn'); // Stop stability test
  console.log('[PASS] Modernized bilingual Stability Test (stability.html) live sampling verified');

  // 11. Verify Database-Backed Admin Panel (/admin/) UI, TR/EN toggle, Login, Tabs & Logout
  await page.goto(`${BASE_URL}/admin/`, { waitUntil: 'networkidle' });
  assert.equal(await page.getAttribute('html', 'lang'), 'tr');
  assert.ok((await page.textContent('h1')).includes('Yönetim Paneli'));

  // Switch to English and back to Turkish on Login screen
  await page.click('header .tools a[href*="lang=en"]');
  await page.waitForLoadState('networkidle');
  assert.equal(await page.getAttribute('html', 'lang'), 'en');
  assert.ok((await page.textContent('h1')).includes('Admin Panel'));

  await page.click('header .tools a[href*="lang=tr"]');
  await page.waitForLoadState('networkidle');
  assert.equal(await page.getAttribute('html', 'lang'), 'tr');

  // Sign in with seeded admin credentials
  await page.fill('input[name="username"]', 'admin');
  await page.fill('input[name="password"]', 'StrongTestSecret123');
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'networkidle' }),
    page.click('form.login-card button[type="submit"]')
  ]);

  assert.ok((await page.textContent('.tabs .tab.active')).includes('Genel Bakış'));
  const kpiCount = await page.locator('.kpis .kpi').count();
  assert.equal(kpiCount, 6, 'Expected 6 KPI cards on admin overview dashboard');

  // Navigate through Tests, Security, and System tabs
  await page.click('.tabs a[href*="tab=tests"]');
  await page.waitForLoadState('networkidle');
  const testRowCount = await page.locator('table tbody tr').count();
  assert.ok(testRowCount >= 1, 'Expected recorded browser speedtest row in Admin Tests table');

  await page.click('.tabs a[href*="tab=security"]');
  await page.waitForLoadState('networkidle');
  assert.ok((await page.textContent('body')).includes('Aktif Oturumlar'));

  await page.click('.tabs a[href*="tab=system"]');
  await page.waitForLoadState('networkidle');
  assert.ok((await page.textContent('body')).includes('8.6'));

  // Sign out via CSRF-protected logout form
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'networkidle' }),
    page.click('header .tools button.danger')
  ]);
  assert.equal(await page.locator('form.login-card input[name="password"]').count(), 1);
  console.log('[PASS] Database-backed Admin Panel (/admin/) TR/EN, Dashboard, Tabs & Logout verified');

  assert.deepEqual(pageErrors, [], `Uncaught page errors detected: ${pageErrors.join('; ')}`);
  assert.deepEqual(consoleErrors, [], `Browser console errors detected: ${consoleErrors.join('; ')}`);
  console.log('[PASS] Zero browser console or CSP errors');

  await browser.close();
}

run().catch((err) => {
  console.error('[E2E FAILURE]', err);
  process.exit(1);
});
