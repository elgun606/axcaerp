<?php
/**
 * hesabat.php - müasir kəsim hesabatı (laminant / MDF).
 * Usta parçaları (en, uzunluq, miqdar, kənar band) yazır, canlı xəritə və hesablama görür,
 * göndərəndə hesabat köhnə `hesabatlar` cədvəlinə köhnə formatda yazılır (köhnə kəsim paneli oxuya bilsin)
 * və tapşırıq avtomatik bitir.
 *
 * Giriş: masa monitorundan  hesabat.php?t=<tapşırıq>&s=<masa>&k=<token>   (usta: PIN və ya avtomatik təyin)
 *        və ya sistemə daxil olmuş istifadəçi: hesabat.php?t=<tapşırıq>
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
function hs_die(string $m): void { http_response_code(403); echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><body style="font-family:system-ui;background:#0f172a;color:#e2e8f0;display:grid;place-items:center;height:100vh;margin:0"><div style="text-align:center;max-width:520px;padding:20px"><h2>' . axca_h($m) . '</h2></div>'; exit; }

tk_ensure($conn);
$task = d_one($conn, "SELECT t.*, s.sifaris_id AS kod, s.musteri_adi, s.aciqlama, s.en, s.derinlik, s.hundurluk, s.metal_rengi, s.laminant_rengi,
        COALESCE(NULLIF(s.custom_product_name,''), '') AS pname FROM sifaris_tapshiriq t JOIN sifarisler s ON s.id=t.sifaris_id WHERE t.id=$tid");
if (!$task) hs_die('Tapşırıq tapılmadı.');
$type = str_ends_with((string)$task['nov'], '_hesabat') ? substr((string)$task['nov'], 0, -8) : '';
if (!in_array($type, ['laminant', 'mdf'], true)) hs_die('Bu tapşırıq üçün hesabat formu hələ yoxdur.');

/* kim daxil olub: masa monitoru (token) və ya giriş etmiş istifadəçi */
$actor = 0; $back = 'tapshiriqlar.php'; $kiosk = false;
if ($key !== '') {
    $all = st_all($conn); $st = $all[$sid] ?? null;
    if (!$st || !(int)$st['aktiv'] || !hash_equals((string)$st['token'], $key) || (int)$task['stansiya_id'] !== $sid) hs_die('Bu link etibarsızdır.');
    $kiosk = true; $back = 'stansiya.php?s=' . $sid . '&k=' . urlencode($key);
    $pin = !empty($_SESSION['st_pin'][$sid]) && time() - (int)$_SESSION['st_pin'][$sid]['t'] < 36000 ? (int)$_SESSION['st_pin'][$sid]['u'] : 0;
    $actor = st_task_actor($conn, $task, $sid, $pin);
    if ($actor <= 0) hs_die('Masada usta yoxdur. Monitorda PIN ilə daxil olun.');
} else {
    axca_require_login();
    $actor = (int)$_SESSION['user_id'];
    $isStaff = in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true);
    if (!tk_can_act($conn, $task, $actor, $isStaff)) hs_die('Bu tapşırıq sizə aid deyil.');
}
$users = tk_users($conn);
$typeAd = $type === 'mdf' ? 'MDF' : 'Laminant';

/* ---------- Şkaf Cızımdan gələn hesabat: yenidən yazmadan təsdiq ---------- */
$skHes = sk_hes_state($conn, (int)$task['sifaris_id'], $type);
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'skaf_ok') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $postErr = 'Sessiya yenilənib, səhifəni yeniləyin.';
    elseif (!$skHes['app']) $postErr = 'Tətbiqdən hesabat tapılmadı.';
    elseif (!in_array($task['status'], ['aktiv', 'icrada'], true)) $postErr = 'Bu tapşırıq artıq bitib və ya hələ sırası çatmayıb.';
    else {
        $r = sk_hes_finish_task($conn, (int)$task['sifaris_id'], $type, $actor);
        $_SESSION[$kiosk ? 'st_flash' : 'tk_flash'] = [$r === 'bitirildi', $typeAd . ' hesabatı (Şkaf Cızımdan) təsdiqləndi' . ($r === 'bitirildi' ? ': tapşırıq bitdi, kəsim açıldı.' : '.')];
        header('Location: ' . $back); exit;
    }
}
/* ---------- göndər ---------- */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') !== 'skaf_ok') {
    $err = '';
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $err = 'Sessiya yenilənib, səhifəni yeniləyib yenidən göndərin (yazdıqlarınız qaralamada saxlanıb).';
    elseif (!in_array($task['status'], ['aktiv', 'icrada'], true)) $err = 'Bu tapşırıq artıq bitib və ya hələ sırası çatmayıb.';
    else {
        $raw = json_decode((string)($_POST['items'] ?? '[]'), true);
        $bw = max(100, min(6000, (int)($_POST['lw'] ?? 2800))); $bh = max(100, min(6000, (int)($_POST['lh'] ?? 2070)));
        $items = [];
        if (is_array($raw)) foreach (array_slice($raw, 0, 400) as $r) {
            $en = (int)($r['en'] ?? 0); $uz = (int)($r['uz'] ?? 0); $mq = (int)($r['mq'] ?? 1);
            if ($en < 1 || $uz < 1 || $en > 6000 || $uz > 6000 || $mq < 1 || $mq > 999) continue;
            $mid = (int)($r['mid'] ?? 0); $mad = mb_substr(trim((string)($r['mad'] ?? '')), 0, 120); $q = mb_substr(trim((string)($r['q'] ?? '')), 0, 200);
            $it = ['en' => $en, 'uzunluq' => $uz, 'miqdar' => $mq, 'qeyd' => $q, 'lovhe_en' => $bw, 'lovhe_uz' => $bh];
            if ($type === 'laminant') {
                $b = (array)($r['b'] ?? []);
                $it = ['laminant_id' => $mid, 'laminant_ad' => $mad] + $it + ['band' => ['q1' => !empty($b['q1']), 'q2' => !empty($b['q2']), 'u1' => !empty($b['u1']), 'u2' => !empty($b['u2'])]];
            } else $it = ['mdf_id' => $mid, 'mdf_ad' => $mad] + $it;
            $items[] = $it;
        }
        $lay = json_decode((string)($_POST['layout'] ?? ''), true);
        if ($items && is_array($lay) && is_array($lay['boards'] ?? null)) {
            $bd = []; $tot = 0; $nmax = count($items);
            foreach (array_slice($lay['boards'], 0, 80) as $b) {
                $pp = [];
                if (is_array($b)) foreach ($b as $q) {
                    if (!is_array($q) || count($q) < 6 || ++$tot > 3000) continue;
                    $n = (int)$q[0]; if ($n < 1 || $n > $nmax) continue;
                    $pp[] = [$n, (int)$q[1], (int)$q[2], max(1, (int)$q[3]), max(1, (int)$q[4]), (int)!empty($q[5])];
                }
                if ($pp) $bd[] = $pp;
            }
            if ($bd) $items[0]['xerite'] = ['kerf' => max(0, min(50, (int)($lay['kerf'] ?? 3))), 'kenar' => max(0, min(200, (int)($lay['trim'] ?? 10))),
                'yon' => ($lay['yon'] ?? 'uz') === 'en' ? 'en' : 'uz', 'cevir' => !empty($lay['rot']), 'tekstura' => in_array(($lay['tex'] ?? ''), ['h', 'v'], true) ? $lay['tex'] : '', 'lovheler' => $bd];
        }
        if (!$items) $err = 'Heç bir düzgün parça yoxdur. Ən azı bir parça əlavə edin.';
        elseif (!d_table($conn, 'hesabatlar') || !d_table($conn, 'hesabat_bolmeleri')) $err = 'Hesabat cədvəlləri bazada tapılmadı.';
        else {
            $bq = d_one($conn, "SELECT id FROM hesabat_bolmeleri WHERE slug='" . ($type === 'laminant' ? 'laminant' : 'mdf') . "' OR slug='" . ($type === 'laminant' ? 'laminat' : 'mdf') . "' LIMIT 1");
            if (!$bq) { $nm = $typeAd; $sl = $type; $conn->query("INSERT INTO hesabat_bolmeleri (ad, slug, aktiv) VALUES ('" . $conn->real_escape_string($nm) . "', '$sl', 1)"); $bolme = (int)$conn->insert_id; }
            else $bolme = (int)$bq['id'];
            $json = json_encode($items, JSON_UNESCAPED_UNICODE); $qeyd = mb_substr(trim((string)($_POST['qeyd'] ?? '')), 0, 1000);
            $oid = (int)$task['sifaris_id'];
            $ins = $conn->prepare('INSERT INTO hesabatlar (sifaris_id, bolme_id, user_id, data_json, qeyd) VALUES (?,?,?,?,?)');
            if (!$ins || !$bolme) $err = 'Hesabat yazıla bilmədi.';
            else {
                $ins->bind_param('iiiss', $oid, $bolme, $actor, $json, $qeyd);
                if (!$ins->execute()) $err = 'Hesabat yazıla bilmədi: ' . $ins->error;
                $ins->close();
            }
            if ($err === '') {
                // sifariş statusu: hesabat verildi -> növbəti mərhələ tələb olunur (kəsim)
                ss_set($conn, (int)$task['sifaris_id'], $type . '_kesim');
                if ($task['status'] === 'aktiv') tk_action($conn, $tid, 'start', $actor, true);
                $n = array_sum(array_column($items, 'miqdar'));
                [$ok2, $msg2] = tk_action($conn, $tid, 'finish', $actor, true);
                $_SESSION[$kiosk ? 'st_flash' : 'tk_flash'] = [true, $typeAd . ' hesabatı göndərildi: ' . count($items) . ' sıra, ' . $n . ' parça. ' . ($ok2 ? 'Tapşırıq bitdi.' : $msg2)];
                header('Location: ' . $back); exit;
            }
        }
    }
    $postErr = $err;
}

/* ---------- material siyahısı və sifarişdən avtomatik seçim ---------- */
$mats = [];
if (d_table($conn, 'materiallar')) {
    $where = '';
    if ($type === 'laminant' && d_table($conn, 'material_kateqoriyalar') && d_col($conn, 'materiallar', 'kateqoriya_id')) {
        $cat = d_one($conn, "SELECT id FROM material_kateqoriyalar WHERE ad LIKE '%laminant%' OR ad LIKE '%laminat%' LIMIT 1");
        if ($cat) $where = ' WHERE kateqoriya_id=' . (int)$cat['id'];
    } elseif ($type === 'mdf') $where = " WHERE ad LIKE '%MDF%'";
    foreach (d_rows($conn, 'SELECT id, ad FROM materiallar' . $where . ' ORDER BY ad ASC') as $m) $mats[] = ['id' => (int)$m['id'], 'ad' => (string)$m['ad']];
}
$autoNames = [];
$marker = $typeAd . ' materiallar:'; $ac = (string)$task['aciqlama']; $pos = stripos($ac, $marker);
if ($pos !== false) foreach (array_filter(array_map('trim', explode(',', trim(substr($ac, $pos + strlen($marker)))))) as $nm) $autoNames[] = $nm;
$autoId = 0; if ($autoNames) foreach ($mats as $m) if (mb_strtolower($m['ad']) === mb_strtolower($autoNames[0])) $autoId = $m['id'];
$colorHint = trim((string)($type === 'mdf' ? '' : ($task['laminant_rengi'] ?? '')));

/* əvvəlki hesabatlar (bu sifariş, bu növ) */
$prev = [];
if (d_table($conn, 'hesabatlar') && d_table($conn, 'hesabat_bolmeleri')) $prev = d_rows($conn, 'SELECT h.yaradildi_at, h.user_id, h.data_json FROM hesabatlar h JOIN hesabat_bolmeleri b ON b.id=h.bolme_id WHERE h.sifaris_id=' . (int)$task['sifaris_id'] . " AND b.slug IN ('" . ($type === 'laminant' ? "laminant','laminat" : 'mdf') . "') ORDER BY h.id DESC LIMIT 5");
$specs = []; foreach (['en' => 'En', 'derinlik' => 'Dər.', 'hundurluk' => 'Hünd.'] as $k => $l) if ((float)($task[$k] ?? 0) > 0) $specs[] = $l . ' ' . rtrim(rtrim(number_format((float)$task[$k], 1, '.', ''), '0'), '.');
$readonly = !in_array($task['status'], ['aktiv', 'icrada'], true);
?><!DOCTYPE html>
<html lang="az"><head><meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= axca_h($typeAd) ?> hesabat · <?= axca_h($task['kod']) ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
<style>
*{box-sizing:border-box}
body{margin:0;background:#eef2f7;color:#0f172a;font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;font-size:16px}
.top{position:sticky;top:0;z-index:5;display:flex;gap:12px;align-items:center;flex-wrap:wrap;padding:12px 18px;background:#0f172a;color:#fff}
.top h1{margin:0;font-size:20px}.top a{color:#cbd5e1;text-decoration:none}
.top .sum{margin-left:auto;display:flex;gap:18px;flex-wrap:wrap;font-size:14px;color:#cbd5e1}.top .sum b{color:#fff;font-size:18px;display:block}
.wrap{max-width:1250px;margin:0 auto;padding:16px 16px 40px;display:grid;gap:14px}
.card{background:#fff;border:1px solid #dbe3ee;border-radius:14px;padding:16px}
.card h2{margin:0 0 10px;font-size:17px}
.grid2{display:grid;grid-template-columns:minmax(320px,1fr) minmax(320px,1.2fr);gap:14px}
@media(max-width:900px){.grid2{grid-template-columns:1fr}}
label.l{display:block;font-size:13px;color:#475569;margin:0 0 4px;font-weight:600}
input,select,textarea{font:inherit;width:100%;padding:12px 12px;border:2px solid #cbd5e1;border-radius:10px;background:#fff;color:#0f172a}
input:focus,select:focus,textarea:focus{outline:none;border-color:#257de0}
.row{display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end}.row>div{flex:1;min-width:110px}
.big input{font-size:26px;font-weight:700;text-align:center}
.btn{border:0;border-radius:10px;padding:12px 18px;font:inherit;font-weight:700;cursor:pointer;background:#257de0;color:#fff}
.btn.g{background:#16a34a}.btn.o{background:#e2e8f0;color:#0f172a}.btn.r{background:#dc2626}.btn.sm{padding:6px 10px;font-size:13px}
.btn.xl{font-size:22px;padding:16px 30px}
.band{display:grid;grid-template-columns:44px 64px 44px;grid-template-rows:34px 64px 34px;gap:4px;align-items:stretch;justify-items:stretch}
.band button{border:2px solid #cbd5e1;background:#f8fafc;border-radius:8px;font-size:11px;font-weight:700;cursor:pointer;color:#64748b;padding:0}
.band button.on{background:#257de0;border-color:#257de0;color:#fff}
.band .mid{border:2px dashed #94a3b8;border-radius:6px;background:#f1f5f9;display:grid;place-items:center;font-size:11px;color:#64748b}
.chips{display:flex;gap:6px;flex-wrap:wrap;margin-top:6px}.chip{border:1px solid #cbd5e1;background:#f8fafc;border-radius:999px;padding:5px 11px;font-size:13px;cursor:pointer}
table{width:100%;border-collapse:collapse;font-size:15px}th{font-size:12px;color:#64748b;text-align:left;padding:6px;border-bottom:2px solid #e2e8f0}
td{padding:6px;border-bottom:1px solid #eef2f7;vertical-align:middle}td input{padding:7px 8px;font-size:15px;border-width:1px}
.bd{display:inline-flex;gap:3px}.bd button{border:1px solid #cbd5e1;background:#f8fafc;border-radius:6px;padding:3px 6px;font-size:11px;font-weight:700;cursor:pointer;color:#64748b}.bd button.on{background:#257de0;border-color:#257de0;color:#fff}
.warn{background:#fff4e5;color:#7a4b00;border:1px solid #f2c27a;padding:10px 12px;border-radius:10px;font-size:14px}
.err{background:#fdecea;color:#7f1d1d;border:1px solid #f5b5b0;padding:12px;border-radius:10px;font-weight:600}
.boards{display:flex;gap:14px;overflow-x:auto;padding-bottom:6px}.boards figure{margin:0;flex:0 0 auto}.boards figcaption{font-size:13px;color:#475569;margin-bottom:4px}
.muted{color:#64748b}.pill{display:inline-block;background:#e0efff;color:#1757ac;border-radius:999px;padding:2px 10px;font-size:13px;font-weight:700}
.sticky{position:sticky;bottom:0;background:#fff;border-top:1px solid #dbe3ee;padding:12px 18px;display:flex;gap:12px;align-items:center;flex-wrap:wrap;z-index:5}
</style></head><body>
<div class="top">
  <a href="<?= axca_h($back) ?>"><i class="bi bi-arrow-left"></i> Geri</a>
  <h1><?= axca_h($typeAd) ?> hesabat · sifariş <?= axca_h($task['kod']) ?></h1>
  <div class="sum"><div><b id="sP">0</b>parça</div><div><b id="sA">0</b>m² sahə</div><div><b id="sB">0</b>m band</div><div><b id="sL">0</b>lövhə (xəritəyə görə)</div></div>
</div>
<div class="wrap">
  <?php if (!empty($postErr)): ?><div class="err"><?= axca_h($postErr) ?></div><?php endif; ?>
  <?php if (!empty($skHes['app']) && !$readonly): $skn = array_sum(array_column($skHes['app'], 'n')); ?>
  <form method="post" style="margin:12px 0;padding:14px;border-radius:12px;background:#e8f7ee;border:1px solid #9ad3b0;color:#116b35;display:flex;gap:12px;align-items:center;flex-wrap:wrap">
    <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="skaf_ok"><input type="hidden" name="t" value="<?= (int)$tid ?>"><?php if ($kiosk): ?><input type="hidden" name="s" value="<?= (int)$sid ?>"><input type="hidden" name="k" value="<?= axca_h($key) ?>"><?php endif; ?>
    <div style="flex:1;min-width:220px"><b>📐 Bu sifarişin hesabatı Şkaf Cızımdan gəlib</b> — <?= (int)$skn ?> parça. Yenidən yazmaq lazım deyil.</div>
    <button class="btn" style="background:#116b35;color:#fff;border:0;padding:10px 16px;border-radius:10px;font-weight:700">Təsdiqlə və kəsimə göndər</button>
  </form>
  <?php endif; ?>
  <div class="card">
    <b style="font-size:18px"><?= axca_h($task['pname'] !== '' ? $task['pname'] : 'Sifariş ' . $task['kod']) ?></b>
    <span class="muted"><?= $specs ? ' · ' . axca_h(implode(', ', $specs)) . ' sm' : '' ?><?= $colorHint !== '' ? ' · ' . axca_h($colorHint) : '' ?></span>
    <?php if (trim((string)$task['aciqlama']) !== ''): ?><details open style="margin-top:8px"><summary class="muted" style="cursor:pointer">Sifariş qeydi</summary><div style="white-space:pre-wrap;margin-top:6px"><?= axca_h(trim((string)$task['aciqlama'])) ?></div></details><?php endif; ?>
    <?php if ($prev): ?><div class="warn" style="margin-top:10px"><i class="bi bi-info-circle"></i> Bu sifariş üçün artıq <?= count($prev) ?> <?= axca_h($typeAd) ?> hesabatı göndərilib (son: <?= axca_h(substr((string)$prev[0]['yaradildi_at'], 0, 16)) ?>, <?= axca_h($users[(int)$prev[0]['user_id']]['login'] ?? '—') ?>). Yenisini göndərmək əlavə hesabat kimi yazılır.</div><?php endif; ?>
  </div>
<?php if ($readonly): ?>
  <div class="warn">Bu tapşırıq <?= $task['status'] === 'bitdi' ? 'artıq bitib' : 'hələ aktiv deyil' ?>, hesabat göndərmək olmur.</div>
<?php else: ?>
  <div class="grid2">
    <div class="card">
      <h2>1. Material və lövhə</h2>
      <label class="l"><?= axca_h($typeAd) ?> növü</label>
      <select id="mat"><option value="0">— seçin —</option><?php foreach ($mats as $m): ?><option value="<?= $m['id'] ?>" <?= $autoId === $m['id'] ? 'selected' : '' ?>><?= axca_h($m['ad']) ?></option><?php endforeach; ?></select>
      <?php if ($autoNames): ?><div class="muted" style="font-size:13px;margin-top:4px">Sifarişdə yazılıb: <?= axca_h(implode(', ', $autoNames)) ?><?= $autoId ? '' : ' (siyahıda tapılmadı, əl ilə seçin)' ?></div><?php endif; ?>
      <div class="row" style="margin-top:10px"><div><label class="l">Lövhə eni (mm)</label><input id="lw" type="number" inputmode="numeric" value="2800"></div><div><label class="l">Lövhə uzunluğu (mm)</label><input id="lh" type="number" inputmode="numeric" value="2070"></div></div>
      <div class="chips"><span class="chip" data-b="2800x2070">2800 × 2070</span><span class="chip" data-b="2800x1220">2800 × 1220</span><span class="chip" data-b="2750x1830">2750 × 1830</span><span class="chip" data-b="2440x1220">2440 × 1220</span></div>

      <h2 style="margin-top:18px">2. Parça əlavə et</h2>
      <div class="row big">
        <div><label class="l">En (mm)</label><input id="en" type="number" inputmode="numeric" min="1"></div>
        <div><label class="l">Uzunluq (mm)</label><input id="uz" type="number" inputmode="numeric" min="1"></div>
        <div style="max-width:120px"><label class="l">Miqdar</label><input id="mq" type="number" inputmode="numeric" min="1" value="1"></div>
      </div>
      <?php if ($type === 'laminant'): ?>
      <div class="row" style="margin-top:12px;align-items:center">
        <div style="flex:0 0 auto"><label class="l">Kənar band (toxunub seçin)</label>
          <div class="band"><span></span><button type="button" data-e="q1" title="Qısa 1">Qısa 1</button><span></span><button type="button" data-e="u1" title="Uzun 1">U1</button><div class="mid">parça</div><button type="button" data-e="u2" title="Uzun 2">U2</button><span></span><button type="button" data-e="q2" title="Qısa 2">Qısa 2</button><span></span></div></div>
        <div><div class="chips"><span class="chip" data-bp="none">Bandsız</span><span class="chip" data-bp="u2">2 uzun</span><span class="chip" data-bp="q2">2 qısa</span><span class="chip" data-bp="all">4 tərəf</span><span class="chip" data-bp="u1">1 uzun</span></div>
          <div class="muted" style="font-size:12px;margin-top:6px">Seçim növbəti parçaya da qalır (sürətli giriş üçün). Lazım olanda dəyişin.</div></div>
      </div>
      <?php endif; ?>
      <div style="margin-top:12px"><label class="l">Detal adı (yığım ustası üçün, məs. Sol qapı, Yan divar)</label><input id="qn" type="text" maxlength="200" placeholder="məs. Sol qapı"></div>
      <div style="margin-top:12px"><button class="btn g xl" type="button" id="add"><i class="bi bi-plus-lg"></i> Əlavə et (Enter)</button></div>
      <div id="vmsg" class="muted" style="margin-top:8px;font-size:14px"></div>
    </div>

    <div class="card">
      <h2>3. Parçalar <span class="pill" id="cnt">0</span> <button class="btn o sm" type="button" id="clear" style="float:right">Hamısını sil</button></h2>
      <div style="overflow-x:auto"><table><thead><tr><th>№</th><?php if ($type === 'laminant'): ?><th>Material</th><?php endif; ?><th>En</th><th>Uzun</th><th>Say</th><?php if ($type === 'laminant'): ?><th>Band</th><?php endif; ?><th>Detal adı</th><th></th></tr></thead><tbody id="tb"></tbody></table></div>
      <div id="empty" class="muted" style="padding:20px;text-align:center">Hələ parça yoxdur. Soldan en və uzunluğu yazıb Enter basın.</div>
    </div>
  </div>

  <div class="card"><h2>Lövhə üzərində bölmə <span class="muted" style="font-weight:400;font-size:13px">(parçanı sürüşdürüb yerini dəyişə bilərsiniz)</span></h2>
    <div class="row" style="align-items:flex-end">
      <div><label class="l">Mişar qalınlığı (mm)</label><input id="kerf" type="number" inputmode="numeric" min="0" max="50" value="3"></div>
      <div><label class="l">Kənardan təmizləmə (mm)</label><input id="trim" type="number" inputmode="numeric" min="0" max="200" value="10"></div>
      <div><label class="l">Kəsmə istiqaməti</label><select id="yon"><option value="uz">Uzunluq istiqaməti</option><option value="en">Eninə istiqamət</option></select></div>
    </div>
    <div style="display:flex;gap:14px;align-items:center;flex-wrap:wrap;margin:10px 0">
      <label style="display:flex;gap:6px;align-items:center;font-weight:600"><input type="checkbox" id="rot" style="width:auto"> Parçaları çevirməyə icazə ver</label>
      <label style="display:flex;gap:6px;align-items:center;font-weight:600"><input type="checkbox" id="tex" style="width:auto"> Teksturalı material</label>
      <select id="texdir" style="width:auto" title="Tekstura (damar) istiqaməti"><option value="h">Damar: lövhənin eni boyunca ↔</option><option value="v">Damar: lövhənin uzunluğu boyunca ↕</option></select>
      <button class="btn o sm" type="button" id="relay"><i class="bi bi-magic"></i> Avtomatik yerləşdir</button>
      <span id="manualtag" class="pill" style="display:none;background:#fff1d6;color:#8a5a00">Əl ilə düzəliş edilib</span>
    </div>
    <div id="legend" style="margin:0 0 8px"></div><div id="boards" class="boards"></div><div id="mapwarn" class="warn" style="display:none;margin-top:8px"></div>
    <div class="muted" style="font-size:12px;margin-top:8px">Parçanı sürüşdürün: kənara və digər parçalara avtomatik yapışır, mişar qalınlığı qədər boşluq saxlanılır. Üst-üstə düşən yerə qoymaq olmur. Çevirmə icazəsi varsa, parçaya iki dəfə toxunub 90° çevirin.</div></div>

  <form method="post" id="f" class="card">
    <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="t" value="<?= $tid ?>"><input type="hidden" name="s" value="<?= $sid ?>"><input type="hidden" name="k" value="<?= axca_h($key) ?>">
    <input type="hidden" name="items" id="items"><input type="hidden" name="lw" id="flw"><input type="hidden" name="lh" id="flh"><input type="hidden" name="layout" id="flay">
    <label class="l">Ümumi qeyd (istəyə bağlı)</label><textarea name="qeyd" id="qeyd" rows="2" maxlength="1000"></textarea>
  </form>
  <div class="sticky">
    <span class="muted" id="draftmsg"></span>
    <span style="margin-left:auto"></span>
    <button class="btn r sm" type="button" id="draftdel" style="display:none">Qaralamanı sil</button>
    <button class="btn g xl" type="button" id="send"><i class="bi bi-send-check"></i> Hesabatı göndər və tapşırığı bitir</button>
  </div>
<?php endif; ?>
</div>
<?php if (!$readonly): ?>
<script>
(function(){
var TYPE=<?= json_encode($type) ?>, KEY='hes_draft_<?= $tid ?>', MATS=<?= json_encode($mats, JSON_UNESCAPED_UNICODE) ?>;
var rows=[], band={q1:false,q2:false,u1:false,u2:false};
var $=function(i){return document.getElementById(i)};
function matName(id){for(var i=0;i<MATS.length;i++)if(MATS[i].id==id)return MATS[i].ad;return '';}
function esc(s){return String(s).replace(/[&<>"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]})}
function bandMeters(r){var s=Math.min(r.en,r.uz),l=Math.max(r.en,r.uz),q=(r.b.q1?1:0)+(r.b.q2?1:0),u=(r.b.u1?1:0)+(r.b.u2?1:0);return (q*s+u*l)*r.mq/1000;}

function paintBand(){document.querySelectorAll('.band [data-e]').forEach(function(b){b.classList.toggle('on',!!band[b.dataset.e])});}
document.querySelectorAll('.band [data-e]').forEach(function(b){b.onclick=function(){band[b.dataset.e]=!band[b.dataset.e];paintBand();$('en').focus();};});
document.querySelectorAll('[data-bp]').forEach(function(c){c.onclick=function(){var v=c.dataset.bp;band={q1:v=='all'||v=='q2',q2:v=='all'||v=='q2',u1:v=='all'||v=='u2'||v=='u1',u2:v=='all'||v=='u2'};paintBand();$('en').focus();};});
document.querySelectorAll('[data-b]').forEach(function(c){c.onclick=function(){var p=c.dataset.b.split('x');$('lw').value=p[0];$('lh').value=p[1];structural=true;refresh();};});

/* ---------- lövhə üzərində bölmə: rəf alqoritmi + əl ilə sürüşdürmə ---------- */
var LAY={boards:[],manual:false,bad:[]};
function cfg(){return {bw:+$('lw').value||2800,bh:+$('lh').value||2070,kerf:Math.max(0,+$('kerf').value||0),trim:Math.max(0,+$('trim').value||0),yon:$('yon').value,rot:$('rot').checked,tex:$('tex').checked?$('texdir').value:''};}
function fitsB(w,h,c){return w<=c.bw-2*c.trim&&h<=c.bh-2*c.trim;}
function pieceList(c){
  var list=[],bad=[];
  rows.forEach(function(r,i){
    if(!(fitsB(r.en,r.uz,c)||(c.rot&&fitsB(r.uz,r.en,c)))){bad.push(i+1);return;}
    for(var k=0;k<r.mq&&list.length<2500;k++)list.push({n:i+1,k:k,w:r.en,h:r.uz,r:0});
  });
  return {list:list,bad:bad};
}
function collides(b,self,x,y,w,h,kf){
  for(var i=0;i<b.pieces.length;i++){var o=b.pieces[i];if(o===self)continue;
    if(x<o.x+o.w+kf&&x+w+kf>o.x&&y<o.y+o.h+kf&&y+h+kf>o.y)return true;}
  return false;
}
function autoLayout(c){
  var pl=pieceList(c),tr=c.yon==='en',W=tr?c.bh:c.bw,H=tr?c.bw:c.bh,t=c.trim,kf=c.kerf,boards=[];
  var list=pl.list.map(function(p){
    var ow=tr?p.h:p.w,oh=tr?p.w:p.h,pw=ow,ph=oh;
    if(c.rot&&ph>pw&&ph<=W-2*t&&pw<=H-2*t){pw=oh;ph=ow;}
    return {n:p.n,k:p.k,ow:ow,oh:oh,pw:pw,ph:ph};
  });
  list.sort(function(a,b){return b.ph-a.ph||b.pw-a.pw});
  function newBoard(){var b={shelves:[],pieces:[],usedY:t};boards.push(b);return b;}
  function put(b,sh,p,pw,ph,x,y){b.pieces.push({n:p.n,k:p.k,x:x,y:y,w:pw,h:ph,r:(pw!==p.ow||ph!==p.oh)?1:0});}
  list.forEach(function(p){
    var ors=[[p.pw,p.ph]];if(c.rot&&p.pw!==p.ph)ors.push([p.ph,p.pw]);
    var placed=false,bi,si,oi;
    for(bi=0;bi<boards.length&&!placed;bi++){var b=boards[bi];
      for(si=0;si<b.shelves.length&&!placed;si++){var sh=b.shelves[si];
        for(oi=0;oi<ors.length&&!placed;oi++){var pw=ors[oi][0],ph=ors[oi][1];
          if(ph<=sh.h&&sh.x+pw<=W-t){put(b,sh,p,pw,ph,sh.x,sh.y);sh.x+=pw+kf;placed=true;}}}}
    for(bi=0;bi<boards.length&&!placed;bi++){var b2=boards[bi];
      for(oi=0;oi<ors.length&&!placed;oi++){var pw2=ors[oi][0],ph2=ors[oi][1];
        if(pw2<=W-2*t&&b2.usedY+ph2<=H-t){var s2={y:b2.usedY,h:ph2,x:t+pw2+kf};b2.shelves.push(s2);b2.usedY+=ph2+kf;put(b2,s2,p,pw2,ph2,t,s2.y);placed=true;}}}
    if(!placed){var nb=newBoard(),o0=ors[0],s3={y:t,h:o0[1],x:t+o0[0]+kf};nb.shelves.push(s3);nb.usedY=t+o0[1]+kf;put(nb,s3,p,o0[0],o0[1],t,t);}
  });
  // real koordinatlara qaytar
  LAY.boards=boards.map(function(b){return {pieces:b.pieces.map(function(q){
    return tr?{n:q.n,k:q.k,x:q.y,y:q.x,w:q.h,h:q.w,r:q.r}:q;})};});
  LAY.bad=pl.bad;LAY.manual=false;
}
function findSpot(b,w,h,c){
  var xs=[c.trim],ys=[c.trim];
  b.pieces.forEach(function(o){xs.push(o.x+o.w+c.kerf);ys.push(o.y+o.h+c.kerf);});
  xs.sort(function(a,b){return a-b});ys.sort(function(a,b){return a-b});
  for(var yi=0;yi<ys.length;yi++)for(var xi=0;xi<xs.length;xi++){var x=xs[xi],y=ys[yi];
    if(x+w<=c.bw-c.trim&&y+h<=c.bh-c.trim&&!collides(b,null,x,y,w,h,c.kerf))return {x:x,y:y};}
  return null;
}
function syncLayout(forceAuto){
  var c=cfg();
  if(forceAuto||!LAY.manual){autoLayout(c);return;}
  var pl=pieceList(c),want={};pl.list.forEach(function(p){want[p.n+'-'+p.k]=p;});
  LAY.bad=pl.bad;
  LAY.boards.forEach(function(b){b.pieces=b.pieces.filter(function(q){
    var e=want[q.n+'-'+q.k];if(!e||want['_u'+q.n+'-'+q.k])return false;
    if(!((q.w===e.w&&q.h===e.h)||(q.w===e.h&&q.h===e.w)))return false;
    want['_u'+q.n+'-'+q.k]=1;return true;});});
  LAY.boards=LAY.boards.filter(function(b){return b.pieces.length});
  pl.list.forEach(function(p){
    if(want['_u'+p.n+'-'+p.k])return;
    var ors=[[p.w,p.h]];if(c.rot&&p.w!==p.h)ors.push([p.h,p.w]);
    for(var bi=0;bi<LAY.boards.length;bi++)for(var oi=0;oi<ors.length;oi++){
      var sp=findSpot(LAY.boards[bi],ors[oi][0],ors[oi][1],c);
      if(sp){LAY.boards[bi].pieces.push({n:p.n,k:p.k,x:sp.x,y:sp.y,w:ors[oi][0],h:ors[oi][1],r:oi});return;}}
    LAY.boards.push({pieces:[{n:p.n,k:p.k,x:c.trim,y:c.trim,w:p.w,h:p.h,r:0}]});
  });
}
var COLORS=['#bfdbfe','#bbf7d0','#fde68a','#fecaca','#e9d5ff','#fbcfe8','#a5f3fc','#fed7aa','#d9f99d','#fda4af','#c7d2fe','#99f6e4'];
var SZ={};
function szKey(p){return Math.min(p.w,p.h)+'x'+Math.max(p.w,p.h);}
function colorOf(p){return COLORS[SZ[szKey(p)]%COLORS.length];}
function buildSizes(){SZ={};var n=0;LAY.boards.forEach(function(b){b.pieces.forEach(function(p){var k=szKey(p);if(SZ[k]===undefined)SZ[k]=n++;});});}
/* qalıq (boş) düzbucaqlılar */
function freeRects(b,c){
  var t=c.trim,kf=c.kerf,xe={},ye={};xe[t]=1;xe[c.bw-t]=1;ye[t]=1;ye[c.bh-t]=1;
  var occ=b.pieces.map(function(p){return {x0:p.x,y0:p.y,x1:Math.min(c.bw-t,p.x+p.w+kf),y1:Math.min(c.bh-t,p.y+p.h+kf)};});
  occ.forEach(function(o){[o.x0,o.x1].forEach(function(v){if(v>t&&v<c.bw-t)xe[v]=1;});[o.y0,o.y1].forEach(function(v){if(v>t&&v<c.bh-t)ye[v]=1;});});
  var xs=Object.keys(xe).map(Number).sort(function(a,b){return a-b}),ys=Object.keys(ye).map(Number).sort(function(a,b){return a-b});
  var nx=xs.length-1,ny=ys.length-1;if(nx<1||ny<1)return [];
  var g=[];for(var j=0;j<ny;j++){g[j]=[];for(var i=0;i<nx;i++){var cx=(xs[i]+xs[i+1])/2,cy=(ys[j]+ys[j+1])/2,f=true;
    for(var k=0;k<occ.length;k++){var o=occ[k];if(cx>o.x0&&cx<o.x1&&cy>o.y0&&cy<o.y1){f=false;break;}}g[j][i]=f;}}
  var out=[];
  for(var it=0;it<8;it++){
    var best=null,hh=[];for(var i0=0;i0<nx;i0++)hh[i0]=0;
    for(var j2=0;j2<ny;j2++){
      for(var i1=0;i1<nx;i1++){hh[i1]=g[j2][i1]?hh[i1]+1:0;}
      for(var a1=0;a1<nx;a1++){var mh=1e9;
        for(var a2=a1;a2<nx;a2++){if(!hh[a2])break;mh=Math.min(mh,hh[a2]);
          var top=j2-mh+1,w=xs[a2+1]-xs[a1],h=ys[j2+1]-ys[top];
          if(Math.min(w,h)>=80&&(!best||w*h>best.w*best.h))best={i0:a1,i1:a2,j0:top,j1:j2,x:xs[a1],y:ys[top],w:w,h:h};}}
    }
    if(!best||best.w*best.h<40000)break;
    out.push(best);
    for(var jj=best.j0;jj<=best.j1;jj++)for(var ii=best.i0;ii<=best.i1;ii++)g[jj][ii]=false;
  }
  return out;
}
function drawMap(){
  var c=cfg(),box=$('boards');box.innerHTML='';buildSizes();
  var W=Math.max(260,Math.min(620,(box.clientWidth||620)-8)),sc=W/c.bw,H=Math.round(c.bh*sc),t=c.trim;
  var gsp=22/sc,pat='';
  if(c.tex)pat=c.tex==='h'?'<line x1="0" y1="'+(gsp/2)+'" x2="'+gsp+'" y2="'+(gsp/2)+'"/>':'<line x1="'+(gsp/2)+'" y1="0" x2="'+(gsp/2)+'" y2="'+gsp+'"/>';
  LAY.boards.forEach(function(b,bi){
    var svg='<svg data-b="'+bi+'" width="'+W+'" height="'+H+'" viewBox="0 0 '+c.bw+' '+c.bh+'" style="background:#f8fafc;border:2px solid #94a3b8;border-radius:6px;touch-action:none;display:block">';
    if(c.tex)svg+='<defs><pattern id="tx'+bi+'" width="'+gsp+'" height="'+gsp+'" patternUnits="userSpaceOnUse"><g stroke="#7c5a2e" stroke-width="'+(1.4/sc)+'" opacity=".38">'+pat+'</g></pattern></defs>';
    svg+='<rect x="'+t+'" y="'+t+'" width="'+(c.bw-2*t)+'" height="'+(c.bh-2*t)+'" fill="'+(c.tex?'url(#tx'+bi+')':'none')+'" fill-opacity=".5" stroke="#94a3b8" stroke-dasharray="'+(8/sc)+' '+(6/sc)+'" stroke-width="'+(1.5/sc)+'"/>';
    var fr=freeRects(b,c),freeA=0;
    fr.forEach(function(f){freeA+=f.w*f.h;
      svg+='<rect x="'+f.x+'" y="'+f.y+'" width="'+f.w+'" height="'+f.h+'" fill="#fff" fill-opacity=".55" stroke="#64748b" stroke-width="'+(1.5/sc)+'" stroke-dasharray="'+(4/sc)+' '+(4/sc)+'" style="pointer-events:none"/>';
      if(f.w*sc>58&&f.h*sc>16)svg+='<text x="'+(f.x+f.w/2)+'" y="'+(f.y+f.h/2)+'" font-size="'+Math.min(12/sc,f.h*0.4)+'" text-anchor="middle" dominant-baseline="middle" fill="#475569" font-style="italic" style="pointer-events:none">qalıq '+f.w+'×'+f.h+'</text>';});
    var used=0;
    b.pieces.forEach(function(p,pi){used+=p.w*p.h;
      var fs=Math.min(13/sc,p.w*0.45,p.h*0.45);
      svg+='<g data-pi="'+pi+'" data-b="'+bi+'" transform="translate('+p.x+','+p.y+')" style="cursor:grab"><rect width="'+p.w+'" height="'+p.h+'" fill="'+colorOf(p)+'" stroke="#1e3a8a" stroke-width="'+(2/sc)+'"/>';
      if(c.tex)svg+='<rect width="'+p.w+'" height="'+p.h+'" fill="url(#tx'+bi+')" style="pointer-events:none"/>';
      if(p.w*sc>16&&p.h*sc>12)svg+='<text x="'+(p.w/2)+'" y="'+(p.h/2)+'" font-size="'+fs+'" text-anchor="middle" dominant-baseline="middle" fill="#0f172a" style="pointer-events:none">'+p.n+(p.r?'↻':'')+'</text>';
      if(p.w*sc>70&&p.h*sc>34)svg+='<text x="'+(p.w/2)+'" y="'+(p.h/2+fs*1.2)+'" font-size="'+(fs*0.7)+'" text-anchor="middle" dominant-baseline="middle" fill="#334155" style="pointer-events:none">'+p.w+'×'+p.h+'</text>';
      svg+='</g>';});
    svg+='</svg>';
    var cap='<figcaption><b>Lövhə '+(bi+1)+'</b> · '+b.pieces.length+' parça · istifadə '+Math.round(used/(c.bw*c.bh)*100)+'%</figcaption>';
    var ql=fr.length?'<div style="font-size:12px;color:#475569;margin-top:4px"><b>Qalıqlar:</b> '+fr.map(function(f){return f.w+'×'+f.h}).join(' · ')+' <span class="muted">(cəmi '+(freeA/1e6).toFixed(2)+' m²)</span></div>':'<div style="font-size:12px;color:#475569;margin-top:4px"><b>Qalıq yoxdur</b></div>';
    var f=document.createElement('figure');f.innerHTML=cap+svg+ql;box.appendChild(f);
  });
  var lg=$('legend');if(lg){var ks=Object.keys(SZ).sort(function(a,b){return SZ[a]-SZ[b]}),cnt={};
    LAY.boards.forEach(function(b){b.pieces.forEach(function(p){var k=szKey(p);cnt[k]=(cnt[k]||0)+1;});});
    lg.innerHTML=ks.map(function(k){return '<span style="display:inline-flex;align-items:center;gap:5px;margin:0 12px 4px 0;font-size:12px"><i style="width:14px;height:14px;border:1px solid #1e3a8a;background:'+COLORS[SZ[k]%COLORS.length]+';display:inline-block"></i>'+k.replace('x','×')+' <b>('+cnt[k]+')</b></span>'}).join('');}
  var w=$('mapwarn');
  if(LAY.bad.length){w.style.display='block';w.textContent='Diqqət: '+LAY.bad.join(', ')+' №-li parça lövhənin işçi sahəsindən böyükdür, xəritəyə düşmür. Ölçünü, kənar təmizləməni və ya lövhə ölçüsünü yoxlayın.';}else w.style.display='none';
  $('manualtag').style.display=LAY.manual?'inline-block':'none';
  return LAY.boards.length;
}
/* sürüşdürmə */
var drag=null;
function toSvg(svg,e){var pt=svg.createSVGPoint();pt.x=e.clientX;pt.y=e.clientY;return pt.matrixTransform(svg.getScreenCTM().inverse());}
function snapVal(v,cands,thr){var best=v,bd=thr+1;cands.forEach(function(cv){var d=Math.abs(cv-v);if(d<bd){bd=d;best=cv;}});return bd<=thr?best:v;}
$('boards').addEventListener('pointerdown',function(e){
  var g=e.target.closest('[data-pi]');if(!g||e.button>0)return;
  var bi=+g.dataset.b,p=LAY.boards[bi].pieces[+g.dataset.pi],svg=g.ownerSVGElement,pt=toSvg(svg,e);
  drag={b:LAY.boards[bi],p:p,svg:svg,g:g,ox:pt.x-p.x,oy:pt.y-p.y,sx:p.x,sy:p.y,nx:p.x,ny:p.y,moved:false,bad:false};
  e.preventDefault();
});
window.addEventListener('pointermove',function(e){
  if(!drag)return;var c=cfg(),pt=toSvg(drag.svg,e),p=drag.p,t=c.trim,kf=c.kerf,thr=14/(drag.svg.clientWidth/c.bw);
  var nx=pt.x-drag.ox,ny=pt.y-drag.oy;
  if(Math.abs(nx-drag.sx)+Math.abs(ny-drag.sy)>3/(drag.svg.clientWidth/c.bw))drag.moved=true;
  var xc=[t,c.bw-t-p.w],yc=[t,c.bh-t-p.h];
  drag.b.pieces.forEach(function(o){if(o===p)return;xc.push(o.x+o.w+kf,o.x-kf-p.w,o.x,o.x+o.w-p.w);yc.push(o.y+o.h+kf,o.y-kf-p.h,o.y,o.y+o.h-p.h);});
  nx=Math.round(snapVal(nx,xc,thr));ny=Math.round(snapVal(ny,yc,thr));
  nx=Math.max(t,Math.min(c.bw-t-p.w,nx));ny=Math.max(t,Math.min(c.bh-t-p.h,ny));
  drag.nx=nx;drag.ny=ny;drag.bad=collides(drag.b,p,nx,ny,p.w,p.h,kf);
  drag.g.setAttribute('transform','translate('+nx+','+ny+')');
  var r=drag.g.firstChild;r.setAttribute('stroke',drag.bad?'#dc2626':'#1e3a8a');r.setAttribute('fill',drag.bad?'#fecaca':colorOf(p));
});
window.addEventListener('pointerup',function(){
  if(!drag)return;var d=drag;drag=null;
  if(d.moved){
    if(d.bad){var m=$('vmsg');m.style.color='#b91c1c';m.textContent='Parçalar üst-üstə düşür, əvvəlki yerinə qaytarıldı.';}
    else if(d.nx!==d.sx||d.ny!==d.sy){d.p.x=d.nx;d.p.y=d.ny;LAY.manual=true;}
    drawMap();save();
  }
});
$('boards').addEventListener('dblclick',function(e){
  var g=e.target.closest('[data-pi]');if(!g)return;var c=cfg();
  if(!c.rot){var m=$('vmsg');m.style.color='#b91c1c';m.textContent='Çevirmək üçün "Parçaları çevirməyə icazə ver" xanasını işarələyin.';return;}
  var b=LAY.boards[+g.dataset.b],p=b.pieces[+g.dataset.pi];
  if(p.x+p.h>c.bw-c.trim||p.y+p.w>c.bh-c.trim||collides(b,p,p.x,p.y,p.h,p.w,c.kerf)){var m2=$('vmsg');m2.style.color='#b91c1c';m2.textContent='Çevirmək üçün yer yoxdur.';return;}
  var w=p.w;p.w=p.h;p.h=w;p.r=p.r?0:1;LAY.manual=true;drawMap();save();
});
function relayout(){syncLayout(true);drawMap();$('sL').textContent=LAY.boards.length;save();}
$('relay').onclick=function(){if(LAY.manual&&!confirm('Əl ilə edilən düzəlişlər silinsin və avtomatik yerləşdirilsin?'))return;relayout();};
['tex','texdir'].forEach(function(id){$(id).addEventListener('change',function(){drawMap();save();});});
['kerf','trim','yon','rot'].forEach(function(id){$(id).onchange=function(){if(LAY.manual&&!confirm('Əl ilə düzəlişlər silinib avtomatik yenidən yerləşdirilsin?')){return;}relayout();};});

function render(){
  var tb=$('tb');tb.innerHTML='';
  rows.forEach(function(r,i){
    var tr=document.createElement('tr');
    var h='<td>'+(i+1)+'</td>';
    if(TYPE=='laminant')h+='<td class="muted" style="font-size:13px">'+esc(r.mad||'—')+'</td>';
    h+='<td><input type="number" inputmode="numeric" data-i="'+i+'" data-f="en" value="'+r.en+'" style="width:80px"></td><td><input type="number" inputmode="numeric" data-i="'+i+'" data-f="uz" value="'+r.uz+'" style="width:80px"></td><td><input type="number" inputmode="numeric" data-i="'+i+'" data-f="mq" value="'+r.mq+'" style="width:64px"></td>';
    if(TYPE=='laminant')h+='<td><span class="bd">'+['q1','q2','u1','u2'].map(function(e){return '<button type="button" data-i="'+i+'" data-e="'+e+'" class="'+(r.b[e]?'on':'')+'">'+({q1:'Q1',q2:'Q2',u1:'U1',u2:'U2'})[e]+'</button>'}).join('')+'</span></td>';
    h+='<td><input type="text" data-i="'+i+'" data-f="q" value="'+esc(r.q||'')+'" style="width:130px"></td><td style="white-space:nowrap"><button type="button" class="btn o sm" data-dup="'+i+'" title="Kopyala"><i class="bi bi-files"></i></button> <button type="button" class="btn r sm" data-del="'+i+'"><i class="bi bi-x-lg"></i></button></td>';
    tr.innerHTML=h;tb.appendChild(tr);
  });
  $('empty').style.display=rows.length?'none':'block';
}
$('tb').addEventListener('change',function(e){var t=e.target,i=t.dataset.i;if(i===undefined||!t.dataset.f)return;var f=t.dataset.f;rows[i][f]=(f=='q')?t.value:Math.max(1,parseInt(t.value)||1);refresh(false);});
$('tb').addEventListener('click',function(e){var t=e.target.closest('button');if(!t)return;
  if(t.dataset.del!==undefined){rows.splice(+t.dataset.del,1);structural=true;refresh();}
  else if(t.dataset.dup!==undefined){var r=JSON.parse(JSON.stringify(rows[+t.dataset.dup]));rows.splice(+t.dataset.dup+1,0,r);structural=true;refresh();}
  else if(t.dataset.e){var r=rows[+t.dataset.i];r.b[t.dataset.e]=!r.b[t.dataset.e];refresh();}});

function totals(){var p=0,a=0,m=0;rows.forEach(function(r){p+=r.mq;a+=r.en*r.uz*r.mq/1e6;m+=TYPE=='laminant'?bandMeters(r):0;});return {p:p,a:a,m:m};}
var structural=false;
function refresh(full){
  if(full!==false)render();
  var t=totals();$('sP').textContent=t.p;$('sA').textContent=t.a.toFixed(2);$('sB').textContent=t.m.toFixed(1);$('cnt').textContent=rows.length+' sıra';
  syncLayout(structural);$('sL').textContent=drawMap();structural=false;
  save();
}
function save(){try{localStorage.setItem(KEY,JSON.stringify({rows:rows,mat:$('mat').value,lw:$('lw').value,lh:$('lh').value,kerf:$('kerf').value,trim:$('trim').value,yon:$('yon').value,rot:$('rot').checked,tex:$('tex').checked,texdir:$('texdir').value,lay:LAY.manual?LAY.boards:null,q:$('qeyd').value,t:Date.now()}));$('draftdel').style.display=rows.length?'inline-block':'none';$('draftmsg').textContent=rows.length?'Qaralama avtomatik saxlanır':'';}catch(e){}}

function addRow(){
  var en=parseInt($('en').value),uz=parseInt($('uz').value),mq=parseInt($('mq').value)||1,msg=$('vmsg');
  if(!en||!uz||en<1||uz<1){msg.textContent='En və uzunluğu yazın.';msg.style.color='#b91c1c';(en?$('uz'):$('en')).focus();return;}
  if(en>6000||uz>6000){msg.textContent='Ölçü çox böyükdür (mm ilə yazın).';msg.style.color='#b91c1c';return;}
  if(!+$('mat').value){msg.textContent='Əvvəlcə '+<?= json_encode(mb_strtolower($typeAd)) ?>+' növünü seçin.';msg.style.color='#b91c1c';$('mat').focus();return;}
  var bw=+$('lw').value||2800,bh=+$('lh').value||2070;
  rows.push({mid:+$('mat').value,mad:matName($('mat').value),en:en,uz:uz,mq:Math.max(1,mq),q:$('qn').value.trim(),b:JSON.parse(JSON.stringify(band))});
  msg.style.color='#16a34a';msg.textContent='Əlavə olundu: '+en+' × '+uz+' ('+mq+' ədəd)'+((en>bw||uz>bh)?' · diqqət: lövhədən böyükdür':'');
  $('en').value='';$('uz').value='';$('mq').value=1;$('qn').value='';$('en').focus();refresh();
}
$('add').onclick=addRow;
['en','uz','mq','qn'].forEach(function(id,ix,arr){$(id).addEventListener('keydown',function(e){if(e.key==='Enter'){e.preventDefault();if(id==='mq'||id==='qn')addRow();else $(arr[ix+1]).focus();}});});
$('lw').onchange=$('lh').onchange=function(){if(LAY.manual&&!confirm('Lövhə ölçüsü dəyişdi. Əl ilə düzəlişlər silinib avtomatik yerləşdirilsin?'))return;structural=true;refresh(false)};$('mat').onchange=save;$('qeyd').oninput=save;
$('clear').onclick=function(){if(rows.length&&confirm('Bütün parçalar silinsin?')){rows=[];structural=true;refresh();}};
$('draftdel').onclick=function(){if(confirm('Qaralama və bütün parçalar silinsin?')){rows=[];structural=true;try{localStorage.removeItem(KEY)}catch(e){};refresh();}};
$('send').onclick=function(){
  if(!rows.length){alert('Ən azı bir parça əlavə edin.');return;}
  var t=totals(),miss=rows.filter(function(r){return !r.mid}).length;
  if(miss){alert('Materialı seçilməyən parça var.');return;}
  if(!confirm(rows.length+' sıra, cəmi '+t.p+' parça ('+t.a.toFixed(2)+' m²) hesabatı göndərilsin və tapşırıq bitirilsin?'))return;
  var c=cfg();$('flay').value=JSON.stringify({kerf:c.kerf,trim:c.trim,yon:c.yon,rot:c.rot,tex:c.tex,boards:LAY.boards.map(function(b){return b.pieces.map(function(q){return [q.n,q.x,q.y,q.w,q.h,q.r]})})});$('items').value=JSON.stringify(rows);$('flw').value=$('lw').value;$('flh').value=$('lh').value;
  try{localStorage.removeItem(KEY)}catch(e){}
  $('f').submit();
};
try{var d=JSON.parse(localStorage.getItem(KEY)||'null');if(d&&d.rows&&d.rows.length){rows=d.rows;if(d.mat&&+d.mat)$('mat').value=d.mat;if(d.lw)$('lw').value=d.lw;if(d.lh)$('lh').value=d.lh;if(d.kerf!==undefined)$('kerf').value=d.kerf;if(d.trim!==undefined)$('trim').value=d.trim;if(d.yon)$('yon').value=d.yon;$('rot').checked=!!d.rot;$('tex').checked=!!d.tex;if(d.texdir)$('texdir').value=d.texdir;if(d.lay&&d.lay.length){LAY.boards=d.lay;LAY.manual=true;}$('qeyd').value=d.q||'';$('vmsg').textContent='Yarımçıq qaralama bərpa olundu ('+rows.length+' sıra).';}}catch(e){}
paintBand();refresh();$('en').focus();
})();
</script>
<?php endif; ?>
</body></html>
