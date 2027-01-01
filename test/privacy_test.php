<?php
/**
 * Automatisierter Test fuer Rolle "viewer", DSGVO-Schutz lebender Personen
 * und oeffentliche Lese-Links (isoliert, PHP 7.4+).
 *
 * Aufruf: php test/privacy_test.php
 */
declare(strict_types=1);

require __DIR__ . '/test_lib.php';

$dbName = test_temp_db_name('grampsweb_privacy_test');
$mediaDir = test_temp_dir('grampsweb_privacy_media');
putenv('GRAMPS_TEST_DB_NAME=' . $dbName);
putenv('GRAMPS_TEST_MEDIA_DIR=' . $mediaDir);

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/search_lib.php';

start_session();

echo "== Schema und Rollen ==\n";
$pdo = test_create_temp_db($dbName);
test_load_schema($pdo);
test_ok('share_links-Tabelle vorhanden',
    (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'share_links'")->fetchColumn() === 1);

$uids = [];
foreach (['admin', 'editor', 'viewer', 'guest'] as $role) {
    $pdo->prepare(
        "INSERT INTO users (username, password_hash, display_name, role, must_change_password) VALUES (?, ?, ?, ?, 0)"
    )->execute(['t_' . $role, password_hash('TestPass!2345', PASSWORD_DEFAULT), 'Test ' . $role, $role]);
    $uids[$role] = (int)$pdo->lastInsertId();
}
test_ok('Rolle viewer kann angelegt werden', $uids['viewer'] > 0);

$_SESSION['user_id'] = $uids['viewer'];
test_ok('viewer: kein Redakteur, aber Vollzugriff auf lebende Personen',
    !is_editor() && !is_privacy_restricted());
$_SESSION['user_id'] = $uids['editor'];
test_ok('editor: Redakteur und Vollzugriff', is_editor() && !is_privacy_restricted());
$_SESSION['user_id'] = $uids['admin'];
test_ok('admin: Redakteur und Vollzugriff', is_editor() && !is_privacy_restricted());
$_SESSION['user_id'] = $uids['guest'];
test_ok('guest: kein Redakteur und DSGVO-eingeschraenkt', !is_editor() && is_privacy_restricted());

echo "== Lebend-Regel ==\n";
test_ok('ohne Daten = lebend', person_is_living(['birth_date' => null, 'death_date' => null, 'death_date_raw' => null]));
test_ok('Geburt 2000 ohne Tod = lebend', person_is_living(['birth_date' => '2000-05-01', 'death_date' => null, 'death_date_raw' => null]));
test_ok('Todesdatum = verstorben', !person_is_living(['birth_date' => '1900-01-01', 'death_date' => '1970-02-03', 'death_date_raw' => null]));
test_ok('Todestext = verstorben', !person_is_living(['birth_date' => '1900-01-01', 'death_date' => null, 'death_date_raw' => 'um 1970']));
test_ok('Geburt vor 110 Jahren ohne Tod = verstorben',
    !person_is_living(['birth_date' => ((int)date('Y') - 115) . '-01-01', 'death_date' => null, 'death_date_raw' => null]));

echo "== Testdaten ==\n";
$pdo->exec(
    "INSERT INTO people (gramps_id, given_name, surname, birth_date, death_date, death_date_raw) VALUES
     ('I1001', 'Karl', 'Alt', '1900-01-01', '1970-02-03', ''),
     ('I1002', 'Anna', 'Alt', '1905-03-04', '1980-05-06', ''),
     ('I1003', 'Lena', 'Lebend', '2000-06-07', NULL, NULL),
     ('I1004', 'Günter', 'Lebend', '2001-07-08', NULL, NULL)"
);
$altId   = (int)$pdo->query("SELECT id FROM people WHERE gramps_id = 'I1001'")->fetchColumn();
$annaId  = (int)$pdo->query("SELECT id FROM people WHERE gramps_id = 'I1002'")->fetchColumn();
$lenaId  = (int)$pdo->query("SELECT id FROM people WHERE gramps_id = 'I1003'")->fetchColumn();
$guenId  = (int)$pdo->query("SELECT id FROM people WHERE gramps_id = 'I1004'")->fetchColumn();

// Familien: eine nur mit Verstorbenen, eine mit lebendem Partner
$pdo->exec("INSERT INTO families (gramps_id, husband_id, wife_id, rel_type, marriage_date) VALUES ('F1001', $altId, $annaId, 'Married', '1925-01-01')");
$deadFam = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO families (gramps_id, husband_id, wife_id, rel_type) VALUES ('F1002', $guenId, $lenaId, 'Married')");
$liveFam = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO family_children (family_id, child_id) VALUES ($deadFam, $altId), ($liveFam, $lenaId)");

// Ereignisse: Geburt Karl (nur Verstorbene), Geburt Lena (lebende Person)
$pdo->exec("INSERT INTO events (gramps_id, event_type, description, date_val) VALUES ('E1001', 'Birth', 'Geburt Karl', '1900-01-01')");
$evDead = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO events (gramps_id, event_type, description, date_val) VALUES ('E1002', 'Birth', 'Geburt Lena', '2000-06-07')");
$evLive = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO event_participants (event_id, person_id) VALUES ($evDead, $altId), ($evLive, $lenaId)");

// Notiz, Zitat, Medium jeweils mit lebender und mit verstorbener Person
$pdo->exec("INSERT INTO notes (gramps_id, text, person_id) VALUES ('N1001', 'Notiz zu Karl', $altId)");
$noteDead = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO notes (gramps_id, text, person_id) VALUES ('N1002', 'Notiz zu Lena', $lenaId)");
$noteLive = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO note_links (note_id, ref_type, ref_id) VALUES ($noteLive, 'person', $lenaId)");
$pdo->exec("INSERT INTO citations (gramps_id, source_id, page, text, person_id) VALUES ('C1001', NULL, '1', 'Zitat Karl', $altId)");
$citDead = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO citations (gramps_id, source_id, page, text, person_id) VALUES ('C1002', NULL, '2', 'Zitat Lena', $lenaId)");
$citLive = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO media (gramps_id, title, file_name, mime_type, person_id) VALUES ('O1001', 'Bild Karl', 'karl.png', 'image/png', $altId)");
$medDead = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO media (gramps_id, title, file_name, mime_type, person_id) VALUES ('O1002', 'Bild Lena', 'lena.png', 'image/png', $lenaId)");
$medLive = (int)$pdo->lastInsertId();
file_put_contents($mediaDir . DIRECTORY_SEPARATOR . 'karl.png', 'x');
file_put_contents($mediaDir . DIRECTORY_SEPARATOR . 'lena.png', 'x');

// SQL-Regel muss zur PHP-Regel passen
foreach ([$altId, $annaId, $lenaId, $guenId] as $pid) {
    $row = test_row($pdo, 'SELECT * FROM people WHERE id = ?', [$pid]);
    $st = $pdo->prepare('SELECT ' . privacy_living_sql('p') . ' FROM people p WHERE p.id = ?');
    $st->execute([$pid]);
    $sqlLiving = (int)$st->fetchColumn() === 1;
    test_ok('SQL/PHP-Lebend-Regel identisch fuer ID ' . $pid, $sqlLiving === person_is_living($row));
}

echo "== Sichtbarkeit Gast vs. viewer ==\n";
$cases = [
    ['people', 'Alt', 2, 'viewer'],
    ['people', 'Lebend', 2, 'viewer'],
    ['people', 'Lebend', 0, 'guest'],
    ['families', 'F100', 2, 'viewer'],
    ['families', 'F100', 1, 'guest'],
    ['events', 'Geburt', 2, 'viewer'],
    ['events', 'Geburt', 1, 'guest'],
    ['notes', 'Notiz', 2, 'viewer'],
    ['notes', 'Notiz', 1, 'guest'],
    ['media', 'Bild', 2, 'viewer'],
    ['media', 'Bild', 1, 'guest'],
];
foreach ($cases as [$type, $q, $expect, $role]) {
    $_SESSION['user_id'] = $uids[$role];
    $filters = ['q' => $q, 'type' => $type, 'place' => '', 'source' => '', 'tag_id' => 0, 'year_from' => null, 'year_to' => null];
    $info = search_build_type_query($type, $filters, [], []);
    $where = $info['conditions'] ? (' WHERE ' . implode(' AND ', $info['conditions'])) : '';
    $st = $pdo->prepare('SELECT COUNT(*) ' . $info['from'] . $where);
    $st->execute($info['params']);
    $cnt = (int)$st->fetchColumn();
    test_ok("Suche $type '$q' als $role => $expect Treffer", $cnt === $expect, 'got=' . $cnt);
}

$_SESSION['user_id'] = $uids['guest'];
test_ok('Ereignis lebende Person fuer Gast gesperrt', !privacy_event_allowed($pdo, $evLive));
test_ok('Ereignis verstorbene Person fuer Gast sichtbar', privacy_event_allowed($pdo, $evDead));
test_ok('Notiz lebende Person fuer Gast gesperrt', !privacy_note_allowed($pdo, $noteLive, $lenaId));
test_ok('Notiz verstorbene Person fuer Gast sichtbar', privacy_note_allowed($pdo, $noteDead, $altId));
test_ok('Medium lebende Person fuer Gast gesperrt', !privacy_media_allowed($pdo, $medLive, $lenaId));
test_ok('Medium verstorbene Person fuer Gast sichtbar', privacy_media_allowed($pdo, $medDead, $altId));
test_ok('Mediendatei lebende Person gesperrt', privacy_media_file_restricted('lena.png'));
test_ok('Mediendatei verstorbene Person erlaubt', !privacy_media_file_restricted('karl.png'));
$citLiveRow = test_row($pdo, 'SELECT * FROM citations WHERE id = ?', [$citLive]);
$citDeadRow = test_row($pdo, 'SELECT * FROM citations WHERE id = ?', [$citDead]);
test_ok('Zitat lebende Person fuer Gast gesperrt', !privacy_citation_allowed($pdo, $citLiveRow));
test_ok('Zitat verstorbene Person fuer Gast sichtbar', privacy_citation_allowed($pdo, $citDeadRow));

$_SESSION['user_id'] = $uids['viewer'];
test_ok('viewer sieht gesperrte Objekte', privacy_event_allowed($pdo, $evLive)
    && privacy_note_allowed($pdo, $noteLive, $lenaId)
    && privacy_media_allowed($pdo, $medLive, $lenaId)
    && privacy_citation_allowed($pdo, $citLiveRow)
    && !privacy_media_file_restricted('lena.png'));

echo "== Oeffentliche Lese-Links ==\n";
share_ensure_schema();
$token = bin2hex(random_bytes(32));
$pdo->prepare("INSERT INTO share_links (token_hash, label, expires_at, created_by) VALUES (?, 'Test', ?, ?)")
    ->execute([share_token_hash($token), date('Y-m-d H:i:s', time() + 3600), $uids['admin']]);
$sid = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO share_links (token_hash, label, expires_at, revoked_at, created_by) VALUES ('" . hash('sha256', str_repeat('b', 64)) . "', 'Revoked', '" . date('Y-m-d H:i:s', time() + 3600) . "', NOW(), $uids[admin])");
$revokedToken = str_repeat('b', 64);
$pdo->exec("INSERT INTO share_links (token_hash, label, expires_at, created_by) VALUES ('" . hash('sha256', str_repeat('c', 64)) . "', 'Expired', '" . date('Y-m-d H:i:s', time() - 60) . "', $uids[admin])");
$expiredToken = str_repeat('c', 64);

$_SESSION = [];
$_COOKIE['gramps_share'] = $token;
$link = share_link_current(true);
test_ok('Gueltiger Link wird erkannt', $link !== null && (int)$link['id'] === $sid);
test_ok('Link zaehlt als anonymer Freigabe-Besucher', is_share_visitor() && is_privacy_restricted());

$_SERVER['SCRIPT_NAME'] = '/person.php';
test_ok('Lese-Link darf person.php oeffnen', share_script_allowed());
$_SERVER['SCRIPT_NAME'] = '/admin.php';
test_ok('Lese-Link darf admin.php nicht oeffnen', !share_script_allowed());
$_SERVER['SCRIPT_NAME'] = '/exportxml.php';
test_ok('Lese-Link darf Export nicht oeffnen', !share_script_allowed());

$_COOKIE['gramps_share'] = $revokedToken;
share_link_current(true);
test_ok('Widerrufener Link wird abgelehnt', share_link_current(false) === null || (int)share_link_current(false)['id'] !== $sid);
test_ok('Widerrufener Link ist kein gueltiger Besucher', !is_share_visitor());

$_COOKIE['gramps_share'] = $expiredToken;
share_link_current(true);
test_ok('Abgelaufener Link wird abgelehnt', share_link_current(false) === null);

$_COOKIE['gramps_share'] = $token;
share_link_current(true);
$pdo->prepare('UPDATE share_links SET revoked_at = NOW() WHERE id = ?')->execute([$sid]);
share_link_current(true);
test_ok('Nach Widerruf wird auch der zuvor gueltige Link abgelehnt', share_link_current(false) === null);

test_finish();
