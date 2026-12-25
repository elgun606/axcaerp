<?php
/** qaime.php - Şəkilli qaimə: şəkil yüklənir, AI oxuyur, malları alışa (yolda) yazılır, QR etiketləri çıxır, admin imzalayır, təchizatçıya WhatsApp gedir. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_login();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/qaime_lib.php';
iz_require($conn); qm_ensure($conn); an_ensure($conn);
$login = (string)($_SESSION['login'] ?? 'user');
$uid = (int)($_SESSION['user_id'] ?? 0);
$isAdm = in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true);
$flash = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) { $flash = [false, 'Şəkil serverin limitindən böyükdür. Şəkli kiçildib yenidən yükləyin (təxminən 2 MB-a qədər).']; }
    elseif (!axca_csrf_ok($_POST['csrf'] ?? '')) { $flash = [false, 'Sessiya yenilənib, yenidən cəhd edin.']; }
    elseif (($_POST['action'] ?? '') === 'upload') {
        $f = $_FILES['foto'] ?? null;
        $info = ($f && ($f['error'] ?? 1) === UPLOAD_ERR_OK && $f['size'] <= 8 * 1048576) ? @getimagesize($f['tmp_name']) : false;
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) $flash = [false, 'Yalnız JPG, PNG və ya WEBP şəkil (8 MB-a qədər).'];
        else {
            $root = __DIR__ . '/uploads/qaime/'; if (!is_dir($root)) @mkdir($root, 0775, true);
            if (!is_file($root . '.htaccess')) @file_put_contents($root . '.htaccess', "Require all denied\nDeny from all\n");
            $name = date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.jpg';
            $im = $info[2] === IMAGETYPE_PNG ? @imagecreatefrompng($f['tmp_name']) : ($info[2] === IMAGETYPE_WEBP && function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($f['tmp_name']) : @imagecreatefromjpeg($f['tmp_name']));
            if (!$im || !imagejpeg($im, $root . $name, 90)) $flash = [false, 'Şəkil saxlanılmadı.'];
            else {
                imagedestroy($im);
                $res = qm_extract($root . $name, 'image/jpeg');
                if (!$res['ok']) $flash = [false, $res['msg']];
                else {
                    $gz = ($_POST['indi'] ?? '') === '1' && iz_lazim($conn, 'qebul', $uid); if ($gz) $_POST['indi'] = '';
                    $r = qm_process($conn, $uid, $res['data'], 'uploads/qaime/' . $name, $login, ['hara' => (string)($_POST['hara'] ?? ''), 'sif' => (string)($_POST['sif'] ?? ''), 'indi' => ($_POST['indi'] ?? '') === '1']);
                    $txt = 'Qaimə avtomatik qeyd olundu: ' . (int)$r['n'] . ' mal ' . (($_POST['indi'] ?? '') === '1' ? 'qəbul olundu. ' : 'alışa yazıldı, gələndə QR ilə qəbul edin. ') . $r['wa']['msg'];
                    if ($r['notes']) $txt .= ' Diqqət: ' . implode('; ', $r['notes']);
                    $flash = !empty($r['dup']) ? [false, 'Bu qaimə artıq yüklənib (#' . (int)$r['dup'] . '). Təkrar qeyd olunmadı.'] : [$r['ok'], $txt . ' Admin imzası gözləyir.'];
                    if ($gz && (string)($r['sened'] ?? '') !== '') $flash[1] .= ' ' . iz_do($conn, 'qebul', ['sen' => $r['sened']], 'Qaimənin bütün mallarını qəbul: ' . $r['tedarikci'], $uid, $r['sened'])[1];
                    if ((string)($r['sened'] ?? '') !== '') { $_SESSION['al_flash'] = [(bool)$r['ok'], $flash[1]]; header('Location: anbar_alis.php?s=' . $r['sened']); exit; }
                }
            }
        }
    }
    elseif (($_POST['action'] ?? '') === 'imza') {
        if (!$isAdm) $flash = [false, 'Yalnız admin imzalaya bilər.'];
        else $flash = qm_sign($conn, (int)($_POST['id'] ?? 0), $login) ? [true, 'İmzalandı, siyahıdan çıxarıldı.'] : [false, 'Artıq imzalanıb və ya tapılmadı.'];
    }
    elseif (($_POST['action'] ?? '') === 'redd') {
        if (!$isAdm) $flash = [false, 'Yalnız admin rədd edə bilər.'];
        else $flash = qm_reject($conn, (int)($_POST['id'] ?? 0), $login) ? [true, 'Qaimə rədd edildi. Gözlənilən malları ləğv olundu, artıq qəbul edilənlər anbarda qalır.'] : [false, 'Artıq işlənib və ya tapılmadı.'];
    }
    elseif (($_POST['action'] ?? '') === 'odenis') {
        if (!$isAdm) $flash = [false, 'Yalnız admin ödəniş qeyd edə bilər.'];
        else $flash = qm_pay($conn, trim((string)($_POST['tedarikci'] ?? '')), round((float)str_replace(',', '.', (string)($_POST['mebleg'] ?? 0)), 2), mb_substr(trim((string)($_POST['qeyd'] ?? '')), 0, 240), $login, true);
    }
}

$pending = d_rows($conn, "SELECT id, tedarikci, qaime_tarix, cem, qeyd, created_at, satirlar, odenis_status, odenis_mebleg FROM qaime WHERE imza_at IS NULL AND redd_at IS NULL ORDER BY id DESC LIMIT 50");
$son = d_rows($conn, 'SELECT q.id, q.tedarikci, q.qaime_tarix, q.cem, q.created_at, q.satirlar, q.wa_status, q.imza_at, q.imzalayan, q.odenis_status, q.odenis_mebleg, u.login FROM qaime q LEFT JOIN users u ON u.id=q.user_id ORDER BY COALESCE(q.qaime_tarix, DATE(q.created_at)) DESC, q.id DESC LIMIT 25');
$sups = $isAdm ? qm_borclar($conn) : [];
$f = fn($v) => number_format((float)$v, 2, '.', ' ');
axca_layout_start('Şəkilli qaimə', 'qaime');
?>
<h1>Şəkilli qaimə</h1>
<?php if ($flash): ?><div class="card" style="border-left:4px solid <?= $flash[0] ? '#16a34a' : '#dc2626' ?>;margin-bottom:12px"><?= axca_h($flash[1]) ?><?php if ($eu = an_yeni_url('qaime')): ?><p style="margin:10px 0 0"><a class="btn" href="<?= axca_h($eu) ?>">🏷 Yeni malların QR etiketini çap et (<?= count(an_yeni()) ?>)</a></p><?php endif; ?></div><?php endif; ?>

<form method="post" enctype="multipart/form-data" class="card" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end">
  <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="action" value="upload">
  <label>Qaimənin şəkli<br><input type="file" name="foto" id="qfoto" accept="image/*" required></label>
  <?php al_form_hara($conn); ?>
  <button class="btn">Şəkli oxut və qeyd et</button>
  <span class="muted" style="font-size:13px">Mallar alışa yazılır, hər birinin QR etiketi hazır olur. Mal gələndə etiketi skan edib qəbul edirsiniz. Təchizatçıya WhatsApp gedir, admin sonra imzalayır.</span>
</form>

<?php if (!$isAdm) { axca_layout_end(); exit; } ?>
<h2 style="margin-top:18px">İmzalanmalı qaimələr (<?= count($pending) ?>)</h2>
<div class="card" style="padding:0"><div class="scroll"><table class="rt"><thead><tr><th>Tarix</th><th>Təchizatçı</th><th class="n">Cəmi</th><th>Qeyd</th><th></th></tr></thead><tbody>
<?php foreach ($pending as $p): ?>
<tr>
  <td><?= axca_h((string)($p['qaime_tarix'] ?: substr((string)$p['created_at'], 0, 10))) ?></td>
  <td><?= trim((string)$p['tedarikci']) !== '' ? axca_h((string)$p['tedarikci']) : '<span class="muted">—</span>' ?></td>
  <td class="n"><?= $p['cem'] !== null ? $f($p['cem']) : '—' ?></td>
  <td style="font-size:13px"><?= axca_h((string)($p['qeyd'] ?? '')) ?></td>
  <td><?php if ($isAdm): ?><form method="post" style="margin:0"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="action" value="imza"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="btn">✍ İmzala</button></form><form method="post" style="margin:0" onsubmit="return confirm('Bu qaimə rədd edilsin? Gözlənilən malları ləğv olunacaq, artıq qəbul edilənlər anbarda qalacaq.')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="action" value="redd"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="btn danger">❌ Rədd et</button></form><?php else: ?><span class="muted">Admin imzalayır</span><?php endif; ?></td>
</tr>
<tr><td colspan="5" style="padding:0 12px 10px;font-size:13px;line-height:1.7"><?php foreach (qm_sat_lines((array)json_decode((string)($p['satirlar'] ?? ''), true)) as $ln): ?><div><?= axca_h($ln) ?></div><?php endforeach; ?><div><b>Ödəniş:</b> <?= axca_h(qm_odenis_text($p['odenis_status'] ?? null, $p['odenis_mebleg'] ?? 0)) ?></div></td></tr>
<?php endforeach; if (!$pending): ?><tr><td colspan="5" class="muted" style="padding:12px">İmzalanmalı qaimə yoxdur.</td></tr><?php endif; ?>
</tbody></table></div></div>

<h2 style="margin-top:18px">Təchizatçılar və borc</h2><p class="muted" style="margin:0 0 8px">Şəkilli qaimələrin borcu və «Xərclər»dəki nisyə bir yerdə.</p>
<div class="card" style="padding:0"><div class="scroll"><table class="rt"><thead><tr><th>Təchizatçı</th><th class="n">Qaimə cəmi</th><th class="n">Ödənilən</th><th class="n">Qaimə borcu</th><th class="n">Nisyə (Xərclər)</th><th class="n">Ümumi borc</th></tr></thead><tbody>
<?php foreach ($sups as $s): ?>
<tr><td data-l="Təchizatçı"><b><?= axca_h($s['ad']) ?></b></td><td class="n" data-l="Qaimə cəmi"><?= $f($s['cem']) ?></td><td class="n" data-l="Ödənilən"><?= $f($s['odenen']) ?></td><td class="n" data-l="Qaimə borcu"><?= $f($s['qaime']) ?></td><td class="n" data-l="Nisyə"><?= $f($s['nisye']) ?></td><td class="n" data-l="Ümumi borc"><b class="<?= $s['cemi'] > 0.005 ? 'msg-err' : '' ?>"><?= $f($s['cemi']) ?></b></td></tr>
<?php endforeach; if (!$sups): ?><tr><td colspan="6" class="muted" style="padding:12px">Təchizatçı yoxdur.</td></tr><?php endif; ?>
</tbody></table></div></div>
<?php if ($isAdm): ?>
<form method="post" class="card" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end;margin-top:10px">
  <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="action" value="odenis">
  <label>Təchizatçı<br><input class="inp" name="tedarikci" list="sups" required></label>
  <datalist id="sups"><?php foreach ($sups as $s): ?><option value="<?= axca_h($s['ad']) ?>"><?php endforeach; ?></datalist>
  <label>Məbləğ (AZN)<br><input class="inp" name="mebleg" inputmode="decimal" required></label>
  <label>Qeyd<br><input class="inp" name="qeyd"></label>
  <button class="btn ghost">Ödəniş qeyd et (WhatsApp gedəcək)</button>
  <span class="muted" style="font-size:13px;flex-basis:100%">Əvvəl ən köhnə nisyələr bağlanır, qalanı qaimə borcundan çıxılır.</span>
</form>
<?php endif; ?>

<h2 style="margin-top:18px">Son qaimələr</h2>
<div class="card" style="padding:0"><div class="scroll"><table class="rt"><thead><tr><th>Tarix</th><th>Təchizatçı</th><th class="n">Cəmi</th><th class="n">Sətir</th><th>WhatsApp</th><th>İmza</th><th>İşçi</th></tr></thead><tbody>
<?php foreach ($son as $r): $lines = json_decode((string)($r['satirlar'] ?? ''), true); $lines = is_array($lines) ? $lines : []; ?>
<tr>
  <td><?= axca_h((string)($r['qaime_tarix'] ?: substr((string)$r['created_at'], 0, 10))) ?></td>
  <td><?= trim((string)$r['tedarikci']) !== '' ? axca_h((string)$r['tedarikci']) : '<span class="muted">—</span>' ?></td>
  <td class="n"><?= $r['cem'] !== null ? $f($r['cem']) : '—' ?></td>
  <td class="n"><?= count($lines) ?></td>
  <td><?= $r['wa_status'] === 'gonderildi' ? '<span class="pill" style="background:#e8f7ee;color:#116b35">göndərildi</span>' : ($r['wa_status'] === 'xeta' ? '<span class="msg-err">xəta</span>' : '<span class="muted">—</span>') ?></td>
  <td><?= $r['imza_at'] ? '✍ ' . axca_h((string)$r['imzalayan']) : '<span class="muted">gözləyir</span>' ?></td>
  <td><?= axca_h((string)($r['login'] ?? '')) ?></td>
</tr>
<?php if ($lines): ?><tr><td colspan="7" style="padding:0 12px 8px"><details open><summary class="muted">Sətirləri göstər</summary>
  <div style="margin:6px 0 0;font-size:13px;line-height:1.7"><?php foreach (qm_sat_lines($lines) as $ln): ?><div><?= axca_h($ln) ?></div><?php endforeach; ?><div><b>Ödəniş:</b> <?= axca_h(qm_odenis_text($r['odenis_status'] ?? null, $r['odenis_mebleg'] ?? 0)) ?></div></div>
</details></td></tr><?php endif; ?>
<?php endforeach; if (!$son): ?><tr><td colspan="7" class="muted" style="padding:12px">Hələ qaimə yoxdur.</td></tr><?php endif; ?>
</tbody></table></div></div>
<script>
(function(){var f=document.getElementById('qfoto');if(!f)return;
f.addEventListener('change',function(){var file=f.files&&f.files[0];if(!file||file.size<=1.5*1048576||!window.createImageBitmap)return;
  createImageBitmap(file).then(function(b){var k=Math.min(1,1800/Math.max(b.width,b.height));var c=document.createElement('canvas');c.width=Math.round(b.width*k);c.height=Math.round(b.height*k);c.getContext('2d').drawImage(b,0,0,c.width,c.height);
    c.toBlob(function(blob){if(!blob)return;try{var dt=new DataTransfer();dt.items.add(new File([blob],'qaime.jpg',{type:'image/jpeg'}));f.files=dt.files;}catch(e){}},'image/jpeg',0.85);}).catch(function(){});});})();
</script>
<?php axca_layout_end(); ?>
