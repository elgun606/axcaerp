<?php
/**
 * Tədarükçü haqq hesabı: kənar sifarişlər üzrə tədarükçülərə olan borc.
 * Mənfi/müsbət: mebleg > 0 = biz borcluyuq, mebleg < 0 = ödəmə (biz ödədik). Qalıq = SUM(mebleg).
 * Kənar iş qəbul olunanda (qebul_at) qiymət avtomatik 'is' sətri kimi yazılır (bir dəfə).
 */
require_once __DIR__ . '/kenar_lib.php';

function th_ensure(mysqli $c): void {
    kn_ensure($c);
    $c->query("CREATE TABLE IF NOT EXISTS tedaruk_hesab (id INT AUTO_INCREMENT PRIMARY KEY, tedarukcu_id INT NOT NULL, tarix DATETIME NOT NULL, nov VARCHAR(12) NOT NULL, mebleg DECIMAL(12,2) NOT NULL, kenar_id INT NULL, qeyd VARCHAR(255) NOT NULL DEFAULT '', created_by VARCHAR(80) NOT NULL DEFAULT '', KEY (tedarukcu_id), UNIQUE KEY uk_kenar (kenar_id)) DEFAULT CHARSET=utf8mb4");
}

/** Qəbul olunmuş kənar işləri hesaba yazır (təkrarsız). Qaytarır: yazılan sətir sayı. */
function th_sync(mysqli $c): int {
    th_ensure($c); $n = 0;
    $rows = d_rows($c, "SELECT k.id, k.tedarukcu, k.qiymet, k.qebul_at, k.sifaris_id FROM kenar_is k WHERE k.qebul_at IS NOT NULL AND k.qiymet > 0 AND NOT EXISTS (SELECT 1 FROM tedaruk_hesab h WHERE h.kenar_id = k.id) LIMIT 500");
    foreach ($rows as $k) {
        $sid = th_supplier_id($c, (string)$k['tedarukcu']);
        if ($sid <= 0) continue;
        $qeyd = 'Kənar iş #' . (int)$k['id'] . ' (sifariş ' . (int)$k['sifaris_id'] . ')';
        $st = $c->prepare("INSERT IGNORE INTO tedaruk_hesab (tedarukcu_id, tarix, nov, mebleg, kenar_id, qeyd, created_by) VALUES (?, ?, 'is', ?, ?, ?, 'sistem')");
        $m = (float)$k['qiymet']; $kid = (int)$k['id']; $tar = (string)$k['qebul_at'];
        $st->bind_param('isdis', $sid, $tar, $m, $kid, $qeyd); $st->execute(); if ($st->affected_rows > 0) $n++; $st->close();
    }
    return $n;
}

/** Tədarükçünü ada görə tapır; yoxdursa yaradır. */
function th_supplier_id(mysqli $c, string $ad): int {
    $ad = trim($ad); if ($ad === '') return 0;
    $e = $c->real_escape_string($ad);
    $r = d_one($c, "SELECT id FROM tedarukculer WHERE ad='$e' LIMIT 1");
    if ($r) return (int)$r['id'];
    $c->query("INSERT INTO tedarukculer (ad) VALUES ('$e')");
    return (int)$c->insert_id;
}

/** Hər tədarükçü üzrə: qalıq, qəbul olunmuş iş cəmi, ödənilən, hələ qəbul olunmamış (razılaşdırılmış) məbləğ. */
function th_balances(mysqli $c): array {
    th_ensure($c); $out = [];
    foreach (d_rows($c, "SELECT t.id, t.ad, COALESCE(SUM(h.mebleg),0) qal, COALESCE(SUM(CASE WHEN h.nov='is' THEN h.mebleg END),0) is_m, COALESCE(-SUM(CASE WHEN h.nov='odenis' THEN h.mebleg END),0) odenen FROM tedarukculer t LEFT JOIN tedaruk_hesab h ON h.tedarukcu_id = t.id GROUP BY t.id, t.ad ORDER BY t.ad") as $r) {
        $out[(int)$r['id']] = ['id' => (int)$r['id'], 'ad' => (string)$r['ad'], 'qal' => (float)$r['qal'], 'is' => (float)$r['is_m'], 'odenen' => (float)$r['odenen']];
    }
    $pend = d_rows($c, "SELECT tedarukcu, COALESCE(SUM(qiymet),0) m FROM kenar_is WHERE qebul_at IS NULL AND qiymet > 0 AND status <> 'gonderildi' GROUP BY tedarukcu");
    foreach ($pend as $p) { $sid = th_supplier_id($c, (string)$p['tedarukcu']); if (isset($out[$sid])) $out[$sid]['pend'] = (float)$p['m']; }
    foreach ($out as &$o) $o['pend'] = $o['pend'] ?? 0.0;
    return $out;
}

function th_pay(mysqli $c, int $sid, float $m, string $qeyd, string $by): bool {
    th_ensure($c); if ($sid <= 0 || $m <= 0) return false;
    $st = $c->prepare("INSERT INTO tedaruk_hesab (tedarukcu_id, tarix, nov, mebleg, qeyd, created_by) VALUES (?, NOW(), 'odenis', ?, ?, ?)");
    $neg = -$m; $st->bind_param('idss', $sid, $neg, $qeyd, $by); $ok = $st->execute(); $st->close(); return $ok;
}

function th_adjust(mysqli $c, int $sid, float $m, string $qeyd, string $by): bool {
    th_ensure($c); if ($sid <= 0 || abs($m) < 0.005) return false;
    $st = $c->prepare("INSERT INTO tedaruk_hesab (tedarukcu_id, tarix, nov, mebleg, qeyd, created_by) VALUES (?, NOW(), 'duzelis', ?, ?, ?)");
    $st->bind_param('idss', $sid, $m, $qeyd, $by); $ok = $st->execute(); $st->close(); return $ok;
}
