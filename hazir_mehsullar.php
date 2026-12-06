<?php
/** hazir_mehsullar.php - hazır məhsullar: anbarlar üzrə stok, rezerv, əlçatan; əlavə et, düzəliş, köçür, tarixçə, sil. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/hazir_lib.php';
hz_ensure($conn); $msg = $_SESSION['hz_flash'] ?? null; $msgAt = (string)($_SESSION['hz_where'] ?? ''); unset($_SESSION['hz_flash'], $_SESSION['hz_where']);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $r = [false, 'Sessiya xətası, səhifəni yeniləyin.'];
    if (axca_csrf_ok($_POST['csrf'] ?? '')) {
        $a = (string)($_POST['act'] ?? ''); $pid = (int)($_POST['pid'] ?? 0); $f = fn(string $k) => trim((string)($_POST[$k] ?? '')); $n = fn(string $k) => (float)str_replace(',', '.', (string)($_POST[$k] ?? '0'));
        $r = [false, 'Əməliyyat tanınmadı.'];
        if ($a === 'add' || $a === 'edit') {
            if (mb_strlen($f('ad')) < 2) $r = [false, 'Məhsulun adını yazın.'];
            else {
                $kat = (int)($_POST['kat'] ?? 0); $katN = $f('kat_new');
                if ($katN !== '') { $ex = d_one($conn, "SELECT id FROM kateqoriyalar WHERE ad='" . $conn->real_escape_string($katN) . "' LIMIT 1"); if ($ex) $kat = (int)$ex['id']; else { $st = $conn->prepare('INSERT INTO kateqoriyalar (ad) VALUES (?)'); $st->bind_param('s', $katN); $st->execute(); $kat = (int)$st->insert_id; $st->close(); } }
                $ad = $f('ad'); $kod = $f('kod'); $qy = $n('qiymet'); $en = $n('en'); $de = $n('derinlik'); $hu = $n('hundurluk'); $mr = $f('metal_rengi'); $lr = $f('laminant_rengi'); $kv = $kat > 0 ? $kat : null;
                if ($a === 'add') {
                    $sk = '';
                    if (!empty($_FILES['sekil']['name']) && ($_FILES['sekil']['error'] ?? 1) === UPLOAD_ERR_OK) { $ext = axca_safe_ext((string)$_FILES['sekil']['name'], ['jpg', 'jpeg', 'png', 'webp', 'gif']); $dir = __DIR__ . '/uploads/hazir/'; if (!is_dir($dir)) @mkdir($dir, 0755, true); if ($ext !== '') { $fn = time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext; if (move_uploaded_file($_FILES['sekil']['tmp_name'], $dir . $fn)) $sk = 'uploads/hazir/' . $fn; } }
                    $st = $conn->prepare('INSERT INTO products (ad, kod, kateqoriya_id, qiymet, sekil, en, derinlik, hundurluk, metal_rengi, laminant_rengi) VALUES (?,?,?,?,?,?,?,?,?,?)');
                    $st->bind_param('ssidsdddss', $ad, $kod, $kv, $qy, $sk, $en, $de, $hu, $mr, $lr); $ok = $st->execute(); $nid = (int)$st->insert_id; $st->close();
                    if ($ok && (int)($_POST['stok'] ?? 0) > 0 && (int)($_POST['anbar'] ?? 0) > 0) hz_adjust($conn, $nid, (int)$_POST['anbar'], 'giris', (int)$_POST['stok'], 'Başlanğıc qalıq');
                    $r = $ok ? [true, 'Hazır məhsul əlavə olundu.'] : [false, 'Saxlanmadı: ' . $conn->error];
                } else {
                    $st = $conn->prepare('UPDATE products SET ad=?, kod=?, kateqoriya_id=?, qiymet=?, en=?, derinlik=?, hundurluk=?, metal_rengi=?, laminant_rengi=? WHERE id=?');
                    $st->bind_param('ssiddddssi', $ad, $kod, $kv, $qy, $en, $de, $hu, $mr, $lr, $pid); $ok = $st->execute(); $st->close();
                    $r = $ok ? [true, 'Yadda saxlandı.'] : [false, 'Saxlanmadı: ' . $conn->error];
                }
            }
        } elseif ($a === 'adjust') $r = hz_adjust($conn, $pid, (int)($_POST['anbar'] ?? 0), (string)($_POST['tip'] ?? 'giris'), (int)($_POST['q'] ?? 0), $f('qeyd'));
        elseif ($a === 'transfer') $r = hz_transfer($conn, $pid, (int)($_POST['from'] ?? 0), (int)($_POST['to'] ?? 0), (int)($_POST['q'] ?? 0));
        elseif ($a === 'anbar_add') {
            $ad = $f('ad'); if (mb_strlen($ad) < 2) $r = [false, 'Anbar adını yazın.']; else { $st = $conn->prepare('INSERT INTO anbarlar (ad) VALUES (?)'); $st->bind_param('s', $ad); $st->execute(); $st->close(); $r = [true, 'Anbar əlavə olundu.']; }
        } elseif ($a === 'anbar_ren') {
            $ad = $f('ad'); $aid = (int)($_POST['aid'] ?? 0);
            if (mb_strlen($ad) < 2 || $aid <= 0) $r = [false, 'Anbar adını yazın.']; else { $st = $conn->prepare('UPDATE anbarlar SET ad=? WHERE id=?'); $st->bind_param('si', $ad, $aid); $st->execute(); $st->close(); $r = [true, 'Anbar adı dəyişdi.']; }
        } elseif ($a === 'anbar_del') {
            $aid = (int)($_POST['aid'] ?? 0); $to = (int)($_POST['to'] ?? 0);
            $cnt = (int)(d_one($conn, 'SELECT COUNT(*) n FROM anbarlar')['n'] ?? 0);
            if ($cnt <= 1) $r = [false, 'Ən azı bir anbar qalmalıdır.'];
            elseif ($aid <= 0 || !d_one($conn, "SELECT id FROM anbarlar WHERE id=$aid")) $r = [false, 'Anbar tapılmadı.'];
            elseif ($to === $aid || ($to > 0 && !d_one($conn, "SELECT id FROM anbarlar WHERE id=$to"))) $r = [false, 'Köçürüləcək anbar düzgün deyil.'];
            else {
                $sum = (int)(d_one($conn, "SELECT COALESCE(SUM(say),0) n FROM product_stock WHERE anbar_id=$aid")['n'] ?? 0);
                $rv = (int)(d_one($conn, "SELECT COALESCE(SUM(qty),0) n FROM product_reservations WHERE anbar_id=$aid AND state='reserved'")['n'] ?? 0);
                if (($sum > 0 || $rv > 0) && $to <= 0) $r = [false, 'Bu anbarda ' . $sum . ' ədəd məhsul' . ($rv > 0 ? ' və ' . $rv . ' ədəd rezerv' : '') . ' var. Silmək üçün hamısının köçürüləcəyi anbarı seçin.'];
                else {
                    $conn->begin_transaction(); $ok = true; $err = '';
                    try {
                        if ($to > 0) {
                            foreach (d_rows($conn, "SELECT id, product_id, say FROM product_stock WHERE anbar_id=$aid") as $ps) {
                                $pid2 = (int)$ps['product_id']; $q2 = (int)$ps['say'];
                                if ($q2 > 0) { $ex = d_one($conn, "SELECT id FROM product_stock WHERE product_id=$pid2 AND anbar_id=$to LIMIT 1");
                                    if ($ex) $conn->query("UPDATE product_stock SET say=say+$q2 WHERE id=" . (int)$ex['id']); else $conn->query("INSERT INTO product_stock (product_id, anbar_id, say) VALUES ($pid2, $to, $q2)");
                                    hz_hist($conn, $pid2, $aid, -$q2, 'kocurme', 'Anbar silindi: başqa anbara köçürüldü'); hz_hist($conn, $pid2, $to, $q2, 'kocurme', 'Silinən anbardan daxil oldu'); }
                            }
                            $conn->query("UPDATE product_reservations SET anbar_id=$to WHERE anbar_id=$aid");
                        }
                        if (!$conn->query("DELETE FROM product_stock WHERE anbar_id=$aid")) throw new Exception($conn->error);
                        if (!$conn->query("DELETE FROM anbarlar WHERE id=$aid")) throw new Exception($conn->error);
                        $conn->commit();
                    } catch (Throwable $e) { $conn->rollback(); $ok = false; $err = $e->getMessage(); }
                    $r = $ok ? [true, 'Anbar silindi' . ($to > 0 ? ' (qalıq və rezervlər seçilən anbara köçürüldü).' : '.')] : [false, 'Silinmədi: ' . $err];
                }
            }
        } elseif ($a === 'arxiv') {
            $v = (int)($_POST['v'] ?? 1) ? 1 : 0; $conn->query("UPDATE products SET arxiv=$v WHERE id=$pid");
            $r = [true, $v ? 'Məhsul arxivə atıldı: siyahıda və yeni sifarişlərdə görünmür, köhnə sifarişlər dəyişmir.' : 'Məhsul arxivdən qaytarıldı.'];
        } elseif ($a === 'res_cancel') {
            $rid = (int)($_POST['rid'] ?? 0);
            if ($rid > 0) { $conn->query("UPDATE product_reservations SET state='cancelled' WHERE id=$rid AND state='reserved'"); $r = [true, 'Rezerv ləğv edildi.']; } else { $conn->query("UPDATE product_reservations SET state='cancelled' WHERE product_id=$pid AND state='reserved'"); $r = [true, 'Bu məhsulun bütün rezervləri ləğv edildi.']; }
        } elseif ($a === 'del') {
            $tot = (int)(d_one($conn, "SELECT COALESCE(SUM(say),0) n FROM product_stock WHERE product_id=$pid")['n'] ?? 0);
            $ord = d_table($conn, 'sifarisler') && d_col($conn, 'sifarisler', 'product_id') ? (int)(d_one($conn, "SELECT COUNT(*) n FROM sifarisler WHERE product_id=$pid")['n'] ?? 0) : 0;
            $rvd = (int)(d_one($conn, "SELECT COALESCE(SUM(qty),0) n FROM product_reservations WHERE product_id=$pid AND state='reserved'")['n'] ?? 0);
            if ($rvd > 0) $r = [false, 'Bu məhsul üçün sifarişlərdə ' . $rvd . ' ədəd rezerv var. Məhsulun «Əməliyyat» menyusunda «Rezervlər» siyahısından ləğv edin, sonra silin.'];
            elseif ($ord > 0) $r = [false, 'Bu məhsul ' . $ord . ' sifarişdə istifadə olunub, silinə bilməz. Əvəzinə «📦 Arxivə at» düyməsini istifadə edin: məhsul siyahıdan və yeni sifarişlərdən yox olur, köhnə sifarişlər pozulmur.'];
            else { $conn->query("DELETE FROM product_stock WHERE product_id=$pid"); $conn->query("DELETE FROM product_history WHERE product_id=$pid"); $conn->query("DELETE FROM products WHERE id=$pid"); $r = [true, 'Məhsul silindi' . ($tot > 0 ? ' (anbardakı ' . $tot . ' ədəd qalıq da silindi).' : '.')]; }
        }
    }
    $_SESSION['hz_flash'] = $r; $_SESSION['hz_where'] = strpos((string)($_POST['act'] ?? ''), 'anbar_') === 0 ? 'anbarlar' : ''; header('Location: hazir_mehsullar.php' . (($_GET['kat'] ?? '') !== '' ? '?kat=' . (int)$_GET['kat'] : '') . ($_SESSION['hz_where'] !== '' ? '#anbarlar' : '')); exit;
}

$ans = hz_anbarlar($conn); $stock = hz_stock($conn); $resv = hz_reserved($conn);
$resList = []; $hasOrd = d_table($conn, 'sifarisler');
foreach (d_rows($conn, "SELECT r.id, r.order_id, r.product_id, r.qty, " . ($hasOrd ? "s.sifaris_id AS kod, s.musteri_adi" : "'' AS kod, '' AS musteri_adi") . " FROM product_reservations r " . ($hasOrd ? "LEFT JOIN sifarisler s ON s.id=r.order_id " : '') . "WHERE r.state='reserved' ORDER BY r.id") as $rr) $resList[(int)$rr['product_id']][] = $rr;
$kats = []; foreach (d_rows($conn, 'SELECT id, ad FROM kateqoriyalar ORDER BY ad') as $r0) $kats[(int)$r0['id']] = (string)$r0['ad'];
$q = trim((string)($_GET['q'] ?? '')); $kat = (int)($_GET['kat'] ?? 0); $f = (string)($_GET['f'] ?? ''); $hid = (int)($_GET['h'] ?? 0);
$all = d_rows($conn, 'SELECT * FROM products ORDER BY id DESC'); $nArx = count(array_filter($all, fn($x) => (int)($x['arxiv'] ?? 0) === 1)); $rows = []; $tot = 0; $totRes = 0; $nZero = 0; $val = 0.0;
foreach ($all as $p) {
    $id = (int)$p['id']; $per = $stock[$id] ?? []; $ph = array_sum($per); $rs = $resv[$id] ?? 0; $p['per'] = $per; $p['ph'] = $ph; $p['rs'] = $rs; $p['free'] = $ph - $rs;
    $isArx = (int)($p['arxiv'] ?? 0) === 1;
    if ($f === 'arxiv') { if (!$isArx) continue; } elseif ($isArx) continue;
    $tot += $ph; $totRes += $rs; if ($ph <= 0) $nZero++; $val += $ph * (float)$p['qiymet'];
    if ($kat > 0 && (int)($p['kateqoriya_id'] ?? 0) !== $kat) continue;
    if ($q !== '' && mb_stripos((string)$p['ad'] . ' ' . (string)($p['kod'] ?? ''), $q) === false) continue;
    if ($f === 'bos' && $ph > 0) continue; if ($f === 'var' && $ph <= 0) continue; if ($f === 'rezerv' && $rs <= 0) continue;
    $rows[] = $p;
}
$hist = $hid > 0 ? d_rows($conn, "SELECT * FROM product_history WHERE product_id=$hid ORDER BY id DESC LIMIT 80") : [];
$tipL = ['artim' => '▲ Artım', 'azalma' => '▼ Azalma', 'kocurme' => '⇄ Köçürmə', 'satis' => '🛒 Satış'];
axca_layout_start('Hazır məhsullar', 'products');
?>
<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><h1 style="margin:0">Hazır məhsullar</h1><span style="margin-left:auto;display:flex;gap:8px;flex-wrap:wrap"><a class="btn ghost" href="#anbarlar">🏬 Anbarlar</a><a class="btn" href="#yeni">+ Yeni hazır məhsul</a></span></div>
<?php if ($msg && $msgAt !== 'anbarlar'): ?><div class="warn" style="margin-top:12px;<?= $msg[0] ? 'background:#e8f7ee;color:#116b35;border-color:#9ad3b0' : 'background:#fdecea;color:#7f1d1d;border-color:#f5b5b0' ?>"><?= axca_h($msg[1]) ?></div><?php endif; ?>
<div class="kpis" style="margin-top:12px">
  <div class="card kpi"><div class="l">Məhsul növü</div><div class="v"><?= count($all) ?></div></div>
  <div class="card kpi"><div class="l">Anbarda cəmi</div><div class="v"><?= $tot ?></div></div>
  <div class="card kpi"><div class="l">Sifarişə ayrılıb</div><div class="v"><?= $totRes ?></div></div>
  <div class="card kpi"><div class="l">Stoku bitmiş</div><div class="v" style="color:var(<?= $nZero ? '--bad' : '--good' ?>)"><?= $nZero ?></div></div>
  <div class="card kpi"><div class="l">Stok dəyəri</div><div class="v" style="font-size:20px"><?= axca_h(number_format($val, 2, '.', ' ')) ?> ₼</div></div>
</div>
<section class="card" style="margin-top:12px"><form method="get" style="display:flex;gap:8px;flex-wrap:wrap">
  <select class="inp" name="kat" style="width:auto" onchange="this.form.submit()"><option value="0">Bütün kateqoriyalar</option><?php foreach ($kats as $id => $ad): ?><option value="<?= $id ?>" <?= $kat === $id ? 'selected' : '' ?>><?= axca_h($ad) ?></option><?php endforeach; ?></select>
  <input class="inp" type="search" name="q" value="<?= axca_h($q) ?>" placeholder="Ad və ya kod ilə axtar" style="flex:1;min-width:180px">
  <select class="inp" name="f" style="width:auto" onchange="this.form.submit()"><option value="">Hamısı</option><option value="var" <?= $f === 'var' ? 'selected' : '' ?>>Stokda olanlar</option><option value="bos" <?= $f === 'bos' ? 'selected' : '' ?>>Stoku bitənlər</option><option value="rezerv" <?= $f === 'rezerv' ? 'selected' : '' ?>>Sifarişə ayrılanlar</option><option value="arxiv" <?= $f === 'arxiv' ? 'selected' : '' ?>>📦 Arxiv (<?= $nArx ?>)</option></select>
  <button class="btn" type="submit">Axtar</button></form></section>

<?php if ($hid > 0): $hp = null; foreach ($all as $x) if ((int)$x['id'] === $hid) $hp = $x; if ($hp): ?>
<section class="card" style="margin-top:12px;border-left:4px solid #257de0"><div style="display:flex;gap:8px;align-items:center"><h3 style="margin:0">Tarixçə: <?= axca_h($hp['ad']) ?></h3><a class="btn ghost" style="margin-left:auto" href="hazir_mehsullar.php">Bağla</a></div>
<div class="scroll"><table class="rt"><thead><tr><th>Tarix</th><th>Anbar</th><th>Hərəkət</th><th class="n">Miqdar</th><th>Qeyd</th></tr></thead><tbody>
<?php foreach ($hist as $h): ?><tr><td data-l="Tarix"><?= axca_h(substr((string)$h['tarix'], 0, 16)) ?></td><td data-l="Anbar"><?= axca_h($ans[(int)$h['anbar_id']] ?? '—') ?></td><td data-l="Hərəkət"><?= axca_h($tipL[(string)$h['tip']] ?? (string)$h['tip']) ?></td><td class="n" data-l="Miqdar"><b style="color:<?= (int)$h['miqdar'] >= 0 ? '#166534' : '#991b1b' ?>"><?= (int)$h['miqdar'] > 0 ? '+' : '' ?><?= (int)$h['miqdar'] ?></b></td><td data-l="Qeyd"><?= axca_h((string)$h['qeyd']) ?></td></tr><?php endforeach; ?>
<?php if (!$hist): ?><tr><td colspan="5" class="muted" style="padding:14px">Hərəkət yoxdur.</td></tr><?php endif; ?></tbody></table></div></section><?php endif; endif; ?>

<section class="card" style="margin-top:12px;padding:0"><div class="scroll"><table class="rt"><thead><tr><th></th><th>Məhsul</th><th>Ölçü (en×dər×hünd)</th><th>Rəng</th><th class="n">Qiymət ₼</th><?php foreach ($ans as $an): ?><th class="n"><?= axca_h($an) ?></th><?php endforeach; ?><th class="n">Cəmi</th><th class="n">Ayrılıb</th><th class="n">Əlçatan</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $p): $id = (int)$p['id']; $dim = array_filter([(float)$p['en'], (float)$p['derinlik'], (float)$p['hundurluk']]); ?>
<tr><td><?php if (trim((string)($p['sekil'] ?? '')) !== ''): ?><img src="<?= axca_h((string)$p['sekil']) ?>" alt="" style="width:44px;height:44px;object-fit:cover;border-radius:6px"><?php endif; ?></td>
<td data-l="Məhsul"><b><?= axca_h($p['ad']) ?></b><?= trim((string)($p['kod'] ?? '')) !== '' ? '<br><small class="muted">' . axca_h($p['kod']) . '</small>' : '' ?><?= isset($kats[(int)($p['kateqoriya_id'] ?? 0)]) ? '<br><small class="muted">' . axca_h($kats[(int)$p['kateqoriya_id']]) . '</small>' : '' ?></td>
<td data-l="Ölçü"><?= $dim ? axca_h(rtrim(rtrim(number_format((float)$p['en'], 1, '.', ''), '0'), '.') . '×' . rtrim(rtrim(number_format((float)$p['derinlik'], 1, '.', ''), '0'), '.') . '×' . rtrim(rtrim(number_format((float)$p['hundurluk'], 1, '.', ''), '0'), '.')) : '—' ?></td>
<td data-l="Rəng"><?= axca_h(trim((string)($p['metal_rengi'] ?? '') . ' / ' . (string)($p['laminant_rengi'] ?? ''), ' /')) ?: '—' ?></td>
<td class="n" data-l="Qiymət"><?= axca_h(number_format((float)$p['qiymet'], 2, '.', ' ')) ?></td>
<?php foreach ($ans as $aid => $an): ?><td class="n" data-l="<?= axca_h($an) ?>"><?= (int)($p['per'][$aid] ?? 0) ?></td><?php endforeach; ?>
<td class="n" data-l="Cəmi"><b><?= (int)$p['ph'] ?></b></td><td class="n" data-l="Ayrılıb"><?= $p['rs'] > 0 ? (int)$p['rs'] : '—' ?></td>
<td class="n" data-l="Əlçatan"><b style="color:<?= $p['free'] > 0 ? '#166534' : '#991b1b' ?>"><?= (int)$p['free'] ?></b></td>
<td><details><summary style="cursor:pointer;color:var(--accent,#257de0)">Əməliyyat</summary>
  <form method="post" style="display:flex;gap:4px;flex-wrap:wrap;margin-top:6px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="adjust"><input type="hidden" name="pid" value="<?= $id ?>">
    <select class="inp" name="anbar" style="width:auto"><?php foreach ($ans as $aid => $an): ?><option value="<?= $aid ?>"><?= axca_h($an) ?></option><?php endforeach; ?></select>
    <select class="inp" name="tip" style="width:auto"><option value="giris">+ Giriş</option><option value="cixis">− Çıxış</option><option value="sayim">Sayım</option></select>
    <input class="inp" type="number" name="q" min="0" style="width:80px" placeholder="Say" required><input class="inp" name="qeyd" placeholder="Qeyd" style="width:110px"><button class="btn" type="submit">OK</button></form>
  <?php if (count($ans) > 1): ?><form method="post" style="display:flex;gap:4px;flex-wrap:wrap;margin-top:6px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="transfer"><input type="hidden" name="pid" value="<?= $id ?>">
    <select class="inp" name="from" style="width:auto"><?php foreach ($ans as $aid => $an): ?><option value="<?= $aid ?>"><?= axca_h($an) ?></option><?php endforeach; ?></select><span>→</span>
    <select class="inp" name="to" style="width:auto"><?php foreach ($ans as $aid => $an): ?><option value="<?= $aid ?>"><?= axca_h($an) ?></option><?php endforeach; ?></select>
    <input class="inp" type="number" name="q" min="1" style="width:80px" placeholder="Say" required><button class="btn ghost" type="submit">⇄ Köçür</button></form><?php endif; ?>
  <details style="margin-top:6px"><summary style="cursor:pointer">✎ Məlumatları düzəlt</summary><form method="post" style="display:grid;grid-template-columns:repeat(2,minmax(120px,1fr));gap:4px;margin-top:6px;min-width:280px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="edit"><input type="hidden" name="pid" value="<?= $id ?>">
    <input class="inp" name="ad" value="<?= axca_h($p['ad']) ?>" placeholder="Ad" required style="grid-column:1/3"><input class="inp" name="kod" value="<?= axca_h((string)($p['kod'] ?? '')) ?>" placeholder="Kod">
    <select class="inp" name="kat"><option value="0">Kateqoriyasız</option><?php foreach ($kats as $kid => $kad): ?><option value="<?= $kid ?>" <?= (int)($p['kateqoriya_id'] ?? 0) === $kid ? 'selected' : '' ?>><?= axca_h($kad) ?></option><?php endforeach; ?></select>
    <input class="inp" name="qiymet" value="<?= axca_h((string)(float)$p['qiymet']) ?>" placeholder="Qiymət"><span></span>
    <input class="inp" name="en" value="<?= axca_h((string)(float)$p['en']) ?>" placeholder="En"><input class="inp" name="derinlik" value="<?= axca_h((string)(float)$p['derinlik']) ?>" placeholder="Dərinlik"><input class="inp" name="hundurluk" value="<?= axca_h((string)(float)$p['hundurluk']) ?>" placeholder="Hündürlük"><span></span>
    <input class="inp" name="metal_rengi" value="<?= axca_h((string)($p['metal_rengi'] ?? '')) ?>" placeholder="Metal rəngi"><input class="inp" name="laminant_rengi" value="<?= axca_h((string)($p['laminant_rengi'] ?? '')) ?>" placeholder="Laminant rəngi">
    <button class="btn" type="submit" style="grid-column:1/3">Saxla</button></form></details>
  <?php if (!empty($resList[$id])): ?><div style="margin-top:8px;padding:8px;border:1px solid #fcd34d;background:#fffbeb;border-radius:8px;font-size:13px"><b>Rezervlər (<?= (int)$p['rs'] ?> ədəd):</b>
    <?php foreach ($resList[$id] as $rr): ?><div style="display:flex;gap:6px;align-items:center;margin-top:4px"><a href="sifaris_bax.php?id=<?= (int)$rr['order_id'] ?>" target="_blank"><?= axca_h((string)($rr['kod'] ?: '#' . $rr['order_id'])) ?></a><span class="muted"><?= axca_h((string)$rr['musteri_adi']) ?></span> <b>×<?= (int)$rr['qty'] ?></b>
      <form method="post" style="margin-left:auto" onsubmit="return confirm('Bu sifarişin rezervi ləğv edilsin?')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="res_cancel"><input type="hidden" name="rid" value="<?= (int)$rr['id'] ?>"><button class="btn ghost" type="submit">Ləğv</button></form></div><?php endforeach; ?>
    <form method="post" style="margin-top:6px" onsubmit="return confirm('Bütün rezervlər ləğv edilsin? Sifarişlər bu məhsulsuz qalacaq.')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="res_cancel"><input type="hidden" name="pid" value="<?= $id ?>"><button class="btn ghost" style="color:#b91c1c" type="submit">Hamısını ləğv et</button></form></div><?php endif; ?>
  <div style="display:flex;gap:10px;align-items:center;margin-top:6px"><a href="hazir_mehsullar.php?h=<?= $id ?>">📜 Tarixçə</a>
  <form method="post" onsubmit="return confirm('<?= (int)($p['arxiv'] ?? 0) ? 'Arxivdən qaytarılsın?' : 'Arxivə atılsın? Siyahıdan və yeni sifarişlərdən yox olacaq, köhnə sifarişlər dəyişməyəcək.' ?>')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="arxiv"><input type="hidden" name="pid" value="<?= $id ?>"><input type="hidden" name="v" value="<?= (int)($p['arxiv'] ?? 0) ? 0 : 1 ?>"><button class="btn ghost" type="submit"><?= (int)($p['arxiv'] ?? 0) ? '↩ Bərpa et' : '📦 Arxivə at' ?></button></form>
  <form method="post" onsubmit="return confirm('«<?= axca_h(addslashes($p['ad'])) ?>» silinsin?<?= (int)$p['ph'] > 0 ? ' Anbardakı ' . (int)$p['ph'] . ' ədəd qalıq da silinəcək.' : '' ?>')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="del"><input type="hidden" name="pid" value="<?= $id ?>"><button class="btn ghost" style="color:#b91c1c" type="submit">🗑 Sil</button></form></div></details></td></tr>
<?php endforeach; if (!$rows): ?><tr><td colspan="<?= 9 + count($ans) ?>" class="muted" style="padding:16px">Hazır məhsul tapılmadı.</td></tr><?php endif; ?></tbody></table></div></section>

<style>.fgrid label{display:flex;flex-direction:column;gap:4px;font-size:13px;color:#555}.fgrid .inp,.fgrid select{width:100%;box-sizing:border-box}</style>
<section class="card" id="yeni" style="margin-top:12px"><h3 style="margin-top:0">+ Yeni hazır məhsul</h3>
  <form method="post" enctype="multipart/form-data" class="fgrid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:8px;align-items:end"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="add">
    <label>Ad<input class="inp" name="ad" required></label><label>Kod<input class="inp" name="kod"></label>
    <label>Kateqoriya<select class="inp" name="kat"><option value="0">—</option><?php foreach ($kats as $kid => $kad): ?><option value="<?= $kid ?>"><?= axca_h($kad) ?></option><?php endforeach; ?></select></label><label>və ya yeni kateqoriya<input class="inp" name="kat_new"></label>
    <label>Qiymət ₼<input class="inp" name="qiymet" value="0"></label><label>En (sm)<input class="inp" name="en"></label><label>Dərinlik (sm)<input class="inp" name="derinlik"></label><label>Hündürlük (sm)<input class="inp" name="hundurluk"></label>
    <label>Metal rəngi<input class="inp" name="metal_rengi"></label><label>Laminant rəngi<input class="inp" name="laminant_rengi"></label>
    <label>Başlanğıc say<input class="inp" type="number" name="stok" min="0" value="0"></label><label>Anbar<select class="inp" name="anbar"><?php foreach ($ans as $aid => $an): ?><option value="<?= $aid ?>"><?= axca_h($an) ?></option><?php endforeach; ?></select></label>
    <label>Şəkil<input class="inp" type="file" name="sekil" accept="image/*"></label><button class="btn" type="submit">Əlavə et</button></form></section>

<section class="card" id="anbarlar" style="margin-top:12px"><h3 style="margin-top:0">Anbarlar</h3>
  <?php if ($msg && $msgAt === 'anbarlar'): ?><div class="warn" style="margin-bottom:10px;<?= $msg[0] ? 'background:#e8f7ee;color:#116b35;border-color:#9ad3b0' : 'background:#fdecea;color:#7f1d1d;border-color:#f5b5b0' ?>"><?= axca_h($msg[1]) ?></div><?php endif; ?>
  <?php foreach ($ans as $aid => $an): $sm = 0; foreach ($stock as $per) $sm += (int)($per[$aid] ?? 0); ?>
  <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;padding:6px 0;border-top:1px solid #e5e7eb">
    <form method="post" style="display:flex;gap:6px;flex:1;min-width:220px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="anbar_ren"><input type="hidden" name="aid" value="<?= $aid ?>"><input class="inp" name="ad" value="<?= axca_h($an) ?>"><button class="btn ghost" type="submit">Adı dəyiş</button></form>
    <span class="muted">stok: <?= $sm ?> ədəd</span>
    <form method="post" style="display:flex;gap:4px;align-items:center" onsubmit="return confirm('Anbar silinsin?')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="anbar_del"><input type="hidden" name="aid" value="<?= $aid ?>">
      <?php if (count($ans) > 1): ?><select class="inp" name="to" style="width:auto" title="Qalıq varsa bura köçürülür"><option value="0">Qalıq köçürmə</option><?php foreach ($ans as $a2 => $n2) { if ($a2 === $aid) continue; ?><option value="<?= $a2 ?>">→ <?= axca_h($n2) ?></option><?php } ?></select><?php endif; ?><button class="btn ghost" style="color:#b91c1c" type="submit">🗑 Sil</button></form></div><?php endforeach; ?>
  <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="anbar_add"><input class="inp" name="ad" placeholder="Yeni anbar adı" required style="flex:1;min-width:200px"><button class="btn" type="submit">+ Anbar əlavə et</button></form></section>
<?php axca_layout_end();
