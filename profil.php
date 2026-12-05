<?php
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_login();
require_once __DIR__ . '/inc/layout.php';
axca_layout_start('Profil', '');
?>
<h1>Profil</h1>
<div class="card formbox" style="margin-top:12px">
  <p><b>Login:</b> <?= axca_h($_SESSION['login'] ?? '-') ?></p>
  <p><b>Rol:</b> <?= axca_h($_SESSION['rol'] ?? '-') ?></p>
  <p><a href="parol_deyis.php">Şifrəni dəyiş</a></p>
</div>
<?php axca_layout_end();
