<?php
/**
 * izle.php - müştəri üçün açıq sifariş izləmə səhifəsi (giriş tələb etmir).
 * İki yol: 1) imzalı link ?i=ID&k=TOKEN  2) sifariş kodu + telefon nömrəsi.
 * Müştəriyə yalnız status, məhsul, bölmə mərhələləri və ödəniş xülasəsi göstərilir.
 */
require_once __DIR__ . '/session_init.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/orders_lib.php';

function ih($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');

$o = []; $err = '';
$id = (int)($_GET['i'] ?? 0);
$k = (string)($_GET['k'] ?? '');

if ($id > 0 && $k !== '') {
    $row = d_one($conn, "SELECT * FROM sifarisler WHERE id=$id LIMIT 1");
    if ($row && hash_equals(o_track_token($id, (string)($row['sifaris_id'] ?? $id)), $k)) $o = $row;
    else { usleep(400000); $err = 'Link etibarsızdır. Aşağıdan kod və telefonla axtarın.'; }
} elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $code = trim((string)($_POST['kod'] ?? ''));
    $tel = preg_replace('/\D/', '', (string)($_POST['tel'] ?? ''));
    $_SESSION['izle_try'] = ($_SESSION['izle_try'] ?? 0) + 1;
    if ($_SESSION['izle_try'] > 15) { $err = 'Çox cəhd edildi. Bir az sonra yenidən yoxlayın.'; }
    elseif ($code === '' || strlen($tel) < 7) { $err = 'Sifariş kodunu və telefon nömrəsini yazın.'; }
    else {
        usleep(300000);
        $st = $conn->prepare('SELECT * FROM sifarisler WHERE sifaris_id = ? ORDER BY id DESC LIMIT 20');
        if ($st) {
            $st->bind_param('s', $code); $st->execute();
            $res = $st->get_result();
            while ($res && ($r = $res->fetch_assoc())) {
                $p = preg_replace('/\D/', '', (string)($r['telefon'] ?? ''));
                if ($p !== '' && substr($p, -9) === substr($tel, -9)) { $o = $r; break; }
            }
            $st->close();
        }
        if (!$o) $err = 'Bu kod və telefonla sifariş tapılmadı.';
        else { header('Location: izle.php?i=' . (int)$o['id'] . '&k=' . o_track_token((int)$o['id'], (string)($o['sifaris_id'] ?? $o['id']))); exit; }
    }
}

$data = null;
if ($o) {
    $oid = (int)$o['id'];
    $stMap = o_status_map($conn);
    $prod = '';
    if (!empty($o['custom_product_name'])) $prod = (string)$o['custom_product_name'];
    elseif (!empty($o['product_id']) && d_table($conn, 'products')) $prod = (string)(d_one($conn, 'SELECT ad FROM products WHERE id=' . (int)$o['product_id'] . ' LIMIT 1')['ad'] ?? '');
    $miq = d_col($conn, 'sifarisler', 'miqdar') ? max(1, (int)($o['miqdar'] ?? 1)) : 1;
    $total = (float)($o['qiymet'] ?? 0) * $miq;
    $paid = (float)($o['satis'] ?? 0);
    if (d_table($conn, 'satis_odenisleri') && d_col($conn, 'satis_odenisleri', 'satis_type')) {
        $am = d_pick($conn, 'satis_odenisleri', ['mebleg', 'amount']);
        $del = d_col($conn, 'satis_odenisleri', 'deleted_at') ? ' AND deleted_at IS NULL' : '';
        if ($am !== '') $paid += (float)(d_one($conn, "SELECT COALESCE(SUM(`$am`),0) AS t FROM satis_odenisleri WHERE satis_type='sifaris' AND satis_id=$oid$del")['t'] ?? 0);
    }
    $bolme = [];
    if (d_table($conn, 'sifaris_hesabat_bolmeleri') && d_table($conn, 'hesabat_bolmeleri')) {
        $adCol = d_pick($conn, 'hesabat_bolmeleri', ['ad', 'title', 'name', 'slug']);
        $hasSl = d_col($conn, 'sifaris_hesabat_bolmeleri', 'status_slug');
        if ($adCol !== '') $bolme = d_rows($conn, "SELECT h.`$adCol` AS ad, " . ($hasSl ? 'x.status_slug' : "''") . " AS st
            FROM sifaris_hesabat_bolmeleri x JOIN hesabat_bolmeleri h ON h.id = x.bolme_id WHERE x.sifaris_id=$oid ORDER BY h.id");
    }
    $name = trim((string)($o['musteri_adi'] ?? ''));
    $data = compact('stMap', 'prod', 'miq', 'total', 'paid', 'bolme', 'name');
}
function iz_money(float $v): string { return number_format($v, 2, ',', ' ') . ' ₼'; }
?><!DOCTYPE html>
<html lang="az"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Sifariş izləmə</title>
<style>
:root{--bg:#f1f5f9;--sf:#fff;--bd:#e3e7ee;--tx:#1b2430;--t2:#6b7686;--ac:#257de0;--ok:#1f9d55}
@media(prefers-color-scheme:dark){:root{--bg:#0f1115;--sf:#191b20;--bd:#2c2f36;--tx:#e8ebf0;--t2:#97a1b0}}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--tx);font:16px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif}
.w{max-width:520px;margin:0 auto;padding:18px 14px 40px}
.brand{text-align:center;font-weight:800;letter-spacing:.08em;font-size:22px;margin:10px 0 16px}.brand small{display:block;font-weight:500;letter-spacing:0;font-size:13px;color:var(--t2)}
.c{background:var(--sf);border:1px solid var(--bd);border-radius:14px;padding:16px;margin-bottom:12px}
h2{font-size:15px;margin:0 0 10px;color:var(--t2);font-weight:600;text-transform:uppercase;letter-spacing:.04em}
label{display:block;font-size:13px;color:var(--t2);margin:10px 0 4px}
input{width:100%;padding:13px;border:1px solid var(--bd);border-radius:10px;font-size:16px;background:var(--bg);color:var(--tx)}
button{width:100%;margin-top:14px;padding:14px;border:0;border-radius:10px;background:var(--ac);color:#fff;font-size:16px;font-weight:700;cursor:pointer}
.err{background:#fdecea;color:#7f1d1d;border-radius:10px;padding:10px 12px;margin-bottom:12px;font-size:14px}
.pill{display:inline-block;padding:4px 12px;border-radius:999px;font-weight:700;font-size:14px}
.big{text-align:center}.big .code{font-size:13px;color:var(--t2)}.big .pill{margin:8px 0 4px;font-size:16px}
.kv{display:flex;justify-content:space-between;gap:10px;padding:8px 0;border-bottom:1px solid var(--bd);font-size:15px}.kv:last-child{border:0}.kv span{color:var(--t2)}.kv b{text-align:right}
.st{display:flex;align-items:center;gap:10px;padding:9px 0;border-bottom:1px solid var(--bd)}.st:last-child{border:0}.st i{width:10px;height:10px;border-radius:50%;background:var(--ac);flex:none}.st em{margin-left:auto;font-style:normal;font-size:13px}
.bar{height:8px;background:var(--bd);border-radius:99px;overflow:hidden;margin:6px 0 10px}.bar div{height:100%;background:var(--ok)}
.ft{text-align:center;color:var(--t2);font-size:12px;margin-top:18px}
</style></head><body><div class="w">
<div class="brand">AXCA<small>Sifariş izləmə</small></div>
<?php if ($err): ?><div class="err"><?= ih($err) ?></div><?php endif; ?>
<?php if ($data): $o2 = $o; extract($data);
  $bg = (string)($stMap[strtolower((string)($o['status_slug'] ?? ''))]['bg'] ?? '');
  $title = $stMap[strtolower((string)($o['status_slug'] ?? ''))]['title'] ?? ((string)($o['status_slug'] ?? '') ?: 'Qəbul edildi');
  $pst = preg_match('/^#[0-9a-fA-F]{6}$/', $bg) ? "background:$bg;color:" . d_contrast($bg) : 'background:var(--ac);color:#fff';
  $left = max(0, $total - $paid); $pc = $total > 0 ? min(100, round($paid / $total * 100)) : 0; ?>
  <div class="c big">
    <div class="code">Sifariş <?= ih($o['sifaris_id'] ?? $o['id']) ?><?= $name !== '' ? ' · ' . ih($name) : '' ?></div>
    <span class="pill" style="<?= $pst ?>"><?= ih($title) ?></span>
    <div class="code">Qəbul tarixi: <?= ih(substr((string)($o['tarix'] ?? ''), 0, 10)) ?></div>
  </div>
  <div class="c"><h2>Sifariş</h2>
    <div class="kv"><span>Məhsul</span><b><?= ih($prod !== '' ? $prod : '—') ?><?= $miq > 1 ? ' × ' . $miq : '' ?></b></div>
    <?php foreach (['en' => 'En', 'derinlik' => 'Dərinlik', 'hundurluk' => 'Hündürlük'] as $kk => $lb) if ((float)($o[$kk] ?? 0) > 0): ?>
      <div class="kv"><span><?= $lb ?></span><b><?= ih(rtrim(rtrim(number_format((float)$o[$kk], 1, '.', ''), '0'), '.')) ?> sm</b></div>
    <?php endif; ?>
  </div>
  <?php if ($bolme): ?><div class="c"><h2>İstehsal mərhələləri</h2>
    <?php foreach ($bolme as $b): $sl = strtolower((string)$b['st']); ?>
      <div class="st"><i></i><span><?= ih($b['ad']) ?></span><em><?= ih($stMap[$sl]['title'] ?? ($sl !== '' ? $sl : 'Gözləyir')) ?></em></div>
    <?php endforeach; ?></div><?php endif; ?>
  <?php if ($total > 0): ?><div class="c"><h2>Ödəniş</h2>
    <div class="bar"><div style="width:<?= (int)$pc ?>%"></div></div>
    <div class="kv"><span>Ümumi məbləğ</span><b><?= iz_money($total) ?></b></div>
    <div class="kv"><span>Ödənilib</span><b><?= iz_money($paid) ?></b></div>
    <div class="kv"><span>Qalıq</span><b><?= iz_money($left) ?></b></div>
  </div><?php endif; ?>
  <div class="ft">Sualınız varsa bizimlə əlaqə saxlayın. Səhifə avtomatik yenilənmir, yeniləmək üçün aşağı çəkin.</div>
<?php else: ?>
  <form class="c" method="post" action="izle.php" autocomplete="off">
    <h2>Sifarişinizi tapın</h2>
    <label for="kod">Sifariş kodu</label><input id="kod" name="kod" placeholder="məs. 4567-01" required>
    <label for="tel">Telefon nömrəsi</label><input id="tel" name="tel" inputmode="tel" placeholder="050 123 45 67" required>
    <button type="submit">Axtar</button>
  </form>
  <div class="ft">Kod və link sifarişiniz qəbul olunanda WhatsApp və ya SMS ilə göndərilir.</div>
<?php endif; ?>
</div></body></html>
