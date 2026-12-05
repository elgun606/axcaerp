<?php
declare(strict_types=1);

/**
 * inc/auth_guard.php
 * Giriş (login) və admin yoxlaması üçün ümumi köməkçi.
 *
 * İstifadə:
 *   require_once __DIR__ . '/inc/auth_guard.php';
 *   axca_require_login();            // səhifə: login.php-yə yönləndirir
 *   axca_require_login('json');      // ajax: 401 JSON qaytarır
 *   axca_require_admin();            // yalnız rol=admin
 */

function axca_guard_session(): void {
    if (session_status() === PHP_SESSION_NONE) {
        require_once __DIR__ . '/../session_init.php';
    }
}

function axca_guard_deny(string $mode, int $code, string $msg): void {
    if ($mode === 'json') {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'ok' => false, 'status' => 'error', 'message' => $msg, 'msg' => $msg], JSON_UNESCAPED_UNICODE);
    } elseif ($mode === 'text') {
        http_response_code($code);
        echo $msg;
    } else {
        header('Location: /login.php');
    }
    exit;
}

function axca_require_login(string $mode = 'redirect'): void {
    axca_guard_session();
    if (empty($_SESSION['user_id'])) {
        axca_guard_deny($mode, 401, 'Giriş tələb olunur.');
    }
}

function axca_require_admin(string $mode = 'redirect'): void {
    axca_guard_session();
    if (empty($_SESSION['user_id'])) {
        axca_guard_deny($mode, 401, 'Giriş tələb olunur.');
    }
    if (($_SESSION['rol'] ?? '') !== 'admin') {
        axca_guard_deny($mode, 403, 'İcazə yoxdur.');
    }
}

/** Yüklənən faylın uzantısını ağ siyahı ilə yoxlayır. Uyğun deyilsə '' qaytarır. */
function axca_safe_ext(string $filename, array $allowed = ['jpg','jpeg','png','webp','gif','pdf']): string {
    $ext = strtolower((string)pathinfo($filename, PATHINFO_EXTENSION));
    return in_array($ext, $allowed, true) ? $ext : '';
}

/** Admin və ya superadmin tələb edir (hələlik sifariş/dashboard səhifələri üçün). */
function axca_require_staff(string $mode = 'redirect'): void {
    axca_guard_session();
    if (empty($_SESSION['user_id'])) {
        axca_guard_deny($mode, 401, 'Giriş tələb olunur.');
    }
    if (!in_array((string)($_SESSION['rol'] ?? ''), ['admin', 'superadmin'], true)) {
        axca_guard_deny($mode, 403, 'İcazə yoxdur.');
    }
}

/** CSRF token (sessiyada saxlanır). */
function axca_csrf(): string {
    axca_guard_session();
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return (string)$_SESSION['csrf'];
}

function axca_csrf_ok(?string $t): bool {
    axca_guard_session();
    return !empty($_SESSION['csrf']) && is_string($t) && hash_equals((string)$_SESSION['csrf'], $t);
}
