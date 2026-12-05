<?php
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/orders_lib.php';

$id = (int)($_GET['id'] ?? 0);
$o = $id > 0 ? d_one($conn, "SELECT s.* FROM sifarisler s WHERE s.id=$id LIMIT 1") : [];
if (!$o) { http_response_code(404); axca_layout_start('Sifariş tapılmadı', 'orders'); echo '<div class="card">Sifariş tapılmadı. <a href="sifarisler.php">Siyahıya qayıt</a></div>'; axca_layout_end(); exit; }

$payOk = d_table($conn, 'satis_odenisleri') && d_col($conn, 'satis_odenisleri', 'satis_type') && d_col($conn, 'satis_odenisleri', 'satis_id');
$payDt = d_pick($conn, 'satis_odenisleri', ['pay_dt', 'tarix', 'created_at']);
$payAm = d_pick($conn, 'satis_odenisleri', ['mebleg', 'amount']);
$payDel = d_col($conn, 'satis_odenisleri', 'deleted_at') ? ' AND deleted_at IS NULL' : '';

/* ---------- ödəniş əlavə et ---------- */
$flash = ''; $flashErr = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'pay') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) {
        $flashErr = 'Sessiya xətası, səhifəni yeniləyin.';
    } elseif (!$payOk || $payDt === '' || $payAm === '') {
        $flashErr = 'Ödəniş cədvəli tapılmadı.';
    } else {
        $amt = o_float($_POST['mebleg'] ?? 0);
        $dt = trim((string)($_POST['pay_dt'] ?? ''));
        $dt = str_replace('T', ' ', $dt);
        if (strlen($dt) === 16) $dt .= ':00';
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $dt)) $dt = date('Y-m-d H:i:s');
        $method = mb_substr(trim((string)($_POST['method'] ?? '')), 0, 40);
        $qeyd = mb_substr(trim((string)($_POST['qeyd'] ?? '')), 0, 255);
        if (abs($amt) < 0.0001) {
            $flashErr = 'Məbləğ 0 ola bilməz.';
        } else {
            if ($amt < 0 && $qeyd === '') $qeyd = 'Düzəliş (geri qaytarma)';
            $cols = ['satis_type', 'satis_id', $payDt, $payAm]; $qs = ['?', '?', '?', '?']; $types = 'siss';
            $amtS = number_format($amt, 2, '.', ''); $bind = ['sifaris', $id, $dt, $amtS];
            if (d_col($conn, 'satis_odenisleri', 'method')) { $cols[] = 'method'; $qs[] = '?'; $types .= 's'; $bind[] = $method; }
            if (d_col($conn, 'satis_odenisleri', 'qeyd'))   { $cols[] = 'qeyd';   $qs[] = '?'; $types .= 's'; $bind[] = $qeyd; }
            $st = $conn->prepare('INSERT INTO satis_odenisleri (`' . implode('`,`', $cols) . '`) VALUES (' . implode(',', $qs) . ')');
            if ($st) {
                $st->bind_param($types, ...$bind);
                if ($st->execute()) { $st->close(); header('Location: sifaris_bax.php?id=' . $id . '&odenis=1'); exit; }
                $flashErr = 'Xəta: ' . $st->error; $st->close();
            } else $flashErr = 'Xəta: ' . $conn->error;
        }
    }
}

/* ---------- təxmini hazır olma tarixi ---------- */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'eta') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $flashErr = 'Sessiya xətası, səhifəni yeniləyin.';
    else {
        $d = trim((string)($_POST['hazir_tarix'] ?? ''));
        if (isset($_POST['clear'])) $d = '';
        if (o_eta_set($conn, $id, $d, (string)($_POST['eta_qeyd'] ?? ''), (string)($_SESSION['login'] ?? ''))) { header('Location: sifaris_bax.php?id=' . $id . '&eta=1'); exit; }
        $flashErr = 'Tarix saxlanmadı (tarix formatı və ya cədvəl xətası).';
    }
}

/* ---------- məlumatlar ---------- */
$stMap = o_status_map($conn);
$prodName = '';
if (!empty($o['custom_product_name'])) $prodName = (string)$o['custom_product_name'];
elseif (!empty($o['product_id']) && d_table($conn, 'products')) $prodName = (string)(d_one($conn, 'SELECT ad FROM products WHERE id=' . (int)$o['product_id'] . ' LIMIT 1')['ad'] ?? '');

$catNames = [];
$kids = array_filter(array_map('intval', explode(',', (string)($o['kateqoriya_id'] ?? ''))));
if ($kids && d_table($conn, 'kateqoriyalar')) $catNames = array_column(d_rows($conn, 'SELECT ad FROM kateqoriyalar WHERE id IN (' . implode(',', $kids) . ')'), 'ad');

$miqdar = max(1, (int)($o['miqdar'] ?? 1));
$total = (float)($o['qiymet'] ?? 0) * (d_col($conn, 'sifarisler', 'miqdar') ? $miqdar : 1);
$adv = (float)($o['satis'] ?? 0);

$pays = [];
if ($payOk && $payDt !== '' && $payAm !== '') {
    $pays = d_rows($conn, "SELECT `$payDt` AS dt, `$payAm` AS am" . (d_col($conn, 'satis_odenisleri', 'method') ? ', method' : ", '' AS method") . (d_col($conn, 'satis_odenisleri', 'qeyd') ? ', qeyd' : ", '' AS qeyd")
        . " FROM satis_odenisleri WHERE satis_type='sifaris' AND satis_id=$id$payDel ORDER BY `$payDt` ASC");
}
$paidExtra = array_sum(array_map(fn($p) => (float)$p['am'], $pays));
$paid = $adv + $paidExtra;
$left = max(0, $total - $paid);

$imgs = d_table($conn, 'sifaris_sekiller') ? array_column(d_rows($conn, "SELECT sekil FROM sifaris_sekiller WHERE sifaris_id=$id ORDER BY id ASC"), 'sekil') : [];

$bolme = [];
if (d_table($conn, 'sifaris_hesabat_bolmeleri') && d_table($conn, 'hesabat_bolmeleri')) {
    $adCol = d_pick($conn, 'hesabat_bolmeleri', ['ad', 'title', 'name', 'slug']);
    $hasSl = d_col($conn, 'sifaris_hesabat_bolmeleri', 'status_slug');
    if ($adCol !== '') $bolme = d_rows($conn, "SELECT h.`$adCol` AS ad, " . ($hasSl ? 'x.status_slug' : "''") . " AS st
                                               FROM sifaris_hesabat_bolmeleri x JOIN hesabat_bolmeleri h ON h.id = x.bolme_id WHERE x.sifaris_id=$id ORDER BY h.id");
}

$code = (string)($o['sifaris_id'] ?? $id);
$phone = o_phone_intl((string)($o['telefon'] ?? ''));
$trackUrl = o_track_url($id, $code);
$etaMan = o_eta_get($conn, $id);
$etaEst = o_eta_estimate($conn, $o);
$etaPub = o_eta_public($conn, $o);
$etaSug = '';
if ($etaEst) $etaSug = date('Y-m-d', max(strtotime(date('Y-m-d')) + 86400, (strtotime((string)($o['tarix'] ?? 'now')) ?: time()) + $etaEst['days'] * 86400));
$specs = [];
foreach (['en' => 'En', 'derinlik' => 'Dərinlik', 'hundurluk' => 'Hündürlük'] as $k => $lab) if ((float)($o[$k] ?? 0) > 0) $specs[] = $lab . ': ' . rtrim(rtrim(number_format((float)$o[$k], 1, '.', ''), '0'), '.') . ' sm';

$fmt = fn(float $v) => number_format($v, 2, '.', '') . ' AZN';
$stTitle = (string)($stMap[strtolower((string)($o['status_slug'] ?? ''))]['title'] ?? '');
$sec = [];
$sec[] = ['code',  'Sifariş kodu', "Sifariş kodu: $code", true];
if ($prodName !== '') $sec[] = ['prod', 'Məhsul', 'Məhsul: ' . $prodName . ($miqdar > 1 ? ' × ' . $miqdar . ' ədəd' : ''), true];
if ($catNames) $sec[] = ['cat', 'Kateqoriya', 'Kateqoriya: ' . implode(', ', $catNames), false];
if ($specs) $sec[] = ['size', 'Ölçülər', 'Ölçülər: ' . implode(', ', $specs), true];
$colors = [];
if (!empty($o['metal_rengi'])) $colors[] = 'Metal rəngi: ' . $o['metal_rengi'];
if (!empty($o['laminant_rengi'])) $colors[] = 'Laminant rəngi: ' . $o['laminant_rengi'];
if ($colors) $sec[] = ['color', 'Rənglər', implode("\n", $colors), true];
if (trim((string)($o['aciqlama'] ?? '')) !== '') $sec[] = ['note', 'Sifariş qeydləri', 'Qeyd: ' . trim((string)$o['aciqlama']), false];
if (trim((string)($o['unvan'] ?? '')) !== '') $sec[] = ['addr', 'Ünvan', 'Ünvan: ' . trim((string)$o['unvan']), false];
if ($stTitle !== '') $sec[] = ['status', 'Status', 'Status: ' . $stTitle, false];
$sec[] = ['date', 'Qəbul tarixi', 'Qəbul tarixi: ' . substr((string)($o['tarix'] ?? ''), 0, 10), false];
$pay = 'Ümumi məbləğ: ' . $fmt($total) . "\n" . ($paid > 0 ? 'Ödənilib: ' . $fmt($paid) . "\n" : '') . 'Qalıq: ' . $fmt($left);
$sec[] = ['pay', 'Məbləğ və ödəniş', $pay, true];
$sec[] = ['track', 'İzləmə linki', "Sifarişinizin gedişatını buradan izləyə bilərsiniz:\n" . $trackUrl, true];
$greet = 'Salam' . (!empty($o['musteri_adi']) ? ' ' . $o['musteri_adi'] : '') . "!\n\nSifarişiniz qəbul edildi.";
$phoneDisp = (string)($o['telefon'] ?? '');


axca_layout_start('Sifariş ' . $code, 'orders');
?>
<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
  <a class="btn ghost" href="sifarisler.php"><i class="bi bi-arrow-left"></i> Sifarişlər</a>
  <h1 style="margin:0">Sifariş <?= axca_h($code) ?></h1>
  <?= o_pill((string)($o['status_slug'] ?? ''), $stMap) ?>
  <?php if (($o['order_type'] ?? '') === 'ready'): ?><span class="tag">Hazır</span><?php elseif (($o['order_type'] ?? '') === 'custom'): ?><span class="tag alt">Xüsusi</span><?php endif; ?>
</div>

<?php if (!empty($_GET['yeni'])): ?><div class="warn" style="margin-top:12px;background:#e8f7ee;color:#116b35;border-color:#9ad3b0">Sifariş yaradıldı. Kod: <b><?= axca_h($code) ?></b></div><?php endif; ?>
<section class="card" style="margin-top:12px">
  <h3 style="margin-top:0"><i class="bi bi-calendar-check"></i> Təxmini hazır olma tarixi</h3>
  <div style="font-size:14px;margin-bottom:10px">
    <?php if ($etaMan): ?>Müştəriyə göstərilir: <b><?= axca_h(o_az_date($etaMan['date'])) ?></b> <span style="color:var(--text2)">(əl ilə<?= $etaMan['by'] !== '' ? ', ' . axca_h($etaMan['by']) : '' ?>)</span>
    <?php elseif ($etaPub): ?>Müştəriyə göstərilir: <b><?= axca_h(o_az_range($etaPub['from'], $etaPub['to'])) ?></b> <span style="color:var(--text2)">(avtomatik, <?= (int)$etaPub['n'] ?> oxşar işə əsasən)</span>
    <?php else: ?><span style="color:var(--text2)">Tarix yoxdur. Oxşar iş tapılmadı, əl ilə yazın.</span><?php endif; ?>
  </div>
  <?php if ($etaEst): ?><div class="notes" style="margin-bottom:10px">Keçmiş oxşar işlər (<?= (int)$etaEst['n'] ?> ədəd<?= $etaEst['basis'] === 'same' ? ', eyni kateqoriya' : ($etaEst['basis'] === 'shared' ? ', ortaq kateqoriya' : ', bütün xüsusi işlər') ?>) orta hesabla <b><?= (int)$etaEst['days'] ?> günə</b> hazır olub (adətən <?= (int)$etaEst['lo'] ?>–<?= (int)$etaEst['hi'] ?> gün). Təklif: <b><?= axca_h(o_az_date($etaSug)) ?></b></div><?php endif; ?>
  <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end">
    <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="eta">
    <div><div class="lbl">Tarix</div><input type="date" name="hazir_tarix" id="etaDate" class="inp" value="<?= axca_h($etaMan['date'] ?? '') ?>"></div>
    <div style="flex:1;min-width:180px"><div class="lbl">Müştəri üçün qeyd (istəyə bağlı)</div><input type="text" name="eta_qeyd" class="inp" style="width:100%" maxlength="255" value="<?= axca_h($etaMan['note'] ?? '') ?>" placeholder="Məs: material gec gələrsə 2 gün uzana bilər"></div>
    <button class="btn" type="submit"><i class="bi bi-check2"></i> Saxla</button>
    <?php if ($etaSug): ?><button class="btn ghost" type="button" onclick="document.getElementById('etaDate').value='<?= axca_h($etaSug) ?>'">Təklifi qoy</button><?php endif; ?>
    <?php if ($etaMan): ?><button class="btn ghost" type="submit" name="clear" value="1">Sil (avtomatik olsun)</button><?php endif; ?>
  </form>
</section>
<section class="card" id="notify" style="margin-top:12px<?= !empty($_GET['yeni']) ? ';border-color:#25d366' : '' ?>">
  <h3 style="margin-top:0"><i class="bi bi-send"></i> Müştəriyə bildiriş</h3>
  <div class="lbl">Mesaja nələr daxil olsun</div>
  <div id="nSecs" style="display:flex;flex-wrap:wrap;gap:6px 14px;margin:6px 0 12px">
    <?php foreach ($sec as $sc): ?>
      <label style="display:inline-flex;align-items:center;gap:6px;font-size:14px;cursor:pointer"><input type="checkbox" data-k="<?= axca_h($sc[0]) ?>" <?= $sc[3] ? 'checked' : '' ?>> <?= axca_h($sc[1]) ?></label>
    <?php endforeach; ?>
  </div>
  <div class="lbl">Təxmini hazır olma tarixi (təqvimdən seçin, istəyə bağlı)</div>
  <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:6px 0 12px">
    <input type="date" id="nEta" class="inp" min="<?= date('Y-m-d') ?>" value="<?= axca_h($etaMan['date'] ?? '') ?>">
    <?php if ($etaSug): ?><button type="button" class="btn ghost" id="nEtaSug" data-d="<?= axca_h($etaSug) ?>">Təklif: <?= axca_h(o_az_date($etaSug)) ?></button><?php endif; ?>
    <button type="button" class="btn ghost" id="nEtaClr">Təmizlə</button>
    <span style="font-size:12px;color:var(--text2)">Boş qalsa, mesaja tarix əlavə olunmur.</span>
  </div>
  <div class="lbl">Əlavə mətn (istəyə bağlı)</div>
  <input type="text" id="nExtra" class="inp" style="width:100%" placeholder="Məs: Hazır olma tarixi 20 dekabr, çatdırılma pulsuzdur">
  <div class="lbl" style="margin-top:10px">Mesaj (birbaşa redaktə edə bilərsiniz)</div>
  <textarea id="nMsg" rows="14" style="width:100%;font:inherit;padding:10px 12px;border:1px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text);line-height:1.5"></textarea>
  <div class="lbl" style="margin-top:10px">Telefon nömrəsi (başqa nömrəyə göndərmək üçün dəyişin)</div>
  <input type="text" id="nPhone" class="inp" style="max-width:260px" value="<?= axca_h($phoneDisp) ?>" inputmode="tel">
  <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px">
    <a class="btn green" id="waBtn" href="#" target="_blank" rel="noopener"><i class="bi bi-whatsapp"></i> WhatsApp ilə göndər</a>
    <a class="btn" id="smsBtn" href="#"><i class="bi bi-chat-dots"></i> SMS kimi göndər</a>
    <button type="button" class="btn ghost" id="cpBtn"><i class="bi bi-clipboard"></i> Mesajı kopyala</button>
    <a class="btn ghost" href="<?= axca_h($trackUrl) ?>" target="_blank" rel="noopener"><i class="bi bi-eye"></i> Müştəri səhifəsi</a>
  </div>
  <div style="font-size:12px;color:var(--text2);margin-top:8px">Qeyd qutularını dəyişəndə mesaj yenidən qurulur. Əl ilə yazdığınız dəyişikliklər düymələrə dərhal keçir. WhatsApp açılmırsa "SMS kimi göndər" eyni mesajı telefonun mesaj tətbiqində açır.</div>
</section>
<script>
(function(){
  var greet = <?= json_encode($greet, JSON_UNESCAPED_UNICODE) ?>;
  var secs = <?= json_encode(array_map(fn($x) => ['k' => $x[0], 't' => $x[2]], $sec), JSON_UNESCAPED_UNICODE) ?>;
  var eta = document.getElementById('nEta'), ay = ['yanvar','fevral','mart','aprel','may','iyun','iyul','avqust','sentyabr','oktyabr','noyabr','dekabr'];
  var ta = document.getElementById('nMsg'), ex = document.getElementById('nExtra'), ph = document.getElementById('nPhone');
  var wa = document.getElementById('waBtn'), sm = document.getElementById('smsBtn');
  function intl(v){ var p=(v||'').replace(/\D/g,''); if(!p) return ''; if(p.indexOf('994')===0) return p; if(p.length===10 && p[0]==='0') return '994'+p.slice(1); if(p.length===9) return '994'+p; return p; }
  function build(){
    var on = {}; document.querySelectorAll('#nSecs input').forEach(function(c){ on[c.dataset.k]=c.checked; });
    var parts=[greet], body=[], track='';
    secs.forEach(function(s){ if(!on[s.k]) return; if(s.k==='track') track=s.t; else body.push(s.t); });
    if(eta.value){ var p=eta.value.split('-'); body.push('Təxmini hazır olma tarixi: '+parseInt(p[2],10)+' '+ay[parseInt(p[1],10)-1]+' '+p[0]); }
    if(body.length) parts.push(body.join('\n'));
    if(ex.value.trim()) parts.push(ex.value.trim());
    if(track) parts.push(track);
    ta.value = parts.join('\n\n');
    links();
  }
  function links(){
    var n = intl(ph.value), t = encodeURIComponent(ta.value);
    wa.href = n ? 'https://wa.me/'+n+'?text='+t : '#';
    sm.href = n ? 'sms:+'+n+'?&body='+t : '#';
  }
  document.querySelectorAll('#nSecs input').forEach(function(c){ c.addEventListener('change', build); });
  eta.addEventListener('change', build);
  var sg=document.getElementById('nEtaSug'); if(sg) sg.onclick=function(){ eta.value=sg.dataset.d; build(); };
  document.getElementById('nEtaClr').onclick=function(){ eta.value=''; build(); };
  ex.addEventListener('input', build); ta.addEventListener('input', links); ph.addEventListener('input', links);
  document.getElementById('cpBtn').onclick = function(){
    var b=this, m=ta.value; (navigator.clipboard ? navigator.clipboard.writeText(m) : Promise.reject()).then(function(){ b.textContent='Kopyalandı ✓'; }, function(){ prompt('Mesajı kopyalayın:', m); });
  };
  build();
<?php if (!empty($_GET['yeni'])): ?>
  try { if (intl(ph.value) && !sessionStorage.getItem('wa_<?= (int)$id ?>')) { sessionStorage.setItem('wa_<?= (int)$id ?>','1'); window.open(wa.href, '_blank'); } } catch(e){}
<?php endif; ?>
})();
</script>
<?php if (!empty($_GET['eta'])): ?><div class="warn" style="margin-top:12px;background:#e8f7ee;color:#116b35;border-color:#9ad3b0">Təxmini hazır olma tarixi yadda saxlandı. Mesaja əlavə etmək üçün bildiriş bölməsindəki təqvimdən tarixi seçin.</div><?php endif; ?>
<?php if (!empty($_GET['odenis'])): ?><div class="warn" style="margin-top:12px;background:#e8f7ee;color:#116b35;border-color:#9ad3b0">Ödəniş əlavə olundu.</div><?php endif; ?>
<?php if ($flashErr): ?><div class="warn" style="margin-top:12px;background:#fdecea;color:#7f1d1d;border-color:#f5b5b0"><?= axca_h($flashErr) ?></div><?php endif; ?>

<div class="orderwrap">
<div class="omain">
  <section class="card">
    <h3>Müştəri</h3>
    <div class="kv"><span>Ad</span><b><?= axca_h($o['musteri_adi'] ?? '—') ?></b></div>
    <div class="kv"><span>Telefon</span><b><a href="tel:<?= axca_h($o['telefon'] ?? '') ?>"><?= axca_h($o['telefon'] ?? '') ?></a></b></div>
    <div class="kv"><span>Ünvan</span><b><?= axca_h($o['unvan'] ?? '—') ?></b></div>
    <div class="kv"><span>Tarix</span><b><?= axca_h(substr((string)($o['tarix'] ?? ''), 0, 10)) ?></b></div>
  </section>

  <section class="card">
    <h3>Sifariş</h3>
    <div class="kv"><span>Ad</span><b><?= axca_h($prodName !== '' ? $prodName : '—') ?><?= $miqdar > 1 ? ' × ' . $miqdar : '' ?></b></div>
    <?php if ($catNames): ?><div class="kv"><span>Kateqoriya</span><b><?= axca_h(implode(', ', $catNames)) ?></b></div><?php endif; ?>
    <?php if ($specs): ?><div class="kv"><span>Ölçülər</span><b><?= axca_h(implode(' · ', $specs)) ?></b></div><?php endif; ?>
    <?php if (!empty($o['metal_rengi'])): ?><div class="kv"><span>Metal rəngi</span><b><?= axca_h($o['metal_rengi']) ?></b></div><?php endif; ?>
    <?php if (!empty($o['laminant_rengi'])): ?><div class="kv"><span>Laminant rəngi</span><b><?= axca_h($o['laminant_rengi']) ?></b></div><?php endif; ?>
    <?php if (trim((string)($o['aciqlama'] ?? '')) !== ''): ?>
      <div class="lbl">Qeydlər</div><div class="notes"><?= nl2br(axca_h($o['aciqlama'])) ?></div>
    <?php endif; ?>
  </section>

  <?php if ($imgs): ?>
  <section class="card"><h3>Şəkillər</h3>
    <div class="thumbs big">
      <?php foreach ($imgs as $im): $im = basename((string)$im); ?>
        <a href="uploads/orders/<?= axca_h(rawurlencode($im)) ?>" target="_blank" rel="noopener"><img src="uploads/orders/<?= axca_h(rawurlencode($im)) ?>" alt="" loading="lazy"></a>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>

  <?php if ($bolme): ?>
  <section class="card"><h3>Bölmələr üzrə status</h3>
    <?php foreach ($bolme as $b): ?>
      <div class="kv"><span><?= axca_h($b['ad']) ?></span><b><?= o_pill((string)$b['st'], $stMap) ?></b></div>
    <?php endforeach; ?>
  </section>
  <?php endif; ?>
</div>

<aside class="oside"><div class="card sticky">
  <h3>Ödəniş</h3>
  <div class="sumrow"><span>Məbləğ</span><b><?= axca_h(d_money($total)) ?></b></div>
  <div class="sumrow"><span>Avans</span><b><?= axca_h(d_money($adv)) ?></b></div>
  <?php foreach ($pays as $p): ?>
    <div class="sumrow"><span><?= axca_h(substr((string)$p['dt'], 0, 10)) ?><?= $p['method'] !== '' ? ' · ' . axca_h($p['method']) : '' ?><?= $p['qeyd'] !== '' ? '<br><small class="muted">' . axca_h($p['qeyd']) . '</small>' : '' ?></span><b><?= axca_h(d_money((float)$p['am'])) ?></b></div>
  <?php endforeach; ?>
  <div class="sumrow big"><span>Qalıq</span><b style="color:var(<?= $left > 0.009 ? '--bad' : '--good' ?>)"><?= $left > 0.009 ? axca_h(d_money($left)) : '✓ ödənilib' ?></b></div>

  <?php if ($payOk): ?>
  <form method="post" style="margin-top:12px">
    <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="pay">
    <div class="lbl" style="margin-top:6px">Ödəniş əlavə et</div>
    <label>Məbləğ (AZN)<input type="number" step="0.01" name="mebleg" value="<?= $left > 0 ? axca_h(number_format($left, 2, '.', '')) : '' ?>" required></label>
    <label>Tarix<input type="datetime-local" name="pay_dt" value="<?= axca_h(date('Y-m-d\TH:i')) ?>"></label>
    <label>Üsul<select name="method" style="width:100%;padding:10px;margin-top:4px;border:1px solid var(--border);border-radius:8px;background:var(--surface);color:var(--text)"><option>Nağd</option><option>Kart</option><option>Köçürmə</option></select></label>
    <label>Qeyd<input name="qeyd" maxlength="255"></label>
    <button class="btn" type="submit" style="width:100%;justify-content:center;margin-top:12px">Əlavə et</button>
  </form>
  <?php endif; ?>
</div></aside>
</div>
<?php axca_layout_end();
