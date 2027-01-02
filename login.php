<?php
/**
 * Login-Seite - Nachbau der Anmeldung von Gramps Web.
 * Unterstuetzt optional TOTP-Zwei-Faktor, Login-Historie und Sitzungen.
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
$step = 'password';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_GET['cancel'])) {
    unset($_SESSION['2fa_user_id'], $_SESSION['2fa_started']);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_GET['expired'])) {
    $error = L('login.session_expired');
}

// Registrierungs-Link nur wenn neue Registrierungen erlaubt sind
// (standardmaessig deaktiviert).
$firstLoginDone = setting_get('first_login_done') === '1';
$regAllowed     = setting_get('allow_registration', '0') === '1';
$mailEnabled    = setting_get('mail_enabled', '0') === '1';

/** Nach erfolgreicher Authentifizierung (Passwort + ggf. 2FA) anmelden. */
$finishLogin = static function (array $row, string $plainPassword) use ($firstLoginDone): void {
    security_ensure_schema();
    $mustChange = !empty($row['must_change_password']);
    if (!$mustChange && (string)$row['username'] === 'admin' && $plainPassword === 'admin') {
        db()->prepare('UPDATE users SET must_change_password = 1 WHERE id = ?')
            ->execute([(int)$row['id']]);
        $mustChange = true;
    }
    session_regenerate_id(true);
    unset($_SESSION['2fa_user_id'], $_SESSION['2fa_started']);
    $_SESSION['user_id'] = (int)$row['id'];
    try {
        $token = security_session_start(db(), (int)$row['id']);
        $_SESSION['gw_session_token'] = $token;
    } catch (Throwable $e) {
        $_SESSION['gw_session_token'] = '';
    }
    if (!$firstLoginDone) {
        setting_set('first_login_done', '1');
    }
    header('Location: ' . ($mustChange ? 'password.php' : 'index.php'));
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? 'login');

    if ($action === 'verify_2fa') {
        $step = '2fa';
        $pendingId = (int)($_SESSION['2fa_user_id'] ?? 0);
        $started = (int)($_SESSION['2fa_started'] ?? 0);
        if ($pendingId <= 0 || ($started > 0 && $started < time() - 600)) {
            unset($_SESSION['2fa_user_id'], $_SESSION['2fa_started']);
            $step = 'password';
            $error = L('login.error_2fa_expired');
        } else {
            security_ensure_schema();
            $st = db()->prepare('SELECT * FROM users WHERE id = ?');
            $st->execute([$pendingId]);
            $row = $st->fetch();
            $username = $row ? (string)$row['username'] : '';
            $ip = client_ip();
            if (!$row || empty($row['totp_enabled'])) {
                unset($_SESSION['2fa_user_id'], $_SESSION['2fa_started']);
                $step = 'password';
                $error = L('login.error_2fa_expired');
            } else {
                $wait = login_throttle_check($ip, $username);
                if ($wait !== null) {
                    http_response_code(429);
                    $mins = max(1, (int)ceil($wait / 60));
                    $error = $mins <= 1
                        ? L('login.error_throttled_one')
                        : L('login.error_throttled', (string)$mins);
                } else {
                    $code = trim((string)($_POST['totp_code'] ?? ''));
                    $ok = false;
                    if (preg_match('/^\d{6,8}$/', $code)) {
                        $ok = security_totp_verify((string)$row['totp_secret'], $code);
                    } elseif (preg_match('/^[A-Za-z0-9-]{6,16}$/', $code)) {
                        $ok = security_recovery_consume(db(), (int)$row['id'], $code);
                    }
                    if ($ok) {
                        login_throttle_reset($ip, $username);
                        security_record_login(db(), (int)$row['id'], $username, true);
                        $finishLogin($row, '');
                    }
                    login_throttle_fail($ip, $username);
                    security_record_login(db(), (int)$row['id'], $username, false);
                    $error = L('login.error_2fa');
                }
            }
        }
    } else {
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
                security_ensure_schema();
                $stmt = db()->prepare('SELECT * FROM users WHERE username = ?');
                $stmt->execute([$username]);
                $row = $stmt->fetch();

                if ($row && password_verify($password, $row['password_hash'])) {
                    if (empty($row['must_change_password']) && $username === 'admin' && $password === 'admin') {
                        db()->prepare('UPDATE users SET must_change_password = 1 WHERE id = ?')
                            ->execute([(int)$row['id']]);
                        $row['must_change_password'] = 1;
                    }
                    if (!empty($row['totp_enabled'])) {
                        // Erster Faktor ok, jetzt TOTP/Recovery-Code abfragen.
                        $_SESSION['2fa_user_id'] = (int)$row['id'];
                        $_SESSION['2fa_started'] = time();
                        $step = '2fa';
                    } else {
                        login_throttle_reset($ip, $username);
                        security_record_login(db(), (int)$row['id'], $username, true);
                        $finishLogin($row, $password);
                    }
                } else {
                    login_throttle_fail($ip, $username);
                    security_record_login(db(), $row ? (int)$row['id'] : null, $username, false);
                    $error = L('login.error_invalid');
                }
            }
        }
    }
}

// Beim erneuten Aufruf (GET) nach 2FA-Pending: Schritt anzeigen, sofern ein
// gueltiger Pending-Benutzer in der Session liegt.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' && !empty($_SESSION['2fa_user_id'])) {
    $step = '2fa';
}
$pendingName = '';
if ($step === '2fa' && !empty($_SESSION['2fa_user_id'])) {
    try {
        $st = db()->prepare('SELECT username FROM users WHERE id = ?');
        $st->execute([(int)$_SESSION['2fa_user_id']]);
        $pendingName = (string)($st->fetchColumn() ?: '');
    } catch (Throwable $e) {
        $pendingName = '';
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

    <?php if ($step === '2fa'): ?>
        <p class="login-hint u-margin-top-0">
            <?= e($pendingName !== ''
                ? L('login.twofa_prompt_user', $pendingName)
                : L('login.twofa_prompt')) ?>
        </p>
        <form method="post" action="login.php">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="verify_2fa">
            <div class="field">
                <label for="totp_code"><?= e(L('login.twofa_code')) ?></label>
                <input type="text" id="totp_code" name="totp_code" required autofocus
                       autocomplete="one-time-code" inputmode="text" spellcheck="false">
            </div>
            <button type="submit" class="btn"><?= e(L('login.twofa_verify')) ?></button>
        </form>
        <p class="login-hint">
            <?= e(L('login.twofa_recovery_hint')) ?><br>
            <a href="login.php?cancel=1"><?= e(L('common.cancel')) ?></a>
        </p>
    <?php else: ?>
        <form method="post" action="login.php">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="login">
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
        <p class="login-hint">
            <a href="forgot_password.php"><?= e(L('login.forgot_password')) ?></a>
        </p>
    <?php endif; ?>

    <?php if ($regAllowed): ?>
    <p class="login-hint">
        <?= e(L('login.no_account')) ?><br>
        <a href="register.php"><strong><?= e(L('login.register_now')) ?></strong></a>
    </p>
    <?php endif; ?>
    <p class="login-hint u-margin-bottom-0 app-version"><?= e(app_version_label()) ?></p>
</div>

</body>
</html>
