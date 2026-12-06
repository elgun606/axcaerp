<?php
/** mesajlar.php - müştərilərdən gələn sistem daxili mesajlar (müştəri öz hesabından yazır), cavab vermək. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/musteri_lib.php';
require_once __DIR__ . '/inc/chat_lib.php';
cu_ensure($conn); ch_ensure($conn);
$k = preg_replace('/\D/', '', (string)($_GET['k'] ?? ($_POST['k'] ?? '')));
$login = (string)($_SESSION['login'] ?? ''); $isAdm = in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true);
ch_ping($conn, $login);
if (isset($_GET['poll'])) {
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    $after = (int)($_GET['after'] ?? 0); $out = ['unread' => cu_unread_staff($conn), 'msgs' => []];
    if ($k !== '') {
        $e = $conn->real_escape_string($k);
        $out['msgs'] = d_rows($conn, "SELECT m.id, m.kim, m.metn, m.created_at, m.sifaris_id, s.sifaris_id AS kod FROM musteri_mesaj m LEFT JOIN sifarisler s ON s.id=m.sifaris_id WHERE m.tel9='$e' AND m.id>$after ORDER BY m.id ASC LIMIT 100");
        $conn->query("UPDATE musteri_mesaj SET oxundu=1 WHERE tel9='$e' AND kim='musteri'");
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE); exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'ai_ayar' && $isAdm && axca_csrf_ok($_POST['csrf'] ?? '')) {
    ch_set($conn, 'ai_aktiv', !empty($_POST['ai_aktiv']) ? '1' : '0'); ch_set($conn, 'ai_gecikme', (string)max(1, min(30, (int)($_POST['ai_gecikme'] ?? 2)))); ch_set($conn, 'sirket_info', mb_substr(trim((string)($_POST['sirket_info'] ?? '')), 0, 4000));
    header('Location: mesajlar.php' . ($k !== '' ? '?k=' . $k : '') . '#ayar'); exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') !== 'ai_ayar' && $k !== '' && axca_csrf_ok($_POST['csrf'] ?? '')) {
    cu_msg_add($conn, $k, 'biz', (string)($_POST['metn'] ?? ''), (int)($_POST['sifaris_id'] ?? 0), $login);
    header('Location: mesajlar.php?k=' . $k . '#son'); exit;
}
$all = cu_all($conn);
$conv = d_rows($conn, "SELECT tel9, COUNT(*) AS say, SUM(kim='musteri' AND oxundu=0) AS yeni, MAX(id) AS last_id, MAX(created_at) AS last_at FROM musteri_mesaj GROUP BY tel9 ORDER BY (SUM(kim='musteri' AND oxundu=0)>0) DESC, MAX(id) DESC LIMIT 200");
$cur = $k !== '' ? ($all[$k] ?? null) : null; $thread = [];
if ($k !== '') {
    $conn->query("UPDATE musteri_mesaj SET oxundu=1 WHERE tel9='" . $conn->real_escape_string($k) . "' AND kim='musteri'");
    $thread = d_rows($conn, "SELECT * FROM musteri_mesaj WHERE tel9='" . $conn->real_escape_string($k) . "' ORDER BY id ASC LIMIT 300");
}
$codeOf = []; if ($cur) foreach ($cur['orders'] as $o) $codeOf[(int)$o['id']] = $o['kod'];
axca_layout_start('Mesajlar', 'mesajlar');
?>
<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap"><h1 style="margin:0">Müştəri mesajları</h1><a class="btn ghost" href="musteriler.php" style="margin-left:auto"><i class="bi bi-people"></i> Müştərilər</a></div>
<div style="display:grid;grid-template-columns:minmax(260px,340px) 1fr;gap:12px;margin-top:12px;align-items:start" class="msgwrap">
<section class="card" style="padding:0"><?php if (!$conv): ?><div class="muted" style="padding:16px">Hələ mesaj yoxdur. Müştərilər öz hesabından yazanda burada görünəcək.</div><?php endif; ?>
<?php foreach ($conv as $cv): $m = $all[$cv['tel9']] ?? null; $last = d_one($conn, 'SELECT metn, kim FROM musteri_mesaj WHERE id=' . (int)$cv['last_id']); ?>
  <a href="mesajlar.php?k=<?= axca_h($cv['tel9']) ?>" style="display:block;padding:12px 14px;border-bottom:1px solid var(--border);text-decoration:none;color:inherit;<?= $k === $cv['tel9'] ? 'background:#e8f0fe' : '' ?>">
    <div style="display:flex;gap:8px;align-items:center"><b><?= axca_h($m ? ($m['ad'] ?: $m['telefon']) : $cv['tel9']) ?></b><?php if ($m): ?><span class="pill" style="background:<?= axca_h($m['seviye']['reng']) ?>;color:#fff;font-size:11px"><?= axca_h($m['seviye']['ad']) ?></span><?php endif; ?>
    <?= (int)$cv['yeni'] ? '<b style="margin-left:auto;background:#c0392b;color:#fff;border-radius:99px;padding:1px 8px;font-size:12px">' . (int)$cv['yeni'] . '</b>' : '<small class="muted" style="margin-left:auto">' . axca_h(substr((string)$cv['last_at'], 5, 11)) . '</small>' ?></div>
    <small class="muted"><?= $last && $last['kim'] === 'biz' ? 'Siz: ' : '' ?><?= axca_h(mb_strimwidth((string)($last['metn'] ?? ''), 0, 70, '…')) ?></small></a>
<?php endforeach; ?></section>
<section class="card"><?php if (!$cur): ?><div class="muted"><?= $k !== '' ? 'Müştəri tapılmadı.' : 'Söhbəti açmaq üçün soldan müştərini seçin.' ?></div><?php else: ?>
  <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:10px"><h3 style="margin:0"><a href="musteri.php?k=<?= axca_h($k) ?>"><?= axca_h($cur['ad'] ?: $cur['telefon']) ?></a></h3><small class="muted"><?= axca_h($cur['telefon']) ?> · <?= (int)$cur['say'] ?> sifariş</small>
    <span class="pill" style="background:<?= axca_h($cur['seviye']['reng']) ?>;color:#fff"><?= axca_h($cur['seviye']['ad']) ?></span></div>
  <div style="max-height:55vh;overflow:auto;display:flex;flex-direction:column;gap:8px;padding:4px">
  <?php foreach ($thread as $m): $mine = $m['kim'] !== 'musteri'; ?>
    <div data-id="<?= (int)$m['id'] ?>" style="align-self:<?= $mine ? 'flex-end' : 'flex-start' ?>;max-width:80%;background:<?= $m['kim'] === 'ai' ? '#ede9fe' : ($mine ? '#dbeafe' : '#f1f5f9') ?>;padding:8px 12px;border-radius:12px"><?php if ($m['kim'] === 'ai'): ?><small>🤖 AI cavabı</small><br><?php endif; ?><?php if ((int)($m['eskal'] ?? 0)): ?><small style="color:#c0392b"><b>⚠️ AI əməkdaşa ötürdü — cavabınız lazımdır</b></small><br><?php endif; ?>
      <?php if ((int)$m['sifaris_id'] > 0): ?><small><a href="sifaris_bax.php?id=<?= (int)$m['sifaris_id'] ?>">📦 Sifariş <?= axca_h($codeOf[(int)$m['sifaris_id']] ?? $m['sifaris_id']) ?></a></small><br><?php endif; ?>
      <?= nl2br(axca_h($m['metn'])) ?><br><small class="muted"><?= axca_h(substr((string)$m['created_at'], 0, 16)) ?><?= $mine && $m['user_login'] !== '' ? ' · ' . axca_h($m['user_login']) : '' ?><?= $mine ? ($m['oxundu'] ? ' · ✓ oxunub' : '') : '' ?></small></div>
  <?php endforeach; ?><span id="son"></span></div>
  <form method="post" style="margin-top:12px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="k" value="<?= axca_h($k) ?>">
    <select class="inp" name="sifaris_id" style="margin-bottom:6px"><option value="0">Ümumi</option><?php foreach ($cur['orders'] as $o): ?><option value="<?= (int)$o['id'] ?>">Sifariş <?= axca_h($o['kod']) ?></option><?php endforeach; ?></select>
    <textarea class="inp" name="metn" rows="3" style="width:100%" placeholder="Cavabınız…" required></textarea><button class="btn" style="margin-top:8px" type="submit"><i class="bi bi-send"></i> Göndər</button></form>
<?php endif; ?></section></div>
<?php if ($isAdm): $aiOn = ch_text($conn, 'ai_aktiv', '1') === '1'; ?><form method="post" id="ayar" class="card" style="margin-top:12px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="ai_ayar"><input type="hidden" name="k" value="<?= axca_h($k) ?>">
<h3 style="margin-top:0">🤖 Çat-bot (AI) ayarları</h3>
<div class="muted" style="font-size:13px;margin-bottom:8px">Bu səhifə açıq olan əməkdaşlar "onlayn" sayılır (🟢 <?= ch_online($conn) ?>). Onlayn əməkdaş yoxdursa AI dərhal cavab verir; onlayn əməkdaş varsa, qeyd olunan müddətdə cavab verilməzsə AI cavab verir. AI yalnız sifariş məlumatına və aşağıdakı şirkət məlumatına əsaslanır, şikayət/qiymət/razılaşma kimi məsələləri sizə ötürür. <b>AI açarı: <?= ai_ready() ? 'təyin olunub ✅' : 'təyin olunmayıb ❌ (serverdə config.local.php-də AI_API_KEY)' ?></b></div>
<label style="display:block;margin-bottom:8px"><input type="checkbox" name="ai_aktiv" value="1" <?= $aiOn ? 'checked' : '' ?>> AI cavablarını aktiv et</label>
<label>Əməkdaş cavab verməsə AI-yə keçmə (dəq): <input class="inp" type="number" min="1" max="30" name="ai_gecikme" value="<?= (int)ch_text($conn, 'ai_gecikme', '2') ?>" style="width:80px"></label>
<label class="muted" style="display:block;margin-top:8px">Şirkət məlumatı (iş saatları, ünvan, zəmanət şərtləri, çatdırılma qaydaları və s.) — AI yalnız buradakı məlumatı bilir:</label>
<textarea class="inp" name="sirket_info" rows="5" style="width:100%" placeholder="məs. İş saatları: bazar ertəsi–şənbə 09:00–18:00. Zəmanət 12 ay. Çatdırılma Bakı daxilində pulsuzdur..."><?= axca_h(ch_text($conn, 'sirket_info', '')) ?></textarea>
<button class="btn" style="margin-top:8px" type="submit">Saxla</button></form><?php endif; ?>
<script>(function(){var box=document.querySelector('[data-id]'),wrap=box?box.parentNode:null,last=0,k=<?= json_encode($k) ?>;
document.querySelectorAll('[data-id]').forEach(function(e){last=Math.max(last,+e.dataset.id)});
function esc(x){return String(x).replace(/[&<>"]/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]}).replace(/\n/g,'<br>')}
function tick(){fetch('mesajlar.php?poll=1&k='+encodeURIComponent(k)+'&after='+last,{credentials:'same-origin'}).then(function(r){return r.json()}).then(function(j){
 if(k&&wrap&&j.msgs&&j.msgs.length){j.msgs.forEach(function(m){if(m.id<=last)return;last=m.id;var me=m.kim!=='musteri',d=document.createElement('div');d.dataset.id=m.id;
  d.style.cssText='align-self:'+(me?'flex-end':'flex-start')+';max-width:80%;background:'+(m.kim==='ai'?'#ede9fe':me?'#dbeafe':'#f1f5f9')+';padding:8px 12px;border-radius:12px';
  d.innerHTML=(m.kim==='ai'?'<small>🤖 AI cavabı</small><br>':'')+(m.sifaris_id>0?'<small>📦 '+esc(m.kod||m.sifaris_id)+'</small><br>':'')+esc(m.metn)+'<br><small class="muted">'+String(m.created_at).substr(0,16)+'</small>';
  var s=document.getElementById('son');wrap.insertBefore(d,s);wrap.scrollTop=wrap.scrollHeight});}
 else if(!k&&j.unread>0&&!document.activeElement.matches('textarea,input')){location.reload()}}).catch(function(){})}
setInterval(tick,5000);if(wrap)wrap.scrollTop=wrap.scrollHeight})();</script>
<style>@media(max-width:800px){.msgwrap{grid-template-columns:1fr!important}}</style>
<?php axca_layout_end();
