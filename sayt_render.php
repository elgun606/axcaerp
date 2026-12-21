<?php
/**
 * sayt_render.php - axca.az saytının məhsul şəkilləri: şablonları işarələ -> AI interyer renderi (OpenAI) -> təsdiqlə -> saytda əsas şəkil.
 * Yalnız buradan əl ilə vurulanlar render olunur.
 */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/sayt_render_lib.php';

sr_ensure($conn);
$who = (string)($_SESSION['login'] ?? '');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $ajax = ($_POST['ajax'] ?? '') === '1';
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) {
        if ($ajax) { header('Content-Type: application/json; charset=utf-8'); echo json_encode(['ok' => false, 'msg' => 'Sessiya yenilənib, səhifəni yeniləyin.'], JSON_UNESCAPED_UNICODE); exit; }
        header('Location: sayt_render.php?m=csrf'); exit;
    }
    $do = (string)($_POST['do'] ?? '');
    if ($do === 'render') {
        @set_time_limit(240); ignore_user_abort(true);
        $k = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_POST['k'] ?? ''));
        $r = sr_render($conn, $k, sr_variant((string)($_POST['v'] ?? (($_POST['open'] ?? '1') === '1' ? 'aciq' : 'bagli'))), (string)($_POST['istek'] ?? ''), (string)($_POST['q'] ?? 'max'), trim((string)($_POST['model'] ?? '')), $who);
        header('Content-Type: application/json; charset=utf-8'); echo json_encode($r, JSON_UNESCAPED_UNICODE); exit;
    }
    if (in_array($do, ['aktiv', 'redd', 'gotur', 'sil'], true)) sr_set($conn, (int)($_POST['id'] ?? 0), $do);
    if ($do === 'katalog') sr_catalog(true);
    $back = 'sayt_render.php' . (!empty($_POST['back']) && preg_match('/^[\w=&%.\-]*$/', (string)$_POST['back']) ? '?' . $_POST['back'] : '');
    header('Location: ' . $back . (!empty($_POST['k']) ? '#k-' . rawurlencode((string)$_POST['k']) : '')); exit;
}

$models = sr_catalog();
$info = ar_info();
$rows = d_rows($conn, "SELECT id, k, fayl, st, qapi, istek, model, kim, yaradildi FROM sayt_render WHERE st IN ('hazir','aktiv') ORDER BY id DESC");
$by = []; foreach ($rows as $r) $by[$r['k']][] = $r;
$cnt = ['hazir' => 0, 'aktiv' => 0]; foreach ($rows as $r) $cnt[$r['st']]++;
$cats = []; foreach ($models as $m) $cats[$m['g']] = $m['gn'];
$g = (string)($_GET['g'] ?? ''); $f = (string)($_GET['f'] ?? ''); $q = trim((string)($_GET['q'] ?? ''));
$list = array_values(array_filter($models, function ($m) use ($g, $f, $q, $by) {
    if ($g !== '' && $m['g'] !== $g) return false;
    if ($q !== '' && mb_stripos($m['n'] . ' ' . $m['k'], $q) === false) return false;
    $st = array_column($by[$m['k']] ?? [], 'st');
    if ($f === 'yox' && $st) return false;
    if ($f === 'hazir' && !in_array('hazir', $st, true)) return false;
    if ($f === 'aktiv' && !in_array('aktiv', $st, true)) return false;
    return true;
}));
$back = http_build_query(array_filter(['g' => $g, 'f' => $f, 'q' => $q]));
$site = sr_site();
$csrf = axca_csrf();
$defModel = ar_cfg('OPENAI_IMAGE_MODEL', '');

axca_layout_start('Sayt şəkilləri (AI render)', 'saytrender');
?>
<style>
.sr-bar{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.sr-bar select,.sr-bar input[type=text],.sr-bar input[type=search]{padding:8px 10px;border:1px solid #d6dbe3;border-radius:8px;font:inherit}
.sr-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(380px,1fr));gap:12px;margin-top:12px}
.sr-c{background:#fff;border:1px solid #e3e7ee;border-radius:12px;padding:10px;position:relative}
.sr-c.sel{outline:3px solid #2563eb}
.sr-c h4{margin:0 0 6px;font-size:15px;display:flex;gap:8px;align-items:center}
.sr-c h4 input{width:20px;height:20px;flex:none}
.sr-c .gn{font-size:12px;color:#64748b;margin:-4px 0 8px 28px}
.sr-pics{display:grid;grid-template-columns:1fr 1fr 1fr;gap:6px}
.sr-pics figure.none{flex-direction:column}.sr-pics figure.none img{position:absolute;inset:0}
.sr-slot{min-width:0}.sr-slot .sr-act{margin-top:5px;gap:4px}.sr-slot .sr-act .btn{padding:4px 7px;font-size:12px}
.sr-pics figure{margin:0;position:relative;aspect-ratio:1/1;background:#f1efe9;border-radius:8px;overflow:hidden}
.sr-pics img{width:100%;height:100%;object-fit:cover;display:block;cursor:zoom-in}
.sr-pics figcaption{position:absolute;left:6px;top:6px;background:rgba(15,23,42,.75);color:#fff;font-size:11px;padding:2px 7px;border-radius:20px}
.sr-pics figcaption.ok{background:#16a34a}.sr-pics figcaption.wait{background:#d97706}
.sr-pics .none{display:flex;align-items:center;justify-content:center;color:#94a3b8;font-size:13px;text-align:center;padding:10px}
.sr-act{display:flex;gap:6px;flex-wrap:wrap;margin-top:8px}
.sr-act form{margin:0}.sr-act .btn{padding:6px 10px;font-size:13px}
.sr-more{display:flex;gap:6px;margin-top:6px;flex-wrap:wrap}
.sr-more img{width:54px;height:54px;object-fit:cover;border-radius:6px;cursor:pointer;border:2px solid transparent}
.sr-st{font-size:12px;margin-top:6px;min-height:16px}
.sr-st.err{color:#dc2626}.sr-st.run{color:#2563eb}
.sr-run{position:sticky;bottom:0;z-index:5;background:#0f172a;color:#fff;border-radius:12px;padding:10px 14px;margin-top:12px;display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.sr-run .btn{background:#2563eb;color:#fff;border:0}
.sr-run label{display:flex;gap:6px;align-items:center;font-size:14px}
.sr-run input[type=text],.sr-run select{padding:7px 9px;border-radius:8px;border:0;font:inherit}
.sr-zoom{position:fixed;inset:0;background:rgba(0,0,0,.85);display:none;align-items:center;justify-content:center;z-index:50;cursor:zoom-out}
.sr-zoom img{max-width:94vw;max-height:94vh;border-radius:8px}
.sr-key{padding:10px 12px;border-radius:10px;margin:10px 0;font-size:14px}
.sr-key.no{background:#fef2f2;color:#991b1b;border:1px solid #fecaca}.sr-key.yes{background:#f0fdf4;color:#166534;border:1px solid #bbf7d0}
</style>

<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap"><h1 style="margin:0">Sayt şəkilləri (AI render)</h1>
<a class="btn ghost" href="<?= axca_h($site) ?>" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> axca.az</a></div>
<div class="muted" style="margin:6px 0 4px;font-size:14px">Şablonları işarələyin və <b>Render et</b> vurun: saytdakı 3D şəkil OpenAI-yə gedir, mebel eyni qalır, otaq, kitablar və aksesuarlar əlavə olunur. Nəticəyə baxıb <b>Saytda göstər</b> vurduqda axca.az-da kataloqdakı əsas şəkil dəyişir (10 dəqiqəyə qədər). Yalnız buradan əl ilə vurulanlar render olunur, müştərinin dəyişiklikləri yox. Rəng variantları və dizayn ekranı 3D olaraq qalır.</div>
<?php if (($_GET['m'] ?? '') === 'csrf'): ?><div class="sr-key no">Sessiya yenilənib, yenidən cəhd edin.</div><?php endif; ?>
<?php if (empty($info['openai'])): ?>
<div class="sr-key no"><b>OpenAI açarı serverdə yoxdur.</b> GitHub-da <b>elgun606/axcaerp</b> → Settings → Secrets and variables → Actions → <b>OPENAI_API_KEY</b> əlavə edin (axca.az-dakı ilə eyni açar), sonra Actions-da «Deploy to hosting» işini yenidən işlədin. Açarı çata yazmayın, yalnız GitHub Secrets-ə daxil edin.</div>
<?php else: ?>
<div class="sr-key yes"><i class="bi bi-check-circle"></i> OpenAI açarı serverdədir. Bir render təxminən $0.07 (yüksək keyfiyyət), OpenAI hesabınızdan çıxılır. Hər şablon üçün 6 şəkil: <b>təmiz fon</b> (yalnız mebel, otaqsız — kursor kartda olmayanda görünən əsas şəkil), qapılar bağlı (kursorla üstünə gələndə), açıq və 3 başqa rəngdə.</div>
<?php endif; ?>
<?php if (!$models): ?><div class="sr-key no">Saytın kataloqu oxunmadı (<?= axca_h($site) ?>/api/katalog.php). <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= axca_h($csrf) ?>"><input type="hidden" name="do" value="katalog"><button class="btn ghost" type="submit">Yenidən yoxla</button></form></div><?php endif; ?>

<form class="sr-bar card" method="get" style="padding:10px">
  <select name="g" onchange="this.form.submit()"><option value="">Bütün kateqoriyalar (<?= count($models) ?>)</option>
  <?php foreach ($cats as $ck => $cn): ?><option value="<?= axca_h($ck) ?>" <?= $g === $ck ? 'selected' : '' ?>><?= axca_h($cn) ?></option><?php endforeach; ?></select>
  <select name="f" onchange="this.form.submit()">
    <option value="">Hamısı</option><option value="yox" <?= $f === 'yox' ? 'selected' : '' ?>>Render olunmayıb</option>
    <option value="hazir" <?= $f === 'hazir' ? 'selected' : '' ?>>Təsdiq gözləyir (<?= $cnt['hazir'] ?>)</option>
    <option value="aktiv" <?= $f === 'aktiv' ? 'selected' : '' ?>>Saytda (<?= $cnt['aktiv'] ?>)</option></select>
  <input type="search" name="q" value="<?= axca_h($q) ?>" placeholder="Ad ilə axtar"><button class="btn ghost" type="submit"><i class="bi bi-search"></i></button>
  <span class="muted" style="font-size:13px"><?= count($list) ?> şablon</span>
</form>

<div class="sr-grid">
<?php foreach ($list as $m): $k = $m['k']; $rs = $by[$k] ?? []; $slot = [];
  // 5 şəkil: qapılar bağlı, açıq və 3 başqa rəng (saytdakı 3D rəng variantlarından)
  $VAR = ['studio' => 'Təmiz fon', 'bagli' => 'Bağlı']; if (!empty($m['open'])) $VAR['aciq'] = 'Açıq';
  foreach (array_slice((array)($m['cols'] ?? []), 0, 3) as $cl) $VAR['c:' . $cl['id']] = (string)$cl['n'];
  $vOf = fn($r) => strncmp((string)$r['qapi'], 'c:', 2) === 0 ? (string)$r['qapi'] : (in_array($r['qapi'], ['bagli', 'studio'], true) ? (string)$r['qapi'] : 'aciq');
  foreach ($VAR as $qp => $_) { $pick = null; foreach ($rs as $r) if ($vOf($r) === $qp && $r['st'] === 'hazir') { $pick = $r; break; }
    if (!$pick) foreach ($rs as $r) if ($vOf($r) === $qp && $r['st'] === 'aktiv') { $pick = $r; break; }
    $slot[$qp] = $pick; }
  $shownIds = array_filter(array_map(fn($x) => $x['id'] ?? null, $slot)); ?>
  <div class="sr-c" id="k-<?= axca_h($k) ?>" data-k="<?= axca_h($k) ?>" data-v="<?= axca_h(json_encode(array_keys($VAR))) ?>" data-have="<?= axca_h(json_encode(array_keys(array_filter($slot)))) ?>">
    <h4><input type="checkbox" class="sr-ck" value="<?= axca_h($k) ?>" aria-label="Seç"><?= axca_h($m['n']) ?></h4>
    <div class="gn"><?= axca_h($m['gn']) ?><?= empty($m['open']) ? ' · açıq qapı şəkli yoxdur' : '' ?> · <?= count(array_filter($slot)) ?>/<?= count($VAR) ?> şəkil</div>
    <div class="sr-pics">
      <div class="sr-slot"><figure><img loading="lazy" src="<?= axca_h($site . '/assets/thumbs/' . rawurlencode($k) . '.webp') ?>" alt=""><figcaption>3D (indiki)</figcaption></figure></div>
      <?php foreach ($VAR as $qp => $ql): $show = $slot[$qp]; ?>
      <div class="sr-slot">
        <?php if ($show): ?>
        <figure><img loading="lazy" src="sayt_sekil.php?id=<?= (int)$show['id'] ?>" alt=""><figcaption class="<?= $show['st'] === 'aktiv' ? 'ok' : 'wait' ?>"><?= $ql ?> · <?= $show['st'] === 'aktiv' ? 'Saytda' : 'Gözləyir' ?></figcaption></figure>
        <div class="sr-act"><?php
          $btn = function (string $do, string $label, string $cls = '', string $conf = '') use ($show, $csrf, $back, $k) { ?><form method="post"<?= $conf !== '' ? ' onsubmit="return confirm(\'' . axca_h($conf) . '\')"' : '' ?>><input type="hidden" name="csrf" value="<?= axca_h($csrf) ?>"><input type="hidden" name="do" value="<?= $do ?>"><input type="hidden" name="id" value="<?= (int)$show['id'] ?>"><input type="hidden" name="k" value="<?= axca_h($k) ?>"><input type="hidden" name="back" value="<?= axca_h($back) ?>"><button class="btn <?= $cls ?>" type="submit"><?= $label ?></button></form><?php };
          if ($show['st'] === 'hazir') { $btn('aktiv', '<i class="bi bi-check2"></i> Saytda göstər'); $btn('redd', '<i class="bi bi-x"></i> Rədd', 'ghost'); }
          else $btn('gotur', '<i class="bi bi-eye-slash"></i> Götür', 'ghost', 'Bu şəkil saytdan götürülsün?'); ?></div>
        <?php else: ?><figure class="none"><?php if (strncmp($qp, 'c:', 2) === 0): ?><img loading="lazy" src="<?= axca_h($site . '/assets/thumbs/' . rawurlencode($k . '__' . substr($qp, 2)) . '.webp') ?>" alt="" style="opacity:.35"><?php endif; ?><figcaption><?= axca_h($ql) ?> · render yoxdur</figcaption></figure><?php endif; ?>
      </div>
      <?php endforeach; ?>
    </div>
    <?php $others = array_filter($rs, fn($r) => !in_array($r['id'], $shownIds, true)); if ($others): ?><div class="sr-more" title="Digər renderlər"><?php foreach ($others as $r): ?>
      <form method="post" style="margin:0"><input type="hidden" name="csrf" value="<?= axca_h($csrf) ?>"><input type="hidden" name="do" value="aktiv"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="k" value="<?= axca_h($k) ?>"><input type="hidden" name="back" value="<?= axca_h($back) ?>">
      <img src="sayt_sekil.php?id=<?= (int)$r['id'] ?>" alt="" loading="lazy" title="<?= axca_h(sr_vlabel($vOf($r))) ?>" style="<?= $r['st'] === 'aktiv' ? 'border-color:#16a34a' : '' ?>">
      <?php if ($r['st'] !== 'aktiv'): ?><button class="btn ghost" style="padding:2px 6px;font-size:11px;display:block;margin-top:2px" type="submit">Bunu göstər</button><?php endif; ?></form>
    <?php endforeach; ?></div><?php endif; ?>
    <div class="sr-st"></div>
  </div>
<?php endforeach; ?>
</div>

<div class="sr-run" id="srRun">
  <b id="srN">0 seçilib</b>
  <label>Şəkillər <select id="srDoor"><option value="yox">Çatışmayanlar (6-ya tamamla)</option><option value="studio">Yalnız təmiz fon (kartın əsas şəkli)</option><option value="hamisi">Hamısı yenidən (6: təmiz fon, bağlı, açıq, 3 rəng)</option><option value="aciq">Yalnız açıq qapı</option><option value="bagli">Yalnız bağlı qapı</option><option value="reng">Yalnız rənglər (3)</option></select></label>
  <label>Keyfiyyət <select id="srQ" title="Ən yüksək: mebelin detalları orijinala daha dəqiq və səliqəli çıxır (hər şəkil bir az baha)"><option value="max">Ən yüksək (dəqiq detallar)</option><option value="high">Yüksək</option><option value="medium">Orta</option></select></label>
  <input type="text" id="srIstek" maxlength="400" placeholder="Əlavə istək (məs: tünd parket, boz divar)" style="min-width:220px;flex:1">
  <input type="text" id="srModel" maxlength="60" value="<?= axca_h($defModel) ?>" placeholder="Model (boş: standart)" style="width:170px" title="OpenAI şəkil modeli">
  <button class="btn" type="button" id="srGo" disabled><i class="bi bi-magic"></i> Render et</button>
</div>
<div class="sr-zoom" id="srZoom"><img alt=""></div>

<script>
(() => {
  const CSRF = <?= json_encode($csrf) ?>, MAX = 10;
  const cks = [...document.querySelectorAll('.sr-ck')], go = document.getElementById('srGo'), nEl = document.getElementById('srN');
  const sel = () => cks.filter(c => c.checked);
  const upd = () => { const n = sel().length; nEl.textContent = n + ' seçilib' + (n > MAX ? ' (ən çox ' + MAX + ')' : ''); go.disabled = !n || n > MAX; cks.forEach(c => c.closest('.sr-c').classList.toggle('sel', c.checked)); };
  cks.forEach(c => c.addEventListener('change', upd));
  go.addEventListener('click', async () => {
    const list = sel(); if (!list.length) return;
    const q = document.getElementById('srQ').value, dr = document.getElementById('srDoor').value;
    const pickV = c => { const card = c.closest('.sr-c'), V = JSON.parse(card.dataset.v || '["bagli"]'), H = JSON.parse(card.dataset.have || '[]');
      return dr === 'yox' ? V.filter(v => !H.includes(v)) : dr === 'hamisi' ? V : dr === 'reng' ? V.filter(v => v.startsWith('c:')) : V.filter(v => v === dr); };
    const vName = v => v === 'aciq' ? 'qapılar açıq' : v === 'bagli' ? 'qapılar bağlı' : v === 'studio' ? 'təmiz fon' : 'rəng ' + v.slice(2);
    const jobs = list.flatMap(c => pickV(c).map(v => [c, v]));
    if (!jobs.length) { alert('Seçilən şablonlarda bu növ çatışmayan şəkil yoxdur.'); return; }
    if (!confirm(jobs.length + ' render olunsun? (' + list.length + ' şablon) Bu, OpenAI hesabınızdan ödənişlidir (təxminən $' + (jobs.length * (q === 'high' ? 0.07 : 0.03)).toFixed(2) + ').')) return;
    go.disabled = true; let ok = 0, bad = 0;
    for (const [c, o] of jobs) {
      const last = jobs.filter(j => j[0] === c).pop()[1] === o;
      const card = c.closest('.sr-c'), st = card.querySelector('.sr-st');
      st.className = 'sr-st run'; st.textContent = 'Render olunur: ' + vName(o) + '… (1–2 dəqiqə)';
      const fd = new FormData();
      Object.entries({ ajax: '1', csrf: CSRF, do: 'render', k: c.value, v: o, q, istek: document.getElementById('srIstek').value, model: document.getElementById('srModel').value }).forEach(([a, b]) => fd.append(a, b));
      try {
        const r = await fetch('sayt_render.php', { method: 'POST', body: fd, credentials: 'same-origin' });
        const j = await r.json().catch(() => ({ ok: false, msg: 'Server cavabı oxunmadı (HTTP ' + r.status + ')' }));
        if (j.ok) { ok++; st.className = 'sr-st'; st.textContent = '✓ Hazırdır'; if (last) c.checked = false; }
        else { bad++; st.className = 'sr-st err'; st.textContent = j.msg || 'Xəta'; }
      } catch (e) { bad++; st.className = 'sr-st err'; st.textContent = 'Bağlantı kəsildi: ' + e.message; }
      upd(); go.disabled = true;
    }
    nEl.textContent = ok + ' hazır' + (bad ? ', ' + bad + ' xəta' : '');
    if (ok && !bad) location.reload(); else { go.disabled = false; if (ok) { const a = document.createElement('a'); a.href = location.href; a.textContent = ' Nəticələri göstər'; a.style.color = '#93c5fd'; nEl.append(a); } }
  });
  const z = document.getElementById('srZoom');
  document.addEventListener('click', e => { const im = e.target.closest('.sr-pics img, .sr-more img'); if (im) { z.querySelector('img').src = im.src; z.style.display = 'flex'; } });
  z.addEventListener('click', () => z.style.display = 'none');
  upd();
})();
</script>
<?php axca_layout_end();
