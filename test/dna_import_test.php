<?php
/**
 * Automatisierter Test fuer DNA-Match-CSV-Import und Leeds-Cluster (isoliert, PHP 7.4+):
 * - CSV-Parser (BOM/Encoding, Trennzeichen, Anfuehrungszeichen, Limits)
 * - Spaltenzuordnung typischer Anbieter-Exporte (Ancestry, MyHeritage, FTDNA,
 *   23andMe, GEDmatch) und manuelle Zuordnung
 * - Vorschau mit Validierung, Duplikatpruefung (Datei + DB) und automatischer
 *   Personenzuordnung (fruehere Zuordnung, eindeutiger Name, mehrdeutig)
 * - Import in dna_matches inkl. shared_with und erneutem Import (idempotent)
 * - Leeds-Methode: Graph aus Shared-Matches + ueberlappenden Segmenten,
 *   Gruppen 1-4, manuelle Korrekturen, CSV-Export
 * - Rollen-/Datenschutzschutz und CSP-konforme Oberflaeche
 *
 * Aufruf: php test/dna_import_test.php
 */
declare(strict_types=1);

require __DIR__ . '/test_lib.php';

$dbName = test_temp_db_name('grampsweb_dna_import_test');
$mediaDir = test_temp_dir('grampsweb_dna_import_media');
putenv('GRAMPS_TEST_DB_NAME=' . $dbName);
putenv('GRAMPS_TEST_MEDIA_DIR=' . $mediaDir);

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/dna_lib.php';
require_once __DIR__ . '/../includes/dna_import_lib.php';

start_session();
$pdo = test_create_temp_db($dbName);
test_load_schema($pdo);
dna_ensure_schema($pdo);
dna_ensure_schema($pdo);

echo "== Schema und Benutzer ==\n";
$cols = [];
foreach ($pdo->query('SHOW COLUMNS FROM dna_matches')->fetchAll() as $c) {
    $cols[(string)$c['Field']] = true;
}
test_ok('dna_matches enthaelt Import-/Leeds-Spalten',
    isset($cols['shared_with'], $cols['leeds_group'], $cols['leeds_manual']));
$uids = [];
foreach (['admin', 'editor', 'viewer', 'guest'] as $role) {
    $pdo->prepare("INSERT INTO users (username, password_hash, display_name, role, must_change_password) VALUES (?, ?, ?, ?, 0)")
        ->execute(['di_' . $role, password_hash('TestPass!2345', PASSWORD_DEFAULT), 'Test ' . $role, $role]);
    $uids[$role] = (int)$pdo->lastInsertId();
}
$_SESSION['user_id'] = $uids['editor'];

// Personen (inkl. mehrdeutiger Name und Umlaut)
$people = [
    'DI1' => ['Clara', 'Cousin', '1955-01-01', '2020-01-01'],
    'DI2' => ['Emil', 'Cousin', '1952-01-01', '2015-01-01'],
    'DI3' => ['Anna', 'Müller', '1960-01-01', '2020-01-01'],
    'DI4' => ['Max', 'Doppel', '1950-01-01', '2020-01-01'],
    'DI5' => ['Max', 'Doppel', '1951-01-01', '2020-01-01'],
];
$stP = $pdo->prepare('INSERT INTO people (gramps_id, given_name, surname, birth_date, death_date) VALUES (?, ?, ?, ?, ?)');
$pids = [];
foreach ($people as $gid => [$given, $surname, $birth, $death]) {
    $stP->execute([$gid, $given, $surname, $birth, $death]);
    $pids[$gid] = (int)$pdo->lastInsertId();
}
people_ensure_name_key($pdo, true);
test_ok('5 Testpersonen angelegt (inkl. doppeltem Namen)', count($pids) === 5);

$test1 = (int)dna_test_save($pdo, null, [
    'name' => 'Editor Autosomal', 'provider' => 'ancestry', 'test_type' => 'autosomal',
    'person_id' => 'DI1', 'kit_id' => 'KIT-DI1', 'test_date' => '2024-01-01', 'result_url' => '', 'notes' => '',
], $uids['editor'])['id'];
test_ok('DNA-Test angelegt', $test1 > 0);
// Vorhandener Match (Duplikat Quelle + fruehere Zuordnung)
$existing = dna_match_save($pdo, null, [
    'test_id' => (string)$test1, 'name' => 'Clara Cousin', 'person_id' => 'DI1',
    'shared_cm' => '250', 'longest_cm' => '80', 'segments' => '12',
    'relationship' => '1st cousin', 'match_url' => '', 'notes' => '',
], $uids['editor']);
test_ok('Vorhandener Match fuer Duplikatpruefung angelegt', $existing['errors'] === [] && $existing['id'] > 0);
$existingMatchId = (int)$existing['id'];

echo "== CSV-Parser, Encoding und Trennzeichen ==\n";
test_ok('UTF-8-BOM wird entfernt', dna_csv_decode("\xEF\xBB\xBFName,Wert\n") === "Name,Wert\n");
$cp1252 = "Name,Wert\nM\xfcller,1\n";
test_ok('Windows-1252 wird nach UTF-8 gewandelt', strpos(dna_csv_decode($cp1252), 'Müller') !== false);
test_ok('Komma, Semikolon, Tab und Pipe werden erkannt',
    dna_csv_detect_delimiter("Name,cM\nA,10\n") === ','
    && dna_csv_detect_delimiter("Name;cM\nA;10\n") === ';'
    && dna_csv_detect_delimiter("Name\tcM\nA\t10\n") === "\t"
    && dna_csv_detect_delimiter("Name|cM\nA|10\n") === '|');
$parsed = dna_csv_parse("\xEF\xBB\xBFName;cM;Notiz\r\n\"Müller, Anna\";245,5;\"Zeile 1\nZeile 2\"\r\n;;\r\nEmil;60;\r\n", 'auto');
test_ok('CSV-Parser: Header, Anfuehrungszeichen, Leerzeilen, Komma-Dezimal',
    !empty($parsed['ok']) && $parsed['delimiter'] === ';'
    && $parsed['headers'] === ['Name', 'cM', 'Notiz']
    && count($parsed['rows']) === 2
    && $parsed['rows'][0][0] === 'Müller, Anna'
    && $parsed['rows'][0][1] === '245,5'
    && strpos($parsed['rows'][0][2], "\n") !== false);
$empty = dna_csv_parse("   \r\n", 'auto');
test_ok('Leere CSV-Datei liefert Fehler', empty($empty['ok']) && $empty['error'] !== '');
$one = dna_csv_parse("Name,cM\n", 'auto');
test_ok('CSV mit nur Kopfzeile ist parsebar (0 Zeilen)', !empty($one['ok']) && $one['headers'] === ['Name', 'cM'] && $one['rows'] === []);

echo "== Spaltenzuordnung typischer Anbieter ==\n";
$providerCases = [
    'AncestryDNA' => ['Match Name', 'Shared DNA', 'Shared Segments', 'Longest Segment', 'Relationship', 'Shared matches', 'Notes'],
    'MyHeritage' => ['Name', 'Shared DNA (cM)', 'Shared segments', 'Largest segment (cM)', 'Relationship', 'Notes'],
    'FTDNA' => ['Match Name', 'Shared DNA (cM)', 'Shared Segments', 'Longest Block', 'Relationship Range'],
    '23andMe' => ['Relative', 'Shared DNA (cM)', 'Shared Segments', 'Longest Segment', 'Relationship', 'Notes'],
    'GEDmatch' => ['Match Name', 'Total Shared cM', 'Largest Segment', 'Relationship'],
];
foreach ($providerCases as $prov => $headers) {
    $map = dna_csv_auto_mapping($headers);
    $okMap = $map['name'] === 0 && $map['shared_cm'] === 1;
    if ($prov === 'GEDmatch') {
        $okMap = $okMap && $map['longest_cm'] === 2 && $map['relationship'] === 3 && $map['segments'] === null;
    } else {
        $okMap = $okMap && $map['segments'] === 2 && $map['longest_cm'] === 3 && $map['relationship'] === 4;
    }
    test_ok("$prov: Pflichtfelder automatisch erkannt", $okMap,
        json_encode($map, JSON_UNESCAPED_UNICODE));
}
$map = dna_csv_auto_mapping(['Match Name', 'Shared DNA', 'Shared Segments', 'Longest Segment', 'Relationship', 'Shared matches', 'Notes']);
test_ok('Ancestry: Shared matches und Notes erkannt',
    $map['shared_with'] === 5 && $map['notes'] === 6);
$map = dna_csv_auto_mapping(['Eigene Spalte', 'Noch was']);
test_ok('Fallback: erste Spalte als Name', $map['name'] === 0 && $map['shared_cm'] === null);
$map = dna_csv_auto_mapping(['Shared DNA', 'Note']);
test_ok('Ohne Namensspalte bleibt Name leer', $map['name'] === null);
$mv = dna_import_validate_mapping(['map_name' => '0', 'map_shared_cm' => '1'], 2);
test_ok('Mapping-Validierung akzeptiert gueltige Spalten', !empty($mv['ok']) && $mv['mapping']['name'] === 0 && $mv['mapping']['shared_cm'] === 1);
$mv = dna_import_validate_mapping(['map_name' => '', 'map_shared_cm' => '9'], 2);
test_ok('Mapping ohne Namen bzw. mit ungueltigem Index wird abgelehnt', empty($mv['ok']) && count($mv['errors']) >= 1);

echo "== Wertparser und Shared-Matches-Liste ==\n";
$amountCases = [
    ['245,5', 245.5, false], ['245.5 cM', 245.5, false], ['1.234,5', 1234.5, false],
    ['12 %', null, true], ['abc', null, true], ['-3', null, true], ['', null, false],
];
foreach ($amountCases as $i => [$raw, $exp, $bad]) {
    [$val, $inval] = dna_import_parse_amount($raw);
    test_ok('cM-Parser Fall ' . ($i + 1) . " ($raw)",
        $inval === $bad && ($exp === null ? $val === null : abs((float)$val - (float)$exp) < 0.001));
}
test_ok('Segmentanzahl-Parser', dna_import_parse_count(' 12 ') === [12, false]
    && dna_import_parse_count('') === [null, false]
    && dna_import_parse_count('x') === [null, true]
    && dna_import_parse_count('-1') === [null, true]);
$split = dna_import_split_shared('Emil Cousin; Clara Cousin, 12 | Neue Person' . "\n" . 'Emil Cousin', 'Clara Cousin');
test_ok('Shared-Matches-Liste: Trenner, self und Zahlen ignoriert',
    count($split) === 2 && in_array('Emil Cousin', $split, true) && in_array('Neue Person', $split, true));
test_ok('Namensnormalisierung (Leerzeichen, Unicode, Kleinschreibung)',
    dna_import_normalize_name("  Müller,\xC2\xA0 Anna  ") === 'müller, anna'
    && dna_import_dup_key(' Anna  Müller ', '245.5') === dna_import_dup_key('anna müller', '245,50'));

echo "== Vorschau: Validierung, Duplikate, automatische Zuordnung ==\n";
$csv = "Match Name,Shared DNA,Shared Segments,Longest Segment,Relationship,Shared matches,Notes\n"
    . "Clara Cousin,250 cM,12,80,1st cousin,,\n"
    . "Emil Cousin,61.5,5,31,2nd cousin,Clara Cousin,Notiz Emil\n"
    . "Neue Person,120,8,50,2nd cousin,\"Emil Cousin; Clara Cousin; Unbekannter Match\",Notiz Neu\n"
    . "Neue Person,120,8,50,2nd cousin,,\n"
    . "Ungültig,abc,3,,,\n"
    . "Max Doppel,50,3,20,3rd cousin,,\n"
    . "Anna Müller,90,4,40,3rd cousin,,\n"
    . ",40,2,10,,,\n";
$csvParsed = dna_csv_parse($csv, 'auto');
$headers = $csvParsed['headers'];
$rows = $csvParsed['rows'];
$mapping = dna_csv_auto_mapping($headers);
test_ok('CSV mit 8 Datenzeilen und erkanntem Mapping',
    $csvParsed['ok'] && count($rows) === 8 && $mapping['name'] === 0 && $mapping['shared_with'] === 5 && $mapping['notes'] === 6);
$preview = dna_import_preview($pdo, $test1, $headers, $rows, $mapping);
$sum = $preview['summary'];
test_ok('Vorschau-Summe: 8 Zeilen, 4 neu, 2 Duplikate, 2 Fehler',
    $preview['ok'] && $sum['total'] === 8 && $sum['new'] === 4 && $sum['duplicates'] === 2
    && $sum['duplicate_db'] === 1 && $sum['duplicate_file'] === 1 && $sum['invalid'] === 2,
    json_encode($sum));
test_ok('Vorschau: automatisch zugeordnet und mehrdeutig',
    $sum['assigned'] === 2 && $sum['ambiguous'] === 1, json_encode($sum));
$byLine = [];
foreach ($preview['rows'] as $pr) {
    $byLine[(int)$pr['line']] = $pr;
}
test_ok('Zeile 1: Duplikat in DB (vorhandener Match)',
    $byLine[2]['status'] === 'duplicate_db' && (int)$byLine[2]['duplicate_of'] === $existingMatchId);
test_ok('Zeile 2: Emil Cousin ueber Namen im Baum zugeordnet',
    $byLine[3]['status'] === 'new' && $byLine[3]['assignment'] === 'name'
    && (int)$byLine[3]['person_id'] === $pids['DI2']
    && strpos((string)$byLine[3]['person_label'], 'DI2') !== false);
test_ok('Zeile 3: Shared-Matches Liste gespeichert und vorbereitet',
    $byLine[4]['shared_with'] === 'Emil Cousin; Clara Cousin; Unbekannter Match'
    && count($byLine[4]['shared_names']) === 3);
test_ok('Zeile 4: Duplikat innerhalb der Datei',
    $byLine[5]['status'] === 'duplicate_file' && $byLine[5]['errors'] === []);
test_ok('Zeile 5: ungueltiger cM-Wert wird als Fehler markiert',
    $byLine[6]['status'] === 'invalid' && $byLine[6]['errors'] !== []);
test_ok('Zeile 6: mehrdeutiger Name (Max Doppel) wird nicht zugeordnet',
    $byLine[7]['status'] === 'new' && $byLine[7]['assignment'] === 'ambiguous'
    && $byLine[7]['person_id'] === null && (int)$byLine[7]['assign_count'] === 2);
test_ok('Zeile 7: Anna Müller ueber Umlaut-Namen zugeordnet',
    $byLine[8]['assignment'] === 'name' && (int)$byLine[8]['person_id'] === $pids['DI3']);
test_ok('Zeile 8: fehlender Name ist Fehler', $byLine[9]['status'] === 'invalid');

// Fruehere Zuordnung aus anderem Test wird uebernommen (Name + Person aus dna_matches)
$testOther = (int)dna_test_save($pdo, null, [
    'name' => 'Zweiter Test', 'provider' => 'myheritage', 'test_type' => 'autosomal',
    'person_id' => '', 'kit_id' => 'KIT-DI2', 'test_date' => '', 'result_url' => '', 'notes' => '',
], $uids['admin'])['id'];
$resOther = dna_match_save($pdo, null, [
    'test_id' => (string)$testOther, 'name' => 'Fremder Treffer', 'person_id' => 'DI4',
    'shared_cm' => '50', 'longest_cm' => '30', 'segments' => '4',
    'relationship' => '', 'match_url' => '', 'notes' => '',
], $uids['admin']);
test_ok('Match in anderem Test angelegt', $resOther['errors'] === [] && $resOther['id'] > 0);
$previewPrev = dna_import_preview($pdo, $test1, ['Match Name', 'Shared DNA'], [
    ['Fremder Treffer', '115'],
], dna_import_validate_mapping(['map_name' => '0', 'map_shared_cm' => '1'], 2)['mapping']);
test_ok('Automatische Zuordnung nutzt fruehere Zuordnung aus anderem Test',
    $previewPrev['rows'][0]['assignment'] === 'existing'
    && (int)$previewPrev['rows'][0]['person_id'] === $pids['DI4']);

echo "== Import ausfuehren und Duplikatpruefung ==\n";
$before = test_count($pdo, 'dna_matches', 'test_id = ' . $test1);
$run = dna_import_execute($pdo, $test1, $uids['editor'], $headers, $rows, $mapping, true);
test_ok('Import: 4 neu, 2 Duplikate, 2 ungueltig, 2 zugeordnet',
    !empty($run['ok']) && $run['inserted'] === 4 && $run['skipped'] === 2
    && $run['invalid'] === 2 && $run['assigned'] === 2,
    json_encode($run));
$after = test_count($pdo, 'dna_matches', 'test_id = ' . $test1);
test_ok('Datenbank enthaelt genau 4 neue Matches', $after === $before + 4);
$emilRow = test_row($pdo, 'SELECT * FROM dna_matches WHERE test_id = ? AND name = ?', [$test1, 'Emil Cousin']);
test_ok('Importierter Match uebernimmt Felder und Personenzuordnung',
    $emilRow !== null && (int)$emilRow['person_id'] === $pids['DI2']
    && (float)$emilRow['shared_cm'] === 61.5 && (int)$emilRow['longest_cm'] === 31
    && (int)$emilRow['segments'] === 5 && $emilRow['notes'] === 'Notiz Emil'
    && (int)$emilRow['created_by'] === $uids['editor']);
$newRow = test_row($pdo, 'SELECT * FROM dna_matches WHERE test_id = ? AND name = ?', [$test1, 'Neue Person']);
test_ok('Importierter Match speichert Shared-Matches-Namen',
    $newRow !== null && $newRow['shared_with'] === 'Emil Cousin; Clara Cousin; Unbekannter Match'
    && $newRow['person_id'] === null);
$maxRow = test_row($pdo, 'SELECT * FROM dna_matches WHERE test_id = ? AND name = ?', [$test1, 'Max Doppel']);
test_ok('Mehrdeutiger Name bleibt ohne Personenzuordnung', $maxRow !== null && $maxRow['person_id'] === null);
$sharedEmil = $emilRow ? dna_shared_matches($pdo, (int)$emilRow['id']) : [];
$hasImportReason = false;
foreach ($sharedEmil as $sm) {
    if ((string)$sm['name'] === 'Neue Person' && in_array('import', (array)$sm['reasons'], true)) {
        $hasImportReason = true;
    }
}
test_ok('Gemeinsame Matches enthalten CSV-Shared-Match als Grund', $hasImportReason);
$run2 = dna_import_execute($pdo, $test1, $uids['editor'], $headers, $rows, $mapping, true);
test_ok('Erneuter Import ist idempotent (0 neu, 6 Duplikate, 2 Fehler)',
    $run2['inserted'] === 0 && $run2['skipped'] === 6 && $run2['invalid'] === 2
    && test_count($pdo, 'dna_matches', 'test_id = ' . $test1) === $after,
    json_encode($run2));

echo "== Leeds-Methode: Gruppen, manuelle Korrektur, Export ==\n";
$leedsView = dna_leeds_view($pdo, $test1);
$g1 = $leedsView['groups'][1];
$g2 = $leedsView['groups'][2];
$g1Names = array_column($g1['matches'], 'name');
sort($g1Names);
test_ok('Leeds: Cluster 1 enthaelt Clara, Emil und Neue Person',
    $g1['count'] === 3 && $g1Names === ['Clara Cousin', 'Emil Cousin', 'Neue Person']
    && abs((float)$g1['total_cm'] - 431.5) < 0.01,
    json_encode($g1Names));
test_ok('Leeds: Cluster 2 enthaelt Anna Müller (90 cM), Max bleibt ohne Gruppe',
    $g2['count'] === 1 && ($g2['matches'][0]['name'] ?? '') === 'Anna Müller'
    && $leedsView['unassigned'] === 1 && $leedsView['assigned'] === 4);
$adj = dna_leeds_adjacency($pdo, $test1);
$hasImportEdge = false;
foreach ($adj['edges'] as $e) {
    if (isset($e['sources']['import'])) {
        $hasImportEdge = true;
    }
}
test_ok('Leeds-Graph enthaelt Shared-Matches-Kanten aus dem CSV-Import', $hasImportEdge);
$manual = dna_leeds_set_manual($pdo, (int)$maxRow['id'], '3');
test_ok('Manuelle Leeds-Zuordnung auf Gruppe 3', !empty($manual['ok']) && $manual['group'] === 3);
$lv2 = dna_leeds_view($pdo, $test1);
test_ok('Manuelle Gruppe erscheint in Gruppe 3',
    $lv2['groups'][3]['count'] === 1 && ($lv2['groups'][3]['matches'][0]['name'] ?? '') === 'Max Doppel'
    && (int)$lv2['groups'][3]['matches'][0]['leeds_manual'] === 1 && $lv2['manual'] === 1);
$re = dna_leeds_recompute($pdo, $test1);
$lv3 = dna_leeds_view($pdo, $test1);
test_ok('Neuberechnung erhaelt manuelle Zuordnung',
    !empty($re['ok']) && $lv3['groups'][3]['count'] === 1
    && ($lv3['groups'][3]['matches'][0]['name'] ?? '') === 'Max Doppel');
$badGroup = dna_leeds_set_manual($pdo, (int)$maxRow['id'], '9');
test_ok('Ungueltige manuelle Gruppe wird abgelehnt', empty($badGroup['ok']));
$reset = dna_leeds_set_manual($pdo, (int)$maxRow['id'], '');
test_ok('Manuelle Zuordnung zuruecksetzen', !empty($reset['ok']) && $reset['group'] === null);
dna_leeds_recompute($pdo, $test1);
$lv4 = dna_leeds_view($pdo, $test1);
test_ok('Nach Zuruecksetzen bleibt Max (50 cM) ohne Gruppe',
    $lv4['groups'][3]['count'] === 0 && $lv4['unassigned'] === 1);

// Segmentbasierte Leeds-Kante in zweitem Test
$segCsv = "Match Name,Shared DNA,Shared Segments,Longest Segment\nSegment A,150,3,60\nSegment B,80,2,40\n";
$sp = dna_csv_parse($segCsv, 'auto');
$sm = dna_csv_auto_mapping($sp['headers']);
$sr = dna_import_execute($pdo, $testOther, $uids['editor'], $sp['headers'], $sp['rows'], $sm, true);
test_ok('Import in zweiten Test', $sr['inserted'] === 2);
$segA = test_row($pdo, 'SELECT * FROM dna_matches WHERE test_id = ? AND name = ?', [$testOther, 'Segment A']);
$segB = test_row($pdo, 'SELECT * FROM dna_matches WHERE test_id = ? AND name = ?', [$testOther, 'Segment B']);
test_ok('Segmente fuer Leeds-Test anlegen',
    $segA !== null && $segB !== null
    && dna_segment_add($pdo, (int)$segA['id'], ['chromosome' => '2', 'start_pos' => '1000', 'end_pos' => '5000', 'cm' => '30', 'notes' => ''] )['errors'] === []
    && dna_segment_add($pdo, (int)$segB['id'], ['chromosome' => '2', 'start_pos' => '3000', 'end_pos' => '7000', 'cm' => '20', 'notes' => ''] )['errors'] === []);
$re2 = dna_leeds_recompute($pdo, $testOther);
$lvOther = dna_leeds_view($pdo, $testOther);
$og1 = array_column($lvOther['groups'][1]['matches'], 'name');
sort($og1);
test_ok('Leeds gruppiert ueberlappende Segmente auch unter 90 cM',
    $re2['assigned'] === 2 && $og1 === ['Segment A', 'Segment B']);
$edgesCsv = dna_shared_edges_csv($pdo, $testOther);
test_ok('Shared-Matches-CSV exportiert Segmentkante',
    strpos($edgesCsv, 'test;match;shared_match;sources') !== false
    && strpos($edgesCsv, '"Segment A";"Segment B";segment') !== false, $edgesCsv);
$leedsCsv = dna_leeds_csv($pdo, $test1);
test_ok('Leeds-CSV enthaelt Gruppen und Zeilen',
    strpos($leedsCsv, 'test;leeds_group;source;match;shared_cm') !== false
    && strpos($leedsCsv, ';1;auto;"Clara Cousin";250,0') !== false
    && strpos($leedsCsv, ';2;auto;"Anna Müller";90,0') !== false, $leedsCsv);

echo "== Oberflaeche, Rollen und Sprachschluessel ==\n";
$_SERVER['SCRIPT_NAME'] = '/grampsweb-php/dna_import.php';
test_ok('Lese-Links duerfen CSV-Import nicht oeffnen', !share_script_allowed());
$root = dirname(__DIR__);
$importPhp = (string)file_get_contents($root . '/dna_import.php');
$chrPhp = (string)file_get_contents($root . '/dna_chromosomes.php');
$matchesPhp = (string)file_get_contents($root . '/dna_matches.php');
$dnaPhp = (string)file_get_contents($root . '/dna.php');
test_ok('Importseite prueft Login, Datenschutz und Redakteursrolle',
    str_contains($importPhp, 'require_login()') && str_contains($importPhp, "privacy_deny_page('privacy.dna_denied')")
    && str_contains($importPhp, 'require_editor()'));
test_ok('Importseite ist CSRF-geschuetzt und hat Upload/Mapping/Vorschau',
    str_contains($importPhp, 'csrf_token()') && str_contains($importPhp, 'csrf_check()')
    && str_contains($importPhp, 'enctype="multipart/form-data"') && str_contains($importPhp, 'name="file"')
    && str_contains($importPhp, 'name="map_') && str_contains($importPhp, 'value="preview"')
    && str_contains($importPhp, 'value="import"'));
test_ok('Importseite ist CSP-konform (keine Inline-Skripte/Styles)',
    !str_contains($importPhp, '<script') && !str_contains($importPhp, 'style="') && !str_contains($importPhp, 'onclick='));
test_ok('Chromosomenseite bietet Leeds-Neuberechnung, manuelle Zuordnung und Exporte',
    str_contains($chrPhp, 'leeds_recompute') && str_contains($chrPhp, 'leeds_set_group')
    && str_contains($chrPhp, 'export=leeds') && str_contains($chrPhp, 'export=shared')
    && str_contains($chrPhp, 'dna.leeds_heading'));
test_ok('Matchliste und Testliste verlinken den CSV-Import',
    str_contains($matchesPhp, 'dna_import.php') && str_contains($dnaPhp, 'dna_import.php'));
test_ok('DNA-Tabliste zeigt Import fuer Redakteure',
    str_contains(dna_tabs_html('import'), 'dna_import.php')
    && str_contains((string)file_get_contents($root . '/includes/dna_lib.php'), "if (is_editor())"));
$langKeys = ['dna.tab_import', 'dna.import_title', 'dna.import_status_new', 'dna.import_done',
    'dna.leeds_heading', 'dna.leeds_recompute', 'dna.leeds_saved', 'dna.leeds_export'];
$parity = true;
foreach (['de', 'en', 'it', 'fr', 'es'] as $lg) {
    $dict = require $root . '/lang/' . $lg . '.php';
    foreach ($langKeys as $k) {
        if (!isset($dict[$k]) || (string)$dict[$k] === '') {
            $parity = false;
        }
    }
}
test_ok('Neue Import-/Leeds-Sprachschluessel in allen fuenf Sprachen', $parity);

test_finish();
