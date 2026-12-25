<?php
/** inc/alis_sened.php - bir alışın səhifəsi (anbar_alis.php?s=…): etiketlər (tək-tək və ya hamısı), qəbul, təyinat, səhv qəbulu geri alma. */
if (!isset($conn, $sen)) { http_response_code(404); exit; }
$L = al_docs($conn, "a.sened='" . $conn->real_escape_string($senQ) . "'" . ($senQ === '' ? " AND a.status='yolda'" : ''), 400)[$senQ] ?? [];
if (!$L) { $_SESSION['al_flash'] = $msg ?? [false, 'Alış tapılmadı.']; header('Location: anbar_alis.php'); exit; }
$ids = implode(',', array_map(fn($r) => (int)$r['id'], $L)); $live = array_filter($L, fn($r) => $r['status'] !== 'legv'); $w = array_filter($L, fn($r) => $r['status'] === 'yolda'); $noE = array_filter($live, fn($r) => $r['etiket_at'] === null);
$E = d_rows($conn, "SELECT e.*, m.ad, m.olcu, m.vahid, s.sifaris_id okod, u.login FROM anbar_qebul e JOIN materiallar m ON m.id=e.material_id LEFT JOIN sifarisler s ON s.id=e.sifaris_id LEFT JOIN users u ON u.id=e.user_id WHERE e.alis_id IN ($ids) ORDER BY e.id DESC LIMIT 200");
$sum = array_sum(array_map(fn($r) => $r['miqdar'] * (float)$r['vahid_qiymet'], $live)); $r0 = $L[0]; $qid = (int)($r0['qaime_id'] ?? 0); $cs = '<input type="hidden" name="csrf" value="' . axca_h(axca_csrf()) . '"><input type="hidden" name="s" value="' . $sen . '">'; $lb = 'anbar_etiket.php?geri=alis&s=' . $sen . '&a=';
axca_layout_start('Alış: ' . al_title($L), 'anbar'); an_nav('alis'); al_sif_list($conn); ?>
<style>
.as-b{display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin:14px 0}.as-b form{display:contents}.as-b .btn{justify-content:center;padding:16px 12px;font-size:16px;font-weight:700;text-align:center;width:100%}
.as-r{padding:14px;border-top:1px solid var(--border);display:grid;grid-template-columns:minmax(0,1fr) auto auto;gap:6px 14px;align-items:center}.as-r.x{opacity:.55}.as-r b.n{font-size:16px}.as-r small{color:var(--text2)}.as-r details{grid-column:1/-1}.as-r summary{cursor:pointer;color:var(--s1);font-size:14px;padding:4px 0}
.as-f{display:flex;gap:8px;flex-wrap:wrap;align-items:end;margin-top:6px}.as-f label{display:flex;flex-direction:column;gap:4px;font-size:12.5px;color:var(--text2)}.as-f label[hidden]{display:none}
.al-b{display:inline-block;padding:4px 10px;border-radius:999px;font-size:12.5px;font-weight:600;background:#fef3c7;color:#92400e;white-space:nowrap}.al-b.g{background:#dcfce7;color:#166534}.al-b.u{background:#ede9fe;color:#5b21b6}
@media(max-width:760px){.as-b{grid-template-columns:1fr}.as-r{grid-template-columns:minmax(0,1fr) auto}.as-r .st{grid-column:1/-1;order:2}.as-r details{order:3}}
</style>
<a href="anbar_alis.php">← Bütün alışlar</a>
<h1 style="margin:8px 0 2px"><?= axca_h(al_title($L)) ?></h1>
<p class="muted" style="margin:0"><?= $senQ !== '' ? axca_h(date('d.m.Y', strtotime((string)$r0['tarix']))) . ' · ' : '' ?><?= count($live) ?> mal<?= $sum > 0 ? ' · <b>' . an_pul($sum) . ' ₼</b>' : '' ?><?= $qid ? ' · <a href="qaime.php">Qaimə #' . $qid . '</a>' : '' ?></p>
<?php $flash(); ?>
<div class="as-b">
  <?php if ($live): ?><a class="btn<?= $noE ? '' : ' ghost' ?>" href="<?= axca_h($lb) ?>hamisi">🏷 Bütün etiketləri çap et (<?= count($live) ?>)</a><?php endif; ?>
  <?php if ($w): ?><a class="btn green" href="anbar_qr.php?r=qebul&amp;s=<?= $sen ?>"><i class="bi bi-qr-code-scan"></i> QR ilə qəbul et</a>
  <?php if ($senQ !== ''): ?><form method="post" onsubmit="return confirm('Gözlənilən <?= count($w) ?> malın hamısı gəlib? Hər biri yazıldığı yerə qəbul olunacaq.')"><?= $cs ?><button class="btn ghost" name="act" value="hamisi">✓ Hamısı gəlib, qəbul et</button></form><?php endif; endif; ?>
</div>
<section class="card" style="padding:0"><h3 style="margin:0;padding:14px">Mallar</h3>
<?php foreach ($L as $r): $v = an_vahid((string)$r['vahid']); $st = (string)$r['status']; $u = $r['teyinat'] === 'ust'; ?>
<div class="as-r<?= $st === 'legv' ? ' x' : '' ?>"><span><b class="n"><?= axca_h(al_name($r)) ?></b> <small>M-<?= (int)$r['material_id'] ?></small><br><?= an_fmt((float)$r['miqdar']) ?> <?= axca_h($v) ?><?php if ((float)$r['vahid_qiymet'] > 0): ?> <small>× <?= an_qiy((float)$r['vahid_qiymet']) ?> = <?= an_pul($r['miqdar'] * $r['vahid_qiymet']) ?> ₼</small><?php endif; ?></span>
  <span class="st"><?php if ($u): ?><span class="al-b u"><?= axca_h(al_yer($r)) ?></span> <?php endif; ?><?= $st === 'yolda' ? '<span class="al-b">' . ((float)$r['geldi'] > 0 ? an_fmt((float)$r['geldi']) . ' gəlib, ' . an_fmt((float)$r['qaliq']) . ' gözlənilir' : 'Gözlənilir') . '</span>' : ($st === 'legv' ? '<span class="al-b">Ləğv olunub</span>' : '<span class="al-b g">✓ Qəbul olunub' . ((float)$r['qaliq'] > .0005 ? ': ' . an_fmt((float)$r['geldi']) : '') . '</span>') ?></span>
  <?php if ($st !== 'legv'): ?><a class="btn ghost" href="<?= axca_h($lb . (int)$r['id']) ?>" title="Bu malın etiketi">🏷 <?= $r['etiket_at'] !== null && $r['sened'] !== '' ? 'Yenidən' : 'Etiket' ?></a><?php endif; ?>
  <?php if ($st === 'yolda'): ?><details><summary>Əl ilə qəbul et və ya yerini dəyiş</summary><form method="post" class="as-f"><?= $cs ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
    <label>Gələn say, <?= axca_h($v) ?><input class="inp" name="q" inputmode="decimal" value="<?= an_fmt((float)$r['qaliq']) ?>" style="width:110px"></label>
    <label>Hara gedir<select class="inp" name="hara" onchange="this.form.querySelector('.sf').hidden=this.value!=='ust'"><option value="anbar">Anbar</option><option value="ust"<?= $u ? ' selected' : '' ?>>Ustanovka</option></select></label>
    <label class="sf"<?= $u ? '' : ' hidden' ?>>Sifariş<input class="inp" name="sif" list="alSif" value="<?= axca_h(al_js($r)['sif']) ?>" placeholder="boş ola bilər"></label>
    <button class="btn green" name="act" value="qebul">✓ Qəbul et</button><button class="btn ghost" name="act" value="hara">Yalnız yerini yaz</button><button class="btn ghost" name="act" value="bagla" onclick="return confirm('Qalan <?= an_fmt((float)$r['qaliq']) ?> <?= axca_h($v) ?> gəlməyəcək?')">Gəlməyəcək</button></form></details><?php endif; ?>
</div>
<?php endforeach; ?></section>
<?php if ($E): ?><section class="card" style="margin-top:14px"><h3 style="margin-top:0">Qəbul tarixçəsi</h3><?php foreach ($E as $e): ?><div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;padding:8px 0;border-top:1px solid var(--border)<?= $e['geri_at'] ? ';opacity:.55' : '' ?>"><span style="flex:1;min-width:200px"><?= axca_h(al_name($e)) ?>: <b><?= an_fmt((float)$e['miqdar']) ?> <?= axca_h(an_vahid((string)$e['vahid'])) ?></b> → <?= axca_h(al_yer($e)) ?><br><small class="muted"><?= axca_h(date('d.m.Y H:i', strtotime((string)$e['tarix']))) ?><?= $e['login'] ? ' · ' . axca_h((string)$e['login']) : '' ?></small></span><?php if ($e['geri_at']): ?><small>Geri alınıb</small><?php else: ?><form method="post" onsubmit="return confirm('Bu qəbul geri alınsın? Mal yenidən gözlənilən olacaq.')"><?= $cs ?><input type="hidden" name="id" value="<?= (int)$e['id'] ?>"><button class="btn ghost" name="act" value="geri">↩ Geri al</button></form><?php endif; ?></div><?php endforeach; ?></section><?php endif; ?>
<script>document.addEventListener('keydown',e=>{if(e.key==='Enter'&&e.target.matches('.as-f input'))e.preventDefault();});</script>
<?php axca_layout_end();
