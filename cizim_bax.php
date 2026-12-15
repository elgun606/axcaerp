<?php
declare(strict_types=1);
/**
 * cizim_bax.php - müştərinin eskiz baxışı (giriş tələb etmir, yalnız oxuyur).
 * Şkaf Cızım tətbiqi linklə «baxış rejimində» açılır və eskizi buradan götürür:
 *   GET ?i=ID&k=TOKEN        -> variantların siyahısı (nömrə, ad, tarix)
 *   GET ?i=ID&k=TOKEN&v=NO   -> bir variantın eskizi (qiymətsiz) və görünüş ayarları
 *   İşçi açarı (sk_view_token draft=true, eskiz_bax.php verir) ilə v=0 ustanın cari (yarımçıq) eskizidir.
 * TOKEN izləmə linkinin (izle.php) açarı ilə eynidir. Sifariş silinəndə link işləmir.
 */
require_once __DIR__ . '/inc/skaf_lib.php';
sk_cors();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }
function cb_out(array $d, int $code = 200): void { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') cb_out(['ok' => false, 'msg' => 'Yalnız baxış'], 405);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/orders_lib.php';

$id = (int)($_GET['i'] ?? 0); $k = (string)($_GET['k'] ?? ''); $no = (int)($_GET['v'] ?? 0);
$o = $id > 0 ? sk_order_row($conn, $id) : [];
$staff = $o && $k !== '' && hash_equals(sk_view_token($id, $o['code'], true), $k);   // işçi linki: cari eskiz də görünür
if (!$o || $k === '' || (!$staff && !hash_equals(sk_view_token($id, $o['code']), $k))) { usleep(400000); cb_out(['ok' => false, 'msg' => 'Link etibarsızdır və ya sifariş artıq yoxdur'], 404); }

$list = sk_var_list($conn, $id);
$pub = array_map(fn($v) => ['no' => $v['no'], 'ad' => $v['ad'], 'at' => $v['at']], $list);
$draft = null;
if ($staff) {
    $k0 = sk_get($conn, $id, true);
    $p0 = !empty($k0['project']) ? sk_var_public_project((string)$k0['project']) : null;
    if ($p0) { $draft = ['p' => $p0, 'at' => (string)($k0['updated_at'] ?? '')]; $pub[] = ['no' => 0, 'ad' => 'Cari eskiz', 'at' => $draft['at']]; }
}
if ($no <= 0) {
    if ($draft) {
        // cari eskizin öz görünüş ayarı saxlanmır: son variantınkı götürülür (dekor rəngləri düz çıxsın)
        $lv = $list ? sk_var_get($conn, $id, (int)end($list)['no']) : null; $ls = $lv && $lv['settings'] ? json_decode((string)$lv['settings'], true) : null;
        cb_out(['ok' => true, 'code' => $o['code'], 'musteri' => $o['musteri'], 'variants' => $pub, 'no' => 0, 'ad' => 'Cari eskiz', 'at' => $draft['at'], 'project' => $draft['p'], 'settings' => sk_var_public_settings(is_array($ls) ? $ls : null)]);
    }
    cb_out(['ok' => true, 'code' => $o['code'], 'musteri' => $o['musteri'], 'variants' => $pub]);
}

$v = sk_var_get($conn, $id, $no);
if (!$v) cb_out(['ok' => false, 'msg' => 'Bu variant artıq yoxdur', 'variants' => $pub], 404);
$p = sk_var_public_project((string)$v['project']);
if (!$p) cb_out(['ok' => false, 'msg' => 'Eskiz oxunmadı'], 500);
$s = $v['settings'] ? json_decode((string)$v['settings'], true) : null;
cb_out(['ok' => true, 'code' => $o['code'], 'musteri' => $o['musteri'], 'variants' => $pub, 'no' => (int)$v['no'], 'ad' => $v['ad'] !== '' ? (string)$v['ad'] : 'Variant ' . (int)$v['no'], 'at' => (string)$v['created_at'], 'project' => $p, 'settings' => sk_var_public_settings(is_array($s) ? $s : null)]);
