<?php
/**
 * Məhsulun maya dəyəri (bir ədəd üçün):
 *   birbaşa  = material (ALIŞ qiyməti × istifadə olunan sahə payı) + furnitura      — mühərrikdə (brauzerdə) hesablanır
 *   alış     = birbaşa × alış xərci faizi (maşın pulu, alışa gedən işçinin vaxtı ÷ alınan material)
 *   sabit    = aylıq sabit xərclər (maaş, icarə, vergi, işıq, su, digər) ÷ təxmini aylıq satış sayı  (və ya birbaşa xərcə mütənasib)
 *   maya     = birbaşa + alış + sabit
 * Hər gün saytdakı hər məhsul üçün maya bazada saxlanır (maya_mehsul_gun) — statistika və aralıq (min–maks) buradan.
 * Marja tarixdən etibarən qoyulur (maya_marja); tövsiyə olunan marja keçən ayın və son günlərin faktiki satışına görə.
 */
require_once __DIR__ . '/maya_lib.php';

const MM_DEF = ['say' => 30, 'bolgu' => 'say', 'hedef' => 20, 'gun' => 6, 'alis_def' => 5, 'alis_isci' => 0, 'band' => 5.5, 'sayt' => 0];

function mm_ensure(mysqli $c): void {
    static $d = false; if ($d) return; $d = true; ma_ensure($c);
    $c->query("CREATE TABLE IF NOT EXISTS maya_mehsul_gun (tarix DATE NOT NULL, k VARCHAR(64) NOT NULL, birbasa DECIMAL(12,2) NOT NULL DEFAULT 0, alis DECIMAL(12,2) NOT NULL DEFAULT 0, sabit DECIMAL(12,2) NOT NULL DEFAULT 0, maya DECIMAL(12,2) NOT NULL DEFAULT 0, PRIMARY KEY (tarix, k), KEY kk (k)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS maya_marja (id INT AUTO_INCREMENT PRIMARY KEY, bas DATE NOT NULL, pct DECIMAL(7,2) NOT NULL, qeyd VARCHAR(190) NOT NULL DEFAULT '', kim VARCHAR(80) NOT NULL DEFAULT '', created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY b (bas)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Ayarlar: maya_ayar cədvəlində «mm_» ilə; yoxdursa standart. */
function mm_cfg(mysqli $c): array {
    mm_ensure($c); $o = MM_DEF;
    foreach (d_rows($c, "SELECT k, v FROM maya_ayar WHERE k LIKE 'mm\\_%'") as $r) {
        $k = substr((string)$r['k'], 3);
        if (array_key_exists($k, MM_DEF)) $o[$k] = is_string(MM_DEF[$k]) ? (string)$r['v'] : (float)$r['v'];
    }
    $o['bolgu'] = $o['bolgu'] === 'deyer' ? 'deyer' : 'say';
    $o['say'] = max(1, (float)$o['say']); $o['gun'] = max(1, min(31, (int)$o['gun']));
    // xərc tiplərinin rolu: tip => material | alis | sabit | xaric (standart: sabit)
    $o['tipler'] = json_decode(ma_get($c, 'mm_tipler', '{}'), true) ?: [];
    // material alış qiymətləri: tətbiqdəki material id => 1 list üçün alış qiyməti
    $o['alisq'] = json_decode(ma_get($c, 'mm_alisq', '{}'), true) ?: [];
    return $o;
}
function mm_set(mysqli $c, string $k, string $v): void { ma_set($c, 'mm_' . $k, $v); }

/** Xərc tipləri (gunluk_xercler + xerc_tipleri) */
function mm_exp_types(mysqli $c): array {
    $t = [];
    if (d_table($c, 'xerc_tipleri')) foreach (d_rows($c, 'SELECT ad FROM xerc_tipleri ORDER BY ad') as $r) $t[trim((string)$r['ad'])] = 1;
    if (d_table($c, 'gunluk_xercler') && d_col($c, 'gunluk_xercler', 'xerc_tip')) foreach (d_rows($c, "SELECT DISTINCT TRIM(xerc_tip) AS t FROM gunluk_xercler WHERE xerc_tip<>''") as $r) $t[(string)$r['t']] = 1;
    unset($t['']); $k = array_keys($t); sort($k); return $k;
}
/** Tipin rolu — adına görə təxmin (istifadəçi dəyişə bilər) */
function mm_role(array $cfg, string $tip): string {
    if (isset($cfg['tipler'][$tip]) && in_array($cfg['tipler'][$tip], ['material', 'alis', 'sabit', 'xaric'], true)) return $cfg['tipler'][$tip];
    $l = mb_strtolower($tip);
    if (preg_match('/material|laminat|ldsp|mdf|dvp|furnitur|metal|boya|profil|kromka|aksesuar/u', $l)) return 'material';
    if (preg_match('/nəqliyyat|neqliyyat|maşın|masin|yol|benzin|yanacaq|taksi|daşı|dasi|kuryer/u', $l)) return 'alis';
    return 'sabit';
}

/** Gün sayına görə aylıq məbləğin payı (hər günün öz ayının gün sayı ilə) */
function mm_prorate(float $monthly, string $from, string $to): float {
    if ($to < $from || $monthly <= 0) return 0.0; $s = 0.0;
    for ($t = strtotime($from), $e = strtotime($to); $t <= $e; $t += 86400) $s += $monthly / (int)date('t', $t);
    return $s;
}

/** Dövr üzrə xərclər: maaş, sabit (maya_sabit), xərc tipləri rollara görə. */
function mm_costs(mysqli $c, array $cfg, string $from, string $to): array {
    $o = ['maas' => 0.0, 'sabit' => 0.0, 'diger' => 0.0, 'material' => 0.0, 'alis' => 0.0, 'tip' => [], 'isci' => 0];
    if (d_table($c, 'isci_maas') && d_col($c, 'isci_maas', 'ayliq_maas')) {
        $hasIn = d_col($c, 'isci_maas', 'ise_qebul_tarixi'); $hasOut = d_col($c, 'isci_maas', 'is_bitme');
        foreach (d_rows($c, 'SELECT ayliq_maas AS m' . ($hasIn ? ', ise_qebul_tarixi AS a' : ", '' AS a") . ($hasOut ? ', is_bitme AS b' : ", '' AS b") . ' FROM isci_maas') as $w) {
            $m = (float)$w['m']; if ($m <= 0) continue;
            $a = substr((string)$w['a'], 0, 10); $b = substr((string)$w['b'], 0, 10);
            $f = ($a !== '' && $a > '0000-00-00' && $a > $from) ? $a : $from; $t = ($b !== '' && $b > '0000-00-00' && $b < $to) ? $b : $to;
            $v = mm_prorate($m, $f, $t); if ($v > 0) { $o['maas'] += $v; $o['isci']++; }
        }
    }
    foreach (d_rows($c, 'SELECT ad, ayliq FROM maya_sabit WHERE aktiv=1') as $r) { $v = mm_prorate((float)$r['ayliq'], $from, $to); $o['sabit'] += $v; $o['tip'][] = ['ad' => (string)$r['ad'], 'rol' => 'sabit', 'm' => round($v, 2), 'ayliq' => (float)$r['ayliq']]; }
    $o['alis'] += mm_prorate((float)$cfg['alis_isci'], $from, $to);
    if (d_table($c, 'gunluk_xercler') && d_col($c, 'gunluk_xercler', 'tarix') && d_col($c, 'gunluk_xercler', 'mebleg')) {
        $tip = d_col($c, 'gunluk_xercler', 'xerc_tip') ? "COALESCE(NULLIF(TRIM(xerc_tip),''),'Digər')" : "'Digər'";
        $dp = d_col($c, 'gunluk_xercler', 'deleted_at') ? ' AND deleted_at IS NULL' : '';
        $f = $c->real_escape_string($from); $t = $c->real_escape_string($to);
        foreach (d_rows($c, "SELECT $tip AS t, SUM(mebleg) AS s FROM gunluk_xercler WHERE DATE(tarix) BETWEEN '$f' AND '$t'$dp GROUP BY t") as $r) {
            $rol = mm_role($cfg, (string)$r['t']); $v = (float)$r['s'];
            if ($rol === 'material') $o['material'] += $v; elseif ($rol === 'alis') $o['alis'] += $v; elseif ($rol === 'sabit') $o['diger'] += $v;
            $o['tip'][] = ['ad' => (string)$r['t'], 'rol' => $rol, 'm' => round($v, 2)];
        }
    }
    $o['ust'] = round($o['maas'] + $o['sabit'] + $o['diger'], 2);   // sabit (üst) xərclər: məhsula bölünən
    // alış xərci faizi: alışa çəkilən xərc ÷ alınan material (material yoxdursa — standart faiz)
    $o['alisPct'] = $o['material'] > 0 ? round($o['alis'] / $o['material'] * 100, 2) : (float)$cfg['alis_def'];
    $o['alisPctSrc'] = $o['material'] > 0 ? 'faktiki' : 'standart';
    foreach (['maas', 'sabit', 'diger', 'material', 'alis'] as $k) $o[$k] = round($o[$k], 2);
    return $o;
}

/** Bu dövrdə satılmış sifarişlər (sifariş tarixinə görə): məbləğ + layihə (varsa). */
function mm_sold(mysqli $c, string $from, string $to): array {
    if (!d_table($c, 'sifarisler')) return [];
    $tot = o_total_expr($c); $del = d_col($c, 'sifarisler', 'deleted_at') ? ' AND s.deleted_at IS NULL' : ''; $arx = d_col($c, 'sifarisler', 'arxiv') ? ' AND s.arxiv=0' : '';
    $hasCode = d_col($c, 'sifarisler', 'sifaris_id'); $pj = d_table($c, 'skaf_olcu') ? 'o.project' : 'NULL'; $join = d_table($c, 'skaf_olcu') ? 'LEFT JOIN skaf_olcu o ON o.sifaris_id = s.id' : '';
    $f = $c->real_escape_string($from); $t = $c->real_escape_string($to); $out = [];
    foreach (d_rows($c, "SELECT s.id, " . ($hasCode ? 's.sifaris_id' : 'CAST(s.id AS CHAR)') . " AS kod, DATE(s.tarix) AS td, $tot AS tot, $pj AS pj FROM sifarisler s $join WHERE DATE(s.tarix) BETWEEN '$f' AND '$t'$del$arx ORDER BY s.tarix") as $r) {
        if ((float)$r['tot'] <= 0) continue;
        $p = $r['pj'] ? json_decode((string)$r['pj'], true) : null; $cabs = is_array($p) && is_array($p['cabinets'] ?? null) ? $p['cabinets'] : null;
        $out[] = ['id' => (int)$r['id'], 'kod' => (string)$r['kod'], 'td' => (string)$r['td'], 'tot' => round((float)$r['tot'], 2), 'cabs' => $cabs];
    }
    return $out;
}

/** Tarixdə qüvvədə olan marja (%) — yoxdursa null */
function mm_marja_at(mysqli $c, string $date): ?array {
    mm_ensure($c); $d = $c->real_escape_string($date);
    $r = d_one($c, "SELECT * FROM maya_marja WHERE bas <= '$d' ORDER BY bas DESC, id DESC LIMIT 1");
    return $r ? ['pct' => (float)$r['pct'], 'bas' => (string)$r['bas'], 'qeyd' => (string)$r['qeyd']] : null;
}

/**
 * Bir ədəd məhsulun sabit xərc payının parametrləri (cari ay, təxmini satış sayına görə):
 * say rejimi — hər məhsula eyni məbləğ; deyer — birbaşa xərcin faizi (üst xərc ÷ ayın material alışı).
 */
function mm_rates(mysqli $c, array $cfg, ?string $asof = null): array {
    $asof = $asof ?: date('Y-m-d'); $m0 = date('Y-m-01', strtotime($asof)); $me = date('Y-m-t', strtotime($asof));
    $C = mm_costs($c, $cfg, $m0, $me);   // ayın tam planı: maaş və sabit — bütün ay; faktiki xərclər — bu günə qədər yazılanlar
    // faktiki «digər» xərclər ay bitməyib — keçən ayın səviyyəsi ilə tamamlanır (hansı böyükdürsə)
    $pm0 = date('Y-m-01', strtotime($m0 . ' -1 month')); $pme = date('Y-m-t', strtotime($pm0));
    $P = mm_costs($c, $cfg, $pm0, $pme);
    $diger = max($C['diger'], $P['diger']); $ust = round($C['maas'] + $C['sabit'] + $diger, 2);
    $alisPct = $C['material'] > 0 ? $C['alisPct'] : ($P['material'] > 0 ? $P['alisPct'] : (float)$cfg['alis_def']);
    $perUnit = round($ust / $cfg['say'], 2);
    $matBase = max($C['material'], $P['material']);
    $pctOfDirect = $matBase > 0 ? round($ust / $matBase * 100, 2) : 0.0;
    $mode = $cfg['bolgu'] === 'deyer' && $pctOfDirect > 0 ? 'deyer' : 'say';
    return ['ust' => $ust, 'maas' => $C['maas'], 'sabit' => $C['sabit'], 'diger' => $diger, 'alisPct' => $alisPct, 'perUnit' => $perUnit,
        'pctOfDirect' => $pctOfDirect, 'mode' => $mode, 'say' => $cfg['say'], 'C' => $C, 'P' => $P];
}

/** Sayta gedən maya ayarları (web_cfg settings.web.maya) — «Saytda qiymət = maya + marja» açıqdırsa */
function mm_web(mysqli $c): ?array {
    try {
        $cfg = mm_cfg($c); if (empty($cfg['sayt'])) return null;
        $mj = mm_marja_at($c, date('Y-m-d')); if (!$mj) return null;
        $R = mm_rates($c, $cfg);
        return ['on' => true, 'alis' => (object)array_map('floatval', $cfg['alisq']), 'alisPct' => $R['alisPct'], 'mode' => $R['mode'],
            'perUnit' => $R['perUnit'], 'pctOfDirect' => $R['pctOfDirect'], 'marja' => $mj['pct']];
    } catch (Throwable $e) { return null; }
}
