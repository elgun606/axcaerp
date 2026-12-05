<?php
ob_start();
require_once __DIR__ . '/session_init.php';
require 'db.php';
require_once __DIR__ . '/inc/auth_login.php';

$error = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $error = axca_try_login($conn, trim($_POST['login'] ?? ''), trim($_POST['sifre'] ?? ''));
}
?>
<!DOCTYPE html>
<html lang="az">
<head>
<meta charset="UTF-8">
<title>Giriş</title>
<style>
    body { font-family: Arial; background:#f5f5f5; }
    .box {
        width: 330px; margin: 80px auto; background: #fff;
        padding: 20px; border-radius: 6px; box-shadow: 0 0 6px rgba(0,0,0,0.2);
    }
    input { width: 100%; padding: 8px; margin-top: 8px; }
    button { width: 100%; padding: 8px; margin-top: 10px; background:#007bff; color:white; border:none; cursor:pointer; }
    button:hover { opacity: .85; }
    .error {
        margin-top:10px; background:#ffcaca; padding:8px;
        border:1px solid #ff6d6d; border-radius:4px;
        text-align:center;
    }
</style>
</head>
<body>

<div class="box">
    <h2>Giriş</h2>

    <?php if ($error !== ""): ?>
        <div class="error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <form method="POST" action="login.php">
        <input type="text" name="login" placeholder="Login" required>
        <input type="password" name="sifre" placeholder="Şifrə" required>
        <button type="submit">Daxil ol</button>
    </form>
</div>

</body>
</html>
