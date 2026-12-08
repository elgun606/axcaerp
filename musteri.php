<?php
/** musteri.php?k=<tel9> - müştəri kartı: bütün sifarişlər və ödənişlər, səviyyə, ballar, hədiyyələr, mesajlar. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/musteri_lib.php';
require_once __DIR__ . '/inc/kenar_musteri_ui.php';
$k = preg_replace('/\D/', '', (string)($_GET['k'] ?? ($_POST['k'] ?? '')));
$all = cu_all($conn, $k); $x = $all[$k] ?? null;
if (!$x) { http_response_code(404); axca_layout_start('Müştəri tapılmadı', 'musteriler'); echo '<div class="card">Müştəri tapılmadı. <a href="musteriler.php">Siyahıya qayıt</a></div>'; axca_layout_end(); exit; }
$login = (string)($_SESSION['login'] ?? '');
$flash = $_SESSION['mu_flash'] ?? null; unset($_SESSION['mu_flash']);
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $do = (string)($_POST['do'] ?? ''); $res = [false, 'Əməliyyat tanınmadı.'];
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $res = [false, 'Sessiya yenilənib.'];
    elseif ($do === 'profil') {
        $ad = mb_substr(trim((string)($_POST['ad'] ?? '')), 0, 160); $qy = mb_substr(trim((string)($_POST['qeyd'] ?? '')), 0, 3000);
        $st = $conn->prepare('INSERT INTO musteri_profil (tel9, ad, qeyd, created_at) VALUES (?,?,?,NOW()) ON DUPLICATE KEY UPDATE ad=VALUES(ad), qeyd=VALUES(qeyd)'); $st->bind_param('sss', $k, $ad, $qy); $st->execute(); $st->close();
        $res = [true, 'Yadda saxlandı.'];
    } elseif ($do === 'ball') {
        $n = (int)($_POST['say'] ?? 0); $sb = mb_substr(trim((string)($_POST['sebeb'] ?? '')), 0, 255); $sg = ($_POST['isare'] ?? '+') === '-' ? -1 : 1; $oid = (int)($_POST['sifaris_id'] ?? 0);
        if ($n <= 0) $res = [false, 'Bal sayı 0-dan böyük olmalıdır.'];
        elseif ($sg < 0 && $n > $x['ballar']) $res = [false, 'Müştərinin balı çatmır (var: ' . $x['ballar'] . ').'];
        else { $v = $n * $sg; $st = $conn->prepare('INSERT INTO musteri_ball (tel9, say, sebeb, sifaris_id, user_login, created_at) VALUES (?,?,?,?,?,NOW())'); $st->bind_param('sisis', $k, $v, $sb, $oid, $login); $st->execute(); $st->close(); $res = [true, ($sg > 0 ? '+' : '-') . $n . ' bal yazıldı.']; }
    } elseif ($do === 'hediyye') {
        $a = mb_substr(trim((string)($_POST['aciqlama'] ?? '')), 0, 255); $oid = (int)($_POST['sifaris_id'] ?? 0);
        if ($a === '') $res = [false, 'Hədiyyənin adını yazın.'];
        else { $st = $conn->prepare('INSERT INTO musteri_hediyye (tel9, aciqlama, sifaris_id, user_login, created_at) VALUES (?,?,?,?,NOW())'); $st->bind_param('ssis', $k, $a, $oid, $login); $st->execute(); $st->close(); $res = [true, 'Hədiyyə qeyd olundu.']; }
    } elseif ($do === 'km') {
        $res = km_act($conn, 'tel:' . $k, trim((string)($x['ad'] ?? '')), (string)($_POST['act'] ?? ''), $_POST, $login);
    } elseif ($do === 'mesaj') {
        $id = cu_msg_add($conn, $k, 'biz', (string)($_POST['metn'] ?? ''), (int)($_POST['sifaris_id'] ?? 0), $login); $res = $id ? [true, 'Mesaj göndərildi (müştəri öz hesabında görəcək).'] : [false, 'Mesaj boşdur.'];
    }
    $_SESSION['mu_flash'] = $res; header('Location: musteri.php?k=' . $k); exit;
}
$tiers = cu_tiers($conn); $t = $x['seviye']; $nx = cu_next_tier($tiers, $x['say']);
$bd = cu_ball_deyer($conn); $stMap = o_status_map($conn);
$token = cu_token($conn, $k); $portal = cu_portal_url($token);
$ids = array_map('intval', array_column($x['orders'], 'id'));
$codeOf = []; foreach ($x['orders'] as $o) $codeOf[(int)$o['id']] = $o['kod'];
$pays = [];
if ($ids && d_table($conn, 'satis_odenisleri') && d_col($conn, 'satis_odenisleri', 'satis_type')) {
    $am = d_pick($conn, 'satis_odenisleri', ['mebleg', 'amount']); $dt = d_pick($conn, 'satis_odenisleri', ['pay_dt', 'tarix', 'created_at']);
    $meth = d_col($conn, 'satis_odenisleri', 'method') ? 'method' : "''";
    $dp = d_col($conn, 'satis_odenisleri', 'deleted_at') ? ' AND deleted_at IS NULL' : '';
    if ($am !== '') $pays = d_rows($conn, "SELECT satis_id AS oid, `$am` AS am" . ($dt !== '' ? ", `$dt` AS dt" : ", '' AS dt") . ", $meth AS meth FROM satis_odenisleri WHERE satis_type='sifaris' AND satis_id IN (" . implode(',', $ids) . ")$dp ORDER BY " . ($dt !== '' ? "`$dt`" : 'id') . ' DESC');
}
$balls = d_rows($conn, "SELECT * FROM musteri_ball WHERE tel9='" . $conn->real_escape_string($k) . "' ORDER BY id DESC LIMIT 30");
$gifts = d_rows($conn, "SELECT * FROM musteri_hediyye WHERE tel9='" . $conn->real_escape_string($k) . "' ORDER BY id DESC LIMIT 30");
$msgs = d_rows($conn, "SELECT * FROM musteri_mesaj WHERE tel9='" . $conn->real_escape_string($k) . "' ORDER BY id DESC LIMIT 5");
$unr = (int)(d_one($conn, "SELECT COUNT(*) n FROM musteri_mesaj WHERE tel9='" . $conn->real_escape_string($k) . "' AND kim='musteri' AND oxundu=0")['n'] ?? 0);
$ph = mq_phone((string)$x['telefon']);
$waTxt = 'Salam' . ($x['ad'] !== '' ? ', ' . $x['ad'] : '') . '! Bütün sifarişlərinizi, ballarınızı və bizimlə mesajlaşmağı bu şəxsi linkdən idarə edə bilərsiniz: ' . $portal;
$pc = fn($v) => rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.');
axca_layout_start('Müştəri: ' . ($x['ad'] ?: $x['telefon']), 'musteriler');
?>
<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap"><a class="btn ghost" href="musteriler.php"><i class="bi bi-arrow-left"></i> Müştərilər</a>
  <h1 style="margin:0"><?= axca_h($x['ad'] !== '' ? $x['ad'] : $x['telefon']) ?></h1>
  <span class="pill" style="background:<?= axca_h($t['reng']) ?>;color:#fff;font-size:14px"><?= axca_h($t['ad']) ?></span>
  <a class="btn ghost" href="mesajlar.php?k=<?= axca_h($k) ?>" style="margin-left:auto"><i class="bi bi-chat-dots"></i> Mesajlar<?= $unr ? ' <b style="background:#c0392b;color:#fff;border-radius:99px;padding:1px 8px">' . $unr . '</b>' : '' ?></a></div>
<?php if ($flash): ?><div class="card" style="margin-top:10px"><b class="<?= $flash[0] ? 'msg-ok' : 'msg-err' ?>"><?= axca_h($flash[1]) ?></b></div><?php endif; ?>

<div class="kpis" style="margin-top:12px">
  <div class="card kpi"><div class="l">Sifariş sayı</div><div class="v"><?= (int)$x['say'] ?></div></div>
  <div class="card kpi"><div class="l">Cəmi məbləğ</div><div class="v"><?= axca_h(d_money($x['tot'])) ?></div></div>
  <div class="card kpi"><div class="l">Ödənilən</div><div class="v"><?= axca_h(d_money($x['paid'])) ?></div></div>
  <div class="card kpi"><div class="l">Qalıq borc</div><div class="v" style="color:var(<?= $x['qaliq'] > 0.009 ? '--bad' : '--good' ?>)"><?= axca_h(d_money($x['qaliq'])) ?></div></div>
  <div class="card kpi"><div class="l">Ballar</div><div class="v"><?= (int)$x['ballar'] ?></div><small class="muted">= <?= axca_h(d_money($x['ballar'] * $bd)) ?></small></div>
</div>

<section class="card" style="margin-top:12px">
  <h3 style="margin-top:0"><i class="bi bi-trophy"></i> Səviyyə və imtiyazlar</h3>
  <div><b style="color:<?= axca_h($t['reng']) ?>"><?= axca_h($t['ad']) ?></b> · <?= (float)$t['endirim'] > 0 ? 'Endirim: <b>' . $pc($t['endirim']) . '%</b>' : 'Endirim yoxdur' ?><?= trim((string)$t['hediyye']) !== '' ? ' · Hədiyyə: <b>' . axca_h($t['hediyye']) . '</b>' : '' ?></div>
  <div class="muted" style="font-size:13px;margin-top:4px"><?= $nx ? 'Növbəti səviyyə "' . axca_h($nx['ad']) . '": ' . ((int)$nx['min_say'] - (int)$x['say']) . ' sifariş qalıb.' : 'Ən yüksək səviyyədədir.' ?> İlk sifariş: <?= axca_h(substr($x['ilk'], 0, 10)) ?>, son: <?= axca_h(substr($x['son'], 0, 10)) ?>.</div>
  <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px;align-items:center">
    <input class="inp" id="pUrl" readonly style="flex:1;min-width:220px" value="<?= axca_h($portal) ?>">
    <button class="btn ghost" type="button" onclick="var i=document.getElementById('pUrl');i.select();navigator.clipboard&&navigator.clipboard.writeText(i.value);this.textContent='Kopyalandı'">Kopyala</button>
    <a class="btn ghost" target="_blank" rel="noopener" href="<?= axca_h($portal) ?>">Müştərinin hesabı</a>
    <?php if (strlen($ph) >= 11): ?><a class="btn" target="_blank" rel="noopener" href="https://wa.me/<?= axca_h($ph) ?>?text=<?= rawurlencode($waTxt) ?>"><i class="bi bi-whatsapp"></i> Hesab linkini göndər</a><?php endif; ?></div>
</section>

<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:12px;margin-top:12px">
<form method="post" class="card"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="profil"><input type="hidden" name="k" value="<?= axca_h($k) ?>">
  <h3 style="margin-top:0">Məlumat və qeyd</h3><label class="muted">Ad</label><input class="inp" style="width:100%;margin-bottom:8px" name="ad" value="<?= axca_h($x['ad']) ?>">
  <label class="muted">Daxili qeyd (müştəri görmür)</label><textarea class="inp" style="width:100%" rows="3" name="qeyd" placeholder="məs. zəng etməyi sevmir, yalnız WhatsApp"><?= axca_h($x['qeyd']) ?></textarea>
  <button class="btn" style="margin-top:8px" type="submit">Saxla</button></form>

<form method="post" class="card"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="ball"><input type="hidden" name="k" value="<?= axca_h($k) ?>">
  <h3 style="margin-top:0">Ballar</h3>
  <div class="muted" style="font-size:13px;margin-bottom:8px">Qazanılan: <?= (int)$x['qazanilan'] ?> · Düzəliş: <?= (int)$x['duzelis'] ?> · Cəmi: <b><?= (int)$x['ballar'] ?></b></div>
  <div style="display:flex;gap:6px;flex-wrap:wrap"><select class="inp" name="isare"><option value="-">Xərclə (−)</option><option value="+">Əlavə et (+)</option></select><input class="inp" type="number" min="1" name="say" placeholder="bal" style="width:90px">
  <select class="inp" name="sifaris_id"><option value="0">Sifariş (istəyə bağlı)</option><?php foreach ($x['orders'] as $o): ?><option value="<?= (int)$o['id'] ?>"><?= axca_h($o['kod']) ?></option><?php endforeach; ?></select></div>
  <input class="inp" style="width:100%;margin-top:6px" name="sebeb" placeholder="Səbəb: məs. sifariş 1234-01-də endirim">
  <button class="btn" style="margin-top:8px" type="submit">Yaz</button>
  <?php foreach ($balls as $b): ?><div class="kv" style="font-size:13px"><span><?= axca_h($b['sebeb'] ?: '—') ?><br><small class="muted"><?= axca_h(substr((string)$b['created_at'], 0, 16)) ?> · <?= axca_h($b['user_login']) ?></small></span><b style="color:<?= (int)$b['say'] > 0 ? '#16a34a' : '#c0392b' ?>"><?= (int)$b['say'] > 0 ? '+' : '' ?><?= (int)$b['say'] ?></b></div><?php endforeach; ?></form>

<form method="post" class="card"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="hediyye"><input type="hidden" name="k" value="<?= axca_h($k) ?>">
  <h3 style="margin-top:0"><i class="bi bi-gift"></i> Hədiyyələr</h3>
  <div style="display:flex;gap:6px;flex-wrap:wrap"><input class="inp" name="aciqlama" placeholder="Verilən hədiyyə" style="flex:1;min-width:160px">
  <select class="inp" name="sifaris_id"><option value="0">Sifariş (istəyə bağlı)</option><?php foreach ($x['orders'] as $o): ?><option value="<?= (int)$o['id'] ?>"><?= axca_h($o['kod']) ?></option><?php endforeach; ?></select></div>
  <button class="btn" style="margin-top:8px" type="submit">Qeyd et</button>
  <?php foreach ($gifts as $g): ?><div class="kv" style="font-size:13px"><span><?= axca_h($g['aciqlama']) ?><?= (int)$g['sifaris_id'] > 0 ? ' <small class="muted">(' . axca_h($codeOf[(int)$g['sifaris_id']] ?? '') . ')</small>' : '' ?></span><b><?= axca_h(substr((string)$g['created_at'], 0, 10)) ?></b></div><?php endforeach; ?></form>

<form method="post" class="card"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="mesaj"><input type="hidden" name="k" value="<?= axca_h($k) ?>">
  <h3 style="margin-top:0"><i class="bi bi-chat-dots"></i> Mesaj yaz</h3>
  <select class="inp" name="sifaris_id" style="width:100%;margin-bottom:6px"><option value="0">Ümumi mesaj</option><?php foreach ($x['orders'] as $o): ?><option value="<?= (int)$o['id'] ?>">Sifariş <?= axca_h($o['kod']) ?></option><?php endforeach; ?></select>
  <textarea class="inp" name="metn" rows="3" style="width:100%" placeholder="Müştəri öz hesabında görəcək"></textarea><button class="btn" style="margin-top:8px" type="submit">Göndər</button>
  <?php foreach (array_reverse($msgs) as $m): ?><div style="margin-top:8px;font-size:13px;padding:6px 10px;border-radius:10px;background:<?= $m['kim'] === 'biz' ? '#e0efff' : '#f1f5f9' ?>"><b><?= $m['kim'] === 'biz' ? 'Biz' : 'Müştəri' ?></b> <small class="muted"><?= axca_h(substr((string)$m['created_at'], 0, 16)) ?></small><br><?= nl2br(axca_h($m['metn'])) ?></div><?php endforeach; ?></form>
</div>

<?php km_block($conn, 'tel:' . $k, trim((string)($x['ad'] ?? '')), $k, 'musteri.php?k=' . $k . '#vasiteci', null); ?>
<section class="card" style="margin-top:12px;padding:0"><h3 style="margin:14px">Bütün sifarişlər (<?= (int)$x['say'] ?>)</h3><div class="scroll"><table class="rt"><thead><tr><th>Kod</th><th>Tarix</th><th>Sifariş</th><th>Status</th><th class="n">Məbləğ</th><th class="n">Ödənilən</th><th class="n">Qalıq</th></tr></thead><tbody>
<?php foreach ($x['orders'] as $o): $lf = max(0, (float)$o['tot'] - (float)$o['paid']); ?>
<tr class="clickable" onclick="location.href='sifaris_bax.php?id=<?= (int)$o['id'] ?>'"><td data-l="Kod"><a href="sifaris_bax.php?id=<?= (int)$o['id'] ?>"><b><?= axca_h($o['kod']) ?></b></a></td><td data-l="Tarix"><?= axca_h(substr((string)$o['tarix'], 0, 10)) ?></td><td data-l="Sifariş"><?= axca_h($o['ad'] !== '' ? $o['ad'] : '—') ?></td><td data-l="Status"><?= o_pill($o['st'], $stMap) ?></td>
<td class="n" data-l="Məbləğ"><?= axca_h(d_money((float)$o['tot'])) ?></td><td class="n" data-l="Ödənilən"><?= axca_h(d_money((float)$o['paid'])) ?></td><td class="n" data-l="Qalıq"><b style="color:var(<?= $lf > 0.009 ? '--bad' : '--good' ?>)"><?= $lf > 0.009 ? axca_h(d_money($lf)) : '✓' ?></b></td></tr>
<?php endforeach; ?></tbody></table></div></section>

<section class="card" style="margin-top:12px"><h3 style="margin-top:0">Ödəniş tarixçəsi (<?= count($pays) ?>)</h3>
<?php if (!$pays): ?><div class="muted">Əlavə ödəniş qeydi yoxdur (avanslar sifarişdədir).</div><?php else: foreach ($pays as $p): ?>
<div class="kv"><span><?= axca_h(substr((string)$p['dt'], 0, 16)) ?> · sifariş <a href="sifaris_bax.php?id=<?= (int)$p['oid'] ?>"><?= axca_h($codeOf[(int)$p['oid']] ?? $p['oid']) ?></a><?= $p['meth'] !== '' ? ' · ' . axca_h($p['meth']) : '' ?></span><b><?= axca_h(d_money((float)$p['am'])) ?></b></div><?php endforeach; endif; ?></section>
<?php axca_layout_end();
