<?php
/**
 * Gefuehrter Restore-Assistent (nur Administratoren):
 *  1. Backup waehlen, ggf. Passwort eingeben, Integritaet pruefen
 *  2. Bestandteile waehlen (Datenbank, Medien, Konfiguration) und bestaetigen
 *  3. Ergebnis anzeigen
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/backup_lib.php';
require_login();
if ((current_user()['role'] ?? '') !== 'admin') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo L('backup.err_forbidden');
    exit;
}

$backups = backup_list();
$step = 1;
$flashError = '';
$result = null;
$ctx = $_SESSION['restore_ctx'] ?? null;
if (!is_array($ctx)) {
    $ctx = null;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_GET['cancel'])) {
    unset($_SESSION['restore_ctx']);
    header('Location: restore.php');
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'cancel') {
        unset($_SESSION['restore_ctx']);
        header('Location: restore.php');
        exit;
    }

    if ($action === 'check') {
        $file = basename((string)($_POST['file'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $path = backup_resolve_path($file);
        if ($path === null) {
            $flashError = L('backup.err_not_found');
        } else {
            $verify = backup_verify_archive($path, false, $password);
            if (empty($verify['ok'])) {
                $flashError = L('restore.check_failed', implode('; ', (array)($verify['errors'] ?? [])));
            } else {
                $_SESSION['restore_ctx'] = [
                    'file' => $file,
                    'password' => $password,
                    'verify' => $verify,
                    'checked_at' => time(),
                ];
                header('Location: restore.php?step=2');
                exit;
            }
        }
    }

    if ($action === 'restore') {
        if ($ctx === null || (string)($_POST['file'] ?? '') !== (string)$ctx['file']) {
            $flashError = L('restore.err_ctx');
        } elseif (empty($_POST['confirm'])) {
            $flashError = L('restore.err_confirm');
        } else {
            $parts = [];
            foreach (['database', 'media', 'config'] as $p) {
                if (!empty($_POST['parts'][$p])) {
                    $parts[] = $p;
                }
            }
            if (!$parts) {
                $flashError = L('restore.err_parts');
            } else {
                @set_time_limit(0);
                try {
                    if (!empty($_POST['safety_backup'])) {
                        $safety = backup_create(db(), 'manual', '');
                        if (empty($safety['ok'])) {
                            throw new RuntimeException(L('restore.err_safety', (string)($safety['error'] ?? '?')));
                        }
                    }
                    $result = backup_restore_archive((string)$ctx['file'], (string)$ctx['password'], $parts, db());
                    unset($_SESSION['restore_ctx']);
                    $ctx = null;
                    $step = 3;
                } catch (Throwable $e) {
                    $flashError = $e->getMessage();
                }
            }
        }
    }
}

if ($ctx !== null && $step !== 3) {
    $step = 2;
}
if ($ctx !== null && (time() - (int)$ctx['checked_at']) > 1800) {
    unset($_SESSION['restore_ctx']);
    $ctx = null;
    $step = 1;
    $flashError = L('restore.err_expired');
}

$page_title = L('restore.title');
$active = 'admin';
include __DIR__ . '/includes/header.php';
?>
<div class="card">
    <h2 class="u-margin-0-0-4px u-font-size-18px">&#8635; <?= e(L('restore.title')) ?></h2>
    <p class="u-margin-0 u-font-size-13px u-color-text-dim"><?= e(L('restore.intro')) ?></p>
    <p class="u-margin-8px-0-0 u-font-size-12px u-color-text-dim">
        <a href="admin.php?section=system#backups">&larr; <?= e(L('restore.back_to_backups')) ?></a>
    </p>
</div>

<?php if ($flashError !== ''): ?>
    <div class="error-box u-margin-bottom-12px"><?= e($flashError) ?></div>
<?php endif; ?>

<?php if ($step === 1): ?>
<div class="card">
    <h3 class="u-margin-top-0"><?= e(L('restore.step1_heading')) ?></h3>
    <p class="u-font-size-13px u-color-text-dim"><?= e(L('restore.step1_intro')) ?></p>
    <?php if (!$backups): ?>
        <p class="u-color-text-dim"><?= e(L('sys.backup_list_none')) ?></p>
    <?php else: ?>
        <form method="post" action="restore.php">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="check">
            <div class="u-margin-bottom-10px">
                <label class="u-display-flex u-flex-direction-column u-gap-4px u-font-size-13px">
                    <?= e(L('restore.select_backup')) ?>
                    <select name="file" required class="u-padding-6px-8px u-border-1px-solid-border u-border-radius-8px u-font-inherit u-max-width-520px">
                        <?php foreach ($backups as $b): ?>
                            <?php $enc = !empty($b['encrypted']) || substr((string)$b['name'], -5) === '.gbak'; ?>
                            <option value="<?= e((string)$b['name']) ?>">
                                <?= e((string)$b['name']) ?> &middot; <?= e(monitoring_format_bytes((int)$b['size'])) ?> &middot;
                                <?= e(fmt_datetime((string)$b['created_at'])) ?><?= $enc ? ' 🔒' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>
            <div class="u-margin-bottom-12px">
                <label class="u-display-flex u-flex-direction-column u-gap-4px u-font-size-13px u-max-width-320px">
                    <?= e(L('restore.password_label')) ?>
                    <input type="password" name="password" autocomplete="off"
                           placeholder="<?= e(L('restore.password_placeholder')) ?>"
                           class="u-padding-6px-8px u-border-1px-solid-border u-border-radius-8px">
                </label>
            </div>
            <button type="submit" class="btn">&#128269; <?= e(L('restore.check_btn')) ?></button>
        </form>
    <?php endif; ?>
</div>
<?php elseif ($step === 2 && $ctx !== null):
    $ver = is_array($ctx['verify'] ?? null) ? $ctx['verify'] : [];
?>
<div class="card">
    <h3 class="u-margin-top-0"><?= e(L('restore.step2_heading')) ?></h3>
    <p class="u-margin-0-0-10px u-font-size-13px">
        <span class="stat-pill stat-ok"><?= e(L('restore.verify_ok')) ?></span>
        <strong class="u-margin-left-6px"><?= e((string)$ctx['file']) ?></strong>
    </p>
    <p class="u-margin-0-0-12px u-font-size-13px u-color-text-dim">
        <?= e(L('restore.verify_summary',
            (string)(int)($ver['tables'] ?? 0),
            (string)(int)($ver['media'] ?? 0),
            (string)(int)($ver['config'] ?? 0))) ?>
    </p>
    <div class="error-box u-margin-bottom-12px"><?= e(L('restore.warning')) ?></div>
    <form method="post" action="restore.php">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="restore">
        <input type="hidden" name="file" value="<?= e((string)$ctx['file']) ?>">
        <fieldset class="u-margin-0-0-12px u-padding-10px u-border-1px-solid-border u-border-radius-8px">
            <legend class="u-font-weight-600"><?= e(L('restore.parts_heading')) ?></legend>
            <label class="u-display-flex u-align-items-center u-gap-8px u-margin-bottom-6px">
                <input type="checkbox" name="parts[database]" value="1" checked>
                <?= e(L('restore.part_database')) ?>
            </label>
            <label class="u-display-flex u-align-items-center u-gap-8px u-margin-bottom-6px">
                <input type="checkbox" name="parts[media]" value="1" checked>
                <?= e(L('restore.part_media')) ?>
            </label>
            <label class="u-display-flex u-align-items-center u-gap-8px">
                <input type="checkbox" name="parts[config]" value="1">
                <?= e(L('restore.part_config')) ?>
            </label>
        </fieldset>
        <p class="u-margin-0-0-10px u-font-size-13px">
            <label class="u-display-flex u-align-items-center u-gap-8px">
                <input type="checkbox" name="safety_backup" value="1" checked>
                <?= e(L('restore.safety_backup')) ?>
            </label>
        </p>
        <p class="u-margin-0-0-12px u-font-size-13px">
            <label class="u-display-flex u-align-items-center u-gap-8px">
                <input type="checkbox" name="confirm" value="1" required>
                <?= e(L('restore.confirm_label')) ?>
            </label>
        </p>
        <button type="submit" class="btn btn-danger">&#8635; <?= e(L('restore.restore_btn')) ?></button>
    </form>
    <form method="post" action="restore.php" class="u-margin-8px-0-0">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="cancel">
        <button type="submit" class="btn btn-sm btn-ghost"><?= e(L('restore.back')) ?></button>
    </form>
</div>
<?php elseif ($step === 3 && is_array($result)): ?>
<div class="card">
    <h3 class="u-margin-top-0"><?= e(L('restore.step3_heading')) ?></h3>
    <?php if (!empty($result['ok'])): ?>
        <div class="success-box u-margin-bottom-12px"><?= e(L('restore.done')) ?></div>
        <ul>
            <li><?= e(L('restore.result_database', (string)(int)($result['database']['tables'] ?? 0), (string)(int)($result['database']['statements'] ?? 0))) ?></li>
            <li><?= e(L('restore.result_media', (string)(int)($result['media'] ?? 0))) ?></li>
            <li><?= e(L('restore.result_config', (string)(int)($result['config'] ?? 0))) ?></li>
        </ul>
        <p class="u-font-size-13px u-color-text-dim"><?= e(L('restore.relogin_hint')) ?></p>
        <p><a class="btn" href="admin.php?section=system"><?= e(L('restore.to_system')) ?></a></p>
    <?php else: ?>
        <div class="error-box u-margin-bottom-12px">
            <?= e(L('restore.failed', implode('; ', (array)($result['errors'] ?? [])))) ?>
        </div>
        <p><a class="btn btn-outline" href="restore.php"><?= e(L('restore.back')) ?></a></p>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
