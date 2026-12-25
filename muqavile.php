<?php
/** muqavile.php?t=<token> - müştəri müqaviləni oxuyur və onlayn imzalayır (giriş tələb etmir). */
require_once __DIR__ . '/session_init.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/muqavile_lib.php';
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
mq_ensure($conn);
$tok = preg_replace('/[^a-f0-9]/', '', (string)($_GET['t'] ?? ''));
$m = strlen($tok) >= 16 ? d_one($conn, "SELECT * FROM sifaris_muqavile WHERE token='" . $conn->real_escape_string($tok) . "' LIMIT 1") : [];
if (!$m) { http_response_code(404); echo '<!DOCTYPE html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><body style="font-family:system-ui;text-align:center;margin-top:60px"><h2>Link tapılmadı</h2></body>'; exit; }
$err = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'imza') {
    if (empty($_POST['razi'])) $err = 'Şərtlərlə razılıq xanasını işarələyin.';
    else {
        [$ok, $msg] = mq_sign($conn, $m, (string)($_POST['ad'] ?? ''), (string)($_POST['imza'] ?? ''), (string)($_SERVER['REMOTE_ADDR'] ?? ''), (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
        if ($ok) { header('Location: muqavile.php?t=' . $tok . '&ok=1'); exit; }
        $err = $msg;
    }
}
$signed = $m['status'] === 'imzalandi';
$code = (string)(d_one($conn, 'SELECT sifaris_id FROM sifarisler WHERE id=' . (int)$m['sifaris_id'])['sifaris_id'] ?? $m['sifaris_id']);
$pre = (string)($_POST['ad'] ?? '');
if ($pre === '' && !$signed) { $o = d_one($conn, 'SELECT musteri_adi FROM sifarisler WHERE id=' . (int)$m['sifaris_id']); $pre = (string)($o['musteri_adi'] ?? ''); }
?><!DOCTYPE html>
<html lang="az"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Müqavilə <?= $h($code) ?></title>
<style>*{box-sizing:border-box}body{margin:0;background:#eef2f7;font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;font-size:16px;color:#0f172a}
.w{max-width:720px;margin:0 auto;padding:14px}.c{background:#fff;border:1px solid #dbe3ee;border-radius:14px;padding:18px;margin-bottom:12px}
.txt{white-space:pre-wrap;line-height:1.55;font-size:15px}h1{font-size:20px;margin:0 0 10px}
input[type=text]{width:100%;font:inherit;padding:12px;border:1px solid #cbd5e1;border-radius:10px;margin:4px 0 12px}label{font-size:13px;font-weight:700;color:#475569}
canvas{width:100%;height:190px;border:2px dashed #94a3b8;border-radius:12px;background:#fff;touch-action:none;display:block}
button{font:inherit;font-weight:800;border:0;border-radius:12px;padding:14px 18px;color:#fff;background:#16a34a;cursor:pointer;width:100%;margin-top:12px;font-size:18px}button.g{background:#e2e8f0;color:#334155;width:auto;font-size:14px;padding:8px 14px;margin:8px 0 0}
.ok{background:#e8f7ee;color:#116b35;border:1px solid #9ad3b0;border-radius:12px;padding:12px;margin-bottom:12px}.er{background:#fdecea;color:#7f1d1d;border:1px solid #f5b5ae;border-radius:12px;padding:12px;margin-bottom:12px}
.mt{font-size:12px;color:#64748b;word-break:break-all;margin-top:8px}
#mqr{display:none}@media print{#mqr{display:flex;gap:10px;align-items:center;margin-top:16px;font-size:12px}#mqr svg{width:22mm;height:22mm}body{background:#fff}.np{display:none!important}.c{border:0;padding:0}}</style></head><body><div class="w">
<?php if (!empty($_GET['ok'])): ?><div class="ok np">✔ Müqavilə uğurla imzalandı. Təşəkkür edirik! Bu səhifəni çap edib və ya PDF kimi saxlaya bilərsiniz.</div><?php endif; ?>
<?php if ($err !== ''): ?><div class="er np"><?= $h($err) ?></div><?php endif; ?>
<div class="c"><h1>Müqavilə № <?= $h($code) ?></h1><div class="txt"><?= $h($m['metn']) ?></div></div>
<?php $gal = json_decode((string)($m['sekiller'] ?? ''), true); if (is_array($gal) && $gal && (int)($m['sekil_on'] ?? 1)): ?>
<div class="c"><b>Sifarişə əlavə olunan şəkillər</b><div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:10px"><?php foreach ($gal as $f): $u = 'uploads/orders/' . rawurlencode(basename((string)$f)); ?><a href="<?= $h($u) ?>" target="_blank" rel="noopener"><img src="<?= $h($u) ?>" alt="" loading="lazy" style="width:120px;height:120px;object-fit:cover;border-radius:10px;border:1px solid #dbe3ee"></a><?php endforeach; ?></div></div>
<?php endif; ?>
<?php if ($signed): ?>
<div class="c"><b>İmzalandı</b> ✔<br><div style="margin:8px 0"><?= $h($m['imza_ad']) ?> · <?= $h(date('d.m.Y H:i', strtotime((string)$m['signed_at']))) ?></div>
  <img src="<?= $h($m['imza_sekil']) ?>" alt="İmza" style="max-width:320px;width:100%;border:1px solid #e2e8f0;border-radius:8px">
  <div class="mt">Sənəd kodu (SHA-256): <?= $h($m['hash']) ?><br>IP: <?= $h($m['ip']) ?></div>
  <button class="g np" type="button" onclick="window.print()">🖨 Çap et / PDF saxla</button></div>
<?php else: ?>
<form method="post" class="c" id="f" autocomplete="off"><input type="hidden" name="do" value="imza"><input type="hidden" name="imza" id="imza">
  <label>Ad, soyad</label><input type="text" name="ad" value="<?= $h($pre) ?>" required minlength="3" placeholder="Ad Soyad">
  <label>İmzanızı aşağıdakı xanaya barmağınızla və ya siçanla çəkin</label>
  <canvas id="cv"></canvas><button class="g" type="button" id="clr">Təmizlə</button>
  <label style="display:flex;gap:10px;align-items:flex-start;margin-top:14px;font-size:15px;font-weight:600;color:#0f172a"><input type="checkbox" name="razi" value="1" style="margin-top:4px;width:20px;height:20px"> Müqavilənin mətni ilə tanış oldum, şərtlərlə razıyam və onlayn imza ilə təsdiq edirəm.</label>
  <button type="submit">✍ İmzala və təsdiqlə</button></form>
<script>
(function(){
var cv=document.getElementById('cv'),ctx=cv.getContext('2d'),drawing=false,drawn=false,last=null;
function size(){var r=cv.getBoundingClientRect(),d=window.devicePixelRatio||1;cv.width=Math.round(r.width*d);cv.height=Math.round(r.height*d);ctx.scale(d,d);ctx.lineWidth=2.4;ctx.lineCap='round';ctx.lineJoin='round';ctx.strokeStyle='#0f172a';drawn=false;}
size();
function pos(e){var r=cv.getBoundingClientRect();return {x:e.clientX-r.left,y:e.clientY-r.top};}
cv.addEventListener('pointerdown',function(e){drawing=true;last=pos(e);cv.setPointerCapture(e.pointerId);ctx.beginPath();ctx.moveTo(last.x,last.y);ctx.lineTo(last.x+.01,last.y+.01);ctx.stroke();drawn=true;e.preventDefault();});
cv.addEventListener('pointermove',function(e){if(!drawing)return;var p=pos(e);ctx.beginPath();ctx.moveTo(last.x,last.y);ctx.lineTo(p.x,p.y);ctx.stroke();last=p;e.preventDefault();});
['pointerup','pointercancel','pointerleave'].forEach(function(n){cv.addEventListener(n,function(){drawing=false;});});
document.getElementById('clr').onclick=function(){ctx.clearRect(0,0,cv.width,cv.height);drawn=false;};
document.getElementById('f').onsubmit=function(e){
  if(!drawn){alert('Zəhmət olmasa imzanızı çəkin.');e.preventDefault();return;}
  var t=document.createElement('canvas');t.width=cv.width;t.height=cv.height;var c2=t.getContext('2d');c2.fillStyle='#fff';c2.fillRect(0,0,t.width,t.height);c2.drawImage(cv,0,0);
  document.getElementById('imza').value=t.toDataURL('image/png');
};
})();
</script>
<?php endif; ?>
<div id="mqr"><span></span><small>Müqavilənin elektron nüsxəsi:<br>kodu telefonla oxudun</small></div><script src="assets/vendor/qrcode.js"></script><script>try{const q=qrcode(0,'M');q.addData(<?= json_encode(mq_url($m)) ?>);q.make();document.querySelector('#mqr span').innerHTML=q.createSvgTag({cellSize:3,margin:0,scalable:true})}catch(e){document.getElementById('mqr').remove()}</script>
<div class="mt np" style="text-align:center"><?= $h($m['sirket']) ?></div></div></body></html>
