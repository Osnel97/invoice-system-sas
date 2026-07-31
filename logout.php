<?php
// logout.php - Ends the session and returns to the login page
include 'db.php';

if (!empty($_SESSION['user_id'])) {
    log_audit($conn, 'logout', '', $_SESSION['user_id'], $_SESSION['user_email'] ?? null);
}

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
}
session_destroy();

header('Location: login.php');
exit;
