<?php
/** telegram_webhook.php - Telegram bot webhook. Yalnız TG_ADMIN_CHAT_ID söhbəti cavab alır. Telegram çağırır (giriş tələb etmir, gizli başlıqla yoxlanır). */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/tg_lib.php';
@set_time_limit(120);
$cfg = tg_cfg();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(403); echo 'forbidden'; exit; }
$hdr = (string)($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '');
if ($cfg['secret'] === '' || !hash_equals($cfg['secret'], $hdr)) { http_response_code(403); echo 'bad secret'; exit; }
$j = json_decode((string)file_get_contents('php://input'), true);
$msg = $j['message'] ?? $j['edited_message'] ?? null;
if (!is_array($msg)) { echo 'ok'; exit; }
$chatId = (string)($msg['chat']['id'] ?? '');
if ($cfg['chat'] === '' || $chatId !== $cfg['chat'] || $cfg['uid'] <= 0) { echo 'ok'; exit; } // başqasına cavab vermirik
// Telegram cavabı gözləmir: 200-ü dərhal göndəririk, AI işi arxada gedir
ignore_user_abort(true);
echo 'ok';
if (function_exists('fastcgi_finish_request')) fastcgi_finish_request(); else { @ob_end_flush(); flush(); }
$text = (string)($msg['text'] ?? '');
if ($text === '') { tg_send($chatId, 'Hələlik yalnız mətn qəbul edirəm.'); exit; }
$reply = tg_handle($conn, $cfg['uid'], $text);
tg_send($chatId, $reply);
