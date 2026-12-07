<?php
/** is_emri_panel.php - admin: bütün iş əmrlərinin canlı vəziyyəti, gecikmələr, problemlər, işçi göstəriciləri. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/isemri_lib.php';
if (!in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true)) { http_response_code(403); axca_layout_start('İş əmri paneli', 'iepanel'); echo '<div class="card">Bu səhifə yalnız admin üçündür.</div>'; axca_layout_end(); exit; }
ie_ensure($conn); $uid = (int)($_SESSION['user_id'] ?? 0);
$msg = $_SESSION['ie_flash'] ?? null; unset($_SESSION['ie_flash']);
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && axca_csrf_ok($_POST['csrf'] ?? '')) {
    $a = (string)($_POST['act'] ?? ''); $pidp = (int)($_POST['pid'] ?? 0);
    if ($a === 'resolve') $_SESSION['ie_flash'] = ie_problem_resolve($conn, $pidp, $uid, (string)($_POST['qeyd'] ?? '')) ? [true, 'Problem bağlandı.'] : [false, 'Problem tapılmadı.'];
    elseif ($a === 'review') $_SESSION['ie_flash'] = ie_problem_review($conn, $pidp, $uid, (string)($_POST['qerar'] ?? ''), (string)($_POST['qeyd'] ?? ''), true);
    elseif ($a === 'pfinish') { /* admin: düzəliş edilib, əvvəlki mərhələni bitir (iş bildirən mərhələyə qayıdır) */
        $pp = d_one($conn, "SELECT hedef_id FROM is_emri_problem WHERE id=$pidp AND status='duzelir'");
        $_SESSION['ie_flash'] = $pp ? tk_action($conn, (int)$pp['hedef_id'], 'finish', $uid, true) : [false, 'Problem tapılmadı.'];
    }
    header('Location: is_emri_panel.php'); exit;
}
$users = tk_users($conn);
$act = d_rows($conn, "SELECT t.*, s.sifaris_id AS kod, s.musteri_adi, s.prioritet AS prio FROM sifaris_tapshiriq t JOIN sifarisler s ON s.id=t.sifaris_id WHERE t.status IN ('aktiv','icrada') " . (d_col($conn, 'sifarisler', 'deleted_at') ? 'AND s.deleted_at IS NULL ' : '') . (d_col($conn, 'sifarisler', 'arxiv') ? 'AND s.arxiv=0 ' : '') . "ORDER BY FIELD(t.status,'icrada','aktiv'), t.baslama ASC LIMIT 400");
$probs = ie_open_problems($conn); $probCnt = array_sum(array_map('count', $probs));
$backCnt = 0; $revT = []; foreach ($probs as $lst) foreach ($lst as $pp) if (in_array($pp['status'], ['yoxlama', 'duzelir'], true)) { $backCnt++; $revT[(int)$pp['hedef_id']] = $pp['status']; }
$hg = in_array((int)($_GET['gun'] ?? 30), [7, 30, 90, 365, 0], true) ? (int)($_GET['gun'] ?? 30) : 30;
$hist = d_rows($conn, "SELECT p.*, u.login AS uad, yu.login AS yad, c.ad AS src_ad, c.stansiya_id AS src_stn, h.ad AS hedef_ad, h.stansiya_id AS hedef_stn, s.sifaris_id AS kod FROM is_emri_problem p LEFT JOIN users u ON u.id=p.user_id LEFT JOIN users yu ON yu.id=p.yoxla_by LEFT JOIN sifaris_tapshiriq c ON c.id=p.tapshiriq_id LEFT JOIN sifaris_tapshiriq h ON h.id=p.hedef_id LEFT JOIN sifarisler s ON s.id=p.sifaris_id WHERE 1=1" . ($hg > 0 ? " AND p.created_at >= DATE_SUB(NOW(), INTERVAL $hg DAY)" : '') . " ORDER BY p.id DESC LIMIT 300");
$byDesk = []; foreach ($hist as $hh) if ((int)($hh['hedef_id'] ?? 0) > 0) { $dn = (int)$hh['hedef_stn'] > 0 ? st_name($conn, (int)$hh['hedef_stn']) : (string)$hh['hedef_ad']; $k = $hh['status'] === 'redd' ? 'redd' : 'dogru'; $byDesk[$dn][$k] = ($byDesk[$dn][$k] ?? 0) + 1; $byDesk[$dn]['n'] = ($byDesk[$dn]['n'] ?? 0) + 1; }
uasort($byDesk, fn($a, $b) => $b['n'] <=> $a['n']);
$today = (int)(d_one($conn, "SELECT COUNT(*) n FROM sifaris_tapshiriq WHERE status='bitdi' AND DATE(bitme)=CURDATE()")['n'] ?? 0);
$late = 0; $by = [];
foreach ($act as &$t) {
    $nm = ie_norm($conn, (string)$t['nov'], (string)$t['ad']); $el = $t['status'] === 'icrada' && $t['baslama'] ? max(0, time() - (int)strtotime((string)$t['baslama'])) : 0;
    $t['_el'] = $el; $t['_nm'] = $nm; $t['_late'] = $nm > 0 && $el > $nm * 1.5; if ($t['_late']) $late++;
    $g = (int)$t['stansiya_id'] > 0 ? st_name($conn, (int)$t['stansiya_id']) : ''; if ($g === '') $g = (string)$t['ad'];
    $by[$g]['aktiv'] = ($by[$g]['aktiv'] ?? 0) + ($t['status'] === 'aktiv' ? 1 : 0); $by[$g]['icrada'] = ($by[$g]['icrada'] ?? 0) + ($t['status'] === 'icrada' ? 1 : 0); $by[$g]['gec'] = ($by[$g]['gec'] ?? 0) + ($t['_late'] ? 1 : 0); $by[$g]['prob'] = ($by[$g]['prob'] ?? 0) + (isset($probs[(int)$t['id']]) ? 1 : 0);
} unset($t);
uasort($by, fn($a, $b) => ($b['aktiv'] + $b['icrada']) <=> ($a['aktiv'] + $a['icrada']));
$wk = d_rows($conn, "SELECT icraci, COUNT(*) n, AVG(TIMESTAMPDIFF(SECOND, baslama, bitme)) a, SUM(TIMESTAMPDIFF(SECOND, baslama, bitme)) s FROM sifaris_tapshiriq WHERE status='bitdi' AND icraci IS NOT NULL AND baslama IS NOT NULL AND bitme >= DATE_SUB(NOW(), INTERVAL 30 DAY) AND TIMESTAMPDIFF(SECOND, baslama, bitme) BETWEEN 60 AND 172800 GROUP BY icraci ORDER BY n DESC LIMIT 30");
axca_layout_start('İş əmri paneli', 'iepanel');
?>
<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><h1 style="margin:0">İş əmri paneli</h1><a class="btn ghost" href="tapshiriqlar.php?hamisi=1" style="margin-left:auto">Bütün tapşırıqlar</a><button class="btn ghost" onclick="location.reload()"><i class="bi bi-arrow-clockwise"></i></button></div>
<?php if ($msg): ?><div class="warn" style="margin-top:12px;<?= $msg[0] ? 'background:#e8f7ee;color:#116b35;border-color:#9ad3b0' : 'background:#fdecea;color:#7f1d1d;border-color:#f5b5b0' ?>"><?= axca_h($msg[1]) ?></div><?php endif; ?>
<div class="kpis" style="margin-top:12px">
  <div class="card kpi"><div class="l">İcrada</div><div class="v"><?= count(array_filter($act, fn($t) => $t['status'] === 'icrada')) ?></div></div>
  <div class="card kpi"><div class="l">Başlanmağı gözləyir</div><div class="v"><?= count(array_filter($act, fn($t) => $t['status'] === 'aktiv')) ?></div></div>
  <div class="card kpi"><div class="l">Gecikən (norma +50%)</div><div class="v" style="color:var(<?= $late ? '--bad' : '--good' ?>)"><?= $late ?></div></div>
  <div class="card kpi"><div class="l">Açıq problem</div><div class="v" style="color:var(<?= $probCnt ? '--bad' : '--good' ?>)"><?= $probCnt ?></div></div>
  <div class="card kpi"><div class="l">Geri qaytarılıb (düzəlişdə)</div><div class="v" style="color:var(<?= $backCnt ? '--bad' : '--good' ?>)"><?= $backCnt ?></div></div>
  <div class="card kpi"><div class="l">Bu gün bitən</div><div class="v"><?= $today ?></div></div>
</div>
<?php if ($probCnt): ?><section class="card" style="margin-top:12px;border-left:4px solid #c0392b"><h3 style="margin-top:0">⚠️ Açıq problemlər</h3>
<?php foreach ($probs as $tid => $lst) foreach ($lst as $p): $tk = d_one($conn, "SELECT t.ad, s.sifaris_id kod FROM sifaris_tapshiriq t JOIN sifarisler s ON s.id=t.sifaris_id WHERE t.id=" . (int)$tid); $pim = json_decode((string)$p['sekiller'], true) ?: []; ?>
<div style="padding:8px 0;border-bottom:1px solid var(--border)"><div style="font-weight:700;color:#c0392b"><?= axca_h(ie_state_text($p)) ?><?php if ($p['status'] === 'yoxlama' && time() - (int)strtotime((string)$p['created_at']) > 1800): ?> <span class="pill" style="background:#7f1d1d;color:#fff">⏰ yoxlama <?= axca_h(ie_dur(time() - (int)strtotime((string)$p['created_at']))) ?> gecikir</span><?php endif; ?></div><b><?= axca_h($tk['ad'] ?? '') ?></b> · sifariş <a href="sifaris_bax.php?id=<?= (int)$p['sifaris_id'] ?>"><?= axca_h($tk['kod'] ?? '') ?></a> · <?= axca_h(ie_types()[$p['novu']] ?? '') ?> <small class="muted"><?= axca_h($p['uad'] ?? '') ?> · <?= axca_h(substr((string)$p['created_at'], 5, 11)) ?></small>
<?= trim((string)$p['qeyd']) !== '' ? '<div>' . nl2br(axca_h($p['qeyd'])) . '</div>' : '' ?>
<?php foreach ($pim as $pi): $pu = 'uploads/problem/' . rawurlencode(basename((string)$pi)); ?><a href="<?= axca_h($pu) ?>" target="_blank" rel="noopener"><img src="<?= axca_h($pu) ?>" alt="" style="width:64px;height:64px;object-fit:cover;border-radius:8px;margin:4px 4px 0 0"></a><?php endforeach; ?>
<?php if (!empty($p['yoxla_qeyd'])): ?><div style="font-size:13px;margin-top:4px"><b>Yoxlama qeydi (<?= axca_h($p['yoxla_by'] ? ($users[(int)$p['yoxla_by']]['login'] ?? '') : '') ?>):</b> <?= axca_h($p['yoxla_qeyd']) ?></div><?php endif; ?>
<?php if ($p['status'] === 'acik'): ?><form method="post" style="margin-top:6px;display:flex;gap:6px;flex-wrap:wrap"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="resolve"><input type="hidden" name="pid" value="<?= (int)$p['id'] ?>"><input class="inp" name="qeyd" placeholder="Nə edildi?" style="flex:1;min-width:150px"><button class="btn green" type="submit">Həll olundu</button></form>
<?php else: ?><div style="margin-top:6px;display:flex;gap:6px;flex-wrap:wrap;align-items:center">
  <?php if ($p['status'] === 'yoxlama'): ?><form method="post"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="review"><input type="hidden" name="pid" value="<?= (int)$p['id'] ?>"><input type="hidden" name="qerar" value="tesdiq"><button class="btn" style="background:#c0392b" type="submit">✔ Qüsur doğrudur (admin)</button></form><?php else: ?>
  <form method="post" onsubmit="return confirm('Düzəliş edilib, mərhələ bitirilsin və iş geri qayıtsın?')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="pfinish"><input type="hidden" name="pid" value="<?= (int)$p['id'] ?>"><button class="btn green" type="submit">Düzəldildi: bitir və geri qaytar</button></form><?php endif; ?>
  <form method="post" style="display:flex;gap:6px;flex-wrap:wrap"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="review"><input type="hidden" name="pid" value="<?= (int)$p['id'] ?>"><input type="hidden" name="qerar" value="redd"><input class="inp" name="qeyd" placeholder="Qüsur yoxdur / ləğv: səbəb" style="min-width:170px"><button class="btn ghost" type="submit">✖ Ləğv et, işi davam etdir</button></form></div><?php endif; ?></div>
<?php endforeach; ?></section><?php endif; ?>

<section class="card" style="margin-top:12px;padding:0"><h3 style="margin:14px">Masa / mərhələ üzrə yük</h3><div class="scroll"><table class="rt"><thead><tr><th>Masa / mərhələ</th><th class="n">Gözləyir</th><th class="n">İcrada</th><th class="n">Gecikən</th><th class="n">Problem</th></tr></thead><tbody>
<?php foreach ($by as $g => $v): ?><tr><td data-l="Masa"><?= axca_h($g) ?></td><td class="n" data-l="Gözləyir"><?= (int)$v['aktiv'] ?></td><td class="n" data-l="İcrada"><?= (int)$v['icrada'] ?></td><td class="n" data-l="Gecikən"><?= $v['gec'] ? '<b style="color:#c0392b">' . (int)$v['gec'] . '</b>' : '0' ?></td><td class="n" data-l="Problem"><?= $v['prob'] ? '<b style="color:#c0392b">' . (int)$v['prob'] . '</b>' : '0' ?></td></tr><?php endforeach; ?>
<?php if (!$by): ?><tr><td colspan="5" class="muted" style="padding:16px">Aktiv iş əmri yoxdur.</td></tr><?php endif; ?></tbody></table></div></section>

<section class="card" style="margin-top:12px;padding:0"><h3 style="margin:14px">Canlı iş əmrləri (<?= count($act) ?>)</h3><div class="scroll"><table class="rt"><thead><tr><th>Sifariş</th><th>İş əmri</th><th>Kim</th><th>Vəziyyət</th><th class="n">Müddət</th><th class="n">Norma</th></tr></thead><tbody>
<?php foreach ($act as $t): $who = (int)$t['icraci'] > 0 ? ($users[(int)$t['icraci']]['login'] ?? '') : ''; ?>
<tr class="clickable" onclick="location.href='tapshiriqlar.php?hamisi=1&sifaris=<?= (int)$t['sifaris_id'] ?>'"><td data-l="Sifariş"><b><?= axca_h($t['kod']) ?></b><?= (int)($t['prio'] ?? 0) === 1 ? ' 🔥' : '' ?><br><small class="muted"><?= axca_h($t['musteri_adi']) ?></small></td><td data-l="İş əmri"><?= axca_h($t['ad']) ?><?= isset($probs[(int)$t['id']]) ? ' <span class="pill" style="background:#c0392b;color:#fff">⚠️ problem</span>' : '' ?><?= isset($revT[(int)$t['id']]) ? ' <span class="pill" style="background:#c0392b;color:#fff">' . ($revT[(int)$t['id']] === 'yoxlama' ? '⏪ qüsur yoxlanır' : '🔧 qüsur düzəldilir') . '</span>' : '' ?></td><td data-l="Kim"><?= axca_h($who ?: '—') ?><?php foreach (tk_komek($t) as $kid): ?><br><small style="color:#0f766e">🤝 <?= axca_h($users[$kid]['login'] ?? ('#' . $kid)) ?> (köməkçi)</small><?php endforeach; ?></td>
<td data-l="Vəziyyət"><?= $t['status'] === 'icrada' ? 'İcrada' : 'Gözləyir' ?><?= $t['_late'] ? ' <b style="color:#c0392b">· gecikir</b>' : '' ?></td><td class="n" data-l="Müddət"><?= $t['status'] === 'icrada' ? axca_h(ie_dur($t['_el'])) : '—' ?></td><td class="n" data-l="Norma"><?= $t['_nm'] ? '~' . axca_h(ie_dur($t['_nm'])) : '<span class="muted">öyrənilir</span>' ?></td></tr><?php endforeach; ?>
<?php if (!$act): ?><tr><td colspan="6" class="muted" style="padding:16px">Aktiv iş əmri yoxdur.</td></tr><?php endif; ?></tbody></table></div></section>


<?php if ($hist): ?>
<section class="card" style="margin-top:12px;padding:0"><div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:14px"><h3 style="margin:0">Problemlər və geri qaytarmalar</h3><span style="margin-left:auto;display:flex;gap:6px;flex-wrap:wrap"><?php foreach ([7 => '7 gün', 30 => '30 gün', 90 => '90 gün', 365 => '1 il', 0 => 'Hamısı'] as $d => $l): ?><a class="btn <?= $d === $hg ? '' : 'ghost' ?>" href="is_emri_panel.php?gun=<?= $d ?>"><?= axca_h($l) ?></a><?php endforeach; ?><a class="btn ghost" href="usta.php">👷 Usta kartları</a></span></div>
<?php if ($byDesk): ?><div style="padding:0 14px 8px;font-size:13px"><b>Qüsur bildirilən masalar:</b> <?php foreach ($byDesk as $dn => $v): ?><span class="pill" style="background:#fdecea;color:#7f1d1d;margin:2px"><?= axca_h($dn) ?>: <?= (int)$v['n'] ?><?= !empty($v['dogru']) ? ' · təsdiq/açıq ' . (int)$v['dogru'] : '' ?><?= !empty($v['redd']) ? ' · rədd ' . (int)$v['redd'] : '' ?></span><?php endforeach; ?></div><?php endif; ?>
<div class="scroll"><table class="rt"><thead><tr><th>Tarix</th><th>Sifariş</th><th>Bildirən mərhələ</th><th>Problem</th><th>Qaytarıldı</th><th>Səhv edən</th><th>Dərəcə</th><th>Vəziyyət</th><th>Yoxlama</th></tr></thead><tbody>
<?php foreach ($hist as $h): ?><tr>
<td data-l="Tarix"><?= axca_h(o_dt((string)$h['created_at'])) ?><br><small class="muted"><?= axca_h($h['uad'] ?? '') ?></small></td>
<td data-l="Sifariş"><a href="sifaris_bax.php?id=<?= (int)$h['sifaris_id'] ?>"><?= axca_h($h['kod'] ?? '') ?></a></td>
<td data-l="Mərhələ"><?= axca_h($h['src_ad'] ?? '') ?></td>
<td data-l="Problem"><?= axca_h(ie_types()[$h['novu']] ?? '') ?><?= trim((string)$h['qeyd']) !== '' ? '<br><small>' . axca_h(mb_substr((string)$h['qeyd'], 0, 120)) . '</small>' : '' ?></td>
<td data-l="Qaytarıldı"><?= (int)($h['hedef_id'] ?? 0) > 0 ? axca_h((string)$h['hedef_ad']) . ((int)$h['hedef_stn'] > 0 ? '<br><small class="muted">' . axca_h(st_name($conn, (int)$h['hedef_stn'])) . '</small>' : '') : '<span class="muted">yalnız bildiriş</span>' ?></td>
<td data-l="Səhv edən"><?php if ((int)($h['sehv_user'] ?? 0) > 0): ?><a href="usta.php?id=<?= (int)$h['sehv_user'] ?>"><?= axca_h($users[(int)$h['sehv_user']]['login'] ?? ('#' . $h['sehv_user'])) ?></a><?= (string)$h['sehv'] === '0' ? '<br><small class="muted">səhv sayılmır</small>' : '' ?><?php else: ?>—<?php endif; ?></td>
<td data-l="Dərəcə"><?= (int)($h['hedef_id'] ?? 0) > 0 ? '<span class="pill" style="background:' . [1 => '#65a30d', 2 => '#d97706', 3 => '#dc2626'][(int)$h['ciddilik']] . ';color:#fff">' . axca_h(ie_cidd()[(int)$h['ciddilik']] ?? '') . '</span>' : '—' ?></td>
<td data-l="Vəziyyət"><?= axca_h(ie_state_text($h)) ?><?= !empty($h['hell_at']) ? '<br><small class="muted">' . axca_h(o_dt((string)$h['hell_at'])) . '</small>' : '' ?></td>
<td data-l="Yoxlama"><?= !empty($h['yoxla_at']) ? axca_h($h['yad'] ?? '') . ' · ' . axca_h(o_dt((string)$h['yoxla_at'])) . (trim((string)$h['yoxla_qeyd']) !== '' ? '<br><small>' . axca_h(mb_substr((string)$h['yoxla_qeyd'], 0, 120)) . '</small>' : '') : '—' ?></td></tr><?php endforeach; ?>
</tbody></table></div></section><?php endif; ?>
<section class="card" style="margin-top:12px;padding:0"><h3 style="margin:14px">İşçi göstəriciləri (son 30 gün)</h3><div class="scroll"><table class="rt"><thead><tr><th>İşçi</th><th class="n">Bitirdiyi iş</th><th class="n">Orta müddət</th><th class="n">Cəmi iş vaxtı</th><th class="n">Səhv (30 gün)</th></tr></thead><tbody>
<?php foreach ($wk as $w): ?><?php $wst = ie_worker_stats($conn, (int)$w['icraci'], 30); ?><tr><td data-l="İşçi"><a href="usta.php?id=<?= (int)$w['icraci'] ?>"><?= axca_h($users[(int)$w['icraci']]['login'] ?? ('#' . $w['icraci'])) ?></a></td><td class="n" data-l="İş"><?= (int)$w['n'] ?></td><td class="n" data-l="Orta"><?= axca_h(ie_dur((int)round((float)$w['a']))) ?></td><td class="n" data-l="Cəmi"><?= axca_h(ie_dur((int)$w['s'])) ?></td><td class="n" data-l="Səhv"><?= $wst['err'] ? '<b style="color:#c0392b">' . axca_h(ie_stats_line($wst)) . '</b>' : '<span style="color:#16a34a">səhvsiz</span>' ?></td></tr><?php endforeach; ?>
<?php if (!$wk): ?><tr><td colspan="5" class="muted" style="padding:16px">Hələ kifayət qədər tamamlanmış iş yoxdur.</td></tr><?php endif; ?></tbody></table></div></section>
<div class="muted" style="font-size:13px;margin-top:8px">"Norma" sistemin özü öyrənir: eyni mərhələnin son 90 gündəki orta müddəti (ən azı 3 bitmiş iş olanda). İcra müddəti normanın 1,5 qatını keçəndə "gecikir" işarəsi çıxır.</div>
<script>setTimeout(function(){location.reload()},60000)</script>
<?php axca_layout_end();
