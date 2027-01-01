/**
 * UI-Verhalten: mobile Off-Canvas-Navigation und Dialog-Fokusfallen.
 * Progressive Enhancement - alle Seiten funktionieren auch ohne JS.
 */
(function () {
    'use strict';

    /* ---------- Mobile Seitenleiste ---------- */
    var body = document.body;
    var sidebar = document.getElementById('sidebar');
    var overlay = document.getElementById('sidebar-overlay');
    var toggle = document.getElementById('menu-toggle');
    var closeBtn = document.getElementById('sidebar-close');
    var lastFocus = null;

    function isOpen() {
        return body.classList.contains('sidebar-open');
    }

    function focusableIn(root) {
        return Array.prototype.slice.call(root.querySelectorAll(
            'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
        )).filter(function (el) {
            return el.offsetWidth > 0 || el.offsetHeight > 0 || el.getClientRects().length > 0;
        });
    }

    function setOpen(open) {
        if (!sidebar || !toggle) { return; }
        if (open) { lastFocus = document.activeElement; }
        body.classList.toggle('sidebar-open', open);
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (overlay) { overlay.hidden = !open; }
        var main = document.querySelector('.main');
        if (main && 'inert' in main) { main.inert = open; }
        if (open) {
            var first = closeBtn || focusableIn(sidebar)[0];
            if (first) { first.focus(); }
        } else {
            // Fokus zuverlaessig zum Ausloeser (Menue-Button) zurueckgeben
            if (toggle && toggle.offsetParent !== null) {
                toggle.focus();
            } else if (lastFocus && typeof lastFocus.focus === 'function') {
                lastFocus.focus();
            }
            lastFocus = null;
        }
    }

    if (sidebar && toggle) {
        toggle.addEventListener('click', function () { setOpen(!isOpen()); });
        if (closeBtn) { closeBtn.addEventListener('click', function () { setOpen(false); }); }
        if (overlay) { overlay.addEventListener('click', function () { setOpen(false); }); }

        document.addEventListener('keydown', function (e) {
            if (!isOpen()) { return; }
            if (e.key === 'Escape' || e.key === 'Esc') {
                e.preventDefault();
                setOpen(false);
                return;
            }
            if (e.key === 'Tab') {
                var list = focusableIn(sidebar);
                if (!list.length) { return; }
                var first = list[0];
                var last = list[list.length - 1];
                if (e.shiftKey && document.activeElement === first) {
                    e.preventDefault();
                    last.focus();
                } else if (!e.shiftKey && document.activeElement === last) {
                    e.preventDefault();
                    first.focus();
                }
            }
        });

        window.addEventListener('resize', function () {
            if (window.innerWidth > 900 && isOpen()) { setOpen(false); }
        });
    }

    /* ---------- Dialoge: Fokus, Escape und Fokus-Rueckgabe ---------- */
    var activeDialog = null;
    var dialogTrigger = null;

    function focusableDialog(dlg) {
        return Array.prototype.slice.call(dlg.querySelectorAll(
            'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
        )).filter(function (el) {
            return el.offsetWidth > 0 || el.offsetHeight > 0 || el.getClientRects().length > 0;
        });
    }

    function onDialogOpen(dlg) {
        if (activeDialog === dlg) { return; }
        dialogTrigger = document.activeElement;
        activeDialog = dlg;
        dlg.setAttribute('aria-modal', 'true');
        var items = focusableDialog(dlg);
        var target = dlg.querySelector('input:not([type=hidden]), select, textarea') || items[0];
        if (target && typeof target.focus === 'function') { target.focus(); }
    }

    function onDialogClose(dlg) {
        if (activeDialog !== dlg) { return; }
        dlg.removeAttribute('aria-modal');
        activeDialog = null;
        if (dialogTrigger && typeof dialogTrigger.focus === 'function') {
            dialogTrigger.focus();
        }
        dialogTrigger = null;
    }

    function watchDialog(dlg) {
        if (typeof MutationObserver === 'undefined') { return; }
        var obs = new MutationObserver(function () {
            if (dlg.hasAttribute('open')) { onDialogOpen(dlg); } else { onDialogClose(dlg); }
        });
        obs.observe(dlg, { attributes: true, attributeFilter: ['open'] });
        if (dlg.hasAttribute('open')) { onDialogOpen(dlg); }
    }

    var dialogs = document.querySelectorAll('dialog.crud-dialog');
    for (var i = 0; i < dialogs.length; i++) { watchDialog(dialogs[i]); }

    document.addEventListener('keydown', function (e) {
        if (!activeDialog || !activeDialog.hasAttribute('open')) { return; }
        if (e.key === 'Escape' || e.key === 'Esc') {
            e.preventDefault();
            activeDialog.open = false;
            return;
        }
        if (e.key === 'Tab') {
            var list = focusableDialog(activeDialog);
            if (!list.length) { return; }
            var first = list[0];
            var last = list[list.length - 1];
            if (e.shiftKey && document.activeElement === first) {
                e.preventDefault();
                last.focus();
            } else if (!e.shiftKey && document.activeElement === last) {
                e.preventDefault();
                first.focus();
            }
        }
    });
})();
