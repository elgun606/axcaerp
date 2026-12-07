<?php
/**
 * satis_lib.php - Satışlar: sifarişlər + manual satışlar (+ köhnə "satislar" cədvəli) və ödənişlər.
 * Ödənişlər köhnə sistemdəki kimi satis_odenisleri(satis_type, satis_id, pay_dt, mebleg, method, qeyd) cədvəlindədir:
 *   avtomatik: sifarişin avansı (sifarisler.satis), sürücünün çatdırılmada yığdığı pul ("Sürücü: ..." qeydi);
 *   əl ilə: bu səhifədən və ya sifaris_bax.php-dən yazılan ödənişlər (mənfi məbləğ = düzəliş).
 */
require_once __DIR__ . '/dash_lib.php';

function st_f($v): float { return (float)str_replace([' ', ','], ['', '.'], trim((string)$v)); }
function st_n(float $n): string { return number_format($n, 2, '.', ' '); }

function sat_ensure(mysqli $c): void {
    static $done = false; if ($done) return; $done = true;
    $c->query("CREATE TABLE IF NOT EXISTS satis_manual (
        id INT AUTO_INCREMENT PRIMARY KEY, tarix DATE NOT NULL, saat TIME NULL, musteri_adi VARCHAR(190) DEFAULT NULL, telefon VARCHAR(50) DEFAULT NULL,
        unvan VARCHAR(255) DEFAULT NULL, tesvir VARCHAR(255) DEFAULT NULL, mebleg DECIMAL(12,2) NOT NULL DEFAULT 0, valyuta VARCHAR(10) NOT NULL DEFAULT 'AZN',
        status VARCHAR(20) NOT NULL DEFAULT 'acik', qeyd TEXT DEFAULT NULL, created_by INT DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NULL,
        deleted_at DATETIME NULL, INDEX (tarix), INDEX (status), INDEX (deleted_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS satis_odenisleri (
        id INT AUTO_INCREMENT PRIMARY KEY, satis_type VARCHAR(20) NOT NULL, satis_id INT NOT NULL, pay_dt DATETIME NOT NULL, mebleg DECIMAL(12,2) NOT NULL DEFAULT 0,
        method VARCHAR(50) DEFAULT NULL, qeyd VARCHAR(255) DEFAULT NULL, created_by INT DEFAULT NULL, created_at DATETIME NOT NULL,
        INDEX (satis_type, satis_id), INDEX (pay_dt)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS satis_icra_progress (
        id INT NOT NULL AUTO_INCREMENT, satis_type VARCHAR(20) NOT NULL, satis_id INT NOT NULL, hazir_mebleg DECIMAL(12,2) NOT NULL DEFAULT 0,
        isde_mebleg DECIMAL(12,2) NOT NULL DEFAULT 0, qeyd VARCHAR(255) NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NULL DEFAULT NULL,
        deleted_at DATETIME NULL DEFAULT NULL, PRIMARY KEY (id), UNIQUE KEY uq_stype_sid (satis_type, satis_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Ödəniş cədvəlinin real sütunları. */
function st_pc(mysqli $c): array {
    static $m = null; if ($m !== null) return $m;
    $ok = d_table($c, 'satis_odenisleri') && d_col($c, 'satis_odenisleri', 'satis_type') && d_col($c, 'satis_odenisleri', 'satis_id');
    $dt = $ok ? d_pick($c, 'satis_odenisleri', ['pay_dt', 'tarix', 'created_at']) : '';
    $am = $ok ? d_pick($c, 'satis_odenisleri', ['mebleg', 'amount']) : '';
    return $m = ['ok' => $ok && $dt !== '' && $am !== '', 'dt' => $dt, 'am' => $am,
        'del' => ($ok && d_col($c, 'satis_odenisleri', 'deleted_at')) ? ' AND deleted_at IS NULL' : '',
        'method' => $ok && d_col($c, 'satis_odenisleri', 'method'), 'qeyd' => $ok && d_col($c, 'satis_odenisleri', 'qeyd'),
        'by' => $ok && d_col($c, 'satis_odenisleri', 'created_by'), 'cat' => $ok && d_col($c, 'satis_odenisleri', 'created_at')];
}

function st_m(string $m): string { return mb_strtolower(trim($m), 'UTF-8') === 'nagd' ? 'Nağd' : trim($m); }

function st_types(): array { return ['sifaris' => 'Sifariş', 'manual' => 'Manual', 'auto' => 'Avto']; }

/** Satış mənbələri: hər biri üçün SQL parçaları. */
function st_sources(mysqli $c): array {
    $S = [];
    if (d_table($c, 'sifarisler')) {
        $has = fn(string $col) => d_col($c, 'sifarisler', $col);
        $join = (d_table($c, 'products') && $has('product_id')) ? ' LEFT JOIN products pr ON pr.id = s.product_id' : '';
        $mq = $has('miqdar') ? 'GREATEST(1, COALESCE(s.miqdar,1))' : '1';
        $S['sifaris'] = [
            'from' => 'sifarisler s' . $join, 'dt' => 'DATE(s.tarix)', 'total' => '(COALESCE(s.qiymet,0) * ' . $mq . ')',
            'adv' => $has('satis') ? 'COALESCE(s.satis,0)' : '0',
            'name' => $has('musteri_adi') ? 's.musteri_adi' : "''", 'phone' => $has('telefon') ? 's.telefon' : "''",
            'd1' => 'COALESCE(' . ($has('custom_product_name') ? "NULLIF(s.custom_product_name,'')," : '') . ($join ? "NULLIF(pr.ad,'')," : '') . "'')",
            'd2' => $has('aciqlama') ? 's.aciqlama' : "''", 'code' => $has('sifaris_id') ? 's.sifaris_id' : "''",
            'del' => $has('deleted_at') ? ' AND s.deleted_at IS NULL' : '', 'st' => "''", 'cur' => "'AZN'",
        ];
    }
    if (d_table($c, 'satis_manual')) {
        $S['manual'] = ['from' => 'satis_manual s', 'dt' => 'DATE(COALESCE(s.tarix, s.created_at))', 'total' => 'COALESCE(s.mebleg,0)', 'adv' => '0',
            'name' => 's.musteri_adi', 'phone' => 's.telefon', 'd1' => 's.tesvir', 'd2' => "''", 'code' => "''",
            'del' => d_col($c, 'satis_manual', 'deleted_at') ? ' AND s.deleted_at IS NULL' : '', 'st' => 's.status', 'cur' => 's.valyuta'];
    }
    if (d_table($c, 'satislar')) {
        $dc = d_pick($c, 'satislar', ['created_at', 'tarix', 'date', 'dt']); $tc = d_pick($c, 'satislar', ['mebleg', 'total', 'yekun', 'umumi_mebleg']);
        $nc = d_pick($c, 'satislar', ['musteri_adi', 'musteri', 'client_name', 'ad_soyad']); $pc = d_pick($c, 'satislar', ['telefon', 'tel', 'phone', 'mobil']);
        $xc = d_pick($c, 'satislar', ['aciqlama', 'aciklama', 'tesvir', 'qeyd', 'note']);
        if ($dc !== '' && $tc !== '') $S['auto'] = ['from' => 'satislar s', 'dt' => "DATE(s.`$dc`)", 'total' => "COALESCE(s.`$tc`,0)", 'adv' => '0',
            'name' => $nc ? "s.`$nc`" : "''", 'phone' => $pc ? "s.`$pc`" : "''", 'd1' => $xc ? "s.`$xc`" : "''", 'd2' => "''", 'code' => "''",
            'del' => d_col($c, 'satislar', 'deleted_at') ? ' AND s.deleted_at IS NULL' : '', 'st' => "''", 'cur' => "'AZN'"];
    }
    return $S;
}

/** Ödənişlərin satış üzrə cəmi: [type][id] => [n, b (from-dan əvvəl), p (dövrdə)]. */
function st_agg(mysqli $c, string $from, string $to): array {
    $pc = st_pc($c); $out = [];
    if (!$pc['ok']) return $out;
    $dt = "`{$pc['dt']}`"; $am = "CAST(`{$pc['am']}` AS DECIMAL(14,2))";
    foreach (d_rows($c, "SELECT satis_type t, satis_id i, COUNT(*) n,
            COALESCE(SUM(CASE WHEN $dt < '$from 00:00:00' THEN $am ELSE 0 END),0) b,
            COALESCE(SUM(CASE WHEN $dt >= '$from 00:00:00' THEN $am ELSE 0 END),0) p
        FROM satis_odenisleri WHERE $dt <= '$to 23:59:59'{$pc['del']} GROUP BY satis_type, satis_id") as $r)
        $out[(string)$r['t']][(int)$r['i']] = ['n' => (int)$r['n'], 'b' => (float)$r['b'], 'p' => (float)$r['p']];
    return $out;
}

function st_phone4(string $phone, int $id): string {
    $d = preg_replace('/\D+/', '', $phone);
    return $d !== '' ? substr($d, -4) : str_pad((string)($id % 10000), 4, '0', STR_PAD_LEFT);
}

/**
 * Satış sətirləri. $o: from, to (Y-m-d), q, type, all (avanssız sifarişlər də), carry (keçmiş borclar).
 * Hər sətir: type,id,dt,name,phone,id4,desc,total,adv,paid(dövrdə),bal,carry,orig_total,orig_dt,status,cur,code
 */
function st_rows(mysqli $c, array $o): array {
    $S = st_sources($c); $from = $o['from']; $to = $o['to']; $agg = st_agg($c, $from, $to); $pc = st_pc($c);
    $rows = []; $qL = mb_strtolower(trim((string)($o['q'] ?? '')), 'UTF-8'); $qD = preg_replace('/\D+/', '', (string)($o['q'] ?? ''));
    foreach ($S as $type => $s) {
        if (($o['type'] ?? '') !== '' && $o['type'] !== $type) continue;
        $sel = "s.id AS id, {$s['dt']} AS dt, {$s['total']} AS total, {$s['adv']} AS adv, {$s['name']} AS nm, {$s['phone']} AS ph, {$s['d1']} AS d1, {$s['d2']} AS d2, {$s['code']} AS code, {$s['st']} AS st, {$s['cur']} AS cur";
        $cur = d_rows($c, "SELECT $sel FROM {$s['from']} WHERE {$s['dt']} BETWEEN '$from' AND '$to'{$s['del']} ORDER BY s.id DESC LIMIT 700");
        $make = function (array $r, bool $carry) use ($type, $agg) {
            $id = (int)$r['id']; $a = $agg[$type][$id] ?? ['n' => 0, 'b' => 0.0, 'p' => 0.0];
            $total = (float)$r['total']; $adv = (float)$r['adv']; $d = trim((string)$r['d1']); $d2 = trim((string)$r['d2']);
            $desc = $d !== '' ? $d : $d2; if ($d !== '' && $d2 !== '' && mb_strlen($d2) < 120) $desc .= ' — ' . $d2;
            if ($carry) { $open = $total - $adv - $a['b']; $tot = $open; $ad = 0.0; $bal = $open - $a['p']; }
            else { $tot = $total; $ad = $adv; $bal = $total - $adv - $a['b'] - $a['p']; }
            return ['type' => $type, 'id' => $id, 'dt' => (string)$r['dt'], 'name' => trim((string)$r['nm']), 'phone' => trim((string)$r['ph']), 'id4' => st_phone4((string)$r['ph'], $id),
                'desc' => $desc, 'total' => $tot, 'adv' => $ad, 'paid' => $a['p'], 'bal' => $bal, 'carry' => $carry, 'orig_total' => $total, 'orig_dt' => (string)$r['dt'],
                'status' => (string)$r['st'], 'cur' => (string)$r['cur'], 'code' => (string)$r['code'], 'npay' => $a['n']];
        };
        foreach ($cur as $r) {
            $row = $make($r, false);
            if ($type === 'sifaris' && empty($o['all']) && $row['adv'] <= 0 && $row['npay'] === 0) continue;
            $rows[] = $row;
        }
        if (!empty($o['carry'])) {
            $pb = $pc['ok'] ? "COALESCE((SELECT SUM(CAST(`{$pc['am']}` AS DECIMAL(14,2))) FROM satis_odenisleri WHERE satis_type='$type' AND satis_id=s.id AND `{$pc['dt']}` < '$from 00:00:00'{$pc['del']}),0)" : '0';
            foreach (d_rows($c, "SELECT $sel FROM {$s['from']} WHERE {$s['dt']} < '$from'{$s['del']} AND ({$s['total']} - {$s['adv']} - $pb) > 0.009 ORDER BY {$s['dt']} DESC, s.id DESC LIMIT 400") as $r) $rows[] = $make($r, true);
        }
    }
    if ($qL !== '') $rows = array_values(array_filter($rows, function ($r) use ($qL, $qD) {
        $hay = mb_strtolower($r['name'] . ' ' . $r['desc'] . ' ' . $r['phone'] . ' ' . $r['id4'] . ' ' . $r['id'] . ' ' . $r['code'], 'UTF-8');
        if (mb_strpos($hay, $qL) !== false) return true;
        if ($qD !== '') { $pd = preg_replace('/\D+/', '', $r['phone']); if (($pd !== '' && strpos($pd, $qD) !== false) || (string)$r['id'] === $qD) return true; }
        return false;
    }));
    usort($rows, fn($a, $b) => [$b['dt'], $b['carry'] ? 0 : 1, $b['id']] <=> [$a['dt'], $a['carry'] ? 0 : 1, $a['id']]);
    return $rows;
}

/** Seçilmiş sətirlərin bütün ödənişləri: [type][id] => [[id,dt,am,method,qeyd], ...]. */
function st_pay_lists(mysqli $c, array $rows): array {
    $pc = st_pc($c); $out = []; if (!$pc['ok'] || !$rows) return $out;
    $by = [];
    foreach ($rows as $r) $by[$r['type']][$r['id']] = 1;
    $or = [];
    foreach ($by as $t => $ids) $or[] = "(satis_type='" . $c->real_escape_string($t) . "' AND satis_id IN (" . implode(',', array_map('intval', array_keys($ids))) . '))';
    $m = $pc['method'] ? 'method' : "''"; $q = $pc['qeyd'] ? 'qeyd' : "''";
    foreach (d_rows($c, "SELECT id, satis_type t, satis_id i, `{$pc['dt']}` dt, `{$pc['am']}` am, $m method, $q qeyd FROM satis_odenisleri WHERE (" . implode(' OR ', $or) . ")" . $pc['del'] . " ORDER BY `{$pc['dt']}` ASC, id ASC") as $r)
        $out[(string)$r['t']][(int)$r['i']][] = ['id' => (int)$r['id'], 'dt' => (string)$r['dt'], 'am' => (float)$r['am'], 'method' => st_m((string)$r['method']), 'qeyd' => (string)$r['qeyd']];
    return $out;
}

/** Ödəniş mənbəyinin qrupu: avto (avans, sürücü) / el (əl ilə). */
function st_src(string $type, string $qeyd, bool $isAdv = false): array {
    if ($isAdv) return ['auto', 'Avans (sifariş)'];
    if ($type === 'sifaris' && mb_strpos($qeyd, 'Sürücü:') === 0) return ['auto', 'Sürücü (çatdırılma)'];
    return ['el', $type === 'sifaris' ? 'Sifariş · əl ilə' : 'Əl ilə'];
}

/** Dövrdəki bütün daxilolmalar (ödənişlər + sifariş avansları) — jurnal. */
function st_ledger(mysqli $c, string $from, string $to): array {
    $pc = st_pc($c); $out = [];
    if ($pc['ok']) {
        $m = $pc['method'] ? 'o.method' : "''"; $q = $pc['qeyd'] ? 'o.qeyd' : "''";
        $nm = []; $j = '';
        if (d_table($c, 'sifarisler') && d_col($c, 'sifarisler', 'musteri_adi')) { $j .= " LEFT JOIN sifarisler so ON o.satis_type='sifaris' AND so.id=o.satis_id"; $nm[] = 'so.musteri_adi'; }
        if (d_table($c, 'satis_manual')) { $j .= " LEFT JOIN satis_manual sm ON o.satis_type='manual' AND sm.id=o.satis_id"; $nm[] = 'sm.musteri_adi'; }
        $nmx = $nm ? 'COALESCE(' . implode(',', $nm) . ", '')" : "''";
        $del = $pc['del'] ? ' AND o.deleted_at IS NULL' : '';
        foreach (d_rows($c, "SELECT o.id, o.satis_type t, o.satis_id i, o.`{$pc['dt']}` dt, o.`{$pc['am']}` am, $m method, $q qeyd, $nmx nm FROM satis_odenisleri o$j
            WHERE o.`{$pc['dt']}` >= '$from 00:00:00' AND o.`{$pc['dt']}` <= '$to 23:59:59'$del ORDER BY o.`{$pc['dt']}` DESC, o.id DESC LIMIT 1500") as $r) {
            [$g, $lbl] = st_src((string)$r['t'], (string)$r['qeyd']);
            $out[] = ['pid' => (int)$r['id'], 'type' => (string)$r['t'], 'sid' => (int)$r['i'], 'dt' => (string)$r['dt'], 'am' => (float)$r['am'], 'method' => st_m((string)$r['method']),
                'qeyd' => (string)$r['qeyd'], 'name' => trim((string)$r['nm']), 'grp' => $g, 'src' => $lbl, 'adv' => false];
        }
    }
    $S = st_sources($c);
    if (isset($S['sifaris']) && $S['sifaris']['adv'] !== '0') {
        $s = $S['sifaris'];
        foreach (d_rows($c, "SELECT s.id, {$s['dt']} dt, {$s['adv']} adv, {$s['name']} nm, {$s['code']} code FROM {$s['from']} WHERE {$s['dt']} BETWEEN '$from' AND '$to'{$s['del']} AND {$s['adv']} > 0 ORDER BY s.id DESC LIMIT 1500") as $r)
            $out[] = ['pid' => 0, 'type' => 'sifaris', 'sid' => (int)$r['id'], 'dt' => $r['dt'] . ' 00:00:00', 'am' => (float)$r['adv'], 'method' => 'Avans', 'qeyd' => (string)$r['code'] !== '' ? 'Sifariş ' . $r['code'] : '',
                'name' => trim((string)$r['nm']), 'grp' => 'auto', 'src' => 'Avans (sifariş)', 'adv' => true];
    }
    usort($out, fn($a, $b) => [$b['dt'], $b['pid']] <=> [$a['dt'], $a['pid']]);
    return $out;
}

/** Ödəniş əlavə et. Qaytarır [ok, mesaj]. */
function st_pay_add(mysqli $c, string $type, int $id, string $dt, float $amt, string $method, string $qeyd, int $uid): array {
    $pc = st_pc($c); $S = st_sources($c);
    if (!$pc['ok']) return [false, 'Ödəniş cədvəli tapılmadı.'];
    if (!isset($S[$type]) || $id <= 0 || !d_one($c, "SELECT s.id FROM {$S[$type]['from']} WHERE s.id=$id LIMIT 1")) return [false, 'Satış tapılmadı.'];
    if (abs($amt) < 0.005) return [false, 'Məbləğ 0 ola bilməz.'];
    $dt = str_replace('T', ' ', trim($dt)); if (strlen($dt) === 16) $dt .= ':00';
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $dt)) $dt = date('Y-m-d H:i:s');
    $method = mb_substr(trim($method), 0, 40); $qeyd = mb_substr(trim($qeyd), 0, 255);
    if ($amt < 0 && $qeyd === '') $qeyd = 'Düzəliş (geri qaytarma)';
    $cols = ['satis_type', 'satis_id', $pc['dt'], $pc['am']]; $qs = ['?', '?', '?', '?']; $ty = 'siss'; $bind = [$type, $id, $dt, number_format($amt, 2, '.', '')];
    if ($pc['method']) { $cols[] = 'method'; $qs[] = '?'; $ty .= 's'; $bind[] = $method; }
    if ($pc['qeyd'])   { $cols[] = 'qeyd';   $qs[] = '?'; $ty .= 's'; $bind[] = $qeyd; }
    if ($pc['by'])     { $cols[] = 'created_by'; $qs[] = '?'; $ty .= 'i'; $bind[] = $uid; }
    if ($pc['cat'])    { $cols[] = 'created_at'; $qs[] = '?'; $ty .= 's'; $bind[] = date('Y-m-d H:i:s'); }
    $st = $c->prepare('INSERT INTO satis_odenisleri (`' . implode('`,`', $cols) . '`) VALUES (' . implode(',', $qs) . ')');
    if (!$st) return [false, 'Xəta: ' . $c->error];
    $st->bind_param($ty, ...$bind); $ok = $st->execute(); $er = $st->error; $st->close();
    return $ok ? [true, 'Ödəniş əlavə olundu: ' . st_n($amt) . ' ₼.'] : [false, 'Xəta: ' . $er];
}

function st_pay_del(mysqli $c, int $pid): array {
    $pc = st_pc($c); if (!$pc['ok'] || $pid <= 0) return [false, 'Ödəniş tapılmadı.'];
    $q = $pc['qeyd'] ? 'qeyd' : "''";
    $r = d_one($c, "SELECT id, satis_type, $q AS qeyd FROM satis_odenisleri WHERE id=$pid LIMIT 1");
    if (!$r) return [false, 'Ödəniş tapılmadı.'];
    if ((string)$r['satis_type'] === 'sifaris' && mb_strpos((string)$r['qeyd'], 'Sürücü:') === 0) return [false, 'Bu ödəniş sürücünün çatdırılmasından gəlir; «Sürücülər və hesab» bölməsindən geri qaytarın.'];
    if (d_col($c, 'satis_odenisleri', 'deleted_at')) $c->query("UPDATE satis_odenisleri SET deleted_at=NOW() WHERE id=$pid"); else $c->query("DELETE FROM satis_odenisleri WHERE id=$pid");
    return [true, 'Ödəniş silindi.'];
}
