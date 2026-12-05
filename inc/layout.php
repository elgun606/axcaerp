<?php
/** Ortaq səhifə çərçivəsi: yuxarı menyu. Yeni modul əlavə olunanda $AXCA_NAV-a bir sətir əlavə edin. */
function axca_h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function axca_layout_start(string $title, string $active = ''): void {
    $nav = [
        'dashboard' => ['admin.php',  'Dashboard'],
        'profil'    => ['profil.php', 'Profil'],
    ];
    $login = (string)($_SESSION['login'] ?? '');
    ?><!DOCTYPE html>
<html lang="az"><head><meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= axca_h($title) ?> · AXCA</title>
<link rel="stylesheet" href="assets/app.css">
</head><body>
<div class="topbar">
  <span class="brand">AXCA</span>
  <?php foreach ($nav as $k => [$href, $label]): ?>
    <a href="<?= axca_h($href) ?>" class="<?= $k === $active ? 'active' : '' ?>"><?= axca_h($label) ?></a>
  <?php endforeach; ?>
  <span class="sp"></span>
  <span style="font-size:13px;color:#cdd6e6"><?= axca_h($login) ?></span>
  <a href="logout.php">Çıxış</a>
</div>
<div class="wrap">
<?php
}

function axca_layout_end(): void {
    echo "</div></body></html>";
}
