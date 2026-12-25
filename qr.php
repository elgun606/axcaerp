<?php
/**
 * qr.php - sexin ümumi QR səhifəsi: kamera istənilən etiketi oxuyur (sifariş, detal, paket, alət, dəzgah, rəf, list, işçi kartı, nümunə, qaimə), kartı və düyməsi açılır.
 * «Ardıcıl» rejimlərdə (kəsim, PVS, yığım, yükləmə, boşaltma, rəfə yığma, giriş-çıxış) kod oxunan kimi yazılır.
 * Telefon: /qr.php?k=<kod> (giriş istəyir). Sex monitoru: /qr.php?s=<masa>&t=<token>. Rəng və sərgi nümunəsi müştəriyə girişsiz açılır.
 */
require_once __DIR__ . '/inc/auth_guard.php';
axca_guard_session();
$ajax = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'; $sid = (int)($_REQUEST['s'] ?? 0); $tok = (string)($_REQUEST['t'] ?? '');
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/qr_lib.php';
$k0 = qz_kod((string)($_GET['k'] ?? ''));
if ($sid && $tok !== '') {
    $st = st_all($conn)[$sid] ?? null; if (!$st || !(int)$st['aktiv'] || !hash_equals((string)$st['token'], $tok)) { http_response_code(403); die('Bu link etibarsızdır.'); }
    $pin = !empty($_SESSION['st_pin'][$sid]) && time() - (int)$_SESSION['st_pin'][$sid]['t'] < 36000 ? (int)$_SESSION['st_pin'][$sid]['u'] : 0; $U = qz_user($conn, $pin ?: (int)st_current($conn, $sid)['uid'], $sid);
} else {
    if (empty($_SESSION['user_id']) && !$ajax && $k0 !== '' && in_array($k0[0], ['R', 'N'], true)) {   // müştəri nümunəni oxutdu
        $r = qz_ob($conn, qz_id($k0), $k0[0]); if ($r && $r['aktiv'] && $k0[0] === 'N' && ($r['d']['url'] ?? '') !== '') { header('Location: ' . $r['d']['url']); exit; } header('X-Robots-Tag: noindex'); ?><!DOCTYPE html><html lang="az"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Rəng nümunəsi · AXCA</title><style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:#f1f5f9;color:#0f172a;font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif}main{background:#fff;border-radius:18px;padding:28px 24px;margin:16px;max-width:420px;text-align:center}h1{font-size:28px;margin:8px 0}b.k{display:inline-block;font-size:34px;border:2px dashed #94a3b8;border-radius:12px;padding:8px 20px;margin:14px 0}a{display:block;background:#0f172a;color:#fff;text-decoration:none;border-radius:12px;padding:15px;font-weight:700;margin-top:16px}p{color:#475569;line-height:1.5}</style></head><body><main><?php if ($r && $r['aktiv']): ?><small>Rəng nümunəsi</small><h1><?= axca_h($r['ad']) ?></h1><?php if ($r['qeyd'] !== ''): ?><p><?= axca_h($r['qeyd']) ?></p><?php endif; ?><b class="k"><?= $k0 ?></b><p>Bu rəngi istəyirsinizsə, kodu menecerə göstərin. O, sifarişinizə yazacaq.</p><?php else: ?><h1>Nümunə tapılmadı</h1><p>Bu etiket artıq istifadə olunmur.</p><?php endif; ?><a href="<?= axca_h(($r['d']['url'] ?? '') ?: 'https://axca.az') ?>">axca.az-da bax</a></main></body></html><?php exit;
    }
    if (empty($_SESSION['user_id']) && $k0 !== '') $_SESSION['giris_sonra'] = '/qr.php?k=' . $k0;
    axca_require_login($ajax ? 'json' : 'redirect'); unset($_SESSION['giris_sonra']); $U = qz_user($conn, (int)$_SESSION['user_id']); $sid = 0;
}
require_once __DIR__ . '/inc/qr_kart.php'; an_q_ensure($conn); qz_ensure($conn); tk_ensure($conn);

if ($ajax) {
    header('Content-Type: application/json; charset=utf-8'); $out = function (array $a) { echo json_encode($a, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); exit; };
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $out(['ok' => false, 'msg' => 'Sessiya bitib, səhifəni yeniləyin.']); $raw = trim((string)($_POST['k'] ?? '')); $k = qz_kod($raw); $a = (string)($_POST['act'] ?? '');
    if ($k === '' && preg_match('~/zemanet\.php\?i=(\d+)~', $raw, $m)) $k = 'S-' . $m[1];
    if ($a === 'find') {
        if ($k === '') {
            $w = an_kod($raw); if ($w !== '') { if ($U['kiosk'] || !$U['anbar']) $out(['ok' => false, 'msg' => $w . ' anbar etiketidir, onu anbarçı oxudur.']); $out(['ok' => true, 'go' => 'anbar_qr.php?k=' . $w . (preg_match('~[?&]a=(\d{1,9})~', $raw, $m) ? '&a=' . $m[1] : '')]); }
            if (!$U['kiosk'] && preg_match('~/(muqavile\.php\?t=[A-Za-z0-9]{16,40}|anbar_alis\.php\?s=A\d{12,18})$~', $raw, $m)) $out(['ok' => true, 'go' => $m[1]]);
            $o = $raw !== '' && strlen($raw) < 40 ? al_order($conn, $raw) : 0; if ($o > 0) $k = 'S-' . $o; else $out(['ok' => false, 'msg' => 'Bu kod sistemdə yoxdur.']);
        }
        $h = qk_kart($conn, $U, $k); $out($h === '' ? ['ok' => false, 'msg' => $k . ' tapılmadı və ya siyahıdan çıxarılıb.'] : ['ok' => true, 'kod' => $k, 'html' => $h]);
    }
    if ($a === 'icra') { if ($k === '') $out(['ok' => false, 'msg' => 'Kod tapılmadı.']); try { $r = qk_icra($conn, $U, $k, (string)($_POST['do'] ?? ''), $_POST); } catch (Throwable $e) { error_log('qr icra: ' . $e->getMessage()); $r = [false, 'Alınmadı, yenidən yoxlayın.']; } $out(['ok' => (bool)$r[0], 'msg' => (string)$r[1], 'kod' => $k, 'html' => $r[0] ? qk_kart($conn, $U, $k) : null]); }
    if ($a === 'skan') { $m = (string)($_POST['m'] ?? ''); if ($k === '' && $m === 'yer') $k = an_kod($raw); if ($m === 'yer' && $k !== '' && $k[0] === 'Y') { $r = qz_ob($conn, qz_id($k), 'Y'); $out($r && $r['aktiv'] ? ['ok' => true, 'yer' => $k, 'yerad' => $r['ad'], 'msg' => 'Rəf: ' . $r['ad'] . '. İndi malı oxudun.'] : ['ok' => false, 'msg' => 'Rəf tapılmadı.']); }
        try { $r = qk_skan($conn, $U, $m, $k, (string)($_POST['y'] ?? ''), $_POST); } catch (Throwable $e) { error_log('qr skan: ' . $e->getMessage()); $r = [false, 'Alınmadı, yenidən oxudun.', '']; } $out(['ok' => (bool)$r[0], 'msg' => (string)$r[1], 'g' => (string)$r[2], 'kod' => $k]); }
    if ($a === 'search') {
        $t = trim((string)($_POST['q'] ?? '')); $o = []; if (mb_strlen($t) >= 2) { $l = "'%" . $conn->real_escape_string(str_replace(['%', '_'], ['\\%', '\\_'], $t)) . "%'"; $del = d_col($conn, 'sifarisler', 'deleted_at') ? ' AND deleted_at IS NULL' : '';
            foreach (d_rows($conn, "SELECT id, sifaris_id, musteri_adi FROM sifarisler WHERE (sifaris_id LIKE $l" . ($U['staff'] ? " OR musteri_adi LIKE $l" : '') . ")$del ORDER BY id DESC LIMIT 12") as $r) if (qz_order_ok($conn, $U, (int)$r['id'])) $o[] = ['S-' . $r['id'], 'Sifariş № ' . $r['sifaris_id'] . ($U['staff'] ? ' · ' . $r['musteri_adi'] : '')];
            foreach (d_rows($conn, "SELECT id, nov, ad FROM qr_obyekt WHERE aktiv=1 AND ad LIKE $l" . ($U['staff'] || $U['anbar'] ? '' : " AND nov IN ('A','Z','Y','L')") . ' ORDER BY nov, ad LIMIT 20') as $r) $o[] = [$r['nov'] . '-' . $r['id'], QZ_NOV[$r['nov']] . ' · ' . $r['ad']]; if ($U['staff'] || $U['anbar']) foreach (us_users($conn) as $i => $n) if (mb_stripos($n, $t) !== false) $o[] = ['U-' . $i, 'İşçi · ' . $n]; } $out(['ok' => true, 'l' => array_slice($o, 0, 30)]);
    }
    $out(['ok' => false, 'msg' => 'Tanınmadı.']);
}
if ($k0 === '' && !$sid && ($w = an_kod((string)($_GET['k'] ?? ''))) !== '') { header('Location: anbar_qr.php?k=' . $w); exit; }
$M = ['' => 'Bax: kartı aç (standart)']; foreach (qz_adimlar($conn) as $a) $M[$a] = 'Ardıcıl: ' . QZ_ADIM[$a][1]; $M += ['yukle' => 'Ardıcıl: maşına yüklənir', 'bosalt' => 'Ardıcıl: müştəridə boşaldılır', 'yer' => 'Ardıcıl: rəfə yığılır', 'aletc' => 'Ardıcıl: alət aparılır', 'aletq' => 'Ardıcıl: alət fabrikə qayıdır']; if ($U['staff'] || $U['anbar'] || $U['kiosk']) $M['gir'] = 'Ardıcıl: giriş-çıxış (işçi kartı)';
$m0 = isset($M[$_GET['m'] ?? '']) ? (string)($_GET['m'] ?? '') : ''; $lost = array_values(array_filter(qz_itkiler($conn), fn($p) => qz_order_ok($conn, $U, $p['oid']))); $al = $U['uid'] ? qk_alet_sax($conn, 'h.user_id=' . $U['uid'], 'Məndə olan alətlər', false) : '';
if ($sid) { ?><!DOCTYPE html><html lang="az"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>QR oxut · AXCA</title><link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet"><link rel="stylesheet" href="assets/app.css?v=<?= (int)@filemtime(__DIR__ . '/assets/app.css') ?>"></head><body><div class="main" style="margin:0 auto;max-width:900px"><div style="display:flex;gap:10px;align-items:center;margin-bottom:12px;flex-wrap:wrap"><a class="btn ghost" href="stansiya.php?s=<?= $sid ?>&k=<?= axca_h(urlencode($tok)) ?>">← Masaya qayıt</a><b><?= axca_h((string)$st['ad']) ?></b><span class="muted"><?= $U['uid'] ? 'Usta: ' . axca_h(iz_ad($conn, $U['uid'])) : 'Usta yoxdur, əvvəl masada PIN ilə daxil olun' ?></span></div><?php } else axca_layout_start('QR oxut', 'qr'); al_sif_list($conn); ?>
<style>
.q{max-width:640px;margin:0 auto}.q-v{position:relative;border-radius:16px;overflow:hidden;background:#0f172a;height:120px;display:grid;place-items:center;color:#fff}.q-v.on{height:auto;aspect-ratio:4/3}.q-v video{position:absolute;inset:0;width:100%;height:100%;object-fit:cover}.q-v i.fr{position:absolute;inset:16% 24%;border:3px solid #fff;border-radius:18px;opacity:.85;pointer-events:none}.q-v.g i.fr{border-color:#22c55e;box-shadow:0 0 0 999px rgba(34,197,94,.35)}.q-v.r i.fr{border-color:#ef4444;box-shadow:0 0 0 999px rgba(239,68,68,.4)}.q-v .bg{z-index:2;padding:16px 26px;font-size:17px}.q-v [hidden],.q-v .fr[hidden]{display:none}.q-v .off{position:absolute;right:10px;top:10px;z-index:3;background:rgba(0,0,0,.55);color:#fff;border:0;border-radius:999px;padding:8px 14px;font:inherit}
.q>label{display:block;font-size:13px;color:var(--text2);margin-bottom:10px}.q>label .inp{width:100%;padding:13px;font-size:16px;font-weight:600}.q-s{position:relative;margin-top:10px}.q-s .inp{width:100%;padding:13px;font-size:16px}.q-l{position:absolute;left:0;right:0;top:100%;z-index:20;background:var(--surface);border:1px solid var(--border);border-radius:12px;max-height:320px;overflow:auto;box-shadow:0 10px 30px rgba(0,0,0,.2)}.q-l button{display:block;width:100%;text-align:left;padding:13px;border:0;border-bottom:1px solid var(--border);background:none;color:var(--text);font:inherit}
.qm{margin:12px 0;padding:12px;border-radius:12px;font-weight:600}.qm.g{background:#e8f7ee;color:#116b35}.qm.r{background:#fdecea;color:#7f1d1d}.qm.y{background:#fff4e5;color:#7a4b00}.qm a{color:inherit}
.qc,.qy{margin-top:12px}.qc h2{margin:2px 0 6px;font-size:23px;overflow-wrap:anywhere}.qc h3,.qy h3{margin:18px 0 6px;font-size:16px}.qy>h3:first-child{margin-top:0}.qc .qa{line-height:1.55}.qc .qo{font-size:20px}.qc p{margin:8px 0}
.qs{display:grid;grid-template-columns:repeat(auto-fit,minmax(110px,1fr));gap:6px;margin:14px 0}.qs div{border:1px solid var(--border);border-radius:12px;padding:10px;background:var(--bg)}.qs small{display:block;color:var(--text2);font-size:12.5px;margin-top:2px}.qs .ok{background:#e8f7ee;border-color:#9ad3b0;color:#116b35}.qs .ok small{color:#116b35}.qs .nx{border:2px solid var(--s1)}
.qb{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:10px}.qb .btn{justify-content:center;text-align:center;padding:14px;font-size:16px}.qb .w{grid-column:1/-1}.qb .big{padding:19px;font-size:19px;font-weight:800}.qc p.w{grid-column:1/-1}
.ql{display:flex;gap:8px;flex-wrap:wrap;margin-top:14px}.qf{display:flex;gap:8px;align-items:end;margin-top:12px;flex-wrap:wrap}.qf label{flex:1;min-width:150px;font-size:13px;color:var(--text2)}.qf .inp,.q2 .inp{width:100%;font-size:16px;padding:11px}.q2{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:8px}
.qt{display:flex;justify-content:space-between;gap:10px;align-items:center;padding:10px 0;border-bottom:1px solid var(--border)}.qt>:first-child{min-width:0;overflow-wrap:anywhere}.qt small{color:var(--text2)}.qh{flex:0 0 auto;font-size:13px;font-weight:600;border-radius:99px;padding:3px 10px;background:var(--bg);color:var(--text2)}.qh.ok{background:#e8f7ee;color:#116b35}.qh.nx{background:#e0efff;color:#1757ac}.qh.bad{background:#fdecea;color:#7f1d1d}
.qa2[hidden]{display:none!important}.qa2{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:10px}.qa2 .btn{justify-content:center;padding:14px 8px;font-size:15.5px}#aS{margin:0 0 10px}#aS[hidden]{display:none}.tl{padding:10px 0;border-bottom:1px solid var(--border);line-height:1.5}.tl small{color:var(--text2)}
.qg{display:grid;grid-template-columns:90px 1fr auto;gap:10px;align-items:center;margin:8px 0}.qg i{height:10px;border-radius:99px;background:var(--bg);overflow:hidden}.qg i b{display:block;height:100%;background:#16a34a}.qi{display:grid;grid-template-columns:repeat(auto-fill,minmax(130px,1fr));gap:8px}.qi img{width:100%;height:130px;object-fit:cover;border-radius:10px;border:1px solid var(--border);display:block}.qc details{margin-top:14px}.qc summary{font-size:14.5px;padding:6px 0;margin:0}
</style>
<div class="q">
  <label>Rejim<select class="inp" id="md"><?php foreach ($M as $k => $l): ?><option value="<?= $k ?>"<?= $k === $m0 ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></label>
  <?php if ($U['uid']): ?><div class="qa2" id="aB"><button type="button" class="btn" data-m="aletc"><i class="bi bi-tools"></i> Alət aparıram</button><button type="button" class="btn ghost" data-m="aletq"><i class="bi bi-house-check"></i> Alət qaytarıram</button></div>
  <div class="card qy" id="aS" hidden><div class="qf" style="margin:0"><?php if ($U['staff'] || $U['anbar']): ?><label>Kim aparır<select class="inp" id="aK"><option value="<?= $U['uid'] ?>">Mən (<?= axca_h(iz_ad($conn, $U['uid'])) ?>)</option><?php foreach (us_users($conn) as $i => $n) if ($i !== $U['uid']): ?><option value="<?= $i ?>"><?= axca_h($n) ?></option><?php endif; ?></select></label><?php endif; ?><label>Hara gedir<?= tl_yer_sec($conn, $U, 'ay', 'aY') ?></label></div><p class="muted" style="margin:8px 0 0">Hər alətin etiketini oxudun. Adınız, yer və vaxt özü yazılır.</p></div><?php endif; ?>
  <div id="yr" class="qm y" hidden></div>
  <div class="q-v" id="vB"><video id="v" playsinline muted></video><i class="fr" hidden></i><button class="btn green bg" type="button" id="cam"><i class="bi bi-qr-code-scan"></i> QR oxut</button><button type="button" class="off" id="off" hidden>Bağla</button></div>
  <div class="q-s"><input class="inp" id="src" type="search" autocomplete="off" placeholder="və ya sifariş nömrəsi, alətin adı"><div class="q-l" id="srL" hidden></div></div>
  <div id="msg" aria-live="polite"></div><div id="card"></div><div id="gd"></div><div id="son"></div>
  <?php if ($lost): ?><section class="card qy" id="ev1"><h3 style="margin-top:0;color:var(--bad)">Yenidən hazırlanmalı detallar: <?= count($lost) ?></h3><?php foreach ($lost as $p): ?><div class="qt"><a href="#" data-k="<?= $p['kod'] ?>">№ <?= axca_h($p['skod']) ?> · <?= axca_h($p['ad']) ?> <b><?= $p['olcu'] ?></b></a><span class="qh bad"><?= QZ_ITKI[$p['itki']] ?></span></div><?php endforeach; ?></section><?php endif; ?>
  <?php if ($al): ?><section class="card qy" id="alM"><?= $al ?></section><?php endif; ?>
  <?php if (!$sid && ($U['staff'] || $U['anbar'])): ?><p style="margin-top:14px"><a class="btn ghost" href="qr_kodlar.php">🏷 Etiket çapı və siyahılar</a></p><?php endif; ?>
</div>
<script src="assets/vendor/jsQR.js" defer></script>
<script>
(function(){
  const CS=<?= json_encode(axca_csrf()) ?>, KS=<?= json_encode($sid ? ['s' => $sid, 't' => $tok] : new stdClass) ?>, $=i=>document.getElementById(i), esc=s=>String(s==null?'':s).replace(/[&<>"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
  let busy=false, stream=null, last='', lastAt=0, yer='', yerad='', L=[];
  const api=async(act,o)=>{ const f=new FormData(); f.append('csrf',CS); for(const k in KS) f.append(k,KS[k]); f.append('act',act); for(const k in o||{}) f.append(k,o[k]); try{ const r=await fetch('qr.php',{method:'POST',body:f,credentials:'same-origin'}); return await r.json(); }catch(e){ return {ok:false,msg:'Şəbəkə xətası. Yenidən yoxlayın.'}; } };
  const say=(m,ok)=>{ $('msg').innerHTML=m?`<div class="qm ${ok?'g':'r'}">${esc(m)}</div>`:''; };
  const beep=ok=>{ try{ if(navigator.vibrate) navigator.vibrate(ok?60:[60,60,60]); const A=beep.a=beep.a||new (window.AudioContext||window.webkitAudioContext)(), o=A.createOscillator(), g=A.createGain(); o.frequency.value=ok?1150:320; g.gain.value=.12; o.connect(g); g.connect(A.destination); o.start(); o.stop(A.currentTime+(ok?.11:.35)); }catch(e){} };
  const isiq=ok=>{ const b=$('vB'); b.classList.add(ok?'g':'r'); setTimeout(()=>b.classList.remove('g','r'),600); };
  function yaz(){ const am=$('md').value; if($('aS')) $('aS').hidden=am!=='aletc'; if($('aB')) $('aB').hidden=am==='aletc'||am==='aletq'; $('yr').hidden=am!=='yer'; $('yr').textContent=yer?'Rəf: '+yerad+'. Malı və ya paketi oxudun.':'Əvvəl rəfin QR kodunu oxudun.'; }
  function rejim(m){ $('md').value=m; $('card').innerHTML=$('gd').innerHTML=$('son').innerHTML=''; L=[]; last=''; say(''); yaz(); }
  async function oxu(k,scan){ if(busy) return; busy=true; const m=$('md').value, r=m&&scan?await api('skan',{m,k,y:yer,kim:$('aK')?$('aK').value:'',ay:$('aY')?$('aY').value:''}):await api('find',{k}); busy=false; if(scan){ beep(r.ok); isiq(r.ok); }
    if(r.go){ location.href=r.go; return; } if(r.yer){ yer=r.yer; yerad=r.yerad; yaz(); say(r.msg,true); return; } say(r.msg||'',r.ok);
    if(m&&scan){ $('card').innerHTML=''; $('gd').innerHTML=r.g?`<section class="card qy">${r.g}</section>`:''; L.unshift([r.ok,r.msg]); L=L.slice(0,15); $('son').innerHTML=L.length>1?`<section class="card qy"><h3 style="margin-top:0">Son oxunanlar</h3>${L.map(x=>`<div class="qt"><span>${x[0]?'✓':'✕'} ${esc(x[1])}</span></div>`).join('')}</section>`:''; return; }
    $('gd').innerHTML=''; if(r.html){ $('card').innerHTML=r.html; $('card').scrollIntoView({block:'start',behavior:'smooth'}); } else if(!r.ok) $('card').innerHTML=''; }
  $('md').onchange=()=>rejim($('md').value);
  document.addEventListener('click',async e=>{
    const k=e.target.closest('[data-k]'); if(k){ e.preventDefault(); $('srL').hidden=true; $('src').value=''; oxu(k.dataset.k,false); return; }
    const am=e.target.closest('[data-m]'); if(am){ rejim(am.dataset.m); if(!stream) $('cam').click(); return; }
    const b=e.target.closest('[data-do]'); if(!b||busy) return; const v=JSON.parse(b.dataset.v||'{}'), d=b.dataset.do, c=b.closest('.qc'); if(d==='ac'){ oxu(v.k,false); return; } if(d==='rejim'){ rejim(v.m); if(v.y){ yer=v.y; yerad=v.ad; yaz(); } $('vB').scrollIntoView({block:'center'}); return; }
    if(b.dataset.q&&!confirm(b.dataset.q)) return; const o={}; c.querySelectorAll('[name]').forEach(x=>o[x.name]=x.value); busy=true; b.disabled=true; const r=await api('icra',Object.assign(o,v,{k:c.dataset.kod,do:d})); busy=false; b.disabled=false; say(r.msg,r.ok); beep(r.ok); if(r.html) $('card').innerHTML=r.html; $('msg').scrollIntoView({block:'center',behavior:'smooth'}); });
  let tm=0; $('src').addEventListener('input',()=>{ clearTimeout(tm); tm=setTimeout(async()=>{ const q=$('src').value.trim(); if(q.length<2||/^https?:/i.test(q)){ $('srL').hidden=true; return; } const r=await api('search',{q}); if($('src').value.trim()!==q) return; $('srL').innerHTML=(r.l||[]).map(x=>`<button type="button" data-k="${esc(x[0])}">${esc(x[1])}</button>`).join('')||'<p class="muted" style="padding:12px;margin:0">Tapılmadı</p>'; $('srL').hidden=false; },250); });
  $('src').addEventListener('keydown',e=>{ if(e.key!=='Enter') return; e.preventDefault(); const k=e.target.value.trim(); if(!k) return; clearTimeout(tm); e.target.value=''; $('srL').hidden=true; oxu(k,true); });   // USB / Bluetooth skaner də buraya yazır
  let det=null; if('BarcodeDetector' in window) BarcodeDetector.getSupportedFormats().then(f=>{ if(f.includes('qr_code')) det=new BarcodeDetector({formats:['qr_code']}); }).catch(()=>{});
  const cv=document.createElement('canvas'), cx=cv.getContext('2d',{willReadFrequently:true});
  async function tick(){ if(!stream) return; const v=$('v'); if(v.readyState>=2&&!busy&&v.videoWidth){ let t=''; try{ if(det){ const r=await det.detect(v); t=r[0]?r[0].rawValue:''; } else if(window.jsQR){ const z=Math.min(1,640/Math.max(v.videoWidth,v.videoHeight)); cv.width=v.videoWidth*z|0; cv.height=v.videoHeight*z|0; cx.drawImage(v,0,0,cv.width,cv.height); const d=cx.getImageData(0,0,cv.width,cv.height), r=jsQR(d.data,d.width,d.height,{inversionAttempts:'dontInvert'}); t=r?r.data:''; } }catch(e){ det=null; }
      if(t&&(t!==last||Date.now()-lastAt>6000)){ last=t; lastAt=Date.now(); await oxu(t,true); } if(t) lastAt=Date.now(); } setTimeout(tick,140); }
  function stop(){ if(stream) stream.getTracks().forEach(t=>t.stop()); stream=null; $('v').srcObject=null; $('cam').hidden=false; $('off').hidden=true; $('vB').classList.remove('on'); document.querySelector('.fr').hidden=true; }
  $('cam').onclick=async()=>{ const X=window.AudioContext||window.webkitAudioContext; if(X){ beep.a=beep.a||new X(); if(beep.a.resume) beep.a.resume(); } if(!navigator.mediaDevices){ say('Bu brauzer kameranı açmır. Safari və ya Chrome ilə açın.',false); return; }
    try{ stream=await navigator.mediaDevices.getUserMedia({video:{facingMode:{ideal:'environment'},width:{ideal:1280}},audio:false}); $('v').srcObject=stream; await $('v').play(); $('cam').hidden=true; $('off').hidden=false; $('vB').classList.add('on'); document.querySelector('.fr').hidden=false; last=''; tick(); }
    catch(e){ stop(); say(e&&e.name==='NotAllowedError'?'Kameraya icazə verilməyib. Brauzerin ayarında bu sayt üçün kameraya icazə verin.':'Kamera açılmadı: '+(e&&e.message||''),false); } };
  $('off').onclick=stop; document.addEventListener('visibilitychange',()=>{ if(document.hidden) stop(); }); yaz(); const k0=<?= json_encode($k0) ?>; if(k0){ $('md').value=''; yaz(); oxu(k0,false); }
})();
</script>
<?php if ($sid) echo '</div></body></html>'; else axca_layout_end();
