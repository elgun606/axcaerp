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
 *   GET  ?a=webcats                  -> axca.az üçün: ana səhifədə gizlədilən kateqoriyalar {gizli: [id...]}
 *   GET  ?a=websecim                 -> axca.az üçün: dizayn səhifəsində hər şablonun göstərilən/gizlədilən seçimləri {şablon: {off, on}}
 *   GET  ?a=webrenders               -> axca.az üçün: saytda göstərilən AI render şəkilləri {şablon: yol}
 *   POST ?a=webrender (JSON)         -> {k, v?: bagli|aciq|c:<rəng>, open?, quality?, istek?, aktiv?} şablonun AI renderi (OpenAI), istəsə dərhal saytda
 *   GET  ?a=webcfg                   -> axca.az saytı üçün: tətbiqin qiymət ayarları (bulud «settings»)
 *   POST ?a=weborder (JSON)          -> axca.az saytından sifariş: {musteri, telefon, unvan?, qeyd?, title, qiymet, pay: nagd|kart, project} + Telegram
 *   POST ?a=webpay (JSON)            -> axca.az kart ödənişi təsdiqləndi: {id, amount, txn} ödəniş yazılır + Telegram
 *   POST ?a=webtrack (JSON)         -> axca.az «Sifarişlərim»: {items:[{i,k}]} və ya {kod, tel} sifarişlərin gedişatı, ödənişi (ad/telefon/ünvansız)
 *   GET  ?a=webauth                  -> axca.az girişi: {wa: true|false} WhatsApp kodu göndərmək mümkündür
 *   POST ?a=webotp (JSON)           -> axca.az girişi: {tel: 994..., kod: 6 rəqəm} WhatsApp şablonu ilə göndərilir
 *   GET  ?a=stat&ids=1,2             -> bağlı sifarişlərin indiki statusu, müştərisi, müqaviləsi (yalnız oxuyur)
 *   GET  ?a=cats                     -> sifariş kateqoriyaları (yeni sifariş üçün)
 *   POST ?a=create (JSON)            -> {musteri, telefon, unvan?, title?, qiymet?, kat?:[id], project?} ERP-də olmayan layihədən yeni sifariş
 *   GET  ?a=aiinfo                   -> serverdə hansı AI açarları var (claude/openai/stability: true|false)
 *   POST ?a=airender (JSON)          -> {prov: openai|stability, image: base64 JPEG, prompt, model?, strength?} foto-real şəkil (açar serverdə: OPENAI_API_KEY / STABILITY_API_KEY)
 *   GET  ?a=cloud&since=             -> layihələr serverdə: bu andan (seq) sonra dəyişən sənədlər (0 — hamısı)
 *   POST ?a=cloud (JSON)             -> {docs:[{id:'settings'|'p_<id>', updated, deleted?, data?}], dev?} yalnız daha yeni olanlar yazılır
 *   GET  ?a=stok                     -> detal və qalıq anbarı (detal_anbar): hamısı + son 120 gündə istifadə olunanlar
 *   POST ?a=stok (JSON)              -> {items:[{id:'Q-0012', kind, matName, mat, t, L, W, qty?, src, pid, pos, used?, del?, upd}]} daha yeni «upd» yazılır
 *   POST ?a=aiprompt (JSON)          -> {image: base64 JPEG, ctx, extra?, prov?} Claude 3D şəklə baxıb AI render üçün prompt yazır (açar serverdə: AI_API_KEY)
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

/** Layihədən yeni sifariş (tətbiq və ya axca.az saytı). Qaytarır: ['ok'=>true,id,code,rev] və ya ['ok'=>false,msg,http]. */
function sk_fail(string $msg, int $http): array { return ['ok' => false, 'msg' => $msg, 'http' => $http]; }
function sk_create_order(mysqli $conn, array $in, array $src): array {
    $musteri = mb_substr(trim((string)($in['musteri'] ?? '')), 0, 120);
    $telefon = mb_substr(trim((string)($in['telefon'] ?? '')), 0, 40);
    $unvan = mb_substr(trim((string)($in['unvan'] ?? '')), 0, 250);
    $title = mb_substr(trim((string)($in['title'] ?? '')), 0, 200) ?: 'Mebel (Şkaf Cızım eskizi)';
    $qiymet = max(0, round((float)($in['qiymet'] ?? 0), 2));
    if ($musteri === '') return sk_fail('Müştərinin adını yazın', 400);
    if (strlen(preg_replace('/\D/', '', $telefon)) < 7) return sk_fail('Müştərinin telefonunu yazın', 400);
    $pj = null;
    if (isset($in['project'])) {
        if (!is_array($in['project'])) return sk_fail('Layihə səhvdir', 400);
        $pj = json_encode($in['project'], JSON_UNESCAPED_UNICODE);
        if ($pj === false || strlen($pj) > SK_MAX_PROJECT) return sk_fail('Layihə çox böyükdür', 413);
    }
    require_once __DIR__ . '/inc/cat_lib.php';
    $valid = array_map(fn($c) => (int)$c['id'], cat_all($conn));
    $ids = [];
    foreach ((array)($in['kat'] ?? []) as $k) { $k = (int)$k; if ($k > 0 && in_array($k, $valid, true) && !in_array($k, $ids, true)) $ids[] = $k; }
    $katStr = implode(',', $ids); $scopes = $ids ? cat_scopes_for($conn, $ids) : [];
    $code = o_gen_code($conn, $telefon); $tarix = date('Y-m-d'); $qty = 1; $status = 0; $avans = 0.0; $zero = 0.0; $emp = '';
    $aciqlama = $src['aciqlama'];
    // yalnız bazada olan sütunlar (köhnə quraşdırmalarda bəziləri olmaya bilər)
    $vals = ['sifaris_id' => ['s', $code], 'musteri_adi' => ['s', $musteri], 'telefon' => ['s', $telefon], 'unvan' => ['s', $unvan], 'tarix' => ['s', $tarix],
             'custom_product_name' => ['s', $title], 'kateqoriya_id' => ['s', $katStr], 'miqdar' => ['i', $qty], 'qiymet' => ['d', $qiymet], 'satis' => ['d', $avans],
             'aciqlama' => ['s', $aciqlama], 'status' => ['i', $status], 'order_type' => ['s', 'custom'], 'en' => ['d', $zero], 'derinlik' => ['d', $zero], 'hundurluk' => ['d', $zero],
             'metal_rengi' => ['s', $emp], 'laminant_rengi' => ['s', $emp]];
    $vals = array_filter($vals, fn($k) => d_col($conn, 'sifarisler', $k), ARRAY_FILTER_USE_KEY);
    if (!isset($vals['musteri_adi'], $vals['telefon'])) return sk_fail('ERP-də sifariş cədvəli tanınmadı', 500);
    $st = $conn->prepare('INSERT INTO sifarisler (' . implode(', ', array_keys($vals)) . ') VALUES (' . implode(',', array_fill(0, count($vals), '?')) . ')');
    if (!$st) return sk_fail('Sifariş yaradılmadı', 500);
    $bv = array_map(fn($v) => $v[1], array_values($vals));
    $st->bind_param(implode('', array_map(fn($v) => $v[0], $vals)), ...$bv);
    if (!$st->execute()) return sk_fail('Sifariş yaradılmadı', 500);
    $id = (int)$st->insert_id; $st->close();
    foreach ([fn() => wf_init_order_statuses($conn, $id, $scopes),
              function () use ($conn, $id, $scopes) { require_once __DIR__ . '/inc/status_lib.php'; ss_init_order($conn, $id, $scopes); },
              function () use ($conn, $id) { require_once __DIR__ . '/inc/kenar_lib.php'; kn_ensure_bolme($conn); kn_link_order($conn, $id); },
              function () use ($conn, $id, $ids) { require_once __DIR__ . '/inc/tasks_lib.php'; tk_create_for_order($conn, $id, $ids, []); },
              function () use ($conn, $id, $src) { require_once __DIR__ . '/inc/muqavile_lib.php'; mq_create($conn, $id, $src['who']); }] as $step) {
        try { $step(); } catch (Throwable $e) { /* əsas sifariş yaradılıb — köməkçi addım sonra ERP-də düzəldilə bilər */ }
    }
    if (d_table($conn, 'admin_notifications')) {
        $nt = $conn->prepare("INSERT INTO admin_notifications (type, title, body, link, to_user_id) VALUES ('order_new', ?, ?, ?, 0)");
        if ($nt) { $ttl = 'Yeni sifariş (' . $src['who'] . '): ' . $code; $body = "Müştəri: $musteri\nTelefon: $telefon\nAd: $title"; $lnk = 'sifaris_bax.php?id=' . $id; $nt->bind_param('sss', $ttl, $body, $lnk); $nt->execute(); $nt->close(); }
    }
    $f = ['olcu_status' => 'hazir', 'olcu_tarix' => date('Y-m-d H:i:s')];
    if ($pj !== null) $f['project'] = $pj;
    if ($qiymet > 0) $f['qiymet'] = $qiymet;
    $rev = sk_set($conn, $id, $f, $src['by']);
    return ['ok' => true, 'id' => $id, 'code' => $code, 'rev' => $rev, 'title' => $title, 'musteri' => $musteri, 'telefon' => $telefon, 'unvan' => $unvan, 'qiymet' => $qiymet];
}

$a = (string)($_GET['a'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($a === 'ping') sk_out(['ok' => true, 'erp' => 'AXCA ERP', 'statuses' => array_map(fn($v) => $v[0], SK_STATUSES), 'time' => date('c')]);

if ($a === 'orders') {
    $f = ($_GET['f'] ?? 'olcu') === 'all' ? 'all' : 'olcu';
    sk_out(['ok' => true, 'orders' => sk_queue($conn, $f, mb_substr(trim((string)($_GET['q'] ?? '')), 0, 60))]);
}

if ($a === 'stat') {   // bağlı sifarişlərin indiki halı (yalnız oxuyur): status, müştəri, müqavilə — tətbiqin «Layihələr» siyahısı üçün
    $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_GET['ids'] ?? ''))), fn($v) => $v > 0))), 0, 400);
    $out = [];
    if ($ids) {
        $in = implode(',', $ids); $mq = [];
        if (d_table($conn, 'sifaris_muqavile')) foreach (d_rows($conn, "SELECT sifaris_id, status FROM sifaris_muqavile WHERE sifaris_id IN ($in) ORDER BY id") as $m) if (($mq[(int)$m['sifaris_id']] ?? '') !== 'imzalandi') $mq[(int)$m['sifaris_id']] = (string)$m['status'];
        foreach (d_rows($conn, "SELECT s.*, k.olcu_status AS k_st, k.rev AS k_rev FROM sifarisler s LEFT JOIN skaf_olcu k ON k.sifaris_id=s.id WHERE s.id IN ($in)") as $r) {
            if (!empty($r['deleted_at'])) { $out[] = ['id' => (int)$r['id'], 'silinib' => true]; continue; }
            $p = sk_order_pub($conn, $r);
            $out[] = ['id' => $p['id'], 'code' => $p['code'], 'musteri' => $p['musteri'], 'telefon' => $p['telefon'], 'unvan' => $p['unvan'], 'mehsul' => $p['mehsul'], 'status' => $p['status'],
                'slug' => strtolower((string)($r['status_slug'] ?? '')), 'olcu_status' => (string)($r['k_st'] ?? ''), 'rev' => (int)($r['k_rev'] ?? 0), 'muqavile' => $mq[(int)$r['id']] ?? ''];
        }
    }
    sk_out(['ok' => true, 'orders' => $out]);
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
if ($a === 'cats') {
    require_once __DIR__ . '/inc/cat_lib.php';
    $L = array_values(array_filter(cat_all($conn, true), fn($c) => !isset($c['aktiv']) || (int)$c['aktiv'] === 1));
    sk_out(['ok' => true, 'cats' => array_map(fn($c) => ['id' => (int)$c['id'], 'ad' => (string)$c['ad']], $L)]);
}

// tətbiqdə ERP-siz çəkilmiş layihə: ERP-də «xüsusi istehsal» sifarişi açılır, eskiz ona yazılır (sifaris_yeni.php ilə eyni başlanğıc)
if ($a === 'create' && $method === 'POST') {
    $raw = file_get_contents('php://input', false, null, 0, SK_MAX_PROJECT + 200000);
    $in = json_decode((string)$raw, true);
    if (!is_array($in)) sk_out(['ok' => false, 'msg' => 'JSON oxunmadı'], 400);
    $r = sk_create_order($conn, $in, ['aciqlama' => 'Şkaf Cızım tətbiqindən (ölçü və eskiz tətbiqdə çəkilib)', 'who' => 'Şkaf Cızım', 'by' => 'Şkaf Cızım · tətbiqdən yeni sifariş']);
    if (!$r['ok']) sk_out(['ok' => false, 'msg' => $r['msg']], $r['http']);
    sk_out(['ok' => true, 'id' => $r['id'], 'code' => $r['code'], 'rev' => $r['rev']]);
}

require_once __DIR__ . '/inc/web_lib.php';
if ($a === 'webcfg') sk_out(web_cfg($conn));
if ($a === 'weborder' && $method === 'POST') { $r = web_order($conn, (string)file_get_contents('php://input', false, null, 0, SK_MAX_PROJECT + 200000)); sk_out($r, $r['ok'] ? 200 : ($r['http'] ?? 400)); }
// saytda «Ən çox istifadə olunan lövhələr»: son 12 ayın sifarişlərində gövdə / qapı rənglərinin sayı (lövhə id => sifariş sayı)
if ($a === 'webpop') {
    $pop = [];
    if (d_table($conn, 'skaf_olcu') && d_table($conn, 'sifarisler')) {
        $del = d_col($conn, 'sifarisler', 'deleted_at') ? ' AND s.deleted_at IS NULL' : '';
        $res = $conn->query("SELECT o.project FROM skaf_olcu o JOIN sifarisler s ON s.id = o.sifaris_id WHERE o.project IS NOT NULL AND s.tarix >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH)$del");
        while ($res && ($r = $res->fetch_row())) {
            $p = json_decode((string)$r[0], true); if (!is_array($p) || !is_array($p['cabinets'] ?? null)) continue;
            $seen = [];
            foreach ($p['cabinets'] as $c) foreach (['body', 'facade'] as $f) { $id = is_array($c) ? (string)($c[$f] ?? '') : ''; if ($id !== '' && preg_match('/^[\w.-]{1,80}$/', $id)) $seen[$id] = 1; }
            foreach ($seen as $id => $_) $pop[$id] = ($pop[$id] ?? 0) + 1;   // bir sifariş — bir səs
        }
    }
    arsort($pop); sk_out(['ok' => true, 'pop' => (object)array_slice($pop, 0, 60, true)]);
}
if ($a === 'webcats') { require_once __DIR__ . '/inc/sayt_ayar_lib.php'; sk_out(['ok' => true, 'gizli' => sa_hidden_cats($conn)]); }
if ($a === 'websecim') { require_once __DIR__ . '/inc/sayt_ayar_lib.php'; sk_out(['ok' => true, 'secim' => (object)(array)sa_get($conn, 'secim', [])]); }
if ($a === 'webrenders') { require_once __DIR__ . '/inc/sayt_render_lib.php'; sk_out(['ok' => true, 'renders' => sr_active($conn)]); }
// avtomatik render (GitHub «Sayt renderləri» işi): {k, open?, quality?: high|medium, istek?, aktiv?: saytda dərhal göstər}
if ($a === 'webrender' && $method === 'POST') {
    require_once __DIR__ . '/inc/sayt_render_lib.php';
    @set_time_limit(300);
    $in = json_decode((string)file_get_contents('php://input', false, null, 0, 20000), true);
    $k = preg_replace('/[^A-Za-z0-9_]/', '', (string)(is_array($in) ? ($in['k'] ?? '') : ''));
    if ($k === '') sk_out(['ok' => false, 'msg' => 'Şablon (k) yoxdur'], 400);
    $r = sr_render($conn, $k, isset($in['v']) ? (string)$in['v'] : !empty($in['open']), mb_substr(trim((string)($in['istek'] ?? '')), 0, 400), ($in['quality'] ?? 'high') === 'medium' ? 'medium' : 'high', '', 'Sayt (avtomatik)');
    if (!empty($r['ok']) && !empty($in['aktiv'])) { $r['aktiv'] = sr_set($conn, (int)$r['id'], 'aktiv'); $ch = curl_init(sr_site() . '/api/renders.php?yenile=1'); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4]); curl_exec($ch); curl_close($ch); }   // sayt keşi dərhal yenilənsin
    sk_out($r, !empty($r['ok']) ? 200 : 502);
}
if ($a === 'webtrack' && $method === 'POST') { require_once __DIR__ . '/inc/izle_lib.php'; $r = web_track($conn, (string)file_get_contents('php://input', false, null, 0, 20000)); $h = (int)($r['http'] ?? 200); unset($r['http']); sk_out($r, $h); }
if ($a === 'webauth') { require_once __DIR__ . '/inc/izle_lib.php'; sk_out(['ok' => true, 'wa' => web_otp_ready($conn)]); }
if ($a === 'webotp' && $method === 'POST') { require_once __DIR__ . '/inc/izle_lib.php'; $r = web_otp($conn, (string)file_get_contents('php://input', false, null, 0, 2000)); $h = (int)($r['http'] ?? 200); unset($r['http']); sk_out($r, $h); }
if ($a === 'webpay' && $method === 'POST') { $r = web_pay($conn, (string)file_get_contents('php://input', false, null, 0, 20000)); sk_out($r, $r['ok'] ? 200 : ($r['http'] ?? 400)); }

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

if ($a === 'aiinfo') { require_once __DIR__ . '/inc/ai_render_lib.php'; sk_out(ar_info()); }

if ($a === 'airender' && $method === 'POST') {
    require_once __DIR__ . '/inc/ai_render_lib.php';
    $in = json_decode((string)file_get_contents('php://input', false, null, 0, 14000000), true);
    if (!is_array($in)) sk_out(['ok' => false, 'msg' => 'JSON oxunmadı (şəkil çox böyük ola bilər)'], 400);
    $r = ar_image((string)($in['prov'] ?? 'openai'), (string)($in['image'] ?? ''), (string)($in['prompt'] ?? ''), (string)($in['model'] ?? ''), (float)($in['strength'] ?? 0.7));
    sk_out($r, $r['ok'] ? 200 : 502);
}

if ($a === 'aiprompt' && $method === 'POST') {
    require_once __DIR__ . '/inc/ai_render_lib.php';
    $in = json_decode((string)file_get_contents('php://input', false, null, 0, 6000000), true);
    if (!is_array($in)) sk_out(['ok' => false, 'msg' => 'JSON oxunmadı'], 400);
    $r = ar_prompt((string)($in['image'] ?? ''), (string)($in['ctx'] ?? ''), (string)($in['extra'] ?? ''), (string)($in['prov'] ?? ''));
    sk_out($r, $r['ok'] ? 200 : 502);
}

// layihələr serverdə (bütün cihazlar eyni layihələri görür)
if ($a === 'cloud') {
    require_once __DIR__ . '/inc/skaf_cloud_lib.php';
    if ($method === 'POST') {
        $raw = file_get_contents('php://input', false, null, 0, SKC_MAX_DOC * 3);
        $in = json_decode((string)$raw, true);
        if (!is_array($in) || !isset($in['docs']) || !is_array($in['docs'])) sk_out(['ok' => false, 'msg' => 'JSON oxunmadı'], 400);
        if (count($in['docs']) > 50) sk_out(['ok' => false, 'msg' => 'Bir dəfəyə çox sənəd'], 413);
        [$ok, $old, $bad] = skc_put($conn, $in['docs'], (string)($in['dev'] ?? ''));
        sk_out(['ok' => true, 'saved' => $ok, 'older' => $old, 'bad' => $bad, 'seq' => skc_seq()]);
    }
    $since = max(0, (int)($_GET['since'] ?? 0));
    $now = skc_seq();
    sk_out(['ok' => true, 'docs' => skc_list($conn, $since), 'seq' => $now]);
}

if ($a === 'stok') {
    require_once __DIR__ . '/inc/detal_lib.php';
    $res = null;
    if ($method === 'POST') {
        $in = json_decode((string)file_get_contents('php://input', false, null, 0, 2000000), true);
        if (!is_array($in) || !isset($in['items']) || !is_array($in['items'])) sk_out(['ok' => false, 'msg' => 'JSON oxunmadı'], 400);
        if (count($in['items']) > 2000) sk_out(['ok' => false, 'msg' => 'Bir dəfəyə çox sətir'], 413);
        $res = da_api_put($conn, $in['items']);
    }
    sk_out(['ok' => true, 'items' => da_api_all($conn), 'saved' => $res ? $res[0] : 0, 'skipped' => $res ? $res[1] : 0]);
}

sk_out(['ok' => false, 'msg' => 'Naməlum əməliyyat'], 400);
