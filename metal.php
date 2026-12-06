<?php
/**
 * metal.php - metal istehsalı mərhələ ekranı: kəsim, ön cila, qaynaq, son cila, son yığım.
 * Hesabatdakı sətirlər (is_emri_detallar, köhnə sistemlə eyni) üzrə hər mərhələ ayrıca işarələnir:
 *   kəsim -> metal_kesim_status, ön cila -> metal_on_cilalama_status, qaynaq -> metal_qaynaq_status,
 *   son cila -> metal_son_cila_status, son yığım -> metal_son_yigim_status  (köhnə panellər eyni sütunları oxuyur).
 * Hamısı bitəndə tapşırıq avtomatik bitir və növbəti mərhələ açılır.
 * Giriş: monitor (metal.php?t=&s=&k=, usta PIN/avtomatik) və ya giriş etmiş istifadəçi (metal.php?t=).
 */
require_once __DIR__ . '/inc/auth_guard.php';
axca_guard_session();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/tasks_lib.php';
require_once __DIR__ . '/inc/status_lib.php';

$STAGES = [
    'metal_kesim'     => ['Metal kəsim',     'metal_kesim_status',        'tamamlandi_metal_kesim',        'Kəsildi',        'bi-scissors',   '#0f766e', 'Profili hesabatdakı uzunluqlarla kəsin. Matkap işarəli parçalarda deşikləri açın.'],
    'metal_on_cila'   => ['Metal ön cila',   'metal_on_cilalama_status',  'tamamlandi_metal_on_cilalama',  'Cilalandı',      'bi-stars',      '#64748b', 'Kəsilmiş parçaların kənarlarını və səthini qaynaqdan əvvəl cilalayın.'],
    'metal_qaynaq'    => ['Metal qaynaq',    'metal_qaynaq_status',       'tamamlandi_qaynaq',             'Qaynaq edildi',  'bi-fire',       '#c2410c', 'Parçaları sifarişin ölçüsünə görə qaynaq edin. 45° kəsilmiş parçalar künc birləşmədir.'],
    'metal_son_cila'  => ['Metal son cila',  'metal_son_cila_status',     'tamamlandi_metal_son_cila',     'Cilalandı',      'bi-stars',      '#0891b2', 'Qaynaq bitib: bu artıq kəsimlər yox, bütöv məhsuldur. Qaynaq yerlərini təmizləyib bütün məhsulu son cilalayın.'],
    'metal_son_yigim' => ['Metal son yığım', 'metal_son_yigim_status',    'tamamlandi_metal_son_yigim',    'Yığıldı',        'bi-tools',      '#7c3aed', 'Bu bütöv məhsuldur. Boyadan sonra metal məhsulu yığın; laminant / MDF hissələri varsa birləşdirin.'],
];
$tid = (int)($_GET['t'] ?? ($_POST['t'] ?? 0));
$sid = (int)($_GET['s'] ?? ($_POST['s'] ?? 0)); $key = (string)($_GET['k'] ?? ($_POST['k'] ?? ''));
function mt_die(string $m): void { http_response_code(403); echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><body style="font-family:system-ui;background:#0f172a;color:#fff;display:grid;place-items:center;height:100vh;text-align:center"><div><h2>' . htmlspecialchars($m) . '</h2></div></body>'; exit; }
tk_ensure($conn);
$task = d_one($conn, "SELECT t.*, s.sifaris_id AS kod, s.musteri_adi, s.aciqlama, s.metal_rengi, s.laminant_rengi, s.en, s.derinlik, s.hundurluk,
        COALESCE(NULLIF(s.custom_product_name,''), '') AS pname FROM sifaris_tapshiriq t JOIN sifarisler s ON s.id=t.sifaris_id WHERE t.id=$tid");
if (!$task) mt_die('Tapşırıq tapılmadı.');
$stg = $STAGES[(string)$task['nov']] ?? null;
if (!$stg) mt_die('Bu tapşırıq metal mərhələsi deyil.');
[$title, $COL, $DONEV, $btnTxt, $icon, $color, $hint] = $stg;
$oid = (int)$task['sifaris_id'];

$actor = 0; $back = 'tapshiriqlar.php'; $kiosk = false; $isStaff = false;
if ($key !== '') {
    $st = st_all($conn)[$sid] ?? null;
    if (!$st || !(int)$st['aktiv'] || !hash_equals((string)$st['token'], $key) || (int)$task['stansiya_id'] !== $sid) mt_die('Bu link etibarsızdır.');
    $kiosk = true; $back = 'stansiya.php?s=' . $sid . '&k=' . urlencode($key);
    $pin = !empty($_SESSION['st_pin'][$sid]) && time() - (int)$_SESSION['st_pin'][$sid]['t'] < 36000 ? (int)$_SESSION['st_pin'][$sid]['u'] : 0;
    $actor = $pin > 0 ? $pin : (int)st_current($conn, $sid)['uid'];
    if ($actor <= 0) mt_die('Masada usta yoxdur. Monitorda PIN ilə daxil olun.');
} else {
    axca_require_login();
    $actor = (int)$_SESSION['user_id'];
    $isStaff = in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true);
    if (!tk_can_act($conn, $task, $actor, $isStaff)) mt_die('Bu tapşırıq sizə aid deyil.');
}
$readonly = !in_array($task['status'], ['aktiv', 'icrada'], true);

/* ---- sütun mövcuddursa yoxla, yoxdursa yarat ---- */
$hasTbl = d_table($conn, 'is_emri_detallar') && d_col($conn, 'is_emri_detallar', 'profil');
if ($hasTbl && !d_col($conn, 'is_emri_detallar', $COL)) $conn->query("ALTER TABLE is_emri_detallar ADD COLUMN `$COL` VARCHAR(60) NULL");
$tarixCol = $hasTbl && d_col($conn, 'is_emri_detallar', 'tamamlama_tarixi');
$colQ = '`' . $COL . '`';

function mt_remaining(mysqli $c, int $oid, string $col, string $v): int {
    return (int)(d_one($c, "SELECT COUNT(*) AS n FROM is_emri_detallar WHERE sifaris_id=$oid AND (`$col` IS NULL OR `$col`<>'" . $c->real_escape_string($v) . "')")['n'] ?? 0);
}
function mt_finish(mysqli $c, array $task, int $actor): array {
    if ($task['status'] === 'gozleyir') return [false, 'Əvvəlki mərhələ hələ bitməyib.', ''];
    if ($task['status'] === 'aktiv') tk_action($c, (int)$task['id'], 'start', $actor, true);
    [$ok, $m] = tk_action($c, (int)$task['id'], 'finish', $actor, true);
    return [$ok, $m, ''];
}

/* ---- ajax əməliyyatlar ---- */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $out = function (array $a) { echo json_encode($a, JSON_UNESCAPED_UNICODE); exit; };
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $out(['ok' => false, 'msg' => 'Sessiya yenilənib, səhifəni yeniləyin.']);
    if ($readonly) $out(['ok' => false, 'msg' => 'Bu tapşırıq artıq bitib və ya hələ aktiv deyil.']);
    $do = (string)($_POST['do'] ?? ''); $id = (int)($_POST['id'] ?? 0); $dv = $conn->real_escape_string($DONEV);
    if (!$hasTbl) {
        if ($do === 'all') { [$ok, $m] = mt_finish($conn, $task, $actor); $out(['ok' => $ok, 'msg' => $m, 'all_done' => $ok, 'next' => $back]); }
        $out(['ok' => false, 'msg' => 'Hesabat sətirləri tapılmadı.']);
    }
    if ($do === 'done' || $do === 'undo') {
        $set = $do === 'done' ? "$colQ='$dv'" . ($tarixCol ? ', tamamlama_tarixi=NOW()' : '') : "$colQ=NULL";
        $conn->query("UPDATE is_emri_detallar SET $set WHERE id=$id AND sifaris_id=$oid LIMIT 1");
        if ($do === 'done' && $task['status'] === 'aktiv') tk_action($conn, $tid, 'start', $actor, true);
        $left = mt_remaining($conn, $oid, $COL, $DONEV);
        if ($do === 'done' && $left === 0) { [$ok, $m] = mt_finish($conn, $task, $actor); $out(['ok' => true, 'left' => 0, 'all_done' => $ok, 'msg' => $m, 'next' => $back]); }
        $out(['ok' => true, 'left' => $left, 'all_done' => false]);
    }
    if ($do === 'all') {
        $conn->query("UPDATE is_emri_detallar SET $colQ='$dv'" . ($tarixCol ? ', tamamlama_tarixi=NOW()' : '') . " WHERE sifaris_id=$oid");
        [$ok, $m] = mt_finish($conn, $task, $actor); $out(['ok' => $ok, 'left' => 0, 'all_done' => $ok, 'msg' => $m, 'next' => $back]);
    }
    $out(['ok' => false, 'msg' => 'Əməliyyat tanınmadı.']);
}

/* ---- məlumatlar ---- */
$rows = $hasTbl ? d_rows($conn, "SELECT d.id, d.profil, d.uzunluq, d.adet, d.matkap, d.$COL AS st FROM is_emri_detallar d WHERE d.sifaris_id=$oid ORDER BY d.id ASC") : [];
/* hesabatdan bucaq / detal adı (sətir sırası ilə, say uyğun gəlirsə) */
$extra = [];
if (d_table($conn, 'hesabatlar') && d_table($conn, 'hesabat_bolmeleri')) {
    $hj = d_one($conn, "SELECT h.data_json FROM hesabatlar h JOIN hesabat_bolmeleri b ON b.id=h.bolme_id WHERE h.sifaris_id=$oid AND (b.slug IN ('metal','metal_hesabat') OR LOWER(b.ad) LIKE '%metal%') ORDER BY h.id DESC LIMIT 1");
    $it = $hj ? json_decode((string)$hj['data_json'], true) : null;
    if (is_array($it) && count($it) === count($rows)) foreach ($rows as $i => $r) $extra[(int)$r['id']] = $it[$i];
}
$total = count($rows); $done = count(array_filter($rows, fn($r) => (string)$r['st'] === $DONEV));
$pieces = array_sum(array_map(fn($r) => (int)$r['adet'], $rows));
/* çubuq planı: hesabatdakı çubuq uzunluğu və mişar qalınlığı ilə (yoxdursa 6 m / 3 mm) */
$plan = []; $sumLen = 0.0; $sumBars = 0; $sumLeft = 0.0; $sumMk = 0; $bl = 6000; $kf = 3; $rowBar = [];
foreach ($extra as $e) { if (!empty($e['cubuq_mm'])) { $bl = (int)$e['cubuq_mm']; $kf = (int)($e['mishar_mm'] ?? 3); break; } }
$by = [];
foreach ($rows as $r) {
    $sumLen += (float)$r['uzunluq'] * (int)$r['adet'] / 100; if ((int)$r['matkap'] === 1) $sumMk += (int)$r['adet'];
    for ($i = 0; $i < (int)$r['adet'] && $i < 3000; $i++) $by[(string)$r['profil']][] = [(int)round((float)$r['uzunluq'] * 10), (int)$r['id']];
}
foreach ($by as $pf => $list) {
    usort($list, fn($a, $b) => $b[0] <=> $a[0]); $bins = []; $big = 0;
    foreach ($list as $pc) { $p = $pc[0]; if ($p > $bl) { $big++; continue; } $ok = false;
        foreach ($bins as $bi => &$b) if ($b['left'] >= $p + $kf) { $b['left'] -= $p + $kf; $b['p'][] = $p; $rowBar[$pc[1]][$bi + 1] = true; $ok = true; break; } unset($b);
        if (!$ok) { $bins[] = ['left' => $bl - $p - $kf, 'p' => [$p]]; $rowBar[$pc[1]][count($bins)] = true; } }
    $left = array_sum(array_map(fn($b) => max(0, $b['left']), $bins)) / 1000;
    $plan[$pf] = ['bins' => $bins, 'big' => $big, 'left' => $left, 'pcs' => count($list)];
    $sumBars += count($bins); $sumLeft += $left;
}
$ordPf = array_keys($plan);
$o = d_one($conn, "SELECT * FROM sifarisler WHERE id=$oid") ?: [];
$imgs = [];
if (d_table($conn, 'sifaris_sekiller')) foreach (d_rows($conn, "SELECT sekil FROM sifaris_sekiller WHERE sifaris_id=$oid ORDER BY id ASC LIMIT 40") as $r) if (!empty($r['sekil'])) $imgs[] = 'uploads/orders/' . rawurlencode($r['sekil']);
foreach (['eskiz', 'eskiz_sekil', 'dizayn_eskiz', 'plan_sekil'] as $c) if (!empty($o[$c]) && is_string($o[$c])) array_unshift($imgs, 'uploads/orders/' . rawurlencode($o[$c]));
$imgs = array_values(array_unique($imgs));
$specs = []; foreach (['en' => 'En', 'derinlik' => 'Dərinlik', 'hundurluk' => 'Hündürlük'] as $k => $l) if ((float)($task[$k] ?? 0) > 0) $specs[] = $l . ' ' . rtrim(rtrim(number_format((float)$task[$k], 1, '.', ''), '0'), '.');
$repNotes = [];
if (d_table($conn, 'hesabatlar') && d_table($conn, 'hesabat_bolmeleri')) foreach (d_rows($conn, "SELECT h.qeyd, b.ad FROM hesabatlar h JOIN hesabat_bolmeleri b ON b.id=h.bolme_id WHERE h.sifaris_id=$oid AND TRIM(COALESCE(h.qeyd,''))<>'' ORDER BY h.id") as $r) $repNotes[] = [(string)$r['ad'], (string)$r['qeyd']];
$whole = in_array((string)$task['nov'], ['metal_son_cila', 'metal_son_yigim'], true);
$needLook = in_array((string)$task['nov'], ['metal_qaynaq', 'metal_son_yigim', 'metal_son_cila'], true);
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
?><!DOCTYPE html>
<html lang="az"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= $h($title) ?></title>
<style>
*{box-sizing:border-box}body{margin:0;background:#eef2f7;color:#0f172a;font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;font-size:17px}
.top{display:flex;gap:12px;align-items:center;flex-wrap:wrap;padding:12px 18px;background:<?= $h($color) ?>;color:#fff}.top h1{margin:0;font-size:22px}.top a{color:#fff;opacity:.85;text-decoration:none}.top .sp{margin-left:auto;font-weight:800;font-size:20px}
.wrap{max-width:900px;margin:0 auto;padding:14px 14px 60px;display:grid;gap:12px}.card{background:#fff;border:1px solid #dbe3ee;border-radius:14px;padding:14px}
.pb{height:12px;border-radius:99px;background:#e2e8f0;overflow:hidden}.pb i{display:block;height:100%;background:<?= $h($color) ?>;transition:width .3s}
.piece{display:grid;grid-template-columns:auto 1fr auto;gap:12px;align-items:center}.piece.done{opacity:.55;background:#f0fdf4}.no{width:40px;height:40px;border-radius:50%;background:#0f172a;color:#fff;display:grid;place-items:center;font-weight:800}
.big{font-size:24px;font-weight:800}.tag{display:inline-block;border-radius:99px;padding:2px 10px;font-size:13px;font-weight:700;margin:2px 4px 0 0;background:#e0efff;color:#1757ac}.tag.m{background:#fee2e2;color:#991b1b}.tag.a{background:#fef3c7;color:#92400e}
.btn{display:inline-flex;align-items:center;gap:8px;border:0;border-radius:12px;padding:14px 20px;font:inherit;font-weight:800;cursor:pointer;color:#fff;background:<?= $h($color) ?>}.btn.o{background:#fff;color:#0f172a;border:1px solid #cbd5e1}.btn.sm{padding:8px 12px;font-size:14px}
.muted{color:#64748b}.toast{position:fixed;left:50%;bottom:24px;transform:translateX(-50%);background:#0f172a;color:#fff;padding:12px 20px;border-radius:12px;display:none;z-index:9}
</style></head><body>
<div class="top"><a href="<?= $h($back) ?>">← Geri</a><h1><?= $h($title) ?> · sifariş <?= $h($task['kod']) ?></h1><?php if (!$whole): ?><span class="sp"><span id="dn"><?= $done ?></span> / <span id="tt"><?= $total ?></span></span><?php endif; ?></div>
<div class="wrap">
  <div class="card"><b style="font-size:19px"><?= $h($task['pname'] !== '' ? $task['pname'] : 'Sifariş ' . $task['kod']) ?></b>
    <span class="muted"><?= $h($task['musteri_adi']) ?><?= trim((string)$task['metal_rengi']) !== '' ? ' · metal rəngi: ' . $h($task['metal_rengi']) : '' ?><?= trim((string)$task['laminant_rengi']) !== '' ? ' · laminant: ' . $h($task['laminant_rengi']) : '' ?></span>
    <div class="muted" style="margin-top:6px"><?= $h($hint) ?></div>
    <?php if ($stg === $STAGES['metal_kesim'] && $rows): ?>
    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px">
      <span class="tag a" style="font-size:15px"><?= $pieces ?> parça</span>
      <span class="tag" style="font-size:15px">cəmi <?= number_format($sumLen, 2, '.', '') ?> m metal</span>
      <span class="tag" style="font-size:15px"><?= $sumBars ?> çubuq × <?= rtrim(rtrim(number_format($bl / 1000, 2, '.', ''), '0'), '.') ?> m = <?= number_format($sumBars * $bl / 1000, 1, '.', '') ?> m götürülür</span>
      <span class="tag" style="font-size:15px">qalıq <?= number_format($sumLeft, 2, '.', '') ?> m</span>
      <?php if ($sumMk): ?><span class="tag m" style="font-size:15px"><?= $sumMk ?> parça matkap</span><?php endif; ?>
      <span class="tag" style="font-size:15px">mişar <?= $kf ?> mm</span>
    </div>
    <?php endif; ?>
    <?php if (trim((string)$task['aciqlama']) !== ''): ?><details style="margin-top:8px"><summary class="muted" style="cursor:pointer">Sifariş qeydi</summary><div style="white-space:pre-wrap;margin-top:6px"><?= $h(trim((string)$task['aciqlama'])) ?></div></details><?php endif; ?>
    <div class="pb" style="margin-top:10px;<?= $whole ? 'display:none' : '' ?>"><i id="pbar" style="width:<?= $total ? round($done / $total * 100) : 0 ?>%"></i></div></div>
<?php if ($stg === $STAGES['metal_kesim'] && $plan): ?>
  <div class="card"><b style="font-size:18px">Çubuq planı</b> <span class="muted">(<?= rtrim(rtrim(number_format($bl / 1000, 2, '.', ''), '0'), '.') ?> m çubuq, mişar <?= $kf ?> mm)</span>
  <?php $cl = ['#93c5fd', '#86efac', '#fde68a', '#fca5a5', '#c4b5fd']; foreach ($plan as $pf => $pl): ?>
    <div style="margin-top:12px"><b><?= $h($pf) ?></b> · <?= count($pl['bins']) ?> çubuq · <?= $pl['pcs'] ?> parça · qalıq <?= number_format($pl['left'], 2, '.', '') ?> m<?php if ($pl['big']): ?> <span style="color:#b91c1c">(<?= $pl['big'] ?> parça çubuqdan uzundur)</span><?php endif; ?></div>
    <?php foreach (array_slice($pl['bins'], 0, 40) as $bi => $b): ?>
      <div style="display:flex;gap:8px;align-items:center;margin-top:4px"><span class="muted" style="width:34px;font-size:13px">#<?= $bi + 1 ?></span>
        <div style="flex:1;display:flex;height:22px;border-radius:6px;background:#e2e8f0;overflow:hidden"><?php foreach ($b['p'] as $k => $pv): ?><i title="<?= $pv ?> mm" style="width:<?= ($pv + $kf) / $bl * 100 ?>%;background:<?= $cl[$k % 5] ?>;border-right:2px solid #fff;font:700 11px/22px system-ui;text-align:center;overflow:hidden;font-style:normal;white-space:nowrap"><?= round($pv / 10, 1) ?></i><?php endforeach; ?></div>
        <span class="muted" style="width:105px;font-size:13px;text-align:right;white-space:nowrap">qalıq <?= number_format(max(0, $b['left']) / 1000, 2, '.', '') ?> m</span></div>
    <?php endforeach; if (count($pl['bins']) > 40): ?><div class="muted">… və daha <?= count($pl['bins']) - 40 ?> çubuq</div><?php endif; ?>
  <?php endforeach; ?></div>
<?php endif; ?>
<?php ob_start(); ?>
<?php if ($imgs): ?>
  <div class="card"><b style="font-size:18px">🖼️ Sifariş şəkli / eskiz</b> <span class="muted">(böyütmək üçün toxunun)</span>
    <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:10px"><?php foreach ($imgs as $u): ?><img src="<?= $h($u) ?>" alt="" data-big="<?= $h($u) ?>" style="<?= $needLook ? 'width:280px;height:280px' : 'width:150px;height:150px' ?>;object-fit:cover;border-radius:12px;border:2px solid #e2e8f0;cursor:zoom-in;background:#f8fafc"><?php endforeach; ?></div></div>
<?php endif; ?>
<?php if ($specs || $repNotes): ?>
  <div class="card"><?php if ($specs): ?><b>Sifarişin ölçüləri:</b> <?= $h(implode(' · ', $specs)) ?> <span class="muted">(mm / sm — sifarişdə yazıldığı kimi)</span><?php endif; ?>
    <?php foreach ($repNotes as $n): ?><div style="margin-top:8px;background:#fffbeb;border:1px solid #fde68a;border-radius:10px;padding:8px 12px"><small class="muted" style="display:block"><?= $h($n[0]) ?> hesabatının qeydi</small><?= nl2br($h($n[1])) ?></div><?php endforeach; ?></div>
<?php endif; ?>
<?php $infoCards = ob_get_clean(); ?>
<?php if ($needLook && !$whole) echo $infoCards; ?>
<?php if (!$rows && !$whole): ?>
  <div class="card">Bu sifariş üçün metal hesabatı sətirləri tapılmadı. <?php if (!$readonly): ?>Əgər mərhələ hesabatsız bitirilməlidirsə, aşağıdakı düyməni basın.<?php endif; ?></div>
<?php endif; ?>
<?php if ($whole): ?>
  <div class="card" style="text-align:center;padding:22px">
    <div class="muted">Bütöv məhsul</div>
    <div class="big" style="font-size:30px;margin:6px 0"><?= $h($task['pname'] !== '' ? $task['pname'] : 'Metal məhsul · sifariş ' . $task['kod']) ?></div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;justify-content:center"><?php foreach ($specs as $sp): ?><span class="tag" style="font-size:16px"><?= $h($sp) ?></span><?php endforeach; ?><?php if (trim((string)$task['metal_rengi']) !== ''): ?><span class="tag a" style="font-size:16px">Metal rəngi: <?= $h($task['metal_rengi']) ?></span><?php endif; ?><?php if ($pieces): ?><span class="tag" style="font-size:16px">qaynaqlı <?= $pieces ?> parçadan</span><?php endif; ?></div>
    <?php if (!$readonly): ?><div style="margin-top:18px"><button class="btn" id="all" style="font-size:20px;padding:18px 28px">✔ <?= (string)$task['nov'] === 'metal_son_yigim' ? 'Məhsul yığıldı' : 'Məhsul son cilalandı' ?></button></div><?php elseif ((string)$task['status'] === 'bitdi'): ?><div style="margin-top:14px"><span class="tag">✔ Mərhələ tamamlanıb</span></div><?php endif; ?>
  </div>
<?php endif; ?>
<?php if ($whole) echo $infoCards; ?>
<?php foreach ($whole ? [] : $rows as $i => $r): $ex = $extra[(int)$r['id']] ?? []; $isDone = (string)$r['st'] === $DONEV; ?>
  <div class="card piece<?= $isDone ? ' done' : '' ?>" data-id="<?= (int)$r['id'] ?>">
    <div class="no"><?= $i + 1 ?></div>
    <div><div class="big"><?= $h($r['profil']) ?> · <?= $h($r['uzunluq']) ?> sm <span class="muted" style="font-size:19px">× <?= (int)$r['adet'] ?></span></div>
      <div><?php if (!empty($ex['qeyd'])): ?><b><?= $h($ex['qeyd']) ?></b> <?php endif; ?><?php if ((int)($ex['bucaq'] ?? 90) === 45): ?><span class="tag a">45° kəsim</span><?php endif; ?><span class="tag"><?= number_format((float)$r['uzunluq'] * (int)$r['adet'] / 100, 2, '.', '') ?> m cəmi</span><?php if ($stg === $STAGES['metal_kesim'] && !empty($rowBar[(int)$r['id']])): ?><span class="tag a">çubuq #<?= $h(implode(', #', array_keys($rowBar[(int)$r['id']]))) ?></span><?php endif; ?><?php if ((int)$r['matkap'] === 1): ?><span class="tag m">Matkap deşik</span><?php endif; ?></div></div>
    <div><?php if ($readonly): ?><?= $isDone ? '<span class="tag">✔ ' . $h($btnTxt) . '</span>' : '' ?><?php elseif ($isDone): ?><button class="btn o sm" data-undo="<?= (int)$r['id'] ?>">Geri al</button><?php else: ?><button class="btn" data-done="<?= (int)$r['id'] ?>">✔ <?= $h($btnTxt) ?></button><?php endif; ?></div>
  </div>
<?php endforeach; ?>
<?php if (!$needLook) echo $infoCards; ?>
<?php if (!$readonly && !$whole): ?><div style="display:flex;gap:10px;flex-wrap:wrap"><button class="btn o" id="all"><?= $rows ? 'Hamısı hazırdır, mərhələni bitir' : 'Mərhələni bitir' ?></button></div><?php endif; ?>
</div>
<div id="lb" style="position:fixed;inset:0;background:rgba(0,0,0,.88);display:none;place-items:center;z-index:50;cursor:zoom-out"><img src="" alt="" style="max-width:96vw;max-height:94vh;border-radius:10px"></div>
<div class="toast" id="toast"></div>
<script>
(function(){
var CSRF=<?= json_encode(axca_csrf()) ?>,T=<?= $tid ?>,S=<?= $sid ?>,K=<?= json_encode($key) ?>,BACK=<?= json_encode($back) ?>;
function toast(m,ms){var t=document.getElementById('toast');t.textContent=m;t.style.display='block';setTimeout(function(){t.style.display='none'},ms||2200);}
function post(d,cb){var fd=new FormData();fd.append('csrf',CSRF);fd.append('t',T);fd.append('s',S);fd.append('k',K);for(var k in d)fd.append(k,d[k]);
  fetch(location.pathname,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json()}).then(cb).catch(function(){toast('Bağlantı xətası, yenidən cəhd edin',3000)});}
function upd(){if(!document.getElementById('dn'))return;var tt=document.querySelectorAll('.piece').length,dn=document.querySelectorAll('.piece.done').length;document.getElementById('dn').textContent=dn;document.getElementById('pbar').style.width=(tt?Math.round(dn/tt*100):0)+'%';}
document.addEventListener('click',function(e){
  var im=e.target.closest('[data-big]');if(im){var lb=document.getElementById('lb');lb.firstElementChild.src=im.dataset.big;lb.style.display='grid';return;}
  if(e.target.closest('#lb')){document.getElementById('lb').style.display='none';return;}
  var b=e.target.closest('button');if(!b)return;
  if(b.dataset.done||b.dataset.undo){var id=b.dataset.done||b.dataset.undo,act=b.dataset.done?'done':'undo';
    post({do:act,id:id},function(r){if(!r.ok){toast(r.msg||'Xəta',3500);return;}var p=document.querySelector('.piece[data-id="'+id+'"]');
      if(act==='done'){p.classList.add('done');p.lastElementChild.innerHTML='<button class="btn o sm" data-undo="'+id+'">Geri al</button>';}else{p.classList.remove('done');p.lastElementChild.innerHTML='<button class="btn" data-done="'+id+'">✔ <?= $h($btnTxt) ?></button>';}
      upd();if(r.all_done){toast('✅ <?= $h($title) ?> tamamlandı! Növbəti addım açıldı.',2500);setTimeout(function(){location.href=r.next||BACK},1800);}});}
  if(b.id==='all'){if(!confirm(<?= $whole ? "'Mərhələ bitdi?'" : "'Bütün qalan sətirlər hazır sayılsın və mərhələ bitirilsin?'" ?>))return;
    post({do:'all'},function(r){if(!r.ok){toast(r.msg||'Xəta',3500);return;}toast('✅ Mərhələ tamamlandı!',2500);setTimeout(function(){location.href=r.next||BACK},1500);});}
});
})();
</script></body></html>
