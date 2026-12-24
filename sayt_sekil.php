<?php
declare(strict_types=1);
/** sayt_sekil.php - axca.az üçün AI render şəkli. Saytda göstərilən (aktiv) şəkil hamıya açıqdır, qalanlarını yalnız admin görür. */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/sayt_render_lib.php';
$id = (int)($_GET['id'] ?? 0);
$row = $id > 0 && sr_ensure($conn) ? d_one($conn, 'SELECT fayl, st FROM sayt_render WHERE id=' . $id) : [];
if (!$row) { http_response_code(404); exit; }
if ($row['st'] !== 'aktiv') { require_once __DIR__ . '/inc/auth_guard.php'; axca_require_staff('text'); }
$f = SR_DIR . '/' . basename((string)$row['fayl']);
if (!is_file($f)) { http_response_code(404); exit; }
// ?w=144|320|480|640|960 — sayt kartları üçün kiçik nüsxə (640, 960 — yüksək ölçülü ekranlar üçün) (bir dəfə yaradılır, sonra diskdən verilir); alınmasa orijinal gedir
$w = (int)($_GET['w'] ?? 0);
if (in_array($w, [144, 320, 480, 640, 960], true) && $row['st'] === 'aktiv' && function_exists('imagewebp')) {
    $t = SR_DIR . '/.v' . $w . '_' . pathinfo($f, PATHINFO_FILENAME) . '.webp';
    if (!is_file($t) || filemtime($t) < filemtime($f)) {
        $im = substr($f, -5) === '.webp' ? @imagecreatefromwebp($f) : @imagecreatefromstring((string)file_get_contents($f));
        if ($im) {
            $sw = imagesx($im);
            if ($sw > $w) { $sm = imagescale($im, $w, -1, IMG_BICUBIC); if ($sm) { @imagewebp($sm, $t . '.tmp', $w >= 960 ? 80 : ($w >= 640 ? 75 : 72)) && @rename($t . '.tmp', $t); imagedestroy($sm); } }
            imagedestroy($im);
        }
    }
    if (is_file($t)) $f = $t;
}
header('Content-Type: ' . (substr($f, -5) === '.webp' ? 'image/webp' : 'image/jpeg'));
header('Cache-Control: ' . ($row['st'] === 'aktiv' ? 'public, max-age=2592000, immutable' : 'private, no-store'));
header('Access-Control-Allow-Origin: *');
header('Content-Length: ' . filesize($f));
readfile($f);
