<?php
/** xercler.php - xərclər: əlavə et (material alışı anbara düşür), siyahı + filtr, tip üzrə bölgü, nisyə borcları, çap/CSV. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/xerc_lib.php';
require_once __DIR__ . '/inc/satis_lib.php';
xr_ensure($conn); sat_ensure($conn); an_ensure($conn);

$uid = (int)($_SESSION['user_id'] ?? 0);
$flash = $_SESSION['xr_flash'] ?? null; unset($_SESSION['xr_flash']);

/* ---------------- POST ---------------- */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $r = [false, 'Sessiya xətası, səhifəni yeniləyin.'];
    $back = (string)($_POST['back'] ?? 'xercler.php'); if (!preg_match('~^xercler\.php(\?[^#\s]*)?$~', $back)) $back = 'xercler.php';
    $anchor = '';
    if (axca_csrf_ok($_POST['csrf'] ?? '')) {
        $a = (string)($_POST['act'] ?? ''); $id = (int)($_POST['id'] ?? 0); $r = [false, 'Əməliyyat tanınmadı.'];
        if ($a === 'add') $r = xr_add($conn, $_POST, $uid);
        elseif ($a === 'edit') { $r = xr_update($conn, $id, $_POST, $uid); $anchor = '#x' . $id; }
        elseif ($a === 'del') $r = xr_delete($conn, $id, $uid);
        elseif ($a === 'nis_pay') { $r = xr_nisye_pay($conn, $id, xr_f($_POST['mebleg'] ?? 0)); $anchor = '#nisye'; }
        elseif ($a === 'tip_add') { $ad = mb_substr(trim((string)($_POST['ad'] ?? '')), 0, 80); if ($ad === '') $r = [false, 'Tipin adını yazın.']; else { xr_resolve($conn, $ad, '', '', ''); $r = [true, 'Tip əlavə olundu.']; } $anchor = '#cfg'; }
        elseif ($a === 'tip_ren') {
            $ad = mb_substr(trim((string)($_POST['ad'] ?? '')), 0, 80); $old = d_one($conn, "SELECT ad FROM xerc_tipleri WHERE id=$id");
            if ($ad === '' || !$old) $r = [false, 'Ad düzgün deyil.'];
            else { $e = $conn->real_escape_string($ad); $eo = $conn->real_escape_string((string)$old['ad']); $conn->query("UPDATE xerc_tipleri SET ad='$e' WHERE id=$id"); $conn->query("UPDATE gunluk_xercler SET xerc_tip='$e' WHERE TRIM(xerc_tip)='$eo'"); $r = [true, 'Tip adı dəyişdi (köhnə xərclərdə də).']; }
            $anchor = '#cfg';
        } elseif ($a === 'tip_del') { $conn->query("DELETE FROM xerc_alt_kateqoriya WHERE tip_id=$id"); $conn->query("DELETE FROM xerc_tipleri WHERE id=$id"); $r = [true, 'Tip silindi (əvvəlki xərclər yerində qalır).']; $anchor = '#cfg'; }
        elseif ($a === 'alt_add') { $tid = (int)($_POST['tip_id'] ?? 0); $ad = mb_substr(trim((string)($_POST['ad'] ?? '')), 0, 120); $t = d_one($conn, "SELECT ad FROM xerc_tipleri WHERE id=$tid");
            if ($ad === '' || !$t) $r = [false, 'Tip və ad lazımdır.']; elseif (xr_is_mat((string)$t['ad'])) $r = [false, 'Material tipinin alt kateqoriyaları Anbar bölməsindəki kateqoriyalardır.']; else { xr_resolve($conn, (string)$t['ad'], '', $ad, ''); $r = [true, 'Alt kateqoriya əlavə olundu.']; } $anchor = '#cfg'; }
        elseif ($a === 'alt_del') { $conn->query("DELETE FROM xerc_alt_kateqoriya WHERE id=$id"); $r = [true, 'Alt kateqoriya silindi.']; $anchor = '#cfg'; }
        elseif ($a === 'alt_move') { $to = (int)($_POST['to'] ?? 0); $t = d_one($conn, "SELECT ad FROM xerc_tipleri WHERE id=$to");
            if (!$t || xr_is_mat((string)$t['ad'])) $r = [false, 'Bu tipə köçürmək olmur.']; else { $conn->query("UPDATE xerc_alt_kateqoriya SET tip_id=$to WHERE id=$id"); $r = [true, 'Alt kateqoriya köçürüldü.']; } $anchor = '#cfg'; }
    }
    $_SESSION['xr_flash'] = $r; header('Location: ' . $back . $anchor); exit;
}

/* ---------------- filtrlər ---------------- */
$ay = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string)($_GET['ay'] ?? '')) ? (string)$_GET['ay'] : '';
if ($ay !== '') { $from = $ay . '-01'; $to = date('Y-m-t', strtotime($from)); $mn = ['', 'Yanvar', 'Fevral', 'Mart', 'Aprel', 'May', 'İyun', 'İyul', 'Avqust', 'Sentyabr', 'Oktyabr', 'Noyabr', 'Dekabr']; $label = $mn[(int)substr($ay, 5, 2)] . ' ' . substr($ay, 0, 4); $rk = 'ay'; }
else [$from, $to, $label, $rk] = d_range((string)($_GET['r'] ?? 'month'), (string)($_GET['f'] ?? ''), (string)($_GET['t'] ?? ''));
$q = trim((string)($_GET['q'] ?? '')); $ftip = trim((string)($_GET['tip'] ?? '')); $falt = trim((string)($_GET['alt'] ?? '')); $fnis = !empty($_GET['nis']);

$period = xr_rows($conn, $from, $to);
$rows = array_values(array_filter($period, function ($r) use ($q, $ftip, $falt, $fnis) {
    if ($ftip !== '' && $r['tip'] !== $ftip) return false; if ($falt !== '' && $r['alt'] !== $falt) return false; if ($fnis && !$r['is_nisye']) return false;
    if ($q !== '' && mb_stripos($r['ad'] . ' ' . $r['qeyd'] . ' ' . $r['sup'] . ' ' . $r['alt'] . ' ' . $r['tip'], $q, 0, 'UTF-8') === false) return false;
    return true;
}));

if (isset($_GET['csv'])) {
    header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="xercler_' . $from . '_' . $to . '.csv"');
    $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF"); fputcsv($o, ['ID', 'Tarix', 'Tip', 'Alt kateqoriya', 'Məhsul / detal', 'Miqdar', 'Vahid', 'Məbləğ', 'Nisyə', 'Satıcı', 'Nisyə qalıq', 'Qeyd'], ';');
    foreach ($rows as $r) fputcsv($o, [$r['id'], $r['tarix'], $r['tip'], $r['alt'], $r['ad'], $r['miqdar'] ?: '', $r['vahid'], number_format($r['mebleg'], 2, '.', ''), $r['is_nisye'] ? 'bəli' : '', $r['sup'], $r['is_nisye'] ? number_format($r['qal'], 2, '.', '') : '', $r['qeyd']], ';');
    exit;
}

$tot = array_sum(array_column($rows, 'mebleg')); $totAll = array_sum(array_column($period, 'mebleg'));
$byTip = []; foreach ($period as $r) $byTip[$r['tip']] = ($byTip[$r['tip']] ?? 0) + $r['mebleg']; arsort($byTip);
$byAlt = []; foreach ($rows as $r) { $k = $r['alt'] !== '' ? $r['alt'] : '—'; $byAlt[$k] = ($byAlt[$k] ?? 0) + $r['mebleg']; } arsort($byAlt);
$income = array_sum(array_column(st_ledger($conn, $from, $to), 'am'));
$nisOpen = xr_nisye_open($conn); $nisSum = array_sum(array_column($nisOpen, 'qal')); $today = date('Y-m-d');
$nisLate = 0.0; foreach ($nisOpen as $n) if ($n['due'] && $n['due'] < $today) $nisLate += $n['qal'];
$altOpts = []; foreach ($period as $r) if ($r['alt'] !== '' && ($ftip === '' || $r['tip'] === $ftip)) $altOpts[$r['alt']] = 1; ksort($altOpts);

$tips = xr_tips($conn); $alts = xr_alts($conn); $matCats = an_cats($conn); $mats = an_materials($conn);
$fj = ['tips' => [], 'mat' => [], 'matCats' => array_values($matCats)];
foreach ($tips as $tid => $tn) $fj['tips'][] = ['ad' => $tn, 'isMat' => xr_is_mat($tn), 'alts' => array_column($alts[$tid] ?? [], 'ad')];
foreach ($mats as $m) $fj['mat'][$m['kat_ad']][] = ['id' => (int)$m['id'], 'text' => (string)$m['ad'] . (trim((string)($m['olcu'] ?? '')) !== '' ? ' — ' . $m['olcu'] : '') . ' (qalıq ' . (int)$m['stok_say'] . ')', 'vahid' => (string)($m['vahid'] ?? '')];

$self = 'xercler.php' . (($_SERVER['QUERY_STRING'] ?? '') !== '' ? '?' . $_SERVER['QUERY_STRING'] : '');
$qs = function (array $o = []) { return 'xercler.php?' . http_build_query(array_filter(array_merge($_GET, $o), fn($v) => $v !== '' && $v !== null)); };
$csrf = axca_csrf(); $H = 'axca_h';
$hid = fn(string $act, array $x = []) => '<input type="hidden" name="csrf" value="' . axca_h($csrf) . '"><input type="hidden" name="act" value="' . $act . '"><input type="hidden" name="back" value="' . axca_h($GLOBALS['self']) . '">' . implode('', array_map(fn($k, $v) => '<input type="hidden" name="' . $k . '" value="' . axca_h((string)$v) . '">', array_keys($x), $x));

axca_layout_start('Xərclər', 'xerc');
?>
<style>
.xrp .pill{display:inline-block;padding:2px 8px;border-radius:999px;font-size:11px;font-weight:700}
.xrp .p-bor{background:#fdecea;color:#991b1b}.xrp .p-ok{background:#e8f7ee;color:#166534}.xrp .p-tip{background:#e0efff;color:#1757ac}
.xrp .fgrid label,.xrp .fl{display:flex;flex-direction:column;gap:3px;font-size:12px;color:var(--text2)}
.xrp td.n{white-space:nowrap}.xrp tr.ed[hidden]{display:none !important}.xrp tr.ed > td{background:var(--bg2,#f5f7fb);padding:12px}
.xrp .rowbtn{cursor:pointer;color:var(--accent,#257de0);background:none;border:0;font:inherit;padding:0}
.xrp .bar{height:8px;border-radius:4px;background:#dbeafe;margin-top:4px}.xrp .bar i{display:block;height:8px;border-radius:4px;background:#2563eb}
.xrp .tipg{display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:10px}
.xrp .tipc{display:block;text-decoration:none;color:inherit;border:1px solid var(--border);border-radius:10px;padding:10px 12px;background:var(--surface)}.xrp .tipc.on{border-color:#2563eb;box-shadow:0 0 0 2px #dbeafe}
.xrp .late{color:#b91c1c;font-weight:700}
@media print{.sidebar,.topbar,.noprint,.sidebar-overlay{display:none !important}.main{margin:0 !important}.xrp .card{box-shadow:none}}
</style>
<div class="xrp">
<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><h1 style="margin:0">Xərclər</h1><span class="muted"><?= $H($label) ?> · <?= $H($from) ?> – <?= $H($to) ?></span>
  <span class="noprint" style="margin-left:auto;display:flex;gap:8px;flex-wrap:wrap"><a class="btn" href="#yeni" onclick="document.getElementById('yeni').open=true">＋ Xərc əlavə et</a><a class="btn ghost" href="<?= $H($qs(['csv' => 1])) ?>">⬇ CSV</a><button class="btn ghost" type="button" onclick="window.print()">🖨 Çap / PDF</button></span></div>
<?php if ($flash): ?><div class="warn" style="margin-top:12px;<?= $flash[0] ? 'background:#e8f7ee;color:#116b35;border-color:#9ad3b0' : 'background:#fdecea;color:#7f1d1d;border-color:#f5b5b0' ?>"><?= $H($flash[1]) ?></div><?php endif; ?>

<div class="kpis" style="margin-top:12px">
  <div class="card kpi"><div class="l">Xərc cəmi</div><div class="v"><?= $H(xr_n($tot)) ?></div><div class="d"><?= count($rows) ?> xərc<?= $rows !== $period ? ' · filtrlənib' : '' ?></div></div>
  <div class="card kpi"><div class="l">Daxil olan pul</div><div class="v" style="color:var(--good)"><?= $H(xr_n($income)) ?></div><div class="d">Satışlardan (avans + ödənişlər)</div></div>
  <div class="card kpi"><div class="l">Xalis</div><div class="v" style="color:var(--<?= $income - $totAll >= 0 ? 'good' : 'bad' ?>)"><?= $H(xr_n($income - $totAll)) ?></div><div class="d">Daxilolma − bütün xərclər (<?= $H(xr_n($totAll)) ?>)</div></div>
  <div class="card kpi"><div class="l">Açıq nisyə</div><div class="v" style="color:var(--<?= $nisSum > 0 ? 'bad' : 'good' ?>)"><?= $H(xr_n($nisSum)) ?></div><div class="d"><?= count($nisOpen) ?> borc<?= $nisLate > 0 ? ' · vaxtı keçən ' . $H(xr_n($nisLate)) : '' ?></div></div>
</div>

<section class="card noprint" style="margin-top:12px">
  <div class="chips" style="margin-bottom:10px"><?php foreach (['today' => 'Bu gün', '7d' => '7 gün', 'month' => 'Bu ay', 'lastmonth' => 'Keçən ay', '90d' => '90 gün', 'year' => 'Bu il'] as $k => $l): ?>
    <a class="chip <?= $rk === $k ? 'on' : '' ?>" href="<?= $H($qs(['r' => $k, 'f' => '', 't' => '', 'ay' => ''])) ?>"><?= $H($l) ?></a><?php endforeach; ?></div>
  <form method="get" style="display:flex;gap:8px;flex-wrap:wrap;align-items:end"><input type="hidden" name="r" value="custom">
    <label class="fl">Ay<input class="inp" type="month" name="ay" value="<?= $H($ay) ?>" onchange="this.form.r.value='month';this.form.submit()"></label>
    <label class="fl">Tarixdən<input class="inp" type="date" name="f" value="<?= $H($rk === 'custom' ? $from : '') ?>"></label>
    <label class="fl">Tarixədək<input class="inp" type="date" name="t" value="<?= $H($rk === 'custom' ? $to : '') ?>"></label>
    <input class="inp" type="search" name="q" value="<?= $H($q) ?>" placeholder="Ad, qeyd, satıcı axtar" style="flex:1;min-width:180px">
    <select class="inp" name="tip" style="width:auto" onchange="this.form.alt.value='';this.form.submit()"><option value="">Bütün tiplər</option><?php foreach ($byTip as $k => $v): ?><option <?= $ftip === $k ? 'selected' : '' ?>><?= $H($k) ?></option><?php endforeach; ?></select>
    <select class="inp" name="alt" style="width:auto"><option value="">Bütün alt kateqoriyalar</option><?php foreach ($altOpts as $k => $_): ?><option <?= $falt === $k ? 'selected' : '' ?>><?= $H($k) ?></option><?php endforeach; ?></select>
    <label class="chipcb"><input type="checkbox" name="nis" value="1" <?= $fnis ? 'checked' : '' ?>><span>Yalnız nisyə</span></label>
    <button class="btn" type="submit">Filtrlə</button></form>
</section>

<details id="yeni" class="card noprint" style="margin-top:12px"><summary style="cursor:pointer;font-weight:700">＋ Yeni xərc</summary>
<form method="post" class="fgrid g3" style="margin-top:10px" id="xf"><?= $hid('add') ?>
  <label>Tarix<input class="inp" type="date" name="tarix" value="<?= $H($today) ?>" required></label>
  <label>Xərc tipi<select class="inp" name="tip" id="fTip" required><option value="">— seçin —</option><?php foreach ($tips as $tn): ?><option><?= $H($tn) ?></option><?php endforeach; ?><option value="__new">＋ Yeni tip…</option></select><input class="inp" name="tip_new" id="fTipNew" placeholder="Yeni tipin adı" style="display:none;margin-top:4px"></label>
  <label>Alt kateqoriya<select class="inp" name="alt" id="fAlt"><option value="">—</option></select><input class="inp" name="alt_new" id="fAltNew" placeholder="Yeni alt kateqoriya" style="display:none;margin-top:4px"></label>
  <div id="fMat" class="span2" style="grid-column:span 3;display:none"><div class="fgrid g3">
    <label>Material (anbardan)<select class="inp" name="material_id" id="fMatSel"><option value="0">— seçmədən —</option></select></label>
    <label>Miqdar<input class="inp" name="miqdar" id="fQty" inputmode="decimal" placeholder="0"></label>
    <label>Vahid<input class="inp" name="vahid" id="fVahid" value="ədəd"></label>
    <label style="grid-column:span 2">Anbara yazılsın?<select class="inp" name="stok"><option value="1">Bəli, mal buradadır (standart)</option><option value="sonra">Mal yoldadır, gələndə QR ilə qəbul olunacaq</option><option value="">Yox, yalnız xərc</option></select></label>
    <label class="chipcb"><input type="checkbox" name="qiymet_yenile" value="1" checked><span>Vahid qiymətini yenilə</span></label></div></div>
  <label class="span2">Məhsul / detal adı<input class="inp" name="ad" id="fAd" placeholder="məs: 18mm Ağ laminant, işıq pulu, nahar"></label>
  <label>Məbləğ (₼)<input class="inp" name="mebleg" inputmode="decimal" required placeholder="0.00"></label>
  <label class="chipcb" style="grid-column:span 1"><input type="checkbox" name="is_nisye" value="1" id="fNis"><span>Nisyə (borc)</span></label>
  <label id="fSupL" style="display:none">Satıcı<input class="inp" name="nisye_supplier" placeholder="məs: Bravo"></label>
  <label id="fDueL" style="display:none">Son ödəmə tarixi<input class="inp" type="date" name="nisye_due"></label>
  <label class="span2" style="grid-column:span 3">Qeyd<input class="inp" name="qeyd"></label>
  <div><button class="btn" type="submit">Xərci saxla</button></div>
</form></details>

<?php if ($byTip): ?><section class="card" style="margin-top:12px"><h3 style="margin:0 0 10px">Tip üzrə bölgü</h3><div class="tipg">
<?php $mx = max($byTip); foreach ($byTip as $k => $v): ?>
  <a class="tipc <?= $ftip === $k ? 'on' : '' ?>" href="<?= $H($qs(['tip' => $ftip === $k ? '' : $k, 'alt' => ''])) ?>"><div style="display:flex;justify-content:space-between;gap:8px"><b><?= $H($k) ?></b><span><?= $H(xr_n($v)) ?></span></div>
    <div class="bar"><i style="width:<?= $mx > 0 ? round($v / $mx * 100) : 0 ?>%"></i></div><small class="muted"><?= $totAll > 0 ? round($v / $totAll * 100) : 0 ?>%</small></a>
<?php endforeach; ?></div>
<?php if (count($byAlt) > 1 || ($byAlt && key($byAlt) !== '—')): ?><div style="margin-top:10px" class="muted">Alt kateqoriyalar (filtrlənmiş): <?php foreach (array_slice($byAlt, 0, 12, true) as $k => $v): ?><span class="pill p-tip" style="margin:2px"><?= $H($k) ?> · <?= $H(xr_n($v)) ?></span><?php endforeach; ?></div><?php endif; ?></section><?php endif; ?>

<?php if ($nisOpen): ?><section class="card" id="nisye" style="margin-top:12px"><h3 style="margin:0 0 10px">Açıq nisyə borcları</h3>
<div class="scroll"><table class="rt"><thead><tr><th>Satıcı</th><th>Tarix</th><th>Xərc</th><th>Son tarix</th><th class="n">Məbləğ</th><th class="n">Ödənilib</th><th class="n">Qalıq</th><th class="noprint"></th></tr></thead><tbody>
<?php foreach ($nisOpen as $n): $late = $n['due'] && $n['due'] < $today; ?>
<tr><td data-l="Satıcı"><b><?= $H($n['sup'] !== '' ? $n['sup'] : '—') ?></b></td><td data-l="Tarix"><?= $H($n['tarix']) ?></td><td data-l="Xərc"><?= $H($n['ad'] !== '' ? $n['ad'] : $n['tip']) ?></td>
  <td data-l="Son tarix" class="<?= $late ? 'late' : '' ?>"><?= $n['due'] ? $H($n['due']) . ($late ? ' · gecikir' : '') : '—' ?></td>
  <td class="n" data-l="Məbləğ"><?= $H(xr_n($n['mebleg'])) ?></td><td class="n" data-l="Ödənilib"><?= $H(xr_n($n['odenen'])) ?></td><td class="n" data-l="Qalıq"><b style="color:#991b1b"><?= $H(xr_n($n['qal'])) ?></b></td>
  <td class="noprint"><form method="post" style="display:flex;gap:4px;margin:0"><?= $hid('nis_pay', ['id' => $n['id']]) ?><input class="inp" name="mebleg" inputmode="decimal" value="<?= $H(number_format($n['qal'], 2, '.', '')) ?>" style="width:100px"><button class="btn" type="submit">Ödə</button></form></td></tr>
<?php endforeach; ?></tbody></table></div></section><?php endif; ?>

<section class="card" style="margin-top:12px;padding:0"><div class="scroll"><table class="rt"><thead><tr><th>Tarix</th><th>Tip / alt</th><th>Məhsul / detal</th><th class="n">Miqdar</th><th class="n">Məbləğ</th><th>Nisyə</th><th>Qeyd</th><th class="noprint"></th></tr></thead><tbody>
<?php foreach ($rows as $r): $id = $r['id']; ?>
<tr id="x<?= $id ?>"><td data-l="Tarix"><?= $H($r['tarix']) ?></td>
  <td data-l="Tip"><span class="pill p-tip"><?= $H($r['tip']) ?></span><?= $r['alt'] !== '' ? '<br><small class="muted">' . $H($r['alt']) . '</small>' : '' ?></td>
  <td data-l="Detal"><?= $H($r['ad'] !== '' ? $r['ad'] : '—') ?><?= $r['stok'] ? ' <small class="muted" title="Anbara əlavə olunub">📦</small>' : '' ?></td>
  <td class="n" data-l="Miqdar"><?= $r['miqdar'] > 0 ? $H(rtrim(rtrim(number_format($r['miqdar'], 2, '.', ''), '0'), '.') . ' ' . $r['vahid']) : '—' ?></td>
  <td class="n" data-l="Məbləğ"><b><?= $H(xr_n($r['mebleg'])) ?></b></td>
  <td data-l="Nisyə"><?php if ($r['is_nisye']): ?><span class="pill <?= $r['qal'] > 0.009 ? 'p-bor' : 'p-ok' ?>"><?= $r['qal'] > 0.009 ? 'qalıq ' . $H(xr_n($r['qal'])) : 'ödənib' ?></span><?= $r['sup'] !== '' ? '<br><small class="muted">' . $H($r['sup']) . '</small>' : '' ?><?php else: ?><span class="muted">—</span><?php endif; ?></td>
  <td data-l="Qeyd" class="muted"><?= $H(mb_strimwidth($r['qeyd'], 0, 90, '…', 'UTF-8')) ?></td>
  <td class="noprint" style="white-space:nowrap"><button type="button" class="rowbtn" onclick="document.getElementById('e<?= $id ?>').hidden=!document.getElementById('e<?= $id ?>').hidden">Düzəlt</button>
    <form method="post" style="display:inline" onsubmit="return confirm('Xərc silinsin?<?= $r['stok'] ? ' Anbara əlavə olunan miqdar geri alınacaq.' : '' ?>')"><?= $hid('del', ['id' => $id]) ?><button class="rowbtn" style="color:#b91c1c;margin-left:8px">Sil</button></form></td></tr>
<tr class="ed noprint" id="e<?= $id ?>" hidden><td colspan="8"><form method="post" class="fgrid g3"><?= $hid('edit', ['id' => $id]) ?>
  <label>Tarix<input class="inp" type="date" name="tarix" value="<?= $H($r['tarix']) ?>" required></label>
  <label>Tip<select class="inp" name="tip"><?php $has = false; foreach ($tips as $tn) { if ($tn === $r['tip']) $has = true; } if (!$has): ?><option selected><?= $H($r['tip']) ?></option><?php endif; foreach ($tips as $tn): ?><option <?= $tn === $r['tip'] ? 'selected' : '' ?>><?= $H($tn) ?></option><?php endforeach; ?></select></label>
  <label>Alt kateqoriya<input class="inp" name="alt" value="<?= $H($r['alt']) ?>"></label>
  <label class="span2">Məhsul / detal<input class="inp" name="ad" value="<?= $H($r['ad']) ?>"></label>
  <label>Məbləğ<input class="inp" name="mebleg" inputmode="decimal" value="<?= $H(number_format($r['mebleg'], 2, '.', '')) ?>" required></label>
  <label>Miqdar<input class="inp" name="miqdar" inputmode="decimal" value="<?= $H((string)$r['miqdar']) ?>"></label>
  <label>Vahid<input class="inp" name="vahid" value="<?= $H($r['vahid']) ?>"></label>
  <label class="chipcb"><input type="checkbox" name="is_nisye" value="1" <?= $r['is_nisye'] ? 'checked' : '' ?>><span>Nisyə</span></label>
  <label>Satıcı<input class="inp" name="nisye_supplier" value="<?= $H($r['sup']) ?>"></label>
  <label>Son tarix<input class="inp" type="date" name="nisye_due" value="<?= $H((string)$r['due']) ?>"></label>
  <label class="span2" style="grid-column:span 2">Qeyd<input class="inp" name="qeyd" value="<?= $H($r['qeyd']) ?>"></label>
  <div style="display:flex;gap:8px;align-items:end"><button class="btn" type="submit">Yadda saxla</button><button type="button" class="btn ghost" onclick="this.closest('tr').hidden=true">Bağla</button></div>
  <?php if ($r['stok']): ?><div class="muted" style="grid-column:span 3">📦 Bu xərc anbara əlavə olunub: miqdarı dəyişsəniz, anbar qalığı fərqə görə düzələcək.</div><?php endif; ?>
</form></td></tr>
<?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="8" class="muted" style="padding:14px">Bu filtrdə xərc yoxdur.</td></tr><?php endif; ?></tbody>
<?php if ($rows): ?><tfoot><tr><td colspan="4"><b>Cəmi (<?= count($rows) ?>)</b></td><td class="n"><b><?= $H(xr_n($tot)) ?></b></td><td colspan="3"></td></tr></tfoot><?php endif; ?></table></div></section>

<details id="cfg" class="card noprint" style="margin-top:12px"><summary style="cursor:pointer;font-weight:700">⚙️ Xərc tipləri və alt kateqoriyalar</summary>
<form method="post" style="display:flex;gap:8px;margin:10px 0"><?= $hid('tip_add') ?><input class="inp" name="ad" placeholder="Yeni xərc tipi (məs: İcarə)" style="max-width:280px"><button class="btn" type="submit">Tip əlavə et</button></form>
<?php foreach ($tips as $tid => $tn): $mat = xr_is_mat($tn); ?>
<div style="border-top:1px solid var(--border);padding:10px 0"><div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
  <form method="post" style="display:flex;gap:6px;margin:0"><?= $hid('tip_ren', ['id' => $tid]) ?><input class="inp" name="ad" value="<?= $H($tn) ?>" style="width:200px"><button class="btn ghost" type="submit">Adı dəyiş</button></form>
  <form method="post" style="margin:0" onsubmit="return confirm('Tip və alt kateqoriyaları silinsin? (köhnə xərclər qalır)')"><?= $hid('tip_del', ['id' => $tid]) ?><button class="btn ghost" style="color:#b91c1c" type="submit">Sil</button></form></div>
  <div style="margin-top:8px">
  <?php if ($mat): ?><span class="muted">Alt kateqoriyalar Anbar bölməsindəki material kateqoriyalarıdır (<?= $H(implode(', ', $matCats) ?: 'yoxdur') ?>).</span>
  <?php else: foreach ($alts[$tid] ?? [] as $al): ?><span class="chipcb on" style="margin:2px"><?= $H($al['ad']) ?>
    <form method="post" style="display:inline;margin:0"><?= $hid('alt_move', ['id' => $al['id']]) ?><select class="inp" name="to" onchange="this.form.submit()" style="width:auto;padding:2px 4px;font-size:11px" title="Başqa tipə köçür"><option value="">↪</option><?php foreach ($tips as $t2 => $n2) if ($t2 !== $tid && !xr_is_mat($n2)): ?><option value="<?= $t2 ?>"><?= $H($n2) ?></option><?php endif; ?></select></form>
    <form method="post" style="display:inline;margin:0" onsubmit="return confirm('Silinsin?')"><?= $hid('alt_del', ['id' => $al['id']]) ?><button type="submit">×</button></form></span><?php endforeach; ?>
    <form method="post" style="display:inline-flex;gap:6px;margin:2px"><?= $hid('alt_add', ['tip_id' => $tid]) ?><input class="inp" name="ad" placeholder="Yeni alt kateqoriya" style="width:180px"><button class="btn ghost" type="submit">＋</button></form><?php endif; ?></div></div>
<?php endforeach; ?></details>
</div>
<script>
(function(){
  var D=<?= json_encode($fj, JSON_UNESCAPED_UNICODE) ?>, $=function(i){return document.getElementById(i)};
  var tip=$('fTip'),alt=$('fAlt'),mat=$('fMat'),ms=$('fMatSel');if(!tip)return;
  function opt(v,t){var o=document.createElement('option');o.value=v;o.textContent=t;return o}
  function fillAlt(){
    var t=tip.value,isMat=false,list=[];
    $('fTipNew').style.display=t==='__new'?'':'none';
    D.tips.forEach(function(x){if(x.ad===t){isMat=x.isMat;list=isMat?D.matCats:x.alts}});
    alt.innerHTML='';alt.appendChild(opt('','—'));list.forEach(function(a){alt.appendChild(opt(a,a))});
    if(!isMat)alt.appendChild(opt('__new','＋ Yeni alt kateqoriya…'));
    mat.style.display=isMat?'':'none';fillMat();altNew();
  }
  function fillMat(){
    ms.innerHTML='';ms.appendChild(opt('0','— seçmədən —'));
    var c=alt.value,all=D.mat,keys=c&&all[c]?[c]:Object.keys(all);
    keys.forEach(function(k){(all[k]||[]).forEach(function(m){var o=opt(m.id,(c?'':k+' · ')+m.text);o.dataset.v=m.vahid;o.dataset.n=m.text.split(' (')[0];ms.appendChild(o)})});
  }
  function altNew(){$('fAltNew').style.display=alt.value==='__new'?'':'none'}
  tip.addEventListener('change',fillAlt);alt.addEventListener('change',function(){altNew();fillMat()});
  ms.addEventListener('change',function(){var o=ms.options[ms.selectedIndex];if(o&&o.dataset.v)$('fVahid').value=o.dataset.v;if(o&&o.dataset.n&&!$('fAd').value)$('fAd').value=o.dataset.n});
  $('fNis').addEventListener('change',function(){$('fSupL').style.display=$('fDueL').style.display=this.checked?'':'none'});
})();
if(location.hash==='#cfg'){var c=document.getElementById('cfg');if(c)c.open=true}
</script>
<?php axca_layout_end(); ?>
