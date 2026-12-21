<?php
declare(strict_types=1);
/**
 * Sayt: şablon yoxlaması — saytdakı hər şablon üçün nə hazırdır, nə çatmır (render, təmiz fon, rəng renderləri,
 * sayt seçimləri, başlanğıc hal) və mühərrikdə yüzlərlə/minlərlə formada (ölçü × rəng × şablon seçimi) qurulub yoxlanır:
 * xəta, 0/mənfi ölçülü detal, qiymət 0, ekrandakı ölçü ilə 3D-nin uyğunsuzluğu, mühərrikin «səhv» xəbərdarlıqları.
 * Yoxlama brauzerin arxa planında (Web Worker) gedir — səhifə donmur; nəticə ERP-də saxlanır (sa_get 'yoxla').
 */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/sayt_render_lib.php';
require_once __DIR__ . '/inc/sayt_ayar_lib.php';
require_once __DIR__ . '/inc/skaf_var_lib.php';

// nəticələri yadda saxla (JS hər neçə şablondan bir göndərir)
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $j = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($j) || !axca_csrf_ok((string)($j['csrf'] ?? ''))) { echo json_encode(['ok' => false, 'msg' => 'Sessiya yenilənib']); exit; }
    $cur = (array)sa_get($conn, 'yoxla', []);
    if (!empty($j['reset'])) $cur = [];
    foreach ((array)($j['res'] ?? []) as $k => $r) if (preg_match('/^[\w-]{1,64}$/', (string)$k) && is_array($r)) $cur[(string)$k] = $r;
    $s = json_encode($cur, JSON_UNESCAPED_UNICODE);
    if (strlen($s) > 3000000) { echo json_encode(['ok' => false, 'msg' => 'Nəticə çox böyükdür']); exit; }
    echo json_encode(['ok' => sa_set($conn, 'yoxla', $cur)]); exit;
}

$cat = sr_catalog();
$ren = sr_active($conn);
$sec = (array)sa_get($conn, 'secim', []);
$hid = array_flip(sa_hidden_cats($conn));
$res = (array)sa_get($conn, 'yoxla', []);
// saytın qiymət ayarları (qiyməti saytdakı kimi hesablamaq üçün)
$ch = curl_init(sr_site() . '/api/ayar.php'); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 6]);
$ay = json_decode((string)curl_exec($ch), true); curl_close($ch);
$settings = is_array($ay) && is_array($ay['settings'] ?? null) ? $ay['settings'] : null;

$rows = []; $cats = [];
foreach ($cat as $m) {
    $k = (string)$m['k']; $r = $ren[$k] ?? []; $cols = array_values(array_map(fn($c) => ['id' => (string)$c['id'], 'n' => (string)$c['n']], (array)($m['cols'] ?? [])));
    $cr = 0; foreach ($cols as $c) if (!empty($r['c'][$c['id']])) $cr++;
    $s = $sec[$k] ?? null; $g = (string)($m['g'] ?? '');
    $cats[$g] = (string)($m['gn'] ?? $g);
    $rows[] = ['k' => $k, 'n' => (string)$m['n'], 'g' => $g, 'vis' => !isset($hid[$g]), 'cols' => $cols,
        'r' => !empty($r['bagli']) || !empty($r['aciq']), 'st' => !empty($r['studio']), 'cr' => $cr,
        'sec' => is_array($s), 'secOn' => is_array($s) ? count((array)($s['on'] ?? [])) : 0, 'secOff' => is_array($s) ? count((array)($s['off'] ?? [])) : 0, 'def' => is_array($s) && !empty($s['def'])];
}
$csrf = axca_csrf();
$app = sk_app_url();

axca_layout_start('Sayt: şablon yoxlaması', 'saytyoxla');
?>
<style>
.sy-bar{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:10px 0 12px}
.sy-bar select,.sy-bar input{padding:7px 9px;border:1px solid var(--border);border-radius:8px;background:var(--surface);color:inherit}
.sy-sum{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px;margin:0 0 12px}
.sy-sum div{background:var(--surface);border:1px solid var(--border);border-radius:12px;padding:9px 13px;cursor:pointer}.sy-sum div.on{outline:2px solid #0d6efd}
.sy-sum b{display:block;font-size:22px}.sy-sum span{font-size:12.5px;opacity:.72}
.sy-prog{height:8px;background:#0d6efd1a;border-radius:6px;overflow:hidden;margin:0 0 6px}.sy-prog i{display:block;height:100%;width:0;background:#0d6efd;transition:width .2s}
.sy-t{width:100%}.sy-t td,.sy-t th{font-size:13.5px;vertical-align:top}.sy-t td.c{text-align:center;white-space:nowrap}
.sy-ok{color:#15803d}.sy-no{color:#c0392b}.sy-wa{color:#b45309}.sy-mu{opacity:.45}
.sy-st{display:inline-block;padding:2px 8px;border-radius:999px;font-weight:600;font-size:12px;white-space:nowrap;cursor:pointer}
.sy-st.ok{background:#22c55e22;color:#15803d}.sy-st.wa{background:#f59e0b26;color:#b45309}.sy-st.er{background:#ef444422;color:#b91c1c}.sy-st.no{background:#64748b1a}.sy-st.run{background:#0d6efd1a;color:#0d6efd}
.sy-det td{background:#0d6efd08}.sy-det ul{margin:4px 0 6px 18px;padding:0}.sy-det li{margin:2px 0}.sy-det small{opacity:.65}
.sy-t tr.off td:first-child{opacity:.55}
</style>
<h1 style="margin:0">Sayt: şablon yoxlaması</h1>
<div class="muted" style="margin:6px 0 4px;font-size:14px">Hər şablonda nəyin hazır olduğunu (render, təmiz fon, rəng renderləri, sayt seçimləri, başlanğıc hal) və mühərrikdə <b>yüzlərlə–minlərlə formada</b> (müxtəlif en/hündürlük/dərinlik × hər rəng × şablonun seçimləri) problemsiz qurulub-qurulmadığını yoxlayır:
  xəta, ölçüsü 0/mənfi detal, qiymət 0, saytdakı ölçü ilə 3D-nin uyğunsuzluğu, mühərrikin «səhv» xəbərdarlıqları. Yoxlama arxa planda gedir — səhifə donmur; istəsəniz tək-tək, istəsəniz hamısını birdən. Nəticə yadda qalır.</div>
<?php if (!$cat): ?><div class="card msg-err">Saytın kataloqu alınmadı (<?= axca_h(sr_site()) ?>/api/katalog.php).</div><?php axca_layout_end(); return; endif; ?>
<?php if (!$settings): ?><div class="card" style="margin:8px 0"><b class="msg-err">Saytın qiymət ayarları alınmadı</b> — qiymət standart ayarlarla hesablanacaq.</div><?php endif; ?>

<div class="sy-sum" id="sySum"></div>
<div class="sy-bar">
  <select id="syCat" aria-label="Kateqoriya"><option value="">Bütün kateqoriyalar</option><?php foreach ($cats as $g => $n): ?><option value="<?= axca_h($g) ?>"><?= axca_h($n) ?><?= isset($hid[$g]) ? ' (saytda gizli)' : '' ?></option><?php endforeach; ?></select>
  <input id="syQ" type="search" placeholder="Axtar: ad və ya açar" aria-label="Axtar">
  <label style="font-size:14px">Hər şablonda <select id="syN" aria-label="Forma sayı"><option value="25">25 forma (sürətli)</option><option value="200" selected>200 forma</option><option value="1000">1000 forma</option><option value="3000">3000 forma (yavaş)</option></select></label>
  <button class="btn" type="button" id="syAll"><i class="bi bi-play-fill"></i> Görünənlərin hamısını yoxla</button>
  <button class="btn ghost" type="button" id="syStop" hidden><i class="bi bi-stop-fill"></i> Dayandır</button>
  <span id="syMsg" class="muted" style="font-size:13.5px"></span>
</div>
<div class="sy-prog" id="syProg" hidden><i></i></div>
<section class="card"><div class="scroll"><table class="rt sy-t"><thead><tr><th>Şablon</th><th>Kateqoriya</th><th class="c">Render</th><th class="c">Təmiz fon</th><th class="c">Rəng renderləri</th><th class="c">Sayt seçimləri</th><th class="c">Başlanğıc hal</th><th>Mühərrik yoxlaması</th><th></th></tr></thead><tbody id="syBody"></tbody></table></div></section>

<script>
(() => {
  const ROWS = <?= json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>, CATS = <?= json_encode($cats, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
  const RES = <?= json_encode((object)$res, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>, CSRF = <?= json_encode($csrf) ?>, APP = <?= json_encode($app, JSON_UNESCAPED_SLASHES) ?>;
  const SETTINGS = <?= json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>, SITE = <?= json_encode(sr_site(), JSON_UNESCAPED_SLASHES) ?>;
  const h = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const $ = s => document.querySelector(s), body = $('#syBody');
  let filt = '', open = new Set(), running = false, stop = false, queue = [], pend = {}, pendN = 0;

  // ---------- arxa plan (Web Worker): mühərrik ayrıca axında işləyir ----------
  const WSRC = `
let E = null, S = null;
const LIM = { W: [300, 4000], H: [300, 3000], D: [250, 900] };
function load(app) { try { importScripts(app + '/js/engine.min.js'); } catch (e) { importScripts(app + '/js/engine.js'); } E = self.Engine; }
function make(k, o) {
  if (E.tplEnsure) E.tplEnsure(S, k);
  let t = E.normCabinet(E.newCabinet(k, S, '', true), S);
  const D = E.cadTplDims(k, S) || { edit: {}, val: {} };
  const ch = ['W', 'H', 'D'].filter(a => D.edit[a] && +o[a] > 0 && +o[a] !== D.val[a]);
  if (ch.length || o.opt) {
    if (Array.isArray(t.panels)) { if (t.gen) { ch.forEach(a => { t.gen[a] = Math.round(+o[a]); }); if (o.opt && E.tplSet) E.tplSet(t.gen, o.opt[0], o.opt[1]); E.genSync(t); } }
    else ch.forEach(a => { t[a] = Math.round(+o[a]); });
    t = E.normCabinet(t, S);
  }
  if (o.col) { E.ensureDecor(S, o.col); t.body = o.col; t.facade = o.col; t = E.normCabinet(t, S); }
  return t;
}
function sizeOf(b) {
  const o = b.origin || { x: 0, y: 0, z: 0 }, P = b.parts.filter(p => p.box && !p.hidden);
  if (!P.length) return { W: b.W || 0, H: b.H || 0, D: b.D || 0 };
  const mn = a => Math.min(...P.map(p => p.box[a] + o[a])), mx = (a, s) => Math.max(...P.map(p => p.box[a] + o[a] + p.box[s]));
  return { W: Math.round(mx('x', 'sx') - mn('x')), H: Math.round(mx('y', 'sy') - mn('y')), D: Math.round(mx('z', 'sz') - mn('z')) };
}
const rnd = (a, b, st) => Math.round((a + Math.random() * (b - a)) / st) * st;
function desc(o, m) { const p = []; ['W', 'H', 'D'].forEach(a => { if (o[a]) p.push({ W: 'E', H: 'H', D: 'D' }[a] + ' ' + Math.round(o[a] / 10) + ' sm'); });
  if (o.col) { const c = (m.cols || []).find(x => x.id === o.col); p.push('rəng: ' + (c ? c.n : o.col)); } if (o.opt) p.push(o.optN + ': ' + o.optV); return p.join(', ') || 'şablonun öz halı'; }
function run(m, N) {
  // eyni növ problem bir sətirdə: say + ən pis nümunə
  const t0 = Date.now(), k = m.k, iss = {}, add = (lvl, msg, o, key, w) => { key = key || msg; const x = iss[key] || (iss[key] = { lvl, msg, n: 0, ex: desc(o, m), w: -1 }); x.n++;
    if (w != null && w > x.w) { x.w = w; x.msg = msg; x.ex = desc(o, m); } };
  let D = null, base = null, b0 = null;
  try { D = E.cadTplDims(k, S) || { edit: {}, val: {} }; base = make(k, {}); b0 = E.build(base, S); }
  catch (e) { return { k, at: Date.now() / 1000 | 0, n: 1, ms: Date.now() - t0, iss: [{ lvl: 'er', msg: 'Şablon ümumiyyətlə qurulmur: ' + String(e && e.message || e).slice(0, 160), n: 1, ex: 'şablonun öz halı' }] }; }
  const s0 = sizeOf(b0), val = {}; ['W', 'H', 'D'].forEach(a => { val[a] = D.val[a] || s0[a]; });
  const lim0 = a => [Math.max(LIM[a][0], Math.round(val[a] * 0.4 / 10) * 10), Math.min(LIM[a][1], Math.max(val[a] * 2, val[a] + 600))];
  const ax = ['W', 'H', 'D'].filter(a => D.edit[a]);
  // saytdakı kimi: sürgü şablonun çata bilmədiyi ölçüyə qədər getmir (shop.js capFit ilə eyni qayda)
  const LM = {}, FX = {}; ax.forEach(a => { const [mn0, mx0] = lim0(a), of = Math.abs(s0[a] - val[a]) <= 100 ? s0[a] - val[a] : 0;
    const mk = v => make(k, { [a]: v - of });
    const real = v => { try { const s = sizeOf(E.build(mk(v), S))[a]; return isFinite(s) ? s : NaN; } catch (e) { return NaN; } };
    const near = v => { const s = real(v); return isFinite(s) && Math.abs(s - v) <= 100; };
    const stuck = (v, dir) => { const s = real(v); if (!isFinite(s) || Math.abs(s - v) <= 20) return null; const t = real(v + dir * 50); return isFinite(t) && Math.abs(s - t) < 10 ? s : null; };
    const edge = (good, bad, ok) => { while (Math.abs(bad - good) > 10) { const m = Math.round((good + bad) / 20) * 10; if (m === good || m === bad) break; if (ok(m)) good = m; else bad = m; } return good; };
    const v0 = Math.min(mx0, Math.max(mn0, Math.round((val[a] + of) / 10) * 10));
    const hi0 = stuck(mx0, -1), lo0 = stuck(mn0, 1);
    if (hi0 != null && lo0 != null && Math.abs(hi0 - lo0) < 30) { FX[a] = 1; return; }   // saytda sabit ölçü kimi göstərilir
    let mn = mn0, mx = mx0;
    if (near(v0)) {
      if (!near(mx)) mx = edge(v0, mx, near);
      if (!near(mn)) mn = edge(v0, mn, near);
      const hi = stuck(mx, -1), lo = stuck(mn, 1);
      if (hi != null && hi > mn + 50 && hi < mx) mx = Math.floor(hi / 10) * 10;
      if (lo != null && lo < mx - 50 && lo > mn) mn = Math.ceil(lo / 10) * 10;
    }
    if (E.logicIssues) { const errs = v => { try { const t = mk(v); return (E.logicIssues(t, E.build(t, S), S) || []).filter(x => x.lvl === 'err' || x.lvl === 'error').length; } catch (e) { return 99; } };
      const e0 = errs(v0), ok = v => errs(v) <= e0;
      if (!ok(mn)) mn = edge(v0, mn, ok); if (!ok(mx)) mx = edge(v0, mx, ok); }
    LM[a] = [mn - (mn !== mn0 ? of : 0), mx - (mx !== mx0 ? of : 0)]; });
  const lim = a => LM[a] || lim0(a);
  for (let i = ax.length - 1; i >= 0; i--) if (FX[ax[i]]) ax.splice(i, 1);
  let opts = []; try { opts = E.tplOpts ? E.tplOpts(base) : []; } catch (e) { opts = []; }
  const optVals = []; opts.forEach(q => { const vs = q.ty === 'seg' ? (q.o || []).map(x => Array.isArray(x) ? x[0] : (x && x.v != null ? x.v : x)) : q.ty === 'tog' ? [0, 1] : q.ty === 'rng' ? [q.min, q.max, Math.round((q.min + q.max) / 2)] : [];
    vs.forEach(v => optVals.push([q.id, v, (q.grp ? q.grp + ' — ' : '') + q.n, String(v)])); });
  // formalar: əvvəlcə sistemli (hər ölçünün min/max/orta, hər rəng, hər seçim), sonra qarışıq təsadüfi
  const V = [{}];
  ax.forEach(a => { const [mn, mx] = lim(a); [mn, mx, Math.round((mn + mx) / 20) * 10, val[a]].forEach(v => V.push({ [a]: v })); });
  (m.cols || []).forEach(c => V.push({ col: c.id }));
  optVals.forEach(([id, v, n, vs]) => V.push({ opt: [id, v], optN: n, optV: vs }));
  while (V.length < N) { const o = {};
    if (ax.length && Math.random() < 0.3) { const a = ax[Math.floor(Math.random() * ax.length)], [mn, mx] = lim(a); o[a] = rnd(mn, mx, 10); V.push(o); continue; }   // tək ölçü: ölçü uyğunluğu üçün
    ax.forEach(a => { const [mn, mx] = lim(a); if (Math.random() < 0.8) o[a] = rnd(mn, mx, 10); });
    if (m.cols && m.cols.length && Math.random() < 0.5) o.col = m.cols[Math.floor(Math.random() * m.cols.length)].id;
    if (optVals.length && Math.random() < 0.5) { const q = optVals[Math.floor(Math.random() * optVals.length)]; o.opt = [q[0], q[1]]; o.optN = q[2]; o.optV = q[3]; }
    V.push(o); }
  const off = { W: [], H: [], D: [] }; let pmin = Infinity, pmax = 0, slow = 0, done = 0;
  for (const o of V.slice(0, N)) {
    let t, b; const tb = Date.now();
    try { t = make(k, o); b = E.build(t, S); } catch (e) { add('er', 'Qurulmur (xəta): ' + String(e && e.message || e).slice(0, 140), o); done++; continue; }
    done++;
    if (Date.now() - tb > 2500) slow++;
    const P = (b.parts || []).filter(p => p.box && !p.hidden);
    if (!P.length) { add('er', 'Heç bir detal yoxdur (boş şkaf)', o); continue; }
    const bad = P.find(p => ['x', 'y', 'z', 'sx', 'sy', 'sz'].some(f => !isFinite(p.box[f])) || p.box.sx <= 0 || p.box.sy <= 0 || p.box.sz <= 0);
    if (bad) add('er', 'Ölçüsü 0, mənfi və ya hesablanmayan detal: ' + (bad.name || bad.note || bad.id || 'detal'), o);
    try { const prj = { cabinets: [t] }, cut = E.cutList(prj, S), cs = E.costing(prj, S, cut, E.nestAll(cut, S)), p = cs ? +cs.final : NaN;
      if (!isFinite(p) || p <= 0) add('er', 'Qiymət hesablanmır (0 və ya boş)', o); else { pmin = Math.min(pmin, p); pmax = Math.max(pmax, p); }
    } catch (e) { add('er', 'Kəsim/qiymət xətası: ' + String(e && e.message || e).slice(0, 140), o); }
    // yalnız həmin ölçü dəyişdirilən formalar: başqa ölçü dəyişəndə (künc rəfi: dərinlik eni də dəyişir) sayt göstərişi özü yeniləyir
    const sz = sizeOf(b), dk = ['W', 'H', 'D'].filter(a => o[a]); ['W', 'H', 'D'].forEach(a => { if (ax.includes(a) && !o.col && !o.opt && (!dk.length || (dk.length === 1 && dk[0] === a))) off[a].push([sz[a] - (o[a] || val[a]), o]); });
    try { (E.logicIssues(t, b, S) || []).forEach(x => { if (x.lvl === 'err' || x.lvl === 'error') add('wa', 'Mühərrik xəbərdarlığı: ' + String(x.msg).slice(0, 140), o, 'lg:' + String(x.msg).replace(/\\d+(\\.\\d+)?/g, '#').slice(0, 120)); }); } catch (e) { /* yox */ }
  }
  // ekrandakı ölçü ilə 3D-nin uyğunluğu: fərq sabit qalmalıdır (sayt onu nəzərə alır); dəyişirsə, slayder başqa, 3D başqa göstərir
  const NM = { W: 'En', H: 'Hündürlük', D: 'Dərinlik' }, sm = v => Math.round(v / 10) + ' sm';
  ['W', 'H', 'D'].forEach(a => { const L = off[a]; if (L.length < 2) return; const d0 = L[0][0];
    let up = null, dn = null;   // böyütdükdə / kiçiltdikdə 3D yazılanı izləmir
    L.forEach(([d, o]) => { if (o === L[0][1] || Math.abs(d) <= 100) return; /* ±10 sm-ə qədər fərqi sayt özü düzəldir (göstəriş 3D-yə uyğunlaşır) */ const req = o[a] || val[a], got = req + d - d0;
      if (req > val[a]) { if (!up || got > up.cap) up = { cap: got, n: (up ? up.n : 0) }; up.n++; add('wa', '', o, 'up' + a, Math.abs(d - d0)); }
      else { if (!dn || got < dn.cap) dn = { cap: got, n: (dn ? dn.n : 0) }; dn.n++; add('wa', '', o, 'dn' + a, Math.abs(d - d0)); } });
    const [mn, mx] = lim(a);
    if (up) iss['up' + a].msg = NM[a] + ' saytda ' + sm(mx) + '-ə qədər seçilir, amma şablon təxminən ' + sm(up.cap) + '-dən çox böyümür — slayder bir ölçü, 3D başqa ölçü göstərir';
    if (dn) iss['dn' + a].msg = NM[a] + ' saytda ' + sm(mn) + '-ə qədər kiçildilir, amma şablon təxminən ' + sm(dn.cap) + '-dən az kiçilmir — slayder bir ölçü, 3D başqa ölçü göstərir';
    if (Math.abs(d0) > 100) add('wa', NM[a] + ': 3D yazılan ölçüdən ' + Math.round(d0) + ' mm fərqlidir', {}); });
  if (slow) add('wa', 'Yavaş qurulur (2,5 saniyədən çox): ' + slow + ' formada', {});
  const L = Object.values(iss).sort((a, b) => (a.lvl === b.lvl ? b.n - a.n : a.lvl === 'er' ? -1 : 1)).slice(0, 25).map(({ lvl, msg, n, ex }) => ({ lvl, msg, n, ex }));
  return { k, at: Date.now() / 1000 | 0, n: done, ms: Date.now() - t0, p: isFinite(pmin) ? [Math.round(pmin), Math.round(pmax)] : null, iss: L };
}
onmessage = e => { const d = e.data;
  try { if (d.t === 'init') { load(d.app); S = E.normSettings(d.settings || {}); postMessage({ t: 'ready', n: Object.keys(E.PRESETS).length }); return; }
    if (d.t === 'run') postMessage({ t: 'res', r: run(d.m, d.N) }); }
  catch (er) { postMessage({ t: 'res', r: { k: d.m && d.m.k, at: Date.now() / 1000 | 0, n: 0, ms: 0, iss: [{ lvl: 'er', msg: 'Yoxlama alınmadı: ' + String(er && er.message || er).slice(0, 160), n: 1, ex: '' }] } }); } };
`;
  let W = null, ready = null, cb = null;
  function worker() {
    if (ready) return ready;
    W = new Worker(URL.createObjectURL(new Blob([WSRC], { type: 'text/javascript' })));
    ready = new Promise((ok, no) => { W.onmessage = e => { if (e.data.t === 'ready') ok(e.data.n); else if (e.data.t === 'res' && cb) { const f = cb; cb = null; f(e.data.r); } };
      W.onerror = e => { no(e); }; W.postMessage({ t: 'init', app: APP, settings: SETTINGS }); });
    return ready;
  }
  const check = m => new Promise(ok => { cb = ok; W.postMessage({ t: 'run', m: { k: m.k, cols: m.cols }, N: +$('#syN').value }); });

  // ---------- cədvəl ----------
  const stOf = r => { const x = RES[r.k]; if (!x) return 'no'; const e = (x.iss || []).filter(i => i.lvl === 'er').length; return e ? 'er' : (x.iss || []).length ? 'wa' : 'ok'; };
  const yes = (b, t) => b ? `<span class="sy-ok" title="${h(t || 'var')}">✓</span>` : `<span class="sy-no" title="yoxdur">✗</span>`;
  const ago = t => { if (!t) return ''; const d = Date.now() / 1000 - t; return d < 3600 ? Math.max(1, Math.round(d / 60)) + ' dəq əvvəl' : d < 86400 ? Math.round(d / 3600) + ' saat əvvəl' : new Date(t * 1000).toLocaleDateString('az-AZ'); };
  function stHTML(r) {
    if (running && queue[0] === r.k) return '<span class="sy-st run">yoxlanır…</span>';
    const x = RES[r.k], s = stOf(r); if (!x) return '<span class="sy-st no">yoxlanmayıb</span>';
    const ne = (x.iss || []).filter(i => i.lvl === 'er').length, nw = (x.iss || []).length - ne;
    const t = s === 'ok' ? `✓ ${x.n} forma problemsiz` : (ne ? `✗ ${ne} xəta` : '') + (ne && nw ? ' · ' : '') + (nw ? `⚠ ${nw} xəbərdarlıq` : '');
    return `<span class="sy-st ${s}" data-open="${h(r.k)}">${t}</span><div class="muted" style="font-size:11.5px">${x.n} forma · ${Math.round(x.ms / 1000)} san · ${ago(x.at)}${x.p ? ` · ${x.p[0]}–${x.p[1]} ₼` : ''}</div>`;
  }
  function vis() { const c = $('#syCat').value, q = $('#syQ').value.trim().toLowerCase();
    return ROWS.filter(r => (!c || r.g === c) && (!q || (r.n + ' ' + r.k).toLowerCase().includes(q)) && (!filt || pass(r, filt))); }
  function pass(r, f) { return f === 'ren' ? !r.r : f === 'st' ? !r.st : f === 'cr' ? r.cr < r.cols.length : f === 'sec' ? !r.sec : f === 'def' ? !r.def : f === 'er' ? stOf(r) === 'er' : f === 'wa' ? stOf(r) === 'wa' : f === 'no' ? stOf(r) === 'no' : true; }
  function sum() {
    const A = ROWS, n = f => A.filter(r => pass(r, f)).length;
    const S = [['', A.length, 'Hamısı'], ['er', n('er'), 'Xətalı'], ['wa', n('wa'), 'Xəbərdarlıq'], ['no', n('no'), 'Yoxlanmayıb'], ['ren', n('ren'), 'Render yoxdur'], ['st', n('st'), 'Təmiz fon yoxdur'], ['cr', n('cr'), 'Rəng renderi çatmır'], ['sec', n('sec'), 'Sayt seçimi təyin edilməyib'], ['def', n('def'), 'Başlanğıc hal yoxdur']];
    $('#sySum').innerHTML = S.map(([f, v, t]) => `<div class="${filt === f ? 'on' : ''}" data-f="${f}"><b class="${f === 'er' && v ? 'sy-no' : f === 'wa' && v ? 'sy-wa' : ''}">${v}</b><span>${t}</span></div>`).join('');
  }
  function draw() {
    sum(); const L = vis();
    body.innerHTML = L.map(r => {
      const x = RES[r.k], det = open.has(r.k) && x ? `<tr class="sy-det"><td colspan="9">${(x.iss || []).length ? '<ul>' + x.iss.map(i => `<li class="${i.lvl === 'er' ? 'sy-no' : 'sy-wa'}"><b>${h(i.msg)}</b> <small>— ${i.n} formada, məsələn: ${h(i.ex)}</small></li>`).join('') + '</ul>' : `<div class="sy-ok" style="padding:4px 0">Bütün ${x.n} forma problemsiz quruldu.</div>`}</td></tr>` : '';
      return `<tr class="${r.vis ? '' : 'off'}"><td><b>${h(r.n)}</b><div class="muted" style="font-size:12px"><a href="${h(SITE)}/dizayn/${encodeURIComponent(r.k)}" target="_blank" rel="noopener">${h(r.k)}</a>${r.vis ? '' : ' · saytda gizli kateqoriya'}</div></td>
        <td>${h(CATS[r.g] || r.g)}</td><td class="c">${yes(r.r)}</td><td class="c">${yes(r.st)}</td>
        <td class="c">${r.cols.length ? `<span class="${r.cr >= r.cols.length ? 'sy-ok' : r.cr ? 'sy-wa' : 'sy-no'}">${r.cr}/${r.cols.length}</span>` : '<span class="sy-mu">—</span>'}</td>
        <td class="c">${r.sec ? `<span class="sy-ok" title="${r.secOn} proqram seçimi açılıb, ${r.secOff} adi seçim gizlədilib">✓ <small>${r.secOn}/${r.secOff}</small></span>` : '<span class="sy-mu" title="standart: hamısı görünür, proqram seçimləri gizli">—</span>'}</td>
        <td class="c">${r.def ? '<span class="sy-ok">✓</span>' : '<span class="sy-mu">—</span>'}</td>
        <td>${stHTML(r)}</td>
        <td style="white-space:nowrap"><button class="btn ghost" type="button" style="padding:3px 9px" data-one="${h(r.k)}" ${running ? 'disabled' : ''}>Yoxla</button>
          <a class="btn ghost" style="padding:3px 9px" href="sayt_render.php?q=${encodeURIComponent(r.k)}" title="Renderlər"><i class="bi bi-images"></i></a>
          <a class="btn ghost" style="padding:3px 9px" href="sayt_secim.php?k=${encodeURIComponent(r.k)}" title="Sayt seçimləri"><i class="bi bi-sliders"></i></a></td></tr>${det}`;
    }).join('') || '<tr><td colspan="9" class="empty">Bu süzgəcə uyğun şablon yoxdur</td></tr>';
  }
  const save = async (force) => { if (!pendN || (!force && pendN < 5)) return; const res = pend; pend = {}; pendN = 0;
    try { const j = await fetch(location.pathname, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ csrf: CSRF, res }) }).then(r => r.json());
      if (!j.ok) $('#syMsg').textContent = 'Nəticə yadda saxlanmadı: ' + (j.msg || ''); } catch (e) { $('#syMsg').textContent = 'Nəticə yadda saxlanmadı (şəbəkə)'; } };
  async function runList(keys) {
    if (running || !keys.length) return;
    running = true; stop = false; queue = keys.slice(); $('#syStop').hidden = false; $('#syAll').disabled = true; $('#syProg').hidden = false;
    $('#syMsg').textContent = 'Mühərrik yüklənir…'; draw();
    try { await worker(); } catch (e) { $('#syMsg').textContent = 'Mühərrik yüklənmədi (' + APP + ')'; running = false; $('#syStop').hidden = true; $('#syAll').disabled = false; return; }
    const tot = keys.length, t0 = Date.now(); let i = 0;
    while (queue.length && !stop) {
      const k = queue[0], m = ROWS.find(r => r.k === k); draw();
      const left = i ? Math.round((Date.now() - t0) / i * (tot - i) / 1000) : 0;
      $('#syMsg').textContent = `${i + 1}/${tot}: ${m.n}` + (left ? ` · təxminən ${left > 90 ? Math.round(left / 60) + ' dəq' : left + ' san'} qalıb` : '');
      const r = await check(m); RES[k] = r; pend[k] = r; pendN++; i++; queue.shift(); open.delete(k); if (tot === 1) open.add(k);
      $('#syProg i').style.width = Math.round(100 * i / tot) + '%'; await save(false);
    }
    await save(true); running = false; queue = []; $('#syStop').hidden = true; $('#syAll').disabled = false;
    const L = keys.map(k => RES[k]).filter(Boolean), ne = L.filter(x => (x.iss || []).some(q => q.lvl === 'er')).length, nw = L.filter(x => (x.iss || []).length && !(x.iss || []).some(q => q.lvl === 'er')).length;
    $('#syMsg').textContent = (stop ? 'Dayandırıldı. ' : 'Hazırdır. ') + `${i} şablon yoxlandı: ${ne} xətalı, ${nw} xəbərdarlıqlı, ${i - ne - nw} problemsiz.`;
    setTimeout(() => { $('#syProg').hidden = true; $('#syProg i').style.width = '0'; }, 1500); draw();
  }
  $('#syAll').onclick = () => { const L = vis(); if (L.length > 30 && !confirm(`${L.length} şablon × ${$('#syN').value} forma yoxlanacaq. Səhifə donmayacaq, amma bu vaxt aparacaq. Başlayaq?`)) return; runList(L.map(r => r.k)); };
  $('#syStop').onclick = () => { stop = true; $('#syMsg').textContent = 'Cari şablon bitəndən sonra dayanacaq…'; };
  $('#syCat').onchange = draw; $('#syQ').oninput = draw;
  document.addEventListener('click', e => {
    const f = e.target.closest('#sySum [data-f]'); if (f) { filt = f.dataset.f; draw(); return; }
    const o = e.target.closest('[data-one]'); if (o) { runList([o.dataset.one]); return; }
    const d = e.target.closest('[data-open]'); if (d) { const k = d.dataset.open; open.has(k) ? open.delete(k) : open.add(k); draw(); }
  });
  addEventListener('beforeunload', e => { if (running) { e.preventDefault(); e.returnValue = ''; } });
  draw();
})();
</script>
<?php axca_layout_end();
