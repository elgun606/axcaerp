<?php
/**
 * catdirilma.php - çatdırılma masası.
 *   Hazırdır     : istehsalı bitmiş, çatdırılmaya hazır sifarişlər (sürücüyə təhvil verilir)
 *   Hazırlanır   : hələ istehsalda olanlar (hansı mərhələdə, nə vaxt hazır olacaq)
 *   Yolda        : sürücüdə olan sifarişlər (çatdırıldı + yığılan pul + haqq / qayıtdı)
 *   Çatdırıldı   : bitmiş çatdırılmalar (gündəlik vərəq, sürücü haqqının əsası)
 * Giriş: sistemə daxil olmuş admin və ya monitor (catdirilma.php?s=<masa>&k=<token>, PIN ilə daxil olmuş usta).
 */
require_once __DIR__ . '/inc/auth_guard.php';
axca_guard_session();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/surucu_lib.php';
require_once __DIR__ . '/inc/qr_lib.php';
require_once __DIR__ . '/inc/surucu_is_lib.php';
require_once __DIR__ . '/inc/tasks_lib.php';

$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$sid = (int)($_GET['s'] ?? ($_POST['s'] ?? 0)); $key = (string)($_GET['k'] ?? ($_POST['k'] ?? ''));
sc_ensure($conn);

$kiosk = false; $actor = 0; $by = ''; $isStaff = false; $station = null; $back = 'admin.php';
if ($key !== '') {
    $station = st_all($conn)[$sid] ?? null;
    if (!$station || !(int)$station['aktiv'] || !hash_equals((string)$station['token'], $key)) { http_response_code(403); die('Bu link etibarsızdır.'); }
    $kiosk = true; $back = 'stansiya.php?s=' . $sid . '&k=' . urlencode($key);
    $pin = !empty($_SESSION['st_pin'][$sid]) && time() - (int)$_SESSION['st_pin'][$sid]['t'] < 36000 ? (int)$_SESSION['st_pin'][$sid]['u'] : 0;
    $actor = $pin > 0 ? $pin : (int)st_current($conn, $sid)['uid'];
    $by = (string)(d_one($conn, "SELECT login FROM users WHERE id=$actor")['login'] ?? '');
} else {
    axca_require_staff();
    $isStaff = true; $actor = (int)$_SESSION['user_id']; $by = (string)($_SESSION['login'] ?? '');
}

// masada daxil olan şəxs özü sürücüdür (monitor: PIN ilə girən usta; admin: öz hesabı varsa)
$meDrv = $kiosk ? sc_driver_for_user($conn, $actor, $by) : (int)(d_one($conn, "SELECT id FROM surucular WHERE user_id=$actor AND aktiv=1 LIMIT 1")['id'] ?? 0);
$tab = in_array(($_GET['tab'] ?? $_POST['tab'] ?? ''), ['hazir', 'hazirlanir', 'yolda', 'catdi', 'isler'], true) ? (string)($_GET['tab'] ?? $_POST['tab']) : ((int)($_GET['t'] ?? 0) > 0 && d_one($conn, 'SELECT id FROM sifaris_tapshiriq WHERE id=' . (int)$_GET['t'] . " AND nov='metal_toz_boya'") ? 'isler' : 'hazir');
si_ensure($conn);
$q = trim((string)($_GET['q'] ?? ''));
$today = date('Y-m-d');
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['from'] ?? '')) ? (string)$_GET['from'] : date('Y-m-d', strtotime('-6 days'));
$to   = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['to'] ?? '')) ? (string)$_GET['to'] : $today;
function cd_url(array $x = []): string {
    global $kiosk, $sid, $key, $tab, $q;
    $p = array_merge(['tab' => $tab], $x);
    if ($kiosk) { $p['s'] = $sid; $p['k'] = $key; }
    return 'catdirilma.php?' . http_build_query(array_filter($p, fn($v) => $v !== '' && $v !== null));
}

/* ---------------- əməliyyatlar ---------------- */
if ($isPost) {
    $res = [false, 'Əməliyyat tanınmadı.'];
    $do = (string)($_POST['do'] ?? '');
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $res = [false, 'Sessiya yenilənib, səhifəni yeniləyin.'];
    elseif ($actor <= 0) $res = [false, 'Masada usta yoxdur. Əvvəl monitorda PIN ilə daxil olun.'];
    elseif ($do === 'tehvil') {
        [$n, $m] = sc_handover($conn, (array)($_POST['ids'] ?? []), ($kiosk ? $meDrv : ((int)($_POST['surucu'] ?? 0) ?: $meDrv)), (string)($_POST['tarix'] ?? $today), $actor, $by);
        $res = [$n > 0, $m]; if ($n > 0) $tab = 'yolda';
    } elseif ($do === 'catdi') {
        $res = sc_deliver($conn, (int)($_POST['lid'] ?? 0), o_float($_POST['got'] ?? 0), 0, $actor, $by);
    } elseif ($do === 'qayitdi') {
        $res = sc_return($conn, (int)($_POST['lid'] ?? 0), (string)($_POST['why'] ?? ''));
    } elseif ($do === 'is_yarat') {
        $res = $isStaff ? si_create($conn, (string)($_POST['tip'] ?? ''), (string)($_POST['basliq'] ?? ''), (string)($_POST['yer'] ?? ''), (string)($_POST['sifaris'] ?? ''), (int)($_POST['surucu'] ?? 0), (string)($_POST['tarix'] ?? ''), (string)($_POST['qeyd'] ?? ''), $by) : [false, 'İşi yalnız admin verə bilər.'];
        $tab = 'isler';
    } elseif ($do === 'is_gotur') {
        $res = si_take($conn, (int)($_POST['iid'] ?? 0), $kiosk ? $meDrv : ((int)($_POST['surucu'] ?? 0) ?: $meDrv)); $tab = 'isler';
    } elseif ($do === 'is_bitdi') {
        $res = si_done($conn, (int)($_POST['iid'] ?? 0), o_float($_POST['xerc'] ?? 0), (string)($_POST['note'] ?? ''), $by); $tab = 'isler';
    } elseif ($do === 'is_legv') {
        $res = $isStaff ? si_cancel($conn, (int)($_POST['iid'] ?? 0)) : [false, 'Bunu yalnız admin edə bilər.']; $tab = 'isler';
    } elseif ($do === 'toz_apar' || $do === 'toz_getir') {
        $tid = (int)($_POST['tid'] ?? 0);
        $ok0 = d_one($conn, "SELECT id FROM sifaris_tapshiriq WHERE id=$tid AND nov='metal_toz_boya' LIMIT 1");
        if (!$ok0) $res = [false, 'Tapşırıq tapılmadı.'];
        elseif ($do === 'toz_apar') $res = tk_action($conn, $tid, 'start', $actor, true);
        else $res = tk_action($conn, $tid, 'finish', $actor, true);
        $tab = 'isler';
    } elseif ($do === 'geri_al') {
        $res = $isStaff ? sc_undo($conn, (int)($_POST['lid'] ?? 0)) : [false, 'Bunu yalnız admin edə bilər.'];
    }
    $_SESSION['cd_flash'] = $res;
    header('Location: ' . cd_url()); exit;
}
$flash = $_SESSION['cd_flash'] ?? null; unset($_SESSION['cd_flash']);

/* ---------------- məlumatlar ---------------- */
$del = d_col($conn, 'sifarisler', 'deleted_at') ? ' AND s.deleted_at IS NULL' : '';
$hasProd = d_col($conn, 'sifarisler', 'product_id') && d_table($conn, 'products');
$join = $hasProd ? 'LEFT JOIN products p ON p.id = s.product_id' : '';
$sel = 's.id, ' . (d_col($conn, 'sifarisler', 'sifaris_id') ? 's.sifaris_id' : 'CAST(s.id AS CHAR)') . ' AS kod, '
     . (d_col($conn, 'sifarisler', 'musteri_adi') ? 's.musteri_adi' : "''") . ' AS musteri, s.telefon, s.unvan, '
     . 'COALESCE(NULLIF(' . (d_col($conn, 'sifarisler', 'custom_product_name') ? 's.custom_product_name' : "''") . ",''), " . ($hasProd ? 'p.ad' : "''") . ", '') AS ad";
$srch = '';
if ($q !== '') {
    $l = $conn->real_escape_string('%' . $q . '%');
    $or = ["s.telefon LIKE '$l'", "s.unvan LIKE '$l'"];
    if (d_col($conn, 'sifarisler', 'sifaris_id')) $or[] = "s.sifaris_id LIKE '$l'";
    if (d_col($conn, 'sifarisler', 'musteri_adi')) $or[] = "s.musteri_adi LIKE '$l'";
    $srch = ' AND (' . implode(' OR ', $or) . ')';
}
$notRoad = "NOT EXISTS (SELECT 1 FROM catdirilma_setir l WHERE l.sifaris_id=s.id AND l.status='yolda')";

// 1) hazırdır: iş əmri ilə (çatdırılma addımı aktiv) + köhnə statusla hazır olanlar (iş əmri yoxdur)
$ready = d_rows($conn, "SELECT $sel, t.id AS tid, t.status AS tst, (SELECT MAX(x.bitme) FROM sifaris_tapshiriq x WHERE x.sifaris_id=s.id AND x.status='bitdi' AND x.id<>t.id) AS hazir_vaxt
    FROM sifaris_tapshiriq t JOIN sifarisler s ON s.id=t.sifaris_id $join
    WHERE t.nov LIKE '%catdirilma%' AND t.status IN ('aktiv','icrada') AND $notRoad$del$srch ORDER BY hazir_vaxt DESC, s.id DESC LIMIT 300");
if (d_col($conn, 'sifarisler', 'status_slug')) {
    $hv = d_col($conn, 'sifarisler', 'status_updated_at') ? 's.status_updated_at' : 'NULL';
    $legacy = d_rows($conn, "SELECT $sel, 0 AS tid, '' AS tst, $hv AS hazir_vaxt FROM sifarisler s $join
        WHERE NOT EXISTS (SELECT 1 FROM sifaris_tapshiriq x WHERE x.sifaris_id=s.id)
          AND (s.status_slug LIKE '%\\_yigim' OR s.status_slug LIKE '%catdirilmaya\\_hazir%' OR s.status_slug IN ('catdirilmaya_hazir','catdirilma_hazir'))
          AND s.status_slug NOT LIKE '%kuryer\\_qebul%' AND s.status_slug NOT LIKE '%catdirildi%' AND $notRoad
          AND NOT EXISTS (SELECT 1 FROM catdirilma_setir l2 WHERE l2.sifaris_id=s.id AND l2.status='catdi')$del$srch ORDER BY s.id DESC LIMIT 100");
    $ready = array_merge($ready, $legacy);
}

// 2) hazırlanır
$prep = d_rows($conn, "SELECT $sel, t.id AS tid FROM sifaris_tapshiriq t JOIN sifarisler s ON s.id=t.sifaris_id $join
    WHERE t.nov LIKE '%catdirilma%' AND t.status='gozleyir'$del$srch ORDER BY s.id DESC LIMIT 300");
$prepTasks = [];
if ($prep) {
    $ids = implode(',', array_map(fn($r) => (int)$r['id'], $prep));
    foreach (d_rows($conn, "SELECT id, sifaris_id, ad, status, stansiya_id, bitme FROM sifaris_tapshiriq WHERE sifaris_id IN ($ids) ORDER BY sira, id") as $t) $prepTasks[(int)$t['sifaris_id']][] = $t;
}

// 3) yolda
$road = d_rows($conn, "SELECT l.*, l.id AS lid, d.ad AS surucu, $sel FROM catdirilma_setir l JOIN sifarisler s ON s.id=l.sifaris_id JOIN surucular d ON d.id=l.surucu_id $join
    WHERE l.status='yolda'" . ($kiosk ? ' AND l.surucu_id=' . (int)$meDrv : '') . "$del$srch ORDER BY d.ad, l.tehvil_vaxti DESC, l.id DESC LIMIT 300");

// 4) çatdırıldı
$done = d_rows($conn, "SELECT l.*, l.id AS lid, d.ad AS surucu, $sel FROM catdirilma_setir l JOIN sifarisler s ON s.id=l.sifaris_id JOIN surucular d ON d.id=l.surucu_id $join
    WHERE l.status='catdi'" . ($kiosk ? ' AND l.surucu_id=' . (int)$meDrv : '') . " AND DATE(l.bitme_vaxti) BETWEEN '" . $conn->real_escape_string($from) . "' AND '" . $conn->real_escape_string($to) . "'$del$srch ORDER BY l.bitme_vaxti DESC LIMIT 500");

$ids = array_merge(array_column($ready, 'id'), array_column($road, 'id'));
$money = sc_order_money($conn, $ids);
$drivers = sc_drivers($conn, true);
$todayDone = d_one($conn, "SELECT COUNT(*) AS n, COALESCE(SUM(yigilan),0) AS m FROM catdirilma_setir WHERE status='catdi' AND DATE(bitme_vaxti)='$today'");
$roadDue = array_sum(array_map(fn($r) => (float)$r['yigilmali'], $road));

$azDt = fn($s) => $s ? date('d.m H:i', strtotime((string)$s)) : '';
$map = fn($a) => 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode((string)$a);

/* ---------------- səhifə ---------------- */
if ($kiosk) {
    ?><!DOCTYPE html><html lang="az"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Çatdırılma masası</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
<link rel="stylesheet" href="assets/app.css?v=<?= (int)@filemtime(__DIR__ . '/assets/app.css') ?>"></head><body>
<div class="main" style="margin-left:0;max-width:1200px;margin:0 auto">
<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:12px"><a class="btn ghost" href="<?= axca_h($back) ?>"><i class="bi bi-arrow-left"></i> Masaya qayıt</a>
<b><?= axca_h((string)($station['ad'] ?? '')) ?></b><span class="muted"><?= $actor > 0 ? 'Usta: ' . axca_h($by) : 'Usta yoxdur, əvvəl PIN ilə daxil olun' ?></span></div>
<?php } else axca_layout_start('Çatdırılma masası', 'catdirilma'); ?>
<style>
.cdtabs{display:flex;gap:8px;flex-wrap:wrap;margin:6px 0 12px}
.cdtabs a{display:inline-flex;align-items:center;gap:8px;padding:10px 16px;border-radius:12px;border:1px solid var(--border);background:var(--surface);color:var(--text);text-decoration:none;font-weight:600}
.cdtabs a b{background:var(--bg);border-radius:999px;padding:1px 9px;font-size:13px}
.cdtabs a.on{background:var(--s1);border-color:var(--s1);color:#fff}.cdtabs a.on b{background:rgba(255,255,255,.25);color:#fff}
.ord{display:grid;grid-template-columns:auto 1fr auto;gap:12px;align-items:center;padding:12px 14px;border:1px solid var(--border);border-radius:12px;background:var(--surface);margin-bottom:8px}
.ord input[type=checkbox]{width:26px;height:26px;accent-color:var(--s1)}
.ord .kod{font-weight:800;font-size:16px}.ord .meta{color:var(--text2);font-size:13px;margin-top:2px}
.ord .due{font-weight:800;font-size:17px;text-align:right;white-space:nowrap}
.ord.sel{border-color:var(--s1);background:rgba(37,125,224,.07)}
.handbar{position:sticky;bottom:0;z-index:5;display:flex;gap:8px;flex-wrap:wrap;align-items:center;padding:12px;border:1px solid var(--border);border-radius:12px;background:var(--surface);box-shadow:0 -4px 14px rgba(0,0,0,.08);margin-top:10px}
.road{border:1px solid var(--border);border-radius:12px;background:var(--surface);padding:12px 14px;margin-bottom:8px}
.road form.row{display:flex;gap:8px;flex-wrap:wrap;align-items:end;margin-top:10px}
.road label{font-size:12px;color:var(--text2);display:block}
.road .inp{width:130px}
.bar{height:9px;border-radius:99px;background:var(--bg);overflow:hidden;margin:6px 0}.bar i{display:block;height:100%;background:var(--s3)}
.drv{font-size:13px;font-weight:700;color:var(--text2);text-transform:uppercase;letter-spacing:.6px;margin:16px 0 8px}
.btn.big{padding:13px 20px;font-size:16px}
@media(max-width:700px){.ord{grid-template-columns:auto 1fr}.ord .due{grid-column:1/-1;text-align:left}}
</style>
<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap"><h1 style="margin:0">Çatdırılma masası</h1>
<?php if (!$kiosk): ?><a class="btn ghost" href="surucular.php"><i class="bi bi-truck"></i> Sürücülər və hesab</a><?php endif; ?></div>
<div class="muted" style="margin:6px 0 12px;font-size:14px">Hazır sifarişləri sürücüyə təhvil verin, çatdırılanda qəbul edilən məbləği yazın. Bütün hərəkətlər sürücünün gündəlik vərəqinə və hesab kitabına düşür.</div>

<?php if ($flash): ?><div class="card" style="margin-bottom:12px;border-color:<?= $flash[0] ? 'var(--good)' : 'var(--bad)' ?>"><b class="<?= $flash[0] ? 'msg-ok' : 'msg-err' ?>"><?= axca_h((string)$flash[1]) ?></b></div><?php endif; ?>

<div class="kpis">
  <div class="card kpi"><div class="l">Hazırdır</div><div class="v"><?= count($ready) ?></div><div class="d">çatdırılmaq üçün gözləyir</div></div>
  <div class="card kpi"><div class="l">Yolda</div><div class="v"><?= count($road) ?></div><div class="d">yığılmalı: <?= axca_h(d_money($roadDue)) ?></div></div>
  <div class="card kpi"><div class="l">Bu gün çatdırıldı</div><div class="v"><?= (int)$todayDone['n'] ?></div><div class="d">qəbul edildi: <?= axca_h(d_money((float)$todayDone['m'])) ?></div></div>
  <div class="card kpi"><div class="l">Hazırlanır</div><div class="v"><?= count($prep) ?></div><div class="d">istehsalda</div></div>
</div>

<?php $siOpenN = si_open($conn); $tozN = si_toz_tasks($conn); ?>
<div class="cdtabs">
  <a class="<?= $tab === 'hazir' ? 'on' : '' ?>" href="<?= axca_h(cd_url(['tab' => 'hazir'])) ?>"><i class="bi bi-box-seam"></i> Hazırdır <b><?= count($ready) ?></b></a>
  <a class="<?= $tab === 'yolda' ? 'on' : '' ?>" href="<?= axca_h(cd_url(['tab' => 'yolda'])) ?>"><i class="bi bi-truck"></i> Yolda <b><?= count($road) ?></b></a>
  <a class="<?= $tab === 'hazirlanir' ? 'on' : '' ?>" href="<?= axca_h(cd_url(['tab' => 'hazirlanir'])) ?>"><i class="bi bi-hourglass-split"></i> Hazırlanır <b><?= count($prep) ?></b></a>
  <a class="<?= $tab === 'isler' ? 'on' : '' ?>" href="<?= axca_h(cd_url(['tab' => 'isler'])) ?>"><i class="bi bi-clipboard-check"></i> Sürücü işləri <b><?= count($siOpenN) + count($tozN) ?></b></a>
  <a class="<?= $tab === 'catdi' ? 'on' : '' ?>" href="<?= axca_h(cd_url(['tab' => 'catdi'])) ?>"><i class="bi bi-check2-circle"></i> Çatdırıldı <b><?= count($done) ?></b></a>
</div>

<form method="get" class="card filterbar">
  <input type="hidden" name="tab" value="<?= axca_h($tab) ?>"><?php if ($kiosk): ?><input type="hidden" name="s" value="<?= $sid ?>"><input type="hidden" name="k" value="<?= axca_h($key) ?>"><?php endif; ?>
  <input class="grow" name="q" value="<?= axca_h($q) ?>" placeholder="Sifariş kodu, müştəri, telefon, ünvan">
  <?php if ($tab === 'catdi'): ?><input type="date" name="from" value="<?= axca_h($from) ?>"> <span class="muted">–</span> <input type="date" name="to" value="<?= axca_h($to) ?>"><?php endif; ?>
  <button class="btn" type="submit"><i class="bi bi-search"></i> Axtar</button>
</form>

<?php if ($tab === 'hazir'): ?>
  <?php if (!$ready): ?><div class="card empty">Hazır sifariş yoxdur. İstehsal bitən kimi burada görünəcək. Hazırlanan sifarişlər üçün "Hazırlanır" bölməsinə baxın.</div><?php else: ?>
  <form method="post" id="hf">
    <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="tehvil"><input type="hidden" name="tab" value="hazir">
    <?php if ($kiosk): ?><input type="hidden" name="s" value="<?= $sid ?>"><input type="hidden" name="k" value="<?= axca_h($key) ?>"><?php endif; ?>
    <?php foreach ($ready as $r): $m = $money[(int)$r['id']] ?? ['due' => 0, 'tot' => 0]; ?>
    <label class="ord" for="o<?= (int)$r['id'] ?>">
      <input type="checkbox" name="ids[]" value="<?= (int)$r['id'] ?>" id="o<?= (int)$r['id'] ?>">
      <div>
        <div class="kod"><?= axca_h($r['kod']) ?> <span style="font-weight:600"><?= axca_h($r['musteri']) ?></span> <?php if ((int)$r['tid'] === 0): ?><span class="tag alt">köhnə status</span><?php endif; ?></div>
        <div class="meta"><?= axca_h($r['ad']) ?><?= $r['hazir_vaxt'] ? ' · hazır oldu: ' . axca_h($azDt($r['hazir_vaxt'])) : '' ?></div>
        <?= qz_paket_yazi($conn, (int)$r['id'], false) ?>
        <div class="meta"><i class="bi bi-geo-alt"></i> <?= axca_h($r['unvan'] ?: 'ünvan yoxdur') ?><?php if ($r['unvan']): ?> · <a href="<?= axca_h($map($r['unvan'])) ?>" target="_blank" rel="noopener">xəritə</a><?php endif; ?>
          <?php if ($r['telefon']): ?> · <a href="tel:<?= axca_h($r['telefon']) ?>"><i class="bi bi-telephone"></i> <?= axca_h($r['telefon']) ?></a><?php endif; ?></div>
      </div>
      <div class="due"><?php if ($m['due'] > 0.009): ?><span class="msg-err"><?= axca_h(d_money($m['due'])) ?></span><div class="muted" style="font-size:12px;font-weight:400">müştəridən yığılacaq</div>
        <?php else: ?><span class="msg-ok">Ödənilib</span><?php endif; ?></div>
    </label>
    <?php endforeach; ?>
    <div class="handbar">
      <b id="selN">0 seçildi</b>
      <?php if ($kiosk): ?><span class="muted">Təhvil alan: <b><?= axca_h($by) ?></b></span>
      <?php else: ?><select class="inp" name="surucu" required><option value="">Sürücü seçin…</option><?php foreach ($drivers as $d): ?><option value="<?= (int)$d['id'] ?>" <?= (int)$d['id'] === $meDrv ? 'selected' : '' ?>><?= axca_h($d['ad']) ?></option><?php endforeach; ?></select><?php endif; ?>
      <input class="inp" type="date" name="tarix" value="<?= $today ?>" title="Reys günü">
      <button class="btn big" type="submit" id="hb" disabled><i class="bi bi-truck"></i> <?= $kiosk ? "Hazır məhsulu təhvil al" : "Sürücüyə təhvil ver" ?></button>
      <?php if (!$kiosk && !$drivers): ?><span class="msg-err">Sürücü yoxdur. <?php if (!$kiosk): ?><a href="surucular.php">Sürücü əlavə edin</a><?php endif; ?></span><?php endif; ?>
    </div>
  </form>
  <?php endif; ?>

<?php elseif ($tab === 'isler'): ?>
  <?php include __DIR__ . '/inc/surucu_is_view.php'; ?>

<?php elseif ($tab === 'yolda'): ?>
  <?php if (!$road): ?><div class="card empty">Yolda sifariş yoxdur.</div><?php endif; $lastD = null;
  foreach ($road as $r): if ($lastD !== $r['surucu']) { $lastD = $r['surucu']; echo '<div class="drv"><i class="bi bi-truck"></i> ' . axca_h($r['surucu']) . '</div>'; }
      $m = $money[(int)$r['sifaris_id']] ?? ['due' => 0]; $due = (float)$r['yigilmali']; ?>
    <div class="road">
      <div style="display:flex;gap:10px;flex-wrap:wrap;justify-content:space-between">
        <div><div class="kod" style="font-weight:800;font-size:16px"><?= axca_h($r['kod']) ?> <span style="font-weight:600"><?= axca_h($r['musteri']) ?></span></div>
          <div class="muted" style="font-size:13px"><?= axca_h($r['ad']) ?> · təhvil: <?= axca_h($azDt($r['tehvil_vaxti'])) ?></div>
          <div class="muted" style="font-size:13px"><i class="bi bi-geo-alt"></i> <?= axca_h($r['unvan'] ?: 'ünvan yoxdur') ?><?php if ($r['unvan']): ?> · <a href="<?= axca_h($map($r['unvan'])) ?>" target="_blank" rel="noopener">xəritə</a><?php endif; ?>
            <?php if ($r['telefon']): ?> · <a href="tel:<?= axca_h($r['telefon']) ?>"><?= axca_h($r['telefon']) ?></a><?php endif; ?></div><?= qz_paket_yazi($conn, (int)$r['sifaris_id'], true) ?></div>
        <div style="text-align:right"><?php if ($due > 0.009): ?><b class="msg-err" style="font-size:18px"><?= axca_h(d_money($due)) ?></b><div class="muted" style="font-size:12px">yığılmalı</div><?php else: ?><b class="msg-ok">Ödənilib</b><?php endif; ?></div>
      </div>
      <form method="post" class="row">
        <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="tab" value="yolda"><input type="hidden" name="lid" value="<?= (int)$r['lid'] ?>">
        <?php if ($kiosk): ?><input type="hidden" name="s" value="<?= $sid ?>"><input type="hidden" name="k" value="<?= axca_h($key) ?>"><?php endif; ?>
        <div><label>Yığılmalı (₼)</label><input class="inp" value="<?= axca_h(number_format(max(0, $due), 2, '.', '')) ?>" readonly tabindex="-1" style="background:var(--bg)"></div>
        <div><label>Qəbul edilən məbləğ (₼)</label><input class="inp" type="number" step="0.01" min="0" name="got" value="<?= axca_h(number_format(max(0, $due), 2, '.', '')) ?>"></div>
        <button class="btn green big" name="do" value="catdi" type="submit"><i class="bi bi-check2-circle"></i> Çatdırıldı</button>
        <div><label>Qayıtma səbəbi</label><input class="inp" name="why" placeholder="məs. müştəri evdə yoxdur" style="width:200px"></div>
        <button class="btn ghost" name="do" value="qayitdi" type="submit" onclick="return confirm('Sifariş çatdırıla bilmədi, geri qayıtsın?')"><i class="bi bi-arrow-return-left"></i> Qayıtdı</button>
      </form>
    </div>
  <?php endforeach; ?>

<?php elseif ($tab === 'hazirlanir'): ?>
  <?php if (!$prep): ?><div class="card empty">Hazırlanan sifariş yoxdur.</div><?php endif;
  foreach ($prep as $r):
      $ts = array_values(array_filter($prepTasks[(int)$r['id']] ?? [], fn($t) => (int)$t['id'] !== (int)$r['tid']));
      $n = count($ts); $dn = count(array_filter($ts, fn($t) => $t['status'] === 'bitdi'));
      $cur = array_filter($ts, fn($t) => in_array($t['status'], ['aktiv', 'icrada'], true));
      $eta = o_eta_get($conn, (int)$r['id']); $sts = st_all($conn); ?>
    <div class="road">
      <div style="display:flex;gap:10px;flex-wrap:wrap;justify-content:space-between;align-items:center">
        <div><b style="font-size:16px"><?= axca_h($r['kod']) ?></b> <span style="font-weight:600"><?= axca_h($r['musteri']) ?></span> <span class="muted">· <?= axca_h($r['ad']) ?></span></div>
        <div><?php if ($eta): ?><span class="pill" style="background:#e0efff;color:#1757ac"><i class="bi bi-calendar-event"></i> hazır olacaq: <?= axca_h(o_az_date($eta['date'])) ?></span><?php else: ?><span class="muted">tarix qoyulmayıb</span><?php endif; ?>
          <?php if (!$kiosk): ?> <a class="btn ghost" href="sifaris_bax.php?id=<?= (int)$r['id'] ?>">Aç</a><?php endif; ?></div>
      </div>
      <div class="bar"><i style="width:<?= $n ? (int)round($dn / $n * 100) : 0 ?>%"></i></div>
      <div class="muted" style="font-size:13px"><?= $dn ?> / <?= $n ?> mərhələ bitib ·
        <?php if ($cur): foreach ($cur as $t): ?>indi: <b><?= axca_h($t['ad']) ?></b><?= (int)$t['stansiya_id'] && isset($sts[(int)$t['stansiya_id']]) ? ' (' . axca_h($sts[(int)$t['stansiya_id']]['ad']) . ')' : '' ?> <?php endforeach; else: ?>gözləyir<?php endif; ?></div>
    </div>
  <?php endforeach; ?>

<?php else: /* çatdırıldı */
  $sumGot = array_sum(array_map(fn($r) => (float)$r['yigilan'], $done)); $sumFee = array_sum(array_map(fn($r) => (float)$r['haqq'], $done)); ?>
  <div class="kpis"><div class="card kpi"><div class="l">Çatdırılan</div><div class="v"><?= count($done) ?></div></div>
    <div class="card kpi"><div class="l">Qəbul edilən məbləğ</div><div class="v"><?= axca_h(d_money($sumGot)) ?></div></div></div>
  <?php if (!$done): ?><div class="card empty">Bu aralıqda çatdırılma yoxdur.</div><?php else: ?>
  <div class="card scroll"><table class="rt" style="width:100%"><thead><tr><th>Vaxt</th><th>Sürücü</th><th>Sifariş</th><th>Yığılmalı</th><th>Qəbul edilən</th><?php if ($isStaff): ?><th></th><?php endif; ?></tr></thead><tbody>
  <?php foreach ($done as $r): ?><tr>
    <td data-l="Vaxt"><?= axca_h($azDt($r['bitme_vaxti'])) ?></td><td data-l="Sürücü"><?= axca_h($r['surucu']) ?></td>
    <td data-l="Sifariş"><b><?= axca_h($r['kod']) ?></b> <?= axca_h($r['musteri']) ?><br><small class="muted"><?= axca_h($r['ad']) ?></small></td>
    <td data-l="Yığılmalı"><?= axca_h(d_money((float)$r['yigilmali'])) ?></td><td data-l="Qəbul edilən"><b><?= axca_h(d_money((float)$r['yigilan'])) ?></b></td>
    <?php if ($isStaff): ?><td><form method="post" onsubmit="return confirm('Çatdırılma geri alınsın? Qəbul edilən məbləğ hesabdan silinəcək.')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="geri_al"><input type="hidden" name="tab" value="catdi"><input type="hidden" name="lid" value="<?= (int)$r['lid'] ?>"><button class="btn ghost" type="submit"><i class="bi bi-arrow-counterclockwise"></i> Geri al</button></form></td><?php endif; ?></tr>
  <?php endforeach; ?></tbody></table></div><?php endif; ?>
<?php endif; ?>

<script>
(function(){
  var f=document.getElementById('hf'); if(!f) return;
  var n=document.getElementById('selN'), b=document.getElementById('hb');
  function upd(){var c=f.querySelectorAll('input[name="ids[]"]:checked');n.textContent=c.length+' seçildi';b.disabled=!c.length;
    f.querySelectorAll('.ord').forEach(function(o){o.classList.toggle('sel',o.querySelector('input').checked);});}
  f.addEventListener('change',upd);upd();
  setInterval(function(){if(!f.querySelector('input[name="ids[]"]:checked')&&document.activeElement===document.body)location.reload();},60000);
})();
</script>
<?php if ($kiosk) echo '</div></body></html>'; else axca_layout_end();
