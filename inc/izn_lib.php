<?php
declare(strict_types=1);
/**
 * inc/izn_lib.php - anbarın icazələri və təsdiq növbəsi.
 *  - «Anbarçı» rolu: alış, etiket, qəbul, sayım, ustalara təhvil. Maaş, xərc və başqa bölmələri görmür.
 *  - «Anbar təsdiqi» rolu (və adminlər): həssas əməliyyatları birbaşa edir və anbarçının göndərdiklərini təsdiqləyir.
 *  - anbar_tesdiq: gözləyən əməliyyat. Təsdiq olunana qədər qalıq və pul dəyişmir.
 */
require_once __DIR__ . '/dash_lib.php';

const IZ_ROL = ['Anbarçı', 'Anbar təsdiqi'];
/** açar => [ad, standart olaraq təsdiq istəyir] */
const IZ_NOV = [
    'duzelis' => ['Alışın sayını və ya qiymətini düzəltmək', 1], 'legv' => ['Alışı və ya gəlməyən malı ləğv etmək', 1], 'artiq' => ['Yazılandan artıq gələn malı qəbul etmək', 1],
    'geri' => ['Qəbulu geri almaq', 1], 'el' => ['Alışsız əl ilə giriş və çıxış', 1], 'sayim' => ['Sayımı bitirib qalığı düzəltmək', 1],
    'qebul' => ['Gələn malı adi qəbul etmək', 0], 'ver' => ['Ustaya aksesuar vermək', 0], 'qay' => ['Ustadan qayıdan aksesuarı götürmək', 0],
];

function iz_ensure(mysqli $c): void {
    static $d = false; if ($d) return; $d = true;
    $c->query("CREATE TABLE IF NOT EXISTS anbar_tesdiq (id INT AUTO_INCREMENT PRIMARY KEY, nov VARCHAR(12) NOT NULL, acar VARCHAR(40) NOT NULL DEFAULT '', data TEXT NOT NULL, metn VARCHAR(500) NOT NULL, user_id INT NOT NULL, tarix DATETIME NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'gozleyir', qerar_uid INT NULL, qerar_at DATETIME NULL, netice VARCHAR(500) NOT NULL DEFAULT '', KEY s (status), KEY a (acar)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS anbar_ayar (k VARCHAR(30) PRIMARY KEY, v VARCHAR(100) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
function iz_ayar(mysqli $c, string $k, string $def): string { iz_ensure($c); $r = d_one($c, "SELECT v FROM anbar_ayar WHERE k='" . $c->real_escape_string($k) . "'"); return $r ? (string)$r['v'] : $def; }
function iz_ayar_yaz(mysqli $c, string $k, string $v): void { iz_ensure($c); $st = $c->prepare('REPLACE INTO anbar_ayar (k, v) VALUES (?, ?)'); $st->bind_param('ss', $k, $v); $st->execute(); $st->close(); }

function iz_norm(string $r): string { $r = str_replace(["\u{0307}", 'İ', 'I', 'ı'], ['', 'i', 'i', 'i'], $r); return trim((string)preg_replace('/\s+/u', ' ', mb_strtolower($r, 'UTF-8'))); }
/** İstifadəçinin anbar icazəsi: ['anbar' => işləyə bilir, 'tesdiq' => təsdiqləyə bilir, 'admin' => admindir] */
function iz_perm(mysqli $c, int $uid): array {
    static $m = []; if (isset($m[$uid])) return $m[$uid]; $r = [];
    if ($uid > 0) {
        $r[] = iz_norm((string)(d_one($c, "SELECT rol FROM users WHERE id=$uid")['rol'] ?? ''));
        if (d_table($c, 'user_roles') && d_col($c, 'user_roles', 'user_id')) foreach (d_rows($c, "SELECT rol FROM user_roles WHERE user_id=$uid") as $x) $r[] = iz_norm((string)$x['rol']);
    }
    $a = (bool)array_intersect(['admin', 'superadmin'], $r); $t = $a || in_array(iz_norm(IZ_ROL[1]), $r, true);
    return $m[$uid] = ['anbar' => $t || in_array(iz_norm(IZ_ROL[0]), $r, true), 'tesdiq' => $t, 'admin' => $a];
}
/** Anbar səhifələrinin girişi (axca_require_login-dən sonra). */
function iz_require(mysqli $c, string $mode = 'redirect', string $ne = 'anbar'): array {
    $p = iz_perm($c, (int)($_SESSION['user_id'] ?? 0)); if (!$p[$ne]) { if ($mode === 'redirect') { header('Location: ' . (($_SESSION['user_id'] ?? 0) ? 'usta_aksesuar.php' : '/login.php')); exit; } axca_guard_deny($mode, 403, 'İcazə yoxdur.'); }
    return $p;
}
/** Təsdiq verə bilənlər */
function iz_approvers(mysqli $c): array { $o = []; foreach (d_rows($c, 'SELECT id FROM users') as $u) if (iz_perm($c, (int)$u['id'])['tesdiq']) $o[] = (int)$u['id']; return $o; }
function iz_ad(mysqli $c, int $uid): string { static $m = null; if ($m === null) { $m = []; foreach (d_rows($c, 'SELECT id, login' . (d_col($c, 'users', 'gorunen_ad') ? ', gorunen_ad' : '') . ' FROM users') as $r) $m[(int)$r['id']] = trim((string)($r['gorunen_ad'] ?? '')) ?: (string)$r['login']; } return $uid > 0 ? ($m[$uid] ?? 'İstifadəçi ' . $uid) : ''; }
function iz_bildir(mysqli $c, array $ids, string $title, string $body, string $link): void {
    if (!$ids || !d_table($c, 'admin_notifications')) return; $st = $c->prepare("INSERT INTO admin_notifications (type, title, body, link, to_user_id) VALUES ('anbar', ?, ?, ?, ?)"); if (!$st) return;
    foreach (array_unique(array_map('intval', $ids)) as $i) { $st->bind_param('sssi', $title, $body, $link, $i); $st->execute(); } $st->close();
}

function iz_lazim(mysqli $c, string $nov, int $uid): bool { if (iz_perm($c, $uid)['tesdiq']) return false; return iz_ayar($c, 't_' . $nov, (string)(IZ_NOV[$nov][1] ?? 1)) === '1'; }
/** Əməliyyatı icra et və ya (icazə yoxdursa) təsdiqə göndər. $acar — alışın nömrəsi. Qaytarır [ok, mesaj, gözləyir?] */
function iz_do(mysqli $c, string $nov, array $d, string $metn, int $uid, string $acar = ''): array {
    if (!iz_lazim($c, $nov, $uid)) { $r = iz_run($c, $nov, $d, $uid); return [(bool)$r[0], (string)$r[1], false]; }
    $j = json_encode($d, JSON_UNESCAPED_UNICODE); $metn = mb_substr($metn, 0, 500); $e = $c->real_escape_string($j);
    if (d_one($c, "SELECT id FROM anbar_tesdiq WHERE nov='$nov' AND status='gozleyir' AND data='$e'")) return [false, 'Bu, artıq təsdiq gözləyir.', true];
    $st = $c->prepare('INSERT INTO anbar_tesdiq (nov, acar, data, metn, user_id, tarix) VALUES (?, ?, ?, ?, ?, NOW())'); $st->bind_param('ssssi', $nov, $acar, $j, $metn, $uid); $st->execute(); $st->close();
    iz_bildir($c, iz_approvers($c), 'Anbar təsdiqi gözləyir', iz_ad($c, $uid) . ': ' . $metn, 'anbar_tesdiq.php');
    try { require_once __DIR__ . '/tg_lib.php'; $g = tg_cfg(); if ($g['token'] !== '' && $g['chat'] !== '') tg_send($g['chat'], '🔔 Anbar təsdiqi gözləyir (' . iz_ad($c, $uid) . "):\n" . $metn); } catch (Throwable $x) { }
    return [true, 'Təsdiqə göndərildi: ' . $metn, true];
}
/** Saxlanmış əməliyyatın icrası. */
function iz_run(mysqli $c, string $nov, array $d, int $uid): array {
    require_once __DIR__ . '/anbar_qr_lib.php'; require_once __DIR__ . '/usta_lib.php'; $id = (int)($d['id'] ?? 0); $q = (float)($d['q'] ?? 0); $pul = (string)($d['pul'] ?? '');
    switch ($nov) {
        case 'qebul': case 'artiq': return isset($d['sen']) ? al_receive_all($c, (string)$d['sen'], $uid) : al_receive($c, $id, $q, (string)$d['yer'], (int)$d['oid'], $uid, (int)($d['usta'] ?? 0), $nov === 'artiq');
        case 'geri': return al_undo($c, $id, $uid);
        case 'duzelis': return al_edit($c, $id, $q, (float)$d['f'], $pul);
        case 'legv': return isset($d['sen']) ? al_cancel($c, (string)$d['sen'], $pul) : al_close($c, $id, $pul);
        case 'el': return an_move($c, (string)$d['kod'], (int)$d['d'], $q, $uid);
        case 'sayim': return an_say_finish($c, $id, !empty($d['miss']), $uid);
        case 'ver': return us_ver($c, (int)$d['usta'], (int)$d['oid'], (array)$d['L'], $uid);
        case 'qay': return isset($d['tid']) ? us_qay_cavab($c, (int)$d['tid'], $q, $uid) : us_qay($c, (int)$d['usta'], (int)$d['oid'], (int)$d['mid'], $q, (string)$d['sebeb'], $uid, true);
    }
    return [false, 'Tanınmayan əməliyyat.'];
}
/** Təsdiqləyənin qərarı. */
function iz_qerar(mysqli $c, int $id, bool $ok, string $qeyd, int $uid): array {
    iz_ensure($c); if (!iz_perm($c, $uid)['tesdiq']) return [false, 'Təsdiq icazəniz yoxdur.'];
    $r = d_one($c, "SELECT * FROM anbar_tesdiq WHERE id=$id"); $c->query("UPDATE anbar_tesdiq SET status='" . ($ok ? 'icra' : 'redd') . "', qerar_uid=$uid, qerar_at=NOW() WHERE id=$id AND status='gozleyir'"); if (!$r || $c->affected_rows < 1) return [false, 'Buna artıq qərar verilib.'];
    $m = 'Rədd edildi.' . ($qeyd !== '' ? ' ' . $qeyd : '');
    if ($ok) { try { [$g, $m] = iz_run($c, (string)$r['nov'], (array)json_decode((string)$r['data'], true), (int)$r['user_id']); } catch (Throwable $e) { $g = false; $m = $e->getMessage(); } if (!$g) { $c->query("UPDATE anbar_tesdiq SET status='gozleyir', qerar_uid=NULL, qerar_at=NULL WHERE id=$id"); return [false, 'İcra olunmadı: ' . $m]; } }
    $m = mb_substr((string)$m, 0, 500); $s = $ok ? 'tesdiq' : 'redd'; $st = $c->prepare('UPDATE anbar_tesdiq SET status=?, netice=? WHERE id=?'); $st->bind_param('ssi', $s, $m, $id); $st->execute(); $st->close();
    iz_bildir($c, [(int)$r['user_id']], $ok ? 'Təsdiqləndi' : 'Rədd edildi', $r['metn'] . ($ok ? '' : ($qeyd !== '' ? ' Səbəb: ' . $qeyd : '')), 'anbar_alis.php'); return [true, ($ok ? 'Təsdiqləndi. ' : '') . $m];
}
function iz_say(mysqli $c): int { iz_ensure($c); return (int)(d_one($c, "SELECT COUNT(*) n FROM anbar_tesdiq WHERE status='gozleyir'")['n'] ?? 0); }
