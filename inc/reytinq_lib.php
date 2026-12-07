<?php
declare(strict_types=1);
/**
 * inc/reytinq_lib.php - Ustaların aylıq reytinqi və mükafatı.
 * Bal = 40% İŞ (bitirdiyi tapşırıq, köməkçi yarım say) + 30% MƏSULİYYƏT (gəlmə/gecikmə) + 30% SƏHVSİZLİK (təsdiqlənmiş səhvlər)
 *       + rəhbərin əl ilə verdiyi bal (±, ayda ən çox ±15).
 */
require_once __DIR__ . '/maas_lib.php';
require_once __DIR__ . '/tasks_lib.php';

function rt_ensure(mysqli $c): bool {
    static $d = null; if ($d !== null) return $d;
    $a = $c->query("CREATE TABLE IF NOT EXISTS usta_bal (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, ym CHAR(7) NOT NULL, bal INT NOT NULL, qeyd VARCHAR(200) NOT NULL DEFAULT '', created_by INT NOT NULL DEFAULT 0, created_at DATETIME NOT NULL, KEY(ym, user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $b = $c->query("CREATE TABLE IF NOT EXISTS usta_mukafat (id INT AUTO_INCREMENT PRIMARY KEY, ym CHAR(7) NOT NULL, nov VARCHAR(12) NOT NULL, user_id INT NOT NULL, mebleg DECIMAL(10,2) NOT NULL DEFAULT 0, qeyd VARCHAR(200) NOT NULL DEFAULT '', created_by INT NOT NULL DEFAULT 0, created_at DATETIME NOT NULL, UNIQUE KEY u (ym, nov)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    return $d = (bool)($a && $b);
}

const RT_NOV = ['usta' => 'Ayın ustası', 'is' => 'Ən çox işləyən', 'mes' => 'Ən məsuliyyətli', 'sehvsiz' => 'Ən səhvsiz'];

/** Ay üzrə bütün ustaların göstəriciləri və xalları. Qaytarır ['rows'=>[uid=>row], 'win'=>[nov=>uid]]. */
function rt_calc(mysqli $c, string $ym): array {
    rt_ensure($c); mz_ensure($c);
    if (!preg_match('/^\d{4}-\d{2}$/', $ym)) $ym = date('Y-m');
    $a = $ym . '-01 00:00:00'; $b = date('Y-m-t', strtotime($ym . '-01')) . ' 23:59:59';
    $users = tk_users($c); $cal = mz_calendar($c, $ym); $rows = [];
    foreach (mz_workers($c, $ym) as $id => $w) {
        if (in_array(strtolower((string)($w['rol'] ?? '')), ['admin', 'superadmin'], true)) continue;
        $rows[$id] = ['id' => $id, 'ad' => (string)($users[$id]['login'] ?? $w['login']), 'done' => 0, 'help' => 0, 'hours' => 0.0, 'err' => 0, 'errp' => 0, 'gelen' => 0, 'gelmeyen' => 0, 'gec' => 0, 'hasAtt' => false, 'man' => 0];
    }
    /* bitən tapşırıqlar */
    foreach (d_rows($c, "SELECT icraci, bitirdi_user, komek_ids, TIMESTAMPDIFF(MINUTE, baslama, bitme) AS dk FROM sifaris_tapshiriq WHERE status='bitdi' AND bitme BETWEEN '$a' AND '$b'") as $t) {
        $who = (int)($t['bitirdi_user'] ?: $t['icraci']);
        if ($who > 0 && isset($rows[$who])) { $rows[$who]['done']++; if ($t['dk'] !== null && (int)$t['dk'] > 0 && (int)$t['dk'] < 720) $rows[$who]['hours'] += (int)$t['dk'] / 60; }
        foreach (array_filter(array_map('intval', explode(',', (string)$t['komek_ids']))) as $k) if ($k !== $who && isset($rows[$k])) $rows[$k]['help']++;
    }
    /* təsdiqlənmiş səhvlər */
    foreach (d_rows($c, "SELECT sehv_user, ciddilik, COUNT(*) n FROM is_emri_problem WHERE sehv=1 AND sehv_user IS NOT NULL AND created_at BETWEEN '$a' AND '$b' GROUP BY sehv_user, ciddilik") as $e) {
        $u = (int)$e['sehv_user']; if (!isset($rows[$u])) continue;
        $rows[$u]['err'] += (int)$e['n']; $rows[$u]['errp'] += (int)$e['n'] * ([1 => 1, 2 => 2, 3 => 4][(int)$e['ciddilik']] ?? 1);
    }
    /* əl ilə verilən bal */
    foreach (d_rows($c, "SELECT user_id, SUM(bal) s FROM usta_bal WHERE ym='" . $c->real_escape_string($ym) . "' GROUP BY user_id") as $m) if (isset($rows[(int)$m['user_id']])) $rows[(int)$m['user_id']]['man'] = max(-15, min(15, (int)$m['s']));
    /* davamiyyət */
    foreach ($rows as $id => &$r) {
        try { $S = mz_calc($c, $id, $ym, $cal)['s']; $r['gelen'] = (int)$S['gelen']; $r['gelmeyen'] = (int)$S['gelmeyen']; $r['gec'] = (int)$S['gec_gun']; $r['hasAtt'] = $r['gelen'] > 0; } catch (Throwable $e) { error_log('rt_calc: ' . $e->getMessage()); }
        $r['eff'] = $r['done'] + 0.5 * $r['help'];
    }
    unset($r);
    $maxEff = 0.0; foreach ($rows as $r) $maxEff = max($maxEff, (float)$r['eff']);
    foreach ($rows as &$r) {
        $r['s_is'] = $maxEff > 0 ? round(100 * $r['eff'] / $maxEff, 1) : 0.0;
        $days = $r['gelen'] + $r['gelmeyen'];
        $r['s_mes'] = ($r['hasAtt'] && $days > 0) ? round(max(0, 100 - 100 * ($r['gelmeyen'] + 0.5 * $r['gec']) / $days), 1) : 70.0;
        $r['s_seh'] = $r['eff'] > 0 ? round(max(0, 100 * (1 - $r['errp'] / max(3.0, (float)$r['eff']))), 1) : 0.0;
        $r['total'] = round(0.4 * $r['s_is'] + 0.3 * $r['s_mes'] + 0.3 * $r['s_seh'] + $r['man'], 1);
    }
    unset($r);
    /* qalib: ən azı 3 iş (heç kimdə yoxdursa ən azı 1) */
    $min = 3; $mx = 0; foreach ($rows as $r) $mx = max($mx, $r['done']); if ($mx < 3) $min = 1;
    $el = array_filter($rows, fn($r) => $r['done'] >= $min);
    $best = function (string $key, array $tie) use ($el): int {
        $b = 0; $bv = null;
        foreach ($el as $id => $r) {
            $v = [$r[$key]]; foreach ($tie as $t) $v[] = $r[$t];
            if ($bv === null || $v > $bv) { $bv = $v; $b = (int)$id; }
        }
        return $b;
    };
    $win = ['usta' => $best('total', ['eff']), 'is' => $best('eff', ['s_seh']), 'mes' => $best('s_mes', ['eff']), 'sehvsiz' => $best('s_seh', ['eff'])];
    uasort($rows, fn($x, $y) => [$y['total'], $y['eff']] <=> [$x['total'], $x['eff']]);
    return ['rows' => $rows, 'win' => array_filter($win), 'min' => $min, 'ym' => $ym];
}
