<?php
/**
 * Gramps-Import: liest eine Gramps-Exportdatei (.gramps/.gpkg/.xml)
 * und uebernimmt alle Daten in die Datenbank. Nur fuer Admins.
 */
require_once __DIR__ . '/includes/functions.php';
require_login();
require_once __DIR__ . '/includes/gramps_import.php';
require_once __DIR__ . '/includes/gedcom_import.php';

$user = current_user();
if (($user['role'] ?? '') !== 'admin') {
    http_response_code(403);
    die(e(L('import.no_access')));
}

set_time_limit(0);

// --- CSRF-Schutz ------------------------------------------------------
start_session();
if (empty($_SESSION['csrf_import'])) {
    $_SESSION['csrf_import'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['csrf_import'];

$error   = null;
$result  = null;
$log     = [];
$replace = false;
$wipe    = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        $error = L('import.csrf_error');
    } elseif (empty($_FILES['file']['name']) || (int)$_FILES['file']['error'] === UPLOAD_ERR_NO_FILE) {
        $error = L('import.no_file');
    } elseif ((int)$_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        $error = L('import.upload_error', (string)(int)$_FILES['file']['error']);
    } else {
        $replace = !empty($_POST['replace']);
        $wipe    = !empty($_POST['wipe']);

        // Nur erlaubte Endungen zulassen
        $ext = strtolower(pathinfo($_FILES['file']['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['gramps', 'gpkg', 'xml', 'gz', 'ged'], true)) {
            $error = L('import.bad_ext', $ext);
        } elseif ((int)$_FILES['file']['size'] > max_import_bytes()) {
            $error = L('import.too_big', (string)max_import_mb());
        } else {
            try {
                $result = $ext === 'ged'
                    ? gedcom_import(db(), $_FILES['file']['tmp_name'], $replace, $wipe, $log)
                    : gramps_import(db(), $_FILES['file']['tmp_name'], $replace, $wipe, $log);
                unset($_SESSION['csrf_import']);
                $_SESSION['csrf_import'] = bin2hex(random_bytes(16));
                $csrf = $_SESSION['csrf_import'];
            } catch (Throwable $t) {
                $error = L('import.failed', $t->getMessage());
            }
        }
    }
}

$page_title = L('import.title');
$active     = 'importexport';
include __DIR__ . '/includes/header.php';
?>

<div class="card">
    <h3><?= e(L('import.heading')) ?></h3>
    <p style="margin:0;color:var(--text-dim)">
        <?= L('import.help') ?>
    </p>
</div>

<?php if ($error !== null): ?>
    <div class="card" style="border-left:4px solid #d33">
        <strong><?= e(L('import.error_label')) ?></strong> <?= e($error) ?>
    </div>
<?php endif; ?>

<?php if ($result !== null): ?>
    <div class="card">
        <h3><?= e(L('import.done')) ?></h3>
        <table class="stats">
            <?php
            $rows = [
                'person'     => L('type.people'),
                'family'     => L('type.families'),
                'event'      => L('type.events'),
                'place'      => L('type.places'),
                'citation'   => L('type.citations'),
                'source'     => L('type.sources'),
                'repository' => L('type.repositories'),
                'note'       => L('type.notes'),
                'media'      => L('type.media_plural'),
                'tag'        => L('import.tags'),
                'skipped'    => L('import.skipped'),
            ];
            foreach ($rows as $key => $label): ?>
                <tr>
                    <td><?= e($label) ?></td>
                    <td class="num"><?= number_format($result[$key] ?? 0, 0, ',', '.') ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
        <?php if (!empty($result['errors'])): ?>
            <p style="margin:12px 0 0;color:#d33"><strong><?= e(L('import.error_count', (string)count($result['errors']))) ?></strong></p>
            <ul style="margin:4px 0 0;font-size:12px;color:var(--text-dim)">
                <?php foreach (array_slice($result['errors'], 0, 20) as $err): ?>
                    <li><?= e($err) ?></li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p style="margin:12px 0 0;color:var(--text-dim)"><?= e(L('import.no_errors')) ?></p>
        <?php endif; ?>
        <?php if ($log): ?>
            <p style="margin:12px 0 0;font-size:12px;color:var(--text-dim)">
                <?= e(implode(' · ', $log)) ?>
            </p>
        <?php endif; ?>
        <p style="margin:12px 0 0">
            <a class="btn" href="list.php?type=people"><?= e(L('import.view_people')) ?></a>
        </p>
    </div>
<?php endif; ?>

<?php if ($error === null): ?>
<div class="card">
    <form method="post" action="import.php" enctype="multipart/form-data">
        <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
        <p style="margin:0 0 12px">
            <input type="file" name="file" accept=".gramps,.gpkg,.xml,.ged" required
                   style="padding:8px;border:1px dashed var(--border,#ccc);width:100%;box-sizing:border-box">
        </p>
        <p style="margin:0 0 8px">
            <label><input type="checkbox" name="replace" value="1" <?= $replace ? 'checked' : '' ?>>
                <?= e(L('import.replace')) ?></label>
        </p>
        <p style="margin:0 0 12px">
            <label><input type="checkbox" name="wipe" value="1" <?= $wipe ? 'checked' : '' ?>>
                <strong><?= e(L('import.wipe')) ?></strong> <?= e(L('import.wipe_hint')) ?></label>
        </p>
        <button class="btn" type="submit">&#128229; <?= e(L('import.start')) ?></button>
    </form>
</div>

<div class="card">
    <h3><?= e(L('import.hints')) ?></h3>
    <ul style="margin:0;padding-left:18px;color:var(--text-dim);font-size:13px">
        <li><?= e(L('import.hint1')) ?></li>
        <li><?= e(L('import.hint2')) ?></li>
        <li><?= L('import.hint3') ?></li>
        <li><?= L('import.hint4') ?></li>
        <li><?= L('import.hint5') ?></li>
    </ul>
</div>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>