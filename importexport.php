<?php
/**
 * Hub-Seite "Import/Export": Import-Formular und Export direkt auf einer
 * Seite. Laeuft ein Import, wird nur die Statuskarte (Worker) gezeigt.
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/import_jobs.php';
require_login();

$user    = current_user();
$isAdmin = (($user['role'] ?? '') === 'admin');

// --- CSRF-Schutz fuer das Import-Formular ------------------------------
start_session();
if (empty($_SESSION['csrf_import'])) {
    $_SESSION['csrf_import'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['csrf_import'];

// Laufender/wartender Import direkt auf der Hub-Seite zeigen
$job = null;
import_jobs_ensure_schema(db());
$activeJob = import_jobs_active(db());
if ($activeJob) {
    $st = db()->prepare('SELECT * FROM import_jobs WHERE id = ?');
    $st->execute([(int)$activeJob['id']]);
    $job = $st->fetch() ?: null;
}
$cardBackUrl = 'importexport.php';

$replace = false;
$wipe    = false;

$page_title = L('nav.import_export');
$active     = 'importexport';
include __DIR__ . '/includes/header.php';
?>

<?php if ($job !== null): ?>
    <?php // Solange ein Import laeuft/wartet: nur der Worker sichtbar ?>
    <?php include __DIR__ . '/includes/import_job_card.php'; ?>
<?php else: ?>

<div class="card" style="margin-bottom:16px">
    <h3 style="margin-top:0"><?= e(L('importexport.heading')) ?></h3>
    <p style="margin:0;color:var(--text-dim)"><?= e(L('importexport.intro')) ?></p>
</div>

<?php if ($isAdmin): ?>
<div class="card" style="margin-bottom:16px">
    <h3 style="margin-top:0"><?= e(L('nav.import')) ?></h3>
    <p style="margin:0 0 12px;color:var(--text-dim);font-size:13px"><?= e(L('importexport.import_desc')) ?></p>
    <?php include __DIR__ . '/includes/import_form.php'; ?>
</div>
<?php endif; ?>

<div class="card">
    <h3 style="margin-top:0"><?= e(L('nav.export')) ?></h3>
    <p style="margin:0 0 12px;color:var(--text-dim);font-size:13px"><?= e(L('importexport.export_desc')) ?></p>
    <p style="margin:0">
        <select id="export-choice" style="min-width:280px;margin-right:8px" aria-label="<?= e(L('nav.export')) ?>">
            <option value=""><?= e(L('export.choose')) ?></option>
            <optgroup label="<?= e(L('export.group_gedcom')) ?>">
                <option value="export.php"><?= e(L('importexport.export_gedcom')) ?></option>
                <option value="export.php?v=551"><?= e(L('importexport.export_gedcom_551')) ?></option>
            </optgroup>
            <optgroup label="<?= e(L('export.group_grampsxml')) ?>">
                <option value="exportxml.php"><?= e(L('importexport.export_grampsxml')) ?></option>
                <option value="exportxml.php?media=1"><?= e(L('importexport.export_grampsxml_media')) ?></option>
            </optgroup>
            <optgroup label="<?= e(L('export.group_csv')) ?>">
                <?php foreach (['people', 'families', 'events', 'places', 'sources',
                                'citations', 'notes', 'repositories'] as $ent): ?>
                    <option value="exportcsv.php?entity=<?= e($ent) ?>"><?= e(L('csv.entity_' . $ent)) ?></option>
                <?php endforeach; ?>
            </optgroup>
            <optgroup label="<?= e(L('export.group_media')) ?>">
                <option value="exportmedia.php"><?= e(L('export.media_zip')) ?></option>
            </optgroup>
        </select>
        <button class="btn" type="button"
                onclick="var v=document.getElementById('export-choice').value; if(v){window.location.href=v;}">
            <?= e(L('export.download')) ?>
        </button>
    </p>
</div>

<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>