<?php
declare(strict_types=1);
/**
 * inc/anbar_sil.php - malların toplu silinməsi və geri qaytarılması.
 * Silinən mal və alış sətirləri anbar_silinen cədvəlinə köçür; hərəkət tarixçəsi, xərclər, borclar və ustadakı qeydlər yerində qalır, siyahıda görünmür.
 */
require_once __DIR__ . '/anbar_lib.php';
require_once __DIR__ . '/usta_lib.php';

function zb_ensure(mysqli $c): void { $c->query("CREATE TABLE IF NOT EXISTS anbar_silinen (id INT AUTO_INCREMENT PRIMARY KEY, nov VARCHAR(1) NOT NULL DEFAULT 'M', material_id INT NOT NULL, ad VARCHAR(190) NOT NULL, olcu VARCHAR(80) NOT NULL DEFAULT '', stok DECIMAL(12,3) NOT NULL DEFAULT 0, vahid VARCHAR(20) NOT NULL DEFAULT '', alis_max INT NOT NULL DEFAULT 0, data MEDIUMTEXT NOT NULL, user_id INT NOT NULL DEFAULT 0, tarix DATETIME NOT NULL, qayitdi DATETIME NULL, KEY m (material_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); }
/** Silinməsi diqqət istəyən mallar: [material_id => səbəb] */
function zb_bagli(mysqli $c): array {
    $o = []; $u = []; foreach (us_uzerinde($c) as $x) foreach ($x as $y) foreach ($y as $z) $u[(int)$z['material_id']] = ($u[(int)$z['material_id']] ?? 0) + (float)$z['q'] + (float)$z['gonder'];
    foreach ($u as $m => $q) if ($q > 0) $o[$m] = 'ustalarda ' . an_fmt((float)$q);
    foreach (an_demand($c) as $m => $d) $o[$m] = (isset($o[$m]) ? $o[$m] . ', ' : '') . count(array_unique(array_column($d['lines'], 'oid'))) . ' sifariş gözləyir';   // arxivdəki və silinmiş sifarişlər sayılmır
    foreach (d_rows($c, "SELECT material_id m, SUM(miqdar-geldi) q FROM anbar_alis WHERE status='yolda' GROUP BY material_id") as $r) if ((float)$r['q'] > 0) $o[(int)$r['m']] = (isset($o[(int)$r['m']]) ? $o[(int)$r['m']] . ', ' : '') . an_fmt((float)$r['q']) . ' yoldadır';
    return $o;
}
/** Malları sil. $hamisi: ustada, sifarişdə və yolda olanlar da silinsin. [ok, mesaj, silinən id-lər] */
function zb_sil(mysqli $c, array $ids, bool $hamisi, int $uid): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0))); if (!$ids) return [false, 'Əvvəl malları işarələyin.', []];
    zb_ensure($c); us_ensure($c); $B = zb_bagli($c); $ok = []; $qal = []; $c->begin_transaction();
    try {
        foreach (d_rows($c, 'SELECT * FROM materiallar WHERE id IN (' . implode(',', $ids) . ') FOR UPDATE') as $m) {
            $id = (int)$m['id']; $t = trim($m['ad'] . ' ' . ($m['olcu'] ?? '')); if (isset($B[$id]) && !$hamisi) { $qal[] = $t . ' (' . $B[$id] . ')'; continue; }
            $A = d_rows($c, "SELECT * FROM anbar_alis WHERE material_id=$id"); $X = array_map(fn($r) => (int)$r['id'], d_rows($c, "SELECT id FROM sifaris_aksesuar WHERE material_id=$id AND COALESCE(custom_ad,'')=''"));
            $j = json_encode(['m' => $m, 'alis' => $A, 'aks' => $X], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR); $ol = (string)($m['olcu'] ?? ''); $s = (float)$m['stok_say']; $v = (string)$m['vahid']; $mx = $A ? max(array_map(fn($r) => (int)$r['id'], $A)) : 0; $ad = (string)$m['ad'];
            $st = $c->prepare('INSERT INTO anbar_silinen (material_id, ad, olcu, stok, vahid, alis_max, data, user_id, tarix) VALUES (?,?,?,?,?,?,?,?,NOW())'); $st->bind_param('issdsisi', $id, $ad, $ol, $s, $v, $mx, $j, $uid); if (!$st->execute()) throw new RuntimeException($st->error); $st->close();
            if ($X) { $n = mb_substr($t, 0, 190); $st = $c->prepare('UPDATE sifaris_aksesuar SET custom_ad=? WHERE id IN (' . implode(',', $X) . ')'); $st->bind_param('s', $n); if (!$st->execute()) throw new RuntimeException($st->error); $st->close(); }   // sifariş və müqavilədə malın adı itməsin
            if (!$c->query("DELETE FROM anbar_alis WHERE material_id=$id") || !$c->query("DELETE FROM materiallar WHERE id=$id")) throw new RuntimeException($c->error); $ok[] = $id;
        }
        $c->commit();
    } catch (Throwable $e) { $c->rollback(); error_log('zb_sil: ' . $e->getMessage()); return [false, 'Silinmədi, heç nə dəyişmədi. Yenidən yoxlayın.', []]; }
    an_nomre($c); $n = count($qal); return [(bool)$ok, ($ok ? count($ok) . ' mal silindi. ' : 'Heç nə silinmədi. ') . ($n ? $n . ' mal saxlandı: ' . implode('; ', array_slice($qal, 0, 6)) . ($n > 6 ? ' və daha ' . ($n - 6) : '') . '.' : ''), $ok];
}
/** Silinmişlərdən geri qaytar ($ids: anbar_silinen.id) */
function zb_qaytar(mysqli $c, array $ids): array {
    $ids = array_values(array_filter(array_map('intval', $ids))); if (!$ids) return [false, 'Əvvəl malları işarələyin.']; zb_ensure($c); $n = 0; $k = []; $c->begin_transaction();
    $ins = function (string $t, array $r) use ($c): void { $r = array_filter($r, fn($x) => d_col($c, $t, (string)$x), ARRAY_FILTER_USE_KEY); $st = $c->prepare("INSERT INTO $t (`" . implode('`,`', array_keys($r)) . '`) VALUES (' . implode(',', array_fill(0, count($r), '?')) . ')'); $v = array_values($r); $st->bind_param(str_repeat('s', count($v)), ...$v); if (!$st->execute()) throw new RuntimeException($st->error); $st->close(); };
    try {
        foreach (d_rows($c, 'SELECT * FROM anbar_silinen WHERE nov=\'M\' AND qayitdi IS NULL AND id IN (' . implode(',', $ids) . ') FOR UPDATE') as $s) {
            if ($v = an_tap($c, (string)$s['ad'], (string)$s['olcu'])) { $k[] = trim($s['ad'] . ' ' . $s['olcu']) . ' (M-' . $v . ')'; continue; } $d = json_decode((string)$s['data'], true, 64, JSON_THROW_ON_ERROR);
            $ins('materiallar', $d['m']); foreach ($d['alis'] as $a) $ins('anbar_alis', $a); if ($d['aks']) $c->query('UPDATE sifaris_aksesuar SET custom_ad=NULL WHERE material_id=' . (int)$s['material_id'] . ' AND id IN (' . implode(',', array_map('intval', $d['aks'])) . ')'); $c->query('UPDATE anbar_silinen SET qayitdi=NOW() WHERE id=' . (int)$s['id']); $n++;
        }
        $c->commit();
    } catch (Throwable $e) { $c->rollback(); error_log('zb_qaytar: ' . $e->getMessage()); return [false, 'Qaytarılmadı, heç nə dəyişmədi.']; }
    return [$n > 0, ($n ? $n . ' mal geri qaytarıldı.' : 'Heç nə qaytarılmadı.') . ($k ? ' Anbarda artıq var: ' . implode('; ', array_slice($k, 0, 6)) . '.' : '')];
}
function zb_silinen(mysqli $c, string $nov = 'M'): array { return d_one($c, "SHOW TABLES LIKE 'anbar_silinen'") ? d_rows($c, 'SELECT s.id, s.material_id, s.ad, s.olcu, s.stok, s.vahid, s.tarix, u.login FROM anbar_silinen s LEFT JOIN users u ON u.id=s.user_id WHERE s.qayitdi IS NULL AND s.nov=\'' . ($nov === 'D' ? 'D' : 'M') . '\' ORDER BY s.id DESC LIMIT 2000') : []; }

/* ---------- list qalığı və detal ---------- */
function zb_detal_sil(mysqli $c, array $ids, int $uid): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0))); if (!$ids) return [false, 'Əvvəl sətirləri işarələyin.', []]; zb_ensure($c); $ok = []; $c->begin_transaction();
    try {
        foreach (d_rows($c, 'SELECT * FROM detal_anbar WHERE id IN (' . implode(',', $ids) . ') FOR UPDATE') as $r) {
            $id = (int)$r['id']; $ad = mb_substr($r['kod'] . ' · ' . ($r['ad'] !== '' ? $r['ad'] : $r['material']), 0, 190); $ol = da_size($r); $s = $r['status'] === 'var' ? (float)$r['say'] : 0.0; $v = 'eded'; $j = json_encode($r, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $st = $c->prepare("INSERT INTO anbar_silinen (nov, material_id, ad, olcu, stok, vahid, data, user_id, tarix) VALUES ('D',?,?,?,?,?,?,?,NOW())"); $st->bind_param('issdssi', $id, $ad, $ol, $s, $v, $j, $uid); if (!$st->execute()) throw new RuntimeException($st->error); $st->close();
            if (!$c->query("DELETE FROM detal_anbar WHERE id=$id")) throw new RuntimeException($c->error); $ok[] = $id;
        }
        $c->commit();
    } catch (Throwable $e) { $c->rollback(); error_log('zb_detal_sil: ' . $e->getMessage()); return [false, 'Silinmədi, heç nə dəyişmədi. Yenidən yoxlayın.', []]; }
    return [(bool)$ok, $ok ? count($ok) . ' sətir silindi.' : 'Tapılmadı.', $ok];
}
function zb_detal_qaytar(mysqli $c, array $ids): array {
    $ids = array_values(array_filter(array_map('intval', $ids))); if (!$ids) return [false, 'Əvvəl sətirləri işarələyin.']; zb_ensure($c); $n = 0; $k = []; $c->begin_transaction();
    try {
        foreach (d_rows($c, "SELECT * FROM anbar_silinen WHERE nov='D' AND qayitdi IS NULL AND id IN (" . implode(',', $ids) . ') ORDER BY id FOR UPDATE') as $s) {
            $r = json_decode((string)$s['data'], true, 64, JSON_THROW_ON_ERROR); if (d_one($c, "SELECT id FROM detal_anbar WHERE kod='" . $c->real_escape_string((string)$r['kod']) . "' OR id=" . (int)$r['id'])) { $k[] = $r['kod']; continue; }
            $r['updated_at'] = da_ms(); $st = $c->prepare('INSERT INTO detal_anbar (`' . implode('`,`', array_keys($r)) . '`) VALUES (' . implode(',', array_fill(0, count($r), '?')) . ')'); $v = array_values($r); $st->bind_param(str_repeat('s', count($v)), ...$v); if (!$st->execute()) throw new RuntimeException($st->error); $st->close();
            $c->query('UPDATE anbar_silinen SET qayitdi=NOW() WHERE id=' . (int)$s['id']); $n++;
        }
        $c->commit();
    } catch (Throwable $e) { $c->rollback(); error_log('zb_detal_qaytar: ' . $e->getMessage()); return [false, 'Qaytarılmadı, heç nə dəyişmədi.']; }
    return [$n > 0, ($n ? $n . ' sətir geri qaytarıldı.' : 'Heç nə qaytarılmadı.') . ($k ? ' Bu kodlar anbarda var: ' . implode(', ', array_slice($k, 0, 8)) . '.' : '')];
}
/** POST-dan geri qaytarılacaq sətirlər: siyahıdan seçilən (ids) və ya son silinənlər (mids). */
function zb_ids(mysqli $c, string $nov): array {
    $w = (string)($_POST['mids'] ?? ''); if ($w === '') return explode(',', (string)($_POST['ids'] ?? '')); $m = array_map('intval', explode(',', $w)); return array_column(array_filter(zb_silinen($c, $nov), fn($x) => in_array((int)$x['material_id'], $m, true)), 'id');
}

/* ---------- görünüş (anbar.php və detal_anbar.php üçün bir) ---------- */
function zb_geri(array $ids): void { ?><form method="post" style="display:inline-block;margin-left:8px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="qaytar"><input type="hidden" name="mids" value="<?= axca_h(implode(',', $ids)) ?>"><button class="btn ghost" type="submit" style="color:inherit;border-color:currentColor">↩ Geri qaytar</button></form><?php }
function zb_hamisi(int $n): void { ?><div class="sl-t"><label class="btn ghost"><input type="checkbox" id="selAll"> <span>Hamısını seç (<?= $n ?>)</span></label><span class="muted">Malları işarələyin, aşağıda «Sil» və «Etiket» düymələri çıxacaq.</span></div><?php }
function zb_bar(string $geri, string $izah, string $daha = ''): void { ?>
<form method="post" id="bulkForm" hidden><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" id="bAct"><input type="hidden" name="ids" id="bIds">
  <div class="sl-b"><b><span id="selN">0</span> seçilib</b><button type="button" id="bDel" class="btn danger">🗑 Sil</button><button type="button" class="btn green" id="selLbl">🏷 Etiket</button><?php if ($daha !== ''): ?><button type="button" class="btn sl-g" id="bMore" aria-expanded="false">Digər</button><?php endif; ?><button type="button" class="btn sl-g" id="selClr">Ləğv et</button></div>
  <?php if ($daha !== ''): ?><div class="sl-b" id="bM" hidden><?= $daha ?></div><?php endif; ?>
  <dialog id="dSil"><h3><span id="dN"></span> mal silinsin?</h3><p><?= axca_h($izah) ?> Səhv etsəniz, «Silinənlər» bölməsindən geri qaytara bilərsiniz.</p>
    <div id="dB" hidden><label for="dBs"><b><span id="dBn"></span></b> mal ustada, gözləyən sifarişdə və ya yoldadır:</label><ul id="dBl"></ul><select class="inp" name="bagli" id="dBs"><option value="saxla">Onları saxla, qalanını sil (standart)</option><option value="sil">Onları da sil</option></select></div>
    <div class="sl-d"><button type="button" class="btn ghost" id="dX">Ləğv et</button><button type="button" class="btn danger" data-act="bulk_del">🗑 Bəli, sil</button></div></dialog></form>
<style>.sl-t{display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin-top:12px;font-size:14px}.sl-t label{padding:11px 16px;font-weight:700;cursor:pointer}.sl-t input,.selRow,.sl-z input{width:22px;height:22px;accent-color:#257de0;cursor:pointer;flex:0 0 auto}
.sl-c label{display:flex;padding:8px;margin:-6px;cursor:pointer}#anT tr.on>td{background:#e5f0ff;color:#0f172a}#anT.sel tbody tr{cursor:pointer}
#bulkForm{position:sticky;bottom:10px;z-index:20;margin-top:10px;background:#0f172a;color:#fff;border-radius:14px;padding:10px 12px;box-shadow:0 6px 24px rgba(0,0,0,.35)}#bulkForm[hidden],.sl-b[hidden]{display:none}.sl-b{display:flex;gap:8px;align-items:center;flex-wrap:wrap}.sl-b>b{margin-right:auto;font-size:16px}.sl-b .btn{padding:11px 14px}.sl-g{background:transparent;color:#fff;border:1px solid #64748b}#bM{margin-top:10px;padding-top:10px;border-top:1px solid #334155}#bM span{display:flex;gap:6px;flex:1 1 300px}#bM .inp{flex:1;min-width:0;background:#fff;color:#0f172a}
#dSil{border:0;border-radius:16px;padding:20px;max-width:440px;width:calc(100% - 32px);box-sizing:border-box;background:var(--surface);color:var(--text)}#dSil::backdrop{background:rgba(15,23,42,.6)}#dSil h3{margin:0 0 8px;font-size:21px}#dSil p{line-height:1.5}#dSil ul{margin:8px 0;padding-left:18px;font-size:14px;max-height:160px;overflow:auto}#dSil select{width:100%;padding:12px;font-size:16px}.sl-d{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:16px}.sl-d .btn{justify-content:center;padding:14px;font-size:16px}
.sl-z{display:flex;gap:12px;align-items:center;padding:10px 0;border-top:1px solid var(--border)}.sl-z span{flex:1;min-width:0;overflow-wrap:anywhere}
@media(max-width:700px){#anT tr{position:relative}#anT td.sl-c{position:absolute;right:6px;top:6px;width:auto;padding:0;background:none!important;z-index:2}#anT td.sl-c::before{display:none}#anT td.sl-c label{margin:0;padding:10px}#anT td.sl-c+td{padding-right:58px;min-height:40px;box-sizing:border-box;text-align:left;display:block}#anT td.sl-c+td::before{display:none}.selRow{width:26px;height:26px}.sl-b>b{flex-basis:100%}.sl-b>.btn{flex:1 1 auto;justify-content:center;white-space:nowrap;padding:12px 8px}#bM span{flex-basis:100%;min-width:0}#bM .btn{padding:11px 10px;white-space:nowrap;font-size:14px}}</style>
<script>
(function(){ const $=i=>document.getElementById(i), T=$('anT'), all=$('selAll'); if(!T||!all) return; const R=[...document.querySelectorAll('.selRow')], sec=()=>R.filter(x=>x.checked);
 const upd=()=>{ const c=sec().length; $('selN').textContent=c; $('bulkForm').hidden=!c; all.checked=c>0&&c===R.length; all.indeterminate=c>0&&c<R.length; all.nextElementSibling.textContent=(all.checked?'Seçimi götür':'Hamısını seç')+' ('+R.length+')'; T.classList.toggle('sel',c>0); R.forEach(x=>x.closest('tr').classList.toggle('on',x.checked)); if(!c&&$('bM')){ $('bM').hidden=true; $('bMore').setAttribute('aria-expanded','false'); } };
 T.addEventListener('change',e=>{ if(e.target.classList.contains('selRow')) upd(); }); all.addEventListener('change',()=>{ R.forEach(x=>x.checked=all.checked); upd(); });
 T.addEventListener('click',e=>{ if(!sec().length||e.target.closest('a,button,input,select,label,summary,details')) return; const x=e.target.closest('tr')?.querySelector('.selRow'); if(!x) return; e.stopPropagation(); x.checked=!x.checked; upd(); });   // seçim açıqdırsa, sətrin istənilən yerinə toxunmaq onu işarələyir
 $('selLbl').onclick=()=>{ location.href='anbar_etiket.php?geri=<?= $geri ?>&k='+sec().map(x=>x.dataset.k).join(','); }; $('selClr').onclick=()=>{ R.forEach(x=>x.checked=false); upd(); };
 if($('bMore')) $('bMore').onclick=()=>{ $('bM').hidden=!$('bM').hidden; $('bMore').setAttribute('aria-expanded',String(!$('bM').hidden)); };
 $('bDel').onclick=()=>{ const S=sec(), B=S.filter(x=>x.dataset.b); $('dN').textContent=S.length; $('dB').hidden=!B.length; $('dBn').textContent=B.length; $('dBs').value='saxla'; $('dBl').innerHTML=''; B.slice(0,30).forEach(x=>{ const l=document.createElement('li'); l.textContent=x.getAttribute('aria-label').slice(5)+': '+x.dataset.b; $('dBl').append(l); }); if(B.length>30){ const l=document.createElement('li'); l.textContent='və daha '+(B.length-30); $('dBl').append(l); } $('dSil').showModal(); };
 $('dX').onclick=()=>$('dSil').close(); $('bulkForm').addEventListener('submit',e=>e.preventDefault());
 $('bulkForm').addEventListener('click',e=>{ const b=e.target.closest('[data-act]'); if(!b) return; if(b.dataset.act==='bulk_copy'&&!$('bulkForm').olcu.value.trim()){ $('bulkForm').olcu.focus(); return; } b.disabled=true; $('bAct').value=b.dataset.act; $('bIds').value=sec().map(x=>x.value).join(','); $('bulkForm').submit(); }); upd(); addEventListener('pageshow',upd); })();
</script>
<?php }
function zb_qutu(array $zib): void { if (!$zib) return; ?>
<section class="card" id="silinen" style="margin-top:12px"><details><summary style="cursor:pointer;font-weight:700;font-size:16px">🗑 Silinənlər (<?= count($zib) ?>)</summary>
  <form method="post" onsubmit="this.ids.value=[...this.querySelectorAll('.zb:checked')].map(x=>x.value).join(',')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="qaytar"><input type="hidden" name="ids">
  <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin:12px 0" class="sl-t"><label class="btn ghost"><input type="checkbox" onchange="this.form.querySelectorAll('.zb').forEach(x=>x.checked=this.checked)"> Hamısını seç</label><button class="btn" type="submit" style="padding:12px 16px">↩ Seçilənləri geri qaytar</button></div>
  <div style="max-height:420px;overflow:auto"><?php foreach ($zib as $z): ?><label class="sl-z"><input type="checkbox" class="zb" value="<?= (int)$z['id'] ?>"><span><b><?= axca_h(trim($z['ad'] . ' ' . $z['olcu'])) ?></b><br><small class="muted">qalıq <?= an_fmt((float)$z['stok']) ?> <?= axca_h(an_vahid((string)$z['vahid'])) ?> · <?= axca_h(date('d.m.Y H:i', strtotime((string)$z['tarix'])) . ($z['login'] ? ' · ' . $z['login'] : '')) ?></small></span></label><?php endforeach; ?></div></form></details></section>
<?php }
