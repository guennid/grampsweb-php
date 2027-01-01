/**
 * Allgemeine, CSP-konforme UI-Helfer (keine Inline-Skripte/Handler noetig):
 * - Bestaetigungen ueber data-confirm (Formulare/Buttons)
 * - Dialoge oeffnen/schliessen ueber data-open-dialog / data-close-dialog
 * - Drucken ueber data-action="print", automatischer Druck bei data-auto-print
 * - Sprachumschaltung / Flaggenvorschau ueber data-lang-switch / data-lang-preview
 * - Formular-Absenden bei Aenderung (data-auto-submit), Export-Auswahl
 * - Bilder mit data-hide-on-error ausblenden
 * - Dynamische CSS-Werte aus data-css per CSSOM setzen (CSP style-src 'self')
 * - "Alle auswaehlen" in Listen (#bulk-all)
 */
(function () {
    'use strict';

    var FLAGS = { de: 'de', en: 'gb', it: 'it', fr: 'fr', es: 'es' };

    function ready(fn) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', fn);
        } else {
            fn();
        }
    }

    function applyDataCss(el) {
        var raw = el.getAttribute('data-css');
        if (!raw) { return; }
        try {
            var obj = JSON.parse(raw);
            if (!obj || typeof obj !== 'object') { return; }
            Object.keys(obj).forEach(function (prop) {
                el.style.setProperty(prop, String(obj[prop]));
            });
        } catch (e) { /* ungueltiges JSON ignorieren */ }
    }

    function initDataCss() {
        var els = document.querySelectorAll('[data-css]');
        for (var i = 0; i < els.length; i++) {
            applyDataCss(els[i]);
        }
    }

    function openDlg(id) {
        document.querySelectorAll('dialog.crud-dialog[open]').forEach(function (d) {
            d.open = false;
        });
        var el = document.getElementById(id);
        if (!el) { return; }
        if (id === 'new-event') {
            // Beim Oeffnen aus dem Menue immer ein leeres Formular zeigen
            var f = el.querySelector('form');
            if (f) {
                var eid = f.querySelector('input[name="event_id"]');
                if (eid) { eid.value = ''; }
                ['event_type', 'date_val', 'date_raw', 'place_name', 'description'].forEach(function (n) {
                    var inp = f.querySelector('[name="' + n + '"]');
                    if (inp) { inp.value = ''; }
                });
                var h = el.querySelector('h3');
                if (h && h.hasAttribute('data-new-title')) {
                    h.textContent = h.getAttribute('data-new-title');
                }
            }
        }
        el.open = true;
    }
    window.openDlg = openDlg;

    document.addEventListener('click', function (e) {
        var t = e.target;
        if (!t || !t.closest) { return; }

        var printEl = t.closest('[data-action="print"]');
        if (printEl) {
            e.preventDefault();
            window.print();
            return;
        }
        var closeEl = t.closest('[data-close-dialog]');
        if (closeEl) {
            var dlg = closeEl.closest('dialog');
            if (dlg) {
                e.preventDefault();
                dlg.open = false;
            }
            return;
        }
        var openEl = t.closest('[data-open-dialog]');
        if (openEl) {
            e.preventDefault();
            openDlg(openEl.getAttribute('data-open-dialog'));
            return;
        }
        var expEl = t.closest('[data-export-choice]');
        if (expEl) {
            var sel = document.getElementById(expEl.getAttribute('data-export-choice'));
            if (sel && sel.value) {
                e.preventDefault();
                window.location.href = sel.value;
            }
            return;
        }
        var confEl = t.closest('[data-confirm]');
        if (confEl && confEl.tagName !== 'FORM') {
            if (!window.confirm(confEl.getAttribute('data-confirm') || '')) {
                e.preventDefault();
                e.stopImmediatePropagation();
            }
        }
    });

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (form && form.hasAttribute && form.hasAttribute('data-confirm')) {
            if (!window.confirm(form.getAttribute('data-confirm') || '')) {
                e.preventDefault();
                e.stopImmediatePropagation();
            }
        }
    }, true);

    document.addEventListener('change', function (e) {
        var t = e.target;
        if (!t || !t.matches) { return; }
        if (t.matches('[data-auto-submit]') && t.form) {
            t.form.submit();
            return;
        }
        if (t.matches('[data-lang-preview]')) {
            var img = document.getElementById(t.getAttribute('data-flag') || '');
            if (img) {
                img.src = 'assets/img/flags/' + (FLAGS[t.value] || t.value) + '.svg';
                img.style.setProperty('display', '');
            }
            return;
        }
        if (t.matches('[data-lang-switch]')) {
            var img2 = document.getElementById(t.getAttribute('data-flag') || '');
            if (img2) {
                img2.src = 'assets/img/flags/' + (FLAGS[t.value] || t.value) + '.svg';
            }
            var back = t.getAttribute('data-back') || '';
            window.location.href = 'lang_switch.php?l=' + encodeURIComponent(t.value) + '&back=' + back;
            return;
        }
        if (t.id === 'bulk-all') {
            var boxes = document.querySelectorAll('.bulk-checkbox');
            for (var i = 0; i < boxes.length; i++) {
                boxes[i].checked = t.checked;
            }
        }
    });

    // Fehlerhafte Flaggen-/Vorschaubilder ausblenden (Capture, da error nicht blubbert)
    document.addEventListener('error', function (e) {
        var t = e.target;
        if (t && t.tagName === 'IMG' && t.hasAttribute('data-hide-on-error')) {
            t.style.setProperty('display', 'none');
        }
    }, true);

    ready(function () {
        initDataCss();
        if (document.body && document.body.hasAttribute('data-auto-print')) {
            window.addEventListener('load', function () { window.print(); });
        }
    });
})();
