<?php
/**
 * Maya dəyəri: aylıq xərclər (işçi maaşları, sabit xərclər, faktiki xərclər/material) GÜNDƏLİK hesablanır
 * və həmin tarixə qədər təhvil verilmiş sifarişlərin üzərinə bölünür. Hər gün dəyişir.
 */
require_once __DIR__ . '/dash_lib.php';
require_once __DIR__ . '/orders_lib.php';

function ma_ensure(mysqli $c): void {
    static $d = false; if ($d) return; $d = true;
    $c->query("CREATE TABLE IF NOT EXISTS maya_sabit (id INT AUTO_INCREMENT PRIMARY KEY, ad VARCHAR(120) NOT NULL, ayliq DECIMAL(12,2) NOT NULL DEFAULT 0, aktiv TINYINT NOT NULL DEFAULT 1) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS maya_ayar (k VARCHAR(40) PRIMARY KEY, v TEXT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
function ma_get(mysqli $c, string $k, string $def = ''): string { ma_ensure($c); $r = d_one($c, "SELECT v FROM maya_ayar WHERE k='" . $c->real_escape_string($k) . "'"); return $r ? (string)$r['v'] : $def; }
function ma_set(mysqli $c, string $k, string $v): void { ma_ensure($c); $st = $c->prepare('REPLACE INTO maya_ayar (k, v) VALUES (?,?)'); $st->bind_param('ss', $k, $v); $st->execute(); $st->close(); }

/** Ay üzrə: [ayın başı, ayın sonu, hesablama günü (asof, ay daxilinə sıxılır), ayın gün sayı, keçən gün sayı] */
function ma_span(string $ym, string $asof, string $bas = ''): array {
    $s = $ym . '-01'; $dim = (int)date('t', strtotime($s)); $e = $ym . '-' . sprintf('%02d', $dim);
    if ($asof < $s) $asof = $s; if ($asof > $e) $asof = $e;
    $f = ($bas !== '' && $bas > $s) ? $bas : $s;   /* başlanğıc tarixi: bundan əvvəlki xərclər nəzərə alınmır */
    $n = $asof >= $f ? (int)floor((strtotime($asof) - strtotime($f)) / 86400) + 1 : 0;
    return ['s' => $s, 'e' => $e, 'f' => $f, 'asof' => $asof, 'dim' => $dim, 'gun' => (int)date('j', strtotime($asof)), 'n' => $n];
}

/** Xərc hovuzları (tarixə qədər hesablanmış). */
function ma_pools(mysqli $c, string $ym, string $asof): array {
    ma_ensure($c); $sp = ma_span($ym, $asof, ma_get($c, 'baslangic', '')); $pools = [];
    // 1) İşçi maaşları (isci_maas.ayliq_maas, işə qəbul/çıxış tarixinə görə günlər üzrə)
    if (d_table($c, 'isci_maas') && d_col($c, 'isci_maas', 'ayliq_maas')) {
        $hasIn = d_col($c, 'isci_maas', 'ise_qebul_tarixi'); $hasOut = d_col($c, 'isci_maas', 'is_bitme'); $sum = 0.0; $n = 0;
        foreach (d_rows($c, 'SELECT ayliq_maas AS m' . ($hasIn ? ', ise_qebul_tarixi AS a' : ", '' AS a") . ($hasOut ? ', is_bitme AS b' : ", '' AS b") . ' FROM isci_maas') as $w) {
            $m = (float)$w['m']; if ($m <= 0) continue;
            $a = substr((string)$w['a'], 0, 10); $b = substr((string)$w['b'], 0, 10);
            $from = ($a !== '' && $a > '0000-00-00' && $a > $sp['f']) ? $a : $sp['f']; $to = ($b !== '' && $b > '0000-00-00' && $b < $sp['asof']) ? $b : $sp['asof'];
            $days = (int)floor((strtotime($to) - strtotime($from)) / 86400) + 1; if ($days <= 0) continue;
            $sum += $m * $days / $sp['dim']; $n++;
        }
        $pools[] = ['qrup' => 'maas', 'ad' => 'İşçi maaşları (' . $n . ' işçi, gündəlik hesablanır, ödənilməsə də)', 'mebleg' => round($sum, 2)];
    }
    // 2) Sabit aylıq xərclər (icarə, kommunal və s.) - gündəlik
    foreach (d_rows($c, 'SELECT * FROM maya_sabit WHERE aktiv=1 ORDER BY id') as $r)
        $pools[] = ['qrup' => 'sabit', 'ad' => $r['ad'] . ' (aylıq ' . number_format((float)$r['ayliq'], 2, '.', '') . ' ₼)', 'mebleg' => round((float)$r['ayliq'] * $sp['n'] / $sp['dim'], 2), 'id' => (int)$r['id']];
    // 3) Faktiki xərclər (gunluk_xercler: material və s.) - həmin tarixə qədər olduğu kimi
    if (d_table($c, 'gunluk_xercler') && d_col($c, 'gunluk_xercler', 'tarix') && d_col($c, 'gunluk_xercler', 'mebleg')) {
        $tip = d_col($c, 'gunluk_xercler', 'xerc_tip') ? "COALESCE(NULLIF(xerc_tip,''),'Digər')" : "'Xərclər'";
        $dp = d_col($c, 'gunluk_xercler', 'deleted_at') ? ' AND deleted_at IS NULL' : '';
        $xaric = array_filter(array_map('trim', explode('|', ma_get($c, 'xaric', ''))));
        foreach (d_rows($c, "SELECT $tip AS t, SUM(mebleg) AS s FROM gunluk_xercler WHERE DATE(tarix) BETWEEN '{$sp['f']}' AND '{$sp['asof']}'$dp GROUP BY t ORDER BY s DESC") as $r)
            $pools[] = ['qrup' => 'faktiki', 'ad' => (string)$r['t'], 'mebleg' => round((float)$r['s'], 2), 'xaric' => in_array((string)$r['t'], $xaric, true)];
    }
    return $pools;
}

/** Təhvil verilmiş sifarişlər: id => təhvil tarixi (bütün tapşırıqlar bitib). */
function ma_delivered(mysqli $c, string $from, string $to): array {
    $out = []; if (!d_table($c, 'sifaris_tapshiriq')) return $out;
    $del = d_col($c, 'sifarisler', 'deleted_at') ? ' AND s.deleted_at IS NULL' : '';
    foreach (d_rows($c, "SELECT t.sifaris_id AS id, MAX(t.bitme) AS d FROM sifaris_tapshiriq t JOIN sifarisler s ON s.id=t.sifaris_id WHERE 1=1$del GROUP BY t.sifaris_id HAVING SUM(t.status<>'bitdi')=0 AND MAX(t.bitme) IS NOT NULL") as $r) {
        $d = substr((string)$r['d'], 0, 10); if ($d >= $from && $d <= $to) $out[(int)$r['id']] = $d;
    }
    return $out;
}

/** Bölüşdürmə: hovuzların cəmi sifarişlərin üzərinə (satış məbləği və ya say üzrə). */
function ma_alloc(mysqli $c, string $ym, string $asof): array {
    $sp = ma_span($ym, $asof, ma_get($c, 'baslangic', '')); $pools = ma_pools($c, $ym, $asof); $esas = ma_get($c, 'esas', 'deyer') === 'say' ? 'say' : 'deyer';
    $pool = 0.0; foreach ($pools as $p) if (empty($p['xaric'])) $pool += (float)$p['mebleg'];
    $deliv = ma_delivered($c, $sp['s'], $sp['asof']); $delAll = ma_delivered($c, '0000-00-00', '9999-12-31'); $rows = []; $sumW = 0.0;
    $hasCode = d_col($c, 'sifarisler', 'sifaris_id'); $hasM = d_col($c, 'sifarisler', 'musteri_adi'); $tot = o_total_expr($c); $adv = o_advance_expr($c);
    $del = d_col($c, 'sifarisler', 'deleted_at') ? ' AND s.deleted_at IS NULL' : ''; $arx = d_col($c, 'sifarisler', 'arxiv') ? ' AND s.arxiv=0' : '';
    $join = ''; $paid = $adv;
    if (d_table($c, 'satis_odenisleri') && d_col($c, 'satis_odenisleri', 'satis_type') && d_col($c, 'satis_odenisleri', 'satis_id') && ($am = d_pick($c, 'satis_odenisleri', ['mebleg', 'amount'])) !== '') {
        $dp = d_col($c, 'satis_odenisleri', 'deleted_at') ? ' AND deleted_at IS NULL' : '';
        $join = "LEFT JOIN (SELECT satis_id AS sid, SUM(CAST(`$am` AS DECIMAL(14,2))) AS paid FROM satis_odenisleri WHERE satis_type='sifaris'$dp GROUP BY satis_id) pay ON pay.sid = s.id"; $paid = "($adv + COALESCE(pay.paid,0))";
    }
    // Baza: yalnız avans/ödəniş alınmış sifarişlər (tam ödənilənlər də): 1) dövrdə təhvil verilənlər, 2) hələ təhvil verilməyib, istehsaldadır
    foreach (d_rows($c, "SELECT s.id, " . ($hasCode ? 's.sifaris_id' : 'CAST(s.id AS CHAR)') . " AS kod, " . ($hasM ? 's.musteri_adi' : "''") . " AS musteri, DATE(s.tarix) AS td, $tot AS tot, $paid AS paid FROM sifarisler s $join WHERE 1=1$del$arx AND DATE(s.tarix) <= '{$sp['asof']}'") as $r) {
        $id = (int)$r['id'];
        if ((float)$r['paid'] <= 0.009) continue; // avans/ödəniş alınmayıb - bölüşdürülmür
        if (isset($deliv[$id])) { $tip = 'teslim'; $dt = $deliv[$id]; }
        elseif (!isset($delAll[$id]) || $delAll[$id] > $sp['asof']) { $tip = 'avans'; $dt = ''; }
        else continue;
        // Gəlir əsası: təhvil verilmiş sifariş 100% (tam dəyər), istehsaldakı sifariş yalnız alınmış avans/ödəniş
        $gelir = $tip === 'teslim' ? (float)$r['tot'] : min((float)$r['paid'], (float)$r['tot'] > 0 ? (float)$r['tot'] : (float)$r['paid']);
        $w = $esas === 'say' ? 1.0 : max(0.0, $gelir);
        $rows[$id] = ['id' => $id, 'kod' => $r['kod'], 'musteri' => $r['musteri'], 'tarix' => $dt, 'tip' => $tip, 'tot' => (float)$r['tot'], 'paid' => (float)$r['paid'], 'gelir' => $gelir, 'w' => $w]; $sumW += $w;
    }
    foreach ($rows as &$r) { $r['pay'] = $sumW > 0 ? $r['w'] / $sumW : 0; $r['xerc'] = round($pool * $r['pay'], 2); $r['menfeet'] = round($r['gelir'] - $r['xerc'], 2); $r['marja'] = $r['gelir'] > 0 ? round($r['menfeet'] / $r['gelir'] * 100, 1) : 0; } unset($r);
    uasort($rows, fn($a, $b) => strcmp($a['tip'], $b['tip']) ?: (strcmp($b['tarix'], $a['tarix']) ?: $b['id'] <=> $a['id']));
    return ['sp' => $sp, 'pools' => $pools, 'pool' => round($pool, 2), 'esas' => $esas, 'rows' => $rows, 'satis' => array_sum(array_column($rows, 'gelir'))];
}
