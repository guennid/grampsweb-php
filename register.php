<?php
/**
 * Registrierung neuer Benutzer (oeffentlich, wie in Gramps Web).
 * Neue Konten erhalten die Rolle "Gast" (Lesezugriff);
 * Redakteur/Admin wird der Account vom Administrator zugewiesen.
 */
require_once __DIR__ . '/includes/functions.php';
start_session();

if (is_logged_in()) {
    header('Location: index.php');
    exit;
}

// Registrierung nur moeglich, wenn der Administrator sie erlaubt hat
// (Einstellungen; Default: erlaubt).
$regAllowed = setting_get('allow_registration', '1') === '1';

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $regAllowed) {
    $username = trim((string)($_POST['username'] ?? ''));
    $display  = trim((string)($_POST['display_name'] ?? ''));
    $pass1    = (string)($_POST['password'] ?? '');
    $pass2    = (string)($_POST['password2'] ?? '');

    if ($username === '' || $display === '' || $pass1 === '') {
        $error = L('register.error_empty');
    } elseif (!preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $username)) {
        $error = L('register.error_username');
    } elseif (!preg_match('/^.{6,100}$/', $pass1)) {
        $error = L('register.error_password');
    } elseif ($pass1 !== $pass2) {
        $error = L('register.error_password_mismatch');
    } else {
        $stmt = db()->prepare('SELECT 1 FROM users WHERE username = ?');
        $stmt->execute([$username]);
        if ($stmt->fetchColumn()) {
            $error = L('register.error_username_taken');
        } else {
            db()->prepare('INSERT INTO users (username, password_hash, display_name, role) VALUES (?, ?, ?, "guest")')
                ->execute([$username, password_hash($pass1, PASSWORD_DEFAULT), $display]);
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int)db()->lastInsertId();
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
        <div class="field">
            <label for="username"><?= e(L('common.username')) ?></label>
            <input type="text" id="username" name="username" required autofocus
                   value="<?= e($_POST['username'] ?? '') ?>">
        </div>
        <div class="field">
            <label for="display_name"><?= e(L('common.display_name')) ?></label>
            <input type="text" id="display_name" name="display_name" required
                   value="<?= e($_POST['display_name'] ?? '') ?>">
        </div>
        <div class="field">
            <label for="password"><?= e(L('common.password')) ?></label>
            <input type="password" id="password" name="password" required>
        </div>
        <div class="field">
            <label for="password2"><?= e(L('register.password_repeat')) ?></label>
            <input type="password" id="password2" name="password2" required>
        </div>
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