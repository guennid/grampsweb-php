<?php
/**
 * Login-Seite - Nachbau der Anmeldung von Gramps Web.
 */
require_once __DIR__ . '/includes/functions.php';
start_session();

// Bereits angemeldet? -> direkt zur Startseite
if (is_logged_in()) {
    header('Location: index.php');
    exit;
}

$error = '';

// Admin-Hinweis nur anzeigen, solange nach der Installation noch KEIN Login
// erfolgte; Registrierungs-Link nur wenn neue Registrierungen erlaubt sind.
$firstLoginDone = setting_get('first_login_done') === '1';
$regAllowed     = setting_get('allow_registration', '1') === '1';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($username === '' || $password === '') {
        $error = L('login.error_empty');
    } else {
        $stmt = db()->prepare('SELECT id, password_hash FROM users WHERE username = ?');
        $stmt->execute([$username]);
        $row = $stmt->fetch();

        if ($row && password_verify($password, $row['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int)$row['id'];
            // Erster Login nach der Installation: Admin-Hinweis ab jetzt aus
            if (!$firstLoginDone) {
                setting_set('first_login_done', '1');
            }
            header('Location: index.php');
            exit;
        }
        $error = L('login.error_invalid');
    }
}
?>
<!DOCTYPE html>
<html lang="<?= e(current_lang()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(L('common.login_title')) ?> &middot; <?= e(SITE_NAME) ?></title>
<link rel="stylesheet" href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/assets/css/style.css') ?>">
</head>
<body class="login-body">

<div class="login-card">
    <div class="logo-big">&#127795;</div>
    <h1><?= e(SITE_NAME) ?></h1>
    <p class="sub"><?= e(L('login.subtitle')) ?></p>

    <?php if ($error !== ''): ?>
        <div class="error-box"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="post" action="login.php">
        <div class="field">
            <label for="username"><?= e(L('common.username')) ?></label>
            <input type="text" id="username" name="username" required autofocus
                   value="<?= e($_POST['username'] ?? '') ?>">
        </div>
        <div class="field">
            <label for="password"><?= e(L('common.password')) ?></label>
            <input type="password" id="password" name="password" required>
        </div>
        <button type="submit" class="btn"><?= e(L('common.login')) ?></button>
    </form>

    <?php if ($regAllowed): ?>
    <p class="login-hint">
        <?= e(L('login.no_account')) ?><br>
        <a href="register.php"><strong><?= e(L('login.register_now')) ?></strong></a>
    </p>
    <?php endif; ?>
    <?php if (!$firstLoginDone): ?>
    <p class="login-hint">
        <?= e(L('login.default_account')) ?><br>
        <?= e(L('common.username')) ?> <strong>admin</strong> &middot; <?= e(L('common.password')) ?> <strong>admin</strong>
    </p>
    <?php endif; ?>
</div>

</body>
</html>