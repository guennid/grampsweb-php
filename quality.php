<?php
/**
 * Datenqualitaetszentrum: Pruefberichte mit Filter, Direktlinks und CSV-Export.
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/quality_lib.php';
require_login();
if (is_privacy_restricted()) {
    privacy_deny_page('privacy.area_denied');
}
$pdo = db();
$only = (string)($_GET['check'] ?? '');

if (($_GET['export'] ?? '') === 'csv') {
    $csv = quality_export_csv($pdo, $only);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="datenqualitaet-' . date('Y-m-d') . '.csv"');
    header('Content-Length: ' . strlen($csv));
    echo $csv;
    exit;
}

$checks = quality_checks_cached($pdo);
if ($only !== '' && !isset($checks[$only])) {
    $only = '';
}
$visible = $only !== '' ? [$only => $checks[$only]] : $checks;
$totalIssues = 0;
foreach ($checks as $chk) {
    $totalIssues += (int)$chk['count'];
}

$page_title = L('quality.title');
$active = 'quality';
include __DIR__ . '/includes/header.php';
?>
<div class="card">
    <h2 class="u-margin-0-0-4px u-font-size-18px">&#9989; <?= e(L('quality.title')) ?></h2>
    <p class="u-margin-0-0-12px u-font-size-13px u-color-text-dim"><?= e(L('quality.intro')) ?></p>
    <div class="stat-grid u-margin-bottom-12px">
        <div class="stat-tile">
            <div class="stat-tile-label"><?= e(L('quality.total_checks')) ?></div>
            <div class="stat-tile-value"><?= count($checks) ?></div>
        </div>
        <div class="stat-tile">
            <div class="stat-tile-label"><?= e(L('quality.total_issues')) ?></div>
            <div class="stat-tile-value"><?= e(number_format($totalIssues, 0, ',', '.')) ?></div>
        </div>
    </div>
    <form method="get" action="quality.php" class="u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-center u-margin-0">
        <label for="quality-check" class="u-font-size-13px u-color-text-dim"><?= e(L('quality.filter')) ?>:</label>
        <select id="quality-check" name="check" class="u-padding-6px-8px u-border-1px-solid-border u-border-radius-8px u-font-inherit u-font-size-13px u-background-fff" data-auto-submit="1">
            <option value=""><?= e(L('quality.all_checks')) ?></option>
            <?php foreach ($checks as $key => $chk): ?>
                <option value="<?= e($key) ?>"<?= $only === $key ? ' selected' : '' ?>>
                    <?= e(L($chk['label_key'])) ?> (<?= (int)$chk['count'] ?>)
                </option>
            <?php endforeach; ?>
        </select>
        <noscript><button type="submit" class="btn btn-sm"><?= e(L('common.filter')) ?></button></noscript>
        <a class="btn btn-sm btn-outline" href="quality.php?export=csv<?= $only !== '' ? '&amp;check=' . urlencode($only) : '' ?>">&#11015; <?= e(L('quality.export_csv')) ?></a>
        <a class="btn btn-sm btn-outline" href="duplicates.php">&#128269; <?= e(L('nav.duplicates')) ?></a>
    </form>
</div>

<?php foreach ($visible as $key => $chk):
    $sev = (string)$chk['severity'];
    $pill = $sev === 'ok' ? 'stat-ok' : ($sev === 'bad' ? 'stat-bad' : 'stat-warn');
?>
<div class="card" id="check-<?= e($key) ?>">
    <div class="u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-center u-margin-bottom-6px">
        <h3 class="u-margin-0"><?= e(L($chk['label_key'])) ?></h3>
        <span class="stat-pill <?= e($pill) ?>"><?= e(number_format((int)$chk['count'], 0, ',', '.')) ?></span>
        <a class="btn btn-sm btn-ghost" href="quality.php?export=csv&amp;check=<?= e($key) ?>"><?= e(L('quality.export_csv')) ?></a>
    </div>
    <p class="u-margin-0-0-10px u-font-size-13px u-color-text-dim"><?= e(L($chk['desc_key'])) ?></p>
    <?php if (!$chk['items']): ?>
        <p class="u-margin-0 u-color-text-dim u-font-size-13px"><?= e(L('quality.no_items')) ?></p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data">
                <thead><tr>
                    <th><?= e(L('crud.gramps_id')) ?></th>
                    <th><?= e(L('quality.col_item')) ?></th>
                    <th><?= e(L('quality.col_detail')) ?></th>
                    <th><?= e(L('common.actions')) ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($chk['items'] as $it): ?>
                    <tr>
                        <td class="mono"><?= e($it['gramps_id'] !== '' ? $it['gramps_id'] : '–') ?></td>
                        <td><?= e($it['title']) ?></td>
                        <td><?= e($it['detail']) ?></td>
                        <td class="u-white-space-nowrap">
                            <?php if ($it['url'] !== ''): ?>
                                <a class="btn btn-sm btn-outline" href="<?= e($it['url']) ?>"><?= e(L('common.view')) ?></a>
                            <?php endif; ?>
                            <?php if ($it['edit'] !== '' && is_editor()): ?>
                                <a class="btn btn-sm btn-outline" href="<?= e($it['edit']) ?>"><?= e(L('common.edit')) ?></a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ((int)$chk['count'] > count($chk['items'])): ?>
            <p class="u-margin-8px-0-0 u-font-size-12px u-color-text-dim"><?= e(L('quality.more_items', (string)((int)$chk['count'] - count($chk['items'])))) ?></p>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?php endforeach; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
