<?php
/** musteri_status.php?t=<token> - müştərinin öz sifarişinin gedişatını görməsi (giriş tələb etmir, qiymət/telefon göstərilmir). */
require_once __DIR__ . '/session_init.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/dash_lib.php';
require_once __DIR__ . '/inc/orders_lib.php';
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$tok = preg_replace('/[^a-f0-9]/', '', (string)($_GET['t'] ?? ''));
$o = null;
if (strlen($tok) >= 16 && d_col($conn, 'sifarisler', 'public_token')) $o = d_one($conn, "SELECT * FROM sifarisler WHERE public_token='" . $conn->real_escape_string($tok) . "' LIMIT 1");
if (!$o) { http_response_code(404); echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><body style="font-family:system-ui;text-align:center;margin-top:60px"><h2>Link tapılmadı</h2></body>'; exit; }
$id = (int)$o['id'];
$code = (string)($o['sifaris_id'] ?? $id);
$prod = trim((string)($o['custom_product_name'] ?? ''));
if ($prod === '' && !empty($o['product_id']) && d_table($conn, 'products')) $prod = (string)(d_one($conn, 'SELECT ad FROM products WHERE id=' . (int)$o['product_id'])['ad'] ?? '');
$tasks = d_table($conn, 'sifaris_tapshiriq') ? d_rows($conn, "SELECT ad, status, son FROM sifaris_tapshiriq WHERE sifaris_id=$id ORDER BY son ASC, kateqoriya_id ASC, sira ASC, id ASC") : [];
$done = count(array_filter($tasks, fn($t) => $t['status'] === 'bitdi')); $pct = $tasks ? (int)round($done / count($tasks) * 100) : 0;
$eta = o_eta_public($conn, $o);
$etaTxt = '';
if ($eta) $etaTxt = ($eta['type'] === 'manual' || $eta['from'] === $eta['to']) ? o_az_date($eta['from']) : o_az_range($eta['from'], $eta['to']);
$finished = $tasks && $done === count($tasks);
?><!DOCTYPE html>
<html lang="az"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Sifariş <?= $h($code) ?></title>
<style>*{box-sizing:border-box}body{margin:0;background:#eef2f7;font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;font-size:17px;color:#0f172a}
.w{max-width:560px;margin:0 auto;padding:14px}.c{background:#fff;border:1px solid #dbe3ee;border-radius:14px;padding:16px;margin-bottom:12px}h1{font-size:20px;margin:0 0 4px}
.bar{height:12px;background:#e5eaf1;border-radius:99px;overflow:hidden;margin:10px 0}.bar i{display:block;height:100%;background:#16a34a}
.st{display:flex;gap:10px;align-items:center;padding:8px 0;border-bottom:1px solid #eef2f7}.st:last-child{border:0}.d{width:22px;height:22px;border-radius:50%;flex:none;display:grid;place-items:center;font-size:13px;color:#fff;background:#cbd5e1}
.ok .d{background:#16a34a}.now .d{background:#2563eb}.muted{color:#64748b;font-size:14px}</style></head><body><div class="w">
<div class="c"><h1>Sifariş № <?= $h($code) ?></h1><?php if ($prod !== ''): ?><div><?= $h($prod) ?></div><?php endif; ?>
  <div class="bar"><i style="width:<?= $pct ?>%"></i></div>
  <div><b><?= $finished ? 'Sifarişiniz hazırdır' : ($pct . '% tamamlanıb') ?></b></div>
  <?php if ($etaTxt !== '' && !$finished): ?><div class="muted" style="margin-top:6px">Təxmini hazır olma: <b><?= $h($etaTxt) ?></b><?= !empty($eta['note']) ? '<br>' . $h($eta['note']) : '' ?></div><?php endif; ?></div>
<?php if ($tasks): ?><div class="c"><b>Mərhələlər</b>
  <?php $firstOpen = true; foreach ($tasks as $t): $cl = $t['status'] === 'bitdi' ? 'ok' : ($t['status'] === 'icrada' || ($t['status'] === 'aktiv' && $firstOpen) ? 'now' : ''); if ($t['status'] !== 'bitdi') $firstOpen = false; ?>
    <div class="st <?= $cl ?>"><span class="d"><?= $cl === 'ok' ? '✓' : ($cl === 'now' ? '●' : '') ?></span><span><?= $h($t['ad']) ?><?= $cl === 'now' ? ' <span class="muted">· hazırda</span>' : '' ?></span></div>
  <?php endforeach; ?></div><?php endif; ?>
<div class="muted" style="text-align:center">Səhifə avtomatik yenilənmir, yeniləmək üçün aşağı çəkin.</div></div></body></html>
