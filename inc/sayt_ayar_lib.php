<?php
/** inc/sayt_ayar_lib.php - axca.az saytının ERP-dən idarə olunan sadə ayarları (açar => JSON dəyər), məs. ana səhifədə gizlədilən kateqoriyalar. */
function sa_ensure(mysqli $c): bool {
    static $ok = null; if ($ok !== null) return $ok;
    return $ok = (bool)$c->query("CREATE TABLE IF NOT EXISTS sayt_ayar (
        k VARCHAR(64) NOT NULL PRIMARY KEY,
        v MEDIUMTEXT NOT NULL,
        deyisdi DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
function sa_get(mysqli $c, string $k, $def = null) {
    if (!sa_ensure($c)) return $def;
    $st = $c->prepare('SELECT v FROM sayt_ayar WHERE k=?'); $st->bind_param('s', $k); $st->execute();
    $r = $st->get_result()->fetch_row(); $st->close();
    if (!$r) return $def; $v = json_decode((string)$r[0], true);
    return $v === null ? $def : $v;
}
function sa_set(mysqli $c, string $k, $v): bool {
    if (!sa_ensure($c)) return false;
    $j = json_encode($v, JSON_UNESCAPED_UNICODE);
    $st = $c->prepare('INSERT INTO sayt_ayar (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v=VALUES(v)'); $st->bind_param('ss', $k, $j);
    $ok = $st->execute(); $st->close(); return $ok;
}
/** Ana səhifədə gizlədilən kateqoriya id-ləri */
function sa_hidden_cats(mysqli $c): array { return array_values(array_filter(array_map('strval', (array)sa_get($c, 'gizli_kat', [])), fn($x) => preg_match('/^[\w-]{1,40}$/', $x))); }
