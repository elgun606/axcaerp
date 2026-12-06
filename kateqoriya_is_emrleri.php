<?php
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/tasks_lib.php';

$catId = (int)($_GET['id'] ?? ($_POST['cid'] ?? 0));
$cats = []; foreach (cat_all($conn) as $x) $cats[$x['id']] = $x;
$cat = $cats[$catId] ?? null;
if (!$cat) { http_response_code(404); axca_layout_start('Kateqoriya tapılmadı', 'kateqoriya'); echo '<div class="card">Kateqoriya tapılmadı. <a href="kateqoriyalar.php">Geri</a></div>'; axca_layout_end(); exit; }
$ready = tk_ensure($conn);
$users = tk_users($conn);
$rolesAll = tk_all_roles($conn);
$holders = tk_role_holders($conn);
$stAll = st_all($conn, true);
$rolesLive = []; $rolesDead = [];
foreach ($rolesAll as $rn => $rl) { if (($holders[$rn] ?? 0) > 0) $rolesLive[$rn] = $rl; else $rolesDead[$rn] = $rl; }
$ok = ''; $err = '';
if (!empty($_SESSION['ie_flash'])) { $ok = (string)$_SESSION['ie_flash']; unset($_SESSION['ie_flash']); }
function ie_back(int $cid, string $m): void { $_SESSION['ie_flash'] = $m; header('Location: kateqoriya_is_emrleri.php?id=' . $cid); exit; }

$presetQrup = ['Metal maşın boyası' => ['metal_boya', 'boya'], 'Metal toz boya' => ['metal_toz_boya', 'boya']];
$presets = [
    'laminant' => ['Laminant hesabat', 'Laminant kəsim', 'Laminant PVS', 'Laminant yığım'],
    'mdf'      => ['MDF hesabat', 'MDF kəsim', 'MDF kənar band', 'MDF ön yığım', 'MDF ön cila', 'MDF ön boya', 'MDF son cila', 'MDF son boya', 'MDF son yığım'],
    'cnc'      => ['CNC hesabat'],
    'suse'     => ['Şüşə hesabat'],
    'membran'  => ['Membran hesabat'],
    'shpon'    => ['Şpon hesabat'],
    'metal'    => ['Metal hesabat', 'Metal kəsim', 'Metal ön cila', 'Metal qaynaq', 'Metal son cila', 'Metal maşın boyası', 'Metal toz boya', 'Metal son yığım'],
];

if ($ready && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $err = 'Sessiya xətası, səhifəni yeniləyin.';
    else {
        $do = (string)($_POST['do'] ?? '');
        $steps = tk_steps($conn, $catId, false);
        if ($do === 'save') {
            $sid = (int)($_POST['sid'] ?? 0);
            $ad = trim(preg_replace('/\s+/u', ' ', (string)($_POST['ad'] ?? '')));
            $ustaIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['usta'] ?? [])), fn($i) => isset($users[$i]))));
            $son = !empty($_POST['son']) ? 1 : 0; $aktiv = !empty($_POST['aktiv']) ? 1 : 0;
            $qrup = mb_substr(preg_replace('/[^a-z0-9_]/', '', tk_slug(trim((string)($_POST['qrup'] ?? '')))), 0, 40);
            if ($ad === '' || mb_strlen($ad) > 120) $err = 'Addımın adını yazın.';
            else {
                $nov = tk_slug($ad); $uc = implode(',', $ustaIds);
                $rl = tk_roles_pack((array)($_POST['rollar'] ?? []));
                $stn = (int)($_POST['stansiya'] ?? 0); if (!isset($stAll[$stn])) $stn = 0;
                if ($sid > 0) {
                    $st = $conn->prepare('UPDATE kateqoriya_is_emrleri SET ad=?, nov=?, usta_ids=?, rollar=?, son=?, aktiv=?, stansiya_id=?, qrup=? WHERE id=? AND kateqoriya_id=?');
                    if ($st) { $st->bind_param('ssssiiisii', $ad, $nov, $uc, $rl, $son, $aktiv, $stn, $qrup, $sid, $catId); $st->execute(); $st->close(); }
                } else {
                    $sira = 1; foreach ($steps as $s) if ((int)$s['son'] === $son) $sira = max($sira, (int)$s['sira'] + 1);
                    $st = $conn->prepare('INSERT INTO kateqoriya_is_emrleri (kateqoriya_id, ad, nov, usta_ids, rollar, sira, son, aktiv, stansiya_id, qrup) VALUES (?,?,?,?,?,?,?,?,?,?)');
                    if ($st) { $st->bind_param('issssiiiis', $catId, $ad, $nov, $uc, $rl, $sira, $son, $aktiv, $stn, $qrup); $st->execute(); $st->close(); }
                }
                ie_back($catId, 'Addım yadda saxlandı: ' . $ad);
            }
        } elseif ($do === 'quick') {
            $sid = (int)($_POST['sid'] ?? 0);
            $rl = tk_roles_pack((array)($_POST['rollar'] ?? []));
            $stn = (int)($_POST['stansiya'] ?? 0); if (!isset($stAll[$stn])) $stn = 0;
            $st = $conn->prepare('UPDATE kateqoriya_is_emrleri SET rollar=?, stansiya_id=? WHERE id=? AND kateqoriya_id=?');
            if ($st) { $st->bind_param('siii', $rl, $stn, $sid, $catId); $st->execute(); $st->close(); }
            ie_back($catId, 'Kimlərə gedəcəyi yeniləndi.');
        } elseif ($do === 'del') {
            $sid = (int)($_POST['sid'] ?? 0);
            $conn->query("DELETE FROM kateqoriya_is_emrleri WHERE id=$sid AND kateqoriya_id=$catId LIMIT 1");
            ie_back($catId, 'Addım silindi. Artıq yaranmış sifarişlərə təsir etmir.');
        } elseif ($do === 'move') {
            $sid = (int)($_POST['sid'] ?? 0); $dir = ($_POST['dir'] ?? '') === 'up' ? -1 : 1;
            $grp = array_values(array_filter($steps, function ($s) use ($steps, $sid) { $me = null; foreach ($steps as $x) if ((int)$x['id'] === $sid) $me = $x; return $me && (int)$s['son'] === (int)$me['son']; }));
            foreach ($grp as $i => $s) if ((int)$s['id'] === $sid && isset($grp[$i + $dir])) {
                $o = $grp[$i + $dir];
                // sıraları təkrarsız etmək üçün qrupu yenidən nömrələ
                $order = array_column($grp, 'id'); [$order[$i], $order[$i + $dir]] = [$order[$i + $dir], $order[$i]];
                foreach ($order as $k => $id) $conn->query('UPDATE kateqoriya_is_emrleri SET sira=' . ($k + 1) . ' WHERE id=' . (int)$id);
                break;
            }
            ie_back($catId, 'Sıra dəyişdi.');
        } elseif ($do === 'preset') {
            $sc = (string)($_POST['preset'] ?? '');
            if (!$steps && isset($presets[$sc])) {
                $st = $conn->prepare('INSERT INTO kateqoriya_is_emrleri (kateqoriya_id, ad, nov, usta_ids, rollar, sira, son, aktiv, qrup) VALUES (?,?,?,?,?,?,?,1,?)');
                $i = 0; $e = ''; $lastQ = '';
                foreach (array_merge($presets[$sc], ['Çatdırılma']) as $nm) {
                    $qg = $presetQrup[$nm][1] ?? ''; if (!($qg !== '' && $qg === $lastQ)) $i++; $lastQ = $qg;
                    $son = $nm === 'Çatdırılma' ? 1 : 0; $nv = $presetQrup[$nm][0] ?? tk_slug($nm); $sr = $son ? 1 : $i;
                    $st->bind_param('issssiis', $catId, $nm, $nv, $e, $e, $sr, $son, $qg); $st->execute();
                }
                $st->close();
                ie_back($catId, 'Nümunə addımlar əlavə olundu. İndi hər addıma ustaları təyin edin.');
            }
        } elseif ($do === 'metalqur') {
            $by = []; foreach ($steps as $x) $by[(string)$x['nov']] = $x;
            $m = $by['metal_boya'] ?? null;
            if (!$m) $err = '"Metal boya" addımı tapılmadı.';
            else {
                $conn->query("UPDATE kateqoriya_is_emrleri SET ad='Metal maşın boyası', qrup='boya' WHERE id=" . (int)$m['id']);
                if (!isset($by['metal_toz_boya'])) {
                    $st = $conn->prepare("INSERT INTO kateqoriya_is_emrleri (kateqoriya_id, ad, nov, usta_ids, rollar, sira, son, aktiv, stansiya_id, qrup) VALUES (?, 'Metal toz boya', 'metal_toz_boya', ?, ?, ?, 0, 1, 0, 'boya')");
                    $uu = (string)$m['usta_ids']; $rr = (string)$m['rollar']; $sr = (int)$m['sira'];
                    if ($st) { $st->bind_param('issi', $catId, $uu, $rr, $sr); $st->execute(); $st->close(); }
                }
                if (!isset($by['metal_son_yigim'])) {
                    $conn->query('UPDATE kateqoriya_is_emrleri SET sira=sira+1 WHERE kateqoriya_id=' . $catId . ' AND son=0 AND sira>' . (int)$m['sira']);
                    $st = $conn->prepare("INSERT INTO kateqoriya_is_emrleri (kateqoriya_id, ad, nov, usta_ids, rollar, sira, son, aktiv, stansiya_id, qrup) VALUES (?, 'Metal son yığım', 'metal_son_yigim', '', '', ?, 0, 1, 0, '')");
                    $sr = (int)$m['sira'] + 1;
                    if ($st) { $st->bind_param('ii', $catId, $sr); $st->execute(); $st->close(); }
                }
                ie_back($catId, 'Boya seçimi (maşın / toz) və Metal son yığım əlavə olundu. "Metal son yığım" və "Metal toz boya" üçün kimlərə gedəcəyini təyin edin.');
            }
        } elseif ($do === 'import') {
            if (!$steps && d_table($conn, 'is_emri_sablon_addimlari') && d_table($conn, 'user_roles_list')) {
                $old = d_rows($conn, "SELECT r.rol, s.usta FROM is_emri_sablon_addimlari s JOIN user_roles_list r ON r.id=s.is_emri_id WHERE s.sablon_id=$catId ORDER BY s.sira ASC, s.id ASC");
                $st = $conn->prepare('INSERT INTO kateqoriya_is_emrleri (kateqoriya_id, ad, nov, usta_ids, rollar, sira, son, aktiv) VALUES (?,?,?,?,?,?,?,1)');
                $i = 0;
                foreach ($old as $r) {
                    $i++; $nm = mb_convert_case(mb_strtolower((string)$r['rol'], 'UTF-8'), MB_CASE_TITLE, 'UTF-8'); $nv = tk_slug($nm);
                    $son = (strpos($nv, 'catdir') !== false) ? 1 : 0;
                    $ua = ''; $rl = tk_roles_pack([(string)$r['rol']]);
                    $st->bind_param('issssii', $catId, $nm, $nv, $ua, $rl, $i, $son); $st->execute();
                }
                $st->close();
                ie_back($catId, count($old) . ' addım köhnə şablondan götürüldü.');
            }
            $err = 'Köhnə şablonda bu kateqoriya üçün addım tapılmadı.';
        }
    }
}

$steps = $ready ? tk_steps($conn, $catId, false) : [];
$editId = (int)($_GET['edit'] ?? 0);
$e = ['id' => 0, 'ad' => '', 'usta_ids' => '', 'rollar' => '', 'son' => 0, 'aktiv' => 1, 'stansiya_id' => 0, 'qrup' => ''];
foreach ($steps as $s) if ((int)$s['id'] === $editId) $e = $s;
$eU = array_filter(array_map('intval', explode(',', (string)$e['usta_ids'])));
$eR = tk_roles_unpack((string)($e['rollar'] ?? ''));
$myScopes = array_values(array_intersect(array_keys($presets), $cat['scopes']));
$chainSteps = array_values(array_filter($steps, fn($s) => !(int)$s['son'] && (int)$s['aktiv']));
$finalSteps = array_values(array_filter($steps, fn($s) => (int)$s['son'] && (int)$s['aktiv']));

axca_layout_start('İş əmrləri: ' . $cat['ad'], 'kateqoriya');
?>
<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
  <a class="btn ghost" href="kateqoriyalar.php"><i class="bi bi-arrow-left"></i> Kateqoriyalar</a>
  <h1 style="margin:0">İş əmrləri: <?= axca_h($cat['ad']) ?></h1>
  <?php if ($cat['tip'] === 'combo'): ?><span class="tag alt">Kombo</span><?php endif; ?>
</div>
<?php if ($ok): ?><div class="warn" style="margin-top:12px;background:#e8f7ee;color:#116b35;border-color:#9ad3b0"><?= axca_h($ok) ?></div><?php endif; ?>
<?php if ($err): ?><div class="warn" style="margin-top:12px;background:#fdecea;color:#7f1d1d;border-color:#f5b5b0"><?= axca_h($err) ?></div><?php endif; ?>
<?php if (!$ready): ?><div class="warn" style="margin-top:12px;background:#fdecea;color:#7f1d1d;border-color:#f5b5b0">Cədvəllər yaradıla bilmədi (baza icazəsi).</div><?php else: ?>

<section class="card" style="margin-top:12px">
  <div class="muted" style="font-size:14px;margin-bottom:10px">Bu kateqoriyada sifariş yaranan kimi aşağıdakı iş əmrləri <b>ardıcıl</b> açılır. Yalnız növbəsi çatan əmr aktiv olur, qalanları "gözləyir" qalır, amma seçilmiş rolların sahibləri onu əvvəlcədən görür və bildiriş alır. "Son mərhələ" olan əmr (məs. Çatdırılma) sifarişin bütün digər əmrləri bitəndən sonra aktivləşir.</div>
  <?php if ($chainSteps || $finalSteps): ?>
  <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;font-size:13px">
    <?php foreach (array_merge($chainSteps, $finalSteps) as $i => $s): ?>
      <?php if ($i) echo '<i class="bi bi-arrow-right muted"></i>'; ?>
      <span class="pill" style="background:<?= (int)$s['son'] ? '#fff1e6;color:#b4500f' : 'var(--border);color:var(--text)' ?>"><?= ($i + 1) ?>. <?= axca_h($s['ad']) ?></span>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>

<?php $hasM = false; $hasGrp = false; foreach ($steps as $x) { if ($x['nov'] === 'metal_boya') $hasM = true; if ($x['nov'] === 'metal_toz_boya') $hasGrp = true; }
if ($hasM && !$hasGrp): ?>
<section class="card" style="margin-top:12px;border-color:#f2a600;background:#fff8e6">
  <b>Metal boya: maşın / toz seçimi</b>
  <div class="muted" style="font-size:13px;margin:4px 0 8px">Mövcud "Metal boya" addımı "Metal maşın boyası" olur, yanına "Metal toz boya" (kənarda) əlavə olunur, sifariş açanda hansının olacağını seçirsiniz. Boyadan sonra "Metal son yığım" addımı gəlir. Mövcud addımlarınızın kimlərə getməsi qalır.</div>
  <form method="post"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="metalqur"><input type="hidden" name="cid" value="<?= $catId ?>"><button class="btn" type="submit"><i class="bi bi-magic"></i> Qur</button></form>
</section>
<?php endif; ?>
<?php if (!$steps): ?>
<section class="card" style="margin-top:12px">
  <h3 style="margin-top:0">Başlamaq üçün</h3>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <?php foreach ($myScopes as $sc): ?>
      <form method="post"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="preset"><input type="hidden" name="cid" value="<?= $catId ?>"><input type="hidden" name="preset" value="<?= axca_h($sc) ?>">
        <button class="btn" type="submit"><i class="bi bi-magic"></i> <?= axca_h(cat_scope_defs()[$sc] ?? $sc) ?> üçün standart addımlar (<?= count($presets[$sc]) + 1 ?>)</button></form>
    <?php endforeach; ?>
    <form method="post"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="import"><input type="hidden" name="cid" value="<?= $catId ?>">
      <button class="btn ghost" type="submit"><i class="bi bi-box-arrow-in-down"></i> Köhnə şablondan götür</button></form>
  </div>
  <div class="muted" style="font-size:12px;margin-top:8px">Standart addımlar yalnız nümunədir, sonra dəyişə, silə və öz addımlarınızı əlavə edə bilərsiniz.</div>
</section>
<?php endif; ?>

<section class="card" style="margin-top:12px">
  <h3 style="margin-top:0">Addımlar</h3>
  <div style="overflow-x:auto"><table class="rt" style="width:100%">
    <thead><tr><th>№</th><th>İş əmri</th><th>Kimlərə gedir</th><th>Növ</th><th></th></tr></thead><tbody>
    <?php $i = 0; foreach (array_merge(array_filter($steps, fn($s) => !(int)$s['son']), array_filter($steps, fn($s) => (int)$s['son'])) as $s): $i++; ?>
      <tr style="<?= (int)$s['aktiv'] ? '' : 'opacity:.5' ?>">
        <td data-l="№"><?= $i ?></td>
        <td data-l="İş əmri"><b><?= axca_h($s['ad']) ?></b><?= trim((string)($s['qrup'] ?? '')) !== '' ? ' <span class="pill" style="background:#fff1d6;color:#8a5a00" title="Eyni qrupdan sifarişdə yalnız biri seçilir">seçim: ' . axca_h($s['qrup']) . '</span>' : '' ?><?= (int)$s['aktiv'] ? '' : ' <span class="muted">(passiv)</span>' ?></td>
        <td data-l="Kimlərə">
          <?php $sR = tk_roles_unpack((string)($s['rollar'] ?? '')); $sU = (string)$s['usta_ids']; $sStn = (int)($s['stansiya_id'] ?? 0); $none = !$sR && !$sStn && !array_filter(explode(',', $sU)); ?>
          <details>
            <summary style="cursor:pointer;list-style:none">
              <?php if ($none): ?><span class="pill" style="background:#fdecea;color:#7f1d1d">⚠ Kimsə seçilməyib</span>
              <?php else: if ($sStn) echo '<span class="pill" style="background:#e0efff;color:#1757ac;margin:1px"><i class="bi bi-display"></i> ' . axca_h($stAll[$sStn]['ad'] ?? 'masa silinib') . '</span>';
                foreach ($sR as $rn): $dead = ($holders[$rn] ?? 0) === 0; ?><span class="pill" style="background:<?= $dead ? '#fff4e5;color:#7a4b00' : 'var(--border);color:var(--text)' ?>;margin:1px" <?= $dead ? 'title="Bu rolu heç kim daşımır"' : '' ?>><?= axca_h($rolesAll[$rn] ?? $rn) ?><?= $dead ? ' ⚠' : '' ?></span><?php endforeach;
                if (trim($sU, ', ') !== '') echo '<span class="pill" style="background:var(--border);color:var(--text);margin:1px">+ ' . axca_h(tk_user_names($users, $sU)) . '</span>'; endif; ?>
              <small class="muted"> <i class="bi bi-pencil-square"></i></small>
            </summary>
            <form method="post" action="kateqoriya_is_emrleri.php?id=<?= $catId ?>" style="margin-top:8px;min-width:240px">
              <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="quick"><input type="hidden" name="cid" value="<?= $catId ?>"><input type="hidden" name="sid" value="<?= (int)$s['id'] ?>">
              <?php if ($stAll): ?><div class="lbl" style="margin:0 0 4px">İş masası</div><select class="inp" name="stansiya" style="margin-bottom:8px"><option value="0">Masa yoxdur</option><?php foreach ($stAll as $k => $x): ?><option value="<?= $k ?>" <?= $sStn === $k ? 'selected' : '' ?>><?= axca_h($x['ad']) ?></option><?php endforeach; ?></select><?php endif; ?>
              <div class="lbl" style="margin:0 0 4px">Və ya rollar</div>
              <div class="chips"><?php foreach ($rolesLive as $rn => $rl): ?><label class="chipcb"><input type="checkbox" name="rollar[]" value="<?= axca_h($rl) ?>" <?= in_array($rn, $sR, true) ? 'checked' : '' ?>><span><?= axca_h($rl) ?> <small class="muted">(<?= (int)$holders[$rn] ?>)</small></span></label><?php endforeach; ?></div>
              <button class="btn" type="submit" style="margin-top:8px;padding:5px 12px"><i class="bi bi-check2"></i> Saxla</button>
            </form>
          </details></td>
        <td data-l="Növ"><?= (int)$s['son'] ? '<span class="tag alt">Son mərhələ</span>' : '<span class="tag">Ardıcıl</span>' ?></td>
        <td style="white-space:nowrap">
          <?php foreach (['up' => 'bi-arrow-up', 'down' => 'bi-arrow-down'] as $d => $ic): ?>
          <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="move"><input type="hidden" name="cid" value="<?= $catId ?>"><input type="hidden" name="sid" value="<?= (int)$s['id'] ?>"><input type="hidden" name="dir" value="<?= $d ?>"><button class="btn ghost" type="submit"><i class="bi <?= $ic ?>"></i></button></form>
          <?php endforeach; ?>
          <a class="btn ghost" href="kateqoriya_is_emrleri.php?id=<?= $catId ?>&edit=<?= (int)$s['id'] ?>#forma"><i class="bi bi-pencil"></i></a>
          <form method="post" style="display:inline" onsubmit="return confirm('Silinsin?')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="del"><input type="hidden" name="cid" value="<?= $catId ?>"><input type="hidden" name="sid" value="<?= (int)$s['id'] ?>"><button class="btn danger" type="submit"><i class="bi bi-trash"></i></button></form>
        </td>
      </tr>
    <?php endforeach; if (!$steps): ?><tr><td colspan="5" class="muted">Hələ addım yoxdur.</td></tr><?php endif; ?>
    </tbody></table></div>
</section>

<section class="card" id="forma" style="margin-top:12px">
  <h3 style="margin-top:0"><?= $e['id'] ? 'Addımı dəyiş' : 'Yeni addım' ?></h3>
  <form method="post" action="kateqoriya_is_emrleri.php?id=<?= $catId ?>">
    <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="save"><input type="hidden" name="cid" value="<?= $catId ?>"><input type="hidden" name="sid" value="<?= (int)$e['id'] ?>">
    <label style="display:block">İş əmrinin adı<input class="inp" style="width:100%;margin-top:4px" name="ad" value="<?= axca_h($e['ad']) ?>" maxlength="120" required placeholder="Məs: Laminant kəsim"></label>
    <div class="lbl" style="margin-top:10px">İş masası <span class="muted" style="font-weight:400">(seçilsə, masaya o gün düşən usta avtomatik görür; monitorda açılır. <a href="stansiyalar.php">Masaları idarə et</a>)</span></div>
    <select class="inp" name="stansiya"><option value="0">Masa yoxdur (yalnız rollar)</option><?php foreach ($stAll as $k => $x): ?><option value="<?= $k ?>" <?= (int)$e['stansiya_id'] === $k ? 'selected' : '' ?>><?= axca_h($x['ad']) ?></option><?php endforeach; ?></select>
    <div class="lbl" style="margin-top:10px">Bu tapşırıq kimlərə getsin? <span class="muted" style="font-weight:400">(rol seçin: həmin rolu olan hər kəs görür və götürə bilər, usta dəyişsə bura toxunmaq lazım deyil)</span></div>
    <div class="chips"><?php foreach ($rolesLive as $rn => $rl): ?>
      <label class="chipcb"><input type="checkbox" name="rollar[]" value="<?= axca_h($rl) ?>" <?= in_array($rn, $eR, true) ? 'checked' : '' ?>><span><?= axca_h($rl) ?> <small class="muted">(<?= (int)$holders[$rn] ?> nəfər)</small></span></label>
    <?php endforeach; if (!$rolesLive) echo '<span class="muted">İstifadəçisi olan rol yoxdur. İstifadəçilər bölməsində rol və istifadəçi əlavə edin.</span>'; ?></div>
    <?php if ($rolesDead): ?><details style="margin-top:8px"<?= array_intersect($eR, array_keys($rolesDead)) ? ' open' : '' ?>><summary style="cursor:pointer" class="muted">İstifadəçisi olmayan rollar (<?= count($rolesDead) ?>): bunları seçməyin faydası yoxdur</summary>
      <div class="chips" style="margin-top:8px;opacity:.7"><?php foreach ($rolesDead as $rn => $rl): ?><label class="chipcb"><input type="checkbox" name="rollar[]" value="<?= axca_h($rl) ?>" <?= in_array($rn, $eR, true) ? 'checked' : '' ?>><span><?= axca_h($rl) ?></span></label><?php endforeach; ?></div></details><?php endif; ?>
    <details style="margin-top:10px"<?= $eU ? ' open' : '' ?>><summary style="cursor:pointer" class="muted">Və ya konkret istifadəçilər (istəyə bağlı)</summary>
      <div class="chips" style="margin-top:8px"><?php foreach ($users as $uid => $u): ?>
        <label class="chipcb"><input type="checkbox" name="usta[]" value="<?= $uid ?>" <?= in_array($uid, $eU, true) ? 'checked' : '' ?>><span><?= axca_h($u['login']) ?><?= $u['rol'] !== '' ? ' <small class="muted">(' . axca_h($u['rol']) . ')</small>' : '' ?></span></label>
      <?php endforeach; if (!$users) echo '<span class="muted">İstifadəçi yoxdur.</span>'; ?></div></details>
    <label style="display:block;margin-top:12px">Seçim qrupu <span class="muted" style="font-weight:400">(istəyə bağlı. Eyni qrup adı yazılan addımlardan sifarişdə yalnız biri olur, sifariş açanda seçilir. Məs: boya)</span><input class="inp" style="width:100%;margin-top:4px" name="qrup" value="<?= axca_h($e['qrup'] ?? '') ?>" maxlength="40" placeholder="məs: boya"></label>
    <label class="chipcb" style="margin:12px 0 0"><input type="checkbox" name="son" value="1" <?= (int)$e['son'] ? 'checked' : '' ?>><span>Son mərhələ (sifarişin bütün digər əmrləri bitəndən sonra aktiv olur, məs. Çatdırılma)</span></label>
    <label class="chipcb" style="margin:8px 0 0"><input type="checkbox" name="aktiv" value="1" <?= (int)$e['aktiv'] ? 'checked' : '' ?>><span>Aktiv</span></label>
    <div style="display:flex;gap:8px;margin-top:14px"><button class="btn" type="submit"><i class="bi bi-check2"></i> Yadda saxla</button><?php if ($e['id']): ?><a class="btn ghost" href="kateqoriya_is_emrleri.php?id=<?= $catId ?>">Ləğv et</a><?php endif; ?></div>
  </form>
</section>
<?php endif; ?>
<?php axca_layout_end();
