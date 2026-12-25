<?php
/** detal_anbar.php - Detal və qalıq anbarı: hazır detallar kateqoriya üzrə (məs. «41678 · Hazır rəf» → Polka), qalıqlar material üzrə. Şkaf Cızım ilə sinxron. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/anbar_qr_lib.php';
require_once __DIR__ . '/inc/anbar_sil.php';
an_q_ensure($conn); $uid = (int)($_SESSION['user_id'] ?? 0);
$msg = $_SESSION['da_flash'] ?? null; unset($_SESSION['da_flash']);
$last = $_SESSION['da_last'] ?? [];

$qs = array_filter(['q' => (string)($_GET['q'] ?? ''), 'tip' => (string)($_GET['tip'] ?? ''), 'mat' => (string)($_GET['mat'] ?? ''), 'kat' => (string)($_GET['kat'] ?? ''), 'hamisi' => !empty($_GET['hamisi']) ? '1' : ''], fn($v) => $v !== '');
$self = 'detal_anbar.php' . ($qs ? '?' . http_build_query($qs) : '');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $a = (string)($_POST['act'] ?? ''); $id = (int)($_POST['id'] ?? 0);
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) {
        if ($a === 'inline') { header('Content-Type: application/json; charset=utf-8'); echo json_encode(['ok' => false, 'msg' => 'Sessiya xətası, səhifəni yeniləyin.']); exit; }
        $_SESSION['da_flash'] = [false, 'Sessiya xətası, səhifəni yeniləyin.'];
    } elseif ($a === 'inline') {
        header('Content-Type: application/json; charset=utf-8');
        $r = da_set($conn, $id, (string)($_POST['f'] ?? ''), (string)($_POST['v'] ?? ''));
        echo json_encode(['ok' => (bool)$r[0], 'msg' => (string)$r[1]], JSON_UNESCAPED_UNICODE); exit;
    } elseif ($a === 'add') {
        $f = ['tip' => (string)($_POST['tip'] ?? 'detal'), 'kateqoriya' => (string)($_POST['kateqoriya'] ?? ''), 'ad' => (string)($_POST['ad'] ?? ''), 'material' => (string)($_POST['material'] ?? ''), 'qalinliq' => str_replace(',', '.', (string)($_POST['qalinliq'] ?? '18')), 'yer' => (string)($_POST['yer'] ?? ''), 'qeyd' => (string)($_POST['qeyd'] ?? ''), 'tekstura' => (string)($_POST['tekstura'] ?? ''), 'menbe' => 'əl ilə (ERP)'];
        // bir neçə ölçü: «760×280×12, 560×280×4» (sonuncu rəqəm — say)
        $lines = array_values(array_filter(array_map('trim', preg_split('/[\n;,]+/', (string)($_POST['olculer'] ?? '')))));
        if (!$lines && ($_POST['uzun'] ?? '') !== '') $lines = [(string)$_POST['uzun'] . '×' . (string)($_POST['en'] ?? '') . '×' . max(1, (int)($_POST['say'] ?? 1))];
        $ok = 0; $err = []; $kods = [];
        foreach ($lines as $ln) {
            if (!preg_match('/^(\d+(?:[.,]\d+)?)\s*[x×*х]\s*(\d+(?:[.,]\d+)?)(?:\s*[x×*х]\s*(\d+))?$/u', $ln, $m)) { $err[] = '«' . $ln . '» oxunmadı'; continue; }
            $r = da_add($conn, $f + ['uzun' => str_replace(',', '.', $m[1]), 'en' => str_replace(',', '.', $m[2]), 'say' => isset($m[3]) && $m[3] !== '' ? (int)$m[3] : 1], $uid);
            if ($r[0]) { $ok++; $kods[] = explode(' ', $r[1])[0]; } else $err[] = $r[1];
        }
        if (!$lines) $err[] = 'Ölçünü yazın (məs. 760×280×12 — uzunluq × en × say).';
        $_SESSION['da_flash'] = [$ok > 0, ($ok ? $ok . ' sətir anbara yazıldı: ' . implode(', ', array_slice($kods, 0, 6)) . (count($kods) > 6 ? '…' : '') . '. ' : '') . implode('; ', array_slice($err, 0, 4))];
        if ($ok) { $_SESSION['et_flash'] = $_SESSION['da_flash']; unset($_SESSION['da_flash']); header('Location: anbar_etiket.php?k=' . rawurlencode(implode(',', $kods)) . '&geri=detal'); $_SESSION['da_last'] = ['tip' => $f['tip'], 'kateqoriya' => $f['kateqoriya'], 'ad' => $f['ad'], 'material' => $f['material'], 'qalinliq' => $f['qalinliq'], 'yer' => $f['yer'], 'tekstura' => $f['tekstura']]; exit; }
        $_SESSION['da_last'] = ['tip' => $f['tip'], 'kateqoriya' => $f['kateqoriya'], 'material' => $f['material'], 'qalinliq' => $f['qalinliq'], 'ad' => $f['ad'], 'yer' => $f['yer'], 'tekstura' => $f['tekstura']];
    } elseif ($a === 'move') {
        $d = (int)($_POST['d'] ?? 0); if ($d === 0) $d = -1;
        $_SESSION['da_flash'] = da_move($conn, $id, $d, trim((string)($_POST['qeyd'] ?? '')), $uid);
    } elseif ($a === 'del') {
        $_SESSION['da_flash'] = zb_detal_sil($conn, [$id], $uid);
    } elseif ($a === 'bulk_del') {
        $_SESSION['da_flash'] = zb_detal_sil($conn, explode(',', (string)($_POST['ids'] ?? '')), $uid);
    } elseif ($a === 'qaytar') {
        $_SESSION['da_flash'] = zb_detal_qaytar($conn, zb_ids($conn, 'D'));
    }
    header('Location: ' . $self . (($a === 'add') ? '#yeni' : '')); exit;
}

$all = da_list($conn, []); $rows = da_list($conn, $qs);
$groups = da_groups($rows); $mats = da_mat_list($conn); $cats = da_cat_list($conn);
$nD = 0; $nDq = 0; $nQ = 0; $aQ = 0.0; $byMat = [];
foreach ($all as $r) {
    $n = (int)$r['say']; $k = $r['material'];
    if (!isset($byMat[$k])) $byMat[$k] = ['d' => 0, 'q' => 0];
    if ($r['tip'] === 'qaliq') { $nQ++; $aQ += $r['uzun'] * $r['en'] / 1e6; $byMat[$k]['q']++; } else { $nD++; $nDq += $n; $byMat[$k]['d'] += $n; }
}
ksort($byMat);
$hid = (int)($_GET['h'] ?? 0); $hist = $hid > 0 ? d_rows($conn, "SELECT h.*, u.login FROM detal_anbar_hist h LEFT JOIN users u ON u.id=h.user_id WHERE h.detal_id=$hid ORDER BY h.id DESC LIMIT 40") : [];
$hrow = $hid > 0 ? d_one($conn, "SELECT * FROM detal_anbar WHERE id=$hid") : [];
$csrf = axca_csrf();
axca_layout_start('List qalığı və detal anbarı', 'anbar'); an_nav('detal');
?>
<style>
.da-tabs{display:flex;gap:6px;flex-wrap:wrap}.da-tabs a{padding:7px 14px;border-radius:999px;background:#eef2f7;color:#334155;text-decoration:none;font-weight:600}.da-tabs a.on{background:#1f6feb;color:#fff}
.da-chips{display:flex;gap:6px;flex-wrap:wrap;margin-top:10px}.da-chip{padding:5px 10px;border-radius:999px;background:#f1f5f9;border:1px solid #e2e8f0;color:#0f172a;text-decoration:none;font-size:13px}.da-chip.on{background:#dbeafe;border-color:#93c5fd}
.da-g{margin-top:12px;padding:0;overflow:hidden}.da-gh{display:flex;gap:10px;align-items:center;padding:10px 14px;background:#f8fafc;border-bottom:1px solid #e5e7eb}.da-gh h3{margin:0;font-size:16px}.da-gh .cnt{margin-left:auto;color:#64748b;font-size:13px}
.da-q .da-gh{background:#ecfdf5}.da-kod{font-family:ui-monospace,Menlo,monospace;font-weight:700}.da-used td{opacity:.55}
td.ed{cursor:pointer}td.ed:hover{background:#eef5ff;outline:1px dashed #93c5fd}td.ed input{width:100%;min-width:90px;box-sizing:border-box}
.da-tx{border:1px solid #d1d5db;background:#fff;border-radius:6px;padding:0 6px;font-size:12px;cursor:pointer;color:#6b7280}.da-tx.on{background:#fef3c7;border-color:#f59e0b;color:#92400e;font-weight:600}
.da-act{display:flex;gap:4px;flex-wrap:wrap;justify-content:flex-end}.da-act form{margin:0}.da-act .btn{padding:5px 9px;font-size:13px}
.fgrid label{display:flex;flex-direction:column;gap:4px;font-size:13px;color:#555}.fgrid .inp,.fgrid select,.fgrid textarea{width:100%;box-sizing:border-box}
</style>
<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><h1 style="margin:0">List qalığı və detal</h1>
  <span style="margin-left:auto;display:flex;gap:8px;flex-wrap:wrap"><?php $zib = zb_silinen($conn, 'D'); if ($zib): ?><a class="btn ghost" href="#silinen" onclick="document.querySelector('#silinen details').open=true">🗑 Silinənlər (<?= count($zib) ?>)</a><?php endif; ?><a class="btn ghost" href="anbar_etiket.php?hamisi=q">🏷 Bütün qalıqlara etiket</a><a class="btn" href="#yeni">+ Hazır detal əlavə et</a></span></div>
<?php if ($msg): ?><div class="warn" style="margin-top:12px;<?= $msg[0] ? 'background:#e8f7ee;color:#116b35;border-color:#9ad3b0' : 'background:#fdecea;color:#7f1d1d;border-color:#f5b5b0' ?>"><?= axca_h($msg[1]) ?><?php if (!empty($msg[2])) zb_geri($msg[2]); ?></div><?php endif; ?>
<div class="kpis" style="margin-top:12px">
  <div class="card kpi"><div class="l">Hazır detal</div><div class="v"><?= $nDq ?></div><div class="muted" style="font-size:12px"><?= $nD ?> növ</div></div>
  <div class="card kpi"><div class="l">Qalıq (lövhə parçası)</div><div class="v"><?= $nQ ?></div><div class="muted" style="font-size:12px"><?= number_format($aQ, 2) ?> m²</div></div>
  <div class="card kpi"><div class="l">Material / rəng</div><div class="v"><?= count($byMat) ?></div></div>
</div>

<section class="card da-quick" style="margin-top:12px;border-left:4px solid #00b894"><h3 style="margin-top:0">Yeni list qalığı</h3>
  <form method="post" class="fgrid"><input type="hidden" name="csrf" value="<?= axca_h($csrf) ?>"><input type="hidden" name="act" value="add"><input type="hidden" name="tip" value="qaliq"><input type="hidden" name="cap" value="1"><?php $lq = ($last['tip'] ?? '') === 'qaliq' ? $last : []; ?>
    <label class="w2">Material / rəng<input class="inp" name="material" list="daMats" required value="<?= axca_h($lq['material'] ?? '') ?>" placeholder="məs. Ağ mat Embawood"></label>
    <label>Uzunluq, mm<input class="inp" name="uzun" type="number" inputmode="numeric" min="1" max="6000" required placeholder="860"></label>
    <label>En, mm<input class="inp" name="en" type="number" inputmode="numeric" min="1" max="6000" required placeholder="420"></label>
    <label>Qalınlıq<input class="inp" name="qalinliq" inputmode="decimal" value="<?= axca_h($lq['qalinliq'] ?? '18') ?>"></label>
    <label>Tekstura<select class="inp" name="tekstura"><?php foreach (['' => 'Yoxdur', '1' => '↔ uzunluq boyunca', '2' => '↕ en boyunca'] as $k => $lab): ?><option value="<?= $k ?>" <?= (string)($lq['tekstura'] ?? '') === (string)$k ? 'selected' : '' ?>><?= $lab ?></option><?php endforeach; ?></select></label>
    <label>Yer<input class="inp" name="yer" value="<?= axca_h($lq['yer'] ?? '') ?>" placeholder="məs. A-rəfi"></label>
    <button class="btn green" type="submit">🏷 Anbara yaz və etiketi çap et</button></form>
  <p class="muted" style="margin:8px 0 0;font-size:13px">Qalıq öz Q-nömrəsini alır, ölçüsü və QR kodu olan etiket açılır: çap edib listin üstünə yapışdırın.</p></section>
<style>.da-quick .fgrid{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;align-items:end}.da-quick .w2{grid-column:span 2}@media(max-width:700px){.da-quick .fgrid{grid-template-columns:1fr 1fr}.da-quick .btn{grid-column:1/-1;justify-content:center;padding:13px}}</style>
<section class="card" style="margin-top:12px">
  <div class="da-tabs"><?php foreach (['' => 'Hamısı', 'detal' => 'Hazır detallar', 'qaliq' => 'Qalıqlar'] as $t => $lab): $pq = $qs; unset($pq['tip']); if ($t !== '') $pq['tip'] = $t; ?><a class="<?= ($qs['tip'] ?? '') === $t ? 'on' : '' ?>" href="<?= axca_h('detal_anbar.php' . ($pq ? '?' . http_build_query($pq) : '')) ?>"><?= $lab ?></a><?php endforeach; ?></div>
  <form method="get" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:10px">
    <?php if (!empty($qs['tip'])): ?><input type="hidden" name="tip" value="<?= axca_h($qs['tip']) ?>"><?php endif; ?>
    <input class="inp" type="search" name="q" value="<?= axca_h($qs['q'] ?? '') ?>" placeholder="Axtar: ağ mat embawood, polka, 41678, 600×300…" style="flex:1;min-width:220px">
    <select class="inp" name="mat" style="width:auto" onchange="this.form.submit()"><option value="">Bütün materiallar</option><?php foreach ($byMat as $m => $b): ?><option value="<?= axca_h($m) ?>" <?= ($qs['mat'] ?? '') === $m ? 'selected' : '' ?>><?= axca_h($m) ?></option><?php endforeach; ?></select>
    <select class="inp" name="kat" style="width:auto" onchange="this.form.submit()"><option value="">Bütün kateqoriyalar</option><?php foreach (array_unique(array_filter(array_map(fn($r) => $r['kateqoriya'], $all))) as $k): ?><option value="<?= axca_h($k) ?>" <?= ($qs['kat'] ?? '') === $k ? 'selected' : '' ?>><?= axca_h($k) ?></option><?php endforeach; ?></select>
    <label style="display:flex;gap:6px;align-items:center;font-size:13px"><input type="checkbox" name="hamisi" value="1" <?= !empty($qs['hamisi']) ? 'checked' : '' ?> onchange="this.form.submit()"> istifadə olunanlar da</label>
    <button class="btn" type="submit">Axtar</button><?php if ($qs): ?><a class="btn ghost" href="detal_anbar.php">Təmizlə</a><?php endif; ?>
  </form>
  <?php if ($byMat): ?><div class="da-chips"><?php foreach ($byMat as $m => $b): ?><a class="da-chip <?= ($qs['mat'] ?? '') === $m ? 'on' : '' ?>" href="<?= axca_h('detal_anbar.php?' . http_build_query(['mat' => $m])) ?>"><b><?= axca_h($m) ?></b> · <?= $b['d'] ?> detal<?= $b['q'] ? ', ' . $b['q'] . ' qalıq' : '' ?></a><?php endforeach; ?></div><?php endif; ?>
  <p class="muted" style="margin:10px 0 0;font-size:13px">Ölçü ilə axtarış: «600×300» — bu ölçüdə və ya daha böyük olanlar; «760» — uzunluğu və ya eni 760 olanlar. Asistentə də yaza bilərsiniz: «ağ mat Embawood hansı ölçüdə detal var?». Qalıqlar Şkaf Cızımdakı «Qalıq anbarı» ilə avtomatik eynidir, kəsimdə əvvəl onlardan istifadə olunur.</p>
</section>

<?php if ($hid > 0 && $hrow): ?>
<section class="card" style="margin-top:12px;border-left:4px solid #257de0"><div style="display:flex;gap:8px;align-items:center"><h3 style="margin:0">Tarixçə: <?= axca_h($hrow['kod'] . ' · ' . $hrow['ad'] . ' ' . da_size(['uzun' => (int)$hrow['uzun'], 'en' => (int)$hrow['en'], 'qalinliq' => $hrow['qalinliq']])) ?></h3><a class="btn ghost" style="margin-left:auto" href="<?= axca_h($self) ?>">Bağla</a></div>
<div class="scroll"><table class="rt"><thead><tr><th>Tarix</th><th class="n">Miqdar</th><th>Qeyd</th><th>Kim</th></tr></thead><tbody>
<?php foreach ($hist as $h): ?><tr><td data-l="Tarix"><?= axca_h(substr((string)$h['tarix'], 0, 16)) ?></td><td class="n" data-l="Miqdar"><?= (int)$h['miqdar'] > 0 ? '<span style="color:#166534">+' . (int)$h['miqdar'] . '</span>' : '<span style="color:#991b1b">' . (int)$h['miqdar'] . '</span>' ?></td><td data-l="Qeyd"><?= axca_h((string)$h['qeyd']) ?></td><td data-l="Kim"><?= axca_h((string)($h['login'] ?? '')) ?: '—' ?></td></tr><?php endforeach; ?>
<?php if (!$hist): ?><tr><td colspan="4" class="muted">Hərəkət yoxdur.</td></tr><?php endif; ?></tbody></table></div></section>
<?php endif; ?>

<?php if ($rows) zb_hamisi(count($rows)); ?><div id="anT">
<?php foreach ($groups as $g): $isQ = $g['tip'] === 'qaliq'; ?>
<section class="card da-g <?= $isQ ? 'da-q' : '' ?>"><div class="da-gh"><h3><?= $isQ ? '▣ Qalıqlar — ' : '🗂 ' ?><?= axca_h($g['ad']) ?></h3><span class="cnt"><?= $g['say'] ?> ədəd<?= $isQ ? ' · ' . number_format($g['m2'], 2) . ' m²' : '' ?></span></div>
<div class="scroll"><table class="rt"><thead><tr><th style="width:44px"></th><th>Kod</th><?= $isQ ? '' : '<th>Detal</th><th>Kateqoriya</th>' ?><th>Material</th><th>Ölçü (mm)</th><?= $isQ ? '' : '<th class="n">Say</th>' ?><th>Yer</th><th><?= $isQ ? 'Haradan qalıb' : 'Qeyd' ?></th><th></th></tr></thead><tbody>
<?php foreach ($g['rows'] as $r): $live = $r['status'] === 'var'; $rid = (int)$r['id']; ?>
<tr class="<?= $live ? '' : 'da-used' ?>">
  <td class="sl-c"><label><input type="checkbox" class="selRow" value="<?= $rid ?>" data-k="<?= axca_h($r['kod']) ?>" aria-label="Seç: <?= axca_h($r['kod']) ?>"></label></td>
  <td data-l="Kod"><span class="da-kod"><?= axca_h($r['kod']) ?></span><?= $live ? '' : '<br><small style="color:#991b1b">istifadə olunub ' . axca_h(substr((string)$r['used_at'], 0, 10)) . '</small>' ?></td>
  <?php if (!$isQ): ?><td class="ed" data-l="Detal" data-f="ad" data-i="<?= $rid ?>" data-v="<?= axca_h($r['ad']) ?>"><b><?= axca_h($r['ad']) ?></b></td>
  <td class="ed" data-l="Kateqoriya" data-f="kateqoriya" data-i="<?= $rid ?>" data-v="<?= axca_h($r['kateqoriya']) ?>" data-list="daCats"><?= axca_h($r['kateqoriya']) ?: '<span class="muted">—</span>' ?></td><?php endif; ?>
  <td class="ed" data-l="Material" data-f="material" data-i="<?= $rid ?>" data-v="<?= axca_h($r['material']) ?>" data-list="daMats"><?= axca_h($r['material']) ?></td>
  <td class="ed" data-l="Ölçü" data-f="olcu" data-i="<?= $rid ?>" data-v="<?= axca_h(da_size($r)) ?>"><b><?= axca_h(da_size($r)) ?></b> <button type="button" class="da-tx<?= $r['tekstura'] !== '' ? ' on' : '' ?>" data-i="<?= $rid ?>" data-g="<?= axca_h($r['tekstura']) ?>" title="<?= axca_h($r['tekstura'] !== '' ? ucfirst(da_tex_text($r)) . ' — dəyişmək üçün basın' : 'Teksturasız — tekstura istiqaməti qeyd etmək üçün basın') ?>"><?= $r['tekstura'] !== '' ? da_tex_sign($r) . ' ' . ($r['tekstura'] === 'L' ? (int)$r['uzun'] : (int)$r['en']) : '≡' ?></button></td>
  <?php if (!$isQ): ?><td class="n ed" data-l="Say" data-f="say" data-i="<?= $rid ?>" data-v="<?= $live ? (int)$r['say'] : 0 ?>"><b><?= $live ? (int)$r['say'] : 0 ?></b></td><?php endif; ?>
  <td class="ed" data-l="Yer" data-f="yer" data-i="<?= $rid ?>" data-v="<?= axca_h($r['yer']) ?>"><?= axca_h($r['yer']) ?: '<span class="muted">—</span>' ?></td>
  <td <?= $isQ ? '' : 'class="ed" data-f="qeyd" data-i="' . $rid . '" data-v="' . axca_h($r['qeyd']) . '"' ?> data-l="<?= $isQ ? 'Mənbə' : 'Qeyd' ?>"><small><?= axca_h($isQ ? $r['menbe'] : $r['qeyd']) ?></small><?= $isQ ? '<br><small class="muted">' . axca_h(substr((string)$r['created_at'], 0, 10)) . '</small>' : '' ?></td>
  <td><div class="da-act">
    <?php if ($isQ): ?>
      <form method="post"><input type="hidden" name="csrf" value="<?= axca_h($csrf) ?>"><input type="hidden" name="act" value="move"><input type="hidden" name="id" value="<?= $rid ?>"><input type="hidden" name="d" value="<?= $live ? -1 : 1 ?>"><button class="btn <?= $live ? '' : 'ghost' ?>" type="submit" title="<?= $live ? 'Qalıq kəsildi — anbardan çıxar' : 'Anbara qaytar' ?>"><?= $live ? '✓ İstifadə' : '↩ Qaytar' ?></button></form>
    <?php else: ?>
      <?php if ($live): ?><form method="post"><input type="hidden" name="csrf" value="<?= axca_h($csrf) ?>"><input type="hidden" name="act" value="move"><input type="hidden" name="id" value="<?= $rid ?>"><input type="hidden" name="d" value="-1"><button class="btn" type="submit" title="1 ədəd istifadə olundu">−1</button></form><?php endif; ?>
      <form method="post"><input type="hidden" name="csrf" value="<?= axca_h($csrf) ?>"><input type="hidden" name="act" value="move"><input type="hidden" name="id" value="<?= $rid ?>"><input type="hidden" name="d" value="1"><button class="btn ghost" type="submit" title="1 ədəd əlavə et">+1</button></form>
    <?php endif; ?>
    <a class="btn ghost" href="anbar_etiket.php?k=<?= axca_h(rawurlencode($r['kod'])) ?>&amp;geri=detal" title="Etiket çap et">🏷</a>
    <a class="btn ghost" href="<?= axca_h($self . (strpos($self, '?') !== false ? '&' : '?') . 'h=' . $rid) ?>" title="Tarixçə">📜</a>
    <form method="post" onsubmit="return confirm('<?= axca_h($r['kod']) ?> silinsin?')"><input type="hidden" name="csrf" value="<?= axca_h($csrf) ?>"><input type="hidden" name="act" value="del"><input type="hidden" name="id" value="<?= $rid ?>"><button class="btn ghost" style="color:#b91c1c" type="submit" title="Sil">🗑</button></form>
  </div></td></tr>
<?php endforeach; ?>
</tbody></table></div></section>
<?php endforeach; ?></div>
<?php zb_bar('detal', 'Seçilən detal və qalıqlar anbardan çıxır, Şkaf Cızımda da görünməyəcək.'); zb_qutu($zib); ?>
<?php if (!$groups): ?><section class="card" style="margin-top:12px"><p class="muted" style="margin:0"><?= $qs ? 'Axtarışa uyğun detal və ya qalıq yoxdur.' : 'Anbar boşdur. Aşağıdan hazır detal və ya qalıq əlavə edin. Şkaf Cızımda «📦 Qalıqları anbara yaz» basanda qalıqlar bura avtomatik düşür.' ?></p></section><?php endif; ?>

<datalist id="daMats"><?php foreach ($mats as $m): ?><option value="<?= axca_h($m['name']) ?>"><?php endforeach; ?></datalist>
<datalist id="daCats"><?php foreach ($cats as $k => $pid): ?><option value="<?= axca_h($k) ?>"><?php endforeach; ?></datalist>
<datalist id="daAdlar"><?php foreach (DA_ADLAR as $k): ?><option value="<?= axca_h($k) ?>"><?php endforeach; ?></datalist>

<section class="card" id="yeni" style="margin-top:12px"><h3 style="margin-top:0">+ Detal və ya qalıq əlavə et</h3>
  <form method="post" class="fgrid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:8px;align-items:end"><input type="hidden" name="csrf" value="<?= axca_h($csrf) ?>"><input type="hidden" name="act" value="add">
    <label>Növ<select class="inp" name="tip" id="daTip"><?php foreach (DA_TIP as $k => $lab): ?><option value="<?= $k ?>" <?= ($last['tip'] ?? 'detal') === $k ? 'selected' : '' ?>><?= $lab ?></option><?php endforeach; ?></select></label>
    <label class="da-d">Kateqoriya (məhsul kodu / adı)<input class="inp" name="kateqoriya" list="daCats" value="<?= axca_h($last['kateqoriya'] ?? '') ?>" placeholder="məs. 41678 · Hazır rəf"></label>
    <label class="da-d">Detalın adı<input class="inp" name="ad" list="daAdlar" value="<?= axca_h($last['ad'] ?? '') ?>" placeholder="məs. Polka, Alt-üst"></label>
    <label>Material / rəng<input class="inp" name="material" list="daMats" required value="<?= axca_h($last['material'] ?? '') ?>" placeholder="məs. Ağ mat Embawood"></label>
    <label>Qalınlıq, mm<input class="inp" name="qalinliq" inputmode="decimal" value="<?= axca_h($last['qalinliq'] ?? '18') ?>"></label>
    <label style="grid-column:span 2">Ölçülər: uzunluq × en × say (hər sətirdə biri)<textarea class="inp" name="olculer" rows="3" placeholder="760×280×12&#10;560×280×4" required></textarea></label>
    <label>Tekstura (damar) istiqaməti<select class="inp" name="tekstura"><?php $lg = (string)($last['tekstura'] ?? ''); foreach (['' => 'Teksturasız (düz rəng)', '1' => '↔ 1-ci ölçü (uzunluq) boyunca', '2' => '↕ 2-ci ölçü (en) boyunca'] as $k => $lab): ?><option value="<?= $k ?>" <?= $lg === (string)$k ? 'selected' : '' ?>><?= $lab ?></option><?php endforeach; ?></select></label>
    <label>Yer (rəf, bölmə)<input class="inp" name="yer" value="<?= axca_h($last['yer'] ?? '') ?>" placeholder="məs. Sex, A-rəfi"></label>
    <label>Qeyd<input class="inp" name="qeyd"></label>
    <button class="btn" type="submit">Anbara yaz</button></form>
  <p class="muted" style="margin:8px 0 0;font-size:13px">Kateqoriya — hazır məhsulun kodu və adı (siyahıdan seçin) və ya sərbəst ad (məs. «Ucuz rəf», «Kitab rəfi 0133»). Qalıq üçün kateqoriya və ad lazım deyil: hər sətir ayrıca Q-nömrə alır. Teksturalı laminatda (məs. ceviz) damarın hansı ölçü boyunca getdiyini seçin: «500×600» yazıb «1-ci ölçü boyunca» seçsəniz, damar 500 mm tərəf boyuncadır. Cədvəldə ölçünün yanındakı düymə ilə dəyişmək olar (≡ → ↔ → ↕).</p></section>
<script>
(function(){
  const tip=document.getElementById('daTip'), sh=()=>document.querySelectorAll('.da-d').forEach(e=>e.style.display=tip.value==='qaliq'?'none':'');
  tip.addEventListener('change',sh); sh();
  document.addEventListener('click',async function(e){
    const gb=e.target.closest('.da-tx');
    if(gb){ e.stopPropagation(); const nx={'':'L','L':'W','W':''}[gb.dataset.g||'']; const fd=new FormData(); fd.append('csrf',<?= json_encode($csrf) ?>); fd.append('act','inline'); fd.append('id',gb.dataset.i); fd.append('f','tekstura'); fd.append('v',nx);
      try{ const r=await (await fetch('detal_anbar.php',{method:'POST',body:fd,credentials:'same-origin'})).json(); if(!r.ok) alert(r.msg||'Xəta'); }catch(x){ alert('Şəbəkə xətası'); } location.reload(); return; }
    const td=e.target.closest('td.ed'); if(!td||td.querySelector('input')) return;
    const old=td.dataset.v, inp=document.createElement('input'); inp.className='inp'; inp.value=old; if(td.dataset.list) inp.setAttribute('list',td.dataset.list); if(td.dataset.f==='say') inp.inputMode='numeric';
    td.innerHTML=''; td.appendChild(inp); inp.focus(); inp.select(); let done=false;
    const save=async()=>{ if(done) return; done=true; if(inp.value.trim()===String(old)){ location.reload(); return; }
      const fd=new FormData(); fd.append('csrf',<?= json_encode($csrf) ?>); fd.append('act','inline'); fd.append('id',td.dataset.i); fd.append('f',td.dataset.f); fd.append('v',inp.value);
      try{ const r=await (await fetch('detal_anbar.php',{method:'POST',body:fd,credentials:'same-origin'})).json(); if(!r.ok) alert(r.msg||'Xəta'); }catch(x){ alert('Şəbəkə xətası'); }
      location.reload(); };
    inp.addEventListener('keydown',ev=>{ if(ev.key==='Enter'){ev.preventDefault();save();} if(ev.key==='Escape'){done=true;location.reload();} });
    inp.addEventListener('blur',save);
  });
})();
</script>
<?php axca_layout_end();
