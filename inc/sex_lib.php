<?php
declare(strict_types=1);
/**
 * inc/sex_lib.php - Sex ekranı: sexdəki ümumi monitorda "İşçi X → Y masasına yaxınlaş" çağırışları (yazı + səslə elan).
 * Köməkçi təyin olunanda avtomatik yaranır; asistent ilə də əl ilə çağırmaq olar (isci_cagir).
 */
function sx_ensure(mysqli $c): bool {
    static $d = null; if ($d !== null) return $d;
    $a = $c->query("CREATE TABLE IF NOT EXISTS sex_cagiris (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, stansiya_id INT NOT NULL DEFAULT 0, tapshiriq_id INT NOT NULL DEFAULT 0, tip VARCHAR(10) NOT NULL DEFAULT 'komek', metn VARCHAR(255) NOT NULL DEFAULT '', created_by INT NOT NULL DEFAULT 0, created_at DATETIME NOT NULL, ack_at DATETIME NULL, KEY a (ack_at, id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $b = $c->query("CREATE TABLE IF NOT EXISTS sex_ayar (k VARCHAR(40) PRIMARY KEY, v VARCHAR(120) NOT NULL DEFAULT '') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    return $d = (bool)($a && $b);
}

/** Ekranın gizli linkinin açarı (yoxdursa yaradılır). $new=true -> yenilə. */
function sx_token(mysqli $c, bool $new = false): string {
    if (!sx_ensure($c)) return '';
    $r = d_one($c, "SELECT v FROM sex_ayar WHERE k='token'");
    if ($r && !$new && (string)$r['v'] !== '') return (string)$r['v'];
    $t = bin2hex(random_bytes(12)); $st = $c->prepare("INSERT INTO sex_ayar (k, v) VALUES ('token', ?) ON DUPLICATE KEY UPDATE v=VALUES(v)"); $st->bind_param('s', $t); $st->execute(); $st->close();
    return $t;
}

/** Çağırışın səslənəcək mətni: "Ismixan, Laminant masasına yaxınlaş". */
function sx_say(string $name, string $station): string {
    $st = trim(preg_replace('/\s*masas[ıi]\s*$/iu', '', $station) ?? $station);
    return $st !== '' ? "$name, $st masasına yaxınlaş" : "$name, yaxınlaşın";
}

/** Çağırış əlavə et. Eyni işçi + masa üçün 2 dəqiqə ərzində təkrar yaranmır. Qaytarır id (0 = təkrar/xəta). */
function sx_call(mysqli $c, int $userId, int $stationId, int $taskId, string $tip = 'komek', string $metn = '', int $by = 0): int {
    if (!sx_ensure($c) || $userId <= 0) return 0;
    if (d_one($c, "SELECT id FROM sex_cagiris WHERE user_id=$userId AND stansiya_id=$stationId AND ack_at IS NULL AND created_at > DATE_SUB(NOW(), INTERVAL 2 MINUTE) LIMIT 1")) return 0;
    $metn = mb_substr($metn, 0, 250); $tip = in_array($tip, ['komek', 'manual'], true) ? $tip : 'komek';
    $st = $c->prepare('INSERT INTO sex_cagiris (user_id, stansiya_id, tapshiriq_id, tip, metn, created_by, created_at) VALUES (?,?,?,?,?,?,NOW())');
    $st->bind_param('iiissi', $userId, $stationId, $taskId, $tip, $metn, $by); $st->execute(); $id = (int)$st->insert_id; $st->close(); return $id;
}

function sx_ack(mysqli $c, int $id): void { if (sx_ensure($c)) $c->query("UPDATE sex_cagiris SET ack_at=NOW() WHERE id=$id AND ack_at IS NULL"); }

/** Ekranda aktiv çağırışlar (son 15 dəqiqə, təsdiqlənməyib). */
function sx_active(mysqli $c): array {
    if (!sx_ensure($c)) return [];
    $rows = d_rows($c, "SELECT g.id, g.user_id, g.stansiya_id, g.tapshiriq_id, g.tip, g.metn, g.created_at, u.login AS ad0, s.ad AS masa, t.ad AS is_ad, o.sifaris_id AS kod
        FROM sex_cagiris g LEFT JOIN users u ON u.id=g.user_id LEFT JOIN stansiyalar s ON s.id=g.stansiya_id LEFT JOIN sifaris_tapshiriq t ON t.id=g.tapshiriq_id LEFT JOIN sifarisler o ON o.id=t.sifaris_id
        WHERE g.ack_at IS NULL AND g.created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE) AND (g.tapshiriq_id=0 OR t.status IS NULL OR t.status<>'bitdi') ORDER BY g.id DESC LIMIT 12");
    $nm = usr_names($c);
    foreach ($rows as &$r) { $r['ad'] = (string)($nm[(int)$r['user_id']] ?? $r['ad0'] ?? '?'); $r['masa'] = (string)($r['masa'] ?? ''); $r['say'] = sx_say($r['ad'], $r['masa']); }
    return $rows;
}

/** İşçinin görünən adı (users.gorunen_ad, məs. «Fərid»); boşdursa login. Sütun yoxdursa yaradılır. Qaytarır [id => ad]. */
function usr_names(mysqli $c): array {
    static $m = null; if ($m !== null) return $m;
    if (!d_col($c, 'users', 'gorunen_ad')) @$c->query("ALTER TABLE users ADD COLUMN gorunen_ad VARCHAR(60) NULL");
    $m = []; $has = d_col($c, 'users', 'gorunen_ad');
    foreach (d_rows($c, 'SELECT id, login' . ($has ? ', gorunen_ad' : '') . ' FROM users') as $r) { $g = $has ? trim((string)($r['gorunen_ad'] ?? '')) : ''; $m[(int)$r['id']] = $g !== '' ? $g : (string)$r['login']; }
    return $m;
}
