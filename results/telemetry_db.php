<?php
declare(strict_types=1);

require_once __DIR__ . '/idObfuscation.php';
require_once __DIR__ . '/app_settings.php';

define('TELEMETRY_SETTINGS_FILE', __DIR__ . '/telemetry_settings.php');

/** Largest value of the integer id column on MySQL and PostgreSQL. */
const DB_MAX_ID = 2147483647;

/**
 * Database timestamps are stored in UTC and shown in this zone (TIMEZONE or the panel setting, default Europe/Istanbul).
 */
function displayTimezone(): DateTimeZone
{
    try {
        return new DateTimeZone(appSetting('timezone'));
    } catch (Throwable $ignored) {
        return new DateTimeZone('UTC');
    }
}

/**
 * Converts a stored UTC timestamp to the display zone; unparsable values are returned unchanged.
 */
function utcToDisplay(string $utc, string $format = 'Y-m-d H:i:s'): string
{
    if ($utc === '') {
        return '';
    }
    try {
        $date = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
    } catch (Throwable $ignored) {
        return $utc;
    }
    return $date->setTimezone(displayTimezone())->format($format);
}

/**
 * Converts a date-time entered in the display zone to a UTC value for queries.
 */
function displayToUtc(string $local): string
{
    return (new DateTimeImmutable($local, displayTimezone()))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

/**
 * Loads every variable defined in results/telemetry_settings.php.
 *
 * @return array<string,mixed>
 */
function loadTelemetrySettings(): array
{
    if (!is_readable(TELEMETRY_SETTINGS_FILE)) {
        return [];
    }
    require TELEMETRY_SETTINGS_FILE;
    return get_defined_vars();
}

/**
 * Connects with the variables of telemetry_settings.php and throws when that is not possible.
 *
 * @param array<string,mixed> $s
 */
function connectDatabase(array $s): PDO
{
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    // The start page needs the settings too, so an unreachable database server must not hold it up for long.
    // On SQLite the same option is the time to wait for a lock, where the default is right.
    $serverOptions = $options + [PDO::ATTR_TIMEOUT => 5];

    switch ($s['db_type'] ?? '') {
        case 'mysql':
            $dsn = 'mysql:host=' . $s['MySql_hostname']
                . ';port=' . $s['MySql_port']
                . ';dbname=' . $s['MySql_databasename']
                . ';charset=utf8mb4';
            $pdo = new PDO($dsn, $s['MySql_username'], $s['MySql_password'], $serverOptions);
            $pdo->exec("SET time_zone = '+00:00'");
            return $pdo;
        case 'postgresql':
            $dsn = 'pgsql:host=' . $s['PostgreSql_hostname']
                . (isset($s['PostgreSql_port']) ? ';port=' . $s['PostgreSql_port'] : '')
                . ';dbname=' . $s['PostgreSql_databasename'];
            $pdo = new PDO($dsn, $s['PostgreSql_username'], $s['PostgreSql_password'], $serverOptions);
            $pdo->exec("SET TIME ZONE 'UTC'");
            return $pdo;
        case 'sqlite':
            $pdo = new PDO('sqlite:' . $s['Sqlite_db_file'], null, null, $options);
            $pdo->exec('PRAGMA journal_mode = WAL;');
            ensureResultsTable($pdo, 'sqlite');
            return $pdo;
    }
    throw new RuntimeException('Unknown database type');
}

/**
 * Creates the results table when it is missing (same structure as telemetry_mysql.sql and telemetry_postgresql.sql).
 */
function ensureResultsTable(PDO $pdo, string $dbType): void
{
    $id = [
        'mysql' => 'INT NOT NULL AUTO_INCREMENT PRIMARY KEY',
        'postgresql' => 'SERIAL PRIMARY KEY',
    ][$dbType] ?? 'INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT';
    $mysql = $dbType === 'mysql';
    $pdo->exec("CREATE TABLE IF NOT EXISTS speedtest_users (
        id $id,
        timestamp TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        ip TEXT NOT NULL,
        ispinfo TEXT,
        extra TEXT,
        ua TEXT NOT NULL,
        lang TEXT NOT NULL,
        dl TEXT,
        ul TEXT,
        ping TEXT,
        jitter TEXT,
        log " . ($mysql ? 'LONGTEXT, KEY idx_speedtest_users_timestamp (timestamp)' : 'TEXT') . '
    )' . ($mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : ''));
    if (!$mysql) {
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_speedtest_users_timestamp ON speedtest_users (timestamp)');
    }
}

/**
 * Connection shared by the whole request.
 *
 * @return PDO|false
 */
function getPdo()
{
    static $pdo = null;
    if ($pdo === null) {
        try {
            $pdo = connectDatabase(loadTelemetrySettings());
        } catch (Throwable $ignored) {
            $pdo = false;
        }
    }
    return $pdo;
}

/**
 * Counts a result submission and tells whether the client is still within its hourly limit.
 *
 * Only a hash of the address (the /64 network for IPv6) is kept, and rows are dropped once their hour is over.
 * Database problems never block a submission.
 */
function isWithinTelemetryRateLimit(string $ip, int $limitPerHour): bool
{
    if ($limitPerHour <= 0) {
        return true;
    }
    $pdo = getPdo();
    if (!($pdo instanceof PDO)) {
        return true;
    }

    $packed = (string) @inet_pton($ip);
    $client = strlen($packed) === 16 ? substr($packed, 0, 8) : $packed;
    $window = intdiv(time(), 3600);
    $key = hash('sha256', $window . '|' . $client);

    $increment = static function () use ($pdo, $key): bool {
        $stmt = $pdo->prepare('UPDATE speedtest_rate_limits SET hits = hits + 1 WHERE rate_key = :k');
        $stmt->execute([':k' => $key]);
        return $stmt->rowCount() > 0;
    };

    try {
        try {
            $counted = $increment();
        } catch (Throwable $ignored) {
            $pdo->exec('CREATE TABLE IF NOT EXISTS speedtest_rate_limits (
                rate_key CHAR(64) NOT NULL PRIMARY KEY,
                time_window BIGINT NOT NULL,
                hits INT NOT NULL
            )');
            $counted = false;
        }
        if (!$counted) {
            $pdo->prepare('DELETE FROM speedtest_rate_limits WHERE time_window < :w')->execute([':w' => $window]);
            try {
                $pdo->prepare('INSERT INTO speedtest_rate_limits (rate_key, time_window, hits) VALUES (:k, :w, 1)')
                    ->execute([':k' => $key, ':w' => $window]);
            } catch (Throwable $ignored) {
                $increment(); // a parallel request inserted the row first
            }
        }
        $stmt = $pdo->prepare('SELECT hits FROM speedtest_rate_limits WHERE rate_key = :k');
        $stmt->execute([':k' => $key]);
        $hits = (int) $stmt->fetchColumn();
        $stmt->closeCursor();

        return $hits <= $limitPerHour;
    } catch (Throwable $ignored) {
        return true;
    }
}

/**
 * Tells whether results stored before signed links existed were shared with IDs scrambled by idObfuscation.php.
 */
function isObfuscationEnabled(): bool
{
    if (!file_exists(TELEMETRY_SETTINGS_FILE) || !is_readable(TELEMETRY_SETTINGS_FILE)) {
        return false;
    }

    require TELEMETRY_SETTINGS_FILE;

    return isset($enable_id_obfuscation) && $enable_id_obfuscation === true;
}

/**
 * @return string|false
 */
function insertSpeedtestUser(
    string $ip,
    string $ispinfo,
    string $extra,
    string $ua,
    string $lang,
    string $dl,
    string $ul,
    string $ping,
    string $jitter,
    string $log
) {
    $pdo = getPdo();
    if (!($pdo instanceof PDO)) {
        return false;
    }

    resultLinkKey($pdo); // must exist first, or this result would count as one from before signed links
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO speedtest_users
            (ip, ispinfo, extra, ua, lang, dl, ul, ping, jitter, log)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$ip, $ispinfo, $extra, $ua, $lang, $dl, $ul, $ping, $jitter, $log]);
        $id = $pdo->lastInsertId();
    } catch (Throwable $ignored) {
        return false;
    }

    if ($id === false || $id === '') {
        return false;
    }

    return resultLinkId($pdo, (int) $id);
}

/**
 * Secret that signs result links, created on first use together with the highest ID that was shared without one.
 *
 * @return array{secret:string,legacyMaxId:int} an empty secret when it can neither be read nor stored
 */
function resultLinkKey(PDO $pdo): array
{
    static $key = null;
    if ($key !== null) {
        return $key;
    }
    $read = static function () use ($pdo): ?array {
        $rows = $pdo->query("SELECT setting_key, setting_value FROM speedtest_settings WHERE setting_key IN ('link_secret', 'legacy_max_id')")
            ->fetchAll(PDO::FETCH_KEY_PAIR);
        return isset($rows['link_secret'])
            ? ['secret' => (string) $rows['link_secret'], 'legacyMaxId' => (int) ($rows['legacy_max_id'] ?? 0)]
            : null;
    };
    try {
        ensureSettingsTable($pdo, (string) (['pgsql' => 'postgresql'][$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)] ?? $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)));
        $found = $read();
        if ($found === null) {
            $maxId = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM speedtest_users')->fetchColumn();
            $insert = $pdo->prepare('INSERT INTO speedtest_settings (setting_key, setting_value) VALUES (?, ?)');
            $pdo->beginTransaction();
            try {
                $insert->execute(['link_secret', bin2hex(random_bytes(32))]);
                $insert->execute(['legacy_max_id', (string) $maxId]);
                $pdo->commit();
            } catch (Throwable $ignored) {
                $pdo->rollBack(); // a parallel request stored its secret first
            }
            $found = $read();
        }
    } catch (Throwable $ignored) {
        $found = null;
    }
    $key = $found ?? ['secret' => '', 'legacyMaxId' => DB_MAX_ID];
    return $key;
}

/**
 * ID used in shared links: 16 characters of a signature followed by the record ID, so that other results cannot be
 * found by counting.
 */
function resultLinkId(PDO $pdo, int $id): string
{
    $secret = resultLinkKey($pdo)['secret'];
    if ($secret === '') {
        return isObfuscationEnabled() ? obfuscateId($id) : (string) $id;
    }
    return substr(hash_hmac('sha256', 'result:' . $id, $secret), 0, 16) . base_convert((string) $id, 10, 36);
}

/**
 * Record ID of a shared link, or null when it is not valid. Links from before the signature are only accepted when the
 * panel allows it, and only for results of that time.
 */
function parseResultLinkId(PDO $pdo, string $linkId): ?int
{
    $linkId = strtolower(trim($linkId));
    $key = resultLinkKey($pdo);
    if ($key['secret'] !== '') {
        if (preg_match('/^[0-9a-f]{16}([1-9a-z][0-9a-z]{0,5})$/D', $linkId, $m) === 1) {
            $id = (int) base_convert($m[1], 36, 10);
            return $id <= DB_MAX_ID && hash_equals(resultLinkId($pdo, $id), $linkId) ? $id : null;
        }
        if (appSetting('legacy_links') !== 'true') {
            return null;
        }
    }
    if (isObfuscationEnabled()) {
        $id = deobfuscateId($linkId);
    } else {
        $id = ctype_digit($linkId) && strlen($linkId) <= 10 ? (int) $linkId : 0;
    }
    return $id > 0 && $id <= $key['legacyMaxId'] ? $id : null;
}

/**
 * @param int|string $id
 * @return array|null|false null when not found, false on database errors
 */
function getSpeedtestUserById($id)
{
    $pdo = getPdo();
    if (!($pdo instanceof PDO)) {
        return false;
    }

    $numericId = parseResultLinkId($pdo, (string) $id);
    if ($numericId === null) {
        return null;
    }

    try {
        $stmt = $pdo->prepare(
            'SELECT id, timestamp, ip, ispinfo, ua, lang, dl, ul, ping, jitter, log, extra
            FROM speedtest_users
            WHERE id = :id'
        );
        $stmt->bindValue(':id', $numericId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $ignored) {
        return false;
    }

    if (!is_array($row)) {
        return null;
    }

    return $row;
}
