<?php
/**
 * musteri_lib.php - müştəri kartı, səviyyələr (yeni / təkrar / daimi / VIP), ballar, endirim, hədiyyə və mesajlaşma.
 * Ayrıca "müştərilər" cədvəli yoxdur: müştəri telefonun son 9 rəqəmi ilə tanınır (sifarişlərdən yığılır).
 */
require_once __DIR__ . '/dash_lib.php';
require_once __DIR__ . '/orders_lib.php';
require_once __DIR__ . '/muqavile_lib.php';

function cu_key(string $phone): string {
    $d = preg_replace('/\D+/', '', $phone);
    return strlen($d) >= 9 ? substr($d, -9) : $d;
}

function cu_ensure(mysqli $c): bool {
    static $ok = null; if ($ok !== null) return $ok;
    $q = [
        "CREATE TABLE IF NOT EXISTS musteri_profil (tel9 VARCHAR(12) PRIMARY KEY, ad VARCHAR(160) NULL, qeyd TEXT NULL, token VARCHAR(40) NULL, created_at DATETIME NULL, UNIQUE KEY tk (token)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS musteri_seviye (id INT AUTO_INCREMENT PRIMARY KEY, ad VARCHAR(60) NOT NULL, min_say INT NOT NULL DEFAULT 1, endirim DECIMAL(5,2) NOT NULL DEFAULT 0, hediyye VARCHAR(255) NOT NULL DEFAULT '', reng VARCHAR(9) NOT NULL DEFAULT '#64748b') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS musteri_ball (id INT AUTO_INCREMENT PRIMARY KEY, tel9 VARCHAR(12) NOT NULL, say INT NOT NULL, sebeb VARCHAR(255) NOT NULL DEFAULT '', sifaris_id INT NOT NULL DEFAULT 0, user_login VARCHAR(80) NOT NULL DEFAULT '', created_at DATETIME NULL, KEY t (tel9)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS musteri_hediyye (id INT AUTO_INCREMENT PRIMARY KEY, tel9 VARCHAR(12) NOT NULL, aciqlama VARCHAR(255) NOT NULL, sifaris_id INT NOT NULL DEFAULT 0, user_login VARCHAR(80) NOT NULL DEFAULT '', created_at DATETIME NULL, KEY t (tel9)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS musteri_mesaj (id INT AUTO_INCREMENT PRIMARY KEY, tel9 VARCHAR(12) NOT NULL, sifaris_id INT NOT NULL DEFAULT 0, kim VARCHAR(8) NOT NULL, metn TEXT NOT NULL, oxundu TINYINT NOT NULL DEFAULT 0, user_login VARCHAR(80) NOT NULL DEFAULT '', created_at DATETIME NULL, KEY t (tel9), KEY o (kim, oxundu)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS musteri_ayar (k VARCHAR(40) PRIMARY KEY, v VARCHAR(255) NOT NULL DEFAULT '') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];
    $all = true; foreach ($q as $sql) if (!$c->query($sql)) $all = false;
    // Əvvəlki versiyada cədvəllər serverin standart (latin1) kodlaşdırması ilə yaranıb: Azərbaycan hərfləri '?' olurdu. utf8mb4-ə çeviririk.
    foreach (['musteri_profil', 'musteri_seviye', 'musteri_ball', 'musteri_hediyye', 'musteri_mesaj', 'musteri_ayar'] as $tb) {
        $cl = d_one($c, "SELECT TABLE_COLLATION AS cl FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='$tb'");
        if ($cl && stripos((string)$cl['cl'], 'utf8mb4') !== 0) $c->query("ALTER TABLE `$tb` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }
    // Standart səviyyə adları artıq '?' ilə yazılıbsa düzəlt
    foreach ([1 => 'Yeni müştəri', 2 => 'Təkrar müştəri', 5 => 'Daimi müştəri'] as $mn => $nm) {
        $q = $c->prepare("UPDATE musteri_seviye SET ad=? WHERE min_say=? AND ad LIKE '%?%'"); if ($q) { $q->bind_param('si', $nm, $mn); $q->execute(); $q->close(); }
    }
    if ($all && !d_one($c, 'SELECT id FROM musteri_seviye LIMIT 1')) {
        foreach ([['Yeni müştəri', 1, 0, '', '#64748b'], ['Təkrar müştəri', 2, 3, '', '#2563eb'], ['Daimi müştəri', 5, 5, '', '#16a34a'], ['VIP', 10, 8, '', '#d97706']] as [$a, $m, $e, $h, $r]) {
            $st = $c->prepare('INSERT INTO musteri_seviye (ad, min_say, endirim, hediyye, reng) VALUES (?,?,?,?,?)'); $st->bind_param('sidss', $a, $m, $e, $h, $r); $st->execute(); $st->close();
        }
    }
    if ($all && !d_one($c, "SELECT k FROM musteri_ayar WHERE k='ball_nisbet'")) $c->query("INSERT INTO musteri_ayar (k, v) VALUES ('ball_nisbet','10'),('ball_deyer','0.10')");
    return $ok = $all;
}

function cu_setting(mysqli $c, string $k, float $def): float {
    cu_ensure($c); $r = d_one($c, "SELECT v FROM musteri_ayar WHERE k='" . $c->real_escape_string($k) . "'");
    return $r ? (float)str_replace(',', '.', (string)$r['v']) : $def;
}

/** Səviyyələr min_say artan sıra ilə */
function cu_tiers(mysqli $c): array { cu_ensure($c); return d_rows($c, 'SELECT * FROM musteri_seviye ORDER BY min_say ASC, id ASC'); }

function cu_tier_for(array $tiers, int $count): array {
    $cur = $tiers[0] ?? ['ad' => 'Müştəri', 'min_say' => 0, 'endirim' => 0, 'hediyye' => '', 'reng' => '#64748b'];
    foreach ($tiers as $t) if ($count >= (int)$t['min_say']) $cur = $t;
    return $cur;
}
function cu_next_tier(array $tiers, int $count): ?array { foreach ($tiers as $t) if ((int)$t['min_say'] > $count) return $t; return null; }

/** Bütün sifarişlər (silinməmiş): id, kod, tel9, musteri, telefon, tarix, tot, paid, status */
function cu_orders(mysqli $c, string $tel9 = ''): array {
    $hasM = d_col($c, 'sifarisler', 'musteri_adi'); $hasCode = d_col($c, 'sifarisler', 'sifaris_id');
    $del = d_col($c, 'sifarisler', 'deleted_at') ? ' AND s.deleted_at IS NULL' : '';
    $total = o_total_expr($c); $adv = o_advance_expr($c); $join = ''; $paid = $adv;
    if (d_table($c, 'satis_odenisleri') && d_col($c, 'satis_odenisleri', 'satis_type') && d_col($c, 'satis_odenisleri', 'satis_id')) {
        $am = d_pick($c, 'satis_odenisleri', ['mebleg', 'amount']);
        if ($am !== '') {
            $dp = d_col($c, 'satis_odenisleri', 'deleted_at') ? ' AND deleted_at IS NULL' : '';
            $join = "LEFT JOIN (SELECT satis_id AS sid, SUM(CAST(`$am` AS DECIMAL(14,2))) AS paid FROM satis_odenisleri WHERE satis_type='sifaris'$dp GROUP BY satis_id) pay ON pay.sid = s.id";
            $paid = "($adv + COALESCE(pay.paid,0))";
        }
    }
    $prod = d_col($c, 'sifarisler', 'product_id') && d_table($c, 'products');
    $rows = d_rows($c, "SELECT s.id, " . ($hasCode ? 's.sifaris_id' : 'CAST(s.id AS CHAR)') . " AS kod, " . ($hasM ? 's.musteri_adi' : "''") . " AS musteri, s.telefon, s.tarix,
        COALESCE(NULLIF(" . (d_col($c, 'sifarisler', 'custom_product_name') ? 's.custom_product_name' : "''") . ",''), " . ($prod ? 'p.ad' : "''") . ", '') AS ad,
        " . (d_col($c, 'sifarisler', 'status_slug') ? 's.status_slug' : "''") . " AS st, $total AS tot, $paid AS paid
        FROM sifarisler s " . ($prod ? 'LEFT JOIN products p ON p.id=s.product_id ' : '') . "$join WHERE 1=1$del ORDER BY s.id DESC");
    $out = [];
    foreach ($rows as $r) { $k = cu_key((string)$r['telefon']); if ($k === '' || ($tel9 !== '' && $k !== $tel9)) continue; $r['tel9'] = $k; $out[] = $r; }
    return $out;
}

/** Müştərilər: tel9 => [ad, telefon, say, tot, paid, qaliq, ilk, son, ballar, seviye, orders[]] (ballar manual düzəlişlərlə) */
function cu_all(mysqli $c, string $only = ''): array {
    cu_ensure($c);
    $tiers = cu_tiers($c); $nis = max(0.01, cu_setting($c, 'ball_nisbet', 10));
    $by = [];
    foreach (cu_orders($c, $only) as $o) {
        $k = $o['tel9'];
        if (!isset($by[$k])) $by[$k] = ['tel9' => $k, 'ad' => '', 'telefon' => (string)$o['telefon'], 'say' => 0, 'tot' => 0.0, 'paid' => 0.0, 'ilk' => (string)$o['tarix'], 'son' => (string)$o['tarix'], 'orders' => []];
        $x =& $by[$k];
        if ($x['ad'] === '' && trim((string)$o['musteri']) !== '') $x['ad'] = trim((string)$o['musteri']); // ən yeni ad
        $x['say']++; $x['tot'] += (float)$o['tot']; $x['paid'] += (float)$o['paid'];
        if ((string)$o['tarix'] !== '' && ($x['ilk'] === '' || (string)$o['tarix'] < $x['ilk'])) $x['ilk'] = (string)$o['tarix'];
        if ((string)$o['tarix'] > $x['son']) $x['son'] = (string)$o['tarix'];
        $x['orders'][] = $o; unset($x);
    }
    foreach (d_rows($c, 'SELECT tel9, ad FROM musteri_profil') as $p) {
        $pk = (string)$p['tel9'];
        if ($pk === '' || ($only !== '' && $pk !== $only) || isset($by[$pk])) continue;
        $by[$pk] = ['tel9' => $pk, 'ad' => (string)($p['ad'] ?? ''), 'telefon' => '', 'say' => 0, 'tot' => 0.0, 'paid' => 0.0, 'ilk' => '', 'son' => '', 'orders' => []];
    }
    $adj = d_map($c, 'SELECT tel9, SUM(say) AS s FROM musteri_ball GROUP BY tel9');
    $prof = []; foreach (d_rows($c, 'SELECT * FROM musteri_profil') as $p) $prof[$p['tel9']] = $p;
    foreach ($by as $k => &$x) {
        $x['qaliq'] = max(0, $x['tot'] - $x['paid']);
        $x['seviye'] = cu_tier_for($tiers, $x['say']);
        $x['qazanilan'] = (int)floor($x['paid'] / $nis);
        $x['duzelis'] = (int)($adj[$k] ?? 0);
        $x['ballar'] = max(0, $x['qazanilan'] + $x['duzelis']);
        if (!empty($prof[$k]['ad'])) $x['ad'] = (string)$prof[$k]['ad'];
        $x['qeyd'] = (string)($prof[$k]['qeyd'] ?? '');
    }
    return $by;
}

function cu_token(mysqli $c, string $tel9): string {
    cu_ensure($c);
    $r = d_one($c, "SELECT token FROM musteri_profil WHERE tel9='" . $c->real_escape_string($tel9) . "'");
    if ($r && strlen((string)$r['token']) >= 16) return (string)$r['token'];
    $t = bin2hex(random_bytes(10));
    $st = $c->prepare("INSERT INTO musteri_profil (tel9, token, created_at) VALUES (?,?,NOW()) ON DUPLICATE KEY UPDATE token=VALUES(token)");
    $st->bind_param('ss', $tel9, $t); $st->execute(); $st->close();
    return $t;
}

function cu_portal_url(string $token, int $orderId = 0): string {
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'axcaerp.com');
    if (!preg_match('/^[A-Za-z0-9.\-:]+$/', $host)) $host = 'axcaerp.com';
    return 'https://' . $host . '/hesabim.php?t=' . $token . ($orderId > 0 ? '&s=' . $orderId : '');
}

function cu_msg_add(mysqli $c, string $tel9, string $kim, string $metn, int $oid = 0, string $login = ''): int {
    cu_ensure($c);
    $metn = mb_substr(trim($metn), 0, 2000); if ($metn === '' || $tel9 === '') return 0;
    $ox = 0; $st = $c->prepare('INSERT INTO musteri_mesaj (tel9, sifaris_id, kim, metn, oxundu, user_login, created_at) VALUES (?,?,?,?,?,?,NOW())');
    $st->bind_param('sissis', $tel9, $oid, $kim, $metn, $ox, $login); $st->execute(); $id = (int)$st->insert_id; $st->close();
    if ($kim === 'musteri' && d_table($c, 'admin_notifications')) {
        $nm = (string)(cu_all($c, $tel9)[$tel9]['ad'] ?? $tel9);
        $nt = $c->prepare("INSERT INTO admin_notifications (type, title, body, link, to_user_id) VALUES ('musteri_mesaj', ?, ?, ?, 0)");
        if ($nt) { $ttl = 'Müştəri mesajı: ' . $nm; $body = mb_substr($metn, 0, 300); $lnk = 'mesajlar.php?k=' . $tel9; $nt->bind_param('sss', $ttl, $body, $lnk); $nt->execute(); $nt->close(); }
    }
    return $id;
}

function cu_unread_staff(mysqli $c): int { cu_ensure($c); return (int)(d_one($c, "SELECT COUNT(*) n FROM musteri_mesaj WHERE kim='musteri' AND oxundu=0")['n'] ?? 0); }

function cu_ball_deyer(mysqli $c): float { return cu_setting($c, 'ball_deyer', 0.1); }
