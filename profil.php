<?php
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_login();
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="az"><head><meta charset="UTF-8"><title>Profil</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>body{font-family:Arial;background:#eef1f5;padding:20px}.box{background:#fff;max-width:380px;margin:auto;padding:20px;border-radius:8px}
a.btn{display:inline-block;margin:8px 8px 0 0;padding:10px 14px;background:#1565c0;color:#fff;border-radius:6px;text-decoration:none}</style></head>
<body><div class="box">
<h3>Profil</h3>
<p><b>Login:</b> <?= $h($_SESSION['login'] ?? '-') ?></p>
<p><b>Rol:</b> <?= $h($_SESSION['rol'] ?? '-') ?></p>
<a class="btn" href="logout.php" style="background:#777">Çıxış</a>
</div></body></html>
