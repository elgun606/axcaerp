<?php
/** wa_webhook.php - Meta WhatsApp webhook: təsdiq (GET) və mesaj statusları (POST). Giriş tələb etmir, Meta çağırır. */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/wa_lib.php';
$cfg = wa_cfg();
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    if (($_GET['hub_mode'] ?? '') === 'subscribe' && $cfg['verify'] !== '' && hash_equals($cfg['verify'], (string)($_GET['hub_verify_token'] ?? ''))) { header('Content-Type: text/plain'); echo (string)($_GET['hub_challenge'] ?? ''); exit; }
    http_response_code(403); echo 'forbidden'; exit;
}
$raw = (string)file_get_contents('php://input');
if ($cfg['secret'] !== '') {
    $sig = (string)($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
    if (!hash_equals('sha256=' . hash_hmac('sha256', $raw, $cfg['secret']), $sig)) { http_response_code(403); echo 'bad signature'; exit; }
}
wa_ensure($conn);
$j = json_decode($raw, true);
foreach ((array)($j['entry'] ?? []) as $e) foreach ((array)($e['changes'] ?? []) as $ch) foreach ((array)($ch['value']['statuses'] ?? []) as $s) {
    wa_apply_status($conn, (string)($s['id'] ?? ''), (string)($s['status'] ?? ''), (string)($s['errors'][0]['title'] ?? ''));
}
http_response_code(200); echo 'ok';
