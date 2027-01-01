<?php
/**
 * Statuskarte fuer einen Import-Job ($job) — wird von import.php und
 * importexport.php (Hub-Seite) eingebunden, damit ein laufender Import
 * direkt sichtbar ist. $cardBackUrl steuert den Zurueck-Link.
 */
$cardBackUrl = $cardBackUrl ?? 'import.php';
$job = $job ?? null;
?>
<?php if ($job !== null): ?>
    <?php $jobStatus = (string)$job['status']; ?>
    <div class="card">
        <h3><?= e(L('import.heading')) ?> &middot; <?= e(L('import.status.' . $jobStatus)) ?></h3>
        <?php if (in_array($jobStatus, ['queued', 'running'], true)): ?>
            <p class="u-margin-0-0-10px u-color-text-dim">
                <?= e(L('import.status.' . $jobStatus)) ?>
            </p>
            <div id="imp-job" hidden
                 data-id="<?= (int)$job['id'] ?>"
                 data-delay="<?= !empty($job['resume_state']) ? 50 : 1500 ?>"
                 data-phases="<?= e(json_encode([
                     'start'  => L('import.phase.start'),
                     'pass1'  => L('import.phase.pass1'),
                     'pass2'  => L('import.phase.pass2'),
                     'post'   => L('import.phase.post'),
                     'recalc' => L('import.phase.recalc'),
                     'done'   => L('import.phase.done'),
                 ], JSON_UNESCAPED_UNICODE)) ?>"></div>
            <div class="u-height-8px u-border-radius-4px u-background-var-border-e5e5e5 u-overflow-hidden">
                <div class="u-height-100 u-width-30 u-border-radius-4px u-background-4a90d9 u-animation-imp-slide-1-2s-ease-in-out-infinite-alternate" id="imp-bar"></div>
            </div>
            <p class="u-margin-10px-0-0 u-font-size-13px u-color-text-dim">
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
            <div id="imp-live-wrap"<?= $hasLive ? '' : ' hidden' ?>>
                <table class="stats u-margin-10px-0-0">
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
            <div id="imp-stuck" class="imp-stuck"<?= $cardStuck ? '' : ' hidden' ?>>
                <strong><?= e(L('import.stuck_title')) ?></strong>
                <p class="u-margin-6px-0-0 u-color-text-dim"><?= e(L('import.stuck_why')) ?></p>
                <p class="u-margin-8px-0-0"><strong><?= e(L('import.stuck_inline')) ?></strong></p>
                <p class="u-margin-8px-0-0 u-color-text-dim"><?= e(L('import.stuck_cron')) ?></p>
                <p class="u-margin-4px-0-0"><code class="u-word-break-break-all"><?= e($cronCmd) ?></code></p>
                <p class="u-margin-8px-0-0 u-color-text-dim"><?= e(L('import.stuck_host')) ?></p>
                <p class="u-margin-8px-0-0 u-font-size-12px u-color-text-dim"><?= e(L('import.stuck_log')) ?></p>
                <pre class="u-margin-4px-0-0 u-padding-6px-8px u-background-rgba-0-0-0-06 u-font-size-11px u-overflow-auto" id="imp-workerlog"><?= e($cardStuck ? import_worker_log_tail(8) : '') ?></pre>
            </div>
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
                <p class="u-margin-12px-0-0 u-color-d33"><strong><?= e(L('import.error_count', (string)count($res['errors']))) ?></strong></p>
                <ul class="u-margin-4px-0-0 u-font-size-12px u-color-text-dim">
                    <?php foreach (array_slice($res['errors'], 0, 20) as $err): ?>
                        <li><?= e($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <p class="u-margin-12px-0-0 u-color-text-dim"><?= e(L('import.no_errors')) ?></p>
            <?php endif; ?>
            <?php if (!empty($res['log'])): ?>
                <p class="u-margin-12px-0-0 u-font-size-12px u-color-text-dim">
                    <?= e(implode(' &middot; ', (array)$res['log'])) ?>
                </p>
            <?php endif; ?>
            <p class="u-margin-12px-0-0">
                <a class="btn" href="list.php?type=people"><?= e(L('import.view_people')) ?></a>
            </p>
        <?php else: ?>
            <div class="u-border-left-4px-solid-d33 u-padding-8px-12px u-margin-0-0-10px">
                <strong><?= e(L('import.error_label')) ?></strong> <?= e((string)$job['error']) ?>
            </div>
            <p class="u-margin-0 u-font-size-13px u-color-text-dim"><?= e(L('import.partial_warn')) ?></p>
        <?php endif; ?>
        <p class="u-margin-12px-0-0">
            <a class="btn" href="<?= e($cardBackUrl) ?>"><?= e(L('import.back')) ?></a>
        </p>
    </div>
<?php endif; ?>