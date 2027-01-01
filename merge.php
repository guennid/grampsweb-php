<?php
/**
 * Merge-Assistent: zwei Dubletten (Person/Familie/Ort) zusammenfuehren.
 * Jedes fachliche Feld ist einzeln waehlbar (Vorbelegung: Ziel gewinnt),
 * Beziehungen werden vereinigt. Vorschau vor dem Ausfuehren; vollstaendiges
 * Rueckgaengigmachen ueber die Dublettenzentrale (merge_log).
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/merge_lib.php';
require_login();
require_editor();
merge_ensure_schema();

$user  = current_user();
$types = merge_types();
$type  = (string)($_POST['type'] ?? $_GET['type'] ?? 'people');
if (!isset($types[$type])) {
    $type = 'people';
}
$targetId = (int)($_POST['target'] ?? $_GET['target'] ?? 0);
$sourceId = (int)($_POST['source'] ?? $_GET['source'] ?? 0);
$table = $types[$type]['table'];

$error = '';
$planPreview = null;
$previewChoices = null;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        $fields = merge_fields(db(), $type);
        if ($action === 'preview') {
            $choices = [];
            $posted = is_array($_POST['choice'] ?? null) ? $_POST['choice'] : [];
            foreach ($fields as $col => $label) {
                $choices[$col] = (($posted[$col] ?? 'target') === 'source') ? 'source' : 'target';
            }
            $planPreview = merge_build_plan(db(), $type, $targetId, $sourceId, $choices);
            $previewChoices = $choices;
        } elseif ($action === 'merge') {
            $choices = [];
            $decoded = json_decode((string)($_POST['choices_json'] ?? ''), true);
            if (is_array($decoded)) {
                foreach ($fields as $col => $label) {
                    $choices[$col] = (($decoded[$col] ?? 'target') === 'source') ? 'source' : 'target';
                }
            } else {
                $posted = is_array($_POST['choice'] ?? null) ? $_POST['choice'] : [];
                foreach ($fields as $col => $label) {
                    $choices[$col] = (($posted[$col] ?? 'target') === 'source') ? 'source' : 'target';
                }
            }
            $srcPre = merge_fetch_row(db(), $table, $sourceId);
            $tgtPre = merge_fetch_row(db(), $table, $targetId);
            merge_execute(db(), $type, $targetId, $sourceId, $choices, $user);
            $_SESSION['merge_flash'] = [
                'type' => 'ok',
                'text' => L('merge.done',
                    $srcPre ? merge_label(db(), $type, $srcPre) : ('#' . $sourceId),
                    $tgtPre ? merge_label(db(), $type, $tgtPre) : ('#' . $targetId)),
            ];
            header('Location: duplicates.php?type=' . urlencode($type));
            exit;
        }
    } catch (RuntimeException $ex) {
        $error = $ex->getMessage();
    } catch (Throwable $ex) {
        $error = L('merge.err_generic', $ex->getMessage());
    }
}

$targetRow = merge_fetch_row(db(), $table, $targetId);
$sourceRow = merge_fetch_row(db(), $table, $sourceId);
if (!$targetRow || !$sourceRow || $targetId === $sourceId) {
    $error = $error !== '' ? $error : L('merge.err_missing');
}

$fields = merge_fields(db(), $type);
$currentChoices = $previewChoices ?? [];
if (!$currentChoices) {
    foreach ($fields as $col => $label) {
        $currentChoices[$col] = 'target';
    }
}

$page_title = L('merge.page_title');
$active     = 'duplicates';
include __DIR__ . '/includes/header.php';
?>

<p style="margin-top:0">
    <a href="duplicates.php?type=<?= e($type) ?>">&larr; <?= e(L('merge.back_to_duplicates')) ?></a>
</p>

<div class="card">
    <h2 style="margin:0 0 8px;font-size:18px">&#128279; <?= e(L('merge.heading')) ?></h2>
    <p style="margin:0 0 12px;font-size:13px;color:var(--text-dim)"><?= e(L('merge.intro')) ?></p>

    <?php if ($error !== ''): ?>
        <div class="error-box" style="margin-bottom:12px"><?= e($error) ?></div>
    <?php endif; ?>

    <?php if ($targetRow && $sourceRow && $targetId !== $sourceId): ?>
        <div class="grid" style="margin-bottom:14px">
            <div class="card" style="margin:0;box-shadow:none;border:1px solid var(--border)">
                <h3 style="margin:0 0 4px"><?= e(L('merge.target')) ?></h3>
                <strong><?= e(merge_label(db(), $type, $targetRow)) ?></strong>
                <div style="color:var(--text-dim);font-size:12px"><?= e((string)$targetRow['gramps_id']) ?></div>
            </div>
            <div class="card" style="margin:0;box-shadow:none;border:1px solid var(--border)">
                <h3 style="margin:0 0 4px"><?= e(L('merge.source')) ?></h3>
                <strong><?= e(merge_label(db(), $type, $sourceRow)) ?></strong>
                <div style="color:var(--text-dim);font-size:12px"><?= e((string)$sourceRow['gramps_id']) ?></div>
            </div>
        </div>

        <?php if ($planPreview === null): ?>
            <form method="post" action="merge.php">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="preview">
                <input type="hidden" name="type" value="<?= e($type) ?>">
                <input type="hidden" name="target" value="<?= (int)$targetId ?>">
                <input type="hidden" name="source" value="<?= (int)$sourceId ?>">

                <div class="table-wrap">
                    <table class="data">
                        <thead>
                            <tr>
                                <th><?= e(L('merge.col_field')) ?></th>
                                <th><?= e(L('merge.target')) ?> (<?= e((string)$targetRow['gramps_id']) ?>)</th>
                                <th><?= e(L('merge.source')) ?> (<?= e((string)$sourceRow['gramps_id']) ?>)</th>
                                <th><?= e(L('merge.col_choice')) ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($fields as $col => $label):
                                $tRaw = $targetRow[$col] ?? null;
                                $sRaw = $sourceRow[$col] ?? null;
                                $sel = $currentChoices[$col] ?? 'target';
                            ?>
                                <tr>
                                    <td><strong><?= e($label) ?></strong></td>
                                    <td><?= e(merge_display_value(db(), $type, $col, $tRaw)) ?></td>
                                    <td><?= e(merge_display_value(db(), $type, $col, $sRaw)) ?></td>
                                    <td style="white-space:nowrap">
                                        <label style="margin-right:10px;font-size:13px">
                                            <input type="radio" name="choice[<?= e($col) ?>]" value="target"<?= $sel === 'target' ? ' checked' : '' ?>>
                                            <?= e(L('merge.choice_target')) ?>
                                        </label>
                                        <label style="font-size:13px">
                                            <input type="radio" name="choice[<?= e($col) ?>]" value="source"<?= $sel === 'source' ? ' checked' : '' ?>>
                                            <?= e(L('merge.choice_source')) ?>
                                        </label>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p style="margin:10px 0 0;font-size:12px;color:var(--text-dim)"><?= e(L('merge.relations_hint')) ?></p>
                <div class="page-actions" style="margin-top:14px">
                    <button type="submit" class="btn"><?= e(L('merge.preview_button')) ?></button>
                    <a class="btn btn-ghost" href="duplicates.php?type=<?= e($type) ?>"><?= e(L('common.cancel')) ?></a>
                </div>
            </form>
        <?php else: ?>
            <?php
            $warnings = $planPreview['warnings'];
            $counts   = $planPreview['counts'];
            $changes  = $planPreview['target_changes'];
            ?>
            <h3 style="margin:10px 0 6px;font-size:15px"><?= e(L('merge.preview_heading')) ?></h3>
            <p style="margin:0 0 10px">
                <?= e(L('merge.preview_summary',
                    (string)$counts['updates'],
                    (string)$counts['deletes'],
                    (string)count($changes))) ?>
            </p>

            <?php if ($warnings): ?>
                <div class="error-box" style="margin-bottom:12px">
                    <?php foreach (array_unique($warnings) as $w): ?>
                        <div><?= e($w) ?></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if ($changes): ?>
                <div class="table-wrap" style="margin-bottom:12px">
                    <table class="data">
                        <thead>
                            <tr>
                                <th><?= e(L('merge.col_field')) ?></th>
                                <th><?= e(L('merge.target')) ?></th>
                                <th><?= e(L('merge.source')) ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($changes as $col => $newVal): ?>
                                <tr>
                                    <td><strong><?= e($fields[$col] ?? $col) ?></strong></td>
                                    <td style="color:var(--text-dim)"><?= e(merge_display_value(db(), $type, $col, $targetRow[$col] ?? null)) ?></td>
                                    <td><?= e(merge_display_value(db(), $type, $col, $newVal)) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p style="color:var(--text-dim);font-size:13px"><?= e(L('merge.preview_no_changes')) ?></p>
            <?php endif; ?>

            <form method="post" action="merge.php" style="display:inline">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="merge">
                <input type="hidden" name="type" value="<?= e($type) ?>">
                <input type="hidden" name="target" value="<?= (int)$targetId ?>">
                <input type="hidden" name="source" value="<?= (int)$sourceId ?>">
                <input type="hidden" name="choices_json" value="<?= e((string)json_encode($previewChoices, JSON_UNESCAPED_UNICODE)) ?>">
                <button type="submit" class="btn btn-danger"><?= e(L('merge.confirm_button')) ?></button>
            </form>
            <a class="btn btn-ghost" href="merge.php?type=<?= e($type) ?>&amp;target=<?= (int)$targetId ?>&amp;source=<?= (int)$sourceId ?>">
                <?= e(L('merge.back_choices')) ?>
            </a>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
