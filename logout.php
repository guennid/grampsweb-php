<?php
/** Abmelden: Session loeschen und zur Login-Seite. */
require_once __DIR__ . '/includes/functions.php';
start_session();

if (!empty($_SESSION['gw_session_token']) && !empty($_SESSION['user_id'])) {
    try {
        security_session_revoke_token(db(), (string)$_SESSION['gw_session_token']);
    } catch (Throwable $e) {
        // Abmelden darf nie an der Sitzungstabelle scheitern
    }
}
$_SESSION = [];
share_cookie_clear();
if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $p['path'], $p['domain'], $p['secure'], $p['httponly']);
}
session_destroy();

header('Location: login.php');
exit;
