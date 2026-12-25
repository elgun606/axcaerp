<?php
/**
 * stansiya.php - iş masasının monitor ekranı (giriş tələb etmir, gizli token ilə açılır).
 * Ünvan: /stansiya.php?s=<masa id>&k=<token>
 * Masaya düşən usta davamiyyətə görə avtomatik görünür; avtomatik yoxdursa PIN ilə daxil olmaq olar.
 */
require_once __DIR__ . '/inc/auth_guard.php';
axca_guard_session();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/orders_lib.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/tasks_lib.php';
require_once __DIR__ . '/inc/muqavile_lib.php';
require_once __DIR__ . '/inc/isemri_lib.php';

$sid = (int)($_GET['s'] ?? 0); $key = (string)($_GET['k'] ?? '');
$all = tk_ensure($conn) ? st_all($conn) : [];
if ($all) mq_heal($conn);
if ($all) tk_backfill_kenar($conn);
$st = $all[$sid] ?? null;
if (!$st || (int)$st['aktiv'] !== 1 || $key === '' || !hash_equals((string)$st['token'], $key)) {
    http_response_code(404);
    echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><body style="font-family:system-ui;background:#0f172a;color:#e2e8f0;display:grid;place-items:center;height:100vh;margin:0"><div style="text-align:center"><h2>Bu ünvan etibarsızdır</h2><p>Masanın düzgün linkini admin paneldən (İş masaları) götürün.</p></div>';
    exit;
}
$self = 'stansiya.php?s=' . $sid . '&k=' . urlencode($key);

/* PIN ilə daxil olmuş işçi (bu brauzer sessiyasında, 10 saat) */
$pinUid = 0;
if (!empty($_SESSION['st_pin'][$sid]) && time() - (int)$_SESSION['st_pin'][$sid]['t'] < 36000) $pinUid = (int)$_SESSION['st_pin'][$sid]['u'];
$cur = st_current($conn, $sid);
$workerId = $pinUid > 0 ? $pinUid : $cur['uid'];
$src = $pinUid > 0 ? 'pin' : $cur['src'];
$users = tk_users($conn);

$deskRevs = ie_reviews_for_desk($conn, $sid, (int)$workerId); $revAllowed = array_map(fn($r) => (int)$r['hedef_id'], $deskRevs);
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $do = (string)($_POST['do'] ?? '');
    $flash = null;
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $flash = [false, 'Sessiya yenilənib, yenidən cəhd edin.'];
    elseif ($do === 'pin') {
        if (($_SESSION['st_lock'] ?? 0) > time()) $flash = [false, 'Çox səhv cəhd. Bir az gözləyin.'];
        else {
            $u = st_pin_find($conn, $sid, (string)($_POST['pin'] ?? ''));
            if ($u > 0) { $_SESSION['st_pin'][$sid] = ['u' => $u, 't' => time()]; $_SESSION['st_fail'] = 0; $flash = [true, 'Salam, ' . ($users[$u]['login'] ?? '')]; }
            else { $_SESSION['st_fail'] = (int)($_SESSION['st_fail'] ?? 0) + 1; if ($_SESSION['st_fail'] >= 5) { $_SESSION['st_lock'] = time() + 60; $_SESSION['st_fail'] = 0; } $flash = [false, 'PIN səhvdir və ya bu masaya aid deyil.']; }
        }
    } elseif ($do === 'logout') { unset($_SESSION['st_pin'][$sid]); $flash = [true, 'Çıxış edildi.']; }
    elseif ($do === 'problem') {
        $tid = (int)($_POST['id'] ?? 0); $t = d_one($conn, "SELECT stansiya_id FROM sifaris_tapshiriq WHERE id=$tid");
        if (!$t || (int)$t['stansiya_id'] !== $sid) $flash = [false, 'Bu tapşırıq bu masaya aid deyil.'];
        elseif (($actor = st_task_actor($conn, (array)d_one($conn, "SELECT usta_ids, komek_ids, icraci FROM sifaris_tapshiriq WHERE id=$tid"), $sid, $pinUid)) <= 0) $flash = [false, 'Əvvəlcə PIN ilə daxil olun.'];
        else $flash = ie_problem_add($conn, $tid, $actor, (string)($_POST['novu'] ?? 'diger'), (string)($_POST['qeyd'] ?? ''), ie_save_images('sekil'), (int)($_POST['geri_id'] ?? 0), (int)($_POST['cidd'] ?? 2));
    }
    elseif ($do === 'review') {
        $pr = d_one($conn, "SELECT p.id, p.hedef_id, h.stansiya_id AS hs FROM is_emri_problem p JOIN sifaris_tapshiriq h ON h.id=p.hedef_id WHERE p.id=" . (int)($_POST['pid'] ?? 0));
        if (!$pr || ((int)$pr['hs'] !== $sid && !in_array((int)$pr['hedef_id'], $revAllowed, true))) $flash = [false, 'Bu yoxlama bu masaya aid deyil.'];
        elseif ($workerId <= 0) $flash = [false, 'Əvvəlcə PIN ilə daxil olun.'];
        else $flash = ie_problem_review($conn, (int)$pr['id'], $workerId, (string)($_POST['qerar'] ?? ''), (string)($_POST['qeyd'] ?? ''), true);
    }
    elseif (in_array($do, ['start', 'finish'], true)) {
        $tid = (int)($_POST['id'] ?? 0);
        $t = d_one($conn, "SELECT stansiya_id FROM sifaris_tapshiriq WHERE id=$tid");
        if (!$t || ((int)$t['stansiya_id'] !== $sid && !in_array($tid, $revAllowed, true))) $flash = [false, 'Bu tapşırıq bu masaya aid deyil.'];
        elseif (($actor = st_task_actor($conn, (array)d_one($conn, "SELECT usta_ids, komek_ids, icraci FROM sifaris_tapshiriq WHERE id=$tid"), $sid, $pinUid)) <= 0) $flash = [false, 'Əvvəlcə PIN ilə daxil olun (bu tapşırığa işçi təyin olunmayıb, masada da usta yoxdur).'];
        else {
            $flash = tk_action($conn, $tid, $do, $actor, true);
            // hesabat tapşırığı başlayan kimi birbaşa hesabat formuna keç
            if ($do === 'start' && $flash[0] && ($scr = st_task_screen((string)($conn->query("SELECT nov FROM sifaris_tapshiriq WHERE id=$tid")->fetch_assoc()['nov'] ?? ''))) !== null) {
                header('Location: ' . $scr[0] . '?t=' . $tid . '&s=' . $sid . '&k=' . urlencode($key)); exit;
            }
        }
    }
    $_SESSION['st_flash'] = $flash;
    header('Location: ' . $self); exit;
}
$flash = $_SESSION['st_flash'] ?? null; unset($_SESSION['st_flash']);

if (function_exists('o_prio_ensure')) o_prio_ensure($conn);
$rows = d_rows($conn, "SELECT t.*, s.prioritet AS prio, s.sifaris_id AS kod, s.aciqlama, s.en, s.derinlik, s.hundurluk, s.metal_rengi, s.laminant_rengi,
        COALESCE(NULLIF(s.custom_product_name,''), '') AS pname
    FROM sifaris_tapshiriq t JOIN sifarisler s ON s.id=t.sifaris_id
    WHERE t.stansiya_id=$sid AND t.status IN ('icrada','aktiv','gozleyir')
    ORDER BY FIELD(t.status,'icrada','aktiv','gozleyir'), s.prioritet DESC, t.sifaris_id ASC, t.sira ASC LIMIT 60");
$work = array_values(array_filter($rows, fn($r) => $r['status'] !== 'gozleyir'));
$next = array_values(array_filter($rows, fn($r) => $r['status'] === 'gozleyir'));
ie_ensure($conn); $probs = ie_open_problems($conn, array_map(fn($r) => (int)$r['id'], $rows));
$revs = ie_review_for($conn, array_map(fn($r) => (int)$r['id'], $rows));
$wGroups = []; foreach ($work as $r) $wGroups[(int)$r['sifaris_id']][] = $r;
$nGroups = []; foreach ($next as $r) $nGroups[(int)$r['sifaris_id']][] = $r;
$cntRun = count(array_filter($work, fn($r) => $r['status'] === 'icrada')); $cntGo = count($work) - $cntRun;

/* bu günkü iş: bu masada, işçi üzrə */
$todaySec = 0; $todayN = 0;
if ($workerId > 0) foreach (d_rows($conn, "SELECT baslama, bitme FROM sifaris_tapshiriq WHERE stansiya_id=$sid AND icraci=$workerId AND baslama >= CURDATE() AND status IN ('bitdi','icrada')") as $r) {
    $todayN++; $todaySec += max(0, strtotime($r['bitme'] ?: date('Y-m-d H:i:s')) - strtotime((string)$r['baslama']));
}
$wName = $workerId > 0 ? ($users[$workerId]['login'] ?? '—') : '';
$srcLabel = ['pin' => 'PIN ilə daxil olub', 'manual' => 'Admin təyin edib', 'auto' => 'Bu gün işə gəlib · avtomatik', 'test' => 'TEST rejimi: işdə sayılır', 'daimi' => 'Bu masanın daimi ustası', 'none' => ''][$src] ?? '';
$present = st_present_today($conn);
$t0 = $workerId > 0 && isset($present[$workerId]) ? substr($present[$workerId], 11, 5) : '';
?><!DOCTYPE html>
<html lang="az"><head><meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= axca_h($st['ad']) ?> · AXCA</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
<style>
*{box-sizing:border-box}
:root{--bg:#0b1220;--card:#131d33;--line:#243251;--mut:#94a3b8;--tx:#e8edf5;--blue:#257de0;--green:#16a34a;--red:#dc2626;--org:#f47230}
body{margin:0;background:var(--bg);color:var(--tx);font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;font-size:16px}
.bar{display:flex;align-items:center;gap:12px;padding:8px 16px;background:#101a2f;border-bottom:1px solid var(--line);flex-wrap:wrap;position:sticky;top:0;z-index:5}
.bar h1{margin:0;font-size:20px;white-space:nowrap}
.av{width:38px;height:38px;border-radius:50%;background:var(--blue);display:grid;place-items:center;font-size:18px;font-weight:700;flex:none}.av.none{background:#475569}
.wn{line-height:1.15}.wn b{font-size:16px;display:block}.wn small{color:var(--mut);font-size:12px}
.today{color:var(--mut);font-size:13px;line-height:1.15;text-align:right}.today b{color:var(--tx);font-size:16px}
.clock{font-size:24px;font-weight:700;font-variant-numeric:tabular-nums}
.sp{flex:1}
.pinf{display:flex;gap:6px;align-items:center}
.pinf input{font-size:16px;padding:7px 10px;width:96px;border-radius:9px;border:1px solid #334566;background:var(--bg);color:#fff;text-align:center;letter-spacing:3px}
.btn{border:0;border-radius:10px;padding:8px 14px;font-size:14px;font-weight:700;background:#334566;color:#fff;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;gap:6px}
.main{padding:12px 16px 30px;display:grid;gap:12px;max-width:1100px;margin:0 auto}
.chips{display:flex;gap:8px;flex-wrap:wrap}
.chip{background:var(--card);border:1px solid var(--line);border-radius:999px;padding:5px 14px;font-size:14px;color:var(--mut)}.chip b{color:var(--tx);font-size:16px}
.flash{padding:9px 14px;border-radius:10px;font-weight:600;font-size:15px}.ok{background:#12351f;color:#8de5ae}.err{background:#3a1515;color:#ffb4b4}
.warn{background:#3a2a10;color:#fcd9a0;border:1px solid #7a5a1f;border-radius:10px;padding:10px 14px;font-size:14px}
.sec{margin:6px 0 0;color:var(--mut);font-weight:700;font-size:13px;text-transform:uppercase;letter-spacing:.6px}
.og{background:var(--card);border:1px solid var(--line);border-radius:14px;overflow:hidden}
.og.run{border-color:var(--blue)}.og.go{border-color:var(--org)}
.oh{display:flex;gap:10px;align-items:baseline;flex-wrap:wrap;padding:10px 14px;background:rgba(255,255,255,.03);border-bottom:1px solid var(--line)}
.oh .code{font-size:20px;font-weight:800}.oh .pn{color:#cbd5e6}.oh .sp2{color:var(--mut);font-size:13px}
.pill{display:inline-block;padding:2px 10px;border-radius:999px;font-size:12px;font-weight:700;vertical-align:middle;color:#fff;white-space:nowrap}
.tr{display:flex;gap:12px;align-items:center;flex-wrap:wrap;padding:10px 14px;border-top:1px solid var(--line)}.tr:first-of-type{border-top:0}
.tr .nm{font-size:19px;font-weight:700;flex:1;min-width:180px}
.tr .nm small{display:block;font-size:13px;font-weight:400;color:var(--mut);margin-top:2px}
.big{border:0;border-radius:12px;padding:12px 26px;font-size:20px;font-weight:800;cursor:pointer;color:#fff;min-width:150px;text-decoration:none;text-align:center;display:inline-block}
.start{background:var(--green)}.fin{background:var(--red)}.scr{background:var(--blue)}
.bigt{font-variant-numeric:tabular-nums;font-size:34px;font-weight:800;letter-spacing:1px;color:#9ec5ff;background:#0b1626;border:1px solid #1d4f9a;border-radius:12px;padding:6px 16px;line-height:1.2;white-space:nowrap}.bigt.late{color:#ff9d9d;border-color:#7a2b2b}.bigt:before{content:'⏱ ';font-size:22px}.tim{font-variant-numeric:tabular-nums;font-size:15px;color:#9ec5ff}.tim.late{color:#ff9d9d;font-weight:700}
.dt{padding:0 14px 10px;font-size:13px;color:#b8c4d8}.dt summary{cursor:pointer;color:var(--mut)}
.ph{padding:8px 14px 4px}.phl{color:#8fb4ff;font-size:13px;font-weight:700}.phl b{color:#fff}.phs{display:flex;gap:8px;flex-wrap:wrap;margin-top:6px}.phs img{width:96px;height:96px;object-fit:cover;border-radius:10px;border:1px solid var(--line)}
.dt .im{display:flex;gap:6px;flex-wrap:wrap;margin:6px 0}.dt img{width:64px;height:64px;object-fit:cover;border-radius:8px;border:1px solid var(--line)}
.pb{margin:0 14px 10px;border:1px solid #7a5a1f;background:#2a2210;border-radius:10px;padding:8px 12px;font-size:14px;color:#fcd9a0}
.rvbox{border:1px solid var(--line);border-left:5px solid #ef4444;background:var(--card);border-radius:14px;padding:12px 14px}
.rvh{color:#ff6b6b;font-weight:800;font-size:16px}
.rv{margin:10px 0 0;border:1px solid var(--line);background:#0e1830;border-radius:12px;padding:12px 14px;color:var(--tx);font-size:15px}
.rv .t{font-size:18px;font-weight:800;color:#fff}.rv .t small{font-weight:600;color:#7dd3fc;font-size:14px;margin-left:6px}
.rv .rw{display:grid;grid-template-columns:130px 1fr;gap:6px 12px;margin-top:10px;align-items:baseline}
.rv .rw .l{color:#8fb4ff;font-size:13px;font-weight:700;text-transform:uppercase;letter-spacing:.4px}.rv .rw .v{color:#fff;font-size:16px;font-weight:600}.rv .rw .v small{color:var(--mut);font-weight:400;font-size:13px}
.rv .why{background:#1a2744;border-left:4px solid #fbbf24;border-radius:8px;padding:10px 14px;font-size:17px;color:#fff;margin-top:10px;line-height:1.35}.rv .why b{color:#fbbf24;font-size:12px;text-transform:uppercase;letter-spacing:.5px;display:block;margin-bottom:2px}
.rv .im{display:flex;gap:6px;margin:8px 0}.rv .im img{width:72px;height:72px;object-fit:cover;border-radius:8px;border:1px solid var(--line)}
.rv .acts{margin-top:12px;display:flex;gap:10px;flex-wrap:wrap;align-items:center}.rv .acts form{margin:0;display:flex;gap:8px;flex-wrap:wrap;flex:1}
.rv input[type=text]{flex:1;min-width:160px;font:inherit;font-size:15px;padding:10px 12px;border-radius:10px;border:1px solid #334566;background:var(--bg);color:#fff}
.sv{display:inline-block;padding:2px 12px;border-radius:999px;font-size:13px;font-weight:800;color:#fff}.sv1{background:#4d7c0f}.sv2{background:#b45309}.sv3{background:#b91c1c}
.chk{background:#d97706}.fix{background:#0d9488}
@media(max-width:640px){.rv .rw{grid-template-columns:1fr}}
.pf{padding:0 14px 10px}.pf summary{cursor:pointer;color:#f0a0a0;font-size:13px}.pf form{display:grid;gap:6px;margin-top:6px;max-width:460px}
.pf select,.pf textarea{font:inherit;font-size:14px;padding:7px 9px;border-radius:8px;border:1px solid #334566;background:var(--bg);color:#fff}
.nx{display:flex;gap:10px;align-items:center;flex-wrap:wrap;padding:8px 14px;border-top:1px solid var(--line);font-size:14px;color:#c4cfe2}.nx:first-of-type{border-top:0}
.empty{text-align:center;padding:36px 16px;background:var(--card);border:1px dashed var(--line);border-radius:14px;color:var(--mut)}
.empty i{font-size:40px}.empty h2{margin:8px 0 2px;color:var(--tx);font-size:22px}
@media(max-width:640px){.big{width:100%}.bar h1{font-size:17px}.tr .nm{font-size:17px}}
</style></head><body>
<div class="bar">
  <i class="bi bi-display" style="font-size:24px;color:var(--blue)"></i><h1><?= axca_h($st['ad']) ?></h1>
  <div class="av <?= $workerId ? '' : 'none' ?>"><?= $workerId ? axca_h(mb_strtoupper(mb_substr($wName, 0, 1))) : '?' ?></div>
  <div class="wn"><?php if ($workerId): ?><b><?= axca_h($wName) ?></b><small><?= axca_h($srcLabel) ?><?= $t0 ? ' · giriş ' . $t0 : '' ?></small><?php else: ?><b>Usta yoxdur</b><small>PIN ilə daxil olun</small><?php endif; ?></div>
  <?php if ($workerId): $wst = ie_worker_stats($conn, (int)$workerId, 30); ?><div class="today">Bu gün<br><b><?= axca_h(st_dur($todaySec)) ?></b> · <?= $todayN ?> iş</div>
  <div class="today" title="Son 30 gün: təsdiqlənmiş qüsurlar">Səhv (30 gün)<br><b style="color:<?= $wst['err'] ? '#fca5a5' : '#86efac' ?>"><?= axca_h(ie_stats_line($wst)) ?></b></div><?php endif; ?>
  <div class="sp"></div>
  <a class="btn" style="text-decoration:none" href="qr.php?s=<?= $sid ?>&t=<?= axca_h(urlencode((string)$st['token'])) ?>">QR oxut</a>
  <form method="post" class="pinf"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="pin"><input type="password" name="pin" inputmode="numeric" autocomplete="off" placeholder="PIN" maxlength="16"><button class="btn" type="submit"><?= $workerId ? 'Dəyiş' : 'Daxil ol' ?></button></form>
  <?php if ($pinUid): ?><form method="post"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="logout"><button class="btn" type="submit">Çıxış</button></form><?php endif; ?>
  <div class="clock" id="clk"><?= date('H:i') ?></div>
</div>
<div class="main">
  <?php if ($flash): ?><div class="flash <?= $flash[0] ? 'ok' : 'err' ?>"><?= axca_h($flash[1]) ?></div><?php endif; ?>
  <?php $noOne = array_filter($work, fn($r) => trim((string)$r['usta_ids']) === '' && trim((string)($r['komek_ids'] ?? '')) === ''); if (!$workerId && $noOne): ?><div class="warn">İşçi təyin olunmayan tapşırıq var, amma masada usta yoxdur. Usta PIN ilə daxil olub başlaya bilər və ya admin masaya adam təyin edə bilər. Admin işçi təyin etdiyi tapşırıqlar PIN tələb etmir.</div><?php endif; ?>
  <?php if ($deskRevs): ?>
  <div class="rvbox"><div class="rvh">⛔ DİQQƏT: geri qaytarılan səhv (<?= count($deskRevs) ?>)</div>
  <?php foreach ($deskRevs as $rv): $rim = json_decode((string)$rv['sekiller'], true) ?: []; $chk = $rv['status'] === 'yoxlama'; $here = (int)$rv['hedef_stn'] === $sid; $hscr = st_task_screen((string)$rv['hedef_nov']); $cd = (int)$rv['ciddilik']; ?>
    <div class="rv"><div class="t">Sifariş <?= axca_h($rv['kod']) ?><small><?= axca_h($rv['pname']) ?></small></div>
      <div class="rw">
        <div class="l">Qaytarılan mərhələ</div><div class="v"><?= axca_h($rv['hedef_ad']) ?></div>
        <div class="l">Bildirən</div><div class="v"><?= axca_h($rv['uad'] ?: '—') ?> <small>· «<?= axca_h($rv['src_ad'] ?? '') ?>» mərhələsi · <?= axca_h(o_dt((string)$rv['created_at'])) ?></small></div>
        <div class="l">Növ / dərəcə</div><div class="v"><?= axca_h(ie_types()[$rv['novu']] ?? '') ?> <span class="sv sv<?= $cd ?>"><?= axca_h(ie_cidd()[$cd] ?? '') ?></span></div>
        <div class="l">Vəziyyət</div><div class="v"><?= $chk ? '<span style="color:#fbbf24">Yoxlama gözləyir</span>' : '<span style="color:#5eead4">Qüsur təsdiqləndi: düzəliş gedir</span>' ?></div>
      </div>
      <div class="why"><b>Səbəb</b><?= trim((string)$rv['qeyd']) !== '' ? nl2br(axca_h($rv['qeyd'])) : '<span style="color:#94a3b8">Səbəb yazılmayıb</span>' ?></div>
      <?php if ($rim): ?><div class="im"><?php foreach ($rim as $pi): $pu = 'uploads/problem/' . rawurlencode(basename((string)$pi)); ?><a href="<?= axca_h($pu) ?>" target="_blank" rel="noopener"><img src="<?= axca_h($pu) ?>" alt=""></a><?php endforeach; ?></div><?php endif; ?>
      <div class="acts">
      <?php if ($chk): ?>
        <form method="post" style="flex:none"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="review"><input type="hidden" name="pid" value="<?= (int)$rv['id'] ?>"><input type="hidden" name="qerar" value="tesdiq"><button class="big chk" style="min-width:0;font-size:17px;padding:12px 20px" type="submit">✔ Qüsur doğrudur: düzəldəcəm</button></form>
        <form method="post"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="review"><input type="hidden" name="pid" value="<?= (int)$rv['id'] ?>"><input type="hidden" name="qerar" value="redd"><input type="text" name="qeyd" placeholder="Qüsur yoxdursa: səbəbi yazın" autocomplete="off"><button class="btn" type="submit">✖ Qüsur yoxdur</button></form>
      <?php elseif (!$here && (int)$rv['hedef_stn'] > 0 && isset($all[(int)$rv['hedef_stn']])): $os = $all[(int)$rv['hedef_stn']]; ?>
        <a class="big scr" href="stansiya.php?s=<?= (int)$os['id'] ?>&k=<?= axca_h(urlencode((string)$os['token'])) ?>"><i class="bi bi-display"></i> «<?= axca_h($os['ad']) ?>» masasında düzəlt</a>
      <?php else: ?>
        <form method="post" style="flex:none"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="id" value="<?= (int)$rv['hedef_id'] ?>">
          <?php if ($rv['hedef_status'] === 'aktiv'): ?><button class="big start" name="do" value="start" type="submit"><i class="bi bi-play-fill"></i> Düzəlişə başla</button>
          <?php else: ?>
            <?php if ($hscr && $here): ?><a class="big scr" href="<?= axca_h($hscr[0]) ?>?t=<?= (int)$rv['hedef_id'] ?>&s=<?= $sid ?>&k=<?= axca_h(urlencode($key)) ?>"><i class="bi bi-clipboard2-data"></i> <?= axca_h($hscr[1]) ?></a><?php endif; ?>
            <button class="big fix" name="do" value="finish" type="submit" onclick="return confirm('Düzəliş bitdi? İş növbəti masaya qayıdacaq.')"><i class="bi bi-check2-circle"></i> Düzəliş bitdi</button>
          <?php endif; ?></form>
      <?php endif; ?>
      </div>
    </div>
  <?php endforeach; ?></div><?php endif; ?>
  <div class="chips"><span class="chip">İcrada <b><?= $cntRun ?></b></span><span class="chip">Başlamağa hazır <b><?= $cntGo ?></b></span><span class="chip">Növbədə <b><?= count($next) ?></b></span></div>

  <?php if (!$work): ?><div class="empty"><i class="bi bi-cup-hot"></i><h2>İndi gözləyən iş yoxdur</h2><div>Yeni tapşırıq çatanda burada avtomatik görünəcək.</div></div><?php endif; ?>

  <?php foreach ($wGroups as $oid => $grp): $g0 = $grp[0]; $isRun = (bool)array_filter($grp, fn($r) => $r['status'] === 'icrada');
    $specs = []; foreach (['en' => 'En', 'derinlik' => 'Dər.', 'hundurluk' => 'Hünd.'] as $k => $l) if ((float)($g0[$k] ?? 0) > 0) $specs[] = $l . ' ' . rtrim(rtrim(number_format((float)$g0[$k], 1, '.', ''), '0'), '.');
    $col = array_filter([trim((string)($g0['metal_rengi'] ?? '')), trim((string)($g0['laminant_rengi'] ?? ''))]);
    $inf = ie_order_info($conn, (int)$oid); $note = trim((string)$g0['aciqlama']); ?>
  <div class="og <?= $isRun ? 'run' : 'go' ?>">
    <div class="oh"><span class="code">Sifariş <?= axca_h($g0['kod']) ?></span><?= (int)($g0['prio'] ?? 0) === 1 ? '<span class="pill" style="background:#c0392b">🔥 TƏCİLİ</span>' : '' ?>
      <span class="pn"><?= axca_h($g0['pname']) ?></span><span class="sp2"><?= axca_h(implode(' · ', array_filter([$specs ? implode(', ', $specs) . ' sm' : '', $col ? implode(' / ', $col) : '']))) ?></span></div>
    <?php if ($note !== ''): ?><div class="dt" style="padding-top:8px"><i class="bi bi-chat-left-text"></i> <?= axca_h(mb_substr($note, 0, 220)) ?></div><?php endif; ?>
    <?php if ($inf['imgs']): ?><div class="ph"><span class="phl"><i class="bi bi-images"></i> Sifariş şəkilləri: <b><?= count($inf['imgs']) ?></b> ədəd</span><div class="phs"><?php foreach ($inf['imgs'] as $i => $im): $u = 'uploads/orders/' . rawurlencode($im); ?><a href="<?= axca_h($u) ?>" target="_blank" rel="noopener" title="Böyütmək üçün toxunun"><img src="<?= axca_h($u) ?>" alt="Şəkil <?= $i + 1 ?>" loading="lazy"></a><?php endforeach; ?></div></div><?php endif; ?>
    <?php foreach ($grp as $t): $run = $t['status'] === 'icrada'; $ps = st_paint_stage((string)$t['nov']); $scr2 = st_task_screen((string)$t['nov']);
      $nm = $run ? ie_norm($conn, (string)$t['nov'], (string)$t['ad']) : 0; $el = $run && $t['baslama'] ? max(0, time() - (int)strtotime((string)$t['baslama'])) : 0; $late = $nm > 0 && $el > $nm * 1.5; ?>
    <div class="tr"<?= $ps ? ' style="border-left:6px solid ' . axca_h($ps['color']) . '"' : '' ?>>
      <div class="nm"><?= axca_h($t['ad']) ?>
        <small><span class="pill" style="background:<?= $run ? '#1d4f9a' : '#7a3a10' ?>"><?= $run ? 'İcrada' : 'Sırası çatıb' ?></span>
          <?php if ($ps): ?><span class="pill" style="background:<?= axca_h($ps['color']) ?>"><i class="bi <?= axca_h($ps['icon']) ?>"></i> <?= (int)$ps['no'] ?>/<?= (int)$ps['total'] ?> · <?= axca_h($ps['label']) ?></span><?php endif; ?>
          <?php if ($run): ?> · <?= axca_h(o_dt((string)$t['baslama'])) ?> başladı<?= (int)$t['icraci'] > 0 ? ' · ' . axca_h($users[(int)$t['icraci']]['login'] ?? '') : '' ?>
          <?= $nm > 0 ? ' · <span style="color:var(--mut)">adətən ~' . axca_h(ie_dur($nm)) . '</span>' : '' ?><?php endif; ?>
          <?php foreach (tk_komek($t) as $kid): ?> <span class="pill" style="background:#0f766e">🤝 <?= axca_h($users[$kid]['login'] ?? ('#' . $kid)) ?> · köməkçi</span><?php endforeach; ?></small></div>
      <?php if ($run): ?><div class="bigt tkT <?= $late ? 'late' : '' ?>" data-t0="<?= (int)strtotime((string)$t['baslama']) ?>" data-nm="<?= (int)$nm ?>" title="İşə başlayandan keçən vaxt"><?= gmdate('H:i:s', min($el, 359999)) ?></div><?php endif; ?>
      <?php $inCheck = (bool)array_filter($revs[(int)$t['id']] ?? [], fn($x) => $x['status'] === 'yoxlama'); ?>
      <?php if ($inCheck): ?><span class="pill" style="background:#3a2a10;color:#fcd9a0;border:1px solid #7a5a1f;font-size:14px;padding:8px 16px">⬆ Əvvəl yuxarıdakı səhvi yoxlayın</span><?php else: ?>
      <form method="post" style="margin:0;display:flex;gap:8px;flex-wrap:wrap"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
        <?php if ($run && $scr2): ?><a class="big scr" href="<?= axca_h($scr2[0]) ?>?t=<?= (int)$t['id'] ?>&s=<?= $sid ?>&k=<?= axca_h(urlencode($key)) ?>"><i class="bi bi-clipboard2-data"></i> <?= axca_h($scr2[1]) ?></a>
          <button class="btn" name="do" value="finish" type="submit" onclick="return confirm('Ekransız bitirilsin?')"><?= axca_h($scr2[2]) ?></button>
        <?php elseif ($run): ?><button class="big fin" name="do" value="finish" type="submit"><i class="bi bi-check2-circle"></i> Bitir</button>
        <?php else: ?><button class="big start" name="do" value="start" type="submit"><i class="bi bi-play-fill"></i> Başla</button><?php endif; ?></form>
      <?php endif; ?>
    </div>

    <?php foreach (($probs[(int)$t['id']] ?? []) as $pr): ?><div class="pb"><b><?= axca_h(ie_state_text($pr)) ?></b> · <?= axca_h(ie_types()[$pr['novu']] ?? '') ?><?= trim((string)$pr['qeyd']) !== '' ? ' — ' . axca_h($pr['qeyd']) : '' ?></div><?php endforeach; ?>
    <details class="pf"><summary>⚠️ Problem bildir</summary><form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="problem"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
      <select name="novu" onchange="var s=this.form.geri_id;if(s&&this.value==='defekt'&&s.value==='0'&&s.options.length>1)s.selectedIndex=1"><?php foreach (ie_types() as $k => $l): ?><option value="<?= axca_h($k) ?>"><?= axca_h($l) ?></option><?php endforeach; ?></select>
      <?php if ($cand = ie_prev_candidates($conn, (int)$t['id'])): ?><select name="geri_id"><option value="0">Yalnız bildir (geri qaytarma)</option><?php foreach ($cand as $cd): ?><option value="<?= (int)$cd['id'] ?>">⏪ Geri qaytar: <?= axca_h($cd['ad']) ?><?= $cd['stn'] !== '' ? ' (' . axca_h($cd['stn']) . ')' : '' ?></option><?php endforeach; ?></select>
      <select name="cidd"><option value="1">Qüsur: yüngül</option><option value="2" selected>Qüsur: orta</option><option value="3">Qüsur: ağır (brak)</option></select><?php endif; ?>
      <textarea name="qeyd" rows="2" placeholder="Qısa izah"></textarea><input type="file" name="sekil[]" accept="image/*" capture="environment" multiple><button class="btn" style="background:#c0392b" type="submit">İdarəyə bildir</button></form></details>
    <?php endforeach; ?>
    <?php if ($inf['acc'] || $inf['istek'] !== '' || $inf['istifade'] !== ''): ?>
    <details class="dt"><summary>📋 Təfərrüatlar<?= $inf['acc'] ? ' · ' . count($inf['acc']) . ' aksesuar' : '' ?></summary>

      <?php if ($inf['acc']): ?><div><b>Aksesuar:</b> <?= axca_h(implode(', ', array_map(fn($a) => $a['ad'] . ($a['miq'] > 0 ? ' ×' . (int)$a['miq'] : ''), $inf['acc']))) ?></div><?php endif; ?>
      <?php if ($inf['istek'] !== ''): ?><div><b>Müştəri istəyi:</b> <?= axca_h($inf['istek']) ?></div><?php endif; ?>
      <?php if ($inf['istifade'] !== ''): ?><div><b>İstifadə olunacaq:</b> <?= axca_h($inf['istifade']) ?></div><?php endif; ?></details>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>

  <?php if ($nGroups): ?><div class="sec">Növbəti işlər (<?= count($next) ?>)</div>
  <div class="og"><?php foreach ($nGroups as $oid => $grp): $g0 = $grp[0]; ?>
    <div class="nx"><b>Sifariş <?= axca_h($g0['kod']) ?></b><?= (int)($g0['prio'] ?? 0) === 1 ? ' <span class="pill" style="background:#c0392b">🔥</span>' : '' ?><span style="color:var(--mut)"><?= axca_h($g0['pname']) ?></span>
      <span style="margin-left:auto;display:flex;gap:6px;flex-wrap:wrap"><?php foreach ($grp as $t): $ps = st_paint_stage((string)$t['nov']); ?><span class="pill" style="background:<?= $ps ? axca_h($ps['color']) : '#475569' ?>"><?= axca_h($t['ad']) ?><?= $ps ? ' · ' . (int)$ps['no'] . '/' . (int)$ps['total'] : '' ?></span><?php if (!empty($probs[(int)$t['id']])): ?><span class="pill" style="background:#b91c1c">⏪ geri qaytarılıb</span><?php endif; ?><?php endforeach; ?></span></div>
  <?php endforeach; ?></div>
  <div style="color:var(--mut);font-size:12px">Əvvəlki mərhələ bitəndən sonra aktiv olacaq.</div><?php endif; ?>
</div>
<script>
(function(){
  var c=document.getElementById('clk');
  var OFF=<?= time() ?>-Math.floor(Date.now()/1000);
  function p(n){return ('0'+n).slice(-2)}
  setInterval(function(){var d=new Date();c.textContent=new Intl.DateTimeFormat('az',{hour:'2-digit',minute:'2-digit',hour12:false,timeZone:'Asia/Baku'}).format(d);var n=Math.floor(d.getTime()/1000);
    document.querySelectorAll('.tkT').forEach(function(e){var s=Math.max(0,n+OFF-(+e.dataset.t0)),h=Math.floor(s/3600);e.textContent=p(h)+':'+p(Math.floor(s/60)%60)+':'+p(s%60);var nm=+e.dataset.nm;if(nm>0&&s>nm*1.5)e.classList.add('late')})},1000);
  // 20 saniyədən bir yenilə (PIN/problem yazılarkən və ya problem forması açıqkən yox)
  setInterval(function(){var a=document.activeElement;if(a&&(a.tagName==='INPUT'||a.tagName==='TEXTAREA')&&a.value)return;if(document.querySelector('details.pf[open]'))return;location.reload()},20000);
})();
</script>
</body></html>
