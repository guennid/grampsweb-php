<?php
/**
 * Registrierung neuer Benutzer (nur wenn vom Administrator erlaubt).
 * Neue Konten erhalten die Rolle "Gast" (Lesezugriff);
 * Redakteur/Admin wird der Account vom Administrator zugewiesen.
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/mail_lib.php';
start_session();

if (is_logged_in()) {
    header('Location: index.php');
    exit;
}

// Registrierung nur moeglich, wenn der Administrator sie erlaubt hat
// (Einstellungen; Default: deaktiviert).
$regAllowed = setting_get('allow_registration', '0') === '1';
$pwPolicy   = password_policy_settings();
$pwRules    = password_policy_rules($pwPolicy);

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $regAllowed) {
    csrf_check();
    $username = trim((string)($_POST['username'] ?? ''));
    $display  = trim((string)($_POST['display_name'] ?? ''));
    $email    = trim((string)($_POST['email'] ?? ''));
    $pass1    = (string)($_POST['password'] ?? '');
    $pass2    = (string)($_POST['password2'] ?? '');

    if ($username === '' || $display === '' || $pass1 === '') {
        $error = L('register.error_empty');
    } elseif (!preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $username)) {
        $error = L('register.error_username');
    } elseif (($pwErrors = password_policy_errors($pass1, $username)) !== []) {
        $error = implode(' ', $pwErrors);
    } elseif ($email !== '' && !mail_valid_email($email)) {
        $error = L('register.error_email');
    } elseif ($pass1 !== $pass2) {
        $error = L('register.error_password_mismatch');
    } else {
        $stmt = db()->prepare('SELECT 1 FROM users WHERE username = ?');
        $stmt->execute([$username]);
        if ($stmt->fetchColumn()) {
            $error = L('register.error_username_taken');
        } else {
            users_ensure_security_schema();
            security_ensure_schema();
            db()->prepare(
                'INSERT INTO users (username, password_hash, display_name, email, role, must_change_password, password_changed_at)
                 VALUES (?, ?, ?, ?, "guest", 0, NOW())'
            )->execute([$username, password_hash($pass1, PASSWORD_DEFAULT), $display, $email !== '' ? $email : null]);
            $newId = (int)db()->lastInsertId();
            try {
                if (mail_config()['enabled']) {
                    mail_notify_admins(db(), L('mail.register_admin_subject', $username),
                        L('mail.register_admin_body', $username, $display, $email), 'registration');
                    if ($email !== '') {
                        mail_queue_add(db(), $email, L('mail.register_user_subject'),
                            L('mail.register_user_body', $display, SITE_NAME, $username), 'registration');
                    }
                }
            } catch (Throwable $e) {
                app_log('error', 'mail', 'Registrierungsbenachrichtigung fehlgeschlagen: ' . $e->getMessage());
            }
            session_regenerate_id(true);
            $_SESSION['user_id'] = $newId;
            try {
                $_SESSION['gw_session_token'] = security_session_start(db(), $newId);
                security_record_login(db(), $newId, $username, true);
            } catch (Throwable $e) {
                $_SESSION['gw_session_token'] = '';
            }
            header('Location: index.php');
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="<?= e(current_lang()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(L('common.register')) ?> &middot; <?= e(SITE_NAME) ?></title>
<link rel="stylesheet" href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/assets/css/style.css') ?>">
<link rel="stylesheet" href="assets/css/utilities.css?v=<?= filemtime(__DIR__ . '/assets/css/utilities.css') ?>">
</head>
<body class="login-body">

<div class="login-card">
    <div class="logo-big">&#127795;</div>
    <h1><?= e(L('register.title')) ?></h1>
    <p class="sub"><?= e(L('register.subtitle', SITE_NAME)) ?></p>

    <?php if (!$regAllowed): ?>
        <div class="error-box"><?= e(L('register.disabled')) ?></div>
        <p class="login-hint">
            <a href="login.php">&larr; <?= e(L('register.back_to_login')) ?></a>
        </p>
    <?php else: ?>

    <?php if ($error !== ''): ?>
        <div class="error-box"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="post" action="register.php">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <div class="field">
            <label for="username"><?= e(L('common.username')) ?></label>
            <input type="text" id="username" name="username" required autofocus
                   autocomplete="username"
                   value="<?= e($_POST['username'] ?? '') ?>">
        </div>
        <div class="field">
            <label for="display_name"><?= e(L('common.display_name')) ?></label>
            <input type="text" id="display_name" name="display_name" required
                   value="<?= e($_POST['display_name'] ?? '') ?>">
        </div>
        <div class="field">
            <label for="email"><?= e(L('register.email')) ?></label>
            <input type="email" id="email" name="email" autocomplete="email"
                   value="<?= e($_POST['email'] ?? '') ?>">
        </div>
        <div class="field">
            <label for="password"><?= e(L('common.password')) ?></label>
            <input type="password" id="password" name="password" required
                   minlength="<?= (int)$pwPolicy['min_length'] ?>" autocomplete="new-password">
        </div>
        <div class="field">
            <label for="password2"><?= e(L('register.password_repeat')) ?></label>
            <input type="password" id="password2" name="password2" required
                   minlength="<?= (int)$pwPolicy['min_length'] ?>" autocomplete="new-password">
        </div>
        <p class="login-hint u-margin-top-0">
            <strong><?= e(L('pw.rules_heading')) ?></strong><br>
            <?= e(implode(' · ', $pwRules)) ?>
        </p>
        <button type="submit" class="btn"><?= e(L('common.register')) ?></button>
    </form>

    <p class="login-hint">
        <?= e(L('register.info_readonly')) ?><br>
        <a href="login.php">&larr; <?= e(L('register.back_to_login')) ?></a>
    </p>

    <?php endif; ?>
</div>

</body>
</html>
