<?php
declare(strict_types=1);
@ini_set('display_errors', '0');

require_once __DIR__ . '/traffic_limit.php';

// Disable compression and output buffering for accurate download speed measurement
@ini_set('zlib.output_compression', 'Off');
@ini_set('output_buffering', 'Off');
@ini_set('output_handler', '');
@set_time_limit(0);
ignore_user_abort(false);

while (ob_get_level() > 0) {
    @ob_end_clean();
}

function getChunkCount(): int
{
    $raw = $_GET['ckSize'] ?? null;
    if (!is_string($raw) || !ctype_digit($raw)) {
        return 4;
    }

    $chunks = (int) $raw;
    if ($chunks <= 0) {
        return 4;
    }

    return min($chunks, 1024);
}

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
    exit;
}

$counters = trafficCounters(getClientIp());
$wait = countTraffic($counters, 0);
if ($wait > 0) {
    http_response_code(429);
    header('Retry-After: ' . $wait);
    exit;
}

http_response_code(200);
// Without this nginx reads ahead much more than the client downloads
header('X-Accel-Buffering: no');
header('Content-Description: File Transfer');
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="random.dat"');
header('Content-Transfer-Encoding: binary');

$chunks = getChunkCount();
$data = random_bytes(1048576);

$uncounted = 0;
// The test ends by closing the connection, which stops this script inside the loop
register_shutdown_function(static function () use ($counters, &$uncounted): void {
    if ($uncounted > 0) {
        countTraffic($counters, $uncounted);
    }
});

for ($i = 0; $i < $chunks; $i++) {
    if (connection_aborted() !== 0) {
        break;
    }
    $uncounted += 1048576;
    echo $data;
    flush();
    if ($uncounted >= 8 * 1048576) {
        $wait = countTraffic($counters, $uncounted);
        $uncounted = 0;
        if ($wait > 0) {
            break;
        }
    }
}
