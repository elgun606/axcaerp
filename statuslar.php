<?php
/** statuslar.php - sifariş statuslarının vahid qaydası: standart adlar və səhv statuslu sifarişlərin düzəldilməsi. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/orders_lib.php';
require_once __DIR__ . '/inc/tasks_lib.php';
require_once __DIR__ . '/inc/status_lib.php';

$flash = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $flash = [false, 'Sessiya yenilənib, səhifəni yeniləyin.'];
    elseif (($_POST['do'] ?? '') === 'normalize') { [$u, $n] = ss_normalize($conn); $flash = [true, "Standart adlar tətbiq olundu: $u status yeniləndi, $n yeni status yaradıldı."]; }
    elseif (($_POST['do'] ?? '') === 'kn_labels') {
        require_once __DIR__ . '/inc/kenar_lib.php'; kn_label($conn, 'hesabat');
        $save = function (string $dbk, string $v) use ($conn) {
            $v = mb_substr(trim($v), 0, 160); $ke = $conn->real_escape_string($dbk);
            if ($v === '') $conn->query("DELETE FROM kenar_status_ad WHERE k='$ke'");
            else $conn->query("INSERT INTO kenar_status_ad (k, ad) VALUES ('$ke', '" . $conn->real_escape_string($v) . "') ON DUPLICATE KEY UPDATE ad=VALUES(ad)");
        };
        foreach (array_keys(kn_type_names()) as $tp) foreach (array_keys(kn_label_defaults()) as $k) if ($k !== 'yigim') $save($tp . '.' . $k, (string)($_POST['kn'][$tp][$k] ?? ''));
        $save('yigim', (string)($_POST['kn_yigim'] ?? ''));
        $flash = [true, 'Kənar sifariş statusları yadda saxlandı.'];
    }
    elseif (($_POST['do'] ?? '') === 'fix') {
        $n = 0; foreach (ss_expected($conn) as $oid => [$kod, $cur, $want]) if (ss_set($conn, (int)$oid, $want)) $n++;
        $flash = [true, "$n sifarişin statusu iş əmrlərinə uyğun düzəldildi."];
    }
}
tk_ensure($conn); ss_auto_once($conn);
$map = o_status_map($conn);
$title = fn($slug) => (string)($map[$slug]['title'] ?? $slug);
$counts = d_map($conn, "SELECT status_slug, COUNT(*) FROM sifarisler" . (d_col($conn, 'sifarisler', 'deleted_at') ? ' WHERE deleted_at IS NULL' : '') . ' GROUP BY status_slug');
$wrong = ss_expected($conn);
$scopeLb = ['laminant' => 'Laminant', 'mdf' => 'MDF', 'metal' => 'Metal'];

axca_layout_start('Sifariş statusları', 'statuslar');
?>
<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap"><h1 style="margin:0">Sifariş statusları</h1><a class="btn ghost" href="sifarisler.php"><i class="bi bi-cart"></i> Sifarişlər</a></div>
<div class="muted" style="margin:6px 0 12px;font-size:14px">Qayda: status həmişə "indi nə tələb olunur" deməkdir. Yeni sifariş: <b>hesabat tələb olunur</b>, hesabat veriləndən sonra: <b>kəsim tələb olunur</b> və s. Hər mərhələ bitəndə növbəti mərhələ tələb olunur, sonuncu yığımdan sonra <b>çatdırılma tələb olunur</b>.</div>
<?php if ($flash): ?><div class="card" style="margin-bottom:12px"><b class="<?= $flash[0] ? 'msg-ok' : 'msg-err' ?>"><?= axca_h($flash[1]) ?></b></div><?php endif; ?>

<section class="card" style="margin-bottom:12px">
  <h3>Səhv statuslu sifarişlər <span class="tag <?= $wrong ? 'alt' : '' ?>"><?= count($wrong) ?></span></h3>
  <?php if (!$wrong): ?><div class="empty">Bütün sifarişlərin statusu iş əmrlərinə uyğundur.</div><?php else: ?>
  <div class="muted" style="font-size:13px;margin-bottom:8px">İş əmrlərində hazırda tələb olunan mərhələyə görə statusu fərqli olan sifarişlər:</div>
  <div class="scroll"><table class="rt" style="width:100%"><thead><tr><th>Sifariş</th><th>İndiki status</th><th>Olmalı status</th></tr></thead><tbody>
  <?php foreach ($wrong as $oid => [$kod, $cur, $want]): ?><tr><td data-l="Sifariş"><a href="sifaris_bax.php?id=<?= (int)$oid ?>"><b><?= axca_h($kod) ?></b></a></td><td data-l="İndiki"><?= axca_h($title($cur)) ?></td><td data-l="Olmalı"><b><?= axca_h(ss_def($want)[0] ?? $title($want)) ?></b></td></tr><?php endforeach; ?></tbody></table></div>
  <form method="post" style="margin-top:10px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="fix"><button class="btn" type="submit" onclick="return confirm('<?= count($wrong) ?> sifarişin statusu dəyişsin?')"><i class="bi bi-wrench"></i> Hamısını düzəlt</button></form>
  <?php endif; ?>
</section>

<section class="card">
  <h3>Standart ardıcıllıq</h3>
  <?php foreach (ss_chain() as $sc => $items): ?>
  <div class="section-t"><?= axca_h($scopeLb[$sc] ?? $sc) ?></div>
  <div class="scroll"><table class="rt" style="width:100%"><thead><tr><th>№</th><th>Standart ad</th><th>Bazada indi</th><th>Slug</th><th>Sifariş</th></tr></thead><tbody>
  <?php $i = 0; foreach ($items as $slug => $def): $i++; $row = ss_get($conn, $slug, false); $cnt = (int)($counts[$row['slug'] ?? $slug] ?? 0); ?>
  <tr><td data-l="№"><?= $i ?></td><td data-l="Standart"><b><?= axca_h($def[0]) ?></b></td><td data-l="Bazada"><?= $row ? axca_h($title($row['slug'])) : '<span class="muted">yoxdur (avtomatik yaranacaq)</span>' ?></td><td data-l="Slug"><small class="muted"><?= axca_h($row['slug'] ?? $slug) ?></small></td><td data-l="Sifariş"><?= $cnt ?></td></tr>
  <?php endforeach; ?></tbody></table></div>
  <?php endforeach; ?>
  <form method="post" style="margin-top:12px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="normalize"><button class="btn ghost" type="submit"><i class="bi bi-magic"></i> Standart adları tətbiq et</button></form>
  <div class="muted" style="font-size:12px;margin-top:8px">Yalnız bu siyahıdakı statusların adı dəyişir. Digər statuslara (çatdırıldı, köhnə "hesabat verildi" və s.) toxunulmur.</div>
</section>
<section class="card" style="margin-top:14px">
  <h3>Kənar sifariş statusları</h3>
  <div class="muted" style="font-size:13px;margin-bottom:10px">Hər kənar növ (CNC, Şüşə, Membran, Şpon) üçün sifarişlər siyahısında görünən yazını özünüz yazın. Boş qoysanız boz yazı (standart) işləyir. <code>{n}</code> yerinə növün adı yazılır.</div>
  <?php require_once __DIR__ . '/inc/kenar_lib.php'; kn_label($conn, 'hesabat'); $knCur = []; if (d_table($conn, 'kenar_status_ad')) foreach (d_rows($conn, 'SELECT k, ad FROM kenar_status_ad') as $r) $knCur[$r['k']] = $r['ad']; $knT = kn_type_names(); ?>
  <form method="post"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="kn_labels">
    <div class="scroll"><table class="rt" style="width:100%"><thead><tr><th style="min-width:180px">Nə vaxt</th><?php foreach ($knT as $tp => $tn): ?><th style="min-width:220px"><?= axca_h($tn) ?></th><?php endforeach; ?></tr></thead><tbody>
    <?php foreach (kn_label_defaults() as $k => [$when, $def]): if ($k === 'yigim') continue; ?>
      <tr><td data-l="Nə vaxt"><?= axca_h($when) ?></td>
      <?php foreach ($knT as $tp => $tn): ?><td data-l="<?= axca_h($tn) ?>"><input class="inp" style="width:100%" name="kn[<?= axca_h($tp) ?>][<?= axca_h($k) ?>]" value="<?= axca_h($knCur[$tp . '.' . $k] ?? '') ?>" placeholder="<?= axca_h(str_replace('{n}', $tn, $def)) ?>"></td><?php endforeach; ?></tr>
    <?php endforeach; ?>
      <tr><td><?= axca_h(kn_label_defaults()['yigim'][0]) ?> <span class="muted">(hamısı üçün ortaq)</span></td><td colspan="<?= count($knT) ?>"><input class="inp" style="width:100%" name="kn_yigim" value="<?= axca_h($knCur['yigim'] ?? '') ?>" placeholder="<?= axca_h(kn_label_defaults()['yigim'][1]) ?>"></td></tr>
    </tbody></table></div>
    <button class="btn" type="submit" style="margin-top:10px"><i class="bi bi-check2"></i> Saxla</button>
  </form>
</section>
<?php axca_layout_end();
