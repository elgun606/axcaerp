<?php
/**
 * sistem_temizle.php - Başlanğıc təmizliyi (admin): test sifarişləri, tapşırıqlar, satışlar, ödənişlər silinir; anbar qalıqları 0, tarixçə silinir.
 * Təhlükəsizlik: yalnız admin, CSRF, ƏVVƏL SQL ehtiyat nüsxə yüklənməlidir (60 dəq etibarlı), sonra «SIFIRLA» sözü yazılır.
 */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/dash_lib.php';
if (!in_array(strtolower((string)($_SESSION['rol'] ?? '')), ['admin', 'superadmin'], true)) { http_response_code(403); axca_layout_start('Başlanğıc təmizliyi', 'temizle'); echo '<div class="card">Bu səhifə yalnız admin üçündür.</div>'; axca_layout_end(); exit; }

/* [qrup => [cədvəl => 'del' | 'zero:sütun']] */
$PLAN = [
    'Satışlar və ödənişlər' => ['satis_odenisleri' => 'del', 'satis_manual' => 'del', 'satislar' => 'del', 'satis_icra_progress' => 'del'],
    'Sifarişlər və istehsalat' => ['sifarisler' => 'del', 'sifaris_tapshiriq' => 'del', 'sifaris_aksesuar' => 'del', 'sifaris_eta' => 'del', 'sifaris_muqavile' => 'del', 'sifaris_sekiller' => 'del',
        'sifaris_hesabat_bolmeleri' => 'del', 'sifaris_sikayet' => 'del', 'product_reservations' => 'del', 'is_emri' => 'del', 'is_emri_detallar' => 'del', 'is_emri_problem' => 'del', 'hesabatlar' => 'del',
        'kenar_is' => 'del', 'kenar_is_detal' => 'del', 'kenar_musteri_hesab' => 'del', 'tedaruk_hesab' => 'del', 'mdf_kesim_baslik' => 'del', 'mdf_kesim_detallar' => 'del', 'catdirilma_reys' => 'del', 'catdirilma_setir' => 'del', 'surucu_isler' => 'del',
        'surucu_mal' => 'del', 'surucu_hesab' => 'del', 'sex_cagiris' => 'del', 'musteri_ball' => 'del', 'admin_notifications' => 'del', 'qr_detal' => 'del', 'qr_paket' => 'del', 'qr_hadise' => 'del', 'alet_hereket' => 'del'],
    'Asistent: söhbət tarixçəsi, əməliyyat jurnalı, tapşırıqlar' => ['asist_msg' => 'del', 'asist_log' => 'del', 'asist_tapshiriq' => 'del'],
    'Xərclər və nisyələr' => ['gunluk_xercler' => 'del'],
    'Hazır məhsullar (siyahı, qalıq, tarixçə)' => ['product_stock' => 'del', 'product_history' => 'del', 'products' => 'del'],
    'Maya dəyəri: sabit aylıq xərclər (icarə, kommunal...) — yalnız qutunu işarələsəniz' => ['maya_sabit' => 'del'],
    'Anbar materialları: qalıq 0 və tarixçə' => ['materiallar' => 'zero:stok_say', 'material_history' => 'del', 'anbar_alis' => 'del', 'anbar_qebul' => 'del', 'usta_teh' => 'del', 'anbar_tesdiq' => 'del', 'anbar_silinen' => 'del'],
];
$exists = fn(string $t): bool => d_table($conn, $t);
$OPT = 'Maya dəyəri: sabit aylıq xərclər (icarə, kommunal...) — yalnız qutunu işarələsəniz'; $mayaOn = !empty($_POST['maya']);
$cnt = function (string $t, string $mode) use ($conn): int { if (str_starts_with($mode, 'zero:')) { $col = substr($mode, 5); return (int)(d_one($conn, "SELECT COUNT(*) n FROM `$t` WHERE `$col` <> 0")['n'] ?? 0); } return (int)(d_one($conn, "SELECT COUNT(*) n FROM `$t`")['n'] ?? 0); };
$me = (int)($_SESSION['user_id'] ?? 0);

/* 1) ehtiyat nüsxə: SQL fayl */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'backup') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) { http_response_code(400); exit('Sessiya xətası'); }
    @set_time_limit(300);
    $_SESSION['tmz_backup'] = time();
    header('Content-Type: application/sql; charset=utf-8'); header('Content-Disposition: attachment; filename="sistem_nusxe_' . date('Ymd_His') . '.sql"');
    echo "-- AXCA ERP ehtiyat nüsxə (təmizlikdən əvvəl) " . date('Y-m-d H:i:s') . "\n-- Bərpa: əvvəlcə cədvəllər mövcud olmalıdır (məsələn sistem özü yaradır), sonra bu faylı import edin.\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n";
    foreach ($PLAN as $tables) foreach ($tables as $t => $mode) {
        if (!$exists($t)) continue;
        echo "-- $t\n"; $cr = $conn->query("SHOW CREATE TABLE `$t`"); if ($cr && ($row = $cr->fetch_row())) echo preg_replace('/^CREATE TABLE/', 'CREATE TABLE IF NOT EXISTS', (string)$row[1]) . ";\n";
        $rs = $conn->query("SELECT * FROM `$t`", MYSQLI_USE_RESULT);
        if ($rs) { $cols = null; while ($r = $rs->fetch_assoc()) { if ($cols === null) $cols = '`' . implode('`,`', array_keys($r)) . '`';
            $vals = array_map(fn($v) => $v === null ? 'NULL' : "'" . $conn->real_escape_string((string)$v) . "'", array_values($r));
            echo (str_starts_with($mode, 'zero:') ? "REPLACE" : "INSERT") . " INTO `$t` ($cols) VALUES (" . implode(',', $vals) . ");\n"; } $rs->free(); }
        echo "\n";
    }
    echo "SET FOREIGN_KEY_CHECKS=1;\n"; exit;
}

/* 2) təmizlik */
$result = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'reset') {
    $okB = !empty($_SESSION['tmz_backup']) && time() - (int)$_SESSION['tmz_backup'] < 3600;
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) $result = [false, 'Sessiya xətası, səhifəni yeniləyin.', []];
    elseif (trim((string)($_POST['phrase'] ?? '')) !== 'SIFIRLA') $result = [false, 'Təsdiq sözü düzgün yazılmayıb (SIFIRLA).', []];
    elseif (!$okB) $result = [false, 'Əvvəlcə ehtiyat nüsxəni yükləyin (60 dəqiqə ərzində).', []];
    else {
        $log = []; $conn->query('SET FOREIGN_KEY_CHECKS=0');
        foreach ($PLAN as $g => $tables) foreach ($tables as $t => $mode) {
            if ($g === $OPT && !$mayaOn) continue;
            if (!$exists($t)) continue; $n = $cnt($t, $mode);
            if (str_starts_with($mode, 'zero:')) { $col = substr($mode, 5); $ok = $conn->query("UPDATE `$t` SET `$col`=0"); }
            else { $ok = $conn->query("DELETE FROM `$t`"); if ($ok) @$conn->query("ALTER TABLE `$t` AUTO_INCREMENT=1"); }
            $log[] = [$t, $mode, $n, (bool)$ok, $ok ? '' : $conn->error];
        }
        $conn->query('SET FOREIGN_KEY_CHECKS=1'); unset($_SESSION['tmz_backup']);
        error_log('sistem_temizle: admin user ' . $me . ' təmizlik etdi: ' . json_encode(array_map(fn($l) => [$l[0], $l[2], $l[3]], $log)));
        $result = [true, 'Təmizlik tamamlandı.', $log];
    }
}
$bk = !empty($_SESSION['tmz_backup']) && time() - (int)$_SESSION['tmz_backup'] < 3600; $tok = axca_csrf();
axca_layout_start('Başlanğıc təmizliyi', 'temizle');
?>
<h1 style="margin:0 0 6px">🧹 Başlanğıc təmizliyi</h1>
<div class="muted" style="font-size:14px;margin-bottom:12px">Sistemi real işə başlamazdan əvvəl test məlumatından təmizləyir. <b>Geri qaytarılmazdır</b>, ona görə əvvəlcə ehtiyat nüsxə yüklənməlidir. İşçilər, maaşlar və maaş ödənişləri, giriş-çıxış, müştərilər, material adları, xərc növləri, anbarlar, masalar <b>silinmir</b>.</div>
<?php if ($result): ?><div class="warn" style="background:<?= $result[0] ? '#e8f7ee;color:#116b35;border-color:#9ad3b0' : '#fdecea;color:#7f1d1d;border-color:#f5b5b0' ?>"><b><?= axca_h($result[1]) ?></b></div>
<?php if ($result[2]): ?><div class="card" style="padding:0;margin:10px 0"><table class="rt"><thead><tr><th>Cədvəl</th><th>Əməliyyat</th><th class="n">Təsirlənən sətir</th><th>Nəticə</th></tr></thead><tbody>
<?php foreach ($result[2] as [$t, $mode, $n, $ok, $err]): ?><tr><td><?= axca_h($t) ?></td><td><?= str_starts_with($mode, 'zero:') ? 'qalıq 0' : 'silindi' ?></td><td class="n"><?= (int)$n ?></td><td><?= $ok ? '✔' : '❌ ' . axca_h($err) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; endif; ?>

<?php foreach ($PLAN as $g => $tables): ?>
<div class="card" style="padding:0;margin-bottom:12px"><div style="padding:10px 14px;font-weight:800"><?= axca_h($g) ?></div><table class="rt"><thead><tr><th>Cədvəl</th><th>Əməliyyat</th><th class="n">Hazırda</th></tr></thead><tbody>
<?php foreach ($tables as $t => $mode): if (!$exists($t)) continue; $n = $cnt($t, $mode); ?>
<tr><td><?= axca_h($t) ?></td><td><?= str_starts_with($mode, 'zero:') ? 'qalıq sütunu 0 olur (' . axca_h(substr($mode, 5)) . ')' : 'bütün sətirlər silinir' ?></td><td class="n"><?= $n ?></td></tr>
<?php endforeach; ?></tbody></table></div>
<?php endforeach; ?>

<div class="card" style="margin-bottom:12px">
  <b>1) Ehtiyat nüsxə</b> <?= $bk ? '<span style="color:#116b35;font-weight:700">✔ yüklənib, təmizlik açıqdır</span>' : '' ?>
  <div class="muted" style="font-size:13px;margin:4px 0 8px">Yuxarıdakı bütün cədvəllərin məlumatı .sql faylı kimi yüklənir. Faylı saxlayın, səhv olsa bərpa etmək olar.</div>
  <form method="post"><input type="hidden" name="csrf" value="<?= axca_h($tok) ?>"><input type="hidden" name="do" value="backup"><button class="btn" type="submit" onclick="setTimeout(()=>location.reload(),2500)"><i class="bi bi-download"></i> Ehtiyat nüsxəni yüklə (.sql)</button></form>
</div>
<div class="card" style="border-color:#f5b5b0;<?= $bk ? '' : 'opacity:.55' ?>">
  <b>2) Təmizlik</b>
  <form method="post" onsubmit="return confirm('Bütün test sifarişləri, satışlar, ödənişlər silinəcək və anbar qalıqları 0 olacaq. Davam edilsin?')" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:8px">
    <input type="hidden" name="csrf" value="<?= axca_h($tok) ?>"><input type="hidden" name="do" value="reset">
    <label style="flex-basis:100%;font-size:13px"><input type="checkbox" name="maya" value="1"> Maya dəyərindəki <b>sabit aylıq xərclər</b> də silinsin (icarə, kommunal və s.; ayrı-ayrı da silmək olar)</label>
    <input class="inp" name="phrase" placeholder="SIFIRLA yazın" autocomplete="off" style="width:180px" <?= $bk ? '' : 'disabled' ?>>
    <button class="btn danger" type="submit" <?= $bk ? '' : 'disabled' ?>>Hər şeyi sıfırla</button>
    <?php if (!$bk): ?><span class="muted" style="font-size:13px">Əvvəlcə 1-ci addımı edin.</span><?php endif; ?>
  </form>
</div>
<?php axca_layout_end(); ?>
