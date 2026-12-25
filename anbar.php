<?php
/** anbar.php - vahid anbar: material, aksesuar, detal və s. bir siyahıda; qalıq, rezerv, əlçatan, tarixçə. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/anbar_qr_lib.php';
an_q_ensure($conn); $uid = (int)($_SESSION['user_id'] ?? 0);
$msg = $_SESSION['an_flash'] ?? null; unset($_SESSION['an_flash']);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $msg = [false, 'Sessiya xətası, səhifəni yeniləyin.'];
    else {
        $a = (string)($_POST['act'] ?? ''); $mid = (int)($_POST['mid'] ?? 0);
        if ($a === 'inline') {
            header('Content-Type: application/json; charset=utf-8'); $f = (string)($_POST['f'] ?? ''); $v = trim((string)($_POST['v'] ?? ''));
            if ($f === 'ad' || $f === 'olcu') {
                if ($mid <= 0 || ($f === 'ad' && mb_strlen($v) < 2)) { echo json_encode(['ok' => false, 'msg' => 'Ad ən azı 2 simvol olmalıdır.']); exit; }
                $col = $f === 'ad' ? 'ad' : 'olcu'; $st = $conn->prepare("UPDATE materiallar SET $col=? WHERE id=?"); $st->bind_param('si', $v, $mid); $st->execute(); $st->close();
                echo json_encode(['ok' => true, 'msg' => 'OK']); exit;
            }
            $v = str_replace(',', '.', $v);
            if (!is_numeric($v) || (float)$v < 0 || $mid <= 0) { echo json_encode(['ok' => false, 'msg' => 'Düzgün rəqəm yazın.']); exit; }
            if ($f === 'stok') $r = an_adjust($conn, $mid, 'sayim', an_q($v), 'Sürətli düzəliş (cədvəldən)', $uid);
            elseif ($f === 'limit') { $n = (int)round((float)$v); $st = $conn->prepare('UPDATE materiallar SET limit_say=? WHERE id=?'); $st->bind_param('ii', $n, $mid); $st->execute(); $st->close(); $r = [true, 'OK']; }
            elseif ($f === 'qiymet') { $n = (float)$v; $st = $conn->prepare('UPDATE materiallar SET vahid_qiymet=? WHERE id=?'); $st->bind_param('di', $n, $mid); $st->execute(); $st->close(); $r = [true, 'OK']; }
            else $r = [false, 'Tanınmadı.'];
            echo json_encode(['ok' => (bool)$r[0], 'msg' => (string)$r[1]]); exit;
        }
        if ($a === 'hazir') $_SESSION['an_flash'] = an_hazir_add($conn, (array)($_POST['h'] ?? []), $uid);
        elseif ($a === 'add') {
            $r = an_add_material($conn, (string)($_POST['ad'] ?? ''), (int)($_POST['kat'] ?? 0), (string)($_POST['kat_new'] ?? ''), trim((string)($_POST['olcu'] ?? '')), (string)($_POST['vahid'] ?? 'eded'), an_q($_POST['stok'] ?? 0), an_q($_POST['limit'] ?? 0), (float)str_replace(',', '.', (string)($_POST['qiymet'] ?? '0')), $uid);
            $_SESSION['an_flash'] = [$r[0], $r[0] ? 'Material əlavə olundu.' : $r[1]];
        } elseif ($a === 'copy') {
            $r = an_copy_material($conn, $mid, (string)($_POST['olcu'] ?? ''));
            $_SESSION['an_flash'] = [$r[0], $r[0] ? 'Kopyalandı. Qalıq 0-dır, lazım olsa rəqəmə basıb dəyişin.' : $r[1]];
        } elseif ($a === 'bulk_copy') {
            $ids = array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])))); $sizes = array_values(array_filter(array_map('trim', preg_split('/[\n,;]+/', (string)($_POST['olcu'] ?? '')))));
            if (!$ids) $_SESSION['an_flash'] = [false, 'Heç bir sətir seçilməyib.'];
            elseif (!$sizes) $_SESSION['an_flash'] = [false, 'Yeni ölçü(lər)i yazın (vergüllə ayırın).'];
            else {
                $ok = 0; $skip = [];
                foreach ($ids as $i1) foreach ($sizes as $sz) { $r = an_copy_material($conn, (int)$i1, $sz); if ($r[0]) $ok++; else $skip[] = $r[1]; }
                $_SESSION['an_flash'] = [$ok > 0, $ok . ' yeni sətir yaradıldı.' . ($skip ? ' Keçildi: ' . implode('; ', array_slice($skip, 0, 5)) . (count($skip) > 5 ? '…' : '') : '')];
            }
        } elseif ($a === 'adjust') {
            $_SESSION['an_flash'] = an_adjust($conn, $mid, (string)($_POST['tip'] ?? 'giris'), an_q($_POST['q'] ?? 0), trim((string)($_POST['qeyd'] ?? '')), $uid);
        } elseif ($a === 'meta') {
            $lim = max(0, (int)($_POST['limit'] ?? 0)); $qy = (float)str_replace(',', '.', (string)($_POST['qiymet'] ?? '0')); $ol = trim((string)($_POST['olcu'] ?? ''));
            $st = $conn->prepare('UPDATE materiallar SET limit_say=?, vahid_qiymet=?, olcu=? WHERE id=?'); $st->bind_param('idsi', $lim, $qy, $ol, $mid); $st->execute(); $st->close();
            $_SESSION['an_flash'] = [true, 'Yadda saxlandı.'];
        }
        elseif ($a === 'kat_add') {
            $n = trim((string)($_POST['ad'] ?? ''));
            if (mb_strlen($n) < 2) $_SESSION['an_flash'] = [false, 'Kateqoriya adını yazın.'];
            elseif (d_one($conn, "SELECT id FROM material_kateqoriyalar WHERE ad='" . $conn->real_escape_string($n) . "' LIMIT 1")) $_SESSION['an_flash'] = [false, 'Bu kateqoriya artıq var.'];
            else { $st = $conn->prepare('INSERT INTO material_kateqoriyalar (ad) VALUES (?)'); $st->bind_param('s', $n); $st->execute(); $st->close(); $_SESSION['an_flash'] = [true, 'Kateqoriya yaradıldı.']; }
        } elseif ($a === 'kat_ren') {
            $n = trim((string)($_POST['ad'] ?? '')); $kid = (int)($_POST['kid'] ?? 0);
            if (mb_strlen($n) < 2 || $kid <= 0) $_SESSION['an_flash'] = [false, 'Ad yazın.'];
            else { $st = $conn->prepare('UPDATE material_kateqoriyalar SET ad=? WHERE id=?'); $st->bind_param('si', $n, $kid); $st->execute(); $st->close(); $_SESSION['an_flash'] = [true, 'Kateqoriya adı dəyişdi.']; }
        } elseif ($a === 'kat_del') {
            $kid = (int)($_POST['kid'] ?? 0); $cc = an_catcol($conn);
            $cnt = $kid > 0 && $cc !== '' ? (int)(d_one($conn, "SELECT COUNT(*) n FROM materiallar WHERE $cc=$kid")['n'] ?? 0) : 0;
            if ($cnt > 0) $_SESSION['an_flash'] = [false, 'Kateqoriyada ' . $cnt . ' material var. Əvvəl onları silin və ya başqa kateqoriyaya keçirin.'];
            else { $conn->query("DELETE FROM material_kateqoriyalar WHERE id=$kid"); $_SESSION['an_flash'] = [true, 'Kateqoriya silindi.']; }
        } elseif ($a === 'mat_cat') {
            $cc = an_catcol($conn); $kid = (int)($_POST['kid'] ?? 0);
            if ($cc !== '' && $mid > 0) { $kv = $kid > 0 ? (string)$kid : 'NULL'; $conn->query("UPDATE materiallar SET $cc=$kv WHERE id=$mid"); }
            $_SESSION['an_flash'] = [true, 'Kateqoriya dəyişdi.'];
        } elseif ($a === 'mat_del') {
            $used = (int)(d_one($conn, "SELECT COUNT(*) n FROM sifaris_aksesuar WHERE material_id=$mid AND status='gozleyir' AND miqdar>verilen")['n'] ?? 0);
            require_once __DIR__ . '/inc/usta_lib.php'; $ub = 0; foreach (us_uzerinde($conn) as $x) foreach ($x as $y) foreach ($y as $z) if ((int)$z['material_id'] === $mid) $ub += $z['q'] + $z['gonder'];
            if ($ub > 0) $_SESSION['an_flash'] = [false, 'Bu maldan ' . an_fmt((float)$ub) . ' ustalardadır. Əvvəl geri götürün və ya istifadə olunmuş yazın.'];
            elseif ($used > 0) $_SESSION['an_flash'] = [false, 'Bu material ' . $used . ' sifarişdə hələ gözlənilir. Əvvəl sifarişdən çıxarın.'];
            else {
                $conn->query("DELETE FROM anbar_alis WHERE material_id=$mid AND status<>'yolda'"); $conn->query("UPDATE anbar_alis SET status='legv' WHERE material_id=$mid AND status='yolda'");
                $conn->query("DELETE FROM materiallar WHERE id=$mid"); $conn->query("DELETE FROM material_history WHERE material_id=$mid");
                $_SESSION['an_flash'] = [true, 'Material silindi.'];
            }
        }
    }
    if ($eu = an_yeni_url('anbar', $_SESSION['an_flash'] ?? null)) { unset($_SESSION['an_flash']); header('Location: ' . $eu); exit; }   // yeni mal → QR etiketi dərhal açılır
    if ($msg === null || ($_SESSION['an_flash'] ?? null)) { header('Location: anbar.php' . (($_GET['kat'] ?? '') !== '' ? '?kat=' . (int)$_GET['kat'] : '')); exit; }
}

$mats = an_materials($conn); $dem = an_demand($conn, $mats); $way = an_onway($conn); $cats = an_cats($conn);
$kat = (int)($_GET['kat'] ?? 0); $q = trim((string)($_GET['q'] ?? '')); $f = (string)($_GET['f'] ?? ''); $hid = (int)($_GET['h'] ?? 0);
$rows = []; $nOut = 0; $nLow = 0; $nShort = 0; $val = 0.0; $byCat = [];
foreach ($mats as $id => $m) {
    $res = (float)($dem[$id]['res'] ?? 0); $short = (float)($dem[$id]['short'] ?? 0); $free = $m['stok_say'] - $res;
    $m['res'] = $res; $m['short'] = $short; $m['free'] = $free; $m['way'] = $way[$id] ?? 0;
    $m['st'] = $short > 0 ? 'short' : ($m['stok_say'] <= 0 ? 'out' : ($m['limit_say'] > 0 && $free <= $m['limit_say'] ? 'low' : 'ok'));
    $byCat[$m['kat_id']] = ($byCat[$m['kat_id']] ?? 0) + 1; $val += max(0, $m['stok_say']) * (float)($m['vahid_qiymet'] ?? 0);
    if ($m['st'] === 'short') $nShort++; elseif ($m['st'] === 'out') $nOut++; elseif ($m['st'] === 'low') $nLow++;
    if ($kat > 0 && $m['kat_id'] !== $kat) continue;
    if ($q !== '' && mb_stripos((string)$m['ad'], $q) === false) continue;
    if ($f === 'az' && !in_array($m['st'], ['low', 'out', 'short'], true)) continue;
    if ($f === 'rezerv' && $res <= 0) continue;
    $rows[] = $m;
}
$stLab = ['ok' => ['Yetərli', '#dcfce7', '#166534'], 'low' => ['Az qalıb', '#fef3c7', '#92400e'], 'out' => ['Bitib', '#fee2e2', '#991b1b'], 'short' => ['Sifarişə çatmır', '#fee2e2', '#991b1b']];
$hist = $hid > 0 ? d_rows($conn, "SELECT h.*, " . (d_col($conn, 'material_history', 'sifaris_id') ? "s.sifaris_id AS kod" : "'' AS kod") . " FROM material_history h " . (d_col($conn, 'material_history', 'sifaris_id') ? 'LEFT JOIN sifarisler s ON s.id=h.sifaris_id ' : '') . "WHERE h.material_id=$hid ORDER BY h.id DESC LIMIT 60") : [];
axca_layout_start('Anbar', 'anbar'); an_nav('anbar');
?>
<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><h1 style="margin:0">Anbar</h1>
  <span style="margin-left:auto;display:flex;gap:8px;flex-wrap:wrap"><a class="btn ghost" href="#kateqoriyalar">🗂 Kateqoriyalar</a><a class="btn ghost" href="#hazir">📋 Hazır aksesuar siyahısı</a><a class="btn ghost" href="#yeni">+ Yeni material</a><a class="btn" href="anbar_alis.php">+ Alış yaz</a></span></div>
<?php if ($msg): ?><div class="warn" style="margin-top:12px;<?= $msg[0] ? 'background:#e8f7ee;color:#116b35;border-color:#9ad3b0' : 'background:#fdecea;color:#7f1d1d;border-color:#f5b5b0' ?>"><?= axca_h($msg[1]) ?></div><?php endif; ?>
<div class="kpis" style="margin-top:12px">
  <div class="card kpi"><div class="l">Cəmi material</div><div class="v"><?= count($mats) ?></div></div>
  <div class="card kpi"><div class="l">Sifarişə çatmır</div><div class="v" style="color:var(<?= $nShort ? '--bad' : '--good' ?>)"><?= $nShort ?></div></div>
  <div class="card kpi"><div class="l">Bitib</div><div class="v" style="color:var(<?= $nOut ? '--bad' : '--good' ?>)"><?= $nOut ?></div></div>
  <div class="card kpi"><div class="l">Az qalıb (limit)</div><div class="v"><?= $nLow ?></div></div>
  <div class="card kpi"><div class="l">Anbar dəyəri</div><div class="v" style="font-size:20px"><?= axca_h(number_format($val, 2, '.', ' ')) ?> ₼</div></div>
</div>

<section class="card" style="margin-top:12px">
  <form method="get" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
    <select class="inp" name="kat" style="width:auto" onchange="this.form.submit()"><option value="0">Bütün kateqoriyalar</option><?php foreach ($cats as $id => $ad): ?><option value="<?= $id ?>" <?= $kat === $id ? 'selected' : '' ?>><?= axca_h($ad) ?> (<?= (int)($byCat[$id] ?? 0) ?>)</option><?php endforeach; ?></select>
    <input class="inp" type="search" name="q" value="<?= axca_h($q) ?>" placeholder="Axtar: menteşə, tutacaq, laminant..." style="flex:1;min-width:180px">
    <select class="inp" name="f" style="width:auto" onchange="this.form.submit()"><option value="">Hamısı</option><option value="az" <?= $f === 'az' ? 'selected' : '' ?>>Yalnız az qalan / bitən / çatmayan</option><option value="rezerv" <?= $f === 'rezerv' ? 'selected' : '' ?>>Sifarişə ayrılanlar</option></select>
    <button class="btn" type="submit">Axtar</button>
  </form>
</section>

<?php if ($hid > 0 && isset($mats[$hid])): ?>
<section class="card" style="margin-top:12px;border-left:4px solid #257de0"><div style="display:flex;gap:8px;align-items:center"><h3 style="margin:0">Tarixçə: <?= axca_h($mats[$hid]['ad']) ?></h3><a class="btn ghost" style="margin-left:auto" href="anbar.php<?= $kat ? '?kat=' . $kat : '' ?>">Bağla</a></div>
<div class="scroll"><table class="rt"><thead><tr><th>Tarix</th><th>Hərəkət</th><th class="n">Miqdar</th><th>Sifariş</th><th>Qeyd</th></tr></thead><tbody>
<?php foreach ($hist as $h): $in = in_array($h['tip'], ['alinma', 'giris'], true); ?><tr><td data-l="Tarix"><?= axca_h(substr((string)$h['tarix'], 0, 16)) ?></td><td data-l="Hərəkət"><?= $in ? '<span style="color:#166534">▲ Giriş</span>' : '<span style="color:#991b1b">▼ Çıxış</span>' ?></td><td class="n" data-l="Miqdar"><?= (float)$h['miqdar'] == (int)$h['miqdar'] ? (int)$h['miqdar'] : axca_h((string)$h['miqdar']) ?></td><td data-l="Sifariş"><?= axca_h((string)($h['kod'] ?? '')) ?: '—' ?></td><td data-l="Qeyd"><?= axca_h((string)$h['qeyd']) ?></td></tr><?php endforeach; ?>
<?php if (!$hist): ?><tr><td colspan="5" class="muted" style="padding:14px">Hərəkət yoxdur.</td></tr><?php endif; ?></tbody></table></div></section>
<?php endif; ?>

<section class="card" style="margin-top:12px;padding:0"><div class="scroll"><table class="rt"><thead><tr><th style="width:28px"><input type="checkbox" id="selAll" title="Hamısını seç"></th><th>Material</th><th>Kateqoriya</th><th class="n">Qalıq</th><th class="n">Sifarişlərə ayrılıb</th><th class="n">Əlçatan</th><th class="n">Limit</th><th class="n">1 ədədi ₼</th><th class="n">Cəmi ₼</th><th>Vəziyyət</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $m): [$sl, $sb, $sf] = $stLab[$m['st']]; $d = $dem[(int)$m['id']] ?? null; ?>
<tr><td data-l="Seç"><input type="checkbox" class="selRow" name="ids[]" value="<?= (int)$m['id'] ?>" form="bulkForm"></td><td data-l="Material"><b class="ed ed-t" data-f="ad" data-m="<?= (int)$m['id'] ?>" data-v="<?= axca_h((string)$m['ad']) ?>" title="Adı dəyişmək üçün basın"><?= axca_h($m['ad']) ?></b><br><small class="ed ed-t <?= trim((string)($m['olcu'] ?? '')) === '' ? 'ed-empty' : 'muted' ?>" data-f="olcu" data-m="<?= (int)$m['id'] ?>" data-v="<?= axca_h((string)($m['olcu'] ?? '')) ?>" title="Ölçünü dəyişmək üçün basın"><?= trim((string)($m['olcu'] ?? '')) !== '' ? axca_h($m['olcu']) : '＋ ölçü' ?></small></td>
<td data-l="Kateqoriya"><?= axca_h($m['kat_ad']) ?></td>
<td class="n ed" data-l="Qalıq" data-f="stok" data-m="<?= (int)$m['id'] ?>" data-v="<?= an_fmt((float)$m['stok_say']) ?>" title="Dəyişmək üçün basın"><span><b><?= an_fmt((float)$m['stok_say']) ?></b> <small class="muted"><?= axca_h(an_vahid((string)$m['vahid'])) ?></small></span></td>
<td class="n" data-l="Ayrılıb"><?= $m['res'] > 0 ? '<span title="' . axca_h(implode(', ', array_map(fn($l) => $l['kod'] . ' ×' . $l['need'], $d['lines'] ?? []))) . '">' . an_fmt((float)$m['res']) . '</span>' : '—' ?></td>
<td class="n" data-l="Əlçatan"><b style="color:<?= $m['free'] > 0 ? '#166534' : '#991b1b' ?>"><?= an_fmt((float)$m['free']) ?></b></td>
<td class="n ed" data-l="Limit" data-f="limit" data-m="<?= (int)$m['id'] ?>" data-v="<?= an_fmt((float)$m['limit_say']) ?>" title="Dəyişmək üçün basın"><?= (float)$m['limit_say'] > 0 ? an_fmt((float)$m['limit_say']) : '—' ?></td>
<td class="n ed" data-l="Qiymət" data-f="qiymet" data-m="<?= (int)$m['id'] ?>" data-v="<?= axca_h((string)(float)($m['vahid_qiymet'] ?? 0)) ?>" title="Dəyişmək üçün basın"><?= (float)($m['vahid_qiymet'] ?? 0) > 0 ? axca_h(an_qiy((float)$m['vahid_qiymet'])) : '—' ?></td>
<td class="n" data-l="Cəmi ₼"><b><?= (float)($m['vahid_qiymet'] ?? 0) > 0 ? an_pul(max(0, (float)$m['stok_say']) * (float)$m['vahid_qiymet']) : '—' ?></b></td>
<td data-l="Vəziyyət"><span class="pill" style="background:<?= $sb ?>;color:<?= $sf ?>"><?= $sl ?></span><?= $m['short'] > 0 ? '<br><small style="color:#991b1b">çatmır: ' . an_fmt((float)$m['short']) . '</small>' : '' ?><?= $m['way'] > 0 ? '<br><small class="muted">yolda: ' . an_fmt((float)$m['way']) . '</small>' : '' ?></td>
<td><a class="btn ghost" style="padding:5px 9px" href="anbar_etiket.php?k=M-<?= (int)$m['id'] ?>&amp;geri=anbar" title="QR etiket çap et">🏷</a> <details style="display:inline-block"><summary style="cursor:pointer;color:var(--accent,#257de0)">Əməliyyat</summary>
  <form method="post" style="display:flex;gap:4px;flex-wrap:wrap;margin-top:6px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="adjust"><input type="hidden" name="mid" value="<?= (int)$m['id'] ?>">
    <select class="inp" name="tip" style="width:auto"><option value="giris">+ Giriş</option><option value="cixis">− Çıxış</option><option value="sayim">Sayım (qalığı təyin et)</option></select>
    <input class="inp" type="number" step="any" name="q" min="0" style="width:84px" placeholder="Say" required><input class="inp" name="qeyd" placeholder="Qeyd" style="width:120px"><button class="btn" type="submit">OK</button></form>
  <form method="post" style="display:flex;gap:4px;flex-wrap:wrap;margin-top:6px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="meta"><input type="hidden" name="mid" value="<?= (int)$m['id'] ?>">
    <input class="inp" type="number" step="any" name="limit" min="0" value="<?= an_fmt((float)$m['limit_say']) ?>" style="width:84px" title="Limit"><input class="inp" name="qiymet" value="<?= axca_h((string)($m['vahid_qiymet'] ?? 0)) ?>" style="width:84px" title="Qiymət"><input class="inp" name="olcu" value="<?= axca_h((string)($m['olcu'] ?? '')) ?>" placeholder="Ölçü" style="width:100px"><button class="btn ghost" type="submit">Saxla</button></form>
  <form method="post" style="display:flex;gap:4px;margin-top:6px" title="Eyni materialın başqa ölçüsü"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="copy"><input type="hidden" name="mid" value="<?= (int)$m['id'] ?>"><input class="inp" name="olcu" placeholder="Yeni ölçü" required style="width:110px"><button class="btn ghost" type="submit">⎘ Kopyala</button></form>
  <form method="post" style="display:flex;gap:4px;margin-top:6px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="mat_cat"><input type="hidden" name="mid" value="<?= (int)$m['id'] ?>">
    <select class="inp" name="kid" style="width:auto"><option value="0">Kateqoriyasız</option><?php foreach ($cats as $cid => $cad): ?><option value="<?= $cid ?>" <?= $cid === $m['kat_id'] ? 'selected' : '' ?>><?= axca_h($cad) ?></option><?php endforeach; ?></select><button class="btn ghost" type="submit">Köçür</button></form>
  <div style="display:flex;gap:10px;align-items:center;margin-top:6px"><a href="anbar.php?h=<?= (int)$m['id'] ?><?= $kat ? '&kat=' . $kat : '' ?>">📜 Tarixçə</a>
  <form method="post" onsubmit="return confirm('«<?= axca_h(addslashes($m['ad'])) ?>» silinsin? Tarixçəsi də silinəcək.')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="mat_del"><input type="hidden" name="mid" value="<?= (int)$m['id'] ?>"><button class="btn ghost" style="color:#b91c1c" type="submit">🗑 Sil</button></form></div></details></td></tr>
<?php endforeach; if (!$rows): ?><tr><td colspan="11" class="muted" style="padding:16px">Material tapılmadı.</td></tr><?php endif; ?></tbody></table></div></section>
<form method="post" id="bulkForm" style="display:none;position:sticky;bottom:10px;z-index:20;margin-top:10px;background:#0f172a;color:#fff;border-radius:12px;padding:10px 14px;gap:8px;align-items:center;flex-wrap:wrap;box-shadow:0 6px 24px rgba(0,0,0,.3)"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="bulk_copy">
  <b><span id="selN">0</span> seçilib</b><input class="inp" name="olcu" placeholder="Yeni ölçülər: 96 mm, 128 mm, 160 mm" style="flex:1;min-width:220px" required><button class="btn" type="submit">⎘ Seçilmişləri kopyala</button><button type="button" class="btn" style="background:#00b894" id="selLbl">🏷 Etiket çap et</button><button type="button" id="selClr" style="background:transparent;color:#fff;border:1px solid #64748b;border-radius:8px;padding:8px 14px;cursor:pointer">Ləğv</button></form>
<script>
(function(){const bar=document.getElementById('bulkForm'),n=document.getElementById('selN'),all=document.getElementById('selAll');
 const rows=()=>[...document.querySelectorAll('.selRow')];
 const upd=()=>{const c=rows().filter(x=>x.checked).length;n.textContent=c;bar.style.display=c?'flex':'none';if(all)all.checked=c>0&&c===rows().length;};
 document.addEventListener('change',e=>{if(e.target.classList.contains('selRow'))upd();});
 if(all)all.addEventListener('change',()=>{rows().forEach(x=>x.checked=all.checked);upd();});
 document.getElementById('selLbl').addEventListener('click',()=>{location.href='anbar_etiket.php?geri=anbar&k='+rows().filter(x=>x.checked).map(x=>'M-'+x.value).join(',');});
 document.getElementById('selClr').addEventListener('click',()=>{rows().forEach(x=>x.checked=false);upd();});})();
</script>

<section class="card" id="kateqoriyalar" style="margin-top:12px"><h3 style="margin-top:0">Kateqoriyalar</h3>
  <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:10px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="kat_add"><input class="inp" name="ad" placeholder="Yeni əsas kateqoriya (məs. Aksesuar, Menteşə, Tutacaq, MDF)" required style="flex:1;min-width:220px"><button class="btn" type="submit">+ Kateqoriya yarat</button></form>
  <?php foreach ($cats as $cid => $cad): ?><div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;padding:6px 0;border-top:1px solid #e5e7eb">
    <form method="post" style="display:flex;gap:6px;flex:1;min-width:220px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="kat_ren"><input type="hidden" name="kid" value="<?= $cid ?>"><input class="inp" name="ad" value="<?= axca_h($cad) ?>"><button class="btn ghost" type="submit">Adı dəyiş</button></form>
    <span class="muted"><?= (int)($byCat[$cid] ?? 0) ?> material</span>
    <form method="post" onsubmit="return confirm('Kateqoriya silinsin?')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="kat_del"><input type="hidden" name="kid" value="<?= $cid ?>"><button class="btn ghost" style="color:#b91c1c" type="submit">🗑 Sil</button></form></div><?php endforeach; ?>
  <?php if (!$cats): ?><div class="muted">Hələ kateqoriya yoxdur.</div><?php endif; ?></section>

<section class="card" id="hazir" style="margin-top:12px"><details><summary style="cursor:pointer;font-weight:700;font-size:16px">📋 Hazır aksesuar siyahısı</summary><p class="muted" style="font-size:13px">Lazım olanları işarələyin. Qalıq 0 ilə əlavə olunur, say və qiymət alış yazanda düşür. Artıq olanlar bağlıdır.</p>
  <form method="post"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="hazir">
  <?php $hv = []; foreach ($mats as $m) $hv[mb_strtolower($m['ad'] . '|' . ($m['olcu'] ?? ''))] = 1; foreach (AN_HAZIR as $hk => $hl): ?><fieldset style="border:1px solid var(--border);border-radius:10px;margin:0 0 10px;padding:8px 12px"><legend><label style="font-weight:700"><input type="checkbox" onchange="this.closest('fieldset').querySelectorAll('.hz:not(:disabled)').forEach(x=>x.checked=this.checked)"> <?= axca_h($hk) ?></label></legend><div style="display:flex;flex-wrap:wrap;gap:6px 18px"><?php foreach ($hl as $i => $x): $has = isset($hv[mb_strtolower($x[0] . '|' . $x[1])]); ?><label style="<?= $has ? 'opacity:.5' : '' ?>;padding:4px 0"><input type="checkbox" class="hz" name="h[]" value="<?= axca_h($hk . '|' . $i) ?>"<?= $has ? ' disabled checked' : '' ?>> <?= axca_h($x[0] . ($x[1] !== '' ? ' ' . $x[1] : '')) ?></label><?php endforeach; ?></div></fieldset><?php endforeach; ?>
  <button class="btn" type="submit">Seçilənləri əlavə et</button></form></details></section>

<style>.fgrid label{display:flex;flex-direction:column;gap:4px;font-size:13px;color:#555}.fgrid .inp,.fgrid select{width:100%;box-sizing:border-box}</style>
<section class="card" id="yeni" style="margin-top:12px"><h3 style="margin-top:0">+ Yeni material / aksesuar / detal</h3>
  <form method="post" class="fgrid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:8px;align-items:end"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="add">
    <label>Ad<input class="inp" name="ad" required placeholder="məs. Blum menteşə"></label>
    <label>Kateqoriya<select class="inp" name="kat"><option value="0">—</option><?php foreach ($cats as $id => $ad): ?><option value="<?= $id ?>"><?= axca_h($ad) ?></option><?php endforeach; ?></select></label>
    <label>və ya yeni kateqoriya<input class="inp" name="kat_new" placeholder="məs. Menteşələr"></label>
    <label>Ölçü / izah<input class="inp" name="olcu" placeholder="məs. 35 mm"></label>
    <label>Vahid<select class="inp" name="vahid"><?php foreach (AN_VAHID as $k => $v): ?><option value="<?= $k ?>"><?= $v ?></option><?php endforeach; ?></select></label>
    <label>Başlanğıc qalıq<input class="inp" type="number" step="any" name="stok" min="0" value="0"></label>
    <label>Limit (az qalanda xəbərdar)<input class="inp" type="number" step="any" name="limit" min="0" value="0"></label>
    <label>Qiymət ₼<input class="inp" name="qiymet" value="0"></label>
    <button class="btn" type="submit">Əlavə et</button></form></section>
<style>td.ed,.ed-t{cursor:pointer}.ed-empty{color:#b6bcc6;font-size:12px}td.ed:hover,.ed-t:hover{background:#eef5ff;outline:1px dashed #93c5fd}td.ed input{width:84px;text-align:right}.ed-t input{min-width:200px}</style>
<script>
document.addEventListener('click',function(e){
  const td=e.target.closest('.ed'); if(!td||td.querySelector('input')) return;
  const old=td.dataset.v, inp=document.createElement('input'); inp.className='inp'; inp.type='text'; if(!td.classList.contains('ed-t')) inp.inputMode='decimal'; inp.value=old; td.innerHTML=''; td.appendChild(inp); inp.focus(); inp.select();
  let done=false;
  const restore=()=>{ location.reload(); };
  const save=async()=>{ if(done) return; done=true;
    if(inp.value.trim()===String(old)){ restore(); return; }
    const fd=new FormData(); fd.append('csrf',<?= json_encode(axca_csrf()) ?>); fd.append('act','inline'); fd.append('mid',td.dataset.m); fd.append('f',td.dataset.f); fd.append('v',inp.value);
    try{ const r=await (await fetch('anbar.php',{method:'POST',body:fd,credentials:'same-origin'})).json(); if(!r.ok){ alert(r.msg||'Xəta'); } }catch(x){ alert('Şəbəkə xətası'); }
    restore(); };
  inp.addEventListener('keydown',ev=>{ if(ev.key==='Enter'){ev.preventDefault();save();} if(ev.key==='Escape'){done=true;restore();} });
  inp.addEventListener('blur',save);
});
</script>
<?php axca_layout_end();
