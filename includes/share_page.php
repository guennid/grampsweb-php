<?php
/**
 * Verwaltung oeffentlicher Lese-Links (nur Inhalt, ohne Kopf/Fuss).
 * Erwartet von admin.php: $shareLinks, $createdShareUrl.
 */
$shareLinks     = $shareLinks ?? [];
$createdShareUrl = (string)($createdShareUrl ?? '');
$defaultExpires = date('Y-m-d\TH:i', time() + 7 * 86400);
?>

<?php if ($createdShareUrl !== ''): ?>
    <div class="card u-margin-bottom-16px">
        <h3 class="u-margin-top-0">&#128279; <?= e(L('share.created_heading')) ?></h3>
        <p class="u-margin-0-0-10px u-font-size-13px u-color-text-dim"><?= e(L('share.url_once')) ?></p>
        <input class="u-width-100 u-box-sizing-border-box u-padding-9px-12px u-border-1px-solid-border u-border-radius-6px u-font-size-13px"
               type="text" readonly value="<?= e($createdShareUrl) ?>" aria-label="<?= e(L('share.url_label')) ?>">
        <p class="u-margin-8px-0-0 u-font-size-12px u-color-text-dim">
            &#128274; <?= e(L('share.privacy_hint')) ?>
        </p>
    </div>
<?php endif; ?>

<div class="card u-margin-bottom-16px">
    <h3 class="u-margin-top-0"><?= e(L('share.create_heading')) ?></h3>
    <p class="u-margin-0-0-12px u-font-size-13px u-color-text-dim"><?= e(L('share.intro')) ?></p>
    <form method="post" action="admin.php?section=freigaben" class="u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-flex-end">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="create_share">
        <span>
            <label class="u-display-block u-font-size-12px u-font-weight-600 u-color-text-dim u-margin-bottom-4px" for="share-label"><?= e(L('share.label')) ?></label>
            <input id="share-label" class="u-padding-8px u-width-240px" type="text" name="label" maxlength="100"
                   value="" placeholder="<?= e(L('share.label_placeholder')) ?>" autocomplete="off">
        </span>
        <span>
            <label class="u-display-block u-font-size-12px u-font-weight-600 u-color-text-dim u-margin-bottom-4px" for="share-expires"><?= e(L('share.expires')) ?></label>
            <input id="share-expires" class="u-padding-8px" type="datetime-local" name="expires_at" required
                   value="<?= e($defaultExpires) ?>"
                   min="<?= e(date('Y-m-d\TH:i')) ?>">
        </span>
        <button type="submit" class="btn"><?= e(L('share.create_button')) ?></button>
    </form>
</div>

<div class="card">
    <h3 class="u-margin-top-0"><?= e(L('share.list_heading')) ?> (<?= count($shareLinks) ?>)</h3>
    <?php if (!$shareLinks): ?>
        <p class="u-margin-0 u-color-text-dim u-font-size-13px"><?= e(L('share.none')) ?></p>
    <?php else: ?>
        <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <th><?= e(L('share.col_label')) ?></th>
                    <th><?= e(L('share.col_created_by')) ?></th>
                    <th><?= e(L('share.col_expires')) ?></th>
                    <th><?= e(L('share.col_status')) ?></th>
                    <th><?= e(L('share.col_last_used')) ?></th>
                    <th class="u-width-200px"><?= e(L('common.actions')) ?></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($shareLinks as $s):
                $expired = strtotime((string)$s['expires_at']) <= time();
                $revoked = !empty($s['revoked_at']);
                if ($revoked) {
                    $statusKey  = 'share.status_revoked';
                    $statusCls  = 'u-color-c62828';
                } elseif ($expired) {
                    $statusKey  = 'share.status_expired';
                    $statusCls  = 'u-color-c62828';
                } else {
                    $statusKey  = 'share.status_active';
                    $statusCls  = 'u-color-primary';
                }
                $owner = (string)($s['display_name'] ?: ($s['username'] ?? ''));
            ?>
                <tr>
                    <td><strong><?= e($s['label']) ?></strong></td>
                    <td><?= e($owner !== '' ? $owner : '#' . (int)$s['created_by']) ?></td>
                    <td><?= e(date('d.m.Y H:i', strtotime((string)$s['expires_at']))) ?></td>
                    <td class="<?= $statusCls ?>"><?= e(L($statusKey)) ?></td>
                    <td class="u-font-size-13px u-color-text-dim">
                        <?= $s['last_used_at'] ? e(date('d.m.Y H:i', strtotime((string)$s['last_used_at']))) : '&ndash;' ?>
                    </td>
                    <td>
                        <div class="u-display-flex u-gap-6px u-align-items-center">
                            <?php if (!$revoked && !$expired): ?>
                                <form method="post" action="admin.php?section=freigaben"
                                      data-confirm="<?= e(L('share.confirm_revoke')) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="revoke_share">
                                    <input type="hidden" name="share_id" value="<?= (int)$s['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline"><?= e(L('share.revoke')) ?></button>
                                </form>
                            <?php endif; ?>
                            <form method="post" action="admin.php?section=freigaben"
                                  data-confirm="<?= e(L('share.confirm_delete')) ?>">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="action" value="delete_share">
                                <input type="hidden" name="share_id" value="<?= (int)$s['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-danger">&#128465;</button>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
    <p class="u-margin-12px-0-0 u-font-size-12px u-color-text-dim">
        &#128274; <?= e(L('share.privacy_hint')) ?>
    </p>
</div>
