<?php
/**
 * Administration (nur fuer Administratoren):
 *  - section=einstellungen (Standard): Standardsprache, Upload- und Import-Groessen
 *  - section=benutzer: Benutzerverwaltung
 *  - section=system: Systemstatus, Monitoring und Fehlerlog
 */
require_once __DIR__ . '/includes/functions.php';
require_login();

if ((current_user()['role'] ?? '') !== 'admin') {
    http_response_code(403);
    $page_title = L('users.no_access');
    $active     = '';
    include __DIR__ . '/includes/header.php';
    echo '<div class="card"><h3>' . e(L('users.no_access')) . '</h3>'
       . '<p class="u-margin-0 u-color-text-dim">' . e(L('users.no_access_hint'))
       . ' <a href="index.php">' . e(L('users.back_home')) . '</a></p></div>';
    include __DIR__ . '/includes/footer.php';
    exit;
}

$section = (string)($_GET['section'] ?? 'einstellungen');
if ($section === 'sprache') { $section = 'einstellungen'; } // Alt-Link abfangen
if (!in_array($section, ['einstellungen', 'benutzer', 'freigaben', 'sprachen', 'system', 'mail'], true)) {
    $section = 'einstellungen';
}
share_ensure_schema();
security_ensure_schema();

$me    = (int)current_user()['id'];
$roles = [
    'admin'  => ['label' => L('users.role_admin'),  'desc' => L('users.role_admin_desc')],
    'editor' => ['label' => L('users.role_editor'), 'desc' => L('users.role_editor_desc')],
    'viewer' => ['label' => L('users.role_viewer'), 'desc' => L('users.role_viewer_desc')],
    'guest'  => ['label' => L('users.role_guest'),  'desc' => L('users.role_guest_desc')],
];

$flash      = '';
$flashError = '';

function last_admin_id(): int
{
    return (int)(db()->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    // -------- Einstellungen speichern (Sprache, Groessen, Passwortvorgaben) --------
    if ($action === 'settings' && $section === 'einstellungen') {
        $l     = (string)($_POST['default_lang'] ?? '');
        $imgMb = (int)($_POST['max_image_mb'] ?? 0);
        $impMb = (int)($_POST['max_import_mb'] ?? 0);
        $pwMin = (int)($_POST['pw_min_length'] ?? 0);

        $errs = [];
        if (!isset(lang_available()[$l])) {
            $errs[] = L('admin.err_lang');
        }
        if ($imgMb < 1 || $imgMb > 500) {
            $errs[] = L('admin.err_max_image');
        }
        if ($impMb < 1 || $impMb > 500) {
            $errs[] = L('admin.err_max_import');
        }
        if ($pwMin < 8 || $pwMin > 128) {
            $errs[] = L('admin.err_pw_min');
        }
        if ($errs !== []) {
            $flashError = implode(' ', $errs);
        } else {
            setting_set('default_lang', $l);
            setting_set('max_image_mb', (string)$imgMb);
            setting_set('max_import_mb', (string)$impMb);
            setting_set('allow_registration', isset($_POST['allow_registration']) ? '1' : '0');
            setting_set('pw_min_length', (string)$pwMin);
            setting_set('pw_require_upper', isset($_POST['pw_require_upper']) ? '1' : '0');
            setting_set('pw_require_lower', isset($_POST['pw_require_lower']) ? '1' : '0');
            setting_set('pw_require_digit', isset($_POST['pw_require_digit']) ? '1' : '0');
            setting_set('pw_require_special', isset($_POST['pw_require_special']) ? '1' : '0');
            setting_set('pw_forbid_username', isset($_POST['pw_forbid_username']) ? '1' : '0');
            $flash = L('admin.settings_saved');
        }
    }

    // -------- Systemstatus / Fehlerlog / Medien-Waisen --------
    if ($section === 'system' && $action === 'clear_errors') {
        try {
            app_errors_ensure_schema(db());
            db()->exec('DELETE FROM app_errors');
            $flash = L('sys.log_cleared');
        } catch (Throwable $t) {
            $flashError = L('sys.log_clear_error', $t->getMessage());
        }
    }
    if ($section === 'system' && $action === 'cleanup_orphans') {
        try {
            $backup = !empty($_POST['backup']);
            $res = monitoring_cleanup_media_orphans(db(), $backup);
            if (!empty($res['errors'])) {
                $flashError = L('sys.orphans_cleanup_err', implode('; ', $res['errors']));
            } elseif ((int)$res['moved'] > 0) {
                $flash = L('sys.orphans_cleanup_moved', (string)$res['moved'], (string)($res['backup_dir'] ?? ''));
            } elseif ((int)$res['deleted'] > 0) {
                $flash = L('sys.orphans_cleanup_deleted', (string)$res['deleted'], monitoring_format_bytes((int)$res['bytes']));
            } else {
                $flash = L('sys.orphans_cleanup_none');
            }
        } catch (Throwable $t) {
            $flashError = L('sys.orphans_cleanup_err', $t->getMessage());
        }
    }

    // -------- Backups und Housekeeping --------
    if ($section === 'system' && in_array($action, ['backup_create', 'backup_verify', 'backup_delete', 'housekeeping_run', 'maintenance_settings'], true)) {
        require_once __DIR__ . '/includes/backup_lib.php';
        try {
            if ($action === 'backup_create') {
                $backupPw = (string)($_POST['backup_password'] ?? '');
                $backupPw2 = (string)($_POST['backup_password2'] ?? '');
                if ($backupPw !== $backupPw2) {
                    throw new RuntimeException(L('backup.err_password_mismatch'));
                }
                if ($backupPw !== '' && strlen($backupPw) < 8) {
                    throw new RuntimeException(L('backup.err_password_short'));
                }
                $res = backup_create(db(), 'manual', $backupPw);
                if (empty($res['ok'])) {
                    throw new RuntimeException((string)($res['error'] ?? '?'));
                }
                $verifyOk = !empty($res['verify']['ok']);
                $vLabel = $verifyOk ? L('sys.backup_verify_ok') : L('sys.backup_verify_bad');
                $args = [
                    (string)$res['file'],
                    monitoring_format_bytes((int)$res['size']),
                    (string)(int)($res['summary']['table_count'] ?? 0),
                    (string)(int)($res['summary']['media_count'] ?? 0),
                    $vLabel,
                ];
                if ((int)$res['removed'] > 0) {
                    $args[] = (string)(int)$res['removed'];
                    $flash = L('sys.backup_created_rotated', ...$args);
                } else {
                    $flash = L('sys.backup_created', ...$args);
                }
            } elseif ($action === 'backup_verify') {
                $file = (string)($_POST['file'] ?? '');
                $res = backup_verify_archive($file, true, (string)($_POST['backup_password'] ?? ''));
                if (!empty($res['ok'])) {
                    $flash = L('sys.backup_verify_flash_ok', basename($file),
                        (string)(int)$res['tables'], (string)(int)$res['media'], (string)(int)$res['config']);
                } else {
                    $flashError = L('sys.backup_verify_flash_err', basename($file),
                        implode('; ', (array)$res['errors']));
                }
            } elseif ($action === 'backup_delete') {
                $res = backup_delete((string)($_POST['file'] ?? ''));
                if (empty($res['ok'])) {
                    throw new RuntimeException((string)($res['error'] ?? '?'));
                }
                $flash = L('sys.backup_deleted', (string)$res['file']);
            } elseif ($action === 'housekeeping_run') {
                $res = housekeeping_run(db());
                if (empty($res['ok'])) {
                    $errs = (array)($res['errors'] ?? []);
                    if ($errs === []) {
                        $errs = [(string)($res['error'] ?? '?')];
                    }
                    $flashError = L('sys.backup_hk_error', implode('; ', $errs));
                } else {
                    $flash = L('sys.backup_hk_done',
                        (string)(int)$res['login_attempts'], (string)(int)$res['import_jobs'], (string)(int)$res['changes']);
                }
            } elseif ($action === 'maintenance_settings') {
                $keep = (int)($_POST['backup_keep'] ?? 0);
                $hkLogin = (int)($_POST['housekeeping_login_days'] ?? 0);
                $hkJobs = (int)($_POST['housekeeping_jobs_days'] ?? 0);
                $hkChanges = (int)($_POST['housekeeping_changes_days'] ?? 0);
                $errs = [];
                if ($keep < 1 || $keep > 60) { $errs[] = L('sys.backup_err_keep'); }
                if ($hkLogin < 1 || $hkLogin > 3650) { $errs[] = L('sys.backup_err_days'); }
                if ($hkJobs < 1 || $hkJobs > 3650) { $errs[] = L('sys.backup_err_days'); }
                if ($hkChanges < 1 || $hkChanges > 3650) { $errs[] = L('sys.backup_err_days'); }
                if ($errs !== []) {
                    $flashError = L('sys.backup_settings_err', implode(' ', array_unique($errs)));
                } else {
                    setting_set('maintenance_auto', isset($_POST['maintenance_auto']) ? '1' : '0');
                    setting_set('backup_keep', (string)$keep);
                    setting_set('housekeeping_login_days', (string)$hkLogin);
                    setting_set('housekeeping_jobs_days', (string)$hkJobs);
                    setting_set('housekeeping_changes_days', (string)$hkChanges);
                    $flash = L('sys.backup_settings_saved');
                }
            }
        } catch (Throwable $t) {
            $flashError = L('sys.backup_create_error', $t->getMessage());
        }
    }

    // -------- E-Mail/SMTP und Warteschlange --------
    if ($section === 'mail') {
        require_once __DIR__ . '/includes/mail_lib.php';
        require_once __DIR__ . '/includes/tasks_lib.php';
        try {
            if ($action === 'mail_settings') {
                $enabled = isset($_POST['mail_enabled']) ? '1' : '0';
                $host = trim((string)($_POST['smtp_host'] ?? ''));
                $port = (int)($_POST['smtp_port'] ?? 587);
                $user = trim((string)($_POST['smtp_user'] ?? ''));
                $pass = (string)($_POST['smtp_pass'] ?? '');
                $secure = (string)($_POST['smtp_secure'] ?? 'tls');
                $from = trim((string)($_POST['mail_from'] ?? ''));
                $fromName = trim((string)($_POST['mail_from_name'] ?? ''));
                $errs = [];
                if (!in_array($secure, ['none', 'tls', 'ssl'], true)) { $secure = 'tls'; }
                if ($port < 1 || $port > 65535) { $errs[] = L('mail.err_port'); }
                if ($enabled === '1') {
                    if ($host === '') { $errs[] = L('mail.err_host'); }
                    if ($from === '' || !filter_var($from, FILTER_VALIDATE_EMAIL)) { $errs[] = L('mail.err_from'); }
                } elseif ($from !== '' && !filter_var($from, FILTER_VALIDATE_EMAIL)) {
                    $errs[] = L('mail.err_from');
                }
                if ($errs) {
                    $flashError = implode(' ', $errs);
                } else {
                    setting_set('mail_enabled', $enabled);
                    setting_set('smtp_host', $host);
                    setting_set('smtp_port', (string)$port);
                    setting_set('smtp_user', $user);
                    if ($pass !== '') { setting_set('smtp_pass', $pass); }
                    if (!empty($_POST['smtp_pass_clear'])) { setting_set('smtp_pass', ''); }
                    setting_set('smtp_secure', $secure);
                    setting_set('mail_from', $from);
                    setting_set('mail_from_name', $fromName);
                    setting_set('task_reminders', isset($_POST['task_reminders']) ? '1' : '0');
                    $flash = L('mail.settings_saved');
                }
            } elseif ($action === 'mail_test') {
                $to = trim((string)($_POST['test_to'] ?? ''));
                if (!mail_valid_email($to)) {
                    $flashError = L('mail.err_address');
                } else {
                    $res = mail_smtp_send(mail_config(), $to, L('mail.test_subject', SITE_NAME), L('mail.test_body', SITE_NAME));
                    if (!empty($res['ok'])) {
                        $flash = L('mail.test_ok', $to);
                    } else {
                        $flashError = L('mail.test_failed', (string)($res['error'] ?? '?'));
                    }
                }
            } elseif ($action === 'mail_process') {
                $res = mail_process_queue(db(), 30);
                if ($res['error'] !== '') {
                    $flashError = $res['error'];
                } else {
                    $flash = L('mail.process_done', (string)(int)$res['sent'], (string)(int)$res['failed'], (string)(int)$res['queued']);
                }
            } elseif ($action === 'mail_requeue') {
                $n = db()->exec("UPDATE mail_queue SET status = 'queued', attempts = 0, error = NULL WHERE status = 'failed'");
                $flash = L('mail.requeued', (string)(int)$n);
            } elseif ($action === 'task_reminders_run') {
                $n = tasks_send_reminders(db(), 3);
                $flash = L('mail.reminders_done', (string)(int)$n);
            }
        } catch (Throwable $t) {
            $flashError = L('mail.err_generic', $t->getMessage());
        }
    }

    // -------- Benutzerverwaltung --------
    if ($section === 'benutzer') {
        $uid = (int)($_POST['user_id'] ?? 0);

        // Neuen Benutzer anlegen
        if ($action === 'create') {
            $username = trim((string)($_POST['username'] ?? ''));
            $display  = trim((string)($_POST['display_name'] ?? ''));
            $emailNew = trim((string)($_POST['email'] ?? ''));
            $pass     = (string)($_POST['password'] ?? '');
            $role     = (string)($_POST['role'] ?? 'guest');
            if (!preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $username)) {
                $flashError = L('users.err_username');
            } elseif ($emailNew !== '' && !filter_var($emailNew, FILTER_VALIDATE_EMAIL)) {
                $flashError = L('users.err_email');
            } elseif (($pwErrs = password_policy_errors($pass, $username)) !== []) {
                $flashError = implode(' ', $pwErrs);
            } elseif (!isset($roles[$role])) {
                $flashError = L('users.err_role');
            } else {
                $st = db()->prepare('SELECT 1 FROM users WHERE username = ?');
                $st->execute([$username]);
                if ($st->fetchColumn()) {
                    $flashError = L('users.err_username_taken');
                } else {
                    db()->prepare(
                        'INSERT INTO users (username, password_hash, display_name, email, role, must_change_password) VALUES (?, ?, ?, ?, ?, 1)'
                    )->execute([$username, password_hash($pass, PASSWORD_DEFAULT), $display !== '' ? $display : $username, $emailNew !== '' ? $emailNew : null, $role]);
                    $flash = L('users.created', $username) . ' ' . L('users.must_change_set');
                }
            }
        }

        // Rolle aendern
        if ($action === 'role' && $uid > 0) {
            $role = (string)($_POST['role'] ?? '');
            if (!isset($roles[$role])) {
                $flashError = L('users.err_role');
            } elseif ($uid === $me) {
                $flashError = L('users.err_own_role');
            } elseif ($role !== 'admin' && last_admin_id() === $uid) {
                $flashError = L('users.err_last_admin_role');
            } else {
                $oldSt = db()->prepare('SELECT role, username, display_name, email FROM users WHERE id = ?');
                $oldSt->execute([$uid]);
                $oldUser = $oldSt->fetch(PDO::FETCH_ASSOC) ?: [];
                db()->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$role, $uid]);
                if (($oldUser['role'] ?? '') === 'guest' && $role !== 'guest' && !empty($oldUser['email'])) {
                    try {
                        require_once __DIR__ . '/includes/mail_lib.php';
                        if (mail_config()['enabled']) {
                            mail_queue_add(db(), (string)$oldUser['email'], L('mail.account_approved_subject', SITE_NAME),
                                L('mail.account_approved_body', (string)($oldUser['display_name'] ?: $oldUser['username']), SITE_NAME, $roles[$role]['label']), 'account_approved');
                        }
                    } catch (Throwable $e) {
                        // Benachrichtigung ist optional
                    }
                }
                $flash = L('users.role_updated');
            }
        }

        // E-Mail-Adresse
        if ($action === 'email' && $uid > 0) {
            $emailVal = trim((string)($_POST['email'] ?? ''));
            if ($emailVal !== '' && !filter_var($emailVal, FILTER_VALIDATE_EMAIL)) {
                $flashError = L('users.err_email');
            } else {
                db()->prepare('UPDATE users SET email = ? WHERE id = ?')->execute([$emailVal !== '' ? $emailVal : null, $uid]);
                $flash = L('users.email_updated');
            }
        }

        // Anzeigename
        if ($action === 'display' && $uid > 0) {
            $display = trim((string)($_POST['display_name'] ?? ''));
            if ($display === '' || mb_strlen($display) > 100) {
                $flashError = L('users.err_display');
            } else {
                db()->prepare('UPDATE users SET display_name = ? WHERE id = ?')->execute([$display, $uid]);
                $flash = L('users.display_updated');
            }
        }

        // Kennwort zuruecksetzen
        if ($action === 'password' && $uid > 0) {
            $pass = (string)($_POST['password'] ?? '');
            $st   = db()->prepare('SELECT username FROM users WHERE id = ?');
            $st->execute([$uid]);
            $targetName = (string)($st->fetchColumn() ?: '');
            if ($targetName === '') {
                $flashError = L('users.err_username');
            } elseif (($pwErrs = password_policy_errors($pass, $targetName)) !== []) {
                $flashError = implode(' ', $pwErrs);
            } else {
                // Fremde Konten muessen das vom Admin vergebene Passwort bei
                // der naechsten Anmeldung aendern; beim eigenen Konto nicht.
                $mustChange = ($uid === $me) ? 0 : 1;
                db()->prepare('UPDATE users SET password_hash = ?, must_change_password = ?, password_changed_at = NOW() WHERE id = ?')
                    ->execute([password_hash($pass, PASSWORD_DEFAULT), $mustChange, $uid]);
                try {
                    if ($uid !== $me) {
                        security_sessions_revoke_all(db(), $uid, '');
                    } elseif (!empty($_SESSION['gw_session_token'])) {
                        security_sessions_revoke_all(db(), $uid, (string)$_SESSION['gw_session_token']);
                    }
                } catch (Throwable $e) {
                    // Sitzungen sind optional
                }
                $flash = L('users.password_reset') . ($mustChange ? ' ' . L('users.must_change_set') : '');
            }
        }

        // Benutzer löschen
        if ($action === 'delete' && $uid > 0) {
            if ($uid === $me) {
                $flashError = L('users.err_own_delete');
            } elseif (last_admin_id() === $uid && (int)db()->query("SELECT COUNT(*) c FROM users WHERE role='admin'")->fetch()['c'] <= 1) {
                $flashError = L('users.err_last_admin_delete');
            } else {
                try {
                    security_sessions_revoke_all(db(), $uid, '');
                    db()->prepare('DELETE FROM user_sessions WHERE user_id = ?')->execute([$uid]);
                    db()->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([$uid]);
                } catch (Throwable $e) {
                    // optionale Sicherheitstabellen
                }
                db()->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
                $flash = L('users.deleted');
            }
        }
    }

    // -------- Oeffentliche Lese-Links (Freigaben) --------
    if ($section === 'freigaben') {
        if ($action === 'create_share') {
            $label    = trim((string)($_POST['label'] ?? ''));
            $expRaw   = trim((string)($_POST['expires_at'] ?? ''));
            $dt       = DateTime::createFromFormat('Y-m-d\TH:i', $expRaw);
            if ($dt === false) {
                $dt = DateTime::createFromFormat('Y-m-d H:i:s', $expRaw);
            }
            if (mb_strlen($label) > 100) {
                $label = mb_substr($label, 0, 100);
            }
            if ($label === '') {
                $label = L('share.default_label');
            }
            if ($dt === false) {
                $flashError = L('share.err_expiry');
            } else {
                $exp = $dt->format('Y-m-d H:i:s');
                if ($exp <= date('Y-m-d H:i:s')) {
                    $flashError = L('share.err_expiry_past');
                } else {
                    $token = bin2hex(random_bytes(32));
                    try {
                        db()->prepare(
                            'INSERT INTO share_links (token_hash, label, expires_at, created_by)
                             VALUES (?, ?, ?, ?)'
                        )->execute([share_token_hash($token), $label, $exp, $me]);
                        $createdShareUrl = app_base_url() . '/share.php?t=' . $token;
                        $flash = L('share.created', $label);
                    } catch (Throwable $ex) {
                        $flashError = L('share.err_create');
                    }
                }
            }
        } elseif ($action === 'revoke_share') {
            $sid = (int)($_POST['share_id'] ?? 0);
            if ($sid > 0) {
                db()->prepare('UPDATE share_links SET revoked_at = NOW() WHERE id = ? AND revoked_at IS NULL')
                    ->execute([$sid]);
                $flash = L('share.revoked_ok');
            }
        } elseif ($action === 'delete_share') {
            $sid = (int)($_POST['share_id'] ?? 0);
            if ($sid > 0) {
                db()->prepare('DELETE FROM share_links WHERE id = ?')->execute([$sid]);
                $flash = L('share.deleted_ok');
            }
        }
    }
}

$createdShareUrl = $createdShareUrl ?? '';

// Optionaler naechtlicher Backup-/Housekeeping-Lauf (ohne Cron: einmal pro Tag
// beim ersten Admin-Aufruf; per Cron siehe backup_cron.php).
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    require_once __DIR__ . '/includes/backup_lib.php';
    try {
        backup_schedule_maybe(db());
    } catch (Throwable $t) {
        // Automatik darf den Admin-Aufruf nie blockieren
    }
    try {
        require_once __DIR__ . '/includes/mail_lib.php';
        require_once __DIR__ . '/includes/tasks_lib.php';
        if (mail_config()['enabled'] && (int)setting_get('mail_queue_last_run', '0') < time() - 120) {
            setting_set('mail_queue_last_run', (string)time());
            mail_process_queue(db(), 10);
        }
        if (setting_get('task_reminders', '0') === '1' && setting_get('task_reminders_last', '') !== date('Y-m-d')) {
            setting_set('task_reminders_last', date('Y-m-d'));
            tasks_send_reminders(db(), 3);
        }
    } catch (Throwable $t) {
        // Mail-Automatik darf den Admin-Aufruf nie blockieren
    }
}

// aktuelle Website-Standardsprache
$curDefault = setting_get('default_lang', 'de');
if (!isset(lang_available()[$curDefault])) {
    $curDefault = current_lang();
}
$curDefaultFlag = lang_flag_file($curDefault);

// aktuelle Groessen-Grenzen (mit sinnvollen Fallbacks)
$curImgMb = (int)setting_get('max_image_mb', '8');
if ($curImgMb < 1 || $curImgMb > 500) { $curImgMb = 8; }
$curImpMb = (int)setting_get('max_import_mb', '50');
if ($curImpMb < 1 || $curImpMb > 500) { $curImpMb = 50; }

// Neue Registrierungen erlauben? (Default: nein)
$curRegAllowed = setting_get('allow_registration', '0') === '1';
$pwPolicy      = password_policy_settings();

$users = ($section === 'benutzer')
    ? db()->query('SELECT * FROM users ORDER BY role, username')->fetchAll()
    : [];
$shareLinks = ($section === 'freigaben')
    ? db()->query(
        'SELECT s.*, u.username, u.display_name
           FROM share_links s
           LEFT JOIN users u ON u.id = s.created_by
          ORDER BY s.created_at DESC, s.id DESC'
    )->fetchAll()
    : [];

$page_title = L('admin.title');
$active     = 'admin';
include __DIR__ . '/includes/header.php';
?>

<!-- ---------- Reiter ---------- -->
<div class="u-display-flex u-flex-wrap-wrap u-gap-8px u-margin-0-0-16px">
    <a class="btn <?= $section === 'einstellungen' ? '' : 'btn-outline' ?>"
       href="admin.php?section=einstellungen"><?= e(L('admin.tab_settings')) ?></a>
    <a class="btn <?= $section === 'benutzer' ? '' : 'btn-outline' ?>"
       href="admin.php?section=benutzer"><?= e(L('admin.tab_users')) ?></a>
    <a class="btn <?= $section === 'freigaben' ? '' : 'btn-outline' ?>"
       href="admin.php?section=freigaben"><?= e(L('admin.tab_shares')) ?></a>
    <a class="btn <?= $section === 'sprachen' ? '' : 'btn-outline' ?>"
       href="admin.php?section=sprachen"><?= e(L('admin.tab_languages')) ?></a>
    <a class="btn <?= $section === 'mail' ? '' : 'btn-outline' ?>"
       href="admin.php?section=mail"><?= e(L('admin.tab_mail')) ?></a>
    <a class="btn <?= $section === 'system' ? '' : 'btn-outline' ?>"
       href="admin.php?section=system"><?= e(L('admin.tab_system')) ?></a>
</div>

<?php if ($flash !== ''): ?>
    <div class="success-box u-margin-bottom-12px"><?= e($flash) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
    <div class="error-box u-margin-bottom-12px"><?= e($flashError) ?></div>
<?php endif; ?>

<?php if ($section === 'einstellungen'): ?>
    <!-- ---------- Website-Einstellungen ---------- -->
    <div class="card">
        <h3 class="u-margin-top-0"><?= e(L('admin.settings_heading')) ?></h3>
        <form method="post" action="admin.php?section=einstellungen">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="settings">

            <!-- Option 1: Standardsprache -->
            <div class="u-margin-bottom-18px">
                <strong><?= e(L('admin.default_lang_heading')) ?></strong>
                <p class="u-margin-4px-0-8px u-font-size-13px u-color-text-dim"><?= e(L('admin.default_lang_hint')) ?></p>
                <div class="u-display-flex u-align-items-center u-gap-8px">
                    <img class="u-border-1px-solid-rgba-0-0-0-25 u-border-radius-2px" id="admin-flag" src="<?= $curDefaultFlag !== '' ? 'assets/img/flags/' . e($curDefaultFlag) : '' ?>"
                         width="32" height="21" alt="" decoding="async"
                         data-hide-on-error="1"
                        >
                    <select class="u-padding-8px" name="default_lang"
                            data-lang-preview="1" data-flag="admin-flag">
                        <?php foreach (lang_available() as $code => $name): ?>
                            <option value="<?= e($code) ?>"<?= $code === $curDefault ? ' selected' : '' ?>><?= e($name) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <!-- Option 2: max. Dateigroesse fuer Bild-Upload -->
            <div class="u-margin-bottom-18px">
                <strong><?= e(L('admin.max_image_heading')) ?></strong>
                <p class="u-margin-4px-0-8px u-font-size-13px u-color-text-dim"><?= e(L('admin.max_image_hint')) ?></p>
                <div class="u-display-flex u-align-items-center u-gap-8px">
                    <input class="u-padding-8px u-width-110px" type="number" name="max_image_mb" value="<?= (int)$curImgMb ?>"
                           min="1" max="500" step="1" required
                          >
                    <span>MB</span>
                </div>
            </div>

            <!-- Option 3: max. Dateigroesse fuer Import -->
            <div class="u-margin-bottom-18px">
                <strong><?= e(L('admin.max_import_heading')) ?></strong>
                <p class="u-margin-4px-0-8px u-font-size-13px u-color-text-dim"><?= e(L('admin.max_import_hint')) ?></p>
                <div class="u-display-flex u-align-items-center u-gap-8px">
                    <input class="u-padding-8px u-width-110px" type="number" name="max_import_mb" value="<?= (int)$curImpMb ?>"
                           min="1" max="500" step="1" required
                          >
                    <span>MB</span>
                </div>
            </div>

            <!-- Option 4: Neue Registrierungen erlauben -->
            <div class="u-margin-bottom-18px">
                <label class="u-display-flex u-align-items-center u-gap-8px u-font-weight-600">
                    <input type="checkbox" name="allow_registration" value="1" <?= $curRegAllowed ? 'checked' : '' ?>>
                    <?= e(L('admin.allow_registration_heading')) ?>
                </label>
                <p class="u-margin-4px-0-0 u-font-size-13px u-color-text-dim"><?= e(L('admin.allow_registration_hint')) ?></p>
            </div>

            <!-- Option 5: Passwortvorgaben -->
            <div class="u-margin-bottom-18px u-padding-top-16px u-border-top-1px-solid-border">
                <strong><?= e(L('admin.pw_heading')) ?></strong>
                <p class="u-margin-4px-0-10px u-font-size-13px u-color-text-dim"><?= e(L('admin.pw_hint')) ?></p>

                <div class="u-display-flex u-align-items-center u-gap-8px u-margin-bottom-10px">
                    <label for="pw_min_length"><?= e(L('admin.pw_min_length')) ?></label>
                    <input class="u-padding-8px u-width-110px" type="number" id="pw_min_length" name="pw_min_length" value="<?= (int)$pwPolicy['min_length'] ?>"
                           min="8" max="128" step="1" required
                          >
                </div>

                <div class="u-display-flex u-flex-direction-column u-gap-8px">
                    <label class="u-display-flex u-align-items-center u-gap-8px">
                        <input type="checkbox" name="pw_require_upper" value="1" <?= $pwPolicy['require_upper'] ? 'checked' : '' ?>>
                        <?= e(L('admin.pw_require_upper')) ?>
                    </label>
                    <label class="u-display-flex u-align-items-center u-gap-8px">
                        <input type="checkbox" name="pw_require_lower" value="1" <?= $pwPolicy['require_lower'] ? 'checked' : '' ?>>
                        <?= e(L('admin.pw_require_lower')) ?>
                    </label>
                    <label class="u-display-flex u-align-items-center u-gap-8px">
                        <input type="checkbox" name="pw_require_digit" value="1" <?= $pwPolicy['require_digit'] ? 'checked' : '' ?>>
                        <?= e(L('admin.pw_require_digit')) ?>
                    </label>
                    <label class="u-display-flex u-align-items-center u-gap-8px">
                        <input type="checkbox" name="pw_require_special" value="1" <?= $pwPolicy['require_special'] ? 'checked' : '' ?>>
                        <?= e(L('admin.pw_require_special')) ?>
                    </label>
                    <label class="u-display-flex u-align-items-center u-gap-8px">
                        <input type="checkbox" name="pw_forbid_username" value="1" <?= $pwPolicy['forbid_username'] ? 'checked' : '' ?>>
                        <?= e(L('admin.pw_forbid_username')) ?>
                    </label>
                </div>
            </div>

            <button type="submit" class="btn"><?= e(L('common.save')) ?></button>
        </form>
    </div>

<?php elseif ($section === 'benutzer'): ?>
    <?php include __DIR__ . '/includes/users_page.php'; ?>
<?php elseif ($section === 'freigaben'): ?>
    <?php include __DIR__ . '/includes/share_page.php'; ?>
<?php elseif ($section === 'sprachen'): ?>
    <?php include __DIR__ . '/includes/lang_page.php'; ?>
<?php elseif ($section === 'mail'): ?>
    <?php include __DIR__ . '/includes/mail_page.php'; ?>
<?php else: ?>
    <?php include __DIR__ . '/includes/system_status.php'; ?>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>