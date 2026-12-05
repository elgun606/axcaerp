<?php
require_once __DIR__ . '/session_init.php';
require_once __DIR__ . '/inc/auth_login.php';
if (!empty($_SESSION['user_id'])) axca_redirect_by_role((string)($_SESSION['rol'] ?? ''));
header('Location: login.php');
exit;
