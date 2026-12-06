<?php
/** usta.php - usta kartı (admin): iş göstəriciləri, səhv sayı və dərəcəsi, bütün səhvlərin tarixçəsi (bazada həmişə qalır). */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/isemri_lib.php';
if (!in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true)) { http_response_code(403); axca_layout_start('Usta kartı', 'iepanel'); echo '<div class="card">Bu səhifə yalnız admin üçündür.</div>'; axca_layout_end(); exit; }
ie_ensure($conn);
$uid = (int)($_GET['id'] ?? 0); $gun = in_array((int)($_GET['gun'] ?? 0), [7, 30, 90, 365], true) ? (int)$_GET['gun'] : 0;
$users = tk_users($conn);
if ($uid <= 0 || !isset($users[$uid])) {
    axca_layout_start('Usta kartı', 'iepanel'); echo '<h1>Usta kartı</h1><div class="card" style="padding:0"><table class="rt"><thead><tr><th>İşçi</th><th class="n">Bitirdiyi iş (90 gün)</th><th class="n">Səhv (90 gün)</th><th>Dərəcə</th></tr></thead><tbody>';
    $rows = []; foreach ($users as $id => $u) { $st = ie_worker_stats($conn, (int)$id, 90); if ($st['done'] > 0 || $st['err'] > 0) $rows[] = [$id, $u, $st]; }
    usort($rows, fn($a, $b) => $b[2]['score'] <=> $a[2]['score']);
    foreach ($rows as [$id, $u, $st]) echo '<tr class="clickable" onclick="location.href=\'usta.php?id=' . (int)$id . '\'"><td data-l="İşçi"><a href="usta.php?id=' . (int)$id . '">' . axca_h($u['login']) . '</a></td><td class="n" data-l="İş">' . (int)$st['done'] . '</td><td class="n" data-l="Səhv">' . axca_h(ie_stats_line($st)) . '</td><td data-l="Dərəcə"><span class="pill" style="background:' . $st['level'][1] . ';color:#fff">' . axca_h($st['level'][0]) . '</span></td></tr>';
    if (!$rows) echo '<tr><td colspan="4" class="muted" style="padding:16px">Hələ məlumat yoxdur.</td></tr>';
    echo '</tbody></table></div>'; axca_layout_end(); exit;
}
$me = (int)($_SESSION['user_id'] ?? 0);
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && axca_csrf_ok($_POST['csrf'] ?? '') && ($_POST['act'] ?? '') === 'flag') { ie_problem_flag($conn, (int)($_POST['pid'] ?? 0), (int)($_POST['sehv'] ?? 0), (int)($_POST['cidd'] ?? 2)); header('Location: usta.php?id=' . $uid . ($gun ? '&gun=' . $gun : '')); exit; }
$name = (string)$users[$uid]['login'];
$periods = [7 => '7 gün', 30 => '30 gün', 90 => '90 gün', 0 => 'Bütün vaxt'];
$W = $gun > 0 ? " AND p.created_at >= DATE_SUB(NOW(), INTERVAL $gun DAY)" : '';
$st = ie_worker_stats($conn, $uid, $gun);
$list = d_rows($conn, "SELECT p.*, ru.login AS ruad, yu.login AS yad, c.ad AS src_ad, c.stansiya_id AS src_stn, h.ad AS hedef_ad, h.stansiya_id AS hedef_stn, s.sifaris_id AS kod FROM is_emri_problem p LEFT JOIN users ru ON ru.id=p.user_id LEFT JOIN users yu ON yu.id=p.yoxla_by LEFT JOIN sifaris_tapshiriq c ON c.id=p.tapshiriq_id LEFT JOIN sifaris_tapshiriq h ON h.id=p.hedef_id LEFT JOIN sifarisler s ON s.id=p.sifaris_id WHERE p.sehv_user=$uid AND p.hedef_id IS NOT NULL$W ORDER BY p.id DESC LIMIT 300");
$cl = [1 => '#65a30d', 2 => '#d97706', 3 => '#dc2626'];
axca_layout_start('Usta kartı: ' . $name, 'iepanel');
?>
<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><h1 style="margin:0">👷 <?= axca_h($name) ?></h1><span class="pill" style="background:<?= $st['level'][1] ?>;color:#fff;font-size:14px"><?= axca_h($st['level'][0]) ?></span>
  <span style="margin-left:auto;display:flex;gap:6px;flex-wrap:wrap"><a class="btn ghost" href="usta.php">Bütün ustalar</a><?php foreach ($periods as $d => $l): ?><a class="btn <?= $d === $gun ? '' : 'ghost' ?>" href="usta.php?id=<?= $uid ?>&gun=<?= $d ?>"><?= axca_h($l) ?></a><?php endforeach; ?></span></div>
<div class="kpis" style="margin-top:12px">
  <div class="card kpi"><div class="l">Bitirdiyi iş</div><div class="v"><?= (int)$st['done'] ?></div></div>
  <div class="card kpi"><div class="l">Təsdiqlənmiş səhv</div><div class="v" style="color:var(<?= $st['err'] ? '--bad' : '--good' ?>)"><?= (int)$st['err'] ?></div></div>
  <div class="card kpi"><div class="l">Ağır / Orta / Yüngül</div><div class="v"><span style="color:<?= $cl[3] ?>"><?= (int)$st['by'][3] ?></span> / <span style="color:<?= $cl[2] ?>"><?= (int)$st['by'][2] ?></span> / <span style="color:<?= $cl[1] ?>"><?= (int)$st['by'][1] ?></span></div></div>
  <div class="card kpi"><div class="l">Səhv faizi (səhv / bitən iş)</div><div class="v">% <?= axca_h((string)$st['rate']) ?></div></div>
  <div class="card kpi"><div class="l">Düzəliş üçün itən vaxt</div><div class="v" style="font-size:18px"><?= $st['rework'] > 0 ? axca_h(ie_dur((int)$st['rework'])) : '—' ?></div></div>
  <div class="card kpi"><div class="l">Rədd olunan bildiriş</div><div class="v"><?= (int)$st['redd'] ?></div></div>
</div>
<div class="muted" style="font-size:13px;margin-top:6px">Səhv = bu işçinin bitirdiyi mərhələdə, növbəti mərhələnin bildirdiyi və işçinin (və ya admin) təsdiqlədiyi qüsur. «Qüsur yoxdur» deyilən bildirişlər səhv sayılmır. Düzəliş edilsə də qeyd bazada qalır.</div>
<section class="card" style="margin-top:12px;padding:0"><h3 style="margin:14px">Səhvlərin tarixçəsi (<?= count($list) ?>)</h3><div class="scroll"><table class="rt"><thead><tr><th>Tarix</th><th>Sifariş / mərhələ</th><th>Problem</th><th>Bildirən</th><th>Dərəcə</th><th>Nəticə</th><th></th></tr></thead><tbody>
<?php foreach ($list as $p): $pim = json_decode((string)$p['sekiller'], true) ?: []; $cd = (int)$p['ciddilik']; ?>
<tr><td data-l="Tarix"><?= axca_h(o_dt((string)$p['created_at'])) ?></td>
<td data-l="Sifariş"><a href="sifaris_bax.php?id=<?= (int)$p['sifaris_id'] ?>"><?= axca_h($p['kod'] ?? '') ?></a><br><b><?= axca_h($p['hedef_ad'] ?? '') ?></b><?= (int)$p['hedef_stn'] > 0 ? '<br><small class="muted">' . axca_h(st_name($conn, (int)$p['hedef_stn'])) . '</small>' : '' ?></td>
<td data-l="Problem"><?= axca_h(ie_types()[$p['novu']] ?? '') ?><?= trim((string)$p['qeyd']) !== '' ? '<br><small>' . nl2br(axca_h($p['qeyd'])) . '</small>' : '' ?><?php foreach ($pim as $pi): $pu = 'uploads/problem/' . rawurlencode(basename((string)$pi)); ?> <a href="<?= axca_h($pu) ?>" target="_blank" rel="noopener"><img src="<?= axca_h($pu) ?>" alt="" style="width:38px;height:38px;object-fit:cover;border-radius:6px;vertical-align:middle"></a><?php endforeach; ?></td>
<td data-l="Bildirən"><?= axca_h($p['ruad'] ?? '') ?><br><small class="muted"><?= axca_h($p['src_ad'] ?? '') ?></small></td>
<td data-l="Dərəcə"><span class="pill" style="background:<?= $cl[$cd] ?? '#d97706' ?>;color:#fff"><?= axca_h(ie_cidd()[$cd] ?? 'Orta') ?></span></td>
<td data-l="Nəticə"><?= axca_h(ie_state_text($p)) ?><?= (string)$p['sehv'] === '1' ? '<br><b style="color:#c0392b">Səhv sayılır</b>' : ((string)$p['sehv'] === '0' ? '<br><span class="muted">Səhv sayılmır</span>' : '<br><span class="muted">yoxlama gözlənir</span>') ?>
 <?= !empty($p['yoxla_at']) ? '<br><small class="muted">yoxladı: ' . axca_h($p['yad'] ?? '') . ' · ' . axca_h(o_dt((string)$p['yoxla_at'])) . '</small>' : '' ?><?= trim((string)($p['yoxla_qeyd'] ?? '')) !== '' ? '<br><small>' . axca_h($p['yoxla_qeyd']) . '</small>' : '' ?><?= !empty($p['hell_at']) ? '<br><small class="muted">düzəldi: ' . axca_h(o_dt((string)$p['hell_at'])) . ' · itən: ' . axca_h(ie_dur(max(0, (int)strtotime((string)$p['hell_at']) - (int)strtotime((string)$p['created_at'])))) . '</small>' : '' ?></td>
<td><form method="post" style="display:flex;gap:4px;flex-wrap:wrap"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="flag"><input type="hidden" name="pid" value="<?= (int)$p['id'] ?>">
  <select class="inp" name="cidd" style="width:auto"><?php foreach (ie_cidd() as $k => $l): ?><option value="<?= $k ?>" <?= $k === $cd ? 'selected' : '' ?>><?= axca_h($l) ?></option><?php endforeach; ?></select>
  <select class="inp" name="sehv" style="width:auto"><option value="1" <?= (string)$p['sehv'] === '1' ? 'selected' : '' ?>>Səhv sayılsın</option><option value="0" <?= (string)$p['sehv'] === '0' ? 'selected' : '' ?>>Sayılmasın</option></select><button class="btn ghost" type="submit">Saxla</button></form></td></tr>
<?php endforeach; if (!$list): ?><tr><td colspan="7" class="muted" style="padding:16px">Bu dövrdə səhv qeydi yoxdur.</td></tr><?php endif; ?></tbody></table></div></section>
<?php axca_layout_end();
