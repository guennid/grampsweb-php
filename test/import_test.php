<?php
/**
 * Automatisierter Import-Test (isoliert, PHP 7.4+):
 * - Gramps-XML/-GPKG-Import (ingalls.gramps, periodical.gramps)
 * - Ersetzen/Wipe-Verhalten und Grundverknuepfungen
 * - GEDCOM-5.5.1-Import
 *
 * Aufruf: php test/import_test.php
 */
declare(strict_types=1);

require __DIR__ . '/test_lib.php';

$dbName = test_temp_db_name('grampsweb_import_test');
$mediaDir = test_temp_dir('grampsweb_import_media');
putenv('GRAMPS_TEST_DB_NAME=' . $dbName);
putenv('GRAMPS_TEST_MEDIA_DIR=' . $mediaDir);

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/gramps_import.php';
require_once __DIR__ . '/../includes/gedcom_import.php';

echo "== Vorbereitung ==\n";
$pdo = test_create_temp_db($dbName);
test_load_schema($pdo);
$tableCount = (int)$pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
test_ok('Schema geladen (55 Tabellen)', $tableCount === 55, 'tables=' . $tableCount);

/* ---------------------------------------------------------------- Gramps-Import */
echo "== Gramps-Import (ingalls.gramps) ==\n";
$log = [];
$imp = new GrampsImporter($pdo, false, $log, $mediaDir);
$stats = $imp->run(test_fixture('ingalls.gramps'), false);
test_ok('Import ohne Fehler', empty($stats['errors']), json_encode($stats['errors'] ?? []));
test_ok('Personen importiert', (int)($stats['person'] ?? 0) === 8, (string)($stats['person'] ?? '?'));
test_ok('Familien importiert', (int)($stats['family'] ?? 0) === 1);
test_ok('Ereignisse importiert', (int)($stats['event'] ?? 0) === 17);
test_ok('Orte importiert', (int)($stats['place'] ?? 0) > 0);
test_ok('DB-Zaehler entsprechen Statistik', test_count($pdo, 'people') === (int)$stats['person']
    && test_count($pdo, 'families') === (int)$stats['family']
    && test_count($pdo, 'events') === (int)$stats['event']);

$charles = test_row($pdo, "SELECT p.*, (SELECT COUNT(*) FROM person_names pn WHERE pn.person_id = p.id) AS name_count
    FROM people p WHERE gramps_id = 'I0001'");
test_ok('Person I0001 (Charles Phillip Ingalls) vorhanden', $charles !== null
    && $charles['given_name'] === 'Charles Phillip' && $charles['surname'] === 'Ingalls'
    && $charles['sex'] === 'M');
test_ok('Gramps-Import setzt name_key', $charles !== null
    && ($charles['name_key'] ?? '') === 'charles phillip ingalls'
    && test_count($pdo, 'people', "name_key <> ''") === test_count($pdo, 'people'));
test_ok('Primaername in person_names gespiegelt', $charles !== null && (int)$charles['name_count'] >= 1);
test_ok('Geburtsdatum aus Ereignis abgeleitet', $charles !== null && (string)$charles['birth_date'] === '1836-01-10');
test_ok('Familien-/Ereignisverknuepfungen vorhanden', test_count($pdo, 'family_children') >= 1
    && test_count($pdo, 'event_participants') >= 1);

// Erneuter Import mit Ersetzen: Bestand darf nicht doppelt werden
$log = [];
$imp2 = new GrampsImporter($pdo, true, $log, $mediaDir);
$stats2 = $imp2->run(test_fixture('ingalls.gramps'), false);
test_ok('Ersetzen-Import ohne Fehler', empty($stats2['errors']), json_encode($stats2['errors'] ?? []));
test_ok('Ersetzen erzeugt keine Dubletten', test_count($pdo, 'people') === 8 && test_count($pdo, 'families') === 1);

// Zweiter Gramps-Import mit Wipe (Sources/Repositories)
echo "== Gramps-Import mit Wipe (periodical.gramps) ==\n";
$log = [];
$imp3 = new GrampsImporter($pdo, true, $log, $mediaDir);
$stats3 = $imp3->run(test_fixture('periodical.gramps'), true);
test_ok('Wipe-Import ohne Fehler', empty($stats3['errors']), json_encode($stats3['errors'] ?? []));
test_ok('Wipe entfernt alte Personen', test_count($pdo, 'people', "gramps_id = 'I0001'") === 0);
test_ok('Quellen und Archive importiert', test_count($pdo, 'sources') >= 1 && test_count($pdo, 'repositories') >= 1);
test_ok('Personenbestand entspricht Statistik', test_count($pdo, 'people') === (int)($stats3['person'] ?? -1));

/* ---------------------------------------------------------------- GEDCOM-Import */
echo "== GEDCOM-Import (5.5.1) ==\n";
$gedFile = $mediaDir . DIRECTORY_SEPARATOR . 'test.ged';
$ged = "0 HEAD\n1 SOUR GrampsWebTest\n1 GEDC\n2 VERS 5.5.1\n2 FORM LINEAGE-LINKED\n1 CHAR UTF-8\n"
     . "0 @I1@ INDI\n1 NAME Johann /Test/\n1 SEX M\n1 BIRT\n2 DATE 1 JAN 1900\n2 PLAC Teststadt\n"
     . "0 @I2@ INDI\n1 NAME Anna /Probe/\n1 SEX F\n1 BIRT\n2 DATE 2 FEB 1902\n"
     . "0 @F1@ FAM\n1 HUSB @I1@\n1 WIFE @I2@\n1 CHIL @I3@\n1 MARR\n2 DATE 1920\n"
     . "0 @I3@ INDI\n1 NAME Kind /Test/\n1 SEX F\n1 BIRT\n2 DATE 1925\n"
     . "0 TRLR\n";
file_put_contents($gedFile, $ged);
$log = [];
$gstats = gedcom_import($pdo, $gedFile, true, true, $log);
test_ok('GEDCOM-Import ohne Fehler', empty($gstats['errors']), json_encode($gstats['errors'] ?? []));
test_ok('GEDCOM: 3 Personen, 1 Familie', (int)($gstats['person'] ?? 0) === 3 && (int)($gstats['family'] ?? 0) === 1);
test_ok('GEDCOM: Personen in DB', test_count($pdo, 'people') === 3 && test_count($pdo, 'families') === 1);
$johann = test_row($pdo, "SELECT * FROM people WHERE given_name = 'Johann' AND surname = 'Test'");
test_ok('GEDCOM: Name, Geschlecht und Geburtsdatum uebernommen', $johann !== null
    && $johann['sex'] === 'M' && $johann['birth_date'] === '1900-01-01'
    && $johann['name_key'] === 'johann test');
test_ok('GEDCOM: Familienbande verknuepft', test_count($pdo, 'family_children') === 1
    && test_row($pdo, 'SELECT * FROM families WHERE gramps_id = ?', ['F0001']) !== null);

// Fehlende Datei muss eine Exception werfen
$threw = false;
try {
    $log = [];
    gramps_import($pdo, $mediaDir . '/gibtsnicht.gramps', false, false, $log);
} catch (Throwable $e) {
    $threw = true;
}
test_ok('Fehlende Importdatei wirft Exception', $threw);

test_finish();
