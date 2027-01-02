<?php
/**
 * DNA-Matches: durchsuchbare/filterbare Liste mit zugeordneten Personen
 * und berechneten gemeinsamen Vorfahren. Bearbeiten nur fuer Redakteure;
 * viewer liest; Gaeste/Lese-Links haben keinen Zugriff.
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/dna_lib.php';
require_login();
if (is_privacy_restricted()) {
    privacy_deny_page('privacy.dna_denied');
}
dna_ensure_schema();

$pdo = db();
$filters = dna_match_filters_from_request($_GET);
$tests = $pdo->query('SELECT id, name FROM dna_tests ORDER BY name, id')->fetchAll();
$page = max(1, (int)($_GET['page'] ?? 1));
$result = dna_match_search($pdo, $filters, $page, 25);

// Gemeinsame Vorfahren je Zeile berechnen (nur bei beidseitiger Zuordnung)
foreach ($result['rows'] as &$m) {
    $m['common'] = null;
    $testPersonId = (int)($m['test_person_id'] ?? 0);
    $matchPersonId = (int)($m['person_id'] ?? 0);
    if ($testPersonId > 0 && $matchPersonId > 0) {
        $m['common'] = dna_common_ancestors($pdo, $testPersonId, $matchPersonId);
    }
}
unset($m);

$msgMap = [
    'match_deleted' => 'dna.msg_match_deleted',
    'not_found'     => 'dna.msg_not_found',
];
$flash = '';
$msg = (string)($_GET['msg'] ?? '');
if ($msg === 'imported') {
    $flash = L('dna.import_done',
        (string)(int)($_GET['new'] ?? 0),
        (string)(int)($_GET['dup'] ?? 0),
        (string)(int)($_GET['invalid'] ?? 0),
        (string)(int)($_GET['assigned'] ?? 0));
} elseif (isset($msgMap[$msg])) {
    $flash = L($msgMap[$msg]);
}

$newMatchHref = 'dna_match_edit.php' . ($filters['test_id'] > 0 ? '?test_id=' . $filters['test_id'] : '');
$page_title = L('dna.matches_title');
$active     = 'dna';
include __DIR__ . '/includes/header.php';
?>

<?= dna_tabs_html('matches') ?>

<?php if ($flash !== ''): ?>
    <div class="success-box u-margin-bottom-12px"><?= e($flash) ?></div>
<?php endif; ?>

<div class="card">
    <div class="page-actions u-margin-bottom-0">
        <div>
            <h2 class="u-margin-0-0-4px u-font-size-18px">&#128279; <?= e(L('dna.matches_title')) ?></h2>
            <p class="u-margin-0 u-font-size-13px u-color-text-dim"><?= e(L('dna.matches_intro')) ?></p>
        </div>
        <?php if (is_editor()): ?>
            <div class="u-display-flex u-gap-8px u-flex-wrap-wrap">
                <a class="btn btn-outline" href="dna_import.php<?= $filters['test_id'] > 0 ? '?test_id=' . (int)$filters['test_id'] : '' ?>">&#11015; <?= e(L('dna.import_link')) ?></a>
                <a class="btn" href="<?= e($newMatchHref) ?>">&#43; <?= e(L('dna.new_match')) ?></a>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="card">
    <form method="get" action="dna_matches.php" class="search-filters">
        <div class="search-field search-field-wide">
            <label for="dna-q"><?= e(L('dna.filter_q')) ?></label>
            <input type="search" id="dna-q" name="q" value="<?= e($filters['q']) ?>" maxlength="100"
                   placeholder="<?= e(L('dna.filter_q_placeholder')) ?>">
        </div>
        <div class="search-field">
            <label for="dna-test"><?= e(L('dna.filter_test')) ?></label>
            <select id="dna-test" name="test_id">
                <option value=""><?= e(L('dna.filter_all_tests')) ?></option>
                <?php foreach ($tests as $t): ?>
                    <option value="<?= (int)$t['id'] ?>"<?= (int)$filters['test_id'] === (int)$t['id'] ? ' selected' : '' ?>>
                        <?= e((string)$t['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="search-field">
            <label for="dna-linked"><?= e(L('dna.filter_linked')) ?></label>
            <select id="dna-linked" name="linked">
                <option value=""><?= e(L('dna.filter_all')) ?></option>
                <option value="1"<?= $filters['linked'] === '1' ? ' selected' : '' ?>><?= e(L('dna.filter_linked_only')) ?></option>
                <option value="0"<?= $filters['linked'] === '0' ? ' selected' : '' ?>><?= e(L('dna.filter_unlinked_only')) ?></option>
            </select>
        </div>
        <div class="search-field">
            <label for="dna-min-cm"><?= e(L('dna.filter_min_cm')) ?></label>
            <input type="number" id="dna-min-cm" name="min_cm" min="0" step="0.1"
                   value="<?= $filters['min_cm'] !== null ? e(dna_decimal_input($filters['min_cm'])) : '' ?>">
        </div>
        <div class="search-field">
            <label for="dna-max-cm"><?= e(L('dna.filter_max_cm')) ?></label>
            <input type="number" id="dna-max-cm" name="max_cm" min="0" step="0.1"
                   value="<?= $filters['max_cm'] !== null ? e(dna_decimal_input($filters['max_cm'])) : '' ?>">
        </div>
        <div class="search-field">
            <label for="dna-sort"><?= e(L('dna.filter_sort')) ?></label>
            <select id="dna-sort" name="sort">
                <option value="cm_desc"<?= $filters['sort'] === 'cm_desc' ? ' selected' : '' ?>><?= e(L('dna.sort_cm_desc')) ?></option>
                <option value="cm_asc"<?= $filters['sort'] === 'cm_asc' ? ' selected' : '' ?>><?= e(L('dna.sort_cm_asc')) ?></option>
                <option value="name"<?= $filters['sort'] === 'name' ? ' selected' : '' ?>><?= e(L('dna.sort_name')) ?></option>
                <option value="test"<?= $filters['sort'] === 'test' ? ' selected' : '' ?>><?= e(L('dna.sort_test')) ?></option>
                <option value="newest"<?= $filters['sort'] === 'newest' ? ' selected' : '' ?>><?= e(L('dna.sort_newest')) ?></option>
            </select>
        </div>
        <div class="search-actions">
            <button type="submit" class="btn"><?= e(L('dna.filter_apply')) ?></button>
            <a class="btn btn-outline" href="dna_matches.php"><?= e(L('dna.filter_reset')) ?></a>
        </div>
    </form>
</div>

<div class="card">
    <p class="u-margin-0-0-10px u-font-size-13px u-color-text-dim">
        <?= e(Lp('dna.results_found', (int)$result['total'], (string)$result['total'])) ?>
    </p>

    <?php if (!$result['rows']): ?>
        <p class="u-margin-0 u-color-text-dim"><?= e(L('dna.matches_empty')) ?></p>
        <?php if (is_editor()): ?>
            <p class="u-margin-8px-0-0 u-font-size-13px u-color-text-dim"><?= e(L('dna.matches_empty_hint')) ?></p>
        <?php endif; ?>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data">
                <thead>
                    <tr>
                        <th><?= e(L('dna.col_match')) ?></th>
                        <th><?= e(L('dna.col_test')) ?></th>
                        <th><?= e(L('dna.col_person')) ?></th>
                        <th><?= e(L('dna.col_shared_cm')) ?></th>
                        <th><?= e(L('dna.col_common')) ?></th>
                        <?php if (is_editor()): ?>
                            <th class="u-width-130px"><?= e(L('common.actions')) ?></th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($result['rows'] as $m):
                    $mid = (int)$m['id'];
                    $personRow = [
                        'gramps_id'  => (string)($m['person_gramps_id'] ?? ''),
                        'prefix'     => (string)($m['person_prefix'] ?? ''),
                        'given_name' => (string)($m['person_given'] ?? ''),
                        'surname'    => (string)($m['person_surname'] ?? ''),
                    ];
                    $personName = dna_person_name($personRow);
                    $hasMatchPerson = !empty($m['person_id']);
                    $hasTestPerson = (int)($m['test_person_id'] ?? 0) > 0;
                    $notes = dna_excerpt($m['notes'] !== null ? (string)$m['notes'] : '', 140);
                ?>
                    <tr>
                        <td>
                            <strong><?= e((string)$m['name']) ?></strong>
                            <?php if (trim((string)$m['relationship']) !== ''): ?>
                                <span class="u-font-size-12px u-color-text-dim">&middot; <?= e((string)$m['relationship']) ?></span>
                            <?php endif; ?>
                            <?php if (trim((string)$m['match_url']) !== ''): ?>
                                <div class="u-margin-4px-0-0 u-font-size-12px">
                                    <a href="<?= e((string)$m['match_url']) ?>" target="_blank" rel="noopener noreferrer"><?= e(L('dna.open_match_url')) ?></a>
                                </div>
                            <?php endif; ?>
                            <?php if ($notes !== ''): ?>
                                <div class="u-margin-4px-0-0 u-font-size-12px u-color-text-dim"><?= e($notes) ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <a href="dna_matches.php?test_id=<?= (int)$m['test_id'] ?>"><?= e((string)$m['test_name']) ?></a><br>
                            <span class="u-font-size-12px u-color-text-dim">
                                <?= e(dna_provider_label((string)$m['test_provider'])) ?> &middot; <?= e(dna_test_type_label((string)$m['test_type'])) ?>
                            </span>
                        </td>
                        <td>
                            <?php if ($hasMatchPerson && $personName !== ''): ?>
                                <a href="person.php?id=<?= (int)$m['person_id'] ?>"><?= e($personName) ?></a>
                            <?php elseif ($hasMatchPerson): ?>
                                <span class="u-color-text-dim"><?= e(L('dna.person_missing')) ?></span>
                            <?php else: ?>
                                <span class="u-color-text-dim"><?= e(L('dna.unlinked')) ?></span>
                                <?php if (is_editor()): ?>
                                    <br><a class="u-font-size-12px" href="dna_match_edit.php?id=<?= $mid ?>"><?= e(L('dna.assign_person')) ?></a>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($m['shared_cm'] !== null): ?>
                                <strong><?= e(dna_format_cm($m['shared_cm'])) ?> cM</strong>
                                <?php if ($m['segments'] !== null): ?>
                                    <br><span class="u-font-size-12px u-color-text-dim"><?= e(Lp('dna.segments_count', (int)$m['segments'], (string)(int)$m['segments'])) ?></span>
                                <?php endif; ?>
                                <?php if ($m['longest_cm'] !== null): ?>
                                    <br><span class="u-font-size-12px u-color-text-dim"><?= e(L('dna.longest_cm', dna_format_cm($m['longest_cm']))) ?></span>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="u-color-text-dim">&ndash;</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php
                            if (!$hasTestPerson) {
                                echo '<span class="u-font-size-12px u-color-text-dim">' . e(L('dna.common_missing_test_person')) . '</span>';
                            } elseif (!$hasMatchPerson) {
                                echo '<span class="u-font-size-12px u-color-text-dim">' . e(L('dna.common_missing_match_person')) . '</span>';
                            } else {
                                $common = $m['common'];
                                if (is_array($common) && !empty($common['same_person'])) {
                                    echo '<span class="u-font-size-12px u-color-text-dim">' . e(L('dna.rel.same')) . '</span>';
                                } elseif (!is_array($common) || $common['ancestors'] === []) {
                                    echo '<span class="u-font-size-12px u-color-text-dim">' . e(L('dna.common_none', (string)DNA_MAX_GENERATIONS)) . '</span>';
                                } else {
                                    echo '<div class="u-font-size-12px u-color-text-dim">' . e((string)$common['relationship']) . '</div>';
                                    echo '<ul class="dna-common-list">';
                                    $shown = 0;
                                    foreach ($common['closest'] as $anc) {
                                        if ($shown >= 5) {
                                            break;
                                        }
                                        $shown++;
                                        echo '<li><a href="' . e((string)$anc['url']) . '">' . e((string)$anc['name']) . '</a>'
                                           . ' <span class="u-color-text-dim" title="' . e(L('dna.common_depth_title')) . '">('
                                           . (int)$anc['depth_a'] . '&uarr; / ' . (int)$anc['depth_b'] . '&uarr;)</span></li>';
                                    }
                                    echo '</ul>';
                                    $remaining = (int)$common['common_count'] - $shown;
                                    if ($remaining > 0) {
                                        echo '<span class="u-font-size-12px u-color-text-dim">' . e(Lp('dna.common_more', (int)$remaining, (string)$remaining)) . '</span>';
                                    }
                                }
                            }
                            ?>
                        </td>
                        <?php if (is_editor()): ?>
                            <td>
                                <a class="btn btn-sm btn-outline" href="dna_match_edit.php?id=<?= $mid ?>"><?= e(L('common.edit')) ?></a>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($result['pageCount'] > 1):
            $href = static function (int $p) use ($filters): string {
                $qs = dna_match_filters_query($filters);
                return 'dna_matches.php?' . ($qs !== '' ? $qs . '&' : '') . 'page=' . $p;
            };
            echo pager_nav((int)$result['page'], (int)$result['pageCount'], $href);
        endif; ?>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
