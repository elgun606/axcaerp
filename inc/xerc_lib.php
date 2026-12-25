<?php
/**
 * xerc_lib.php - Xərclər (köhnə xerc_add.php + xerc_siyahi.php əsasında).
 * Cədvəllər: gunluk_xercler, xerc_tipleri, xerc_alt_kateqoriya (köhnə strukturla eynidir; çatışmayan sütunlar əlavə olunur).
 * Material xərci anbar qalığını artırır (anbar_lib), nisyə (borc) isə hissə-hissə ödənilə bilir.
 */
require_once __DIR__ . '/dash_lib.php';
require_once __DIR__ . '/anbar_lib.php';
require_once __DIR__ . '/alis_lib.php';

function xr_ensure(mysqli $c): void {
    static $done = false; if ($done) return; $done = true; an_ensure($c);
    $c->query("CREATE TABLE IF NOT EXISTS xerc_tipleri (id INT AUTO_INCREMENT PRIMARY KEY, ad VARCHAR(100) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS xerc_alt_kateqoriya (id INT AUTO_INCREMENT PRIMARY KEY, tip_id INT NOT NULL, ad VARCHAR(120) NOT NULL, KEY (tip_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS gunluk_xercler (id INT AUTO_INCREMENT PRIMARY KEY, tarix DATE NULL, mebleg DECIMAL(12,2) NULL, qeyd TEXT NULL, KEY (tarix)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $want = ['kateqoriya' => 'VARCHAR(190) NULL', 'xerc_tip' => 'VARCHAR(80) NULL', 'alt_kateqoriya' => 'VARCHAR(120) NULL', 'mehsul_adi' => 'VARCHAR(255) NULL',
        'miqdar' => 'DECIMAL(12,2) NOT NULL DEFAULT 0', 'vahid' => "VARCHAR(30) NULL", 'material_id' => 'INT NOT NULL DEFAULT 0', 'is_nisye' => 'TINYINT NOT NULL DEFAULT 0',
        'nisye_supplier' => 'VARCHAR(120) NULL', 'nisye_due' => 'DATE NULL', 'nisye_odenen' => 'DECIMAL(12,2) NOT NULL DEFAULT 0', 'nisye_odenis_tarix' => 'DATE NULL',
        'stok_artdi' => 'TINYINT NOT NULL DEFAULT 0', 'created_by' => 'INT NULL'];
    $have = []; $q = $c->query('SHOW COLUMNS FROM gunluk_xercler'); while ($q && ($r = $q->fetch_assoc())) $have[strtolower($r['Field'])] = 1;
    foreach ($want as $col => $def) if (!isset($have[$col])) $c->query("ALTER TABLE gunluk_xercler ADD COLUMN `$col` $def");
    // xərclərdə işlənən, amma tip siyahısında olmayan tipləri siyahıya əlavə et
    $c->query("INSERT INTO xerc_tipleri (ad) SELECT DISTINCT TRIM(g.xerc_tip) FROM gunluk_xercler g WHERE TRIM(COALESCE(g.xerc_tip,'')) <> '' AND TRIM(g.xerc_tip) NOT IN (SELECT ad FROM xerc_tipleri)");
}

function xr_n(float $n): string { return number_format($n, 2, '.', ' '); }
function xr_f($v): float { return (float)str_replace([' ', ','], ['', '.'], trim((string)$v)); }
function xr_is_mat(string $tip): bool { return mb_strtolower(trim($tip), 'UTF-8') === 'material'; }

/** [tip_id => ad] */
function xr_tips(mysqli $c): array { $o = []; foreach (d_rows($c, 'SELECT id, ad FROM xerc_tipleri ORDER BY ad') as $r) $o[(int)$r['id']] = (string)$r['ad']; return $o; }
/** [tip_id => [[id, ad], ...]] */
function xr_alts(mysqli $c): array { $o = []; foreach (d_rows($c, 'SELECT id, tip_id, ad FROM xerc_alt_kateqoriya ORDER BY ad') as $r) $o[(int)$r['tip_id']][] = ['id' => (int)$r['id'], 'ad' => (string)$r['ad']]; return $o; }

const XR_TIP = "COALESCE(NULLIF(TRIM(xerc_tip),''), NULLIF(TRIM(kateqoriya),''), 'Tip yoxdur')";

/** Tarix aralığındakı xərclər (effektiv tip ilə). */
function xr_rows(mysqli $c, string $from, string $to): array {
    $out = [];
    foreach (d_rows($c, 'SELECT id, DATE(tarix) AS tarix, CAST(mebleg AS DECIMAL(14,2)) AS mebleg, ' . XR_TIP . " AS tip, COALESCE(NULLIF(TRIM(alt_kateqoriya),''),'') AS alt,
            COALESCE(mehsul_adi,'') AS ad, COALESCE(miqdar,0) AS miqdar, COALESCE(vahid,'') AS vahid, COALESCE(material_id,0) AS material_id, COALESCE(qeyd,'') AS qeyd,
            COALESCE(is_nisye,0) AS is_nisye, COALESCE(nisye_supplier,'') AS sup, nisye_due AS due, COALESCE(nisye_odenen,0) AS odenen, (COALESCE(stok_artdi,0) OR EXISTS (SELECT 1 FROM anbar_alis aa WHERE aa.xerc_id=gunluk_xercler.id AND aa.qeyd LIKE 'Xərc%' AND aa.status<>'legv')) AS stok
        FROM gunluk_xercler WHERE DATE(tarix) BETWEEN '" . $c->real_escape_string($from) . "' AND '" . $c->real_escape_string($to) . "' ORDER BY tarix DESC, id DESC LIMIT 5000") as $r) {
        $r['id'] = (int)$r['id']; $r['mebleg'] = (float)$r['mebleg']; $r['miqdar'] = (float)$r['miqdar']; $r['material_id'] = (int)$r['material_id'];
        $r['is_nisye'] = (int)$r['is_nisye']; $r['odenen'] = (float)$r['odenen']; $r['stok'] = (int)$r['stok']; $r['qal'] = $r['is_nisye'] ? max(0, $r['mebleg'] - $r['odenen']) : 0.0;
        $out[] = $r;
    }
    return $out;
}

/** Hamısı üzrə açıq nisyə borcları (tarixdən asılı olmayaraq). */
function xr_nisye_open(mysqli $c): array {
    $out = [];
    foreach (d_rows($c, "SELECT id, DATE(tarix) AS tarix, CAST(mebleg AS DECIMAL(14,2)) AS mebleg, COALESCE(mehsul_adi,'') AS ad, " . XR_TIP . " AS tip, COALESCE(nisye_supplier,'') AS sup, nisye_due AS due,
            COALESCE(nisye_odenen,0) AS odenen, COALESCE(qeyd,'') AS qeyd FROM gunluk_xercler WHERE COALESCE(is_nisye,0)=1 AND CAST(mebleg AS DECIMAL(14,2)) - COALESCE(nisye_odenen,0) > 0.009 ORDER BY (nisye_due IS NULL), nisye_due ASC, tarix ASC LIMIT 1000") as $r) {
        $r['id'] = (int)$r['id']; $r['mebleg'] = (float)$r['mebleg']; $r['odenen'] = (float)$r['odenen']; $r['qal'] = $r['mebleg'] - $r['odenen']; $out[] = $r;
    }
    return $out;
}

/** Tip / alt kateqoriya adını (lazım olsa yenisini yaradaraq) həll edir. Qaytarır [tipAd, altAd]. */
function xr_resolve(mysqli $c, string $tip, string $tipNew, string $alt, string $altNew): array {
    $tip = $tip === '__new' ? trim($tipNew) : trim($tip); $alt = $alt === '__new' ? trim($altNew) : trim($alt);
    $tip = mb_substr($tip, 0, 80); $alt = mb_substr($alt, 0, 120);
    if ($tip === '') return ['', $alt];
    $e = $c->real_escape_string($tip);
    $t = d_one($c, "SELECT id FROM xerc_tipleri WHERE ad='$e' LIMIT 1");
    if (!$t) { $c->query("INSERT INTO xerc_tipleri (ad) VALUES ('$e')"); $tid = (int)$c->insert_id; } else $tid = (int)$t['id'];
    if ($alt !== '' && !xr_is_mat($tip)) {
        $ea = $c->real_escape_string($alt);
        if (!d_one($c, "SELECT id FROM xerc_alt_kateqoriya WHERE tip_id=$tid AND ad='$ea' LIMIT 1")) $c->query("INSERT INTO xerc_alt_kateqoriya (tip_id, ad) VALUES ($tid, '$ea')");
    }
    return [$tip, $alt];
}

/** Anbar qalığını dəyiş (+/−). Qaytarır [ok, mesaj]. */
function xr_stock(mysqli $c, int $mid, float $q, string $note, int $uid): array {
    $n = (int)round(abs($q)); if ($mid <= 0 || $n <= 0) return [true, ''];
    return an_adjust($c, $mid, $q > 0 ? 'giris' : 'cixis', $n, $note, $uid);
}

function xr_add(mysqli $c, array $p, int $uid): array {
    $tarix = (string)($p['tarix'] ?? ''); $mb = xr_f($p['mebleg'] ?? 0);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tarix)) return [false, 'Tarixi seçin.'];
    if ($mb <= 0) return [false, 'Məbləği yazın.'];
    [$tip, $alt] = xr_resolve($c, (string)($p['tip'] ?? ''), (string)($p['tip_new'] ?? ''), (string)($p['alt'] ?? ''), (string)($p['alt_new'] ?? ''));
    if ($tip === '') return [false, 'Xərc tipini seçin və ya yazın.'];
    $ad = mb_substr(trim((string)($p['ad'] ?? '')), 0, 255); $qeyd = trim((string)($p['qeyd'] ?? ''));
    $mat = xr_is_mat($tip); $mid = $mat ? (int)($p['material_id'] ?? 0) : 0; $q = $mat ? max(0, xr_f($p['miqdar'] ?? 0)) : 0.0;
    $vah = mb_substr(trim((string)($p['vahid'] ?? '')), 0, 30); if ($vah === '') $vah = 'ədəd';
    $nis = !empty($p['is_nisye']) ? 1 : 0; $sup = $nis ? mb_substr(trim((string)($p['nisye_supplier'] ?? '')), 0, 120) : ''; $due = $nis && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($p['nisye_due'] ?? '')) ? (string)$p['nisye_due'] : null;
    if ($mid > 0) { $m = d_one($c, "SELECT ad FROM materiallar WHERE id=$mid"); if (!$m) $mid = 0; elseif ($ad === '') $ad = (string)$m['ad']; }
    $anb = $mid > 0 && $q > 0 && !empty($p['stok']); $stok = 0; $kat = $alt !== '' ? $alt : $tip;
    $st = $c->prepare('INSERT INTO gunluk_xercler (tarix, mebleg, kateqoriya, qeyd, xerc_tip, alt_kateqoriya, mehsul_adi, miqdar, vahid, material_id, is_nisye, nisye_supplier, nisye_due, stok_artdi, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    if (!$st) return [false, 'Xəta: ' . $c->error];
    $st->bind_param('sdsssssdsiissii', $tarix, $mb, $kat, $qeyd, $tip, $alt, $ad, $q, $vah, $mid, $nis, $sup, $due, $stok, $uid);
    $ok = $st->execute(); $err = $st->error; $xid = (int)$st->insert_id; $st->close();
    if (!$ok) return [false, 'Saxlanmadı: ' . $err];
    $msg = 'Xərc əlavə olundu: ' . xr_n($mb) . ' ₼.';
    if ($anb) {   // adi alış kimi: QR etiketi və qəbul tarixçəsi olur
        $sonra = (string)$p['stok'] === 'sonra'; $r = al_tx($c, function () use ($c, $mid, $q, $mb, $sup, $tarix, $uid, $xid, $sonra) { $l = al_line($c, al_no(), $mid, $q, round($mb / $q, 4), $sup, $tarix, 'anbar', 0, $uid); $c->query("UPDATE anbar_alis SET xerc_id=$xid, qeyd='Xərc' WHERE id=$l"); return $sonra ? 'gələndə QR ilə qəbul edin.' : al_take($c, $l, $q, 'anbar', 0, $uid); });
        $msg .= ' Anbar: ' . $r[1]; if (!empty($p['qiymet_yenile']) && $q > 0) $c->query('UPDATE materiallar SET vahid_qiymet=' . round($mb / $q, 4) . " WHERE id=$mid");
    }
    return [true, $msg];
}

function xr_update(mysqli $c, int $id, array $p, int $uid): array {
    $old = d_one($c, "SELECT * FROM gunluk_xercler WHERE id=$id"); if (!$old) return [false, 'Xərc tapılmadı.'];
    $tarix = (string)($p['tarix'] ?? ''); $mb = xr_f($p['mebleg'] ?? 0);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tarix) || $mb <= 0) return [false, 'Tarix və məbləği düzgün yazın.'];
    [$tip, $alt] = xr_resolve($c, (string)($p['tip'] ?? ''), (string)($p['tip_new'] ?? ''), (string)($p['alt'] ?? ''), '');
    if ($tip === '') $tip = (string)($old['xerc_tip'] ?? '');
    $ad = mb_substr(trim((string)($p['ad'] ?? '')), 0, 255); $qeyd = trim((string)($p['qeyd'] ?? '')); $vah = mb_substr(trim((string)($p['vahid'] ?? '')), 0, 30);
    $q = max(0, xr_f($p['miqdar'] ?? 0)); $nis = !empty($p['is_nisye']) ? 1 : 0; $sup = $nis ? mb_substr(trim((string)($p['nisye_supplier'] ?? '')), 0, 120) : '';
    $due = $nis && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($p['nisye_due'] ?? '')) ? (string)$p['nisye_due'] : null; $kat = $alt !== '' ? $alt : $tip;
    $st = $c->prepare('UPDATE gunluk_xercler SET tarix=?, mebleg=?, kateqoriya=?, qeyd=?, xerc_tip=?, alt_kateqoriya=?, mehsul_adi=?, miqdar=?, vahid=?, is_nisye=?, nisye_supplier=?, nisye_due=? WHERE id=?');
    $st->bind_param('sdsssssdsissi', $tarix, $mb, $kat, $qeyd, $tip, $alt, $ad, $q, $vah, $nis, $sup, $due, $id);
    $ok = $st->execute(); $st->close(); if (!$ok) return [false, 'Saxlanmadı: ' . $c->error];
    $msg = 'Xərc yeniləndi.';
    if ((int)($old['stok_artdi'] ?? 0) === 1 && (int)($old['material_id'] ?? 0) > 0) {
        $dq = $q - (float)($old['miqdar'] ?? 0);
        if (abs($dq) >= 0.5) { $r = xr_stock($c, (int)$old['material_id'], $dq, 'Xərc #' . $id . ' düzəlişi', $uid); $msg .= ' Anbar: ' . ($r[1] ?: 'yeniləndi') . '.'; }
    }
    foreach (d_rows($c, "SELECT id, miqdar, vahid_qiymet FROM anbar_alis WHERE xerc_id=$id AND qeyd LIKE 'Xərc%' AND status<>'legv'") as $l) if ($q > 0 && (abs($q - (float)$l['miqdar']) > .0005 || abs($mb / $q - (float)$l['vahid_qiymet']) > .0001)) { $r = al_xerc_edit($c, (int)$l['id'], $q, $mb / $q, $uid); $msg .= ' Anbar: ' . $r[1]; }
    return [true, $msg];
}

function xr_delete(mysqli $c, int $id, int $uid): array {
    $old = d_one($c, "SELECT * FROM gunluk_xercler WHERE id=$id"); if (!$old) return [false, 'Xərc tapılmadı.'];
    $msg = 'Xərc silindi.';
    foreach (d_rows($c, "SELECT id FROM anbar_alis WHERE xerc_id=$id AND qeyd LIKE 'Xərc%' AND status<>'legv'") as $l) {   // xərclə gələn mal da geri alınır
        foreach (d_rows($c, 'SELECT id FROM anbar_qebul WHERE geri_at IS NULL AND alis_id=' . (int)$l['id']) as $e) { $r = al_undo($c, (int)$e['id'], $uid); if (!$r[0]) return [false, 'Xərc silinmədi. ' . $r[1]]; }
        al_close($c, (int)$l['id'], 'qal'); $msg .= ' Anbara yazılan mal geri alındı.';
    }
    if ((int)($old['stok_artdi'] ?? 0) === 1 && (int)($old['material_id'] ?? 0) > 0 && (float)$old['miqdar'] > 0) {
        $m = d_one($c, 'SELECT stok_say FROM materiallar WHERE id=' . (int)$old['material_id']);
        if ($m) { $q = min((float)$old['miqdar'], (float)$m['stok_say']); $r = xr_stock($c, (int)$old['material_id'], -$q, 'Xərc #' . $id . ' silindi (alış geri alındı)', $uid); $msg .= ' Anbar: ' . $r[1] . '.'; }
    }
    $c->query("DELETE FROM gunluk_xercler WHERE id=$id LIMIT 1");
    return [true, $msg];
}

function xr_nisye_pay(mysqli $c, int $id, float $amt): array {
    $r = d_one($c, "SELECT CAST(mebleg AS DECIMAL(14,2)) AS m, COALESCE(nisye_odenen,0) AS o, COALESCE(is_nisye,0) AS n FROM gunluk_xercler WHERE id=$id");
    if (!$r || !(int)$r['n']) return [false, 'Nisyə xərci tapılmadı.'];
    $left = (float)$r['m'] - (float)$r['o']; if ($amt <= 0) return [false, 'Məbləği yazın.'];
    if ($amt > $left + 0.009) $amt = $left;
    $c->query('UPDATE gunluk_xercler SET nisye_odenen=COALESCE(nisye_odenen,0)+' . round($amt, 2) . ", nisye_odenis_tarix='" . date('Y-m-d') . "' WHERE id=$id");
    return [true, 'Nisyə ödənişi: ' . xr_n($amt) . ' ₼' . ($amt >= $left - 0.009 ? ' (borc bağlandı).' : '; qalıq ' . xr_n($left - $amt) . ' ₼.')];
}
