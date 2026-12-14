<?php
declare(strict_types=1);
/**
 * skaf_api.php - Şkaf Cızım tətbiqi üçün API (giriş: X-Skaf-Key başlığı = config.local.php-dəki SKAF_API_KEY).
 *   GET  ?a=ping                     -> bağlantı yoxlaması
 *   GET  ?a=orders&f=olcu|all&q=     -> sifariş siyahısı (ölçü vəziyyəti ilə)
 *   GET  ?a=order&id=                -> bir sifariş + tətbiqdəki layihə (varsa)
 *   POST ?a=save   (JSON)            -> {id, project?, summary?, qiymet?, olcu_status?, olcu_tarix?, by?}
 *   POST ?a=file   (multipart)       -> id, kind=shop|asm|offer, file=PDF
 *   GET  ?a=deal&id=                  -> qiymət, ödəniş, müqavilə, izləmə linki
 *   POST ?a=deal&id= (JSON)           -> {total, endirim, avans, method, eta} müqavilə hazırlanır | {do:'sign', ad, png} yerində imza
 *   GET  ?a=variants&id=             -> eskiz variantları + müştərinin baxış linki
 *   GET  ?a=variant&id=&no=          -> bir variantın eskizi (tətbiqdə açmaq üçün)
 *   POST ?a=variant (JSON)           -> {id, project, settings?, ad?} yeni variant | {id, do:'del'|'rename', no, ad?}
 */
require_once __DIR__ . '/inc/skaf_lib.php';

sk_cors();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

function sk_out(array $d, int $code = 200): void { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }

// açar bazaya qoşulmadan əvvəl yoxlanır
if (!sk_api_key_ok((string)($_SERVER['HTTP_X_SKAF_KEY'] ?? ''))) sk_out(['ok' => false, 'msg' => strlen(sk_cfg('SKAF_API_KEY')) < 16 ? 'Serverdə SKAF_API_KEY yazılmayıb (ən azı 16 simvol)' : 'Açar səhvdir'], 401);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/orders_lib.php';
if (!sk_ensure($conn)) sk_out(['ok' => false, 'msg' => 'Cədvəl yaradılmadı'], 500);

$a = (string)($_GET['a'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($a === 'ping') sk_out(['ok' => true, 'erp' => 'AXCA ERP', 'statuses' => array_map(fn($v) => $v[0], SK_STATUSES), 'time' => date('c')]);

if ($a === 'orders') {
    $f = ($_GET['f'] ?? 'olcu') === 'all' ? 'all' : 'olcu';
    sk_out(['ok' => true, 'orders' => sk_queue($conn, $f, mb_substr(trim((string)($_GET['q'] ?? '')), 0, 60))]);
}

if ($a === 'order') {
    $id = (int)($_GET['id'] ?? 0);
    $o = sk_order_row($conn, $id);
    if (!$o) sk_out(['ok' => false, 'msg' => 'Sifariş tapılmadı'], 404);
    $k = sk_get($conn, $id, true);
    $o['olcu_status'] = $k['olcu_status']; $o['olcu_title'] = sk_status_title($k['olcu_status']);
    $o['olcu_tarix'] = (string)($k['olcu_tarix'] ?? ''); $o['olcu_usta'] = (string)$k['olcu_usta']; $o['qeyd'] = (string)$k['qeyd'];
    $o['rev'] = (int)$k['rev']; $o['updated_at'] = (string)($k['updated_at'] ?? ''); $o['updated_by'] = (string)$k['updated_by'];
    $o['project'] = !empty($k['project']) ? json_decode((string)$k['project'], true) : null;
    $o['files'] = array_map(fn($f) => ['kind' => $f['novu'], 'at' => $f['created_at'], 'size' => (int)$f['olcu']], sk_files($conn, $id));
    sk_out(['ok' => true, 'order' => $o]);
}

if ($a === 'save' && $method === 'POST') {
    $raw = file_get_contents('php://input', false, null, 0, SK_MAX_PROJECT + 200000);
    $in = json_decode((string)$raw, true);
    if (!is_array($in)) sk_out(['ok' => false, 'msg' => 'JSON oxunmadı'], 400);
    $id = (int)($in['id'] ?? 0);
    if (!sk_order_row($conn, $id)) sk_out(['ok' => false, 'msg' => 'Sifariş tapılmadı'], 404);
    $f = [];
    if (isset($in['project'])) {
        if (!is_array($in['project'])) sk_out(['ok' => false, 'msg' => 'Layihə səhvdir'], 400);
        $pj = json_encode($in['project'], JSON_UNESCAPED_UNICODE);
        if ($pj === false || strlen($pj) > SK_MAX_PROJECT) sk_out(['ok' => false, 'msg' => 'Layihə çox böyükdür'], 413);
        $f['project'] = $pj;
    }
    if (isset($in['summary']) && is_array($in['summary'])) $f['summary'] = $in['summary'];
    if (array_key_exists('qiymet', $in)) $f['qiymet'] = $in['qiymet'] === null ? null : (float)$in['qiymet'];
    foreach (['olcu_status', 'olcu_tarix', 'olcu_usta', 'qeyd'] as $k) if (array_key_exists($k, $in)) $f[$k] = (string)$in[$k];
    $by = 'Şkaf Cızım' . (!empty($in['by']) ? ' · ' . mb_substr((string)$in['by'], 0, 40) : '');
    $rev = sk_set($conn, $id, $f, $by);
    $k = sk_get($conn, $id);
    sk_out(['ok' => true, 'rev' => $rev, 'olcu_status' => $k['olcu_status'], 'updated_at' => $k['updated_at']]);
}

if ($a === 'hesabat' && $method === 'POST') {
    $in = json_decode((string)file_get_contents('php://input', false, null, 0, 3000000), true);
    if (!is_array($in)) sk_out(['ok' => false, 'msg' => 'JSON oxunmadı'], 400);
    $id = (int)($in['id'] ?? 0);
    if (!sk_order_row($conn, $id)) sk_out(['ok' => false, 'msg' => 'Sifariş tapılmadı'], 404);
    $res = []; $any = false; $allOk = true;
    foreach (['laminant', 'mdf'] as $type) {
        $raw = $in['items'][$type] ?? null;
        if (!is_array($raw) || !$raw) continue;
        $any = true; $bd = (array)($in['board'][$type] ?? []);
        [$ok, $msg, $info] = sk_hes_submit($conn, $id, $type, $raw, (int)($bd[0] ?? 2800), (int)($bd[1] ?? 2070), mb_substr((string)($in['by'] ?? ''), 0, 40));
        $res[$type] = ['ok' => $ok, 'msg' => $msg] + $info; if (!$ok) $allOk = false;
    }
    if (!$any) sk_out(['ok' => false, 'msg' => 'Kəsiləcək parça yoxdur'], 400);
    sk_out(['ok' => true, 'all_ok' => $allOk, 'result' => $res]);
}

if ($a === 'deal') {
    $id = (int)($_GET['id'] ?? 0);
    if (!sk_order_row($conn, $id)) sk_out(['ok' => false, 'msg' => 'Sifariş tapılmadı'], 404);
    if ($method === 'POST') {
        $in = json_decode((string)file_get_contents('php://input', false, null, 0, 600000), true);
        if (!is_array($in)) sk_out(['ok' => false, 'msg' => 'JSON oxunmadı'], 400);
        $by = mb_substr((string)($in['by'] ?? 'Şkaf Cızım'), 0, 40);
        if (($in['do'] ?? '') === 'sign') { [$ok, $msg, $info] = sk_deal_sign($conn, $id, (string)($in['ad'] ?? ''), (string)($in['png'] ?? ''), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 160)); }
        else { [$ok, $msg, $info] = sk_deal_set($conn, $id, $in, $by); }
        sk_out(['ok' => $ok, 'msg' => $msg, 'deal' => $info], $ok ? 200 : 409);
    }
    sk_out(['ok' => true, 'deal' => sk_deal_info($conn, $id)]);
}

if ($a === 'file' && $method === 'POST') {
    $id = (int)($_POST['id'] ?? 0);
    if (!sk_order_row($conn, $id)) sk_out(['ok' => false, 'msg' => 'Sifariş tapılmadı'], 404);
    if (empty($_FILES['file'])) sk_out(['ok' => false, 'msg' => 'Fayl yoxdur (serverin yükləmə həddi aşılıb ola bilər)'], 400);
    [$ok, $msg, $fid] = sk_save_file($conn, $id, (string)($_POST['kind'] ?? ''), $_FILES['file']);
    sk_out(['ok' => $ok, 'msg' => $msg, 'file_id' => $fid], $ok ? 200 : 400);
}

if ($a === 'page' && $method === 'POST') {
    // yığım təlimatının bir səhifəsi (JPEG); dəst tam gələndə köhnəsini əvəz edir
    $id = (int)($_POST['id'] ?? 0);
    if (!sk_order_row($conn, $id)) sk_out(['ok' => false, 'msg' => 'Sifariş tapılmadı'], 404);
    if (empty($_FILES['file'])) sk_out(['ok' => false, 'msg' => 'Səhifə yoxdur (serverin yükləmə həddi aşılıb ola bilər)'], 400);
    [$ok, $msg, $full] = sk_save_page($conn, $id, (string)($_POST['dest'] ?? ''), (int)($_POST['no'] ?? 0), (int)($_POST['cem'] ?? 0), $_FILES['file']);
    sk_out(['ok' => $ok, 'msg' => $msg, 'full' => $full], $ok ? 200 : 400);
}

// eskiz variantları: siyahı / saxla / aç / ad dəyiş / sil
if ($a === 'variants') {
    $id = (int)($_GET['id'] ?? 0); $o = sk_order_row($conn, $id);
    if (!$o) sk_out(['ok' => false, 'msg' => 'Sifariş tapılmadı'], 404);
    sk_out(['ok' => true, 'variants' => sk_var_list($conn, $id), 'link' => sk_view_url($id, $o['code']), 'token' => sk_view_token($id, $o['code'])]);
}
if ($a === 'variant' && $method === 'GET') {
    $id = (int)($_GET['id'] ?? 0); $no = (int)($_GET['no'] ?? 0);
    if (!sk_order_row($conn, $id)) sk_out(['ok' => false, 'msg' => 'Sifariş tapılmadı'], 404);
    $v = sk_var_get($conn, $id, $no); if (!$v) sk_out(['ok' => false, 'msg' => 'Variant tapılmadı'], 404);
    sk_out(['ok' => true, 'no' => (int)$v['no'], 'ad' => (string)$v['ad'], 'at' => (string)$v['created_at'], 'project' => json_decode((string)$v['project'], true)]);
}
if ($a === 'variant' && $method === 'POST') {
    $raw = file_get_contents('php://input', false, null, 0, 2 * SK_MAX_PROJECT + 200000);
    $in = json_decode((string)$raw, true);
    if (!is_array($in)) sk_out(['ok' => false, 'msg' => 'JSON oxunmadı'], 400);
    $id = (int)($in['id'] ?? 0); $o = sk_order_row($conn, $id);
    if (!$o) sk_out(['ok' => false, 'msg' => 'Sifariş tapılmadı'], 404);
    $do = (string)($in['do'] ?? 'add'); $no = (int)($in['no'] ?? 0);
    if ($do === 'del') { sk_var_del($conn, $id, $no); sk_out(['ok' => true, 'variants' => sk_var_list($conn, $id)]); }
    if ($do === 'rename') { sk_var_rename($conn, $id, $no, (string)($in['ad'] ?? '')); sk_out(['ok' => true, 'variants' => sk_var_list($conn, $id)]); }
    if (!isset($in['project']) || !is_array($in['project'])) sk_out(['ok' => false, 'msg' => 'Eskiz yoxdur'], 400);
    $pj = json_encode($in['project'], JSON_UNESCAPED_UNICODE);
    $sj = isset($in['settings']) && is_array($in['settings']) ? json_encode($in['settings'], JSON_UNESCAPED_UNICODE) : null;
    if ($pj === false) sk_out(['ok' => false, 'msg' => 'Eskiz səhvdir'], 400);
    [$ok, $msg, $vno] = sk_var_add($conn, $id, $pj, $sj ?: null, (string)($in['ad'] ?? ''), 'Şkaf Cızım' . (!empty($in['by']) ? ' · ' . mb_substr((string)$in['by'], 0, 40) : ''));
    if (!$ok) sk_out(['ok' => false, 'msg' => $msg], 400);
    sk_out(['ok' => true, 'msg' => $msg, 'no' => $vno, 'variants' => sk_var_list($conn, $id), 'link' => sk_view_url($id, $o['code'], $vno)]);
}

sk_out(['ok' => false, 'msg' => 'Naməlum əməliyyat'], 400);
