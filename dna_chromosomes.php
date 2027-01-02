<?php
/**
 * DNA-Chromosomenbrowser und Match-Cluster.
 * Zeigt DNA-Segmente je Chromosom sowie nach gemeinsamem Vorfahren
 * gruppierte Match-Cluster. Zugriff nur admin/editor/viewer.
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/dna_lib.php';
require_login();
if (is_privacy_restricted()) {
    privacy_deny_page('privacy.dna_denied');
}
dna_ensure_schema();

$pdo = db();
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
if ($export === 'segments' || $export === 'clusters') {
    $csv = $export === 'segments'
        ? dna_segments_csv($pdo, $testId, $chromosome)
        : dna_clusters_csv($pdo, $testId);
    $filename = ($export === 'segments' ? 'dna-segmente-' : 'dna-cluster-') . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($csv));
    echo $csv;
    exit;
}
$segmentsByChr = dna_chromosome_data($pdo, $testId, $chromosome);
$clusters = dna_match_clusters($pdo, $testId);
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
    </div>
</div>

<?= dna_tabs_html('chromosomes') ?>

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
