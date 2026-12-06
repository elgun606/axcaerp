<?php
/** hesabim.php?t=<token> - müştərinin şəxsi hesabı (giriş tələb etmir, şəxsi link): sifarişlər, səviyyə, ballar, bizimlə mesajlaşma. */
require_once __DIR__ . '/session_init.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/musteri_lib.php';
require_once __DIR__ . '/inc/orders_lib.php';
require_once __DIR__ . '/inc/sikayet_lib.php';
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
header('X-Robots-Tag: noindex, nofollow'); header('Referrer-Policy: no-referrer');
cu_ensure($conn);
$tok = preg_replace('/[^a-f0-9]/', '', (string)($_GET['t'] ?? ($_POST['t'] ?? '')));
$prof = strlen($tok) >= 16 ? d_one($conn, "SELECT * FROM musteri_profil WHERE token='" . $conn->real_escape_string($tok) . "' LIMIT 1") : [];
if (!$prof) { http_response_code(404); echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><body style="font-family:system-ui;text-align:center;margin-top:60px"><h2>Link tapılmadı</h2></body>'; exit; }
$k = (string)$prof['tel9'];
$x = cu_all($conn, $k)[$k] ?? null;
if (!$x) { http_response_code(404); echo 'Məlumat tapılmadı.'; exit; }
if (empty($_SESSION['hs_csrf'])) $_SESSION['hs_csrf'] = bin2hex(random_bytes(16));
$err = ''; $sel = (int)($_GET['s'] ?? ($_POST['sifaris_id'] ?? 0));
$mine = []; foreach ($x['orders'] as $o) $mine[(int)$o['id']] = $o;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'problem') {
    $oid = (int)($_POST['sifaris_id'] ?? 0); $acq = trim((string)($_POST['aciqlama'] ?? ''));
    $rc = (int)(d_one($conn, "SELECT COUNT(*) n FROM sifaris_sikayet WHERE tel9='" . $conn->real_escape_string($k) . "' AND created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)")['n'] ?? 0);
    if (!hash_equals((string)($_SESSION['hs_csrf'] ?? ''), (string)($_POST['csrf'] ?? ''))) $err = 'Səhifəni yeniləyib yenidən göndərin.';
    elseif (!isset($mine[$oid])) $err = 'Sifariş seçin.';
    elseif (!sk_delivered($conn, $oid)) $err = 'Problem yalnız çatdırılmış sifariş üçün bildirilir.';
    elseif (mb_strlen($acq) < 5) $err = 'Problemi qısa təsvir edin.';
    elseif ($rc >= 10) $err = 'Bu gün çox müraciət göndərilib, bizimlə mesajla əlaqə saxlayın.';
    else { sk_add($conn, $oid, $k, (string)($_POST['novu'] ?? 'diger'), $acq, sk_save_images('sekil')); header('Location: hesabim.php?t=' . $tok . '&pok=1#problem'); exit; }
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') !== 'problem') {
    $metn = trim((string)($_POST['metn'] ?? '')); $oid = (int)($_POST['sifaris_id'] ?? 0); if (!isset($mine[$oid])) $oid = 0;
    $recent = (int)(d_one($conn, "SELECT COUNT(*) n FROM musteri_mesaj WHERE tel9='" . $conn->real_escape_string($k) . "' AND kim='musteri' AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)")['n'] ?? 0);
    if (!hash_equals((string)($_SESSION['hs_csrf'] ?? ''), (string)($_POST['csrf'] ?? ''))) $err = 'Səhifəni yeniləyib yenidən göndərin.';
    elseif ($metn === '') $err = 'Mesaj boşdur.';
    elseif ($recent >= 20) $err = 'Çox mesaj göndərildi, bir az sonra yenidən yazın.';
    else { cu_msg_add($conn, $k, 'musteri', $metn, $oid); header('Location: hesabim.php?t=' . $tok . '&ok=1#mesaj'); exit; }
}
sk_ensure($conn);
$myPr = d_rows($conn, "SELECT * FROM sifaris_sikayet WHERE tel9='" . $conn->real_escape_string($k) . "' ORDER BY id DESC LIMIT 20"); $SKS = sk_statuses(); $SKT = sk_types();
$conn->query("UPDATE musteri_mesaj SET oxundu=1 WHERE tel9='" . $conn->real_escape_string($k) . "' AND kim='biz'");
$thread = d_rows($conn, "SELECT * FROM musteri_mesaj WHERE tel9='" . $conn->real_escape_string($k) . "' ORDER BY id ASC LIMIT 200");
$tiers = cu_tiers($conn); $t = $x['seviye']; $nx = cu_next_tier($tiers, $x['say']); $bd = cu_ball_deyer($conn);
$stMap = o_status_map($conn);
$pc = fn($v) => rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.');
?><!DOCTYPE html>
<html lang="az"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Hesabım</title>
<style>*{box-sizing:border-box}body{margin:0;background:#eef2f7;font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;font-size:16px;color:#0f172a}
.w{max-width:680px;margin:0 auto;padding:14px}.c{background:#fff;border:1px solid #dbe3ee;border-radius:14px;padding:16px;margin-bottom:12px}h2{font-size:16px;margin:0 0 10px}
.pill{display:inline-block;border-radius:99px;padding:3px 12px;font-weight:700;font-size:13px;color:#fff}.m{color:#64748b;font-size:13px}
.o{display:flex;gap:10px;justify-content:space-between;align-items:center;padding:10px 0;border-bottom:1px solid #eef2f7;text-decoration:none;color:inherit}.o:last-child{border:0}
textarea,select{width:100%;font:inherit;padding:10px;border:1px solid #cbd5e1;border-radius:10px;margin-bottom:8px}button{font:inherit;font-weight:800;border:0;border-radius:12px;padding:12px 18px;color:#fff;background:#2563eb;cursor:pointer;width:100%}
.b{max-width:85%;padding:8px 12px;border-radius:12px;margin:6px 0;font-size:15px}.me{background:#dbeafe;margin-left:auto}.us{background:#f1f5f9}.ok{background:#e8f7ee;color:#116b35;border-radius:10px;padding:10px;margin-bottom:10px}.er{background:#fdecea;color:#7f1d1d;border-radius:10px;padding:10px;margin-bottom:10px}</style></head><body><div class="w">
<div class="c"><div style="font-size:20px;font-weight:800"><?= $x['ad'] !== '' ? 'Salam, ' . $h($x['ad']) : 'Şəxsi hesabım' ?></div>
  <div style="margin:8px 0"><span class="pill" style="background:<?= $h($t['reng']) ?>"><?= $h($t['ad']) ?></span></div>
  <?php if ((float)$t['endirim'] > 0): ?><div>Sizin endiriminiz: <b><?= $pc($t['endirim']) ?>%</b></div><?php endif; ?>
  <?php if (trim((string)$t['hediyye']) !== ''): ?><div>🎁 <?= $h($t['hediyye']) ?></div><?php endif; ?>
  <div>Ballarınız: <b><?= (int)$x['ballar'] ?></b> <span class="m">(= <?= $h(d_money($x['ballar'] * $bd)) ?> endirim)</span></div>
  <?php if ($nx): ?><div class="m" style="margin-top:6px">"<?= $h($nx['ad']) ?>" səviyyəsinə <?= (int)$nx['min_say'] - (int)$x['say'] ?> sifariş qalıb<?= (float)$nx['endirim'] > 0 ? ' (' . $pc($nx['endirim']) . '% endirim)' : '' ?>.</div><?php endif; ?></div>
<div class="c"><h2>Sifarişlərim (<?= (int)$x['say'] ?>)</h2>
<?php foreach ($x['orders'] as $o): $lf = max(0, (float)$o['tot'] - (float)$o['paid']); $url = o_track_url((int)$o['id'], (string)$o['kod']); ?>
  <a class="o" href="<?= $h($url) ?>"><span><b><?= $h($o['kod']) ?></b> · <?= $h($o['ad'] !== '' ? $o['ad'] : 'Sifariş') ?><br><span class="m"><?= $h(substr((string)$o['tarix'], 0, 10)) ?> · <?= $h(o_status_map($conn)[strtolower((string)$o['st'])]['title'] ?? '') ?></span></span>
  <span style="text-align:right"><?= $o['tot'] > 0 ? $h(d_money((float)$o['tot'])) : '' ?><br><span class="m"><?= $lf > 0.009 ? 'Qalıq: ' . $h(d_money($lf)) : '✓ ödənilib' ?></span></span></a>
<?php endforeach; ?></div>
<?php $delOrders = array_values(array_filter($x['orders'], fn($o) => sk_delivered($conn, (int)$o['id']))); if ($delOrders || $myPr): ?><div class="c" id="problem"><h2>⚠️ Problem / defekt bildir</h2>
<div class="m" style="margin-bottom:8px">Aldığınız məhsulda defekt, zədə və ya çatışmazlıq varsa şəkillə bildirin, tez baxılacaq.</div>
<?php if (!empty($_GET['pok'])): ?><div class="ok">Müraciətiniz qəbul edildi. Cavab bu səhifədə görünəcək.</div><?php endif; ?>
<?php foreach ($myPr as $pr): $ps = $SKS[$pr['status']] ?? ['?', '#64748b']; ?><div style="border:1px solid #e2e8f0;border-radius:10px;padding:8px 12px;margin-bottom:8px;font-size:14px"><span class="pill" style="background:<?= $h($ps[1]) ?>"><?= $h($ps[0]) ?></span> <b><?= $h($mine[(int)$pr['sifaris_id']]['kod'] ?? '') ?></b> · <?= $h($SKT[$pr['novu']] ?? '') ?><br><span class="m"><?= $h(substr((string)$pr['created_at'], 0, 16)) ?></span><?php if (trim((string)$pr['cavab']) !== ''): ?><br>💬 <?= nl2br($h($pr['cavab'])) ?><?php endif; ?></div><?php endforeach; ?>
<form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?= $h($_SESSION['hs_csrf']) ?>"><input type="hidden" name="t" value="<?= $h($tok) ?>"><input type="hidden" name="do" value="problem">
  <select name="sifaris_id" required><option value="">Çatdırılmış sifarişi seçin…</option><?php foreach ($delOrders as $o): ?><option value="<?= (int)$o['id'] ?>" <?= $sel === (int)$o['id'] ? 'selected' : '' ?>><?= $h($o['kod']) ?> · <?= $h($o['ad']) ?></option><?php endforeach; ?></select>
  <select name="novu"><?php foreach ($SKT as $kk => $ll): ?><option value="<?= $kk ?>"><?= $h($ll) ?></option><?php endforeach; ?></select>
  <textarea name="aciqlama" rows="3" maxlength="3000" placeholder="Nə problem var? (hansı hissə, nə vaxt müşahidə etdiniz)" required></textarea>
  <input type="file" name="sekil[]" accept="image/*" multiple style="margin-bottom:8px;width:100%"><div class="m" style="margin-bottom:8px">Maksimum 5 şəkil.</div><button type="submit" style="background:#c0392b">Problemi göndər</button></form></div><?php endif; ?>
<div class="c" id="mesaj"><h2>Bizimlə mesajlaşın</h2>
<?php if (!empty($_GET['ok'])): ?><div class="ok">Mesajınız göndərildi. Tezliklə cavab veriləcək.</div><?php endif; ?><?php if ($err !== ''): ?><div class="er"><?= $h($err) ?></div><?php endif; ?>
<?php foreach ($thread as $m): ?><div class="b <?= $m['kim'] === 'musteri' ? 'me' : 'us' ?>"><?= $m['kim'] === 'ai' ? '<span class="m">🤖 AI köməkçi</span><br>' : '' ?><?php if ((int)$m['sifaris_id'] > 0 && isset($mine[(int)$m['sifaris_id']])): ?><span class="m">📦 <?= $h($mine[(int)$m['sifaris_id']]['kod']) ?></span><br><?php endif; ?><?= nl2br($h($m['metn'])) ?><br><span class="m"><?= $m['kim'] === 'biz' ? 'AXCA · ' : '' ?><?= $h(substr((string)$m['created_at'], 0, 16)) ?></span></div><?php endforeach; ?>
<form method="post" style="margin-top:12px"><input type="hidden" name="csrf" value="<?= $h($_SESSION['hs_csrf']) ?>"><input type="hidden" name="t" value="<?= $h($tok) ?>">
  <select name="sifaris_id"><option value="0">Ümumi sual</option><?php foreach ($x['orders'] as $o): ?><option value="<?= (int)$o['id'] ?>" <?= $sel === (int)$o['id'] ? 'selected' : '' ?>>Sifariş <?= $h($o['kod']) ?></option><?php endforeach; ?></select>
  <textarea name="metn" rows="3" maxlength="2000" placeholder="Sualınızı və ya istəyinizi yazın…" required></textarea><button type="submit">Göndər</button></form></div>
<div class="m" style="text-align:center">Bu şəxsi linki başqası ilə bölüşməyin.</div></div></body></html>
