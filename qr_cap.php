<?php
/** qr_cap.php - sexin etiket çapı: ?k=S-1,A-3,… və ya ?s=<sifariş id>&n=detal|paket. Ölçü hər növ üçün ayrıca yadda qalır. Mal etiketi: anbar_etiket.php */
require_once __DIR__ . '/inc/auth_guard.php';
axca_guard_session(); axca_require_login();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/qr_lib.php';
$U = qz_user($conn, (int)$_SESSION['user_id']); qz_ensure($conn); $K = []; $s = (int)($_GET['s'] ?? 0); $n = (string)($_GET['n'] ?? ''); $xeber = ''; $geri = 'qr.php';
if ($s > 0) {
    $geri = 'qr.php?k=S-' . $s;
    if (qz_order_ok($conn, $U, $s)) { if ($n === 'paket') $K = array_map(fn($k) => 'K-' . $k['id'], qz_paketler($conn, $s)); else { qz_hazirla($conn, $s); $K = array_column(qz_parts($conn, $s), 'kod'); } }
    if (!$K) $xeber = $n === 'paket' ? 'Əvvəl sifarişin səhifəsində paket sayını yazın.' : 'Bu sifarişin kəsim siyahısı hələ yoxdur. Laminant və ya MDF hesabatı bitəndən sonra etiketlər burada görünəcək.';
} else foreach (array_slice(explode(',', (string)($_GET['k'] ?? '')), 0, 600) as $x) { $x = strtoupper(trim($x)); if (preg_match('/^(' . QZ_RE . '|W-\d{1,9})$/', $x)) $K[] = $x; }
$I = array_values(array_filter(array_map(fn($k) => qz_etiket($conn, $U, $k), $K))); if (!$I && $xeber === '') $xeber = 'Bu etiketi çap etməyə icazə yoxdur və ya kod tapılmadı.';
if (!$s && count($K) === 1 && $K[0][0] !== 'W') $geri = 'qr.php?k=' . $K[0]; elseif (!$s && $K && $K[0][0] === 'W') $geri = 'qr.php?k=S-' . qz_id($K[0]); elseif (!$s && ($U['staff'] || $U['anbar'])) $geri = 'qr_kodlar.php' . ($K ? '?b=' . $K[0][0] : '');
$nv = $K ? $K[0][0] : 'P'; $std = ['K' => '100x100', 'S' => '100x60', 'U' => '85x54', 'Y' => '100x60'][$nv] ?? '60x40'; $say = $nv === 'P' && $n === 'detal';
axca_layout_start('Etiket çapı', 'qrkod'); ?>
<style>
.et-o{display:flex;gap:10px;flex-wrap:wrap;align-items:end;margin-top:10px}.et-o label{display:flex;flex-direction:column;gap:4px;font-size:13px;color:var(--text2)}.et-o label[hidden]{display:none}.et-o .xx{flex-direction:row;align-items:center}.et-o .xx input{width:76px}
#etP{display:flex;flex-wrap:wrap;gap:10px;margin-top:14px}.et{box-sizing:border-box;background:#fff;color:#000;display:flex;gap:1.6mm;align-items:center;padding:1.8mm;overflow:hidden;box-shadow:0 1px 6px rgba(0,0,0,.25);border-radius:2px;font-family:Arial,sans-serif;line-height:1.14}.et svg{flex:0 0 auto;display:block}.et>div{min-width:0;flex:1;display:flex;flex-direction:column;gap:.8mm;max-height:100%}.et.v{flex-direction:column;justify-content:center;text-align:center}.et.v>div{flex:0 0 auto;width:100%;align-items:center}
.et .u{font-weight:700}.et .b{font-weight:800;white-space:nowrap}.et .n{font-weight:700;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;overflow-wrap:anywhere}.et .n.t{-webkit-line-clamp:4}.et .z{display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
@media print{body{background:#fff!important}.sidebar,.topbar,.np,.sidebar-overlay{display:none!important}.main{margin:0!important;padding:0!important}#etP{display:block;margin:0}.et{box-shadow:none;border-radius:0;break-inside:avoid;page-break-after:always}.et:last-child{page-break-after:auto}#etP.a4{display:grid;grid-template-columns:repeat(3,70mm);gap:0}#etP.a4 .et{page-break-after:auto;outline:.1mm solid #ccc}}
</style>
<div class="np"><div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><h1 style="margin:0">Etiket çapı</h1><a class="btn ghost" style="margin-left:auto" href="<?= axca_h($geri) ?>">← Qayıt</a></div>
<?php if ($xeber !== ''): ?><div class="warn" style="margin-top:12px;font-size:15px"><?= axca_h($xeber) ?></div><?php endif; if ($I): ?>
<section class="card et-o"><label>Etiketin ölçüsü<select class="inp" id="etS"><?php foreach (['60x40' => '60 × 40 mm', '58x40' => '58 × 40 mm', '50x30' => '50 × 30 mm', '40x30' => '40 × 30 mm', '85x54' => '85 × 54 mm (kart)', '100x60' => '100 × 60 mm', '100x100' => '100 × 100 mm', 'a4' => 'A4 vərəq, 3 × 8', 'x' => 'Öz ölçüm'] as $k => $l): ?><option value="<?= $k ?>"<?= $k === $std ? ' selected' : '' ?>><?= $l . ($k === $std ? ' (standart)' : '') ?></option><?php endforeach; ?></select></label>
<label class="xx" id="etX" hidden><input class="inp" id="etW" type="number" min="25" max="210" value="60" aria-label="En, mm"> × <input class="inp" id="etH" type="number" min="15" max="297" value="40" aria-label="Hündürlük, mm"> mm</label>
<label>Hər birindən<select class="inp" id="etK"><option value="1">1 etiket (standart)</option><option value="2">2 etiket</option><option value="3">3 etiket</option></select></label><button class="btn green" type="button" id="etB" style="padding:12px 20px">🖨 Çap et (<span id="etN"></span>)</button></section>
<?php if ($say): ?><p class="muted">Hər ədəd üçün ayrıca etiket çıxır. Etiketlər çap olunandan sonra Şkaf Cızım-dan yeni kəsim hesabatı göndərilmir, ona görə ölçülər son halda olanda çap edin.</p><?php endif; ?><p class="muted" style="font-size:13px">Çap pəncərəsində printerinizi seçin, kənar boşluğu «Yoxdur», miqyası 100% qoyun.</p><?php endif; ?></div>
<div id="etP"></div><style id="etPg"></style>
<?php if ($I): ?><script src="assets/vendor/qrcode.js"></script><script>
(function(){ const I=<?= json_encode($I, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>, NV=<?= json_encode('qz.et.' . $nv) ?>, $=i=>document.getElementById(i), esc=s=>String(s==null?'':s).replace(/[&<>"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
  const Q={}, qr=(t,mm)=>{ if(!Q[t]){ const q=window.qrcode(0,'M'); q.addData(t); q.make(); const n=q.getModuleCount(); let d=''; for(let y=0;y<n;y++) for(let x=0;x<n;x++) if(q.isDark(y,x)) d+=`M${x+2} ${y+2}h1v1h-1z`; Q[t]=[n+4,d]; } const [n,d]=Q[t]; return `<svg viewBox="0 0 ${n} ${n}" style="width:${mm}mm;height:${mm}mm" shape-rendering="crispEdges"><path d="${d}" fill="#000"/></svg>`; };
  try{ const v=JSON.parse(localStorage.getItem(NV)||'null'); if(v&&[...$('etS').options].some(o=>o.value===v[0])){ $('etS').value=v[0]; $('etW').value=v[1]; $('etH').value=v[2]; } }catch(e){}
  const cl=(v,a,b)=>Math.max(a,Math.min(b,+v||a));
  function draw(){ const s=$('etS').value; $('etX').hidden=s!=='x'; const [w,h]=s==='a4'?[70,37]:s==='x'?[cl($('etW').value,25,210),cl($('etH').value,15,297)]:s.split('x').map(Number), v=h/w>.8, m=v?Math.min(w-8,h*.5):Math.min(h-3.6,w*.42), tw=v?w-5:w-m-6, z=v?w/62:Math.min(h/40,w/58), c=+$('etK').value;
    try{ localStorage.setItem(NV,JSON.stringify([s,$('etW').value,$('etH').value])); }catch(e){}
    const one=x=>{ const fs=(t,k)=>Math.min(k*z,tw/(Math.max(1,t.length)*.6)); return `<div class="et${v?' v':''}" style="width:${w}mm;height:${h}mm">${qr(x.url,m)}<div><span class="u" style="font-size:${fs(x.ust,3.9)}mm">${esc(x.ust)}</span>${x.bas?`<span class="b" style="font-size:${fs(x.bas,6.4)}mm">${esc(x.bas)}</span>`:''}${x.ad?`<span class="n${x.bas?'':' t'}" style="font-size:${(x.bas?3.6:5)*z}mm">${esc(x.ad)}</span>`:''}${x.z.map(t=>`<span class="z" style="font-size:${2.9*z}mm">${esc(t)}</span>`).join('')}${x.gizli?'':`<span class="z" style="font-size:${2.5*z}mm">${esc(x.kod)}</span>`}</div></div>`; };
    $('etP').className=s==='a4'?'a4':''; $('etP').innerHTML=I.map(x=>one(x).repeat(c)).join(''); document.querySelectorAll('.et').forEach(e=>{ const d=e.lastElementChild, H=e.clientHeight-parseFloat(getComputedStyle(e).paddingTop)*2-(v?e.firstElementChild.getBoundingClientRect().height+6:0); d.style.maxHeight='none'; const r=d.scrollHeight/H; if(r>1) d.style.zoom=1/r; }); $('etN').textContent=I.length*c; $('etPg').textContent=s==='a4'?'@page{size:A4;margin:0}':`@page{size:${w}mm ${h}mm;margin:0}`; }
  ['etS','etK','etW','etH'].forEach(i=>$(i).addEventListener('input',draw)); $('etB').onclick=()=>print(); draw(); })();
</script><?php endif; axca_layout_end();
