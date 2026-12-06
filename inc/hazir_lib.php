<?php
declare(strict_types=1);
/** inc/hazir_lib.php - hazır məhsullar (hazır məhsul stoku, anbarlar üzrə, rezerv, köçürmə, tarixçə). Köhnə cədvəllər: products, product_stock, product_history, anbarlar, product_reservations. */
require_once __DIR__ . '/dash_lib.php';

function hz_ensure(mysqli $c): void {
    static $d = false; if ($d) return; $d = true;
    $c->query("CREATE TABLE IF NOT EXISTS anbarlar (id INT AUTO_INCREMENT PRIMARY KEY, ad VARCHAR(120) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS products (id INT AUTO_INCREMENT PRIMARY KEY, ad VARCHAR(190) NOT NULL, kod VARCHAR(80) NULL, kateqoriya_id INT NULL, qiymet DECIMAL(12,2) NOT NULL DEFAULT 0, sekil VARCHAR(255) NULL, en DECIMAL(10,2) NULL, derinlik DECIMAL(10,2) NULL, hundurluk DECIMAL(10,2) NULL, metal_rengi VARCHAR(80) NULL, laminant_rengi VARCHAR(80) NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS product_stock (id INT AUTO_INCREMENT PRIMARY KEY, product_id INT NOT NULL, anbar_id INT NOT NULL DEFAULT 1, say INT NOT NULL DEFAULT 0, KEY (product_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS product_history (id INT AUTO_INCREMENT PRIMARY KEY, product_id INT NOT NULL, anbar_id INT NULL, miqdar INT NOT NULL DEFAULT 0, tip VARCHAR(20) NULL, qeyd VARCHAR(255) NULL, tarix DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY (product_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $c->query("CREATE TABLE IF NOT EXISTS product_reservations (id INT AUTO_INCREMENT PRIMARY KEY, order_id INT NOT NULL, product_id INT NOT NULL, anbar_id INT NOT NULL, qty INT NOT NULL, state ENUM('reserved','picked','delivered','cancelled') NOT NULL DEFAULT 'reserved', created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, KEY idx_prod_anbar_state (product_id, anbar_id, state), KEY idx_order (order_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    foreach (['en' => 'DECIMAL(10,2) NULL', 'derinlik' => 'DECIMAL(10,2) NULL', 'hundurluk' => 'DECIMAL(10,2) NULL', 'metal_rengi' => 'VARCHAR(80) NULL', 'laminant_rengi' => 'VARCHAR(80) NULL', 'kod' => 'VARCHAR(80) NULL', 'sekil' => 'VARCHAR(255) NULL'] as $col => $def)
        if (!d_col($c, 'products', $col)) $c->query("ALTER TABLE products ADD COLUMN $col $def");
    if (!d_col($c, 'products', 'arxiv')) $c->query("ALTER TABLE products ADD COLUMN arxiv TINYINT(1) NOT NULL DEFAULT 0");
    if (!d_col($c, 'product_history', 'tarix')) $c->query("ALTER TABLE product_history ADD COLUMN tarix DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP");
    if (!(int)(d_one($c, 'SELECT COUNT(*) n FROM anbarlar')['n'] ?? 0)) $c->query("INSERT INTO anbarlar (ad) VALUES ('Əsas anbar')");
}
function hz_anbarlar(mysqli $c): array { $o = []; foreach (d_rows($c, 'SELECT id, ad FROM anbarlar ORDER BY id') as $r) $o[(int)$r['id']] = (string)$r['ad']; return $o; }
/** [product_id => [anbar_id => say]] */
function hz_stock(mysqli $c): array { $o = []; foreach (d_rows($c, 'SELECT product_id, anbar_id, SUM(say) s FROM product_stock GROUP BY product_id, anbar_id') as $r) $o[(int)$r['product_id']][(int)$r['anbar_id']] = (int)$r['s']; return $o; }
/** [product_id => rezerv olunmuş say] (sifarişlər üçün) */
function hz_reserved(mysqli $c): array { $o = []; foreach (d_rows($c, "SELECT product_id, SUM(qty) q FROM product_reservations WHERE state='reserved' GROUP BY product_id") as $r) $o[(int)$r['product_id']] = (int)$r['q']; return $o; }
function hz_hist(mysqli $c, int $pid, int $aid, int $q, string $tip, string $qeyd): void {
    $st = $c->prepare('INSERT INTO product_history (product_id, anbar_id, miqdar, tip, qeyd) VALUES (?,?,?,?,?)'); if (!$st) return;
    $st->bind_param('iiiss', $pid, $aid, $q, $tip, $qeyd); $st->execute(); $st->close();
}
/** Anbarda qalığı dəyiş: giris (+), cixis (-), sayim (qalığı təyin et). */
function hz_adjust(mysqli $c, int $pid, int $aid, string $tip, int $q, string $qeyd): array {
    if ($pid <= 0 || $aid <= 0) return [false, 'Məhsul və anbar seçin.'];
    if ($q < 0 || ($q === 0 && $tip !== 'sayim')) return [false, 'Miqdarı yazın.'];
    $c->begin_transaction();
    try {
        $r = d_one($c, "SELECT id, say FROM product_stock WHERE product_id=$pid AND anbar_id=$aid LIMIT 1 FOR UPDATE");
        $cur = (int)($r['say'] ?? 0);
        $new = match ($tip) { 'giris' => $cur + $q, 'cixis' => $cur - $q, default => $q };
        if ($new < 0) { $c->rollback(); return [false, 'Anbarda kifayət qədər yoxdur (' . $cur . ').']; }
        if ($r) $c->query("UPDATE product_stock SET say=$new WHERE id=" . (int)$r['id']); else $c->query("INSERT INTO product_stock (product_id, anbar_id, say) VALUES ($pid, $aid, $new)");
        $d = $new - $cur; if ($d !== 0) hz_hist($c, $pid, $aid, $d, $d > 0 ? 'artim' : 'azalma', $qeyd !== '' ? $qeyd : ($tip === 'sayim' ? 'Sayım' : 'Əl ilə'));
        $c->commit(); return [true, 'Qalıq: ' . $cur . ' → ' . $new];
    } catch (Throwable $e) { $c->rollback(); return [false, 'Xəta: ' . $e->getMessage()]; }
}
function hz_transfer(mysqli $c, int $pid, int $from, int $to, int $q): array {
    if ($from === $to) return [false, 'Eyni anbar seçilib.']; if ($q <= 0) return [false, 'Miqdarı yazın.'];
    $c->begin_transaction();
    try {
        $r = d_one($c, "SELECT id, say FROM product_stock WHERE product_id=$pid AND anbar_id=$from LIMIT 1 FOR UPDATE");
        if (!$r || (int)$r['say'] < $q) { $c->rollback(); return [false, 'Çıxış anbarında kifayət qədər yoxdur (' . (int)($r['say'] ?? 0) . ').']; }
        $c->query("UPDATE product_stock SET say=say-$q WHERE id=" . (int)$r['id']);
        $t = d_one($c, "SELECT id FROM product_stock WHERE product_id=$pid AND anbar_id=$to LIMIT 1 FOR UPDATE");
        if ($t) $c->query("UPDATE product_stock SET say=say+$q WHERE id=" . (int)$t['id']); else $c->query("INSERT INTO product_stock (product_id, anbar_id, say) VALUES ($pid, $to, $q)");
        hz_hist($c, $pid, $from, -$q, 'kocurme', 'Anbardan çıxarıldı'); hz_hist($c, $pid, $to, $q, 'kocurme', 'Anbara daxil edildi');
        $c->commit(); return [true, $q . ' ədəd köçürüldü.'];
    } catch (Throwable $e) { $c->rollback(); return [false, 'Xəta: ' . $e->getMessage()]; }
}
