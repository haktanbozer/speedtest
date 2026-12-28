<?php
declare(strict_types=1);

require_once __DIR__ . '/idObfuscation.php';

define('TELEMETRY_SETTINGS_FILE', __DIR__ . '/telemetry_settings.php');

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

            return new PDO($dsn, $MySql_username, $MySql_password, $pdoOptions);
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

            return $pdo;
        }

        if ($db_type === 'postgresql') {
            if (!isset($PostgreSql_hostname, $PostgreSql_databasename, $PostgreSql_username, $PostgreSql_password)) {
                return false;
            }

            $dsn = 'pgsql:host=' . $PostgreSql_hostname . ';dbname=' . $PostgreSql_databasename;

            return new PDO($dsn, $PostgreSql_username, $PostgreSql_password, $pdoOptions);
        }
    } catch (Throwable $ignored) {
        return false;
    }

    return false;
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
