<?php
/**
 * Import-Formular (Dateiauswahl + Optionen) — wird von import.php und
 * importexport.php eingebunden. Benoetigt $csrf (Session-Token).
 */
$csrf    = (string)($csrf ?? '');
$replace = !empty($replace);
$wipe    = !empty($wipe);
?>
<form method="post" action="import.php" enctype="multipart/form-data">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <p class="u-margin-0-0-12px">
        <input class="u-padding-8px u-border-1px-dashed-var-border-ccc u-width-100 u-box-sizing-border-box" type="file" name="file" accept=".gramps,.gpkg,.xml,.ged" required
              >
    </p>
    <p class="u-margin-0-0-12px u-font-size-12px u-color-text-dim">
        <?= L('import.limits', (string)ini_get('upload_max_filesize'), (string)ini_get('post_max_size'), (string)max_import_mb()) ?>
    </p>
    <p class="u-margin-0-0-8px">
        <label><input type="checkbox" name="replace" value="1" <?= $replace ? 'checked' : '' ?>>
            <?= e(L('import.replace')) ?></label>
    </p>
    <p class="u-margin-0-0-12px">
        <label><input type="checkbox" name="wipe" value="1" <?= $wipe ? 'checked' : '' ?>>
            <strong><?= e(L('import.wipe')) ?></strong> <?= e(L('import.wipe_hint')) ?></label>
    </p>
    <button class="btn" type="submit">&#128229; <?= e(L('import.start')) ?></button>
</form>