<?php
/** mesajlar.php - müştərilərdən gələn sistem daxili mesajlar (müştəri öz hesabından yazır), cavab vermək. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/musteri_lib.php';
cu_ensure($conn);
$k = preg_replace('/\D/', '', (string)($_GET['k'] ?? ($_POST['k'] ?? '')));
$login = (string)($_SESSION['login'] ?? '');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $k !== '' && axca_csrf_ok($_POST['csrf'] ?? '')) {
    cu_msg_add($conn, $k, 'biz', (string)($_POST['metn'] ?? ''), (int)($_POST['sifaris_id'] ?? 0), $login);
    header('Location: mesajlar.php?k=' . $k . '#son'); exit;
}
$all = cu_all($conn);
$conv = d_rows($conn, "SELECT tel9, COUNT(*) AS say, SUM(kim='musteri' AND oxundu=0) AS yeni, MAX(id) AS last_id, MAX(created_at) AS last_at FROM musteri_mesaj GROUP BY tel9 ORDER BY (SUM(kim='musteri' AND oxundu=0)>0) DESC, MAX(id) DESC LIMIT 200");
$cur = $k !== '' ? ($all[$k] ?? null) : null; $thread = [];
if ($k !== '') {
    $conn->query("UPDATE musteri_mesaj SET oxundu=1 WHERE tel9='" . $conn->real_escape_string($k) . "' AND kim='musteri'");
    $thread = d_rows($conn, "SELECT * FROM musteri_mesaj WHERE tel9='" . $conn->real_escape_string($k) . "' ORDER BY id ASC LIMIT 300");
}
$codeOf = []; if ($cur) foreach ($cur['orders'] as $o) $codeOf[(int)$o['id']] = $o['kod'];
axca_layout_start('Mesajlar', 'mesajlar');
?>
<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap"><h1 style="margin:0">Müştəri mesajları</h1><a class="btn ghost" href="musteriler.php" style="margin-left:auto"><i class="bi bi-people"></i> Müştərilər</a></div>
<div style="display:grid;grid-template-columns:minmax(260px,340px) 1fr;gap:12px;margin-top:12px;align-items:start" class="msgwrap">
<section class="card" style="padding:0"><?php if (!$conv): ?><div class="muted" style="padding:16px">Hələ mesaj yoxdur. Müştərilər öz hesabından yazanda burada görünəcək.</div><?php endif; ?>
<?php foreach ($conv as $cv): $m = $all[$cv['tel9']] ?? null; $last = d_one($conn, 'SELECT metn, kim FROM musteri_mesaj WHERE id=' . (int)$cv['last_id']); ?>
  <a href="mesajlar.php?k=<?= axca_h($cv['tel9']) ?>" style="display:block;padding:12px 14px;border-bottom:1px solid var(--border);text-decoration:none;color:inherit;<?= $k === $cv['tel9'] ? 'background:#e8f0fe' : '' ?>">
    <div style="display:flex;gap:8px;align-items:center"><b><?= axca_h($m ? ($m['ad'] ?: $m['telefon']) : $cv['tel9']) ?></b><?php if ($m): ?><span class="pill" style="background:<?= axca_h($m['seviye']['reng']) ?>;color:#fff;font-size:11px"><?= axca_h($m['seviye']['ad']) ?></span><?php endif; ?>
    <?= (int)$cv['yeni'] ? '<b style="margin-left:auto;background:#c0392b;color:#fff;border-radius:99px;padding:1px 8px;font-size:12px">' . (int)$cv['yeni'] . '</b>' : '<small class="muted" style="margin-left:auto">' . axca_h(substr((string)$cv['last_at'], 5, 11)) . '</small>' ?></div>
    <small class="muted"><?= $last && $last['kim'] === 'biz' ? 'Siz: ' : '' ?><?= axca_h(mb_strimwidth((string)($last['metn'] ?? ''), 0, 70, '…')) ?></small></a>
<?php endforeach; ?></section>
<section class="card"><?php if (!$cur): ?><div class="muted"><?= $k !== '' ? 'Müştəri tapılmadı.' : 'Söhbəti açmaq üçün soldan müştərini seçin.' ?></div><?php else: ?>
  <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:10px"><h3 style="margin:0"><a href="musteri.php?k=<?= axca_h($k) ?>"><?= axca_h($cur['ad'] ?: $cur['telefon']) ?></a></h3><small class="muted"><?= axca_h($cur['telefon']) ?> · <?= (int)$cur['say'] ?> sifariş</small>
    <span class="pill" style="background:<?= axca_h($cur['seviye']['reng']) ?>;color:#fff"><?= axca_h($cur['seviye']['ad']) ?></span></div>
  <div style="max-height:55vh;overflow:auto;display:flex;flex-direction:column;gap:8px;padding:4px">
  <?php foreach ($thread as $m): $mine = $m['kim'] === 'biz'; ?>
    <div style="align-self:<?= $mine ? 'flex-end' : 'flex-start' ?>;max-width:80%;background:<?= $mine ? '#dbeafe' : '#f1f5f9' ?>;padding:8px 12px;border-radius:12px">
      <?php if ((int)$m['sifaris_id'] > 0): ?><small><a href="sifaris_bax.php?id=<?= (int)$m['sifaris_id'] ?>">📦 Sifariş <?= axca_h($codeOf[(int)$m['sifaris_id']] ?? $m['sifaris_id']) ?></a></small><br><?php endif; ?>
      <?= nl2br(axca_h($m['metn'])) ?><br><small class="muted"><?= axca_h(substr((string)$m['created_at'], 0, 16)) ?><?= $mine && $m['user_login'] !== '' ? ' · ' . axca_h($m['user_login']) : '' ?><?= $mine ? ($m['oxundu'] ? ' · ✓ oxunub' : '') : '' ?></small></div>
  <?php endforeach; ?><span id="son"></span></div>
  <form method="post" style="margin-top:12px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="k" value="<?= axca_h($k) ?>">
    <select class="inp" name="sifaris_id" style="margin-bottom:6px"><option value="0">Ümumi</option><?php foreach ($cur['orders'] as $o): ?><option value="<?= (int)$o['id'] ?>">Sifariş <?= axca_h($o['kod']) ?></option><?php endforeach; ?></select>
    <textarea class="inp" name="metn" rows="3" style="width:100%" placeholder="Cavabınız…" required></textarea><button class="btn" style="margin-top:8px" type="submit"><i class="bi bi-send"></i> Göndər</button></form>
<?php endif; ?></section></div>
<style>@media(max-width:800px){.msgwrap{grid-template-columns:1fr!important}}</style>
<?php axca_layout_end();
