<?php
// Bütün səhifələr üçün TƏK sessiya qaydası (ömür: 7 gün).
// Əvvəl səhifələrin çoxu sadə session_start() çağırırdı: serverdə sessiya ömrü qısa qalırdı
// və istifadəçi təsadüfi çıxarılırdı. İndi hamısı bu fayldan keçir.
if (!defined('AXCA_SESSION_TTL')) define('AXCA_SESSION_TTL', 60 * 60 * 24 * 7);

if (session_status() === PHP_SESSION_NONE) {
    // ✅ HTTPS-i düzgün tap (proxy/Cloudflare/Hostinger üçün)
    $is_https =
      (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
      || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
      || (!empty($_SERVER['HTTP_CF_VISITOR']) && strpos($_SERVER['HTTP_CF_VISITOR'], 'https') !== false)
      || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443);

    ini_set('session.gc_maxlifetime', (string)AXCA_SESSION_TTL);
    ini_set('session.cookie_lifetime', (string)AXCA_SESSION_TTL);

    session_set_cookie_params([
        'lifetime' => AXCA_SESSION_TTL,
        'path'     => '/',
        // domain boş qalsın
        'secure'   => $is_https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();

    // 7 gündən köhnə girişi bitir (created_at giriş zamanı yazılır)
    if (isset($_SESSION['created_at']) && (time() - (int)$_SESSION['created_at'] > AXCA_SESSION_TTL)) {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], '', $p['secure'], $p['httponly']);
        }
        session_destroy();
        session_start();
    }
}
