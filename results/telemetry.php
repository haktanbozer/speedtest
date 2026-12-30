<?php
declare(strict_types=1);

require_once __DIR__ . '/telemetry_db.php';
require_once __DIR__ . '/../backend/getIP_util.php';

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0, s-maxage=0');
header('Cache-Control: post-check=0, pre-check=0', false);
header('Pragma: no-cache');

if (isset($_GET['cors'])) {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: POST, OPTIONS');
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($method !== 'POST') {
    http_response_code(405);
    header('Allow: POST, OPTIONS');
    exit;
}

function sanitizeBoundedString($val, int $maxBytes): string
{
    if (!is_string($val)) {
        return '';
    }
    // Databases refuse rows with invalid UTF-8 or NUL characters
    return mb_strcut(str_replace("\0", '', mb_scrub($val, 'UTF-8')), 0, $maxBytes, 'UTF-8');
}

function sanitizeMetric($val): string
{
    if (!is_string($val) && !is_numeric($val)) {
        return '0.00';
    }
    $str = trim((string) $val);
    if ($str === 'Fail') {
        return 'Fail';
    }
    if (!is_numeric($str)) {
        return '0.00';
    }
    $num = max(0.0, min(1000000.0, (float) $str));
    return number_format($num, 2, '.', '');
}

$ip = getClientIp();
if (!isWithinTelemetryRateLimit($ip, (int) appSetting('rate_limit'))) {
    http_response_code(429);
    header('Retry-After: ' . (3600 - time() % 3600));
    exit;
}
$ispinfo = sanitizeBoundedString($_POST['ispinfo'] ?? '', 4096);
$extra = sanitizeBoundedString($_POST['extra'] ?? '', 2048);
$ua = sanitizeBoundedString($_SERVER['HTTP_USER_AGENT'] ?? '', 512);
$lang = sanitizeBoundedString($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '', 128);
$dl = sanitizeMetric($_POST['dl'] ?? '');
$ul = sanitizeMetric($_POST['ul'] ?? '');
$ping = sanitizeMetric($_POST['ping'] ?? '');
$jitter = sanitizeMetric($_POST['jitter'] ?? '');
$log = sanitizeBoundedString($_POST['log'] ?? '', 65536);

if (appSetting('redact_ip') === 'true') {
    $ip = '0.0.0.0';
    $ipv4_regex = '/(?:(?:25[0-5]|2[0-4][0-9]|[01]?[0-9][0-9]?)\.){3}(?:25[0-5]|2[0-4][0-9]|[01]?[0-9][0-9]?)/';
    $ipv6_regex = '/(([0-9a-fA-F]{1,4}:){7,7}[0-9a-fA-F]{1,4}|([0-9a-fA-F]{1,4}:){1,7}:|([0-9a-fA-F]{1,4}:){1,6}:[0-9a-fA-F]{1,4}|([0-9a-fA-F]{1,4}:){1,5}(:[0-9a-fA-F]{1,4}){1,2}|([0-9a-fA-F]{1,4}:){1,4}(:[0-9a-fA-F]{1,4}){1,3}|([0-9a-fA-F]{1,4}:){1,3}(:[0-9a-fA-F]{1,4}){1,4}|([0-9a-fA-F]{1,4}:){1,2}(:[0-9a-fA-F]{1,4}){1,5}|[0-9a-fA-F]{1,4}:((:[0-9a-fA-F]{1,4}){1,6})|:((:[0-9a-fA-F]{1,4}){1,7}|:)|fe80:(:[0-9a-fA-F]{0,4}){0,4}%[0-9a-zA-Z]{1,}|::(ffff(:0{1,4}){0,1}:){0,1}((25[0-5]|(2[0-4]|1{0,1}[0-9]){0,1}[0-9])\.){3,3}(25[0-5]|(2[0-4]|1{0,1}[0-9]){0,1}[0-9])|([0-9a-fA-F]{1,4}:){1,4}:((25[0-5]|(2[0-4]|1{0,1}[0-9]){0,1}[0-9])\.){3,3}(25[0-5]|(2[0-4]|1{0,1}[0-9]){0,1}[0-9]))/';
    $hostname_regex = '/"hostname":"([^\\\\"]|\\\\")*"/';
    $ispinfo = (string) preg_replace($ipv4_regex, '0.0.0.0', $ispinfo);
    $ispinfo = (string) preg_replace($ipv6_regex, '0.0.0.0', $ispinfo);
    $ispinfo = (string) preg_replace($hostname_regex, '"hostname":"REDACTED"', $ispinfo);
    $log = (string) preg_replace($ipv4_regex, '0.0.0.0', $log);
    $log = (string) preg_replace($ipv6_regex, '0.0.0.0', $log);
    $log = (string) preg_replace($hostname_regex, '"hostname":"REDACTED"', $log);
}

$id = insertSpeedtestUser($ip, $ispinfo, $extra, $ua, $lang, $dl, $ul, $ping, $jitter, $log);
if ($id === false) {
    http_response_code(500);
    exit(1);
}

header('Content-Type: text/plain; charset=utf-8');
echo 'id ' . $id;

$pdo = getPdo();
if ($pdo instanceof PDO) {
    runRetention($pdo);
}
