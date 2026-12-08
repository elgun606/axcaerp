<?php
/** telegram_webhook.php - Telegram bot webhook. Yalnız TG_ADMIN_CHAT_ID söhbəti cavab alır. Telegram çağırır (giriş tələb etmir, gizli başlıqla yoxlanır). */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/tg_lib.php';
require_once __DIR__ . '/inc/tg_baglanti_lib.php';
@set_time_limit(120);
$cfg = tg_cfg();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(403); echo 'forbidden'; exit; }
$hdr = (string)($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '');
if ($cfg['secret'] === '' || !hash_equals($cfg['secret'], $hdr)) { http_response_code(403); echo 'bad secret'; exit; }
$j = json_decode((string)file_get_contents('php://input'), true);
if (isset($j['callback_query']) && is_array($j['callback_query'])) {
    // Təsdiq/Rədd düyməsi: yalnız admin söhbətindən (tg_callback özü yoxlayır)
    echo 'ok';
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    tg_callback($conn, $j['callback_query'], $cfg['chat']);
    exit;
}
$msg = $j['message'] ?? $j['edited_message'] ?? null;
if (!is_array($msg)) { echo 'ok'; exit; }
$chatId = (string)($msg['chat']['id'] ?? '');
if ($cfg['chat'] === '' || $chatId !== $cfg['chat'] || $cfg['uid'] <= 0) {
    // Admin olmayan söhbət: yalnız bağlama kodunu qəbul edirik, qalanına cavab vermirik
    echo 'ok';
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    $text = trim((string)($msg['text'] ?? ''));
    if ($chatId === '' || $text === '') exit;
    $tgAd = trim((string)($msg['from']['first_name'] ?? '') . ' ' . (string)($msg['from']['last_name'] ?? ''));
    $login = tgb_try_link($conn, $chatId, $text, $tgAd);
    if ($login !== null) { tg_send($chatId, "Hesab bağlandı: $login. Bu söhbət artıq sizin hesabınıza aiddir."); exit; }
    $u = tgb_user_by_chat($conn, $chatId);
    if ($u !== null) tg_send($chatId, "Salam, {$u['login']}. Bu bot hələlik yalnız bildiriş üçündür.");
    exit;
}
// Telegram cavabı gözləmir: 200-ü dərhal göndəririk, AI işi arxada gedir
ignore_user_abort(true);
echo 'ok';
if (function_exists('fastcgi_finish_request')) fastcgi_finish_request(); else { @ob_end_flush(); flush(); }
$text = (string)($msg['text'] ?? '');
if ($text === '' && !empty($msg['photo']) && is_array($msg['photo'])) {
    $qid = null;
    $res = tg_qaime_foto($conn, 'telegram-admin', $msg['photo'], $qid);
    tg_send($chatId, $res);
    if ($qid) tg_qaime_karti($conn, $chatId, $qid); // tez təsdiq/rədd kartı
    exit;
}
if ($text === '') { tg_send($chatId, 'Hələlik yalnız mətn və qaimə şəkli qəbul edirəm.'); exit; }
$reply = tg_handle($conn, $cfg['uid'], $text);
tg_send($chatId, $reply);
