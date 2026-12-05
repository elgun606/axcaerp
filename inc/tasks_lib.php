<?php
/**
 * inc/tasks_lib.php - kateqoriyalara bağlı ardıcıl iş əmrləri (tapşırıqlar).
 *
 *  kateqoriya_is_emrleri  : hər kateqoriyanın iş əmri şablonu (ad, ustalar, sıra, "son mərhələ" bayrağı)
 *  sifaris_tapshiriq      : sifariş yaranan an şablondan çıxan real tapşırıqlar
 *
 * Qayda: hər kateqoriya üçün tapşırıqlar sıra ilə gedir. Yalnız növbəsi çatan tapşırıq "aktiv" olur,
 * qalanları "gozleyir" qalır (ustaya əvvəlcədən görünür, amma başlaya bilmir).
 * "Son mərhələ" (məs. Çatdırılma) sifarişin bütün digər tapşırıqları bitəndən sonra aktivləşir.
 */
require_once __DIR__ . '/cat_lib.php';

function tk_ensure(mysqli $c): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    $a = $c->query("CREATE TABLE IF NOT EXISTS kateqoriya_is_emrleri (
        id INT AUTO_INCREMENT PRIMARY KEY,
        kateqoriya_id INT NOT NULL,
        ad VARCHAR(120) NOT NULL,
        nov VARCHAR(80) NOT NULL DEFAULT '',
        usta_ids VARCHAR(255) NOT NULL DEFAULT '',
        sira INT NOT NULL DEFAULT 0,
        son TINYINT(1) NOT NULL DEFAULT 0,
        aktiv TINYINT(1) NOT NULL DEFAULT 1,
        KEY k (kateqoriya_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $b = $c->query("CREATE TABLE IF NOT EXISTS sifaris_tapshiriq (
        id INT AUTO_INCREMENT PRIMARY KEY,
        sifaris_id INT NOT NULL,
        kateqoriya_id INT NOT NULL DEFAULT 0,
        sablon_id INT NOT NULL DEFAULT 0,
        ad VARCHAR(120) NOT NULL,
        nov VARCHAR(80) NOT NULL DEFAULT '',
        usta_ids VARCHAR(255) NOT NULL DEFAULT '',
        sira INT NOT NULL DEFAULT 0,
        son TINYINT(1) NOT NULL DEFAULT 0,
        status VARCHAR(12) NOT NULL DEFAULT 'gozleyir',
        baslama DATETIME NULL,
        bitme DATETIME NULL,
        bitirdi_user INT NULL,
        created_at DATETIME NULL,
        KEY s (sifaris_id), KEY st (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    return $ok = (bool)($a && $b);
}

/** "Laminant kəsim" -> "laminant_kesim" (köhnə `is_emri.nov` adlarına uyğun) */
function tk_slug(string $s): string {
    $s = mb_strtolower(trim($s), 'UTF-8');
    $s = strtr($s, ['ə' => 'e', 'ı' => 'i', 'ö' => 'o', 'ü' => 'u', 'ş' => 's', 'ç' => 'c', 'ğ' => 'g', 'İ' => 'i']);
    $s = trim(preg_replace('/[^a-z0-9]+/', '_', $s), '_');
    return mb_substr($s, 0, 80);
}

function tk_status_label(string $s): array {
    return match ($s) {
        'aktiv'   => ['Sırası çatıb', '#fff1e6', '#b4500f'],
        'icrada'  => ['İcrada', '#e0efff', '#1757ac'],
        'bitdi'   => ['Bitdi', '#dff5e7', '#116b35'],
        default   => ['Gözləyir', '#eceff3', '#5b6573'],
    };
}

/** Kateqoriyanın şablon addımları (aktiv olanlar). */
function tk_steps(mysqli $c, int $catId, bool $onlyActive = true): array {
    if (!tk_ensure($c)) return [];
    return d_rows($c, "SELECT * FROM kateqoriya_is_emrleri WHERE kateqoriya_id=$catId" . ($onlyActive ? ' AND aktiv=1' : '') . ' ORDER BY son ASC, sira ASC, id ASC');
}

function tk_users(mysqli $c): array {
    $m = [];
    if (!d_table($c, 'users')) return $m;
    foreach (d_rows($c, 'SELECT id, login' . (d_col($c, 'users', 'rol') ? ', rol' : ", '' AS rol") . ' FROM users ORDER BY login ASC') as $r) $m[(int)$r['id']] = ['login' => (string)$r['login'], 'rol' => (string)$r['rol']];
    return $m;
}

function tk_user_names(array $users, string $csv): string {
    $n = [];
    foreach (array_filter(array_map('intval', explode(',', $csv))) as $id) if (isset($users[$id])) $n[] = $users[$id]['login'];
    return $n ? implode(', ', $n) : '—';
}

function tk_notify(mysqli $c, string $ustaCsv, string $title, string $body): void {
    if (!d_table($c, 'admin_notifications')) return;
    $st = $c->prepare("INSERT INTO admin_notifications (type, title, body, link, to_user_id) VALUES ('task', ?, ?, 'tapshiriqlar.php', ?)");
    if (!$st) return;
    foreach (array_unique(array_filter(array_map('intval', explode(',', $ustaCsv)))) as $uid) {
        $st->bind_param('ssi', $title, $body, $uid); $st->execute();
    }
    $st->close();
}

/**
 * Sifariş üçün tapşırıqları yarat. Kateqoriya kombodursa, alt kateqoriyaların zəncirləri açılır.
 * Artıq tapşırığı olan sifarişə toxunmur. Yaranan say qaytarılır.
 */
function tk_create_for_order(mysqli $c, int $orderId, array $catIds): int {
    if ($orderId <= 0 || !tk_ensure($c)) return 0;
    if ((int)(d_one($c, "SELECT COUNT(*) AS n FROM sifaris_tapshiriq WHERE sifaris_id=$orderId")['n'] ?? 0) > 0) return 0;
    $all = []; foreach (cat_all($c) as $x) $all[$x['id']] = $x;
    $chains = [];
    foreach (array_filter(array_map('intval', $catIds)) as $id) {
        if (!isset($all[$id])) continue;
        if ($all[$id]['tip'] === 'combo') { foreach ($all[$id]['combo'] as $ch) $chains[$ch] = true; $chains[$id] = true; }
        else $chains[$id] = true;
    }
    $ins = $c->prepare("INSERT INTO sifaris_tapshiriq (sifaris_id, kateqoriya_id, sablon_id, ad, nov, usta_ids, sira, son, status, created_at) VALUES (?,?,?,?,?,?,?,?, 'gozleyir', NOW())");
    if (!$ins) return 0;
    $n = 0; $finals = [];
    foreach (array_keys($chains) as $cid) {
        foreach (tk_steps($c, $cid) as $s) {
            if ((int)$s['son'] === 1) { $key = $s['nov'] ?: tk_slug($s['ad']); if (!isset($finals[$key])) $finals[$key] = [$cid, $s]; continue; }
            $sid = (int)$s['id']; $sira = (int)$s['sira']; $son = 0;
            $ins->bind_param('iiisssii', $orderId, $cid, $sid, $s['ad'], $s['nov'], $s['usta_ids'], $sira, $son);
            if ($ins->execute()) $n++;
        }
    }
    foreach ($finals as [$cid, $s]) {
        $sid = (int)$s['id']; $sira = (int)$s['sira']; $son = 1;
        $ins->bind_param('iiisssii', $orderId, $cid, $sid, $s['ad'], $s['nov'], $s['usta_ids'], $sira, $son);
        if ($ins->execute()) $n++;
    }
    $ins->close();
    if ($n > 0) tk_advance($c, $orderId, true);
    return $n;
}

/**
 * Növbəsi çatan tapşırıqları "aktiv" et. $announce=true olsa ustalara bildiriş də gedir
 * (aktiv olanlara "başlaya bilərsiniz", gözləyənlərə "gələcək tapşırıq" xəbərdarlığı).
 */
function tk_advance(mysqli $c, int $orderId, bool $announceWaiting = false): void {
    if (!tk_ensure($c)) return;
    $code = (string)(d_one($c, "SELECT sifaris_id FROM sifarisler WHERE id=$orderId")['sifaris_id'] ?? $orderId);
    $rows = d_rows($c, "SELECT * FROM sifaris_tapshiriq WHERE sifaris_id=$orderId ORDER BY son ASC, sira ASC, id ASC");
    if (!$rows) return;
    $toActivate = [];
    $byChain = []; $finals = []; $nonFinalOpen = 0;
    foreach ($rows as $r) {
        if ((int)$r['son'] === 1) { $finals[] = $r; continue; }
        $byChain[(int)$r['kateqoriya_id']][] = $r;
        if ($r['status'] !== 'bitdi') $nonFinalOpen++;
    }
    foreach ($byChain as $chain) foreach ($chain as $r) { if ($r['status'] === 'bitdi') continue; if ($r['status'] === 'gozleyir') $toActivate[] = $r; break; }
    if ($nonFinalOpen === 0) foreach ($finals as $r) { if ($r['status'] === 'bitdi') continue; if ($r['status'] === 'gozleyir') $toActivate[] = $r; break; }
    foreach ($toActivate as $r) {
        $id = (int)$r['id'];
        $c->query("UPDATE sifaris_tapshiriq SET status='aktiv' WHERE id=$id AND status='gozleyir'");
        tk_notify($c, (string)$r['usta_ids'], 'Yeni tapşırıq: ' . $r['ad'], "Sifariş $code üçün tapşırığın sırası çatdı. Başlaya bilərsiniz.");
    }
    if ($announceWaiting) {
        $act = array_column($toActivate, 'id');
        foreach ($rows as $r) if (!in_array($r['id'], $act, true) && $r['status'] === 'gozleyir')
            tk_notify($c, (string)$r['usta_ids'], 'Gələcək tapşırıq: ' . $r['ad'], "Sifariş $code üçün tapşırıq hazırlanıb. Əvvəlki mərhələ bitəndən sonra aktiv olacaq, əvvəlcədən baxa bilərsiniz.");
    }
}

function tk_can_act(array $task, int $userId, bool $isStaff): bool {
    if ($isStaff) return true;
    return in_array($userId, array_map('intval', explode(',', (string)$task['usta_ids'])), true);
}

/** 'start' | 'finish' | 'force' (admin: sıranı gözləmədən aktiv et). Qaytarır: [ok, mesaj] */
function tk_action(mysqli $c, int $taskId, string $act, int $userId, bool $isStaff): array {
    if (!tk_ensure($c)) return [false, 'Cədvəl yoxdur.'];
    $t = d_one($c, "SELECT * FROM sifaris_tapshiriq WHERE id=$taskId LIMIT 1");
    if (!$t) return [false, 'Tapşırıq tapılmadı.'];
    if (!tk_can_act($t, $userId, $isStaff)) return [false, 'Bu tapşırıq sizə aid deyil.'];
    $oid = (int)$t['sifaris_id'];
    if ($act === 'start') {
        if ($t['status'] === 'gozleyir') return [false, 'Əvvəlki mərhələ hələ bitməyib, sıra gözləyin.'];
        if ($t['status'] !== 'aktiv') return [false, 'Tapşırıq artıq başlanıb.'];
        $c->query("UPDATE sifaris_tapshiriq SET status='icrada', baslama=NOW() WHERE id=$taskId AND status='aktiv'");
        return [true, 'Tapşırıq başladı: ' . $t['ad']];
    }
    if ($act === 'finish') {
        if ($t['status'] === 'gozleyir') return [false, 'Əvvəlki mərhələ hələ bitməyib.'];
        if ($t['status'] === 'bitdi') return [false, 'Artıq bitib.'];
        $c->query("UPDATE sifaris_tapshiriq SET status='bitdi', bitme=NOW(), baslama=COALESCE(baslama, NOW()), bitirdi_user=$userId WHERE id=$taskId");
        tk_advance($c, $oid);
        return [true, 'Tapşırıq bitdi: ' . $t['ad']];
    }
    if ($act === 'force' && $isStaff) {
        if ($t['status'] !== 'gozleyir') return [false, 'Tapşırıq artıq aktivdir.'];
        $c->query("UPDATE sifaris_tapshiriq SET status='aktiv' WHERE id=$taskId");
        tk_notify($c, (string)$t['usta_ids'], 'Yeni tapşırıq: ' . $t['ad'], 'Admin tapşırığı aktiv etdi. Başlaya bilərsiniz.');
        return [true, 'Tapşırıq aktiv edildi (sıra gözlənmədən).'];
    }
    return [false, 'Əməliyyat tanınmadı.'];
}
