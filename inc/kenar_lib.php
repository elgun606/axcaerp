<?php
/**
 * inc/kenar_lib.php - kənar (outsource) sifarişlər: CNC, şüşə, membran.
 * Axın: hesabat (kenar_hesabat.php) → təchizatçıya WhatsApp mesajı + təsdiq linki (kenar_tesdiq.php)
 *       → "Sexdən sürücüyə detal verilməlidir" = bəli: sürücüyə "aparmaq" işi dərhal düşür
 *       → təchizatçı linkdə "Hazırdır" basanda bizə bildiriş + sürücüyə "gətirmək" işi avtomatik düşür.
 */
require_once __DIR__ . '/surucu_is_lib.php';

function kn_types(): array {
    return [
        'cnc'     => ['CNC', 'cnc_apar', 'cnc_getir'],
        'suse'    => ['Şüşə / güzgü', 'detal_apar', 'sushe_getir'],
        'membran' => ['Membran', 'detal_apar', 'membran_getir'],
        'shpon'   => ['Şpon', 'detal_apar', 'shpon_getir'],
    ];
}

/** nov (məs. "cnc_hesabat") -> növ açarı və ya '' */
/** növ açarı => qısa ad (statuslarda {n}) */
function kn_type_names(): array { return ['cnc' => 'CNC', 'suse' => 'Şüşə', 'membran' => 'Membran', 'shpon' => 'Şpon']; }

function kn_type_of(string $nov): string {
    if (!str_ends_with($nov, '_hesabat')) return '';
    $t = substr($nov, 0, -8);
    if (isset(kn_types()[$t])) return $t;
    foreach (['cnc' => ['cnc'], 'membran' => ['membran'], 'suse' => ['suse', 'sushe', 'sus_', 'guzgu'], 'shpon' => ['shpon', 'spon']] as $k => $pre) foreach ($pre as $p) if (strpos($t, $p) === 0) return $k;
    return '';
}

function kn_ensure(mysqli $c): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    si_ensure($c);
    $a = $c->query("CREATE TABLE IF NOT EXISTS kenar_is (
        id INT AUTO_INCREMENT PRIMARY KEY, sifaris_id INT NOT NULL, tapshiriq_id INT NOT NULL DEFAULT 0, tip VARCHAR(20) NOT NULL,
        tedarukcu VARCHAR(120) NOT NULL DEFAULT '', telefon VARCHAR(40) NOT NULL DEFAULT '', aciqlama TEXT NULL,
        token VARCHAR(40) NOT NULL, status VARCHAR(12) NOT NULL DEFAULT 'gonderildi', sexden_surucu TINYINT(1) NOT NULL DEFAULT 0,
        qiymet DECIMAL(12,2) NULL, texmini_tarix DATE NULL, apar_is_id INT NOT NULL DEFAULT 0, getir_is_id INT NOT NULL DEFAULT 0,
        created_by VARCHAR(80) NOT NULL DEFAULT '', created_at DATETIME NULL, tesdiq_at DATETIME NULL, hazir_at DATETIME NULL, qebul_at DATETIME NULL,
        UNIQUE KEY tk (token), KEY so (sifaris_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $b = $c->query("CREATE TABLE IF NOT EXISTS kenar_is_detal (
        id INT AUTO_INCREMENT PRIMARY KEY, kenar_id INT NOT NULL, en INT NOT NULL DEFAULT 0, uzunluq INT NOT NULL DEFAULT 0,
        miqdar INT NOT NULL DEFAULT 1, qeyd VARCHAR(255) NOT NULL DEFAULT '', KEY k (kenar_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS tedarukculer (id INT AUTO_INCREMENT PRIMARY KEY, ad VARCHAR(120) NOT NULL, telefon VARCHAR(40) NOT NULL DEFAULT '')");
    return $ok = (bool)($a && $b);
}

function kn_suppliers(mysqli $c): array {
    kn_ensure($c);
    $tel = d_pick($c, 'tedarukculer', ['telefon', 'tel', 'phone']);
    $out = [];
    foreach (d_rows($c, 'SELECT id, ad' . ($tel !== '' ? ", `$tel` AS tel" : ", '' AS tel") . ' FROM tedarukculer ORDER BY ad ASC') as $r) $out[] = ['id' => (int)$r['id'], 'ad' => (string)$r['ad'], 'tel' => (string)$r['tel']];
    return $out;
}

function kn_base_url(): string {
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'axcaerp.com');
}
function kn_link(array $k): string { return kn_base_url() . '/kenar_tesdiq.php?t=' . $k['token']; }

/** WhatsApp mətni (təchizatçıya): sifariş, ölçülər, təsdiq linki */
function kn_message(mysqli $c, array $k): string {
    $T = kn_types()[$k['tip']] ?? ['Kənar iş'];
    $o = d_one($c, 'SELECT ' . (d_col($c, 'sifarisler', 'sifaris_id') ? 'sifaris_id' : 'id') . ' AS kod FROM sifarisler WHERE id=' . (int)$k['sifaris_id']);
    $m = "*Yeni sifariş: " . $T[0] . "* (№ " . ($o['kod'] ?? $k['sifaris_id']) . ")\n";
    if (trim((string)$k['aciqlama']) !== '') $m .= trim((string)$k['aciqlama']) . "\n";
    $det = d_rows($c, 'SELECT * FROM kenar_is_detal WHERE kenar_id=' . (int)$k['id'] . ' ORDER BY id');
    if ($det) { $m .= "------------------\n"; foreach ($det as $d) $m .= '▪ ' . ((int)$d['en'] > 0 || (int)$d['uzunluq'] > 0 ? $d['en'] . 'x' . $d['uzunluq'] . ' mm ' : '') . '(' . $d['miqdar'] . ' ədəd)' . ($d['qeyd'] !== '' ? ' ' . $d['qeyd'] : '') . "\n"; }
    $m .= "------------------\n";
    $m .= "Qiyməti və hazır olma tarixini bildirmək üçün, hazır olanda isə \"Hazırdır\" düyməsini basmaq üçün link:\n" . kn_link($k);
    return $m;
}

function kn_wa_url(mysqli $c, array $k): string {
    $tel = preg_replace('/\D/', '', (string)$k['telefon']);
    if (strlen($tel) === 9) $tel = '994' . $tel; elseif (strlen($tel) === 10 && $tel[0] === '0') $tel = '994' . substr($tel, 1);
    return 'https://wa.me/' . $tel . '?text=' . rawurlencode(kn_message($c, $k));
}

/** Hesabatdan yarat. Qaytarır [ok, mesaj, kenar_id] */
function kn_create(mysqli $c, int $oid, int $taskId, string $tip, string $sup, string $tel, string $desc, array $parts, int $sexden, string $by): array {
    if (!kn_ensure($c)) return [false, 'Cədvəllər yaradıla bilmədi.', 0];
    if (!isset(kn_types()[$tip])) return [false, 'Növ tanınmadı.', 0];
    $sup = mb_substr(trim($sup), 0, 120); $tel = mb_substr(trim($tel), 0, 40);
    if ($sup === '') return [false, 'Təchizatçını seçin və ya yazın.', 0];
    $clean = [];
    foreach ($parts as $p) {
        $en = max(0, (int)($p['en'] ?? 0)); $uz = max(0, (int)($p['uz'] ?? 0)); $mq = max(1, (int)($p['mq'] ?? 1)); $q = mb_substr(trim((string)($p['q'] ?? '')), 0, 255);
        if ($en === 0 && $uz === 0 && $q === '') continue;
        $clean[] = [$en, $uz, $mq, $q];
    }
    $desc = mb_substr(trim($desc), 0, 2000);
    if (!$clean && $desc === '') return [false, 'Ən azı bir detal və ya açıqlama yazın.', 0];
    $tok = bin2hex(random_bytes(12)); $sx = max(0, min(2, $sexden));
    $st = $c->prepare("INSERT INTO kenar_is (sifaris_id, tapshiriq_id, tip, tedarukcu, telefon, aciqlama, token, sexden_surucu, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?, NOW())");
    if (!$st) return [false, 'Yazıla bilmədi.', 0];
    $st->bind_param('iisssssis', $oid, $taskId, $tip, $sup, $tel, $desc, $tok, $sx, $by);
    if (!$st->execute()) { $st->close(); return [false, 'Yazıla bilmədi.', 0]; }
    $kid = (int)$st->insert_id; $st->close();
    $ds = $c->prepare('INSERT INTO kenar_is_detal (kenar_id, en, uzunluq, miqdar, qeyd) VALUES (?,?,?,?,?)');
    if ($ds) { foreach ($clean as [$en, $uz, $mq, $q]) { $ds->bind_param('iiiis', $kid, $en, $uz, $mq, $q); $ds->execute(); } $ds->close(); }
    // təchizatçı yeni adla yazılıbsa siyahıya əlavə et
    $e = $c->real_escape_string($sup);
    if (!d_one($c, "SELECT id FROM tedarukculer WHERE ad='$e' LIMIT 1")) {
        $tc = d_pick($c, 'tedarukculer', ['telefon', 'tel', 'phone']);
        $c->query($tc !== '' ? "INSERT INTO tedarukculer (ad, `$tc`) VALUES ('$e', '" . $c->real_escape_string($tel) . "')" : "INSERT INTO tedarukculer (ad) VALUES ('$e')");
    }
    $k = d_one($c, "SELECT * FROM kenar_is WHERE id=$kid");
    $msg = 'Təchizatçıya göndərildi.';
    if ($sx === 1) {
        $jid = kn_make_apar($c, $k, $desc, $by);
        if ($jid > 0) $msg .= ' Sürücüyə "apar" işi düşdü.';
    } elseif ($sx === 2) $msg .= ' Təchizatçı təsdiqləyəndən sonra sürücüyə "apar" işi düşəcək.';
    return [true, $msg, $kid];
}

function kn_notify_admins(mysqli $c, string $title, string $body): void {
    $ids = array_column(d_rows($c, "SELECT id FROM users WHERE LOWER(COALESCE(rol,'')) IN ('admin','superadmin')"), 'id');
    if ($ids) tk_notify_ids($c, array_map('intval', $ids), $title, $body);
}

/** Sürücüyə "apar" işi: sexdən detalları təchizatçıya aparmaq (bir dəfə). Qaytarır: iş id və ya 0 */
function kn_make_apar(mysqli $c, array $k, string $desc, string $by): int {
    $kid = (int)$k['id']; $T = kn_types()[$k['tip']] ?? ['Kənar iş', 'detal_apar', 'diger'];
    $ex = (int)(d_one($c, "SELECT apar_is_id FROM kenar_is WHERE id=$kid")['apar_is_id'] ?? 0);
    if ($ex > 0) return $ex;
    [$ok, , $jid] = si_create($c, $T[1], $T[0] . ': detalları təchizatçıya apar (' . $k['tedarukcu'] . ')', $k['tedarukcu'] . ((string)$k['telefon'] !== '' ? ' · ' . $k['telefon'] : ''), '', 0, '', 'Sifariş №' . $k['sifaris_id'] . ($desc !== '' ? '. ' . mb_substr($desc, 0, 150) : ''), $by);
    if (!$ok) return 0;
    $c->query('UPDATE surucu_isler SET sifaris_id=' . (int)$k['sifaris_id'] . ", kenar_id=$kid WHERE id=$jid");
    $c->query("UPDATE kenar_is SET apar_is_id=$jid WHERE id=$kid");
    return (int)$jid;
}

/** Təsdiqdən sonra: sexdən aparılmalıdırsa status "apar" (apar işi düşür), yoxsa dərhal "götür" işi düşür. */
function kn_after_confirm(mysqli $c, array $k, string $note): void {
    $kid = (int)$k['id'];
    if ((int)$k['sexden_surucu'] === 2 && (int)($k['apar_is_id'] ?? 0) === 0) {
        $c->query("UPDATE kenar_is SET status='apar' WHERE id=$kid AND status IN ('gonderildi','tesdiq')");
        kn_make_apar($c, $k, (string)($k['aciqlama'] ?? ''), mb_substr((string)$k['tedarukcu'], 0, 80));
    } else kn_make_getir($c, $k, $note, mb_substr((string)$k['tedarukcu'], 0, 80));
}

/** Sürücüyə "gətir" işi (bir kənar iş üçün yalnız bir dəfə). Qaytarır: iş id və ya 0 */
function kn_make_getir(mysqli $c, array $k, string $note, string $by): int {
    $kid = (int)$k['id']; $T = kn_types()[$k['tip']] ?? ['Kənar iş', 'diger', 'diger'];
    $ex = (int)(d_one($c, "SELECT getir_is_id FROM kenar_is WHERE id=$kid")['getir_is_id'] ?? 0);
    if ($ex > 0) return $ex;
    [$ok, , $jid] = si_create($c, $T[2], $T[0] . ': hazır işi götür (' . $k['tedarukcu'] . ')', $k['tedarukcu'] . ((string)$k['telefon'] !== '' ? ' · ' . $k['telefon'] : ''), '', 0, '', 'Sifariş №' . $k['sifaris_id'] . '. ' . $note, $by);
    if (!$ok) return 0;
    $c->query('UPDATE surucu_isler SET sifaris_id=' . (int)$k['sifaris_id'] . ", kenar_id=$kid WHERE id=$jid");
    $c->query("UPDATE kenar_is SET getir_is_id=$jid WHERE id=$kid");
    return (int)$jid;
}

/** Təchizatçı qiymət/tarix təsdiqi: sürücüyə dərhal "götür" işi düşür (hazır olma tarixi qeyddə) */
function kn_confirm(mysqli $c, array $k, ?float $qiymet, string $tarix): void {
    $td = preg_match('/^\d{4}-\d{2}-\d{2}$/', $tarix) ? $tarix : null;
    $st = $c->prepare("UPDATE kenar_is SET status='tesdiq', qiymet=?, texmini_tarix=?, tesdiq_at=NOW() WHERE id=? AND status='gonderildi'");
    if ($st) { $kid = (int)$k['id']; $st->bind_param('dsi', $qiymet, $td, $kid); $st->execute(); $st->close(); }
    kn_event_done($c, (int)$k['sifaris_id'], (string)$k['tip'], 'tesdiq');
    kn_after_confirm($c, $k, 'Təchizatçı təsdiqlədi' . ($td ? ', hazır olma tarixi: ' . $td : '') . '.');
    kn_notify_admins($c, 'Təchizatçı təsdiqlədi: ' . $k['tedarukcu'], 'Sifariş №' . $k['sifaris_id'] . ' (' . (kn_types()[$k['tip']][0] ?? '') . ')' . ($qiymet ? ', qiymət ' . number_format($qiymet, 2) . ' ₼' : '') . ($td ? ', hazır olma: ' . $td : '') . '. Sürücüyə iş düşdü.');
}

/** "Hazırdır" (təchizatçı və ya admin): bildiriş; sürücü işi yoxdursa yaradılır, varsa yenilənir */
function kn_ready(mysqli $c, array $k, string $by): bool {
    if (in_array($k['status'], ['hazir', 'yolda', 'qebul'], true)) return false;
    $kid = (int)$k['id']; $T = kn_types()[$k['tip']] ?? ['Kənar iş', 'diger', 'diger'];
    $c->query("UPDATE kenar_is SET status='hazir', hazir_at=NOW() WHERE id=$kid");
    $jid = kn_make_getir($c, $k, 'Təchizatçı "Hazırdır" bildirdi.', $by);
    if ($jid > 0) $c->query("UPDATE surucu_isler SET qeyd=CONCAT(COALESCE(qeyd,''), ' HAZIRDIR - götürə bilərsiniz.') WHERE id=$jid AND status<>'bitdi' AND qeyd NOT LIKE '%HAZIRDIR%'");
    kn_notify_admins($c, 'HAZIRDIR: ' . $k['tedarukcu'], 'Sifariş №' . $k['sifaris_id'] . ' (' . $T[0] . ') hazırdır. Sürücü götürə bilər.');
    return true;
}

/** hesabat_bolmeleri-də cnc / suse / membran bölmələri olsun (sifarişin "Bölmələr üzrə status"u üçün). */
function kn_ensure_bolme(mysqli $c): void {
    static $done = false; if ($done) return; $done = true;
    if (!d_table($c, 'hesabat_bolmeleri') || !d_col($c, 'hesabat_bolmeleri', 'slug')) return;
    $ad = d_pick($c, 'hesabat_bolmeleri', ['ad', 'title', 'name']);
    foreach (['cnc' => 'CNC', 'suse' => 'Şüşə / güzgü', 'membran' => 'Membran', 'shpon' => 'Şpon'] as $slug => $name) {
        if (d_one($c, "SELECT id FROM hesabat_bolmeleri WHERE LOWER(slug)='$slug' LIMIT 1")) continue;
        $cols = ['slug']; $vals = ["'$slug'"];
        if ($ad !== '') { $cols[] = $ad; $vals[] = "'" . $c->real_escape_string($name) . "'"; }
        if (d_col($c, 'hesabat_bolmeleri', 'aktiv')) { $cols[] = 'aktiv'; $vals[] = '1'; }
        $c->query('INSERT INTO hesabat_bolmeleri (`' . implode('`,`', $cols) . '`) VALUES (' . implode(',', $vals) . ')');
    }
}

/** Sifarişin kənar tapşırıqlarına uyğun bölmə sətirləri sifaris_hesabat_bolmeleri-də olsun (köhnə sifarişlər də). */
function kn_link_order(mysqli $c, int $oid): void {
    if ($oid <= 0 || !d_table($c, 'sifaris_hesabat_bolmeleri') || !d_table($c, 'sifaris_tapshiriq')) return;
    kn_ensure_bolme($c);
    $seen = [];
    foreach (d_rows($c, "SELECT nov FROM sifaris_tapshiriq WHERE sifaris_id=$oid") as $t) {
        $k = kn_type_of((string)$t['nov']); if ($k === '' || isset($seen[$k])) continue; $seen[$k] = 1;
        $b = d_one($c, "SELECT id FROM hesabat_bolmeleri WHERE LOWER(slug)='$k' LIMIT 1");
        if ($b) $c->query('INSERT IGNORE INTO sifaris_hesabat_bolmeleri (sifaris_id, bolme_id) VALUES (' . $oid . ', ' . (int)$b['id'] . ')');
    }
}

/** Kənar sifariş statuslarının standart mətnləri ({n} = CNC / Şüşə / Membran). Admin statuslar.php-dən dəyişir. */
function kn_label_defaults(): array {
    return [
        'hesabat'    => ['Hesabat verilməyib', '{n} hesabat tələb olunur'],
        'gonderildi' => ['Hesabat təchizatçıya göndərilib, təsdiq gözlənilir', '{n}: təchizatçı təsdiqi gözlənilir'],
        'apar'       => ['Təsdiqləndi, sexdən təchizatçıya detal aparılmalıdır', '{n}: sürücü detalları təchizatçıya aparmalıdır'],
        'tesdiq'     => ['Təchizatçı təsdiqləyib, hazırlayır', '{n}: təchizatçıda hazırlanır'],
        'hazir'      => ['Təchizatçı "Hazırdır" bildirib', '{n} hazırdır: sürücü götürməlidir'],
        'yolda'      => ['Sürücü götürüb, yoldadır', '{n} yoldadır: sürücü götürdü'],
        'qebul'      => ['Sürücü fabrikə təhvil verib', '{n} fabrikdədir'],
        'yigim'      => ['Hamısı hazırdır, son yığım gözlənilir', 'Son yığım tələb olunur'],
    ];
}

function kn_label(mysqli $c, string $key, string $n = '', string $tip = ''): string {
    static $db = null;
    if ($db === null) {
        $db = [];
        $c->query("CREATE TABLE IF NOT EXISTS kenar_status_ad (k VARCHAR(40) NOT NULL PRIMARY KEY, ad VARCHAR(160) NOT NULL DEFAULT '') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $col = d_one($c, "SHOW COLUMNS FROM kenar_status_ad LIKE 'k'");
        if ($col && stripos((string)$col['Type'], 'varchar(20)') !== false) $c->query('ALTER TABLE kenar_status_ad MODIFY k VARCHAR(40) NOT NULL');
        $rows = d_rows($c, 'SELECT k, ad FROM kenar_status_ad');
        /* köhnə (növsüz) yazılar şüşə üçün yazılmışdı: şüşəyə köçür */
        foreach ($rows as $r) if (strpos((string)$r['k'], '.') === false && $r['k'] !== 'yigim') {
            $c->query("INSERT IGNORE INTO kenar_status_ad (k, ad) VALUES ('suse." . $c->real_escape_string((string)$r['k']) . "', '" . $c->real_escape_string((string)$r['ad']) . "')");
            $c->query("DELETE FROM kenar_status_ad WHERE k='" . $c->real_escape_string((string)$r['k']) . "'");
        }
        foreach (d_rows($c, 'SELECT k, ad FROM kenar_status_ad') as $r) if (trim((string)$r['ad']) !== '') $db[(string)$r['k']] = (string)$r['ad'];
    }
    $t = ($tip !== '' ? ($db[$tip . '.' . $key] ?? null) : null) ?? ($db[$key] ?? (kn_label_defaults()[$key][1] ?? $key));
    return str_replace('{n}', $n, $t);
}

/** Kənar bölmənin mətn statusu (mətnlər kenar_status_ad cədvəlindən) */
function kn_bolme_status(mysqli $c, int $oid, string $slug): string {
    $n = kn_type_names()[$slug] ?? '';
    if ($n === '') return '';
    $k = d_one($c, "SELECT status FROM kenar_is WHERE sifaris_id=$oid AND tip='" . $c->real_escape_string($slug) . "' AND status<>'legv' ORDER BY id DESC LIMIT 1");
    if (!$k) return kn_label($c, 'hesabat', $n, $slug);
    return kn_label($c, (string)$k['status'], $n, $slug);
}


/**
 * Kateqoriyada əl ilə yaradılmış "kənar hadisə" addımları (adına görə tanınır):
 *   "Tədarükçü sifarişi təsdiqləməlidir" -> 'tesdiq'  (təchizatçı linkdə təsdiqləyəndə avtomatik bitir)
 *   "Sürücü sifarişi tədarükçüdən götürməlidir" -> 'gotur' (sürücü gətirib təhvil verəndə avtomatik bitir)
 *   "… Fabrikdədir - Yığım gözlənilir" -> 'fabrik' (fabrikdə qarşılanır, usta əl ilə bitirir)
 */
function kn_event_of(string $nov): string {
    $n = strtolower($nov);
    if (strpos($n, 'tedaruk') !== false && strpos($n, 'tesdiq') !== false && strpos($n, 'surucu') === false) return 'tesdiq';
    if (strpos($n, 'surucu') !== false && (strpos($n, 'gotur') !== false || strpos($n, 'getir') !== false)) return 'gotur';
    if (strpos($n, 'surucu') !== false && strpos($n, 'apar') !== false) return 'apar';
    if (strpos($n, 'fabrikde') !== false) return 'fabrik';
    return '';
}

/** Kənar hadisə baş verdi: həmin növ kənar sifarişin zəncirindəki uyğun addımı bitir və sifarişi irəli apar. */
function kn_event_done(mysqli $c, int $oid, string $tip, string $event): void {
    if ($oid <= 0 || !d_table($c, 'sifaris_tapshiriq')) return;
    $rows = d_rows($c, "SELECT id, nov, kateqoriya_id, status FROM sifaris_tapshiriq WHERE sifaris_id=$oid");
    $cats = [];
    foreach ($rows as $r) if (kn_type_of((string)$r['nov']) === $tip) $cats[(int)$r['kateqoriya_id']] = true;
    $n = 0;
    foreach ($rows as $r) {
        if ($r['status'] === 'bitdi' || kn_event_of((string)$r['nov']) !== $event) continue;
        if ($cats && !isset($cats[(int)$r['kateqoriya_id']])) continue;
        $c->query('UPDATE sifaris_tapshiriq SET status=\'bitdi\' WHERE id=' . (int)$r['id']); $n++;
    }
    if ($n > 0) { require_once __DIR__ . '/tasks_lib.php'; tk_advance($c, $oid, true); }
}


/**
 * Addımlar əl ilə bitirilibsə, kənar işin vəziyyətini onlara uyğunlaşdır:
 *   "Tədarükçü ... təsdiqləməlidir" bitib, amma kənar iş hələ "göndərilib" -> təsdiqlənmiş sayılır
 *   "Sürücü ... götürməlidir" bitib, amma mal "qəbul" olunmayıb -> fabrikdədir (sürücü işi də bağlanır)
 */
function kn_sync_from_tasks(mysqli $c, int $oid): void {
    static $busy = false; if ($busy || $oid <= 0 || !d_table($c, 'kenar_is')) return;
    $busy = true;
    $tasks = d_rows($c, "SELECT nov, kateqoriya_id, status FROM sifaris_tapshiriq WHERE sifaris_id=$oid");
    $done = []; foreach ($tasks as $t) if ($t['status'] === 'bitdi' && ($e = kn_event_of((string)$t['nov'])) !== '') $done[$e] = true;
    if ($done) foreach (d_rows($c, "SELECT * FROM kenar_is WHERE sifaris_id=$oid AND status NOT IN ('qebul','legv')") as $k) {
        if (!empty($done['gotur'])) {
            $c->query('UPDATE kenar_is SET status=\'qebul\', qebul_at=NOW() WHERE id=' . (int)$k['id']);
            if ((int)$k['getir_is_id'] > 0) $c->query('UPDATE surucu_isler SET status=\'bitdi\', bitme=NOW() WHERE id=' . (int)$k['getir_is_id'] . " AND status<>'bitdi'");
        } elseif (!empty($done['apar']) && $k['status'] === 'apar') {
            $c->query('UPDATE kenar_is SET status=\'tesdiq\' WHERE id=' . (int)$k['id']);
            if ((int)$k['apar_is_id'] > 0) $c->query('UPDATE surucu_isler SET status=\'bitdi\', bitme=NOW() WHERE id=' . (int)$k['apar_is_id'] . " AND status<>'bitdi'");
            kn_make_getir($c, $k, 'Detallar təchizatçıya aparıldı.', 'sistem');
        } elseif (!empty($done['tesdiq']) && $k['status'] === 'gonderildi') {
            $c->query('UPDATE kenar_is SET status=\'tesdiq\', tesdiq_at=NOW() WHERE id=' . (int)$k['id']);
            kn_after_confirm($c, $k, 'Təchizatçı təsdiqi qeyd olundu.');
        }
    }
    $busy = false;
}
