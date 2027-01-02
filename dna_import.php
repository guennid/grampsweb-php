<?php
/**
 * DNA-Match-CSV-Import (Redakteure/Admins):
 *   1. CSV-Datei eines Anbieters (AncestryDNA, MyHeritage, FTDNA, 23andMe,
 *      GEDmatch, generisches CSV) und DNA-Test auswaehlen
 *   2. Spalten automatisch zuordnen (anpassbar), Vorschau mit Validierung,
 *      Duplikatpruefung und automatischer Personenzuordnung
 *   3. Import in dna_matches (Transaktion) inkl. optionaler Shared-Matches-Spalte
 *
 * GET  dna_import.php[?test_id=N][&token=...]
 * POST action=upload  -> Datei pruefen/speichern, Redirect mit Token
 * POST action=preview -> Mapping/Vorschau aktualisieren
 * POST action=import  -> neue Matches importieren
 * POST action=cancel  -> offenen Import verwerfen
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/dna_lib.php';
require_once __DIR__ . '/includes/dna_import_lib.php';
require_once __DIR__ . '/includes/import_jobs.php';
require_login();
if (is_privacy_restricted()) {
    privacy_deny_page('privacy.dna_denied');
}
require_editor();
dna_ensure_schema();

$pdo   = db();
$uid   = (int)current_user()['id'];
$tests = $pdo->query('SELECT id, name, provider FROM dna_tests ORDER BY name, id')->fetchAll();
$testIds = array_map('intval', array_column($tests, 'id'));

$error = '';
$preview = null;
$mapping = [];
$headers = [];
$rows = [];
$delimiter = ',';
$pending = $_SESSION['dna_import'] ?? null;
if (is_array($pending) && (int)($pending['created'] ?? 0) < time() - 3600) {
    if (!empty($pending['path']) && is_file((string)$pending['path'])) {
        @unlink((string)$pending['path']);
    }
    unset($_SESSION['dna_import']);
    $pending = null;
}

$cleanupPending = static function () use (&$pending): void {
    if (is_array($pending) && !empty($pending['path']) && is_file((string)$pending['path'])) {
        @unlink((string)$pending['path']);
    }
    unset($_SESSION['dna_import']);
    $pending = null;
};

$token = (string)($_GET['token'] ?? $_POST['token'] ?? '');
$hasActivePending = is_array($pending)
    && !empty($pending['token']) && $token !== ''
    && hash_equals((string)$pending['token'], $token)
    && !empty($pending['path']) && is_file((string)$pending['path']);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'cancel') {
        $cleanupPending();
        header('Location: dna_matches.php');
        exit;
    }
    if ($action === 'upload') {
        $testId = (int)($_POST['test_id'] ?? 0);
        if (!in_array($testId, $testIds, true)) {
            $error = L('dna.err_test');
        } elseif (empty($_FILES['file']['name']) || (int)($_FILES['file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            $error = L('dna.import_err_file');
        } elseif ((int)$_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            $error = L('dna.import_err_read') . ' (' . (int)$_FILES['file']['error'] . ')';
        } else {
            $origName = (string)$_FILES['file']['name'];
            $ext = strtolower((string)pathinfo($origName, PATHINFO_EXTENSION));
            if (!in_array($ext, ['csv', 'txt'], true)) {
                $error = L('dna.import_err_ext');
            } elseif ((int)$_FILES['file']['size'] <= 0) {
                $error = L('dna.import_err_empty');
            } elseif ((int)$_FILES['file']['size'] > DNA_IMPORT_MAX_BYTES) {
                $error = L('dna.import_err_size', (string)intdiv(DNA_IMPORT_MAX_BYTES, 1024 * 1024));
            } else {
                $cleanupPending();
                $base = preg_replace('/[^A-Za-z0-9_.-]/', '_', $origName);
                $target = import_jobs_dir() . DIRECTORY_SEPARATOR . 'dna_' . bin2hex(random_bytes(6)) . '_' . $base;
                $tmpName = (string)($_FILES['file']['tmp_name'] ?? '');
                if ($tmpName === '' || !is_uploaded_file($tmpName) || !move_uploaded_file($tmpName, $target)) {
                    $error = L('dna.import_err_read');
                } else {
                    $newToken = bin2hex(random_bytes(16));
                    $_SESSION['dna_import'] = [
                        'token' => $newToken,
                        'path' => $target,
                        'filename' => $origName,
                        'test_id' => $testId,
                        'created' => time(),
                    ];
                    header('Location: dna_import.php?token=' . $newToken);
                    exit;
                }
            }
        }
    } elseif ($action === 'preview' || $action === 'import') {
        if (!$hasActivePending) {
            $error = L('dna.import_err_token');
        } else {
            $raw = @file_get_contents((string)$pending['path']);
            if ($raw === false) {
                $error = L('dna.import_err_read');
            } else {
                $parsed = dna_csv_parse($raw, 'auto');
                if (empty($parsed['ok'])) {
                    $error = (string)$parsed['error'];
                } else {
                    $headers = $parsed['headers'];
                    $rows = $parsed['rows'];
                    $delimiter = (string)$parsed['delimiter'];
                    $mv = dna_import_validate_mapping($_POST, count($headers));
                    if (empty($mv['ok'])) {
                        $error = implode(' ', $mv['errors']);
                        $mapping = dna_csv_auto_mapping($headers);
                    } else {
                        $mapping = $mv['mapping'];
                        $testId = (int)$pending['test_id'];
                        $preview = dna_import_preview($pdo, $testId, $headers, $rows, $mapping);
                        if (empty($preview['ok'])) {
                            $error = (string)($preview['error'] ?? L('dna.import_err_read'));
                        } elseif ($action === 'import') {
                            if ((int)$preview['summary']['new'] <= 0) {
                                $error = L('dna.import_no_new');
                            } else {
                                try {
                                    $res = dna_import_execute($pdo, $testId, $uid, $headers, $rows, $mapping, true);
                                } catch (Throwable $e) {
                                    $res = ['ok' => false, 'error' => $e->getMessage(), 'inserted' => 0, 'skipped' => 0, 'invalid' => 0, 'assigned' => 0];
                                }
                                if (!empty($res['ok'])) {
                                    $cleanupPending();
                                    $qs = http_build_query([
                                        'test_id' => $testId,
                                        'msg' => 'imported',
                                        'new' => (int)$res['inserted'],
                                        'dup' => (int)$res['skipped'],
                                        'invalid' => (int)$res['invalid'],
                                        'assigned' => (int)$res['assigned'],
                                    ]);
                                    header('Location: dna_matches.php?' . $qs);
                                    exit;
                                }
                                $error = (string)($res['error'] ?? L('dna.import_err_read'));
                            }
                        }
                    }
                }
            }
        }
    }
}

// GET: offenen Import laden und automatisch zuordnen/vorschauen
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' && $hasActivePending) {
    $raw = @file_get_contents((string)$pending['path']);
    if ($raw === false) {
        $error = L('dna.import_err_read');
    } else {
        $parsed = dna_csv_parse($raw, 'auto');
        if (empty($parsed['ok'])) {
            $error = (string)$parsed['error'];
        } else {
            $headers = $parsed['headers'];
            $rows = $parsed['rows'];
            $delimiter = (string)$parsed['delimiter'];
            $mapping = dna_csv_auto_mapping($headers);
            $preview = dna_import_preview($pdo, (int)$pending['test_id'], $headers, $rows, $mapping);
            if (empty($preview['ok'])) {
                $error = (string)($preview['error'] ?? L('dna.import_err_read'));
            }
        }
    }
}

$selectedTestId = $hasActivePending ? (int)$pending['test_id'] : (int)($_GET['test_id'] ?? 0);
if (!in_array($selectedTestId, $testIds, true)) {
    $selectedTestId = count($tests) === 1 ? (int)$tests[0]['id'] : 0;
}
$delimiterLabels = [',' => ',', ';' => ';', "\t" => 'Tab', '|' => '|'];

$page_title = L('dna.import_title');
$active     = 'dna';
include __DIR__ . '/includes/header.php';
?>

<p class="u-margin-0-0-12px">
    <a class="btn btn-sm btn-outline" href="dna_matches.php<?= $selectedTestId > 0 ? '?test_id=' . $selectedTestId : '' ?>">&larr; <?= e(L('dna.back_matches')) ?></a>
</p>

<?= dna_tabs_html('import') ?>

<?php if ($error !== ''): ?>
    <div class="card u-border-left-4px-solid-c62828 u-margin-bottom-12px">
        <p class="u-margin-0 u-color-c62828 u-font-size-14px"><?= e($error) ?></p>
    </div>
<?php endif; ?>

<?php if (!$hasActivePending): ?>
<div class="card form-card u-max-width-720px">
    <h2 class="u-margin-0-0-4px u-font-size-18px">&#11015; <?= e(L('dna.import_title')) ?></h2>
    <p class="u-margin-0-0-12px u-font-size-13px u-color-text-dim"><?= e(L('dna.import_intro')) ?></p>
    <?php if (!$tests): ?>
        <p class="u-margin-0-0-12px"><?= e(L('dna.matches_need_test')) ?></p>
        <a class="btn" href="dna_test_edit.php">&#43; <?= e(L('dna.new_test')) ?></a>
    <?php else: ?>
        <form method="post" action="dna_import.php" enctype="multipart/form-data">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="upload">
            <h3 class="u-margin-top-0"><?= e(L('dna.import_step_upload')) ?></h3>
            <div class="field">
                <label for="dna-import-test"><?= e(L('dna.field_test')) ?> *</label>
                <select id="dna-import-test" name="test_id" required>
                    <option value=""><?= e(L('dna.field_test_choose')) ?></option>
                    <?php foreach ($tests as $t): ?>
                        <option value="<?= (int)$t['id'] ?>"<?= $selectedTestId === (int)$t['id'] ? ' selected' : '' ?>>
                            <?= e((string)$t['name']) ?><?= trim((string)$t['provider']) !== '' ? ' (' . e(dna_provider_label((string)$t['provider'])) . ')' : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="dna-import-file"><?= e(L('dna.import_file')) ?> *</label>
                <input type="file" id="dna-import-file" name="file" accept=".csv,.txt,text/csv,text/plain" required>
                <p class="u-margin-4px-0-0 u-font-size-12px u-color-text-dim">
                    <?= e(L('dna.import_file_hint', (string)intdiv(DNA_IMPORT_MAX_BYTES, 1024 * 1024))) ?>
                </p>
            </div>
            <p class="u-margin-0-0-12px u-font-size-12px u-color-text-dim"><?= e(L('dna.import_help_providers')) ?></p>
            <button type="submit" class="btn"><?= e(L('dna.import_upload_btn')) ?></button>
        </form>
    <?php endif; ?>
</div>
<?php else:
    $testName = '';
    foreach ($tests as $t) {
        if ((int)$t['id'] === (int)$pending['test_id']) {
            $testName = (string)$t['name'];
            break;
        }
    }
    $sampleRow = $rows[0] ?? [];
    $sum = $preview['summary'] ?? ['total' => count($rows), 'new' => 0, 'duplicates' => 0, 'invalid' => 0, 'assigned' => 0];
    $fieldLabels = dna_import_fields();
    $statusKey = [
        'new' => 'dna.import_status_new',
        'duplicate_db' => 'dna.import_status_dup_db',
        'duplicate_file' => 'dna.import_status_dup_file',
        'invalid' => 'dna.import_status_invalid',
    ];
    $formAction = 'dna_import.php?token=' . rawurlencode((string)$pending['token']);
?>
<div class="card">
    <h2 class="u-margin-0-0-4px u-font-size-18px">&#11015; <?= e(L('dna.import_title')) ?></h2>
    <p class="u-margin-0-0-10px u-font-size-13px u-color-text-dim">
        <?= e(L('dna.import_file_info',
            (string)$pending['filename'],
            $testName,
            (string)($delimiterLabels[$delimiter] ?? $delimiter),
            (string)count($rows))) ?>
    </p>
    <div class="u-display-flex u-flex-wrap-wrap u-gap-8px">
        <span class="btn btn-sm btn-outline" aria-hidden="true">&#128196; <?= e(L('dna.import_step_mapping')) ?></span>
    </div>
</div>

<form method="post" action="<?= e($formAction) ?>" class="dna-import-form">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="token" value="<?= e((string)$pending['token']) ?>">

    <div class="card">
        <h3 class="u-margin-top-0"><?= e(L('dna.import_mapping_heading')) ?></h3>
        <p class="u-margin-0-0-10px u-font-size-13px u-color-text-dim"><?= e(L('dna.import_mapping_hint')) ?></p>
        <div class="table-wrap">
            <table class="data dna-import-mapping">
                <thead>
                    <tr>
                        <th><?= e(L('dna.import_field')) ?></th>
                        <th><?= e(L('dna.import_source_col')) ?></th>
                        <th><?= e(L('dna.import_sample')) ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($fieldLabels as $field => $label):
                    $sel = $mapping[$field] ?? null;
                    $sample = ($sel !== null && isset($sampleRow[$sel])) ? (string)$sampleRow[$sel] : '';
                ?>
                    <tr>
                        <td><label for="map-<?= e($field) ?>"><?= e($label) ?></label></td>
                        <td>
                            <select id="map-<?= e($field) ?>" name="map_<?= e($field) ?>">
                                <option value="">– <?= e(L('dna.import_none')) ?> –</option>
                                <?php foreach ($headers as $i => $h): ?>
                                    <option value="<?= (int)$i ?>"<?= ($sel !== null && (int)$sel === (int)$i) ? ' selected' : '' ?>>
                                        <?= (int)($i + 1) ?>. <?= e((string)$h) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <?php if ($field === 'shared_with'): ?>
                                <div class="u-margin-4px-0-0 u-font-size-12px u-color-text-dim"><?= e(L('dna.import_shared_hint')) ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="u-font-size-12px u-color-text-dim"><?= e(dna_excerpt($sample, 80)) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="u-display-flex u-gap-8px u-flex-wrap-wrap u-margin-top-12px">
            <button type="submit" name="action" value="preview" class="btn btn-outline"><?= e(L('dna.import_refresh_preview')) ?></button>
            <button type="submit" name="action" value="import" class="btn"<?= ((int)$sum['new'] <= 0) ? ' disabled' : '' ?>>
                <?= e(L('dna.import_run', (string)(int)$sum['new'])) ?>
            </button>
        </div>
    </div>

    <div class="card">
        <h3 class="u-margin-top-0"><?= e(L('dna.import_preview_heading')) ?></h3>
        <div class="stat-grid">
            <div class="stat-tile"><div class="stat-tile-label"><?= e(L('dna.import_stat_rows')) ?></div><div class="stat-tile-value"><?= (int)$sum['total'] ?></div></div>
            <div class="stat-tile"><div class="stat-tile-label"><?= e(L('dna.import_stat_new')) ?></div><div class="stat-tile-value"><?= (int)$sum['new'] ?></div></div>
            <div class="stat-tile"><div class="stat-tile-label"><?= e(L('dna.import_stat_dup')) ?></div><div class="stat-tile-value"><?= (int)$sum['duplicates'] ?></div></div>
            <div class="stat-tile"><div class="stat-tile-label"><?= e(L('dna.import_stat_invalid')) ?></div><div class="stat-tile-value"><?= (int)$sum['invalid'] ?></div></div>
            <div class="stat-tile"><div class="stat-tile-label"><?= e(L('dna.import_stat_assigned')) ?></div><div class="stat-tile-value"><?= (int)$sum['assigned'] ?></div></div>
        </div>
        <?php if (!$preview || empty($preview['rows'])): ?>
            <p class="u-margin-12px-0-0 u-color-text-dim"><?= e(L('dna.import_preview_empty')) ?></p>
        <?php else:
            $limit = 300;
            $shown = array_slice($preview['rows'], 0, $limit);
            $rowCount = count($preview['rows']);
        ?>
            <?php if ($rowCount > $limit): ?>
                <p class="u-margin-0-0-10px u-font-size-12px u-color-text-dim"><?= e(L('dna.import_preview_limit', (string)$limit, (string)$rowCount)) ?></p>
            <?php endif; ?>
            <div class="table-wrap">
                <table class="data dna-import-preview">
                    <thead>
                        <tr>
                            <th><?= e(L('dna.import_col_line')) ?></th>
                            <th><?= e(L('dna.col_name')) ?></th>
                            <th><?= e(L('dna.col_shared_cm')) ?></th>
                            <th><?= e(L('dna.field_longest_cm')) ?></th>
                            <th><?= e(L('dna.import_col_status')) ?></th>
                            <th><?= e(L('dna.import_col_assignment')) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($shown as $pr):
                        $st = (string)$pr['status'];
                        $stLabel = L($statusKey[$st] ?? 'dna.import_status_invalid');
                        $assignText = '';
                        if (!empty($pr['person_id'])) {
                            $kind = $pr['assignment'] === 'existing' ? L('dna.import_assign_existing') : L('dna.import_assign_name');
                            $assignText = (string)$pr['person_label'] . ' (' . $kind . ')';
                        } elseif ($pr['assignment'] === 'ambiguous') {
                            $assignText = L('dna.import_assign_ambiguous', (string)(int)$pr['assign_count']);
                        } else {
                            $assignText = L('dna.unlinked');
                        }
                    ?>
                        <tr>
                            <td><?= (int)$pr['line'] ?></td>
                            <td>
                                <?= e((string)$pr['name']) ?>
                                <?php if (!empty($pr['relationship'])): ?>
                                    <br><span class="u-font-size-12px u-color-text-dim"><?= e((string)$pr['relationship']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td><?= $pr['shared_cm'] !== null ? e(dna_format_cm($pr['shared_cm'])) : '–' ?></td>
                            <td><?= $pr['longest_cm'] !== null ? e(dna_format_cm($pr['longest_cm'])) : '–' ?></td>
                            <td>
                                <?php if ($st === 'invalid'): ?>
                                    <span class="u-color-c62828"><?= e($stLabel) ?></span>
                                    <div class="u-font-size-12px u-color-c62828"><?= e(implode(' ', (array)$pr['errors'])) ?></div>
                                <?php elseif ($st === 'new'): ?>
                                    <span class="stat-pill stat-ok"><?= e($stLabel) ?></span>
                                <?php else: ?>
                                    <span class="stat-pill stat-warn"><?= e($stLabel) ?></span>
                                <?php endif; ?>
                            </td>
                            <td><?= e($assignText) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <div class="u-display-flex u-gap-8px u-flex-wrap-wrap u-margin-top-12px">
            <button type="submit" name="action" value="import" class="btn"<?= ((int)$sum['new'] <= 0) ? ' disabled' : '' ?>>
                <?= e(L('dna.import_run', (string)(int)$sum['new'])) ?>
            </button>
            <button type="submit" name="action" value="cancel" class="btn btn-outline" formnovalidate><?= e(L('common.cancel')) ?></button>
        </div>
    </div>
</form>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
