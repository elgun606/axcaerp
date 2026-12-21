<?php
/**
 * sayt_kateqoriya.php - axca.az: ana səhifədə hansı kateqoriyaların görünəcəyi + məhsul səhifələrinə baxış statistikası.
 *   Giriş — eyni brauzer 3 saat ərzində neçə dəfə açsa da 1; Baxış — hər açılış/yeniləmə.
 * Sayt ilə əlaqə: SITE_URL/api/baxis.php (açar SKAF_API_KEY = saytdakı ERP_KEY); sayt gizlədilənləri skaf_api.php?a=webcats ilə alır.
 */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/sayt_render_lib.php';
require_once __DIR__ . '/inc/sayt_ayar_lib.php';

function sk_baxis(): array {
    $ch = curl_init(sr_site() . '/api/baxis.php');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_HTTPHEADER => ['X-Skaf-Key: ' . ar_cfg('SKAF_API_KEY'), 'Accept: application/json']]);
    $r = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $j = json_decode((string)$r, true);
    return is_array($j) ? $j : ['ok' => false, 'msg' => 'Sayt cavab vermədi (HTTP ' . $code . ')'];
}

// kateqoriyalar: saytın kataloqundan (sıra saytdakı kimi)
$cats = [];
foreach (sr_catalog() as $m) { $g = (string)($m['g'] ?? ''); if ($g === '') continue; $cats[$g] ??= ['n' => (string)($m['gn'] ?? $g), 'say' => 0, 'giris' => 0, 'baxis' => 0]; $cats[$g]['say']++; }

$flash = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $flash = [false, 'Sessiya yenilənib, yenidən cəhd edin.'];
    elseif (!$cats) $flash = [false, 'Saytın kateqoriyaları alınmadı — yadda saxlanmadı.'];
    else {
        $show = array_flip(array_map('strval', (array)($_POST['goster'] ?? [])));
        $hid = array_values(array_filter(array_keys($cats), fn($g) => !isset($show[$g])));
        $flash = sa_set($conn, 'gizli_kat', $hid) ? [true, 'Yadda saxlanıldı. Sayt 1 dəqiqə ərzində yenilənəcək.'] : [false, 'Yadda saxlamaq olmadı.'];
    }
}
$hidden = array_flip(sa_hidden_cats($conn));

$st = sk_baxis(); $list = !empty($st['ok']) ? (array)$st['list'] : null;
$tg = 0; $tb = 0; $ta = 0; $tk = 0; $ts = 0;
foreach ((array)$list as $x) { $ta += (int)($x['ar'] ?? 0); $tk += (int)($x['ar_kam'] ?? 0); $ts += (int)($x['ar_seb'] ?? 0); }
$arL = array_values(array_filter((array)$list, fn($x) => (int)($x['ar'] ?? 0) > 0));
usort($arL, fn($a, $b) => [(int)$b['ar_seb'], (int)$b['ar_kam'], (int)$b['ar']] <=> [(int)$a['ar_seb'], (int)$a['ar_kam'], (int)$a['ar']]);
foreach ((array)$list as $x) { $tg += (int)$x['giris']; $tb += (int)$x['baxis']; if (isset($cats[$x['g']])) { $cats[$x['g']]['giris'] += (int)$x['giris']; $cats[$x['g']]['baxis'] += (int)$x['baxis']; } }
$csrf = axca_csrf();
$ago = function (int $t): string { if (!$t) return '—'; $d = time() - $t;
    return $d < 60 ? 'indicə' : ($d < 3600 ? intdiv($d, 60) . ' dəq əvvəl' : ($d < 86400 ? intdiv($d, 3600) . ' saat əvvəl' : date('d.m.Y H:i', $t))); };

axca_layout_start('Sayt: kateqoriyalar və baxışlar', 'saytkat');
?>
<style>
.sk-sum{display:flex;gap:12px;flex-wrap:wrap;margin:0 0 14px}
.sk-sum div{background:var(--surface);border:1px solid var(--border);border-radius:12px;padding:10px 16px;min-width:150px}
.sk-sum b{display:block;font-size:24px}.sk-sum span{font-size:13px;opacity:.7}
.sk-cats td:first-child{width:44px;text-align:center}
.sk-cats tr.off td{opacity:.5}
.sk-cats input{width:20px;height:20px;cursor:pointer}
.num{text-align:right;white-space:nowrap}
.sk-top td:first-child{width:36px;opacity:.6}
</style>
<h1 style="margin:0">Sayt: kateqoriyalar və baxışlar</h1>
<div class="muted" style="margin:6px 0 12px;font-size:14px">axca.az ana səhifəsində hansı kateqoriyaların görünəcəyini seçin (gizlədilən kateqoriyanın öz səhifəsi linklə açılır). Aşağıda məhsul səhifələrinə neçə dəfə girildiyi göstərilir: <b>Giriş</b> — bir nəfər 3 saat ərzində neçə dəfə açsa da 1 sayılır, 3 saatdan sonra yenə açsa +1; <b>Baxış</b> — hər açılış və yeniləmə ayrıca sayılır. Kateqoriya səhifəsində ən çox girilən modellər öndə göstərilir.</div>
<a class="btn" href="sayt_stat.php" style="margin:0 0 12px"><i class="bi bi-graph-up-arrow"></i> Ziyarətçi statistikası: gəlişlər, mənbələr, cihazlar, istilik xəritəsi</a>
<?php if ($flash): ?><div class="card" style="margin-bottom:12px"><b class="<?= $flash[0] ? 'msg-ok' : 'msg-err' ?>"><?= axca_h($flash[1]) ?></b></div><?php endif; ?>

<?php if ($list !== null): ?>
<div class="sk-sum"><div><b><?= number_format($tg, 0, '', ' ') ?></b><span>Ümumi giriş</span></div><div><b><?= number_format($tb, 0, '', ' ') ?></b><span>Ümumi baxış (yeniləmələr daxil)</span></div><div><b><?= count($list) ?></b><span>Baxılan model</span></div>
  <div><b><?= number_format($ta, 0, '', ' ') ?></b><span>AR pəncərəsi açılıb</span></div><div><b><?= number_format($tk, 0, '', ' ') ?></b><span>AR kamerası açılıb</span></div><div><b><?= number_format($ts, 0, '', ' ') ?></b><span>AR-dan sonra səbətə</span></div></div>
<?php endif; ?>

<section class="card" style="margin-bottom:14px">
  <h3>Ana səhifədə görünən kateqoriyalar</h3>
  <?php if (!$cats): ?><div class="msg-err">Saytın kateqoriyaları alınmadı (<?= axca_h(sr_site()) ?>/api/katalog.php).</div>
  <?php else: ?>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= axca_h($csrf) ?>">
    <div class="scroll"><table class="rt sk-cats" style="width:100%"><thead><tr><th>Göstər</th><th>Kateqoriya</th><th class="num">Model</th><th class="num">Giriş</th><th class="num">Baxış</th></tr></thead><tbody>
    <?php foreach ($cats as $g => $c): $on = !isset($hidden[$g]); ?>
      <tr class="<?= $on ? '' : 'off' ?>"><td><input type="checkbox" name="goster[]" value="<?= axca_h($g) ?>"<?= $on ? ' checked' : '' ?> onchange="this.closest('tr').classList.toggle('off',!this.checked)" aria-label="<?= axca_h($c['n']) ?> göstər"></td>
        <td><?= axca_h($c['n']) ?></td><td class="num"><?= (int)$c['say'] ?></td><td class="num"><?= $list !== null ? (int)$c['giris'] : '—' ?></td><td class="num"><?= $list !== null ? (int)$c['baxis'] : '—' ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <div style="margin-top:10px;display:flex;gap:8px;flex-wrap:wrap"><button class="btn" type="submit"><i class="bi bi-check2"></i> Yadda saxla</button>
      <button class="btn ghost" type="button" onclick="this.form.querySelectorAll('[name=\'goster[]\']').forEach(x=>{x.checked=true;x.closest('tr').classList.remove('off')})">Hamısını göstər</button></div>
  </form>
  <?php endif; ?>
</section>

<?php if ($list !== null): ?>
<section class="card" style="margin-bottom:14px">
  <h3>AR — «Otağınızda baxın»</h3>
  <div class="muted" style="font-size:13.5px;margin:-4px 0 10px">Pəncərə — müştəri dizayn səhifəsində «AR» düyməsinə basıb; Kamera — telefonda şkafı otağında açıb; Səbətə — AR-a baxandan sonra 1 gün ərzində həmin məhsulu səbətə atıb.</div>
  <?php if (!$arL): ?><div class="empty"><i class="bi bi-phone"></i> Hələ AR ilə baxan olmayıb.</div>
  <?php else: ?>
  <div class="scroll"><table class="rt sk-top" style="width:100%"><thead><tr><th>#</th><th>Məhsul</th><th>Kateqoriya</th><th class="num">Pəncərə</th><th class="num">Kamera</th><th class="num">Səbətə</th><th class="num">Səbətə %</th><th>Son AR</th></tr></thead><tbody>
  <?php foreach ($arL as $i => $x): $a = (int)$x['ar']; ?>
    <tr><td><?= $i + 1 ?></td><td><a href="<?= axca_h(sr_site() . '/dizayn/' . rawurlencode((string)$x['k'])) ?>" target="_blank" rel="noopener"><?= axca_h($x['n']) ?></a></td><td><?= axca_h($x['gn']) ?></td>
      <td class="num"><?= $a ?></td><td class="num"><b><?= (int)$x['ar_kam'] ?></b></td><td class="num"><b><?= (int)$x['ar_seb'] ?></b></td><td class="num"><?= $a ? round(100 * (int)$x['ar_seb'] / $a) . '%' : '—' ?></td><td><?= axca_h($ago((int)$x['ar_son'])) ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
</section>
<?php endif; ?>

<section class="card">
  <h3>Ən çox baxılan məhsullar</h3>
  <?php if ($list === null): ?><div class="msg-err"><b>Sayta qoşulmaq olmadı:</b> <?= axca_h((string)($st['msg'] ?? '')) ?></div>
  <?php elseif (!$list): ?><div class="empty"><i class="bi bi-hourglass"></i> Hələ baxış yoxdur — sayğac indi işə düşüb, məhsul səhifələri açıldıqca burada görünəcək.</div>
  <?php else: ?>
  <div class="scroll"><table class="rt sk-top" style="width:100%"><thead><tr><th>#</th><th>Məhsul</th><th>Kateqoriya</th><th class="num">Giriş</th><th class="num">Baxış</th><th>Son baxış</th></tr></thead><tbody>
  <?php foreach ($list as $i => $x): ?>
    <tr><td><?= $i + 1 ?></td><td><a href="<?= axca_h(sr_site() . '/dizayn/' . rawurlencode((string)$x['k'])) ?>" target="_blank" rel="noopener"><?= axca_h($x['n']) ?></a></td><td><?= axca_h($x['gn']) ?></td>
      <td class="num"><b><?= (int)$x['giris'] ?></b></td><td class="num"><?= (int)$x['baxis'] ?></td><td><?= axca_h($ago((int)$x['son'])) ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
</section>
<?php axca_layout_end();
