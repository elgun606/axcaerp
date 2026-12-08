<?php
/**
 * isci_giris_foto.php - İşçinin işə girişi: YALNIZ kameradan canlı çəkilmiş şəkil (qalereya/köhnə fayl qəbul olunmur).
 * Hər çəkiliş serverdən verilən bir dəfəlik nonce (3 dəqiqə) ilə göndərilir. Gündə bir giriş qeydi.
 */
require_once __DIR__ . '/session_init.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/auth_guard.php';
require_once __DIR__ . '/inc/maas_lib.php';
date_default_timezone_set('Asia/Baku');
if (empty($_SESSION['user_id'])) { header('Location: login.php'); exit; }
$uid = (int)$_SESSION['user_id'];
mz_ensure($conn);
$conn->query("CREATE TABLE IF NOT EXISTS isci_giris_foto (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, giris_id INT NULL, yol VARCHAR(255) NOT NULL, created_at DATETIME NOT NULL, KEY (user_id), KEY (created_at)) DEFAULT CHARSET=utf8mb4");

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $nonce = (string)($_POST['nonce'] ?? '');
    $ok = $nonce !== '' && !empty($_SESSION['gf_nonce']) && hash_equals((string)$_SESSION['gf_nonce'], $nonce) && (time() - (int)($_SESSION['gf_t'] ?? 0)) <= 180;
    unset($_SESSION['gf_nonce']); // bir dəfəlik
    if (!$ok) { http_response_code(400); echo json_encode(['ok' => false, 'msg' => 'Sessiya bitib. Səhifəni yeniləyib yenidən çəkin.']); exit; }
    $f = $_FILES['foto'] ?? null;
    if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || $f['size'] > 3 * 1048576) { echo json_encode(['ok' => false, 'msg' => 'Şəkil alınmadı.']); exit; }
    $info = @getimagesize($f['tmp_name']);
    if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) { echo json_encode(['ok' => false, 'msg' => 'Yalnız şəkil qəbul olunur.']); exit; }
    $bugun = date('Y-m-d');
    $var = d_one($conn, "SELECT id FROM isci_giris_foto WHERE user_id=$uid AND DATE(created_at)='$bugun' LIMIT 1");
    if ($var) { echo json_encode(['ok' => false, 'msg' => 'Bu gün girişiniz artıq qeyd olunub.']); exit; }
    $root = __DIR__ . '/uploads/giris/';
    if (!is_dir($root)) @mkdir($root, 0775, true);
    if (!is_file($root . '.htaccess')) @file_put_contents($root . '.htaccess', "Require all denied\nDeny from all\n"); // birbaşa URL ilə açılmasın
    $dir = $root . date('Ym') . '/';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $name = date('Ymd_His') . '_' . $uid . '_' . bin2hex(random_bytes(6)) . '.jpg';
    $dst = $dir . $name;
    // Yenidən kodlaşdırma: fayl içində başqa məzmun qalmasın
    $im = $info[2] === IMAGETYPE_PNG ? @imagecreatefrompng($f['tmp_name']) : (function_exists('imagecreatefromwebp') && $info[2] === IMAGETYPE_WEBP ? @imagecreatefromwebp($f['tmp_name']) : @imagecreatefromjpeg($f['tmp_name']));
    if (!$im || !imagejpeg($im, $dst, 85)) { echo json_encode(['ok' => false, 'msg' => 'Şəkil saxlanılmadı.']); exit; }
    imagedestroy($im);
    $rel = 'uploads/giris/' . date('Ym') . '/' . $name;
    $now = date('Y-m-d H:i:s');
    $gid = 0;
    $st = $conn->prepare("INSERT INTO isci_giris_cixis (user_id, giris_vaxti, kaynak) VALUES (?, ?, 'foto')");
    if ($st) { $st->bind_param('is', $uid, $now); $st->execute(); $gid = (int)$st->insert_id; $st->close(); }
    $st = $conn->prepare('INSERT INTO isci_giris_foto (user_id, giris_id, yol, created_at) VALUES (?, ?, ?, ?)');
    $st->bind_param('iiss', $uid, $gid, $rel, $now); $st->execute(); $st->close();
    echo json_encode(['ok' => true, 'msg' => 'Giriş qeyd olundu: ' . date('H:i')]); exit;
}

$nonce = bin2hex(random_bytes(16));
$_SESSION['gf_nonce'] = $nonce; $_SESSION['gf_t'] = time();
$bu = d_one($conn, "SELECT created_at FROM isci_giris_foto WHERE user_id=$uid AND DATE(created_at)='" . date('Y-m-d') . "' LIMIT 1");
?><!DOCTYPE html>
<html lang="az"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>İşə giriş</title>
<style>
body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f1f5f9;margin:0;padding:16px;color:#0f172a}
.card{background:#fff;border-radius:14px;padding:16px;max-width:520px;margin:0 auto;box-shadow:0 2px 10px #0001}
h1{font-size:20px;margin:0 0 10px}video,canvas,img{width:100%;border-radius:10px;background:#0b1220}
.btn{display:block;width:100%;padding:14px;border:0;border-radius:10px;background:#2563eb;color:#fff;font-size:17px;font-weight:700;margin-top:10px}
.btn:disabled{background:#94a3b8}.msg{margin-top:10px;font-weight:600}.ok{color:#15803d}.err{color:#b91c1c}.muted{color:#64748b;font-size:13px}
</style></head><body>
<div class="card">
  <h1>📸 İşə giriş</h1>
  <?php if ($bu): ?>
    <p class="ok">Bu gün girişiniz qeyd olunub (<?= htmlspecialchars(substr((string)$bu['created_at'], 11, 5)) ?>).</p>
  <?php else: ?>
    <p class="muted">Şəkli yalnız bu səhifədəki kameradan çəkin. Qalereyadan şəkil yükləmək olmur.</p>
    <video id="v" autoplay playsinline muted></video>
    <canvas id="c" style="display:none"></canvas>
    <button class="btn" id="go">📷 Şəkil çək və giriş qeyd et</button>
    <div id="m" class="msg"></div>
  <?php endif; ?>
  <p class="muted"><a href="isci_hesabim.php">← Hesabıma qayıt</a></p>
</div>
<script>
(function(){
  var v=document.getElementById('v'),c=document.getElementById('c'),go=document.getElementById('go'),m=document.getElementById('m'),stream=null;
  if(!v)return;
  var nonce=<?= json_encode($nonce) ?>;
  if(!navigator.mediaDevices||!navigator.mediaDevices.getUserMedia){m.className='msg err';m.textContent='Brauzer kameraya icazə vermir (HTTPS lazımdır).';go.disabled=true;return;}
  navigator.mediaDevices.getUserMedia({video:{facingMode:'user'},audio:false}).then(function(s){stream=s;v.srcObject=s;}).catch(function(){m.className='msg err';m.textContent='Kameraya icazə verilmədi.';go.disabled=true;});
  go.onclick=function(){
    if(!v.videoWidth){m.className='msg err';m.textContent='Kamera hazır deyil, bir az gözləyin.';return;}
    c.width=v.videoWidth;c.height=v.videoHeight;c.getContext('2d').drawImage(v,0,0);
    go.disabled=true;m.className='msg';m.textContent='Göndərilir…';
    c.toBlob(function(b){
      var fd=new FormData();fd.append('foto',b,'giris.jpg');fd.append('nonce',nonce);
      fetch('isci_giris_foto.php',{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json()}).then(function(j){
        m.className='msg '+(j.ok?'ok':'err');m.textContent=j.msg;
        if(j.ok){if(stream)stream.getTracks().forEach(function(t){t.stop()});go.style.display='none';}else go.disabled=false;
      }).catch(function(){m.className='msg err';m.textContent='Şəbəkə xətası. Yenidən cəhd edin.';go.disabled=false;});
    },'image/jpeg',0.85);
  };
})();
</script>
</body></html>
