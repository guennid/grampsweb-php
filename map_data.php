<?php
/**
 * JSON-Daten fuer die interaktive Karte (Orte/Ereignisse mit Koordinaten).
 * Filter: year_from, year_to, event_type, place_type.
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/map_lib.php';
require_login();

if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
}
$filters = map_filters_from_request($_GET);
try {
    echo json_encode(map_build_data(db(), $filters), JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    app_log('error', 'map', 'Kartendaten konnten nicht geladen werden: ' . $e->getMessage(), ['filters' => $filters], $e);
    http_response_code(500);
    echo json_encode(['error' => L('map.error')], JSON_UNESCAPED_UNICODE);
}
exit;
