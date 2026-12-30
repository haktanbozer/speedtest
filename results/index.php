<?php
declare(strict_types=1);

require_once __DIR__ . '/telemetry_db.php';

if (function_exists('putenv')) {
    @putenv('GDFONTPATH=' . realpath(__DIR__));
}

header('X-Content-Type-Options: nosniff');

function tryFont(string $name): ?string
{
    $fullPathToFont = __DIR__ . '/' . $name . '.ttf';
    if (is_readable($fullPathToFont) && is_array(@imageftbbox(12, 0, $fullPathToFont, 'M'))) {
        return $fullPathToFont;
    }
    if (is_array(@imageftbbox(12, 0, $name, 'M'))) {
        return $name;
    }

    return null;
}

function formatImgMetric($d): string
{
    $num = (float) $d;
    if ($num < 10) {
        return number_format($num, 2, '.', '');
    }
    if ($num < 100) {
        return number_format($num, 1, '.', '');
    }

    return number_format($num, 0, '.', '');
}

function formatSpeedtestDataForImage(array $speedtest): array
{
    $speedtest['dl'] = formatImgMetric($speedtest['dl'] ?? 0);
    $speedtest['ul'] = formatImgMetric($speedtest['ul'] ?? 0);
    $speedtest['ping'] = formatImgMetric($speedtest['ping'] ?? 0);
    $speedtest['jitter'] = formatImgMetric($speedtest['jitter'] ?? 0);
    $speedtest['timestamp'] = utcToDisplay((string) ($speedtest['timestamp'] ?? ''));

    $decoded = json_decode((string) ($speedtest['ispinfo'] ?? ''), true);
    $processed = (is_array($decoded) && isset($decoded['processedString']) && is_string($decoded['processedString']))
        ? $decoded['processedString']
        : '';

    $dash = strpos($processed, ' - ');
    if ($dash !== false) {
        $ispinfo = substr($processed, $dash + 3);
        $ispinfo = (string) preg_replace('/\s*\((?:<)?\d+\s*(?:km|mi)\)\s*$/i', '', $ispinfo);
    } else {
        $ispinfo = '';
    }

    $speedtest['ispinfo'] = trim($ispinfo);

    return $speedtest;
}

function drawImage(array $speedtest, string $lang = 'tr'): void
{
    $isEn = ($lang === 'en');
    $data = formatSpeedtestDataForImage($speedtest);
    $dl = (string) $data['dl'];
    $ul = (string) $data['ul'];
    $ping = (string) $data['ping'];
    $jit = (string) $data['jitter'];
    $ispinfo = (string) $data['ispinfo'];
    $timestamp = (string) $data['timestamp'];

    $SCALE = 1.25;
    $SMALL_SEP = 8 * $SCALE;
    $WIDTH = (int) round(400 * $SCALE);
    $HEIGHT = (int) round(229 * $SCALE);
    $im = imagecreatetruecolor($WIDTH, $HEIGHT);

    $BACKGROUND_COLOR = imagecolorallocate($im, 20, 21, 22);
    $TEXT_COLOR_LABEL = imagecolorallocate($im, 163, 166, 169);
    $TEXT_COLOR_PING_METER = imagecolorallocate($im, 240, 239, 236);
    $TEXT_COLOR_JIT_METER = imagecolorallocate($im, 240, 239, 236);
    $TEXT_COLOR_DL_METER = imagecolorallocate($im, 134, 168, 255);
    $TEXT_COLOR_UL_METER = imagecolorallocate($im, 255, 157, 92);
    $TEXT_COLOR_MEASURE = imagecolorallocate($im, 163, 166, 169);
    $TEXT_COLOR_ISP = imagecolorallocate($im, 240, 239, 236);
    $SEPARATOR_COLOR = imagecolorallocate($im, 54, 57, 60);
    $TEXT_COLOR_TIMESTAMP = imagecolorallocate($im, 163, 166, 169);
    $TEXT_COLOR_WATERMARK = imagecolorallocate($im, 163, 166, 169);

    $FONT_LABEL = tryFont('OpenSans-Semibold');
    $FONT_METER = tryFont('OpenSans-Light');
    $FONT_MEASURE = tryFont('OpenSans-Semibold');
    $FONT_ISP = tryFont('OpenSans-Semibold');
    $FONT_TIMESTAMP = tryFont('OpenSans-Light');
    $FONT_WATERMARK = tryFont('OpenSans-Light');

    if (!$FONT_LABEL || !$FONT_METER || !$FONT_MEASURE) {
        http_response_code(500);
        exit(1);
    }

    $FONT_LABEL_SIZE = 13 * $SCALE;
    $FONT_LABEL_SIZE_BIG = 15 * $SCALE;
    $FONT_METER_SIZE = 20 * $SCALE;
    $FONT_METER_SIZE_BIG = 22 * $SCALE;
    $FONT_MEASURE_SIZE = 12 * $SCALE;
    $FONT_MEASURE_SIZE_BIG = 12 * $SCALE;
    $FONT_ISP_SIZE = 9 * $SCALE;
    $FONT_TIMESTAMP_SIZE = 8 * $SCALE;
    $FONT_WATERMARK_SIZE = 8 * $SCALE;

    $POSITION_X_PING = 125 * $SCALE;
    $POSITION_Y_PING_LABEL = (int) round(24 * $SCALE);
    $POSITION_Y_PING_METER = (int) round(60 * $SCALE);
    $POSITION_Y_PING_MEASURE = (int) round(60 * $SCALE);

    $POSITION_X_JIT = 275 * $SCALE;
    $POSITION_Y_JIT_LABEL = (int) round(24 * $SCALE);
    $POSITION_Y_JIT_METER = (int) round(60 * $SCALE);
    $POSITION_Y_JIT_MEASURE = (int) round(60 * $SCALE);

    $POSITION_X_DL = 120 * $SCALE;
    $POSITION_Y_DL_LABEL = (int) round(105 * $SCALE);
    $POSITION_Y_DL_METER = (int) round(143 * $SCALE);
    $POSITION_Y_DL_MEASURE = (int) round(169 * $SCALE);

    $POSITION_X_UL = 280 * $SCALE;
    $POSITION_Y_UL_LABEL = (int) round(105 * $SCALE);
    $POSITION_Y_UL_METER = (int) round(143 * $SCALE);
    $POSITION_Y_UL_MEASURE = (int) round(169 * $SCALE);

    $POSITION_X_ISP = (int) round(8 * $SCALE);
    $POSITION_Y_ISP = (int) round(203 * $SCALE);
    $SEPARATOR_Y = (int) round(211 * $SCALE);
    $POSITION_X_TIMESTAMP = (int) round(8 * $SCALE);
    $POSITION_Y_TIMESTAMP = (int) round(223 * $SCALE);
    $POSITION_Y_WATERMARK = (int) round(223 * $SCALE);

    $MBPS_TEXT = 'Mbps';
    $MS_TEXT = 'ms';
    $PING_TEXT = $isEn ? 'Ping' : 'Gecikme';
    $JIT_TEXT = $isEn ? 'Jitter' : 'Sapma';
    $DL_TEXT = $isEn ? 'Download' : 'İndirme';
    $UL_TEXT = $isEn ? 'Upload' : 'Yükleme';
    $siteTitle = appSetting('site_title');
    $WATERMARK_TEXT = $siteTitle !== '' ? mb_substr($siteTitle, 0, 40) : ($isEn ? 'Speedtest' : 'Hız Testi');

    $mbpsBbox = imageftbbox($FONT_MEASURE_SIZE_BIG, 0, $FONT_MEASURE, $MBPS_TEXT);
    $msBbox = imageftbbox($FONT_MEASURE_SIZE, 0, $FONT_MEASURE, $MS_TEXT);
    $pingBbox = imageftbbox($FONT_LABEL_SIZE, 0, $FONT_LABEL, $PING_TEXT);
    $pingMeterBbox = imageftbbox($FONT_METER_SIZE, 0, $FONT_METER, $ping);
    $jitBbox = imageftbbox($FONT_LABEL_SIZE, 0, $FONT_LABEL, $JIT_TEXT);
    $jitMeterBbox = imageftbbox($FONT_METER_SIZE, 0, $FONT_METER, $jit);
    $dlBbox = imageftbbox($FONT_LABEL_SIZE_BIG, 0, $FONT_LABEL, $DL_TEXT);
    $dlMeterBbox = imageftbbox($FONT_METER_SIZE_BIG, 0, $FONT_METER, $dl);
    $ulBbox = imageftbbox($FONT_LABEL_SIZE_BIG, 0, $FONT_LABEL, $UL_TEXT);
    $ulMeterBbox = imageftbbox($FONT_METER_SIZE_BIG, 0, $FONT_METER, $ul);
    $watermarkBbox = imageftbbox($FONT_WATERMARK_SIZE, 0, $FONT_WATERMARK, $WATERMARK_TEXT);
    $POSITION_X_WATERMARK = (int) round($WIDTH - $watermarkBbox[4] - 8 * $SCALE);

    imagefilledrectangle($im, 0, 0, $WIDTH, $HEIGHT, $BACKGROUND_COLOR);

    imagefttext($im, $FONT_LABEL_SIZE, 0, (int) round($POSITION_X_PING - $pingBbox[4] / 2), $POSITION_Y_PING_LABEL, $TEXT_COLOR_LABEL, $FONT_LABEL, $PING_TEXT);
    imagefttext($im, $FONT_METER_SIZE, 0, (int) round($POSITION_X_PING - $pingMeterBbox[4] / 2 - $msBbox[4] / 2 - $SMALL_SEP / 2), $POSITION_Y_PING_METER, $TEXT_COLOR_PING_METER, $FONT_METER, $ping);
    imagefttext($im, $FONT_MEASURE_SIZE, 0, (int) round($POSITION_X_PING + $pingMeterBbox[4] / 2 + $SMALL_SEP / 2 - $msBbox[4] / 2), $POSITION_Y_PING_MEASURE, $TEXT_COLOR_MEASURE, $FONT_MEASURE, $MS_TEXT);

    imagefttext($im, $FONT_LABEL_SIZE, 0, (int) round($POSITION_X_JIT - $jitBbox[4] / 2), $POSITION_Y_JIT_LABEL, $TEXT_COLOR_LABEL, $FONT_LABEL, $JIT_TEXT);
    imagefttext($im, $FONT_METER_SIZE, 0, (int) round($POSITION_X_JIT - $jitMeterBbox[4] / 2 - $msBbox[4] / 2 - $SMALL_SEP / 2), $POSITION_Y_JIT_METER, $TEXT_COLOR_JIT_METER, $FONT_METER, $jit);
    imagefttext($im, $FONT_MEASURE_SIZE, 0, (int) round($POSITION_X_JIT + $jitMeterBbox[4] / 2 + $SMALL_SEP / 2 - $msBbox[4] / 2), $POSITION_Y_JIT_MEASURE, $TEXT_COLOR_MEASURE, $FONT_MEASURE, $MS_TEXT);

    imagefttext($im, $FONT_LABEL_SIZE_BIG, 0, (int) round($POSITION_X_DL - $dlBbox[4] / 2), $POSITION_Y_DL_LABEL, $TEXT_COLOR_LABEL, $FONT_LABEL, $DL_TEXT);
    imagefttext($im, $FONT_METER_SIZE_BIG, 0, (int) round($POSITION_X_DL - $dlMeterBbox[4] / 2), $POSITION_Y_DL_METER, $TEXT_COLOR_DL_METER, $FONT_METER, $dl);
    imagefttext($im, $FONT_MEASURE_SIZE_BIG, 0, (int) round($POSITION_X_DL - $mbpsBbox[4] / 2), $POSITION_Y_DL_MEASURE, $TEXT_COLOR_MEASURE, $FONT_MEASURE, $MBPS_TEXT);

    imagefttext($im, $FONT_LABEL_SIZE_BIG, 0, (int) round($POSITION_X_UL - $ulBbox[4] / 2), $POSITION_Y_UL_LABEL, $TEXT_COLOR_LABEL, $FONT_LABEL, $UL_TEXT);
    imagefttext($im, $FONT_METER_SIZE_BIG, 0, (int) round($POSITION_X_UL - $ulMeterBbox[4] / 2), $POSITION_Y_UL_METER, $TEXT_COLOR_UL_METER, $FONT_METER, $ul);
    imagefttext($im, $FONT_MEASURE_SIZE_BIG, 0, (int) round($POSITION_X_UL - $mbpsBbox[4] / 2), $POSITION_Y_UL_MEASURE, $TEXT_COLOR_MEASURE, $FONT_MEASURE, $MBPS_TEXT);

    imagefttext($im, $FONT_ISP_SIZE, 0, $POSITION_X_ISP, $POSITION_Y_ISP, $TEXT_COLOR_ISP, $FONT_ISP, $ispinfo);
    imagefilledrectangle($im, 0, $SEPARATOR_Y, $WIDTH, $SEPARATOR_Y, $SEPARATOR_COLOR);
    imagefttext($im, $FONT_TIMESTAMP_SIZE, 0, $POSITION_X_TIMESTAMP, $POSITION_Y_TIMESTAMP, $TEXT_COLOR_TIMESTAMP, $FONT_TIMESTAMP, $timestamp);
    imagefttext($im, $FONT_WATERMARK_SIZE, 0, $POSITION_X_WATERMARK, $POSITION_Y_WATERMARK, $TEXT_COLOR_WATERMARK, $FONT_WATERMARK, $WATERMARK_TEXT);

    header('Content-Type: image/png');
    header('Cache-Control: public, max-age=3600');
    imagepng($im);
}

$rawId = $_GET['id'] ?? null;
if (!is_string($rawId) || trim($rawId) === '') {
    http_response_code(400);
    exit(1);
}

$speedtest = getSpeedtestUserById($rawId);
if (!is_array($speedtest)) {
    http_response_code(404);
    exit(1);
}

$lang = strtolower((string) ($_GET['lang'] ?? 'tr')) === 'en' ? 'en' : 'tr';
drawImage($speedtest, $lang);
