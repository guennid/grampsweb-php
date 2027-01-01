<?php
/**
 * Login-Seite - Nachbau der Anmeldung von Gramps Web.
 */
require_once __DIR__ . '/includes/functions.php';
start_session();

// Bereits angemeldet? -> direkt zur Startseite (bzw. Passwortwechsel)
if (is_logged_in()) {
    $u = current_user();
    header('Location: ' . (!empty($u['must_change_password']) ? 'password.php' : 'index.php'));
    exit;
}

$error = '';

// Registrierungs-Link nur wenn neue Registrierungen erlaubt sind
// (standardmaessig deaktiviert).
$firstLoginDone = setting_get('first_login_done') === '1';
$regAllowed     = setting_get('allow_registration', '0') === '1';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $ip       = client_ip();

    if ($username === '' || $password === '') {
        $error = L('login.error_empty');
    } else {
        // Login-Bremse: zu viele Fehlversuche -> voruebergehend gesperrt
        $wait = login_throttle_check($ip, $username);
        if ($wait !== null) {
            http_response_code(429);
            $mins  = max(1, (int)ceil($wait / 60));
            $error = $mins <= 1
                ? L('login.error_throttled_one')
                : L('login.error_throttled', (string)$mins);
        } else {
            users_ensure_security_schema();
            $stmt = db()->prepare('SELECT id, password_hash, must_change_password FROM users WHERE username = ?');
            $stmt->execute([$username]);
            $row = $stmt->fetch();

            if ($row && password_verify($password, $row['password_hash'])) {
                // Altbestand: Konto mit dem Standardpasswort admin/admin
                // muss das Passwort sofort nach der Anmeldung aendern.
                $mustChange = !empty($row['must_change_password'])
                    || ($username === 'admin' && $password === 'admin');
                if ($mustChange && empty($row['must_change_password'])) {
                    db()->prepare('UPDATE users SET must_change_password = 1 WHERE id = ?')
                        ->execute([(int)$row['id']]);
                }
                login_throttle_reset($ip, $username);
                session_regenerate_id(true);
                $_SESSION['user_id'] = (int)$row['id'];
                // Erster Login nach der Installation: Admin-Hinweis ab jetzt aus
                if (!$firstLoginDone) {
                    setting_set('first_login_done', '1');
                }
                header('Location: ' . ($mustChange ? 'password.php' : 'index.php'));
                exit;
            }
            login_throttle_fail($ip, $username);
            $error = L('login.error_invalid');
        }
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
<link rel="stylesheet" href="assets/css/utilities.css?v=<?= filemtime(__DIR__ . '/assets/css/utilities.css') ?>">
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
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <div class="field">
            <label for="username"><?= e(L('common.username')) ?></label>
            <input type="text" id="username" name="username" required autofocus
                   autocomplete="username"
                   value="<?= e($_POST['username'] ?? '') ?>">
        </div>
        <div class="field">
            <label for="password"><?= e(L('common.password')) ?></label>
            <input type="password" id="password" name="password" required
                   autocomplete="current-password">
        </div>
        <button type="submit" class="btn"><?= e(L('common.login')) ?></button>
    </form>

    <?php if ($regAllowed): ?>
    <p class="login-hint">
        <?= e(L('login.no_account')) ?><br>
        <a href="register.php"><strong><?= e(L('login.register_now')) ?></strong></a>
    </p>
    <?php endif; ?>
</div>

</body>
</html>
