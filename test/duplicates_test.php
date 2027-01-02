<?php
/**
 * Automatisierter Test fuer die optimierte Dubletten-Erkennung (PHP 7.4+):
 * - name_key-Spalte inkl. Migration/Backfill und Index
 * - Pflege des name_key bei CRUD und Merge/Undo
 * - paginierte Dublettenseiten (nur sichtbare Gruppen), Gesamtzahl
 * - unveraenderte Schweregrade/Gruende fuer Personen, Familien, Orte
 *
 * Aufruf: php test/duplicates_test.php
 */
declare(strict_types=1);

require __DIR__ . '/test_lib.php';

$dbName = test_temp_db_name('grampsweb_dup_test');
$mediaDir = test_temp_dir('grampsweb_dup_media');
putenv('GRAMPS_TEST_DB_NAME=' . $dbName);
putenv('GRAMPS_TEST_MEDIA_DIR=' . $mediaDir);

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/crud_form.php';
require_once __DIR__ . '/../includes/merge_lib.php';

start_session();
$pdo = test_create_temp_db($dbName);
test_load_schema($pdo);

echo "== Schema und Migration ==\n";
$col = test_row($pdo, "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'people' AND COLUMN_NAME = 'name_key'");
$idx = test_row($pdo, "SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'people' AND INDEX_NAME = 'idx_people_name_key'");
test_ok('name_key-Spalte und Index im Schema', $col !== null && $idx !== null);

// Altzustand simulieren: Spalte/Index entfernen, Daten ohne name_key anlegen
$pdo->exec('ALTER TABLE people DROP INDEX idx_people_name_key, DROP COLUMN name_key');
$pdo->exec("INSERT INTO people (gramps_id, given_name, surname, sex) VALUES
    ('M1', 'Anna', 'Müller', 'F'),
    ('M2', 'Anna', 'Müller', 'F'),
    ('M3', 'Bernd', 'Schmidt', 'M'),
    ('M4', '', '', 'U')");
people_ensure_name_key($pdo, true);
$rows = [];
foreach ($pdo->query('SELECT gramps_id, name_key FROM people') as $r) {
    $rows[$r['gramps_id']] = $r['name_key'];
}
test_ok('Migration legt Spalte/Index an und befuellt Bestand',
    $rows['M1'] === 'anna müller' && $rows['M2'] === 'anna müller'
    && $rows['M3'] === 'bernd schmidt' && $rows['M4'] === '');
$col = test_row($pdo, "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'people' AND COLUMN_NAME = 'name_key'");
$idx = test_row($pdo, "SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'people' AND INDEX_NAME = 'idx_people_name_key'");
test_ok('Migration erzeugt Spalte und Index', $col !== null && $idx !== null);
people_ensure_name_key($pdo, true);
test_ok('Migration ist idempotent', test_count($pdo, 'people') === 4);
test_ok('people_name_key normalisiert Gross/Klein und Rand-Leerzeichen',
    people_name_key('JÜRGEN', 'Müller') === 'jürgen müller'
    && people_name_key('  Anna', 'Müller  ') === 'anna müller');
test_ok('people_name_key leer bei leerem Namen', people_name_key('', '') === '');

echo "== Pflege bei CRUD ==\n";
$pdo->prepare("INSERT INTO users (username, password_hash, display_name, role, must_change_password) VALUES ('dup_tester', ?, 'Tester', 'admin', 0)")
    ->execute([password_hash('TestPass!2345', PASSWORD_DEFAULT)]);
$_SESSION['user_id'] = (int)$pdo->lastInsertId();
$uid = crud_store('people', null, ['given_name' => 'Jürgen', 'surname' => 'Müller', 'prefix' => '', 'sex' => 'M']);
$row = test_row($pdo, 'SELECT * FROM people WHERE id = ?', [$uid]);
test_ok('CRUD-Anlage setzt name_key', $row !== null && $row['name_key'] === 'jürgen müller');
crud_store('people', $row, ['given_name' => 'Jürgen', 'surname' => 'Schmidt']);
$row = test_row($pdo, 'SELECT * FROM people WHERE id = ?', [$uid]);
test_ok('CRUD-Aenderung aktualisiert name_key', $row !== null && $row['name_key'] === 'jürgen schmidt');
crud_store('people', $row, ['surname' => 'Meyer']);
$row = test_row($pdo, 'SELECT * FROM people WHERE id = ?', [$uid]);
test_ok('CRUD-Aenderung nur Nachname nutzt alten Vornamen', $row !== null && $row['name_key'] === 'jürgen meyer');

echo "== Personen-Dubletten (Seiten, Schweregrade) ==\n";
$pdo->exec('DELETE FROM people');
$mk = static function (PDO $pdo, string $gid, string $given, string $sur, string $sex, ?string $bd, ?string $bp, ?string $dd, ?string $dp) : int {
    $st = $pdo->prepare(
        'INSERT INTO people (gramps_id, given_name, surname, name_key, sex, birth_date, birth_place, death_date, death_place)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $st->execute([$gid, $given, $sur, people_name_key($given, $sur), $sex, $bd, $bp, $dd, $dp]);
    return (int)$pdo->lastInsertId();
};
$idA1 = $mk($pdo, 'D-A1', 'Max', 'Mustermann', 'M', '1900-01-01', 'Berlin', '1970-01-01', 'Berlin');
$idA2 = $mk($pdo, 'D-A2', 'Max', 'Mustermann', 'M', '1900-01-01', 'Berlin', '1970-01-01', 'Berlin');
$idB1 = $mk($pdo, 'D-B1', 'Erika', 'Muster', 'F', '1920-02-02', 'Hamburg', '1990-01-01', 'Hamburg');
$idB2 = $mk($pdo, 'D-B2', 'Erika', 'Muster', 'F', '1920-02-02', 'Bremen', null, null);
$idC1 = $mk($pdo, 'D-C1', 'Clara', 'Beispiel', 'F', '1930-03-03', 'Köln', null, null);
$idC2 = $mk($pdo, 'D-C2', 'Clara', 'Beispiel', 'F', '1931-04-04', 'Bonn', null, null);
$idU1 = $mk($pdo, 'D-U1', 'ANNA', 'MÜLLER', 'F', '1950-01-01', '', null, null);
$idU2 = $mk($pdo, 'D-U2', 'anna', 'müller', 'F', '1950-01-01', '', null, null);
$mk($pdo, 'D-X1', 'Einzigartig', 'Person', 'M', null, null, null, null);

$res = merge_duplicates_page($pdo, 'people', 0, 0);
test_ok('Gesamtzahl der Personengruppen', $res['total'] === 4 && count($res['groups']) === 4, 'total=' . $res['total']);
$byLabel = [];
foreach ($res['groups'] as $g) {
    $byLabel[(string)$g['items'][0]['label']] = $g;
}
$gA = $byLabel['Max Mustermann'] ?? null;
$gB = $byLabel['Erika Muster'] ?? null;
$gC = $byLabel['Clara Beispiel'] ?? null;
$gU = $byLabel['ANNA MÜLLER'] ?? null;
test_ok('Identische Personengruppe: Grad identical, 2 Objekte',
    $gA !== null && $gA['severity'] === 'identical' && count($gA['items']) === 2
    && array_column($gA['items'], 'gramps_id') === ['D-A1', 'D-A2']);
test_ok('Wahrscheinliche Gruppe: Grad likely (gleiches Geburtsdatum)',
    $gB !== null && $gB['severity'] === 'likely' && count($gB['items']) === 2);
test_ok('Moegliche Gruppe: Grad possible', $gC !== null && $gC['severity'] === 'possible' && count($gC['items']) === 2);
test_ok('Namensschluessel gruppiert Gross-/Kleinschreibung zusammen',
    $gU !== null && count($gU['items']) === 2 && $gU['severity'] === 'identical');
test_ok('Gruende vorhanden', $gA !== null && count($gA['reasons']) >= 4);

// Kontext fuer Dubletten-Eintraege: Eltern, Kinder und Ereignisse
$ctxDad = $mk($pdo, 'CTX-DAD', 'Vater', 'Mustermann', 'M', '1870-01-01', null, null, null);
$ctxMom = $mk($pdo, 'CTX-MOM', 'Mutter', 'Mustermann', 'F', '1872-01-01', null, null, null);
$ctxChild = $mk($pdo, 'CTX-KID', 'Kind', 'Mustermann', 'U', '1920-01-01', null, null, null);
$pdo->exec("INSERT INTO families (gramps_id, husband_id, wife_id) VALUES ('CTX-F1', $ctxDad, $ctxMom)");
$ctxFam1 = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO family_children (family_id, child_id) VALUES ($ctxFam1, $idA1), ($ctxFam1, $idA2)");
$pdo->exec("INSERT INTO families (gramps_id, husband_id, wife_id) VALUES ('CTX-F2', $idA1, NULL)");
$ctxFam2 = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO family_children (family_id, child_id) VALUES ($ctxFam2, $ctxChild)");
$pdo->exec("INSERT INTO events (gramps_id, event_type, description, date_val) VALUES ('CTX-E1', 'Birth', 'Geburt Max', '1900-01-01')");
$ctxEv1 = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO event_participants (event_id, person_id, role) VALUES ($ctxEv1, $idA1, 'Primary')");
$pdo->exec("INSERT INTO events (gramps_id, event_type, description, date_val) VALUES ('CTX-E2', 'Marriage', 'Heirat Max', '1925-05-05')");
$ctxEv2 = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO event_families (event_id, family_id) VALUES ($ctxEv2, $ctxFam2)");
$ctxData = merge_people_context($pdo, [$idA1, $idA2]);
$ctxA = $ctxData[$idA1] ?? null;
$ctxA2 = $ctxData[$idA2] ?? null;
$ctxEventGids = $ctxA ? array_column($ctxA['events'], 'gramps_id') : [];
sort($ctxEventGids);
test_ok('Dubletten-Kontext liefert Eltern, Kinder und Ereignisse je Person',
    $ctxA !== null && $ctxA2 !== null
    && count($ctxA['parents']) === 2 && count($ctxA['children']) === 1
    && count($ctxA2['parents']) === 2 && count($ctxA2['children']) === 0
    && $ctxEventGids === ['CTX-E1', 'CTX-E2']
    && ($ctxA['children'][0]['name'] ?? '') === 'Kind Mustermann'
    && ($ctxA['parents'][0]['url'] ?? '') === 'person.php?id=' . (int)$ctxA['parents'][0]['id'],
    json_encode($ctxA));

// Viele weitere Gruppen fuer Seitentests anlegen
for ($i = 1; $i <= 18; $i++) {
    $gn = sprintf('Testperson%02d', $i);
    $mk($pdo, sprintf('P-%02d-1', $i), $gn, 'Seite', 'U', null, null, null, null);
    $mk($pdo, sprintf('P-%02d-2', $i), $gn, 'Seite', 'U', null, null, null, null);
}
$p1 = merge_duplicates_page($pdo, 'people', 5, 0);
$p2 = merge_duplicates_page($pdo, 'people', 5, 5);
$pLast = merge_duplicates_page($pdo, 'people', 5, 20);
test_ok('Seitengroesse wird eingehalten', $p1['total'] === 22 && count($p1['groups']) === 5
    && $p2['total'] === 22 && count($p2['groups']) === 5, 'total=' . $p1['total']);
test_ok('Seiten ueberschneiden sich nicht', count($pLast['groups']) === 2
    && implode(',', array_column($p1['groups'], 'severity')) !== ''
    && array_column($p1['groups'], 'items') !== array_column($p2['groups'], 'items'));
$allGroups = merge_find_duplicates($pdo, 'people');
test_ok('Legacy-Funktion liefert weiterhin alle Gruppen', count($allGroups) === 22);
$idsP1 = [];
foreach ($p1['groups'] as $g) {
    foreach ($g['items'] as $it) {
        $idsP1[] = $it['id'];
    }
}
$idsP2 = [];
foreach ($p2['groups'] as $g) {
    foreach ($g['items'] as $it) {
        $idsP2[] = $it['id'];
    }
}
test_ok('Seiten enthalten disjunkte Objekte', array_intersect($idsP1, $idsP2) === []);
$pEmpty = merge_duplicates_page($pdo, 'people', 5, 500);
test_ok('Seite ausserhalb des Bereichs liefert leere Gruppen aber Gesamtzahl', $pEmpty['groups'] === [] && $pEmpty['total'] === 22);

echo "== Kategorie-Filter ==\n";
test_ok('Kategorien definiert und Normalisierung', merge_duplicate_categories() === ['identical', 'likely', 'possible']
    && merge_normalize_duplicate_category('likely') === 'likely'
    && merge_normalize_duplicate_category('unbekannt') === '');
$catIdentical = merge_duplicates_page($pdo, 'people', 0, 0, 'identical');
$catLikely = merge_duplicates_page($pdo, 'people', 0, 0, 'likely');
$catPossible = merge_duplicates_page($pdo, 'people', 0, 0, 'possible');
test_ok('Personen-Filter identisch: 20 Gruppen, nur identische',
    $catIdentical['total'] === 20 && count($catIdentical['groups']) === 20
    && count(array_filter($catIdentical['groups'], static function ($g) { return $g['severity'] === 'identical'; })) === 20,
    'total=' . $catIdentical['total']);
test_ok('Personen-Filter wahrscheinlich: 1 Gruppe Erika Muster',
    $catLikely['total'] === 1 && count($catLikely['groups']) === 1
    && $catLikely['groups'][0]['severity'] === 'likely'
    && $catLikely['groups'][0]['items'][0]['label'] === 'Erika Muster');
test_ok('Personen-Filter moeglich: 1 Gruppe Clara Beispiel',
    $catPossible['total'] === 1 && count($catPossible['groups']) === 1
    && $catPossible['groups'][0]['severity'] === 'possible'
    && $catPossible['groups'][0]['items'][0]['label'] === 'Clara Beispiel');
$catPage = merge_duplicates_page($pdo, 'people', 5, 5, 'identical');
test_ok('Kategorie-Filter mit Pagination: korrekte Gesamtzahl und Seitengroesse',
    $catPage['total'] === 20 && count($catPage['groups']) === 5
    && count(array_filter($catPage['groups'], static function ($g) { return $g['severity'] === 'identical'; })) === 5);
$catUnknown = merge_duplicates_page($pdo, 'people', 0, 0, 'quatsch');
test_ok('Unbekannte Kategorie wirkt wie Alle', $catUnknown['total'] === 22 && count($catUnknown['groups']) === 22);
$catLegacy = merge_find_duplicates($pdo, 'people', 'possible');
test_ok('Legacy-Funktion akzeptiert Kategorie-Filter', count($catLegacy) === 1
    && $catLegacy[0]['severity'] === 'possible');

echo "== Merge und Undo pflegen name_key ==\n";
$plan = merge_build_plan($pdo, 'people', $idA1, $idA2, ['given_name' => 'target', 'surname' => 'target']);
test_ok('Merge-Plan enthaelt keine unnoetige name_key-Aenderung', !isset($plan['target_changes']['name_key']));
$idA2b = $mk($pdo, 'D-A3', 'Maxim', 'Mustermann', 'M', '1900-01-01', 'Berlin', '1970-01-01', 'Berlin');
$plan = merge_build_plan($pdo, 'people', $idA1, $idA2b, ['given_name' => 'source', 'surname' => 'target']);
test_ok('Merge-Plan aktualisiert name_key bei Namenswechsel',
    ($plan['target_changes']['name_key'] ?? '') === 'maxim mustermann');
$mergeId = merge_execute($pdo, 'people', $idA1, $idA2b, ['given_name' => 'source', 'surname' => 'target'],
    ['id' => 1, 'username' => 'tester', 'display_name' => 'Tester', 'role' => 'admin']);
$row = test_row($pdo, 'SELECT * FROM people WHERE id = ?', [$idA1]);
test_ok('Merge setzt name_key am Ziel', $row !== null && $row['name_key'] === 'maxim mustermann'
    && $row['given_name'] === 'Maxim' && test_row($pdo, 'SELECT id FROM people WHERE id = ?', [$idA2b]) === null);
merge_undo($pdo, $mergeId, ['id' => 1, 'username' => 'tester', 'display_name' => 'Tester', 'role' => 'admin']);
$row = test_row($pdo, 'SELECT * FROM people WHERE id = ?', [$idA1]);
$src = test_row($pdo, 'SELECT * FROM people WHERE id = ?', [$idA2b]);
test_ok('Undo stellt Ziel-name_key und Quelle wieder her',
    $row !== null && $row['name_key'] === 'max mustermann' && $row['given_name'] === 'Max'
    && $src !== null && $src['name_key'] === 'maxim mustermann');

echo "== Familien und Orte (Seiten) ==\n";
$pdo->exec('DELETE FROM family_children');
$pdo->exec('DELETE FROM families');
$pdo->exec('DELETE FROM place_alt_names');
$pdo->exec('DELETE FROM places');
$pdo->exec('DELETE FROM people');
$fP1 = $mk($pdo, 'F-P1', 'Hans', 'Fam', 'M', null, null, null, null);
$fP2 = $mk($pdo, 'F-P2', 'Greta', 'Fam', 'F', null, null, null, null);
$fP3 = $mk($pdo, 'F-P3', 'Hans', 'Fam', 'M', null, null, null, null);
$fP4 = $mk($pdo, 'F-P4', 'Greta', 'Fam', 'F', null, null, null, null);
$pdo->exec("INSERT INTO families (gramps_id, husband_id, wife_id, rel_type, marriage_date) VALUES
    ('F1', $fP1, $fP2, 'Married', '1950-01-01'),
    ('F2', $fP3, $fP4, 'Married', '1950-01-01'),
    ('F3', $fP1, $fP2, 'Unmarried', NULL)");
$fr = merge_duplicates_page($pdo, 'families', 1, 0);
test_ok('Familien-Dubletten mit Seitenlimit', $fr['total'] === 1 && count($fr['groups']) === 1
    && $fr['groups'][0]['severity'] === 'identical' && count($fr['groups'][0]['items']) === 3);
$pdo->exec("INSERT INTO places (gramps_id, name, place_type) VALUES
    ('O1', 'Berlin', 'City'), ('O2', 'Berlin', 'City'), ('O3', 'Hamburg', 'City'), ('O4', 'Hamburg', 'City')");
$pr = merge_duplicates_page($pdo, 'places', 1, 0);
$pr2 = merge_duplicates_page($pdo, 'places', 1, 1);
test_ok('Orte-Dubletten mit Seitenlimit', $pr['total'] === 2 && count($pr['groups']) === 1
    && $pr2['total'] === 2 && count($pr2['groups']) === 1);
test_ok('Familien-Filter nach Kategorie',
    merge_duplicates_page($pdo, 'families', 0, 0, 'identical')['total'] === 1
    && merge_duplicates_page($pdo, 'families', 0, 0, 'likely')['total'] === 0
    && merge_duplicates_page($pdo, 'families', 0, 0, 'likely')['groups'] === []);
test_ok('Orte-Filter nach Kategorie',
    merge_duplicates_page($pdo, 'places', 1, 0, 'identical')['total'] === 2
    && count(merge_duplicates_page($pdo, 'places', 1, 0, 'identical')['groups']) === 1
    && merge_duplicates_page($pdo, 'places', 0, 0, 'possible')['total'] === 0);
test_ok('Unbekannter Typ liefert leere Seite', merge_duplicates_page($pdo, 'events', 20, 0) === ['groups' => [], 'total' => 0]);
$dupUi = (string)file_get_contents(__DIR__ . '/../duplicates.php');
test_ok('Kategorie-Filter ist ein Auswahlmenue mit Auto-Submit',
    strpos($dupUi, 'id="duplicates-category" name="category"') !== false
    && strpos($dupUi, 'data-auto-submit="1"') !== false
    && strpos($dupUi, "duplicates.filter_apply") !== false);
test_ok('Dubletten-Gruppen bieten aufklappbaren direkten Vergleich mit Eltern/Kindern/Ereignissen',
    strpos($dupUi, 'merge_people_context') !== false
    && strpos($dupUi, '<details class="dup-compare">') !== false
    && strpos($dupUi, 'dup-compare-table') !== false
    && strpos($dupUi, 'data-open-dialog="dup-person-') === false
    && strpos($dupUi, 'dup-context-dialog') === false
    && strpos($dupUi, "duplicates.context_summary") !== false
    && strpos($dupUi, "duplicates.compare_btn") !== false
    && strpos($dupUi, 'evt_label(') !== false);

test_finish();
