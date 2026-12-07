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
function rt_back(string $ym, bool $ok, string $m, string $hf = ''): void { $_SESSION['rt_flash'] = [$ok, $m]; header('Location: reytinq.php?ay=' . $ym . ($hf !== '' ? '&hefte=' . $hf : '')); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) rt_back($ym, false, 'Sessiya xətası, səhifəni yeniləyin.');
    $do = (string)($_POST['do'] ?? ''); $uid = (int)($_POST['uid'] ?? 0); $users = tk_users($conn);
    if ($do === 'ad') {
        $g = mb_substr(trim((string)($_POST['ad'] ?? '')), 0, 60); usr_names($conn);
        if (!isset($users[$uid])) rt_back($ym, false, 'İşçi tapılmadı.');
        $st = $conn->prepare('UPDATE users SET gorunen_ad=? WHERE id=?'); $st->bind_param('si', $g, $uid); $st->execute(); $st->close();
        rt_back($ym, true, 'Ad yadda saxlandı: ' . ($g !== '' ? $g : $users[$uid]['login']), (string)($_POST['hefte'] ?? ''));
    }
    if ($do === 'gizle') { $on = !empty($_POST['on']) ? 1 : 0; rt_candidates($conn, $ym); $conn->query("UPDATE users SET reytinq_gizli=$on WHERE id=$uid"); rt_back($ym, true, ($users[$uid]['login'] ?? '?') . ($on ? ' reytinqdən gizlədildi.' : ' yenidən reytinqə qaytarıldı.'), (string)($_POST['hefte'] ?? '')); }
    if ($do === 'qur') {
        $hf = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['hefte'] ?? '')) ? (string)$_POST['hefte'] : date('Y-m-d'); $q = mb_substr(trim((string)($_POST['qeyd'] ?? '')), 0, 200); $txt = trim((string)($_POST['bal'] ?? ''));
        if (!isset($users[$uid])) rt_back($ym, false, 'İşçi tapılmadı.');
        if ($txt === '') { $st = $conn->prepare('DELETE FROM usta_qurasdirma WHERE user_id=? AND hefte=?'); $st->bind_param('is', $uid, $hf); $st->execute(); $st->close(); rt_back(substr($hf, 0, 7), true, $users[$uid]['login'] . ': günlük qiymət silindi.', $hf); }
        $bal = max(0, min(100, (int)$txt));
        $st = $conn->prepare('INSERT INTO usta_qurasdirma (user_id, hefte, bal, qeyd, created_by, created_at) VALUES (?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE bal=VALUES(bal), qeyd=VALUES(qeyd), created_by=VALUES(created_by), created_at=NOW()');
        $st->bind_param('isisi', $uid, $hf, $bal, $q, $me); $st->execute(); $st->close();
        rt_back(substr($hf, 0, 7), true, $users[$uid]['login'] . ': quraşdırma ' . $bal . '/100 (' . date('d.m', strtotime($hf)) . ').', $hf);
    }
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
$hf = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['hefte'] ?? '')) ? (string)$_GET['hefte'] : date('Y-m-d');
$qw = []; foreach (d_rows($conn, "SELECT user_id, bal, qeyd FROM usta_qurasdirma WHERE hefte='" . $conn->real_escape_string($hf) . "'") as $x) $qw[(int)$x['user_id']] = $x;
$tok = axca_csrf();
$aylar = ['01' => 'Yanvar', '02' => 'Fevral', '03' => 'Mart', '04' => 'Aprel', '05' => 'May', '06' => 'İyun', '07' => 'İyul', '08' => 'Avqust', '09' => 'Sentyabr', '10' => 'Oktyabr', '11' => 'Noyabr', '12' => 'Dekabr'];
$ayAd = ($aylar[substr($ym, 5, 2)] ?? '') . ' ' . substr($ym, 0, 4);
$icon = ['usta' => '🏆', 'is' => '💪', 'mes' => '🕘', 'sehvsiz' => '🎯']; $desc = ['usta' => 'Ümumi bal ən yüksək', 'is' => 'Ən çox tapşırıq bitirən', 'mes' => 'Gəlmə və vaxt intizamı', 'sehvsiz' => 'Ən az təsdiqlənmiş səhv'];
axca_layout_start('Usta reytinqi', 'reytinq');
?>
<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap"><h1 style="margin:0">🏆 Usta reytinqi</h1>
  <form method="get" style="display:flex;gap:6px;align-items:center;margin:0"><input class="inp" type="month" name="ay" value="<?= axca_h($ym) ?>" onchange="this.form.submit()">
  <span class="muted" style="font-size:13px">Qiymət günü:</span><input class="inp" type="date" name="hefte" value="<?= axca_h($hf) ?>" onchange="this.form.submit()"></form></div>
<div class="muted" style="margin:6px 0 12px;font-size:14px"><b><?= axca_h($ayAd) ?></b> üçün 100 bal, 4 kateqoriya × 25%: <b>İş</b> (bitirdiyi tapşırıq, köməkçi yarım sayılır) · <b>Davamiyyət</b> (gəlməmə, gecikmə) · <b>Səhvsizlik</b> (təsdiqlənmiş səhvlər, ağır səhv çox salır) · <b>Quraşdırma</b> (sistem olmadığından admin <u>hər gün</u> 0-100 qiymət verir, ayın günlərinin ortası götürülür). Qalib olmaq üçün ən azı <?= (int)$R['min'] ?> bitmiş iş lazımdır. Nəticə sex monitorunda hər gün göstərilir.</div>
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

<div class="card" style="padding:0;margin-bottom:14px"><table class="rt"><thead><tr><th>#</th><th>İşçi (monitorda görünən ad)</th><th class="n">İş</th><th class="n">Davam.</th><th class="n">Səhvsiz.</th><th class="n">Quraş.</th><th class="n">Cəmi</th><th>Quraşdırma: gün <?= axca_h(date("d.m", strtotime($hf))) ?></th><th></th></tr></thead><tbody>
<?php $i = 0; foreach ($rows as $id => $r): $i++; ?>
<tr>
  <td data-l="#"><?= $i ?></td>
  <td data-l="İşçi"><form method="post" style="display:flex;gap:4px;margin:0;align-items:center"><input type="hidden" name="csrf" value="<?= axca_h($tok) ?>"><input type="hidden" name="do" value="ad"><input type="hidden" name="uid" value="<?= (int)$id ?>"><input type="hidden" name="hefte" value="<?= axca_h($hf) ?>"><input class="inp" name="ad" value="<?= axca_h($r['ad']) ?>" title="Monitorda görünən ad (məs. Fərid)" style="width:130px;font-weight:700" onchange="this.form.submit()"></form><?php foreach ($win as $k => $wu) if ($wu === $id) echo ' <span title="' . axca_h(RT_NOV[$k]) . '">' . $icon[$k] . '</span>'; ?></td>
  <td class="n" data-l="İş" title="<?= $r['done'] ?> bitən iş, <?= $r['help'] ?> köməkçi"><?= $r['s_is'] ?></td><td class="n" data-l="Davamiyyət" title="<?= $r['hasAtt'] ? $r['gelen'] . ' gün gəlib, ' . $r['gec'] . ' gecikmə, ' . $r['gelmeyen'] . ' gəlməyib' : 'giriş-çıxış məlumatı yoxdur (neytral)' ?>"><?= $r['s_mes'] ?></td><td class="n" data-l="Səhvsizlik" title="<?= $r['err'] ?> təsdiqlənmiş səhv"><?= $r['s_seh'] ?></td>
  <td class="n" data-l="Quraşdırma"><?= $r['s_qur'] ?><?= $r['qur'] === null ? '<span class="muted" title="qiymət verilməyib, neytral 70">*</span>' : '' ?></td><td class="n" data-l="Cəmi"><b><?= $r['total'] ?></b></td>
  <td data-l="Quraşdırma qiyməti"><form method="post" style="display:flex;gap:4px;margin:0"><input type="hidden" name="csrf" value="<?= axca_h($tok) ?>"><input type="hidden" name="do" value="qur"><input type="hidden" name="uid" value="<?= (int)$id ?>"><input type="hidden" name="hefte" value="<?= axca_h($hf) ?>">
    <input class="inp" name="bal" type="number" min="0" max="100" placeholder="0-100" value="<?= isset($qw[$id]) ? (int)$qw[$id]['bal'] : '' ?>" style="width:74px"><input class="inp" name="qeyd" placeholder="qeyd" value="<?= axca_h($qw[$id]['qeyd'] ?? '') ?>" style="width:120px"><button class="btn ghost" type="submit">✔</button></form></td>
  <td><form method="post" style="margin:0" onsubmit="return confirm('Bu işçi reytinqdən gizlədilsin?')"><input type="hidden" name="csrf" value="<?= axca_h($tok) ?>"><input type="hidden" name="do" value="gizle"><input type="hidden" name="on" value="1"><input type="hidden" name="uid" value="<?= (int)$id ?>"><input type="hidden" name="hefte" value="<?= axca_h($hf) ?>"><button class="btn ghost" type="submit" title="Reytinqdən gizlət" style="padding:4px 8px">✕</button></form></td>
</tr>
<?php endforeach; if (!$rows): ?><tr><td colspan="9" class="muted" style="padding:16px">Bu ay üçün işçi məlumatı yoxdur.</td></tr><?php endif; ?>
</tbody></table></div>
<?php $hid = array_filter(rt_candidates($conn, $ym), fn($w) => $w['hidden']); if ($hid): ?><div class="muted" style="font-size:13px;margin-bottom:10px">Gizlədilənlər: <?php foreach ($hid as $hid_id => $w): ?><form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= axca_h($tok) ?>"><input type="hidden" name="do" value="gizle"><input type="hidden" name="on" value="0"><input type="hidden" name="uid" value="<?= (int)$hid_id ?>"><input type="hidden" name="hefte" value="<?= axca_h($hf) ?>"><button class="btn ghost" type="submit" style="padding:2px 8px"><?= axca_h(usr_names($conn)[$hid_id] ?? $w['login']) ?> ↩</button></form> <?php endforeach; ?></div><?php endif; ?>
<div class="muted" style="font-size:12px;margin-bottom:14px">* Qiymət verilməyib: neytral 70 sayılır. Davamiyyət məlumatı olmayan işçiyə də 70 verilir. Başqa gün üçün yuxarıdakı tarixi dəyişin. Quraşdırma qiymətini boş buraxıb ✔ basmaq həmin günün qiymətini silir. Mükafat məbləği maaşa avtomatik əlavə olunmur, yalnız qeyd olunur və işçiyə bildiriş göndərilir.</div>

<?php axca_layout_end(); ?>
