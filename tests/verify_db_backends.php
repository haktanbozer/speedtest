<?php
declare(strict_types=1);

/**
 * Exercises telemetry and the admin panel over HTTP against whichever database the server is configured for
 * (MySQL, PostgreSQL or SQLite). Needs an empty database and ADMIN_PASSWORD=StrongTestSecret123 on the server.
 */

$baseUrl = getenv('TEST_BASE_URL') ?: 'http://127.0.0.1:8080';
$cookies = [];

function check(bool $ok, string $message): void
{
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $message . "\n";
    if (!$ok) {
        exit(1);
    }
}

/**
 * @param array<string,mixed>|null $post
 * @return array{0:int,1:string}
 */
function request(string $path, ?array $post = null, string $ip = '9.9.9.1'): array
{
    global $baseUrl, $cookies;
    $ch = curl_init($baseUrl . $path);
    $pairs = [];
    foreach ($cookies as $name => $value) {
        $pairs[] = $name . '=' . $value;
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['X-Forwarded-For: ' . $ip, 'Cookie: ' . implode('; ', $pairs)],
        CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$cookies): int {
            if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $line, $m) === 1) {
                $cookies[$m[1]] = $m[2];
            }
            return strlen($line);
        },
    ]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = (string) curl_exec($ch);
    return [(int) curl_getinfo($ch, CURLINFO_HTTP_CODE), $body];
}

function csrfFrom(string $html): string
{
    return preg_match('/name="csrf_token" value="([a-f0-9]{64})"/', $html, $m) === 1 ? $m[1] : '';
}

[$status, $body] = request('/results/telemetry.php', ['dl' => '123.45', 'ul' => '50', 'ping' => '5', 'jitter' => '1']);
check($status === 200 && preg_match('/^id (\w+)$/', trim($body), $m) === 1, 'result is stored: ' . trim($body));
$id = $m[1];
check(strpos(request('/results/json.php?id=' . $id)[1], '"download":"123"') !== false, 'result can be read back');

[, $login] = request('/admin/');
[$status] = request('/admin/?op=login', ['username' => 'admin', 'password' => 'StrongTestSecret123', 'csrf_token' => csrfFrom($login)]);
check($status === 303, 'admin signs in');

$complete = static fn (string $html): bool => strpos($html, '</html>') !== false;
$today = (new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul')))->format('Y-m-d');
foreach ([
    'overview' => 'tab=overview',
    'large numeric search' => 'tab=tests&q=9999999999',
    'text search' => 'tab=tests&q=zzz',
    'impossible date' => 'tab=tests&df=2026-02-31&dt=9999-99-99',
    'security tab' => 'tab=security',
    'system tab' => 'tab=system',
] as $label => $query) {
    [$status, $html] = request('/admin/?' . $query);
    check($status === 200 && $complete($html), $label . ' renders completely');
}
[, $html] = request("/admin/?tab=tests&df={$today}&dt={$today}");
check(strpos($html, '123.45') !== false, 'filtering by the local date finds a record stored just now');
$hour = (new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul')))->format('Y-m-d H:');
check(strpos($html, $hour) !== false, 'record times are shown in the display time zone');

[$status, $csv] = request('/admin/?action=export_csv');
check($status === 200 && strpos($csv, '123.45') !== false, 'CSV export contains the record');

$csrf = csrfFrom($html);
foreach (['failed', 'older_than', 'audit'] as $mode) {
    check(request('/admin/?tab=system', ['action' => 'cleanup_tests', 'mode' => $mode, 'days' => 30, 'csrf_token' => $csrf])[0] === 303, "cleanup '{$mode}' works");
}

$codes = [];
for ($i = 1; $i <= 61; $i++) {
    // A different IPv6 address of the same /64 network each time
    $codes[] = request('/results/telemetry.php', ['dl' => '1', 'ul' => '1'], '2a00:1450:4001:80b::' . dechex($i))[0];
}
check(array_slice($codes, 0, 60) === array_fill(0, 60, 200) && $codes[60] === 429, 'submissions above 60 per hour from one network are refused');
check(request('/results/telemetry.php', ['dl' => '1', 'ul' => '1'], '9.9.9.2')[0] === 200, 'other clients are not affected by the limit');

echo "\nDATABASE BACKEND CHECKS PASSED\n";
