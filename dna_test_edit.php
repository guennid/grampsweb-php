<?php
/**
 * DNA-Test anlegen / bearbeiten / loeschen.
 * Zugriff nur fuer Redakteure (admin/editor).
 *
 * GET  dna_test_edit.php          -> neues Formular
 * GET  dna_test_edit.php?id=N     -> Formular zum Bearbeiten von Test N
 * POST action=save                -> anlegen/aktualisieren
 * POST action=delete&id=N         -> Test (inkl. Matches) loeschen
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
$existing = $id > 0 ? dna_test_by_id($pdo, $id) : null;

$errors = [];
$values = [
    'name'       => '',
    'provider'   => 'other',
    'test_type'  => 'autosomal',
    'person_id'  => '',
    'kit_id'     => '',
    'test_date'  => '',
    'result_url' => '',
    'notes'      => '',
];
if ($existing) {
    $values = [
        'name'       => (string)$existing['name'],
        'provider'   => (string)$existing['provider'],
        'test_type'  => (string)$existing['test_type'],
        'person_id'  => dna_person_gramps_id($pdo, !empty($existing['person_id']) ? (int)$existing['person_id'] : null),
        'kit_id'     => (string)$existing['kit_id'],
        'test_date'  => (string)($existing['test_date'] ?? ''),
        'result_url' => (string)$existing['result_url'],
        'notes'      => (string)($existing['notes'] ?? ''),
    ];
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'delete') {
        if ($id > 0) {
            dna_test_delete($pdo, $id);
        }
        header('Location: dna.php?msg=test_deleted');
        exit;
    }
    if ($action === 'save') {
        $values = [
            'name'       => trim((string)($_POST['name'] ?? '')),
            'provider'   => trim((string)($_POST['provider'] ?? '')),
            'test_type'  => trim((string)($_POST['test_type'] ?? '')),
            'person_id'  => trim((string)($_POST['person_id'] ?? '')),
            'kit_id'     => trim((string)($_POST['kit_id'] ?? '')),
            'test_date'  => trim((string)($_POST['test_date'] ?? '')),
            'result_url' => trim((string)($_POST['result_url'] ?? '')),
            'notes'      => trim((string)($_POST['notes'] ?? '')),
        ];
        $res = dna_test_save($pdo, $id > 0 ? $id : null, $values, $uid);
        if (!$res['errors']) {
            header('Location: dna.php?msg=test_saved');
            exit;
        }
        $errors = $res['errors'];
    }
}
if ($id > 0 && !$existing) {
    header('Location: dna.php?msg=not_found');
    exit;
}

$page_title = $existing ? L('dna.edit_test') : L('dna.new_test');
$active     = 'dna';
include __DIR__ . '/includes/header.php';
?>

<p class="u-margin-0-0-12px">
    <a class="btn btn-sm btn-outline" href="dna.php">&larr; <?= e(L('dna.back_tests')) ?></a>
</p>

<?php if ($errors): ?>
    <div class="card u-border-left-4px-solid-c62828 u-margin-bottom-12px">
        <?php foreach ($errors as $err): ?>
            <p class="u-margin-0-0-4px u-color-c62828 u-font-size-14px"><?= e($err) ?></p>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<div class="card form-card u-max-width-720px">
    <h3 class="u-margin-top-0"><?= e($existing ? L('dna.form_edit_test') : L('dna.form_new_test')) ?></h3>
    <form method="post" action="dna_test_edit.php">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="save">
        <?php if ($existing): ?>
            <input type="hidden" name="id" value="<?= (int)$existing['id'] ?>">
        <?php endif; ?>

        <div class="field">
            <label for="dna-name"><?= e(L('dna.field_name')) ?> *</label>
            <input type="text" id="dna-name" name="name" required maxlength="150" value="<?= e($values['name']) ?>">
        </div>

        <div class="dna-form-grid">
            <div class="field">
                <label for="dna-provider"><?= e(L('dna.field_provider')) ?></label>
                <select id="dna-provider" name="provider">
                    <?php foreach (dna_providers() as $code => $label): ?>
                        <option value="<?= e($code) ?>"<?= $values['provider'] === $code ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="dna-type"><?= e(L('dna.field_type')) ?></label>
                <select id="dna-type" name="test_type">
                    <?php foreach (dna_test_types() as $code => $label): ?>
                        <option value="<?= e($code) ?>"<?= $values['test_type'] === $code ? ' selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <div class="field">
            <label for="dna-person"><?= e(L('dna.field_person')) ?></label>
            <input type="text" id="dna-person" name="person_id" value="<?= e($values['person_id']) ?>"
                   data-people-picker="1" autocomplete="off" placeholder="<?= e(L('dna.field_person_placeholder')) ?>">
            <p class="u-margin-4px-0-0 u-font-size-12px u-color-text-dim"><?= e(L('dna.field_person_hint')) ?></p>
        </div>

        <div class="dna-form-grid">
            <div class="field">
                <label for="dna-kit"><?= e(L('dna.field_kit')) ?></label>
                <input type="text" id="dna-kit" name="kit_id" maxlength="100" value="<?= e($values['kit_id']) ?>">
            </div>
            <div class="field">
                <label for="dna-date"><?= e(L('dna.field_date')) ?></label>
                <input type="date" id="dna-date" name="test_date" value="<?= e($values['test_date']) ?>">
            </div>
        </div>

        <div class="field">
            <label for="dna-result-url"><?= e(L('dna.field_url')) ?></label>
            <input type="text" id="dna-result-url" name="result_url" maxlength="500" inputmode="url"
                   placeholder="https://" value="<?= e($values['result_url']) ?>">
        </div>

        <div class="field">
            <label for="dna-notes"><?= e(L('dna.field_notes')) ?></label>
            <textarea id="dna-notes" class="dna-notes" name="notes" rows="4"><?= e($values['notes']) ?></textarea>
        </div>

        <div class="u-display-flex u-gap-8px u-flex-wrap-wrap">
            <button type="submit" class="btn"><?= e(L('common.save')) ?></button>
            <a class="btn btn-outline" href="dna.php"><?= e(L('common.cancel')) ?></a>
        </div>
    </form>
</div>

<?php if ($existing): ?>
    <?php $matchCount = dna_test_match_count($pdo, (int)$existing['id']); ?>
    <div class="card u-max-width-720px u-margin-top-14px">
        <h3 class="u-margin-top-0"><?= e(L('dna.delete_test')) ?></h3>
        <p class="u-margin-0-0-10px u-font-size-13px u-color-text-dim">
            <?= e(L('dna.delete_test_hint', (string)$matchCount)) ?>
        </p>
        <form method="post" action="dna_test_edit.php"
              data-confirm="<?= e(L('dna.confirm_delete_test')) ?>">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" value="<?= (int)$existing['id'] ?>">
            <button type="submit" class="btn btn-danger"><?= e(L('dna.delete_test')) ?></button>
        </form>
    </div>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
