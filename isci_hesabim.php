<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once __DIR__ . '/session_init.php';
require 'db.php';
date_default_timezone_set('Asia/Baku');

// ✅ Ödəniş qeyd bazası (edit/silmə/hesab eyni yerdən idarə olunsun)
$PAY_BASE_AZ = 'Maaş ödənişi (əl ilə)';
$PAY_BASE_TR = 'Maas odenisi (el ile)'; // köhnə yazılış üçün ehtiyat

// ================================
// ✅ STANDART ƏMSALLAR (DEFAULT)
// Əsas rəqəmlər aşağıda bazadan (isci_maas) oxunacaq.
// Bazada yoxdursa, bunlar işləyəcək.
// ================================
$GECIKME_LIMIT_SAAT = 1.0;
$GECIKME_EMSAL      = 2.0;
$ELAVE_LIMIT_SAAT   = 1.0;
$ELAVE_EMSAL        = 2.0;

// ✅ İş saatı pəncərəsi qaydaları
$GIRIS_ERKEN_IZIN_DEQ = 60;  // dəqiqə
$CIXIS_GEC_IZIN_DEQ   = 60;  // dəqiqə
$CIXIS_MAX_SAAT       = 10;  // maksimum overtime


/* ===========================
   Helpers
=========================== */
function h($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function duration_hms($seconds): string {
    if ($seconds === null) return '';
    $sec = (int)floor((float)$seconds);
    if ($sec < 0) $sec = 0;
    $h = intdiv($sec, 3600);
    $m = intdiv($sec % 3600, 60);
    $s = $sec % 60;
    return sprintf("%02d:%02d:%02d", $h, $m, $s);
}

function isci_col_exists(mysqli $conn, string $table, string $col): bool {
    $t = $conn->real_escape_string($table);
    $c = $conn->real_escape_string($col);
    $q = $conn->query("SHOW COLUMNS FROM `$t` LIKE '$c'");
    return $q && $q->num_rows > 0;
}



if (!function_exists('axca_invalidate_next_month_baslangic')) {
    function axca_invalidate_next_month_baslangic(mysqli $conn, int $uid, string $tarixYmd): void {
        $ayBasla = date('Y-m-01', strtotime($tarixYmd));
        $nextBasla = date('Y-m-01', strtotime($ayBasla . ' +1 month'));

        $st = $conn->prepare("
            DELETE FROM isci_baslangic_alacaq
            WHERE user_id = ? AND basla = ?
        ");
        if ($st) {
            $st->bind_param("is", $uid, $nextBasla);
            $st->execute();
            $st->close();
        }
    }
}



/* ===========================
   ✅ Maaşı tarixə görə hesablayan helper
   Qayda:
   - Dəyişiklik varsa:
     * İlk dəyişiklik tarixindən ƏVVƏL: old_maas
     * Dəyişiklik tarixindən SONRA: ən son new_maas
   - Dəyişiklik yoxdursa: fallback (isci_maas.ayliq_maas)
=========================== */
if (!function_exists('axca_effective_monthly_salary')) {
  function axca_effective_monthly_salary(string $dateYmd, float $fallback, array $changes): float {
    if (empty($changes)) return (float)$fallback;

    // $changes: tarix_from ASC
    $first = $changes[0];

    // ilk dəyişiklikdən əvvəl => old_maas
    if ($dateYmd < $first['tarix_from']) {
      return (float)$first['old_maas'];
    }

    // dəyişikliklər üzrə ən son new_maas
    $cur = (float)$first['new_maas'];
    foreach ($changes as $ch) {
      if ($ch['tarix_from'] <= $dateYmd) $cur = (float)$ch['new_maas'];
      else break;
    }
    return (float)$cur;
  }
}











/* ===========================
   ✅ Günün yekunu cache yaz (helper)
=========================== */
if (!function_exists('axca_cache_gun_yekun')) {
    function axca_cache_gun_yekun(mysqli $conn, int $uid, string $tarix, float $yekun): void {
        $tarix = date('Y-m-d', strtotime($tarix));
        $st = $conn->prepare("
            INSERT INTO isci_gun_yekun_cache (user_id, tarix, yekun)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE yekun = VALUES(yekun)
        ");
        if ($st) {
            $st->bind_param("isd", $uid, $tarix, $yekun);
            $st->execute();
            $st->close();
        }
    }
}



/* ===========================
   ✅ Maaş artımı tarixçəsi (AUTO CREATE)
=========================== */
$conn->query("
CREATE TABLE IF NOT EXISTS isci_maas_deyisiklikleri (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  tarix_from DATE NOT NULL,                 -- bu tarixdən etibarən yeni maaş işləyir
  old_maas DECIMAL(12,2) NOT NULL DEFAULT 0,
  artim   DECIMAL(12,2) NOT NULL DEFAULT 0,
  new_maas DECIMAL(12,2) NOT NULL DEFAULT 0,
  qeyd VARCHAR(255) DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_user_tarix (user_id, tarix_from),
  KEY idx_user (user_id),
  KEY idx_tarix (tarix_from)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");




/* ===========================
   ✅ ZKTeco sync (raw -> isci_giris_cixis)
=========================== */
/* ===========================
   ✅ ZKTeco sync (raw -> isci_giris_cixis)
   - session-da 60 saniyədə 1 dəfə işləsin (cache dolduranda 15 dəfə təkrar etməsin)
=========================== */
if (empty($_SESSION['att_sync_done']) || (time() - (int)$_SESSION['att_sync_done'] > 60)) {
    if (is_file(__DIR__ . '/iclock/sync_attendance_to_isci.php')) { require __DIR__ . '/iclock/sync_attendance_to_isci.php';
    sync_attendance_raw_to_isci($conn, 500); }
    $_SESSION['att_sync_done'] = time();
}


/* ===========================
   ✅ icazə saat cədvəli (AUTO CREATE)
=========================== */
$conn->query("
CREATE TABLE IF NOT EXISTS isci_icaze_saat (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  tarix DATE NOT NULL,
  saat DECIMAL(5,2) NOT NULL DEFAULT 0,
  qeyd VARCHAR(255) DEFAULT NULL,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_user_tarix (user_id, tarix),
  KEY idx_user (user_id),
  KEY idx_tarix (tarix)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");




/* ===========================
   ✅ Giriş/Çıxış manual override (AUTO CREATE)
=========================== */
$conn->query("
CREATE TABLE IF NOT EXISTS isci_giris_cixis_manual (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  tarix DATE NOT NULL,
  giris TIME NULL,
  cixis TIME NULL,
  qeyd VARCHAR(255) DEFAULT NULL,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_user_tarix (user_id, tarix),
  KEY idx_user (user_id),
  KEY idx_tarix (tarix)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");





/* ===========================
   ✅ Bayram günləri cədvəli (AUTO CREATE)
=========================== */
$conn->query("
CREATE TABLE IF NOT EXISTS isci_bayram_gunleri (
  id INT AUTO_INCREMENT PRIMARY KEY,
  tarix DATE NOT NULL,
  qeyd VARCHAR(255) DEFAULT NULL,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_tarix (tarix),
  KEY idx_tarix (tarix)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");





/* ===========================
   ✅ Konum (günlük) cədvəli (AUTO CREATE)
=========================== */
$conn->query("
CREATE TABLE IF NOT EXISTS isci_konum_log (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  tarix DATE NOT NULL,
  lat DECIMAL(10,7) NOT NULL,
  lon DECIMAL(10,7) NOT NULL,
  accuracy_m INT DEFAULT NULL,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_user_tarix (user_id, tarix),
  KEY idx_user (user_id),
  KEY idx_tarix (tarix)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");




/* ===========================
   ✅ Günün yekunu cache (AUTO CREATE)
   - umumi_hesabat.php plan maaş buradan oxuyacaq
=========================== */
$conn->query("
CREATE TABLE IF NOT EXISTS isci_gun_yekun_cache (
  user_id INT NOT NULL,
  tarix DATE NOT NULL,
  yekun DECIMAL(12,2) NOT NULL DEFAULT 0,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, tarix),
  KEY idx_tarix (tarix),
  KEY idx_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");







// ✅ isci_maas cədvəlinə lazım olan sütunları avtomatik əlavə et
if (!isci_col_exists($conn, 'isci_maas', 'zkteco_required')) {
    $conn->query("ALTER TABLE isci_maas ADD COLUMN zkteco_required TINYINT(1) NOT NULL DEFAULT 1");
}
if (!isci_col_exists($conn, 'isci_maas', 'gecikme_apply')) {
    $conn->query("ALTER TABLE isci_maas ADD COLUMN gecikme_apply TINYINT(1) NOT NULL DEFAULT 1");
}

if (!isci_col_exists($conn, 'isci_maas', 'maas_cerime_apply')) {
    $conn->query("ALTER TABLE isci_maas ADD COLUMN maas_cerime_apply TINYINT(1) NOT NULL DEFAULT 1");
}






/* ✅ BURADA ƏLAVƏ EDİRSƏN */
if (!isci_col_exists($conn, 'isci_maas', 'isden_cixis_tarixi')) {
    $conn->query("ALTER TABLE isci_maas ADD COLUMN isden_cixis_tarixi DATE NULL");
}
/**
 * ✅ Verilən gün üçün ilk giriş, SON çıxış, işlənmiş saat
 * - Gün üzrə ən erkən giriş + gün üzrə ən gec çıxış götürülür.
 * - Worked_sec yalnız shift daxilində hesablanır (overtime ayrıca).
 */
function gun_ucun_giris_cixis(
    mysqli $conn,
    int $user_id,
    string $tarix,
    string $is_baslama,
    string $is_bitme,
    int $early_entry_minutes = 60,
    int $max_overtime_hours = 10
): array
{
    $win_start = strtotime($tarix . ' ' . $is_baslama);
    $win_end   = strtotime($tarix . ' ' . $is_bitme);

    if (!$win_start || !$win_end || $win_end <= $win_start) {
        return ['ilk'=>null,'son'=>null,'worked_sec'=>0,'worked_hours'=>0,'has_in'=>false,'has_out'=>false,'has_any'=>false,'has_raw'=>false];
    }

    $early_allow = max(0, (int)$early_entry_minutes) * 60; // saniyə
    $out_max_ts  = $win_end + max(0, (int)$max_overtime_hours) * 3600;
    $min_gap     = 60; // 1 dəqiqə (təsadüfi 2 dəfə oxunuş olmasın)

    $stmt = $conn->prepare("
        SELECT giris_vaxti, cixis_vaxti
        FROM isci_giris_cixis
        WHERE user_id = ?
          AND (DATE(giris_vaxti) = ? OR (cixis_vaxti IS NOT NULL AND DATE(cixis_vaxti) = ?))
        ORDER BY id ASC
    ");
    if (!$stmt) die('SQL xətası (giriş-çıxış): '.$conn->error);

    $stmt->bind_param('iss', $user_id, $tarix, $tarix);
    $stmt->execute();
    $res = $stmt->get_result();

    if (!$res || $res->num_rows === 0) {
        $stmt->close();
        return ['ilk'=>null,'son'=>null,'worked_sec'=>0,'worked_hours'=>0,'has_in'=>false,'has_out'=>false,'has_any'=>false,'has_raw'=>false];
    }

    $punches = [];
    while ($row = $res->fetch_assoc()) {
        if (!empty($row['giris_vaxti'])) {
            $ts = strtotime($row['giris_vaxti']);
            if ($ts) $punches[] = $ts;
        }
        if (!empty($row['cixis_vaxti'])) {
            $ts = strtotime($row['cixis_vaxti']);
            if ($ts) $punches[] = $ts;
        }
    }
    $stmt->close();

    if (!$punches) {
        return ['ilk'=>null,'son'=>null,'worked_sec'=>0,'worked_hours'=>0,'has_in'=>false,'has_out'=>false,'has_any'=>true,'has_raw'=>true];
    }

    sort($punches);
    // unique
    $uniq = [];
    $last = null;
    foreach ($punches as $t) {
        if ($last === null || $t !== $last) $uniq[] = $t;
        $last = $t;
    }
    $punches = $uniq;

    // 1) giriş: iş başlanğıcından N dəq əvvəl → iş bitənə qədər ilk punch
    $in_ts = null;
    $in_min = $win_start - $early_allow;
    $in_max = $win_end;

    foreach ($punches as $t) {
        if ($t >= $in_min && $t <= $in_max) { $in_ts = $t; break; }
    }

    if ($in_ts === null) {
        return ['ilk'=>null,'son'=>null,'worked_sec'=>0,'worked_hours'=>0,'has_in'=>false,'has_out'=>false,'has_any'=>true,'has_raw'=>true];
    }

    // 2) çıxış: girişdən sonra olan ƏN GEC punch (overtime daxil), amma limiti keçməsin
    $out_ts = null;
    for ($i = count($punches) - 1; $i >= 0; $i--) {
        $t = $punches[$i];
        if ($t <= $out_max_ts && $t >= ($in_ts + $min_gap)) { $out_ts = $t; break; }
    }

    // Worked_sec: yalnız shift daxilində (overtime yox)
    $worked_sec = 0;
    if ($out_ts !== null) {
        $seg_start = max($in_ts, $win_start);
        $seg_end   = min($out_ts, $win_end);
        if ($seg_end > $seg_start) $worked_sec = (int)($seg_end - $seg_start);
    }

    return [
        'ilk'          => date('Y-m-d H:i:s', $in_ts),
        'son'          => ($out_ts !== null ? date('Y-m-d H:i:s', $out_ts) : null),
        'worked_sec'   => $worked_sec,
        'worked_hours' => max(0, $worked_sec / 3600.0),
        'has_in'       => true,
        'has_out'      => ($out_ts !== null),
        'has_any'      => true,
        'has_raw'      => true
    ];
}



/* ===========================
   Auth
=========================== */
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php");
    exit;
}

$session_user_id = (int)$_SESSION['user_id'];
$session_rol     = $_SESSION['rol'] ?? '';
$is_admin        = ($session_rol === 'admin');

/* ======================================================
   1) Ay filteri
====================================================== */
$bugun = date('Y-m-d');

$selected_month = isset($_GET['ay']) ? (int)$_GET['ay'] : (int)date('m');
if ($selected_month < 1 || $selected_month > 12) $selected_month = (int)date('m');

$year = isset($_GET['il']) ? (int)$_GET['il'] : (int)date('Y');
$curY = (int)date('Y');
if ($year < 2000) $year = 2000;
if ($year > $curY + 1) $year = $curY + 1;

$basla = sprintf('%04d-%02d-01', $year, $selected_month);
$bitir = date('Y-m-t', strtotime($basla));

$basla_sql = $conn->real_escape_string($basla . ' 00:00:00');
$bitir_sql = $conn->real_escape_string($bitir . ' 23:59:59');

/* ======================================================
   2) Hansı istifadəçi?
====================================================== */
if ($is_admin && isset($_GET['user_id'])) {
    $user_id = (int)$_GET['user_id'];
} else {
    $user_id = $session_user_id;
}

/* ======================================================
   0) POST əməliyyatları (admin)
====================================================== */
// POST emalı hissəsində bu blokun düzgünlüyündən əmin olun:
if ($is_admin && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['giris_cixis_edit'])) {
        $user_for_save = (int)($_POST['user_id'] ?? $user_id);
        $tarix = date('Y-m-d', strtotime($_POST['tarix']));
        $giris = trim($_POST['giris']);
        $cixis = trim($_POST['cixis']);
        $qeyd  = trim($_POST['qeyd']);

        if ($giris === '' && $cixis === '') {
            $st = $conn->prepare("DELETE FROM isci_giris_cixis_manual WHERE user_id=? AND tarix=?");
            if (!$st) { die("SQL error (DELETE isci_giris_cixis_manual): " . $conn->error); }
            $st->bind_param("is", $user_for_save, $tarix);
        } else {
            $giris_sql = ($giris !== '') ? ($giris . ':00') : null;
            $cixis_sql = ($cixis !== '') ? ($cixis . ':00') : null;
            $st = $conn->prepare("INSERT INTO isci_giris_cixis_manual (user_id, tarix, giris, cixis, qeyd) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE giris=VALUES(giris), cixis=VALUES(cixis), qeyd=VALUES(qeyd)");
            if (!$st) { die("SQL error (UPSERT isci_giris_cixis_manual): " . $conn->error); }
            $st->bind_param("issss", $user_for_save, $tarix, $giris_sql, $cixis_sql, $qeyd);
        }
      if($st->execute()) {
    $st->close();
    axca_invalidate_next_month_baslangic($conn, $user_for_save, $tarix);
    header("Location: isci_hesabim.php?user_id=$user_for_save&ay=$selected_month&il=$year");
    exit;
} else {
            die("SQL execute error (giris/cixis edit): " . $st->error);
        }
    }











    // B) Günlük ödəniş (əl ilə)
  if (isset($_POST['gun_odenis_save'])) {
    $user_for_save = (int)($_POST['user_id'] ?? $user_id);
    $gun_tarix     = $_POST['odenis_tarix'] ?? $bugun;
    $mebleg        = (float)($_POST['gun_odenis_mebleg'] ?? 0);
    $gun_tarix = date('Y-m-d', strtotime($gun_tarix));

    $qeyd_base = $PAY_BASE_AZ;

    $qeyd_note_in  = trim($_POST['gun_odenis_qeyd'] ?? '');
    $qeyd_note_in  = str_replace(["\r","\n"], " ", $qeyd_note_in);
    if (function_exists('mb_substr')) $qeyd_note_in = mb_substr($qeyd_note_in, 0, 180);
    else $qeyd_note_in = substr($qeyd_note_in, 0, 180);

    $qeyd = $qeyd_base;
    if ($qeyd_note_in !== '') $qeyd = $qeyd_base . ' — ' . $qeyd_note_in;

    if ($mebleg > 0) {
        $tarix_full = $gun_tarix . ' 12:00:00';
        $stmt = $conn->prepare("
            INSERT INTO isci_odenisleri (user_id, mebleg, qeyd, tarix)
            VALUES (?, ?, ?, ?)
        ");
        if (!$stmt) die('SQL xətası (gün ödəniş prepare): '.$conn->error);
        $stmt->bind_param("idss", $user_for_save, $mebleg, $qeyd, $tarix_full);
        $stmt->execute();
        $stmt->close();
    }

    
}

    // C) ✅ İcazə saatı əlavə et
   if (isset($_POST['icaze_save'])) {
    $user_for_save = (int)($_POST['user_id'] ?? $user_id);
    $icaze_tarix   = $_POST['icaze_tarix'] ?? $bugun;
    $icaze_saat    = (float)($_POST['icaze_saat'] ?? 0);
    $icaze_qeyd    = trim($_POST['icaze_qeyd'] ?? '');

    if ($icaze_saat < 0) $icaze_saat = 0;
    if ($icaze_saat > 24) $icaze_saat = 24;

    $stmt = $conn->prepare("
        INSERT INTO isci_icaze_saat (user_id, tarix, saat, qeyd)
        VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE saat = VALUES(saat), qeyd = VALUES(qeyd)
    ");
    if (!$stmt) die('SQL xətası (icazə prepare): '.$conn->error);
    $stmt->bind_param("isds", $user_for_save, $icaze_tarix, $icaze_saat, $icaze_qeyd);
    $stmt->execute();
    $stmt->close();

    axca_invalidate_next_month_baslangic($conn, $user_for_save, $icaze_tarix);

    header("Location: isci_hesabim.php?user_id=".$user_for_save."&ay=".$selected_month."&il=".$year);
    exit;
}

// D) ✅ İcazə saatını REDAKTƏ ET (edit ikonundan)
if (isset($_POST['icaze_edit'])) {
    $user_for_save = (int)($_POST['user_id'] ?? $user_id);
    $icaze_tarix   = $_POST['icaze_tarix'] ?? $bugun;
    $icaze_saat    = (float)($_POST['icaze_saat'] ?? 0);
    $icaze_qeyd    = trim($_POST['icaze_qeyd'] ?? '');

    if ($icaze_saat < 0) $icaze_saat = 0;
    if ($icaze_saat > 24) $icaze_saat = 24;

    $stmt = $conn->prepare("
        INSERT INTO isci_icaze_saat (user_id, tarix, saat, qeyd)
        VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE saat = VALUES(saat), qeyd = VALUES(qeyd)
    ");
    if (!$stmt) die('SQL xətası (icazə edit prepare): '.$conn->error);
    $stmt->bind_param("isds", $user_for_save, $icaze_tarix, $icaze_saat, $icaze_qeyd);
    $stmt->execute();
    $stmt->close();

    axca_invalidate_next_month_baslangic($conn, $user_for_save, $icaze_tarix);

    header("Location: isci_hesabim.php?user_id=".$user_for_save."&ay=".$selected_month."&il=".$year);
    exit;
}


// E) ✅ Günlük ödənişi REDAKTƏ/SİL ET (edit ikonundan) — gün üzrə
if (isset($_POST['gun_odenis_set'])) {
    $user_for_save = (int)($_POST['user_id'] ?? $user_id);

    $gun_tarix = $_POST['gun_tarix'] ?? $bugun;
    $gun_tarix = date('Y-m-d', strtotime($gun_tarix)); // ✅ normallaşdır

    $mebleg = (float)($_POST['gun_odenis_mebleg'] ?? 0);

    $qeyd_base    = $PAY_BASE_AZ;
    $qeyd_note_in = trim($_POST['gun_odenis_qeyd'] ?? '');
    $qeyd_note_in = str_replace(["\r","\n"], " ", $qeyd_note_in);
    if (function_exists('mb_substr')) $qeyd_note_in = mb_substr($qeyd_note_in, 0, 180);
    else $qeyd_note_in = substr($qeyd_note_in, 0, 180);

    $qeyd = $qeyd_base;
    if ($qeyd_note_in !== '') $qeyd = $qeyd_base . ' — ' . $qeyd_note_in;

    $del_all = (int)($_POST['pay_delete_all'] ?? 0);

    // ✅ 0 yazılıbsa və del_all=1 -> həmin günün BÜTÜN ödənişlərini sil
    if ($mebleg <= 0.000001 && $del_all === 1) {
        $stmt = $conn->prepare("DELETE FROM isci_odenisleri WHERE user_id=? AND DATE(tarix)=?");
        if (!$stmt) die('SQL xətası (ödəniş delete ALL prepare): '.$conn->error);
        $stmt->bind_param("is", $user_for_save, $gun_tarix);
      $stmt->execute();
$stmt->close();

axca_invalidate_next_month_baslangic($conn, $user_for_save, $gun_tarix);

header("Location: isci_hesabim.php?user_id=".$user_for_save."&ay=".$selected_month."&il=".$year);
exit;
    }
    
    
    
    /*
    ✅ DİQQƏT: Bu blok təkrar idi və dəyişənləri qarışdırdığı üçün edit işini pozurdu.
    Aşağıda eyni əməliyyat POST-un əvvəlində artıq var. Buna görə bu hissə deaktiv edildi.
    
    // F) ✅ Giriş/Çıxış REDAKTƏ ET (double click)
if (isset($_POST['giris_cixis_edit'])) {
    $user_for_save = (int)($_POST['user_id'] ?? $user_id);
    $tarix = date('Y-m-d', strtotime($_POST['tarix']));
    $giris = trim($_POST['giris']);
    $cixis = trim($_POST['cixis']);
    $qeyd  = trim($_POST['qeyd']);

    if ($giris === '' && $cixis === '') {
        $st = $conn->prepare("DELETE FROM isci_giris_cixis_manual WHERE user_id=? AND tarix=?");
            if (!$st) { die("SQL error (DELETE isci_giris_cixis_manual): " . $conn->error); }
        $st->bind_param("is", $user_for_save, $tarix);
    } else {
        $giris_sql = ($giris !== '') ? ($giris . ':00') : null;
        $cixis_sql = ($cixis !== '') ? ($cixis . ':00') : null;
        $st = $conn->prepare("INSERT INTO isci_giris_cixis_manual (user_id, tarix, giris, cixis, qeyd) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE giris=VALUES(giris), cixis=VALUES(cixis), qeyd=VALUES(qeyd)");
            if (!$st) { die("SQL error (UPSERT isci_giris_cixis_manual): " . $conn->error); }
        $st->bind_param("issss", $user_for_save, $tarix, $giris_sql, $cixis_sql, $qeyd);
    }
    $st->execute();
    $st->close();
    header("Location: isci_hesabim.php?user_id=$user_for_save&ay=$selected_month&il=$year");
    exit;
}

    // TIME üçün :00 əlavə et
    $giris_sql = ($giris !== '') ? ($giris . ':00') : null;
    $cixis_sql = ($cixis !== '') ? ($cixis . ':00') : null;

    $st = $conn->prepare("
        INSERT INTO isci_giris_cixis_manual (user_id, tarix, giris, cixis, qeyd)
        VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
          giris = VALUES(giris),
          cixis = VALUES(cixis),
          qeyd  = VALUES(qeyd)
    ");
    if (!$st) die("SQL xətası (giris/cixis edit prepare): ".$conn->error);

    // bind_param üçün NULL idarəsi
    $st->bind_param("issss", $user_for_save, $tarix, $giris_sql, $cixis_sql, $qeyd);
    $st->execute();
    $st->close();

   axca_invalidate_next_month_baslangic($conn, $user_for_save, $gun_tarix);
header("Location: isci_hesabim.php?user_id=".$user_for_save."&ay=".$selected_month."&il=".$year);
exit;
}
    
    
    
    


    */
    // ✅ Əks halda: yalnız “əl ilə maaş” tipini sil (AZ+TR)
    $stmt = $conn->prepare("
        DELETE FROM isci_odenisleri
        WHERE user_id=?
          AND DATE(tarix)=?
          AND (qeyd LIKE ? OR qeyd LIKE ?)
    ");
    if (!$stmt) die('SQL xətası (ödəniş set delete prepare): '.$conn->error);

    $like_az = $PAY_BASE_AZ . '%';
    $like_tr = $PAY_BASE_TR . '%';
    $stmt->bind_param("isss", $user_for_save, $gun_tarix, $like_az, $like_tr);
    $stmt->execute();
    $stmt->close();

    // ✅ Yeni məbləğ > 0-dırsa, tək sətir kimi yenidən yaz
    if ($mebleg > 0.000001) {
        $tarix_full = $gun_tarix . ' 12:00:00';
        $stmt = $conn->prepare("INSERT INTO isci_odenisleri (user_id, mebleg, qeyd, tarix) VALUES (?, ?, ?, ?)");
        if (!$stmt) die('SQL xətası (ödəniş set insert prepare): '.$conn->error);
        $stmt->bind_param("idss", $user_for_save, $mebleg, $qeyd, $tarix_full);
        $stmt->execute();
        $stmt->close();
    }

    header("Location: isci_hesabim.php?user_id=".$user_for_save."&ay=".$selected_month."&il=".$year);
    exit;
}



// F) ✅ İşə qəbul tarixi yaz + əvvəlki bütün ödənişləri və iş saatlarını SİL
if (isset($_POST['ise_qebul_save'])) {
    $user_for_save = (int)($_POST['user_id'] ?? $user_id);
    $hire_date     = trim($_POST['ise_qebul_tarixi'] ?? '');
    if ($hire_date === '') $hire_date = $bugun;
    $hire_date = date('Y-m-d', strtotime($hire_date));

    // 1) İşə qəbul tarixini yaz və köhnə işdən çıxış tarixini SIFIRLA
    $stmt = $conn->prepare("
        UPDATE isci_maas
        SET ise_qebul_tarixi = ?, isden_cixis_tarixi = NULL
        WHERE user_id = ?
    ");
    if (!$stmt) die('SQL xətası (işə qəbul update prepare): '.$conn->error);
    $stmt->bind_param("si", $hire_date, $user_for_save);
    $stmt->execute();
    $stmt->close();

    // 2) Əgər isci_maas sətri ümumiyyətlə yoxdursa insert et
    $check = $conn->prepare("SELECT 1 FROM isci_maas WHERE user_id=? LIMIT 1");
    if ($check) {
        $check->bind_param("i", $user_for_save);
        $check->execute();
        $rs = $check->get_result();
        $exists = ($rs && $rs->num_rows > 0);
        $check->close();

        if (!$exists) {
            $stmt = $conn->prepare("
                INSERT INTO isci_maas (user_id, ise_qebul_tarixi, isden_cixis_tarixi)
                VALUES (?, ?, NULL)
            ");
            if ($stmt) {
                $stmt->bind_param("is", $user_for_save, $hire_date);
                $stmt->execute();
                $stmt->close();
            }
        }
    }

    // 3) İşə qəbul tarixindən əvvəl bütün ödənişləri sil
    $hire_dt = $hire_date . " 00:00:00";

    $stmt = $conn->prepare("DELETE FROM isci_odenisleri WHERE user_id = ? AND tarix < ?");
    if (!$stmt) die('SQL xətası (ödəniş delete prepare): '.$conn->error);
    $stmt->bind_param("is", $user_for_save, $hire_dt);
    $stmt->execute();
    $stmt->close();

    // 4) İşə qəbul tarixindən əvvəl bütün giriş-çıxış loglarını sil
    $stmt = $conn->prepare("DELETE FROM isci_giris_cixis WHERE user_id = ? AND giris_vaxti < ?");
    if (!$stmt) die('SQL xətası (giriş-çıxış delete prepare): '.$conn->error);
    $stmt->bind_param("is", $user_for_save, $hire_dt);
    $stmt->execute();
    $stmt->close();

    // 5) İşə qəbul tarixindən əvvəl bütün icazə saatlarını sil
    $stmt = $conn->prepare("DELETE FROM isci_icaze_saat WHERE user_id = ? AND tarix < ?");
    if (!$stmt) die('SQL xətası (icazə delete prepare): '.$conn->error);
    $stmt->bind_param("is", $user_for_save, $hire_date);
    $stmt->execute();
    $stmt->close();

    // 6) Bu tarixdən sonrakı cache yenidən hesablansın
    $stmt = $conn->prepare("DELETE FROM isci_gun_yekun_cache WHERE user_id=? AND tarix >= ?");
    if ($stmt) {
        $stmt->bind_param("is", $user_for_save, $hire_date);
        $stmt->execute();
        $stmt->close();
    }

    axca_invalidate_next_month_baslangic($conn, $user_for_save, $hire_date);

    header("Location: isci_hesabim.php?user_id=".$user_for_save."&ay=".$selected_month."&il=".$year);
    exit;
}



// G) ✅ İşdən çıxış tarixi yaz
if (isset($_POST['isden_cixis_save'])) {
    $user_for_save = (int)($_POST['user_id'] ?? $user_id);
    $exit_date     = trim($_POST['isden_cixis_tarixi'] ?? '');

    $exit_date_db = null;
    if ($exit_date !== '') {
        $exit_date_db = date('Y-m-d', strtotime($exit_date));
    }

    $stmt = $conn->prepare("UPDATE isci_maas SET isden_cixis_tarixi = ? WHERE user_id = ?");
    if (!$stmt) die('SQL xətası (işdən çıxış update prepare): '.$conn->error);
    $stmt->bind_param("si", $exit_date_db, $user_for_save);
    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();

    if ($affected === 0) {
        $stmt = $conn->prepare("INSERT INTO isci_maas (user_id, isden_cixis_tarixi) VALUES (?, ?)");
        if ($stmt) {
            $stmt->bind_param("is", $user_for_save, $exit_date_db);
            $stmt->execute();
            $stmt->close();
        }
    }

    if (!empty($exit_date_db)) {
        $stmt = $conn->prepare("DELETE FROM isci_gun_yekun_cache WHERE user_id=? AND tarix > ?");
        if ($stmt) { $stmt->bind_param("is", $user_for_save, $exit_date_db); $stmt->execute(); $stmt->close(); }
    }

    header("Location: isci_hesabim.php?user_id=".$user_for_save."&ay=".$selected_month."&il=".$year);
    exit;
}







// H) ✅ Maaş artımı əlavə et (tarixdən sonra yeni maaşla hesabla)
if (isset($_POST['maas_artim_save'])) {
    $user_for_save = (int)($_POST['user_id'] ?? $user_id);

    $from = $_POST['maas_artim_tarix'] ?? $bugun;
    $from = date('Y-m-d', strtotime($from));

    $old_in   = (float)($_POST['maas_old'] ?? 0);
    $artim_in = (float)($_POST['maas_artim'] ?? 0);
    $new_in   = (float)($_POST['maas_new'] ?? 0);
    $qeyd     = trim($_POST['maas_qeyd'] ?? '');
    $qeyd     = str_replace(["\r","\n"], " ", $qeyd);
    if (function_exists('mb_substr')) $qeyd = mb_substr($qeyd, 0, 180);
    else $qeyd = substr($qeyd, 0, 180);

    // Əgər köhnə maaş boş buraxılıbsa: DB-də ən son maaşı tapmağa çalış
    $old = $old_in;
    if ($old <= 0.000001) {
        $stPrev = $conn->prepare("
          SELECT tarix_from, old_maas, new_maas
          FROM isci_maas_deyisiklikleri
          WHERE user_id=? AND tarix_from <= ?
          ORDER BY tarix_from DESC
          LIMIT 1
        ");
        if ($stPrev) {
            $stPrev->bind_param("is", $user_for_save, $from);
            $stPrev->execute();
            $rsPrev = $stPrev->get_result();
            if ($rsPrev && $rsPrev->num_rows > 0) {
                $pr = $rsPrev->fetch_assoc();
                // həmin tarixdə edit edirsənsə => old_maas, yoxsa => new_maas
                $old = ($pr['tarix_from'] === $from) ? (float)$pr['old_maas'] : (float)$pr['new_maas'];
            }
            $stPrev->close();
        }
        // yenə də tapılmadısa, isci_maas-dakı dəyərə düş
        if ($old <= 0.000001) {
            $old = (float)($ayliq_maas ?? 0);
        }
    }

    // yeni maaş hesabla
    $new = $new_in;
    if ($new <= 0.000001) {
        $new = $old + $artim_in;
    }

    // artımı hesabla (əgər artım yazılmayıbsa)
    $artim = $artim_in;
    if (abs($artim) <= 0.000001) {
        $artim = $new - $old;
    }

    $old   = round($old, 2);
    $artim = round($artim, 2);
    $new   = round($new, 2);

    // upsert
    $st = $conn->prepare("
      INSERT INTO isci_maas_deyisiklikleri (user_id, tarix_from, old_maas, artim, new_maas, qeyd)
      VALUES (?, ?, ?, ?, ?, ?)
      ON DUPLICATE KEY UPDATE
        old_maas=VALUES(old_maas),
        artim=VALUES(artim),
        new_maas=VALUES(new_maas),
        qeyd=VALUES(qeyd)
    ");
    if (!$st) die("SQL xətası (maaş artım): ".$conn->error);
    $st->bind_param("isddds", $user_for_save, $from, $old, $artim, $new, $qeyd);
    $st->execute();
    $st->close();

    // ✅ Cache təmizlə: bu tarixdən sonrakı günlər yenidən hesablansın
$st = $conn->prepare("DELETE FROM isci_gun_yekun_cache WHERE user_id=? AND tarix >= ?");
if ($st) { $st->bind_param("is", $user_for_save, $from); $st->execute(); $st->close(); }

axca_invalidate_next_month_baslangic($conn, $user_for_save, $from);

header("Location: isci_hesabim.php?user_id=".$user_for_save."&ay=".$selected_month."&il=".$year);
exit;
}








}







/* ======================================================
   ✅ 2.9) Konum map (günlük) — tarix => lat/lon
   (POST əməliyyatlarından SONRA, user query-dən ƏVVƏL)
====================================================== */
$loc_day_map = [];

$stLoc = $conn->prepare("
  SELECT tarix, lat, lon, accuracy_m, updated_at
  FROM isci_konum_log
  WHERE user_id = ?
    AND tarix BETWEEN ? AND ?
");
if ($stLoc) {
  $stLoc->bind_param("iss", $user_id, $basla, $bitir);
  $stLoc->execute();
  $rsLoc = $stLoc->get_result();
  if ($rsLoc) {
    while ($lr = $rsLoc->fetch_assoc()) {
      $loc_day_map[$lr['tarix']] = $lr;
    }
  }
  $stLoc->close();
  
  
  
  
  
  
  
  
  
  
  
  
 
  
  
  
  
  
  
  
  
  
  
  
  
  
  
  
  
  
  
  
  
  
  
}















/* ======================================================
   3) İstifadəçi məlumatı
====================================================== */
$userQ = $conn->query("SELECT id, login, rol FROM users WHERE id = $user_id LIMIT 1");
if (!$userQ) die("SQL xətası (user): ".$conn->error);
if ($userQ->num_rows == 0) die("İstifadəçi tapılmadı.");
$user = $userQ->fetch_assoc();

/* ======================================================
   4) Maaş parametrləri (DÜZƏLDİLMİŞ HİSSƏ)
   Admin paneldən gələn əmsallar burada prioritet götürülür
====================================================== */
$ayliq_maas       = 0.00;
$vezife           = '';
$gunluk_saat      = 8.5;
$ise_qebul_tarixi = null;
$isden_cixis_tarixi = null;

$is_baslama       = '09:00:00';
$is_bitme         = '18:00:00';
$zkteco_required  = 1;
$gecikme_apply    = 1;
$maas_cerime_apply = 1; // 1=Aktiv, 0=Passiv (maaş + cərimə hesablanmasın)

$maasQ = $conn->query("SELECT * FROM isci_maas WHERE user_id = $user_id LIMIT 1");

if ($maasQ && $maasQ->num_rows > 0) {
    $maasRow = $maasQ->fetch_assoc();

    // 1. Maaş və Vəzifə
    $ayliq_maas       = (float)$maasRow['ayliq_maas'];
    $vezife           = $maasRow['vezife'] ?? '';
    $gunluk_saat      = isset($maasRow['gunluk_saat']) ? (float)$maasRow['gunluk_saat'] : 8.5;
    $ise_qebul_tarixi = $maasRow['ise_qebul_tarixi'] ?? null;
    
    
    
      // ✅ BUNU BURDA OXU
    $isden_cixis_tarixi = $maasRow['isden_cixis_tarixi'] ?? null;
    $is_baslama       = $maasRow['is_baslama'] ?: '09:00:00';
    $is_bitme         = $maasRow['is_bitme']   ?: '18:00:00';

    // 2. Parametrlər (Admin paneldəkilər)
    $zkteco_required  = isset($maasRow['zkteco_required']) ? (int)$maasRow['zkteco_required'] : 1;
    $gecikme_apply    = isset($maasRow['gecikme_apply'])   ? (int)$maasRow['gecikme_apply']   : 1;
    $maas_cerime_apply = isset($maasRow['maas_cerime_apply']) ? (int)$maasRow['maas_cerime_apply'] : 1;

    // 3. Əmsallar (Əgər bazada varsa, yuxarıdakı standartı əzib keçir)
    if (isset($maasRow['gecikme_limit_saat'])) $GECIKME_LIMIT_SAAT = (float)$maasRow['gecikme_limit_saat'];
    if (isset($maasRow['gecikme_emsal']))      $GECIKME_EMSAL      = (float)$maasRow['gecikme_emsal'];

    if (isset($maasRow['elave_limit_saat']))   $ELAVE_LIMIT_SAAT   = (float)$maasRow['elave_limit_saat'];
    if (isset($maasRow['elave_emsal']))        $ELAVE_EMSAL        = (float)$maasRow['elave_emsal'];

    // Tarix formatı
    if ($ise_qebul_tarixi) $ise_qebul_tarixi = date('Y-m-d', strtotime($ise_qebul_tarixi));
    if ($isden_cixis_tarixi) $isden_cixis_tarixi = date('Y-m-d', strtotime($isden_cixis_tarixi));

}





/* ======================================================
   ✅ 4.0) Maaş artım tarixçəsi (bu ay üçün) oxu
====================================================== */
$maas_changes = [];
$stChg = $conn->prepare("
  SELECT tarix_from, old_maas, artim, new_maas, qeyd
  FROM isci_maas_deyisiklikleri
  WHERE user_id = ?
    AND tarix_from <= ?
  ORDER BY tarix_from ASC
");
if ($stChg) {
  $stChg->bind_param("is", $user_id, $bitir);
  $stChg->execute();
  $rsChg = $stChg->get_result();
  if ($rsChg) {
    while ($ch = $rsChg->fetch_assoc()) {
      $maas_changes[] = [
        'tarix_from' => (string)$ch['tarix_from'],
        'old_maas'   => (float)$ch['old_maas'],
        'artim'      => (float)$ch['artim'],
        'new_maas'   => (float)$ch['new_maas'],
        'qeyd'       => (string)($ch['qeyd'] ?? ''),
      ];
    }
  }
  $stChg->close();
}











// ✅ Maaş/Cərimə hesablaması PASSIVdirsə (məs: admin / çıxmış işçi) — bu səhifədə hesablamanı söndür
if ((int)$maas_cerime_apply === 0) {
    $ayliq_maas = 0.0; // günlük/saatlıq 0 olacaq
}


// ✅ İşə qəbul tarixi varsa: keçmiş dataları HƏR səhifə yüklənəndə də təmiz saxla
// (ZKTeco sync köhnəni yenidən yazsa belə, burda yenə silinəcək)
if (!empty($ise_qebul_tarixi)) {
    $hire_dt2 = $ise_qebul_tarixi . " 00:00:00";

    // Ödənişlər
    $stmt = $conn->prepare("DELETE FROM isci_odenisleri WHERE user_id = ? AND tarix < ?");
    if ($stmt) { $stmt->bind_param("is", $user_id, $hire_dt2); $stmt->execute(); $stmt->close(); }

    // Giriş-çıxış logları
    $stmt = $conn->prepare("DELETE FROM isci_giris_cixis WHERE user_id = ? AND giris_vaxti < ?");
    if ($stmt) { $stmt->bind_param("is", $user_id, $hire_dt2); $stmt->execute(); $stmt->close(); }

    // İcazələr
    $stmt = $conn->prepare("DELETE FROM isci_icaze_saat WHERE user_id = ? AND tarix < ?");
    if ($stmt) { $stmt->bind_param("is", $user_id, $ise_qebul_tarixi); $stmt->execute(); $stmt->close(); }
}



// Təhlükəsizlik
if ($gunluk_saat <= 0) $gunluk_saat = 8.5;


/* ======================================================
   4.1) Başlanğıc alacaq  (AUTO: keçən ay qalığını gətir)
====================================================== */
$baslangic_alacaq = 0.0;
$bal_found = false;

// 1) Əvvəlcə bu ay üçün bazadan oxu (əgər admin əl ilə yazıbsa, O qalır)
$balStmt = $conn->prepare("
    SELECT mebleg
    FROM isci_baslangic_alacaq
    WHERE user_id = ? AND basla = ?
    LIMIT 1
");
if ($balStmt) {
    $balStmt->bind_param("is", $user_id, $basla);
    if ($balStmt->execute()) {
        $resB = $balStmt->get_result();
        if ($resB && $resB->num_rows > 0) {
            $rowB = $resB->fetch_assoc();
            $baslangic_alacaq = (float)$rowB['mebleg'];
            $bal_found = true;
        }
    }
    $balStmt->close();
}

// 2) Əgər tapılmadısa → keçən ayın SON qalığını hesabla və bu aya gətir
if (!$bal_found) {
    $prev_basla = date('Y-m-01', strtotime($basla . ' -1 month'));
    $prev_bitir = date('Y-m-t',  strtotime($prev_basla));

    // keçən ayın başlanğıcı (əgər o ay üçün də ayrıca başlanğıc yazılıbsa)
    $prev_start = 0.0;
    $stPrevStart = $conn->prepare("
        SELECT mebleg
        FROM isci_baslangic_alacaq
        WHERE user_id=? AND basla=?
        LIMIT 1
    ");
    if ($stPrevStart) {
        $stPrevStart->bind_param("is", $user_id, $prev_basla);
        $stPrevStart->execute();
        $rsPS = $stPrevStart->get_result();
        if ($rsPS && $rsPS->num_rows > 0) {
            $prev_start = (float)($rsPS->fetch_assoc()['mebleg'] ?? 0);
        }
        $stPrevStart->close();
    }

    // keçən ayın qazancı (net) — cache-dən
    $prev_net = 0.0;
    $stPrevNet = $conn->prepare("
        SELECT COALESCE(SUM(yekun),0) AS s
        FROM isci_gun_yekun_cache
        WHERE user_id=?
          AND tarix BETWEEN ? AND ?
    ");
    if ($stPrevNet) {
        $stPrevNet->bind_param("iss", $user_id, $prev_basla, $prev_bitir);
        $stPrevNet->execute();
        $rsPN = $stPrevNet->get_result();
        if ($rsPN && $rsPN->num_rows > 0) {
            $prev_net = (float)($rsPN->fetch_assoc()['s'] ?? 0);
        }
        $stPrevNet->close();
    }

    // keçən ayın ödənişləri
    $prev_pay = 0.0;
    $prev_basla_dt = $prev_basla . ' 00:00:00';
    $prev_bitir_dt = $prev_bitir . ' 23:59:59';

    $stPrevPay = $conn->prepare("
        SELECT COALESCE(SUM(mebleg),0) AS s
        FROM isci_odenisleri
        WHERE user_id=?
          AND tarix BETWEEN ? AND ?
    ");
    if ($stPrevPay) {
        $stPrevPay->bind_param("iss", $user_id, $prev_basla_dt, $prev_bitir_dt);
        $stPrevPay->execute();
        $rsPP = $stPrevPay->get_result();
        if ($rsPP && $rsPP->num_rows > 0) {
            $prev_pay = (float)($rsPP->fetch_assoc()['s'] ?? 0);
        }
        $stPrevPay->close();
    }

    // keçən ay SON qalığı = (keçən ay başlanğıc) + (keçən ay net) - (keçən ay ödəniş)
    $prev_end = round($prev_start + $prev_net - $prev_pay, 2);

    // bu ayın başlanğıcına gətir
    $baslangic_alacaq = $prev_end;

    // Admin səhifəni açanda hər zaman bazanı ən son hesablanmış rəqəmlə yeniləsin
    if ($is_admin) {
        $stIns = $conn->prepare("
            INSERT INTO isci_baslangic_alacaq (user_id, basla, mebleg)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE mebleg = VALUES(mebleg)
        ");
        if ($stIns) {
            $stIns->bind_param("isd", $user_id, $basla, $baslangic_alacaq);
            $stIns->execute();
            $stIns->close();
        }
    }
}

/* ======================================================
   5) Ödənilən (ümumi + bu ay)
====================================================== */
// Ümumi (seçilən ayın sonuna qədər) — lazım ola bilər
$odQ_total = $conn->query("
    SELECT COALESCE(SUM(mebleg),0) AS odenilen
    FROM isci_odenisleri
    WHERE user_id = $user_id
      AND tarix <= '$bitir_sql'
");
if (!$odQ_total) die('SQL xətası (ödəniş cəmi): '.$conn->error);
$odenilen_total = (float)$odQ_total->fetch_assoc()['odenilen'];

// Bu ay (seçilən ay daxilində)
$odQ_ay = $conn->query("
    SELECT COALESCE(SUM(mebleg),0) AS odenilen
    FROM isci_odenisleri
    WHERE user_id = $user_id
      AND tarix BETWEEN '$basla_sql' AND '$bitir_sql'
");
if (!$odQ_ay) die('SQL xətası (bu ay ödəniş cəmi): '.$conn->error);
$odenilen_ay = (float)$odQ_ay->fetch_assoc()['odenilen'];

// ✅ Maaş hesabı PASSIVdirsə, qalıq/hesablamalarda ödəniş cəmini də nəzərə alma
if ((int)$maas_cerime_apply === 0) {
    $odenilen_total = 0.0;
    $odenilen_ay    = 0.0;
}
/* ======================================================
   5.5) Ödənişlərin gün-gün cəmi
   - TOTAL: bot/kart/nağd hamısı
   - MANUAL: yalnız "Maaş ödənişi (əl ilə)" tipli (edit üçün)
====================================================== */

// ✅ TOTAL (hamısı)
$odenis_gun_map = [];
$odGunQ = $conn->query("
    SELECT DATE(tarix) AS gun, SUM(mebleg) AS odenis
    FROM isci_odenisleri
    WHERE user_id = $user_id
      AND tarix BETWEEN '$basla_sql' AND '$bitir_sql'
    GROUP BY DATE(tarix)
");
if ($odGunQ) {
    while ($rowO = $odGunQ->fetch_assoc()) {
        $odenis_gun_map[$rowO['gun']] = (float)$rowO['odenis'];
    }
}

// ✅ MANUAL (yalnız əl ilə maaş)
$odenis_gun_manual_map = [];
$payBaseAzEsc = $conn->real_escape_string($PAY_BASE_AZ);
$payBaseTrEsc = $conn->real_escape_string($PAY_BASE_TR);

$odGunManualQ = $conn->query("
    SELECT DATE(tarix) AS gun, SUM(mebleg) AS odenis
    FROM isci_odenisleri
    WHERE user_id = $user_id
      AND tarix BETWEEN '$basla_sql' AND '$bitir_sql'
      AND (qeyd LIKE '{$payBaseAzEsc}%' OR qeyd LIKE '{$payBaseTrEsc}%')
    GROUP BY DATE(tarix)
");
if ($odGunManualQ) {
    while ($rowM = $odGunManualQ->fetch_assoc()) {
        $odenis_gun_manual_map[$rowM['gun']] = (float)$rowM['odenis'];
    }
}




/* ======================================================
   5.5.1) ✅ Ödəniş redaktə map (günlük son əl ilə ödəniş ID-si)
   - "Bu gün alınan" sütununda edit ikonu üçün lazımdır.
====================================================== */
$odenis_edit_map = [];
$odEditQ = $conn->query("
    SELECT t.id, DATE(tarix) AS gun, t.mebleg, t.qeyd
    FROM isci_odenisleri t
    INNER JOIN (
        SELECT DATE(tarix) AS gun, MAX(id) AS max_id
        FROM isci_odenisleri
        WHERE user_id = $user_id
          AND tarix BETWEEN '$basla_sql' AND '$bitir_sql'
AND (qeyd LIKE 'Maaş ödənişi (əl ilə)%' OR qeyd LIKE 'Maas odenisi (el ile)%')
        GROUP BY DATE(tarix)
    ) x ON x.max_id = t.id
");
if ($odEditQ) {
    while ($rowE = $odEditQ->fetch_assoc()) {
        $odenis_edit_map[$rowE['gun']] = [
            'id'     => (int)$rowE['id'],
            'mebleg' => (float)$rowE['mebleg'],
            'qeyd'  => ($rowE['qeyd'] ?? '')
        ];
    }
}


/* ======================================================
   5.6) ✅ İcazə saatları map
====================================================== */
$icaze_map = [];
$icQ = $conn->query("
    SELECT tarix, saat, qeyd
    FROM isci_icaze_saat
    WHERE user_id = $user_id
      AND tarix BETWEEN '$basla' AND '$bitir'
");
if ($icQ) {
    while ($ir = $icQ->fetch_assoc()) {
        $icaze_map[$ir['tarix']] = [
            'saat' => (float)$ir['saat'],
            'qeyd' => $ir['qeyd'] ?? ''
        ];
    }
}



/* ======================================================
   5.6.1) ✅ Giriş/Çıxış manual map
====================================================== */
$gc_manual_map = [];
$gcQ = $conn->query("
    SELECT tarix, giris, cixis, qeyd
    FROM isci_giris_cixis_manual
    WHERE user_id = $user_id
      AND tarix BETWEEN '$basla' AND '$bitir'
");
if ($gcQ) {
    while ($gr = $gcQ->fetch_assoc()) {
        $gc_manual_map[$gr['tarix']] = [
            'giris' => (string)($gr['giris'] ?? ''),
            'cixis' => (string)($gr['cixis'] ?? ''),
            'qeyd'  => (string)($gr['qeyd'] ?? '')
        ];
    }
}







/* ======================================================
   5.7) ✅ Bayram günləri map (iş olmayan günlər)
====================================================== */
$bayram_map = [];
$bayramQ = $conn->query("
    SELECT tarix, qeyd
    FROM isci_bayram_gunleri
    WHERE tarix BETWEEN '$basla' AND '$bitir'
");
if ($bayramQ) {
    while ($br = $bayramQ->fetch_assoc()) {
        $bayram_map[$br['tarix']] = $br['qeyd'] ?? '';
    }
}

/* ======================================================
   5.8) ✅ Bazar (Sunday) iş günü override-larını oxu + helper-lər
   - Bayram prioritetdir (bayramdırsa, bazar iş günü olsa belə iş günü sayılmır)
====================================================== */

// table_exists yoxdursa -> səhifə fatal verir (ona görə mütləq burda olsun)
if (!function_exists('table_exists')) {
  function table_exists(mysqli $conn, string $t): bool {
    $t = $conn->real_escape_string($t);
    $q = $conn->query("SHOW TABLES LIKE '$t'");
    return $q && $q->num_rows > 0;
  }
}

// Bayram + bazar override qaydası
if (!function_exists('is_business_day')) {
  function is_business_day(DateTime $dt, array $holiday_set, array $sunday_override): bool {
    $d = $dt->format('Y-m-d');
    $w = (int)$dt->format('w'); // 0=bazar

    // 1) Bayram → həmişə istirahət (prioritet)
    if (isset($holiday_set[$d])) return false;

    // 2) Bazar → default istirahət, ancaq override varsa 1 olarsa iş günü
    if ($w === 0) {
      if (isset($sunday_override[$d])) return ((int)$sunday_override[$d] === 1);
      return false;
    }

    // 3) Qalan günlər → iş günü
    return true;
  }
}

// Bayram set (hesablama üçün sürətli yoxlama)
$bayram_set = [];
foreach ($bayram_map as $d => $q) {
  $bayram_set[$d] = true;
}

// ✅ Bazar override-ları (tarix => 1/0) + qeyd
$sunday_override_set  = []; // tarix => 1/0
$sunday_override_qeyd = []; // tarix => qeyd

if (table_exists($conn, 'isci_is_gunu_override')) {
  $ovQ = $conn->query("
    SELECT tarix, is_is_gunu, qeyd
    FROM isci_is_gunu_override
    WHERE tarix BETWEEN '$basla' AND '$bitir'
  ");
  if ($ovQ) {
    while ($ov = $ovQ->fetch_assoc()) {
      $t = $ov['tarix'];
      $sunday_override_set[$t]  = (int)($ov['is_is_gunu'] ?? 0);
      $sunday_override_qeyd[$t] = (string)($ov['qeyd'] ?? '');
    }
  }
}
// ✅ Təqvim üzrə faktiki bazar günlərini say (override/bayram vecinə deyil)
function count_sundays_in_range(string $start, string $end): int {
    $s = new DateTime($start);
    $e = new DateTime($end);
    $e->setTime(0, 0, 0);

    $cnt = 0;
    while ($s <= $e) {
        if ((int)$s->format('w') === 0) $cnt++; // 0=bazar
        $s->modify('+1 day');
    }
    return $cnt;
}




// ✅ Bazar günü iş günü override cədvəli
if (!table_exists($conn, 'isci_is_gunu_override')) {
  $sql = "CREATE TABLE IF NOT EXISTS isci_is_gunu_override (
    id INT AUTO_INCREMENT PRIMARY KEY,
    tarix DATE NOT NULL,
    is_is_gunu TINYINT(1) NOT NULL DEFAULT 1,   -- 1=iş günü, 0=iş günü deyil
    qeyd VARCHAR(255) DEFAULT '',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_tarix (tarix)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
  $conn->query($sql);
}




/* ======================================================
   6) İş günü / günlük və saatlıq maaş
====================================================== */
function count_workdays_without_sunday(string $start, string $end): int {
    $s = new DateTime($start);
    $e = new DateTime($end);
    $e->setTime(0, 0, 0);

    $count = 0;
    while ($s <= $e) {
        if ($s->format('w') != 0) $count++; // bazar çıx
        $s->modify('+1 day');
    }
    return $count;
}

// ✅ İSTƏK: İş günü sayında bayramı çıxma, yalnız bazarları çıx (bazar override=1 olsa iş günü sayılır)
function count_workdays_sunday_only(string $start, string $end, array $sunday_override): int {
    $s = new DateTime($start);
    $e = new DateTime($end);
    $e->setTime(0, 0, 0);

    $count = 0;
    while ($s <= $e) {
        $d = $s->format('Y-m-d');
        $w = (int)$s->format('w'); // 0=bazar

        if ($w === 0) {
            // Bazar — yalnız override varsa iş günü say
            if (isset($sunday_override[$d]) && (int)$sunday_override[$d] === 1) {
                $count++;
            }
        } else {
            // Digər günlər — bayram olsa belə sayılır (istək belədir)
            $count++;
        }

        $s->modify('+1 day');
    }
    return $count;
}


// ✅ İSTƏK: yalnız təqvimdəki bazar günlərini çıx
// Heç bir bayram/override nəzərə alma!
$ay_total_days  = (int)date('t', strtotime($basla)); // ayın gün sayı (28/29/30/31)
$ay_sunday_cnt  = count_sundays_in_range($basla, $bitir);
$ish_gunu_sayi  = max(0, $ay_total_days - $ay_sunday_cnt);


// ✅ Summary üçün ay-sonu maaşı (dəyişiklik varsa ona görə)
$ayliq_maas_summary = ((int)$maas_cerime_apply === 0)
  ? 0.0
  : axca_effective_monthly_salary($bitir, (float)$ayliq_maas, $maas_changes);

$gunluk_maas  = 0;
$saatliq_maas = 0;

if ($ayliq_maas_summary > 0 && $ish_gunu_sayi > 0) {
    $gunluk_maas = $ayliq_maas_summary / $ish_gunu_sayi;
    if ($gunluk_saat > 0) $saatliq_maas = $gunluk_maas / $gunluk_saat;
}


/* ======================================================
   8) Aylıq gündəlik cədvəl (✅ yalnız giriş+çıxış varsa hesabla)
====================================================== */
$daily_rows       = [];
$cum_maas         = $baslangic_alacaq;
$total_qazanilan  = 0.0;
$cum_odenilen     = 0.0;
$bugunki_maas     = null;

$dayNames = ['Bazar','B.e','Ç.a','Çərş','C.a','Cümə','Şənbə'];

// ✅ Aylıq gecikmə grace (dəqiqə)
// - `gecikme_limit_saat` sütunundan gəlir (saat).
// ✅ Aylıq gecikmə grace (SANİYƏ) — 1 saat = 3600 saniyə
if (!isset($GECIKME_LIMIT_SAAT) || (float)$GECIKME_LIMIT_SAAT <= 0) $GECIKME_LIMIT_SAAT = 1.0;
$AYLIQ_GECIKME_GRACE_SEC = (int)round((float)$GECIKME_LIMIT_SAAT * 3600);

// Aylıq gecikmə yığımı (saniyə)
$ay_gecikme_top_sec    = 0; // ✅ aylıq CƏRİMƏ vaxtı yığımı (gecikmə + gəlməmə, raw saniyə)
$ay_gecikme_cerime_sec = 0; // (gecikmə üçün) cəriməyə düşən saniyə
$ay_gelmeme_top_sec    = 0; // ✅ yalnız gəlməmə (çatışmayan saat) üçün aylıq yığım
$ay_gecikme_raw_sec      = 0; // ✅ aylıq gecikmə (raw) saniyəsi
$ay_gecikme_cerime_mebleg = 0.0; // ✅ aylıq gecikmə cəriməsi (AZN)
$ay_elave_sec            = 0; // ✅ aylıq əlavə saat (saniyə)
$ay_elave_mebleg         = 0.0; // ✅ aylıq əlavə maaş (AZN)


// ✅ Aylıq cərimə grace saniyəsi (gecikmə_limit_saat-dan gəlir)
$AYLIQ_CERIME_GRACE_SEC = (int)round(max(0.0, (float)$GECIKME_LIMIT_SAAT) * 3600);

$dt  = new DateTime($basla);
$end = new DateTime($bitir);



// ✅ Günlük (base) maaş üçün aylıq 1 saatlıq güzəşt (grace)
// - gecikmə_limit_saat (saat) -> saniyə
$AYLIQ_BASE_GRACE_SEC   = (int)round(max(0.0, (float)$GECIKME_LIMIT_SAAT) * 3600);
$ay_base_grace_used_sec = 0; // ay boyu yığılan "çatışma" saniyəsi (base kəsintisi üçün)

while ($dt <= $end) {
    $dateStr      = $dt->format('Y-m-d');
    
    
    // ✅ Bu gün üçün effektiv aylıq maaş (maaş artımı tarixçəsinə görə)
$ayliq_maas_day = ((int)$maas_cerime_apply === 0)
  ? 0.0
  : axca_effective_monthly_salary($dateStr, (float)$ayliq_maas, $maas_changes);

// ✅ Bu gün üçün günlük/saatlıq maaş
$gunluk_maas_day  = 0.0;
$saatliq_maas_day = 0.0;

if ($ayliq_maas_day > 0 && $ish_gunu_sayi > 0) {
  $gunluk_maas_day = $ayliq_maas_day / $ish_gunu_sayi;
  if ($gunluk_saat > 0) $saatliq_maas_day = $gunluk_maas_day / $gunluk_saat;
}

    
    
    
    $w            = (int)$dt->format('w');
    $gun_ad       = $dayNames[$w];
    $isSunday     = ($w == 0);
    $isFuture     = ($dateStr > $bugun);
    $isBeforeHire = ($ise_qebul_tarixi && $dateStr < $ise_qebul_tarixi);
$isAfterExit  = (!empty($isden_cixis_tarixi) && $dateStr > $isden_cixis_tarixi);

    $isHoliday    = isset($bayram_map[$dateStr]);
    $bayram_qeyd  = $isHoliday ? ($bayram_map[$dateStr] ?? '') : '';
    $isHoliday    = isset($bayram_set[$dateStr]); // əvvəlki kimi
    $bayram_qeyd  = $isHoliday ? ($bayram_map[$dateStr] ?? '') : '';

    // ✅ Yeni qayda: bayram + bazar override nəzərə alınsın
    $isNonWork = !is_business_day($dt, $bayram_set, $sunday_override_set);

    // ZKTeco giriş/çıxış (✅ FIX: max overtime param əlavə olundu)
    $gc        = gun_ucun_giris_cixis($conn, $user_id, $dateStr, $is_baslama, $is_bitme, $GIRIS_ERKEN_IZIN_DEQ, $CIXIS_MAX_SAAT);
    $ilk_full  = $gc['ilk'];
    $son_full  = $gc['son'];
    $hasIn     = $gc['has_in'];
    $hasOut    = $gc['has_out'];

    // Auto-fixed shift
    $auto_fixed_shift = false;

    $giris_saat = $ilk_full ? substr($ilk_full, 11, 5) : '';
    $cixis_saat = $son_full ? substr($son_full, 11, 5) : '';
    $worked_sec  = (int)($gc['worked_sec'] ?? 0);
    $worked_hours = (float)($gc['worked_hours'] ?? ($worked_sec / 3600.0));

    $has_any = $gc['has_any'] ?? ($hasIn || $hasOut);

    $norm_start_ts   = strtotime($dateStr . ' ' . $is_baslama);
    $norm_end_ts     = strtotime($dateStr . ' ' . $is_bitme);
    $accept_start_ts = $norm_start_ts - ($GIRIS_ERKEN_IZIN_DEQ * 60);
    $accept_end_ts   = $norm_end_ts + ($CIXIS_MAX_SAAT * 3600);

    // Default calc
    $ilk_full_calc = $ilk_full;
    $son_full_calc = $son_full;

    // Erkən giriş filtri
    if ($hasIn && $ilk_full) {
        $in_ts = strtotime($ilk_full);
        if ($in_ts < $accept_start_ts) {
            $hasIn = false; $ilk_full = null; $ilk_full_calc = null; $giris_saat = '';
        }
    }
    // Gec çıxış limiti
    if ($hasOut && $son_full) {
        $out_ts = strtotime($son_full);
        if ($out_ts > $accept_end_ts) {
            $son_full_calc = date('Y-m-d H:i:s', $accept_end_ts);
        } else {
            $son_full_calc = $son_full;
        }
    } else {
        $son_full_calc = null;
    }

    if (!$hasIn) $ilk_full_calc = null;
    if (!$hasOut) $son_full_calc = null;

    if (!$auto_fixed_shift && (!$hasIn || !$hasOut)) {
        $worked_sec = 0;
        $worked_hours = 0.0;
    }
    // ✅ ZKTeco tələb deyil + gecikmə apply yoxdursa → heç punch yoxdursa avto shift
if ($zkteco_required == 0 && $gecikme_apply == 0 && !$isNonWork && !$isFuture && !$isBeforeHire && !$isAfterExit) {
    if (!$has_any) {
        $auto_fixed_shift = true;
        $giris_saat = '08:00';
        $cixis_saat = '17:30';
        $worked_sec  = (int)round($gunluk_saat * 3600);
        $worked_hours = (float)$gunluk_saat;
    }
}


    /* ======================================================
       ✅ Manual giriş/çıxış override (admin edit)
       - isci_giris_cixis_manual cədvəlindən oxunan dəyərlər
       - Hesablamalar manual vaxtlara görə yenilənsin deyə burada tətbiq olunur
    ====================================================== */
    if (!$isFuture && !$isBeforeHire && !$isAfterExit && isset($gc_manual_map[$dateStr])) {
        $mg = trim((string)($gc_manual_map[$dateStr]['giris'] ?? ''));
        $mc = trim((string)($gc_manual_map[$dateStr]['cixis'] ?? ''));

        // TIME gəlirsə HH:MM:SS -> HH:MM
        $mg_hm = ($mg !== '') ? substr($mg, 0, 5) : '';
        $mc_hm = ($mc !== '') ? substr($mc, 0, 5) : '';

        if ($mg_hm !== '' || $mc_hm !== '') {
            $giris_saat = $mg_hm;
            $cixis_saat = $mc_hm;

            $hasIn  = ($giris_saat !== '');
            $hasOut = ($cixis_saat !== '');
            $has_any = ($hasIn || $hasOut);

            // manual varsa artıq "auto shift" kimi sayma
            $auto_fixed_shift = false;

            $ilk_full_calc = $hasIn  ? ($dateStr . ' ' . $giris_saat . ':00') : null;
            $son_full_calc = $hasOut ? ($dateStr . ' ' . $cixis_saat . ':00') : null;

            // Digər hissələrdə istifadə oluna bilər
            $ilk_full = $ilk_full_calc;
            $son_full = $son_full_calc;

            // İşlənən saatı iş pəncərəsinə görə hesabla
            if ($hasIn && $hasOut) {
                $in_ts  = strtotime($ilk_full_calc);
                $out_ts = strtotime($son_full_calc);

                $win_start = strtotime($dateStr . ' ' . $is_baslama);
                $win_end   = strtotime($dateStr . ' ' . $is_bitme);

                $seg_start = max($in_ts, $win_start);
                $seg_end   = min($out_ts, $win_end);

                $worked_sec   = ($seg_end > $seg_start) ? (int)($seg_end - $seg_start) : 0;
                $worked_hours = max(0.0, $worked_sec / 3600.0);
            } else {
                $worked_sec = 0;
                $worked_hours = 0.0;
            }
        }
    }

    // İcazə
    $icaze_saat = isset($icaze_map[$dateStr]) ? (float)$icaze_map[$dateStr]['saat'] : 0;
    if ($icaze_saat < 0) $icaze_saat = 0;
    if ($icaze_saat > 24) $icaze_saat = 24;
    $icaze_qeyd = isset($icaze_map[$dateStr]) ? ($icaze_map[$dateStr]['qeyd'] ?? '') : '';

    // Hesablama icazəsi
    $hasZkCalc = ($hasIn && $hasOut);
    if ($isFuture || $isBeforeHire) {
        $canCalc = false;
    } elseif ($isNonWork) {
        $canCalc = $hasZkCalc;
    } else {
        if ($zkteco_required == 0) {
            $canCalc = (!$has_any) ? true : $hasZkCalc;
        } else {
            $canCalc = $hasZkCalc;
        }
    }

  // Status Text
if ($isAfterExit) {
    $status_text = 'İşdən çıxıb';

} elseif ($isFuture || $isBeforeHire) {
    $status_text = '—';

} elseif ($isHoliday) {
    if (!$hasIn) $status_text = 'Bayram (istirahət)';
    elseif ($hasIn && !$hasOut) $status_text = 'Bayram işi (çıxış yoxdur)';
    else $status_text = 'Bayram işi (Bayram is gunu)';

} elseif ($isNonWork) {
    if (!$hasIn) $status_text = 'Bazar (istirahət)';
    elseif ($hasIn && !$hasOut) $status_text = 'Bazar işi (çıxış yoxdur)';
    else $status_text = 'Bazar işi (Bazar is gunu)';

} else {
    if (!$hasIn && $zkteco_required == 0) {
        $status_text = 'İş günü (avto)';
    } elseif ($hasIn && !$hasOut) {
        $status_text = ($zkteco_required == 0) ? 'Gəlib (avto çıxış)' : 'Gəlib (çıxış yoxdur)';
    } else {
        $status_text = 'İş günü ';
    }
}


    // Qeyd
   // Qeyd
$qeydler = '';

if ($isAfterExit) {
    // ✅ işdən çıxışdan sonra heç bir qeyd hesablaması etmə
    $qeydler = 'İşdən çıxıb';

} elseif (!$isFuture && !$isBeforeHire) {

    // ✅ BURADA sənin əvvəlki qeyd logic-in olduğu kimi qalır:
    if ($isHoliday) {
        $extra = ($bayram_qeyd !== '') ? (' — ' . $bayram_qeyd) : '';
        if ($hasIn && !$hasOut) $qeydler = 'ZKTeco giriş var' . $extra;
        else if ($hasZkCalc) $qeydler = 'ZKTeco (bayram)' . $extra;
        else $qeydler = 'Bayram' . $extra;

    } elseif ($isNonWork) {
        if ($hasIn && !$hasOut) $qeydler = 'ZKTeco giriş var';
        else if ($hasZkCalc) $qeydler = 'ZKTeco (bazar)';
        else $qeydler = 'Bazar';

    } else {
        if ($hasIn && !$hasOut) $qeydler = 'ZKTeco giriş var, çıxış yoxdur';
        else if ($hasZkCalc) $qeydler = 'ZKTeco';
        else if ($zkteco_required == 0) $qeydler = 'Avtomatik hesab';
        else $qeydler = 'Giriş yoxdur';
    }
}

// ⚠️ vacib: “Avtomatik (ZKTeco tələb deyil)” yazısı işdən çıxıb vəziyyətini üstələməsin
if ($auto_fixed_shift && !$isAfterExit) {
    $qeydler = 'Avtomatik (ZKTeco tələb deyil)';
}


    $base = 0.0;
   $unfinished = ($hasIn && !$hasOut);
$row_final  = (!$isFuture && !$isBeforeHire && !$isAfterExit && !$unfinished && (!$isNonWork || $hasZkCalc));


    // ✅ Maaş/Cərimə hesablaması PASSIVdirsə bu gün üçün hesablama yoxdur
    if ((int)$maas_cerime_apply === 0) {
        $canCalc = false;
        $row_final = false;
    }

   // ✅ NEW: Günlük (base) — aylıq 1 saatlıq limit dolmayıbsa base kəsilməsin
if ($row_final && !$isNonWork && $canCalc) {

    $expected_sec = (int)round(max(0.0, (float)$gunluk_saat) * 3600);

    // default: tam gün (base = günlük maaş)
    $payable_sec = $expected_sec;

    if (!$auto_fixed_shift) {

        $icaze_sec = (int)round(max(0.0, (float)$icaze_saat) * 3600);

        // real işlənən + icazə (expected-dən artıq sayma)
        $eff_sec = (int)max(0, (int)$worked_sec + (int)$icaze_sec);
        if ($expected_sec > 0) $eff_sec = min($eff_sec, $expected_sec);

        // gün üzrə çatışma (late/early/az işləmə) -> base kəsintisi üçün
        $missing_sec_today = ($expected_sec > 0) ? max(0, $expected_sec - $eff_sec) : 0;

        // ✅ Grace-i yalnız real punch varsa işə sal (tam "yox" günü 1 saat pulsuz olmasın)
        $apply_grace = (bool)($has_any ?? false);

        $free_today = 0;
        if ($apply_grace && $missing_sec_today > 0 && $AYLIQ_BASE_GRACE_SEC > 0) {
            $rem_grace = (int)max(0, $AYLIQ_BASE_GRACE_SEC - (int)$ay_base_grace_used_sec);
            $free_today = (int)min($missing_sec_today, $rem_grace);

            // grace istifadəsini yığ
            $ay_base_grace_used_sec += (int)$missing_sec_today;
        }

        // grace-dən SONRA qalan hissə base-dən kəsilsin (hər saniyə/dəqiqə dəqiq hesablanır)
        $penal_missing_sec = (int)max(0, $missing_sec_today - $free_today);

        $payable_sec = (int)max(0, $expected_sec - $penal_missing_sec);
    }

    $base = ($payable_sec / 3600.0) * (float)$saatliq_maas;
}



    $gecikme_raw_sec      = 0;
    $gecikme_saat         = 0.0;
    $gecikme_penal_sec    = 0;
    $gecikme_cerime       = 0.0;
    $gelmeme_saat         = 0.0;
    $gelmeme_cerime       = 0.0;
    $cerime_total         = 0.0;
    $artiq_saat           = 0.0;
    $artiq_sec            = 0;
    $artiq_qazanc         = 0.0;
    $icaze_cixim          = 0.0;

    if ($row_final) {
        // İcazə pul çıxımı
        if (!$isNonWork) {
            $expected_sec = (int)round(max(0.0, (float)$gunluk_saat) * 3600);
            $icaze_sec_eff = min($expected_sec > 0 ? $expected_sec : (24*3600), max(0, (int)round((float)$icaze_saat * 3600)));
            $icaze_cixim = ($icaze_sec_eff / 3600.0) * $saatliq_maas;
        }

        // Gəlməmə (✅ aylıq 1 saat grace bitəndən sonra cərimələnəcək)
// Burada yalnız "çatışmayan saniyəni" hesablayırıq. Pul cəriməsi aşağıda grace hesabından sonra çıxılır.
$missing_sec_for_grace = 0;
if (!$isNonWork) {
    $expected_sec = (int)round(max(0.0, (float)$gunluk_saat) * 3600);
    if ($expected_sec > 0) {
        if ($auto_fixed_shift) {
            $eff_sec = $expected_sec;
        } else {
            $icaze_sec = (int)round(max(0.0, (float)$icaze_saat) * 3600);
            $eff_sec   = min($expected_sec, max(0, (int)$worked_sec + $icaze_sec));
        }
        $missing_sec_for_grace = max(0, $expected_sec - $eff_sec);
        $gelmeme_saat          = $missing_sec_for_grace / 3600.0; // göstəriş üçün (ümumi çatışma)
    }
}

// Bazar günü overtime

        if ($isNonWork) {
            $artiq_saat = (float)$worked_hours;
            $elave_emsal  = ($artiq_saat >= $ELAVE_LIMIT_SAAT) ? $ELAVE_EMSAL : 1.0;
            $artiq_qazanc = $artiq_saat * $saatliq_maas * $elave_emsal;
        } else {
            // Həftə içi: ✅ GECİKMƏ + GƏLMƏMƏ cərimələri — aylıq 1 saat (grace) bitəndən sonra hesabla
// Qayda: Ay ərzində gecikmə+gəlməmə toplam 1 saatı keçməyən hissə üçün cərimə YOX.
// Grace-in bu günkü hissəsini əvvəlcə gecikməyə, qalanını gəlməməyə tətbiq edirik (sadə və stabil məntiq).
$gecikme_raw_sec = 0;
$gecikme_saat    = 0.0;

if ($gecikme_apply == 1 && $hasIn && $hasOut && $ilk_full) {
    $norm_start_ts = strtotime($dateStr . ' ' . $is_baslama);
    $in_ts = strtotime($ilk_full);
    if ($in_ts && $in_ts < $norm_start_ts) $in_ts = $norm_start_ts;

    if ($in_ts && $in_ts > $norm_start_ts) {
        $gecikme_raw_sec = (int)max(0, ($in_ts - $norm_start_ts));
    } else {
        $gecikme_raw_sec = 0;
    }
    $gecikme_saat = $gecikme_raw_sec / 3600.0;
}

// ✅ Grace yalnız iş günlərində tətbiq olunur
if (!$isNonWork) {
    $grace_sec  = (int)max(0, $AYLIQ_CERIME_GRACE_SEC);
    $today_raw  = (int)$gecikme_raw_sec + (int)$missing_sec_for_grace;

    if ($today_raw > 0) {
        $before = (int)$ay_gecikme_top_sec;        // əvvəlki toplam (gecikmə+gəlməmə)
        $after  = $before + $today_raw;
        $ay_gecikme_top_sec = $after;

        // bu gün neçə saniyə "pulsuz" düşür?
        $free_today = 0;
        if ($before < $grace_sec) {
            $free_today = min($today_raw, $grace_sec - $before);
        }

        // pulsuzu əvvəl gecikməyə yaz (sonra gəlməmə)
        $free_for_late   = min((int)$gecikme_raw_sec, (int)$free_today);
        $late_penal_sec  = (int)$gecikme_raw_sec - (int)$free_for_late;

        $free_left = (int)$free_today - (int)$free_for_late;
        if ($free_left < 0) $free_left = 0;

        // ✅ Gəlməmə (çatışmayan) üçün grace ayrıca hesablanır (gecikmədən asılı deyil)
        $missing_penal_sec = 0;
        if ((int)$missing_sec_for_grace > 0) {
            $grace_miss_sec = (int)max(0, $AYLIQ_CERIME_GRACE_SEC);
            $before_miss    = (int)$ay_gelmeme_top_sec;

            $ay_gelmeme_top_sec = $before_miss + (int)$missing_sec_for_grace;

            $free_miss_today = 0;
            if ($before_miss < $grace_miss_sec) {
                $free_miss_today = min((int)$missing_sec_for_grace, $grace_miss_sec - $before_miss);
            }

            $missing_penal_sec = (int)$missing_sec_for_grace - (int)$free_miss_today;
            if ($missing_penal_sec < 0) $missing_penal_sec = 0;
        }

        // ✅ Gecikmə cəriməsi (saatlıq maaşa görə)
        $gecikme_penal_sec = max(0, (int)$late_penal_sec);
        $gecikme_cerime = ($gecikme_penal_sec / 3600.0) * $saatliq_maas;
        $gecikme_cerime = round($gecikme_cerime, 3);

        // ✅ Gəlməmə cəriməsi (0.5 AZN/saat) — grace-dən sonra
        $gelmeme_cerime = 0.0;
        if ($missing_penal_sec > 0) {
            $gelmeme_cerime = ($missing_penal_sec / 3600.0) * 0.5;
            $gelmeme_cerime = round($gelmeme_cerime, 3);
        }

        $ay_gecikme_cerime_sec += (int)$gecikme_penal_sec;
        $cerime_total          += (float)$gecikme_cerime + (float)$gelmeme_cerime;
    }
}

// Artıq saat (overtime)

            if ($hasIn && $hasOut && $son_full_calc) {
                $norm_end_ts   = strtotime($dateStr . ' ' . $is_bitme);
                $overtime_cut  = $norm_end_ts + ((int)$CIXIS_GEC_IZIN_DEQ * 60);
                $son_ts        = strtotime($son_full_calc);

                if ($son_ts && $son_ts > $overtime_cut) {
                    $artiq_sec  = (int)max(0, ($son_ts - $norm_end_ts));
                    $artiq_saat = $artiq_sec / 3600.0;

                    $elave_emsal  = ($artiq_saat >= $ELAVE_LIMIT_SAAT) ? $ELAVE_EMSAL : 1.0;
                    $artiq_qazanc = $artiq_saat * $saatliq_maas * $elave_emsal;
                }
            }
        }
    }

    $base           = round($base, 2);
    $icaze_cixim    = round($icaze_cixim, 2);

    // ✅ Cərimələrdə dəqiq hesab (3 rəqəm) — 10 dəq = saatlıq_maas*(10/60) tam otursun
    $gelmeme_saat   = round($gelmeme_saat, 3);
    $gelmeme_cerime = round($gelmeme_cerime, 3);
    $gecikme_cerime = round($gecikme_cerime, 3);
    $cerime_total   = round($cerime_total, 3);

    $artiq_qazanc   = round($artiq_qazanc, 2);
    
    // ✅ TOTAL (bot/kart/nağd hamısı) – Bu gün alınan üçün
$gun_odenis = isset($odenis_gun_map[$dateStr]) ? (float)$odenis_gun_map[$dateStr] : 0.0;

// ✅ MANUAL (yalnız əl ilə maaş) – istəsən ayrıca istifadə edərsən
$gun_odenis_manual = isset($odenis_gun_manual_map[$dateStr]) ? (float)$odenis_gun_manual_map[$dateStr] : 0.0;
    $odenis_id = isset($odenis_edit_map[$dateStr]) ? (int)$odenis_edit_map[$dateStr]['id'] : 0;
    $odenis_single = isset($odenis_edit_map[$dateStr]) ? (float)$odenis_edit_map[$dateStr]['mebleg'] : 0;

    // ✅ Ödəniş qeydi (edit ikonunda göstərmək üçün)
    $odenis_qeyd_full = isset($odenis_edit_map[$dateStr]) ? (string)($odenis_edit_map[$dateStr]['qeyd'] ?? '') : '';
    $odenis_qeyd_note = '';
    if ($odenis_qeyd_full !== '') {
        $qbase = 'Maaş ödənişi (əl ilə)';
        if (strpos($odenis_qeyd_full, $qbase) === 0) {
            $odenis_qeyd_note = trim(substr($odenis_qeyd_full, strlen($qbase)));
            $odenis_qeyd_note = preg_replace('/^[\s\-—:\|]+/u', '', $odenis_qeyd_note);
        } else {
            $odenis_qeyd_note = $odenis_qeyd_full;
        }
    }

// ✅ Bu günün ödənişi (future/before-hire deyilsə təsir etsin)
$gun_odenis_safe = ($isFuture || $isBeforeHire) ? 0.0 : (float)$gun_odenis;

// 1) Günün qazancı (net) — yalnız row_final olanda hesabla
if ($row_final) {
    // Günlük(base)  - gəlməmə(-0.5) + artıq(+) - icazə çıxım(-)
    $net = $base
         - (float)$gelmeme_cerime
         + (float)$artiq_qazanc
         - (float)$icaze_cixim;

    $net = round($net, 2);
} else {
    $net = null; // gün tamamlanmayıbsa maaş hesablanmır
}






// ✅ Günün yekunu cache yaz (umumi_hesabat plan maaş buradan oxuyur)
// - gələcək günlər və işə qəbuldan əvvəl yazmırıq
// - net null-dursa 0 yazırıq (çıxış yoxdursa və s.)
if (!$isFuture && !$isBeforeHire && !$isAfterExit) {
    $cacheVal = ($net === null) ? 0.0 : (float)$net;
    axca_cache_gun_yekun($conn, (int)$user_id, (string)$dateStr, (float)$cacheVal);
}


// 2) ✅ Kumulativlər
// - row_final: net - ödəniş
// - row_final deyil: 0 - ödəniş (yəni yalnız ödəniş alacaqdan çıxılır)
if (!$isFuture && !$isBeforeHire) {

    // ödənilən həmişə artsın (bugünkü ödəniş)
    $cum_odenilen += $gun_odenis_safe;

    if ($row_final) {
        // qazanc yalnız tamamlanmış günlərdə yığılsın
        $total_qazanilan += (float)$net;

        // alacaq dəyişimi: net - ödəniş
        $cum_maas += ((float)$net - $gun_odenis_safe);

        if ($dateStr === $bugun) $bugunki_maas = $net;
    } else {
        // ✅ gün tamamlanmayıb → maaş 0 say, amma ödənişi alacaqdan çıx
        $cum_maas -= $gun_odenis_safe;
    }

    // bu sətirdə də görünməsi üçün
    $total_qazanilan_for_row = $row_final ? round($total_qazanilan, 2) : null;
    $cum_odenilen_for_row    = round($cum_odenilen, 2);
    $cum_maas_for_row        = round($cum_maas, 2);

} else {
    // gələcək / işə qəbuldan əvvəl — heç nə göstərmə
    $total_qazanilan_for_row = null;
    $cum_odenilen_for_row    = null;
    $cum_maas_for_row        = null;
}

    $gun_odenis_for_row = ($isFuture || $isBeforeHire) ? null : $gun_odenis;

    // ✅ Aylıq toplamlar (yuxarı summary üçün)
    if ($row_final) {
        $ay_gecikme_raw_sec       += (int)($gecikme_raw_sec ?? 0);
        $ay_gecikme_cerime_mebleg += (float)($gecikme_cerime ?? 0);
        $ay_elave_sec             += (int)round(max(0.0, (float)$artiq_saat) * 3600);
        $ay_elave_mebleg          += (float)($artiq_qazanc ?? 0);
    }

    $daily_rows[] = [
        'tarix'         => $dateStr,
        'gun'           => $gun_ad,
        'status'        => $status_text,
        'base'          => $base,
        'giris_saat'    => $giris_saat,
        'cixis_saat'    => $cixis_saat,
        'gecikme_saat'  => $gecikme_saat,
        'gecikme_sec'   => (int)($gecikme_raw_sec ?? 0),
        'cerime'        => $gecikme_cerime,
        'cerime_total'  => $cerime_total,
        'gecikme_cerime'=> $gecikme_cerime,
        'gelmeme_saat'  => $gelmeme_saat,
        'gelmeme_cerime'=> $gelmeme_cerime,
        'artiq_saat'    => $artiq_saat,
        'artiq_sec'     => (int)($artiq_sec ?? 0),
        'artiq_qazanc'  => $artiq_qazanc,
        'icaze_saat'    => $icaze_saat,
        'icaze_cixim'   => $icaze_cixim,
        'icaze_qeyd'    => $icaze_qeyd,
        'net'           => $net,
        'gun_odenis'    => $gun_odenis_for_row,
        'gun_odenis_qeyd' => $odenis_qeyd_note,
        'odenis_id'     => (int)$odenis_id,
        'odenis_single' => (float)$odenis_single,
        'cum_odenis'    => $cum_odenilen_for_row,
        'cum_maas'      => $cum_maas_for_row,
        'qeydler'       => $qeydler,
       'is_future'     => $isFuture,
'is_before'     => $isBeforeHire,
'is_after_exit' => $isAfterExit
];

    $dt->modify('+1 day');
}

// ✅ Summary üçün hesablamalar
$ay_gecikme_cerime_mebleg = round((float)$ay_gecikme_cerime_mebleg, 2);
$ay_elave_mebleg          = round((float)$ay_elave_mebleg, 2);
$ayliq_gecikme_hms        = duration_hms((int)$ay_gecikme_raw_sec);
$ayliq_elave_hms          = duration_hms((int)$ay_elave_sec);

$dovr_maasi       = $total_qazanilan;
$maas_hesabi_cemi = $baslangic_alacaq + $dovr_maasi;
$qaliq_maas       = $maas_hesabi_cemi - $odenilen_ay;
$bugune_qeder_yekun = $cum_maas;










/* ===========================
   ✅ CACHE ONLY MODE
   - umumi_hesabat bu rejimlə çağıracaq
   - cache yazılıb qurtarandan sonra HTML çıxarmadan çıxır
=========================== */
if ($is_admin && isset($_GET['cache_only']) && $_GET['cache_only'] == '1') {
    header('Content-Type: text/plain; charset=utf-8');
    echo "OK";
    exit;
}








/* ======================================================
   9) İşlərin siyahısı
====================================================== */
$detallar = $conn->query("
    SELECT d.*,
           s.id AS sifaris_no,
           s.aciqlama AS sifaris_adi,
           e.nov AS proses_adi
    FROM is_emri_detallar d
    INNER JOIN is_emri e ON d.is_emri_id = e.id
    LEFT JOIN sifarisler s ON s.id = d.sifaris_id
    WHERE e.usta_id = $user_id
      AND d.tamamlama_tarixi BETWEEN '$basla_sql' AND '$bitir_sql'
    ORDER BY d.tamamlama_tarixi DESC, d.id DESC
");
if (!$detallar) die("SQL xətası (detallar): ".$conn->error);

/* ======================================================
   10) Ödəniş siyahısı
====================================================== */
$odenisler = $conn->query("
    SELECT *, COALESCE(created_at, tarix) AS created_ts
    FROM isci_odenisleri
    WHERE user_id = $user_id
      AND tarix BETWEEN '$basla_sql' AND '$bitir_sql'
    ORDER BY created_ts DESC, id DESC
");
if (!$odenisler) die("SQL xətası (ödənişlər): ".$conn->error);
?>
<!DOCTYPE html>
<html lang="az">
<head>
    
    
    <meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= h($user['login']) ?> — Hesabım</title>
    <style>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= htmlspecialchars(($isci_ad ?? $isci_name ?? $ustanin_adi ?? 'İşçi') . ' — Hesabım', ENT_QUOTES, 'UTF-8') ?></title>   body { font-family: Arial, sans-serif; background:#f4f4f4; padding:10px; margin:0; }

h2 { margin:6px 0 10px; } /* ✅ cədvəl başlığı yuxarı qalxsın */

    .sub { color:#555; margin-bottom:5px; }
.card { background:#fff; padding:12px; border-radius:8px; margin-bottom:12px; }    .summary { display:flex; gap:12px; flex-wrap:wrap; }

    .summary .item { flex:1; min-width:170px; text-align:center; }
    .summary .item h3 { margin-bottom:5px; font-size:13px; text-transform:uppercase; color:#666; }
    .summary .item .val { font-size:18px; font-weight:bold; }
    .green { color:green; }
    .red { color:red; }
    form.filter { margin-bottom:15px; padding:10px; background:#fff; border-radius:6px; display:inline-block; }
    table { width:100%; border-collapse: collapse; background:#fff; }
    th, td { padding:3px 4px; border:1px solid #ddd; font-size:11px; }
    th { background:#eee; }
    .big-table th, .big-table td { font-size:14px; font-weight:bold; text-align:center; vertical-align:middle; }
    .num { text-align:right; }
    .th-date { width:90px; }
    .td-date { width:90px; white-space:nowrap; }
    .back-btn { display:inline-block; margin-bottom:10px; margin-right:10px; padding:8px 14px; background:#3498db; color:#fff; text-decoration:none; border-radius:4px; font-size:13px; }
.mini { background:#fafafa; padding:8px; border-radius:6px; display:inline-block; margin:4px 0; }

/* başlıq blokunu da bir az yığcam et */    input[type="number"]{ width:90px; }
    input[type="date"]{ width:160px; }
    input[type="text"]{ width:240px; }

    /* ==========================
       ✅ Səliqəli başlıq (v6)
    ========================== */
.pagehead{
  background:#fff;
  border-radius:10px;
  padding:10px 14px;
  border:1px solid #e6e6e6;
  margin:0 0 10px;
}    .pagehead-top{ display:flex; justify-content:space-between; align-items:flex-start; gap:12px; flex-wrap:wrap; }
    .page-title{ margin:0; font-size:28px; line-height:1.1; }
    .page-meta{ margin-top:6px; color:#555; line-height:1.4; }
    .flag-row{ margin-top:6px; display:flex; gap:8px; flex-wrap:wrap; }
    .flag-pill{ display:inline-flex; gap:6px; align-items:center; padding:3px 10px; border-radius:999px; background:#f2f2f2; font-size:12px; color:#444; }
    /* il/ay filteri də yuxarı yığılsın */
form.filter-inline{
  margin-top:8px;
  padding:8px 10px;
  background:#fafafa;
  border-radius:8px;
  border:1px solid #eee;
  display:flex;
  gap:10px;
  align-items:center;
  flex-wrap:wrap;
}
    form.filter-inline label{ font-size:13px; color:#555; }
    form.filter-inline select{ padding:6px 10px; font-size:13px; }
    form.filter-inline button{ padding:7px 12px; border:0; border-radius:6px; background:#111; color:#fff; cursor:pointer; }
    form.filter-inline button:hover{ opacity:.92; }
    .pagehead-actions{ display:flex; gap:10px; align-items:flex-start; flex-wrap:wrap; }
    @media (max-width:520px){
        .page-title{ font-size:22px; }
        .pagehead-actions{ width:100%; }
        .back-btn{ width:100%; text-align:center; }
    }


/* ✅ Kiçik edit ikon (pencil) */
.cell-edit{
    display:inline-flex;
    align-items:center;
    justify-content:center;
    gap:6px;
    width:100%;
}
.edit-btn{
    border:0;
    background:transparent;
    cursor:pointer;
    font-size:12px;
    line-height:1;
    padding:0 2px;
    opacity:.75;
}
.edit-btn:hover{ opacity:1; }


/* ==========================
   ✅ MOBILE RESPONSIVE PATCH
   - Telefonlarda zoom/scroll problemini aradan qaldırır
   - Cədvəllər yatay scroll ilə rahat açılır
   (2026-01)
========================== */
*{ box-sizing:border-box; }
img{ max-width:100%; height:auto; }
.table-wrap{
  width:100%;
  overflow-x:auto;
  -webkit-overflow-scrolling:touch;
}
.table-wrap:focus{ outline: none; }

/* böyük cədvəl çox sütunludur — minimum eni saxla ki yatay scroll işləsin */
.table-wrap .big-table{ min-width: 980px; }

/* klik hədəfləri böyüsün */
button, .back-btn, input[type="submit"]{ touch-action:manipulation; }

/* ✅ Mobil qaydalar */
@media (max-width: 900px){
  .page-title{ font-size:22px; }
  .summary .item{ min-width:150px; }
  th,td{ padding:6px 6px; font-size:12px; }
  .big-table th, .big-table td{ font-size:12px; }
}

@media (max-width: 600px){
  body{ padding:6px; }
  .pagehead-top{ flex-direction:column; align-items:stretch; }
  .pagehead-actions{ width:100%; }
  .back-btn{
    display:block;
    width:100%;
    text-align:center;
    margin-right:0;
  }

  /* formalar tam en */
  form.filter-inline, form.mini{
    width:100%;
    display:block;
  }
  form.filter-inline label{ display:block; margin:6px 0 4px; }
  form.filter-inline select, form.filter-inline button{ width:100%; }
  form.filter-inline select{ margin-bottom:8px; }

  input[type="number"],
  input[type="date"],
  input[type="text"],
  input[type="time"],
  select,
  textarea{
    width:100% !important;
    max-width:100% !important;
    padding:10px 10px;
    font-size:16px; /* iOS zoom fix */
  }
  button, input[type="submit"]{
    width:100%;
    padding:10px 12px;
    font-size:16px;
  }

  /* summary blokları 2 sütun, çox balaca ekranda 1 sütun */
  .summary{ gap:8px; }
  .summary .item{ flex:1 1 48%; min-width:0; }
}

@media (max-width: 420px){
  .summary .item{ flex:1 1 100%; }
  .page-title{ font-size:20px; }
  th,td{ font-size:11px; }
  .big-table th, .big-table td{ font-size:11px; }
  .table-wrap .big-table{ min-width: 860px; }
}

</style>
<link rel="stylesheet" href="assets/modern.css?v=5">
</head>
<body class="mo">
<div style="max-width:900px;margin:10px auto 0;padding:0 12px"><a href="isci_giris_foto.php" style="display:inline-block;padding:10px 14px;border-radius:10px;background:#2563eb;color:#fff;font-weight:700;text-decoration:none">📸 İşə giriş (şəkil)</a></div>

<div class="pagehead">
    <div class="pagehead-top">
        <div class="pagehead-info">
            <h1 class="page-title">Maaş Hesabım</h1>

            <div class="page-meta">
                İstifadəçi: <b><?= h($user['login']) ?></b> (<?= h($user['rol']) ?><?= $vezife ? ' – '.h($vezife) : '' ?>)

                <div class="flag-row">
                    <span class="flag-pill">ZKTeco tələb: <b><?= ($zkteco_required==1 ? 'Bəli' : 'Xeyr') ?></b></span>
                    <span class="flag-pill">Gecikmə cəriməsi: <b><?= ($gecikme_apply==1 ? 'Bəli' : 'Xeyr') ?></b></span>
                    <span class="flag-pill">Maaş hesabı: <b><?= ((int)$maas_cerime_apply===1 ? 'Aktiv' : 'Passiv') ?></b></span>
                </div>
            </div>
        </div>

        <div class="pagehead-actions">
            <?php if ($is_admin): ?>
                <a href="isci_maas_admin.php" class="back-btn">⬅ İşçi maaş admin səhifəsinə qayıt</a>
            <?php endif; ?>
        </div>
    </div>

    <form method="get" class="filter-inline">
        <?php if ($is_admin && $user_id !== $session_user_id): ?>
            <input type="hidden" name="user_id" value="<?= (int)$user_id ?>">
        <?php endif; ?>

        <label for="ilSel">İl:</label>
        <select id="ilSel" name="il">
            <?php
            // İl aralığı: qəbul tarixi ili daha köhnədirsə, onu da göstər
            $curY = (int)date('Y');
            $minY = $curY - 5;
            if (!empty($ise_qebul_tarixi)) {
                $hireY = (int)substr($ise_qebul_tarixi, 0, 4);
                if ($hireY > 0 && $hireY < $minY) $minY = $hireY;
            }
            $maxY = $curY + 1;
            for ($y = $maxY; $y >= $minY; $y--) {
                $selY = ($year == $y) ? 'selected' : '';
                echo "<option value=\"$y\" $selY>$y</option>";
            }
            ?>
        </select>

        <label for="aySel">Ay:</label>
        <select id="aySel" name="ay">
            <?php
            $months = [1=>'Yanvar',2=>'Fevral',3=>'Mart',4=>'Aprel',5=>'May',
            6=>'İyun',7=>'İyul',8=>'Avqust',9=>'Sentyabr',10=>'Oktyabr',11=>'Noyabr',12=>'Dekabr'];
            foreach ($months as $k=>$v) {
                $sel = ($selected_month==$k) ? 'selected' : '';
                echo "<option value=\"$k\" $sel>$v</option>";
            }
            ?>
        </select>

        <button type="submit">Yenilə</button>
    </form>
</div>

<div class="card">
    <div class="summary">
        <div class="item">
            <h3>Cəmi Qalıq</h3>
            <div class="val <?= ($qaliq_maas ?? 0) >= 0 ? 'green' : 'red' ?>">
                <?= number_format($qaliq_maas ?? 0, 2) ?> AZN
            </div>
            <?php if ($bugunki_maas !== null): ?>
                <div style="font-size:12px; margin-top:4px; color:#555;">
                    Bu gün üçün: <?= number_format($bugunki_maas, 2) ?> AZN
                </div>
            <?php endif; ?>
        </div>

        <div class="item"><h3>Bu ay hesablanan maaş</h3><div class="val green"><?= number_format($dovr_maasi,2) ?> AZN</div></div>
                <div class="item"><h3>Bu ay ödənilən</h3><div class="val red"><?= number_format($odenilen_ay,2) ?> AZN</div></div>

        <div class="item"><h3>Keçmiş ay qalıq</h3><div class="val"><?= number_format($baslangic_alacaq,2) ?> AZN</div></div>

<div class="item">
  <h3>Aylıq maaş </h3>
  <div class="val"><?= number_format($ayliq_maas_summary,2) ?> AZN</div>
  <div style="font-size:12px;margin-top:4px;color:#666;">
    Əvvəlki: <?= number_format($ayliq_maas,2) ?> AZN
  </div>
</div>
        <div class="item"><h3>Ayda iş günü (bazar çıxılmış)</h3><div class="val"><?= (int)$ish_gunu_sayi ?> gün</div></div>
        <div class="item"><h3>Günlük maaş</h3><div class="val"><?= number_format($gunluk_maas,2) ?> AZN</div></div>
        <div class="item"><h3>1 saatlıq maaş</h3><div class="val"><?= number_format($saatliq_maas,3) ?> AZN</div></div>

        <div class="item"><h3>Aylıq gecikmə saati</h3><div class="val"><?= h($ayliq_gecikme_hms) ?></div></div>
        <div class="item"><h3>Gecikmə cəriməsi</h3><div class="val red"><?= number_format($ay_gecikme_cerime_mebleg,2) ?> AZN</div></div>
        <div class="item"><h3>Əlavə saat</h3><div class="val"><?= h($ayliq_elave_hms) ?></div></div>
        <div class="item"><h3>Əlavə maaş</h3><div class="val green"><?= number_format($ay_elave_mebleg,2) ?> AZN</div></div>

    </div>
</div>

<div class="card">
    <h2>Aylıq gündəlik maaş cədvəli</h2>

    <?php if ($is_admin): ?>
        <div style="display:flex; flex-wrap:wrap; gap:10px; align-items:flex-start; margin-bottom:10px;">

            <form method="post" class="mini">
                <input type="hidden" name="gun_odenis_save" value="1">
                <input type="hidden" name="user_id" value="<?= (int)$user_id ?>">
                <label>Ödəniş tarixi:
                    <input type="date" name="odenis_tarix" value="<?= h($bugun) ?>">
                </label>
                <label>Məbləğ:
                    <input type="number" step="0.01" name="gun_odenis_mebleg">
                </label>
                <label>Qeyd:
                    <input type="text" name="gun_odenis_qeyd" placeholder="məs: nağd / kart / avans">
                </label>
                <button type="submit">Ödənişi yaz</button>
            </form>

            <form method="post" class="mini">
                <input type="hidden" name="baslangic_alacaq_save" value="1">
                <input type="hidden" name="user_id" value="<?= (int)$user_id ?>">
                <label>Başlanğıc alacaq:
                    <input type="number" step="0.01" name="baslangic_alacaq" value="<?= h(number_format($baslangic_alacaq,2,'.','')) ?>">
                </label>
                <button type="submit">Yadda saxla</button>
            </form>

            <form method="post" class="mini">
                <input type="hidden" name="icaze_save" value="1">
                <input type="hidden" name="user_id" value="<?= (int)$user_id ?>">
                <label>İcazə tarixi:
                    <input type="date" name="icaze_tarix" value="<?= h($bugun) ?>">
                </label>
                <label>İcazə saat:
                    <input type="number" step="0.25" name="icaze_saat" value="0">
                </label>
                <label>Qeyd:
                    <input type="text" name="icaze_qeyd" placeholder="məs: 2 saat icazə">
                </label>
                <button type="submit">İcazəni yaz (maaşdan çıx)</button>
            </form>


<form method="post" class="mini" onsubmit="return confirm('Diqqət: Bu tarixdən əvvəlki bütün ödənişlər və iş saatları SİLİNƏCƏK. Davam edək?');">
    <input type="hidden" name="ise_qebul_save" value="1">
    <input type="hidden" name="user_id" value="<?= (int)$user_id ?>">
    <label>İşə qəbul tarixi:
        <input type="date" name="ise_qebul_tarixi" value="<?= h($ise_qebul_tarixi ?: $bugun) ?>">
    </label>
    <button type="submit">Yadda saxla (köhnəni sil)</button>
</form>

<form method="post" class="mini">
    <input type="hidden" name="isden_cixis_save" value="1">
    <input type="hidden" name="user_id" value="<?= (int)$user_id ?>">
    <label>İşdən çıxış tarixi:
        <input type="date" name="isden_cixis_tarixi" value="<?= h($isden_cixis_tarixi ?: '') ?>">
    </label>
    <button type="submit">Yadda saxla</button>
</form>


















<form method="post" class="mini" id="maasArtimForm">
  <input type="hidden" name="maas_artim_save" value="1">
  <input type="hidden" name="user_id" value="<?= (int)$user_id ?>">

  <label>Artım tarixi:
    <input type="date" name="maas_artim_tarix" value="<?= h($bugun) ?>">
  </label>

  <label>Köhnə maaş:
    <input type="number" step="0.01" name="maas_old" id="maas_old"
           value="<?= h(number_format((float)$ayliq_maas_summary,2,'.','')) ?>">
  </label>

  <label>Artım:
    <input type="number" step="0.01" name="maas_artim" id="maas_artim" value="0">
  </label>

  <label>Yeni maaş:
    <input type="number" step="0.01" name="maas_new" id="maas_new" value="">
  </label>

  <label>Qeyd:
    <input type="text" name="maas_qeyd" placeholder="məs: 200 AZN artım">
  </label>

  <button type="submit">Maaşı artır</button>
</form>

<script>
(function(){
  const oldEl = document.getElementById('maas_old');
  const incEl = document.getElementById('maas_artim');
  const newEl = document.getElementById('maas_new');

  function toNum(v){
    v = (''+v).trim().replace(',', '.');
    const n = parseFloat(v);
    return isNaN(n) ? 0 : n;
  }
  function recalc(){
    if(!oldEl || !incEl || !newEl) return;
    const oldV = toNum(oldEl.value);
    const incV = toNum(incEl.value);
    const calc = (oldV + incV);
    // new boşdursa və ya user toxunmayıbsa auto doldur
    if (newEl.value.trim() === '' || newEl.dataset.autofill === '1') {
      newEl.value = calc.toFixed(2);
      newEl.dataset.autofill = '1';
    }
  }

  if(newEl){
    newEl.addEventListener('input', ()=>{ newEl.dataset.autofill = '0'; });
  }
  if(oldEl) oldEl.addEventListener('input', ()=>{ if(newEl) newEl.dataset.autofill='1'; recalc(); });
  if(incEl) incEl.addEventListener('input', ()=>{ if(newEl) newEl.dataset.autofill='1'; recalc(); });

  recalc();
})();

</script>

<script>
function editGirisCixis(tarix, curGiris, curCixis){
    let g = prompt("Giriş saatı (HH:MM). Boş saxla silmək üçün.", (curGiris ?? ""));
    if (g === null) return;
    g = (""+g).trim();

    let c = prompt("Çıxış saatı (HH:MM). Boş saxla silmək üçün.", (curCixis ?? ""));
    if (c === null) return;
    c = (""+c).trim();

    // sadə HH:MM yoxlama
    const ok = (t) => (t === "" || /^([01]\d|2[0-3]):[0-5]\d$/.test(t));
    if (!ok(g) || !ok(c)) {
        alert("Format səhvdir. Düzgün format: HH:MM (məs: 09:30)");
        return;
    }

    let q = prompt("Qeyd (istəyə görə)", "");
    if (q === null) q = "";
    q = (""+q).trim();

    document.getElementById("gc_edit_tarix").value = tarix;
    document.getElementById("gc_edit_giris").value = g;
    document.getElementById("gc_edit_cixis").value = c;
    document.getElementById("gc_edit_qeyd").value  = q;

    document.getElementById("gcEditForm").submit();
}

// ✅ Double click listener (Giriş/Çıxış xanaları)
document.addEventListener("dblclick", function(e){
    const td = e.target.closest("td.gc-cell");
    if (!td) return;

    if ((td.getAttribute("data-editable") || "0") !== "1") return;

    const tarix = td.getAttribute("data-tarix") || "";
    const g = td.getAttribute("data-giris") || "";
    const c = td.getAttribute("data-cixis") || "";
    if (!tarix) return;

    editGirisCixis(tarix, g, c);
});
























</script>


















        </div>
    <?php endif; ?>


<?php if ($is_admin): ?>
    <!-- ✅ Gizli edit form-lar (yalnız ikon üçün) -->
    <form id="icazeEditForm" method="post" style="display:none;">
        <input type="hidden" name="icaze_edit" value="1">
        <input type="hidden" name="user_id" value="<?= (int)$user_id ?>">
        <input type="hidden" name="icaze_tarix" id="icaze_edit_tarix" value="">
        <input type="hidden" name="icaze_saat"  id="icaze_edit_saat"  value="">
        <input type="hidden" name="icaze_qeyd"  id="icaze_edit_qeyd"  value="">
    </form>

    <form id="odenisEditForm" method="post" style="display:none;">
  <input type="hidden" name="gun_odenis_set" value="1">
  <input type="hidden" name="user_id" value="<?= (int)$user_id ?>">
  <input type="hidden" name="gun_tarix" id="pay_edit_tarix" value="">
  <input type="hidden" name="gun_odenis_mebleg" id="pay_edit_mebleg" value="">
  <input type="hidden" name="gun_odenis_qeyd" id="pay_edit_qeyd" value="">
  <input type="hidden" name="pay_delete_all" id="pay_delete_all" value="0"><!-- ✅ -->
</form>


<form id="gcEditForm" method="post" style="display:none;">
  <input type="hidden" name="giris_cixis_edit" value="1">
  <input type="hidden" name="user_id" value="<?= (int)$user_id ?>">
  <input type="hidden" name="tarix" id="gc_edit_tarix" value="">
  <input type="hidden" name="giris" id="gc_edit_giris" value="">
  <input type="hidden" name="cixis" id="gc_edit_cixis" value="">
  <input type="hidden" name="qeyd"  id="gc_edit_qeyd"  value="">
</form>










    <script>
function editIcaze(tarix, curSaat, curQeyd){
    let s = prompt("İcazə saatını dəyiş (məs: 1.25)", (curSaat ?? "0"));
    if (s === null) return;
    s = (""+s).trim().replace(",", ".");
    if (s === "") s = "0";

    let q = prompt("İcazə qeydi (istəyə görə)", (curQeyd ?? ""));
    if (q === null) q = (curQeyd ?? "");

    document.getElementById("icaze_edit_tarix").value = tarix;
    document.getElementById("icaze_edit_saat").value  = s;
    document.getElementById("icaze_edit_qeyd").value  = q;
    document.getElementById("icazeEditForm").submit();
}

function editOdenis(tarix, curMebleg, curQeyd){
    let m = prompt("Ödəniş məbləğini dəyiş (0 yazıb silə bilərsən)", (curMebleg ?? "0"));
    if (m === null) return;
    m = (""+m).trim().replace(",", ".");
    if (m === "") m = "0";

    let q = prompt("Ödəniş qeydi (istəyə görə)", (curQeyd ?? ""));
    if (q === null) q = (curQeyd ?? "");
    q = (""+q).trim();

    const tEl = document.getElementById("pay_edit_tarix");
    const mEl = document.getElementById("pay_edit_mebleg");
    const qEl = document.getElementById("pay_edit_qeyd");
    const fEl = document.getElementById("odenisEditForm");

    if (!tEl || !mEl || !qEl || !fEl){
        alert("Edit formu tapılmadı. Səhifəni Ctrl+F5 et.");
        return;
    }

    tEl.value = tarix;
    mEl.value = m;
    qEl.value = q;
    
    
    // ✅ əlavə et
let delAll = 0;
if (parseFloat(m) === 0) {
  delAll = confirm("0 yazdın. Bu günün BÜTÜN ödənişlərini silim? (kart/bot daxil)") ? 1 : 0;
}
document.getElementById("pay_delete_all").value = String(delAll);
    fEl.submit();
    
    
    
}
</script>
<?php endif; ?>


<div class="table-wrap">
<table class="big-table">
        <thead>
            <tr>
                <th class="th-date">Tarix</th>
                <th>Gün</th>
                <th>Status</th>
                <th>Günlük (base)</th>
                <th>Giriş</th>
                <th>Çıxış</th>
                <th>Gecikmə</th>
                <th>Cərimə (-)</th>
                <th>Gəlməmə (-0.5)</th>
                <th>Artıq</th>
                <th>Artıq (+)</th>
                <th>İcazə (s)</th>
                <th>İcazə çıxım (-)</th>
                <th>Günün yekunu</th>
                <th>Bu gün alınan</th>
                <th>Bu günə qədər alacaq</th>
                <th>Qeyd</th>
                
                <th>Konum</th>

                
                
            </tr>
        </thead>
        <tbody>
        <?php foreach ($daily_rows as $r): ?>
    <tr id="d-<?= h($r['tarix']) ?>">
        <td class="td-date"><?= h($r['tarix']) ?></td>

                <td><?= h($r['gun']) ?></td>
                <td><?= h($r['status']) ?></td>

                <td class="num"><?= ($r['net']===null ? '' : ($r['base']>0 ? number_format($r['base'],2) : '0.00')) ?></td>
<td class="num gc-cell"
    data-editable="<?= ($is_admin && !$r['is_future'] && !$r['is_before'] && !($r['is_after_exit'] ?? false)) ? 1 : 0 ?>"
    data-tarix="<?= h($r['tarix']) ?>"
    data-giris="<?= h($r['giris_saat']) ?>"
    data-cixis="<?= h($r['cixis_saat']) ?>"
>
  <span class="cell-edit">
    <span><?= h($r['giris_saat']) ?></span>

    <?php if ($is_admin && !$r['is_future'] && !$r['is_before'] && !($r['is_after_exit'] ?? false)): ?>
      <button type="button" class="edit-btn"
        onclick="editGirisCixis('<?= h($r['tarix']) ?>','<?= h($r['giris_saat']) ?>','<?= h($r['cixis_saat']) ?>')"
        title="Düzəlt">✎</button>
    <?php endif; ?>
  </span>
</td>

<td class="num gc-cell"
    data-editable="<?= ($is_admin && !$r['is_future'] && !$r['is_before'] && !($r['is_after_exit'] ?? false)) ? 1 : 0 ?>"
    data-tarix="<?= h($r['tarix']) ?>"
    data-giris="<?= h($r['giris_saat']) ?>"
    data-cixis="<?= h($r['cixis_saat']) ?>"
>
  <span class="cell-edit">
    <span><?= h($r['cixis_saat']) ?></span>

    <?php if ($is_admin && !$r['is_future'] && !$r['is_before'] && !($r['is_after_exit'] ?? false)): ?>
      <button type="button" class="edit-btn"
        onclick="editGirisCixis('<?= h($r['tarix']) ?>','<?= h($r['giris_saat']) ?>','<?= h($r['cixis_saat']) ?>')"
        title="Düzəlt">✎</button>
    <?php endif; ?>
  </span>
</td>

                <td class="num"><?= ($r['gecikme_sec']>0 ? duration_hms($r['gecikme_sec']) : '') ?></td>
                <td class="num"><?= ($r['cerime']>0 ? '-'.number_format($r['cerime'],3) : '') ?></td>
                <td class="num"><?= ($r['gelmeme_cerime']>0 ? '-'.number_format($r['gelmeme_cerime'],3) : '') ?></td>

                <td class="num"><?= ($r['artiq_sec']>0 ? duration_hms($r['artiq_sec']) : '') ?></td>
                <td class="num"><?= ($r['artiq_qazanc']>0 ? '+'.number_format($r['artiq_qazanc'],2) : '') ?></td>

                <td class="num"><span class="cell-edit"><span><?= ($r['icaze_saat']>0 ? number_format($r['icaze_saat'],2) : '') ?></span><?php if ($is_admin && !$r['is_future'] && !$r['is_before']): ?><button type="button" class="edit-btn" title="İcazəni dəyiş" onclick='editIcaze(<?= json_encode($r['tarix']) ?>, <?= json_encode(number_format((float)$r['icaze_saat'],2,'.','')) ?>, <?= json_encode($r['icaze_qeyd'] ?? '') ?>)'>✎</button><?php endif; ?></span></td>
                <td class="num"><?= ($r['icaze_cixim']>0 ? '-'.number_format($r['icaze_cixim'],2) : '') ?></td>

                <td class="num"><?= ($r['net']===null ? '' : number_format($r['net'],2)) ?></td>

                <td class="num"><span class="cell-edit"><span><?= ($r['gun_odenis']===null || $r['gun_odenis']==0 ? '' : number_format($r['gun_odenis'],2)) ?></span><?php if ($is_admin && !$r['is_future'] && !$r['is_before']): ?><button type="button" class="edit-btn" title="Ödənişi dəyiş" onclick='editOdenis(
  <?= json_encode($r['tarix']) ?>,
  <?= json_encode(number_format((float)$r['odenis_single'],2,'.','')) ?>,
  <?= json_encode($r['gun_odenis_qeyd'] ?? '') ?>
)'
>✎</button><?php endif; ?></span></td>
                <td class="num"><?= ($r['cum_maas']===null ? '' : number_format($r['cum_maas'],2)) ?></td>

                <td><?= h(trim(($r['qeydler']??'') . ($r['icaze_qeyd'] ? ' | İcazə: '.$r['icaze_qeyd'] : ''))) ?></td>
                
                <?php
  $loc = $loc_day_map[$r['tarix']] ?? null;

  $mapUrl = '';
  $locText = '';
  $tip = '';

  if ($loc) {
    $lat = (float)$loc['lat'];
    $lon = (float)$loc['lon'];
    $acc = (int)($loc['accuracy_m'] ?? 0);

    $mapUrl  = "https://www.google.com/maps/search/?api=1&query=" . rawurlencode($lat . "," . $lon);
    $locText = number_format($lat, 6, '.', '') . ', ' . number_format($lon, 6, '.', '');
    $tip     = '±' . ($acc ? $acc : '—') . 'm | ' . ($loc['updated_at'] ?? '');
  }
?>
<td style="white-space:nowrap;">
  <?php if ($loc): ?>
    <a href="<?= h($mapUrl) ?>" target="_blank" title="<?= h($tip) ?>" style="color:#0b63c6;text-decoration:none;">
      <?= h($locText) ?>
    </a>
  <?php else: ?>
    —
  <?php endif; ?>
</td>

                
                
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
</div>

<div class="card">
    <h2>İşlərimin siyahısı (usta_pulu ilə)</h2>
    <div class="table-wrap">
<table>
        <thead>
            <tr>
                <th>Tarix</th>
                <th>Sifariş №</th>
                <th>Sifariş adı</th>
                <th>Proses</th>
                <th>Usta pulu</th>
            </tr>
        </thead>
        <tbody>
        <?php if ($detallar && $detallar->num_rows > 0): ?>
            <?php while ($d = $detallar->fetch_assoc()): ?>
                <tr>
                    <td><?= h($d['tamamlama_tarixi']) ?></td>
                    <td><?= h($d['sifaris_no']) ?></td>
                    <td><?= h($d['sifaris_adi']) ?></td>
                    <td><?= h($d['proses_adi'] ?? ('Det.#'.$d['id'])) ?></td>
                    <td class="num"><?= number_format((float)$d['usta_pulu'], 2) ?></td>
                </tr>
            <?php endwhile; ?>
        <?php else: ?>
            <tr><td colspan="5">Seçilən dövrdə iş tapılmadı.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
</div>
</div>

<div class="card">
    <h2>Ödənişlər</h2>
    <div class="table-wrap">
<table>
        <thead>
            <tr>
                <th>Tarix</th>
                <th>Məbləğ</th>
                <th>Qeyd</th>
            </tr>
        </thead>
        <tbody>
        <?php if ($odenisler && $odenisler->num_rows > 0): ?>
            <?php while ($o = $odenisler->fetch_assoc()): ?>
                <tr>
                    <?php
                        $dt_raw = $o['created_at'] ?? $o['tarix'];
                        $ts = strtotime((string)$dt_raw);
                        $dt_show = $ts ? date('Y-m-d H:i', $ts) : (string)$dt_raw;
                    ?>
                    <td><?= h($dt_show) ?></td>
                    <td class="num"><?= number_format((float)$o['mebleg'], 2) ?></td>
                    <td><?= h($o['qeyd']) ?></td>
                </tr>
            <?php endwhile; ?>
        <?php else: ?>
            <tr><td colspan="3">Bu dövrdə ödəniş yoxdur.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
</div>
</div>

</body>













</html>
