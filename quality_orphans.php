<?php
/**
 * Detailansicht verwaister Verknuepfungen aus dem Datenqualitaetszentrum.
 * Zeigt die konkreten Zeilen einer Verknuepfungsgruppe (Tabelle + Art/Spalte)
 * seitenweise an, damit nachvollziehbar ist, welche Verknuepfungen ins Leere
 * zeigen.
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/quality_lib.php';
require_login();
if (is_privacy_restricted()) {
    privacy_deny_page('privacy.area_denied');
}

$pdo = db();
$table = trim((string)($_GET['table'] ?? ''));
$ref = trim((string)($_GET['ref'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));

if ($table === '') {
    header('Location: quality.php?check=orphan_links');
    exit;
}

$detail = quality_orphan_detail($pdo, $table, $ref, $page, 100);
if (empty($detail['ok'])) {
    http_response_code(404);
}
$tableParam = ['table' => $table, 'ref' => $ref];

$page_title = L('quality.orphan_detail_title');
$active = 'quality';
include __DIR__ . '/includes/header.php';
?>
<div class="card">
    <h2 class="u-margin-0-0-4px u-font-size-18px">&#128279; <?= e(L('quality.orphan_detail_title')) ?></h2>
    <p class="u-margin-0-0-6px u-font-size-13px u-color-text-dim">
        <?= e(L('quality.orphan_detail_intro', $table, $ref)) ?>
    </p>
    <?php if (!empty($detail['ok'])): ?>
        <p class="u-margin-0-0-6px u-font-size-13px">
            <span class="stat-pill <?= (int)$detail['count'] > 0 ? 'stat-bad' : 'stat-ok' ?>">
                <?= e(L('quality.orphan_detail_total', number_format((int)$detail['count'], 0, ',', '.'))) ?>
            </span>
        </p>
        <p class="u-margin-0-0-10px u-font-size-12px u-color-text-dim">
            <?= e(L('quality.orphan_detail_condition')) ?>
        </p>
    <?php endif; ?>
    <p class="u-margin-0">
        <a class="btn btn-sm btn-outline" href="quality.php?check=orphan_links">&larr; <?= e(L('nav.quality')) ?></a>
    </p>
</div>

<?php if (empty($detail['ok'])): ?>
    <div class="card">
        <div class="error-box"><?= e((string)($detail['error'] ?? L('quality.orphan_detail_invalid'))) ?></div>
    </div>
<?php elseif (!$detail['rows']): ?>
    <div class="card">
        <p class="u-margin-0 u-color-text-dim u-font-size-13px"><?= e(L('quality.orphan_detail_empty')) ?></p>
    </div>
<?php else: ?>
    <div class="card">
        <div class="table-wrap">
            <table class="data">
                <thead>
                <tr>
                    <?php foreach ($detail['columns'] as $col): ?>
                        <th><?= e((string)$col) ?></th>
                    <?php endforeach; ?>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($detail['rows'] as $row): ?>
                    <tr>
                        <?php foreach ($detail['columns'] as $col): ?>
                            <?php $val = $row[$col] ?? null; ?>
                            <td class="mono"><?= $val === null ? 'NULL' : e((string)$val) ?></td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ((int)$detail['page_count'] > 1): ?>
            <div class="u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-center u-justify-content-space-between u-margin-top-10px">
                <span>
                    <?php if ((int)$detail['page'] > 1): ?>
                        <a class="btn btn-sm btn-outline"
                           href="quality_orphans.php?<?= e(http_build_query($tableParam + ['page' => (int)$detail['page'] - 1])) ?>">
                            &laquo; <?= e(L('common.page_prev')) ?>
                        </a>
                    <?php endif; ?>
                </span>
                <span class="u-font-size-13px u-color-text-dim">
                    <?= e(L('common.page_of', (string)(int)$detail['page'], (string)(int)$detail['page_count'])) ?>
                </span>
                <span>
                    <?php if ((int)$detail['page'] < (int)$detail['page_count']): ?>
                        <a class="btn btn-sm btn-outline"
                           href="quality_orphans.php?<?= e(http_build_query($tableParam + ['page' => (int)$detail['page'] + 1])) ?>">
                            <?= e(L('common.page_next')) ?> &raquo;
                        </a>
                    <?php endif; ?>
                </span>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
