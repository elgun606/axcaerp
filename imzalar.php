<?php
/** imzalar.php - İmzalanmalı qaimələr. Qaimənin malları alışa yazılır, admin burada (və ya Telegram-da /imza ID ilə) imzalayır. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/qaime_lib.php';
qm_ensure($conn);
$login = (string)($_SESSION['login'] ?? 'user');
$isAdm = in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true);
$flash = null;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $flash = [false, 'Sessiya xətası, səhifəni yeniləyin.'];
    elseif (!$isAdm) $flash = [false, 'Yalnız admin imzalaya bilər.'];
    elseif (($_POST['action'] ?? '') === 'imza_hamisi') {
        $n = 0;
        foreach ((array)($_POST['ids'] ?? []) as $id) if (qm_sign($conn, (int)$id, $login)) $n++;
        $flash = [$n > 0, $n > 0 ? $n . ' qaimə imzalandı.' : 'Seçilən qaimə tapılmadı və ya artıq imzalanıb.'];
    } elseif (($_POST['action'] ?? '') === 'redd_hamisi') {
        $n = 0;
        foreach ((array)($_POST['ids'] ?? []) as $id) if (qm_reject($conn, (int)$id, $login)) $n++;
        $flash = [$n > 0, $n > 0 ? $n . ' qaimə rədd edildi. Gözlənilən malları ləğv olundu, artıq qəbul edilənlər anbarda qalır.' : 'Seçilən qaimə tapılmadı və ya artıq işlənib.'];
    }
}

$pending = d_rows($conn, "SELECT id, tedarikci, qaime_tarix, cem, created_at, satirlar, odenis_status, odenis_mebleg FROM qaime WHERE imza_at IS NULL AND redd_at IS NULL ORDER BY COALESCE(qaime_tarix, DATE(created_at)) ASC, id ASC LIMIT 200");
$sum = 0.0; foreach ($pending as $p) $sum += (float)$p['cem'];

axca_layout_start('İmzalanmalı işlər', 'imzalar');
?>
<h1 style="margin:0">İmzalanmalı işlər</h1>
<p class="muted" style="font-size:13px;margin:6px 0 14px">Aşağıdakı qaimələr admin imzasını gözləyir. Telegram-dan da imzalamaq olar: <code>/imza ID</code>.</p>
<?php if ($flash): ?><div class="warn" style="margin-bottom:12px;<?= $flash[0] ? 'background:#e8f7ee;color:#116b35;border-color:#9ad3b0' : 'background:#fdecea;color:#7f1d1d;border-color:#f5b5b0' ?>"><?= axca_h((string)$flash[1]) ?></div><?php endif; ?>

<section class="card" style="margin-top:12px">
  <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
    <b>Gözləyən qaimələr: <?= count($pending) ?></b>
    <span class="muted">Cəmi: <?= number_format($sum, 2, '.', ' ') ?> AZN</span>
  </div>
  <?php if (!$pending): ?>
    <p class="muted" style="margin-top:10px">Bütün qaimələr imzalanıb.</p>
  <?php else: ?>
  <form method="post" id="imzaForm" style="margin-top:10px">
    <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="action" value="imza_hamisi">
    <div class="scroll"><table class="rt"><thead><tr><th><input type="checkbox" onclick="document.querySelectorAll('.imzaCb').forEach(c=>c.checked=this.checked)"></th><th>ID</th><th>Tarix</th><th>Təchizatçı</th><th class="n">Cəmi</th></tr></thead><tbody>
    <?php foreach ($pending as $p): ?>
      <tr>
        <td><input type="checkbox" class="imzaCb" name="ids[]" value="<?= (int)$p['id'] ?>"></td>
        <td><?= (int)$p['id'] ?></td>
        <td><?= axca_h((string)($p['qaime_tarix'] ?: substr((string)$p['created_at'], 0, 10))) ?></td>
        <td><?= trim((string)$p['tedarikci']) !== '' ? axca_h((string)$p['tedarikci']) : '<span class="muted">—</span>' ?></td>
        <td class="n"><?= $p['cem'] !== null ? number_format((float)$p['cem'], 2, '.', ' ') : '—' ?></td>
      </tr>
      <tr><td colspan="5" style="padding:0 12px 10px;font-size:13px;line-height:1.7"><?php foreach (qm_sat_lines((array)json_decode((string)($p['satirlar'] ?? ''), true)) as $ln): ?><div><?= axca_h($ln) ?></div><?php endforeach; ?><div><b>Ödəniş:</b> <?= axca_h(qm_odenis_text($p['odenis_status'] ?? null, $p['odenis_mebleg'] ?? 0)) ?></div></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php if ($isAdm): ?>
    <div style="display:flex;gap:8px;margin-top:10px;flex-wrap:wrap">
      <button class="btn" type="submit" name="action" value="imza_hamisi">✍ Seçilənləri imzala</button>
      <button class="btn danger" type="submit" name="action" value="redd_hamisi" onclick="return confirm('Seçilən qaimələr rədd edilsin? Gözlənilən mallar ləğv olunur, artıq qəbul edilənlər anbarda qalır.')">❌ Seçilənləri rədd et</button>
    </div>
    <?php endif; ?>
  </form>
  <?php endif; ?>
</section>
<?php axca_layout_end(); ?>
