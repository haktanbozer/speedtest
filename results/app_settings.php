<?php
declare(strict_types=1);

/**
 * Site settings edited in the admin panel and stored in the speedtest_settings table.
 *
 * Order of precedence: environment variable, value saved in the panel, telemetry_settings.php, built-in default.
 */

const APP_SETTING_ENV = [
    'site_title' => 'TITLE',
    'privacy_email' => 'EMAIL',
    'timezone' => 'TIMEZONE',
    'rate_limit' => 'TELEMETRY_RATE_LIMIT',
    'redact_ip' => 'REDACT_IP_ADDRESSES',
    'traffic_ip_gb' => 'TRAFFIC_LIMIT_IP_GB',
    'traffic_daily_gb' => 'TRAFFIC_LIMIT_DAILY_GB',
];
const APP_SETTING_KEYS = ['site_title', 'privacy_email', 'default_lang', 'timezone', 'accent_color', 'rate_limit', 'redact_ip', 'retention_days', 'traffic_ip_gb', 'traffic_daily_gb', 'legacy_links'];
const APP_LOGO_MAX_BYTES = 307200;
const APP_MAX_SERVERS = 50;

function ensureSettingsTable(PDO $pdo, string $dbType): void
{
    try {
        $pdo->query("SELECT setting_key FROM speedtest_settings WHERE setting_key = ''")->fetchAll();
        return;
    } catch (Throwable $ignored) {
        // table missing: create it below
    }
    // TEXT ends at 64 KB on MySQL, which is too small for a logo
    $type = $dbType === 'mysql' ? 'MEDIUMTEXT' : 'TEXT';
    $engine = $dbType === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
    $pdo->exec("CREATE TABLE IF NOT EXISTS speedtest_settings (
        setting_key VARCHAR(64) NOT NULL PRIMARY KEY,
        setting_value $type NOT NULL
    )$engine");
}

/**
 * Returns the canonical form of a setting, or null when the value is not acceptable. Empty means "not set".
 */
function normalizeSetting(string $key, string $value): ?string
{
    $value = trim($value);
    switch ($key) {
        case 'site_title':
            return preg_match('/^[^\p{C}]{0,80}$/u', $value) === 1 ? $value : null;
        case 'privacy_email':
            return $value === '' || (strlen($value) <= 200 && filter_var($value, FILTER_VALIDATE_EMAIL) !== false) ? $value : null;
        case 'default_lang':
            return in_array($value, ['', 'tr', 'en'], true) ? $value : null;
        case 'timezone':
            return $value === '' || in_array($value, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true) ? $value : null;
        case 'accent_color':
            return $value === '' || preg_match('/^#[0-9a-f]{6}$/i', $value) === 1 ? strtolower($value) : null;
        case 'rate_limit':
        case 'traffic_ip_gb':
        case 'traffic_daily_gb':
            return $value === '' || (ctype_digit($value) && strlen($value) <= 6) ? ($value === '' ? '' : (string) (int) $value) : null;
        case 'redact_ip':
        case 'legacy_links':
            $value = strtolower($value);
            if (in_array($value, ['true', '1'], true)) {
                return 'true';
            }
            return in_array($value, ['false', '0'], true) ? 'false' : ($value === '' ? '' : null);
        case 'retention_days':
            return $value === '' || (ctype_digit($value) && strlen($value) <= 4 && (int) $value <= 3650) ? (string) (int) $value : null;
    }
    return null;
}

/**
 * Value forced by an environment variable, or null. Such settings cannot be changed in the panel.
 */
function settingFromEnv(string $key): ?string
{
    $raw = isset(APP_SETTING_ENV[$key]) ? getenv(APP_SETTING_ENV[$key]) : false;
    if (!is_string($raw) || trim($raw) === '') {
        return null;
    }
    return normalizeSetting($key, $raw);
}

/**
 * Everything saved in the database except the logo image; empty when the database or table is not available.
 *
 * @return array<string,string>
 */
function storedSettings(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $cache = [];
    $pdo = getPdo();
    if ($pdo instanceof PDO) {
        try {
            $rows = $pdo->query("SELECT setting_key, setting_value FROM speedtest_settings WHERE setting_key <> 'logo'")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $cache[(string) $row['setting_key']] = (string) $row['setting_value'];
            }
        } catch (Throwable $ignored) {
            // nothing was saved yet
        }
    }
    return $cache;
}

function appSetting(string $key): string
{
    $env = settingFromEnv($key);
    if ($env !== null) {
        return $env;
    }
    $stored = normalizeSetting($key, storedSettings()[$key] ?? '');
    if ($stored !== null && $stored !== '' && isset(storedSettings()[$key])) {
        return $stored;
    }
    switch ($key) {
        case 'timezone':
            return 'Europe/Istanbul';
        case 'rate_limit':
            return (string) max(0, (int) (loadTelemetrySettings()['telemetry_rate_limit'] ?? 60));
        case 'redact_ip':
            return empty(loadTelemetrySettings()['redact_ip_addresses']) ? 'false' : 'true';
        case 'retention_days':
        case 'traffic_daily_gb':
            return '0';
        case 'traffic_ip_gb':
            return '20'; // same as TRAFFIC_DEFAULT_IP_GB in backend/traffic_limit.php
        case 'legacy_links':
            return isObfuscationEnabled() ? 'true' : 'false';
    }
    return '';
}

/**
 * Saves one value; null removes it.
 */
function saveSetting(PDO $pdo, string $key, ?string $value): void
{
    $own = !$pdo->inTransaction();
    if ($own) {
        $pdo->beginTransaction();
    }
    try {
        $pdo->prepare('DELETE FROM speedtest_settings WHERE setting_key = ?')->execute([$key]);
        if ($value !== null) {
            $pdo->prepare('INSERT INTO speedtest_settings (setting_key, setting_value) VALUES (?, ?)')->execute([$key, $value]);
        }
        if ($own) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($own) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Validates and saves the general settings. Nothing is saved unless every value is valid.
 *
 * @param array<string,mixed> $input
 * @return string|null name of the first invalid setting
 */
function saveSettings(PDO $pdo, array $input): ?string
{
    $clean = [];
    foreach (APP_SETTING_KEYS as $key) {
        if (!array_key_exists($key, $input) || settingFromEnv($key) !== null) {
            continue;
        }
        $value = is_scalar($input[$key]) ? normalizeSetting($key, (string) $input[$key]) : null;
        if ($value === null) {
            return $key;
        }
        $clean[$key] = $value;
    }
    $pdo->beginTransaction();
    try {
        foreach ($clean as $key => $value) {
            saveSetting($pdo, $key, $value === '' ? null : $value);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return null;
}

/* ---------------------------------------------------------------- test servers */

/**
 * @param array<string,mixed> $in
 * @return array<string,string>|null
 */
function normalizeServer(array $in): ?array
{
    $defaults = ['name' => '', 'server' => '', 'dlURL' => 'garbage.php', 'ulURL' => 'empty.php', 'pingURL' => 'empty.php', 'getIpURL' => 'getIP.php'];
    $out = [];
    foreach ($defaults as $key => $default) {
        $value = isset($in[$key]) && is_string($in[$key]) ? trim($in[$key]) : '';
        $out[$key] = $value === '' ? $default : $value;
    }
    if (preg_match('/^[^\p{C}]{1,80}$/u', $out['name']) !== 1 || strlen($out['server']) > 300) {
        return null;
    }
    // Either http(s)://host/path, //host/path, or a folder on this site
    $host = '(?:[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?|\[[0-9a-f:.]+\])(?::\d{1,5})?';
    $path = '[A-Za-z0-9_.\~%\/-]*';
    if (preg_match('~^(?:(?:https?:)?//' . $host . '(?:/' . $path . ')?|(?!//)[A-Za-z0-9_./]' . $path . ')$~iD', $out['server']) !== 1) {
        return null;
    }
    $out['server'] = rtrim($out['server'], '/') . '/';
    foreach (['dlURL', 'ulURL', 'pingURL', 'getIpURL'] as $key) {
        if (preg_match('~^[A-Za-z0-9_.%/?=&-]{1,200}$~D', $out[$key]) !== 1) {
            return null;
        }
    }
    return $out;
}

/**
 * @return array<int,array<string,string>>
 */
function configuredServers(): array
{
    $decoded = json_decode(storedSettings()['servers'] ?? '[]', true);
    $servers = [];
    foreach (is_array($decoded) ? $decoded : [] as $item) {
        $server = is_array($item) ? normalizeServer($item) : null;
        if ($server !== null) {
            $servers[] = $server;
        }
    }
    return $servers;
}

/**
 * @param array<int,array<string,string>> $servers
 */
function saveServers(PDO $pdo, array $servers): void
{
    $json = json_encode(array_values($servers), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    saveSetting($pdo, 'servers', $servers === [] || $json === false ? null : $json);
}

/* ------------------------------------------------------------- logo and colour */

/**
 * Saves an uploaded logo. SVG is refused because it can carry scripts.
 *
 * @return string|null error key
 */
function saveLogo(PDO $pdo, string $bytes): ?string
{
    if (strlen($bytes) > APP_LOGO_MAX_BYTES) {
        return 'logo_size';
    }
    $info = @getimagesizefromstring($bytes);
    $mime = is_array($info) ? (string) $info['mime'] : '';
    if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true) || $info[0] < 1 || $info[1] < 1 || $info[0] > 4000 || $info[1] > 4000) {
        return 'logo_type';
    }
    saveSetting($pdo, 'logo', $mime . ';' . base64_encode($bytes));
    saveSetting($pdo, 'logo_version', substr(hash('sha256', $bytes), 0, 16));
    return null;
}

function removeLogo(PDO $pdo): void
{
    saveSetting($pdo, 'logo', null);
    saveSetting($pdo, 'logo_version', null);
}

/**
 * @return array{0:string,1:string}|null MIME type and image bytes
 */
function loadLogo(PDO $pdo): ?array
{
    try {
        $stmt = $pdo->query("SELECT setting_value FROM speedtest_settings WHERE setting_key = 'logo'");
        $value = $stmt->fetchColumn();
        $stmt->closeCursor();
    } catch (Throwable $ignored) {
        return null;
    }
    $parts = is_string($value) ? explode(';', $value, 2) : [];
    $bytes = isset($parts[1]) ? base64_decode($parts[1], true) : false;
    return is_string($bytes) && $bytes !== '' ? [$parts[0], $bytes] : null;
}

function logoVersion(): string
{
    $version = storedSettings()['logo_version'] ?? '';
    return preg_match('/^[a-f0-9]{16}$/', $version) === 1 ? $version : '';
}

/**
 * @param array<int,float|int> $rgb
 */
function relativeLuminance(array $rgb): float
{
    $lum = 0.0;
    foreach ([0.2126, 0.7152, 0.0722] as $i => $weight) {
        $c = $rgb[$i] / 255;
        $lum += $weight * ($c <= 0.03928 ? $c / 12.92 : pow(($c + 0.055) / 1.055, 2.4));
    }
    return $lum;
}

/**
 * Accent colour for each theme, moved towards white or black until it is readable (4.5:1) on that theme's background.
 *
 * @return array{dark:string,light:string}|null
 */
function accentColors(): ?array
{
    $hex = appSetting('accent_color');
    if ($hex === '') {
        return null;
    }
    $base = array_map('hexdec', str_split(substr($hex, 1), 2));
    $out = [];
    foreach (['dark' => [[15, 23, 42], 255], 'light' => [[241, 245, 249], 0]] as $theme => [$background, $target]) {
        $bg = relativeLuminance($background);
        for ($step = 0; $step <= 20; $step++) {
            $mix = [];
            foreach ($base as $channel) {
                $mix[] = (int) round($channel + ($target - $channel) * $step / 20);
            }
            $lum = relativeLuminance($mix);
            if ((max($lum, $bg) + 0.05) / (min($lum, $bg) + 0.05) >= 4.5) {
                break;
            }
        }
        $out[$theme] = vsprintf('#%02x%02x%02x', $mix);
    }
    return $out;
}

/* ------------------------------------------------------------------- retention */

/**
 * Daily clean-up: admin login attempts (they contain IP addresses) after 30 days, expired admin sessions, and results
 * older than the configured number of days.
 */
function runRetention(PDO $pdo): void
{
    $now = time();
    if ($now - (int) (storedSettings()['retention_last_run'] ?? 0) < 86400) {
        return;
    }
    try {
        saveSetting($pdo, 'retention_last_run', (string) $now);
        $pdo->prepare('DELETE FROM speedtest_login_attempts WHERE attempted_at < ?')->execute([$now - 30 * 86400]);
        $pdo->prepare('DELETE FROM speedtest_admin_sessions WHERE expires_at < ?')->execute([$now]);
        $days = (int) appSetting('retention_days');
        if ($days > 0) {
            $pdo->prepare('DELETE FROM speedtest_users WHERE timestamp < ?')->execute([gmdate('Y-m-d H:i:s', $now - $days * 86400)]);
        }
    } catch (Throwable $ignored) {
        // The tables are created on the first visit to the admin panel; the next run tries again
    }
}
