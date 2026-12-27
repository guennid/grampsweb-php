<?php
/**
 * Hub-Seite "Import/Export": zwei getrennte Punkte fuer Import und Export.
 */
require_once __DIR__ . '/includes/functions.php';
require_login();

$page_title = L('nav.import_export');
$active     = 'importexport';
include __DIR__ . '/includes/header.php';
?>

<div class="card" style="margin-bottom:16px">
    <h3 style="margin-top:0"><?= e(L('importexport.heading')) ?></h3>
    <p style="margin:0;color:var(--text-dim)"><?= e(L('importexport.intro')) ?></p>
</div>

<div class="card" style="margin-bottom:16px">
    <h3 style="margin-top:0"><?= e(L('nav.import')) ?></h3>
    <p style="margin:0 0 12px;color:var(--text-dim);font-size:13px"><?= e(L('importexport.import_desc')) ?></p>
    <a class="btn" href="import.php"><?= e(L('importexport.open')) ?></a>
</div>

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

<?php include __DIR__ . '/includes/footer.php'; ?>