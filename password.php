<?php
/**
 * Passwort aendern (fuer alle angemeldeten Benutzer).
 *
 * Konten mit gesetztem Flag "must_change_password" (z. B. das alte
 * Standardkonto admin/admin oder vom Admin angelegte/zurueckgesetzte
 * Passwoerter) werden von require_login() hierher umgeleitet und kommen
 * erst nach dem Setzen eines neuen Passworts wieder auf andere Seiten.
 */
require_once __DIR__ . '/includes/functions.php';
start_session();

if (!is_logged_in()) {
    header('Location: login.php');
    exit;
}

users_ensure_security_schema();
$u          = current_user();
$mustChange = !empty($u['must_change_password']);
$pwPolicy   = password_policy_settings();
$pwRules    = password_policy_rules($pwPolicy);

$error = '';
$flash = isset($_GET['changed']) ? L('pw.changed') : '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $flash      = '';
    $current    = (string)($_POST['current_password'] ?? '');
    $new        = (string)($_POST['new_password'] ?? '');
    $new2       = (string)($_POST['new_password2'] ?? '');

    $st = db()->prepare('SELECT password_hash FROM users WHERE id = ?');
    $st->execute([(int)$u['id']]);
    $hash = (string)$st->fetchColumn();

    if (!password_verify($current, $hash)) {
        $error = L('pw.err_current');
    } elseif ($new === '' || $new2 === '') {
        $error = L('pw.err_empty');
    } elseif ($new !== $new2) {
        $error = L('pw.err_mismatch');
    } elseif (password_verify($new, $hash)) {
        $error = L('pw.err_same');
    } else {
        $errs = password_policy_errors($new, (string)$u['username']);
        if ($errs !== []) {
            $error = implode(' ', $errs);
        } else {
            db()->prepare(
                'UPDATE users SET password_hash = ?, must_change_password = 0, password_changed_at = NOW() WHERE id = ?'
            )->execute([password_hash($new, PASSWORD_DEFAULT), (int)$u['id']]);
            try {
                security_sessions_revoke_all(db(), (int)$u['id'], (string)($_SESSION['gw_session_token'] ?? ''));
            } catch (Throwable $e) {
                // Sitzungswiderruf darf Passwortwechsel nicht blockieren
            }
            session_regenerate_id(true);
            header('Location: password.php?changed=1');
            exit;
        }
    }
}

$page_title = L('pw.change_title');
$active     = '';
include __DIR__ . '/includes/header.php';
?>

<div class="card pw-card">
    <h3><?= e(L('pw.change_heading')) ?></h3>

    <?php if ($mustChange && $error === '' && $flash === ''): ?>
        <div class="error-box u-margin-bottom-14px"><?= e(L('pw.must_change')) ?></div>
    <?php endif; ?>
    <?php if ($flash !== ''): ?>
        <div class="success-box u-margin-bottom-14px"><?= e($flash) ?></div>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
        <div class="error-box u-margin-bottom-14px"><?= e($error) ?></div>
    <?php endif; ?>

    <?php if ($flash !== '' && !$mustChange): ?>
        <p class="u-margin-0-0-16px">
            <a class="btn" href="index.php"><?= e(L('users.back_home')) ?></a>
        </p>
    <?php endif; ?>

    <p class="pw-intro"><?= e(L('pw.change_intro')) ?></p>

    <form method="post" action="password.php" class="pw-form" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <div class="pw-field">
            <label for="current_password"><?= e(L('pw.current')) ?></label>
            <input type="password" id="current_password" name="current_password" required
                   autocomplete="current-password">
        </div>
        <div class="pw-field">
            <label for="new_password"><?= e(L('pw.new')) ?></label>
            <input type="password" id="new_password" name="new_password" required
                   minlength="<?= (int)$pwPolicy['min_length'] ?>" autocomplete="new-password">
        </div>
        <div class="pw-field">
            <label for="new_password2"><?= e(L('pw.repeat')) ?></label>
            <input type="password" id="new_password2" name="new_password2" required
                   minlength="<?= (int)$pwPolicy['min_length'] ?>" autocomplete="new-password">
        </div>
        <div class="pw-rules">
            <strong><?= e(L('pw.rules_heading')) ?></strong>
            <ul>
                <?php foreach ($pwRules as $rule): ?>
                    <li><?= e($rule) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
        <div class="pw-actions">
            <button type="submit" class="btn"><?= e(L('pw.change_button')) ?></button>
        </div>
    </form>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
