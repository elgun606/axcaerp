<?php
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/orders_lib.php';
require_once __DIR__ . '/inc/status_lib.php';
require_once __DIR__ . '/inc/tasks_lib.php';

if (!d_table($conn, 'sifarisler')) { die('sifarisler cədvəli tapılmadı.'); }
ss_auto_once($conn);

$PER = 25;
$q       = trim((string)($_GET['q'] ?? ''));
$type    = in_array(($_GET['type'] ?? ''), ['ready', 'custom'], true) ? (string)$_GET['type'] : '';
$status  = strtolower(trim((string)($_GET['status'] ?? '')));
$debtOnly = !empty($_GET['borc']);
$katF = (int)($_GET['kat'] ?? 0);
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['from'] ?? '')) ? (string)$_GET['from'] : '';
$to   = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['to'] ?? '')) ? (string)$_GET['to'] : '';
$page = max(1, (int)($_GET['p'] ?? 1));

$esc = fn(string $s) => $conn->real_escape_string($s);
$hasType   = d_col($conn, 'sifarisler', 'order_type');
$hasStatus = d_col($conn, 'sifarisler', 'status_slug');
$hasCustom = d_col($conn, 'sifarisler', 'custom_product_name');
$hasProd   = d_col($conn, 'sifarisler', 'product_id') && d_table($conn, 'products');
$hasMusteri = d_col($conn, 'sifarisler', 'musteri_adi');
$hasCode   = d_col($conn, 'sifarisler', 'sifaris_id');
$hasKat    = d_col($conn, 'sifarisler', 'kateqoriya_id');
$del = d_col($conn, 'sifarisler', 'deleted_at') ? ' AND s.deleted_at IS NULL' : '';

$total = o_total_expr($conn);
$adv   = o_advance_expr($conn);
$payJoin = '';
$paidExpr = $adv;
if (d_table($conn, 'satis_odenisleri') && d_col($conn, 'satis_odenisleri', 'satis_type') && d_col($conn, 'satis_odenisleri', 'satis_id')) {
    $am = d_pick($conn, 'satis_odenisleri', ['mebleg', 'amount']);
    if ($am !== '') {
        $delP = d_col($conn, 'satis_odenisleri', 'deleted_at') ? ' AND deleted_at IS NULL' : '';
        $payJoin = "LEFT JOIN (SELECT satis_id AS sid, SUM(CAST(`$am` AS DECIMAL(14,2))) AS paid
                              FROM satis_odenisleri WHERE satis_type='sifaris'$delP GROUP BY satis_id) pay ON pay.sid = s.id";
        $paidExpr = "($adv + COALESCE(pay.paid,0))";
    }
}

/* ---- filtrlər ---- */
$w = "1=1$del";
if ($q !== '') {
    $l = '%' . $esc($q) . '%';
    $or = ["s.telefon LIKE '$l'", "s.unvan LIKE '$l'"];
    if ($hasCode)    $or[] = "s.sifaris_id LIKE '$l'";
    if ($hasMusteri) $or[] = "s.musteri_adi LIKE '$l'";
    if ($hasCustom)  $or[] = "s.custom_product_name LIKE '$l'";
    if ($hasProd)    $or[] = "p.ad LIKE '$l'";
    $w .= ' AND (' . implode(' OR ', $or) . ')';
}
if ($katF > 0 && $hasKat) $w .= " AND FIND_IN_SET($katF, REPLACE(s.kateqoriya_id,' ',''))";
if ($type !== '' && $hasType) $w .= " AND s.order_type='" . $esc($type) . "'";
if ($status !== '' && $hasStatus) $w .= " AND LOWER(s.status_slug)='" . $esc($status) . "'";
if ($from !== '') $w .= " AND DATE(s.tarix) >= '$from'";
if ($to !== '')   $w .= " AND DATE(s.tarix) <= '$to'";

$sel = "s.id, s.tarix, s.telefon, s.unvan,
        " . ($hasCode ? 's.sifaris_id' : "CAST(s.id AS CHAR)") . " AS kod,
        " . ($hasMusteri ? 's.musteri_adi' : "''") . " AS musteri,
        " . ($hasType ? 's.order_type' : "''") . " AS tip,
        " . ($hasStatus ? 's.status_slug' : "''") . " AS st,
        " . ($hasKat ? 's.kateqoriya_id' : "''") . " AS kats,
        " . (d_col($conn, 'sifarisler', 'miqdar') ? 's.miqdar' : '1') . " AS miqdar,
        COALESCE(NULLIF(" . ($hasCustom ? 's.custom_product_name' : "''") . ",''), " . ($hasProd ? 'p.ad' : "''") . ", '') AS ad,
        $total AS tot, $paidExpr AS paid";
$inner = "SELECT $sel FROM sifarisler s " . ($hasProd ? 'LEFT JOIN products p ON p.id = s.product_id ' : '') . "$payJoin WHERE $w";
$outerW = $debtOnly ? 'WHERE t.tot - t.paid > 0.009' : '';

tk_backfill_kenar($conn);
$sum = d_one($conn, "SELECT COUNT(*) AS c, COALESCE(SUM(t.tot),0) AS tot, COALESCE(SUM(t.paid),0) AS paid FROM ($inner) t $outerW");
$cnt = (int)($sum['c'] ?? 0);
$pages = max(1, (int)ceil($cnt / $PER));
if ($page > $pages) $page = $pages;
$off = ($page - 1) * $PER;
$rows = d_rows($conn, "SELECT t.* FROM ($inner) t $outerW ORDER BY t.id DESC LIMIT $PER OFFSET $off");

$stMap = o_status_map($conn);
$openSteps = ss_open_steps($conn, array_column($rows, 'id'));
$catNames = [];
if (d_table($conn, 'kateqoriyalar')) foreach (d_rows($conn, 'SELECT id, ad FROM kateqoriyalar') as $r) $catNames[(int)$r['id']] = (string)$r['ad'];

$stOptions = [];
foreach ($stMap as $slug => $m) $stOptions[$m['scope'] !== '' ? $m['scope'] : 'digər'][$slug] = $m['title'];

function qs(array $over = []): string {
    $p = array_merge($_GET, $over);
    foreach ($p as $k => $v) if ($v === '' || $v === null || $v === 0 || $v === '0') unset($p[$k]);
    return 'sifarisler.php' . ($p ? '?' . http_build_query($p) : '');
}

axca_layout_start('Sifarişlər', 'orders');
?>
<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
  <h1 style="margin:0">Sifarişlər</h1>
  <a class="btn" href="sifaris_yeni.php" style="margin-left:auto"><i class="bi bi-plus-lg"></i> Yeni sifariş</a>
</div>

<div class="kpis" style="margin-top:14px">
  <div class="card kpi"><div class="l">Tapılan sifariş</div><div class="v"><?= axca_h(d_int($cnt)) ?></div></div>
  <div class="card kpi"><div class="l">Ümumi məbləğ</div><div class="v"><?= axca_h(d_money((float)($sum['tot'] ?? 0))) ?></div></div>
  <div class="card kpi"><div class="l">Ödənilən</div><div class="v"><?= axca_h(d_money((float)($sum['paid'] ?? 0))) ?></div></div>
  <div class="card kpi"><div class="l">Qalıq borc</div><div class="v"><?= axca_h(d_money(max(0, (float)($sum['tot'] ?? 0) - (float)($sum['paid'] ?? 0)))) ?></div></div>
</div>

<form method="get" action="sifarisler.php" class="card filterbar">
  <input type="search" name="q" value="<?= axca_h($q) ?>" placeholder="Axtar: kod, müştəri, telefon, məhsul, ünvan…" class="grow">
  <?php if ($hasStatus && $stOptions): ?>
  <select name="status" aria-label="Status">
    <option value="">Bütün statuslar</option>
    <?php foreach ($stOptions as $scope => $items): ?>
      <optgroup label="<?= axca_h(ucfirst($scope)) ?>">
        <?php foreach ($items as $slug => $title): ?>
          <option value="<?= axca_h($slug) ?>" <?= $status === $slug ? 'selected' : '' ?>><?= axca_h($title) ?></option>
        <?php endforeach; ?>
      </optgroup>
    <?php endforeach; ?>
  </select>
  <?php endif; ?>
  <input type="date" name="from" value="<?= axca_h($from) ?>" aria-label="Başlanğıc tarix">
  <input type="date" name="to" value="<?= axca_h($to) ?>" aria-label="Son tarix">
  <?php if ($type !== ''): ?><input type="hidden" name="type" value="<?= axca_h($type) ?>"><?php endif; ?>
  <?php if ($debtOnly): ?><input type="hidden" name="borc" value="1"><?php endif; ?>
  <?php if ($katF > 0): ?><input type="hidden" name="kat" value="<?= $katF ?>"><span class="tag">Kateqoriya: <?= axca_h($catNames[$katF] ?? $katF) ?></span><?php endif; ?>
  <button type="submit" class="btn">Axtar</button>
  <?php if ($q !== '' || $status !== '' || $from !== '' || $to !== '' || $type !== '' || $debtOnly || $katF > 0): ?>
    <a href="sifarisler.php" class="btn ghost">Təmizlə</a>
  <?php endif; ?>
</form>

<div class="filters" style="margin-top:0">
  <a class="chip <?= $type === '' && !$debtOnly ? 'on' : '' ?>" href="<?= axca_h(qs(['type' => '', 'borc' => '', 'p' => ''])) ?>">Hamısı</a>
  <?php if ($hasType): ?>
    <a class="chip <?= $type === 'ready' ? 'on' : '' ?>" href="<?= axca_h(qs(['type' => 'ready', 'p' => ''])) ?>">Hazır məhsul</a>
    <a class="chip <?= $type === 'custom' ? 'on' : '' ?>" href="<?= axca_h(qs(['type' => 'custom', 'p' => ''])) ?>">Xüsusi istehsal</a>
  <?php endif; ?>
  <a class="chip <?= $debtOnly ? 'on' : '' ?>" href="<?= axca_h(qs(['borc' => $debtOnly ? '' : '1', 'p' => ''])) ?>">Borcu olanlar</a>
</div>

<div class="card" style="padding:0">
<?php if (!$rows): ?>
  <div class="empty" style="padding:24px;text-align:center">Heç bir sifariş tapılmadı.</div>
<?php else: ?>
  <div class="scroll"><table class="rt">
    <thead><tr>
      <th>Kod</th><th>Tarix</th><th>Müştəri</th><th>Sifariş</th><th>Status</th><th class="n">Məbləğ</th><th class="n">Ödənilən</th><th class="n">Qalıq</th>
    </tr></thead>
    <tbody>
    <?php foreach ($rows as $o):
        $tot = (float)$o['tot']; $paid = (float)$o['paid']; $left = max(0, $tot - $paid);
        $kn = [];
        foreach (array_filter(array_map('intval', explode(',', (string)$o['kats']))) as $cid) if (isset($catNames[$cid])) $kn[] = $catNames[$cid];
        $url = 'sifaris_bax.php?id=' . (int)$o['id']; ?>
      <tr class="clickable" onclick="location.href='<?= axca_h($url) ?>'">
        <td data-l="Kod"><a href="<?= axca_h($url) ?>"><b><?= axca_h($o['kod']) ?></b></a></td>
        <td data-l="Tarix"><?= axca_h(substr((string)$o['tarix'], 0, 10)) ?></td>
        <td data-l="Müştəri"><?= axca_h($o['musteri'] !== '' ? $o['musteri'] : '—') ?><br><small class="muted"><?= axca_h($o['telefon']) ?></small></td>
        <td data-l="Sifariş">
          <?= $o['tip'] === 'ready' ? '<span class="tag">Hazır</span> ' : ($o['tip'] === 'custom' ? '<span class="tag alt">Xüsusi</span> ' : '') ?>
          <?= axca_h($o['ad'] !== '' ? $o['ad'] : '—') ?><?= (int)$o['miqdar'] > 1 ? ' × ' . (int)$o['miqdar'] : '' ?>
          <?php if ($kn): ?><br><small class="muted"><?= axca_h(implode(', ', $kn)) ?></small><?php endif; ?>
        </td>
        <td data-l="Status"><?php $os = $openSteps[(int)$o['id']] ?? []; if (ss_use_pills($os)): echo ss_open_pills($os); else: echo o_pill($o['st'], $stMap); endif; ?></td>
        <td class="n" data-l="Məbləğ"><?= axca_h(d_money($tot)) ?></td>
        <td class="n" data-l="Ödənilən"><?= axca_h(d_money($paid)) ?></td>
        <td class="n" data-l="Qalıq"><b style="color:var(<?= $left > 0.009 ? '--bad' : '--good' ?>)"><?= $left > 0.009 ? axca_h(d_money($left)) : '✓ ödənilib' ?></b></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>

  <?php if ($pages > 1): ?>
  <div class="pager">
    <?php if ($page > 1): ?><a class="chip" href="<?= axca_h(qs(['p' => $page - 1])) ?>">‹ Əvvəlki</a><?php endif; ?>
    <span class="muted">Səhifə <?= $page ?> / <?= $pages ?></span>
    <?php if ($page < $pages): ?><a class="chip" href="<?= axca_h(qs(['p' => $page + 1])) ?>">Növbəti ›</a><?php endif; ?>
  </div>
  <?php endif; ?>
<?php endif; ?>
</div>
<?php axca_layout_end();
