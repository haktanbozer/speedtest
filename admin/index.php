<?php
declare(strict_types=1);

@ini_set('display_errors', '0');

require_once __DIR__ . '/admin_db.php';

/* ------------------------------------------------------------------ helpers */

function e($v): string
{
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function selfUrl(array $q = []): string
{
    $path = strtok((string) ($_SERVER['REQUEST_URI'] ?? 'index.php'), '?');
    if ($path === false || $path === '') {
        $path = 'index.php';
    }
    return $path . ($q === [] ? '' : '?' . http_build_query($q));
}

function isHttpsRequest(): bool
{
    return (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
        || (int) ($_SERVER['SERVER_PORT'] ?? 80) === 443;
}

function setSecureCookie(string $name, string $value, int $expires, bool $secure): void
{
    setcookie($name, $value, [
        'expires' => $expires,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function sendAdminHeaders(): void
{
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; connect-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'self'");
}

function fmtNum($v): string
{
    return is_numeric($v) ? number_format((float) $v, 2, '.', '') : e($v === null || $v === '' ? '—' : $v);
}

function fmtTime($ts): string
{
    return is_numeric($ts) && (int) $ts > 0 ? utcToDisplay(gmdate('Y-m-d H:i:s', (int) $ts)) : '—';
}

/* -------------------------------------------------------------- translations */

$TX = [
    'tr' => [
        'title' => 'Yönetim Paneli', 'theme' => 'Tema değiştir', 'sub' => 'Hız Testi telemetri ve güvenlik yönetimi', 'site' => 'Siteye Dön',
        'username' => 'Kullanıcı Adı', 'password' => 'Parola', 'sign_in' => 'Giriş Yap', 'sign_out' => 'Çıkış Yap',
        'invalid' => 'Kullanıcı adı veya parola hatalı.', 'locked' => 'Çok fazla hatalı deneme. %d dakika sonra tekrar deneyin.',
        'csrf_fail' => 'Güvenlik anahtarı doğrulanamadı. Sayfayı yenileyip tekrar deneyin.',
        'not_seeded' => 'Yönetici hesabı henüz tanımlı değil. Sunucuda ADMIN_PASSWORD ortam değişkenini veya results/telemetry_settings.php içindeki $admin_initial_password_hash değerini ayarlayıp sayfayı yenileyin.',
        'db_error' => 'Veritabanına bağlanılamadı. results/telemetry_settings.php ayarlarını ve PDO eklentisini kontrol edin.',
        'tab_overview' => 'Genel Bakış', 'tab_tests' => 'Test Kayıtları', 'tab_security' => 'Güvenlik & Hesap', 'tab_system' => 'Sistem & Bakım',
        'k_total' => 'Toplam Test', 'k_24h' => 'Son 24 Saat', 'k_7d' => 'Son 7 Gün', 'k_dl' => 'Ort. İndirme', 'k_ul' => 'Ort. Yükleme', 'k_ping' => 'Ort. Ping', 'k_jit' => 'Ort. Jitter',
        'max' => 'En yüksek', 'chart' => 'Son 14 Gün Test Trafiği', 'chart_note' => 'Son 5000 kayıt üzerinden hesaplanır. Çizgiler sağdaki Mbps ölçeğine göredir.', 'leg_count' => 'Test sayısı', 'tz_note' => 'Saat dilimi: %s', 'top_isps' => 'En Çok Test Yapan İSS\'ler', 'latest' => 'Son Testler', 'no_data' => 'Henüz veri yok.',
        'search_ph' => 'ID, IP, İSS veya tarayıcı ara', 'date_from' => 'Başlangıç', 'date_to' => 'Bitiş', 'per_page' => 'Sayfa başına', 'filter' => 'Filtrele', 'export' => 'CSV İndir',
        'del_selected' => 'Seçilenleri Sil', 'col_id' => 'ID', 'col_date' => 'Tarih', 'col_ip' => 'IP', 'col_isp' => 'İSS', 'col_dl' => 'İndirme', 'col_ul' => 'Yükleme', 'col_ping' => 'Ping', 'col_jit' => 'Jitter', 'col_act' => 'İşlem',
        'card' => 'Kart', 'details' => 'Detay', 'delete' => 'Sil', 'confirm_del' => 'Bu kayıt kalıcı olarak silinsin mi?', 'confirm_bulk' => 'Seçili kayıtlar kalıcı olarak silinsin mi?', 'no_records' => 'Kayıt bulunamadı.',
        'page' => 'Sayfa', 'of' => '/', 'prev' => 'Önceki', 'next' => 'Sonraki', 'records' => 'kayıt', 'close' => 'Kapat',
        'acc_title' => 'Hesabım', 'cur_pw' => 'Mevcut parola', 'new_user' => 'Yeni kullanıcı adı (isteğe bağlı)', 'new_pw' => 'Yeni parola (en az 10 karakter, boş bırakılırsa değişmez)', 'save' => 'Kaydet',
        'admins' => 'Yönetici Hesapları', 'add_admin' => 'Yeni Yönetici Ekle', 'created' => 'Oluşturulma', 'last_login' => 'Son giriş', 'sessions' => 'Aktif Oturumlar', 'this_session' => 'Bu oturum', 'revoke' => 'Kapat', 'revoke_others' => 'Diğer Tüm Oturumları Kapat',
        'browser' => 'Tarayıcı', 'last_seen' => 'Son görülme', 'activity' => 'Son Giriş Denemeleri', 'result' => 'Sonuç', 'ok' => 'Başarılı', 'fail' => 'Başarısız', 'locked_ips' => 'Kilitli IP Adresleri', 'unlock' => 'Kilidi Aç', 'none' => 'Yok',
        'php_ver' => 'PHP Sürümü', 'db_drv' => 'Veritabanı', 'ext' => 'Eklentiler', 'maint' => 'Bakım İşlemleri',
        'm_failed' => 'Başarısız Testleri Temizle', 'm_failed_d' => 'İndirme/yükleme değeri "Fail" veya boş olan kayıtları siler.',
        'm_old' => 'Eski Kayıtları Sil', 'm_old_d' => 'Seçilen günden eski test kayıtlarını siler.', 'days' => 'gün',
        'm_audit' => 'Oturum ve Deneme Günlüğünü Temizle', 'm_audit_d' => 'Süresi dolan oturumları ve 30 günden eski giriş denemelerini siler.', 'run' => 'Çalıştır',
        'reset_t' => 'Parolayı Unutursanız', 'reset_b' => 'phpMyAdmin\'de speedtest_admins tablosunu boşaltın (TRUNCATE TABLE speedtest_admins;) ve results/telemetry_settings.php içindeki $admin_initial_password_hash değerini ya da ADMIN_PASSWORD ortam değişkenini ayarlayıp paneli yenileyin.',
        'f_deleted' => '%d kayıt silindi.', 'f_cleaned' => '%d kayıt temizlendi.', 'f_saved' => 'Hesap bilgileri güncellendi. Diğer oturumlar kapatıldı.', 'f_admin_added' => 'Yönetici eklendi.', 'f_admin_deleted' => 'Yönetici silindi.', 'f_revoked' => 'Oturum kapatıldı.', 'f_unlocked' => 'IP kilidi kaldırıldı.',
        'e_wrong_current' => 'Mevcut parola hatalı.', 'e_bad_username' => 'Kullanıcı adı 3-64 karakter olmalı (harf, rakam, . _ -).', 'e_weak_password' => 'Parola en az 10 karakter olmalı.', 'e_exists' => 'Bu kullanıcı adı zaten kayıtlı.', 'e_self_delete' => 'Kendi hesabınızı silemezsiniz.', 'e_last_admin' => 'Son yönetici hesabı silinemez.',
    ],
    'en' => [
        'title' => 'Admin Panel', 'theme' => 'Toggle theme', 'sub' => 'Speedtest telemetry and security management', 'site' => 'Back to Site',
        'username' => 'Username', 'password' => 'Password', 'sign_in' => 'Sign In', 'sign_out' => 'Sign Out',
        'invalid' => 'Invalid username or password.', 'locked' => 'Too many failed attempts. Try again in %d minutes.',
        'csrf_fail' => 'Security token could not be verified. Reload the page and try again.',
        'not_seeded' => 'No admin account is configured yet. Set the ADMIN_PASSWORD environment variable or $admin_initial_password_hash in results/telemetry_settings.php, then reload this page.',
        'db_error' => 'Could not connect to the database. Check results/telemetry_settings.php and the PDO extension.',
        'tab_overview' => 'Overview', 'tab_tests' => 'Test Records', 'tab_security' => 'Security & Account', 'tab_system' => 'System & Maintenance',
        'k_total' => 'Total Tests', 'k_24h' => 'Last 24 Hours', 'k_7d' => 'Last 7 Days', 'k_dl' => 'Avg. Download', 'k_ul' => 'Avg. Upload', 'k_ping' => 'Avg. Ping', 'k_jit' => 'Avg. Jitter',
        'max' => 'Peak', 'chart' => 'Test Traffic, Last 14 Days', 'chart_note' => 'Calculated from the latest 5000 records. Lines use the Mbps scale on the right.', 'leg_count' => 'Number of tests', 'tz_note' => 'Time zone: %s', 'top_isps' => 'Top ISPs by Tests', 'latest' => 'Latest Tests', 'no_data' => 'No data yet.',
        'search_ph' => 'Search ID, IP, ISP or browser', 'date_from' => 'From', 'date_to' => 'To', 'per_page' => 'Per page', 'filter' => 'Filter', 'export' => 'Export CSV',
        'del_selected' => 'Delete Selected', 'col_id' => 'ID', 'col_date' => 'Date', 'col_ip' => 'IP', 'col_isp' => 'ISP', 'col_dl' => 'Download', 'col_ul' => 'Upload', 'col_ping' => 'Ping', 'col_jit' => 'Jitter', 'col_act' => 'Actions',
        'card' => 'Card', 'details' => 'Details', 'delete' => 'Delete', 'confirm_del' => 'Permanently delete this record?', 'confirm_bulk' => 'Permanently delete the selected records?', 'no_records' => 'No records found.',
        'page' => 'Page', 'of' => 'of', 'prev' => 'Previous', 'next' => 'Next', 'records' => 'records', 'close' => 'Close',
        'acc_title' => 'My Account', 'cur_pw' => 'Current password', 'new_user' => 'New username (optional)', 'new_pw' => 'New password (min. 10 characters, leave empty to keep)', 'save' => 'Save',
        'admins' => 'Admin Accounts', 'add_admin' => 'Add New Admin', 'created' => 'Created', 'last_login' => 'Last login', 'sessions' => 'Active Sessions', 'this_session' => 'This session', 'revoke' => 'Revoke', 'revoke_others' => 'Revoke All Other Sessions',
        'browser' => 'Browser', 'last_seen' => 'Last seen', 'activity' => 'Recent Login Attempts', 'result' => 'Result', 'ok' => 'Success', 'fail' => 'Failed', 'locked_ips' => 'Locked IP Addresses', 'unlock' => 'Unlock', 'none' => 'None',
        'php_ver' => 'PHP Version', 'db_drv' => 'Database', 'ext' => 'Extensions', 'maint' => 'Maintenance',
        'm_failed' => 'Clean Failed Tests', 'm_failed_d' => 'Deletes records whose download/upload value is "Fail" or empty.',
        'm_old' => 'Delete Old Records', 'm_old_d' => 'Deletes test records older than the selected number of days.', 'days' => 'days',
        'm_audit' => 'Purge Session & Attempt Logs', 'm_audit_d' => 'Deletes expired sessions and login attempts older than 30 days.', 'run' => 'Run',
        'reset_t' => 'If You Forget the Password', 'reset_b' => 'In phpMyAdmin empty the speedtest_admins table (TRUNCATE TABLE speedtest_admins;), set $admin_initial_password_hash in results/telemetry_settings.php or the ADMIN_PASSWORD environment variable, then reload the panel.',
        'f_deleted' => '%d record(s) deleted.', 'f_cleaned' => '%d record(s) cleaned.', 'f_saved' => 'Account updated. Other sessions were revoked.', 'f_admin_added' => 'Admin added.', 'f_admin_deleted' => 'Admin deleted.', 'f_revoked' => 'Session revoked.', 'f_unlocked' => 'IP unlocked.',
        'e_wrong_current' => 'Current password is incorrect.', 'e_bad_username' => 'Username must be 3-64 characters (letters, digits, . _ -).', 'e_weak_password' => 'Password must be at least 10 characters.', 'e_exists' => 'This username is already taken.', 'e_self_delete' => 'You cannot delete your own account.', 'e_last_admin' => 'The last admin account cannot be deleted.',
    ],
];

$lang = 'tr';
if (isset($_GET['lang']) && in_array($_GET['lang'], ['tr', 'en'], true)) {
    $lang = (string) $_GET['lang'];
    setSecureCookie('st_admin_lang', $lang, time() + 86400 * 365, isHttpsRequest());
} elseif (($_COOKIE['st_admin_lang'] ?? '') === 'en') {
    $lang = 'en';
}

function t(string $key, ...$args): string
{
    global $TX, $lang;
    $s = $TX[$lang][$key] ?? $TX['tr'][$key] ?? $key;
    return $args === [] ? $s : vsprintf($s, $args);
}

/* ------------------------------------------------------------------ bootstrap */

$jsData = ['daily' => [], 'rows' => new stdClass(), 'lang' => $lang];
sendAdminHeaders();
$secure = isHttpsRequest();
$ip = getClientIp();
$ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');

$dbType = getTelemetryDbType();
$pdo = getPdo();
if (!($pdo instanceof PDO)) {
    http_response_code(503);
    renderShell(false, null, static function (): void {
        echo '<div class="alert">' . e(t('db_error')) . '</div>';
    });
    exit;
}

try {
    ensureAdminSchema($pdo, $dbType);
    $seeded = ensureInitialAdminSeeded($pdo);
    $secret = getInstallSecret($pdo);
} catch (Throwable $ignored) {
    http_response_code(503);
    renderShell(false, null, static function (): void {
        echo '<div class="alert">' . e(t('db_error')) . '</div>';
    });
    exit;
}

$sess = null;
$rawToken = (string) ($_COOKIE['ST_ADMIN_TOKEN'] ?? '');
if ($rawToken !== '') {
    $sess = authenticateAdminSession($pdo, $rawToken);
    if ($sess === null) {
        setSecureCookie('ST_ADMIN_TOKEN', '', time() - 3600, $secure);
    }
}

/* -------------------------------------------------------------- login handling */

if ($sess === null) {
    $pre = (string) ($_COOKIE['ST_CSRF_PRE'] ?? '');
    if (preg_match('/^[a-f0-9]{64}$/', $pre) !== 1) {
        $pre = bin2hex(random_bytes(32));
        setSecureCookie('ST_CSRF_PRE', $pre, 0, $secure);
    }
    $preToken = hash_hmac('sha256', $pre, $secret);
    $loginError = '';

    if ($method === 'POST' && $seeded && (string) ($_GET['op'] ?? '') === 'login') {
        $username = trim((string) ($_POST['username'] ?? ''));
        $remaining = getLockoutRemainingSeconds($pdo, $ip, $username);
        $postedCsrf = (string) ($_POST['csrf_token'] ?? '');
        if ($remaining > 0) {
            http_response_code(429);
            header('Retry-After: ' . $remaining);
            $loginError = t('locked', (int) ceil($remaining / 60));
        } elseif ($postedCsrf === '' || !hash_equals($preToken, $postedCsrf)) {
            http_response_code(403);
            $loginError = t('csrf_fail');
        } else {
            $result = attemptAdminLogin($pdo, $username, (string) ($_POST['password'] ?? ''), $ip, $ua);
            if ($result['ok'] && is_string($result['token'])) {
                setSecureCookie('ST_ADMIN_TOKEN', $result['token'], 0, $secure);
                setSecureCookie('ST_CSRF_PRE', '', time() - 3600, $secure);
                header('Location: ' . selfUrl(['tab' => 'overview']), true, 303);
                exit;
            }
            $after = getLockoutRemainingSeconds($pdo, $ip, $username);
            $loginError = $after > 0 ? t('locked', (int) ceil($after / 60)) : t('invalid');
            if ($after > 0) {
                http_response_code(429);
            }
        }
    }

    renderShell(false, null, static function () use ($seeded, $loginError, $preToken): void {
        if (!$seeded) {
            echo '<div class="alert">' . e(t('not_seeded')) . '</div>';
            return;
        }
        if ($loginError !== '') {
            echo '<div class="alert">' . e($loginError) . '</div>';
        }
        echo '<form class="login-card" method="post" action="' . e(selfUrl(['op' => 'login'])) . '" autocomplete="on">'
            . '<input type="hidden" name="csrf_token" value="' . e($preToken) . '">'
            . '<label>' . e(t('username')) . '<input type="text" name="username" required autocomplete="username" maxlength="64" autofocus></label>'
            . '<label>' . e(t('password')) . '<input type="password" name="password" required autocomplete="current-password"></label>'
            . '<button type="submit" class="btn primary">' . e(t('sign_in')) . '</button></form>';
    });
    exit;
}

/* ------------------------------------------------------ authenticated actions */

$adminId = (int) $sess['admin_id'];
$sessionId = (int) $sess['session_id'];
$csrf = (string) $sess['csrf_token'];
$tab = (string) ($_GET['tab'] ?? 'overview');
if (!in_array($tab, ['overview', 'tests', 'security', 'system'], true)) {
    $tab = 'overview';
}
$formError = '';

$qParam = trim((string) ($_GET['q'] ?? ''));
$dfParam = (string) ($_GET['df'] ?? '');
$dtParam = (string) ($_GET['dt'] ?? '');

if ($method === 'GET' && (string) ($_GET['action'] ?? '') === 'export_csv') {
    streamCsvExport($pdo, $dbType, $qParam, $dfParam, $dtParam);
}

if ($method === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $postedCsrf = (string) ($_POST['csrf_token'] ?? '');
    if ($postedCsrf === '' || !hash_equals($csrf, $postedCsrf)) {
        http_response_code(403);
        $formError = t('csrf_fail');
    } else {
        $errMap = ['wrong_current', 'bad_username', 'weak_password', 'exists', 'self_delete', 'last_admin'];
        $redirect = static function (string $tab, string $flash, int $n = 0) {
            header('Location: ' . selfUrl(['tab' => $tab, 'flash' => $flash, 'n' => $n]), true, 303);
            exit;
        };

        switch ($action) {
            case 'logout':
                $pdo->prepare('DELETE FROM speedtest_admin_sessions WHERE id = :id')->execute([':id' => $sessionId]);
                setSecureCookie('ST_ADMIN_TOKEN', '', time() - 3600, $secure);
                header('Location: ' . selfUrl(), true, 303);
                exit;
            case 'delete_test':
                $n = deleteSpeedtestRecords($pdo, [(int) ($_POST['id'] ?? 0)]);
                $redirect('tests', 'deleted', $n);
            case 'bulk_delete':
                $ids = isset($_POST['ids']) && is_array($_POST['ids']) ? array_map('intval', $_POST['ids']) : [];
                $redirect('tests', 'deleted', deleteSpeedtestRecords($pdo, $ids));
            case 'cleanup_tests':
                $mode = (string) ($_POST['mode'] ?? '');
                $n = in_array($mode, ['failed', 'older_than', 'audit'], true)
                    ? cleanupSpeedtestRecords($pdo, $dbType, $mode, (int) ($_POST['days'] ?? 90))
                    : 0;
                $redirect('system', 'cleaned', $n);
            case 'change_credentials':
                $err = changeAdminCredentials($pdo, $adminId, $sessionId, (string) ($_POST['current_password'] ?? ''), (string) ($_POST['new_username'] ?? ''), (string) ($_POST['new_password'] ?? ''));
                if ($err === null) {
                    $redirect('security', 'saved');
                }
                $formError = t('e_' . $err);
                $tab = 'security';
                break;
            case 'add_admin':
                $err = createAdminAccount($pdo, trim((string) ($_POST['admin_username'] ?? '')), (string) ($_POST['admin_password'] ?? ''));
                if ($err === null) {
                    $redirect('security', 'admin_added');
                }
                $formError = t('e_' . $err);
                $tab = 'security';
                break;
            case 'delete_admin':
                $err = deleteAdminAccount($pdo, (int) ($_POST['admin_id'] ?? 0), $adminId);
                if ($err === null) {
                    $redirect('security', 'admin_deleted');
                }
                $formError = t('e_' . $err);
                $tab = 'security';
                break;
            case 'revoke_session':
                revokeSessionById($pdo, (int) ($_POST['sid'] ?? 0), $adminId);
                $redirect('security', 'revoked');
            case 'revoke_other_sessions':
                revokeOtherSessions($pdo, $adminId, $sessionId);
                $redirect('security', 'revoked');
            case 'unlock_ip':
                $target = (string) ($_POST['ip'] ?? '');
                if (filter_var($target, FILTER_VALIDATE_IP) !== false) {
                    unlockIpAddress($pdo, $target);
                }
                $redirect('security', 'unlocked');
        }
    }
}

/* ------------------------------------------------------------------- rendering */

$flash = '';
$flashKey = (string) ($_GET['flash'] ?? '');
if (in_array($flashKey, ['deleted', 'cleaned', 'saved', 'admin_added', 'admin_deleted', 'revoked', 'unlocked'], true)) {
    $flash = t('f_' . $flashKey, (int) ($_GET['n'] ?? 0));
}

$jsData = ['daily' => [], 'rows' => new stdClass(), 'lang' => $lang];

renderShell(true, $sess, static function () use ($pdo, $dbType, $tab, $csrf, $adminId, $sessionId, $sess, $flash, $formError, $qParam, $dfParam, $dtParam, &$jsData, $lang): void {
    if ($flash !== '') {
        echo '<div class="alert ok">' . e($flash) . '</div>';
    }
    if ($formError !== '') {
        echo '<div class="alert">' . e($formError) . '</div>';
    }
    $csrfField = '<input type="hidden" name="csrf_token" value="' . e($csrf) . '">';

    $tabs = ['overview' => 'tab_overview', 'tests' => 'tab_tests', 'security' => 'tab_security', 'system' => 'tab_system'];
    echo '<nav class="tabs">';
    foreach ($tabs as $k => $label) {
        echo '<a class="tab' . ($k === $tab ? ' active' : '') . '" href="' . e(selfUrl(['tab' => $k])) . '">' . e(t($label)) . '</a>';
    }
    echo '</nav>';

    if ($tab === 'overview') {
        $m = getDashboardMetrics($pdo);
        $jsData['daily'] = $m['daily'];
        $kpis = [
            [t('k_total'), number_format((int) $m['total']), ''],
            [t('k_24h'), (string) $m['last24'], t('k_7d') . ': ' . $m['last7']],
            [t('k_dl'), fmtNum($m['avg_dl']) . ' Mbps', t('max') . ': ' . fmtNum($m['max_dl'])],
            [t('k_ul'), fmtNum($m['avg_ul']) . ' Mbps', t('max') . ': ' . fmtNum($m['max_ul'])],
            [t('k_ping'), fmtNum($m['avg_ping']) . ' ms', ''],
            [t('k_jit'), fmtNum($m['avg_jitter']) . ' ms', ''],
        ];
        echo '<section class="kpis">';
        foreach ($kpis as [$label, $val, $sub]) {
            echo '<div class="kpi"><div class="kpi-l">' . e($label) . '</div><div class="kpi-v">' . e($val) . '</div><div class="kpi-s">' . e($sub) . '</div></div>';
        }
        echo '</section>';
        echo '<section class="card"><h2>' . e(t('chart')) . '</h2><div class="legend"><span><i style="background:var(--accent)"></i>' . e(t('leg_count')) . '</span><span><i class="line" style="background:var(--ok)"></i>' . e(t('k_dl')) . '</span><span><i class="line" style="background:var(--warn)"></i>' . e(t('k_ul')) . '</span></div><canvas id="trafficChart" role="img" aria-label="' . e(t('chart')) . '"></canvas><p class="muted small">' . e(t('chart_note')) . '</p></section>';

        echo '<section class="grid2"><div class="card"><h2>' . e(t('top_isps')) . '</h2>';
        if ($m['top_isps'] === []) {
            echo '<p class="muted">' . e(t('no_data')) . '</p>';
        } else {
            $maxC = max(1, (int) $m['top_isps'][0]['count']);
            foreach ($m['top_isps'] as $isp) {
                $pct = (int) round(((int) $isp['count']) / $maxC * 100);
                echo '<div class="bar-row"><span>' . e($isp['name']) . '</span><span class="muted">' . (int) $isp['count'] . '</span><div class="bar"><i style="width:' . $pct . '%"></i></div></div>';
            }
        }
        echo '</div><div class="card"><h2>' . e(t('latest')) . '</h2>';
        if ($m['recent'] === []) {
            echo '<p class="muted">' . e(t('no_data')) . '</p>';
        } else {
            echo '<div class="table-wrap"><table><thead><tr><th>' . e(t('col_date')) . '</th><th>' . e(t('col_isp')) . '</th><th>' . e(t('col_dl')) . '</th><th>' . e(t('col_ul')) . '</th></tr></thead><tbody>';
            foreach ($m['recent'] as $r) {
                echo '<tr><td>' . e($r['timestamp']) . '</td><td>' . e($r['isp']) . '</td><td>' . fmtNum($r['dl']) . '</td><td>' . fmtNum($r['ul']) . '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</div></section>';
    }

    if ($tab === 'tests') {
        $perPage = (int) ($_GET['pp'] ?? 25);
        $perPage = in_array($perPage, [10, 25, 50, 100], true) ? $perPage : 25;
        $page = max(1, (int) ($_GET['p'] ?? 1));
        $res = searchSpeedtestRecords($pdo, $dbType, $qParam, $dfParam, $dtParam, $page, $perPage);
        $filterQs = ['tab' => 'tests', 'q' => $qParam, 'df' => $dfParam, 'dt' => $dtParam, 'pp' => $perPage];

        echo '<section class="card"><form class="filters" method="get" action="' . e(selfUrl()) . '"><input type="hidden" name="tab" value="tests">'
            . '<input type="text" name="q" value="' . e($qParam) . '" placeholder="' . e(t('search_ph')) . '">'
            . '<label>' . e(t('date_from')) . ' <input type="date" name="df" value="' . e($dfParam) . '"></label>'
            . '<label>' . e(t('date_to')) . ' <input type="date" name="dt" value="' . e($dtParam) . '"></label>'
            . '<label>' . e(t('per_page')) . ' <select name="pp">';
        foreach ([10, 25, 50, 100] as $o) {
            echo '<option value="' . $o . '"' . ($o === $perPage ? ' selected' : '') . '>' . $o . '</option>';
        }
        echo '</select></label><button class="btn primary" type="submit">' . e(t('filter')) . '</button>'
            . '<a class="btn" href="' . e(selfUrl(['action' => 'export_csv', 'q' => $qParam, 'df' => $dfParam, 'dt' => $dtParam])) . '">' . e(t('export')) . '</a></form></section>';

        echo '<section class="card"><form method="post" id="bulkForm" action="' . e(selfUrl($filterQs)) . '" onsubmit="return confirm(' . e(json_encode(t('confirm_bulk'), JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)) . ')">'
            . $csrfField . '<input type="hidden" name="action" value="bulk_delete">'
            . '<div class="row-between"><span class="muted">' . number_format($res['total']) . ' ' . e(t('records')) . '</span>'
            . '<button class="btn danger" type="submit">' . e(t('del_selected')) . '</button></div>';
        if ($res['rows'] === []) {
            echo '<p class="muted">' . e(t('no_records')) . '</p>';
        } else {
            echo '<div class="table-wrap"><table><thead><tr><th><input type="checkbox" id="selAll" aria-label="select all"></th>'
                . '<th>' . e(t('col_id')) . '</th><th>' . e(t('col_date')) . '</th><th>' . e(t('col_ip')) . '</th><th>' . e(t('col_isp')) . '</th>'
                . '<th>' . e(t('col_dl')) . '</th><th>' . e(t('col_ul')) . '</th><th>' . e(t('col_ping')) . '</th><th>' . e(t('col_jit')) . '</th><th>' . e(t('col_act')) . '</th></tr></thead><tbody>';
            $rowsJs = [];
            foreach ($res['rows'] as $r) {
                $id = (int) $r['id'];
                $rowsJs[(string) $id] = [
                    'share_id' => $r['share_id'], 'timestamp' => (string) $r['timestamp'], 'ip' => (string) $r['ip'], 'isp' => (string) $r['isp'],
                    'ua' => (string) $r['ua'], 'lang' => (string) $r['lang'], 'dl' => (string) $r['dl'], 'ul' => (string) $r['ul'],
                    'ping' => (string) $r['ping'], 'jitter' => (string) $r['jitter'], 'extra' => (string) ($r['extra'] ?? ''),
                    'log' => mb_substr((string) ($r['log'] ?? ''), 0, 3000),
                ];
                echo '<tr><td><input type="checkbox" class="rowSel" name="ids[]" value="' . $id . '"></td>'
                    . '<td>' . e($r['share_id']) . '</td><td>' . e($r['timestamp']) . '</td><td>' . e($r['ip']) . '</td><td>' . e($r['isp']) . '</td>'
                    . '<td>' . fmtNum($r['dl']) . '</td><td>' . fmtNum($r['ul']) . '</td><td>' . fmtNum($r['ping']) . '</td><td>' . fmtNum($r['jitter']) . '</td>'
                    . '<td class="actions"><button type="button" class="btn sm" onclick="showCard(' . $id . ')">' . e(t('card')) . '</button>'
                    . '<button type="button" class="btn sm" onclick="showDetail(' . $id . ')">' . e(t('details')) . '</button>'
                    . '<button type="button" class="btn sm danger" onclick="delOne(' . $id . ')">' . e(t('delete')) . '</button></td></tr>';
            }
            echo '</tbody></table></div>';
            $jsData['rows'] = $rowsJs;
        }
        echo '</form>';
        echo '<form method="post" id="delForm" action="' . e(selfUrl($filterQs)) . '">' . $csrfField . '<input type="hidden" name="action" value="delete_test"><input type="hidden" name="id" id="delId" value=""></form>';

        if ($res['totalPages'] > 1) {
            echo '<div class="pager">';
            if ($res['page'] > 1) {
                echo '<a class="btn sm" href="' . e(selfUrl($filterQs + ['p' => $res['page'] - 1])) . '">' . e(t('prev')) . '</a>';
            }
            echo '<span class="muted">' . e(t('page')) . ' ' . $res['page'] . ' ' . e(t('of')) . ' ' . $res['totalPages'] . '</span>';
            if ($res['page'] < $res['totalPages']) {
                echo '<a class="btn sm" href="' . e(selfUrl($filterQs + ['p' => $res['page'] + 1])) . '">' . e(t('next')) . '</a>';
            }
            echo '</div>';
        }
        echo '</section>';
    }

    if ($tab === 'security') {
        $me = (string) ($sess['username'] ?? '');
        echo '<section class="grid2"><div class="card"><h2>' . e(t('acc_title')) . '</h2><form method="post" action="' . e(selfUrl(['tab' => 'security'])) . '" class="stack">'
            . $csrfField . '<input type="hidden" name="action" value="change_credentials">'
            . '<label>' . e(t('cur_pw')) . '<input type="password" name="current_password" required autocomplete="current-password"></label>'
            . '<label>' . e(t('new_user')) . '<input type="text" name="new_username" maxlength="64" placeholder="' . e($me) . '" autocomplete="username"></label>'
            . '<label>' . e(t('new_pw')) . '<input type="password" name="new_password" autocomplete="new-password"></label>'
            . '<button class="btn primary" type="submit">' . e(t('save')) . '</button></form></div>';

        echo '<div class="card"><h2>' . e(t('add_admin')) . '</h2><form method="post" action="' . e(selfUrl(['tab' => 'security'])) . '" class="stack">'
            . $csrfField . '<input type="hidden" name="action" value="add_admin">'
            . '<label>' . e(t('username')) . '<input type="text" name="admin_username" required maxlength="64" autocomplete="off"></label>'
            . '<label>' . e(t('password')) . '<input type="password" name="admin_password" required autocomplete="new-password"></label>'
            . '<button class="btn primary" type="submit">' . e(t('add_admin')) . '</button></form></div></section>';

        echo '<section class="card"><h2>' . e(t('admins')) . '</h2><div class="table-wrap"><table><thead><tr><th>' . e(t('username')) . '</th><th>' . e(t('created')) . '</th><th>' . e(t('last_login')) . '</th><th></th></tr></thead><tbody>';
        foreach (listAdmins($pdo) as $a) {
            echo '<tr><td>' . e($a['username']) . '</td><td>' . e(fmtTime($a['created_at'])) . '</td><td>' . e(fmtTime($a['last_login_at'])) . ' ' . e($a['last_login_ip'] ?? '') . '</td><td>';
            if ((int) $a['id'] !== $adminId) {
                echo '<form method="post" action="' . e(selfUrl(['tab' => 'security'])) . '" onsubmit="return confirm(' . e(json_encode(t('confirm_del'), JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)) . ')">'
                    . $csrfField . '<input type="hidden" name="action" value="delete_admin"><input type="hidden" name="admin_id" value="' . (int) $a['id'] . '"><button class="btn sm danger" type="submit">' . e(t('delete')) . '</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div></section>';

        echo '<section class="card"><div class="row-between"><h2>' . e(t('sessions')) . '</h2><form method="post" action="' . e(selfUrl(['tab' => 'security'])) . '">'
            . $csrfField . '<input type="hidden" name="action" value="revoke_other_sessions"><button class="btn sm" type="submit">' . e(t('revoke_others')) . '</button></form></div>'
            . '<div class="table-wrap"><table><thead><tr><th>' . e(t('col_ip')) . '</th><th>' . e(t('browser')) . '</th><th>' . e(t('last_seen')) . '</th><th></th></tr></thead><tbody>';
        foreach (listSessions($pdo, $adminId) as $s) {
            echo '<tr><td>' . e($s['ip_address']) . '</td><td>' . e(mb_substr((string) $s['user_agent'], 0, 80)) . '</td><td>' . e(fmtTime($s['last_seen_at'])) . '</td><td>';
            if ((int) $s['id'] === $sessionId) {
                echo '<span class="badge ok">' . e(t('this_session')) . '</span>';
            } else {
                echo '<form method="post" action="' . e(selfUrl(['tab' => 'security'])) . '">' . $csrfField
                    . '<input type="hidden" name="action" value="revoke_session"><input type="hidden" name="sid" value="' . (int) $s['id'] . '"><button class="btn sm" type="submit">' . e(t('revoke')) . '</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div></section>';

        $act = listLoginActivity($pdo);
        echo '<section class="card"><h2>' . e(t('locked_ips')) . '</h2>';
        if ($act['locked'] === []) {
            echo '<p class="muted">' . e(t('none')) . '</p>';
        }
        foreach ($act['locked'] as $l) {
            echo '<form method="post" class="row-between" action="' . e(selfUrl(['tab' => 'security'])) . '">' . $csrfField
                . '<input type="hidden" name="action" value="unlock_ip"><input type="hidden" name="ip" value="' . e($l['ip_address']) . '">'
                . '<span><strong>' . e($l['ip_address']) . '</strong> <span class="muted">' . e(fmtTime($l['last_at'])) . '</span></span>'
                . '<button class="btn sm" type="submit">' . e(t('unlock')) . '</button></form>';
        }
        echo '<h2 style="margin-top:1.2rem">' . e(t('activity')) . '</h2><div class="table-wrap"><table><thead><tr><th>' . e(t('col_date')) . '</th><th>' . e(t('col_ip')) . '</th><th>' . e(t('username')) . '</th><th>' . e(t('result')) . '</th></tr></thead><tbody>';
        foreach ($act['attempts'] as $a) {
            echo '<tr><td>' . e(fmtTime($a['attempted_at'])) . '</td><td>' . e($a['ip_address']) . '</td><td>' . e($a['username']) . '</td><td><span class="badge ' . ((int) $a['success'] === 1 ? 'ok' : 'bad') . '">' . e(t((int) $a['success'] === 1 ? 'ok' : 'fail')) . '</span></td></tr>';
        }
        echo '</tbody></table></div></section>';
    }

    if ($tab === 'system') {
        $total = (int) $pdo->query('SELECT COUNT(*) FROM speedtest_users')->fetchColumn();
        echo '<section class="card"><h2>' . e(t('tab_system')) . '</h2><div class="kv">'
            . '<div><span class="muted">' . e(t('php_ver')) . '</span><strong>' . e(PHP_VERSION) . '</strong></div>'
            . '<div><span class="muted">' . e(t('db_drv')) . '</span><strong>' . e((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) . '</strong></div>'
            . '<div><span class="muted">' . e(t('k_total')) . '</span><strong>' . number_format($total) . '</strong></div></div><div class="badges"><span class="muted">' . e(t('ext')) . ':</span> ';
        foreach (['gd', 'pdo', 'mbstring', 'openssl', 'curl'] as $ext) {
            echo '<span class="badge ' . (extension_loaded($ext) ? 'ok' : 'bad') . '">' . e($ext) . '</span> ';
        }
        echo '</div></section>';

        echo '<section class="card"><h2>' . e(t('maint')) . '</h2><div class="grid3">';
        $cards = [
            ['failed', 'm_failed', 'm_failed_d', false],
            ['older_than', 'm_old', 'm_old_d', true],
            ['audit', 'm_audit', 'm_audit_d', false],
        ];
        foreach ($cards as [$mode, $titleKey, $descKey, $hasDays]) {
            echo '<form method="post" class="maint" action="' . e(selfUrl(['tab' => 'system'])) . '" onsubmit="return confirm(' . e(json_encode(t($titleKey) . '?', JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)) . ')">'
                . $csrfField . '<input type="hidden" name="action" value="cleanup_tests"><input type="hidden" name="mode" value="' . $mode . '">'
                . '<h3>' . e(t($titleKey)) . '</h3><p class="muted">' . e(t($descKey)) . '</p>';
            if ($hasDays) {
                echo '<label><input type="number" name="days" value="90" min="1" max="3650"> ' . e(t('days')) . '</label>';
            }
            echo '<button class="btn danger" type="submit">' . e(t('run')) . '</button></form>';
        }
        echo '</div></section>';
        echo '<section class="card"><h2>' . e(t('reset_t')) . '</h2><p class="muted">' . e(t('reset_b')) . '</p></section>';
    }

    echo '<form id="logoutForm" method="post" action="' . e(selfUrl()) . '">' . $csrfField . '<input type="hidden" name="action" value="logout"></form>';
});

/* ------------------------------------------------------------------ page shell */

function renderShell(bool $authed, ?array $sess, callable $body): void
{
    global $lang, $jsData;
    $other = $lang === 'tr' ? 'en' : 'tr';
    $q = $_GET;
    unset($q['lang'], $q['flash'], $q['n'], $q['op']);
    $q['lang'] = $other;
    ?>
<!DOCTYPE html>
<html lang="<?= e($lang) ?>" data-theme="dark">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow, noarchive">
<title><?= e(t('title')) ?> | Speedtest</title>
<link rel="icon" type="image/svg+xml" href="../images/favicon.svg">
<script>try{document.documentElement.setAttribute('data-theme',localStorage.getItem('st_theme_v2')==='light'?'light':'dark');}catch(e){}</script>
<style>
:root{--bg:#060a14;--surface:rgba(15,23,42,.82);--elev:rgba(30,41,59,.65);--border:rgba(148,163,184,.18);--text:#f1f5f9;--muted:#94a3b8;--accent:#38bdf8;--ok:#34d399;--warn:#fbbf24;--bad:#f43f5e;--track:rgba(148,163,184,.15)}
html[data-theme=light]{--bg:#f1f5f9;--surface:rgba(255,255,255,.92);--elev:rgba(241,245,249,.95);--border:rgba(15,23,42,.12);--text:#0f172a;--muted:#64748b;--accent:#0284c7;--ok:#059669;--warn:#d97706;--bad:#e11d48;--track:rgba(15,23,42,.1)}
*{box-sizing:border-box}button,input,select{font-family:inherit}body{margin:0;min-height:100vh;background:var(--bg);color:var(--text);font-family:Inter,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;line-height:1.5}
.shell{max-width:1180px;margin:0 auto;padding:1.2rem 1.1rem 3rem}
.top{display:flex;justify-content:space-between;align-items:center;gap:1rem;flex-wrap:wrap;margin-bottom:1.2rem}
.brand{display:flex;align-items:center;gap:.8rem}.brand img{height:17px;background:#0f172a;padding:.5rem .7rem;border-radius:12px;box-sizing:content-box}
.brand h1{margin:0;font-size:1.1rem}.brand p{margin:0;font-size:.78rem;color:var(--muted)}
.tools{display:flex;gap:.5rem;flex-wrap:wrap;align-items:center}
.btn{display:inline-flex;align-items:center;gap:.3rem;border:1px solid var(--border);background:var(--surface);color:var(--text);border-radius:10px;padding:.45rem .8rem;font-size:.82rem;font-weight:600;cursor:pointer;text-decoration:none}
.btn.primary{background:var(--accent);border-color:var(--accent);color:#06101c}.btn.danger{border-color:var(--bad);color:var(--bad)}.btn.sm{padding:.25rem .55rem;font-size:.75rem}
.card{background:var(--surface);border:1px solid var(--border);border-radius:18px;padding:1.2rem;margin-bottom:1rem;box-shadow:0 14px 40px rgba(0,0,0,.25);overflow:hidden}
.card h2{margin:0 0 .8rem;font-size:.95rem}.card h3{margin:0 0 .3rem;font-size:.9rem}
.alert{padding:.8rem 1rem;border-radius:12px;background:rgba(244,63,94,.12);border:1px solid rgba(244,63,94,.4);color:#fda4af;margin-bottom:1rem}
html[data-theme=light] .alert{color:#be123c}.alert.ok{background:rgba(52,211,153,.12);border-color:rgba(52,211,153,.4);color:var(--ok)}
.tabs{display:flex;gap:.4rem;flex-wrap:wrap;margin-bottom:1rem}.tab{padding:.5rem .9rem;border-radius:10px;border:1px solid var(--border);color:var(--muted);text-decoration:none;font-size:.85rem;font-weight:600}
.tab.active{background:var(--accent);border-color:var(--accent);color:#06101c}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:.8rem;margin-bottom:1rem}
.kpi{background:var(--surface);border:1px solid var(--border);border-radius:16px;padding:.9rem 1rem}.kpi-l{font-size:.75rem;color:var(--muted);font-weight:600}.kpi-v{font-size:1.5rem;font-weight:800;font-variant-numeric:tabular-nums}.kpi-s{font-size:.72rem;color:var(--muted);min-height:1rem}
.grid2{display:grid;grid-template-columns:1fr 1fr;gap:1rem}.grid3{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:1rem}
@media(max-width:820px){.grid2{grid-template-columns:1fr}}
.muted{color:var(--muted)}.small{font-size:.75rem}
footer{text-align:center;margin-top:1.5rem}.legend{display:flex;gap:1rem;flex-wrap:wrap;font-size:.78rem;color:var(--muted);margin-bottom:.5rem}.legend span{display:inline-flex;align-items:center;gap:.35rem}.legend i{width:10px;height:10px;border-radius:3px}.legend i.line{width:16px;height:3px}
#trafficChart{width:100%;height:230px;display:block}
.bar-row{display:grid;grid-template-columns:1fr auto;gap:.2rem .6rem;margin-bottom:.6rem;font-size:.85rem}.bar{grid-column:1/-1;height:5px;background:var(--track);border-radius:9px;overflow:hidden}.bar i{display:block;height:100%;background:var(--accent)}
.table-wrap{overflow-x:auto}table{width:100%;border-collapse:collapse;font-size:.83rem}th,td{padding:.55rem .6rem;text-align:left;border-bottom:1px solid var(--border);white-space:nowrap}th{color:var(--muted);font-size:.72rem;text-transform:uppercase}
td.actions{display:flex;gap:.3rem}
input[type=text],input[type=password],input[type=date],input[type=number],select{background:var(--elev);color:var(--text);border:1px solid var(--border);border-radius:10px;padding:.5rem .7rem;font-size:.85rem}
.filters{display:flex;gap:.6rem;flex-wrap:wrap;align-items:flex-end}.filters label,.stack label{display:flex;flex-direction:column;gap:.25rem;font-size:.75rem;color:var(--muted);font-weight:600}.filters input[type=text]{min-width:220px}
.stack{display:flex;flex-direction:column;gap:.7rem}.row-between{display:flex;justify-content:space-between;align-items:center;gap:.6rem;margin-bottom:.6rem;flex-wrap:wrap}
.pager{display:flex;gap:.8rem;align-items:center;justify-content:center;margin-top:1rem}
.badge{display:inline-block;padding:.15rem .6rem;border-radius:999px;font-size:.72rem;font-weight:700;background:var(--track)}.badge.ok{color:var(--ok)}.badge.bad{color:var(--bad)}
.kv{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:.8rem;margin-bottom:.8rem}.kv div{background:var(--elev);border:1px solid var(--border);border-radius:12px;padding:.7rem}.kv span{display:block;font-size:.72rem}
.maint{background:var(--elev);border:1px solid var(--border);border-radius:14px;padding:1rem;display:flex;flex-direction:column;gap:.5rem}
.login-wrap{max-width:420px;margin:7vh auto 0}.login-card{display:flex;flex-direction:column;gap:.9rem}.login-card label{display:flex;flex-direction:column;gap:.3rem;font-size:.78rem;color:var(--muted);font-weight:600}.login-card input{width:100%}
dialog{background:var(--surface);color:var(--text);border:1px solid var(--border);border-radius:18px;max-width:640px;width:calc(100% - 2rem);padding:1.2rem}dialog::backdrop{background:rgba(2,6,23,.7)}
dialog pre{white-space:pre-wrap;word-break:break-word;font-size:.75rem;background:var(--elev);padding:.7rem;border-radius:10px;max-height:260px;overflow:auto}dialog img{width:100%;border-radius:12px;border:1px solid var(--border)}
dl.d{display:grid;grid-template-columns:130px 1fr;gap:.35rem .8rem;font-size:.83rem}dl.d dt{color:var(--muted)}dl.d dd{margin:0;word-break:break-word}
</style>
</head>
<body>
<div class="shell">
<header class="top">
  <div class="brand"><img src="../images/logo.svg" alt="Logo"><div><h1><?= e(t('title')) ?></h1><p><?= e(t('sub')) ?></p></div></div>
  <div class="tools">
    <a class="btn" href="../index.html"><?= e(t('site')) ?></a>
    <button type="button" class="btn" id="themeBtn" aria-label="<?= e(t('theme')) ?>" title="<?= e(t('theme')) ?>">🌓</button>
    <a class="btn" href="<?= e(selfUrl($q)) ?>"><?= e(strtoupper($other)) ?></a>
    <?php if ($authed): ?>
    <span class="muted small"><?= e($sess['username'] ?? '') ?></span>
    <button type="button" class="btn danger" onclick="document.getElementById('logoutForm').submit()"><?= e(t('sign_out')) ?></button>
    <?php endif; ?>
  </div>
</header>
<main>
<?php
    if ($authed) {
        $body();
    } else {
        echo '<div class="login-wrap"><div class="card"><h2>' . e(t('title')) . '</h2>';
        $body();
        echo '</div></div>';
    }
    ?>
</main>
<?php if ($authed): ?><footer class="muted small"><?= e(t('tz_note', displayTimezone()->getName())) ?></footer><?php endif; ?>
</div>
<?php if ($authed): ?>
<dialog id="cardDlg"><div class="row-between"><strong><?= e(t('card')) ?></strong><button type="button" class="btn sm" onclick="this.closest('dialog').close()"><?= e(t('close')) ?></button></div><img id="cardImg" alt="Result card"></dialog>
<dialog id="detailDlg"><div class="row-between"><strong><?= e(t('details')) ?></strong><button type="button" class="btn sm" onclick="this.closest('dialog').close()"><?= e(t('close')) ?></button></div><dl class="d" id="detailBody"></dl><pre id="detailLog"></pre></dialog>
<?php endif; ?>
<script>
(function(){
  var b=document.getElementById('themeBtn');
  if(b)b.addEventListener('click',function(){var n=document.documentElement.getAttribute('data-theme')==='dark'?'light':'dark';document.documentElement.setAttribute('data-theme',n);try{localStorage.setItem('st_theme_v2',n);}catch(e){}if(typeof drawChart==='function')drawChart();});
})();
<?php if ($authed): ?>
window.__ADMIN__=<?= json_encode($jsData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
(function(){
  var all=document.getElementById('selAll');
  if(all)all.addEventListener('change',function(){document.querySelectorAll('.rowSel').forEach(function(c){c.checked=all.checked;});});
})();
function delOne(id){if(!confirm(<?= json_encode(t('confirm_del'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>))return;document.getElementById('delId').value=id;document.getElementById('delForm').submit();}
function showCard(id){var r=window.__ADMIN__.rows[id];if(!r)return;document.getElementById('cardImg').src='../results/?id='+encodeURIComponent(r.share_id)+'&lang='+window.__ADMIN__.lang;document.getElementById('cardDlg').showModal();}
function showDetail(id){var r=window.__ADMIN__.rows[id];if(!r)return;var body=document.getElementById('detailBody');body.textContent='';
  [['ID',r.share_id],['<?= e(t('col_date')) ?>',r.timestamp],['IP',r.ip],['<?= e(t('col_isp')) ?>',r.isp],['<?= e(t('browser')) ?>',r.ua],['Lang',r.lang],['Mbps ↓',r.dl],['Mbps ↑',r.ul],['Ping ms',r.ping],['Jitter ms',r.jitter],['Extra',r.extra]].forEach(function(p){var dt=document.createElement('dt');dt.textContent=p[0];var dd=document.createElement('dd');dd.textContent=p[1];body.appendChild(dt);body.appendChild(dd);});
  document.getElementById('detailLog').textContent=r.log||'';document.getElementById('detailDlg').showModal();}
function drawChart(){
  var c=document.getElementById('trafficChart');if(!c)return;var d=window.__ADMIN__.daily||[];if(!d.length)return;
  var dp=window.devicePixelRatio||1,w=c.clientWidth*dp,h=c.clientHeight*dp;c.width=w;c.height=h;var x=c.getContext('2d');
  var cs=getComputedStyle(document.documentElement),acc=cs.getPropertyValue('--accent').trim(),ok=cs.getPropertyValue('--ok').trim(),mut=cs.getPropertyValue('--muted').trim(),grid=cs.getPropertyValue('--border').trim();
  var pl=36*dp,pb=24*dp,pt=10*dp,pr=44*dp,pw=w-pl-pr,ph=h-pt-pb,max=1;d.forEach(function(r){if(r.count>max)max=r.count;});
  x.font=(10*dp)+'px sans-serif';x.fillStyle=mut;x.strokeStyle=grid;x.textAlign='right';
  for(var i=0;i<=4;i++){var y=pt+ph-(ph*i/4);x.beginPath();x.moveTo(pl,y);x.lineTo(pl+pw,y);x.stroke();x.fillText(Math.round(max*i/4),pl-4*dp,y+3*dp);}
  var bw=pw/d.length;x.textAlign='center';
  d.forEach(function(r,i){var bh=ph*r.count/max,bx=pl+i*bw+bw*.18;x.fillStyle=acc;x.fillRect(bx,pt+ph-bh,bw*.64,bh);if(i%2===0){x.fillStyle=mut;x.fillText(r.date.slice(5),pl+i*bw+bw/2,h-8*dp);}});
  var mx=1;d.forEach(function(r){if(r.avg_dl>mx)mx=r.avg_dl;if(r.avg_ul>mx)mx=r.avg_ul;});
  x.textAlign='left';x.fillStyle=mut;for(var k=0;k<=4;k++)x.fillText(Math.round(mx*k/4),pl+pw+4*dp,pt+ph-(ph*k/4)+3*dp);
  [['avg_dl',ok],['avg_ul',cs.getPropertyValue('--warn').trim()]].forEach(function(s){x.beginPath();x.strokeStyle=s[1];x.lineWidth=2*dp;d.forEach(function(r,i){var px=pl+i*bw+bw/2,py=pt+ph-ph*r[s[0]]/mx;if(i===0)x.moveTo(px,py);else x.lineTo(px,py);});x.stroke();});
}
drawChart();window.addEventListener('resize',drawChart);
<?php endif; ?>
</script>
</body>
</html>
    <?php
}
