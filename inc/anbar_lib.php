<?php
/**
 * inc/anbar_lib.php - vahid anbar: material / aksesuar / detal siyahısı, sifarişlər üçün rezerv, çatmayanlar (Alınmalılar).
 *
 * Köhnə cədvəllər istifadə olunur: materiallar (stok_say, limit_say, vahid_qiymet), material_kateqoriyalar,
 * material_history (hərəkət tarixçəsi), sifaris_aksesuar (sifarişin tələbi).
 *
 * Qayda (rezerv modeli):
 *  - sifaris_aksesuar sətri status='gozleyir' və miqdar>verilen olanda "tələb"dir.
 *  - Anbar qalığı (stok_say) tələblərə sifariş sırası ilə (əvvəlki sifariş əvvəl) bölünür: ayrılan hissə = rezerv, çatmayan hissə = alınmalı.
 *  - Real çıxış (stok_say azalması) yalnız material veriləndə (an_issue) olur. Rezerv dinamik hesablanır: sifariş dəyişsə/ləğv olsa özü düzəlir.
 *  - anbar_alis: sifariş verilmiş (yolda) və gələn mallar.
 */
require_once __DIR__ . '/dash_lib.php';

function an_ensure(mysqli $c): void {
    static $d = false; if ($d) return; $d = true;
    $c->query("CREATE TABLE IF NOT EXISTS material_kateqoriyalar (id INT AUTO_INCREMENT PRIMARY KEY, ad VARCHAR(120) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS materiallar (id INT AUTO_INCREMENT PRIMARY KEY, ad VARCHAR(190) NOT NULL, kateqoriya_id INT NULL, olcu VARCHAR(80) NULL, vahid VARCHAR(10) NOT NULL DEFAULT 'eded', stok_say INT NOT NULL DEFAULT 0, limit_say INT NOT NULL DEFAULT 0, vahid_qiymet DECIMAL(10,2) NOT NULL DEFAULT 0, sekil VARCHAR(190) NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS material_history (id INT AUTO_INCREMENT PRIMARY KEY, material_id INT NOT NULL, tarix DATETIME, tip VARCHAR(20), miqdar DECIMAL(12,2) NOT NULL DEFAULT 0, sifaris_id INT NULL, user_id INT NULL, qeyd VARCHAR(255) NULL, KEY m (material_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS sifaris_aksesuar (id INT AUTO_INCREMENT PRIMARY KEY, sifaris_id INT NOT NULL, material_id INT NULL, custom_ad VARCHAR(190) NULL, custom_sekil VARCHAR(190) NULL, miqdar INT NOT NULL DEFAULT 0, qeyd VARCHAR(255) NOT NULL DEFAULT '', status VARCHAR(20) NOT NULL DEFAULT 'gozleyir', KEY s (sifaris_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS anbar_alis (id INT AUTO_INCREMENT PRIMARY KEY, material_id INT NOT NULL, miqdar INT NOT NULL, geldi INT NOT NULL DEFAULT 0, status VARCHAR(10) NOT NULL DEFAULT 'yolda', qeyd VARCHAR(255) NULL, user_id INT NULL, created_at DATETIME, closed_at DATETIME NULL, KEY m (material_id), KEY s (status)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if (!d_col($c, 'sifaris_aksesuar', 'verilen')) $c->query("ALTER TABLE sifaris_aksesuar ADD COLUMN verilen INT NOT NULL DEFAULT 0");
    foreach (['olcu' => 'VARCHAR(80) NULL', 'vahid' => "VARCHAR(10) NOT NULL DEFAULT 'eded'", 'stok_say' => 'INT NOT NULL DEFAULT 0', 'limit_say' => 'INT NOT NULL DEFAULT 0', 'vahid_qiymet' => 'DECIMAL(12,2) NOT NULL DEFAULT 0'] as $col => $def) {
        if (!d_col($c, 'materiallar', $col)) $c->query("ALTER TABLE materiallar ADD COLUMN $col $def");
    }
    if (!d_col($c, 'materiallar', 'kateqoriya_id') && !d_col($c, 'materiallar', 'material_kat_id')) $c->query("ALTER TABLE materiallar ADD COLUMN kateqoriya_id INT NULL");
    $new = false; foreach (['vahid_qiymet' => 'DECIMAL(12,4) NULL', 'tedarikci' => "VARCHAR(120) NOT NULL DEFAULT ''", 'tarix' => 'DATE NULL', 'sened' => "VARCHAR(20) NOT NULL DEFAULT ''", 'teyinat' => "VARCHAR(6) NOT NULL DEFAULT 'anbar'", 'sifaris_id' => 'INT NULL', 'qaime_id' => 'INT NULL', 'xerc_id' => 'INT NULL', 'etiket_at' => 'DATETIME NULL'] as $col => $def)
        if (!d_col($c, 'anbar_alis', $col)) { $c->query("ALTER TABLE anbar_alis ADD COLUMN $col $def"); if ($col === 'etiket_at') $new = true; }
    if ($new) $c->query('UPDATE anbar_alis SET etiket_at=COALESCE(closed_at, created_at, NOW())');   // köhnə alışlar «çap gözləyir» siyahısına düşmür
    $c->query("CREATE TABLE IF NOT EXISTS anbar_qebul (id INT AUTO_INCREMENT PRIMARY KEY, alis_id INT NOT NULL, material_id INT NOT NULL, miqdar DECIMAL(12,3) NOT NULL, teyinat VARCHAR(6) NOT NULL DEFAULT 'anbar', sifaris_id INT NULL, aks_id INT NOT NULL DEFAULT 0, artim DECIMAL(12,3) NOT NULL DEFAULT 0, user_id INT NULL, tarix DATETIME NOT NULL, geri_at DATETIME NULL, KEY a (alis_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    /* Miqdarlar kəsr ola bilər (kq, metr): tam ədəddən DECIMAL(12,3)-ə keçid (bir dəfə). */
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') an_nomre($c);
    foreach ([['materiallar', 'stok_say'], ['materiallar', 'limit_say'], ['sifaris_aksesuar', 'miqdar'], ['sifaris_aksesuar', 'verilen'], ['anbar_alis', 'miqdar'], ['anbar_alis', 'geldi']] as [$t, $col]) {
        $ty = d_one($c, "SHOW COLUMNS FROM `$t` LIKE '$col'");
        if ($ty && stripos((string)$ty['Type'], 'int') !== false) $c->query("ALTER TABLE `$t` MODIFY `$col` DECIMAL(12,3) NOT NULL DEFAULT 0");
    }
}

/* ---------- silinən mallar (zibil qutusu): inc/anbar_sil.php ---------- */
/** Silinmiş malın nömrəsi (M-12) yeni mala verilməsin: köhnə etiket və tarixçə başqa malı göstərməsin. */
function an_nomre(mysqli $c): void {
    if (!d_one($c, "SHOW TABLES LIKE 'anbar_silinen'")) return; $z = d_one($c, 'SELECT MAX(material_id) m, MAX(alis_max) a FROM anbar_silinen WHERE nov=\'M\'');
    foreach (['materiallar' => (int)($z['m'] ?? 0), 'anbar_alis' => (int)($z['a'] ?? 0)] as $t => $n) if ($n && (int)(d_one($c, "SELECT MAX(id) m FROM $t")['m'] ?? 0) < $n) $c->query("ALTER TABLE $t AUTO_INCREMENT=" . ($n + 1));
}
/** Silinmiş mal eyni ad və ölçü ilə yenidən alınıb: onu gözləyən sifariş sətirləri yeni mala bağlanır. */
function an_bagla(mysqli $c, int $id): void {
    if (!d_table($c, 'anbar_silinen') || !($m = d_one($c, "SELECT ad, olcu FROM materiallar WHERE id=$id"))) return; $k = an_ad_acar((string)$m['ad'], (string)($m['olcu'] ?? ''));
    foreach (d_rows($c, 'SELECT material_id, ad, olcu, data FROM anbar_silinen WHERE nov=\'M\' AND qayitdi IS NULL') as $s) { if (an_ad_acar((string)$s['ad'], (string)$s['olcu']) !== $k) continue;
        $x = implode(',', array_map('intval', (array)(json_decode((string)$s['data'], true)['aks'] ?? []))) ?: '0';
        $c->query("UPDATE sifaris_aksesuar SET custom_ad=IF(id IN ($x),NULL,custom_ad), material_id=$id WHERE material_id=" . (int)$s['material_id'] . " AND status='gozleyir' AND verilen=0"); }
}

/** Miqdar girişi: vergül və nöqtə qəbul olunur, 3 onluq rəqəmə yuvarlanır. */
function an_q($v): float { return round((float)str_replace(',', '.', trim((string)$v)), 3); }
/** Miqdarı göstərmək üçün: 12.500 → 12.5, 3.000 → 3 */
function an_fmt(float $v): string { return rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.') ?: '0'; }
/** materiallar cədvəlində kateqoriya sütununun adı (köhnə bazalarda fərqli ola bilər). */
function an_catcol(mysqli $c): string {
    if (d_col($c, 'materiallar', 'kateqoriya_id')) return 'kateqoriya_id';
    if (d_col($c, 'materiallar', 'material_kat_id')) return 'material_kat_id';
    return 'kateqoriya_id'; // an_ensure bu sütunu yaradır (d_col keşi köhnə qala bilər)
}
function an_cats(mysqli $c): array {
    an_ensure($c); $o = []; foreach (d_rows($c, 'SELECT id, ad FROM material_kateqoriyalar ORDER BY ad') as $r) $o[(int)$r['id']] = (string)$r['ad']; return $o;
}
/** Bütün materiallar: id => sətir (+ kat_ad). */
function an_materials(mysqli $c): array {
    an_ensure($c); $cc = an_catcol($c); $cats = an_cats($c); $o = [];
    foreach (d_rows($c, 'SELECT * FROM materiallar ORDER BY ad') as $r) {
        $r['kat_id'] = $cc !== '' ? (int)($r[$cc] ?? 0) : 0; $r['kat_ad'] = $cats[$r['kat_id']] ?? 'Kateqoriyasız';
        $r['stok_say'] = round((float)($r['stok_say'] ?? 0), 3); $r['limit_say'] = round((float)($r['limit_say'] ?? 0), 3); $o[(int)$r['id']] = $r;
    }
    return $o;
}

/**
 * Gözləyən tələblər sifariş sırası ilə qalıqdan ayrılır.
 * Qaytarır: [material_id => ['need','res','short','lines'=>[[line,oid,kod,musteri,need,res,short]]]]
 */
function an_demand(mysqli $c, array $mats = []): array {
    an_ensure($c); if (!$mats) $mats = an_materials($c);
    $del = (d_col($c, 'sifarisler', 'deleted_at') ? ' AND s.deleted_at IS NULL' : '') . (d_col($c, 'sifarisler', 'arxiv') ? ' AND s.arxiv=0' : '');
    $rows = d_rows($c, "SELECT a.id, a.sifaris_id, a.material_id, (a.miqdar - a.verilen) AS need, s.sifaris_id AS kod, s.musteri_adi FROM sifaris_aksesuar a JOIN sifarisler s ON s.id=a.sifaris_id WHERE a.status='gozleyir' AND a.material_id>0 AND a.miqdar>a.verilen$del ORDER BY a.sifaris_id ASC, a.id ASC");
    $out = []; $left = [];
    foreach ($rows as $r) {
        $m = (int)$r['material_id']; if (!isset($mats[$m])) continue;
        if (!isset($left[$m])) { $left[$m] = max(0, (float)$mats[$m]['stok_say']); $out[$m] = ['need' => 0, 'res' => 0, 'short' => 0, 'lines' => []]; }
        $need = round((float)$r['need'], 3); $res = min($need, $left[$m]); $left[$m] -= $res;
        $out[$m]['need'] += $need; $out[$m]['res'] += $res; $out[$m]['short'] += $need - $res;
        $out[$m]['lines'][] = ['line' => (int)$r['id'], 'oid' => (int)$r['sifaris_id'], 'kod' => (string)$r['kod'], 'musteri' => (string)$r['musteri_adi'], 'need' => $need, 'res' => $res, 'short' => $need - $res];
    }
    return $out;
}
/** Hər material üçün yolda olan (sifariş verilib, hələ gəlməyib) miqdar. */
function an_onway(mysqli $c): array {
    an_ensure($c); $o = [];
    foreach (d_rows($c, "SELECT a.material_id, SUM(a.miqdar - a.geldi) q FROM anbar_alis a WHERE a.status='yolda' AND (a.teyinat<>'ust' OR EXISTS (SELECT 1 FROM sifaris_aksesuar x WHERE x.sifaris_id=a.sifaris_id AND x.material_id=a.material_id AND x.status='gozleyir' AND x.miqdar>x.verilen)) GROUP BY a.material_id") as $r) $o[(int)$r['material_id']] = max(0, round((float)$r['q'], 3));
    return $o;
}
/** Yeni sifariş üçün: bu materialdan əlçatan qalıq (stok - mövcud rezervlər). */
function an_free(array $mats, array $dem, int $mid): float {
    if (!isset($mats[$mid])) return 0; return (float)$mats[$mid]['stok_say'] - (float)($dem[$mid]['res'] ?? 0);
}

/** Alınmalılar: kateqoriya üzrə qruplaşdırılmış. [kat_ad => [sətirlər]] (sətir: material, short, need, yolda, net, orders[]) */
function an_shortages(mysqli $c): array {
    $mats = an_materials($c); $dem = an_demand($c, $mats); $way = an_onway($c); $out = [];
    foreach ($dem as $mid => $d) {
        if ($d['short'] <= 0) continue; $m = $mats[$mid]; $yolda = $way[$mid] ?? 0; $net = max(0, $d['short'] - $yolda);
        $orders = []; foreach ($d['lines'] as $l) if ($l['short'] > 0) $orders[] = $l;
        $out[$m['kat_ad']][] = ['mat' => $m, 'need' => $d['need'], 'short' => $d['short'], 'yolda' => $yolda, 'net' => $net, 'orders' => $orders];
    }
    ksort($out); foreach ($out as &$g) usort($g, fn($a, $b) => strcmp((string)$a['mat']['ad'], (string)$b['mat']['ad'])); unset($g);
    return $out;
}
/** Limit altına düşənlər (sifarişdən asılı olmayaraq): əlçatan qalıq <= limit. */
function an_lowstock(mysqli $c): array {
    $mats = an_materials($c); $dem = an_demand($c, $mats); $way = an_onway($c); $out = [];
    foreach ($mats as $mid => $m) {
        if ($m['limit_say'] <= 0) continue; $free = an_free($mats, $dem, $mid) + ($way[$mid] ?? 0);
        if ($free <= $m['limit_say'] && (int)($dem[$mid]['short'] ?? 0) === 0) $out[$m['kat_ad']][] = ['mat' => $m, 'free' => $free, 'yolda' => $way[$mid] ?? 0];
    }
    ksort($out); return $out;
}

function an_hist(mysqli $c, int $mid, string $tip, float $q, ?int $oid, int $uid, string $qeyd): void {
    $cols = 'material_id, tarix, tip, miqdar, qeyd'; $ph = '?, NOW(), ?, ?, ?'; $types = 'isds'; $args = [$mid, $tip, $q, $qeyd];
    if (d_col($c, 'material_history', 'sifaris_id')) { $cols .= ', sifaris_id'; $ph .= ', ?'; $types .= 'i'; $args[] = $oid; }
    if (d_col($c, 'material_history', 'user_id')) { $cols .= ', user_id'; $ph .= ', ?'; $types .= 'i'; $args[] = $uid > 0 ? $uid : null; }
    $st = $c->prepare("INSERT INTO material_history ($cols) VALUES ($ph)"); if (!$st) return;
    $st->bind_param($types, ...$args); $st->execute(); $st->close();
}

/** Bu sorğuda yaranan yeni materiallar: an_yeni($id) yazır, an_yeni() siyahını qaytarır — QR etiketi dərhal açmaq üçün. */
function an_yeni(int $id = 0): array { static $l = []; if ($id > 0 && !in_array($id, $l, true)) $l[] = $id; return $l; }
/** Yeni materialların etiket səhifəsi; yeni mal yoxdursa boş. $msg etiketin üstündə göstərilir. */
function an_yeni_url(string $geri, ?array $msg = null): string {
    if (!an_yeni()) return ''; if ($msg) $_SESSION['et_flash'] = [(bool)$msg[0], (string)$msg[1]];
    return 'anbar_etiket.php?k=' . implode(',', array_map(fn($i) => 'M-' . $i, an_yeni())) . '&geri=' . $geri;
}
/** Ad + ölçü müqayisəsi üçün: böyük-kiçik hərf, boşluq, «×/x/*», «mm» və vergül-nöqtə fərqi sayılmır. */
function an_ad_acar(string $ad, string $olcu): string {
    $f = function (string $s): string {
        $s = mb_strtolower(str_replace(['İ', 'I', 'ı'], 'i', $s)); $s = (string)preg_replace('/(?<=\d)\s*[x×х*]\s*(?=\d)/u', 'x', $s);
        $s = (string)preg_replace('/(?<=\d),(?=\d)/', '.', $s); $s = (string)preg_replace('/(?<=\d)\s*mm\b/u', '', $s); return (string)preg_replace('/\s+/u', '', $s);
    };
    return $f($ad) . '|' . $f($olcu);
}
/** Eyni mal anbarda varsa onun id-si (1 məhsul = 1 QR kod), yoxdursa 0. */
function an_tap(mysqli $c, string $ad, string $olcu): int {
    $k = an_ad_acar($ad, $olcu); foreach (d_rows($c, 'SELECT id, ad, olcu FROM materiallar ORDER BY id') as $r) if (an_ad_acar((string)$r['ad'], (string)($r['olcu'] ?? '')) === $k) return (int)$r['id'];
    return 0;
}
/** Material əlavə et. Qaytarır [ok, mesaj|id]. */
function an_add_material(mysqli $c, string $ad, int $kat, string $katNew, string $olcu, string $vahid, float $stok, float $limit, float $qiymet, int $uid): array {
    an_ensure($c); $ad = trim($ad); if (mb_strlen($ad) < 2) return [false, 'Material adını yazın.'];
    if ($v = an_tap($c, $ad, $olcu)) return [false, 'Bu mal artıq var (M-' . $v . '). Yeni QR kod yaradılmadı, sayını «Alış» ilə artırın.'];
    $katNew = trim($katNew);
    if ($katNew !== '') {
        $ex = d_one($c, "SELECT id FROM material_kateqoriyalar WHERE ad='" . $c->real_escape_string($katNew) . "' LIMIT 1");
        if ($ex) $kat = (int)$ex['id']; else { $st = $c->prepare('INSERT INTO material_kateqoriyalar (ad) VALUES (?)'); $st->bind_param('s', $katNew); $st->execute(); $kat = (int)$st->insert_id; $st->close(); }
    }
    $vahid = in_array($vahid, ['metr', 'list', 'cut', 'dest', 'qutu', 'kq', 'litr', 'm2'], true) ? $vahid : 'eded'; $stok = round(max(0, $stok), 3); $limit = round(max(0, $limit), 3); $cc = an_catcol($c);
    $cols = 'ad, olcu, vahid, stok_say, limit_say, vahid_qiymet'; $ph = '?,?,?,?,?,?'; $types = 'sssddd'; $args = [$ad, $olcu, $vahid, $stok, $limit, $qiymet];
    if ($cc !== '') { $cols .= ", $cc"; $ph .= ',?'; $types .= 'i'; $args[] = $kat > 0 ? $kat : null; }
    $st = $c->prepare("INSERT INTO materiallar ($cols) VALUES ($ph)"); if (!$st) return [false, 'Saxlanmadı: ' . $c->error];
    $st->bind_param($types, ...$args); $ok = $st->execute(); $id = (int)$st->insert_id; $st->close();
    if (!$ok) return [false, 'Saxlanmadı.'];
    an_yeni($id); an_bagla($c, $id);
    if ($stok > 0) an_hist($c, $id, 'alinma', $stok, null, $uid, 'Başlanğıc qalıq');
    return [true, $id];
}
/** Qalığı dəyiş: tip giris (+), cixis (-), sayim (qalığı bu rəqəmə bərabər et). */
function an_adjust(mysqli $c, int $mid, string $tip, float $q, string $qeyd, int $uid): array {
    an_ensure($c); $q = round($q, 3); $m = d_one($c, "SELECT stok_say, ad FROM materiallar WHERE id=$mid"); if (!$m) return [false, 'Material tapılmadı.'];
    $cur = round((float)$m['stok_say'], 3);
    if ($tip === 'sayim') { $new = max(0, $q); } elseif ($tip === 'cixis') { if ($q <= 0 || $q > $cur) return [false, 'Çıxış miqdarı qalıqdan çox ola bilməz (qalıq: ' . an_fmt($cur) . ').']; $new = round($cur - $q, 3); }
    else { if ($q <= 0) return [false, 'Miqdarı yazın.']; $new = round($cur + $q, 3); }
    $d = round($new - $cur, 3); if (abs($d) < 0.0005) return [true, 'Dəyişiklik yoxdur.'];
    $c->query("UPDATE materiallar SET stok_say=$new WHERE id=$mid");
    an_hist($c, $mid, $d > 0 ? 'alinma' : 'istifade', abs($d), null, $uid, $qeyd !== '' ? $qeyd : ($tip === 'sayim' ? 'Sayım düzəlişi' : ($tip === 'cixis' ? 'Əl ilə çıxış' : 'Əl ilə giriş')));
    return [true, $m['ad'] . ': qalıq ' . an_fmt($cur) . ' → ' . an_fmt($new)];
}

/** Sifarişə material tələbi əlavə et / miqdarı artır. */
function an_order_add(mysqli $c, int $oid, int $mid, float $q): bool {
    an_ensure($c); $q = round($q, 3); if ($oid <= 0 || $mid <= 0 || $q <= 0) return false;
    $ex = d_one($c, "SELECT id FROM sifaris_aksesuar WHERE sifaris_id=$oid AND material_id=$mid AND status='gozleyir' ORDER BY id LIMIT 1");
    if ($ex) { $c->query("UPDATE sifaris_aksesuar SET miqdar=miqdar+$q WHERE id=" . (int)$ex['id']); return true; }
    $st = $c->prepare("INSERT INTO sifaris_aksesuar (sifaris_id, material_id, custom_ad, custom_sekil, miqdar, qeyd, status) VALUES (?, ?, NULL, NULL, ?, '', 'gozleyir')"); if (!$st) return false;
    $st->bind_param('iid', $oid, $mid, $q); $ok = $st->execute(); $st->close(); return (bool)$ok;
}
/** Tələb sətrinin miqdarını dəyiş (verilmişdən az olmaz). 0 yazılsa və verilməyibsə silinir. */
function an_line_set(mysqli $c, int $line, float $q): array {
    $l = d_one($c, "SELECT * FROM sifaris_aksesuar WHERE id=$line"); if (!$l) return [false, 'Sətir tapılmadı.'];
    $v = round((float)($l['verilen'] ?? 0), 3); $q = round($q, 3);
    if ($q <= 0) { if ($v > 0) return [false, 'Material artıq verilib, silmək olmaz.']; $c->query("DELETE FROM sifaris_aksesuar WHERE id=$line"); return [true, 'Silindi.']; }
    if ($q < $v - 0.0005) return [false, 'Miqdar artıq verilmişdən (' . an_fmt($v) . ') az ola bilməz.'];
    $c->query("UPDATE sifaris_aksesuar SET miqdar=$q, status=" . ($q <= $v ? "'anbar'" : "'gozleyir'") . " WHERE id=$line"); return [true, 'Yeniləndi.'];
}
/** Materialı anbardan sifarişə ver (real çıxış). */
function an_issue(mysqli $c, int $line, float $q, int $uid): array {
    an_ensure($c); $l = d_one($c, "SELECT * FROM sifaris_aksesuar WHERE id=$line AND status='gozleyir'"); if (!$l || (int)$l['material_id'] <= 0) return [false, 'Tələb sətri tapılmadı.'];
    $mid = (int)$l['material_id']; $need = round((float)$l['miqdar'] - (float)$l['verilen'], 3); $q = round(min($q, $need), 3); if ($q <= 0) return [false, 'Verilməli miqdar yoxdur.'];
    $m = d_one($c, "SELECT stok_say, ad FROM materiallar WHERE id=$mid"); if (!$m) return [false, 'Material tapılmadı.'];
    if ((float)$m['stok_say'] < $q - 0.0005) return [false, $m['ad'] . ': anbarda yalnız ' . an_fmt((float)$m['stok_say']) . ' var.'];
    $c->query("UPDATE materiallar SET stok_say=stok_say-$q WHERE id=$mid AND stok_say>=$q"); if ($c->affected_rows < 1) return [false, 'Qalıq dəyişib, yenidən cəhd edin.'];
    $c->query("UPDATE sifaris_aksesuar SET verilen=verilen+$q, status=IF(verilen>=miqdar,'anbar','gozleyir') WHERE id=$line");
    an_hist($c, $mid, 'istifade', $q, (int)$l['sifaris_id'], $uid, 'Sifarişə verildi');
    return [true, $m['ad'] . ': ' . $q . ' verildi.'];
}
/** Sifarişin ayrılmış bütün materiallarını ver (çatmayan hissə qalır). Qaytarır [verilən_say, çatmayan_say]. */
function an_issue_order(mysqli $c, int $oid, int $uid): array {
    an_ensure($c); $given = 0; $short = 0;
    foreach (d_rows($c, "SELECT id, material_id, (miqdar - verilen) need FROM sifaris_aksesuar WHERE sifaris_id=$oid AND status='gozleyir' AND material_id>0 AND miqdar>verilen ORDER BY id") as $l) {
        $m = d_one($c, 'SELECT stok_say FROM materiallar WHERE id=' . (int)$l['material_id']); $need = round((float)$l['need'], 3); $can = $m ? round(min($need, max(0, (float)$m['stok_say'])), 3) : 0;
        if ($can > 0 && an_issue($c, (int)$l['id'], $can, $uid)[0]) $given++;
        if ($can < $need) $short++;
    }
    return [$given, $short];
}

/** Sifariş verildi (yolda). */
function an_alis_add(mysqli $c, int $mid, float $q, string $qeyd, int $uid): array {
    an_ensure($c); $q = round($q, 3); if ($q <= 0 || !d_one($c, "SELECT id FROM materiallar WHERE id=$mid")) return [false, 'Miqdarı yazın.'];
    $st = $c->prepare("INSERT INTO anbar_alis (material_id, miqdar, status, qeyd, user_id, created_at) VALUES (?, ?, 'yolda', ?, ?, NOW())"); $u = $uid > 0 ? $uid : null;
    $st->bind_param('idsi', $mid, $q, $qeyd, $u); $st->execute(); $st->close(); return [true, 'Sifariş verildi qeyd olundu: yolda ' . an_fmt($q) . '.'];
}
/* Malın qəbulu, geri alınması və bağlanması: inc/alis_lib.php (al_receive, al_undo, al_close) */

/** Sifarişin anbar vəziyyəti (sifariş səhifəsi üçün). */
function an_order_lines(mysqli $c, int $oid): array {
    an_ensure($c); $mats = an_materials($c); $dem = an_demand($c, $mats); $res = [];
    foreach ($dem as $mid => $d) foreach ($d['lines'] as $l) if ($l['oid'] === $oid) $res[$l['line']] = $l;
    $out = [];
    foreach (d_rows($c, "SELECT * FROM sifaris_aksesuar WHERE sifaris_id=$oid AND material_id>0 ORDER BY id") as $r) {
        $mid = (int)$r['material_id']; $m = $mats[$mid] ?? null; $lr = $res[(int)$r['id']] ?? null;
        $out[] = ['id' => (int)$r['id'], 'mid' => $mid, 'ad' => isset($m['ad']) ? $m['ad'] . (trim((string)($m['olcu'] ?? '')) !== '' ? ' — ' . $m['olcu'] : '') : (trim((string)($r['custom_ad'] ?? '')) ?: '#' . $mid), 'miqdar' => round((float)$r['miqdar'], 3), 'verilen' => round((float)($r['verilen'] ?? 0), 3), 'status' => (string)$r['status'], 'stok' => round((float)($m['stok_say'] ?? 0), 3), 'res' => round((float)($lr['res'] ?? 0), 3), 'short' => round((float)($lr['short'] ?? 0), 3)];
    }
    return $out;
}
/** Menyu üçün: alınmalı (çatmayan) material növü sayı. */
function an_short_count(mysqli $c): int { $n = 0; foreach (an_demand($c) as $d) if ($d['short'] > 0) $n++; return $n; }

/** Materialı yeni ölçü ilə kopyala (qalıq 0). Qaytarır: [ok, mesaj]. Eyni ad+ölçü varsa keçir. */
function an_copy_material(mysqli $c, int $mid, string $olcu): array {
    $olcu = trim($olcu); if ($olcu === '') return [false, 'Ölçü boşdur.'];
    $src = d_one($c, "SELECT * FROM materiallar WHERE id=$mid LIMIT 1"); if (!$src) return [false, 'Material tapılmadı.'];
    if (an_tap($c, (string)$src['ad'], $olcu)) return [false, 'Artıq var: ' . $src['ad'] . ' ' . $olcu];
    unset($src['id']); $src['olcu'] = $olcu; $src['stok_say'] = 0; $cols = array_keys($src);
    $st = $c->prepare('INSERT INTO materiallar (`' . implode('`,`', $cols) . '`) VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')'); if (!$st) return [false, $c->error];
    $vals = array_values($src); $st->bind_param(str_repeat('s', count($vals)), ...$vals); $ok = $st->execute(); $nid = $ok ? (int)$st->insert_id : 0; $st->close(); if ($nid) { an_yeni($nid); an_bagla($c, $nid); }
    return $ok ? [true, 'OK'] : [false, $c->error];
}
