<?php
/**
 * pvs.php - kənar band (PVS) ustasının ekranı (laminant / MDF).
 * Hər parça üçün hansı tərəflərə PVS vurulacağı hesabat formasındakı kimi şəkildə göstərilir
 * (Qısa 1/2 = üst/alt, Uzun 1/2 = sol/sağ). Usta "PVS vuruldu" edir; hamısı bitəndə tapşırıq avtomatik bitir.
 * Köhnə cədvəllər: *_kesim_detallar.pvs_status (köhnə PVS paneli ilə eyni məlumat).
 *
 * Giriş: pvs.php?t=<tapşırıq>&s=<masa>&k=<token> (monitor) və ya sistemə daxil olmuş istifadəçi: pvs.php?t=<tapşırıq>
 */
require_once __DIR__ . '/inc/auth_guard.php';
axca_guard_session();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/tasks_lib.php';

$tid = (int)($_GET['t'] ?? ($_POST['t'] ?? 0));
$sid = (int)($_GET['s'] ?? ($_POST['s'] ?? 0)); $key = (string)($_GET['k'] ?? ($_POST['k'] ?? ''));
function pv_die(string $m, bool $json = false): void {
    http_response_code(403);
    if ($json) { header('Content-Type: application/json; charset=utf-8'); echo json_encode(['ok' => false, 'msg' => $m], JSON_UNESCAPED_UNICODE); exit; }
    echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><body style="font-family:system-ui;background:#0f172a;color:#e2e8f0;display:grid;place-items:center;height:100vh;margin:0"><div style="text-align:center;max-width:520px;padding:20px"><h2>' . axca_h($m) . '</h2></div>'; exit;
}
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

tk_ensure($conn);
$task = d_one($conn, "SELECT t.*, s.sifaris_id AS kod, s.musteri_adi, s.aciqlama, s.en, s.derinlik, s.hundurluk, s.laminant_rengi,
        COALESCE(NULLIF(s.custom_product_name,''), '') AS pname FROM sifaris_tapshiriq t JOIN sifarisler s ON s.id=t.sifaris_id WHERE t.id=$tid");
if (!$task) pv_die('Tapşırıq tapılmadı.', $isPost);
$type = str_ends_with((string)$task['nov'], '_pvs') ? substr((string)$task['nov'], 0, -4) : '';
if (!in_array($type, ['laminant', 'mdf'], true)) pv_die('Bu tapşırıq üçün PVS ekranı yoxdur.', $isPost);
$typeAd = $type === 'mdf' ? 'MDF' : 'Laminant';
$TB = $type . '_kesim_baslik'; $TD = $type . '_kesim_detallar'; $MC = $type === 'mdf' ? 'mdf_novu' : 'laminant_novu';
if (!d_table($conn, $TB) || !d_table($conn, $TD)) pv_die('Kəsim cədvəlləri bazada tapılmadı.', $isPost);
$q = $conn->query("SHOW COLUMNS FROM `$TD` LIKE 'pvs_status'");
if ($q && $q->num_rows === 0) $conn->query("ALTER TABLE `$TD` ADD COLUMN pvs_status VARCHAR(20) NULL DEFAULT 'pending'");

$actor = 0; $back = 'tapshiriqlar.php'; $kiosk = false;
if ($key !== '') {
    $st = st_all($conn)[$sid] ?? null;
    if (!$st || !(int)$st['aktiv'] || !hash_equals((string)$st['token'], $key) || (int)$task['stansiya_id'] !== $sid) pv_die('Bu link etibarsızdır.', $isPost);
    $kiosk = true; $back = 'stansiya.php?s=' . $sid . '&k=' . urlencode($key);
    $pin = !empty($_SESSION['st_pin'][$sid]) && time() - (int)$_SESSION['st_pin'][$sid]['t'] < 36000 ? (int)$_SESSION['st_pin'][$sid]['u'] : 0;
    $actor = $pin > 0 ? $pin : st_current($conn, $sid)['uid'];
    if ($actor <= 0) pv_die('Masada usta yoxdur. Monitorda PIN ilə daxil olun.', $isPost);
} else {
    axca_require_login($isPost ? 'json' : 'redirect');
    $actor = (int)$_SESSION['user_id'];
    $isStaff = in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true);
    if (!tk_can_act($conn, $task, $actor, $isStaff)) pv_die('Bu tapşırıq sizə aid deyil.', $isPost);
}
$oid = (int)$task['sifaris_id'];

/** köhnə sifariş statusu: qayda (trigger) və ya ehtiyat status */
function pv_old_status(mysqli $c, int $oid, string $type): void {
    if (!d_table($c, 'order_statuses') || !d_col($c, 'sifarisler', 'status_slug')) return;
    $trig = $type === 'mdf' ? 'mdf_pvs_if' : 'laminant_pvs'; $row = null;
    if (d_table($c, 'order_status_rules')) $row = d_one($c, "SELECT ts.id, ts.slug FROM order_status_rules r JOIN order_statuses ts ON ts.id=r.to_status_id WHERE r.trigger_key='" . $c->real_escape_string($trig) . "' AND r.active=1 ORDER BY r.id DESC LIMIT 1");
    if (!$row) { $fb = $type === 'mdf' ? "'mdf_on_yigim','mdf_yigim'" : "'laminant_yigim'"; $row = d_one($c, "SELECT id, slug FROM order_statuses WHERE slug IN ($fb) LIMIT 1"); }
    if ($row) $c->query("UPDATE sifarisler SET status_slug='" . $c->real_escape_string((string)$row['slug']) . "'" . (d_col($c, 'sifarisler', 'status_id') ? ', status_id=' . (int)$row['id'] : '') . " WHERE id=$oid");
}
$bandWhere = "(COALESCE(d.kenar_band,0) > 100 OR (COALESCE(d.kenar_band,0) > 0 AND COALESCE(d.kenar_band,0) < 100))"; // 100 = "0 qısa 0 uzun" (bandsız)

/* ---------- "PVS vuruldu" / "Geri al" (ajax) ---------- */
if ($isPost) {
    header('Content-Type: application/json; charset=utf-8');
    $out = ['ok' => false, 'msg' => ''];
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $out['msg'] = 'Sessiya yenilənib, səhifəni yeniləyin.';
    elseif (!in_array($task['status'], ['aktiv', 'icrada'], true)) $out['msg'] = 'Tapşırıq artıq bitib və ya hələ aktiv deyil.';
    else {
        $do = (string)($_POST['do'] ?? ''); $did = (int)($_POST['id'] ?? 0);
        $own = d_one($conn, "SELECT d.id FROM $TD d JOIN $TB b ON b.id=d.baslik_id WHERE d.id=$did AND b.sifaris_id=$oid");
        if (!$own && !in_array($do, ['all', 'skip'], true)) $out['msg'] = 'Parça tapılmadı.';
        elseif (!in_array($do, ['done', 'undo', 'all', 'skip'], true)) $out['msg'] = 'Əməliyyat tanınmadı.';
        else {
            if ($task['status'] === 'aktiv') tk_action($conn, $tid, 'start', $actor, true);
            if ($do === 'done') $conn->query("UPDATE $TD SET pvs_status='done' WHERE id=$did");
            elseif ($do === 'undo') $conn->query("UPDATE $TD SET pvs_status='pending' WHERE id=$did");
            elseif ($do === 'all') $conn->query("UPDATE $TD d JOIN $TB b ON b.id=d.baslik_id SET d.pvs_status='done' WHERE b.sifaris_id=$oid AND $bandWhere AND COALESCE(d.pvs_status,'pending')<>'done'");
            $left = (int)(d_one($conn, "SELECT COUNT(*) AS n FROM $TD d JOIN $TB b ON b.id=d.baslik_id WHERE b.sifaris_id=$oid AND $bandWhere AND COALESCE(d.pvs_status,'pending')<>'done'")['n'] ?? 0);
            $out = ['ok' => true, 'left' => $left, 'all_done' => false];
            if ($left === 0) {
                pv_old_status($conn, $oid, $type);
                [$ok2, $m2] = tk_action($conn, $tid, 'finish', $actor, true);
                $out['all_done'] = true; $out['next'] = $back;
                $_SESSION[$kiosk ? 'st_flash' : 'tk_flash'] = [$ok2, $typeAd . ' PVS tamamlandı. ' . ($ok2 ? 'Tapşırıq bitdi, növbəti addım açıldı.' : $m2)];
            }
        }
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE); exit;
}

/* ---------- parçalar + hesabatdan dəqiq band tərəfləri ---------- */
$all = d_rows($conn, "SELECT d.id, d.baslik_id, b.hesabat_id, d.$MC AS material, d.en_mm, d.uzun_mm, d.miqdar, d.kenar_band, d.qeyd,
    COALESCE(d.status,'pending') AS status, COALESCE(d.pvs_status,'pending') AS pvs FROM $TD d JOIN $TB b ON b.id=d.baslik_id WHERE b.sifaris_id=$oid ORDER BY d.baslik_id ASC, d.id ASC");
$idx = []; $cache = []; $rows = []; $noBand = 0;
foreach ($all as $r) {
    $bk = (int)$r['baslik_id']; $i = $idx[$bk] = ($idx[$bk] ?? -1) + 1;
    $v = (int)$r['kenar_band'];
    if ($v <= 0 || $v === 100) { $noBand++; continue; }
    $sides = null;
    $hid = (int)$r['hesabat_id'];
    if ($hid > 0 && d_table($conn, 'hesabatlar')) {
        if (!isset($cache[$hid])) $cache[$hid] = json_decode((string)(d_one($conn, "SELECT data_json FROM hesabatlar WHERE id=$hid")['data_json'] ?? '[]'), true) ?: [];
        $b = $cache[$hid][$i]['band'] ?? null;
        if (is_array($b)) $sides = ['q1' => !empty($b['q1']), 'q2' => !empty($b['q2']), 'u1' => !empty($b['u1']), 'u2' => !empty($b['u2'])];
    }
    $exact = $sides !== null;
    if ($exact && !($sides['q1'] || $sides['q2'] || $sides['u1'] || $sides['u2'])) { $noBand++; continue; }
    if (!$sides) { // dəqiq tərəf yoxdur: saya görə təxmini
        if ($v >= 100) { $c = $v - 100; $q = intdiv($c, 10); $u = $c % 10; } elseif ($v >= 10) { $q = intdiv($v, 10); $u = $v % 10; } else { $q = 0; $u = 0; }
        $sides = ['q1' => $q >= 1, 'q2' => $q >= 2, 'u1' => $u >= 1, 'u2' => $u >= 2];
    }
    if ($v !== 1 && !($sides['q1'] || $sides['q2'] || $sides['u1'] || $sides['u2'])) { $noBand++; continue; }
    $rows[] = ['id' => (int)$r['id'], 'n' => count($rows) + 1, 'en' => (int)$r['en_mm'], 'uz' => (int)$r['uzun_mm'], 'mq' => max(1, (int)$r['miqdar']), 's' => $sides, 'exact' => $exact,
        'any' => $sides['q1'] || $sides['q2'] || $sides['u1'] || $sides['u2'], 'mat' => (string)$r['material'], 'note' => (string)$r['qeyd'], 'cut' => $r['status'] === 'done', 'done' => $r['pvs'] === 'done'];
}
$imgs = d_table($conn, 'sifaris_sekiller') ? array_column(d_rows($conn, "SELECT sekil FROM sifaris_sekiller WHERE sifaris_id=$oid ORDER BY id ASC LIMIT 30"), 'sekil') : [];
$mats = array_values(array_unique(array_filter(array_map(fn($r) => trim($r['mat']), $rows))));
$specs = []; foreach (['en' => 'En', 'derinlik' => 'Dər.', 'hundurluk' => 'Hünd.'] as $k => $l) if ((float)($task[$k] ?? 0) > 0) $specs[] = $l . ' ' . rtrim(rtrim(number_format((float)$task[$k], 1, '.', ''), '0'), '.');
$readonly = !in_array($task['status'], ['aktiv', 'icrada'], true);
?><!DOCTYPE html>
<html lang="az"><head><meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= axca_h($typeAd) ?> PVS · <?= axca_h($task['kod']) ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
<style>
*{box-sizing:border-box}
body{margin:0;background:#eef2f7;color:#0f172a;font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;font-size:17px}
.top{position:sticky;top:0;z-index:5;background:#0f172a;color:#fff;padding:12px 18px}
.top .l1{display:flex;gap:12px;align-items:center;flex-wrap:wrap}.top h1{margin:0;font-size:21px}.top a{color:#cbd5e1;text-decoration:none}
.bar{height:12px;background:#334155;border-radius:99px;overflow:hidden;margin-top:10px}.bar>div{height:100%;background:#22c55e;transition:width .3s}
.top .cnt{margin-left:auto;font-size:18px;color:#cbd5e1}.top .cnt b{color:#fff;font-size:24px}
.wrap{max-width:1250px;margin:0 auto;padding:16px 16px 60px;display:grid;gap:14px}
.card{background:#fff;border:1px solid #dbe3ee;border-radius:14px;padding:14px}
.card h2{margin:0 0 10px;font-size:17px}
.muted{color:#64748b}
.piece{display:grid;grid-template-columns:180px 1fr auto;gap:16px;align-items:center;padding:12px;border:2px solid #e2e8f0;border-radius:14px;margin-bottom:10px;background:#fff}
@media(max-width:760px){.piece{grid-template-columns:1fr}}
.piece.done{background:#ecfdf3;border-color:#86efac;opacity:.7}
.piece svg{display:block;margin:0 auto}
.no{display:inline-grid;place-items:center;width:34px;height:34px;border-radius:50%;background:#e0efff;color:#1757ac;font-weight:800;margin-right:8px;vertical-align:middle}
.size{font-size:30px;font-weight:900}.size small{font-size:16px;font-weight:700;color:#64748b}
.qty{display:inline-block;background:#0f172a;color:#fff;border-radius:10px;padding:2px 12px;font-size:22px;font-weight:800;margin-left:8px;vertical-align:3px}
.tag{display:inline-block;border-radius:999px;padding:4px 12px;font-size:15px;font-weight:700;margin:5px 6px 0 0}
.t-b{background:#dbeafe;color:#1e40af}.t-m{background:#fef3c7;color:#92400e}.t-n{background:#f1f5f9;color:#64748b}.t-w{background:#ffedd5;color:#9a3412}
.btn{border:0;border-radius:12px;padding:16px 22px;font:inherit;font-weight:800;cursor:pointer;background:#16a34a;color:#fff;font-size:20px;min-width:170px}
.btn.o{background:#e2e8f0;color:#334155;min-width:0;padding:10px 14px;font-size:15px}
.chips{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:10px}.chip{border:2px solid #cbd5e1;background:#f8fafc;border-radius:999px;padding:6px 14px;font-weight:700;cursor:pointer;font-size:15px}.chip.on{background:#0f172a;color:#fff;border-color:#0f172a}
.imgs{display:flex;gap:8px;flex-wrap:wrap}.imgs img{width:100px;height:100px;object-fit:cover;border-radius:10px;border:1px solid #e2e8f0;cursor:pointer}
.warn{background:#fff4e5;color:#7a4b00;border:1px solid #f2c27a;padding:12px;border-radius:10px}
#lb{position:fixed;inset:0;background:rgba(0,0,0,.85);display:none;place-items:center;z-index:50}#lb img{max-width:94vw;max-height:92vh;border-radius:10px}
#toast{position:fixed;left:50%;bottom:20px;transform:translateX(-50%);background:#0f172a;color:#fff;padding:12px 22px;border-radius:12px;display:none;z-index:60;font-weight:700}
.legend{display:flex;gap:16px;flex-wrap:wrap;font-size:14px;color:#475569;align-items:center}
.legend i{display:inline-block;width:26px;height:8px;border-radius:4px;vertical-align:middle;margin-right:6px}
</style></head><body>
<div class="top">
  <div class="l1"><a href="<?= axca_h($back) ?>"><i class="bi bi-arrow-left"></i> Geri</a>
    <h1>🧵 <?= axca_h($typeAd) ?> PVS (kənar band) · sifariş <?= axca_h($task['kod']) ?></h1>
    <span class="cnt"><b id="dn">0</b> / <span id="tt">0</span> sıra hazır</span></div>
  <div class="bar"><div id="pb" style="width:0%"></div></div>
</div>
<div class="wrap">
  <div class="card">
    <b style="font-size:19px"><?= axca_h($task['pname'] !== '' ? $task['pname'] : 'Sifariş ' . $task['kod']) ?></b>
    <span class="muted"><?= $specs ? ' · ' . axca_h(implode(', ', $specs)) . ' sm' : '' ?></span>
    <?php if ($mats): ?><div><?php foreach ($mats as $m): ?><span class="tag t-m"><?= axca_h($m) ?></span><?php endforeach; ?></div><?php endif; ?>
    <div id="tot" class="muted" style="margin-top:8px"></div>
  </div>
<?php if (!$rows): ?>
  <div class="warn"><?= $all ? 'Bu sifarişdə kənar band (PVS) vurulacaq parça yoxdur.' : 'Bu sifariş üçün hələ kəsim siyahısı (hesabat) yoxdur.' ?>
    <?php if ($all && !$readonly): ?><div style="margin-top:10px"><button class="btn" id="skip" type="button"><i class="bi bi-check2-circle"></i> PVS lazım deyil, bitir</button></div><?php endif; ?></div>
<?php else: ?>
  <?php if ($readonly): ?><div class="warn"><?= $task['status'] === 'bitdi' ? 'Bu PVS artıq bitib, yalnız baxmaq mümkündür.' : 'Bu tapşırıq hələ aktiv deyil.' ?></div><?php endif; ?>
  <div class="card">
    <div class="legend"><span><i style="background:#257de0"></i>PVS vurulacaq tərəf</span><span><i style="background:#cbd5e1"></i>vurulmur</span><span>Üst/alt = <b>qısa</b> tərəflər (Q1, Q2), sol/sağ = <b>uzun</b> tərəflər (U1, U2)</span></div>
  </div>
  <div class="card">
    <h2>PVS vurulacaq parçalar</h2>
    <?php if (count($mats) > 1): ?><div class="chips" id="mchips"><span class="chip on" data-m="">Hamısı</span><?php foreach ($mats as $m): ?><span class="chip" data-m="<?= axca_h($m) ?>"><?= axca_h($m) ?></span><?php endforeach; ?></div><?php endif; ?>
    <div id="list"></div>
    <?php if (!$readonly): ?><div style="margin-top:12px"><button class="btn o" id="all" type="button"><i class="bi bi-check-all"></i> Hamısına PVS vuruldu</button></div><?php endif; ?>
  </div>
  <?php if ($imgs): ?><div class="card"><h2>Eskiz / şəkillər</h2><div class="imgs"><?php foreach ($imgs as $im): $u = 'uploads/orders/' . rawurlencode($im); ?><img src="<?= axca_h($u) ?>" alt="" data-big="<?= axca_h($u) ?>" loading="lazy"><?php endforeach; ?></div></div><?php endif; ?>
<?php endif; ?>
</div>
<div id="lb"><img src="" alt=""></div><div id="toast"></div>
<script>
(function(){
var ROWS=<?= json_encode($rows, JSON_UNESCAPED_UNICODE) ?>, RO=<?= $readonly ? 'true' : 'false' ?>;
var CSRF=<?= json_encode(axca_csrf()) ?>, T=<?= $tid ?>, S=<?= $sid ?>, K=<?= json_encode($key) ?>, BACK=<?= json_encode($back) ?>;
var $=function(i){return document.getElementById(i)};
function toast(m,ms){var t=$('toast');t.textContent=m;t.style.display='block';clearTimeout(t._h);t._h=setTimeout(function(){t.style.display='none'},ms||2200);}
function post(data,cb){
  var fd=new FormData();fd.append('csrf',CSRF);fd.append('t',T);fd.append('s',S);fd.append('k',K);for(var k in data)fd.append(k,data[k]);
  fetch(location.pathname,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json()}).then(cb).catch(function(){toast('Bağlantı xətası, yenidən cəhd edin',3000)});
}
var sk=$('skip');if(sk)sk.onclick=function(){if(!confirm('PVS lazım deyil, tapşırıq bitirilsin?'))return;post({do:'skip',id:0},function(res){if(!res.ok){toast(res.msg||'Xəta',3500);return;}toast('✅ Tamamlandı',1800);setTimeout(function(){location.href=res.next||BACK},1200);});};
if(!ROWS.length)return;
var filter='';
function piece(r){
  // qısa tərəf eni, uzun tərəf hündürlüyü: parça həmişə şaquli çəkilir (hesabat formasındakı kimi)
  var sh=Math.min(r.en,r.uz),lo=Math.max(r.en,r.uz),H=150,W=Math.max(54,Math.min(130,Math.round(H*sh/lo))),ox=26,oy=22,bw=7;
  var B='#257de0',G='#cbd5e1';
  function ln(x1,y1,x2,y2,on){return '<line x1="'+x1+'" y1="'+y1+'" x2="'+x2+'" y2="'+y2+'" stroke="'+(on?B:G)+'" stroke-width="'+(on?bw:2)+'" stroke-linecap="round"/>';}
  var x=ox,y=oy,svg='<svg width="'+(W+ox*2)+'" height="'+(H+oy*2+4)+'" viewBox="0 0 '+(W+ox*2)+' '+(H+oy*2+4)+'" style="font:700 11px system-ui">';
  svg+='<rect x="'+x+'" y="'+y+'" width="'+W+'" height="'+H+'" fill="#f1f5f9" rx="2"/>';
  svg+=ln(x,y,x+W,y,r.s.q1)+ln(x,y+H,x+W,y+H,r.s.q2)+ln(x,y,x,y+H,r.s.u1)+ln(x+W,y,x+W,y+H,r.s.u2);
  svg+='<text x="'+(x+W/2)+'" y="'+(y-7)+'" text-anchor="middle" fill="'+(r.s.q1?B:'#94a3b8')+'">Q1 · '+sh+'</text>';
  svg+='<text x="'+(x+W/2)+'" y="'+(y+H+17)+'" text-anchor="middle" fill="'+(r.s.q2?B:'#94a3b8')+'">Q2 · '+sh+'</text>';
  svg+='<text transform="translate('+(x-9)+','+(y+H/2)+') rotate(-90)" text-anchor="middle" fill="'+(r.s.u1?B:'#94a3b8')+'">U1 · '+lo+'</text>';
  svg+='<text transform="translate('+(x+W+17)+','+(y+H/2)+') rotate(90)" text-anchor="middle" fill="'+(r.s.u2?B:'#94a3b8')+'">U2 · '+lo+'</text>';
  if(r.s.q1||r.s.q2||r.s.u1||r.s.u2)svg+='<text x="'+(x+W/2)+'" y="'+(y+H/2+4)+'" text-anchor="middle" fill="#64748b" font-size="12">PVS</text>';
  return svg+'</svg>';
}
function names(r){var a=[];if(r.s.q1)a.push('Qısa 1 (üst)');if(r.s.q2)a.push('Qısa 2 (alt)');if(r.s.u1)a.push('Uzun 1 (sol)');if(r.s.u2)a.push('Uzun 2 (sağ)');return a;}
function meters(r){var sh=Math.min(r.en,r.uz),lo=Math.max(r.en,r.uz);return ((r.s.q1?sh:0)+(r.s.q2?sh:0)+(r.s.u1?lo:0)+(r.s.u2?lo:0))*r.mq/1000;}
function esc(s){return String(s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]})}
function render(){
  var done=0,tot=ROWS.length,left=0,h='',m=0,ml=0;
  ROWS.forEach(function(r){if(r.done)done++;else{left++;ml+=meters(r);}m+=meters(r);});
  ROWS.filter(function(r){return !filter||r.mat===filter}).sort(function(a,b){return (a.done-b.done)||(a.n-b.n)}).forEach(function(r){
    var nm=names(r);
    h+='<div class="piece'+(r.done?' done':'')+'"><div>'+piece(r)+'</div><div>'+(r.note?'<div style="font-size:19px;font-weight:800;margin-bottom:4px">'+esc(r.note)+'</div>':'')+'<span class="no">'+r.n+'</span><span class="size">'+r.en+' × '+r.uz+' <small>mm</small><span class="qty">× '+r.mq+'</span></span>'
      +'<div>'+nm.map(function(x){return '<span class="tag t-b">'+x+'</span>'}).join('')+(r.exact?'':'<span class="tag t-w">tərəflər təxminidir</span>')+'</div>'
      +'<div><span class="tag t-n">band '+meters(r).toFixed(2)+' m</span>'+(r.mat?'<span class="tag t-m">'+esc(r.mat)+'</span>':'')+(r.cut?'':'<span class="tag t-w">kəsim işarələnməyib</span>')+'</div></div><div>'
      +(RO?(r.done?'<span class="tag t-b">✔ Vurulub</span>':''):(r.done?'<button class="btn o" data-undo="'+r.id+'">Geri al</button>':'<button class="btn" data-done="'+r.id+'"><i class="bi bi-check-lg"></i> PVS vuruldu</button>'))+'</div></div>';
  });
  $('list').innerHTML=h||'<div class="muted">Bu material üçün parça yoxdur.</div>';
  $('dn').textContent=done;$('tt').textContent=tot;$('pb').style.width=(tot?Math.round(done/tot*100):0)+'%';
  $('tot').textContent='Cəmi band: '+m.toFixed(1)+' m · qalan: '+ml.toFixed(1)+' m';
}
function act(id,what){
  post({do:what,id:id},function(res){
    if(!res.ok){toast(res.msg||'Xəta',3500);return;}
    ROWS.forEach(function(r){if(r.id==id)r.done=(what==='done');});render();
    if(res.all_done){toast('✅ PVS tamamlandı! Növbəti addım açıldı.',2500);setTimeout(function(){location.href=res.next||BACK},1800);}
  });
}
$('list').addEventListener('click',function(e){var b=e.target.closest('button');if(!b)return;if(b.dataset.done)act(b.dataset.done,'done');else if(b.dataset.undo)act(b.dataset.undo,'undo');});
var ab=$('all');if(ab)ab.onclick=function(){if(!confirm('Bütün qalan parçalara PVS vuruldu sayılsın və tapşırıq bitirilsin?'))return;
  post({do:'all',id:0},function(res){if(!res.ok){toast(res.msg||'Xəta',3500);return;}ROWS.forEach(function(r){r.done=true});render();toast('✅ PVS tamamlandı!',2500);setTimeout(function(){location.href=res.next||BACK},1500);});};
var mc=$('mchips');if(mc)mc.addEventListener('click',function(e){var c=e.target.closest('.chip');if(!c)return;filter=c.dataset.m;mc.querySelectorAll('.chip').forEach(function(x){x.classList.toggle('on',x===c)});render();});
document.querySelectorAll('[data-big]').forEach(function(i){i.onclick=function(){var lb=$('lb');lb.firstElementChild.src=i.dataset.big;lb.style.display='grid';};});
$('lb').onclick=function(){this.style.display='none'};
render();
})();
</script>
</body></html>
