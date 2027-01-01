<?php
/**
 * Hintergrund-Worker fuer Importe (nur CLI).
 *
 *   php import_worker.php <job-id>
 *
 * Liest den Job aus import_jobs, uebernimmt ihn und fuehrt den Import aus
 * (Logik in includes/import_job_run.php), damit import.php die Webseite
 * waehrend grosser Importe erreichbar haelt und den Fortschritt pollen kann.
 *
 * Auf Hostern, die Hintergrundprozesse blockieren, kann stattdessen ein
 * Cron-Job auf import_worker_cron.php zeigen — derselbe Code-Pfad.
 */
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/import_jobs.php';
require_once __DIR__ . '/includes/import_job_run.php';

$jobId = (int)($argv[1] ?? 0);
if ($jobId <= 0) {
    fwrite(STDERR, "Usage: php import_worker.php <job-id>\n");
    exit(1);
}

import_worker_log("job $jobId: Worker-Prozess gestartet (binary=" . PHP_BINARY . ", sapi=" . php_sapi_name() . ")");

try {
    $pdo = db();
    import_jobs_ensure_schema($pdo);
    try {
        setting_set('import_worker_last_run', date('Y-m-d H:i:s'));
        setting_set('import_worker_last_mode', 'worker');
    } catch (Throwable $e) {
        // Statusvermerk ist optional
    }
} catch (Throwable $t) {
    import_worker_log("job $jobId: DB-Verbindung fehlgeschlagen: " . $t->getMessage());
    fwrite(STDERR, "DB error: " . $t->getMessage() . "\n");
    exit(1);
}

$st = $pdo->prepare('SELECT * FROM import_jobs WHERE id = ? AND status = \'queued\'');
$st->execute([$jobId]);
$job = $st->fetch();
if (!$job) {
    import_worker_log("job $jobId: nicht wartend oder unbekannt - uebersprungen");
    exit(0);
}

// Sicherheitsnetz: ein Fatal Error ausserhalb des try/catch (z. B. in
// Includes) soll den Job nicht auf "running" hängen lassen, sondern
// sichtbar fehlschlagen lassen.
register_shutdown_function(static function () use ($pdo, $jobId): void {
    $err = error_get_last();
    if ($err && in_array((int)($err['type'] ?? 0),
            [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        try {
            $pdo->prepare("UPDATE import_jobs SET status = 'failed', error = ?, finished_at = NOW(), heartbeat_at = NOW() WHERE id = ? AND status = 'running'")
                ->execute([
                    'PHP-Fehler: ' . (string)($err['message'] ?? '?')
                        . ' in ' . (string)($err['file'] ?? '?') . ':' . (int)($err['line'] ?? 0),
                    $jobId,
                ]);
            import_worker_log("job $jobId: Fatal Error, Job als failed markiert");
            if (function_exists('app_log')) {
                app_log('critical', 'import', 'Fataler Fehler in Import-Job ' . $jobId . ': ' . (string)($err['message'] ?? '?'),
                    ['job_id' => $jobId], null, (string)($err['file'] ?? ''), (int)($err['line'] ?? 0));
            }
        } catch (Throwable $e) {
            // nichts mehr tun
        }
    }
});

import_job_run($job);