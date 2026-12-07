<?php
/** cron_bildiris.php - yeni ödəniş və sürücü hərəkətlərini Telegram-a göndərir. CLI: php cron_bildiris.php (hər 5 dəqiqə). */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('cli only'); }
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/bildiris_lib.php';
$cfg = tg_cfg(); if ($cfg['token'] === '' || $cfg['chat'] === '') exit("Telegram qurulmayıb\n");
foreach (bd_messages($conn) as $m) tg_send($cfg['chat'], $m);
