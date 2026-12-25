<?php
/** anbar_tesdiq.php - anbarçının göndərdiyi əməliyyatların təsdiqi və təsdiq qaydaları. Giriş: admin və «Anbar təsdiqi» rolu. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_login();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/anbar_qr_lib.php';
$P = iz_require($conn, 'redirect', 'tesdiq'); an_q_ensure($conn); iz_ensure($conn); $uid = (int)$_SESSION['user_id'];
$msg = $_SESSION['iz_flash'] ?? null; unset($_SESSION['iz_flash']);
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $a = (string)($_POST['act'] ?? ''); $r = [false, 'Sessiya xətası, yenidən yoxlayın.'];
    if (axca_csrf_ok($_POST['csrf'] ?? '')) {
        if ($a === 'ok' || $a === 'redd') $r = iz_qerar($conn, (int)($_POST['id'] ?? 0), $a === 'ok', mb_substr(trim((string)($_POST['qeyd'] ?? '')), 0, 200), $uid);
        elseif ($a === 'hamisi') { $n = 0; $e = []; foreach (d_rows($conn, "SELECT id FROM anbar_tesdiq WHERE status='gozleyir' ORDER BY id") as $x) { $z = iz_qerar($conn, (int)$x['id'], true, '', $uid); $z[0] ? $n++ : $e[] = $z[1]; } $r = [!$e, $n . ' əməliyyat təsdiqləndi.' . ($e ? ' ' . implode(' ', $e) : '')]; }
        elseif ($a === 'ayar' && $P['admin']) { foreach (IZ_NOV as $k => $_) iz_ayar_yaz($conn, 't_' . $k, empty($_POST['t'][$k]) ? '0' : '1'); iz_ayar_yaz($conn, 'gec_gun', (string)max(0, min(60, (int)($_POST['gec_gun'] ?? 3)))); $r = [true, 'Qaydalar yadda saxlandı.']; }
        else $r = [false, 'Tanınmadı.'];
    }
    $_SESSION['iz_flash'] = $r; header('Location: anbar_tesdiq.php'); exit;
}
$W = d_rows($conn, "SELECT * FROM anbar_tesdiq WHERE status='gozleyir' ORDER BY id"); $T = d_rows($conn, "SELECT * FROM anbar_tesdiq WHERE status IN ('tesdiq','redd') ORDER BY qerar_at DESC LIMIT 40"); $cs = '<input type="hidden" name="csrf" value="' . axca_h(axca_csrf()) . '">';
$dt = fn($d) => date('d.m.Y H:i', strtotime((string)$d)); axca_layout_start('Anbar təsdiqləri', 'antesdiq'); an_nav('tesdiq'); ?>
<style>.iz{max-width:820px}.iz section{margin-top:14px}.iz-r{display:flex;gap:10px;align-items:center;flex-wrap:wrap;padding:14px 0;border-top:1px solid var(--border)}.iz-r>span:first-child{flex:1;min-width:220px}.iz small{color:var(--text2)}.iz form{margin:0;display:flex;gap:8px;flex-wrap:wrap}.iz-c{display:flex;gap:12px;align-items:center;padding:10px 0;border-top:1px solid var(--border)}.iz-c input[type=checkbox]{width:20px;height:20px;flex:0 0 auto}</style>
<div class="iz"><h1 style="margin:0">Anbar təsdiqləri</h1>
<?php if ($msg): ?><div class="warn" style="margin-top:12px;<?= $msg[0] ? 'background:#e8f7ee;color:#116b35;border-color:#9ad3b0' : 'background:#fdecea;color:#7f1d1d;border-color:#f5b5b0' ?>"><?= axca_h((string)$msg[1]) ?></div><?php endif; ?>
<section class="card"><div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><h3 style="margin:0">Gözləyir (<?= count($W) ?>)</h3><?php if (count($W) > 1): ?><form method="post" style="margin-left:auto" onsubmit="return confirm('<?= count($W) ?> əməliyyatın hamısı təsdiqlənsin?')"><?= $cs ?><button class="btn ghost" name="act" value="hamisi">Hamısını təsdiqlə</button></form><?php endif; ?></div>
<?php if (!$W): ?><p class="muted" style="margin:8px 0 0">Təsdiq gözləyən əməliyyat yoxdur.</p><?php endif; ?>
<?php foreach ($W as $r): ?><div class="iz-r"><span><b><?= axca_h($r['metn']) ?></b><br><small><?= axca_h(iz_ad($conn, (int)$r['user_id']) . ' · ' . $dt($r['tarix'])) ?><?php if ($r['acar'] !== ''): ?> · <a href="anbar_alis.php?s=<?= axca_h($r['acar']) ?>">Alışa bax</a><?php endif; ?></small></span>
<form method="post"><?= $cs ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn green" name="act" value="ok">✓ Təsdiqlə</button><button class="btn ghost" name="act" value="redd" onclick="const s=prompt('Rədd etməyin səbəbi (boş ola bilər)','');if(s===null)return false;this.form.qeyd.value=s">Rədd et</button><input type="hidden" name="qeyd"></form></div><?php endforeach; ?></section>
<?php if ($P['admin']): ?><section class="card"><details><summary style="cursor:pointer;font-weight:700">Qaydalar: anbarçının hansı işi təsdiq gözləsin</summary><form method="post" style="display:block;margin-top:8px"><?= $cs ?>
<?php foreach (IZ_NOV as $k => [$ad, $def]): ?><label class="iz-c"><input type="checkbox" name="t[<?= $k ?>]" value="1"<?= iz_ayar($conn, 't_' . $k, (string)$def) === '1' ? ' checked' : '' ?>><span><?= axca_h($ad) ?> <small>(standart: <?= $def ? 'təsdiqlə' : 'təsdiqsiz' ?>)</small></span></label><?php endforeach; ?>
<label class="iz-c"><input class="inp" type="number" min="0" max="60" name="gec_gun" value="<?= al_gec_gun($conn) ?>" style="width:76px"><span>gündən sonra gəlməyən mal «gecikir» sayılsın <small>(standart: 3, 0 = xatırlatma yoxdur)</small></span></label><button class="btn" name="act" value="ayar" style="margin-top:8px">Yadda saxla</button></form>
<p class="muted" style="margin:14px 0 0">İşçiyə icazə vermək: <a href="istifadeciler.php">İstifadəçilər</a> bölməsində ona <b>Anbarçı</b> (alış, etiket, qəbul, təhvil) və ya <b>Anbar təsdiqi</b> (bunlar + təsdiqləmək) rolunu seçin.</p></details></section><?php endif; ?>
<?php if ($T): ?><section class="card"><details><summary style="cursor:pointer;font-weight:700">Verilmiş qərarlar</summary><?php foreach ($T as $r): ?><div class="iz-r"><span><?= axca_h($r['metn']) ?><br><small><?= axca_h(iz_ad($conn, (int)$r['user_id']) . ' → ' . iz_ad($conn, (int)$r['qerar_uid']) . ' · ' . $dt($r['qerar_at']) . ($r['netice'] !== '' ? ' · ' . $r['netice'] : '')) ?></small></span><b style="color:var(--<?= $r['status'] === 'tesdiq' ? 'good' : 'bad' ?>)"><?= $r['status'] === 'tesdiq' ? 'Təsdiq' : 'Rədd' ?></b></div><?php endforeach; ?></details></section><?php endif; ?></div>
<?php axca_layout_end();
