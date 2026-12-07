<?php
/**
 * inc/station_lib.php - iş masaları (stansiyalar): kəsim mişarı, hesabat masası və s.
 *
 *  stansiyalar        : masa (ad, monitor üçün gizli token)
 *  stansiya_isciler   : masanın işçi siyahısı, sıra = üstünlük (1-ci əsas usta, sonrakılar ehtiyat)
 *  stansiya_teyin     : adminin "indi təyin et" qeydləri (user_id=0 -> avtomatik rejimə qayıt)
 *
 * Masaya kim düşür? 1) admin bu gün əl ilə təyin edibsə o; 2) yoxsa siyahıdakı BU GÜN İŞƏ GƏLMİŞ ilk işçi
 * (davamiyyət: köhnə isci_giris_cixis cədvəli); 3) heç kim yoxdursa boş, monitorda PIN ilə giriş olur.
 */
require_once __DIR__ . '/dash_lib.php';
require_once __DIR__ . '/kenar_lib.php';

function st_ensure(mysqli $c): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    $a = $c->query("CREATE TABLE IF NOT EXISTS stansiyalar (
        id INT AUTO_INCREMENT PRIMARY KEY,
        ad VARCHAR(80) NOT NULL,
        token VARCHAR(40) NOT NULL,
        sira INT NOT NULL DEFAULT 0,
        aktiv TINYINT(1) NOT NULL DEFAULT 1
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $b = $c->query("CREATE TABLE IF NOT EXISTS stansiya_isciler (
        id INT AUTO_INCREMENT PRIMARY KEY,
        stansiya_id INT NOT NULL,
        user_id INT NOT NULL,
        sira INT NOT NULL DEFAULT 0,
        UNIQUE KEY su (stansiya_id, user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $d = $c->query("CREATE TABLE IF NOT EXISTS stansiya_teyin (
        id INT AUTO_INCREMENT PRIMARY KEY,
        stansiya_id INT NOT NULL,
        user_id INT NOT NULL DEFAULT 0,
        tarix DATE NOT NULL,
        created_by INT NOT NULL DEFAULT 0,
        created_at DATETIME NULL,
        KEY st (stansiya_id, tarix)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $q = $c->query("SHOW COLUMNS FROM stansiyalar LIKE 'daimi_user'");
    if ($q && $q->num_rows === 0) $c->query("ALTER TABLE stansiyalar ADD COLUMN daimi_user INT NOT NULL DEFAULT 0");
    $c->query("CREATE TABLE IF NOT EXISTS stansiya_ayar (k VARCHAR(40) PRIMARY KEY, v VARCHAR(255) NOT NULL DEFAULT '') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    return $ok = (bool)($a && $b && $d);
}

/** Müvəqqəti test rejimi: davamiyyət yoxlanmır, siyahıdakı ilk işçi "işdədir" sayılır. */
function st_test_mode(mysqli $c): bool {
    static $v = null;
    if ($v === null) { st_ensure($c); $r = d_one($c, "SELECT v FROM stansiya_ayar WHERE k='test_rejim'"); $v = $r && $r['v'] === '1'; }
    return $v;
}
function st_set_test(mysqli $c, bool $on): void {
    st_ensure($c); $x = $on ? '1' : '0';
    $c->query("INSERT INTO stansiya_ayar (k, v) VALUES ('test_rejim', '$x') ON DUPLICATE KEY UPDATE v='$x'");
}

/** [id => sətir] */
function st_all(mysqli $c, bool $onlyActive = false): array {
    if (!st_ensure($c)) return [];
    $m = [];
    foreach (d_rows($c, 'SELECT * FROM stansiyalar' . ($onlyActive ? ' WHERE aktiv=1' : '') . ' ORDER BY sira ASC, id ASC') as $r) $m[(int)$r['id']] = $r;
    return $m;
}

function st_name(mysqli $c, int $sid): string { return st_all($c)[$sid]['ad'] ?? ''; }

/** Masanın işçiləri üstünlük sırası ilə (yalnız bazada hələ mövcud olanlar). */
function st_members(mysqli $c, int $sid): array {
    if (!st_ensure($c) || $sid <= 0) return [];
    return array_map('intval', array_column(d_rows($c, "SELECT m.user_id FROM stansiya_isciler m JOIN users u ON u.id=m.user_id WHERE m.stansiya_id=$sid ORDER BY m.sira ASC, m.id ASC"), 'user_id'));
}

/** İstifadəçinin üzv olduğu masaların id-ləri. */
function st_for_user(mysqli $c, int $uid): array {
    if (!st_ensure($c) || $uid <= 0) return [];
    return array_map('intval', array_column(d_rows($c, "SELECT stansiya_id FROM stansiya_isciler WHERE user_id=$uid"), 'stansiya_id'));
}

/** Bu gün işə gəlmiş istifadəçilər: [uid => ilk giriş vaxtı]. */
function st_present_today(mysqli $c): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $cache = [];
    if (!d_table($c, 'isci_giris_cixis') || !d_col($c, 'isci_giris_cixis', 'user_id') || !d_col($c, 'isci_giris_cixis', 'giris_vaxti')) return $cache;
    foreach (d_rows($c, 'SELECT user_id, MIN(giris_vaxti) AS ilk FROM isci_giris_cixis WHERE giris_vaxti >= CURDATE() AND giris_vaxti < DATE_ADD(CURDATE(), INTERVAL 1 DAY) GROUP BY user_id') as $r) $cache[(int)$r['user_id']] = (string)$r['ilk'];
    return $cache;
}


/**
 * Masada tapşırığı kim icra edir (PIN-siz).
 * 1) PIN ilə daxil olan varsa o. 2) Admin/sex rəisi tapşırığa işçi təyin edibsə (əsas və ya köməkçi), masadakı usta təyin olunanlardan biri deyilsə,
 * təyin olunan işçi adından icra olunur: PIN lazım deyil. 3) Əks halda masanın cari ustası (manual, daimi, avtomatik).
 */
function st_task_actor(mysqli $c, array $task, int $sid, int $pin = 0): int {
    if ($pin > 0) return $pin;
    $cur = (int)st_current($c, $sid)['uid'];
    $ids = [];
    foreach (explode(',', str_replace(' ', '', (string)($task['usta_ids'] ?? ''))) as $x) if ((int)$x > 0) $ids[] = (int)$x;
    $kom = [];
    foreach (explode(',', str_replace(' ', '', (string)($task['komek_ids'] ?? ''))) as $x) if ((int)$x > 0) $kom[] = (int)$x;
    $icraci = (int)($task['icraci'] ?? 0);
    $all = array_values(array_unique(array_merge($ids, $kom, $icraci > 0 ? [$icraci] : [])));
    if (!$all || ($cur > 0 && in_array($cur, $all, true))) return $cur;
    if ($icraci > 0) return $icraci;
    return $ids[0] ?? $kom[0];
}

/** @return array{uid:int,src:string} src: manual | daimi | auto | test | none */
function st_current(mysqli $c, int $sid): array {
    if (!st_ensure($c) || $sid <= 0) return ['uid' => 0, 'src' => 'none'];
    $m = d_one($c, "SELECT user_id FROM stansiya_teyin WHERE stansiya_id=$sid AND tarix=CURDATE() ORDER BY id DESC LIMIT 1");
    if ($m && (int)$m['user_id'] > 0 && d_one($c, 'SELECT id FROM users WHERE id=' . (int)$m['user_id'])) return ['uid' => (int)$m['user_id'], 'src' => 'manual'];
    $dm = d_one($c, "SELECT s.daimi_user FROM stansiyalar s JOIN users u ON u.id=s.daimi_user WHERE s.id=$sid AND s.daimi_user>0");
    if ($dm) return ['uid' => (int)$dm['daimi_user'], 'src' => 'daimi'];
    $mem = st_members($c, $sid);
    if (st_test_mode($c)) return $mem ? ['uid' => $mem[0], 'src' => 'test'] : ['uid' => 0, 'src' => 'none'];
    $present = st_present_today($c);
    foreach ($mem as $uid) if (isset($present[$uid])) return ['uid' => $uid, 'src' => 'auto'];
    return ['uid' => 0, 'src' => 'none'];
}

/** Masa tapşırığı üçün bildiriş alacaqlar: cari usta; yoxdursa masanın bütün işçiləri. */
function st_notify_ids(mysqli $c, int $sid): array {
    if ($sid <= 0) return [];
    $cur = st_current($c, $sid);
    return $cur['uid'] > 0 ? [$cur['uid']] : st_members($c, $sid);
}

/** Bu istifadəçi bu masada işləyə bilərmi? (siyahıda və ya cari təyin olunmuş) */
function st_user_ok(mysqli $c, int $sid, int $uid): bool {
    if ($sid <= 0 || $uid <= 0) return false;
    return in_array($uid, st_members($c, $sid), true) || st_current($c, $sid)['uid'] === $uid;
}

/** PIN saxlanan sütunlar (köhnə sistemdən: giris_kodu, device_pin). */
function st_pin_cols(mysqli $c): array {
    $cols = [];
    foreach (['giris_kodu', 'device_pin'] as $x) { $q = $c->query("SHOW COLUMNS FROM `users` LIKE '$x'"); if ($q && $q->num_rows > 0) $cols[] = $x; }
    return $cols;
}

function st_pin_of(mysqli $c, int $uid): string {
    $cols = st_pin_cols($c); if (!$cols || $uid <= 0) return '';
    $r = d_one($c, 'SELECT ' . implode(', ', array_map(fn($x) => "`$x`", $cols)) . ' FROM users WHERE id=' . $uid);
    foreach ($cols as $x) if (trim((string)($r[$x] ?? '')) !== '') return trim((string)$r[$x]);
    return '';
}

/** PIN-ə görə istifadəçi: yalnız bu masanın işçisi (və ya admin). 0 = tapılmadı. */
function st_pin_find(mysqli $c, int $sid, string $pin): int {
    $pin = trim($pin); $cols = st_pin_cols($c);
    if ($pin === '' || !$cols) return 0;
    $w = []; foreach ($cols as $x) $w[] = "`$x` = '" . $c->real_escape_string($pin) . "'";
    foreach (d_rows($c, 'SELECT id' . (d_col($c, 'users', 'rol') ? ', rol' : ", '' AS rol") . ' FROM users WHERE ' . implode(' OR ', $w)) as $r) {
        $uid = (int)$r['id'];
        if (in_array(strtolower((string)$r['rol']), ['admin', 'superadmin'], true) || in_array($uid, st_members($c, $sid), true)) return $uid;
    }
    return 0;
}

/** PIN təyin et. Qaytarır: '' (ok) və ya xəta mətni. */
function st_pin_set(mysqli $c, int $uid, string $pin): string {
    $pin = trim($pin);
    $cols = st_pin_cols($c);
    if (!in_array('giris_kodu', $cols, true)) { $c->query("ALTER TABLE users ADD COLUMN giris_kodu VARCHAR(32) NULL"); $cols = st_pin_cols($c); }
    if (!in_array('giris_kodu', $cols, true)) return 'PIN sütunu yaradıla bilmədi.';
    if ($pin !== '') {
        if (!preg_match('/^[0-9A-Za-z]{3,16}$/', $pin)) return 'PIN 3-16 simvol (rəqəm/hərf) olmalıdır.';
        $w = []; foreach ($cols as $x) $w[] = "`$x` = '" . $c->real_escape_string($pin) . "'";
        if (d_one($c, 'SELECT id FROM users WHERE id<>' . $uid . ' AND (' . implode(' OR ', $w) . ') LIMIT 1')) return 'Bu PIN başqa istifadəçidə var.';
    }
    $st = $c->prepare('UPDATE users SET giris_kodu=? WHERE id=?');
    if (!$st) return 'Saxlanmadı.';
    $v = $pin === '' ? null : $pin; $st->bind_param('si', $v, $uid); $st->execute(); $st->close();
    return '';
}

function st_token(): string { return bin2hex(random_bytes(12)); }

function st_url(array $st): string {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'axcaerp.com') . '/stansiya.php?s=' . (int)$st['id'] . '&k=' . $st['token'];
}

/** "3 saat 20 dəq" */
function st_dur(int $sec): string {
    if ($sec < 60) return $sec > 0 ? '< 1 dəq' : '0';
    $h = intdiv($sec, 3600); $m = intdiv($sec % 3600, 60);
    return ($h ? $h . ' saat ' : '') . ($m || !$h ? $m . ' dəq' : '');
}

/** Tapşırığın hesabat növü ('laminant', 'mdf') və ya '' (hesabat formu yoxdur). nov = addım adının slug-ı. */
function st_report_type(string $nov): string {
    if (!str_ends_with($nov, '_hesabat')) return '';
    $t = substr($nov, 0, -8);
    return in_array($t, ['laminant', 'mdf'], true) ? $t : '';
}

/**
 * Boyaxana mərhələsi (addımın adının slug-ına görə). Qaytarır və ya null:
 * key, mat (mdf|metal), kind (cila|boya), label, no, total, color, icon, hint, next_old / prev_old (köhnə sifariş statusu, yalnız MDF)
 * MDF: 1 ön cila → 2 astar (ön boya) → 3 son cila → 4 son boya. Metal: 1 ön cila → 2 son cila → 3 boya.
 */
function st_paint_stage(string $nov): ?array {
    static $defs = [
        'mdf_on_cila'    => ['mdf', 'cila', 'MDF ön cila', 1, '#7c3aed', 'bi-stars', 'Səthi zımparalayıb hamarlayın. Bitəndə iş astar boyaya keçir.', 'mdf_astar_boya', ''],
        'mdf_astar'      => ['mdf', 'boya', 'MDF astar (ön boya)', 2, '#d97706', 'bi-palette', 'Astar boyanı vurun, qurumağa buraxın. Bitəndə iş son cilaya keçir.', 'mdf_son_cila', 'mdf_on_cila'],
        'mdf_son_cila'   => ['mdf', 'cila', 'MDF son cila', 3, '#2563eb', 'bi-stars', 'Astarın üzərini incə cilalayın. Bitəndə iş son boyaya keçir.', 'mdf_son_boya', 'mdf_astar_boya'],
        'mdf_son_boya'   => ['mdf', 'boya', 'MDF son boya', 4, '#dc2626', 'bi-palette-fill', 'Sifarişdəki rəngdə son boyanı vurun. Bitəndə iş son yığıma keçir.', 'mdf_son_yigim', 'mdf_son_cila'],
        'metal_on_cila'  => ['metal', 'cila', 'Metal ön cila', 1, '#64748b', 'bi-stars', 'Metal detalları ilk cilalayın. Bitəndə növbəti mərhələ açılır.', '', ''],
        'metal_son_cila' => ['metal', 'cila', 'Metal son cila', 2, '#0891b2', 'bi-stars', 'Qaynaqdan sonra metalı son cilalayın.', '', ''],
        'metal_boya'     => ['metal', 'boya', 'Metal boya', 3, '#b45309', 'bi-palette-fill', 'Sifarişdəki rəngdə metalı boyayın.', '', ''],
    ];
    $key = null;
    if (str_starts_with($nov, 'mdf_')) {
        if (str_contains($nov, 'son_boya')) $key = 'mdf_son_boya';
        elseif (str_contains($nov, 'son_cila')) $key = 'mdf_son_cila';
        elseif (str_contains($nov, 'on_cila')) $key = 'mdf_on_cila';
        elseif (str_contains($nov, 'astar') || str_contains($nov, 'on_boya') || str_contains($nov, 'boya')) $key = 'mdf_astar';
    } elseif (str_starts_with($nov, 'metal_')) {
        if (str_contains($nov, 'son_cila')) $key = 'metal_son_cila';
        elseif (str_contains($nov, 'on_cila')) $key = 'metal_on_cila';
        elseif (str_contains($nov, 'boya') && !str_contains($nov, 'toz')) $key = 'metal_boya';
    }
    if ($key === null) return null;
    $d = $defs[$key]; $total = count(array_filter($defs, fn($x) => $x[0] === $d[0]));
    $all = []; foreach ($defs as $k => $x) if ($x[0] === $d[0]) $all[$k] = ['label' => $x[2], 'no' => $x[3], 'color' => $x[4]];
    return ['key' => $key, 'mat' => $d[0], 'kind' => $d[1], 'label' => $d[2], 'no' => $d[3], 'total' => $total, 'color' => $d[4], 'icon' => $d[5], 'hint' => $d[6], 'next_old' => $d[7], 'prev_old' => $d[8], 'all' => $all];
}

/** Tapşırığın xüsusi ekranı: [fayl, düymə yazısı, "ekransız bitir" yazısı] və ya null. */
function st_task_screen(string $nov): ?array {
    if (st_report_type($nov) !== '') return ['hesabat.php', 'Hesabatı doldur', 'Hesabatsız bitir'];
    if (str_ends_with($nov, '_kesim') && in_array(substr($nov, 0, -6), ['laminant', 'mdf'], true)) return ['kesim.php', 'Kəsim siyahısını aç', 'Kəsimi əl ilə bitir'];
    if (str_ends_with($nov, '_pvs') && in_array(substr($nov, 0, -4), ['laminant', 'mdf'], true)) return ['pvs.php', 'PVS siyahısını aç', 'PVS-i əl ilə bitir'];
    if (in_array($nov, ['metal_kesim', 'metal_on_cila', 'metal_qaynaq', 'metal_son_cila', 'metal_son_yigim'], true)) return ['metal.php', 'Mərhələ siyahısını aç', 'Əl ilə bitir'];
    if (st_paint_stage($nov) !== null) return ['boya.php', 'Mərhələni aç', 'Əl ilə bitir'];
    if ($nov === 'metal_hesabat') return ['metal_hesabat.php', 'Metal hesabatını doldur', 'Hesabatsız bitir'];
    if (function_exists('kn_type_of') && kn_type_of($nov) !== '') return ['kenar_hesabat.php', 'Kənar sifariş hesabatını doldur', 'Hesabatsız bitir'];
    if ($nov === 'metal_toz_boya') return ['catdirilma.php', 'Sürücü işlərini aç', 'Əl ilə bitir'];
    if (str_contains($nov, 'catdirilma')) return ['catdirilma.php', 'Çatdırılma masasını aç', 'Əl ilə bitir'];
    if (str_ends_with($nov, '_yigim')) return ['yigim.php', 'Yığım təlimatını aç', 'Yığımı əl ilə bitir'];
    return null;
}
