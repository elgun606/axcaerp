<?php
declare(strict_types=1);
/**
 * sayt_bloq.php — axca.az bloqu: yazıların siyahısı, redaktor (SEO yoxlaması, Google önizləməsi), şəkil yükləmə, AI ilə məqalə.
 * Yazılar saytın bazasında saxlanır (inc/bloq_lib.php → axca.az/api/blog.php).
 */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/bloq_lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $j = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($j) || !axca_csrf_ok((string)($j['csrf'] ?? ''))) { echo json_encode(['ok' => false, 'msg' => 'Sessiya yenilənib — səhifəni yeniləyin.']); exit; }
    $do = (string)($j['do'] ?? '');
    $r = match ($do) {
        'list' => bl_api('list'),
        'get' => bl_api('get', null, ['id' => (int)($j['id'] ?? 0)]),
        'save' => bl_api('save', (array)($j['post'] ?? []), [], 60),
        'del' => bl_api('del', ['id' => (int)($j['id'] ?? 0)]),
        'img' => bl_api('img', ['data' => (string)($j['data'] ?? ''), 'name' => (string)($j['name'] ?? '')], [], 60),
        'ai' => (function () use ($j) { $L = bl_api('list'); $posts = array_map(fn($p) => [$p['title'], '/blog/' . $p['slug']], array_filter((array)($L['list'] ?? []), fn($p) => $p['status'] === 'pub'));
            return bl_ai((string)($j['topic'] ?? ''), (string)($j['kw'] ?? ''), (string)($j['cat'] ?? ''), (string)($j['notes'] ?? ''), ['cats' => (array)($L['cats'] ?? []), 'posts' => $posts]); })(),
        default => ['ok' => false, 'msg' => 'Naməlum əmr'],
    };
    echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit;
}
$csrf = axca_csrf();
axca_layout_start('Sayt: bloq', 'saytbloq');
?>
<style>
.bq-top{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:12px}.bq-top h1{margin:0;flex:1}
.bq-t{width:100%;border-collapse:collapse;font-size:14px}.bq-t th,.bq-t td{padding:8px;border-bottom:1px solid var(--border);text-align:left;vertical-align:middle}
.bq-t img{width:72px;height:46px;object-fit:cover;border-radius:6px;background:#eee;display:block}
.bq-b{display:inline-block;padding:2px 9px;border-radius:999px;color:#fff;font-size:12px;font-weight:600}
.bq-ed{display:grid;grid-template-columns:minmax(0,1fr) 330px;gap:14px;align-items:start}
.bq-ed label{display:block;font-size:13px;font-weight:600;margin:10px 0 4px}.bq-ed .inp{width:100%;box-sizing:border-box}
.bq-cnt{float:right;font-weight:400;color:var(--muted)}.bq-cnt.bad{color:#dc2626}.bq-cnt.ok{color:#16a34a}
.bq-tb{display:flex;flex-wrap:wrap;gap:4px;padding:6px;border:1px solid var(--border);border-bottom:0;border-radius:10px 10px 0 0;background:var(--surface);position:sticky;top:0;z-index:2}
.bq-tb button{border:1px solid var(--border);background:var(--surface);color:var(--text);border-radius:6px;padding:4px 9px;cursor:pointer;font-size:13px}
.bq-body{min-height:420px;border:1px solid var(--border);border-radius:0 0 10px 10px;padding:14px 18px;background:var(--surface);color:var(--text);font-size:16px;line-height:1.65;outline:none;overflow:auto}
.bq-body h2{font-size:22px;margin:20px 0 8px}.bq-body h3{font-size:18px;margin:16px 0 6px}.bq-body img{max-width:100%}.bq-body table{border-collapse:collapse}.bq-body td,.bq-body th{border:1px solid var(--border);padding:4px 8px}
.bq-side .card{margin-bottom:12px}
.bq-g{font-family:arial,sans-serif;background:#fff;color:#202124;border-radius:10px;padding:12px;border:1px solid #e5e7eb}.bq-g .u{font-size:12px;color:#4d5156}.bq-g .t{color:#1a0dab;font-size:19px;line-height:1.3;margin:3px 0}.bq-g .d{font-size:13px;color:#4d5156;line-height:1.45}
.bq-ck{list-style:none;padding:0;margin:0;font-size:13px}.bq-ck li{padding:3px 0}.bq-ck li::before{content:'✗ ';color:#dc2626;font-weight:700}.bq-ck li.ok::before{content:'✓ ';color:#16a34a}
.bq-cov{width:100%;aspect-ratio:16/10;object-fit:cover;border-radius:10px;background:#eee;display:block}
.bq-faq{display:grid;grid-template-columns:1fr 1.6fr auto;gap:6px;margin-bottom:6px}
.bq-msg{position:fixed;right:16px;bottom:16px;background:#111827;color:#fff;padding:10px 14px;border-radius:10px;z-index:50;max-width:420px}
.bq-ai{display:grid;grid-template-columns:1fr 1fr;gap:8px}.bq-ai textarea{grid-column:1/-1}
@media (max-width:1000px){.bq-ed{grid-template-columns:1fr}}
</style>
<div id="bqList">
  <div class="bq-top"><h1>Sayt: bloq</h1><a class="btn ghost" href="<?= axca_h(sr_site()) ?>/blog" target="_blank">Saytda bax ↗</a><button class="btn" id="bqNew">+ Yeni yazı</button></div>
  <div class="muted" style="font-size:14px;margin-bottom:10px">Yazılar axca.az/blog-da görünür, Google üçün sitemap-ə avtomatik düşür. Redaktorda SEO yoxlaması və Google önizləməsi var; «AI ilə yaz» mövzuya görə məqalə hazırlayır — dərc etməzdən əvvəl oxuyub düzəldin.</div>
  <section class="card" style="padding:0"><div class="scroll"><table class="bq-t"><thead><tr><th></th><th>Başlıq</th><th>Vəziyyət</th><th>Tarix</th><th>Söz</th><th>Baxış</th><th></th></tr></thead><tbody id="bqRows"><tr><td colspan="7" class="muted" style="padding:16px">Yüklənir…</td></tr></tbody></table></div></section>
</div>

<div id="bqEdit" hidden>
  <div class="bq-top"><button class="btn ghost" id="bqBack">‹ Siyahı</button><h1 id="bqH">Yeni yazı</h1>
    <a class="btn ghost" id="bqView" target="_blank" hidden>Saytda bax ↗</a><button class="btn ghost" id="bqDraft">Qaralama saxla</button><button class="btn" id="bqPub">Dərc et</button></div>
  <details class="card" id="bqAiBox" style="margin-bottom:12px"><summary style="cursor:pointer;font-weight:600">✨ AI ilə yaz (Claude)</summary>
    <div class="bq-ai" style="margin-top:10px">
      <input class="inp" id="aiTopic" placeholder="Mövzu: məs. Uşaq otağı üçün qarderob necə seçilir">
      <input class="inp" id="aiKw" placeholder="Əsas açar söz: məs. uşaq qarderobu">
      <select class="inp" id="aiCat"><option value="">Kateqoriya (istəyə bağlı)</option></select>
      <span></span>
      <textarea class="inp" id="aiNotes" rows="2" placeholder="Əlavə qeyd (istəyə bağlı): nəyi vurğulamaq, hansı ölçülər, endirim və s."></textarea>
      <div><button class="btn" id="aiGo" type="button">Məqaləni yaz</button> <span class="muted" id="aiSt" style="font-size:13px"></span></div>
    </div>
  </details>
  <div class="bq-ed">
    <div>
      <section class="card">
        <label>Başlıq (H1) <span class="bq-cnt" id="cTitle"></span></label><input class="inp" id="fTitle" maxlength="200" style="font-size:18px;font-weight:600">
        <label>Link: <?= axca_h(sr_site()) ?>/blog/<b id="slugPv"></b></label><input class="inp" id="fSlug" maxlength="120" placeholder="boş qalsa başlıqdan yaranır">
        <label>Qısa təsvir (kartda və siyahıda) <span class="bq-cnt" id="cEx"></span></label><textarea class="inp" id="fEx" rows="2" maxlength="600"></textarea>
      </section>
      <div class="bq-tb" id="bqTb">
        <button data-c="formatBlock" data-v="H2" title="Başlıq 2">H2</button><button data-c="formatBlock" data-v="H3" title="Başlıq 3">H3</button><button data-c="formatBlock" data-v="P" title="Adi mətn">¶</button>
        <button data-c="bold"><b>B</b></button><button data-c="italic"><i>I</i></button>
        <button data-c="insertUnorderedList">• Siyahı</button><button data-c="insertOrderedList">1. Siyahı</button><button data-c="formatBlock" data-v="BLOCKQUOTE">❝ Sitat</button>
        <button data-x="link">🔗 Link</button><button data-x="cat">🔗 Kateqoriya</button><button data-x="img">🖼 Şəkil</button><button data-x="table">▦ Cədvəl</button><button data-c="removeFormat">⌫ Format</button><button data-x="html">&lt;/&gt; HTML</button>
      </div>
      <div class="bq-body" id="fBody" contenteditable="true"></div>
      <textarea class="inp" id="fHtml" rows="22" hidden style="font-family:monospace;font-size:13px;border-radius:0 0 10px 10px"></textarea>
      <section class="card" style="margin-top:12px"><h3>Tez-tez verilən suallar (Google-da sual-cavab kimi görünə bilər)</h3><div id="fFaq"></div><button class="btn ghost" type="button" id="faqAdd">+ Sual</button></section>
    </div>
    <div class="bq-side">
      <section class="card"><h3>Google-da belə görünəcək</h3><div class="bq-g"><div class="u">axca.az › blog › <span id="gU"></span></div><div class="t" id="gT"></div><div class="d" id="gD"></div></div>
        <label>SEO başlıq (title) <span class="bq-cnt" id="cST"></span></label><input class="inp" id="fST" maxlength="200" placeholder="boş qalsa başlıq">
        <label>SEO təsvir (description) <span class="bq-cnt" id="cSD"></span></label><textarea class="inp" id="fSD" rows="3" maxlength="320"></textarea>
        <label>Əsas açar söz (yoxlama üçün)</label><input class="inp" id="fKw" placeholder="məs. kupe şkaf">
      </section>
      <section class="card"><h3>SEO yoxlaması</h3><ul class="bq-ck" id="ck"></ul></section>
      <section class="card"><h3>Üz şəkli</h3><img class="bq-cov" id="covImg" alt=""><input type="file" id="covFile" accept="image/jpeg,image/png,image/webp" style="margin-top:8px">
        <label>Şəklin təsviri (alt)</label><input class="inp" id="fAlt" maxlength="200" placeholder="məs. Ağ kupe şkaf yataq otağında">
        <div class="muted" style="font-size:12px;margin-top:6px">Şəkil seçilməsə kateqoriyanın məhsul şəkli göstərilir.</div></section>
      <section class="card"><h3>Ayarlar</h3>
        <label>Kateqoriya (yazının altında bu kateqoriyanın modelləri göstərilir)</label><select class="inp" id="fCat"><option value="">—</option></select>
        <label>Teqlər (vergüllə)</label><input class="inp" id="fTags" placeholder="kupe, ölçü">
        <label>Dərc tarixi</label><input class="inp" type="datetime-local" id="fDate">
      </section>
      <button class="btn ghost" id="bqDel" type="button" hidden style="color:#dc2626;border-color:#dc2626">Yazını sil</button>
    </div>
  </div>
</div>
<script>
(() => {
  const CSRF = <?= json_encode($csrf) ?>, $ = s => document.querySelector(s), esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const call = async (o) => { const r = await fetch(location.pathname, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(Object.assign({ csrf: CSRF }, o)) }); return r.json(); };
  const msg = (t, err) => { const m = document.createElement('div'); m.className = 'bq-msg'; if (err) m.style.background = '#b91c1c'; m.textContent = t; document.body.appendChild(m); setTimeout(() => m.remove(), err ? 6000 : 3000); };
  let CATS = {}, cur = null, covData = '', dirty = false;
  const slugify = s => String(s || '').toLowerCase().replace(/[əƏ]/g, 'e').replace(/ı/g, 'i').replace(/[öÖ]/g, 'o').replace(/[üÜ]/g, 'u').replace(/[ğĞ]/g, 'g').replace(/[şŞ]/g, 's').replace(/[çÇ]/g, 'c').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 90);
  const fillCats = () => { const o = '<option value="">—</option>' + Object.entries(CATS).map(([k, v]) => `<option value="${esc(k)}">${esc(v)}</option>`).join(''); $('#fCat').innerHTML = o; $('#aiCat').innerHTML = o.replace('—', 'Kateqoriya (istəyə bağlı)'); };
  // ---------- siyahı ----------
  async function list() {
    const j = await call({ do: 'list' }); if (!j.ok) { $('#bqRows').innerHTML = `<tr><td colspan="7" style="padding:16px;color:#dc2626">${esc(j.msg || 'Xəta')}</td></tr>`; return; }
    CATS = j.cats || {}; fillCats();
    $('#bqRows').innerHTML = j.list.length ? j.list.map(p => `<tr><td><img src="${esc(p.img)}" alt="" loading="lazy"></td><td><a href="#" data-ed="${p.id}"><b>${esc(p.title)}</b></a><div class="muted" style="font-size:12px">/blog/${esc(p.slug)}${p.cat && CATS[p.cat] ? ' · ' + esc(CATS[p.cat]) : ''}</div></td>
      <td><span class="bq-b" style="background:${p.status === 'pub' ? '#16a34a' : '#9ca3af'}">${p.status === 'pub' ? 'Dərc olunub' : 'Qaralama'}</span></td><td>${esc(p.pub_at.slice(0, 10))}</td><td>${p.words}</td><td>${p.views}</td>
      <td style="white-space:nowrap"><button class="btn ghost" data-ed="${p.id}" style="padding:3px 10px">Düzəlt</button> <a class="btn ghost" href="${esc(p.url)}" target="_blank" style="padding:3px 10px">Bax ↗</a></td></tr>`).join('')
      : '<tr><td colspan="7" class="muted" style="padding:16px">Yazı yoxdur.</td></tr>';
  }
  document.addEventListener('click', e => { const b = e.target.closest('[data-ed]'); if (b) { e.preventDefault(); open(+b.dataset.ed); } });
  // ---------- redaktor ----------
  const F = { title: '#fTitle', slug: '#fSlug', excerpt: '#fEx', seo_title: '#fST', seo_desc: '#fSD', cover_alt: '#fAlt', cat: '#fCat', tags: '#fTags' };
  const pad = n => String(n).padStart(2, '0'), nowL = () => { const d = new Date(); return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`; };
  function show(ed) { $('#bqList').hidden = ed; $('#bqEdit').hidden = !ed; scrollTo(0, 0); }
  function fill(p) {
    cur = p; covData = '';
    Object.entries(F).forEach(([k, s]) => { $(s).value = p[k] || ''; });
    $('#fBody').innerHTML = p.body || '<p></p>'; $('#fHtml').hidden = true; $('#fBody').hidden = false;
    $('#fDate').value = p.pub_at ? p.pub_at.replace(' ', 'T').slice(0, 16) : nowL();
    $('#covImg').src = p.img_abs || ''; $('#covFile').value = '';
    $('#fFaq').innerHTML = ''; (p.faq || []).forEach(x => faqRow(x.q, x.a));
    $('#bqH').textContent = p.id ? 'Yazını düzəlt' : 'Yeni yazı'; $('#bqDel').hidden = !p.id;
    const v = $('#bqView'); v.hidden = !p.preview; if (p.preview) v.href = p.preview;
    dirty = false; check();
  }
  async function open(id) { const j = await call({ do: 'get', id }); if (!j.ok) return msg(j.msg || 'Xəta', 1); CATS = j.cats || CATS; fillCats(); fill(j.post); show(true); }
  $('#bqNew').addEventListener('click', () => { fill({}); show(true); $('#bqAiBox').open = true; });
  $('#bqBack').addEventListener('click', () => { if (dirty && !confirm('Saxlanmamış dəyişikliklər itəcək. Çıxılsın?')) return; show(false); list(); });
  // FAQ
  function faqRow(q, a) { const d = document.createElement('div'); d.className = 'bq-faq'; d.innerHTML = `<input class="inp" placeholder="Sual" value="${esc(q || '')}"><textarea class="inp" rows="2" placeholder="Cavab">${esc(a || '')}</textarea><button class="btn ghost" type="button" title="Sil">×</button>`;
    d.querySelector('button').onclick = () => { d.remove(); dirty = true; }; $('#fFaq').appendChild(d); }
  $('#faqAdd').addEventListener('click', () => faqRow('', ''));
  // alətlər
  const bodyHTML = () => $('#fHtml').hidden ? $('#fBody').innerHTML : $('#fHtml').value;
  $('#bqTb').addEventListener('click', e => { const b = e.target.closest('button'); if (!b) return; e.preventDefault();
    if (b.dataset.x === 'html') { const h = $('#fHtml'); if (h.hidden) { h.value = $('#fBody').innerHTML.replace(/<\/(p|h2|h3|ul|ol|li|table|tr|blockquote)>/g, '</$1>\n'); } else $('#fBody').innerHTML = h.value; h.hidden = !h.hidden; $('#fBody').hidden = !h.hidden; return; }
    if (!$('#fHtml').hidden) return msg('HTML rejimindən çıxın (</> düyməsi)', 1);
    $('#fBody').focus();
    if (b.dataset.c) { document.execCommand(b.dataset.c, false, b.dataset.v || null); dirty = true; check(); return; }
    if (b.dataset.x === 'link') { const u = prompt('Link (məs. /kateqoriya/kupeM və ya https://...)'); if (u) document.execCommand('createLink', false, u); }
    if (b.dataset.x === 'cat') { const ks = Object.keys(CATS); const n = prompt('Kateqoriya nömrəsi:\n' + ks.map((k, i) => (i + 1) + ') ' + CATS[k]).join('\n')); const k = ks[(+n || 0) - 1]; if (k) { const s = getSelection(); if (s && String(s)) document.execCommand('createLink', false, '/kateqoriya/' + k); else document.execCommand('insertHTML', false, `<a href="/kateqoriya/${k}">${esc(CATS[k])}</a>`); } }
    if (b.dataset.x === 'table') document.execCommand('insertHTML', false, '<table><thead><tr><th>Başlıq</th><th>Başlıq</th></tr></thead><tbody><tr><td>…</td><td>…</td></tr><tr><td>…</td><td>…</td></tr></tbody></table><p></p>');
    if (b.dataset.x === 'img') { const f = document.createElement('input'); f.type = 'file'; f.accept = 'image/*'; const sel = getSelection().rangeCount ? getSelection().getRangeAt(0) : null;
      f.onchange = async () => { if (!f.files[0]) return; msg('Şəkil yüklənir…'); const data = await shrink(f.files[0], 1600); const j = await call({ do: 'img', data, name: $('#fTitle').value || 'sekil' });
        if (!j.ok) return msg(j.msg || 'Şəkil yüklənmədi', 1); const alt = prompt('Şəklin təsviri (alt):', '') || ''; $('#fBody').focus(); if (sel) { const s = getSelection(); s.removeAllRanges(); s.addRange(sel); }
        document.execCommand('insertHTML', false, `<figure><img src="${esc(j.url)}" alt="${esc(alt)}"></figure><p></p>`); dirty = true; check(); }; f.click(); }
    dirty = true; check(); });
  // yapışdırılan mətn: Word/Google Docs-un artıq formatı təmizlənir (sayt da təmizləyir)
  $('#fBody').addEventListener('paste', e => { const h = e.clipboardData.getData('text/html'); if (!h) return; e.preventDefault();
    const d = document.createElement('div'); d.innerHTML = h; d.querySelectorAll('style,script,meta,link').forEach(x => x.remove());
    d.querySelectorAll('*').forEach(x => { [...x.attributes].forEach(a => { if (!['href', 'src', 'alt'].includes(a.name)) x.removeAttribute(a.name); }); });
    d.querySelectorAll('span,font,div').forEach(x => x.replaceWith(...x.childNodes)); document.execCommand('insertHTML', false, d.innerHTML); });
  // şəkli brauzerdə kiçilt (yükləmə tez olsun)
  const shrink = (file, max) => new Promise((ok, no) => { const r = new FileReader(); r.onload = () => { const im = new Image(); im.onload = () => { const k = Math.min(1, max / im.width), c = document.createElement('canvas'); c.width = Math.round(im.width * k); c.height = Math.round(im.height * k); c.getContext('2d').drawImage(im, 0, 0, c.width, c.height); ok(c.toDataURL('image/jpeg', .9)); }; im.onerror = no; im.src = r.result; }; r.onerror = no; r.readAsDataURL(file); });
  $('#covFile').addEventListener('change', async e => { const f = e.target.files[0]; if (!f) return; covData = await shrink(f, 1600); $('#covImg').src = covData; dirty = true; check(); });
  // ---------- SEO yoxlaması ----------
  const cnt = (el, v, lo, hi) => { el.textContent = v + ' simvol'; el.className = 'bq-cnt ' + (v >= lo && v <= hi ? 'ok' : 'bad'); };
  function check() {
    const t = $('#fTitle').value.trim(), st = $('#fST').value.trim() || t, sd = $('#fSD').value.trim() || $('#fEx').value.trim(), kw = $('#fKw').value.trim().toLowerCase(), slug = $('#fSlug').value.trim() || slugify(t);
    const d = document.createElement('div'); d.innerHTML = bodyHTML(); const txt = d.textContent.replace(/\s+/g, ' ').trim(), words = txt ? txt.split(' ').length : 0;
    const h2 = d.querySelectorAll('h2').length, links = [...d.querySelectorAll('a[href]')], inl = links.filter(a => /^\/|axca\.az/.test(a.getAttribute('href'))).length, imgs = d.querySelectorAll('img'), noAlt = [...imgs].filter(i => !i.getAttribute('alt')).length;
    cnt($('#cTitle'), t.length, 20, 90); cnt($('#cST'), (st + ' | Axca.az').length, 30, 65); cnt($('#cSD'), sd.length, 110, 160); $('#cEx').textContent = $('#fEx').value.length + ' simvol';
    $('#slugPv').textContent = slug; $('#gU').textContent = slug; $('#gT').textContent = (st + ' | Axca.az').slice(0, 64) + ((st + ' | Axca.az').length > 64 ? '…' : ''); $('#gD').textContent = sd.length > 160 ? sd.slice(0, 157) + '…' : sd || 'Təsvir yazılmayıb — Google mətndən özü seçəcək.';
    const first = (d.querySelector('p') || {}).textContent || '';
    const C = [
      [t.length >= 20, 'Başlıq yazılıb (20+ simvol)'],
      [(st + ' | Axca.az').length <= 65, 'SEO başlıq 65 simvoldan qısadır'],
      [sd.length >= 110 && sd.length <= 160, 'SEO təsvir 110–160 simvol'],
      [words >= 500, `Mətn kifayət qədər uzundur (${words} söz; 500+ tövsiyə olunur)`],
      [h2 >= 3, `Mətn bölmələrə ayrılıb (${h2} H2; 3+ tövsiyə olunur)`],
      [inl >= 2, `Saytın səhifələrinə link var (${inl}; 2+ tövsiyə olunur)`],
      [!!(covData || $('#covImg').getAttribute('src')), 'Üz şəkli var'],
      [!noAlt, noAlt ? `${noAlt} şəklin təsviri (alt) yoxdur` : 'Şəkillərin təsviri (alt) var'],
      [$('#fFaq').children.length > 0, 'Sual-cavab bölməsi var'],
    ];
    if (kw) C.push([st.toLowerCase().includes(kw), 'Açar söz SEO başlıqda var'], [sd.toLowerCase().includes(kw), 'Açar söz təsvirdə var'], [first.toLowerCase().includes(kw), 'Açar söz ilk abzasda var'], [[...d.querySelectorAll('h2')].some(h => h.textContent.toLowerCase().includes(kw)), 'Açar söz bir H2-də var']);
    $('#ck').innerHTML = C.map(([ok, t]) => `<li class="${ok ? 'ok' : ''}">${esc(t)}</li>`).join('');
  }
  ['input', 'keyup'].forEach(ev => $('#bqEdit').addEventListener(ev, e => { if (e.target.closest('#bqAiBox')) return; dirty = true; check(); }));
  // ---------- saxla ----------
  async function save(status) {
    const p = { id: cur && cur.id || 0, status, body: bodyHTML(), pub_at: $('#fDate').value ? $('#fDate').value.replace('T', ' ') + ':00' : '', cover: cur && cur.cover || '', cover_data: covData || '',
      faq: [...$('#fFaq').children].map(r => ({ q: r.querySelector('input').value, a: r.querySelector('textarea').value })).filter(x => x.q.trim() && x.a.trim()) };
    Object.entries(F).forEach(([k, s]) => { p[k] = $(s).value; });
    if (!p.title.trim()) return msg('Başlıq yazın', 1);
    const btns = [$('#bqDraft'), $('#bqPub')]; btns.forEach(b => b.disabled = true);
    const j = await call({ do: 'save', post: p }); btns.forEach(b => b.disabled = false);
    if (!j.ok) return msg(j.msg || 'Saxlanmadı', 1);
    msg(status === 'pub' ? 'Dərc olundu ✓' : 'Qaralama saxlandı ✓'); dirty = false;
    const g = await call({ do: 'get', id: j.id }); if (g.ok) fill(g.post);
  }
  $('#bqDraft').addEventListener('click', () => save('draft'));
  $('#bqPub').addEventListener('click', () => save('pub'));
  $('#bqDel').addEventListener('click', async () => { if (!cur || !cur.id || !confirm('Yazı saytdan silinsin?')) return; const j = await call({ do: 'del', id: cur.id }); if (!j.ok) return msg('Silinmədi', 1); msg('Silindi'); dirty = false; show(false); list(); });
  // ---------- AI ----------
  $('#aiGo').addEventListener('click', async () => {
    const topic = $('#aiTopic').value.trim(); if (!topic) return msg('Mövzu yazın', 1);
    if ((bodyHTML().replace(/<[^>]+>/g, '').trim()) && !confirm('Redaktordakı mətn AI-nin yazdığı ilə əvəz olunacaq. Davam edilsin?')) return;
    const st = $('#aiSt'), b = $('#aiGo'); b.disabled = true; let s = 0; const tm = setInterval(() => { st.textContent = `Claude yazır… ${++s} san (adətən 1–3 dəqiqə)`; }, 1000);
    try {
      const j = await call({ do: 'ai', topic, kw: $('#aiKw').value.trim(), cat: $('#aiCat').value, notes: $('#aiNotes').value.trim() });
      if (!j.ok) { msg(j.msg || 'Alınmadı', 1); st.textContent = j.msg || ''; return; }
      const keep = cur || {}; fill(Object.assign({}, keep, j.post, { id: keep.id, cat: $('#aiCat').value || keep.cat || '', pub_at: keep.pub_at, img_abs: keep.img_abs, preview: keep.preview }));
      $('#fKw').value = $('#aiKw').value.trim(); dirty = true; check(); st.textContent = 'Hazırdır — oxuyun, düzəldin, üz şəkli seçin və «Dərc et» basın.'; $('#bqAiBox').open = false;
    } catch (e) { msg('Bağlantı kəsildi: ' + e.message, 1); } finally { clearInterval(tm); b.disabled = false; }
  });
  addEventListener('beforeunload', e => { if (dirty && !$('#bqEdit').hidden) { e.preventDefault(); e.returnValue = ''; } });
  list();
})();
</script>
<?php axca_layout_end();
