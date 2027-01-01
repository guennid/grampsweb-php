<?php
/**
 * JSON-Endpunkt fuer die globale Suche (Strg+K): schnelle Treffer ueber
 * alle Objekttypen, maximal 4 pro Typ.
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/search_lib.php';
require_login();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

$q = trim((string)($_GET['q'] ?? ''));
if (mb_strlen($q) < 2) {
    echo json_encode(['query' => $q, 'groups' => [], 'more_url' => 'search.php'], JSON_UNESCAPED_UNICODE);
    exit;
}
$filters = search_filters_from_array(['q' => $q, 'type' => 'all']);
try {
    $res = search_run(db(), $filters, 4, 1, false);
    $groups = [];
    foreach ($res['groups'] as $g) {
        if (!empty($g['items'])) {
            $groups[] = ['type' => $g['type'], 'label' => $g['label'], 'items' => $g['items']];
        }
    }
    echo json_encode([
        'query' => $q,
        'groups' => $groups,
        'more_url' => 'search.php?' . http_build_query(['q' => $q, 'type' => 'all']),
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if (function_exists('app_log')) {
        app_log('error', 'search', 'Globale Suche fehlgeschlagen: ' . $e->getMessage(), ['q' => $q], $e);
    }
    http_response_code(500);
    echo json_encode(['error' => 'Suche fehlgeschlagen'], JSON_UNESCAPED_UNICODE);
}
exit;
