<?php
/**
 * DNA-Verwaltung: Uebersicht und Liste der DNA-Tests.
 * Erfassen/Bearbeiten nur fuer Redakteure (admin/editor); viewer liest;
 * Gaeste und oeffentliche Lese-Links haben keinen Zugriff (genetische Daten).
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/dna_lib.php';
require_login();
if (is_privacy_restricted()) {
    privacy_deny_page('privacy.dna_denied');
}
dna_ensure_schema();

$pdo   = db();
$stats = dna_stats($pdo);
$tests = dna_tests_list($pdo);

$msgMap = [
    'test_saved'   => 'dna.msg_test_saved',
    'test_deleted' => 'dna.msg_test_deleted',
    'not_found'    => 'dna.msg_not_found',
];
$flash = '';
$msg = (string)($_GET['msg'] ?? '');
if (isset($msgMap[$msg])) {
    $flash = L($msgMap[$msg]);
}

$page_title = L('dna.title');
$active     = 'dna';
include __DIR__ . '/includes/header.php';
?>

<div class="card">
    <h2 class="u-margin-0-0-4px u-font-size-18px">&#129516; <?= e(L('dna.title')) ?></h2>
    <p class="u-margin-0-0-14px u-font-size-13px u-color-text-dim"><?= e(L('dna.intro')) ?></p>
    <div class="stat-grid">
        <div class="stat-tile">
            <div class="stat-tile-label"><?= e(L('dna.stat_tests')) ?></div>
            <div class="stat-tile-value"><?= (int)$stats['tests'] ?></div>
        </div>
        <div class="stat-tile">
            <div class="stat-tile-label"><?= e(L('dna.stat_tests_linked')) ?></div>
            <div class="stat-tile-value"><?= (int)$stats['tests_linked'] ?></div>
        </div>
        <div class="stat-tile">
            <div class="stat-tile-label"><?= e(L('dna.stat_matches')) ?></div>
            <div class="stat-tile-value"><?= (int)$stats['matches'] ?></div>
        </div>
        <div class="stat-tile">
            <div class="stat-tile-label"><?= e(L('dna.stat_matches_linked')) ?></div>
            <div class="stat-tile-value"><?= (int)$stats['matches_linked'] ?></div>
        </div>
    </div>
</div>

<?= dna_tabs_html('tests') ?>

<?php if ($flash !== ''): ?>
    <div class="success-box u-margin-bottom-12px"><?= e($flash) ?></div>
<?php endif; ?>

<div class="card">
    <div class="page-actions u-margin-bottom-12px">
        <div>
            <h3 class="u-margin-0"><?= e(L('dna.tests_heading')) ?></h3>
            <p class="u-margin-4px-0-0 u-font-size-13px u-color-text-dim"><?= e(L('dna.tests_intro')) ?></p>
        </div>
        <?php if (is_editor()): ?>
            <a class="btn" href="dna_test_edit.php">&#43; <?= e(L('dna.new_test')) ?></a>
        <?php endif; ?>
    </div>

    <?php if (!$tests): ?>
        <p class="u-margin-0 u-color-text-dim"><?= e(L('dna.tests_empty')) ?></p>
        <?php if (is_editor()): ?>
            <p class="u-margin-8px-0-0 u-font-size-13px u-color-text-dim"><?= e(L('dna.tests_empty_hint')) ?></p>
        <?php endif; ?>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data">
                <thead>
                    <tr>
                        <th><?= e(L('dna.col_test')) ?></th>
                        <th><?= e(L('dna.col_provider_type')) ?></th>
                        <th><?= e(L('dna.col_person')) ?></th>
                        <th><?= e(L('dna.col_kit')) ?></th>
                        <th><?= e(L('dna.col_date')) ?></th>
                        <th><?= e(L('dna.col_matches')) ?></th>
                        <?php if (is_editor()): ?>
                            <th class="u-width-300px"><?= e(L('common.actions')) ?></th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($tests as $t):
                    $tid = (int)$t['id'];
                    $prow = [
                        'gramps_id'  => (string)($t['person_gramps_id'] ?? ''),
                        'prefix'     => (string)($t['person_prefix'] ?? ''),
                        'given_name' => (string)($t['person_given'] ?? ''),
                        'surname'    => (string)($t['person_surname'] ?? ''),
                    ];
                    $pname = dna_person_name($prow);
                    $notes = dna_excerpt($t['notes'] !== null ? (string)$t['notes'] : '', 120);
                    $matchCount = (int)$t['match_count'];
                    $linkedCount = (int)$t['linked_count'];
                ?>
                    <tr>
                        <td>
                            <strong>
                                <?php if (is_editor()): ?>
                                    <a href="dna_test_edit.php?id=<?= $tid ?>"><?= e((string)$t['name']) ?></a>
                                <?php else: ?>
                                    <?= e((string)$t['name']) ?>
                                <?php endif; ?>
                            </strong>
                            <?php if ($notes !== ''): ?>
                                <div class="u-margin-4px-0-0 u-font-size-12px u-color-text-dim"><?= e($notes) ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?= e(dna_provider_label((string)$t['provider'])) ?><br>
                            <span class="u-font-size-12px u-color-text-dim"><?= e(dna_test_type_label((string)$t['test_type'])) ?></span>
                        </td>
                        <td>
                            <?php if (!empty($t['person_id']) && $pname !== ''): ?>
                                <a href="person.php?id=<?= (int)$t['person_id'] ?>"><?= e($pname) ?></a>
                            <?php else: ?>
                                <span class="u-color-text-dim"><?= e(L('dna.unlinked')) ?></span>
                            <?php endif; ?>
                        </td>
                        <td><?= trim((string)$t['kit_id']) !== '' ? e((string)$t['kit_id']) : '&ndash;' ?></td>
                        <td><?= !empty($t['test_date']) ? e(fmt_date((string)$t['test_date'])) : '&ndash;' ?></td>
                        <td>
                            <a href="dna_matches.php?test_id=<?= $tid ?>"><?= $matchCount ?></a>
                            <?php if ($linkedCount > 0): ?>
                                <span class="u-font-size-12px u-color-text-dim">(<?= e(Lp('dna.linked_count', $linkedCount, (string)$linkedCount)) ?>)</span>
                            <?php endif; ?>
                        </td>
                        <?php if (is_editor()): ?>
                            <td>
                                <div class="u-display-flex u-gap-6px u-flex-wrap-wrap">
                                    <a class="btn btn-sm btn-outline" href="dna_test_edit.php?id=<?= $tid ?>"><?= e(L('common.edit')) ?></a>
                                    <a class="btn btn-sm btn-outline" href="dna_matches.php?test_id=<?= $tid ?>"><?= e(L('dna.tab_matches')) ?></a>
                                    <a class="btn btn-sm btn-outline" href="dna_import.php?test_id=<?= $tid ?>"><?= e(L('dna.import_link')) ?></a>
                                </div>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
