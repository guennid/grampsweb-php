<?php
/**
 * Admin-Karte "E-Mail/SMTP, Warteschlange und Aufgaben-Erinnerungen".
 * Wird in admin.php (section=mail) eingebunden.
 */
require_once __DIR__ . '/mail_lib.php';

$cfg = mail_config();
$queue = mail_queue_list(db(), 50);
$meEmail = trim((string)(current_user()['email'] ?? ''));
$remindersOn = setting_get('task_reminders', '0') === '1';
$lastQueueRun = (int)setting_get('mail_queue_last_run', '0');
$statusLabels = [
    'queued' => L('mail.status_queued'),
    'sent'   => L('mail.status_sent'),
    'failed' => L('mail.status_failed'),
];
?>
<div class="card">
    <h3 class="u-margin-top-0">&#9993; <?= e(L('mail.settings_heading')) ?></h3>
    <p class="u-margin-0-0-12px u-font-size-13px u-color-text-dim"><?= e(L('mail.settings_intro')) ?></p>
    <form method="post" action="admin.php?section=mail" class="u-margin-0">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="mail_settings">
        <div class="u-margin-bottom-12px">
            <label class="u-display-flex u-align-items-center u-gap-8px u-font-weight-600">
                <input type="checkbox" name="mail_enabled" value="1" <?= $cfg['enabled'] ? 'checked' : '' ?>>
                <?= e(L('mail.enabled_label')) ?>
            </label>
            <p class="u-margin-4px-0-0 u-font-size-12px u-color-text-dim"><?= e(L('mail.enabled_hint')) ?></p>
        </div>
        <div class="u-display-flex u-flex-wrap-wrap u-gap-12px u-margin-bottom-10px">
            <label class="u-display-flex u-flex-direction-column u-gap-4px u-font-size-13px">
                <?= e(L('mail.host')) ?>
                <input type="text" name="smtp_host" value="<?= e($cfg['host']) ?>" placeholder="smtp.example.org"
                       class="u-padding-6px-8px u-border-1px-solid-border u-border-radius-8px u-min-width-220px">
            </label>
            <label class="u-display-flex u-flex-direction-column u-gap-4px u-font-size-13px">
                <?= e(L('mail.port')) ?>
                <input type="number" name="smtp_port" value="<?= (int)$cfg['port'] ?>" min="1" max="65535"
                       class="u-padding-6px-8px u-border-1px-solid-border u-border-radius-8px u-width-100px">
            </label>
            <label class="u-display-flex u-flex-direction-column u-gap-4px u-font-size-13px">
                <?= e(L('mail.secure')) ?>
                <select name="smtp_secure" class="u-padding-6px-8px u-border-1px-solid-border u-border-radius-8px u-background-fff">
                    <option value="tls" <?= $cfg['secure'] === 'tls' ? 'selected' : '' ?>>STARTTLS (TLS)</option>
                    <option value="ssl" <?= $cfg['secure'] === 'ssl' ? 'selected' : '' ?>>SSL/TLS</option>
                    <option value="none" <?= $cfg['secure'] === 'none' ? 'selected' : '' ?>><?= e(L('mail.secure_none')) ?></option>
                </select>
            </label>
        </div>
        <div class="u-display-flex u-flex-wrap-wrap u-gap-12px u-margin-bottom-10px">
            <label class="u-display-flex u-flex-direction-column u-gap-4px u-font-size-13px">
                <?= e(L('mail.user')) ?>
                <input type="text" name="smtp_user" value="<?= e($cfg['user']) ?>" autocomplete="off"
                       class="u-padding-6px-8px u-border-1px-solid-border u-border-radius-8px u-min-width-220px">
            </label>
            <label class="u-display-flex u-flex-direction-column u-gap-4px u-font-size-13px">
                <?= e(L('mail.pass')) ?>
                <input type="password" name="smtp_pass" value="" autocomplete="new-password"
                       placeholder="<?= e($cfg['pass'] !== '' ? L('mail.pass_keep') : '') ?>"
                       class="u-padding-6px-8px u-border-1px-solid-border u-border-radius-8px u-min-width-220px">
            </label>
            <?php if ($cfg['pass'] !== ''): ?>
                <label class="u-display-flex u-align-items-center u-gap-6px u-font-size-12px u-color-text-dim">
                    <input type="checkbox" name="smtp_pass_clear" value="1">
                    <?= e(L('mail.pass_clear')) ?>
                </label>
            <?php endif; ?>
        </div>
        <div class="u-display-flex u-flex-wrap-wrap u-gap-12px u-margin-bottom-10px">
            <label class="u-display-flex u-flex-direction-column u-gap-4px u-font-size-13px">
                <?= e(L('mail.from')) ?>
                <input type="email" name="mail_from" value="<?= e($cfg['from']) ?>" placeholder="noreply@example.org"
                       class="u-padding-6px-8px u-border-1px-solid-border u-border-radius-8px u-min-width-220px">
            </label>
            <label class="u-display-flex u-flex-direction-column u-gap-4px u-font-size-13px">
                <?= e(L('mail.from_name')) ?>
                <input type="text" name="mail_from_name" value="<?= e($cfg['from_name']) ?>"
                       class="u-padding-6px-8px u-border-1px-solid-border u-border-radius-8px u-min-width-220px">
            </label>
        </div>
        <div class="u-margin-bottom-12px">
            <label class="u-display-flex u-align-items-center u-gap-8px u-font-weight-600">
                <input type="checkbox" name="task_reminders" value="1" <?= $remindersOn ? 'checked' : '' ?>>
                <?= e(L('mail.task_reminders_label')) ?>
            </label>
            <p class="u-margin-4px-0-0 u-font-size-12px u-color-text-dim"><?= e(L('mail.task_reminders_hint')) ?></p>
        </div>
        <button type="submit" class="btn btn-sm"><?= e(L('common.save')) ?></button>
    </form>
    <p class="u-margin-10px-0-0 u-font-size-12px u-color-text-dim">
        <?= e(L('mail.last_queue_run', $lastQueueRun > 0 ? fmt_datetime(date('Y-m-d H:i:s', $lastQueueRun)) : L('mail.never'))) ?>
    </p>
</div>

<div class="card">
    <h3 class="u-margin-top-0">&#128231; <?= e(L('mail.test_heading')) ?></h3>
    <p class="u-margin-0-0-10px u-font-size-13px u-color-text-dim"><?= e(L('mail.test_intro')) ?></p>
    <form method="post" action="admin.php?section=mail" class="u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-end u-margin-0">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="mail_test">
        <label class="u-display-flex u-flex-direction-column u-gap-4px u-font-size-13px">
            <?= e(L('mail.test_to')) ?>
            <input type="email" name="test_to" value="<?= e($meEmail !== '' ? $meEmail : $cfg['from']) ?>" required
                   class="u-padding-6px-8px u-border-1px-solid-border u-border-radius-8px u-min-width-240px">
        </label>
        <button type="submit" class="btn btn-sm btn-outline"><?= e(L('mail.test_send')) ?></button>
    </form>
</div>

<div class="card" id="mail-queue">
    <h3 class="u-margin-top-0">&#128236; <?= e(L('mail.queue_heading')) ?></h3>
    <p class="u-margin-0-0-10px u-font-size-13px u-color-text-dim"><?= e(L('mail.queue_intro')) ?></p>
    <div class="u-display-flex u-flex-wrap-wrap u-gap-8px u-margin-0-0-12px">
        <form method="post" action="admin.php?section=mail" class="u-margin-0">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="mail_process">
            <button type="submit" class="btn btn-sm">&#9654; <?= e(L('mail.process_btn')) ?></button>
        </form>
        <form method="post" action="admin.php?section=mail" class="u-margin-0">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="mail_requeue">
            <button type="submit" class="btn btn-sm btn-outline">&#8635; <?= e(L('mail.requeue_btn')) ?></button>
        </form>
        <form method="post" action="admin.php?section=mail" class="u-margin-0">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="task_reminders_run">
            <button type="submit" class="btn btn-sm btn-outline">&#128197; <?= e(L('mail.reminders_btn')) ?></button>
        </form>
    </div>
    <?php if (!$queue): ?>
        <p class="u-margin-0 u-color-text-dim u-font-size-13px"><?= e(L('mail.queue_empty')) ?></p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data">
                <thead><tr>
                    <th>#</th>
                    <th><?= e(L('mail.col_to')) ?></th>
                    <th><?= e(L('mail.col_subject')) ?></th>
                    <th><?= e(L('mail.col_kind')) ?></th>
                    <th><?= e(L('mail.col_status')) ?></th>
                    <th><?= e(L('mail.col_attempts')) ?></th>
                    <th><?= e(L('mail.col_created')) ?></th>
                    <th><?= e(L('mail.col_sent')) ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($queue as $q):
                    $st = (string)$q['status'];
                    $pill = $st === 'sent' ? 'stat-ok' : ($st === 'failed' ? 'stat-bad' : 'stat-warn');
                ?>
                    <tr>
                        <td><?= (int)$q['id'] ?></td>
                        <td class="u-word-break-all"><?= e((string)$q['to_email']) ?></td>
                        <td>
                            <?= e((string)$q['subject']) ?>
                            <?php if (!empty($q['error'])): ?>
                                <br><span class="u-font-size-12px u-color-c62828"><?= e(mb_strimwidth((string)$q['error'], 0, 160, '…')) ?></span>
                            <?php endif; ?>
                        </td>
                        <td><?= e((string)$q['kind']) ?></td>
                        <td><span class="stat-pill <?= $pill ?>"><?= e($statusLabels[$st] ?? $st) ?></span></td>
                        <td><?= (int)$q['attempts'] ?></td>
                        <td class="u-white-space-nowrap"><?= e(fmt_datetime((string)$q['created_at'])) ?></td>
                        <td class="u-white-space-nowrap"><?= e($q['sent_at'] ? fmt_datetime((string)$q['sent_at']) : '–') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
