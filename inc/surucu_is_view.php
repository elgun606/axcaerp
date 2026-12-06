<?php
/** catdirilma.php "Sürücü işləri" sekmesi. Dəyişənlər: $conn $kiosk $isStaff $meDrv $drivers $actor $by */
$siTypes = si_types();
$siOpen = si_open($conn); $siDone = si_done_list($conn, 15); $toz = si_toz_tasks($conn);
$fh = function (array $extra = []) use ($kiosk, $sid, $key) {
    $h = '<input type="hidden" name="csrf" value="' . axca_h(axca_csrf()) . '"><input type="hidden" name="tab" value="isler">';
    if ($kiosk) $h .= '<input type="hidden" name="s" value="' . (int)$sid . '"><input type="hidden" name="k" value="' . axca_h($key) . '">';
    foreach ($extra as $k => $v) $h .= '<input type="hidden" name="' . axca_h($k) . '" value="' . axca_h((string)$v) . '">';
    return $h;
};
?>
<?php if ($isStaff): ?>
<details class="card" style="margin-bottom:12px"<?= $siOpen || $toz ? '' : ' open' ?>>
  <summary style="cursor:pointer;font-weight:800"><i class="bi bi-plus-circle"></i> Yeni iş ver (sürücüyə)</summary>
  <form method="post" style="margin-top:10px;display:grid;gap:10px;grid-template-columns:repeat(auto-fit,minmax(230px,1fr))">
    <?= $fh(['do' => 'is_yarat']) ?>
    <label>İşin növü<select class="inp" name="tip" id="sitip"><?php foreach ($siTypes as $k => $t): ?><option value="<?= $k ?>" data-y="<?= axca_h($t[2]) ?>"><?= axca_h($t[0]) ?></option><?php endforeach; ?></select></label>
    <label>Başlıq / nə lazımdır<input class="inp" name="basliq" maxlength="200" placeholder="məs: 3 ədəd rəf (xam) · 6 mm şüşə 40×60"></label>
    <label><span id="siyer">Haradan / haraya</span><input class="inp" name="yer" maxlength="200" placeholder="yer, telefon, kimlə danışılıb"></label>
    <label>Sifariş (istəyə bağlı)<input class="inp" name="sifaris" placeholder="sifariş kodu"></label>
    <label>Son tarix<input class="inp" type="date" name="tarix"></label>
    <label>Kim aparsın<select class="inp" name="surucu"><option value="0">Hamı görsün, kim götürsə</option><?php foreach ($drivers as $d): ?><option value="<?= (int)$d['id'] ?>"><?= axca_h($d['ad']) ?></option><?php endforeach; ?></select></label>
    <label style="grid-column:1/-1">Qeyd<input class="inp" name="qeyd" maxlength="500" placeholder="ölçülər, qiymət, nə deyilib..."></label>
    <div style="grid-column:1/-1"><button class="btn big" type="submit"><i class="bi bi-send"></i> İşi ver</button></div>
  </form>
</details>
<script>(function(){var s=document.getElementById('sitip'),y=document.getElementById('siyer');if(!s)return;function u(){y.textContent=s.options[s.selectedIndex].dataset.y||'Yer';}s.onchange=u;u();})();</script>
<?php endif; ?>

<?php if ($toz): ?>
<div class="drv"><i class="bi bi-palette-fill"></i> Toz boya (sifarişlərdən)</div>
<?php foreach ($toz as $t): ?>
  <div class="road">
    <div style="display:flex;gap:10px;flex-wrap:wrap;justify-content:space-between;align-items:center">
      <div><b><?= axca_h($t['kod']) ?></b> <span class="muted"><?= axca_h($t['musteri']) ?></span><br><span><?= axca_h($t['ad']) ?></span></div>
      <div>
        <?php if ($t['status'] === 'aktiv'): ?>
          <span class="pill" style="background:#fff1d6;color:#8a5a00">Xam metal hazırdır: toz boyaya aparın</span>
        <?php else: ?>
          <span class="pill" style="background:#e0efff;color:#1757ac">Toz boyadadır<?= $t['icraci_ad'] !== '' ? ' · ' . axca_h($t['icraci_ad']) : '' ?><?= $t['baslama'] ? ' · ' . axca_h(substr((string)$t['baslama'], 5, 11)) : '' ?></span>
        <?php endif; ?>
      </div>
    </div>
    <form method="post" style="margin-top:8px"><?= $fh(['do' => $t['status'] === 'aktiv' ? 'toz_apar' : 'toz_getir', 'tid' => (int)$t['id']]) ?>
      <?php if ($t['status'] === 'aktiv'): ?><button class="btn big" type="submit"><i class="bi bi-box-arrow-up-right"></i> Götürdüm, toz boyaya aparıram</button>
      <?php else: ?><button class="btn big" type="submit" onclick="return confirm('Toz boyadan hazır gətirildi?')"><i class="bi bi-box-arrow-in-down"></i> Boyadan gətirdim</button><?php endif; ?></form>
  </div>
<?php endforeach; endif; ?>

<div class="drv"><i class="bi bi-clipboard-check"></i> Əlavə işlər</div>
<?php if (!$siOpen): ?><div class="card empty">Açıq əlavə iş yoxdur.</div><?php endif; ?>
<?php foreach ($siOpen as $i): $ty = $siTypes[$i['tip']] ?? $siTypes['diger']; $late = $i['son_tarix'] && $i['son_tarix'] < date('Y-m-d'); ?>
  <div class="road">
    <div style="display:flex;gap:10px;flex-wrap:wrap;justify-content:space-between">
      <div><i class="bi <?= $ty[1] ?>"></i> <b><?= axca_h($i['basliq']) ?></b>
        <div class="muted" style="font-size:13px"><?= axca_h($ty[0]) ?><?= $i['yer'] !== '' ? ' · ' . axca_h($i['yer']) : '' ?><?= $i['kod'] ? ' · sifariş ' . axca_h($i['kod']) : '' ?></div>
        <?php if ($i['qeyd'] !== ''): ?><div style="font-size:13px;margin-top:2px"><?= axca_h($i['qeyd']) ?></div><?php endif; ?></div>
      <div style="text-align:right">
        <?php if ($i['status'] === 'yolda'): ?><span class="pill" style="background:#e0efff;color:#1757ac">Yoldadır · <?= axca_h($i['surucu']) ?></span>
        <?php else: ?><span class="pill" style="background:#fff1d6;color:#8a5a00">Gözləyir<?= (int)$i['surucu_id'] ? ' · ' . axca_h($i['surucu']) : '' ?></span><?php endif; ?>
        <?php if ($i['son_tarix']): ?><div style="font-size:12px;<?= $late ? 'color:#b91c1c;font-weight:700' : 'color:var(--muted)' ?>">son tarix: <?= axca_h($i['son_tarix']) ?></div><?php endif; ?>
      </div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:8px">
      <?php if ($i['status'] === 'yeni'): ?>
        <form method="post"><?= $fh(['do' => 'is_gotur', 'iid' => (int)$i['id']]) ?>
          <?php if (!$kiosk): ?><select class="inp" name="surucu" style="width:auto"><?php foreach ($drivers as $d): ?><option value="<?= (int)$d['id'] ?>" <?= (int)$i['surucu_id'] === (int)$d['id'] || ((int)$i['surucu_id'] === 0 && (int)$d['id'] === (int)$meDrv) ? 'selected' : '' ?>><?= axca_h($d['ad']) ?></option><?php endforeach; ?></select><?php endif; ?>
          <button class="btn big" type="submit"><i class="bi bi-hand-index-thumb"></i> Götürdüm</button></form>
      <?php else: ?>
        <form method="post" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center"><?= $fh(['do' => 'is_bitdi', 'iid' => (int)$i['id']]) ?>
          <input class="inp" name="xerc" inputmode="decimal" placeholder="Xərc ₼ (öz cibimdən)" style="width:170px"><input class="inp" name="note" maxlength="255" placeholder="qeyd (istəyə bağlı)" style="width:200px">
          <button class="btn big" type="submit"><i class="bi bi-check2-circle"></i> Tamamlandı</button></form>
      <?php endif; ?>
      <?php if ($isStaff): ?><form method="post" onsubmit="return confirm('İş ləğv edilsin?')"><?= $fh(['do' => 'is_legv', 'iid' => (int)$i['id']]) ?><button class="btn ghost" type="submit" title="Ləğv et"><i class="bi bi-trash"></i></button></form><?php endif; ?>
    </div>
  </div>
<?php endforeach; ?>

<?php if ($siDone): ?>
<div class="drv"><i class="bi bi-check2-circle"></i> Son bitən işlər</div>
<div class="card" style="overflow-x:auto"><table class="rt" style="width:100%"><thead><tr><th>İş</th><th>Sürücü</th><th>Bitdi</th><th>Xərc</th></tr></thead><tbody>
<?php foreach ($siDone as $i): ?><tr><td data-l="İş"><?= axca_h($i['basliq']) ?><?= $i['yer'] !== '' ? ' <small class="muted">· ' . axca_h($i['yer']) . '</small>' : '' ?></td><td data-l="Sürücü"><?= axca_h($i['surucu']) ?></td><td data-l="Bitdi"><?= axca_h(substr((string)$i['bitme'], 0, 16)) ?></td><td data-l="Xərc"><?= (float)$i['xerc'] > 0 ? axca_h(d_money((float)$i['xerc'])) : '—' ?></td></tr><?php endforeach; ?></tbody></table></div>
<?php endif; ?>
