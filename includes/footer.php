        </main>
    </div><!-- /.main -->
</div><!-- /.layout -->

<dialog id="global-search" class="search-dialog" aria-labelledby="global-search-label"
        data-msg-empty="<?= e(L('search.no_results')) ?>"
        data-msg-error="<?= e(L('search.error')) ?>"
        data-msg-loading="<?= e(L('search.loading')) ?>"
        data-msg-min="<?= e(L('search.min_chars')) ?>">
    <div class="search-dialog-head">
        <span class="search-dialog-icon" aria-hidden="true">&#128269;</span>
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

<script src="assets/js/site.js?v=<?= @filemtime(__DIR__ . '/../assets/js/site.js') ?>" defer></script>
<script src="assets/js/people-picker.js?v=<?= @filemtime(__DIR__ . '/../assets/js/people-picker.js') ?>" defer></script>
<script src="assets/js/ui.js?v=<?= @filemtime(__DIR__ . '/../assets/js/ui.js') ?>" defer></script>
<script src="assets/js/search.js?v=<?= @filemtime(__DIR__ . '/../assets/js/search.js') ?>" defer></script>
<script src="assets/js/tree.js?v=<?= @filemtime(__DIR__ . '/../assets/js/tree.js') ?>" defer></script>
<script src="assets/js/import-job.js?v=<?= @filemtime(__DIR__ . '/../assets/js/import-job.js') ?>" defer></script>
</body>
</html>
