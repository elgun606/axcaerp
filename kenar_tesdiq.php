<?php
/** kenar_tesdiq.php?t=<token> - təchizatçı səhifəsi (giriş tələb etmir): qiymət/tarix təsdiqi və "Hazırdır" düyməsi. */
require_once __DIR__ . '/session_init.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/kenar_lib.php';
require_once __DIR__ . '/inc/tasks_lib.php';
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
kn_ensure($conn);
$tok = preg_replace('/[^a-f0-9]/', '', (string)($_GET['t'] ?? ''));
$k = strlen($tok) >= 16 ? d_one($conn, "SELECT * FROM kenar_is WHERE token='" . $conn->real_escape_string($tok) . "' LIMIT 1") : null;
if (!$k) { http_response_code(404); echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><body style="font-family:system-ui;text-align:center;margin-top:60px"><h2 style="color:#b91c1c">Link tapılmadı</h2></body>'; exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $do = (string)($_POST['do'] ?? '');
    if ($do === 'tesdiq' && $k['status'] === 'gonderildi') {
        $q = trim(str_replace(',', '.', (string)($_POST['qiymet'] ?? ''))); kn_confirm($conn, $k, $q !== '' ? (float)$q : null, (string)($_POST['tarix'] ?? ''));
    } elseif ($do === 'hazir') kn_ready($conn, $k, mb_substr((string)$k['tedarukcu'], 0, 80));
    header('Location: kenar_tesdiq.php?t=' . $tok); exit;
}
$T = kn_types()[$k['tip']] ?? ['Kənar iş'];
$det = d_rows($conn, 'SELECT * FROM kenar_is_detal WHERE kenar_id=' . (int)$k['id'] . ' ORDER BY id');
$kod = d_one($conn, 'SELECT ' . (d_col($conn, 'sifarisler', 'sifaris_id') ? 'sifaris_id' : 'id') . ' AS kod FROM sifarisler WHERE id=' . (int)$k['sifaris_id'])['kod'] ?? $k['sifaris_id'];
$stLbl = ['gonderildi' => 'Təsdiq gözləyir', 'tesdiq' => 'Təsdiqləndi, hazırlanır', 'apar' => 'Təsdiqləndi, detallar sizə aparılacaq', 'hazir' => 'Hazırdır (bildirildi)', 'yolda' => 'Sürücü götürdü', 'qebul' => 'Təhvil alındı'][$k['status']] ?? $k['status'];
?><!DOCTYPE html>
<html lang="az"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Sifariş <?= $h($kod) ?></title>
<style>*{box-sizing:border-box}body{margin:0;background:#eef2f7;font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;font-size:17px;color:#0f172a}
.w{max-width:560px;margin:0 auto;padding:14px}.c{background:#fff;border:1px solid #dbe3ee;border-radius:14px;padding:16px;margin-bottom:12px}h1{font-size:20px;margin:0 0 4px}
.pill{display:inline-block;background:#e0efff;color:#1757ac;border-radius:99px;padding:3px 12px;font-weight:700;font-size:14px}
table{width:100%;border-collapse:collapse}td,th{padding:6px 4px;border-bottom:1px solid #e5eaf1;text-align:left;font-size:16px}th{font-size:12px;color:#64748b}
input{width:100%;font:inherit;padding:12px;border:1px solid #cbd5e1;border-radius:10px;margin:4px 0 10px}label{font-size:13px;font-weight:700;color:#475569}
button{width:100%;font:inherit;font-weight:800;border:0;border-radius:12px;padding:15px;color:#fff;background:#2563eb;cursor:pointer}button.g{background:#16a34a;font-size:19px}</style></head><body><div class="w">
<div class="c"><h1><?= $h($T[0]) ?> sifarişi · № <?= $h($kod) ?></h1><span class="pill"><?= $h($stLbl) ?></span>
  <?php if (trim((string)$k['aciqlama']) !== ''): ?><p style="white-space:pre-wrap"><?= $h(trim((string)$k['aciqlama'])) ?></p><?php endif; ?>
  <?php if ($det): ?><table><thead><tr><th>Ölçü (mm)</th><th>Say</th><th>Qeyd</th></tr></thead><tbody><?php foreach ($det as $d): ?><tr><td><?= (int)$d['en'] > 0 || (int)$d['uzunluq'] > 0 ? $h($d['en'] . ' × ' . $d['uzunluq']) : '—' ?></td><td><b><?= (int)$d['miqdar'] ?></b></td><td><?= $h($d['qeyd']) ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?>
  <?php if ($k['qiymet'] !== null || $k['texmini_tarix']): ?><p class="pill" style="background:#e8f7ee;color:#116b35"><?= $k['qiymet'] !== null ? 'Qiymət: ' . number_format((float)$k['qiymet'], 2) . ' ₼' : '' ?><?= $k['texmini_tarix'] ? ' · Hazır olma: ' . $h($k['texmini_tarix']) : '' ?></p><?php endif; ?></div>
<?php if ($k['status'] === 'gonderildi'): ?>
<div class="c"><form method="post"><input type="hidden" name="do" value="tesdiq"><label>Qiymət (₼)</label><input name="qiymet" inputmode="decimal" placeholder="məs. 120"><label>Nə vaxt hazır olacaq</label><input type="date" name="tarix"><button type="submit">Təsdiqlə</button></form></div>
<?php endif; ?>
<?php if (in_array($k['status'], ['gonderildi', 'tesdiq'], true)): ?>
<div class="c"><form method="post" onsubmit="return confirm('Sifariş hazırdır? Bizə bildiriş gedəcək.')"><input type="hidden" name="do" value="hazir"><button class="g" type="submit">✔ Hazırdır</button></form><div style="font-size:13px;color:#64748b;margin-top:8px">İş hazır olanda bu düyməni basın, bizə dərhal xəbər gedəcək və sürücü götürməyə gələcək.</div></div>
<?php elseif (in_array($k['status'], ['hazir', 'yolda', 'qebul'], true)): ?><div class="c" style="text-align:center">✔ Bildiriş göndərildi, sürücü gələcək. Təşəkkürlər!</div>
<?php else: ?><div class="c" style="text-align:center">✔ Təhvil alındı. Təşəkkürlər!</div><?php endif; ?>
</div></body></html>
