<?php
/**
 * inc/surucu_lib.php - çatdırılma masası + sürücü hesab kitabı.
 *
 *  surucular        : sürücülər (haqq tarifi: sabit məbləğ və ya sifariş məbləğinin faizi)
 *  catdirilma_reys  : sürücünün günlük vərəqi (bir sürücü + bir gün = bir reys)
 *  catdirilma_setir : reysdəki sifarişlər (yolda | catdi | qayitdi), yığılan pul, hesablanan haqq
 *  surucu_hesab     : hesab kitabı. Hər sətir sürücü ilə aramızdakı bir hərəkətdir.
 *  surucu_mal       : sürücüyə satış üçün verilən mallar (verildi / satıldı / qaytarıldı)
 *
 * Qalıq = Σ(+) − Σ(−).  Müsbət: sürücü bizə borcludur. Mənfi: biz sürücüyə borcluyuq.
 */
require_once __DIR__ . '/orders_lib.php';
require_once __DIR__ . '/tasks_lib.php';

function sc_ensure(mysqli $c): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    $all = true;
    foreach ([
        "CREATE TABLE IF NOT EXISTS surucular (
            id INT AUTO_INCREMENT PRIMARY KEY, ad VARCHAR(120) NOT NULL, telefon VARCHAR(40) NOT NULL DEFAULT '',
            masin VARCHAR(80) NOT NULL DEFAULT '', haqq_tip VARCHAR(8) NOT NULL DEFAULT 'sabit',
            haqq_deyer DECIMAL(10,2) NOT NULL DEFAULT 0, aktiv TINYINT(1) NOT NULL DEFAULT 1,
            qeyd VARCHAR(255) NOT NULL DEFAULT '', created_at DATETIME NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS catdirilma_reys (
            id INT AUTO_INCREMENT PRIMARY KEY, surucu_id INT NOT NULL, tarix DATE NOT NULL,
            qeyd VARCHAR(255) NOT NULL DEFAULT '', created_by VARCHAR(80) NOT NULL DEFAULT '', created_at DATETIME NULL,
            UNIQUE KEY sd (surucu_id, tarix)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS catdirilma_setir (
            id INT AUTO_INCREMENT PRIMARY KEY, reys_id INT NOT NULL, surucu_id INT NOT NULL, sifaris_id INT NOT NULL,
            status VARCHAR(10) NOT NULL DEFAULT 'yolda', tehvil_vaxti DATETIME NULL, bitme_vaxti DATETIME NULL,
            yigilmali DECIMAL(12,2) NOT NULL DEFAULT 0, yigilan DECIMAL(12,2) NOT NULL DEFAULT 0, haqq DECIMAL(12,2) NOT NULL DEFAULT 0,
            odenis_id INT NULL, qeyd VARCHAR(255) NOT NULL DEFAULT '', created_by VARCHAR(80) NOT NULL DEFAULT '',
            KEY s (sifaris_id), KEY st (status), KEY sr (surucu_id, status), KEY r (reys_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS surucu_hesab (
            id INT AUTO_INCREMENT PRIMARY KEY, surucu_id INT NOT NULL, tarix DATETIME NOT NULL, nov VARCHAR(12) NOT NULL,
            mebleg DECIMAL(12,2) NOT NULL DEFAULT 0, sifaris_id INT NULL, setir_id INT NULL, mal_id INT NULL, miqdar INT NULL,
            qeyd VARCHAR(255) NOT NULL DEFAULT '', created_by VARCHAR(80) NOT NULL DEFAULT '', silindi TINYINT(1) NOT NULL DEFAULT 0,
            KEY sd (surucu_id, tarix), KEY st (setir_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS surucu_mal (
            id INT AUTO_INCREMENT PRIMARY KEY, surucu_id INT NOT NULL, tarix DATE NOT NULL, ad VARCHAR(160) NOT NULL,
            miqdar INT NOT NULL DEFAULT 1, qiymet DECIMAL(12,2) NOT NULL DEFAULT 0, satilan INT NOT NULL DEFAULT 0,
            qaytarilan INT NOT NULL DEFAULT 0, qeyd VARCHAR(255) NOT NULL DEFAULT '', created_by VARCHAR(80) NOT NULL DEFAULT '',
            KEY s (surucu_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ] as $sql) { if (!$c->query($sql)) $all = false; }
    $q = $c->query("SHOW COLUMNS FROM surucular LIKE 'user_id'");
    if ($q && $q->num_rows === 0) $c->query('ALTER TABLE surucular ADD COLUMN user_id INT NULL, ADD KEY u (user_id)');
    tk_ensure($c);
    return $ok = $all;
}

/** Hesab kitabı hərəkət növləri: [ad, işarə (+1 sürücü borclanır / −1 borcu azalır), avtomatik?, izah] */
function sc_types(): array {
    return [
        'topladi' => ['Müştəridən qəbul etdi',        1, true,  'Çatdırılmada müştəridən aldığı pul'],
        'satdi'   => ['Satış (nağd)',            1, false, 'Sürücünün satdığı malın pulu (onda qalır)'],
        'avans'   => ['Pul verdim (avans/borc)', 1, false, 'Sürücüyə verdiyim pul: avans, borc, yol xərci'],
        'odenis'  => ['Maaşını / pulunu ödədim',          1, false, 'Çatdırılma haqqı kimi ona ödədiyim pul'],
        'cerime'  => ['Cərimə / zərər',          1, false, 'Sürücüdən tutulan məbləğ (itki, zədə)'],
        'duz_art' => ['Düzəliş (+ borc)',        1, false, 'Səhvi düzəltmək: sürücünün borcu artır'],
        'teslim'  => ['Pul təhvil verdi',        -1, false, 'Sürücünün mənə verdiyi pul'],
        'haqq'    => ['Çatdırılma haqqı',        -1, true,  'Çatdırılma üçün ona hesablanan haqq'],
        'xerc'    => ['İş xərci (mən ödəyirəm)', -1, false, 'Sürücünün iş üçün öz cibindən çəkdiyi xərc, ona qaytarılır'],
        'bonus'   => ['Bonus',                   -1, false, 'Əlavə mükafat'],
        'duz_az'  => ['Düzəliş (− borc)',        -1, false, 'Səhvi düzəltmək: sürücünün borcu azalır'],
    ];
}

/** İstifadəçiyə bağlı sürücü. Yoxdursa istifadəçinin adı ilə avtomatik yaradılır (haqqı sonra sürücülər səhifəsində qoyulur). */
function sc_driver_for_user(mysqli $c, int $uid, string $login = ''): int {
    sc_ensure($c);
    if ($uid <= 0) return 0;
    $r = d_one($c, "SELECT id, aktiv FROM surucular WHERE user_id=$uid ORDER BY aktiv DESC, id ASC LIMIT 1");
    if ($r) return (int)$r['aktiv'] ? (int)$r['id'] : 0;
    if ($login === '') $login = (string)(d_one($c, "SELECT login FROM users WHERE id=$uid")['login'] ?? ('İstifadəçi ' . $uid));
    $st = $c->prepare("INSERT INTO surucular (ad, user_id, created_at) VALUES (?,?,NOW())");
    $st->bind_param('si', $login, $uid); $st->execute(); $id = (int)$st->insert_id; $st->close();
    return $id;
}

function sc_drivers(mysqli $c, bool $onlyActive = false): array {
    sc_ensure($c);
    $m = [];
    foreach (d_rows($c, 'SELECT * FROM surucular' . ($onlyActive ? ' WHERE aktiv=1' : '') . ' ORDER BY aktiv DESC, ad ASC') as $r) $m[(int)$r['id']] = $r;
    return $m;
}

/** Hər sürücü üçün: ['bal'=>qalıq, 'by'=>[nov=>cəm]] */
function sc_balances(mysqli $c): array {
    sc_ensure($c);
    $T = sc_types(); $out = [];
    foreach (d_rows($c, 'SELECT surucu_id, nov, SUM(mebleg) AS m FROM surucu_hesab WHERE silindi=0 GROUP BY surucu_id, nov') as $r) {
        $s = (int)$r['surucu_id']; $n = (string)$r['nov']; $v = (float)$r['m'];
        $out[$s]['by'][$n] = $v;
        $out[$s]['bal'] = ($out[$s]['bal'] ?? 0) + ($T[$n][1] ?? 1) * $v;
    }
    return $out;
}

/** Qalıq mətni: [mətn, sinif] */
function sc_bal_text(float $b): array {
    if (abs($b) < 0.005) return ['Hesab sıfırdır', ''];
    return $b > 0 ? ['Sürücü borcludur: ' . d_money($b), 'bad'] : ['Mən borcluyam: ' . d_money(-$b), 'good'];
}

function sc_fee(array $drv, float $total): float {
    $v = (float)($drv['haqq_deyer'] ?? 0);
    return round(($drv['haqq_tip'] ?? 'sabit') === 'faiz' ? $total * $v / 100 : $v, 2);
}

/** Sifarişlərin məbləği: [id => ['tot','paid','due']] */
function sc_order_money(mysqli $c, array $ids): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) return [];
    $in = implode(',', $ids);
    $tot = o_total_expr($c); $adv = o_advance_expr($c);
    $pay = '0';
    if (d_table($c, 'satis_odenisleri') && d_col($c, 'satis_odenisleri', 'satis_type') && d_col($c, 'satis_odenisleri', 'satis_id') && ($am = d_pick($c, 'satis_odenisleri', ['mebleg', 'amount'])) !== '') {
        $del = d_col($c, 'satis_odenisleri', 'deleted_at') ? ' AND deleted_at IS NULL' : '';
        $pay = "COALESCE((SELECT SUM(CAST(`$am` AS DECIMAL(14,2))) FROM satis_odenisleri WHERE satis_type='sifaris' AND satis_id=s.id$del),0)";
    }
    $out = [];
    foreach (d_rows($c, "SELECT s.id, $tot AS tot, ($adv + $pay) AS paid FROM sifarisler s WHERE s.id IN ($in)") as $r)
        $out[(int)$r['id']] = ['tot' => (float)$r['tot'], 'paid' => (float)$r['paid'], 'due' => (float)$r['tot'] - (float)$r['paid']];
    return $out;
}

function sc_add_payment(mysqli $c, int $oid, float $amt, string $note): int {
    if (!d_table($c, 'satis_odenisleri')) return 0;
    $dt = d_pick($c, 'satis_odenisleri', ['pay_dt', 'tarix', 'created_at']); $am = d_pick($c, 'satis_odenisleri', ['mebleg', 'amount']);
    if ($dt === '' || $am === '') return 0;
    $cols = ['satis_type', 'satis_id', $dt, $am]; $qs = ['?', '?', '?', '?']; $types = 'siss';
    $bind = ['sifaris', $oid, date('Y-m-d H:i:s'), number_format($amt, 2, '.', '')];
    if (d_col($c, 'satis_odenisleri', 'method')) { $cols[] = 'method'; $qs[] = '?'; $types .= 's'; $bind[] = 'nagd'; }
    if (d_col($c, 'satis_odenisleri', 'qeyd'))   { $cols[] = 'qeyd';   $qs[] = '?'; $types .= 's'; $bind[] = mb_substr($note, 0, 255); }
    $st = $c->prepare('INSERT INTO satis_odenisleri (`' . implode('`,`', $cols) . '`) VALUES (' . implode(',', $qs) . ')');
    if (!$st) return 0;
    $st->bind_param($types, ...$bind);
    $id = $st->execute() ? (int)$st->insert_id : 0;
    $st->close();
    return $id;
}

function sc_del_payment(mysqli $c, int $pid): void {
    if ($pid <= 0 || !d_table($c, 'satis_odenisleri')) return;
    if (d_col($c, 'satis_odenisleri', 'deleted_at')) $c->query("UPDATE satis_odenisleri SET deleted_at=NOW() WHERE id=$pid");
    else $c->query("DELETE FROM satis_odenisleri WHERE id=$pid");
}

/** Hesab kitabına sətir əlavə et. $x: sifaris_id, setir_id, mal_id, miqdar, qeyd, by, tarix */
function sc_ledger(mysqli $c, int $sid, string $nov, float $m, array $x = []): int {
    if (!isset(sc_types()[$nov]) || $m <= 0) return 0;
    $tarix = (string)($x['tarix'] ?? date('Y-m-d H:i:s'));
    $o = (int)($x['sifaris_id'] ?? 0) ?: null; $l = (int)($x['setir_id'] ?? 0) ?: null; $ml = (int)($x['mal_id'] ?? 0) ?: null; $q = isset($x['miqdar']) ? (int)$x['miqdar'] : null;
    $note = mb_substr((string)($x['qeyd'] ?? ''), 0, 255); $by = mb_substr((string)($x['by'] ?? ''), 0, 80);
    $st = $c->prepare('INSERT INTO surucu_hesab (surucu_id, tarix, nov, mebleg, sifaris_id, setir_id, mal_id, miqdar, qeyd, created_by) VALUES (?,?,?,?,?,?,?,?,?,?)');
    if (!$st) return 0;
    $mm = round($m, 2);
    $st->bind_param('issdiiiiss', $sid, $tarix, $nov, $mm, $o, $l, $ml, $q, $note, $by);
    $id = $st->execute() ? (int)$st->insert_id : 0;
    $st->close();
    return $id;
}

/** Əl ilə yazılmış sətri sil (avtomatik çatdırılma sətirləri üçün çatdırılmanı "geri al" istifadə olunur). */
function sc_ledger_delete(mysqli $c, int $id): array {
    $r = d_one($c, "SELECT * FROM surucu_hesab WHERE id=$id AND silindi=0");
    if (!$r) return [false, 'Sətir tapılmadı.'];
    if ((int)$r['setir_id'] > 0) return [false, 'Bu sətir çatdırılmadan yaranıb. Çatdırılmanı "Geri al" edin.'];
    $c->query("UPDATE surucu_hesab SET silindi=1 WHERE id=$id");
    if ((int)$r['mal_id'] > 0 && (int)$r['miqdar'] > 0) $c->query('UPDATE surucu_mal SET satilan=GREATEST(satilan-' . (int)$r['miqdar'] . ',0) WHERE id=' . (int)$r['mal_id']);
    return [true, 'Sətir silindi.'];
}

function sc_reys(mysqli $c, int $sid, string $date, string $by): int {
    $st = $c->prepare('INSERT INTO catdirilma_reys (surucu_id, tarix, created_by, created_at) VALUES (?,?,?,NOW()) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)');
    if (!$st) return 0;
    $st->bind_param('iss', $sid, $date, $by); $st->execute(); $id = (int)$st->insert_id; $st->close();
    return $id;
}

/** Sifarişin çatdırılma tapşırığı (adı "...catdirilma..." olan addım) */
function sc_task(mysqli $c, int $oid): ?array {
    return d_one($c, "SELECT * FROM sifaris_tapshiriq WHERE sifaris_id=$oid AND nov LIKE '%catdirilma%' ORDER BY son DESC, id DESC LIMIT 1") ?: null;
}

/** Köhnə sistemlə uyğun status: accept (kuryer qəbul etdi) | deliver (çatdırıldı) | ready (yenidən hazır) */
function sc_old_status(mysqli $c, int $oid, string $action): void {
    if (!d_col($c, 'sifarisler', 'status_slug')) return;
    $cur = (string)(d_one($c, "SELECT status_slug FROM sifarisler WHERE id=$oid")['status_slug'] ?? '');
    $grp = '';
    if (preg_match('/^([a-z0-9]+)_[a-z0-9_]+$/i', $cur, $m) && !in_array(strtolower($m[1]), ['catdirilma', 'catdirilmaya', 'kuryer', 'sifaris', 'sifarisi', 'status'], true)) $grp = strtolower($m[1]);
    $cands = match ($action) {
        'accept'  => [$grp !== '' ? $grp . '_kuryer_qebul_etdi' : '', 'kuryer_qebul_etdi'],
        'deliver' => [$grp !== '' ? $grp . '_sifarisi_catdirildi' : '', 'catdirildi'],
        default   => [$grp !== '' ? $grp . '_catdirilmaya_hazir' : '', 'catdirilmaya_hazir'],
    };
    $sid = 0; $slug = '';
    if (d_table($c, 'order_statuses')) {
        foreach (array_filter($cands) as $s) { $r = d_one($c, "SELECT id, slug FROM order_statuses WHERE slug='" . $c->real_escape_string($s) . "' LIMIT 1"); if ($r) { $sid = (int)$r['id']; $slug = (string)$r['slug']; break; } }
    }
    if ($slug === '') { if ($action === 'ready') return; $slug = array_values(array_filter($cands))[0]; }
    $set = "status_slug='" . $c->real_escape_string($slug) . "'";
    if ($sid > 0 && d_col($c, 'sifarisler', 'status_id')) $set .= ', status_id=' . $sid;
    if (d_col($c, 'sifarisler', 'status_updated_at')) $set .= ', status_updated_at=NOW()';
    foreach ($action === 'accept' ? ['kuryer_qebul_vaxti', 'catdirilma_qebul_vaxti'] : ($action === 'deliver' ? ['catdirilma_bitme', 'teslim_bitme'] : []) as $col)
        if (d_col($c, 'sifarisler', $col)) { $set .= ", `$col`=NOW()"; break; }
    $c->query("UPDATE sifarisler SET $set WHERE id=$oid");
}

/* ==================== çatdırılma əməliyyatları ==================== */

/** Hazır sifarişləri sürücüyə təhvil ver. Qaytarır: [say, mesaj] */
function sc_handover(mysqli $c, array $oids, int $sid, string $date, int $actor, string $by): array {
    sc_ensure($c);
    $d = d_one($c, "SELECT * FROM surucular WHERE id=$sid AND aktiv=1");
    if (!$d) return [0, 'Sürücü seçilməyib.'];
    $oids = array_values(array_unique(array_filter(array_map('intval', $oids))));
    if (!$oids) return [0, 'Sifariş seçilməyib.'];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = date('Y-m-d');
    $rid = sc_reys($c, $sid, $date, $by);
    if ($rid <= 0) return [0, 'Reys yaradıla bilmədi.'];
    $money = sc_order_money($c, $oids);
    $ins = $c->prepare("INSERT INTO catdirilma_setir (reys_id, surucu_id, sifaris_id, status, tehvil_vaxti, yigilmali, haqq, created_by) VALUES (?,?,?, 'yolda', NOW(), ?, ?, ?)");
    if (!$ins) return [0, 'Xəta: ' . $c->error];
    $n = 0; $skip = 0;
    foreach ($oids as $oid) {
        if (d_one($c, "SELECT id FROM catdirilma_setir WHERE sifaris_id=$oid AND status='yolda' LIMIT 1")) { $skip++; continue; }
        $t = sc_task($c, $oid);
        if ($t) { if (!in_array($t['status'], ['aktiv', 'icrada'], true)) { $skip++; continue; } }
        else {
            $cur = (string)(d_one($c, "SELECT status_slug FROM sifarisler WHERE id=$oid")['status_slug'] ?? '');
            if (!preg_match('/(_yigim|catdirilmaya_hazir|catdirilma_hazir)$/', $cur)) { $skip++; continue; }
        }
        $m = $money[$oid] ?? ['tot' => 0, 'due' => 0];
        $due = round(max(0, $m['due']), 2); $fee = 0.0;
        $ins->bind_param('iiidds', $rid, $sid, $oid, $due, $fee, $by);
        if (!$ins->execute()) { $skip++; continue; }
        if ($t && $t['status'] === 'aktiv') tk_action($c, (int)$t['id'], 'start', $actor, true);
        sc_old_status($c, $oid, 'accept');
        $n++;
    }
    $ins->close();
    return [$n, $n > 0 ? $n . ' sifariş ' . $d['ad'] . ' adlı sürücüyə təhvil verildi.' . ($skip ? " ($skip sifariş hazır olmadığı üçün keçildi.)" : '') : 'Heç bir sifariş təhvil verilmədi (hazır deyil və ya artıq yoldadır).'];
}

/** Çatdırıldı: pul yığıldı, haqq hesablandı, iş əmri bitdi. */
function sc_deliver(mysqli $c, int $lid, float $got, float $fee, int $actor, string $by): array {
    $l = d_one($c, "SELECT * FROM catdirilma_setir WHERE id=$lid");
    if (!$l || $l['status'] !== 'yolda') return [false, 'Bu sətir artıq yolda deyil.'];
    $got = round(max(0, $got), 2); $fee = round(max(0, $fee), 2);
    $oid = (int)$l['sifaris_id']; $sid = (int)$l['surucu_id'];
    require_once __DIR__ . '/qr_lib.php'; $pk = qz_paket_hal($c, $oid);   // paket etiketləri: qr.php
    if ($pk['n'] && $pk['bq'] && qz_ayar($c, 'qz_paket') === 'blok') return [false, 'Paketlər tam boşaldılmayıb: ' . implode(', ', $pk['bq']) . '. Əvvəl onları QR ilə oxudun.'];
    $c->query("UPDATE catdirilma_setir SET status='catdi', bitme_vaxti=NOW(), yigilan=$got, haqq=$fee WHERE id=$lid AND status='yolda'");
    if ($c->affected_rows < 1) return [false, 'Bu sətir artıq bağlanıb.']; tl_xatirlat($c, $oid);   // ustanovkada qalan alətlər: alet_lib.php
    $d = d_one($c, "SELECT ad FROM surucular WHERE id=$sid"); $code = (string)(d_one($c, "SELECT sifaris_id FROM sifarisler WHERE id=$oid")['sifaris_id'] ?? $oid);
    if ($got > 0) {
        $pid = sc_add_payment($c, $oid, $got, 'Sürücü: ' . ($d['ad'] ?? '') . ' (reys #' . $l['reys_id'] . ')');
        if ($pid > 0) $c->query("UPDATE catdirilma_setir SET odenis_id=$pid WHERE id=$lid");
        sc_ledger($c, $sid, 'topladi', $got, ['sifaris_id' => $oid, 'setir_id' => $lid, 'qeyd' => 'Çatdırılmada qəbul edildi', 'by' => $by]);
    }
    if ($fee > 0) sc_ledger($c, $sid, 'haqq', $fee, ['sifaris_id' => $oid, 'setir_id' => $lid, 'qeyd' => 'Çatdırılma haqqı', 'by' => $by]);
    if ($t = sc_task($c, $oid)) {
        if ($t['status'] === 'aktiv') tk_action($c, (int)$t['id'], 'start', $actor, true);
        if ($t['status'] !== 'bitdi') tk_action($c, (int)$t['id'], 'finish', $actor, true);
    }
    sc_old_status($c, $oid, 'deliver');
    return [true, "Sifariş $code çatdırıldı" . ($got > 0 ? ', ' . d_money($got) . ' qəbul edildi' : '') . ($fee > 0 ? ', haqq ' . d_money($fee) : '') . '.'];
}

/** Çatdırıla bilmədi: sifariş yenidən hazır siyahısına qayıdır. */
function sc_return(mysqli $c, int $lid, string $why = ''): array {
    $l = d_one($c, "SELECT * FROM catdirilma_setir WHERE id=$lid");
    if (!$l || $l['status'] !== 'yolda') return [false, 'Bu sətir yolda deyil.'];
    $why = mb_substr($why, 0, 255);
    $st = $c->prepare("UPDATE catdirilma_setir SET status='qayitdi', bitme_vaxti=NOW(), qeyd=? WHERE id=? AND status='yolda'");
    $st->bind_param('si', $why, $lid); $st->execute(); $st->close();
    $oid = (int)$l['sifaris_id'];
    if ($t = sc_task($c, $oid)) if ($t['status'] === 'icrada') $c->query("UPDATE sifaris_tapshiriq SET status='aktiv', baslama=NULL, icraci=NULL WHERE id=" . (int)$t['id']);
    sc_old_status($c, $oid, 'ready'); require_once __DIR__ . '/qr_lib.php'; qz_paket_sifir($c, $oid);
    return [true, 'Sifariş geri qayıtdı, yenidən "Hazırdır" siyahısındadır.'];
}

/** Çatdırıldı əməliyyatını geri al (yalnız staff): pul, haqq və ödəniş silinir, sətir yenidən "yolda" olur. */
function sc_undo(mysqli $c, int $lid): array {
    $l = d_one($c, "SELECT * FROM catdirilma_setir WHERE id=$lid");
    if (!$l || $l['status'] !== 'catdi') return [false, 'Bu sətir çatdırılmış deyil.'];
    if (d_one($c, 'SELECT id FROM catdirilma_setir WHERE sifaris_id=' . (int)$l['sifaris_id'] . " AND status='yolda' LIMIT 1")) return [false, 'Sifariş artıq başqa sürücüdə yoldadır.'];
    $oid = (int)$l['sifaris_id'];
    $c->query("UPDATE surucu_hesab SET silindi=1 WHERE setir_id=$lid");
    sc_del_payment($c, (int)$l['odenis_id']);
    $c->query("UPDATE catdirilma_setir SET status='yolda', bitme_vaxti=NULL, yigilan=0, odenis_id=NULL WHERE id=$lid");
    if ($t = sc_task($c, $oid)) if ($t['status'] === 'bitdi') $c->query("UPDATE sifaris_tapshiriq SET status='icrada', bitme=NULL, bitirdi_user=NULL WHERE id=" . (int)$t['id']);
    sc_old_status($c, $oid, 'accept');
    return [true, 'Çatdırılma geri alındı: sətir yenidən yoldadır, yığılan pul və haqq silindi.'];
}

/** Bitmiş çatdırılmanın haqqını dəyiş (hesab kitabı da yenilənir). */
function sc_set_fee(mysqli $c, int $lid, float $fee, string $by): array {
    $l = d_one($c, "SELECT * FROM catdirilma_setir WHERE id=$lid");
    if (!$l || $l['status'] !== 'catdi') return [false, 'Sətir tapılmadı.'];
    $fee = round(max(0, $fee), 2);
    $c->query("UPDATE catdirilma_setir SET haqq=$fee WHERE id=$lid");
    $row = d_one($c, "SELECT id FROM surucu_hesab WHERE setir_id=$lid AND nov='haqq' AND silindi=0 LIMIT 1");
    if ($row && $fee > 0) $c->query("UPDATE surucu_hesab SET mebleg=$fee WHERE id=" . (int)$row['id']);
    elseif ($row) $c->query("UPDATE surucu_hesab SET silindi=1 WHERE id=" . (int)$row['id']);
    elseif ($fee > 0) {
        $code = (string)(d_one($c, 'SELECT sifaris_id FROM sifarisler WHERE id=' . (int)$l['sifaris_id'])['sifaris_id'] ?? $l['sifaris_id']);
        sc_ledger($c, (int)$l['surucu_id'], 'haqq', $fee, ['sifaris_id' => (int)$l['sifaris_id'], 'setir_id' => $lid, 'qeyd' => 'Çatdırılma haqqı', 'by' => $by]);
    }
    return [true, 'Haqq yeniləndi: ' . d_money($fee) . '.'];
}

/* ==================== mallar (satış üçün verilən) ==================== */

function sc_mal_left(array $m): int { return (int)$m['miqdar'] - (int)$m['satilan'] - (int)$m['qaytarilan']; }

function sc_mal_sell(mysqli $c, int $mid, int $qty, float $price, string $by): array {
    $m = d_one($c, "SELECT * FROM surucu_mal WHERE id=$mid");
    if (!$m) return [false, 'Mal tapılmadı.'];
    if ($qty < 1 || $qty > sc_mal_left($m)) return [false, 'Say yanlışdır (əlində ' . sc_mal_left($m) . ' ədəd var).'];
    if ($price <= 0) return [false, 'Satış qiyməti yazılmalıdır.'];
    $c->query("UPDATE surucu_mal SET satilan=satilan+$qty WHERE id=$mid");
    sc_ledger($c, (int)$m['surucu_id'], 'satdi', $qty * $price, ['mal_id' => $mid, 'miqdar' => $qty, 'qeyd' => $m['ad'] . ' × ' . $qty . ' (' . d_money($price) . ')', 'by' => $by]);
    return [true, $qty . ' ədəd satış yazıldı: ' . d_money($qty * $price) . '.'];
}

function sc_mal_return(mysqli $c, int $mid, int $qty): array {
    $m = d_one($c, "SELECT * FROM surucu_mal WHERE id=$mid");
    if (!$m) return [false, 'Mal tapılmadı.'];
    if ($qty < 1 || $qty > sc_mal_left($m)) return [false, 'Say yanlışdır (əlində ' . sc_mal_left($m) . ' ədəd var).'];
    $c->query("UPDATE surucu_mal SET qaytarilan=qaytarilan+$qty WHERE id=$mid");
    return [true, $qty . ' ədəd geri qəbul edildi.'];
}
