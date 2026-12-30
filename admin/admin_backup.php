<?php
declare(strict_types=1);

/**
 * Backup format: one JSON object per line, gzip-compressed when zlib is available. The first line identifies the
 * file. Admin accounts, password hashes, sessions and database credentials are never included.
 */

const BACKUP_FORMAT = 'speedtest-backup';
const BACKUP_TEXT_COLUMNS = ['ip', 'ispinfo', 'extra', 'ua', 'lang', 'dl', 'ul', 'ping', 'jitter', 'log'];
// link_secret keeps shared links working after a move to another server
const BACKUP_SETTING_KEYS = ['servers', 'logo', 'link_secret', 'legacy_max_id'];
const BACKUP_MAX_LINE = 2097152;

/**
 * Streams the backup and ends the request.
 */
function streamBackup(PDO $pdo)
{
    @set_time_limit(0);
    $gzip = function_exists('deflate_init') ? deflate_init(ZLIB_ENCODING_GZIP) : false;
    header('Content-Type: ' . ($gzip === false ? 'application/x-ndjson' : 'application/gzip'));
    header('Content-Disposition: attachment; filename="speedtest_backup_' . gmdate('Ymd_His') . '.ndjson' . ($gzip === false ? '' : '.gz') . '"');
    $write = static function (array $line) use ($gzip): void {
        $json = json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        echo $gzip === false ? $json : deflate_add($gzip, $json, ZLIB_NO_FLUSH);
    };

    $write(['format' => BACKUP_FORMAT, 'version' => 1, 'created' => gmdate('Y-m-d H:i:s')]);
    $stmt = $pdo->query('SELECT setting_key, setting_value FROM speedtest_settings');
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (in_array($row['setting_key'], array_merge(APP_SETTING_KEYS, BACKUP_SETTING_KEYS), true)) {
            $write(['type' => 'setting', 'key' => $row['setting_key'], 'value' => $row['setting_value']]);
        }
    }

    $stmt = $pdo->prepare('SELECT id, timestamp, ' . implode(', ', BACKUP_TEXT_COLUMNS) . ' FROM speedtest_users WHERE id > :last ORDER BY id LIMIT 200');
    $last = 0;
    do {
        $stmt->bindValue(':last', $last, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $last = (int) $row['id'];
            $row['id'] = $last;
            $write(['type' => 'result'] + $row);
        }
        flush();
    } while ($rows !== []);
    // Lets a restore detect a download that was cut off
    $write(['type' => 'end']);
    if ($gzip !== false) {
        echo deflate_add($gzip, '', ZLIB_FINISH);
    }
    exit;
}

/**
 * Adds the results of a backup and replaces the settings it contains. Results whose ID is already in use are skipped,
 * so restoring the same file twice changes nothing. Either the whole file is restored or nothing.
 *
 * @return array{error:?string,added:int,skipped:int}
 */
function restoreBackup(PDO $pdo, string $dbType, string $file): array
{
    @set_time_limit(0);
    $fail = static fn (string $error): array => ['error' => $error, 'added' => 0, 'skipped' => 0];
    $gz = function_exists('gzopen');
    $handle = $gz ? @gzopen($file, 'rb') : @fopen($file, 'rb');
    if ($handle === false) {
        return $fail('backup_format');
    }
    $readLine = static function () use ($gz, $handle): ?array {
        $line = $gz ? gzgets($handle, BACKUP_MAX_LINE) : fgets($handle, BACKUP_MAX_LINE);
        $decoded = is_string($line) ? json_decode($line, true) : null;
        return is_array($decoded) ? $decoded : null;
    };
    $header = $readLine();
    if (($header['format'] ?? '') !== BACKUP_FORMAT || ($header['version'] ?? 0) !== 1) {
        return $fail('backup_format');
    }

    $added = 0;
    $skipped = 0;
    $complete = false;
    $insert = $pdo->prepare('INSERT INTO speedtest_users (id, timestamp, ' . implode(', ', BACKUP_TEXT_COLUMNS) . ')
        VALUES (?, ?' . str_repeat(', ?', count(BACKUP_TEXT_COLUMNS)) . ')');
    $flush = static function (array $batch) use ($pdo, $insert, &$added, &$skipped): void {
        if ($batch === []) {
            return;
        }
        $stmt = $pdo->prepare('SELECT id FROM speedtest_users WHERE id IN (' . implode(',', array_fill(0, count($batch), '?')) . ')');
        $stmt->execute(array_keys($batch));
        $existing = array_flip(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
        foreach ($batch as $id => $values) {
            if (isset($existing[$id])) {
                $skipped++;
                continue;
            }
            $insert->execute($values);
            $added++;
        }
    };

    $pdo->beginTransaction();
    try {
        $batch = [];
        while (($line = $readLine()) !== null) {
            $type = $line['type'] ?? '';
            if ($type === 'end') {
                $complete = true;
                break;
            }
            if ($type === 'setting') {
                restoreSetting($pdo, (string) ($line['key'] ?? ''), (string) ($line['value'] ?? ''));
                continue;
            }
            $id = (int) ($line['id'] ?? 0);
            $time = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', substr((string) ($line['timestamp'] ?? ''), 0, 19));
            if ($type !== 'result' || $id < 1 || $id > DB_MAX_ID || $time === false) {
                break;
            }
            $values = [$id, $time->format('Y-m-d H:i:s')];
            foreach (BACKUP_TEXT_COLUMNS as $column) {
                $value = $line[$column] ?? null;
                $required = in_array($column, ['ip', 'ua', 'lang'], true);
                $values[] = is_scalar($value) ? (string) $value : ($required ? '' : null);
            }
            if (isset($batch[$id])) {
                $skipped++;
                continue;
            }
            $batch[$id] = $values;
            if (count($batch) >= 200) {
                $flush($batch);
                $batch = [];
            }
        }
        $flush($batch);
        if (!$complete) {
            $pdo->rollBack();
            return $fail('backup_damaged');
        }
        if ($dbType === 'postgresql') {
            // Explicit IDs do not advance the sequence that numbers new results
            $pdo->query("SELECT setval(pg_get_serial_sequence('speedtest_users', 'id'), GREATEST((SELECT COALESCE(MAX(id), 1) FROM speedtest_users), nextval(pg_get_serial_sequence('speedtest_users', 'id'))))")->fetchAll();
        }
        $pdo->commit();
    } catch (Throwable $ignored) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return $fail('backup_damaged');
    }
    return ['error' => null, 'added' => $added, 'skipped' => $skipped];
}

function restoreSetting(PDO $pdo, string $key, string $value): void
{
    if ($key === 'servers') {
        $servers = [];
        foreach ((array) json_decode($value, true) as $item) {
            $server = is_array($item) ? normalizeServer($item) : null;
            if ($server !== null && count($servers) < APP_MAX_SERVERS) {
                $servers[] = $server;
            }
        }
        saveServers($pdo, $servers);
    } elseif ($key === 'logo') {
        $parts = explode(';', $value, 2);
        $bytes = base64_decode($parts[1] ?? '', true);
        if (is_string($bytes)) {
            saveLogo($pdo, $bytes);
        }
    } elseif (($key === 'link_secret' && preg_match('/^[0-9a-f]{64}$/D', $value) === 1) || ($key === 'legacy_max_id' && preg_match('/^\d{1,10}$/D', $value) === 1)) {
        saveSetting($pdo, $key, $value);
    } elseif (in_array($key, APP_SETTING_KEYS, true)) {
        $clean = normalizeSetting($key, $value);
        if ($clean !== null && $clean !== '') {
            saveSetting($pdo, $key, $clean);
        }
    }
}
