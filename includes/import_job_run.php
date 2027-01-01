<?php
/**
 * Fuehrt einen Import-Job aus und schreibt Status/Fortschritt zurueck in
 * import_jobs. Genutzt von import_worker.php (Hintergrund-Prozess) und
 * import_worker_cron.php (Cron-Job auf Hostern ohne Hintergrundprozesse).
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/import_jobs.php';
require_once __DIR__ . '/gramps_import.php';
require_once __DIR__ . '/gedcom_import.php';

function import_job_remove_dir(string $dir): void
{
    if ($dir === '' || !is_dir($dir)) {
        return;
    }
    $items = @scandir($dir);
    if (is_array($items)) {
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $p = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($p)) {
                import_job_remove_dir($p);
            } else {
                @unlink($p);
            }
        }
    }
    @rmdir($dir);
}

/**
 * @param array        $job      Zeile aus import_jobs (id, path, replace_flag, wipe_flag)
 * @param callable|null $progress Fortschritts-Callback (phase, processed, el, counts)
 */
function import_job_run(array $job, ?callable $progress = null): void
{
    $pdo   = db();
    $jobId = (int)$job['id'];

    if ($progress === null) {
        $progress = static function (string $phase, int $processed, string $el = '', array $counts = []) use ($pdo, $jobId): void {
            try {
                if ($counts !== []) {
                    $pdo->prepare('UPDATE import_jobs SET phase = ?, processed = ?, current_el = ?, counts = ?, heartbeat_at = NOW() WHERE id = ?')
                        ->execute([$phase, $processed, $el, json_encode($counts), $jobId]);
                } else {
                    // Phasenwechsel ohne neue Zaelher-Stand: Zaelher beibehalten,
                    // nur die Hervorhebung des aktuellen Elements zuruecksetzen.
                    $pdo->prepare('UPDATE import_jobs SET phase = ?, processed = ?, current_el = ?, heartbeat_at = NOW() WHERE id = ?')
                        ->execute([$phase, $processed, $el, $jobId]);
                }
            } catch (Throwable $e) {
                // Fortschrittsfehler darf den Import nicht stoppen
            }
        };
    }

    // Atomarer Claim: nur wer queued->running schafft, fuehrt den Import aus
    // (schuetzt gegen Doppel-Import, wenn Worker und Cron parallel laufen).
    $upd = $pdo->prepare("UPDATE import_jobs SET status = 'running', started_at = NOW(), heartbeat_at = NOW() WHERE id = ? AND status = 'queued'");
    $upd->execute([$jobId]);
    if ($upd->rowCount() === 0) {
        import_worker_log("job $jobId: bereits von einem anderen Prozess uebernommen - uebersprungen");
        return;
    }
    import_worker_log("job $jobId: uebernommen, Import startet");

    try {
        $path = (string)$job['path'];
        $ext  = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $log  = [];
        if ($ext === 'ged') {
            $progress('start', 0);
            $res = gedcom_import($pdo, $path, (bool)$job['replace_flag'], (bool)$job['wipe_flag'], $log);
        } else {
            $imp = new GrampsImporter($pdo, (bool)$job['replace_flag'], $log);
            $res = $imp->run($path, (bool)$job['wipe_flag'], true, true, $progress);
        }
        $res['log'] = $log;
        $pdo->prepare("UPDATE import_jobs SET status = 'done', phase = 'done', result = ?, finished_at = NOW(), heartbeat_at = NOW() WHERE id = ?")
            ->execute([json_encode($res, JSON_UNESCAPED_UNICODE), $jobId]);
        @unlink($path);
        import_worker_log("job $jobId: abgeschlossen");
    } catch (Throwable $t) {
        $pdo->prepare("UPDATE import_jobs SET status = 'failed', error = ?, finished_at = NOW(), heartbeat_at = NOW() WHERE id = ?")
            ->execute([$t->getMessage(), $jobId]);
        import_worker_log("job $jobId: FEHLER: " . $t->getMessage());
        if (function_exists('app_log')) {
            app_log('error', 'import', 'Import-Job ' . $jobId . ' fehlgeschlagen: ' . $t->getMessage(), [
                'job_id' => $jobId,
                'filename' => (string)($job['filename'] ?? ''),
            ], $t);
        }
    }
}

/**
 * Slice-Modus ("Tick"): arbeitet den Import in zeitlich begrenzten Brocken
 * direkt im aktuellen Web-Request — fuer Hoster, die weder Hintergrund-
 * prozesse (proc_open) noch Cron erlauben. Das Polling der Statuskarte
 * (import_tick.php) ruft diese Funktion solange auf, bis der Job fertig ist;
 * jeder Aufruf laeuft spaetestens nach $budgetSec Sekunden und gibt den
 * Fortschritt in import_jobs zurueck. Der Wiederaufhaengepunkt liegt in
 * import_jobs.resume_state.
 */
function import_job_slice(array $job, int $budgetSec = 12): void
{
    $pdo   = db();
    $jobId = (int)$job['id'];
    $resume = json_decode((string)($job['resume_state'] ?? ''), true) ?: null;

    // Atomarer Claim: queued -> running. Ein 'running'-Job ohne frischen
    // Heartbeat (abgebrochener Tick, z. B. Host-Timeout) wird nach 60 s
    // zurueckgeholt und erneut uebernommen.
    $upd = $pdo->prepare(
        "UPDATE import_jobs
            SET status = 'running',
                started_at = IF(started_at IS NULL, NOW(), started_at),
                heartbeat_at = NOW()
          WHERE id = ?
            AND (status = 'queued'
                 OR (status = 'running' AND heartbeat_at IS NOT NULL
                     AND heartbeat_at < NOW() - INTERVAL 60 SECOND))"
    );
    $upd->execute([$jobId]);
    if ($upd->rowCount() === 0) {
        // Laufender Worker oder ein paralleler Tick ist zaehig — nichts zu tun.
        return;
    }
    import_worker_log("job $jobId: Slice-Modus, Budget {$budgetSec}s" . ($resume ? ' (Fortsetzung ' . (string)($resume['stage'] ?? '?') . ')' : ''));

    $progress = static function (string $phase, int $processed, string $el = '', array $counts = []) use ($pdo, $jobId): void {
        try {
            if ($counts !== []) {
                $pdo->prepare('UPDATE import_jobs SET phase = ?, processed = ?, current_el = ?, counts = ?, heartbeat_at = NOW() WHERE id = ?')
                    ->execute([$phase, $processed, $el, json_encode($counts), $jobId]);
            } else {
                $pdo->prepare('UPDATE import_jobs SET phase = ?, processed = ?, current_el = ?, heartbeat_at = NOW() WHERE id = ?')
                    ->execute([$phase, $processed, $el, $jobId]);
            }
        } catch (Throwable $e) {
            // Fortschrittsfehler darf den Import nicht stoppen
        }
    };

    try {
        $path = (string)$job['path'];
        $ext  = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $log  = [];
        if ($ext === 'ged') {
            // GEDCOM ist nicht in Teilscheiben teilbar: vollstaendig laufen.
            $progress('start', 0);
            $res = gedcom_import($pdo, $path, (bool)$job['replace_flag'], (bool)$job['wipe_flag'], $log);
        } else {
            $imp = new GrampsImporter($pdo, (bool)$job['replace_flag'], $log);
            $deadline = microtime(true) + $budgetSec;
            $budget = static fn (): bool => microtime(true) < $deadline;
            // Nur der allererste Slice darf loeschen und das Schema pruefen,
            // sonst waere der Fortschritt vorheriger Scheiben wieder weg und
            // jede Scheibe wuerde unnoetig DDL/information_schema-Queries ausfuehren.
            $isFirstSlice = ($resume === null);
            $res = $imp->run($path, $isFirstSlice && (bool)$job['wipe_flag'], $isFirstSlice, true, $progress, $budget, $resume);

            if (!empty($res['partial'])) {
                $r   = $res['resume'];
                // Fortschrittszaehler je Resume-Stufe. Bewusst als if/elseif
                // statt match(): match() ist erst ab PHP 8.0 verfuegbar und
                // der Produktionsserver laeuft mit PHP 7.4 (sonst Parse-Fehler
                // in dieser Datei => import_tick.php faellt mit 500 aus).
                $rStage = (string)($r['stage'] ?? '');
                if ($rStage === 'recalc') {
                    $pos = (int)($r['recalc_done'] ?? $r['pass2'] ?? $r['pass1'] ?? 0);
                } elseif ($rStage === 'post') {
                    $pos = (int)($r['pass2'] ?? $r['pass1'] ?? 0);
                } elseif ($rStage === 'pass2') {
                    $pos = (int)($r['pass2'] ?? 0);
                } else {
                    $pos = (int)($r['pass1'] ?? 0);
                }
                // Zurueck auf 'queued', damit der naechste Tick den Job
                // wieder uebernehmen kann ('running' bleibt nur waehrend
                // eines aktiven Slices uebrig).
                $pdo->prepare("UPDATE import_jobs SET status = 'queued', resume_state = ?, phase = ?, processed = ?, counts = ?, heartbeat_at = NOW() WHERE id = ?")
                    ->execute([
                        json_encode($r),
                        (string)$r['stage'],
                        $pos,
                        json_encode($r['counts'] ?? []),
                        $jobId,
                    ]);
                import_worker_log("job $jobId: Slice beendet bei {$r['stage']}=$pos");
                return;
            }
        }

        // Fertig: Gesamtzaehler aus der DB ins Resultat uebernehmen, damit die
        // Endanzeige auch im Slice-Modus die vollen Zahlen zeigt.
        $countsRow = $pdo->prepare('SELECT counts FROM import_jobs WHERE id = ?');
        $countsRow->execute([$jobId]);
        $counts = json_decode((string)($countsRow->fetchColumn() ?: ''), true) ?: [];
        foreach (['person', 'family', 'event', 'place', 'citation', 'source', 'repository', 'note', 'media', 'tag'] as $k) {
            if (isset($counts[$k])) {
                $res[$k] = $counts[$k];
            }
        }
        $res['log'] = $log;
        $pdo->prepare("UPDATE import_jobs SET status = 'done', phase = 'done', result = ?, finished_at = NOW(), heartbeat_at = NOW(), resume_state = NULL WHERE id = ?")
            ->execute([json_encode($res, JSON_UNESCAPED_UNICODE), $jobId]);
        @unlink($path);
        import_job_remove_dir($path . '.chunks');
        import_worker_log("job $jobId: abgeschlossen (Slice-Modus)");
    } catch (Throwable $t) {
        $jobPath = (string)($job['path'] ?? '');
        $cachedXml = (string)($resume['xml_path'] ?? ($jobPath . '.extracted.xml'));
        if ($cachedXml !== '' && $cachedXml !== $jobPath) {
            @unlink($cachedXml);
            @unlink($cachedXml . '.mediamap.json');
        }
        $chunksDir = (string)($resume['chunks_dir'] ?? ($jobPath . '.chunks'));
        if ($chunksDir !== '' && $chunksDir !== $jobPath) {
            import_job_remove_dir($chunksDir);
        }
        $pdo->prepare("UPDATE import_jobs SET status = 'failed', error = ?, finished_at = NOW(), heartbeat_at = NOW() WHERE id = ?")
            ->execute([$t->getMessage(), $jobId]);
        import_worker_log("job $jobId: FEHLER: " . $t->getMessage());
        if (function_exists('app_log')) {
            app_log('error', 'import', 'Import-Job ' . $jobId . ' fehlgeschlagen (Slice): ' . $t->getMessage(), [
                'job_id' => $jobId,
                'filename' => (string)($job['filename'] ?? ''),
            ], $t);
        }
    }
}