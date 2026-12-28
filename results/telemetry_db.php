<?php
declare(strict_types=1);

require_once __DIR__ . '/idObfuscation.php';

define('TELEMETRY_SETTINGS_FILE', __DIR__ . '/telemetry_settings.php');

/** Largest value of the integer id column on MySQL and PostgreSQL. */
const DB_MAX_ID = 2147483647;

/**
 * Database timestamps are stored in UTC and shown in this zone (TIMEZONE, default Europe/Istanbul).
 */
function displayTimezone(): DateTimeZone
{
    try {
        return new DateTimeZone(getenv('TIMEZONE') ?: 'Europe/Istanbul');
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
 * @return PDO|false
 */
function getPdo()
{
    if (!file_exists(TELEMETRY_SETTINGS_FILE) || !is_readable(TELEMETRY_SETTINGS_FILE)) {
        return false;
    }

    require TELEMETRY_SETTINGS_FILE;

    if (!isset($db_type)) {
        return false;
    }

    $pdoOptions = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    try {
        if ($db_type === 'mysql') {
            if (!isset($MySql_hostname, $MySql_port, $MySql_databasename, $MySql_username, $MySql_password)) {
                return false;
            }

            $dsn = 'mysql:host=' . $MySql_hostname
                . ';port=' . $MySql_port
                . ';dbname=' . $MySql_databasename
                . ';charset=utf8mb4';

            $pdo = new PDO($dsn, $MySql_username, $MySql_password, $pdoOptions);
            $pdo->exec("SET time_zone = '+00:00'");

            return $pdo;
        }

        if ($db_type === 'sqlite') {
            if (!isset($Sqlite_db_file)) {
                return false;
            }

            $pdo = new PDO('sqlite:' . $Sqlite_db_file, null, null, $pdoOptions);
            $pdo->exec('PRAGMA journal_mode = WAL;');
            $pdo->exec('
                CREATE TABLE IF NOT EXISTS `speedtest_users` (
                    `id` INTEGER NOT NULL PRIMARY KEY AUTOINCREMENT,
                    `ispinfo` TEXT,
                    `extra` TEXT,
                    `timestamp` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `ip` TEXT NOT NULL,
                    `ua` TEXT NOT NULL,
                    `lang` TEXT NOT NULL,
                    `dl` TEXT,
                    `ul` TEXT,
                    `ping` TEXT,
                    `jitter` TEXT,
                    `log` TEXT
                );
            ');
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_speedtest_users_timestamp ON speedtest_users (`timestamp`)');

            return $pdo;
        }

        if ($db_type === 'postgresql') {
            if (!isset($PostgreSql_hostname, $PostgreSql_databasename, $PostgreSql_username, $PostgreSql_password)) {
                return false;
            }

            $dsn = 'pgsql:host=' . $PostgreSql_hostname . (isset($PostgreSql_port) ? ';port=' . $PostgreSql_port : '')
                . ';dbname=' . $PostgreSql_databasename;

            $pdo = new PDO($dsn, $PostgreSql_username, $PostgreSql_password, $pdoOptions);
            $pdo->exec("SET TIME ZONE 'UTC'");

            return $pdo;
        }
    } catch (Throwable $ignored) {
        return false;
    }

    return false;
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

    if (isObfuscationEnabled()) {
        return obfuscateId((int) $id);
    }

    return (string) $id;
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

    if (isObfuscationEnabled()) {
        $numericId = deobfuscateId($id);
    } else {
        $clean = trim((string) $id);
        if (!ctype_digit($clean)) {
            return null;
        }
        $numericId = (int) $clean;
    }

    if ($numericId < 0) {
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

    $row['id_formatted'] = (string) $row['id'];
    if (isObfuscationEnabled()) {
        $row['id_formatted'] = obfuscateId((int) $row['id']) . ' (id: ' . $row['id'] . ')';
    }

    return $row;
}

/**
 * @return array|false
 */
function getLatestSpeedtestUsers()
{
    $pdo = getPdo();
    if (!($pdo instanceof PDO)) {
        return false;
    }

    try {
        $stmt = $pdo->query(
            'SELECT id, timestamp, ip, ispinfo, ua, lang, dl, ul, ping, jitter, log, extra
            FROM speedtest_users
            ORDER BY timestamp DESC
            LIMIT 100'
        );

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $i => $row) {
            $rows[$i]['id_formatted'] = (string) $row['id'];
            if (isObfuscationEnabled()) {
                $rows[$i]['id_formatted'] = obfuscateId((int) $row['id']) . ' (id: ' . $row['id'] . ')';
            }
        }
    } catch (Throwable $ignored) {
        return false;
    }

    return $rows;
}
