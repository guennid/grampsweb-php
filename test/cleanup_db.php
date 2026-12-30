<?php
/**
 * Einmalige DB-Reinigung fuer den WebSync-Test:
 *   1) Testueberreste (TST-*) aus allen Objekt- UND Verknuepfungs-
 *      tabellen entfernen (fruehere Testlaeufe liessen Verwaiste
 *      zurueck, weil nur die Objekttabellen geloescht wurden).
 *   2) Allgemeine Verwaisen-Reparatur: Zeilen in Verknuepfungs-
 *      tabellen, die auf nicht existierende Objekte zeigen,
 *      loeschen (z. B. Familien-/Personen Loeschungen aus frueheren
 *      App-Versionen mit deaktivierten FK-Checks).
 *
 * Aufruf:  php test\cleanup_db.php
 */
require __DIR__ . '/../config.php';

$pdo = new PDO(
    'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET,
    DB_USER, DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

/* ---------- 1) Testueberreste (TST-*) ---------- */

// IDs der Testobjekte sammeln
$testIds = [];
$objTables = [
    'people' => 'person', 'families' => 'family', 'events' => 'event',
    'places' => 'place', 'notes' => 'note', 'tags' => 'tag', 'media' => 'media',
    'citations' => 'citation', 'sources' => 'source', 'repositories' => 'repository',
];
foreach ($objTables as $tbl => $rt) {
    $st = $pdo->query("SELECT id FROM `$tbl` WHERE gramps_id LIKE 'TST-%'");
    foreach ($st as $row) {
        $testIds[] = [(int)$row['id'], $rt];
    }
}

$deleted = 0;
// Welche Verknuepfungstabellen belongt zu welchem Objekttyp?
// (bewusst ENGE Zuordnung: eine Tag-ID darf nie eine Personen-
//  Verknuepfung loeschen und umgekehrt)
$junctionsByType = [
    'person' => [
        ['family_children', 'child_id'],
        ['event_participants', 'person_id'],
        ['person_names', 'person_id'],
        ['person_citations', 'person_id'],
        ['person_associations', 'person_id'],
        ['person_associations', 'other_id'],
    ],
    'family'  => [['family_children', 'family_id']],
    'event'   => [['event_participants', 'event_id'], ['event_citations', 'event_id']],
    'place'   => [['place_alt_names', 'place_id']],
    'tag'     => [['tag_links', 'tag_id']],
    'note'    => [['note_links', 'note_id']],
];
foreach ($testIds as [$id, $rt]) {
    foreach ($junctionsByType[$rt] ?? [] as [$tbl, $col]) {
        $deleted += $pdo->exec("DELETE FROM `$tbl` WHERE `$col` = $id");
    }
    // polymorphe Referenzen (Note/Attribut/URL an das Objekt gehaengt)
    $deleted += $pdo->exec("DELETE FROM note_links WHERE ref_type = '$rt' AND ref_id = $id");
    $deleted += $pdo->exec("DELETE FROM attributes WHERE ref_type = '$rt' AND ref_id = $id");
    $deleted += $pdo->exec("DELETE FROM urls WHERE ref_type = '$rt' AND ref_id = $id");
}
foreach ($objTables as $tbl => $rt) {
    $deleted += $pdo->exec("DELETE FROM `$tbl` WHERE gramps_id LIKE 'TST-%'");
}
$deleted += $pdo->exec("DELETE FROM sync_handles WHERE gramps_id LIKE 'TST-%'");
echo "TST-Ueberreste geloescht: $deleted Zeilen\n";

/* ---------- 2) Allgemeine Verwaisen-Reparatur ---------- */

$orphanSql = [
    'family_children'     => 'DELETE FROM family_children
                               WHERE family_id NOT IN (SELECT id FROM families)
                                  OR child_id  NOT IN (SELECT id FROM people)',
    'event_participants'  => 'DELETE FROM event_participants
                               WHERE event_id  NOT IN (SELECT id FROM events)
                                  OR person_id NOT IN (SELECT id FROM people)',
    'person_names'        => 'DELETE FROM person_names WHERE person_id NOT IN (SELECT id FROM people)',
    'person_citations'    => 'DELETE FROM person_citations
                               WHERE person_id   NOT IN (SELECT id FROM people)
                                  OR citation_id NOT IN (SELECT id FROM citations)',
    'event_citations'     => 'DELETE FROM event_citations
                               WHERE event_id    NOT IN (SELECT id FROM events)
                                  OR citation_id NOT IN (SELECT id FROM citations)',
    'person_associations' => 'DELETE FROM person_associations
                               WHERE person_id NOT IN (SELECT id FROM people)
                                  OR other_id  NOT IN (SELECT id FROM people)',
    'place_alt_names'     => 'DELETE FROM place_alt_names WHERE place_id NOT IN (SELECT id FROM places)',
    'tag_links'           => 'DELETE FROM tag_links WHERE tag_id NOT IN (SELECT id FROM tags)',
    'note_links'          => 'DELETE FROM note_links WHERE note_id NOT IN (SELECT id FROM notes)',
];
$total = 0;
foreach ($orphanSql as $tbl => $sql) {
    $n = $pdo->exec($sql);
    if ($n > 0) {
        echo "Verwaiste in $tbl behoben: $n\n";
    }
    $total += $n;
}
echo ($total === 0 ? "Keine weiteren Verwaisten gefunden.\n" : "Verwaisen-Reparatur fertig ($total Zeilen).\n");

$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
echo "Fertig.\n";