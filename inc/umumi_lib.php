<?php
declare(strict_types=1);
/**
 * inc/umumi_lib.php - Ümumi gündəlik hesabat (köhnə umumi_hesabat.php-nin qaydaları, yeni kitabxanalarla).
 * Daxil olan pul (kassa) təsnifatı:
 *   - sifariş (satış) günü: ödəniş satışı tam bağlayırsa «Satış ödənişi», bağlamırsa «Avans»
 *   - çatdırılma günü: «Satış ödənişi»
 *   - digər günlər: «Borc ödənişi»
 * Günün yekunu = kassa daxil olan - plan maaş - digər xərclər; Ümumi yekun = ay boyu yığılan.
 */
require_once __DIR__ . '/satis_lib.php';
require_once __DIR__ . '/xerc_lib.php';
require_once __DIR__ . '/maas_lib.php';

function um_report(mysqli $c, string $ym): array {
    sat_ensure($c); xr_ensure($c); mz_ensure($c);
    if (!preg_match('/^\d{4}-\d{2}$/', $ym)) $ym = date('Y-m');
    $a = $ym . '-01'; $b = date('Y-m-t', strtotime($a)); $today = date('Y-m-d'); $end = min($b, $today); $days = [];
    for ($t = strtotime($a); $t <= strtotime($b); $t += 86400) { $d = date('Y-m-d', $t); $days[$d] = ['d' => $d, 'future' => $d > $today, 'sat' => 0.0, 'satN' => 0, 'avans' => 0.0, 'satis_od' => 0.0, 'borc_od' => 0.0, 'yigim' => 0, 'catd' => 0, 'plan' => 0.0, 'fakt' => 0.0, 'xerc' => 0.0, 'gun' => 0.0, 'cem' => 0.0]; }
    $S = st_sources($c); $pc = st_pc($c);

    /* 1) satış yazılan */
    foreach ($S as $type => $s) foreach (d_rows($c, "SELECT {$s['dt']} dt, COUNT(*) n, COALESCE(SUM({$s['total']}),0) t FROM {$s['from']} WHERE {$s['dt']} BETWEEN '$a' AND '$b'{$s['del']} GROUP BY {$s['dt']}") as $r)
        if (isset($days[$r['dt']])) { $days[$r['dt']]['sat'] += (float)$r['t']; $days[$r['dt']]['satN'] += (int)$r['n']; }

    /* 2) çatdırılma günü (sifariş üzrə son mərhələ) və yığım */
    $deliv = [];
    foreach (d_rows($c, "SELECT sifaris_id, DATE(MAX(bitme)) d FROM sifaris_tapshiriq WHERE son=1 AND status='bitdi' AND bitme IS NOT NULL GROUP BY sifaris_id") as $r) $deliv[(int)$r['sifaris_id']] = (string)$r['d'];
    foreach ($deliv as $d) if (isset($days[$d])) $days[$d]['catd']++;
    foreach (d_rows($c, "SELECT DATE(bitme) d, COUNT(DISTINCT sifaris_id) n FROM sifaris_tapshiriq WHERE status='bitdi' AND son<>1 AND nov LIKE '%yigim%' AND bitme BETWEEN '$a 00:00:00' AND '$b 23:59:59' GROUP BY DATE(bitme)") as $r) if (isset($days[$r['d']])) $days[$r['d']]['yigim'] = (int)$r['n'];

    /* 3) kassa: ödənişlər + sifariş avansları, təsnif edilir */
    $led = st_ledger($c, $a, $b);
    $info = []; foreach ($led as $x) $info[$x['type']][$x['sid']] = true;
    $sale = [];
    foreach ($info as $type => $ids) if (isset($S[$type]) && $ids) { $s = $S[$type]; $in = implode(',', array_map('intval', array_keys($ids)));
        foreach (d_rows($c, "SELECT s.id, {$s['dt']} dt, {$s['total']} total, {$s['adv']} adv FROM {$s['from']} WHERE s.id IN ($in)") as $r) $sale[$type][(int)$r['id']] = ['dt' => (string)$r['dt'], 'total' => (float)$r['total'], 'adv' => (float)$r['adv']]; }
    $pays = []; $allIds = [0]; foreach ($info as $ids) foreach (array_keys($ids) as $k) $allIds[] = (int)$k;
    if ($pc['ok']) foreach (d_rows($c, "SELECT satis_type t, satis_id i, `{$pc['dt']}` dt, CAST(`{$pc['am']}` AS DECIMAL(14,2)) am FROM satis_odenisleri WHERE satis_id IN (" . implode(',', array_unique($allIds)) . "){$pc['del']}") as $r) $pays[$r['t']][(int)$r['i']][] = [substr((string)$r['dt'], 0, 10), (float)$r['am']];
    foreach ($led as $x) {
        $d = substr($x['dt'], 0, 10); if (!isset($days[$d])) continue; $inf = $sale[$x['type']][$x['sid']] ?? null; $am = (float)$x['am'];
        if (!$inf) { $days[$d]['borc_od'] += $am; continue; }
        $sd = $inf['dt']; $dd = $x['type'] === 'sifaris' ? ($deliv[$x['sid']] ?? '') : '';
        if ($d === $sd) { $paid = $inf['adv']; foreach ($pays[$x['type']][$x['sid']] ?? [] as [$pd, $pa]) if ($pd <= $sd) $paid += $pa; $k = ($inf['total'] > 0 && $paid + 0.005 >= $inf['total']) ? 'satis_od' : 'avans'; }
        elseif ($dd !== '' && $d === $dd) $k = 'satis_od';
        else $k = 'borc_od';
        $days[$d][$k] += $am;
    }

    /* 4) plan maaş (hesablanmış qazanc), faktiki ödənən maaş, digər xərclər */
    $cal = mz_calendar($c, $ym);
    foreach (mz_workers($c, $ym) as $id => $w) { try { foreach (mz_calc($c, (int)$id, $ym, $cal)['days'] as $r) if (isset($days[$r['d']]) && !$r['future'] && empty($r['inactive'])) $days[$r['d']]['plan'] += max(0.0, (float)$r['net']); } catch (Throwable $e) { error_log('umumi plan: ' . $e->getMessage()); } }
    foreach (d_rows($c, "SELECT DATE(tarix) d, COALESCE(SUM(mebleg),0) s FROM isci_odenisleri WHERE tarix BETWEEN '$a 00:00:00' AND '$b 23:59:59' GROUP BY DATE(tarix)") as $r) if (isset($days[$r['d']])) $days[$r['d']]['fakt'] = (float)$r['s'];
    foreach (xr_rows($c, $a, $b) as $r) if (isset($days[$r['tarix']])) $days[$r['tarix']]['xerc'] += $r['is_nisye'] ? $r['odenen'] : $r['mebleg'];

    /* 5) yekunlar */
    $run = 0.0; $T = ['sat' => 0.0, 'satN' => 0, 'avans' => 0.0, 'satis_od' => 0.0, 'borc_od' => 0.0, 'yigim' => 0, 'catd' => 0, 'plan' => 0.0, 'fakt' => 0.0, 'xerc' => 0.0];
    foreach ($days as $d => &$r) {
        $r['kassa'] = $r['avans'] + $r['satis_od'] + $r['borc_od'];
        if (!$r['future']) { $r['gun'] = $r['kassa'] - $r['plan'] - $r['xerc']; $run += $r['gun']; }
        $r['cem'] = $run;
        foreach ($T as $k => $_) $T[$k] += $r[$k];
    }
    unset($r);
    $T['kassa'] = $T['avans'] + $T['satis_od'] + $T['borc_od']; $T['gun'] = $T['kassa'] - $T['plan'] - $T['xerc'];

    /* 6) qalıq borc (ay sonuna / bu günə qədər, bütün tarixçə) */
    $tot = 0.0; $adv = 0.0;
    foreach ($S as $s) { $r = d_one($c, "SELECT COALESCE(SUM({$s['total']}),0) t, COALESCE(SUM({$s['adv']}),0) a FROM {$s['from']} WHERE {$s['dt']} <= '$end'{$s['del']}"); $tot += (float)($r['t'] ?? 0); $adv += (float)($r['a'] ?? 0); }
    $paid = 0.0; if ($pc['ok']) { $r = d_one($c, "SELECT COALESCE(SUM(CAST(`{$pc['am']}` AS DECIMAL(14,2))),0) s FROM satis_odenisleri WHERE `{$pc['dt']}` <= '$end 23:59:59'{$pc['del']}"); $paid = (float)($r['s'] ?? 0); }
    $T['borc'] = max(0.0, $tot - $adv - $paid);
    return ['ym' => $ym, 'days' => $days, 'T' => $T, 'end' => $end];
}
