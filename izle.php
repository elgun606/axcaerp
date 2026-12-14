<?php
/**
 * izle.php - müştəri üçün açıq sifariş izləmə səhifəsi (giriş tələb etmir).
 * İki yol: 1) imzalı link ?i=ID&k=TOKEN  2) sifariş kodu + telefon nömrəsi.
 * Müştəriyə yalnız status, məhsul, bölmə mərhələləri və ödəniş xülasəsi göstərilir.
 */
require_once __DIR__ . '/session_init.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/orders_lib.php';
require_once __DIR__ . '/inc/muqavile_lib.php';
require_once __DIR__ . '/inc/musteri_lib.php';
require_once __DIR__ . '/inc/sikayet_lib.php';
require_once __DIR__ . '/inc/chat_lib.php';
require_once __DIR__ . '/inc/konum_lib.php';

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

if (empty($_SESSION['iz_csrf'])) $_SESSION['iz_csrf'] = bin2hex(random_bytes(16));
$izMsg = ''; $izErr = '';
if ($o && (isset($_GET['poll']) || (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'chat'))) {
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    $kk9 = cu_key((string)($o['telefon'] ?? '')); $oidp = (int)$o['id']; $out = ['ok' => true];
    if ($kk9 === '') { echo json_encode(['ok' => false, 'err' => 'Sifarişdə telefon yoxdur']); exit; }
    ch_ensure($conn);
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $metn = trim((string)($_POST['metn'] ?? ''));
        $rc = (int)(d_one($conn, "SELECT COUNT(*) n FROM musteri_mesaj WHERE tel9='" . $conn->real_escape_string($kk9) . "' AND kim='musteri' AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)")['n'] ?? 0);
        if (!hash_equals((string)$_SESSION['iz_csrf'], (string)($_POST['csrf'] ?? ''))) $out = ['ok' => false, 'err' => 'Səhifəni yeniləyin'];
        elseif ($metn === '') $out = ['ok' => false, 'err' => 'Mesaj boşdur'];
        elseif ($rc >= 30) $out = ['ok' => false, 'err' => 'Çox mesaj göndərildi, bir az sonra yazın'];
        else { cu_msg_add($conn, $kk9, 'musteri', $metn, $oidp); ch_after_customer_msg($conn, $o, $kk9); }
    } else { ch_fallback($conn, $o, $kk9); }
    if ($out['ok']) {
        $after = (int)($_GET['after'] ?? ($_POST['after'] ?? 0));
        $out['msgs'] = ch_thread($conn, $kk9, $oidp, $after);
        $conn->query("UPDATE musteri_mesaj SET oxundu=1 WHERE tel9='" . $conn->real_escape_string($kk9) . "' AND sifaris_id=$oidp AND kim IN ('biz','ai')");
        $out['online'] = ch_online($conn) > 0; $out['ai'] = ch_ai_on($conn);
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE); exit;
}
if ($o && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && in_array(($_POST['do'] ?? ''), ['mesaj', 'problem', 'konum'], true)) {
    $oidp = (int)$o['id']; $kk9 = cu_key((string)($o['telefon'] ?? '')); $do = (string)$_POST['do'];
    $back = 'izle.php?i=' . $oidp . '&k=' . rawurlencode($k);
    if (!hash_equals((string)$_SESSION['iz_csrf'], (string)($_POST['csrf'] ?? ''))) $izErr = 'Səhifəni yeniləyib yenidən göndərin.';
    elseif ($kk9 === '') $izErr = 'Sifarişdə telefon nömrəsi yoxdur, bizimlə əlaqə saxlayın.';
    elseif ($do === 'konum') {
        $la = (float)str_replace(',', '.', (string)($_POST['lat'] ?? '')); $ln = (float)str_replace(',', '.', (string)($_POST['lng'] ?? ''));
        if (abs($la) < 0.0001 || abs($ln) < 0.0001 || abs($la) > 90 || abs($ln) > 180) $izErr = 'Konum alınmadı. Brauzerdə konum icazəsini verin və yenidən cəhd edin.';
        else {
            $ok = d_col($conn, 'sifarisler', 'konum_lat') || $conn->query("ALTER TABLE sifarisler ADD COLUMN konum_lat DECIMAL(10,7) NULL, ADD COLUMN konum_lng DECIMAL(10,7) NULL, ADD COLUMN konum_tarix DATETIME NULL");
            $st = $conn->prepare('UPDATE sifarisler SET konum_lat=?, konum_lng=?, konum_tarix=NOW() WHERE id=?');
            if ($ok && $st) { $st->bind_param('ddi', $la, $ln, $oidp); $st->execute(); $st->close(); header('Location: ' . $back . '&konum=1#konum'); exit; }
            $izErr = 'Konum yadda saxlanılmadı, bir az sonra yenidən cəhd edin.';
        }
    }
    elseif ($do === 'mesaj') {
        $metn = trim((string)($_POST['metn'] ?? ''));
        $rc = (int)(d_one($conn, "SELECT COUNT(*) n FROM musteri_mesaj WHERE tel9='" . $conn->real_escape_string($kk9) . "' AND kim='musteri' AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)")['n'] ?? 0);
        if ($metn === '') $izErr = 'Mesaj boşdur.'; elseif ($rc >= 20) $izErr = 'Çox mesaj göndərildi, bir az sonra yenidən yazın.';
        else { cu_msg_add($conn, $kk9, 'musteri', $metn, $oidp); header('Location: ' . $back . '&ok=m#mesaj'); exit; }
    } else {
        $acq = trim((string)($_POST['aciqlama'] ?? ''));
        sk_ensure($conn); $rc = (int)(d_one($conn, "SELECT COUNT(*) n FROM sifaris_sikayet WHERE tel9='" . $conn->real_escape_string($kk9) . "' AND created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)")['n'] ?? 0);
        if (!sk_delivered($conn, $oidp)) $izErr = 'Məhsul problemi sifariş çatdırıldıqdan sonra bildirilir. Hələlik mesaj yaza bilərsiniz.';
        elseif (mb_strlen($acq) < 5) $izErr = 'Problemi qısa təsvir edin.'; elseif ($rc >= 10) $izErr = 'Bu gün çox müraciət göndərilib, mesaj yazın.';
        else { sk_add($conn, $oidp, $kk9, (string)($_POST['novu'] ?? 'diger'), $acq, sk_save_images('sekil')); header('Location: ' . $back . '&ok=p#problem'); exit; }
    }
}
$data = null;
function iz_stage_name(string $nov): string {
    static $map = [
        'metal_hesabat'=>'Metal hesabat','metal_kesim'=>'Metal kəsim','metal_on_cilalama'=>'Metal ön cila','metal_qaynaq'=>'Metal qaynaq','metal_son_cilalama'=>'Metal son cila','metal_boyama'=>'Metal boya',
        'laminant_hesabat'=>'Laminant hesabat','laminant_kesim'=>'Laminant kəsim','laminant_pvs'=>'Laminant kənar band','laminant_yigim'=>'Laminant yığım',
        'mdf_hesabat'=>'MDF hesabat','mdf_kesim'=>'MDF kəsim','mdf_kenar_band'=>'MDF kənar band','mdf_on_yigim'=>'MDF ön yığım','mdf_on_cila'=>'MDF ön cila','mdf_on_boya'=>'MDF ön boya','mdf_son_cila'=>'MDF son cila','mdf_son_boya'=>'MDF son boya','mdf_son_yigim'=>'MDF son yığım',
        'aksesuar'=>'Aksesuar hazırlığı','catdirilma'=>'Çatdırılma',
    ];
    return $map[$nov] ?? ucfirst(str_replace('_', ' ', $nov));
}
function iz_dt(?string $d): string {
    if (!$d || strlen($d) < 10) return '';
    $t = strtotime($d); return $t ? date('d.m.Y H:i', $t) : '';
}
if ($o) {
    $oid = (int)$o['id'];
    $stMap = o_status_map($conn);
    $prod = '';
    if (!empty($o['custom_product_name'])) $prod = (string)$o['custom_product_name'];
    elseif (!empty($o['product_id']) && d_table($conn, 'products')) $prod = (string)(d_one($conn, 'SELECT ad FROM products WHERE id=' . (int)$o['product_id'] . ' LIMIT 1')['ad'] ?? '');
    $miq = d_col($conn, 'sifarisler', 'miqdar') ? max(1, (int)($o['miqdar'] ?? 1)) : 1;
    $total = (float)($o['qiymet'] ?? 0) * $miq;
    $paid = (float)($o['satis'] ?? 0);
    $pays = [];
    if (d_table($conn, 'satis_odenisleri') && d_col($conn, 'satis_odenisleri', 'satis_type')) {
        $am = d_pick($conn, 'satis_odenisleri', ['mebleg', 'amount']);
        $dt = d_pick($conn, 'satis_odenisleri', ['pay_dt', 'tarix', 'created_at']);
        $del = d_col($conn, 'satis_odenisleri', 'deleted_at') ? ' AND deleted_at IS NULL' : '';
        if ($am !== '') {
            $pays = d_rows($conn, "SELECT `$am` AS am" . ($dt !== '' ? ", `$dt` AS dt" : ", '' AS dt") . " FROM satis_odenisleri WHERE satis_type='sifaris' AND satis_id=$oid$del ORDER BY " . ($dt !== '' ? "`$dt`" : 'id') . ' ASC');
            foreach ($pays as $p) $paid += (float)$p['am'];
        }
    }
    $cats = [];
    $kids = array_filter(array_map('intval', explode(',', (string)($o['kateqoriya_id'] ?? ''))));
    if ($kids && d_table($conn, 'kateqoriyalar')) $cats = array_column(d_rows($conn, 'SELECT ad FROM kateqoriyalar WHERE id IN (' . implode(',', $kids) . ')'), 'ad');
    // eskiz variantları (Şkaf Cızım): müştəri 3D-də yalnız baxır
    $izVars = []; $izCode = (string)($o['sifaris_id'] ?? $oid);
    if (is_file(__DIR__ . '/inc/skaf_var_lib.php')) { require_once __DIR__ . '/inc/skaf_var_lib.php'; $izVars = sk_var_list($conn, $oid); }
    $imgs = d_table($conn, 'sifaris_sekiller') ? array_column(d_rows($conn, "SELECT sekil FROM sifaris_sekiller WHERE sifaris_id=$oid ORDER BY id ASC LIMIT 12"), 'sekil') : [];
    $acc = [];
    if (d_table($conn, 'sifaris_aksesuar') && d_table($conn, 'materiallar')) {
        $acc = d_rows($conn, "SELECT COALESCE(NULLIF(a.custom_ad,''), m.ad) AS ad FROM sifaris_aksesuar a LEFT JOIN materiallar m ON m.id=a.material_id WHERE a.sifaris_id=$oid");
        $acc = array_values(array_filter(array_column($acc, 'ad')));
    }
    /* istehsal mərhələləri: əvvəl yeni tapşırıqlar, yoxdursa köhnə is_emri məntiqi */
    $stages = []; $started = false; $last = (string)($o['tarix'] ?? '');
    $newTasks = d_table($conn, 'sifaris_tapshiriq') ? d_rows($conn, "SELECT ad, status, baslama, bitme, created_at FROM sifaris_tapshiriq WHERE sifaris_id=$oid ORDER BY son ASC, kateqoriya_id ASC, sira ASC, id ASC") : [];
    if ($newTasks) {
        foreach ($newTasks as $t) {
            $a = $t['baslama'] ?: ($t['status'] === 'aktiv' ? null : null);
            $stages[] = ['nov' => '', 'ad' => $t['ad'], 'a' => $t['status'] === 'bitdi' || $t['status'] === 'icrada' ? ($t['baslama'] ?: $t['bitme']) : null, 'b' => $t['status'] === 'bitdi' ? ($t['bitme'] ?: $t['baslama']) : null];
            foreach (['baslama', 'bitme'] as $k) if ($t[$k] && $t[$k] > $last) $last = (string)$t[$k];
        }
    } elseif (d_table($conn, 'is_emri') && d_table($conn, 'hesabat_bolmeleri') && d_table($conn, 'sifaris_hesabat_bolmeleri')) {
        $raw = [];
        $hasDet = d_table($conn, 'is_emri_detallar') && d_col($conn, 'is_emri_detallar', 'tamamlama_tarixi');
        $q = $hasDet
            ? "SELECT e.nov, MIN(e.tarix) AS a, MAX(d.tamamlama_tarixi) AS b FROM is_emri e LEFT JOIN is_emri_detallar d ON d.is_emri_id=e.id WHERE e.sifaris_id=$oid GROUP BY e.nov"
            : "SELECT e.nov, MIN(e.tarix) AS a, NULL AS b FROM is_emri e WHERE e.sifaris_id=$oid GROUP BY e.nov";
        foreach (d_rows($conn, $q) as $r) { $raw[$r['nov']] = $r; if ($r['a'] > $last) $last = (string)$r['a']; if ($r['b'] > $last) $last = (string)$r['b']; }
        $active = array_column(d_rows($conn, "SELECT h.slug FROM sifaris_hesabat_bolmeleri sh JOIN hesabat_bolmeleri h ON h.id=sh.bolme_id WHERE sh.sifaris_id=$oid"), 'slug');
        $all = ['metal' => ['metal_hesabat','metal_kesim','metal_on_cilalama','metal_qaynaq','metal_son_cilalama','metal_boyama'],
                'laminant' => ['laminant_hesabat','laminant_kesim','laminant_pvs','laminant_yigim'],
                'mdf' => ['mdf_hesabat','mdf_kesim','mdf_kenar_band','mdf_on_yigim','mdf_on_cila','mdf_on_boya','mdf_son_cila','mdf_son_boya','mdf_son_yigim']];
        foreach ($active as $sl) foreach ($all[$sl] ?? [] as $nov) {
            $a = $raw[$nov]['a'] ?? null; $b = $raw[$nov]['b'] ?? null;
            if (substr($nov, -8) === '_hesabat') { $k = $sl . '_kesim'; if (!$a && isset($raw[$k])) { $a = $raw[$k]['a']; $b = $b ?: $raw[$k]['a']; } }
            $stages[] = ['nov' => $nov, 'a' => $a, 'b' => $b];
        }
        foreach (['aksesuar', 'catdirilma'] as $x) if (isset($raw[$x])) $stages[] = ['nov' => $x, 'a' => $raw[$x]['a'], 'b' => $raw[$x]['b']];
    }
    $done = 0;
    foreach ($stages as $s2) { if ($s2['b']) $done++; if ($s2['a']) $started = true; }
    $nst = count($stages);
    $statusTxt = 'Qəbul edildi'; $statusKey = 'wait';
    if ($nst) {
        if ($done === $nst) { $statusTxt = 'Hazırdır'; $statusKey = 'done'; }
        elseif ($started) { $statusTxt = 'İstehsalda'; $statusKey = 'prog'; }
    }
    $slug = strtolower((string)($o['status_slug'] ?? ''));
    $adminTitle = $stMap[$slug]['title'] ?? '';
    $pct = $nst ? (int)round($done / $nst * 100) : 0;
    $eta = ($statusKey === 'done') ? [] : o_eta_public($conn, $o);
    $etaNote = ($eta && $eta['type'] === 'manual') ? (string)$eta['note'] : '';
    $mqRow = d_table($conn, 'sifaris_muqavile') ? mq_for_order($conn, $oid) : [];
    $izDeliv = sk_delivered($conn, $oid); $kk9 = cu_key((string)($o['telefon'] ?? '')); cu_ensure($conn); sk_ensure($conn);
    $izThread = $kk9 !== '' ? d_rows($conn, "SELECT * FROM musteri_mesaj WHERE tel9='" . $conn->real_escape_string($kk9) . "' AND sifaris_id=$oid ORDER BY id ASC LIMIT 100") : [];
    if ($izThread) $conn->query("UPDATE musteri_mesaj SET oxundu=1 WHERE tel9='" . $conn->real_escape_string($kk9) . "' AND sifaris_id=$oid AND kim='biz'");
    $izProbs = d_rows($conn, "SELECT * FROM sifaris_sikayet WHERE sifaris_id=$oid ORDER BY id DESC LIMIT 20");
    $data = compact('izDeliv', 'izThread', 'izProbs', 'mqRow', 'eta', 'etaNote', 'stMap', 'prod', 'miq', 'total', 'paid', 'pays', 'cats', 'imgs', 'acc', 'stages', 'done', 'nst', 'statusTxt', 'statusKey', 'adminTitle', 'pct', 'last');
}
function iz_money(float $v): string { return number_format($v, 2, ',', ' ') . ' ₼'; }
function iz_num($v): string { return rtrim(rtrim(number_format((float)$v, 1, '.', ''), '0'), '.'); }
$contact = '';
$cf = __DIR__ . '/config.local.php';
if (is_file($cf)) { $t = include $cf; if (is_array($t) && !empty($t['CONTACT_PHONE'])) $contact = preg_replace('/\D/', '', (string)$t['CONTACT_PHONE']); }
?><!DOCTYPE html>
<html lang="az"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Sifariş izləmə · AXCA</title>
<style>
:root{--bg:#f1f5f9;--sf:#fff;--bd:#e3e7ee;--tx:#1b2430;--t2:#6b7686;--ac:#257de0;--ok:#1f9d55;--wn:#f47230;--hero:linear-gradient(135deg,#1c2b4a,#257de0)}
@media(prefers-color-scheme:dark){:root{--bg:#0f1115;--sf:#191b20;--bd:#2c2f36;--tx:#e8ebf0;--t2:#97a1b0;--hero:linear-gradient(135deg,#15233d,#1b5aa8)}}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--tx);font:16px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif}
.w{max-width:560px;margin:0 auto;padding:14px 14px 40px}
.brand{text-align:center;font-weight:800;letter-spacing:.1em;font-size:20px;margin:6px 0 14px}
.c{background:var(--sf);border:1px solid var(--bd);border-radius:16px;padding:16px;margin-bottom:12px}
h2{font-size:13px;margin:0 0 10px;color:var(--t2);font-weight:700;text-transform:uppercase;letter-spacing:.06em}
label{display:block;font-size:13px;color:var(--t2);margin:10px 0 4px}
input{width:100%;padding:13px;border:1px solid var(--bd);border-radius:10px;font-size:16px;background:var(--bg);color:var(--tx)}
button,.btn{display:block;width:100%;margin-top:14px;padding:14px;border:0;border-radius:10px;background:var(--ac);color:#fff;font-size:16px;font-weight:700;cursor:pointer;text-align:center;text-decoration:none}
.btn.wa{background:#25d366;margin-top:0}
.err{background:#fdecea;color:#7f1d1d;border-radius:10px;padding:10px 12px;margin-bottom:12px;font-size:14px}
.hero{background:var(--hero);color:#fff;border:0;text-align:center;padding:22px 16px}
.hero .code{opacity:.8;font-size:13px}.hero .nm{font-size:20px;font-weight:700;margin:2px 0}
.hero .st{display:inline-block;margin:12px 0 6px;padding:6px 16px;border-radius:999px;background:rgba(255,255,255,.18);font-weight:700;font-size:16px}
.hero .st.done{background:#1f9d55}.hero .st.prog{background:var(--wn)}
.pbar{height:10px;background:rgba(255,255,255,.25);border-radius:99px;overflow:hidden;margin:10px 4px 6px}.pbar div{height:100%;background:#fff;border-radius:99px}
.hero small{opacity:.85}
.kv{display:flex;justify-content:space-between;gap:12px;padding:9px 0;border-bottom:1px solid var(--bd);font-size:15px}.kv:last-child{border:0}.kv span{color:var(--t2);flex:none}.kv b{text-align:right}
.tl{position:relative;margin:4px 0 0 4px}
.ti{position:relative;padding:0 0 16px 34px}.ti:last-child{padding-bottom:0}
.ti:before{content:"";position:absolute;left:11px;top:24px;bottom:-2px;width:2px;background:var(--bd)}.ti:last-child:before{display:none}
.ti .dot{position:absolute;left:0;top:0;width:24px;height:24px;border-radius:50%;background:var(--bd);color:#fff;display:flex;align-items:center;justify-content:center;font-size:13px;font-weight:700}
.ti.done .dot{background:var(--ok)}.ti.prog .dot{background:var(--wn);animation:p 1.4s infinite}.ti.done:before{background:var(--ok)}
@keyframes p{50%{box-shadow:0 0 0 6px rgba(244,114,48,.25)}}
.ti b{display:block;font-size:15px}.ti em{font-style:normal;color:var(--t2);font-size:12.5px}.ti.wait b{color:var(--t2);font-weight:500}
.gal{display:grid;grid-template-columns:repeat(3,1fr);gap:8px}.gal img{width:100%;aspect-ratio:1;object-fit:cover;border-radius:10px;display:block}
.tags{display:flex;flex-wrap:wrap;gap:6px}.tags span{background:var(--bg);border:1px solid var(--bd);border-radius:999px;padding:4px 11px;font-size:13px}
.bar{height:8px;background:var(--bd);border-radius:99px;overflow:hidden;margin:2px 0 10px}.bar div{height:100%;background:var(--ok)}
.notes{background:var(--bg);border-radius:10px;padding:10px 12px;font-size:14px;white-space:pre-wrap;margin-top:8px}
.ft{text-align:center;color:var(--t2);font-size:12px;margin-top:18px}
</style></head><body><div class="w">
<div class="brand">AXCA</div>
<?php if ($err): ?><div class="err"><?= ih($err) ?></div><?php endif; ?>
<?php if ($data): extract($data);
  $name = trim((string)($o['musteri_adi'] ?? ''));
  $left = max(0, $total - $paid); $pp = $total > 0 ? min(100, (int)round($paid / $total * 100)) : 0;
  $specs = []; foreach (['en' => 'En', 'derinlik' => 'Dərinlik', 'hundurluk' => 'Hündürlük'] as $kk => $lb) if ((float)($o[$kk] ?? 0) > 0) $specs[$lb] = iz_num($o[$kk]) . ' sm'; ?>
  <div class="c hero">
    <div class="code">Sifariş № <?= ih($o['sifaris_id'] ?? $o['id']) ?></div>
    <div class="nm"><?= $name !== '' ? 'Salam, ' . ih($name) : 'Sifarişiniz' ?></div>
    <div class="st <?= ih($statusKey) ?>"><?= ih($statusTxt) ?></div>
    <?php if ($nst): ?>
      <div class="pbar"><div style="width:<?= (int)$pct ?>%"></div></div>
      <small><?= (int)$done ?> / <?= (int)$nst ?> mərhələ tamamlandı (<?= (int)$pct ?>%)</small>
    <?php endif; ?>
    <?php if (iz_dt($last) !== ''): ?><div><small>Son yenilənmə: <?= ih(iz_dt($last)) ?></small></div><?php endif; ?>
  </div>

  <?php if (!empty($mqRow)): $mqS = $mqRow['status'] === 'imzalandi'; $mqU = 'muqavile.php?t=' . ih($mqRow['token']); ?>
  <div class="c" style="text-align:center;<?= $mqS ? '' : 'border:2px solid #f59e0b;background:#fffbeb' ?>">
    <h2>Müqavilə</h2>
    <?php if ($mqS): ?>
      <div style="font-weight:800;color:var(--ok)">✔ İmzalanıb · <?= ih(date('d.m.Y H:i', strtotime((string)$mqRow['signed_at']))) ?></div>
      <a href="<?= $mqU ?>" style="display:inline-block;margin-top:10px;padding:11px 18px;border-radius:12px;background:#e2e8f0;color:#0f172a;font-weight:700;text-decoration:none">İmzalı müqaviləni aç / çap et</a>
    <?php else: ?>
      <div style="margin-bottom:10px">Sifarişin başlaması üçün müqaviləni oxuyub imzalayın.</div>
      <a href="<?= $mqU ?>" style="display:inline-block;padding:14px 22px;border-radius:12px;background:#16a34a;color:#fff;font-weight:800;font-size:17px;text-decoration:none">✍ Müqaviləni oxu və imzala</a>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <?php if ($eta): ?><div class="c" style="text-align:center">
    <h2>Təxmini hazır olma tarixi</h2>
    <div style="font-size:22px;font-weight:800"><?= ih(o_az_range($eta['from'], $eta['to'])) ?></div>
    <div style="color:var(--t2);font-size:13px;margin-top:4px"><?= $eta['type'] === 'auto' ? 'Oxşar işlərin orta icra müddətinə əsasən hesablanıb. Dəqiq tarix dəyişə bilər.' : 'Tarix dəyişərsə sizə bildirəcəyik.' ?></div>
    <?php if ($etaNote !== ''): ?><div class="notes" style="text-align:left"><?= ih($etaNote) ?></div><?php endif; ?>
  </div><?php endif; ?>

  <div class="c" id="konum"><h2>📍 Çatdırılma ünvanı</h2>
    <?php if (!empty($_GET['konum'])): ?><p style="color:#15803d;font-weight:700">Konumunuz qeyd olundu. Təşəkkür edirik.</p><?php endif; ?>
    <?php if ($izErr && (($_POST['do'] ?? '') === 'konum')): ?><p style="color:#b91c1c"><?= ih($izErr) ?></p><?php endif; ?>
    <?php if (!empty($o['konum_lat'] ?? null)): ?><p class="muted">Son göndərilən konum: <?= ih(substr((string)($o['konum_tarix'] ?? ''), 0, 16)) ?>. İstəsəniz yenidən göndərə bilərsiniz.</p><?php else: ?><p class="muted">Kuryerin ünvanı tapması üçün konumunuzu göndərin.</p><?php endif; ?>
    <form method="post" action="izle.php?i=<?= (int)$o['id'] ?>&k=<?= ih(rawurlencode($k)) ?>" id="konumF">
      <input type="hidden" name="do" value="konum"><input type="hidden" name="csrf" value="<?= ih($_SESSION['iz_csrf']) ?>">
      <input type="hidden" name="lat" id="kLat"><input type="hidden" name="lng" id="kLng">
      <button type="button" id="kBtn" class="btn" style="width:100%">📍 Konumumu göndər</button>
    </form>
    <script>(function(){var b=document.getElementById('kBtn');if(!b)return;b.onclick=function(){if(!navigator.geolocation){alert('Brauzeriniz konumu dəstəkləmir.');return;}b.disabled=true;b.textContent='Konum alınır…';navigator.geolocation.getCurrentPosition(function(p){document.getElementById('kLat').value=p.coords.latitude;document.getElementById('kLng').value=p.coords.longitude;document.getElementById('konumF').submit();},function(){b.disabled=false;b.textContent='📍 Konumumu göndər';alert('Konum alınmadı. Brauzerdə konum icazəsini yoxlayın.');},{enableHighAccuracy:true,timeout:15000,maximumAge:0});};})();</script>
  </div>

  <div class="c"><h2>Sifariş məlumatı</h2>
    <div class="kv"><span>Məhsul</span><b><?= ih($prod !== '' ? $prod : '—') ?><?= $miq > 1 ? ' × ' . (int)$miq : '' ?></b></div>
    <?php if ($cats): ?><div class="kv"><span>Kateqoriya</span><b><?= ih(implode(', ', $cats)) ?></b></div><?php endif; ?>
    <?php foreach ($specs as $lb => $v): ?><div class="kv"><span><?= ih($lb) ?></span><b><?= ih($v) ?></b></div><?php endforeach; ?>
    <?php if (!empty($o['metal_rengi'])): ?><div class="kv"><span>Metal rəngi</span><b><?= ih($o['metal_rengi']) ?></b></div><?php endif; ?>
    <?php if (!empty($o['laminant_rengi'])): ?><div class="kv"><span>Laminant rəngi</span><b><?= ih($o['laminant_rengi']) ?></b></div><?php endif; ?>
    <div class="kv"><span>Qəbul tarixi</span><b><?= ih(date('d.m.Y', strtotime((string)($o['tarix'] ?? 'now')) ?: time())) ?></b></div>
    <?php if (trim((string)($o['aciqlama'] ?? '')) !== ''): ?><div class="notes"><?= ih($o['aciqlama']) ?></div><?php endif; ?>
  </div>

  <?php if ($izVars): ?><div class="c" id="eskiz"><h2>📐 Mebelinizin eskizi (3D)</h2>
    <p style="margin:0 0 10px;color:#6b7280;font-size:14px">Eskizi barmağınızla fırladıb, sürüşdürüb, yaxınlaşdıraraq baxa bilərsiniz.<?= count($izVars) > 1 ? ' Bir neçə variant hazırlanıb — hər birinə baxın.' : '' ?></p>
    <div class="tags" style="gap:8px"><?php foreach ($izVars as $v): ?><a href="<?= ih(sk_view_url($oid, $izCode, (int)$v['no'])) ?>" target="_blank" rel="noopener" style="display:inline-block;padding:10px 14px;border-radius:10px;background:#111;color:#fff;text-decoration:none;font-weight:600"><?= ih($v['ad']) ?></a><?php endforeach; ?></div>
  </div><?php endif; ?>

  <?php if ($imgs): ?><div class="c"><h2>Şəkillər</h2><div class="gal">
    <?php foreach ($imgs as $im): $u = 'uploads/orders/' . rawurlencode($im); ?><a href="<?= ih($u) ?>" target="_blank" rel="noopener"><img src="<?= ih($u) ?>" alt="" loading="lazy"></a><?php endforeach; ?>
  </div></div><?php endif; ?>

  <?php if ($acc): ?><div class="c"><h2>Aksesuar və materiallar</h2><div class="tags"><?php foreach ($acc as $a): ?><span><?= ih($a) ?></span><?php endforeach; ?></div></div><?php endif; ?>

  <div class="c"><h2>İstehsal gedişatı</h2><div class="tl">
    <div class="ti done"><span class="dot">✓</span><b>Sifariş qəbul edildi</b><em><?= ih(iz_dt((string)($o['tarix'] ?? ''))) ?></em></div>
    <?php if ($nst): foreach ($stages as $s2): $k = $s2['b'] ? 'done' : ($s2['a'] ? 'prog' : 'wait'); ?>
      <div class="ti <?= $k ?>"><span class="dot"><?= $k === 'done' ? '✓' : ($k === 'prog' ? '…' : '') ?></span>
        <b><?= ih(!empty($s2['ad']) ? $s2['ad'] : iz_stage_name((string)$s2['nov'])) ?></b>
        <em><?php if ($k === 'done'): ?>Tamamlandı: <?= ih(iz_dt((string)$s2['b'])) ?><?php elseif ($k === 'prog'): ?>Başlanıb: <?= ih(iz_dt((string)$s2['a'])) ?><?php else: ?>Gözləyir<?php endif; ?></em></div>
    <?php endforeach; else: ?>
      <div class="ti wait"><span class="dot"></span><b>İstehsal mərhələləri tezliklə başlayacaq</b><em><?= $adminTitle !== '' ? ih($adminTitle) : 'Gözləyir' ?></em></div>
    <?php endif; ?>
  </div></div>

  <?php if ($total > 0): ?><div class="c"><h2>Ödəniş</h2>
    <div class="bar"><div style="width:<?= (int)$pp ?>%"></div></div>
    <div class="kv"><span>Ümumi məbləğ</span><b><?= iz_money($total) ?></b></div>
    <div class="kv"><span>Ödənilib</span><b style="color:var(--ok)"><?= iz_money($paid) ?></b></div>
    <div class="kv"><span>Qalıq</span><b style="color:<?= $left > 0 ? 'var(--wn)' : 'var(--ok)' ?>"><?= $left > 0 ? iz_money($left) : 'Tam ödənilib ✓' ?></b></div>
    <?php if ($pays): ?><h2 style="margin-top:14px">Ödəniş tarixçəsi</h2>
      <?php foreach ($pays as $p): ?><div class="kv"><span><?= ih(iz_dt((string)$p['dt']) ?: '—') ?></span><b><?= iz_money((float)$p['am']) ?></b></div><?php endforeach; ?>
    <?php endif; ?>
  </div><?php endif; ?>

  <div class="c" id="mesaj"><h2>💬 Sifarişlə bağlı çat</h2>
    <div id="chSt" style="font-size:13px;color:var(--t2);margin-bottom:8px"></div>
    <div id="chBox" style="max-height:340px;min-height:80px;overflow:auto;display:flex;flex-direction:column;gap:6px;padding:4px 2px">
    <?php foreach ($izThread as $m): $me = $m['kim'] === 'musteri'; ?><div class="cb <?= $me ? 'me' : 'us' ?>" data-id="<?= (int)$m['id'] ?>"><?php if ($m['kim'] === 'ai'): ?><small>🤖 AI köməkçi</small><br><?php elseif ($m['kim'] === 'biz'): ?><small>👤 AXCA əməkdaşı</small><br><?php endif; ?><?= nl2br(ih($m['metn'])) ?><small class="tm"><?= ih(substr((string)$m['created_at'], 11, 5)) ?></small></div><?php endforeach; ?></div>
    <form id="chF" style="display:flex;gap:8px;margin-top:10px" autocomplete="off"><input id="chI" maxlength="2000" required placeholder="Sualınızı yazın…" style="flex:1;font:inherit;padding:12px;border:1px solid #cbd5e1;border-radius:12px"><button style="font:inherit;font-weight:800;border:0;border-radius:12px;padding:0 18px;color:#fff;background:#2563eb">➤</button></form>
    <style>.cb{max-width:86%;padding:8px 12px;border-radius:14px;font-size:15px;line-height:1.35}.cb.me{background:#dbeafe;align-self:flex-end}.cb.us{background:#f1f5f9;align-self:flex-start}.cb small{color:#64748b;font-size:11px}.cb .tm{display:block;text-align:right}</style>
    <script>(function(){var box=document.getElementById('chBox'),f=document.getElementById('chF'),inp=document.getElementById('chI'),st=document.getElementById('chSt');
    var base='izle.php?i=<?= (int)$o['id'] ?>&k=<?= ih(rawurlencode($k)) ?>',csrf=<?= json_encode($_SESSION['iz_csrf']) ?>,last=0,busy=false;
    box.querySelectorAll('.cb').forEach(function(e){last=Math.max(last,+e.dataset.id)});box.scrollTop=box.scrollHeight;
    function esc(x){return String(x).replace(/[&<>"]/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]}).replace(/\n/g,'<br>')}
    function add(m){if(m.id<=last)return;last=m.id;var d=document.createElement('div');d.className='cb '+(m.kim==='musteri'?'me':'us');d.dataset.id=m.id;
      d.innerHTML=(m.kim==='ai'?'<small>🤖 AI köməkçi</small><br>':m.kim==='biz'?'<small>👤 AXCA əməkdaşı</small><br>':'')+esc(m.metn)+'<small class="tm">'+String(m.created_at).substr(11,5)+'</small>';box.appendChild(d);box.scrollTop=box.scrollHeight}
    function stat(j){st.textContent=j.online?'🟢 Əməkdaşımız onlayndır, tezliklə cavab verəcək.':(j.ai?'🤖 Hazırda əməkdaş oflaynıdır. AI köməkçi sifarişiniz haqqında cavab verir; bilmədiyini əməkdaşa ötürür.':'⏳ Hazırda əməkdaş oflaynıdır. Mesajınız saxlanılır, iş saatlarında cavablayacağıq.')}
    function poll(){if(busy)return;fetch(base+'&poll=1&after='+last,{credentials:'same-origin'}).then(function(r){return r.json()}).then(function(j){if(j.ok){(j.msgs||[]).forEach(add);stat(j)}}).catch(function(){})}
    f.addEventListener('submit',function(e){e.preventDefault();var t=inp.value.trim();if(!t)return;busy=true;inp.disabled=true;st.textContent='⏳ Göndərilir…';
      var fd=new FormData();fd.append('do','chat');fd.append('csrf',csrf);fd.append('metn',t);fd.append('after',last);
      fetch(base,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json()}).then(function(j){busy=false;inp.disabled=false;if(j.ok){inp.value='';(j.msgs||[]).forEach(add);stat(j)}else{st.textContent='⚠️ '+(j.err||'Xəta')}inp.focus()}).catch(function(){busy=false;inp.disabled=false;st.textContent='⚠️ Əlaqə xətası'})});
    poll();setInterval(poll,5000)})();</script></div>

  <?php if ($izDeliv): $skT = sk_types(); $skS = sk_statuses(); ?><div class="c" id="problem"><h2>⚠️ Məhsul problemi bildir</h2>
    <?php if ($izErr !== ''): ?><div style="background:#fdecea;color:#7f1d1d;border-radius:10px;padding:10px;margin-bottom:10px"><?= ih($izErr) ?></div><?php endif; ?>
    <div style="color:var(--t2);font-size:14px;margin-bottom:8px">Sifarişiniz çatdırılıb. Defekt, zədə və ya çatışmazlıq varsa şəkillə bildirin.</div>
    <?php if (($_GET['ok'] ?? '') === 'p'): ?><div style="background:#e8f7ee;color:#116b35;border-radius:10px;padding:10px;margin-bottom:10px">Müraciətiniz qəbul edildi. Tezliklə baxılacaq.</div><?php endif; ?>
    <?php foreach ($izProbs as $pr): $ps = $skS[$pr['status']] ?? ['?', '#64748b']; ?><div style="border:1px solid #e2e8f0;border-radius:10px;padding:8px 12px;margin-bottom:8px;font-size:14px"><b style="color:<?= ih($ps[1]) ?>"><?= ih($ps[0]) ?></b> · <?= ih($skT[$pr['novu']] ?? '') ?> <span style="color:var(--t2)"><?= ih(substr((string)$pr['created_at'], 0, 16)) ?></span><?php if (trim((string)$pr['cavab']) !== ''): ?><br>💬 <?= nl2br(ih($pr['cavab'])) ?><?php endif; ?></div><?php endforeach; ?>
    <form method="post" enctype="multipart/form-data" action="izle.php?i=<?= (int)$o['id'] ?>&k=<?= ih(rawurlencode($k)) ?>"><input type="hidden" name="do" value="problem"><input type="hidden" name="csrf" value="<?= ih($_SESSION['iz_csrf']) ?>">
      <select name="novu" style="width:100%;font:inherit;padding:10px;border:1px solid #cbd5e1;border-radius:10px;margin-bottom:8px"><?php foreach ($skT as $kk => $ll): ?><option value="<?= ih($kk) ?>"><?= ih($ll) ?></option><?php endforeach; ?></select>
      <textarea name="aciqlama" rows="3" maxlength="3000" required placeholder="Nə problem var? (hansı hissə)" style="width:100%;font:inherit;padding:10px;border:1px solid #cbd5e1;border-radius:10px;margin-bottom:8px"></textarea>
      <input type="file" name="sekil[]" accept="image/*" multiple style="width:100%;margin-bottom:6px"><div style="color:var(--t2);font-size:12px;margin-bottom:8px">Maksimum 5 şəkil.</div>
      <button type="submit" style="width:100%;font:inherit;font-weight:800;border:0;border-radius:12px;padding:12px;color:#fff;background:#c0392b">Problemi göndər</button></form></div><?php endif; ?>

  <?php if ($contact !== ''): ?><a class="btn wa" href="https://wa.me/<?= ih($contact) ?>?text=<?= rawurlencode('Salam, sifariş ' . ($o['sifaris_id'] ?? '') . ' haqqında soruşmaq istəyirəm.') ?>">WhatsApp ilə yaz</a><?php endif; ?>
  <div class="ft">Sualınız varsa bizimlə əlaqə saxlayın. Yeniləmək üçün səhifəni yeniləyin.</div>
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
