<?php
/**
 * yigim.php - yığım ustasının təlimat ekranı.
 * Usta bir səhifədə hər şeyi görür: sifariş qeydləri, eskiz/şəkillər, aksesuarlar və kəsilmiş detallar
 * (adı, ölçüsü, sayı, materialı, band tərəfləri). Detalları qeyd kimi "yığıldı" işarələyə bilər.
 * Sonda "Yığım tamamlandı" ilə tapşırıq bitir.
 *
 * Giriş: yigim.php?t=<tapşırıq>&s=<masa>&k=<token> (monitor) və ya sistemə daxil olmuş istifadəçi: yigim.php?t=<tapşırıq>
 */
require_once __DIR__ . '/inc/auth_guard.php';
axca_guard_session();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/tasks_lib.php';
require_once __DIR__ . '/inc/status_lib.php';
require_once __DIR__ . '/inc/skaf_lib.php';


$tid = (int)($_GET['t'] ?? ($_POST['t'] ?? 0));
$sid = (int)($_GET['s'] ?? ($_POST['s'] ?? 0)); $key = (string)($_GET['k'] ?? ($_POST['k'] ?? ''));
function yg_die(string $m, bool $json = false): void {
    http_response_code(403);
    if ($json) { header('Content-Type: application/json; charset=utf-8'); echo json_encode(['ok' => false, 'msg' => $m], JSON_UNESCAPED_UNICODE); exit; }
    echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><body style="font-family:system-ui;background:#0f172a;color:#e2e8f0;display:grid;place-items:center;height:100vh;margin:0"><div style="text-align:center;max-width:520px;padding:20px"><h2>' . axca_h($m) . '</h2></div>'; exit;
}
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

tk_ensure($conn);
$task = d_one($conn, "SELECT t.*, s.sifaris_id AS kod, s.musteri_adi, s.aciqlama, s.en, s.derinlik, s.hundurluk,
        COALESCE(NULLIF(s.custom_product_name,''), '') AS pname FROM sifaris_tapshiriq t JOIN sifarisler s ON s.id=t.sifaris_id WHERE t.id=$tid");
if (!$task) yg_die('Tapşırıq tapılmadı.', $isPost);
if (!str_ends_with((string)$task['nov'], '_yigim')) yg_die('Bu tapşırıq üçün yığım ekranı yoxdur.', $isPost);
$prefix = substr((string)$task['nov'], 0, -6);

$actor = 0; $back = 'tapshiriqlar.php'; $kiosk = false;
if ($key !== '') {
    $st = st_all($conn)[$sid] ?? null;
    if (!$st || !(int)$st['aktiv'] || !hash_equals((string)$st['token'], $key) || (int)$task['stansiya_id'] !== $sid) yg_die('Bu link etibarsızdır.', $isPost);
    $kiosk = true; $back = 'stansiya.php?s=' . $sid . '&k=' . urlencode($key);
    $pin = !empty($_SESSION['st_pin'][$sid]) && time() - (int)$_SESSION['st_pin'][$sid]['t'] < 36000 ? (int)$_SESSION['st_pin'][$sid]['u'] : 0;
    $actor = st_task_actor($conn, $task, $sid, $pin);
    if ($actor <= 0) yg_die('Masada usta yoxdur. Monitorda PIN ilə daxil olun.', $isPost);
} else {
    axca_require_login($isPost ? 'json' : 'redirect');
    $actor = (int)$_SESSION['user_id'];
    $isStaff = in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true);
    if (!tk_can_act($conn, $task, $actor, $isStaff)) yg_die('Bu tapşırıq sizə aid deyil.', $isPost);
}
$oid = (int)$task['sifaris_id'];
// yığım təlimatının səhifəsi (şəkil): giriş yoxlaması yuxarıda keçib, yalnız bu sifarişin səhifəsi verilir
if (!$isPost && isset($_GET['img'])) sk_page_out($conn, $oid, (int)$_GET['img']);

/**
 * Yığım bitdi -> sifariş statusu:
 *  laminant yığım -> laminant_catdirilmaya_hazir | MDF ön yığım -> mdf_on_cila | MDF son yığım -> mdf_catdirilmaya_hazir
 */
function yg_old_status(mysqli $c, int $oid, string $prefix): void {
    if ($prefix === 'laminant') $slug = 'laminant_catdirilmaya_hazir';
    elseif ($prefix === 'mdf_son') $slug = 'mdf_catdirilmaya_hazir';
    elseif ($prefix === 'mdf_on' || $prefix === 'mdf') $slug = 'mdf_on_cila';
    else return;
    ss_set($c, $oid, $slug);
    $set = [];
    if (d_col($c, 'sifarisler', 'yigim_bitme')) $set[] = 'yigim_bitme=NOW()';
    if ($slug !== 'mdf_on_cila' && d_col($c, 'sifarisler', 'catdirilma_status')) $set[] = "catdirilma_status='hazir'";
    if ($set) $c->query('UPDATE sifarisler SET ' . implode(', ', $set) . " WHERE id=$oid");
}

if ($isPost) {
    header('Content-Type: application/json; charset=utf-8');
    $out = ['ok' => false, 'msg' => ''];
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $out['msg'] = 'Sessiya yenilənib, səhifəni yeniləyin.';
    elseif (!in_array($task['status'], ['aktiv', 'icrada'], true)) $out['msg'] = 'Tapşırıq artıq bitib və ya hələ aktiv deyil.';
    else {
        if ($task['status'] === 'aktiv') tk_action($conn, $tid, 'start', $actor, true);
        yg_old_status($conn, $oid, $prefix);
        [$ok2, $m2] = tk_action($conn, $tid, 'finish', $actor, true);
        $_SESSION[$kiosk ? 'st_flash' : 'tk_flash'] = [$ok2, 'Yığım tamamlandı. ' . ($ok2 ? 'Tapşırıq bitdi, növbəti addım açıldı.' : $m2)];
        $out = ['ok' => $ok2, 'msg' => $m2, 'next' => $back];
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE); exit;
}

/* ---------- məlumatlar ---------- */
$o = d_one($conn, "SELECT * FROM sifarisler WHERE id=$oid") ?: [];
$colors = [];
foreach (['laminant_rengi' => 'Laminant', 'mdf_rengi' => 'MDF', 'metal_rengi' => 'Metal'] as $c => $lb) if (trim((string)($o[$c] ?? '')) !== '') $colors[] = $lb . ': ' . trim((string)$o[$c]);

/* kəsilmiş detallar (laminant + MDF), hesabatdan dəqiq band tərəfləri ilə */
$parts = []; $hcache = [];
foreach (['laminant' => 'laminant_novu', 'mdf' => 'mdf_novu'] as $ty => $mc) {
    $TB = $ty . '_kesim_baslik'; $TD = $ty . '_kesim_detallar';
    if (!d_table($conn, $TB) || !d_table($conn, $TD)) continue;
    $idx = [];
    foreach (d_rows($conn, "SELECT d.id, d.baslik_id, b.hesabat_id, d.$mc AS material, d.en_mm, d.uzun_mm, d.miqdar, d.kenar_band, d.qeyd FROM $TD d JOIN $TB b ON b.id=d.baslik_id WHERE b.sifaris_id=$oid ORDER BY d.baslik_id ASC, d.id ASC") as $r) {
        $bk = (int)$r['baslik_id']; $i = $idx[$bk] = ($idx[$bk] ?? -1) + 1;
        $v = (int)$r['kenar_band']; $sides = null; $hid = (int)$r['hesabat_id'];
        if ($hid > 0 && d_table($conn, 'hesabatlar')) {
            if (!isset($hcache[$hid])) $hcache[$hid] = json_decode((string)(d_one($conn, "SELECT data_json FROM hesabatlar WHERE id=$hid")['data_json'] ?? '[]'), true) ?: [];
            $b = $hcache[$hid][$i]['band'] ?? null;
            if (is_array($b)) $sides = ['q1' => !empty($b['q1']), 'q2' => !empty($b['q2']), 'u1' => !empty($b['u1']), 'u2' => !empty($b['u2'])];
        }
        if (!$sides) {
            if ($v >= 100) { $c = $v - 100; $q = intdiv($c, 10); $u = $c % 10; } elseif ($v >= 10) { $q = intdiv($v, 10); $u = $v % 10; } else { $q = 0; $u = 0; }
            $sides = ['q1' => $q >= 1, 'q2' => $q >= 2, 'u1' => $u >= 1, 'u2' => $u >= 2];
        }
        $parts[] = ['id' => $ty . $r['id'], 'tip' => $ty === 'mdf' ? 'MDF' : 'LAM', 'name' => trim((string)$r['qeyd']), 'mat' => (string)$r['material'], 'en' => (int)$r['en_mm'], 'uz' => (int)$r['uzun_mm'], 'mq' => max(1, (int)$r['miqdar']), 's' => $sides, 'legacy' => $v === 1];
    }
}
foreach ($parts as $i => &$p) $p['n'] = $i + 1; unset($p);

/* hesabatların ümumi qeydləri */
$repNotes = [];
if (d_table($conn, 'hesabatlar') && d_table($conn, 'hesabat_bolmeleri')) foreach (d_rows($conn, "SELECT h.qeyd, b.ad, h.user_id FROM hesabatlar h JOIN hesabat_bolmeleri b ON b.id=h.bolme_id WHERE h.sifaris_id=$oid AND TRIM(COALESCE(h.qeyd,''))<>'' ORDER BY h.id ASC") as $r) $repNotes[] = ['ad' => (string)$r['ad'], 'q' => trim((string)$r['qeyd'])];

/* şəkillər və eskizlər */
$imgs = [];
if (d_table($conn, 'sifaris_sekiller')) foreach (d_rows($conn, "SELECT sekil FROM sifaris_sekiller WHERE sifaris_id=$oid ORDER BY id ASC LIMIT 40") as $r) if (!empty($r['sekil'])) $imgs[] = 'uploads/orders/' . rawurlencode($r['sekil']);
foreach (['eskiz', 'eskiz_sekil', 'dizayn_eskiz', 'plan_sekil'] as $c) if (!empty($o[$c]) && is_string($o[$c])) array_unshift($imgs, 'uploads/orders/' . rawurlencode($o[$c]));
$imgs = array_values(array_unique($imgs));

/* aksesuarlar */
$acc = [];
if (d_table($conn, 'sifaris_aksesuar')) {
    $join = d_table($conn, 'materiallar') ? 'LEFT JOIN materiallar m ON m.id=a.material_id' : '';
    $nm = d_table($conn, 'materiallar') ? "COALESCE(NULLIF(a.custom_ad,''), m.ad)" : 'a.custom_ad';
    foreach (d_rows($conn, "SELECT $nm AS ad, a.miqdar, a.qeyd" . (d_col($conn, 'sifaris_aksesuar', 'custom_sekil') ? ', a.custom_sekil' : ", '' AS custom_sekil") . " FROM sifaris_aksesuar a $join WHERE a.sifaris_id=$oid") as $r) if (trim((string)$r['ad']) !== '') $acc[] = ['ad' => (string)$r['ad'], 'mq' => (int)$r['miqdar'], 'q' => trim((string)$r['qeyd']), 'img' => trim((string)$r['custom_sekil']) !== '' ? 'uploads/orders/' . rawurlencode((string)$r['custom_sekil']) : ''];
}
$specs = []; foreach (['en' => 'En', 'derinlik' => 'Dər.', 'hundurluk' => 'Hünd.'] as $k => $l) if ((float)($task[$k] ?? 0) > 0) $specs[] = $l . ' ' . rtrim(rtrim(number_format((float)$task[$k], 1, '.', ''), '0'), '.');
$mats = array_values(array_unique(array_filter(array_map(fn($p) => trim($p['mat']), $parts))));
$readonly = !in_array($task['status'], ['aktiv', 'icrada'], true);
$pages = sk_pages($conn, $oid);
$imgBase = 'yigim.php?t=' . $tid . ($key !== '' ? '&s=' . $sid . '&k=' . rawurlencode($key) : '') . '&img=';
$title = trim((string)$task['ad']);
?><!DOCTYPE html>
<html lang="az"><head><meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= axca_h($title) ?> · <?= axca_h($task['kod']) ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
<style>
*{box-sizing:border-box}
body{margin:0;background:#eef2f7;color:#0f172a;font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;font-size:17px}
.top{position:sticky;top:0;z-index:5;background:#0f172a;color:#fff;padding:12px 18px}
.top .l1{display:flex;gap:12px;align-items:center;flex-wrap:wrap}.top h1{margin:0;font-size:21px}.top a{color:#cbd5e1;text-decoration:none}
.bar{height:12px;background:#334155;border-radius:99px;overflow:hidden;margin-top:10px}.bar>div{height:100%;background:#22c55e;transition:width .3s}
.top .cnt{margin-left:auto;font-size:18px;color:#cbd5e1}.top .cnt b{color:#fff;font-size:24px}
.wrap{max-width:1300px;margin:0 auto;padding:16px 16px 100px;display:grid;gap:14px}
.card{background:#fff;border:1px solid #dbe3ee;border-radius:14px;padding:16px}
.card h2{margin:0 0 12px;font-size:18px}
.muted{color:#64748b}
.note{background:#fffbeb;border:2px solid #fcd34d;border-radius:12px;padding:14px;margin-bottom:10px;font-size:19px;line-height:1.5;white-space:pre-wrap}
.note small{display:block;color:#92400e;font-weight:700;margin-bottom:4px;font-size:13px;text-transform:uppercase;letter-spacing:.4px}
.imgs{display:flex;gap:10px;flex-wrap:wrap}.imgs img{width:200px;height:200px;object-fit:cover;border-radius:12px;border:2px solid #e2e8f0;cursor:zoom-in;background:#f8fafc}
.acc{display:flex;gap:12px;flex-wrap:wrap}.acc>div{border:2px solid #e2e8f0;border-radius:12px;padding:10px 14px;display:flex;gap:10px;align-items:center;background:#fff}
.acc img{width:56px;height:56px;object-fit:cover;border-radius:8px;cursor:zoom-in}.acc b{font-size:18px}.acc .q{display:inline-block;background:#0f172a;color:#fff;border-radius:8px;padding:1px 10px;font-weight:800;margin-left:6px}
.part{display:grid;grid-template-columns:44px 1fr auto;gap:14px;align-items:center;padding:12px;border:2px solid #e2e8f0;border-radius:12px;margin-bottom:8px;background:#fff;cursor:pointer}
.part.on{background:#ecfdf3;border-color:#86efac}.part.on .nm,.part.on .size{opacity:.55}
.part .no{width:40px;height:40px;border-radius:50%;background:#e0efff;color:#1757ac;display:grid;place-items:center;font-weight:800}
.part.on .no{background:#bbf7d0;color:#166534}
.nm{font-size:24px;font-weight:900;line-height:1.2}.nm.empty{color:#94a3b8;font-weight:700;font-size:17px}
.size{font-size:22px;font-weight:800;margin-top:2px}.size small{font-size:14px;color:#64748b;font-weight:700}
.qty{display:inline-block;background:#0f172a;color:#fff;border-radius:10px;padding:1px 12px;font-size:20px;font-weight:800;margin-left:8px}
.tag{display:inline-block;border-radius:999px;padding:3px 11px;font-size:14px;font-weight:700;margin:5px 6px 0 0}
.t-b{background:#dbeafe;color:#1e40af}.t-m{background:#fef3c7;color:#92400e}.t-n{background:#f1f5f9;color:#64748b}
.chk{width:46px;height:46px;border-radius:12px;border:3px solid #cbd5e1;display:grid;place-items:center;font-size:28px;color:#fff;background:#fff}.part.on .chk{background:#16a34a;border-color:#16a34a}
.chips{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:10px}.chip{border:2px solid #cbd5e1;background:#f8fafc;border-radius:999px;padding:6px 14px;font-weight:700;cursor:pointer;font-size:15px}.chip.on{background:#0f172a;color:#fff;border-color:#0f172a}
.fin{position:fixed;left:0;right:0;bottom:0;background:#fff;border-top:1px solid #dbe3ee;padding:12px 18px;display:flex;gap:14px;align-items:center;z-index:6}
.btn{border:0;border-radius:12px;padding:16px 28px;font:inherit;font-weight:800;cursor:pointer;background:#16a34a;color:#fff;font-size:22px}.btn.o{background:#e2e8f0;color:#334155;font-size:15px;padding:10px 14px}
.warn{background:#fff4e5;color:#7a4b00;border:1px solid #f2c27a;padding:12px;border-radius:10px}
#lb{position:fixed;inset:0;background:rgba(0,0,0,.88);display:none;place-items:center;z-index:50;cursor:zoom-out}#lb img{max-width:96vw;max-height:94vh;border-radius:10px}
#toast{position:fixed;left:50%;bottom:90px;transform:translateX(-50%);background:#0f172a;color:#fff;padding:12px 22px;border-radius:12px;display:none;z-index:60;font-weight:700}
.grid2{display:grid;grid-template-columns:1fr 1fr;gap:14px}@media(max-width:900px){.grid2{grid-template-columns:1fr}}
/* yığım təlimatı: səhifə-səhifə */
.asm{display:flex;gap:16px;align-items:center;flex-wrap:wrap}
.asm img{width:120px;height:170px;object-fit:cover;object-position:top;border-radius:8px;border:2px solid #e2e8f0;background:#fff;cursor:pointer}
.btn.b{background:#2563eb}
#pv{position:fixed;inset:0;background:#111827;z-index:70;display:none;flex-direction:column;user-select:none;-webkit-user-select:none}
#pv.on{display:flex}
#pv .st{flex:1;position:relative;overflow:hidden;touch-action:none;cursor:pointer}
#pv .st img{position:absolute;left:50%;top:50%;max-width:100%;max-height:100%;transform:translate(-50%,-50%);background:#fff;transition:opacity .12s;-webkit-user-drag:none}
#pv .st.zm{cursor:grab}#pv .st.zm img{max-width:none;max-height:none;transition:none}
#pv .nv{position:absolute;top:0;bottom:0;width:18%;display:flex;align-items:center;font-size:64px;color:rgba(255,255,255,.55);pointer-events:none}
#pv .nv.l{left:0;justify-content:flex-start;padding-left:10px}#pv .nv.r{right:0;justify-content:flex-end;padding-right:10px}
#pv .bt{display:flex;gap:10px;align-items:center;padding:10px 14px;background:#0f172a;color:#fff}
#pv .bt button{border:0;border-radius:12px;padding:14px 22px;font:inherit;font-weight:800;font-size:20px;cursor:pointer;background:#334155;color:#fff;min-width:64px}
#pv .bt button.g{background:#16a34a}#pv .bt button:disabled{opacity:.35;cursor:default}
#pv .bt .pn{font-size:22px;font-weight:800;margin:0 auto;white-space:nowrap}#pv .bt .pn small{font-size:14px;color:#94a3b8;font-weight:600;display:block;text-align:center}
#pv .bar2{height:6px;background:#334155}#pv .bar2>div{height:100%;background:#22c55e;transition:width .2s}
@media(max-width:600px){#pv .bt button{padding:12px 14px;font-size:17px;min-width:48px}#pv .bt .lbl{display:none}}
</style></head><body>
<div class="top">
  <div class="l1"><a href="<?= axca_h($back) ?>"><i class="bi bi-arrow-left"></i> Geri</a>
    <h1>🔩 <?= axca_h($title) ?> · sifariş <?= axca_h($task['kod']) ?></h1>
    <?php if ($parts): ?><span class="cnt"><b id="dn">0</b> / <span id="tt"><?= count($parts) ?></span> detal yığıldı</span><?php endif; ?></div>
  <?php if ($parts): ?><div class="bar"><div id="pb" style="width:0%"></div></div><?php endif; ?>
</div>
<div class="wrap">
  <div class="card">
    <b style="font-size:21px"><?= axca_h($task['pname'] !== '' ? $task['pname'] : 'Sifariş ' . $task['kod']) ?></b>
    <span class="muted" style="font-size:18px"><?= $specs ? ' · ' . axca_h(implode(', ', $specs)) . ' sm' : '' ?></span>
    <?php if ($colors): ?><div><?php foreach ($colors as $c): ?><span class="tag t-m"><?= axca_h($c) ?></span><?php endforeach; ?></div><?php endif; ?>
  </div>

<?php if ($pages): ?>
  <div class="card" id="asmCard"><h2>📖 Yığım təlimatı <span class="muted" style="font-weight:400;font-size:14px">(<?= count($pages) ?> səhifə · Şkaf Cızımdan)</span></h2>
    <div class="asm"><img src="<?= axca_h($imgBase . (int)$pages[0]['id']) ?>" alt="1-ci səhifə" id="asmThumb">
      <div><button class="btn b" type="button" id="pvOpen"><i class="bi bi-book"></i> Səhifə-səhifə bax</button>
      <div class="muted" style="margin-top:8px;font-size:15px">Növbəti səhifə: ekranın sağına toxunun, sağa ox, boşluq və ya pultun «irəli» düyməsi. Geri: sola toxunun, sola ox və ya pultun «geri» düyməsi. İki toxunuş — böyüt.</div></div></div>
  </div>
<?php endif; ?>
<?php $hasNotes = trim((string)$task['aciqlama']) !== '' || $repNotes; if ($hasNotes): ?>
  <div class="card"><h2>📝 Qeydlər və izahlar</h2>
    <?php if (trim((string)$task['aciqlama']) !== ''): ?><div class="note"><small>Sifariş qeydi</small><?= axca_h(trim((string)$task['aciqlama'])) ?></div><?php endif; ?>
    <?php foreach ($repNotes as $n): ?><div class="note"><small><?= axca_h($n['ad']) ?> hesabatının qeydi</small><?= axca_h($n['q']) ?></div><?php endforeach; ?>
  </div>
<?php endif; ?>

<?php if ($imgs): ?>
  <div class="card"><h2>🖼️ Eskiz və şəkillər <span class="muted" style="font-weight:400;font-size:14px">(böyütmək üçün toxunun)</span></h2><div class="imgs"><?php foreach ($imgs as $u): ?><img src="<?= axca_h($u) ?>" alt="" data-big="<?= axca_h($u) ?>" loading="lazy"><?php endforeach; ?></div></div>
<?php endif; ?>

<?php if ($acc): ?>
  <div class="card"><h2>🔧 Aksesuarlar</h2><div class="acc"><?php foreach ($acc as $a): ?><div><?php if ($a['img']): ?><img src="<?= axca_h($a['img']) ?>" alt="" data-big="<?= axca_h($a['img']) ?>"><?php endif; ?><div><b><?= axca_h($a['ad']) ?></b><?php if ($a['mq'] > 0): ?><span class="q">× <?= (int)$a['mq'] ?></span><?php endif; ?><?php if ($a['q'] !== ''): ?><div class="muted" style="font-size:14px"><?= axca_h($a['q']) ?></div><?php endif; ?></div></div><?php endforeach; ?></div></div>
<?php endif; ?>

  <div class="card">
    <?php require_once __DIR__ . '/inc/qr_lib.php'; if ($qzL = qz_itkiler($conn, $oid)): ?><div class="warn" style="background:#fdecea;color:#7f1d1d;border-color:#f5b5b0;margin-bottom:10px"><b>Yenidən hazırlanmalı detal: <?= count($qzL) ?></b><?php foreach ($qzL as $x): ?><br><?= axca_h($x['ad'] . ' ' . $x['olcu']) ?> (<?= QZ_ITKI[$x['itki']] ?>)<?php endforeach; ?></div><?php endif; ?>
    <h2>📋 Detallar <span class="muted" style="font-weight:400;font-size:14px">(yığdıqca üstünə toxunub işarələyin)</span></h2>
<?php if (!$parts): ?>
    <div class="warn">Bu sifariş üçün kəsim detalları (hesabat) tapılmadı. Yuxarıdakı qeyd və şəkillərə baxıb yığın.</div>
<?php else: ?>
    <?php if (count($mats) > 1): ?><div class="chips" id="mchips"><span class="chip on" data-m="">Hamısı</span><?php foreach ($mats as $m): ?><span class="chip" data-m="<?= axca_h($m) ?>"><?= axca_h($m) ?></span><?php endforeach; ?></div><?php endif; ?>
    <div id="list"></div>
<?php endif; ?>
  </div>
</div>
<div class="fin">
  <span class="muted" id="finmsg"></span><span style="margin-left:auto"></span>
  <?php if ($readonly): ?><span class="muted"><?= $task['status'] === 'bitdi' ? 'Yığım artıq tamamlanıb.' : 'Tapşırıq hələ aktiv deyil.' ?></span>
  <?php else: ?><button class="btn" id="finish" type="button"><i class="bi bi-check2-circle"></i> Yığım tamamlandı</button><?php endif; ?>
</div>
<div id="lb"><img src="" alt=""></div><div id="toast"></div>
<?php if ($pages): ?>
<div id="pv" role="dialog" aria-label="Yığım təlimatı">
  <div class="bar2"><div id="pvBar"></div></div>
  <div class="st" id="pvSt"><img id="pvImg" alt=""><div class="nv l">‹</div><div class="nv r">›</div></div>
  <div class="bt"><button type="button" id="pvClose" title="Bağla (Esc)">✕<span class="lbl"> Bağla</span></button><button type="button" id="pvFs" title="Tam ekran (F)">⛶</button>
    <button type="button" id="pvPrev" title="Əvvəlki (←)">‹<span class="lbl"> Əvvəlki</span></button><span class="pn"><span id="pvN">1</span> / <?= count($pages) ?><small id="pvHint">səhifə</small></span>
    <button type="button" class="g" id="pvNext" title="Növbəti (→)"><span class="lbl">Növbəti </span>›</button></div>
</div>
<script>
/* Yığım təlimatı: siçan, toxunuş, sürüşdürmə, klaviatura və pult (PageDown/PageUp, oxlar, boşluq) ilə vərəqləmə */
(function(){
var PG=<?= json_encode(array_map(fn($p) => (int)$p['id'], $pages)) ?>, BASE=<?= json_encode($imgBase) ?>, KEY='ygp_<?= $tid ?>_'+PG.join('.').length+'_'+PG[0];
var pv=document.getElementById('pv'),st=document.getElementById('pvSt'),im=document.getElementById('pvImg'),i=0,z=null,pre={},wheelT=0;
try{i=Math.max(0,Math.min(PG.length-1,+localStorage.getItem(KEY)||0));}catch(e){}
function src(k){return BASE+PG[k];}
function preload(k){if(k>=0&&k<PG.length&&!pre[k]){pre[k]=new Image();pre[k].src=src(k);}}
function show(k){
  i=Math.max(0,Math.min(PG.length-1,k));unzoom();im.src=src(i);
  document.getElementById('pvN').textContent=i+1;document.getElementById('pvBar').style.width=Math.round((i+1)/PG.length*100)+'%';
  document.getElementById('pvPrev').disabled=i===0;var nx=document.getElementById('pvNext');nx.disabled=i===PG.length-1;
  document.getElementById('pvHint').textContent=i===PG.length-1?'son səhifə':'səhifə';
  preload(i+1);preload(i+2);preload(i-1);try{localStorage.setItem(KEY,i)}catch(e){}
}
function go(d){if(z)unzoom();show(i+d);}
function open(k){pv.classList.add('on');document.body.style.overflow='hidden';show(k===undefined?i:k);}
function close(){pv.classList.remove('on');document.body.style.overflow='';if(document.fullscreenElement)document.exitFullscreen().catch(function(){});}
window.ygPages={open:open,close:close,go:go,cur:function(){return i},zoomed:function(){return !!z}};
/* böyütmə: iki toxunuş / iki klik — 2.2× toxunduğun yerdən; böyüdülmüşkən çəkib sürüşdür */
function unzoom(){z=null;st.classList.remove('zm');im.style.width='';im.style.height='';im.style.left='';im.style.top='';im.style.transform='';}
function zoomAt(cx,cy){
  var r=im.getBoundingClientRect(),s=st.getBoundingClientRect(),k=2.2,W=r.width*k,H=r.height*k;
  var fx=(cx-r.left)/r.width,fy=(cy-r.top)/r.height;
  z={W:W,H:H,x:(cx-s.left)-fx*W,y:(cy-s.top)-fy*H};st.classList.add('zm');
  im.style.width=W+'px';im.style.height=H+'px';im.style.transform='none';place();
}
function place(){var s=st.getBoundingClientRect();z.x=Math.min(0,Math.max(s.width-z.W,z.x));z.y=Math.min(0,Math.max(s.height-z.H,z.y));if(z.W<s.width)z.x=(s.width-z.W)/2;if(z.H<s.height)z.y=(s.height-z.H)/2;im.style.left=z.x+'px';im.style.top=z.y+'px';}
var down=null,lastTap={t:0,x:0,y:0},tapT=null;
st.addEventListener('pointerdown',function(e){if(e.button>0)return;down={x:e.clientX,y:e.clientY,zx:z?z.x:0,zy:z?z.y:0,moved:false};try{st.setPointerCapture(e.pointerId)}catch(x){}});
st.addEventListener('pointermove',function(e){if(!down)return;var dx=e.clientX-down.x,dy=e.clientY-down.y;if(Math.abs(dx)+Math.abs(dy)>8)down.moved=true;if(z&&down.moved){z.x=down.zx+dx;z.y=down.zy+dy;place();}});
st.addEventListener('pointerup',function(e){
  if(!down)return;var d=down;down=null;var dx=e.clientX-d.x,dy=e.clientY-d.y;
  if(d.moved){if(!z&&Math.abs(dx)>50&&Math.abs(dx)>Math.abs(dy)){clearTimeout(tapT);go(dx<0?1:-1);}return;}
  var now=Date.now();
  if(now-lastTap.t<320&&Math.abs(e.clientX-lastTap.x)<30&&Math.abs(e.clientY-lastTap.y)<30){clearTimeout(tapT);lastTap.t=0;if(z)unzoom();else zoomAt(e.clientX,e.clientY);return;}
  lastTap={t:now,x:e.clientX,y:e.clientY};
  if(z)return;
  var s=st.getBoundingClientRect(),left=e.clientX<s.left+s.width/3;
  clearTimeout(tapT);tapT=setTimeout(function(){go(left?-1:1);},330);
});
st.addEventListener('pointercancel',function(){down=null;});
st.addEventListener('wheel',function(e){if(z){z.x-=e.deltaX;z.y-=e.deltaY;place();e.preventDefault();return;}var t=Date.now();if(t-wheelT<350||Math.abs(e.deltaY)<20)return;wheelT=t;go(e.deltaY>0?1:-1);e.preventDefault();},{passive:false});
document.addEventListener('keydown',function(e){
  if(!pv.classList.contains('on')||e.ctrlKey||e.metaKey||e.altKey)return;
  var k=e.key,h=true;
  if(k==='ArrowRight'||k==='ArrowDown'||k==='PageDown'||k===' '||k==='Enter'||k==='n'||k==='N')go(1);
  else if(k==='ArrowLeft'||k==='ArrowUp'||k==='PageUp'||k==='Backspace'||k==='p'||k==='P')go(-1);
  else if(k==='Home')show(0);else if(k==='End')show(PG.length-1);
  else if(k==='Escape'){if(z)unzoom();else close();}
  else if(k==='f'||k==='F'||k==='F5')fs();
  else h=false;
  if(h)e.preventDefault();
});
function fs(){if(document.fullscreenElement)document.exitFullscreen().catch(function(){});else if(pv.requestFullscreen)pv.requestFullscreen().catch(function(){});}
document.getElementById('pvPrev').onclick=function(){go(-1)};document.getElementById('pvNext').onclick=function(){go(1)};
document.getElementById('pvClose').onclick=close;document.getElementById('pvFs').onclick=fs;
document.getElementById('pvOpen').onclick=function(){open()};document.getElementById('asmThumb').onclick=function(){open(0)};
window.addEventListener('resize',function(){if(z)place();});
})();
</script>
<?php endif; ?>
<script>
(function(){
var PARTS=<?= json_encode($parts, JSON_UNESCAPED_UNICODE) ?>, KEY='yg_<?= $tid ?>', filter='';
var CSRF=<?= json_encode(axca_csrf()) ?>, T=<?= $tid ?>, S=<?= $sid ?>, K=<?= json_encode($key) ?>, BACK=<?= json_encode($back) ?>;
var $=function(i){return document.getElementById(i)}, ck={};
try{ck=JSON.parse(localStorage.getItem(KEY)||'{}')||{};}catch(e){}
function esc(s){return String(s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]})}
function toast(m,ms){var t=$('toast');t.textContent=m;t.style.display='block';clearTimeout(t._h);t._h=setTimeout(function(){t.style.display='none'},ms||2200);}
function sidesTxt(s){var a=[];if(s.q1)a.push('Qısa 1');if(s.q2)a.push('Qısa 2');if(s.u1)a.push('Uzun 1');if(s.u2)a.push('Uzun 2');return a;}
function render(){
  var l=$('list');if(!l)return;
  var done=0;PARTS.forEach(function(p){if(ck[p.id])done++;});
  l.innerHTML=PARTS.filter(function(p){return !filter||p.mat===filter}).map(function(p){
    var sd=sidesTxt(p.s);
    return '<div class="part'+(ck[p.id]?' on':'')+'" data-id="'+p.id+'"><div class="no">'+p.n+'</div><div>'
      +'<div class="nm'+(p.name?'':' empty')+'">'+(p.name?esc(p.name):'adsız detal')+'</div>'
      +'<div class="size">'+p.en+' × '+p.uz+' <small>mm</small><span class="qty">× '+p.mq+'</span></div>'
      +'<div><span class="tag t-n">'+p.tip+'</span>'+(p.mat?'<span class="tag t-m">'+esc(p.mat)+'</span>':'')
      +(sd.length?sd.map(function(x){return '<span class="tag t-b">PVS: '+x+'</span>'}).join(''):'<span class="tag t-n">bandsız</span>')+'</div></div>'
      +'<div class="chk">'+(ck[p.id]?'✓':'')+'</div></div>';
  }).join('')||'<div class="muted">Bu material üçün detal yoxdur.</div>';
  $('dn').textContent=done;$('pb').style.width=(PARTS.length?Math.round(done/PARTS.length*100):0)+'%';
  $('finmsg').textContent=PARTS.length?(done===PARTS.length?'Hamısı yığılıb ✔':'Yığılmayan: '+(PARTS.length-done)+' detal'):'';
}
var L=$('list');if(L)L.addEventListener('click',function(e){var d=e.target.closest('.part');if(!d)return;var id=d.dataset.id;if(ck[id])delete ck[id];else ck[id]=1;try{localStorage.setItem(KEY,JSON.stringify(ck))}catch(x){}render();});
var mc=$('mchips');if(mc)mc.addEventListener('click',function(e){var c=e.target.closest('.chip');if(!c)return;filter=c.dataset.m;mc.querySelectorAll('.chip').forEach(function(x){x.classList.toggle('on',x===c)});render();});
document.querySelectorAll('[data-big]').forEach(function(i){i.onclick=function(){var lb=$('lb');lb.firstElementChild.src=i.dataset.big;lb.style.display='grid';};});
$('lb').onclick=function(){this.style.display='none'};
var fb=$('finish');if(fb)fb.onclick=function(){
  var left=PARTS.filter(function(p){return !ck[p.id]}).length;
  if(!confirm(left?('Hələ '+left+' detal işarələnməyib. Yenə də yığım tamamlandı?'):'Yığım tamamlansın?'))return;
  fb.disabled=true;
  var fd=new FormData();fd.append('csrf',CSRF);fd.append('t',T);fd.append('s',S);fd.append('k',K);
  fetch(location.pathname,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json()}).then(function(res){
    if(!res.ok){fb.disabled=false;toast(res.msg||'Xəta',3500);return;}
    try{localStorage.removeItem(KEY)}catch(x){}
    toast('✅ Yığım tamamlandı!',2500);setTimeout(function(){location.href=res.next||BACK},1500);
  }).catch(function(){fb.disabled=false;toast('Bağlantı xətası, yenidən cəhd edin',3000)});
};
if(PARTS.length)render();
})();
</script>
</body></html>
