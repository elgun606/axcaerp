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
require_once __DIR__ . '/station_lib.php';
require_once __DIR__ . '/sex_lib.php';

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
        rollar VARCHAR(255) NOT NULL DEFAULT '',
        stansiya_id INT NOT NULL DEFAULT 0,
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
        rollar VARCHAR(255) NOT NULL DEFAULT '',
        stansiya_id INT NOT NULL DEFAULT 0,
        icraci INT NULL,
        sira INT NOT NULL DEFAULT 0,
        son TINYINT(1) NOT NULL DEFAULT 0,
        status VARCHAR(12) NOT NULL DEFAULT 'gozleyir',
        baslama DATETIME NULL,
        bitme DATETIME NULL,
        bitirdi_user INT NULL,
        created_at DATETIME NULL,
        KEY s (sifaris_id), KEY st (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // əvvəlki versiyada yaranmış cədvəllərə yeni sütunları əlavə et
    foreach ([['kateqoriya_is_emrleri', 'rollar', "VARCHAR(255) NOT NULL DEFAULT ''"], ['sifaris_tapshiriq', 'rollar', "VARCHAR(255) NOT NULL DEFAULT ''"], ['sifaris_tapshiriq', 'icraci', 'INT NULL'], ['sifaris_tapshiriq', 'komek_ids', "VARCHAR(255) NOT NULL DEFAULT ''"], ['kateqoriya_is_emrleri', 'stansiya_id', 'INT NOT NULL DEFAULT 0'], ['sifaris_tapshiriq', 'stansiya_id', 'INT NOT NULL DEFAULT 0'], ['kateqoriya_is_emrleri', 'qrup', "VARCHAR(40) NOT NULL DEFAULT ''"], ['sifaris_tapshiriq', 'qrup', "VARCHAR(40) NOT NULL DEFAULT ''"]] as [$t, $col, $def]) {
        $q = $c->query("SHOW COLUMNS FROM `$t` LIKE '$col'");
        if ($q && $q->num_rows === 0) $c->query("ALTER TABLE `$t` ADD COLUMN `$col` $def");
    }
    st_ensure($c);
    // Metal boya: maşın boyası -> Boyaxana masası, toz boya -> Çatdırılma masası (masa seçilməyibsə avtomatik)
    $bx = d_one($c, "SELECT id FROM stansiyalar WHERE aktiv=1 AND ad LIKE '%boya%' ORDER BY id LIMIT 1");
    if ($bx) $c->query("UPDATE kateqoriya_is_emrleri SET stansiya_id=" . (int)$bx['id'] . " WHERE nov='metal_boya' AND stansiya_id=0");
    $cd = d_one($c, "SELECT id FROM stansiyalar WHERE aktiv=1 AND ad LIKE '%tdırılma%' ORDER BY id LIMIT 1");
    if ($cd) $c->query("UPDATE kateqoriya_is_emrleri SET stansiya_id=" . (int)$cd['id'] . " WHERE nov='metal_toz_boya' AND stansiya_id=0");
    // şablonda sonradan masa seçilibsə, hələ bitməmiş mövcud tapşırıqlar da həmin masaya düşsün
    if ($a && $b) {
        // şablon silinib yenidən yaradılıbsa (id dəyişib), eyni kateqoriya + eyni ad (slug) ilə tap
        $c->query("UPDATE sifaris_tapshiriq t JOIN kateqoriya_is_emrleri k ON k.kateqoriya_id=t.kateqoriya_id AND k.nov=t.nov AND k.nov<>'' AND k.son=t.son SET t.stansiya_id=k.stansiya_id WHERE t.status<>'bitdi' AND k.stansiya_id>0 AND t.stansiya_id<>k.stansiya_id");
        $c->query("UPDATE sifaris_tapshiriq t JOIN kateqoriya_is_emrleri k ON k.id=t.sablon_id SET t.stansiya_id=k.stansiya_id WHERE t.status<>'bitdi' AND k.stansiya_id>0 AND t.stansiya_id<>k.stansiya_id");
    }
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

/** Rol adını müqayisə üçün normallaşdır ("Sex Rəisi " -> "sex rəisi"). */
function tk_role_norm(string $r): string {
    // Azərbaycan hərfləri: İ/I/ı hamısı "i" sayılır (LAMİNANT = Laminant = LAMINANT), birləşən nöqtə atılır
    $r = str_replace(["\u{0307}", 'İ', 'I', 'ı'], ['', 'i', 'i', 'i'], $r);
    return trim(preg_replace('/\s+/u', ' ', mb_strtolower($r, 'UTF-8')));
}

/** ['Sex rəisi','Dizayner'] -> '|sex rəisi|dizayner|'  (LIKE ilə axtarmaq üçün) */
function tk_roles_pack(array $roles): string {
    $o = [];
    foreach ($roles as $r) { $n = tk_role_norm((string)$r); if ($n !== '' && strpos($n, '|') === false) $o[$n] = true; }
    return $o ? '|' . implode('|', array_keys($o)) . '|' : '';
}
function tk_roles_unpack(string $packed): array { return array_values(array_filter(explode('|', $packed), fn($x) => $x !== '')); }

/** Sistemdəki bütün rollar: user_roles_list + istifadəçilərin rolları (+ admin). Qaytarır: [norm => görünən ad] */
function tk_all_roles(mysqli $c): array {
    $m = ['admin' => 'admin'];
    if (d_table($c, 'user_roles_list') && d_col($c, 'user_roles_list', 'rol')) foreach (d_rows($c, 'SELECT rol FROM user_roles_list ORDER BY rol') as $r) $m[tk_role_norm((string)$r['rol'])] = (string)$r['rol'];
    if (d_table($c, 'users') && d_col($c, 'users', 'rol')) foreach (d_rows($c, "SELECT DISTINCT rol FROM users WHERE rol<>''") as $r) $m[tk_role_norm((string)$r['rol'])] ??= (string)$r['rol'];
    if (d_table($c, 'user_roles') && d_col($c, 'user_roles', 'rol')) foreach (d_rows($c, "SELECT DISTINCT rol FROM user_roles WHERE rol<>''") as $r) $m[tk_role_norm((string)$r['rol'])] ??= (string)$r['rol'];
    require_once __DIR__ . '/izn_lib.php'; foreach (IZ_ROL as $r) $m[tk_role_norm($r)] ??= $r;
    unset($m['superadmin']);
    ksort($m);
    return $m;
}

/** İstifadəçinin bütün rolları (normallaşmış): əsas rol + əlavə rollar. superadmin həm də admindir. */
function tk_user_roles(mysqli $c, int $uid): array {
    $o = [];
    $u = d_one($c, "SELECT rol FROM users WHERE id=$uid");
    if ($u && $u['rol'] !== '') $o[tk_role_norm((string)$u['rol'])] = true;
    if (d_table($c, 'user_roles') && d_col($c, 'user_roles', 'user_id')) foreach (d_rows($c, "SELECT rol FROM user_roles WHERE user_id=$uid") as $r) $o[tk_role_norm((string)$r['rol'])] = true;
    if (isset($o['superadmin'])) $o['admin'] = true;
    return array_keys($o);
}

/** Tapşırığın alıcıları: seçilmiş konkret istifadəçilər + seçilmiş rolu olan hər kəs. Yalnız bazada mövcud olanlar. */
function tk_recipients(mysqli $c, string $ustaCsv, string $rollarPacked): array {
    $ids = array_filter(array_map('intval', explode(',', $ustaCsv)));
    $roles = tk_roles_unpack($rollarPacked);
    if ($roles) {
        if (in_array('admin', $roles, true)) $roles[] = 'superadmin';
        foreach (d_rows($c, 'SELECT id, rol FROM users') as $r) if (in_array(tk_role_norm((string)$r['rol']), $roles, true)) $ids[] = (int)$r['id'];
        if (d_table($c, 'user_roles') && d_col($c, 'user_roles', 'user_id')) foreach (d_rows($c, 'SELECT user_id, rol FROM user_roles') as $r) if (in_array(tk_role_norm((string)$r['rol']), $roles, true)) $ids[] = (int)$r['user_id'];
    }
    $ids = array_values(array_unique(array_filter($ids)));
    if (!$ids) return [];
    return array_map('intval', array_column(d_rows($c, 'SELECT id FROM users WHERE id IN (' . implode(',', $ids) . ')'), 'id'));
}

/** Kimlərə getdiyini insan dilində yaz: "Sex rəisi, Dizayner + Elnur" */
function tk_target_label(array $users, array $rolesLabel, string $ustaCsv, string $rollarPacked, string $masa = ''): string {
    $parts = [];
    if ($masa !== '') $parts[] = 'masa: ' . $masa;
    foreach (tk_roles_unpack($rollarPacked) as $r) $parts[] = $rolesLabel[$r] ?? $r;
    $names = tk_user_names($users, $ustaCsv);
    if ($names !== '—') $parts[] = $names;
    return $parts ? implode(', ', $parts) : 'Təyin olunmayıb';
}

function tk_notify_ids(mysqli $c, array $userIds, string $title, string $body): void {
    if (!$userIds || !d_table($c, 'admin_notifications')) return;
    $st = $c->prepare("INSERT INTO admin_notifications (type, title, body, link, to_user_id) VALUES ('task', ?, ?, 'tapshiriqlar.php', ?)");
    if (!$st) return;
    foreach (array_unique($userIds) as $uid) { $uid = (int)$uid; $st->bind_param('ssi', $title, $body, $uid); $st->execute(); }
    $st->close();
}
function tk_notify(mysqli $c, string $ustaCsv, string $title, string $body, string $rollar = '', int $stansiya = 0): void {
    tk_notify_ids($c, array_merge(tk_recipients($c, $ustaCsv, $rollar), st_notify_ids($c, $stansiya)), $title, $body);
}

/**
 * Sifariş üçün tapşırıqları yarat. Kateqoriya kombodursa, alt kateqoriyaların zəncirləri açılır.
 * Artıq tapşırığı olan sifarişə toxunmur. Yaranan say qaytarılır.
 */
/** Seçilmiş kateqoriyalardakı alternativ qruplar: [qrup => [[id, ad], ...]] (məs. boya: maşın / toz) */
function tk_alt_groups(mysqli $c, array $catIds): array {
    if (!tk_ensure($c)) return [];
    $all = []; foreach (cat_all($c) as $x) $all[$x['id']] = $x;
    $chains = [];
    foreach (array_filter(array_map('intval', $catIds)) as $id) {
        if (!isset($all[$id])) continue;
        if ($all[$id]['tip'] === 'combo') { foreach ($all[$id]['combo'] as $ch) $chains[$ch] = true; }
        $chains[$id] = true;
    }
    $out = [];
    foreach (array_keys($chains) as $cid) foreach (tk_steps($c, $cid) as $s) {
        $q = trim((string)($s['qrup'] ?? '')); if ($q === '') continue;
        $out[$q][] = ['id' => (int)$s['id'], 'ad' => (string)$s['ad']];
    }
    return $out;
}

/** Sifarişdəki alternativ tapşırığı başqa variantla əvəz et (başlamayıbsa). */
function tk_swap_group(mysqli $c, int $orderId, string $qrup, int $stepId): array {
    if (!tk_ensure($c) || $qrup === '') return [false, 'Seçim tapılmadı.'];
    $e = $c->real_escape_string($qrup);
    $t = d_one($c, "SELECT * FROM sifaris_tapshiriq WHERE sifaris_id=$orderId AND qrup='$e' LIMIT 1");
    $n = d_one($c, "SELECT * FROM kateqoriya_is_emrleri WHERE id=$stepId AND qrup='$e' LIMIT 1");
    if (!$t || !$n) return [false, 'Seçim tapılmadı.'];
    if ((int)$t['sablon_id'] === $stepId) return [true, 'Dəyişiklik yoxdur.'];
    if (in_array($t['status'], ['icrada', 'bitdi'], true)) return [false, 'Bu mərhələ artıq başlayıb, dəyişmək olmur.'];
    $st = $c->prepare('UPDATE sifaris_tapshiriq SET sablon_id=?, ad=?, nov=?, usta_ids=?, rollar=?, stansiya_id=? WHERE id=?');
    if (!$st) return [false, 'Xəta.'];
    $sid = (int)$n['id']; $ad = (string)$n['ad']; $nv = (string)$n['nov']; $u = (string)$n['usta_ids']; $r = (string)$n['rollar']; $stn = (int)$n['stansiya_id']; $tid = (int)$t['id'];
    $st->bind_param('issssii', $sid, $ad, $nv, $u, $r, $stn, $tid); $st->execute(); $st->close();
    $code = (string)(d_one($c, "SELECT sifaris_id FROM sifarisler WHERE id=$orderId")['sifaris_id'] ?? $orderId);
    if ($t['status'] === 'aktiv') tk_notify($c, $u, 'Yeni tapşırıq: ' . $ad, "Sifariş $code üçün tapşırığın sırası çatdı. Başlaya bilərsiniz.", $r, $stn);
    require_once __DIR__ . '/status_lib.php'; ss_sync_order($c, $orderId);
    return [true, 'Seçim dəyişdi: ' . $ad];
}

/** CNC / şüşə / membran kateqoriyasında "hesabat" addımı yoxdursa əlavə et (ən başa). Qaytarır: əlavə olunan addımlar [scope => step id]. */
function tk_kenar_fix_steps(mysqli $c, int $catId): array {
    require_once __DIR__ . '/kenar_lib.php';
    $cat = null; foreach (cat_all($c) as $x) if ((int)$x['id'] === $catId) { $cat = $x; break; }
    if (!$cat) return [];
    $made = [];
    foreach (['cnc' => 'CNC hesabat', 'suse' => 'Şüşə hesabat', 'membran' => 'Membran hesabat', 'shpon' => 'Şpon hesabat'] as $sc => $ad) {
        if (!in_array($sc, (array)$cat['scopes'], true)) continue;
        $has = false; foreach (d_rows($c, "SELECT nov, ad FROM kateqoriya_is_emrleri WHERE kateqoriya_id=$catId") as $r) if (kn_type_of((string)($r['nov'] !== '' ? $r['nov'] : tk_slug((string)$r['ad']))) === $sc) { $has = true; break; }
        if ($has) continue;
        $c->query("UPDATE kateqoriya_is_emrleri SET sira=sira+1 WHERE kateqoriya_id=$catId AND son=0");
        $nov = $c->real_escape_string(tk_slug($ad)); $adE = $c->real_escape_string($ad);
        if ($c->query("INSERT INTO kateqoriya_is_emrleri (kateqoriya_id, ad, nov, sira, son, aktiv) VALUES ($catId, '$adE', '$nov', 1, 0, 1)")) $made[$sc] = (int)$c->insert_id;
    }
    return $made;
}

/** Bütün açıq sifarişlərdə: kənar kateqoriya seçilib, amma hesabat tapşırığı yoxdursa yarat (60 san-də bir dəfədən çox yox). */
function tk_regate_finals(mysqli $c): void {
    /* kənar iş hələ gəlməyibsə və ya başqa açıq addım varsa, artıq aktiv olmuş çatdırılma tapşırığı geri gözləməyə keçir */
    $ids = array_column(d_rows($c, "SELECT DISTINCT t.sifaris_id AS id FROM sifaris_tapshiriq t WHERE t.son=1 AND t.status='aktiv' AND (
        (" . (d_table($c, 'kenar_is') ? "EXISTS (SELECT 1 FROM kenar_is k WHERE k.sifaris_id=t.sifaris_id AND k.status NOT IN ('qebul','legv'))" : '0') . ")
        OR EXISTS (SELECT 1 FROM sifaris_tapshiriq n WHERE n.sifaris_id=t.sifaris_id AND n.son=0 AND n.status<>'bitdi'))"), 'id');
    foreach ($ids as $oid) {
        $c->query("UPDATE sifaris_tapshiriq SET status='gozleyir' WHERE sifaris_id=" . (int)$oid . " AND son=1 AND status='aktiv'");
        require_once __DIR__ . '/status_lib.php'; ss_sync_order($c, (int)$oid);
    }
}

function tk_backfill_kenar(mysqli $c, bool $force = false): int {
    if (!tk_ensure($c) || !function_exists('st_ensure') || !st_ensure($c) || !d_col($c, 'sifarisler', 'kateqoriya_id')) return 0;
    tk_regate_finals($c);
    if (!$force) { $t = (int)(d_one($c, "SELECT v FROM stansiya_ayar WHERE k='kenar_bf_t'")['v'] ?? 0); if (time() - $t < 60) return 0; }
    $c->query("INSERT INTO stansiya_ayar (k, v) VALUES ('kenar_bf_t', '" . time() . "') ON DUPLICATE KEY UPDATE v='" . time() . "'");
    $ids = []; foreach (cat_all($c) as $x) if (array_intersect((array)$x['scopes'], ['cnc', 'suse', 'membran', 'shpon'])) $ids[] = (int)$x['id'];
    if (!$ids) return 0;
    $cond = implode(' OR ', array_map(fn($i) => "FIND_IN_SET($i, REPLACE(s.kateqoriya_id,' ',''))>0", $ids));
    $del = d_col($c, 'sifarisler', 'deleted_at') ? ' AND s.deleted_at IS NULL' : '';
    $n = 0;
    foreach (d_rows($c, "SELECT s.id FROM sifarisler s WHERE ($cond) AND s.status_slug NOT LIKE '%catdirildi%' AND s.status_slug NOT LIKE '%kuryer_qebul%'$del AND EXISTS (SELECT 1 FROM sifaris_tapshiriq t WHERE t.sifaris_id=s.id) ORDER BY s.id DESC LIMIT 300") as $r) $n += tk_add_missing_kenar($c, (int)$r['id']);
    return $n;
}

/** Mövcud sifariş üçün: kənar kateqoriya seçilib, amma hesabat tapşırığı yoxdur -> yarat və irəli apar. */
function tk_add_missing_kenar(mysqli $c, int $orderId): int {
    if ($orderId <= 0 || !tk_ensure($c) || !d_col($c, 'sifarisler', 'kateqoriya_id')) return 0;
    require_once __DIR__ . '/kenar_lib.php';
    $o = d_one($c, "SELECT kateqoriya_id FROM sifarisler WHERE id=$orderId"); if (!$o) return 0;
    $n = 0;
    foreach (array_filter(array_map('intval', explode(',', (string)$o['kateqoriya_id']))) as $cid) {
        tk_kenar_fix_steps($c, $cid);
        foreach (tk_steps($c, $cid) as $st) {
            $k = kn_type_of((string)($st['nov'] !== '' ? $st['nov'] : tk_slug((string)$st['ad']))); if ($k === '' || (int)$st['son'] === 1) continue;
            $have = false; foreach (d_rows($c, "SELECT nov FROM sifaris_tapshiriq WHERE sifaris_id=$orderId") as $t) if (kn_type_of((string)$t['nov']) === $k) { $have = true; break; }
            if ($have) continue;
            $stmt = $c->prepare("INSERT INTO sifaris_tapshiriq (sifaris_id, kateqoriya_id, sablon_id, ad, nov, usta_ids, rollar, sira, son, stansiya_id, qrup, status, created_at) VALUES (?,?,?,?,?,?,?,?,0,?, '', 'gozleyir', NOW())");
            if (!$stmt) continue;
            $sid = (int)$st['id']; $sira = (int)$st['sira']; $stn = (int)($st['stansiya_id'] ?? 0);
            $stmt->bind_param('iiissssii', $orderId, $cid, $sid, $st['ad'], $st['nov'], $st['usta_ids'], $st['rollar'], $sira, $stn);
            if ($stmt->execute()) $n++; $stmt->close();
        }
    }
    if ($n > 0) tk_advance($c, $orderId, true);
    return $n;
}

function tk_create_for_order(mysqli $c, int $orderId, array $catIds, array $choice = []): int {
    if ($orderId <= 0 || !tk_ensure($c)) return 0;
    if ((int)(d_one($c, "SELECT COUNT(*) AS n FROM sifaris_tapshiriq WHERE sifaris_id=$orderId")['n'] ?? 0) > 0) return 0;
    $all = []; foreach (cat_all($c) as $x) $all[$x['id']] = $x;
    $chains = [];
    foreach (array_filter(array_map('intval', $catIds)) as $id) {
        if (!isset($all[$id])) continue;
        if ($all[$id]['tip'] === 'combo') { foreach ($all[$id]['combo'] as $ch) $chains[$ch] = true; $chains[$id] = true; }
        else $chains[$id] = true;
    }
    $ins = $c->prepare("INSERT INTO sifaris_tapshiriq (sifaris_id, kateqoriya_id, sablon_id, ad, nov, usta_ids, rollar, sira, son, stansiya_id, qrup, status, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?, 'gozleyir', NOW())");
    if (!$ins) return 0;
    $n = 0; $finals = [];
    foreach (array_keys($chains) as $cid) {
        tk_kenar_fix_steps($c, (int)$cid);
        $stepsAll = tk_steps($c, $cid); $firstOf = [];
        foreach ($stepsAll as $s) { $q = trim((string)($s['qrup'] ?? '')); if ($q !== '' && !isset($firstOf[$q])) $firstOf[$q] = (int)$s['id']; }
        foreach ($stepsAll as $s) {
            $q = trim((string)($s['qrup'] ?? ''));
            if ($q !== '') { $want = (int)($choice[$q] ?? 0); $ids = array_column(array_filter($stepsAll, fn($x) => trim((string)($x['qrup'] ?? '')) === $q), 'id'); if (!in_array($want, array_map('intval', $ids), true)) $want = $firstOf[$q]; if ((int)$s['id'] !== $want) continue; }
            if ((int)$s['son'] === 1) { $key = $s['nov'] ?: tk_slug($s['ad']); if (!isset($finals[$key])) $finals[$key] = [$cid, $s]; continue; }
            $sid = (int)$s['id']; $sira = (int)$s['sira']; $son = 0;
            $stn = (int)($s['stansiya_id'] ?? 0);
            $qg = trim((string)($s['qrup'] ?? ''));
            $ins->bind_param('iiissssiiis', $orderId, $cid, $sid, $s['ad'], $s['nov'], $s['usta_ids'], $s['rollar'], $sira, $son, $stn, $qg);
            if ($ins->execute()) $n++;
        }
    }
    foreach ($finals as [$cid, $s]) {
        $sid = (int)$s['id']; $sira = (int)$s['sira']; $son = 1;
        $stn = (int)($s['stansiya_id'] ?? 0);
        $qg = '';
        $ins->bind_param('iiissssiiis', $orderId, $cid, $sid, $s['ad'], $s['nov'], $s['usta_ids'], $s['rollar'], $sira, $son, $stn, $qg);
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
/** is_emri_problem cədvəli və hedef_id sütunu varmı (d_table-dan fərqli olaraq "yoxdur" nəticəsini yadda saxlamır: cədvəl sonradan yarana bilər). */
function tk_prob_table(mysqli $c): bool {
    static $ok = false; if ($ok) return true;
    try { $q = $c->query("SHOW COLUMNS FROM is_emri_problem LIKE 'hedef_id'"); $ok = (bool)($q && $q->num_rows > 0); } catch (Throwable $e) { $ok = false; }
    return $ok;
}
function tk_advance(mysqli $c, int $orderId, bool $announceWaiting = false): void {
    tk_advance_core($c, $orderId, $announceWaiting);
    require_once __DIR__ . '/status_lib.php'; ss_sync_order($c, $orderId);
    try { require_once __DIR__ . '/wa_lib.php'; wa_auto_events($c, $orderId); } catch (Throwable $e) { error_log('wa_auto_events: ' . $e->getMessage()); }
}
/** Kənar iş (şüşə/CNC/membran) olan sifarişdə çatdırılmadan əvvəl MÜTLƏQ "Son yığım" mərhələsi olmalıdır; yoxdursa yaradılır. */
function tk_ensure_son_yigim(mysqli $c, int $orderId, array $rows): bool {
    require_once __DIR__ . '/kenar_lib.php';
    $kenarCat = 0; $have = false;
    foreach ($rows as $r) {
        if ((int)$r['son'] === 1) continue;
        if (kn_type_of((string)$r['nov']) !== '' && !$kenarCat) $kenarCat = (int)$r['kateqoriya_id'];
        if (in_array($r['nov'], ['laminant_yigim', 'mdf_son_yigim', 'son_yigim'], true) || kn_event_of((string)$r['nov']) === 'fabrik') $have = true;
    }
    if (!$kenarCat || $have) return false;
    $stn = 0; foreach (st_all($c) as $s) { $a = mb_strtolower((string)$s['ad'], 'UTF-8'); if (strpos($a, 'yığım') !== false || strpos($a, 'yigim') !== false) { $stn = (int)$s['id']; break; } }
    $st = $c->prepare("INSERT INTO sifaris_tapshiriq (sifaris_id, kateqoriya_id, sablon_id, ad, nov, usta_ids, rollar, sira, son, stansiya_id, qrup, status, created_at) VALUES (?,?,0,'Son yığım','son_yigim','','',900,0,?, '', 'gozleyir', NOW())");
    if (!$st) return false;
    $st->bind_param('iii', $orderId, $kenarCat, $stn); $ok = $st->execute(); $st->close();
    return (bool)$ok;
}

function tk_advance_core(mysqli $c, int $orderId, bool $announceWaiting = false): void {
    if (!tk_ensure($c)) return;
    require_once __DIR__ . '/kenar_lib.php'; kn_sync_from_tasks($c, $orderId);
    $code = (string)(d_one($c, "SELECT sifaris_id FROM sifarisler WHERE id=$orderId")['sifaris_id'] ?? $orderId);
    $rows = d_rows($c, "SELECT * FROM sifaris_tapshiriq WHERE sifaris_id=$orderId ORDER BY son ASC, sira ASC, id ASC");
    if (!$rows) return;
    /* müqavilə imzalanmayıb (və admin təsdiqi yoxdur): heç bir addım ustalara açılmır */
    require_once __DIR__ . '/muqavile_lib.php';
    if (mq_blocked($c, $orderId)) { $c->query("UPDATE sifaris_tapshiriq SET status='gozleyir' WHERE sifaris_id=$orderId AND status='aktiv'"); return; }
    if (tk_ensure_son_yigim($c, $orderId, $rows)) $rows = d_rows($c, "SELECT * FROM sifaris_tapshiriq WHERE sifaris_id=$orderId ORDER BY son ASC, sira ASC, id ASC");
    $toActivate = [];
    /* Ortaq son yığım: laminant/MDF son yığım addımı metal, şüşə, CNC, membran və s. bütün digər hissələr bitəndə açılır.
       Bu halda metal öz ayrıca "son yığım" addımını keçir (yığım ortaq mərhələdə edilir). */
    $joinNov = ['laminant_yigim', 'mdf_son_yigim', 'son_yigim'];
    $hasJoin = false; foreach ($rows as $r) if ((int)$r['son'] !== 1 && in_array($r['nov'], $joinNov, true)) $hasJoin = true;
    if ($hasJoin) foreach ($rows as $k => $r) if ((int)$r['son'] !== 1 && $r['nov'] === 'metal_son_yigim' && $r['status'] === 'gozleyir') {
        $c->query("UPDATE sifaris_tapshiriq SET status='bitdi' WHERE id=" . (int)$r['id'] . " AND status='gozleyir'"); $rows[$k]['status'] = 'bitdi';
    }
    $othersDone = true;
    if ($hasJoin) {
        foreach ($rows as $r) if ((int)$r['son'] !== 1 && !in_array($r['nov'], $joinNov, true) && $r['status'] !== 'bitdi') { $othersDone = false; break; }
        if ($othersDone && d_table($c, 'kenar_is') && d_one($c, "SELECT id FROM kenar_is WHERE sifaris_id=$orderId AND status NOT IN ('qebul','legv') LIMIT 1")) $othersDone = false;
    }
    $byChain = []; $finals = []; $nonFinalOpen = 0;
    foreach ($rows as $r) {
        if ((int)$r['son'] === 1) { $finals[] = $r; continue; }
        $byChain[(int)$r['kateqoriya_id']][] = $r;
        if ($r['status'] !== 'bitdi') $nonFinalOpen++;
    }
    foreach ($byChain as $chain) foreach ($chain as $r) {
        if ($r['status'] === 'bitdi') continue;
        if ($r['status'] === 'gozleyir' && (!$hasJoin || $othersDone || !in_array($r['nov'], $joinNov, true))) $toActivate[] = $r;
        break;
    }
    /* kənar iş (şüşə/CNC/membran) hələ fabrikə gəlməyibsə çatdırılma açılmır */
    if (d_table($c, 'kenar_is') && d_one($c, "SELECT id FROM kenar_is WHERE sifaris_id=$orderId AND status NOT IN ('qebul','legv') LIMIT 1")) {
        $nonFinalOpen++;
        $c->query("UPDATE sifaris_tapshiriq SET status='gozleyir' WHERE sifaris_id=$orderId AND son=1 AND status='aktiv'");
    }
    if ($nonFinalOpen === 0) foreach ($finals as $r) { if ($r['status'] === 'bitdi') continue; if ($r['status'] === 'gozleyir') $toActivate[] = $r; break; }
    /* geri qaytarılmış (qüsur yoxlanılır/düzəldilir) mərhələ düzələnə qədər açılmır */
    if (tk_prob_table($c) && $toActivate) {
        $held = array_map('intval', array_column(d_rows($c, "SELECT tapshiriq_id FROM is_emri_problem WHERE sifaris_id=$orderId AND status IN ('yoxlama','duzelir')"), 'tapshiriq_id'));
        if ($held) $toActivate = array_values(array_filter($toActivate, fn($r) => !in_array((int)$r['id'], $held, true)));
    }
    foreach ($toActivate as $r) {
        $id = (int)$r['id'];
        $c->query("UPDATE sifaris_tapshiriq SET status='aktiv' WHERE id=$id AND status='gozleyir'");
        tk_notify($c, (string)$r['usta_ids'], 'Yeni tapşırıq: ' . $r['ad'], "Sifariş $code üçün tapşırığın sırası çatdı. Başlaya bilərsiniz.", (string)$r['rollar'], (int)$r['stansiya_id']);
    }
    if ($announceWaiting) {
        $act = array_column($toActivate, 'id');
        foreach ($rows as $r) if (!in_array($r['id'], $act, true) && $r['status'] === 'gozleyir')
            tk_notify($c, (string)$r['usta_ids'], 'Gələcək tapşırıq: ' . $r['ad'], "Sifariş $code üçün tapşırıq hazırlanıb. Əvvəlki mərhələ bitəndən sonra aktiv olacaq, əvvəlcədən baxa bilərsiniz.", (string)$r['rollar'], (int)$r['stansiya_id']);
    }
}

/** Staff həmişə bacarır. Digərləri: konkret seçilibsə və ya tapşırığın rollarından birinə sahibdirsə. */
/** Sex rəisi rolu varmı (admin təyinatı kimi işçi təyin edə bilən rəhbər). */
function tk_is_lead(mysqli $c, int $uid): bool {
    static $m = [];
    if (!isset($m[$uid])) { $m[$uid] = false; foreach (tk_user_roles($c, $uid) as $r) if (in_array($r, ['sex rəisi', 'sex reisi', 'sexin rəisi'], true)) $m[$uid] = true; }
    return $m[$uid];
}
/** Admin və ya sex rəisi: tapşırığa işçi əlavə/çıxara bilər. */
function tk_can_manage(mysqli $c, int $uid, bool $isStaff): bool { return $isStaff || tk_is_lead($c, $uid); }
function tk_komek(array $task): array { return array_values(array_filter(array_map('intval', explode(',', (string)($task['komek_ids'] ?? ''))))); }

function tk_can_act(mysqli $c, array $task, int $userId, bool $isStaff): bool {
    if ($isStaff) return true;
    if (in_array($userId, array_map('intval', explode(',', (string)$task['usta_ids'])), true)) return true;
    if (in_array($userId, tk_komek($task), true)) return true;
    if ((int)($task['stansiya_id'] ?? 0) > 0 && st_user_ok($c, (int)$task['stansiya_id'], $userId)) return true;
    $need = tk_roles_unpack((string)($task['rollar'] ?? ''));
    return $need && array_intersect($need, tk_user_roles($c, $userId));
}

/** SQL şərti: bu istifadəçiyə aid tapşırıqlar (cədvəl alias-ı $a). */
function tk_visible_sql(mysqli $c, int $userId, string $a = 't'): string {
    $conds = ["FIND_IN_SET($userId, REPLACE($a.usta_ids,' ',''))", "FIND_IN_SET($userId, REPLACE($a.komek_ids,' ',''))"];
    foreach (tk_user_roles($c, $userId) as $r) $conds[] = "$a.rollar LIKE '%|" . str_replace(['\\', '%', '_', "'"], ['\\\\', '\\%', '\\_', "''"], $c->real_escape_string($r)) . "|%'";
    if ($sts = st_for_user($c, $userId)) $conds[] = "$a.stansiya_id IN (" . implode(',', $sts) . ')';
    return '(' . implode(' OR ', $conds) . ')';
}

/**
 * 'start' | 'finish' | 'force' (admin) | 'assign' (admin: kimə getsin). Qaytarır: [ok, mesaj]
 * start tapşırığı başlayan şəxsə bağlayır ("icraçı"); bitirməyi icraçı və ya admin edə bilər.
 */
function tk_action(mysqli $c, int $taskId, string $act, int $userId, bool $isStaff, array $opt = []): array {
    if (!tk_ensure($c)) return [false, 'Cədvəl yoxdur.'];
    $t = d_one($c, "SELECT * FROM sifaris_tapshiriq WHERE id=$taskId LIMIT 1");
    if (!$t) return [false, 'Tapşırıq tapılmadı.'];
    $mgr = tk_can_manage($c, $userId, $isStaff);
    if (!tk_can_act($c, $t, $userId, $isStaff) && !($mgr && in_array($act, ['komek_add', 'komek_del', 'assign'], true))) return [false, 'Bu tapşırıq sizə aid deyil.'];
    $oid = (int)$t['sifaris_id']; $icraci = (int)($t['icraci'] ?? 0);
    if ($act === 'start') {
        if ($t['status'] === 'gozleyir') return [false, 'Əvvəlki mərhələ hələ bitməyib, sıra gözləyin.'];
        if ($t['status'] !== 'aktiv') return [false, 'Tapşırıq artıq başlanıb.'];
        if (tk_prob_table($c) && d_one($c, "SELECT id FROM is_emri_problem WHERE hedef_id=$taskId AND status='yoxlama' LIMIT 1")) return [false, 'Növbəti mərhələ qüsur bildirib. Əvvəl yoxlayın: «Qüsur doğrudur» və ya «Qüsur yoxdur» seçin.'];
        $c->query("UPDATE sifaris_tapshiriq SET status='icrada', baslama=NOW(), icraci=$userId WHERE id=$taskId AND status='aktiv'");
        return [true, 'Tapşırıq başladı: ' . $t['ad']];
    }
    if ($act === 'finish') {
        if ($t['status'] === 'gozleyir') return [false, 'Əvvəlki mərhələ hələ bitməyib.'];
        if ($t['status'] === 'bitdi') return [false, 'Artıq bitib.'];
        if ($icraci > 0 && $icraci !== $userId && !$mgr && !in_array($userId, tk_komek($t), true)) return [false, 'Bu tapşırığı başqası icra edir.'];
        if (tk_prob_table($c) && d_one($c, "SELECT id FROM is_emri_problem WHERE hedef_id=$taskId AND status='yoxlama' LIMIT 1")) return [false, 'Növbəti mərhələ qüsur bildirib. Əvvəl yoxlayın: «Qüsur doğrudur» və ya «Qüsur yoxdur» seçin.'];
        $c->query("UPDATE sifaris_tapshiriq SET status='bitdi', bitme=NOW(), baslama=COALESCE(baslama, NOW()), icraci=COALESCE(icraci, $userId), bitirdi_user=$userId WHERE id=$taskId");
        /* düzəldilmiş (qüsuru təsdiqlənmiş) mərhələ bitdi: problem həll olunur, hold açılır, iş bildirən mərhələyə qayıdır */
        if (tk_prob_table($c)) $c->query("UPDATE is_emri_problem SET status='hell', hell_at=NOW(), hell_by=$userId, hell_qeyd='Qüsur düzəldildi, mərhələ yenidən təhvil verildi' WHERE hedef_id=$taskId AND status='duzelir'");
        /* çatdırılma (son mərhələ) bitəndə sifarişə ayrılmış materiallar avtomatik anbardan verilmiş sayılır */
        if ((int)$t['son'] === 1) { try { require_once __DIR__ . '/anbar_lib.php'; an_issue_order($c, $oid, $userId); } catch (Throwable $e) { error_log('anbar auto-issue: ' . $e->getMessage()); } }
        tk_advance($c, $oid);
        return [true, 'Tapşırıq bitdi: ' . $t['ad']];
    }
    if ($act === 'komek_add' || $act === 'komek_del') {
        if (!$mgr) return [false, 'Köməkçi təyin etmək yalnız admin və sex rəisi üçündür.'];
        if ($t['status'] === 'bitdi') return [false, 'Bitmiş tapşırığa işçi əlavə olunmur.'];
        $cur = tk_komek($t); $code = (string)(d_one($c, "SELECT sifaris_id FROM sifarisler WHERE id=$oid")['sifaris_id'] ?? $oid);
        if ($act === 'komek_del') {
            $u = (int)($opt['user'] ?? 0); $cur = array_values(array_diff($cur, [$u]));
            $c->query("UPDATE sifaris_tapshiriq SET komek_ids='" . implode(',', $cur) . "' WHERE id=$taskId");
            return [true, 'Köməkçi çıxarıldı.'];
        }
        $all = tk_users($c); $main = array_map('intval', explode(',', (string)$t['usta_ids'])); $add = [];
        foreach (array_unique(array_map('intval', (array)($opt['users'] ?? []))) as $u) if ($u > 0 && isset($all[$u]) && !in_array($u, $cur, true) && $u !== $icraci) $add[] = $u;
        if (!$add) return [false, 'İşçi seçin (artıq əlavə olunmuşlar təkrar əlavə edilmir).'];
        $cur = array_slice(array_merge($cur, $add), 0, 20);
        $c->query("UPDATE sifaris_tapshiriq SET komek_ids='" . implode(',', $cur) . "' WHERE id=$taskId");
        foreach ($add as $u) sx_call($c, $u, (int)($t['stansiya_id'] ?? 0), $taskId, 'komek', 'Köməkçi: ' . $t['ad'] . ' (sifariş ' . $code . ')', $userId); // sex ekranında çağırış
        tk_notify_ids($c, $add, 'Köməkçi kimi təyin olundunuz: ' . $t['ad'], "Sifariş $code üçün «" . $t['ad'] . "» işində iştirak edəcəksiniz.");
        return [true, implode(', ', array_map(fn($u) => $all[$u]['login'], $add)) . ' köməkçi kimi əlavə olundu: ' . $t['ad']];
    }
    if (!$isStaff && !($act === 'assign' && $mgr)) return [false, 'Əməliyyat tanınmadı.'];
    if ($act === 'force') {
        if ($t['status'] !== 'gozleyir') return [false, 'Tapşırıq artıq aktivdir.'];
        $c->query("UPDATE sifaris_tapshiriq SET status='aktiv' WHERE id=$taskId");
        tk_notify($c, (string)$t['usta_ids'], 'Yeni tapşırıq: ' . $t['ad'], 'Admin tapşırığı aktiv etdi. Başlaya bilərsiniz.', (string)$t['rollar'], (int)$t['stansiya_id']);
        return [true, 'Tapşırıq aktiv edildi (sıra gözlənmədən).'];
    }
    if ($act === 'reopen') {
        if ($t['status'] !== 'bitdi') return [false, 'Tapşırıq bitməyib, geri almaq lazım deyil.'];
        if (function_exists('kn_event_of') && kn_event_of((string)$t['nov']) !== '') return [false, 'Kənar sifariş mərhələsi geri alınmır.'];
        $kid = (int)$t['kateqoriya_id']; $sr = (int)$t['sira'];
        /* sonrakı mərhələ artıq başlayıbsa və ya bitibsə geri almaq olmaz */
        $blk = d_one($c, "SELECT ad FROM sifaris_tapshiriq WHERE sifaris_id=$oid AND id<>$taskId AND status IN ('icrada','bitdi')
            AND (son=1 OR (kateqoriya_id=$kid AND (sira>$sr OR (sira=$sr AND id>$taskId)))) LIMIT 1");
        if ($blk) return [false, 'Sonrakı mərhələ (' . $blk['ad'] . ') artıq başlayıb və ya bitib. Əvvəl onu geri alın.'];
        $c->query("UPDATE sifaris_tapshiriq SET status='aktiv', bitme=NULL, bitirdi_user=NULL WHERE id=$taskId AND status='bitdi'");
        $c->query("UPDATE sifaris_tapshiriq SET status='gozleyir' WHERE sifaris_id=$oid AND id<>$taskId AND status='aktiv'
            AND (son=1 OR (kateqoriya_id=$kid AND (sira>$sr OR (sira=$sr AND id>$taskId))))");
        tk_advance($c, $oid);
        return [true, 'Geri alındı, tapşırıq yenidən aktivdir: ' . $t['ad']];
    }
    if ($act === 'assign') {
        if ($t['status'] === 'bitdi') return [false, 'Bitmiş tapşırığın alıcısı dəyişmir.'];
        $roles = tk_roles_pack((array)($opt['roles'] ?? []));
        $users = implode(',', array_values(array_unique(array_filter(array_map('intval', (array)($opt['users'] ?? []))))));
        $st = $c->prepare('UPDATE sifaris_tapshiriq SET rollar=?, usta_ids=? WHERE id=?');
        if (!$st) return [false, 'Saxlanmadı.'];
        $st->bind_param('ssi', $roles, $users, $taskId); $st->execute(); $st->close();
        if (in_array($t['status'], ['aktiv', 'icrada'], true)) {
            $code = (string)(d_one($c, "SELECT sifaris_id FROM sifarisler WHERE id=$oid")['sifaris_id'] ?? $oid);
            $new = array_diff(tk_recipients($c, $users, $roles), tk_recipients($c, (string)$t['usta_ids'], (string)$t['rollar']));
            tk_notify_ids($c, $new, 'Yeni tapşırıq: ' . $t['ad'], "Sifariş $code üçün tapşırıq sizə yönləndirildi.");
        }
        return [true, 'Tapşırığın alıcıları yeniləndi: ' . $t['ad']];
    }
    return [false, 'Əməliyyat tanınmadı.'];
}

/** Hər rolu neçə istifadəçi daşıyır: [norm rol => say] (admin-ə superadmin də daxildir) */
function tk_role_holders(mysqli $c): array {
    $h = []; $seen = [];
    $add = function (int $uid, string $rol) use (&$h, &$seen) {
        $n = tk_role_norm($rol); if ($n === '') return;
        foreach (($n === 'superadmin' ? ['superadmin', 'admin'] : [$n]) as $k) if (!isset($seen[$k][$uid])) { $seen[$k][$uid] = 1; $h[$k] = ($h[$k] ?? 0) + 1; }
    };
    foreach (d_rows($c, 'SELECT id, rol FROM users') as $r) $add((int)$r['id'], (string)$r['rol']);
    if (d_table($c, 'user_roles') && d_col($c, 'user_roles', 'user_id')) foreach (d_rows($c, 'SELECT user_id, rol FROM user_roles') as $r) $add((int)$r['user_id'], (string)$r['rol']);
    return $h;
}
