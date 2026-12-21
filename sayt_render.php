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
    // sayt keşi dərhal yenilənsin (10 dəqiqə gözləmədən)
    $ping = function () { $ch = curl_init(sr_site() . '/api/renders.php?yenile=1'); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4]); curl_exec($ch); curl_close($ch); };
    if ($do === 'render') {
        @set_time_limit(240); ignore_user_abort(true);
        $k = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_POST['k'] ?? ''));
        $r = sr_render($conn, $k, sr_variant((string)($_POST['v'] ?? (($_POST['open'] ?? '1') === '1' ? 'aciq' : 'bagli'))), (string)($_POST['istek'] ?? ''), (string)($_POST['q'] ?? 'max'), trim((string)($_POST['model'] ?? '')), $who,
            (string)($_POST['src'] ?? ''), (string)($_POST['sz'] ?? '1024x1024'));
        header('Content-Type: application/json; charset=utf-8'); echo json_encode($r, JSON_UNESCAPED_UNICODE); exit;
    }
    // kartdakı şəkillərin sırası və gizlədilənlər
    if ($do === 'sira') {
        require_once __DIR__ . '/inc/sayt_ayar_lib.php';
        $k = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($_POST['k'] ?? ''));
        $cl = fn($a) => array_values(array_unique(array_filter(array_map(fn($x) => preg_replace('/[^a-z0-9_-]/', '', strtolower((string)$x)), (array)$a), fn($x) => $x !== '')));
        $o = $cl(json_decode((string)($_POST['o'] ?? '[]'), true)); $h = $cl(json_decode((string)($_POST['h'] ?? '[]'), true));
        $all = (array)sa_get($conn, 'sekil', []);
        if ($k !== '') { if ($o || $h) $all[$k] = ['o' => array_slice($o, 0, 12), 'h' => array_slice($h, 0, 12)]; else unset($all[$k]); }
        $ok = $k !== '' && sa_set($conn, 'sekil', $all); if ($ok) $ping();
        header('Content-Type: application/json; charset=utf-8'); echo json_encode(['ok' => $ok, 'msg' => $ok ? '' : 'Yadda saxlanmadı'], JSON_UNESCAPED_UNICODE); exit;
    }
    if (in_array($do, ['aktiv', 'redd', 'gotur', 'sil'], true)) { sr_set($conn, (int)($_POST['id'] ?? 0), $do); $ping(); }
    if ($do === 'katalog') sr_catalog(true);
    $back = 'sayt_render.php' . (!empty($_POST['back']) && preg_match('/^[\w=&%.\-]*$/', (string)$_POST['back']) ? '?' . $_POST['back'] : '');
    header('Location: ' . $back . (!empty($_POST['k']) ? '#k-' . rawurlencode((string)$_POST['k']) : '')); exit;
}

// HD rejimlər: brauzer 3D-ni saytın ayarları ilə çəkir (şablon düzəlişləri, rənglər) — ayarlar saytdan
if (($_GET['ajax'] ?? '') === 'ayar') {
    $ch = curl_init(sr_site() . '/api/ayar.php'); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 6]);
    $ay = json_decode((string)curl_exec($ch), true); curl_close($ch);
    header('Content-Type: application/json; charset=utf-8'); echo json_encode(['ok' => true, 'settings' => is_array($ay) && is_array($ay['settings'] ?? null) ? $ay['settings'] : null], JSON_UNESCAPED_UNICODE); exit;
}
require_once __DIR__ . '/inc/skaf_var_lib.php';
$app = sk_app_url();
$models = sr_catalog();
$info = ar_info();
$rows = d_rows($conn, "SELECT id, k, fayl, st, qapi, istek, model, kim, yaradildi FROM sayt_render WHERE st IN ('hazir','aktiv') ORDER BY id DESC");
$by = []; foreach ($rows as $r) $by[$r['k']][] = $r;
require_once __DIR__ . '/inc/sayt_ayar_lib.php'; $SIRA = (array)sa_get($conn, 'sekil', []);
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
.sr-slot{min-width:0;position:relative;container-type:inline-size}.sr-vk{position:absolute;right:6px;top:calc(100cqw - 30px);z-index:3;display:flex;gap:4px;align-items:center;background:rgba(255,255,255,.92);border:1px solid #d6dbe3;border-radius:7px;padding:2px 7px 2px 5px;font-size:11.5px;cursor:pointer;box-shadow:0 1px 3px rgba(0,0,0,.08)}.sr-vk input{width:15px;height:15px;margin:0}.sr-vk:has(input:checked){background:#2563eb;border-color:#2563eb;color:#fff}.sr-slot:has(.sr-vk input:checked) figure{outline:3px solid #2563eb;outline-offset:-3px;border-radius:10px}.sr-pics figure.none,.sr-pics figure.none img{cursor:pointer}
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
.sr-ord{display:flex;gap:6px;flex-wrap:wrap;align-items:flex-start;margin-top:8px;padding-top:8px;border-top:1px dashed #e3e7ee}
.sr-ord .t{width:100%;font-size:12px;color:#64748b}
.sr-ord .it{display:flex;flex-direction:column;align-items:center;width:64px;font-size:10.5px;text-align:center}
.sr-ord .it img{width:56px;height:56px;object-fit:cover;border-radius:6px;border:2px solid #16a34a}
.sr-ord .it b{font-weight:500;line-height:1.15;margin:2px 0;max-width:64px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.sr-ord .it button{border:1px solid #d6dbe3;background:#fff;border-radius:5px;padding:0 5px;font-size:12px;cursor:pointer;line-height:18px}
.sr-ord .it.off img{opacity:.3;border-color:#cbd5e1}.sr-ord .it.off b{text-decoration:line-through;opacity:.6}
.sr-ord .sv{font-size:11px;color:#16a34a;align-self:center}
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
        <label class="sr-vk" title="Bu şəkli render et (yalnız işarələnənlər)"><input type="checkbox" data-v="<?= axca_h($qp) ?>"><span>Render</span></label>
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
    <?php // saytdakı kartın kiçik şəkilləri: sıra və gizlətmə (açarlar saytdakı kimi: b — əsas, open — açıq qapı, rəng id-si)
      $TH = ['b' => ['Əsas', $site . '/assets/thumbs/' . rawurlencode($k) . '.webp', $slot['bagli'] ?? null]];
      if (!empty($m['open'])) $TH['open'] = ['Qapılar açıq', $site . '/assets/thumbs/' . rawurlencode($k . '__open') . '.webp', $slot['aciq'] ?? null];
      foreach ((array)($m['cols'] ?? []) as $cl) $TH[(string)$cl['id']] = [(string)$cl['n'], $site . '/assets/thumbs/' . rawurlencode($k . '__' . $cl['id']) . '.webp', $slot['c:' . $cl['id']] ?? null];
      $sr = (array)($SIRA[$k] ?? []); $ord = array_values(array_unique(array_merge(array_values(array_filter((array)($sr['o'] ?? []), fn($x) => isset($TH[$x]))), array_keys($TH)))); $hid = array_values(array_intersect((array)($sr['h'] ?? []), array_keys($TH)));
      if (count($TH) > 1): ?>
    <div class="sr-ord" data-k="<?= axca_h($k) ?>"><span class="t">Saytdakı kartda sıra <i class="bi bi-question-circle" title="Oxlarla yerini dəyişin, gözlə gizlədin. Birinci görünən şəkil kartın əsas şəklidir."></i></span>
      <?php foreach ($ord as $key): [$tn, $tu, $tr] = $TH[$key]; $im = ($tr && $tr['st'] === 'aktiv') ? 'sayt_sekil.php?id=' . (int)$tr['id'] . '&w=144' : $tu; ?>
      <span class="it<?= in_array($key, $hid, true) ? ' off' : '' ?>" data-key="<?= axca_h($key) ?>" title="<?= axca_h($tn) ?>"><img src="<?= axca_h($im) ?>" alt="" loading="lazy"><b><?= axca_h($tn) ?></b>
        <span><button type="button" data-mv="-1" aria-label="Sola">‹</button><button type="button" data-eye aria-label="Göstər / gizlət"><i class="bi bi-eye<?= in_array($key, $hid, true) ? '-slash' : '' ?>"></i></button><button type="button" data-mv="1" aria-label="Sağa">›</button></span></span>
      <?php endforeach; ?><em class="sv"></em></div>
    <?php endif; ?>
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
  <span class="muted" style="font-size:12px" title="Kartda şəklin küncündəki «Render» qutusu ilə yalnız lazım olan şəkilləri seçin — onda aşağıdakı «Şəkillər» seçimi həmin kart üçün nəzərə alınmır">Kartda «Render» ☐ — yalnız seçilən şəkillər</span>
  <label>Şəkillər <select id="srDoor"><option value="yox">Çatışmayanlar (6-ya tamamla)</option><option value="studio">Yalnız təmiz fon (kartın əsas şəkli)</option><option value="hamisi">Hamısı yenidən (6: təmiz fon, bağlı, açıq, 3 rəng)</option><option value="aciq">Yalnız açıq qapı</option><option value="bagli">Yalnız bağlı qapı</option><option value="reng">Yalnız rənglər (3)</option></select></label>
  <label>Keyfiyyət <select id="srQ" title="Yuxarıdakılar daha səliqəli və baha">
    <option value="fast">1 · Sürətli (qaralama)</option>
    <option value="std">2 · Standart</option>
    <option value="exact" selected>3 · Dəqiq detallar</option>
    <option value="hd">4 · HD (böyük 3D mənbə, 1536 px)</option>
    <option value="max">5 · Maksimum (böyük 3D mənbə, 2048 px)</option></select></label>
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
  cks.forEach(c => c.addEventListener('change', () => { if (!c.checked) c.closest('.sr-c').querySelectorAll('.sr-vk input').forEach(x => { x.checked = false; }); upd(); }));
  // kartda ayrı-ayrı şəkillər: işarələnəndə kart özü seçilir və yalnız onlar render olunur; boş şəklə toxunmaq da işarələyir
  const vkSync = card => { const c = card.querySelector('.sr-ck'), n = card.querySelectorAll('.sr-vk input:checked').length; if (n) c.checked = true; upd(); };
  document.addEventListener('change', e => { const x = e.target.closest('.sr-vk input'); if (x) vkSync(x.closest('.sr-c')); });
  document.addEventListener('click', e => { const f = e.target.closest('.sr-pics figure.none'); if (!f) return; const x = f.closest('.sr-slot').querySelector('.sr-vk input'); if (x) { x.checked = !x.checked; vkSync(x.closest('.sr-c')); } });
  // rejimlər: q — OpenAI keyfiyyəti (max = high + input_fidelity), sz — çıxış ölçüsü, hd — 3D mənbə brauzerdə böyük çəkilir (saytın 640 px şəkli əvəzinə)
  const MODES = {
    fast: { n: 'Sürətli', q: 'medium', sz: '1024x1024', usd: 0.03 },
    std: { n: 'Standart', q: 'high', sz: '1024x1024', usd: 0.07 },
    exact: { n: 'Dəqiq detallar', q: 'max', sz: '1024x1024', usd: 0.1 },
    hd: { n: 'HD', q: 'max', sz: '1536x1536', usd: 0.15, hd: true, px: 1536 },
    max: { n: 'Maksimum', q: 'max', sz: '2048x2048', usd: 0.25, hd: true, px: 2048 } };
  const APP = <?= json_encode($app, JSON_UNESCAPED_SLASHES) ?>;
  let HD = null;
  const loadJs = src => new Promise((ok, no) => { const s = document.createElement('script'); s.src = src; s.onload = ok; s.onerror = () => no(new Error(src)); document.head.appendChild(s); });
  // proqram gizli pəncərədə (saytın kataloq şəkillərini çəkən «mağaza» görünüşü) + mühərrik + saytın ayarları
  async function hdInit() {
    if (HD) return HD.ready;
    HD = {}; HD.ready = (async () => {
      if (!window.Engine) await loadJs(APP + '/js/engine.min.js').catch(() => loadJs(APP + '/js/engine.js'));
      const j = await fetch('sayt_render.php?ajax=ayar', { credentials: 'same-origin' }).then(r => r.json()).catch(() => ({}));
      HD.E = window.Engine; HD.S = HD.E.normSettings(j.settings || {});
      const f = HD.f = document.createElement('iframe'); f.src = APP + '/?emb=shop'; f.setAttribute('aria-hidden', 'true');
      f.style.cssText = 'position:fixed;left:-2000px;top:0;width:720px;height:560px;border:0;pointer-events:none';
      HD.wait = {}; addEventListener('message', e => { if (e.origin !== APP || !e.data || e.data.t !== 'skaf') return; const d = e.data;
        if (d.ev === 'ready' && HD.onReady) HD.onReady(); if (d.ev === 'shot' && HD.wait[d.id]) { HD.wait[d.id](d); delete HD.wait[d.id]; } });
      await new Promise((ok, no) => { HD.onReady = ok; setTimeout(() => no(new Error('proqram cavab vermədi')), 45000); document.body.appendChild(f); });
    })();
    return HD.ready;
  }
  // şablonun variantı (bağlı / açıq / rəng) saytdakı kimi qurulur, 3D-də piksel sıxlığı artırılıb çəkilir, mebelə görə kəsilir → JPEG
  async function hdShot(k, v, px) {
    const E = HD.E, S = HD.S; if (E.tplEnsure) E.tplEnsure(S, k); let c = E.normCabinet(E.newCabinet(k, S, '', true), S);
    if (v.startsWith('c:')) { const col = v.slice(2); E.ensureDecor(S, col); c.body = col; c.facade = col; c = E.normCabinet(c, S); }
    const one = () => { const id = 'hd' + Date.now() + Math.random().toString(36).slice(2, 6);
      return new Promise((ok, no) => { HD.wait[id] = ok; setTimeout(() => { delete HD.wait[id]; no(new Error('3D çəkilmədi')); }, 40000);
        HD.f.contentWindow.postMessage({ t: 'skaf', settings: S, project: { id: 'r', name: k, cabinets: [c] }, door: v === 'aciq' ? 'open' : 'closed', dims: false, person: false, shot: id, shotScale: 4 }, APP); }); };
    // ilk çəkiliş dekor teksturaları yüklənməmiş ola bilər — bir az gözləyib yenidən
    await one(); await new Promise(r => setTimeout(r, 900)); const d = await one();
    if (!d.url) throw new Error(d.err || '3D çəkilmədi');
    const im = new Image(); im.src = d.url; await im.decode();
    const w = im.width, h = im.height, cv = document.createElement('canvas'); cv.width = w; cv.height = h; const x = cv.getContext('2d'); x.drawImage(im, 0, 0);
    const D = x.getImageData(0, 0, w, h).data, bg = [D[0], D[1], D[2]]; let x0 = w, y0 = h, x1 = 0, y1 = 0;
    for (let y = 0; y < h; y += 2) for (let i = 0; i < w; i += 2) { const q = (y * w + i) * 4; if (Math.abs(D[q] - bg[0]) + Math.abs(D[q + 1] - bg[1]) + Math.abs(D[q + 2] - bg[2]) > 24) { if (i < x0) x0 = i; if (i > x1) x1 = i; if (y < y0) y0 = y; if (y > y1) y1 = y; } }
    if (x1 <= x0) { x0 = 0; y0 = 0; x1 = w; y1 = h; }
    const sz = Math.max(x1 - x0, y1 - y0) * 1.14, cx = (x0 + x1) / 2, cy = (y0 + y1) / 2, o = document.createElement('canvas'); o.width = o.height = px;
    const g = o.getContext('2d'); g.fillStyle = 'rgb(' + bg.join(',') + ')'; g.fillRect(0, 0, px, px); g.imageSmoothingQuality = 'high';
    g.drawImage(cv, cx - sz / 2, cy - sz / 2, sz, sz, 0, 0, px, px);
    return o.toDataURL('image/jpeg', 0.93);
  }
  go.addEventListener('click', async () => {
    const list = sel(); if (!list.length) return;
    const q = document.getElementById('srQ').value, dr = document.getElementById('srDoor').value;
    const pickV = c => { const card = c.closest('.sr-c'), V = JSON.parse(card.dataset.v || '["bagli"]'), H = JSON.parse(card.dataset.have || '[]'), P = [...card.querySelectorAll('.sr-vk input:checked')].map(x => x.dataset.v).filter(v => V.includes(v));
      if (P.length) return P;   // kartda işarələnən şəkillər — aşağıdakı «Şəkillər» seçimindən üstündür
      return dr === 'yox' ? V.filter(v => !H.includes(v)) : dr === 'hamisi' ? V : dr === 'reng' ? V.filter(v => v.startsWith('c:')) : V.filter(v => v === dr); };
    const vName = v => v === 'aciq' ? 'qapılar açıq' : v === 'bagli' ? 'qapılar bağlı' : v === 'studio' ? 'təmiz fon' : 'rəng ' + v.slice(2);
    const jobs = list.flatMap(c => pickV(c).map(v => [c, v]));
    if (!jobs.length) { alert('Seçilən şablonlarda bu növ çatışmayan şəkil yoxdur.'); return; }
    const M = MODES[q] || MODES.exact;
    if (!confirm(jobs.length + ' render olunsun? (' + list.length + ' şablon, rejim: ' + M.n + ') Bu, OpenAI hesabınızdan ödənişlidir (təxminən $' + (jobs.length * M.usd).toFixed(2) + ' — dəqiq qiymət OpenAI «Usage» səhifəsində).')) return;
    go.disabled = true; let ok = 0, bad = 0;
    if (M.hd) { nEl.textContent = '3D hazırlanır…'; try { await hdInit(); } catch (e) { alert('Böyük 3D şəkil üçün proqram açılmadı: ' + e.message + '. «Dəqiq detallar» rejimini seçin.'); go.disabled = false; upd(); return; } }
    for (const [c, o] of jobs) {
      const last = jobs.filter(j => j[0] === c).pop()[1] === o;
      const card = c.closest('.sr-c'), st = card.querySelector('.sr-st');
      st.className = 'sr-st run'; st.textContent = 'Render olunur: ' + vName(o) + '… (1–2 dəqiqə)';
      const fd = new FormData();
      Object.entries({ ajax: '1', csrf: CSRF, do: 'render', k: c.value, v: o, q: M.q, sz: M.sz, istek: document.getElementById('srIstek').value, model: document.getElementById('srModel').value }).forEach(([a, b]) => fd.append(a, b));
      try {
        if (M.hd) { st.textContent = '3D çəkilir (' + M.px + ' px): ' + vName(o) + '…'; fd.append('src', await hdShot(c.value, o, M.px)); st.textContent = 'Render olunur: ' + vName(o) + '… (1–3 dəqiqə)'; }
        const r = await fetch('sayt_render.php', { method: 'POST', body: fd, credentials: 'same-origin' });
        const j = await r.json().catch(() => ({ ok: false, msg: 'Server cavabı oxunmadı (HTTP ' + r.status + ')' }));
        if (j.ok) { ok++; st.className = 'sr-st'; st.textContent = '✓ Hazırdır'; const vx = card.querySelector('.sr-vk input[data-v="' + o + '"]'); if (vx) vx.checked = false; if (last) c.checked = false; }
        else { bad++; st.className = 'sr-st err'; st.textContent = j.msg || 'Xəta'; }
      } catch (e) { bad++; st.className = 'sr-st err'; st.textContent = 'Bağlantı kəsildi: ' + e.message; }
      upd(); go.disabled = true;
    }
    nEl.textContent = ok + ' hazır' + (bad ? ', ' + bad + ' xəta' : '');
    if (ok && !bad) location.reload(); else { go.disabled = false; if (ok) { const a = document.createElement('a'); a.href = location.href; a.textContent = ' Nəticələri göstər'; a.style.color = '#93c5fd'; nEl.append(a); } }
  });
  // kartdakı şəkillərin sırası: dəyişən kimi yadda saxlanır (sayt 10 dəqiqəyə qədər yeniləyir)
  document.addEventListener('click', async e => {
    const b = e.target.closest('.sr-ord button'); if (!b) return; const box = b.closest('.sr-ord'), it = b.closest('.it');
    if (b.dataset.mv) { const sib = +b.dataset.mv < 0 ? it.previousElementSibling : it.nextElementSibling; if (!sib || !sib.classList.contains('it')) return; +b.dataset.mv < 0 ? sib.before(it) : sib.after(it); }
    else { const L = [...box.querySelectorAll('.it')]; if (!it.classList.contains('off') && L.filter(x => !x.classList.contains('off')).length < 2) { alert('Ən azı bir şəkil görünməlidir.'); return; }
      it.classList.toggle('off'); b.querySelector('i').className = 'bi bi-eye' + (it.classList.contains('off') ? '-slash' : ''); }
    const L = [...box.querySelectorAll('.it')], sv = box.querySelector('.sv'); sv.textContent = '…';
    const fd = new FormData(); Object.entries({ ajax: '1', csrf: CSRF, do: 'sira', k: box.dataset.k, o: JSON.stringify(L.map(x => x.dataset.key)), h: JSON.stringify(L.filter(x => x.classList.contains('off')).map(x => x.dataset.key)) }).forEach(([a, v]) => fd.append(a, v));
    const j = await fetch('sayt_render.php', { method: 'POST', body: fd, credentials: 'same-origin' }).then(r => r.json()).catch(() => ({}));
    sv.style.color = j.ok ? '#16a34a' : '#dc2626'; sv.textContent = j.ok ? '✓ Saxlandı' : (j.msg || 'Xəta');
  });
  const z = document.getElementById('srZoom');
  document.addEventListener('click', e => { const im = e.target.closest('.sr-pics img, .sr-more img'); if (im && !im.closest('figure.none')) { z.querySelector('img').src = im.src; z.style.display = 'flex'; } });
  z.addEventListener('click', () => z.style.display = 'none');
  upd();
})();
</script>
<?php axca_layout_end();
