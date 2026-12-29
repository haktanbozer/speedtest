<?php
declare(strict_types=1);

/**
 * Setup wizard for a fresh installation (PHP 7.4 or later).
 *
 * Every action needs the key stored in results/setup_key.php, which only someone with access to the server's files can
 * read. Without it a stranger could set up a new site before its owner does. The wizard refuses to run once the site
 * is configured, and the key file is deleted at the end.
 */

@ini_set('display_errors', '0');

const SETUP_KEY_FILE = __DIR__ . '/results/setup_key.php';
const LOCAL_CONFIG_FILE = __DIR__ . '/results/telemetry_settings.local.php';
const MIN_PHP = '7.4.0';

header('X-Robots-Tag: noindex, nofollow, noarchive');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; frame-ancestors 'none'; form-action 'self'; base-uri 'self'");

// The admin folder may have been renamed
$adminFiles = glob(__DIR__ . '/*/admin_db.php') ?: [];
$requirements = [
    'PHP ' . PHP_VERSION => version_compare(PHP_VERSION, MIN_PHP, '>='),
    'pdo' => extension_loaded('pdo'),
    'pdo_mysql / pdo_pgsql / pdo_sqlite' => extension_loaded('pdo_mysql') || extension_loaded('pdo_pgsql') || extension_loaded('pdo_sqlite'),
    'mbstring' => extension_loaded('mbstring'),
    'gd (FreeType)' => function_exists('imagefttext'),
    'admin/' => count($adminFiles) === 1,
];
$ready = !in_array(false, $requirements, true);
$adminDir = $adminFiles === [] ? 'admin' : basename(dirname($adminFiles[0]));

$locked = null;
if ($ready) {
    require_once $adminFiles[0];
    $locked = setupLockReason();
}

/**
 * Tells why the wizard must not run, or null when this is a fresh installation.
 */
function setupLockReason(): ?string
{
    if (is_file(LOCAL_CONFIG_FILE)) {
        return 'done';
    }
    if (getenv('DB_TYPE') !== false || getTelemetryDbType() !== 'sqlite') {
        return 'manual';
    }
    $pdo = getPdo();
    if ($pdo instanceof PDO && countAdmins($pdo) > 0) {
        return 'done';
    }
    return null;
}

function countAdmins(PDO $pdo): int
{
    try {
        return (int) $pdo->query('SELECT COUNT(*) FROM speedtest_admins')->fetchColumn();
    } catch (Throwable $ignored) {
        return 0;
    }
}

/**
 * The key from the key file, creating the file on the first visit. Empty when it cannot be created.
 */
function setupKey(): string
{
    if (!is_file(SETUP_KEY_FILE)) {
        // 'x' fails if a parallel request created the file first
        $handle = @fopen(SETUP_KEY_FILE, 'x');
        if ($handle !== false) {
            fwrite($handle, "<?php\n// Kurulum anahtari / setup key:\n// " . implode('-', str_split(bin2hex(random_bytes(12)), 6)) . "\n");
            fclose($handle);
            @chmod(SETUP_KEY_FILE, 0640);
        }
    }
    $content = (string) @file_get_contents(SETUP_KEY_FILE);
    return preg_match('~^//\s*([A-Za-z0-9-]{16,})\s*$~m', $content, $m) === 1 ? $m[1] : '';
}

/**
 * Suggests a database file outside the web root when the server allows it.
 */
function suggestedSqliteFile(): string
{
    $name = 'speedtest_' . bin2hex(random_bytes(6)) . '.sqlite';
    $root = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? '')) ?: __DIR__;
    // The site may live in a subfolder of the document root
    $base = strpos(__DIR__ . '/', $root . '/') === 0 ? $root : __DIR__;
    $outside = dirname($base);
    return (@is_writable($outside) && $outside !== '/' ? $outside . '/speedtest_data/' : __DIR__ . '/results/') . $name;
}

/**
 * Reads the database part of the form into telemetry_settings.php variables.
 *
 * @param array<string,mixed> $in
 * @return array<string,string>
 * @throws InvalidArgumentException with a translation key
 */
function databaseConfig(array $in): array
{
    $get = static fn (string $key): string => is_string($in[$key] ?? null) ? trim($in[$key]) : '';
    $type = $get('db_type');
    if ($type === 'sqlite') {
        $file = $get('sqlite_file');
        if (preg_match('~^(/|[A-Za-z]:[/\\\\])[^\x00-\x1f?*]+\.(sqlite|db)$~D', $file) !== 1 || strpos($file, '..') !== false) {
            throw new InvalidArgumentException('sqlite_path');
        }
        if (!is_dir(dirname($file)) && !@mkdir(dirname($file), 0700)) {
            throw new InvalidArgumentException('sqlite_dir');
        }
        return ['db_type' => 'sqlite', 'Sqlite_db_file' => $file];
    }
    $prefix = ['mysql' => 'MySql', 'postgresql' => 'PostgreSql'][$type] ?? null;
    if ($prefix === null) {
        throw new InvalidArgumentException('db_type');
    }
    // These become part of the connection string, so separators are not allowed
    foreach (['db_host' => '~^[A-Za-z0-9_.:\[\]-]{1,255}$~D', 'db_port' => '~^\d{1,5}$~D', 'db_name' => '~^[A-Za-z0-9_.$-]{1,64}$~D', 'db_user' => '~^[^\x00-\x1f]{1,128}$~D'] as $key => $pattern) {
        if (preg_match($pattern, $get($key)) !== 1) {
            throw new InvalidArgumentException($key);
        }
    }
    return [
        'db_type' => $type,
        $prefix . '_hostname' => $get('db_host'),
        $prefix . '_port' => $get('db_port'),
        $prefix . '_databasename' => $get('db_name'),
        $prefix . '_username' => $get('db_user'),
        $prefix . '_password' => is_string($in['db_pass'] ?? null) ? $in['db_pass'] : '',
    ];
}

/**
 * @param array<string,string|bool> $config
 */
function localConfigSource(array $config): string
{
    $source = "<?php\n// Created by install.php. Values here replace those in telemetry_settings.php.\n";
    foreach ($config as $name => $value) {
        $source .= '$' . $name . ' = ' . var_export($value, true) . ";\n";
    }
    return $source;
}

/**
 * @param array<string,mixed> $data
 */
function respond(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/**
 * Creates the tables, the first admin and the settings, then writes the configuration file as the last step, so that
 * a failed attempt can simply be repeated.
 *
 * @param array<string,mixed> $in
 * @return array<string,mixed>
 */
function runSetup(array $in): array
{
    $get = static fn (string $key): string => is_string($in[$key] ?? null) ? trim($in[$key]) : '';
    $username = $get('admin_user');
    $password = is_string($in['admin_pass'] ?? null) ? $in['admin_pass'] : '';
    if (!isValidAdminUsername($username)) {
        return ['error' => 'admin_user'];
    }
    if (mb_strlen($password) < 10) {
        return ['error' => 'admin_pass'];
    }
    if ($get('privacy_email') === '' && settingFromEnv('privacy_email') === null) {
        return ['error' => 'privacy_email'];
    }
    $settings = ['redact_ip' => isset($in['redact_ip']) ? 'true' : 'false'];
    foreach (['site_title', 'privacy_email', 'default_lang', 'timezone', 'retention_days'] as $key) {
        $settings[$key] = $get($key);
        if (normalizeSetting($key, $settings[$key]) === null) {
            return ['error' => $key];
        }
    }

    $config = databaseConfig($in);
    $pdo = connectDatabase($config);
    ensureResultsTable($pdo, $config['db_type']);
    ensureAdminSchema($pdo, $config['db_type']);
    ensureSettingsTable($pdo, $config['db_type']);
    if (countAdmins($pdo) > 0) {
        // An earlier attempt or an older installation: its account stays, and only its owner may continue
        $stmt = $pdo->prepare('SELECT password_hash FROM speedtest_admins WHERE username = ?');
        $stmt->execute([$username]);
        $hash = fetchOneValue($stmt);
        if (!is_string($hash) || !verifyStoredHash($password, $hash)) {
            return ['error' => 'admin_exists'];
        }
    } elseif (createAdminAccount($pdo, $username, $password) !== null) {
        return ['error' => 'admin_user'];
    }
    saveSettings($pdo, $settings);

    // Without a stored salt the obfuscated IDs could be reversed by anyone
    $config['enable_id_obfuscation'] = isset($in['obfuscate']) && getObfuscationSalt() !== 0;
    $source = localConfigSource($config);
    $temp = LOCAL_CONFIG_FILE . '.' . bin2hex(random_bytes(4)) . '.php';
    $written = @file_put_contents($temp, $source) === strlen($source) && @chmod($temp, 0600) && @rename($temp, LOCAL_CONFIG_FILE);
    if (!$written) {
        @unlink($temp);
        return ['ok' => true, 'manual' => $source];
    }
    @unlink(SETUP_KEY_FILE);
    return ['ok' => true, 'keyLeft' => is_file(SETUP_KEY_FILE)];
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!$ready || $locked !== null) {
        respond(['error' => 'locked'], 403);
    }
    $key = setupKey();
    if ($key === '' || !hash_equals($key, trim(is_string($_POST['setup_key'] ?? null) ? $_POST['setup_key'] : ''))) {
        usleep(500000);
        respond(['error' => 'setup_key'], 403);
    }
    try {
        switch ($_POST['op'] ?? '') {
            case 'check_key':
                respond(['ok' => true]);
            case 'test_db':
                $config = databaseConfig($_POST);
                $pdo = connectDatabase($config);
                respond(['ok' => true, 'admins' => countAdmins($pdo)]);
            case 'install':
                respond(runSetup($_POST));
        }
        respond(['error' => 'op'], 400);
    } catch (InvalidArgumentException $e) {
        respond(['error' => $e->getMessage()]);
    } catch (Throwable $e) {
        respond(['error' => 'database', 'detail' => $e->getMessage()]);
    }
}

$keyAvailable = $ready && $locked === null && setupKey() !== '';
$sqliteFile = suggestedSqliteFile();
$drivers = array_filter(['mysql' => 'MySQL / MariaDB', 'postgresql' => 'PostgreSQL', 'sqlite' => 'SQLite'], static function (string $type): bool {
    return extension_loaded(['mysql' => 'pdo_mysql', 'postgresql' => 'pdo_pgsql', 'sqlite' => 'pdo_sqlite'][$type]);
}, ARRAY_FILTER_USE_KEY);
if ($locked !== null) {
    http_response_code(403);
}
function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="tr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow, noarchive">
<title>Kurulum | Hız Testi</title>
<link rel="icon" type="image/svg+xml" href="images/favicon.svg">
<style>
:root{--bg:#060a14;--surface:#0f172a;--elev:#1e293b;--border:rgba(148,163,184,.25);--text:#f1f5f9;--muted:#94a3b8;--accent:#38bdf8;--ok:#34d399;--bad:#fb7185;--on:#06101c}
@media(prefers-color-scheme:light){:root{--bg:#f1f5f9;--surface:#fff;--elev:#f8fafc;--border:rgba(15,23,42,.18);--text:#0f172a;--muted:#526077;--accent:#0369a1;--ok:#047857;--bad:#be123c;--on:#fff}}
*{box-sizing:border-box}[hidden]{display:none!important}
body{margin:0;background:var(--bg);color:var(--text);font:15px/1.5 Inter,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
main{max-width:640px;margin:0 auto;padding:1.5rem 1rem 3rem}
header{display:flex;justify-content:space-between;align-items:center;gap:1rem;margin-bottom:1rem}h1{font-size:1.3rem;margin:0}h2{font-size:1.05rem;margin:0 0 .3rem}
.card{background:var(--surface);border:1px solid var(--border);border-radius:16px;padding:1.3rem}
.steps{display:flex;gap:.4rem;list-style:none;padding:0;margin:0 0 1rem}.steps li{flex:1;border-top:4px solid var(--border);padding-top:.35rem;font-size:.75rem;color:var(--muted)}.steps li.on{border-color:var(--accent);color:var(--text);font-weight:600}
label{display:block;margin:.9rem 0 0;font-weight:600;font-size:.88rem}label.check{display:flex;gap:.6rem;align-items:flex-start}.hint{display:block;font-weight:400;font-size:.8rem;color:var(--muted)}
input:not([type=checkbox]),select{display:block;width:100%;margin-top:.25rem;padding:.6rem .75rem;border-radius:10px;border:1px solid var(--border);background:var(--elev);color:var(--text);font:inherit}
input[type=checkbox]{width:18px;height:18px;margin-top:.15rem;accent-color:var(--accent);flex:none}
.two{display:grid;grid-template-columns:2fr 1fr;gap:0 .8rem}
button,.btn{display:inline-block;padding:.6rem 1.1rem;border-radius:10px;border:1px solid var(--border);background:var(--elev);color:var(--text);font:inherit;font-weight:600;cursor:pointer;text-decoration:none}
.primary{background:var(--accent);border-color:var(--accent);color:var(--on)}button:disabled{opacity:.5;cursor:default}
.nav{display:flex;justify-content:space-between;gap:.6rem;margin-top:1.4rem}:focus-visible{outline:2px solid var(--accent);outline-offset:2px}
.msg{margin-top:1rem;padding:.7rem .9rem;border-radius:10px;border:1px solid var(--bad);color:var(--bad);overflow-wrap:anywhere}.msg.good{border-color:var(--ok);color:var(--ok)}
.req{list-style:none;padding:0;margin:.6rem 0}.req li{padding:.25rem 0}.req b{color:var(--ok)}.req .no b{color:var(--bad)}
code,pre{background:var(--elev);border-radius:6px;padding:.1rem .35rem;font-size:.85em;overflow-wrap:anywhere}pre{padding:.8rem;white-space:pre-wrap;user-select:all}
</style>
</head>
<body>
<main>
<header><h1 data-t="title"></h1><button type="button" id="langBtn"></button></header>
<div class="card">
<?php if (!$ready): ?>
  <h2 data-t="reqTitle"></h2><p data-t="reqBad"></p>
  <ul class="req"><?php foreach ($requirements as $name => $ok): ?><li<?= $ok ? '' : ' class="no"' ?>><b><?= $ok ? '✓' : '✗' ?></b> <?= h((string) $name) ?></li><?php endforeach; ?></ul>
<?php elseif ($locked !== null): ?>
  <h2 data-t="lockedTitle"></h2><p data-t="<?= $locked === 'done' ? 'lockedDone' : 'lockedManual' ?>"></p>
  <a class="btn primary" href="<?= h($adminDir) ?>/" data-t="openAdmin"></a>
<?php elseif (!$keyAvailable): ?>
  <h2 data-t="keyTitle"></h2><p data-t="keyManual"></p>
  <pre>&lt;?php
// kendi-uzun-anahtariniz-123</pre>
  <p><code>results/setup_key.php</code></p><a class="btn primary" href="" data-t="reload"></a>
<?php else: ?>
  <ol class="steps" id="steps"><li data-t="step1"></li><li data-t="step2"></li><li data-t="step3"></li><li data-t="step4"></li></ol>
  <form id="form" autocomplete="off">
    <section data-step="1">
      <h2 data-t="keyTitle"></h2><p data-t="keyIntro"></p><p><code>results/setup_key.php</code></p>
      <label><span data-t="key"></span><input name="setup_key" required minlength="16" spellcheck="false"></label>
      <p class="hint" data-t="reqOk"></p>
    </section>
    <section data-step="2" hidden>
      <h2 data-t="step2"></h2><p class="hint" data-t="dbIntro"></p>
      <label><span data-t="dbType"></span><select name="db_type"><?php foreach ($drivers as $type => $name): ?><option value="<?= $type ?>"><?= $name ?></option><?php endforeach; ?></select></label>
      <div id="dbServer">
        <div class="two"><label><span data-t="dbHost"></span><input name="db_host" value="localhost" required></label><label><span data-t="dbPort"></span><input name="db_port" value="3306" inputmode="numeric" required></label></div>
        <label><span data-t="dbName"></span><input name="db_name" required></label>
        <label><span data-t="dbUser"></span><input name="db_user" required></label>
        <label><span data-t="dbPass"></span><input name="db_pass" type="password" autocomplete="off"></label>
      </div>
      <div id="dbFile" hidden><label><span data-t="sqliteFile"></span><input name="sqlite_file" value="<?= h($sqliteFile) ?>" required><span class="hint" data-t="sqliteHint"></span></label></div>
    </section>
    <section data-step="3" hidden>
      <h2 data-t="step3"></h2><p class="hint" id="adminIntro" data-t="adminIntro"></p>
      <label><span data-t="adminUser"></span><input name="admin_user" value="admin" required pattern="[A-Za-z0-9_.\-]{3,64}" autocomplete="username"></label>
      <label><span data-t="adminPass"></span><input name="admin_pass" type="password" required minlength="10" autocomplete="new-password"></label>
      <label><span data-t="adminPass2"></span><input name="admin_pass2" type="password" required autocomplete="new-password"></label>
    </section>
    <section data-step="4" hidden>
      <h2 data-t="step4"></h2><p class="hint" data-t="siteIntro"></p>
      <label><span data-t="siteTitle"></span><input name="site_title" maxlength="80" placeholder="Hız Testi"></label>
      <label><span data-t="email"></span><input name="privacy_email" type="email" required><span class="hint" data-t="emailHint"></span></label>
      <label><span data-t="lang"></span><select name="default_lang"><option value="" data-t="langAuto"></option><option value="tr">Türkçe</option><option value="en">English</option></select></label>
      <label><span data-t="tz"></span><select name="timezone"><?php foreach (DateTimeZone::listIdentifiers() as $zone): ?><option<?= $zone === 'Europe/Istanbul' ? ' selected' : '' ?>><?= h($zone) ?></option><?php endforeach; ?></select></label>
      <label><span data-t="retention"></span><input name="retention_days" type="number" min="0" max="3650" value="0" required><span class="hint" data-t="retentionHint"></span></label>
      <label class="check"><input type="checkbox" name="redact_ip" value="1"><span data-t="redact"></span></label>
      <label class="check"><input type="checkbox" name="obfuscate" value="1" checked><span><span data-t="obfuscate"></span><span class="hint" data-t="obfuscateHint"></span></span></label>
    </section>
    <div class="msg" id="msg" role="alert" hidden></div>
    <div class="nav"><button type="button" id="back" data-t="back" hidden></button><span></span><button type="submit" class="primary" id="next" data-t="next"></button></div>
  </form>
  <div id="done" hidden>
    <h2 data-t="doneTitle"></h2><div id="manual" hidden><p data-t="manual"></p><p><code>results/telemetry_settings.local.php</code></p><pre id="manualSrc"></pre></div>
    <p id="doneText" data-t="doneText"></p><p id="keyLeft" data-t="keyLeft" hidden></p>
    <a class="btn primary" href="<?= h($adminDir) ?>/" data-t="openAdmin"></a> <a class="btn" href="index.html" data-t="openSite"></a>
  </div>
<?php endif; ?>
</div>
</main>
<script>
const TX = {
  tr: {
    title: "Kurulum Sihirbazı", step1: "Anahtar", step2: "Veritabanı", step3: "Yönetici", step4: "Site", next: "Devam", back: "Geri", install: "Kurulumu Tamamla", busy: "Bekleyin…", reload: "Yenile",
    reqTitle: "Eksik gereksinimler", reqBad: "Kuruluma devam etmek için hosting panelinizden (ör. cPanel → PHP Seçici) işaretli eksikleri giderip sayfayı yenileyin.", reqOk: "PHP sürümü ve gerekli eklentiler uygun.",
    lockedTitle: "Kurulum kapalı", lockedDone: "Bu site zaten kurulmuş. Ayarları yönetim panelinden değiştirebilirsiniz.", lockedManual: "Veritabanı ortam değişkenleriyle veya telemetry_settings.php dosyasıyla ayarlanmış, bu yüzden sihirbaz kullanılamaz. İlk yönetici için ADMIN_PASSWORD ortam değişkenini tanımlayıp yönetim panelini açın.",
    keyTitle: "Kurulum anahtarı", keyIntro: "Siteyi yalnızca sizin kurabilmeniz için sunucuda bir anahtar oluşturuldu. Dosya yöneticisi, FTP veya SSH ile aşağıdaki dosyayı açın ve içindeki anahtarı buraya yazın.", keyManual: "PHP, results klasörüne yazamıyor. Aşağıdaki dosyayı kendi belirlediğiniz en az 16 karakterlik bir anahtarla (harf, rakam, tire) oluşturup sayfayı yenileyin.", key: "Anahtar",
    dbIntro: "MySQL veya PostgreSQL kullanıyorsanız veritabanını ve kullanıcısını önce hosting panelinizde oluşturun. Tabloları sihirbaz oluşturur.", dbType: "Veritabanı türü", dbHost: "Sunucu", dbPort: "Port", dbName: "Veritabanı adı", dbUser: "Kullanıcı adı", dbPass: "Parola", sqliteFile: "Veritabanı dosyası", sqliteHint: "Tam yol. Mümkünse web klasörünün dışında olmalı ki dosya internetten indirilemesin.",
    adminIntro: "Yönetim paneline bu bilgilerle gireceksiniz.", adminExists: "Bu veritabanında zaten yönetici hesabı var. Devam etmek için o hesabın bilgilerini girin.", adminUser: "Kullanıcı adı", adminPass: "Parola (en az 10 karakter)", adminPass2: "Parola (tekrar)", mismatch: "Parolalar aynı değil.",
    siteIntro: "Bunların hepsini sonradan panelden değiştirebilirsiniz.", siteTitle: "Site başlığı (isteğe bağlı)", email: "Gizlilik iletişim e-postası", emailHint: "Gizlilik politikasında herkese açık olarak gösterilir.", lang: "Varsayılan dil", langAuto: "Ziyaretçinin tarayıcısına göre", tz: "Saat dilimi", retention: "Eski kayıtları otomatik sil (gün)", retentionHint: "0 = silme.", redact: "IP adreslerini kaydetmeden önce gizle", obfuscate: "Sonuç bağlantılarında tahmin edilemeyen kimlikler kullan", obfuscateHint: "Önerilir. Başkalarının sonuçlarının sırayla denenerek görülmesini zorlaştırır.",
    doneTitle: "Kurulum tamamlandı", doneText: "Yönetim paneline giriş yapabilirsiniz. install.php kendini kilitledi, isterseniz silebilirsiniz.", manual: "Son bir adım kaldı: PHP, results klasörüne yazamadığı için aşağıdaki içerikle bu dosyayı siz oluşturun. Dosya veritabanı parolasını içerebilir. Ardından results/setup_key.php dosyasını silin.", keyLeft: "results/setup_key.php silinemedi, lütfen elle silin.", openAdmin: "Yönetim Paneli", openSite: "Siteyi Aç",
    e_setup_key: "Anahtar yanlış.", e_locked: "Kurulum kapalı. Sayfayı yenileyin.", e_database: "Veritabanı hatası:", e_sqlite_path: "Dosya için .sqlite veya .db ile biten tam bir yol yazın.", e_sqlite_dir: "Klasör oluşturulamadı. Yazılabilir bir konum seçin.", e_db_type: "Veritabanı türünü seçin.", e_db_host: "Sunucu adı geçersiz.", e_db_port: "Port geçersiz.", e_db_name: "Veritabanı adı geçersiz.", e_db_user: "Veritabanı kullanıcı adı geçersiz.",
    e_admin_user: "Yönetici adı 3-64 karakter olmalı (harf, rakam, . _ -).", e_admin_pass: "Yönetici parolası en az 10 karakter olmalı.", e_admin_exists: "Bu veritabanında zaten yönetici var. Yönetici adımında o hesabın bilgilerini girin.", e_site_title: "Site başlığı geçersiz.", e_privacy_email: "Geçerli bir e-posta adresi girin.", e_timezone: "Saat dilimi geçersiz.", e_retention_days: "Gün sayısı 0-3650 olmalı.", e_network: "Sunucuya ulaşılamadı veya sunucu hata verdi. Tekrar deneyin."
  },
  en: {
    title: "Setup Wizard", step1: "Key", step2: "Database", step3: "Admin", step4: "Site", next: "Continue", back: "Back", install: "Finish Setup", busy: "Please wait…", reload: "Reload",
    reqTitle: "Missing requirements", reqBad: "Fix the marked items in your hosting panel (for example cPanel → Select PHP Version), then reload this page.", reqOk: "The PHP version and required extensions are fine.",
    lockedTitle: "Setup is closed", lockedDone: "This site is already set up. You can change its settings in the admin panel.", lockedManual: "The database is configured with environment variables or telemetry_settings.php, so the wizard cannot be used. Set the ADMIN_PASSWORD environment variable and open the admin panel to create the first admin.",
    keyTitle: "Setup key", keyIntro: "A key was created on the server so that only you can set up this site. Open the file below with your file manager, FTP or SSH and enter the key it contains.", keyManual: "PHP cannot write to the results folder. Create the file below with a key of your own (at least 16 letters, digits or dashes), then reload this page.", key: "Key",
    dbIntro: "For MySQL or PostgreSQL, first create the database and its user in your hosting panel. The wizard creates the tables.", dbType: "Database type", dbHost: "Host", dbPort: "Port", dbName: "Database name", dbUser: "Username", dbPass: "Password", sqliteFile: "Database file", sqliteHint: "Full path. Keep it outside the web folder if you can, so that it cannot be downloaded.",
    adminIntro: "You will sign in to the admin panel with these details.", adminExists: "This database already has an admin account. Enter the details of that account to continue.", adminUser: "Username", adminPass: "Password (at least 10 characters)", adminPass2: "Password (again)", mismatch: "The passwords do not match.",
    siteIntro: "You can change all of these later in the panel.", siteTitle: "Site title (optional)", email: "Privacy contact email", emailHint: "Shown publicly in the privacy policy.", lang: "Default language", langAuto: "Follow the visitor's browser", tz: "Time zone", retention: "Delete old records automatically (days)", retentionHint: "0 = keep them.", redact: "Mask IP addresses before storing them", obfuscate: "Use IDs in result links that cannot be guessed", obfuscateHint: "Recommended. Makes it harder to see other people's results by counting up.",
    doneTitle: "Setup complete", doneText: "You can now sign in to the admin panel. install.php has locked itself; you may delete it.", manual: "One step is left: PHP cannot write to the results folder, so create this file yourself with the content below. It may contain your database password. Then delete results/setup_key.php.", keyLeft: "results/setup_key.php could not be deleted. Please delete it yourself.", openAdmin: "Admin Panel", openSite: "Open Site",
    e_setup_key: "The key is wrong.", e_locked: "Setup is closed. Reload the page.", e_database: "Database error:", e_sqlite_path: "Enter a full path ending in .sqlite or .db.", e_sqlite_dir: "The folder could not be created. Choose a writable location.", e_db_type: "Choose a database type.", e_db_host: "Invalid host.", e_db_port: "Invalid port.", e_db_name: "Invalid database name.", e_db_user: "Invalid database username.",
    e_admin_user: "The admin name must be 3-64 characters (letters, digits, . _ -).", e_admin_pass: "The admin password must be at least 10 characters.", e_admin_exists: "This database already has an admin. Enter the details of that account in the Admin step.", e_site_title: "Invalid site title.", e_privacy_email: "Enter a valid email address.", e_timezone: "Invalid time zone.", e_retention_days: "Days must be 0-3650.", e_network: "The server could not be reached or returned an error. Try again."
  }
};
const $ = (id) => document.getElementById(id);
let lang = (navigator.languages || [navigator.language]).some((l) => /^tr\b/i.test(l)) ? "tr" : "en";
let step = 1;
function translate() {
  document.documentElement.lang = lang;
  document.title = TX[lang].title;
  $("langBtn").textContent = lang === "tr" ? "EN" : "TR";
  document.querySelectorAll("[data-t]").forEach((n) => { n.textContent = TX[lang][n.dataset.t]; });
}
$("langBtn").onclick = () => { lang = lang === "tr" ? "en" : "tr"; translate(); };
translate();

const form = $("form");
if (form) {
  const f = form.elements;
  const sections = [...form.querySelectorAll("[data-step]")];
  const zone = Intl.DateTimeFormat().resolvedOptions().timeZone;
  if ([...f.timezone.options].some((o) => o.value === zone)) f.timezone.value = zone;

  const showMessage = (text) => { $("msg").textContent = text || ""; $("msg").hidden = !text; };
  const go = (n) => {
    step = n;
    sections.forEach((s) => { s.hidden = Number(s.dataset.step) !== n; });
    [...$("steps").children].forEach((li, i) => { li.classList.toggle("on", i < n); });
    $("back").hidden = n === 1;
    $("next").dataset.t = n === 4 ? "install" : "next";
    showMessage("");
    translate();
    const first = sections[n - 1].querySelector("input,select");
    if (first) first.focus();
  };
  const databaseChanged = () => {
    const type = f.db_type.value;
    $("dbServer").hidden = type === "sqlite";
    $("dbFile").hidden = type !== "sqlite";
    if (["3306", "5432"].includes(f.db_port.value)) f.db_port.value = type === "postgresql" ? "5432" : "3306";
  };
  f.db_type.onchange = databaseChanged;
  databaseChanged();

  const send = async (op) => {
    const body = new FormData(form);
    body.append("op", op);
    body.delete("admin_pass2");
    try {
      return await (await fetch("install.php", { method: "POST", body })).json();
    } catch (e) {
      return { error: "network" };
    }
  };
  // Hidden steps would block native validation of the whole form, so only the visible fields are checked
  form.noValidate = true;
  $("back").onclick = () => go(step - 1);
  form.onsubmit = async (event) => {
    event.preventDefault();
    showMessage("");
    const visible = [...sections[step - 1].querySelectorAll("input,select")].filter((n) => n.offsetParent !== null);
    if (!visible.every((n) => n.reportValidity())) return;
    if (step === 3) {
      if (f.admin_pass.value !== f.admin_pass2.value) return showMessage(TX[lang].mismatch);
      return go(4);
    }
    $("next").disabled = true;
    $("next").textContent = TX[lang].busy;
    const res = await send({ 1: "check_key", 2: "test_db", 4: "install" }[step]);
    $("next").disabled = false;
    translate();
    if (!res.ok) {
      return showMessage((TX[lang]["e_" + res.error] || res.error) + (res.detail ? " " + res.detail : ""));
    }
    if (step === 2) $("adminIntro").dataset.t = res.admins > 0 ? "adminExists" : "adminIntro";
    if (step < 4) return go(step + 1);
    form.hidden = $("steps").hidden = true;
    $("done").hidden = false;
    $("manual").hidden = !res.manual;
    $("doneText").hidden = Boolean(res.manual);
    $("manualSrc").textContent = res.manual || "";
    $("keyLeft").hidden = !res.keyLeft;
  };
  go(1);
}
</script>
</body>
</html>
