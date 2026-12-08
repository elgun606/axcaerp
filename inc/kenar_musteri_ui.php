<?php
/** Sifariş səhifəsində «Vasitəçi hesabı» bloku. */
require_once __DIR__ . '/kenar_musteri_lib.php';

function km_render(mysqli $c, int $sid, ?array $flash): void {
    km_ensure($c);
    $o = d_one($c, "SELECT id, musteri_adi, telefon, vasiteci, vasiteci_qiymet FROM sifarisler WHERE id = $sid LIMIT 1");
    if (!$o) return;
    $f = fn(float $v) => number_format($v, 2, '.', ' ');
    $csrf = axca_h(axca_csrf());
    $on = (int)$o['vasiteci'] === 1;
    $key = km_key((string)$o['telefon'], (string)$o['musteri_adi']);
    $cu = $on ? km_customer($c, $key) : null;
    $nov = ['odenis' => 'Müştəri ödənişi', 'vasiteci' => 'Vasitəçiyə ödəniş', 'duzelis' => 'Düzəliş'];
    $kn = kn_type_names();
    ?>
<section class="card" id="vasiteci" style="margin-top:12px">
  <h3><i class="bi bi-arrow-left-right"></i> Vasitəçi hesabı (mağaza / sex)</h3>
  <?php if ($flash): ?><div style="border-left:4px solid <?= $flash[0] ? '#16a34a' : '#dc2626' ?>;padding:6px 10px;margin-bottom:10px"><?= axca_h($flash[1]) ?></div><?php endif; ?>
  <form method="post" action="sifaris_bax.php?id=<?= $sid ?>#vasiteci" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap;margin-bottom:12px">
    <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="do" value="km"><input type="hidden" name="act" value="set">
    <label style="display:flex;gap:6px;align-items:center"><input type="checkbox" name="vasiteci" value="1" <?= $on ? 'checked' : '' ?>> Vasitəçi sifarişidir</label>
    <label>Müştəri qiyməti (AZN)<input class="inp" name="vasiteci_qiymet" inputmode="decimal" value="<?= $o['vasiteci_qiymet'] !== null ? axca_h(number_format((float)$o['vasiteci_qiymet'], 2, '.', '')) : '' ?>"></label>
    <button class="btn ghost" type="submit">Yadda saxla</button>
  </form>

  <?php if ($cu): ?>
  <div style="display:flex;gap:18px;flex-wrap:wrap;margin-bottom:10px">
    <div><div class="muted">Müştərinin borcu</div><b class="<?= $cu['qal'] > 0.005 ? 'msg-err' : '' ?>"><?= $f($cu['qal']) ?> AZN</b></div>
    <div><div class="muted">Tahsil olunub</div><b><?= $f($cu['odenen']) ?> AZN</b></div>
    <div><div class="muted">Vasitəçiyə ödənilə bilən</div><b><?= $f($cu['odenile_bilen']) ?> AZN</b></div>
    <div><div class="muted">Vasitəçiyə ödənilib</div><b><?= $f($cu['vas_odenen']) ?> AZN</b></div>
    <div><div class="muted">Gözlənilən mənfəət</div><b><?= $cu['eksik'] > 0 ? '—' : $f($cu['menf']) . ' AZN' ?></b></div>
  </div>
  <?php if ($cu['eksik'] > 0): ?><div class="msg-err" style="font-size:12px;margin-bottom:8px">Müştəri qiyməti yazılmamış qəbul olunmuş sifariş var.</div><?php endif; ?>
  <?php if ($cu['odenile_bilen'] < -0.005): ?><div class="msg-err" style="margin-bottom:8px">Vasitəçiyə artıq ödənilib: <?= $f(abs($cu['odenile_bilen'])) ?> AZN.</div><?php endif; ?>
  <p class="muted" style="font-size:12px;margin:0 0 10px">Müştəri: <b><?= axca_h($cu['ad'] !== '' ? $cu['ad'] : '— adsız —') ?></b><?= $cu['tel'] !== '' ? ' · ' . axca_h($cu['tel']) : '' ?>. Ödənişlər bütün bu müştərinin sifarişləri üzrə hesablanır.</p>
  <div class="scroll" style="margin-bottom:12px"><table class="rt"><thead><tr><th>Sifariş</th><th>İş</th><th>Vasitəçi</th><th class="n">Vasitəçi qiyməti</th><th class="n">Müştəri qiyməti</th><th>Vəziyyət</th></tr></thead><tbody>
  <?php foreach ($cu['orders'] as $ord): if ((int)$ord['sid'] !== $sid && !$ord['items']) continue; ?>
    <?php if (!$ord['items']): ?><tr><td>#<?= (int)$ord['sid'] ?></td><td colspan="2" class="muted">Kənar iş hələ yaradılmayıb</td><td class="n">—</td><td class="n"><?= $ord['price'] !== null ? $f($ord['price']) : '—' ?></td><td class="muted">Gözlənilir</td></tr><?php endif; ?>
    <?php foreach ($ord['items'] as $it): ?>
    <tr><td>#<?= (int)$ord['sid'] ?></td><td><?= axca_h($kn[$it['tip']] ?? 'Kənar') ?></td><td><?= axca_h($it['tedarukcu']) ?></td><td class="n"><?= $it['qiymet'] !== null ? $f($it['qiymet']) : '—' ?></td><td class="n"><?= $ord['price'] !== null ? $f($ord['price']) : '—' ?></td><td><?= $it['acc'] ? '<span class="pill" style="background:#e8f7ee;color:#116b35">Qəbul olundu</span>' : '<span class="muted">Yolda</span>' ?></td></tr>
    <?php endforeach; ?>
  <?php endforeach; ?>
  </tbody></table></div>

  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px;margin-bottom:12px">
    <form method="post" action="sifaris_bax.php?id=<?= $sid ?>#vasiteci" class="card" style="margin:0"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="do" value="km"><input type="hidden" name="act" value="odenis">
      <b>Müştəri ödədi</b><br><input class="inp" name="mebleg" placeholder="Məbləğ, AZN" required style="margin:6px 0"><br><input class="inp" name="qeyd" placeholder="Qeyd"><br><button class="btn" style="margin-top:8px">Yaz</button></form>
    <form method="post" action="sifaris_bax.php?id=<?= $sid ?>#vasiteci" class="card" style="margin:0"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="do" value="km"><input type="hidden" name="act" value="vasiteci">
      <b>Vasitəçiyə ödədik</b> <span class="muted" style="font-size:12px">(ən çox: <?= $f(max(0, $cu['odenile_bilen'])) ?>)</span><br><input class="inp" name="mebleg" placeholder="Məbləğ, AZN" required style="margin:6px 0"><br><input class="inp" name="qeyd" placeholder="Qeyd"><br><button class="btn" style="margin-top:8px">Yaz</button></form>
    <form method="post" action="sifaris_bax.php?id=<?= $sid ?>#vasiteci" class="card" style="margin:0"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="do" value="km"><input type="hidden" name="act" value="duzelis">
      <b>Düzəliş</b> <span class="muted" style="font-size:12px">(müsbət = borc artır)</span><br><input class="inp" name="mebleg" placeholder="Məs. 50 və ya -20" required style="margin:6px 0"><br><input class="inp" name="qeyd" placeholder="Səbəb" required><br><button class="btn ghost" style="margin-top:8px">Yaz</button></form>
  </div>
  <details><summary class="muted">Ödəniş tarixçəsi</summary>
  <div class="scroll" style="margin-top:8px"><table class="rt"><thead><tr><th>Tarix</th><th>Növ</th><th>Qeyd</th><th class="n">Məbləğ</th><th>Kim</th></tr></thead><tbody>
  <?php foreach (km_history($c, $key) as $h): ?>
  <tr><td><?= axca_h(substr((string)$h['tarix'], 0, 16)) ?></td><td><?= axca_h($nov[$h['nov']] ?? $h['nov']) ?></td><td><?= axca_h((string)$h['qeyd']) ?></td><td class="n"><?= $f((float)$h['mebleg']) ?></td><td><?= axca_h((string)$h['created_by']) ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div></details>
  <?php else: ?>
  <p class="muted" style="margin:0">Bu sifariş vasitəçi kimi işarələnməyib. İşarələsəniz, müştəri hesabı burada görünəcək.</p>
  <?php endif; ?>
</section>
    <?php
}
