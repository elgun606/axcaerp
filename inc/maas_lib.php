<?php
declare(strict_types=1);
/**
 * inc/maas_lib.php - işçi davamiyyəti və maaş hesablama mühərriki (köhnə sistemin qaydaları ilə).
 * Köhnə cədvəllər: isci_maas, isci_giris_cixis, isci_giris_cixis_manual, isci_icaze_saat, isci_bayram_gunleri,
 * isci_is_gunu_override, isci_maas_deyisiklikleri, isci_odenisleri, isci_baslangic_alacaq.
 *
 * Qaydalar (köhnə isci_public.php ilə eyni):
 *  - iş günü sayı = ayın günləri − təqvim bazarları (bayram çıxılmır); gün maaşı = aylıq/iş günü; saat = gün/gunluk_saat.
 *  - bayram və (override olmayan) bazar günləri istirahətdir; orada giriş+çıxış varsa "artıq saat" kimi (əmsalla) ödənir.
 *  - giriş pəncərəsi: iş başlanğıcından 60 dəq əvvəldən; çıxış: iş bitməsindən ən çox 10 saat sonra.
 *  - çatışan saat (gec gəlmə / tez getmə / gəlməmə) ayda 1 saat (gecikme_limit_saat) güzəştlidir; sonrası baza maaşdan çıxılır,
 *    üstəlik güzəştdən sonrakı çatışmaya saatda 0.5 AZN gəlməmə cəriməsi var.
 *  - icazə saatları işlənmiş sayılır, amma həmin saat maaşdan çıxılır.
 *  - iş bitməsindən 60 dəq sonra çıxanda artıq saat: saat >= elave_limit_saat olarsa elave_emsal ilə, yoxsa 1x.
 */

require_once __DIR__ . '/dash_lib.php';

function mz_ensure(mysqli $c): void {
    static $d = false; if ($d) return; $d = true;
    $c->query("CREATE TABLE IF NOT EXISTS isci_maas (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, ayliq_maas DOUBLE NOT NULL DEFAULT 0, vezife VARCHAR(255) NULL, gunluk_saat DOUBLE NOT NULL DEFAULT 8.5, ise_qebul_tarixi DATE NULL, is_baslama TIME NULL, is_bitme TIME NULL, UNIQUE KEY uq_user (user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS isci_giris_cixis (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, giris_vaxti DATETIME NULL, cixis_vaxti DATETIME NULL, kaynak VARCHAR(20) NULL, KEY (user_id), KEY (giris_vaxti)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS isci_giris_cixis_manual (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, tarix DATE NOT NULL, giris TIME NULL, cixis TIME NULL, qeyd VARCHAR(255) DEFAULT NULL, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY uniq_user_tarix (user_id, tarix)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS isci_icaze_saat (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, tarix DATE NOT NULL, saat DECIMAL(5,2) NOT NULL DEFAULT 0, qeyd VARCHAR(255) DEFAULT NULL, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY uniq_user_tarix (user_id, tarix)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS isci_bayram_gunleri (id INT AUTO_INCREMENT PRIMARY KEY, tarix DATE NOT NULL, qeyd VARCHAR(255) DEFAULT '', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uniq_tarix (tarix)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS isci_is_gunu_override (id INT AUTO_INCREMENT PRIMARY KEY, tarix DATE NOT NULL, is_is_gunu TINYINT(1) NOT NULL DEFAULT 0, qeyd VARCHAR(255) DEFAULT '', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uniq_tarix (tarix)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS isci_maas_deyisiklikleri (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, tarix_from DATE NOT NULL, old_maas DECIMAL(12,2) NOT NULL DEFAULT 0, artim DECIMAL(12,2) NOT NULL DEFAULT 0, new_maas DECIMAL(12,2) NOT NULL DEFAULT 0, qeyd VARCHAR(255) DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uniq_user_tarix (user_id, tarix_from)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS isci_odenisleri (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, mebleg DOUBLE NOT NULL DEFAULT 0, qeyd VARCHAR(255) NULL, tarix DATETIME NULL, KEY (user_id), KEY (tarix)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS isci_baslangic_alacaq (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, basla DATE NOT NULL, mebleg DOUBLE NOT NULL DEFAULT 0, UNIQUE KEY uq (user_id, basla)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    foreach (['gecikme_limit_saat' => 'DOUBLE NOT NULL DEFAULT 1', 'gecikme_emsal' => 'DOUBLE NOT NULL DEFAULT 1', 'elave_limit_saat' => 'DOUBLE NOT NULL DEFAULT 1', 'elave_emsal' => 'DOUBLE NOT NULL DEFAULT 1',
              'zkteco_required' => 'TINYINT(1) NOT NULL DEFAULT 1', 'gecikme_apply' => 'TINYINT(1) NOT NULL DEFAULT 1', 'maas_cerime_apply' => 'TINYINT(1) NOT NULL DEFAULT 1', 'isden_cixis_tarixi' => 'DATE NULL',
              'ayliq_maas' => 'DOUBLE NOT NULL DEFAULT 0', 'vezife' => 'VARCHAR(255) NULL', 'gunluk_saat' => 'DOUBLE NOT NULL DEFAULT 8.5', 'ise_qebul_tarixi' => 'DATE NULL', 'is_baslama' => 'TIME NULL', 'is_bitme' => 'TIME NULL'] as $col => $def)
        if (!d_col($c, 'isci_maas', $col)) $c->query("ALTER TABLE isci_maas ADD COLUMN $col $def");
    foreach (['kaynak' => 'VARCHAR(20) NULL', 'cixis_vaxti' => 'DATETIME NULL'] as $col => $def) if (!d_col($c, 'isci_giris_cixis', $col)) $c->query("ALTER TABLE isci_giris_cixis ADD COLUMN $col $def");
}

function mz_hms(int $sec): string { $sec = max(0, $sec); return sprintf('%02d:%02d:%02d', intdiv($sec, 3600), intdiv($sec % 3600, 60), $sec % 60); }
function mz_hm(int $sec): string { $sec = max(0, $sec); return sprintf('%d:%02d', intdiv($sec, 3600), intdiv($sec % 3600, 60)); }
function mz_money(float $v): string { return number_format($v, 2, '.', ' '); }

/** İşçinin parametrləri (isci_maas + defaultlar). */
function mz_params(mysqli $c, int $uid): array {
    $r = d_one($c, "SELECT * FROM isci_maas WHERE user_id=$uid LIMIT 1") ?: [];
    return [
        'var' => (bool)$r, 'ayliq' => (float)($r['ayliq_maas'] ?? 0), 'vezife' => (string)($r['vezife'] ?? ''), 'gunluk_saat' => ((float)($r['gunluk_saat'] ?? 0)) > 0 ? (float)$r['gunluk_saat'] : 8.5,
        'ise' => !empty($r['ise_qebul_tarixi']) ? date('Y-m-d', strtotime((string)$r['ise_qebul_tarixi'])) : '', 'cixis_tarixi' => !empty($r['isden_cixis_tarixi']) ? date('Y-m-d', strtotime((string)$r['isden_cixis_tarixi'])) : '',
        'baslama' => preg_match('/^\d{2}:\d{2}(:\d{2})?$/', (string)($r['is_baslama'] ?? '')) ? substr((string)$r['is_baslama'] . ':00', 0, 8) : '09:00:00', 'bitme' => preg_match('/^\d{2}:\d{2}(:\d{2})?$/', (string)($r['is_bitme'] ?? '')) ? substr((string)$r['is_bitme'] . ':00', 0, 8) : '18:00:00',
        'grace' => isset($r['gecikme_limit_saat']) ? (float)$r['gecikme_limit_saat'] : 1.0, 'g_emsal' => isset($r['gecikme_emsal']) ? (float)$r['gecikme_emsal'] : 1.0,
        'e_limit' => isset($r['elave_limit_saat']) ? (float)$r['elave_limit_saat'] : 1.0, 'e_emsal' => isset($r['elave_emsal']) ? (float)$r['elave_emsal'] : 2.0,
        'zk' => isset($r['zkteco_required']) ? (int)$r['zkteco_required'] : 1, 'gec_apply' => isset($r['gecikme_apply']) ? (int)$r['gecikme_apply'] : 1, 'aktiv' => isset($r['maas_cerime_apply']) ? (int)$r['maas_cerime_apply'] : 1,
    ];
}
function mz_eff_salary(string $d, float $fallback, array $ch): float {
    if (!$ch) return $fallback; if ($d < $ch[0]['tarix_from']) return (float)$ch[0]['old_maas'];
    $cur = (float)$ch[0]['new_maas']; foreach ($ch as $x) { if ($x['tarix_from'] <= $d) $cur = (float)$x['new_maas']; else break; } return $cur;
}
/** Bir gün üçün giriş/çıxış (köhnə gun_ucun_giris_cixis ilə eyni qayda), əvvəlcədən yüklənmiş sətirlərdən. */
function mz_day_punch(array $rows, string $d, string $bas, string $bit, int $early = 60, int $maxOt = 10): array {
    $none = ['ilk' => null, 'son' => null, 'worked_sec' => 0, 'has_in' => false, 'has_out' => false, 'has_any' => false];
    $ws = strtotime("$d $bas"); $we = strtotime("$d $bit"); if (!$ws || !$we || $we <= $ws) return $none;
    $p = [];
    foreach ($rows as $r) { $gi = !empty($r['giris_vaxti']) ? (string)$r['giris_vaxti'] : ''; $co = !empty($r['cixis_vaxti']) ? (string)$r['cixis_vaxti'] : '';
        if (($gi !== '' && substr($gi, 0, 10) === $d) || ($co !== '' && substr($co, 0, 10) === $d)) { if ($gi !== '' && ($t = strtotime($gi))) $p[] = $t; if ($co !== '' && ($t = strtotime($co))) $p[] = $t; } }
    if (!$p) return $none; sort($p); $p = array_values(array_unique($p));
    $in = null; foreach ($p as $t) if ($t >= $ws - $early * 60 && $t <= $we) { $in = $t; break; }
    if ($in === null) return ['ilk' => null, 'son' => null, 'worked_sec' => 0, 'has_in' => false, 'has_out' => false, 'has_any' => true];
    $out = null; $lim = $we + $maxOt * 3600; for ($i = count($p) - 1; $i >= 0; $i--) if ($p[$i] <= $lim && $p[$i] >= $in + 60) { $out = $p[$i]; break; }
    $w = 0; if ($out !== null) { $a = max($in, $ws); $b = min($out, $we); if ($b > $a) $w = $b - $a; }
    return ['ilk' => date('Y-m-d H:i:s', $in), 'son' => $out !== null ? date('Y-m-d H:i:s', $out) : null, 'worked_sec' => $w, 'has_in' => true, 'has_out' => $out !== null, 'has_any' => true];
}

/** Ayın bayramları və bazar override-ları (bütün işçilər üçün ümumi). */
function mz_calendar(mysqli $c, string $ym): array {
    $a = $ym . '-01'; $b = date('Y-m-t', strtotime($a)); $hol = []; $ov = [];
    foreach (d_rows($c, "SELECT tarix, qeyd FROM isci_bayram_gunleri WHERE tarix BETWEEN '$a' AND '$b'") as $r) $hol[(string)$r['tarix']] = (string)$r['qeyd'];
    foreach (d_rows($c, "SELECT tarix, is_is_gunu, qeyd FROM isci_is_gunu_override WHERE tarix BETWEEN '$a' AND '$b'") as $r) $ov[(string)$r['tarix']] = ['v' => (int)$r['is_is_gunu'], 'q' => (string)$r['qeyd']];
    return ['hol' => $hol, 'ov' => $ov];
}

/** Bir işçinin bir ay üzrə tam hesabı. Qaytarır ['p'=>params,'s'=>summary,'days'=>[...]]. */
function mz_calc(mysqli $c, int $uid, string $ym, ?array $cal = null): array {
    mz_ensure($c); $p = mz_params($c, $uid); $cal = $cal ?? mz_calendar($c, $ym);
    $a = $ym . '-01'; $b = date('Y-m-t', strtotime($a)); $today = date('Y-m-d'); $nDays = (int)date('t', strtotime($a));
    $sundays = 0; for ($i = 1; $i <= $nDays; $i++) if ((int)date('w', strtotime("$ym-" . sprintf('%02d', $i))) === 0) $sundays++;
    $ish = max(0, $nDays - $sundays);
    $ch = d_rows($c, "SELECT tarix_from, old_maas, artim, new_maas, qeyd FROM isci_maas_deyisiklikleri WHERE user_id=$uid AND tarix_from <= '$b' ORDER BY tarix_from ASC");
    $punch = d_rows($c, "SELECT giris_vaxti, cixis_vaxti FROM isci_giris_cixis WHERE user_id=$uid AND ((giris_vaxti >= DATE_SUB('$a', INTERVAL 1 DAY) AND giris_vaxti < DATE_ADD('$b', INTERVAL 2 DAY)) OR (cixis_vaxti >= '$a' AND cixis_vaxti < DATE_ADD('$b', INTERVAL 2 DAY))) ORDER BY id ASC");
    $man = []; foreach (d_rows($c, "SELECT tarix, giris, cixis FROM isci_giris_cixis_manual WHERE user_id=$uid AND tarix BETWEEN '$a' AND '$b'") as $r) $man[(string)$r['tarix']] = $r;
    $icz = []; foreach (d_rows($c, "SELECT tarix, saat, qeyd FROM isci_icaze_saat WHERE user_id=$uid AND tarix BETWEEN '$a' AND '$b'") as $r) $icz[(string)$r['tarix']] = $r;
    $pay = []; $paySum = 0.0; foreach (d_rows($c, "SELECT id, mebleg, qeyd, tarix FROM isci_odenisleri WHERE user_id=$uid AND tarix >= '$a 00:00:00' AND tarix <= '$b 23:59:59' ORDER BY tarix, id") as $r) { $pay[substr((string)$r['tarix'], 0, 10)][] = $r; $paySum += (float)$r['mebleg']; }
    $open = (float)(d_one($c, "SELECT mebleg FROM isci_baslangic_alacaq WHERE user_id=$uid AND basla='$a' LIMIT 1")['mebleg'] ?? 0);

    $graceSec = (int)round(max(0.0, $p['grace']) * 3600); $expected = (int)round(max(0.0, $p['gunluk_saat']) * 3600);
    $baseUsed = 0; $lateTop = 0; $missTop = 0; $rows = [];
    $S = ['qazanilan' => 0.0, 'gecikme_sec' => 0, 'gecikme_pul' => 0.0, 'gelmeme_sec' => 0, 'gelmeme_pul' => 0.0, 'artiq_sec' => 0, 'artiq_pul' => 0.0, 'icaze_sec' => 0, 'icaze_pul' => 0.0, 'gelen' => 0, 'gelmeyen' => 0, 'gec_gun' => 0, 'base' => 0.0];
    for ($i = 1; $i <= $nDays; $i++) {
        $d = "$ym-" . sprintf('%02d', $i); $w = (int)date('w', strtotime($d));
        $ayDay = $p['aktiv'] === 0 ? 0.0 : mz_eff_salary($d, $p['ayliq'], $ch);
        $gun = ($ayDay > 0 && $ish > 0) ? $ayDay / $ish : 0.0; $saat = ($gun > 0 && $p['gunluk_saat'] > 0) ? $gun / $p['gunluk_saat'] : 0.0;
        $future = $d > $today; $before = $p['ise'] !== '' && $d < $p['ise']; $after = $p['cixis_tarixi'] !== '' && $d > $p['cixis_tarixi'];
        $isHol = isset($cal['hol'][$d]); $nonWork = $isHol || ($w === 0 && !(isset($cal['ov'][$d]) && $cal['ov'][$d]['v'] === 1));
        $g = mz_day_punch($punch, $d, $p['baslama'], $p['bitme']);
        $hasIn = $g['has_in']; $hasOut = $g['has_out']; $hasAny = $g['has_any']; $wsec = (int)$g['worked_sec']; $ilk = $g['ilk']; $son = $g['son']; $auto = false; $src = 'zk';
        if (!$future && !$before && !$after && isset($man[$d])) {
            $mg = trim((string)($man[$d]['giris'] ?? '')); $mc = trim((string)($man[$d]['cixis'] ?? ''));
            if ($mg !== '' || $mc !== '') { $src = 'manual'; $hasIn = $mg !== ''; $hasOut = $mc !== ''; $hasAny = true; $ilk = $hasIn ? "$d " . substr($mg, 0, 5) . ':00' : null; $son = $hasOut ? "$d " . substr($mc, 0, 5) . ':00' : null; $wsec = 0;
                if ($hasIn && $hasOut) { $sa = max(strtotime($ilk), strtotime("$d {$p['baslama']}")); $sb = min(strtotime($son), strtotime("$d {$p['bitme']}")); $wsec = $sb > $sa ? $sb - $sa : 0; } }
        }
        $ns = strtotime("$d {$p['baslama']}"); $ne = strtotime("$d {$p['bitme']}"); $accEnd = $ne + 10 * 3600; $son_calc = null;
        if ($hasIn && $ilk && strtotime($ilk) < $ns - 3600) { $hasIn = false; $ilk = null; }
        if ($hasOut && $son) $son_calc = strtotime($son) > $accEnd ? date('Y-m-d H:i:s', $accEnd) : $son;
        if (!$hasOut) $son_calc = null; if (!$hasIn) $ilk = null;
        if (!$hasIn || !$hasOut) $wsec = 0;
        if ($p['zk'] === 0 && $p['gec_apply'] === 0 && !$nonWork && !$future && !$before && !$after && !$hasAny) { $auto = true; $wsec = $expected; $ilk = "$d 08:00:00"; $son_calc = "$d 17:30:00"; }
        $ic = isset($icz[$d]) ? max(0.0, min(24.0, (float)$icz[$d]['saat'])) : 0.0; $icSec = (int)round($ic * 3600);
        $hasZk = $hasIn && $hasOut;
        if ($future || $before || $after) $canCalc = false; elseif ($nonWork) $canCalc = $hasZk; else $canCalc = $p['zk'] === 0 ? (!$hasAny ? true : $hasZk) : $hasZk;
        $unfinished = $hasIn && !$hasOut; $final = !$future && !$before && !$after && !$unfinished && (!$nonWork || $hasZk);
        if ($future || $before || $after) $status = $after ? 'İşdən çıxıb' : '—'; elseif ($isHol) $status = !$hasIn ? 'Bayram' : (!$hasOut ? 'Bayram işi (çıxış yoxdur)' : 'Bayram işi'); elseif ($nonWork) $status = !$hasIn ? 'Bazar' : (!$hasOut ? 'Bazar işi (çıxış yoxdur)' : 'Bazar işi');
        elseif ($hasIn && !$hasOut) $status = 'Gəlib (çıxış yoxdur)'; elseif (!$hasIn && $p['zk'] === 0) $status = 'İş günü (avto)'; elseif ($hasZk) $status = 'İş günü'; else $status = 'Gəlməyib';
        $base = 0.0; $miss = 0; $gecRaw = 0; $gecPen = 0; $missPen = 0; $gecPul = 0.0; $gelPul = 0.0; $artSec = 0; $artPul = 0.0; $icPul = 0.0;
        if ($final && !$nonWork && $canCalc) {
            $payable = $expected;
            if (!$auto) { $eff = $expected > 0 ? min($wsec + $icSec, $expected) : $wsec + $icSec; $m = $expected > 0 ? max(0, $expected - $eff) : 0; $free = 0;
                if ($hasAny && $m > 0 && $graceSec > 0) { $free = min($m, max(0, $graceSec - $baseUsed)); $baseUsed += $m; }
                $payable = max(0, $expected - max(0, $m - $free)); }
            $base = $payable / 3600.0 * $saat;
        }
        if ($final) {
            if (!$nonWork) {
                if ($canCalc) $icPul = (min($expected > 0 ? $expected : 86400, $icSec) / 3600.0) * $saat;
                if ($expected > 0) { $eff = $auto ? $expected : min($expected, max(0, $wsec + $icSec)); $miss = max(0, $expected - $eff); }
            }
            if ($nonWork) { $artSec = (int)$wsec; $h = $artSec / 3600.0; $artPul = $h * $saat * ($h >= $p['e_limit'] ? $p['e_emsal'] : 1.0); }
            else {
                if ($p['gec_apply'] === 1 && $hasIn && $hasOut && $ilk) { $it = max(strtotime($ilk), $ns); if ($it > $ns) $gecRaw = $it - $ns; }
                $todayRaw = $gecRaw + $miss;
                if ($todayRaw > 0) {
                    $before2 = $lateTop; $lateTop += $todayRaw; $freeToday = $before2 < $graceSec ? min($todayRaw, $graceSec - $before2) : 0; $freeLate = min($gecRaw, $freeToday); $gecPen = $gecRaw - $freeLate;
                    if ($miss > 0) { $bm = $missTop; $missTop += $miss; $freeMiss = $bm < $graceSec ? min($miss, $graceSec - $bm) : 0; $missPen = max(0, $miss - $freeMiss); }
                    $gecPul = round($gecPen / 3600.0 * $saat, 3); $gelPul = $missPen > 0 ? round($missPen / 3600.0 * 0.5, 3) : 0.0;
                }
                if ($hasIn && $hasOut && $son_calc) { $sc = strtotime($son_calc); if ($sc && $sc > $ne + 3600) { $artSec = $sc - $ne; $h = $artSec / 3600.0; $artPul = $h * $saat * ($h >= $p['e_limit'] ? $p['e_emsal'] : 1.0); } }
            }
        }
        $net = $final ? round($base - $gelPul + $artPul - $icPul, 2) : null; $dayPay = 0.0; foreach ($pay[$d] ?? [] as $x) $dayPay += (float)$x['mebleg'];
        if ($final) { $S['qazanilan'] += (float)$net; $S['gecikme_sec'] += $gecRaw; $S['gecikme_pul'] += $gecPul; $S['gelmeme_sec'] += $miss; $S['gelmeme_pul'] += $gelPul; $S['artiq_sec'] += $artSec; $S['artiq_pul'] += $artPul; $S['icaze_sec'] += ($canCalc && !$nonWork ? min($expected > 0 ? $expected : 86400, $icSec) : 0); $S['icaze_pul'] += $icPul; $S['base'] += $base;
            if (!$nonWork) { if ($hasZk || $auto) $S['gelen']++; else $S['gelmeyen']++; if ($gecRaw > 0) $S['gec_gun']++; } }
        $rows[] = ['d' => $d, 'w' => $w, 'status' => $status, 'ilk' => $ilk ? substr($ilk, 11, 5) : '', 'son' => $son_calc ? substr($son_calc, 11, 5) : '', 'src' => $src, 'nonwork' => $nonWork, 'hol' => $isHol, 'holq' => $cal['hol'][$d] ?? '', 'future' => $future, 'inactive' => $before || $after,
            'base' => round($base, 2), 'gec_sec' => $gecRaw, 'gec_pul' => $gecPul, 'miss_sec' => $miss, 'gel_pul' => $gelPul, 'art_sec' => $artSec, 'art_pul' => round($artPul, 2), 'ic' => $ic, 'ic_pul' => round($icPul, 2), 'icq' => (string)($icz[$d]['qeyd'] ?? ''), 'net' => $net, 'pay' => $dayPay, 'pays' => $pay[$d] ?? [], 'final' => $final, 'unfinished' => $unfinished, 'worked' => $wsec, 'ovq' => $cal['ov'][$d]['q'] ?? '', 'ovv' => $cal['ov'][$d]['v'] ?? null];
    }
    $S['ish_gunu'] = $ish; $S['ayliq'] = $p['aktiv'] === 0 ? 0.0 : mz_eff_salary($b, $p['ayliq'], $ch); $S['gunluk'] = $ish > 0 ? $S['ayliq'] / $ish : 0.0; $S['saatliq'] = ($S['gunluk'] > 0 && $p['gunluk_saat'] > 0) ? $S['gunluk'] / $p['gunluk_saat'] : 0.0;
    $S['acilis'] = $open; $S['odenilen'] = $paySum; $S['qaliq'] = $open + $S['qazanilan'] - $paySum; $S['changes'] = $ch;
    foreach (['qazanilan', 'gecikme_pul', 'gelmeme_pul', 'artiq_pul', 'icaze_pul', 'base'] as $k) $S[$k] = round((float)$S[$k], 2);
    return ['p' => $p, 's' => $S, 'days' => $rows];
}

/** Maaşı təyin olunmuş və ya ay ərzində giriş-çıxışı olan işçilər (id => [login, rol]). */
function mz_workers(mysqli $c, string $ym): array {
    mz_ensure($c); $a = $ym . '-01'; $b = date('Y-m-t', strtotime($a)); $o = [];
    foreach (d_rows($c, "SELECT u.id, u.login, u.rol FROM users u WHERE u.id IN (SELECT user_id FROM isci_maas) OR u.id IN (SELECT user_id FROM isci_giris_cixis WHERE giris_vaxti >= '$a 00:00:00' AND giris_vaxti <= '$b 23:59:59') ORDER BY u.login") as $r) $o[(int)$r['id']] = $r;
    return $o;
}
