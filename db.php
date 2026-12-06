<?php
declare(strict_types=1);
/**
 * db.php - baza qosulmasi. Heç bir parol burada yazilmir.
 * Deyerler serverdeki config.local.php-den (veya AXCA_DB_* muhit deyisenlerinden) oxunur.
 * Faylin evvelinde ve sonunda bosluq/?> olmasin.
 */
date_default_timezone_set('Asia/Baku');
if (!defined('AXCA_DEBUG')) define('AXCA_DEBUG', false);
error_reporting(E_ALL);
ini_set('display_errors', AXCA_DEBUG ? '1' : '0');
ini_set('log_errors', '1');

$__cfg = [];
$__file = __DIR__ . '/config.local.php';
if (is_file($__file)) {
    $__tmp = include $__file;
    if (is_array($__tmp)) $__cfg = $__tmp;
}

$__host = $__cfg['DB_HOST'] ?? getenv('AXCA_DB_HOST');
$__user = $__cfg['DB_USER'] ?? getenv('AXCA_DB_USER');
$__pass = $__cfg['DB_PASS'] ?? getenv('AXCA_DB_PASS');
$__name = $__cfg['DB_NAME'] ?? getenv('AXCA_DB_NAME');
$__port = (int)($__cfg['DB_PORT'] ?? (getenv('AXCA_DB_PORT') ?: 3306));

if (!$__host || !$__user || $__pass === false || $__pass === null || !$__name) {
    http_response_code(500);
    die('Konfiqurasiya tapilmadi: serverde config.local.php yaradin.');
}

mysqli_report(MYSQLI_REPORT_OFF);
$conn = @new mysqli((string)$__host, (string)$__user, (string)$__pass, (string)$__name, $__port);
if ($conn->connect_error) {
    http_response_code(500);
    die(AXCA_DEBUG ? ('DB xetasi: ' . $conn->connect_error) : 'DB baglanti xetasi.');
}
$conn->set_charset('utf8mb4');
// Bütün vaxtlar Bakı saatı ilə (NOW() və CURRENT_TIMESTAMP da). Bakıda yay/qış vaxtı yoxdur: həmişə UTC+4.
$conn->query("SET time_zone = '+04:00'");
unset($__cfg, $__file, $__tmp, $__host, $__user, $__pass, $__name, $__port);
