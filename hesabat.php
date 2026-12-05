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
    $actor = $pin > 0 ? $pin : st_current($conn, $sid)['uid'];
    if ($actor <= 0) hs_die('Masada usta yoxdur. Monitorda PIN ilə daxil olun.');
} else {
    axca_require_login();
    $actor = (int)$_SESSION['user_id'];
    $isStaff = in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true);
    if (!tk_can_act($conn, $task, $actor, $isStaff)) hs_die('Bu tapşırıq sizə aid deyil.');
}
$users = tk_users($conn);
$typeAd = $type === 'mdf' ? 'MDF' : 'Laminant';

/* ---------- göndər ---------- */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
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
                // köhnə sistemdəki sifariş statusu (varsa) yenilənsin
                $sl = $type . '_hesabat';
                if (d_table($conn, 'order_statuses') && d_col($conn, 'sifarisler', 'status_slug')) {
                    $os = d_one($conn, "SELECT id, slug FROM order_statuses WHERE slug='" . $conn->real_escape_string($sl) . "' LIMIT 1");
                    if ($os) $conn->query("UPDATE sifarisler SET status_slug='" . $conn->real_escape_string($os['slug']) . "'" . (d_col($conn, 'sifarisler', 'status_id') ? ', status_id=' . (int)$os['id'] : '') . " WHERE id=$oid");
                }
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
      <div class="chips"><span class="chip" data-b="2800x2070">2800 × 2070</span><span class="chip" data-b="2750x1830">2750 × 1830</span><span class="chip" data-b="2440x1220">2440 × 1220</span></div>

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

  <div class="card"><h2>Kəsim xəritəsi <span class="muted" style="font-weight:400;font-size:13px">(təxmini, parçalar çevrilmədən yerləşdirilir, kəsik qalınlığı nəzərə alınmır)</span></h2>
    <div id="boards" class="boards"></div><div id="mapwarn" class="warn" style="display:none;margin-top:8px"></div></div>

  <form method="post" id="f" class="card">
    <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="t" value="<?= $tid ?>"><input type="hidden" name="s" value="<?= $sid ?>"><input type="hidden" name="k" value="<?= axca_h($key) ?>">
    <input type="hidden" name="items" id="items"><input type="hidden" name="lw" id="flw"><input type="hidden" name="lh" id="flh">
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
document.querySelectorAll('[data-b]').forEach(function(c){c.onclick=function(){var p=c.dataset.b.split('x');$('lw').value=p[0];$('lh').value=p[1];refresh();};});

/* lövhəyə yerləşdirmə (rəf alqoritmi, çevirmədən) */
function pack(){
  var bw=+$('lw').value||2800,bh=+$('lh').value||2070,list=[],bad=[];
  rows.forEach(function(r,i){ if(r.en>bw||r.uz>bh){bad.push(i+1);return;} for(var k=0;k<r.mq&&list.length<2500;k++)list.push({w:r.en,h:r.uz,n:i+1}); });
  list.sort(function(a,b){return b.h-a.h});
  var boards=[],cur=null;
  function nb(){cur={shelves:[],pieces:[]};boards.push(cur);}
  list.forEach(function(p){
    if(!cur)nb();
    var placed=false;
    for(var pass=0;pass<2&&!placed;pass++){
      for(var s=0;s<cur.shelves.length&&!placed;s++){var sh=cur.shelves[s];
        if(p.h<=sh.h&&sh.x+p.w<=bw){cur.pieces.push({x:sh.x,y:sh.y,w:p.w,h:p.h,n:p.n});sh.x+=p.w;placed=true;}}
      if(placed)break;
      var used=cur.shelves.reduce(function(a,s){return a+s.h},0);
      if(used+p.h<=bh){cur.shelves.push({y:used,h:p.h,x:p.w});cur.pieces.push({x:0,y:used,w:p.w,h:p.h,n:p.n});placed=true;}
      else nb();
    }
  });
  return {boards:boards,bad:bad,bw:bw,bh:bh};
}
var COLORS=['#bfdbfe','#bbf7d0','#fde68a','#fecaca','#e9d5ff','#fbcfe8','#a5f3fc','#fed7aa'];
function drawMap(){
  var m=pack(),box=$('boards');box.innerHTML='';
  m.boards.forEach(function(b,i){
    var W=300,sc=W/m.bw,H=Math.round(m.bh*sc),svg='<svg width="'+W+'" height="'+H+'" viewBox="0 0 '+m.bw+' '+m.bh+'" style="background:#f8fafc;border:2px solid #94a3b8;border-radius:6px">';
    var used=0;b.pieces.forEach(function(p){used+=p.w*p.h;
      svg+='<rect x="'+p.x+'" y="'+p.y+'" width="'+p.w+'" height="'+p.h+'" fill="'+COLORS[(p.n-1)%COLORS.length]+'" stroke="#1e3a8a" stroke-width="'+(3/sc/2)+'"/>';
      if(p.w*sc>16&&p.h*sc>12)svg+='<text x="'+(p.x+p.w/2)+'" y="'+(p.y+p.h/2)+'" font-size="'+(Math.min(12/sc,p.w*0.5,p.h*0.5))+'" text-anchor="middle" dominant-baseline="middle" fill="#0f172a">'+p.n+'</text>';});
    svg+='</svg>';
    var f=document.createElement('figure');f.innerHTML='<figcaption><b>Lövhə '+(i+1)+'</b> · '+b.pieces.length+' parça · istifadə '+Math.round(used/(m.bw*m.bh)*100)+'%</figcaption>'+svg;box.appendChild(f);
  });
  var w=$('mapwarn');
  if(m.bad.length){w.style.display='block';w.textContent='Diqqət: '+m.bad.join(', ')+' №-li parça lövhədən böyükdür, xəritəyə düşmür. Ölçünü yoxlayın.';}else w.style.display='none';
  return m.boards.length;
}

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
  if(t.dataset.del!==undefined){rows.splice(+t.dataset.del,1);refresh();}
  else if(t.dataset.dup!==undefined){var r=JSON.parse(JSON.stringify(rows[+t.dataset.dup]));rows.splice(+t.dataset.dup+1,0,r);refresh();}
  else if(t.dataset.e){var r=rows[+t.dataset.i];r.b[t.dataset.e]=!r.b[t.dataset.e];refresh();}});

function totals(){var p=0,a=0,m=0;rows.forEach(function(r){p+=r.mq;a+=r.en*r.uz*r.mq/1e6;m+=TYPE=='laminant'?bandMeters(r):0;});return {p:p,a:a,m:m};}
function refresh(full){
  if(full!==false)render();
  var t=totals();$('sP').textContent=t.p;$('sA').textContent=t.a.toFixed(2);$('sB').textContent=t.m.toFixed(1);$('cnt').textContent=rows.length+' sıra';
  $('sL').textContent=rows.length?drawMap():(drawMap(),0);
  save();
}
function save(){try{localStorage.setItem(KEY,JSON.stringify({rows:rows,mat:$('mat').value,lw:$('lw').value,lh:$('lh').value,q:$('qeyd').value,t:Date.now()}));$('draftdel').style.display=rows.length?'inline-block':'none';$('draftmsg').textContent=rows.length?'Qaralama avtomatik saxlanır':'';}catch(e){}}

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
$('lw').onchange=$('lh').onchange=function(){refresh(false)};$('mat').onchange=save;$('qeyd').oninput=save;
$('clear').onclick=function(){if(rows.length&&confirm('Bütün parçalar silinsin?')){rows=[];refresh();}};
$('draftdel').onclick=function(){if(confirm('Qaralama və bütün parçalar silinsin?')){rows=[];try{localStorage.removeItem(KEY)}catch(e){};refresh();}};
$('send').onclick=function(){
  if(!rows.length){alert('Ən azı bir parça əlavə edin.');return;}
  var t=totals(),miss=rows.filter(function(r){return !r.mid}).length;
  if(miss){alert('Materialı seçilməyən parça var.');return;}
  if(!confirm(rows.length+' sıra, cəmi '+t.p+' parça ('+t.a.toFixed(2)+' m²) hesabatı göndərilsin və tapşırıq bitirilsin?'))return;
  $('items').value=JSON.stringify(rows);$('flw').value=$('lw').value;$('flh').value=$('lh').value;
  try{localStorage.removeItem(KEY)}catch(e){}
  $('f').submit();
};
try{var d=JSON.parse(localStorage.getItem(KEY)||'null');if(d&&d.rows&&d.rows.length){rows=d.rows;if(d.mat&&+d.mat)$('mat').value=d.mat;if(d.lw)$('lw').value=d.lw;if(d.lh)$('lh').value=d.lh;$('qeyd').value=d.q||'';$('vmsg').textContent='Yarımçıq qaralama bərpa olundu ('+rows.length+' sıra).';}}catch(e){}
paintBand();refresh();$('en').focus();
})();
</script>
<?php endif; ?>
</body></html>
