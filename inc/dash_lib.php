<?php
/**
 * inc/dash_lib.php - dashboard köməkçiləri.
 * Hər sorğu təhlükəsizdir: bazada cədvəl/sütun yoxdursa həmin blok sadəcə boş qalır, səhifə çökmür.
 */

function d_table(mysqli $c, string $t): bool {
    static $m = [];
    if (!isset($m[$t])) {
        $e = $c->real_escape_string($t);
        $q = $c->query("SHOW TABLES LIKE '$e'");
        $m[$t] = (bool)($q && $q->num_rows > 0);
    }
    return $m[$t];
}

function d_col(mysqli $c, string $t, string $col): bool {
    static $m = [];
    $k = $t . '.' . $col;
    if (!isset($m[$k])) {
        if (!d_table($c, $t)) { $m[$k] = false; }
        else {
            $e = $c->real_escape_string($col);
            $q = $c->query("SHOW COLUMNS FROM `$t` LIKE '$e'");
            $m[$k] = (bool)($q && $q->num_rows > 0);
        }
    }
    return $m[$k];
}

/** Namizəd sütunlardan cədvəldə olan ilkini qaytarır, yoxdursa ''. */
function d_pick(mysqli $c, string $t, array $cands): string {
    foreach ($cands as $x) if (d_col($c, $t, $x)) return $x;
    return '';
}

function d_rows(mysqli $c, string $sql): array {
    $q = $c->query($sql);
    if (!$q) return [];
    $out = [];
    while ($r = $q->fetch_assoc()) $out[] = $r;
    return $out;
}

function d_one(mysqli $c, string $sql): array {
    $r = d_rows($c, $sql);
    return $r[0] ?? [];
}

/** İki sütunlu nəticəni [açar => dəyər] edir. */
function d_map(mysqli $c, string $sql): array {
    $out = [];
    foreach (d_rows($c, $sql) as $r) {
        $v = array_values($r);
        $out[(string)$v[0]] = (float)($v[1] ?? 0);
    }
    return $out;
}

function d_money(float $n): string {
    return number_format($n, 2, ',', ' ') . ' ₼';
}

function d_int(float $n): string {
    return number_format($n, 0, ',', ' ');
}

/** Dövr seçimi. Qaytarır: [from, to, label, key] */
function d_range(string $r, string $f = '', string $t = ''): array {
    $today = new DateTimeImmutable('today');
    $isDate = fn($s) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && strtotime($s) !== false;
    switch ($r) {
        case 'today':     return [$today->format('Y-m-d'), $today->format('Y-m-d'), 'Bu gün', 'today'];
        case '7d':        return [$today->modify('-6 days')->format('Y-m-d'), $today->format('Y-m-d'), 'Son 7 gün', '7d'];
        case 'lastmonth':
            $a = $today->modify('first day of last month');
            $b = $today->modify('last day of last month');
            return [$a->format('Y-m-d'), $b->format('Y-m-d'), 'Keçən ay', 'lastmonth'];
        case '90d':       return [$today->modify('-89 days')->format('Y-m-d'), $today->format('Y-m-d'), 'Son 90 gün', '90d'];
        case 'year':      return [$today->format('Y-01-01'), $today->format('Y-m-d'), 'Bu il', 'year'];
        case 'custom':
            if ($isDate($f) && $isDate($t)) {
                if ($f > $t) { [$f, $t] = [$t, $f]; }
                return [$f, $t, $f . ' – ' . $t, 'custom'];
            }
            // keç
        default:
            return [$today->format('Y-m-01'), $today->format('Y-m-d'), 'Bu ay', 'month'];
    }
}

/** Əvvəlki eyni uzunluqlu dövr. */
function d_prev(string $from, string $to): array {
    $a = new DateTimeImmutable($from);
    $b = new DateTimeImmutable($to);
    $days = (int)$a->diff($b)->days + 1;
    $pt = $a->modify('-1 day');
    $pf = $pt->modify('-' . ($days - 1) . ' days');
    return [$pf->format('Y-m-d'), $pt->format('Y-m-d')];
}

/** Qrafik üçün zaman səbətləri: [fmtSql, keys[], labels[]] */
function d_buckets(string $from, string $to): array {
    $a = new DateTimeImmutable($from);
    $b = new DateTimeImmutable($to);
    $days = (int)$a->diff($b)->days + 1;
    $keys = []; $labels = [];
    if ($days <= 62) {
        for ($d = $a; $d <= $b; $d = $d->modify('+1 day')) {
            $keys[] = $d->format('Y-m-d');
            $labels[] = $d->format('d.m');
        }
        return ['%Y-%m-%d', $keys, $labels];
    }
    for ($d = $a->modify('first day of this month'); $d <= $b; $d = $d->modify('first day of next month')) {
        $keys[] = $d->format('Y-m');
        $labels[] = $d->format('m.Y');
    }
    return ['%Y-%m', $keys, $labels];
}

function d_fill(array $keys, array $map): array {
    $o = [];
    foreach ($keys as $k) $o[] = round($map[$k] ?? 0, 2);
    return $o;
}

/** Dəyişmə faizi mətni və sinfi. $badUp=true: artım pis sayılır (xərc). */
function d_delta(float $cur, float $prev, bool $badUp = false): array {
    if ($prev == 0.0 && $cur == 0.0) return ['dəyişmə yoxdur', ''];
    if ($prev == 0.0) return ['əvvəlki dövrdə 0', ''];
    $p = ($cur - $prev) / abs($prev) * 100;
    $txt = ($p >= 0 ? '▲ +' : '▼ ') . number_format($p, 1, ',', '') . '% əvvəlki dövrə görə';
    if (abs($p) < 0.05) return ['dəyişmə yoxdur', ''];
    $up = $p > 0;
    $good = $badUp ? !$up : $up;
    return [$txt, $good ? 'good' : 'bad'];
}

/** Hansı cədvəl/sütunlar mövcuddur - bir dəfə təyin edilir. */
function d_cfg(mysqli $c): array {
    $cfg = ['missing' => []];

    // Sifarişlər
    $cfg['ord'] = d_col($c, 'sifarisler', 'tarix');
    $cfg['ordDel'] = d_col($c, 'sifarisler', 'deleted_at') ? ' AND s.deleted_at IS NULL' : '';
    // Sifariş məbləği = qiymet × miqdar (köhnə hesabatlarla eyni). "satis" sütunu avansdır.
    $cfg['amt'] = d_col($c, 'sifarisler', 'qiymet')
        ? "(CAST(REPLACE(REPLACE(s.qiymet,' ',''),',','.') AS DECIMAL(14,2))"
          . (d_col($c, 'sifarisler', 'miqdar') ? " * GREATEST(COALESCE(s.miqdar,1),1)" : '') . ")" : '0';
    $cfg['adv'] = d_col($c, 'sifarisler', 'satis') ? "COALESCE(s.satis,0)" : '0';
    $cfg['status'] = d_col($c, 'sifarisler', 'status_slug');
    if (!$cfg['ord']) $cfg['missing'][] = 'sifarisler';

    // Ödənişlər
    $cfg['payDt']  = d_pick($c, 'satis_odenisleri', ['pay_dt', 'tarix', 'created_at']);
    $cfg['payAmt'] = d_pick($c, 'satis_odenisleri', ['mebleg', 'amount']);
    $cfg['pay']    = ($cfg['payDt'] !== '' && $cfg['payAmt'] !== '');
    $cfg['payDel'] = d_col($c, 'satis_odenisleri', 'deleted_at') ? ' AND deleted_at IS NULL' : '';
    if (!$cfg['pay']) $cfg['missing'][] = 'satis_odenisleri';

    // Xərclər
    $cfg['xerc'] = d_col($c, 'gunluk_xercler', 'tarix') && d_col($c, 'gunluk_xercler', 'mebleg');
    $cfg['xTip'] = d_col($c, 'gunluk_xercler', 'xerc_tip');
    if (!$cfg['xerc']) $cfg['missing'][] = 'gunluk_xercler';

    // Manual satış
    $cfg['man'] = d_col($c, 'satis_manual', 'tarix') && d_col($c, 'satis_manual', 'mebleg');
    $cfg['manDel'] = d_col($c, 'satis_manual', 'deleted_at') ? ' AND deleted_at IS NULL' : '';
    $cfg['manVal'] = d_col($c, 'satis_manual', 'valyuta') ? " AND (valyuta IS NULL OR valyuta='' OR valyuta='AZN')" : '';

    // İşçi ödənişləri / davamiyyət / anbar
    $cfg['isciOd'] = d_col($c, 'isci_odenisleri', 'tarix') && d_col($c, 'isci_odenisleri', 'mebleg');
    $cfg['att'] = d_col($c, 'isci_giris_cixis', 'giris_vaxti') && d_col($c, 'isci_giris_cixis', 'user_id');
    $cfg['attOut'] = d_col($c, 'isci_giris_cixis', 'cixis_vaxti');
    $cfg['stock'] = d_pick($c, 'product_stock', ['say', 'stok']);
    return $cfg;
}

function d_sum_orders(mysqli $c, array $cfg, string $f, string $t): array {
    if (!$cfg['ord']) return [0.0, 0.0];
    $r = d_one($c, "SELECT COUNT(*) AS c, COALESCE(SUM({$cfg['amt']}),0) AS a
                    FROM sifarisler s WHERE DATE(s.tarix) BETWEEN '$f' AND '$t'{$cfg['ordDel']}");
    return [(float)($r['c'] ?? 0), (float)($r['a'] ?? 0)];
}

function d_sum_income(mysqli $c, array $cfg, string $f, string $t): float {
    $sum = 0.0;
    if ($cfg['pay']) {
        $dt = $cfg['payDt']; $am = $cfg['payAmt'];
        $r = d_one($c, "SELECT COALESCE(SUM(CAST(`$am` AS DECIMAL(14,2))),0) AS v
                        FROM satis_odenisleri WHERE DATE(`$dt`) BETWEEN '$f' AND '$t'{$cfg['payDel']}");
        $sum += (float)($r['v'] ?? 0);
    }
    // sifariş yaradılarkən alınan avans (sifarisler.satis) - sifariş tarixi ilə
    if ($cfg['ord'] && $cfg['adv'] !== '0') {
        $r = d_one($c, "SELECT COALESCE(SUM({$cfg['adv']}),0) AS v FROM sifarisler s
                        WHERE DATE(s.tarix) BETWEEN '$f' AND '$t'{$cfg['ordDel']}");
        $sum += (float)($r['v'] ?? 0);
    }
    return $sum;
}

function d_sum_expense(mysqli $c, array $cfg, string $f, string $t): float {
    if (!$cfg['xerc']) return 0.0;
    $r = d_one($c, "SELECT COALESCE(SUM(CAST(mebleg AS DECIMAL(14,2))),0) AS v
                    FROM gunluk_xercler WHERE DATE(tarix) BETWEEN '$f' AND '$t'");
    return (float)($r['v'] ?? 0);
}

function d_sum_manual(mysqli $c, array $cfg, string $f, string $t): float {
    if (!$cfg['man']) return 0.0;
    $r = d_one($c, "SELECT COALESCE(SUM(CAST(mebleg AS DECIMAL(14,2))),0) AS v
                    FROM satis_manual WHERE DATE(tarix) BETWEEN '$f' AND '$t'{$cfg['manDel']}{$cfg['manVal']}");
    return (float)($r['v'] ?? 0);
}

function d_sum_payroll(mysqli $c, array $cfg, string $f, string $t): float {
    if (!$cfg['isciOd']) return 0.0;
    $r = d_one($c, "SELECT COALESCE(SUM(CAST(mebleg AS DECIMAL(14,2))),0) AS v
                    FROM isci_odenisleri WHERE DATE(tarix) BETWEEN '$f' AND '$t'");
    return (float)($r['v'] ?? 0);
}

/** Verilmiş mətn rəngi üçün oxunaqlı yazı rəngi. */
function d_contrast(string $hex): string {
    if (!preg_match('/^#[0-9a-fA-F]{6}$/', $hex)) return '#191919';
    $l = 0.299 * hexdec(substr($hex, 1, 2)) + 0.587 * hexdec(substr($hex, 3, 2)) + 0.114 * hexdec(substr($hex, 5, 2));
    return $l > 160 ? '#111827' : '#ffffff';
}
