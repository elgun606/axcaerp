<?php
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff();
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/orders_lib.php';
require_once __DIR__ . '/inc/status_lib.php';
require_once __DIR__ . '/inc/cat_lib.php';
require_once __DIR__ . '/inc/tasks_lib.php';
require_once __DIR__ . '/inc/musteri_lib.php';
o_created_ensure($conn);
if (isset($_GET['lookup'])) {
    header('Content-Type: application/json; charset=utf-8');
    $kk = cu_key((string)$_GET['lookup']); $r = ['found' => false];
    if (strlen($kk) === 9) { $xx = cu_all($conn, $kk)[$kk] ?? null; if ($xx) $r = ['found' => true, 'ad' => $xx['ad'], 'say' => $xx['say'], 'seviye' => $xx['seviye']['ad'], 'reng' => $xx['seviye']['reng'], 'endirim' => (float)$xx['seviye']['endirim'], 'hediyye' => $xx['seviye']['hediyye'], 'ballar' => $xx['ballar'], 'borc' => round($xx['qaliq'], 2), 'k' => $kk]; }
    echo json_encode($r, JSON_UNESCAPED_UNICODE); exit;
}

$HAS_RES = o_ensure_reservations($conn);
$PROD_CAT_COL = d_pick($conn, 'products', ['kateqoriya_id', 'kategoriya_id', 'category_id', 'cat_id']);

/* ---------- AJAX: hazır məhsul üzrə anbar/stok ---------- */
if (($_GET['ajax'] ?? '') === 'ready_info') {
    header('Content-Type: application/json; charset=utf-8');
    $pid = (int)($_GET['product_id'] ?? 0);
    if ($pid <= 0) { echo json_encode(['ok' => false]); exit; }
    $p = d_one($conn, "SELECT id, ad, qiymet FROM products WHERE id=$pid LIMIT 1");
    if (!$p) { echo json_encode(['ok' => false]); exit; }
    $anbarJoin = d_table($conn, 'anbarlar') ? 'LEFT JOIN anbarlar a ON a.id = ps.anbar_id' : '';
    $anbarAd = d_table($conn, 'anbarlar') ? "COALESCE(a.ad, CONCAT('Anbar #', ps.anbar_id))" : "CONCAT('Anbar #', ps.anbar_id)";
    $res = $HAS_RES ? "COALESCE((SELECT SUM(qty) FROM product_reservations pr WHERE pr.product_id=ps.product_id AND pr.anbar_id=ps.anbar_id AND pr.state='reserved'),0)" : '0';
    $ware = []; $avail = 0;
    foreach (d_rows($conn, "SELECT ps.anbar_id, $anbarAd AS ad, ps.say AS physical, $res AS reserved
                            FROM product_stock ps $anbarJoin WHERE ps.product_id=$pid AND ps.say>0 ORDER BY ps.say DESC") as $r) {
        $a = max(0, (int)$r['physical'] - max(0, (int)$r['reserved']));
        $avail += $a;
        $ware[] = ['id' => (int)$r['anbar_id'], 'ad' => (string)$r['ad'], 'physical' => (int)$r['physical'], 'reserved' => (int)$r['reserved'], 'available' => $a];
    }
    echo json_encode(['ok' => true, 'price' => (float)$p['qiymet'], 'available' => $avail, 'warehouses' => $ware], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---------- Siyahılar ---------- */
$cats = cat_all($conn, true);

$ready = [];
if (d_table($conn, 'products')) {
    $reservedSql = $HAS_RES ? "LEFT JOIN (SELECT product_id, SUM(qty) AS rs FROM product_reservations WHERE state='reserved' GROUP BY product_id) r ON r.product_id = p.id" : '';
    $rsCol = $HAS_RES ? 'COALESCE(r.rs,0)' : '0';
    $stockJoin = d_table($conn, 'product_stock') ? 'LEFT JOIN product_stock ps ON ps.product_id = p.id' : '';
    $stockCol = d_table($conn, 'product_stock') ? 'COALESCE(SUM(ps.say),0)' : '0';
    $ready = d_rows($conn, "SELECT p.id, p.ad, p.qiymet, $stockCol AS phys, $rsCol AS rs
                            FROM products p $stockJoin $reservedSql " . (d_col($conn, 'products', 'arxiv') ? 'WHERE p.arxiv=0 ' : '') . "GROUP BY p.id ORDER BY p.ad ASC");
}

$matsByCat = function (string $like) use ($conn): array {
    if (!d_table($conn, 'material_kateqoriyalar') || !d_table($conn, 'materiallar')) return [];
    $l = $conn->real_escape_string($like);
    $c = d_one($conn, "SELECT id FROM material_kateqoriyalar WHERE ad LIKE '%$l%' LIMIT 1");
    if (!$c) return [];
    return d_rows($conn, 'SELECT id, ad, ' . (d_col($conn, 'materiallar', 'olcu') ? 'olcu' : "'' AS olcu") . ' FROM materiallar WHERE kateqoriya_id=' . (int)$c['id'] . ' ORDER BY ad ASC');
};
$laminants = $matsByCat('laminant');
$membrans  = $matsByCat('membran');
$cncTex    = $matsByCat('cnc');
$akCats = d_table($conn, 'material_kateqoriyalar') ? d_rows($conn, 'SELECT id, ad FROM material_kateqoriyalar ORDER BY ad ASC') : [];
$akMats = d_table($conn, 'materiallar') ? d_rows($conn, 'SELECT id, ad, kateqoriya_id, ' . (d_col($conn, 'materiallar', 'olcu') ? 'olcu' : "'' AS olcu") . ' FROM materiallar ORDER BY ad ASC') : [];
$anFree = []; $anStok = [];
if ($akMats) { try { require_once __DIR__ . '/inc/anbar_lib.php'; $anM = an_materials($conn); $anD = an_demand($conn, $anM); foreach ($anM as $anId => $anR) { $anFree[$anId] = an_free($anM, $anD, $anId); $anStok[$anId] = (int)$anR['stok_say']; } } catch (Throwable $e) { error_log('anbar: ' . $e->getMessage()); } }

/* ---------- POST ---------- */
$err = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!axca_csrf_ok($_POST['csrf'] ?? '')) {
        $err = 'Sessiya xətası. Səhifəni yeniləyib yenidən cəhd edin.';
    } else {
        $type = (string)($_POST['order_type'] ?? '');
        $musteri = trim((string)($_POST['musteri_adi'] ?? ''));
        $telefon = trim((string)($_POST['telefon'] ?? ''));
        $unvan   = trim((string)($_POST['unvan'] ?? ''));
        $tarix   = trim((string)($_POST['tarix'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tarix)) $tarix = date('Y-m-d');
        $aciqlama = trim((string)($_POST['aciqlama'] ?? ''));
        $avans = max(0, o_float($_POST['avans'] ?? 0));
        $en = o_float($_POST['en'] ?? 0); $der = o_float($_POST['derinlik'] ?? 0); $hun = o_float($_POST['hundurluk'] ?? 0);
        $metalR = trim((string)($_POST['metal_rengi'] ?? '')); $lamR = trim((string)($_POST['laminant_rengi'] ?? ''));
        $mdfR = trim((string)($_POST['mdf_rengi'] ?? ''));
        $newId = 0; $title = ''; $katStr = ''; $qiymet = 0.0;

        if ($telefon === '') {
            $err = 'Telefon nömrəsi boş ola bilməz.';
        } elseif ($type === 'ready') {
            /* ===== HAZIR MƏHSUL ===== */
            $pid = (int)($_POST['ready_product_id'] ?? 0);
            $qty = max(1, (int)($_POST['ready_qty'] ?? 1));
            $anbar = (int)($_POST['ready_anbar_id'] ?? 0);
            $delta = o_float($_POST['ready_price_delta'] ?? 0);
            $selCols = 'ad, qiymet, en, derinlik, hundurluk, metal_rengi, laminant_rengi' . ($PROD_CAT_COL ? ", `$PROD_CAT_COL` AS pc" : '');
            $prod = $pid > 0 ? d_one($conn, "SELECT $selCols FROM products WHERE id=$pid LIMIT 1") : [];
            if (!$prod) {
                $err = 'Hazır məhsul seçilməyib.';
            } elseif (!$HAS_RES) {
                $err = 'Rezerv sistemi aktiv deyil (product_reservations).';
            } else {
                $title = (string)$prod['ad'];
                $en = (float)$prod['en']; $der = (float)$prod['derinlik']; $hun = (float)$prod['hundurluk'];
                $metalR = (string)$prod['metal_rengi']; $lamR = (string)$prod['laminant_rengi'];
                if ($PROD_CAT_COL && (int)($prod['pc'] ?? 0) > 0) $katStr = (string)(int)$prod['pc'];
                $qiymet = max(0, (float)$prod['qiymet'] + $delta);

                $ph = (int)(d_one($conn, "SELECT COALESCE(SUM(say),0) AS v FROM product_stock WHERE product_id=$pid")['v'] ?? 0);
                $rs = (int)(d_one($conn, "SELECT COALESCE(SUM(qty),0) AS v FROM product_reservations WHERE product_id=$pid AND state='reserved'")['v'] ?? 0);
                $avail = max(0, $ph - $rs);
                $inStock = $avail >= $qty;
                $status = $inStock ? o_status_id_like($conn, 'çatdırılmaya hazır', 0) : o_status_id_like($conn, 'yeni iş', 0);
                if (!$inStock) $aciqlama = trim($aciqlama . "\n[HAZIR REF] Stokda yoxdur. Tələb: $qty. Mövcud: $avail");
                $code = o_gen_code($conn, $telefon);

                $sqlIns = "INSERT INTO sifarisler (sifaris_id, musteri_adi, telefon, unvan, tarix, product_id, kateqoriya_id, miqdar, qiymet, satis, aciqlama, status, order_type, en, derinlik, hundurluk, metal_rengi, laminant_rengi)
                           VALUES (?,?,?,?,?,?,?,?,?,?,?,?,'ready',?,?,?,?,?)";
                if ($inStock && $anbar <= 0) {
                    $err = 'Stok var, anbar seçin (rezerv üçün lazımdır).';
                } elseif ($inStock) {
                    $conn->begin_transaction();
                    try {
                        $s1 = $conn->prepare('SELECT say FROM product_stock WHERE product_id=? AND anbar_id=? LIMIT 1 FOR UPDATE');
                        $s1->bind_param('ii', $pid, $anbar); $s1->execute();
                        $phys = (int)($s1->get_result()->fetch_assoc()['say'] ?? 0); $s1->close();
                        $s2 = $conn->prepare("SELECT COALESCE(SUM(qty),0) AS r FROM product_reservations WHERE product_id=? AND anbar_id=? AND state='reserved' FOR UPDATE");
                        $s2->bind_param('ii', $pid, $anbar); $s2->execute();
                        $resv = max(0, (int)($s2->get_result()->fetch_assoc()['r'] ?? 0)); $s2->close();
                        if ($phys - $resv < $qty) throw new Exception("Seçilən anbarda stok çatmır (anbarda: $phys, rezerv: $resv, tələb: $qty).");

                        $st = $conn->prepare($sqlIns);
                        if (!$st) throw new Exception('SQL xətası: ' . $conn->error);
                        $st->bind_param('sssssisiddsidddss', $code, $musteri, $telefon, $unvan, $tarix, $pid, $katStr, $qty, $qiymet, $avans, $aciqlama, $status, $en, $der, $hun, $metalR, $lamR);
                        if (!$st->execute()) throw new Exception('SQL xətası: ' . $st->error);
                        $newId = (int)$st->insert_id; $st->close();

                        $sr = $conn->prepare("INSERT INTO product_reservations (order_id, product_id, anbar_id, qty, state) VALUES (?,?,?,?, 'reserved')");
                        $sr->bind_param('iiii', $newId, $pid, $anbar, $qty);
                        if (!$sr->execute()) throw new Exception('Rezerv xətası: ' . $sr->error);
                        $sr->close();
                        $conn->commit();
                    } catch (Throwable $e) { $conn->rollback(); $newId = 0; $err = $e->getMessage(); }
                } else {
                    $st = $conn->prepare($sqlIns);
                    if (!$st) { $err = 'SQL xətası: ' . $conn->error; }
                    else {
                        $st->bind_param('sssssisiddsidddss', $code, $musteri, $telefon, $unvan, $tarix, $pid, $katStr, $qty, $qiymet, $avans, $aciqlama, $status, $en, $der, $hun, $metalR, $lamR);
                        if ($st->execute()) $newId = (int)$st->insert_id; else $err = 'SQL xətası: ' . $st->error;
                        $st->close();
                    }
                    if ($newId > 0) {
                        $scopes = [];
                        if ($katStr !== '') {
                            $scopes = array_slice(cat_scopes_for($conn, [(int)$katStr]), 0, 1);
                        }
                        wf_init_order_statuses($conn, $newId, $scopes);
                        ss_init_order($conn, $newId, $scopes);
                        if (!d_table($conn, 'sifaris_ready_progress')) {
                            $conn->query('CREATE TABLE IF NOT EXISTS sifaris_ready_progress (order_id INT PRIMARY KEY, metal_done TINYINT(1) NOT NULL DEFAULT 0, laminant_done TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
                        }
                        $sp = $conn->prepare('INSERT IGNORE INTO sifaris_ready_progress (order_id, metal_done, laminant_done) VALUES (?,0,0)');
                        if ($sp) { $sp->bind_param('i', $newId); $sp->execute(); $sp->close(); }
                    }
                }
            }
        } elseif ($type === 'custom') {
            /* ===== XÜSUSİ İSTEHSAL ===== */
            $title = trim((string)($_POST['custom_product_name'] ?? ''));
            $qiymet = max(0, o_float($_POST['qiymet'] ?? 0));
            $ids = [];
            foreach ((array)($_POST['kategoriya'] ?? []) as $k) { $k = (int)$k; if ($k > 0 && !in_array($k, $ids, true)) $ids[] = $k; }
            $katStr = implode(',', $ids);
            $catScopes = cat_scopes_for($conn, $ids);
            $has = fn(string $k) => in_array($k, $catScopes, true);
            $hasMdf = $has('mdf'); $hasMetal = $has('metal'); $hasCnc = $has('cnc'); $hasGlass = $has('suse');

            if ($title === '') {
                $err = 'Məhsulun adını yazın.';
            } else {
                if ($hasMdf && $mdfR !== '') $aciqlama = trim($aciqlama . "\nMDF rəngi: $mdfR");
                if (!$hasMdf) $mdfR = '';
                if ($hasMetal && $metalR !== '') $aciqlama = trim($aciqlama . "\nMetal rəngi: $metalR");
                if (!$hasMetal) $metalR = '';
                if ($hasCnc) {
                    $tid = (int)($_POST['cnc_texture_id'] ?? 0); $ttx = trim((string)($_POST['cnc_texture_text'] ?? ''));
                    if ($tid > 0) { $m = d_one($conn, "SELECT ad FROM materiallar WHERE id=$tid LIMIT 1"); if ($m) $aciqlama = trim($aciqlama . "\nCNC tekstura: " . $m['ad']); }
                    elseif ($ttx !== '') $aciqlama = trim($aciqlama . "\nCNC tekstura: $ttx");
                }
                if ($hasGlass) {
                    $gk = trim((string)($_POST['glass_kind'] ?? '')); $gt = trim((string)($_POST['glass_thickness'] ?? ''));
                    if ($gk !== '' || $gt !== '') $aciqlama = trim($aciqlama . "\nŞüşə/Güzgü: " . ($gk ?: '-') . ($gt !== '' ? " | Qalınlıq: {$gt}mm" : ''));
                }
                $lids = array_filter(array_map('intval', (array)($_POST['laminant_ids'] ?? [])), fn($v) => $v > 0);
                if ($lids) {
                    $nm = array_map(fn($r) => $r['ad'] . (trim((string)($r['olcu'] ?? '')) !== '' ? ' (' . $r['olcu'] . ')' : '') . ' ×' . max(1, (int)((array)($_POST['laminant_miqdar'] ?? []))[(int)$r['id']]), d_rows($conn, 'SELECT id, ad, ' . (d_col($conn, 'materiallar', 'olcu') ? 'olcu' : "'' AS olcu") . ' FROM materiallar WHERE id IN (' . implode(',', $lids) . ')'));
                    if ($nm) $aciqlama = trim($aciqlama . "\nLaminant materiallar: " . implode(', ', $nm));
                }
                $mid = (int)($_POST['membran_material_id'] ?? 0);
                if ($mid > 0) { $m = d_one($conn, "SELECT ad FROM materiallar WHERE id=$mid LIMIT 1"); if ($m) $aciqlama = trim($aciqlama . "\nMembran material: " . $m['ad']); }

                $code = o_gen_code($conn, $telefon); $qty = 1; $status = 0;
                $st = $conn->prepare("INSERT INTO sifarisler (sifaris_id, musteri_adi, telefon, unvan, tarix, custom_product_name, kateqoriya_id, miqdar, qiymet, satis, aciqlama, status, order_type, en, derinlik, hundurluk, metal_rengi, laminant_rengi)
                                      VALUES (?,?,?,?,?,?,?,?,?,?,?,?,'custom',?,?,?,?,?)");
                if (!$st) { $err = 'SQL xətası: ' . $conn->error; }
                else {
                    $st->bind_param('sssssssiddsidddss', $code, $musteri, $telefon, $unvan, $tarix, $title, $katStr, $qty, $qiymet, $avans, $aciqlama, $status, $en, $der, $hun, $metalR, $lamR);
                    if ($st->execute()) $newId = (int)$st->insert_id; else $err = 'SQL xətası: ' . $st->error;
                    $st->close();
                }
                if ($newId > 0) {
                    o_save_images($conn, $newId, 'sekil', 5);
                    o_save_images($conn, $newId, 'membran_texture_file', 1);
                    o_save_images($conn, $newId, 'cnc_texture_file', 1);
                    kn_ensure_bolme($conn);
                    wf_init_order_statuses($conn, $newId, $catScopes);
                    ss_init_order($conn, $newId, $catScopes);
                    try { require_once __DIR__ . '/inc/muqavile_lib.php'; mq_create($conn, $newId, (string)($_SESSION['login'] ?? '')); } catch (Throwable $e) { }
                    tk_create_for_order($conn, $newId, $ids, array_map('intval', (array)($_POST['tk_alt'] ?? [])));
                    kn_link_order($conn, $newId);

                    $ak = []; $akQ = (array)($_POST['aksesuar_miqdar'] ?? []);
                    foreach ((array)($_POST['aksesuar_material_id'] ?? []) as $akI => $akM) { $akM = (int)$akM; if ($akM > 0) $ak[$akM] = ($ak[$akM] ?? 0) + max(1, (int)($akQ[$akI] ?? 1)); }
                    $lamQ = (array)($_POST['laminant_miqdar'] ?? []);
                    foreach ((array)($_POST['laminant_ids'] ?? []) as $lmId) { $lmId = (int)$lmId; if ($lmId > 0) $ak[$lmId] = ($ak[$lmId] ?? 0) + max(1, (int)($lamQ[$lmId] ?? 1)); }
                    if ($ak && d_table($conn, 'sifaris_aksesuar')) {
                        require_once __DIR__ . '/inc/anbar_lib.php'; an_ensure($conn);
                        foreach ($ak as $akM => $akN) an_order_add($conn, $newId, (int)$akM, an_q($akN));
                        $hb = d_table($conn, 'hesabat_bolmeleri') ? d_one($conn, "SELECT id FROM hesabat_bolmeleri WHERE slug='aksesuar' LIMIT 1") : [];
                        if ($hb && d_table($conn, 'sifaris_hesabat_bolmeleri')) $conn->query('INSERT IGNORE INTO sifaris_hesabat_bolmeleri (sifaris_id, bolme_id) VALUES (' . $newId . ', ' . (int)$hb['id'] . ')');
                    }
                }
            }
        } else {
            $err = 'Sifariş növünü seçin.';
        }

        if ($newId > 0 && !empty($_POST['vasiteci'])) { require_once __DIR__ . '/inc/kenar_musteri_lib.php'; km_set_order($conn, $newId, true, round(o_float($_POST['vasiteci_qiymet'] ?? 0), 2)); }
        if ($newId > 0) {
            $ht = trim((string)($_POST['hazir_tarix'] ?? ''));
            if ($ht !== '') o_eta_set($conn, $newId, $ht, '', (string)($_SESSION['login'] ?? ''));
            if (d_table($conn, 'admin_notifications')) {
                $code2 = (string)(d_one($conn, "SELECT sifaris_id FROM sifarisler WHERE id=$newId")['sifaris_id'] ?? $newId);
                $body = "Müştəri: " . ($musteri ?: '-') . "\nTelefon: $telefon\nNöv: " . ($type === 'ready' ? 'Hazır məhsul' : 'Xüsusi istehsal') . "\nAd: $title" . ($avans > 0 ? "\nAvans: " . number_format($avans, 2, '.', '') . ' AZN' : '');
                $nt = $conn->prepare("INSERT INTO admin_notifications (type, title, body, link, to_user_id) VALUES ('order_new', ?, ?, ?, 0)");
                if ($nt) { $ttl = 'Yeni sifariş: ' . $code2; $lnk = 'sifaris_bax.php?id=' . $newId; $nt->bind_param('sss', $ttl, $body, $lnk); $nt->execute(); $nt->close(); }
            }
            try { require_once __DIR__ . '/inc/muqavile_lib.php'; mq_create($conn, $newId, (string)($_SESSION['login'] ?? '')); require_once __DIR__ . '/inc/tasks_lib.php'; tk_advance($conn, $newId); require_once __DIR__ . '/inc/wa_lib.php'; wa_notify($conn, $newId, 'qebul'); } catch (Throwable $e) { /* müqavilə sonra da yaradıla bilər */ }
            header('Location: sifaris_bax.php?id=' . $newId . '&yeni=1');
            exit;
        }
    }
}

$v = fn(string $k, string $d = '') => axca_h($_POST[$k] ?? $d);
$curType = (string)($_POST['order_type'] ?? '');
$selCats = array_map('intval', (array)($_POST['kategoriya'] ?? []));
$readyJs = array_map(fn($r) => ['id' => (int)$r['id'], 'price' => (float)$r['qiymet'], 'avail' => max(0, (int)$r['phys'] - (int)$r['rs'])], $ready);

axca_layout_start('Yeni sifariş', 'orders');
?>
<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
  <a class="btn ghost" href="sifarisler.php"><i class="bi bi-arrow-left"></i> Sifarişlər</a>
  <h1 style="margin:0">Yeni sifariş</h1>
</div>
<?php if ($err): ?><div class="warn" style="margin-top:12px;background:#fdecea;color:#7f1d1d;border-color:#f5b5b0"><?= axca_h($err) ?></div><?php endif; ?>

<form method="post" enctype="multipart/form-data" id="f" autocomplete="off">
<input type="hidden" name="csrf" value="<?= axca_h(axca_csrf()) ?>">
<div class="orderwrap">
<div class="omain">

  <section class="card">
    <h3><span class="num">1</span> Müştəri</h3>
    <div class="fgrid">
      <label>Ad, soyad<input name="musteri_adi" value="<?= $v('musteri_adi') ?>" placeholder="Məs: Əli Məmmədov"></label>
      <label>Telefon *<input name="telefon" id="telefon" value="<?= $v('telefon') ?>" inputmode="tel" placeholder="050 123 45 67" required><div id="cuBox" style="display:none;margin-top:6px;padding:8px 10px;border-radius:10px;background:#eef6ff;font-size:13px"></div></label>
      <label>Tarix<input type="date" name="tarix" value="<?= $v('tarix', date('Y-m-d')) ?>"></label>
      <label class="span2">Ünvan<input name="unvan" value="<?= $v('unvan') ?>" placeholder="Çatdırılma ünvanı"></label>
    </div>
  </section>

  <section class="card">
    <h3><span class="num">2</span> Sifariş növü</h3>
    <div class="seg" role="radiogroup">
      <label class="segopt"><input type="radio" name="order_type" value="ready" <?= $curType === 'ready' ? 'checked' : '' ?>><span><i class="bi bi-box-seam"></i><b>Hazır məhsul</b><small>Anbardakı məhsul, rezerv edilir</small></span></label>
      <label class="segopt"><input type="radio" name="order_type" value="custom" <?= $curType === 'custom' ? 'checked' : '' ?>><span><i class="bi bi-tools"></i><b>Xüsusi istehsal</b><small>Ölçü və rəngə görə hazırlanır</small></span></label>
    </div>
  </section>

  <!-- HAZIR -->
  <section class="card" id="sec_ready" style="display:none">
    <h3><span class="num">3</span> Hazır məhsul</h3>
    <div class="fgrid">
      <label class="span2">Məhsul
        <select name="ready_product_id" id="ready_product">
          <option value="">— seçin —</option>
          <?php foreach ($ready as $r): $av = max(0, (int)$r['phys'] - (int)$r['rs']); ?>
            <option value="<?= (int)$r['id'] ?>" <?= (int)($_POST['ready_product_id'] ?? 0) === (int)$r['id'] ? 'selected' : '' ?>><?= axca_h($r['ad']) ?> — <?= axca_h(d_money((float)$r['qiymet'])) ?> (mövcud: <?= $av ?>)</option>
          <?php endforeach; ?>
        </select>
      </label>
      <label>Say<input type="number" min="1" name="ready_qty" id="ready_qty" value="<?= $v('ready_qty', '1') ?>"></label>
      <label>Qiymət dəyişikliyi (+/−)<input type="number" step="0.01" name="ready_price_delta" id="ready_delta" value="<?= $v('ready_price_delta', '0') ?>"></label>
      <label class="span2" id="anbar_wrap">Anbar
        <select name="ready_anbar_id" id="ready_anbar"><option value="">—</option></select>
      </label>
    </div>
    <div id="ready_note" class="note" style="display:none"></div>
  </section>

  <!-- XÜSUSİ -->
  <section class="card" id="sec_custom" style="display:none">
    <h3><span class="num">3</span> Xüsusi istehsal</h3>
    <div class="fgrid">
      <label class="span2">Məhsulun adı *<input name="custom_product_name" value="<?= $v('custom_product_name') ?>" placeholder="Məs: Qarderob 3 qapılı"></label>
    </div>
    <div class="lbl">Kateqoriya (bir neçə seçə bilərsiniz)</div>
    <div class="chips" id="cats">
      <?php foreach ($cats as $c): ?>
        <label class="chipcb"><input type="checkbox" name="kategoriya[]" value="<?= (int)$c['id'] ?>" data-s="<?= axca_h(implode(',', $c['scopes'])) ?>" <?= in_array((int)$c['id'], $selCats, true) ? 'checked' : '' ?>><span><?= axca_h($c['ad']) ?></span></label>
      <?php endforeach; ?>
      <?php if (!$cats): ?><span class="muted">Kateqoriya tapılmadı.</span><?php endif; ?>
    </div>
    <div id="altgrp" style="display:none;margin:8px 0"></div>
    <div class="lbl">Ölçülər (sm)</div>
    <div class="fgrid g3">
      <label>En<input type="number" step="0.1" name="en" value="<?= $v('en') ?>"></label>
      <label>Dərinlik<input type="number" step="0.1" name="derinlik" value="<?= $v('derinlik') ?>"></label>
      <label>Hündürlük<input type="number" step="0.1" name="hundurluk" value="<?= $v('hundurluk') ?>"></label>
    </div>

    <div class="extra" id="x_mdf" style="display:none"><label>MDF rəngi<input name="mdf_rengi" value="<?= $v('mdf_rengi') ?>"></label></div>
    <div class="extra" id="x_metal" style="display:none"><label>Metal rəngi<input name="metal_rengi" value="<?= $v('metal_rengi') ?>"></label></div>
    <div class="extra" id="x_lam" style="display:none">
      <label>Laminant rəngi (qısa)<input name="laminant_rengi" value="<?= $v('laminant_rengi') ?>"></label>
      <?php if ($laminants): ?>
        <div class="lbl">Laminant materiallar</div>
        <input type="search" class="mini" placeholder="Axtar…" oninput="filterList(this,'lamlist')">
        <div class="checklist" id="lamlist">
          <?php foreach ($laminants as $m): ?>
            <?php $lf = (int)($anFree[(int)$m['id']] ?? 0); ?>
            <label style="display:flex;gap:6px;align-items:center"><input type="checkbox" name="laminant_ids[]" value="<?= (int)$m['id'] ?>" <?= in_array((int)$m['id'], array_map('intval', (array)($_POST['laminant_ids'] ?? [])), true) ? 'checked' : '' ?>> <span style="flex:1"><?= axca_h($m['ad']) ?><?= trim((string)($m['olcu'] ?? '')) !== '' ? ' <small style="opacity:.7">· ' . axca_h($m['olcu']) . '</small>' : '' ?></span>
              <small style="color:<?= $lf > 0 ? '#166534' : '#b45309' ?>"><?= $lf > 0 ? 'anbarda ' . $lf : 'anbarda yoxdur' ?></small>
              <input type="number" name="laminant_miqdar[<?= (int)$m['id'] ?>]" min="1" value="1" style="width:56px" title="Neçə vərəq lazımdır" aria-label="Miqdar"></label>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
    <div class="extra" id="x_mem" style="display:none">
      <?php if ($membrans): ?>
      <label>Membran material
        <select name="membran_material_id"><option value="">—</option>
          <?php foreach ($membrans as $m): ?><option value="<?= (int)$m['id'] ?>"><?= axca_h($m['ad']) ?></option><?php endforeach; ?>
        </select></label>
      <?php endif; ?>
      <label>Membran teksturası (şəkil)<input type="file" name="membran_texture_file" accept="image/*"></label>
    </div>
    <div class="extra" id="x_cnc" style="display:none">
      <div class="fgrid">
        <?php if ($cncTex): ?><label>CNC tekstura
          <select name="cnc_texture_id"><option value="">—</option>
            <?php foreach ($cncTex as $m): ?><option value="<?= (int)$m['id'] ?>"><?= axca_h($m['ad']) ?></option><?php endforeach; ?>
          </select></label><?php endif; ?>
        <label>və ya yazın<input name="cnc_texture_text" value="<?= $v('cnc_texture_text') ?>"></label>
        <label class="span2">Tekstura şəkli<input type="file" name="cnc_texture_file" accept="image/*"></label>
      </div>
    </div>
    <div class="extra" id="x_glass" style="display:none">
      <div class="fgrid">
        <label>Şüşə / güzgü növü<input name="glass_kind" value="<?= $v('glass_kind') ?>" placeholder="Məs: güzgü, tonlu şüşə"></label>
        <label>Qalınlıq (mm)<input type="number" step="0.5" name="glass_thickness" value="<?= $v('glass_thickness') ?>"></label>
      </div>
    </div>

    <?php if ($akMats): ?>
    <div class="lbl">Aksesuarlar</div>
    <div class="fgrid aks">
      <select id="ak_cat"><option value="">Bütün kateqoriyalar</option>
        <?php foreach ($akCats as $c): ?><option value="<?= (int)$c['id'] ?>"><?= axca_h($c['ad']) ?></option><?php endforeach; ?>
      </select>
      <select id="ak_mat"><option value="">Aksesuar seçin</option>
        <?php foreach ($akMats as $m): ?><option value="<?= (int)$m['id'] ?>" data-cat="<?= (int)$m['kateqoriya_id'] ?>" data-free="<?= (int)($anFree[(int)$m['id']] ?? 0) ?>" data-stok="<?= (int)($anStok[(int)$m['id']] ?? 0) ?>"><?= axca_h($m['ad'] . (trim((string)($m['olcu'] ?? '')) !== '' ? ' — ' . $m['olcu'] : '')) ?></option><?php endforeach; ?>
      </select>
      <button type="button" class="btn ghost" id="ak_add">Əlavə et</button>
    </div>
    <div class="chips" id="ak_list"></div>
    <?php endif; ?>

    <div class="lbl">Şəkillər (ən çox 5)</div>
    <input type="file" name="sekil[]" id="sekil" accept="image/*" multiple>
    <div class="thumbs" id="thumbs"></div>
  </section>

  <section class="card">
    <h3><span class="num">4</span> Qeyd</h3>
    <textarea name="aciqlama" rows="4" placeholder="Əlavə qeydlər, istəklər…"><?= $v('aciqlama') ?></textarea>
    <label class="lbl" style="display:block;margin-top:12px">Təxmini hazır olma tarixi <span style="color:var(--text2);font-weight:400">(boş qalsa, keçmiş oxşar işlərə görə avtomatik hesablanır)</span></label>
    <input type="date" name="hazir_tarix" value="<?= $v('hazir_tarix') ?>" min="<?= date('Y-m-d') ?>" class="inp">
  </section>
</div>

<aside class="oside"><div class="card sticky">
  <h3>Xülasə</h3>
  <div id="price_custom" style="display:none">
    <label>Qiymət (AZN)<input type="number" step="0.01" min="0" name="qiymet" id="qiymet" value="<?= $v('qiymet') ?>"></label>
  </div>
  <label style="display:flex;gap:8px;align-items:center;margin-top:8px"><input type="checkbox" name="vasiteci" value="1" <?= !empty($_POST['vasiteci']) ? 'checked' : '' ?> onchange="document.getElementById('vas_box').style.display=this.checked?'block':'none'"> Vasitəçi sifarişi (mağaza / sex)</label>
  <div id="vas_box" style="display:<?= !empty($_POST['vasiteci']) ? 'block' : 'none' ?>"><label>Müştəri qiyməti (AZN)<input type="number" step="0.01" min="0" name="vasiteci_qiymet" value="<?= axca_h((string)($_POST['vasiteci_qiymet'] ?? '')) ?>"></label></div>
  <label>Avans (bu gün alınan)<input type="number" step="0.01" min="0" name="avans" id="avans" value="<?= $v('avans', '0') ?>"></label>
  <div class="sumrow"><span>Məbləğ</span><b id="s_total">0,00 ₼</b></div>
  <div class="sumrow"><span>Avans</span><b id="s_adv">0,00 ₼</b></div>
  <div class="sumrow big"><span>Qalıq</span><b id="s_left">0,00 ₼</b></div>
  <button type="submit" class="btn" style="width:100%;justify-content:center;margin-top:12px;padding:13px"><i class="bi bi-check2-circle"></i> Sifarişi yarat</button>
</div></aside>
</div>
</form>

<?php
$altByCat = [];
foreach ($cats as $c0) { $g = tk_alt_groups($conn, [(int)$c0['id']]); if ($g) $altByCat[(int)$c0['id']] = $g; }
?>
<script>
(function(){
  const ALT = <?= json_encode($altByCat, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  const ALTLBL = {boya: 'Boya növü'};
  function paintAlt(){
    const box = document.getElementById('altgrp'); if (!box) return;
    const grp = {};
    document.querySelectorAll('#cats input[type=checkbox]:checked').forEach(function(cb){ const g = ALT[cb.value]; if (g) Object.keys(g).forEach(function(q){ grp[q] = g[q]; }); });
    const keys = Object.keys(grp);
    const prev = {}; box.querySelectorAll('select').forEach(function(s){ prev[s.dataset.q] = s.value; });
    box.innerHTML = '';
    keys.forEach(function(q){
      const l = document.createElement('label'); l.style.display = 'block'; l.style.marginBottom = '6px';
      l.appendChild(document.createTextNode((ALTLBL[q] || q.charAt(0).toUpperCase() + q.slice(1)) + ' '));
      const s = document.createElement('select'); s.name = 'tk_alt[' + q + ']'; s.dataset.q = q; s.className = 'inp';
      grp[q].forEach(function(o){ const op = document.createElement('option'); op.value = o.id; op.textContent = o.ad; s.appendChild(op); });
      if (prev[q]) s.value = prev[q];
      l.appendChild(s); box.appendChild(l);
    });
    box.style.display = keys.length ? 'block' : 'none';
  }
  document.addEventListener('change', function(e){ if (e.target.closest && e.target.closest('#cats')) paintAlt(); });
  paintAlt();
  const READY = <?= json_encode($readyJs, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  const $ = s => document.querySelector(s), $$ = s => Array.from(document.querySelectorAll(s));
  const money = n => new Intl.NumberFormat('az-AZ',{minimumFractionDigits:2,maximumFractionDigits:2}).format(n) + ' ₼';
  const num = el => parseFloat((el && el.value || '0').replace(',','.')) || 0;
  let readyInfo = null;

  function type(){ const c=$('input[name=order_type]:checked'); return c?c.value:''; }
  function recalc(){
    let total = 0;
    if (type()==='ready') { const p = READY.find(x=>x.id==$('#ready_product').value); const qty=Math.max(1,parseInt($('#ready_qty').value)||1);
      if (p) total = Math.max(0, p.price + num($('#ready_delta'))) * qty; }
    else if (type()==='custom') total = num($('#qiymet'));
    const adv = num($('#avans'));
    $('#s_total').textContent = money(total); $('#s_adv').textContent = money(adv);
    const left = Math.max(0,total-adv); $('#s_left').textContent = money(left);
    $('#s_left').style.color = left>0 ? 'var(--bad)' : 'var(--good)';
  }
  function toggle(){
    const t = type();
    $('#sec_ready').style.display = t==='ready'?'block':'none';
    $('#sec_custom').style.display = t==='custom'?'block':'none';
    $('#price_custom').style.display = t==='custom'?'block':'none';
    recalc();
  }
  function extras(){
    const sc = $$('#cats input:checked').map(i=>(i.dataset.s||'').split(',')).flat();
    const has = k => sc.includes(k);
    $('#x_mdf').style.display = has('mdf')?'block':'none';
    $('#x_metal').style.display = has('metal')?'block':'none';
    $('#x_lam').style.display = has('laminant')?'block':'none';
    $('#x_mem').style.display = has('membran')?'block':'none';
    $('#x_cnc').style.display = has('cnc')?'block':'none';
    $('#x_glass').style.display = has('suse')?'block':'none';
  }
  async function loadReady(){
    const id = $('#ready_product').value, note=$('#ready_note'), sel=$('#ready_anbar');
    sel.innerHTML='<option value="">—</option>'; note.style.display='none'; readyInfo=null;
    if(!id){ recalc(); return; }
    try {
      const r = await fetch('sifaris_yeni.php?ajax=ready_info&product_id='+encodeURIComponent(id)); const d = await r.json();
      if(!d.ok) return; readyInfo=d;
      d.warehouses.forEach(w=>{ const o=document.createElement('option'); o.value=w.id; o.textContent=w.ad+' — mövcud: '+w.available+' (fiziki '+w.physical+', rezerv '+w.reserved+')'; if(w.available<=0) o.disabled=true; sel.appendChild(o); });
      checkStock();
    } catch(e){}
    recalc();
  }
  function checkStock(){
    const note=$('#ready_note'), qty=Math.max(1,parseInt($('#ready_qty').value)||1);
    if(!readyInfo){ note.style.display='none'; return; }
    note.style.display='block';
    if(readyInfo.available>=qty){ note.className='note ok'; note.textContent='Stokda var ('+readyInfo.available+' ədəd). Anbar seçin, məhsul rezerv ediləcək.'; $('#anbar_wrap').style.display='block'; }
    else { note.className='note warn2'; note.textContent='Stokda kifayət qədər yoxdur (mövcud: '+readyInfo.available+'). Sifariş "yeni iş" kimi istehsala gedəcək.'; $('#anbar_wrap').style.display='none'; $('#ready_anbar').value=''; }
  }
  window.filterList = function(inp,id){ const q=inp.value.toLowerCase(); document.querySelectorAll('#'+id+' label').forEach(l=>l.style.display=l.textContent.toLowerCase().includes(q)?'':'none'); };

  $$('input[name=order_type]').forEach(r=>r.addEventListener('change',toggle));
  $('#ready_product').addEventListener('change',loadReady);
  ['#ready_qty','#ready_delta','#qiymet','#avans'].forEach(s=>{ const e=$(s); if(e) e.addEventListener('input',()=>{ if(s==='#ready_qty') checkStock(); recalc(); }); });
  $$('#cats input').forEach(i=>i.addEventListener('change',extras));

  // aksesuar
  const akCat=$('#ak_cat'), akMat=$('#ak_mat'), akAdd=$('#ak_add'), akList=$('#ak_list');
  if(akCat){
    akCat.addEventListener('change',()=>{ akMat.value=''; Array.from(akMat.options).forEach(o=>{ if(!o.dataset.cat){o.hidden=false;return;} o.hidden = akCat.value && o.dataset.cat!==akCat.value; }); });
    akAdd.addEventListener('click',()=>{ const id=akMat.value; if(!id) return; if(akList.querySelector('[data-id="'+id+'"]')) return;
      const s=document.createElement('span'); s.className='chipcb on'; s.dataset.id=id;
      const free=+akMat.options[akMat.selectedIndex].dataset.free||0;
      s.innerHTML='<span></span><input type="number" name="aksesuar_miqdar[]" min="1" value="1" style="width:62px;margin:0 6px" aria-label="Miqdar"><small class="akav"></small><button type="button" aria-label="Sil">×</button><input type="hidden" name="aksesuar_material_id[]" value="'+id+'">';
      s.firstChild.textContent=akMat.options[akMat.selectedIndex].textContent;
      const qi=s.querySelector('input[type=number]'), av=s.querySelector('.akav');
      const upd=()=>{ const q=Math.max(1,+qi.value||1); if(free>=q){ av.textContent='✔ anbarda var ('+free+')'; av.style.color='#166534'; } else { av.textContent=(free>0?'⚠ '+free+' var, '+(q-free)+' çatmır':'⚠ anbarda yoxdur')+' → Alınmalılara düşəcək'; av.style.color='#b45309'; } };
      qi.addEventListener('input',upd); upd();
      s.querySelector('button').onclick=()=>s.remove(); akList.appendChild(s); akMat.value=''; });
  }
  // şəkil önizləmə
  const fi=$('#sekil'); if(fi) fi.addEventListener('change',()=>{ const t=$('#thumbs'); t.innerHTML=''; Array.from(fi.files).slice(0,5).forEach(f=>{ const im=document.createElement('img'); im.src=URL.createObjectURL(f); t.appendChild(im); }); if(fi.files.length>5){ const m=document.createElement('div'); m.className='muted'; m.textContent='Yalnız ilk 5 şəkil yüklənəcək.'; t.appendChild(m);} });

  toggle(); extras(); if($('#ready_product').value) loadReady();
})();

(function(){var t=document.getElementById('telefon'),b=document.getElementById('cuBox'),tm;if(!t||!b)return;
function esc(x){return String(x).replace(/[&<>"]/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]})}
function chk(){var d=t.value.replace(/\D/g,'');if(d.length<9){b.style.display='none';return}
fetch('sifaris_yeni.php?lookup='+encodeURIComponent(t.value),{credentials:'same-origin'}).then(function(r){return r.json()}).then(function(j){
if(!j.found){b.style.display='block';b.innerHTML='🆕 Yeni müştəri — ilk sifariş.';return}
b.style.display='block';b.innerHTML='<b>'+esc(j.ad||'Müştəri')+'</b> · <span style="background:'+esc(j.reng)+';color:#fff;border-radius:99px;padding:1px 9px">'+esc(j.seviye)+'</span> · əvvəl '+j.say+' sifariş verib'+(j.endirim>0?' · <b>təklif olunan endirim '+j.endirim+'%</b>':'')+(j.ballar>0?' · '+j.ballar+' bal':'')+(j.hediyye?' · 🎁 '+esc(j.hediyye):'')+(j.borc>0?' · <b style="color:#c0392b">borc '+j.borc+' ₼</b>':'')+' · <a href="musteri.php?k='+j.k+'" target="_blank">kart</a>'}).catch(function(){})}
t.addEventListener('input',function(){clearTimeout(tm);tm=setTimeout(chk,400)});chk()})();
</script>
<?php axca_layout_end();
