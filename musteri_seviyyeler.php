<?php
/** musteri_seviyyeler.php - səviyyələr (sifariş sayına görə), endirim, hədiyyə və bal qaydası (yalnız admin). */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/musteri_lib.php';
if (!in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true)) { http_response_code(403); axca_layout_start('Səviyyələr', 'musteriler'); echo '<div class="card">Bu səhifə yalnız admin üçündür.</div>'; axca_layout_end(); exit; }
cu_ensure($conn); $flash = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $do = (string)($_POST['do'] ?? '');
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $flash = [false, 'Sessiya yenilənib.'];
    elseif ($do === 'save') {
        foreach ((array)($_POST['t'] ?? []) as $id => $r) {
            $id = (int)$id; $ad = mb_substr(trim((string)($r['ad'] ?? '')), 0, 60); $mn = max(1, (int)($r['min'] ?? 1)); $en = max(0, min(100, (float)str_replace(',', '.', (string)($r['endirim'] ?? 0))));
            $hd = mb_substr(trim((string)($r['hediyye'] ?? '')), 0, 255); $rg = preg_match('/^#[0-9a-fA-F]{6}$/', (string)($r['reng'] ?? '')) ? (string)$r['reng'] : '#64748b';
            if ($ad === '') continue;
            if (!empty($r['sil'])) { $conn->query("DELETE FROM musteri_seviye WHERE id=$id"); continue; }
            $st = $conn->prepare('UPDATE musteri_seviye SET ad=?, min_say=?, endirim=?, hediyye=?, reng=? WHERE id=?'); $st->bind_param('sidssi', $ad, $mn, $en, $hd, $rg, $id); $st->execute(); $st->close();
        }
        $nn = mb_substr(trim((string)($_POST['yeni_ad'] ?? '')), 0, 60);
        if ($nn !== '') { $mn = max(1, (int)($_POST['yeni_min'] ?? 1)); $en = max(0, min(100, (float)str_replace(',', '.', (string)($_POST['yeni_endirim'] ?? 0)))); $hd = mb_substr(trim((string)($_POST['yeni_hediyye'] ?? '')), 0, 255); $rg = '#7c3aed';
            $st = $conn->prepare('INSERT INTO musteri_seviye (ad, min_say, endirim, hediyye, reng) VALUES (?,?,?,?,?)'); $st->bind_param('sidss', $nn, $mn, $en, $hd, $rg); $st->execute(); $st->close(); }
        $n1 = max(0.01, (float)str_replace(',', '.', (string)($_POST['ball_nisbet'] ?? 10))); $n2 = max(0, (float)str_replace(',', '.', (string)($_POST['ball_deyer'] ?? 0.1)));
        $conn->query("REPLACE INTO musteri_ayar (k, v) VALUES ('ball_nisbet', '$n1'), ('ball_deyer', '$n2')");
        $flash = [true, 'Saxlandı. Müştərilərin səviyyəsi sifariş sayına görə avtomatik yenilənir.'];
    }
}
$tiers = cu_tiers($conn); $nis = cu_setting($conn, 'ball_nisbet', 10); $dey = cu_setting($conn, 'ball_deyer', 0.1);
axca_layout_start('Müştəri səviyyələri', 'musteriler');
?>
<h1 style="margin:0 0 6px">Müştəri səviyyələri, endirim və ballar</h1>
<div class="muted" style="font-size:14px;margin-bottom:12px">Müştəri neçənci sifarişi verirsə, o səviyyəyə düşür: "Min. sifariş" həddi çatanda səviyyə avtomatik qalxır. Endirim faizi və hədiyyə mətni müştəri kartında və yeni sifariş yaradanda təklif kimi görünür.</div>
<?php if ($flash): ?><div class="card" style="margin-bottom:12px"><b class="<?= $flash[0] ? 'msg-ok' : 'msg-err' ?>"><?= axca_h($flash[1]) ?></b></div><?php endif; ?>
<form method="post" class="card" style="max-width:980px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="save">
<div class="scroll"><table class="rt" style="width:100%"><thead><tr><th>Ad</th><th>Min. sifariş</th><th>Endirim %</th><th>Hədiyyə (mətn)</th><th>Rəng</th><th>Sil</th></tr></thead><tbody>
<?php foreach ($tiers as $t): $i = (int)$t['id']; ?><tr><td><input class="inp" name="t[<?= $i ?>][ad]" value="<?= axca_h($t['ad']) ?>"></td><td><input class="inp" type="number" min="1" style="width:80px" name="t[<?= $i ?>][min]" value="<?= (int)$t['min_say'] ?>"></td>
<td><input class="inp" style="width:80px" name="t[<?= $i ?>][endirim]" value="<?= axca_h(rtrim(rtrim(number_format((float)$t['endirim'], 2, '.', ''), '0'), '.')) ?>"></td><td><input class="inp" style="width:100%" name="t[<?= $i ?>][hediyye]" value="<?= axca_h($t['hediyye']) ?>" placeholder="məs. Pulsuz çatdırılma"></td>
<td><input type="color" name="t[<?= $i ?>][reng]" value="<?= axca_h($t['reng']) ?>"></td><td><input type="checkbox" name="t[<?= $i ?>][sil]" value="1"></td></tr><?php endforeach; ?>
<tr><td><input class="inp" name="yeni_ad" placeholder="+ Yeni səviyyə"></td><td><input class="inp" type="number" min="1" style="width:80px" name="yeni_min" value="20"></td><td><input class="inp" style="width:80px" name="yeni_endirim" value="10"></td><td><input class="inp" style="width:100%" name="yeni_hediyye"></td><td></td><td></td></tr></tbody></table></div>
<h3>Ballar</h3>
<div style="display:flex;gap:14px;flex-wrap:wrap;align-items:center"><label>Hər <input class="inp" style="width:80px" name="ball_nisbet" value="<?= axca_h(rtrim(rtrim(number_format($nis, 2, '.', ''), '0'), '.')) ?>"> ₼ ödənişə 1 bal</label>
<label>1 bal = <input class="inp" style="width:80px" name="ball_deyer" value="<?= axca_h(rtrim(rtrim(number_format($dey, 2, '.', ''), '0'), '.')) ?>"> ₼ endirim</label></div>
<div class="muted" style="font-size:13px;margin:8px 0">Bal yalnız ödənilmiş məbləğdən hesablanır. Müştəri balı endirim üçün xərclədikdə kartda "Xərclə (−)" ilə yazılır.</div>
<button class="btn" type="submit"><i class="bi bi-check2"></i> Yadda saxla</button></form>
<?php axca_layout_end();
