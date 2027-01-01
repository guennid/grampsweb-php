<?php
/**
 * Cron-Einstiegspunkt fuer Importe auf Hostern, die Hintergrundprozesse
 * blockieren (proc_open deaktiviert, keine CLI im Web-Pfad o. a.).
 *
 * Im Host-Panel einen Cron-Job (z. B. jede Minute) einrichten:
 *
 *   php /pfad/zur/website/import_worker_cron.php
 *
 * Das Skript ist idempotent: es uebernimmt jeweils den aeltesten wartenden
 * Job und laeuft ohne Job sofort wieder heraus. Mehrere Aufrufe parallel
 * sind unbedenklich (der Job wird per Status-Claim uebernommen).
 */
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/import_jobs.php';
require_once __DIR__ . '/includes/import_job_run.php';

$pdo = db();
import_jobs_ensure_schema($pdo);
try {
    setting_set('import_worker_last_run', date('Y-m-d H:i:s'));
    setting_set('import_worker_last_mode', 'cron');
} catch (Throwable $e) {
    // Statusvermerk ist optional
}

$st  = $pdo->query("SELECT * FROM import_jobs WHERE status = 'queued' ORDER BY id LIMIT 1");
$job = $st->fetch();
if (!$job) {
    exit(0); // nichts zu tun
}

import_job_run($job);