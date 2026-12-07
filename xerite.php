<?php
/** xerite.php - konumu olan sifarişlər xəritədə (OpenStreetMap / Leaflet, açar tələb etmir) və fabrikdən məsafə. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/orders_lib.php';
require_once __DIR__ . '/inc/konum_lib.php';
$fab = kn_fabrik();
$rows = [];
if (d_col($conn, 'sifarisler', 'konum_lat')) {
    $rows = d_rows($conn, "SELECT id, sifaris_id, musteri_adi, telefon, konum_lat, konum_lng, konum_tarix FROM sifarisler WHERE konum_lat IS NOT NULL AND konum_lng IS NOT NULL ORDER BY konum_tarix DESC LIMIT 300");
}
$pts = [];
foreach ($rows as $r) {
    $km = kn_order_km($r);
    $pts[] = ['la' => (float)$r['konum_lat'], 'ln' => (float)$r['konum_lng'], 'kod' => (string)$r['sifaris_id'], 'ad' => (string)$r['musteri_adi'], 'km' => $km, 'id' => (int)$r['id']];
}
axca_layout_start('Sifarişlər xəritədə', 'xerite');
?>
<h1>Sifarişlər xəritədə</h1>
<?php if (!$fab['ok']): ?>
<div class="card" style="border-left:4px solid #f59e0b;margin-bottom:12px"><b>Fabrikin koordinatı qurulmayıb.</b> Serverdə <code>config.local.php</code>-yə <code>'FABRIK_LAT'</code> və <code>'FABRIK_LNG'</code> yazın. Onda məsafələr hesablanacaq.</div>
<?php endif; ?>
<div class="muted" style="margin-bottom:10px"><?= count($pts) ?> sifarişin konumu var. Konum müştəri izləmə səhifəsindən göndərilir.</div>
<div id="map" style="height:560px;border-radius:12px;border:1px solid #e5e7eb"></div>
<?php if ($pts): ?>
<div class="card" style="padding:0;margin-top:12px"><div class="scroll"><table class="rt"><thead><tr><th>Sifariş</th><th>Müştəri</th><th class="n">Fabrikdən (km)</th><th>Konum tarixi</th></tr></thead><tbody>
<?php foreach ($rows as $i => $r): $km = $pts[$i]['km']; ?>
<tr><td><a href="sifaris_bax.php?id=<?= (int)$r['id'] ?>"><b><?= axca_h((string)$r['sifaris_id']) ?></b></a></td><td><?= axca_h((string)$r['musteri_adi']) ?></td><td class="n"><?= $km === null ? '—' : number_format($km, 2, '.', ' ') ?></td><td><?= axca_h(substr((string)$r['konum_tarix'], 0, 16)) ?></td></tr>
<?php endforeach; ?></tbody></table></div></div>
<?php endif; ?>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
(function(){
  var pts = <?= json_encode($pts, JSON_UNESCAPED_UNICODE) ?>;
  var fab = <?= json_encode($fab['ok'] ? ['la' => $fab['lat'], 'ln' => $fab['lng']] : null) ?>;
  var c = fab ? [fab.la, fab.ln] : (pts.length ? [pts[0].la, pts[0].ln] : [40.4093, 49.8671]);
  var m = L.map('map').setView(c, 12);
  L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {maxZoom: 19, attribution: '&copy; OpenStreetMap'}).addTo(m);
  if (fab) L.marker([fab.la, fab.ln]).addTo(m).bindPopup('<b>Fabrik</b>');
  var b = [];
  pts.forEach(function(p){
    var t = '<b>' + p.kod + '</b><br>' + p.ad + (p.km !== null ? '<br>Fabrikdən: ' + p.km.toFixed(2) + ' km' : '');
    L.marker([p.la, p.ln]).addTo(m).bindPopup(t); b.push([p.la, p.ln]);
  });
  if (b.length > 1) m.fitBounds(b, {padding: [30, 30]});
})();
</script>
<?php axca_layout_end(); ?>
