<?php
/**
 * DNA-Match anlegen / bearbeiten / loeschen inkl. Anzeige der berechneten
 * gemeinsamen Vorfahren. Zugriff nur fuer Redakteure (admin/editor).
 *
 * GET  dna_match_edit.php[?test_id=N] -> neues Formular (Test optional vorwaehlen)
 * GET  dna_match_edit.php?id=N        -> Bearbeiten/Detail von Match N
 * POST action=save                    -> anlegen/aktualisieren
 * POST action=delete&id=N             -> Match loeschen
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/dna_lib.php';
require_login();
if (is_privacy_restricted()) {
    privacy_deny_page('privacy.dna_denied');
}
require_editor();
dna_ensure_schema();

$pdo = db();
$uid = (int)current_user()['id'];
$id  = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$existing = $id > 0 ? dna_match_by_id($pdo, $id) : null;
$tests = $pdo->query('SELECT id, name FROM dna_tests ORDER BY name, id')->fetchAll();

$values = [
    'test_id'      => '',
    'name'         => '',
    'person_id'    => '',
    'shared_cm'    => '',
    'longest_cm'   => '',
    'segments'     => '',
    'relationship' => '',
    'match_url'    => '',
    'notes'        => '',
];
if ($existing) {
    $values = [
        'test_id'      => (string)(int)$existing['test_id'],
        'name'         => (string)$existing['name'],
        'person_id'    => dna_person_gramps_id($pdo, !empty($existing['person_id']) ? (int)$existing['person_id'] : null),
        'shared_cm'    => dna_decimal_input($existing['shared_cm']),
        'longest_cm'   => dna_decimal_input($existing['longest_cm']),
        'segments'     => $existing['segments'] !== null ? (string)(int)$existing['segments'] : '',
        'relationship' => (string)$existing['relationship'],
        'match_url'    => (string)$existing['match_url'],
        'notes'        => (string)($existing['notes'] ?? ''),
    ];
} else {
    $pre = (int)($_GET['test_id'] ?? 0);
    if ($pre <= 0 && count($tests) === 1) {
        $pre = (int)$tests[0]['id'];
    }
    $values['test_id'] = $pre > 0 ? (string)$pre : '';
}

$errors = [];
$segmentErrors = [];
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'delete') {
        if ($id > 0) {
            dna_match_delete($pdo, $id);
        }
        header('Location: dna_matches.php?msg=match_deleted');
        exit;
    }
    if ($action === 'add_segment' && $id > 0 && $existing) {
        $segRes = dna_segment_add($pdo, $id, [
            'chromosome' => $_POST['chromosome'] ?? '',
            'start_pos'  => $_POST['start_pos'] ?? '',
            'end_pos'    => $_POST['end_pos'] ?? '',
            'cm'         => $_POST['cm'] ?? '',
            'notes'      => $_POST['notes'] ?? '',
        ]);
        if (!$segRes['errors']) {
            header('Location: dna_match_edit.php?id=' . $id . '&msg=segment_saved');
            exit;
        }
        $segmentErrors = $segRes['errors'];
    }
    if ($action === 'delete_segment' && $id > 0 && $existing) {
        dna_segment_delete($pdo, (int)($_POST['segment_id'] ?? 0), $id);
        header('Location: dna_match_edit.php?id=' . $id . '&msg=segment_deleted');
        exit;
    }
    if ($action === 'save') {
        $values = [
            'test_id'      => trim((string)($_POST['test_id'] ?? '')),
            'name'         => trim((string)($_POST['name'] ?? '')),
            'person_id'    => trim((string)($_POST['person_id'] ?? '')),
            'shared_cm'    => trim((string)($_POST['shared_cm'] ?? '')),
            'longest_cm'   => trim((string)($_POST['longest_cm'] ?? '')),
            'segments'     => trim((string)($_POST['segments'] ?? '')),
            'relationship' => trim((string)($_POST['relationship'] ?? '')),
            'match_url'    => trim((string)($_POST['match_url'] ?? '')),
            'notes'        => trim((string)($_POST['notes'] ?? '')),
        ];
        $res = dna_match_save($pdo, $id > 0 ? $id : null, $values, $uid);
        if (!$res['errors']) {
            header('Location: dna_match_edit.php?id=' . (int)$res['id'] . '&msg=match_saved');
            exit;
        }
        $errors = $res['errors'];
    }
}
if ($id > 0 && !$existing) {
    header('Location: dna_matches.php?msg=not_found');
    exit;
}

$flash = '';
$msg = (string)($_GET['msg'] ?? '');
if ($msg === 'match_saved') {
    $flash = L('dna.msg_match_saved');
} elseif ($msg === 'segment_saved') {
    $flash = L('dna.msg_segment_saved');
} elseif ($msg === 'segment_deleted') {
    $flash = L('dna.msg_segment_deleted');
} elseif ($msg === 'not_found') {
    $flash = L('dna.msg_not_found');
}

$common = null;
if ($existing && !empty($existing['person_id']) && (int)$existing['test_person_id'] > 0) {
    $common = dna_common_ancestors($pdo, (int)$existing['test_person_id'], (int)$existing['person_id']);
}
$segments = $existing ? dna_segments_for_match($pdo, (int)$existing['id']) : [];
$sharedMatches = $existing ? dna_shared_matches($pdo, (int)$existing['id']) : [];
$chrLengths = dna_chromosome_lengths();

$page_title = $existing ? L('dna.edit_match') : L('dna.new_match');
$active     = 'dna';
include __DIR__ . '/includes/header.php';
?>

<p class="u-margin-0-0-12px">
    <a class="btn btn-sm btn-outline" href="dna_matches.php">&larr; <?= e(L('dna.back_matches')) ?></a>
</p>

<?php if ($flash !== ''): ?>
    <div class="success-box u-margin-bottom-12px"><?= e($flash) ?></div>
<?php endif; ?>

<?php if ($errors): ?>
    <div class="card u-border-left-4px-solid-c62828 u-margin-bottom-12px">
        <?php foreach ($errors as $err): ?>
            <p class="u-margin-0-0-4px u-color-c62828 u-font-size-14px"><?= e($err) ?></p>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if (!$tests && !$existing): ?>
    <div class="card">
        <h3 class="u-margin-top-0"><?= e(L('dna.new_match')) ?></h3>
        <p class="u-margin-0-0-12px u-color-text-dim"><?= e(L('dna.matches_need_test')) ?></p>
        <a class="btn" href="dna_test_edit.php">&#43; <?= e(L('dna.new_test')) ?></a>
    </div>
<?php else: ?>
<div class="card form-card u-max-width-720px">
    <h3 class="u-margin-top-0"><?= e($existing ? L('dna.form_edit_match') : L('dna.form_new_match')) ?></h3>
    <form method="post" action="dna_match_edit.php">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="save">
        <?php if ($existing): ?>
            <input type="hidden" name="id" value="<?= (int)$existing['id'] ?>">
        <?php endif; ?>

        <div class="dna-form-grid">
            <div class="field">
                <label for="dna-test-id"><?= e(L('dna.field_test')) ?> *</label>
                <select id="dna-test-id" name="test_id" required>
                    <option value=""><?= e(L('dna.field_test_choose')) ?></option>
                    <?php foreach ($tests as $t): ?>
                        <option value="<?= (int)$t['id'] ?>"<?= (string)$values['test_id'] === (string)(int)$t['id'] ? ' selected' : '' ?>>
                            <?= e((string)$t['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="dna-match-name"><?= e(L('dna.field_match_name')) ?> *</label>
                <input type="text" id="dna-match-name" name="name" required maxlength="150" value="<?= e($values['name']) ?>">
            </div>
        </div>

        <div class="field">
            <label for="dna-match-person"><?= e(L('dna.field_match_person')) ?></label>
            <input type="text" id="dna-match-person" name="person_id" value="<?= e($values['person_id']) ?>"
                   data-people-picker="1" autocomplete="off" placeholder="<?= e(L('dna.field_person_placeholder')) ?>">
            <p class="u-margin-4px-0-0 u-font-size-12px u-color-text-dim"><?= e(L('dna.field_match_person_hint')) ?></p>
        </div>

        <div class="dna-form-grid">
            <div class="field">
                <label for="dna-shared-cm"><?= e(L('dna.field_shared_cm')) ?></label>
                <input type="number" id="dna-shared-cm" name="shared_cm" min="0" max="100000" step="0.01"
                       value="<?= e($values['shared_cm']) ?>">
            </div>
            <div class="field">
                <label for="dna-longest-cm"><?= e(L('dna.field_longest_cm')) ?></label>
                <input type="number" id="dna-longest-cm" name="longest_cm" min="0" max="100000" step="0.01"
                       value="<?= e($values['longest_cm']) ?>">
            </div>
            <div class="field">
                <label for="dna-segments"><?= e(L('dna.field_segments')) ?></label>
                <input type="number" id="dna-segments" name="segments" min="0" max="1000000" step="1"
                       value="<?= e($values['segments']) ?>">
            </div>
            <div class="field">
                <label for="dna-relationship"><?= e(L('dna.field_relationship')) ?></label>
                <input type="text" id="dna-relationship" name="relationship" maxlength="100"
                       value="<?= e($values['relationship']) ?>">
            </div>
        </div>

        <div class="field">
            <label for="dna-match-url"><?= e(L('dna.field_match_url')) ?></label>
            <input type="text" id="dna-match-url" name="match_url" maxlength="500" inputmode="url"
                   placeholder="https://" value="<?= e($values['match_url']) ?>">
        </div>

        <div class="field">
            <label for="dna-match-notes"><?= e(L('dna.field_notes')) ?></label>
            <textarea id="dna-match-notes" class="dna-notes" name="notes" rows="4"><?= e($values['notes']) ?></textarea>
        </div>

        <div class="u-display-flex u-gap-8px u-flex-wrap-wrap">
            <button type="submit" class="btn"><?= e(L('common.save')) ?></button>
            <a class="btn btn-outline" href="dna_matches.php"><?= e(L('common.cancel')) ?></a>
        </div>
    </form>
</div>
<?php endif; ?>

<?php if ($existing): ?>
    <div class="card u-max-width-720px u-margin-top-14px">
        <h3 class="u-margin-top-0">&#129516; <?= e(L('dna.common_heading')) ?></h3>
        <?php if (empty($existing['person_id']) || (int)$existing['test_person_id'] <= 0): ?>
            <p class="u-margin-0 u-font-size-13px u-color-text-dim">
                <?= e(empty($existing['person_id']) ? L('dna.common_missing_match_person') : L('dna.common_missing_test_person')) ?>
            </p>
        <?php elseif (is_array($common) && !empty($common['same_person'])): ?>
            <p class="u-margin-0 u-font-size-13px u-color-text-dim"><?= e(L('dna.rel.same')) ?></p>
        <?php elseif (!is_array($common) || $common['ancestors'] === []): ?>
            <p class="u-margin-0 u-font-size-13px u-color-text-dim"><?= e(L('dna.common_none', (string)DNA_MAX_GENERATIONS)) ?></p>
        <?php else: ?>
            <p class="u-margin-0-0-8px u-font-size-14px">
                <strong><?= e((string)$common['relationship']) ?></strong>
                <span class="u-color-text-dim u-font-size-13px">
                    &middot; <?= e(Lp('dna.common_found', (int)$common['common_count'], (string)$common['common_count'])) ?>
                </span>
            </p>
            <ul class="dna-common-list">
                <?php
                $shown = 0;
                foreach ($common['ancestors'] as $anc):
                    if ($shown >= 30) {
                        break;
                    }
                    $shown++;
                ?>
                    <li>
                        <a href="<?= e((string)$anc['url']) ?>"><?= e((string)$anc['name']) ?></a>
                        <span class="u-color-text-dim">
                            (<?= e(L('dna.common_depth_long', (string)$anc['depth_a'], (string)$anc['depth_b'])) ?>)
                        </span>
                        &ndash; <?= e((string)$anc['relation']) ?>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if ((int)$common['common_count'] > $shown): ?>
                <p class="u-margin-6px-0-0 u-font-size-12px u-color-text-dim">
                    <?= e(Lp('dna.common_more', (int)$common['common_count'] - $shown, (string)((int)$common['common_count'] - $shown))) ?>
                </p>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <div class="card u-max-width-720px u-margin-top-14px">
        <h3 class="u-margin-top-0"><?= e(L('dna.segments_heading')) ?></h3>
        <p class="u-margin-0-0-10px u-font-size-13px u-color-text-dim"><?= e(L('dna.segments_hint')) ?></p>
        <?php if ($segmentErrors): ?>
            <div class="error-box u-margin-bottom-10px"><?= e(implode(' ', $segmentErrors)) ?></div>
        <?php endif; ?>
        <?php if ($segments): ?>
            <div class="table-wrap u-margin-bottom-12px">
                <table class="data">
                    <thead><tr>
                        <th><?= e(L('dna.field_chromosome')) ?></th>
                        <th><?= e(L('dna.field_start')) ?></th>
                        <th><?= e(L('dna.field_end')) ?></th>
                        <th>cM</th>
                        <th><?= e(L('dna.field_notes')) ?></th>
                        <th></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($segments as $seg): ?>
                        <tr>
                            <td><strong><?= e((string)$seg['chromosome']) ?></strong></td>
                            <td><?= e(number_format((int)$seg['start_pos'], 0, ',', '.')) ?></td>
                            <td><?= e(number_format((int)$seg['end_pos'], 0, ',', '.')) ?></td>
                            <td><?= $seg['cm'] !== null ? e(dna_format_cm($seg['cm'])) : '–' ?></td>
                            <td><?= e((string)($seg['notes'] ?? '')) ?></td>
                            <td>
                                <form method="post" action="dna_match_edit.php" class="u-margin-0" data-confirm="<?= e(L('dna.confirm_delete_segment')) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="delete_segment">
                                    <input type="hidden" name="id" value="<?= (int)$existing['id'] ?>">
                                    <input type="hidden" name="segment_id" value="<?= (int)$seg['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-danger"><?= e(L('common.delete')) ?></button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <p class="u-margin-0-0-10px u-color-text-dim u-font-size-13px"><?= e(L('dna.segments_empty')) ?></p>
        <?php endif; ?>
        <form method="post" action="dna_match_edit.php" class="u-margin-0">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="add_segment">
            <input type="hidden" name="id" value="<?= (int)$existing['id'] ?>">
            <div class="form-row u-gap-10px">
                <div class="field">
                    <label for="seg-chrom"><?= e(L('dna.field_chromosome')) ?></label>
                    <select id="seg-chrom" name="chromosome">
                        <?php foreach (dna_chromosomes() as $chr): ?>
                            <option value="<?= e($chr) ?>"><?= e($chr) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="seg-start"><?= e(L('dna.field_start')) ?> (bp)</label>
                    <input type="number" id="seg-start" name="start_pos" min="1" step="1" required>
                </div>
                <div class="field">
                    <label for="seg-end"><?= e(L('dna.field_end')) ?> (bp)</label>
                    <input type="number" id="seg-end" name="end_pos" min="2" step="1" required>
                </div>
                <div class="field">
                    <label for="seg-cm">cM</label>
                    <input type="text" id="seg-cm" name="cm" inputmode="decimal" placeholder="z. B. 12,5">
                </div>
            </div>
            <div class="field">
                <label for="seg-notes"><?= e(L('dna.field_notes')) ?></label>
                <input type="text" id="seg-notes" name="notes" maxlength="255">
            </div>
            <button type="submit" class="btn btn-sm">&#43; <?= e(L('dna.segment_add')) ?></button>
        </form>
        <p class="u-margin-8px-0-0 u-font-size-12px u-color-text-dim"><?= e(L('dna.segments_browser_link')) ?>
            <a href="dna_chromosomes.php?test_id=<?= (int)$existing['test_id'] ?>"><?= e(L('dna.tab_chromosomes')) ?></a></p>
    </div>

    <div class="card u-max-width-720px u-margin-top-14px">
        <h3 class="u-margin-top-0"><?= e(L('dna.shared_heading')) ?></h3>
        <p class="u-margin-0-0-10px u-font-size-13px u-color-text-dim"><?= e(L('dna.shared_hint')) ?></p>
        <?php if (!$sharedMatches): ?>
            <p class="u-margin-0 u-color-text-dim u-font-size-13px"><?= e(L('dna.shared_empty')) ?></p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="data">
                    <thead><tr>
                        <th><?= e(L('dna.col_name')) ?></th>
                        <th>cM</th>
                        <th><?= e(L('dna.col_test')) ?></th>
                        <th><?= e(L('dna.shared_reason')) ?></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($sharedMatches as $sm): ?>
                        <tr>
                            <td><a href="dna_match_edit.php?id=<?= (int)$sm['id'] ?>"><strong><?= e((string)$sm['name']) ?></strong></a></td>
                            <td><?= $sm['shared_cm'] !== null ? e(dna_format_cm($sm['shared_cm'])) : '–' ?></td>
                            <td><?= e((string)$sm['test_name']) ?></td>
                            <td>
                                <?php
                                $reasons = [];
                                foreach ((array)$sm['reasons'] as $reason) {
                                    if (strncmp($reason, 'cluster:', 8) === 0) {
                                        $reasons[] = L('dna.shared_reason_cluster') . ': ' . substr($reason, 8);
                                    } elseif (strncmp($reason, 'segment:', 8) === 0) {
                                        $reasons[] = L('dna.shared_reason_segment') . ' Chr ' . substr($reason, 8);
                                    } elseif ($reason === 'import') {
                                        $reasons[] = L('dna.shared_reason_import');
                                    }
                                }
                                echo e(implode(', ', $reasons));
                                ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <div class="card u-max-width-720px u-margin-top-14px">
        <h3 class="u-margin-top-0"><?= e(L('dna.delete_match')) ?></h3>
        <form method="post" action="dna_match_edit.php"
              data-confirm="<?= e(L('dna.confirm_delete_match')) ?>">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" value="<?= (int)$existing['id'] ?>">
            <button type="submit" class="btn btn-danger"><?= e(L('dna.delete_match')) ?></button>
        </form>
    </div>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
