<?php
/**
 * kenar_hesabat.php - kənar (outsource) sifariş hesabatı: CNC / şüşə / membran.
 * Detallar + təchizatçı yazılır, "sexdən sürücüyə detal verilməlidir?" seçilir.
 * Göndərəndə: təchizatçıya WhatsApp mesajı (təsdiq linki ilə) hazırlanır, tapşırıq bitir,
 * lazımsa sürücüyə "apar" işi düşür. Giriş hesabat.php ilə eynidir (monitor və ya giriş etmiş istifadəçi).
 */
require_once __DIR__ . '/inc/auth_guard.php';
axca_guard_session();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/tasks_lib.php';
require_once __DIR__ . '/inc/kenar_lib.php';

$tid = (int)($_GET['t'] ?? ($_POST['t'] ?? 0));
$sid = (int)($_GET['s'] ?? ($_POST['s'] ?? 0)); $key = (string)($_GET['k'] ?? ($_POST['k'] ?? ''));
function kh_die(string $m): void { http_response_code(403); echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><body style="font-family:system-ui;background:#0f172a;color:#fff;display:grid;place-items:center;height:100vh;text-align:center"><div><h2>' . htmlspecialchars($m) . '</h2></div></body>'; exit; }
tk_ensure($conn); kn_ensure($conn);
$task = d_one($conn, "SELECT t.*, s.sifaris_id AS kod, s.musteri_adi, s.aciqlama AS sq, COALESCE(NULLIF(s.custom_product_name,''), '') AS pname FROM sifaris_tapshiriq t JOIN sifarisler s ON s.id=t.sifaris_id WHERE t.id=$tid");
if (!$task) kh_die('Tapşırıq tapılmadı.');
$type = kn_type_of((string)$task['nov']);
if ($type === '') kh_die('Bu tapşırıq üçün kənar sifariş formu yoxdur.');
$T = kn_types()[$type];

$actor = 0; $back = 'tapshiriqlar.php'; $kiosk = false; $by = '';
if ($key !== '') {
    $st = st_all($conn)[$sid] ?? null;
    if (!$st || !(int)$st['aktiv'] || !hash_equals((string)$st['token'], $key) || (int)$task['stansiya_id'] !== $sid) kh_die('Bu link etibarsızdır.');
    $kiosk = true; $back = 'stansiya.php?s=' . $sid . '&k=' . urlencode($key);
    $pin = !empty($_SESSION['st_pin'][$sid]) && time() - (int)$_SESSION['st_pin'][$sid]['t'] < 36000 ? (int)$_SESSION['st_pin'][$sid]['u'] : 0;
    $actor = $pin > 0 ? $pin : (int)st_current($conn, $sid)['uid'];
    if ($actor <= 0) kh_die('Masada usta yoxdur. Monitorda PIN ilə daxil olun.');
} else {
    axca_require_login();
    $actor = (int)$_SESSION['user_id'];
    $isStaff = in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true);
    if (!tk_can_act($conn, $task, $actor, $isStaff)) kh_die('Bu tapşırıq sizə aid deyil.');
}
$by = (string)(d_one($conn, "SELECT login FROM users WHERE id=$actor")['login'] ?? '');
$readonly = !in_array($task['status'], ['aktiv', 'icrada'], true);
$err = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $err = 'Sessiya yenilənib, səhifəni yeniləyib yenidən göndərin.';
    elseif ($readonly) $err = 'Bu tapşırıq artıq bitib və ya hələ sırası çatmayıb.';
    else {
        $parts = [];
        foreach ((array)($_POST['p_en'] ?? []) as $i => $en) $parts[] = ['en' => $en, 'uz' => ($_POST['p_uz'][$i] ?? 0), 'mq' => ($_POST['p_mq'][$i] ?? 1), 'q' => ($_POST['p_q'][$i] ?? '')];
        $sup = trim((string)($_POST['sup_new'] ?? '')) !== '' ? (string)$_POST['sup_new'] : (string)($_POST['sup'] ?? '');
        $tel = (string)($_POST['tel'] ?? '');
        if (($_POST['sexden'] ?? '') === '') $err = 'Sexdən sürücüyə detal verilməlidirmi? Bəli və ya xeyr seçin.';
        else {
            [$ok, $m, $kid] = kn_create($conn, (int)$task['sifaris_id'], $tid, $type, $sup, $tel, (string)($_POST['aciqlama'] ?? ''), $parts, max(0, min(2, (int)($_POST['sexden'] ?? 0))), $by);
            if (!$ok) $err = $m;
            else {
                if ($task['status'] === 'aktiv') tk_action($conn, $tid, 'start', $actor, true);
                tk_action($conn, $tid, 'finish', $actor, true);
                $_SESSION['kh_msg'] = $m;
                header('Location: kenar_hesabat.php?t=' . $tid . ($kiosk ? '&s=' . $sid . '&k=' . urlencode($key) : '') . '&done=' . $kid); exit;
            }
        }
    }
}

$doneId = (int)($_GET['done'] ?? 0);
$done = $doneId > 0 ? d_one($conn, "SELECT * FROM kenar_is WHERE id=$doneId AND tapshiriq_id=$tid") : null;
$sups = kn_suppliers($conn);
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
?><!DOCTYPE html>
<html lang="az"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= $h($T[0]) ?> sifarişi</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#eef2f7;color:#0f172a;font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;font-size:16px}
.top{display:flex;gap:12px;align-items:center;flex-wrap:wrap;padding:12px 18px;background:#0f172a;color:#fff}.top h1{margin:0;font-size:20px}.top a{color:#cbd5e1;text-decoration:none}
.wrap{max-width:900px;margin:0 auto;padding:16px 16px 40px;display:grid;gap:14px}.card{background:#fff;border:1px solid #dbe3ee;border-radius:14px;padding:16px}
.card h2{margin:0 0 10px;font-size:17px}label.l{display:block;font-size:13px;font-weight:700;color:#475569;margin:10px 0 4px}
input,select,textarea{width:100%;font:inherit;padding:11px 12px;border:1px solid #cbd5e1;border-radius:10px;background:#fff}
.btn{display:inline-flex;align-items:center;gap:8px;border:0;border-radius:12px;padding:13px 20px;font:inherit;font-weight:800;cursor:pointer;text-decoration:none;color:#fff;background:#2563eb}
.btn.g{background:#16a34a}.btn.o{background:#fff;color:#0f172a;border:1px solid #cbd5e1}.btn.sm{padding:7px 12px;font-size:14px}.btn.wa{background:#25d366;color:#053b1a;font-size:19px;padding:16px 26px}
.err{background:#fdecea;color:#7f1d1d;border:1px solid #f5b5b0;padding:12px;border-radius:10px;font-weight:600}.muted{color:#64748b}
table{width:100%;border-collapse:collapse}td,th{padding:4px;text-align:left}th{font-size:12px;color:#64748b}
.yn{display:grid;grid-template-columns:1fr 1fr;gap:10px}.yn label{border:2px solid #cbd5e1;border-radius:12px;padding:12px;font-weight:700;cursor:pointer;display:flex;gap:8px;align-items:flex-start}
.yn input{width:auto;margin-top:3px}.yn label:has(input:checked){border-color:#2563eb;background:#eff6ff}
</style></head><body>
<div class="top"><a href="<?= $h($back) ?>">← Geri</a><h1><?= $h($T[0]) ?> · kənar sifariş · sifariş <?= $h($task['kod']) ?></h1></div>
<div class="wrap">
<?php if ($done): $wa = kn_wa_url($conn, $done); $msg = kn_message($conn, $done); ?>
  <div class="card" style="border-color:#16a34a"><h2 style="color:#166534">✔ Hesabat qəbul edildi, tapşırıq bitdi</h2>
    <?php if (!empty($_SESSION['kh_msg'])) { echo '<div class="muted">' . $h($_SESSION['kh_msg']) . '</div>'; unset($_SESSION['kh_msg']); } ?>
    <p>İndi mesajı <b><?= $h($done['tedarukcu']) ?></b> təchizatçısına WhatsApp ilə göndərin. Mesajda təsdiq / hazırdır linki var: təchizatçı hazır olanda həmin linkdə düyməni basanda sizə bildiriş gəlir və sürücüyə iş düşür.</p>
    <?php if (trim((string)$done['telefon']) === ''): ?><div class="err" style="margin-bottom:10px">Təchizatçının nömrəsi yazılmayıb. WhatsApp açılanda nömrəni özünüz seçin.</div><?php endif; ?>
    <p><a class="btn wa" href="<?= $h($wa) ?>" target="_blank" rel="noopener">WhatsApp-da göndər</a></p>
    <label class="l">Mesajın mətni (kopyalaya bilərsiniz)</label><textarea rows="9" readonly onclick="this.select()"><?= $h($msg) ?></textarea>
    <p style="margin-top:12px"><a class="btn o" href="<?= $h($back) ?>">Tapşırıqlara qayıt</a></p></div>
<?php elseif ($readonly): ?>
  <div class="card">Bu tapşırıq <?= $task['status'] === 'bitdi' ? 'artıq bitib' : 'hələ aktiv deyil' ?>. <a href="kenar_isler.php">Kənar sifarişlərə bax</a></div>
<?php else: ?>
  <?php if ($err !== ''): ?><div class="err"><?= $h($err) ?></div><?php endif; ?>
  <form method="post" class="wrap" style="padding:0">
    <input type="hidden" name="csrf" value="<?= $h(axca_csrf()) ?>"><input type="hidden" name="t" value="<?= $tid ?>"><input type="hidden" name="s" value="<?= $sid ?>"><input type="hidden" name="k" value="<?= $h($key) ?>">
    <div class="card"><b style="font-size:18px"><?= $h($task['pname'] !== '' ? $task['pname'] : 'Sifariş ' . $task['kod']) ?></b> <span class="muted"><?= $h($task['musteri_adi']) ?></span>
      <?php if (trim((string)$task['sq']) !== ''): ?><div style="white-space:pre-wrap;margin-top:6px" class="muted"><?= $h(trim((string)$task['sq'])) ?></div><?php endif; ?></div>
    <div class="card"><h2>1. Təchizatçı</h2>
      <label class="l">Siyahıdan seçin</label>
      <select name="sup" id="sup"><option value="">— seçin —</option><?php foreach ($sups as $s): ?><option value="<?= $h($s['ad']) ?>" data-tel="<?= $h($s['tel']) ?>" <?= ($_POST['sup'] ?? '') === $s['ad'] ? 'selected' : '' ?>><?= $h($s['ad']) ?></option><?php endforeach; ?></select>
      <label class="l">Və ya yeni təchizatçı adı</label><input name="sup_new" value="<?= $h($_POST['sup_new'] ?? '') ?>" maxlength="120" placeholder="yeni ad (siyahıya əlavə olunacaq)">
      <label class="l">WhatsApp nömrəsi (məs. 050 123 45 67)</label><input name="tel" id="tel" inputmode="tel" value="<?= $h($_POST['tel'] ?? '') ?>" maxlength="40">
    </div>
    <div class="card"><h2>2. Nə sifariş olunur</h2>
      <label class="l">Açıqlama (material, qalınlıq, rəng, emal, məhsul)</label>
      <textarea name="aciqlama" rows="3" maxlength="2000" placeholder="məs: 6 mm şüşə, şəffaf, kənarları cilalı"><?= $h($_POST['aciqlama'] ?? '') ?></textarea>
      <label class="l">Detallar (ölçülər mm)</label>
      <table><thead><tr><th>En</th><th>Uzunluq</th><th>Say</th><th>Qeyd (məs. deşik, forma)</th><th></th></tr></thead><tbody id="pb"></tbody></table>
      <button class="btn o sm" type="button" id="addp" style="margin-top:8px">+ Detal əlavə et</button>
    </div>
    <div class="card"><h2>3. Sexdən sürücüyə detal verilməlidirmi?</h2>
      <div class="yn">
        <label><input type="radio" name="sexden" value="1" <?= ($_POST['sexden'] ?? '') === '1' ? 'checked' : '' ?>><span>Bəli, dərhal. Sexdən detal götürüb təchizatçıya aparmaq lazımdır<br><small class="muted">Sürücüyə "apar" işi dərhal düşəcək</small></span></label>
        <label><input type="radio" name="sexden" value="2" <?= ($_POST['sexden'] ?? '') === '2' ? 'checked' : '' ?>><span>Bəli, amma təchizatçı təsdiqləyəndən sonra<br><small class="muted">Təchizatçı təsdiqləyəndə sürücüyə "apar" işi düşəcək, aparılandan sonra təchizatçı hazırlamağa başlayır</small></span></label>
        <label><input type="radio" name="sexden" value="0" <?= ($_POST['sexden'] ?? '') === '0' ? 'checked' : '' ?>><span>Xeyr. Təchizatçı özü hazırlayır<br><small class="muted">Hazır olanda sürücüyə "götür" işi düşəcək</small></span></label>
      </div></div>
    <div class="card"><button class="btn g" type="submit">Göndər və tapşırığı bitir</button></div>
  </form>
  <script>
  (function(){
    var pb=document.getElementById('pb');
    function row(v){v=v||{};var tr=document.createElement('tr');tr.innerHTML='<td><input type="number" name="p_en[]" min="0" inputmode="numeric" value="'+(v.en||'')+'"></td><td><input type="number" name="p_uz[]" min="0" inputmode="numeric" value="'+(v.uz||'')+'"></td><td style="width:80px"><input type="number" name="p_mq[]" min="1" inputmode="numeric" value="'+(v.mq||1)+'"></td><td><input name="p_q[]" maxlength="255" value="'+(v.q||'').replace(/"/g,'&quot;')+'"></td><td><button type="button" class="btn o sm" title="Sil">✕</button></td>';
      tr.querySelector('button').onclick=function(){tr.remove();};pb.appendChild(tr);}
    document.getElementById('addp').onclick=function(){row();};
    var old=<?= json_encode(array_map(null, (array)($_POST['p_en'] ?? []), (array)($_POST['p_uz'] ?? []), (array)($_POST['p_mq'] ?? []), (array)($_POST['p_q'] ?? []))) ?>;
    if(old.length)old.forEach(function(o){row({en:o[0],uz:o[1],mq:o[2],q:o[3]});});else row();
    var sup=document.getElementById('sup'),tel=document.getElementById('tel');
    sup.onchange=function(){var o=sup.options[sup.selectedIndex];if(o&&o.dataset.tel&&!tel.value)tel.value=o.dataset.tel;};
  })();
  </script>
<?php endif; ?>
</div></body></html>
