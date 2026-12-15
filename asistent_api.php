<?php
/** asistent_api.php - Asistent (çatbot) JSON API: send | undo. Yalnız admin. */
require_once __DIR__ . '/inc/auth_guard.php';
axca_require_staff('json');
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/inc/asist_lib.php';
header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
@set_time_limit(90);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); echo json_encode(['ok' => false, 'reply' => 'POST lazımdır.']); exit; }
$in = json_decode((string)file_get_contents('php://input'), true); if (!is_array($in)) $in = $_POST;
if (!axca_csrf_ok((string)($in['csrf'] ?? ''))) { http_response_code(403); echo json_encode(['ok' => false, 'reply' => 'Sessiya xətası, səhifəni yeniləyin.']); exit; }
$uid = (int)($_SESSION['user_id'] ?? 0); as_ensure($conn);
$act = (string)($in['act'] ?? 'send');
if ($act === 'undo') { [$ok, $m] = as_undo($conn, (int)($in['id'] ?? 0), $uid); echo json_encode(['ok' => $ok, 'reply' => $m], JSON_UNESCAPED_UNICODE); exit; }
if ($act === 'find') { echo json_encode(as_find($conn, (string)($in['q'] ?? '')), JSON_UNESCAPED_UNICODE); exit; }
if ($act === 'clear') { $conn->query("DELETE FROM asist_msg WHERE user_id=$uid"); echo json_encode(['ok' => true, 'reply' => 'Söhbət təmizləndi.']); exit; }
echo json_encode(as_chat($conn, $uid, (string)($in['text'] ?? ''), (string)($in['mode'] ?? ''), !empty($in['ro'])), JSON_UNESCAPED_UNICODE);
