<?php
/** Müqavilə: şablon, sifariş üçün müqavilənin yaradılması, müştərinin onlayn imzası. */
require_once __DIR__ . '/dash_lib.php';

function mq_ensure(mysqli $c): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    $a = $c->query("CREATE TABLE IF NOT EXISTS muqavile_sablon (
        id INT PRIMARY KEY, sirket VARCHAR(160) NOT NULL DEFAULT '', metn MEDIUMTEXT NULL, updated_at DATETIME NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $b = $c->query("CREATE TABLE IF NOT EXISTS sifaris_muqavile (
        id INT AUTO_INCREMENT PRIMARY KEY, sifaris_id INT NOT NULL, token VARCHAR(40) NOT NULL,
        sirket VARCHAR(160) NOT NULL DEFAULT '', metn MEDIUMTEXT NULL, status VARCHAR(12) NOT NULL DEFAULT 'gonderildi',
        created_by VARCHAR(80) NOT NULL DEFAULT '', created_at DATETIME NULL,
        signed_at DATETIME NULL, imza_ad VARCHAR(160) NULL, imza_sekil MEDIUMTEXT NULL, ip VARCHAR(64) NULL, ua VARCHAR(255) NULL, hash VARCHAR(64) NULL,
        UNIQUE KEY tk (token), KEY so (sifaris_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if ($b) foreach ([['istek', 'TEXT NULL'], ['istifade', 'TEXT NULL'], ['sekil_on', 'TINYINT NOT NULL DEFAULT 1'], ['sekiller', 'TEXT NULL']] as [$col, $def]) {
        $q = $c->query("SHOW COLUMNS FROM sifaris_muqavile LIKE '$col'");
        if ($q && $q->num_rows === 0) $c->query("ALTER TABLE sifaris_muqavile ADD COLUMN `$col` $def");
    }
    return $ok = (bool)($a && $b);
}

/** sifarisler.imza_tesdiq (admin imzasız buraxıb) sütunları. */
function mq_gate_ensure(mysqli $c): void {
    static $done = false; if ($done) return; $done = true;
    foreach ([['imza_tesdiq', 'TINYINT NOT NULL DEFAULT 0'], ['imza_tesdiq_by', 'VARCHAR(80) NULL'], ['imza_tesdiq_at', 'DATETIME NULL']] as [$col, $def]) {
        $q = $c->query("SHOW COLUMNS FROM sifarisler LIKE '$col'");
        if ($q && $q->num_rows === 0) $c->query("ALTER TABLE sifarisler ADD COLUMN `$col` $def");
    }
}

/**
 * İstehsala (hesabata) buraxılmayıb? Müqavilə var, imzalanmayıb, admin də təsdiq etməyib və istehsal hələ başlamayıb.
 * Müqaviləsi olmayan və ya istehsalı artıq başlamış sifarişlərə toxunmur.
 */
/** İş əmri mühərrikini yükləyir (müştərinin açdığı ictimai səhifələrdə tasks_lib özü yüklənmir) və növbəni hesablayır. */
function mq_open_tasks(mysqli $c, int $oid): void {
    require_once __DIR__ . '/tasks_lib.php';
    tk_advance($c, $oid);
}
function mq_blocked(mysqli $c, int $oid): bool {
    if ($oid <= 0 || !d_table($c, 'sifaris_muqavile')) return false;
    $m = d_one($c, "SELECT status FROM sifaris_muqavile WHERE sifaris_id=$oid ORDER BY id DESC LIMIT 1");
    if (!$m || $m['status'] === 'imzalandi') return false;
    mq_gate_ensure($c);
    $o = d_one($c, "SELECT imza_tesdiq FROM sifarisler WHERE id=$oid");
    if (!$o || (int)$o['imza_tesdiq'] === 1) return false;
    if (d_table($c, 'sifaris_tapshiriq') && d_one($c, "SELECT id FROM sifaris_tapshiriq WHERE sifaris_id=$oid AND status IN ('icrada','bitdi') LIMIT 1")) return false;
    return true;
}

/**
 * Özünü bərpa: müqaviləsi imzalanmış (və ya admin buraxmış) sifarişdə heç bir iş əmri aktiv deyilsə, növbəni yenidən hesabla.
 * Sifarişlər/tapşırıqlar/masa səhifələri açılanda çağırılır (hər sessiyada ən çox 2 dəqiqədən bir).
 */
function mq_heal(mysqli $c): int {
    if (!d_table($c, 'sifaris_tapshiriq') || !d_table($c, 'sifaris_muqavile')) return 0;
    require_once __DIR__ . '/tasks_lib.php';
    if (session_status() === PHP_SESSION_ACTIVE) { if (time() - (int)($_SESSION['mq_heal_t'] ?? 0) < 120) return 0; $_SESSION['mq_heal_t'] = time(); }
    mq_gate_ensure($c); $n = 0;
    $del = (d_col($c, 'sifarisler', 'deleted_at') ? ' AND s.deleted_at IS NULL' : '') . (d_col($c, 'sifarisler', 'arxiv') ? ' AND s.arxiv=0' : '');
    $ids = d_rows($c, "SELECT s.id FROM sifarisler s WHERE (s.imza_tesdiq=1 OR EXISTS (SELECT 1 FROM sifaris_muqavile m WHERE m.sifaris_id=s.id AND m.status='imzalandi'))$del
        AND EXISTS (SELECT 1 FROM sifaris_tapshiriq y WHERE y.sifaris_id=s.id AND y.status='gozleyir')
        AND NOT EXISTS (SELECT 1 FROM sifaris_tapshiriq x WHERE x.sifaris_id=s.id AND x.status IN ('aktiv','icrada')) ORDER BY s.id DESC LIMIT 40");
    foreach ($ids as $r) { try { tk_advance($c, (int)$r['id']); $n++; } catch (Throwable $e) { error_log('mq_heal #' . $r['id'] . ': ' . $e->getMessage()); } }
    return $n;
}

/** Admin imzasız buraxır və iş əmrlərini açır. */
function mq_admin_release(mysqli $c, int $oid, string $by): void {
    mq_gate_ensure($c);
    $st = $c->prepare('UPDATE sifarisler SET imza_tesdiq=1, imza_tesdiq_by=?, imza_tesdiq_at=NOW() WHERE id=?');
    if ($st) { $st->bind_param('si', $by, $oid); $st->execute(); $st->close(); }
    mq_open_tasks($c, $oid);
}

function mq_placeholders(): array {
    return [
        '{sirket}' => 'Şirkətin adı (Podratçı)', '{musteri}' => 'Müştərinin adı', '{telefon}' => 'Müştərinin telefonu', '{unvan}' => 'Ünvan',
        '{sifaris_kod}' => 'Sifariş kodu', '{mehsul}' => 'Məhsulun adı', '{aciqlama}' => 'Sifarişin açıqlaması', '{miqdar}' => 'Miqdar',
        '{mebleg}' => 'Ümumi məbləğ', '{avans}' => 'Avans', '{qaliq}' => 'Qalıq məbləğ', '{detallar}' => 'Sifarişin detalları (ölçü, rəng, aksesuar, əlavə istəklər)', '{tarix}' => 'Sifariş tarixi', '{hazir_tarix}' => 'Təxmini hazır olma tarixi',
    ];
}

function mq_default_text(): string {
    return "MÜQAVİLƏ № {sifaris_kod}\nTarix: {tarix}\n\n"
        . "1. TƏRƏFLƏR\n{sirket} (bundan sonra \"Podratçı\") bir tərəfdən və {musteri}, tel: {telefon} (bundan sonra \"Sifarişçi\") digər tərəfdən bu müqaviləni aşağıdakı şərtlərlə bağlayırlar.\n\n"
        . "2. MÜQAVİLƏNİN PREDMETİ\nPodratçı Sifarişçinin sifarişi əsasında aşağıdakı məhsulu istehsal edir və təhvil verir:\nMəhsul: {mehsul}\nMiqdar: {miqdar}\nAçıqlama: {aciqlama}\nTəhvil ünvanı: {unvan}\n\n"
        . "3. QİYMƏT VƏ ÖDƏNİŞ\nÜmumi məbləğ: {mebleg}\nAvans: {avans}\nQalıq: {qaliq}\nQalıq məbləğ məhsul təhvil verilərkən ödənilir.\n\n"
        . "4. MÜDDƏT\nTəxmini hazır olma tarixi: {hazir_tarix}. Material tədarükü və ya Sifarişçinin tələb etdiyi dəyişikliklər səbəbindən müddət uzana bilər, bu barədə Sifarişçiyə məlumat verilir.\n\n"
        . "5. DƏYİŞİKLİK VƏ LƏĞV\nİstehsala başlanıldıqdan sonra sifarişdə dəyişiklik və ya ləğv yalnız Podratçının razılığı ilə mümkündür. Artıq görülmüş iş və alınmış material üçün xərc Sifarişçi tərəfindən ödənilir.\n\n"
        . "6. ZƏMANƏT\nMəhsula istehsal qüsuruna görə zəmanət verilir. Zəmanət müddəti: ____ ay. Düzgün istifadə edilməməsi, mexaniki zədə və Sifarişçinin özü tərəfindən edilən dəyişikliklər zəmanətə daxil deyil.\n\n"
        . "ƏLAVƏ. SİFARİŞİN DETALLARI\n{detallar}\n\n"
        . "7. YEKUN HÜKMLƏR\nSifarişçi müqavilənin mətni ilə tanış olduğunu, şərtləri başa düşdüyünü və onlayn imza ilə təsdiqlədiyini bildirir. Onlayn imza qüvvəsinə görə əl imzası ilə eyni hüquqi nəticələr doğurur.";
}

function mq_template(mysqli $c): array {
    mq_ensure($c);
    $r = d_one($c, 'SELECT * FROM muqavile_sablon WHERE id=1');
    if (!$r) {
        $t = mq_default_text();
        $st = $c->prepare("INSERT INTO muqavile_sablon (id, sirket, metn, updated_at) VALUES (1, 'AXCA', ?, NOW())");
        if ($st) { $st->bind_param('s', $t); $st->execute(); $st->close(); }
        $r = ['id' => 1, 'sirket' => 'AXCA', 'metn' => $t];
    }
    if (strpos((string)$r['metn'], '{detallar}') === false) { /* köhnə şablon: detallar bölməsini yekun hökmlərdən əvvələ əlavə et */
        $blk = "ƏLAVƏ. SİFARİŞİN DETALLARI\n{detallar}\n\n";
        $m = (string)$r['metn']; $pos = mb_strpos($m, '7. YEKUN');
        $r['metn'] = $pos !== false ? mb_substr($m, 0, $pos) . $blk . mb_substr($m, $pos) : rtrim($m) . "\n\n" . $blk;
        $st = $c->prepare('UPDATE muqavile_sablon SET metn=? WHERE id=1'); if ($st) { $st->bind_param('s', $r['metn']); $st->execute(); $st->close(); }
    }
    return $r;
}

/** Sifarişin aksesuarları: [['ad','miq','qeyd'], ...] */
function mq_accessories(mysqli $c, int $oid): array {
    $out = [];
    if (!d_table($c, 'sifaris_aksesuar')) return $out;
    $join = d_table($c, 'materiallar') ? 'LEFT JOIN materiallar m ON m.id=a.material_id' : '';
    $nm = d_table($c, 'materiallar') ? "COALESCE(NULLIF(a.custom_ad,''), m.ad)" : 'a.custom_ad';
    foreach (d_rows($c, "SELECT $nm AS ad, a.miqdar, a.qeyd FROM sifaris_aksesuar a $join WHERE a.sifaris_id=$oid") as $r) if (trim((string)$r['ad']) !== '') $out[] = ['ad' => trim((string)$r['ad']), 'miq' => (int)$r['miqdar'], 'qeyd' => trim((string)$r['qeyd'])];
    return $out;
}

/** Sifarişin şəkil faylları. */
function mq_images(mysqli $c, int $oid): array {
    if (!d_table($c, 'sifaris_sekiller')) return [];
    return array_values(array_filter(array_map(fn($r) => basename((string)$r['sekil']), d_rows($c, "SELECT sekil FROM sifaris_sekiller WHERE sifaris_id=$oid ORDER BY id ASC LIMIT 40"))));
}

/** {detallar} mətni: ölçülər, rənglər, aksesuarlar, müştəri istəkləri, bizim istifadə edəcəyimiz material/detallar, şəkillər. */
function mq_details(mysqli $c, array $o, array $x): string {
    $L = [];
    $sp = [];
    foreach (['en' => 'En', 'derinlik' => 'Dərinlik', 'hundurluk' => 'Hündürlük'] as $k => $lb) if ((float)($o[$k] ?? 0) > 0) $sp[] = $lb . ' ' . rtrim(rtrim(number_format((float)$o[$k], 1, '.', ''), '0'), '.') . ' sm';
    if ($sp) $L[] = 'Ölçülər: ' . implode(', ', $sp);
    foreach (['metal_rengi' => 'Metal rəngi', 'laminant_rengi' => 'Laminant rəngi'] as $k => $lb) if (trim((string)($o[$k] ?? '')) !== '') $L[] = $lb . ': ' . trim((string)$o[$k]);
    $acc = mq_accessories($c, (int)$o['id']);
    if ($acc) {
        $L[] = 'Aksesuar və materiallar:';
        foreach ($acc as $a) $L[] = '  - ' . $a['ad'] . ($a['miq'] > 0 ? ' × ' . $a['miq'] : '') . ($a['qeyd'] !== '' ? ' (' . $a['qeyd'] . ')' : '');
    }
    $ist = trim((string)($x['istek'] ?? ''));
    $L[] = 'Sifarişçinin əlavə istəkləri: ' . ($ist !== '' ? '' : 'yoxdur');
    if ($ist !== '') foreach (preg_split('/\R/u', $ist) as $ln) if (trim($ln) !== '') $L[] = '  - ' . trim($ln);
    $isf = trim((string)($x['istifade'] ?? ''));
    if ($isf !== '') {
        $L[] = 'Sifarişçi xüsusi qeyd etməsə də Podratçının istifadə edəcəyi material və detallar:';
        foreach (preg_split('/\R/u', $isf) as $ln) if (trim($ln) !== '') $L[] = '  - ' . trim($ln);
    }
    if (is_file(__DIR__ . '/skaf_lib.php')) { require_once __DIR__ . '/skaf_lib.php'; foreach (sk_contract_lines($c, (int)$o['id']) as $ln) $L[] = $ln; }
    if (!empty($x['sekil_say'])) $L[] = 'Sifarişə əlavə olunmuş şəkillər: ' . (int)$x['sekil_say'] . ' ədəd (müqavilənin sonunda göstərilir).';
    return implode("\n", $L);
}

function mq_vars(mysqli $c, array $o, string $sirket, array $x = []): array {
    $id = (int)$o['id'];
    $prod = trim((string)($o['custom_product_name'] ?? ''));
    if ($prod === '' && !empty($o['product_id']) && d_table($c, 'products')) $prod = (string)(d_one($c, 'SELECT ad FROM products WHERE id=' . (int)$o['product_id'])['ad'] ?? '');
    $mq = d_col($c, 'sifarisler', 'miqdar') ? max(1, (int)($o['miqdar'] ?? 1)) : 1;
    $tot = (float)($o['qiymet'] ?? 0) * $mq;
    $adv = d_col($c, 'sifarisler', 'satis') ? (float)($o['satis'] ?? 0) : 0.0;
    // avans = sifariş yaradılanda alınan + sonra əlavə olunan ödənişlər (qalıq düzgün çıxsın)
    if (d_table($c, 'satis_odenisleri') && d_col($c, 'satis_odenisleri', 'satis_type') && d_col($c, 'satis_odenisleri', 'satis_id')) {
        $amC = d_pick($c, 'satis_odenisleri', ['mebleg', 'amount']);
        if ($amC !== '') $adv += (float)(d_one($c, "SELECT COALESCE(SUM(`$amC`),0) AS s FROM satis_odenisleri WHERE satis_type='sifaris' AND satis_id=$id" . (d_col($c, 'satis_odenisleri', 'deleted_at') ? ' AND deleted_at IS NULL' : ''))['s'] ?? 0);
    }
    $eta = function_exists('o_eta_get') ? o_eta_get($c, $id) : [];
    $hz = !empty($eta['date']) ? (function_exists('o_az_date') ? o_az_date($eta['date']) : $eta['date']) : 'sifariş təsdiqlənəndən sonra bildiriləcək';
    $tr = !empty($o['tarix']) ? date('d.m.Y', strtotime((string)$o['tarix'])) : date('d.m.Y');
    return [
        '{sirket}' => $sirket, '{musteri}' => trim((string)($o['musteri_adi'] ?? '')) ?: '—', '{telefon}' => (string)($o['telefon'] ?? ''), '{unvan}' => trim((string)($o['unvan'] ?? '')) ?: '—',
        '{sifaris_kod}' => (string)($o['sifaris_id'] ?? $id), '{mehsul}' => $prod !== '' ? $prod : '—', '{aciqlama}' => trim((string)($o['aciqlama'] ?? '')) ?: '—', '{miqdar}' => (string)$mq,
        '{detallar}' => mq_details($c, $o, $x),
        '{mebleg}' => d_money($tot), '{avans}' => d_money($adv), '{qaliq}' => d_money(max(0, $tot - $adv)), '{tarix}' => $tr, '{hazir_tarix}' => $hz,
    ];
}

function mq_for_order(mysqli $c, int $oid): array {
    mq_ensure($c);
    return d_one($c, "SELECT * FROM sifaris_muqavile WHERE sifaris_id=$oid ORDER BY id DESC LIMIT 1");
}

/** Sifariş üçün müqaviləni şablondan yaradır. İmzalanıbsa toxunmur. Yeni/yenilənmiş sətri qaytarır. */
function mq_create(mysqli $c, int $oid, string $by = ''): array {
    if (!mq_ensure($c)) return [];
    $o = d_one($c, "SELECT * FROM sifarisler WHERE id=$oid");
    if (!$o) return [];
    $cur = mq_for_order($c, $oid);
    if ($cur && $cur['status'] === 'imzalandi') return $cur;
    $tp = mq_template($c);
    $imgs = (!$cur || (int)$cur['sekil_on']) ? mq_images($c, $oid) : [];
    $x = ['istek' => (string)($cur['istek'] ?? ''), 'istifade' => (string)($cur['istifade'] ?? ''), 'sekil_say' => count($imgs)];
    $txt = strtr((string)$tp['metn'], mq_vars($c, $o, (string)$tp['sirket'], $x));
    $sirket = (string)$tp['sirket'];
    $imgJson = json_encode($imgs, JSON_UNESCAPED_UNICODE);
    if ($cur) {
        $st = $c->prepare("UPDATE sifaris_muqavile SET metn=?, sirket=?, created_by=?, sekiller=?, created_at=NOW() WHERE id=?");
        $cid = (int)$cur['id']; if ($st) { $st->bind_param('ssssi', $txt, $sirket, $by, $imgJson, $cid); $st->execute(); $st->close(); }
    } else {
        $tok = bin2hex(random_bytes(12));
        $st = $c->prepare("INSERT INTO sifaris_muqavile (sifaris_id, token, sirket, metn, status, created_by, sekiller, created_at) VALUES (?,?,?,?, 'gonderildi', ?, ?, NOW())");
        if ($st) { $st->bind_param('isssss', $oid, $tok, $sirket, $txt, $by, $imgJson); $st->execute(); $st->close(); }
    }
    return mq_for_order($c, $oid);
}

/** Əlavə istəklər / istifadə olunacaq detallar / şəkil seçimi saxlanır və mətn yenilənir (yalnız imzalanmamış). */
function mq_set_details(mysqli $c, int $oid, string $istek, string $istifade, int $sekilOn, string $by = ''): array {
    $cur = mq_for_order($c, $oid);
    if (!$cur) $cur = mq_create($c, $oid, $by);
    if (!$cur || $cur['status'] === 'imzalandi') return $cur;
    $istek = mb_substr(trim($istek), 0, 3000); $istifade = mb_substr(trim($istifade), 0, 3000); $so = $sekilOn ? 1 : 0; $cid = (int)$cur['id'];
    $st = $c->prepare('UPDATE sifaris_muqavile SET istek=?, istifade=?, sekil_on=? WHERE id=?');
    if ($st) { $st->bind_param('ssii', $istek, $istifade, $so, $cid); $st->execute(); $st->close(); }
    return mq_create($c, $oid, $by);
}

function mq_url(array $m): string {
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'axcaerp.com') . '/muqavile.php?t=' . $m['token'];
}

function mq_phone(string $t): string {
    $d = preg_replace('/\D+/', '', $t);
    if ($d === '') return '';
    if ($d[0] === '0') return '994' . substr($d, 1);
    if (strlen($d) === 9) return '994' . $d;
    return $d;
}

function mq_wa_url(array $o, array $m): string {
    $trk = function_exists('o_track_url') ? o_track_url((int)$o['id'], (string)($o['sifaris_id'] ?? $o['id'])) : mq_url($m);
    $txt = 'Salam' . (trim((string)($o['musteri_adi'] ?? '')) !== '' ? ', ' . trim((string)$o['musteri_adi']) : '') . '! Sifarişiniz (№ ' . ($o['sifaris_id'] ?? $o['id']) . ') qəbul edildi. Gedişatı izləmək və müqaviləni onlayn imzalamaq üçün linkə daxil olun: ' . $trk;
    return 'https://wa.me/' . mq_phone((string)($o['telefon'] ?? '')) . '?text=' . rawurlencode($txt);
}

/** Müştərinin imzası. [ok, mesaj] */
function mq_sign(mysqli $c, array $m, string $ad, string $png, string $ip, string $ua): array {
    if ($m['status'] === 'imzalandi') return [false, 'Müqavilə artıq imzalanıb.'];
    $ad = trim(preg_replace('/\s+/u', ' ', $ad));
    if (mb_strlen($ad) < 3) return [false, 'Ad və soyadınızı yazın.'];
    if (strpos($png, 'data:image/png;base64,') !== 0) return [false, 'İmza çəkilməyib.'];
    $raw = base64_decode(substr($png, 22), true);
    if ($raw === false || strlen($raw) < 600 || strlen($raw) > 400000) return [false, 'İmza çəkilməyib və ya çox böyükdür.'];
    $info = @getimagesizefromstring($raw);
    if (!$info || $info[2] !== IMAGETYPE_PNG) return [false, 'İmza şəkli düzgün deyil.'];
    $at = date('Y-m-d H:i:s');
    $hash = hash('sha256', $m['metn'] . '|' . $ad . '|' . $at . '|' . md5($raw));
    $ua = mb_substr($ua, 0, 250);
    $st = $c->prepare("UPDATE sifaris_muqavile SET status='imzalandi', signed_at=?, imza_ad=?, imza_sekil=?, ip=?, ua=?, hash=? WHERE id=? AND status<>'imzalandi'");
    $mid = (int)$m['id'];
    if (!$st) return [false, 'Xəta baş verdi.'];
    $st->bind_param('ssssssi', $at, $ad, $png, $ip, $ua, $hash, $mid); $st->execute(); $n = $st->affected_rows; $st->close();
    if ($n < 1) return [false, 'Müqavilə artıq imzalanıb.'];
    if (d_table($c, 'admin_notifications')) {
        $code = (string)(d_one($c, 'SELECT sifaris_id FROM sifarisler WHERE id=' . (int)$m['sifaris_id'])['sifaris_id'] ?? $m['sifaris_id']);
        $nt = $c->prepare("INSERT INTO admin_notifications (type, title, body, link, to_user_id) VALUES ('order_sign', ?, ?, ?, 0)");
        if ($nt) { $ttl = 'Müqavilə imzalandı: ' . $code; $body = "$ad müqaviləni onlayn imzaladı."; $lnk = 'sifaris_bax.php?id=' . (int)$m['sifaris_id']; $nt->bind_param('sss', $ttl, $body, $lnk); $nt->execute(); $nt->close(); }
    }
    try { mq_open_tasks($c, (int)$m['sifaris_id']); } catch (Throwable $e) { error_log('mq_sign tk_advance: ' . $e->getMessage()); } // xəta olsa mq_heal sonradan açacaq
    try { require_once __DIR__ . '/wa_lib.php'; wa_notify($c, (int)$m['sifaris_id'], 'imzalandi'); } catch (Throwable $e) { error_log('wa imzalandi: ' . $e->getMessage()); }
    return [true, 'Müqavilə imzalandı. Təşəkkür edirik!'];
}
