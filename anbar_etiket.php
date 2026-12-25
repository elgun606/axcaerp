<?php
/** anbar_etiket.php - QR etiket çapı: material (M-12), list qalığı (Q-0003), detal (D-0001). Termo-printer və ya A4. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/anbar_qr_lib.php';
an_q_ensure($conn);
$ks = array_values(array_unique(array_filter(array_map('an_kod', explode(',', (string)($_GET['k'] ?? '')))))); $all = (string)($_GET['hamisi'] ?? '');
if ($all === 'q') $ks = array_column(d_rows($conn, "SELECT kod FROM detal_anbar WHERE tip='qaliq' AND status='var' ORDER BY id"), 'kod');
elseif ($all === 'm') $ks = array_map(fn($r) => 'M-' . $r['id'], d_rows($conn, 'SELECT id FROM materiallar ORDER BY ad'));
$I = []; foreach (array_slice($ks, 0, 600) as $k) if ($x = an_item($conn, $k)) $I[] = $x;
$base = 'https://' . preg_replace('/[^A-Za-z0-9.:\-]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'axcaerp.com')) . '/anbar_qr.php?k=';
foreach ($I as &$x) $x['url'] = $base . $x['kod'] . ($x['tip'] === 'M' ? '' : '#d=' . rtrim(strtr(base64_encode((string)json_encode(['q' => $x['kod']])), '+/', '-_'), '=')); unset($x);   // #d= — Şkaf Cızımın öz skaneri də tanısın
$ger = ['anbar' => 'anbar.php', 'detal' => 'detal_anbar.php', 'alis' => 'anbar_alis.php', 'qaime' => 'qaime.php'][(string)($_GET['geri'] ?? '')] ?? '';
$P = $I ? [] : array_merge(array_map(fn($m) => ['kod' => 'M-' . $m['id'], 'n' => trim($m['ad'] . ' ' . ($m['olcu'] ?? '')), 'g' => $m['kat_ad']], array_values(an_materials($conn))), array_map(fn($r) => ['kod' => $r['kod'], 'n' => ($r['tip'] === 'qaliq' ? 'Qalıq' : $r['ad']) . ' · ' . $r['material'] . ' ' . da_size($r), 'g' => $r['tip'] === 'qaliq' ? 'List qalıqları' : 'Hazır detallar'], da_list($conn, [])));
$msg = $_SESSION['et_flash'] ?? null; unset($_SESSION['et_flash']);
axca_layout_start('Anbar: etiket çapı', 'anbar'); ?><div class="np"><?php an_nav('etiket'); ?></div>
<style>
.et-o{display:flex;gap:10px;flex-wrap:wrap;align-items:end}.et-o label{display:flex;flex-direction:column;gap:4px;font-size:12.5px;color:var(--text2)}.et-c{flex-direction:row!important;align-items:center;font-size:14px!important;color:var(--text)!important;height:40px}
#etP{display:flex;flex-wrap:wrap;gap:10px;margin-top:14px}
.et{position:relative;box-sizing:border-box;background:#fff;color:#000;display:flex;gap:1.4mm;align-items:center;padding:1.6mm;overflow:hidden;box-shadow:0 1px 6px rgba(0,0,0,.25);border-radius:2px;font-family:Arial,sans-serif;line-height:1.12}
.et svg{flex:0 0 auto;display:block}.et div{min-width:0;flex:1;display:flex;flex-direction:column;gap:.7mm;max-height:100%}.et b{font-weight:800;letter-spacing:-.01em;overflow-wrap:anywhere}.et .k{font-weight:700}.et .o{font-weight:800;white-space:nowrap}.et .z{color:#222;overflow:hidden;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical}
.et .nm{display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden}
.et-l label{display:flex;gap:10px;align-items:center;padding:9px 0;border-bottom:1px solid var(--border)}.et-l input{width:20px;height:20px}
@media print{body{background:#fff!important}.sidebar,.topbar,.np,.sidebar-overlay{display:none!important}.main{margin:0!important;padding:0!important}#etP{display:block;margin:0}.et{box-shadow:none;border-radius:0;break-inside:avoid;page-break-after:always}.et:last-child{page-break-after:auto}#etP.a4{display:grid;grid-template-columns:repeat(3,70mm);gap:0}#etP.a4 .et{page-break-after:auto;outline:.1mm solid #ccc}}
</style>
<?php if (!$I): ?>
<h1>Etiket çapı</h1><p class="muted">Etiket çap olunacaq malları seçin.</p>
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
  <label>Hər maldan neçə ədəd<input class="inp" id="etK" type="number" min="1" max="200" value="1" style="width:120px"></label>
  <label class="et-c"><input type="checkbox" id="etF"> Qiymət yazılsın</label>
  <button class="btn green" type="button" onclick="print()" style="padding:12px 20px">🖨 Çap et (<span id="etN"></span>)</button></section>
<p class="muted" style="font-size:13px">Çap pəncərəsində printerinizi seçin, kənar boşluğu «Yoxdur», miqyası 100% qoyun.</p></div>
<div id="etP"></div><style id="etPg"></style>
<script src="assets/vendor/qrcode.js"></script>
<script>
(function(){
  const I=<?= json_encode($I, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>, D='<?= date('d.m.Y') ?>', $=i=>document.getElementById(i), esc=s=>String(s==null?'':s).replace(/[&<>"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
  const qr=(t,mm)=>{ const q=window.qrcode(0,'M'); q.addData(t); q.make(); const n=q.getModuleCount(); let d=''; for(let y=0;y<n;y++) for(let x=0;x<n;x++) if(q.isDark(y,x)) d+=`M${x+2} ${y+2}h1v1h-1z`; return `<svg viewBox="0 0 ${n+4} ${n+4}" style="width:${mm}mm;height:${mm}mm" shape-rendering="crispEdges"><path d="${d}" fill="#000"/></svg>`; };
  try{ const s=localStorage.getItem('an.et'); if(s&&[...$('etS').options].some(o=>o.value===s)) $('etS').value=s; $('etF').checked=localStorage.getItem('an.etf')==='1'; }catch(e){}
  function draw(){ const s=$('etS').value, [w,h]=s==='a4'?[70,37]:s.split('x').map(Number), n=Math.max(1,Math.min(200,+$('etK').value||1)), f=$('etF').checked, m=Math.min(h-3.2,w*.42), z=Math.min(h/40,w/58);
    try{ localStorage.setItem('an.et',s); localStorage.setItem('an.etf',f?'1':'0'); }catch(e){}
    const one=x=>{ const Q=x.tip!=='M', nm=x.tip==='Q'?x.ad.split(' · ').slice(1).join(' · '):x.ad, len=x.olcu.replace(' mm','').length, os=Math.min(5.4*z,(w-m-5)/(len*.56));
      return `<div class="et" style="width:${w}mm;height:${h}mm">${qr(x.url,m)}<div><span class="k" style="font-size:${(Q?4.2:2.9)*z}mm">${esc(x.kod)}</span>${Q?`<span class="o" style="font-size:${os}mm">${esc(x.olcu.replace(' mm',''))}</span>`:''}<b class="nm" style="font-size:${(Q?3:3.9)*z}mm">${esc(nm)}</b>${!Q&&x.olcu?`<span class="o" style="font-size:${Math.min(4.6*z,os)}mm">${esc(x.olcu)}</span>`:''}<span class="z" style="font-size:${2.5*z}mm">${esc([Q?x.tex:x.kat,x.yer?'Yer: '+x.yer:'',Q?D:''].filter(Boolean).join(' · '))}</span>${f&&x.qiymet>0?`<span class="k" style="font-size:${3.2*z}mm">${x.qiymet<1?+x.qiymet.toFixed(4):x.qiymet.toFixed(2)} ₼ / ${esc(x.vahid)}</span>`:''}</div></div>`; };
    $('etP').className=s==='a4'?'a4':''; $('etP').innerHTML=I.map(x=>{const h1=one(x);return h1.repeat(n);}).join(''); $('etN').textContent=I.length*n;
    $('etPg').textContent=s==='a4'?'@page{size:A4;margin:0}':`@page{size:${w}mm ${h}mm;margin:0}`; }
  ['etS','etK','etF'].forEach(i=>$(i).addEventListener('input',draw)); draw();
})();
</script>
<?php axca_layout_end();
