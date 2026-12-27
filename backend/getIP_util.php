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
 * Safely determines the client's IP address.
 * Only trusts proxy forwarding headers when REMOTE_ADDR is a local/private reverse proxy
 * (such as GitHub Codespaces, Docker, or ingress) or when TRUST_PROXY=true.
 */
function getClientIp(): string
{
    $remoteAddr = normalizeValidIp((string) ($_SERVER['REMOTE_ADDR'] ?? '')) ?? '127.0.0.1';

    $isPrivateProxy = filter_var(
        $remoteAddr,
        FILTER_VALIDATE_IP,
        FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
    ) === false;

    $trustProxy = $isPrivateProxy || strtolower((string) getenv('TRUST_PROXY')) === 'true';

    if ($trustProxy) {
        $proxyHeaders = [
            'HTTP_CF_CONNECTING_IP',
            'HTTP_X_REAL_IP',
            'HTTP_X_FORWARDED_FOR',
        ];

        foreach ($proxyHeaders as $header) {
            if (empty($_SERVER[$header]) || !is_string($_SERVER[$header])) {
                continue;
            }
            $parts = explode(',', $_SERVER[$header]);
            foreach ($parts as $part) {
                $valid = normalizeValidIp($part);
                if ($valid !== null) {
                    return $valid;
                }
            }
        }
    }

    return $remoteAddr;
}
