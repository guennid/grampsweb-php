/**
 * Medien-Galerie: Lightbox fuer Thumbnails und Drag-&-Drop-Upload.
 * Progressive Enhancement - ohne JS bleiben Detailseiten/Dateifelder nutzbar.
 * CSP-konform (keine Inline-Skripte/-Styles), alle Texte aus data-Attributen.
 */
(function () {
    'use strict';

    /* ---------- Lightbox ---------- */
    var dialog = document.getElementById('media-lightbox');
    if (dialog) {
        var img      = document.getElementById('media-lightbox-img');
        var titleEl  = document.getElementById('media-lightbox-title');
        var descEl   = document.getElementById('media-lightbox-desc');
        var countEl  = document.getElementById('media-lightbox-counter');
        var detailEl = document.getElementById('media-lightbox-detail');
        var origEl   = document.getElementById('media-lightbox-original');
        var prevBtn  = dialog.querySelector('[data-lightbox-prev]');
        var nextBtn  = dialog.querySelector('[data-lightbox-next]');
        var items    = [];
        var current  = 0;
        var counterTpl = dialog.getAttribute('data-counter-tpl') || '%s / %s';
        var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        function textOf(el) {
            return el && el.textContent !== null ? el.textContent : '';
        }

        function supportsModal() {
            return typeof dialog.showModal === 'function';
        }

        function openDialog() {
            if (supportsModal()) {
                if (!dialog.open) { dialog.showModal(); }
            } else {
                dialog.setAttribute('open', 'open');
            }
        }

        function closeDialog() {
            if (supportsModal()) {
                if (dialog.open) { dialog.close(); }
            } else {
                dialog.removeAttribute('open');
            }
        }

        function renderSlide() {
            var item = items[current];
            if (!item) { return; }
            img.setAttribute('src', item.getAttribute('data-full') || '');
            img.setAttribute('alt', item.getAttribute('data-title') || '');
            if (titleEl) { titleEl.textContent = item.getAttribute('data-title') || ''; }
            if (descEl) {
                var desc = item.getAttribute('data-desc') || '';
                descEl.textContent = desc;
                descEl.hidden = desc === '';
            }
            if (countEl) {
                countEl.textContent = items.length > 1
                    ? counterTpl.replace('%s', String(current + 1)).replace('%s', String(items.length))
                    : '';
                countEl.hidden = items.length <= 1;
            }
            if (detailEl) { detailEl.setAttribute('href', item.getAttribute('data-detail') || '#'); }
            if (origEl) { origEl.setAttribute('href', item.getAttribute('data-full') || '#'); }
            var multi = items.length > 1;
            if (prevBtn) { prevBtn.hidden = !multi; }
            if (nextBtn) { nextBtn.hidden = !multi; }
        }

        function openFrom(el) {
            var gallery = el.getAttribute('data-gallery') || '';
            var selector = '[data-lightbox="media"]';
            if (gallery !== '') {
                selector = '[data-lightbox="media"][data-gallery="' + gallery.replace(/"/g, '\\"') + '"]';
            }
            items = Array.prototype.slice.call(document.querySelectorAll(selector));
            current = items.indexOf(el);
            if (current < 0) { current = 0; }
            renderSlide();
            openDialog();
        }

        function step(delta) {
            if (items.length < 2) { return; }
            current = (current + delta + items.length) % items.length;
            renderSlide();
        }

        document.addEventListener('click', function (e) {
            var link = e.target && e.target.closest ? e.target.closest('a[data-lightbox="media"]') : null;
            if (link) {
                if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || (typeof e.button === 'number' && e.button !== 0)) {
                    return;
                }
                e.preventDefault();
                openFrom(link);
                return;
            }
            if (!dialog.hasAttribute('open')) { return; }
            if (e.target && e.target.closest && e.target.closest('[data-lightbox-close]')) {
                e.preventDefault();
                closeDialog();
                return;
            }
            if (e.target && e.target.closest && e.target.closest('[data-lightbox-prev]')) {
                e.preventDefault();
                step(-1);
                return;
            }
            if (e.target && e.target.closest && e.target.closest('[data-lightbox-next]')) {
                e.preventDefault();
                step(1);
                return;
            }
            if (e.target === dialog) {
                closeDialog();
            }
        });

        dialog.addEventListener('click', function (e) {
            if (e.target === dialog) { closeDialog(); }
        });

        document.addEventListener('keydown', function (e) {
            if (!dialog.hasAttribute('open')) { return; }
            if (e.key === 'ArrowLeft') { e.preventDefault(); step(-1); }
            else if (e.key === 'ArrowRight') { e.preventDefault(); step(1); }
            else if (e.key === 'Escape' || e.key === 'Esc') {
                e.preventDefault();
                closeDialog();
            }
        });

        dialog.addEventListener('close', function () {
            img.removeAttribute('src');
            img.setAttribute('alt', '');
        });
    }

    /* ---------- Drag-&-Drop-Upload ---------- */
    var zones = document.querySelectorAll('[data-dropzone]');
    for (var i = 0; i < zones.length; i++) {
        (function (zone) {
            var input = zone.querySelector('input[type=file]');
            var nameEl = zone.querySelector('[data-dropzone-name]');
            if (!input) { return; }
            var selectedTpl = zone.getAttribute('data-selected-tpl') || '%s';

            function showName() {
                if (!nameEl) { return; }
                if (input.files && input.files.length) {
                    var names = [];
                    for (var j = 0; j < input.files.length; j++) {
                        names.push(input.files[j].name);
                    }
                    nameEl.textContent = selectedTpl.replace('%s', names.join(', '));
                } else {
                    nameEl.textContent = '';
                }
            }

            input.addEventListener('change', showName);

            function hasFiles(e) {
                return e.dataTransfer && e.dataTransfer.types
                    && Array.prototype.indexOf.call(e.dataTransfer.types, 'Files') !== -1;
            }

            zone.addEventListener('dragenter', function (e) {
                if (!hasFiles(e)) { return; }
                e.preventDefault();
                zone.classList.add('is-dragover');
            });
            zone.addEventListener('dragover', function (e) {
                if (!hasFiles(e)) { return; }
                e.preventDefault();
                if (e.dataTransfer) { e.dataTransfer.dropEffect = 'copy'; }
                zone.classList.add('is-dragover');
            });
            zone.addEventListener('dragleave', function (e) {
                if (e.target === zone) {
                    zone.classList.remove('is-dragover');
                }
            });
            zone.addEventListener('drop', function (e) {
                if (!hasFiles(e)) { return; }
                e.preventDefault();
                zone.classList.remove('is-dragover');
                if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length) {
                    input.files = e.dataTransfer.files;
                    showName();
                    var form = zone.closest('form');
                    if (form && form.hasAttribute('data-dropzone-auto')) {
                        if (typeof form.requestSubmit === 'function') {
                            form.requestSubmit();
                        } else {
                            form.submit();
                        }
                    }
                }
            });
        })(zones[i]);
    }
})();
