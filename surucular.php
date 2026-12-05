<?php
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/surucu_lib.php';

sc_ensure($conn);
$flash = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $flash = [false, 'Sessiya yenilənib, səhifəni yeniləyin.'];
    else {
        $id = (int)($_POST['id'] ?? 0);
        $ad = mb_substr(trim((string)($_POST['ad'] ?? '')), 0, 120);
        $tel = mb_substr(trim((string)($_POST['telefon'] ?? '')), 0, 40);
        $masin = mb_substr(trim((string)($_POST['masin'] ?? '')), 0, 80);
        $tip = ($_POST['haqq_tip'] ?? '') === 'faiz' ? 'faiz' : 'sabit';
        $val = max(0, o_float($_POST['haqq_deyer'] ?? 0));
        $uid = (int)($_POST['user_id'] ?? 0) ?: null;
        $aktiv = isset($_POST['aktiv']) ? 1 : 0;
        $qeyd = mb_substr(trim((string)($_POST['qeyd'] ?? '')), 0, 255);
        if ($ad === '') $flash = [false, 'Ad yazılmalıdır.'];
        elseif ($id > 0) {
            $st = $conn->prepare('UPDATE surucular SET ad=?, telefon=?, masin=?, haqq_tip=?, haqq_deyer=?, aktiv=?, qeyd=?, user_id=? WHERE id=?');
            $st->bind_param('ssssdisii', $ad, $tel, $masin, $tip, $val, $aktiv, $qeyd, $uid, $id); $st->execute(); $st->close();
            $flash = [true, 'Sürücü yeniləndi.'];
        } else {
            $st = $conn->prepare('INSERT INTO surucular (ad, telefon, masin, haqq_tip, haqq_deyer, aktiv, qeyd, user_id, created_at) VALUES (?,?,?,?,?,1,?,?,NOW())');
            $st->bind_param('ssssdsi', $ad, $tel, $masin, $tip, $val, $qeyd, $uid); $st->execute(); $st->close();
            $flash = [true, 'Sürücü əlavə olundu.'];
        }
    }
}
$drivers = sc_drivers($conn);
$bal = sc_balances($conn);
$owedToMe = 0; $iOwe = 0;
foreach ($bal as $b) { $v = $b['bal'] ?? 0; if ($v > 0) $owedToMe += $v; else $iOwe += -$v; }
$edit = (int)($_GET['edit'] ?? 0); $e = $drivers[$edit] ?? null;
$cnt = d_map($conn, "SELECT surucu_id, COUNT(*) AS n FROM catdirilma_setir WHERE status='catdi' AND bitme_vaxti >= '" . date('Y-m-01') . "' GROUP BY surucu_id");

axca_layout_start('Sürücülər', 'surucu');
?>
<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap"><h1 style="margin:0">Sürücülər</h1><a class="btn ghost" href="catdirilma.php"><i class="bi bi-box-seam"></i> Çatdırılma masası</a></div>
<div class="muted" style="margin:6px 0 12px;font-size:14px">Hər sürücü ilə hesab: verdiyim pul, yığdığı pul, satdığı mal, haqqı və qalıq borc. Qalıq müsbətdirsə sürücü bizə borcludur, mənfidirsə biz ona borcluyuq.</div>
<?php if ($flash): ?><div class="card" style="margin-bottom:12px"><b class="<?= $flash[0] ? 'msg-ok' : 'msg-err' ?>"><?= axca_h($flash[1]) ?></b></div><?php endif; ?>

<div class="kpis">
  <div class="card kpi"><div class="l">Sürücülər mənə borcludur</div><div class="v"><?= axca_h(d_money($owedToMe)) ?></div></div>
  <div class="card kpi"><div class="l">Mən sürücülərə borcluyam</div><div class="v"><?= axca_h(d_money($iOwe)) ?></div></div>
  <div class="card kpi"><div class="l">Aktiv sürücü</div><div class="v"><?= count(array_filter($drivers, fn($d) => (int)$d['aktiv'])) ?></div></div>
</div>

<div class="card scroll" style="margin-bottom:12px">
<?php if (!$drivers): ?><div class="empty">Hələ sürücü yoxdur. Aşağıdakı formadan əlavə edin.</div><?php else: ?>
<table class="rt" style="width:100%"><thead><tr><th>Sürücü</th><th>Haqq</th><th>Bu ay çatdırılma</th><th>Qalıq</th><th></th></tr></thead><tbody>
<?php foreach ($drivers as $d): $b = (float)($bal[(int)$d['id']]['bal'] ?? 0); [$tx, $cl] = sc_bal_text($b); ?>
<tr>
  <td data-l="Sürücü"><b><?= axca_h($d['ad']) ?></b> <?= (int)$d['aktiv'] ? '' : '<span class="tag alt">passiv</span>' ?><br><small class="muted"><?= axca_h(trim($d['telefon'] . ' ' . $d['masin'])) ?></small></td>
  <td data-l="Haqq"><?= $d['haqq_tip'] === 'faiz' ? axca_h(rtrim(rtrim(number_format((float)$d['haqq_deyer'], 2, '.', ''), '0'), '.')) . '%' : axca_h(d_money((float)$d['haqq_deyer'])) ?></td>
  <td data-l="Bu ay"><?= (int)($cnt[(int)$d['id']] ?? 0) ?></td>
  <td data-l="Qalıq"><b class="<?= $cl === 'bad' ? 'msg-err' : ($cl === 'good' ? 'msg-ok' : 'muted') ?>"><?= axca_h($tx) ?></b></td>
  <td><a class="btn" href="surucu.php?id=<?= (int)$d['id'] ?>"><i class="bi bi-journal-text"></i> Hesab</a> <a class="btn ghost" href="?edit=<?= (int)$d['id'] ?>#form"><i class="bi bi-pencil"></i></a></td>
</tr>
<?php endforeach; ?></tbody></table><?php endif; ?></div>

<form method="post" class="card" id="form" style="max-width:760px">
  <h3><?= $e ? 'Sürücünü redaktə et' : 'Yeni sürücü' ?></h3>
  <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="id" value="<?= (int)($e['id'] ?? 0) ?>">
  <div class="fgrid">
    <div><label class="muted">Ad soyad</label><input class="inp" style="width:100%" name="ad" required value="<?= axca_h($e['ad'] ?? '') ?>"></div>
    <div><label class="muted">Telefon</label><input class="inp" style="width:100%" name="telefon" value="<?= axca_h($e['telefon'] ?? '') ?>"></div>
    <div><label class="muted">Maşın / nömrə</label><input class="inp" style="width:100%" name="masin" value="<?= axca_h($e['masin'] ?? '') ?>"></div>
    <div><label class="muted">Haqq növü</label><select class="inp" style="width:100%" name="haqq_tip"><option value="sabit" <?= ($e['haqq_tip'] ?? 'sabit') === 'sabit' ? 'selected' : '' ?>>Hər çatdırılmaya sabit məbləğ (₼)</option><option value="faiz" <?= ($e['haqq_tip'] ?? '') === 'faiz' ? 'selected' : '' ?>>Sifariş məbləğinin faizi (%)</option></select></div>
    <div><label class="muted">Haqq dəyəri (₼ və ya %)</label><input class="inp" style="width:100%" type="number" step="0.01" min="0" name="haqq_deyer" value="<?= axca_h((string)($e['haqq_deyer'] ?? '0')) ?>"></div>
    <div><label class="muted">Sistem istifadəçisi (masada girən şəxs)</label><select class="inp" style="width:100%" name="user_id"><option value="0">— bağlanmayıb —</option><?php foreach (tk_users($conn) as $uid2 => $u2): ?><option value="<?= (int)$uid2 ?>" <?= (int)($e['user_id'] ?? 0) === (int)$uid2 ? 'selected' : '' ?>><?= axca_h($u2['login']) ?></option><?php endforeach; ?></select></div>
    <div><label class="muted">Qeyd</label><input class="inp" style="width:100%" name="qeyd" value="<?= axca_h($e['qeyd'] ?? '') ?>"></div>
  </div>
  <?php if ($e): ?><label style="display:block;margin-top:10px"><input type="checkbox" name="aktiv" <?= (int)$e['aktiv'] ? 'checked' : '' ?>> Aktivdir (təhvil siyahısında görünür)</label><?php endif; ?>
  <div style="margin-top:12px;display:flex;gap:8px"><button class="btn" type="submit"><i class="bi bi-check2"></i> Yadda saxla</button><?php if ($e): ?><a class="btn ghost" href="surucular.php">Ləğv et</a><?php endif; ?></div>
  <div class="muted" style="font-size:12px;margin-top:8px">Çatdırılma masasında giriş edən istifadəçi özü sürücü sayılır (ilk dəfə girəndə adı ilə avtomatik yaranır, haqqını burada qoyursunuz). Haqq təhvil zamanı avtomatik təklif olunur, çatdırılanda hər sifariş üçün dəyişə bilərsiniz.</div>
</form>
<?php axca_layout_end();
