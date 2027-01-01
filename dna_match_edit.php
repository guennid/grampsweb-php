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
} elseif ($msg === 'not_found') {
    $flash = L('dna.msg_not_found');
}

$common = null;
if ($existing && !empty($existing['person_id']) && (int)$existing['test_person_id'] > 0) {
    $common = dna_common_ancestors($pdo, (int)$existing['test_person_id'], (int)$existing['person_id']);
}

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
