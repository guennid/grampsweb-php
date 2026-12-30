<?php
/**
 * Liefert den Status eines Import-Jobs als JSON (fuer das Polling in
 * import.php). Nur fuer angemeldete Admins.
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/import_jobs.php';

start_session();
require_login();

header('Content-Type: application/json; charset=utf-8');

$me = current_user();
if (($me['role'] ?? '') !== 'admin') {
    http_response_code(403);
    echo json_encode(['error' => 'forbidden']);
    exit;
}

import_jobs_ensure_schema(db());

// Diagnose: Job wartet seit >20 s und der Hintergrund-Worker hat ihn nicht
// uebernommen -> auf dem Host blockiert (proc_open deaktiviert o. a.).
// In diesem Fall uebernimmt import_tick.php den Import in kleinen Scheiben.
echo json_encode(import_job_json(db(), (int)($_GET['id'] ?? 0)), JSON_UNESCAPED_UNICODE);