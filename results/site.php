<?php
declare(strict_types=1);

// Public part of the panel settings, read by site.js on the test pages
require_once __DIR__ . '/telemetry_db.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (!(getPdo() instanceof PDO)) {
    echo '{"available":false}';
    exit;
}

$logo = logoVersion();
echo json_encode([
    'available' => true,
    'title' => appSetting('site_title'),
    'email' => appSetting('privacy_email'),
    'lang' => appSetting('default_lang'),
    'accent' => accentColors(),
    'logo' => $logo === '' ? '' : 'results/logo.php?v=' . $logo,
    'servers' => configuredServers(),
    'retentionDays' => (int) appSetting('retention_days'),
    'redactIp' => appSetting('redact_ip') === 'true',
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
