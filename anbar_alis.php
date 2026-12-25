<?php
/** anbar_alis.php - alış: mallar yazılır (yolda) → ?s=<alış> səhifəsində QR etiketlər və qəbul → anbar və ya ustanovka. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_login();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/anbar_qr_lib.php';
$P = iz_require($conn); an_q_ensure($conn); $uid = (int)($_SESSION['user_id'] ?? 0);
$msg = $_SESSION['al_flash'] ?? null; unset($_SESSION['al_flash']); $old = $_SESSION['al_old'] ?? null; unset($_SESSION['al_old']);

$sen = preg_match('/^A\d{12,18}$|^-$/', (string)($_REQUEST['s'] ?? '')) ? (string)$_REQUEST['s'] : ''; $senQ = $sen === '-' ? '' : $sen;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $rows = array_values(array_filter((array)($_POST['r'] ?? []), 'is_array')); $act = (string)($_POST['act'] ?? '');
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) { $_SESSION['al_flash'] = [false, 'Sessiya xətası, yenidən yoxlayın.']; if ($act === '') $_SESSION['al_old'] = [$_POST, $rows]; }
    elseif ($act !== '') {   // alışın səhifəsindən: qəbul, təyinat, geri alma
        $id = (int)($_POST['id'] ?? 0); [$x, $yer, $oid] = al_dest($conn, (string)($_POST['hara'] ?? ''), (string)($_POST['sif'] ?? ''));
        $R = $id && $act !== 'geri' ? d_one($conn, AL_SEL . "WHERE a.id=$id") : null; $nm = $R ? al_name($R) : ''; $pul = ($_POST['pul'] ?? '') === 'qal' ? 'qal' : ''; $kim = $senQ !== '' ? al_title(al_docs($conn, "a.sened='$senQ'")[$senQ] ?? [['sened' => $senQ, 'tedarikci' => '']]) : 'alış';
        if ($act === 'hamisi') $r = iz_do($conn, 'qebul', ['sen' => $senQ], 'Alışın bütün mallarını qəbul: ' . $kim, $uid, $senQ);
        elseif ($act === 'geri') { $g = d_one($conn, "SELECT e.miqdar, m.ad, m.olcu FROM anbar_qebul e JOIN materiallar m ON m.id=e.material_id WHERE e.id=$id"); $r = $g ? iz_do($conn, 'geri', ['id' => $id], 'Qəbulu geri al: ' . al_name($g) . ', ' . an_fmt((float)$g['miqdar']), $uid, $senQ) : [false, 'Tapılmadı.']; }
        elseif ($act === 'bagla') $r = $R ? iz_do($conn, 'legv', ['id' => $id, 'pul' => $pul], 'Gəlməyəcək: ' . $nm . ', ' . an_fmt((float)$R['qaliq']) . ($pul ? ' (pul qalsın)' : ''), $uid, $senQ) : [false, 'Tapılmadı.'];
        elseif ($act === 'legv_ham') $r = iz_do($conn, 'legv', ['sen' => $senQ, 'pul' => $pul], 'Alışı ləğv et: ' . $kim . ($pul ? ' (pul qalsın)' : ''), $uid, $senQ);
        elseif ($act === 'duzelis') $r = $R ? iz_do($conn, 'duzelis', ['id' => $id, 'q' => an_q($_POST['nq'] ?? 0), 'f' => an_q($_POST['nf'] ?? 0), 'pul' => $pul], 'Düzəliş: ' . $nm . ', ' . an_fmt((float)$R['miqdar']) . ' × ' . an_qiy((float)$R['vahid_qiymet']) . ' → ' . an_fmt(an_q($_POST['nq'] ?? 0)) . ' × ' . an_qiy(an_q($_POST['nf'] ?? 0)) . ' ₼', $uid, $senQ) : [false, 'Tapılmadı.'];
        elseif ($x !== '') $r = [false, $x];
        elseif ($act === 'qebul') { $r = al_qebul($conn, $id, an_q($_POST['q'] ?? 0), $yer, $oid, $yer === 'ust' ? (int)($_POST['usta'] ?? 0) : 0, !empty($_POST['artiq']), $uid); if (!empty($r[2]) && !$r[0]) $_SESSION['al_artiq'] = $_POST; }
        elseif ($act === 'hara') { $conn->query("UPDATE anbar_alis SET teyinat='$yer', sifaris_id=" . ($oid ?: 'NULL') . " WHERE id=$id AND status='yolda'"); $r = [true, 'Yazıldı. Etiketdə də belə görünəcək.']; }
        else $r = [false, 'Tanınmadı.'];
        $_SESSION['al_flash'] = [(bool)$r[0], (string)$r[1]];
    }
    elseif (($_POST['tek'] ?? '') === '' || ($_POST['tek'] ?? '') === ($_SESSION['al_son'] ?? '')) $_SESSION['al_flash'] = [false, 'Bu alış artıq yazılıb.'];   // düymə iki dəfə basılıb
    else {
        $gz = !empty($_POST['indi']) && iz_lazim($conn, 'qebul', $uid); $h0 = $gz ? ['indi' => ''] + $_POST : $_POST; $r = an_buy($conn, $h0, $rows, $uid); [$ok, $m, $sen] = $r; if (!empty($r[4])) $_SESSION['al_oxsar'] = $r[4];
        if ($ok && $gz) $m .= ' ' . iz_do($conn, 'qebul', ['sen' => $sen], 'Alışın bütün mallarını qəbul: ' . (trim((string)($_POST['tedarikci'] ?? '')) ?: 'yeni alış'), $uid, $sen)[1];
        if ($ok) $_SESSION['al_son'] = (string)$_POST['tek']; else $_SESSION['al_old'] = [$_POST, $rows];
        $_SESSION['al_flash'] = [$ok, $m];
    }
    header('Location: anbar_alis.php' . ($sen !== '' ? '?s=' . $sen : '')); exit;
}
$flash = function () use ($msg) { if ($msg): ?><div class="warn" style="margin-top:12px;<?= $msg[0] ? 'background:#e8f7ee;color:#116b35;border-color:#9ad3b0' : 'background:#fdecea;color:#7f1d1d;border-color:#f5b5b0' ?>"><?= axca_h($msg[1]) ?></div><?php endif; };
if ($sen !== '') { require __DIR__ . '/inc/alis_sened.php'; exit; }
$mats = an_materials($conn); $cats = an_cats($conn); $J = [];
foreach ($mats as $m) $J[] = ['id' => (int)$m['id'], 'n' => trim($m['ad'] . ' ' . ($m['olcu'] ?? '')), 'v' => an_vahid((string)$m['vahid']), 'f' => (float)$m['vahid_qiymet'], 's' => (float)$m['stok_say'], 'k' => (string)$m['kat_ad']];
$sup = []; foreach (["SELECT DISTINCT ad t FROM tedarukculer", "SELECT DISTINCT tedarikci t FROM qaime", "SELECT DISTINCT tedarikci t FROM anbar_alis"] as $i => $q) if (d_table($conn, ['tedarukculer', 'qaime', 'anbar_alis'][$i])) foreach (d_rows($conn, $q) as $r) if (trim((string)$r['t']) !== '') $sup[trim((string)$r['t'])] = 1;
ksort($sup);
$ay = d_one($conn, "SELECT COALESCE(SUM(miqdar*vahid_qiymet),0) s, COUNT(DISTINCT sened) n FROM anbar_alis WHERE sened<>'' AND status<>'legv' AND tarix>='" . date('Y-m-01') . "'");
$W = al_docs($conn, "a.status='yolda'", 600); $G = array_diff_key(al_docs($conn, "a.sened<>'' AND a.status<>'legv'", 150), $W); $nW = array_sum(array_map('count', $W));
$full = []; if ($W) foreach (d_rows($conn, "SELECT sened, COUNT(*) n, SUM(status='alindi') g, SUM(miqdar*vahid_qiymet) s, SUM(etiket_at IS NULL) e FROM anbar_alis WHERE status<>'legv' AND sened<>'' GROUP BY sened") as $r) $full[$r['sened']] = $r;
$h = $old[0] ?? []; $ox = $_SESSION['al_oxsar'] ?? ''; unset($_SESSION['al_oxsar']); $gun = al_gec_gun($conn); $first = (int)($_GET['m'] ?? 0);
axca_layout_start('Anbar: alış', 'anbar'); an_nav('alis');
?>
<style>
.al-h{display:grid;grid-template-columns:repeat(3,1fr);gap:10px}.al-h label,.al-r label{display:flex;flex-direction:column;gap:4px;font-size:12.5px;color:var(--text2)}.al-h label[hidden]{display:none}.al-h .inp,.al-r .inp{width:100%}
.al-r{display:grid;grid-template-columns:minmax(200px,3fr) 1fr 1.1fr 1.2fr 40px;gap:8px;align-items:end;padding:10px 0;border-top:1px solid var(--border);position:relative}
.al-r .new{grid-column:1/-1;display:grid;grid-template-columns:1fr 1fr 1fr;gap:8px;background:var(--bg);padding:8px;border-radius:10px}.al-r .new[hidden]{display:none}
.al-i{font-size:12.5px;color:var(--text2);min-height:16px}.al-x{height:40px;border:1px solid var(--border);background:none;border-radius:8px;color:var(--bad);font-size:18px;cursor:pointer}
.al-n{position:relative}.al-l{position:absolute;left:0;right:0;top:100%;z-index:30;background:var(--surface);border:1px solid var(--border);border-radius:10px;box-shadow:0 10px 30px rgba(0,0,0,.18);max-height:300px;overflow:auto}
.al-l button{display:flex;width:100%;justify-content:space-between;gap:10px;padding:11px 12px;border:0;border-bottom:1px solid var(--border);background:none;color:var(--text);font:inherit;text-align:left;cursor:pointer}.al-l button.on,.al-l button:hover{background:var(--bg)}.al-l small{color:var(--text2);white-space:nowrap}
.al-f{display:flex;gap:12px;align-items:center;flex-wrap:wrap;padding-top:12px;border-top:2px solid var(--border)}.al-t{margin-left:auto;font-size:22px;font-weight:700}
@media(max-width:760px){.al-h{grid-template-columns:1fr 1fr}.al-h label:first-child,.al-h label:nth-child(4),.al-h label:nth-child(5){grid-column:1/-1}.al-r{grid-template-columns:1fr 1fr 1fr}.al-r .al-n{grid-column:1/3}.al-r .al-x{grid-column:3;grid-row:1}.al-r .al-i{grid-column:1/-1}.al-r .new{grid-template-columns:1fr 1fr}.al-f .btn{width:100%;justify-content:center;padding:14px}}
.al-d{display:flex;gap:12px;align-items:center;flex-wrap:wrap;padding:14px;border-top:1px solid var(--border);color:var(--text);text-decoration:none}.al-d:hover{background:var(--bg)}.al-d>span:first-child{flex:1;min-width:200px}.al-d small{color:var(--text2)}.al-b{display:inline-block;padding:4px 10px;border-radius:999px;font-size:12.5px;font-weight:600;background:#fef3c7;color:#92400e}.al-b.g{background:#dcfce7;color:#166534}.al-b.b{background:#dbeafe;color:#1e40af}
</style>
<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><h1 style="margin:0">Alış</h1><a class="btn ghost" style="margin-left:auto" href="qaime.php"><i class="bi bi-camera"></i> Qaimənin şəklindən yaz</a><a class="btn" href="anbar_qr.php?r=qebul"><i class="bi bi-qr-code-scan"></i> Gələn malı qəbul et</a></div>
<?php $flash(); if ($W): ?>
<section class="card" style="margin-top:12px;padding:0"><h3 style="margin:0;padding:14px">Gözlənilən mallar <span class="muted" style="font-weight:400">· <?= $nW ?> mal</span></h3>
<?php foreach ($W as $k => $L): $f = $full[$k] ?? ['n' => count($L), 'g' => 0, 's' => 0, 'e' => 0]; ?><a class="al-d" href="anbar_alis.php?s=<?= $k === '' ? '-' : axca_h((string)$k) ?>"><span><b><?= axca_h(al_title($L)) ?></b><br><small><?= $k !== '' ? axca_h(date('d.m.Y', strtotime((string)$L[0]['tarix']))) . ' · ' : '' ?><?= axca_h(mb_strimwidth(implode(', ', array_map('al_name', $L)), 0, 90, '…')) ?></small></span><?php if ((int)$f['e'] > 0 && $k !== ''): ?><span class="al-b b">🏷 <?= (int)$f['e'] ?> etiket çap olunmayıb</span><?php endif; ?><?php $gc = $k === '' ? 0 : max(array_map(fn($r) => al_gec($r, $gun), $L)); if ($gc): ?><span class="al-b" style="background:#fee2e2;color:#991b1b">⏰ <?= $gc ?> gündür gözlənilir</span><?php endif; ?><span class="al-b"><?= (int)$f['g'] ?> / <?= (int)$f['n'] ?> gəlib</span><?php if ((float)$f['s'] > 0): ?><b><?= an_pul((float)$f['s']) ?> ₼</b><?php endif; ?></a><?php endforeach; ?></section>
<?php endif; ?>
<h2 style="margin:18px 0 8px;font-size:19px">Yeni alış</h2>
<form method="post" class="card" id="alF" autocomplete="off"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="tek" value="<?= bin2hex(random_bytes(8)) ?>">
  <div class="al-h">
    <label>Kimdən alınıb<input class="inp" name="tedarikci" list="alSup" value="<?= axca_h($h['tedarikci'] ?? '') ?>" placeholder="Təchizatçı və ya mağaza"></label>
    <label>Tarix<input class="inp" type="date" name="tarix" value="<?= axca_h($h['tarix'] ?? date('Y-m-d')) ?>"></label>
    <label>Xərclərə yazılsın?<select class="inp" name="odenis" id="alP"><?php foreach (['' => 'Yox (standart)', 'nagd' => 'Bəli, ödənilib', 'nisye' => 'Bəli, nisyə (borc)'] as $k => $v): ?><option value="<?= $k ?>"<?= ($h['odenis'] ?? '') === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
    <?php al_form_hara($conn, $h); ?>
    <label id="alD" hidden>Borcun son tarixi<input class="inp" type="date" name="due" value="<?= axca_h($h['due'] ?? '') ?>"></label>
  </div>
  <div id="alR" style="margin-top:12px"></div>
  <button type="button" class="btn ghost" id="alA" style="margin:4px 0 12px">+ Başqa mal</button>
  <div class="al-f"><span class="al-t">Cəmi: <span id="alT">0.00</span> ₼</span><?php if ($ox !== ''): ?><label style="display:flex;gap:8px;align-items:center;flex-basis:100%;background:#fef3c7;color:#92400e;padding:12px;border-radius:10px"><input type="checkbox" name="tekrar" value="1" style="width:20px;height:20px"><span>Bu, başqa alışdır, təkrar deyil. <a href="anbar_alis.php?s=<?= axca_h($ox) ?>" target="_blank">Əvvəlki alışa bax</a></span></label><?php endif; ?><button class="btn green" type="submit" id="alS">Alışı yaz, etiketlərə keç</button></div>
</form>
<datalist id="alSup"><?php foreach ($sup as $s => $_): ?><option value="<?= axca_h($s) ?>"><?php endforeach; ?></datalist>

<section class="card" style="margin-top:14px;padding:0"><div style="padding:14px;display:flex;gap:10px;flex-wrap:wrap"><h3 style="margin:0">Bitmiş alışlar</h3><span class="muted" style="margin-left:auto">Bu ay: <?= (int)$ay['n'] ?> alış, <b><?= an_pul((float)$ay['s']) ?> ₼</b></span></div>
<?php foreach (array_slice($G, 0, 30, true) as $k => $L): $sm = array_sum(array_map(fn($r) => $r['miqdar'] * $r['vahid_qiymet'], $L)); ?><a class="al-d" href="anbar_alis.php?s=<?= axca_h((string)$k) ?>"><span><b><?= axca_h(al_title($L)) ?></b><br><small><?= axca_h(date('d.m.Y', strtotime((string)$L[0]['tarix']))) ?> · <?= axca_h(mb_strimwidth(implode(', ', array_map('al_name', $L)), 0, 90, '…')) ?></small></span><span class="al-b g">✓ <?= count($L) ?> mal qəbul olunub</span><b><?= an_pul($sm) ?> ₼</b></a>
<?php endforeach; if (!$G): ?><p class="muted" style="padding:0 14px 14px;margin:0">Hələ bitmiş alış yoxdur.</p><?php endif; ?></section>
<script>
(function(){
  const M=<?= json_encode($J, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>, C=<?= json_encode($cats, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_FORCE_OBJECT) ?>, V=<?= json_encode(AN_VAHID, JSON_UNESCAPED_UNICODE) ?>, OLD=<?= json_encode($old ? $old[1] : ($first && isset($mats[$first]) ? [['mid' => $first]] : []), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
  const box=document.getElementById('alR'), num=v=>parseFloat(String(v||'').replace(/\s/g,'').replace(',','.'))||0, f2=v=>v.toFixed(2), pr=v=>v<1&&Math.abs(v*100-Math.round(v*100))>1e-6?String(+v.toFixed(4)):v.toFixed(2), esc=s=>String(s==null?'':s).replace(/[&<>"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
  const norm=s=>String(s).replace(/İ/g,'i').replace(/I/g,'ı').toLowerCase().replace(/[əıöüşçğ]/g,c=>({'ə':'e','ı':'i','ö':'o','ü':'u','ş':'s','ç':'c','ğ':'g'}[c]));
  let k=0;
  function total(){ let t=0; box.querySelectorAll('.al-r').forEach(r=>t+=num(r.q('cem').value)); document.getElementById('alT').textContent=t.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g,' '); }
  function add(o,foc){ o=o||{}; const i=k++, d=document.createElement('div'); d.className='al-r';
    d.innerHTML=`<label class="al-n">Mal<input type="hidden" name="r[${i}][mid]"><input class="inp" name="r[${i}][ad]" placeholder="Ad yazın: petlə, tutacaq…"><div class="al-l" hidden></div></label>
      <label>Say<input class="inp" name="r[${i}][q]" inputmode="decimal"></label><label>1 ədədi, ₼<input class="inp" name="r[${i}][qiymet]" inputmode="decimal"></label><label>Cəmi, ₼<input class="inp" name="r[${i}][cem]" inputmode="decimal"></label><button type="button" class="al-x" aria-label="Sətri sil">×</button>
      <div class="new" hidden><label>Ölçü<input class="inp" name="r[${i}][olcu]" placeholder="məs. 35 mm"></label><label>Vahid<select class="inp" name="r[${i}][vahid]">${Object.entries(V).map(([a,b])=>`<option value="${a}">${b}</option>`).join('')}</select></label><label>Kateqoriya<select class="inp" name="r[${i}][kat]"><option value="0">—</option>${Object.entries(C).map(([a,b])=>`<option value="${a}">${esc(b)}</option>`).join('')}</select></label></div><div class="al-i" style="grid-column:1/-1"></div>`;
    const q=n=>d.querySelector(`[name="r[${i}][${n}]"]`), L=d.querySelector('.al-l'), inf=d.querySelector('.al-i'), nw=d.querySelector('.new'); d.q=q; let last='q', cur=-1, auto=true;
    const info=()=>{ const m=M.find(x=>x.id===+q('mid').value); nw.hidden=!!m||!q('ad').value.trim(); if(!m){ inf.textContent=q('ad').value.trim()?'Yeni mal: anbara ilk dəfə əlavə olunacaq.':''; return; }
      const f=num(q('qiymet').value), n=num(q('q').value); let s=`Anbarda ${+m.s.toFixed(3)} ${m.v}`+(n>0?` → ${+(m.s+n).toFixed(3)}`:'')+(m.f>0?` · əvvəlki qiymət ${pr(m.f)} ₼`:''); if(m.f>0&&f>0&&Math.abs(f/m.f-1)>.005) s+=f>m.f?` · ▲ ${Math.round((f/m.f-1)*100)}% bahalaşıb`:` · ▼ ${Math.round((1-f/m.f)*100)}% ucuzlaşıb`; inf.textContent=s; };
    const calc=w=>{ const n=num(q('q').value), f=num(q('qiymet').value), c=num(q('cem').value); if(w==='cem'){ last='cem'; if(n>0) q('qiymet').value=c>0?+(c/n).toFixed(4):''; } else { if(w==='qiymet') last='q'; if(last==='cem'&&w==='q'){ if(n>0&&c>0) q('qiymet').value=+(c/n).toFixed(4); } else q('cem').value=n>0&&f>0?f2(n*f):''; } info(); total(); };
    const pick=m=>{ q('mid').value=m.id; q('ad').value=m.n; L.hidden=true; if(m.f>0&&!q('qiymet').value) q('qiymet').value=m.f; calc('q'); q('q').focus(); };
    const list=()=>{ const w=norm(q('ad').value).split(/\s+/).filter(Boolean), r=M.filter(m=>{const h=norm(m.n+' '+m.k); return w.every(x=>h.includes(x));}).slice(0,30); cur=-1; L.innerHTML=r.map(m=>`<button type="button" data-i="${m.id}"><span>${esc(m.n)}</span><small>${+m.s.toFixed(3)} ${esc(m.v)}${m.f>0?' · '+pr(m.f)+' ₼':''}</small></button>`).join(''); L.hidden=!r.length; };
    q('ad').addEventListener('input',()=>{ q('mid').value=''; list(); info(); }); q('ad').addEventListener('focus',()=>{ if(!q('mid').value) list(); });
    q('ad').addEventListener('keydown',e=>{ const b=[...L.children]; if(L.hidden||!b.length) return; if(e.key==='ArrowDown'||e.key==='ArrowUp'){ e.preventDefault(); cur=(cur+(e.key==='ArrowDown'?1:-1)+b.length)%b.length; b.forEach((x,j)=>x.classList.toggle('on',j===cur)); b[cur].scrollIntoView({block:'nearest'}); } else if(e.key==='Enter'){ e.preventDefault(); (b[cur]||b[0]).dispatchEvent(new MouseEvent('mousedown',{bubbles:true})); } else if(e.key==='Escape') L.hidden=true; });
    L.addEventListener('mousedown',e=>{ const b=e.target.closest('button'); if(b){ e.preventDefault(); pick(M.find(m=>m.id===+b.dataset.i)); } }); q('ad').addEventListener('blur',()=>setTimeout(()=>L.hidden=true,150));
    L.addEventListener('click',e=>e.preventDefault());
    ['q','qiymet','cem'].forEach(n=>q(n).addEventListener('input',()=>calc(n)));
    d.querySelector('.al-x').onclick=()=>{ d.remove(); if(!box.children.length) add(); total(); };
    box.append(d);
    ['ad','q','qiymet','cem','olcu','vahid','kat'].forEach(n=>{ if(o[n]) q(n).value=o[n]; }); if(+o.mid){ const m=M.find(x=>x.id===+o.mid); if(m){ q('mid').value=m.id; q('ad').value=m.n; if(m.f>0&&!o.qiymet) q('qiymet').value=m.f; } } info(); if(foc) q('ad').focus(); }
  if(OLD.length) OLD.forEach(o=>add(o)); else add(); total();
  document.getElementById('alA').onclick=()=>add(null,true);
  const P=document.getElementById('alP'), sh=()=>document.getElementById('alD').hidden=P.value!=='nisye'; P.onchange=sh; sh();
  document.getElementById('alF').addEventListener('keydown',e=>{ if(e.key==='Enter'&&e.target.matches('input')) e.preventDefault(); });
  document.getElementById('alF').addEventListener('submit',e=>{ const b=document.getElementById('alS'); if(b.disabled){e.preventDefault();return;} b.disabled=true; b.textContent='Yazılır…'; });
  addEventListener('pageshow',e=>{ if(e.persisted) location.reload(); });
})();
</script>
<?php axca_layout_end();
