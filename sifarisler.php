<?php
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/orders_lib.php';
require_once __DIR__ . '/inc/status_lib.php';
require_once __DIR__ . '/inc/tasks_lib.php';
require_once __DIR__ . '/inc/kenar_lib.php';
require_once __DIR__ . '/inc/muqavile_lib.php';
require_once __DIR__ . '/inc/musteri_lib.php';
require_once __DIR__ . '/inc/tasks_lib.php';
o_created_ensure($conn);
mq_heal($conn);

if (!d_table($conn, 'sifarisler')) { die('sifarisler cədvəli tapılmadı.'); }
ss_auto_once($conn);
o_prio_ensure($conn);
o_arxiv_ensure($conn);

/* ---- kütləvi əməliyyat (bütün işçilər): arxiv / təcili ---- */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && in_array(($_POST['do'] ?? ''), ['arxiv', 'unarxiv', 'prio1', 'prio0'], true)) {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) { $_SESSION['so_flash'] = [false, 'Sessiya yenilənib, yenidən cəhd edin.']; }
    else {
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])))));
        $ids = array_slice($ids, 0, 500);
        if ($ids) {
            $in = implode(',', $ids); $dd = (string)$_POST['do'];
            $col = str_starts_with($dd, 'prio') ? 'prioritet' : 'arxiv';
            $val = in_array($dd, ['arxiv', 'prio1'], true) ? 1 : 0;
            $conn->query("UPDATE sifarisler SET `$col`=$val WHERE id IN ($in)");
            $_SESSION['so_flash'] = [true, count($ids) . ' sifariş: ' . ['arxiv' => 'arxivə atıldı', 'unarxiv' => 'arxivdən çıxarıldı', 'prio1' => 'təcili işarələndi', 'prio0' => 'təcili işarəsi götürüldü'][$dd] . '.'];
        } else $_SESSION['so_flash'] = [false, 'Sifariş seçilməyib.'];
    }
    header('Location: ' . ($_SERVER['REQUEST_URI'] ?? 'sifarisler.php')); exit;
}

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
$delOnly = d_col($conn, 'sifarisler', 'deleted_at') ? ' AND s.deleted_at IS NULL' : '';
$arx = !empty($_GET['arxiv']);
$del = $delOnly . ' AND s.arxiv=0';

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

/* ---- idarəetmə: aktiv / gecikən / dayanan sifarişlər ---- */
$STUCK_DAYS = 2;
$today = date('Y-m-d');
$act = []; $etaMap = []; $overdue = []; $stuck = []; $dueToday = [];
if (d_table($conn, 'sifaris_tapshiriq')) {
    foreach (d_rows($conn, "SELECT t.sifaris_id AS id, SUM(t.status IN ('gozleyir','aktiv','icrada')) AS acik,
            GREATEST(COALESCE(MAX(t.created_at),'2000-01-01'), COALESCE(MAX(t.baslama),'2000-01-01'), COALESCE(MAX(t.bitme),'2000-01-01')) AS last
            FROM sifaris_tapshiriq t JOIN sifarisler s ON s.id = t.sifaris_id WHERE 1=1$del GROUP BY t.sifaris_id HAVING acik > 0") as $r) $act[(int)$r['id']] = (string)$r['last'];
}
if ($act && o_eta_ensure($conn)) {
    foreach (d_rows($conn, "SELECT sifaris_id, hazir_tarix FROM sifaris_eta WHERE hazir_tarix IS NOT NULL") as $r) {
        $id = (int)$r['sifaris_id']; if (!isset($act[$id])) continue;
        $etaMap[$id] = (string)$r['hazir_tarix'];
        if ($etaMap[$id] < $today) $overdue[$id] = (int)floor((strtotime($today) - strtotime($etaMap[$id])) / 86400);
        elseif ($etaMap[$id] === $today) $dueToday[$id] = 1;
    }
}
foreach ($act as $id => $last) {
    if ($last < '2001-01-01') continue;
    $days = (int)floor((time() - strtotime($last)) / 86400);
    if ($days >= $STUCK_DAYS) $stuck[$id] = $days;
}
/* kənar sifarişlər: təchizatçı gec təsdiqləyir / gec hazırlayır */
$knLate = [];
if (d_table($conn, 'kenar_is')) {
    $knN = kn_type_names();
    foreach (d_rows($conn, "SELECT k.sifaris_id AS oid, k.tip, k.status, k.tedarukcu, k.created_at, k.tesdiq_at, k.hazir_at FROM kenar_is k JOIN sifarisler s ON s.id = k.sifaris_id WHERE k.status IN ('gonderildi','tesdiq','apar','hazir')$del") as $r) {
        $base = $r['status'] === 'gonderildi' ? $r['created_at'] : ($r['status'] === 'hazir' ? $r['hazir_at'] : $r['tesdiq_at']);
        if (!$base) continue;
        $days = (int)floor((time() - strtotime((string)$base)) / 86400);
        $lim = $r['status'] === 'gonderildi' ? 2 : 3;
        if ($days < $lim) continue;
        $what = $r['status'] === 'gonderildi' ? 'təsdiqləmir' : ($r['status'] === 'hazir' ? 'götürülmür (hazırdır)' : 'hazır etmir');
        $knLate[(int)$r['oid']][] = ($knN[$r['tip']] ?? 'Kənar') . ': təchizatçı' . ($r['tedarukcu'] !== '' ? ' (' . $r['tedarukcu'] . ')' : '') . ' ' . $days . ' gündür ' . $what;
    }
}
asort($overdue); arsort($overdue); arsort($stuck);
mq_ensure($conn);
mq_gate_ensure($conn);
$mqAdminIds = array_map('intval', array_column(d_rows($conn, "SELECT m.sifaris_id FROM sifaris_muqavile m JOIN sifarisler s ON s.id=m.sifaris_id WHERE m.status<>'imzalandi' AND s.imza_tesdiq=1$del"), 'sifaris_id'));
$mqUnsigned = array_map('intval', array_column(d_rows($conn, "SELECT m.sifaris_id FROM sifaris_muqavile m JOIN sifarisler s ON s.id=m.sifaris_id WHERE m.status<>'imzalandi' AND s.imza_tesdiq=0$del"), 'sifaris_id'));
$mqSignedIds = array_map('intval', array_column(d_rows($conn, "SELECT m.sifaris_id FROM sifaris_muqavile m JOIN sifarisler s ON s.id=m.sifaris_id WHERE m.status='imzalandi'$del"), 'sifaris_id'));
$fl = in_array(($_GET['f'] ?? ''), ['aktiv', 'gec', 'dayan', 'bugun', 'imza', 'imzali', 'adminok'], true) ? (string)$_GET['f'] : '';

/* ---- aylıq bölgü: yaradılan / əvvəlki aydan qalan / təhvil verilən ---- */
$ay = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['ay'] ?? '')) ? (string)$_GET['ay'] : date('Y-m');
$mf = in_array(($_GET['m'] ?? ''), ['yeni', 'qalan', 'teslim'], true) ? (string)$_GET['m'] : '';
$mStart = $ay . '-01'; $mEnd = date('Y-m-d', strtotime($mStart . ' +1 month'));
$delivAt = [];
if (d_table($conn, 'sifaris_tapshiriq')) foreach (d_rows($conn, "SELECT t.sifaris_id AS id, MAX(t.bitme) AS d FROM sifaris_tapshiriq t JOIN sifarisler s ON s.id=t.sifaris_id WHERE 1=1$delOnly GROUP BY t.sifaris_id HAVING SUM(t.status<>'bitdi')=0 AND MAX(t.bitme) IS NOT NULL") as $r) $delivAt[(int)$r['id']] = (string)$r['d'];
$mSet = ['yeni' => [], 'qalan' => [], 'teslim' => []];
foreach (d_rows($conn, "SELECT s.id, DATE(s.tarix) AS d FROM sifarisler s WHERE 1=1$delOnly") as $r) {
    $id = (int)$r['id']; $cd = (string)$r['d'];
    if ($cd >= $mStart && $cd < $mEnd) $mSet['yeni'][] = $id;
    if ($cd !== '' && $cd < $mStart && (isset($act[$id]) || (isset($delivAt[$id]) && substr($delivAt[$id], 0, 10) >= $mStart))) $mSet['qalan'][] = $id;
}
foreach ($delivAt as $id => $d) { $dd = substr($d, 0, 10); if ($dd >= $mStart && $dd < $mEnd) $mSet['teslim'][] = $id; }
$azAy = ['01' => 'Yanvar', '02' => 'Fevral', '03' => 'Mart', '04' => 'Aprel', '05' => 'May', '06' => 'İyun', '07' => 'İyul', '08' => 'Avqust', '09' => 'Sentyabr', '10' => 'Oktyabr', '11' => 'Noyabr', '12' => 'Dekabr'];
$ayName = fn(string $ym) => ($azAy[substr($ym, 5, 2)] ?? $ym) . ' ' . substr($ym, 0, 4);

/* ---- filtrlər ---- */
$w = "1=1" . ($arx ? "$delOnly AND s.arxiv=1" : ($mf !== '' ? $delOnly : $del));
if ($mf !== '') $w .= $mSet[$mf] ? ' AND s.id IN (' . implode(',', array_map('intval', $mSet[$mf])) . ')' : ' AND 0';
if ($fl !== '') {
    $pool = $fl === 'aktiv' ? array_keys($act) : ($fl === 'gec' ? array_keys($overdue) : ($fl === 'dayan' ? array_keys($stuck) : ($fl === 'imza' ? $mqUnsigned : ($fl === 'imzali' ? $mqSignedIds : ($fl === 'adminok' ? $mqAdminIds : array_keys($dueToday))))));
    $w .= $pool ? ' AND s.id IN (' . implode(',', array_map('intval', $pool)) . ')' : ' AND 0';
}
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

$sel = "s.id, s.tarix, " . (d_col($conn, 'sifarisler', 'created_at') ? 's.created_at' : 'NULL') . " AS created_at, s.telefon, s.unvan,
        " . ($hasCode ? 's.sifaris_id' : "CAST(s.id AS CHAR)") . " AS kod,
        " . ($hasMusteri ? 's.musteri_adi' : "''") . " AS musteri,
        " . ($hasType ? 's.order_type' : "''") . " AS tip,
        " . ($hasStatus ? 's.status_slug' : "''") . " AS st,
        " . ($hasKat ? 's.kateqoriya_id' : "''") . " AS kats,
        " . (d_col($conn, 'sifarisler', 'miqdar') ? 's.miqdar' : '1') . " AS miqdar,
        COALESCE(NULLIF(" . ($hasCustom ? 's.custom_product_name' : "''") . ",''), " . ($hasProd ? 'p.ad' : "''") . ", '') AS ad,
        " . (d_col($conn, 'sifarisler', 'aciqlama') ? 's.aciqlama' : "''") . " AS acq,
        $total AS tot, $paidExpr AS paid, s.prioritet AS prio";
$inner = "SELECT $sel FROM sifarisler s " . ($hasProd ? 'LEFT JOIN products p ON p.id = s.product_id ' : '') . "$payJoin WHERE $w";
$outerW = $debtOnly ? 'WHERE t.tot - t.paid > 0.009' : '';

if (!empty($_GET['export'])) {
    $em = o_status_map($conn);
    header('Content-Type: text/csv; charset=UTF-8'); header('Content-Disposition: attachment; filename="sifarisler_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w'); fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Kod', 'Tarix', 'Müştəri', 'Telefon', 'Sifariş', 'Say', 'Status', 'Məbləğ', 'Ödənilən', 'Qalıq', 'Təcili'], ';');
    foreach (d_rows($conn, "SELECT t.* FROM ($inner) t $outerW ORDER BY t.prio DESC, t.id DESC LIMIT 5000") as $r) {
        fputcsv($out, [$r['kod'], substr((string)$r['tarix'], 0, 10), $r['musteri'], $r['telefon'], $r['ad'], $r['miqdar'], $em[strtolower((string)$r['st'])]['title'] ?? $r['st'],
            number_format((float)$r['tot'], 2, ',', ''), number_format((float)$r['paid'], 2, ',', ''), number_format(max(0, (float)$r['tot'] - (float)$r['paid']), 2, ',', ''), (int)$r['prio'] ? 'bəli' : ''], ';');
    }
    fclose($out); exit;
}
tk_backfill_kenar($conn);
$sum = d_one($conn, "SELECT COUNT(*) AS c, COALESCE(SUM(t.tot),0) AS tot, COALESCE(SUM(t.paid),0) AS paid, COALESCE(SUM(GREATEST(t.tot - t.paid, 0)),0) AS qal FROM ($inner) t $outerW");
$cnt = (int)($sum['c'] ?? 0);
$pages = max(1, (int)ceil($cnt / $PER));
if ($page > $pages) $page = $pages;
$off = ($page - 1) * $PER;
$rows = d_rows($conn, "SELECT t.* FROM ($inner) t $outerW ORDER BY t.prio DESC, t.id DESC LIMIT $PER OFFSET $off");

$pgTot = $pgPaid = $pgLeft = 0.0;
foreach ($rows as $r0) { $pgTot += (float)$r0['tot']; $pgPaid += (float)$r0['paid']; $pgLeft += max(0, (float)$r0['tot'] - (float)$r0['paid']); }
$imgMap = [];
if ($rows && d_table($conn, 'sifaris_sekiller')) foreach (d_rows($conn, 'SELECT sifaris_id, sekil FROM sifaris_sekiller WHERE sifaris_id IN (' . implode(',', array_map('intval', array_column($rows, 'id'))) . ') ORDER BY id ASC') as $r) if (!empty($r['sekil'])) $imgMap[(int)$r['sifaris_id']][] = basename((string)$r['sekil']);
$mqMap = []; $mqAdmOk = [];
if ($rows) { mq_gate_ensure($conn); foreach (d_rows($conn, 'SELECT id FROM sifarisler WHERE imza_tesdiq=1 AND id IN (' . implode(',', array_map('intval', array_column($rows, 'id'))) . ')') as $r) $mqAdmOk[(int)$r['id']] = true; }
if ($rows) foreach (d_rows($conn, 'SELECT sifaris_id, status FROM sifaris_muqavile WHERE sifaris_id IN (' . implode(',', array_map('intval', array_column($rows, 'id'))) . ')') as $r) $mqMap[(int)$r['sifaris_id']] = (string)$r['status'];
$stMap = o_status_map($conn);
$openSteps = ss_open_steps($conn, array_column($rows, 'id'));
// Şkaf Cızım: ölçü vəziyyəti (nişan kimi)
require_once __DIR__ . '/inc/skaf_lib.php';
$skMap = [];
if ($rows && sk_ensure($conn)) foreach (d_rows($conn, 'SELECT sifaris_id, olcu_status, olcu_tarix FROM skaf_olcu WHERE sifaris_id IN (' . implode(',', array_map('intval', array_column($rows, 'id'))) . ')') as $skr) $skMap[(int)$skr['sifaris_id']] = $skr;
$catNames = [];
if (d_table($conn, 'kateqoriyalar')) foreach (d_rows($conn, 'SELECT id, ad FROM kateqoriyalar') as $r) $catNames[(int)$r['id']] = (string)$r['ad'];

/* aktiv sifarişlərin status say-ı və "diqqət tələb edir" siyahısı */
$stCnt = [];
if ($act && $hasStatus) foreach (d_rows($conn, "SELECT LOWER(s.status_slug) AS sl, COUNT(*) AS c FROM sifarisler s WHERE 1=1$del AND s.id IN (" . implode(',', array_keys($act)) . ") GROUP BY LOWER(s.status_slug) ORDER BY c DESC") as $r) if ($r['sl'] !== '') $stCnt[$r['sl']] = (int)$r['c'];
$attIds = array_slice(array_unique(array_merge(array_keys($overdue), array_keys($knLate), array_keys($stuck))), 0, 10);
$CU = cu_all($conn);
$attRows = [];
if ($attIds) {
    foreach (d_rows($conn, "SELECT s.id, " . ($hasCode ? 's.sifaris_id' : 'CAST(s.id AS CHAR)') . " AS kod, " . ($hasMusteri ? 's.musteri_adi' : "''") . " AS musteri FROM sifarisler s WHERE s.id IN (" . implode(',', array_map('intval', $attIds)) . ")") as $r) $attRows[(int)$r['id']] = $r;
    $attSteps = ss_open_steps($conn, $attIds);
}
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
  <button type="button" class="btn ghost" id="reloadBtn" style="margin-left:auto" title="Səhifəni yenilə"><i class="bi bi-arrow-clockwise"></i> Yenilə</button>
  <select id="autoRl" aria-label="Avtomatik yenilə" title="Avtomatik yenilə"><option value="0">Avto: söndürülü</option><option value="30">Avto: 30 san</option><option value="60">Avto: 1 dəq</option><option value="300">Avto: 5 dəq</option></select>
  <a class="btn ghost" href="<?= axca_h(qs(['export' => '1'])) ?>" title="Cari süzgəclə CSV (Excel-də açılır)"><i class="bi bi-file-earmark-spreadsheet"></i> Excel</a>
  <a class="btn" href="sifaris_yeni.php"><i class="bi bi-plus-lg"></i> Yeni sifariş</a>
</div>

<div class="kpis" style="margin-top:14px">
  <div class="card kpi"><div class="l">Tapılan sifariş</div><div class="v"><?= axca_h(d_int($cnt)) ?></div></div>
  <div class="card kpi"><div class="l">Ümumi məbləğ</div><div class="v"><?= axca_h(d_money((float)($sum['tot'] ?? 0))) ?></div></div>
  <div class="card kpi"><div class="l">Ödənilən</div><div class="v"><?= axca_h(d_money((float)($sum['paid'] ?? 0))) ?></div></div>
  <div class="card kpi"><div class="l">Qalıq borc</div><div class="v"><?= axca_h(d_money((float)($sum['qal'] ?? 0))) ?></div></div>
</div>

<div class="kpis" style="margin-top:10px">
  <a class="card kpi" href="<?= axca_h(qs(['f' => $fl === 'aktiv' ? '' : 'aktiv', 'p' => ''])) ?>" style="text-decoration:none;color:inherit<?= $fl === 'aktiv' ? ';outline:2px solid var(--accent,#2563eb)' : '' ?>"><div class="l">Aktiv sifariş</div><div class="v"><?= count($act) ?></div></a>
  <a class="card kpi" href="<?= axca_h(qs(['f' => $fl === 'bugun' ? '' : 'bugun', 'p' => ''])) ?>" style="text-decoration:none;color:inherit<?= $fl === 'bugun' ? ';outline:2px solid var(--accent,#2563eb)' : '' ?>"><div class="l">Bu gün hazır olmalı</div><div class="v"><?= count($dueToday) ?></div></a>
  <a class="card kpi" href="<?= axca_h(qs(['f' => $fl === 'gec' ? '' : 'gec', 'p' => ''])) ?>" style="text-decoration:none;color:inherit<?= $fl === 'gec' ? ';outline:2px solid var(--accent,#2563eb)' : '' ?>"><div class="l">Gecikən</div><div class="v" style="color:var(--bad)"><?= count($overdue) ?></div></a>
  <a class="card kpi" href="<?= axca_h(qs(['f' => $fl === 'dayan' ? '' : 'dayan', 'p' => ''])) ?>" style="text-decoration:none;color:inherit<?= $fl === 'dayan' ? ';outline:2px solid var(--accent,#2563eb)' : '' ?>"><div class="l"><?= $STUCK_DAYS ?>+ gün dayanan</div><div class="v" style="color:#b45309"><?= count($stuck) ?></div></a>
</div>

<?php if ($attRows): ?>
<div class="card" style="margin-top:10px;border-left:4px solid #c0392b">
  <b><i class="bi bi-exclamation-triangle"></i> Diqqət tələb edir</b>
  <div style="margin-top:8px;display:flex;flex-direction:column;gap:6px">
  <?php foreach ($attIds as $id): if (!isset($attRows[$id])) continue; $r = $attRows[$id];
        $why = [];
        if (isset($overdue[$id])) $why[] = 'hazır olma tarixi ' . $overdue[$id] . ' gün keçib';
        if (isset($stuck[$id])) $why[] = $stuck[$id] . ' gündür heç bir addım atılmayıb';
        foreach ($knLate[$id] ?? [] as $kl) $why[] = $kl;
        $os = $attSteps[$id] ?? []; ?>
    <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
      <a href="sifaris_bax.php?id=<?= (int)$id ?>"><b><?= axca_h($r['kod']) ?></b></a>
      <span><?= axca_h($r['musteri'] !== '' ? $r['musteri'] : '') ?></span>
      <span class="muted"><?= axca_h(implode(' · ', $why)) ?></span>
      <span><?= ss_use_pills($os) ? ss_open_pills($os) : '' ?></span>
    </div>
  <?php endforeach; ?>
  </div>
</div>
<?php endif; ?>

<?php if ($stCnt): ?>
<div class="filters" style="margin-top:10px">
  <span class="muted" style="align-self:center">Aktiv sifarişlər statusa görə:</span>
  <?php foreach (array_slice($stCnt, 0, 10, true) as $sl => $c): ?>
    <a class="chip <?= $status === $sl ? 'on' : '' ?>" href="<?= axca_h(qs(['status' => $status === $sl ? '' : $sl, 'p' => ''])) ?>"><?= axca_h($stMap[$sl]['title'] ?? $sl) ?> <b><?= $c ?></b></a>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<div class="card" style="margin-top:10px;display:flex;gap:8px;flex-wrap:wrap;align-items:center">
  <b><i class="bi bi-calendar3"></i> Ay:</b>
  <select onchange="location.href=this.value" aria-label="Ay">
    <?php for ($i = 0; $i < 13; $i++): $ym = date('Y-m', strtotime(date('Y-m-01') . " -$i month")); ?>
      <option value="<?= axca_h(qs(['ay' => $ym, 'p' => ''])) ?>" <?= $ym === $ay ? 'selected' : '' ?>><?= axca_h($ayName($ym)) ?></option>
    <?php endfor; ?>
  </select>
  <a class="chip <?= $mf === 'yeni' ? 'on' : '' ?>" href="<?= axca_h(qs(['m' => $mf === 'yeni' ? '' : 'yeni', 'ay' => $ay, 'p' => ''])) ?>"><?= axca_h($ayName($ay)) ?>-da yaradılan <b><?= count($mSet['yeni']) ?></b></a>
  <a class="chip <?= $mf === 'qalan' ? 'on' : '' ?>" href="<?= axca_h(qs(['m' => $mf === 'qalan' ? '' : 'qalan', 'ay' => $ay, 'p' => ''])) ?>">Əvvəlki aylardan qalan <b><?= count($mSet['qalan']) ?></b></a>
  <a class="chip <?= $mf === 'teslim' ? 'on' : '' ?>" href="<?= axca_h(qs(['m' => $mf === 'teslim' ? '' : 'teslim', 'ay' => $ay, 'p' => ''])) ?>"><?= axca_h($ayName($ay)) ?>-da təhvil verilən <b><?= count($mSet['teslim']) ?></b></a>
</div>

<form method="get" action="sifarisler.php" class="card filterbar">
  <?php if ($mf !== ''): ?><input type="hidden" name="m" value="<?= axca_h($mf) ?>"><input type="hidden" name="ay" value="<?= axca_h($ay) ?>"><?php endif; ?>
  <?php if ($fl !== ''): ?><input type="hidden" name="f" value="<?= axca_h($fl) ?>"><?php endif; ?>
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
  <?php if ($hasKat && $catNames): ?>
  <select name="kat" aria-label="Kateqoriya">
    <option value="0">Bütün kateqoriyalar</option>
    <?php foreach ($catNames as $cid => $cn): ?><option value="<?= (int)$cid ?>" <?= $katF === (int)$cid ? 'selected' : '' ?>><?= axca_h($cn) ?></option><?php endforeach; ?>
  </select>
  <?php endif; ?>
  <button type="submit" class="btn">Axtar</button>
  <?php if ($q !== '' || $status !== '' || $from !== '' || $to !== '' || $type !== '' || $debtOnly || $katF > 0 || $fl !== '' || $mf !== ''): ?>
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
  <a class="chip <?= $fl === 'imzali' ? 'on' : '' ?>" href="<?= axca_h(qs(['f' => $fl === 'imzali' ? '' : 'imzali', 'p' => ''])) ?>">✔ İmzalanmış <b><?= count($mqSignedIds) ?></b></a>
  <a class="chip <?= $fl === 'adminok' ? 'on' : '' ?>" href="<?= axca_h(qs(['f' => $fl === 'adminok' ? '' : 'adminok', 'p' => ''])) ?>">✔ Admin tərəfindən qəbul edilib <b><?= count($mqAdminIds) ?></b></a>
  <a class="chip <?= $fl === 'imza' ? 'on' : '' ?>" href="<?= axca_h(qs(['f' => $fl === 'imza' ? '' : 'imza', 'p' => ''])) ?>">✍ İmza gözləyən <b><?= count($mqUnsigned) ?></b></a>
  <a class="chip <?= $arx ? 'on' : '' ?>" href="<?= axca_h(qs(['arxiv' => $arx ? '' : '1', 'p' => ''])) ?>"><i class="bi bi-archive"></i> Arxiv</a>
</div>

<div class="card" style="padding:0">
<?php if (!$rows): ?>
  <div class="empty" style="padding:24px;text-align:center">Heç bir sifariş tapılmadı.</div>
<?php else: ?>
  <?php if ($soFlash): ?><div class="card" style="margin-bottom:10px;padding:10px 14px;<?= $soFlash[0] ? 'background:#e8f7ee;color:#116b35' : 'background:#fdecea;color:#7f1d1d' ?>"><?= axca_h($soFlash[1]) ?></div><?php endif; ?>
  <?php if (true): ?>
  <form method="post" id="delf" style="display:none"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="del"><div id="delids"></div></form>
  <div id="bulkbar" style="display:none;align-items:center;gap:10px;margin-bottom:10px;padding:10px 14px;background:#fff4e0;border:1px solid #f2d27a;border-radius:10px"><b id="bulkn">0</b> sifariş seçilib
    <span style="margin-left:auto;display:flex;gap:6px;flex-wrap:wrap">
      <button type="button" class="btn ghost" data-bulk="prio1">🔥 Təcili et</button>
      <button type="button" class="btn ghost" data-bulk="prio0">Təcilini götür</button>
      <?php if ($arx): ?><button type="button" class="btn ghost" data-bulk="unarxiv">Arxivdən çıxar</button><?php else: ?><button type="button" class="btn ghost" data-bulk="arxiv"><i class="bi bi-archive"></i> Arxivə at</button><?php endif; ?>
      <?php if ($canDel): ?><button type="button" class="btn" id="bulkdel" style="background:#c0392b"><i class="bi bi-trash"></i> Sil</button><?php endif; ?>
    </span></div>
  <?php endif; ?>
  <div class="scroll"><table class="rt">
    <thead><tr>
      <?php if (true): ?><th style="width:34px"><input type="checkbox" id="chkall" title="Hamısını seç"></th><?php endif; ?><th>Kod</th><th>Tarix</th><th>Müştəri</th><th>Sifariş / açıqlama</th><th>Şəkil</th><th>Status</th><th class="n">Məbləğ</th><th class="n">Ödənilən</th><th class="n">Qalıq</th><?php if ($canDel): ?><th style="width:40px"></th><?php endif; ?>
    </tr></thead>
    <tbody>
    <?php foreach ($rows as $o):
        $tot = (float)$o['tot']; $paid = (float)$o['paid']; $left = max(0, $tot - $paid);
        $kn = [];
        foreach (array_filter(array_map('intval', explode(',', (string)$o['kats']))) as $cid) if (isset($catNames[$cid])) $kn[] = $catNames[$cid];
        $url = 'sifaris_bax.php?id=' . (int)$o['id']; ?>
      <tr class="clickable" onclick="location.href='<?= axca_h($url) ?>'">
        <?php if (true): ?><td onclick="event.stopPropagation()"><input type="checkbox" class="chk" value="<?= (int)$o['id'] ?>"></td><?php endif; ?>
        <td data-l="Kod"><a href="<?= axca_h($url) ?>"><b><?= axca_h($o['kod']) ?></b></a><?php if ((int)$o['prio'] === 1): ?><br><span class="pill" style="background:#c0392b;color:#fff">🔥 Təcili</span><?php endif; ?>
          <?php $mqs = $mqMap[(int)$o['id']] ?? ''; if ($mqs === 'imzalandi'): ?><br><small style="color:#116b35;font-weight:600">✍ imzalanıb</small><?php elseif ($mqs !== '' && !empty($mqAdmOk[(int)$o['id']])): ?><br><small style="color:#116b35;font-weight:600">✔ admin tərəfindən qəbul edilib</small><?php elseif ($mqs !== ''): ?><br><small style="color:#b45309;font-weight:600">⏳ imza gözlənir</small><?php endif; ?></td>
        <td data-l="Tarix"><?php [$enT, $enX] = o_entry($o); echo axca_h(o_dt($enT)); if ($enX && isset($act[(int)$o['id']])): ?><br><small class="muted">⏳ keçib: <?= axca_h(o_dur(time() - (int)strtotime($enT))) ?></small><?php endif; ?>
          <?php $oid = (int)$o['id']; if (isset($etaMap[$oid])): ?><br><small class="muted">Hazır: <?= axca_h($etaMap[$oid]) ?></small><?php endif; ?>
          <?php if (isset($overdue[$oid])): ?><br><small style="color:#c0392b;font-weight:600">⏰ <?= $overdue[$oid] ?> gün gecikir</small><?php endif; ?>
          <?php if (isset($skMap[$oid]) && $skMap[$oid]['olcu_status'] !== 'lazim_deyil'): $skr = $skMap[$oid]; ?><br><small style="font-weight:600;color:<?= axca_h(SK_STATUSES[$skr['olcu_status']][1] ?? '#666') ?>">📐 <?= axca_h(sk_status_title((string)$skr['olcu_status'])) ?><?= $skr['olcu_tarix'] ? ' · ' . axca_h(date('d.m H:i', strtotime((string)$skr['olcu_tarix']))) : '' ?></small><?php endif; ?></td>
        <td data-l="Müştəri"><?= axca_h($o['musteri'] !== '' ? $o['musteri'] : '—') ?><?php $cuk = cu_key((string)$o['telefon']); if ($cuk !== '' && isset($CU[$cuk])): ?> <a href="musteri.php?k=<?= axca_h($cuk) ?>" class="pill" style="background:<?= axca_h($CU[$cuk]['seviye']['reng']) ?>;color:#fff;font-size:10px;text-decoration:none" title="<?= (int)$CU[$cuk]['say'] ?> sifariş"><?= axca_h($CU[$cuk]['seviye']['ad']) ?></a><?php endif; ?><br><small class="muted"><?= axca_h($o['telefon']) ?></small><?php if (trim((string)$o['unvan']) !== ''): ?><br><small class="muted">📍 <?= axca_h(mb_strimwidth(trim((string)$o['unvan']), 0, 60, '…')) ?></small><?php endif; ?></td>
        <td data-l="Sifariş">
          <?= $o['tip'] === 'ready' ? '<span class="tag">Hazır</span> ' : ($o['tip'] === 'custom' ? '<span class="tag alt">Xüsusi</span> ' : '') ?>
          <?= axca_h($o['ad'] !== '' ? $o['ad'] : '—') ?><?= (int)$o['miqdar'] > 1 ? ' × ' . (int)$o['miqdar'] : '' ?>
          <?php if (trim((string)$o['acq']) !== ''): ?><br><small class="muted"><?= axca_h(mb_strimwidth(preg_replace('/\s+/u', ' ', trim((string)$o['acq'])), 0, 110, '…')) ?></small><?php endif; ?>
          <?php if ($kn): ?><br><small class="muted"><?= axca_h(implode(', ', $kn)) ?></small><?php endif; ?>
        </td>
        <td data-l="Şəkil" onclick="event.stopPropagation()"><?php $im = $imgMap[(int)$o['id']] ?? []; if ($im): ?><div class="oimgs" data-grp="<?= (int)$o['id'] ?>"><?php foreach (array_slice($im, 0, 3) as $f): $u = 'uploads/orders/' . rawurlencode($f); ?><img class="oimg" src="<?= axca_h($u) ?>" data-full="<?= axca_h($u) ?>" alt="" loading="lazy"><?php endforeach; ?><?php if (count($im) > 3): ?><span class="oimg more" data-full="<?= axca_h('uploads/orders/' . rawurlencode($im[3])) ?>">+<?= count($im) - 3 ?></span><?php endif; ?></div><div hidden data-all="<?= (int)$o['id'] ?>"><?php foreach ($im as $f): ?><i data-full="uploads/orders/<?= axca_h(rawurlencode($f)) ?>"></i><?php endforeach; ?></div><?php else: ?><span class="muted">—</span><?php endif; ?></td>
        <td data-l="Status"><?php $os = $openSteps[(int)$o['id']] ?? []; if (ss_use_pills($os)): echo ss_open_pills($os); else: echo o_pill($o['st'], $stMap); endif; ?>
          <?php if (isset($stuck[(int)$o['id']])): ?><br><small style="color:#b45309;font-weight:600">⚠ <?= $stuck[(int)$o['id']] ?> gündür dayanıb</small><?php endif; ?></td>
        <td class="n" data-l="Məbləğ"><?= axca_h(d_money($tot)) ?></td>
        <td class="n" data-l="Ödənilən"><?= axca_h(d_money($paid)) ?></td>
        <td class="n" data-l="Qalıq"><b style="color:var(<?= $left > 0.009 ? '--bad' : '--good' ?>)"><?= $left > 0.009 ? axca_h(d_money($left)) : '✓ ödənilib' ?></b></td>
        <?php if ($canDel): ?><td onclick="event.stopPropagation()"><button type="button" class="btn ghost sm" data-del1="<?= (int)$o['id'] ?>" data-kod="<?= axca_h($o['kod']) ?>" title="Sil" style="color:#c0392b"><i class="bi bi-trash"></i></button></td><?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot>
      <tr style="background:var(--border,#eef2f7);font-weight:700">
        <td colspan="7" style="text-align:right">Bu səhifə (<?= count($rows) ?> sifariş)</td>
        <td class="n" data-l="Məbləğ"><?= axca_h(d_money($pgTot)) ?></td><td class="n" data-l="Ödənilən"><?= axca_h(d_money($pgPaid)) ?></td><td class="n" data-l="Qalıq"><?= axca_h(d_money($pgLeft)) ?></td><?php if ($canDel): ?><td></td><?php endif; ?>
      </tr>
      <tr style="background:#e8f0fe;font-weight:800">
        <td colspan="7" style="text-align:right">CƏMİ<?= ($q !== '' || $status !== '' || $from !== '' || $to !== '' || $type !== '' || $debtOnly || $katF > 0 || $fl !== '' || $mf !== '' || $arx) ? ' (seçilmiş süzgəclərə görə, ' : ' (' ?><?= (int)$cnt ?> sifariş)</td>
        <td class="n" data-l="Cəmi məbləğ"><?= axca_h(d_money((float)($sum['tot'] ?? 0))) ?></td><td class="n" data-l="Cəmi ödəniş"><?= axca_h(d_money((float)($sum['paid'] ?? 0))) ?></td><td class="n" data-l="Cəmi qalıq"><?= axca_h(d_money((float)($sum['qal'] ?? 0))) ?></td><?php if ($canDel): ?><td></td><?php endif; ?>
      </tr>
    </tfoot>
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
<?php if (true): ?>
<script>
(function(){
var chks=function(){return [].slice.call(document.querySelectorAll('.chk'));};
function upd(){var c=chks().filter(function(x){return x.checked}),b=document.getElementById('bulkbar');document.getElementById('bulkn').textContent=c.length;b.style.display=c.length?'flex':'none';}
function send(ids,msg,act){if(!ids.length||(msg&&!confirm(msg)))return;var h=document.getElementById('delids');document.querySelector('#delf [name=do]').value=act||'del';h.innerHTML='';ids.forEach(function(i){var x=document.createElement('input');x.type='hidden';x.name='ids[]';x.value=i;h.appendChild(x);});document.getElementById('delf').submit();}
document.addEventListener('change',function(e){if(e.target.id==='chkall'){chks().forEach(function(x){x.checked=e.target.checked});upd();}else if(e.target.classList.contains('chk'))upd();});
document.addEventListener('click',function(e){
  var d=e.target.closest('[data-del1]');if(d){send([d.dataset.del1],'Sifariş '+d.dataset.kod+' silinsin? İş tapşırıqları da silinəcək.');return;}
  var bb=e.target.closest('[data-bulk]');if(bb){var i2=chks().filter(function(x){return x.checked}).map(function(x){return x.value});send(i2,'',bb.dataset.bulk);return;}
  if(e.target.closest('#bulkdel')){var ids=chks().filter(function(x){return x.checked}).map(function(x){return x.value});send(ids,ids.length+' sifariş silinsin? İş tapşırıqları da silinəcək, geri qaytarmaq olmaz.');}
},true);
})();
</script>
<?php endif; ?>
<style>
.oimgs{display:flex;gap:4px;align-items:center}
.oimg{width:56px;height:56px;object-fit:cover;border-radius:8px;border:1px solid var(--border);cursor:zoom-in;background:#f1f5f9;flex:none}
.oimg.more{display:grid;place-items:center;font-weight:700;color:var(--text2);font-size:13px}
#olb{position:fixed;inset:0;background:rgba(0,0,0,.85);display:none;align-items:center;justify-content:center;z-index:9999}
#olb img{max-width:96vw;max-height:92vh;object-fit:contain}
#olb button{position:absolute;top:50%;background:rgba(255,255,255,.2);color:#fff;border:0;font-size:34px;padding:8px 14px;cursor:pointer;border-radius:8px}
#olb .x{top:12px;right:12px;font-size:26px}
</style>
<div id="olb"><button class="x" type="button" data-lb="x">✕</button><button type="button" data-lb="p" style="left:12px">‹</button><img alt=""><button type="button" data-lb="n" style="right:12px">›</button></div>
<script>
(function(){
var lb=document.getElementById('olb'),im=lb.querySelector('img'),list=[],ix=0;
function show(){im.src=list[ix];lb.style.display='flex';}
document.addEventListener('click',function(e){
  var t=e.target.closest('.oimg');
  if(t){var g=t.closest('[data-grp]'),oid=g?g.dataset.grp:'';var all=document.querySelectorAll('[data-all="'+oid+'"] i');list=[].map.call(all,function(i){return i.dataset.full});if(!list.length)list=[t.dataset.full];ix=Math.max(0,list.indexOf(t.dataset.full));show();e.stopPropagation();e.preventDefault();return;}
  var b=e.target.closest('[data-lb]');
  if(b){var k=b.dataset.lb;if(k==='x')lb.style.display='none';else{ix=(ix+(k==='n'?1:-1)+list.length)%list.length;show();}return;}
  if(e.target===lb)lb.style.display='none';
},true);
document.addEventListener('keydown',function(e){if(lb.style.display!=='flex')return;if(e.key==='Escape')lb.style.display='none';if(e.key==='ArrowRight'){ix=(ix+1)%list.length;show();}if(e.key==='ArrowLeft'){ix=(ix-1+list.length)%list.length;show();}});
document.getElementById('reloadBtn').onclick=function(){location.reload();};
var sel=document.getElementById('autoRl'),tm=null;
try{sel.value=localStorage.getItem('so_auto')||'0';}catch(x){}
function arm(){if(tm)clearInterval(tm);var v=parseInt(sel.value,10)||0;if(v>0)tm=setInterval(function(){if(!document.querySelector('.chk:checked')&&lb.style.display!=='flex')location.reload();},v*1000);}
sel.onchange=function(){try{localStorage.setItem('so_auto',sel.value);}catch(x){}arm();};arm();
})();
</script>
<?php axca_layout_end();
