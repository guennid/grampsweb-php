<?php
/**
 * Tick-Endpoint fuer den Slice-Modus: arbeitet einen zeitlich begrenzten
 * Brocken des laufenden Imports direkt im aktuellen Web-Request.
 *
 * Das ist die Alternative fuer Hoster, die weder Hintergrundprozesse
 * (proc_open/exec) noch Cron erlauben: Das Polling der Statuskarte
 * (includes/import_job_card.php) ruft dieses Endpoint solange auf, bis
 * der Job fertig ist. Jeder Aufruf laeuft max. ~12 Sekunden und gibt das
 * gleiche JSON wie import_status.php zurueck.
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/import_jobs.php';
require_once __DIR__ . '/includes/import_job_run.php';

start_session();
require_login();

header('Content-Type: application/json; charset=utf-8');

$me = current_user();
if (($me['role'] ?? '') !== 'admin') {
    http_response_code(403);
    echo json_encode(['error' => 'forbidden']);
    exit;
}

// Session-Lock sofort freigeben, damit parallele Requests/Polls waehrend
// eines Slices (~12 s) nicht an der PHP-Session blockieren.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

// Langere Requests erlauben, sofern der Host es zulaesst (function_exists
// schuetzt gegen disable_functions).
if (function_exists('set_time_limit')) {
    @set_time_limit(0);
}

$pdo = db();
import_jobs_ensure_schema($pdo);

$id  = (int)($_GET['id'] ?? 0);
$st  = $pdo->prepare('SELECT * FROM import_jobs WHERE id = ?');
$st->execute([$id]);
$job = $st->fetch();
if (!$job) {
    echo json_encode(['error' => 'unknown'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Nur einen Slice arbeiten, wenn keiner laeuft:
//  - 'queued':  noch von niemandem uebernommen (Worker-Start scheiterte)
//  - 'running' mit Heartbeat aelter als 60 s: vorheriger Tick wurde abgebrochen
$staleRunning = $job['status'] === 'running'
    && ($job['heartbeat_at'] === null
        || strtotime((string)$job['heartbeat_at']) < time() - 60);
if ($job['status'] === 'queued' || $staleRunning) {
    import_job_slice($job, 12);
}

echo json_encode(import_job_json($pdo, $id), JSON_UNESCAPED_UNICODE);