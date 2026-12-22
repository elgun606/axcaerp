<?php
/** axca.az endirimləri: sa_get/sa_set('endirim') — [{id, sc: all|g|k, v, pct, ad, bas, son, on}] */
require_once __DIR__ . '/sayt_ayar_lib.php';

function en_all(mysqli $c): array {
    $o = [];
    foreach ((array)sa_get($c, 'endirim', []) as $x) {
        if (!is_array($x) || empty($x['id'])) continue;
        $o[] = ['id' => (string)$x['id'], 'sc' => in_array($x['sc'] ?? '', ['all', 'g', 'k'], true) ? (string)$x['sc'] : 'all', 'v' => (string)($x['v'] ?? ''),
            'pct' => (float)($x['pct'] ?? 0), 'ad' => (string)($x['ad'] ?? ''), 'bas' => (string)($x['bas'] ?? ''), 'son' => (string)($x['son'] ?? ''), 'on' => !empty($x['on'])];
    }
    return $o;
}
function en_save(mysqli $c, array $L): bool { return sa_set($c, 'endirim', array_values($L)); }
/** Sayta gedən: açıq və bitməmiş endirimlər (başlama tarixi gələcəkdə olanlar da — sayt tarixə özü baxır) */
function en_web(mysqli $c): array {
    $t = date('Y-m-d');
    return array_values(array_map(fn($x) => ['sc' => $x['sc'], 'v' => $x['v'], 'pct' => $x['pct'], 'ad' => $x['ad'], 'bas' => $x['bas'], 'son' => $x['son']],
        array_filter(en_all($c), fn($x) => $x['on'] && $x['pct'] > 0 && ($x['son'] === '' || $x['son'] >= $t))));
}
