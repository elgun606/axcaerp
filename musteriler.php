<?php
/** musteriler.php - müştərilər: səviyyə (yeni/təkrar/daimi/VIP), sifariş sayı, ödənişlər, ballar. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/musteri_lib.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'yeni') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) { $_SESSION['mu_list_flash'] = [false, 'Sessiya yenilənib.']; header('Location: musteriler.php'); exit; }
    $tel9 = cu_key((string)($_POST['telefon'] ?? ''));
    $ad = mb_substr(trim((string)($_POST['ad'] ?? '')), 0, 160);
    if (strlen($tel9) !== 9 || !ctype_digit($tel9)) { $_SESSION['mu_list_flash'] = [false, 'Telefonu düzgün yazın (ən azı 9 rəqəm).']; header('Location: musteriler.php'); exit; }
    cu_ensure($conn);
    $st = $conn->prepare('INSERT INTO musteri_profil (tel9, ad, created_at) VALUES (?,?,NOW()) ON DUPLICATE KEY UPDATE ad = IF(ad IS NULL OR ad = "", VALUES(ad), ad)');
    $st->bind_param('ss', $tel9, $ad); $st->execute(); $st->close();
    header('Location: musteri.php?k=' . $tel9); exit;
}
$listFlash = $_SESSION['mu_list_flash'] ?? null; unset($_SESSION['mu_list_flash']);
$all = cu_all($conn); $tiers = cu_tiers($conn);
$q = trim((string)($_GET['q'] ?? '')); $tf = (int)($_GET['s'] ?? 0); $sort = in_array(($_GET['o'] ?? ''), ['say', 'tot', 'son', 'borc', 'ball'], true) ? (string)$_GET['o'] : 'son';
$cnt = []; foreach ($all as $x) $cnt[(int)$x['seviye']['id']] = ($cnt[(int)$x['seviye']['id']] ?? 0) + 1;
$rows = array_filter($all, function ($x) use ($q, $tf) {
    if ($tf > 0 && (int)$x['seviye']['id'] !== $tf) return false;
    if ($q === '') return true;
    return stripos($x['ad'], $q) !== false || strpos(preg_replace('/\D/', '', $x['telefon']), preg_replace('/\D/', '', $q) ?: '#') !== false;
});
usort($rows, fn($a, $b) => match ($sort) { 'say' => $b['say'] <=> $a['say'], 'tot' => $b['tot'] <=> $a['tot'], 'borc' => $b['qaliq'] <=> $a['qaliq'], 'ball' => $b['ballar'] <=> $a['ballar'], default => strcmp($b['son'], $a['son']) });
$unread = cu_unread_staff($conn);
$sumTot = array_sum(array_column($rows, 'tot')); $sumPaid = array_sum(array_column($rows, 'paid')); $sumLeft = array_sum(array_column($rows, 'qaliq'));
function mu_qs(array $o = []): string { $p = array_merge($_GET, $o); foreach ($p as $k => $v) if ($v === '' || $v === 0 || $v === '0') unset($p[$k]); return 'musteriler.php' . ($p ? '?' . http_build_query($p) : ''); }
axca_layout_start('Müştərilər', 'musteriler');
?>
<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap"><h1 style="margin:0">Müştərilər</h1>
  <a class="btn ghost" href="mesajlar.php" style="margin-left:auto"><i class="bi bi-chat-dots"></i> Mesajlar<?= $unread ? ' <b style="background:#c0392b;color:#fff;border-radius:99px;padding:1px 8px">' . $unread . '</b>' : '' ?></a>
  <a class="btn ghost" href="musteri_seviyyeler.php"><i class="bi bi-trophy"></i> Səviyyələr və ballar</a></div>
<div class="kpis" style="margin-top:12px">
  <div class="card kpi"><div class="l">Müştəri sayı</div><div class="v"><?= count($rows) ?></div></div>
  <div class="card kpi"><div class="l">Ümumi sifariş məbləği</div><div class="v"><?= axca_h(d_money($sumTot)) ?></div></div>
  <div class="card kpi"><div class="l">Ödənilən</div><div class="v"><?= axca_h(d_money($sumPaid)) ?></div></div>
  <div class="card kpi"><div class="l">Qalıq borc</div><div class="v"><?= axca_h(d_money($sumLeft)) ?></div></div>
</div>
<div class="filters" style="margin-top:10px">
  <a class="chip <?= $tf === 0 ? 'on' : '' ?>" href="<?= axca_h(mu_qs(['s' => ''])) ?>">Hamısı <b><?= count($all) ?></b></a>
  <?php foreach (array_reverse($tiers) as $t): ?><a class="chip <?= $tf === (int)$t['id'] ? 'on' : '' ?>" href="<?= axca_h(mu_qs(['s' => (int)$t['id']])) ?>"><span style="display:inline-block;width:9px;height:9px;border-radius:50%;background:<?= axca_h($t['reng']) ?>"></span> <?= axca_h($t['ad']) ?> <b><?= (int)($cnt[(int)$t['id']] ?? 0) ?></b></a><?php endforeach; ?>
</div>
<form method="get" class="card filterbar"><input type="search" name="q" value="<?= axca_h($q) ?>" placeholder="Ad və ya telefon…" class="grow"><?php if ($tf): ?><input type="hidden" name="s" value="<?= $tf ?>"><?php endif; ?>
  <select name="o" onchange="this.form.submit()" aria-label="Sıralama"><?php foreach (['son' => 'Son sifarişə görə', 'say' => 'Sifariş sayına görə', 'tot' => 'Məbləğə görə', 'borc' => 'Borca görə', 'ball' => 'Ballara görə'] as $k => $l): ?><option value="<?= $k ?>" <?= $sort === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select>
  <button class="btn" type="submit">Axtar</button></form>
<form method="post" class="card" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap;margin-top:10px">
  <input type="hidden" name="do" value="yeni"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>">
  <b style="width:100%">Yeni / köhnə müştəri əlavə et</b>
  <label>Ad, soyad<input class="inp" name="ad" placeholder="Məs: Əli Məmmədov"></label>
  <label>Telefon *<input class="inp" name="telefon" required inputmode="tel" placeholder="050 123 45 67"></label>
  <button class="btn" type="submit">Əlavə et və aç</button>
  <?php if ($listFlash): ?><span style="color:<?= $listFlash[0] ? '#16a34a' : '#dc2626' ?>"><?= axca_h($listFlash[1]) ?></span><?php endif; ?>
</form>
<div class="card" style="padding:0"><div class="scroll"><table class="rt"><thead><tr><th>Müştəri</th><th>Səviyyə</th><th class="n">Sifariş</th><th class="n">Cəmi məbləğ</th><th class="n">Ödənilən</th><th class="n">Qalıq</th><th class="n">Ballar</th><th>İlk / son sifariş</th></tr></thead><tbody>
<?php foreach ($rows as $x): $t = $x['seviye']; ?>
<tr class="clickable" onclick="location.href='musteri.php?k=<?= axca_h($x['tel9']) ?>'">
  <td data-l="Müştəri"><a href="musteri.php?k=<?= axca_h($x['tel9']) ?>"><b><?= axca_h($x['ad'] !== '' ? $x['ad'] : '—') ?></b></a><br><small class="muted"><?= axca_h($x['telefon']) ?></small></td>
  <td data-l="Səviyyə"><span class="pill" style="background:<?= axca_h($t['reng']) ?>;color:#fff"><?= axca_h($t['ad']) ?></span><?= (float)$t['endirim'] > 0 ? '<br><small class="muted">' . rtrim(rtrim(number_format((float)$t['endirim'], 2, '.', ''), '0'), '.') . '% endirim</small>' : '' ?></td>
  <td class="n" data-l="Sifariş"><b><?= (int)$x['say'] ?></b></td><td class="n" data-l="Cəmi"><?= axca_h(d_money($x['tot'])) ?></td><td class="n" data-l="Ödənilən"><?= axca_h(d_money($x['paid'])) ?></td>
  <td class="n" data-l="Qalıq"><b style="color:var(<?= $x['qaliq'] > 0.009 ? '--bad' : '--good' ?>)"><?= $x['qaliq'] > 0.009 ? axca_h(d_money($x['qaliq'])) : '✓' ?></b></td>
  <td class="n" data-l="Ballar"><?= (int)$x['ballar'] ?></td>
  <td data-l="Tarix"><small><?= axca_h(substr($x['ilk'], 0, 10)) ?><br><?= axca_h(substr($x['son'], 0, 10)) ?></small></td></tr>
<?php endforeach; if (!$rows): ?><tr><td colspan="8" class="muted" style="padding:20px;text-align:center">Müştəri tapılmadı.</td></tr><?php endif; ?></tbody></table></div></div>
<?php axca_layout_end();
