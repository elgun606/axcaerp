<?php
/** is_vereqi.php?id=SIFARIS - çap olunan iş vərəqi (QR kodla: skan edəndə qr.php-də sifarişin kartı açılır). Qiymət göstərilmir. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/orders_lib.php';
require_once __DIR__ . '/inc/isemri_lib.php';
$id = (int)($_GET['id'] ?? 0); $o = d_one($conn, "SELECT * FROM sifarisler WHERE id=$id");
if (!$o) { http_response_code(404); exit('Sifariş tapılmadı'); }
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$tasks = d_rows($conn, "SELECT * FROM sifaris_tapshiriq WHERE sifaris_id=$id ORDER BY son ASC, kateqoriya_id ASC, sira ASC, id ASC");
$users = tk_users($conn); $roles = tk_all_roles($conn); $inf = ie_order_info($conn, $id);
$prod = trim((string)($o['custom_product_name'] ?? '')); if ($prod === '' && d_col($conn, 'sifarisler', 'product_id') && d_table($conn, 'products')) $prod = (string)(d_one($conn, 'SELECT ad FROM products WHERE id=' . (int)$o['product_id'])['ad'] ?? '');
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$qr = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/\\') . '/qr.php?k=S-' . $id;
$sp = []; foreach (['en' => 'En', 'derinlik' => 'Dərinlik', 'hundurluk' => 'Hündürlük'] as $k => $l) if ((float)($o[$k] ?? 0) > 0) $sp[] = $l . ' ' . rtrim(rtrim(number_format((float)$o[$k], 1, '.', ''), '0'), '.') . ' sm';
?><!DOCTYPE html><html lang="az"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>İş vərəqi <?= $h($o['sifaris_id'] ?? $id) ?></title>
<style>*{box-sizing:border-box}body{font-family:Arial,Helvetica,sans-serif;margin:0;padding:18px;color:#111;font-size:14px}.top{display:flex;gap:16px;justify-content:space-between;align-items:flex-start;border-bottom:3px solid #111;padding-bottom:10px}
h1{margin:0;font-size:26px}table{border-collapse:collapse;width:100%;margin-top:12px}th,td{border:1px solid #444;padding:7px 8px;text-align:left;vertical-align:top}th{background:#eee}.box{width:22px;height:22px;border:2px solid #111;display:inline-block}
.imgs img{width:130px;height:130px;object-fit:cover;border:1px solid #888;margin:0 6px 6px 0}.no{margin-top:14px;text-align:right}@media print{.no{display:none}body{padding:0}}</style></head><body>
<div class="no"><button onclick="print()" style="font-size:16px;padding:8px 18px">🖨 Çap et</button></div>
<div class="top"><div><h1>İŞ VƏRƏQİ № <?= $h($o['sifaris_id'] ?? $id) ?><?= (int)($o['prioritet'] ?? 0) === 1 ? ' 🔥 TƏCİLİ' : '' ?></h1>
<div style="margin-top:6px"><b>Məhsul:</b> <?= $h($prod ?: '—') ?><br><b>Müştəri:</b> <?= $h($o['musteri_adi'] ?? '') ?><br><b>Tarix:</b> <?= $h(substr((string)($o['tarix'] ?? ''), 0, 10)) ?><?php $eta = o_eta_public($conn, $o); if ($eta): ?><br><b>Təxmini hazır:</b> <?= $h(o_az_range((string)$eta['from'], (string)$eta['to'])) ?><?php endif; ?></div></div>
<div style="text-align:center"><div id="qr"></div><small>Skan et → sifarişin QR səhifəsi</small></div></div>
<?php if ($sp || trim((string)($o['metal_rengi'] ?? '')) !== '' || trim((string)($o['laminant_rengi'] ?? '')) !== ''): ?><p><b>Ölçülər:</b> <?= $h(implode(', ', $sp) ?: '—') ?><?php if (trim((string)($o['metal_rengi'] ?? '')) !== ''): ?> · <b>Metal rəngi:</b> <?= $h($o['metal_rengi']) ?><?php endif; ?><?php if (trim((string)($o['laminant_rengi'] ?? '')) !== ''): ?> · <b>Laminant rəngi:</b> <?= $h($o['laminant_rengi']) ?><?php endif; ?></p><?php endif; ?>
<?php if (trim((string)($o['aciqlama'] ?? '')) !== ''): ?><p><b>Qeyd:</b> <?= nl2br($h($o['aciqlama'])) ?></p><?php endif; ?>
<?php if ($inf['acc']): ?><p><b>Aksesuar / material:</b><?php foreach ($inf['acc'] as $a): ?><br>• <?= $h($a['ad']) ?><?= $a['miq'] > 0 ? ' × ' . (int)$a['miq'] : '' ?><?= $a['qeyd'] !== '' ? ' (' . $h($a['qeyd']) . ')' : '' ?><?php endforeach; ?></p><?php endif; ?>
<?php if ($inf['istek'] !== ''): ?><p><b>Müştəri istəyi:</b> <?= nl2br($h($inf['istek'])) ?></p><?php endif; ?>
<?php if ($inf['istifade'] !== ''): ?><p><b>İstifadə olunacaq:</b> <?= nl2br($h($inf['istifade'])) ?></p><?php endif; ?>
<table><thead><tr><th style="width:30px">№</th><th>İş əmri</th><th>Kimə</th><th style="width:110px">Başladı</th><th style="width:110px">Bitdi</th><th style="width:60px">✔</th></tr></thead><tbody>
<?php foreach ($tasks as $i => $t): ?><tr><td><?= $i + 1 ?></td><td><b><?= $h($t['ad']) ?></b></td><td><?= $h(tk_target_label($users, $roles, (string)$t['usta_ids'], (string)$t['rollar'], (int)$t['stansiya_id'] > 0 ? st_name($conn, (int)$t['stansiya_id']) : '')) ?></td>
<td><?= $t['baslama'] ? $h(substr((string)$t['baslama'], 5, 11)) : '' ?></td><td><?= $t['bitme'] ? $h(substr((string)$t['bitme'], 5, 11)) : '' ?></td><td><span class="box"><?= $t['status'] === 'bitdi' ? '✔' : '' ?></span></td></tr><?php endforeach; ?>
<?php if (!$tasks): ?><tr><td colspan="6">Bu sifariş üçün iş əmri yoxdur.</td></tr><?php endif; ?></tbody></table>
<?php if ($inf['imgs']): ?><h3>Şəkillər</h3><div class="imgs"><?php foreach (array_slice($inf['imgs'], 0, 8) as $im): ?><img src="uploads/orders/<?= $h(rawurlencode($im)) ?>" alt=""><?php endforeach; ?></div><?php endif; ?>
<p style="margin-top:30px">Problem / qeydlər: ______________________________________________________________</p>
<script src="assets/vendor/qrcode.js"></script><script>try{const q=qrcode(0,'M');q.addData(<?= json_encode($qr) ?>);q.make();document.getElementById('qr').innerHTML=q.createSvgTag({cellSize:3,margin:0,scalable:true});const g=document.querySelector('#qr svg');g.style.width=g.style.height='110px'}catch(e){document.getElementById('qr').textContent='QR yüklənmədi'}</script></body></html>
