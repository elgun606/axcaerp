<?php
/** surucu_haqq.php - Sürücü haqq hesabatı: ay üzrə bütün sürücülər (çatdırılma sayı, hesablanan haqq, ödənilən, qalıq) + çatdırılmaların siyahısı. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/surucu_lib.php';
sc_ensure($conn);
$ym = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['ay'] ?? '')) ? (string)$_GET['ay'] : date('Y-m');
$a = $ym . '-01'; $b = date('Y-m-t', strtotime($a)); $T = sc_types();
$prev = date('Y-m', strtotime($a . ' -1 month')); $next = date('Y-m', strtotime($a . ' +1 month'));
$aylar = ['01' => 'Yanvar', '02' => 'Fevral', '03' => 'Mart', '04' => 'Aprel', '05' => 'May', '06' => 'İyun', '07' => 'İyul', '08' => 'Avqust', '09' => 'Sentyabr', '10' => 'Oktyabr', '11' => 'Noyabr', '12' => 'Dekabr'];
$n = fn(float $v): string => abs($v) < 0.005 ? '<span class="muted">·</span>' : number_format($v, 2, '.', ' ');
$drivers = sc_drivers($conn);

/* ay üzrə hərəkətlər və ay sonu qalıq */
$mon = []; $end = [];
foreach (d_rows($conn, "SELECT surucu_id, nov, SUM(mebleg) m FROM surucu_hesab WHERE silindi=0 AND tarix BETWEEN '$a 00:00:00' AND '$b 23:59:59' GROUP BY surucu_id, nov") as $r) $mon[(int)$r['surucu_id']][(string)$r['nov']] = (float)$r['m'];
foreach (d_rows($conn, "SELECT surucu_id, nov, SUM(mebleg) m FROM surucu_hesab WHERE silindi=0 AND tarix <= '$b 23:59:59' GROUP BY surucu_id, nov") as $r) $end[(int)$r['surucu_id']] = ($end[(int)$r['surucu_id']] ?? 0) + ($T[(string)$r['nov']][1] ?? 1) * (float)$r['m'];
/* çatdırılmalar */
$del = []; $cnt = [];
$hasOrd = d_table($conn, 'sifarisler'); $codeC = $hasOrd && d_col($conn, 'sifarisler', 'sifaris_id') ? 's.sifaris_id' : "CAST(l.sifaris_id AS CHAR)"; $nameC = $hasOrd && d_col($conn, 'sifarisler', 'musteri_adi') ? 's.musteri_adi' : "''";
foreach (d_rows($conn, "SELECT l.id, l.surucu_id, l.bitme_vaxti, l.yigilan, l.haqq, $codeC AS kod, $nameC AS ad FROM catdirilma_setir l" . ($hasOrd ? ' LEFT JOIN sifarisler s ON s.id=l.sifaris_id' : '') . " WHERE l.status='catdi' AND l.bitme_vaxti BETWEEN '$a 00:00:00' AND '$b 23:59:59' ORDER BY l.bitme_vaxti") as $r) { $del[(int)$r['surucu_id']][] = $r; $cnt[(int)$r['surucu_id']] = ($cnt[(int)$r['surucu_id']] ?? 0) + 1; }

$rows = []; $tot = ['say' => 0, 'haqq' => 0.0, 'bonus' => 0.0, 'xerc' => 0.0, 'cerime' => 0.0, 'odenis' => 0.0, 'avans' => 0.0, 'topla' => 0.0];
foreach ($drivers as $id => $d) {
    $m = $mon[$id] ?? []; $say = $cnt[$id] ?? 0;
    if (!$say && !$m && !(int)$d['aktiv']) continue;
    $r = ['id' => $id, 'ad' => $d['ad'], 'aktiv' => (int)$d['aktiv'], 'say' => $say, 'haqq' => $m['haqq'] ?? 0.0, 'bonus' => $m['bonus'] ?? 0.0, 'xerc' => $m['xerc'] ?? 0.0, 'cerime' => $m['cerime'] ?? 0.0,
        'odenis' => $m['odenis'] ?? 0.0, 'avans' => $m['avans'] ?? 0.0, 'topla' => $m['topladi'] ?? 0.0, 'end' => $end[$id] ?? 0.0];
    $r['hes'] = $r['haqq'] + $r['bonus'] + $r['xerc']; $rows[] = $r; foreach ($tot as $k => $_) $tot[$k] += $r[$k];
}
$tot['hes'] = $tot['haqq'] + $tot['bonus'] + $tot['xerc'];
axca_layout_start('Sürücü haqqı', 'surucu');
?>
<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap"><a class="btn ghost" href="?ay=<?= $prev ?>">←</a><h1 style="margin:0">Sürücü haqq hesabatı · <?= axca_h(($aylar[substr($ym, 5, 2)] ?? '') . ' ' . substr($ym, 0, 4)) ?></h1><a class="btn ghost" href="?ay=<?= $next ?>">→</a>
  <form method="get" style="margin:0"><input class="inp" type="month" name="ay" value="<?= axca_h($ym) ?>" onchange="this.form.submit()"></form>
  <a class="btn ghost" href="surucular.php"><i class="bi bi-people"></i> Sürücülər</a><a class="btn ghost" href="catdirilma.php"><i class="bi bi-box-seam"></i> Çatdırılma masası</a></div>
<div class="muted" style="font-size:13px;margin:6px 0 12px"><b>Hesablanan haqq</b> = çatdırılma haqqı + bonus + qaytarılan iş xərci. <b>Ödənilən</b> = «Maaşını / pulunu ödədim» + avans/borc. <b>Qalıq</b> = hesab kitabının ay sonuna son vəziyyəti (sürücü hesabındakı ümumi qalıqla eynidir).</div>
<div class="card" style="padding:0;margin-bottom:14px"><div class="scroll"><table class="rt"><thead><tr><th>Sürücü</th><th class="n">Çatdırılma</th><th class="n">Çatdırılma haqqı</th><th class="n">Bonus</th><th class="n">İş xərci</th><th class="n">Hesablanan</th><th class="n">Cərimə</th><th class="n">Ödənilən</th><th class="n">Avans/borc</th><th class="n">Yığdığı pul</th><th>Ay sonu qalıq</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $r): [$tx, $cl] = sc_bal_text((float)$r['end']); ?>
<tr>
  <td data-l="Sürücü"><b><?= axca_h($r['ad']) ?></b><?= $r['aktiv'] ? '' : ' <span class="tag alt">passiv</span>' ?></td>
  <td class="n" data-l="Çatdırılma"><?= $r['say'] ?></td><td class="n" data-l="Haqq"><?= $n($r['haqq']) ?></td><td class="n"><?= $n($r['bonus']) ?></td><td class="n"><?= $n($r['xerc']) ?></td>
  <td class="n" data-l="Hesablanan"><b><?= $n($r['hes']) ?></b></td><td class="n"><?= $n($r['cerime']) ?></td><td class="n"><?= $n($r['odenis']) ?></td><td class="n"><?= $n($r['avans']) ?></td><td class="n"><?= $n($r['topla']) ?></td>
  <td data-l="Qalıq"><b class="<?= $cl === 'bad' ? 'msg-err' : ($cl === 'good' ? 'msg-ok' : 'muted') ?>"><?= axca_h($tx) ?></b></td>
  <td><a class="btn ghost" href="surucu.php?id=<?= (int)$r['id'] ?>&from=<?= $a ?>&to=<?= $b ?>"><i class="bi bi-journal-text"></i> Hesab</a></td>
</tr>
<?php endforeach; if (!$rows): ?><tr><td colspan="12" class="muted" style="padding:16px">Bu ay üçün sürücü hərəkəti yoxdur.</td></tr><?php endif; ?>
</tbody><?php if ($rows): ?><tfoot><tr style="font-weight:800;background:#eef2ff"><td>Cəmi</td><td class="n"><?= (int)$tot['say'] ?></td><td class="n"><?= $n($tot['haqq']) ?></td><td class="n"><?= $n($tot['bonus']) ?></td><td class="n"><?= $n($tot['xerc']) ?></td><td class="n"><?= $n($tot['hes']) ?></td><td class="n"><?= $n($tot['cerime']) ?></td><td class="n"><?= $n($tot['odenis']) ?></td><td class="n"><?= $n($tot['avans']) ?></td><td class="n"><?= $n($tot['topla']) ?></td><td></td><td></td></tr></tfoot><?php endif; ?></table></div></div>

<?php foreach ($rows as $r) { $L = $del[$r['id']] ?? []; if (!$L) continue; ?>
<details class="card" style="margin-bottom:10px"><summary style="cursor:pointer;font-weight:800"><?= axca_h($r['ad']) ?> · <?= count($L) ?> çatdırılma · haqq <?= number_format($r['haqq'], 2, '.', ' ') ?></summary>
<table class="rt" style="margin-top:8px"><thead><tr><th>Tarix</th><th>Sifariş</th><th>Müştəri</th><th class="n">Yığılan pul</th><th class="n">Haqq</th></tr></thead><tbody>
<?php foreach ($L as $x): ?><tr><td><?= axca_h(substr((string)$x['bitme_vaxti'], 0, 16)) ?></td><td><b><?= axca_h((string)$x['kod']) ?></b></td><td><?= axca_h((string)$x['ad']) ?></td><td class="n"><?= $n((float)$x['yigilan']) ?></td><td class="n"><?= $n((float)$x['haqq']) ?></td></tr><?php endforeach; ?>
</tbody></table></details>
<?php } ?>
<?php axca_layout_end(); ?>
