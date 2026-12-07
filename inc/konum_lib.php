<?php
/** Konum köməkçiləri: fabrik koordinatı (config.local.php: FABRIK_LAT, FABRIK_LNG) və düz xətt məsafəsi (km). Pulsuz, xarici API yoxdur. */
function kn_fabrik(): array {
    static $c = null; if ($c !== null) return $c;
    $f = []; $p = dirname(__DIR__) . '/config.local.php';
    if (is_file($p)) { $t = include $p; if (is_array($t)) $f = $t; }
    $la = (float)($f['FABRIK_LAT'] ?? getenv('AXCA_FABRIK_LAT') ?: 0); $ln = (float)($f['FABRIK_LNG'] ?? getenv('AXCA_FABRIK_LNG') ?: 0);
    return $c = ['lat' => $la, 'lng' => $ln, 'ok' => abs($la) > 0.0001 && abs($ln) > 0.0001];
}
/** İki nöqtə arası kuşvari düz xətt məsafəsi (km, haversine). */
function kn_km(float $la1, float $ln1, float $la2, float $ln2): float {
    $r = 6371.0; $dLa = deg2rad($la2 - $la1); $dLn = deg2rad($ln2 - $ln1);
    $a = sin($dLa / 2) ** 2 + cos(deg2rad($la1)) * cos(deg2rad($la2)) * sin($dLn / 2) ** 2;
    return round(2 * $r * asin(min(1, sqrt($a))), 2);
}
/** Sifarişin fabrikdən məsafəsi (km) və ya null. */
function kn_order_km(array $o): ?float {
    $f = kn_fabrik(); if (!$f['ok'] || empty($o['konum_lat']) || empty($o['konum_lng'])) return null;
    return kn_km($f['lat'], $f['lng'], (float)$o['konum_lat'], (float)$o['konum_lng']);
}
