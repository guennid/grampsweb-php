<?php
/**
 * Kontosicherheit: E-Mail-Adresse, TOTP-Zwei-Faktor, aktive Sitzungen
 * und Login-Historie.
 */
require_once __DIR__ . '/includes/functions.php';
require_login();

$pdo = db();
security_ensure_schema();
$u = current_user();
$uid = (int)$u['id'];
$isAdmin = ($u['role'] ?? '') === 'admin';
$filters = $_GET;

$msg = (string)($_GET['msg'] ?? '');
$flash = '';
$flashError = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'save_email') {
            $email = trim((string)($_POST['email'] ?? ''));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $flashError = L('security.err_email');
            } else {
                $pdo->prepare('UPDATE users SET email = ? WHERE id = ?')->execute([$email !== '' ? $email : null, $uid]);
                header('Location: security.php?msg=email');
                exit;
            }
        } elseif ($action === 'start_2fa') {
            if (!empty($u['totp_enabled'])) {
                $flashError = L('security.err_2fa_already');
            } else {
                $_SESSION['totp_setup_secret'] = security_totp_secret();
                header('Location: security.php?setup=1');
                exit;
            }
        } elseif ($action === 'cancel_2fa') {
            unset($_SESSION['totp_setup_secret']);
            header('Location: security.php?msg=2fa_cancel');
            exit;
        } elseif ($action === 'enable_2fa') {
            $secret = (string)($_SESSION['totp_setup_secret'] ?? '');
            $code = trim((string)($_POST['totp_code'] ?? ''));
            if ($secret === '') {
                $flashError = L('security.err_2fa_expired');
            } elseif (!security_totp_verify($secret, $code)) {
                $flashError = L('security.err_2fa_code');
            } else {
                $codes = security_recovery_codes_generate();
                $pdo->prepare('UPDATE users SET totp_secret = ?, totp_enabled = 1, totp_recovery = ? WHERE id = ?')
                    ->execute([$secret, security_recovery_store($codes), $uid]);
                unset($_SESSION['totp_setup_secret']);
                $_SESSION['totp_new_recovery'] = $codes;
                header('Location: security.php?msg=2fa_on&recovery=1');
                exit;
            }
        } elseif ($action === 'disable_2fa') {
            $pass = (string)($_POST['current_password'] ?? '');
            $st = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
            $st->execute([$uid]);
            $hash = (string)$st->fetchColumn();
            if (!password_verify($pass, $hash)) {
                $flashError = L('pw.err_current');
            } else {
                $pdo->prepare('UPDATE users SET totp_secret = NULL, totp_enabled = 0, totp_recovery = NULL WHERE id = ?')
                    ->execute([$uid]);
                unset($_SESSION['totp_setup_secret']);
                header('Location: security.php?msg=2fa_off');
                exit;
            }
        } elseif ($action === 'revoke_session') {
            $sid = (int)($_POST['session_id'] ?? 0);
            $token = (string)($_SESSION['gw_session_token'] ?? '');
            $ownsCurrent = false;
            if ($sid > 0) {
                $st = $pdo->prepare('SELECT token_hash FROM user_sessions WHERE id = ? AND user_id = ? AND revoked_at IS NULL');
                $st->execute([$sid, $uid]);
                $th = $st->fetchColumn();
                if ($th !== false && $token !== '' && hash_equals((string)$th, hash('sha256', $token))) {
                    $ownsCurrent = true;
                }
                security_session_revoke_id($pdo, $sid, $uid);
            }
            if ($ownsCurrent) {
                header('Location: logout.php');
                exit;
            }
            header('Location: security.php?msg=session_revoked');
            exit;
        } elseif ($action === 'revoke_others') {
            $token = (string)($_SESSION['gw_session_token'] ?? '');
            security_sessions_revoke_all($pdo, $uid, $token);
            header('Location: security.php?msg=sessions_revoked');
            exit;
        }
    } catch (Throwable $e) {
        $flashError = L('security.err_generic', $e->getMessage());
    }
}

if ($msg === 'email') {
    $flash = L('security.email_saved');
} elseif ($msg === '2fa_on') {
    $flash = L('security.msg_2fa_on');
} elseif ($msg === '2fa_off') {
    $flash = L('security.msg_2fa_off');
} elseif ($msg === '2fa_cancel') {
    $flash = L('security.msg_2fa_cancel');
} elseif ($msg === 'session_revoked') {
    $flash = L('security.msg_session_revoked');
} elseif ($msg === 'sessions_revoked') {
    $flash = L('security.msg_sessions_revoked');
}

$totpEnabled = !empty($u['totp_enabled']);
$showSetup = isset($_GET['setup']) && !empty($_SESSION['totp_setup_secret']) && !$totpEnabled;
$setupSecret = $showSetup ? (string)$_SESSION['totp_setup_secret'] : '';
$setupUri = $setupSecret !== '' ? security_totp_uri((string)$u['username'], $setupSecret) : '';
$newRecovery = $_SESSION['totp_new_recovery'] ?? [];
unset($_SESSION['totp_new_recovery']);
if (!is_array($newRecovery)) {
    $newRecovery = [];
}
$groupSecret = $setupSecret !== '' ? trim(chunk_split($setupSecret, 4, ' ')) : '';

$sessions = security_user_sessions($pdo, $uid);
$currentToken = (string)($_SESSION['gw_session_token'] ?? '');
$currentHash = $currentToken !== '' ? hash('sha256', $currentToken) : '';
$showAllHistory = $isAdmin && (($_GET['all'] ?? '') === '1');
$history = security_login_history($pdo, $showAllHistory ? null : $uid, $showAllHistory ? 100 : 30);

$page_title = L('security.title');
$active = '';
include __DIR__ . '/includes/header.php';
?>
<div class="card">
    <h2 class="u-margin-0-0-4px u-font-size-18px">&#128274; <?= e(L('security.title')) ?></h2>
    <p class="u-margin-0 u-font-size-13px u-color-text-dim"><?= e(L('security.intro')) ?></p>
</div>

<?php if ($flash !== ''): ?>
    <div class="success-box u-margin-bottom-12px"><?= e($flash) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
    <div class="error-box u-margin-bottom-12px"><?= e($flashError) ?></div>
<?php endif; ?>

<?php if ($newRecovery): ?>
<div class="card u-border-color-e6b800 u-background-fffbe6">
    <h3 class="u-margin-top-0"><?= e(L('security.recovery_heading')) ?></h3>
    <p class="u-font-size-13px"><?= e(L('security.recovery_hint')) ?></p>
    <div class="u-display-grid u-grid-cols-2 u-gap-8px u-max-width-420px">
        <?php foreach ($newRecovery as $rc): ?>
            <code class="u-padding-6px-8px u-background-fff"><?= e((string)$rc) ?></code>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<div class="grid">
    <div>
        <div class="card">
            <h3 class="u-margin-top-0">&#9993; <?= e(L('security.email_heading')) ?></h3>
            <p class="u-margin-0-0-10px u-font-size-13px u-color-text-dim"><?= e(L('security.email_hint')) ?></p>
            <form method="post" action="security.php" class="u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-end u-margin-0">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="save_email">
                <label class="u-display-flex u-flex-direction-column u-gap-4px u-font-size-13px">
                    <?= e(L('security.email_label')) ?>
                    <input type="email" name="email" value="<?= e((string)($u['email'] ?? '')) ?>"
                           class="u-padding-6px-8px u-border-1px-solid-border u-border-radius-8px u-min-width-240px"
                           autocomplete="email">
                </label>
                <button type="submit" class="btn btn-sm"><?= e(L('common.save')) ?></button>
            </form>
        </div>

        <div class="card">
            <h3 class="u-margin-top-0">&#128241; <?= e(L('security.twofa_heading')) ?></h3>
            <p class="u-margin-0-0-10px u-font-size-13px u-color-text-dim"><?= e(L('security.twofa_hint')) ?></p>
            <?php if ($totpEnabled): ?>
                <p class="u-margin-0-0-10px">
                    <span class="stat-pill stat-ok"><?= e(L('security.twofa_active')) ?></span>
                </p>
                <form method="post" action="security.php" class="u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-end u-margin-0"
                      data-confirm="<?= e(L('security.confirm_disable_2fa')) ?>">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="disable_2fa">
                    <label class="u-display-flex u-flex-direction-column u-gap-4px u-font-size-13px">
                        <?= e(L('pw.current')) ?>
                        <input type="password" name="current_password" required autocomplete="current-password"
                               class="u-padding-6px-8px u-border-1px-solid-border u-border-radius-8px">
                    </label>
                    <button type="submit" class="btn btn-sm btn-danger"><?= e(L('security.twofa_disable')) ?></button>
                </form>
            <?php elseif ($showSetup): ?>
                <p class="u-margin-0-0-8px u-font-size-13px"><?= e(L('security.twofa_setup_intro')) ?></p>
                <p class="u-margin-0-0-4px u-font-size-12px u-color-text-dim"><?= e(L('security.twofa_secret_label')) ?></p>
                <p class="u-margin-0-0-8px"><code class="u-font-size-16px u-letter-spacing-1px"><?= e($groupSecret) ?></code></p>
                <p class="u-margin-0-0-10px u-font-size-12px u-color-text-dim u-word-break-all">
                    <?= e(L('security.twofa_uri_label')) ?>: <code><?= e($setupUri) ?></code>
                </p>
                <form method="post" action="security.php" class="u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-end u-margin-0-0-8px">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="enable_2fa">
                    <label class="u-display-flex u-flex-direction-column u-gap-4px u-font-size-13px">
                        <?= e(L('login.twofa_code')) ?>
                        <input type="text" name="totp_code" required inputmode="numeric" autocomplete="one-time-code"
                               class="u-padding-6px-8px u-border-1px-solid-border u-border-radius-8px u-max-width-160px">
                    </label>
                    <button type="submit" class="btn btn-sm"><?= e(L('security.twofa_enable')) ?></button>
                </form>
                <form method="post" action="security.php" class="u-margin-0">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="cancel_2fa">
                    <button type="submit" class="btn btn-sm btn-outline"><?= e(L('common.cancel')) ?></button>
                </form>
            <?php else: ?>
                <p class="u-margin-0-0-10px">
                    <span class="stat-pill stat-warn"><?= e(L('security.twofa_inactive')) ?></span>
                </p>
                <form method="post" action="security.php" class="u-margin-0">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="start_2fa">
                    <button type="submit" class="btn btn-sm"><?= e(L('security.twofa_start')) ?></button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <div>
        <div class="card">
            <h3 class="u-margin-top-0">&#128187; <?= e(L('security.sessions_heading')) ?></h3>
            <p class="u-margin-0-0-10px u-font-size-13px u-color-text-dim"><?= e(L('security.sessions_hint')) ?></p>
            <?php if (!$sessions): ?>
                <p class="u-margin-0 u-color-text-dim u-font-size-13px"><?= e(L('security.sessions_empty')) ?></p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="data">
                        <thead><tr>
                            <th><?= e(L('security.col_device')) ?></th>
                            <th><?= e(L('security.col_ip')) ?></th>
                            <th><?= e(L('security.col_last_seen')) ?></th>
                            <th></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($sessions as $s):
                            $isCurrent = $currentHash !== '' && hash_equals((string)$s['token_hash'], $currentHash);
                        ?>
                            <tr>
                                <td>
                                    <span class="u-font-size-12px u-word-break-all"><?= e(mb_strimwidth((string)($s['user_agent'] ?: '–'), 0, 80, '…')) ?></span>
                                    <?php if ($isCurrent): ?>
                                        <br><span class="stat-pill stat-ok"><?= e(L('security.session_current')) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="mono"><?= e((string)($s['ip'] ?: '–')) ?></td>
                                <td class="u-white-space-nowrap"><?= e(fmt_datetime((string)$s['last_seen_at'])) ?></td>
                                <td>
                                    <form method="post" action="security.php" class="u-margin-0"
                                          data-confirm="<?= e($isCurrent ? L('security.confirm_revoke_current') : L('security.confirm_revoke')) ?>">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="action" value="revoke_session">
                                        <input type="hidden" name="session_id" value="<?= (int)$s['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline"><?= e($isCurrent ? L('common.logout') : L('security.revoke')) ?></button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if (count($sessions) > 1): ?>
                    <form method="post" action="security.php" class="u-margin-10px-0-0"
                          data-confirm="<?= e(L('security.confirm_revoke_others')) ?>">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="revoke_others">
                        <button type="submit" class="btn btn-sm btn-danger"><?= e(L('security.revoke_others')) ?></button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </div>

        <div class="card">
            <div class="u-display-flex u-flex-wrap-wrap u-align-items-center u-justify-content-space-between u-gap-8px u-margin-bottom-8px">
                <h3 class="u-margin-0">&#128220; <?= e(L('security.history_heading')) ?></h3>
                <?php if ($isAdmin): ?>
                    <a class="btn btn-sm btn-outline" href="security.php?<?= $showAllHistory ? '' : 'all=1' ?>">
                        <?= e($showAllHistory ? L('security.history_only_me') : L('security.history_all')) ?>
                    </a>
                <?php endif; ?>
            </div>
            <?php if (!$history): ?>
                <p class="u-margin-0 u-color-text-dim u-font-size-13px"><?= e(L('security.history_empty')) ?></p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="data">
                        <thead><tr>
                            <th><?= e(L('security.col_time')) ?></th>
                            <?php if ($showAllHistory): ?><th><?= e(L('common.username')) ?></th><?php endif; ?>
                            <th><?= e(L('security.col_status')) ?></th>
                            <th><?= e(L('security.col_ip')) ?></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($history as $h): ?>
                            <tr>
                                <td class="u-white-space-nowrap"><?= e(fmt_datetime((string)$h['created_at'])) ?></td>
                                <?php if ($showAllHistory): ?><td><?= e((string)$h['username']) ?></td><?php endif; ?>
                                <td>
                                    <?php if (!empty($h['success'])): ?>
                                        <span class="stat-pill stat-ok"><?= e(L('security.login_ok')) ?></span>
                                    <?php else: ?>
                                        <span class="stat-pill stat-bad"><?= e(L('security.login_failed')) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="mono"><?= e((string)($h['ip'] ?: '–')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
