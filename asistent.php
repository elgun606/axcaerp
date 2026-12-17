<?php
/** asistent.php - Asistent: səslə/yazı ilə sistemi idarə edən çat (quraşdırıla bilən tətbiq, PWA). Yalnız admin. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/asist_lib.php';
$uid = (int)($_SESSION['user_id'] ?? 0);
$hist = as_load($conn, $uid);
$csrf = axca_csrf();
$ready = ai_ready();
?><!DOCTYPE html>
<html lang="az"><head><meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, maximum-scale=1">
<title>AXCA Asistent</title>
<link rel="manifest" href="manifest.json">
<meta name="theme-color" content="#0f172a">
<meta name="apple-mobile-web-app-capable" content="yes"><meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="AXCA"><link rel="apple-touch-icon" href="assets/icon-192.png"><link rel="icon" href="assets/icon-192.png">
<style>
*{box-sizing:border-box}html,body{height:100%;margin:0}
body{font:16px/1.45 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#f1f5f9;color:#0f172a;display:flex;flex-direction:column;height:100dvh;overscroll-behavior:none}
header{background:#0f172a;color:#fff;padding:calc(10px + env(safe-area-inset-top)) 14px 10px;display:flex;align-items:center;gap:10px;flex:none}
header .logo{width:34px;height:34px;border-radius:10px;background:#2563eb;display:grid;place-items:center;font-weight:800;font-size:14px}
header h1{font-size:16px;margin:0;font-weight:700;line-height:1.1}header small{display:block;font-weight:400;color:#94a3b8;font-size:12px}
header .sp{flex:1}header a,header button{color:#cbd5e1;background:none;border:0;font-size:13px;text-decoration:none;padding:6px 8px;border-radius:8px;cursor:pointer}
header a:hover,header button:hover{background:#1e293b}
#msgs{flex:1;overflow-y:auto;padding:14px 12px 8px;display:flex;flex-direction:column;gap:10px;-webkit-overflow-scrolling:touch}
.b{max-width:88%;padding:9px 13px;border-radius:16px;white-space:pre-wrap;word-wrap:break-word;box-shadow:0 1px 2px rgba(15,23,42,.06)}
.b.u{align-self:flex-end;background:#2563eb;color:#fff;border-bottom-right-radius:5px}
.b.a{align-self:flex-start;background:#fff;border-bottom-left-radius:5px}
.b.err{background:#fef2f2;color:#991b1b}
.act{align-self:flex-start;max-width:92%;background:#ecfdf5;border:1px solid #a7f3d0;border-radius:12px;padding:8px 10px;display:flex;gap:10px;align-items:center;font-size:14px;color:#065f46}
.act.off{background:#f1f5f9;border-color:#e2e8f0;color:#64748b;text-decoration:line-through}
.act .t{flex:1}.act button{flex:none;border:1px solid #6ee7b7;background:#fff;color:#047857;border-radius:9px;padding:5px 10px;font-size:13px;font-weight:600;cursor:pointer}
.act.off button{display:none}
.dots{align-self:flex-start;background:#fff;border-radius:16px;padding:12px 16px;display:flex;gap:5px}
.dots i{width:7px;height:7px;border-radius:50%;background:#94a3b8;animation:d 1s infinite}.dots i:nth-child(2){animation-delay:.15s}.dots i:nth-child(3){animation-delay:.3s}
@keyframes d{0%,60%,100%{opacity:.3;transform:none}30%{opacity:1;transform:translateY(-3px)}}
.hello{margin:auto;text-align:center;color:#64748b;padding:20px;max-width:340px}.hello b{display:block;color:#0f172a;font-size:18px;margin-bottom:6px}
#chips{display:flex;gap:8px;overflow-x:auto;padding:4px 12px 8px;flex:none;scrollbar-width:none}#chips::-webkit-scrollbar{display:none}
#chips button{flex:none;border:1px solid #cbd5e1;background:#fff;color:#334155;border-radius:999px;padding:7px 13px;font-size:14px;cursor:pointer;white-space:nowrap}
#chips button.my{border-color:#93c5fd;background:#eff6ff;color:#1e40af}#chips button .x{margin-left:6px;color:#94a3b8;font-weight:700}
#chips button.add{border-style:dashed;color:#2563eb}
.b a.v3d{display:inline-block;background:#0f172a;color:#fff!important;border-radius:9px;padding:3px 10px;margin:2px 0;text-decoration:none}
.v3dbox{align-self:stretch;background:#0f172a;border-radius:14px;overflow:hidden;display:flex;flex-direction:column;flex:none}
.v3dbox .h{display:flex;align-items:center;gap:8px;padding:6px 10px;color:#cbd5e1;font-size:13px}.v3dbox .h span{flex:1}
.v3dbox .h a,.v3dbox .h button{color:#fff;background:#1e293b;border:0;border-radius:8px;padding:5px 10px;font-size:13px;text-decoration:none;cursor:pointer}
.v3dbox iframe{border:0;width:100%;height:min(62vh,560px);background:#e5e7eb}
form{flex:none;display:flex;gap:8px;align-items:flex-end;padding:8px 10px calc(10px + env(safe-area-inset-bottom));background:#fff;border-top:1px solid #e2e8f0}
textarea{flex:1;resize:none;border:1px solid #cbd5e1;border-radius:20px;padding:10px 14px;font:inherit;max-height:120px;min-height:44px;outline:none;background:#f8fafc}
textarea:focus{border-color:#2563eb;background:#fff}
.rb{flex:none;width:46px;height:46px;border-radius:50%;border:0;display:grid;place-items:center;cursor:pointer;font-size:20px;color:#fff}
#mic{background:#475569}#mic.on{background:#dc2626;animation:p 1.1s infinite}#send{background:#2563eb}#send:disabled{opacity:.45}
@keyframes p{0%{box-shadow:0 0 0 0 rgba(220,38,38,.5)}100%{box-shadow:0 0 0 16px rgba(220,38,38,0)}}
.opt{display:flex;align-items:center;gap:6px 14px;flex-wrap:wrap;font-size:12px;color:#64748b;padding:0 14px 6px;flex:none}.opt label{display:flex;align-items:center;gap:5px}
#modes{display:flex;gap:6px;overflow-x:auto;padding:8px 12px 2px;flex:none;scrollbar-width:none;border-top:1px solid #e2e8f0;background:#f8fafc}#modes::-webkit-scrollbar{display:none}
#modes button{flex:none;border:0;background:none;color:#475569;border-radius:10px;padding:6px 10px;font-size:13.5px;font-weight:600;cursor:pointer;white-space:nowrap}
#modes button[aria-selected=true]{background:#0f172a;color:#fff}
body.ro #send{background:#0f766e}body.ro textarea{border-color:#5eead4}
.sug{flex:none;max-height:42vh;overflow-y:auto;background:#fff;border-top:1px solid #e2e8f0;display:none}
.sug a,.sug button.ai{display:flex;gap:10px;align-items:center;width:100%;text-align:left;padding:10px 14px;border:0;border-bottom:1px solid #f1f5f9;background:#fff;color:#0f172a;text-decoration:none;font:inherit;cursor:pointer}
.sug a:active,.sug a:hover,.sug button.ai:hover{background:#eff6ff}.sug .ic{flex:none;font-size:18px}.sug .tt{flex:1;min-width:0}.sug b{display:block;font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.sug small{display:block;color:#64748b;font-size:12.5px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.sug .go{color:#94a3b8}
.warn{background:#fffbeb;color:#92400e;padding:8px 14px;font-size:13px;flex:none}
</style></head><body>
<header>
  <div class="logo">AX</div>
  <div><h1>Asistent<small>səslə və ya yazı ilə idarə et</small></h1></div>
  <span class="sp"></span>
  <button id="inst" hidden>⬇ Quraşdır</button>
  <button id="clr" title="Söhbəti təmizlə">🗑</button>
  <a href="admin.php">Panel</a>
</header>
<?php if (!$ready): ?><div class="warn">AI açarı qurulmayıb. Serverdə <b>config.local.php</b> faylına <b>AI_API_KEY</b> əlavə edin.</div><?php endif; ?>
<div id="msgs"></div>
<div class="sug" id="sug"></div>
<div id="modes" role="tablist" aria-label="Rejimlər"></div>
<div id="chips"></div>
<div class="opt"><label><input type="checkbox" id="auto" checked> Danışanda avtomatik göndər</label><label title="Asistent heç nə yazmır və dəyişmir, yalnız göstərir"><input type="checkbox" id="ro"> 🔒 Yalnız bax</label><label title="Cavabları səslə oxuyur"><input type="checkbox" id="tts"> 🔊 Cavabı oxu</label></div>
<form id="f" autocomplete="off">
  <textarea id="t" rows="1" placeholder="Sifariş, 3333, maaş… və ya sual yazın / 🎤" enterkeyhint="send"></textarea>
  <button type="button" class="rb" id="mic" aria-label="Səslə yaz">🎤</button>
  <button type="submit" class="rb" id="send" aria-label="Göndər">➤</button>
</form>
<script>
const CSRF=<?= json_encode($csrf) ?>, HIST=<?= json_encode($hist, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
const $=s=>document.querySelector(s), box=$('#msgs'), inp=$('#t'), sendBtn=$('#send'), micBtn=$('#mic');
const esc=s=>s.replace(/[&<>"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
const fmt=s=>esc(s).replace(/\*\*(.+?)\*\*/g,'<b>$1</b>').replace(/\[([^\]]{1,80})\]\(([a-z_]+\.php(?:\?[A-Za-z0-9=&_%.;-]*)?)\)/g,(m,t,u)=>/^eskiz_bax\.php/.test(u)?'<a href="'+u+'" class="v3d" data-v3d="'+u+'">'+t+'</a>':'<a href="'+u+'" style="color:#2563eb;font-weight:600">'+t+' ↗</a>');
function scroll(){box.scrollTop=box.scrollHeight}
function bubble(role,text,err){const d=document.createElement('div');d.className='b '+(role==='user'?'u':'a')+(err?' err':'');d.innerHTML=fmt(text);box.appendChild(d);scroll();return d}
function actCard(a){const d=document.createElement('div');d.className='act'+(a.undone?' off':'');d.innerHTML='<span>✅</span><span class="t">'+esc(a.summary)+(a.undone?' — geri alındı':'')+'</span><button type="button">↩ Geri al</button>';
  d.querySelector('button').onclick=async()=>{if(!confirm('Bu əməliyyat geri alınsın?\n'+a.summary))return;const r=await api({act:'undo',id:a.id});if(r.ok){d.classList.add('off');d.querySelector('.t').textContent=a.summary+' — geri alındı'}else alert(r.reply||'Alınmadı')};
  box.appendChild(d);scroll()}
async function api(p){try{const r=await fetch('asistent_api.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(Object.assign({csrf:CSRF},p)),credentials:'same-origin'});
  if(r.status===401){location.href='login.php';return{ok:false,reply:'Sessiya bitib.'}}return await r.json()}catch(e){return{ok:false,reply:'Şəbəkə xətası. İnterneti yoxlayın.'}}}
/* rejimlər: hər birinin öz sual düymələri, nümunələri və AI fokusu (serverdə AS_MODES) */
const MODES={
  umumi:{ic:'🏠',ad:'Ümumi',ph:'Sifariş, 3333, maaş… və ya sual yazın / 🎤',ex:['İbrahim 3311 kodlu sifarişə yönəlt','Ismixana 30 AZN maaşdan verdim','Ismixanın maaşı nə qədər qalır?'],
    q:['Gündəlik xülasə ver','Bugün çatdırılmalı sifarişlər hansılardır?','Gecikən sifarişlər hansılardır?','📐 Eskizlər: hansı yarımçıq, hansı tamam?','Borclu müştərilər kimlərdir?','Kənardan nə almaq lazımdır?','Bu gün kim işdədir?']},
  eskiz:{ic:'📐',ad:'Eskiz',ph:'Sifariş kodu və ya müştəri — eskizi göstər…',ex:['3311 eskizini 3D göstər','Leylanın eskizi hazırdır?','Hansı eskizlər yarımçıq qalıb?'],
    q:['📐 Eskizlər: hansı yarımçıq, hansı tamam?','🧊 Son eskizi 3D göstər','Ölçüyə gediləcək sifarişlər hansılardır?','Müştəri təsdiqi gözləyən eskizlər hansılardır?','Bu həftə hansı eskizlər hazır oldu?','Eskizi hazır, amma kəsimə başlanmayan sifarişlər']},
  sex:{ic:'🏭',ad:'Sex',ph:'İşçi, mərhələ, sifariş…',ex:['Ismixanı Yığım masasına çağır','3311-in kəsim mərhələsini başlat','Ibrahim nə ilə məşğuldur?'],
    q:['Bu gün kim işdədir?','Hansı mərhələlər icradadır?','Gecikən sifarişlər hansılardır?','İşçilərin iş yükü necədir?','Bu ayın ustası kimdir?','Bu gün hansı mərhələlər bitib?']},
  maliyye:{ic:'💰',ad:'Maliyyə',ph:'Xərc, ödəniş, borc…',ex:['Material aldım 120 AZN','3311-ə 200 AZN nağd ödəniş gəldi','Bu ay nə qədər xərc etmişik?'],
    q:['Bu ayın gəlir və xərci nə qədərdir?','Borclu müştərilər kimlərdir?','Nisyə borclarımız nə qədərdir?','Bu ayın maya dəyəri nə qədərdir?','İşçilərin maaş qalıqları','Bu gün hansı ödənişlər gəlib?']},
  musteri:{ic:'👥',ad:'Müştəri',ph:'Müştərinin adı və ya telefonu…',ex:['Leyla Həsənova haqqında məlumat','0501234567 kimdir?','Rauf nə qədər borcludur?'],
    q:['Cavab gözləyən müştərilər kimlərdir?','Açıq şikayətlər hansılardır?','Ən çox sifariş verən müştərilər','Borclu müştərilər kimlərdir?','Bu həftə yeni müştərilər']},
  anbar:{ic:'📦',ad:'Anbar',ph:'Material, detal, ölçü…',ex:['Ağ mat Embawood hansı ölçüdə detal var?','600×300 qalıq varmı?','Anbara 20 ədəd petlə gəldi'],
    q:['Ağ mat Embawood hansı ölçüdə detal var?','Anbarda hansı hazır detallar var?','Lövhə qalıqları (hansı material, neçə m²)','Kənardan nə almaq lazımdır?','Limit altına düşən materiallar']},
  catdirilma:{ic:'🚚',ad:'Çatdırılma',ph:'Sürücü, sifariş, tarix…',ex:['Bu gün nə çatdırılmalıdır?','Elşən 3311-i çatdırdı, 150 AZN aldı','Sürücülərə nə qədər borcluyuq?'],
    q:['Bugün çatdırılmalı sifarişlər hansılardır?','Sabah çatdırılmalı sifarişlər hansılardır?','Sürücülərin balansı necədir?','Bu ayın sürücü haqqı','Təsdiq gözləyən çatdırılmalar']}
};
let MODE=localStorage.getItem('as_mode')||'umumi';if(!MODES[MODE])MODE='umumi';
function speak(t){if(!$('#tts')?.checked||!('speechSynthesis' in window))return;speechSynthesis.cancel();
  const u=new SpeechSynthesisUtterance(String(t).replace(/\[([^\]]+)\]\([^)]*\)/g,'$1').replace(/[*•#]/g,' ').slice(0,600));
  const vs=speechSynthesis.getVoices(),v=vs.find(x=>/^az/i.test(x.lang))||vs.find(x=>/^tr/i.test(x.lang));if(v){u.voice=v;u.lang=v.lang}else u.lang='az-AZ';speechSynthesis.speak(u)}
function hello(){if(box.children.length)return;const m=MODES[MODE]||MODES.umumi,d=document.createElement('div');d.className='hello';d.id='hello';d.innerHTML='<b>'+esc(m.ad)+' rejimi</b>Məsələn:<br>'+m.ex.map(x=>'«'+esc(x)+'»').join('<br>');box.appendChild(d)}
HIST.forEach(m=>{bubble(m.role==='user'?'user':'a',m.metn);(m.actions||[]).forEach(actCard)});hello();scroll();
let busy=false;
async function send(text){text=(text||'').trim();if(!text||busy)return;hideSug();busy=true;sendBtn.disabled=true;$('#hello')?.remove();inp.value='';fit();
  bubble('user',text);const dots=document.createElement('div');dots.className='dots';dots.innerHTML='<i></i><i></i><i></i>';box.appendChild(dots);scroll();
  const r=await api({act:'send',text,mode:MODE==='umumi'?'':MODE,ro:$('#ro').checked});dots.remove();bubble('a',r.reply||'Cavab yoxdur',!r.ok);if(r.ok)speak(r.reply);(r.actions||[]).forEach(actCard);busy=false;sendBtn.disabled=false;if(!matchMedia('(pointer:coarse)').matches)inp.focus()}
/* qısayol axtarış: səhifə / sifariş kodu / müştəri (AI-sız, ani) */
const sug=$('#sug');let stm=null,sq=0;const IC={order:'📦',page:'📄',user:'👤',cust:'👥'};
async function findQ(t){return await api({act:'find',q:t})}
function renderSug(items,t){const h=items.map(i=>'<a href="'+esc(i.url)+'"><span class="ic">'+(IC[i.kind]||'📄')+'</span><span class="tt"><b>'+esc(i.title)+'</b>'+(i.sub?'<small>'+esc(i.sub)+'</small>':'')+'</span><span class="go">›</span></a>').join('')
  +(t.trim().length>=3?'<button type="button" class="ai" data-q="1"><span class="ic">🤖</span><span class="tt"><b>AI-dən soruş</b><small>'+esc(t)+'</small></span><span class="go">›</span></button>':'');
  sug.innerHTML=h;sug.style.display=h?'block':'none';const b=sug.querySelector('.ai');if(b)b.onclick=()=>{hideSug();send(t)}}
function hideSug(){sug.style.display='none';sug.innerHTML=''}
function norm(r){return (r.items||[]).map(i=>({title:i[0],sub:i[1],url:i[2],kind:i[3]}))}
inp.addEventListener('input',()=>{clearTimeout(stm);const t=inp.value;if(t.trim().length<1){hideSug();return}const my=++sq;stm=setTimeout(async()=>{const r=await findQ(t);if(my!==sq)return;const it=norm(r);if(it.length)renderSug(it,t);else hideSug()},170)});
async function smart(text){text=(text||'').trim();if(!text||busy)return;const r=await findQ(text);
  if(r.direct){location.href=r.direct;return}
  const it=norm(r),words=text.split(/\s+/).length;
  if(it.length&&words<=2&&!/\?/.test(text)){renderSug(it,text);return}
  hideSug();send(text)}
$('#f').onsubmit=e=>{e.preventDefault();smart(inp.value)};
inp.addEventListener('keydown',e=>{if(e.key==='Enter'&&!e.shiftKey&&!matchMedia('(pointer:coarse)').matches){e.preventDefault();smart(inp.value)}});
function fit(){inp.style.height='auto';inp.style.height=Math.min(120,inp.scrollHeight)+'px'}inp.addEventListener('input',fit);
/* daimi sual düymələri: sistemin hazır sualları + istifadəçinin öz saxladıqları (＋) */
const myKey=()=>'as_chips_'+MODE;
const myChips=()=>{try{return JSON.parse(localStorage.getItem(myKey())||'[]')}catch(e){return[]}};
function renderChips(){const my=myChips(),el=$('#chips'),m=MODES[MODE]||MODES.umumi;
  el.innerHTML=my.map((q,i)=>'<button type="button" class="my" data-q="'+esc(q)+'">'+esc(q)+'<span class="x" data-del="'+i+'" title="Sil">×</span></button>').join('')+m.q.map(q=>'<button type="button" data-q="'+esc(q)+'">'+esc(q)+'</button>').join('')+'<button type="button" class="add" data-add="1" title="Yazdığınız sualı bu rejimdə düymə kimi saxlayın">＋ Sualımı saxla</button>';el.scrollLeft=0}
function renderModes(){$('#modes').innerHTML=Object.entries(MODES).map(([k,m])=>'<button type="button" role="tab" data-mode="'+k+'" aria-selected="'+(k===MODE)+'">'+m.ic+' '+esc(m.ad)+'</button>').join('');
  inp.placeholder=(MODES[MODE]||MODES.umumi).ph;const h=$('#hello');if(h){h.remove();hello()}}
function setMode(k){if(!MODES[k])k='umumi';MODE=k;localStorage.setItem('as_mode',k);renderModes();renderChips();$('#modes [aria-selected=true]')?.scrollIntoView({inline:'nearest',block:'nearest'})}
$('#modes').onclick=e=>{const b=e.target.closest('[data-mode]');if(b)setMode(b.dataset.mode)};
$('#chips').onclick=e=>{const d=e.target.closest('[data-del]');if(d){e.stopPropagation();const my=myChips();my.splice(+d.dataset.del,1);localStorage.setItem(myKey(),JSON.stringify(my));renderChips();return}
  const b=e.target.closest('button');if(!b)return;
  if(b.dataset.add){const q=(inp.value.trim()||prompt('Hansı sual həmişə burada qalsın?')||'').trim().slice(0,120);if(!q)return;const my=myChips().filter(x=>x!==q);my.unshift(q);localStorage.setItem(myKey(),JSON.stringify(my.slice(0,20)));renderChips();return}
  send(b.dataset.q.replace(/^[📐🧊]\s*/u,''))};
/* köhnə (rejimsiz) saxlanmış suallar «Ümumi» rejiminə keçir */
try{const old=localStorage.getItem('as_chips');if(old){if(!localStorage.getItem('as_chips_umumi'))localStorage.setItem('as_chips_umumi',old);localStorage.removeItem('as_chips')}}catch(e){}
setMode(MODE);
/* 🔒 yalnız bax, 🔊 cavabı oxu */
const roEl=$('#ro'),ttsEl=$('#tts');roEl.checked=localStorage.getItem('as_ro')==='1';document.body.classList.toggle('ro',roEl.checked);
roEl.onchange=()=>{localStorage.setItem('as_ro',roEl.checked?'1':'0');document.body.classList.toggle('ro',roEl.checked)};
if(!('speechSynthesis' in window))ttsEl.parentElement.style.display='none';
ttsEl.checked=localStorage.getItem('as_tts')==='1';ttsEl.onchange=()=>{localStorage.setItem('as_tts',ttsEl.checked?'1':'0');if(!ttsEl.checked)speechSynthesis.cancel()};
/* 3D eskiz: çatın içində açılır (Şkaf Cızım baxış rejimi), istəsə tam ekran */
box.addEventListener('click',e=>{const a=e.target.closest('a[data-v3d]');if(!a)return;e.preventDefault();const u=a.dataset.v3d,host=a.closest('.b');
  const old=host.nextElementSibling;if(old&&old.classList.contains('v3dbox')&&old.dataset.u===u){old.remove();return}
  document.querySelectorAll('.v3dbox').forEach(x=>x.remove());
  const d=document.createElement('div');d.className='v3dbox';d.dataset.u=u;d.innerHTML='<div class="h"><span>🧊 3D eskiz — barmaqla fırladın, iki barmaqla yaxınlaşdırın</span><a href="'+esc(u)+'" target="_blank" rel="noopener">⤢ Tam ekran</a><button type="button">✕</button></div><iframe src="'+esc(u)+'" allow="fullscreen" loading="lazy"></iframe>';
  d.querySelector('button').onclick=()=>d.remove();host.after(d);d.scrollIntoView({behavior:'smooth',block:'nearest'})});
$('#clr').onclick=async()=>{if(!confirm('Söhbət təmizlənsin? (Əməliyyatların geri al qeydləri qalır)'))return;await api({act:'clear'});box.innerHTML='';hello()};
const auto=$('#auto');auto.checked=localStorage.getItem('as_auto')!=='0';auto.onchange=()=>localStorage.setItem('as_auto',auto.checked?'1':'0');
/* səs tanıma (telefonun öz mühərriki) */
const SR=window.SpeechRecognition||window.webkitSpeechRecognition;let rec=null,listening=false,finalTxt='';
if(!SR){micBtn.style.display='none';auto.parentElement.style.display='none'}
else{rec=new SR();rec.lang='az-AZ';rec.interimResults=true;rec.continuous=false;rec.maxAlternatives=1;
  rec.onresult=e=>{let f='',i='';for(const r of e.results){(r.isFinal?f+=r[0].transcript:i+=r[0].transcript)}finalTxt=f;inp.value=(f+i).trim();fit()};
  let triedTr=false;
  const note=t=>{const d=document.createElement('div');d.className='b a err';d.textContent=t;box.appendChild(d);scroll()};
  rec.onerror=e=>{listening=false;micBtn.classList.remove('on');
    if(e.error==='no-speech'||e.error==='aborted')return;
    if((e.error==='language-not-supported'||e.error==='service-not-allowed')&&!triedTr&&rec.lang!=='tr-TR'){triedTr=true;rec.lang='tr-TR';note('Telefon Azərbaycan dilində səs tanımağı dəstəkləmir, türk dilinə keçdim. Yenidən 🎤 basın (ad və rəqəmləri yoxlayın).');return}
    if(e.error==='not-allowed'||e.error==='service-not-allowed')note('Mikrofon və ya səs tanıma bağlıdır. iPhone: Ayarlar → Gizlilik → Mikrofon və Səs Tanıma (Speech Recognition) icazələrini, həmçinin Ayarlar → Siri və Diktə (Dictation) açın; Safari-də saytın ayarından Mikrofonu «İcazə ver» edin. Ana ekrana quraşdırılmış tətbiqdə iPhone səs tanımanı dayandırır, brauzerdən açın.');
    else note('Səs tanıma xətası: '+e.error+'. Klaviaturadakı 🎤 ilə diktə edin və ya yazın.')};
  rec.onend=()=>{const was=listening;listening=false;micBtn.classList.remove('on');if(was&&auto.checked&&inp.value.trim())smart(inp.value)};
  micBtn.onclick=()=>{if(listening){rec.stop();return}if(busy)return;inp.value='';finalTxt='';try{rec.start();listening=true;micBtn.classList.add('on')}catch(e){}}}
/* quraşdırma */
let dp=null;addEventListener('beforeinstallprompt',e=>{e.preventDefault();dp=e;$('#inst').hidden=false});
$('#inst').onclick=async()=>{if(!dp)return;dp.prompt();await dp.userChoice;dp=null;$('#inst').hidden=true};
if('serviceWorker' in navigator)navigator.serviceWorker.register('sw.js').catch(()=>{});
</script></body></html>
