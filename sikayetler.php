<?php
/** sikayetler.php - müştərinin bildirdiyi defekt/problem müraciətləri: baxış, cavab, status. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/orders_lib.php';
require_once __DIR__ . '/inc/sikayet_lib.php';
sk_ensure($conn); $login = (string)($_SESSION['login'] ?? ''); $ST = sk_statuses(); $TP = sk_types();
$id = (int)($_GET['id'] ?? ($_POST['id'] ?? 0)); $flash = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $id > 0) {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $flash = [false, 'Sessiya yenilənib.'];
    else {
        $stt = (string)($_POST['status'] ?? 'baxilir'); if (!isset($ST[$stt])) $stt = 'baxilir';
        $cv = mb_substr(trim((string)($_POST['cavab'] ?? '')), 0, 3000);
        $r0 = d_one($conn, 'SELECT * FROM sifaris_sikayet WHERE id=' . $id);
        if ($r0) {
            $q = $conn->prepare('UPDATE sifaris_sikayet SET status=?, cavab=?, user_login=?, updated_at=NOW() WHERE id=?'); $q->bind_param('sssi', $stt, $cv, $login, $id); $q->execute(); $q->close();
            if (!empty($_POST['bildir']) && ($cv !== '' || $stt !== $r0['status'])) cu_msg_add($conn, (string)$r0['tel9'], 'biz', 'Problem müraciətiniz üzrə: ' . $ST[$stt][0] . ($cv !== '' ? '. ' . $cv : ''), (int)$r0['sifaris_id'], $login);
            $flash = [true, 'Yadda saxlandı.' . (!empty($_POST['bildir']) ? ' Müştəriyə mesaj getdi.' : '')];
        }
    }
}
$f = (string)($_GET['f'] ?? 'acik');
$where = $f === 'hamisi' ? '1' : ($f === 'bagli' ? "k.status IN ('hell','redd')" : "k.status IN ('yeni','baxilir')");
$rows = d_rows($conn, "SELECT k.*, s.sifaris_id AS kod, s.musteri_adi, s.telefon FROM sifaris_sikayet k LEFT JOIN sifarisler s ON s.id=k.sifaris_id WHERE $where ORDER BY (k.status='yeni') DESC, k.id DESC LIMIT 300");
$cur = $id > 0 ? d_one($conn, "SELECT k.*, s.sifaris_id AS kod, s.musteri_adi, s.telefon FROM sifaris_sikayet k LEFT JOIN sifarisler s ON s.id=k.sifaris_id WHERE k.id=$id") : [];
axca_layout_start('Müştəri problemləri', 'sikayetler');
?>
<div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><h1 style="margin:0">Müştəri problemləri (defekt / reklamasiya)</h1>
<span style="margin-left:auto;display:flex;gap:6px"><?php foreach (['acik' => 'Açıq', 'bagli' => 'Bağlı', 'hamisi' => 'Hamısı'] as $k => $l): ?><a class="btn <?= $f === $k ? '' : 'ghost' ?>" href="sikayetler.php?f=<?= $k ?>"><?= $l ?></a><?php endforeach; ?></span></div>
<?php if ($flash): ?><div class="card" style="margin-top:10px"><b class="<?= $flash[0] ? 'msg-ok' : 'msg-err' ?>"><?= axca_h($flash[1]) ?></b></div><?php endif; ?>
<div style="display:grid;grid-template-columns:minmax(280px,380px) 1fr;gap:12px;margin-top:12px;align-items:start" class="skw">
<section class="card" style="padding:0"><?php if (!$rows): ?><div class="muted" style="padding:16px">Müraciət yoxdur.</div><?php endif; ?>
<?php foreach ($rows as $r): $s = $ST[$r['status']] ?? ['?', '#64748b']; ?>
<a href="sikayetler.php?f=<?= axca_h($f) ?>&id=<?= (int)$r['id'] ?>" style="display:block;padding:12px 14px;border-bottom:1px solid var(--border);text-decoration:none;color:inherit;<?= $id === (int)$r['id'] ? 'background:#e8f0fe' : '' ?>">
<div style="display:flex;gap:8px;align-items:center"><b><?= axca_h($r['kod'] ?? $r['sifaris_id']) ?></b><span class="pill" style="background:<?= $s[1] ?>;color:#fff;font-size:11px"><?= axca_h($s[0]) ?></span><small class="muted" style="margin-left:auto"><?= axca_h(substr((string)$r['created_at'], 5, 11)) ?></small></div>
<small class="muted"><?= axca_h($r['musteri_adi'] ?? '') ?> · <?= axca_h($TP[$r['novu']] ?? $r['novu']) ?></small></a><?php endforeach; ?></section>
<section class="card"><?php if (!$cur): ?><div class="muted">Detalına baxmaq üçün soldan seçin.</div><?php else: $imgs = json_decode((string)$cur['sekiller'], true) ?: []; ?>
<h3 style="margin-top:0">Sifariş <a href="sifaris_bax.php?id=<?= (int)$cur['sifaris_id'] ?>"><?= axca_h($cur['kod']) ?></a> · <?= axca_h($cur['musteri_adi'] ?? '') ?> <small class="muted"><?= axca_h($cur['telefon'] ?? '') ?></small></h3>
<div><b><?= axca_h($TP[$cur['novu']] ?? $cur['novu']) ?></b> <small class="muted">· <?= axca_h(substr((string)$cur['created_at'], 0, 16)) ?></small></div>
<div style="margin:8px 0;white-space:pre-wrap"><?= axca_h($cur['aciqlama']) ?></div>
<div style="display:flex;flex-wrap:wrap;gap:8px"><?php foreach ($imgs as $im): $u = 'uploads/sikayet/' . rawurlencode(basename((string)$im)); ?><a href="<?= axca_h($u) ?>" target="_blank" rel="noopener"><img src="<?= axca_h($u) ?>" alt="" loading="lazy" style="width:130px;height:130px;object-fit:cover;border-radius:10px;border:1px solid var(--border)"></a><?php endforeach; ?></div>
<form method="post" style="margin-top:14px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="id" value="<?= (int)$cur['id'] ?>">
<label class="muted">Status</label><select class="inp" name="status" style="margin-bottom:8px"><?php foreach ($ST as $k => $s): ?><option value="<?= $k ?>" <?= $cur['status'] === $k ? 'selected' : '' ?>><?= axca_h($s[0]) ?></option><?php endforeach; ?></select>
<label class="muted">Cavab / görülən iş</label><textarea class="inp" name="cavab" rows="3" style="width:100%"><?= axca_h($cur['cavab']) ?></textarea>
<label style="display:block;margin:8px 0"><input type="checkbox" name="bildir" value="1" checked> Müştəriyə hesabında mesaj göndər</label>
<button class="btn" type="submit">Saxla</button> <a class="btn ghost" href="musteri.php?k=<?= axca_h(preg_replace('/\D/', '', (string)$cur['tel9'])) ?>">Müştəri kartı</a></form>
<?php endif; ?></section></div><style>@media(max-width:800px){.skw{grid-template-columns:1fr!important}}</style>
<?php axca_layout_end();
