<?php
/**
 * Benutzerverwaltungs-UI (nur Inhalt, ohne Kopf/Fuss).
 * Erwartet von admin.php: $users, $me, $roles, $flash, $flashError.
 */
$users      = $users ?? [];
$me         = (int)($me ?? 0);
$roles      = $roles ?? [];
$flash      = (string)($flash ?? '');
$flashError = (string)($flashError ?? '');
$pwPolicy   = $pwPolicy ?? password_policy_settings();
?>
<?php if ($flash !== ''): ?>
    <div class="success-box u-margin-bottom-12px"><?= e($flash) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
    <div class="error-box u-margin-bottom-12px"><?= e($flashError) ?></div>
<?php endif; ?>

<!-- ---------- Neuer Benutzer ---------- -->
<div class="card u-margin-bottom-16px">
    <h3 class="u-margin-top-0"><?= e(L('users.create_heading')) ?></h3>
    <form method="post" action="admin.php?section=benutzer" class="user-create-form">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="create">
        <p class="form-row">
            <span>
                <label><?= e(L('common.username')) ?></label><br>
                <input type="text" name="username" required>
            </span>
            <span>
                <label><?= e(L('common.display_name')) ?></label><br>
                <input type="text" name="display_name">
            </span>
            <span>
                <label><?= e(L('users.email')) ?></label><br>
                <input type="email" name="email">
            </span>
        </p>
        <p class="form-row">
            <span>
                <label><?= e(L('common.password')) ?></label><br>
                <input type="password" name="password" required
                       minlength="<?= (int)$pwPolicy['min_length'] ?>" autocomplete="new-password">
            </span>
            <span>
                <label><?= e(L('users.role')) ?></label><br>
                <select name="role">
                    <option value="guest"><?= e(L('users.opt_guest')) ?></option>
                    <option value="viewer"><?= e(L('users.opt_viewer')) ?></option>
                    <option value="editor"><?= e(L('users.opt_editor')) ?></option>
                    <option value="admin"><?= e(L('users.opt_admin')) ?></option>
                </select>
            </span>
        </p>
        <p class="u-margin-0-0-10px u-font-size-12px u-color-text-dim">
            <strong><?= e(L('pw.rules_heading')) ?></strong>
            <?= e(implode(' · ', password_policy_rules($pwPolicy))) ?>
        </p>
        <button type="submit" class="btn"><?= e(L('common.add')) ?></button>
    </form>
</div>

<!-- ---------- Benutzerliste ---------- -->
<div class="card">
    <h3 class="u-margin-top-0"><?= e(L('users.count', (string)count($users))) ?></h3>
    <table class="data">
        <thead>
            <tr>
                <th><?= e(L('type.user')) ?></th>
                <th><?= e(L('common.display_name')) ?></th>
                <th><?= e(L('users.email')) ?></th>
                <th><?= e(L('users.role')) ?></th>
                <th><?= e(L('users.registered')) ?></th>
                <th class="u-width-280px"><?= e(L('common.actions')) ?></th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($users as $u): ?>
            <tr>
                <td>
                    <strong><?= e($u['username']) ?></strong>
                    <?php if ((int)$u['id'] === $me): ?>
                        <span class="u-color-text-dim u-font-size-12px"><?= e(L('users.you')) ?></span>
                    <?php endif; ?>
                    <?php if (!empty($u['must_change_password'])): ?>
                        <br><span class="u-color-c62828 u-font-size-11px" title="<?= e(L('users.must_change_set')) ?>"><?= e(L('users.must_change_badge')) ?></span>
                    <?php endif; ?>
                    <?php if (!empty($u['totp_enabled'])): ?>
                        <br><span class="stat-pill stat-ok u-font-size-11px">2FA</span>
                    <?php endif; ?>
                </td>
                <td>
                    <?php if ((int)$u['id'] === $me): ?>
                        <form class="u-display-flex u-gap-6px" method="post" action="admin.php?section=benutzer">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="action" value="display">
                            <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                            <input class="u-max-width-160px" type="text" name="display_name" value="<?= e($u['display_name']) ?>">
                            <button type="submit" class="btn btn-sm btn-outline" title="<?= e(L('users.save_display')) ?>">&#10003;</button>
                        </form>
                    <?php else: ?>
                        <?= e($u['display_name']) ?>
                    <?php endif; ?>
                </td>
                <td>
                    <form class="u-display-flex u-gap-6px" method="post" action="admin.php?section=benutzer">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="email">
                        <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                        <input class="u-max-width-180px" type="email" name="email" value="<?= e((string)($u['email'] ?? '')) ?>"
                               aria-label="<?= e(L('users.email')) ?>">
                        <button type="submit" class="btn btn-sm btn-outline" title="<?= e(L('users.save_email')) ?>">&#10003;</button>
                    </form>
                </td>
                <td>
                    <form class="u-display-flex u-gap-6px u-align-items-center" method="post" action="admin.php?section=benutzer">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="role">
                        <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                        <select name="role" <?= (int)$u['id'] === $me ? 'disabled' : '' ?>>
                            <?php foreach ($roles as $rk => $rm): ?>
                                <option value="<?= e($rk) ?>" <?= $u['role'] === $rk ? 'selected' : '' ?>><?= e($rm['label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ((int)$u['id'] !== $me): ?>
                            <button type="submit" class="btn btn-sm btn-outline" title="<?= e(L('users.apply_role')) ?>">&#10003;</button>
                        <?php endif; ?>
                    </form>
                </td>
                <td class="u-font-size-13px u-color-text-dim"><?= e(fmt_date((string)$u['created_at'])) ?></td>
                <td>
                    <div class="u-display-flex u-gap-6px u-align-items-center">
                        <form class="u-display-flex u-gap-6px" method="post" action="admin.php?section=benutzer">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="action" value="password">
                            <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                            <input class="u-max-width-130px" type="password" name="password" placeholder="<?= e(L('users.new_password')) ?>"
                                   required minlength="<?= (int)$pwPolicy['min_length'] ?>" autocomplete="new-password"
                                  >
                            <button type="submit" class="btn btn-sm btn-outline"
                                    title="<?= e(L('users.reset_password')) ?>"
                                    data-confirm="<?= e(L('users.confirm_reset', $u['username'])) ?>">&#128273;</button>
                        </form>
                        <?php if ((int)$u['id'] !== $me): ?>
                            <form method="post" action="admin.php?section=benutzer" data-confirm="<?= e(L('users.confirm_delete', $u['username'])) ?>">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-danger" title="<?= e(L('users.delete_user')) ?>">&#128465;</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <p class="u-margin-12px-0-0 u-font-size-12px u-color-text-dim">
        <?= L('users.roles_hint') ?>
    </p>
</div>