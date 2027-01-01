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

<script src="assets/js/site.js?v=<?= @filemtime(__DIR__ . '/../assets/js/site.js') ?>" defer></script>
<script src="assets/js/people-picker.js?v=<?= @filemtime(__DIR__ . '/../assets/js/people-picker.js') ?>" defer></script>
<script src="assets/js/ui.js?v=<?= @filemtime(__DIR__ . '/../assets/js/ui.js') ?>" defer></script>
<script src="assets/js/search.js?v=<?= @filemtime(__DIR__ . '/../assets/js/search.js') ?>" defer></script>
<script src="assets/js/tree.js?v=<?= @filemtime(__DIR__ . '/../assets/js/tree.js') ?>" defer></script>
<script src="assets/js/import-job.js?v=<?= @filemtime(__DIR__ . '/../assets/js/import-job.js') ?>" defer></script>
<script src="assets/js/media.js?v=<?= @filemtime(__DIR__ . '/../assets/js/media.js') ?>" defer></script>
</body>
</html>
