<?php
/**
 * metal_hesabat.php - metal hesabatı (köhnə metal_hesabat_gonder.php əsasında, təkmil formada).
 * Profil + uzunluq + say + matkap (laminant bağlantısı üçün deşik) + bucaq + detal adı yazılır,
 * profil üzrə çubuq (6 m) hesabı və ümumi uzunluq göstərilir.
 * Göndərəndə: hesabatlar (data_json) + köhnə is_emri/is_emri_detallar (köhnə metal kəsim paneli oxuya bilsin),
 * sifariş statusu "metal kəsim tələb olunur", tapşırıq bitir.
 * Giriş: monitor (metal_hesabat.php?t=&s=&k=) və ya giriş etmiş istifadəçi (metal_hesabat.php?t=).
 */
require_once __DIR__ . '/inc/auth_guard.php';
axca_guard_session();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/tasks_lib.php';
require_once __DIR__ . '/inc/status_lib.php';

$tid = (int)($_GET['t'] ?? ($_POST['t'] ?? 0));
$sid = (int)($_GET['s'] ?? ($_POST['s'] ?? 0)); $key = (string)($_GET['k'] ?? ($_POST['k'] ?? ''));
function mh_die(string $m): void { http_response_code(403); echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><body style="font-family:system-ui;background:#0f172a;color:#fff;display:grid;place-items:center;height:100vh;text-align:center"><div><h2>' . htmlspecialchars($m) . '</h2></div></body>'; exit; }
tk_ensure($conn);
$task = d_one($conn, "SELECT t.*, s.sifaris_id AS kod, s.musteri_adi, s.aciqlama, s.en, s.derinlik, s.hundurluk, s.metal_rengi, s.laminant_rengi,
        COALESCE(NULLIF(s.custom_product_name,''), '') AS pname FROM sifaris_tapshiriq t JOIN sifarisler s ON s.id=t.sifaris_id WHERE t.id=$tid");
if (!$task) mh_die('Tapşırıq tapılmadı.');
if ((string)$task['nov'] !== 'metal_hesabat') mh_die('Bu tapşırıq metal hesabatı deyil.');

$actor = 0; $back = 'tapshiriqlar.php'; $kiosk = false;
if ($key !== '') {
    $st = st_all($conn)[$sid] ?? null;
    if (!$st || !(int)$st['aktiv'] || !hash_equals((string)$st['token'], $key) || (int)$task['stansiya_id'] !== $sid) mh_die('Bu link etibarsızdır.');
    $kiosk = true; $back = 'stansiya.php?s=' . $sid . '&k=' . urlencode($key);
    $pin = !empty($_SESSION['st_pin'][$sid]) && time() - (int)$_SESSION['st_pin'][$sid]['t'] < 36000 ? (int)$_SESSION['st_pin'][$sid]['u'] : 0;
    $actor = $pin > 0 ? $pin : (int)st_current($conn, $sid)['uid'];
    if ($actor <= 0) mh_die('Masada usta yoxdur. Monitorda PIN ilə daxil olun.');
} else {
    axca_require_login();
    $actor = (int)$_SESSION['user_id'];
    $isStaff = in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true);
    if (!tk_can_act($conn, $task, $actor, $isStaff)) mh_die('Bu tapşırıq sizə aid deyil.');
}
$readonly = !in_array($task['status'], ['aktiv', 'icrada'], true);
$PROFILES = ['20x20', '25x25', '30x30', '40x20', '40x40', '50x25', '50x50', '60x40', '80x40', 'Boru Ø25', 'Boru Ø32', 'Künc 30x30', 'Dəmir lent 30x4', 'Diger'];
$postErr = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $postErr = 'Sessiya yenilənib, səhifəni yeniləyib yenidən göndərin (yazdıqlarınız qaralamada saxlanıb).';
    elseif ($readonly) $postErr = 'Bu tapşırıq artıq bitib və ya hələ sırası çatmayıb.';
    else {
        $raw = json_decode((string)($_POST['items'] ?? '[]'), true); $items = [];
        if (is_array($raw)) foreach (array_slice($raw, 0, 300) as $r) {
            $pf = mb_substr(trim((string)($r['profil'] ?? '')), 0, 40); $mm = (int)round((float)($r['uz'] ?? 0) * 10); $ad = (int)($r['adet'] ?? 0);
            if ($pf === '' || $mm < 1 || $mm > 12000 || $ad < 1 || $ad > 999) continue;
            $items[] = ['profil' => $pf, 'uzunluq_mm' => $mm, 'uzunluk' => (int)round($mm / 10), 'adet' => $ad, 'matkap' => !empty($r['matkap']) ? 1 : 0,
                'cubuq_mm' => max(500, min(12000, (int)($r['blen'] ?? 6000))), 'mishar_mm' => max(0, min(20, (int)($r['kerf'] ?? 3))), 'bucaq' => ((string)($r['bucaq'] ?? '90')) === '45' ? 45 : 90, 'qeyd' => mb_substr(trim((string)($r['q'] ?? '')), 0, 200)];
        }
        $qeyd = mb_substr(trim((string)($_POST['qeyd'] ?? '')), 0, 1000); $oid = (int)$task['sifaris_id'];
        if (!$items) $postErr = 'Ən azı bir kəsim sətri əlavə edin.';
        elseif (!d_table($conn, 'hesabatlar') || !d_table($conn, 'hesabat_bolmeleri')) $postErr = 'Hesabat cədvəlləri bazada tapılmadı.';
        else {
            $bq = d_one($conn, "SELECT id FROM hesabat_bolmeleri WHERE slug IN ('metal','metal_hesabat') OR LOWER(ad) LIKE '%metal%' ORDER BY id LIMIT 1");
            if (!$bq) { $conn->query("INSERT INTO hesabat_bolmeleri (ad, slug, aktiv) VALUES ('Metal', 'metal', 1)"); $bolme = (int)$conn->insert_id; } else $bolme = (int)$bq['id'];
            $json = json_encode($items, JSON_UNESCAPED_UNICODE);
            $ins = $conn->prepare('INSERT INTO hesabatlar (sifaris_id, bolme_id, user_id, data_json, qeyd) VALUES (?,?,?,?,?)');
            if (!$ins || !$bolme) $postErr = 'Hesabat yazıla bilmədi.';
            else { $ins->bind_param('iiiss', $oid, $bolme, $actor, $json, $qeyd); if (!$ins->execute()) $postErr = 'Hesabat yazıla bilmədi: ' . $ins->error; $ins->close(); }
            if ($postErr === '') {
                /* köhnə metal kəsim paneli üçün: is_emri + is_emri_detallar (eyni sifarişin əvvəlki yarımçıq metal_kesim sətri təkrar yazılmır) */
                if (d_table($conn, 'is_emri') && d_table($conn, 'is_emri_detallar') && d_col($conn, 'is_emri_detallar', 'profil')) {
                    $ie = $conn->prepare("INSERT INTO is_emri (sifaris_id, usta_id, nov, qeyd, tarix) VALUES (?, ?, 'metal_kesim', ?, NOW())");
                    if ($ie) {
                        $ie->bind_param('iis', $oid, $actor, $qeyd);
                        if ($ie->execute()) {
                            $eid = (int)$ie->insert_id;
                            foreach (['status', 'tamamlandi', 'done', 'bitdi'] as $c0) if (d_col($conn, 'is_emri', $c0)) $conn->query("UPDATE is_emri SET `$c0`=0 WHERE id=$eid");
                            $hasSt = d_col($conn, 'is_emri_detallar', 'metal_kesim_status');
                            $dq = $conn->prepare('INSERT INTO is_emri_detallar (is_emri_id, sifaris_id, profil, uzunluq, adet, matkap' . ($hasSt ? ", metal_kesim_status" : '') . ') VALUES (?,?,?,?,?,?' . ($hasSt ? ", 'gonderildi_metal_kesim'" : '') . ')');
                            if ($dq) { foreach ($items as $it) { $pf = $it['profil']; $uz = (int)$it['uzunluk']; $ad = (int)$it['adet']; $mk = (int)$it['matkap']; $dq->bind_param('iisiii', $eid, $oid, $pf, $uz, $ad, $mk); $dq->execute(); } $dq->close(); }
                        }
                        $ie->close();
                    }
                }
                ss_set($conn, $oid, 'metal_kesim');
                if ($task['status'] === 'aktiv') tk_action($conn, $tid, 'start', $actor, true);
                [$ok2, $msg2] = tk_action($conn, $tid, 'finish', $actor, true);
                $n = array_sum(array_column($items, 'adet'));
                $_SESSION[$kiosk ? 'st_flash' : 'tk_flash'] = [true, 'Metal hesabatı göndərildi: ' . count($items) . ' sıra, ' . $n . ' parça. ' . ($ok2 ? 'Tapşırıq bitdi.' : $msg2)];
                header('Location: ' . $back); exit;
            }
        }
    }
}
$prev = d_table($conn, 'hesabatlar') && d_table($conn, 'hesabat_bolmeleri') ? d_rows($conn, "SELECT h.yaradildi_at FROM hesabatlar h JOIN hesabat_bolmeleri b ON b.id=h.bolme_id WHERE h.sifaris_id=" . (int)$task['sifaris_id'] . " AND (b.slug IN ('metal','metal_hesabat') OR LOWER(b.ad) LIKE '%metal%') ORDER BY h.id DESC") : [];
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$specs = []; foreach (['en' => 'En', 'derinlik' => 'Dər.', 'hundurluk' => 'Hünd.'] as $k => $l) if ((float)($task[$k] ?? 0) > 0) $specs[] = $l . ' ' . rtrim(rtrim(number_format((float)$task[$k], 1, '.', ''), '0'), '.');
?><!DOCTYPE html>
<html lang="az"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Metal hesabat</title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
<style>
*{box-sizing:border-box}body{margin:0;background:#eef2f7;color:#0f172a;font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;font-size:16px}
.top{position:sticky;top:0;z-index:5;display:flex;gap:12px;align-items:center;flex-wrap:wrap;padding:12px 18px;background:#0f172a;color:#fff}.top h1{margin:0;font-size:20px}.top a{color:#cbd5e1;text-decoration:none}
.top .sum{margin-left:auto;display:flex;gap:18px;flex-wrap:wrap;font-size:14px;color:#cbd5e1}.top .sum b{color:#fff;font-size:18px;display:block}
.wrap{max-width:1200px;margin:0 auto;padding:16px 16px 90px;display:grid;gap:14px}.card{background:#fff;border:1px solid #dbe3ee;border-radius:14px;padding:16px}.card h2{margin:0 0 10px;font-size:17px}
.grid2{display:grid;grid-template-columns:minmax(320px,1fr) minmax(320px,1.3fr);gap:14px}@media(max-width:860px){.grid2{grid-template-columns:1fr}}
label.l{display:block;font-size:13px;font-weight:700;color:#475569;margin:10px 0 4px}
input,select,textarea{width:100%;font:inherit;padding:11px 12px;border:1px solid #cbd5e1;border-radius:10px;background:#fff}input[type=checkbox]{width:auto}
.row{display:flex;gap:10px;flex-wrap:wrap}.row>div{flex:1;min-width:110px}
.chips{display:flex;gap:6px;flex-wrap:wrap;margin-top:6px}.chip{border:1px solid #cbd5e1;background:#f8fafc;border-radius:999px;padding:6px 12px;font-size:14px;cursor:pointer;user-select:none}.chip.on{background:#2563eb;border-color:#2563eb;color:#fff;font-weight:700}
.btn{display:inline-flex;align-items:center;gap:8px;border:0;border-radius:12px;padding:12px 18px;font:inherit;font-weight:800;cursor:pointer;color:#fff;background:#2563eb}.btn.g{background:#16a34a}.btn.o{background:#fff;color:#0f172a;border:1px solid #cbd5e1}.btn.r{background:#fee2e2;color:#991b1b}.btn.sm{padding:6px 10px;font-size:14px}.btn.xl{padding:15px 24px;font-size:18px}
table{width:100%;border-collapse:collapse}td,th{padding:6px 4px;text-align:left;border-bottom:1px solid #eef2f7}th{font-size:12px;color:#64748b}td input,td select{padding:7px 8px;width:auto}
.err{background:#fdecea;color:#7f1d1d;border:1px solid #f5b5b0;padding:12px;border-radius:10px;font-weight:600}.warn{background:#fff8e6;border:1px solid #f2d27a;color:#5c4400;padding:10px 12px;border-radius:10px}.muted{color:#64748b}
.pill{display:inline-block;background:#e0efff;color:#1757ac;border-radius:999px;padding:2px 10px;font-size:13px;font-weight:700}
.bar{height:14px;border-radius:7px;background:#e2e8f0;overflow:hidden;display:flex}.bar i{display:block;height:100%;border-right:2px solid #fff}.sticky{position:fixed;left:0;right:0;bottom:0;background:#fff;border-top:1px solid #dbe3ee;padding:12px 18px;display:flex;gap:12px;align-items:center;flex-wrap:wrap;z-index:6}
</style></head><body>
<div class="top"><a href="<?= $h($back) ?>">← Geri</a><h1>Metal hesabat · sifariş <?= $h($task['kod']) ?></h1>
  <div class="sum"><div><b id="sP">0</b>parça</div><div><b id="sM">0</b>m ümumi</div><div><b id="sB">0</b>çubuq (<span id="bl">6</span> m)</div><div><b id="sD">0</b>matkap</div></div></div>
<div class="wrap">
<?php if ($postErr !== ''): ?><div class="err"><?= $h($postErr) ?></div><?php endif; ?>
<div class="card"><b style="font-size:18px"><?= $h($task['pname'] !== '' ? $task['pname'] : 'Sifariş ' . $task['kod']) ?></b>
  <span class="muted"><?= $specs ? ' · ' . $h(implode(', ', $specs)) . ' sm' : '' ?><?= trim((string)$task['metal_rengi']) !== '' ? ' · metal rəngi: ' . $h($task['metal_rengi']) : '' ?><?= trim((string)$task['laminant_rengi']) !== '' ? ' · laminant: ' . $h($task['laminant_rengi']) : '' ?></span>
  <?php if (trim((string)$task['aciqlama']) !== ''): ?><details open style="margin-top:8px"><summary class="muted" style="cursor:pointer">Sifariş qeydi</summary><div style="white-space:pre-wrap;margin-top:6px"><?= $h(trim((string)$task['aciqlama'])) ?></div></details><?php endif; ?>
  <?php if ($prev): ?><div class="warn" style="margin-top:10px">Bu sifariş üçün artıq <?= count($prev) ?> metal hesabatı göndərilib (son: <?= $h(substr((string)$prev[0]['yaradildi_at'], 0, 16)) ?>). Yenisi əlavə hesabat kimi yazılır.</div><?php endif; ?></div>
<?php if ($readonly): ?><div class="warn">Bu tapşırıq <?= $task['status'] === 'bitdi' ? 'artıq bitib' : 'hələ aktiv deyil' ?>, hesabat göndərmək olmur.</div>
<?php else: ?>
<div class="grid2">
  <div class="card"><h2>1. Kəsim əlavə et</h2>
    <label class="l">Profil / boru növü</label>
    <div class="chips" id="pchips"><?php foreach ($PROFILES as $p): ?><span class="chip" data-p="<?= $h($p) ?>"><?= $h($p === 'Diger' ? 'Digər / xüsusi' : $p) ?></span><?php endforeach; ?></div>
    <input id="pcustom" placeholder="Xüsusi profil (məs. 35x35x2)" style="margin-top:8px;display:none" maxlength="40">
    <div class="row" style="margin-top:6px"><div><label class="l">Uzunluq (sm)</label><input id="uz" type="number" step="0.1" min="0.1" inputmode="decimal"></div><div><label class="l">Say</label><input id="ad" type="number" min="1" value="1" inputmode="numeric"></div></div>
    <div class="row"><div><label class="l">Kəsmə bucağı</label><select id="bucaq"><option value="90">Düz (90°)</option><option value="45">45° (künc)</option></select></div><div><label class="l">Detal adı (məs. ayaq, çərçivə)</label><input id="qn" maxlength="200"></div></div>
    <label style="display:flex;gap:8px;align-items:center;margin-top:12px;font-weight:600"><input type="checkbox" id="mk"> Matkapla deşik lazımdır (laminant bağlantısı üçün)</label>
    <div class="muted" style="font-size:12px;margin-top:4px">Növbəti sətir üçün profil və seçimlər yadda qalır. Enter ilə əlavə edin.</div>
    <div style="margin-top:12px"><button class="btn g xl" type="button" id="add"><i class="bi bi-plus-lg"></i> Əlavə et (Enter)</button></div>
    <div id="vmsg" class="muted" style="margin-top:8px;font-size:14px"></div>
    <h2 style="margin-top:18px">Çubuq hesabı</h2>
    <div class="row" style="align-items:flex-end"><div style="max-width:170px"><label class="l">Standart çubuq (m)</label><select id="blen"><option value="6000" selected>6 m</option><option value="3000">3 m</option><option value="12000">12 m</option></select></div><div style="max-width:150px"><label class="l">Mişar (mm)</label><input id="kerf" type="number" min="0" max="10" value="3"></div></div>
    <div id="bars" style="margin-top:10px"></div>
  </div>
  <div class="card"><h2>2. Kəsim siyahısı <span class="pill" id="cnt">0</span> <button class="btn r sm" type="button" id="clear" style="float:right">Hamısını sil</button></h2>
    <div style="overflow-x:auto"><table><thead><tr><th>№</th><th>Profil</th><th>Uzun (sm)</th><th>Say</th><th>Bucaq</th><th>Matkap</th><th>Detal adı</th><th></th></tr></thead><tbody id="tb"></tbody></table></div>
    <div id="empty" class="muted" style="padding:20px;text-align:center">Hələ kəsim yoxdur. Soldan profili seçib uzunluğu yazın.</div></div>
</div>
<form method="post" id="f" class="card"><input type="hidden" name="csrf" value="<?= $h(axca_csrf()) ?>"><input type="hidden" name="t" value="<?= $tid ?>"><input type="hidden" name="s" value="<?= $sid ?>"><input type="hidden" name="k" value="<?= $h($key) ?>"><input type="hidden" name="items" id="items">
  <label class="l">Ümumi qeyd (istəyə bağlı)</label><textarea name="qeyd" id="qeyd" rows="2" maxlength="1000"></textarea></form>
<div class="sticky"><span class="muted" id="draftmsg"></span><span style="margin-left:auto"></span><button class="btn r sm" type="button" id="draftdel" style="display:none">Qaralamanı sil</button><button class="btn g xl" type="button" id="send"><i class="bi bi-send-check"></i> Hesabatı göndər və tapşırığı bitir</button></div>
<?php endif; ?>
</div>
<?php if (!$readonly): ?>
<script>
(function(){
var KEY='mh_draft_<?= $tid ?>',rows=[],prof='',$=function(i){return document.getElementById(i)};
function esc(s){return String(s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]})}
function curProf(){return prof==='Diger'?$('pcustom').value.trim():prof;}
document.querySelectorAll('#pchips .chip').forEach(function(c){c.onclick=function(){prof=c.dataset.p;document.querySelectorAll('#pchips .chip').forEach(function(x){x.classList.toggle('on',x===c)});$('pcustom').style.display=prof==='Diger'?'block':'none';if(prof==='Diger')$('pcustom').focus();else $('uz').focus();};});
function bars(){
  var L=+$('blen').value||6000,kf=Math.max(0,+$('kerf').value||0),by={};
  rows.forEach(function(r){var k=r.profil;(by[k]=by[k]||[]);for(var i=0;i<r.adet&&by[k].length<5000;i++)by[k].push(Math.round(r.uz*10));});
  var html='',tot=0;
  Object.keys(by).forEach(function(k){
    var list=by[k].sort(function(a,b){return b-a}),bins=[],big=0;
    list.forEach(function(p){if(p>L){big++;return;}var ok=false;for(var i=0;i<bins.length;i++){if(bins[i].left>=p+kf){bins[i].left-=p+kf;bins[i].p.push(p);ok=true;break;}}if(!ok)bins.push({left:L-p-kf,p:[p]});});
    tot+=bins.length;
    html+='<div style="margin-bottom:10px"><b>'+esc(k)+'</b> · '+bins.length+' çubuq'+(big?' <span style="color:#b91c1c">('+big+' parça çubuqdan uzundur)</span>':'')+'<div class="muted" style="font-size:12px">qalıqlar: '+bins.map(function(b){return (Math.max(0,b.left)/1000).toFixed(2)+' m'}).join(' · ')+'</div>';
    bins.slice(0,12).forEach(function(b){var used=b.p.reduce(function(a,x){return a+x+kf},0);html+='<div class="bar" style="margin-top:3px" title="'+b.p.join(' + ')+'">'+b.p.map(function(x,i){return '<i style="width:'+((x+kf)/L*100)+'%;background:'+['#93c5fd','#86efac','#fde68a','#fca5a5','#c4b5fd'][i%5]+'"></i>'}).join('')+'</div>';});
    if(bins.length>12)html+='<div class="muted" style="font-size:12px">… və daha '+(bins.length-12)+' çubuq</div>';html+='</div>';});
  $('bars').innerHTML=html||'<span class="muted">Kəsim əlavə olunanda çubuq hesabı çıxacaq.</span>';
  $('sB').textContent=tot;$('bl').textContent=L/1000;
}
function totals(){var p=0,m=0,d=0;rows.forEach(function(r){p+=r.adet;m+=r.uz*r.adet/100;if(r.matkap)d+=r.adet;});return {p:p,m:m,d:d};}
function render(){
  var tb=$('tb');tb.innerHTML='';
  rows.forEach(function(r,i){var tr=document.createElement('tr');
    tr.innerHTML='<td>'+(i+1)+'</td><td><b>'+esc(r.profil)+'</b></td><td><input type="number" step="0.1" data-i="'+i+'" data-f="uz" value="'+r.uz+'" style="width:90px"></td><td><input type="number" data-i="'+i+'" data-f="adet" value="'+r.adet+'" style="width:70px"></td>'+
    '<td><select data-i="'+i+'" data-f="bucaq"><option value="90"'+(r.bucaq==90?' selected':'')+'>90°</option><option value="45"'+(r.bucaq==45?' selected':'')+'>45°</option></select></td><td><input type="checkbox" data-i="'+i+'" data-f="matkap"'+(r.matkap?' checked':'')+'></td>'+
    '<td><input type="text" data-i="'+i+'" data-f="q" value="'+esc(r.q||'')+'" style="width:130px"></td><td style="white-space:nowrap"><button type="button" class="btn o sm" data-dup="'+i+'" title="Kopyala">⧉</button> <button type="button" class="btn r sm" data-del="'+i+'">✕</button></td>';
    tb.appendChild(tr);});
  $('empty').style.display=rows.length?'none':'block';
}
$('tb').addEventListener('change',function(e){var t=e.target,i=t.dataset.i;if(i===undefined||!t.dataset.f)return;var f=t.dataset.f;
  if(f=='q')rows[i].q=t.value;else if(f=='matkap')rows[i].matkap=t.checked?1:0;else if(f=='bucaq')rows[i].bucaq=+t.value;else if(f=='uz')rows[i].uz=Math.max(0.1,parseFloat(t.value)||0.1);else rows[i].adet=Math.max(1,parseInt(t.value)||1);refresh(false);});
$('tb').addEventListener('click',function(e){var t=e.target.closest('button');if(!t)return;
  if(t.dataset.del!==undefined){rows.splice(+t.dataset.del,1);refresh();}else if(t.dataset.dup!==undefined){rows.splice(+t.dataset.dup+1,0,JSON.parse(JSON.stringify(rows[+t.dataset.dup])));refresh();}});
function refresh(full){if(full!==false)render();var t=totals();$('sP').textContent=t.p;$('sM').textContent=t.m.toFixed(1);$('sD').textContent=t.d;$('cnt').textContent=rows.length+' sıra';bars();save();}
function save(){try{localStorage.setItem(KEY,JSON.stringify({rows:rows,prof:prof,pc:$('pcustom').value,blen:$('blen').value,kerf:$('kerf').value,q:$('qeyd').value}));$('draftdel').style.display=rows.length?'inline-flex':'none';$('draftmsg').textContent=rows.length?'Qaralama avtomatik saxlanır':'';}catch(e){}}
function addRow(){
  var uz=parseFloat($('uz').value),ad=parseInt($('ad').value)||1,msg=$('vmsg'),p=curProf();
  if(!p){msg.style.color='#b91c1c';msg.textContent='Profil növünü seçin'+(prof==='Diger'?' və xüsusi adını yazın.':'.');return;}
  if(!uz||uz<=0){msg.style.color='#b91c1c';msg.textContent='Uzunluğu (sm) yazın.';$('uz').focus();return;}
  if(uz>1200){msg.style.color='#b91c1c';msg.textContent='Uzunluq çox böyükdür (santimetrlə yazın).';return;}
  rows.push({profil:p,uz:uz,adet:Math.max(1,ad),bucaq:+$('bucaq').value,matkap:$('mk').checked?1:0,q:$('qn').value.trim()});
  msg.style.color='#16a34a';msg.textContent='Əlavə olundu: '+p+' · '+uz+' sm × '+ad;$('uz').value='';$('ad').value=1;$('qn').value='';$('uz').focus();refresh();
}
$('add').onclick=addRow;['uz','ad','qn'].forEach(function(id,ix,arr){$(id).addEventListener('keydown',function(e){if(e.key==='Enter'){e.preventDefault();if(id==='qn')addRow();else $(arr[ix+1]).focus();}});});
$('blen').onchange=$('kerf').onchange=function(){refresh(false)};$('qeyd').oninput=save;$('pcustom').oninput=save;
$('clear').onclick=function(){if(rows.length&&confirm('Bütün sətirlər silinsin?')){rows=[];refresh();}};
$('draftdel').onclick=function(){if(confirm('Qaralama və bütün sətirlər silinsin?')){rows=[];try{localStorage.removeItem(KEY)}catch(e){};refresh();}};
$('send').onclick=function(){
  if(!rows.length){alert('Ən azı bir kəsim sətri əlavə edin.');return;}
  var t=totals();if(!confirm(rows.length+' sıra, cəmi '+t.p+' parça ('+t.m.toFixed(1)+' m) hesabatı göndərilsin və tapşırıq bitirilsin?'))return;
  var bl0=+$('blen').value||6000,kf0=Math.max(0,+$('kerf').value||0);$('items').value=JSON.stringify(rows.map(function(r){return Object.assign({},r,{blen:bl0,kerf:kf0});}));try{localStorage.removeItem(KEY)}catch(e){}$('f').submit();
};
try{var d=JSON.parse(localStorage.getItem(KEY)||'null');if(d&&d.rows&&d.rows.length){rows=d.rows;$('blen').value=d.blen||'6000';$('kerf').value=d.kerf||3;$('qeyd').value=d.q||'';if(d.prof){var c=document.querySelector('#pchips .chip[data-p="'+d.prof+'"]');if(c)c.click();$('pcustom').value=d.pc||'';}$('vmsg').textContent='Yarımçıq qaralama bərpa olundu ('+rows.length+' sıra).';}}catch(e){}
refresh();
})();
</script>
<?php endif; ?>
</body></html>
