<?php
/** qaime.php - Şəkilli qaimə: şəkil yüklə → AI oxusun → yoxla → təsdiqlə → anbara giriş. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/qaime_lib.php';
qm_ensure($conn); an_ensure($conn);
$uid = (int)($_SESSION['user_id'] ?? 0);
$flash = null; $draft = $_SESSION['qm_draft'] ?? null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $maxPost = (int)(ini_get('post_max_size') ?: 0);
    if (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) { $flash = [false, 'Şəkil serverin limitindən böyükdür. Şəkli kiçildib yenidən yükləyin (təxminən 2 MB-a qədər).']; }
    elseif (!axca_csrf_ok($_POST['csrf'] ?? '')) { $flash = [false, 'Sessiya yenilənib, yenidən cəhd edin.']; }
    elseif (($_POST['action'] ?? '') === 'upload') {
        $f = $_FILES['foto'] ?? null;
        $info = ($f && ($f['error'] ?? 1) === UPLOAD_ERR_OK && $f['size'] <= 8 * 1048576) ? @getimagesize($f['tmp_name']) : false;
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) $flash = [false, 'Yalnız JPG, PNG və ya WEBP şəkil (8 MB-a qədər).'];
        else {
            $mime = $info['mime'];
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
                    $d = $res['data'];
                    $draft = ['yol' => 'uploads/qaime/' . $name, 'tedarikci' => trim((string)($d['tedarikci'] ?? '')), 'tarix' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($d['tarix'] ?? '')) ? $d['tarix'] : date('Y-m-d'),
                        'cem' => isset($d['cem']) && is_numeric($d['cem']) ? (float)$d['cem'] : null, 'rows' => qm_rows($conn, $d['satirlar'])];
                    $_SESSION['qm_draft'] = $draft;
                    $flash = [true, 'Qaimə oxundu. Aşağıda yoxlayın və təsdiqləyin.'];
                }
            }
        }
    }
    elseif (($_POST['action'] ?? '') === 'confirm' && $draft) {
        $ted = trim((string)($_POST['tedarikci'] ?? $draft['tedarikci']));
        $sel = $_POST['row'] ?? [];
        $rows = [];
        foreach ($draft['rows'] as $r) {
            $p = $sel[$r['i']] ?? [];
            $mq = (float)str_replace(',', '.', (string)($p['miqdar'] ?? 0));
            $mid = (string)($p['mid'] ?? '0');
            $olcu = mb_substr(trim((string)($p['olcu'] ?? $r['olcu'] ?? '')), 0, 60);
            if ($mid === 'new') { // anbarda yoxdur: yeni material kimi yarat (eyni ad + ölçü varsa onu istifadə et)
                $vahid = mb_substr(trim((string)$r['vahid']) ?: 'ədəd', 0, 20); $ad = mb_substr(trim((string)$r['ad']), 0, 160);
                $ex = $ad !== '' ? d_one($conn, "SELECT id FROM materiallar WHERE ad='" . $conn->real_escape_string($ad) . "' AND COALESCE(olcu,'')='" . $conn->real_escape_string($olcu) . "' LIMIT 1") : null;
                if ($ex) $mid = (string)$ex['id'];
                elseif ($ad !== '') { $stt = $conn->prepare('INSERT INTO materiallar (ad, olcu, vahid, stok_say, limit_say) VALUES (?, ?, ?, 0, 0)'); $stt->bind_param('sss', $ad, $olcu, $vahid); $stt->execute(); $mid = (string)$stt->insert_id; $stt->close(); }
                else $mid = '0';
            }
            $rows[] = ['ad' => $r['ad'], 'olcu' => $olcu, 'mid' => (int)$mid, 'miqdar' => ($mq > 0 && floor($mq) == $mq) ? (int)$mq : 0]; // kəsr miqdar yazılmır
        }
        [$ok, $err] = qm_apply($conn, $uid, $ted, $rows);
        $st = $conn->prepare("INSERT INTO qaime (user_id, tedarikci, qaime_tarix, cem, yol, status, satirlar, created_at) VALUES (?,?,?,?,?,'tesdiq',?,NOW())");
        $json = json_encode($rows, JSON_UNESCAPED_UNICODE); $tar = $draft['tarix']; $cem = $draft['cem']; $yol = $draft['yol'];
        $st->bind_param('issdss', $uid, $ted, $tar, $cem, $yol, $json); $st->execute(); $st->close();
        unset($_SESSION['qm_draft']); $draft = null;
        $flash = [empty($err), "Anbara yazıldı: $ok sətir." . ($err ? ' Yazılmayanlar: ' . implode(' ', $err) : '')];
    }
    elseif (($_POST['action'] ?? '') === 'cancel') { unset($_SESSION['qm_draft']); $draft = null; $flash = [true, 'Ləğv edildi.']; }
}

$mats = d_rows($conn, 'SELECT id, ad, olcu, vahid FROM materiallar ORDER BY ad, olcu');
$son = d_rows($conn, 'SELECT q.id, q.tedarikci, q.qaime_tarix, q.cem, q.created_at, q.satirlar, u.login FROM qaime q LEFT JOIN users u ON u.id=q.user_id ORDER BY COALESCE(q.qaime_tarix, DATE(q.created_at)) DESC, q.id DESC LIMIT 20');
axca_layout_start('Şəkilli qaimə', 'qaime');
?>
<h1>Şəkilli qaimə</h1>
<?php if ($flash): ?><div class="card" style="border-left:4px solid <?= $flash[0] ? '#16a34a' : '#dc2626' ?>;margin-bottom:12px"><?= axca_h($flash[1]) ?></div><?php endif; ?>

<?php if (!$draft): ?>
<form method="post" enctype="multipart/form-data" class="card" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end">
  <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="action" value="upload">
  <label>Qaimənin şəkli<br><input type="file" name="foto" id="qfoto" accept="image/*" required></label>
  <button class="btn">Şəkli oxut</button>
  <span class="muted" style="font-size:13px">AI şəkildən mal siyahısını oxuyur. Siz yoxlayıb təsdiqləyənə qədər anbara heç nə yazılmır.</span>
</form>
<?php else: ?>
<form method="post" class="card" style="margin-top:12px">
  <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="action" value="confirm">
  <div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:10px">
    <label>Təchizatçı / mağaza<br><input class="inp" name="tedarikci" value="<?= axca_h($draft['tedarikci']) ?>"></label>
    <div><div class="muted">Tarix</div><b><?= axca_h($draft['tarix']) ?></b></div>
    <div><div class="muted">Qaimə cəmi (şəkildən)</div><b><?= $draft['cem'] !== null ? number_format($draft['cem'], 2, '.', ' ') . ' AZN' : '—' ?></b></div>
  </div>
  <div class="scroll"><table class="rt"><thead><tr><th>Şəkildəki ad</th><th>Ölçü</th><th class="n">Miqdar</th><th>Vahid</th><th class="n">Qiymət</th><th>Anbardakı material</th></tr></thead><tbody>
  <?php foreach ($draft['rows'] as $r): ?>
    <tr>
      <td><?= axca_h($r['ad']) ?></td>
      <td><input class="inp" style="width:110px" name="row[<?= (int)$r['i'] ?>][olcu]" value="<?= axca_h((string)$r['olcu']) ?>" placeholder="məs. 120x60"></td>
      <td class="n"><input class="inp" style="width:90px" name="row[<?= (int)$r['i'] ?>][miqdar]" value="<?= axca_h((string)$r['miqdar']) ?>"><?= $r['tam'] ? '' : ' <span class="msg-err">tam ədəd deyil</span>' ?></td>
      <td><?= axca_h($r['vahid']) ?></td>
      <td class="n"><?= $r['qiymet'] !== null ? axca_h((string)$r['qiymet']) : '—' ?></td>
      <td><select class="inp" name="row[<?= (int)$r['i'] ?>][mid]"><option value="0">— seçin (yazılmayacaq) —</option><option value="new" <?= empty($r['mid']) && $r['ad'] !== '' ? 'selected' : '' ?>>+ Yeni material kimi əlavə et</option>
        <?php foreach ($mats as $m): ?><option value="<?= (int)$m['id'] ?>" <?= (int)($r['mid'] ?? 0) === (int)$m['id'] ? 'selected' : '' ?>><?= axca_h($m['ad']) ?><?= trim((string)($m['olcu'] ?? '')) !== '' ? ' — ' . axca_h($m['olcu']) : '' ?></option><?php endforeach; ?></select></td>
    </tr>
  <?php endforeach; if (!$draft['rows']): ?><tr><td colspan="5" class="muted">Şəkildə sətir tapılmadı.</td></tr><?php endif; ?>
  </tbody></table></div>
  <div style="margin-top:12px;display:flex;gap:10px"><button class="btn" name="action" value="confirm">✔ Təsdiqlə və anbara yaz</button><button class="btn ghost" name="action" value="cancel">Ləğv et</button></div>
</form>
<?php endif; ?>

<h2 style="margin-top:18px">Son qaimələr</h2>
<div class="card" style="padding:0"><div class="scroll"><table class="rt"><thead><tr><th>Tarix</th><th>Təchizatçı</th><th class="n">Cəmi</th><th class="n">Sətir</th><th>İşçi</th></tr></thead><tbody>
<?php foreach ($son as $r): $lines = json_decode((string)($r['satirlar'] ?? ''), true); $lines = is_array($lines) ? $lines : []; ?>
<tr>
  <td><?= axca_h((string)($r['qaime_tarix'] ?: substr((string)$r['created_at'], 0, 10))) ?></td>
  <td><?= trim((string)$r['tedarikci']) !== '' ? axca_h((string)$r['tedarikci']) : '<span class="muted">—</span>' ?></td>
  <td class="n"><?= $r['cem'] !== null ? number_format((float)$r['cem'], 2, '.', ' ') : '—' ?></td>
  <td class="n"><?= count($lines) ?></td>
  <td><?= axca_h((string)($r['login'] ?? '')) ?></td>
</tr>
<?php if ($lines): ?><tr><td colspan="5" style="padding:0 12px 8px"><details><summary class="muted">Sətirləri göstər</summary>
  <ul style="margin:6px 0 0;padding-left:18px;font-size:13px"><?php foreach ($lines as $ln): ?><li><?= axca_h((string)($ln['ad'] ?? '')) ?><?= trim((string)($ln['olcu'] ?? '')) !== '' ? ' · ' . axca_h((string)$ln['olcu']) : '' ?> — <?= axca_h((string)($ln['miqdar'] ?? '')) ?> <?= axca_h((string)($ln['vahid'] ?? '')) ?></li><?php endforeach; ?></ul>
</details></td></tr><?php endif; ?>
<?php endforeach; if (!$son): ?><tr><td colspan="5" class="muted" style="padding:12px">Hələ qaimə yoxdur.</td></tr><?php endif; ?>
</tbody></table></div></div>
<script>
(function(){var f=document.getElementById('qfoto');if(!f)return;
f.addEventListener('change',function(){var file=f.files&&f.files[0];if(!file||file.size<=1.5*1048576||!window.createImageBitmap)return;
  createImageBitmap(file).then(function(b){var k=Math.min(1,1800/Math.max(b.width,b.height));var c=document.createElement('canvas');c.width=Math.round(b.width*k);c.height=Math.round(b.height*k);c.getContext('2d').drawImage(b,0,0,c.width,c.height);
    c.toBlob(function(blob){if(!blob)return;try{var dt=new DataTransfer();dt.items.add(new File([blob],'qaime.jpg',{type:'image/jpeg'}));f.files=dt.files;}catch(e){}},'image/jpeg',0.85);}).catch(function(){});});})();
</script>
<?php axca_layout_end(); ?>
