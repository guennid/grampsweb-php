<?php
/**
 * Health-Endpunkt fuer Monitoring/Uptime-Checks (ohne Login).
 * Liefert JSON mit HTTP 200 (ok) oder 503 (Fehler).
 */
require_once __DIR__ . '/includes/functions.php';

$result = monitoring_health_checks();
http_response_code($result['status'] === 'ok' ? 200 : 503);
if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
}
echo json_encode($result, JSON_UNESCAPED_UNICODE);
exit;
