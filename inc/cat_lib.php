<?php
/**
 * inc/cat_lib.php - kateqoriya ayarları.
 * Köhnə `kateqoriyalar` cədvəli (id, ad, tip single|combo, combo_ids) dəyişmir.
 * Əlavə ayarlar yeni `kateqoriya_ayarlar` cədvəlindədir (aktiv, sıra, istehsal bölmələri).
 * Ayar yazılmamış kateqoriyalar köhnə qayda ilə (addakı açar sözlərlə) işləməyə davam edir.
 */
require_once __DIR__ . '/orders_lib.php';

/** İstehsal bölmələri: açar => [ad, formda açılan əlavə sahə var?] */
function cat_scope_defs(): array {
    return [
        'mdf'      => 'MDF',
        'metal'    => 'Metal',
        'laminant' => 'Laminant',
        'membran'  => 'Membran',
        'cnc'      => 'CNC',
        'suse'     => 'Şüşə / Güzgü',
        'shpon'    => 'Şpon',
    ];
}

function cat_ensure(mysqli $c): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    $q = $c->query("SHOW TABLES LIKE 'kateqoriya_ayarlar'");
    if ($q && $q->num_rows > 0) return $ok = true;
    return $ok = (bool)$c->query("CREATE TABLE IF NOT EXISTS kateqoriya_ayarlar (
        kateqoriya_id INT NOT NULL PRIMARY KEY,
        aktiv TINYINT(1) NOT NULL DEFAULT 1,
        sira INT NOT NULL DEFAULT 0,
        scopes VARCHAR(255) NULL,
        updated_at DATETIME NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function cat_has_col(mysqli $c, string $col): bool { return d_col($c, 'kateqoriyalar', $col); }

/** Köhnə qayda: addan bölmə çıxar. */
function cat_scopes_by_name(string $name): array {
    return wf_scopes_from_names([mb_strtolower($name, 'UTF-8')]);
}

/**
 * Bütün kateqoriyalar. Hər sətir: id, ad, tip, combo (id-lər), aktiv, sira, scopes (effektiv), explicit (ayar var?), orders (sifariş sayı)
 */
function cat_all(mysqli $c, bool $onlyActive = false): array {
    if (!d_table($c, 'kateqoriyalar')) return [];
    $hasTip = cat_has_col($c, 'tip'); $hasCombo = cat_has_col($c, 'combo_ids');
    $rows = d_rows($c, 'SELECT id, ad' . ($hasTip ? ', tip' : '') . ($hasCombo ? ', combo_ids' : '') . ' FROM kateqoriyalar');
    $set = [];
    if (cat_ensure($c)) foreach (d_rows($c, 'SELECT kateqoriya_id, aktiv, sira, scopes FROM kateqoriya_ayarlar') as $r) $set[(int)$r['kateqoriya_id']] = $r;
    $cnt = [];
    if (d_table($c, 'sifarisler') && d_col($c, 'sifarisler', 'kateqoriya_id')) {
        $del = d_col($c, 'sifarisler', 'deleted_at') ? ' WHERE deleted_at IS NULL' : '';
        foreach (d_rows($c, "SELECT kateqoriya_id AS k, COUNT(*) AS n FROM sifarisler$del GROUP BY kateqoriya_id") as $r)
            foreach (array_unique(array_filter(array_map('intval', explode(',', (string)$r['k'])))) as $id) $cnt[$id] = ($cnt[$id] ?? 0) + (int)$r['n'];
    }
    $out = []; $byId = [];
    foreach ($rows as $r) {
        $id = (int)$r['id'];
        $s = $set[$id] ?? null;
        $item = [
            'id' => $id, 'ad' => (string)$r['ad'],
            'tip' => ($hasTip && ($r['tip'] ?? '') === 'combo') ? 'combo' : 'single',
            'combo' => $hasCombo ? array_values(array_filter(array_map('intval', explode(',', (string)($r['combo_ids'] ?? ''))))) : [],
            'aktiv' => $s ? (int)$s['aktiv'] === 1 : true,
            'sira' => $s ? (int)$s['sira'] : 0,
            'explicit' => $s !== null && $s['scopes'] !== null,
            'own' => $s && $s['scopes'] !== null && $s['scopes'] !== '' ? array_values(array_filter(explode(',', (string)$s['scopes']))) : [],
            'orders' => $cnt[$id] ?? 0,
        ];
        $byId[$id] = $item;
    }
    foreach ($byId as $id => $it) {
        $sc = $it['explicit'] ? $it['own'] : cat_scopes_by_name($it['ad']);
        if ($it['tip'] === 'combo') foreach ($it['combo'] as $cid) if (isset($byId[$cid])) {
            $ch = $byId[$cid];
            $sc = array_merge($sc, $ch['explicit'] ? $ch['own'] : cat_scopes_by_name($ch['ad']));
        }
        $byId[$id]['scopes'] = array_values(array_unique($sc));
    }
    $out = array_values($byId);
    if ($onlyActive) $out = array_values(array_filter($out, fn($x) => $x['aktiv']));
    usort($out, function ($a, $b) { return [$a['sira'], mb_strtolower($a['ad'], 'UTF-8')] <=> [$b['sira'], mb_strtolower($b['ad'], 'UTF-8')]; });
    return $out;
}

/** Seçilmiş kateqoriya id-ləri üçün effektiv bölmələr (iş axını və forma sahələri üçün). */
function cat_scopes_for(mysqli $c, array $ids): array {
    $ids = array_filter(array_map('intval', $ids));
    if (!$ids) return [];
    $all = [];
    foreach (cat_all($c) as $x) $all[$x['id']] = $x;
    $sc = [];
    foreach ($ids as $id) if (isset($all[$id])) $sc = array_merge($sc, $all[$id]['scopes']);
    return array_values(array_unique($sc));
}
