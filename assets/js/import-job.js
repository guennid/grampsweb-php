/**
 * Live-Fortschritt eines Import-Jobs (frueher Inline-Skript in import_job_card.php).
 * Werte kommen aus #imp-job (data-id, data-delay, data-phases).
 */
(function () {
    'use strict';

    function init() {
        var root = document.getElementById('imp-job');
        if (!root) { return; }
        var phases = {};
        try { phases = JSON.parse(root.getAttribute('data-phases') || '{}') || {}; } catch (e) { phases = {}; }
        var id = parseInt(root.getAttribute('data-id') || '0', 10);
        var initDelay = parseInt(root.getAttribute('data-delay') || '1500', 10);
        if (!id) { return; }
        var stopped = false;

        function tick() {
            if (stopped) { return; }
            // import_tick.php liefert denselben Status und arbeitet zusaetzlich
            // einen kleinen Slice ab, wenn der Job wartet (Hoster ohne Cron).
            fetch('import_tick.php?id=' + id, { cache: 'no-store' })
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    if (j.error) { stopped = true; return; }
                    var c = document.getElementById('imp-count');
                    var p = document.getElementById('imp-phase');
                    if (c) { c.textContent = Number(j.processed).toLocaleString('de-DE'); }
                    if (p && phases[j.phase]) { p.textContent = phases[j.phase]; }
                    if (j.counts && Object.keys(j.counts).length) {
                        var wrap = document.getElementById('imp-live-wrap');
                        if (wrap) { wrap.hidden = false; }
                        Object.keys(j.counts).forEach(function (k) {
                            var el = document.querySelector('[data-ct="' + k + '"]');
                            if (el) { el.textContent = Number(j.counts[k]).toLocaleString('de-DE'); }
                        });
                    }
                    document.querySelectorAll('[data-ct-row]').forEach(function (r) {
                        if (j.current_el && r.getAttribute('data-ct-row') === j.current_el) {
                            r.style.setProperty('background', 'rgba(74, 144, 217, .15)');
                        } else {
                            r.style.setProperty('background', '');
                        }
                    });
                    var stuckBox = document.getElementById('imp-stuck');
                    if (stuckBox) {
                        if (j.stuck) {
                            stuckBox.hidden = false;
                            var wl = document.getElementById('imp-workerlog');
                            if (wl && j.worker_log) { wl.textContent = j.worker_log; }
                        } else if (j.status !== 'queued') {
                            stuckBox.hidden = true;
                        }
                    }
                    if (j.status === 'done' || j.status === 'failed') {
                        stopped = true;
                        window.location.reload();
                        return;
                    }
                    var delay = (j.status === 'queued' && j.resume_state) ? 50 : 1000;
                    setTimeout(tick, delay);
                })
                .catch(function () {
                    // Server kurz beschaeftigt - weiter versuchen
                    setTimeout(tick, 2000);
                });
        }
        setTimeout(tick, initDelay);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
