<?php
// parol_deyis.php - daxil olmuş istifadəçinin öz şifrəsini dəyişməsi
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_login();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';

$uid = (int)$_SESSION['user_id'];
$msg = ''; $ok = false;

if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals((string)$_SESSION['csrf'], (string)($_POST['csrf'] ?? ''))) {
        $msg = 'Sessiya xətası, səhifəni yeniləyin.';
    } else {
        $old = (string)($_POST['old'] ?? '');
        $new = (string)($_POST['new'] ?? '');
        $new2 = (string)($_POST['new2'] ?? '');

        $st = $conn->prepare("SELECT sifre FROM users WHERE id=? LIMIT 1");
        $st->bind_param("i", $uid);
        $st->execute();
        $row = $st->get_result()->fetch_assoc();
        $st->close();

        if (!$row || !password_verify($old, (string)$row['sifre'])) {
            $msg = 'Cari şifrə yanlışdır.';
        } elseif (strlen($new) < 6) {
            $msg = 'Yeni şifrə ən azı 6 simvol olmalıdır.';
        } elseif ($new !== $new2) {
            $msg = 'Yeni şifrələr eyni deyil.';
        } else {
            $hash = password_hash($new, PASSWORD_DEFAULT);
            $up = $conn->prepare("UPDATE users SET sifre=? WHERE id=?");
            $up->bind_param("si", $hash, $uid);
            $up->execute();
            $up->close();
            $ok = true;
            $msg = 'Şifrə dəyişdirildi.';
        }
    }
}
axca_layout_start('Şifrəni dəyiş', '');
?>
<h1>Şifrəni dəyiş</h1>
<form method="post" class="card formbox" style="margin-top:12px">
<?php if ($msg): ?><p class="<?= $ok ? 'msg-ok' : 'msg-err' ?>"><?= axca_h($msg) ?></p><?php endif; ?>
<input type="hidden" name="csrf" value="<?= axca_h($_SESSION['csrf']) ?>">
<label>Cari şifrə<input type="password" name="old" required autocomplete="current-password"></label>
<label>Yeni şifrə<input type="password" name="new" required autocomplete="new-password"></label>
<label>Yeni şifrə (təkrar)<input type="password" name="new2" required autocomplete="new-password"></label>
<button type="submit">Dəyiş</button>
</form>
<?php axca_layout_end();
