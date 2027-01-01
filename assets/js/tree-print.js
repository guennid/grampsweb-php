/**
 * Steuerung der Stammbaum-Druckansicht (frueher Inline-Skript in tree_print.php).
 */
(function () {
    'use strict';

    function init() {
        var form = document.getElementById('tp-form');
        if (!form) { return; }
        var mode = document.getElementById('mode');
        var tiles = document.getElementById('tiles');
        if (!mode || !tiles) { return; }
        var fields = form.querySelectorAll('[data-tp-when]');
        var notes = form.querySelectorAll('[data-tp-note]');
        var posterGroup = document.getElementById('tp-poster-group');

        function active(need, state) {
            if (need === 'poster') { return state !== 'fit'; }
            if (need === 'poster-auto') { return state === 'poster-auto'; }
            if (need === 'poster-manual') { return state === 'poster-manual'; }
            return true;
        }
        function sync() {
            var state = mode.value === 'poster'
                ? (tiles.value === 'manual' ? 'poster-manual' : 'poster-auto')
                : 'fit';
            for (var i = 0; i < fields.length; i++) {
                var el = fields[i];
                var on = active(el.getAttribute('data-tp-when'), state);
                el.classList.toggle('tp-off', !on);
                var ctrls = el.querySelectorAll('select, input');
                for (var j = 0; j < ctrls.length; j++) {
                    var ctl = ctrls[j];
                    ctl.disabled = !on;
                    var tip = on ? ctl.getAttribute('data-tp-tip-on') : ctl.getAttribute('data-tp-tip-off');
                    if (tip !== null) { ctl.title = tip; }
                }
                var lbl = el.querySelector('label');
                if (lbl && ctrls.length) { lbl.title = ctrls[0].title; }
            }
            for (var k = 0; k < notes.length; k++) {
                notes[k].classList.toggle('is-on', notes[k].getAttribute('data-tp-note') === state);
            }
            if (posterGroup) { posterGroup.classList.toggle('tp-off', state === 'fit'); }
        }
        mode.addEventListener('change', sync);
        tiles.addEventListener('change', sync);
        sync();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
