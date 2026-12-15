<?php
declare(strict_types=1);
/**
 * eskiz_bax.php - işçi üçün eskizin 3D baxışı: ?id=SİFARİŞ_ID[&v=VARIANT]
 * Şkaf Cızım tətbiqini baxış rejimində (fırlat, yaxınlaşdır, heç nə dəyişmir) açan linkə yönəldir.
 * Asistent eskiz siyahısında bu qısa linki verir; açar (token) burada hesablanır.
 */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/orders_lib.php';
require_once __DIR__ . '/inc/skaf_lib.php';
$id = (int)($_GET['id'] ?? 0); $no = max(0, (int)($_GET['v'] ?? 0));
$o = $id > 0 ? sk_order_row($conn, $id) : [];
if (!$o) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo 'Sifariş tapılmadı və ya silinib.'; exit; }
header('Cache-Control: no-store');
header('Location: ' . sk_view_url($id, $o['code'], $no, true), true, 302);
