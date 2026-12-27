<?php
/**
 * Benutzerverwaltungs-UI (nur Inhalt, ohne Kopf/Fuss).
 * Erwartet von admin.php: $users, $me, $roles, $flash, $flashError.
 */
?>
<?php if ($flash !== ''): ?>
    <div class="success-box" style="margin-bottom:12px"><?= e($flash) ?></div>
<?php endif; ?>
<?php if ($flashError !== ''): ?>
    <div class="error-box" style="margin-bottom:12px"><?= e($flashError) ?></div>
<?php endif; ?>

<!-- ---------- Neuer Benutzer ---------- -->
<div class="card" style="margin-bottom:16px">
    <h3 style="margin-top:0"><?= e(L('users.create_heading')) ?></h3>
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
        </p>
        <p class="form-row">
            <span>
                <label><?= e(L('common.password')) ?></label><br>
                <input type="text" name="password" required minlength="6">
            </span>
            <span>
                <label><?= e(L('users.role')) ?></label><br>
                <select name="role">
                    <option value="guest"><?= e(L('users.opt_guest')) ?></option>
                    <option value="editor"><?= e(L('users.opt_editor')) ?></option>
                    <option value="admin"><?= e(L('users.opt_admin')) ?></option>
                </select>
            </span>
        </p>
        <button type="submit" class="btn"><?= e(L('common.add')) ?></button>
    </form>
</div>

<!-- ---------- Benutzerliste ---------- -->
<div class="card">
    <h3 style="margin-top:0"><?= e(L('users.count', (string)count($users))) ?></h3>
    <table class="data">
        <thead>
            <tr>
                <th><?= e(L('type.user')) ?></th>
                <th><?= e(L('common.display_name')) ?></th>
                <th><?= e(L('users.role')) ?></th>
                <th><?= e(L('users.registered')) ?></th>
                <th style="width:280px"><?= e(L('common.actions')) ?></th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($users as $u): ?>
            <tr>
                <td>
                    <strong><?= e($u['username']) ?></strong>
                    <?php if ((int)$u['id'] === $me): ?>
                        <span style="color:var(--text-dim);font-size:12px"><?= e(L('users.you')) ?></span>
                    <?php endif; ?>
                </td>
                <td>
                    <?php if ((int)$u['id'] === $me): ?>
                        <form method="post" action="admin.php?section=benutzer" style="display:flex;gap:6px">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="action" value="display">
                            <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                            <input type="text" name="display_name" value="<?= e($u['display_name']) ?>" style="max-width:160px">
                            <button type="submit" class="btn btn-sm btn-outline" title="<?= e(L('users.save_display')) ?>">&#10003;</button>
                        </form>
                    <?php else: ?>
                        <?= e($u['display_name']) ?>
                    <?php endif; ?>
                </td>
                <td>
                    <form method="post" action="admin.php?section=benutzer" style="display:flex;gap:6px;align-items:center">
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
                <td style="font-size:13px;color:var(--text-dim)"><?= e(date('d.m.Y', strtotime($u['created_at']))) ?></td>
                <td>
                    <div style="display:flex;gap:6px;align-items:center">
                        <form method="post" action="admin.php?section=benutzer" style="display:flex;gap:6px">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="action" value="password">
                            <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                            <input type="text" name="password" placeholder="<?= e(L('users.new_password')) ?>" style="max-width:130px">
                            <button type="submit" class="btn btn-sm btn-outline"
                                    title="<?= e(L('users.reset_password')) ?>"
                                    onclick="return confirm('<?= e(L('users.confirm_reset', $u['username'])) ?>')">&#128273;</button>
                        </form>
                        <?php if ((int)$u['id'] !== $me): ?>
                            <form method="post" action="admin.php?section=benutzer" onsubmit="return confirm('<?= e(L('users.confirm_delete', $u['username'])) ?>')">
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
    <p style="margin:12px 0 0;font-size:12px;color:var(--text-dim)">
        <?= L('users.roles_hint') ?>
    </p>
</div>