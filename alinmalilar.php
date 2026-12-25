<?php
/** alinmalilar.php - sifarişlər üçün anbarda çatmayan materiallar (avtomatik), kateqoriya üzrə qruplaşdırılmış; sifariş verildi / mal gəldi. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/anbar_qr_lib.php';
an_q_ensure($conn); $uid = (int)($_SESSION['user_id'] ?? 0);
$msg = $_SESSION['an_flash'] ?? null; unset($_SESSION['an_flash']);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $_SESSION['an_flash'] = [false, 'Sessiya xətası, səhifəni yeniləyin.'];
    else {
        $a = (string)($_POST['act'] ?? '');
        if ($a === 'order') $_SESSION['an_flash'] = an_alis_add($conn, (int)($_POST['mid'] ?? 0), an_q($_POST['q'] ?? 0), trim((string)($_POST['qeyd'] ?? '')), $uid);
        elseif ($a === 'orderall') {
            $n = 0; foreach ((array)($_POST['m'] ?? []) as $mid => $q) if (an_q($q) > 0 && an_alis_add($conn, (int)$mid, an_q($q), 'Qrup üzrə toplu sifariş', $uid)[0]) $n++;
            $_SESSION['an_flash'] = [$n > 0, $n > 0 ? $n . ' material üçün sifariş verildi qeyd olundu.' : 'Miqdar yazılmayıb.'];
        }
        elseif ($a === 'recv') $_SESSION['an_flash'] = (function () use ($conn, $uid) { $id = (int)($_POST['id'] ?? 0); $w = d_one($conn, "SELECT teyinat, sifaris_id FROM anbar_alis WHERE id=$id"); return al_receive($conn, $id, an_q($_POST['q'] ?? 0), (string)($w['teyinat'] ?? 'anbar'), (int)($w['sifaris_id'] ?? 0), $uid); })();
        elseif ($a === 'cancel') $_SESSION['an_flash'] = al_close($conn, (int)($_POST['id'] ?? 0));
    }
    header('Location: alinmalilar.php'); exit;
}

$short = an_shortages($conn); $low = an_lowstock($conn); $mats = an_materials($conn);
$way = d_rows($conn, "SELECT a.*, m.ad FROM anbar_alis a JOIN materiallar m ON m.id=a.material_id WHERE a.status='yolda' ORDER BY a.id DESC LIMIT 100");
$done = d_rows($conn, "SELECT a.*, m.ad FROM anbar_alis a JOIN materiallar m ON m.id=a.material_id WHERE a.status='alindi' ORDER BY a.closed_at DESC LIMIT 10");
$nItems = 0; $total = 0.0; foreach ($short as $g) foreach ($g as $r) { $nItems++; $total += $r['net'] * (float)($r['mat']['vahid_qiymet'] ?? 0); }
axca_layout_start('Alınmalılar', 'anbar'); an_nav('alinmali');
?>
<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><h1 style="margin:0">🛒 Alınmalılar</h1><a class="btn" style="margin-left:auto" href="anbar_alis.php">+ Alış yaz</a></div>
<div class="muted" style="margin-top:4px">Sifariş yazılanda anbarda çatmayan materiallar özü bura düşür, kateqoriya üzrə qruplaşır. Mal gələndə «Gəldi» basın: qalıq artır və gözləyən sifarişlərə avtomatik ayrılır.</div>
<?php if ($msg): ?><div class="warn" style="margin-top:12px;<?= $msg[0] ? 'background:#e8f7ee;color:#116b35;border-color:#9ad3b0' : 'background:#fdecea;color:#7f1d1d;border-color:#f5b5b0' ?>"><?= axca_h($msg[1]) ?></div><?php endif; ?>
<div class="kpis" style="margin-top:12px">
  <div class="card kpi"><div class="l">Alınmalı material növü</div><div class="v" style="color:var(<?= $nItems ? '--bad' : '--good' ?>)"><?= $nItems ?></div></div>
  <div class="card kpi"><div class="l">Təxmini məbləğ</div><div class="v" style="font-size:20px"><?= axca_h(number_format($total, 2, '.', ' ')) ?> ₼</div></div>
  <div class="card kpi"><div class="l">Yolda (sifariş verilib)</div><div class="v"><?= count($way) ?></div></div>
</div>

<?php if (!$short): ?><div class="card" style="margin-top:12px">🎉 Hazırda sifarişlər üçün çatmayan material yoxdur.</div><?php endif; ?>
<?php foreach ($short as $katAd => $items): $sub = 0.0; foreach ($items as $r) $sub += $r['net'] * (float)($r['mat']['vahid_qiymet'] ?? 0); ?>
<section class="card" style="margin-top:12px;padding:0;border-left:4px solid #c0392b">
  <form method="post"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="orderall">
  <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;padding:12px 14px"><h3 style="margin:0"><?= axca_h($katAd) ?> <span class="muted" style="font-weight:400">· <?= count($items) ?> material<?= $sub > 0 ? ' · ~' . axca_h(number_format($sub, 2, '.', ' ')) . ' ₼' : '' ?></span></h3>
    <button class="btn" style="margin-left:auto" type="submit" onclick="return confirm('Bu qrupdakı bütün materiallar üçün sifariş verildi qeyd olunsun?')">🛒 Qrup üzrə hamısı sifariş verildi</button></div>
  <div class="scroll"><table class="rt"><thead><tr><th>Material</th><th class="n">Lazımdır</th><th class="n">Anbarda</th><th class="n">Çatmır</th><th class="n">Yolda</th><th class="n">Alınmalı</th><th>Hansı sifarişlər üçün</th><th>Sifariş miqdarı</th></tr></thead><tbody>
  <?php foreach ($items as $r): $m = $r['mat']; ?>
  <tr><td data-l="Material"><b><?= axca_h($m['ad']) ?></b><?= trim((string)($m['olcu'] ?? '')) !== '' ? '<br><small class="muted">' . axca_h($m['olcu']) . '</small>' : '' ?></td>
    <td class="n" data-l="Lazımdır"><?= an_fmt((float)$r['need']) ?></td><td class="n" data-l="Anbarda"><?= an_fmt((float)$m['stok_say']) ?></td>
    <td class="n" data-l="Çatmır"><b style="color:#991b1b"><?= (int)$r['short'] ?></b></td><td class="n" data-l="Yolda"><?= $r['yolda'] > 0 ? (int)$r['yolda'] : '—' ?></td>
    <td class="n" data-l="Alınmalı"><b><?= (int)$r['net'] ?></b></td>
    <td data-l="Sifarişlər"><?php foreach ($r['orders'] as $o): ?><a href="sifaris_bax.php?id=<?= (int)$o['oid'] ?>" title="<?= axca_h($o['musteri']) ?>"><?= axca_h($o['kod']) ?></a> <small>×<?= (int)$o['short'] ?></small> · <?php endforeach; ?></td>
    <td data-l="Miqdar"><input class="inp" type="number" step="any" min="0" name="m[<?= (int)$m['id'] ?>]" value="<?= an_fmt((float)$r['net']) ?>" style="width:90px"></td></tr>
  <?php endforeach; ?></tbody></table></div></form>
</section>
<?php endforeach; ?>

<?php if ($way): ?><section class="card" style="margin-top:12px;padding:0"><h3 style="margin:14px">🚚 Yolda (sifariş verilib, hələ gəlməyib)</h3><div class="scroll"><table class="rt"><thead><tr><th>Material</th><th class="n">Sifariş</th><th class="n">Gəldi</th><th>Tarix</th><th>Mal gəldi</th><th></th></tr></thead><tbody>
<?php foreach ($way as $w): $rest = round((float)$w['miqdar'] - (float)$w['geldi'], 3); ?><tr><td data-l="Material"><b><?= axca_h($w['ad']) ?></b><?= $w['teyinat'] === 'ust' ? '<br><small>Ustanovka üçün</small>' : '' ?></td><td class="n" data-l="Sifariş"><?= an_fmt((float)$w['miqdar']) ?></td><td class="n" data-l="Gəldi"><?= an_fmt((float)$w['geldi']) ?></td><td data-l="Tarix"><?= axca_h(substr((string)$w['created_at'], 0, 16)) ?></td>
<td data-l="Gəldi"><form method="post" style="display:flex;gap:4px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="recv"><input type="hidden" name="id" value="<?= (int)$w['id'] ?>"><input class="inp" type="number" step="any" name="q" min="0.001" max="<?= an_fmt((float)$rest) ?>" value="<?= an_fmt((float)$rest) ?>" style="width:90px"><button class="btn green" type="submit">📥 Gəldi</button></form></td>
<td><?php if ((float)$w['geldi'] <= 0): ?><form method="post" onsubmit="return confirm('Ləğv edilsin?')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="cancel"><input type="hidden" name="id" value="<?= (int)$w['id'] ?>"><button class="btn ghost" type="submit">Ləğv</button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div></section><?php endif; ?>

<?php if ($low): ?><section class="card" style="margin-top:12px;padding:0"><h3 style="margin:14px">⚠️ Limitə çatanlar <span class="muted" style="font-weight:400;font-size:14px">(sifarişdən asılı olmayaraq, anbar azalıb)</span></h3>
<?php foreach ($low as $katAd => $items): ?><div style="padding:0 14px 4px;font-weight:700"><?= axca_h($katAd) ?></div><div class="scroll"><table class="rt"><thead><tr><th>Material</th><th class="n">Əlçatan</th><th class="n">Limit</th><th class="n">Yolda</th><th>Sifariş verildi</th></tr></thead><tbody>
<?php foreach ($items as $r): $m = $r['mat']; ?><tr><td data-l="Material"><b><?= axca_h($m['ad']) ?></b></td><td class="n" data-l="Əlçatan"><b style="color:#92400e"><?= (int)$r['free'] ?></b></td><td class="n" data-l="Limit"><?= (int)$m['limit_say'] ?></td><td class="n" data-l="Yolda"><?= $r['yolda'] ?: '—' ?></td>
<td data-l="Sifariş"><form method="post" style="display:flex;gap:4px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="order"><input type="hidden" name="mid" value="<?= (int)$m['id'] ?>"><input class="inp" type="number" step="any" name="q" min="0.001" value="<?= an_fmt(max(1, (float)$m['limit_say'] * 2 - (float)$r['free'])) ?>" style="width:90px"><button class="btn ghost" type="submit">🛒 Sifariş verildi</button></form></td></tr><?php endforeach; ?></tbody></table></div><?php endforeach; ?></section><?php endif; ?>

<?php if ($done): ?><section class="card" style="margin-top:12px"><h3 style="margin-top:0">Son gələnlər</h3><?php foreach ($done as $d): ?><div style="padding:3px 0"><?= axca_h($d['ad']) ?> · <b><?= (int)$d['geldi'] ?></b> <small class="muted"><?= axca_h(substr((string)$d['closed_at'], 0, 16)) ?></small></div><?php endforeach; ?></section><?php endif; ?>
<?php axca_layout_end();
