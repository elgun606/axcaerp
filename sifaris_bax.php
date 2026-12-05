<?php
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/orders_lib.php';

$id = (int)($_GET['id'] ?? 0);
$o = $id > 0 ? d_one($conn, "SELECT s.* FROM sifarisler s WHERE s.id=$id LIMIT 1") : [];
if (!$o) { http_response_code(404); axca_layout_start('Sifariş tapılmadı', 'orders'); echo '<div class="card">Sifariş tapılmadı. <a href="sifarisler.php">Siyahıya qayıt</a></div>'; axca_layout_end(); exit; }

$payOk = d_table($conn, 'satis_odenisleri') && d_col($conn, 'satis_odenisleri', 'satis_type') && d_col($conn, 'satis_odenisleri', 'satis_id');
$payDt = d_pick($conn, 'satis_odenisleri', ['pay_dt', 'tarix', 'created_at']);
$payAm = d_pick($conn, 'satis_odenisleri', ['mebleg', 'amount']);
$payDel = d_col($conn, 'satis_odenisleri', 'deleted_at') ? ' AND deleted_at IS NULL' : '';

/* ---------- ödəniş əlavə et ---------- */
$flash = ''; $flashErr = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'pay') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) {
        $flashErr = 'Sessiya xətası, səhifəni yeniləyin.';
    } elseif (!$payOk || $payDt === '' || $payAm === '') {
        $flashErr = 'Ödəniş cədvəli tapılmadı.';
    } else {
        $amt = o_float($_POST['mebleg'] ?? 0);
        $dt = trim((string)($_POST['pay_dt'] ?? ''));
        $dt = str_replace('T', ' ', $dt);
        if (strlen($dt) === 16) $dt .= ':00';
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $dt)) $dt = date('Y-m-d H:i:s');
        $method = mb_substr(trim((string)($_POST['method'] ?? '')), 0, 40);
        $qeyd = mb_substr(trim((string)($_POST['qeyd'] ?? '')), 0, 255);
        if (abs($amt) < 0.0001) {
            $flashErr = 'Məbləğ 0 ola bilməz.';
        } else {
            if ($amt < 0 && $qeyd === '') $qeyd = 'Düzəliş (geri qaytarma)';
            $cols = ['satis_type', 'satis_id', $payDt, $payAm]; $qs = ['?', '?', '?', '?']; $types = 'siss';
            $amtS = number_format($amt, 2, '.', ''); $bind = ['sifaris', $id, $dt, $amtS];
            if (d_col($conn, 'satis_odenisleri', 'method')) { $cols[] = 'method'; $qs[] = '?'; $types .= 's'; $bind[] = $method; }
            if (d_col($conn, 'satis_odenisleri', 'qeyd'))   { $cols[] = 'qeyd';   $qs[] = '?'; $types .= 's'; $bind[] = $qeyd; }
            $st = $conn->prepare('INSERT INTO satis_odenisleri (`' . implode('`,`', $cols) . '`) VALUES (' . implode(',', $qs) . ')');
            if ($st) {
                $st->bind_param($types, ...$bind);
                if ($st->execute()) { $st->close(); header('Location: sifaris_bax.php?id=' . $id . '&odenis=1'); exit; }
                $flashErr = 'Xəta: ' . $st->error; $st->close();
            } else $flashErr = 'Xəta: ' . $conn->error;
        }
    }
}

/* ---------- məlumatlar ---------- */
$stMap = o_status_map($conn);
$prodName = '';
if (!empty($o['custom_product_name'])) $prodName = (string)$o['custom_product_name'];
elseif (!empty($o['product_id']) && d_table($conn, 'products')) $prodName = (string)(d_one($conn, 'SELECT ad FROM products WHERE id=' . (int)$o['product_id'] . ' LIMIT 1')['ad'] ?? '');

$catNames = [];
$kids = array_filter(array_map('intval', explode(',', (string)($o['kateqoriya_id'] ?? ''))));
if ($kids && d_table($conn, 'kateqoriyalar')) $catNames = array_column(d_rows($conn, 'SELECT ad FROM kateqoriyalar WHERE id IN (' . implode(',', $kids) . ')'), 'ad');

$miqdar = max(1, (int)($o['miqdar'] ?? 1));
$total = (float)($o['qiymet'] ?? 0) * (d_col($conn, 'sifarisler', 'miqdar') ? $miqdar : 1);
$adv = (float)($o['satis'] ?? 0);

$pays = [];
if ($payOk && $payDt !== '' && $payAm !== '') {
    $pays = d_rows($conn, "SELECT `$payDt` AS dt, `$payAm` AS am" . (d_col($conn, 'satis_odenisleri', 'method') ? ', method' : ", '' AS method") . (d_col($conn, 'satis_odenisleri', 'qeyd') ? ', qeyd' : ", '' AS qeyd")
        . " FROM satis_odenisleri WHERE satis_type='sifaris' AND satis_id=$id$payDel ORDER BY `$payDt` ASC");
}
$paidExtra = array_sum(array_map(fn($p) => (float)$p['am'], $pays));
$paid = $adv + $paidExtra;
$left = max(0, $total - $paid);

$imgs = d_table($conn, 'sifaris_sekiller') ? array_column(d_rows($conn, "SELECT sekil FROM sifaris_sekiller WHERE sifaris_id=$id ORDER BY id ASC"), 'sekil') : [];

$bolme = [];
if (d_table($conn, 'sifaris_hesabat_bolmeleri') && d_table($conn, 'hesabat_bolmeleri')) {
    $adCol = d_pick($conn, 'hesabat_bolmeleri', ['ad', 'title', 'name', 'slug']);
    $hasSl = d_col($conn, 'sifaris_hesabat_bolmeleri', 'status_slug');
    if ($adCol !== '') $bolme = d_rows($conn, "SELECT h.`$adCol` AS ad, " . ($hasSl ? 'x.status_slug' : "''") . " AS st
                                               FROM sifaris_hesabat_bolmeleri x JOIN hesabat_bolmeleri h ON h.id = x.bolme_id WHERE x.sifaris_id=$id ORDER BY h.id");
}

$code = (string)($o['sifaris_id'] ?? $id);
$phone = o_phone_intl((string)($o['telefon'] ?? ''));
$trackUrl = o_track_url($id, $code);
$msg = "Salam" . (!empty($o['musteri_adi']) ? ' ' . $o['musteri_adi'] : '') . "!\n\nSifarişiniz qəbul edildi.\nSifariş kodu: $code\n" . ($prodName !== '' ? "Sifariş: $prodName\n" : '')
     . 'Məbləğ: ' . number_format($total, 2, '.', '') . " AZN\n" . ($paid > 0 ? 'Ödənilib: ' . number_format($paid, 2, '.', '') . " AZN\n" : '') . 'Qalıq: ' . number_format($left, 2, '.', '') . " AZN\n\n"
     . "Sifarişinizin gedişatını buradan izləyə bilərsiniz:\n" . $trackUrl;
$wa = $phone !== '' ? 'https://wa.me/' . $phone . '?text=' . rawurlencode($msg) : '';
$sms = $phone !== '' ? 'sms:+' . $phone . '?&body=' . rawurlencode($msg) : '';

$specs = [];
foreach (['en' => 'En', 'derinlik' => 'Dərinlik', 'hundurluk' => 'Hündürlük'] as $k => $lab) if ((float)($o[$k] ?? 0) > 0) $specs[] = $lab . ': ' . rtrim(rtrim(number_format((float)$o[$k], 1, '.', ''), '0'), '.') . ' sm';

axca_layout_start('Sifariş ' . $code, 'orders');
?>
<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
  <a class="btn ghost" href="sifarisler.php"><i class="bi bi-arrow-left"></i> Sifarişlər</a>
  <h1 style="margin:0">Sifariş <?= axca_h($code) ?></h1>
  <?= o_pill((string)($o['status_slug'] ?? ''), $stMap) ?>
  <?php if (($o['order_type'] ?? '') === 'ready'): ?><span class="tag">Hazır</span><?php elseif (($o['order_type'] ?? '') === 'custom'): ?><span class="tag alt">Xüsusi</span><?php endif; ?>
</div>

<?php if (!empty($_GET['yeni'])): ?><div class="warn" style="margin-top:12px;background:#e8f7ee;color:#116b35;border-color:#9ad3b0">Sifariş yaradıldı. Kod: <b><?= axca_h($code) ?></b></div><?php endif; ?>
<?php if ($phone !== ''): ?>
<section class="card" id="notify" style="margin-top:12px<?= !empty($_GET['yeni']) ? ';border-color:#25d366' : '' ?>">
  <h3 style="margin-top:0"><i class="bi bi-send"></i> Müştəriyə bildiriş</h3>
  <div class="notes" style="white-space:pre-line;margin-bottom:10px"><?= axca_h($msg) ?></div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <a class="btn green" id="waBtn" href="<?= axca_h($wa) ?>" target="_blank" rel="noopener"><i class="bi bi-whatsapp"></i> WhatsApp ilə göndər</a>
    <a class="btn" href="<?= axca_h($sms) ?>"><i class="bi bi-chat-dots"></i> SMS kimi göndər</a>
    <button type="button" class="btn ghost" id="cpBtn"><i class="bi bi-clipboard"></i> Mesajı kopyala</button>
    <a class="btn ghost" href="<?= axca_h($trackUrl) ?>" target="_blank" rel="noopener"><i class="bi bi-eye"></i> Müştəri səhifəsi</a>
  </div>
  <div style="font-size:12px;color:var(--text2);margin-top:8px">WhatsApp yoxdursa və ya açılmırsa, "SMS kimi göndər" düyməsi eyni mesajı telefonun mesaj tətbiqində açır.</div>
</section>
<script>
(function(){
  var msg = <?= json_encode($msg, JSON_UNESCAPED_UNICODE) ?>;
  document.getElementById('cpBtn').onclick = function(){
    var b=this; (navigator.clipboard ? navigator.clipboard.writeText(msg) : Promise.reject()).then(function(){ b.textContent='Kopyalandı ✓'; }, function(){ prompt('Mesajı kopyalayın:', msg); });
  };
<?php if (!empty($_GET['yeni'])): ?>
  try { if (!sessionStorage.getItem('wa_<?= (int)$id ?>')) { sessionStorage.setItem('wa_<?= (int)$id ?>','1'); window.open(<?= json_encode($wa) ?>, '_blank'); } } catch(e){}
<?php endif; ?>
})();
</script>
<?php endif; ?>
<?php if (!empty($_GET['odenis'])): ?><div class="warn" style="margin-top:12px;background:#e8f7ee;color:#116b35;border-color:#9ad3b0">Ödəniş əlavə olundu.</div><?php endif; ?>
<?php if ($flashErr): ?><div class="warn" style="margin-top:12px;background:#fdecea;color:#7f1d1d;border-color:#f5b5b0"><?= axca_h($flashErr) ?></div><?php endif; ?>

<div class="orderwrap">
<div class="omain">
  <section class="card">
    <h3>Müştəri</h3>
    <div class="kv"><span>Ad</span><b><?= axca_h($o['musteri_adi'] ?? '—') ?></b></div>
    <div class="kv"><span>Telefon</span><b><a href="tel:<?= axca_h($o['telefon'] ?? '') ?>"><?= axca_h($o['telefon'] ?? '') ?></a></b></div>
    <div class="kv"><span>Ünvan</span><b><?= axca_h($o['unvan'] ?? '—') ?></b></div>
    <div class="kv"><span>Tarix</span><b><?= axca_h(substr((string)($o['tarix'] ?? ''), 0, 10)) ?></b></div>
  </section>

  <section class="card">
    <h3>Sifariş</h3>
    <div class="kv"><span>Ad</span><b><?= axca_h($prodName !== '' ? $prodName : '—') ?><?= $miqdar > 1 ? ' × ' . $miqdar : '' ?></b></div>
    <?php if ($catNames): ?><div class="kv"><span>Kateqoriya</span><b><?= axca_h(implode(', ', $catNames)) ?></b></div><?php endif; ?>
    <?php if ($specs): ?><div class="kv"><span>Ölçülər</span><b><?= axca_h(implode(' · ', $specs)) ?></b></div><?php endif; ?>
    <?php if (!empty($o['metal_rengi'])): ?><div class="kv"><span>Metal rəngi</span><b><?= axca_h($o['metal_rengi']) ?></b></div><?php endif; ?>
    <?php if (!empty($o['laminant_rengi'])): ?><div class="kv"><span>Laminant rəngi</span><b><?= axca_h($o['laminant_rengi']) ?></b></div><?php endif; ?>
    <?php if (trim((string)($o['aciqlama'] ?? '')) !== ''): ?>
      <div class="lbl">Qeydlər</div><div class="notes"><?= nl2br(axca_h($o['aciqlama'])) ?></div>
    <?php endif; ?>
  </section>

  <?php if ($imgs): ?>
  <section class="card"><h3>Şəkillər</h3>
    <div class="thumbs big">
      <?php foreach ($imgs as $im): $im = basename((string)$im); ?>
        <a href="uploads/orders/<?= axca_h(rawurlencode($im)) ?>" target="_blank" rel="noopener"><img src="uploads/orders/<?= axca_h(rawurlencode($im)) ?>" alt="" loading="lazy"></a>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>

  <?php if ($bolme): ?>
  <section class="card"><h3>Bölmələr üzrə status</h3>
    <?php foreach ($bolme as $b): ?>
      <div class="kv"><span><?= axca_h($b['ad']) ?></span><b><?= o_pill((string)$b['st'], $stMap) ?></b></div>
    <?php endforeach; ?>
  </section>
  <?php endif; ?>
</div>

<aside class="oside"><div class="card sticky">
  <h3>Ödəniş</h3>
  <div class="sumrow"><span>Məbləğ</span><b><?= axca_h(d_money($total)) ?></b></div>
  <div class="sumrow"><span>Avans</span><b><?= axca_h(d_money($adv)) ?></b></div>
  <?php foreach ($pays as $p): ?>
    <div class="sumrow"><span><?= axca_h(substr((string)$p['dt'], 0, 10)) ?><?= $p['method'] !== '' ? ' · ' . axca_h($p['method']) : '' ?><?= $p['qeyd'] !== '' ? '<br><small class="muted">' . axca_h($p['qeyd']) . '</small>' : '' ?></span><b><?= axca_h(d_money((float)$p['am'])) ?></b></div>
  <?php endforeach; ?>
  <div class="sumrow big"><span>Qalıq</span><b style="color:var(<?= $left > 0.009 ? '--bad' : '--good' ?>)"><?= $left > 0.009 ? axca_h(d_money($left)) : '✓ ödənilib' ?></b></div>

  <?php if ($payOk): ?>
  <form method="post" style="margin-top:12px">
    <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="pay">
    <div class="lbl" style="margin-top:6px">Ödəniş əlavə et</div>
    <label>Məbləğ (AZN)<input type="number" step="0.01" name="mebleg" value="<?= $left > 0 ? axca_h(number_format($left, 2, '.', '')) : '' ?>" required></label>
    <label>Tarix<input type="datetime-local" name="pay_dt" value="<?= axca_h(date('Y-m-d\TH:i')) ?>"></label>
    <label>Üsul<select name="method" style="width:100%;padding:10px;margin-top:4px;border:1px solid var(--border);border-radius:8px;background:var(--surface);color:var(--text)"><option>Nağd</option><option>Kart</option><option>Köçürmə</option></select></label>
    <label>Qeyd<input name="qeyd" maxlength="255"></label>
    <button class="btn" type="submit" style="width:100%;justify-content:center;margin-top:12px">Əlavə et</button>
  </form>
  <?php endif; ?>
</div></aside>
</div>
<?php axca_layout_end();
