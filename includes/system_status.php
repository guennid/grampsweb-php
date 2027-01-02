<?php
/**
 * Admin-Teil: Systemstatus (PHP/Extensions, Datenbank, Import-Jobs/Cron,
 * Medien-Waisen-Dry-Run, zentrales Fehlerlog).
 * Wird von admin.php im Abschnitt section=system eingebunden.
 */
$pdo = db();
require_once __DIR__ . '/websync_tasks.php';
$wsInfo = ws_tasks_summary($pdo);
app_errors_ensure_schema($pdo);
$phpInfo = monitoring_php_info();
$dbInfo  = monitoring_db_size($pdo);
$jobsInfo = monitoring_jobs_status($pdo);
$orphans = monitoring_media_orphans($pdo);
$logInfo = monitoring_error_log($pdo, 50);
$prodChecks = monitoring_production_checks($pdo);
$prodMeta = [
    'https'          => ['label' => L('sys.prod_item_https'), 'hint' => L('sys.prod_hint_https')],
    'installer'      => ['label' => L('sys.prod_item_installer'), 'hint' => L('sys.prod_hint_installer')],
    'environment'    => ['label' => L('sys.prod_item_environment'), 'hint' => L('sys.prod_hint_environment')],
    'display_errors' => ['label' => L('sys.prod_item_display_errors'), 'hint' => L('sys.prod_hint_display_errors')],
    'log_dir'        => ['label' => L('sys.prod_item_log_dir'), 'hint' => L('sys.prod_hint_log_dir')],
];
$typeLabels = [
    'people' => L('type.people'), 'families' => L('type.families'),
    'events' => L('type.events'), 'places' => L('type.places'),
    'sources' => L('type.sources'), 'citations' => L('type.citations'),
    'media' => L('type.media'), 'users' => L('nav.users'),
];
$fmtTime = static function (string $dt): string {
    $ts = strtotime($dt);
    return $ts ? fmt_datetime($dt, true) : $dt;
};
?>

<?php include __DIR__ . '/backup_page.php'; ?>

<div class="card">
    <div class="u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-center u-margin-bottom-8px">
        <h3 class="u-margin-0">&#128274; <?= e(L('sys.prod_heading')) ?></h3>
        <span class="stat-pill <?= $prodChecks['ok'] ? 'stat-ok' : 'stat-warn' ?>">
            <?= e($prodChecks['ok'] ? L('sys.prod_ok') : L('sys.prod_warn')) ?>
        </span>
    </div>
    <p class="u-margin-0-0-10px u-font-size-13px u-color-text-dim"><?= e(L('sys.prod_intro')) ?></p>
    <ul class="item-list">
        <?php foreach ($prodChecks['items'] as $it):
            $ok = (bool)$it['ok'];
            $meta = $prodMeta[$it['key']] ?? ['label' => (string)$it['key'], 'hint' => ''];
        ?>
            <li>
                <span class="stat-pill <?= $ok ? 'stat-ok' : 'stat-warn' ?>"><?= e($ok ? L('sys.prod_ok') : L('sys.prod_warn')) ?></span>
                <span class="item-main">
                    <span class="item-title"><?= e($meta['label']) ?>
                        <?php if ((string)($it['detail'] ?? '') !== ''): ?>
                            <span class="mono"><?= e((string)$it['detail']) ?></span>
                        <?php endif; ?>
                    </span>
                    <?php if (!$ok && $meta['hint'] !== ''): ?>
                        <br><span class="item-sub"><?= e($meta['hint']) ?></span>
                    <?php endif; ?>
                </span>
            </li>
        <?php endforeach; ?>
    </ul>
    <p class="u-margin-10px-0-0 u-font-size-12px u-color-text-dim">
        <?= e(L('sys.prod_log_info',
            (string)$prodChecks['log_retention_days'],
            (string)$prodChecks['log_max_rows'],
            (string)$prodChecks['log_file'],
            monitoring_format_bytes((int)$prodChecks['log_size']))) ?>
    </p>
</div>

<div class="card">
    <h3 class="u-margin-top-0"><?= e(L('sys.php_heading')) ?></h3>
    <p class="u-margin-0-0-12px u-color-text-dim u-font-size-13px">
        <span class="app-version"><?= e(app_version_label()) ?></span>
        &middot; PHP <strong><?= e($phpInfo['version']) ?></strong>
        &middot; SAPI: <?= e($phpInfo['sapi']) ?>
        &middot; memory_limit: <?= e($phpInfo['memory_limit']) ?>
        &middot; max_execution_time: <?= e($phpInfo['max_execution_time']) ?> s
        &middot; upload_max_filesize: <?= e($phpInfo['upload_max_filesize']) ?>
        &middot; post_max_size: <?= e($phpInfo['post_max_size']) ?>
    </p>
    <div class="table-wrap">
        <table class="data">
            <thead><tr><th><?= e(L('sys.extensions')) ?></th><th><?= e(L('sys.col_type')) ?></th><th><?= e(L('sys.col_status')) ?></th></tr></thead>
            <tbody>
            <?php foreach ($phpInfo['extensions'] as $ext): ?>
                <tr>
                    <td class="mono"><?= e($ext['name']) ?></td>
                    <td><?= e($ext['required'] ? L('sys.ext_required') : L('sys.ext_optional')) ?></td>
                    <td>
                        <?php if ($ext['loaded']): ?>
                            <span class="stat-pill stat-ok"><?= e(L('sys.ext_ok')) ?></span>
                        <?php else: ?>
                            <span class="stat-pill <?= $ext['required'] ? 'stat-bad' : 'stat-warn' ?>"><?= e(L('sys.ext_missing')) ?></span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="card">
    <h3 class="u-margin-top-0"><?= e(L('sys.db_heading')) ?></h3>
    <p class="u-margin-0-0-12px u-font-size-13px">
        <?= e(L('sys.db_name')) ?>: <strong><?= e((string)$dbInfo['name']) ?></strong>
        &middot; <?= e(L('sys.db_total')) ?>: <strong><?= e(monitoring_format_bytes((int)$dbInfo['total'])) ?></strong>
        &middot; <?= e(L('sys.db_data')) ?>: <?= e(monitoring_format_bytes((int)$dbInfo['data'])) ?>
        &middot; <?= e(L('sys.db_index')) ?>: <?= e(monitoring_format_bytes((int)$dbInfo['index'])) ?>
        &middot; <?= e(L('sys.db_tables')) ?>: <?= (int)$dbInfo['tables'] ?>
    </p>
    <?php if (!empty($dbInfo['error'])): ?>
        <div class="error-box"><?= e((string)$dbInfo['error']) ?></div>
    <?php else: ?>
        <div class="stat-grid u-margin-bottom-14px">
            <?php foreach ($dbInfo['counts'] as $t => $c): ?>
                <div class="stat-tile">
                    <div class="stat-tile-label"><?= e($typeLabels[$t] ?? $t) ?></div>
                    <div class="stat-tile-value"><?= $c === null ? '–' : e(number_format((int)$c, 0, ',', '.')) ?></div>
                </div>
            <?php endforeach; ?>
        </div>
        <h4 class="u-margin-10px-0-6px u-font-size-13px u-color-text-dim"><?= e(L('sys.db_top_tables')) ?></h4>
        <div class="table-wrap">
            <table class="data">
                <thead><tr><th><?= e(L('sys.col_table')) ?></th><th><?= e(L('sys.col_rows')) ?></th><th><?= e(L('sys.col_size')) ?></th></tr></thead>
                <tbody>
                <?php foreach ($dbInfo['top'] as $t): ?>
                    <tr>
                        <td class="mono"><?= e($t['name']) ?></td>
                        <td><?= e(number_format((int)$t['rows'], 0, ',', '.')) ?></td>
                        <td><?= e(monitoring_format_bytes((int)$t['total'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="card">
    <h3 class="u-margin-top-0"><?= e(L('sys.jobs_heading')) ?></h3>
    <p class="u-margin-0-0-10px u-font-size-13px">
        <?= e(L('sys.jobs_last_run')) ?>:
        <strong><?= $jobsInfo['last_run'] !== '' ? e($fmtTime($jobsInfo['last_run'])) : e(L('sys.jobs_never')) ?></strong>
        <?php if ($jobsInfo['last_run'] !== '' && $jobsInfo['last_mode'] !== ''): ?>
            &middot; <?= e(L('sys.jobs_mode')) ?>: <?= e($jobsInfo['last_mode']) ?>
        <?php endif; ?>
    </p>
    <p class="u-margin-0-0-12px u-font-size-13px u-color-text-dim">
        <?= e(L('sys.jobs_queued')) ?>: <span class="stat-pill <?= $jobsInfo['counts']['queued'] > 0 ? 'stat-warn' : 'stat-ok' ?>"><?= (int)$jobsInfo['counts']['queued'] ?></span>
        <?= e(L('sys.jobs_running')) ?>: <span class="stat-pill <?= $jobsInfo['counts']['running'] > 0 ? 'stat-warn' : 'stat-ok' ?>"><?= (int)$jobsInfo['counts']['running'] ?></span>
        <?= e(L('sys.jobs_done')) ?>: <span class="stat-pill stat-ok"><?= (int)$jobsInfo['counts']['done'] ?></span>
        <?= e(L('sys.jobs_failed')) ?>: <span class="stat-pill <?= $jobsInfo['counts']['failed'] > 0 ? 'stat-bad' : 'stat-ok' ?>"><?= (int)$jobsInfo['counts']['failed'] ?></span>
    </p>
    <?php if ($jobsInfo['stale'] > 0): ?>
        <div class="error-box u-margin-bottom-12px"><?= e(L('sys.jobs_stale', (string)$jobsInfo['stale'])) ?></div>
    <?php endif; ?>
    <p class="u-margin-0-0-12px u-font-size-12px u-color-text-dim"><?= e(L('sys.cron_hint')) ?></p>
    <?php if (!empty($jobsInfo['error'])): ?>
        <div class="error-box"><?= e((string)$jobsInfo['error']) ?></div>
    <?php elseif (!$jobsInfo['recent']): ?>
        <p class="u-margin-0 u-color-text-dim u-font-size-13px"><?= e(L('sys.jobs_none')) ?></p>
    <?php else: ?>
        <h4 class="u-margin-10px-0-6px u-font-size-13px u-color-text-dim"><?= e(L('sys.jobs_recent')) ?></h4>
        <div class="table-wrap">
            <table class="data">
                <thead><tr>
                    <th><?= e(L('sys.jobs_col_id')) ?></th>
                    <th><?= e(L('sys.jobs_col_file')) ?></th>
                    <th><?= e(L('sys.jobs_col_status')) ?></th>
                    <th><?= e(L('sys.jobs_col_progress')) ?></th>
                    <th><?= e(L('sys.jobs_col_time')) ?></th>
                    <th><?= e(L('sys.jobs_col_error')) ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($jobsInfo['recent'] as $j): ?>
                    <tr>
                        <td><?= (int)$j['id'] ?></td>
                        <td><?= e((string)$j['filename']) ?></td>
                        <td><span class="stat-pill <?= in_array((string)$j['status'], ['failed'], true) ? 'stat-bad' : ((string)$j['status'] === 'done' ? 'stat-ok' : 'stat-warn') ?>"><?= e((string)$j['status']) ?></span></td>
                        <td><?= e((string)$j['phase']) ?> (<?= (int)$j['processed'] ?>)<?= $j['current_el'] !== '' ? ' · ' . e((string)$j['current_el']) : '' ?></td>
                        <td class="u-white-space-nowrap"><?= e($fmtTime((string)($j['finished_at'] ?: ($j['started_at'] ?: $j['created_at'])))) ?></td>
                        <td><?= e(mb_strimwidth((string)($j['error'] ?? ''), 0, 100, '…')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="card">
    <h3 class="u-margin-top-0"><?= e(L('sys.ws_heading')) ?></h3>
    <?php if (!empty($wsInfo['error'])): ?>
        <div class="error-box"><?= e((string)$wsInfo['error']) ?></div>
    <?php else: ?>
        <p class="u-margin-0-0-8px u-font-size-13px">
            <?= e(L('sys.ws_tasks')) ?>:
            <span class="stat-pill <?= $wsInfo['counts']['queued'] > 0 ? 'stat-warn' : 'stat-ok' ?>"><?= (int)$wsInfo['counts']['queued'] ?> <?= e(L('sys.ws_status_queued')) ?></span>
            <span class="stat-pill <?= $wsInfo['counts']['running'] > 0 ? 'stat-warn' : 'stat-ok' ?>"><?= (int)$wsInfo['counts']['running'] ?> <?= e(L('sys.ws_status_running')) ?></span>
            <span class="stat-pill stat-ok"><?= (int)$wsInfo['counts']['succeeded'] ?> <?= e(L('sys.ws_status_succeeded')) ?></span>
            <span class="stat-pill <?= $wsInfo['counts']['failed'] > 0 ? 'stat-bad' : 'stat-ok' ?>"><?= (int)$wsInfo['counts']['failed'] ?> <?= e(L('sys.ws_status_failed')) ?></span>
            &middot; <?= e(L('sys.ws_conflicts')) ?>:
            <span class="stat-pill <?= $wsInfo['conflict_total'] > 0 ? 'stat-warn' : 'stat-ok' ?>"><?= (int)$wsInfo['conflict_total'] ?></span>
        </p>
        <p class="u-margin-0-0-12px u-font-size-12px u-color-text-dim"><?= e(L('sys.ws_queue_note')) ?></p>
        <?php if (!$wsInfo['tasks'] && !$wsInfo['conflicts']): ?>
            <p class="u-margin-0 u-color-text-dim u-font-size-13px"><?= e(L('sys.ws_none')) ?></p>
        <?php else: ?>
            <?php if ($wsInfo['tasks']): ?>
                <h4 class="u-margin-10px-0-6px u-font-size-13px u-color-text-dim"><?= e(L('sys.ws_tasks_recent')) ?></h4>
                <div class="table-wrap">
                    <table class="data">
                        <thead><tr>
                            <th><?= e(L('sys.ws_col_task')) ?></th>
                            <th><?= e(L('sys.ws_col_status')) ?></th>
                            <th><?= e(L('sys.ws_col_progress')) ?></th>
                            <th><?= e(L('sys.ws_col_time')) ?></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($wsInfo['tasks'] as $wt):
                            $wst = (string)$wt['status'];
                            $pill = $wst === 'failed' ? 'stat-bad' : ($wst === 'succeeded' ? 'stat-ok' : 'stat-warn');
                        ?>
                            <tr>
                                <td><span class="mono"><?= e((string)$wt['id']) ?></span><br><span class="u-font-size-12px u-color-text-dim"><?= e((string)$wt['name']) ?></span></td>
                                <td><span class="stat-pill <?= $pill ?>"><?= e($wst) ?></span></td>
                                <td><?= (int)$wt['processed_items'] ?> / <?= (int)$wt['total_items'] ?></td>
                                <td class="u-white-space-nowrap"><?= e($fmtTime((string)($wt['finished_at'] ?: ($wt['started_at'] ?: $wt['created_at'])))) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <?php if ($wsInfo['conflicts']): ?>
                <h4 class="u-margin-10px-0-6px u-font-size-13px u-color-text-dim"><?= e(L('sys.ws_conflicts_recent')) ?></h4>
                <div class="table-wrap">
                    <table class="data">
                        <thead><tr>
                            <th><?= e(L('sys.ws_col_time')) ?></th>
                            <th><?= e(L('sys.ws_col_object')) ?></th>
                            <th><?= e(L('sys.ws_col_conflict')) ?></th>
                            <th><?= e(L('sys.ws_col_resolution')) ?></th>
                            <th><?= e(L('sys.ws_col_message')) ?></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($wsInfo['conflicts'] as $wc):
                            $ctype = (string)$wc['conflict_type'];
                            $wsTypeLabels = ['already_exists' => L('sys.ws_type_already_exists'), 'not_found' => L('sys.ws_type_not_found'), 'invalid_item' => L('sys.ws_type_invalid_item')];
                            $res = (string)$wc['resolution'];
                            $resLabel = $res === 'forced' ? L('sys.ws_res_forced') : L('sys.ws_res_rejected');
                        ?>
                            <tr>
                                <td class="u-white-space-nowrap"><?= e($fmtTime((string)$wc['created_at'])) ?></td>
                                <td><?= e((string)$wc['object_class']) ?> <span class="mono"><?= e((string)$wc['gramps_id']) ?></span></td>
                                <td><?= e($wsTypeLabels[$ctype] ?? $ctype) ?></td>
                                <td><span class="stat-pill <?= $res === 'forced' ? 'stat-warn' : 'stat-bad' ?>"><?= e($resLabel) ?></span></td>
                                <td><?= e((string)$wc['message']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</div>

<div class="card">
    <h3 class="u-margin-top-0"><?= e(L('sys.orphans_heading')) ?></h3>
    <?php if (!empty($orphans['errors'])): ?>
        <div class="error-box"><?= e(L('sys.orphans_errors')) ?>: <?= e(implode('; ', $orphans['errors'])) ?></div>
    <?php else: ?>
        <p class="u-margin-0-0-10px">
            <?= e(L('sys.orphans_count', number_format(count($orphans['files']), 0, ',', '.'), monitoring_format_bytes((int)$orphans['bytes']))) ?>
            <span class="stat-pill <?= count($orphans['files']) === 0 ? 'stat-ok' : 'stat-warn' ?>"><?= e(L('sys.orphans_note')) ?></span>
        </p>
        <?php if (!$orphans['files']): ?>
            <p class="u-margin-0 u-color-text-dim u-font-size-13px"><?= e(L('sys.orphans_none')) ?></p>
        <?php else: ?>
            <div class="u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-center u-margin-0-0-12px">
                <form method="post" action="admin.php?section=system"
                      class="u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-center u-margin-0"
                      data-confirm="<?= e(L('sys.orphans_confirm', number_format(count($orphans['files']), 0, ',', '.'))) ?>">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="cleanup_orphans">
                    <label class="u-display-inline-flex u-align-items-center u-gap-6px u-font-size-13px">
                        <input type="checkbox" name="backup" value="1" checked>
                        <?= e(L('sys.orphans_backup_label')) ?>
                    </label>
                    <button type="submit" class="btn btn-sm btn-danger">&#128465; <?= e(L('sys.orphans_cleanup_btn')) ?></button>
                </form>
                <span class="u-font-size-12px u-color-text-dim"><?= e(L('sys.orphans_backup_hint')) ?></span>
            </div>
            <div class="table-wrap">
                <table class="data">
                    <thead><tr><th><?= e(L('sys.col_file')) ?></th><th><?= e(L('sys.col_size')) ?></th></tr></thead>
                    <tbody>
                    <?php foreach (array_slice($orphans['files'], 0, 50) as $f): ?>
                        <tr>
                            <td class="mono"><?= e((string)$f['name']) ?></td>
                            <td><?= e(monitoring_format_bytes((int)$f['size'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if (count($orphans['files']) > 50): ?>
                <p class="u-margin-8px-0-0 u-font-size-12px u-color-text-dim">… <?= count($orphans['files']) - 50 ?></p>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</div>

<div class="card">
    <div class="u-display-flex u-flex-wrap-wrap u-gap-10px u-align-items-center u-justify-content-space-between u-margin-bottom-10px">
        <h3 class="u-margin-0"><?= e(L('sys.log_heading')) ?> <span class="u-font-weight-normal u-color-text-dim">(<?= e(L('sys.log_total', number_format((int)$logInfo['total'], 0, ',', '.'))) ?>)</span></h3>
        <?php if ($logInfo['total'] > 0): ?>
            <form class="u-margin-0" method="post" action="admin.php?section=system"
                  data-confirm="<?= e(L('sys.log_confirm_clear')) ?>">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="clear_errors">
                <button type="submit" class="btn btn-sm btn-danger"><?= e(L('sys.log_clear')) ?></button>
            </form>
        <?php endif; ?>
    </div>
    <?php if (!$logInfo['rows']): ?>
        <p class="u-margin-0 u-color-text-dim u-font-size-13px"><?= e(L('sys.log_empty')) ?></p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data">
                <thead><tr>
                    <th><?= e(L('sys.log_col_time')) ?></th>
                    <th><?= e(L('sys.log_col_level')) ?></th>
                    <th><?= e(L('sys.log_col_source')) ?></th>
                    <th><?= e(L('sys.log_col_message')) ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($logInfo['rows'] as $er): ?>
                    <tr>
                        <td class="u-white-space-nowrap"><?= e($fmtTime((string)$er['created_at'])) ?></td>
                        <td><span class="stat-pill <?= in_array((string)$er['level'], ['critical', 'error'], true) ? 'stat-bad' : 'stat-warn' ?>"><?= e((string)$er['level']) ?></span></td>
                        <td><?= e((string)$er['source']) ?></td>
                        <td>
                            <?= e((string)$er['message']) ?>
                            <?php
                            $meta = [];
                            if ((string)$er['file'] !== '') {
                                $meta[] = (string)$er['file'] . ((int)$er['line'] > 0 ? ':' . (int)$er['line'] : '');
                            }
                            if ((string)$er['request_uri'] !== '') {
                                $meta[] = (string)$er['request_uri'];
                            }
                            if ($er['user_id'] !== null) {
                                $meta[] = L('sys.log_user', (string)$er['user_id']);
                            }
                            if ((string)$er['ip'] !== '') {
                                $meta[] = (string)$er['ip'];
                            }
                            ?>
                            <?php if ($meta): ?>
                                <br><small class="u-color-text-dim"><?= e(implode(' · ', $meta)) ?></small>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
