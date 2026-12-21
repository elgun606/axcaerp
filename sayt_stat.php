<?php
declare(strict_types=1);
/**
 * Sayt: ziyarətçi statistikası — axca.az-a kim, haradan, hansı cihazla gəlib, nə qədər qalıb, hansı səhifələrə baxıb,
 * harada klikləyib (istilik xəritəsi: ümumi və tək ziyarətçi üzrə).
 * Məlumat saytın öz bazasındadır: SITE_URL/api/stat.php (açar SKAF_API_KEY = saytdakı ERP_KEY).
 */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/sayt_render_lib.php';

function ss_api(array $q): array {
    $ch = curl_init(sr_site() . '/api/stat.php?' . http_build_query($q));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_HTTPHEADER => ['X-Skaf-Key: ' . ar_cfg('SKAF_API_KEY'), 'Accept: application/json']]);
    $r = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $j = json_decode((string)$r, true);
    return is_array($j) ? $j : ['ok' => false, 'msg' => 'Sayt cavab vermədi (HTTP ' . $code . ')'];
}
/** İstilik xəritəsi linki: saytın səhifəsi iframe-də ?axhm=imzalı-parametrlər ilə açılır (açar brauzerə getmir, 1 saat keçərli) */
function ss_tok(array $p): string {
    $p['e'] = time() + 3600;
    $b = rtrim(strtr(base64_encode(json_encode($p, JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');
    return $b . '.' . hash_hmac('sha256', $b, ar_cfg('SKAF_API_KEY'));
}

// ---------- dövr ----------
$PER = ['bugun' => 'Bu gün', 'dunen' => 'Dünən', '7' => '7 gün', '30' => '30 gün', '90' => '3 ay', '180' => '6 ay', '365' => '1 il', 'x' => 'Seçilmiş tarix'];
$per = isset($PER[$_GET['p'] ?? '']) ? (string)$_GET['p'] : 'bugun';
$t0 = strtotime('today'); $now = time();
if ($per === 'bugun') { $f = $t0; $t = $now; }
elseif ($per === 'dunen') { $f = $t0 - 86400; $t = $t0 - 1; }
elseif ($per === 'x') {
    $f = strtotime((string)($_GET['f'] ?? '')) ?: $t0; $t = strtotime((string)($_GET['t'] ?? '')) ?: $t0; $t += 86399;
    if ($t < $f) [$f, $t] = [$t - 86399, $f + 86399];
} else { $f = $t0 - ((int)$per - 1) * 86400; $t = $now; }
$dv = in_array($_GET['d'] ?? '', ['m', 't', 'd'], true) ? (string)$_GET['d'] : '';
$DEV = ['m' => 'Mobil', 't' => 'Planşet', 'd' => 'Kompüter'];
$DEVI = ['m' => 'bi-phone', 't' => 'bi-tablet', 'd' => 'bi-laptop'];

// ---------- AJAX (sessiya, ziyarətçi, xəritənin elementləri) ----------
if (isset($_GET['ajax'])) {
    header('Content-Type: application/json; charset=utf-8');
    $a = (string)$_GET['ajax']; $id = preg_replace('/[^a-z0-9]/', '', (string)($_GET['id'] ?? ''));
    if ($a === 'ses1' || $a === 'vis') { echo json_encode(ss_api(['a' => $a, 'id' => $id]), JSON_UNESCAPED_UNICODE); exit; }
    if ($a === 'hm') {
        $p = ['p' => (string)($_GET['path'] ?? '/'), 'd' => $dv, 'v' => preg_replace('/[^a-z0-9]/', '', (string)($_GET['v'] ?? '')), 's' => preg_replace('/[^a-z0-9]/', '', (string)($_GET['s'] ?? '')),
            'f' => $f, 't' => $t, 'k' => in_array($_GET['k'] ?? '', ['c', 'm', 's'], true) ? $_GET['k'] : 'c'];
        $r = ss_api(['a' => 'hm'] + $p);
        echo json_encode(['ok' => !empty($r['ok']), 'msg' => $r['msg'] ?? '', 'n' => $r['n'] ?? 0, 'act' => $r['act'] ?? 0, 'nclk' => count((array)($r['clk'] ?? [])), 'nmv' => count((array)($r['mv'] ?? [])),
            'sc' => $r['sc'] ?? [], 'top' => $r['top'] ?? [], 'src' => sr_site() . $p['p'] . '?axhm=' . rawurlencode(ss_tok($p))], JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode(['ok' => false]); exit;
}

$S = ss_api(['a' => 'sum', 'f' => $f, 't' => $t, 'd' => $dv]);
$L = !empty($S['ok']) ? ss_api(['a' => 'ses', 'f' => $f, 't' => $t, 'd' => $dv]) : ['ok' => false];
$ok = !empty($S['ok']);
$K = $ok ? $S['kpi'] : []; $PV = $ok ? $S['prev'] : [];
$n0 = fn($x) => number_format((float)$x, 0, '', ' ');
$dur = function ($s): string { $s = (int)round((float)$s); return $s < 60 ? $s . ' san' : ($s < 3600 ? intdiv($s, 60) . ' dəq ' . ($s % 60) . ' san' : intdiv($s, 3600) . ' saat ' . intdiv($s % 3600, 60) . ' dəq'); };
$chg = function ($a, $b, bool $inv = false): string { $a = (float)$a; $b = (float)$b; if ($b <= 0) return $a > 0 ? '<span class="ss-ch up">yeni</span>' : '';
    $p = round(100 * ($a - $b) / $b); if ($p == 0) return '<span class="ss-ch">0%</span>'; $up = $p > 0;
    return '<span class="ss-ch ' . (($up xor $inv) ? 'up' : 'dn') . '">' . ($up ? '▲' : '▼') . ' ' . abs($p) . '%</span>'; };
$pct = fn($a, $b) => (float)$b > 0 ? round(100 * (float)$a / (float)$b) : 0;
$qs = fn(array $o) => '?' . http_build_query(array_filter(array_merge(['p' => $per, 'd' => $dv, 'f' => $_GET['f'] ?? '', 't' => $_GET['t'] ?? ''], $o), fn($v) => $v !== '' && $v !== null));
$ago = function (int $x) use ($now): string { $d = $now - $x; return $d < 60 ? 'indicə' : ($d < 3600 ? intdiv($d, 60) . ' dəq əvvəl' : ($d < 86400 ? intdiv($d, 3600) . ' saat əvvəl' : date('d.m H:i', $x))); };
$bar = function (array $rows, string $key = 'ses', int $lim = 14) use ($n0): string {
    $max = 0; foreach ($rows as $r) $max = max($max, (float)$r[$key]); $tot = array_sum(array_map(fn($r) => (float)$r[$key], $rows)); $o = '';
    foreach (array_slice($rows, 0, $lim) as $r) { $v = (float)$r[$key]; $w = $max > 0 ? round(100 * $v / $max) : 0;
        $o .= '<div class="ss-bar"><span class="l">' . axca_h((string)$r['lbl']) . '</span><span class="b"><i style="width:' . $w . '%"></i></span><span class="v">' . $n0($v) . ' <small>' . ($tot > 0 ? round(100 * $v / $tot) : 0) . '%</small></span></div>'; }
    return $o ?: '<div class="empty">Məlumat yoxdur</div>'; };
$SRCI = ['Google' => 'bi-google', 'Birbaşa' => 'bi-cursor', 'Instagram' => 'bi-instagram', 'Facebook' => 'bi-facebook', 'TikTok' => 'bi-tiktok', 'YouTube' => 'bi-youtube', 'WhatsApp' => 'bi-whatsapp',
    'Telegram' => 'bi-telegram', 'Google reklam' => 'bi-badge-ad', 'Facebook/Instagram reklam' => 'bi-badge-ad', 'Bing' => 'bi-search', 'Yandex' => 'bi-search', 'X (Twitter)' => 'bi-twitter-x', 'Digər sayt' => 'bi-link-45deg'];
$si = fn(string $s) => '<i class="bi ' . ($SRCI[$s] ?? (strpos($s, 'utm') === 0 ? 'bi-megaphone' : 'bi-globe')) . '"></i>';

// qrafik (SVG): sessiyalar sütun, ziyarətçilər xətt
$chart = '';
if ($ok) {
    $span = (string)$S['span']; $ser = []; foreach ($S['series'] as $r) $ser[$r['k']] = $r;
    $keys = [];
    if ($span === 'h') { for ($x = $f - $f % 3600; $x <= $t; $x += 3600) $keys[] = date('Y-m-d H:00', $x); }
    elseif ($span === 'd') { for ($x = strtotime(date('Y-m-d', $f)); $x <= $t; $x += 86400) $keys[] = date('Y-m-d', $x); }
    elseif ($span === 'w') { for ($x = strtotime('monday this week', $f); $x <= $t; $x += 7 * 86400) $keys[] = date('o', $x) . '-H' . date('W', $x); }
    else { for ($x = strtotime(date('Y-m-01', $f)); $x <= $t; $x = strtotime('+1 month', $x)) $keys[] = date('Y-m', $x); }
    $keys = array_slice($keys, -400); $n = max(1, count($keys)); $mx = 1;
    foreach ($keys as $k) $mx = max($mx, (int)($ser[$k]['ses'] ?? 0), (int)($ser[$k]['pv'] ?? 0));
    $W = 1000; $H = 220; $bw = $W / $n; $o = ''; $line = []; $line2 = [];
    for ($i = 1; $i <= 4; $i++) { $y = $H - $H * $i / 4; $o .= '<line x1="0" x2="' . $W . '" y1="' . $y . '" y2="' . $y . '" class="g"/><text x="2" y="' . ($y + 12) . '" class="ax">' . round($mx * $i / 4) . '</text>'; }
    $lab = fn(string $k) => $span === 'h' ? substr($k, 11, 2) : ($span === 'd' ? substr($k, 8, 2) . '.' . substr($k, 5, 2) : ($span === 'w' ? $k : substr($k, 5, 2) . '.' . substr($k, 0, 4)));
    $every = max(1, (int)ceil($n / 14));
    foreach ($keys as $i => $k) { $r = $ser[$k] ?? ['ses' => 0, 'vis' => 0, 'pv' => 0]; $x = $i * $bw; $h = $H * (int)$r['ses'] / $mx;
        $o .= '<rect x="' . round($x + $bw * 0.15, 1) . '" y="' . round($H - $h, 1) . '" width="' . round(max(1, $bw * 0.7), 1) . '" height="' . round($h, 1) . '" class="s"><title>' . axca_h($lab($k)) . ': ' . (int)$r['ses'] . ' giriş, ' . (int)$r['vis'] . ' ziyarətçi, ' . (int)$r['pv'] . ' səhifə baxışı</title></rect>';
        $line[] = round($x + $bw / 2, 1) . ',' . round($H - $H * (int)$r['vis'] / $mx, 1); $line2[] = round($x + $bw / 2, 1) . ',' . round($H - $H * (int)$r['pv'] / $mx, 1);
        if ($i % $every === 0) $o .= '<text x="' . round($x + $bw / 2, 1) . '" y="' . ($H + 16) . '" class="ax" text-anchor="middle">' . axca_h($lab($k)) . '</text>'; }
    $chart = '<svg viewBox="0 -4 ' . $W . ' ' . ($H + 24) . '" class="ss-chart" preserveAspectRatio="none" role="img" aria-label="Gəlişlər qrafiki">' . $o
        . '<polyline points="' . implode(' ', $line2) . '" class="p2"/><polyline points="' . implode(' ', $line) . '" class="p"/></svg>';
}
$tabs = ['umumi' => ['Ümumi', 'bi-speedometer2'], 'menbe' => ['Haradan gəlirlər', 'bi-signpost-split'], 'ziy' => ['Ziyarətçilər', 'bi-people'], 'sehife' => ['Səhifələr', 'bi-file-earmark-text'],
    'cihaz' => ['Cihaz və brauzer', 'bi-phone'], 'hm' => ['İstilik xəritəsi', 'bi-fire']];
$tab = isset($tabs[$_GET['tab'] ?? '']) ? (string)$_GET['tab'] : 'umumi';
$list = !empty($L['ok']) ? (array)$L['list'] : [];
$pages = $ok ? (array)$S['pages'] : [];

axca_layout_start('Sayt: ziyarətçi statistikası', 'saytstat');
?>
<style>
.ss-top{display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin:8px 0 14px}
.ss-per{display:flex;gap:4px;flex-wrap:wrap}.ss-per a{padding:7px 12px;border-radius:999px;border:1px solid var(--border);text-decoration:none;color:inherit;font-size:14px;background:var(--surface)}
.ss-per a.on{background:#0d6efd;color:#fff;border-color:#0d6efd}
.ss-top form{display:flex;gap:6px;align-items:center;flex-wrap:wrap}.ss-top input[type=date],.ss-top select{padding:6px 8px;border:1px solid var(--border);border-radius:8px;background:var(--surface);color:inherit}
.ss-kpi{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:10px;margin-bottom:14px}
.ss-kpi div{background:var(--surface);border:1px solid var(--border);border-radius:12px;padding:10px 14px}
.ss-kpi b{display:block;font-size:24px;line-height:1.2}.ss-kpi span{font-size:13px;opacity:.72}
.ss-ch{font-size:12px;font-weight:600;margin-left:6px;opacity:.85}.ss-ch.up{color:#15803d}.ss-ch.dn{color:#c0392b}
.ss-live{display:inline-flex;align-items:center;gap:6px;font-weight:600}.ss-live i{width:10px;height:10px;border-radius:50%;background:#22c55e;box-shadow:0 0 0 4px #22c55e33;animation:ssp 1.6s infinite}
@keyframes ssp{50%{box-shadow:0 0 0 8px #22c55e11}}
.ss-tabs{display:flex;gap:6px;flex-wrap:wrap;margin:0 0 12px;border-bottom:1px solid var(--border);padding-bottom:8px}
.ss-tabs a{padding:8px 14px;border-radius:10px;text-decoration:none;color:inherit;font-weight:600;font-size:14px}.ss-tabs a.on{background:#0d6efd1a;color:#0d6efd}
.ss-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(340px,1fr));gap:14px}
.ss-chart{width:100%;height:240px}.ss-chart .s{fill:#0d6efd;opacity:.75}.ss-chart .p{fill:none;stroke:#f59e0b;stroke-width:2.5}.ss-chart .p2{fill:none;stroke:#10b981;stroke-width:1.5;stroke-dasharray:5 4}
.ss-chart .g{stroke:currentColor;opacity:.1}.ss-chart .ax{font-size:11px;fill:currentColor;opacity:.6}
.ss-leg{display:flex;gap:14px;font-size:13px;opacity:.8;margin-top:4px}.ss-leg i{display:inline-block;width:12px;height:12px;border-radius:3px;margin-right:4px;vertical-align:-1px}
.ss-bar{display:grid;grid-template-columns:minmax(90px,38%) 1fr auto;gap:8px;align-items:center;margin:5px 0;font-size:14px}
.ss-bar .l{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.ss-bar .b{height:10px;background:#0d6efd14;border-radius:6px;overflow:hidden}.ss-bar .b i{display:block;height:100%;background:#0d6efd;border-radius:6px}
.ss-bar .v{white-space:nowrap;font-weight:600}.ss-bar small{opacity:.6;font-weight:400}
.num{text-align:right;white-space:nowrap}.ss-t td,.ss-t th{font-size:14px}.ss-t tr.ck{cursor:pointer}.ss-t tr.ck:hover td{background:#0d6efd0d}
.ss-pill{display:inline-block;padding:2px 8px;border-radius:999px;font-size:12px;font-weight:600;background:#64748b1f}.ss-pill.new{background:#22c55e22;color:#15803d}.ss-pill.ret{background:#0d6efd1f;color:#0d6efd}
.ss-hours{display:grid;grid-template-columns:repeat(24,1fr);gap:3px;align-items:end;height:110px}.ss-hours div{background:#0d6efd;opacity:.8;border-radius:3px 3px 0 0;min-height:2px}
.ss-hl{display:grid;grid-template-columns:repeat(24,1fr);gap:3px;font-size:10px;opacity:.6;text-align:center}
.ss-modal[hidden]{display:none!important}
.ss-modal{position:fixed;inset:0;background:#0008;z-index:2000;display:flex;align-items:flex-start;justify-content:center;padding:4vh 10px;overflow:auto}
.ss-modal>div{background:var(--surface);color:inherit;border-radius:14px;max-width:860px;width:100%;padding:18px 20px;box-shadow:0 10px 40px #0005}
.ss-tl{border-left:3px solid #0d6efd55;margin:10px 0 0 8px;padding-left:14px}.ss-tl>div{position:relative;margin:0 0 12px}.ss-tl>div:before{content:'';position:absolute;left:-21px;top:5px;width:11px;height:11px;border-radius:50%;background:#0d6efd}
.ss-tl .ck{font-size:13px;opacity:.8;margin:3px 0 0}.ss-tl .ck span{display:inline-block;background:#f59e0b22;border-radius:6px;padding:1px 6px;margin:2px 4px 0 0}
.ss-hmw{display:grid;grid-template-columns:minmax(0,1fr) 300px;gap:14px}@media(max-width:1100px){.ss-hmw{grid-template-columns:1fr}}
.ss-frame{border:1px solid var(--border);border-radius:12px;overflow:auto;background:#e5e7eb;max-height:80vh;position:relative}
.ss-frame iframe{border:0;transform-origin:0 0;display:block;background:#fff}
.ss-hmc{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:10px}.ss-hmc select,.ss-hmc input{padding:7px 9px;border:1px solid var(--border);border-radius:8px;background:var(--surface);color:inherit;max-width:100%}
.ss-seg{display:inline-flex;border:1px solid var(--border);border-radius:10px;overflow:hidden}.ss-seg button{border:0;background:none;padding:7px 12px;cursor:pointer;color:inherit;font-weight:600}.ss-seg button.on{background:#0d6efd;color:#fff}
.ss-sc{display:flex;flex-direction:column;gap:2px;font-size:12px}.ss-sc div{display:grid;grid-template-columns:44px 1fr 40px;gap:6px;align-items:center}.ss-sc i{height:8px;border-radius:4px;background:linear-gradient(90deg,#ff3d00,#ffd600)}
</style>
<h1 style="margin:0">Sayt: ziyarətçi statistikası</h1>
<div class="muted" style="margin:6px 0 4px;font-size:14px">axca.az-a kim, haradan, hansı cihazla gəlib, nə qədər qalıb, hansı səhifələrə baxıb və harada klikləyib. Ziyarətçi adla deyil, brauzerinə görə tanınır (eyni telefon/kompüter = eyni ziyarətçi); şəxsi məlumat, yazılan mətn yığılmır.
  <a href="sayt_kateqoriya.php">Kateqoriyalar və məhsul baxışları →</a></div>

<div class="ss-top">
  <div class="ss-per"><?php foreach ($PER as $k => $n): if ($k === 'x') continue; ?><a class="<?= $per === $k ? 'on' : '' ?>" href="<?= axca_h($qs(['p' => $k, 'f' => '', 't' => '', 'tab' => $tab])) ?>"><?= axca_h($n) ?></a><?php endforeach; ?></div>
  <form method="get"><input type="hidden" name="p" value="x"><input type="hidden" name="tab" value="<?= axca_h($tab) ?>"><input type="hidden" name="d" value="<?= axca_h($dv) ?>">
    <input type="date" name="f" value="<?= axca_h(date('Y-m-d', $f)) ?>" aria-label="Başlanğıc"> — <input type="date" name="t" value="<?= axca_h(date('Y-m-d', min($t, $now))) ?>" aria-label="Son"><button class="btn ghost" type="submit">Göstər</button></form>
  <form method="get"><?php foreach (['p' => $per, 'f' => $_GET['f'] ?? '', 't' => $_GET['t'] ?? '', 'tab' => $tab] as $k => $v): if ($v === '') continue; ?><input type="hidden" name="<?= $k ?>" value="<?= axca_h((string)$v) ?>"><?php endforeach; ?>
    <select name="d" onchange="this.form.submit()" aria-label="Cihaz"><option value="">Bütün cihazlar</option><?php foreach ($DEV as $k => $n): ?><option value="<?= $k ?>"<?= $dv === $k ? ' selected' : '' ?>><?= $n ?></option><?php endforeach; ?></select></form>
  <?php if ($ok): ?><span class="ss-live" title="Son 5 dəqiqədə aktiv olanlar"><i></i> İndi saytda: <?= (int)$S['live'] ?></span><?php endif; ?>
</div>

<?php if (!$ok): ?>
<div class="card"><b class="msg-err">Statistika alınmadı:</b> <?= axca_h((string)($S['msg'] ?? '')) ?><div class="muted" style="margin-top:6px">Sayt yenicə yenilənibsə, sayğac işə düşəndən sonra (ilk ziyarətçi gələndə) məlumat görünəcək.</div></div>
<?php axca_layout_end(); return; endif; ?>

<div class="ss-kpi">
  <div><b><?= $n0($K['vis']) ?><?= $chg($K['vis'], $PV['vis']) ?></b><span>Ziyarətçi (unikal)</span></div>
  <div><b><?= $n0($K['ses']) ?><?= $chg($K['ses'], $PV['ses']) ?></b><span>Giriş (sessiya)</span></div>
  <div><b><?= $n0($K['pv']) ?><?= $chg($K['pv'], $PV['pv']) ?></b><span>Səhifə baxışı</span></div>
  <div><b><?= $dur($K['act']) ?><?= $chg($K['act'], $PV['act']) ?></b><span>Orta müddət (aktiv)</span></div>
  <div><b><?= (int)$K['ses'] ? round((int)$K['pv'] / (int)$K['ses'], 1) : 0 ?></b><span>Səhifə / giriş</span></div>
  <div><b><?= $pct($K['bounce'], $K['ses']) ?>%<?= $chg($pct($K['bounce'], $K['ses']), $pct($PV['bounce'], $PV['ses']), true) ?></b><span>Bir səhifədən çıxan</span></div>
  <div><b><?= $n0($K['nv']) ?> / <?= $n0((int)$K['ses'] - (int)$K['nv']) ?></b><span>Yeni / qayıdan</span></div>
  <div><b><?= $pct($K['m'], $K['ses']) ?>% · <?= $pct($K['d'], $K['ses']) ?>%</b><span>Mobil · kompüter</span></div>
</div>
<div class="muted" style="font-size:12.5px;margin:-6px 0 12px">Faizlər əvvəlki eyni uzunluqlu dövrlə müqayisədir (<?= date('d.m.Y H:i', $f - ($t - $f) - 1) ?> — <?= date('d.m.Y H:i', $f - 1) ?>).</div>

<nav class="ss-tabs"><?php foreach ($tabs as $k => [$n, $ic]): ?><a class="<?= $tab === $k ? 'on' : '' ?>" href="<?= axca_h($qs(['tab' => $k])) ?>"><i class="bi <?= $ic ?>"></i> <?= $n ?></a><?php endforeach; ?></nav>

<?php if ($tab === 'umumi'): ?>
<section class="card" style="margin-bottom:14px"><h3>Gəlişlər — <?= axca_h($PER[$per]) ?> (<?= date('d.m.Y', $f) ?><?= date('Ymd', $f) !== date('Ymd', $t) ? ' — ' . date('d.m.Y', min($t, $now)) : '' ?>)</h3>
  <?= $chart ?><div class="ss-leg"><span><i style="background:#0d6efd"></i>Giriş</span><span><i style="background:#f59e0b"></i>Ziyarətçi</span><span><i style="background:#10b981"></i>Səhifə baxışı</span></div></section>
<div class="ss-grid">
  <section class="card"><h3>Haradan gəlirlər</h3><?= $bar(array_map(fn($r) => ['lbl' => $r['n'], 'ses' => $r['ses']], $S['src'])) ?><a href="<?= axca_h($qs(['tab' => 'menbe'])) ?>">Ətraflı →</a></section>
  <section class="card"><h3>Cihaz</h3><?= $bar(array_map(fn($r) => ['lbl' => $DEV[$r['n']] ?? $r['n'], 'ses' => $r['ses']], $S['dev'])) ?><h3 style="margin-top:14px">Ən çox baxılan səhifələr</h3>
    <?= $bar(array_map(fn($r) => ['lbl' => ($r['ti'] ?: $r['n']), 'ses' => $r['pv']], $pages), 'ses', 8) ?></section>
  <section class="card"><h3>Günün saatları</h3><?php $hr = array_fill(0, 24, 0); foreach ($S['hour'] as $r) $hr[(int)$r['n']] = (int)$r['ses']; $hm = max(1, max($hr)); ?>
    <div class="ss-hours"><?php foreach ($hr as $h => $v): ?><div style="height:<?= max(2, round(100 * $v / $hm)) ?>%" title="<?= $h ?>:00 — <?= $v ?> giriş"></div><?php endforeach; ?></div>
    <div class="ss-hl"><?php for ($h = 0; $h < 24; $h++): ?><span><?= $h % 3 === 0 ? $h : '' ?></span><?php endfor; ?></div>
    <h3 style="margin-top:14px">Həftənin günləri</h3><?php $WD = ['B.e', 'Ç.a', 'Ç', 'C.a', 'C', 'Ş', 'B']; $wd = array_fill(0, 7, 0); foreach ($S['wday'] as $r) $wd[(int)$r['n']] = (int)$r['ses']; ?>
    <?= $bar(array_map(fn($i) => ['lbl' => $WD[$i], 'ses' => $wd[$i]], range(0, 6)), 'ses', 7) ?></section>
</div>

<?php elseif ($tab === 'menbe'): ?>
<section class="card" style="margin-bottom:14px"><h3>Mənbələr</h3>
  <div class="muted" style="font-size:13px;margin:-4px 0 8px">Google, Instagram və s. — ziyarətçinin gəldiyi səhifəyə görə; «Birbaşa» — linki özü yazıb, saxlanmış linkdən, WhatsApp/Telegram tətbiqindən (onlar mənbəni göstərmir) gəlib. Google-da hansı sözlə axtarıldığını Google gizlədir — onu yalnız Google Search Console göstərir. Reklam linklərinə <code>?utm_source=instagram&amp;utm_campaign=…</code> əlavə etsəniz, burada ayrıca görünəcək.</div>
  <div class="scroll"><table class="rt ss-t" style="width:100%"><thead><tr><th>Mənbə</th><th class="num">Giriş</th><th class="num">Ziyarətçi</th><th class="num">Səhifə baxışı</th><th class="num">Orta müddət</th><th class="num">Bir səhifədən çıxan</th><th></th></tr></thead><tbody>
  <?php foreach ($S['src'] as $r): ?><tr><td><?= $si((string)$r['n']) ?> <b><?= axca_h($r['n']) ?></b></td><td class="num"><?= $n0($r['ses']) ?> <small class="muted"><?= $pct($r['ses'], $K['ses']) ?>%</small></td><td class="num"><?= $n0($r['vis']) ?></td><td class="num"><?= $n0($r['pv']) ?></td>
    <td class="num"><?= $dur($r['act']) ?></td><td class="num"><?= $pct($r['bounce'], $r['ses']) ?>%</td><td><a href="<?= axca_h($qs(['tab' => 'ziy', 'src' => $r['n']])) ?>">Kimlər →</a></td></tr><?php endforeach; ?>
  <?php if (!$S['src']): ?><tr><td colspan="7" class="empty">Bu dövrdə giriş yoxdur</td></tr><?php endif; ?>
  </tbody></table></div></section>
<div class="ss-grid">
  <section class="card"><h3>Gəldikləri saytlar</h3><?= $bar(array_map(fn($r) => ['lbl' => $r['n'], 'ses' => $r['ses']], $S['ref']), 'ses', 30) ?></section>
  <section class="card"><h3>Reklam kampaniyaları (utm)</h3><?= $bar(array_map(fn($r) => ['lbl' => str_replace('|', ' · ', trim($r['n'], '|')), 'ses' => $r['ses']], $S['utm']), 'ses', 20) ?></section>
  <section class="card"><h3>İlk açdıqları səhifə</h3><?= $bar(array_map(fn($r) => ['lbl' => $r['n'], 'ses' => $r['ses']], $S['land']), 'ses', 20) ?></section>
</div>

<?php elseif ($tab === 'ziy'): $src = (string)($_GET['src'] ?? ''); $LL = $src !== '' ? array_values(array_filter($list, fn($r) => $r['src'] === $src)) : $list; ?>
<section class="card"><h3>Ziyarətçilər<?= $src !== '' ? ' — ' . axca_h($src) . ' <a href="' . axca_h($qs(['tab' => 'ziy'])) . '" style="font-size:13px">(hamısı)</a>' : '' ?> <span class="muted" style="font-weight:400;font-size:14px">· <?= count($LL) ?> giriş</span></h3>
  <div class="muted" style="font-size:13px;margin:-4px 0 8px">Sətrə basın — həmin girişdə hansı səhifələrə, nə qədər baxdığı, harada klikləməsi və bu ziyarətçinin istilik xəritəsi açılır.</div>
  <div class="scroll"><table class="rt ss-t" style="width:100%"><thead><tr><th>Vaxt</th><th>Haradan</th><th>Cihaz</th><th>İlk səhifə</th><th class="num">Səhifə</th><th class="num">Müddət</th><th class="num">Klik</th><th>Ziyarətçi</th></tr></thead><tbody>
  <?php foreach (array_slice($LL, 0, 1000) as $r): $live = (int)$r['t1'] >= $L['live']; ?>
    <tr class="ck" data-sid="<?= axca_h($r['sid']) ?>"><td><?= $live ? '<span class="ss-live"><i></i></span> ' : '' ?><?= date('d.m H:i', (int)$r['t0']) ?><div class="muted" style="font-size:12px"><?= axca_h($ago((int)$r['t1'])) ?></div></td>
      <td><?= $si((string)$r['src']) ?> <?= axca_h($r['src']) ?><?= $r['ref'] !== '' && !in_array($r['src'], ['Birbaşa'], true) ? '<div class="muted" style="font-size:12px">' . axca_h($r['ref']) . '</div>' : '' ?></td>
      <td><i class="bi <?= $DEVI[$r['dev']] ?? 'bi-laptop' ?>"></i> <?= axca_h($DEV[$r['dev']] ?? '') ?><div class="muted" style="font-size:12px"><?= axca_h($r['os'] . ' · ' . $r['br']) ?></div></td>
      <td style="max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= axca_h($r['land']) ?></td><td class="num"><?= (int)$r['pv'] ?></td><td class="num"><?= $dur($r['act']) ?></td><td class="num"><?= (int)$r['clk'] ?></td>
      <td><?= (int)$r['nses'] > 1 ? '<span class="ss-pill ret">' . (int)$r['nses'] . '-ci gəliş</span>' : '<span class="ss-pill new">yeni</span>' ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$LL): ?><tr><td colspan="8" class="empty">Bu dövrdə giriş yoxdur</td></tr><?php endif; ?>
  </tbody></table></div></section>

<?php elseif ($tab === 'sehife'): ?>
<section class="card" style="margin-bottom:14px"><h3>Səhifələr</h3>
  <div class="scroll"><table class="rt ss-t" style="width:100%"><thead><tr><th>Səhifə</th><th class="num">Baxış</th><th class="num">Ziyarətçi</th><th class="num">Orta müddət</th><th class="num">Orta scroll</th><th class="num">Klik</th><th></th></tr></thead><tbody>
  <?php foreach ($pages as $r): ?><tr><td><b><?= axca_h($r['ti'] ?: $r['n']) ?></b><div class="muted" style="font-size:12px"><a href="<?= axca_h(sr_site() . $r['n']) ?>" target="_blank" rel="noopener"><?= axca_h($r['n']) ?></a></div></td>
    <td class="num"><?= $n0($r['pv']) ?></td><td class="num"><?= $n0($r['vis']) ?></td><td class="num"><?= $dur($r['act']) ?></td><td class="num"><?= round((float)$r['sc']) ?>%</td><td class="num"><?= $n0($r['clk']) ?></td>
    <td><a class="btn ghost" style="padding:4px 10px" href="<?= axca_h($qs(['tab' => 'hm', 'path' => $r['n']])) ?>"><i class="bi bi-fire"></i> Xəritə</a></td></tr><?php endforeach; ?>
  <?php if (!$pages): ?><tr><td colspan="7" class="empty">Bu dövrdə baxış yoxdur</td></tr><?php endif; ?>
  </tbody></table></div></section>
<div class="ss-grid">
  <section class="card"><h3>Girdikləri səhifə (ilk)</h3><?= $bar(array_map(fn($r) => ['lbl' => $r['n'], 'ses' => $r['ses']], $S['land']), 'ses', 20) ?></section>
  <section class="card"><h3>Çıxdıqları səhifə (son)</h3><?= $bar(array_map(fn($r) => ['lbl' => $r['n'], 'ses' => $r['ses']], $S['exit']), 'ses', 20) ?></section>
</div>

<?php elseif ($tab === 'cihaz'): ?>
<div class="ss-grid">
  <section class="card"><h3>Cihaz</h3>
    <table class="rt ss-t" style="width:100%"><thead><tr><th>Cihaz</th><th class="num">Giriş</th><th class="num">Ziyarətçi</th><th class="num">Səhifə</th><th class="num">Orta müddət</th></tr></thead><tbody>
    <?php foreach ($S['dev'] as $r): ?><tr><td><i class="bi <?= $DEVI[$r['n']] ?? 'bi-laptop' ?>"></i> <?= axca_h($DEV[$r['n']] ?? $r['n']) ?></td><td class="num"><?= $n0($r['ses']) ?> <small class="muted"><?= $pct($r['ses'], $K['ses']) ?>%</small></td><td class="num"><?= $n0($r['vis']) ?></td><td class="num"><?= $n0($r['pv']) ?></td><td class="num"><?= $dur($r['act']) ?></td></tr><?php endforeach; ?>
    </tbody></table></section>
  <section class="card"><h3>Əməliyyat sistemi</h3><?= $bar(array_map(fn($r) => ['lbl' => $r['n'], 'ses' => $r['ses']], $S['os'])) ?></section>
  <section class="card"><h3>Brauzer</h3><?= $bar(array_map(fn($r) => ['lbl' => $r['n'], 'ses' => $r['ses']], $S['br'])) ?></section>
  <section class="card"><h3>Ekran ölçüsü</h3><?= $bar(array_map(fn($r) => ['lbl' => $r['n'], 'ses' => $r['ses']], $S['scr'])) ?></section>
</div>

<?php elseif ($tab === 'hm'): $hp = (string)($_GET['path'] ?? ($pages[0]['n'] ?? '/')); ?>
<section class="card">
  <h3>İstilik xəritəsi</h3>
  <div class="muted" style="font-size:13px;margin:-4px 0 10px">Saytın səhifəsi olduğu kimi açılır, üstündə: <b>Kliklər</b> — harada basıblar (qırmızı — ən çox); <b>Hərəkət</b> — kursorun gəzdiyi yerlər (yalnız kompüter); <b>Scroll</b> — ziyarətçilərin neçə faizi səhifənin hansı yerinə qədər enib. Cihazı seçin: mobil və kompüterdə səhifə fərqli düzülür.</div>
  <div class="ss-hmc">
    <select id="hmPath" aria-label="Səhifə"><?php $seenP = false; foreach ($pages as $r): $seenP = $seenP || $r['n'] === $hp; ?><option value="<?= axca_h($r['n']) ?>"<?= $r['n'] === $hp ? ' selected' : '' ?>><?= axca_h(($r['ti'] ?: $r['n']) . ' — ' . $r['n'] . ' (' . $r['pv'] . ')') ?></option><?php endforeach; ?>
      <?php if (!$seenP): ?><option value="<?= axca_h($hp) ?>" selected><?= axca_h($hp) ?></option><?php endif; ?></select>
    <span class="ss-seg" id="hmK"><button type="button" data-k="c" class="on">Kliklər</button><button type="button" data-k="m">Hərəkət</button><button type="button" data-k="s">Scroll</button></span>
    <span class="ss-seg" id="hmD"><button type="button" data-d="d" class="<?= $dv !== 'm' && $dv !== 't' ? 'on' : '' ?>"><i class="bi bi-laptop"></i> Kompüter</button><button type="button" data-d="m" class="<?= $dv === 'm' ? 'on' : '' ?>"><i class="bi bi-phone"></i> Mobil</button><button type="button" data-d="t" class="<?= $dv === 't' ? 'on' : '' ?>"><i class="bi bi-tablet"></i> Planşet</button></span>
    <span id="hmWho" class="ss-pill" style="<?= isset($_GET['v']) || isset($_GET['s']) ? '' : 'display:none' ?>"></span>
  </div>
  <div class="ss-hmw">
    <div class="ss-frame" id="hmBox"><div class="empty" id="hmMsg" style="padding:30px">Yüklənir…</div><iframe id="hmF" title="İstilik xəritəsi" loading="lazy"></iframe></div>
    <div><div id="hmInfo" class="muted" style="font-size:14px"></div><h4 style="margin:12px 0 6px">Ən çox klik edilən yerlər</h4><div id="hmTop" style="font-size:13.5px"></div><h4 style="margin:12px 0 6px">Scroll dərinliyi</h4><div id="hmSc" class="ss-sc"></div></div>
  </div>
</section>
<?php endif; ?>

<div class="ss-modal" id="ssM" hidden><div><div style="display:flex;justify-content:space-between;gap:10px;align-items:start"><h3 id="ssMT" style="margin:0">Ziyarət</h3><button class="btn ghost" type="button" onclick="document.getElementById('ssM').hidden=true">✕</button></div><div id="ssMB">Yüklənir…</div></div></div>

<script>
(() => {
  const Q = new URLSearchParams(location.search), base = <?= json_encode(['p' => $per, 'f' => $_GET['f'] ?? '', 't' => $_GET['t'] ?? ''], JSON_UNESCAPED_UNICODE) ?>;
  const SITE = <?= json_encode(sr_site(), JSON_UNESCAPED_SLASHES) ?>, DEV = <?= json_encode($DEV, JSON_UNESCAPED_UNICODE) ?>;
  const h = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const dur = s => { s = Math.round(+s || 0); return s < 60 ? s + ' san' : s < 3600 ? Math.floor(s / 60) + ' dəq ' + (s % 60) + ' san' : Math.floor(s / 3600) + ' saat ' + Math.floor(s % 3600 / 60) + ' dəq'; };
  const dt = t => { const d = new Date(t * 1000); return d.toLocaleDateString('az-AZ', { day: '2-digit', month: '2-digit' }) + ' ' + d.toTimeString().slice(0, 5); };
  const tm = t => new Date(t * 1000).toTimeString().slice(0, 8);
  const qs = o => '?' + new URLSearchParams(Object.entries(Object.assign({}, base, o)).filter(([, v]) => v !== '' && v != null)).toString();
  const M = document.getElementById('ssM'), MB = document.getElementById('ssMB'), MT = document.getElementById('ssMT');
  const hmLink = (path, o) => qs(Object.assign({ tab: 'hm', path, p: '365', f: '', t: '' }, o));   // tək ziyarətçi/giriş: bütün il
  function sesHTML(j, one) {
    const S = j.ses, P = j.pv, C = j.clk, cbp = {}; C.forEach(c => (cbp[c.pid] = cbp[c.pid] || []).push(c));
    return S.map(s => { const pv = P.filter(p => p.sid === s.sid);
      return `<div style="margin:12px 0 4px"><b>${dt(s.t0)}</b> · ${h(s.src)}${s.ref ? ' (' + h(s.ref) + ')' : ''}${s.utm ? ' · ' + h(s.utm.replace(/\|/g, ' ')) : ''} · ${h(DEV[s.dev] || '')} · ${h(s.os)} · ${h(s.br)} · ${s.sw}×${s.sh} · ${pv.length} səhifə · <b>${dur(s.act)}</b>
        ${one ? '' : ` · <a href="#" data-ses="${h(s.sid)}">aç</a>`}</div>
        <div class="ss-tl">${pv.map(p => `<div><b>${h(p.ti || p.path)}</b> <span class="muted">${h(p.path)}</span><div class="muted" style="font-size:13px">${tm(p.t)} · baxdı ${dur(p.act)} · scroll ${p.sc}% · ${p.nc} klik
          · <a href="${hmLink(p.path, { s: s.sid, d: s.dev })}">bu girişin xəritəsi</a> · <a href="${hmLink(p.path, { v: s.vid, d: s.dev })}">bu ziyarətçinin xəritəsi</a></div>
          ${(cbp[p.pid] || []).length ? `<div class="ck">Kliklədi: ${(cbp[p.pid] || []).map(c => `<span title="${h(c.sel)}">${tm(c.t)} ${h(c.tx || '(boş yer)')}</span>`).join('')}</div>` : ''}</div>`).join('') || '<div class="muted">Səhifə yoxdur</div>'}</div>`; }).join('');
  }
  async function openSes(sid) {
    M.hidden = false; MB.innerHTML = 'Yüklənir…'; MT.textContent = 'Ziyarət';
    const j = await fetch(qs({ ajax: 'ses1', id: sid })).then(r => r.json()).catch(() => null);
    if (!j || !j.ok) { MB.innerHTML = '<div class="msg-err">Alınmadı</div>'; return; }
    const s = j.ses[0];
    MT.innerHTML = `Ziyarətçi <span class="ss-pill">${h(s.vid)}</span>`;
    MB.innerHTML = sesHTML(j, true) + `<div style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap"><button class="btn" type="button" id="ssAll"><i class="bi bi-clock-history"></i> Bu ziyarətçinin bütün gəlişləri</button>
      <a class="btn ghost" href="${hmLink(s.land, { v: s.vid, d: s.dev })}"><i class="bi bi-fire"></i> Bu ziyarətçinin istilik xəritəsi</a></div><div id="ssAllB"></div>`;
    document.getElementById('ssAll').onclick = async () => { const b = document.getElementById('ssAllB'); b.innerHTML = 'Yüklənir…';
      const v = await fetch(qs({ ajax: 'vis', id: s.vid })).then(r => r.json()).catch(() => null);
      b.innerHTML = v && v.ok ? `<h4 style="margin:16px 0 0">Bütün gəlişləri (${v.ses.length})</h4>` + sesHTML(v, false) : '<div class="msg-err">Alınmadı</div>'; };
  }
  document.addEventListener('click', e => { const tr = e.target.closest('tr.ck[data-sid]'); if (tr) { openSes(tr.dataset.sid); return; }
    const a = e.target.closest('[data-ses]'); if (a) { e.preventDefault(); openSes(a.dataset.ses); } });
  M.addEventListener('click', e => { if (e.target === M) M.hidden = true; });
  addEventListener('keydown', e => { if (e.key === 'Escape') M.hidden = true; });

  // ---------- istilik xəritəsi ----------
  const F = document.getElementById('hmF'); if (!F) return;
  const st = { path: document.getElementById('hmPath').value, k: 'c', d: (document.querySelector('#hmD .on') || {}).dataset ? document.querySelector('#hmD .on').dataset.d : 'd', v: Q.get('v') || '', s: Q.get('s') || '' };
  const W = { d: 1366, m: 390, t: 820 }, box = document.getElementById('hmBox'), msg = document.getElementById('hmMsg');
  let fh = 1200;
  const fit = () => { const w = W[st.d], sc = Math.min(1, (box.clientWidth - 2) / w); F.style.width = w + 'px'; F.style.height = fh + 'px'; F.style.transform = `scale(${sc})`;
    box.style.height = Math.min(fh * sc + 4, innerHeight * 0.8) + 'px'; F.parentElement.style.minHeight = '200px'; };
  addEventListener('resize', fit);
  addEventListener('message', e => { if (e.data && e.data.t === 'axca-hm' && e.source === F.contentWindow) { fh = Math.max(600, Math.min(20000, +e.data.h || 1200)); fit(); } });
  async function load() {
    msg.hidden = false; msg.textContent = 'Yüklənir…';
    const who = document.getElementById('hmWho'); who.style.display = st.v || st.s ? '' : 'none';
    who.innerHTML = st.v ? `Tək ziyarətçi: ${h(st.v)} <a href="#" id="hmAll">× hamısı</a>` : st.s ? `Tək giriş: ${h(st.s)} <a href="#" id="hmAll">× hamısı</a>` : '';
    const a = document.getElementById('hmAll'); if (a) a.onclick = ev => { ev.preventDefault(); st.v = st.s = ''; load(); };
    const j = await fetch(qs({ ajax: 'hm', path: st.path, k: st.k, d: st.d, v: st.v, s: st.s })).then(r => r.json()).catch(() => null);
    if (!j || !j.ok) { msg.textContent = (j && j.msg) || 'Alınmadı'; return; }
    fh = W[st.d] < 500 ? 2400 : 1600; F.src = j.src; fit(); F.onload = () => { msg.hidden = true; };
    document.getElementById('hmInfo').innerHTML = `<b>${j.n}</b> baxış · <b>${j.nclk}</b> klik · ${j.nmv} kursor nöqtəsi · orta ${dur(j.act)}` + (j.n ? '' : '<div class="msg-err" style="margin-top:6px">Bu cihazda, bu dövrdə bu səhifəyə baxış yoxdur — başqa cihaz və ya dövr seçin.</div>');
    const tot = j.top.reduce((a, r) => a + +r.n, 0) || 1;
    document.getElementById('hmTop').innerHTML = j.top.length ? j.top.map((r, i) => `<div class="ss-bar" title="${h(r.sel)}"><span class="l">${i + 1}. ${h(r.tx || r.sel.split('>').pop())}</span><span class="b"><i style="width:${Math.round(100 * r.n / j.top[0].n)}%"></i></span><span class="v">${r.n} <small>${Math.round(100 * r.n / tot)}% · ${r.vis} nəfər</small></span></div>`).join('') : '<div class="muted">Klik yoxdur</div>';
    const n0 = j.sc[0] || 0;
    document.getElementById('hmSc').innerHTML = n0 ? [4, 8, 10, 12, 16, 20].map(i => { const p = Math.round(100 * (j.sc[i] || 0) / n0); return `<div><span>${i * 5}%</span><i style="width:${p}%"></i><b>${p}%</b></div>`; }).join('') + '<div class="muted" style="display:block;margin-top:4px">səhifənin həmin hissəsinə qədər enənlər</div>' : '<div class="muted">—</div>';
  }
  document.getElementById('hmPath').onchange = e => { st.path = e.target.value; load(); };
  document.querySelectorAll('#hmK button').forEach(b => b.onclick = () => { document.querySelectorAll('#hmK button').forEach(x => x.classList.toggle('on', x === b)); st.k = b.dataset.k; load(); });
  document.querySelectorAll('#hmD button').forEach(b => b.onclick = () => { document.querySelectorAll('#hmD button').forEach(x => x.classList.toggle('on', x === b)); st.d = b.dataset.d; load(); });
  if (Q.get('d') && W[Q.get('d')]) st.d = Q.get('d');
  document.querySelectorAll('#hmD button').forEach(x => x.classList.toggle('on', x.dataset.d === st.d));
  load();
})();
</script>
<?php axca_layout_end();
