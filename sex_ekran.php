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
if (isset($_GET['rank'])) { header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); echo json_encode(rt_board($conn), JSON_UNESCAPED_UNICODE); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['ack'])) { sx_ack($conn, (int)$_POST['ack']); header('Content-Type: application/json'); echo '{"ok":true}'; exit; }
?><!DOCTYPE html>
<html lang="az"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Sex ekranı</title>
<style>
*{box-sizing:border-box}html,body{height:100%;margin:0}
body{font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#0b1220;color:#e5ecf6;display:flex;flex-direction:column;overflow:hidden}
header{display:flex;align-items:center;gap:16px;padding:14px 26px;background:#111a2e;border-bottom:1px solid #1f2b45;flex:none}
header h1{margin:0;font-size:26px}.sp{flex:1}#clk{font-size:34px;font-weight:700;font-variant-numeric:tabular-nums}
#snd{border:0;border-radius:12px;padding:10px 18px;font-size:17px;font-weight:700;cursor:pointer;background:#f59e0b;color:#1a1200}#snd.on{background:#14532d;color:#bbf7d0}
main{flex:1;padding:26px;display:flex;flex-direction:column;gap:18px;overflow:auto}
.call{display:flex;align-items:center;gap:26px;background:#14213d;border:3px solid #3b82f6;border-radius:22px;padding:24px 32px;cursor:pointer;animation:pulse 1.4s infinite}
.call .nm{font-size:60px;font-weight:800;line-height:1.05}.call .arr{font-size:54px;color:#60a5fa}.call .ms{font-size:56px;font-weight:700;color:#fde68a}
.call .sub{font-size:22px;color:#94a3b8;margin-top:8px}.call .tm{margin-left:auto;font-size:26px;color:#94a3b8;text-align:right}.call .tm b{display:block;font-size:20px;color:#7dd3fc;margin-top:6px}
@keyframes pulse{0%,100%{box-shadow:0 0 0 0 rgba(59,130,246,.55)}50%{box-shadow:0 0 0 18px rgba(59,130,246,0)}}
.empty{margin:auto;text-align:center;color:#475569}.empty b{display:block;font-size:44px;color:#64748b;margin-bottom:10px}.empty span{font-size:22px}
#bd{background:#111a2e;border:1px solid #1f2b45;border-radius:20px;padding:20px 26px}
#bd h2{margin:0 0 4px;font-size:26px}#bd .sm{color:#64748b;font-size:15px;margin-bottom:14px}
.win{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px;margin-bottom:16px}.win div{background:#16233f;border-radius:14px;padding:12px 16px}.win span{display:block;color:#94a3b8;font-size:15px}.win b{font-size:28px;color:#fde68a}
#bd table{width:100%;border-collapse:collapse;font-size:22px}#bd th{color:#64748b;font-size:15px;font-weight:600;text-align:right;padding:4px 10px}#bd th:nth-child(1),#bd td:nth-child(1){text-align:left}#bd td{padding:8px 10px;text-align:right;border-top:1px solid #1f2b45;font-variant-numeric:tabular-nums}
#bd td.tt{font-weight:800;color:#fde68a;font-size:26px}#bd td.nm2{font-weight:700}.bar{display:inline-block;height:8px;border-radius:4px;background:#3b82f6;vertical-align:middle;margin-right:8px}
#veil{position:fixed;inset:0;background:rgba(5,10,20,.92);display:grid;place-items:center;z-index:9;text-align:center}
#veil button{font-size:30px;font-weight:800;padding:26px 48px;border:0;border-radius:20px;background:#f59e0b;color:#1a1200;cursor:pointer}#veil p{color:#94a3b8;font-size:18px;margin-top:18px}
</style></head><body>
<header><h1>🔔 Sex ekranı</h1><span class="sp"></span><button id="snd" type="button">🔊 Səs: söndürülüb</button><span id="clk"></span></header>
<main><div id="m" style="display:flex;flex-direction:column;gap:18px"></div><div id="bd" style="display:none"></div></main>
<div id="veil"><div><button type="button" id="go">🔊 Səsi aktiv et</button><p>Brauzer səsi yalnız bir toxunuşdan sonra icazə verir. Ekranı bir dəfə basın.</p></div></div>
<script>
const KEY=<?= json_encode($key) ?>;let sound=false,seen={},voice=null,lang='az-AZ';
const esc=s=>String(s).replace(/[&<>"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
function pick(){const v=speechSynthesis.getVoices();voice=v.find(x=>/^az/i.test(x.lang))||v.find(x=>/^tr/i.test(x.lang))||null;lang=voice?voice.lang:'az-AZ'}
if('speechSynthesis' in window){pick();speechSynthesis.onvoiceschanged=pick}
function beep(){try{const a=new (window.AudioContext||window.webkitAudioContext)();[880,1175,880].forEach((f,i)=>{const o=a.createOscillator(),g=a.createGain();o.frequency.value=f;o.type='sine';o.connect(g);g.connect(a.destination);const t=a.currentTime+i*.22;g.gain.setValueAtTime(.0001,t);g.gain.exponentialRampToValueAtTime(.35,t+.03);g.gain.exponentialRampToValueAtTime(.0001,t+.2);o.start(t);o.stop(t+.22)})}catch(e){}}
function phrase(c){const tr=/^tr/i.test(lang),m=(c.masa||'').replace(/\s*masas[ıi]\s*$/i,'').trim(),n=c.ad.charAt(0).toUpperCase()+c.ad.slice(1);if(tr)return m?n+', '+m+' masasına yaklaşın.':n+', lütfen yaklaşın.';return m?n+', '+m+' masasına yaxınlaş.':n+', yaxınlaşın.'}
function speak(t,rep){if(!sound)return;beep();if(!('speechSynthesis' in window))return;setTimeout(()=>{for(let i=0;i<(rep||1);i++){const u=new SpeechSynthesisUtterance(t);u.lang=lang;if(voice)u.voice=voice;u.rate=.92;u.volume=1;speechSynthesis.speak(u)}},800)}
function unlock(){sound=true;$('#veil').style.display='none';$('#snd').className='on';$('#snd').textContent='🔊 Səs: aktiv';speak(/^tr/i.test(lang)?'Atölye ekranı hazır':'Sex ekranı hazırdır',1)}
const $=s=>document.querySelector(s);$('#go').onclick=unlock;$('#snd').onclick=()=>{if(sound){sound=false;speechSynthesis.cancel();$('#snd').className='';$('#snd').textContent='🔊 Səs: söndürülüb'}else unlock()};
function clock(){const d=new Date();$('#clk').textContent=d.toLocaleTimeString('az',{hour:'2-digit',minute:'2-digit'})}clock();setInterval(clock,15000);
function render(calls){const m=$('#m');if(!calls.length){m.innerHTML='';return}
 m.innerHTML=calls.map(c=>'<div class="call" data-id="'+c.id+'"><div><div class="nm">'+esc(c.ad)+'</div></div><div class="arr">→</div><div><div class="ms">'+esc(c.masa||'Sex')+'</div><div class="sub">'+esc(c.is?c.is+(c.kod?' · sifariş '+c.kod:''):c.metn)+'</div></div><div class="tm">'+esc(c.vaxt)+'<b>toxunun: gəldi</b></div></div>').join('');
 m.querySelectorAll('.call').forEach(e=>e.onclick=async()=>{const fd=new FormData();fd.append('k',KEY);fd.append('ack',e.dataset.id);await fetch('sex_ekran.php',{method:'POST',body:fd});poll()})}
async function poll(){try{const r=await fetch('sex_ekran.php?poll=1&k='+encodeURIComponent(KEY),{cache:'no-store'});if(!r.ok)return;const j=await r.json();const now=Date.now();
  j.calls.forEach(c=>{const s=seen[c.id];if(!s){seen[c.id]={t:now,n:1};speak(phrase(c),2)}else if(sound&&now-s.t>(s.n===1?20000:60000)){s.t=now;s.n++;speak(phrase(c),1)}});
  Object.keys(seen).forEach(k=>{if(!j.calls.find(c=>String(c.id)===k))delete seen[k]});render(j.calls)}catch(e){}}
const MON=['','Yanvar','Fevral','Mart','Aprel','May','İyun','İyul','Avqust','Sentyabr','Oktyabr','Noyabr','Dekabr'];
function board(b){const e=$('#bd');if(!b.rows.length){e.style.display='none';return}e.style.display='block';
 const W={usta:'🏆 Ayın ustası',is:'💪 Ən çox işləyən',mes:'🕘 Ən məsuliyyətli',sehvsiz:'🎯 Ən səhvsiz'};
 e.innerHTML='<h2>🏆 '+MON[+b.ym.slice(5)]+' reytinqi · 100 bal</h2><div class="sm">İş 25% · Davamiyyət 25% · Səhvsizlik 25% · Quraşdırma 25% · yeniləndi '+esc(b.at)+'</div>'
 +'<div class="win">'+Object.keys(W).filter(k=>b.win[k]).map(k=>'<div><span>'+W[k]+'</span><b>'+esc(b.win[k])+'</b></div>').join('')+'</div>'
 +'<table><thead><tr><th>İşçi</th><th>İş</th><th>Davamiyyət</th><th>Səhvsizlik</th><th>Quraşdırma</th><th>Cəmi</th></tr></thead><tbody>'
 +b.rows.map((r,i)=>'<tr><td class="nm2">'+(i+1)+'. '+esc(r.ad)+'</td><td>'+r.is+'</td><td>'+r.dav+'</td><td>'+r.seh+'</td><td>'+r.qur+'</td><td class="tt"><span class="bar" style="width:'+Math.round(r.cem*1.6)+'px"></span>'+r.cem+'</td></tr>').join('')+'</tbody></table>'}
async function rank(){try{const r=await fetch('sex_ekran.php?rank=1&k='+encodeURIComponent(KEY),{cache:'no-store'});if(r.ok)board(await r.json())}catch(e){}}
poll();setInterval(poll,3000);rank();setInterval(rank,300000);
</script></body></html>
