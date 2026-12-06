<?php
/** maas.php - işçi maaşı: aylıq hesablama (hamı), işçi üzrə gündəlik cədvəl, ödəniş, icazə, bayram/bazar, maaş artımı, parametrlər. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/maas_lib.php';
mz_ensure($conn);
$ym = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['ay'] ?? '')) ? (string)$_GET['ay'] : date('Y-m');
$uid = (int)($_GET['u'] ?? 0); $msg = $_SESSION['mz_flash'] ?? null; unset($_SESSION['mz_flash']);
$aylar = ['', 'Yanvar', 'Fevral', 'Mart', 'Aprel', 'May', 'İyun', 'İyul', 'Avqust', 'Sentyabr', 'Oktyabr', 'Noyabr', 'Dekabr']; $gunlar = ['Bazar', 'B.e', 'Ç.a', 'Çərş', 'C.a', 'Cümə', 'Şənbə'];
$prevYm = date('Y-m', strtotime($ym . '-01 -1 month')); $nextYm = date('Y-m', strtotime($ym . '-01 +1 month')); $back = 'maas.php?' . ($uid ? 'u=' . $uid . '&' : '') . 'ay=' . $ym;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $r = [false, 'Sessiya xətası, səhifəni yeniləyin.'];
    if (axca_csrf_ok($_POST['csrf'] ?? '')) {
        $a = (string)($_POST['act'] ?? ''); $u = (int)($_POST['u'] ?? 0); $f = fn(string $k) => trim((string)($_POST[$k] ?? '')); $n = fn(string $k) => (float)str_replace(',', '.', (string)($_POST[$k] ?? '0'));
        $dt = fn(string $k) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST[$k] ?? '')) ? (string)$_POST[$k] : ''; $r = [false, 'Əməliyyat tanınmadı.'];
        if ($a === 'params' && $u > 0) {
            $has = d_one($conn, "SELECT id FROM isci_maas WHERE user_id=$u LIMIT 1"); if (!$has) $conn->query("INSERT INTO isci_maas (user_id) VALUES ($u)");
            $tm = fn(string $k, string $def) => preg_match('/^\d{2}:\d{2}$/', (string)($_POST[$k] ?? '')) ? $_POST[$k] . ':00' : $def; $ise = $dt('ise'); $cx = $dt('cixis_tarixi');
            $ay = $n('ayliq'); $ve = $f('vezife'); $gs = max(1.0, $n('gunluk_saat')); $b1 = $tm('baslama', '09:00:00'); $b2 = $tm('bitme', '18:00:00'); $gl = max(0.0, $n('grace')); $el = max(0.0, $n('e_limit')); $ee = max(1.0, $n('e_emsal'));
            $zk = (int)($_POST['zk'] ?? 0) ? 1 : 0; $ga = (int)($_POST['gec_apply'] ?? 0) ? 1 : 0; $ak = (int)($_POST['aktiv'] ?? 0) ? 1 : 0; $iseV = $ise !== '' ? $ise : null; $cxV = $cx !== '' ? $cx : null;
            $st = $conn->prepare('UPDATE isci_maas SET ayliq_maas=?, vezife=?, gunluk_saat=?, ise_qebul_tarixi=?, isden_cixis_tarixi=?, is_baslama=?, is_bitme=?, gecikme_limit_saat=?, elave_limit_saat=?, elave_emsal=?, zkteco_required=?, gecikme_apply=?, maas_cerime_apply=? WHERE user_id=?');
            $st->bind_param('dsdssssdddiiii', $ay, $ve, $gs, $iseV, $cxV, $b1, $b2, $gl, $el, $ee, $zk, $ga, $ak, $u); $ok = $st->execute(); $st->close(); $r = $ok ? [true, 'Parametrlər saxlandı.'] : [false, 'Saxlanmadı: ' . $conn->error];
        } elseif ($a === 'pay_add' && $u > 0) {
            $m = $n('mebleg'); $d = $dt('tarix') ?: date('Y-m-d'); $q = $f('qeyd'); if ($m == 0.0) $r = [false, 'Məbləği yazın.']; else { $q = 'Maaş ödənişi (əl ilə)' . ($q !== '' ? ' — ' . $q : ''); $tv = $d . ' ' . ($d === date('Y-m-d') ? date('H:i:s') : '12:00:00'); $st = $conn->prepare('INSERT INTO isci_odenisleri (user_id, mebleg, qeyd, tarix) VALUES (?,?,?,?)'); $st->bind_param('idss', $u, $m, $q, $tv); $st->execute(); $st->close(); $r = [true, 'Ödəniş əlavə olundu: ' . mz_money($m) . ' ₼']; }
        } elseif ($a === 'pay_del' && $u > 0) { $conn->query('DELETE FROM isci_odenisleri WHERE id=' . (int)($_POST['pid'] ?? 0) . " AND user_id=$u"); $r = [true, 'Ödəniş silindi.'];
        } elseif ($a === 'icaze' && $u > 0) { $d = $dt('tarix'); $h = max(0.0, min(24.0, $n('saat'))); $q = $f('qeyd');
            if ($d === '') $r = [false, 'Tarix səhvdir.']; elseif ($h <= 0) { $st = $conn->prepare('DELETE FROM isci_icaze_saat WHERE user_id=? AND tarix=?'); $st->bind_param('is', $u, $d); $st->execute(); $st->close(); $r = [true, 'İcazə silindi.']; }
            else { $st = $conn->prepare('INSERT INTO isci_icaze_saat (user_id, tarix, saat, qeyd) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE saat=VALUES(saat), qeyd=VALUES(qeyd)'); $st->bind_param('isds', $u, $d, $h, $q); $st->execute(); $st->close(); $r = [true, 'İcazə saxlandı: ' . $h . ' saat.']; }
        } elseif ($a === 'hol') { $d = $dt('tarix'); if ($d === '') $r = [false, 'Tarix səhvdir.']; elseif ((int)($_POST['v'] ?? 1)) { $q = $f('qeyd'); $st = $conn->prepare('INSERT INTO isci_bayram_gunleri (tarix, qeyd) VALUES (?,?) ON DUPLICATE KEY UPDATE qeyd=VALUES(qeyd)'); $st->bind_param('ss', $d, $q); $st->execute(); $st->close(); $r = [true, 'Bayram günü kimi qeyd olundu (bütün işçilər üçün).']; } else { $st = $conn->prepare('DELETE FROM isci_bayram_gunleri WHERE tarix=?'); $st->bind_param('s', $d); $st->execute(); $st->close(); $r = [true, 'Bayram qeydi silindi.']; }
        } elseif ($a === 'sun') { $d = $dt('tarix'); $v = (int)($_POST['v'] ?? 0) ? 1 : 0; if ($d === '') $r = [false, 'Tarix səhvdir.']; elseif ($v) { $st = $conn->prepare('INSERT INTO isci_is_gunu_override (tarix, is_is_gunu) VALUES (?,1) ON DUPLICATE KEY UPDATE is_is_gunu=1'); $st->bind_param('s', $d); $st->execute(); $st->close(); $r = [true, 'Bu bazar iş günü kimi qeyd olundu (bütün işçilər üçün).']; } else { $st = $conn->prepare('DELETE FROM isci_is_gunu_override WHERE tarix=?'); $st->bind_param('s', $d); $st->execute(); $st->close(); $r = [true, 'Bazar yenidən istirahət günüdür.']; }
        } elseif ($a === 'raise_add' && $u > 0) {
            $d = $dt('tarix'); $new = $n('new_maas'); $q = $f('qeyd'); if ($d === '' || $new <= 0) $r = [false, 'Tarix və yeni maaşı yazın.'];
            else { $p = mz_params($conn, $u); $ch = d_rows($conn, "SELECT tarix_from, old_maas, new_maas FROM isci_maas_deyisiklikleri WHERE user_id=$u AND tarix_from < '$d' ORDER BY tarix_from"); $old = $ch ? (float)end($ch)['new_maas'] : (float)$p['ayliq']; $art = $new - $old;
                $st = $conn->prepare('INSERT INTO isci_maas_deyisiklikleri (user_id, tarix_from, old_maas, artim, new_maas, qeyd) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE old_maas=VALUES(old_maas), artim=VALUES(artim), new_maas=VALUES(new_maas), qeyd=VALUES(qeyd)'); $st->bind_param('isddds', $u, $d, $old, $art, $new, $q); $st->execute(); $st->close();
                if ($d <= date('Y-m-d')) { $st = $conn->prepare('UPDATE isci_maas SET ayliq_maas=? WHERE user_id=?'); $st->bind_param('di', $new, $u); $st->execute(); $st->close(); } $r = [true, 'Maaş dəyişikliyi qeyd olundu: ' . mz_money($old) . ' → ' . mz_money($new)]; }
        } elseif ($a === 'raise_del' && $u > 0) { $conn->query('DELETE FROM isci_maas_deyisiklikleri WHERE id=' . (int)($_POST['rid'] ?? 0) . " AND user_id=$u"); $r = [true, 'Dəyişiklik silindi (cari maaşı «Parametrlər»də yoxlayın).'];
        } elseif ($a === 'open_set' && $u > 0) { $m = $n('mebleg'); $b1 = $ym . '-01'; $st = $conn->prepare('INSERT INTO isci_baslangic_alacaq (user_id, basla, mebleg) VALUES (?,?,?) ON DUPLICATE KEY UPDATE mebleg=VALUES(mebleg)'); $st->bind_param('isd', $u, $b1, $m); $st->execute(); $st->close(); $r = [true, 'Açılış qalığı saxlandı.'];
        } elseif ($a === 'open_carry' && $u > 0) { $pc = mz_calc($conn, $u, $prevYm); $m = round((float)$pc['s']['qaliq'], 2); $b1 = $ym . '-01'; $st = $conn->prepare('INSERT INTO isci_baslangic_alacaq (user_id, basla, mebleg) VALUES (?,?,?) ON DUPLICATE KEY UPDATE mebleg=VALUES(mebleg)'); $st->bind_param('isd', $u, $b1, $m); $st->execute(); $st->close(); $r = [true, 'Əvvəlki ayın qalığı köçürüldü: ' . mz_money($m) . ' ₼'];
        } elseif ($a === 'new_worker') { $u2 = (int)($_POST['uid'] ?? 0); $ay = $n('ayliq'); if ($u2 <= 0 || $ay <= 0) $r = [false, 'İşçi və aylıq maaşı seçin.']; else { $conn->query("DELETE FROM isci_maas WHERE user_id=$u2 AND ayliq_maas=0"); $ex = d_one($conn, "SELECT id FROM isci_maas WHERE user_id=$u2"); if ($ex) $r = [false, 'Bu işçi artıq siyahıdadır.']; else { $st = $conn->prepare('INSERT INTO isci_maas (user_id, ayliq_maas, vezife, gunluk_saat, is_baslama, is_bitme) VALUES (?,?,?,8.5,\'09:00:00\',\'18:00:00\')'); $vz = $f('vezife'); $st->bind_param('ids', $u2, $ay, $vz); $st->execute(); $st->close(); $r = [true, 'İşçi maaş siyahısına əlavə olundu.']; } }
        }
    }
    $_SESSION['mz_flash'] = $r; header('Location: ' . $back); exit;
}

$cal = mz_calendar($conn, $ym); axca_layout_start('İşçi maaşları', 'maas');
$nav = '<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-left:auto"><a class="btn ghost" href="?' . ($uid ? 'u=' . $uid . '&' : '') . 'ay=' . $prevYm . '">←</a><b style="min-width:130px;text-align:center">' . $aylar[(int)substr($ym, 5, 2)] . ' ' . substr($ym, 0, 4) . '</b><a class="btn ghost" href="?' . ($uid ? 'u=' . $uid . '&' : '') . 'ay=' . $nextYm . '">→</a><input class="inp" type="month" value="' . $ym . '" style="width:auto" onchange="location.href=\'?' . ($uid ? 'u=' . $uid . '&' : '') . 'ay=\'+this.value"><a class="btn ghost" href="davamiyyet.php">🕘 Giriş-Çıxış</a></div>';
$flash = $msg ? '<div class="warn" style="margin-top:12px;' . ($msg[0] ? 'background:#e8f7ee;color:#116b35;border-color:#9ad3b0' : 'background:#fdecea;color:#7f1d1d;border-color:#f5b5b0') . '">' . axca_h($msg[1]) . '</div>' : '';
$csrf = '<input type="hidden" name="csrf" value="' . axca_h(axca_csrf()) . '">';
?>
<style>.mzk{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin-top:12px}.mzk .card{padding:12px 14px}.mzk .l{font-size:12px;color:#64748b;text-transform:uppercase;letter-spacing:.4px}.mzk .v{font-size:22px;font-weight:800;margin-top:2px}.neg{color:#b91c1c}.mz-m{font-size:11px;font-weight:400;color:#b46a6a}.mzbig td,.mzbig th{white-space:nowrap}.mzbig td.n{font-variant-numeric:tabular-nums}.pos{color:#15803d}.mz-nw td{background:#f8fafc;color:#94a3b8}.mz-hol td{background:#fffbeb}.mz-sun td{background:#f8fafc}.mzd summary{cursor:pointer;color:var(--accent,#257de0);white-space:nowrap}.mzp{position:absolute;right:16px;z-index:6;background:#fff;border:1px solid #e5e7eb;border-radius:12px;box-shadow:0 10px 30px rgba(0,0,0,.15);padding:12px;min-width:290px;text-align:left}.fg label{display:flex;flex-direction:column;gap:3px;font-size:12px;color:#555}.fg .inp,.fg select{width:100%;box-sizing:border-box}</style>
<?php
if ($uid <= 0) {
    $workers = mz_workers($conn, $ym); $tot = ['q' => 0.0, 'o' => 0.0, 'qal' => 0.0, 'ay' => 0.0]; $res = [];
    foreach ($workers as $id => $w) { $c = mz_calc($conn, $id, $ym, $cal); if (!$c['p']['var'] && !$c['s']['qazanilan'] && !$c['s']['odenilen']) continue; $res[$id] = $c + ['u' => $w]; $tot['q'] += $c['s']['qazanilan']; $tot['o'] += $c['s']['odenilen']; $tot['qal'] += $c['s']['qaliq']; $tot['ay'] += $c['s']['ayliq']; }
    $other = d_rows($conn, 'SELECT id, login FROM users WHERE id NOT IN (SELECT user_id FROM isci_maas) ORDER BY login');
    ?>
<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><h1 style="margin:0">İşçi maaşları</h1><?= $nav ?></div><?= $flash ?>
<div class="mzk">
  <div class="card"><div class="l">Aylıq maaş fondu</div><div class="v"><?= mz_money($tot['ay']) ?> ₼</div></div>
  <div class="card"><div class="l">Hesablanıb (bu günə)</div><div class="v"><?= mz_money($tot['q']) ?> ₼</div></div>
  <div class="card"><div class="l">Ödənilib</div><div class="v pos"><?= mz_money($tot['o']) ?> ₼</div></div>
  <div class="card"><div class="l">Qalıq (borc)</div><div class="v <?= $tot['qal'] > 0.005 ? 'neg' : '' ?>"><?= mz_money($tot['qal']) ?> ₼</div></div>
</div>
<section class="card" style="margin-top:12px;padding:0"><div class="scroll"><table class="rt"><thead><tr><th>İşçi</th><th class="n">Aylıq</th><th class="n">Gəlib / yox</th><th class="n">Gecikmə</th><th class="n">Çatışma</th><th class="n">Artıq saat</th><th class="n">İcazə ₼</th><th class="n">Hesablanıb</th><th class="n">Açılış</th><th class="n">Ödənilib</th><th class="n">Qalıq</th></tr></thead><tbody>
<?php foreach ($res as $id => $c): $s = $c['s']; ?>
<tr style="cursor:pointer" onclick="location.href='maas.php?u=<?= $id ?>&ay=<?= $ym ?>'"><td data-l="İşçi"><a href="maas.php?u=<?= $id ?>&ay=<?= $ym ?>"><b><?= axca_h($c['u']['login']) ?></b></a><?= $c['p']['vezife'] !== '' ? '<br><small class="muted">' . axca_h($c['p']['vezife']) . '</small>' : '' ?><?= $c['p']['aktiv'] === 0 ? ' <span class="pill" style="background:#e5e7eb;color:#475569">passiv</span>' : '' ?></td>
<td class="n" data-l="Aylıq"><?= mz_money($s['ayliq']) ?></td><td class="n" data-l="Gəlib"><b><?= $s['gelen'] ?></b> / <span class="<?= $s['gelmeyen'] ? 'neg' : '' ?>"><?= $s['gelmeyen'] ?></span></td>
<td class="n" data-l="Gecikmə"><?= $s['gecikme_sec'] > 0 ? mz_hm($s['gecikme_sec']) : '—' ?></td><td class="n" data-l="Çatışma"><?= $s['gelmeme_sec'] > 0 ? mz_hm($s['gelmeme_sec']) . ($s['gelmeme_pul'] > 0 ? '<br><small class="neg">−' . mz_money($s['gelmeme_pul']) . '</small>' : '') : '—' ?></td>
<td class="n" data-l="Artıq"><?= $s['artiq_sec'] > 0 ? mz_hm($s['artiq_sec']) . '<br><small class="pos">+' . mz_money($s['artiq_pul']) . '</small>' : '—' ?></td><td class="n" data-l="İcazə"><?= $s['icaze_pul'] > 0 ? '−' . mz_money($s['icaze_pul']) : '—' ?></td>
<td class="n" data-l="Hesablanıb"><b><?= mz_money($s['qazanilan']) ?></b></td><td class="n" data-l="Açılış"><?= $s['acilis'] != 0.0 ? mz_money($s['acilis']) : '—' ?></td><td class="n" data-l="Ödənilib"><?= $s['odenilen'] > 0 ? mz_money($s['odenilen']) : '—' ?></td>
<td class="n" data-l="Qalıq"><b class="<?= $s['qaliq'] > 0.005 ? 'neg' : 'pos' ?>"><?= mz_money($s['qaliq']) ?></b></td></tr>
<?php endforeach; if (!$res): ?><tr><td colspan="11" class="muted" style="padding:16px">Maaşı təyin olunmuş işçi yoxdur. Aşağıdan əlavə edin.</td></tr><?php endif; ?></tbody></table></div></section>
<?php if ($other): ?><section class="card" style="margin-top:12px"><h3 style="margin-top:0">+ İşçini maaş siyahısına əlavə et</h3><form method="post" class="fg" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:8px;align-items:end"><?= $csrf ?><input type="hidden" name="act" value="new_worker">
  <label>İşçi<select class="inp" name="uid"><?php foreach ($other as $o): ?><option value="<?= (int)$o['id'] ?>"><?= axca_h($o['login']) ?></option><?php endforeach; ?></select></label><label>Aylıq maaş ₼<input class="inp" name="ayliq" required></label><label>Vəzifə<input class="inp" name="vezife"></label><button class="btn" type="submit">Əlavə et</button></form></section><?php endif; ?>
<section class="card" style="margin-top:12px"><h3 style="margin-top:0">Qayda qısa izahı</h3><div class="muted" style="line-height:1.6">Günlük maaş = aylıq ÷ iş günü sayı (ayın günləri − bazarlar). Ayda <b>1 saat</b> gecikmə/çatışma güzəştlidir, sonrası günlük maaşdan çıxılır, üstəlik gəlməmə saatına 0,5 ₼ cərimə. İş bitəndən 1 saat sonra qalan hər saat <b>əmsalla</b> (adətən 2x) artıq saat kimi ödənilir. Bayram və bazar günü işləyənə bütün işlədiyi saat artıq saat kimi yazılır. İcazə saatları gəlməmə sayılmır, amma maaşdan çıxılır.</div></section>
<?php
} else {
    $user = d_one($conn, "SELECT id, login, rol FROM users WHERE id=$uid LIMIT 1");
    if (!$user) { echo '<div class="card">İşçi tapılmadı. <a href="maas.php">← Siyahı</a></div>'; axca_layout_end(); exit; }
    $c = mz_calc($conn, $uid, $ym, $cal); $s = $c['s']; $p = $c['p']; $days = $c['days']; $pays = []; foreach ($days as $dd) foreach ($dd['pays'] as $x) $pays[] = $x + ['d' => $dd['d']];
    ?>
<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><a class="btn ghost" href="maas.php?ay=<?= $ym ?>">←</a><h1 style="margin:0"><?= axca_h($user['login']) ?></h1><span class="muted"><?= axca_h($p['vezife']) ?></span><?= $nav ?></div><?= $flash ?>
<div class="mzk">
  <div class="card"><div class="l">Aylıq maaş</div><div class="v"><?= mz_money($s['ayliq']) ?> ₼</div><small class="muted">gün: <?= mz_money($s['gunluk']) ?> · saat: <?= number_format($s['saatliq'], 3) ?></small></div>
  <div class="card"><div class="l">Hesablanıb</div><div class="v"><?= mz_money($s['qazanilan']) ?> ₼</div><small class="muted"><?= $s['gelen'] ?> gün gəlib, <?= $s['gelmeyen'] ?> gün yox</small></div>
  <div class="card"><div class="l">Açılış qalığı</div><div class="v"><?= mz_money($s['acilis']) ?> ₼</div></div>
  <div class="card"><div class="l">Ödənilib</div><div class="v pos"><?= mz_money($s['odenilen']) ?> ₼</div></div>
  <div class="card" style="border-left:4px solid <?= $s['qaliq'] > 0.005 ? '#dc2626' : '#16a34a' ?>"><div class="l">Qalıq (verilməli)</div><div class="v <?= $s['qaliq'] > 0.005 ? 'neg' : 'pos' ?>"><?= mz_money($s['qaliq']) ?> ₼</div></div>
</div>
<div class="mzk" style="grid-template-columns:repeat(auto-fit,minmax(130px,1fr))">
  <div class="card"><div class="l">Gecikmə</div><div class="v" style="font-size:18px"><?= mz_hm($s['gecikme_sec']) ?></div></div><div class="card"><div class="l">Çatışma</div><div class="v" style="font-size:18px"><?= mz_hm($s['gelmeme_sec']) ?></div><small class="mz-m">cərimə −<?= mz_money($s['gelmeme_pul']) ?></small></div>
  <div class="card"><div class="l">Artıq saat</div><div class="v" style="font-size:18px"><?= mz_hm($s['artiq_sec']) ?></div><small class="pos">+<?= mz_money($s['artiq_pul']) ?> ₼</small></div><div class="card"><div class="l">İcazə çıxımı (−)</div><div class="v" style="font-size:18px"><?= mz_money($s['icaze_pul']) ?></div></div>
</div>
<section class="card" style="margin-top:12px;padding:0"><div class="scroll"><table class="rt mzbig"><thead><tr><th>Tarix</th><th>Gün</th><th>Status</th><th class="n">Günlük (base)</th><th>Giriş</th><th>Çıxış</th><th class="n">Gecikmə</th><th class="n">Cərimə (−)</th><th class="n">Gəlməmə (−0.5)</th><th class="n">Artıq</th><th class="n">Artıq (+)</th><th class="n">İcazə (s)</th><th class="n">İcazə çıxım (−)</th><th class="n">Günün yekunu</th><th class="n">Bu gün alınan</th><th class="n">Bu günə qədər alacaq</th><th>Qeyd</th><th></th></tr></thead><tbody>
<?php $cum = (float)$s['acilis'];
foreach ($days as $d):
    $live = !$d['future'] && !$d['inactive']; $cumShow = null;
    if ($live) { if ($d['final']) $cum += (float)$d['net'] - (float)$d['pay']; else $cum -= (float)$d['pay']; $cumShow = $cum; }
    $cls = $d['future'] || $d['inactive'] ? 'mz-nw' : ($d['hol'] ? 'mz-hol' : ($d['nonwork'] ? 'mz-sun' : ''));
    $noteArr = []; if ($d['holq'] !== '') $noteArr[] = $d['holq']; if ($d['src'] === 'manual') $noteArr[] = 'əl ilə düzəliş'; if ($d['icq'] !== '') $noteArr[] = 'İcazə: ' . $d['icq']; if ($d['ovq'] !== '') $noteArr[] = $d['ovq'];
    $mn = fn(float $v, int $dec = 2) => $v > 0 ? '<span class="mz-m">−' . number_format($v, $dec, '.', '') . '</span>' : '';
?>
<tr class="<?= $cls ?>"><td data-l="Tarix"><?= axca_h($d['d']) ?></td><td data-l="Gün"><?= $gunlar[$d['w']] ?></td><td data-l="Status"><?= axca_h($d['status']) ?></td>
<td class="n" data-l="Günlük"><?= $d['net'] === null ? '' : number_format($d['base'], 2, '.', '') ?></td>
<td class="n" data-l="Giriş"><?= $d['ilk'] ?></td><td class="n" data-l="Çıxış"><?= $d['son'] ?></td>
<td class="n" data-l="Gecikmə"><?= $d['gec_sec'] > 0 ? mz_hms($d['gec_sec']) : '' ?></td>
<td class="n" data-l="Cərimə"><?= $mn((float)$d['gec_pul'], 3) ?></td><td class="n" data-l="Gəlməmə"><?= $mn((float)$d['gel_pul'], 3) ?></td>
<td class="n" data-l="Artıq"><?= $d['art_sec'] > 0 ? mz_hms($d['art_sec']) : '' ?></td><td class="n" data-l="Artıq +"><?= $d['art_pul'] > 0 ? '<span class="pos">+' . number_format($d['art_pul'], 2, '.', '') . '</span>' : '' ?></td>
<td class="n" data-l="İcazə"><?= $d['ic'] > 0 ? number_format($d['ic'], 2, '.', '') : '' ?></td><td class="n" data-l="İcazə çıxım"><?= $mn((float)$d['ic_pul']) ?></td>
<td class="n" data-l="Yekun"><?php if ($d['net'] !== null): ?><?= $d['net'] < 0 ? '<span class="mz-m">−' . number_format(-$d['net'], 2, '.', '') . '</span>' : number_format($d['net'], 2, '.', '') ?><?php endif; ?></td>
<td class="n" data-l="Alınan"><?= $live && $d['pay'] != 0.0 ? '<span class="pos">' . number_format($d['pay'], 2, '.', '') . '</span>' : '' ?></td>
<td class="n" data-l="Alacaq"><?php if ($cumShow !== null): ?><?= $cumShow < 0 ? '<span class="mz-m">−' . number_format(-$cumShow, 2, '.', '') . '</span>' : number_format($cumShow, 2, '.', '') ?><?php endif; ?></td>
<td data-l="Qeyd"><small class="muted"><?= axca_h(implode(' | ', $noteArr)) ?></small></td>
<td><?php if (!$d['future'] && !$d['inactive'] || true): ?><details class="mzd"><summary>⋯</summary><div class="mzp">
  <form method="post" class="fg" style="display:flex;gap:6px;flex-wrap:wrap;align-items:end"><?= $csrf ?><input type="hidden" name="act" value="pay_add"><input type="hidden" name="u" value="<?= $uid ?>"><input type="hidden" name="tarix" value="<?= $d['d'] ?>"><b style="width:100%">💵 Ödəniş (<?= (int)substr($d['d'], 8, 2) ?>-i)</b><input class="inp" name="mebleg" placeholder="Məbləğ ₼" style="width:110px" required><input class="inp" name="qeyd" placeholder="Qeyd" style="flex:1;min-width:90px"><button class="btn" type="submit">Əlavə et</button></form>
  <form method="post" class="fg" style="display:flex;gap:6px;flex-wrap:wrap;margin-top:8px;align-items:end"><?= $csrf ?><input type="hidden" name="act" value="icaze"><input type="hidden" name="u" value="<?= $uid ?>"><input type="hidden" name="tarix" value="<?= $d['d'] ?>"><b style="width:100%">🕑 İcazə saatı (0 = sil)</b><input class="inp" name="saat" value="<?= $d['ic'] ?: '' ?>" placeholder="saat" style="width:80px"><input class="inp" name="qeyd" value="<?= axca_h($d['icq']) ?>" placeholder="Qeyd" style="flex:1;min-width:90px"><button class="btn ghost" type="submit">Saxla</button></form>
  <div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:8px"><a class="btn ghost" href="davamiyyet.php?d=<?= $d['d'] ?>">✎ Giriş/çıxış düzəlt</a>
  <form method="post" style="display:inline"><?= $csrf ?><input type="hidden" name="act" value="hol"><input type="hidden" name="tarix" value="<?= $d['d'] ?>"><input type="hidden" name="v" value="<?= $d['hol'] ? 0 : 1 ?>"><?php if (!$d['hol']): ?><input class="inp" name="qeyd" placeholder="Bayram adı" style="width:120px"><?php endif; ?><button class="btn ghost" type="submit"><?= $d['hol'] ? '🎉 Bayramı sil' : '🎉 Bayram et' ?></button></form>
  <?php if ($d['w'] === 0): ?><form method="post" style="display:inline"><?= $csrf ?><input type="hidden" name="act" value="sun"><input type="hidden" name="tarix" value="<?= $d['d'] ?>"><input type="hidden" name="v" value="<?= $d['ovv'] === 1 ? 0 : 1 ?>"><button class="btn ghost" type="submit"><?= $d['ovv'] === 1 ? 'Bazarı istirahət et' : 'Bazarı iş günü et' ?></button></form><?php endif; ?></div>
</div></details><?php endif; ?></td></tr>
<?php endforeach; ?></tbody></table></div></section>

<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:12px;margin-top:12px;align-items:start">
<section class="card"><h3 style="margin-top:0">Ödənişlər (<?= $aylar[(int)substr($ym, 5, 2)] ?>)</h3>
  <?php foreach ($pays as $x): ?><div style="display:flex;gap:8px;align-items:center;padding:5px 0;border-top:1px solid #e5e7eb"><span class="muted" style="min-width:48px"><?= axca_h(substr($x['d'], 8, 2) . '.' . substr($x['d'], 5, 2)) ?></span><b class="pos"><?= mz_money((float)$x['mebleg']) ?> ₼</b><small class="muted" style="flex:1"><?= axca_h(trim(preg_replace('/^Maaş ödənişi \(əl ilə\)\s*—?\s*/u', '', (string)$x['qeyd']))) ?></small>
    <form method="post" onsubmit="return confirm('Ödəniş silinsin?')"><?= $csrf ?><input type="hidden" name="act" value="pay_del"><input type="hidden" name="u" value="<?= $uid ?>"><input type="hidden" name="pid" value="<?= (int)$x['id'] ?>"><button class="btn ghost" type="submit">🗑</button></form></div><?php endforeach; ?>
  <?php if (!$pays): ?><div class="muted">Bu ay ödəniş yoxdur. Gün sətrindəki «⋯» menyusundan əlavə edin.</div><?php endif; ?>
  <form method="post" class="fg" style="display:flex;gap:6px;flex-wrap:wrap;margin-top:10px;align-items:end"><?= $csrf ?><input type="hidden" name="act" value="pay_add"><input type="hidden" name="u" value="<?= $uid ?>"><input class="inp" type="date" name="tarix" value="<?= $ym === date('Y-m') ? date('Y-m-d') : $ym . '-01' ?>" style="width:auto"><input class="inp" name="mebleg" placeholder="Məbləğ ₼" style="width:110px" required><input class="inp" name="qeyd" placeholder="Qeyd" style="flex:1;min-width:90px"><button class="btn" type="submit">+ Ödəniş</button></form>
  <hr style="margin:14px 0;border:0;border-top:1px solid #e5e7eb"><b>Açılış qalığı</b> <small class="muted">(əvvəlki aydan keçən borc/avans)</small>
  <form method="post" style="display:flex;gap:6px;flex-wrap:wrap;margin-top:6px"><?= $csrf ?><input type="hidden" name="act" value="open_set"><input type="hidden" name="u" value="<?= $uid ?>"><input class="inp" name="mebleg" value="<?= axca_h((string)$s['acilis']) ?>" style="width:120px"><button class="btn ghost" type="submit">Saxla</button></form>
  <form method="post" style="margin-top:6px"><?= $csrf ?><input type="hidden" name="act" value="open_carry"><input type="hidden" name="u" value="<?= $uid ?>"><button class="btn ghost" type="submit" onclick="return confirm('Əvvəlki ayın qalığı açılış kimi yazılsın?')">⇢ Əvvəlki ayın qalığını köçür</button></form>
</section>
<section class="card"><h3 style="margin-top:0">Maaş artımı / dəyişikliyi</h3>
  <?php foreach ($s['changes'] as $x): ?><div style="display:flex;gap:8px;align-items:center;padding:5px 0;border-top:1px solid #e5e7eb"><span class="muted"><?= axca_h((string)$x['tarix_from']) ?></span><span><?= mz_money((float)$x['old_maas']) ?> → <b><?= mz_money((float)$x['new_maas']) ?></b></span><small class="muted" style="flex:1"><?= axca_h((string)$x['qeyd']) ?></small></div><?php endforeach; ?>
  <?php if (!$s['changes']): ?><div class="muted">Dəyişiklik yoxdur.</div><?php endif; ?>
  <form method="post" class="fg" style="display:flex;gap:6px;flex-wrap:wrap;margin-top:10px;align-items:end"><?= $csrf ?><input type="hidden" name="act" value="raise_add"><input type="hidden" name="u" value="<?= $uid ?>"><label>Tarixdən<input class="inp" type="date" name="tarix" value="<?= $ym ?>-01"></label><label>Yeni aylıq ₼<input class="inp" name="new_maas" required style="width:110px"></label><label style="flex:1">Qeyd<input class="inp" name="qeyd"></label><button class="btn" type="submit">Yadda saxla</button></form></section>
</div>
<section class="card" style="margin-top:12px"><h3 style="margin-top:0">İşçi parametrləri</h3>
  <form method="post" class="fg" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:8px;align-items:end"><?= $csrf ?><input type="hidden" name="act" value="params"><input type="hidden" name="u" value="<?= $uid ?>">
    <label>Aylıq maaş ₼<input class="inp" name="ayliq" value="<?= axca_h((string)$p['ayliq']) ?>"></label><label>Vəzifə<input class="inp" name="vezife" value="<?= axca_h($p['vezife']) ?>"></label>
    <label>Günlük norma (saat)<input class="inp" name="gunluk_saat" value="<?= axca_h((string)$p['gunluk_saat']) ?>"></label><label>İş başlama<input class="inp" type="time" name="baslama" value="<?= axca_h(substr($p['baslama'], 0, 5)) ?>"></label><label>İş bitmə<input class="inp" type="time" name="bitme" value="<?= axca_h(substr($p['bitme'], 0, 5)) ?>"></label>
    <label>İşə qəbul tarixi<input class="inp" type="date" name="ise" value="<?= axca_h($p['ise']) ?>"></label><label>İşdən çıxış tarixi<input class="inp" type="date" name="cixis_tarixi" value="<?= axca_h($p['cixis_tarixi']) ?>"></label>
    <label>Aylıq güzəşt (saat)<input class="inp" name="grace" value="<?= axca_h((string)$p['grace']) ?>"></label><label>Artıq saat limiti (saat)<input class="inp" name="e_limit" value="<?= axca_h((string)$p['e_limit']) ?>"></label><label>Artıq saat əmsalı<input class="inp" name="e_emsal" value="<?= axca_h((string)$p['e_emsal']) ?>"></label>
    <label>Giriş-çıxış (ZKTeco) məcburidir<select class="inp" name="zk"><option value="1" <?= $p['zk'] ? 'selected' : '' ?>>Bəli</option><option value="0" <?= !$p['zk'] ? 'selected' : '' ?>>Xeyr (avtomatik)</option></select></label>
    <label>Gecikmə cəriməsi<select class="inp" name="gec_apply"><option value="1" <?= $p['gec_apply'] ? 'selected' : '' ?>>Tətbiq olunsun</option><option value="0" <?= !$p['gec_apply'] ? 'selected' : '' ?>>Olunmasın</option></select></label>
    <label>Maaş hesablanması<select class="inp" name="aktiv"><option value="1" <?= $p['aktiv'] ? 'selected' : '' ?>>Aktiv</option><option value="0" <?= !$p['aktiv'] ? 'selected' : '' ?>>Passiv</option></select></label><button class="btn" type="submit">Parametrləri saxla</button></form></section>
<?php }
axca_layout_end();
