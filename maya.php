<?php
/** maya.php - sifarişlərin maya dəyəri: maaş + sabit xərclər + material/faktiki xərclər gündəlik hesablanıb təhvil verilmiş sifarişlərə bölünür (yalnız admin). */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/maya_lib.php';
if (!in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true)) { http_response_code(403); axca_layout_start('Maya dəyəri', 'maya'); echo '<div class="card">Bu səhifə yalnız admin üçündür.</div>'; axca_layout_end(); exit; }
ma_ensure($conn); $flash = null;
$ym = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['ay'] ?? '')) ? (string)$_GET['ay'] : date('Y-m');
$asof = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['t'] ?? '')) ? (string)$_GET['t'] : date('Y-m-d');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $do = (string)($_POST['do'] ?? '');
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $flash = [false, 'Sessiya yenilənib.'];
    elseif ($do === 'sabit_add') {
        $ad = mb_substr(trim((string)($_POST['ad'] ?? '')), 0, 120); $m = (float)str_replace(',', '.', (string)($_POST['ayliq'] ?? 0));
        if ($ad === '' || $m <= 0) $flash = [false, 'Ad və məbləğ yazın.']; else { $st = $conn->prepare('INSERT INTO maya_sabit (ad, ayliq) VALUES (?,?)'); $st->bind_param('sd', $ad, $m); $st->execute(); $st->close(); $flash = [true, 'Əlavə olundu.']; }
    } elseif ($do === 'sabit_del') { $conn->query('DELETE FROM maya_sabit WHERE id=' . (int)($_POST['id'] ?? 0)); $flash = [true, 'Silindi.']; }
    elseif ($do === 'bas') { $b = (string)($_POST['bas'] ?? ''); ma_set($conn, 'baslangic', preg_match('/^\d{4}-\d{2}-\d{2}$/', $b) ? $b : ''); $flash = [true, 'Başlanğıc tarixi saxlandı.']; }
    elseif ($do === 'ayar') {
        ma_set($conn, 'esas', ($_POST['esas'] ?? 'deyer') === 'say' ? 'say' : 'deyer');
        $all = (array)($_POST['tip_all'] ?? []); $inc = (array)($_POST['tip_inc'] ?? []);
        ma_set($conn, 'xaric', implode('|', array_map(fn($t) => str_replace('|', '/', (string)$t), array_values(array_diff($all, $inc)))));
        $flash = [true, 'Ayarlar saxlandı.'];
    }
}
$A = ma_alloc($conn, $ym, $asof); $sp = $A['sp']; $rows = $A['rows']; $sumX = array_sum(array_column($rows, 'xerc'));
$qs = fn(array $a) => 'maya.php?' . http_build_query(array_merge(['ay' => $ym, 't' => $asof], $a));
axca_layout_start('Maya dəyəri', 'maya');
?>
<h1 style="margin:0 0 6px">Sifarişlərin maya dəyəri</h1>
<div class="muted" style="font-size:14px;margin-bottom:12px"><b>Xərclər</b> (material, icarə, kommunal və s.) <b>ödənildikdə</b>, xərc bölməsinə daxil etdikcə avtomatik düşür. <b>İşçi maaşları</b> isə maaş cədvəlinə görə <b>hər gün hesablanır</b> və ödənilməsə də mayaya yazılır. Seçilən tarixə qədər olan cəmi xərc <b>avans və ya ödəniş alınmış</b> sifarişlərin (təhvil verilənlər və istehsalda olanlar; tam ödənilənlər də daxildir) üzərinə bölünür. Avans/ödəniş almadığınız sifarişlərə xərc yazılmır. Hər gün yeni xərc və yeni təhvil olduqca paylar dəyişir.</div>
<?php if ($flash): ?><div class="card" style="margin-bottom:12px"><b class="<?= $flash[0] ? 'msg-ok' : 'msg-err' ?>"><?= axca_h($flash[1]) ?></b></div><?php endif; ?>
<form method="get" class="card" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end"><label>Ay<br><input class="inp" type="month" name="ay" value="<?= axca_h($ym) ?>"></label><label>Tarixə qədər<br><input class="inp" type="date" name="t" value="<?= axca_h($sp['asof']) ?>"></label><button class="btn" type="submit">Hesabla</button>
<span class="muted" style="font-size:13px">Ayın <?= (int)$sp['gun'] ?>/<?= (int)$sp['dim'] ?> günü hesablanıb.</span></form>

<form method="post" class="card" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end;margin-top:12px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="bas"><label>Sistemin başlanğıc tarixi<br><input class="inp" type="date" name="bas" value="<?= axca_h(ma_get($conn, 'baslangic', '')) ?>"></label><button class="btn">Saxla</button><span class="muted" style="font-size:13px">Bu tarixdən əvvəlki maaş, sabit və faktiki xərclər maya dəyərinə daxil edilmir. Boş = ayın əvvəlindən.</span></form>

<div class="kpis" style="margin-top:12px">
  <div class="card kpi"><div class="l">Paylanan xərc</div><div class="v"><?= axca_h(d_money($A['pool'])) ?></div></div>
  <div class="card kpi"><div class="l">Bölüşdürülən sifariş</div><div class="v"><?= count($rows) ?></div><small class="muted"><?= count(array_filter($rows, fn($r) => $r['tip'] === 'teslim')) ?> təhvil · <?= count(array_filter($rows, fn($r) => $r['tip'] === 'avans')) ?> istehsalda</small></div>
  <div class="card kpi"><div class="l">Gəlir əsası</div><small class="muted">təhvil: 100% · istehsalda: alınan avans</small><div class="v"><?= axca_h(d_money($A['satis'])) ?></div></div>
  <div class="card kpi"><div class="l">Xərcdən sonra qalan</div><div class="v" style="color:var(<?= $A['satis'] - $sumX >= 0 ? '--good' : '--bad' ?>)"><?= $rows ? axca_h(d_money($A['satis'] - $sumX)) : '—' ?></div></div>
</div>
<?php if (!$rows && $A['pool'] > 0): ?><div class="card" style="margin-top:12px;border-left:4px solid #d97706"><b>Bölüşdürüləcək sifariş yoxdur (təhvil verilən və ya avanslı)</b> — <?= axca_h(d_money($A['pool'])) ?> xərc hələ heç bir sifarişə bölünməyib.</div><?php endif; ?>

<form method="post" class="card" style="margin-top:12px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="ayar">
<h3 style="margin-top:0">Xərc hovuzları (<?= axca_h($sp['s']) ?> — <?= axca_h($sp['asof']) ?>)</h3>
<table class="rt" style="width:100%"><thead><tr><th>Xərc</th><th class="n">Hesablanan</th><th>Bölüşdürülsün</th></tr></thead><tbody>
<?php foreach ($A['pools'] as $p): ?><tr><td><?= axca_h($p['ad']) ?> <small class="muted"><?= ['maas' => 'maaş', 'sabit' => 'sabit', 'faktiki' => 'faktiki'][$p['qrup']] ?></small>
<?php if ($p['qrup'] === 'sabit'): ?><button class="btn ghost" style="padding:0 8px;font-size:12px" formaction="<?= axca_h($qs([])) ?>" name="sil" value="1" onclick="var f=this.form;f.do.value='sabit_del';var i=document.createElement('input');i.type='hidden';i.name='id';i.value='<?= (int)$p['id'] ?>';f.appendChild(i)">sil</button><?php endif; ?></td>
<td class="n"><?= axca_h(d_money((float)$p['mebleg'])) ?></td>
<td><?php if ($p['qrup'] === 'faktiki'): ?><input type="hidden" name="tip_all[]" value="<?= axca_h($p['ad']) ?>"><input type="checkbox" name="tip_inc[]" value="<?= axca_h($p['ad']) ?>" <?= empty($p['xaric']) ? 'checked' : '' ?>><?php else: ?>✓<?php endif; ?></td></tr><?php endforeach; ?>
<?php if (!$A['pools']): ?><tr><td colspan="3" class="muted">Xərc tapılmadı. Aşağıdan sabit xərc əlavə edin.</td></tr><?php endif; ?></tbody>
<tfoot><tr><th>Cəmi paylanan</th><th class="n"><?= axca_h(d_money($A['pool'])) ?></th><th></th></tr></tfoot></table>
<div class="muted" style="font-size:13px;margin:8px 0">Faktiki xərcdə artıq "sabit"də saydığınız tipi (məs. icarəni iki dəfə) işarəni götürməklə çıxarın.</div>
<label>Bölüşdürmə əsası: <select class="inp" name="esas"><option value="deyer" <?= $A['esas'] === 'deyer' ? 'selected' : '' ?>>Gəlir əsasına mütənasib (təhvil: tam dəyər, istehsalda: avans)</option><option value="say" <?= $A['esas'] === 'say' ? 'selected' : '' ?>>Hər sifarişə bərabər</option></select></label>
<button class="btn" type="submit" style="margin-left:8px">Saxla</button></form>

<details class="card" style="margin-top:12px"><summary style="cursor:pointer">Əlavə sabit aylıq xərc (istəyə bağlı, gündəlik bölünür)</summary><form method="post" style="margin-top:10px;display:flex;gap:8px;flex-wrap:wrap;align-items:end"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="sabit_add">
<label>Sabit aylıq xərc<br><input class="inp" name="ad" placeholder="İcarə"></label><label>Aylıq məbləğ ₼<br><input class="inp" name="ayliq" placeholder="3000" style="width:110px"></label><button class="btn" type="submit">+ Əlavə et</button>
<span class="muted" style="font-size:13px">Məs. icarə 3000 ₼ → ayın 10-da 10/<?= (int)$sp['dim'] ?> hissəsi hesablanır. Xərc bölməsinə yazdığınız xərci burada təkrar yazmayın.</span></form></details>

<section class="card" style="margin-top:12px;padding:0"><h3 style="margin:14px">Sifariş üzrə maya (<?= count($rows) ?>)</h3><div class="scroll"><table class="rt"><thead><tr><th>Sifariş</th><th>Müştəri</th><th>Vəziyyət</th><th class="n">Sifariş dəyəri</th><th class="n">Alınan ödəniş</th><th class="n">Gəlir əsası</th><th class="n">Pay</th><th class="n">Xərc payı</th><th class="n">Qalan</th><th class="n">Marja</th></tr></thead><tbody>
<?php foreach ($rows as $r): ?><tr class="clickable" onclick="location.href='sifaris_bax.php?id=<?= (int)$r['id'] ?>'"><td data-l="Sifariş"><a href="sifaris_bax.php?id=<?= (int)$r['id'] ?>"><b><?= axca_h($r['kod']) ?></b></a></td><td data-l="Müştəri"><?= axca_h($r['musteri'] ?: '—') ?></td><td data-l="Vəziyyət"><?= $r['tip'] === 'teslim' ? 'Təhvil ' . axca_h($r['tarix']) : '<span class="pill" style="background:#d97706;color:#fff">İstehsalda (avanslı)</span>' ?><?php if ($r['tot'] - $r['paid'] > 0.009): ?><br><small style="color:#c0392b">borc <?= axca_h(d_money($r['tot'] - $r['paid'])) ?></small><?php endif; ?></td>
<td class="n" data-l="Sifariş dəyəri"><span class="muted"><?= axca_h(d_money($r['tot'])) ?></span></td><td class="n" data-l="Alınan ödəniş"><?= axca_h(d_money($r['paid'])) ?></td><td class="n" data-l="Gəlir əsası"><b><?= axca_h(d_money($r['gelir'])) ?></b></td><td class="n" data-l="Pay"><?= number_format($r['pay'] * 100, 1) ?>%</td><td class="n" data-l="Xərc payı"><?= axca_h(d_money($r['xerc'])) ?></td>
<td class="n" data-l="Qalan"><b style="color:var(<?= $r['menfeet'] >= 0 ? '--good' : '--bad' ?>)"><?= axca_h(d_money($r['menfeet'])) ?></b></td><td class="n" data-l="Marja"><?= $r['gelir'] > 0 ? $r['marja'] . '%' : '—' ?></td></tr><?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="10" class="muted" style="padding:16px">Bölüşdürüləcək sifariş yoxdur.</td></tr><?php endif; ?></tbody>
<?php if ($rows): ?><tfoot><tr><th colspan="3">Cəmi</th><th class="n"><?= axca_h(d_money(array_sum(array_column($rows, 'tot')))) ?></th><th class="n"><?= axca_h(d_money(array_sum(array_column($rows, 'paid')))) ?></th><th class="n"><?= axca_h(d_money($A['satis'])) ?></th><th class="n">100%</th><th class="n"><?= axca_h(d_money($sumX)) ?></th><th class="n"><?= axca_h(d_money($A['satis'] - $sumX)) ?></th><th class="n"><?= $A['satis'] > 0 ? round(($A['satis'] - $sumX) / $A['satis'] * 100, 1) . '%' : '—' ?></th></tr></tfoot><?php endif; ?></table></div></section>
<div class="muted" style="font-size:13px;margin-top:8px">"Gəlir əsası": təhvil verilmiş sifariş üçün tam dəyərinin 100%-i, istehsaldakı sifariş üçün yalnız artıq alınmış avans/ödəniş. "Qalan" gəlir əsasından xərc payının çıxılmasıdır, marja isə gəlir əsasına nisbətdir (təxmini). İstehsalda olan sifarişlərin payı hələ son deyil: təhvil verildikcə dəyişəcək. Avans/ödəniş məbləği hazırkı vəziyyətə görədir. Material hələlik sifarişə birbaşa bağlı deyil, ümumi xərc hovuzunda bölünür.</div>
<?php axca_layout_end();
