<?php
/** anbar_qr.php - QR oxut: malın qalığı, giriş/çıxış; qəbul rejimi (?r=qebul: gələn mal → anbar / ustanovka); sayım rejimi (skan → say → növbəti), sonda fərqlər və qalığın düzəldilməsi. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_guard_session();
if (empty($_SESSION['user_id']) && preg_match('/^[MQD]-\d{1,8}$/', (string)($_GET['k'] ?? ''))) $_SESSION['giris_sonra'] = '/anbar_qr.php?k=' . $_GET['k'] . (preg_match('/^\d{1,9}$/', (string)($_GET['a'] ?? '')) ? '&a=' . $_GET['a'] : '');
$ajax = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
axca_require_login($ajax ? 'json' : 'redirect'); unset($_SESSION['giris_sonra']);
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/anbar_qr_lib.php';
require_once __DIR__ . '/inc/usta_lib.php';
$P = iz_require($conn, $ajax ? 'json' : 'redirect');
an_q_ensure($conn); $uid = (int)($_SESSION['user_id'] ?? 0);

if ($ajax) {
    header('Content-Type: application/json; charset=utf-8'); $out = fn($a) => print(json_encode($a, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) { $out(['ok' => false, 'msg' => 'Sessiya bitib, səhifəni yeniləyin.']); exit; }
    $a = (string)($_POST['act'] ?? ''); $kod = an_kod((string)($_POST['k'] ?? '')); $q = an_q($_POST['q'] ?? 0); $S = an_say_open($conn); $sid = (int)($S['id'] ?? 0);
    if ($a === 'find') {
        $it = an_item($conn, $kod); if (!$it) { $out(['ok' => false, 'msg' => $kod !== '' ? $kod . ' anbarda tapılmadı.' : 'Bu QR anbar etiketi deyil.']); exit; }
        if ($sid) { $r = d_one($conn, "SELECT sayilan FROM anbar_sayim_setir WHERE sayim_id=$sid AND kod='" . $conn->real_escape_string($it['kod']) . "'"); $it['sayilan'] = $r ? (float)$r['sayilan'] : null; }
        if (!empty($_POST['usta']) && $it['tip'] === 'M') { [$x, , $oid] = al_dest($conn, 'ust', (string)($_POST['sif'] ?? '')); if ($x !== '') { $out(['ok' => false, 'msg' => $x]); exit; } $it['ust'] = ['bal' => us_bal($conn, (int)$_POST['usta'], $oid, $it['id']), 'hazir' => us_hazir($conn, $oid, $it['id']), 'lazim' => $oid ? (float)(d_one($conn, "SELECT COALESCE(SUM(miqdar-verilen),0) q FROM sifaris_aksesuar WHERE status='gozleyir' AND miqdar>verilen AND sifaris_id=$oid AND material_id=" . $it['id'])['q'] ?? 0) : 0]; }
        $aid = preg_match('~[?&]a=(\d{1,9})(?=$|[&#])~', (string)($_POST['k'] ?? ''), $m) ? (int)$m[1] : (int)($_POST['a'] ?? 0); $it['aid'] = $aid;
        $it['yol'] = $it['tip'] === 'M' ? array_map('al_js', d_rows($conn, AL_SEL . "WHERE a.status='yolda' AND a.material_id=" . $it['id'] . " ORDER BY (a.id=$aid) DESC, a.sened='', a.id")) : [];   // gözlənilən alışları; etiketin öz sətri birinci
        if ($aid && !in_array($aid, array_column($it['yol'], 'id'), true)) $it['bitib'] = (string)(d_one($conn, "SELECT status FROM anbar_alis WHERE id=$aid AND material_id=" . $it['id'])['status'] ?? '');
        $out(['ok' => true, 'it' => $it]);
    } elseif ($a === 'gz') { $s = (string)($_POST['s'] ?? ''); $w = preg_match('/^A\d{12,18}$|^-$/', $s) ? " AND a.sened='" . ($s === '-' ? '' : $s) . "'" : ''; $out(['ok' => true, 'gz' => array_map('al_js', d_rows($conn, AL_SEL . "WHERE a.status='yolda'$w ORDER BY a.sened DESC, a.id LIMIT 600"))]);
    } elseif ($a === 'qebul') {
        [$x, $yer, $oid] = al_dest($conn, (string)($_POST['hara'] ?? ''), (string)($_POST['sif'] ?? '')); $r = $x !== '' ? [false, $x, 0] : al_qebul($conn, (int)($_POST['id'] ?? 0), $q, $yer, $oid, $yer === 'ust' ? (int)($_POST['usta'] ?? 0) : 0, !empty($_POST['artiq']), $uid); $out(['ok' => $r[0], 'msg' => $r[1], 'artiq' => $r[2]]);
    } elseif ($a === 'uver' || $a === 'uqay') {
        $it = an_item($conn, $kod); $u = (int)($_POST['usta'] ?? 0); [$x, , $oid] = al_dest($conn, 'ust', (string)($_POST['sif'] ?? '')); if (!$it || $it['tip'] !== 'M') $x = 'Bu etiket aksesuar deyil.'; elseif (!$u) $x = 'Əvvəl ustanı seçin.'; if ($x !== '') { $out(['ok' => false, 'msg' => $x]); exit; }
        $t = trim($it['ad'] . ' ' . $it['olcu']) . ', ' . an_fmt($q) . ' (' . iz_ad($conn, $u) . ')'; $r = $a === 'uver' ? iz_do($conn, 'ver', ['usta' => $u, 'oid' => $oid, 'L' => [[$it['id'], $q]]], 'Ustaya: ' . $t, $uid) : iz_do($conn, 'qay', ['usta' => $u, 'oid' => $oid, 'mid' => $it['id'], 'q' => $q, 'sebeb' => (string)($_POST['sebeb'] ?? '')], 'Ustadan qayıdır: ' . $t, $uid); $out(['ok' => $r[0], 'msg' => $r[1]]);
    } elseif ($a === 'ulist') { [$x, , $oid] = al_dest($conn, 'ust', (string)($_POST['sif'] ?? '')); $o = []; if ($x === '') foreach (us_uzerinde($conn, (int)($_POST['usta'] ?? 0)) as $S) foreach ($S as $k => $L) if ($k === $oid) foreach ($L as $r) $o[] = ['kod' => 'M-' . (int)$r['material_id'], 'n' => al_name($r), 'q' => (float)$r['q'], 'v' => an_vahid((string)$r['vahid'])]; $out(['ok' => true, 'l' => $o]);
    } elseif ($a === 'search') {
        $w = da_words((string)($_POST['t'] ?? '')); $o = [];
        if ($w) {
            foreach (d_rows($conn, 'SELECT id, ad, olcu, stok_say FROM materiallar ORDER BY ad') as $m) { $h = da_norm('M-' . $m['id'] . $m['ad'] . $m['olcu']); foreach ($w as $x) if (strpos($h, $x) === false) continue 2; $o[] = ['kod' => 'M-' . $m['id'], 'n' => trim($m['ad'] . ' ' . $m['olcu']), 's' => (float)$m['stok_say']]; if (count($o) >= 25) break; }
            foreach (d_rows($conn, "SELECT * FROM detal_anbar WHERE status='var' ORDER BY id DESC") as $d) { if (count($o) >= 40) break; $h = da_norm($d['kod'] . $d['ad'] . $d['material'] . da_size($d)); foreach ($w as $x) if (strpos($h, $x) === false) continue 2; $o[] = ['kod' => $d['kod'], 'n' => ($d['tip'] === 'qaliq' ? 'Qalıq' : $d['ad']) . ' · ' . $d['material'] . ' ' . da_size($d), 's' => (float)$d['say']]; }
        }
        $out(['ok' => true, 'l' => $o]);
    } elseif ($a === 'move') {
        $it = an_item($conn, $kod); $d = ($_POST['d'] ?? '') === 'cixis' ? -1 : 1; if (!$it) { $out(['ok' => false, 'msg' => 'Tapılmadı.']); exit; }
        if ($q <= 0) { $out(['ok' => false, 'msg' => 'Sayı yazın.']); exit; } $r = iz_do($conn, 'el', ['kod' => $it['kod'], 'd' => $d, 'q' => $q], ($d > 0 ? 'Əl ilə giriş: ' : 'Əl ilə çıxış: ') . trim($it['ad'] . ' ' . $it['olcu']) . ', ' . an_fmt($q), $uid);
        $out(['ok' => (bool)$r[0], 'msg' => (string)$r[1], 'it' => an_item($conn, $kod)]);
    } elseif ($a === 'yer') {
        $it = an_item($conn, $kod); $y = mb_substr(trim((string)($_POST['v'] ?? '')), 0, 80); if (!$it) { $out(['ok' => false, 'msg' => 'Tapılmadı.']); exit; }
        if ($it['tip'] === 'M') { $st = $conn->prepare('UPDATE materiallar SET yer=? WHERE id=?'); $st->bind_param('si', $y, $it['id']); $st->execute(); } else da_set($conn, $it['id'], 'yer', $y);
        $out(['ok' => true, 'msg' => 'Yer yazıldı.', 'it' => an_item($conn, $kod)]);
    } elseif ($a === 'start') { $S = an_say_start($conn, $uid); $out(['ok' => true, 'st' => an_say_state($conn, (int)$S['id']), 'sid' => (int)$S['id']]); }
    elseif ($a === 'state') $out(['ok' => true, 'sid' => $sid, 'st' => $sid ? an_say_state($conn, $sid) : null]);
    elseif ($a === 'say') { if (!$sid) { $out(['ok' => false, 'msg' => 'Sayım açıq deyil.']); exit; } if (!is_numeric(str_replace(',', '.', trim((string)($_POST['q'] ?? ''))))) { $out(['ok' => false, 'msg' => 'Sayı yazın.']); exit; } $r = an_say_set($conn, $sid, $kod, $q, !empty($_POST['plus']), $uid); $out(['ok' => $r[0], 'msg' => $r[1], 'st' => an_say_state($conn, $sid)]); }
    elseif ($a === 'unsay') { if ($sid) $conn->query("DELETE FROM anbar_sayim_setir WHERE sayim_id=$sid AND kod='" . $conn->real_escape_string($kod) . "'"); $out(['ok' => true, 'msg' => 'Sayımdan çıxarıldı.', 'st' => $sid ? an_say_state($conn, $sid) : null]); }
    elseif ($a === 'finish') { $r = iz_do($conn, 'sayim', ['id' => $sid, 'miss' => !empty($_POST['miss'])], 'Sayım bitdi, qalıqlar saydığım rəqəmlərə düzəlsin', $uid); $out(['ok' => $r[0], 'msg' => $r[1]]); }
    elseif ($a === 'cancel') { if ($sid) $conn->query("UPDATE anbar_sayim SET status='legv', bitdi=NOW() WHERE id=$sid AND status='aciq'"); $out(['ok' => true, 'msg' => 'Sayım ləğv olundu, qalıqlar dəyişmədi.']); }
    else $out(['ok' => false, 'msg' => 'Tanınmadı.']);
    exit;
}
$k0 = an_kod((string)($_GET['k'] ?? '')); $a0 = (int)($_GET['a'] ?? 0); $s0 = preg_match('/^A\d{12,18}$|^-$/', (string)($_GET['s'] ?? '')) ? (string)$_GET['s'] : ''; $r0 = in_array($_GET['r'] ?? '', ['qebul', 'usta'], true) ? (string)$_GET['r'] : ''; $us = us_users($conn);
$tar = d_rows($conn, "SELECT * FROM anbar_sayim WHERE status='bitdi' ORDER BY id DESC LIMIT 8");
axca_layout_start('Anbar: QR oxut və sayım', 'anbar'); an_nav('qr'); al_sif_list($conn);
?>
<style>
.qr{max-width:640px;margin:0 auto}.qr-v{position:relative;border-radius:16px;overflow:hidden;background:#0f172a;aspect-ratio:4/3;display:grid;place-items:center;color:#fff}.qr-v video{position:absolute;inset:0;width:100%;height:100%;object-fit:cover}.qr-v i.fr{position:absolute;inset:16% 24%;border:3px solid #fff;border-radius:18px;opacity:.85;pointer-events:none}.qr-v.hit i.fr{border-color:#22c55e;box-shadow:0 0 0 999px rgba(34,197,94,.25)}
.qr-v[hidden]{display:none}.qr-v .bg{z-index:2;padding:16px 26px;font-size:17px}.qr-v .bg[hidden],.qr-v .fr[hidden],.qr-v .off[hidden]{display:none}.qr-v .off{position:absolute;right:10px;top:10px;z-index:3;background:rgba(0,0,0,.55);color:#fff;border:0;border-radius:999px;padding:8px 14px;font:inherit}
.qr-m{display:grid;grid-template-columns:repeat(4,1fr);gap:4px;margin-bottom:12px;background:var(--surface);border:1px solid var(--border);border-radius:12px;padding:5px}.qr-m button{padding:12px 4px;border:0;border-radius:9px;background:none;color:var(--text);font:inherit;font-weight:700;cursor:pointer}.qr-m button.on{background:var(--s1);color:#fff}
.qr-s{position:relative;margin-top:10px}.qr-s .inp{width:100%;padding:13px}.qr-l{position:absolute;left:0;right:0;top:100%;z-index:20;background:var(--surface);border:1px solid var(--border);border-radius:12px;max-height:320px;overflow:auto;box-shadow:0 10px 30px rgba(0,0,0,.2)}.qr-l button{display:flex;justify-content:space-between;gap:10px;width:100%;text-align:left;padding:13px;border:0;border-bottom:1px solid var(--border);background:none;color:var(--text);font:inherit}
.qr-c{margin-top:12px}.qr-c h2{margin:2px 0;font-size:21px}.qr-q{display:flex;gap:14px;margin:12px 0;flex-wrap:wrap}.qr-q div{flex:1;min-width:90px;background:var(--bg);border-radius:12px;padding:10px 12px}.qr-q small{display:block;color:var(--text2);font-size:12px}.qr-q b{font-size:21px}
.qr-n{display:flex;gap:8px;align-items:stretch}.qr-n button{flex:0 0 54px;border:1px solid var(--border);border-radius:12px;background:var(--bg);color:var(--text);font-size:24px}.qr-n input{flex:1;min-width:0;text-align:center;font-size:26px;font-weight:700;padding:10px;border:2px solid var(--s1);border-radius:12px;background:var(--surface);color:var(--text)}
.qr-b{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:10px}.qr-b .btn{justify-content:center;padding:15px;font-size:16px;font-weight:700}.qr-b .w{grid-column:1/-1}
.qr-h{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin:12px 0}.qr-h button{padding:14px 8px;border:2px solid var(--border);border-radius:12px;background:var(--bg);color:var(--text);font:inherit;font-weight:700;cursor:pointer}.qr-h button.on{border-color:var(--s1);background:var(--surface);color:var(--s1)}
.qr-msg{margin-top:10px;padding:12px;border-radius:12px;font-weight:600}.qr-msg.g{background:#e8f7ee;color:#116b35}.qr-msg.r{background:#fdecea;color:#7f1d1d}
.qr-t{display:flex;justify-content:space-between;gap:10px;align-items:center;padding:10px 0;border-bottom:1px solid var(--border)}.qr-t small{color:var(--text2)}.qr-t b.p{color:var(--good)}.qr-t b.m{color:var(--bad)}.qr-t .u{border:0;background:none;color:var(--text2);font-size:20px;padding:6px 8px}
</style>
<div class="qr">
  <div class="qr-m" role="group" aria-label="Rejim"><button type="button" id="mB" class="on">Mala bax</button><button type="button" id="mQ">Qəbul</button><button type="button" id="mU">Ustaya</button><button type="button" id="mS">Sayım</button></div>
  <section class="card" id="uB" hidden style="margin-bottom:12px"><div class="qr-h" style="margin-top:0" role="group" aria-label="İstiqamət"><button type="button" data-ud="uver" class="on">Ustaya ver</button><button type="button" data-ud="uqay">Ustadan götür</button></div><label class="muted" style="font-size:13px;display:block">Usta<select class="inp" id="uU" style="width:100%"><option value="">Seçin</option><?php foreach ($us as $i => $n): ?><option value="<?= $i ?>"><?= axca_h($n) ?></option><?php endforeach; ?></select></label><label class="muted" style="font-size:13px;display:block;margin-top:8px">Sifariş (boş ola bilər)<input class="inp" id="uS" list="alSif" placeholder="Kod və ya müştəri" style="width:100%"></label></section>
  <div class="qr-v" id="vB"><video id="v" playsinline muted></video><i class="fr" hidden></i><button class="btn green bg" type="button" id="cam"><i class="bi bi-qr-code-scan"></i> QR oxut</button><button type="button" class="off" id="off" hidden>Bağla</button></div>
  <div class="qr-s"><input class="inp" id="src" type="search" autocomplete="off" placeholder="və ya adını, kodunu yazın: petlə, Q-0012"><div class="qr-l" id="srL" hidden></div></div>
  <div id="msg" aria-live="polite"></div><div id="card"></div><div id="say"></div>
  <?php if ($tar): ?><details class="card" style="margin-top:14px"><summary style="cursor:pointer;font-weight:700">Əvvəlki sayımlar</summary><?php foreach ($tar as $t): $n = (array)json_decode((string)$t['netice'], true); ?><div class="qr-t"><span><?= axca_h($t['ad']) ?> <small><?= axca_h(substr((string)$t['bitdi'], 11, 5)) ?></small></span><span><?= (int)($n['say'] ?? 0) ?> mal, <?= (int)($n['duzelis'] ?? 0) ?> düzəliş, <?= an_pul((float)($n['pul'] ?? 0)) ?> ₼</span></div><?php endforeach; ?></details><?php endif; ?>
</div>
<script src="assets/vendor/jsQR.js" defer></script>
<script>
(function(){
  const CS=<?= json_encode(axca_csrf()) ?>, $=i=>document.getElementById(i), esc=s=>String(s==null?'':s).replace(/[&<>"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c])), n3=v=>String(+(+v).toFixed(3)), m2=v=>(+v).toFixed(2);
  const S0=<?= json_encode($s0) ?>; let gz=[], yer='anbar', L0=null, ud='uver', ul=[]; const US=<?= json_encode(array_map(null, array_keys($us), array_values($us)), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
  let mode='bax', it=null, st=null, busy=false, stream=null, raf=0, last='', lastAt=0;
  const api=async(act,o)=>{ const f=new FormData(); f.append('csrf',CS); f.append('act',act); for(const k in o||{}) f.append(k,o[k]); try{ const r=await fetch('anbar_qr.php',{method:'POST',body:f,credentials:'same-origin'}); return await r.json(); }catch(e){ return {ok:false,msg:'Şəbəkə xətası. Yenidən yoxlayın.'}; } };
  const say=(m,ok)=>{ $('msg').innerHTML=m?`<div class="qr-msg ${ok?'g':'r'}">${esc(m)}</div>`:''; };
  const beep=ok=>{ try{ if(navigator.vibrate) navigator.vibrate(ok?60:[60,60,60]); const A=beep.a=beep.a||new (window.AudioContext||window.webkitAudioContext)(), o=A.createOscillator(), g=A.createGain(); o.frequency.value=ok?1150:320; g.gain.value=.12; o.connect(g); g.connect(A.destination); o.start(); o.stop(A.currentTime+.11); }catch(e){} };
  async function find(k,scan,a){ if(busy) return; busy=true; const r=await api('find',Object.assign(a?{k,a}:{k},mode==='usta'?{usta:$('uU').value,sif:$('uS').value}:{})); busy=false; let ok=r.ok; if(ok&&mode==='qebul'&&!r.it.yol.length) ok=false; if(scan) beep(ok); if(!r.ok){ say(r.msg,false); return; } it=r.it; say('');
    if(mode==='bax'&&it.aid&&it.yol.some(x=>x.id===it.aid)) tab('qebul');   // gözlənilən malın etiketi oxundu — birbaşa qəbul
    if(mode==='qebul'){ if(!it.yol.length){ say(it.bitib==='alindi'?`${it.ad} ${it.olcu}: bu mal artıq qəbul olunub.`:it.bitib==='legv'?'Bu alış sətri ləğv olunub.':`${it.ad} ${it.olcu}: gözlənilən alışlarda yoxdur. Əvvəl «Alış» yazın və ya «Mala bax» ilə giriş edin.`,false); it=null; } else line(it.yol[0]); }
    if(mode==='usta'&&(it.tip!=='M'||!$('uU').value)){ say(it.tip!=='M'?'Bu etiket aksesuar deyil.':'Əvvəl ustanı seçin, sonra malı oxudun.',false); it=null; }
    card(); if(scan) $('card').scrollIntoView({block:'nearest',behavior:'smooth'}); }
  function line(x){ L0=x; yer=x.yer; }
  // qəbul kartı: say (gözlənilən yazılıb), hara gedir, düymə
  function qcard(){ const x=L0, o=it.yol.length>1; $('card').innerHTML=`<section class="card qr-c"><small class="muted">${esc([x.ted,x.t].filter(Boolean).join(' · ')||x.kod)}</small><h2>${esc(x.n)}</h2>${o?`<label class="muted" style="display:block;font-size:13px;margin:6px 0">Bu mal ${it.yol.length} alışda gözlənilir<select class="inp" id="qL" style="width:100%">${it.yol.map(y=>`<option value="${y.id}"${y.id===x.id?' selected':''}>${esc([y.ted||'Təchizatçısız',y.t,n3(y.q)+' '+y.v].filter(Boolean).join(' · '))}</option>`).join('')}</select></label>`:''}
      <label class="muted" style="font-size:13px" for="q">Gələn say (gözlənilir: ${n3(x.q)} ${esc(x.v)})</label><div class="qr-n"><button type="button" data-n="-1" aria-label="Azalt">−</button><input id="q" inputmode="decimal" autocomplete="off" value="${n3(x.q)}"><button type="button" data-n="1" aria-label="Artır">+</button></div>
      <div class="qr-h" role="group" aria-label="Hara gedir"><button type="button" data-y="anbar">📦 Anbara</button><button type="button" data-y="ust">🔧 Ustanovkaya</button></div><label id="qSl" class="muted" style="font-size:13px">Hansı sifariş (boş ola bilər)<input class="inp" id="qS" list="alSif" value="${esc(x.sif)}" placeholder="Kod və ya müştəri" style="width:100%"></label><label id="qUl" class="muted" style="font-size:13px;margin-top:8px">Kim götürür<select class="inp" id="qU" style="width:100%"><option value="0">Sonra yazılacaq (standart)</option>${US.map(u=>`<option value="${u[0]}">${esc(u[1])}</option>`).join('')}</select></label>
      <div class="qr-b"><button class="btn green w" data-a="qebul">✓ Qəbul et</button></div></section>`; hara(); }
  // ustaya ver / ustadan götür
  function ucard(){ const x=it.ust, v=ud==='uver', d=v?(x.lazim+x.hazir||1):x.bal; $('card').innerHTML=`<section class="card qr-c"><small class="muted">${esc(it.kod)}</small><h2>${esc(it.ad)}</h2>${it.olcu?`<b>${esc(it.olcu)}</b>`:''}<div class="qr-q"><div><small>Anbarda</small><b>${n3(it.say)}</b> ${esc(it.vahid)}</div>${x.lazim>0||x.hazir>0?`<div><small>Sifarişə qalıb</small><b>${n3(x.lazim+x.hazir)}</b></div>`:''}<div><small>Ustada</small><b>${n3(x.bal)}</b></div></div>
      ${!v&&x.bal<=0?'<div class="qr-msg r">Bu ustada, bu sifarişdə belə mal yoxdur.</div>':`<div class="qr-n"><button type="button" data-n="-1" aria-label="Azalt">−</button><input id="q" inputmode="decimal" autocomplete="off" value="${n3(d)}" aria-label="Say"><button type="button" data-n="1" aria-label="Artır">+</button></div>${v?'':'<label class="muted" style="font-size:13px;display:block;margin-top:10px">Malın vəziyyəti<select class="inp" id="uZ" style="width:100%"><option value="qaliq">Artıq qalıb, anbara qayıdır (standart)</option><option value="zay">Yararsızdır, qalığa yazılmasın</option></select></label>'}<div class="qr-b"><button class="btn green w" data-a="${ud}">${v?'✓ Ustaya ver':'✓ Geri götürdüm'}</button></div>`}</section>`; }
  const uload=async()=>{ const r=$('uU').value?await api('ulist',{usta:$('uU').value,sif:$('uS').value}):{l:[]}; ul=r.l||[]; if(mode==='usta') list(); };
  function ulst(){ $('say').innerHTML=$('uU').value?`<section class="card" style="margin-top:12px"><h3>Ustada olan mallar${$('uS').value?' (bu sifariş)':' (sifarişsiz)'}</h3>${ul.map(x=>`<div class="qr-t"><a href="#" data-k="${x.kod}">${esc(x.n)}</a><b>${n3(x.q)} <small>${esc(x.v)}</small></b></div>`).join('')||'<p class="muted" style="margin:0">Hələ yoxdur.</p>'}<p style="margin:12px 0 0"><a href="usta_aksesuar.php">Bütün ustalar və tarixçə</a></p></section>`:''; }
  function hara(){ document.querySelectorAll('[data-y]').forEach(b=>{ b.classList.toggle('on',b.dataset.y===yer); b.setAttribute('aria-pressed',b.dataset.y===yer); }); ['qSl','qUl'].forEach(i=>{ if($(i)) $(i).style.display=yer==='ust'?'block':'none'; }); }
  const load=async()=>{ const r=await api('gz',{s:S0}); if(r.ok) gz=r.gz; };
  function card(){ if(!it){ $('card').innerHTML=''; return; } if(mode==='qebul') return qcard(); if(mode==='usta') return ucard(); const Q=it.tip==='Q', S=mode==='say';
    let h=`<section class="card qr-c"><small class="muted">${esc(it.kod)}${it.kat?' · '+esc(it.kat):''}</small><h2>${esc(it.ad)}</h2>${it.olcu?`<b>${esc(it.olcu)}</b>`:''}${it.tex?` <small class="muted">${esc(it.tex)}</small>`:''}<div class="qr-q"><div><small>Sistemdə</small><b>${it.var?n3(it.say):0}</b> ${esc(it.vahid)}</div>${it.tip==='M'&&it.qiymet>0?`<div><small>1 ədədi</small><b>${it.qiymet<1?String(+(+it.qiymet).toFixed(4)):m2(it.qiymet)}</b> ₼</div><div><small>Cəmi</small><b>${m2(it.cem)}</b> ₼</div>`:''}${S&&it.sayilan!=null?`<div><small>Artıq sayılıb</small><b>${n3(it.sayilan)}</b></div>`:''}</div>`;
    const num=v=>`<div class="qr-n"><button type="button" data-n="-1" aria-label="Azalt">−</button><input id="q" inputmode="decimal" autocomplete="off" value="${v}" aria-label="Say"><button type="button" data-n="1" aria-label="Artır">+</button></div>`;
    if(S) h+=Q?`<div class="qr-b"><button class="btn green w" data-a="say1">✓ Yerindədir</button></div>`:`<label class="muted" style="font-size:13px">Neçə ${esc(it.vahid)} saydınız?</label>${num('')}<div class="qr-b"><button class="btn green ${it.sayilan!=null?'':'w'}" data-a="say">Yaz, növbəti</button>${it.sayilan!=null?'<button class="btn ghost" data-a="plus">Üstünə əlavə et</button>':''}</div>`;
    else h+=Q?`<div class="qr-b">${it.var?'<button class="btn w" data-a="cixis">✓ İstifadə olundu</button>':'<div class="qr-msg r w">Bu qalıq istifadə olunub.</div><button class="btn green w" data-a="giris">↩ Anbara qaytar</button>'}</div>`:`${num(1)}<div class="qr-b"><button class="btn green" data-a="giris">+ Giriş</button><button class="btn danger" data-a="cixis">− Çıxış</button></div>`;
    if(!S&&it.yol&&it.yol.length) h+=`<div class="qr-b"><button class="btn ghost w" data-m="qebul">🚚 ${n3(it.yol.reduce((a,x)=>a+x.q,0))} ${esc(it.vahid)} gözlənilir: qəbul et</button></div>`;
    h+=S?'':`<div style="display:flex;gap:14px;flex-wrap:wrap;margin-top:14px"><a href="#" data-a="yer">📍 ${it.yer?'Yer: '+esc(it.yer):'Yerini yaz'}</a><a href="anbar_etiket.php?k=${it.kod}">🏷 Etiket</a>${it.tip==='M'?`<a href="anbar_alis.php?m=${it.id}">+ Alış yaz</a><a href="anbar.php?h=${it.id}">Tarixçə</a>`:''}</div>`;
    $('card').innerHTML=h+'</section>'; if(S&&!Q) $('q').focus({preventScroll:true}); }
  function qlist(){ const G=new Map(); gz.forEach(x=>{ if(!G.has(x.s)) G.set(x.s,[]); G.get(x.s).push(x); });
    $('say').innerHTML=`<section class="card" style="margin-top:12px"><h3>${gz.length?`Gözlənilir: ${gz.length} mal`:'Gözlənilən mal qalmayıb'}</h3>${gz.length?'<p class="muted" style="margin:0 0 6px">Etiketi skan edin və ya malın üstünə toxunun.</p>':S0?`<a class="btn" href="anbar_alis.php?s=${S0}">Alışa qayıt</a>`:'<a class="btn" href="anbar_alis.php">Alışlara keç</a>'}${[...G.values()].map(L=>`<div style="font-weight:700;padding:12px 0 2px">${esc(L[0].s?(L[0].ted||'Təchizatçı yazılmayıb')+(L[0].t?' · '+L[0].t:''):'Alınmalılar siyahısından')}</div>${L.map(x=>`<div class="qr-t"><a href="#" data-k="${x.kod}" data-l="${x.id}">${esc(x.n)}${x.gec?`<br><small style="color:var(--bad)">⏰ ${x.gec} gündür gözlənilir</small>`:''}${x.yer==='ust'?`<br><small>🔧 Ustanovka${x.sif?' · '+esc(x.sif):''}</small>`:''}</a><b>${n3(x.q)} <small>${esc(x.v)}</small></b></div>`).join('')}`).join('')}</section>`; }
  function list(){ if(mode==='qebul') return qlist(); if(mode==='usta') return ulst(); if(mode!=='say'||!st){ $('say').innerHTML=''; return; } const f=d=>d.ferq===0?'<b>düz</b>':`<b class="${d.ferq>0?'p':'m'}">${d.ferq>0?'+':'−'}${n3(Math.abs(d.ferq))}</b>`, lq=st.left.filter(x=>x.kod[0]==='Q').length;
    $('say').innerHTML=`<section class="card" style="margin-top:12px"><h3>Sayılıb: ${st.done.length} · Qalıb: ${st.left.length}</h3><p style="margin:0 0 6px">Fərqin məbləği: <b>${st.pul>=0?'+':'−'}${m2(Math.abs(st.pul))} ₼</b></p>${st.done.map(d=>`<div class="qr-t"><span>${esc(d.ad)} ${esc(d.olcu)}<br><small>sistem ${n3(d.sistem)}, sayıldı ${n3(d.sayilan)}</small></span><span>${f(d)}<button class="u" data-u="${esc(d.kod)}" aria-label="Sayımdan çıxar">×</button></span></div>`).join('')||'<p class="muted">Malın QR kodunu oxudun, sayını yazın.</p>'}
      ${st.left.length?`<details style="margin-top:10px"><summary style="cursor:pointer;padding:8px 0;font-weight:600">Hələ sayılmayanlar (${st.left.length})</summary>${st.left.slice(0,300).map(d=>`<div class="qr-t"><a href="#" data-k="${esc(d.kod)}">${esc(d.ad)} ${esc(d.olcu)}</a><small>${n3(d.say)}</small></div>`).join('')}</details>`:''}
      ${lq?`<label style="display:flex;gap:8px;align-items:flex-start;margin-top:12px"><input type="checkbox" id="miss" style="width:20px;height:20px"> <span>Tapılmayan ${lq} list qalığını anbardan çıxar</span></label>`:''}
      <div class="qr-b"><button class="btn green w" data-a="finish">Sayımı bitir və qalığı düzəlt</button><button class="btn ghost w" data-a="cancel">Sayımı ləğv et</button></div></section>`; }
  function tab(m){ mode=m; $('mB').classList.toggle('on',m==='bax'); $('mQ').classList.toggle('on',m==='qebul'); $('mS').classList.toggle('on',m==='say'); $('mU').classList.toggle('on',m==='usta'); $('uB').hidden=m!=='usta'; if(m==='usta') uload(); if(m==='qebul') load().then(()=>{ if(mode==='qebul') list(); }); }
  async function setMode(m){ tab(m); say(''); if(m==='say'){ const r=await api('start'); if(r.ok) st=r.st; else say(r.msg,false); } if(it) await find(it.kod); else card(); list(); }
  $('mB').onclick=()=>setMode('bax'); $('mS').onclick=()=>setMode('say'); $('mQ').onclick=()=>setMode('qebul'); $('mU').onclick=()=>{ it=null; setMode('usta'); };
  ['uU','uS'].forEach(i=>$(i).addEventListener('change',()=>{ say(''); const k=it&&it.kod; uload(); if(k) find(k); }));
  document.addEventListener('change',e=>{ if(e.target.id==='qL'){ line(it.yol.find(x=>x.id===+e.target.value)); card(); } });
  const val=()=>{ const q=$('q'); return q?q.value.trim():'1'; };
  document.addEventListener('click',async e=>{ const y=e.target.closest('[data-y]'); if(y){ yer=y.dataset.y; hara(); return; } const dd=e.target.closest('[data-ud]'); if(dd){ ud=dd.dataset.ud; document.querySelectorAll('[data-ud]').forEach(b=>b.classList.toggle('on',b===dd)); say(''); if(it) card(); return; } const mm=e.target.closest('[data-m]'); if(mm){ setMode(mm.dataset.m); return; }
    const n=e.target.closest('[data-n]'); if(n){ const q=$('q'); q.value=n3(Math.max(0,(parseFloat(q.value.replace(',','.'))||0)+ +n.dataset.n)); return; }
    const k=e.target.closest('[data-k]'); if(k){ e.preventDefault(); $('srL').hidden=true; $('src').value=''; find(k.dataset.k,false,k.dataset.l).then(()=>$('card').scrollIntoView({block:'center'})); return; }
    const u=e.target.closest('[data-u]'); if(u){ const r=await api('unsay',{k:u.dataset.u}); st=r.st; list(); return; }
    const b=e.target.closest('[data-a]'); if(!b) return; e.preventDefault(); const a=b.dataset.a; if(busy) return;
    if(a==='yer'){ const v=prompt('Mal harada durur? (məs. A-rəfi, 2-ci göz)',it.yer||''); if(v===null) return; const r=await api('yer',{k:it.kod,v}); say(r.msg,r.ok); if(r.it) it=r.it; card(); return; }
    if(a==='finish'&&!confirm('Sayım bitsin və qalıqlar saydığınız rəqəmlərə düzəldilsin?')) return; if(a==='cancel'&&!confirm('Sayım ləğv edilsin? Yazdığınız saylar silinəcək.')) return;
    busy=true; b.disabled=true; let r;
    if(a==='qebul'){ const o={id:L0.id,q:val(),hara:yer,sif:yer==='ust'?$('qS').value:'',usta:yer==='ust'?$('qU').value:0}; r=await api('qebul',o); if(!r.ok&&r.artiq>0&&confirm(r.msg)) r=await api('qebul',Object.assign(o,{artiq:1})); busy=false; b.disabled=false; say(r.msg,r.ok); beep(r.ok); if(r.ok){ it=null; last=''; card(); await load(); list(); $('msg').scrollIntoView({block:'nearest'}); } return; }
    if(a==='uver'||a==='uqay'){ r=await api(a,{k:it.kod,q:val(),usta:$('uU').value,sif:$('uS').value,sebeb:$('uZ')?$('uZ').value:''}); busy=false; b.disabled=false; say(r.msg,r.ok); beep(r.ok); if(r.ok){ it=null; last=''; card(); await uload(); $('msg').scrollIntoView({block:'nearest'}); } return; }
    if(a==='giris'||a==='cixis') r=await api('move',{k:it.kod,d:a,q:val()}); else if(a==='say'||a==='plus'||a==='say1') r=await api('say',{k:it.kod,q:a==='say1'?1:val(),plus:a==='plus'?1:''}); else r=await api(a,{miss:$('miss')&&$('miss').checked?1:''});
    busy=false; b.disabled=false; say(r.msg,r.ok); if(!r.ok) return;
    if(a==='finish'||a==='cancel'){ st=null; it=null; tab('bax'); card(); list(); scrollTo(0,0); return; }
    if(r.it){ it=r.it; card(); } if(r.st){ st=r.st; it=null; last=''; card(); list(); } });
  document.addEventListener('keydown',e=>{ if(e.key==='Enter'&&e.target.id==='q'){ e.preventDefault(); const b=document.querySelector('[data-a=say],[data-a=qebul],[data-a=uver],[data-a=uqay]'); if(b) b.click(); }
    if(e.key==='Enter'&&e.target.id==='src'&&/^(https?:|[MQD]-?\d+$)/i.test(e.target.value.trim())){ e.preventDefault(); const k=e.target.value.trim(); e.target.value=''; clearTimeout(tm); $('srL').hidden=true; find(k,true); } });   // USB / Bluetooth skaner
  let tm=0; $('src').addEventListener('input',()=>{ clearTimeout(tm); tm=setTimeout(async()=>{ const t=$('src').value.trim(); if(t.length<2){ $('srL').hidden=true; return; } const r=await api('search',{t}); if($('src').value.trim()!==t) return; $('srL').innerHTML=(r.l||[]).map(x=>`<button type="button" data-k="${esc(x.kod)}"><span>${esc(x.n)}<br><small class="muted">${esc(x.kod)}</small></span><b>${n3(x.s)}</b></button>`).join('')||'<p class="muted" style="padding:12px;margin:0">Tapılmadı</p>'; $('srL').hidden=false; },220); });
  // kamera: Android — brauzerin öz oxuyucusu, iPhone — jsQR
  let det=null; if('BarcodeDetector' in window) BarcodeDetector.getSupportedFormats().then(f=>{ if(f.includes('qr_code')) det=new BarcodeDetector({formats:['qr_code']}); }).catch(()=>{});
  const cv=document.createElement('canvas'), cx=cv.getContext('2d',{willReadFrequently:true});
  async function tick(){ if(!stream) return; const v=$('v'); if(v.readyState>=2&&!busy&&v.videoWidth){ let t='';
      try{ if(det){ const r=await det.detect(v); t=r[0]?r[0].rawValue:''; } else if(window.jsQR){ const z=Math.min(1,640/Math.max(v.videoWidth,v.videoHeight)); cv.width=v.videoWidth*z|0; cv.height=v.videoHeight*z|0; cx.drawImage(v,0,0,cv.width,cv.height); const d=cx.getImageData(0,0,cv.width,cv.height), r=jsQR(d.data,d.width,d.height,{inversionAttempts:'dontInvert'}); t=r?r.data:''; } }catch(e){ det=null; }
      if(t&&(t!==last||Date.now()-lastAt>6000)){ last=t; $('vB').classList.add('hit'); setTimeout(()=>$('vB').classList.remove('hit'),500); await find(t,true); } if(t) lastAt=Date.now(); }
    raf=setTimeout(tick,140); }
  function stop(){ if(stream) stream.getTracks().forEach(t=>t.stop()); stream=null; clearTimeout(raf); $('v').srcObject=null; $('cam').hidden=false; $('off').hidden=true; document.querySelector('.fr').hidden=true; }
  $('cam').onclick=async()=>{ beep.a=beep.a||(window.AudioContext||window.webkitAudioContext?new (window.AudioContext||window.webkitAudioContext)():null); if(beep.a&&beep.a.resume) beep.a.resume();
    if(!navigator.mediaDevices){ say('Bu brauzer kameranı açmır. Safari və ya Chrome ilə açın.',false); return; }
    try{ stream=await navigator.mediaDevices.getUserMedia({video:{facingMode:{ideal:'environment'},width:{ideal:1280}},audio:false}); $('v').srcObject=stream; await $('v').play(); $('cam').hidden=true; $('off').hidden=false; document.querySelector('.fr').hidden=false; last=''; tick(); }
    catch(e){ stop(); say(e&&e.name==='NotAllowedError'?'Kameraya icazə verilməyib. Brauzerin ayarında bu sayt üçün kameraya icazə verin.':'Kamera açılmadı: '+(e&&e.message||''),false); } };
  $('off').onclick=stop; document.addEventListener('visibilitychange',()=>{ if(document.hidden) stop(); });
  (async()=>{ const r=await api('state'); const QB=<?= json_encode($r0) ?>; if(QB) tab(QB); else if(r.ok&&r.sid&&!<?= $a0 ?>){ mode='say'; st=r.st; $('mB').classList.remove('on'); $('mS').classList.add('on'); list(); } const k=<?= json_encode($k0) ?>; if(k) find(k,false,<?= $a0 ?>); })();
})();
</script>
<?php axca_layout_end();
