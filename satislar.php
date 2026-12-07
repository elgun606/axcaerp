<?php
/** satislar.php - satışlar: sifarişlər + manual satışlar, ödənişlər (sifarişdən avtomatik + əl ilə), qalıq borc, ödəniş jurnalı. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/satis_lib.php';
sat_ensure($conn);

$uid = (int)($_SESSION['user_id'] ?? 0);
$methods = ['Nağd', 'Kart', 'Köçürmə', 'Digər'];
$flash = $_SESSION['st_flash'] ?? null; unset($_SESSION['st_flash']);

/* ---------------- POST ---------------- */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $r = [false, 'Sessiya xətası, səhifəni yeniləyin.'];
    $back = (string)($_POST['back'] ?? 'satislar.php'); if (!preg_match('~^satislar\.php(\?[^#\s]*)?$~', $back)) $back = 'satislar.php';
    $anchor = '';
    if (axca_csrf_ok($_POST['csrf'] ?? '')) {
        $a = (string)($_POST['act'] ?? ''); $r = [false, 'Əməliyyat tanınmadı.'];
        $type = (string)($_POST['type'] ?? ''); $sid = (int)($_POST['sid'] ?? 0);
        if ($sid > 0 && isset(st_types()[$type])) $anchor = '#r' . $type . $sid;
        if ($a === 'pay_add') {
            $r = st_pay_add($conn, $type, $sid, (string)($_POST['pay_dt'] ?? ''), st_f($_POST['mebleg'] ?? 0), (string)($_POST['method'] ?? ''), (string)($_POST['qeyd'] ?? ''), $uid);
        } elseif ($a === 'pay_del') {
            $r = st_pay_del($conn, (int)($_POST['pid'] ?? 0));
        } elseif ($a === 'prog') {
            $hz = max(0, st_f($_POST['hazir'] ?? 0)); $is = max(0, st_f($_POST['isde'] ?? 0)); $qy = mb_substr(trim((string)($_POST['qeyd'] ?? '')), 0, 255);
            if ($sid > 0 && isset(st_types()[$type])) {
                $st = $conn->prepare('INSERT INTO satis_icra_progress (satis_type, satis_id, hazir_mebleg, isde_mebleg, qeyd, updated_at) VALUES (?,?,?,?,?,NOW())
                    ON DUPLICATE KEY UPDATE hazir_mebleg=VALUES(hazir_mebleg), isde_mebleg=VALUES(isde_mebleg), qeyd=VALUES(qeyd), updated_at=NOW(), deleted_at=NULL');
                $st->bind_param('sidds', $type, $sid, $hz, $is, $qy); $ok = $st->execute(); $st->close();
                $r = $ok ? [true, 'İcra vəziyyəti saxlandı.'] : [false, 'Saxlanmadı: ' . $conn->error];
            }
        } elseif ($a === 'man_save') {
            $mid = (int)($_POST['mid'] ?? 0); $tarix = trim((string)($_POST['tarix'] ?? '')); $ad = mb_substr(trim((string)($_POST['musteri_adi'] ?? '')), 0, 190);
            $tel = mb_substr(trim((string)($_POST['telefon'] ?? '')), 0, 50); $tes = mb_substr(trim((string)($_POST['tesvir'] ?? '')), 0, 255);
            $mb = st_f($_POST['mebleg'] ?? 0); $val = in_array($_POST['valyuta'] ?? '', ['AZN', 'USD', 'EUR'], true) ? (string)$_POST['valyuta'] : 'AZN';
            $stt = ($_POST['status'] ?? 'acik') === 'bagli' ? 'bagli' : 'acik'; $qeyd = trim((string)($_POST['qeyd'] ?? ''));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tarix)) $r = [false, 'Tarixi seçin.'];
            elseif ($ad === '' && $tes === '') $r = [false, 'Müştəri adını və ya təsviri yazın.'];
            elseif ($mb <= 0) $r = [false, 'Məbləğ 0-dan böyük olmalıdır.'];
            else {
                if ($ad === '') $ad = '-';
                $now = date('Y-m-d H:i:s'); $cr = $tarix . ' 00:00:00';
                if ($mid > 0) {
                    $st = $conn->prepare('UPDATE satis_manual SET tarix=?, musteri_adi=?, telefon=?, tesvir=?, mebleg=?, valyuta=?, status=?, qeyd=?, created_at=?, updated_at=? WHERE id=?');
                    $st->bind_param('ssssdsssssi', $tarix, $ad, $tel, $tes, $mb, $val, $stt, $qeyd, $cr, $now, $mid); $ok = $st->execute(); $st->close();
                    $r = $ok ? [true, 'Manual satış yeniləndi.'] : [false, 'Saxlanmadı: ' . $conn->error]; $anchor = '#rmanual' . $mid;
                } else {
                    $st = $conn->prepare('INSERT INTO satis_manual (tarix, musteri_adi, telefon, tesvir, mebleg, valyuta, status, qeyd, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)');
                    $st->bind_param('ssssdsssis', $tarix, $ad, $tel, $tes, $mb, $val, $stt, $qeyd, $uid, $cr); $ok = $st->execute(); $nid = (int)$st->insert_id; $st->close();
                    if ($ok) {
                        $r = [true, 'Manual satış əlavə olundu.']; $anchor = '#rmanual' . $nid;
                        $ip = st_f($_POST['ilkin'] ?? 0);
                        if ($ip > 0) { $pr = st_pay_add($conn, 'manual', $nid, $tarix . ' ' . date('H:i:s'), $ip, (string)($_POST['ilkin_method'] ?? 'Nağd'), 'İlkin ödəniş', $uid); $r[1] .= ' ' . $pr[1]; }
                    } else $r = [false, 'Saxlanmadı: ' . $conn->error];
                }
            }
        } elseif ($a === 'man_del') {
            $mid = (int)($_POST['mid'] ?? 0);
            if ($mid > 0 && d_one($conn, "SELECT id FROM satis_manual WHERE id=$mid")) {
                $conn->query("DELETE FROM satis_odenisleri WHERE satis_type='manual' AND satis_id=$mid"); $conn->query("DELETE FROM satis_icra_progress WHERE satis_type='manual' AND satis_id=$mid");
                $conn->query("DELETE FROM satis_manual WHERE id=$mid LIMIT 1"); $r = [true, 'Manual satış və ödənişləri silindi.']; $anchor = '';
            } else $r = [false, 'Satış tapılmadı.'];
        }
    }
    $_SESSION['st_flash'] = $r; header('Location: ' . $back . $anchor); exit;
}

/* ---------------- filtrlər ---------------- */
$ay = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string)($_GET['ay'] ?? '')) ? (string)$_GET['ay'] : '';
if ($ay !== '') { $from = $ay . '-01'; $to = date('Y-m-t', strtotime($from)); $mn = ['', 'Yanvar', 'Fevral', 'Mart', 'Aprel', 'May', 'İyun', 'İyul', 'Avqust', 'Sentyabr', 'Oktyabr', 'Noyabr', 'Dekabr']; $label = $mn[(int)substr($ay, 5, 2)] . ' ' . substr($ay, 0, 4); $rk = 'ay'; }
else [$from, $to, $label, $rk] = d_range((string)($_GET['r'] ?? 'month'), (string)($_GET['f'] ?? ''), (string)($_GET['t'] ?? ''));
$q = trim((string)($_GET['q'] ?? '')); $ftype = (string)($_GET['type'] ?? ''); if (!isset(st_types()[$ftype])) $ftype = '';
$fst = (string)($_GET['status'] ?? ''); $all = !empty($_GET['all']); $carry = !isset($_GET['go']) || !empty($_GET['carry']);
$tab = ($_GET['tab'] ?? '') === 'pay' ? 'pay' : 'sales';
$editId = (int)($_GET['edit'] ?? 0);

$rows = st_rows($conn, ['from' => $from, 'to' => $to, 'q' => $q, 'type' => $ftype, 'all' => $all, 'carry' => $carry]);
if ($fst !== '') $rows = array_values(array_filter($rows, function ($r) use ($fst) {
    $debt = $r['bal'] > 0.009;
    return match ($fst) { 'borclu' => $debt, 'odendi' => !$debt, 'acik' => $r['type'] === 'manual' && $r['status'] !== 'bagli', 'bagli' => $r['type'] === 'manual' && $r['status'] === 'bagli', default => true };
}));
$ledger = st_ledger($conn, $from, $to);
$pays = st_pay_lists($conn, $rows);
$prog = [];
if ($rows && d_table($conn, 'satis_icra_progress')) foreach (d_rows($conn, 'SELECT satis_type t, satis_id i, hazir_mebleg h, isde_mebleg x, qeyd q FROM satis_icra_progress WHERE deleted_at IS NULL') as $pr) $prog[$pr['t']][(int)$pr['i']] = $pr;

$sTot = $sAdv = $sBor = $sHaz = 0.0; $nBor = 0;
foreach ($rows as $r) {
    if (!$r['carry']) { $sTot += $r['total']; $sAdv += $r['adv']; }
    if ($r['bal'] > 0.009) { $sBor += $r['bal']; $nBor++; $h = (float)($prog[$r['type']][$r['id']]['h'] ?? 0); $sHaz += min($r['bal'], $h); }
}
$sIn = array_sum(array_column($ledger, 'am'));
$inAuto = array_sum(array_map(fn($x) => $x['grp'] === 'auto' ? $x['am'] : 0, $ledger)); $inEl = $sIn - $inAuto;

$editRow = $editId > 0 && d_table($conn, 'satis_manual') ? d_one($conn, 'SELECT * FROM satis_manual WHERE id=' . $editId . (d_col($conn, 'satis_manual', 'deleted_at') ? ' AND deleted_at IS NULL' : '')) : [];
$self = 'satislar.php' . ($_SERVER['QUERY_STRING'] ?? '' ? '?' . $_SERVER['QUERY_STRING'] : '');
$qs = function (array $o = []) { return 'satislar.php?' . http_build_query(array_filter(array_merge($_GET, $o), fn($v) => $v !== '' && $v !== null)); };
$csrf = axca_csrf(); $H = 'axca_h';

axca_layout_start('Satışlar', 'sales');
?>
<style>
.stx .pill{display:inline-block;padding:2px 8px;border-radius:999px;font-size:11px;font-weight:700}
.stx .p-bor{background:#fdecea;color:#991b1b}.stx .p-ok{background:#e8f7ee;color:#166534}.stx .p-man{background:#e0efff;color:#1757ac}.stx .p-bag{background:#eceff1;color:#455a64}
.stx .carry{display:inline-block;background:#ffd54f;color:#111;font-weight:800;font-size:11px;padding:2px 8px;border-radius:999px;margin-right:6px}
.stx tr.dt > td{background:var(--bg2,#f5f7fb);padding:12px}
.stx .pl{width:100%;border-collapse:collapse;font-size:13px}.stx .pl td,.stx .pl th{padding:5px 6px;border-bottom:1px solid var(--border,#e5e7eb);text-align:left}
.stx .neg{color:#b46a6a}.stx .grid2{display:grid;grid-template-columns:1.2fr 1fr;gap:14px}
@media(max-width:900px){.stx .grid2{grid-template-columns:1fr}}
.stx .rowbtn{cursor:pointer;color:var(--accent,#257de0);background:none;border:0;font:inherit;padding:0}
.stx .big{font-size:13px;color:var(--text2)}
.stx td.n{white-space:nowrap}
.stx tr.dt[hidden]{display:none !important}
.stx .fgrid label{display:flex;flex-direction:column;gap:3px;font-size:12px;color:var(--text2)}
</style>
<div class="stx">
<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><h1 style="margin:0">Satışlar</h1><span class="muted"><?= $H($label) ?> · <?= $H($from) ?> – <?= $H($to) ?></span>
  <span style="margin-left:auto;display:flex;gap:8px;flex-wrap:wrap"><a class="btn ghost" href="#manual" onclick="document.getElementById('manual').open=true">＋ Manual satış</a><a class="btn ghost" href="sifaris_yeni.php">＋ Yeni sifariş</a></span></div>
<?php if ($flash): ?><div class="warn" style="margin-top:12px;<?= $flash[0] ? 'background:#e8f7ee;color:#116b35;border-color:#9ad3b0' : 'background:#fdecea;color:#7f1d1d;border-color:#f5b5b0' ?>"><?= $H($flash[1]) ?></div><?php endif; ?>

<div class="kpis" style="margin-top:12px">
  <div class="card kpi"><div class="l">Ümumi satış</div><div class="v"><?= $H(st_n($sTot)) ?></div><div class="d">Dövrdə yazılan sifariş və satışlar</div></div>
  <div class="card kpi"><div class="l">Daxil olan pul</div><div class="v" style="color:var(--good)"><?= $H(st_n($sIn)) ?></div><div class="d">Avtomatik <?= $H(st_n($inAuto)) ?> · əl ilə <?= $H(st_n($inEl)) ?></div></div>
  <div class="card kpi"><div class="l">Avans cəmi</div><div class="v"><?= $H(st_n($sAdv)) ?></div><div class="d">Sifarişlərin avansı</div></div>
  <div class="card kpi"><div class="l">Qalıq borc</div><div class="v" style="color:var(--<?= $sBor > 0 ? 'bad' : 'good' ?>)"><?= $H(st_n($sBor)) ?></div><div class="d"><?= $nBor ?> satışda · dövr sonuna</div></div>
  <div class="card kpi"><div class="l">Borcdan hazır</div><div class="v"><?= $H(st_n($sHaz)) ?></div><div class="d">İcra vəziyyətində «hazır» yazılanlar</div></div>
</div>

<section class="card" style="margin-top:12px">
  <div class="chips" style="margin-bottom:10px">
    <?php foreach (['today' => 'Bu gün', '7d' => '7 gün', 'month' => 'Bu ay', 'lastmonth' => 'Keçən ay', '90d' => '90 gün', 'year' => 'Bu il'] as $k => $l): ?>
      <a class="chip <?= $rk === $k ? 'on' : '' ?>" href="<?= $H($qs(['r' => $k, 'f' => '', 't' => '', 'ay' => ''])) ?>"><?= $H($l) ?></a><?php endforeach; ?>
  </div>
  <form method="get" style="display:flex;gap:8px;flex-wrap:wrap;align-items:end">
    <input type="hidden" name="go" value="1"><input type="hidden" name="tab" value="<?= $H($tab) ?>"><input type="hidden" name="r" value="custom">
    <label style="font-size:12px">Ay<br><input class="inp" type="month" name="ay" value="<?= $H($ay) ?>" onchange="this.form.r.value='month';this.form.submit()"></label>
    <label style="font-size:12px">Tarixdən<br><input class="inp" type="date" name="f" value="<?= $H($rk === 'custom' ? $from : '') ?>"></label>
    <label style="font-size:12px">Tarixədək<br><input class="inp" type="date" name="t" value="<?= $H($rk === 'custom' ? $to : '') ?>"></label>
    <input class="inp" type="search" name="q" value="<?= $H($q) ?>" placeholder="Ad, telefon, təsvir, ID axtar" style="flex:1;min-width:200px">
    <select class="inp" name="type" style="width:auto"><option value="">Bütün növlər</option><?php foreach (st_types() as $k => $l): ?><option value="<?= $k ?>" <?= $ftype === $k ? 'selected' : '' ?>><?= $H($l) ?></option><?php endforeach; ?></select>
    <select class="inp" name="status" style="width:auto"><?php foreach (['' => 'Bütün statuslar', 'borclu' => 'Borcu var', 'odendi' => 'Tam ödənib', 'acik' => 'Manual: açıq', 'bagli' => 'Manual: bağlı'] as $k => $l): ?><option value="<?= $k ?>" <?= $fst === $k ? 'selected' : '' ?>><?= $H($l) ?></option><?php endforeach; ?></select>
    <label class="chipcb"><input type="checkbox" name="carry" value="1" <?= $carry ? 'checked' : '' ?>><span>Keçmiş borclar</span></label>
    <label class="chipcb"><input type="checkbox" name="all" value="1" <?= $all ? 'checked' : '' ?>><span>Avanssız sifarişlər də</span></label>
    <button class="btn" type="submit">Filtrlə</button>
  </form>
</section>

<div class="chips" style="margin:12px 0">
  <a class="chip <?= $tab === 'sales' ? 'on' : '' ?>" href="<?= $H($qs(['tab' => 'sales'])) ?>">Satışlar (<?= count($rows) ?>)</a>
  <a class="chip <?= $tab === 'pay' ? 'on' : '' ?>" href="<?= $H($qs(['tab' => 'pay'])) ?>">Ödənişlər jurnalı (<?= count($ledger) ?>)</a>
</div>

<?php if ($tab === 'sales'): ?>
<details id="manual" class="card" style="margin-bottom:12px" <?= $editRow ? 'open' : '' ?>>
  <summary style="cursor:pointer;font-weight:700"><?= $editRow ? 'Manual satışı düzəlt #' . (int)$editRow['id'] : '＋ Manual satış əlavə et' ?></summary>
  <form method="post" class="fgrid g3" style="margin-top:10px">
    <input type="hidden" name="csrf" value="<?= $H($csrf) ?>"><input type="hidden" name="act" value="man_save"><input type="hidden" name="back" value="<?= $H($editRow ? 'satislar.php' : $self) ?>"><input type="hidden" name="mid" value="<?= (int)($editRow['id'] ?? 0) ?>">
    <label>Tarix<input class="inp" type="date" name="tarix" value="<?= $H(substr((string)($editRow['tarix'] ?? date('Y-m-d')), 0, 10)) ?>" required></label>
    <label>Müştəri adı<input class="inp" name="musteri_adi" value="<?= $H($editRow['musteri_adi'] ?? '') ?>"></label>
    <label>Telefon<input class="inp" name="telefon" value="<?= $H($editRow['telefon'] ?? '') ?>"></label>
    <label class="span2">Təsvir<input class="inp" name="tesvir" value="<?= $H($editRow['tesvir'] ?? '') ?>" placeholder="məs: TV altlığı, rəf..."></label>
    <label>Məbləğ<input class="inp" name="mebleg" inputmode="decimal" value="<?= $editRow ? $H(number_format((float)$editRow['mebleg'], 2, '.', '')) : '' ?>" required></label>
    <label>Valyuta<select class="inp" name="valyuta"><?php foreach (['AZN', 'USD', 'EUR'] as $v): ?><option <?= ($editRow['valyuta'] ?? 'AZN') === $v ? 'selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
    <label>Status<select class="inp" name="status"><option value="acik">Açıq</option><option value="bagli" <?= ($editRow['status'] ?? '') === 'bagli' ? 'selected' : '' ?>>Bağlı</option></select></label>
    <?php if (!$editRow): ?><label>İlkin ödəniş (ixtiyari)<input class="inp" name="ilkin" inputmode="decimal" placeholder="0.00"></label>
    <label>Ödəniş üsulu<select class="inp" name="ilkin_method"><?php foreach ($methods as $m): ?><option><?= $H($m) ?></option><?php endforeach; ?></select></label><?php endif; ?>
    <label class="span2">Qeyd<input class="inp" name="qeyd" value="<?= $H($editRow['qeyd'] ?? '') ?>"></label>
    <div style="display:flex;gap:8px;align-items:end"><button class="btn" type="submit"><?= $editRow ? 'Yenilə' : 'Yadda saxla' ?></button><?php if ($editRow): ?><a class="btn ghost" href="satislar.php">Ləğv et</a><?php endif; ?></div>
  </form>
</details>

<section class="card" style="padding:0"><div class="scroll"><table class="rt"><thead><tr><th>Tarix</th><th>ID</th><th>Müştəri</th><th>Təsvir</th><th class="n">Ümumi</th><th class="n">Avans</th><th class="n">Dövrdə ödənən</th><th class="n">Qalıq</th><th>Status</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $r): $key = $r['type'] . $r['id']; $debt = $r['bal'] > 0.009; $pl = $pays[$r['type']][$r['id']] ?? []; $pg = $prog[$r['type']][$r['id']] ?? null; ?>
<tr id="r<?= $H($key) ?>">
  <td data-l="Tarix"><?= $H($r['carry'] ? $from : $r['dt']) ?></td>
  <td data-l="ID"><b><?= $H($r['id4']) ?></b><br><small class="muted"><?= $H(st_types()[$r['type']]) ?><?= $r['code'] !== '' ? ' ' . $H($r['code']) : '' ?></small></td>
  <td data-l="Müştəri"><b><?= $H($r['name'] !== '' ? $r['name'] : '—') ?></b><?= $r['phone'] !== '' ? '<br><small class="muted">' . $H($r['phone']) . '</small>' : '' ?></td>
  <td data-l="Təsvir"><?php if ($r['carry']): ?><span class="carry">K.Qalıq</span><small class="muted">sifariş tarixi <?= $H($r['orig_dt']) ?>, ümumi <?= $H(st_n($r['orig_total'])) ?></small><br><?php endif; ?><?= $H(mb_strimwidth($r['desc'], 0, 110, '…', 'UTF-8')) ?></td>
  <td class="n" data-l="Ümumi"><?= $H(st_n($r['total'])) ?><?= $r['cur'] !== '' && $r['cur'] !== 'AZN' ? ' <small>' . $H($r['cur']) . '</small>' : '' ?></td>
  <td class="n" data-l="Avans"><?= $r['adv'] > 0 ? $H(st_n($r['adv'])) : '<span class="muted">—</span>' ?></td>
  <td class="n" data-l="Dövrdə ödənən"><button type="button" class="rowbtn" onclick="stT('<?= $H($key) ?>')"><?= $H(st_n($r['paid'])) ?></button></td>
  <td class="n" data-l="Qalıq"><b style="color:<?= $debt ? '#991b1b' : '#166534' ?>"><?= $H(st_n(max(0, $r['bal']))) ?></b><?= $r['bal'] < -0.009 ? '<br><small class="neg">artıq ' . $H(st_n(-$r['bal'])) . '</small>' : '' ?></td>
  <td data-l="Status"><span class="pill <?= $debt ? 'p-bor' : 'p-ok' ?>"><?= $debt ? 'borclu' : 'ödənib' ?></span><?php if ($r['type'] === 'manual'): ?> <span class="pill <?= $r['status'] === 'bagli' ? 'p-bag' : 'p-man' ?>"><?= $r['status'] === 'bagli' ? 'bağlı' : 'açıq' ?></span><?php endif; ?></td>
  <td style="white-space:nowrap"><button type="button" class="btn" style="padding:6px 10px" onclick="stT('<?= $H($key) ?>')">＋ Ödəniş</button>
    <?php if ($r['type'] === 'sifaris'): ?><a class="btn ghost" style="padding:6px 10px" href="sifaris_bax.php?id=<?= $r['id'] ?>">Aç</a><?php elseif ($r['type'] === 'manual'): ?><a class="btn ghost" style="padding:6px 10px" href="<?= $H($qs(['edit' => $r['id']])) ?>#manual">Düzəlt</a><?php endif; ?></td>
</tr>
<tr class="dt" id="d<?= $H($key) ?>" hidden><td colspan="10"><div class="grid2">
  <div><b>Ödənişlər</b>
    <table class="pl"><thead><tr><th>Tarix</th><th>Məbləğ</th><th>Üsul / mənbə</th><th>Qeyd</th><th></th></tr></thead><tbody>
    <?php if ($r['type'] === 'sifaris' && !$r['carry'] && $r['adv'] > 0): ?>
      <tr><td><?= $H($r['dt']) ?></td><td><?= $H(st_n($r['adv'])) ?></td><td><span class="pill p-man">Avans · avtomatik</span></td><td class="muted">Sifariş yaradılarkən</td><td></td></tr><?php endif; ?>
    <?php foreach ($pl as $p): [$g, $sl] = st_src($r['type'], $p['qeyd']); ?>
      <tr><td><?= $H(substr($p['dt'], 0, 16)) ?></td><td class="<?= $p['am'] < 0 ? 'neg' : '' ?>"><?= $H(st_n($p['am'])) ?></td><td><?= $H($p['method'] !== '' ? $p['method'] . ' · ' : '') ?><small class="muted"><?= $H($sl) ?></small></td><td class="muted"><?= $H($p['qeyd']) ?></td>
        <td><form method="post" onsubmit="return confirm('Bu ödəniş silinsin?')" style="margin:0"><input type="hidden" name="csrf" value="<?= $H($csrf) ?>"><input type="hidden" name="act" value="pay_del"><input type="hidden" name="pid" value="<?= $p['id'] ?>"><input type="hidden" name="type" value="<?= $H($r['type']) ?>"><input type="hidden" name="sid" value="<?= $r['id'] ?>"><input type="hidden" name="back" value="<?= $H($self) ?>"><button class="rowbtn" style="color:#b91c1c" title="Sil">✕</button></form></td></tr>
    <?php endforeach; ?>
    <?php if (!$pl && !($r['type'] === 'sifaris' && !$r['carry'] && $r['adv'] > 0)): ?><tr><td colspan="5" class="muted">Hələ ödəniş yoxdur.</td></tr><?php endif; ?></tbody></table>
    <?php if ($r['carry']): ?><div class="big" style="margin-top:6px">Bu sətir keçmiş aydan qalan borcdur; yuxarıdakı siyahı bütün ödənişləri göstərir.</div><?php endif; ?>
    <?php if ($r['type'] === 'manual'): ?><div style="display:flex;gap:8px;margin-top:10px"><a class="btn ghost" href="<?= $H($qs(['edit' => $r['id']])) ?>#manual">Düzəlt</a>
      <form method="post" onsubmit="return confirm('Manual satış və bütün ödənişləri silinsin?')" style="margin:0"><input type="hidden" name="csrf" value="<?= $H($csrf) ?>"><input type="hidden" name="act" value="man_del"><input type="hidden" name="mid" value="<?= $r['id'] ?>"><input type="hidden" name="back" value="<?= $H($self) ?>"><button class="btn danger" type="submit">Sil</button></form></div><?php endif; ?>
  </div>
  <div>
    <form method="post" class="fgrid" style="margin-bottom:12px"><b class="span2">Ödəniş əlavə et</b>
      <input type="hidden" name="csrf" value="<?= $H($csrf) ?>"><input type="hidden" name="act" value="pay_add"><input type="hidden" name="type" value="<?= $H($r['type']) ?>"><input type="hidden" name="sid" value="<?= $r['id'] ?>"><input type="hidden" name="back" value="<?= $H($self) ?>">
      <label>Tarix, saat<input class="inp" type="datetime-local" name="pay_dt" value="<?= $H(date('Y-m-d\TH:i')) ?>" required></label>
      <label>Məbləğ <a href="#" class="muted" onclick="this.parentNode.querySelector('input').value='<?= $H(number_format(max(0, $r['bal']), 2, '.', '')) ?>';return false">(tam qalıq)</a><input class="inp" name="mebleg" inputmode="decimal" placeholder="0.00  (mənfi = düzəliş)" required></label>
      <label>Üsul<select class="inp" name="method"><?php foreach ($methods as $m): ?><option><?= $H($m) ?></option><?php endforeach; ?></select></label>
      <label>Qeyd<input class="inp" name="qeyd" maxlength="255"></label>
      <div class="span2"><button class="btn" type="submit">Ödənişi yaz</button></div>
    </form>
    <form method="post" class="fgrid g3"><b class="span2" style="grid-column:span 3">İcra vəziyyəti (pulla)</b>
      <input type="hidden" name="csrf" value="<?= $H($csrf) ?>"><input type="hidden" name="act" value="prog"><input type="hidden" name="type" value="<?= $H($r['type']) ?>"><input type="hidden" name="sid" value="<?= $r['id'] ?>"><input type="hidden" name="back" value="<?= $H($self) ?>">
      <label>Hazır məbləğ<input class="inp" name="hazir" inputmode="decimal" value="<?= $H(number_format((float)($pg['h'] ?? 0), 2, '.', '')) ?>"></label>
      <label>İşdə olan<input class="inp" name="isde" inputmode="decimal" value="<?= $H(number_format((float)($pg['x'] ?? 0), 2, '.', '')) ?>"></label>
      <label>Qeyd<input class="inp" name="qeyd" value="<?= $H($pg['q'] ?? '') ?>"></label>
      <div style="grid-column:span 3"><button class="btn ghost" type="submit">Saxla</button></div>
    </form>
  </div>
</div></td></tr>
<?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="10" class="muted" style="padding:14px">Bu filtrdə satış yoxdur.</td></tr><?php endif; ?>
</tbody><?php if ($rows): ?><tfoot><tr><td colspan="4"><b>Cəmi (<?= count($rows) ?> sətir)</b></td><td class="n"><b><?= $H(st_n(array_sum(array_column($rows, 'total')))) ?></b></td><td class="n"><b><?= $H(st_n($sAdv)) ?></b></td><td class="n"><b><?= $H(st_n(array_sum(array_column($rows, 'paid')))) ?></b></td><td class="n"><b><?= $H(st_n($sBor)) ?></b></td><td colspan="2"></td></tr></tfoot><?php endif; ?></table></div></section>

<?php else:
$gF = (string)($_GET['g'] ?? ''); $mF = (string)($_GET['mt'] ?? '');
$led = array_values(array_filter($ledger, fn($x) => ($gF === '' || $x['grp'] === $gF) && ($mF === '' || mb_strtolower($x['method'], 'UTF-8') === mb_strtolower($mF, 'UTF-8'))));
$byM = []; foreach ($led as $x) { $k = $x['method'] !== '' ? $x['method'] : '—'; $byM[$k] = ($byM[$k] ?? 0) + $x['am']; }
$opts = array_values(array_filter($rows, fn($r) => $r['bal'] > 0.009));
?>
<section class="card"><h3 style="margin:0 0 10px">＋ Ödəniş daxil et (əl ilə)</h3>
<form method="post" class="fgrid g3" id="qp">
  <input type="hidden" name="csrf" value="<?= $H($csrf) ?>"><input type="hidden" name="act" value="pay_add"><input type="hidden" name="back" value="<?= $H($self) ?>"><input type="hidden" name="type" id="qpT"><input type="hidden" name="sid" id="qpS">
  <label class="span2" style="grid-column:span 2">Satış (borcu olanlar)<select class="inp" id="qpSel" required><option value="">— seçin —</option>
    <?php foreach ($opts as $r): ?><option value="<?= $H($r['type'] . ':' . $r['id']) ?>" data-bal="<?= $H(number_format($r['bal'], 2, '.', '')) ?>">#<?= $H($r['id4']) ?> · <?= $H($r['name'] !== '' ? $r['name'] : '—') ?> · <?= $H(st_types()[$r['type']]) ?> · qalıq <?= $H(st_n($r['bal'])) ?><?= $r['carry'] ? ' (K.Qalıq)' : '' ?></option><?php endforeach; ?></select></label>
  <label>Tarix, saat<input class="inp" type="datetime-local" name="pay_dt" value="<?= $H(date('Y-m-d\TH:i')) ?>" required></label>
  <label>Məbləğ<input class="inp" name="mebleg" id="qpA" inputmode="decimal" placeholder="0.00" required></label>
  <label>Üsul<select class="inp" name="method"><?php foreach ($methods as $m): ?><option><?= $H($m) ?></option><?php endforeach; ?></select></label>
  <label>Qeyd<input class="inp" name="qeyd" maxlength="255"></label>
  <div style="grid-column:span 3"><button class="btn" type="submit">Ödənişi yaz</button> <span class="muted">Seçəndə məbləğ avtomatik qalıq qədər dolur. Siyahıda olmayan satış üçün «Satışlar» sekmesində sətri açın.</span></div>
</form></section>

<section class="card" style="margin-top:12px">
  <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:10px">
    <h3 style="margin:0">Ödənişlər jurnalı</h3>
    <div class="chips" style="margin-left:auto">
      <a class="chip <?= $gF === '' ? 'on' : '' ?>" href="<?= $H($qs(['tab' => 'pay', 'g' => ''])) ?>">Hamısı</a>
      <a class="chip <?= $gF === 'auto' ? 'on' : '' ?>" href="<?= $H($qs(['tab' => 'pay', 'g' => 'auto'])) ?>">Avtomatik (avans, sürücü)</a>
      <a class="chip <?= $gF === 'el' ? 'on' : '' ?>" href="<?= $H($qs(['tab' => 'pay', 'g' => 'el'])) ?>">Əl ilə</a>
    </div>
    <select class="inp" style="width:auto" onchange="location=this.value"><option value="<?= $H($qs(['tab' => 'pay', 'mt' => ''])) ?>">Bütün üsullar</option><?php foreach (array_merge($methods, ['Avans']) as $m): ?><option value="<?= $H($qs(['tab' => 'pay', 'mt' => $m])) ?>" <?= mb_strtolower($mF, 'UTF-8') === mb_strtolower($m, 'UTF-8') ? 'selected' : '' ?>><?= $H($m) ?></option><?php endforeach; ?></select>
  </div>
  <div class="big" style="margin-bottom:8px">Cəmi: <b><?= $H(st_n(array_sum(array_column($led, 'am')))) ?> ₼</b> · <?php foreach ($byM as $k => $v): ?><?= $H($k) ?> <b><?= $H(st_n($v)) ?></b> · <?php endforeach; ?><?= count($led) ?> əməliyyat</div>
  <div class="scroll"><table class="rt"><thead><tr><th>Tarix</th><th>Müştəri</th><th>Satış</th><th class="n">Məbləğ</th><th>Üsul</th><th>Mənbə</th><th>Qeyd</th><th></th></tr></thead><tbody>
  <?php foreach ($led as $x): ?>
  <tr><td data-l="Tarix"><?= $H(substr($x['dt'], 0, 16)) ?></td><td data-l="Müştəri"><b><?= $H($x['name'] !== '' ? $x['name'] : '—') ?></b></td>
    <td data-l="Satış"><a href="<?= $x['type'] === 'sifaris' ? 'sifaris_bax.php?id=' . $x['sid'] : $H($qs(['tab' => 'sales', 'q' => (string)$x['sid']])) ?>"><?= $H(st_types()[$x['type']] ?? $x['type']) ?> #<?= $x['sid'] ?></a></td>
    <td class="n <?= $x['am'] < 0 ? 'neg' : '' ?>" data-l="Məbləğ"><b><?= $H(st_n($x['am'])) ?></b></td><td data-l="Üsul"><?= $H($x['method'] !== '' ? $x['method'] : '—') ?></td>
    <td data-l="Mənbə"><span class="pill <?= $x['grp'] === 'auto' ? 'p-man' : 'p-bag' ?>"><?= $H($x['src']) ?></span></td><td data-l="Qeyd" class="muted"><?= $H($x['qeyd']) ?></td>
    <td><?php if (!$x['adv'] && !($x['type'] === 'sifaris' && mb_strpos($x['qeyd'], 'Sürücü:') === 0)): ?><form method="post" onsubmit="return confirm('Bu ödəniş silinsin?')" style="margin:0"><input type="hidden" name="csrf" value="<?= $H($csrf) ?>"><input type="hidden" name="act" value="pay_del"><input type="hidden" name="pid" value="<?= $x['pid'] ?>"><input type="hidden" name="back" value="<?= $H($self) ?>"><button class="rowbtn" style="color:#b91c1c" title="Sil">✕</button></form><?php endif; ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$led): ?><tr><td colspan="8" class="muted" style="padding:14px">Bu dövrdə ödəniş yoxdur.</td></tr><?php endif; ?></tbody></table></div>
</section>
<?php endif; ?>
</div>
<script>
function stT(k){var d=document.getElementById('d'+k);if(d){d.hidden=!d.hidden;}}
(function(){
  var h=location.hash.replace('#','');
  if(h.indexOf('r')===0){var d=document.getElementById('d'+h.slice(1));if(d){d.hidden=false;var r=document.getElementById(h);if(r)r.scrollIntoView({block:'center'});}}
  var s=document.getElementById('qpSel');
  if(s)s.addEventListener('change',function(){var o=s.options[s.selectedIndex],v=(s.value||'').split(':');document.getElementById('qpT').value=v[0]||'';document.getElementById('qpS').value=v[1]||'';document.getElementById('qpA').value=o.dataset.bal||'';});
})();
</script>
<?php axca_layout_end(); ?>
