<?php
declare(strict_types=1);

/**
 * Fills in the link preview tags (WhatsApp, Facebook, X, ...). Crawlers do not run JavaScript and need absolute
 * addresses, so the static tags in index.html are replaced on the server.
 */
function withSocialMeta(string $html): string
{
    $title = trim((string) getenv('TITLE'));
    $lang = '';
    $settings = __DIR__ . '/results/telemetry_db.php';
    if (is_file($settings)) {
        require_once $settings;
        $title = $title !== '' ? $title : appSetting('site_title');
        $lang = appSetting('default_lang');
    }
    $escape = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    if ($title !== '') {
        // A callback, because "$1" or "\1" in the title would be expanded in a replacement string
        $html = (string) preg_replace_callback('~<title>.*?</title>~s', static fn (): string => '<title>' . $escape($title) . '</title>', $html, 1);
    }

    $en = $lang === 'en';
    $tags = [
        'og:type' => 'website',
        'og:locale' => $en ? 'en_US' : 'tr_TR',
        'og:title' => $title !== '' ? $title : ($en ? 'Speedtest' : 'Hız Testi'),
        'og:description' => $en
            ? 'Measure your download and upload speed, ping and jitter in your browser.'
            : 'İnternetinizin indirme ve yükleme hızını, ping ve jitter değerlerini tarayıcınızda ölçün.',
    ];
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if (preg_match('/^(?:[A-Za-z0-9.-]+|\[[0-9A-Fa-f:.]+\])(?::\d{1,5})?$/D', $host) === 1) {
        $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        $path = (string) strtok((string) ($_SERVER['REQUEST_URI'] ?? '/'), '?');
        $base = ($https ? 'https://' : 'http://') . $host . substr($path, 0, (int) strrpos($path, '/')) . '/';
        $tags += ['og:url' => $base, 'og:image' => $base . 'images/preview.jpg', 'og:image:width' => '1200', 'og:image:height' => '630'];
    }

    $meta = '<meta name="twitter:card" content="summary_large_image" />';
    foreach ($tags as $property => $content) {
        $meta .= "\n  <meta property=\"" . $property . '" content="' . $escape($content) . '" />';
    }
    return (string) preg_replace_callback('~<!-- SOCIAL_META -->.*?<!-- /SOCIAL_META -->~s', static fn (): string => $meta, $html, 1);
}
