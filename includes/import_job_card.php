<?php
/**
 * Statuskarte fuer einen Import-Job ($job) — wird von import.php und
 * importexport.php (Hub-Seite) eingebunden, damit ein laufender Import
 * direkt sichtbar ist. $cardBackUrl steuert den Zurueck-Link.
 */
$cardBackUrl = $cardBackUrl ?? 'import.php';
?>
<?php if ($job !== null): ?>
    <?php $jobStatus = (string)$job['status']; ?>
    <div class="card">
        <h3><?= e(L('import.heading')) ?> &middot; <?= e(L('import.status.' . $jobStatus)) ?></h3>
        <?php if (in_array($jobStatus, ['queued', 'running'], true)): ?>
            <p style="margin:0 0 10px;color:var(--text-dim)">
                <?= e(L('import.status.' . $jobStatus)) ?>
            </p>
            <style>@keyframes imp-slide { from { margin-left: 0 } to { margin-left: 70% } }</style>
            <div style="height:8px;border-radius:4px;background:var(--border,#e5e5e5);overflow:hidden">
                <div id="imp-bar" style="height:100%;width:30%;border-radius:4px;background:#4a90d9;animation:imp-slide 1.2s ease-in-out infinite alternate"></div>
            </div>
            <p style="margin:10px 0 0;font-size:13px;color:var(--text-dim)">
                <span id="imp-phase"><?= e(L('import.phase.' . (string)$job['phase'])) ?></span>
                &middot; <?= e(L('import.processed')) ?>:
                <strong id="imp-count"><?= number_format((int)$job['processed'], 0, ',', '.') ?></strong>
            </p>
            <?php
            $liveRows = [
                'person'     => L('type.people'),
                'family'     => L('type.families'),
                'event'      => L('type.events'),
                'place'      => L('type.places'),
                'citation'   => L('type.citations'),
                'source'     => L('type.sources'),
                'repository' => L('type.repositories'),
                'note'       => L('type.notes'),
                'media'      => L('type.media_plural'),
                'tag'        => L('import.tags'),
            ];
            $initCounts = json_decode((string)($job['counts'] ?? ''), true) ?: [];
            $hasLive    = $initCounts !== [];
            ?>
            <div id="imp-live-wrap"<?= $hasLive ? '' : ' style="display:none"' ?>>
                <table class="stats" style="margin:10px 0 0">
                    <?php foreach ($liveRows as $key => $label): ?>
                        <tr data-ct-row="<?= e($key) ?>">
                            <td><?= e($label) ?></td>
                            <td class="num"><span data-ct="<?= e($key) ?>"><?= number_format((int)($initCounts[$key] ?? 0), 0, ',', '.') ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            </div>
            <?php
            // Wartet der Job seit >20 s, hat der Hintergrund-Worker ihn nicht
            // uebernommen (typisch: Shared-Hosting blockiert Hintergrund-
            // prozesse). Diagnose + Loesung (Cron) einblenden.
            $cardStuck = $jobStatus === 'queued'
                && (time() - strtotime((string)($job['created_at'] ?? ''))) > 20;
            $cronCmd = 'php ' . dirname(__DIR__) . DIRECTORY_SEPARATOR . 'import_worker_cron.php';
            ?>
            <div id="imp-stuck" style="display:<?= $cardStuck ? '' : 'none' ?>;margin:12px 0 0;border-left:4px solid #b60;padding:8px 12px;font-size:13px">
                <strong><?= e(L('import.stuck_title')) ?></strong>
                <p style="margin:6px 0 0;color:var(--text-dim)"><?= e(L('import.stuck_why')) ?></p>
                <p style="margin:8px 0 0"><strong><?= e(L('import.stuck_inline')) ?></strong></p>
                <p style="margin:8px 0 0;color:var(--text-dim)"><?= e(L('import.stuck_cron')) ?></p>
                <p style="margin:4px 0 0"><code style="word-break:break-all"><?= e($cronCmd) ?></code></p>
                <p style="margin:8px 0 0;color:var(--text-dim)"><?= e(L('import.stuck_host')) ?></p>
                <p style="margin:8px 0 0;font-size:12px;color:var(--text-dim)"><?= e(L('import.stuck_log')) ?></p>
                <pre id="imp-workerlog" style="margin:4px 0 0;padding:6px 8px;background:rgba(0,0,0,.06);font-size:11px;overflow:auto"><?= e($cardStuck ? import_worker_log_tail(8) : '') ?></pre>
            </div>
            <script>
            (function () {
                var phases = <?= json_encode([
                    'start'  => L('import.phase.start'),
                    'pass1'  => L('import.phase.pass1'),
                    'pass2'  => L('import.phase.pass2'),
                    'post'   => L('import.phase.post'),
                    'recalc' => L('import.phase.recalc'),
                    'done'   => L('import.phase.done'),
                ], JSON_UNESCAPED_UNICODE) ?>;
                var id = <?= (int)$job['id'] ?>;
                var stopped = false;
                var initDelay = <?= !empty($job['resume_state']) ? 50 : 1500 ?>;
                function tick() {
                    if (stopped) { return; }
                    // import_tick.php liefert denselben Status und arbeitet
                    // zusaetzlich einen kleinen Slice, wenn der Job wartet
                    // (Hoster ohne Hintergrundprozesse/Cron). Sequenziell
                    // aufrufen, damit keine Requests parallel auflaufen und
                    // nach einem Slice keine 2 s Leerlauf entstehen.
                    fetch('import_tick.php?id=' + id, { cache: 'no-store' })
                        .then(function (r) { return r.json(); })
                        .then(function (j) {
                            if (j.error) { stopped = true; return; }
                            var c = document.getElementById('imp-count');
                            var p = document.getElementById('imp-phase');
                            if (c) c.textContent = Number(j.processed).toLocaleString('de-DE');
                            if (p && phases[j.phase]) p.textContent = phases[j.phase];
                            if (j.counts && Object.keys(j.counts).length) {
                                var wrap = document.getElementById('imp-live-wrap');
                                if (wrap) wrap.style.display = '';
                                Object.keys(j.counts).forEach(function (k) {
                                    var el = document.querySelector('[data-ct="' + k + '"]');
                                    if (el) el.textContent = Number(j.counts[k]).toLocaleString('de-DE');
                                });
                            }
                            document.querySelectorAll('[data-ct-row]').forEach(function (r) {
                                r.style.background = (j.current_el && r.getAttribute('data-ct-row') === j.current_el)
                                    ? 'rgba(74, 144, 217, .15)' : '';
                            });
                            var stuckBox = document.getElementById('imp-stuck');
                            if (stuckBox) {
                                if (j.stuck) {
                                    stuckBox.style.display = '';
                                    var wl = document.getElementById('imp-workerlog');
                                    if (wl && j.worker_log) wl.textContent = j.worker_log;
                                } else if (j.status !== 'queued') {
                                    stuckBox.style.display = 'none';
                                }
                            }
                            if (j.status === 'done' || j.status === 'failed') {
                                stopped = true;
                                location.reload();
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
            })();
            </script>
        <?php elseif ($jobStatus === 'done'): ?>
            <?php $res = json_decode((string)$job['result'], true) ?: []; ?>
            <table class="stats">
                <?php
                $rows = [
                    'person'     => L('type.people'),
                    'family'     => L('type.families'),
                    'event'      => L('type.events'),
                    'place'      => L('type.places'),
                    'citation'   => L('type.citations'),
                    'source'     => L('type.sources'),
                    'repository' => L('type.repositories'),
                    'note'       => L('type.notes'),
                    'media'      => L('type.media_plural'),
                    'tag'        => L('import.tags'),
                    'skipped'    => L('import.skipped'),
                ];
                foreach ($rows as $key => $label): ?>
                    <tr>
                        <td><?= e($label) ?></td>
                        <td class="num"><?= number_format($res[$key] ?? 0, 0, ',', '.') ?></td>
                    </tr>
                <?php endforeach; ?>
            </table>
            <?php if (!empty($res['errors'])): ?>
                <p style="margin:12px 0 0;color:#d33"><strong><?= e(L('import.error_count', (string)count($res['errors']))) ?></strong></p>
                <ul style="margin:4px 0 0;font-size:12px;color:var(--text-dim)">
                    <?php foreach (array_slice($res['errors'], 0, 20) as $err): ?>
                        <li><?= e($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <p style="margin:12px 0 0;color:var(--text-dim)"><?= e(L('import.no_errors')) ?></p>
            <?php endif; ?>
            <?php if (!empty($res['log'])): ?>
                <p style="margin:12px 0 0;font-size:12px;color:var(--text-dim)">
                    <?= e(implode(' &middot; ', (array)$res['log'])) ?>
                </p>
            <?php endif; ?>
            <p style="margin:12px 0 0">
                <a class="btn" href="list.php?type=people"><?= e(L('import.view_people')) ?></a>
            </p>
        <?php else: ?>
            <div style="border-left:4px solid #d33;padding:8px 12px;margin:0 0 10px">
                <strong><?= e(L('import.error_label')) ?></strong> <?= e((string)$job['error']) ?>
            </div>
            <p style="margin:0;font-size:13px;color:var(--text-dim)"><?= e(L('import.partial_warn')) ?></p>
        <?php endif; ?>
        <p style="margin:12px 0 0">
            <a class="btn" href="<?= e($cardBackUrl) ?>"><?= e(L('import.back')) ?></a>
        </p>
    </div>
<?php endif; ?>