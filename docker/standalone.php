<?php
declare(strict_types=1);

// Redirects or serves the modern bilingual UI while injecting Docker environment settings safely
header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');

$htmlPath = __DIR__ . '/index.html';
if (!is_readable($htmlPath)) {
    http_response_code(500);
    echo 'index.html not found';
    exit;
}

$config = [
    'title' => getenv('TITLE') ?: '',
    'email' => getenv('EMAIL') ?: '',
    'telemetry' => strtolower((string) getenv('TELEMETRY')) === 'true',
    'disableIpInfo' => strtolower((string) getenv('DISABLE_IPINFO')) === 'true',
    'distance' => in_array(getenv('DISTANCE'), ['km', 'mi'], true) ? getenv('DISTANCE') : 'km',
];

require_once __DIR__ . '/social_meta.php';
$html = withSocialMeta((string) file_get_contents($htmlPath));
$configScript = '<script>window.__SPEEDTEST_ENV__ = '
    . json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)
    . ';</script>';

echo str_replace('<!-- ENV_CONFIG -->', $configScript, $html);
