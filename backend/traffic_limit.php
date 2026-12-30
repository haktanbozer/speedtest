<?php
declare(strict_types=1);

require_once __DIR__ . '/getIP_util.php';

/**
 * Counts the data sent by garbage.php and received by empty.php, per client and hour and for the whole site per day, and enforces the limits.
 *
 * The counters are small files in the system's temporary folder, so that test backends work without a database and a
 * running download does not occupy a database connection. When that folder is not writable nothing is limited.
 */
const TRAFFIC_GB = 1000000000;
const TRAFFIC_DEFAULT_IP_GB = 20;
const TRAFFIC_CONFIG_TTL = 300;

function trafficDir(): ?string
{
    $dir = rtrim(sys_get_temp_dir(), '/\\') . '/speedtest_traffic_' . substr(hash('sha256', __DIR__), 0, 16);
    if (!@is_dir($dir)) {
        @mkdir($dir, 0700);
    }
    return @is_dir($dir) && @is_writable($dir) ? $dir : null;
}

/**
 * Limits in GB (0 = none): environment variables, then the admin panel, then the defaults. The panel values are cached
 * for a few minutes, because this runs for every download stream.
 *
 * @return array{ip:int,daily:int}
 */
function trafficLimits(string $dir): array
{
    $file = $dir . '/limits';
    $cached = @filemtime($file) > time() - TRAFFIC_CONFIG_TTL ? explode(' ', (string) @file_get_contents($file)) : [];
    if (count($cached) === 2) {
        return ['ip' => (int) $cached[0], 'daily' => (int) $cached[1]];
    }
    @touch($file); // parallel streams keep using the old values meanwhile
    $settings = __DIR__ . '/../results/telemetry_db.php';
    if (is_file($settings)) {
        require_once $settings;
        $limits = ['ip' => (int) appSetting('traffic_ip_gb'), 'daily' => (int) appSetting('traffic_daily_gb')];
    } else {
        $env = static function (string $name, int $default): int {
            $value = trim((string) getenv($name));
            return ctype_digit($value) ? (int) $value : $default;
        };
        $limits = ['ip' => $env('TRAFFIC_LIMIT_IP_GB', TRAFFIC_DEFAULT_IP_GB), 'daily' => $env('TRAFFIC_LIMIT_DAILY_GB', 0)];
    }
    @file_put_contents($file, $limits['ip'] . ' ' . $limits['daily'], LOCK_EX);
    return $limits;
}

/**
 * Makes a change in the admin panel take effect at once.
 */
function forgetTrafficLimits(): void
{
    $dir = trafficDir();
    if ($dir !== null) {
        @unlink($dir . '/limits');
    }
}

/**
 * Adds to a counter and returns its new value.
 */
function addTraffic(string $file, int $bytes): int
{
    $isNew = !is_file($file);
    $handle = @fopen($file, 'c+');
    if ($handle === false) {
        return 0;
    }
    flock($handle, LOCK_EX);
    $total = (int) stream_get_contents($handle) + $bytes;
    if ($bytes > 0 || $isNew) {
        rewind($handle);
        fwrite($handle, (string) $total);
    }
    fclose($handle);
    if ($isNew) {
        foreach (glob(dirname($file) . '/*-*') ?: [] as $old) {
            if (@filemtime($old) < time() - 2 * 86400) {
                @unlink($old);
            }
        }
    }
    return $total;
}

/**
 * Size of the request body. It is measured, because the Content-Length header can promise more than was sent.
 */
function receivedBytes(): int
{
    $files = 0;
    array_walk_recursive($_FILES, static function ($value, $key) use (&$files): void {
        $files += is_int($value) && $value > 4 ? $value : 0; // sizes; error codes are small numbers
    });
    $bytes = 0;
    $input = fopen('php://input', 'rb');
    while ($input !== false && !feof($input)) {
        $part = fread($input, 262144);
        if ($part === false || $part === '') {
            break;
        }
        $bytes += strlen($part);
    }
    return $bytes + $files;
}

function dailyTrafficFile(string $dir): string
{
    return $dir . '/day-' . gmdate('Ymd');
}

/**
 * Bytes transferred today (UTC), or null when traffic cannot be counted on this server.
 */
function trafficToday(): ?int
{
    $dir = trafficDir();
    return $dir === null ? null : (int) @file_get_contents(dailyTrafficFile($dir));
}

/**
 * Counters that apply to a client, with their limits in bytes (0 = only counted).
 *
 * @return array<string,int>
 */
function trafficCounters(string $ip): array
{
    $dir = trafficDir();
    if ($dir === null) {
        return [];
    }
    $limits = trafficLimits($dir);
    $counters = [dailyTrafficFile($dir) => $limits['daily'] * TRAFFIC_GB];
    // Clients on the local network do not use up the hosting quota
    if ($limits['ip'] > 0 && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
        $packed = (string) inet_pton($ip);
        // One IPv6 customer has at least a /64 network
        $client = strlen($packed) === 16 ? substr($packed, 0, 8) : $packed;
        $window = intdiv(time(), 3600);
        $counters[$dir . '/ip-' . $window . '-' . substr(hash('sha256', $window . '|' . $client), 0, 32)] = $limits['ip'] * TRAFFIC_GB;
    }
    return $counters;
}

/**
 * Adds to all counters. Returns the seconds to wait when a limit is reached, otherwise 0.
 *
 * @param array<string,int> $counters
 */
function countTraffic(array $counters, int $bytes): int
{
    $wait = 0;
    foreach ($counters as $file => $limit) {
        $total = addTraffic($file, $bytes);
        if ($limit > 0 && $total >= $limit) {
            $period = strpos(basename($file), 'day-') === 0 ? 86400 : 3600;
            $wait = max($wait, $period - time() % $period);
        }
    }
    return $wait;
}
