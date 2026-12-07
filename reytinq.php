<?php
/** reytinq.php - Ustaların aylıq reytinqi: ən çox iş / ən məsuliyyətli / ən səhvsiz / ayın ustası + mükafat (admin). */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/reytinq_lib.php';
if (!in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true)) { http_response_code(403); axca_layout_start('Usta reytinqi', 'reytinq'); echo '<div class="card">Bu səhifə yalnız admin üçündür.</div>'; axca_layout_end(); exit; }
rt_ensure($conn);
$me = (int)($_SESSION['user_id'] ?? 0);
$ym = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['ay'] ?? '')) ? (string)$_GET['ay'] : date('Y-m');
function rt_back(string $ym, bool $ok, string $m): void { $_SESSION['rt_flash'] = [$ok, $m]; header('Location: reytinq.php?ay=' . $ym); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) rt_back($ym, false, 'Sessiya xətası, səhifəni yeniləyin.');
    $do = (string)($_POST['do'] ?? ''); $uid = (int)($_POST['uid'] ?? 0); $users = tk_users($conn);
    if ($do === 'bal') {
        $bal = max(-10, min(10, (int)($_POST['bal'] ?? 0))); $q = mb_substr(trim((string)($_POST['qeyd'] ?? '')), 0, 200);
        if (!isset($users[$uid]) || $bal === 0) rt_back($ym, false, 'İşçi seçin və 0-dan fərqli bal yazın (-10 … +10).');
        $st = $conn->prepare('INSERT INTO usta_bal (user_id, ym, bal, qeyd, created_by, created_at) VALUES (?,?,?,?,?,NOW())'); $st->bind_param('isisi', $uid, $ym, $bal, $q, $me); $st->execute(); $st->close();
        rt_back($ym, true, $users[$uid]['login'] . ': ' . ($bal > 0 ? '+' : '') . $bal . ' bal əlavə olundu.');
    }
    if ($do === 'bal_del') { $conn->query('DELETE FROM usta_bal WHERE id=' . (int)($_POST['id'] ?? 0) . " AND ym='" . $conn->real_escape_string($ym) . "'"); rt_back($ym, true, 'Bal silindi.'); }
    if ($do === 'award') {
        $nov = (string)($_POST['nov'] ?? ''); $mb = max(0, round((float)str_replace(',', '.', (string)($_POST['mebleg'] ?? '0')), 2)); $q = mb_substr(trim((string)($_POST['qeyd'] ?? '')), 0, 200);
        if (!isset(RT_NOV[$nov]) || !isset($users[$uid])) rt_back($ym, false, 'Qalib tapılmadı.');
        $st = $conn->prepare('INSERT INTO usta_mukafat (ym, nov, user_id, mebleg, qeyd, created_by, created_at) VALUES (?,?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE user_id=VALUES(user_id), mebleg=VALUES(mebleg), qeyd=VALUES(qeyd), created_by=VALUES(created_by), created_at=NOW()');
        $st->bind_param('ssidsi', $ym, $nov, $uid, $mb, $q, $me); $st->execute(); $st->close();
        tk_notify_ids($conn, [$uid], 'Mükafat: ' . RT_NOV[$nov] . ' (' . $ym . ')', 'Təbrik edirik! ' . $ym . ' ayı üçün «' . RT_NOV[$nov] . '» seçildiniz' . ($mb > 0 ? '. Mükafat: ' . number_format($mb, 2, '.', ' ') . ' AZN.' : '.'));
        rt_back($ym, true, 'Mükafat təsdiqləndi: ' . RT_NOV[$nov] . ' → ' . $users[$uid]['login'] . '.');
    }
    if ($do === 'award_del') { $conn->query("DELETE FROM usta_mukafat WHERE ym='" . $conn->real_escape_string($ym) . "' AND nov='" . $conn->real_escape_string((string)($_POST['nov'] ?? '')) . "'"); rt_back($ym, true, 'Mükafat ləğv edildi.'); }
    rt_back($ym, false, 'Əməliyyat tanınmadı.');
}
$flash = $_SESSION['rt_flash'] ?? null; unset($_SESSION['rt_flash']);
$R = rt_calc($conn, $ym); $rows = $R['rows']; $win = $R['win'];
$aw = []; foreach (d_rows($conn, "SELECT * FROM usta_mukafat WHERE ym='" . $conn->real_escape_string($ym) . "'") as $x) $aw[$x['nov']] = $x;
$bals = d_rows($conn, "SELECT b.*, u.login FROM usta_bal b LEFT JOIN users u ON u.id=b.user_id WHERE b.ym='" . $conn->real_escape_string($ym) . "' ORDER BY b.id DESC");
$tok = axca_csrf();
$aylar = ['01' => 'Yanvar', '02' => 'Fevral', '03' => 'Mart', '04' => 'Aprel', '05' => 'May', '06' => 'İyun', '07' => 'İyul', '08' => 'Avqust', '09' => 'Sentyabr', '10' => 'Oktyabr', '11' => 'Noyabr', '12' => 'Dekabr'];
$ayAd = ($aylar[substr($ym, 5, 2)] ?? '') . ' ' . substr($ym, 0, 4);
$icon = ['usta' => '🏆', 'is' => '💪', 'mes' => '🕘', 'sehvsiz' => '🎯']; $desc = ['usta' => 'Ümumi bal ən yüksək', 'is' => 'Ən çox tapşırıq bitirən', 'mes' => 'Gəlmə və vaxt intizamı', 'sehvsiz' => 'Ən az təsdiqlənmiş səhv'];
axca_layout_start('Usta reytinqi', 'reytinq');
?>
<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap"><h1 style="margin:0">🏆 Usta reytinqi</h1>
  <form method="get" style="display:flex;gap:6px;align-items:center;margin:0"><input class="inp" type="month" name="ay" value="<?= axca_h($ym) ?>" onchange="this.form.submit()"></form></div>
<div class="muted" style="margin:6px 0 12px;font-size:14px"><b><?= axca_h($ayAd) ?></b> üçün avtomatik hesablanır: <b>İş 40%</b> (bitirdiyi tapşırıq, köməkçi yarım sayılır) + <b>Məsuliyyət 30%</b> (gəlməmə və gecikmə) + <b>Səhvsizlik 30%</b> (təsdiqlənmiş səhvlər, ağır səhv çox salır) + sizin verdiyiniz əlavə bal. Qalib olmaq üçün ən azı <?= (int)$R['min'] ?> bitmiş iş lazımdır.</div>
<?php if ($flash): ?><div class="warn" style="background:<?= $flash[0] ? '#e8f7ee;color:#116b35;border-color:#9ad3b0' : '#fdecea;color:#7f1d1d;border-color:#f5b5b0' ?>"><?= axca_h($flash[1]) ?></div><?php endif; ?>

<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(250px,1fr));gap:12px;margin-bottom:14px">
<?php foreach (RT_NOV as $k => $lbl): $uid = (int)($win[$k] ?? 0); $r = $rows[$uid] ?? null; $a = $aw[$k] ?? null; ?>
  <div class="card" style="<?= $k === 'usta' ? 'border-color:#f2a600;background:#fff8e6' : '' ?>">
    <div style="font-size:13px" class="muted"><?= $icon[$k] ?> <?= axca_h($lbl) ?></div>
    <?php if ($r): ?>
      <div style="font-size:24px;font-weight:800;margin:4px 0"><?= axca_h($r['ad']) ?></div>
      <div class="muted" style="font-size:13px"><?= axca_h($desc[$k]) ?> · <?= $k === 'is' ? rtrim(rtrim(number_format($r['eff'], 1), '0'), '.') . ' iş' : ($k === 'mes' ? $r['s_mes'] . ' bal' : ($k === 'sehvsiz' ? $r['err'] . ' səhv' : $r['total'] . ' bal')) ?></div>
      <?php if ($a): ?>
        <div style="margin-top:8px;color:#116b35;font-weight:700">✔ Təsdiqlənib<?= (float)$a['mebleg'] > 0 ? ': ' . number_format((float)$a['mebleg'], 2, '.', ' ') . ' AZN' : '' ?><?= (int)$a['user_id'] !== $uid ? ' (' . axca_h(tk_users($conn)[(int)$a['user_id']]['login'] ?? '?') . ')' : '' ?></div>
        <form method="post" style="margin-top:6px" onsubmit="return confirm('Mükafat ləğv edilsin?')"><input type="hidden" name="csrf" value="<?= axca_h($tok) ?>"><input type="hidden" name="do" value="award_del"><input type="hidden" name="ay" value="<?= axca_h($ym) ?>"><input type="hidden" name="nov" value="<?= $k ?>"><button class="btn ghost" type="submit">Ləğv et</button></form>
      <?php else: ?>
        <form method="post" style="display:flex;gap:6px;margin-top:10px;flex-wrap:wrap"><input type="hidden" name="csrf" value="<?= axca_h($tok) ?>"><input type="hidden" name="do" value="award"><input type="hidden" name="nov" value="<?= $k ?>"><input type="hidden" name="uid" value="<?= $uid ?>">
          <input class="inp" name="mebleg" inputmode="decimal" placeholder="Mükafat AZN" style="width:140px"><button class="btn" type="submit">Təsdiqlə</button></form>
      <?php endif; ?>
    <?php else: ?><div class="muted" style="margin:10px 0">Hələ qalib yoxdur (yetərli bitmiş iş yoxdur).</div><?php endif; ?>
  </div>
<?php endforeach; ?>
</div>

<div class="card" style="padding:0;margin-bottom:14px"><table class="rt"><thead><tr><th>#</th><th>İşçi</th><th class="n">Bitən iş</th><th class="n">Köməkçi</th><th class="n">Saat</th><th class="n">Gəlmə / gec / gəlməyib</th><th class="n">Səhv</th><th class="n">İş</th><th class="n">Məsul.</th><th class="n">Səhvsiz.</th><th class="n">Əlavə</th><th class="n">Cəmi</th><th>Əlavə bal ver</th></tr></thead><tbody>
<?php $i = 0; foreach ($rows as $id => $r): $i++; ?>
<tr>
  <td data-l="#"><?= $i ?></td>
  <td data-l="İşçi"><a href="usta.php?id=<?= (int)$id ?>"><b><?= axca_h($r['ad']) ?></b></a><?php foreach ($win as $k => $wu) if ($wu === $id) echo ' <span title="' . axca_h(RT_NOV[$k]) . '">' . $icon[$k] . '</span>'; ?></td>
  <td class="n" data-l="Bitən iş"><?= $r['done'] ?></td><td class="n" data-l="Köməkçi"><?= $r['help'] ?></td><td class="n" data-l="Saat"><?= number_format($r['hours'], 1) ?></td>
  <td class="n" data-l="Davamiyyət"><?= $r['hasAtt'] ? $r['gelen'] . ' / ' . $r['gec'] . ' / ' . $r['gelmeyen'] : '<span class="muted">məlumat yox</span>' ?></td>
  <td class="n" data-l="Səhv"><?= $r['err'] ?></td>
  <td class="n" data-l="İş"><?= $r['s_is'] ?></td><td class="n" data-l="Məsuliyyət"><?= $r['s_mes'] ?></td><td class="n" data-l="Səhvsizlik"><?= $r['s_seh'] ?></td>
  <td class="n" data-l="Əlavə"><?= $r['man'] > 0 ? '+' . $r['man'] : $r['man'] ?></td><td class="n" data-l="Cəmi"><b><?= $r['total'] ?></b></td>
  <td data-l="Bal"><form method="post" style="display:flex;gap:4px;margin:0"><input type="hidden" name="csrf" value="<?= axca_h($tok) ?>"><input type="hidden" name="do" value="bal"><input type="hidden" name="uid" value="<?= (int)$id ?>">
    <input class="inp" name="bal" type="number" min="-10" max="10" placeholder="±" style="width:64px"><input class="inp" name="qeyd" placeholder="səbəb" style="width:130px"><button class="btn ghost" type="submit">+</button></form></td>
</tr>
<?php endforeach; if (!$rows): ?><tr><td colspan="13" class="muted" style="padding:16px">Bu ay üçün işçi məlumatı yoxdur.</td></tr><?php endif; ?>
</tbody></table></div>
<div class="muted" style="font-size:12px;margin-bottom:14px">Davamiyyət məlumatı olmayan işçiyə məsuliyyət balı neytral (70) verilir. Əlavə bal ayda ən çox ±15 hesablanır. Mükafat məbləği maaşa avtomatik əlavə olunmur, yalnız qeyd olunur və işçiyə bildiriş göndərilir.</div>

<?php if ($bals): ?><div class="card"><b>Bu ay verilmiş əlavə ballar</b><table class="rt" style="margin-top:8px"><tbody>
<?php foreach ($bals as $b): ?><tr><td><?= axca_h($b['login'] ?? '?') ?></td><td class="n"><b><?= (int)$b['bal'] > 0 ? '+' : '' ?><?= (int)$b['bal'] ?></b></td><td><?= axca_h($b['qeyd']) ?></td><td class="muted"><?= axca_h(substr((string)$b['created_at'], 0, 16)) ?></td>
<td><form method="post" style="margin:0" onsubmit="return confirm('Bal silinsin?')"><input type="hidden" name="csrf" value="<?= axca_h($tok) ?>"><input type="hidden" name="do" value="bal_del"><input type="hidden" name="id" value="<?= (int)$b['id'] ?>"><button class="btn ghost" type="submit">Sil</button></form></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?>
<?php axca_layout_end(); ?>
