<?php
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_login();
if (!in_array((string)($_SESSION['rol'] ?? ''), ['admin', 'superadmin'], true)) {
    http_response_code(403);
    die('İcazə yoxdur.');
}
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/dash_lib.php';
require_once __DIR__ . '/inc/surucu_lib.php';

$cfg = d_cfg($conn);

/* ---------- Dövr ---------- */
[$from, $to, $rangeLabel, $rkey] = d_range(
    (string)($_GET['r'] ?? 'month'),
    (string)($_GET['from'] ?? ''),
    (string)($_GET['to'] ?? '')
);
[$pf, $pt] = d_prev($from, $to);

/* ---------- Kartlar ---------- */
[$ordN, $ordSum] = d_sum_orders($conn, $cfg, $from, $to);
[$ordNp, $ordSump] = d_sum_orders($conn, $cfg, $pf, $pt);
$income  = d_sum_income($conn, $cfg, $from, $to);   $incomeP  = d_sum_income($conn, $cfg, $pf, $pt);
$expense = d_sum_expense($conn, $cfg, $from, $to);  $expenseP = d_sum_expense($conn, $cfg, $pf, $pt);
$manual  = d_sum_manual($conn, $cfg, $from, $to);   $manualP  = d_sum_manual($conn, $cfg, $pf, $pt);
$payroll = d_sum_payroll($conn, $cfg, $from, $to);  $payrollP = d_sum_payroll($conn, $cfg, $pf, $pt);
$net  = $income - $expense;
$netP = $incomeP - $expenseP;

/* Açıq borc (bütün vaxt): sifariş məbləği - ödənilən */
$debt = 0.0; $debtors = [];
if ($cfg['ord'] && $cfg['pay'] && d_col($conn, 'satis_odenisleri', 'satis_type') && d_col($conn, 'satis_odenisleri', 'satis_id')) {
    $am = $cfg['payAmt'];
    $base = "FROM sifarisler s
             LEFT JOIN (SELECT satis_id AS sid, SUM(CAST(`$am` AS DECIMAL(14,2))) AS paid
                        FROM satis_odenisleri WHERE satis_type='sifaris'{$cfg['payDel']} GROUP BY satis_id) p ON p.sid = s.id
             WHERE 1{$cfg['ordDel']}";
    $r = d_one($conn, "SELECT COALESCE(SUM(GREATEST({$cfg['amt']} - ({$cfg['adv']} + COALESCE(p.paid,0)), 0)),0) AS v $base");
    $debt = (float)($r['v'] ?? 0);
    $debtors = d_rows($conn, "SELECT s.id, s.tarix, s.unvan, s.telefon,
                                     {$cfg['amt']} AS amt, ({$cfg['adv']} + COALESCE(p.paid,0)) AS paid,
                                     GREATEST({$cfg['amt']} - ({$cfg['adv']} + COALESCE(p.paid,0)), 0) AS borc
                              $base
                              AND ({$cfg['amt']} - ({$cfg['adv']} + COALESCE(p.paid,0))) > 0
                              ORDER BY borc DESC LIMIT 8");
}

/* Davamiyyət (bu gün) */
$cameToday = null; $inNow = null;
if ($cfg['att']) {
    $r = d_one($conn, "SELECT COUNT(DISTINCT user_id) AS v FROM isci_giris_cixis WHERE DATE(giris_vaxti) = CURDATE()");
    $cameToday = (int)($r['v'] ?? 0);
    if ($cfg['attOut']) {
        $r = d_one($conn, "SELECT COUNT(DISTINCT user_id) AS v FROM isci_giris_cixis WHERE DATE(giris_vaxti) = CURDATE() AND cixis_vaxti IS NULL");
        $inNow = (int)($r['v'] ?? 0);
    }
}

/* Anbar */
$stockTotal = null;
if ($cfg['stock'] !== '') {
    $r = d_one($conn, "SELECT COALESCE(SUM(`{$cfg['stock']}`),0) AS v FROM product_stock");
    $stockTotal = (float)($r['v'] ?? 0);
}

/* ---------- Qrafik məlumatları ---------- */
[$fmt, $keys, $labels] = d_buckets($from, $to);
$ordCnt = []; $ordAmt = [];
if ($cfg['ord']) {
    foreach (d_rows($conn, "SELECT DATE_FORMAT(s.tarix,'$fmt') AS k, COUNT(*) AS c, COALESCE(SUM({$cfg['amt']}),0) AS a
                            FROM sifarisler s WHERE DATE(s.tarix) BETWEEN '$from' AND '$to'{$cfg['ordDel']} GROUP BY k") as $r) {
        $ordCnt[$r['k']] = (float)$r['c']; $ordAmt[$r['k']] = (float)$r['a'];
    }
}
$incMap = []; $expMap = [];
if ($cfg['pay']) {
    $dt = $cfg['payDt']; $am = $cfg['payAmt'];
    $incMap = d_map($conn, "SELECT DATE_FORMAT(`$dt`,'$fmt') AS k, COALESCE(SUM(CAST(`$am` AS DECIMAL(14,2))),0) AS v
                            FROM satis_odenisleri WHERE DATE(`$dt`) BETWEEN '$from' AND '$to'{$cfg['payDel']} GROUP BY k");
}
if ($cfg['ord'] && $cfg['adv'] !== '0') {
    foreach (d_map($conn, "SELECT DATE_FORMAT(s.tarix,'$fmt') AS k, COALESCE(SUM({$cfg['adv']}),0) AS v
                           FROM sifarisler s WHERE DATE(s.tarix) BETWEEN '$from' AND '$to'{$cfg['ordDel']} GROUP BY k") as $k => $val) {
        $incMap[$k] = ($incMap[$k] ?? 0) + $val;
    }
}
if ($cfg['xerc']) {
    $expMap = d_map($conn, "SELECT DATE_FORMAT(tarix,'$fmt') AS k, COALESCE(SUM(CAST(mebleg AS DECIMAL(14,2))),0) AS v
                            FROM gunluk_xercler WHERE DATE(tarix) BETWEEN '$from' AND '$to' GROUP BY k");
}

/* Xərc növləri */
$xerc = [];
if ($cfg['xerc'] && $cfg['xTip']) {
    $xerc = d_rows($conn, "SELECT COALESCE(NULLIF(TRIM(xerc_tip),''),'Tip yoxdur') AS t,
                                  COALESCE(SUM(CAST(mebleg AS DECIMAL(14,2))),0) AS v
                           FROM gunluk_xercler WHERE DATE(tarix) BETWEEN '$from' AND '$to'
                           GROUP BY t ORDER BY v DESC LIMIT 10");
}

/* Statuslar (bütün sifarişlər) */
$statuses = [];
if ($cfg['status']) {
    $statuses = d_rows($conn, "SELECT COALESCE(NULLIF(s.status_slug,''),'-') AS slug, COUNT(*) AS c,
                                      COALESCE(MAX(os.title), COALESCE(NULLIF(s.status_slug,''),'Status yoxdur')) AS title,
                                      MIN(COALESCE(os.grp,0)) AS g, MIN(COALESCE(os.rnk,0)) AS r
                               FROM sifarisler s LEFT JOIN order_statuses os ON os.slug = s.status_slug
                               WHERE 1{$cfg['ordDel']} GROUP BY slug ORDER BY g, r, c DESC");
    if (!$statuses) {
        $statuses = d_rows($conn, "SELECT COALESCE(NULLIF(s.status_slug,''),'-') AS slug, COUNT(*) AS c,
                                          COALESCE(NULLIF(s.status_slug,''),'Status yoxdur') AS title
                                   FROM sifarisler s WHERE 1{$cfg['ordDel']} GROUP BY slug ORDER BY c DESC");
    }
}

/* 12 aylıq trend */
$m0 = (new DateTimeImmutable('first day of this month'))->modify('-11 months')->format('Y-m-d');
$m1 = (new DateTimeImmutable('today'))->format('Y-m-d');
[$mfmt, $mkeys, $mlabels] = ['%Y-%m', [], []];
for ($d = new DateTimeImmutable($m0); $d <= new DateTimeImmutable($m1); $d = $d->modify('first day of next month')) {
    $mkeys[] = $d->format('Y-m'); $mlabels[] = $d->format('m.Y');
}
$mOrd = []; $mInc = []; $mExp = [];
if ($cfg['ord']) {
    $mOrd = d_map($conn, "SELECT DATE_FORMAT(s.tarix,'%Y-%m') AS k, COALESCE(SUM({$cfg['amt']}),0) AS v
                          FROM sifarisler s WHERE DATE(s.tarix) BETWEEN '$m0' AND '$m1'{$cfg['ordDel']} GROUP BY k");
}
if ($cfg['pay']) {
    $dt = $cfg['payDt']; $am = $cfg['payAmt'];
    $mInc = d_map($conn, "SELECT DATE_FORMAT(`$dt`,'%Y-%m') AS k, COALESCE(SUM(CAST(`$am` AS DECIMAL(14,2))),0) AS v
                          FROM satis_odenisleri WHERE DATE(`$dt`) BETWEEN '$m0' AND '$m1'{$cfg['payDel']} GROUP BY k");
}
if ($cfg['ord'] && $cfg['adv'] !== '0') {
    foreach (d_map($conn, "SELECT DATE_FORMAT(s.tarix,'%Y-%m') AS k, COALESCE(SUM({$cfg['adv']}),0) AS v
                           FROM sifarisler s WHERE DATE(s.tarix) BETWEEN '$m0' AND '$m1'{$cfg['ordDel']} GROUP BY k") as $k => $val) {
        $mInc[$k] = ($mInc[$k] ?? 0) + $val;
    }
}
if ($cfg['xerc']) {
    $mExp = d_map($conn, "SELECT DATE_FORMAT(tarix,'%Y-%m') AS k, COALESCE(SUM(CAST(mebleg AS DECIMAL(14,2))),0) AS v
                          FROM gunluk_xercler WHERE DATE(tarix) BETWEEN '$m0' AND '$m1' GROUP BY k");
}

/* Son sifarişlər */
$recent = [];
if ($cfg['ord']) {
    $stSel  = $cfg['status'] ? ", s.status_slug, os.title AS st_title, os.bg AS st_bg" : ", NULL AS status_slug, NULL AS st_title, NULL AS st_bg";
    $stJoin = $cfg['status'] ? "LEFT JOIN order_statuses os ON os.slug = s.status_slug" : "";
    $recent = d_rows($conn, "SELECT s.id, s.tarix, s.unvan, s.telefon, {$cfg['amt']} AS amt $stSel
                             FROM sifarisler s $stJoin WHERE 1{$cfg['ordDel']}
                             ORDER BY s.id DESC LIMIT 10");
    if (!$recent) {
        $recent = d_rows($conn, "SELECT s.id, s.tarix, s.unvan, s.telefon, {$cfg['amt']} AS amt,
                                        NULL AS status_slug, NULL AS st_title, NULL AS st_bg
                                 FROM sifarisler s WHERE 1{$cfg['ordDel']} ORDER BY s.id DESC LIMIT 10");
    }
}

$JSON = json_encode([
    'labels' => $labels,
    'income' => d_fill($keys, $incMap),
    'expense' => d_fill($keys, $expMap),
    'orders' => d_fill($keys, $ordCnt),
    'statusLabels' => array_map(fn($x) => (string)$x['title'], $statuses),
    'statusVals' => array_map(fn($x) => (int)$x['c'], $statuses),
    'xercLabels' => array_map(fn($x) => (string)$x['t'], $xerc),
    'xercVals' => array_map(fn($x) => round((float)$x['v'], 2), $xerc),
    'mLabels' => $mlabels,
    'mIncome' => d_fill($mkeys, $mInc),
    'mExpense' => d_fill($mkeys, $mExp),
    'mSales' => d_fill($mkeys, $mOrd),
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

function kpi(string $label, string $value, string $delta = '', string $cls = ''): void {
    echo '<div class="card kpi"><div class="l">' . axca_h($label) . '</div><div class="v">' . axca_h($value) . '</div>';
    if ($delta !== '') echo '<div class="d ' . axca_h($cls) . '">' . axca_h($delta) . '</div>';
    echo '</div>';
}

axca_layout_start('Dashboard', 'dashboard');
$q = fn(string $r) => 'admin.php?r=' . $r;
?>
<h1>Dashboard</h1>
<div class="sub"><?= axca_h($rangeLabel) ?> · <?= axca_h($from) ?> – <?= axca_h($to) ?> (müqayisə: <?= axca_h($pf) ?> – <?= axca_h($pt) ?>)</div>

<div class="filters">
  <?php foreach (['today' => 'Bu gün', '7d' => '7 gün', 'month' => 'Bu ay', 'lastmonth' => 'Keçən ay', '90d' => '90 gün', 'year' => 'Bu il'] as $k => $lab): ?>
    <a class="chip <?= $rkey === $k ? 'on' : '' ?>" href="<?= axca_h($q($k)) ?>"><?= axca_h($lab) ?></a>
  <?php endforeach; ?>
  <form method="get" action="admin.php">
    <input type="hidden" name="r" value="custom">
    <input type="date" name="from" value="<?= axca_h($from) ?>" aria-label="Başlanğıc tarix">
    <input type="date" name="to" value="<?= axca_h($to) ?>" aria-label="Son tarix">
    <button type="submit">Göstər</button>
  </form>
</div>

<?php if ($cfg['missing']): ?>
  <div class="warn">Bazada bu cədvəllər tapılmadı, ona görə müvafiq hissələr boş göstərilir: <b><?= axca_h(implode(', ', $cfg['missing'])) ?></b>.</div>
<?php endif; ?>

<div class="kpis">
<?php
[$t, $c] = d_delta($ordN, $ordNp);            kpi('Sifarişlər', d_int($ordN), $t, $c);
[$t, $c] = d_delta($ordSum, $ordSump);        kpi('Sifariş məbləği', d_money($ordSum), $t, $c);
if ($cfg['man']) { [$t, $c] = d_delta($manual, $manualP); kpi('Manual satış', d_money($manual), $t, $c); }
[$t, $c] = d_delta($income, $incomeP);        kpi('Daxilolma', d_money($income), $t, $c);
[$t, $c] = d_delta($expense, $expenseP, true); kpi('Xərclər', d_money($expense), $t, $c);
[$t, $c] = d_delta($net, $netP);              kpi('Xalis (daxilolma − xərc)', d_money($net), $t, $c);
if ($cfg['isciOd']) { [$t, $c] = d_delta($payroll, $payrollP, true); kpi('İşçi ödənişləri', d_money($payroll), $t, $c); }
kpi('Açıq borc (hamısı)', d_money($debt), 'sifariş məbləği − ödənilən');
if ($cameToday !== null) kpi('Bu gün işdə', $inNow !== null ? d_int($inNow) . ' / ' . d_int($cameToday) : d_int($cameToday), $inNow !== null ? 'indi işdə / bu gün gələn' : 'bu gün gələn');
if ($stockTotal !== null) kpi('Anbarda say', d_int($stockTotal), 'bütün anbarlar üzrə');
?>
</div>

<div class="grid">
  <div class="card c8"><h3>Daxilolma və xərc</h3><div class="chart"><canvas id="chFlow" role="img" aria-label="Daxilolma və xərc xətti qrafiki"></canvas></div></div>
  <div class="card c4"><h3>Sifariş sayı</h3><div class="chart"><canvas id="chOrders" role="img" aria-label="Sifariş sayı sütun qrafiki"></canvas></div></div>
</div>

<div class="grid">
  <div class="card c6"><h3>Sifarişlər statusa görə (hamısı)</h3>
    <?php if ($statuses): ?><div class="chart tall"><canvas id="chStatus" role="img" aria-label="Statusa görə sifariş sayı"></canvas></div>
    <?php else: ?><div class="empty">Status məlumatı yoxdur.</div><?php endif; ?>
  </div>
  <div class="card c6"><h3>Xərc növləri (seçilmiş dövr)</h3>
    <?php if ($xerc): ?><div class="chart tall"><canvas id="chXerc" role="img" aria-label="Xərc növləri üzrə məbləğ"></canvas></div>
    <?php else: ?><div class="empty">Bu dövrdə xərc yoxdur.</div><?php endif; ?>
  </div>
</div>

<div class="grid">
  <div class="card c12"><h3>Son 12 ay</h3>
    <div class="chart tall"><canvas id="chYear" role="img" aria-label="12 aylıq sifariş məbləği, daxilolma və xərc"></canvas></div>
    <details><summary>Cədvəl görünüşü</summary>
      <div class="scroll"><table>
        <tr><th>Ay</th><th class="n">Sifariş məbləği</th><th class="n">Daxilolma</th><th class="n">Xərc</th></tr>
        <?php foreach ($mkeys as $i => $k): ?>
          <tr><td><?= axca_h($mlabels[$i]) ?></td>
              <td class="n"><?= axca_h(d_money((float)($mOrd[$k] ?? 0))) ?></td>
              <td class="n"><?= axca_h(d_money((float)($mInc[$k] ?? 0))) ?></td>
              <td class="n"><?= axca_h(d_money((float)($mExp[$k] ?? 0))) ?></td></tr>
        <?php endforeach; ?>
      </table></div>
    </details>
  </div>
</div>

<div class="grid">
  <div class="card c8"><h3>Son sifarişlər</h3>
    <?php if ($recent): ?>
    <div class="scroll"><table>
      <tr><th>№</th><th>Tarix</th><th>Ünvan</th><th>Telefon</th><th>Status</th><th class="n">Məbləğ</th></tr>
      <?php foreach ($recent as $o):
          $bg = (string)($o['st_bg'] ?? ''); $okbg = preg_match('/^#[0-9a-fA-F]{6}$/', $bg) === 1;
          $stTxt = (string)($o['st_title'] ?: ($o['status_slug'] ?? '')); ?>
        <tr>
          <td><a href="sifaris_bax.php?id=<?= (int)$o['id'] ?>"><?= axca_h($o['id']) ?></a></td>
          <td><?= axca_h($o['tarix']) ?></td>
          <td><?= axca_h($o['unvan']) ?></td>
          <td><?= axca_h($o['telefon']) ?></td>
          <td><?php if ($stTxt !== ''): ?><span class="pill" style="<?= $okbg ? 'background:' . axca_h($bg) . ';color:' . axca_h(d_contrast($bg)) : 'background:var(--border);color:var(--text)' ?>"><?= axca_h($stTxt) ?></span><?php endif; ?></td>
          <td class="n"><?= axca_h(d_money((float)$o['amt'])) ?></td>
        </tr>
      <?php endforeach; ?>
    </table></div>
    <?php else: ?><div class="empty">Sifariş tapılmadı.</div><?php endif; ?>
  </div>
  <div class="card c4"><h3>Ən böyük borclar</h3>
    <?php if ($debtors): ?>
    <div class="scroll"><table>
      <tr><th>№</th><th>Ünvan</th><th class="n">Qalıq</th></tr>
      <?php foreach ($debtors as $o): ?>
        <tr><td><a href="sifaris_bax.php?id=<?= (int)$o['id'] ?>"><?= axca_h($o['id']) ?></a></td><td><?= axca_h($o['unvan']) ?></td><td class="n"><?= axca_h(d_money((float)$o['borc'])) ?></td></tr>
      <?php endforeach; ?>
    </table></div>
    <?php else: ?><div class="empty">Açıq borc yoxdur.</div><?php endif; ?>
  </div>
</div>

<?php
/* ---------- İş masaları + çatdırılma (sürücü) masası ---------- */
$dkSt = []; $dkCnt = [];
if (tk_ensure($conn)) {
    $dkSt = st_all($conn, true);
    foreach (d_rows($conn, "SELECT stansiya_id, SUM(status IN ('aktiv','icrada')) AS a, SUM(status='gozleyir') AS g FROM sifaris_tapshiriq WHERE stansiya_id>0 AND status<>'bitdi' GROUP BY stansiya_id") as $r) $dkCnt[(int)$r['stansiya_id']] = [(int)$r['a'], (int)$r['g']];
}
$dkUsers = tk_users($conn);
$srcLb = ['manual' => 'admin təyin etdi', 'daimi' => 'daimi usta', 'auto' => 'bu gün işdədir', 'test' => 'test rejimi'];
sc_ensure($conn);
$dkReady = (int)(d_one($conn, "SELECT COUNT(*) AS n FROM sifaris_tapshiriq WHERE nov LIKE '%catdirilma%' AND status IN ('aktiv','icrada')")['n'] ?? 0);
$dkRoad = (int)(d_one($conn, "SELECT COUNT(*) AS n FROM catdirilma_setir WHERE status='yolda'")['n'] ?? 0);
$dkToday = (int)(d_one($conn, "SELECT COUNT(*) AS n FROM catdirilma_setir WHERE status='catdi' AND DATE(bitme_vaxti)=CURDATE()")['n'] ?? 0);
$dkBal = sc_balances($conn); $dkOwe = 0; foreach ($dkBal as $b) if (($b['bal'] ?? 0) > 0) $dkOwe += $b['bal'];
?>
<div class="section-t">İş masaları</div>
<div class="card-grid">
<?php foreach ($dkSt as $sid2 => $st): $cur = st_current($conn, (int)$sid2); [$na, $ng] = $dkCnt[(int)$sid2] ?? [0, 0]; ?>
  <a class="d-card" href="stansiyalar.php">
    <div class="icon-box bg-blue-light"><i class="bi bi-display"></i></div>
    <div><h5><?= axca_h($st['ad']) ?></h5>
      <p><?= $cur['uid'] > 0 ? '<b>' . axca_h($dkUsers[$cur['uid']]['login'] ?? '?') . '</b> · ' . axca_h($srcLb[$cur['src']] ?? '') : 'Masada usta yoxdur' ?><br>Aktiv: <b><?= $na ?></b> · Gözləyən: <b><?= $ng ?></b></p></div>
  </a>
<?php endforeach; ?>
  <a class="d-card" href="catdirilma.php">
    <div class="icon-box bg-green-light"><i class="bi bi-box-seam"></i></div>
    <div><h5>Çatdırılma masası</h5><p>Hazır: <b><?= $dkReady ?></b> · Yolda: <b><?= $dkRoad ?></b> · Bu gün çatdırıldı: <b><?= $dkToday ?></b></p></div>
  </a>
  <a class="d-card" href="surucular.php">
    <div class="icon-box bg-orange-light"><i class="bi bi-truck"></i></div>
    <div><h5>Sürücü masası</h5><p>Sürücülərin bizə borcu: <b><?= axca_h(d_money($dkOwe)) ?></b><br>Hesab kitabı, mallar, təhvil</p></div>
  </a>
  <a class="d-card" href="is_saatlari.php">
    <div class="icon-box bg-purple-light"><i class="bi bi-stopwatch"></i></div>
    <div><h5>İş saatları</h5><p>Usta və masa üzrə iş vaxtı statistikası.</p></div>
  </a>
</div>

<div class="section-t">Sürətli keçid</div>
<div class="card-grid">
<?php
$quick = [
  ['sifarisler.php', 'bg-blue-light',   'bi-cart',        'Sifarişlər',    'Bütün sifarişləri idarə et, yenilərini əlavə et.'],
  [null, 'bg-green-light',  'bi-eye',         'Sifariş İzlə',  'Müştərilər üçün sifarişin hazırkı vəziyyəti.'],
  [null, 'bg-purple-light', 'bi-speedometer2','Baş Usta',      'İstehsalat prosesinə ümumi nəzarət.'],
  [null, 'bg-orange-light', 'bi-palette',     'Boya Paneli',   'Metal, MDF və Taxta boya işlərinin idarəsi.'],
  [null, 'bg-slate-light',  'bi-cash-stack',  'İşçi Maaş',     'Günlük və aylıq maaş hesablamaları.'],
  [null, 'bg-red-light',    'bi-graph-up',    'Ümumi Hesabat', 'Şirkətin ümumi gəlir və istehsal statistikası.'],
];
foreach ($quick as [$href, $bgc, $ic, $ttl, $desc]):
    $tag = $href ? 'a' : 'div'; ?>
  <<?= $tag ?> class="d-card <?= $href ? '' : 'off' ?>"<?= $href ? ' href="' . axca_h($href) . '"' : '' ?>>
    <?php if (!$href): ?><span class="badge">tezliklə</span><?php endif; ?>
    <div class="icon-box <?= axca_h($bgc) ?>"><i class="bi <?= axca_h($ic) ?>"></i></div>
    <div><h5><?= axca_h($ttl) ?></h5><p><?= axca_h($desc) ?></p></div>
  </<?= $tag ?>>
<?php endforeach; ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js"></script>
<script>
(function(){
  const D = <?= $JSON ?>;
  if (typeof Chart === 'undefined') return;
  const css = getComputedStyle(document.documentElement);
  const v = n => css.getPropertyValue(n).trim();
  const C = {inc: v('--s1'), exp: v('--s2'), ord: v('--s3'), sales: v('--s7')};
  Chart.defaults.color = v('--text2');
  Chart.defaults.borderColor = v('--grid');
  Chart.defaults.font.family = getComputedStyle(document.body).fontFamily;
  const fmtMoney = n => new Intl.NumberFormat('az-AZ', {minimumFractionDigits: 2, maximumFractionDigits: 2}).format(n) + ' ₼';
  const moneyTip = {callbacks: {label: c => ' ' + c.dataset.label + ': ' + fmtMoney(c.parsed.y ?? c.parsed.x)}};
  const common = {responsive: true, maintainAspectRatio: false, interaction: {mode: 'index', intersect: false}};
  const yMoney = {beginAtZero: true, ticks: {callback: x => new Intl.NumberFormat('az-AZ', {notation: 'compact'}).format(x)}, grid: {color: v('--grid')}};
  const few = D.labels.length <= 31;

  const line = (id, labels, sets) => { const el = document.getElementById(id); if (!el) return;
    new Chart(el, {type: 'line', data: {labels, datasets: sets.map(s => ({label: s[0], data: s[1], borderColor: s[2], backgroundColor: s[2], borderWidth: 2, tension: .25, pointRadius: few ? 3 : 0, pointHoverRadius: 5, pointBackgroundColor: s[2], fill: false}))},
      options: {...common, plugins: {legend: {display: sets.length > 1, position: 'bottom'}, tooltip: moneyTip}, scales: {y: yMoney, x: {grid: {display: false}}}}}); };

  line('chFlow', D.labels, [['Daxilolma', D.income, C.inc], ['Xərc', D.expense, C.exp]]);
  line('chYear', D.mLabels, [['Sifariş məbləği', D.mSales, C.sales], ['Daxilolma', D.mIncome, C.inc], ['Xərc', D.mExpense, C.exp]]);

  const o = document.getElementById('chOrders');
  if (o) new Chart(o, {type: 'bar', data: {labels: D.labels, datasets: [{label: 'Sifariş sayı', data: D.orders, backgroundColor: C.ord, borderRadius: 4, maxBarThickness: 28}]},
    options: {...common, plugins: {legend: {display: false}}, scales: {y: {beginAtZero: true, ticks: {precision: 0}}, x: {grid: {display: false}}}}});

  const hbar = (id, labels, vals, color, money) => { const el = document.getElementById(id); if (!el) return;
    new Chart(el, {type: 'bar', data: {labels, datasets: [{label: money ? 'Məbləğ' : 'Sifariş sayı', data: vals, backgroundColor: color, borderRadius: 4, maxBarThickness: 22}]},
      options: {...common, indexAxis: 'y', interaction: {mode: 'nearest', intersect: true},
        plugins: {legend: {display: false}, tooltip: {callbacks: {label: c => ' ' + (money ? fmtMoney(c.parsed.x) : c.parsed.x + ' sifariş')}}},
        scales: {x: {beginAtZero: true, ticks: money ? {callback: x => new Intl.NumberFormat('az-AZ', {notation: 'compact'}).format(x)} : {precision: 0}}, y: {grid: {display: false}}}}}); };
  hbar('chStatus', D.statusLabels, D.statusVals, C.inc, false);
  hbar('chXerc', D.xercLabels, D.xercVals, C.exp, true);
})();
</script>
<?php axca_layout_end();
