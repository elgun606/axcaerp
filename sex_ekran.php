<?php
/**
 * sex_ekran.php - sexdəki ümumi monitor: "İşçi X → Y masasına yaxınlaş" çağırışları (yazı + səs).
 * Giriş tələb etmir, gizli link ilə açılır: sex_ekran.php?k=<açar> (link: İş masaları səhifəsində).
 */
require_once __DIR__ . '/session_init.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/dash_lib.php';
require_once __DIR__ . '/inc/sex_lib.php';
require_once __DIR__ . '/inc/reytinq_lib.php';
$key = (string)($_GET['k'] ?? ($_POST['k'] ?? ''));
if (!sx_ensure($conn) || $key === '' || !hash_equals(sx_token($conn), $key)) {
    http_response_code(404);
    echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><body style="font-family:system-ui;background:#0f172a;color:#e2e8f0;display:grid;place-items:center;height:100vh;margin:0"><div style="text-align:center"><h2>Bu ünvan etibarsızdır</h2><p>Düzgün linki İş masaları səhifəsindən götürün.</p></div>';
    exit;
}
if (isset($_GET['poll'])) {
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    echo json_encode(['calls' => array_map(fn($r) => ['id' => (int)$r['id'], 'ad' => $r['ad'], 'masa' => $r['masa'], 'say' => $r['say'], 'is' => (string)($r['is_ad'] ?? ''), 'kod' => (string)($r['kod'] ?? ''), 'tip' => $r['tip'], 'metn' => $r['metn'], 'vaxt' => substr((string)$r['created_at'], 11, 5)], sx_active($conn))], JSON_UNESCAPED_UNICODE);
    exit;
}
if (isset($_GET['board'])) { header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); echo json_encode(sx_board($conn), JSON_UNESCAPED_UNICODE); exit; }
if (isset($_GET['rank'])) { header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); echo json_encode(rt_board($conn), JSON_UNESCAPED_UNICODE); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['ack'])) { sx_ack($conn, (int)$_POST['ack']); header('Content-Type: application/json'); echo '{"ok":true}'; exit; }
?><!DOCTYPE html>
<html lang="az"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Sex ekranı</title>
<style>
*{box-sizing:border-box}html,body{height:100%;margin:0}
body{font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#0b1220;color:#e5ecf6;display:flex;flex-direction:column;overflow:hidden}
header{display:flex;align-items:center;gap:16px;padding:6px 22px;background:#0b1220;flex:none}
header h1{margin:0;font-size:26px}.sp{flex:1}#clk{font-size:34px;font-weight:700;font-variant-numeric:tabular-nums}
#snd{border:0;border-radius:10px;padding:4px 10px;font-size:16px;opacity:.6;font-weight:700;cursor:pointer;background:#f59e0b;color:#1a1200}#snd.on{background:#14532d;color:#bbf7d0}
main{flex:1;min-height:0;padding:14px 22px;display:flex;flex-direction:column;gap:12px}
.call{display:flex;align-items:center;gap:26px;background:#14213d;border:3px solid #3b82f6;border-radius:22px;padding:14px 28px;cursor:pointer;animation:pulse 1.4s infinite}
.call .nm{font-size:48px;font-weight:800;line-height:1.05}.call .arr{font-size:54px;color:#60a5fa}.call .ms{font-size:46px;font-weight:700;color:#fde68a}
.call .sub{font-size:22px;color:#94a3b8;margin-top:8px}.call .tm{margin-left:auto;font-size:26px;color:#94a3b8;text-align:right}.call .tm b{display:block;font-size:20px;color:#7dd3fc;margin-top:6px}
@keyframes pulse{0%,100%{box-shadow:0 0 0 0 rgba(59,130,246,.55)}50%{box-shadow:0 0 0 18px rgba(59,130,246,0)}}
.empty{margin:auto;text-align:center;color:#475569}.empty b{display:block;font-size:44px;color:#64748b;margin-bottom:10px}.empty span{font-size:22px}
#bd{flex:1;min-height:0;display:flex;flex-direction:column;background:#111a2e;border:1px solid #1f2b45;border-radius:18px;padding:10px 22px}
#bd h2{margin:0 0 4px;font-size:clamp(18px,2.6vh,30px);color:#94a3b8;font-weight:700;letter-spacing:.04em}
.rw{flex:1;min-height:30px;display:flex;align-items:center;gap:18px;border-top:1px solid #1f2b45;font-size:clamp(16px,3.7vh,44px);font-weight:800}
.rw .no{width:2.2em;color:#64748b;text-align:right}.rw .nm3{flex:0 0 38%;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.rw .tr{flex:1;height:.55em;background:#1a2640;border-radius:.3em;overflow:hidden}.rw .tr i{display:block;height:100%;background:#3b82f6;border-radius:.3em}
.rw .sc{width:2.6em;text-align:right;color:#fde68a}.rw.top .nm3{color:#fde68a}.rw.top .tr i{background:#f59e0b}
#veil{position:fixed;inset:0;background:rgba(5,10,20,.92);display:grid;place-items:center;z-index:9;text-align:center}
#veil button{font-size:30px;font-weight:800;padding:26px 48px;border:0;border-radius:20px;background:#f59e0b;color:#1a1200;cursor:pointer}#veil p{color:#94a3b8;font-size:18px;margin-top:18px}
</style></head><body>
<header><span class="sp"></span><button id="snd" type="button" title="Səs">🔇</button><span id="clk"></span></header>
<main><div id="m" style="display:flex;flex-direction:column;gap:12px;flex:none;max-height:38vh;overflow:auto"></div><div id="bd" style="display:none"></div></main>
<div id="veil"><div><button type="button" id="go">🔊 Səsi aktiv et</button><p>Brauzer səsi yalnız bir toxunuşdan sonra icazə verir. Ekranı bir dəfə basın.</p></div></div>
<script>
const KEY=<?= json_encode($key) ?>;let sound=false,seen={},voice=null,lang='az-AZ';
const esc=s=>String(s).replace(/[&<>"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
function pick(){const v=speechSynthesis.getVoices();voice=v.find(x=>/^az/i.test(x.lang))||v.find(x=>/^tr/i.test(x.lang))||null;lang=voice?voice.lang:'az-AZ'}
if('speechSynthesis' in window){pick();speechSynthesis.onvoiceschanged=pick}
function beep(){try{const a=new (window.AudioContext||window.webkitAudioContext)();[880,1175,880].forEach((f,i)=>{const o=a.createOscillator(),g=a.createGain();o.frequency.value=f;o.type='sine';o.connect(g);g.connect(a.destination);const t=a.currentTime+i*.22;g.gain.setValueAtTime(.0001,t);g.gain.exponentialRampToValueAtTime(.35,t+.03);g.gain.exponentialRampToValueAtTime(.0001,t+.2);o.start(t);o.stop(t+.22)})}catch(e){}}
function phrase(c){if(c.tip==='mesaj'||c.tip==='band')return c.metn;const tr=/^tr/i.test(lang),m=(c.masa||'').replace(/\s*masas[ıi]\s*$/i,'').trim(),n=c.ad.charAt(0).toUpperCase()+c.ad.slice(1),t=(c.is||'').trim();let p;if(tr)p=m?n+', '+m+' masasına yaklaşın.':n+', lütfen yaklaşın.';else p=m?n+', '+m+' masasına yaxınlaş.':n+', yaxınlaşın.';if(t)p+=(tr?' Görev: ':' Tapşırıq: ')+t+'.';return p}
function speak(t,rep){if(!sound)return;beep();if(!('speechSynthesis' in window))return;setTimeout(()=>{for(let i=0;i<(rep||1);i++){const u=new SpeechSynthesisUtterance(t);u.lang=lang;if(voice)u.voice=voice;u.rate=.92;u.volume=1;speechSynthesis.speak(u)}},800)}
function unlock(){sound=true;$('#veil').style.display='none';$('#snd').className='on';$('#snd').textContent='🔊';speak(/^tr/i.test(lang)?'Atölye ekranı hazır':'Sex ekranı hazırdır',1)}
const $=s=>document.querySelector(s);$('#go').onclick=unlock;$('#snd').onclick=()=>{if(sound){sound=false;speechSynthesis.cancel();$('#snd').className='';$('#snd').textContent='🔇'}else unlock()};
function clock(){const d=new Date();$('#clk').textContent=d.toLocaleTimeString('az',{hour:'2-digit',minute:'2-digit'})}clock();setInterval(clock,15000);
function render(calls){const m=$('#m');if(!calls.length){m.innerHTML='';return}
 m.innerHTML=calls.map(c=>'<div class="call" data-id="'+c.id+'"><div><div class="nm">'+esc(c.ad)+'</div></div><div class="arr">→</div><div><div class="ms">'+esc(c.masa||'Sex')+'</div><div class="sub">'+esc(c.is?c.is+(c.kod?' · sifariş '+c.kod:''):c.metn)+'</div></div><div class="tm">'+esc(c.vaxt)+'<b>toxunun: '+(c.tip==='band'?'getdi':'gəldi')+'</b></div></div>').join('');
 m.querySelectorAll('.call').forEach(e=>e.onclick=async()=>{const fd=new FormData();fd.append('k',KEY);fd.append('ack',e.dataset.id);await fetch('sex_ekran.php',{method:'POST',body:fd});poll()})}
let Q=[],busy=false;
/* Elanlar (tip mesaj) növbənin BAŞINA düşür və 3 dəfə oxunur; digər çağırışlar onlar bitənə qədər gözləyir. */
function enqueue(text,rep){if(!sound)return;const n=rep||1;if(rep===3){Q.unshift(...Array(3).fill(text))}else Q.push(...Array(n).fill(text));drain()}
function drain(){if(busy||!sound||!Q.length||!('speechSynthesis' in window))return;busy=true;const t=Q.shift();beep();let done=false;const next=()=>{if(done)return;done=true;busy=false;setTimeout(drain,400)};
  const u=new SpeechSynthesisUtterance(t);u.lang=lang;if(voice)u.voice=voice;u.rate=.92;u.volume=1;u.onend=next;u.onerror=next;setTimeout(()=>{speechSynthesis.speak(u);setTimeout(next,Math.max(8000,t.length*120))},800)}
function ackQuiet(id){const fd=new FormData();fd.append('k',KEY);fd.append('ack',id);fetch('sex_ekran.php',{method:'POST',body:fd}).catch(()=>{})}
async function poll(){try{const r=await fetch('sex_ekran.php?poll=1&k='+encodeURIComponent(KEY),{cache:'no-store'});if(!r.ok)return;const j=await r.json();const now=Date.now();
  j.calls.forEach(c=>{const s=seen[c.id];if(!s){seen[c.id]={t:now,n:1};if(c.tip==='mesaj'){enqueue(phrase(c),3);setTimeout(()=>ackQuiet(c.id),45000)}else enqueue(phrase(c),1)}else if(sound&&!Q.length&&!busy&&c.tip!=='mesaj'&&now-s.t>(s.n===1?20000:60000)){s.t=now;s.n++;enqueue(phrase(c),1)}});
  Object.keys(seen).forEach(k=>{if(!j.calls.find(c=>String(c.id)===k))delete seen[k]});render(j.calls)}catch(e){}}
const MON=['','Yanvar','Fevral','Mart','Aprel','May','İyun','İyul','Avqust','Sentyabr','Oktyabr','Noyabr','Dekabr'];
let RK=null,BD=null,panels=[],cur=-1;
function rowsRank(){return RK.rows.map((r,i)=>'<div class="rw'+(i===0?' top':'')+'"><span class="no">'+(i+1)+'</span><span class="nm3">'+esc(r.ad.toLocaleUpperCase('az-AZ'))+(i===0?' 🏆':'')+'</span><span class="tr"><i style="width:'+Math.max(2,Math.min(100,r.cem))+'%"></i></span><span class="sc">'+Math.round(r.cem)+'</span></div>').join('')}
function rowsDue(list,late){return list.map(o=>'<div class="rw"><span class="nm3">'+esc(o.ad)+'</span><span class="sc" style="width:auto;color:'+(late?'#fca5a5':'#7dd3fc')+'">'+esc(o.kod)+(late?' · '+o.gun+' gün gecikib':'')+'</span></div>').join('')}
function buildPanels(){panels=[];
 if(RK&&RK.rows.length)panels.push({t:MON[+RK.ym.slice(5)].toLocaleUpperCase('az-AZ')+' USTALAR REYTİNQİ · 100 BAL',h:rowsRank()});
 if(BD){
  panels.push({t:'BU GÜN VERİLMƏLİ SİFARİŞLƏR · '+BD.today.length,h:BD.today.length?rowsDue(BD.today,false):'<div class="rw"><span class="nm3" style="color:#64748b">Bu gün verilməli sifariş yoxdur</span></div>'});
  panels.push({t:'GECİKƏN SİFARİŞLƏR · '+BD.late.length,h:BD.late.length?rowsDue(BD.late,true):'<div class="rw"><span class="nm3" style="color:#64748b">Gecikən sifariş yoxdur</span></div>'});
 }}
/* Panellər növbə ilə dəyişir (reklam kimi). adv=true növbəti panelə keçir, false yalnız məlumatı yeniləyir. */
function showPanel(adv){buildPanels();const e=$('#bd');if(!panels.length){e.style.display='none';return}
 if(adv||cur<0||cur>=panels.length)cur=(cur+1)%panels.length;
 if(cur>=panels.length)cur=0;const p=panels[cur];e.style.display='flex';e.innerHTML='<h2>'+p.t+'</h2>'+p.h}
async function rank(){try{const r=await fetch('sex_ekran.php?rank=1&k='+encodeURIComponent(KEY),{cache:'no-store'});if(r.ok){RK=await r.json();showPanel(false)}}catch(e){}}
async function due(){try{const r=await fetch('sex_ekran.php?board=1&k='+encodeURIComponent(KEY),{cache:'no-store'});if(r.ok){BD=await r.json();showPanel(false)}}catch(e){}}
poll();setInterval(poll,3000);rank();due();setInterval(rank,300000);setInterval(due,60000);setInterval(()=>showPanel(true),12000);
</script></body></html>
