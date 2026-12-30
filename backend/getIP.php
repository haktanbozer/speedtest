<?php
declare(strict_types=1);

error_reporting(0);

define('API_KEY_FILE', __DIR__ . '/getIP_ipInfo_apikey.php');
const LOOKUP_TTL = 86400;
const FAILED_LOOKUP_TTL = 300;

require_once __DIR__ . '/getIP_util.php';

function getRequestedLang(): string
{
    $lang = strtolower((string) ($_GET['lang'] ?? 'tr'));
    return $lang === 'en' ? 'en' : 'tr';
}

function getLocalOrPrivateIpInfo(string $ip, string $lang = 'tr'): ?string
{
    $isEn = ($lang === 'en');

    if ($ip === '::1') {
        return $isEn ? 'Localhost IPv6' : 'Yerel Sunucu (IPv6)';
    }
    if (stripos($ip, 'fe80:') === 0) {
        return $isEn ? 'Link-local IPv6' : 'Bağlantı-Yerel Ağ (IPv6)';
    }
    if (stripos($ip, 'fc') === 0 || stripos($ip, 'fd') === 0) {
        return $isEn ? 'Private Network IPv6' : 'Özel Ağ (IPv6)';
    }
    if (strpos($ip, '127.') === 0) {
        return $isEn ? 'Localhost IPv4' : 'Yerel Sunucu (IPv4)';
    }
    if (
        strpos($ip, '10.') === 0
        || preg_match('/^172\.(1[6-9]|2\d|3[01])\./', $ip) === 1
        || strpos($ip, '192.168.') === 0
    ) {
        return $isEn ? 'Private Network / Cloud (IPv4)' : 'Özel Ağ / Bulut Ortamı (IPv4)';
    }
    if (strpos($ip, '169.254.') === 0) {
        return $isEn ? 'Link-local IPv4' : 'Bağlantı-Yerel Ağ (IPv4)';
    }

    return null;
}

function getIpInfoTokenString(): string
{
    $envKey = getenv('IPINFO_APIKEY');
    if (is_string($envKey) && trim($envKey) !== '') {
        return '?token=' . rawurlencode(trim($envKey));
    }

    if (!file_exists(API_KEY_FILE) || !is_readable(API_KEY_FILE)) {
        return '';
    }

    $IPINFO_APIKEY = '';
    require API_KEY_FILE;

    if (!is_string($IPINFO_APIKEY) || trim($IPINFO_APIKEY) === '') {
        return '';
    }

    return '?token=' . rawurlencode(trim($IPINFO_APIKEY));
}

function fetchJsonWithTimeout(string $url, float $timeoutSeconds = 2.5): ?array
{
    // Many hosts turn off allow_url_fopen, so curl comes first
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => (int) ($timeoutSeconds * 1000),
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_USERAGENT => 'LibreSpeed-Modern/2.0',
        ]);
        $json = curl_exec($ch);
    } else {
        $json = @file_get_contents($url, false, stream_context_create([
            'http' => [
                'timeout' => $timeoutSeconds,
                'ignore_errors' => true,
                'header' => "Accept: application/json\r\nUser-Agent: LibreSpeed-Modern/2.0\r\n",
            ],
        ]));
    }
    $data = is_string($json) ? json_decode($json, true) : null;
    return is_array($data) ? $data : null;
}

/**
 * Asks ipinfo.io at most once a day for the same subject, because the free quota is limited and anybody can call this
 * script. Failures are remembered for a few minutes. $isUseful tells a real answer from an error message.
 */
function cachedLookup(string $subject, string $url, callable $isUseful): ?array
{
    $dir = privateTempDir('lookup');
    $file = $dir === null ? null : $dir . '/' . hash('sha256', $subject);
    if ($file !== null) {
        $age = time() - (int) @filemtime($file);
        $cached = $age < LOOKUP_TTL ? json_decode((string) @file_get_contents($file), true) : null;
        if (is_array($cached) && ($cached !== [] || $age < FAILED_LOOKUP_TTL)) {
            return $cached === [] ? null : $cached;
        }
    }
    $data = fetchJsonWithTimeout($url);
    if ($data !== null && !$isUseful($data)) {
        $data = null;
    }
    // The cache holds no address, only what is known about it
    unset($data['ip'], $data['hostname']);
    if ($file !== null) {
        @file_put_contents($file, json_encode($data ?? []), LOCK_EX);
        if (random_int(1, 50) === 1) {
            deleteOldFiles($dir, LOOKUP_TTL);
        }
    }
    return $data;
}

function isValidCoordinatePair(string $loc): bool
{
    return preg_match('/^-?\d+(?:\.\d+)?,-?\d+(?:\.\d+)?$/', $loc) === 1;
}

function getIspInfo(string $ip): ?array
{
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return null;
    }

    // One IPv6 customer has at least a /64 network
    $packed = (string) inet_pton($ip);
    $subject = strlen($packed) === 16 ? bin2hex(substr($packed, 0, 8)) : $ip;
    $info = cachedLookup($subject, 'https://ipinfo.io/' . rawurlencode($ip) . '/json' . getIpInfoTokenString(), static function (array $d): bool {
        return isset($d['org']) || isset($d['loc']);
    });
    return $info === null ? null : ['ip' => $ip] + $info;
}

function getIsp(?array $rawIspInfo, string $lang = 'tr'): string
{
    if (
        !is_array($rawIspInfo)
        || !isset($rawIspInfo['org'])
        || !is_string($rawIspInfo['org'])
        || trim($rawIspInfo['org']) === ''
    ) {
        return $lang === 'en' ? 'Unknown ISP' : 'Bilinmeyen İSS';
    }

    return (string) preg_replace('/^AS\d+\s+/', '', trim($rawIspInfo['org']));
}

function getServerLocation(): ?string
{
    $isUseful = static fn (array $d): bool => isset($d['loc']) && is_string($d['loc']) && isValidCoordinatePair($d['loc']);
    $details = cachedLookup('server', 'https://ipinfo.io/json' . getIpInfoTokenString(), $isUseful);
    return $details === null ? null : $details['loc'];
}

function distanceKm(float $latFrom, float $lonFrom, float $latTo, float $lonTo): float
{
    $rad = M_PI / 180.0;
    $theta = $lonFrom - $lonTo;
    $dist = sin($latFrom * $rad) * sin($latTo * $rad)
        + cos($latFrom * $rad) * cos($latTo * $rad) * cos($theta * $rad);

    // Clamp to [-1, 1] to prevent acos() NaN due to floating-point inaccuracy
    $dist = max(-1.0, min(1.0, $dist));

    return acos($dist) / $rad * 60.0 * 1.853;
}

function getDistance(?array $rawIspInfo): ?string
{
    if (
        !is_array($rawIspInfo)
        || !isset($rawIspInfo['loc'])
        || !is_string($rawIspInfo['loc'])
        || !isValidCoordinatePair($rawIspInfo['loc'])
        || !isset($_GET['distance'])
        || !in_array($_GET['distance'], ['mi', 'km'], true)
    ) {
        return null;
    }

    $unit = $_GET['distance'];
    $serverLocation = getServerLocation();
    if ($serverLocation === null) {
        return null;
    }

    [$clientLat, $clientLon] = array_map('floatval', explode(',', $rawIspInfo['loc']));
    [$serverLat, $serverLon] = array_map('floatval', explode(',', $serverLocation));

    $dist = distanceKm($clientLat, $clientLon, $serverLat, $serverLon);

    if ($unit === 'mi') {
        $dist /= 1.609344;
        $rounded = round($dist, -1);
        return ($rounded < 15 ? '<15' : (string) $rounded) . ' mi';
    }

    $rounded = round($dist, -1);
    return ($rounded < 20 ? '<20' : (string) $rounded) . ' km';
}

function sendHeaders(): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');

    if (isset($_GET['cors'])) {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    }

    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0, s-maxage=0');
    header('Cache-Control: post-check=0, pre-check=0', false);
    header('Pragma: no-cache');
}

function sendResponse(
    string $ip,
    ?string $ipInfo = null,
    ?string $distance = null,
    ?array $rawIspInfo = null
): void {
    $processedString = $ip;
    if (is_string($ipInfo) && $ipInfo !== '') {
        $processedString .= ' - ' . $ipInfo;
    }

    if (is_array($rawIspInfo) && isset($rawIspInfo['country']) && is_string($rawIspInfo['country'])) {
        $processedString .= ', ' . $rawIspInfo['country'];
    }
    if (is_string($distance) && $distance !== '') {
        $processedString .= ' (' . $distance . ')';
    }

    sendHeaders();
    echo json_encode(
        [
            'processedString' => $processedString,
            'rawIspInfo' => $rawIspInfo ?: '',
        ],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    sendHeaders();
    http_response_code(204);
    exit;
}

$lang = getRequestedLang();
$ip = getClientIp();

$localIpInfo = getLocalOrPrivateIpInfo($ip, $lang);
if ($localIpInfo !== null) {
    sendResponse($ip, $localIpInfo);
    exit;
}

if (!isset($_GET['isp'])) {
    sendResponse($ip);
    exit;
}

$rawIspInfo = getIspInfo($ip);
$isp = getIsp($rawIspInfo, $lang);
$distance = getDistance($rawIspInfo);

sendResponse($ip, $isp, $distance, $rawIspInfo);
