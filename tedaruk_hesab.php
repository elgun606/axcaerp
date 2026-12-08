<?php
/** tedaruk_hesab.php - Tədarükçü / mağaza / sex haqq hesabı: kənar işlər üzrə borc, ödənişlər, düzəlişlər. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/tedaruk_hesab_lib.php';
th_ensure($conn);
$uid = (int)($_SESSION['user_id'] ?? 0); $by = (string)(d_one($conn, "SELECT login FROM users WHERE id=$uid")['login'] ?? 'user');
$flash = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $flash = [false, 'Sessiya yenilənib, yenidən cəhd edin.'];
    else {
        $act = (string)($_POST['act'] ?? '');
        $sid = (int)($_POST['sid'] ?? 0);
        $m = (float)str_replace(',', '.', (string)($_POST['mebleg'] ?? 0));
        if ($act === 'yeni') {
            $ad = trim((string)($_POST['ad'] ?? ''));
            if ($ad === '') $flash = [false, 'Ad yazın.'];
            else { $sid = th_supplier_id($conn, $ad); $flash = [true, "«$ad» əlavə olundu."]; header('Location: tedaruk_hesab.php?id=' . $sid); exit; }
        }
        elseif ($act === 'odenis') { $flash = th_pay($conn, $sid, round($m, 2), trim((string)($_POST['qeyd'] ?? '')), $by) ? [true, 'Ödəniş qeyd olundu.'] : [false, 'Məbləğ müsbət olmalıdır.']; }
        elseif ($act === 'duzelis') { $flash = th_adjust($conn, $sid, round($m, 2), trim((string)($_POST['qeyd'] ?? 'Düzəliş')), $by) ? [true, 'Düzəliş yazıldı.'] : [false, 'Məbləğ 0 ola bilməz.']; }
    }
}
$synced = th_sync($conn);
$bal = th_balances($conn);
$id = (int)($_GET['id'] ?? 0);
$cur = $id && isset($bal[$id]) ? $bal[$id] : null;
axca_layout_start('Tədarükçü haqq hesabı', 'tedaruk');
$f = fn(float $v) => number_format($v, 2, '.', ' ');
?>
<h1>Tədarükçü haqq hesabı</h1>
<?php if ($flash): ?><div class="card" style="border-left:4px solid <?= $flash[0] ? '#16a34a' : '#dc2626' ?>;margin-bottom:12px"><?= axca_h($flash[1]) ?></div><?php endif; ?>
<?php if ($synced): ?><div class="muted" style="margin-bottom:8px"><?= $synced ?> yeni qəbul olunmuş kənar iş hesaba yazıldı.</div><?php endif; ?>

<?php if (!$cur): ?>
<div class="card" style="padding:0;margin-bottom:12px"><div class="scroll"><table class="rt"><thead><tr><th>Tədarükçü / mağaza / sex</th><th class="n">Qəbul olunmuş iş</th><th class="n">Ödənilən</th><th class="n">Qalıq (biz borcluyuq)</th><th class="n">Yolda / razılaşdırılmış</th><th></th></tr></thead><tbody>
<?php foreach ($bal as $b): ?>
<tr><td><b><?= axca_h($b['ad']) ?></b></td><td class="n"><?= $f($b['is']) ?></td><td class="n"><?= $f($b['odenen']) ?></td><td class="n"><b class="<?= $b['qal'] > 0.005 ? 'msg-err' : 'muted' ?>"><?= $b['qal'] > 0.005 ? $f($b['qal']) : '0.00' ?></b></td><td class="n muted"><?= $b['pend'] > 0 ? $f($b['pend']) : '—' ?></td><td><a class="btn ghost" href="?id=<?= (int)$b['id'] ?>">Aç</a></td></tr>
<?php endforeach; if (!$bal): ?><tr><td colspan="6" class="muted" style="padding:12px">Hələ tədarükçü yoxdur.</td></tr><?php endif; ?>
</tbody></table></div></div>
<form method="post" class="card" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap">
  <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="yeni">
  <label>Yeni tədarükçü / mağaza / sex<br><input class="inp" name="ad" required></label><button class="btn">Əlavə et</button>
</form>
<?php else: ?>
<p><a href="tedaruk_hesab.php">← Siyahıya qayıt</a></p>
<div class="card" style="margin-bottom:12px">
  <h2 style="margin:0 0 8px"><?= axca_h($cur['ad']) ?></h2>
  <div style="display:flex;gap:18px;flex-wrap:wrap">
    <div><div class="muted">Qəbul olunmuş iş</div><b><?= $f($cur['is']) ?> AZN</b></div>
    <div><div class="muted">Ödənilən</div><b><?= $f($cur['odenen']) ?> AZN</b></div>
    <div><div class="muted">Qalıq (biz borcluyuq)</div><b class="<?= $cur['qal'] > 0.005 ? 'msg-err' : '' ?>"><?= $f($cur['qal']) ?> AZN</b></div>
    <div><div class="muted">Yolda / razılaşdırılmış</div><b><?= $f($cur['pend']) ?> AZN</b></div>
  </div>
</div>
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:12px;margin-bottom:12px">
  <form method="post" class="card"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="odenis"><input type="hidden" name="sid" value="<?= (int)$cur['id'] ?>">
    <b>Ödəniş et</b><br><input class="inp" name="mebleg" placeholder="Məbləğ, AZN" required style="margin:6px 0"><br><input class="inp" name="qeyd" placeholder="Qeyd (istəyə görə)"><br><button class="btn" style="margin-top:8px">Ödənişi yaz</button></form>
  <form method="post" class="card"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="duzelis"><input type="hidden" name="sid" value="<?= (int)$cur['id'] ?>">
    <b>Düzəliş</b> <span class="muted" style="font-size:12px">(müsbət = biz borclanırıq, mənfi = azalırıq)</span><br><input class="inp" name="mebleg" placeholder="Məs. 50 və ya -20" required style="margin:6px 0"><br><input class="inp" name="qeyd" placeholder="Səbəb" required><br><button class="btn ghost" style="margin-top:8px">Düzəlişi yaz</button></form>
</div>
<?php
$hr = d_rows($conn, 'SELECT tarix, nov, mebleg, qeyd, created_by FROM tedaruk_hesab WHERE tedarukcu_id=' . (int)$cur['id'] . ' ORDER BY tarix DESC, id DESC LIMIT 300');
?>
<div class="card" style="padding:0"><div class="scroll"><table class="rt"><thead><tr><th>Tarix</th><th>Növ</th><th>Qeyd</th><th class="n">Məbləğ</th><th>Kim</th></tr></thead><tbody>
<?php $nov = ['is' => 'Qəbul olunmuş iş', 'odenis' => 'Ödəniş', 'duzelis' => 'Düzəliş'];
foreach ($hr as $h): ?>
<tr><td><?= axca_h(substr((string)$h['tarix'], 0, 16)) ?></td><td><?= axca_h($nov[$h['nov']] ?? $h['nov']) ?></td><td><?= axca_h((string)$h['qeyd']) ?></td><td class="n"><?= ((float)$h['mebleg'] < 0 ? '−' : '+') . $f(abs((float)$h['mebleg'])) ?></td><td><?= axca_h((string)$h['created_by']) ?></td></tr>
<?php endforeach; if (!$hr): ?><tr><td colspan="5" class="muted" style="padding:12px">Hərəkət yoxdur.</td></tr><?php endif; ?>
</tbody></table></div></div>
<?php endif; ?>
<?php axca_layout_end(); ?>
