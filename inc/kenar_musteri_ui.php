<?php
/** Vasitəçi hesabı bloku: sifariş səhifəsində və müştəri kartında eyni görünüş. */
require_once __DIR__ . '/kenar_musteri_lib.php';

/**
 * @param string $postUrl  formanın göndəriləcəyi səhifə (POST sahəsi do=km ilə)
 * @param string $doKey    POST do dəyəri (sifariş: km, müştəri: km)
 * @param array|null $extra əlavə gizli sahələr (məs. k)
 */
function km_block(mysqli $c, string $key, string $ad, string $tel, string $postUrl, ?array $flash, array $extra = []): void {
    km_ensure($c);
    $f = fn(float $v) => number_format($v, 2, '.', ' ');
    $csrf = axca_h(axca_csrf());
    $cu = km_customer($c, $key, $ad, $tel);
    $kn = kn_type_names();
    $nov = ['kohne' => 'Köhnə iş', 'odenis' => 'Müştəri ödənişi', 'vasiteci' => 'Vasitəçiyə ödəniş', 'duzelis' => 'Düzəliş'];
    $hid = ''; foreach ($extra as $n => $v) $hid .= '<input type="hidden" name="' . axca_h($n) . '" value="' . axca_h($v) . '">';
    $fa = fn(string $act) => '<input type="hidden" name="csrf" value="' . $csrf . '"><input type="hidden" name="do" value="km"><input type="hidden" name="act" value="' . $act . '">' . $hid;
    ?>
<section class="card" id="vasiteci" style="margin-top:12px">
  <h3 style="margin-top:0"><i class="bi bi-arrow-left-right"></i> Vasitəçi hesabı (mağaza / sex)</h3>
  <?php if ($flash): ?><div style="border-left:4px solid <?= $flash[0] ? '#16a34a' : '#dc2626' ?>;padding:6px 10px;margin-bottom:10px"><?= axca_h($flash[1]) ?></div><?php endif; ?>
  <div style="display:flex;gap:18px;flex-wrap:wrap;margin-bottom:10px">
    <div><div class="muted">Müştərinin borcu</div><b class="<?= $cu['qal'] > 0.005 ? 'msg-err' : '' ?>"><?= $f($cu['qal']) ?> AZN</b></div>
    <div><div class="muted">Tahsil olunub</div><b><?= $f($cu['odenen']) ?> AZN</b><div class="muted" style="font-size:12px">avtomatik <?= $f($cu['odenen_auto']) ?> · əl ilə <?= $f($cu['odenen'] - $cu['odenen_auto']) ?></div></div>
    <div><div class="muted">Vasitəçiyə ödənilə bilən</div><b><?= $f($cu['odenile_bilen']) ?> AZN</b></div>
    <div><div class="muted">Vasitəçiyə ödənilib</div><b><?= $f($cu['vas_odenen']) ?> AZN</b></div>
    <div><div class="muted">Gözlənilən mənfəət</div><b><?= $cu['eksik'] > 0 ? '—' : $f($cu['menf']) . ' AZN' ?></b></div>
  </div>
  <?php if ($cu['eksik'] > 0): ?><div class="msg-err" style="font-size:12px;margin-bottom:8px">Müştəri qiyməti yazılmamış qəbul olunmuş sifariş var.</div><?php endif; ?>
  <?php if ($cu['odenile_bilen'] < -0.005): ?><div class="msg-err" style="margin-bottom:8px">Vasitəçiyə artıq ödənilib: <?= $f(abs($cu['odenile_bilen'])) ?> AZN.</div><?php endif; ?>

  <?php if ($cu['orders']): ?>
  <div class="scroll" style="margin-bottom:12px"><table class="rt"><thead><tr><th>Sifariş</th><th>İş</th><th>Vasitəçi</th><th class="n">Vasitəçi qiyməti</th><th class="n">Müştəri qiyməti</th><th>Vəziyyət</th></tr></thead><tbody>
  <?php foreach ($cu['orders'] as $ord): ?>
    <?php if (!$ord['items']): ?><tr><td>#<?= (int)$ord['sid'] ?></td><td colspan="2" class="muted">Kənar iş hələ yaradılmayıb</td><td class="n">—</td><td class="n"><?= $ord['price'] !== null ? $f($ord['price']) : '—' ?></td><td class="muted">Gözlənilir</td></tr><?php endif; ?>
    <?php foreach ($ord['items'] as $it): ?>
    <tr><td>#<?= (int)$ord['sid'] ?></td><td><?= axca_h($kn[$it['tip']] ?? 'Kənar') ?></td><td><?= axca_h($it['tedarukcu']) ?></td><td class="n"><?= $it['qiymet'] !== null ? $f($it['qiymet']) : '—' ?></td><td class="n"><?= $ord['price'] !== null ? $f($ord['price']) : '—' ?></td><td><?= $it['acc'] ? '<span class="pill" style="background:#e8f7ee;color:#116b35">Qəbul olundu</span>' : '<span class="muted">Yolda</span>' ?></td></tr>
    <?php endforeach; ?>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>

  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px;margin-bottom:12px">
    <form method="post" action="<?= axca_h($postUrl) ?>" class="card" style="margin:0"><?= $fa('kohne') ?>
      <b>Köhnə iş əlavə et</b><br><input class="inp" name="mebleg" placeholder="Müştəri qiyməti, AZN" style="margin:6px 0"><br><input class="inp" name="vas_mebleg" placeholder="Vasitəçi qiyməti, AZN"><br><input class="inp" name="qeyd" placeholder="Nə işdir (qeyd)" style="margin-top:6px"><br><button class="btn" style="margin-top:8px">Əlavə et</button></form>
    <form method="post" action="<?= axca_h($postUrl) ?>" class="card" style="margin:0"><?= $fa('odenis') ?>
      <b>Müştəri ödədi</b><br><input class="inp" name="mebleg" placeholder="Məbləğ, AZN" required style="margin:6px 0"><br><input class="inp" name="qeyd" placeholder="Qeyd"><br><button class="btn" style="margin-top:8px">Yaz</button></form>
    <form method="post" action="<?= axca_h($postUrl) ?>" class="card" style="margin:0"><?= $fa('vasiteci') ?>
      <b>Vasitəçiyə ödədik</b> <span class="muted" style="font-size:12px">(ən çox: <?= $f(max(0, $cu['odenile_bilen'])) ?>)</span><br><input class="inp" name="mebleg" placeholder="Məbləğ, AZN" required style="margin:6px 0"><br><input class="inp" name="qeyd" placeholder="Vasitəçi / qeyd"><br><button class="btn" style="margin-top:8px">Yaz</button></form>
    <form method="post" action="<?= axca_h($postUrl) ?>" class="card" style="margin:0"><?= $fa('duzelis') ?>
      <b>Düzəliş</b> <span class="muted" style="font-size:12px">(müsbət = borc artır)</span><br><input class="inp" name="mebleg" placeholder="Məs. 50 və ya -20" required style="margin:6px 0"><br><input class="inp" name="qeyd" placeholder="Səbəb" required><br><button class="btn ghost" style="margin-top:8px">Yaz</button></form>
  </div>
  <details><summary class="muted">Əməliyyat tarixçəsi</summary>
  <div class="scroll" style="margin-top:8px"><table class="rt"><thead><tr><th>Tarix</th><th>Növ</th><th>Qeyd</th><th class="n">Məbləğ</th><th class="n">Vasitəçi</th><th>Kim</th></tr></thead><tbody>
  <?php foreach (km_history($c, $key) as $h): ?>
  <tr><td><?= axca_h(substr((string)$h['tarix'], 0, 16)) ?></td><td><?= axca_h($nov[$h['nov']] ?? $h['nov']) ?></td><td><?= axca_h((string)$h['qeyd']) ?></td><td class="n"><?= $f((float)$h['mebleg']) ?></td><td class="n"><?= (float)($h['vas_mebleg'] ?? 0) > 0 ? $f((float)$h['vas_mebleg']) : '—' ?></td><td><?= axca_h((string)$h['created_by']) ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div></details>
</section>
    <?php
}

/** Sifariş səhifəsi: vasitəçi işarəsi + (işarəlidirsə) müştəri hesabı. */
function km_render(mysqli $c, int $sid, ?array $flash): void {
    km_ensure($c);
    $o = d_one($c, "SELECT id, musteri_adi, telefon, vasiteci, vasiteci_qiymet FROM sifarisler WHERE id = $sid LIMIT 1");
    if (!$o) return;
    $csrf = axca_h(axca_csrf());
    $on = (int)$o['vasiteci'] === 1;
    $f = fn(float $v) => number_format($v, 2, '.', ' ');
    ?>
<section class="card" style="margin-top:12px">
  <form method="post" action="sifaris_bax.php?id=<?= $sid ?>#vasiteci" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap">
    <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="do" value="km"><input type="hidden" name="act" value="set">
    <label style="display:flex;gap:6px;align-items:center"><input type="checkbox" name="vasiteci" value="1" <?= $on ? 'checked' : '' ?>> Vasitəçi sifarişidir (mağaza / sex)</label>
    <label>Müştəri qiyməti (AZN)<input class="inp" name="vasiteci_qiymet" inputmode="decimal" value="<?= $o['vasiteci_qiymet'] !== null ? axca_h(number_format((float)$o['vasiteci_qiymet'], 2, '.', '')) : '' ?>"></label>
    <button class="btn ghost" type="submit">Yadda saxla</button>
  </form>
  <?php if ($on): ?>
  <p class="muted" style="font-size:12px;margin:10px 0 0">Müştəri hesabı aşağıdadır. Bütün müştərinin sifarişləri, ödənişləri və köhnə işləri bir yerdə hesablanır. Müştəri kartından da idarə olunur.</p>
  <?php endif; ?>
</section>
<?php if ($on): km_block($c, km_key((string)$o['telefon'], (string)$o['musteri_adi']), trim((string)$o['musteri_adi']), (string)$o['telefon'], 'sifaris_bax.php?id=' . $sid . '#vasiteci', $flash); endif;
}
