<?php
/**
 * DNA-Chromosomenbrowser und Match-Cluster.
 * Zeigt DNA-Segmente je Chromosom sowie nach gemeinsamem Vorfahren
 * gruppierte Match-Cluster. Zugriff nur admin/editor/viewer.
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/dna_lib.php';
require_once __DIR__ . '/includes/dna_import_lib.php';
require_login();
if (is_privacy_restricted()) {
    privacy_deny_page('privacy.dna_denied');
}
dna_ensure_schema();

$pdo = db();
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $postAction = (string)($_POST['action'] ?? '');
    $postTestId = (int)($_POST['test_id'] ?? 0);
    if ($postAction === 'leeds_recompute' && $postTestId > 0) {
        $lr = dna_leeds_recompute($pdo, $postTestId);
        header('Location: dna_chromosomes.php?test_id=' . $postTestId
            . '&msg=leeds_recomputed&assigned=' . (int)($lr['assigned'] ?? 0)
            . '&unassigned=' . (int)($lr['unassigned'] ?? 0) . '#leeds');
        exit;
    }
    if ($postAction === 'leeds_set_group') {
        $mid = (int)($_POST['match_id'] ?? 0);
        $lr = dna_leeds_set_manual($pdo, $mid, $_POST['group'] ?? '');
        if (!empty($lr['ok'])) {
            header('Location: dna_chromosomes.php?test_id=' . (int)$lr['test_id'] . '&msg=leeds_saved#leeds');
        } else {
            header('Location: dna_chromosomes.php?test_id=' . $postTestId . '&msg=not_found#leeds');
        }
        exit;
    }
}

$testId = (int)($_GET['test_id'] ?? 0);
$tests = $pdo->query('SELECT id, name FROM dna_tests ORDER BY name, id')->fetchAll();
if ($testId > 0 && !in_array($testId, array_map('intval', array_column($tests, 'id')), true)) {
    $testId = 0;
}
$chromosome = strtoupper(trim((string)($_GET['chromosome'] ?? '')));
if ($chromosome !== '' && !in_array($chromosome, dna_chromosomes(), true)) {
    $chromosome = '';
}
$export = (string)($_GET['export'] ?? '');
if (in_array($export, ['segments', 'clusters', 'leeds', 'shared'], true)) {
    if ($export === 'segments') {
        $csv = dna_segments_csv($pdo, $testId, $chromosome);
        $prefix = 'dna-segmente-';
    } elseif ($export === 'clusters') {
        $csv = dna_clusters_csv($pdo, $testId);
        $prefix = 'dna-cluster-';
    } elseif ($export === 'leeds') {
        $csv = dna_leeds_csv($pdo, $testId);
        $prefix = 'dna-leeds-';
    } else {
        $csv = dna_shared_edges_csv($pdo, $testId);
        $prefix = 'dna-shared-matches-';
    }
    $filename = $prefix . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($csv));
    echo $csv;
    exit;
}
$segmentsByChr = dna_chromosome_data($pdo, $testId, $chromosome);
$clusters = dna_match_clusters($pdo, $testId);
$leeds = $testId > 0 ? dna_leeds_view($pdo, $testId) : null;
$flash = '';
$msg = (string)($_GET['msg'] ?? '');
if ($msg === 'leeds_recomputed') {
    $flash = L('dna.leeds_recomputed', (string)(int)($_GET['assigned'] ?? 0), (string)(int)($_GET['unassigned'] ?? 0));
} elseif ($msg === 'leeds_saved') {
    $flash = L('dna.leeds_saved');
} elseif ($msg === 'not_found') {
    $flash = L('dna.msg_not_found');
}
$chromLengths = dna_chromosome_lengths();
$segmentTotal = 0;
foreach ($segmentsByChr as $rows) {
    $segmentTotal += count($rows);
}

$page_title = L('dna.chromosomes_title');
$active = 'dna';
include __DIR__ . '/includes/header.php';
?>
<div class="card">
    <h2 class="u-margin-0-0-4px u-font-size-18px">&#129516; <?= e(L('dna.chromosomes_title')) ?></h2>
    <p class="u-margin-0-0-12px u-font-size-13px u-color-text-dim"><?= e(L('dna.chromosomes_intro')) ?></p>
    <form method="get" action="dna_chromosomes.php" class="u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-center u-margin-0-0-10px">
        <label for="dna-chr-test" class="u-font-size-13px u-color-text-dim"><?= e(L('dna.col_test')) ?>:</label>
        <select id="dna-chr-test" name="test_id" class="u-padding-6px-8px u-border-1px-solid-border u-border-radius-8px u-font-inherit u-font-size-13px u-background-fff" data-auto-submit="1">
            <option value="0"><?= e(L('common.all')) ?></option>
            <?php foreach ($tests as $t): ?>
                <option value="<?= (int)$t['id'] ?>"<?= $testId === (int)$t['id'] ? ' selected' : '' ?>><?= e((string)$t['name']) ?></option>
            <?php endforeach; ?>
        </select>
        <label for="dna-chr-chrom" class="u-font-size-13px u-color-text-dim"><?= e(L('dna.filter_chromosome')) ?>:</label>
        <select id="dna-chr-chrom" name="chromosome" class="u-padding-6px-8px u-border-1px-solid-border u-border-radius-8px u-font-inherit u-font-size-13px u-background-fff" data-auto-submit="1">
            <option value=""><?= e(L('common.all')) ?></option>
            <?php foreach (dna_chromosomes() as $chr): ?>
                <option value="<?= e($chr) ?>"<?= $chromosome === $chr ? ' selected' : '' ?>><?= e($chr) ?></option>
            <?php endforeach; ?>
        </select>
        <noscript><button type="submit" class="btn btn-sm"><?= e(L('common.filter')) ?></button></noscript>
        <span class="u-font-size-12px u-color-text-dim"><?= e(L('dna.chromosomes_segments', (string)$segmentTotal)) ?></span>
    </form>
    <div class="u-display-flex u-flex-wrap-wrap u-gap-8px">
        <a class="btn btn-sm btn-outline"
           href="dna_chromosomes.php?export=segments&amp;test_id=<?= (int)$testId ?><?= $chromosome !== '' ? '&amp;chromosome=' . urlencode($chromosome) : '' ?>">
            &#11015; <?= e(L('dna.export_segments')) ?>
        </a>
        <a class="btn btn-sm btn-outline"
           href="dna_chromosomes.php?export=clusters&amp;test_id=<?= (int)$testId ?>">
            &#11015; <?= e(L('dna.export_clusters')) ?>
        </a>
        <a class="btn btn-sm btn-outline"
           href="dna_chromosomes.php?export=leeds&amp;test_id=<?= (int)$testId ?>">
            &#11015; <?= e(L('dna.leeds_export')) ?>
        </a>
        <a class="btn btn-sm btn-outline"
           href="dna_chromosomes.php?export=shared&amp;test_id=<?= (int)$testId ?>">
            &#11015; <?= e(L('dna.export_shared')) ?>
        </a>
    </div>
</div>

<?= dna_tabs_html('chromosomes') ?>

<?php if ($flash !== ''): ?>
    <div class="success-box u-margin-bottom-12px"><?= e($flash) ?></div>
<?php endif; ?>

<div class="card">
    <h3 class="u-margin-top-0"><?= e(L('dna.browser_heading')) ?></h3>
    <?php if ($segmentTotal === 0): ?>
        <p class="u-margin-0 u-color-text-dim u-font-size-13px"><?= e(L('dna.browser_empty')) ?></p>
    <?php else: ?>
        <p class="u-margin-0-0-12px u-font-size-12px u-color-text-dim"><?= e(L('dna.browser_hint')) ?></p>
        <?php foreach (dna_chromosomes() as $chr):
            if (empty($segmentsByChr[$chr])) {
                continue;
            }
            $lenMb = (float)($chromLengths[$chr] ?? 150);
            $lenBp = max(1, (int)round($lenMb * 1000000));
        ?>
            <div class="dna-chrom-row">
                <div class="dna-chrom-label">
                    <strong>Chr <?= e($chr) ?></strong>
                    <span class="u-color-text-dim u-font-size-12px"><?= e((string)$lenMb) ?> Mbp</span>
                </div>
                <div class="dna-chrom-track">
                    <?php foreach ($segmentsByChr[$chr] as $seg):
                        $start = max(0, (int)$seg['start_pos']);
                        $end = max($start + 1, (int)$seg['end_pos']);
                        $left = min(99.5, max(0.0, $start / $lenBp * 100));
                        $width = min(100.0 - $left, max(0.5, ($end - $start) / $lenBp * 100));
                        $colorIdx = (int)$seg['match_id'] % 8;
                        $tip = (string)$seg['match_name'] . ' · ' . number_format($start, 0, ',', '.')
                             . '–' . number_format($end, 0, ',', '.')
                             . ($seg['cm'] !== null ? ' · ' . dna_format_cm($seg['cm']) . ' cM' : '');
                    ?>
                        <a class="dna-seg dna-seg-c<?= $colorIdx ?>" href="dna_match_edit.php?id=<?= (int)$seg['match_id'] ?>"
                           title="<?= e($tip) ?>" aria-label="<?= e($tip) ?>"
                           data-css="<?= e(json_encode(['left' => round($left, 2) . '%', 'width' => round($width, 2) . '%'])) ?>"></a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<div class="card" id="leeds">
    <h3 class="u-margin-top-0"><?= e(L('dna.leeds_heading')) ?></h3>
    <p class="u-margin-0-0-10px u-font-size-13px u-color-text-dim"><?= e(L('dna.leeds_intro')) ?></p>
    <?php if ($testId <= 0): ?>
        <p class="u-margin-0 u-color-text-dim u-font-size-13px"><?= e(L('dna.leeds_choose_test')) ?></p>
    <?php else: ?>
        <form method="post" action="dna_chromosomes.php" class="u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-center u-margin-0-0-10px">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="leeds_recompute">
            <input type="hidden" name="test_id" value="<?= (int)$testId ?>">
            <button type="submit" class="btn btn-sm btn-outline">&#8635; <?= e(L('dna.leeds_recompute')) ?></button>
            <span class="u-font-size-12px u-color-text-dim"><?= e(L('dna.leeds_graph_hint')) ?></span>
        </form>
        <?php if (!$leeds || empty($leeds['ok'])): ?>
            <p class="u-margin-0 u-color-text-dim u-font-size-13px"><?= e(L('dna.leeds_no_matches')) ?></p>
        <?php else: ?>
            <?php if ((int)$leeds['assigned'] <= 0): ?>
                <p class="u-margin-0-0-10px u-color-text-dim u-font-size-13px"><?= e(L('dna.leeds_hint_empty')) ?></p>
            <?php endif; ?>
            <div class="table-wrap">
                <table class="data">
                    <thead><tr>
                        <th><?= e(L('dna.leeds_group_col')) ?></th>
                        <th><?= e(L('dna.col_matches')) ?></th>
                        <th><?= e(L('dna.cluster_total_cm')) ?></th>
                        <th><?= e(L('dna.cluster_members')) ?></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($leeds['groups'] as $g => $grp): ?>
                        <tr>
                            <td><strong><?= e(L('dna.leeds_group', (string)$g)) ?></strong></td>
                            <td><?= (int)$grp['count'] ?></td>
                            <td><?= e(dna_format_cm($grp['total_cm'])) ?> cM</td>
                            <td>
                                <?php if (!$grp['matches']): ?>
                                    <span class="u-color-text-dim">&ndash;</span>
                                <?php else: ?>
                                    <?php foreach ($grp['matches'] as $cm): ?>
                                        <a href="dna_match_edit.php?id=<?= (int)$cm['id'] ?>" class="tag-chip"><?= e((string)$cm['name']) ?></a>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="u-margin-8px-0-0 u-font-size-12px u-color-text-dim">
                <?= e(L('dna.leeds_unassigned')) ?>: <?= (int)$leeds['unassigned'] ?>
            </p>
            <?php if (!empty($leeds['matches'])): ?>
            <details class="u-margin-top-12px">
                <summary><strong><?= e(L('dna.leeds_manual_heading')) ?></strong></summary>
                <p class="u-margin-8px-0-8px u-font-size-12px u-color-text-dim"><?= e(L('dna.leeds_manual_hint')) ?></p>
                <div class="table-wrap">
                    <table class="data">
                        <thead><tr>
                            <th><?= e(L('dna.col_match')) ?></th>
                            <th><?= e(L('dna.col_shared_cm')) ?></th>
                            <th><?= e(L('dna.leeds_source')) ?></th>
                            <th><?= e(L('dna.leeds_group_col')) ?></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($leeds['matches'] as $lm): ?>
                            <tr>
                                <td><a href="dna_match_edit.php?id=<?= (int)$lm['id'] ?>"><?= e((string)$lm['name']) ?></a></td>
                                <td><?= $lm['shared_cm'] !== null ? e(dna_format_cm($lm['shared_cm'])) . ' cM' : '&ndash;' ?></td>
                                <td>
                                    <?php if ($lm['leeds_group'] !== null): ?>
                                        <span class="u-font-size-12px u-color-text-dim">
                                            <?= e((int)$lm['leeds_manual'] === 1 ? L('dna.leeds_manual_badge') : L('dna.leeds_auto_badge')) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="u-font-size-12px u-color-text-dim">&ndash;</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <form method="post" action="dna_chromosomes.php" class="u-display-flex u-gap-6px u-align-items-center">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="action" value="leeds_set_group">
                                        <input type="hidden" name="test_id" value="<?= (int)$testId ?>">
                                        <input type="hidden" name="match_id" value="<?= (int)$lm['id'] ?>">
                                        <label class="sr-only" for="leeds-g-<?= (int)$lm['id'] ?>"><?= e(L('dna.leeds_group_col')) ?></label>
                                        <select id="leeds-g-<?= (int)$lm['id'] ?>" name="group">
                                            <option value=""><?= e(L('dna.leeds_auto_option')) ?></option>
                                            <?php for ($g = 1; $g <= 4; $g++): ?>
                                                <option value="<?= $g ?>"<?= (int)$lm['leeds_group'] === $g ? ' selected' : '' ?>><?= e(L('dna.leeds_group', (string)$g)) ?></option>
                                            <?php endfor; ?>
                                        </select>
                                        <button type="submit" class="btn btn-sm btn-outline"><?= e(L('dna.leeds_set')) ?></button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </details>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</div>

<div class="card">
    <h3 class="u-margin-top-0"><?= e(L('dna.clusters_heading')) ?></h3>
    <?php if (!$clusters): ?>
        <p class="u-margin-0 u-color-text-dim u-font-size-13px"><?= e(L('dna.clusters_empty')) ?></p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data">
                <thead><tr>
                    <th><?= e(L('dna.cluster_col')) ?></th>
                    <th><?= e(L('dna.cluster_type')) ?></th>
                    <th><?= e(L('dna.col_matches')) ?></th>
                    <th><?= e(L('dna.cluster_total_cm')) ?></th>
                    <th><?= e(L('dna.cluster_members')) ?></th>
                </tr></thead>
                <tbody>
                <?php foreach ($clusters as $cl): ?>
                    <tr>
                        <td><strong><?= e((string)$cl['label']) ?></strong></td>
                        <td>
                            <?= e($cl['type'] === 'ancestor' ? L('dna.cluster_type_ancestor')
                                : ($cl['type'] === 'name' ? L('dna.cluster_type_name') : L('dna.cluster_type_unknown'))) ?>
                        </td>
                        <td><?= (int)$cl['count'] ?></td>
                        <td><?= e(dna_format_cm($cl['total_cm'])) ?> cM</td>
                        <td>
                            <?php foreach ($cl['matches'] as $cm): ?>
                                <a href="dna_match_edit.php?id=<?= (int)$cm['id'] ?>" class="tag-chip"><?= e((string)$cm['name']) ?></a>
                            <?php endforeach; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
