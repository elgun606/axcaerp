<?php
/** muqavile_sablon.php - müqavilə şablonu (yalnız admin). Yeni sifarişlərdə həmin mətn doldurulub müştəriyə göndərilir. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/orders_lib.php';
require_once __DIR__ . '/inc/muqavile_lib.php';
$isAdmin = in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true);
if (!$isAdmin) { http_response_code(403); axca_layout_start('Müqavilə şablonu', 'muqavile'); echo '<div class="card">Bu səhifə yalnız admin üçündür.</div>'; axca_layout_end(); exit; }
$flash = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $flash = [false, 'Sessiya yenilənib.'];
    elseif (($_POST['do'] ?? '') === 'reset') {
        mq_template($conn); $t = mq_default_text(); $st = $conn->prepare('UPDATE muqavile_sablon SET metn=?, updated_at=NOW() WHERE id=1'); $st->bind_param('s', $t); $st->execute(); $st->close(); $flash = [true, 'Standart mətn bərpa olundu.'];
    } else {
        mq_template($conn);
        $sirket = mb_substr(trim((string)($_POST['sirket'] ?? '')), 0, 160); $metn = trim((string)($_POST['metn'] ?? ''));
        if ($sirket === '' || $metn === '') $flash = [false, 'Şirkət adı və mətn boş ola bilməz.'];
        else { $st = $conn->prepare('UPDATE muqavile_sablon SET sirket=?, metn=?, updated_at=NOW() WHERE id=1'); $st->bind_param('ss', $sirket, $metn); $st->execute(); $st->close(); $flash = [true, 'Şablon saxlandı. Yeni yaranan müqavilələrdə istifadə olunacaq (imzalanmışlar dəyişmir).']; }
    }
}
$tp = mq_template($conn);
$sample = d_one($conn, 'SELECT * FROM sifarisler ORDER BY id DESC LIMIT 1');
$prev = $sample ? strtr((string)$tp['metn'], mq_vars($conn, $sample, (string)$tp['sirket'])) : '';
axca_layout_start('Müqavilə şablonu', 'muqavile');
?>
<h1 style="margin:0 0 6px">Müqavilə şablonu</h1>
<div class="muted" style="font-size:14px;margin-bottom:12px">Sifariş qəbul ediləndə bu mətn avtomatik doldurulur və müştəriyə imza üçün göndərilir. Aşağıdakı {…} işarələri sifarişin məlumatı ilə əvəz olunur. Mətni öz şərtlərinizə uyğun dəyişin; zəmanət müddətini və digər şərtləri mütləq yoxlayın.</div>
<?php if ($flash): ?><div class="card" style="margin-bottom:12px"><b class="<?= $flash[0] ? 'msg-ok' : 'msg-err' ?>"><?= axca_h($flash[1]) ?></b></div><?php endif; ?>
<form method="post" class="card" style="max-width:900px">
  <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>">
  <label class="muted">Şirkətin adı (müqavilədə "Podratçı")</label><input class="inp" style="width:100%;margin-bottom:10px" name="sirket" value="<?= axca_h($tp['sirket']) ?>">
  <label class="muted">Müqavilənin mətni</label><textarea class="inp" name="metn" rows="24" style="width:100%;font-family:inherit;line-height:1.5"><?= axca_h($tp['metn']) ?></textarea>
  <div class="muted" style="font-size:13px;margin:8px 0">İşarələr: <?php foreach (mq_placeholders() as $k => $d): ?><code title="<?= axca_h($d) ?>"><?= axca_h($k) ?></code> <?php endforeach; ?></div>
  <div style="display:flex;gap:8px;flex-wrap:wrap"><button class="btn" type="submit"><i class="bi bi-check2"></i> Yadda saxla</button>
  <button class="btn ghost" type="submit" name="do" value="reset" onclick="return confirm('Standart mətn bərpa olunsun? Sizin dəyişikliklər itəcək.')">Standart mətni bərpa et</button></div>
</form>
<?php if ($prev !== ''): ?><section class="card" style="max-width:900px;margin-top:12px"><h3 style="margin-top:0">Nümunə (ən son sifarişin məlumatı ilə)</h3><div style="white-space:pre-wrap;line-height:1.55;font-size:14px"><?= axca_h($prev) ?></div></section><?php endif; ?>
<?php axca_layout_end();
