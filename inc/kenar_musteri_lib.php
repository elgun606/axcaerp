<?php
/**
 * Vasitəçi sifarişləri (mağaza / sex müştəri kimi qeydiyyatdadır; biz vasitəçiyik).
 * Sifariş qeydiyyatında: «Vasitəçi sifarişi» işarəsi + müştəri qiyməti (sifarisler.vasiteci, vasiteci_qiymet).
 *
 *  - Müştərinin borcu     = qəbul olunmuş sifarişlərin müştəri qiyməti + düzəliş − müştərinin ödədiyi
 *  - Vasitəçiyə ödənilə bilər = min(vasitəçi qiymətlərinin cəmi, müştəridən tahsil olunan) − artıq vasitəçiyə ödənilən
 *  - Gözlənilən mənfəət   = müştəri qiyməti − vasitəçi qiyməti (qəbul olunmuş işlər)
 *
 * Müştəri açarı: telefonun son 9 rəqəmi, telefon yoxdursa ada görə.
 */
require_once __DIR__ . '/kenar_lib.php';
require_once __DIR__ . '/satis_lib.php';

function km_ensure(mysqli $c): void {
    static $done = false; if ($done) return;
    kn_ensure($c);
    if (!d_col($c, 'sifarisler', 'vasiteci')) $c->query("ALTER TABLE sifarisler ADD COLUMN vasiteci TINYINT(1) NOT NULL DEFAULT 0");
    if (!d_col($c, 'sifarisler', 'vasiteci_qiymet')) $c->query("ALTER TABLE sifarisler ADD COLUMN vasiteci_qiymet DECIMAL(12,2) NULL");
    $c->query("CREATE TABLE IF NOT EXISTS kenar_musteri_hesab (
        id INT AUTO_INCREMENT PRIMARY KEY, musteri_key VARCHAR(120) NOT NULL, musteri_ad VARCHAR(190) NOT NULL DEFAULT '',
        tarix DATETIME NOT NULL, nov VARCHAR(12) NOT NULL, mebleg DECIMAL(12,2) NOT NULL, vas_mebleg DECIMAL(12,2) NOT NULL DEFAULT 0,
        qeyd VARCHAR(255) NOT NULL DEFAULT '', created_by VARCHAR(80) NOT NULL DEFAULT '', KEY (musteri_key)) DEFAULT CHARSET=utf8mb4");
    if (!d_col($c, 'kenar_musteri_hesab', 'vas_mebleg')) $c->query("ALTER TABLE kenar_musteri_hesab ADD COLUMN vas_mebleg DECIMAL(12,2) NOT NULL DEFAULT 0");
    $done = true;
}

/** Müştəri açarı: telefonun son 9 rəqəmi, yoxdursa normallaşdırılmış ad. */
function km_key(string $telefon, string $ad): string {
    $d = preg_replace('/\D+/', '', $telefon) ?? '';
    if (strlen($d) >= 7) return 'tel:' . substr($d, -9);
    $a = mb_strtolower(trim((string)preg_replace('/\s+/', ' ', $ad)), 'UTF-8');
    return $a === '' ? 'ad:-' : 'ad:' . $a;
}

/** Sifarişin vasitəçi işarəsi və müştəri qiymətini yazır. */
function km_set_order(mysqli $c, int $sid, bool $vasiteci, float $price): bool {
    km_ensure($c);
    $v = $vasiteci ? 1 : 0; $p = ($vasiteci && $price > 0) ? round($price, 2) : null;
    $st = $c->prepare("UPDATE sifarisler SET vasiteci = ?, vasiteci_qiymet = ? WHERE id = ?");
    if (!$st) return false;
    $st->bind_param('idi', $v, $p, $sid); $ok = $st->execute(); $st->close();
    return $ok;
}

function km_blank(string $key, string $ad, string $tel): array {
    return ['key' => $key, 'ad' => $ad, 'tel' => $tel, 'orders' => [],
        'is' => 0.0, 'vas' => 0.0, 'eksik' => 0, 'pend_is' => 0.0, 'pend_vas' => 0.0,
        'odenen' => 0.0, 'odenen_auto' => 0.0, 'vas_odenen' => 0.0, 'adj' => 0.0];
}

/** Göstəricilərin hesablanması (qal, tahsil, ödənilə bilən, mənfəət). */
function km_finish(array $x): array {
    $x['qal'] = round($x['is'] + $x['adj'] - $x['odenen'], 2);
    $x['tahsil_vas'] = round(min($x['vas'], $x['odenen']), 2);
    $x['odenile_bilen'] = round(min($x['vas'], $x['odenen']) - $x['vas_odenen'], 2);
    $x['menf'] = round($x['is'] - $x['vas'], 2);
    return $x;
}

/** Bütün vasitəçi sifarişləri, müştəri açarına görə qruplaşdırılmış hesablama ilə. */
function km_customers(mysqli $c): array {
    km_ensure($c);
    $del = d_col($c, 'sifarisler', 'deleted_at') ? ' AND s.deleted_at IS NULL' : '';
    $rows = d_rows($c, "SELECT s.id sid, s.musteri_adi, s.telefon, s.vasiteci_qiymet, k.id kid, k.tip, k.tedarukcu, k.qiymet, k.qebul_at
        FROM sifarisler s LEFT JOIN kenar_is k ON k.sifaris_id = s.id AND k.status <> 'legv'
        WHERE s.vasiteci = 1$del ORDER BY s.id DESC LIMIT 3000");
    $cus = []; $ords = [];
    foreach ($rows as $r) {
        $sid = (int)$r['sid'];
        if (!isset($ords[$sid])) {
            $ords[$sid] = ['sid' => $sid, 'key' => km_key((string)$r['telefon'], (string)$r['musteri_adi']),
                'ad' => trim((string)$r['musteri_adi']), 'tel' => (string)$r['telefon'],
                'price' => $r['vasiteci_qiymet'] !== null ? (float)$r['vasiteci_qiymet'] : null, 'items' => [], 'acc' => false];
        }
        if ($r['kid'] !== null) $ords[$sid]['items'][] = ['id' => (int)$r['kid'], 'tip' => (string)$r['tip'], 'tedarukcu' => (string)$r['tedarukcu'],
            'qiymet' => $r['qiymet'] !== null ? (float)$r['qiymet'] : null, 'acc' => $r['qebul_at'] !== null];
        if ($r['qebul_at'] !== null) $ords[$sid]['acc'] = true;
    }
    /* Sifariş ödənişləri (satış ödənişləri) avtomatik müştərinin tahsilatına düşür. */
    $autoBy = [];
    $pc = st_pc($c);
    if ($pc['ok'] && $ords) {
        $in = implode(',', array_map('intval', array_keys($ords)));
        foreach (d_rows($c, "SELECT satis_id, SUM(`{$pc['am']}`) m FROM satis_odenisleri WHERE satis_type='sifaris' AND satis_id IN ($in){$pc['del']} GROUP BY satis_id") as $r) $autoBy[(int)$r['satis_id']] = (float)$r['m'];
    }
    foreach ($ords as $o) {
        $cu = $cus[$o['key']] ?? km_blank($o['key'], $o['ad'], $o['tel']);
        $auto = (float)($autoBy[(int)$o['sid']] ?? 0);
        $cu['odenen'] += $auto; $cu['odenen_auto'] += $auto;
        if ($cu['ad'] === '') $cu['ad'] = $o['ad'];
        if ($cu['tel'] === '') $cu['tel'] = $o['tel'];
        $vasAcc = 0.0; $vasPend = 0.0;
        foreach ($o['items'] as $it) { $q = (float)($it['qiymet'] ?? 0); if ($it['acc']) $vasAcc += $q; else $vasPend += $q; }
        $price = (float)($o['price'] ?? 0);
        if ($o['acc']) {
            $cu['is'] += $price; if ($price <= 0) $cu['eksik']++;
            $cu['vas'] += $vasAcc; $cu['pend_vas'] += $vasPend;
        } else {
            $cu['pend_is'] += $price; $cu['pend_vas'] += $vasPend;
        }
        $o['vas_acc'] = $vasAcc;
        $cu['orders'][] = $o;
        $cus[$o['key']] = $cu;
    }
    foreach (d_rows($c, "SELECT musteri_key, nov, SUM(mebleg) m, SUM(vas_mebleg) v, MAX(musteri_ad) ad FROM kenar_musteri_hesab GROUP BY musteri_key, nov") as $r) {
        $k = (string)$r['musteri_key'];
        if (!isset($cus[$k])) $cus[$k] = km_blank($k, (string)$r['ad'], '');
        if ($cus[$k]['ad'] === '') $cus[$k]['ad'] = (string)$r['ad'];
        $m = (float)$r['m'];
        if ($r['nov'] === 'odenis') $cus[$k]['odenen'] += $m;
        elseif ($r['nov'] === 'vasiteci') $cus[$k]['vas_odenen'] += $m;
        elseif ($r['nov'] === 'duzelis') $cus[$k]['adj'] += $m;
        elseif ($r['nov'] === 'kohne') { $cus[$k]['is'] += $m; $cus[$k]['vas'] += (float)$r['v']; }
    }
    foreach ($cus as $k => $x) $cus[$k] = km_finish($x);
    return $cus;
}

/** Bir müştərinin göstəriciləri. Sifarişi və ya yazılışı olmayan müştəri üçün də sıfırlarla qaytarır. */
function km_customer(mysqli $c, string $key, string $ad = '', string $tel = ''): array {
    $all = km_customers($c);
    return $all[$key] ?? km_finish(km_blank($key, $ad, $tel));
}

/** Müştərinin ödənişi (odenis), vasitəçiyə ödəniş (vasiteci) və ya düzəliş (duzelis). */
function km_add(mysqli $c, string $key, string $ad, string $nov, float $m, string $qeyd, string $by, float $vas = 0.0): bool {
    km_ensure($c);
    if ($nov === 'duzelis' ? abs($m) < 0.005 : ($nov === 'kohne' ? ($m <= 0 && $vas <= 0) : $m <= 0)) return false;
    $st = $c->prepare("INSERT INTO kenar_musteri_hesab (musteri_key, musteri_ad, tarix, nov, mebleg, vas_mebleg, qeyd, created_by) VALUES (?, ?, NOW(), ?, ?, ?, ?, ?)");
    if (!$st) return false;
    $st->bind_param('sssddss', $key, $ad, $nov, $m, $vas, $qeyd, $by);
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

/** Müştəri üzrə əməliyyat: köhnə iş (kohne), ödəniş (odenis), vasitəçiyə ödəniş (vasiteci), düzəliş (duzelis). Qaytarır: [ok, mesaj]. */
function km_act(mysqli $c, string $key, string $ad, string $act, array $p, string $by): array {
    km_ensure($c);
    $num = fn(string $k): float => round((float)str_replace(',', '.', trim((string)($p[$k] ?? '0'))), 2);
    $qeyd = trim((string)($p['qeyd'] ?? ''));
    if ($act === 'kohne') {
        $mq = $num('mebleg'); $vq = $num('vas_mebleg');
        if ($mq <= 0 && $vq <= 0) return [false, 'Müştəri və ya vasitəçi qiymətindən ən azı biri yazılmalıdır.'];
        return km_add($c, $key, $ad, 'kohne', max(0, $mq), $qeyd !== '' ? $qeyd : 'Köhnə iş', $by, max(0, $vq)) ? [true, 'Köhnə iş əlavə olundu.'] : [false, 'Yazıla bilmədi.'];
    }
    if ($act === 'odenis') {
        return km_add($c, $key, $ad, 'odenis', $num('mebleg'), $qeyd !== '' ? $qeyd : 'Müştəri ödənişi', $by) ? [true, 'Müştəri ödənişi qeyd olundu.'] : [false, 'Məbləğ müsbət olmalıdır.'];
    }
    if ($act === 'vasiteci') {
        $m = $num('mebleg'); $cu = km_customer($c, $key, $ad);
        $can = (float)$cu['odenile_bilen'];
        if ($m <= 0) return [false, 'Məbləğ müsbət olmalıdır.'];
        if ($m > $can + 0.005) return [false, 'Vasitəçiyə ən çox ' . number_format(max(0, $can), 2, '.', ' ') . ' AZN ödənə bilərsiniz (müştəridən tahsil olunandan artıq ödəmək olmaz).'];
        return km_add($c, $key, $ad, 'vasiteci', $m, $qeyd !== '' ? $qeyd : 'Vasitəçiyə ödəniş', $by) ? [true, 'Vasitəçiyə ödəniş qeyd olundu.'] : [false, 'Ödəniş yazıla bilmədi.'];
    }
    if ($act === 'duzelis') {
        return km_add($c, $key, $ad, 'duzelis', $num('mebleg'), $qeyd !== '' ? $qeyd : 'Düzəliş', $by) ? [true, 'Düzəliş yazıldı.'] : [false, 'Məbləğ 0 ola bilməz.'];
    }
    return [false, 'Əməliyyat tanınmadı.'];
}

/** Sifariş səhifəsindən gələn POST-u emal edir. Qaytarır: [ok, mesaj]. */
function km_handle(mysqli $c, int $sid, array $p, string $by): array {
    km_ensure($c);
    $act = (string)($p['act'] ?? '');
    if ($act === 'set') {
        $price = round((float)str_replace(',', '.', trim((string)($p['vasiteci_qiymet'] ?? '0'))), 2);
        $ok = km_set_order($c, $sid, !empty($p['vasiteci']), $price);
        return [$ok, $ok ? 'Vasitəçi məlumatı yadda saxlanıldı.' : 'Yadda saxlanmadı.'];
    }
    $o = d_one($c, "SELECT musteri_adi, telefon, vasiteci FROM sifarisler WHERE id = $sid LIMIT 1");
    if (!$o || !(int)$o['vasiteci']) return [false, 'Bu sifariş vasitəçi sifarişi deyil.'];
    $key = km_key((string)$o['telefon'], (string)$o['musteri_adi']);
    return km_act($c, $key, trim((string)$o['musteri_adi']), $act, $p, $by);
}
