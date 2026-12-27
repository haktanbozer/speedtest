<?php
declare(strict_types=1);

require_once __DIR__ . '/telemetry_db.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function formatMetricValue(mixed $d): string
{
    $num = (float) $d;
    if ($num < 10) {
        return number_format($num, 2, '.', '');
    }
    if ($num < 100) {
        return number_format($num, 1, '.', '');
    }

    return number_format($num, 0, '.', '');
}

function extractIspDisplay(string $rawIspJson): string
{
    $decoded = json_decode($rawIspJson, true);
    if (!is_array($decoded) || !isset($decoded['processedString']) || !is_string($decoded['processedString'])) {
        return '';
    }

    $ispinfo = $decoded['processedString'];
    $dash = strpos($ispinfo, ' - ');
    if ($dash === false) {
        return '';
    }

    $ispinfo = substr($ispinfo, $dash + 3);
    // Strip only trailing distance badge such as " (<20 km)" or " (120 mi)" while keeping ISP parentheses
    $ispinfo = (string) preg_replace('/\s*\((?:<)?\d+\s*(?:km|mi)\)\s*$/i', '', $ispinfo);

    return trim($ispinfo);
}

$rawId = $_GET['id'] ?? null;
if (!is_string($rawId) || trim($rawId) === '') {
    echo '{}';
    exit;
}

$speedtest = getSpeedtestUserById($rawId);
if (!is_array($speedtest)) {
    echo '{}';
    exit;
}

echo json_encode(
    [
        'timestamp' => $speedtest['timestamp'] ?? '',
        'download' => formatMetricValue($speedtest['dl'] ?? 0),
        'upload' => formatMetricValue($speedtest['ul'] ?? 0),
        'ping' => formatMetricValue($speedtest['ping'] ?? 0),
        'jitter' => formatMetricValue($speedtest['jitter'] ?? 0),
        'ispinfo' => extractIspDisplay((string) ($speedtest['ispinfo'] ?? '')),
    ],
    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
);
