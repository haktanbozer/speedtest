<?php
declare(strict_types=1);

/**
 * Comprehensive Live Runtime, Security, Telemetry & Zero-Deprecation Verifier (PHP 7.4 - 8.6)
 */

// PHP 7.4 lacks these string helpers (test-only polyfills; application code does not need them)
if (!function_exists('str_contains')) {
    function str_contains(string $haystack, string $needle): bool
    {
        return $needle === '' || strpos($haystack, $needle) !== false;
    }
}
if (!function_exists('str_starts_with')) {
    function str_starts_with(string $haystack, string $needle): bool
    {
        return strncmp($haystack, $needle, strlen($needle)) === 0;
    }
}

$baseUrl = getenv('TEST_BASE_URL') ?: 'http://127.0.0.1:8080';
$errorLogFile = getenv('PHP_SERVER_ERROR_LOG') ?: '/tmp/php86_errors.log';

echo "Running verification on PHP " . PHP_VERSION . " against {$baseUrl}\n";

function assertCond(bool $cond, string $message): void
{
    if (!$cond) {
        fwrite(STDERR, "[FAIL] {$message}\n");
        exit(1);
    }
    echo "[PASS] {$message}\n";
}

if (version_compare(PHP_VERSION, '8.6.0-dev', '>=')) {
    assertCond(true, 'Confirmed runtime is PHP 8.6+ (' . PHP_VERSION . ')');
}

function httpRequest(string $method, string $path, array $headers = [], ?string $body = null): array
{
    global $baseUrl;
    $ch = curl_init($baseUrl . $path);
    $respHeaders = [];
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$respHeaders): int {
            $len = strlen($headerLine);
            $parts = explode(':', $headerLine, 2);
            if (count($parts) === 2) {
                $respHeaders[strtolower(trim($parts[0]))][] = trim($parts[1]);
            }
            return $len;
        },
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $rawBody = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    return ['status' => $status, 'headers' => $respHeaders, 'body' => $rawBody];
}

// 1. empty.php GET, POST & CORS OPTIONS
$rEmpty = httpRequest('GET', '/backend/empty.php?cors=true');
assertCond($rEmpty['status'] === 200 && $rEmpty['body'] === '', 'backend/empty.php returns 200 empty body');
assertCond(($rEmpty['headers']['x-content-type-options'][0] ?? '') === 'nosniff', 'backend/empty.php sets X-Content-Type-Options: nosniff');
assertCond(($rEmpty['headers']['access-control-allow-origin'][0] ?? '') === '*', 'backend/empty.php sets CORS header when ?cors=true');

$rOpt = httpRequest('OPTIONS', '/backend/empty.php?cors=true');
assertCond($rOpt['status'] === 204, 'backend/empty.php handles OPTIONS preflight with 204');

// 2. garbage.php binary stream & entropy check
$rGarbage = httpRequest('GET', '/backend/garbage.php?ckSize=2');
assertCond($rGarbage['status'] === 200, 'backend/garbage.php returns 200');
assertCond(strlen($rGarbage['body']) === 2 * 1048576, 'backend/garbage.php delivers exact 2 MiB (2,097,152 bytes) stream');

$freq = count_chars(substr($rGarbage['body'], 0, 65536), 1);
$entropy = 0.0;
foreach ($freq as $count) {
    $p = $count / 65536.0;
    $entropy -= $p * log($p, 2);
}
assertCond($entropy > 7.9, sprintf('backend/garbage.php payload is incompressible high-entropy data (%.3f bits/byte)', $entropy));

// 3. getIP.php TR & EN localization + SSRF / IP header spoofing protection
$rIpTr = httpRequest('GET', '/backend/getIP.php?lang=tr', ['X-Forwarded-For: ../../etc/passwd, not-an-ip']);
assertCond($rIpTr['status'] === 200, 'backend/getIP.php?lang=tr returns 200');
$ipJsonTr = json_decode($rIpTr['body'], true);
assertCond(
    is_array($ipJsonTr) && str_contains((string) ($ipJsonTr['processedString'] ?? ''), 'Yerel Sunucu'),
    'backend/getIP.php?lang=tr rejects malformed X-Forwarded-For SSRF payload and returns Turkish label: ' . ($ipJsonTr['processedString'] ?? '')
);

$rIpEn = httpRequest('GET', '/backend/getIP.php?lang=en');
$ipJsonEn = json_decode($rIpEn['body'], true);
assertCond(
    is_array($ipJsonEn) && str_contains((string) ($ipJsonEn['processedString'] ?? ''), 'Localhost'),
    'backend/getIP.php?lang=en returns English label: ' . ($ipJsonEn['processedString'] ?? '')
);

// 4. telemetry.php method enforcement, insertion, json.php & GD PNG results/index.php
$rTelGet = httpRequest('GET', '/results/telemetry.php');
assertCond($rTelGet['status'] === 405, 'results/telemetry.php rejects GET with 405 Method Not Allowed');

$postFields = http_build_query([
    'ispinfo' => json_encode(['processedString' => '203.0.113.10 - TurkNet (Fiber), TR (<20 km)']),
    'dl' => '245.67',
    'ul' => '88.42',
    'ping' => '7.35',
    'jitter' => '1.12',
    'log' => 'test log entry',
    'extra' => '{"server":"Local"}',
]);
$rTelPost = httpRequest('POST', '/results/telemetry.php', ['Content-Type: application/x-www-form-urlencoded'], $postFields);
assertCond($rTelPost['status'] === 200 && preg_match('/^id\s+([0-9a-z]+)$/i', trim($rTelPost['body']), $m) === 1, 'results/telemetry.php records result and returns ID: ' . trim($rTelPost['body']));
$testId = $m[1];
$recordId = (int) base_convert(substr($testId, 16), 36, 10); // after the signature

$rJson = httpRequest('GET', '/results/json.php?id=' . rawurlencode($testId));
$resData = json_decode($rJson['body'], true);
assertCond(
    is_array($resData)
    && ($resData['download'] ?? '') === '246'
    && ($resData['upload'] ?? '') === '88.4'
    && ($resData['ispinfo'] ?? '') === 'TurkNet (Fiber), TR',
    'results/json.php formats speeds accurately and preserves parentheses in ISP name'
);

$rJsonMissing = httpRequest('GET', '/results/json.php?id=999999');
assertCond($rJsonMissing['body'] === '{}', 'results/json.php returns single clean {} on unknown ID');

foreach (['tr', 'en'] as $imgLang) {
    $rPng = httpRequest('GET', '/results/index.php?id=' . rawurlencode($testId) . '&lang=' . $imgLang);
    assertCond($rPng['status'] === 200, "results/index.php?lang={$imgLang} returns HTTP 200");
    assertCond(str_starts_with($rPng['body'], "\x89PNG\r\n\x1a\n"), "results/index.php?lang={$imgLang} outputs valid PNG binary without deprecations");
    $gdCheck = imagecreatefromstring($rPng['body']);
    assertCond($gdCheck !== false && imagesx($gdCheck) === 500 && imagesy($gdCheck) === 286, "results/index.php?lang={$imgLang} renders 500x286 GD image cleanly");
}

// 5. Database-backed admin panel (/admin/) on PHP 8.6
function cookiesFrom(array $headers): array
{
    $out = [];
    foreach ($headers['set-cookie'] ?? [] as $line) {
        if (preg_match('/^([^=;\s]+)=([^;]*)/', $line, $m) === 1 && $m[2] !== '') {
            $out[$m[1]] = $m[2];
        }
    }
    return $out;
}

function setCookieLine(array $headers, string $name): string
{
    foreach ($headers['set-cookie'] ?? [] as $line) {
        if (str_starts_with($line, $name . '=') && !str_starts_with($line, $name . '=;') && !str_starts_with($line, $name . '=deleted')) {
            return $line;
        }
    }
    return '';
}

function loginPost(string $user, string $pass, string $pre, string $csrf, string $xff = ''): array
{
    $h = ['Cookie: ST_CSRF_PRE=' . $pre, 'Content-Type: application/x-www-form-urlencoded'];
    if ($xff !== '') {
        $h[] = 'X-Forwarded-For: ' . $xff;
    }
    $body = ['username' => $user, 'password' => $pass];
    if ($csrf !== '') {
        $body['csrf_token'] = $csrf;
    }
    return httpRequest('POST', '/admin/?op=login', $h, http_build_query($body));
}

$rLegacy = httpRequest('GET', '/results/stats.php');
assertCond(
    !file_exists(__DIR__ . '/../results/stats.php')
    && !str_contains($rLegacy['body'], 'Telemetri İstatistikleri')
    && !str_contains($rLegacy['body'], 'LibreSpeed - Stats'),
    'legacy results/stats.php is removed from disk and unserved (Apache HTTP 404 verified in Docker job)'
);

$rAdmin = httpRequest('GET', '/admin/');
assertCond($rAdmin['status'] === 200, 'admin/ login page loads');
assertCond(stripos(implode(',', $rAdmin['headers']['x-robots-tag'] ?? []), 'noindex') !== false, 'admin/ sends X-Robots-Tag noindex');
assertCond(($rAdmin['headers']['x-frame-options'][0] ?? '') === 'DENY' && ($rAdmin['headers']['x-content-type-options'][0] ?? '') === 'nosniff', 'admin/ sends X-Frame-Options DENY and nosniff');
$preLine = setCookieLine($rAdmin['headers'], 'ST_CSRF_PRE');
assertCond($preLine !== '' && stripos($preLine, 'HttpOnly') !== false, 'admin/ sets HttpOnly ST_CSRF_PRE cookie');
$preCookie = cookiesFrom($rAdmin['headers'])['ST_CSRF_PRE'] ?? '';
preg_match('/name="csrf_token" value="([a-f0-9]{64})"/', $rAdmin['body'], $preCsrfMatch);
assertCond($preCookie !== '' && !empty($preCsrfMatch[1]), 'admin/ login form carries a signed CSRF token');
$preCsrf = $preCsrfMatch[1];

$rNoCsrf = loginPost('admin', 'StrongTestSecret123', $preCookie, '');
assertCond($rNoCsrf['status'] === 403 && setCookieLine($rNoCsrf['headers'], 'ST_ADMIN_TOKEN') === '', 'admin/ rejects login without CSRF token');

$lockIp = '198.51.100.77';
for ($i = 1; $i <= 5; $i++) {
    $rBad = loginPost('admin', 'wrong-password-' . $i, $preCookie, $preCsrf, $lockIp);
    assertCond(in_array($rBad['status'], [200, 429], true) && setCookieLine($rBad['headers'], 'ST_ADMIN_TOKEN') === '', "admin/ rejects wrong password attempt {$i}");
}
$rLocked = loginPost('admin', 'StrongTestSecret123', $preCookie, $preCsrf, $lockIp);
assertCond($rLocked['status'] === 429, 'admin/ locks an IP after 5 failed logins (HTTP 429 even with the right password)');

// PBKDF2-SHA256 bootstrap hash is accepted once and transparently upgraded
$dbFile = getenv('SQLITE_DB_FILE') ?: '/tmp/test_telemetry.sqlite';
$pdoTest = new PDO('sqlite:' . $dbFile);
$pdoTest->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$saltHex = bin2hex(random_bytes(16));
$pbkdf2 = 'pbkdf2_sha256$600000$' . $saltHex . '$' . hash_pbkdf2('sha256', 'Pbkdf2Secret!2026', hex2bin($saltHex), 600000, 0, false);
$pdoTest->prepare('INSERT INTO speedtest_admins (username, password_hash, created_at, updated_at) VALUES (?, ?, ?, ?)')
    ->execute(['pbkdf2_tester', $pbkdf2, time(), time()]);
$rPb = loginPost('pbkdf2_tester', 'Pbkdf2Secret!2026', $preCookie, $preCsrf);
assertCond($rPb['status'] === 303, 'admin/ accepts a pbkdf2_sha256 bootstrap hash');
$upgraded = (string) $pdoTest->query("SELECT password_hash FROM speedtest_admins WHERE username = 'pbkdf2_tester'")->fetchColumn();
assertCond(str_starts_with($upgraded, '$argon2id$') || str_starts_with($upgraded, '$2y$'), 'pbkdf2 hash was upgraded to a native PHP hash on first login');

$rLogin = loginPost('admin', 'StrongTestSecret123', $preCookie, $preCsrf);
assertCond($rLogin['status'] === 303, 'admin/ authenticates valid credentials with a 303 redirect');
$tokLine = setCookieLine($rLogin['headers'], 'ST_ADMIN_TOKEN');
assertCond($tokLine !== '' && stripos($tokLine, 'HttpOnly') !== false, 'admin/ issues an HttpOnly ST_ADMIN_TOKEN cookie');
$adminToken = cookiesFrom($rLogin['headers'])['ST_ADMIN_TOKEN'] ?? '';
assertCond(preg_match('/^[a-f0-9]{64}$/', $adminToken) === 1, 'session token is a 256-bit random value');
$tokenHash = hash('sha256', $adminToken);
$storedHash = (string) $pdoTest->query("SELECT token_hash FROM speedtest_admin_sessions WHERE token_hash = '" . $tokenHash . "'")->fetchColumn();
assertCond($storedHash === $tokenHash && $pdoTest->query("SELECT COUNT(*) FROM speedtest_admin_sessions WHERE token_hash = '" . $adminToken . "'")->fetchColumn() == 0, 'only the SHA-256 of the session token is stored in the database');
$authH = ['Cookie: ST_ADMIN_TOKEN=' . $adminToken];

$rOv = httpRequest('GET', '/admin/?tab=overview', $authH);
assertCond($rOv['status'] === 200 && str_contains($rOv['body'], 'Genel Bakış') && str_contains($rOv['body'], 'trafficChart'), 'admin/ overview tab renders dashboard');
$rTests = httpRequest('GET', '/admin/?tab=tests', $authH);
assertCond($rTests['status'] === 200 && str_contains($rTests['body'], '245.67'), 'admin/ tests tab lists the recorded telemetry result');
$rSec = httpRequest('GET', '/admin/?tab=security', $authH);
assertCond($rSec['status'] === 200 && str_contains($rSec['body'], 'pbkdf2_tester'), 'admin/ security tab lists admin accounts');
$rSys = httpRequest('GET', '/admin/?tab=system', $authH);
assertCond($rSys['status'] === 200 && str_contains($rSys['body'], PHP_VERSION), 'admin/ system tab reports the PHP version');
$rEn = httpRequest('GET', '/admin/?tab=overview&lang=en', $authH);
assertCond(str_contains($rEn['body'], 'Overview'), 'admin/ English UI is available');

$rCsv = httpRequest('GET', '/admin/?action=export_csv', $authH);
assertCond(str_contains(implode(',', $rCsv['headers']['content-type'] ?? []), 'text/csv') && str_contains($rCsv['body'], '245.67'), 'admin/ exports records as CSV');

preg_match('/name="csrf_token" value="([a-f0-9]{64})"/', $rTests['body'], $adminCsrfMatch);
$adminCsrf = $adminCsrfMatch[1] ?? '';
assertCond($adminCsrf !== '', 'admin/ pages carry a per-session CSRF token');
$postH = array_merge($authH, ['Content-Type: application/x-www-form-urlencoded']);

$rBadCsrf = httpRequest('POST', '/admin/?tab=tests', $postH, http_build_query(['action' => 'delete_test', 'id' => $recordId, 'csrf_token' => str_repeat('0', 64)]));
assertCond($rBadCsrf['status'] === 403, 'admin/ rejects state-changing POST with a wrong CSRF token');

$rUnlock = httpRequest('POST', '/admin/?tab=security', $postH, http_build_query(['action' => 'unlock_ip', 'ip' => $lockIp, 'csrf_token' => $adminCsrf]));
assertCond($rUnlock['status'] === 303, 'admin/ unlocks a locked IP address');
$rAfterUnlock = loginPost('admin', 'StrongTestSecret123', $preCookie, $preCsrf, $lockIp);
assertCond($rAfterUnlock['status'] === 303, 'unlocked IP can sign in again');

$rAudit = httpRequest('POST', '/admin/?tab=system', $postH, http_build_query(['action' => 'cleanup_tests', 'mode' => 'audit', 'csrf_token' => $adminCsrf]));
assertCond($rAudit['status'] === 303, 'admin/ maintenance cleanup works');

$rDel = httpRequest('POST', '/admin/?tab=tests', $postH, http_build_query(['action' => 'delete_test', 'id' => $recordId, 'csrf_token' => $adminCsrf]));
assertCond($rDel['status'] === 303 && str_contains(implode(',', $rDel['headers']['location'] ?? []), 'flash=deleted'), 'admin/ deletes a test record');
$rGone = httpRequest('GET', '/results/json.php?id=' . rawurlencode($testId));
assertCond($rGone['body'] === '{}', 'deleted test record is gone');

$rOut = httpRequest('POST', '/admin/', $postH, http_build_query(['action' => 'logout', 'csrf_token' => $adminCsrf]));
assertCond($rOut['status'] === 303, 'admin/ logout redirects');
$rAfterOut = httpRequest('GET', '/admin/?tab=overview', $authH);
assertCond(str_contains($rAfterOut['body'], 'name="password"') && !str_contains($rAfterOut['body'], 'id="trafficChart"'), 'revoked session token no longer grants access');

// Lockout cannot be bypassed by forging the client-controlled (left) part of X-Forwarded-For
$fresh = httpRequest('GET', '/admin/');
$preCookie = cookiesFrom($fresh['headers'])['ST_CSRF_PRE'] ?? '';
preg_match('/name="csrf_token" value="([a-f0-9]{64})"/', $fresh['body'], $freshCsrf);
$preCsrf = $freshCsrf[1] ?? '';
$statuses = [];
for ($i = 1; $i <= 6; $i++) {
    $statuses[] = loginPost('forged_xff', 'wrong', $preCookie, $preCsrf, "8.8.4.{$i}, 9.9.9.9")['status'];
}
assertCond($statuses[0] === 200 && $statuses[5] === 429, 'forged X-Forwarded-For prefixes do not bypass the IP lock: ' . implode(',', $statuses));

// Rotating real addresses hits the per-username lock, but an address that signed in before is not shut out
$knownIp = '1.0.0.1';
assertCond(loginPost('admin', 'StrongTestSecret123', $preCookie, $preCsrf, $knownIp)['status'] === 303, 'admin signs in from a known IP');
$statuses = [];
for ($i = 1; $i <= 21; $i++) {
    $statuses[] = loginPost('admin', 'wrong', $preCookie, $preCsrf, "8.8.8.{$i}")['status'];
}
assertCond($statuses[0] === 200 && $statuses[20] === 429, 'rotating IPs hits the per-username lock');
assertCond(loginPost('admin', 'StrongTestSecret123', $preCookie, $preCsrf, '8.8.9.1')['status'] === 429, 'username lock applies to unknown IPs even with the right password');
assertCond(loginPost('admin', 'StrongTestSecret123', $preCookie, $preCsrf, $knownIp)['status'] === 303, 'known IP can still sign in during a username lock');

// Unknown usernames must take as long as wrong passwords, or response times reveal which accounts exist
$medianMs = static function (string $user, string $ipPrefix) use ($preCookie, $preCsrf): float {
    $times = [];
    for ($i = 1; $i <= 9; $i++) {
        $start = microtime(true);
        loginPost($user, 'wrong', $preCookie, $preCsrf, $ipPrefix . $i);
        $times[] = (microtime(true) - $start) * 1000;
    }
    sort($times);
    return $times[4];
};
$pdoTest->prepare('INSERT INTO speedtest_admins (username, password_hash, created_at, updated_at) VALUES (?, ?, ?, ?)')
    ->execute(['timing_tester', password_hash('irrelevant', defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT), time(), time()]);
$existing = $medianMs('timing_tester', '8.8.12.');
$unknown = $medianMs('no_such_user', '8.8.13.');
assertCond(max($existing, $unknown) < 1.8 * min($existing, $unknown), sprintf('login time does not reveal whether a username exists (%.0f / %.0f ms)', $existing, $unknown));

// Parallel logins must neither fail with "database is locked" nor exceed the attempt limit
function parallelLogins(int $n, string $user, callable $ipFor): array
{
    global $baseUrl, $preCookie, $preCsrf;
    $mh = curl_multi_init();
    $handles = [];
    for ($i = 1; $i <= $n; $i++) {
        $ch = curl_init($baseUrl . '/admin/?op=login');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ['Cookie: ST_CSRF_PRE=' . $preCookie, 'X-Forwarded-For: ' . $ipFor($i)],
            CURLOPT_POSTFIELDS => http_build_query(['username' => $user . $i, 'password' => 'wrong', 'csrf_token' => $preCsrf]),
        ]);
        curl_multi_add_handle($mh, $ch);
        $handles[] = $ch;
    }
    do {
        curl_multi_exec($mh, $running);
        curl_multi_select($mh, 0.2);
    } while ($running > 0);
    $codes = [];
    foreach ($handles as $ch) {
        $codes[] = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_multi_remove_handle($mh, $ch);
    }
    return array_count_values($codes);
}
$codes = parallelLogins(24, 'parallel', static fn (int $i): string => "8.8.10.{$i}");
assertCond($codes === [200 => 24], '24 parallel logins all complete: ' . json_encode($codes));
$codes = parallelLogins(24, 'burst', static fn (int $i): string => '8.8.11.1');
$tried = (int) $pdoTest->query("SELECT COUNT(*) FROM speedtest_login_attempts WHERE ip_address = '8.8.11.1'")->fetchColumn();
assertCond($tried === 5 && !isset($codes[500]), "a parallel burst from one IP gets only 5 password checks: {$tried} " . json_encode($codes));

// Broken text must neither be lost nor cause an error page
$rBroken = httpRequest('POST', '/results/telemetry.php', ['User-Agent: Bad' . "\xFF\xC3", 'X-Forwarded-For: 8.8.21.1'], http_build_query(['dl' => '1', 'ul' => '1', 'ispinfo' => "a\0b\xFFc"]));
assertCond($rBroken['status'] === 200, 'a result with invalid UTF-8 is stored');
assertCond(loginPost("adm\xFFin\0", 'wrong', $preCookie, $preCsrf, '8.8.21.2')['status'] === 200, 'a login name with invalid UTF-8 is just a wrong login');

// ISP lookups are answered from the cache, so that they cannot use up the ipinfo.io quota
$lookupDir = sys_get_temp_dir() . '/speedtest_lookup_' . substr(hash('sha256', realpath(__DIR__ . '/../backend')), 0, 16);
if (!is_dir($lookupDir)) {
    mkdir($lookupDir, 0700);
}
file_put_contents($lookupDir . '/' . hash('sha256', '8.8.22.1'), '{"org":"AS64500 Cached ISP","country":"TR","loc":"41.0,29.0"}');
file_put_contents($lookupDir . '/' . hash('sha256', 'server'), '{"loc":"39.9,32.8"}');
$cachedIp = json_decode(httpRequest('GET', '/backend/getIP.php?isp=true&distance=km&lang=tr', ['X-Forwarded-For: 8.8.22.1'])['body'], true);
assertCond(preg_match('/^8\.8\.22\.1 - Cached ISP, TR \(3[2-6]0 km\)$/', $cachedIp['processedString'] ?? '') === 1 && ($cachedIp['rawIspInfo']['ip'] ?? '') === '8.8.22.1', 'ISP and distance come from the cache: ' . ($cachedIp['processedString'] ?? ''));

// Login attempts contain IP addresses and are removed after 30 days without anyone pressing a button
$pdoTest->exec("INSERT INTO speedtest_login_attempts (ip_address, username, success, attempted_at) VALUES ('192.0.2.77', 'old', 0, " . (time() - 31 * 86400) . ')');
$pdoTest->exec("DELETE FROM speedtest_settings WHERE setting_key = 'retention_last_run'");
httpRequest('POST', '/results/telemetry.php', ['Content-Type: application/x-www-form-urlencoded', 'X-Forwarded-For: 8.8.20.1'], $postFields);
assertCond((int) $pdoTest->query("SELECT COUNT(*) FROM speedtest_login_attempts WHERE ip_address = '192.0.2.77'")->fetchColumn() === 0, 'login attempts older than 30 days are deleted automatically');
assertCond((int) $pdoTest->query('SELECT COUNT(*) FROM speedtest_login_attempts')->fetchColumn() > 0, 'recent login attempts are kept');

// 6. Verify XSS escaping in docker/standalone.php and docker/frontend.php
foreach (['docker/standalone.php', 'docker/frontend.php'] as $dockerEntry) {
    $tmpCopy = sys_get_temp_dir() . '/test_' . basename($dockerEntry);
    copy(__DIR__ . '/../' . $dockerEntry, $tmpCopy);
    copy(__DIR__ . '/../index.html', sys_get_temp_dir() . '/index.html');
    copy(__DIR__ . '/../social_meta.php', sys_get_temp_dir() . '/social_meta.php');
    $cmd = sprintf('TITLE=%s php %s', escapeshellarg('</script><script>alert("xss")</script>'), escapeshellarg($tmpCopy));
    $out = (string) shell_exec($cmd);
    assertCond(!str_contains($out, '<script>alert("xss")</script>') && str_contains($out, '\u003Cscript\u003E'), "{$dockerEntry} neutralizes XSS payloads in environment variables");
}

// 7. Assert ZERO PHP warnings, notices, or deprecations in server error log
if (file_exists($errorLogFile)) {
    $errContents = trim((string) file_get_contents($errorLogFile));
    // Filter out built-in PHP CLI server connection logs ("[200]: GET ..." or "Accepted"/"Closing")
    $realErrors = array_filter(explode("\n", $errContents), static function (string $line): bool {
        return preg_match('/\b(Deprecated|Warning|Notice|Fatal error|Parse error|Uncaught)\b/i', $line) === 1;
    });
    assertCond(count($realErrors) === 0, 'Zero PHP deprecations, warnings, notices, or errors in server log' . (count($realErrors) ? ': ' . implode(' | ', $realErrors) : ''));
}

echo "\nALL PHP " . PHP_VERSION . " API, SECURITY & CONSISTENCY CHECKS PASSED!\n";
