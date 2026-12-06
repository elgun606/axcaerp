<?php
/**
 * kesim.php - kəsim ustasının ekranı (laminant / MDF).
 * Hesabatdakı parçalar siyahı + kəsim xəritəsi kimi görünür, usta hər parçanı "Kəsildi" edir.
 * Hamısı bitəndə tapşırıq avtomatik bitir və növbəti addım açılır.
 * Köhnə `laminant_kesim_baslik/detallar` və `mdf_kesim_baslik/detallar` cədvəllərini istifadə edir
 * (köhnə kəsim paneli ilə eyni məlumat), hesabat ilk açılışda oradan köhnə qaydada götürülür.
 *
 * Giriş: kesim.php?t=<tapşırıq>&s=<masa>&k=<token>  (monitor)  və ya sistemə daxil olmuş istifadəçi: kesim.php?t=<tapşırıq>
 */
require_once __DIR__ . '/inc/auth_guard.php';
axca_guard_session();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/tasks_lib.php';
require_once __DIR__ . '/inc/status_lib.php';


$tid = (int)($_GET['t'] ?? ($_POST['t'] ?? 0));
$sid = (int)($_GET['s'] ?? ($_POST['s'] ?? 0)); $key = (string)($_GET['k'] ?? ($_POST['k'] ?? ''));
function ks_die(string $m, bool $json = false): void {
    http_response_code(403);
    if ($json) { header('Content-Type: application/json; charset=utf-8'); echo json_encode(['ok' => false, 'msg' => $m], JSON_UNESCAPED_UNICODE); exit; }
    echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><body style="font-family:system-ui;background:#0f172a;color:#e2e8f0;display:grid;place-items:center;height:100vh;margin:0"><div style="text-align:center;max-width:520px;padding:20px"><h2>' . axca_h($m) . '</h2></div>'; exit;
}
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

tk_ensure($conn);
$task = d_one($conn, "SELECT t.*, s.sifaris_id AS kod, s.musteri_adi, s.aciqlama, s.en, s.derinlik, s.hundurluk, s.metal_rengi, s.laminant_rengi,
        COALESCE(NULLIF(s.custom_product_name,''), '') AS pname FROM sifaris_tapshiriq t JOIN sifarisler s ON s.id=t.sifaris_id WHERE t.id=$tid");
if (!$task) ks_die('Tapşırıq tapılmadı.', $isPost);
$type = str_ends_with((string)$task['nov'], '_kesim') ? substr((string)$task['nov'], 0, -6) : '';
if (!in_array($type, ['laminant', 'mdf'], true)) ks_die('Bu tapşırıq üçün kəsim ekranı yoxdur.', $isPost);
$typeAd = $type === 'mdf' ? 'MDF' : 'Laminant';
$TB = $type . '_kesim_baslik'; $TD = $type . '_kesim_detallar'; $MC = $type === 'mdf' ? 'mdf_novu' : 'laminant_novu';
if (!d_table($conn, $TB) || !d_table($conn, $TD)) ks_die('Kəsim cədvəlləri bazada tapılmadı.', $isPost);

$actor = 0; $back = 'tapshiriqlar.php'; $kiosk = false;
if ($key !== '') {
    $st = st_all($conn)[$sid] ?? null;
    if (!$st || !(int)$st['aktiv'] || !hash_equals((string)$st['token'], $key) || (int)$task['stansiya_id'] !== $sid) ks_die('Bu link etibarsızdır.', $isPost);
    $kiosk = true; $back = 'stansiya.php?s=' . $sid . '&k=' . urlencode($key);
    $pin = !empty($_SESSION['st_pin'][$sid]) && time() - (int)$_SESSION['st_pin'][$sid]['t'] < 36000 ? (int)$_SESSION['st_pin'][$sid]['u'] : 0;
    $actor = $pin > 0 ? $pin : st_current($conn, $sid)['uid'];
    if ($actor <= 0) ks_die('Masada usta yoxdur. Monitorda PIN ilə daxil olun.', $isPost);
} else {
    axca_require_login($isPost ? 'json' : 'redirect');
    $actor = (int)$_SESSION['user_id'];
    $isStaff = in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true);
    if (!tk_can_act($conn, $task, $actor, $isStaff)) ks_die('Bu tapşırıq sizə aid deyil.', $isPost);
}
$oid = (int)$task['sifaris_id'];

/* ---------- band kodu (köhnə panellə eyni format: 100 + qısa*10 + uzun) ---------- */
function ks_band_enc($raw): int {
    if (is_array($raw)) { $q = (!empty($raw['q1']) ? 1 : 0) + (!empty($raw['q2']) ? 1 : 0); $u = (!empty($raw['u1']) ? 1 : 0) + (!empty($raw['u2']) ? 1 : 0); return 100 + $q * 10 + $u; }
    return ($raw === true || $raw === 1 || $raw === '1' || $raw === 'on' || $raw === 'true') ? 1 : 0;
}
/** [qısa, uzun, var?] */
function ks_band_dec(int $v): array {
    if ($v >= 100) { $c = $v - 100; return [intdiv($c, 10), $c % 10, $c > 0]; }
    if ($v >= 10) return [intdiv($v, 10), $v % 10, true];
    return [0, 0, $v === 1];
}

/* ---------- hesabatdan köhnə qaydada import (təkrar etmir) ---------- */
$bolSlugs = $type === 'laminant' ? "'laminant','laminat'" : "'mdf'";
if (d_table($conn, 'hesabatlar') && d_table($conn, 'hesabat_bolmeleri') && d_col($conn, $TB, 'hesabat_id')) {
    foreach (d_rows($conn, "SELECT h.id AS rep_id, h.data_json, h.user_id, h.qeyd FROM hesabatlar h JOIN hesabat_bolmeleri b ON b.id=h.bolme_id WHERE h.sifaris_id=$oid AND b.slug IN ($bolSlugs)") as $h) {
        $rep = (int)$h['rep_id'];
        if (d_one($conn, "SELECT id FROM $TB WHERE hesabat_id=$rep LIMIT 1")) continue;
        $items = json_decode((string)$h['data_json'], true);
        if (!is_array($items) || !$items) continue;
        $uid = (int)$h['user_id']; $hq = (string)$h['qeyd'];
        $b = $conn->prepare("INSERT INTO $TB (sifaris_id, usta_id, qeyd, hesabat_id) VALUES (?,?,?,?)");
        if (!$b) continue;
        $b->bind_param('iisi', $oid, $uid, $hq, $rep); $b->execute(); $bid = (int)$conn->insert_id; $b->close();
        $d = $conn->prepare("INSERT INTO $TD (baslik_id, $MC, en_mm, uzun_mm, miqdar, kenar_band, qeyd) VALUES (?,?,?,?,?,?,?)");
        if (!$d) continue;
        foreach ($items as $it) {
            $nov = (string)($it[$type . '_ad'] ?? $it['novu'] ?? ($type === 'laminant' ? ($task['laminant_rengi'] ?? '') : ''));
            $en = (int)($it['en'] ?? 0); $uz = (int)($it['uzun'] ?? $it['uzunluq'] ?? 0); $mq = max(1, (int)($it['miqdar'] ?? 1));
            $bc = ks_band_enc($it['band'] ?? $it['kenar_band'] ?? 0); $q = (string)($it['qeyd'] ?? '');
            $d->bind_param('isiiiis', $bid, $nov, $en, $uz, $mq, $bc, $q); $d->execute();
        }
        $d->close();
    }
}

/* ---------- köhnə sifariş statusu (varsa) ---------- */
function ks_old_status(mysqli $c, int $oid, string $type): void {
    // kəsim bitdi -> növbəti mərhələ tələb olunur: laminant: kənar band (PVS), MDF: ön yığım
    ss_set($c, $oid, $type === 'mdf' ? 'mdf_on_yigim' : 'laminant_pvs');
}

/* ---------- "Kəsildi" / "Geri al" (ajax) ---------- */
if ($isPost) {
    header('Content-Type: application/json; charset=utf-8');
    $out = ['ok' => false, 'msg' => ''];
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $out['msg'] = 'Sessiya yenilənib, səhifəni yeniləyin.';
    elseif (!in_array($task['status'], ['aktiv', 'icrada'], true)) $out['msg'] = 'Tapşırıq artıq bitib və ya hələ aktiv deyil.';
    else {
        $do = (string)($_POST['do'] ?? ''); $did = (int)($_POST['id'] ?? 0);
        $own = d_one($conn, "SELECT d.id FROM $TD d JOIN $TB b ON b.id=d.baslik_id WHERE d.id=$did AND b.sifaris_id=$oid");
        if (!$own && $do !== 'all') $out['msg'] = 'Parça tapılmadı.';
        else {
            if ($task['status'] === 'aktiv') tk_action($conn, $tid, 'start', $actor, true);
            if ($do === 'done') $conn->query("UPDATE $TD SET status='done' WHERE id=$did");
            elseif ($do === 'undo') $conn->query("UPDATE $TD SET status='pending' WHERE id=$did");
            elseif ($do === 'all') $conn->query("UPDATE $TD d JOIN $TB b ON b.id=d.baslik_id SET d.status='done' WHERE b.sifaris_id=$oid AND COALESCE(d.status,'pending')<>'done'");
            else { echo json_encode(['ok' => false, 'msg' => 'Əməliyyat tanınmadı.']); exit; }
            $left = (int)(d_one($conn, "SELECT COUNT(*) AS n FROM $TD d JOIN $TB b ON b.id=d.baslik_id WHERE b.sifaris_id=$oid AND COALESCE(d.status,'pending')<>'done'")['n'] ?? 0);
            $out = ['ok' => true, 'left' => $left, 'all_done' => false];
            if ($left === 0) {
                ks_old_status($conn, $oid, $type);
                [$ok2, $m2] = tk_action($conn, $tid, 'finish', $actor, true);
                $out['all_done'] = true; $out['next'] = $back;
                $_SESSION[$kiosk ? 'st_flash' : 'tk_flash'] = [$ok2, $typeAd . ' kəsimi tamamlandı. ' . ($ok2 ? 'Tapşırıq bitdi, növbəti addım açıldı.' : $m2)];
            }
        }
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE); exit;
}

/* ---------- siyahı ---------- */
$rows = d_rows($conn, "SELECT d.id, d.$MC AS material, d.en_mm, d.uzun_mm, d.miqdar, d.kenar_band, d.qeyd, COALESCE(d.status,'pending') AS status
    FROM $TD d JOIN $TB b ON b.id=d.baslik_id WHERE b.sifaris_id=$oid ORDER BY d.id ASC");
$board = [2800, 2070]; $savedLay = null;
if (d_table($conn, 'hesabatlar') && d_table($conn, 'hesabat_bolmeleri')) {
    $hj = d_one($conn, "SELECT h.data_json FROM hesabatlar h JOIN hesabat_bolmeleri b ON b.id=h.bolme_id WHERE h.sifaris_id=$oid AND b.slug IN ($bolSlugs) ORDER BY h.id DESC LIMIT 1");
    $it0 = $hj ? (json_decode((string)$hj['data_json'], true)[0] ?? null) : null;
    if (is_array($it0) && is_array($it0['xerite']['lovheler'] ?? null)) $savedLay = $it0['xerite'];
    if (is_array($it0) && (int)($it0['lovhe_en'] ?? 0) > 0 && (int)($it0['lovhe_uz'] ?? 0) > 0) $board = [(int)$it0['lovhe_en'], (int)$it0['lovhe_uz']];
}
$imgs = d_table($conn, 'sifaris_sekiller') ? array_column(d_rows($conn, "SELECT sekil FROM sifaris_sekiller WHERE sifaris_id=$oid ORDER BY id ASC LIMIT 30"), 'sekil') : [];
$specs = []; foreach (['en' => 'En', 'derinlik' => 'Dər.', 'hundurluk' => 'Hünd.'] as $k => $l) if ((float)($task[$k] ?? 0) > 0) $specs[] = $l . ' ' . rtrim(rtrim(number_format((float)$task[$k], 1, '.', ''), '0'), '.');
$mats = array_values(array_unique(array_filter(array_map(fn($r) => trim((string)$r['material']), $rows))));
$jsRows = [];
foreach ($rows as $i => $r) { [$q, $u, $has] = ks_band_dec((int)$r['kenar_band']); $jsRows[] = ['id' => (int)$r['id'], 'n' => $i + 1, 'en' => (int)$r['en_mm'], 'uz' => (int)$r['uzun_mm'], 'mq' => (int)$r['miqdar'], 'q' => $q, 'u' => $u, 'has' => $has, 'mat' => (string)$r['material'], 'note' => (string)$r['qeyd'], 'done' => $r['status'] === 'done']; }
$readonly = !in_array($task['status'], ['aktiv', 'icrada'], true);
?><!DOCTYPE html>
<html lang="az"><head><meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= axca_h($typeAd) ?> kəsim · <?= axca_h($task['kod']) ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
<style>
*{box-sizing:border-box}
body{margin:0;background:#eef2f7;color:#0f172a;font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;font-size:17px}
.top{position:sticky;top:0;z-index:5;background:#0f172a;color:#fff;padding:12px 18px}
.top .l1{display:flex;gap:12px;align-items:center;flex-wrap:wrap}.top h1{margin:0;font-size:21px}.top a{color:#cbd5e1;text-decoration:none}
.bar{height:12px;background:#334155;border-radius:99px;overflow:hidden;margin-top:10px}.bar>div{height:100%;background:#22c55e;transition:width .3s}
.top .cnt{margin-left:auto;font-size:18px;color:#cbd5e1}.top .cnt b{color:#fff;font-size:24px}
.wrap{max-width:1300px;margin:0 auto;padding:16px 16px 60px;display:grid;gap:14px}
.grid2{display:grid;grid-template-columns:minmax(0,1.5fr) minmax(300px,1fr);gap:14px;align-items:start}
@media(max-width:1000px){.grid2{grid-template-columns:1fr}}
.card{background:#fff;border:1px solid #dbe3ee;border-radius:14px;padding:14px}
.card h2{margin:0 0 10px;font-size:17px}
.muted{color:#64748b}
.piece{display:grid;grid-template-columns:44px 1fr auto;gap:12px;align-items:center;padding:12px;border:2px solid #e2e8f0;border-radius:12px;margin-bottom:8px;background:#fff}
.piece.done{background:#ecfdf3;border-color:#86efac;opacity:.75}
.piece .no{width:40px;height:40px;border-radius:50%;background:#e0efff;color:#1757ac;display:grid;place-items:center;font-weight:800}
.piece.done .no{background:#bbf7d0;color:#166534}
.size{font-size:30px;font-weight:900;letter-spacing:.5px}.size small{font-size:16px;font-weight:700;color:#64748b}
.qty{display:inline-block;background:#0f172a;color:#fff;border-radius:10px;padding:2px 12px;font-size:22px;font-weight:800;margin-left:8px;vertical-align:3px}
.tag{display:inline-block;border-radius:999px;padding:3px 11px;font-size:14px;font-weight:700;margin:4px 6px 0 0}
.t-b{background:#dbeafe;color:#1e40af}.t-n{background:#f1f5f9;color:#64748b}.t-m{background:#fef3c7;color:#92400e}.t-q{background:#fce7f3;color:#9d174d}
.btn{border:0;border-radius:12px;padding:16px 22px;font:inherit;font-weight:800;cursor:pointer;background:#16a34a;color:#fff;font-size:20px;min-width:150px}
.btn.o{background:#e2e8f0;color:#334155;min-width:0;padding:10px 14px;font-size:15px}.btn.b{background:#257de0}
.chips{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:10px}.chip{border:2px solid #cbd5e1;background:#f8fafc;border-radius:999px;padding:6px 14px;font-weight:700;cursor:pointer;font-size:15px}.chip.on{background:#0f172a;color:#fff;border-color:#0f172a}
.imgs{display:flex;gap:8px;flex-wrap:wrap}.imgs img{width:100px;height:100px;object-fit:cover;border-radius:10px;border:1px solid #e2e8f0;cursor:pointer}
.boards{display:flex;gap:18px;flex-wrap:wrap;padding-bottom:6px}.boards figure{margin:0;flex:0 0 auto;max-width:100%}.boards figcaption{font-size:18px;color:#334155;margin-bottom:6px}.boards svg{max-width:100%;height:auto;display:block}
.warn{background:#fff4e5;color:#7a4b00;border:1px solid #f2c27a;padding:12px;border-radius:10px}
#lb{position:fixed;inset:0;background:rgba(0,0,0,.85);display:none;place-items:center;z-index:50}#lb img{max-width:94vw;max-height:92vh;border-radius:10px}
#toast{position:fixed;left:50%;bottom:20px;transform:translateX(-50%);background:#0f172a;color:#fff;padding:12px 22px;border-radius:12px;display:none;z-index:60;font-weight:700}
</style></head><body>
<div class="top">
  <div class="l1"><a href="<?= axca_h($back) ?>"><i class="bi bi-arrow-left"></i> Geri</a>
    <h1>✂️ <?= axca_h($typeAd) ?> kəsim · sifariş <?= axca_h($task['kod']) ?></h1>
    <span class="cnt"><b id="dn">0</b> / <span id="tt">0</span> sıra kəsildi</span></div>
  <div class="bar"><div id="pb" style="width:0%"></div></div>
</div>
<div class="wrap">
  <div class="card">
    <b style="font-size:19px"><?= axca_h($task['pname'] !== '' ? $task['pname'] : 'Sifariş ' . $task['kod']) ?></b>
    <span class="muted"><?= $specs ? ' · ' . axca_h(implode(', ', $specs)) . ' sm' : '' ?></span>
    <?php if ($mats): ?><div style="margin-top:6px"><?php foreach ($mats as $m): ?><span class="tag t-m"><?= axca_h($m) ?></span><?php endforeach; ?></div><?php endif; ?>
    <?php if (trim((string)$task['aciqlama']) !== ''): ?><details style="margin-top:8px"><summary class="muted" style="cursor:pointer">Sifariş qeydi</summary><div style="white-space:pre-wrap;margin-top:6px"><?= axca_h(trim((string)$task['aciqlama'])) ?></div></details><?php endif; ?>
  </div>
<?php if (!$rows): ?>
  <div class="warn">Bu sifariş üçün hələ <?= axca_h($typeAd) ?> hesabatı (kəsiləcək parçalar) yoxdur. Əvvəlcə hesabat doldurulmalıdır.</div>
<?php else: ?>
  <?php if ($readonly): ?><div class="warn"><?= $task['status'] === 'bitdi' ? 'Bu kəsim artıq bitib, yalnız baxmaq mümkündür.' : 'Bu tapşırıq hələ aktiv deyil.' ?></div><?php endif; ?>
  <div class="card"><h2>Kəsim xəritəsi <span class="muted" style="font-weight:400;font-size:14px">· mavi = kəsiləcək, yaşıl = kəsilib · hər parçada nömrə və ölçü (mm)</span></h2><div id="boards" class="boards"></div></div>
  <div class="grid2">
    <div class="card">
      <h2>Kəsiləcək parçalar</h2>
      <?php if (count($mats) > 1): ?><div class="chips" id="mchips"><span class="chip on" data-m="">Hamısı</span><?php foreach ($mats as $m): ?><span class="chip" data-m="<?= axca_h($m) ?>"><?= axca_h($m) ?></span><?php endforeach; ?></div><?php endif; ?>
      <div id="list"></div>
      <?php if (!$readonly): ?><div style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap"><button class="btn o" id="all" type="button"><i class="bi bi-check-all"></i> Hamısını kəsildi say</button></div><?php endif; ?>
    </div>
    <div style="display:grid;gap:14px">
      <?php if ($imgs): ?><div class="card"><h2>Eskiz / şəkillər</h2><div class="imgs"><?php foreach ($imgs as $im): $u = 'uploads/orders/' . rawurlencode($im); ?><img src="<?= axca_h($u) ?>" alt="" data-big="<?= axca_h($u) ?>" loading="lazy"><?php endforeach; ?></div></div><?php endif; ?>
    </div>
  </div>
<?php endif; ?>
</div>
<div id="lb"><img src="" alt=""></div><div id="toast"></div>
<script>
(function(){
var ROWS=<?= json_encode($jsRows, JSON_UNESCAPED_UNICODE) ?>, BW=<?= (int)$board[0] ?>, BH=<?= (int)$board[1] ?>, RO=<?= $readonly ? 'true' : 'false' ?>, SAVED=<?= json_encode($savedLay, JSON_UNESCAPED_UNICODE) ?>, TYPE=<?= json_encode($type) ?>;
var CSRF=<?= json_encode(axca_csrf()) ?>, T=<?= $tid ?>, S=<?= $sid ?>, K=<?= json_encode($key) ?>, BACK=<?= json_encode($back) ?>;
if(!ROWS.length)return;
var filter='',$=function(i){return document.getElementById(i)};
function esc(s){return String(s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]})}
function toast(m,ms){var t=$('toast');t.textContent=m;t.style.display='block';clearTimeout(t._h);t._h=setTimeout(function(){t.style.display='none'},ms||2200);}
function bandHtml(r){
  if(TYPE==='mdf')return '';
  if(!r.has)return '<span class="tag t-n">Bandsız</span>';
  if(!r.q&&!r.u)return '<span class="tag t-b">Band var</span>';
  return (r.u?'<span class="tag t-b">'+r.u+' uzun band</span>':'')+(r.q?'<span class="tag t-q">'+r.q+' qısa band</span>':'');
}
function render(){
  var box=$('list'),h='',done=0,tot=ROWS.length;
  ROWS.forEach(function(r){if(r.done)done++;});
  var vis=ROWS.filter(function(r){return !filter||r.mat===filter}).sort(function(a,b){return (a.done-b.done)||(a.n-b.n)});
  vis.forEach(function(r){
    h+='<div class="piece'+(r.done?' done':'')+'"><div class="no">'+r.n+'</div><div>'+(r.note?'<div style="font-size:19px;font-weight:800;margin-bottom:2px">'+esc(r.note)+'</div>':'')+'<div class="size">'+r.en+' × '+r.uz+' <small>mm</small><span class="qty">× '+r.mq+'</span></div><div>'+bandHtml(r)+(r.mat?'<span class="tag t-m">'+esc(r.mat)+'</span>':'')+'</div></div><div>'
      +(RO?(r.done?'<span class="tag t-b">✔ Kəsilib</span>':''):(r.done?'<button class="btn o" data-undo="'+r.id+'">Geri al</button>':'<button class="btn" data-done="'+r.id+'"><i class="bi bi-check-lg"></i> Kəsildi</button>'))+'</div></div>';
  });
  box.innerHTML=h||'<div class="muted">Bu material üçün parça yoxdur.</div>';
  $('dn').textContent=done;$('tt').textContent=tot;$('pb').style.width=(tot?Math.round(done/tot*100):0)+'%';
  drawMap();
}
function savedPack(){
  if(!SAVED||!SAVED.lovheler)return null;var tot=0,want=0,out=[];
  ROWS.forEach(function(r){if(r.en<=BW&&r.uz<=BH)want+=r.mq;});
  SAVED.lovheler.forEach(function(b){var pcs=[];b.forEach(function(q){var r=ROWS[q[0]-1];if(!r)return;tot++;pcs.push({x:q[1],y:q[2],w:q[3],h:q[4],rot:q[5],r:r});});if(pcs.length)out.push({pieces:pcs});});
  return tot===want&&out.length?out:null;
}
function pack(){
  var sp=savedPack();if(sp)return sp;
  var list=[];ROWS.forEach(function(r){if(r.en>BW||r.uz>BH)return;for(var k=0;k<r.mq&&list.length<2500;k++)list.push({w:r.en,h:r.uz,r:r});});
  list.sort(function(a,b){return b.h-a.h});
  var boards=[],cur=null;function nb(){cur={shelves:[],pieces:[]};boards.push(cur);}
  list.forEach(function(p){
    if(!cur)nb();var placed=false;
    for(var pass=0;pass<2&&!placed;pass++){
      for(var s=0;s<cur.shelves.length&&!placed;s++){var sh=cur.shelves[s];if(p.h<=sh.h&&sh.x+p.w<=BW){cur.pieces.push({x:sh.x,y:sh.y,w:p.w,h:p.h,r:p.r});sh.x+=p.w;placed=true;}}
      if(placed)break;
      var used=cur.shelves.reduce(function(a,s){return a+s.h},0);
      if(used+p.h<=BH){cur.shelves.push({y:used,h:p.h,x:p.w});cur.pieces.push({x:0,y:used,w:p.w,h:p.h,r:p.r});placed=true;}else nb();
    }
  });
  return boards;
}
function drawMap(){
  var box=$('boards');if(!box)return;box.innerHTML='';
  var avail=Math.max(320,box.clientWidth||900),packs=pack(),W=Math.min(avail-4,packs.length>1&&avail>1500?Math.floor((avail-24)/2):1000);
  packs.forEach(function(b,i){
    var sc=W/BW,H=Math.round(BH*sc),svg='<svg width="'+W+'" height="'+H+'" viewBox="0 0 '+BW+' '+BH+'" style="background:#f8fafc;border:3px solid #64748b;border-radius:8px">';
    b.pieces.forEach(function(p){
      var pw=p.w*sc,ph=p.h*sc,done=p.r.done,cx=p.x+p.w/2,cy=p.y+p.h/2;
      svg+='<rect x="'+p.x+'" y="'+p.y+'" width="'+p.w+'" height="'+p.h+'" fill="'+(done?'#86efac':'#bfdbfe')+'" stroke="#1e3a8a" stroke-width="'+(2.5/sc)+'"/>';
      var no=String(p.r.n)+(p.rot?'↻':''),dim=p.r.en+'×'+p.r.uz,vert=ph>pw*1.6&&pw<70;
      var along=vert?ph:pw,across=vert?pw:ph;
      var fs=Math.min(22,along/(dim.length*0.6),across/2.6);
      if(fs>=9){
        var fu=fs/sc,tr=vert?' transform="rotate(-90 '+cx+' '+cy+')"':'';
        svg+='<text x="'+cx+'" y="'+(cy-fu*0.55)+'" font-size="'+fu*1.25+'" font-weight="800" text-anchor="middle" dominant-baseline="middle" fill="#0f172a"'+tr+'>'+no+'</text>';
        svg+='<text x="'+cx+'" y="'+(cy+fu*0.75)+'" font-size="'+fu+'" font-weight="700" text-anchor="middle" dominant-baseline="middle" fill="#1e293b"'+tr+'>'+dim+'</text>';
      }else{
        var f2=Math.min(20,along/(no.length*0.7),across/1.4);
        if(f2>=8)svg+='<text x="'+cx+'" y="'+cy+'" font-size="'+(f2/sc)+'" font-weight="800" text-anchor="middle" dominant-baseline="middle" fill="#0f172a"'+tr2(vert,cx,cy)+'>'+no+'</text>';
      }
    });
    var f=document.createElement('figure');f.innerHTML='<figcaption><b>Lövhə '+(i+1)+'</b> · '+b.pieces.length+' parça · '+BW+' × '+BH+' mm</figcaption>'+svg+'</svg>';box.appendChild(f);
  });
}
function tr2(v,cx,cy){return v?' transform="rotate(-90 '+cx+' '+cy+')"':'';}
function post(data,cb){
  var fd=new FormData();fd.append('csrf',CSRF);fd.append('t',T);fd.append('s',S);fd.append('k',K);for(var k in data)fd.append(k,data[k]);
  fetch(location.pathname,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json()}).then(cb).catch(function(){toast('Bağlantı xətası, yenidən cəhd edin',3000)});
}
function act(id,what){
  post({do:what,id:id},function(res){
    if(!res.ok){toast(res.msg||'Xəta',3500);return;}
    ROWS.forEach(function(r){if(r.id==id)r.done=(what==='done');});render();
    if(res.all_done){toast('✅ Kəsim tamamlandı! Növbəti addım açıldı.',2500);setTimeout(function(){location.href=res.next||BACK},1800);}
  });
}
$('list').addEventListener('click',function(e){var b=e.target.closest('button');if(!b)return;
  if(b.dataset.done)act(b.dataset.done,'done');else if(b.dataset.undo)act(b.dataset.undo,'undo');});
var allBtn=$('all');if(allBtn)allBtn.onclick=function(){if(!confirm('Bütün qalan parçalar kəsildi sayılsın və kəsim bitirilsin?'))return;
  post({do:'all',id:0},function(res){if(!res.ok){toast(res.msg||'Xəta',3500);return;}ROWS.forEach(function(r){r.done=true});render();toast('✅ Kəsim tamamlandı!',2500);setTimeout(function(){location.href=res.next||BACK},1500);});};
var mc=$('mchips');if(mc)mc.addEventListener('click',function(e){var c=e.target.closest('.chip');if(!c)return;filter=c.dataset.m;mc.querySelectorAll('.chip').forEach(function(x){x.classList.toggle('on',x===c)});render();});
document.querySelectorAll('[data-big]').forEach(function(i){i.onclick=function(){var lb=$('lb');lb.firstElementChild.src=i.dataset.big;lb.style.display='grid';};});
$('lb').onclick=function(){this.style.display='none'};
if(ROWS.length)render();
})();
</script>
</body></html>
