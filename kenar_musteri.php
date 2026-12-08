<?php
/** kenar_musteri.php - Kənar iş müştəri hesabı: mağaza / sex müştəriləri, bizim vasitəçilik üzrə borc və ödənişlər. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/kenar_musteri_lib.php';
km_ensure($conn);
$uid = (int)($_SESSION['user_id'] ?? 0); $by = (string)(d_one($conn, "SELECT login FROM users WHERE id=$uid")['login'] ?? 'user');
$key = trim((string)($_GET['k'] ?? $_POST['key'] ?? ''));
$flash = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $flash = [false, 'Sessiya yenilənib, yenidən cəhd edin.'];
    else {
        $act = (string)($_POST['act'] ?? '');
        $num = fn(string $k): float => (float)str_replace(',', '.', trim((string)($_POST[$k] ?? '0')));
        $qeyd = trim((string)($_POST['qeyd'] ?? ''));
        $cur = $key !== '' ? km_customer($conn, $key) : null;
        if ($act === 'qiymet') {
            $kid = (int)($_POST['kenar_id'] ?? 0);
            $flash = km_set_price($conn, $kid, round($num('musteri_qiymet'), 2)) ? [true, 'Müştəri qiyməti yazıldı.'] : [false, 'Qiymət yazıla bilmədi.'];
        }
        elseif (!$cur) $flash = [false, 'Müştəri tapılmadı.'];
        elseif ($act === 'odenis') {
            $m = round($num('mebleg'), 2);
            $flash = km_add($conn, $key, $cur['ad'], 'odenis', $m, $qeyd !== '' ? $qeyd : 'Müştəri ödənişi', $by) ? [true, 'Müştəri ödənişi qeyd olundu.'] : [false, 'Məbləğ müsbət olmalıdır.'];
        }
        elseif ($act === 'vasiteci') {
            $m = round($num('mebleg'), 2);
            $can = $cur['odenile_bilen'];
            if ($m <= 0) $flash = [false, 'Məbləğ müsbət olmalıdır.'];
            elseif ($m > $can + 0.005) $flash = [false, 'Vasitəçiyə ən çox ' . number_format(max(0, $can), 2, '.', ' ') . ' AZN ödənə bilərsiniz (müştəridən tahsil olunandan artıq ödəmək olmaz).'];
            else $flash = km_add($conn, $key, $cur['ad'], 'vasiteci', $m, $qeyd !== '' ? $qeyd : 'Vasitəçiyə ödəniş', $by) ? [true, 'Vasitəçiyə ödəniş qeyd olundu.'] : [false, 'Ödəniş yazıla bilmədi.'];
        }
        elseif ($act === 'duzelis') {
            $m = round($num('mebleg'), 2);
            $flash = km_add($conn, $key, $cur['ad'], 'duzelis', $m, $qeyd !== '' ? $qeyd : 'Düzəliş', $by) ? [true, 'Düzəliş yazıldı.'] : [false, 'Məbləğ 0 ola bilməz.'];
        }
    }
}

$f = fn(float $v) => number_format($v, 2, '.', ' ');
$nov = ['odenis' => 'Müştəri ödənişi', 'vasiteci' => 'Vasitəçiyə ödəniş', 'duzelis' => 'Düzəliş'];
$kn = kn_type_names();
$customers = km_customers($conn);
$cur = $key !== '' ? ($customers[$key] ?? null) : null;

axca_layout_start('Kənar iş hesabı (müştəri)', 'kenar_musteri');
?>
<h1>Kənar iş hesabı (müştərilər)</h1>
<p class="muted" style="margin:-6px 0 12px">Mağaza və sex müştəri kimi qeydiyyatdadır; biz onlara vasitəçi kimi xidmət edirik. Vasitəçi payı müştəridən pul alındıqca ödənilir.</p>
<?php if ($flash): ?><div class="card" style="border-left:4px solid <?= $flash[0] ? '#16a34a' : '#dc2626' ?>;margin-bottom:12px"><?= axca_h($flash[1]) ?></div><?php endif; ?>

<?php if (!$cur): ?>
<div class="card" style="padding:0"><div class="scroll"><table class="rt"><thead><tr>
  <th>Müştəri</th><th class="n">Qəbul olunmuş iş (müştəri qiyməti)</th><th class="n">Tahsil olunub</th><th class="n">Müştərinin borcu</th><th class="n">Vasitəçiyə ödənilə bilən</th><th class="n">Yolda (gözlənilən)</th><th></th>
</tr></thead><tbody>
<?php foreach ($customers as $ck => $c): ?>
<tr>
  <td><b><?= axca_h($c['ad'] !== '' ? $c['ad'] : '— adsız —') ?></b><?php if ($c['tel'] !== ''): ?><div class="muted" style="font-size:12px"><?= axca_h($c['tel']) ?></div><?php endif; ?></td>
  <td class="n"><?= $f($c['is']) ?><?php if ($c['eksik'] > 0): ?><div class="msg-err" style="font-size:12px"><?= (int)$c['eksik'] ?> işin qiyməti yazılmayıb</div><?php endif; ?></td>
  <td class="n"><?= $f($c['odenen']) ?></td>
  <td class="n"><b class="<?= $c['qal'] > 0.005 ? 'msg-err' : 'muted' ?>"><?= $c['qal'] > 0.005 ? $f($c['qal']) : '0.00' ?></b></td>
  <td class="n"><b class="<?= $c['odenile_bilen'] > 0.005 ? '' : 'muted' ?>"><?= $c['odenile_bilen'] > 0.005 ? $f($c['odenile_bilen']) : '0.00' ?></b></td>
  <td class="n muted"><?= ($c['pend_is'] > 0 || $c['pend_vas'] > 0) ? $f($c['pend_is']) . ' / ' . $f($c['pend_vas']) : '—' ?></td>
  <td><a class="btn ghost" href="?k=<?= urlencode($ck) ?>">Aç</a></td>
</tr>
<?php endforeach; if (!$customers): ?><tr><td colspan="7" class="muted" style="padding:12px">Hələ kənar iş yoxdur.</td></tr><?php endif; ?>
</tbody></table></div></div>
<p class="muted" style="font-size:12px">Yolda sütunu: müştəri qiyməti / vasitəçi qiyməti (hələ qəbul olunmayan işlər).</p>

<?php else: ?>
<p><a href="kenar_musteri.php">← Müştərilərə qayıt</a></p>
<div class="card" style="margin-bottom:12px">
  <h2 style="margin:0 0 4px"><?= axca_h($cur['ad'] !== '' ? $cur['ad'] : '— adsız —') ?></h2>
  <?php if ($cur['tel'] !== ''): ?><div class="muted" style="margin-bottom:8px"><?= axca_h($cur['tel']) ?></div><?php endif; ?>
  <div style="display:flex;gap:18px;flex-wrap:wrap">
    <div><div class="muted">Müştərinin borcu</div><b class="<?= $cur['qal'] > 0.005 ? 'msg-err' : '' ?>"><?= $f($cur['qal']) ?> AZN</b></div>
    <div><div class="muted">Tahsil olunub</div><b><?= $f($cur['odenen']) ?> AZN</b></div>
    <div><div class="muted">Vasitəçiyə ödənilə bilən</div><b><?= $f($cur['odenile_bilen']) ?> AZN</b></div>
    <div><div class="muted">Vasitəçiyə ödənilib</div><b><?= $f($cur['vas_odenen']) ?> AZN</b></div>
    <div><div class="muted">Gözlənilən mənfəət</div><b><?= $cur['eksik'] > 0 ? '—' : $f($cur['menf']) . ' AZN' ?></b><?php if ($cur['eksik'] > 0): ?><div class="msg-err" style="font-size:12px">Müştəri qiyməti yazılmamış iş var</div><?php endif; ?></div>
  </div>
  <?php if ($cur['odenile_bilen'] < -0.005): ?><div class="msg-err" style="margin-top:8px">Vasitəçiyə artıq ödənilib: <?= $f(abs($cur['odenile_bilen'])) ?> AZN. Düzəliş və ya müştəri ödənişi ilə yoxlayın.</div><?php endif; ?>
</div>

<div class="card" style="padding:0;margin-bottom:12px"><div class="scroll"><table class="rt"><thead><tr>
  <th>Sifariş</th><th>İş</th><th>Vasitəçi</th><th class="n">Vasitəçi qiyməti</th><th>Müştəri qiyməti</th><th>Vəziyyət</th>
</tr></thead><tbody>
<?php foreach ($cur['items'] as $it): $acc = $it['qebul_at'] !== null; ?>
<tr>
  <td>#<?= (int)$it['sifaris_id'] ?></td>
  <td><?= axca_h($kn[$it['tip']] ?? 'Kənar') ?></td>
  <td><?= axca_h((string)$it['tedarukcu']) ?></td>
  <td class="n"><?= $it['qiymet'] !== null ? $f((float)$it['qiymet']) : '—' ?></td>
  <td>
    <form method="post" style="display:flex;gap:6px;align-items:center">
      <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="qiymet">
      <input type="hidden" name="kenar_id" value="<?= (int)$it['id'] ?>"><input type="hidden" name="key" value="<?= axca_h($key) ?>">
      <input class="inp" name="musteri_qiymet" inputmode="decimal" style="max-width:120px" value="<?= $it['musteri_qiymet'] !== null ? axca_h(number_format((float)$it['musteri_qiymet'], 2, '.', '')) : '' ?>" placeholder="AZN">
      <button class="btn ghost" type="submit">Yaz</button>
    </form>
  </td>
  <td><?= $acc ? '<span class="pill" style="background:#e8f7ee;color:#116b35">Qəbul olundu</span>' : '<span class="muted">Yolda</span>' ?></td>
</tr>
<?php endforeach; if (!$cur['items']): ?><tr><td colspan="6" class="muted" style="padding:12px">Kənar iş yoxdur.</td></tr><?php endif; ?>
</tbody></table></div></div>

<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:12px;margin-bottom:12px">
  <form method="post" class="card"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="odenis"><input type="hidden" name="key" value="<?= axca_h($key) ?>">
    <b>Müştəri ödədi</b><br><input class="inp" name="mebleg" placeholder="Məbləğ, AZN" required style="margin:6px 0"><br><input class="inp" name="qeyd" placeholder="Qeyd (istəyə görə)"><br><button class="btn" style="margin-top:8px">Ödənişi yaz</button></form>
  <form method="post" class="card"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="vasiteci"><input type="hidden" name="key" value="<?= axca_h($key) ?>">
    <b>Vasitəçiyə ödədik</b> <span class="muted" style="font-size:12px">(ən çox: <?= $f(max(0, $cur['odenile_bilen'])) ?>)</span><br><input class="inp" name="mebleg" placeholder="Məbləğ, AZN" required style="margin:6px 0"><br><input class="inp" name="qeyd" placeholder="Vasitəçi / qeyd"><br><button class="btn" style="margin-top:8px">Ödənişi yaz</button></form>
  <form method="post" class="card"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="duzelis"><input type="hidden" name="key" value="<?= axca_h($key) ?>">
    <b>Düzəliş</b> <span class="muted" style="font-size:12px">(müsbət = müştəri borcu artır, mənfi = azalır)</span><br><input class="inp" name="mebleg" placeholder="Məs. 50 və ya -20" required style="margin:6px 0"><br><input class="inp" name="qeyd" placeholder="Səbəb" required><br><button class="btn ghost" style="margin-top:8px">Düzəlişi yaz</button></form>
</div>

<div class="card" style="padding:0"><div class="scroll"><table class="rt"><thead><tr><th>Tarix</th><th>Növ</th><th>Qeyd</th><th class="n">Məbləğ</th><th>Kim</th></tr></thead><tbody>
<?php foreach (km_history($conn, $key) as $h): ?>
<tr><td><?= axca_h(substr((string)$h['tarix'], 0, 16)) ?></td><td><?= axca_h($nov[$h['nov']] ?? $h['nov']) ?></td><td><?= axca_h((string)$h['qeyd']) ?></td><td class="n"><?= $f((float)$h['mebleg']) ?></td><td><?= axca_h((string)$h['created_by']) ?></td></tr>
<?php endforeach; ?>
</tbody></table></div></div>
<?php endif; ?>
<?php axca_layout_end(); ?>
