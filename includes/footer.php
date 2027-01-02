        </main>
    </div><!-- /.main -->
</div><!-- /.layout -->

<dialog id="global-search" class="search-dialog" aria-labelledby="global-search-label"
        data-msg-empty="<?= e(L('search.no_results')) ?>"
        data-msg-error="<?= e(L('search.error')) ?>"
        data-msg-loading="<?= e(L('search.loading')) ?>"
        data-msg-min="<?= e(L('search.min_chars')) ?>">
    <div class="search-dialog-head">
        <span class="search-dialog-icon" aria-hidden="true"><?= ui_icon('search', 20) ?></span>
        <label id="global-search-label" class="sr-only" for="global-search-input"><?= e(L('search.trigger')) ?></label>
        <input type="search" id="global-search-input" autocomplete="off" spellcheck="false"
               placeholder="<?= e(L('search.placeholder')) ?>" aria-controls="global-search-results">
        <button type="button" class="search-close" id="global-search-close" aria-label="<?= e(L('search.close')) ?>">&times;</button>
    </div>
    <div id="global-search-results" class="search-results" role="listbox" aria-live="polite"></div>
    <div class="search-dialog-foot">
        <span><?= e(L('search.keyboard_hint')) ?></span>
        <a href="search.php" id="global-search-more"><?= e(L('search.advanced_link')) ?></a>
    </div>
</dialog>

<dialog id="media-lightbox" class="media-lightbox" aria-label="<?= e(L('media.lightbox_label')) ?>"
        data-counter-tpl="<?= e(L('media.lightbox_counter')) ?>">
    <div class="media-lightbox-inner">
        <button type="button" class="media-lightbox-close" data-lightbox-close aria-label="<?= e(L('media.lightbox_close')) ?>">&times;</button>
        <button type="button" class="media-lightbox-nav media-lightbox-prev" data-lightbox-prev aria-label="<?= e(L('media.lightbox_prev')) ?>">&#8249;</button>
        <button type="button" class="media-lightbox-nav media-lightbox-next" data-lightbox-next aria-label="<?= e(L('media.lightbox_next')) ?>">&#8250;</button>
        <figure class="media-lightbox-figure">
            <img class="media-lightbox-img" id="media-lightbox-img" alt="">
            <figcaption class="media-lightbox-caption">
                <span class="media-lightbox-title" id="media-lightbox-title"></span>
                <span class="media-lightbox-counter" id="media-lightbox-counter"></span>
                <span class="media-lightbox-desc" id="media-lightbox-desc"></span>
                <span class="media-lightbox-links">
                    <a id="media-lightbox-detail" href="#"><?= e(L('media.lightbox_open_detail')) ?></a>
                    <a id="media-lightbox-original" href="#" target="_blank" rel="noopener"><?= e(L('media.lightbox_download')) ?></a>
                </span>
            </figcaption>
        </figure>
    </div>
</dialog>

<?php
// Nur benoetigte Skripte laden (alle mit defer; CSP-konform, keine Inline-Skripte).
$scriptName = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
$pageJs = [
    'assets/js/site.js'          => true,
    'assets/js/ui.js'            => true,
    'assets/js/search.js'        => true,
    'assets/js/people-picker.js' => in_array($scriptName, [
        'person.php', 'family.php', 'reports.php', 'dna_match_edit.php', 'dna_test_edit.php', 'map.php',
    ], true) || !empty($needs_people_picker),
    'assets/js/tree.js'          => $scriptName === 'tree.php' || !empty($needs_tree_js),
    'assets/js/import-job.js'    => in_array($scriptName, [
        'import.php', 'importexport.php', 'import_status.php',
    ], true) || !empty($needs_import_job_js),
    'assets/js/media.js'         => in_array($scriptName, [
        'person.php', 'family.php', 'event.php', 'place.php', 'source.php',
        'citation.php', 'repository.php', 'note.php', 'media.php',
    ], true) || !empty($needs_media_js),
];
if (!empty($extra_js)) {
    foreach ((array)$extra_js as $jsHref) {
        $jsHref = (string)$jsHref;
        if ($jsHref !== '') {
            $pageJs[$jsHref] = true;
        }
    }
}
foreach ($pageJs as $jsHref => $loadJs) {
    if (!$loadJs) {
        continue;
    }
    $jsDisk = __DIR__ . '/../' . ltrim(preg_replace('/[?#].*$/', '', $jsHref), '/');
    $jsVer  = (strpos($jsHref, '?') === false && is_file($jsDisk)) ? '?v=' . filemtime($jsDisk) : '';
    echo '<script src="' . e($jsHref . $jsVer) . '" defer></script>' . "\n";
}
if (function_exists('perf_enabled') && perf_enabled()) {
    $perf = perf_request_finish();
    if (!empty($perf['enabled'])) {
        echo '<!-- perf time_ms=' . e((string)$perf['time_ms'])
            . ' queries=' . e((string)($perf['queries'] ?? '?'))
            . ' memory_mb=' . e((string)$perf['memory_mb']) . " -->\n";
    }
}
?>
</body>
</html>
