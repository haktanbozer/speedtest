<?php
declare(strict_types=1);

/**
 * Panel settings, test servers, logo, retention and backup over HTTP, on whichever database the server uses.
 * Needs ADMIN_PASSWORD=StrongTestSecret123 on the server. Runs after verify_db_backends.php or on an empty database.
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
 * @return array{0:int,1:string,2:string} status, body and Location header
 */
function request(string $path, ?array $post = null, bool $multipart = false): array
{
    global $baseUrl, $cookies;
    $location = '';
    $pairs = [];
    foreach ($cookies as $name => $value) {
        $pairs[] = $name . '=' . $value;
    }
    $ch = curl_init($baseUrl . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ['X-Forwarded-For: 9.9.8.7', 'Cookie: ' . implode('; ', $pairs), 'Expect:'],
        CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$cookies, &$location): int {
            if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $line, $m) === 1) {
                $cookies[$m[1]] = $m[2];
            } elseif (preg_match('/^Location: (.*)$/i', trim($line), $m) === 1) {
                $location = $m[1];
            }
            return strlen($line);
        },
    ]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $multipart ? $post : http_build_query($post));
    }
    $body = (string) curl_exec($ch);
    return [(int) curl_getinfo($ch, CURLINFO_HTTP_CODE), $body, $location];
}

function csrfFrom(string $html): string
{
    return preg_match('/name="csrf_token" value="([a-f0-9]{64})"/', $html, $m) === 1 ? $m[1] : '';
}

function site(): array
{
    return (array) json_decode(request('/results/site.php')[1], true);
}

function upload(string $bytes, string $name): CURLFile
{
    $file = tempnam(sys_get_temp_dir(), 'st_up');
    file_put_contents($file, $bytes);
    return new CURLFile($file, 'application/octet-stream', $name);
}

function storeResult(string $dl): string
{
    [$status, $body] = request('/results/telemetry.php', ['dl' => $dl, 'ul' => '1', 'ping' => '1', 'jitter' => '1', 'log' => "çok\nsatırlı \"günlük\"", 'ispinfo' => '{"processedString":"198.51.100.7 - Test ISP"}']);
    check($status === 200, "result {$dl} is stored");
    return substr(trim($body), 3);
}

[, $login] = request('/admin/');
[$status] = request('/admin/?op=login', ['username' => 'admin', 'password' => 'StrongTestSecret123', 'csrf_token' => csrfFrom($login)]);
check($status === 303, 'admin signs in');
[$status, $html] = request('/admin/?tab=settings');
$csrf = csrfFrom($html);
check($status === 200 && strpos($html, '</html>') !== false && strpos($html, 'name="timezone"') !== false, 'settings tab renders');

$valid = ['action' => 'save_settings', 'csrf_token' => $csrf, 'site_title' => 'Ağ <b>Testi</b>', 'privacy_email' => 'kvkk@example.com', 'default_lang' => 'en', 'timezone' => 'Asia/Tokyo', 'accent_on' => '1', 'accent_color' => '#112233', 'rate_limit' => '1000', 'retention_days' => '0'];
check(request('/admin/?tab=settings', ['csrf_token' => 'x'] + $valid)[0] === 403, 'settings need a CSRF token');
foreach (['timezone' => 'Mars/Base', 'privacy_email' => 'nope', 'accent_color' => 'red;}', 'retention_days' => '-5', 'rate_limit' => 'abc'] as $key => $bad) {
    request('/admin/?tab=settings', [$key => $bad] + $valid);
}
check(site()['title'] === '' && site()['accent'] === null, 'invalid values are refused and nothing is saved');
check(request('/admin/?tab=settings', $valid)[0] === 303, 'valid settings are saved');
$site = site();
check($site['title'] === 'Ağ <b>Testi</b>' && $site['email'] === 'kvkk@example.com' && $site['lang'] === 'en', 'site.php publishes title, email and language');
check(preg_match('/^#[0-9a-f]{6}$/', $site['accent']['dark']) === 1 && $site['accent']['dark'] !== '#112233' && $site['accent']['light'] === '#112233', 'a dark accent is lightened on the dark theme only');
[$status, $page] = request('/');
check($status === 200 && strpos($page, '<title>Ağ &lt;b&gt;Testi&lt;/b&gt;</title>') !== false && strpos($page, 'og:title" content="Ağ &lt;b&gt;Testi') !== false, 'link preview shows the escaped site title');
check(strpos($page, 'content="' . $baseUrl . '/images/preview.jpg"') !== false && strpos($page, 'og:locale" content="en_US"') !== false, 'link preview has an absolute image address and the site language');
check(strncmp(request('/images/preview.jpg')[1], "\xFF\xD8", 2) === 0, 'preview image exists');
[, $html] = request('/admin/?tab=settings');
check(strpos($html, '<b>Testi') === false && strpos($html, 'Asia/Tokyo') !== false, 'title is escaped in the panel');

$id = storeResult('77.71');
[, $html] = request('/admin/?tab=tests');
$tokyo = (new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:');
check(strpos($html, $tokyo) !== false, 'record times use the time zone chosen in the panel');
check(substr(request('/results/?id=' . $id)[1], 1, 3) === 'PNG', 'result card is drawn with a custom title');

request('/admin/?tab=settings', ['redact_ip' => '1'] + $valid);
storeResult('66.61');
[, $csv] = request('/admin/?action=export_csv');
check(preg_match('/^.*66\.61.*$/m', $csv, $m) === 1 && strpos($m[0], '9.9.8.7') === false && strpos($m[0], '0.0.0.0') !== false, 'IP addresses are masked after enabling it in the panel');
request('/admin/?tab=settings', ['rate_limit' => '1'] + $valid);
check(request('/results/telemetry.php', ['dl' => '1', 'ul' => '1'])[0] === 429, 'the rate limit from the panel is applied');
request('/admin/?tab=settings', $valid);

foreach (['javascript:alert(1)', 'http://a b/', 'https://x.example/"onerror', '../../etc', 'ftp://x.example/'] as $bad) {
    request('/admin/?tab=settings', ['action' => 'save_server', 'csrf_token' => $csrf, 'name' => 'Bad', 'server' => $bad]);
}
$list = site()['servers'];
check(count(array_filter($list, static fn (array $s): bool => preg_match('~^(javascript|ftp|http://a )|"~', $s['server']) === 1)) === 0, 'unsafe server addresses are refused');
foreach (array_reverse(array_keys($list)) as $i) {
    request('/admin/?tab=settings', ['action' => 'delete_server', 'csrf_token' => $csrf, 'index' => $i, 'server' => $list[$i]['server']]);
}
request('/admin/?tab=settings', ['action' => 'save_server', 'csrf_token' => $csrf, 'name' => 'Ankara', 'server' => 'https://hiz2.example.com/backend']);
$list = site()['servers'];
check(count($list) === 2 && $list[0]['server'] === 'backend/' && $list[1]['server'] === 'https://hiz2.example.com/backend/' && $list[1]['dlURL'] === 'garbage.php', 'adding the first server also lists this site');
request('/admin/?tab=settings', ['action' => 'save_server', 'csrf_token' => $csrf, 'index' => '1', 'name' => 'İzmir', 'server' => '//hiz3.example.com:8443/']);
check(array_column(site()['servers'], 'name')[1] === 'İzmir', 'a server can be edited');
request('/admin/?tab=settings', ['action' => 'delete_server', 'csrf_token' => $csrf, 'index' => '1', 'server' => 'backend/']);
check(count(site()['servers']) === 2, 'a stale delete request does not remove another server');

$im = imagecreatetruecolor(60, 20);
ob_start();
imagepng($im);
$png = (string) ob_get_clean();
$logoPost = static fn (string $bytes): array => ['action' => 'upload_logo', 'csrf_token' => $csrf, 'logo' => upload($bytes, 'logo.png')];
request('/admin/?tab=settings', $logoPost('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>'), true);
request('/admin/?tab=settings', $logoPost($png . str_repeat('x', 400000)), true);
check(site()['logo'] === '', 'SVG and oversized logos are refused');
check(request('/admin/?tab=settings', $logoPost($png), true)[0] === 303, 'PNG logo is accepted');
check(request('/' . site()['logo'])[1] === $png, 'logo is served unchanged');

// Result links
check(preg_match('/^[0-9a-f]{16}[0-9a-z]+$/', $id) === 1, 'result links are signed: ' . $id);
$opens = static fn (string $link): bool => strpos(request('/results/json.php?id=' . $link)[1], '"download"') !== false;
$number = base_convert(substr($id, 16), 36, 10);
$forged = ($id[0] === '0' ? '1' : '0') . substr($id, 1);
check($opens($id) && !$opens($number) && !$opens($forged) && !$opens(substr($id, 0, 16) . base_convert((string) ($number - 1), 10, 36)), 'numbers, changed signatures and neighbouring records do not open');
request('/admin/?tab=settings', ['legacy_links' => '1'] + $valid);
check(!$opens($number) && $opens($id), 'allowing old links does not expose new results');
request('/admin/?tab=settings', $valid);
check(strpos(request('/admin/?tab=tests&q=' . $id)[1], '77.71') !== false, 'the panel finds a record by its link ID');

// Download traffic
$download = static function (string $ip) use ($baseUrl): array {
    $ch = curl_init($baseUrl . '/backend/garbage.php?ckSize=100');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => ['X-Forwarded-For: ' . $ip]]);
    $size = strlen((string) curl_exec($ch));
    return [(int) curl_getinfo($ch, CURLINFO_HTTP_CODE), $size];
};
$net = '2a00:1450:' . dechex(random_int(1, 65535)) . ':' . dechex(random_int(1, 65535));
request('/admin/?tab=settings', ['traffic_ip_gb' => '1', 'traffic_daily_gb' => '0'] + $valid);
$sizes = [];
for ($i = 1; $i <= 11; $i++) {
    $sizes[] = $download($net . '::' . $i);
}
$sum = array_sum(array_column($sizes, 1));
check($sizes[8][0] === 200 && $sizes[10][0] === 429 && $sum >= 1000000000 && $sum < 1010000000, 'a network is cut off after 1 GB: ' . $sum);
check($download('8.8.30.' . random_int(1, 254))[0] === 200, 'other clients can still download');
check(preg_match('/(?:Bugünkü trafik|Traffic today): [1-9]/', request('/admin/?tab=settings')[1]) === 1, 'the panel shows the traffic of the day');

// The type is sent because PHP's built-in server, unlike Apache and FPM, loses untyped bodies after a multipart form
$upload = static function (string $ip, string $body, array $headers = []) use ($baseUrl): int {
    $ch = curl_init($baseUrl . '/backend/empty.php');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => array_merge(['X-Forwarded-For: ' . $ip, 'Content-Type: application/octet-stream', 'Expect:'], $headers)]);
    curl_exec($ch);
    return (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
};
check($upload($net . '::1', 'x') === 429 && request('/backend/empty.php')[0] === 200, 'uploads share the limit, pings are never refused');
$other = '2a00:1450:' . dechex(random_int(1, 65535)) . ':' . dechex(random_int(1, 65535)) . '::1';
$body = str_repeat('x', 7000000); // below the default post_max_size
$codes = [];
for ($i = 0; $i < 144; $i++) {
    $codes[] = $upload($other, $body);
}
check(array_unique(array_slice($codes, 0, 143)) === [200] && $codes[143] === 429, 'uploads are refused after exactly 1 GB');
check($download($other)[0] === 429, 'downloads are refused as well then');
request('/admin/?tab=settings', ['traffic_ip_gb' => '0', 'traffic_daily_gb' => '1'] + $valid);
check($download('8.8.31.1')[0] === 429 && $download('10.0.0.5')[0] === 429, 'the daily limit applies to everyone');
request('/admin/?tab=settings', ['traffic_ip_gb' => '20', 'traffic_daily_gb' => '0'] + $valid);
check($download($net . '::1')[0] === 200, 'a raised limit takes effect at once');

[, $backup] = request('/admin/?action=backup');
$plain = (string) gzdecode($backup);
check(strpos($plain, '"format":"speedtest-backup"') !== false && strpos($plain, '77.71') !== false, 'backup contains the results');
check(preg_match('/argon2|\$2y\$|password_hash|install_secret/', $plain) === 0, 'backup contains no password hashes or secrets');
$restore = static fn (string $bytes): array => request('/admin/?tab=system', ['action' => 'restore_backup', 'csrf_token' => $csrf, 'backup' => upload($bytes, 'b.gz')], true);
request('/admin/?tab=system', ['action' => 'cleanup_tests', 'mode' => 'older_than', 'days' => '1', 'csrf_token' => $csrf]);

preg_match_all('/"type":"result","id":(\d+)/', $plain, $m);
request('/admin/?tab=tests', ['action' => 'bulk_delete', 'csrf_token' => $csrf, 'ids' => $m[1]]);
request('/admin/?tab=settings', ['site_title' => 'Changed'] + $valid);
request('/admin/?tab=settings', ['action' => 'remove_logo', 'csrf_token' => $csrf]);
check(site()['logo'] === '', 'logo can be removed');
$cut = gzencode(substr($plain, 0, (int) strrpos($plain, '{"type":"end"')));
check($restore($cut)[0] === 200 && $restore('garbage')[0] === 200 && site()['title'] === 'Changed', 'cut-off and foreign files change nothing');
check(strpos(request('/results/json.php?id=' . $id)[1], '77.7') === false, 'result is gone before the restore');
[$status, , $location] = $restore($backup);
check($status === 303 && strpos($location, 'n=' . count($m[1])) !== false, 'backup restores every result: ' . $location);
check(strpos(request('/results/json.php?id=' . $id)[1], '"download":"77.7"') !== false, 'old result links work again');
check(site()['title'] === 'Ağ <b>Testi</b>' && site()['logo'] !== '' && count(site()['servers']) === 2, 'settings, logo and servers are restored');
[, , $location] = $restore($backup);
check(strpos($location, 'n=0&m=' . count($m[1])) !== false, 'restoring twice adds nothing');
$newId = storeResult('55.51');
check($newId !== $id, 'new results get a free ID after a restore');

// Results that are ten days old, brought in through a backup
$old = gmdate('Y-m-d H:i:s', time() - 10 * 86400);
$restore("{\"format\":\"speedtest-backup\",\"version\":1}\n{\"type\":\"result\",\"id\":900001,\"timestamp\":\"{$old}\",\"dl\":\"44.41\"}\n{\"type\":\"end\"}\n");
request('/admin/?tab=settings', ['retention_days' => '30'] + $valid);
check(strpos(request('/admin/?action=export_csv')[1], '44.41') !== false, 'records within the retention period are kept');
request('/admin/?tab=settings', ['retention_days' => '5'] + $valid);
request('/admin/?tab=settings');
[, $csv] = request('/admin/?action=export_csv');
check(strpos($csv, '44.41') === false && strpos($csv, '55.51') !== false, 'records past the retention period are deleted, newer ones stay');
check(site()['retentionDays'] === 5, 'the privacy policy can show the retention period');

// Leave the site as it was for the suites that follow
request('/admin/?tab=settings', ['site_title' => '', 'privacy_email' => '', 'default_lang' => '', 'timezone' => 'Europe/Istanbul', 'rate_limit' => '60', 'accent_on' => null, 'retention_days' => '0'] + $valid);
request('/admin/?tab=settings', ['action' => 'remove_logo', 'csrf_token' => $csrf]);
for ($i = 1; $i >= 0; $i--) {
    request('/admin/?tab=settings', ['action' => 'delete_server', 'csrf_token' => $csrf, 'index' => $i, 'server' => site()['servers'][$i]['server']]);
}
check(site()['title'] === '' && site()['servers'] === [], 'everything can be reset');

echo "\nSETTINGS AND BACKUP CHECKS PASSED\n";
