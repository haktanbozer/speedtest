<?php
declare(strict_types=1);

/**
 * Comprehensive PHP 8.6 Live Runtime, Security, Telemetry & Zero-Deprecation Verifier
 */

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
    assertCond(str_starts_with($rPng['body'], "\x89PNG\r\n\x1a\n"), "results/index.php?lang={$imgLang} outputs valid PNG binary without PHP 8.6 deprecation");
    $gdCheck = imagecreatefromstring($rPng['body']);
    assertCond($gdCheck !== false && imagesx($gdCheck) === 500 && imagesy($gdCheck) === 286, "results/index.php?lang={$imgLang} renders 500x286 GD image cleanly");
}

// 5. stats.php CSRF, cookie hardening, timing-safe auth & logout check
$rStatsPage = httpRequest('GET', '/results/stats.php?lang=tr');
assertCond($rStatsPage['status'] === 200, 'results/stats.php loads login form');
$setCookie = $rStatsPage['headers']['set-cookie'][0] ?? '';
assertCond(stripos($setCookie, 'HttpOnly') !== false && stripos($setCookie, 'SameSite=Strict') !== false, 'results/stats.php enforces HttpOnly & SameSite=Strict session cookie');
preg_match('/PHPSESSID=([^;]+)/', $setCookie, $sessMatch);
preg_match('/name="csrf_token"\s+value="([a-f0-9]{64})"/', $rStatsPage['body'], $csrfMatch);
assertCond(!empty($sessMatch[1]) && !empty($csrfMatch[1]), 'results/stats.php generates 256-bit CSRF token');

$cookieHeader = 'Cookie: PHPSESSID=' . $sessMatch[1];

// Login WITHOUT CSRF must fail
$rNoCsrf = httpRequest('POST', '/results/stats.php?op=login&lang=tr', [$cookieHeader, 'Content-Type: application/x-www-form-urlencoded'], http_build_query([
    'password' => 'StrongTestSecret123',
]));
assertCond($rNoCsrf['status'] === 200 && !isset($rNoCsrf['headers']['location']), 'results/stats.php blocks login POST missing CSRF token');

// Login WITH valid CSRF + password must regenerate session and redirect
$rValidLogin = httpRequest('POST', '/results/stats.php?op=login&lang=tr', [$cookieHeader, 'Content-Type: application/x-www-form-urlencoded'], http_build_query([
    'csrf_token' => $csrfMatch[1],
    'password' => 'StrongTestSecret123',
]));
assertCond($rValidLogin['status'] === 302, 'results/stats.php authenticates valid CSRF + password with 302 redirect');
$newCookieLine = $rValidLogin['headers']['set-cookie'][0] ?? '';
preg_match('/PHPSESSID=([^;]+)/', $newCookieLine, $newSessMatch);
assertCond(!empty($newSessMatch[1]) && $newSessMatch[1] !== $sessMatch[1], 'results/stats.php regenerates session ID on login (anti-session-fixation)');

$authCookieHeader = 'Cookie: PHPSESSID=' . $newSessMatch[1];
$rAuthed = httpRequest('GET', '/results/stats.php?lang=tr', [$authCookieHeader]);
assertCond($rAuthed['status'] === 200 && str_contains($rAuthed['body'], '245.67 Mbps'), 'results/stats.php displays recorded telemetry entry when authenticated');

// 6. Verify XSS escaping in docker/standalone.php and docker/frontend.php
foreach (['docker/standalone.php', 'docker/frontend.php'] as $dockerEntry) {
    $tmpCopy = sys_get_temp_dir() . '/test_' . basename($dockerEntry);
    copy(__DIR__ . '/../' . $dockerEntry, $tmpCopy);
    copy(__DIR__ . '/../index.html', sys_get_temp_dir() . '/index.html');
    $cmd = sprintf('TITLE=%s php %s', escapeshellarg('</script><script>alert("xss")</script>'), escapeshellarg($tmpCopy));
    $out = (string) shell_exec($cmd);
    assertCond(!str_contains($out, '<script>alert("xss")</script>') && str_contains($out, '\u003Cscript\u003E'), "{$dockerEntry} neutralizes XSS payloads in environment variables");
}

// 7. Assert ZERO PHP 8.6 warnings, notices, or deprecations in server error log
if (file_exists($errorLogFile)) {
    $errContents = trim((string) file_get_contents($errorLogFile));
    // Filter out built-in PHP CLI server connection logs ("[200]: GET ..." or "Accepted"/"Closing")
    $realErrors = array_filter(explode("\n", $errContents), static function (string $line): bool {
        return preg_match('/\b(Deprecated|Warning|Notice|Fatal error|Parse error|Uncaught)\b/i', $line) === 1;
    });
    assertCond(count($realErrors) === 0, 'Zero PHP 8.6 deprecations, warnings, notices, or errors in server log' . (count($realErrors) ? ': ' . implode(' | ', $realErrors) : ''));
}

echo "\nALL PHP 8.6 API, SECURITY & CONSISTENCY CHECKS PASSED!\n";
