<?php
/**
 * Autocomplete-Endpunkt fuer die Personen-Auswahl (Editor-Formulare in
 * person.php / family.php). Ersetzt die fruehere Datalist mit allen
 * Personen (37k+ Eintraege, ~5 MB HTML pro Seite).
 *
 * GET people_search.php?q=...  ->  {"results":[{"id":1,"gramps_id":"I0001","name":"..."}]}
 */
require_once __DIR__ . '/includes/functions.php';
start_session();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['error' => 'unauthorized']);
    exit;
}
if (!is_editor()) {
    http_response_code(403);
    echo json_encode(['error' => 'forbidden']);
    exit;
}

$q = trim((string)($_GET['q'] ?? ''));
if (mb_strlen($q) < 2) {
    echo json_encode(['results' => []]);
    exit;
}

// Bis zu 4 Suchwoerter, jedes muss in Gramps-ID oder Name vorkommen
// (Umlaut-Varianten wie in search_like_cond(), aber begrenzt auf 25 Treffer).
// Fuer reine Namen (Tokens >= 4 Zeichen) nutzt die Suche den FULLTEXT-Index.
$ft = search_fulltext_query($q);
if ($ft !== null) {
    $sql = 'SELECT id, gramps_id, prefix, given_name, surname
              FROM people
             WHERE MATCH(prefix, given_name, surname) AGAINST (? IN BOOLEAN MODE)
             ORDER BY surname, given_name, prefix
             LIMIT 25';
    $params = [$ft];
} else {
    $tokens = array_slice(
        preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [],
        0,
        4
    );
    $conds  = [];
    $params = [];
    foreach ($tokens as $t) {
        $ors = [];
        foreach (name_variants($t) as $v) {
            foreach (['gramps_id', 'given_name', 'surname'] as $col) {
                $ors[]    = $col . ' LIKE ?';
                $params[] = '%' . $v . '%';
            }
        }
        $conds[] = '(' . implode(' OR ', $ors) . ')';
    }
    $sql = 'SELECT id, gramps_id, prefix, given_name, surname
              FROM people
             WHERE ' . implode(' AND ', $conds) . '
             ORDER BY surname, given_name, prefix
             LIMIT 25';
}

$results = [];
try {
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    foreach ($stmt->fetchAll() as $r) {
        $name = trim($r['prefix'] . ' ' . $r['given_name'] . ' ' . $r['surname']);
        $results[] = [
            'id'        => (int)$r['id'],
            'gramps_id' => (string)$r['gramps_id'],
            'name'      => $name !== '' ? $name : (string)$r['gramps_id'],
        ];
    }
} catch (Throwable $t) {
    http_response_code(500);
    echo json_encode(['error' => 'server_error']);
    exit;
}

echo json_encode(['results' => $results], JSON_UNESCAPED_UNICODE);
