<?php
/**
 * inc/auth_login.php - giris meqtiqi TEK yerde.
 * Rol -> acilis sehifesi: yalniz movcud sehifeler siyahiya elave olunur.
 */
function axca_role_home(string $rol): string {
    static $map = [
        'admin'      => 'admin.php',
        'superadmin' => 'admin.php',
        // yeni modullar elave olunduqca bura yazilir
    ];
    if (isset($map[$rol])) return $map[$rol]; require_once __DIR__ . '/izn_lib.php'; return in_array(iz_norm($rol), array_map('iz_norm', IZ_ROL), true) ? 'anbar_qr.php' : 'tapshiriqlar.php';
}

function axca_redirect_by_role(string $rol): void {
    // QR etiket oxudulub, amma giriş yox idi: girişdən sonra həmin mala qayıt
    $n = (string)($_SESSION['giris_sonra'] ?? '');
    if ($n !== '' && preg_match('~^/(anbar_qr\.php\?k=[MQD]-\d{1,8}(&a=\d{1,9})?|qr\.php\?k=[A-Z]{1,2}-\d{1,9}(-\d{1,4})?)$~', $n)) { unset($_SESSION['giris_sonra']); header('Location: ' . $n); exit; }
    header('Location: ' . axca_role_home($rol));
    exit;
}

/** Uğurlu olsa yonlendirir (qayitmir), sehv olsa xeta metnini qaytarir. */
function axca_try_login(mysqli $conn, string $login, string $sifre): string {
    if ($login === '' || $sifre === '') return 'Login və şifrə boş ola bilməz.';

    $stmt = $conn->prepare("SELECT id, login, sifre, rol FROM users WHERE login = ? LIMIT 1");
    if (!$stmt) return 'Sistem xətası. Bir az sonra yenidən cəhd edin.';
    $stmt->bind_param('s', $login);
    $stmt->execute();
    $res  = $stmt->get_result();
    $user = $res ? $res->fetch_assoc() : null;
    $stmt->close();

    if (!$user || !password_verify($sifre, (string)$user['sifre'])) {
        return 'Login və ya şifrə səhvdir.';
    }

    session_regenerate_id(true);
    $_SESSION['user_id']    = (int)$user['id'];
    $_SESSION['login']      = (string)$user['login'];
    $_SESSION['rol']        = (string)$user['rol'];
    $_SESSION['created_at'] = time();
    session_write_close();
    axca_redirect_by_role((string)$user['rol']);
    return '';
}
