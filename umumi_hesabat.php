<?php
/** umumi_hesabat.php - Ümumi gündəlik hesabat (satış, kassa, maaş, xərc, günün və yığılan yekunu). Yalnız admin. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/umumi_lib.php';
if (!in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true)) { http_response_code(403); axca_layout_start('Ümumi hesabat', 'umumi'); echo '<div class="card">Bu səhifə yalnız admin üçündür.</div>'; axca_layout_end(); exit; }
$ym = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['ay'] ?? '')) ? (string)$_GET['ay'] : date('Y-m');
$R = um_report($conn, $ym); $T = $R['T']; $today = date('Y-m-d');
$prev = date('Y-m', strtotime($ym . '-01 -1 month')); $next = date('Y-m', strtotime($ym . '-01 +1 month'));
$aylar = ['01' => 'Yanvar', '02' => 'Fevral', '03' => 'Mart', '04' => 'Aprel', '05' => 'May', '06' => 'İyun', '07' => 'İyul', '08' => 'Avqust', '09' => 'Sentyabr', '10' => 'Oktyabr', '11' => 'Noyabr', '12' => 'Dekabr'];
$gun = ['Bazar', 'B.e.', 'Ç.a.', 'Çərş.', 'C.a.', 'Cümə', 'Şənbə'];
$m = fn(float $v): string => abs($v) < 0.005 ? '<span class="muted">·</span>' : number_format($v, 2, '.', ' ');
$sg = fn(float $v): string => '<b style="color:' . ($v < 0 ? '#dc2626' : '#16803c') . '">' . number_format($v, 2, '.', ' ') . '</b>';
axca_layout_start('Ümumi hesabat', 'umumi');
?>
<style>.kp{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px;margin:12px 0}.kp div{background:#fff;border:1px solid var(--border,#e5e7eb);border-radius:12px;padding:10px 14px}.kp span{display:block;font-size:12px;color:#64748b}.kp b{font-size:20px}
.ut th{position:sticky;top:0;background:#f8fafc;z-index:1;font-size:12px}.ut tr.sun td{background:#f8fafc;color:#94a3b8}.ut tr.td td{background:#fff8e6}.ut tr.fu td{color:#cbd5e1}.ut td.n,.ut th.n{text-align:right;white-space:nowrap}.ut tfoot td{font-weight:800;background:#eef2ff;border-top:2px solid #c7d2fe}</style>
<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap"><a class="btn ghost" href="?ay=<?= $prev ?>">←</a><h1 style="margin:0">Ümumi hesabat · <?= axca_h(($aylar[substr($ym, 5, 2)] ?? '') . ' ' . substr($ym, 0, 4)) ?></h1><a class="btn ghost" href="?ay=<?= $next ?>">→</a>
  <form method="get" style="margin:0"><input class="inp" type="month" name="ay" value="<?= axca_h($ym) ?>" onchange="this.form.submit()"></form></div>
<div class="muted" style="font-size:13px;margin-top:4px">Satış yazılan = sifariş + manual + avto satış. Kassa: sifariş günü satışı bağlayan ödəniş «Satış ödənişi», bağlamayan «Avans»; çatdırılma günü «Satış ödənişi»; digər günlər «Borc ödənişi». Günün yekunu = kassa − plan maaş − digər xərclər.</div>
<div class="kp">
  <div><span>Satış yazılan (<?= (int)$T['satN'] ?>)</span><b><?= number_format($T['sat'], 2, '.', ' ') ?></b></div>
  <div><span>Avans</span><b><?= number_format($T['avans'], 2, '.', ' ') ?></b></div>
  <div><span>Satış ödənişi</span><b><?= number_format($T['satis_od'], 2, '.', ' ') ?></b></div>
  <div><span>Borc ödənişi</span><b><?= number_format($T['borc_od'], 2, '.', ' ') ?></b></div>
  <div><span>Kassa daxil (cəmi)</span><b><?= number_format($T['kassa'], 2, '.', ' ') ?></b></div>
  <div><span>Qalıq borc (<?= axca_h(date('d.m', strtotime($R['end']))) ?> tarixinə)</span><b style="color:#d97706"><?= number_format($T['borc'], 2, '.', ' ') ?></b></div>
  <div><span>Plan maaş</span><b><?= number_format($T['plan'], 2, '.', ' ') ?></b></div>
  <div><span>Faktiki ödənən maaş</span><b><?= number_format($T['fakt'], 2, '.', ' ') ?></b></div>
  <div><span>Digər xərclər</span><b><?= number_format($T['xerc'], 2, '.', ' ') ?></b></div>
  <div style="border-color:#c7d2fe;background:#eef2ff"><span>Ayın yekunu</span><b><?= $T['gun'] < 0 ? '−' : '' ?><?= number_format(abs($T['gun']), 2, '.', ' ') ?></b></div>
</div>
<section class="card" style="padding:0"><div class="scroll" style="max-height:none"><table class="rt ut"><thead><tr><th>Tarix</th><th class="n">Satış yazılan</th><th class="n">Avans</th><th class="n">Satış ödənişi</th><th class="n">Borc ödənişi</th><th class="n">Yığım tamam</th><th class="n">Çatdırılan</th><th class="n">Plan maaş</th><th class="n">Faktiki maaş</th><th class="n">Digər xərclər</th><th class="n">Günün yekunu</th><th class="n">Ümumi yekun</th></tr></thead><tbody>
<?php foreach ($R['days'] as $d => $r): $w = (int)date('w', strtotime($d)); ?>
<tr class="<?= $d === $today ? 'td' : ($r['future'] ? 'fu' : ($w === 0 ? 'sun' : '')) ?>">
  <td><b><?= axca_h(date('d.m', strtotime($d))) ?></b> <span class="muted"><?= $gun[$w] ?></span></td>
  <td class="n"><?= $r['satN'] > 0 ? '<span class="pill" style="background:#64748b">' . (int)$r['satN'] . '</span> ' : '' ?><?= $m($r['sat']) ?></td>
  <td class="n"><?= $m($r['avans']) ?></td><td class="n"><?= $m($r['satis_od']) ?></td><td class="n"><?= $m($r['borc_od']) ?></td>
  <td class="n"><?= $r['yigim'] > 0 ? (int)$r['yigim'] : '<span class="muted">·</span>' ?></td><td class="n"><?= $r['catd'] > 0 ? (int)$r['catd'] : '<span class="muted">·</span>' ?></td>
  <td class="n"><?= $m($r['plan']) ?></td><td class="n"><?= $m($r['fakt']) ?></td><td class="n"><?= $m($r['xerc']) ?></td>
  <td class="n"><?= $r['future'] ? '' : $sg($r['gun']) ?></td><td class="n"><?= $r['future'] ? '' : $sg($r['cem']) ?></td>
</tr>
<?php endforeach; ?>
</tbody><tfoot><tr><td>Cəmi</td><td class="n"><?= number_format($T['sat'], 2, '.', ' ') ?></td><td class="n"><?= number_format($T['avans'], 2, '.', ' ') ?></td><td class="n"><?= number_format($T['satis_od'], 2, '.', ' ') ?></td><td class="n"><?= number_format($T['borc_od'], 2, '.', ' ') ?></td><td class="n"><?= (int)$T['yigim'] ?></td><td class="n"><?= (int)$T['catd'] ?></td><td class="n"><?= number_format($T['plan'], 2, '.', ' ') ?></td><td class="n"><?= number_format($T['fakt'], 2, '.', ' ') ?></td><td class="n"><?= number_format($T['xerc'], 2, '.', ' ') ?></td><td class="n"><?= number_format($T['gun'], 2, '.', ' ') ?></td><td></td></tr></tfoot></table></div></section>
<?php axca_layout_end(); ?>
