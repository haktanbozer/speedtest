<?php
declare(strict_types=1);

/**
 * Normalize an IP address (strips IPv4-mapped IPv6 prefix) and validates it.
 */
function normalizeValidIp(string $candidate): ?string
{
    $candidate = trim($candidate);
    if ($candidate === '') {
        return null;
    }

    $candidate = (string) preg_replace('/^::ffff:/i', '', $candidate);
    if (filter_var($candidate, FILTER_VALIDATE_IP) === false) {
        return null;
    }

    return $candidate;
}

/**
 * Validates one X-Forwarded-For hop, accepting the "ip:port" and "[ipv6]:port" forms some proxies emit.
 */
function normalizeForwardedHop(string $hop): ?string
{
    $hop = trim($hop);
    if (preg_match('/^\[([^\]]+)\](?::\d+)?$/', $hop, $m) === 1 || preg_match('/^(\d+\.\d+\.\d+\.\d+):\d+$/', $hop, $m) === 1) {
        $hop = $m[1];
    }

    return normalizeValidIp($hop);
}

function ipInCidr(string $ip, string $cidr): bool
{
    $parts = explode('/', trim($cidr), 2);
    $ipBin = @inet_pton($ip);
    $netBin = @inet_pton($parts[0]);
    if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
        return false;
    }

    $maxBits = strlen($ipBin) * 8;
    if (isset($parts[1]) && (!ctype_digit($parts[1]) || (int) $parts[1] > $maxBits)) {
        return false;
    }
    $bits = isset($parts[1]) ? (int) $parts[1] : $maxBits;
    $bytes = intdiv($bits, 8);
    if (substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
        return false;
    }
    $rest = $bits % 8;
    if ($rest === 0) {
        return true;
    }
    $mask = (0xFF << (8 - $rest)) & 0xFF;

    return (ord($ipBin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
}

/**
 * Private/loopback peers are reverse proxies by default; public ones must be listed in TRUSTED_PROXIES
 * (comma-separated IPs or CIDR ranges).
 */
function isTrustedProxy(string $ip): bool
{
    $ranges = ['127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '169.254.0.0/16', '::1', 'fc00::/7', 'fe80::/10'];
    foreach (array_merge($ranges, explode(',', (string) getenv('TRUSTED_PROXIES'))) as $range) {
        if (trim($range) !== '' && ipInCidr($ip, $range)) {
            return true;
        }
    }

    return false;
}

/**
 * Determines the client's IP address.
 *
 * Forwarding headers are only read when the direct peer is a trusted proxy (or TRUST_PROXY=true).
 * X-Forwarded-For is walked from right to left, because proxies append to it: everything left of the
 * first untrusted hop is supplied by the client and can be forged. Single-value headers such as
 * CF-Connecting-IP are only used when named in CLIENT_IP_HEADER, since a proxy that does not set them
 * passes a forged value through.
 */
function getClientIp(): string
{
    $remoteAddr = normalizeValidIp((string) ($_SERVER['REMOTE_ADDR'] ?? '')) ?? '127.0.0.1';
    if (!isTrustedProxy($remoteAddr) && strtolower((string) getenv('TRUST_PROXY')) !== 'true') {
        return $remoteAddr;
    }

    $customHeader = trim((string) getenv('CLIENT_IP_HEADER'));
    if ($customHeader !== '') {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $customHeader));

        return normalizeForwardedHop((string) ($_SERVER[$key] ?? '')) ?? $remoteAddr;
    }

    $forwardedFor = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
    if ($forwardedFor === '') {
        return normalizeForwardedHop((string) ($_SERVER['HTTP_X_REAL_IP'] ?? '')) ?? $remoteAddr;
    }

    $clientIp = $remoteAddr;
    foreach (array_reverse(explode(',', $forwardedFor)) as $hop) {
        $valid = normalizeForwardedHop($hop);
        if ($valid === null) {
            break;
        }
        $clientIp = $valid;
        if (!isTrustedProxy($valid)) {
            break;
        }
    }

    return $clientIp;
}

/**
 * Folder for temporary data of this installation that other accounts on the server cannot read, or null.
 */
function privateTempDir(string $purpose): ?string
{
    $dir = rtrim(sys_get_temp_dir(), '/\\') . '/speedtest_' . $purpose . '_' . substr(hash('sha256', __DIR__), 0, 16);
    if (!@is_dir($dir)) {
        @mkdir($dir, 0700);
    }
    return @is_dir($dir) && @is_writable($dir) ? $dir : null;
}

function deleteOldFiles(string $dir, int $maxAge): void
{
    foreach (@scandir($dir) ?: [] as $name) {
        $file = $dir . '/' . $name;
        if (@is_file($file) && (int) @filemtime($file) < time() - $maxAge) {
            @unlink($file);
        }
    }
}
