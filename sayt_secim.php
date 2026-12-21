<?php
/**
 * sayt_secim.php - axca.az dizayn səhifəsində hər şablon üçün hansı seçimlərin görünəcəyi.
 * Sağda saytın özü açılır (?secim=1): şablonun bütün seçimləri (ölçülər, bölmələr, rənglər və proqramdakı öz seçimləri — metalın rəngi, profil…)
 * avtomatik bura gəlir. İşarəni götürmək — saytda gizlətmək; proqram seçimini işarələmək — saytda göstərmək.
 * Saxlanır: sayt_ayar['secim'] = {şablon: {off: [...], on: [...]}}; sayt skaf_api.php?a=websecim ilə oxuyur.
 */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/sayt_render_lib.php';
require_once __DIR__ . '/inc/sayt_ayar_lib.php';

$all = (array)sa_get($conn, 'secim', []);
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) { echo json_encode(['ok' => false, 'msg' => 'Sessiya yenilənib, səhifəni yeniləyin.'], JSON_UNESCAPED_UNICODE); exit; }
    $cl = fn($a) => array_values(array_unique(array_filter(array_map('strval', (array)$a), fn($x) => preg_match('/^[\w:.\-]{1,80}$/', $x))));
    $cfg = json_decode((string)($_POST['cfg'] ?? ''), true); $cfg = is_array($cfg) ? ['off' => $cl($cfg['off'] ?? []), 'on' => $cl($cfg['on'] ?? [])] : ['off' => [], 'on' => []];
    $keys = array_values(array_filter(array_map(fn($x) => preg_replace('/[^A-Za-z0-9_]/', '', (string)$x), (array)json_decode((string)($_POST['ks'] ?? '[]'), true)), fn($x) => $x !== ''));
    if (!$keys || count($keys) > 400) { echo json_encode(['ok' => false, 'msg' => 'Şablon seçilməyib.'], JSON_UNESCAPED_UNICODE); exit; }
    // başlanğıc hal (önizləmədə qurulan) yalnız açılan şablona yazılır; kateqoriyaya tətbiqdə hər şablonun öz halı qalır
    $dk = preg_replace('/[^A-Za-z0-9_]/', '', (string)($_POST['dk'] ?? '')); parse_str((string)($_POST['def'] ?? ''), $dq); $def = [];
    foreach (['W', 'H', 'D', 'pl'] as $x) if (isset($dq[$x]) && preg_match('/^\d{1,5}$/', (string)$dq[$x])) $def[$x] = (string)$dq[$x];
    foreach (['b', 'f'] as $x) if (isset($dq[$x]) && preg_match('/^[\w.\-]{1,60}$/', (string)$dq[$x])) $def[$x] = (string)$dq[$x];
    foreach (['s', 'g'] as $x) if (isset($dq[$x]) && preg_match('/^[A-Za-z0-9_\-]{1,6000}$/', (string)$dq[$x])) $def[$x] = (string)$dq[$x];
    foreach ($keys as $k) {
        $d = $k === $dk ? $def : (array)($all[$k]['def'] ?? []);
        $v = $cfg + ($d ? ['def' => $d] : []);
        if (!$v['off'] && !$v['on'] && !$d) unset($all[$k]); else $all[$k] = $v;
    }
    $ok = sa_set($conn, 'secim', (object)$all);
    // sayt keşi dərhal yenilənsin
    $ch = curl_init(sr_site() . '/api/secim.php?yenile=1'); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4]); curl_exec($ch); curl_close($ch);
    echo json_encode(['ok' => $ok, 'n' => count($keys)], JSON_UNESCAPED_UNICODE); exit;
}

$models = sr_catalog();
$cats = []; foreach ($models as $m) $cats[$m['g']] = $m['gn'];
$site = sr_site(); $csrf = axca_csrf();
axca_layout_start('Sayt: dizayn seçimləri', 'saytsecim');
?>
<style>
.ss-wrap{display:grid;grid-template-columns:260px minmax(0,1fr) 330px;gap:12px;align-items:start;margin-top:10px}
.ss-list{background:#fff;border:1px solid #e3e7ee;border-radius:12px;padding:8px;max-height:calc(100vh - 170px);overflow:auto;position:sticky;top:70px}
.ss-list input,.ss-list select{width:100%;padding:7px 9px;border:1px solid #d6dbe3;border-radius:8px;font:inherit;margin-bottom:6px}
.ss-list button{display:flex;justify-content:space-between;gap:6px;width:100%;text-align:left;background:none;border:0;border-radius:8px;padding:7px 9px;font:inherit;font-size:14px;cursor:pointer;color:#1e293b}
.ss-list button:hover{background:#f1f5f9}.ss-list button.on{background:#2563eb;color:#fff}
.ss-list button i{font-style:normal;font-size:11px;background:#16a34a;color:#fff;border-radius:10px;padding:1px 7px;align-self:center}
.ss-view{background:#fff;border:1px solid #e3e7ee;border-radius:12px;overflow:hidden;height:calc(100vh - 170px);min-height:560px}
.ss-view iframe{width:100%;height:100%;border:0;display:block}
.ss-opts{background:#fff;border:1px solid #e3e7ee;border-radius:12px;padding:12px;max-height:calc(100vh - 170px);overflow:auto;position:sticky;top:70px}
.ss-opts h3{margin:0 0 4px;font-size:16px}.ss-opts h4{margin:12px 0 4px;font-size:13px;color:#64748b;text-transform:uppercase;letter-spacing:.03em}
.ss-opts label{display:flex;gap:8px;align-items:flex-start;padding:5px 4px;border-radius:6px;font-size:14px;cursor:pointer}
.ss-opts label:hover{background:#f8fafc}.ss-opts label input{width:18px;height:18px;flex:none;margin-top:1px}
.ss-opts label.app span::after{content:'proqram';font-size:10px;background:#ede9fe;color:#6d28d9;border-radius:8px;padding:1px 6px;margin-left:6px}
.ss-opts label.off span{color:#94a3b8;text-decoration:line-through}
.ss-def{margin:10px 0 4px;padding:10px;border-radius:10px;background:#f8fafc;border:1px solid #e2e8f0;font-size:13px}.ss-def b{display:block;font-size:14px;margin-bottom:3px}.ss-def.chg{background:#eff6ff;border-color:#bfdbfe}.ss-def button{margin-top:6px;padding:4px 10px;font-size:12px}
.ss-act{display:flex;flex-direction:column;gap:6px;margin-top:12px;position:sticky;bottom:-12px;background:#fff;padding:8px 0}
.ss-act .btn{justify-content:center}.ss-st{font-size:13px;min-height:16px}.ss-st.err{color:#dc2626}.ss-st.ok{color:#16a34a}
@media (max-width:1200px){.ss-wrap{grid-template-columns:1fr}.ss-list,.ss-opts{position:static;max-height:none}.ss-view{height:70vh}}
</style>
<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap"><h1 style="margin:0">Sayt: dizayn seçimləri</h1>
<a class="btn ghost" href="<?= axca_h($site) ?>" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> axca.az</a></div>
<div class="muted" style="margin:6px 0;font-size:14px">Soldan şablonu seçin. Ortada saytdakı dizayn səhifəsi açılır, sağda isə bu şablonun <b>bütün seçimləri</b> avtomatik görünür: ölçülər, bölmələr, rənglər və proqramdakı öz seçimləri (<span style="background:#ede9fe;color:#6d28d9;border-radius:8px;padding:0 6px;font-size:12px">proqram</span> — metalın rəngi, profil, bərkitmə və s.). İşarəli olanlar müştəriyə görünür. Lazımsızın işarəsini götürün, lazım olan proqram seçimini işarələyin — ortadakı səhifədə dərhal görünür. <b>Yadda saxla</b> vurduqda saytda tətbiq olunur. Bəzi seçimlər başqa seçimdən asılıdır (məs. «Bərkitmə necə» yalnız bərkitmə seçiləndə çıxır) — ortada dəyişdikcə siyahıya əlavə olunur.</div>
<div class="ss-wrap">
  <div class="ss-list">
    <select id="ssCat"><option value="">Bütün kateqoriyalar (<?= count($models) ?>)</option><?php foreach ($cats as $ck => $cn): ?><option value="<?= axca_h($ck) ?>"><?= axca_h($cn) ?></option><?php endforeach; ?></select>
    <input type="search" id="ssQ" placeholder="Ad ilə axtar">
    <div id="ssL"></div>
  </div>
  <div class="ss-view"><iframe id="ssF" title="Saytdakı dizayn səhifəsi" src="about:blank"></iframe></div>
  <div class="ss-opts"><h3 id="ssN">Şablon seçin</h3><div class="muted" style="font-size:13px" id="ssInfo">Soldan bir şablon seçin.</div><div id="ssDef" class="ss-def" hidden></div><div id="ssO"></div>
    <div class="ss-act" id="ssAct" hidden>
      <button class="btn" type="button" id="ssSave"><i class="bi bi-check2"></i> Yadda saxla</button>
      <button class="btn ghost" type="button" id="ssCatAll" title="Bu kateqoriyadakı bütün şablonlara eyni seçim tətbiq olunur (olmayan seçimlər onlarda sadəcə nəzərə alınmır)"><i class="bi bi-collection"></i> Bu kateqoriyanın hamısına tətbiq et</button>
      <button class="btn ghost" type="button" id="ssReset"><i class="bi bi-arrow-counterclockwise"></i> Standarta qaytar</button>
      <div class="ss-st" id="ssSt"></div>
    </div>
  </div>
</div>
<script>
(() => {
  const SITE = <?= json_encode($site) ?>, CSRF = <?= json_encode($csrf) ?>, M = <?= json_encode(array_map(fn($m) => ['k' => $m['k'], 'n' => $m['n'], 'g' => $m['g'], 'gn' => $m['gn']], $models), JSON_UNESCAPED_UNICODE) ?>;
  let ALL = <?= json_encode((object)$all, JSON_UNESCAPED_UNICODE) ?>, cur = null, list = [], cfg = { off: [], on: [] }, dirty = false, defQ = '', defP = '';
  const $ = s => document.querySelector(s), esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const host = u => { try { return new URL(u).hostname.replace(/^www\./, ''); } catch (e) { return ''; } };
  const isApp = id => id.startsWith('app:'), shown = id => isApp(id) ? cfg.on.includes(id) : !cfg.off.includes(id);
  function drawList() {
    const g = $('#ssCat').value, q = $('#ssQ').value.trim().toLocaleLowerCase('az');
    $('#ssL').innerHTML = M.filter(m => (!g || m.g === g) && (!q || (m.n + ' ' + m.k).toLocaleLowerCase('az').includes(q))).map(m => { const c = ALL[m.k], n = c ? (c.off || []).length + (c.on || []).length + (c.def ? 1 : 0) : 0;
      return `<button type="button" data-k="${esc(m.k)}" class="${cur && cur.k === m.k ? 'on' : ''}" title="${esc(m.gn)}"><span>${esc(m.n)}</span>${n ? `<i>${n}</i>` : ''}</button>`; }).join('') || '<p class="muted">Tapılmadı</p>';
  }
  function open(k) {
    if (dirty && !confirm('Yadda saxlanmayan dəyişiklik var. Davam edilsin?')) return;
    cur = M.find(m => m.k === k); if (!cur) return; list = []; dirty = false;
    const c = ALL[k] || {}; cfg = { off: [...(c.off || [])], on: [...(c.on || [])] };
    $('#ssN').textContent = cur.n; $('#ssInfo').textContent = 'Saytdakı səhifə açılır…'; $('#ssO').innerHTML = ''; $('#ssAct').hidden = true; $('#ssSt').textContent = '';
    defQ = ''; defP = ''; $('#ssDef').hidden = true;
    $('#ssF').src = SITE + '/dizayn/' + encodeURIComponent(k) + '?secim=1'; drawList();
  }
  const push = () => { try { $('#ssF').contentWindow.postMessage({ t: 'axca-secim-cfg', cfg }, SITE); } catch (e) { /* yox */ } };
  function drawOpts() {
    const G = []; list.forEach(o => { let g = G.find(x => x.g === o.gr); if (!g) G.push(g = { g: o.gr, l: [] }); g.l.push(o); });
    $('#ssO').innerHTML = G.map(g => `<h4>${esc(g.g || 'Digər')}</h4>` + g.l.map(o => `<label class="${isApp(o.id) ? 'app' : ''}${shown(o.id) ? '' : ' off'}"><input type="checkbox" data-id="${esc(o.id)}"${shown(o.id) ? ' checked' : ''}><span>${esc(o.n)}</span></label>`).join('')).join('');
    const nA = list.filter(o => isApp(o.id)).length;
    $('#ssInfo').innerHTML = `${list.length} seçim tapıldı${nA ? `, onlardan <b>${nA}</b> proqramın öz seçimidir (standart olaraq gizlidir)` : ''}.`;
    $('#ssAct').hidden = false;
  }
  // başlanğıc hal: ortadakı səhifədə qurulan ölçü, rəng və seçimlər — saytda müştəri bununla başlayır
  const savedQ = () => { const d = cur && ALL[cur.k] && ALL[cur.k].def; return d ? new URLSearchParams(d).toString() : ''; };
  function drawDef() {
    const el = $('#ssDef'); el.hidden = false; el.classList.toggle('chg', !!defQ);
    el.innerHTML = defQ ? `<b>Başlanğıc hal: önizləmədə qurduğunuz (${esc(defP)})</b>Saytda müştəri səhifəni bu ölçü, rəng və seçimlərlə açacaq, kartdakı qiymət də buna görə olacaq. Müştəri yenə dəyişə bilər.<br><button type="button" class="btn ghost" id="ssDef0">Şablonun öz halına qaytar</button>`
      : `<b>Başlanğıc hal: şablonun öz halı (${esc(defP)})</b>Ortadakı səhifədə ölçünü, rəngi və ya seçimləri dəyişsəniz, yadda saxlayanda saytda müştəri məhz həmin hal ilə başlayacaq.`;
  }
  addEventListener('message', e => {
    if (host(e.origin) === host(SITE) && e.data && e.data.t === 'axca-secim-st' && cur && e.data.k === cur.k) {
      const q = String(e.data.q || ''); defP = String(e.data.n || ''); if (q !== defQ) { defQ = q; if (defQ !== savedQ()) { dirty = true; $('#ssSt').className = 'ss-st'; $('#ssSt').textContent = 'Yadda saxlanmayıb'; } } drawDef(); return;
    }
    if (host(e.origin) !== host(SITE) || !e.data || e.data.t !== 'axca-secim' || !cur || e.data.k !== cur.k || !Array.isArray(e.data.list)) return;
    e.data.list.forEach(o => { if (o && typeof o.id === 'string' && !list.some(x => x.id === o.id)) list.push({ id: o.id, n: String(o.n || o.id), gr: String(o.gr || '') }); });
    drawOpts(); push();
  });
  $('#ssO').addEventListener('change', e => { const id = e.target.dataset.id; if (!id) return; const on = e.target.checked;
    if (isApp(id)) cfg.on = on ? [...new Set(cfg.on.concat(id))] : cfg.on.filter(x => x !== id); else cfg.off = on ? cfg.off.filter(x => x !== id) : [...new Set(cfg.off.concat(id))];
    e.target.closest('label').classList.toggle('off', !on); dirty = true; $('#ssSt').className = 'ss-st'; $('#ssSt').textContent = 'Yadda saxlanmayıb'; push(); });
  async function save(keys) {
    const fd = new FormData(); fd.append('csrf', CSRF); fd.append('cfg', JSON.stringify(cfg)); fd.append('ks', JSON.stringify(keys)); fd.append('dk', cur.k); fd.append('def', defQ);
    const st = $('#ssSt'); st.className = 'ss-st'; st.textContent = 'Saxlanılır…';
    try { const r = await fetch('sayt_secim.php', { method: 'POST', body: fd, credentials: 'same-origin' }), j = await r.json();
      if (!j.ok) throw new Error(j.msg || 'Xəta');
      keys.forEach(k => { const d = k === cur.k ? (defQ ? Object.fromEntries(new URLSearchParams(defQ)) : null) : (ALL[k] && ALL[k].def) || null;
        if (!cfg.off.length && !cfg.on.length && !d) delete ALL[k]; else ALL[k] = Object.assign({ off: [...cfg.off], on: [...cfg.on] }, d ? { def: d } : {}); });
      dirty = false; st.className = 'ss-st ok'; st.textContent = '✓ Saxlanıldı' + (keys.length > 1 ? ' (' + keys.length + ' şablon)' : '') + ' — saytda tətbiq olundu'; drawList();
    } catch (er) { st.className = 'ss-st err'; st.textContent = er.message; }
  }
  $('#ssSave').addEventListener('click', () => cur && save([cur.k]));
  $('#ssCatAll').addEventListener('click', () => { if (!cur) return; const ks = M.filter(m => m.g === cur.g).map(m => m.k);
    if (confirm('«' + cur.gn + '» kateqoriyasındakı ' + ks.length + ' şablonun hamısına bu seçim tətbiq olunsun? Onların əvvəlki seçimi əvəzlənəcək.')) save(ks); });
  $('#ssReset').addEventListener('click', () => { cfg = { off: [], on: [] }; dirty = true; drawOpts(); push(); $('#ssSt').textContent = 'Standart: adi seçimlər görünür, proqram seçimləri gizli. Yadda saxla vurun.'; });
  $('#ssDef').addEventListener('click', e => { if (!e.target.closest('#ssDef0') || !cur) return; defQ = ''; dirty = true; $('#ssSt').className = 'ss-st'; $('#ssSt').textContent = 'Yadda saxlanmayıb';
    $('#ssF').src = SITE + '/dizayn/' + encodeURIComponent(cur.k) + '?secim=1&def=0'; });
  $('#ssL').addEventListener('click', e => { const b = e.target.closest('[data-k]'); if (b) open(b.dataset.k); });
  $('#ssCat').addEventListener('change', drawList); $('#ssQ').addEventListener('input', drawList);
  drawList();
  { const k0 = new URLSearchParams(location.search).get('k'); if (k0) open(k0); }   // «Şablon yoxlaması»ndan birbaşa keçid
})();
</script>
<?php axca_layout_end();
