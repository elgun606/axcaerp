<?php
/** giris_foto_gor.php - admin/işçi girişi şəkilləri. ?id=N şəkli göstərir, ?liste=1 son girişləri siyahılayır (yalnız staff). */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
$conn->query("CREATE TABLE IF NOT EXISTS isci_giris_foto (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, giris_id INT NULL, yol VARCHAR(255) NOT NULL, created_at DATETIME NOT NULL, KEY (user_id), KEY (created_at)) DEFAULT CHARSET=utf8mb4");
if (isset($_GET['id'])) {
    $r = d_one($conn, 'SELECT yol FROM isci_giris_foto WHERE id=' . (int)$_GET['id']);
    $p = $r ? realpath(__DIR__ . '/' . $r['yol']) : false; $base = realpath(__DIR__ . '/uploads/giris');
    if (!$p || !$base || strpos($p, $base . DIRECTORY_SEPARATOR) !== 0 || !is_file($p)) { http_response_code(404); exit('tapılmadı'); }
    header('Content-Type: image/jpeg'); header('Cache-Control: private, max-age=3600'); readfile($p); exit;
}
$rows = d_rows($conn, "SELECT f.id, f.created_at, u.login FROM isci_giris_foto f LEFT JOIN users u ON u.id=f.user_id ORDER BY f.id DESC LIMIT 200");
axca_layout_start('İşə giriş şəkilləri', 'davamiyyet');
?>
<h1>İşə giriş şəkilləri</h1>
<div class="card" style="padding:0"><div class="scroll"><table class="rt"><thead><tr><th>Şəkil</th><th>İşçi</th><th>Tarix və saat</th></tr></thead><tbody>
<?php foreach ($rows as $r): ?>
<tr><td><a href="giris_foto_gor.php?id=<?= (int)$r['id'] ?>" target="_blank"><img src="giris_foto_gor.php?id=<?= (int)$r['id'] ?>" alt="" style="width:72px;height:72px;object-fit:cover;border-radius:8px"></a></td><td><b><?= axca_h((string)($r['login'] ?? '')) ?></b></td><td><?= axca_h((string)$r['created_at']) ?></td></tr>
<?php endforeach; if (!$rows): ?><tr><td colspan="3" class="muted" style="padding:14px">Hələ şəkilli giriş yoxdur.</td></tr><?php endif; ?>
</tbody></table></div></div>
<?php axca_layout_end(); ?>
