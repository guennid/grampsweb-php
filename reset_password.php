<?php
/**
 * Passwort zuruecksetzen mit Einmal-Token aus der Passwort-vergessen-Mail.
 */
require_once __DIR__ . '/includes/functions.php';
start_session();

$done = isset($_GET['done']);
$error = '';
$uid = (int)($_POST['uid'] ?? $_GET['uid'] ?? 0);
$token = (string)($_POST['token'] ?? $_GET['token'] ?? '');
$valid = false;
if (!$done) {
    try {
        $valid = password_reset_find(db(), $uid, $token) !== null;
    } catch (Throwable $e) {
        $valid = false;
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !$done) {
    csrf_check();
    $pass1 = (string)($_POST['password'] ?? '');
    $pass2 = (string)($_POST['password2'] ?? '');
    if (!$valid) {
        $error = L('reset.err_invalid');
    } else {
        $st = db()->prepare('SELECT username FROM users WHERE id = ?');
        $st->execute([$uid]);
        $username = (string)($st->fetchColumn() ?: '');
        if ($username === '') {
            $error = L('reset.err_invalid');
        } elseif ($pass1 === '' || $pass2 === '') {
            $error = L('pw.err_empty');
        } elseif ($pass1 !== $pass2) {
            $error = L('pw.err_mismatch');
        } elseif (($errs = password_policy_errors($pass1, $username)) !== []) {
            $error = implode(' ', $errs);
        } else {
            try {
                if (password_reset_consume(db(), $uid, $token, password_hash($pass1, PASSWORD_DEFAULT))) {
                    header('Location: reset_password.php?done=1');
                    exit;
                }
                $error = L('reset.err_invalid');
            } catch (Throwable $e) {
                $error = L('reset.err_failed');
            }
        }
    }
}
$pwPolicy = password_policy_settings();
$pwRules = password_policy_rules($pwPolicy);
?>
<!DOCTYPE html>
<html lang="<?= e(current_lang()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(L('reset.title')) ?> &middot; <?= e(SITE_NAME) ?></title>
<link rel="stylesheet" href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/assets/css/style.css') ?>">
<link rel="stylesheet" href="assets/css/utilities.css?v=<?= filemtime(__DIR__ . '/assets/css/utilities.css') ?>">
</head>
<body class="login-body">
<div class="login-card">
    <div class="logo-big">&#128274;</div>
    <h1><?= e(L('reset.title')) ?></h1>
    <p class="sub"><?= e(L('reset.subtitle')) ?></p>

    <?php if ($error !== ''): ?>
        <div class="error-box"><?= e($error) ?></div>
    <?php endif; ?>

    <?php if ($done): ?>
        <div class="success-box"><?= e(L('reset.done')) ?></div>
        <p class="login-hint"><a href="login.php"><strong><?= e(L('common.login')) ?></strong></a></p>
    <?php elseif (!$valid): ?>
        <div class="error-box"><?= e(L('reset.err_invalid')) ?></div>
        <p class="login-hint"><a href="forgot_password.php"><?= e(L('forgot.title')) ?></a></p>
    <?php else: ?>
        <form method="post" action="reset_password.php" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="uid" value="<?= (int)$uid ?>">
            <input type="hidden" name="token" value="<?= e($token) ?>">
            <div class="field">
                <label for="password"><?= e(L('pw.new')) ?></label>
                <input type="password" id="password" name="password" required
                       minlength="<?= (int)$pwPolicy['min_length'] ?>" autocomplete="new-password">
            </div>
            <div class="field">
                <label for="password2"><?= e(L('pw.repeat')) ?></label>
                <input type="password" id="password2" name="password2" required
                       minlength="<?= (int)$pwPolicy['min_length'] ?>" autocomplete="new-password">
            </div>
            <p class="login-hint u-margin-top-0">
                <strong><?= e(L('pw.rules_heading')) ?></strong><br>
                <?= e(implode(' &middot; ', $pwRules)) ?>
            </p>
            <button type="submit" class="btn"><?= e(L('reset.submit')) ?></button>
        </form>
    <?php endif; ?>
    <p class="login-hint"><a href="login.php">&larr; <?= e(L('register.back_to_login')) ?></a></p>
</div>
</body>
</html>
