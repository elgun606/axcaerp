<?php
/**
 * inc/surucu_is_lib.php - sürücünün əlavə işləri (sex üçün aparmaq/gətirmək işləri) + toz boya tapşırıqları.
 *  surucu_isler: admin iş verir (məs. şüşə detal gətir), sürücü götürür və bitirir. Sürücünün öz cibindən xərci hesab kitabına düşür.
 *  Toz boya: iş əmri zəncirindəki "Metal toz boya" tapşırığı (nov=metal_toz_boya) çatdırılma masasında görünür.
 */
require_once __DIR__ . '/surucu_lib.php';

function si_ensure(mysqli $c): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    $r = $c->query("CREATE TABLE IF NOT EXISTS surucu_isler (
        id INT AUTO_INCREMENT PRIMARY KEY, tip VARCHAR(30) NOT NULL DEFAULT 'diger', basliq VARCHAR(200) NOT NULL,
        yer VARCHAR(200) NOT NULL DEFAULT '', sifaris_id INT NULL, surucu_id INT NOT NULL DEFAULT 0,
        status VARCHAR(10) NOT NULL DEFAULT 'yeni', son_tarix DATE NULL, qeyd VARCHAR(500) NOT NULL DEFAULT '',
        xerc DECIMAL(12,2) NOT NULL DEFAULT 0, bitme_qeyd VARCHAR(255) NOT NULL DEFAULT '',
        created_by VARCHAR(80) NOT NULL DEFAULT '', created_at DATETIME NULL, baslama DATETIME NULL, bitme DATETIME NULL, bitirdi VARCHAR(80) NOT NULL DEFAULT '',
        KEY st (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $q = $c->query("SHOW COLUMNS FROM surucu_isler LIKE 'kenar_id'");
    if ($q && $q->num_rows === 0) $c->query('ALTER TABLE surucu_isler ADD COLUMN kenar_id INT NOT NULL DEFAULT 0');
    return $ok = (bool)$r;
}

/** tip => [ad, ikon, "yer" sahəsinin sualı] */
function si_types(): array {
    return [
        'metal_apar'    => ['Xam metalı toz boyaya apar (rəf, masa...)', 'bi-box-arrow-up-right', 'Haraya (toz boya yeri, kimlə danışılıb)'],
        'metal_getir'   => ['Toz boyadan hazır metalı gətir',            'bi-box-arrow-in-down',  'Haradan (toz boya yeri)'],
        'cnc_apar'      => ['CNC-yə detal apar',                         'bi-box-arrow-up-right', 'Haraya (CNC yeri)'],
        'cnc_getir'     => ['CNC-dən hazır detal gətir',                 'bi-box-arrow-in-down',  'Haradan (CNC yeri)'],
        'sushe_getir'   => ['Şüşədən detal gətir',                       'bi-box-arrow-in-down',  'Haradan (şüşə ustası)'],
        'membran_getir' => ['Membran gətir',                             'bi-box-arrow-in-down',  'Haradan'],
        'shpon_getir'   => ['Şpon gətir',                                'bi-box-arrow-in-down',  'Haradan'],
        'material_getir'=> ['Laminant / MDF gətir',                      'bi-box-arrow-in-down',  'Haradan (təchizatçı)'],
        'detal_apar'    => ['Detalları təchizatçıya apar',           'bi-box-arrow-up-right', 'Haraya (təchizatçı)'],
        'diger'         => ['Digər iş',                                  'bi-clipboard-check',    'Harada'],
    ];
}

function si_order_id(mysqli $c, string $code): int {
    $code = trim($code); if ($code === '') return 0;
    $e = $c->real_escape_string($code);
    $r = d_one($c, "SELECT id FROM sifarisler WHERE sifaris_id='$e' OR id=" . (ctype_digit($code) ? (int)$code : 0) . ' LIMIT 1');
    return (int)($r['id'] ?? 0);
}

function si_create(mysqli $c, string $tip, string $basliq, string $yer, string $orderCode, int $surucu, string $tarix, string $qeyd, string $by): array {
    si_ensure($c); $types = si_types();
    if (!isset($types[$tip])) $tip = 'diger';
    $basliq = mb_substr(trim($basliq), 0, 200); if ($basliq === '') $basliq = $types[$tip][0];
    $oid = si_order_id($c, $orderCode);
    if (trim($orderCode) !== '' && !$oid) return [false, 'Belə sifariş tapılmadı: ' . $orderCode];
    $yer = mb_substr(trim($yer), 0, 200); $qeyd = mb_substr(trim($qeyd), 0, 500);
    $td = preg_match('/^\d{4}-\d{2}-\d{2}$/', $tarix) ? $tarix : null; $o = $oid ?: null;
    $st = $c->prepare("INSERT INTO surucu_isler (tip, basliq, yer, sifaris_id, surucu_id, status, son_tarix, qeyd, created_by, created_at) VALUES (?,?,?,?,?, 'yeni', ?,?,?, NOW())");
    if (!$st) return [false, 'Yazıla bilmədi.'];
    $st->bind_param('sssiisss', $tip, $basliq, $yer, $o, $surucu, $td, $qeyd, $by);
    $ok = $st->execute(); $nid = $ok ? (int)$st->insert_id : 0; $st->close();
    return $ok ? [true, 'İş verildi: ' . $basliq, $nid] : [false, 'Yazıla bilmədi.', 0];
}

function si_take(mysqli $c, int $id, int $surucu): array {
    if ($id <= 0 || $surucu <= 0) return [false, 'Sürücü müəyyən deyil.'];
    $r = d_one($c, "SELECT status, surucu_id, basliq, tip, kenar_id, sifaris_id FROM surucu_isler WHERE id=$id");
    if (!$r) return [false, 'İş tapılmadı.'];
    if ($r['status'] !== 'yeni') return [false, 'İş artıq götürülüb.'];
    $c->query("UPDATE surucu_isler SET status='yolda', surucu_id=$surucu, baslama=NOW() WHERE id=$id AND status='yeni'");
    /* kənar sifariş: sürücü hazır detalı təchizatçıdan götürdü -> status "yolda" */
    if ((int)($r['kenar_id'] ?? 0) > 0 && str_ends_with((string)$r['tip'], '_getir')) {
        $c->query('UPDATE kenar_is SET status=\'yolda\' WHERE id=' . (int)$r['kenar_id'] . " AND status IN ('tesdiq','hazir')");
        if ((int)($r['sifaris_id'] ?? 0) > 0) { require_once __DIR__ . '/tasks_lib.php'; tk_advance($c, (int)$r['sifaris_id']); }
    }
    return [true, 'Götürüldü: ' . $r['basliq']];
}

function si_done(mysqli $c, int $id, float $xerc, string $note, string $by): array {
    $r = d_one($c, "SELECT * FROM surucu_isler WHERE id=$id");
    if (!$r) return [false, 'İş tapılmadı.'];
    if ($r['status'] === 'bitdi') return [false, 'İş artıq bitib.'];
    $sur = (int)$r['surucu_id']; $xerc = max(0, round($xerc, 2)); $note = mb_substr(trim($note), 0, 255);
    if ($r['status'] === 'yeni') return [false, 'Əvvəlcə "Götürdüm" basın.'];
    $st = $c->prepare("UPDATE surucu_isler SET status='bitdi', bitme=NOW(), xerc=?, bitme_qeyd=?, bitirdi=? WHERE id=? AND status<>'bitdi'");
    if (!$st) return [false, 'Xəta.'];
    $st->bind_param('dssi', $xerc, $note, $by, $id); $st->execute(); $st->close();
    if ((int)($r['kenar_id'] ?? 0) > 0 && str_ends_with((string)$r['tip'], '_getir')) $c->query('UPDATE kenar_is SET status=\'qebul\', qebul_at=NOW() WHERE id=' . (int)$r['kenar_id'] . " AND status IN ('hazir','yolda')");
    if ((int)($r['kenar_id'] ?? 0) > 0 && str_ends_with((string)$r['tip'], '_getir') && (int)($r['sifaris_id'] ?? 0) > 0) { require_once __DIR__ . '/tasks_lib.php'; tk_advance($c, (int)$r['sifaris_id']); }
    if ((int)($r['kenar_id'] ?? 0) > 0 && str_ends_with((string)$r['tip'], '_getir') && (int)($r['sifaris_id'] ?? 0) > 0) {
        require_once __DIR__ . '/kenar_lib.php'; $kk = d_one($c, 'SELECT tip FROM kenar_is WHERE id=' . (int)$r['kenar_id']);
        if ($kk) kn_event_done($c, (int)$r['sifaris_id'], (string)$kk['tip'], 'gotur');
    }
    if ((int)($r['kenar_id'] ?? 0) > 0 && str_ends_with((string)$r['tip'], '_apar') && (int)($r['sifaris_id'] ?? 0) > 0) {
        require_once __DIR__ . '/kenar_lib.php'; $kk = d_one($c, 'SELECT * FROM kenar_is WHERE id=' . (int)$r['kenar_id']);
        if ($kk && $kk['status'] === 'apar') {
            $c->query('UPDATE kenar_is SET status=\'tesdiq\' WHERE id=' . (int)$kk['id']);
            kn_make_getir($c, $kk, 'Detallar təchizatçıya aparıldı.', 'sistem');
            kn_event_done($c, (int)$r['sifaris_id'], (string)$kk['tip'], 'apar');
        }
    }
    if ($xerc > 0 && $sur > 0) sc_ledger($c, $sur, 'xerc', $xerc, ['qeyd' => mb_substr('İş: ' . $r['basliq'], 0, 255), 'by' => $by, 'sifaris_id' => (int)($r['sifaris_id'] ?? 0)]);
    return [true, 'İş bitdi: ' . $r['basliq'] . ($xerc > 0 ? ' · xərc ' . number_format($xerc, 2) . ' ₼ sürücünün hesabına yazıldı' : '')];
}

function si_cancel(mysqli $c, int $id): array {
    $r = d_one($c, "SELECT status, basliq FROM surucu_isler WHERE id=$id");
    if (!$r) return [false, 'İş tapılmadı.'];
    if ($r['status'] === 'bitdi') return [false, 'Bitmiş işi ləğv etmək olmur.'];
    $c->query("DELETE FROM surucu_isler WHERE id=$id");
    return [true, 'İş ləğv edildi: ' . $r['basliq']];
}

function si_open(mysqli $c): array {
    si_ensure($c);
    return d_rows($c, "SELECT i.*, " . (d_col($c, 'sifarisler', 'sifaris_id') ? 's.sifaris_id' : 's.id') . " AS kod, COALESCE(sr.ad,'') AS surucu
        FROM surucu_isler i LEFT JOIN sifarisler s ON s.id=i.sifaris_id LEFT JOIN surucular sr ON sr.id=i.surucu_id
        WHERE i.status<>'bitdi' ORDER BY (i.status='yolda') DESC, i.son_tarix IS NULL, i.son_tarix ASC, i.id ASC");
}

function si_done_list(mysqli $c, int $limit = 25): array {
    si_ensure($c);
    return d_rows($c, "SELECT i.*, " . (d_col($c, 'sifarisler', 'sifaris_id') ? 's.sifaris_id' : 's.id') . " AS kod, COALESCE(sr.ad,'') AS surucu
        FROM surucu_isler i LEFT JOIN sifarisler s ON s.id=i.sifaris_id LEFT JOIN surucular sr ON sr.id=i.surucu_id
        WHERE i.status='bitdi' ORDER BY i.bitme DESC, i.id DESC LIMIT " . (int)$limit);
}

/** Sifarişlərin toz boya tapşırıqları: aktiv = götürülməyi gözləyir, icrada = toz boyadadır */
function si_toz_tasks(mysqli $c): array {
    if (!tk_ensure($c)) return [];
    $nm = d_col($c, 'sifarisler', 'custom_product_name') ? 's.custom_product_name' : "''";
    return d_rows($c, "SELECT t.id, t.status, t.baslama, t.icraci, t.sifaris_id AS oid, " . (d_col($c, 'sifarisler', 'sifaris_id') ? 's.sifaris_id' : 's.id') . " AS kod,
        " . (d_col($c, 'sifarisler', 'musteri_adi') ? 's.musteri_adi' : "''") . " AS musteri, $nm AS ad, COALESCE(u.login,'') AS icraci_ad
        FROM sifaris_tapshiriq t JOIN sifarisler s ON s.id=t.sifaris_id LEFT JOIN users u ON u.id=t.icraci
        WHERE t.nov='metal_toz_boya' AND t.status IN ('aktiv','icrada') ORDER BY t.id ASC");
}
