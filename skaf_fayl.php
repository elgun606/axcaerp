<?php
declare(strict_types=1);
/** skaf_fayl.php?id= - Şkaf Cızımdan gələn PDF-i göstərir (yalnız işçilər). */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/skaf_lib.php';
sk_ensure($conn);
$fid = (int)($_GET['id'] ?? 0);
$f = $fid > 0 ? d_one($conn, "SELECT * FROM skaf_fayllar WHERE id=$fid LIMIT 1") : [];
$path = $f ? sk_dir() . basename((string)$f['fayl']) : '';
if (!$f || !is_file($path)) { http_response_code(404); echo 'Fayl tapılmadı'; exit; }
$name = (SK_FILE_KINDS[$f['novu']] ?? 'Fayl') . ' ' . $f['sifaris_id'] . '.pdf';
header('Content-Type: application/pdf');
header('Content-Length: ' . filesize($path));
header("Content-Disposition: inline; filename*=UTF-8''" . rawurlencode($name));
header('Cache-Control: private, no-store');
readfile($path);
