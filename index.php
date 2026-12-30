<?php
declare(strict_types=1);

// Serves index.html with link preview tags for this address and the site title from the panel
require_once __DIR__ . '/social_meta.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
$html = (string) file_get_contents(__DIR__ . '/index.html');
try {
    echo withSocialMeta($html);
} catch (Throwable $ignored) {
    echo $html; // the test itself needs neither the database nor the settings
}
