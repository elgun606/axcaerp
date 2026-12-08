<?php
/**
 * Kənar iş müştəri hesabı.
 * Mağaza / sex müştəri kimi qeydiyyatdadır; biz onlara vasitəçi kimi xidmət edirik.
 *
 *  - Müştərinin bizə borcu  = qəbul olunmuş kənar işlərin müştəri qiyməti + düzəliş − müştərinin ödədiyi məbləğ
 *  - Vasitəçiyə ödənilə bilər = min(vasitəçi qiymətlərinin cəmi, müştəridən tahsil olunan) − artıq vasitəçiyə ödənilən
 *    (vasitəçi payı yalnız müştəridən pul alındıqca ödənilir)
 *  - Gözlənilən mənfəət      = müştəri qiyməti − vasitəçi qiyməti (qəbul olunmuş işlər üzrə)
 *
 * Müştəri açarı: telefonun son 9 rəqəmi, telefon yoxdursa ada görə.
 */
require_once __DIR__ . '/kenar_lib.php';

function km_ensure(mysqli $c): void {
    static $done = false; if ($done) return;
    kn_ensure($c);
    $q = $c->query("SHOW COLUMNS FROM kenar_is LIKE 'musteri_qiymet'");
    if (!$q || $q->num_rows === 0) $c->query("ALTER TABLE kenar_is ADD COLUMN musteri_qiymet DECIMAL(12,2) NULL");
    $c->query("CREATE TABLE IF NOT EXISTS kenar_musteri_hesab (
        id INT AUTO_INCREMENT PRIMARY KEY, musteri_key VARCHAR(120) NOT NULL, musteri_ad VARCHAR(190) NOT NULL DEFAULT '',
        tarix DATETIME NOT NULL, nov VARCHAR(12) NOT NULL, mebleg DECIMAL(12,2) NOT NULL, qeyd VARCHAR(255) NOT NULL DEFAULT '',
        created_by VARCHAR(80) NOT NULL DEFAULT '', KEY (musteri_key)) DEFAULT CHARSET=utf8mb4");
    $done = true;
}

/** Müştəri açarı: telefonun son 9 rəqəmi, yoxdursa normallaşdırılmış ad. */
function km_key(string $telefon, string $ad): string {
    $d = preg_replace('/\D+/', '', $telefon) ?? '';
    if (strlen($d) >= 7) return 'tel:' . substr($d, -9);
    $a = mb_strtolower(trim((string)preg_replace('/\s+/', ' ', $ad)), 'UTF-8');
    return $a === '' ? 'ad:-' : 'ad:' . $a;
}

/** Bütün kənar işlər (legv istisna), sifariş və müştəri məlumatı ilə. */
function km_items(mysqli $c): array {
    km_ensure($c);
    $del = d_col($c, 'sifarisler', 'deleted_at') ? ' AND s.deleted_at IS NULL' : '';
    return d_rows($c, "SELECT k.id, k.sifaris_id, k.tip, k.tedarukcu, k.qiymet, k.musteri_qiymet, k.status, k.qebul_at, s.musteri_adi, s.telefon
        FROM kenar_is k JOIN sifarisler s ON s.id = k.sifaris_id
        WHERE k.status <> 'legv'$del ORDER BY k.id DESC LIMIT 3000");
}

function km_blank(string $key, string $ad, string $tel): array {
    return ['key' => $key, 'ad' => $ad, 'tel' => $tel, 'items' => [],
        'is' => 0.0, 'vas' => 0.0, 'eksik' => 0, 'pend_is' => 0.0, 'pend_vas' => 0.0,
        'odenen' => 0.0, 'vas_odenen' => 0.0, 'adj' => 0.0];
}

/** Hər müştəri üçün hesablanmış göstəricilər. Açar: km_key. */
function km_customers(mysqli $c): array {
    $cus = [];
    foreach (km_items($c) as $it) {
        $key = km_key((string)$it['telefon'], (string)$it['musteri_adi']);
        if (!isset($cus[$key])) $cus[$key] = km_blank($key, trim((string)$it['musteri_adi']), (string)$it['telefon']);
        $cus[$key]['items'][] = $it;
        $mq = $it['musteri_qiymet'] !== null ? (float)$it['musteri_qiymet'] : 0.0;
        $vq = $it['qiymet'] !== null ? (float)$it['qiymet'] : 0.0;
        if ($it['qebul_at'] !== null) {
            $cus[$key]['is'] += $mq; $cus[$key]['vas'] += $vq;
            if ($it['musteri_qiymet'] === null) $cus[$key]['eksik']++;
        } else {
            $cus[$key]['pend_is'] += $mq; $cus[$key]['pend_vas'] += $vq;
        }
    }
    foreach (d_rows($c, "SELECT musteri_key, nov, SUM(mebleg) m, MAX(musteri_ad) ad FROM kenar_musteri_hesab GROUP BY musteri_key, nov") as $r) {
        $k = (string)$r['musteri_key'];
        if (!isset($cus[$k])) $cus[$k] = km_blank($k, (string)$r['ad'], '');
        if ($cus[$k]['ad'] === '') $cus[$k]['ad'] = (string)$r['ad'];
        $m = (float)$r['m'];
        if ($r['nov'] === 'odenis') $cus[$k]['odenen'] += $m;
        elseif ($r['nov'] === 'vasiteci') $cus[$k]['vas_odenen'] += $m;
        elseif ($r['nov'] === 'duzelis') $cus[$k]['adj'] += $m;
    }
    foreach ($cus as $k => $x) {
        $cus[$k]['qal'] = round($x['is'] + $x['adj'] - $x['odenen'], 2);
        $cus[$k]['tahsil_vas'] = round(min($x['vas'], $x['odenen']), 2);
        $cus[$k]['odenile_bilen'] = round(min($x['vas'], $x['odenen']) - $x['vas_odenen'], 2);
        $cus[$k]['menf'] = round($x['is'] - $x['vas'], 2);
    }
    uasort($cus, fn($a, $b) => $b['qal'] <=> $a['qal']);
    return $cus;
}

/** Bir müştərinin göstəriciləri; yoxdursa null. */
function km_customer(mysqli $c, string $key): ?array {
    return km_customers($c)[$key] ?? null;
}

/** Kənar işin müştəri qiymətini yazır (boş və ya 0 = təmizlənir). */
function km_set_price(mysqli $c, int $kenarId, float $price): bool {
    $p = $price > 0 ? round($price, 2) : null;
    $st = $c->prepare("UPDATE kenar_is SET musteri_qiymet = ? WHERE id = ?");
    if (!$st) return false;
    $st->bind_param('di', $p, $kenarId); $ok = $st->execute(); $st->close();
    return $ok;
}

/** Müştərinin ödənişi (nov=odenis) və ya vasitəçiyə ödəniş (nov=vasiteci) və ya düzəliş (nov=duzelis). */
function km_add(mysqli $c, string $key, string $ad, string $nov, float $m, string $qeyd, string $by): bool {
    km_ensure($c);
    if ($nov === 'duzelis' ? abs($m) < 0.005 : $m <= 0) return false;
    $st = $c->prepare("INSERT INTO kenar_musteri_hesab (musteri_key, musteri_ad, tarix, nov, mebleg, qeyd, created_by) VALUES (?, ?, NOW(), ?, ?, ?, ?)");
    if (!$st) return false;
    $st->bind_param('sssdss', $key, $ad, $nov, $m, $qeyd, $by);
    $ok = $st->execute(); $st->close();
    return $ok;
}

function km_history(mysqli $c, string $key): array {
    km_ensure($c);
    $st = $c->prepare("SELECT tarix, nov, mebleg, qeyd, created_by FROM kenar_musteri_hesab WHERE musteri_key = ? ORDER BY tarix DESC, id DESC LIMIT 300");
    if (!$st) return [];
    $st->bind_param('s', $key); $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC); $st->close();
    return $rows;
}
