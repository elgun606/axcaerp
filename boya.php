<?php
/**
 * boya.php - Boyaxana mərhələ ekranı (cilalama, astar/ön boya, son cila, son boya; metal cila/boya).
 * Hər mərhələ öz adı, nömrəsi və rəngi ilə görünür ki, bir-biri ilə qarışmasın. Üstdə bütün mərhələlərin
 * xətti var, cari mərhələ seçilib. İş "Mərhələ bitdi" ilə növbəti mərhələyə keçir; boya/cila nöqsanlıdırsa
 * "Əvvəlki mərhələyə qaytar" işi geri göndərir.
 * Giriş: boya.php?t=<tapşırıq>&s=<masa>&k=<token> (monitor) və ya daxil olmuş istifadəçi: boya.php?t=<tapşırıq>
 */
require_once __DIR__ . '/inc/auth_guard.php';
axca_guard_session();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/tasks_lib.php';

$tid = (int)($_GET['t'] ?? ($_POST['t'] ?? 0));
$sid = (int)($_GET['s'] ?? ($_POST['s'] ?? 0)); $key = (string)($_GET['k'] ?? ($_POST['k'] ?? ''));
function by_die(string $m, bool $json = false): void {
    http_response_code(403);
    if ($json) { header('Content-Type: application/json; charset=utf-8'); echo json_encode(['ok' => false, 'msg' => $m], JSON_UNESCAPED_UNICODE); exit; }
    echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><body style="font-family:system-ui;background:#0f172a;color:#e2e8f0;display:grid;place-items:center;height:100vh;margin:0"><div style="text-align:center;max-width:520px;padding:20px"><h2>' . axca_h($m) . '</h2></div>'; exit;
}
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

tk_ensure($conn);
$task = d_one($conn, "SELECT t.*, s.sifaris_id AS kod, s.musteri_adi, s.aciqlama, s.en, s.derinlik, s.hundurluk,
        COALESCE(NULLIF(s.custom_product_name,''), '') AS pname FROM sifaris_tapshiriq t JOIN sifarisler s ON s.id=t.sifaris_id WHERE t.id=$tid");
if (!$task) by_die('Tapşırıq tapılmadı.', $isPost);
$stg = st_paint_stage((string)$task['nov']);
if (!$stg) by_die('Bu tapşırıq üçün boyaxana ekranı yoxdur.', $isPost);

$actor = 0; $back = 'tapshiriqlar.php'; $kiosk = false;
if ($key !== '') {
    $st = st_all($conn)[$sid] ?? null;
    if (!$st || !(int)$st['aktiv'] || !hash_equals((string)$st['token'], $key) || (int)$task['stansiya_id'] !== $sid) by_die('Bu link etibarsızdır.', $isPost);
    $kiosk = true; $back = 'stansiya.php?s=' . $sid . '&k=' . urlencode($key);
    $pin = !empty($_SESSION['st_pin'][$sid]) && time() - (int)$_SESSION['st_pin'][$sid]['t'] < 36000 ? (int)$_SESSION['st_pin'][$sid]['u'] : 0;
    $actor = $pin > 0 ? $pin : st_current($conn, $sid)['uid'];
    if ($actor <= 0) by_die('Masada usta yoxdur. Monitorda PIN ilə daxil olun.', $isPost);
} else {
    axca_require_login($isPost ? 'json' : 'redirect');
    $actor = (int)$_SESSION['user_id'];
    $isStaff = in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true);
    if (!tk_can_act($conn, $task, $actor, $isStaff)) by_die('Bu tapşırıq sizə aid deyil.', $isPost);
}
$oid = (int)$task['sifaris_id'];

/** Köhnə sifariş statusunu yaz (yalnız MDF zənciri; status cədvəldə varsa id-si ilə). */
function by_old_status(mysqli $c, int $oid, string $slug): void {
    if ($slug === '' || !d_col($c, 'sifarisler', 'status_slug')) return;
    $row = d_table($c, 'order_statuses') ? d_one($c, "SELECT id FROM order_statuses WHERE slug='" . $c->real_escape_string($slug) . "' LIMIT 1") : [];
    $set = "status_slug='" . $c->real_escape_string($slug) . "'";
    if ($row && d_col($c, 'sifarisler', 'status_id')) $set .= ', status_id=' . (int)$row['id'];
    if (d_col($c, 'sifarisler', 'status_updated_at')) $set .= ', status_updated_at=NOW()';
    $c->query("UPDATE sifarisler SET $set WHERE id=$oid");
}

/** Metal: köhnə detal statusları (is_emri_detallar) */
function by_metal_details(mysqli $c, int $oid, string $key): void {
    $map = ['metal_on_cila' => ['metal_on_cilalama_status', 'tamamlandi_metal_on_cilalama'], 'metal_son_cila' => ['metal_son_cila_status', 'tamamlandi_metal_son_cila'], 'metal_boya' => ['metal_boya_status', 'tamamlandi_metal_boya']];
    if (!isset($map[$key]) || !d_table($c, 'is_emri_detallar') || !d_col($c, 'is_emri_detallar', $map[$key][0])) return;
    [$col, $val] = $map[$key];
    $c->query("UPDATE is_emri_detallar SET `$col`='" . $c->real_escape_string($val) . "'" . (d_col($c, 'is_emri_detallar', 'tamamlama_tarixi') ? ', tamamlama_tarixi=NOW()' : '') . " WHERE sifaris_id=$oid");
}

if ($isPost) {
    header('Content-Type: application/json; charset=utf-8');
    $out = ['ok' => false, 'msg' => ''];
    $act = (string)($_POST['act'] ?? 'finish');
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $out['msg'] = 'Sessiya yenilənib, səhifəni yeniləyin.';
    elseif (!in_array($task['status'], ['aktiv', 'icrada'], true)) $out['msg'] = 'Tapşırıq artıq bitib və ya hələ aktiv deyil.';
    elseif ($act === 'back') {
        // əvvəlki mərhələyə qaytar: eyni zəncirdə əvvəlki addım yenidən aktiv, bu addım gözləyir
        $prev = d_one($conn, 'SELECT * FROM sifaris_tapshiriq WHERE sifaris_id=' . $oid . ' AND kateqoriya_id=' . (int)$task['kateqoriya_id'] . ' AND son=0 AND id<>' . $tid . ' AND (sira<' . (int)$task['sira'] . ' OR (sira=' . (int)$task['sira'] . ' AND id<' . $tid . ")) ORDER BY sira DESC, id DESC LIMIT 1");
        if (!$prev) $out['msg'] = 'Geri qaytarmaq üçün əvvəlki mərhələ yoxdur.';
        else {
            $conn->query('UPDATE sifaris_tapshiriq SET status=\'aktiv\', bitme=NULL, baslama=NULL, icraci=NULL, bitirdi_user=NULL WHERE id=' . (int)$prev['id']);
            $conn->query("UPDATE sifaris_tapshiriq SET status='gozleyir', baslama=NULL, icraci=NULL WHERE id=$tid");
            $ps = st_paint_stage((string)$prev['nov']);
            if ($stg['mat'] === 'mdf' && $stg['prev_old'] !== '') by_old_status($conn, $oid, $stg['prev_old']);
            $why = mb_substr(trim((string)($_POST['why'] ?? '')), 0, 200);
            tk_notify($conn, (string)$prev['usta_ids'], 'İş geri qaytarıldı: ' . $prev['ad'], 'Sifariş ' . $task['kod'] . ' ' . $task['ad'] . ' mərhələsindən geri qaytarıldı.' . ($why !== '' ? ' Səbəb: ' . $why : ''), (string)$prev['rollar'], (int)$prev['stansiya_id']);
            $_SESSION[$kiosk ? 'st_flash' : 'tk_flash'] = [true, 'İş geri qaytarıldı: ' . ($ps['label'] ?? $prev['ad'])];
            $out = ['ok' => true, 'msg' => 'Geri qaytarıldı', 'next' => $back];
        }
    } else {
        if ($task['status'] === 'aktiv') tk_action($conn, $tid, 'start', $actor, true);
        if ($stg['mat'] === 'mdf') by_old_status($conn, $oid, $stg['next_old']); else by_metal_details($conn, $oid, $stg['key']);
        [$ok2, $m2] = tk_action($conn, $tid, 'finish', $actor, true);
        $_SESSION[$kiosk ? 'st_flash' : 'tk_flash'] = [$ok2, $stg['label'] . ' bitdi. ' . ($ok2 ? 'Növbəti addım açıldı.' : $m2)];
        $out = ['ok' => $ok2, 'msg' => $m2, 'next' => $back];
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE); exit;
}

/* ---------- məlumatlar ---------- */
$o = d_one($conn, "SELECT * FROM sifarisler WHERE id=$oid") ?: [];
$colors = [];
foreach (['mdf_rengi' => 'MDF rəngi', 'metal_rengi' => 'Metal rəngi', 'laminant_rengi' => 'Laminant'] as $c => $lb) if (trim((string)($o[$c] ?? '')) !== '' && ($stg['mat'] === 'mdf' ? $c !== 'metal_rengi' : $c !== 'mdf_rengi')) $colors[] = [$lb, trim((string)$o[$c])];

$parts = [];
if ($stg['mat'] === 'mdf' && d_table($conn, 'mdf_kesim_baslik') && d_table($conn, 'mdf_kesim_detallar')) {
    foreach (d_rows($conn, "SELECT d.id, d.mdf_novu AS material, d.en_mm, d.uzun_mm, d.miqdar, d.qeyd FROM mdf_kesim_detallar d JOIN mdf_kesim_baslik b ON b.id=d.baslik_id WHERE b.sifaris_id=$oid ORDER BY d.baslik_id, d.id") as $i => $r)
        $parts[] = ['id' => 'm' . $r['id'], 'n' => $i + 1, 'name' => trim((string)$r['qeyd']), 'mat' => (string)$r['material'], 'size' => (int)$r['en_mm'] . ' × ' . (int)$r['uzun_mm'] . ' mm', 'mq' => max(1, (int)$r['miqdar'])];
}
if ($stg['mat'] === 'metal' && d_table($conn, 'is_emri_detallar')) {
    $nm = d_table($conn, 'materiallar') && d_col($conn, 'is_emri_detallar', 'material_id') ? 'm.ad' : "''";
    $jn = d_table($conn, 'materiallar') && d_col($conn, 'is_emri_detallar', 'material_id') ? 'LEFT JOIN materiallar m ON m.id=d.material_id' : '';
    $len = d_pick($conn, 'is_emri_detallar', ['uzunluq', 'uzun_mm']); $qt = d_pick($conn, 'is_emri_detallar', ['adet', 'say', 'miqdar']);
    foreach (d_rows($conn, "SELECT d.id, $nm AS ad, " . ($len ? "d.`$len`" : '0') . ' AS uz, ' . ($qt ? "d.`$qt`" : '1') . " AS q FROM is_emri_detallar d $jn WHERE d.sifaris_id=$oid ORDER BY d.id") as $i => $r)
        $parts[] = ['id' => 'x' . $r['id'], 'n' => $i + 1, 'name' => (string)$r['ad'], 'mat' => '', 'size' => ((float)$r['uz'] > 0 ? rtrim(rtrim(number_format((float)$r['uz'], 1, '.', ''), '0'), '.') . ' mm' : ''), 'mq' => max(1, (int)$r['q'])];
}
$repNotes = [];
if (d_table($conn, 'hesabatlar') && d_table($conn, 'hesabat_bolmeleri')) foreach (d_rows($conn, "SELECT h.qeyd, b.ad FROM hesabatlar h JOIN hesabat_bolmeleri b ON b.id=h.bolme_id WHERE h.sifaris_id=$oid AND TRIM(COALESCE(h.qeyd,''))<>'' ORDER BY h.id") as $r) $repNotes[] = ['ad' => (string)$r['ad'], 'q' => trim((string)$r['qeyd'])];
$imgs = [];
if (d_table($conn, 'sifaris_sekiller')) foreach (d_rows($conn, "SELECT sekil FROM sifaris_sekiller WHERE sifaris_id=$oid ORDER BY id ASC LIMIT 40") as $r) if (!empty($r['sekil'])) $imgs[] = 'uploads/orders/' . rawurlencode($r['sekil']);
foreach (['eskiz', 'eskiz_sekil', 'dizayn_eskiz', 'plan_sekil'] as $c) if (!empty($o[$c]) && is_string($o[$c])) array_unshift($imgs, 'uploads/orders/' . rawurlencode($o[$c]));
$imgs = array_values(array_unique($imgs));
$specs = []; foreach (['en' => 'En', 'derinlik' => 'Dər.', 'hundurluk' => 'Hünd.'] as $k => $l) if ((float)($task[$k] ?? 0) > 0) $specs[] = $l . ' ' . rtrim(rtrim(number_format((float)$task[$k], 1, '.', ''), '0'), '.');
$readonly = !in_array($task['status'], ['aktiv', 'icrada'], true);
$hasPrev = (bool)d_one($conn, 'SELECT id FROM sifaris_tapshiriq WHERE sifaris_id=' . $oid . ' AND kateqoriya_id=' . (int)$task['kateqoriya_id'] . ' AND son=0 AND id<>' . $tid . ' AND (sira<' . (int)$task['sira'] . ' OR (sira=' . (int)$task['sira'] . ' AND id<' . $tid . ')) LIMIT 1');
$C = $stg['color'];
$finLabel = $stg['kind'] === 'cila' ? 'Cila bitdi' : ($stg['no'] === 2 && $stg['mat'] === 'mdf' ? 'Astar vuruldu' : 'Boya bitdi');
?><!DOCTYPE html>
<html lang="az"><head><meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= axca_h($stg['label']) ?> · <?= axca_h($task['kod']) ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
<style>
*{box-sizing:border-box}
body{margin:0;background:#eef2f7;color:#0f172a;font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;font-size:17px}
.top{position:sticky;top:0;z-index:5;background:<?= $C ?>;color:#fff;padding:12px 18px}
.top .l1{display:flex;gap:12px;align-items:center;flex-wrap:wrap}.top a{color:rgba(255,255,255,.85);text-decoration:none}
.top h1{margin:0;font-size:28px;font-weight:900;letter-spacing:.3px}.top .no{background:rgba(255,255,255,.22);border-radius:999px;padding:3px 14px;font-weight:800;font-size:17px}
.steps{display:flex;gap:6px;margin-top:10px;flex-wrap:wrap}
.steps div{flex:1;min-width:130px;border-radius:10px;padding:7px 10px;font-size:14px;font-weight:700;background:rgba(255,255,255,.14);color:rgba(255,255,255,.75);border:2px solid transparent}
.steps div.cur{background:#fff;color:#0f172a;border-color:#fff;box-shadow:0 2px 10px rgba(0,0,0,.25)}
.steps div i{display:block;height:6px;border-radius:99px;margin-bottom:5px}
.wrap{max-width:1200px;margin:0 auto;padding:16px 16px 110px;display:grid;gap:14px}
.card{background:#fff;border:1px solid #dbe3ee;border-radius:14px;padding:16px}
.card h2{margin:0 0 12px;font-size:18px}
.muted{color:#64748b}
.todo{border:3px solid <?= $C ?>;background:#fff;border-radius:14px;padding:16px 18px;font-size:22px;font-weight:800;line-height:1.35}
.todo small{display:block;font-size:13px;letter-spacing:.5px;text-transform:uppercase;color:<?= $C ?>;margin-bottom:4px}
.color{display:inline-block;border-radius:12px;padding:8px 16px;font-size:24px;font-weight:900;background:#0f172a;color:#fff;margin:4px 8px 4px 0}
.color small{display:block;font-size:11px;font-weight:700;opacity:.7;text-transform:uppercase;letter-spacing:.5px}
.note{background:#fffbeb;border:2px solid #fcd34d;border-radius:12px;padding:14px;margin-bottom:10px;font-size:19px;line-height:1.5;white-space:pre-wrap}
.note small{display:block;color:#92400e;font-weight:700;margin-bottom:4px;font-size:13px;text-transform:uppercase;letter-spacing:.4px}
.imgs{display:flex;gap:10px;flex-wrap:wrap}.imgs img{width:200px;height:200px;object-fit:cover;border-radius:12px;border:2px solid #e2e8f0;cursor:zoom-in;background:#f8fafc}
.part{display:grid;grid-template-columns:44px 1fr 46px;gap:14px;align-items:center;padding:12px;border:2px solid #e2e8f0;border-radius:12px;margin-bottom:8px;background:#fff;cursor:pointer}
.part.on{background:#ecfdf3;border-color:#86efac}.part.on .nm,.part.on .size{opacity:.55}
.part .no{width:40px;height:40px;border-radius:50%;background:#eef2ff;color:#3730a3;display:grid;place-items:center;font-weight:800}.part.on .no{background:#bbf7d0;color:#166534}
.nm{font-size:22px;font-weight:900}.nm.empty{color:#94a3b8;font-weight:700;font-size:17px}.size{font-size:19px;font-weight:700;margin-top:2px}
.qty{display:inline-block;background:#0f172a;color:#fff;border-radius:10px;padding:1px 12px;font-size:19px;font-weight:800;margin-left:8px}
.chk{width:46px;height:46px;border-radius:12px;border:3px solid #cbd5e1;display:grid;place-items:center;font-size:28px;color:#fff;background:#fff}.part.on .chk{background:#16a34a;border-color:#16a34a}
.fin{position:fixed;left:0;right:0;bottom:0;background:#fff;border-top:1px solid #dbe3ee;padding:12px 18px;display:flex;gap:14px;align-items:center;z-index:6;flex-wrap:wrap}
.btn{border:0;border-radius:12px;padding:16px 28px;font:inherit;font-weight:800;cursor:pointer;background:<?= $C ?>;color:#fff;font-size:22px}.btn.o{background:#e2e8f0;color:#334155;font-size:15px;padding:12px 16px}
.warn{background:#fff4e5;color:#7a4b00;border:1px solid #f2c27a;padding:12px;border-radius:10px}
#lb{position:fixed;inset:0;background:rgba(0,0,0,.88);display:none;place-items:center;z-index:50;cursor:zoom-out}#lb img{max-width:96vw;max-height:94vh;border-radius:10px}
#toast{position:fixed;left:50%;bottom:90px;transform:translateX(-50%);background:#0f172a;color:#fff;padding:12px 22px;border-radius:12px;display:none;z-index:60;font-weight:700}
</style></head><body>
<div class="top">
  <div class="l1"><a href="<?= axca_h($back) ?>"><i class="bi bi-arrow-left"></i> Geri</a>
    <h1><i class="bi <?= axca_h($stg['icon']) ?>"></i> <?= axca_h(mb_strtoupper($stg['label'], 'UTF-8')) ?></h1>
    <span class="no">Mərhələ <?= (int)$stg['no'] ?> / <?= (int)$stg['total'] ?></span>
    <span style="margin-left:auto;font-size:20px">Sifariş <b><?= axca_h($task['kod']) ?></b></span></div>
  <div class="steps"><?php foreach ($stg['all'] as $k => $x): ?><div class="<?= $k === $stg['key'] ? 'cur' : '' ?>"><i style="background:<?= axca_h($x['color']) ?>"></i><?= (int)$x['no'] ?>. <?= axca_h($x['label']) ?></div><?php endforeach; ?></div>
</div>
<div class="wrap">
  <div class="todo"><small>Bu mərhələdə nə edilir</small><?= axca_h($stg['hint']) ?></div>

  <div class="card">
    <b style="font-size:21px"><?= axca_h($task['pname'] !== '' ? $task['pname'] : 'Sifariş ' . $task['kod']) ?></b>
    <span class="muted" style="font-size:18px"><?= $specs ? ' · ' . axca_h(implode(', ', $specs)) . ' sm' : '' ?></span>
    <?php if ($colors): ?><div style="margin-top:8px"><?php foreach ($colors as [$lb, $cv]): ?><span class="color"><small><?= axca_h($lb) ?></small><?= axca_h($cv) ?></span><?php endforeach; ?></div>
    <?php elseif ($stg['kind'] === 'boya'): ?><div class="warn" style="margin-top:8px">Sifarişdə rəng yazılmayıb. Rəngi qeyd və ya şəkillərdən yoxlayın, şübhə varsa admindən soruşun.</div><?php endif; ?>
  </div>

<?php if (trim((string)$task['aciqlama']) !== '' || $repNotes): ?>
  <div class="card"><h2>📝 Qeydlər və izahlar</h2>
    <?php if (trim((string)$task['aciqlama']) !== ''): ?><div class="note"><small>Sifariş qeydi</small><?= axca_h(trim((string)$task['aciqlama'])) ?></div><?php endif; ?>
    <?php foreach ($repNotes as $n): ?><div class="note"><small><?= axca_h($n['ad']) ?> hesabatının qeydi</small><?= axca_h($n['q']) ?></div><?php endforeach; ?>
  </div>
<?php endif; ?>

<?php if ($imgs): ?>
  <div class="card"><h2>🖼️ Eskiz və şəkillər <span class="muted" style="font-weight:400;font-size:14px">(böyütmək üçün toxunun)</span></h2><div class="imgs"><?php foreach ($imgs as $u): ?><img src="<?= axca_h($u) ?>" alt="" data-big="<?= axca_h($u) ?>"><?php endforeach; ?></div></div>
<?php endif; ?>

  <div class="card">
    <h2>📋 Detallar <span class="muted" style="font-weight:400;font-size:14px">(işi bitirdikcə üstünə toxunub işarələyin)</span></h2>
<?php if (!$parts): ?><div class="warn">Bu sifariş üçün detal siyahısı tapılmadı. Qeyd və şəkillərə baxıb işi görün.</div><?php else: ?><div id="list"></div><?php endif; ?>
  </div>
</div>
<div class="fin">
  <span class="muted" id="finmsg"></span><span style="margin-left:auto"></span>
  <?php if ($readonly): ?><span class="muted"><?= $task['status'] === 'bitdi' ? 'Mərhələ artıq bitib.' : 'Tapşırıq hələ aktiv deyil.' ?></span>
  <?php else: ?>
    <?php if ($hasPrev): ?><button class="btn o" id="back" type="button"><i class="bi bi-arrow-return-left"></i> Əvvəlki mərhələyə qaytar</button><?php endif; ?>
    <button class="btn" id="finish" type="button"><i class="bi bi-check2-circle"></i> <?= axca_h($finLabel) ?></button><?php endif; ?>
</div>
<div id="lb"><img src="" alt=""></div><div id="toast"></div>
<script>
(function(){
var PARTS=<?= json_encode($parts, JSON_UNESCAPED_UNICODE) ?>, KEY='by_<?= $tid ?>', LABEL=<?= json_encode($stg['label'], JSON_UNESCAPED_UNICODE) ?>;
var CSRF=<?= json_encode(axca_csrf()) ?>, T=<?= $tid ?>, S=<?= $sid ?>, K=<?= json_encode($key) ?>, BACK=<?= json_encode($back) ?>;
var $=function(i){return document.getElementById(i)}, ck={};
try{ck=JSON.parse(localStorage.getItem(KEY)||'{}')||{};}catch(e){}
function esc(s){return String(s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]})}
function toast(m,ms){var t=$('toast');t.textContent=m;t.style.display='block';clearTimeout(t._h);t._h=setTimeout(function(){t.style.display='none'},ms||2200);}
function render(){var l=$('list');if(!l)return;var done=0;PARTS.forEach(function(p){if(ck[p.id])done++;});
  l.innerHTML=PARTS.map(function(p){return '<div class="part'+(ck[p.id]?' on':'')+'" data-id="'+p.id+'"><div class="no">'+p.n+'</div><div><div class="nm'+(p.name?'':' empty')+'">'+(p.name?esc(p.name):'adsız detal')+'</div><div class="size">'+esc(p.size)+'<span class="qty">× '+p.mq+'</span>'+(p.mat?' <span class="muted" style="font-size:15px">'+esc(p.mat)+'</span>':'')+'</div></div><div class="chk">'+(ck[p.id]?'✓':'')+'</div></div>';}).join('');
  $('finmsg').textContent=done+' / '+PARTS.length+' detal işarələnib';}
var L=$('list');if(L)L.addEventListener('click',function(e){var d=e.target.closest('.part');if(!d)return;var id=d.dataset.id;if(ck[id])delete ck[id];else ck[id]=1;try{localStorage.setItem(KEY,JSON.stringify(ck))}catch(x){}render();});
document.querySelectorAll('[data-big]').forEach(function(i){i.onclick=function(){var lb=$('lb');lb.firstElementChild.src=i.dataset.big;lb.style.display='grid';};});
$('lb').onclick=function(){this.style.display='none'};
function send(act,why,okMsg,btn){btn.disabled=true;var fd=new FormData();fd.append('csrf',CSRF);fd.append('t',T);fd.append('s',S);fd.append('k',K);fd.append('act',act);fd.append('why',why||'');
  fetch(location.pathname,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json()}).then(function(res){
    if(!res.ok){btn.disabled=false;toast(res.msg||'Xəta',3500);return;}
    try{localStorage.removeItem(KEY)}catch(x){}
    toast(okMsg,2200);setTimeout(function(){location.href=res.next||BACK},1400);
  }).catch(function(){btn.disabled=false;toast('Bağlantı xətası, yenidən cəhd edin',3000)});}
var fb=$('finish');if(fb)fb.onclick=function(){
  var left=PARTS.filter(function(p){return !ck[p.id]}).length;
  if(!confirm(left?('Hələ '+left+' detal işarələnməyib. Yenə də "'+LABEL+'" bitsin?'):('"'+LABEL+'" bitsin?')))return;
  send('finish','','✅ '+LABEL+' bitdi!',fb);};
var bb=$('back');if(bb)bb.onclick=function(){
  var why=prompt('Niyə əvvəlki mərhələyə qaytarılır? (məs. səth hamar deyil)');if(why===null)return;
  send('back',why,'↩ İş geri qaytarıldı',bb);};
if(PARTS.length)render();
})();
</script>
</body></html>
