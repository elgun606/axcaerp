<?php
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/tasks_lib.php';

$ready = tk_ensure($conn);
$users = tk_users($conn);
$stations = st_all($conn);
$today = date('Y-m-d');
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['from'] ?? '')) ? $_GET['from'] : date('Y-m-01');
$to   = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['to'] ?? '')) ? $_GET['to'] : $today;
if ($from > $to) [$from, $to] = [$to, $from];
$fUser = (int)($_GET['user'] ?? 0);
$monday = date('Y-m-d', strtotime('monday this week'));

$rows = [];
if ($ready) {
    $w = "t.baslama IS NOT NULL AND t.baslama >= '" . $conn->real_escape_string($from) . " 00:00:00' AND t.baslama <= '" . $conn->real_escape_string($to) . " 23:59:59' AND t.status IN ('bitdi','icrada')";
    if ($fUser > 0) $w .= " AND t.icraci=$fUser";
    $rows = d_rows($conn, "SELECT t.id, t.ad, t.icraci, t.stansiya_id, t.baslama, t.bitme, t.status, s.sifaris_id AS kod
        FROM sifaris_tapshiriq t LEFT JOIN sifarisler s ON s.id=t.sifaris_id WHERE $w ORDER BY t.baslama ASC LIMIT 5000");
}
$now = time();
$byUser = []; $byStation = []; $totalSec = 0; $cnt = 0;
foreach ($rows as $r) {
    $u = (int)($r['icraci'] ?? 0);
    $b = strtotime((string)$r['baslama']); $e = $r['bitme'] ? strtotime((string)$r['bitme']) : $now;
    $sec = max(0, $e - $b); $totalSec += $sec; $cnt++;
    $label = (int)$r['stansiya_id'] > 0 && isset($stations[(int)$r['stansiya_id']]) ? $stations[(int)$r['stansiya_id']]['ad'] : (string)$r['ad'];
    $day = substr((string)$r['baslama'], 0, 10);
    $item = ['kod' => $r['kod'], 'ad' => $r['ad'], 'b' => substr((string)$r['baslama'], 11, 5), 'e' => $r['bitme'] ? substr((string)$r['bitme'], 11, 5) : 'davam edir', 'sec' => $sec];
    $byUser[$u]['sec'] = ($byUser[$u]['sec'] ?? 0) + $sec; $byUser[$u]['n'] = ($byUser[$u]['n'] ?? 0) + 1;
    $byUser[$u]['days'][$day][$label]['sec'] = ($byUser[$u]['days'][$day][$label]['sec'] ?? 0) + $sec;
    $byUser[$u]['days'][$day][$label]['items'][] = $item;
    $byStation[$label]['sec'] = ($byStation[$label]['sec'] ?? 0) + $sec; $byStation[$label]['n'] = ($byStation[$label]['n'] ?? 0) + 1;
    $byStation[$label]['users'][$u] = true;
}
uasort($byUser, fn($a, $b) => $b['sec'] <=> $a['sec']);
uasort($byStation, fn($a, $b) => $b['sec'] <=> $a['sec']);
$azDay = fn(string $d) => date('d.m.Y', strtotime($d));

axca_layout_start('İş saatları', 'is_saat');
?>
<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap"><h1 style="margin:0">İş saatları</h1><a class="btn ghost" href="stansiyalar.php"><i class="bi bi-display"></i> İş masaları</a></div>
<div class="muted" style="margin:6px 0 12px;font-size:14px">Hər tapşırığın "Başla" və "Bitir" arasındakı vaxtı işçiyə və masaya görə toplanır. İşçi başlama günündə hesablanır.</div>

<form method="get" class="card" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
  <input class="inp" type="date" name="from" value="<?= axca_h($from) ?>"> <span class="muted">–</span> <input class="inp" type="date" name="to" value="<?= axca_h($to) ?>">
  <select class="inp" name="user"><option value="0">Bütün işçilər</option><?php foreach ($users as $u => $x): ?><option value="<?= $u ?>" <?= $fUser === $u ? 'selected' : '' ?>><?= axca_h($x['login']) ?></option><?php endforeach; ?></select>
  <button class="btn" type="submit"><i class="bi bi-funnel"></i> Göstər</button>
  <span style="margin-left:auto;display:flex;gap:6px;flex-wrap:wrap">
    <a class="chip" href="?from=<?= $today ?>&to=<?= $today ?>">Bu gün</a>
    <a class="chip" href="?from=<?= $monday ?>&to=<?= $today ?>">Bu həftə</a>
    <a class="chip" href="?from=<?= date('Y-m-01') ?>&to=<?= $today ?>">Bu ay</a>
  </span>
</form>

<div class="kpis" style="margin-top:12px">
  <div class="card kpi"><div class="l">Cəmi iş vaxtı</div><div class="v"><?= axca_h(st_dur($totalSec)) ?></div></div>
  <div class="card kpi"><div class="l">Tapşırıq sayı</div><div class="v"><?= $cnt ?></div></div>
  <div class="card kpi"><div class="l">İşçi sayı</div><div class="v"><?= count($byUser) ?></div></div>
  <div class="card kpi"><div class="l">Orta tapşırıq</div><div class="v"><?= axca_h($cnt ? st_dur(intdiv($totalSec, $cnt)) : '0') ?></div></div>
</div>

<?php if (!$rows): ?><div class="card">Bu aralıqda başlanmış tapşırıq yoxdur.</div><?php else: ?>

<section class="card">
  <h3>Masa üzrə</h3>
  <div style="overflow-x:auto"><table class="rt" style="width:100%">
    <thead><tr><th>Masa / iş</th><th>Vaxt</th><th>Tapşırıq</th><th>İşçi</th><th>Orta</th></tr></thead><tbody>
    <?php foreach ($byStation as $lb => $x): ?>
      <tr><td data-l="Masa"><b><?= axca_h($lb) ?></b></td><td data-l="Vaxt"><?= axca_h(st_dur($x['sec'])) ?></td><td data-l="Tapşırıq"><?= $x['n'] ?></td><td data-l="İşçi"><?= count($x['users']) ?></td><td data-l="Orta"><?= axca_h(st_dur(intdiv($x['sec'], max(1, $x['n'])))) ?></td></tr>
    <?php endforeach; ?></tbody></table></div>
</section>

<section class="card" style="margin-top:12px">
  <h3>İşçi üzrə</h3>
  <?php foreach ($byUser as $u => $x): ?>
  <details style="border-top:1px solid var(--border);padding:8px 0">
    <summary style="cursor:pointer;display:flex;gap:10px;align-items:center;flex-wrap:wrap">
      <b><?= axca_h($u > 0 ? ($users[$u]['login'] ?? 'İstifadəçi #' . $u) : 'İcraçı yoxdur') ?></b>
      <span class="pill" style="background:#e0efff;color:#1757ac"><?= axca_h(st_dur($x['sec'])) ?></span>
      <span class="muted"><?= $x['n'] ?> tapşırıq · <?= count($x['days']) ?> gün</span>
    </summary>
    <div style="overflow-x:auto;margin-top:8px"><table class="rt" style="width:100%">
      <thead><tr><th>Gün</th><th>Masa / iş</th><th>Vaxt</th><th>Detal</th></tr></thead><tbody>
      <?php krsort($x['days']); foreach ($x['days'] as $day => $labs): $dsec = array_sum(array_column($labs, 'sec')); $first = true; ?>
        <?php foreach ($labs as $lb => $y): ?>
        <tr>
          <td data-l="Gün"><?= $first ? '<b>' . axca_h($azDay($day)) . '</b><br><small class="muted">cəmi ' . axca_h(st_dur($dsec)) . '</small>' : '' ?></td>
          <td data-l="Masa"><?= axca_h($lb) ?></td>
          <td data-l="Vaxt"><b><?= axca_h(st_dur($y['sec'])) ?></b></td>
          <td data-l="Detal"><small class="muted"><?php foreach ($y['items'] as $it): ?><?= axca_h($it['kod'] ?? '') ?> · <?= axca_h($it['ad']) ?> · <?= axca_h($it['b']) ?>–<?= axca_h($it['e']) ?> (<?= axca_h(st_dur($it['sec'])) ?>)<br><?php endforeach; ?></small></td>
        </tr>
        <?php $first = false; endforeach; ?>
      <?php endforeach; ?></tbody></table></div>
  </details>
  <?php endforeach; ?>
</section>
<?php endif; ?>
<?php axca_layout_end();
