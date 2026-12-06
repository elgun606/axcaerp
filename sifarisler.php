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

/* ---- silmə (yalnız admin): tək və ya seçilmiş sifarişlər ---- */
$canDel = in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true);
if ($canDel && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'del') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) { $_SESSION['so_flash'] = [false, 'Sessiya yenilənib, yenidən cəhd edin.']; }
    else {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])))));
        $n = 0;
        foreach (array_slice($ids, 0, 500) as $oid) {
            if (!d_one($conn, "SELECT id FROM sifarisler WHERE id=$oid")) continue;
            foreach (['sifaris_tapshiriq', 'sifaris_hesabat_bolmeleri', 'sifaris_eta'] as $t) if (d_table($conn, $t) && d_col($conn, $t, 'sifaris_id')) $conn->query("DELETE FROM `$t` WHERE sifaris_id=$oid");
            if (d_table($conn, 'product_reservations') && d_col($conn, 'product_reservations', 'sifaris_id')) $conn->query("DELETE FROM product_reservations WHERE sifaris_id=$oid");
            if (d_table($conn, 'kenar_is')) $conn->query("UPDATE kenar_is SET status='legv' WHERE sifaris_id=$oid AND status<>'qebul'");
            if (d_table($conn, 'surucu_isler')) $conn->query("DELETE FROM surucu_isler WHERE sifaris_id=$oid AND status<>'bitdi'");
            if (d_col($conn, 'sifarisler', 'deleted_at')) $ok = $conn->query("UPDATE sifarisler SET deleted_at=NOW() WHERE id=$oid");
            else $ok = $conn->query("DELETE FROM sifarisler WHERE id=$oid LIMIT 1");
            if ($ok) $n++;
        }
        $_SESSION['so_flash'] = [$n > 0, $n > 0 ? $n . ' sifariş silindi.' : 'Silinəcək sifariş seçilməyib.'];
    }
    header('Location: ' . ($_SERVER['REQUEST_URI'] ?? 'sifarisler.php')); exit;
}
$soFlash = $_SESSION['so_flash'] ?? null; unset($_SESSION['so_flash']);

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
  <?php if ($soFlash): ?><div class="card" style="margin-bottom:10px;padding:10px 14px;<?= $soFlash[0] ? 'background:#e8f7ee;color:#116b35' : 'background:#fdecea;color:#7f1d1d' ?>"><?= axca_h($soFlash[1]) ?></div><?php endif; ?>
  <?php if ($canDel): ?>
  <form method="post" id="delf" style="display:none"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="del"><div id="delids"></div></form>
  <div id="bulkbar" style="display:none;align-items:center;gap:10px;margin-bottom:10px;padding:10px 14px;background:#fff4e0;border:1px solid #f2d27a;border-radius:10px"><b id="bulkn">0</b> sifariş seçilib <button type="button" class="btn" id="bulkdel" style="background:#c0392b;margin-left:auto"><i class="bi bi-trash"></i> Seçilənləri sil</button></div>
  <?php endif; ?>
  <div class="scroll"><table class="rt">
    <thead><tr>
      <?php if ($canDel): ?><th style="width:34px"><input type="checkbox" id="chkall" title="Hamısını seç"></th><?php endif; ?><th>Kod</th><th>Tarix</th><th>Müştəri</th><th>Sifariş</th><th>Status</th><th class="n">Məbləğ</th><th class="n">Ödənilən</th><th class="n">Qalıq</th><?php if ($canDel): ?><th style="width:40px"></th><?php endif; ?>
    </tr></thead>
    <tbody>
    <?php foreach ($rows as $o):
        $tot = (float)$o['tot']; $paid = (float)$o['paid']; $left = max(0, $tot - $paid);
        $kn = [];
        foreach (array_filter(array_map('intval', explode(',', (string)$o['kats']))) as $cid) if (isset($catNames[$cid])) $kn[] = $catNames[$cid];
        $url = 'sifaris_bax.php?id=' . (int)$o['id']; ?>
      <tr class="clickable" onclick="location.href='<?= axca_h($url) ?>'">
        <?php if ($canDel): ?><td onclick="event.stopPropagation()"><input type="checkbox" class="chk" value="<?= (int)$o['id'] ?>"></td><?php endif; ?>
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
        <?php if ($canDel): ?><td onclick="event.stopPropagation()"><button type="button" class="btn ghost sm" data-del1="<?= (int)$o['id'] ?>" data-kod="<?= axca_h($o['kod']) ?>" title="Sil" style="color:#c0392b"><i class="bi bi-trash"></i></button></td><?php endif; ?>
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
<?php if ($canDel): ?>
<script>
(function(){
var chks=function(){return [].slice.call(document.querySelectorAll('.chk'));};
function upd(){var c=chks().filter(function(x){return x.checked}),b=document.getElementById('bulkbar');document.getElementById('bulkn').textContent=c.length;b.style.display=c.length?'flex':'none';}
function send(ids,msg){if(!ids.length||!confirm(msg))return;var h=document.getElementById('delids');h.innerHTML='';ids.forEach(function(i){var x=document.createElement('input');x.type='hidden';x.name='ids[]';x.value=i;h.appendChild(x);});document.getElementById('delf').submit();}
document.addEventListener('change',function(e){if(e.target.id==='chkall'){chks().forEach(function(x){x.checked=e.target.checked});upd();}else if(e.target.classList.contains('chk'))upd();});
document.addEventListener('click',function(e){
  var d=e.target.closest('[data-del1]');if(d){send([d.dataset.del1],'Sifariş '+d.dataset.kod+' silinsin? İş tapşırıqları da silinəcək.');return;}
  if(e.target.closest('#bulkdel')){var ids=chks().filter(function(x){return x.checked}).map(function(x){return x.value});send(ids,ids.length+' sifariş silinsin? İş tapşırıqları da silinəcək, geri qaytarmaq olmaz.');}
},true);
})();
</script>
<?php endif; ?>
<?php axca_layout_end();
