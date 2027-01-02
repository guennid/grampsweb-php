<?php
/**
 * Passwort vergessen: stellt bei hinterlegter E-Mail-Adresse einen
 * Einmal-Link in die Mail-Warteschlange (nur wenn E-Mail-Versand aktiv ist).
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/mail_lib.php';
start_session();

if (is_logged_in()) {
    header('Location: index.php');
    exit;
}

$error = '';
$sent = false;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $identifier = trim((string)($_POST['identifier'] ?? ''));
    $mailEnabled = mail_config()['enabled'];
    if ($identifier === '') {
        $error = L('forgot.err_empty');
    } elseif (!$mailEnabled) {
        $error = L('forgot.mail_disabled');
    } else {
        $ip = client_ip();
        $wait = login_throttle_check($ip, 'pwreset:' . mb_strtolower($identifier));
        if ($wait !== null) {
            http_response_code(429);
            $mins = max(1, (int)ceil($wait / 60));
            $error = $mins <= 1 ? L('login.error_throttled_one') : L('login.error_throttled', (string)$mins);
        } else {
            login_throttle_fail($ip, 'pwreset:' . mb_strtolower($identifier));
            try {
                security_ensure_schema();
                $st = db()->prepare(
                    'SELECT id, username, display_name, email FROM users
                      WHERE username = ? OR (email IS NOT NULL AND email <> \'\' AND LOWER(email) = LOWER(?))
                      LIMIT 1'
                );
                $st->execute([$identifier, $identifier]);
                $user = $st->fetch(PDO::FETCH_ASSOC);
                if ($user && trim((string)($user['email'] ?? '')) !== '') {
                    $token = password_reset_create(db(), (int)$user['id']);
                    mail_send_password_reset(db(), $user, $token);
                    mail_process_queue(db(), 2);
                }
                $sent = true;
            } catch (Throwable $e) {
                app_log('error', 'mail', 'Passwort-Reset fehlgeschlagen: ' . $e->getMessage());
                $error = L('forgot.err_send');
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="<?= e(current_lang()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(L('forgot.title')) ?> &middot; <?= e(SITE_NAME) ?></title>
<link rel="stylesheet" href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/assets/css/style.css') ?>">
<link rel="stylesheet" href="assets/css/utilities.css?v=<?= filemtime(__DIR__ . '/assets/css/utilities.css') ?>">
</head>
<body class="login-body">
<div class="login-card">
    <div class="logo-big">&#128273;</div>
    <h1><?= e(L('forgot.title')) ?></h1>
    <p class="sub"><?= e(L('forgot.subtitle')) ?></p>

    <?php if ($error !== ''): ?>
        <div class="error-box"><?= e($error) ?></div>
    <?php endif; ?>
    <?php if ($sent): ?>
        <div class="success-box"><?= e(L('forgot.sent')) ?></div>
    <?php else: ?>
        <form method="post" action="forgot_password.php">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <div class="field">
                <label for="identifier"><?= e(L('forgot.identifier')) ?></label>
                <input type="text" id="identifier" name="identifier" required autofocus
                       autocomplete="username" value="<?= e($_POST['identifier'] ?? '') ?>">
            </div>
            <button type="submit" class="btn"><?= e(L('forgot.submit')) ?></button>
        </form>
    <?php endif; ?>
    <p class="login-hint">
        <a href="login.php">&larr; <?= e(L('register.back_to_login')) ?></a>
    </p>
</div>
</body>
</html>
