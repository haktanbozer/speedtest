<?php
declare(strict_types=1);

require_once __DIR__ . '/telemetry_db.php';

$pdo = getPdo();
$logo = $pdo instanceof PDO ? loadLogo($pdo) : null;
if ($logo === null) {
    http_response_code(404);
    exit;
}

header('Content-Type: ' . $logo[0]);
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'");
// The URL contains a hash of the image, so it can be cached for long
header('Cache-Control: public, max-age=2592000');
echo $logo[1];
