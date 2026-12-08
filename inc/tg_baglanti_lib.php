<?php
/**
 * Telegram: işçi hesablarının bağlanması.
 * Admin istifadəçi üçün bir dəfəlik 6 rəqəmli kod yaradır (15 dəqiqə etibarlıdır).
 * İşçi botla şəxsi söhbətində həmin kodu yazanda Telegram söhbəti həmin istifadəçiyə bağlanır.
 */

function tgb_ensure(mysqli $c): void {
    static $done = false; if ($done) return; $done = true;
    $c->query("CREATE TABLE IF NOT EXISTS tg_baglanti (
        chat_id VARCHAR(32) NOT NULL PRIMARY KEY,
        user_id INT NOT NULL,
        ad VARCHAR(120) NOT NULL DEFAULT '',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_user (user_id)) DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS tg_kod (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        kod VARCHAR(10) NOT NULL,
        bitir DATETIME NOT NULL,
        KEY (kod)) DEFAULT CHARSET=utf8mb4");
}

/** Istifadəçi üçün yeni kod yaradır; köhnə kodları silir. */
function tgb_kod_yarat(mysqli $c, int $uid): string {
    tgb_ensure($c);
    $kod = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $c->query("DELETE FROM tg_kod WHERE user_id=$uid OR bitir < NOW()");
    $st = $c->prepare('INSERT INTO tg_kod (user_id, kod, bitir) VALUES (?, ?, NOW() + INTERVAL 15 MINUTE)');
    $st->bind_param('is', $uid, $kod);
    $st->execute(); $st->close();
    return $kod;
}

/** İstifadəçinin bağlı Telegram adı (yoxdursa null). */
function tgb_bagli_ad(mysqli $c, int $uid): ?string {
    tgb_ensure($c);
    $st = $c->prepare('SELECT ad FROM tg_baglanti WHERE user_id=? LIMIT 1');
    $st->bind_param('i', $uid); $st->execute();
    $r = $st->get_result()->fetch_assoc(); $st->close();
    if (!$r) return null;
    return (string)($r['ad'] !== '' ? $r['ad'] : 'Telegram');
}

/** İstifadəçinin bağlantısını silir. */
function tgb_unlink(mysqli $c, int $uid): void {
    tgb_ensure($c);
    $st = $c->prepare('DELETE FROM tg_baglanti WHERE user_id=?');
    $st->bind_param('i', $uid); $st->execute(); $st->close();
}

/** Söhbətə bağlı istifadəçinin login-i (yoxdursa null). */
function tgb_user_by_chat(mysqli $c, string $chatId): ?array {
    tgb_ensure($c);
    $st = $c->prepare('SELECT u.id, u.login, u.rol FROM tg_baglanti b JOIN users u ON u.id = b.user_id WHERE b.chat_id = ? LIMIT 1');
    $st->bind_param('s', $chatId); $st->execute();
    $r = $st->get_result()->fetch_assoc(); $st->close();
    return $r ?: null;
}

/**
 * Mesaj 6 rəqəmli etibarlı koddursa söhbəti istifadəçiyə bağlayır.
 * Qaytarır: bağlanmış istifadəçinin login-i, və ya null (kod deyil/vaxtı keçib).
 */
function tgb_try_link(mysqli $c, string $chatId, string $text, string $tgAd): ?string {
    tgb_ensure($c);
    if (!preg_match('/^(?:\/start\s+)?(\d{6})$/', trim($text), $m)) return null;
    $kod = $m[1];
    $st = $c->prepare('SELECT user_id FROM tg_kod WHERE kod = ? AND bitir > NOW() ORDER BY id DESC LIMIT 1');
    $st->bind_param('s', $kod); $st->execute();
    $r = $st->get_result()->fetch_assoc(); $st->close();
    if (!$r) return null;
    $uid = (int)$r['user_id'];

    $st = $c->prepare('SELECT login FROM users WHERE id = ? LIMIT 1');
    $st->bind_param('i', $uid); $st->execute();
    $u = $st->get_result()->fetch_assoc(); $st->close();
    if (!$u) return null;

    // Bir istifadəçi bir söhbət, bir söhbət bir istifadəçi
    $st = $c->prepare('DELETE FROM tg_baglanti WHERE user_id = ? OR chat_id = ?');
    $st->bind_param('is', $uid, $chatId); $st->execute(); $st->close();
    $st = $c->prepare('INSERT INTO tg_baglanti (chat_id, user_id, ad) VALUES (?, ?, ?)');
    $ad = mb_substr($tgAd, 0, 120);
    $st->bind_param('sis', $chatId, $uid, $ad); $st->execute(); $st->close();

    $st = $c->prepare('DELETE FROM tg_kod WHERE user_id = ?');
    $st->bind_param('i', $uid); $st->execute(); $st->close();
    return (string)$u['login'];
}
