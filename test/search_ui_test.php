<?php
/**
 * Automatisierter Test fuer Suche/Performance-Indizes und Lazy-Loading (isoliert, PHP 7.4+):
 * - FULLTEXT-Indizes und Suchindex-Namen im Schema/ensureSchema
 * - Personensuche per FULLTEXT (inkl. Umlaut-Varianten) und LIKE-Fallback
 * - Familiensuche nach Partnernamen ohne korreliertes EXISTS
 * - Gebuendeltes Laden von Lesezeichen-/Aufgaben-Objekten (bm_fetch_objects)
 * - img-Attribute loading="lazy", decoding="async" sowie feste Groessen
 *
 * Aufruf: php test/search_ui_test.php
 */
declare(strict_types=1);

require __DIR__ . '/test_lib.php';

$dbName = test_temp_db_name('grampsweb_search_test');
$mediaDir = test_temp_dir('grampsweb_search_media');
putenv('GRAMPS_TEST_DB_NAME=' . $dbName);
putenv('GRAMPS_TEST_MEDIA_DIR=' . $mediaDir);

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/search_lib.php';
require_once __DIR__ . '/../includes/gramps_import.php';

// Session vor der ersten Ausgabe starten (L()/current_lang() nutzt die Session)
start_session();

echo "== Vorbereitung ==\n";
$pdo = test_create_temp_db($dbName);
test_load_schema($pdo);

// Indizes aus schema.sql / ensureSchema pruefen
$idx = [];
foreach ($pdo->query('SHOW INDEX FROM people') as $r) {
    $idx[$r['Key_name']] = true;
}
test_ok('people: FULLTEXT-Index vorhanden', isset($idx['ft_people_name']));
test_ok('people: Namens-/Datums-Indizes vorhanden',
    isset($idx['idx_people_name'], $idx['idx_people_birth'], $idx['idx_people_death']));
$pnIdx = [];
foreach ($pdo->query('SHOW INDEX FROM person_names') as $r) {
    $pnIdx[$r['Key_name']] = true;
}
test_ok('person_names: FULLTEXT-Index vorhanden', isset($pnIdx['ft_person_names']));
foreach ([
    'notes' => 'ft_notes_search',
    'citations' => 'ft_citations_search',
    'sources' => 'ft_sources_search',
    'places' => 'ft_places_search',
    'place_alt_names' => 'ft_place_alt_names_name',
    'media' => 'ft_media_search',
] as $ftTable => $ftIndex) {
    $ftFound = false;
    foreach ($pdo->query("SHOW INDEX FROM `$ftTable`") as $fr) {
        if ((string)$fr['Key_name'] === $ftIndex && strtoupper((string)$fr['Index_type']) === 'FULLTEXT') {
            $ftFound = true;
            break;
        }
    }
    test_ok("$ftTable: FULLTEXT-Index $ftIndex vorhanden", $ftFound);
}
$evIdx = [];
foreach ($pdo->query('SHOW INDEX FROM events') as $r) {
    $evIdx[$r['Key_name']] = true;
}
test_ok('events: Datums-/Ortsindizes vorhanden',
    isset($evIdx['idx_events_date'], $evIdx['idx_events_place_date']));

echo "== Gramps-Import (ingalls.gramps) ==\n";
$log = [];
$imp = new GrampsImporter($pdo, false, $log, $mediaDir);
$stats = $imp->run(test_fixture('ingalls.gramps'), false);
test_ok('Import ohne Fehler', empty($stats['errors']), json_encode($stats['errors'] ?? []));
test_ok('Personen/Familien importiert', test_count($pdo, 'people') === 8 && test_count($pdo, 'families') === 1);

echo "== FULLTEXT-Helfer ==\n";
test_ok('Suchbegriff mit >=4 Buchstaben nutzt FULLTEXT',
    search_fulltext_query('Charles') === '+(Charles*)');
$ftUmlaut = search_fulltext_query('Günter');
test_ok('Umlaut-Varianten im FULLTEXT-Ausdruck',
    $ftUmlaut !== null && str_contains($ftUmlaut, 'Günter*') && str_contains($ftUmlaut, 'Guenter*'));
test_ok('Kurze Begriffe fallen auf LIKE zurueck', search_fulltext_query('Ann') === null);
test_ok('Gramps-IDs fallen auf LIKE zurueck', search_fulltext_query('I0001') === null);
test_ok('Sonderzeichen fallen auf LIKE zurueck', search_fulltext_query('Anna-Maria') === null);

echo "== Personensuche (FULLTEXT + Fallback) ==\n";
$res = search_run($pdo, search_filters_from_array(['q' => 'Charles', 'type' => 'people']), 10, 1, true);
test_ok('FULLTEXT findet Charles Phillip Ingalls',
    $res['total'] >= 1 && str_contains((string)($res['groups'][0]['items'][0]['title'] ?? ''), 'Charles'));
$res = search_run($pdo, search_filters_from_array(['q' => 'Char', 'type' => 'people']), 10, 1, true);
test_ok('LIKE-Fallback findet Charles bei kurzem Begriff', $res['total'] >= 1);

// Umlaut-Variante ueber FULLTEXT (Person + person_names)
$pdo->exec("INSERT INTO people (gramps_id, given_name, surname, birth_date, death_date) VALUES ('I9001', 'Günter', 'Müller', '1920-01-01', '1990-01-01')");
$newPid = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO person_names (person_id, given_names, surname, prefix, is_primary) VALUES (?, 'Günter', 'Müller', '', 1)")
    ->execute([$newPid]);
$pdo->prepare("INSERT INTO families (gramps_id, husband_id, rel_type) VALUES ('F9001', ?, 'Married')")
    ->execute([$newPid]);
$res = search_run($pdo, search_filters_from_array(['q' => 'Guenter', 'type' => 'people']), 10, 1, true);
test_ok('FULLTEXT findet Umlaut-Variante Guenter -> Günter', $res['total'] === 1);
$res = search_run($pdo, search_filters_from_array(['q' => 'Mueller', 'type' => 'people']), 10, 1, true);
test_ok('FULLTEXT findet Umlaut-Variante Mueller -> Müller', $res['total'] === 1);

echo "== Familiensuche ==\n";
$res = search_run($pdo, search_filters_from_array(['q' => 'Ingalls', 'type' => 'families']), 10, 1, true);
test_ok('Familiensuche findet Partner Ingalls', $res['total'] === 1);
$res = search_run($pdo, search_filters_from_array(['q' => 'Guenter', 'type' => 'families']), 10, 1, true);
test_ok('Familiensuche findet Partner ueber Umlaut-Variante', $res['total'] === 1);
$qinfo = search_build_type_query('families', search_filters_from_array(['q' => 'Ingalls']), [], []);
$familySql = implode(' AND ', $qinfo['conditions']);
test_ok('Familiensuche ohne korreliertes EXISTS auf people',
    !str_contains($familySql, 'EXISTS (SELECT 1 FROM people sp')
    && str_contains($familySql, 'f.husband_id IN (SELECT id FROM people WHERE'));
$qinfo = search_build_type_query('families', search_filters_from_array(['q' => 'Ch']), [], []);
test_ok('Familiensuche mit kurzem Begriff nutzt LIKE-Fallback',
    str_contains(implode(' AND ', $qinfo['conditions']), 'LIKE'));

echo "== FULLTEXT weitere Objekttypen ==\n";
$pdo->exec("INSERT INTO notes (gramps_id, note_type, text) VALUES ('N9001', 'Forschungsnotiz', 'Taufeintrag aus Musterhausen mit Hinweis auf Müller.')");
$pdo->exec("INSERT INTO sources (gramps_id, title, author, publication) VALUES ('S9001', 'Chronikband Musterhausen', 'Forschungsverein', 'Archivausgabe')");
$srcId = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO citations (gramps_id, source_id, page, text) VALUES ('C9001', $srcId, 'Chronikband Seite', 'Taufeintrag aus Musterhausen')");
$pdo->exec("INSERT INTO places (gramps_id, name, place_type, title, loc_city) VALUES ('P9001', 'Musterhausen', 'Stadt', 'Chronikort', 'Musterhausen')");
$placeId = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO place_alt_names (place_id, name) VALUES ($placeId, 'Alternativhausen')");
$pdo->exec("INSERT INTO media (gramps_id, title, description, file_name, mime_type, ocr_text) VALUES ('O9001', 'OCRtranskript', 'Scan', 'scan.jpg', 'image/jpeg', 'Taufeintrag aus Musterhausen mit Müller')");

$res = search_run($pdo, search_filters_from_array(['q' => 'Taufeintrag', 'type' => 'notes']), 10, 1, true);
test_ok('FULLTEXT findet Notiz ueber Text', $res['total'] === 1);
$res = search_run($pdo, search_filters_from_array(['q' => 'Forschungsnotiz', 'type' => 'notes']), 10, 1, true);
test_ok('FULLTEXT findet Notiz ueber note_type', $res['total'] === 1);
$res = search_run($pdo, search_filters_from_array(['q' => 'Tauf', 'type' => 'notes']), 10, 1, true);
test_ok('Notizsuche mit kurzem Begriff nutzt LIKE-Fallback', $res['total'] === 1);
$res = search_run($pdo, search_filters_from_array(['q' => 'Mueller', 'type' => 'notes']), 10, 1, true);
test_ok('FULLTEXT Notiz findet Umlaut-Variante Mueller -> Müller', $res['total'] === 1);

$res = search_run($pdo, search_filters_from_array(['q' => 'Chronikband', 'type' => 'sources']), 10, 1, true);
test_ok('FULLTEXT findet Quelle ueber Titel', $res['total'] === 1);
$res = search_run($pdo, search_filters_from_array(['q' => 'Forschungsverein', 'type' => 'sources']), 10, 1, true);
test_ok('FULLTEXT findet Quelle ueber Autor', $res['total'] === 1);
$res = search_run($pdo, search_filters_from_array(['q' => 'Forschungsverein', 'type' => 'citations']), 10, 1, true);
test_ok('FULLTEXT findet Zitat ueber Quellenfeld', $res['total'] === 1);
$res = search_run($pdo, search_filters_from_array(['q' => 'Taufeintrag', 'type' => 'citations']), 10, 1, true);
test_ok('FULLTEXT findet Zitat ueber Text', $res['total'] === 1);

$res = search_run($pdo, search_filters_from_array(['q' => 'Musterhausen', 'type' => 'places']), 10, 1, true);
test_ok('FULLTEXT findet Ort ueber Name', $res['total'] === 1);
$res = search_run($pdo, search_filters_from_array(['q' => 'Chronikort', 'type' => 'places']), 10, 1, true);
test_ok('FULLTEXT findet Ort ueber Titel', $res['total'] === 1);
$res = search_run($pdo, search_filters_from_array(['q' => 'Alternativhausen', 'type' => 'places']), 10, 1, true);
test_ok('FULLTEXT findet Ort ueber Alternativnamen', $res['total'] === 1);
$res = search_run($pdo, search_filters_from_array(['q' => 'Musterhausen', 'type' => 'citations']), 10, 1, true);
test_ok('FULLTEXT findet Zitat ueber Text Musterhausen', $res['total'] === 1);

$res = search_run($pdo, search_filters_from_array(['q' => 'Taufeintrag', 'type' => 'media']), 10, 1, true);
test_ok('FULLTEXT findet Medium ueber OCR-Text', $res['total'] === 1);
$res = search_run($pdo, search_filters_from_array(['q' => 'Mueller', 'type' => 'media']), 10, 1, true);
test_ok('FULLTEXT Medium findet Umlaut-Variante im OCR-Text', $res['total'] === 1);
$res = search_run($pdo, search_filters_from_array(['q' => 'OCR', 'type' => 'media']), 10, 1, true);
test_ok('Mediensuche mit kurzem Begriff nutzt LIKE-Fallback', $res['total'] === 1);

foreach (['notes', 'citations', 'sources', 'places', 'media'] as $ftType) {
    $longInfo = search_build_type_query($ftType, search_filters_from_array(['q' => 'Taufeintrag']), [], []);
    $longSql = implode(' AND ', $longInfo['conditions']);
    test_ok("$ftType: langer Begriff nutzt FULLTEXT statt LIKE",
        str_contains($longSql, 'MATCH(') && !str_contains($longSql, ' LIKE '));
    $shortInfo = search_build_type_query($ftType, search_filters_from_array(['q' => 'Tau']), [], []);
    $shortSql = implode(' AND ', $shortInfo['conditions']);
    test_ok("$ftType: kurzer Begriff nutzt LIKE-Fallback", str_contains($shortSql, ' LIKE '));
}

echo "== Gebuendeltes Laden (bm_fetch_objects) ==\n";
$famId = (int)$pdo->query('SELECT id FROM families LIMIT 1')->fetchColumn();
$objs = bm_fetch_objects([
    ['type' => 'people', 'id' => $newPid],
    ['type' => 'people', 'id' => $newPid],
    ['type' => 'families', 'id' => $famId],
    ['type' => 'notes', 'id' => 999999],
    ['type' => 'unbekannt', 'id' => 1],
]);
test_ok('Person gebuendelt geladen', isset($objs['people'][$newPid])
    && $objs['people'][$newPid]['surname'] === 'Müller');
test_ok('Familie gebuendelt geladen', isset($objs['families'][$famId]));
test_ok('Fehlende/unbekannte Objekte werden ignoriert',
    !isset($objs['notes'][999999]) && !isset($objs['unbekannt']));

echo "== Lazy-Loading-Attribute ==\n";
$root = dirname(__DIR__);
foreach (['list.php', 'media.php', 'person.php', 'tree.php'] as $f) {
    $src = (string)file_get_contents($root . DIRECTORY_SEPARATOR . $f);
    // PHP-Kurzausgaben im src-Attribut entfernen, damit der img-Tag pruefbar bleibt
    $plain = (string)preg_replace('/<\?=.*?\?>/s', 'WERT', $src);
    test_ok("$f: loading=\"lazy\" + decoding=\"async\" + width/height",
        str_contains($src, 'loading="lazy"') && str_contains($src, 'decoding="async"')
        && preg_match('/<img\b[^>]*\bwidth="\d+"[^>]*\bheight="\d+"/', $plain) === 1);
}
$css = (string)file_get_contents($root . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'css' . DIRECTORY_SEPARATOR . 'style.css');
test_ok('CSS fixiert Profil-/Thumbnail-Groessen',
    str_contains($css, '.profile-photo {') && str_contains($css, '.media-thumb {'));

test_finish();
