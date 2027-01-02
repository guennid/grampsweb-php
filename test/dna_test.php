<?php
/**
 * Automatisierter Test fuer die DNA-Verwaltung (isoliert, PHP 7.4+):
 * - Schema (dna_tests/dna_matches), Validierung und Speichern
 * - Personenauflösung, Zuordnung von Testperson und Match-Person
 * - Match-Suche, Filter, Sortierung und Pagination
 * - Berechnung gemeinsamer Vorfahren inkl. Verwandtschaftsbezeichnung
 * - Rollen-/Datenschutzschutz und CSP-konforme Oberflaechen
 *
 * Aufruf: php test/dna_test.php
 */
declare(strict_types=1);

require __DIR__ . '/test_lib.php';

$dbName = test_temp_db_name('grampsweb_dna_test');
$mediaDir = test_temp_dir('grampsweb_dna_media');
putenv('GRAMPS_TEST_DB_NAME=' . $dbName);
putenv('GRAMPS_TEST_MEDIA_DIR=' . $mediaDir);

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/dna_lib.php';

start_session();
$pdo = test_create_temp_db($dbName);
test_load_schema($pdo);
dna_ensure_schema($pdo);
dna_ensure_schema($pdo);

echo "== Schema ==\n";
$tables = ['dna_tests', 'dna_matches'];
foreach ($tables as $t) {
    $cnt = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '" . $t . "'")->fetchColumn();
    test_ok('Tabelle vorhanden: ' . $t, $cnt === 1);
}

// Testbenutzer (fuer Rollenpruefung und created_by)
$uids = [];
foreach (['admin', 'editor', 'viewer', 'guest'] as $role) {
    $pdo->prepare("INSERT INTO users (username, password_hash, display_name, role, must_change_password) VALUES (?, ?, ?, ?, 0)")
        ->execute(['t_' . $role, password_hash('TestPass!2345', PASSWORD_DEFAULT), 'Test ' . $role, $role]);
    $uids[$role] = (int)$pdo->lastInsertId();
}
$_SESSION['user_id'] = $uids['editor'];
test_ok('Editor ist Redakteur und nicht datenschutzbeschraenkt', is_editor() && !is_privacy_restricted());
$_SESSION['user_id'] = $uids['viewer'];
test_ok('Viewer darf lesen und sehen alles', !is_editor() && !is_privacy_restricted());
$_SESSION['user_id'] = $uids['guest'];
test_ok('Gast ist datenschutzbeschraenkt', !is_editor() && is_privacy_restricted());
$_SESSION['user_id'] = $uids['editor'];

echo "== Testdaten (Stammbaum) ==\n";
$people = [
    'I1001' => ['Johann', 'Alt', '1900-01-01', '1970-01-01'],
    'I1002' => ['Maria', 'Alt', '1902-01-01', '1980-01-01'],
    'I1003' => ['Karl', 'Alt', '1925-01-01', '1990-01-01'],
    'I1004' => ['Anna', 'Alt', '1927-01-01', '2000-01-01'],
    'I1005' => ['Peter', 'Test', '1950-01-01', '2020-01-01'],
    'I1006' => ['Ingrid', 'Test', '1928-01-01', '2010-01-01'],
    'I1007' => ['Sabine', 'Test', '1952-01-01', '2022-01-01'],
    'I1008' => ['Clara', 'Cousin', '1955-01-01', '2020-01-01'],
    'I1009' => ['Otto', 'Cousin', '1952-01-01', '2015-01-01'],
    'I1010' => ['Paul', 'Cousin', '1954-01-01', '2018-01-01'],
    'I1011' => ['Emil', 'Cousin', '1980-01-01', null],
    'I1012' => ['Unrelated', 'Person', '1970-01-01', null],
];
$stP = $pdo->prepare('INSERT INTO people (gramps_id, given_name, surname, birth_date, death_date) VALUES (?, ?, ?, ?, ?)');
$pid = [];
foreach ($people as $gid => [$given, $surname, $birth, $death]) {
    $stP->execute([$gid, $given, $surname, $birth, $death]);
    $pid[$gid] = (int)$pdo->lastInsertId();
}
$famDefs = [
    'F1001' => ['I1001', 'I1002', ['I1003', 'I1004']],
    'F1002' => ['I1003', 'I1006', ['I1005', 'I1007']],
    'F1003' => ['I1004', 'I1009', ['I1008']],
    'F1004' => ['I1008', 'I1010', ['I1011']],
];
foreach ($famDefs as $fgid => [$husb, $wife, $kids]) {
    $pdo->prepare('INSERT INTO families (gramps_id, husband_id, wife_id) VALUES (?, ?, ?)')
        ->execute([$fgid, $pid[$husb], $pid[$wife]]);
    $fid = (int)$pdo->lastInsertId();
    foreach ($kids as $k) {
        $pdo->prepare('INSERT INTO family_children (family_id, child_id) VALUES (?, ?)')->execute([$fid, $pid[$k]]);
    }
}
test_ok('12 Personen und 4 Familien angelegt',
    test_count($pdo, 'people') === 12 && test_count($pdo, 'families') === 4);

echo "== Personenaufloesung und Helfer ==\n";
test_ok('Gramps-ID aufloesen', dna_resolve_person($pdo, 'I1005') === $pid['I1005']);
test_ok('Interne ID aufloesen', dna_resolve_person($pdo, (string)$pid['I1008']) === $pid['I1008']);
test_ok('Leer/Unbekannt ergibt null', dna_resolve_person($pdo, '') === null && dna_resolve_person($pdo, 'I9999') === null);
test_ok('Gramps-ID zuruecklesen', dna_person_gramps_id($pdo, $pid['I1005']) === 'I1005');
test_ok('Datum validieren', dna_valid_iso_date('2024-02-29') && !dna_valid_iso_date('2024-02-31') && !dna_valid_iso_date('01.01.2024'));
test_ok('URL validieren', dna_valid_url('') && dna_valid_url('https://example.org/x')
    && !dna_valid_url('javascript:alert(1)') && !dna_valid_url('ftp://example.org'));
$pd = dna_parse_decimal('245,5');
test_ok('Dezimal mit Komma', $pd[0] === 245.5 && $pd[1] === false);
$pd = dna_parse_decimal('abc');
test_ok('Ungueltige Dezimalzahl', $pd[0] === null && $pd[1] === true);
$pd = dna_parse_decimal('-3');
test_ok('Negative Dezimalzahl ungueltig', $pd[0] === null && $pd[1] === true);
test_ok('Dezimal-Eingabeformat', dna_decimal_input('245.50') === '245.5' && dna_decimal_input(null) === '');
test_ok('cM-Formatierung', dna_format_cm('245.50') === '245,5');
test_ok('Textauszug kuerzen', mb_strlen(dna_excerpt(str_repeat('a', 200), 50)) === 50);

echo "== DNA-Tests speichern/validieren ==\n";
$res = dna_test_save($pdo, null, [
    'name' => 'Peter Autosomal',
    'provider' => 'ancestry',
    'test_type' => 'autosomal',
    'person_id' => 'I1005',
    'kit_id' => 'KIT-001',
    'test_date' => '2024-05-01',
    'result_url' => 'https://example.org/result/1',
    'notes' => 'Erster Test',
], $uids['editor']);
test_ok('Test anlegen', $res['errors'] === [] && $res['id'] > 0, implode(' | ', $res['errors']));
$test1 = (int)$res['id'];
$row = test_row($pdo, 'SELECT * FROM dna_tests WHERE id = ?', [$test1]);
test_ok('Testfelder gespeichert', $row !== null && $row['name'] === 'Peter Autosomal'
    && $row['provider'] === 'ancestry' && $row['test_type'] === 'autosomal'
    && (int)$row['person_id'] === $pid['I1005'] && $row['kit_id'] === 'KIT-001'
    && $row['test_date'] === '2024-05-01' && (int)$row['created_by'] === $uids['editor']);

$res = dna_test_save($pdo, null, [
    'name' => '',
    'provider' => 'unbekannt',
    'test_type' => 'unbekannt',
    'person_id' => 'I9999',
    'test_date' => '2024-02-31',
    'result_url' => 'javascript:alert(1)',
], $uids['editor']);
test_ok('Ungueltiger Test wird abgelehnt (6 Fehler)', count($res['errors']) === 6,
    'Fehler=' . count($res['errors']) . ' ' . implode(' | ', $res['errors']));
test_ok('Kein ungueltiger Test gespeichert', test_count($pdo, 'dna_tests') === 1);

$res = dna_test_save($pdo, $test1, [
    'name' => 'Peter Autosomal (Update)',
    'provider' => 'myheritage',
    'test_type' => 'autosomal',
    'person_id' => (string)$pid['I1005'],
    'kit_id' => 'KIT-001',
    'test_date' => '2024-06-01',
    'result_url' => '',
    'notes' => '',
], $uids['editor']);
$row = test_row($pdo, 'SELECT * FROM dna_tests WHERE id = ?', [$test1]);
test_ok('Test aktualisieren', $res['errors'] === [] && $row !== null
    && $row['name'] === 'Peter Autosomal (Update)' && $row['provider'] === 'myheritage'
    && $row['test_date'] === '2024-06-01' && $row['notes'] === null);

// Zweiter Test: Anna, ohne Personenzuordnung beim Match usw.
$res = dna_test_save($pdo, null, [
    'name' => 'Anna MyHeritage',
    'provider' => 'myheritage',
    'test_type' => 'mtdna',
    'person_id' => 'I1004',
    'kit_id' => 'KIT-002',
    'test_date' => '',
    'result_url' => '',
    'notes' => '',
], $uids['admin']);
$test2 = (int)$res['id'];
test_ok('Zweiter Test angelegt', $res['errors'] === [] && $test2 > 0);
$res = dna_test_save($pdo, 999999, [
    'name' => 'Fehlt',
    'provider' => 'other',
    'test_type' => 'autosomal',
    'person_id' => '',
], $uids['editor']);
test_ok('Update eines unbekannten Tests meldet Fehler', $res['errors'] !== [] && $res['id'] === 0);

echo "== Matches speichern/validieren ==\n";
$mkMatch = static function (array $data) use ($pdo, $uids): array {
    return dna_match_save($pdo, null, $data, $uids['editor']);
};
$res = $mkMatch([
    'test_id' => $test1,
    'name' => 'Clara Match',
    'person_id' => 'I1008',
    'shared_cm' => '245,5',
    'longest_cm' => '80',
    'segments' => '12',
    'relationship' => '1st cousin',
    'match_url' => 'https://example.org/match/clara',
    'notes' => 'Gemeinsame Grosseltern',
]);
test_ok('Match anlegen', $res['errors'] === [] && $res['id'] > 0, implode(' | ', $res['errors']));
$matchClara = (int)$res['id'];
$mrow = test_row($pdo, 'SELECT * FROM dna_matches WHERE id = ?', [$matchClara]);
test_ok('Matchfelder gespeichert', $mrow !== null && (int)$mrow['test_id'] === $test1
    && (int)$mrow['person_id'] === $pid['I1008'] && (float)$mrow['shared_cm'] === 245.5
    && (float)$mrow['longest_cm'] === 80.0 && (int)$mrow['segments'] === 12
    && $mrow['relationship'] === '1st cousin');

$res = $mkMatch([
    'test_id' => 999999,
    'name' => '',
    'person_id' => 'I9999',
    'shared_cm' => 'abc',
    'longest_cm' => '999999',
    'segments' => 'abc',
    'relationship' => 'x',
    'match_url' => 'javascript:alert(2)',
    'notes' => '',
]);
test_ok('Ungueltiger Match wird abgelehnt (mind. 6 Fehler)', count($res['errors']) >= 6,
    'Fehler=' . count($res['errors']) . ' ' . implode(' | ', $res['errors']));
test_ok('Kein ungueltiger Match gespeichert', test_count($pdo, 'dna_matches') === 1);

$res = $mkMatch([
    'test_id' => $test1, 'name' => 'Laengstes zu gross', 'person_id' => '',
    'shared_cm' => '50', 'longest_cm' => '51', 'segments' => '', 'relationship' => '', 'match_url' => '', 'notes' => '',
]);
test_ok('Laengstes Segment > geteilte cM wird abgelehnt', $res['errors'] !== []);
$res = $mkMatch([
    'test_id' => $test1, 'name' => 'Negative Segmente', 'person_id' => '',
    'shared_cm' => '50', 'longest_cm' => '', 'segments' => '-1', 'relationship' => '', 'match_url' => '', 'notes' => '',
]);
test_ok('Negative Segmente werden abgelehnt', $res['errors'] !== []);

$matchEmil = (int)$mkMatch([
    'test_id' => $test1, 'name' => 'Emil Cousin', 'person_id' => 'I1011',
    'shared_cm' => '60', 'longest_cm' => '30', 'segments' => '4',
    'relationship' => '1st cousin once removed', 'match_url' => '', 'notes' => '',
])['id'];
$matchUnlinked = (int)$mkMatch([
    'test_id' => $test1, 'name' => 'Unbekannter Match', 'person_id' => '',
    'shared_cm' => '30', 'longest_cm' => '', 'segments' => '', 'relationship' => '', 'match_url' => '', 'notes' => 'offen',
])['id'];
$matchTest2 = (int)$mkMatch([
    'test_id' => $test2, 'name' => 'Clara Duplicate', 'person_id' => '',
    'shared_cm' => '100', 'longest_cm' => '50', 'segments' => '6', 'relationship' => '', 'match_url' => '', 'notes' => '',
])['id'];
test_ok('Weitere Matches angelegt', test_count($pdo, 'dna_matches') === 4);

$res = dna_match_save($pdo, $matchEmil, [
    'test_id' => $test1, 'name' => 'Emil Cousin (Update)', 'person_id' => 'I1011',
    'shared_cm' => '61,5', 'longest_cm' => '31', 'segments' => '5',
    'relationship' => '1st cousin once removed', 'match_url' => '', 'notes' => 'aktualisiert',
], $uids['editor']);
$mrow = test_row($pdo, 'SELECT * FROM dna_matches WHERE id = ?', [$matchEmil]);
test_ok('Match aktualisieren', $res['errors'] === [] && $mrow !== null
    && $mrow['name'] === 'Emil Cousin (Update)' && (float)$mrow['shared_cm'] === 61.5
    && (int)$mrow['segments'] === 5 && $mrow['notes'] === 'aktualisiert');

echo "== Gemeinsame Vorfahren ==\n";
$ca = dna_common_ancestors($pdo, $pid['I1005'], $pid['I1008']);
$closestIds = array_map(static function (array $a): int { return (int)$a['id']; }, $ca['closest']);
sort($closestIds);
$expectClosest = [$pid['I1001'], $pid['I1002']];
sort($expectClosest);
test_ok('Cousins 1. Grades: 2 gemeinsame Grosseltern', $ca['common_count'] === 2
    && $closestIds === $expectClosest, 'count=' . $ca['common_count']);
test_ok('Cousins 1. Grades: Tiefe 2/2 und Bezeichnung', $ca['closest'][0]['depth_a'] === 2
    && $ca['closest'][0]['depth_b'] === 2 && $ca['relationship'] === L('dna.rel.cousins', '1'));
test_ok('Vorfahren-Details enthalten Name und Link', $ca['ancestors'][0]['name'] === 'Johann Alt'
    && str_starts_with((string)$ca['ancestors'][0]['url'], 'person.php?id='));

$ca = dna_common_ancestors($pdo, $pid['I1005'], $pid['I1007']);
$closestNames = array_map(static function (array $a): string { return (string)$a['name']; }, $ca['closest']);
sort($closestNames);
test_ok('Geschwister: Eltern als naechste gemeinsame Vorfahren', $ca['relationship'] === L('dna.rel.siblings')
    && $closestNames === ['Ingrid Test', 'Karl Alt'], implode(',', $closestNames));

$ca = dna_common_ancestors($pdo, $pid['I1005'], $pid['I1004']);
test_ok('Tante/Neffe: Tiefe 2/1', $ca['relationship'] === L('dna.rel.aunt_uncle')
    && $ca['min_total'] === 3 && $ca['common_count'] === 2);

$ca = dna_common_ancestors($pdo, $pid['I1005'], $pid['I1011']);
test_ok('Cousin 1. Grades 1 Generation entfernt', $ca['relationship'] === L('dna.rel.cousins_removed', '1', '1')
    && $ca['min_total'] === 5 && $ca['common_count'] === 2);

$ca = dna_common_ancestors($pdo, $pid['I1005'], $pid['I1001']);
test_ok('Match ist direkter Vorfahr', $ca['common_count'] === 1 && $ca['relationship'] === L('dna.rel.b_is_ancestor', '2')
    && $ca['ancestors'][0]['depth_a'] === 2 && $ca['ancestors'][0]['depth_b'] === 0);
$ca = dna_common_ancestors($pdo, $pid['I1001'], $pid['I1005']);
test_ok('Testperson ist direkter Vorfahr', $ca['relationship'] === L('dna.rel.a_is_ancestor', '2')
    && $ca['ancestors'][0]['depth_a'] === 0 && $ca['ancestors'][0]['depth_b'] === 2);

$ca = dna_common_ancestors($pdo, $pid['I1005'], $pid['I1005']);
test_ok('Identische Person', $ca['same_person'] === true && $ca['relationship'] === L('dna.rel.same'));
$ca = dna_common_ancestors($pdo, $pid['I1005'], $pid['I1012']);
test_ok('Unverbundene Person: keine gemeinsamen Vorfahren', $ca['ancestors'] === [] && $ca['common_count'] === 0
    && $ca['relationship'] === '');
$ca = dna_common_ancestors($pdo, 0, $pid['I1005']);
test_ok('Fehlende Person ergibt leere Liste', $ca['ancestors'] === [] && $ca['same_person'] === false);
$ca = dna_common_ancestors($pdo, $pid['I1005'], $pid['I1008'], 1);
test_ok('Generationsgrenze wird beachtet', $ca['ancestors'] === []);

echo "== Match-Suche, Filter, Sortierung, Pagination ==\n";
$f = dna_match_filters_from_request([]);
test_ok('Leere Filter und Standardsortierung', $f['q'] === '' && $f['test_id'] === 0
    && $f['min_cm'] === null && $f['max_cm'] === null && $f['linked'] === '' && $f['sort'] === 'cm_desc');
$f = dna_match_filters_from_request(['min_cm' => '200', 'max_cm' => '100', 'linked' => 'x', 'sort' => 'bad', 'test_id' => '-2']);
test_ok('Filter werden bereinigt (min/max getauscht)', $f['min_cm'] === 100.0 && $f['max_cm'] === 200.0
    && $f['linked'] === '' && $f['sort'] === 'cm_desc' && $f['test_id'] === 0);

$r = dna_match_search($pdo, dna_match_filters_from_request([]), 1, 25);
test_ok('Alle Matches, Standardsortierung absteigend nach cM', $r['total'] === 4
    && array_map(static function (array $x): string { return (string)$x['name']; }, $r['rows'])
       === ['Clara Match', 'Clara Duplicate', 'Emil Cousin (Update)', 'Unbekannter Match']);
test_ok('Suchzeile enthaelt Test- und Personendaten', $r['rows'][0]['test_name'] === 'Peter Autosomal (Update)'
    && (int)$r['rows'][0]['test_person_id'] === $pid['I1005']
    && (int)$r['rows'][0]['person_id'] === $pid['I1008']
    && $r['rows'][0]['person_surname'] === 'Cousin'
    && $r['rows'][0]['test_type'] === 'autosomal');

$r = dna_match_search($pdo, dna_match_filters_from_request(['q' => 'Clara']), 1, 25);
test_ok('Suche nach Match-Name', $r['total'] === 2
    && array_column($r['rows'], 'name') === ['Clara Match', 'Clara Duplicate']);
$r = dna_match_search($pdo, dna_match_filters_from_request(['q' => 'Cousin']), 1, 25);
test_ok('Suche ueber zugeordnete Person / Beziehung', $r['total'] >= 2
    && in_array('Clara Match', array_column($r['rows'], 'name'), true));
$r = dna_match_search($pdo, dna_match_filters_from_request(['q' => 'KIT-002']), 1, 25);
test_ok('Suche nach Kit-ID des Tests', $r['total'] === 1 && $r['rows'][0]['name'] === 'Clara Duplicate');
$r = dna_match_search($pdo, dna_match_filters_from_request(['q' => 'offen']), 1, 25);
test_ok('Suche in Notizen', $r['total'] === 1 && $r['rows'][0]['name'] === 'Unbekannter Match');

$r = dna_match_search($pdo, dna_match_filters_from_request(['test_id' => $test1]), 1, 25);
test_ok('Filter nach Test', $r['total'] === 3);
$r = dna_match_search($pdo, dna_match_filters_from_request(['linked' => '1']), 1, 25);
test_ok('Filter nur zugeordnete Matches', $r['total'] === 2
    && array_column($r['rows'], 'name') === ['Clara Match', 'Emil Cousin (Update)']);
$r = dna_match_search($pdo, dna_match_filters_from_request(['linked' => '0']), 1, 25);
test_ok('Filter nur offene Matches', $r['total'] === 2);
$r = dna_match_search($pdo, dna_match_filters_from_request(['min_cm' => '100']), 1, 25);
test_ok('Filter min. cM', $r['total'] === 2);
$r = dna_match_search($pdo, dna_match_filters_from_request(['max_cm' => '70']), 1, 25);
test_ok('Filter max. cM', $r['total'] === 2);
$r = dna_match_search($pdo, dna_match_filters_from_request(['test_id' => $test1, 'linked' => '1', 'max_cm' => '100']), 1, 25);
test_ok('Kombinierte Filter', $r['total'] === 1 && $r['rows'][0]['name'] === 'Emil Cousin (Update)');
$r = dna_match_search($pdo, dna_match_filters_from_request(['q' => 'gibt es nicht']), 1, 25);
test_ok('Suche ohne Treffer', $r['total'] === 0 && $r['rows'] === [] && $r['pageCount'] === 1);

$r = dna_match_search($pdo, dna_match_filters_from_request(['sort' => 'cm_asc']), 1, 25);
test_ok('Sortierung aufsteigend', array_column($r['rows'], 'name') === ['Unbekannter Match', 'Emil Cousin (Update)', 'Clara Duplicate', 'Clara Match']);
$r = dna_match_search($pdo, dna_match_filters_from_request(['sort' => 'name']), 1, 25);
test_ok('Sortierung Name', array_column($r['rows'], 'name') === ['Clara Duplicate', 'Clara Match', 'Emil Cousin (Update)', 'Unbekannter Match']);
$r = dna_match_search($pdo, dna_match_filters_from_request(['sort' => 'test']), 1, 25);
test_ok('Sortierung Test', $r['rows'][0]['test_name'] === 'Anna MyHeritage');
$r = dna_match_search($pdo, dna_match_filters_from_request(['sort' => 'newest']), 1, 25);
test_ok('Sortierung neueste zuerst', (int)$r['rows'][0]['id'] === $matchTest2);

$r = dna_match_search($pdo, dna_match_filters_from_request([]), 2, 2);
test_ok('Pagination Seite 2 von 2', $r['total'] === 4 && $r['pageCount'] === 2 && $r['page'] === 2
    && count($r['rows']) === 2 && $r['rows'][0]['name'] === 'Emil Cousin (Update)');
$r = dna_match_search($pdo, dna_match_filters_from_request([]), 99, 2);
test_ok('Seite wird auf letzte Seite begrenzt', $r['page'] === 2);
$qs = dna_match_filters_query(dna_match_filters_from_request(['q' => 'Clara', 'min_cm' => '10,5', 'linked' => '1', 'sort' => 'name']));
parse_str($qs, $parsed);
test_ok('Filter-Query fuer Pagination', ($parsed['q'] ?? '') === 'Clara' && ($parsed['min_cm'] ?? '') === '10.5'
    && ($parsed['linked'] ?? '') === '1' && ($parsed['sort'] ?? '') === 'name');
test_ok('Standardfilter ergeben leeren Query-String', dna_match_filters_query(dna_match_filters_from_request([])) === '');

echo "== Kennzahlen, Listen und Loeschen ==\n";
$stats = dna_stats($pdo);
test_ok('Kennzahlen', $stats['tests'] === 2 && $stats['tests_linked'] === 2
    && $stats['matches'] === 4 && $stats['matches_linked'] === 2);
$tests = dna_tests_list($pdo);
$byName = [];
foreach ($tests as $t) {
    $byName[$t['name']] = $t;
}
test_ok('Testliste mit Match-Zaehlern und Person', isset($byName['Peter Autosomal (Update)'])
    && (int)$byName['Peter Autosomal (Update)']['match_count'] === 3
    && (int)$byName['Peter Autosomal (Update)']['linked_count'] === 2
    && $byName['Peter Autosomal (Update)']['person_surname'] === 'Test');
test_ok('Test-Detail und Match-Zaehler', dna_test_by_id($pdo, $test1) !== null
    && dna_test_match_count($pdo, $test1) === 3 && dna_test_by_id($pdo, 999999) === null);
$mrow = dna_match_by_id($pdo, $matchClara);
test_ok('Match-Detail inkl. Testperson', $mrow !== null && (int)$mrow['test_person_id'] === $pid['I1005']
    && $mrow['test_name'] === 'Peter Autosomal (Update)' && $mrow['person_gramps_id'] === 'I1008');

test_ok('Einzelnen Match loeschen', dna_match_delete($pdo, $matchUnlinked) && test_count($pdo, 'dna_matches') === 3);
test_ok('Unbekannten Match loeschen liefert false', !dna_match_delete($pdo, 999999));
test_ok('Test loeschen entfernt zugehoerige Matches', dna_test_delete($pdo, $test2)
    && test_count($pdo, 'dna_tests') === 1 && test_count($pdo, 'dna_matches') === 2
    && test_row($pdo, 'SELECT id FROM dna_matches WHERE id = ?', [$matchTest2]) === null);
test_ok('Unbekannten Test loeschen liefert false', !dna_test_delete($pdo, 999999));

echo "== Datenschutz, Navigation und Oberflaeche ==\n";
$_SERVER['SCRIPT_NAME'] = '/grampsweb-php/dna.php';
test_ok('Lese-Links duerfen DNA-Seite nicht oeffnen', !share_script_allowed());
$_SERVER['SCRIPT_NAME'] = '/grampsweb-php/dna_matches.php';
test_ok('Lese-Links duerfen Matchliste nicht oeffnen', !share_script_allowed());
$_SERVER['SCRIPT_NAME'] = '/grampsweb-php/dna_test_edit.php';
test_ok('Lese-Links duerfen Testformular nicht oeffnen', !share_script_allowed());

$root = dirname(__DIR__);
$header = (string)file_get_contents($root . '/includes/header.php');
test_ok('Navigation enthaelt DNA-Link nur ohne Datenschutzbeschraenkung',
    str_contains($header, "'dna.php', L('nav.dna')") && str_contains($header, "if (!is_privacy_restricted())"));
$dnaPhp = (string)file_get_contents($root . '/dna.php');
$testEdit = (string)file_get_contents($root . '/dna_test_edit.php');
$matchesPhp = (string)file_get_contents($root . '/dna_matches.php');
$matchEdit = (string)file_get_contents($root . '/dna_match_edit.php');
test_ok('DNA-Seiten pruefen Login und Datenschutz',
    str_contains($dnaPhp, "require_login()") && str_contains($dnaPhp, "privacy_deny_page('privacy.dna_denied')")
    && str_contains($matchesPhp, "privacy_deny_page('privacy.dna_denied')")
    && str_contains($testEdit, "require_editor()") && str_contains($matchEdit, "require_editor()"));
test_ok('Formulare sind CSRF-geschuetzt und nutzen Personen-Picker',
    substr_count($testEdit, 'csrf_token()') >= 2 && substr_count($matchEdit, 'csrf_token()') >= 2
    && str_contains($testEdit, 'data-people-picker="1"') && str_contains($matchEdit, 'data-people-picker="1"'));
test_ok('Loeschen nutzt Bestaetigungsdialoge', str_contains($testEdit, 'data-confirm=')
    && str_contains($matchEdit, 'data-confirm='));
test_ok('Matchliste enthaelt Filter und Pagination',
    str_contains($matchesPhp, 'name="q"') && str_contains($matchesPhp, 'name="test_id"')
    && str_contains($matchesPhp, 'name="linked"') && str_contains($matchesPhp, 'name="min_cm"')
    && str_contains($matchesPhp, 'name="max_cm"') && str_contains($matchesPhp, 'name="sort"')
    && str_contains($matchesPhp, 'pager_nav('));
test_ok('Matchliste berechnet und zeigt gemeinsame Vorfahren',
    str_contains($matchesPhp, 'dna_common_ancestors(') && str_contains($matchesPhp, 'dna.col_common')
    && str_contains($matchEdit, 'dna_common_ancestors(') && str_contains($matchEdit, 'dna.common_heading'));
$allNew = $dnaPhp . $testEdit . $matchesPhp . $matchEdit . (string)file_get_contents($root . '/includes/dna_lib.php');
test_ok('Neue Seiten sind CSP-konform (keine Inline-Skripte/Styles)',
    !str_contains($allNew, '<script') && !str_contains($allNew, 'style="') && !str_contains($allNew, 'onclick='));
$css = (string)file_get_contents($root . '/assets/css/style.css');
test_ok('CSS fuer DNA-Formulare und Vorfahrenlisten vorhanden',
    str_contains($css, '.dna-form-grid') && str_contains($css, '.dna-common-list'));
$de = require $root . '/lang/de.php';
$en = require $root . '/lang/en.php';
test_ok('Sprachschluessel vorhanden und paritaetisch',
    isset($de['nav.dna'], $de['privacy.dna_denied'], $de['dna.title'], $en['nav.dna'])
    && count(array_diff(array_keys($en), array_keys($de))) === 0
    && count(array_diff(array_keys($de), array_keys($en))) === 0);

test_finish();
