<?php
/**
 * sayt_sifaris.php - axca.az-dan verilib ERP-yə çatmayan sifarişlər (saytda saxlanır): bax, ERP-yə göndər, sil.
 * Sayt ilə əlaqə: SITE_URL/api/catmayan.php, açar SKAF_API_KEY (saytdakı ERP_KEY ilə eyni).
 */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/sayt_render_lib.php';

function ss_site(string $method, ?array $body = null): array {
    $ch = curl_init(sr_site() . '/api/catmayan.php');
    $h = ['X-Skaf-Key: ' . ar_cfg('SKAF_API_KEY'), 'Accept: application/json'];
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 170, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_HTTPHEADER => $h];
    if ($method === 'POST') { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE); $o[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json'; }
    curl_setopt_array($ch, $o);
    $r = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $j = json_decode((string)$r, true);
    if (!is_array($j)) return ['ok' => false, 'msg' => 'Sayt cavab vermədi (HTTP ' . $code . ')'];
    return $j;
}

$flash = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $flash = [false, 'Sessiya yenilənib, yenidən cəhd edin.'];
    else {
        $do = ($_POST['do'] ?? '') === 'sil' ? 'sil' : 'gonder';
        $sel = array_map('intval', (array)($_POST['i'] ?? []));
        if (!$sel) $flash = [false, 'Heç bir sifariş seçilməyib.'];
        else {
            @set_time_limit(200);
            $r = ss_site('POST', ['do' => $do, 'i' => $sel]);
            if (empty($r['ok'])) $flash = [false, (string)($r['msg'] ?? 'Xəta')];
            elseif ($do === 'sil') $flash = [true, (int)$r['removed'] . ' sifariş siyahıdan silindi.'];
            else {
                $ok = array_filter((array)$r['done'], fn($x) => !empty($x['ok'])); $bad = array_filter((array)$r['done'], fn($x) => empty($x['ok']));
                $msg = count($ok) . ' sifariş ERP-yə göndərildi'
                     . ($ok ? ': ' . implode(', ', array_map(fn($x) => '<a href="sifaris_bax.php?id=' . (int)$x['id'] . '">' . axca_h($x['code']) . '</a>', $ok)) : '')
                     . ($bad ? '. Göndərilməyən: ' . implode('; ', array_map(fn($x) => axca_h($x['msg'] ?? ''), $bad)) : '') . '.';
                $flash = [!$bad, $msg, true];
            }
        }
    }
}
$r = ss_site('GET');
$list = !empty($r['ok']) ? (array)$r['list'] : null;
$csrf = axca_csrf();

axca_layout_start('Saytdan çatmayan sifarişlər', 'saytsifaris');
?>
<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap"><h1 style="margin:0">Saytdan çatmayan sifarişlər</h1><a class="btn ghost" href="sifarisler.php"><i class="bi bi-cart"></i> Sifarişlər</a></div>
<div class="muted" style="margin:6px 0 12px;font-size:14px">axca.az-da verilib, o an ERP ilə əlaqə olmadığı üçün ERP-yə düşməyən sifarişlər saytda saxlanılır. Seçib <b>ERP-yə göndər</b> vurduqda sifariş ERP-də yaranır (Telegram bildirişi də gedir) və bu siyahıdan çıxır. Kartla ödəmək istəyənlərin ödənişi alınmayıb: sifarişə qeyd yazılır, ödəmə nağd kimi açılır. Müştəri ilə telefonla artıq danışmısınızsa, <b>Sil</b> vurun.</div>
<?php if ($flash): ?><div class="card" style="margin-bottom:12px"><b class="<?= $flash[0] ? 'msg-ok' : 'msg-err' ?>"><?= !empty($flash[2]) ? $flash[1] : axca_h($flash[1]) ?></b></div><?php endif; ?>

<section class="card">
<?php if ($list === null): ?>
  <div class="msg-err"><b>Sayta qoşulmaq olmadı:</b> <?= axca_h((string)($r['msg'] ?? '')) ?></div>
<?php elseif (!$list): ?>
  <div class="empty"><i class="bi bi-check-circle"></i> ERP-yə çatmayan sifariş yoxdur.</div>
<?php else: ?>
  <form method="post">
  <input type="hidden" name="csrf" value="<?= axca_h($csrf) ?>">
  <div class="scroll"><table class="rt" style="width:100%"><thead><tr><th><input type="checkbox" onclick="document.querySelectorAll('.ssck').forEach(c => c.checked = this.checked)" aria-label="Hamısı"></th><th>Tarix</th><th>Müştəri</th><th>Məhsul</th><th>Qiymət</th><th>Ödəmə</th><th>Səbəb</th></tr></thead><tbody>
  <?php foreach ($list as $o): ?>
    <tr>
      <td><input type="checkbox" class="ssck" name="i[]" value="<?= (int)$o['i'] ?>" <?= $o['ok'] ? 'checked' : 'disabled' ?>></td>
      <td data-l="Tarix"><?= axca_h($o['at'] ? date('d.m.Y H:i', strtotime($o['at'])) : '') ?></td>
      <td data-l="Müştəri"><b><?= axca_h($o['musteri']) ?></b><br><a href="tel:<?= axca_h(preg_replace('/[^\d+]/', '', $o['telefon'])) ?>"><?= axca_h($o['telefon']) ?></a><?= $o['unvan'] !== '' ? '<br><small class="muted">' . axca_h($o['unvan']) . '</small>' : '' ?></td>
      <td data-l="Məhsul"><?= axca_h($o['title']) ?><?= $o['olcu'] !== '' ? '<br><small class="muted">' . axca_h($o['olcu']) . '</small>' : '' ?><?= $o['qeyd'] !== '' ? '<br><small>' . axca_h(mb_substr($o['qeyd'], 0, 160)) . '</small>' : '' ?></td>
      <td data-l="Qiymət"><b><?= number_format((float)$o['qiymet'], 2, ',', ' ') ?> ₼</b></td>
      <td data-l="Ödəmə"><?= $o['pay'] === 'kart' ? '<span class="tag alt">Kart (alınmayıb)</span>' : 'Nağd' ?></td>
      <td data-l="Səbəb"><small class="muted"><?= axca_h($o['ok'] ? $o['err'] : 'Dizayn məlumatı zədələnib') ?></small></td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <div style="display:flex;gap:8px;margin-top:12px;flex-wrap:wrap">
    <button class="btn" type="submit" name="do" value="gonder" onclick="return confirm('Seçilən sifarişlər ERP-yə göndərilsin?')"><i class="bi bi-send"></i> ERP-yə göndər</button>
    <button class="btn ghost" type="submit" name="do" value="sil" onclick="return confirm('Seçilən sifarişlər siyahıdan silinsin? Bu geri qaytarılmır.')"><i class="bi bi-trash"></i> Sil</button>
  </div>
  </form>
<?php endif; ?>
</section>
<?php axca_layout_end();
