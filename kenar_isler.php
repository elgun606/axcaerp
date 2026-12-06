<?php
/** kenar_isler.php - kənar (outsource) sifarişlərin siyahısı: status, WhatsApp-ı təkrar göndər, əl ilə "hazırdır". */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/kenar_lib.php';
kn_ensure($conn);
$flash = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $flash = [false, 'Sessiya yenilənib.'];
    else {
        $k = d_one($conn, 'SELECT * FROM kenar_is WHERE id=' . (int)($_POST['id'] ?? 0));
        if ($k && ($_POST['do'] ?? '') === 'tesdiq') {
            if ($k['status'] === 'gonderildi') { kn_confirm($conn, $k, null, (string)($_POST['tarix'] ?? '')); $flash = [true, 'Təchizatçı təsdiqi qeyd olundu, sürücüyə "götür" işi düşdü.']; }
            else $flash = [false, 'Artıq təsdiqlənib.'];
            $bk = (string)($_POST['back'] ?? '');
            if (preg_match('/^sifaris_bax\.php\?id=\d+$/', $bk)) { $_SESSION['tk_flash'] = $flash; header('Location: ' . $bk); exit; }
        }
        if ($k && ($_POST['do'] ?? '') === 'hazir') $flash = kn_ready($conn, $k, (string)($_SESSION['login'] ?? 'admin')) ? [true, 'Hazır kimi işarələndi, sürücüyə "götür" işi düşdü.'] : [false, 'Artıq hazır kimi işarələnib.'];
    }
}
/* təchizatçı üzrə xülasə: açıq iş və gecikən (təsdiq 2+, hazırlıq/götürmə 3+ gün) */
$lateDays = function (array $k): int {
    $b = $k['status'] === 'gonderildi' ? $k['created_at'] : ($k['status'] === 'hazir' ? $k['hazir_at'] : $k['tesdiq_at']);
    $lim = $k['status'] === 'gonderildi' ? 2 : 3;
    if (!$b || !in_array($k['status'], ['gonderildi', 'tesdiq', 'apar', 'hazir'], true)) return 0;
    $d = (int)floor((time() - strtotime((string)$b)) / 86400);
    return $d >= $lim ? $d : 0;
};
$tf = trim((string)($_GET['t'] ?? ''));
$sup = [];
foreach (d_rows($conn, "SELECT * FROM kenar_is WHERE status NOT IN ('qebul','legv')") as $k) {
    $n = trim((string)$k['tedarukcu']) !== '' ? (string)$k['tedarukcu'] : '— adsız —';
    $sup[$n]['acik'] = ($sup[$n]['acik'] ?? 0) + 1;
    if ($lateDays($k) > 0) $sup[$n]['gec'] = ($sup[$n]['gec'] ?? 0) + 1;
}
uasort($sup, fn($a, $b) => (($b['gec'] ?? 0) <=> ($a['gec'] ?? 0)) ?: ($b['acik'] <=> $a['acik']));
$rows = d_rows($conn, 'SELECT k.*, ' . (d_col($conn, 'sifarisler', 'sifaris_id') ? 's.sifaris_id' : 's.id') . ' AS kod FROM kenar_is k LEFT JOIN sifarisler s ON s.id=k.sifaris_id ' . ($tf !== '' ? "WHERE k.tedarukcu='" . $conn->real_escape_string($tf === '— adsız —' ? '' : $tf) . "' " : '') . 'ORDER BY (k.status IN (\'qebul\')) ASC, k.id DESC LIMIT 200');
$lbl = ['gonderildi' => ['Təsdiq gözləyir', '#fff1d6', '#8a5a00'], 'apar' => ['Sürücü detalları aparmalıdır', '#fff1d6', '#8a5a00'], 'tesdiq' => ['Hazırlanır', '#e0efff', '#1757ac'], 'hazir' => ['Hazırdır, sürücü gözlənilir', '#e8f7ee', '#116b35'], 'yolda' => ['Sürücü götürdü, yoldadır', '#e0efff', '#1757ac'], 'qebul' => ['Fabrikdədir', '#eceff3', '#5b6573']];
axca_layout_start('Kənar sifarişlər', 'kenar');
?>
<h1 style="margin:0 0 8px">Kənar sifarişlər</h1>
<div class="muted" style="font-size:14px;margin-bottom:12px">CNC, şüşə və membran təchizatçılara göndərilən sifarişlər. Yeni kənar sifariş, kateqoriyadakı "CNC hesabat", "Şüşə hesabat", "Membran hesabat" addımlarının hesabatından yaranır.</div>
<?php if ($flash): ?><div class="card" style="margin-bottom:12px"><b class="<?= $flash[0] ? 'msg-ok' : 'msg-err' ?>"><?= axca_h($flash[1]) ?></b></div><?php endif; ?>
<?php if ($sup): ?><div class="filters" style="margin-bottom:10px"><span class="muted" style="align-self:center">Təchizatçıda açıq işlər:</span>
<?php foreach ($sup as $nm => $x): ?><a class="chip <?= $tf === $nm ? 'on' : '' ?>" href="kenar_isler.php<?= $tf === $nm ? '' : '?t=' . urlencode($nm) ?>"><?= axca_h($nm) ?> <b><?= (int)$x['acik'] ?></b><?= !empty($x['gec']) ? ' <span style="color:#c0392b">· ' . (int)$x['gec'] . ' gecikir</span>' : '' ?></a><?php endforeach; ?></div><?php endif; ?>
<section class="card"><div class="scroll"><table class="rt" style="width:100%"><thead><tr><th>Sifariş</th><th>Növ</th><th>Təchizatçı</th><th>Status</th><th>Qiymət</th><th>Hazır olma</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $k): $L = $lbl[$k['status']] ?? [$k['status'], '#eee', '#333']; ?>
<tr><td data-l="Sifariş"><a href="sifaris_bax.php?id=<?= (int)$k['sifaris_id'] ?>"><b><?= axca_h($k['kod']) ?></b></a></td><td data-l="Növ"><?= axca_h(kn_types()[$k['tip']][0] ?? $k['tip']) ?></td>
<td data-l="Təchizatçı"><?= axca_h($k['tedarukcu']) ?><br><small class="muted"><?= axca_h($k['telefon']) ?></small></td>
<td data-l="Status"><span class="pill" style="background:<?= $L[1] ?>;color:<?= $L[2] ?>"><?= axca_h($L[0]) ?></span><?php if (($ld = $lateDays($k)) > 0): ?><br><small style="color:#c0392b;font-weight:600">⏰ <?= $ld ?> gündür gözlənilir</small><?php endif; ?><?= (int)$k['sexden_surucu'] ? '<br><small class="muted">sexdən sürücü ilə</small>' : '' ?></td>
<td data-l="Qiymət"><?= $k['qiymet'] !== null ? axca_h(d_money((float)$k['qiymet'])) : '—' ?></td><td data-l="Hazır olma"><?= axca_h($k['texmini_tarix'] ?: '—') ?></td>
<td style="white-space:nowrap"><a class="btn ghost" target="_blank" rel="noopener" href="<?= axca_h(kn_wa_url($conn, $k)) ?>" title="WhatsApp mesajını yenidən göndər"><i class="bi bi-whatsapp"></i></a>
<a class="btn ghost" target="_blank" rel="noopener" href="<?= axca_h(kn_link($k)) ?>" title="Təchizatçı səhifəsi"><i class="bi bi-box-arrow-up-right"></i></a>
<?php if ($k['status'] === 'gonderildi'): ?><form method="post" style="display:inline" onsubmit="return confirm('Təchizatçı təsdiqləmiş kimi qeyd olunsun? Sürücüyə götürmək işi düşəcək.')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="tesdiq"><input type="hidden" name="id" value="<?= (int)$k['id'] ?>"><button class="btn ghost sm" type="submit"><i class="bi bi-check2"></i> Təchizatçı təsdiqlədi</button></form> <?php endif; ?>
<?php if (in_array($k['status'], ['gonderildi', 'tesdiq'], true)): ?><form method="post" style="display:inline" onsubmit="return confirm('Hazır kimi işarələnsin? Sürücüyə götürmək işi düşəcək.')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="hazir"><input type="hidden" name="id" value="<?= (int)$k['id'] ?>"><button class="btn ghost" type="submit" title="Əl ilə hazırdır"><i class="bi bi-check2-circle"></i></button></form><?php endif; ?></td></tr>
<?php endforeach; if (!$rows): ?><tr><td colspan="7" class="muted">Hələ kənar sifariş yoxdur.</td></tr><?php endif; ?></tbody></table></div></section>
<?php axca_layout_end();
