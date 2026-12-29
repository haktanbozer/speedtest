<?php
declare(strict_types=1);

// Serves index.html with link preview tags for this address and the site title from the panel
require_once __DIR__ . '/social_meta.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');
echo withSocialMeta((string) file_get_contents(__DIR__ . '/index.html'));
