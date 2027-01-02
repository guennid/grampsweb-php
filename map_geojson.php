<?php
/**
 * GeoJSON-Export der Kartendaten (Orte, Ereignisse, Bewegungen).
 * Gleiche Filter wie map.php/map_data.php; ?download=1 als Datei-Download.
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/map_lib.php';
require_login();

if (!headers_sent()) {
    header('Content-Type: application/geo+json; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
}
$filters = map_filters_from_request($_GET);
try {
    $geo = map_build_geojson(db(), $filters);
    $json = json_encode($geo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (($geo['properties']['filters'] ?? []) !== [] && ($_GET['download'] ?? '') === '1') {
        header('Content-Disposition: attachment; filename="gramps-karte-' . date('Y-m-d') . '.geojson"');
    }
    echo $json !== false ? $json : '{"type":"FeatureCollection","features":[]}';
} catch (Throwable $e) {
    app_log('error', 'map', 'GeoJSON-Export fehlgeschlagen: ' . $e->getMessage(), ['filters' => $filters], $e);
    http_response_code(500);
    echo json_encode(['error' => L('map.error')], JSON_UNESCAPED_UNICODE);
}
exit;
