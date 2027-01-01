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
       . '<p style="margin:0;color:var(--text-dim)">' . e(L('users.no_access_hint'))
       . ' <a href="index.php">' . e(L('users.back_home')) . '</a></p></div>';
    include __DIR__ . '/includes/footer.php';
    exit;
}

$section = (string)($_GET['section'] ?? 'einstellungen');
if ($section === 'sprache') { $section = 'einstellungen'; } // Alt-Link abfangen
if (!in_array($section, ['einstellungen', 'benutzer', 'system'], true)) {
    $section = 'einstellungen';
}

$me    = (int)current_user()['id'];
$roles = [
    'admin'  => ['label' => L('users.role_admin'),  'desc' => L('users.role_admin_desc')],
    'editor' => ['label' => L('users.role_editor'), 'desc' => L('users.role_editor_desc')],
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

    // -------- Systemstatus / Fehlerlog --------
    if ($section === 'system' && $action === 'clear_errors') {
        try {
            app_errors_ensure_schema(db());
            db()->exec('DELETE FROM app_errors');
            $flash = L('sys.log_cleared');
        } catch (Throwable $t) {
            $flashError = L('sys.log_clear_error', $t->getMessage());
        }
    }

    // -------- Benutzerverwaltung --------
    if ($section === 'benutzer') {
        $uid = (int)($_POST['user_id'] ?? 0);

        // Neuen Benutzer anlegen
        if ($action === 'create') {
            $username = trim((string)($_POST['username'] ?? ''));
            $display  = trim((string)($_POST['display_name'] ?? ''));
            $pass     = (string)($_POST['password'] ?? '');
            $role     = (string)($_POST['role'] ?? 'guest');
            if (!preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $username)) {
                $flashError = L('users.err_username');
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
                        'INSERT INTO users (username, password_hash, display_name, role, must_change_password) VALUES (?, ?, ?, ?, 1)'
                    )->execute([$username, password_hash($pass, PASSWORD_DEFAULT), $display !== '' ? $display : $username, $role]);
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
                db()->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$role, $uid]);
                $flash = L('users.role_updated');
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
                db()->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
                $flash = L('users.deleted');
            }
        }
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

$page_title = L('admin.title');
$active     = 'admin';
include __DIR__ . '/includes/header.php';
?>

<!-- ---------- Reiter ---------- -->
<div style="display:flex;gap:8px;margin:0 0 16px">
    <a class="btn <?= $section === 'einstellungen' ? '' : 'btn-outline' ?>"
       href="admin.php?section=einstellungen"><?= e(L('admin.tab_settings')) ?></a>
    <a class="btn <?= $section === 'benutzer' ? '' : 'btn-outline' ?>"
       href="admin.php?section=benutzer"><?= e(L('admin.tab_users')) ?></a>
    <a class="btn <?= $section === 'system' ? '' : 'btn-outline' ?>"
       href="admin.php?section=system"><?= e(L('admin.tab_system')) ?></a>
</div>

<?php if ($flash !== ''): ?>
    <div class="success-box" style="margin-bottom:12px"><?= e($flash) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
    <div class="error-box" style="margin-bottom:12px"><?= e($flashError) ?></div>
<?php endif; ?>

<?php if ($section === 'einstellungen'): ?>
    <!-- ---------- Website-Einstellungen ---------- -->
    <div class="card">
        <h3 style="margin-top:0"><?= e(L('admin.settings_heading')) ?></h3>
        <form method="post" action="admin.php?section=einstellungen">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="settings">

            <!-- Option 1: Standardsprache -->
            <div style="margin-bottom:18px">
                <strong><?= e(L('admin.default_lang_heading')) ?></strong>
                <p style="margin:4px 0 8px;font-size:13px;color:var(--text-dim)"><?= e(L('admin.default_lang_hint')) ?></p>
                <div style="display:flex;align-items:center;gap:8px">
                    <img id="admin-flag" src="<?= $curDefaultFlag !== '' ? 'assets/img/flags/' . e($curDefaultFlag) : '' ?>"
                         width="32" height="21" alt=""
                         onerror="this.style.display='none'"
                         style="border:1px solid rgba(0,0,0,.25);border-radius:2px">
                    <select name="default_lang" style="padding:8px"
                            onchange="var i=document.getElementById('admin-flag'),f={'de':'de','en':'gb'};i.src='assets/img/flags/'+(f[this.value]||this.value)+'.svg';i.style.display='';">
                        <?php foreach (lang_available() as $code => $name): ?>
                            <option value="<?= e($code) ?>"<?= $code === $curDefault ? ' selected' : '' ?>><?= e($name) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <!-- Option 2: max. Dateigroesse fuer Bild-Upload -->
            <div style="margin-bottom:18px">
                <strong><?= e(L('admin.max_image_heading')) ?></strong>
                <p style="margin:4px 0 8px;font-size:13px;color:var(--text-dim)"><?= e(L('admin.max_image_hint')) ?></p>
                <div style="display:flex;align-items:center;gap:8px">
                    <input type="number" name="max_image_mb" value="<?= (int)$curImgMb ?>"
                           min="1" max="500" step="1" required
                           style="padding:8px;width:110px">
                    <span>MB</span>
                </div>
            </div>

            <!-- Option 3: max. Dateigroesse fuer Import -->
            <div style="margin-bottom:18px">
                <strong><?= e(L('admin.max_import_heading')) ?></strong>
                <p style="margin:4px 0 8px;font-size:13px;color:var(--text-dim)"><?= e(L('admin.max_import_hint')) ?></p>
                <div style="display:flex;align-items:center;gap:8px">
                    <input type="number" name="max_import_mb" value="<?= (int)$curImpMb ?>"
                           min="1" max="500" step="1" required
                           style="padding:8px;width:110px">
                    <span>MB</span>
                </div>
            </div>

            <!-- Option 4: Neue Registrierungen erlauben -->
            <div style="margin-bottom:18px">
                <label style="display:flex;align-items:center;gap:8px;font-weight:600">
                    <input type="checkbox" name="allow_registration" value="1" <?= $curRegAllowed ? 'checked' : '' ?>>
                    <?= e(L('admin.allow_registration_heading')) ?>
                </label>
                <p style="margin:4px 0 0;font-size:13px;color:var(--text-dim)"><?= e(L('admin.allow_registration_hint')) ?></p>
            </div>

            <!-- Option 5: Passwortvorgaben -->
            <div style="margin-bottom:18px;padding-top:16px;border-top:1px solid var(--border)">
                <strong><?= e(L('admin.pw_heading')) ?></strong>
                <p style="margin:4px 0 10px;font-size:13px;color:var(--text-dim)"><?= e(L('admin.pw_hint')) ?></p>

                <div style="display:flex;align-items:center;gap:8px;margin-bottom:10px">
                    <label for="pw_min_length"><?= e(L('admin.pw_min_length')) ?></label>
                    <input type="number" id="pw_min_length" name="pw_min_length" value="<?= (int)$pwPolicy['min_length'] ?>"
                           min="8" max="128" step="1" required
                           style="padding:8px;width:110px">
                </div>

                <div style="display:flex;flex-direction:column;gap:8px">
                    <label style="display:flex;align-items:center;gap:8px">
                        <input type="checkbox" name="pw_require_upper" value="1" <?= $pwPolicy['require_upper'] ? 'checked' : '' ?>>
                        <?= e(L('admin.pw_require_upper')) ?>
                    </label>
                    <label style="display:flex;align-items:center;gap:8px">
                        <input type="checkbox" name="pw_require_lower" value="1" <?= $pwPolicy['require_lower'] ? 'checked' : '' ?>>
                        <?= e(L('admin.pw_require_lower')) ?>
                    </label>
                    <label style="display:flex;align-items:center;gap:8px">
                        <input type="checkbox" name="pw_require_digit" value="1" <?= $pwPolicy['require_digit'] ? 'checked' : '' ?>>
                        <?= e(L('admin.pw_require_digit')) ?>
                    </label>
                    <label style="display:flex;align-items:center;gap:8px">
                        <input type="checkbox" name="pw_require_special" value="1" <?= $pwPolicy['require_special'] ? 'checked' : '' ?>>
                        <?= e(L('admin.pw_require_special')) ?>
                    </label>
                    <label style="display:flex;align-items:center;gap:8px">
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
<?php else: ?>
    <?php include __DIR__ . '/includes/system_status.php'; ?>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>