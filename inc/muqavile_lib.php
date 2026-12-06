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
    return $ok = (bool)($a && $b);
}

function mq_placeholders(): array {
    return [
        '{sirket}' => 'Şirkətin adı (Podratçı)', '{musteri}' => 'Müştərinin adı', '{telefon}' => 'Müştərinin telefonu', '{unvan}' => 'Ünvan',
        '{sifaris_kod}' => 'Sifariş kodu', '{mehsul}' => 'Məhsulun adı', '{aciqlama}' => 'Sifarişin açıqlaması', '{miqdar}' => 'Miqdar',
        '{mebleg}' => 'Ümumi məbləğ', '{avans}' => 'Avans', '{qaliq}' => 'Qalıq məbləğ', '{tarix}' => 'Sifariş tarixi', '{hazir_tarix}' => 'Təxmini hazır olma tarixi',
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
    return $r;
}

function mq_vars(mysqli $c, array $o, string $sirket): array {
    $id = (int)$o['id'];
    $prod = trim((string)($o['custom_product_name'] ?? ''));
    if ($prod === '' && !empty($o['product_id']) && d_table($c, 'products')) $prod = (string)(d_one($c, 'SELECT ad FROM products WHERE id=' . (int)$o['product_id'])['ad'] ?? '');
    $mq = d_col($c, 'sifarisler', 'miqdar') ? max(1, (int)($o['miqdar'] ?? 1)) : 1;
    $tot = (float)($o['qiymet'] ?? 0) * $mq;
    $adv = d_col($c, 'sifarisler', 'satis') ? (float)($o['satis'] ?? 0) : 0.0;
    $eta = function_exists('o_eta_get') ? o_eta_get($c, $id) : [];
    $hz = !empty($eta['date']) ? (function_exists('o_az_date') ? o_az_date($eta['date']) : $eta['date']) : 'sifariş təsdiqlənəndən sonra bildiriləcək';
    $tr = !empty($o['tarix']) ? date('d.m.Y', strtotime((string)$o['tarix'])) : date('d.m.Y');
    return [
        '{sirket}' => $sirket, '{musteri}' => trim((string)($o['musteri_adi'] ?? '')) ?: '—', '{telefon}' => (string)($o['telefon'] ?? ''), '{unvan}' => trim((string)($o['unvan'] ?? '')) ?: '—',
        '{sifaris_kod}' => (string)($o['sifaris_id'] ?? $id), '{mehsul}' => $prod !== '' ? $prod : '—', '{aciqlama}' => trim((string)($o['aciqlama'] ?? '')) ?: '—', '{miqdar}' => (string)$mq,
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
    $txt = strtr((string)$tp['metn'], mq_vars($c, $o, (string)$tp['sirket']));
    $sirket = (string)$tp['sirket'];
    if ($cur) {
        $st = $c->prepare("UPDATE sifaris_muqavile SET metn=?, sirket=?, created_by=?, created_at=NOW() WHERE id=?");
        $cid = (int)$cur['id']; if ($st) { $st->bind_param('sssi', $txt, $sirket, $by, $cid); $st->execute(); $st->close(); }
    } else {
        $tok = bin2hex(random_bytes(12));
        $st = $c->prepare("INSERT INTO sifaris_muqavile (sifaris_id, token, sirket, metn, status, created_by, created_at) VALUES (?,?,?,?, 'gonderildi', ?, NOW())");
        if ($st) { $st->bind_param('issss', $oid, $tok, $sirket, $txt, $by); $st->execute(); $st->close(); }
    }
    return mq_for_order($c, $oid);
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
    return [true, 'Müqavilə imzalandı. Təşəkkür edirik!'];
}
