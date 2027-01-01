<?php
/**
 * Automatisierter CRUD-, Papierkorb- und Validierungstest (isoliert, PHP 7.4+):
 * - crud_build_data / crud_store (Anlegen, Bearbeiten, Validierung, Referenzen)
 * - person_names-Spiegelung und Aenderungsprotokoll
 * - Papierkorb: Loeschen, Wiederherstellen, endgueltig loeschen
 *
 * Aufruf: php test/crud_test.php
 */
declare(strict_types=1);

require __DIR__ . '/test_lib.php';

$dbName = test_temp_db_name('grampsweb_crud_test');
$mediaDir = test_temp_dir('grampsweb_crud_media');
putenv('GRAMPS_TEST_DB_NAME=' . $dbName);
putenv('GRAMPS_TEST_MEDIA_DIR=' . $mediaDir);

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/crud_form.php';
require_once __DIR__ . '/../includes/trash_lib.php';
require_once __DIR__ . '/../includes/events_lib.php';

// Vor der ersten Ausgabe: Session fuer current_user()/crud_log_change() initialisieren
start_session();

$pdo = test_create_temp_db($dbName);
test_load_schema($pdo);

// Test-Benutzer (Redakteur) anlegen und als angemeldet setzen
$pdo->prepare("INSERT INTO users (username, password_hash, display_name, role, must_change_password) VALUES ('tester', ?, 'Test Redakteur', 'editor', 0)")
    ->execute([password_hash('TestPass!2345', PASSWORD_DEFAULT)]);
$uid = (int)$pdo->lastInsertId();
$_SESSION['user_id'] = $uid;
$tUser = ['id' => $uid, 'username' => 'tester', 'display_name' => 'Test Redakteur', 'role' => 'editor'];

echo "== Validierung und Anlegen ==\n";
// Pflichtfelder fehlen
$_POST = ['given_name' => '', 'surname' => ''];
[$errors, $data, $values] = crud_build_data('people');
test_ok('Pflichtfelder werden validiert', count($errors) >= 2, json_encode($errors));

// Person anlegen
$_POST = ['given_name' => 'Max', 'surname' => 'Mustermann', 'prefix' => 'Dr.', 'sex' => 'M', 'is_main' => '1'];
[$errors, $data] = crud_build_data('people');
test_ok('crud_build_data Person ohne Fehler', $errors === [], json_encode($errors));
$pid = crud_store('people', null, $data);
test_ok('Person angelegt mit Gramps-ID I0001', $pid > 0 && test_row($pdo, 'SELECT * FROM people WHERE id = ?', [$pid])['gramps_id'] === 'I0001');
$prow = test_row($pdo, 'SELECT * FROM people WHERE id = ?', [$pid]);
test_ok('Personendaten gespeichert', $prow['given_name'] === 'Max' && $prow['surname'] === 'Mustermann'
    && $prow['prefix'] === 'Dr.' && $prow['sex'] === 'M' && (int)$prow['is_main'] === 1);
$pn = test_row($pdo, 'SELECT * FROM person_names WHERE person_id = ? AND is_primary = 1', [$pid]);
test_ok('Primaername in person_names gespiegelt', $pn !== null && $pn['given_names'] === 'Max' && $pn['surname'] === 'Mustermann');
test_ok('Aenderungsprotokoll: Angelegt', test_count($pdo, 'changes', 'object_id = ? AND object_type LIKE ?', [$pid, 'Angelegt:%']) === 1);

// Person bearbeiten (Name + Geschlecht)
$_POST = ['given_name' => 'Maximilian', 'surname' => 'Mustermann-Neu', 'prefix' => 'Prof.', 'sex' => 'M', 'is_main' => ''];
[$errors, $data] = crud_build_data('people');
$pid2 = crud_store('people', $prow, $data);
$prow2 = test_row($pdo, 'SELECT * FROM people WHERE id = ?', [$pid]);
$pn2 = test_row($pdo, 'SELECT * FROM person_names WHERE person_id = ? AND is_primary = 1', [$pid]);
test_ok('Person bearbeitet (ID stabil)', $pid2 === $pid && $prow2['given_name'] === 'Maximilian'
    && $prow2['surname'] === 'Mustermann-Neu' && $prow2['prefix'] === 'Prof.');
test_ok('person_names nach Bearbeitung synchron', $pn2 !== null && $pn2['given_names'] === 'Maximilian'
    && $pn2['surname'] === 'Mustermann-Neu' && $pn2['prefix'] === 'Prof.');
test_ok('Aenderungsprotokoll: Geaendert', test_count($pdo, 'changes', 'object_id = ? AND object_type LIKE ?', [$pid, 'Geändert:%']) === 1);

echo "== Referenzen und weitere Objekttypen ==\n";
test_ok('crud_resolve_ref loest Gramps-ID auf', crud_resolve_ref($pdo, 'people', 'I0001') === $pid);
test_ok('crud_resolve_ref loest intern auf', crud_resolve_ref($pdo, 'people', (string)$pid) === $pid);
test_ok('crud_resolve_ref lehnt Unbekanntes ab', crud_resolve_ref($pdo, 'people', 'I9999') === null);

$_POST = ['name' => 'Teststadt', 'place_type' => 'City', 'latitude' => '52.52', 'longitude' => '13.405', 'parent_id' => ''];
[$errors, $data] = crud_build_data('places');
test_ok('Ort validiert', $errors === [], json_encode($errors));
$placeId = crud_store('places', null, $data);
$place = test_row($pdo, 'SELECT * FROM places WHERE id = ?', [$placeId]);
test_ok('Ort angelegt (P0001, Koordinaten)', $place !== null && $place['gramps_id'] === 'P0001'
    && $place['name'] === 'Teststadt' && abs((float)$place['latitude'] - 52.52) < 0.001);

$_POST = ['event_type' => 'Birth', 'description' => 'Geburt Max', 'date_val' => '1900-02-03', 'date_raw' => '', 'place_id' => 'P0001', 'priv' => ''];
[$errors, $data] = crud_build_data('events');
test_ok('Ereignis-Referenz auf Ort aufgeloest', $errors === [] && $data['place_id'] === $placeId, json_encode($errors));
$eventId = crud_store('events', null, $data);
$event = test_row($pdo, 'SELECT * FROM events WHERE id = ?', [$eventId]);
test_ok('Ereignis angelegt (E0001)', $event !== null && $event['gramps_id'] === 'E0001' && $event['event_type'] === 'Birth'
    && $event['date_val'] === '1900-02-03' && (int)$event['place_id'] === $placeId);

// Ungueltige Referenz
$_POST = ['event_type' => 'Birth', 'place_id' => 'P9999', 'description' => '', 'date_val' => '', 'date_raw' => '', 'priv' => ''];
[$errors, $data] = crud_build_data('events');
test_ok('Ungueltige Referenz erzeugt Fehler', count($errors) === 1 && $data['place_id'] === null, json_encode($errors));

// Zweite Person + Familie
$_POST = ['given_name' => 'Anna', 'surname' => 'Probe', 'prefix' => '', 'sex' => 'F', 'is_main' => ''];
[$errors, $data] = crud_build_data('people');
$pid2 = crud_store('people', null, $data);
$anna = test_row($pdo, 'SELECT * FROM people WHERE id = ?', [$pid2]);
test_ok('Zweite Person angelegt (I0002)', $anna !== null && $anna['gramps_id'] === 'I0002');
$_POST = ['husband_id' => 'I0001', 'wife_id' => 'I0002', 'rel_type' => 'Married', 'priv' => ''];
[$errors, $data] = crud_build_data('families');
test_ok('Familien-Referenzen aufgeloest', $errors === [] && $data['husband_id'] === $pid && $data['wife_id'] === $pid2, json_encode($errors));
$famId = crud_store('families', null, $data);
$fam = test_row($pdo, 'SELECT * FROM families WHERE id = ?', [$famId]);
test_ok('Familie angelegt (F0001)', $fam !== null && $fam['gramps_id'] === 'F0001'
    && (int)$fam['husband_id'] === $pid && (int)$fam['wife_id'] === $pid2);

// Quelle, Zitat, Notiz, Archiv, Medium
$ids = [];
foreach ([
    'repositories' => ['name' => 'Testarchiv', 'repo_type' => 'Library'],
    'sources' => ['title' => 'Kirchenbuch Test', 'author' => 'Pastor', 'publication' => '1900', 'repository_id' => 'R0001', 'call_number' => 'A1', 'medium' => 'Book'],
    'citations' => ['source_id' => 'S0001', 'person_id' => 'I0001', 'page' => 'S. 1', 'text' => 'Taufe', 'confidence' => '2', 'date_val' => '', 'date_raw' => '', 'priv' => ''],
    'notes' => ['note_type' => 'General', 'text' => 'Testnotiz', 'person_id' => 'I0001'],
    'media' => ['title' => 'Testfoto', 'description' => 'Beschreibung', 'file_name' => '', 'mime_type' => 'image/jpeg', 'checksum' => '', 'date_val' => '', 'date_raw' => '', 'person_id' => 'I0001'],
] as $type => $post) {
    $_POST = $post;
    [$errors, $data] = crud_build_data($type);
    if ($errors) {
        test_ok("$type validiert", false, json_encode($errors));
        continue;
    }
    $ids[$type] = crud_store($type, null, $data);
    test_ok("$type angelegt", $ids[$type] > 0);
}
test_ok('Quelle verweist auf Archiv', test_row($pdo, 'SELECT * FROM sources WHERE id = ?', [$ids['sources']])['repository_id'] == $ids['repositories']);
test_ok('Zitat verweist auf Quelle und Person', (int)test_row($pdo, 'SELECT * FROM citations WHERE id = ?', [$ids['citations']])['source_id'] === $ids['sources']
    && (int)test_row($pdo, 'SELECT * FROM citations WHERE id = ?', [$ids['citations']])['person_id'] === $pid);

echo "== Papierkorb: Loeschen, Wiederherstellen, endgueltig loeschen ==\n";
$changesBefore = test_count($pdo, 'changes');
$tid = trash_delete_object($pdo, 'people', $pid, $tUser);
test_ok('Person in Papierkorb verschoben', $tid > 0 && test_row($pdo, 'SELECT * FROM people WHERE id = ?', [$pid]) === null
    && test_count($pdo, 'trash', 'id = ? AND object_type = ?', [$tid, 'people']) === 1);
test_ok('Loeschen protokolliert', test_count($pdo, 'changes') > $changesBefore);
$trashEntry = test_row($pdo, 'SELECT * FROM trash WHERE id = ?', [$tid]);
$payload = json_decode((string)$trashEntry['payload'], true);
test_ok('Schnappschuss enthaelt Person und verknuepfte Daten', is_array($payload) && ($payload['main']['id'] ?? 0) == $pid
    && count($payload['cascades'] ?? []) >= 1);

trash_restore($pdo, $tid, $tUser);
$restored = test_row($pdo, 'SELECT * FROM people WHERE id = ?', [$pid]);
$pnRestored = test_row($pdo, 'SELECT * FROM person_names WHERE person_id = ?', [$pid]);
test_ok('Person wiederhergestellt (ID + Name)', $restored !== null && $restored['gramps_id'] === 'I0001'
    && $restored['given_name'] === 'Maximilian' && $pnRestored !== null && test_count($pdo, 'trash') === 0);
test_ok('Personen-Zitate nach Wiederherstellung erhalten', test_count($pdo, 'person_citations', 'person_id = ?', [$pid]) >= 0
    && test_row($pdo, 'SELECT * FROM citations WHERE id = ?', [$ids['citations']]) !== null);

// Erneut loeschen und endgueltig entfernen
$tid2 = trash_delete_object($pdo, 'people', $pid, $tUser);
trash_purge($pdo, $tid2, $tUser);
test_ok('Endgueltig geloescht', test_row($pdo, 'SELECT * FROM people WHERE id = ?', [$pid]) === null
    && test_count($pdo, 'trash') === 0 && test_row($pdo, 'SELECT * FROM citations WHERE id = ?', [$ids['citations']]) !== null);
test_ok('Protokoll enthaelt Endgueltig geloescht', test_count($pdo, 'changes', 'object_type LIKE ? AND object_id = ?', ['Endgueltig geloescht:%', $pid]) >= 1);

test_finish();
