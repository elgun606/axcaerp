<?php
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/cat_lib.php';
require_once __DIR__ . '/inc/tasks_lib.php';

$defs = cat_scope_defs();
$hasTip = cat_has_col($conn, 'tip'); $hasCombo = cat_has_col($conn, 'combo_ids');
$ready = d_table($conn, 'kateqoriyalar') && cat_ensure($conn);
$ok = ''; $err = '';
if (!empty($_SESSION['kat_flash'])) { $ok = (string)$_SESSION['kat_flash']; unset($_SESSION['kat_flash']); }

function kat_redirect(string $msg): void { $_SESSION['kat_flash'] = $msg; header('Location: kateqoriyalar.php'); exit; }

/* ---------- əməliyyatlar ---------- */
if ($ready && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) {
        $err = 'Sessiya xətası, səhifəni yeniləyin.';
    } else {
        $do = (string)($_POST['do'] ?? '');
        $all = cat_all($conn);
        $byId = []; foreach ($all as $x) $byId[$x['id']] = $x;

        if ($do === 'save') {
            $id = (int)($_POST['id'] ?? 0);
            $ad = trim(preg_replace('/\s+/u', ' ', (string)($_POST['ad'] ?? '')));
            $tip = (($_POST['tip'] ?? '') === 'combo' && $hasTip && $hasCombo) ? 'combo' : 'single';
            $children = $tip === 'combo' ? array_values(array_unique(array_filter(array_map('intval', (array)($_POST['children'] ?? [])), fn($v) => $v > 0 && $v !== $id))) : [];
            $aktiv = !empty($_POST['aktiv']) ? 1 : 0;
            $sira = (int)($_POST['sira'] ?? 0);
            $auto = !empty($_POST['auto']);
            $scopes = array_values(array_intersect(array_keys($defs), (array)($_POST['scopes'] ?? [])));
            $dup = false;
            foreach ($all as $x) if ($x['id'] !== $id && mb_strtolower($x['ad'], 'UTF-8') === mb_strtolower($ad, 'UTF-8')) $dup = true;
            if ($ad === '') $err = 'Kateqoriyanın adını yazın.';
            elseif (mb_strlen($ad) > 100) $err = 'Ad çox uzundur.';
            elseif ($dup) $err = 'Bu adda kateqoriya artıq var.';
            elseif ($tip === 'combo' && count($children) < 2) $err = 'Kombo üçün ən azı 2 tək kateqoriya seçin.';
            else {
                if ($id > 0 && isset($byId[$id])) {
                    $sets = 'ad=?'; $types = 's'; $vals = [$ad];
                    if ($hasTip) { $sets .= ', tip=?'; $types .= 's'; $vals[] = $tip; }
                    if ($hasCombo) { $sets .= ', combo_ids=?'; $types .= 's'; $vals[] = $tip === 'combo' ? implode(',', $children) : null; }
                    $types .= 'i'; $vals[] = $id;
                    $st = $conn->prepare("UPDATE kateqoriyalar SET $sets WHERE id=?");
                    if ($st) { $st->bind_param($types, ...$vals); $okq = $st->execute(); $st->close(); } else $okq = false;
                } else {
                    if ($hasTip && $hasCombo) {
                        $st = $conn->prepare('INSERT INTO kateqoriyalar (ad, tip, combo_ids) VALUES (?,?,?)');
                        $cs = $tip === 'combo' ? implode(',', $children) : null;
                        if ($st) { $st->bind_param('sss', $ad, $tip, $cs); $okq = $st->execute(); $id = (int)$st->insert_id; $st->close(); } else $okq = false;
                    } elseif ($hasTip) {
                        $st = $conn->prepare('INSERT INTO kateqoriyalar (ad, tip) VALUES (?, ?)');
                        if ($st) { $st->bind_param('ss', $ad, $tip); $okq = $st->execute(); $id = (int)$st->insert_id; $st->close(); } else $okq = false;
                    } else {
                        $st = $conn->prepare('INSERT INTO kateqoriyalar (ad) VALUES (?)');
                        if ($st) { $st->bind_param('s', $ad); $okq = $st->execute(); $id = (int)$st->insert_id; $st->close(); } else $okq = false;
                    }
                }
                if (empty($okq) || $id <= 0) $err = 'Yadda saxlanmadı: ' . $conn->error;
                else {
                    $sc = $auto ? null : implode(',', $scopes);
                    $st = $conn->prepare('INSERT INTO kateqoriya_ayarlar (kateqoriya_id, aktiv, sira, scopes, updated_at) VALUES (?,?,?,?,NOW())
                        ON DUPLICATE KEY UPDATE aktiv=VALUES(aktiv), sira=VALUES(sira), scopes=VALUES(scopes), updated_at=NOW()');
                    if ($st) { $st->bind_param('iiis', $id, $aktiv, $sira, $sc); $st->execute(); $st->close(); }
                    kat_redirect('Kateqoriya yadda saxlandı: ' . $ad);
                }
            }
        } elseif ($do === 'toggle') {
            $id = (int)($_POST['id'] ?? 0);
            if (isset($byId[$id])) {
                $new = $byId[$id]['aktiv'] ? 0 : 1;
                $cur = d_one($conn, "SELECT scopes FROM kateqoriya_ayarlar WHERE kateqoriya_id=$id");
                $sc = $cur ? $cur['scopes'] : null;
                $st = $conn->prepare('INSERT INTO kateqoriya_ayarlar (kateqoriya_id, aktiv, sira, scopes, updated_at) VALUES (?,?,?,?,NOW())
                    ON DUPLICATE KEY UPDATE aktiv=VALUES(aktiv), updated_at=NOW()');
                $sira = $byId[$id]['sira'];
                if ($st) { $st->bind_param('iiis', $id, $new, $sira, $sc); $st->execute(); $st->close(); }
                kat_redirect($byId[$id]['ad'] . ($new ? ' aktiv edildi.' : ' passiv edildi (yeni sifariş formasında görünmür).'));
            }
        } elseif ($do === 'delete') {
            $id = (int)($_POST['id'] ?? 0);
            if (!isset($byId[$id])) $err = 'Kateqoriya tapılmadı.';
            elseif ($byId[$id]['orders'] > 0) $err = 'Bu kateqoriya ' . $byId[$id]['orders'] . ' sifarişdə istifadə olunub, silmək olmaz. Əvəzinə passiv edin.';
            else {
                $parent = '';
                foreach ($all as $x) if ($x['tip'] === 'combo' && in_array($id, $x['combo'], true)) $parent = $x['ad'];
                if ($parent !== '') $err = '"' . $parent . '" kombosuna daxildir. Əvvəl komboda dəyişin.';
                else {
                    $conn->query("DELETE FROM kateqoriya_ayarlar WHERE kateqoriya_id=$id");
                    $conn->query("DELETE FROM kateqoriyalar WHERE id=$id LIMIT 1");
                    kat_redirect('Silindi: ' . $byId[$id]['ad']);
                }
            }
        }
    }
}

$cats = $ready ? cat_all($conn) : [];
$stepCnt = [];
if ($ready && tk_ensure($conn)) foreach (d_rows($conn, 'SELECT kateqoriya_id AS k, COUNT(*) AS n FROM kateqoriya_is_emrleri WHERE aktiv=1 GROUP BY kateqoriya_id') as $r) $stepCnt[(int)$r['k']] = (int)$r['n'];
$byId = []; foreach ($cats as $x) $byId[$x['id']] = $x;
$editId = (int)($_GET['edit'] ?? ($_POST['id'] ?? 0));
$editing = $editId > 0 ? ($byId[$editId] ?? null) : null;
$showForm = $editing !== null || isset($_GET['yeni']) || $err !== '';
$f = $editing ?: ['id' => 0, 'ad' => '', 'tip' => 'single', 'combo' => [], 'aktiv' => true, 'sira' => 0, 'explicit' => false, 'own' => [], 'scopes' => []];
if ($err !== '' && ($_POST['do'] ?? '') === 'save') {
    $f = ['id' => (int)($_POST['id'] ?? 0), 'ad' => (string)($_POST['ad'] ?? ''), 'tip' => (($_POST['tip'] ?? '') === 'combo') ? 'combo' : 'single',
          'combo' => array_map('intval', (array)($_POST['children'] ?? [])), 'aktiv' => !empty($_POST['aktiv']), 'sira' => (int)($_POST['sira'] ?? 0),
          'explicit' => empty($_POST['auto']), 'own' => (array)($_POST['scopes'] ?? []), 'scopes' => []];
}
$nActive = count(array_filter($cats, fn($x) => $x['aktiv']));
$nCombo = count(array_filter($cats, fn($x) => $x['tip'] === 'combo'));
$nUnused = count(array_filter($cats, fn($x) => $x['orders'] === 0));
$singles = array_values(array_filter($cats, fn($x) => $x['tip'] === 'single' && $x['id'] !== $f['id']));
$sel = !$f['explicit'] ? cat_scopes_by_name((string)$f['ad']) : $f['own'];

axca_layout_start('Kateqoriyalar', 'kateqoriya');
?>
<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
  <h1 style="margin:0">Kateqoriyalar</h1>
  <?php if ($ready): ?><a class="btn" href="kateqoriyalar.php?yeni=1#forma" style="margin-left:auto"><i class="bi bi-plus-lg"></i> Yeni kateqoriya</a><?php endif; ?>
</div>
<?php if (!$ready): ?><div class="warn" style="margin-top:12px;background:#fdecea;color:#7f1d1d;border-color:#f5b5b0">Kateqoriya cədvəli tapılmadı və ya ayar cədvəli yaradıla bilmədi (baza icazəsi).</div><?php endif; ?>
<?php if ($ok): ?><div class="warn" style="margin-top:12px;background:#e8f7ee;color:#116b35;border-color:#9ad3b0"><?= axca_h($ok) ?></div><?php endif; ?>
<?php if ($err): ?><div class="warn" style="margin-top:12px;background:#fdecea;color:#7f1d1d;border-color:#f5b5b0"><?= axca_h($err) ?></div><?php endif; ?>

<?php if ($ready): ?>
<div class="grid" style="margin-top:12px">
  <div class="card kpi"><div class="l">Ümumi</div><div class="v"><?= count($cats) ?></div></div>
  <div class="card kpi"><div class="l">Aktiv</div><div class="v"><?= $nActive ?></div></div>
  <div class="card kpi"><div class="l">Kombo</div><div class="v"><?= $nCombo ?></div></div>
  <div class="card kpi"><div class="l">İstifadə olunmayan</div><div class="v"><?= $nUnused ?></div></div>
</div>

<?php if ($showForm): ?>
<section class="card" id="forma" style="margin-top:12px;border-color:var(--s1,#257de0)">
  <h3 style="margin-top:0"><?= $editing ? 'Kateqoriyanı dəyiş: ' . axca_h($editing['ad']) : 'Yeni kateqoriya' ?></h3>
  <form method="post" action="kateqoriyalar.php">
    <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="save"><input type="hidden" name="id" value="<?= (int)$f['id'] ?>">
    <div class="fgrid">
      <label>Ad<input name="ad" value="<?= axca_h($f['ad']) ?>" maxlength="100" required autofocus placeholder="Məs: Laminant"></label>
      <label>Sıra (kiçik rəqəm əvvəldə görünür)<input type="number" name="sira" value="<?= (int)$f['sira'] ?>"></label>
    </div>
    <?php if ($hasTip && $hasCombo): ?>
    <div class="lbl" style="margin-top:10px">Növ</div>
    <div style="display:flex;gap:16px;flex-wrap:wrap;margin:4px 0">
      <label class="chipcb"><input type="radio" name="tip" value="single" <?= $f['tip'] !== 'combo' ? 'checked' : '' ?> onchange="kt()"><span>Tək kateqoriya</span></label>
      <label class="chipcb"><input type="radio" name="tip" value="combo" <?= $f['tip'] === 'combo' ? 'checked' : '' ?> onchange="kt()"><span>Kombo (bir neçə kateqoriyanın birləşməsi)</span></label>
    </div>
    <div id="comboBox" style="display:none;margin-top:6px"><div class="lbl">Kombo tərkibi (ən azı 2)</div>
      <div class="chips"><?php foreach ($singles as $s): ?>
        <label class="chipcb"><input type="checkbox" name="children[]" value="<?= (int)$s['id'] ?>" <?= in_array($s['id'], $f['combo'], true) ? 'checked' : '' ?>><span><?= axca_h($s['ad']) ?></span></label>
      <?php endforeach; ?></div></div>
    <?php endif; ?>

    <div class="lbl" style="margin-top:12px">İstehsal bölmələri <span class="muted" style="font-weight:400">(sifariş formunda hansı sahələr açılsın və hansı iş axını başlasın)</span></div>
    <label class="chipcb" style="margin:6px 0"><input type="checkbox" name="auto" value="1" id="kAuto" <?= !$f['explicit'] ? 'checked' : '' ?> onchange="kt()"><span>Avtomatik: ada görə təyin et (Metal, MDF, Laminant və s. sözləri tapılsa)</span></label>
    <div class="chips" id="scopeBox">
      <?php foreach ($defs as $k => $lab): ?>
        <label class="chipcb"><input type="checkbox" name="scopes[]" value="<?= axca_h($k) ?>" <?= in_array($k, $sel, true) ? 'checked' : '' ?>><span><?= axca_h($lab) ?></span></label>
      <?php endforeach; ?>
    </div>
    <label class="chipcb" style="margin:12px 0 0"><input type="checkbox" name="aktiv" value="1" <?= $f['aktiv'] ? 'checked' : '' ?>><span>Aktiv (yeni sifariş formasında görünsün)</span></label>
    <div style="display:flex;gap:8px;margin-top:14px"><button class="btn" type="submit"><i class="bi bi-check2"></i> Yadda saxla</button><a class="btn ghost" href="kateqoriyalar.php">Ləğv et</a></div>
  </form>
</section>
<script>
function kt(){
  var combo = document.querySelector('input[name=tip][value=combo]');
  var cb = document.getElementById('comboBox'); if (cb) cb.style.display = combo && combo.checked ? 'block' : 'none';
  var auto = document.getElementById('kAuto'), box = document.getElementById('scopeBox');
  if (box) { box.style.opacity = auto.checked ? .45 : 1; box.querySelectorAll('input').forEach(function(i){ i.disabled = auto.checked; }); }
}
kt();
</script>
<?php endif; ?>

<section class="card" style="margin-top:12px">
  <input type="search" id="kq" placeholder="Kateqoriya axtar…" style="width:100%;padding:10px;border:1px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text);margin-bottom:10px" oninput="var q=this.value.toLowerCase();document.querySelectorAll('#kt tbody tr').forEach(function(r){r.style.display=r.textContent.toLowerCase().indexOf(q)>-1?'':'none'})">
  <div style="overflow-x:auto"><table class="rt" id="kt" style="width:100%">
    <thead><tr><th>Sıra</th><th>Ad</th><th>Növ</th><th>İstehsal bölmələri</th><th>Sifariş</th><th>Status</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($cats as $c): ?>
      <tr style="<?= $c['aktiv'] ? '' : 'opacity:.55' ?>">
        <td data-l="Sıra"><?= (int)$c['sira'] ?></td>
        <td data-l="Ad"><b><?= axca_h($c['ad']) ?></b>
          <?php if ($c['tip'] === 'combo'): ?><br><small class="muted"><?= axca_h(implode(' + ', array_map(fn($i) => $byId[$i]['ad'] ?? '?', $c['combo']))) ?></small><?php endif; ?></td>
        <td data-l="Növ"><?= $c['tip'] === 'combo' ? '<span class="tag alt">Kombo</span>' : '<span class="tag">Tək</span>' ?></td>
        <td data-l="Bölmələr"><?php if ($c['scopes']): foreach ($c['scopes'] as $s): ?><span class="pill" style="background:var(--border);color:var(--text);margin:1px"><?= axca_h($defs[$s] ?? $s) ?></span><?php endforeach; else: ?><span class="muted">—</span><?php endif; ?>
          <?php if (!$c['explicit']): ?><small class="muted" title="Ada görə avtomatik"> (avto)</small><?php endif; ?></td>
        <td data-l="Sifariş"><?= $c['orders'] > 0 ? '<a href="sifarisler.php?kat=' . (int)$c['id'] . '">' . (int)$c['orders'] . ' sifariş</a>' : '<span class="muted">0</span>' ?></td>
        <td data-l="Status"><?= $c['aktiv'] ? '<span class="pill" style="background:#dff5e7;color:#116b35">Aktiv</span>' : '<span class="pill" style="background:var(--border);color:var(--text2)">Passiv</span>' ?></td>
        <td style="white-space:nowrap">
          <a class="btn ghost" href="kateqoriya_is_emrleri.php?id=<?= (int)$c['id'] ?>"><i class="bi bi-list-ol"></i> İş əmrləri<?= !empty($stepCnt[$c['id']]) ? ' (' . (int)$stepCnt[$c['id']] . ')' : '' ?></a>
          <a class="btn ghost" href="kateqoriyalar.php?edit=<?= (int)$c['id'] ?>#forma"><i class="bi bi-pencil"></i> Dəyiş</a>
          <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="toggle"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
            <button class="btn ghost" type="submit"><?= $c['aktiv'] ? 'Passiv et' : 'Aktiv et' ?></button></form>
          <form method="post" style="display:inline" onsubmit="return confirm('Silinsin: <?= axca_h(addslashes($c['ad'])) ?>?')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="delete"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
            <button class="btn danger" type="submit" <?= $c['orders'] > 0 ? 'disabled style="opacity:.4;cursor:not-allowed" title="Sifarişlərdə istifadə olunub, passiv edin"' : '' ?>><i class="bi bi-trash"></i></button></form>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$cats): ?><tr><td colspan="7" class="muted">Kateqoriya yoxdur.</td></tr><?php endif; ?>
    </tbody></table></div>
  <div class="muted" style="font-size:12px;margin-top:10px">Burada etdiyiniz dəyişikliklər dərhal yeni sifariş formasına keçir: passiv kateqoriya orada görünmür, seçilən bölmələr formada hansı sahələrin açılacağını və hansı iş axının başlayacağını müəyyən edir. Sifarişlərdə istifadə olunan kateqoriyanı silmək olmur, passiv edin.</div>
</section>
<?php endif; ?>
<?php axca_layout_end();
