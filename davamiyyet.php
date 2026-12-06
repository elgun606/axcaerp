<?php
/** davamiyyet.php - işçi giriş-çıxış (davamiyyət): gün üzrə lövhə, sürətli giriş/çıxış, əl ilə düzəliş, xam qeydlər. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/maas_lib.php';
mz_ensure($conn); $uid0 = (int)($_SESSION['user_id'] ?? 0);
$date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['d'] ?? '')) ? (string)$_GET['d'] : date('Y-m-d');
$today = date('Y-m-d'); $isToday = $date === $today; $msg = $_SESSION['dv_flash'] ?? null; unset($_SESSION['dv_flash']);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $r = [false, 'Sessiya xətası, səhifəni yeniləyin.'];
    if (axca_csrf_ok($_POST['csrf'] ?? '')) {
        $a = (string)($_POST['act'] ?? ''); $u = (int)($_POST['u'] ?? 0); $now = date('Y-m-d H:i:s'); $r = [false, 'Əməliyyat tanınmadı.'];
        $tm = fn(string $k) => preg_match('/^\d{2}:\d{2}$/', (string)($_POST[$k] ?? '')) ? (string)$_POST[$k] : '';
        if ($a === 'in' || $a === 'out') {
            $open = d_one($conn, "SELECT id FROM isci_giris_cixis WHERE user_id=$u AND cixis_vaxti IS NULL ORDER BY id DESC LIMIT 1");
            if ($a === 'in') { if ($open) $r = [false, 'Artıq giriş edib, çıxışı qeyd olunmayıb.']; else { $st = $conn->prepare("INSERT INTO isci_giris_cixis (user_id, giris_vaxti, kaynak) VALUES (?,?,'admin')"); $st->bind_param('is', $u, $now); $st->execute(); $st->close(); $r = [true, 'Giriş qeyd olundu: ' . substr($now, 11, 5)]; } }
            else { if (!$open) $r = [false, 'Açıq giriş tapılmadı.']; else { $st = $conn->prepare("UPDATE isci_giris_cixis SET cixis_vaxti=?, kaynak='admin' WHERE id=?"); $oid = (int)$open['id']; $st->bind_param('si', $now, $oid); $st->execute(); $st->close(); $r = [true, 'Çıxış qeyd olundu: ' . substr($now, 11, 5)]; } }
        } elseif ($a === 'manual') {
            $g = $tm('giris'); $o = $tm('cixis'); $q = trim((string)($_POST['qeyd'] ?? ''));
            if ($g === '' && $o === '') $r = [false, 'Giriş və ya çıxış saatını yazın.'];
            else { $gv = $g !== '' ? $g . ':00' : null; $ov = $o !== '' ? $o . ':00' : null;
                $st = $conn->prepare('INSERT INTO isci_giris_cixis_manual (user_id, tarix, giris, cixis, qeyd) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE giris=VALUES(giris), cixis=VALUES(cixis), qeyd=VALUES(qeyd)'); $st->bind_param('issss', $u, $date, $gv, $ov, $q); $st->execute(); $st->close(); $r = [true, 'Gün üçün giriş/çıxış düzəldildi (hesablamada bu saatlar işləyəcək).']; }
        } elseif ($a === 'manual_del') { $conn->query("DELETE FROM isci_giris_cixis_manual WHERE user_id=$u AND tarix='" . $conn->real_escape_string($date) . "'"); $r = [true, 'Əl ilə düzəliş silindi, cihaz qeydləri qüvvədədir.'];
        } elseif ($a === 'punch_add') {
            $t = $tm('vaxt'); $tip = (string)($_POST['tip'] ?? 'giris');
            if ($t === '') $r = [false, 'Saatı yazın.']; else { $dt = "$date $t:00";
                if ($tip === 'cixis') { $op = d_one($conn, "SELECT id FROM isci_giris_cixis WHERE user_id=$u AND cixis_vaxti IS NULL AND giris_vaxti < '$dt' ORDER BY id DESC LIMIT 1");
                    if ($op) { $oid = (int)$op['id']; $st = $conn->prepare("UPDATE isci_giris_cixis SET cixis_vaxti=?, kaynak='admin' WHERE id=?"); $st->bind_param('si', $dt, $oid); $st->execute(); $st->close(); $r = [true, 'Çıxış əlavə olundu.']; } else $r = [false, 'Bu saatdan əvvəl açıq giriş yoxdur.']; }
                else { $st = $conn->prepare("INSERT INTO isci_giris_cixis (user_id, giris_vaxti, kaynak) VALUES (?,?,'admin')"); $st->bind_param('is', $u, $dt); $st->execute(); $st->close(); $r = [true, 'Giriş əlavə olundu.']; } }
        } elseif ($a === 'punch_del') { $conn->query('DELETE FROM isci_giris_cixis WHERE id=' . (int)($_POST['pid'] ?? 0) . " AND user_id=$u"); $r = [true, 'Qeyd silindi.']; }
    }
    $_SESSION['dv_flash'] = $r; header('Location: davamiyyet.php?d=' . $date); exit;
}

$workers = mz_workers($conn, substr($date, 0, 7)); $rows = []; $nIn = $nDone = $nAbsent = $nLate = 0; $cal = mz_calendar($conn, substr($date, 0, 7));
$isHol = isset($cal['hol'][$date]); $w = (int)date('w', strtotime($date)); $nonWork = $isHol || ($w === 0 && !(isset($cal['ov'][$date]) && $cal['ov'][$date]['v'] === 1));
foreach ($workers as $id => $u) {
    $p = mz_params($conn, $id); if (!$p['var'] || $p['aktiv'] === 0) { if (!d_one($conn, "SELECT id FROM isci_giris_cixis WHERE user_id=$id AND giris_vaxti >= '$date 00:00:00' AND giris_vaxti <= '$date 23:59:59' LIMIT 1")) continue; }
    if ($p['ise'] !== '' && $date < $p['ise']) continue; if ($p['cixis_tarixi'] !== '' && $date > $p['cixis_tarixi']) continue;
    $raw = d_rows($conn, "SELECT id, giris_vaxti, cixis_vaxti, kaynak FROM isci_giris_cixis WHERE user_id=$id AND (DATE(giris_vaxti)='$date' OR DATE(cixis_vaxti)='$date') ORDER BY id");
    $g = mz_day_punch($raw, $date, $p['baslama'], $p['bitme']); $man = d_one($conn, "SELECT giris, cixis, qeyd FROM isci_giris_cixis_manual WHERE user_id=$id AND tarix='$date' LIMIT 1");
    $ilk = $g['ilk'] ? substr($g['ilk'], 11, 5) : ''; $son = $g['son'] ? substr($g['son'], 11, 5) : ''; $wk = (int)$g['worked_sec'];
    $hasIn = $g['has_in']; $hasOut = $g['has_out']; $open = false; foreach ($raw as $x) if (empty($x['cixis_vaxti'])) $open = true;
    if ($man && (trim((string)$man['giris']) !== '' || trim((string)$man['cixis']) !== '')) { $ilk = substr((string)$man['giris'], 0, 5); $son = substr((string)$man['cixis'], 0, 5); $hasIn = $ilk !== ''; $hasOut = $son !== ''; $wk = ($hasIn && $hasOut) ? max(0, min(strtotime("$date $son"), strtotime("$date {$p['bitme']}")) - max(strtotime("$date $ilk"), strtotime("$date {$p['baslama']}"))) : 0; $open = $hasIn && !$hasOut; }
    if ($hasIn && !$ilk && $raw) { /* pəncərədən kənar ilk qeyd */ }
    $late = 0; if ($hasIn && $ilk) { $d0 = strtotime("$date {$p['baslama']}"); $d1 = strtotime("$date $ilk"); if ($d1 > $d0) $late = $d1 - $d0; }
    if ($hasIn && !$hasOut) { $st = 'in'; $nIn++; if ($isToday) $wk = max(0, min(time(), strtotime("$date {$p['bitme']}")) - max(strtotime("$date $ilk"), strtotime("$date {$p['baslama']}"))); } elseif ($hasIn && $hasOut) { $st = 'done'; $nDone++; }
    elseif ($g['has_any'] || $raw) { $st = 'odd'; } else { $st = $nonWork ? 'off' : ($date > $today ? 'future' : 'absent'); if ($st === 'absent') $nAbsent++; }
    if ($late > 300 && !$nonWork) $nLate++;
    $rows[$id] = ['u' => $u, 'p' => $p, 'st' => $st, 'ilk' => $ilk, 'son' => $son, 'wk' => $wk, 'late' => $late, 'raw' => $raw, 'man' => $man, 'open' => $open];
}
$az = ['Bazar', 'Bazar ertəsi', 'Çərşənbə axşamı', 'Çərşənbə', 'Cümə axşamı', 'Cümə', 'Şənbə'];
$stL = ['in' => ['İşdədir', '#dcfce7', '#166534'], 'done' => ['Getdi', '#e0e7ff', '#3730a3'], 'absent' => ['Gəlməyib', '#fee2e2', '#991b1b'], 'odd' => ['Qeyd var (pəncərədən kənar)', '#fef3c7', '#92400e'], 'off' => ['İstirahət', '#f1f5f9', '#475569'], 'future' => ['—', '#f1f5f9', '#475569']];
axca_layout_start('Giriş-Çıxış', 'giris');
?>
<style>.dvn{display:flex;gap:8px;align-items:center;flex-wrap:wrap}.dv-prog{height:6px;background:#e5e7eb;border-radius:4px;overflow:hidden;min-width:70px}.dv-prog i{display:block;height:100%;background:#22c55e}.dv-late{color:#b45309;font-weight:600}.dvx input[type=time]{width:110px}</style>
<div class="dvn"><h1 style="margin:0">Giriş-Çıxış</h1>
  <form method="get" class="dvn" style="margin-left:auto"><a class="btn ghost" href="?d=<?= axca_h(date('Y-m-d', strtotime($date . ' -1 day'))) ?>">←</a><input class="inp" type="date" name="d" value="<?= axca_h($date) ?>" onchange="this.form.submit()" style="width:auto"><a class="btn ghost" href="?d=<?= axca_h(date('Y-m-d', strtotime($date . ' +1 day'))) ?>">→</a><?php if (!$isToday): ?><a class="btn" href="davamiyyet.php">Bu gün</a><?php endif; ?><a class="btn ghost" href="maas.php">💰 Maaşlar</a></form></div>
<div class="muted" style="margin-top:4px"><?= axca_h(date('d.m.Y', strtotime($date))) ?> · <?= $az[$w] ?><?= $isHol ? ' · 🎉 Bayram: ' . axca_h($cal['hol'][$date]) : ($nonWork ? ' · İstirahət günü' : '') ?></div>
<?php if ($msg): ?><div class="warn" style="margin-top:12px;<?= $msg[0] ? 'background:#e8f7ee;color:#116b35;border-color:#9ad3b0' : 'background:#fdecea;color:#7f1d1d;border-color:#f5b5b0' ?>"><?= axca_h($msg[1]) ?></div><?php endif; ?>
<div class="kpis" style="margin-top:12px">
  <div class="card kpi"><div class="l">İşdə indi</div><div class="v" style="color:var(--good)"><?= $nIn ?></div></div>
  <div class="card kpi"><div class="l">Gedib</div><div class="v"><?= $nDone ?></div></div>
  <div class="card kpi"><div class="l">Gəlməyib</div><div class="v" style="color:var(<?= $nAbsent ? '--bad' : '--good' ?>)"><?= $isToday || $date < $today ? $nAbsent : '—' ?></div></div>
  <div class="card kpi"><div class="l">Gecikən (5 dəq+)</div><div class="v"><?= $nLate ?></div></div>
</div>
<section class="card" style="margin-top:12px;padding:0"><div class="scroll"><table class="rt"><thead><tr><th>İşçi</th><th>İş saatı</th><th>Giriş</th><th>Çıxış</th><th class="n">İşlədi</th><th class="n">Gecikmə</th><th>Vəziyyət</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $id => $r): [$sl, $sb, $sf] = $stL[$r['st']]; $exp = max(1, (int)round($r['p']['gunluk_saat'] * 3600)); $pc = min(100, (int)round($r['wk'] / $exp * 100)); ?>
<tr><td data-l="İşçi"><b><?= axca_h($r['u']['login']) ?></b><?= $r['p']['vezife'] !== '' ? '<br><small class="muted">' . axca_h($r['p']['vezife']) . '</small>' : '' ?></td>
<td data-l="İş saatı"><small><?= axca_h(substr($r['p']['baslama'], 0, 5) . '–' . substr($r['p']['bitme'], 0, 5)) ?></small></td>
<td data-l="Giriş"><b><?= $r['ilk'] !== '' ? axca_h($r['ilk']) : '—' ?></b><?= $r['man'] && trim((string)$r['man']['giris']) !== '' ? ' <small title="Əl ilə düzəliş">✎</small>' : '' ?></td>
<td data-l="Çıxış"><b><?= $r['son'] !== '' ? axca_h($r['son']) : '—' ?></b></td>
<td class="n" data-l="İşlədi"><?= $r['wk'] > 0 ? '<b>' . axca_h(mz_hm($r['wk'])) . '</b>' : '—' ?><div class="dv-prog"><i style="width:<?= $pc ?>%"></i></div></td>
<td class="n" data-l="Gecikmə"><?= $r['late'] > 300 && !$nonWork ? '<span class="dv-late">' . (int)round($r['late'] / 60) . ' dəq</span>' : '—' ?></td>
<td data-l="Vəziyyət"><span class="pill" style="background:<?= $sb ?>;color:<?= $sf ?>"><?= $sl ?></span></td>
<td class="dvx" style="white-space:nowrap"><?php if ($isToday): ?>
  <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="u" value="<?= $id ?>"><?php if ($r['open']): ?><input type="hidden" name="act" value="out"><button class="btn ghost" type="submit">⏏ Çıxış</button><?php else: ?><input type="hidden" name="act" value="in"><button class="btn" type="submit">⏵ Giriş</button><?php endif; ?></form><?php endif; ?>
  <details style="display:inline-block;vertical-align:top"><summary style="cursor:pointer;color:var(--accent,#257de0);display:inline">Düzəliş</summary>
    <div style="position:absolute;right:16px;z-index:5;background:#fff;border:1px solid #e5e7eb;border-radius:12px;box-shadow:0 10px 30px rgba(0,0,0,.15);padding:12px;min-width:300px;text-align:left">
      <form method="post" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="manual"><input type="hidden" name="u" value="<?= $id ?>">
        <b style="width:100%">Günün giriş/çıxışını düzəlt</b><input class="inp" type="time" name="giris" value="<?= axca_h($r['man'] ? substr((string)$r['man']['giris'], 0, 5) : $r['ilk']) ?>"><span>→</span><input class="inp" type="time" name="cixis" value="<?= axca_h($r['man'] ? substr((string)$r['man']['cixis'], 0, 5) : $r['son']) ?>"><input class="inp" name="qeyd" placeholder="Qeyd" value="<?= axca_h((string)($r['man']['qeyd'] ?? '')) ?>" style="width:100%"><button class="btn" type="submit">Saxla</button></form>
      <?php if ($r['man']): ?><form method="post" style="margin-top:6px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="manual_del"><input type="hidden" name="u" value="<?= $id ?>"><button class="btn ghost" type="submit">Düzəlişi sil</button></form><?php endif; ?>
      <hr style="margin:10px 0;border:0;border-top:1px solid #e5e7eb"><b>Xam qeydlər</b>
      <?php foreach ($r['raw'] as $x): ?><div style="display:flex;gap:6px;align-items:center;margin-top:4px;font-size:13px"><span><?= $x['giris_vaxti'] ? '⏵ ' . axca_h(substr((string)$x['giris_vaxti'], 11, 5)) : '' ?> <?= $x['cixis_vaxti'] ? '⏏ ' . axca_h(substr((string)$x['cixis_vaxti'], 11, 5)) : '<i class="muted">çıxış yoxdur</i>' ?> <small class="muted">· <?= axca_h((string)$x['kaynak']) ?></small></span>
        <form method="post" style="margin-left:auto" onsubmit="return confirm('Qeyd silinsin?')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="punch_del"><input type="hidden" name="u" value="<?= $id ?>"><input type="hidden" name="pid" value="<?= (int)$x['id'] ?>"><button class="btn ghost" type="submit">🗑</button></form></div><?php endforeach; ?>
      <?php if (!$r['raw']): ?><div class="muted" style="font-size:13px">Cihaz/əl qeydi yoxdur.</div><?php endif; ?>
      <form method="post" style="display:flex;gap:6px;margin-top:8px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="act" value="punch_add"><input type="hidden" name="u" value="<?= $id ?>"><select class="inp" name="tip" style="width:auto"><option value="giris">Giriş</option><option value="cixis">Çıxış</option></select><input class="inp" type="time" name="vaxt" required><button class="btn ghost" type="submit">+ Əlavə</button></form>
    </div></details></td></tr>
<?php endforeach; if (!$rows): ?><tr><td colspan="8" class="muted" style="padding:16px">İşçi tapılmadı. «Maaşlar» səhifəsində işçi üçün maaş və iş saatı təyin edin.</td></tr><?php endif; ?></tbody></table></div></section>
<?php axca_layout_end();
