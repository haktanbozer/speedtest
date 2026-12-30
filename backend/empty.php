<?php
declare(strict_types=1);
@ini_set('display_errors', '0');

if (isset($_GET['cors'])) {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Encoding, Content-Type');
}

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0, s-maxage=0');
header('Cache-Control: post-check=0, pre-check=0', false);
header('Pragma: no-cache');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    header('Content-Length: 0');
    exit;
}

// Upload test: the body counts towards the same limits as downloads. Pings have no body and skip this.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    require_once __DIR__ . '/traffic_limit.php';
    $counters = trafficCounters(getClientIp());
    $wait = countTraffic($counters, 0);
    if ($wait > 0) {
        http_response_code(429);
        header('Retry-After: ' . $wait);
        header('Content-Length: 0');
        exit;
    }
    countTraffic($counters, receivedBytes());
}

http_response_code(200);
header('Connection: keep-alive');
header('Content-Length: 0');
