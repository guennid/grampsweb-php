<?php
/**
 * Debug-Skript: WebSync-Szenario im Prozess nachstellen und Zwischenstaende
 * dumpen. Nicht Teil des Tests — nur zur Fehlersuche.
 */
declare(strict_types=1);
error_reporting(E_ALL);
require __DIR__ . '/../config.php';
require __DIR__ . '/../includes/functions.php';
require __DIR__ . '/../includes/gramps_import.php';
require __DIR__ . '/../includes/websync_api.php';

$pdo = new PDO(
    'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET,
    DB_USER, DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
ws_ensure_schema($pdo);

function dump(PDO $pdo, string $label): void
{
    echo "--- $label ---\n";
    $p = $pdo->query("SELECT id, gramps_id, given_name, surname FROM people WHERE gramps_id LIKE 'TST-%' ORDER BY gramps_id")->fetchAll();
    foreach ($p as $r) {
        echo "  person id={$r['id']} {$r['gramps_id']} {$r['given_name']} {$r['surname']}\n";
    }
    $f = $pdo->query("SELECT id, gramps_id, husband_id, wife_id, rel_type, marriage_date FROM families WHERE gramps_id LIKE 'TST-%'")->fetchAll();
    foreach ($f as $r) {
        echo "  family id={$r['id']} {$r['gramps_id']} husband={$r['husband_id']} wife={$r['wife_id']} rel={$r['rel_type']} mdate={$r['marriage_date']}\n";
    }
    $fc = $pdo->query("SELECT family_id, child_id FROM family_children ORDER BY family_id, child_id")->fetchAll();
    echo "  family_children: ";
    echo $fc === [] ? "(leer)\n" : '';
    foreach ($fc as $r) {
        echo "({$r['family_id']},{$r['child_id']}) ";
    }
    echo "\n";
    $tl = $pdo->query("SELECT tag_id, ref_type, ref_id FROM tag_links")->fetchAll();
    echo "  tag_links: ";
    foreach ($tl as $r) {
        echo "({$r['tag_id']},{$r['ref_type']},{$r['ref_id']}) ";
    }
    echo "\n";
    $nl = $pdo->query("SELECT note_id, ref_type, ref_id FROM note_links")->fetchAll();
    echo "  note_links: ";
    foreach ($nl as $r) {
        echo "({$r['note_id']},{$r['ref_type']},{$r['ref_id']}) ";
    }
    echo "\n";
}

/** Loescht alle TST-Ueberreste inkl. Verknuepfungstabellen */
function clean_tst(PDO $pdo): void
{
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $ids = [];
    foreach (['people' => 'person', 'families' => 'family', 'events' => 'event',
              'places' => 'place', 'notes' => 'note', 'tags' => 'tag', 'media' => 'media'] as $tbl => $rt) {
        foreach ($pdo->query("SELECT id FROM `$tbl` WHERE gramps_id LIKE 'TST-%'") as $row) {
            $ids[] = [(int)$row['id'], $rt];
        }
    }
    $junctions = [
        'person' => [['family_children', 'child_id'], ['event_participants', 'person_id'],
                     ['person_names', 'person_id'], ['person_citations', 'person_id'],
                     ['person_associations', 'person_id'], ['person_associations', 'other_id']],
        'family' => [['family_children', 'family_id']],
        'event'  => [['event_participants', 'event_id'], ['event_citations', 'event_id']],
        'place'  => [['place_alt_names', 'place_id']],
        'tag'    => [['tag_links', 'tag_id']],
        'note'   => [['note_links', 'note_id']],
    ];
    foreach ($ids as [$id, $rt]) {
        foreach ($junctions[$rt] ?? [] as [$tbl, $col]) {
            $pdo->exec("DELETE FROM `$tbl` WHERE `$col` = $id");
        }
        $pdo->exec("DELETE FROM note_links WHERE ref_type = '$rt' AND ref_id = $id");
        $pdo->exec("DELETE FROM attributes WHERE ref_type = '$rt' AND ref_id = $id");
        $pdo->exec("DELETE FROM urls WHERE ref_type = '$rt' AND ref_id = $id");
    }
    foreach (['people', 'families', 'events', 'places', 'notes', 'tags', 'media',
              'citations', 'sources', 'repositories'] as $tbl) {
        $pdo->exec("DELETE FROM `$tbl` WHERE gramps_id LIKE 'TST-%'");
    }
    $pdo->exec("DELETE FROM sync_handles WHERE gramps_id LIKE 'TST-%'");
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
}

/** Altlasten entfernen */
clean_tst($pdo);

$change = (string)time();
$user = ['id' => 1, 'role' => 'admin'];

$tagT1 = ['gramps_id' => 'TST-T1', 'handle' => '_TST-T1', 'change' => $change,
          'name' => 'Testtag', 'color' => 0xFF0000];
$noteN1 = ['gramps_id' => 'TST-N1', 'handle' => '_TST-N1', 'change' => $change,
           'type' => '', 'text' => 'Eine Testnotiz'];
$placeP1 = ['gramps_id' => 'TST-P1', 'handle' => '_TST-P1', 'change' => $change,
            'title' => 'Berlin', 'place_type' => 'City', 'alt_names' => [],
            'lat' => 52.52, 'long' => 13.405,
            'placeref_list' => [], 'note_list' => [], 'urls' => [], 'tag_list' => []];
$eventE1 = ['gramps_id' => 'TST-E1', 'handle' => '_TST-E1', 'change' => $change,
            'type' => 'Birth', 'description' => '',
            'date' => ['text' => '12. Mai 1865', 'dateval' => [12, 5, 1865, 1865, 0, 0, 0, 0],
                       'quality' => 0, 'modifier' => 0],
            'place' => '_TST-P1', 'citation_list' => [], 'note_list' => [],
            'attribute_list' => [], 'tag_list' => []];
$eventE2 = ['gramps_id' => 'TST-E2', 'handle' => '_TST-E2', 'change' => $change,
            'type' => 'Marriage', 'description' => '',
            'date' => ['text' => '1890', 'dateval' => [0, 0, 1890, 1890, 0, 0, 0, 0],
                       'quality' => 0, 'modifier' => 0],
            'place' => '', 'citation_list' => [], 'note_list' => [],
            'attribute_list' => [], 'tag_list' => []];
$personI1 = ['gramps_id' => 'TST-I1', 'handle' => '_TST-I1', 'change' => $change,
             'gender' => 1,
             'primary_name' => ['first_name' => 'Max', 'surname' => 'Mustermann', 'type' => 'Birth Name'],
             'alternate_names' => [],
             'event_ref_list' => [['ref' => '_TST-E1', 'role' => 'Primary']],
             'family_list' => [], 'parent_family_list' => [],
             'person_ref_list' => [['ref' => '_TST-I2', 'rel' => 'Witness']],
             'citation_list' => [], 'media_list' => [], 'note_list' => ['_TST-N1'],
             'attribute_list' => [], 'urls' => [], 'tag_list' => ['_TST-T1'], 'privacy' => 0];
$personI2 = ['gramps_id' => 'TST-I2', 'handle' => '_TST-I2', 'change' => $change,
             'gender' => 2,
             'primary_name' => ['first_name' => 'Erika', 'surname' => 'Muster', 'type' => 'Birth Name'],
             'alternate_names' => [], 'event_ref_list' => [], 'family_list' => [],
             'parent_family_list' => [], 'person_ref_list' => [], 'citation_list' => [],
             'media_list' => [], 'note_list' => [], 'attribute_list' => [],
             'urls' => [], 'tag_list' => [], 'privacy' => 0];
$familyF1 = ['gramps_id' => 'TST-F1', 'handle' => '_TST-F1', 'change' => $change,
             'event_ref_list' => [['ref' => '_TST-E2']],
             'father_handle' => '_TST-I2', 'mother_handle' => '',
             'child_ref_list' => ['_TST-I1'],
             'note_list' => [], 'attribute_list' => [], 'urls' => [], 'tag_list' => []];

// --- XML des Familien-Updates direkt anzeigen (Konverter-Check) ----------
$familyF1b = $familyF1;
$familyF1b['child_ref_list'] = ['_TST-I1', '_TST-I2'];
$xmlFam = ws_to_xml('family', $familyF1b, $pdo, []);
echo "== XML Familie (Update) ==\n$xmlFam\n\n";

// --- Batch 1: add ---------------------------------------------------------
$r = ws_apply_transactions($pdo, [
    ['type' => 'add', '_class' => 'Tag', 'handle' => '_TST-T1', 'old' => null, 'new' => $tagT1],
    ['type' => 'add', '_class' => 'Note', 'handle' => '_TST-N1', 'old' => null, 'new' => $noteN1],
    ['type' => 'add', '_class' => 'Place', 'handle' => '_TST-P1', 'old' => null, 'new' => $placeP1],
    ['type' => 'add', '_class' => 'Event', 'handle' => '_TST-E1', 'old' => null, 'new' => $eventE1],
    ['type' => 'add', '_class' => 'Event', 'handle' => '_TST-E2', 'old' => null, 'new' => $eventE2],
    ['type' => 'add', '_class' => 'Person', 'handle' => '_TST-I1', 'old' => null, 'new' => $personI1],
    ['type' => 'add', '_class' => 'Person', 'handle' => '_TST-I2', 'old' => null, 'new' => $personI2],
    ['type' => 'add', '_class' => 'Family', 'handle' => '_TST-F1', 'old' => null, 'new' => $familyF1],
], $user);
echo "== Batch 1 ==\n" . json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
dump($pdo, 'nach Batch 1');

// --- Map-Inspektion (Reflexion) -------------------------------------------
$log2 = [];
$imp = new GrampsImporter($pdo, true, $log2);
$imp->primeExistingHandles();
$ref = new ReflectionProperty(GrampsImporter::class, 'map');
$ref->setAccessible(true);
$map = $ref->getValue($imp);
echo "== Map nach primeExistingHandles (TST-Eintraege) ==\n";
foreach ($map as $h => $info) {
    if (str_contains($h, 'TST')) {
        echo "  $h => type={$info['type']} id={$info['id']}\n";
    }
}

// --- Batch 2: update I1 + F1 ----------------------------------------------
$personI1b = $personI1;
$personI1b['primary_name']['surname'] = 'Meyer-Neu';
$r = ws_apply_transactions($pdo, [
    ['type' => 'update', '_class' => 'Person', 'handle' => '_TST-I1', 'old' => $personI1, 'new' => $personI1b],
    ['type' => 'update', '_class' => 'Family', 'handle' => '_TST-F1', 'old' => $familyF1, 'new' => $familyF1b],
], $user);
echo "== Batch 2 ==\n" . json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
dump($pdo, 'nach Batch 2');

// --- Batch 3: delete T1 + N1 ----------------------------------------------
$t1 = $pdo->query("SELECT id FROM tags WHERE gramps_id='TST-T1'")->fetch();
$n1 = $pdo->query("SELECT id FROM notes WHERE gramps_id='TST-N1'")->fetch();
$r = ws_apply_transactions($pdo, [
    ['type' => 'delete', '_class' => 'Tag', 'handle' => '_TST-T1', 'old' => $tagT1, 'new' => null],
    ['type' => 'delete', '_class' => 'Note', 'handle' => '_TST-N1', 'old' => $noteN1, 'new' => null],
], $user);
echo "== Batch 3 (delete T1/N1) ==\n" . json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
dump($pdo, 'nach Batch 3');

// --- Batch 4: Rest loeschen ------------------------------------------------
$i1 = $pdo->query("SELECT * FROM people WHERE gramps_id='TST-I1'")->fetch();
$i2 = $pdo->query("SELECT * FROM people WHERE gramps_id='TST-I2'")->fetch();
$f1 = $pdo->query("SELECT * FROM families WHERE gramps_id='TST-F1'")->fetch();
$r = ws_apply_transactions($pdo, [
    ['type' => 'delete', '_class' => 'Person', 'handle' => '_TST-I1', 'old' => $personI1b, 'new' => null],
    ['type' => 'delete', '_class' => 'Person', 'handle' => '_TST-I2', 'old' => $personI2, 'new' => null],
    ['type' => 'delete', '_class' => 'Family', 'handle' => '_TST-F1', 'old' => $familyF1b, 'new' => null],
    ['type' => 'delete', '_class' => 'Event', 'handle' => '_TST-E1', 'old' => $eventE1, 'new' => null],
    ['type' => 'delete', '_class' => 'Event', 'handle' => '_TST-E2', 'old' => $eventE2, 'new' => null],
    ['type' => 'delete', '_class' => 'Place', 'handle' => '_TST-P1', 'old' => $placeP1, 'new' => null],
], $user);
echo "== Batch 4 (delete Rest) ==\n" . json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
dump($pdo, 'nach Batch 4');
echo "IDs: I1={$i1['id']} I2={$i2['id']} F1={$f1['id']}\n";

// --- Aufraeumen -------------------------------------------------------------
clean_tst($pdo);
echo "Fertig.\n";