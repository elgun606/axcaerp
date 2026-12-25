<?php
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/orders_lib.php';
require_once __DIR__ . '/inc/tasks_lib.php';
require_once __DIR__ . '/inc/status_lib.php';
require_once __DIR__ . '/inc/kenar_lib.php';
require_once __DIR__ . '/inc/muqavile_lib.php';
require_once __DIR__ . '/inc/wa_lib.php';
require_once __DIR__ . '/inc/musteri_lib.php';
require_once __DIR__ . '/inc/isemri_lib.php';
require_once __DIR__ . '/inc/anbar_lib.php';
require_once __DIR__ . '/inc/kenar_musteri_ui.php';
require_once __DIR__ . '/inc/skaf_lib.php';

o_created_ensure($conn);
$id = (int)($_GET['id'] ?? 0);
$o = $id > 0 ? d_one($conn, "SELECT s.* FROM sifarisler s WHERE s.id=$id LIMIT 1") : [];
if (!$o) { http_response_code(404); axca_layout_start('Sifariş tapılmadı', 'orders'); echo '<div class="card">Sifariş tapılmadı. <a href="sifarisler.php">Siyahıya qayıt</a></div>'; axca_layout_end(); exit; }

o_prio_ensure($conn);
$kmFlash = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'km') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $kmFlash = [false, 'Sessiya yenilənib, yenidən cəhd edin.'];
    else $kmFlash = km_handle($conn, $id, $_POST, (string)($_SESSION['login'] ?? 'user'));
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'wa' && axca_csrf_ok($_POST['csrf'] ?? '')) {
    $ev = (string)($_POST['ev'] ?? '');
    if (in_array($ev, ['imza_xatirlat', 'borc', 'qebul', 'hazir'], true)) { [$okW, $msgW] = wa_notify($conn, $id, $ev, false); $_SESSION['bax_flash'] = ['wa', $okW ? 'WhatsApp mesajı göndərildi.' : $msgW]; }
    header('Location: sifaris_bax.php?id=' . $id); exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'imza_ok' && axca_csrf_ok($_POST['csrf'] ?? '')) {
    if (in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true)) {
        mq_admin_release($conn, $id, (string)($_SESSION['login'] ?? ''));
        $_SESSION['bax_flash'] = ['mq', 'Admin təsdiqi qeyd olundu: iş əmrləri ustalara açıldı.'];
    } else $_SESSION['bax_flash'] = ['mq', 'Bu əməliyyat yalnız admin üçündür.'];
    header('Location: sifaris_bax.php?id=' . $id); exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'mq_det' && axca_csrf_ok($_POST['csrf'] ?? '')) {
    $mqr = mq_set_details($conn, $id, (string)($_POST['istek'] ?? ''), (string)($_POST['istifade'] ?? ''), !empty($_POST['sekil_on']) ? 1 : 0, (string)($_SESSION['login'] ?? ''));
    $_SESSION['bax_flash'] = ['mq', ($mqr && $mqr['status'] === 'imzalandi') ? 'Müqavilə artıq imzalanıb, dəyişmir.' : 'Detallar müqaviləyə əlavə olundu.'];
    header('Location: sifaris_bax.php?id=' . $id); exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'mq' && axca_csrf_ok($_POST['csrf'] ?? '')) {
    $mqr = mq_create($conn, $id, (string)($_SESSION['login'] ?? ''));
    $_SESSION['bax_flash'] = ['mq', ($mqr && $mqr['status'] === 'imzalandi') ? 'Müqavilə artıq imzalanıb, dəyişmir.' : 'Müqavilə şablondan hazırlandı.'];
    header('Location: sifaris_bax.php?id=' . $id); exit;
}
/* ---------- Şkaf Cızım: ölçü vəziyyəti / tarixi, eskiz qiymətini sifarişə köçürmək ---------- */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'skaf' && axca_csrf_ok($_POST['csrf'] ?? '')) {
    $tar = trim((string)($_POST['olcu_tarix'] ?? ''));
    sk_set($conn, $id, ['olcu_status' => (string)($_POST['olcu_status'] ?? 'gozleyir'), 'olcu_tarix' => $tar, 'olcu_usta' => (string)($_POST['olcu_usta'] ?? ''), 'qeyd' => (string)($_POST['qeyd'] ?? '')], (string)($_SESSION['login'] ?? 'user'));
    $_SESSION['bax_flash'] = ['skaf', 'Ölçü məlumatı yadda saxlanıldı.'];
    header('Location: sifaris_bax.php?id=' . $id . '#skaf'); exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'skaf_qiymet' && axca_csrf_ok($_POST['csrf'] ?? '')) {
    $k = sk_get($conn, $id);
    $mq = d_col($conn, 'sifarisler', 'miqdar') ? max(1, (int)($o['miqdar'] ?? 1)) : 1;
    if ($k['qiymet'] === null) $_SESSION['bax_flash'] = ['skaf', 'Eskizdə qiymət yoxdur.'];
    elseif ($mq > 1) $_SESSION['bax_flash'] = ['skaf', 'Sifarişdə miqdar ' . $mq . '-dir: qiyməti əl ilə yazın (eskiz məbləği bütün sifariş üçündür).'];
    else { $v = round((float)$k['qiymet'], 2); $conn->query("UPDATE sifarisler SET qiymet=$v WHERE id=$id"); $_SESSION['bax_flash'] = ['skaf', 'Sifarişin qiyməti eskizdən yazıldı: ' . number_format($v, 2, '.', ' ') . ' ₼']; }
    header('Location: sifaris_bax.php?id=' . $id . '#skaf'); exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'prio' && axca_csrf_ok($_POST['csrf'] ?? '')) {
    $conn->query('UPDATE sifarisler SET prioritet=' . ((int)($_POST['v'] ?? 0) ? 1 : 0) . " WHERE id=$id");
    $_SESSION['bax_flash'] = ['prio', ((int)($_POST['v'] ?? 0) ? 'Sifariş təcili işarələndi.' : 'Təcili işarəsi götürüldü.')];
    header('Location: sifaris_bax.php?id=' . $id); exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'anbar' && axca_csrf_ok($_POST['csrf'] ?? '')) {
    $anAct = (string)($_POST['act'] ?? ''); $anU = (int)($_SESSION['user_id'] ?? 0); $anR = [false, 'Əməliyyat tanınmadı.'];
    if ($anAct === 'issue') $anR = an_issue($conn, (int)($_POST['line'] ?? 0), an_q($_POST['q'] ?? 0), $anU);
    elseif ($anAct === 'issue_all') { [$g, $sh] = an_issue_order($conn, $id, $anU); $anR = [$g > 0 || $sh === 0, $g . ' sətir verildi' . ($sh ? ', ' . $sh . ' sətirdə anbarda çatmır (Alınmalılara düşüb).' : '.')]; }
    elseif ($anAct === 'set') $anR = an_line_set($conn, (int)($_POST['line'] ?? 0), an_q($_POST['q'] ?? 0));
    elseif ($anAct === 'add') $anR = an_order_add($conn, $id, (int)($_POST['mid'] ?? 0), max(0.001, an_q($_POST['q'] ?? 1))) ? [true, 'Material sifarişə əlavə olundu.'] : [false, 'Əlavə olunmadı.'];
    $_SESSION['bax_flash'] = ['anbar', $anR[1]]; header('Location: sifaris_bax.php?id=' . $id . '#anbar'); exit;
}
$payOk = d_table($conn, 'satis_odenisleri') && d_col($conn, 'satis_odenisleri', 'satis_type') && d_col($conn, 'satis_odenisleri', 'satis_id');
$payDt = d_pick($conn, 'satis_odenisleri', ['pay_dt', 'tarix', 'created_at']);
$payAm = d_pick($conn, 'satis_odenisleri', ['mebleg', 'amount']);
$payDel = d_col($conn, 'satis_odenisleri', 'deleted_at') ? ' AND deleted_at IS NULL' : '';

$flashOk = null;
if (!empty($_SESSION['bax_flash'])) { $flashOk = $_SESSION['bax_flash']; unset($_SESSION['bax_flash']); }

/* ---------- ödəniş əlavə et ---------- */
$flash = ''; $flashErr = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'pay') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) {
        $flashErr = 'Sessiya xətası, səhifəni yeniləyin.';
    } elseif (!$payOk || $payDt === '' || $payAm === '') {
        $flashErr = 'Ödəniş cədvəli tapılmadı.';
    } else {
        $amt = o_float($_POST['mebleg'] ?? 0);
        $dt = trim((string)($_POST['pay_dt'] ?? ''));
        $dt = str_replace('T', ' ', $dt);
        if (strlen($dt) === 16) $dt .= ':00';
        if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $dt)) $dt = date('Y-m-d H:i:s');
        $method = mb_substr(trim((string)($_POST['method'] ?? '')), 0, 40);
        $qeyd = mb_substr(trim((string)($_POST['qeyd'] ?? '')), 0, 255);
        if (abs($amt) < 0.0001) {
            $flashErr = 'Məbləğ 0 ola bilməz.';
        } else {
            if ($amt < 0 && $qeyd === '') $qeyd = 'Düzəliş (geri qaytarma)';
            $cols = ['satis_type', 'satis_id', $payDt, $payAm]; $qs = ['?', '?', '?', '?']; $types = 'siss';
            $amtS = number_format($amt, 2, '.', ''); $bind = ['sifaris', $id, $dt, $amtS];
            if (d_col($conn, 'satis_odenisleri', 'method')) { $cols[] = 'method'; $qs[] = '?'; $types .= 's'; $bind[] = $method; }
            if (d_col($conn, 'satis_odenisleri', 'qeyd'))   { $cols[] = 'qeyd';   $qs[] = '?'; $types .= 's'; $bind[] = $qeyd; }
            $st = $conn->prepare('INSERT INTO satis_odenisleri (`' . implode('`,`', $cols) . '`) VALUES (' . implode(',', $qs) . ')');
            if ($st) {
                $st->bind_param($types, ...$bind);
                if ($st->execute()) { $st->close(); $_SESSION['bax_flash'] = ['pay', 'Ödəniş əlavə olundu: ' . d_money($amt) . '.']; header('Location: sifaris_bax.php?id=' . $id); exit; }
                $flashErr = 'Xəta: ' . $st->error; $st->close();
            } else $flashErr = 'Xəta: ' . $conn->error;
        }
    }
}

/* ---------- iş əmrləri (tapşırıqlar) ---------- */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'task') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $flashErr = 'Sessiya xətası, səhifəni yeniləyin.';
    else {
        if (($_POST['act'] ?? '') === 'swap') {
            [$okS, $msgS] = tk_swap_group($conn, $id, (string)($_POST['qrup'] ?? ''), (int)($_POST['step'] ?? 0));
            $_SESSION['bax_flash'] = ['task', $msgS];
        } elseif (($_POST['act'] ?? '') === 'create') {
            $kids0 = array_filter(array_map('intval', explode(',', (string)($o['kateqoriya_id'] ?? ''))));
            $n = tk_create_for_order($conn, $id, $kids0);
            $_SESSION['bax_flash'] = ['task', $n > 0 ? $n . ' iş əmri yaradıldı.' : 'Bu kateqoriyalar üçün iş əmri şablonu yoxdur (Kateqoriyalar bölməsində əlavə edin).'];
        } else {
            $_SESSION['bax_flash'] = ['task', tk_action($conn, (int)($_POST['tid'] ?? 0), (string)($_POST['act'] ?? ''), (int)($_SESSION['user_id'] ?? 0), true, ['roles' => (array)($_POST['rollar'] ?? []), 'users' => (array)($_POST['usta'] ?? []), 'user' => (int)($_POST['user'] ?? 0)])[1]];
        }
        header('Location: sifaris_bax.php?id=' . $id); exit;
    }
}

/* ---------- təxmini hazır olma tarixi ---------- */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'eta') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $flashErr = 'Sessiya xətası, səhifəni yeniləyin.';
    else {
        $d = trim((string)($_POST['hazir_tarix'] ?? ''));
        if (isset($_POST['clear'])) $d = '';
        if (o_eta_set($conn, $id, $d, (string)($_POST['eta_qeyd'] ?? ''), (string)($_SESSION['login'] ?? ''))) { $_SESSION['bax_flash'] = ['eta', $d === '' ? 'Təxmini hazır olma tarixi silindi.' : 'Təxmini hazır olma tarixi yadda saxlandı.']; header('Location: sifaris_bax.php?id=' . $id); exit; }
        $flashErr = 'Tarix saxlanmadı (tarix formatı və ya cədvəl xətası).';
    }
}

/* ---------- məlumatlar ---------- */
$stMap = o_status_map($conn);
$prodName = '';
if (!empty($o['custom_product_name'])) $prodName = (string)$o['custom_product_name'];
elseif (!empty($o['product_id']) && d_table($conn, 'products')) $prodName = (string)(d_one($conn, 'SELECT ad FROM products WHERE id=' . (int)$o['product_id'] . ' LIMIT 1')['ad'] ?? '');

$catNames = [];
$kids = array_filter(array_map('intval', explode(',', (string)($o['kateqoriya_id'] ?? ''))));
if ($kids && d_table($conn, 'kateqoriyalar')) $catNames = array_column(d_rows($conn, 'SELECT ad FROM kateqoriyalar WHERE id IN (' . implode(',', $kids) . ')'), 'ad');

$miqdar = max(1, (int)($o['miqdar'] ?? 1));
$total = (float)($o['qiymet'] ?? 0) * (d_col($conn, 'sifarisler', 'miqdar') ? $miqdar : 1);
$adv = (float)($o['satis'] ?? 0);

$pays = [];
if ($payOk && $payDt !== '' && $payAm !== '') {
    $pays = d_rows($conn, "SELECT `$payDt` AS dt, `$payAm` AS am" . (d_col($conn, 'satis_odenisleri', 'method') ? ', method' : ", '' AS method") . (d_col($conn, 'satis_odenisleri', 'qeyd') ? ', qeyd' : ", '' AS qeyd")
        . " FROM satis_odenisleri WHERE satis_type='sifaris' AND satis_id=$id$payDel ORDER BY `$payDt` ASC");
}
$paidExtra = array_sum(array_map(fn($p) => (float)$p['am'], $pays));
$paid = $adv + $paidExtra;
$left = max(0, $total - $paid);

$imgs = d_table($conn, 'sifaris_sekiller') ? array_column(d_rows($conn, "SELECT sekil FROM sifaris_sekiller WHERE sifaris_id=$id ORDER BY id ASC"), 'sekil') : [];

$bolme = [];
if (d_table($conn, 'sifaris_hesabat_bolmeleri') && d_table($conn, 'hesabat_bolmeleri')) {
    $adCol = d_pick($conn, 'hesabat_bolmeleri', ['ad', 'title', 'name', 'slug']);
    $hasSl = d_col($conn, 'sifaris_hesabat_bolmeleri', 'status_slug');
    kn_link_order($conn, $id);
    if ($adCol !== '') $bolme = d_rows($conn, "SELECT h.`$adCol` AS ad, LOWER(COALESCE(h.slug,'')) AS bslug, " . ($hasSl ? 'x.status_slug' : "''") . " AS st
                                               FROM sifaris_hesabat_bolmeleri x JOIN hesabat_bolmeleri h ON h.id = x.bolme_id WHERE x.sifaris_id=$id ORDER BY h.id");
}

$code = (string)($o['sifaris_id'] ?? $id);
$phone = o_phone_intl((string)($o['telefon'] ?? ''));
$trackUrl = o_track_url($id, $code);
if (tk_ensure($conn)) tk_add_missing_kenar($conn, (int)$id);
$tasks = tk_ensure($conn) ? d_rows($conn, "SELECT * FROM sifaris_tapshiriq WHERE sifaris_id=$id ORDER BY son ASC, kateqoriya_id ASC, sira ASC, id ASC") : [];
$tkUsers = tk_users($conn);
$tkRoles = tk_all_roles($conn);
$tkHold = tk_role_holders($conn);
$etaMan = o_eta_get($conn, $id);
$etaEst = o_eta_estimate($conn, $o);
$etaPub = o_eta_public($conn, $o);
$etaSug = '';
if ($etaEst) $etaSug = date('Y-m-d', max(strtotime(date('Y-m-d')) + 86400, (strtotime((string)($o['tarix'] ?? 'now')) ?: time()) + $etaEst['days'] * 86400));
$specs = [];
foreach (['en' => 'En', 'derinlik' => 'Dərinlik', 'hundurluk' => 'Hündürlük'] as $k => $lab) if ((float)($o[$k] ?? 0) > 0) $specs[] = $lab . ': ' . rtrim(rtrim(number_format((float)$o[$k], 1, '.', ''), '0'), '.') . ' sm';

$fmt = fn(float $v) => number_format($v, 2, '.', '') . ' AZN';
$stTitle = (string)($stMap[strtolower((string)($o['status_slug'] ?? ''))]['title'] ?? '');
$sec = [];
$sec[] = ['code',  'Sifariş kodu', "Sifariş kodu: $code", true];
if ($prodName !== '') $sec[] = ['prod', 'Məhsul', 'Məhsul: ' . $prodName . ($miqdar > 1 ? ' × ' . $miqdar . ' ədəd' : ''), true];
if ($catNames) $sec[] = ['cat', 'Kateqoriya', 'Kateqoriya: ' . implode(', ', $catNames), false];
if ($specs) $sec[] = ['size', 'Ölçülər', 'Ölçülər: ' . implode(', ', $specs), true];
$colors = [];
if (!empty($o['metal_rengi'])) $colors[] = 'Metal rəngi: ' . $o['metal_rengi'];
if (!empty($o['laminant_rengi'])) $colors[] = 'Laminant rəngi: ' . $o['laminant_rengi'];
if ($colors) $sec[] = ['color', 'Rənglər', implode("\n", $colors), true];
if (trim((string)($o['aciqlama'] ?? '')) !== '') $sec[] = ['note', 'Sifariş qeydləri', 'Qeyd: ' . trim((string)$o['aciqlama']), false];
if (trim((string)($o['unvan'] ?? '')) !== '') $sec[] = ['addr', 'Ünvan', 'Ünvan: ' . trim((string)$o['unvan']), false];
if ($stTitle !== '') $sec[] = ['status', 'Status', 'Status: ' . $stTitle, false];
$sec[] = ['date', 'Qəbul tarixi', 'Qəbul tarixi: ' . substr((string)($o['tarix'] ?? ''), 0, 10), false];
$pay = 'Ümumi məbləğ: ' . $fmt($total) . "\n" . ($paid > 0 ? 'Ödənilib: ' . $fmt($paid) . "\n" : '') . 'Qalıq: ' . $fmt($left);
if ($etaMan) $sec[] = ['eta', 'Təxmini hazır olma', 'Təxmini hazır olma tarixi: ' . o_az_date($etaMan['date']) . ($etaMan['note'] !== '' ? "\n" . $etaMan['note'] : ''), true];
$sec[] = ['pay', 'Məbləğ və ödəniş', $pay, true];
$sec[] = ['track', 'İzləmə linki', "Sifarişinizin gedişatını buradan izləyə bilərsiniz:\n" . $trackUrl, true];
$greet = 'Salam' . (!empty($o['musteri_adi']) ? ' ' . $o['musteri_adi'] : '') . "!\n\nSifarişiniz qəbul edildi.";
$phoneDisp = (string)($o['telefon'] ?? '');


axca_layout_start('Sifariş ' . $code, 'orders');
?>
<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
  <a class="btn ghost" href="sifarisler.php"><i class="bi bi-arrow-left"></i> Sifarişlər</a>
  <a class="btn ghost" href="is_vereqi.php?id=<?= (int)$id ?>" target="_blank"><i class="bi bi-printer"></i> İş vərəqi (QR)</a>
  <a class="btn ghost" href="qr.php?k=S-<?= (int)$id ?>"><i class="bi bi-qr-code"></i> QR: detal və paket</a>
  <h1 style="margin:0">Sifariş <?= axca_h($code) ?></h1>
  <?php $os = ss_open_steps($conn, [$id])[$id] ?? []; echo ss_use_pills($os) ? ss_open_pills($os) : o_pill((string)($o['status_slug'] ?? ''), $stMap); ?>
  <?php $isPrio = (int)($o['prioritet'] ?? 0) === 1; if ($isPrio): ?><span class="pill" style="background:#c0392b;color:#fff">🔥 TƏCİLİ</span><?php endif; ?>
  <form method="post" action="sifaris_bax.php?id=<?= (int)$id ?>" style="display:inline"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="prio"><input type="hidden" name="v" value="<?= $isPrio ? 0 : 1 ?>"><button class="btn ghost" type="submit"><?= $isPrio ? 'Təcili işarəsini götür' : '🔥 Təcili et' ?></button></form>
  <?php if (($o['order_type'] ?? '') === 'ready'): ?><span class="tag">Hazır</span><?php elseif (($o['order_type'] ?? '') === 'custom'): ?><span class="tag alt">Xüsusi</span><?php endif; ?>
</div>

<?php if (!empty($_GET['yeni'])): ?><div class="warn" style="margin-top:12px;background:#e8f7ee;color:#116b35;border-color:#9ad3b0">Sifariş yaradıldı. Kod: <b><?= axca_h($code) ?></b>. Müqavilə hazırdır, aşağıdan müştəriyə göndərin.</div><?php endif; ?>
<?php $sk = sk_get($conn, $id); $skFiles = sk_files($conn, $id); $skSum = is_array($sk['summary']) ? $sk['summary'] : []; $skApp = sk_app_url() . '/#erp=' . (int)$id; ?>
<section class="card" id="skaf" style="margin-top:12px">
  <h3 style="margin-top:0;display:flex;gap:8px;align-items:center;flex-wrap:wrap"><i class="bi bi-rulers"></i> Ölçü və eskiz (Şkaf Cızım) <?= sk_pill((string)$sk['olcu_status']) ?></h3>
  <?php if ($flashOk && $flashOk[0] === 'skaf'): ?><div class="warn" style="margin-bottom:10px;background:#e8f7ee;color:#116b35;border-color:#9ad3b0"><?= axca_h($flashOk[1]) ?></div><?php endif; ?>
  <form method="post" action="sifaris_bax.php?id=<?= (int)$id ?>#skaf" style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end">
    <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="skaf">
    <div><div class="lbl">Vəziyyət</div><select name="olcu_status" class="inp"><?php foreach (SK_STATUSES as $sv => $st): ?><option value="<?= axca_h($sv) ?>"<?= $sv === $sk['olcu_status'] ? ' selected' : '' ?>><?= axca_h($st[0]) ?></option><?php endforeach; ?></select></div>
    <div><div class="lbl">Ölçü vaxtı</div><input type="datetime-local" name="olcu_tarix" class="inp" value="<?= $sk['olcu_tarix'] ? axca_h(date('Y-m-d\TH:i', strtotime((string)$sk['olcu_tarix']))) : '' ?>"></div>
    <div><div class="lbl">Kim gedəcək</div><input name="olcu_usta" class="inp" maxlength="80" value="<?= axca_h((string)$sk['olcu_usta']) ?>" placeholder="ad"></div>
    <div style="flex:1;min-width:180px"><div class="lbl">Qeyd</div><input name="qeyd" class="inp" maxlength="500" value="<?= axca_h((string)$sk['qeyd']) ?>" placeholder="məs. zəng edib gəlin, 3-cü mərtəbə"></div>
    <button class="btn">Yadda saxla</button>
    <a class="btn ghost" href="<?= axca_h($skApp) ?>" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> Tətbiqdə aç</a>
  </form>
  <?php if ($skSum): ?>
  <div class="notes" style="margin-top:12px">
    <b>Eskiz:</b> <?= (int)($skSum['cabinets'] ?? 0) ?> şkaf · <?= (int)($skSum['parts'] ?? 0) ?> detal · <?= axca_h((string)($skSum['area'] ?? '')) ?> m² · <?= axca_h((string)($skSum['sheets'] ?? '')) ?> list
    <?php if (!empty($skSum['list']) && is_array($skSum['list'])): ?><ul style="margin:6px 0 0 18px;padding:0"><?php foreach (array_slice($skSum['list'], 0, 30) as $li): ?><li><?= axca_h((string)$li) ?></li><?php endforeach; ?></ul><?php endif; ?>
    <?php if ($sk['qiymet'] !== null): ?><div style="margin-top:6px">Eskiz üzrə qiymət: <b><?= number_format((float)$sk['qiymet'], 2, '.', ' ') ?> ₼</b>
      <form method="post" action="sifaris_bax.php?id=<?= (int)$id ?>#skaf" style="display:inline" onsubmit="return confirm('Sifarişin qiyməti eskizdəki məbləğlə əvəz olunsun?')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="skaf_qiymet"><button class="btn ghost" style="padding:4px 10px">Sifarişin qiymətinə yaz</button></form></div><?php endif; ?>
    <div style="margin-top:6px;color:var(--text2);font-size:13px">Son göndərmə: <?= axca_h((string)($sk['updated_at'] ?? '')) ?> · <?= axca_h((string)$sk['updated_by']) ?></div>
  </div>
  <?php endif; ?>
  <?php $skH = []; foreach (['laminant' => 'Laminant', 'mdf' => 'MDF'] as $skT => $skTA) { $hs = sk_hes_state($conn, (int)$id, $skT); if ($hs['app']) $skH[] = $skTA . ': ' . array_sum(array_column($hs['app'], 'n')) . ' parça' . ($hs['kesim'] ? ' · kəsimdədir' : (max(array_column($hs['app'], 'tesdiq')) ? ' · təsdiqlənib' : ' · tapşırıq sırası gözlənilir')); } ?>
  <?php if ($skH): ?><div class="notes" style="margin-top:10px"><b>✂️ Kəsim hesabatı tətbiqdən:</b> <?= axca_h(implode(' | ', $skH)) ?></div><?php endif; ?>
  <?php if ($skFiles): ?><div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px"><?php foreach ($skFiles as $sf): ?><a class="btn ghost" href="skaf_fayl.php?id=<?= (int)$sf['id'] ?>" target="_blank"><i class="bi bi-file-earmark-pdf"></i> <?= axca_h(SK_FILE_KINDS[$sf['novu']] ?? $sf['novu']) ?></a><?php endforeach; ?></div><?php endif; ?>
  <?php if (!$skSum && !$skFiles): ?><p style="color:var(--text2);margin:10px 0 0">Hələ eskiz yoxdur. Tətbiqdə «📋 ERP sifarişləri» siyahısından bu sifarişi açıb ölçünü başlayın.</p><?php endif; ?>
</section>
<section class="card" style="margin-top:12px">
  <h3 style="margin-top:0"><i class="bi bi-calendar-check"></i> Təxmini hazır olma tarixi</h3>
  <?php if ($flashOk && $flashOk[0] === 'eta'): ?><div class="warn" style="margin-bottom:10px;background:#e8f7ee;color:#116b35;border-color:#9ad3b0"><?= axca_h($flashOk[1]) ?></div><?php endif; ?>
  <div style="font-size:14px;margin-bottom:10px">
    <?php if ($etaMan): ?>Müştəriyə göstərilir: <b><?= axca_h(o_az_date($etaMan['date'])) ?></b> <span style="color:var(--text2)">(əl ilə<?= $etaMan['by'] !== '' ? ', ' . axca_h($etaMan['by']) : '' ?>)</span>
    <?php elseif ($etaPub): ?>Müştəriyə göstərilir: <b><?= axca_h(o_az_range($etaPub['from'], $etaPub['to'])) ?></b> <span style="color:var(--text2)">(avtomatik, <?= (int)$etaPub['n'] ?> oxşar işə əsasən)</span>
    <?php else: ?><span style="color:var(--text2)">Tarix yoxdur. Oxşar iş tapılmadı, əl ilə yazın.</span><?php endif; ?>
  </div>
  <?php if ($etaEst): ?><div class="notes" style="margin-bottom:10px">Keçmiş oxşar işlər (<?= (int)$etaEst['n'] ?> ədəd<?= $etaEst['basis'] === 'same' ? ', eyni kateqoriya' : ($etaEst['basis'] === 'shared' ? ', ortaq kateqoriya' : ', bütün xüsusi işlər') ?>) orta hesabla <b><?= (int)$etaEst['days'] ?> günə</b> hazır olub (adətən <?= (int)$etaEst['lo'] ?>–<?= (int)$etaEst['hi'] ?> gün). Təklif: <b><?= axca_h(o_az_date($etaSug)) ?></b></div><?php endif; ?>
  <form method="post" action="sifaris_bax.php?id=<?= (int)$id ?>" style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end">
    <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="eta">
    <div><div class="lbl">Tarix</div><input type="date" name="hazir_tarix" id="etaDate" class="inp" value="<?= axca_h($etaMan['date'] ?? '') ?>"></div>
    <div style="flex:1;min-width:180px"><div class="lbl">Müştəri üçün qeyd (istəyə bağlı)</div><input type="text" name="eta_qeyd" class="inp" style="width:100%" maxlength="255" value="<?= axca_h($etaMan['note'] ?? '') ?>" placeholder="Məs: material gec gələrsə 2 gün uzana bilər"></div>
    <button class="btn" type="submit"><i class="bi bi-check2"></i> Saxla</button>
    <?php if ($etaSug): ?><button class="btn ghost" type="button" onclick="document.getElementById('etaDate').value='<?= axca_h($etaSug) ?>'">Təklifi qoy</button><?php endif; ?>
    <?php if ($etaMan): ?><button class="btn ghost" type="submit" name="clear" value="1">Sil (avtomatik olsun)</button><?php endif; ?>
  </form>
</section>
<?php
  $pubUrl = o_track_url($id, (string)$code);
  $ph = preg_replace('/\D+/', '', (string)($o['telefon'] ?? ''));
  if ($ph !== '' && $ph[0] === '0') $ph = '994' . substr($ph, 1); elseif ($ph !== '' && strlen($ph) === 9) $ph = '994' . $ph;
  $waTxt = 'Salam! Sifarişinizin (№ ' . $code . ') gedişatını bu linkdən izləyə bilərsiniz: ' . $pubUrl;
?>
<?php $mqRow = mq_for_order($conn, $id); $mqSigned = $mqRow && $mqRow['status'] === 'imzalandi'; ?>
<section class="card" style="margin-top:12px">
  <h3 style="margin-top:0"><i class="bi bi-pen"></i> Müqavilə və onlayn imza
    <?php if ($mqSigned): ?><span class="pill" style="background:#dff5e7;color:#116b35">✔ İmzalanıb</span><?php elseif ($mqRow && (int)($o['imza_tesdiq'] ?? 0) === 1): ?><span class="pill" style="background:#dff5e7;color:#116b35">✔ Admin tərəfindən qəbul edilib</span><?php elseif ($mqRow): ?><span class="pill" style="background:#fff1d6;color:#8a5a00">⏳ İmza gözlənilir</span><?php endif; ?></h3>
  <?php mq_gate_ensure($conn); $mqBlocked = mq_blocked($conn, $id); $mqAdm = in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true);
        if ($mqBlocked): ?>
    <div class="warn" style="margin-bottom:10px;background:#fff1d6;color:#8a5a00;border-color:#f2d27a">⏳ Müqavilə imzalanmayıb: iş əmrləri (hesabat və s.) hələ ustalara getmir. Müştəri imzalayanda avtomatik açılır.
      <?php if ($mqAdm): ?><form method="post" action="sifaris_bax.php?id=<?= (int)$id ?>" style="display:inline" onsubmit="return confirm('İmzasız davam edilsin? İş əmrləri ustalara açılacaq.')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="imza_ok"><button class="btn" type="submit" style="margin-left:8px">✔ Admin təsdiqi: imzasız davam et</button></form><?php else: ?><b>Yalnız admin imzasız təsdiq edə bilər.</b><?php endif; ?></div>
  <?php elseif ($mqRow && !$mqSigned && (int)($o['imza_tesdiq'] ?? 0) === 1): ?>
    <div class="warn" style="margin-bottom:10px;background:#e8f7ee;color:#116b35;border-color:#9ad3b0">✔ Admin tərəfindən qəbul edilib (<?= axca_h($o['imza_tesdiq_by'] ?? '') ?>, <?= axca_h(substr((string)($o['imza_tesdiq_at'] ?? ''), 0, 16)) ?>).</div>
  <?php endif; ?>
  <?php if ($flashOk && $flashOk[0] === 'mq'): ?><div class="warn" style="margin-bottom:10px;background:#e8f7ee;color:#116b35;border-color:#9ad3b0"><?= axca_h($flashOk[1]) ?></div><?php endif; ?>
  <?php if (!$mqRow): ?>
    <div class="muted" style="font-size:13px;margin-bottom:8px">Müqavilə şablondan avtomatik doldurulur (müştəri, məhsul, məbləğ, tarix). Müştəri linkdən oxuyur və telefonunda imzalayır.</div>
    <form method="post" action="sifaris_bax.php?id=<?= (int)$id ?>"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="mq"><button class="btn" type="submit"><i class="bi bi-file-earmark-text"></i> Müqavilə yarat</button></form>
  <?php else: $mqUrl = mq_url($mqRow); ?>
    <?php if ($mqSigned): ?><div style="margin-bottom:8px"><b><?= axca_h($mqRow['imza_ad']) ?></b> · <?= axca_h(date('d.m.Y H:i', strtotime((string)$mqRow['signed_at']))) ?> <small class="muted">· IP <?= axca_h($mqRow['ip']) ?></small></div><?php endif; ?>
    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
      <input class="inp" id="mqUrl" style="flex:1;min-width:220px" readonly value="<?= axca_h($mqUrl) ?>">
      <button class="btn ghost" type="button" onclick="var i=document.getElementById('mqUrl');i.select();navigator.clipboard&&navigator.clipboard.writeText(i.value);this.textContent='Kopyalandı'">Kopyala</button>
      <a class="btn ghost" target="_blank" rel="noopener" href="<?= axca_h($mqUrl) ?>"><?= $mqSigned ? 'İmzalı sənəd / çap' : 'Bax' ?></a>
      <?php if (!$mqSigned): ?><a class="btn" target="_blank" rel="noopener" href="<?= axca_h(mq_wa_url($o, $mqRow)) ?>"><i class="bi bi-whatsapp"></i> WhatsApp ilə göndər</a>
      <form method="post" action="sifaris_bax.php?id=<?= (int)$id ?>" style="display:inline" onsubmit="return confirm('Müqavilə mətni şablondan yenidən yaransın? (Sifarişdəki cari məlumatlar götürülür, link eyni qalır)')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="mq"><button class="btn ghost" type="submit" title="Sifariş məlumatı dəyişibsə mətni yenilə"><i class="bi bi-arrow-repeat"></i> Mətni yenilə</button></form><?php endif; ?>
    </div>
    <?php if (!$mqSigned): $mqAcc = mq_accessories($conn, $id); ?>
    <form method="post" action="sifaris_bax.php?id=<?= (int)$id ?>" style="margin-top:14px;border-top:1px solid var(--border);padding-top:12px">
      <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="mq_det">
      <div class="muted" style="font-size:13px;margin-bottom:8px">Müqaviləyə avtomatik düşür: ölçülər, rənglər<?= $mqAcc ? ', seçilmiş aksesuarlar (' . count($mqAcc) . ')' : '' ?>. Aşağıya əlavə detallar yaza bilərsiniz (hər sətir ayrı bənd):</div>
      <label class="muted">Müştərinin əlavə istəkləri</label>
      <textarea class="inp" name="istek" rows="3" style="width:100%;margin-bottom:8px" placeholder="məs. Qapı sağdan açılsın&#10;Rəf arxası ağ olsun"><?= axca_h($mqRow['istek'] ?? '') ?></textarea>
      <label class="muted">Müştəri istəməsə belə bizim istifadə edəcəyimiz material və detallar</label>
      <textarea class="inp" name="istifade" rows="3" style="width:100%;margin-bottom:8px" placeholder="məs. Blum menteşə&#10;18 mm laminant gövdə&#10;4 mm arxa panel"><?= axca_h($mqRow['istifade'] ?? '') ?></textarea>
      <label style="display:flex;gap:8px;align-items:center;margin-bottom:10px"><input type="checkbox" name="sekil_on" value="1" <?= (int)($mqRow['sekil_on'] ?? 1) ? 'checked' : '' ?>> Sifarişin şəkillərini müqaviləyə əlavə et</label>
      <button class="btn" type="submit"><i class="bi bi-check2"></i> Müqaviləyə əlavə et</button>
    </form>
    <?php endif; ?>
  <?php endif; ?>
</section>

<?php
  wa_ensure($conn); $waLog = d_rows($conn, "SELECT * FROM wa_mesaj WHERE sifaris_id=$id ORDER BY id DESC LIMIT 15"); $waEv = wa_events();
  $waLbl = ['novbede' => 'növbədə', 'gonderildi' => 'göndərildi', 'catdi' => 'çatdı', 'oxundu' => 'oxundu ✓✓', 'xeta' => 'xəta'];
?>
<section class="card" style="margin-top:12px">
  <h3 style="margin-top:0"><i class="bi bi-whatsapp"></i> WhatsApp mesajları (avtomatik)</h3>
  <?php if ($flashOk && $flashOk[0] === 'wa'): ?><div class="warn" style="margin-bottom:10px"><?= axca_h($flashOk[1]) ?></div><?php endif; ?>
  <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:8px">
    <?php foreach (['imza_xatirlat' => 'İmza xatırlat', 'borc' => 'Borc xatırlat', 'hazir' => '"Hazırdır" göndər', 'qebul' => 'Qəbul mesajını təkrarla'] as $ek => $el): ?>
    <form method="post" action="sifaris_bax.php?id=<?= (int)$id ?>" onsubmit="return confirm('Müştəriyə WhatsApp mesajı göndərilsin?')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="wa"><input type="hidden" name="ev" value="<?= $ek ?>"><button class="btn ghost sm" type="submit"><?= axca_h($el) ?></button></form>
    <?php endforeach; ?>
  </div>
  <?php if (!$waLog): ?><div class="muted" style="font-size:13px">Bu sifariş üçün hələ mesaj göndərilməyib. (Şablonlar <a href="wa_ayar.php">WhatsApp mesajları</a> səhifəsində qurulur.)</div>
  <?php else: foreach ($waLog as $wm): ?><div class="kv"><span><?= axca_h($waEv[$wm['hadise']][0] ?? $wm['hadise']) ?><?= $wm['xeta'] ? '<br><small style="color:#c0392b">' . axca_h($wm['xeta']) . '</small>' : '' ?></span><b style="font-size:13px"><?= axca_h($waLbl[$wm['status']] ?? $wm['status']) ?> · <?= axca_h(substr((string)$wm['created_at'], 0, 16)) ?></b></div><?php endforeach; endif; ?>
</section>

<section class="card" style="margin-top:12px">
  <h3 style="margin-top:0"><i class="bi bi-link-45deg"></i> Müştəri izləmə linki</h3>
  <div class="muted" style="font-size:13px;margin-bottom:8px">Müştəri bu linkdən (izləmə səhifəsi) sifarişin gedişatını, təxmini tarixi, ödənişini görür və müqaviləni imzalaya bilir.</div>
  <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
    <input class="inp" id="pubUrl" style="flex:1;min-width:220px" readonly value="<?= axca_h($pubUrl) ?>">
    <button class="btn ghost" type="button" onclick="var i=document.getElementById('pubUrl');i.select();navigator.clipboard&&navigator.clipboard.writeText(i.value);this.textContent='Kopyalandı'">Kopyala</button>
    <a class="btn ghost" target="_blank" rel="noopener" href="<?= axca_h($pubUrl) ?>">Aç</a>
    <a class="btn" target="_blank" rel="noopener" href="https://wa.me/<?= axca_h($ph) ?>?text=<?= rawurlencode($waTxt) ?>"><i class="bi bi-whatsapp"></i> WhatsApp ilə göndər</a>
  </div>
</section>
<section class="card" id="notify" style="margin-top:12px<?= !empty($_GET['yeni']) ? ';border-color:#25d366' : '' ?>">
 <details<?= !empty($_GET['yeni']) ? ' open' : '' ?>>
  <summary style="cursor:pointer;font-weight:700;font-size:16px;list-style:none;display:flex;align-items:center;gap:8px"><i class="bi bi-send"></i> Müştəriyə bildiriş (WhatsApp / SMS) <i class="bi bi-chevron-down" style="margin-left:auto"></i></summary>
  <div style="margin-top:12px"></div>
  <div class="lbl">Mesaja nələr daxil olsun</div>
  <div id="nSecs" style="display:flex;flex-wrap:wrap;gap:6px 14px;margin:6px 0 12px">
    <?php foreach ($sec as $sc): ?>
      <label style="display:inline-flex;align-items:center;gap:6px;font-size:14px;cursor:pointer"><input type="checkbox" data-k="<?= axca_h($sc[0]) ?>" <?= $sc[3] ? 'checked' : '' ?>> <?= axca_h($sc[1]) ?></label>
    <?php endforeach; ?>
  </div>
  <div class="lbl">Əlavə mətn (istəyə bağlı)</div>
  <input type="text" id="nExtra" class="inp" style="width:100%" placeholder="Məs: Hazır olma tarixi 20 dekabr, çatdırılma pulsuzdur">
  <div class="lbl" style="margin-top:10px">Mesaj (birbaşa redaktə edə bilərsiniz)</div>
  <textarea id="nMsg" rows="14" style="width:100%;font:inherit;padding:10px 12px;border:1px solid var(--border);border-radius:8px;background:var(--bg);color:var(--text);line-height:1.5"></textarea>
  <div class="lbl" style="margin-top:10px">Telefon nömrəsi (başqa nömrəyə göndərmək üçün dəyişin)</div>
  <input type="text" id="nPhone" class="inp" style="max-width:260px" value="<?= axca_h($phoneDisp) ?>" inputmode="tel">
  <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px">
    <a class="btn green" id="waBtn" href="#" target="_blank" rel="noopener"><i class="bi bi-whatsapp"></i> WhatsApp ilə göndər</a>
    <a class="btn" id="smsBtn" href="#"><i class="bi bi-chat-dots"></i> SMS kimi göndər</a>
    <button type="button" class="btn ghost" id="cpBtn"><i class="bi bi-clipboard"></i> Mesajı kopyala</button>
    <a class="btn ghost" href="<?= axca_h($trackUrl) ?>" target="_blank" rel="noopener"><i class="bi bi-eye"></i> Müştəri səhifəsi</a>
  </div>
  <div style="font-size:12px;color:var(--text2);margin-top:8px">Qeyd qutularını dəyişəndə mesaj yenidən qurulur. Əl ilə yazdığınız dəyişikliklər düymələrə dərhal keçir. WhatsApp açılmırsa "SMS kimi göndər" eyni mesajı telefonun mesaj tətbiqində açır.</div>
 </details>
</section>
<script>
(function(){
  var greet = <?= json_encode($greet, JSON_UNESCAPED_UNICODE) ?>;
  var secs = <?= json_encode(array_map(fn($x) => ['k' => $x[0], 't' => $x[2]], $sec), JSON_UNESCAPED_UNICODE) ?>;
  var ta = document.getElementById('nMsg'), ex = document.getElementById('nExtra'), ph = document.getElementById('nPhone');
  var wa = document.getElementById('waBtn'), sm = document.getElementById('smsBtn');
  function intl(v){ var p=(v||'').replace(/\D/g,''); if(!p) return ''; if(p.indexOf('994')===0) return p; if(p.length===10 && p[0]==='0') return '994'+p.slice(1); if(p.length===9) return '994'+p; return p; }
  function build(){
    var on = {}; document.querySelectorAll('#nSecs input').forEach(function(c){ on[c.dataset.k]=c.checked; });
    var parts=[greet], body=[], track='';
    secs.forEach(function(s){ if(!on[s.k]) return; if(s.k==='track') track=s.t; else body.push(s.t); });
    if(body.length) parts.push(body.join('\n'));
    if(ex.value.trim()) parts.push(ex.value.trim());
    if(track) parts.push(track);
    ta.value = parts.join('\n\n');
    links();
  }
  function links(){
    var n = intl(ph.value), t = encodeURIComponent(ta.value);
    wa.href = n ? 'https://wa.me/'+n+'?text='+t : '#';
    sm.href = n ? 'sms:+'+n+'?&body='+t : '#';
  }
  document.querySelectorAll('#nSecs input').forEach(function(c){ c.addEventListener('change', build); });
  ex.addEventListener('input', build); ta.addEventListener('input', links); ph.addEventListener('input', links);
  document.getElementById('cpBtn').onclick = function(){
    var b=this, m=ta.value; (navigator.clipboard ? navigator.clipboard.writeText(m) : Promise.reject()).then(function(){ b.textContent='Kopyalandı ✓'; }, function(){ prompt('Mesajı kopyalayın:', m); });
  };
  build();
<?php if (!empty($_GET['yeni'])): ?>
  try { if (intl(ph.value) && !sessionStorage.getItem('wa_<?= (int)$id ?>')) { sessionStorage.setItem('wa_<?= (int)$id ?>','1'); window.open(wa.href, '_blank'); } } catch(e){}
<?php endif; ?>
})();
</script>
<?php if ($flashErr): ?><div class="warn" style="margin-top:12px;background:#fdecea;color:#7f1d1d;border-color:#f5b5b0"><?= axca_h($flashErr) ?></div><?php endif; ?>

<div class="orderwrap">
<div class="omain">
  <section class="card">
    <h3>Müştəri</h3>
    <div class="kv"><span>Ad</span><b><?= axca_h($o['musteri_adi'] ?? '—') ?></b></div>
    <div class="kv"><span>Telefon</span><b><a href="tel:<?= axca_h($o['telefon'] ?? '') ?>"><?= axca_h($o['telefon'] ?? '') ?></a></b></div>
    <div class="kv"><span>Ünvan</span><b><?= axca_h($o['unvan'] ?? '—') ?></b></div>
    <?php $cuK = cu_key((string)($o['telefon'] ?? '')); $cuX = $cuK !== '' ? (cu_all($conn, $cuK)[$cuK] ?? null) : null; if ($cuX): $cuT = $cuX['seviye']; ?>
    <div class="kv"><span>Səviyyə</span><b><a href="musteri.php?k=<?= axca_h($cuK) ?>"><span class="pill" style="background:<?= axca_h($cuT['reng']) ?>;color:#fff"><?= axca_h($cuT['ad']) ?></span> · <?= (int)$cuX['say'] ?>-ci sifariş sahibi</a></b></div>
    <?php if ((float)$cuT['endirim'] > 0 || trim((string)$cuT['hediyye']) !== '' || $cuX['ballar'] > 0): ?><div class="kv"><span>İmtiyaz</span><b><?= (float)$cuT['endirim'] > 0 ? 'Endirim ' . rtrim(rtrim(number_format((float)$cuT['endirim'], 2, '.', ''), '0'), '.') . '% · ' : '' ?><?= $cuX['ballar'] > 0 ? $cuX['ballar'] . ' bal · ' : '' ?><?= axca_h($cuT['hediyye']) ?></b></div><?php endif; ?>
    <?php endif; ?>
    <?php [$enT, $enX] = o_entry($o); $enTs = strtotime($enT) ?: 0; ?>
    <div class="kv"><span>Daxil olub</span><b><?= axca_h(o_dt($enT)) ?><?= $enX ? '' : ' <small class="muted">(vaxt qeyd olunmayıb)</small>' ?></b></div>
    <?php if ($enTs && $enX): ?><div class="kv"><span>Keçib</span><b><?= axca_h(o_dur(time() - $enTs)) ?></b></div><?php endif; ?>
    <div class="kv"><span>Hazırkı vaxt (Bakı)</span><b><?= date('d.m.Y H:i') ?></b></div>
  </section>

  <section class="card">
    <h3>Sifariş</h3>
    <div class="kv"><span>Ad</span><b><?= axca_h($prodName !== '' ? $prodName : '—') ?><?= $miqdar > 1 ? ' × ' . $miqdar : '' ?></b></div>
    <?php if ($catNames): ?><div class="kv"><span>Kateqoriya</span><b><?= axca_h(implode(', ', $catNames)) ?></b></div><?php endif; ?>
    <?php if ($specs): ?><div class="kv"><span>Ölçülər</span><b><?= axca_h(implode(' · ', $specs)) ?></b></div><?php endif; ?>
    <?php if (!empty($o['metal_rengi'])): ?><div class="kv"><span>Metal rəngi</span><b><?= axca_h($o['metal_rengi']) ?></b></div><?php endif; ?>
    <?php if (!empty($o['laminant_rengi'])): ?><div class="kv"><span>Laminant rəngi</span><b><?= axca_h($o['laminant_rengi']) ?></b></div><?php endif; ?>
    <?php if (trim((string)($o['aciqlama'] ?? '')) !== ''): ?>
      <div class="lbl">Qeydlər</div><div class="notes"><?= nl2br(axca_h($o['aciqlama'])) ?></div>
    <?php endif; ?>
  </section>

  <?php if ($imgs): ?>
  <section class="card"><h3>Şəkillər</h3>
    <div class="thumbs big">
      <?php foreach ($imgs as $im): $im = basename((string)$im); ?>
        <a href="uploads/orders/<?= axca_h(rawurlencode($im)) ?>" target="_blank" rel="noopener"><img src="uploads/orders/<?= axca_h(rawurlencode($im)) ?>" alt="" loading="lazy"></a>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>

  <?php
  /* ---- zaman xətti ---- */
  $tlEv = [];
  [$enT2] = o_entry($o); if ($enT2 !== '') $tlEv[] = [$enT2, 'Sifariş daxil oldu', ''];
  foreach ($tasks as $t) {
    if (!empty($t['baslama']) && $t['status'] !== 'gozleyir') $tlEv[] = [(string)$t['baslama'], $t['ad'] . ' başladı', $tkUsers[(int)($t['icraci'] ?? 0)]['login'] ?? ''];
    if (!empty($t['bitme']) && $t['status'] === 'bitdi') $tlEv[] = [(string)$t['bitme'], $t['ad'] . ' bitdi', $tkUsers[(int)($t['bitirdi_user'] ?? 0)]['login'] ?? ($tkUsers[(int)($t['icraci'] ?? 0)]['login'] ?? '')];
  }
  if (d_table($conn, 'kenar_is')) {
    $knN = kn_type_names();
    foreach (d_rows($conn, "SELECT * FROM kenar_is WHERE sifaris_id=$id AND status<>'legv'") as $k) {
      $nm = $knN[$k['tip']] ?? 'Kənar';
      if (!empty($k['created_at'])) $tlEv[] = [(string)$k['created_at'], $nm . ': təchizatçıya göndərildi' . ($k['tedarukcu'] !== '' ? ' (' . $k['tedarukcu'] . ')' : ''), ''];
      if (!empty($k['tesdiq_at'])) $tlEv[] = [(string)$k['tesdiq_at'], $nm . ': təchizatçı təsdiqlədi', ''];
      if (!empty($k['hazir_at'])) $tlEv[] = [(string)$k['hazir_at'], $nm . ': təchizatçıda hazırdır', ''];
      if (!empty($k['qebul_at'])) $tlEv[] = [(string)$k['qebul_at'], $nm . ': fabrikə çatdı', ''];
    }
  }
  usort($tlEv, fn($a, $b) => strcmp($a[0], $b[0]));
  if (count($tlEv) > 1): $tlPrev = null; ?>
  <section class="card"><h3><i class="bi bi-clock-history"></i> Zaman xətti</h3>
    <?php foreach ($tlEv as [$tm, $tx, $who]):
        $gap = $tlPrev ? (strtotime($tm) - strtotime($tlPrev)) : 0; $tlPrev = $tm;
        $gTxt = $gap >= 60 ? o_dur((int)$gap) . ' sonra' : ''; ?>
      <div class="kv" style="align-items:center">
        <span><b><?= axca_h($tx) ?></b><?= $who !== '' ? ' <small class="muted">· ' . axca_h($who) . '</small>' : '' ?></span>
        <span class="muted" style="font-size:13px;text-align:right"><?= axca_h(o_dt($tm)) ?><?= $gTxt !== '' ? '<br><small' . ($gap >= 2 * 86400 ? ' style="color:#c0392b"' : '') . '>' . $gTxt . '</small>' : '' ?></span>
      </div>
    <?php endforeach; ?>
  </section>
  <?php endif; ?>

  <?php $ordProbs = tk_ensure($conn) ? (function () use ($conn, $id) { ie_ensure($conn); return d_rows($conn, "SELECT p.*, u.login AS uad, c.ad AS src_ad, h.ad AS hedef_ad FROM is_emri_problem p LEFT JOIN users u ON u.id=p.user_id LEFT JOIN sifaris_tapshiriq c ON c.id=p.tapshiriq_id LEFT JOIN sifaris_tapshiriq h ON h.id=p.hedef_id WHERE p.sifaris_id=" . (int)$id . " ORDER BY p.id DESC LIMIT 30"); })() : []; ?>
  <?php if ($ordProbs): ?><section class="card" style="border-left:4px solid #c0392b"><h3>⚠️ Problemlər və geri qaytarmalar</h3>
    <?php foreach ($ordProbs as $op): ?><div style="padding:6px 0;border-bottom:1px solid var(--border)"><b><?= axca_h(ie_state_text($op)) ?></b> · <?= axca_h($op['src_ad'] ?? '') ?> · <?= axca_h(ie_types()[$op['novu']] ?? '') ?><br><small class="muted"><?= axca_h($op['uad'] ?? '') ?> · <?= axca_h(o_dt((string)$op['created_at'])) ?><?= !empty($op['yoxla_at']) ? ' · yoxlandı ' . axca_h(o_dt((string)$op['yoxla_at'])) : '' ?><?= !empty($op['hell_at']) ? ' · bağlandı ' . axca_h(o_dt((string)$op['hell_at'])) : '' ?></small><?= trim((string)$op['qeyd']) !== '' ? '<div>' . nl2br(axca_h($op['qeyd'])) . '</div>' : '' ?><?= trim((string)($op['yoxla_qeyd'] ?? '')) !== '' ? '<div style="font-size:13px"><b>Yoxlama:</b> ' . axca_h($op['yoxla_qeyd']) . '</div>' : '' ?></div><?php endforeach; ?>
  </section><?php endif; ?>

  <?php an_ensure($conn); $anL = an_order_lines($conn, (int)$id); $anAll = an_materials($conn); ?>
  <?php km_render($conn, $id, $kmFlash); ?>
  <section class="card" id="anbar"><h3><i class="bi bi-box-seam"></i> Material və aksesuar (anbar)</h3>
    <?php if ($flashOk && $flashOk[0] === 'anbar'): ?><div class="warn" style="margin-bottom:10px;background:#e8f7ee;color:#116b35;border-color:#9ad3b0"><?= axca_h($flashOk[1]) ?></div><?php endif; ?>
    <?php if (!$anL): ?><div class="muted" style="margin-bottom:8px">Bu sifarişdə anbardan götürüləcək material yoxdur.</div><?php else: ?>
    <div class="scroll"><table class="rt"><thead><tr><th>Material</th><th class="n">Lazım</th><th class="n">Verilib</th><th class="n">Anbarda</th><th>Vəziyyət</th><th></th></tr></thead><tbody>
    <?php $anShort = 0; foreach ($anL as $l): $aLeft = $l['miqdar'] - $l['verilen']; if ($l['short'] > 0) $anShort++; ?>
      <tr><td data-l="Material"><b><?= axca_h($l['ad']) ?></b></td><td class="n" data-l="Lazım"><?= an_fmt((float)$l['miqdar']) ?></td><td class="n" data-l="Verilib"><?= an_fmt((float)$l['verilen']) ?></td><td class="n" data-l="Anbarda"><?= an_fmt((float)$l['stok']) ?></td>
      <td data-l="Vəziyyət"><?php if ($l['status'] !== 'gozleyir' || $aLeft <= 0): ?><span class="pill" style="background:#dcfce7;color:#166534">✔ Verilib</span>
        <?php elseif ($l['short'] > 0): ?><span class="pill" style="background:#fee2e2;color:#991b1b">⚠ <?= (int)$l['short'] ?> çatmır</span><?= $l['res'] > 0 ? ' <small class="muted">' . (int)$l['res'] . ' ayrılıb</small>' : '' ?> <a href="alinmalilar.php"><small>Alınmalılar</small></a>
        <?php else: ?><span class="pill" style="background:#dbeafe;color:#1e40af">Ayrılıb (<?= (int)$l['res'] ?>)</span><?php endif; ?></td>
      <td><div style="display:flex;flex-direction:column;gap:4px;min-width:150px"><?php if ($l['status'] === 'gozleyir' && $aLeft > 0): ?>
        <form method="post" action="sifaris_bax.php?id=<?= (int)$id ?>" style="display:inline-flex;gap:4px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="anbar"><input type="hidden" name="act" value="issue"><input type="hidden" name="line" value="<?= (int)$l['id'] ?>"><input class="inp" type="number" step="any" name="q" min="0.001" max="<?= an_fmt((float)$aLeft) ?>" value="<?= max(1, min($aLeft, $l['stok'])) ?>" style="width:70px"><button class="btn ghost" type="submit">Anbardan ver</button></form>
        <form method="post" action="sifaris_bax.php?id=<?= (int)$id ?>" style="display:inline-flex;gap:4px" title="Lazım olan miqdarı dəyiş (0 = sil)"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="anbar"><input type="hidden" name="act" value="set"><input type="hidden" name="line" value="<?= (int)$l['id'] ?>"><input class="inp" type="number" step="any" name="q" min="0" value="<?= an_fmt((float)$l['miqdar']) ?>" style="width:70px"><button class="btn ghost" type="submit">✎ Miqdarı dəyiş</button></form><?php endif; ?></div></td></tr>
    <?php endforeach; ?></tbody></table></div>
    <?php if (array_filter($anL, fn($l) => $l['status'] === 'gozleyir' && $l['miqdar'] > $l['verilen'])): ?><form method="post" action="sifaris_bax.php?id=<?= (int)$id ?>" style="margin-top:8px" onsubmit="return confirm('Anbarda olan bütün materiallar sifarişə verilsin?')"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="anbar"><input type="hidden" name="act" value="issue_all"><button class="btn" type="submit">📦 Anbarda olanların hamısını ver</button></form><?php endif; ?>
    <?php endif; ?>
    <?php require_once __DIR__ . '/inc/usta_lib.php'; $usO = us_uzerinde($conn, 0, (int)$id); $usK = trim((string)(d_one($conn, 'SELECT sifaris_id k FROM sifarisler WHERE id=' . (int)$id)['k'] ?? '')); if ($usO): ?><div style="margin-top:12px"><b>Ustalarda</b><?php foreach ($usO as $usU => $usS) foreach ($usS as $usL) foreach ($usL as $usR): ?><div style="display:flex;gap:10px;flex-wrap:wrap;padding:6px 0;border-top:1px solid var(--border)"><span style="flex:1;min-width:170px"><?= axca_h(trim($usR['ad'] . ' ' . $usR['olcu'])) ?> · <?= axca_h(iz_ad($conn, (int)$usU)) ?></span><small class="muted">verilib <?= an_fmt((float)$usR['ver']) ?>, istifadə <?= an_fmt((float)$usR['ist']) ?>, qayıdıb <?= an_fmt((float)$usR['qay']) ?>, <b>üzərində <?= an_fmt((float)($usR['q'] + $usR['gonder'])) ?></b></small></div><?php endforeach; ?></div><?php endif; ?>
    <?php if ($anL && $usK !== ''): ?><a class="btn ghost" style="margin-top:8px" href="usta_aksesuar.php?sif=<?= urlencode($usK) ?>"><i class="bi bi-person-gear"></i> Ustaya təhvil ver</a><?php endif; ?>
    <form method="post" action="sifaris_bax.php?id=<?= (int)$id ?>" style="display:flex;gap:6px;flex-wrap:wrap;margin-top:10px;align-items:center"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="anbar"><input type="hidden" name="act" value="add">
      <select class="inp" name="mid" style="width:auto;max-width:260px" required><option value="">+ Material əlavə et</option><?php foreach ($anAll as $am): ?><option value="<?= (int)$am['id'] ?>"><?= axca_h($am['ad'] . (trim((string)($am['olcu'] ?? '')) !== '' ? ' — ' . $am['olcu'] : '')) ?> (qalıq <?= (int)$am['stok_say'] ?>)</option><?php endforeach; ?></select>
      <input class="inp" type="number" step="any" name="q" min="0.001" value="1" style="width:70px"><button class="btn ghost" type="submit">Əlavə et</button></form>
  </section>

  <section class="card"><h3>İş əmrləri</h3>
    <?php if ($flashOk && $flashOk[0] === 'task'): ?><div class="warn" style="margin-bottom:10px;background:#e8f7ee;color:#116b35;border-color:#9ad3b0"><?= axca_h($flashOk[1]) ?></div><?php endif; ?>
    <?php if (!$tasks): ?>
      <div class="muted" style="margin-bottom:8px">Bu sifariş üçün iş əmri yaranmayıb.</div>
      <form method="post" action="sifaris_bax.php?id=<?= (int)$id ?>"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="task"><input type="hidden" name="act" value="create"><button class="btn" type="submit"><i class="bi bi-list-ol"></i> Kateqoriya şablonundan yarat</button></form>
    <?php else: $tn = 0; $tdone = count(array_filter($tasks, fn($t) => $t['status'] === 'bitdi')); ?>
      <div class="bar" style="height:8px;background:var(--border);border-radius:99px;overflow:hidden;margin-bottom:10px"><div style="height:100%;width:<?= (int)round($tdone / count($tasks) * 100) ?>%;background:#1f9d55"></div></div>
      <?php foreach ($tasks as $t): $tn++; [$lab, $bgc, $fgc] = tk_status_label((string)$t['status']); ?>
        <div class="kv" style="align-items:center;flex-wrap:wrap">
          <span style="color:var(--text)"><b><?= $tn ?>. <?= axca_h($t['ad']) ?></b><br><small class="muted"><?= axca_h(tk_target_label($tkUsers, $tkRoles, (string)$t['usta_ids'], (string)$t['rollar'], (int)($t['stansiya_id'] ?? 0) > 0 ? st_name($conn, (int)$t['stansiya_id']) : '')) ?><?php if ((int)($t['icraci'] ?? 0) > 0): ?> · icraçı: <?= axca_h($tkUsers[(int)$t['icraci']]['login'] ?? '—') ?><?php endif; ?><?php if ($t['bitme']): ?> · bitdi <?= axca_h(substr((string)$t['bitme'], 0, 16)) ?><?php elseif ($t['baslama']): ?> · başladı <?= axca_h(substr((string)$t['baslama'], 0, 16)) ?><?php endif; ?></small></span>
          <b style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;justify-content:flex-end"><span class="pill" style="background:<?= $bgc ?>;color:<?= $fgc ?>"><?= axca_h($lab) ?></span>
            <?php if (!empty($t['baslama']) && $t['status'] !== 'gozleyir'): $bs = (int)strtotime((string)$t['baslama']); $bt = $t['status'] === 'bitdi' && !empty($t['bitme']) ? (int)strtotime((string)$t['bitme']) : time(); ?><small class="muted" style="font-weight:400">başladı <?= axca_h(o_dt((string)$t['baslama'])) ?><?= $t['status'] === 'bitdi' ? ' · bitdi ' . axca_h(o_dt((string)$t['bitme'])) . ' · icra ' : ' · keçib ' ?><b><?= axca_h(o_dur($bt - $bs)) ?></b></small><?php endif; ?>
            <?php if ($t['status'] !== 'bitdi'): ?>
            <form method="post" action="sifaris_bax.php?id=<?= (int)$id ?>" style="display:inline-flex;gap:4px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="task"><input type="hidden" name="tid" value="<?= (int)$t['id'] ?>">
              <?php if ($t['status'] === 'gozleyir'): ?><button class="btn ghost" name="act" value="force" type="submit" title="Sıranı gözləmədən aktiv et"><i class="bi bi-lightning"></i></button><?php endif; ?>
              <?php if ($t['status'] !== 'gozleyir'): ?><button class="btn ghost" name="act" value="finish" type="submit" onclick="return confirm('Bitmiş say?')" title="Bitdi"><i class="bi bi-check2"></i></button><?php endif; ?>
            </form><?php else: ?>
            <form method="post" action="sifaris_bax.php?id=<?= (int)$id ?>" style="display:inline-flex"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="task"><input type="hidden" name="tid" value="<?= (int)$t['id'] ?>"><button class="btn ghost" name="act" value="reopen" type="submit" onclick="return confirm('Bu addım geri alınsın? Tapşırıq yenidən aktiv olacaq.')" title="Geri al"><i class="bi bi-arrow-counterclockwise"></i></button></form><?php endif; ?></b>
        </div>
        <?php if (trim((string)($t['qrup'] ?? '')) !== '' && !in_array($t['status'], ['icrada', 'bitdi'], true)):
          $alts = d_rows($conn, "SELECT id, ad FROM kateqoriya_is_emrleri WHERE kateqoriya_id=" . (int)$t['kateqoriya_id'] . " AND aktiv=1 AND qrup='" . $conn->real_escape_string((string)$t['qrup']) . "' ORDER BY sira, id");
          if (count($alts) > 1): ?>
        <form method="post" action="sifaris_bax.php?id=<?= (int)$id ?>" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin:-2px 0 8px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="task"><input type="hidden" name="act" value="swap"><input type="hidden" name="qrup" value="<?= axca_h((string)$t['qrup']) ?>">
          <span class="muted" style="font-size:12px">Növü:</span>
          <select class="inp" name="step" style="width:auto"><?php foreach ($alts as $al): ?><option value="<?= (int)$al['id'] ?>" <?= (int)$al['id'] === (int)$t['sablon_id'] ? 'selected' : '' ?>><?= axca_h($al['ad']) ?></option><?php endforeach; ?></select>
          <button class="btn ghost" type="submit"><i class="bi bi-arrow-repeat"></i> Dəyiş</button></form>
        <?php endif; endif; ?>
        <?php if (in_array($t['status'], ['aktiv', 'icrada'], true) && kn_event_of((string)$t['nov']) === 'tesdiq'):
            $knRow = d_one($conn, "SELECT id, tedarukcu FROM kenar_is WHERE sifaris_id=" . (int)$id . " AND status='gonderildi' ORDER BY id DESC LIMIT 1"); ?>
          <div style="margin:6px 0 8px;padding:10px 12px;background:#fff8e6;border:1px solid #f2d27a;border-radius:10px">
            <?php if ($knRow): ?>
              <form method="post" action="kenar_isler.php" onsubmit="return confirm('Təchizatçı təsdiqləmiş kimi qeyd olunsun? Sürücüyə götürmək işi düşəcək.')" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="tesdiq"><input type="hidden" name="id" value="<?= (int)$knRow['id'] ?>"><input type="hidden" name="back" value="sifaris_bax.php?id=<?= (int)$id ?>">
                <span><b><?= axca_h($knRow['tedarukcu']) ?></b> linkdə təsdiqləməyibsə, buradan əl ilə təsdiqləyin:</span>
                <input class="inp" type="date" name="tarix" style="width:auto" title="Hazır olma tarixi (istəyə bağlı)">
                <button class="btn" type="submit"><i class="bi bi-check2-circle"></i> Təchizatçı təsdiqlədi</button></form>
            <?php else: ?><span class="muted">Təchizatçıya hesabat göndərilməyib.</span><?php endif; ?>
          </div>
        <?php endif; ?>
        <?php if ($t['status'] !== 'bitdi'): $tR = tk_roles_unpack((string)$t['rollar']); $tU = array_filter(array_map('intval', explode(',', (string)$t['usta_ids']))); ?>
        <details style="margin:-2px 0 8px"><summary class="muted" style="cursor:pointer;font-size:12px">Kimə getsin? (bu sifariş üçün dəyiş)</summary>
          <form method="post" action="sifaris_bax.php?id=<?= (int)$id ?>" style="margin-top:6px"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="task"><input type="hidden" name="act" value="assign"><input type="hidden" name="tid" value="<?= (int)$t['id'] ?>">
            <div class="chips"><?php foreach ($tkRoles as $rn => $rl): if (empty($tkHold[$rn]) && !in_array($rn, $tR, true)) continue; ?><label class="chipcb"><input type="checkbox" name="rollar[]" value="<?= axca_h($rl) ?>" <?= in_array($rn, $tR, true) ? 'checked' : '' ?>><span><?= axca_h($rl) ?></span></label><?php endforeach; ?></div>
            <div class="chips" style="margin-top:6px"><?php foreach ($tkUsers as $uid2 => $u2): ?><label class="chipcb"><input type="checkbox" name="usta[]" value="<?= $uid2 ?>" <?= in_array($uid2, $tU, true) ? 'checked' : '' ?>><span><?= axca_h($u2['login']) ?></span></label><?php endforeach; ?></div>
            <button class="btn" type="submit" style="margin-top:8px"><i class="bi bi-check2"></i> Saxla</button></form>
          <div style="margin-top:12px;padding-top:10px;border-top:1px dashed var(--border)"><b style="font-size:13px">🤝 Köməkçi işçilər (eyni işdə birgə işləyirlər)</b>
            <div style="margin:6px 0;display:flex;gap:6px;flex-wrap:wrap"><?php $tK = tk_komek($t); foreach ($tK as $ku): ?><span class="pill" style="background:#e8f7ee;color:#166534"><?= axca_h($tkUsers[$ku]['login'] ?? ('#' . $ku)) ?>
              <form method="post" action="sifaris_bax.php?id=<?= (int)$id ?>" style="display:inline;margin:0"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="task"><input type="hidden" name="act" value="komek_del"><input type="hidden" name="tid" value="<?= (int)$t['id'] ?>"><input type="hidden" name="user" value="<?= $ku ?>"><button type="submit" style="background:none;border:0;cursor:pointer;color:#b91c1c;font-weight:700" title="Çıxar">×</button></form></span><?php endforeach; if (!$tK) echo '<span class="muted" style="font-size:12px">Yoxdur</span>'; ?></div>
            <form method="post" action="sifaris_bax.php?id=<?= (int)$id ?>"><input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="task"><input type="hidden" name="act" value="komek_add"><input type="hidden" name="tid" value="<?= (int)$t['id'] ?>">
              <div class="chips"><?php $presB = st_present_today($conn); $ordB = $tkUsers; uksort($ordB, fn($a, $b) => (isset($presB[$b]) <=> isset($presB[$a])) ?: strcasecmp($tkUsers[$a]['login'], $tkUsers[$b]['login'])); foreach ($ordB as $uk => $uv): if (in_array($uk, $tK, true)) continue; ?><label class="chipcb"><input type="checkbox" name="usta[]" value="<?= $uk ?>"><span><?= isset($presB[$uk]) ? '🟢 ' : '' ?><?= axca_h($uv['login']) ?></span></label><?php endforeach; ?></div>
              <button class="btn ghost" type="submit" style="margin-top:6px">＋ Köməkçi əlavə et</button></form></div></details>
        <?php endif; ?>
      <?php endforeach; ?>
    <?php endif; ?>
  </section>

  <?php if ($bolme): ?>
  <section class="card"><h3>Bölmələr üzrə status</h3>
    <?php foreach ($bolme as $b): ?>
      <div class="kv"><span><?= axca_h($b['ad']) ?></span><b><?php $kt = isset(kn_type_names()[$b['bslug'] ?? '']) ? kn_bolme_status($conn, (int)$id, $b['bslug']) : ''; echo $kt !== '' ? '<span class="pill" style="background:var(--border);color:var(--text)">' . axca_h($kt) . '</span>' : o_pill((string)$b['st'], $stMap); ?></b></div>
    <?php endforeach; ?>
  </section>
  <?php endif; ?>
</div>

<aside class="oside"><div class="card sticky">
  <h3>Ödəniş</h3>
  <?php if ($flashOk && $flashOk[0] === 'pay'): ?><div class="warn" style="margin-bottom:10px;background:#e8f7ee;color:#116b35;border-color:#9ad3b0"><?= axca_h($flashOk[1]) ?></div><?php endif; ?>
  <div class="sumrow"><span>Məbləğ</span><b><?= axca_h(d_money($total)) ?></b></div>
  <div class="sumrow"><span>Avans</span><b><?= axca_h(d_money($adv)) ?></b></div>
  <?php foreach ($pays as $p): ?>
    <div class="sumrow"><span><?= axca_h(substr((string)$p['dt'], 0, 10)) ?><?= $p['method'] !== '' ? ' · ' . axca_h($p['method']) : '' ?><?= $p['qeyd'] !== '' ? '<br><small class="muted">' . axca_h($p['qeyd']) . '</small>' : '' ?></span><b><?= axca_h(d_money((float)$p['am'])) ?></b></div>
  <?php endforeach; ?>
  <div class="sumrow big"><span>Qalıq</span><b style="color:var(<?= $left > 0.009 ? '--bad' : '--good' ?>)"><?= $left > 0.009 ? axca_h(d_money($left)) : '✓ ödənilib' ?></b></div>

  <?php if ($payOk): ?>
  <form method="post" action="sifaris_bax.php?id=<?= (int)$id ?>" style="margin-top:12px">
    <input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>"><input type="hidden" name="do" value="pay">
    <div class="lbl" style="margin-top:6px">Ödəniş əlavə et</div>
    <label>Məbləğ (AZN)<input type="number" step="0.01" name="mebleg" value="<?= $left > 0 ? axca_h(number_format($left, 2, '.', '')) : '' ?>" required></label>
    <label>Tarix<input type="datetime-local" name="pay_dt" value="<?= axca_h(date('Y-m-d\TH:i')) ?>"></label>
    <label>Üsul<select name="method" style="width:100%;padding:10px;margin-top:4px;border:1px solid var(--border);border-radius:8px;background:var(--surface);color:var(--text)"><option>Nağd</option><option>Kart</option><option>Köçürmə</option></select></label>
    <label>Qeyd<input name="qeyd" maxlength="255"></label>
    <button class="btn" type="submit" style="width:100%;justify-content:center;margin-top:12px">Əlavə et</button>
  </form>
  <?php endif; ?>
</div></aside>
</div>
<?php axca_layout_end();
