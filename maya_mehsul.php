<?php
declare(strict_types=1);
/**
 * Məhsulun maya dəyəri, marja və tövsiyə olunan marja (yalnız admin).
 * Birbaşa xərc (material alış qiyməti × istifadə olunan sahə, furnitura) tətbiqin mühərriki ilə brauzerdə (Web Worker) hesablanır,
 * alış xərci faizi və sabit xərclər serverdə (xərclər, maaşlar, sabit aylıq xərclər). Hər gün hər məhsulun mayası bazada saxlanır.
 */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/maya_mehsul_lib.php';
require_once __DIR__ . '/inc/sayt_render_lib.php';
require_once __DIR__ . '/inc/skaf_var_lib.php';
require_once __DIR__ . '/inc/web_lib.php';
$isAdmin = in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true);
if (!$isAdmin) { http_response_code(403); axca_layout_start('Məhsulun mayası', 'mayam'); echo '<div class="card">Bu səhifə yalnız admin üçündür.</div>'; axca_layout_end(); exit; }
mm_ensure($conn);
$today = date('Y-m-d'); $who = (string)($_SESSION['ad'] ?? $_SESSION['username'] ?? 'admin');

// brauzerin hesabladığı gündəlik maya (hər məhsul üçün bu günün qiyməti yazılır / yenilənir)
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && str_starts_with((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
    header('Content-Type: application/json; charset=utf-8');
    $j = json_decode((string)file_get_contents('php://input', false, null, 0, 2000000), true);
    if (!is_array($j) || !axca_csrf_ok((string)($j['csrf'] ?? ''))) { echo json_encode(['ok' => false, 'msg' => 'Sessiya yenilənib']); exit; }
    $st = $conn->prepare('REPLACE INTO maya_mehsul_gun (tarix, k, birbasa, alis, sabit, maya) VALUES (?,?,?,?,?,?)'); $n = 0;
    foreach ((array)($j['rows'] ?? []) as $r) {
        $k = (string)($r['k'] ?? ''); if (!preg_match('/^[\w-]{1,64}$/', $k)) continue;
        $b = round((float)($r['birbasa'] ?? 0), 2); $a = round((float)($r['alis'] ?? 0), 2); $s = round((float)($r['sabit'] ?? 0), 2); $m = round($b + $a + $s, 2);
        if ($m <= 0 || $m > 1e7) continue;
        $st->bind_param('ssdddd', $today, $k, $b, $a, $s, $m); $st->execute(); $n++;
    }
    $st->close(); echo json_encode(['ok' => true, 'n' => $n]); exit;
}

$flash = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $do = (string)($_POST['do'] ?? ''); $num = fn(string $k, float $min, float $max) => max($min, min($max, (float)str_replace(',', '.', (string)($_POST[$k] ?? 0))));
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $flash = [false, 'Sessiya yenilənib, yenidən cəhd edin.'];
    elseif ($do === 'cfg') {
        mm_set($conn, 'say', (string)$num('say', 1, 100000)); mm_set($conn, 'bolgu', ($_POST['bolgu'] ?? '') === 'deyer' ? 'deyer' : 'say');
        mm_set($conn, 'hedef', (string)$num('hedef', 0, 500)); mm_set($conn, 'gun', (string)(int)$num('gun', 1, 31));
        mm_set($conn, 'alis_def', (string)$num('alis_def', 0, 100)); mm_set($conn, 'alis_isci', (string)$num('alis_isci', 0, 1e7)); mm_set($conn, 'band', (string)$num('band', 0, 50));
        $tp = []; foreach ((array)($_POST['rol'] ?? []) as $t => $r) if (in_array($r, ['material', 'alis', 'sabit', 'xaric'], true)) $tp[mb_substr((string)$t, 0, 80)] = $r;
        ma_set($conn, 'mm_tipler', json_encode($tp, JSON_UNESCAPED_UNICODE)); $flash = [true, 'Ayarlar saxlandı.'];
    } elseif ($do === 'alisq') {
        $q = []; foreach ((array)($_POST['q'] ?? []) as $id => $v) { $v = trim((string)$v); if ($v !== '' && preg_match('/^[\w-]{1,64}$/', (string)$id) && (float)str_replace(',', '.', $v) > 0) $q[(string)$id] = round((float)str_replace(',', '.', $v), 2); }
        ma_set($conn, 'mm_alisq', json_encode($q)); $flash = [true, 'Alış qiymətləri saxlandı.'];
    } elseif ($do === 'marja') {
        $pct = $num('pct', -50, 1000); $bas = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['bas'] ?? '')) ? (string)$_POST['bas'] : $today; $qd = mb_substr(trim((string)($_POST['qeyd'] ?? '')), 0, 190);
        $st = $conn->prepare('INSERT INTO maya_marja (bas, pct, qeyd, kim) VALUES (?,?,?,?)'); $st->bind_param('sdss', $bas, $pct, $qd, $who); $st->execute(); $st->close();
        $flash = [true, 'Marja ' . rtrim(rtrim(number_format($pct, 2, '.', ''), '0'), '.') . '% — ' . $bas . ' tarixindən qüvvədədir.'];
    } elseif ($do === 'marja_del') { $conn->query('DELETE FROM maya_marja WHERE id=' . (int)($_POST['id'] ?? 0)); $flash = [true, 'Silindi.']; }
    elseif ($do === 'sayt') { mm_set($conn, 'sayt', !empty($_POST['on']) ? '1' : '0'); $flash = [true, !empty($_POST['on']) ? 'Saytda qiymət artıq maya + marja ilə hesablanır (1–2 dəqiqəyə).' : 'Saytda qiymət yenidən tətbiqin hesabı ilə.']; }
}

$cfg = mm_cfg($conn); $R = mm_rates($conn, $cfg); $mj = mm_marja_at($conn, $today);
$cloud = web_cfg($conn); $settings = $cloud['settings'] ?? null;
$mats = []; foreach ((array)($settings['materials'] ?? []) as $m) if (is_array($m) && !empty($m['id']) && !isset($mats[$m['id']])) $mats[(string)$m['id']] = ['n' => (string)($m['name'] ?? $m['id']), 'p' => (float)($m['price'] ?? 0), 'm2' => (float)($m['m2'] ?? 0)];
$cat = []; foreach (sr_catalog() as $m) $cat[] = ['k' => (string)$m['k'], 'n' => (string)$m['n'], 'g' => (string)($m['gn'] ?? $m['g'] ?? '')];
// dövrlər: keçən təqvim ayı və son N gün
$pm0 = date('Y-m-01', strtotime(date('Y-m-01') . ' -1 month')); $pme = date('Y-m-t', strtotime($pm0));
$d0 = date('Y-m-d', strtotime("-" . ($cfg['gun'] - 1) . " days"));
$C30 = mm_costs($conn, $cfg, date('Y-m-d', strtotime('-29 days')), $today);
$Cm = mm_costs($conn, $cfg, $pm0, $pme);
$Cd = mm_costs($conn, $cfg, $d0, $today);
$Cd['diger'] = round($C30['diger'] * $cfg['gun'] / 30, 2); $Cd['ust'] = round($Cd['maas'] + $Cd['sabit'] + $Cd['diger'], 2);   // qısa dövrdə dəyişkən xərclər 30 günlük ortalama ilə
$periods = [
    ['id' => 'ay', 'ad' => 'Keçən ay (' . $pm0 . ' — ' . $pme . ')', 'C' => $Cm, 'sold' => mm_sold($conn, $pm0, $pme)],
    ['id' => 'gun', 'ad' => 'Son ' . $cfg['gun'] . ' gün (' . $d0 . ' — ' . $today . ')', 'C' => $Cd, 'sold' => mm_sold($conn, $d0, $today)],
];
$marjaHist = d_rows($conn, 'SELECT id, bas, pct, qeyd, kim FROM maya_marja ORDER BY bas DESC, id DESC LIMIT 40');
// statistika: son 30 gün və aylar üzrə (min / maks / orta), satış sayı (layihədəki şablon adına görə)
$stat = []; foreach (d_rows($conn, "SELECT k, MIN(maya) mn, MAX(maya) mx, AVG(maya) av, COUNT(*) n FROM maya_mehsul_gun WHERE tarix >= DATE_SUB(CURDATE(), INTERVAL 29 DAY) GROUP BY k") as $r) $stat[$r['k']] = ['mn' => (float)$r['mn'], 'mx' => (float)$r['mx'], 'av' => round((float)$r['av'], 2), 'n' => (int)$r['n']];
$monthly = []; foreach (d_rows($conn, "SELECT k, DATE_FORMAT(tarix,'%Y-%m') ym, MIN(maya) mn, MAX(maya) mx, AVG(maya) av, COUNT(*) n FROM maya_mehsul_gun WHERE tarix >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH) GROUP BY k, ym ORDER BY ym DESC") as $r) $monthly[$r['k']][] = ['ym' => $r['ym'], 'mn' => (float)$r['mn'], 'mx' => (float)$r['mx'], 'av' => round((float)$r['av'], 2), 'n' => (int)$r['n']];
$salesK = [];   // [k][ym] = satış sayı
foreach (mm_sold($conn, date('Y-m-01', strtotime('-11 months')), $today) as $o) foreach ((array)$o['cabs'] as $cb) if (is_array($cb) && !empty($cb['kind'])) { $ym = substr($o['td'], 0, 7); $salesK[(string)$cb['kind']][$ym] = ($salesK[(string)$cb['kind']][$ym] ?? 0) + 1; }
$rolAd = ['material' => 'Material (birbaşa)', 'alis' => 'Alış xərci (maşın, yol)', 'sabit' => 'Sabit xərc (bölünür)', 'xaric' => 'Hesaba düşmür'];
$csrf = axca_csrf(); $app = sk_app_url(); $m = fn(float $v) => d_money($v);
axca_layout_start('Məhsulun mayası', 'mayam');
?>
<style>
.mm-g{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:10px;margin:12px 0}
.mm-g .card b{display:block;font-size:22px;margin-top:2px}.mm-g .card small{opacity:.72;font-size:12.5px}
.mm-f{display:flex;gap:10px;flex-wrap:wrap;align-items:end}.mm-f label{font-size:13px}.mm-f .inp{width:120px}
.mm-t{width:100%;border-collapse:collapse;font-size:14px}.mm-t th,.mm-t td{padding:7px 8px;border-bottom:1px solid var(--border);text-align:left;vertical-align:top}.mm-t .n{text-align:right;white-space:nowrap}
.mm-t tr.det td{background:var(--surface);font-size:13px}.mm-t tr.pr{cursor:pointer}.mm-t tr.pr:hover td{background:rgba(13,110,253,.05)}
.mm-rec{font-size:28px;font-weight:800}.mm-ok{color:var(--good)}.mm-bad{color:var(--bad)}
.mm-st{font-size:13px;opacity:.8}.mm-bar{height:6px;border-radius:3px;background:var(--border);overflow:hidden;margin:8px 0}.mm-bar i{display:block;height:100%;background:#0d6efd;width:0}
.mm-frm{font-size:13px;line-height:1.7;opacity:.85}
</style>
<h1 style="margin:0 0 6px">Məhsulun maya dəyəri və marja</h1>
<div class="muted" style="font-size:14px">Bir ədəd məhsulun mayası = <b>material</b> (alış qiyməti × istifadə olunan sahə payı) + <b>furnitura</b> + <b>alış xərci</b> (maşın, alışa gedən işçi) + <b>sabit xərc payı</b> (maaş, icarə, vergi, işıq, su ÷ aylıq satış). Hər gün bazada saxlanır; satış və xərc yazıldıqca dəqiqləşir.</div>
<?php if ($flash): ?><div class="card" style="margin-top:12px"><b class="<?= $flash[0] ? 'msg-ok' : 'msg-err' ?>"><?= axca_h($flash[1]) ?></b></div><?php endif; ?>
<?php if (!$settings): ?><div class="card" style="margin-top:12px"><b class="msg-err">Tətbiqin ayarları (material və furnitura qiymətləri) tapılmadı</b> — mühərrikin standart qiymətləri işlədilir.</div><?php endif; ?>

<div class="mm-g">
  <div class="card"><small>Bu ay sabit xərclər (bölünən)</small><b><?= axca_h($m($R['ust'])) ?></b><small>maaş <?= axca_h($m($R['maas'])) ?> · sabit <?= axca_h($m($R['sabit'])) ?> · digər <?= axca_h($m($R['diger'])) ?></small></div>
  <div class="card"><small>1 məhsula sabit xərc</small><b><?= $R['mode'] === 'say' ? axca_h($m($R['perUnit'])) : axca_h($R['pctOfDirect'] . '%') ?></b><small><?= $R['mode'] === 'say' ? 'aylıq ' . (int)$cfg['say'] . ' məhsula bölünür' : 'birbaşa xərcin faizi (aylıq material alışına görə)' ?></small></div>
  <div class="card"><small>Alış xərci (maşın, işçi)</small><b><?= axca_h((string)$R['alisPct']) ?>%</b><small>materialın üstünə · <?= $R['C']['material'] > 0 ? 'bu ayın faktiki rəqəmi' : 'standart (bu ay material alışı yazılmayıb)' ?></small></div>
  <div class="card"><small>Qüvvədə olan marja</small><b><?= $mj ? axca_h(rtrim(rtrim(number_format($mj['pct'], 2, '.', ''), '0'), '.')) . '%' : '—' ?></b><small><?= $mj ? axca_h($mj['bas']) . ' tarixindən' : 'hələ qoyulmayıb' ?></small></div>
</div>

<section class="card" id="recBox"><h3 style="margin-top:0">Tövsiyə olunan marja — faktiki satışa görə</h3>
<div class="mm-frm">Hədəf: xərclərin üstünə <b><?= axca_h((string)$cfg['hedef']) ?>%</b> xalis mənfəət. Tövsiyə = (faktiki xərc × (1 + hədəf)) ÷ (satılan məhsulların təxmini mayası) − 1. Satış az olanda sabit xərc az məhsula düşür — tövsiyə artır.</div>
<div class="mm-bar"><i id="recP"></i></div><div id="recOut" class="muted">Hesablanır…</div></section>

<section class="card" style="margin-top:12px;padding:0"><h3 style="margin:14px">Məhsullar (<?= count($cat) ?>) <small class="muted" id="prSt" style="font-weight:400;font-size:13px"></small></h3>
<div style="padding:0 14px 8px" class="mm-f"><input class="inp" id="q" placeholder="Axtar…" style="width:200px"><span class="muted" style="font-size:13px">Sətirə basın — aylar üzrə statistika.</span></div>
<div class="scroll"><table class="mm-t" id="prT"><thead><tr><th>Məhsul</th><th class="n">Material + furnitura</th><th class="n">Alış xərci</th><th class="n">Sabit pay</th><th class="n">Maya (±)</th><th class="n">30 gün: aralıq</th><th class="n">Satış (bu ay)</th><th class="n">Qiymət (maya + marja)</th></tr></thead><tbody><tr><td colspan="8" class="muted">Hesablanır…</td></tr></tbody></table></div></section>

<section class="card" style="margin-top:12px"><h3 style="margin-top:0">Marja</h3>
<form method="post" class="mm-f"><input type="hidden" name="csrf" value="<?= axca_h($csrf) ?>"><input type="hidden" name="do" value="marja">
<label>Maya üstünə marja, %<br><input class="inp" name="pct" id="mjIn" inputmode="decimal" required placeholder="30"></label>
<label>Bu tarixdən<br><input class="inp" type="date" name="bas" value="<?= axca_h(date('Y-m-d', strtotime('monday this week')) < $today ? $today : date('Y-m-d', strtotime('monday this week'))) ?>" style="width:150px"></label>
<label>Qeyd<br><input class="inp" name="qeyd" placeholder="Məs.: yanvar kampaniyası" style="width:220px"></label><button class="btn" type="submit">Qoy</button>
<button class="btn ghost" type="button" id="mjRec" hidden></button></form>
<table class="mm-t" style="margin-top:10px"><thead><tr><th>Tarixdən</th><th class="n">Marja</th><th>Qeyd</th><th>Kim</th><th></th></tr></thead><tbody>
<?php foreach ($marjaHist as $h): ?><tr><td><?= axca_h((string)$h['bas']) ?><?= $mj && $h['bas'] === $mj['bas'] && (float)$h['pct'] === $mj['pct'] ? ' <b class="mm-ok">· qüvvədə</b>' : ((string)$h['bas'] > $today ? ' <span class="muted">· gələcək</span>' : '') ?></td><td class="n"><b><?= axca_h(rtrim(rtrim(number_format((float)$h['pct'], 2, '.', ''), '0'), '.')) ?>%</b></td><td><?= axca_h((string)$h['qeyd']) ?></td><td class="muted"><?= axca_h((string)$h['kim']) ?></td>
<td><form method="post" onsubmit="return confirm('Silinsin?')"><input type="hidden" name="csrf" value="<?= axca_h($csrf) ?>"><input type="hidden" name="do" value="marja_del"><input type="hidden" name="id" value="<?= (int)$h['id'] ?>"><button class="btn ghost" style="padding:2px 8px">×</button></form></td></tr><?php endforeach; ?>
<?php if (!$marjaHist): ?><tr><td colspan="5" class="muted">Marja hələ qoyulmayıb.</td></tr><?php endif; ?></tbody></table>
<form method="post" class="mm-f" style="margin-top:12px"><input type="hidden" name="csrf" value="<?= axca_h($csrf) ?>"><input type="hidden" name="do" value="sayt">
<label style="display:flex;gap:8px;align-items:center;font-size:14px"><input type="checkbox" name="on" value="1" <?= !empty($cfg['sayt']) ? 'checked' : '' ?> onchange="this.form.submit()"> <b>Saytda (axca.az) qiymət = maya + qüvvədə olan marja</b></label>
<span class="muted" style="font-size:13px"><?= $mj ? 'Bağlı olsa — tətbiqin «Sayt» qiymət seçimləri işləyir.' : 'Əvvəl marja qoyun.' ?></span></form></section>

<details class="card" style="margin-top:12px" <?= $mats && !$cfg['alisq'] ? 'open' : '' ?>><summary style="cursor:pointer"><b>Material alış qiymətləri</b> <span class="muted">(1 list üçün; boş — tətbiqdəki qiymət)</span></summary>
<form method="post" style="margin-top:10px"><input type="hidden" name="csrf" value="<?= axca_h($csrf) ?>"><input type="hidden" name="do" value="alisq">
<div class="muted" style="font-size:13px;margin-bottom:8px">Məs.: laminat 60 ₼-a alınıb, rəfə 1/3 hissəsi gedirsə — mayaya 20 ₼ düşür (istifadə olunan m² + tətbiqdəki itki faizi). Furnitura tətbiqdəki qiymətlərlə hesablanır.</div>
<table class="mm-t"><thead><tr><th>Material</th><th class="n">Tətbiqdə</th><th class="n">Alış qiyməti, ₼</th></tr></thead><tbody>
<?php foreach ($mats as $id => $mt): ?><tr><td><?= axca_h($mt['n']) ?></td><td class="n muted"><?= $mt['m2'] > 0 ? axca_h($m($mt['m2'])) . ' / m²' : axca_h($m($mt['p'])) ?></td><td class="n"><input class="inp" name="q[<?= axca_h($id) ?>]" inputmode="decimal" style="width:100px;text-align:right" value="<?= isset($cfg['alisq'][$id]) ? axca_h((string)$cfg['alisq'][$id]) : '' ?>" placeholder="<?= axca_h((string)($mt['m2'] > 0 ? $mt['m2'] : $mt['p'])) ?>"></td></tr><?php endforeach; ?>
<?php if (!$mats): ?><tr><td colspan="3" class="muted">Tətbiqdə material siyahısı tapılmadı.</td></tr><?php endif; ?></tbody></table>
<button class="btn" type="submit" style="margin-top:10px">Saxla</button></form></details>

<details class="card" style="margin-top:12px"><summary style="cursor:pointer"><b>Hesablama ayarları və xərc tipləri</b></summary>
<form method="post" style="margin-top:10px"><input type="hidden" name="csrf" value="<?= axca_h($csrf) ?>"><input type="hidden" name="do" value="cfg">
<div class="mm-f">
<label>Təxmini aylıq satış (məhsul)<br><input class="inp" name="say" value="<?= axca_h((string)$cfg['say']) ?>"></label>
<label>Sabit xərc bölgüsü<br><select class="inp" name="bolgu" style="width:230px"><option value="say" <?= $cfg['bolgu'] === 'say' ? 'selected' : '' ?>>Hər məhsula bərabər</option><option value="deyer" <?= $cfg['bolgu'] === 'deyer' ? 'selected' : '' ?>>Material dəyərinə mütənasib</option></select></label>
<label>Hədəf xalis mənfəət, %<br><input class="inp" name="hedef" value="<?= axca_h((string)$cfg['hedef']) ?>"></label>
<label>Günlük təhlil, gün<br><input class="inp" name="gun" value="<?= (int)$cfg['gun'] ?>"></label>
<label>Alış xərci (standart), %<br><input class="inp" name="alis_def" value="<?= axca_h((string)$cfg['alis_def']) ?>"></label>
<label>Alışa gedən işçinin aylıq payı, ₼<br><input class="inp" name="alis_isci" value="<?= axca_h((string)$cfg['alis_isci']) ?>"></label>
<label>Dəqiqlik zolağı, ±%<br><input class="inp" name="band" value="<?= axca_h((string)$cfg['band']) ?>"></label>
</div>
<div class="muted" style="font-size:13px;margin:8px 0">Alışa gedən işçinin payı: məs. işçinin maaşı 800 ₼, vaxtının 10%-i alışa gedirsə — 80 ₼. Bu, maaşdan çıxılmır; maaşı da sabit xərcdə qalırsa, sabit hissəni «Maya dəyəri» səhifəsində azaldın.</div>
<h4 style="margin:12px 0 6px">Xərc tipləri (son 30 gün)</h4>
<table class="mm-t"><thead><tr><th>Tip</th><th class="n">30 gün</th><th>Hesabda</th></tr></thead><tbody>
<?php $t30 = []; foreach ($C30['tip'] as $x) if (!isset($x['ayliq'])) $t30[$x['ad']] = $x['m']; foreach (mm_exp_types($conn) as $t): $rl = mm_role($cfg, $t); ?><tr><td><?= axca_h($t) ?></td><td class="n"><?= axca_h($m((float)($t30[$t] ?? 0))) ?></td><td><select class="inp" name="rol[<?= axca_h($t) ?>]" style="width:220px"><?php foreach ($rolAd as $rk => $rn): ?><option value="<?= $rk ?>" <?= $rl === $rk ? 'selected' : '' ?>><?= axca_h($rn) ?></option><?php endforeach; ?></select></td></tr><?php endforeach; ?>
<?php foreach ($C30['tip'] as $x) if (isset($x['ayliq'])): ?><tr><td><?= axca_h($x['ad']) ?> <small class="muted">sabit aylıq <?= axca_h($m($x['ayliq'])) ?></small></td><td class="n"><?= axca_h($m($x['m'])) ?></td><td class="muted">Sabit xərc — <a href="maya.php">Maya dəyəri</a> səhifəsində</td></tr><?php endif; ?>
<tr><td>İşçi maaşları <small class="muted">(<?= (int)$C30['isci'] ?> işçi)</small></td><td class="n"><?= axca_h($m($C30['maas'])) ?></td><td class="muted">Sabit xərc</td></tr></tbody></table>
<button class="btn" type="submit" style="margin-top:10px">Saxla</button></form></details>

<script>
(() => {
const D = <?= json_encode(['settings' => $settings, 'cat' => $cat, 'R' => ['alisPct' => $R['alisPct'], 'perUnit' => $R['perUnit'], 'pct' => $R['pctOfDirect'], 'mode' => $R['mode']],
  'alisq' => (object)$cfg['alisq'], 'band' => (float)$cfg['band'], 'hedef' => (float)$cfg['hedef'], 'marja' => $mj ? $mj['pct'] : null,
  'marjaHist' => array_map(fn($h) => ['bas' => $h['bas'], 'pct' => (float)$h['pct']], $marjaHist), 'stat' => (object)$stat, 'monthly' => (object)$monthly, 'salesK' => (object)$salesK,
  'periods' => array_map(fn($p) => ['id' => $p['id'], 'ad' => $p['ad'], 'C' => ['ust' => $p['C']['ust'], 'maas' => $p['C']['maas'], 'sabit' => $p['C']['sabit'], 'diger' => $p['C']['diger'], 'alisPct' => $p['C']['alisPct']], 'sold' => $p['sold']], $periods),
  'ym' => date('Y-m'), 'csrf' => $csrf, 'app' => $app], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
const $ = s => document.querySelector(s), esc = s => String(s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);
const money = v => { const n = Math.round(v * 100) / 100, [i, f] = Math.abs(n).toFixed(2).split('.'); return (n < 0 ? '−' : '') + i.replace(/\B(?=(\d{3})+(?!\d))/g, ' ') + (f === '00' ? '' : ',' + f) + ' ₼'; }, pc = v => String(Math.round(v * 10) / 10).replace('.', ',') + '%';
// sabit xərc payı birbaşa xərcə görə
const share = dir => D.R.mode === 'deyer' ? dir * D.R.pct / 100 : D.R.perUnit;
const mayaOf = dir => { const a = dir * D.R.alisPct / 100, s = share(dir); return { dir, a, s, m: dir + a + s }; };
const marjaAt = d => { const h = D.marjaHist.filter(x => x.bas <= d).sort((a, b) => a.bas < b.bas ? 1 : -1)[0]; return h ? h.pct : (D.marja != null ? D.marja : D.hedef); };

// mühərrik arxa planda: birbaşa xərc (material alış qiyməti, istifadə olunan m², furnitura; işçilik 0 — maaş sabit xərcdədir)
const src = `let E, S;
function load(app) { try { importScripts(app + '/js/engine.min.js'); } catch (e) { importScripts(app + '/js/engine.js'); } E = self.Engine; }
function dir(cabs) { const prj = { cabinets: cabs, price: { laborPct: 0, delivery: 0, discount: 0 } }, cut = E.cutList(prj, S), cs = E.costing(prj, S, cut, E.nestAll(cut, S), { mat: 'area', labor: 'pct' }); return cs.matTotal + cs.hwTotal + cs.metalTotal; }
onmessage = ev => { const d = ev.data;
  if (d.t === 'init') { load(d.app); const s = JSON.parse(JSON.stringify(d.settings || {})); (s.materials || []).forEach(m => { const q = d.alisq[m.id]; if (q > 0) { if (m.m2 > 0) m.m2 = q; else m.price = q; } }); S = E.normSettings(s); postMessage({ t: 'ready' }); return; }
  if (d.t === 'cat') { const out = {}; d.list.forEach((k, i) => { try { const c = E.normCabinet(E.newCabinet(k, S), S); out[k] = dir([c]); } catch (e) { out[k] = null; } if (i % 10 === 9) postMessage({ t: 'p', i: i + 1 }); }); postMessage({ t: 'cat', out }); return; }
  if (d.t === 'ord') { const out = {}; d.list.forEach(o => { try { out[o.id] = o.cabs.map(c => dir([E.normCabinet(c, S)])); } catch (e) { out[o.id] = null; } }); postMessage({ t: 'ord', out }); } };`;
const W = new Worker(URL.createObjectURL(new Blob([src], { type: 'text/javascript' })));
const ask = (msg, want, prog) => new Promise(res => { W.onmessage = e => { if (e.data.t === 'p' && prog) prog(e.data.i); else if (e.data.t === want) res(e.data); }; W.postMessage(msg); });
W.onerror = e => { $('#prT tbody').innerHTML = `<tr><td colspan="8" class="msg-err">Mühərrik yüklənmədi: ${esc(e.message || '')}</td></tr>`; $('#recOut').textContent = 'Mühərrik yüklənmədi.'; };

let ROWS = [];
function drawTable() {
  const q = ($('#q').value || '').toLowerCase(), mj = D.marja;
  $('#prT tbody').innerHTML = ROWS.filter(r => !q || (r.n + ' ' + r.g + ' ' + r.k).toLowerCase().includes(q)).map(r => {
    if (r.x == null) return `<tr><td>${esc(r.n)}</td><td colspan="7" class="muted">hesablanmadı</td></tr>`;
    const st = D.stat[r.k], sk = D.salesK[r.k] || {}, s30 = sk[D.ym] || 0;
    const band = Math.max(D.band, st && st.n >= 3 && st.av > 0 ? (st.mx - st.mn) / 2 / st.av * 100 : 0), lo = r.x.m * (1 - band / 100), hi = r.x.m * (1 + band / 100);
    const mon = (D.monthly[r.k] || []).map(x => `<tr><td>${esc(x.ym)}</td><td class="n">${money(x.mn)} — ${money(x.mx)}</td><td class="n">${money(x.av)}</td><td class="n">${x.n} gün</td><td class="n">${sk[x.ym] || 0}</td></tr>`).join('');
    return `<tr class="pr" data-k="${esc(r.k)}"><td><b>${esc(r.n)}</b><br><small class="muted">${esc(r.g)}</small></td><td class="n">${money(r.x.dir)}</td><td class="n">${money(r.x.a)}</td><td class="n">${money(r.x.s)}</td>
      <td class="n"><b>${money(r.x.m)}</b><br><small class="muted">±${pc(band)}: ${money(lo)}–${money(hi)}</small></td>
      <td class="n">${st ? `${money(st.mn)} — ${money(st.mx)}<br><small class="muted">orta ${money(st.av)} · ${st.n} gün</small>` : '<span class="muted">bu gündən</span>'}</td>
      <td class="n">${s30 || 0}</td><td class="n">${mj != null ? `<b>${money(Math.ceil(r.x.m * (1 + mj / 100) / 5) * 5)}</b><br><small class="muted">+${pc(mj)}</small>` : '<span class="muted">marja yoxdur</span>'}</td></tr>
      <tr class="det" data-d="${esc(r.k)}" hidden><td colspan="8">${mon ? `<table class="mm-t"><thead><tr><th>Ay</th><th class="n">Maya aralığı</th><th class="n">Orta maya</th><th class="n">Ölçülüb</th><th class="n">Satış</th></tr></thead><tbody>${mon}</tbody></table>` : 'Statistika bu gündən yığılır: səhifə hər gün açıldıqca mayanın o günkü qiyməti saxlanır.'}
      <div class="muted" style="margin-top:6px">Maya = material + furnitura ${money(r.x.dir)} + alış xərci ${pc(D.R.alisPct)} = ${money(r.x.a)} + sabit pay ${D.R.mode === 'deyer' ? pc(D.R.pct) + ' birbaşa xərcdən' : '(aylıq sabit xərc ÷ satış sayı)'} = ${money(r.x.s)}.</div></td></tr>`; }).join('') || '<tr><td colspan="8" class="muted">Tapılmadı.</td></tr>';
}
$('#q').addEventListener('input', drawTable);
$('#prT').addEventListener('click', e => { const tr = e.target.closest('tr.pr'); if (!tr) return; const d = $(`tr[data-d="${CSS.escape(tr.dataset.k)}"]`); if (d) d.hidden = !d.hidden; });

function rec(P, dirs) {
  // satılan sifarişlər: layihəsi olanların birbaşa xərci mühərriklə; olmayanların mayası satış qiymətindən (o günkü marja ilə)
  let est = 0, dirAct = 0, rev = 0, n = 0, nP = 0;
  P.sold.forEach(o => { rev += o.tot; const ds = dirs[o.id];
    if (Array.isArray(ds) && ds.length && ds.every(x => x != null)) { ds.forEach(d => { est += mayaOf(d).m; dirAct += d; }); n += ds.length; nP++; }
    else { const me = o.tot / (1 + marjaAt(o.td) / 100); est += me; const s = D.R.mode === 'deyer' ? 0 : D.R.perUnit, k = 1 + D.R.alisPct / 100 + (D.R.mode === 'deyer' ? D.R.pct / 100 : 0); dirAct += Math.max(0, (me - s) / k); n++; } });
  const cost = dirAct * (1 + P.C.alisPct / 100) + P.C.ust;
  return { est, cost, rev, n, nP, cnt: P.sold.length, need: est > 0 ? (cost * (1 + D.hedef / 100) / est - 1) * 100 : null, got: cost > 0 ? (rev / cost - 1) * 100 : null };
}

(async () => {
  await ask({ t: 'init', app: D.app, settings: D.settings, alisq: D.alisq }, 'ready');
  const ord = []; D.periods.forEach(p => p.sold.forEach(o => { if (Array.isArray(o.cabs) && o.cabs.length) ord.push({ id: o.id, cabs: o.cabs }); }));
  const od = (await ask({ t: 'ord', list: ord }, 'ord')).out;
  let best = null;
  $('#recOut').innerHTML = D.periods.map(p => { const r = rec(p, od);
    if (!r.cnt) return `<div style="margin:10px 0"><b>${esc(p.ad)}</b>: satış yoxdur — tövsiyə hesablanmır. Sabit xərc: ${money(p.C.ust)}.</div>`;
    if (p.id === 'ay' && r.need != null) best = r.need; if (best == null && r.need != null) best = r.need;
    return `<div style="margin:12px 0;padding:10px 0;border-top:1px solid var(--border)"><b>${esc(p.ad)}</b>
      <div class="mm-rec">${r.need != null ? pc(r.need) : '—'} <small class="muted" style="font-size:14px;font-weight:400">maya üstünə qoyulmalıdır</small></div>
      <div class="mm-frm">${r.cnt} sifariş, ${r.n} məhsul (${r.nP} sifarişin layihəsi var) · gəlir <b>${money(r.rev)}</b> · faktiki xərc <b>${money(r.cost)}</b> (material və furnitura ${money(r.cost - p.C.ust)}, sabit ${money(p.C.ust)}: maaş ${money(p.C.maas)}, sabit ${money(p.C.sabit)}, digər ${money(p.C.diger)}) ·
      satılanların təxmini mayası ${money(r.est)}<br>Faktiki nəticə: ${r.got != null ? `<b class="${r.got >= D.hedef ? 'mm-ok' : 'mm-bad'}">${r.got >= 0 ? 'xərcin üstünə ' + pc(r.got) + ' qazanılıb' : 'zərər — xərcin ' + pc(-r.got) + '-i qədər'}</b>` : '—'} (hədəf ${pc(D.hedef)}).</div></div>`; }).join('');
  if (best != null) { const b = $('#mjRec'); b.hidden = false; b.textContent = `Tövsiyəni yaz: ${pc(best)}`; b.onclick = () => { $('#mjIn').value = Math.ceil(best); $('#mjIn').focus(); }; }
  // məhsullar
  const list = D.cat.map(x => x.k);
  const cd = (await ask({ t: 'cat', list }, 'cat', i => { $('#recP').style.width = (i / list.length * 100) + '%'; $('#prSt').textContent = `${i} / ${list.length}`; })).out;
  $('#recP').style.width = '100%'; $('#prSt').textContent = '';
  ROWS = D.cat.map(c => Object.assign({}, c, { x: cd[c.k] != null && cd[c.k] > 0 ? mayaOf(cd[c.k]) : null }));
  drawTable();
  const rows = ROWS.filter(r => r.x).map(r => ({ k: r.k, birbasa: r.x.dir, alis: r.x.a, sabit: r.x.s }));
  try { const j = await (await fetch(location.pathname, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ csrf: D.csrf, rows }) })).json(); $('#prSt').textContent = j.ok ? `bu günün mayası saxlandı (${j.n})` : (j.msg || ''); } catch (e) { $('#prSt').textContent = 'saxlanmadı'; }
})();
})();
</script>
<?php axca_layout_end();
