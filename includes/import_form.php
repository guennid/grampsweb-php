<?php
/**
 * Import-Formular (Dateiauswahl + Optionen) — wird von import.php und
 * importexport.php eingebunden. Benoetigt $csrf (Session-Token).
 */
?>
<form method="post" action="import.php" enctype="multipart/form-data">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <p style="margin:0 0 12px">
        <input type="file" name="file" accept=".gramps,.gpkg,.xml,.ged" required
               style="padding:8px;border:1px dashed var(--border,#ccc);width:100%;box-sizing:border-box">
    </p>
    <p style="margin:0 0 12px;font-size:12px;color:var(--text-dim)">
        <?= L('import.limits', (string)ini_get('upload_max_filesize'), (string)ini_get('post_max_size'), (string)max_import_mb()) ?>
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