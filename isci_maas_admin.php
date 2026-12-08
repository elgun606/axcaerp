<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once __DIR__ . '/session_init.php';
require 'db.php';
require_once __DIR__ . '/inc/maas_lib.php';
date_default_timezone_set('Asia/Baku');

if (!isset($_SESSION['rol']) || $_SESSION['rol'] !== 'admin') {
  die("Bu səhifəyə yalnız admin daxil ola bilər.");
}

/* =========================
   Helpers
========================= */
function h($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function to_float($v): float {
  $v = trim((string)$v);
  $v = str_replace(',', '.', $v);
  return (float)$v;
}
function table_exists(mysqli $conn, string $t): bool {
  $t = $conn->real_escape_string($t);
  $q = $conn->query("SHOW TABLES LIKE '$t'");
  return $q && $q->num_rows > 0;
}
function col_exists(mysqli $conn, string $t, string $c): bool {
  $t = $conn->real_escape_string($t);
  $c = $conn->real_escape_string($c);
  $q = $conn->query("SHOW COLUMNS FROM `$t` LIKE '$c'");
  return $q && $q->num_rows > 0;
}
function index_exists(mysqli $conn, string $t, string $idx): bool {
  $t = $conn->real_escape_string($t);
  $idx = $conn->real_escape_string($idx);
  $q = $conn->query("SHOW INDEX FROM `$t` WHERE Key_name = '$idx'");
  return $q && $q->num_rows > 0;
}
function base_url_dir(): string {
  $https  = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
  $scheme = $https ? 'https' : 'http';
  $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
  $dir    = rtrim(str_replace('\\','/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
  return $scheme.'://'.$host.($dir ? $dir : '');
}
function random_token(int $len = 32): string {
  $bytes = random_bytes((int)ceil($len/2));
  return substr(bin2hex($bytes), 0, $len);
}

function business_days_in_month_excluding_sunday(int $year, int $month): int {
  $start = new DateTime(sprintf("%04d-%02d-01", $year, $month));
  $end   = clone $start;
  $end->modify('last day of this month');
  $count = 0;
  while ($start <= $end) {
    if ($start->format('w') != 0) $count++; // 0=bazar
    $start->modify('+1 day');
  }
  return $count;
}

function valid_date_ymd(string $s): bool {
  return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $s);
}

function business_days_in_month_excluding_sunday_and_holidays(int $year, int $month, array $holiday_set): int {
  $start = new DateTime(sprintf("%04d-%02d-01", $year, $month));
  $end   = clone $start;
  $end->modify('last day of this month');
  $count = 0;
  while ($start <= $end) {
    $d = $start->format('Y-m-d');
    if ($start->format('w') != 0 && !isset($holiday_set[$d])) $count++; // bazar + bayram çıx
    $start->modify('+1 day');
  }
  return $count;
}

/* ✅ Yeni: bu tarix iş günüdürmü? (bayram + bazar override nəzərə alınır) */
function is_business_day(DateTime $dt, array $holiday_set, array $sunday_override): bool {
  $d = $dt->format('Y-m-d');
  $w = (int)$dt->format('w'); // 0=bazar

  // Bayramdırsa → iş günü deyil
  if (isset($holiday_set[$d])) return false;

  // Bazar günüdürsə → override varsa ona görə, yoxdursa default: iş günü deyil
  if ($w === 0) {
    if (isset($sunday_override[$d])) {
      return ((int)$sunday_override[$d] === 1);
    }
    return false;
  }

  // Digər günlər
  return true;
}

/* =========================
   Auto DB “migration”
========================= */

// ✅ Bayram / iş olmayan günlər cədvəli
if (!table_exists($conn, 'isci_bayram_gunleri')) {
  $sql = "CREATE TABLE IF NOT EXISTS isci_bayram_gunleri (
    id INT AUTO_INCREMENT PRIMARY KEY,
    tarix DATE NOT NULL,
    qeyd VARCHAR(255) DEFAULT '',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_tarix (tarix)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
  $conn->query($sql);
}

/* ✅ Yeni: Bazar günü iş günü override cədvəli */
if (!table_exists($conn, 'isci_is_gunu_override')) {
  $sql = "CREATE TABLE IF NOT EXISTS isci_is_gunu_override (
    id INT AUTO_INCREMENT PRIMARY KEY,
    tarix DATE NOT NULL,
    is_is_gunu TINYINT(1) NOT NULL DEFAULT 0,
    qeyd VARCHAR(255) DEFAULT '',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_tarix (tarix)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
  $conn->query($sql);
}

if (table_exists($conn,'users')) {
  if (!col_exists($conn,'users','public_token')) {
    @ $conn->query("ALTER TABLE users ADD COLUMN public_token VARCHAR(64) NULL");
  }
  if (col_exists($conn,'users','public_token') && !index_exists($conn,'users','idx_public_token')) {
    @ $conn->query("ALTER TABLE users ADD UNIQUE KEY idx_public_token (public_token)");
  }
}

if (table_exists($conn,'isci_maas')) {
  $adds = [];
  if (!col_exists($conn,'isci_maas','ayliq_maas'))          $adds[]="ADD COLUMN ayliq_maas DOUBLE NOT NULL DEFAULT 0";
  if (!col_exists($conn,'isci_maas','vezife'))              $adds[]="ADD COLUMN vezife VARCHAR(255) NULL";
  if (!col_exists($conn,'isci_maas','gunluk_saat'))         $adds[]="ADD COLUMN gunluk_saat DOUBLE NOT NULL DEFAULT 8.5";
  if (!col_exists($conn,'isci_maas','ise_qebul_tarixi'))    $adds[]="ADD COLUMN ise_qebul_tarixi DATE NULL";
  if (!col_exists($conn,'isci_maas','is_baslama'))          $adds[]="ADD COLUMN is_baslama TIME NULL";
  if (!col_exists($conn,'isci_maas','is_bitme'))            $adds[]="ADD COLUMN is_bitme TIME NULL";

  if (!col_exists($conn,'isci_maas','gecikme_limit_saat'))  $adds[]="ADD COLUMN gecikme_limit_saat DOUBLE NOT NULL DEFAULT 1";
  if (!col_exists($conn,'isci_maas','gecikme_emsal'))       $adds[]="ADD COLUMN gecikme_emsal DOUBLE NOT NULL DEFAULT 1";
  if (!col_exists($conn,'isci_maas','elave_limit_saat'))    $adds[]="ADD COLUMN elave_limit_saat DOUBLE NOT NULL DEFAULT 1";
  if (!col_exists($conn,'isci_maas','elave_emsal'))         $adds[]="ADD COLUMN elave_emsal DOUBLE NOT NULL DEFAULT 1";

  if (!col_exists($conn,'isci_maas','zkteco_required'))     $adds[]="ADD COLUMN zkteco_required TINYINT(1) NOT NULL DEFAULT 1";
  if (!col_exists($conn,'isci_maas','gecikme_apply'))       $adds[]="ADD COLUMN gecikme_apply TINYINT(1) NOT NULL DEFAULT 1";

  // ✅ Yeni: Maaş + cərimə hesablanma aktiv/passiv
  if (!col_exists($conn,'isci_maas','maas_cerime_apply'))   $adds[]="ADD COLUMN maas_cerime_apply TINYINT(1) NOT NULL DEFAULT 1";

  if ($adds) @ $conn->query("ALTER TABLE isci_maas ".implode(", ", $adds));
  if (!col_exists($conn,'isci_maas','isden_cixis_tarixi')) $adds[]="ADD COLUMN isden_cixis_tarixi DATE NULL";

}

/* =========================
   Token helper
========================= */
function ensure_public_token(mysqli $conn, int $user_id): ?string {
  if (!col_exists($conn,'users','public_token')) return null;

  $q = $conn->prepare("SELECT public_token FROM users WHERE id = ? LIMIT 1");
  if(!$q) return null;
  $q->bind_param("i", $user_id);
  $q->execute();
  $r = $q->get_result();
  $row = $r ? $r->fetch_assoc() : null;
  $q->close();

  $cur = trim((string)($row['public_token'] ?? ''));
  if ($cur !== '') return $cur;

  for ($i=0; $i<10; $i++){
    $tok = random_token(32);

    $chk = $conn->prepare("SELECT id FROM users WHERE public_token = ? LIMIT 1");
    if(!$chk) break;
    $chk->bind_param("s", $tok);
    $chk->execute();
    $res = $chk->get_result();
    $exists = ($res && $res->num_rows > 0);
    $chk->close();
    if ($exists) continue;

    $up = $conn->prepare("UPDATE users SET public_token = ? WHERE id = ? LIMIT 1");
    if(!$up) return null;
    $up->bind_param("si", $tok, $user_id);
    if($up->execute()){
      $up->close();
      return $tok;
    }
    $up->close();
  }
  return null;
}

/* =========================
   Ay/İl (default: indiki)
========================= */
$il = (int)($_GET['il'] ?? (int)date('Y'));
$ay = (int)($_GET['ay'] ?? (int)date('n'));
if ($ay < 1 || $ay > 12) $ay = (int)date('n');

$month_start = sprintf("%04d-%02d-01", $il, $ay);
$month_end   = date('Y-m-t', strtotime($month_start));

/* ===== Bayram + Bazar override (BU SƏHİFƏDƏ) ===== */
$bayram_set = [];
if (table_exists($conn, 'isci_bayram_gunleri')) {
  $brQ = $conn->query("
    SELECT tarix
    FROM isci_bayram_gunleri
    WHERE tarix BETWEEN '$month_start' AND '$month_end'
  ");
  if ($brQ) while($br = $brQ->fetch_assoc()){
    $bayram_set[$br['tarix']] = true;
  }
}

$sunday_override_set = [];
if (table_exists($conn, 'isci_is_gunu_override')) {
  $ovQ = $conn->query("
    SELECT tarix, is_is_gunu
    FROM isci_is_gunu_override
    WHERE tarix BETWEEN '$month_start' AND '$month_end'
  ");
  if ($ovQ) while($ov = $ovQ->fetch_assoc()){
    $sunday_override_set[$ov['tarix']] = (int)$ov['is_is_gunu']; // 1/0
  }
}

// ✅ Bayram günləri (bu ay) — list + set
$bayram_list = [];
$bayram_set  = [];
$brQ = $conn->query("
  SELECT tarix, qeyd
  FROM isci_bayram_gunleri
  WHERE tarix BETWEEN '$month_start' AND '$month_end'
  ORDER BY tarix
");
if ($brQ) {
  while ($br = $brQ->fetch_assoc()) {
    $t = $br['tarix'];
    $bayram_set[$t] = true;
    $bayram_list[] = ['tarix' => $t, 'qeyd' => ($br['qeyd'] ?? '')];
  }
}

/* ✅ Yeni: Bazar günü override-ları (bu ay) — list + set */
$sunday_override_set  = [];
$sunday_override_list = [];
$ovQ = $conn->query("
  SELECT tarix, is_is_gunu, qeyd
  FROM isci_is_gunu_override
  WHERE tarix BETWEEN '$month_start' AND '$month_end'
  ORDER BY tarix
");
if ($ovQ) {
  while ($ov = $ovQ->fetch_assoc()) {
    $t = $ov['tarix'];
    $v = (int)($ov['is_is_gunu'] ?? 0);
    $sunday_override_set[$t] = $v;
    $sunday_override_list[] = ['tarix' => $t, 'is_is_gunu' => $v, 'qeyd' => ($ov['qeyd'] ?? '')];
  }
}

/* ✅ Yeni hesablama: bayram + bazar override nəzərə alınır */
$start = new DateTime($month_start);
$end   = new DateTime($month_end);
$ish_gunu_sayi = 0;
while ($start <= $end) {
  if (is_business_day($start, $bayram_set, $sunday_override_set)) $ish_gunu_sayi++;
  $start->modify('+1 day');
}

$base = base_url_dir();

/* =========================
   POST Actions
========================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $action = trim($_POST['action'] ?? '');

  // ✅ Add / Delete bayram günü
  if ($action === 'add_bayram') {
    $tarix = trim($_POST['tarix'] ?? '');
    $qeyd  = trim($_POST['qeyd'] ?? '');

    if (!valid_date_ymd($tarix)) {
      $_SESSION['flash_err'] = "Tarix yanlışdır.";
      header("Location: isci_maas_admin.php?il=$il&ay=$ay");
      exit;
    }

    $st = $conn->prepare("INSERT INTO isci_bayram_gunleri (tarix, qeyd) VALUES (?, ?) ON DUPLICATE KEY UPDATE qeyd=VALUES(qeyd)");
    if(!$st) {
      $_SESSION['flash_err'] = "SQL xətası (bayram əlavə): ".$conn->error;
      header("Location: isci_maas_admin.php?il=$il&ay=$ay");
      exit;
    }
    $st->bind_param("ss", $tarix, $qeyd);
    $ok = $st->execute();
    $st->close();

    if ($ok) $_SESSION['flash_ok'] = "Bayram günü əlavə olundu: ".$tarix;
    else $_SESSION['flash_err'] = "Bayram əlavə edilə bilmədi.";

    header("Location: isci_maas_admin.php?il=$il&ay=$ay");
    exit;
  }

  if ($action === 'delete_bayram') {
    $tarix = trim($_POST['tarix'] ?? '');

    if (!valid_date_ymd($tarix)) {
      $_SESSION['flash_err'] = "Tarix yanlışdır.";
      header("Location: isci_maas_admin.php?il=$il&ay=$ay");
      exit;
    }

    $st = $conn->prepare("DELETE FROM isci_bayram_gunleri WHERE tarix = ? LIMIT 1");
    if(!$st) {
      $_SESSION['flash_err'] = "SQL xətası (bayram sil): ".$conn->error;
      header("Location: isci_maas_admin.php?il=$il&ay=$ay");
      exit;
    }
    $st->bind_param("s", $tarix);
    $ok = $st->execute();
    $st->close();

    if ($ok) $_SESSION['flash_ok'] = "Bayram günü silindi: ".$tarix;
    else $_SESSION['flash_err'] = "Bayram silinmədi.";

    header("Location: isci_maas_admin.php?il=$il&ay=$ay");
    exit;
  }

  /* ✅ Yeni: Bazar günü iş günü kimi təyin et */
  if ($action === 'set_sunday_workday') {
    $tarix = trim($_POST['tarix'] ?? '');
    $qeyd  = trim($_POST['qeyd'] ?? '');
    $is_is_gunu = (int)($_POST['is_is_gunu'] ?? 1);

    if (!valid_date_ymd($tarix)) {
      $_SESSION['flash_err'] = "Tarix yanlışdır.";
      header("Location: isci_maas_admin.php?il=$il&ay=$ay");
      exit;
    }

    try{
      $dt = new DateTime($tarix);
      if ((int)$dt->format('w') !== 0) {
        $_SESSION['flash_err'] = "Bu funksiya yalnız BAZAR (Sunday) günləri üçündür: ".$tarix;
        header("Location: isci_maas_admin.php?il=$il&ay=$ay");
        exit;
      }
    } catch(Exception $e){
      $_SESSION['flash_err'] = "Tarix oxunmadı.";
      header("Location: isci_maas_admin.php?il=$il&ay=$ay");
      exit;
    }

    $st = $conn->prepare("
      INSERT INTO isci_is_gunu_override (tarix, is_is_gunu, qeyd)
      VALUES (?, ?, ?)
      ON DUPLICATE KEY UPDATE
        is_is_gunu = VALUES(is_is_gunu),
        qeyd = VALUES(qeyd)
    ");
    if(!$st) {
      $_SESSION['flash_err'] = "SQL xətası (bazar iş günü): ".$conn->error;
      header("Location: isci_maas_admin.php?il=$il&ay=$ay");
      exit;
    }
    $st->bind_param("sis", $tarix, $is_is_gunu, $qeyd);
    $ok = $st->execute();
    $st->close();

    if ($ok) {
      $_SESSION['flash_ok'] = "Bazar günü yeniləndi: $tarix → ".($is_is_gunu ? "İŞ GÜNÜ" : "İŞ GÜNÜ DEYİL");
    } else {
      $_SESSION['flash_err'] = "Bazar günü yenilənmədi.";
    }

    header("Location: isci_maas_admin.php?il=$il&ay=$ay");
    exit;
  }

  /* ✅ Yeni: Bazar override sil */
  if ($action === 'delete_sunday_override') {
    $tarix = trim($_POST['tarix'] ?? '');

    if (!valid_date_ymd($tarix)) {
      $_SESSION['flash_err'] = "Tarix yanlışdır.";
      header("Location: isci_maas_admin.php?il=$il&ay=$ay");
      exit;
    }

    $st = $conn->prepare("DELETE FROM isci_is_gunu_override WHERE tarix = ? LIMIT 1");
    if(!$st) {
      $_SESSION['flash_err'] = "SQL xətası (bazar sil): ".$conn->error;
      header("Location: isci_maas_admin.php?il=$il&ay=$ay");
      exit;
    }
    $st->bind_param("s", $tarix);
    $ok = $st->execute();
    $st->close();

    if ($ok) $_SESSION['flash_ok'] = "Bazar override silindi: ".$tarix;
    else $_SESSION['flash_err'] = "Bazar override silinmədi.";

    header("Location: isci_maas_admin.php?il=$il&ay=$ay");
    exit;
  }

  // ✅ Add user
  if ($action === 'add_user') {
    $login = trim($_POST['login'] ?? '');
    $rol   = trim($_POST['rol'] ?? '');
    $vezife = trim($_POST['vezife'] ?? '');

    $ayliq_maas  = to_float($_POST['ayliq_maas'] ?? 0);
    $gunluk_saat = to_float($_POST['gunluk_saat'] ?? 8.5);

    $ise_qebul = trim($_POST['ise_qebul_tarixi'] ?? '');
    $is_baslama = trim($_POST['is_baslama'] ?? '09:00');
    $is_bitme   = trim($_POST['is_bitme'] ?? '18:00');

    $gecikme_limit_saat = to_float($_POST['gecikme_limit_saat'] ?? 1);
    $gecikme_emsal      = to_float($_POST['gecikme_emsal'] ?? 1);
    $elave_limit_saat   = to_float($_POST['elave_limit_saat'] ?? 1);
    $elave_emsal        = to_float($_POST['elave_emsal'] ?? 1);

    $zkteco_required    = (int)($_POST['zkteco_required'] ?? 1);
    $gecikme_apply      = (int)($_POST['gecikme_apply'] ?? 1);
    $maas_cerime_apply  = (int)($_POST['maas_cerime_apply'] ?? 1);

    if ($login === '' || $rol === '') {
      $_SESSION['flash_err'] = "Login və rol boş ola bilməz.";
      header("Location: isci_maas_admin.php?il=$il&ay=$ay");
      exit;
    }
    if ($gunluk_saat <= 0) $gunluk_saat = 8.5;
    if ($ise_qebul === '') $ise_qebul = null;

    $is_baslama_full = $is_baslama . ":00";
    $is_bitme_full   = $is_bitme   . ":00";

    try{
      $conn->begin_transaction();

      $pass = password_hash('1234', PASSWORD_DEFAULT); // ilk giriş şifrəsi, işçi dəyişməlidir
      $u = $conn->prepare("INSERT INTO users (login, sifre, rol) VALUES (?,?,?)");
      if(!$u) throw new Exception("users insert prepare: ".$conn->error);
      $u->bind_param("sss", $login, $pass, $rol);
      if(!$u->execute()) throw new Exception("users insert exec: ".$u->error);
      $new_id = (int)$conn->insert_id;
      $u->close();

      ensure_public_token($conn, $new_id);

      // isci_maas upsert
      if (table_exists($conn,'isci_maas')) {
        $st = $conn->prepare("
          INSERT INTO isci_maas (
            user_id, ayliq_maas, vezife, gunluk_saat, ise_qebul_tarixi, is_baslama, is_bitme,
            gecikme_limit_saat, gecikme_emsal, elave_limit_saat, elave_emsal,
            zkteco_required, gecikme_apply, maas_cerime_apply
          ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)
          ON DUPLICATE KEY UPDATE
            ayliq_maas=VALUES(ayliq_maas),
            vezife=VALUES(vezife),
            gunluk_saat=VALUES(gunluk_saat),
            ise_qebul_tarixi=VALUES(ise_qebul_tarixi),
            is_baslama=VALUES(is_baslama),
            is_bitme=VALUES(is_bitme),
            gecikme_limit_saat=VALUES(gecikme_limit_saat),
            gecikme_emsal=VALUES(gecikme_emsal),
            elave_limit_saat=VALUES(elave_limit_saat),
            elave_emsal=VALUES(elave_emsal),
            zkteco_required=VALUES(zkteco_required),
            gecikme_apply=VALUES(gecikme_apply),
            maas_cerime_apply=VALUES(maas_cerime_apply)
        ");
        if(!$st) throw new Exception("isci_maas upsert prepare: ".$conn->error);

        $st->bind_param(
          "idsdsssddddiii",
          $new_id, $ayliq_maas, $vezife, $gunluk_saat, $ise_qebul, $is_baslama_full, $is_bitme_full,
          $gecikme_limit_saat, $gecikme_emsal, $elave_limit_saat, $elave_emsal,
          $zkteco_required, $gecikme_apply, $maas_cerime_apply
        );

        if(!$st->execute()) throw new Exception("isci_maas upsert exec: ".$st->error);
        $st->close();
      }

      $conn->commit();
      $_SESSION['flash_ok'] = "Yeni işçi yaradıldı: $login (şifrə: 1234)";
    } catch(Exception $e){
      $conn->rollback();
      $_SESSION['flash_err'] = "Xəta: ".$e->getMessage();
    }

    header("Location: isci_maas_admin.php?il=$il&ay=$ay");
    exit;
  }

  // ✅ Save user
  if ($action === 'save_user') {
    $user_id = (int)($_POST['user_id'] ?? 0);
    if ($user_id <= 0) {
      $_SESSION['flash_err'] = "Yanlış user_id.";
      header("Location: isci_maas_admin.php?il=$il&ay=$ay");
      exit;
    }

    $login = trim($_POST['login'] ?? '');
    $rol   = trim($_POST['rol'] ?? '');
    $vezife = trim($_POST['vezife'] ?? '');

    $ayliq_maas  = to_float($_POST['ayliq_maas'] ?? 0);
    $gunluk_saat = to_float($_POST['gunluk_saat'] ?? 8.5);
    $ise_qebul   = trim($_POST['ise_qebul_tarixi'] ?? '');

    $is_baslama  = trim($_POST['is_baslama'] ?? '09:00');
    $is_bitme    = trim($_POST['is_bitme']   ?? '18:00');

    $gecikme_limit_saat = to_float($_POST['gecikme_limit_saat'] ?? 1);
    $gecikme_emsal      = to_float($_POST['gecikme_emsal'] ?? 1);
    $elave_limit_saat   = to_float($_POST['elave_limit_saat'] ?? 1);
    $elave_emsal        = to_float($_POST['elave_emsal'] ?? 1);

    $zkteco_required    = (int)($_POST['zkteco_required'] ?? 1);
    $gecikme_apply      = (int)($_POST['gecikme_apply'] ?? 1);
    $maas_cerime_apply  = (int)($_POST['maas_cerime_apply'] ?? 1);

    if ($login === '' || $rol === '') {
      $_SESSION['flash_err'] = "Login və rol boş ola bilməz.";
      header("Location: isci_maas_admin.php?il=$il&ay=$ay");
      exit;
    }
    if ($gunluk_saat <= 0) $gunluk_saat = 8.5;
    if ($ise_qebul === '') $ise_qebul = null;

    $is_baslama_full = $is_baslama . ":00";
    $is_bitme_full   = $is_bitme   . ":00";

    try{
      $conn->begin_transaction();

      $u = $conn->prepare("UPDATE users SET login=?, rol=? WHERE id=? LIMIT 1");
      if(!$u) throw new Exception("users update prepare: ".$conn->error);
      $u->bind_param("ssi", $login, $rol, $user_id);
      if(!$u->execute()) throw new Exception("users update exec: ".$u->error);
      $u->close();

      // isci_maas upsert
      if (table_exists($conn,'isci_maas')) {
        $st = $conn->prepare("
          INSERT INTO isci_maas (
            user_id, ayliq_maas, vezife, gunluk_saat, ise_qebul_tarixi, is_baslama, is_bitme,
            gecikme_limit_saat, gecikme_emsal, elave_limit_saat, elave_emsal,
            zkteco_required, gecikme_apply, maas_cerime_apply
          ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)
          ON DUPLICATE KEY UPDATE
            ayliq_maas=VALUES(ayliq_maas),
            vezife=VALUES(vezife),
            gunluk_saat=VALUES(gunluk_saat),
            ise_qebul_tarixi=VALUES(ise_qebul_tarixi),
            is_baslama=VALUES(is_baslama),
            is_bitme=VALUES(is_bitme),
            gecikme_limit_saat=VALUES(gecikme_limit_saat),
            gecikme_emsal=VALUES(gecikme_emsal),
            elave_limit_saat=VALUES(elave_limit_saat),
            elave_emsal=VALUES(elave_emsal),
            zkteco_required=VALUES(zkteco_required),
            gecikme_apply=VALUES(gecikme_apply),
            maas_cerime_apply=VALUES(maas_cerime_apply)
        ");
        if(!$st) throw new Exception("isci_maas upsert prepare: ".$conn->error);

        $st->bind_param(
          "idsdsssddddiii",
          $user_id, $ayliq_maas, $vezife, $gunluk_saat, $ise_qebul, $is_baslama_full, $is_bitme_full,
          $gecikme_limit_saat, $gecikme_emsal, $elave_limit_saat, $elave_emsal,
          $zkteco_required, $gecikme_apply, $maas_cerime_apply
        );

        if(!$st->execute()) throw new Exception("isci_maas upsert exec: ".$st->error);
        $st->close();
      }

      ensure_public_token($conn, $user_id);

      $conn->commit();
      $_SESSION['flash_ok'] = "Yadda saxlandı: $login";
    } catch(Exception $e){
      $conn->rollback();
      $_SESSION['flash_err'] = "Xəta: ".$e->getMessage();
    }

    header("Location: isci_maas_admin.php?il=$il&ay=$ay");
    exit;
  }

  // ✅ Delete user (tam sil)
  if ($action === 'delete_user') {
    $user_id = (int)($_POST['user_id'] ?? 0);
    if ($user_id <= 0) {
      $_SESSION['flash_err'] = "Yanlış user_id.";
      header("Location: isci_maas_admin.php?il=$il&ay=$ay");
      exit;
    }

    $chk = $conn->prepare("SELECT rol, login FROM users WHERE id = ? LIMIT 1");
    if(!$chk){
      $_SESSION['flash_err'] = "Xəta: ".$conn->error;
      header("Location: isci_maas_admin.php?il=$il&ay=$ay");
      exit;
    }
    $chk->bind_param("i", $user_id);
    $chk->execute();
    $cr = $chk->get_result();
    $uinfo = $cr ? $cr->fetch_assoc() : null;
    $chk->close();

    if (!$uinfo) {
      $_SESSION['flash_err'] = "İşçi tapılmadı.";
      header("Location: isci_maas_admin.php?il=$il&ay=$ay");
      exit;
    }
    if (($uinfo['rol'] ?? '') === 'admin') {
      $_SESSION['flash_err'] = "Admin silinə bilməz.";
      header("Location: isci_maas_admin.php?il=$il&ay=$ay");
      exit;
    }

    try{
      $conn->begin_transaction();

      $tables = [
        'isci_maas',
        'isci_giris_cixis',
        'isci_odenisleri',
        'isci_baslangic_alacaq',
        'isci_icaze_saat',
        'isci_devamsizlik',
        'isci_gecikme',
      ];
      foreach($tables as $t){
        if (table_exists($conn, $t)) {
          $st = $conn->prepare("DELETE FROM `$t` WHERE user_id = ?");
          if($st){
            $st->bind_param("i", $user_id);
            $st->execute();
            $st->close();
          }
        }
      }

      $st = $conn->prepare("DELETE FROM users WHERE id = ? LIMIT 1");
      if(!$st) throw new Exception("users delete prepare: ".$conn->error);
      $st->bind_param("i", $user_id);
      if(!$st->execute()) throw new Exception("users delete exec: ".$st->error);
      $st->close();

      $conn->commit();
      $_SESSION['flash_ok'] = "Silindi: ".$uinfo['login'];
    } catch(Exception $e){
      $conn->rollback();
      $_SESSION['flash_err'] = "Silinmə xətası: ".$e->getMessage();
    }

    header("Location: isci_maas_admin.php?il=$il&ay=$ay");
    exit;
  }
}

/* =========================
   Load users list
========================= */

$hasPublic = table_exists($conn,'users') && col_exists($conn,'users','public_token');

$sql = "
  SELECT
    u.id,
    u.login,
    u.rol,
    ".($hasPublic ? "u.public_token," : "NULL AS public_token,")."
    COALESCE(m.ayliq_maas, 0)            AS ayliq_maas,
    COALESCE(m.vezife, u.rol)            AS vezife,
    COALESCE(m.gunluk_saat, 8.5)         AS gunluk_saat,
    m.ise_qebul_tarixi,
    m.isden_cixis_tarixi,
    COALESCE(m.is_baslama, '09:00:00')   AS is_baslama,
    COALESCE(m.is_bitme,   '18:00:00')   AS is_bitme,
    COALESCE(m.gecikme_limit_saat, 1.00) AS gecikme_limit_saat,
    COALESCE(m.gecikme_emsal,      1.00) AS gecikme_emsal,
    COALESCE(m.elave_limit_saat,   1.00) AS elave_limit_saat,
    COALESCE(m.elave_emsal,        1.00) AS elave_emsal,
    COALESCE(m.zkteco_required,    1)    AS zkteco_required,
    COALESCE(m.gecikme_apply,      1)    AS gecikme_apply,
    COALESCE(m.maas_cerime_apply,  1)    AS maas_cerime_apply
  FROM users u
  LEFT JOIN isci_maas m ON m.user_id = u.id
  ORDER BY
    CASE WHEN m.isden_cixis_tarixi IS NULL OR m.isden_cixis_tarixi = '' THEN 0 ELSE 1 END ASC,
    u.login ASC
";
$isciler = $conn->query($sql);

if (!$isciler) die("SQL xətası (işçilər): " . $conn->error);

$flash_ok = $_SESSION['flash_ok'] ?? '';
$flash_err = $_SESSION['flash_err'] ?? '';
unset($_SESSION['flash_ok'], $_SESSION['flash_err']);
?>
<!DOCTYPE html>
<html lang="az">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>İşçilərin maaş parametrləri</title>
<style>
  :root{
    --bg:#f4f6fb;
    --card:#ffffff;
    --text:#0f172a;
    --muted:#64748b;
    --border:#e5e7eb;
    --shadow: 0 14px 30px rgba(2,6,23,.08);
    --radius:16px;
    --btn:#0ea5e9;
    --btn2:#111827;
    --danger:#ef4444;
    --ok:#16a34a;
    --warn:#f59e0b;
  }
  *{ box-sizing:border-box; }
  body{
    margin:0;
    font-family:system-ui, -apple-system, Segoe UI, Roboto, Arial, sans-serif;
    background:var(--bg);
    color:var(--text);
  }
  
  
  
  
  /* ✅ İşdən çıxan işçi: qırmızı fon */
.tr-exited td{
  background:#eb0718 !important;
}
.tr-exited:hover td{
  background:#ffe4e6 !important;
}
.tr-exited .inp{
  background:#fff7f8 !important;
  border-color:#fecaca !important;
}

/* (istəsən) gələcək çıxış tarixi: narıncı xəbərdarlıq */
.tr-exit-soon td{
  background:#fffbeb !important;
}
.tr-exit-soon:hover td{
  background:#fef3c7 !important;
}
.tr-exit-soon .inp{
  background:#fffbeb !important;
  border-color:#fcd34d !important;
}

  
  
  
  
  
  .wrap{ padding:18px; }
  .card{
    background:var(--card);
    border-radius:var(--radius);
    box-shadow:var(--shadow);
    padding:14px;
  }
  .topbar{
    display:flex;
    justify-content:space-between;
    gap:14px;
    align-items:flex-start;
    flex-wrap:wrap;
    padding:6px 6px 12px;
    border-bottom:1px solid var(--border);
    margin-bottom:12px;
  }
  .title{ margin:0; font-size:20px; font-weight:900; }
  .sub{ color:var(--muted); font-size:13px; margin-top:4px; }
  .actions{
    display:flex;
    gap:10px;
    align-items:center;
    flex-wrap:wrap;
    justify-content:flex-end;
  }
  .btn{
    border:0;
    background:var(--btn);
    color:#fff;
    padding:10px 12px;
    border-radius:12px;
    font-weight:800;
    cursor:pointer;
    text-decoration:none;
    display:inline-flex;
    align-items:center;
    gap:8px;
    line-height:1;
    user-select:none;
  }
  .btn.dark{ background:var(--btn2); }
  .btn.danger{ background:var(--danger); }
  .btn.primary{ background:var(--btn); }
  .btn.mini{ padding:8px 10px; border-radius:10px; font-weight:900; font-size:12px; }
  .btn:disabled{ opacity:.55; cursor:not-allowed; }

  .flash{
    margin-top:10px;
    padding:10px 12px;
    border-radius:12px;
    font-weight:800;
    font-size:13px;
  }
  .flash.ok{ background:#ecfdf5; color:#065f46; border:1px solid #a7f3d0; }
  .flash.err{ background:#fef2f2; color:#7f1d1d; border:1px solid #fecaca; }

  details.filter{ position:relative; }
  details.filter > summary{ list-style:none; }
  details.filter > summary::-webkit-details-marker{ display:none; }
  .filter-body{
    position:absolute;
    right:0;
    top:calc(100% + 10px);
    background:#fff;
    border:1px solid var(--border);
    box-shadow:var(--shadow);
    border-radius:14px;
    padding:12px;
    min-width:280px;
    z-index:50;
  }
  .row{
    display:flex;
    gap:10px;
    flex-wrap:wrap;
  }
  .ctrl{
    display:flex;
    flex-direction:column;
    gap:6px;
    flex:1;
    min-width:160px;
  }
  label{
    font-size:12px;
    color:var(--muted);
    font-weight:800;
  }
  .inp{
    width:100%;
    padding:10px 10px;
    border:1px solid var(--border);
    border-radius:12px;
    outline:none;
    font-weight:700;
  }
  .inp.num{ text-align:right; }

  .grid{
    display:grid;
    grid-template-columns: repeat(4, minmax(160px, 1fr));
    gap:10px;
  }

  .tablewrap{
    overflow:auto;
    border:1px solid var(--border);
    border-radius:14px;
  }
  table{
    width:100%;
    border-collapse:separate;
    border-spacing:0;
    min-width:1300px;
  }
  thead th{
    position:sticky;
    top:0;
    background:#f8fafc;
    border-bottom:1px solid var(--border);
    padding:10px 8px;
    font-size:13px;
    font-weight:900;
    text-align:left;
    white-space:nowrap;
  }
  tbody td{
    border-bottom:1px solid var(--border);
    padding:8px 8px;
    vertical-align:middle;
    background:#fff;
  }
  tbody tr:hover td{ background:#fbfdff; }

  .w-id{ width:44px; text-align:center; }
  .w-login{ width:120px; }
  .w-rol{ width:130px; }
  .w-vezife{ width:140px; }
  .w-time{ width:110px; }
  .w-date{ width:128px; }
  .w-mini{ width:86px; }
  .w-flag{ width:110px; }
  .w-act{ width:86px; text-align:center; }

  .muted{ color:var(--muted); font-size:12px; }

  @media (max-width: 1300px){
    .grid{ grid-template-columns: repeat(3, minmax(160px, 1fr)); }
  }
  @media (max-width: 780px){
    .grid{ grid-template-columns: repeat(2, minmax(150px, 1fr)); }
    .actions{ justify-content:flex-start; }
    .filter-body{ right:auto; left:0; }
  }
  
  
  
  
  
  
  
 /* ==========================
   ✅ MOBILE: əsas maaş admin cədvəlini yığcam et
   - Heç bir PHP/HTML dəyişmədən yalnız CSS
========================== */

/* Telefonlarda scroll daha rahat olsun */
.tablewrap{
  -webkit-overflow-scrolling: touch;
}

/* 1) Orta ekran: bəzi sütunları gizlət */
@media (max-width: 980px){

  /* Hüceyrələr yığcam */
  thead th{ font-size:12px; padding:8px 6px; }
  tbody td{ font-size:12px; padding:7px 6px; }
  .inp{ padding:8px 8px; border-radius:10px; font-size:14px; }
  .btn.mini{ padding:8px 10px; font-size:12px; }

  /* ✅ Mobilde 8-14 sütunları gizlət (sənin istədiyin)
     8=Gec lim (s)
     9=Gec əmsal
     10=Əlav lim (s)
     11=Əlav əmsal
     12=ZKTeco
     13=Gec cər
     14=Maaş/Cər
  */
  .tablewrap table thead th:nth-child(8),
  .tablewrap table tbody td:nth-child(8),
  .tablewrap table thead th:nth-child(9),
  .tablewrap table tbody td:nth-child(9),
  .tablewrap table thead th:nth-child(10),
  .tablewrap table tbody td:nth-child(10),
  .tablewrap table thead th:nth-child(11),
  .tablewrap table tbody td:nth-child(11),
  .tablewrap table thead th:nth-child(12),
  .tablewrap table tbody td:nth-child(12),
  .tablewrap table thead th:nth-child(13),
  .tablewrap table tbody td:nth-child(13),
  .tablewrap table thead th:nth-child(14),
  .tablewrap table tbody td:nth-child(14){
    display:none !important;
  }
}

/* 2) Kiçik telefon: daha da sadələşdir */
@media (max-width: 600px){

  /* iOS zoom olmasın */
  .inp, select.inp, input.inp{ font-size:16px; }

  /* (Burda əlavə heç nə gizlətmirik — yalnız yuxarıdakı 8-14 kifayətdir) */
}


  
  
  
</style>
<link rel="stylesheet" href="assets/modern.css?v=5">
</head>
<body class="mo">
<div class="wrap">

  <div class="card">
    <div class="topbar">
      <div>
        <h1 class="title">İşçilərin maaş parametrləri</h1>
        <div class="sub">Bu ay iş günü (bazar default çıxılır, override ola bilər + bayram çıxılır): <b><?= (int)$ish_gunu_sayi ?></b> gün</div>

        <?php if ($flash_ok): ?>
          <div class="flash ok"><?= h($flash_ok) ?></div>
        <?php endif; ?>
        <?php if ($flash_err): ?>
          <div class="flash err"><?= h($flash_err) ?></div>
        <?php endif; ?>
      </div>

      <div class="actions">
        <a class="btn dark" href="index.php">← Admin panelə qayıt</a>

        <!-- ✅ Bazar günü iş günü override paneli -->
        <details class="filter">
          <summary class="btn">📅 Bazar iş günü</summary>
          <div class="filter-body" style="min-width:360px; max-width:90vw;">
            <form method="post" style="display:grid; gap:8px;">
              <input type="hidden" name="action" value="set_sunday_workday">

              <div class="ctrl">
                <label>Tarix (yalnız Bazar / Sunday)</label>
                <input class="inp" type="date" name="tarix" required value="<?= h($month_start) ?>">
              </div>

              <div class="ctrl">
                <label>Status</label>
                <select class="inp" name="is_is_gunu">
                  <option value="1" selected>Bazar günü İŞ GÜNÜ olsun</option>
                  <option value="0">Bazar günü iş günü olmasın</option>
                </select>
              </div>

              <div class="ctrl">
                <label>Qeyd (istəyə görə)</label>
                <input class="inp" type="text" name="qeyd" placeholder="Məs: Təcili iş, montaj, sifariş çatdırma">
              </div>

              <div style="display:flex; justify-content:flex-end; gap:8px;">
                <button class="btn dark" type="submit">Yadda saxla</button>
              </div>
            </form>

            <div class="muted" style="margin-top:10px;">
              Qeyd: Əgər həmin tarix həm də <b>Bayram</b> kimi qeyd olunubsa, hesablama zamanı <b>Bayram prioritetdir</b> (iş günü sayılmayacaq).
            </div>

            <?php if (!empty($sunday_override_list)): ?>
              <div style="margin-top:10px; border-top:1px solid #e5e7eb; padding-top:10px;">
                <div style="font-weight:800; margin-bottom:8px;">Bu ayın bazar override-ları</div>
                <table style="width:100%; border-collapse:collapse;">
                  <thead>
                    <tr>
                      <th style="text-align:left; padding:6px 4px; border-bottom:1px solid #e5e7eb;">Tarix</th>
                      <th style="text-align:left; padding:6px 4px; border-bottom:1px solid #e5e7eb;">Status</th>
                      <th style="text-align:left; padding:6px 4px; border-bottom:1px solid #e5e7eb;">Qeyd</th>
                      <th style="padding:6px 4px; border-bottom:1px solid #e5e7eb; width:70px;"></th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($sunday_override_list as $ov): ?>
                      <tr>
                        <td style="padding:6px 4px; border-bottom:1px solid #f1f5f9; white-space:nowrap;"><?= h($ov['tarix']) ?></td>
                        <td style="padding:6px 4px; border-bottom:1px solid #f1f5f9; white-space:nowrap;">
                          <?= ((int)$ov['is_is_gunu'] === 1) ? '<b style="color:#065f46;">İŞ GÜNÜ</b>' : '<b style="color:#7f1d1d;">İŞ GÜNÜ DEYİL</b>' ?>
                        </td>
                        <td style="padding:6px 4px; border-bottom:1px solid #f1f5f9;"><?= h($ov['qeyd']) ?></td>
                        <td style="padding:6px 4px; border-bottom:1px solid #f1f5f9; text-align:right;">
                          <form method="post" onsubmit="return confirm('Silinsin?');" style="display:inline;">
                            <input type="hidden" name="action" value="delete_sunday_override">
                            <input type="hidden" name="tarix" value="<?= h($ov['tarix']) ?>">
                            <button class="btn danger mini" type="submit">Sil</button>
                          </form>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            <?php else: ?>
              <div class="muted" style="margin-top:10px;">Bu ay üçün bazar override əlavə edilməyib.</div>
            <?php endif; ?>
          </div>
        </details>

        <details class="filter">
          <summary class="btn">🎉 Bayram günləri</summary>
          <div class="filter-body" style="min-width:360px; max-width:90vw;">
            <form method="post" style="display:grid; gap:8px;">
              <input type="hidden" name="action" value="add_bayram">
              <div class="ctrl">
                <label>Tarix</label>
                <input class="inp" type="date" name="tarix" required value="<?= h($month_start) ?>">
              </div>
              <div class="ctrl">
                <label>Qeyd (istəyə görə)</label>
                <input class="inp" type="text" name="qeyd" placeholder="Məs: Bayram / iş yoxdur">
              </div>
              <div style="display:flex; justify-content:flex-end; gap:8px;">
                <button class="btn dark" type="submit">Əlavə et</button>
              </div>
            </form>

            <div class="muted" style="margin-top:10px;">
              Bu tarixlərdə işçi gəlməsə, bazar kimi <b>gəlməmə cəriməsi hesablanmayacaq</b>.
            </div>

            <?php if (!empty($bayram_list)): ?>
              <div style="margin-top:10px; border-top:1px solid #e5e7eb; padding-top:10px;">
                <div style="font-weight:800; margin-bottom:8px;">Bu ayın bayram günləri</div>
                <table style="width:100%; border-collapse:collapse;">
                  <thead>
                    <tr>
                      <th style="text-align:left; padding:6px 4px; border-bottom:1px solid #e5e7eb;">Tarix</th>
                      <th style="text-align:left; padding:6px 4px; border-bottom:1px solid #e5e7eb;">Qeyd</th>
                      <th style="padding:6px 4px; border-bottom:1px solid #e5e7eb; width:70px;"></th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php foreach ($bayram_list as $br): ?>
                      <tr>
                        <td style="padding:6px 4px; border-bottom:1px solid #f1f5f9; white-space:nowrap;"><?= h($br['tarix']) ?></td>
                        <td style="padding:6px 4px; border-bottom:1px solid #f1f5f9;"><?= h($br['qeyd']) ?></td>
                        <td style="padding:6px 4px; border-bottom:1px solid #f1f5f9; text-align:right;">
                          <form method="post" onsubmit="return confirm('Silinsin?');" style="display:inline;">
                            <input type="hidden" name="action" value="delete_bayram">
                            <input type="hidden" name="tarix" value="<?= h($br['tarix']) ?>">
                            <button class="btn danger mini" type="submit">Sil</button>
                          </form>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  </tbody>
                </table>
              </div>
            <?php else: ?>
              <div class="muted" style="margin-top:10px;">Bu ay üçün bayram günü əlavə edilməyib.</div>
            <?php endif; ?>
          </div>
        </details>

        <details class="filter">
          <summary class="btn">▶ Ay filtri</summary>
          <div class="filter-body">
            <form method="get">
              <div class="row">
                <div class="ctrl">
                  <label>İl</label>
                  <input class="inp" type="number" name="il" value="<?= (int)$il ?>" min="2020" max="2100">
                </div>
                <div class="ctrl">
                  <label>Ay</label>
                  <select class="inp" name="ay">
                    <?php for($m=1;$m<=12;$m++): ?>
                      <option value="<?= $m ?>" <?= ($m===$ay?'selected':'') ?>><?= $m ?></option>
                    <?php endfor; ?>
                  </select>
                </div>
              </div>
              <div style="margin-top:10px; display:flex; justify-content:flex-end;">
                <button class="btn primary" type="submit">Göstər</button>
              </div>
            </form>
          </div>
        </details>
      </div>
    </div>

    <!-- ✅ Add user -->
    <div style="padding:12px 14px;">
      <details>
        <summary class="btn dark">+ Yeni işçi əlavə et</summary>
        <div style="margin-top:12px; border:1px solid var(--border); border-radius:14px; padding:12px;">
          <form method="post">
            <input type="hidden" name="action" value="add_user">

            <div class="grid">
              <div class="ctrl">
                <label>Login</label>
                <input class="inp" name="login" required placeholder="məs: ferid">
              </div>
              <div class="ctrl">
                <label>Rol</label>
                <input class="inp" name="rol" required placeholder="məs: metal_kesimci">
              </div>
              <div class="ctrl">
                <label>Vəzifə</label>
                <input class="inp" name="vezife" placeholder="məs: Usta">
              </div>
              <div class="ctrl">
                <label>Aylıq maaş</label>
                <input class="inp num" type="number" step="0.01" name="ayliq_maas" value="0">
              </div>

              <div class="ctrl">
                <label>Günlük saat</label>
                <input class="inp num" type="number" step="0.25" name="gunluk_saat" value="8.5">
              </div>
              <div class="ctrl">
                <label>İşə qəbul tarixi</label>
                <input class="inp" type="date" name="ise_qebul_tarixi">
              </div>
              <div class="ctrl">
                <label>İş başlama</label>
                <input class="inp" type="time" name="is_baslama" value="09:00">
              </div>
              <div class="ctrl">
                <label>İş bitmə</label>
                <input class="inp" type="time" name="is_bitme" value="18:00">
              </div>

              <div class="ctrl">
                <label>Gecikmə limiti (saat)</label>
                <input class="inp num" type="number" step="0.25" name="gecikme_limit_saat" value="1">
              </div>
              <div class="ctrl">
                <label>Gecikmə əmsal</label>
                <input class="inp num" type="number" step="0.1" name="gecikme_emsal" value="1">
              </div>
              <div class="ctrl">
                <label>Əlavə limiti (saat)</label>
                <input class="inp num" type="number" step="0.25" name="elave_limit_saat" value="1">
              </div>
              <div class="ctrl">
                <label>Əlavə əmsal</label>
                <input class="inp num" type="number" step="0.1" name="elave_emsal" value="1">
              </div>

              <div class="ctrl">
                <label>ZKTeco məcburi?</label>
                <select class="inp" name="zkteco_required">
                  <option value="1" selected>Bəli</option>
                  <option value="0">Xeyr</option>
                </select>
              </div>

              <div class="ctrl">
                <label>Gecikmə cəriməsi tətbiq?</label>
                <select class="inp" name="gecikme_apply">
                  <option value="1" selected>Bəli</option>
                  <option value="0">Xeyr</option>
                </select>
              </div>

              <!-- ✅ Yeni: Maaş+Cərimə aktiv/passiv -->
              <div class="ctrl">
                <label>Maaş/Cərimə hesablanması</label>
                <select class="inp" name="maas_cerime_apply">
                  <option value="1" selected>Aktiv (hesablansın)</option>
                  <option value="0">Passiv (hesablanmasın)</option>
                </select>
              </div>
            </div>

            <div style="margin-top:12px; display:flex; justify-content:flex-end;">
              <button class="btn primary" type="submit">Əlavə et</button>
            </div>
            <div class="muted" style="margin-top:8px;">Yeni işçinin şifrəsi avtomatik: <b>1234</b></div>
          </form>
        </div>
      </details>
    </div>

    <!-- ✅ Users table -->
    <style>
      .wrows{border:1px solid var(--border);border-radius:14px;overflow:hidden;background:#fff;margin-top:8px}
      .wrow{display:grid;grid-template-columns:46px minmax(110px,1.1fr) minmax(90px,1fr) minmax(90px,1fr) minmax(90px,1fr) minmax(100px,1fr) minmax(100px,1fr) minmax(90px,.9fr) minmax(90px,.9fr) minmax(110px,1fr) 90px;align-items:center;border-bottom:1px solid var(--border);padding:0 14px}
      .wrow.wh{height:40px;background:#f8fafc;font-size:11px;font-weight:800;letter-spacing:.4px;text-transform:uppercase;color:#64748b}
      .wrow.wb{min-height:52px;font-size:14px;color:#0f172a;background:#fff}
      .wrow.wb:hover{background:#fbfdff}
      .wrow.wb.tr-exited{background:#fee2e2}
      .inl{border:1px solid transparent;background:transparent;padding:5px 7px;border-radius:7px;font:inherit;color:inherit;width:100%;min-width:0}
      .inl:hover{border-color:#cbd5e1;background:#fff}
      .inl:focus{outline:none;border-color:#3b82f6;background:#fff}
      .inl.num{text-align:right}
      .wrow .n .inl{text-align:right}
      .wrow .c{text-align:center}
      .wrow .n{text-align:right;padding-right:18px}
      .wedit{display:none;background:#f8fafc;padding:12px 14px;border-bottom:1px solid var(--border)}
      .wedit.open{display:block}
      .ed-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px}
      .ed-box{border:1px solid #e5e7eb;border-radius:10px;padding:10px 12px;background:#fff}
      .ed-box h4{margin:0 0 6px;font-size:12px;text-transform:uppercase;letter-spacing:.5px;color:#64748b}
      .ed-lbl{display:block;font-size:12px;color:#475569;margin:6px 0 2px}
      .ed-box .inp{padding:7px 10px;font-size:13px;border-radius:8px;font-weight:600}
      .ed-actions{display:flex;gap:8px;flex-wrap:wrap;margin-top:12px;align-items:center}
    </style>
    <div class="wrows">
      <div class="wrow wh">
        <div class="c">ID</div>
        <div>Login</div>
        <div>Status</div>
        <div>Son giriş</div>
        <div class="n">Bu gün alacağı</div>
        <div class="n">Bu ay qazanılan</div>
        <div class="n">Bu ay gecikmə</div>
        <div class="n">Aylıq</div>
        <div>İşə qəbul</div>
        <div class="c"></div>
      </div>
    <?php $fmtN = fn($v) => rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.'); ?>
    <?php
      $giris = [];
      if (table_exists($conn, 'isci_giris_cixis')) {
        $gq = $conn->query("SELECT user_id, MAX(giris_vaxti) AS son, SUM(cixis_vaxti IS NULL) AS acik FROM isci_giris_cixis GROUP BY user_id");
        if ($gq) while ($gr = $gq->fetch_assoc()) $giris[(int)$gr['user_id']] = $gr;
      }
    ?>
    <?php while($row = $isciler->fetch_assoc()): ?>
      <?php
        $uid = (int)$row['id'];
        $fid = "f_save_$uid";
        $fdl = "f_del_$uid";
        $zktReq = (int)($row['zkteco_required'] ?? 1);
        $gecAp  = (int)($row['gecikme_apply'] ?? 1);
        $maasAp = (int)($row['maas_cerime_apply'] ?? 1);
        $exitYmd = trim((string)($row['isden_cixis_tarixi'] ?? ''));
        $isExited = ($exitYmd !== '' && $exitYmd <= date('Y-m-d'));
        $isExitPlanned = ($exitYmd !== '' && $exitYmd > date('Y-m-d'));
        $rowClass = $isExited ? 'tr-exited' : ($isExitPlanned ? 'tr-exit-soon' : '');
        $iseQ = (string)($row['ise_qebul_tarixi'] ?? '');
        $iseTxt = ($iseQ !== '' && $iseQ !== '0000-00-00') ? date('d.m.Y', strtotime($iseQ)) : '—';
      ?>
      <div class="wk-item">
        <form id="<?= h($fid) ?>" method="post"></form>
        <form id="<?= h($fdl) ?>" method="post" onsubmit="return confirm('İşçini tam silmək istəyirsən?');"></form>
        <div class="wrow wb <?= h($rowClass) ?>">
          <div class="c"><?= $uid ?></div>
          <div>
            <input type="hidden" form="<?= h($fid) ?>" name="rol" value="<?= h($row['rol']) ?>">
            <input type="hidden" form="<?= h($fid) ?>" name="vezife" value="<?= h($row['vezife']) ?>">
            <input class="inl" form="<?= h($fid) ?>" name="login" value="<?= h($row['login']) ?>" style="font-weight:700">
          </div>
          <?php
            $gk = $giris[$uid] ?? null;
            $sonG = $gk['son'] ?? null;
            $acik = (int)($gk['acik'] ?? 0);
            if ($isExited) { $stTxt = 'İşdən çıxıb'; $stClr = '#b91c1c'; }
            elseif ($isExitPlanned) { $stTxt = 'Çıxış: ' . date('d.m.Y', strtotime($exitYmd)); $stClr = '#b45309'; }
            elseif ($acik > 0) { $stTxt = 'İçəridə'; $stClr = '#15803d'; }
            else { $stTxt = 'Çıxıb'; $stClr = '#64748b'; }
          ?>
          <div style="color:<?= $stClr ?>;font-weight:700;font-size:13px"><?= h($stTxt) ?></div>
          <div style="font-size:13px;color:#475569"><?= $sonG ? h(date('d.m H:i', strtotime((string)$sonG))) : '—' ?></div>
          <?php
            $mzS = mz_calc($conn, $uid, sprintf('%04d-%02d', $il, $ay))['s'];
            $todayRow = null;
            foreach (mz_calc($conn, $uid, date('Y-m'))['days'] as $dr) if ($dr['d'] === date('Y-m-d')) { $todayRow = $dr; break; }
            $tAmt = $todayRow ? ($todayRow['net'] ?? $todayRow['base']) : null;
          ?>
          <div class="n"><?= $tAmt !== null ? h(mz_money((float)$tAmt)) . ' AZN' : '—' ?></div>
          <div class="n"><?= h(mz_money((float)$mzS['qazanilan'])) ?> AZN</div>
          <div class="n"><?= h(mz_hm((int)$mzS['gecikme_sec'])) ?></div>
          <div class="n"><input class="inl num" type="number" step="0.01" form="<?= h($fid) ?>" name="ayliq_maas" value="<?= h($fmtN($row['ayliq_maas'])) ?>"></div>
          <div><input class="inl" type="date" form="<?= h($fid) ?>" name="ise_qebul_tarixi" value="<?= h($iseQ) ?>"></div>
          <div class="c"><button type="button" class="btn mini" onclick="toggleEd(<?= $uid ?>)">Redaktə</button></div>
        </div>
        <div class="wedit" id="ed_<?= $uid ?>">
          <div class="ed-grid">
            <div class="ed-box">
              <h4>İş vaxtı</h4>
              <label class="ed-lbl">Günlük saat</label>
              <input class="inp num" type="number" step="0.25" form="<?= h($fid) ?>" name="gunluk_saat" value="<?= h($fmtN($row['gunluk_saat'])) ?>">
              <label class="ed-lbl">Başlama</label>
              <input class="inp" type="time" form="<?= h($fid) ?>" name="is_baslama" value="<?= h(substr((string)$row['is_baslama'],0,5)) ?>">
              <label class="ed-lbl">Bitmə</label>
              <input class="inp" type="time" form="<?= h($fid) ?>" name="is_bitme" value="<?= h(substr((string)$row['is_bitme'],0,5)) ?>">
            </div>
            <div class="ed-box">
              <h4>Gecikmə</h4>
              <label class="ed-lbl">Gec lim (saat)</label>
              <input class="inp num" type="number" step="0.25" form="<?= h($fid) ?>" name="gecikme_limit_saat" value="<?= h($fmtN($row['gecikme_limit_saat'])) ?>">
              <label class="ed-lbl">Gec əmsal</label>
              <input class="inp num" type="number" step="0.1" form="<?= h($fid) ?>" name="gecikme_emsal" value="<?= h($fmtN($row['gecikme_emsal'])) ?>">
              <label class="ed-lbl">Gec cərimə</label>
              <select class="inp" form="<?= h($fid) ?>" name="gecikme_apply">
                <option value="1" <?= $gecAp===1?'selected':'' ?>>Bəli</option>
                <option value="0" <?= $gecAp===0?'selected':'' ?>>Xeyr</option>
              </select>
            </div>
            <div class="ed-box">
              <h4>Əlavə iş</h4>
              <label class="ed-lbl">Əlav lim (saat)</label>
              <input class="inp num" type="number" step="0.25" form="<?= h($fid) ?>" name="elave_limit_saat" value="<?= h($fmtN($row['elave_limit_saat'])) ?>">
              <label class="ed-lbl">Əlav əmsal</label>
              <input class="inp num" type="number" step="0.1" form="<?= h($fid) ?>" name="elave_emsal" value="<?= h($fmtN($row['elave_emsal'])) ?>">
            </div>
            <div class="ed-box">
              <h4>Sistem</h4>
              <label class="ed-lbl">ZKTeco tələb olunur</label>
              <select class="inp" form="<?= h($fid) ?>" name="zkteco_required">
                <option value="1" <?= $zktReq===1?'selected':'' ?>>Bəli</option>
                <option value="0" <?= $zktReq===0?'selected':'' ?>>Xeyr</option>
              </select>
              <label class="ed-lbl">Maaş cərimə</label>
              <select class="inp" form="<?= h($fid) ?>" name="maas_cerime_apply">
                <option value="1" <?= $maasAp===1?'selected':'' ?>>Aktiv</option>
                <option value="0" <?= $maasAp===0?'selected':'' ?>>Passiv</option>
              </select>
            </div>
          </div>
          <div class="ed-actions">
            <input type="hidden" form="<?= h($fid) ?>" name="action" value="save_user">
            <input type="hidden" form="<?= h($fid) ?>" name="user_id" value="<?= $uid ?>">
            <button class="btn primary mini" form="<?= h($fid) ?>" type="submit">Yadda</button>
            <input type="hidden" form="<?= h($fdl) ?>" name="action" value="delete_user">
            <input type="hidden" form="<?= h($fdl) ?>" name="user_id" value="<?= $uid ?>">
            <button class="btn danger mini" form="<?= h($fdl) ?>" type="submit" <?= (($row['rol'] ?? '')==='admin')?'disabled':''; ?>>Sil</button>
            <a class="btn mini" href="isci_hesabim.php?user_id=<?= $uid ?>&il=<?= (int)$il ?>&ay=<?= (int)$ay ?>" target="_blank">Admin</a>
            <a class="btn mini" href="isci_public.php?user_id=<?= $uid ?>&il=<?= (int)$il ?>&ay=<?= (int)$ay ?>" target="_blank">Public</a>
            <button type="button" class="btn mini" style="margin-left:auto" onclick="toggleEd(<?= $uid ?>)">Bağla</button>
          </div>
        </div>
      </div>
    <?php endwhile; ?>
    </div>
    <script>
    function toggleEd(id){var r=document.getElementById('ed_'+id);if(!r)return;r.classList.toggle('open');}
    </script>

  </div>
</div>

<script>
function copyHidden(id){
  const el = document.getElementById(id);
  if(!el) return;
  el.select();
  el.setSelectionRange(0, 99999);
  try{ document.execCommand('copy'); }catch(e){}
}
</script>

</body>
</html>
