<?php
declare(strict_types=1);
/**
 * sayt_endirim.php — axca.az endirimləri: bütün sayta, kateqoriyaya və ya ayrıca məhsula faizlə, tarix aralığı və etiketlə.
 * Saytda: kartda «−15%» nişanı və etiket, köhnə qiymətin üstündən xətt, dizayn səhifəsində və səbətdə də.
 * Sayt endirimləri tətbiqin ayarları ilə alır (skaf_api.php?a=webcfg → settings.web.endirim), 1–2 dəqiqəyə yenilənir.
 */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/sayt_render_lib.php';
require_once __DIR__ . '/inc/sayt_ayar_lib.php';
require_once __DIR__ . '/inc/endirim_lib.php';

$cats = []; $prods = [];
foreach (sr_catalog() as $m) { $g = (string)($m['g'] ?? ''); if ($g !== '') $cats[$g] ??= (string)($m['gn'] ?? $g); $prods[(string)$m['k']] = ['n' => (string)$m['n'], 'g' => $g]; }
$L = en_all($conn); $flash = null; $today = date('Y-m-d');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $do = (string)($_POST['do'] ?? '');
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $flash = [false, 'Sessiya yenilənib, yenidən cəhd edin.'];
    elseif ($do === 'add' || $do === 'edit') {
        $sc = in_array($_POST['sc'] ?? '', ['all', 'g', 'k'], true) ? (string)$_POST['sc'] : 'all';
        $v = $sc === 'g' ? (string)($_POST['vg'] ?? '') : ($sc === 'k' ? (string)($_POST['vk'] ?? '') : '');
        $pct = round(max(1, min(90, (float)str_replace(',', '.', (string)($_POST['pct'] ?? 0)))), 1);
        $d = fn(string $k) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST[$k] ?? '')) ? (string)$_POST[$k] : '';
        $r = ['id' => $do === 'edit' ? (string)($_POST['id'] ?? '') : substr(md5(uniqid('', true)), 0, 10), 'sc' => $sc, 'v' => mb_substr($v, 0, 64), 'pct' => $pct,
              'ad' => mb_substr(trim((string)($_POST['ad'] ?? '')), 0, 40), 'bas' => $d('bas'), 'son' => $d('son'), 'on' => !empty($_POST['on']) || $do === 'add'];
        if ($sc !== 'all' && ($v === '' || ($sc === 'g' && !isset($cats[$v])) || ($sc === 'k' && !isset($prods[$v])))) $flash = [false, 'Kateqoriya və ya məhsul seçin.'];
        elseif ($r['bas'] !== '' && $r['son'] !== '' && $r['son'] < $r['bas']) $flash = [false, 'Bitmə tarixi başlamadan əvvəldir.'];
        else { $found = false; foreach ($L as $i => $x) if ($x['id'] === $r['id']) { $L[$i] = $r; $found = true; } if (!$found) $L[] = $r;
            en_save($conn, $L); $flash = [true, 'Endirim saxlandı — saytda 1–2 dəqiqəyə görünəcək.']; }
    } elseif ($do === 'del') { $id = (string)($_POST['id'] ?? ''); $L = array_values(array_filter($L, fn($x) => $x['id'] !== $id)); en_save($conn, $L); $flash = [true, 'Silindi.']; }
    elseif ($do === 'tog') { $id = (string)($_POST['id'] ?? ''); foreach ($L as $i => $x) if ($x['id'] === $id) $L[$i]['on'] = !$x['on']; en_save($conn, $L); $flash = [true, 'Dəyişdi.']; }
    if ($flash && $flash[0]) { $ch = @curl_init(sr_site() . '/api/ayar.php?yenile=1'); if ($ch) { curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8]); @curl_exec($ch); curl_close($ch); } }
}
$scope = fn(array $x) => $x['sc'] === 'all' ? 'Bütün sayt' : ($x['sc'] === 'g' ? 'Kateqoriya: ' . ($cats[$x['v']] ?? $x['v']) : 'Məhsul: ' . ($prods[$x['v']]['n'] ?? $x['v']));
$state = function (array $x) use ($today): array {
    if (!$x['on']) return ['Dayandırılıb', '#9ca3af'];
    if ($x['bas'] !== '' && $x['bas'] > $today) return ['Gələcək', '#d97706'];
    if ($x['son'] !== '' && $x['son'] < $today) return ['Bitib', '#9ca3af'];
    return ['Aktiv', '#16a34a'];
};
$csrf = axca_csrf();
axca_layout_start('Sayt: endirimlər', 'saytendirim');
?>
<style>
.en-f{display:flex;gap:10px;flex-wrap:wrap;align-items:end}.en-f label{font-size:13px}.en-f .inp{min-width:120px}
.en-t{width:100%;border-collapse:collapse;font-size:14px}.en-t th,.en-t td{padding:8px;border-bottom:1px solid var(--border);text-align:left;vertical-align:middle}
.en-b{display:inline-block;padding:2px 9px;border-radius:999px;color:#fff;font-size:12px;font-weight:600}
.en-pv{display:inline-flex;align-items:center;gap:8px;padding:6px 10px;border:1px dashed var(--border);border-radius:10px;font-size:14px}
.en-pv s{opacity:.55}.en-pv b{color:#c2410c;font-size:18px}.en-pv i{font-style:normal;background:#dc2626;color:#fff;border-radius:6px;padding:1px 6px;font-weight:700;font-size:12px}
</style>
<h1 style="margin:0 0 6px">Sayt: endirimlər</h1>
<div class="muted" style="font-size:14px">Endirim saytda kartda «−15%» nişanı və etiketlə, köhnə qiymətin üstündən xətt çəkilməklə görünür — dizayn səhifəsində və səbətdə də. Bir məhsula bir neçə endirim düşərsə, <b>ən böyüyü</b> tətbiq olunur.</div>
<?php if ($flash): ?><div class="card" style="margin-top:12px"><b class="<?= $flash[0] ? 'msg-ok' : 'msg-err' ?>"><?= axca_h($flash[1]) ?></b></div><?php endif; ?>

<form method="post" class="card en-f" style="margin-top:12px" id="enF"><input type="hidden" name="csrf" value="<?= axca_h($csrf) ?>"><input type="hidden" name="do" value="add"><input type="hidden" name="id" value="">
  <label>Harada<br><select class="inp" name="sc" id="enSc"><option value="all">Bütün sayt</option><option value="g">Kateqoriya</option><option value="k">Məhsul</option></select></label>
  <label id="enVg" hidden>Kateqoriya<br><select class="inp" name="vg"><?php foreach ($cats as $g => $n): ?><option value="<?= axca_h($g) ?>"><?= axca_h($n) ?></option><?php endforeach; ?></select></label>
  <label id="enVk" hidden>Məhsul<br><select class="inp" name="vk" style="max-width:320px"><?php foreach ($prods as $k => $p): ?><option value="<?= axca_h($k) ?>"><?= axca_h(($cats[$p['g']] ?? '') . ' — ' . $p['n']) ?></option><?php endforeach; ?></select></label>
  <label>Endirim, %<br><input class="inp" name="pct" id="enPct" inputmode="decimal" required placeholder="15" style="width:90px;min-width:0"></label>
  <label>Etiket (istəyə bağlı)<br><input class="inp" name="ad" id="enAd" maxlength="40" placeholder="Yeni il endirimi"></label>
  <label>Başlayır<br><input class="inp" type="date" name="bas" value="<?= axca_h($today) ?>"></label>
  <label>Bitir (boş — müddətsiz)<br><input class="inp" type="date" name="son"></label>
  <button class="btn" type="submit">Əlavə et</button>
  <div style="flex-basis:100%"></div>
  <span class="muted" style="font-size:13px">Saytda belə görünəcək:</span> <span class="en-pv"><i id="pvB">−15%</i><s>1 000 ₼</s><b id="pvN">850 ₼</b><span id="pvT" class="muted"></span></span>
</form>

<section class="card" style="margin-top:12px;padding:0"><h3 style="margin:14px">Endirimlər (<?= count($L) ?>)</h3><div class="scroll"><table class="en-t"><thead><tr><th>Harada</th><th>Endirim</th><th>Etiket</th><th>Müddət</th><th>Vəziyyət</th><th></th></tr></thead><tbody>
<?php foreach ($L as $x): $st = $state($x); ?><tr><td><?= axca_h($scope($x)) ?></td><td><b>−<?= axca_h(rtrim(rtrim(number_format((float)$x['pct'], 1, '.', ''), '0'), '.')) ?>%</b></td><td><?= axca_h($x['ad'] ?: '—') ?></td>
<td><?= axca_h(($x['bas'] ?: '…') . ' — ' . ($x['son'] ?: 'müddətsiz')) ?></td><td><span class="en-b" style="background:<?= $st[1] ?>"><?= axca_h($st[0]) ?></span></td>
<td style="white-space:nowrap"><form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= axca_h($csrf) ?>"><input type="hidden" name="id" value="<?= axca_h($x['id']) ?>"><button class="btn ghost" name="do" value="tog" style="padding:3px 10px"><?= $x['on'] ? 'Dayandır' : 'Aktiv et' ?></button>
<button class="btn ghost" name="do" value="del" style="padding:3px 10px" onclick="return confirm('Endirim silinsin?')">Sil</button></form></td></tr><?php endforeach; ?>
<?php if (!$L): ?><tr><td colspan="6" class="muted" style="padding:16px">Endirim yoxdur.</td></tr><?php endif; ?></tbody></table></div></section>
<script>
(() => { const sc = document.getElementById('enSc'), vg = document.getElementById('enVg'), vk = document.getElementById('enVk');
  const vis = () => { vg.hidden = sc.value !== 'g'; vk.hidden = sc.value !== 'k'; }; sc.addEventListener('change', vis); vis();
  const pv = () => { const p = Math.max(0, Math.min(90, parseFloat((document.getElementById('enPct').value || '15').replace(',', '.')) || 15));
    document.getElementById('pvB').textContent = '−' + p + '%'; document.getElementById('pvN').textContent = Math.round(1000 * (1 - p / 100)).toLocaleString('az').replace(/,/g, ' ') + ' ₼';
    document.getElementById('pvT').textContent = document.getElementById('enAd').value; };
  document.getElementById('enF').addEventListener('input', pv); pv(); })();
</script>
<?php axca_layout_end();
