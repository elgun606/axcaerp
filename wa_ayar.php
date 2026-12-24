<?php
/** wa_ayar.php - WhatsApp Business avtomatik mesajlar: şablonlar, test, göndərmə jurnalı (yalnız admin). */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/orders_lib.php';
require_once __DIR__ . '/inc/wa_lib.php';
$isAdmin = in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true);
if (!$isAdmin) { http_response_code(403); axca_layout_start('WhatsApp mesajları', 'wa'); echo '<div class="card">Bu səhifə yalnız admin üçündür.</div>'; axca_layout_end(); exit; }
wa_ensure($conn);
$flash = null; $E = wa_events(); $V = wa_vars_list();
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $do = (string)($_POST['do'] ?? '');
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $flash = [false, 'Sessiya yenilənib.'];
    elseif ($do === 'save') {
        foreach ($E as $k => $e) {
            $sb = preg_replace('/[^a-z0-9_]/', '', strtolower((string)($_POST['sablon'][$k] ?? '')));
            $dl = preg_replace('/[^A-Za-z_]/', '', (string)($_POST['dil'][$k] ?? 'az')) ?: 'az';
            $pr = implode(',', array_values(array_filter(array_map('trim', explode(',', (string)($_POST['par'][$k] ?? ''))), fn($x) => isset($V[$x]))));
            $ak = !empty($_POST['aktiv'][$k]) && $sb !== '' ? 1 : 0;
            $st = $conn->prepare('INSERT INTO wa_sablon (hadise, sablon, dil, parametrler, aktiv, updated_at) VALUES (?,?,?,?,?,NOW()) ON DUPLICATE KEY UPDATE sablon=VALUES(sablon), dil=VALUES(dil), parametrler=VALUES(parametrler), aktiv=VALUES(aktiv), updated_at=NOW()');
            $st->bind_param('ssssi', $k, $sb, $dl, $pr, $ak); $st->execute(); $st->close();
        }
        $flash = [true, 'Saxlandı. Yalnız "aktiv" və şablon adı yazılmış hadisələr avtomatik göndərilir.'];
    } elseif ($do === 'test') {
        $ph = mq_phone((string)($_POST['telefon'] ?? '')); $ev = (string)($_POST['hadise'] ?? '');
        $t = wa_templates($conn)[$ev] ?? null;
        if (!$t || $t['sablon'] === '' || strlen($ph) < 11) $flash = [false, 'Hadisə üçün şablon adı və düzgün telefon yazın.'];
        else {
            $sample = ['musteri' => 'Test', 'kod' => '0000-00', 'link' => 'https://axcaerp.com', 'mehsul' => 'Test məhsul', 'mebleg' => '100,00 ₼', 'avans' => '0,00 ₼', 'qaliq' => '100,00 ₼', 'tarix' => date('d.m.Y'), 'hazir_tarix' => date('d.m.Y')];
            $params = []; foreach (array_filter(array_map('trim', explode(',', (string)$t['parametrler']))) as $x) $params[] = $sample[$x] ?? '';
            if ($ev === 'giris') $params = ['123456'];
            [$ok, $r] = wa_api_send($ph, (string)$t['sablon'], (string)$t['dil'], $params, $ev === 'giris' ? '123456' : '');
            $flash = [$ok, $ok ? 'Test mesajı göndərildi (id: ' . $r . ').' : $r];
        }
    } elseif ($do === 'retry') {
        [$ok, $r] = wa_deliver($conn, (int)($_POST['id'] ?? 0)); $flash = [$ok, $ok ? 'Göndərildi.' : $r];
    }
}
$T = wa_templates($conn); $cfg = wa_cfg();
$https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
$hook = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'axcaerp.com') . '/wa_webhook.php';
$log = d_rows($conn, 'SELECT m.*, s.sifaris_id AS kod FROM wa_mesaj m LEFT JOIN sifarisler s ON s.id=m.sifaris_id ORDER BY m.id DESC LIMIT 100');
$stTxt = ['novbede' => ['Növbədə', '#eceff3', '#5b6573'], 'gonderildi' => ['Göndərildi', '#e0efff', '#1757ac'], 'catdi' => ['Çatdı', '#dff5e7', '#116b35'], 'oxundu' => ['Oxundu ✓✓', '#dff5e7', '#116b35'], 'xeta' => ['Xəta', '#fdecea', '#7f1d1d']];
axca_layout_start('WhatsApp mesajları', 'wa');
?>
<h1 style="margin:0 0 6px">WhatsApp mesajları (avtomatik)</h1>
<div class="muted" style="font-size:14px;margin-bottom:12px">Sistem müştərilərə WhatsApp Business (Meta Cloud API) ilə özü mesaj göndərir. Heç bir hadisə üçün şablon aktiv deyilsə, heç nə göndərilmir.</div>
<?php if ($flash): ?><div class="card" style="margin-bottom:12px"><b class="<?= $flash[0] ? 'msg-ok' : 'msg-err' ?>"><?= axca_h($flash[1]) ?></b></div><?php endif; ?>

<section class="card" style="margin-bottom:12px">
  <h3 style="margin-top:0">1. Qoşulma vəziyyəti</h3>
  <div class="kv"><span>WA_TOKEN</span><b><?= $cfg['token'] !== '' ? '✔ təyin olunub' : '✖ yoxdur' ?></b></div>
  <div class="kv"><span>WA_PHONE_ID</span><b><?= $cfg['phone_id'] !== '' ? '✔ təyin olunub' : '✖ yoxdur' ?></b></div>
  <div class="kv"><span>WA_VERIFY_TOKEN (webhook)</span><b><?= $cfg['verify'] !== '' ? '✔ təyin olunub' : '✖ yoxdur' ?></b></div>
  <div class="muted" style="font-size:13px;margin-top:8px">Açarlar serverdəki <code>config.local.php</code> faylına yazılır (kodda və GitHub-da saxlanmır):<br>
  <code>'WA_TOKEN' =&gt; '...', 'WA_PHONE_ID' =&gt; '...', 'WA_VERIFY_TOKEN' =&gt; 'özünüz uydurduğunuz söz',</code> istəyə bağlı: <code>'WA_APP_SECRET' =&gt; '...'</code><br>
  Meta-da Webhook URL: <code><?= axca_h($hook) ?></code> (Verify token: yuxarıdakı WA_VERIFY_TOKEN, abunə sahəsi: <b>messages</b>). Webhook mesajın "çatdı / oxundu" statusunu yeniləyir.</div>
</section>

<form method="post" class="card" style="margin-bottom:12px">
  <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="save">
  <h3 style="margin-top:0">2. Hadisələr və şablonlar</h3>
  <div class="muted" style="font-size:13px;margin-bottom:10px">Hər hadisə üçün əvvəlcə Meta Business Manager-də şablonu yaradıb təsdiqləyin (kateqoriya: <b>Utility</b>, dil: Azerbaijani). Şablon adını aşağıya yazın. Parametrlər şablondakı {{1}}, {{2}}, {{3}} sırası ilə verilir. Mümkün parametrlər: <?php foreach ($V as $k => $d): ?><code title="<?= axca_h($d) ?>"><?= axca_h($k) ?></code> <?php endforeach; ?></div>
  <div class="scroll"><table class="rt" style="width:100%"><thead><tr><th>Aktiv</th><th>Hadisə</th><th>Şablon adı (Meta)</th><th>Dil</th><th>Parametrlər (sırası ilə)</th></tr></thead><tbody>
  <?php foreach ($E as $k => $e): $t = $T[$k]; ?>
    <tr><td><input type="checkbox" name="aktiv[<?= $k ?>]" value="1" <?= (int)$t['aktiv'] ? 'checked' : '' ?>></td>
      <td><b><?= axca_h($e[0]) ?></b><br><small class="muted"><?= axca_h($e[1]) ?></small>
        <details><summary class="muted" style="font-size:12px;cursor:pointer">Meta üçün nümunə mətn</summary><div style="white-space:pre-wrap;font-size:13px;background:#f1f5f9;padding:8px;border-radius:8px;margin-top:4px"><?= axca_h($e[3]) ?></div></details></td>
      <td><input class="inp" name="sablon[<?= $k ?>]" value="<?= axca_h($t['sablon']) ?>" placeholder="məs. sifaris_qebul"></td>
      <td><input class="inp" style="width:70px" name="dil[<?= $k ?>]" value="<?= axca_h($t['dil']) ?>"></td>
      <td><input class="inp" name="par[<?= $k ?>]" value="<?= axca_h($t['parametrler']) ?>"></td></tr>
  <?php endforeach; ?></tbody></table></div>
  <button class="btn" type="submit" style="margin-top:10px"><i class="bi bi-check2"></i> Yadda saxla</button>
</form>

<form method="post" class="card" style="margin-bottom:12px;display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end">
  <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="test">
  <div><div class="muted" style="font-size:12px">3. Test: hadisə</div><select class="inp" name="hadise"><?php foreach ($E as $k => $e): ?><option value="<?= $k ?>"><?= axca_h($e[0]) ?></option><?php endforeach; ?></select></div>
  <div><div class="muted" style="font-size:12px">Telefon (öz nömrəniz)</div><input class="inp" name="telefon" placeholder="050 123 45 67"></div>
  <button class="btn ghost" type="submit"><i class="bi bi-send"></i> Test mesajı göndər</button>
</form>

<section class="card"><h3 style="margin-top:0">4. Göndərmə jurnalı (son 100)</h3>
<?php if (!$log): ?><div class="muted">Hələ mesaj göndərilməyib.</div><?php else: ?>
<div class="scroll"><table class="rt" style="width:100%"><thead><tr><th>Vaxt</th><th>Sifariş</th><th>Hadisə</th><th>Telefon</th><th>Status</th><th></th></tr></thead><tbody>
<?php foreach ($log as $m): $S = $stTxt[$m['status']] ?? [$m['status'], '#eee', '#333']; ?>
<tr><td data-l="Vaxt"><?= axca_h(substr((string)$m['created_at'], 0, 16)) ?></td>
<td data-l="Sifariş"><?php if ((int)$m['sifaris_id'] > 0): ?><a href="sifaris_bax.php?id=<?= (int)$m['sifaris_id'] ?>"><b><?= axca_h($m['kod'] ?? $m['sifaris_id']) ?></b></a><?php else: ?>—<?php endif; ?></td>
<td data-l="Hadisə"><?= axca_h($E[$m['hadise']][0] ?? $m['hadise']) ?></td><td data-l="Telefon"><?= axca_h($m['telefon']) ?></td>
<td data-l="Status"><span class="pill" style="background:<?= $S[1] ?>;color:<?= $S[2] ?>"><?= axca_h($S[0]) ?></span><?= $m['xeta'] ? '<br><small style="color:#c0392b">' . axca_h($m['xeta']) . '</small>' : '' ?></td>
<td><?php if ($m['status'] === 'xeta'): ?><form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="retry"><input type="hidden" name="id" value="<?= (int)$m['id'] ?>"><button class="btn ghost sm" type="submit">Yenidən göndər</button></form><?php endif; ?></td></tr>
<?php endforeach; ?></tbody></table></div><?php endif; ?></section>
<?php axca_layout_end();
