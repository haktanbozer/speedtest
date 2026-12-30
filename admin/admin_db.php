<?php
declare(strict_types=1);

require_once __DIR__ . '/../results/telemetry_db.php';
require_once __DIR__ . '/../backend/getIP_util.php';

const ADMIN_LOCK_THRESHOLD = 5;
const ADMIN_USER_LOCK_THRESHOLD = 20;
const ADMIN_LOCK_WINDOW = 900;
const ADMIN_KNOWN_IP_TTL = 30 * 86400;
const ADMIN_SESSION_TTL = 43200;
// Hashes of discarded random passwords, checked for unknown usernames so that both cases take equally long
const ADMIN_DUMMY_HASH_BCRYPT = '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
const ADMIN_DUMMY_HASH_ARGON2ID = '$argon2id$v=19$m=65536,t=4,p=1$WUlhWTlTaVFwSzZoS1ZETQ$MpKm7VAqj/OJPqccCXVhJRwwnNGTHBdNdbafplxknDw';

/**
 * Fetches a single row and closes the cursor. On SQLite an open cursor keeps a read snapshot, and a later
 * write on the same connection then fails at once with "database is locked" if another request wrote meanwhile.
 *
 * @return array<string,mixed>|null
 */
function fetchOneRow(PDOStatement $stmt): ?array
{
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    return is_array($row) ? $row : null;
}

/**
 * Same as fetchOneRow() for the first column; false when there is no row.
 *
 * @return mixed
 */
function fetchOneValue(PDOStatement $stmt)
{
    $value = $stmt->fetchColumn();
    $stmt->closeCursor();
    return $value;
}

function getTelemetryDbType(): string
{
    $settings = loadTelemetrySettings();
    $type = $settings['db_type'] ?? 'sqlite';
    return is_string($type) && in_array($type, ['mysql', 'sqlite', 'postgresql'], true) ? $type : 'sqlite';
}

function ensureAdminSchema(PDO $pdo, string $dbType): void
{
    try {
        $pdo->query('SELECT 1 FROM speedtest_admin_meta LIMIT 1')->fetchAll();
        return;
    } catch (Throwable $ignored) {
        // tables missing: create them below
    }

    $pkByDbType = [
        'mysql' => 'INT NOT NULL AUTO_INCREMENT PRIMARY KEY',
        'postgresql' => 'SERIAL PRIMARY KEY',
    ];
    $pk = $pkByDbType[$dbType] ?? 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $engine = $dbType === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
    $inlineIndex = $dbType === 'mysql' ? ', INDEX idx_st_login_ip_time (ip_address, attempted_at), INDEX idx_st_login_user_time (username, attempted_at)' : '';

    $statements = [
        "CREATE TABLE IF NOT EXISTS speedtest_admins (
            id $pk,
            username VARCHAR(64) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            created_at BIGINT NOT NULL,
            updated_at BIGINT NOT NULL,
            last_login_at BIGINT NULL,
            last_login_ip VARCHAR(64) NULL
        )$engine",
        "CREATE TABLE IF NOT EXISTS speedtest_admin_sessions (
            id $pk,
            admin_id INT NOT NULL,
            token_hash CHAR(64) NOT NULL UNIQUE,
            csrf_token CHAR(64) NOT NULL,
            ip_address VARCHAR(64) NOT NULL,
            user_agent VARCHAR(255) NOT NULL,
            created_at BIGINT NOT NULL,
            last_seen_at BIGINT NOT NULL,
            expires_at BIGINT NOT NULL
        )$engine",
        "CREATE TABLE IF NOT EXISTS speedtest_login_attempts (
            id $pk,
            ip_address VARCHAR(64) NOT NULL,
            username VARCHAR(64) NOT NULL,
            success SMALLINT NOT NULL DEFAULT 0,
            attempted_at BIGINT NOT NULL$inlineIndex
        )$engine",
        "CREATE TABLE IF NOT EXISTS speedtest_admin_meta (
            meta_key VARCHAR(64) NOT NULL PRIMARY KEY,
            meta_value VARCHAR(255) NOT NULL
        )$engine",
    ];
    foreach ($statements as $sql) {
        $pdo->exec($sql);
    }
    if ($dbType !== 'mysql') {
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_st_login_ip_time ON speedtest_login_attempts (ip_address, attempted_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_st_login_user_time ON speedtest_login_attempts (username, attempted_at)');
    }
}

function getInstallSecret(PDO $pdo): string
{
    $select = $pdo->prepare("SELECT meta_value FROM speedtest_admin_meta WHERE meta_key = 'install_secret'");
    $select->execute();
    $value = fetchOneValue($select);
    if (is_string($value) && $value !== '') {
        return $value;
    }
    $secret = bin2hex(random_bytes(32));
    try {
        $ins = $pdo->prepare("INSERT INTO speedtest_admin_meta (meta_key, meta_value) VALUES ('install_secret', :v)");
        $ins->execute([':v' => $secret]);
        return $secret;
    } catch (Throwable $ignored) {
        $select->execute();
        $value = fetchOneValue($select);
        return is_string($value) && $value !== '' ? $value : $secret;
    }
}

function hashAdminPassword(string $plain): string
{
    $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    return password_hash($plain, $algo);
}

function verifyStoredHash(string $plain, string $stored): bool
{
    if (strpos($stored, 'pbkdf2_sha256$') === 0) {
        $parts = explode('$', $stored);
        if (count($parts) !== 4) {
            return false;
        }
        $iterations = (int) $parts[1];
        $salt = ctype_xdigit($parts[2]) && strlen($parts[2]) % 2 === 0 ? hex2bin($parts[2]) : false;
        if ($iterations < 1 || $iterations > 5000000 || $salt === false) {
            return false;
        }
        $calc = hash_pbkdf2('sha256', $plain, $salt, $iterations, 0, false);
        return hash_equals(strtolower($parts[3]), $calc);
    }
    return password_verify($plain, $stored);
}

/**
 * Returns the variant of the password that matches (as typed, or without surrounding spaces), or null.
 */
function verifyPasswordOrTrimmed(string $plain, string $storedHash): ?string
{
    if (verifyStoredHash($plain, $storedHash)) {
        return $plain;
    }
    $trimmed = trim($plain);
    return $trimmed !== '' && $trimmed !== $plain && verifyStoredHash($trimmed, $storedHash) ? $trimmed : null;
}

function verifyAndUpgradePassword(PDO $pdo, int $adminId, string $plain, string $storedHash): bool
{
    $plain = verifyPasswordOrTrimmed($plain, $storedHash);
    if ($plain === null) {
        return false;
    }
    $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    if (strpos($storedHash, 'pbkdf2_sha256$') === 0 || password_needs_rehash($storedHash, $algo)) {
        try {
            $upd = $pdo->prepare('UPDATE speedtest_admins SET password_hash = :h, updated_at = :t WHERE id = :id');
            $upd->execute([':h' => hashAdminPassword($plain), ':t' => time(), ':id' => $adminId]);
        } catch (Throwable $ignored) {
            // upgrade is best-effort
        }
    }
    return true;
}

function isValidAdminUsername(string $u): bool
{
    return preg_match('/^[A-Za-z0-9_.-]{3,64}$/', $u) === 1;
}

function ensureInitialAdminSeeded(PDO $pdo): bool
{
    $count = (int) $pdo->query('SELECT COUNT(*) FROM speedtest_admins')->fetchColumn();
    if ($count > 0) {
        return true;
    }
    $s = loadTelemetrySettings();
    $envUser = getenv('ADMIN_USER');
    $user = is_string($envUser) && trim($envUser) !== ''
        ? trim($envUser)
        : (isset($s['admin_initial_username']) && is_string($s['admin_initial_username']) && trim($s['admin_initial_username']) !== ''
            ? trim($s['admin_initial_username'])
            : 'admin');
    if (!isValidAdminUsername($user)) {
        return false;
    }

    $hash = '';
    if (isset($s['admin_initial_password_hash']) && is_string($s['admin_initial_password_hash'])) {
        $hash = trim($s['admin_initial_password_hash']);
    }
    if ($hash === '') {
        $plain = '';
        foreach ([getenv('ADMIN_PASSWORD'), getenv('PASSWORD'), $s['stats_password'] ?? ''] as $candidate) {
            if (is_string($candidate) && $candidate !== '' && $candidate !== 'PASSWORD') {
                $plain = $candidate;
                break;
            }
        }
        if ($plain === '') {
            return false;
        }
        $hash = hashAdminPassword($plain);
    }

    try {
        $now = time();
        $ins = $pdo->prepare('INSERT INTO speedtest_admins (username, password_hash, created_at, updated_at) VALUES (:u, :h, :c, :c2)');
        $ins->execute([':u' => $user, ':h' => $hash, ':c' => $now, ':c2' => $now]);
    } catch (Throwable $ignored) {
        // concurrent seeding race: treat as seeded if a row exists now
    }
    return (int) $pdo->query('SELECT COUNT(*) FROM speedtest_admins')->fetchColumn() > 0;
}

/**
 * Seconds until the oldest of the newest $threshold failures leaves the lock window (0 = not locked).
 *
 * @param array<string,mixed> $params
 */
function failureLockSeconds(PDO $pdo, string $condition, array $params, int $threshold): int
{
    $stmt = $pdo->prepare(
        'SELECT attempted_at FROM speedtest_login_attempts
         WHERE ' . $condition . ' AND success = 0 AND attempted_at >= :since
         ORDER BY attempted_at DESC LIMIT ' . $threshold
    );
    $stmt->execute($params + [':since' => time() - ADMIN_LOCK_WINDOW]);
    $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if (count($rows) < $threshold) {
        return 0;
    }
    return max(1, (int) $rows[$threshold - 1] + ADMIN_LOCK_WINDOW - time());
}

/**
 * Locks by IP, and by username across all IPs so that rotating addresses does not give unlimited guesses.
 * An IP that recently signed in to the account skips the username lock (never the IP lock), so strangers
 * cannot lock an admin out of their usual address.
 *
 * @param int|null $beforeId only count attempts recorded before this one
 */
function getLockoutRemainingSeconds(PDO $pdo, string $ip, string $username, ?int $beforeId = null): int
{
    $extra = $beforeId === null ? '' : ' AND id < :before';
    $extraParams = $beforeId === null ? [] : [':before' => $beforeId];

    $byIp = failureLockSeconds($pdo, 'ip_address = :ip' . $extra, [':ip' => $ip] + $extraParams, ADMIN_LOCK_THRESHOLD);
    if ($byIp > 0) {
        return $byIp;
    }

    $username = cleanText($username, 64);
    $byUser = failureLockSeconds($pdo, 'username = :u' . $extra, [':u' => $username] + $extraParams, ADMIN_USER_LOCK_THRESHOLD);
    if ($byUser === 0) {
        return 0;
    }
    $known = $pdo->prepare('SELECT COUNT(*) FROM speedtest_login_attempts WHERE ip_address = :ip AND username = :u AND success = 1 AND attempted_at >= :since');
    $known->execute([':ip' => $ip, ':u' => $username, ':since' => time() - ADMIN_KNOWN_IP_TTL]);
    return (int) fetchOneValue($known) > 0 ? 0 : $byUser;
}

/**
 * Databases refuse text with invalid UTF-8 or NUL characters.
 */
function cleanText(string $text, int $maxLength): string
{
    return mb_substr(str_replace("\0", '', mb_scrub($text, 'UTF-8')), 0, $maxLength, 'UTF-8');
}

function recordLoginAttempt(PDO $pdo, string $ip, string $username, bool $success): int
{
    $stmt = $pdo->prepare('INSERT INTO speedtest_login_attempts (ip_address, username, success, attempted_at) VALUES (:ip, :u, :s, :t)');
    $stmt->execute([':ip' => $ip, ':u' => cleanText($username, 64), ':s' => $success ? 1 : 0, ':t' => time()]);
    return (int) $pdo->lastInsertId();
}

/**
 * @return array{ok:bool,token:?string,error:string}
 */
function attemptAdminLogin(PDO $pdo, string $username, string $password, string $ip, string $ua): array
{
    // Record the attempt before checking the password, so parallel requests cannot all slip past the limit
    $attemptId = recordLoginAttempt($pdo, $ip, $username, false);
    if (getLockoutRemainingSeconds($pdo, $ip, $username, $attemptId) > 0) {
        $pdo->prepare('DELETE FROM speedtest_login_attempts WHERE id = :id')->execute([':id' => $attemptId]);
        return ['ok' => false, 'token' => null, 'error' => 'locked'];
    }

    $stmt = $pdo->prepare('SELECT id, username, password_hash FROM speedtest_admins WHERE username = :u');
    $stmt->execute([':u' => cleanText($username, 64)]);
    $admin = fetchOneRow($stmt);

    if ($admin === null) {
        verifyPasswordOrTrimmed($password, defined('PASSWORD_ARGON2ID') ? ADMIN_DUMMY_HASH_ARGON2ID : ADMIN_DUMMY_HASH_BCRYPT);
        return ['ok' => false, 'token' => null, 'error' => 'invalid'];
    }

    $adminId = (int) $admin['id'];
    if (!verifyAndUpgradePassword($pdo, $adminId, $password, (string) $admin['password_hash'])) {
        return ['ok' => false, 'token' => null, 'error' => 'invalid'];
    }

    $rawToken = bin2hex(random_bytes(32));
    $now = time();
    $ins = $pdo->prepare(
        'INSERT INTO speedtest_admin_sessions (admin_id, token_hash, csrf_token, ip_address, user_agent, created_at, last_seen_at, expires_at)
         VALUES (:a, :th, :csrf, :ip, :ua, :c, :l, :e)'
    );
    $ins->execute([
        ':a' => $adminId,
        ':th' => hash('sha256', $rawToken),
        ':csrf' => bin2hex(random_bytes(32)),
        ':ip' => $ip,
        ':ua' => cleanText($ua, 255),
        ':c' => $now,
        ':l' => $now,
        ':e' => $now + ADMIN_SESSION_TTL,
    ]);

    $pdo->prepare('UPDATE speedtest_admins SET last_login_at = :t, last_login_ip = :ip WHERE id = :id')
        ->execute([':t' => $now, ':ip' => $ip, ':id' => $adminId]);
    $pdo->prepare('DELETE FROM speedtest_login_attempts WHERE ip_address = :ip AND success = 0')->execute([':ip' => $ip]);
    recordLoginAttempt($pdo, $ip, $username, true);
    $pdo->prepare('DELETE FROM speedtest_admin_sessions WHERE expires_at < :t')->execute([':t' => $now]);

    return ['ok' => true, 'token' => $rawToken, 'error' => ''];
}

/**
 * @return array<string,mixed>|null
 */
function authenticateAdminSession(PDO $pdo, string $rawToken): ?array
{
    if (preg_match('/^[a-f0-9]{64}$/', $rawToken) !== 1) {
        return null;
    }
    $stmt = $pdo->prepare(
        'SELECT s.id AS session_id, s.admin_id, s.csrf_token, s.ip_address, s.user_agent, s.created_at, s.last_seen_at, s.expires_at,
                a.username
         FROM speedtest_admin_sessions s
         JOIN speedtest_admins a ON a.id = s.admin_id
         WHERE s.token_hash = :th AND s.expires_at > :now'
    );
    $stmt->execute([':th' => hash('sha256', $rawToken), ':now' => time()]);
    $row = fetchOneRow($stmt);
    if ($row === null) {
        return null;
    }
    $now = time();
    if ($now - (int) $row['last_seen_at'] > 60) {
        $pdo->prepare('UPDATE speedtest_admin_sessions SET last_seen_at = :l, expires_at = :e WHERE id = :id')
            ->execute([':l' => $now, ':e' => $now + ADMIN_SESSION_TTL, ':id' => (int) $row['session_id']]);
    }
    return $row;
}

function revokeSessionById(PDO $pdo, int $sessionId, int $adminId): void
{
    $pdo->prepare('DELETE FROM speedtest_admin_sessions WHERE id = :id AND admin_id = :a')
        ->execute([':id' => $sessionId, ':a' => $adminId]);
}

function revokeOtherSessions(PDO $pdo, int $adminId, int $keepSessionId): void
{
    $pdo->prepare('DELETE FROM speedtest_admin_sessions WHERE admin_id = :a AND id <> :k')
        ->execute([':a' => $adminId, ':k' => $keepSessionId]);
}

function unlockIpAddress(PDO $pdo, string $ip): void
{
    $pdo->prepare('DELETE FROM speedtest_login_attempts WHERE ip_address = :ip AND success = 0')->execute([':ip' => $ip]);
}

/**
 * @return list<array<string,mixed>>
 */
function listAdmins(PDO $pdo): array
{
    return $pdo->query('SELECT id, username, created_at, last_login_at, last_login_ip FROM speedtest_admins ORDER BY id ASC')
        ->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * @return list<array<string,mixed>>
 */
function listSessions(PDO $pdo, int $adminId): array
{
    $stmt = $pdo->prepare('SELECT id, ip_address, user_agent, created_at, last_seen_at, expires_at FROM speedtest_admin_sessions WHERE admin_id = :a AND expires_at > :n ORDER BY last_seen_at DESC');
    $stmt->execute([':a' => $adminId, ':n' => time()]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * @return array{attempts:list<array<string,mixed>>,locked:list<array<string,mixed>>}
 */
function listLoginActivity(PDO $pdo): array
{
    $attempts = $pdo->query('SELECT ip_address, username, success, attempted_at FROM speedtest_login_attempts ORDER BY id DESC LIMIT 30')
        ->fetchAll(PDO::FETCH_ASSOC);
    $stmt = $pdo->prepare('SELECT ip_address, COUNT(*) AS c, MAX(attempted_at) AS last_at FROM speedtest_login_attempts WHERE success = 0 AND attempted_at >= :s GROUP BY ip_address');
    $stmt->execute([':s' => time() - ADMIN_LOCK_WINDOW]);
    $locked = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ((int) $r['c'] >= ADMIN_LOCK_THRESHOLD) {
            $locked[] = $r;
        }
    }
    return ['attempts' => $attempts, 'locked' => $locked];
}

function createAdminAccount(PDO $pdo, string $username, string $password): ?string
{
    if (!isValidAdminUsername($username)) {
        return 'bad_username';
    }
    if (mb_strlen($password) < 10) {
        return 'weak_password';
    }
    $exists = $pdo->prepare('SELECT COUNT(*) FROM speedtest_admins WHERE username = :u');
    $exists->execute([':u' => $username]);
    if ((int) fetchOneValue($exists) > 0) {
        return 'exists';
    }
    $now = time();
    $pdo->prepare('INSERT INTO speedtest_admins (username, password_hash, created_at, updated_at) VALUES (:u, :h, :c, :c2)')
        ->execute([':u' => $username, ':h' => hashAdminPassword($password), ':c' => $now, ':c2' => $now]);
    return null;
}

function deleteAdminAccount(PDO $pdo, int $targetId, int $selfId): ?string
{
    if ($targetId === $selfId) {
        return 'self_delete';
    }
    if ((int) $pdo->query('SELECT COUNT(*) FROM speedtest_admins')->fetchColumn() <= 1) {
        return 'last_admin';
    }
    $pdo->prepare('DELETE FROM speedtest_admin_sessions WHERE admin_id = :a')->execute([':a' => $targetId]);
    $pdo->prepare('DELETE FROM speedtest_admins WHERE id = :a')->execute([':a' => $targetId]);
    return null;
}

function changeAdminCredentials(PDO $pdo, int $adminId, int $keepSessionId, string $currentPassword, string $newUsername, string $newPassword): ?string
{
    $stmt = $pdo->prepare('SELECT username, password_hash FROM speedtest_admins WHERE id = :id');
    $stmt->execute([':id' => $adminId]);
    $row = fetchOneRow($stmt);
    if ($row === null || !verifyStoredHash($currentPassword, (string) $row['password_hash'])) {
        return 'wrong_current';
    }
    $newUsername = trim($newUsername);
    if ($newUsername === '') {
        $newUsername = (string) $row['username'];
    }
    if (!isValidAdminUsername($newUsername)) {
        return 'bad_username';
    }
    if ($newUsername !== $row['username']) {
        $dup = $pdo->prepare('SELECT COUNT(*) FROM speedtest_admins WHERE username = :u AND id <> :id');
        $dup->execute([':u' => $newUsername, ':id' => $adminId]);
        if ((int) fetchOneValue($dup) > 0) {
            return 'exists';
        }
    }
    $hash = (string) $row['password_hash'];
    if ($newPassword !== '') {
        if (mb_strlen($newPassword) < 10) {
            return 'weak_password';
        }
        $hash = hashAdminPassword($newPassword);
    }
    $pdo->prepare('UPDATE speedtest_admins SET username = :u, password_hash = :h, updated_at = :t WHERE id = :id')
        ->execute([':u' => $newUsername, ':h' => $hash, ':t' => time(), ':id' => $adminId]);
    revokeOtherSessions($pdo, $adminId, $keepSessionId);
    return null;
}

function extractIspName(?string $rawIspJson): string
{
    if ($rawIspJson === null || $rawIspJson === '') {
        return '';
    }
    $decoded = json_decode($rawIspJson, true);
    $ps = is_array($decoded) && isset($decoded['processedString']) && is_string($decoded['processedString']) ? $decoded['processedString'] : '';
    $pos = strpos($ps, ' - ');
    if ($pos === false) {
        return '';
    }
    $isp = substr($ps, $pos + 3);
    $isp = (string) preg_replace('/\s*\((?:<)?\d+\s*(?:km|mi)\)\s*$/i', '', $isp);
    $isp = (string) preg_replace('/,\s*[A-Z]{2}$/', '', $isp);
    return trim($isp);
}

function numOrNull($v): ?float
{
    return is_string($v) && is_numeric($v) ? (float) $v : (is_int($v) || is_float($v) ? (float) $v : null);
}

/**
 * @param array<string,mixed> $row
 * @return array<string,mixed>
 */
function formatRecordRow(PDO $pdo, array $row): array
{
    $id = (int) ($row['id'] ?? 0);
    $row['share_id'] = resultLinkId($pdo, $id);
    $row['timestamp'] = utcToDisplay((string) ($row['timestamp'] ?? ''));
    $row['isp'] = extractIspName(isset($row['ispinfo']) ? (string) $row['ispinfo'] : null);
    return $row;
}

/**
 * @return array<string,mixed>
 */
function getDashboardMetrics(PDO $pdo): array
{
    $total = (int) $pdo->query('SELECT COUNT(*) FROM speedtest_users')->fetchColumn();
    $rows = $pdo->query('SELECT id, timestamp, ip, ispinfo, ua, lang, dl, ul, ping, jitter, extra FROM speedtest_users ORDER BY id DESC LIMIT 5000')
        ->fetchAll(PDO::FETCH_ASSOC);

    // Counted by the database, because busy sites have more records per week than are loaded here
    $since = $pdo->prepare('SELECT COUNT(*) FROM speedtest_users WHERE timestamp >= ?');
    $counts = [];
    foreach ([1, 7] as $days) {
        $since->execute([gmdate('Y-m-d H:i:s', time() - $days * 86400)]);
        $counts[] = (int) fetchOneValue($since);
    }
    [$last24, $last7] = $counts;
    $dl = [];
    $ul = [];
    $ping = [];
    $jit = [];
    $daily = [];
    $today = new DateTimeImmutable('today', displayTimezone());
    for ($i = 13; $i >= 0; $i--) {
        $d = $today->modify("-{$i} days")->format('Y-m-d');
        $daily[$d] = ['date' => $d, 'count' => 0, 'dl_sum' => 0.0, 'dl_n' => 0, 'ul_sum' => 0.0, 'ul_n' => 0];
    }
    $isps = [];
    foreach ($rows as $r) {
        $ts = strtotime(($r['timestamp'] ?? '') . ' UTC');
        $d = numOrNull($r['dl'] ?? null);
        $u = numOrNull($r['ul'] ?? null);
        $p = numOrNull($r['ping'] ?? null);
        $j = numOrNull($r['jitter'] ?? null);
        if ($d !== null && $d > 0) {
            $dl[] = $d;
        }
        if ($u !== null && $u > 0) {
            $ul[] = $u;
        }
        if ($p !== null && $p > 0) {
            $ping[] = $p;
        }
        if ($j !== null && $j >= 0) {
            $jit[] = $j;
        }
        if ($ts !== false) {
            $key = utcToDisplay((string) $r['timestamp'], 'Y-m-d');
            if (isset($daily[$key])) {
                $daily[$key]['count']++;
                if ($d !== null && $d > 0) {
                    $daily[$key]['dl_sum'] += $d;
                    $daily[$key]['dl_n']++;
                }
                if ($u !== null && $u > 0) {
                    $daily[$key]['ul_sum'] += $u;
                    $daily[$key]['ul_n']++;
                }
            }
        }
        $isp = extractIspName(isset($r['ispinfo']) ? (string) $r['ispinfo'] : null);
        if ($isp !== '') {
            $isps[$isp] = ($isps[$isp] ?? 0) + 1;
        }
    }
    arsort($isps);
    $top = [];
    foreach (array_slice($isps, 0, 8, true) as $name => $count) {
        $top[] = ['name' => (string) $name, 'count' => $count];
    }
    $avg = static fn (array $a): float => $a === [] ? 0.0 : array_sum($a) / count($a);

    $dailyOut = [];
    foreach ($daily as $day) {
        $dailyOut[] = [
            'date' => $day['date'],
            'count' => $day['count'],
            'avg_dl' => $day['dl_n'] > 0 ? round($day['dl_sum'] / $day['dl_n'], 2) : 0,
            'avg_ul' => $day['ul_n'] > 0 ? round($day['ul_sum'] / $day['ul_n'], 2) : 0,
        ];
    }

    return [
        'total' => $total,
        'sample' => count($rows),
        'last24' => $last24,
        'last7' => $last7,
        'avg_dl' => round($avg($dl), 2),
        'max_dl' => $dl === [] ? 0 : round(max($dl), 2),
        'avg_ul' => round($avg($ul), 2),
        'max_ul' => $ul === [] ? 0 : round(max($ul), 2),
        'avg_ping' => round($avg($ping), 2),
        'avg_jitter' => round($avg($jit), 2),
        'daily' => $dailyOut,
        'top_isps' => $top,
        'recent' => array_map(static fn (array $r): array => formatRecordRow($pdo, $r), array_slice($rows, 0, 5)),
    ];
}

function tsColumn(string $dbType): string
{
    return $dbType === 'postgresql' ? '"timestamp"' : '`timestamp`';
}

function escapeLike(string $s): string
{
    return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $s);
}

function isValidDateInput(string $d): bool
{
    return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
}

/**
 * @return array{0:string,1:array<string,mixed>}
 */
function buildRecordFilter(PDO $pdo, string $dbType, string $query, string $dateFrom, string $dateTo): array
{
    $where = [];
    $params = [];
    $query = trim(cleanText($query, 200));
    if ($query !== '') {
        $or = ['ip LIKE :q1 ESCAPE \'!\'', 'ispinfo LIKE :q2 ESCAPE \'!\'', 'ua LIKE :q3 ESCAPE \'!\''];
        $params[':q1'] = '%' . escapeLike($query) . '%';
        $params[':q2'] = '%' . escapeLike($query) . '%';
        $params[':q3'] = '%' . escapeLike($query) . '%';
        $id = -1;
        if (ctype_digit($query) && strlen($query) <= 10) {
            $id = (int) $query;
        } else {
            $id = parseResultLinkId($pdo, $query) ?? -1;
        }
        if ($id >= 0 && $id <= DB_MAX_ID) {
            $or[] = 'id = :qid';
            $params[':qid'] = $id;
        }
        $where[] = '(' . implode(' OR ', $or) . ')';
    }
    $ts = tsColumn($dbType);
    if ($dateFrom !== '' && isValidDateInput($dateFrom)) {
        $where[] = "$ts >= :df";
        $params[':df'] = displayToUtc($dateFrom . ' 00:00:00');
    }
    if ($dateTo !== '' && isValidDateInput($dateTo)) {
        $where[] = "$ts <= :dt";
        $params[':dt'] = displayToUtc($dateTo . ' 23:59:59');
    }
    return [$where === [] ? '' : ' WHERE ' . implode(' AND ', $where), $params];
}

/**
 * @return array{rows:list<array<string,mixed>>,total:int,page:int,totalPages:int}
 */
function searchSpeedtestRecords(PDO $pdo, string $dbType, string $query, string $dateFrom, string $dateTo, int $page, int $perPage): array
{
    [$where, $params] = buildRecordFilter($pdo, $dbType, $query, $dateFrom, $dateTo);
    $perPage = max(5, min(100, $perPage));
    $count = $pdo->prepare('SELECT COUNT(*) FROM speedtest_users' . $where);
    $count->execute($params);
    $total = (int) fetchOneValue($count);
    $totalPages = max(1, (int) ceil($total / $perPage));
    $page = max(1, min($totalPages, $page));

    $stmt = $pdo->prepare(
        'SELECT id, timestamp, ip, ispinfo, ua, lang, dl, ul, ping, jitter, log, extra FROM speedtest_users'
        . $where . ' ORDER BY id DESC LIMIT :lim OFFSET :off'
    );
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':off', ($page - 1) * $perPage, PDO::PARAM_INT);
    $stmt->execute();
    $rows = array_map(static fn (array $r): array => formatRecordRow($pdo, $r), $stmt->fetchAll(PDO::FETCH_ASSOC));

    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'totalPages' => $totalPages];
}

/**
 * @param list<int> $ids
 */
function deleteSpeedtestRecords(PDO $pdo, array $ids): int
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0 && $i <= DB_MAX_ID)));
    $deleted = 0;
    foreach (array_chunk($ids, 500) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $stmt = $pdo->prepare("DELETE FROM speedtest_users WHERE id IN ($ph)");
        $stmt->execute($chunk);
        $deleted += $stmt->rowCount();
    }
    return $deleted;
}

function cleanupSpeedtestRecords(PDO $pdo, string $dbType, string $mode, int $days = 90): int
{
    $now = time();
    if ($mode === 'failed') {
        $stmt = $pdo->prepare(
            "DELETE FROM speedtest_users WHERE dl = 'Fail' OR ul = 'Fail'
             OR ((dl IS NULL OR dl = '' OR dl = '0.00') AND (ul IS NULL OR ul = '' OR ul = '0.00'))"
        );
        $stmt->execute();
        return $stmt->rowCount();
    }
    if ($mode === 'older_than') {
        $days = max(1, min(3650, $days));
        $stmt = $pdo->prepare('DELETE FROM speedtest_users WHERE ' . tsColumn($dbType) . ' < :cut');
        $stmt->execute([':cut' => gmdate('Y-m-d H:i:s', $now - $days * 86400)]);
        return $stmt->rowCount();
    }
    if ($mode === 'audit') {
        $a = $pdo->prepare('DELETE FROM speedtest_admin_sessions WHERE expires_at < :t');
        $a->execute([':t' => $now]);
        $b = $pdo->prepare('DELETE FROM speedtest_login_attempts WHERE attempted_at < :t');
        $b->execute([':t' => $now - 30 * 86400]);
        return $a->rowCount() + $b->rowCount();
    }
    return 0;
}

function csvSafeCell($v): string
{
    $s = (string) ($v ?? '');
    if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        $s = "'" . $s;
    }
    return '"' . str_replace('"', '""', str_replace(["\r\n", "\r", "\n"], ' ', $s)) . '"';
}

/**
 * Streams the export and ends the request.
 */
function streamCsvExport(PDO $pdo, string $dbType, string $query, string $dateFrom, string $dateTo)
{
    [$where, $params] = buildRecordFilter($pdo, $dbType, $query, $dateFrom, $dateTo);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="speedtest_' . date('Ymd_His') . '.csv"');
    echo "\xEF\xBB\xBF";
    echo "ID;Tarih;IP;ISS;Indirme_Mbps;Yukleme_Mbps;Ping_ms;Jitter_ms;Tarayici;Dil\r\n";

    $lastId = DB_MAX_ID;
    $sql = 'SELECT id, timestamp, ip, ispinfo, ua, lang, dl, ul, ping, jitter FROM speedtest_users'
        . ($where === '' ? ' WHERE id <= :last' : $where . ' AND id <= :last')
        . ' ORDER BY id DESC LIMIT 500';
    $stmt = $pdo->prepare($sql);
    @set_time_limit(0);
    while (true) {
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':last', $lastId, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            break;
        }
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $lastId = $id - 1;
            $cells = [
                resultLinkId($pdo, $id),
                utcToDisplay((string) $r['timestamp']), $r['ip'], extractIspName((string) ($r['ispinfo'] ?? '')),
                $r['dl'], $r['ul'], $r['ping'], $r['jitter'], $r['ua'], $r['lang'],
            ];
            echo implode(';', array_map('csvSafeCell', $cells)) . "\r\n";
        }
        flush();
    }
    exit;
}
