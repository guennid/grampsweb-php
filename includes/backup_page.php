<?php
/**
 * Admin-Karte "Backups und Housekeeping" (wird in system_status.php eingebunden).
 * Backup-Erstellung, Housekeeping und Restore-Test laufen ausschliesslich per
 * Button (POST + CSRF); Downloads nur ueber backup_download.php (Admin/CSRF).
 */
require_once __DIR__ . '/backup_lib.php';

$backupDir = backup_ui_dir();
$backups = backup_list();
$backupAuto = setting_get('maintenance_auto', '0') === '1';
$backupKeep = backup_setting_int('backup_keep', 7, 1, 60);
$hkLoginDays = backup_setting_int('housekeeping_login_days', 30, 1, 3650);
$hkJobsDays = backup_setting_int('housekeeping_jobs_days', 90, 1, 3650);
$hkChangesDays = backup_setting_int('housekeeping_changes_days', 365, 1, 3650);
$lastAutoRun = setting_get('maintenance_last_auto_run', '');
$lastAutoError = setting_get('maintenance_last_auto_error', '');
$hkLastRun = setting_get('housekeeping_last_run', '');
$hkLastResult = json_decode(setting_get('housekeeping_last_result', ''), true);
if (!is_array($hkLastResult)) {
    $hkLastResult = null;
}
$lastBackup = $backups[0] ?? null;
$lastBackupLabel = $lastBackup !== null
    ? fmt_datetime((string)$lastBackup['created_at'], false) . ' (' . monitoring_format_bytes((int)$lastBackup['size']) . ')'
    : L('sys.backup_last_none');
?>
<div class="card" id="backups">
    <h3 class="u-margin-top-0">&#128190; <?= e(L('sys.backup_heading')) ?></h3>
    <p class="u-margin-0-0-10px u-font-size-13px u-color-text-dim"><?= e(L('sys.backup_intro')) ?></p>
    <p class="u-margin-0-0-4px u-font-size-13px">
        <?= e(L('sys.backup_last', $lastBackupLabel)) ?>
    </p>
    <p class="u-margin-0-0-12px u-font-size-12px u-color-text-dim">
        <?= e(L('sys.backup_last_auto', $lastAutoRun !== '' ? fmt_datetime($lastAutoRun) : L('sys.backup_auto_never'))) ?>
    </p>
    <?php if ($lastAutoError !== ''): ?>
        <div class="error-box u-margin-bottom-12px"><?= e(L('sys.backup_auto_error', $lastAutoError)) ?></div>
    <?php endif; ?>

    <div class="u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-center u-margin-0-0-14px">
        <form method="post" action="admin.php?section=system" class="u-margin-0">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="backup_create">
            <span class="u-display-flex u-flex-wrap-wrap u-gap-6px u-align-items-center">
                <input type="password" name="backup_password" placeholder="<?= e(L('sys.backup_password_placeholder')) ?>"
                       autocomplete="new-password" class="u-padding-6px-8px u-border-1px-solid-border u-border-radius-8px u-max-width-180px">
                <input type="password" name="backup_password2" placeholder="<?= e(L('sys.backup_password2_placeholder')) ?>"
                       autocomplete="new-password" class="u-padding-6px-8px u-border-1px-solid-border u-border-radius-8px u-max-width-180px">
            </span>
            <button type="submit" class="btn btn-sm">&#128190; <?= e(L('sys.backup_create_btn')) ?></button>
        </form>
        <a class="btn btn-sm btn-outline" href="restore.php">&#8635; <?= e(L('sys.backup_restore_link')) ?></a>
        <form method="post" action="admin.php?section=system" class="u-margin-0"
              data-confirm="<?= e(L('sys.backup_housekeeping_confirm')) ?>">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="housekeeping_run">
            <button type="submit" class="btn btn-sm btn-outline">&#129529; <?= e(L('sys.backup_housekeeping_btn')) ?></button>
        </form>
    </div>
    <p class="u-margin-0-0-4px u-font-size-12px u-color-text-dim"><?= e(L('sys.backup_create_hint')) ?></p>
    <p class="u-margin-0-0-14px u-font-size-12px u-color-text-dim"><?= e(L('sys.backup_housekeeping_hint')) ?></p>
    <?php if ($hkLastRun !== '' && $hkLastResult !== null): ?>
        <p class="u-margin-0-0-14px u-font-size-12px u-color-text-dim">
            <?= e(L('sys.backup_housekeeping_last',
                fmt_datetime($hkLastRun),
                (string)(int)($hkLastResult['login_attempts'] ?? 0),
                (string)(int)($hkLastResult['import_jobs'] ?? 0),
                (string)(int)($hkLastResult['changes'] ?? 0))) ?>
        </p>
    <?php else: ?>
        <p class="u-margin-0-0-14px u-font-size-12px u-color-text-dim"><?= e(L('sys.backup_housekeeping_none')) ?></p>
    <?php endif; ?>

    <h4 class="u-margin-10px-0-6px u-font-size-13px u-color-text-dim"><?= e(L('sys.backup_settings_heading')) ?></h4>
    <form method="post" action="admin.php?section=system" class="u-margin-0-0-16px">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="maintenance_settings">
        <div class="u-margin-bottom-10px">
            <label class="u-display-flex u-align-items-center u-gap-8px u-font-weight-600">
                <input type="checkbox" name="maintenance_auto" value="1" <?= $backupAuto ? 'checked' : '' ?>>
                <?= e(L('sys.backup_auto_label')) ?>
            </label>
            <p class="u-margin-4px-0-0 u-font-size-12px u-color-text-dim"><?= e(L('sys.backup_auto_hint')) ?></p>
        </div>
        <div class="u-display-flex u-flex-wrap-wrap u-gap-14px u-align-items-center u-margin-bottom-10px">
            <label class="u-display-flex u-align-items-center u-gap-6px u-font-size-13px">
                <?= e(L('sys.backup_keep')) ?>
                <input class="u-padding-6px u-width-90px" type="number" name="backup_keep" value="<?= (int)$backupKeep ?>"
                       min="1" max="60" step="1" required>
            </label>
            <label class="u-display-flex u-align-items-center u-gap-6px u-font-size-13px">
                <?= e(L('sys.backup_hk_login')) ?>
                <input class="u-padding-6px u-width-90px" type="number" name="housekeeping_login_days" value="<?= (int)$hkLoginDays ?>"
                       min="1" max="3650" step="1" required>
            </label>
            <label class="u-display-flex u-align-items-center u-gap-6px u-font-size-13px">
                <?= e(L('sys.backup_hk_jobs')) ?>
                <input class="u-padding-6px u-width-90px" type="number" name="housekeeping_jobs_days" value="<?= (int)$hkJobsDays ?>"
                       min="1" max="3650" step="1" required>
            </label>
            <label class="u-display-flex u-align-items-center u-gap-6px u-font-size-13px">
                <?= e(L('sys.backup_hk_changes')) ?>
                <input class="u-padding-6px u-width-90px" type="number" name="housekeeping_changes_days" value="<?= (int)$hkChangesDays ?>"
                       min="1" max="3650" step="1" required>
            </label>
        </div>
        <button type="submit" class="btn btn-sm btn-outline"><?= e(L('sys.backup_settings_save')) ?></button>
    </form>

    <h4 class="u-margin-10px-0-6px u-font-size-13px u-color-text-dim"><?= e(L('sys.backup_list_heading')) ?></h4>
    <?php if (!$backups): ?>
        <p class="u-margin-0 u-color-text-dim u-font-size-13px"><?= e(L('sys.backup_list_none')) ?></p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data">
                <thead><tr>
                    <th><?= e(L('sys.backup_col_file')) ?></th>
                    <th><?= e(L('sys.backup_col_created')) ?></th>
                    <th><?= e(L('sys.backup_col_size')) ?></th>
                    <th><?= e(L('sys.backup_col_source')) ?></th>
                    <th><?= e(L('sys.backup_col_verify')) ?></th>
                    <th><?= e(L('sys.backup_col_actions')) ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($backups as $b):
                    $src = (string)$b['source'];
                    $srcLabel = $src === 'auto' ? L('sys.backup_source_auto')
                        : ($src === 'cron' ? L('sys.backup_source_cron') : L('sys.backup_source_manual'));
                    $ver = is_array($b['verify']) ? $b['verify'] : null;
                ?>
                    <tr>
                        <td class="mono">
                            <?= e((string)$b['name']) ?>
                            <?php if (!empty($b['encrypted']) || substr((string)$b['name'], -5) === '.gbak'): ?>
                                <br><span class="stat-pill stat-ok">&#128274; <?= e(L('sys.backup_encrypted_badge')) ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="u-white-space-nowrap"><?= e(fmt_datetime((string)$b['created_at'])) ?></td>
                        <td class="u-white-space-nowrap"><?= e(monitoring_format_bytes((int)$b['size'])) ?></td>
                        <td><?= e($srcLabel) ?></td>
                        <td>
                            <?php if ($ver === null): ?>
                                <span class="stat-pill stat-warn"><?= e(L('sys.backup_verify_unknown')) ?></span>
                            <?php elseif (!empty($ver['ok'])): ?>
                                <span class="stat-pill stat-ok"><?= e(L('sys.backup_verify_ok')) ?></span>
                                <br><span class="u-font-size-12px u-color-text-dim"><?= e(fmt_datetime((string)($ver['checked_at'] ?? ''))) ?></span>
                            <?php else: ?>
                                <span class="stat-pill stat-bad"><?= e(L('sys.backup_verify_bad')) ?></span>
                                <?php if (!empty($ver['errors'])): ?>
                                    <br><span class="u-font-size-12px u-color-text-dim"><?= e(mb_strimwidth(implode('; ', (array)$ver['errors']), 0, 120, '…')) ?></span>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="u-display-flex u-flex-wrap-wrap u-gap-6px u-align-items-center">
                                <form method="post" action="backup_download.php" class="u-margin-0">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="file" value="<?= e((string)$b['name']) ?>">
                                    <button type="submit" class="btn btn-sm">&#11015; <?= e(L('sys.backup_download_btn')) ?></button>
                                </form>
                                <form method="post" action="admin.php?section=system" class="u-display-flex u-flex-wrap-wrap u-gap-4px u-align-items-center u-margin-0">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="backup_verify">
                                    <input type="hidden" name="file" value="<?= e((string)$b['name']) ?>">
                                    <?php if (!empty($b['encrypted']) || substr((string)$b['name'], -5) === '.gbak'): ?>
                                        <input type="password" name="backup_password" placeholder="<?= e(L('sys.backup_password_placeholder')) ?>"
                                               autocomplete="off" class="u-padding-6px-8px u-border-1px-solid-border u-border-radius-8px u-max-width-140px">
                                    <?php endif; ?>
                                    <button type="submit" class="btn btn-sm btn-outline"><?= e(L('sys.backup_verify_btn')) ?></button>
                                </form>
                                <form method="post" action="admin.php?section=system" class="u-margin-0"
                                      data-confirm="<?= e(L('sys.backup_delete_confirm', (string)$b['name'])) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="backup_delete">
                                    <input type="hidden" name="file" value="<?= e((string)$b['name']) ?>">
                                    <button type="submit" class="btn btn-sm btn-danger"><?= e(L('sys.backup_delete_btn')) ?></button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <p class="u-margin-10px-0-0 u-font-size-12px u-color-text-dim"><?= e(L('sys.backup_verify_hint')) ?></p>
    <p class="u-margin-4px-0-0 u-font-size-12px u-color-text-dim"><?= e(L('sys.backup_dir_info', $backupDir)) ?></p>
</div>
