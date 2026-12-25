<?php
/** anbar_etiket.php - QR etiket çapı: alışın malları (?s=<alış>&a=hamisi | sətir id), material (M-12), list qalığı (Q-0003), detal (D-0001). Termo-printer və ya A4. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_login();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/anbar_qr_lib.php';
iz_require($conn); an_q_ensure($conn);
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {   // çap düyməsi basıldı: bu sətirlər «çap gözləyir» siyahısından çıxır
    $ok = axca_csrf_ok($_POST['csrf'] ?? ''); $ids = implode(',', array_filter(array_map('intval', explode(',', (string)($_POST['cap'] ?? '')))));
    if ($ok && $ids !== '') $conn->query("UPDATE anbar_alis SET etiket_at=NOW() WHERE id IN ($ids)"); header('Content-Type: application/json'); echo json_encode(['ok' => $ok]); exit;
}
$ks = array_values(array_unique(array_filter(array_map('an_kod', explode(',', (string)($_GET['k'] ?? '')))))); $all = (string)($_GET['hamisi'] ?? '');
if ($all === 'q') $ks = array_column(d_rows($conn, "SELECT kod FROM detal_anbar WHERE tip='qaliq' AND status='var' ORDER BY id"), 'kod');
elseif ($all === 'm') $ks = array_map(fn($r) => 'M-' . $r['id'], d_rows($conn, 'SELECT id FROM materiallar ORDER BY ad'));
$I = []; foreach (array_slice($ks, 0, 600) as $k) if ($x = an_item($conn, $k)) $I[] = $x;
$sen = preg_match('/^A\d{12,18}$|^-$/', (string)($_GET['s'] ?? '')) ? (string)$_GET['s'] : ''; $aa = (string)($_GET['a'] ?? '');
if ($aa !== '') {   // alış etiketləri: malın öz QR kodu + alışın sətri (qəbulda say və yer özü çıxır)
    $w = $aa === 'novbe' ? "a.etiket_at IS NULL AND a.sened<>'' AND a.status<>'legv'" : ($aa === 'hamisi' ? ($sen === '' ? '0' : "a.sened='" . ($sen === '-' ? '' : $sen) . "' AND a.status" . ($sen === '-' ? "='yolda'" : "<>'legv'")) : "a.status<>'legv' AND a.id IN (" . implode(',', array_map('intval', explode(',', $aa))) . ')');
    foreach (array_reverse(al_docs($conn, $w, 600)) as $L) foreach ($L as $r) if ($x = an_item($conn, 'M-' . (int)$r['material_id'])) $I[] = ['alis' => (int)$r['id'], 'q' => (float)$r['miqdar'], 'ust' => $r['teyinat'] === 'ust' ? al_yer($r) : '', 'ted' => trim((string)$r['tedarikci']), 'tr' => $r['tarix'] ? date('d.m.Y', strtotime((string)$r['tarix'])) : '', 'qiymet' => (float)$r['vahid_qiymet'] ?: $x['qiymet']] + $x;
}
$tam = array_map('an_vahid', ['eded', 'list', 'cut', 'dest', 'qutu']); foreach ($I as &$x) $x['sq'] = isset($x['q']) && in_array($x['vahid'], $tam, true) ? (int)min(200, max(1, ceil($x['q']))) : 1; unset($x);
$base = 'https://' . preg_replace('/[^A-Za-z0-9.:\-]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'axcaerp.com')) . '/anbar_qr.php?k=';
foreach ($I as &$x) $x['url'] = $base . $x['kod'] . (isset($x['alis']) ? '&a=' . $x['alis'] : '') . ($x['tip'] === 'M' ? '' : '#d=' . rtrim(strtr(base64_encode((string)json_encode(['q' => $x['kod']])), '+/', '-_'), '=')); unset($x);   // #d= — Şkaf Cızımın öz skaneri də tanısın
$ger = ['anbar' => 'anbar.php', 'detal' => 'detal_anbar.php', 'alis' => 'anbar_alis.php', 'qaime' => 'qaime.php'][(string)($_GET['geri'] ?? '')] ?? ''; if ($ger === 'anbar_alis.php' && $sen !== '') $ger .= '?s=' . $sen;
$P = $I ? [] : array_merge(array_map(fn($m) => ['kod' => 'M-' . $m['id'], 'n' => trim($m['ad'] . ' ' . ($m['olcu'] ?? '')), 'g' => $m['kat_ad']], array_values(an_materials($conn))), array_map(fn($r) => ['kod' => $r['kod'], 'n' => ($r['tip'] === 'qaliq' ? 'Qalıq' : $r['ad']) . ' · ' . $r['material'] . ' ' . da_size($r), 'g' => $r['tip'] === 'qaliq' ? 'List qalıqları' : 'Hazır detallar'], da_list($conn, [])));
$msg = $_SESSION['et_flash'] ?? null; unset($_SESSION['et_flash']);
axca_layout_start('Anbar: etiket çapı', 'anbar'); ?><div class="np"><?php an_nav('etiket'); ?></div>
<style>
.et-o{display:flex;gap:10px;flex-wrap:wrap;align-items:end}.et-o label{display:flex;flex-direction:column;gap:4px;font-size:12.5px;color:var(--text2)}.et-c{flex-direction:row!important;align-items:center;font-size:14px!important;color:var(--text)!important;height:40px}
#etP{display:flex;flex-wrap:wrap;gap:10px;margin-top:14px}
.et{position:relative;box-sizing:border-box;background:#fff;color:#000;display:flex;gap:1.4mm;align-items:center;padding:1.6mm;overflow:hidden;box-shadow:0 1px 6px rgba(0,0,0,.25);border-radius:2px;font-family:Arial,sans-serif;line-height:1.12}
.et svg{flex:0 0 auto;display:block}.et div{min-width:0;flex:1;display:flex;flex-direction:column;gap:.7mm;max-height:100%}.et b{font-weight:800;letter-spacing:-.01em;overflow-wrap:anywhere}.et .k{font-weight:700}.et .o{font-weight:800;white-space:nowrap}.et .z{color:#222;overflow:hidden;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical}
.et .nm{display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden}
.et-l label{display:flex;gap:10px;align-items:center;padding:9px 0;border-bottom:1px solid var(--border)}.et-l input,.et-w input[type=checkbox]{width:20px;height:20px;flex:0 0 auto}.et-w{display:flex;gap:10px;align-items:center;padding:8px 0;border-top:1px solid var(--border)}#etA{flex:0 0 auto}section>.et-w:first-child{border:0}.et-w span{flex:1;min-width:0}.et-w .inp{width:74px;text-align:center}.et .u{font-weight:800;background:#000;color:#fff;padding:.5mm 1mm;align-self:flex-start;max-width:100%;overflow:hidden;white-space:nowrap;text-overflow:ellipsis}
@media print{body{background:#fff!important}.sidebar,.topbar,.np,.sidebar-overlay{display:none!important}.main{margin:0!important;padding:0!important}#etP{display:block;margin:0}.et{box-shadow:none;border-radius:0;break-inside:avoid;page-break-after:always}.et:last-child{page-break-after:auto}#etP.a4{display:grid;grid-template-columns:repeat(3,70mm);gap:0}#etP.a4 .et{page-break-after:auto;outline:.1mm solid #ccc}}
</style>
<?php if (!$I): ?>
<h1>Etiket çapı</h1>
<?php $N = al_docs($conn, "a.etiket_at IS NULL AND a.sened<>'' AND a.status<>'legv'", 600); if ($N): $n = array_sum(array_map('count', $N)); ?>
<section class="card" style="padding:0;margin-bottom:14px;border-left:4px solid var(--s1)"><div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;padding:14px"><h3 style="margin:0">Çap gözləyən alışlar</h3><a class="btn" style="margin-left:auto" href="anbar_etiket.php?a=novbe">🏷 Hamısını çap et (<?= $n ?>)</a></div>
<?php foreach ($N as $k => $L): ?><div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;padding:12px 14px;border-top:1px solid var(--border)"><span style="flex:1;min-width:200px"><a href="anbar_alis.php?s=<?= axca_h((string)$k) ?>"><b><?= axca_h(al_title($L)) ?></b></a> <small class="muted"><?= axca_h(date('d.m.Y', strtotime((string)$L[0]['tarix']))) ?></small><br><small><?= axca_h(mb_strimwidth(implode(', ', array_map('al_name', $L)), 0, 110, '…')) ?></small></span><a class="btn ghost" href="anbar_etiket.php?a=<?= implode(',', array_map(fn($r) => (int)$r['id'], $L)) ?>">🏷 <?= count($L) ?> etiket</a></div><?php endforeach; ?></section>
<?php endif; ?><p class="muted">Başqa malın etiketi lazımdırsa, siyahıdan seçin.</p>
<section class="card"><div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:8px"><input class="inp" id="etQ" type="search" placeholder="Axtar" style="flex:1;min-width:180px"><button class="btn" id="etGo" type="button">🏷 Seçilənlərə etiket (<span id="etN">0</span>)</button></div>
<div class="et-l"><?php $g = null; foreach ($P as $x): if ($x['g'] !== $g): $g = $x['g']; ?><h3 style="margin:14px 0 4px"><?= axca_h($g) ?></h3><?php endif; ?><label data-n="<?= axca_h(da_norm($x['kod'] . $x['n'] . $x['g'])) ?>"><input type="checkbox" value="<?= axca_h($x['kod']) ?>"><span><?= axca_h($x['n']) ?> <small class="muted"><?= axca_h($x['kod']) ?></small></span></label><?php endforeach; if (!$P): ?><p class="muted">Anbar boşdur.</p><?php endif; ?></div></section>
<script>(function(){const L=[...document.querySelectorAll('.et-l label')],nm=s=>s.replace(/İ/g,'i').replace(/I/g,'i').toLowerCase().replace(/[əıöüşçğ]/g,c=>({'ə':'e','ı':'i','ö':'o','ü':'u','ş':'s','ç':'c','ğ':'g'}[c])).replace(/[^a-z0-9 ]/g,'');
document.getElementById('etQ').oninput=e=>{const w=nm(e.target.value).split(/\s+/).filter(Boolean);L.forEach(l=>l.hidden=!w.every(x=>l.dataset.n.includes(x)));};
const S=()=>L.map(l=>l.firstElementChild).filter(x=>x.checked).map(x=>x.value);document.addEventListener('change',()=>document.getElementById('etN').textContent=S().length);document.getElementById('etGo').onclick=()=>{const s=S();if(s.length)location.href='anbar_etiket.php?k='+s.join(',');else alert('Əvvəl mal seçin.');};})()</script>
<style>.et-l label[hidden]{display:none}</style>
<?php axca_layout_end(); exit; endif; ?>
<div class="np"><div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><h1 style="margin:0">Etiket çapı</h1><?php if ($ger): ?><a class="btn ghost" style="margin-left:auto" href="<?= $ger ?>">← Qayıt</a><?php endif; ?></div>
<?php if ($msg): ?><div class="warn" style="margin-top:10px;<?= $msg[0] ? 'background:#e8f7ee;color:#116b35;border-color:#9ad3b0' : '' ?>"><?= axca_h($msg[1]) ?> <?= $msg[0] ? '<b>QR etiketi hazırdır: çap edib malın üstünə yapışdırın.</b>' : '' ?></div><?php endif; ?>
<section class="card et-o" style="margin-top:10px">
  <label>Etiketin ölçüsü<select class="inp" id="etS"><option value="58x40">58 × 40 mm (standart)</option><option value="60x40">60 × 40 mm</option><option value="50x30">50 × 30 mm</option><option value="40x30">40 × 30 mm</option><option value="100x60">100 × 60 mm</option><option value="a4">A4 vərəq, 3 × 8</option></select></label>
  <label>Hər maldan neçə etiket<select class="inp" id="etK"><option value="1">1 ədəd (standart)</option><?php if (array_filter($I, fn($x) => $x['sq'] > 1)): ?><option value="q">Malın sayı qədər</option><?php endif; ?><option value="2">2 ədəd</option><option value="3">3 ədəd</option><option value="5">5 ədəd</option><option value="10">10 ədəd</option></select></label>
  <label class="et-c"><input type="checkbox" id="etF"> Qiymət yazılsın</label>
  <button class="btn green" type="button" id="etB" style="padding:12px 20px">🖨 Çap et (<span id="etN"></span>)</button></section>
<section class="card" style="margin-top:10px;padding:6px 14px"><label class="et-w"><input type="checkbox" id="etA" checked><b>Hamısı</b><small class="muted" style="margin-left:auto">etiket sayı</small></label><div id="etW" style="max-height:300px;overflow:auto"></div></section>
<p class="muted" style="font-size:13px">Çap pəncərəsində printerinizi seçin, kənar boşluğu «Yoxdur», miqyası 100% qoyun.</p></div>
<div id="etP"></div><style id="etPg"></style>
<script src="assets/vendor/qrcode.js"></script>
<script>
(function(){
  const I=<?= json_encode($I, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>, D='<?= date('d.m.Y') ?>', $=i=>document.getElementById(i), esc=s=>String(s==null?'':s).replace(/[&<>"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
  const qr=(t,mm)=>{ const q=window.qrcode(0,'M'); q.addData(t); q.make(); const n=q.getModuleCount(); let d=''; for(let y=0;y<n;y++) for(let x=0;x<n;x++) if(q.isDark(y,x)) d+=`M${x+2} ${y+2}h1v1h-1z`; return `<svg viewBox="0 0 ${n+4} ${n+4}" style="width:${mm}mm;height:${mm}mm" shape-rendering="crispEdges"><path d="${d}" fill="#000"/></svg>`; };
  try{ const s=localStorage.getItem('an.et'); if(s&&[...$('etS').options].some(o=>o.value===s)) $('etS').value=s; $('etF').checked=localStorage.getItem('an.etf')==='1'; }catch(e){}
  const C=I.map(()=>1);
  function draw(){ const s=$('etS').value, [w,h]=s==='a4'?[70,37]:s.split('x').map(Number), f=$('etF').checked, m=Math.min(h-3.2,w*.42), z=Math.min(h/40,w/58);
    try{ localStorage.setItem('an.et',s); localStorage.setItem('an.etf',f?'1':'0'); }catch(e){}
    const one=x=>{ const Q=x.tip!=='M', nm=x.tip==='Q'?x.ad.split(' · ').slice(1).join(' · '):x.ad, len=x.olcu.replace(' mm','').length, os=Math.min(5.4*z,(w-m-5)/(len*.56));
      return `<div class="et" style="width:${w}mm;height:${h}mm">${qr(x.url,m)}<div><span class="k" style="font-size:${(Q?4.2:2.9)*z}mm">${esc(x.kod)}</span>${Q?`<span class="o" style="font-size:${os}mm">${esc(x.olcu.replace(' mm',''))}</span>`:''}${x.ust?`<span class="u" style="font-size:${2.9*z}mm">${esc(x.ust.toUpperCase())}</span>`:''}<b class="nm" style="font-size:${(Q?3:3.9)*z}mm">${esc(nm)}</b>${!Q&&x.olcu?`<span class="o" style="font-size:${Math.min(4.6*z,os)}mm">${esc(x.olcu)}</span>`:''}<span class="z" style="font-size:${2.5*z}mm">${esc((x.alis?[+(+x.q).toFixed(3)+' '+x.vahid,x.tr,x.ted]:[Q?x.tex:x.kat,x.yer?'Yer: '+x.yer:'',Q?D:'']).filter(Boolean).join(' · '))}</span>${f&&x.qiymet>0?`<span class="k" style="font-size:${3.2*z}mm">${x.qiymet<1?+x.qiymet.toFixed(4):x.qiymet.toFixed(2)} ₼ / ${esc(x.vahid)}</span>`:''}</div></div>`; };
    $('etP').className=s==='a4'?'a4':''; $('etP').innerHTML=I.map((x,i)=>C[i]?one(x).repeat(C[i]):'').join(''); $('etN').textContent=C.reduce((a,b)=>a+b,0); $('etB').disabled=!C.some(Boolean); $('etA').checked=C.every(Boolean);
    $('etPg').textContent=s==='a4'?'@page{size:A4;margin:0}':`@page{size:${w}mm ${h}mm;margin:0}`; }
  // hər mal ayrıca: çap olunsun / olunmasın, neçə etiket
  const std=i=>{ const v=$('etK').value; return v==='q'?I[i].sq:+v; };
  $('etW').innerHTML=I.map((x,i)=>`<label class="et-w"><input type="checkbox" data-i="${i}" checked><span>${esc(x.tip==='M'?(x.ad+' '+x.olcu).trim():x.ad+' '+x.olcu)}${x.q?` <small class="muted">${+(+x.q).toFixed(3)} ${esc(x.vahid)}</small>`:''}</span><input class="inp" data-n="${i}" type="number" inputmode="numeric" min="0" max="200" value="1" aria-label="Etiket sayı"></label>`).join('');
  const el=(a,i)=>$('etW').querySelector(`[data-${a}="${i}"]`), put=(i,n)=>{ C[i]=Math.max(0,Math.min(200,Math.round(n)||0)); el('i',i).checked=C[i]>0; if(document.activeElement!==el('n',i)) el('n',i).value=C[i]; };
  $('etW').addEventListener('input',e=>{ const d=e.target.dataset; if(d.i!==undefined) put(+d.i,e.target.checked?std(+d.i):0); else put(+d.n,+e.target.value); draw(); });
  $('etA').addEventListener('input',e=>{ const on=e.target.checked; I.forEach((x,i)=>put(i,on?std(i):0)); draw(); });
  $('etK').addEventListener('input',()=>{ I.forEach((x,i)=>{ if(C[i]) put(i,std(i)); }); draw(); });
  $('etB').onclick=()=>{ const a=I.filter((x,i)=>x.alis&&C[i]).map(x=>x.alis); if(a.length){ const f=new FormData(); f.append('csrf',<?= json_encode(axca_csrf()) ?>); f.append('cap',a.join(',')); fetch('anbar_etiket.php',{method:'POST',body:f,credentials:'same-origin',keepalive:true}).catch(()=>{}); } print(); };
  ['etS','etF'].forEach(i=>$(i).addEventListener('input',draw)); draw();
})();
</script>
<?php axca_layout_end();
