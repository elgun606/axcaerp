<?php
/** surucu.php - bir sürücü ilə hesab: qalıq, hərəkətlər (ekstre), gündəlik çatdırılma vərəqi, satış üçün verilən mallar. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/surucu_lib.php';

sc_ensure($conn);
$id = (int)($_GET['id'] ?? ($_POST['id'] ?? 0));
$drv = d_one($conn, "SELECT * FROM surucular WHERE id=$id");
if (!$drv) { header('Location: surucular.php'); exit; }
$by = (string)($_SESSION['login'] ?? '');
$T = sc_types();
$today = date('Y-m-d');
$ymd = fn($v, $def) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) ? (string)$v : $def;
$from = $ymd($_GET['from'] ?? ($_POST['from'] ?? ''), date('Y-m-01'));
$to = $ymd($_GET['to'] ?? ($_POST['to'] ?? ''), $today);
if ($from > $to) [$from, $to] = [$to, $from];
$tab = in_array(($_GET['tab'] ?? $_POST['tab'] ?? ''), ['hesab', 'gunluk', 'mal'], true) ? (string)($_GET['tab'] ?? $_POST['tab']) : 'hesab';
$self = fn(array $x = []) => 'surucu.php?' . http_build_query(array_merge(['id' => $id, 'tab' => $tab, 'from' => $from, 'to' => $to], $x));

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $res = [false, 'Əməliyyat tanınmadı.']; $do = (string)($_POST['do'] ?? '');
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $res = [false, 'Sessiya yenilənib, səhifəni yeniləyin.'];
    elseif ($do === 'hereket') {
        $nov = (string)($_POST['nov'] ?? ''); $m = o_float($_POST['mebleg'] ?? 0);
        $dt = $ymd($_POST['tarix'] ?? '', $today) . ' ' . date('H:i:s');
        if (!isset($T[$nov]) || $nov === 'topladi') $res = [false, 'Hərəkət növü seçilməyib.'];
        elseif ($m <= 0) $res = [false, 'Məbləğ 0-dan böyük olmalıdır.'];
        else { sc_ledger($conn, $id, $nov, $m, ['qeyd' => (string)($_POST['qeyd'] ?? ''), 'by' => $by, 'tarix' => $dt]); $res = [true, $T[$nov][0] . ': ' . d_money($m) . ' yazıldı.']; }
    } elseif ($do === 'sil') $res = sc_ledger_delete($conn, (int)($_POST['hid'] ?? 0));
    elseif ($do === 'haqq_deyis') $res = sc_set_fee($conn, (int)($_POST['lid'] ?? 0), o_float($_POST['fee'] ?? 0), $by);
    elseif ($do === 'mal_ver') {
        $ad = mb_substr(trim((string)($_POST['ad'] ?? '')), 0, 160); $mq = max(1, (int)($_POST['miqdar'] ?? 1)); $qy = max(0, o_float($_POST['qiymet'] ?? 0)); $qd = mb_substr(trim((string)($_POST['qeyd'] ?? '')), 0, 255);
        if ($ad === '') $res = [false, 'Malın adı yazılmalıdır.'];
        else { $st = $conn->prepare('INSERT INTO surucu_mal (surucu_id, tarix, ad, miqdar, qiymet, qeyd, created_by) VALUES (?,?,?,?,?,?,?)'); $dd = $ymd($_POST['tarix'] ?? '', $today);
            $st->bind_param('issidss', $id, $dd, $ad, $mq, $qy, $qd, $by); $st->execute(); $st->close(); $res = [true, "$ad × $mq sürücüyə verildi."]; }
    } elseif ($do === 'mal_sat') $res = sc_mal_sell($conn, (int)($_POST['mid'] ?? 0), (int)($_POST['qty'] ?? 0), o_float($_POST['price'] ?? 0), $by);
    elseif ($do === 'mal_qayt') $res = sc_mal_return($conn, (int)($_POST['mid'] ?? 0), (int)($_POST['qty'] ?? 0));
    elseif ($do === 'mal_sil') {
        $m = d_one($conn, 'SELECT * FROM surucu_mal WHERE id=' . (int)($_POST['mid'] ?? 0) . " AND surucu_id=$id");
        if ($m && !(int)$m['satilan'] && !(int)$m['qaytarilan']) { $conn->query('DELETE FROM surucu_mal WHERE id=' . (int)$m['id']); $res = [true, 'Mal silindi.']; }
        else $res = [false, 'Satılmış və ya qaytarılmış mal silinmir.'];
    }
    $_SESSION['sc_flash'] = $res; header('Location: ' . $self()); exit;
}
$flash = $_SESSION['sc_flash'] ?? null; unset($_SESSION['sc_flash']);

/* ---- hesab ---- */
$all = sc_balances($conn)[$id] ?? ['bal' => 0, 'by' => []];
$bal = (float)($all['bal'] ?? 0);
$fe = $conn->real_escape_string($from); $te = $conn->real_escape_string($to);
$open = 0.0;
foreach (d_rows($conn, "SELECT nov, SUM(mebleg) AS m FROM surucu_hesab WHERE surucu_id=$id AND silindi=0 AND tarix < '$fe 00:00:00' GROUP BY nov") as $r) $open += ($T[$r['nov']][1] ?? 1) * (float)$r['m'];
$rows = d_rows($conn, "SELECT h.*, s.sifaris_id AS kod FROM surucu_hesab h LEFT JOIN sifarisler s ON s.id=h.sifaris_id WHERE h.surucu_id=$id AND h.silindi=0 AND h.tarix BETWEEN '$fe 00:00:00' AND '$te 23:59:59' ORDER BY h.tarix ASC, h.id ASC");
$per = []; foreach ($rows as $r) $per[$r['nov']] = ($per[$r['nov']] ?? 0) + (float)$r['mebleg'];
$periodChange = 0; foreach ($per as $n => $v) $periodChange += ($T[$n][1] ?? 1) * $v;
$nDel = (int)(d_one($conn, "SELECT COUNT(*) AS n FROM catdirilma_setir WHERE surucu_id=$id AND status='catdi' AND DATE(bitme_vaxti) BETWEEN '$fe' AND '$te'")['n'] ?? 0);
[$balTx, $balCl] = sc_bal_text($bal);
$goods = d_rows($conn, "SELECT * FROM surucu_mal WHERE surucu_id=$id ORDER BY (miqdar-satilan-qaytarilan)>0 DESC, id DESC");
$goodsOnHand = 0; foreach ($goods as $g) $goodsOnHand += sc_mal_left($g) * (float)$g['qiymet'];
$azDay = fn($d) => date('d.m.Y', strtotime((string)$d));
$cls = fn($c) => $c === 'bad' ? 'msg-err' : ($c === 'good' ? 'msg-ok' : 'muted');
$manual = array_filter($T, fn($t, $k) => $k !== 'topladi', ARRAY_FILTER_USE_BOTH);

axca_layout_start('Sürücü: ' . $drv['ad'], 'surucu');
?>
<style>
@media print{.sidebar,.topbar,.noprint,.sidebar-overlay{display:none!important}.main{margin:0!important;padding:0!important}.card{border:0}body{background:#fff}}
.tabs{display:flex;gap:8px;flex-wrap:wrap;margin:10px 0}.tabs a{padding:9px 15px;border-radius:10px;border:1px solid var(--border);background:var(--surface);color:var(--text);text-decoration:none;font-weight:600}.tabs a.on{background:var(--s1);color:#fff;border-color:var(--s1)}
.balbox{display:flex;gap:14px;align-items:center;flex-wrap:wrap}.balbox .big{font-size:30px;font-weight:800}
.typ{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:8px}
.typ label{cursor:pointer}.typ input{position:absolute;opacity:0}.typ span{display:block;padding:10px 12px;border:2px solid var(--border);border-radius:10px;font-size:14px;font-weight:600}
.typ small{display:block;font-weight:400;color:var(--text2);font-size:11px}.typ input:checked+span{border-color:var(--s1);background:rgba(37,125,224,.08)}
.plus{color:var(--bad)}.minus{color:var(--good)}
</style>
<div class="noprint" style="display:flex;align-items:center;gap:10px;flex-wrap:wrap"><a class="btn ghost" href="surucular.php"><i class="bi bi-arrow-left"></i> Sürücülər</a><h1 style="margin:0"><?= axca_h($drv['ad']) ?></h1>
  <span class="muted"><?= axca_h(trim($drv['telefon'] . ' · ' . $drv['masin'], ' ·')) ?></span><a class="btn ghost" href="catdirilma.php"><i class="bi bi-box-seam"></i> Çatdırılma masası</a><button class="btn ghost" onclick="window.print()"><i class="bi bi-printer"></i> Çap et</button></div>
<?php if ($flash): ?><div class="card noprint" style="margin:12px 0;border-color:<?= $flash[0] ? 'var(--good)' : 'var(--bad)' ?>"><b class="<?= $flash[0] ? 'msg-ok' : 'msg-err' ?>"><?= axca_h((string)$flash[1]) ?></b></div><?php endif; ?>

<div class="card" style="margin:12px 0"><div class="balbox"><div><div class="muted" style="font-size:12px;text-transform:uppercase;letter-spacing:.4px">Cari qalıq (bütün vaxt)</div><div class="big <?= $cls($balCl) ?>"><?= axca_h($balTx) ?></div></div>
  <div class="muted" style="font-size:13px;line-height:1.7">
    Yığdığı: <b><?= axca_h(d_money((float)($all['by']['topladi'] ?? 0))) ?></b> · Satdığı: <b><?= axca_h(d_money((float)($all['by']['satdi'] ?? 0))) ?></b><br>
    Mənim verdiyim (avans+haqq ödənişi): <b><?= axca_h(d_money((float)($all['by']['avans'] ?? 0) + (float)($all['by']['odenis'] ?? 0))) ?></b> · Mənə təhvil verdi: <b><?= axca_h(d_money((float)($all['by']['teslim'] ?? 0))) ?></b><br>
    Hesablanan haqq: <b><?= axca_h(d_money((float)($all['by']['haqq'] ?? 0) + (float)($all['by']['bonus'] ?? 0))) ?></b> · Əlindəki mal: <b><?= axca_h(d_money($goodsOnHand)) ?></b></div></div></div>

<form method="get" class="card filterbar noprint"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="tab" value="<?= axca_h($tab) ?>">
  <input type="date" name="from" value="<?= axca_h($from) ?>"> <span class="muted">–</span> <input type="date" name="to" value="<?= axca_h($to) ?>"><button class="btn" type="submit"><i class="bi bi-funnel"></i> Göstər</button>
  <span style="margin-left:auto;display:flex;gap:6px"><a class="chip" href="<?= axca_h($self(['from' => $today, 'to' => $today])) ?>">Bu gün</a><a class="chip" href="<?= axca_h($self(['from' => date('Y-m-d', strtotime('monday this week')), 'to' => $today])) ?>">Bu həftə</a><a class="chip" href="<?= axca_h($self(['from' => date('Y-m-01'), 'to' => $today])) ?>">Bu ay</a></span></form>

<div class="kpis" style="margin-top:12px">
  <div class="card kpi"><div class="l">Çatdırılan</div><div class="v"><?= $nDel ?></div></div>
  <div class="card kpi"><div class="l">Yığdığı pul</div><div class="v"><?= axca_h(d_money((float)($per['topladi'] ?? 0) + (float)($per['satdi'] ?? 0))) ?></div></div>
  <div class="card kpi"><div class="l">Haqq (hesablanan)</div><div class="v"><?= axca_h(d_money((float)($per['haqq'] ?? 0) + (float)($per['bonus'] ?? 0))) ?></div></div>
  <div class="card kpi"><div class="l">Mənim verdiyim</div><div class="v"><?= axca_h(d_money((float)($per['avans'] ?? 0) + (float)($per['odenis'] ?? 0))) ?></div></div>
  <div class="card kpi"><div class="l">Təhvil verdi</div><div class="v"><?= axca_h(d_money((float)($per['teslim'] ?? 0))) ?></div></div>
</div>

<div class="tabs noprint"><a class="<?= $tab === 'hesab' ? 'on' : '' ?>" href="<?= axca_h($self(['tab' => 'hesab'])) ?>">Hesab kitabı</a><a class="<?= $tab === 'gunluk' ? 'on' : '' ?>" href="<?= axca_h($self(['tab' => 'gunluk'])) ?>">Gündəlik çatdırılmalar</a><a class="<?= $tab === 'mal' ? 'on' : '' ?>" href="<?= axca_h($self(['tab' => 'mal'])) ?>">Satış üçün mallar</a></div>

<?php if ($tab === 'hesab'): ?>
<form method="post" class="card noprint" style="margin-bottom:12px"><h3>Yeni hərəkət</h3>
  <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="hereket"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="tab" value="hesab"><input type="hidden" name="from" value="<?= axca_h($from) ?>"><input type="hidden" name="to" value="<?= axca_h($to) ?>">
  <div class="typ"><?php foreach ($manual as $k => $t): ?><label><input type="radio" name="nov" value="<?= $k ?>" required><span><?= $t[1] > 0 ? '＋ ' : '− ' ?><?= axca_h($t[0]) ?><small><?= axca_h($t[3]) ?></small></span></label><?php endforeach; ?></div>
  <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px;align-items:end">
    <div><label class="muted" style="font-size:12px;display:block">Məbləğ (₼)</label><input class="inp" type="number" step="0.01" min="0.01" name="mebleg" required style="width:140px"></div>
    <div><label class="muted" style="font-size:12px;display:block">Tarix</label><input class="inp" type="date" name="tarix" value="<?= $today ?>"></div>
    <div style="flex:1;min-width:200px"><label class="muted" style="font-size:12px;display:block">Qeyd</label><input class="inp" name="qeyd" style="width:100%" placeholder="məs. aprel avansı"></div>
    <button class="btn" type="submit"><i class="bi bi-plus-circle"></i> Yaz</button></div>
</form>

<div class="card scroll"><table class="rt" style="width:100%"><thead><tr><th>Tarix</th><th>Növ</th><th>Təfərrüat</th><th style="text-align:right">Borc artır (＋)</th><th style="text-align:right">Borc azalır (−)</th><th style="text-align:right">Qalıq</th><th class="noprint"></th></tr></thead><tbody>
<tr><td colspan="5"><b>Əvvəlki qalıq (<?= axca_h($azDay($from)) ?> tarixinə qədər)</b></td><td style="text-align:right"><b><?= axca_h(d_money($open)) ?></b></td><td class="noprint"></td></tr>
<?php $run = $open; foreach ($rows as $r): $sg = (int)($T[$r['nov']][1] ?? 1); $m = (float)$r['mebleg']; $run += $sg * $m; ?>
<tr><td data-l="Tarix"><?= axca_h(date('d.m H:i', strtotime((string)$r['tarix']))) ?></td>
  <td data-l="Növ"><?= axca_h($T[$r['nov']][0] ?? $r['nov']) ?></td>
  <td data-l="Təfərrüat"><?= axca_h((string)$r['qeyd']) ?><?php if ($r['kod']): ?> <a href="sifaris_bax.php?id=<?= (int)$r['sifaris_id'] ?>"><?= axca_h($r['kod']) ?></a><?php endif; ?><?= $r['created_by'] ? ' <small class="muted">· ' . axca_h($r['created_by']) . '</small>' : '' ?></td>
  <td data-l="＋" style="text-align:right" class="plus"><?= $sg > 0 ? axca_h(d_money($m)) : '' ?></td><td data-l="−" style="text-align:right" class="minus"><?= $sg < 0 ? axca_h(d_money($m)) : '' ?></td>
  <td data-l="Qalıq" style="text-align:right"><b><?= axca_h(d_money($run)) ?></b></td>
  <td class="noprint"><?php if (!(int)$r['setir_id']): ?><form method="post" onsubmit="return confirm('Bu sətir silinsin?')" style="display:inline"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="sil"><input type="hidden" name="hid" value="<?= (int)$r['id'] ?>"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="tab" value="hesab"><input type="hidden" name="from" value="<?= axca_h($from) ?>"><input type="hidden" name="to" value="<?= axca_h($to) ?>"><button class="btn ghost" type="submit" title="Sil"><i class="bi bi-trash"></i></button></form><?php endif; ?></td></tr>
<?php endforeach; if (!$rows): ?><tr><td colspan="7" class="empty">Bu aralıqda hərəkət yoxdur.</td></tr><?php endif; ?>
<tr><td colspan="5"><b>Dövrün sonunda qalıq</b></td><td style="text-align:right"><b><?= axca_h(d_money($open + $periodChange)) ?></b></td><td class="noprint"></td></tr>
</tbody></table></div>
<div class="muted" style="font-size:12px;margin-top:8px">Qalıq müsbət (qırmızı ＋ sütunu artır) = sürücü bizə borcludur. Mənfi = biz sürücüyə borcluyuq. Çatdırılmadan yaranan sətirlər (yığılan pul, haqq) "Gündəlik çatdırılmalar" bölməsindən və ya masada "Geri al" ilə dəyişir.</div>

<?php elseif ($tab === 'gunluk'):
  $lines = d_rows($conn, "SELECT l.*, r.tarix AS gun, s.sifaris_id AS kod, " . (d_col($conn, 'sifarisler', 'musteri_adi') ? 's.musteri_adi' : "''") . " AS musteri, s.unvan FROM catdirilma_setir l JOIN catdirilma_reys r ON r.id=l.reys_id JOIN sifarisler s ON s.id=l.sifaris_id
      WHERE l.surucu_id=$id AND r.tarix BETWEEN '$fe' AND '$te' ORDER BY r.tarix DESC, l.id ASC");
  $days = []; foreach ($lines as $l) $days[$l['gun']][] = $l;
  $stL = ['yolda' => ['Yolda', '#fff4e5', '#7a4b00'], 'catdi' => ['Çatdırıldı', '#e3f7ea', '#0b7a3b'], 'qayitdi' => ['Qayıtdı', '#fdeaea', '#c62828']];
  if (!$days): ?><div class="card empty">Bu aralıqda sürücüyə təhvil verilmiş sifariş yoxdur.</div><?php endif;
  foreach ($days as $gun => $ls):
      $dd = array_filter($ls, fn($x) => $x['status'] === 'catdi'); $gt = array_sum(array_map(fn($x) => (float)$x['yigilan'], $dd)); $gf = array_sum(array_map(fn($x) => (float)$x['haqq'], $dd)); ?>
  <div class="card" style="margin-bottom:12px"><div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap"><h3 style="margin:0"><?= axca_h($azDay($gun)) ?></h3>
    <span class="muted"><?= count($dd) ?> çatdırıldı · yığdı <b><?= axca_h(d_money($gt)) ?></b> · haqq <b><?= axca_h(d_money($gf)) ?></b></span></div>
    <div class="scroll"><table class="rt" style="width:100%;margin-top:8px"><thead><tr><th>Sifariş</th><th>Vəziyyət</th><th>Yığılmalı</th><th>Yığılan</th><th>Haqq</th></tr></thead><tbody>
    <?php foreach ($ls as $l): $s = $stL[$l['status']] ?? ['?', '#eee', '#333']; ?><tr>
      <td data-l="Sifariş"><a href="sifaris_bax.php?id=<?= (int)$l['sifaris_id'] ?>"><b><?= axca_h($l['kod']) ?></b></a> <?= axca_h($l['musteri']) ?><br><small class="muted"><?= axca_h((string)$l['unvan']) ?><?= $l['qeyd'] ? ' · ' . axca_h($l['qeyd']) : '' ?></small></td>
      <td data-l="Vəziyyət"><span class="pill" style="background:<?= $s[1] ?>;color:<?= $s[2] ?>"><?= $s[0] ?></span><br><small class="muted"><?= axca_h(date('H:i', strtotime((string)($l['bitme_vaxti'] ?: $l['tehvil_vaxti'])))) ?></small></td>
      <td data-l="Yığılmalı"><?= axca_h(d_money((float)$l['yigilmali'])) ?></td><td data-l="Yığılan"><?= $l['status'] === 'catdi' ? axca_h(d_money((float)$l['yigilan'])) : '—' ?></td>
      <td data-l="Haqq"><?php if ($l['status'] === 'catdi'): ?><form method="post" style="display:flex;gap:4px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="haqq_deyis"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="tab" value="gunluk"><input type="hidden" name="from" value="<?= axca_h($from) ?>"><input type="hidden" name="to" value="<?= axca_h($to) ?>"><input type="hidden" name="lid" value="<?= (int)$l['id'] ?>">
        <input class="inp" type="number" step="0.01" min="0" name="fee" value="<?= axca_h(number_format((float)$l['haqq'], 2, '.', '')) ?>" style="width:100px"><button class="btn ghost noprint" type="submit" title="Haqqı yadda saxla"><i class="bi bi-check2"></i></button></form><?php else: ?>—<?php endif; ?></td></tr>
    <?php endforeach; ?></tbody></table></div></div>
  <?php endforeach; ?>

<?php else: /* mallar */ ?>
<form method="post" class="card noprint" style="margin-bottom:12px"><h3>Sürücüyə mal ver (satmaq üçün)</h3>
  <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="mal_ver"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="tab" value="mal"><input type="hidden" name="from" value="<?= axca_h($from) ?>"><input type="hidden" name="to" value="<?= axca_h($to) ?>">
  <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:end">
    <div style="flex:1;min-width:220px"><label class="muted" style="font-size:12px;display:block">Mal</label><input class="inp" style="width:100%" name="ad" required placeholder="məs. Çarpayı 160×200"></div>
    <div><label class="muted" style="font-size:12px;display:block">Say</label><input class="inp" type="number" min="1" name="miqdar" value="1" style="width:80px"></div>
    <div><label class="muted" style="font-size:12px;display:block">Satış qiyməti (₼)</label><input class="inp" type="number" step="0.01" min="0" name="qiymet" style="width:130px"></div>
    <div><label class="muted" style="font-size:12px;display:block">Tarix</label><input class="inp" type="date" name="tarix" value="<?= $today ?>"></div>
    <button class="btn" type="submit"><i class="bi bi-plus-circle"></i> Ver</button></div>
  <div class="muted" style="font-size:12px;margin-top:8px">Mal verəndə hesaba pul yazılmır. Sürücü satdıqda "Satdı" ilə yazın: satış məbləği onun üzərində borc olaraq qalır, pulu mənə təhvil verəndə "Pul təhvil verdi" yazın.</div>
</form>
<div class="card scroll"><?php if (!$goods): ?><div class="empty">Sürücüyə verilmiş mal yoxdur.</div><?php else: ?>
<table class="rt" style="width:100%"><thead><tr><th>Mal</th><th>Verildi</th><th>Satıldı</th><th>Qaytardı</th><th>Əlində</th><th>Qiymət</th><th class="noprint">Əməliyyat</th></tr></thead><tbody>
<?php foreach ($goods as $g): $left = sc_mal_left($g); ?><tr>
  <td data-l="Mal"><b><?= axca_h($g['ad']) ?></b><br><small class="muted"><?= axca_h($azDay($g['tarix'])) ?></small></td>
  <td data-l="Verildi"><?= (int)$g['miqdar'] ?></td><td data-l="Satıldı"><?= (int)$g['satilan'] ?></td><td data-l="Qaytardı"><?= (int)$g['qaytarilan'] ?></td>
  <td data-l="Əlində"><b class="<?= $left > 0 ? 'msg-err' : 'muted' ?>"><?= $left ?></b></td><td data-l="Qiymət"><?= axca_h(d_money((float)$g['qiymet'])) ?></td>
  <td class="noprint"><?php if ($left > 0): ?>
    <form method="post" style="display:inline-flex;gap:4px;flex-wrap:wrap;align-items:center"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="tab" value="mal"><input type="hidden" name="from" value="<?= axca_h($from) ?>"><input type="hidden" name="to" value="<?= axca_h($to) ?>"><input type="hidden" name="mid" value="<?= (int)$g['id'] ?>">
      <input class="inp" type="number" name="qty" min="1" max="<?= $left ?>" value="1" style="width:64px"><input class="inp" type="number" step="0.01" name="price" value="<?= axca_h(number_format((float)$g['qiymet'], 2, '.', '')) ?>" style="width:100px">
      <button class="btn green" name="do" value="mal_sat" type="submit">Satdı</button><button class="btn ghost" name="do" value="mal_qayt" type="submit">Qaytardı</button></form>
  <?php endif; if (!(int)$g['satilan'] && !(int)$g['qaytarilan']): ?><form method="post" style="display:inline" onsubmit="return confirm('Mal silinsin?')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="mal_sil"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="tab" value="mal"><input type="hidden" name="mid" value="<?= (int)$g['id'] ?>"><button class="btn ghost" type="submit" title="Sil"><i class="bi bi-trash"></i></button></form><?php endif; ?></td></tr>
<?php endforeach; ?></tbody></table><?php endif; ?></div>
<?php endif; ?>
<?php axca_layout_end();
