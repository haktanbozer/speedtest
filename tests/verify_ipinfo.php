<?php
declare(strict_types=1);

/**
 * Checks the answer of the real ipinfo.io. An unreachable or exhausted service is reported but is not a failure.
 */
$ch = curl_init((getenv('TEST_BASE_URL') ?: 'http://127.0.0.1:8080') . '/backend/getIP.php?isp=true&distance=km&lang=en');
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => ['X-Forwarded-For: 8.8.8.8']]);
$body = (string) curl_exec($ch);
$text = (string) (json_decode($body, true)['processedString'] ?? '');
if (strpos($text, 'Unknown ISP') !== false) {
    echo "[SKIP] ipinfo.io did not answer: {$text}\n";
    exit(0);
}
$ok = preg_match('/^8\.8\.8\.8 - Google.*, US \(<?\d+ km\)$/', $text) === 1;
echo ($ok ? '[PASS] ' : '[FAIL] ') . "real ISP lookup: {$text}\n";
exit($ok ? 0 : 1);
