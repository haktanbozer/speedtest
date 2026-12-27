<?php
declare(strict_types=1);

error_reporting(0);

session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();

require __DIR__ . '/telemetry_settings.php';
require_once __DIR__ . '/telemetry_db.php';

header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0, s-maxage=0');
header('Pragma: no-cache');

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = (string) $_SESSION['csrf_token'];

$lang = strtolower((string) ($_GET['lang'] ?? ($_SESSION['lang'] ?? 'tr'))) === 'en' ? 'en' : 'tr';
$_SESSION['lang'] = $lang;
$isEn = ($lang === 'en');

function e(mixed $val): string
{
    return htmlspecialchars((string) $val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$op = (string) ($_GET['op'] ?? '');
$isLogged = !empty($_SESSION['logged']) && $_SESSION['logged'] === true;
$authConfigured = isset($stats_password) && is_string($stats_password) && $stats_password !== '' && $stats_password !== 'PASSWORD';
$loginError = false;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $postedCsrf = (string) ($_POST['csrf_token'] ?? '');
    if (hash_equals($csrfToken, $postedCsrf)) {
        if ($op === 'logout' && $isLogged) {
            $_SESSION = [];
            session_destroy();
            header('Location: stats.php?lang=' . $lang);
            exit;
        }
        if ($op === 'login' && $authConfigured) {
            $submittedPass = (string) ($_POST['password'] ?? '');
            if (hash_equals($stats_password, $submittedPass)) {
                session_regenerate_id(true);
                $_SESSION['logged'] = true;
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                header('Location: stats.php?lang=' . $lang);
                exit;
            }
            $loginError = true;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="<?= e($lang) ?>">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title><?= $isEn ? 'Speedtest - Telemetry Stats' : 'Hız Testi - Telemetri İstatistikleri' ?></title>
    <style>
        :root {
            color-scheme: dark;
            --bg: #0b1120;
            --card: #111827;
            --border: #1f2937;
            --text: #f3f4f6;
            --muted: #9ca3af;
            --accent: #38bdf8;
            --danger: #ef4444;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 2rem 1rem;
            background: var(--bg);
            color: var(--text);
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
        }
        .container {
            max-width: 960px;
            margin: 0 auto;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 16px;
            padding: 1.75rem;
            box-shadow: 0 20px 50px rgba(0, 0, 0, 0.45);
        }
        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 1rem;
            flex-wrap: wrap;
            border-bottom: 1px solid var(--border);
            padding-bottom: 1rem;
            margin-bottom: 1.5rem;
        }
        h1 { margin: 0; font-size: 1.4rem; font-weight: 600; }
        .lang-switch a {
            color: var(--muted);
            text-decoration: none;
            padding: 0.3rem 0.65rem;
            border-radius: 6px;
            border: 1px solid var(--border);
            font-size: 0.85rem;
        }
        .lang-switch a.active {
            color: #0b1120;
            background: var(--accent);
            border-color: var(--accent);
            font-weight: 600;
        }
        input[type="text"], input[type="password"] {
            background: #0b1120;
            border: 1px solid var(--border);
            color: var(--text);
            padding: 0.55rem 0.8rem;
            border-radius: 8px;
            font-size: 0.95rem;
        }
        button, input[type="submit"] {
            background: var(--accent);
            color: #0b1120;
            font-weight: 600;
            border: none;
            padding: 0.55rem 1rem;
            border-radius: 8px;
            cursor: pointer;
            font-size: 0.9rem;
        }
        .btn-secondary {
            background: transparent;
            color: var(--text);
            border: 1px solid var(--border);
        }
        .alert {
            padding: 0.85rem 1rem;
            border-radius: 8px;
            background: rgba(239, 68, 68, 0.12);
            border: 1px solid rgba(239, 68, 68, 0.35);
            color: #fca5a5;
            margin-bottom: 1rem;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            margin: 1.25rem 0;
            font-size: 0.9rem;
        }
        th, td {
            border: 1px solid var(--border);
            padding: 0.55rem 0.75rem;
            text-align: left;
            vertical-align: top;
        }
        th { width: 180px; color: var(--muted); font-weight: 500; background: rgba(255,255,255,0.02); }
        td { word-break: break-word; }
        .toolbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 0.75rem;
            margin-bottom: 1.25rem;
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="topbar">
            <h1><?= $isEn ? 'Speedtest Telemetry Stats' : 'Hız Testi Telemetri İstatistikleri' ?></h1>
            <div class="lang-switch">
                <a href="?lang=tr" class="<?= !$isEn ? 'active' : '' ?>">TR</a>
                <a href="?lang=en" class="<?= $isEn ? 'active' : '' ?>">EN</a>
            </div>
        </div>

        <?php if (!$authConfigured): ?>
            <div class="alert">
                <?= $isEn
                    ? 'Please set a strong PASSWORD environment variable or update $stats_password in telemetry_settings.php to enable access.'
                    : 'Erişimi etkinleştirmek için lütfen PASSWORD ortam değişkenini ayarlayın veya telemetry_settings.php içindeki $stats_password değerini güncelleyin.' ?>
            </div>
        <?php elseif ($isLogged): ?>
            <div class="toolbar">
                <form action="stats.php" method="GET" style="display:flex;gap:0.5rem;flex-wrap:wrap;align-items:center;">
                    <input type="hidden" name="lang" value="<?= e($lang) ?>" />
                    <input type="hidden" name="op" value="id" />
                    <input type="text" name="id" id="id" placeholder="<?= $isEn ? 'Test ID' : 'Test Kimliği (ID)' ?>" value="<?= e($_GET['id'] ?? '') ?>" />
                    <button type="submit"><?= $isEn ? 'Search' : 'Ara' ?></button>
                    <a href="stats.php?lang=<?= e($lang) ?>" class="btn-secondary" style="padding:0.5rem 0.85rem;border-radius:8px;text-decoration:none;font-size:0.9rem;">
                        <?= $isEn ? 'Last 100 Tests' : 'Son 100 Test' ?>
                    </a>
                </form>
                <form action="stats.php?op=logout&amp;lang=<?= e($lang) ?>" method="POST">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>" />
                    <button type="submit" class="btn-secondary"><?= $isEn ? 'Sign Out' : 'Çıkış Yap' ?></button>
                </form>
            </div>

            <?php
            $searchId = trim((string) ($_GET['id'] ?? ''));
            if ($op === 'id' && $searchId !== '') {
                $speedtest = getSpeedtestUserById($searchId);
                $speedtests = [];
                if ($speedtest === false) {
                    echo '<div class="alert">' . ($isEn ? 'Database error while fetching test ID ' : 'Test ID sorgulanırken veritabanı hatası oluştu: ') . e($searchId) . '</div>';
                } elseif ($speedtest === null) {
                    echo '<div class="alert">' . ($isEn ? 'No test result found for ID: ' : 'Bu kimliğe ait test sonucu bulunamadı: ') . e($searchId) . '</div>';
                } else {
                    $speedtests = [$speedtest];
                }
            } else {
                $speedtests = getLatestSpeedtestUsers();
                if ($speedtests === false) {
                    echo '<div class="alert">' . ($isEn ? 'Error fetching latest speedtest results.' : 'Son test sonuçları alınırken bir hata oluştu.') . '</div>';
                    $speedtests = [];
                } elseif (empty($speedtests)) {
                    echo '<p style="color:var(--muted);">' . ($isEn ? 'No test results recorded yet.' : 'Henüz kaydedilmiş bir hız testi sonucu bulunmuyor.') . '</p>';
                }
            }

            foreach ($speedtests as $st):
            ?>
                <table>
                    <tr><th><?= $isEn ? 'Test ID' : 'Test Kimliği' ?></th><td><?= e($st['id_formatted'] ?? '') ?></td></tr>
                    <tr><th><?= $isEn ? 'Date & Time' : 'Tarih ve Saat' ?></th><td><?= e($st['timestamp'] ?? '') ?></td></tr>
                    <tr><th><?= $isEn ? 'IP & ISP Info' : 'IP ve İSS Bilgisi' ?></th><td><?= e($st['ip'] ?? '') ?><br/><?= e($st['ispinfo'] ?? '') ?></td></tr>
                    <tr><th><?= $isEn ? 'Browser & Locale' : 'Tarayıcı ve Dil' ?></th><td><?= e($st['ua'] ?? '') ?><br/><?= e($st['lang'] ?? '') ?></td></tr>
                    <tr><th><?= $isEn ? 'Download' : 'İndirme Hızı' ?></th><td><?= e($st['dl'] ?? '') ?> Mbps</td></tr>
                    <tr><th><?= $isEn ? 'Upload' : 'Yükleme Hızı' ?></th><td><?= e($st['ul'] ?? '') ?> Mbps</td></tr>
                    <tr><th><?= $isEn ? 'Ping' : 'Gecikme (Ping)' ?></th><td><?= e($st['ping'] ?? '') ?> ms</td></tr>
                    <tr><th><?= $isEn ? 'Jitter' : 'Sapma (Jitter)' ?></th><td><?= e($st['jitter'] ?? '') ?> ms</td></tr>
                    <?php if (!empty($st['extra'])): ?>
                    <tr><th><?= $isEn ? 'Extra' : 'Ek Bilgi' ?></th><td><?= e($st['extra']) ?></td></tr>
                    <?php endif; ?>
                    <?php if (!empty($st['log'])): ?>
                    <tr><th><?= $isEn ? 'Log' : 'Günlük' ?></th><td><pre style="margin:0;white-space:pre-wrap;font-size:0.8rem;"><?= e($st['log']) ?></pre></td></tr>
                    <?php endif; ?>
                </table>
            <?php endforeach; ?>
        <?php else: ?>
            <?php if ($loginError): ?>
                <div class="alert"><?= $isEn ? 'Invalid password.' : 'Hatalı parola girdiniz.' ?></div>
            <?php endif; ?>
            <form action="stats.php?op=login&amp;lang=<?= e($lang) ?>" method="POST" style="display:flex;gap:0.6rem;align-items:center;flex-wrap:wrap;">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>" />
                <input type="password" name="password" placeholder="<?= $isEn ? 'Admin Password' : 'Yönetici Parolası' ?>" required autocomplete="current-password" />
                <button type="submit"><?= $isEn ? 'Sign In' : 'Giriş Yap' ?></button>
            </form>
        <?php endif; ?>
    </div>
</body>
</html>
