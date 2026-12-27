<?php
declare(strict_types=1);

error_reporting(0);

define('API_KEY_FILE', __DIR__ . '/getIP_ipInfo_apikey.php');
define('SERVER_LOCATION_CACHE_FILE', rtrim(sys_get_temp_dir(), '/\\') . '/speedtest_server_loc.json');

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
    $ctx = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => $timeoutSeconds,
            'ignore_errors' => true,
            'header' => "Accept: application/json\r\nUser-Agent: LibreSpeed-Modern/2.0\r\n",
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ]);

    $json = @file_get_contents($url, false, $ctx);
    if (!is_string($json) || $json === '') {
        return null;
    }

    $data = json_decode($json, true);
    return is_array($data) ? $data : null;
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

    return fetchJsonWithTimeout('https://ipinfo.io/' . rawurlencode($ip) . '/json' . getIpInfoTokenString());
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
    if (is_readable(SERVER_LOCATION_CACHE_FILE)) {
        $rawCache = @file_get_contents(SERVER_LOCATION_CACHE_FILE);
        if (is_string($rawCache)) {
            $cached = json_decode($rawCache, true);
            if (
                is_array($cached)
                && isset($cached['loc'], $cached['ts'])
                && is_string($cached['loc'])
                && isValidCoordinatePair($cached['loc'])
                && (time() - (int) $cached['ts']) < 86400
            ) {
                return $cached['loc'];
            }
        }
    }

    $details = fetchJsonWithTimeout('https://ipinfo.io/json' . getIpInfoTokenString());
    if (
        !is_array($details)
        || !isset($details['loc'])
        || !is_string($details['loc'])
        || !isValidCoordinatePair($details['loc'])
    ) {
        return null;
    }

    @file_put_contents(
        SERVER_LOCATION_CACHE_FILE,
        json_encode(['loc' => $details['loc'], 'ts' => time()]),
        LOCK_EX
    );

    return $details['loc'];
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
