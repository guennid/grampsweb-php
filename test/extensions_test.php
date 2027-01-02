<?php
/**
 * Automatisierter Test fuer die Erweiterungen 2-10:
 * Datenqualitaet, DNA-Chromosomen/Cluster, verschluesselte Backups + Restore,
 * E-Mail-Warteschlange, 2FA/Sitzungen, Forschungsplaner, GPKG/GEDCOM-Export,
 * Karte (Bewegungen/Zeitachse/Heatmap/Ortshierarchie/GeoJSON) und Medien-OCR.
 *
 * Aufruf: php test/extensions_test.php
 */
declare(strict_types=1);

require __DIR__ . '/test_lib.php';

$dbName = test_temp_db_name('grampsweb_ext_test');
$mediaDir = test_temp_dir('grampsweb_ext_media');
$backupDir = test_temp_dir('grampsweb_ext_backups');
$cacheDir = test_temp_dir('grampsweb_ext_cache');
$logDir = test_temp_dir('grampsweb_ext_logs');
putenv('GRAMPS_TEST_DB_NAME=' . $dbName);
putenv('GRAMPS_TEST_MEDIA_DIR=' . $mediaDir);
putenv('GRAMPS_BACKUP_DIR=' . $backupDir);
putenv('GRAMPS_CACHE_DIR=' . $cacheDir);
putenv('GRAMPS_LOG_DIR=' . $logDir);

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/detail_helpers.php';
require_once __DIR__ . '/../includes/search_lib.php';
require_once __DIR__ . '/../includes/dna_lib.php';
require_once __DIR__ . '/../includes/quality_lib.php';
require_once __DIR__ . '/../includes/security_lib.php';
require_once __DIR__ . '/../includes/mail_lib.php';
require_once __DIR__ . '/../includes/tasks_lib.php';
require_once __DIR__ . '/../includes/ocr_lib.php';
require_once __DIR__ . '/../includes/map_lib.php';
require_once __DIR__ . '/../includes/backup_lib.php';
require_once __DIR__ . '/../includes/gpkg_export.php';
require_once __DIR__ . '/../includes/merge_lib.php';

start_session();
$pdo = test_create_temp_db($dbName);
test_load_schema($pdo);

// Module/Tabellen anlegen
dna_ensure_schema($pdo);
security_ensure_schema($pdo);
mail_ensure_schema($pdo);
tasks_ensure_schema($pdo);
media_ensure_ocr_schema($pdo);

// Testbenutzer
$users = [];
foreach ([
    ['admin', 'admin', 'admin@example.test'],
    ['editor', 'editor', 'editor@example.test'],
    ['viewer', 'viewer', 'viewer@example.test'],
    ['guest', 'guest', ''],
] as [$uname, $role, $email]) {
    $st = $pdo->prepare('INSERT INTO users (username, password_hash, display_name, email, role, must_change_password)
                         VALUES (?, ?, ?, ?, ?, 0)');
    $st->execute([$uname, password_hash('TestPass!2345', PASSWORD_DEFAULT), ucfirst($role), $email !== '' ? $email : null, $role]);
    $users[$role] = (int)$pdo->lastInsertId();
}
$_SESSION['user_id'] = $users['editor'];
test_ok('Testbenutzer mit E-Mail angelegt', count($users) === 4 && is_editor() && !is_privacy_restricted());

echo "== Datenqualitaetszentrum ==\n";
$stP = $pdo->prepare('INSERT INTO people (gramps_id, given_name, surname, sex, birth_date, birth_date_raw, death_date, birth_place, death_place)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
$personIds = [];
$peopleSeed = [
    ['Q1', 'Ohne', 'Geburt', 'U', null, null, null, '', ''],
    ['Q2', 'Alt', 'OhneTod', 'M', '1800-01-01', null, null, 'Berlin', ''],
    ['Q3', 'Falsch', 'Datum', 'F', '1950-01-01', null, '1940-01-01', '', ''],
    ['Q4', 'Ohne', 'Quelle', 'U', '1900-01-01', null, '1970-01-01', '', ''],
    ['DUP-A1', 'Ida', 'Dupid', 'F', '1900-01-01', null, '1980-01-01', 'Berlin', 'Berlin'],
    ['DUP-A2', 'Ida', 'Dupid', 'F', '1900-01-01', null, '1980-01-01', 'Berlin', 'Berlin'],
    ['DUP-B1', 'Lena', 'Duplik', 'F', '1910-01-01', null, '1990-01-01', 'Hamburg', 'Hamburg'],
    ['DUP-B2', 'Lena', 'Duplik', 'F', '1910-01-01', null, '1991-01-01', 'Bremen', 'Kiel'],
    ['DUP-C1', 'Paul', 'Dupmos', 'M', '1920-02-02', null, '2000-01-01', 'Wien', 'Wien'],
    ['DUP-C2', 'Paul', 'Dupmos', 'M', '1922-03-03', null, '2002-02-02', 'Graz', 'Linz'],
];
foreach ($peopleSeed as $row) {
    $stP->execute($row);
    $personIds[$row[0]] = (int)$pdo->lastInsertId();
}
people_ensure_name_key($pdo);

$pdo->exec("INSERT INTO places (gramps_id, name, place_type, latitude, longitude) VALUES ('QP1', 'Testort ohne Koordinaten', 'City', NULL, NULL)");
$pdo->exec("INSERT INTO media (gramps_id, title, file_name) VALUES ('QM1', 'Fehlende Datei', 'fehlt.jpg')");
$pdo->exec("INSERT INTO events (gramps_id, event_type, description, date_val) VALUES ('QE1', 'Birth', 'Zukunft', '2999-01-01')");
$famSt = $pdo->prepare('INSERT INTO families (gramps_id, husband_id, wife_id) VALUES (?, ?, ?)');
$famSt->execute(['QF1', $personIds['Q4'], $personIds['Q4']]);
$pdo->exec("INSERT INTO tags (gramps_id, name) VALUES ('QT1', 'Qualitaet')");
$tagId = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO tag_links (tag_id, ref_type, ref_id) VALUES ($tagId, 'person', 999999)");

$checks = quality_checks($pdo, 50);
$needChecks = [
    'people_no_birth', 'people_old_no_death', 'people_death_before_birth', 'people_no_source',
    'places_no_coords', 'media_missing_files', 'events_future', 'self_relations',
    'orphan_links', 'duplicates_identical', 'duplicates_likely', 'duplicates_possible', 'derived_issues',
];
$allKeys = true;
foreach ($needChecks as $k) { if (!isset($checks[$k])) { $allKeys = false; } }
test_ok('Qualitaetspruefungen liefern alle Kategorien', $allKeys, implode(',', array_keys($checks)));
test_ok('Fehlendes Geburtsdatum erkannt', (int)($checks['people_no_birth']['count'] ?? 0) >= 1);
test_ok('Unplausibles Alter ohne Tod erkannt', (int)($checks['people_old_no_death']['count'] ?? 0) >= 1);
test_ok('Sterbedatum vor Geburtsdatum erkannt', (int)($checks['people_death_before_birth']['count'] ?? 0) >= 1);
test_ok('Person ohne Quelle erkannt', (int)($checks['people_no_source']['count'] ?? 0) >= 1);
test_ok('Ort ohne Koordinaten erkannt', (int)($checks['places_no_coords']['count'] ?? 0) >= 1);
test_ok('Medium mit fehlender Datei erkannt', (int)($checks['media_missing_files']['count'] ?? 0) >= 1);
test_ok('Ereignis in der Zukunft erkannt', (int)($checks['events_future']['count'] ?? 0) >= 1);
test_ok('Selbstbeziehung in Familie erkannt', (int)($checks['self_relations']['count'] ?? 0) >= 1);
test_ok('Verwaiste Verknuepfung erkannt', (int)($checks['orphan_links']['count'] ?? 0) >= 1);
test_ok('Dubletten nach Kategorie identisch erkannt', (int)($checks['duplicates_identical']['count'] ?? 0) >= 1,
    json_encode($checks['duplicates_identical']['items'] ?? []));
test_ok('Dubletten nach Kategorie wahrscheinlich erkannt', (int)($checks['duplicates_likely']['count'] ?? 0) >= 1,
    json_encode($checks['duplicates_likely']['items'] ?? []));
test_ok('Dubletten nach Kategorie moeglich erkannt', (int)($checks['duplicates_possible']['count'] ?? 0) >= 1,
    json_encode($checks['duplicates_possible']['items'] ?? []));
$itemsNoCoord = $checks['places_no_coords']['items'] ?? [];
test_ok('Qualitaetsbefund enthaelt Korrektur-/Detail-Link',
    isset($itemsNoCoord[0]) && strpos((string)$itemsNoCoord[0]['url'], 'place.php?id=') === 0
    && strpos((string)$itemsNoCoord[0]['edit'], 'edit.php?type=places&id=') === 0);
$csvQ = quality_export_csv($pdo, 'places_no_coords');
test_ok('Qualitaets-CSV enthaelt Filter und Befund', strpos($csvQ, 'places_no_coords') !== false
    && strpos($csvQ, 'Testort ohne Koordinaten') !== false);
$qualityPhp = (string)file_get_contents(__DIR__ . '/../quality.php');
test_ok('Qualitaetsseite bietet Filter, Export und Login-Schutz',
    strpos($qualityPhp, 'require_login()') !== false && strpos($qualityPhp, 'export=csv') !== false
    && strpos($qualityPhp, "name=\"check\"") !== false
    && strpos($qualityPhp, 'quality_checks_cached') !== false);
$orphanDetailUrl = '';
foreach ((array)($checks['orphan_links']['items'] ?? []) as $oi) {
    if (strpos((string)($oi['url'] ?? ''), 'quality_orphans.php?table=') === 0) {
        $orphanDetailUrl = (string)$oi['url'];
        break;
    }
}
test_ok('Verwaiste Verknuepfungen verlinken auf Detailansicht', $orphanDetailUrl !== '',
    json_encode($checks['orphan_links']['items'] ?? []));
$orphanDetail = quality_orphan_detail($pdo, 'tag_links', 'person', 1, 100);
test_ok('Detailansicht liefert konkrete verwaiste Zeilen',
    !empty($orphanDetail['ok']) && (int)$orphanDetail['count'] >= 1
    && count($orphanDetail['rows']) >= 1
    && (int)($orphanDetail['rows'][0]['ref_id'] ?? 0) === 999999
    && in_array('ref_type', $orphanDetail['columns'], true));
$orphanBad1 = quality_orphan_detail($pdo, 'tag_links', 'quatsch');
$orphanBad2 = quality_orphan_detail($pdo, 'users; DROP TABLE people', 'x');
test_ok('Detailansicht lehnt unbekannte Gruppen und ungueltige Tabellen ab',
    empty($orphanBad1['ok']) && empty($orphanBad2['ok']));
$qualityOrphansPhp = (string)file_get_contents(__DIR__ . '/../quality_orphans.php');
test_ok('Detailseite ist geschuetzt und seitenweise',
    strpos($qualityOrphansPhp, 'require_login()') !== false
    && strpos($qualityOrphansPhp, 'quality_orphan_detail') !== false
    && strpos($qualityOrphansPhp, 'common.page_of') !== false);
$headerPhpQ = (string)file_get_contents(__DIR__ . '/../includes/header.php');
$qualityLibPhpQ = (string)file_get_contents(__DIR__ . '/../includes/quality_lib.php');
test_ok('Dublettenzentrale nicht im Hauptmenue/Button, aber ueber Dublettenbefunde erreichbar',
    strpos($headerPhpQ, "['duplicates.php'") === false
    && strpos($qualityPhp, 'href="duplicates.php"') === false
    && strpos($qualityLibPhpQ, "duplicates.php?type=") !== false
    && strpos((string)file_get_contents(__DIR__ . '/../duplicates.php'), 'quality.php') !== false);
$qualityCached = quality_checks_cached($pdo, 100);
test_ok('Qualitaetspruefungen sind cachebar und liefern alle Kategorien',
    isset($qualityCached['orphan_links'], $qualityCached['duplicates_likely'])
    && count($qualityCached) === count($checks));

echo "== DNA-Chromosomenbrowser und Match-Cluster ==\n";
$dnaTables = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'dna_segments'")->fetchColumn();
test_ok('Tabelle dna_segments vorhanden', (int)$dnaTables === 1);
$dtt = dna_test_save($pdo, null, [
    'name' => 'T1', 'provider' => 'ancestry', 'test_type' => 'autosomal',
    'person_id' => '', 'kit_id' => 'K1', 'test_date' => '', 'result_url' => '', 'notes' => '',
], $users['editor']);
$dnaTestId = (int)$dtt['id'];
$dm1 = dna_match_save($pdo, null, [
    'test_id' => (string)$dnaTestId, 'name' => 'Anna Müller', 'person_id' => '',
    'shared_cm' => '120', 'longest_cm' => '60', 'segments' => '', 'relationship' => '',
    'match_url' => '', 'notes' => '',
], $users['editor']);
$dm2 = dna_match_save($pdo, null, [
    'test_id' => (string)$dnaTestId, 'name' => 'Bert Müller', 'person_id' => '',
    'shared_cm' => '80', 'longest_cm' => '40', 'segments' => '', 'relationship' => '',
    'match_url' => '', 'notes' => '',
], $users['editor']);
$m1 = (int)$dm1['id'];
$m2 = (int)$dm2['id'];
$seg1 = dna_segment_add($pdo, $m1, ['chromosome' => '1', 'start_pos' => '1000000', 'end_pos' => '5000000', 'cm' => '25,5', 'notes' => 'Block A']);
$seg2 = dna_segment_add($pdo, $m2, ['chromosome' => '1', 'start_pos' => '2000000', 'end_pos' => '6000000', 'cm' => '20', 'notes' => 'Block B']);
$seg3 = dna_segment_add($pdo, $m1, ['chromosome' => 'X', 'start_pos' => '1000', 'end_pos' => '9000', 'cm' => '', 'notes' => '']);
test_ok('DNA-Segmente speichern (inkl. Dezimalkomma)', $seg1['errors'] === [] && $seg1['id'] > 0
    && $seg2['errors'] === [] && $seg3['errors'] === []);
$segBad = dna_segment_add($pdo, $m1, ['chromosome' => '99', 'start_pos' => '500', 'end_pos' => '100', 'cm' => 'abc', 'notes' => '']);
test_ok('Ungueltiges DNA-Segment wird abgelehnt', count($segBad['errors']) === 3);
$byChr = dna_chromosome_data($pdo, $dnaTestId, '1');
test_ok('Chromosomenfilter liefert nur Chr 1', isset($byChr['1']) && count($byChr['1']) === 2 && !isset($byChr['X']));
test_ok('Chromosomenfilter Chr X liefert ein Segment',
    count(dna_chromosome_data($pdo, $dnaTestId, 'X')['X'] ?? []) === 1);
$clusters = dna_match_clusters($pdo, $dnaTestId);
test_ok('Match-Cluster nach Nachname gruppiert', count($clusters) === 1
    && $clusters[0]['type'] === 'name' && $clusters[0]['count'] === 2
    && strpos((string)$clusters[0]['label'], 'Müller') !== false && $clusters[0]['total_cm'] >= 199.9);
$shared = dna_shared_matches($pdo, $m1);
test_ok('Gemeinsame Matches ueber Cluster und Segment', count($shared) === 1 && (int)$shared[0]['id'] === $m2
    && count($shared[0]['reasons']) >= 2);
$segCsv = dna_segments_csv($pdo, $dnaTestId, '1');
test_ok('DNA-Segment-CSV enthaelt Kopf und Werte', strpos($segCsv, 'test;match;chromosome') !== false
    && strpos($segCsv, 'Anna Müller') !== false && strpos($segCsv, '25,5') !== false);
$clCsv = dna_clusters_csv($pdo, $dnaTestId);
test_ok('DNA-Cluster-CSV enthaelt Cluster', strpos($clCsv, 'cluster;type') !== false
    && strpos($clCsv, 'Müller') !== false);
test_ok('DNA-Segment loeschen entfernt nur eigenes Segment',
    dna_segment_delete($pdo, (int)$seg3['id'], $m1) === true
    && dna_segment_delete($pdo, (int)$seg3['id'], $m1) === false);
$dnaChrPhp = (string)file_get_contents(__DIR__ . '/../dna_chromosomes.php');
$dnaEditPhp = (string)file_get_contents(__DIR__ . '/../dna_match_edit.php');
test_ok('DNA-Chromosomenseite hat Filter, CSV-Export und Cluster',
    strpos($dnaChrPhp, 'name="chromosome"') !== false && strpos($dnaChrPhp, 'export=segments') !== false
    && strpos($dnaChrPhp, 'export=clusters') !== false && strpos($dnaChrPhp, 'dna-chrom-track') !== false);
test_ok('DNA-Matchseite bearbeitet Segmente und zeigt gemeinsame Matches',
    strpos($dnaEditPhp, 'add_segment') !== false && strpos($dnaEditPhp, 'delete_segment') !== false
    && strpos($dnaEditPhp, 'sharedMatches') !== false);
test_ok('DNA-Tabliste enthaelt Chromosomen-Tab', strpos(dna_tabs_html('tests'), 'dna_chromosomes.php') !== false);

echo "== Forschungsplaner (Aufgaben) ==\n";
$taskDue = date('Y-m-d', time() + 2 * 86400);
$tr = tasks_save($pdo, null, [
    'title' => 'Kirchenbuch prüfen', 'description' => 'Ort und Jahr prüfen',
    'status' => 'open', 'priority' => 'high', 'object_type' => 'people',
    'object_id' => (string)$personIds['Q1'], 'due_date' => $taskDue,
], $users['editor']);
$taskId = (int)$tr['id'];
test_ok('Aufgabe mit Prioritaet und Frist anlegen', $tr['errors'] === [] && $taskId > 0);
$trBad = tasks_save($pdo, null, ['title' => '   ', 'priority' => 'x'], $users['editor']);
test_ok('Aufgabe ohne Titel wird abgelehnt', $trBad['errors'] !== []);
$rowTask = test_row($pdo, 'SELECT * FROM tasks WHERE id = ?', [$taskId]);
test_ok('Aufgabenfelder gespeichert', $rowTask !== null && $rowTask['priority'] === 'high'
    && $rowTask['due_date'] === $taskDue && $rowTask['object_type'] === 'people'
    && (int)$rowTask['object_id'] === $personIds['Q1']);
$flt = tasks_filters_from_array(['priority' => 'high', 'due' => 'soon', 'q' => 'Kirchenbuch', 'view' => 'calendar', 'month' => date('Y-m')]);
$foundTasks = tasks_fetch($pdo, $flt);
test_ok('Aufgabenfilter (Prioritaet, bald faellig, Suche)', count($foundTasks) === 1 && (int)$foundTasks[0]['id'] === $taskId);
$fltOver = tasks_filters_from_array(['due' => 'overdue']);
test_ok('Filter ueberfaellig ohne Treffer', count(tasks_fetch($pdo, $fltOver)) === 0);
$cal = tasks_calendar_month($pdo, (int)date('Y'), (int)date('n'), ['priority' => 'high']);
test_ok('Aufgabenkalender enthaelt Aufgabe am Faelligkeitstag',
    isset($cal['by_day'][$taskDue]) && count($cal['by_day'][$taskDue]) === 1
    && $cal['days_in_month'] >= 28 && $cal['first_weekday'] >= 1 && $cal['first_weekday'] <= 7);
$trUp = tasks_save($pdo, $taskId, [
    'title' => 'Kirchenbuch prüfen (erledigt)', 'description' => '', 'status' => 'done',
    'priority' => 'low', 'object_type' => '', 'object_id' => '', 'due_date' => '',
], $users['editor']);
$rowTask2 = test_row($pdo, 'SELECT * FROM tasks WHERE id = ?', [$taskId]);
test_ok('Aufgabe aktualisieren (Status, Prioritaet, Frist)', $trUp['errors'] === [] && $rowTask2 !== null
    && $rowTask2['status'] === 'done' && $rowTask2['priority'] === 'low' && $rowTask2['due_date'] === null);
test_ok('Aufgaben-Prioritaeten und Status vorhanden', count(tasks_priorities()) === 3 && count(tasks_statuses()) === 3);
$tasksPhp = (string)file_get_contents(__DIR__ . '/../tasks.php');
test_ok('Aufgabenseite hat Filter, Kalender und Bearbeiten',
    strpos($tasksPhp, 'name="priority"') !== false && strpos($tasksPhp, "'view' => 'calendar'") !== false
    && strpos($tasksPhp, 'tasks_calendar_month') !== false && strpos($tasksPhp, 'name="action" value="update"') !== false
    && strpos($tasksPhp, 'task-calendar') !== false);

echo "== 2FA, Sitzungen und Login-Historie ==\n";
$secret = security_base32_encode('12345678901234567890');
test_ok('Base32-Kodierung', $secret === 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'
    && security_base32_decode($secret) === '12345678901234567890');
test_ok('TOTP RFC-6238-Testvektor (8 Stellen)', security_totp_code($secret, 1, 8) === '94287082');
$liveSecret = security_totp_secret();
$liveCode = security_totp_code($liveSecret);
test_ok('TOTP-Code verifizieren und falschen Code ablehnen',
    security_totp_verify($liveSecret, $liveCode) === true && security_totp_verify($liveSecret, '000000') === false || $liveCode === '000000');
test_ok('otpauth-URI enthaelt Secret und Aussteller', strpos(security_totp_uri('editor', $liveSecret, 'Gramps Web'), 'otpauth://totp/') === 0
    && strpos(security_totp_uri('editor', $liveSecret, 'Gramps Web'), rawurlencode($liveSecret)) !== false);
$recCodes = security_recovery_codes_generate();
$recStore = security_recovery_store($recCodes);
$pdo->prepare('UPDATE users SET totp_recovery = ?, totp_enabled = 1, totp_secret = ? WHERE id = ?')
    ->execute([$recStore, $liveSecret, $users['editor']]);
test_ok('Wiederherstellungscodes erzeugen und speichern', count($recCodes) === 8
    && preg_match('/^[A-F0-9]{4}-[A-F0-9]{4}$/', $recCodes[0]) === 1);
test_ok('Wiederherstellungscode einmalig konsumierbar',
    security_recovery_consume($pdo, $users['editor'], $recCodes[0]) === true
    && security_recovery_consume($pdo, $users['editor'], $recCodes[0]) === false
    && security_recovery_consume($pdo, $users['editor'], 'AAAA-BBBB') === false);

$tok1 = security_session_start($pdo, $users['editor'], '127.0.0.1', 'TestBrowser/1.0');
$tok2 = security_session_start($pdo, $users['editor'], '127.0.0.2', 'TestBrowser/2.0');
test_ok('Sitzung starten und validieren', $tok1 !== $tok2 && security_session_valid($pdo, $users['editor'], $tok1) === true);
$sessions = security_user_sessions($pdo, $users['editor']);
test_ok('Aktive Sitzungen auflisten', count($sessions) >= 2);
$sid1 = 0;
foreach ($sessions as $s) { if ($s['ip'] === '127.0.0.1') { $sid1 = (int)$s['id']; } }
test_ok('Einzelne Sitzung widerrufen', $sid1 > 0 && security_session_revoke_id($pdo, $sid1, $users['editor']) === true
    && security_session_valid($pdo, $users['editor'], $tok1) === false
    && security_session_valid($pdo, $users['editor'], $tok2) === true);
$revoked = security_sessions_revoke_all($pdo, $users['editor'], $tok2);
test_ok('Alle anderen Sitzungen widerrufen und aktuelle behalten', $revoked >= 0
    && security_session_valid($pdo, $users['editor'], $tok2) === true);
security_session_revoke_token($pdo, $tok2);
test_ok('Sitzung per Token widerrufen (Logout)', security_session_valid($pdo, $users['editor'], $tok2) === false);
security_record_login($pdo, $users['editor'], 'editor', true);
security_record_login($pdo, $users['editor'], 'editor', false);
$hist = security_login_history($pdo, $users['editor'], 10);
test_ok('Login-Historie speichert Erfolg und Fehler', count($hist) >= 2
    && (int)$hist[0]['success'] === 0 && (int)$hist[1]['success'] === 1);
$loginSrc = (string)file_get_contents(__DIR__ . '/../login.php');
$secSrc = (string)file_get_contents(__DIR__ . '/../security.php');
$hdrSrc = (string)file_get_contents(__DIR__ . '/../includes/header.php');
test_ok('Login-Seite unterstuetzt 2FA und Passwort-vergessen',
    strpos($loginSrc, 'verify_2fa') !== false && strpos($loginSrc, 'forgot_password.php') !== false
    && strpos($loginSrc, 'security_record_login') !== false && strpos($loginSrc, 'security_session_start') !== false);
test_ok('Sicherheitsseite verwaltet 2FA, Sitzungen und Historie',
    strpos($secSrc, 'enable_2fa') !== false && strpos($secSrc, 'revoke_session') !== false
    && strpos($secSrc, 'security_login_history') !== false && strpos($secSrc, 'totp_secret') !== false);
test_ok('Kopfzeile verlinkt Kontosicherheit', strpos($hdrSrc, 'security.php') !== false);

echo "== E-Mail, Warteschlange und Benachrichtigungen ==\n";
setting_set('mail_enabled', '0');
setting_set('smtp_host', '');
setting_set('mail_from', '');
$cfg0 = mail_config();
test_ok('E-Mail-Standard deaktiviert', $cfg0['enabled'] === false);
test_ok('Ungueltige Empfaenger werden abgelehnt', mail_queue_add($pdo, 'kein-mail', 'Test', 'Body') === 0);
$qid = mail_queue_add($pdo, 'empfaenger@example.test', 'Betreff', 'Inhalt mit Umlaut äöü', 'unit');
test_ok('E-Mail in Warteschlange einreihen', $qid > 0);
$qList = mail_queue_list($pdo, 50);
test_ok('Warteschlange listet neue E-Mail', count($qList) >= 1 && (int)$qList[0]['id'] === $qid
    && $qList[0]['status'] === 'queued' && (int)$qList[0]['attempts'] === 0);
$qRes = mail_process_queue($pdo, 5);
test_ok('Deaktivierter Versand liefert Hinweis', $qRes['sent'] === 0 && $qRes['error'] !== '');
$sendDisabled = mail_smtp_send($cfg0, 'empfaenger@example.test', 'Betreff', 'Text');
test_ok('SMTP-Versand ohne Aktivierung abgelehnt', empty($sendDisabled['ok']) && $sendDisabled['error'] !== '');

// Passwort-Reset
$resetTok = password_reset_create($pdo, $users['viewer']);
test_ok('Passwort-Reset-Token anlegen und finden', strlen($resetTok) === 64
    && password_reset_find($pdo, $users['viewer'], $resetTok) !== null
    && password_reset_find($pdo, $users['viewer'], str_repeat('0', 64)) === null);
$resetUser = test_row($pdo, 'SELECT * FROM users WHERE id = ?', [$users['viewer']]);
test_ok('Passwort-Reset-E-Mail wird eingereiht', mail_send_password_reset($pdo, $resetUser, $resetTok) === true
    && test_count($pdo, 'mail_queue', "kind = 'password_reset'") >= 1);
$resetOk = password_reset_consume($pdo, $users['viewer'], $resetTok, password_hash('NeuesPasswort!2345', PASSWORD_DEFAULT));
$rowViewer = test_row($pdo, 'SELECT password_hash FROM users WHERE id = ?', [$users['viewer']]);
test_ok('Passwort-Reset einloesen (Token einmalig)', $resetOk === true
    && password_verify('NeuesPasswort!2345', (string)($rowViewer['password_hash'] ?? ''))
    && password_reset_consume($pdo, $users['viewer'], $resetTok, 'x') === false);
test_ok('Passwort-vergessen- und Reset-Seiten vorhanden (CSRF, Policyn)',
    strpos((string)file_get_contents(__DIR__ . '/../forgot_password.php'), 'csrf_check()') !== false
    && strpos((string)file_get_contents(__DIR__ . '/../reset_password.php'), 'password_reset_consume') !== false);

// Benachrichtigungen mit aktivierter Mail-Konfiguration (nur Queue, kein SMTP-Versand)
setting_set('mail_enabled', '1');
setting_set('smtp_host', '127.0.0.1');
setting_set('smtp_port', '1');
setting_set('mail_from', 'noreply@example.test');
$notified = mail_notify_admins($pdo, 'Admin-Hinweis', 'Inhalt', 'unit_admin');
test_ok('Admin-Benachrichtigung wird eingereiht', $notified === 1
    && test_count($pdo, 'mail_queue', "kind = 'unit_admin' AND to_email = 'admin@example.test'") === 1);
$remTask = tasks_save($pdo, null, [
    'title' => 'Erinnerungstest', 'description' => 'Bitte prüfen', 'status' => 'open',
    'priority' => 'normal', 'object_type' => '', 'object_id' => '',
    'due_date' => date('Y-m-d'),
], $users['editor']);
$remCount = tasks_send_reminders($pdo, 3);
$remCount2 = tasks_send_reminders($pdo, 3);
test_ok('Aufgaben-Erinnerung wird einmalig eingereiht', $remCount >= 1 && $remCount2 === 0
    && test_count($pdo, 'mail_queue', "kind = 'task_reminder'") >= 1);
setting_set('mail_enabled', '0');
$mailPage = (string)file_get_contents(__DIR__ . '/../includes/mail_page.php');
$adminSrc = (string)file_get_contents(__DIR__ . '/../admin.php');
test_ok('Admin-Seite enthaelt E-Mail-Einstellungen und Warteschlange',
    strpos($adminSrc, "'mail'") !== false && strpos($adminSrc, 'mail_page.php') !== false
    && strpos($mailPage, 'name="smtp_host"') !== false && strpos($mailPage, 'mail_requeue') !== false
    && strpos($mailPage, 'name="task_reminders"') !== false);
$regSrc = (string)file_get_contents(__DIR__ . '/../register.php');
test_ok('Registrierung benachrichtigt Admins und Nutzer', strpos($regSrc, 'mail_notify_admins') !== false
    && strpos($regSrc, 'name="email"') !== false && strpos($regSrc, 'register_user_body') !== false);

echo "== Medien-OCR und Volltextsuche ==\n";
$ocrCols = [];
foreach ($pdo->query('SHOW COLUMNS FROM media')->fetchAll() as $c) { $ocrCols[(string)$c['Field']] = true; }
test_ok('OCR-Spalten in media vorhanden', isset($ocrCols['ocr_text'], $ocrCols['ocr_status'], $ocrCols['ocr_updated_at'], $ocrCols['ocr_error']));
file_put_contents($mediaDir . DIRECTORY_SEPARATOR . 'scan.jpg', "Bilddaten-Original");
$pdo->exec("INSERT INTO media (gramps_id, title, description, file_name, mime_type) VALUES ('OM1', 'Taufeintrag Müller', 'Scan', 'scan.jpg', 'image/jpeg')");
$ocrMediaId = (int)$pdo->lastInsertId();
ocr_save_text($pdo, $ocrMediaId, 'Taufeintrag Hans Mueller 1890 in Berlin', 'manual');
$ocrRow = test_row($pdo, 'SELECT * FROM media WHERE id = ?', [$ocrMediaId]);
test_ok('Manueller OCR-Text wird gespeichert', ($ocrRow['ocr_text'] ?? '') === 'Taufeintrag Hans Mueller 1890 in Berlin'
    && ($ocrRow['ocr_status'] ?? '') === 'manual' && ($ocrRow['ocr_error'] ?? null) === null);
$searchRes = search_run($pdo, search_filters_from_array(['q' => 'Taufeintrag', 'type' => 'media']), 10, 1, true);
$mediaHits = 0;
foreach ($searchRes['groups'] as $g) {
    if ($g['type'] === 'media') { $mediaHits = count($g['items']); }
}
test_ok('Volltextsuche findet Medium ueber OCR-Text', $mediaHits >= 1 && $searchRes['total'] >= 1,
    json_encode($searchRes['groups']));
$galleryHtml = dt_media_gallery([$ocrRow], 'ocr-test');
test_ok('Galerie zeigt OCR-Auszug', strpos($galleryHtml, 'Taufeintrag Hans Mueller') !== false);
ocr_mark_failed($pdo, $ocrMediaId, 'Testfehler');
$ocrFailRow = test_row($pdo, 'SELECT ocr_status, ocr_error, ocr_text FROM media WHERE id = ?', [$ocrMediaId]);
test_ok('Fehlgeschlagener OCR-Lauf wird markiert (Text bleibt)', $ocrFailRow['ocr_status'] === 'failed'
    && $ocrFailRow['ocr_error'] === 'Testfehler' && $ocrFailRow['ocr_text'] !== null);
$ocrMiss = ocr_run_media($pdo, 999999);
test_ok('OCR fuer unbekanntes Medium liefert Fehler', empty($ocrMiss['ok']) && $ocrMiss['error'] !== '');
ocr_save_text($pdo, $ocrMediaId, 'Taufeintrag Hans Mueller 1890 in Berlin', 'manual');
$mediaPhp = (string)file_get_contents(__DIR__ . '/../media.php');
$searchLibPhp = (string)file_get_contents(__DIR__ . '/../includes/search_lib.php');
$ocrCliPhp = (string)file_get_contents(__DIR__ . '/../ocr_media.php');
test_ok('Medienseite bietet OCR-Aktionen und Anzeige', strpos($mediaPhp, 'ocr_run') !== false
    && strpos($mediaPhp, 'ocr_save') !== false && strpos($mediaPhp, 'ocr_text') !== false);
test_ok('Suche beruecksichtigt ocr_text', strpos($searchLibPhp, "'m.ocr_text'") !== false);
test_ok('OCR-CLI ist nur fuer CLI zugelassen', strpos($ocrCliPhp, "PHP_SAPI !== 'cli'") !== false
    && strpos($ocrCliPhp, 'ocr_run_media') !== false);

echo "== Karte: Migration, Zeitachse, Heatmap, Hierarchie, GeoJSON ==\n";
$placeIns = $pdo->prepare('INSERT INTO places (gramps_id, name, place_type, latitude, longitude, parent_id) VALUES (?, ?, ?, ?, ?, ?)');
$placeIns->execute(['MP1', 'Berlin', 'City', 52.520000, 13.405000, null]);
$mp1 = (int)$pdo->lastInsertId();
$placeIns->execute(['MP2', 'München', 'City', 48.137000, 11.575000, null]);
$mp2 = (int)$pdo->lastInsertId();
$placeIns->execute(['MP3', 'Dorf bei Berlin', 'Village', 52.600000, 13.500000, $mp1]);
$mp3 = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO people (gramps_id, given_name, surname, sex, birth_date, death_date) VALUES (?, ?, ?, ?, ?, ?)')
    ->execute(['MAP-K', 'Karl', 'Reise', 'M', '1900-01-01', '1970-01-01']);
$mapPerson = (int)$pdo->lastInsertId();
$evIns = $pdo->prepare('INSERT INTO events (gramps_id, event_type, description, date_val, place_id) VALUES (?, ?, ?, ?, ?)');
$evIns->execute(['ME1', 'Birth', 'Geburt', '1900-01-01', $mp1]);
$me1 = (int)$pdo->lastInsertId();
$evIns->execute(['ME2', 'Marriage', 'Heirat', '1925-05-05', $mp2]);
$me2 = (int)$pdo->lastInsertId();
$evIns->execute(['ME3', 'Death', 'Tod', '1970-01-01', $mp1]);
$me3 = (int)$pdo->lastInsertId();
$partSt = $pdo->prepare("INSERT INTO event_participants (event_id, person_id, role) VALUES (?, ?, 'Primary')");
foreach ([$me1, $me2, $me3] as $eid) { $partSt->execute([$eid, $mapPerson]); }
$mapData = map_build_data($pdo, map_filters_from_request([]));
test_ok('Kartendaten enthalten Bewegungen als Linien', count($mapData['movements'] ?? []) >= 2
    && (int)($mapData['counts']['movements'] ?? 0) >= 2
    && $mapData['movements'][0]['person_name'] === 'Karl Reise'
    && $mapData['movements'][0]['from_lat'] !== $mapData['movements'][0]['to_lat']);
test_ok('Kartendaten enthalten Jahresbereich und Heatmap',
    $mapData['year_min'] === 1900 && $mapData['year_max'] === 1970
    && count($mapData['heat'] ?? []) >= 2 && (int)($mapData['heat'][0]['count'] ?? 0) >= 2);
$tree = map_place_hierarchy($pdo);
$foundBerlin = null;
foreach ($tree as $node) { if ($node['gramps_id'] === 'MP1') { $foundBerlin = $node; } }
test_ok('Ortshierarchie bildet Eltern-Kind-Beziehung ab', $foundBerlin !== null
    && count($foundBerlin['children']) === 1 && $foundBerlin['children'][0]['gramps_id'] === 'MP3');
$geo = map_build_geojson($pdo, map_filters_from_request([]));
$geoKinds = [];
$geoTypes = [];
foreach ($geo['features'] as $f) {
    $geoKinds[$f['properties']['kind'] ?? ''] = true;
    $geoTypes[$f['geometry']['type'] ?? ''] = true;
}
test_ok('GeoJSON enthaelt Punkte, Linien und Eigenschaften', ($geo['type'] ?? '') === 'FeatureCollection'
    && isset($geoTypes['Point'], $geoTypes['LineString'])
    && isset($geoKinds['place'], $geoKinds['event'], $geoKinds['movement']));

// Stammbaum-/Personenfilter: zweite Person mit Ereignis an eigenem Ort anlegen
$pdo->prepare('INSERT INTO people (gramps_id, given_name, surname, sex, birth_date, death_date) VALUES (?, ?, ?, ?, ?, ?)')
    ->execute(['MAP-O', 'Otto', 'Anders', 'M', '1950-01-01', '2020-01-01']);
$mapOther = (int)$pdo->lastInsertId();
$evIns->execute(['ME4', 'Birth', 'Geburt Otto', '1950-01-01', $mp3]);
$me4 = (int)$pdo->lastInsertId();
$partSt->execute([$me4, $mapOther]);
$baseMapData = map_build_data($pdo, map_filters_from_request([]));
test_ok('Ohne Personenfilter sind beide Personen/Orte sichtbar', count($baseMapData['events']) === 4
    && count($baseMapData['places']) === 3, json_encode($baseMapData['counts'] ?? []));
$treeFilters = map_filters_from_request(['person' => 'MAP-K', 'tree_scope' => 'hour']);
$treeMapData = map_build_data($pdo, $treeFilters);
$treeEventIds = array_column($treeMapData['events'], 'gramps_id');
$treePersonNames = [];
foreach ($treeMapData['events'] as $ev) {
    foreach ((array)$ev['persons'] as $per) { $treePersonNames[(string)$per['name']] = true; }
}
test_ok('Kartenfilter Stammbaum zeigt nur Ereignisse/Orte der gewaehlten Person',
    count($treeMapData['events']) === 3 && !in_array('ME4', $treeEventIds, true)
    && count($treeMapData['places']) === 2 && !in_array('MP3', array_column($treeMapData['places'], 'gramps_id'), true)
    && isset($treePersonNames['Karl Reise']) && !isset($treePersonNames['Otto Anders'])
    && !empty($treeMapData['tree']['active']) && (int)$treeMapData['tree']['count'] === 1,
    json_encode($treeMapData['counts'] ?? []));
test_ok('Stammbaumfilter wirkt auch auf GeoJSON',
    count(map_build_geojson($pdo, $treeFilters)['features']) < count($geo['features']));
$treeInfo = map_tree_filter($pdo, ['person' => 'MAP-K', 'tree_scope' => 'anc']);
test_ok('Personenfilter loest Gramps-ID und Stammbaumumfang auf',
    !empty($treeInfo['active']) && empty($treeInfo['invalid'])
    && (string)($treeInfo['person']['gramps_id'] ?? '') === 'MAP-K'
    && in_array($mapPerson, array_map('intval', $treeInfo['ids']), true)
    && (string)$treeInfo['view'] === 'anc');
$badTreeData = map_build_data($pdo, map_filters_from_request(['person' => 'GIBTSNICHTXYZ']));
test_ok('Unbekannte Person im Stammbaumfilter liefert leere Karte',
    count($badTreeData['events']) === 0 && count($badTreeData['places']) === 0
    && !empty($badTreeData['tree']['invalid']));
$mapPhp = (string)file_get_contents(__DIR__ . '/../map.php');
$mapJs = (string)file_get_contents(__DIR__ . '/../assets/js/map.js');
$placeTreePhp = (string)file_get_contents(__DIR__ . '/../place_tree.php');
$geoPhp = (string)file_get_contents(__DIR__ . '/../map_geojson.php');
test_ok('Kartenseite hat Zeitachse, Ebenen, Ortshierarchie und GeoJSON-Link',
    strpos($mapPhp, 'id="map-year-slider"') !== false && strpos($mapPhp, 'data-layer-movements') !== false
    && strpos($mapPhp, 'data-layer-heat') !== false && strpos($mapPhp, 'place_tree.php') !== false
    && strpos($mapPhp, 'map_geojson.php') !== false);
test_ok('Kartenseite hat Personen-/Stammbaumfilter mit Personenauswahl',
    strpos($mapPhp, 'name="person"') !== false && strpos($mapPhp, 'name="tree_scope"') !== false
    && strpos($mapPhp, 'data-people-picker="1"') !== false && strpos($mapPhp, 'map_tree_views()') !== false
    && strpos((string)file_get_contents(__DIR__ . '/../includes/footer.php'), "'map.php'") !== false);
test_ok('Map-JS zeichnet Bewegungen/Heatmap und spielt Zeitachse ab',
    strpos($mapJs, 'L.polyline') !== false && strpos($mapJs, 'circleMarker') !== false
    && strpos($mapJs, 'startPlayback') !== false && strpos($mapJs, 'data.movements') !== false);
test_ok('Ortshierarchie- und GeoJSON-Seite sind geschuetzt',
    strpos($placeTreePhp, 'require_login()') !== false && strpos($geoPhp, 'require_login()') !== false
    && strpos($geoPhp, 'application/geo+json') !== false);

echo "== Export: GPKG und GEDCOM 5.5.1 ==\n";
$xmlTmp = tempnam(sys_get_temp_dir(), 'gwxmltest');
$fh = fopen($xmlTmp, 'wb');
grampsweb_export_xml($pdo, true, $fh, [$ocrMediaId => 'media/scan.jpg']);
fclose($fh);
$xmlText = (string)file_get_contents($xmlTmp);
@unlink($xmlTmp);
test_ok('Gramps-XML-Export nutzt Medienpfad-Zuordnung', strpos($xmlText, '<objects') !== false
    && strpos($xmlText, '<file src="media/scan.jpg"') !== false && strpos($xmlText, 'Taufeintrag Müller') !== false);
$gpkgPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gwtest_' . bin2hex(random_bytes(4)) . '.gpkg';
$gpkgRes = gpkg_build_archive($pdo, $gpkgPath);
test_ok('GPKG-Archiv erfolgreich erzeugt', !empty($gpkgRes['ok']) && is_file($gpkgPath)
    && $gpkgRes['media'] >= 1 && $gpkgRes['size'] > 100, json_encode($gpkgRes));
$tarBytes = @gzdecode((string)file_get_contents($gpkgPath));
$tarEntries = [];
if (is_string($tarBytes) && strlen($tarBytes) >= 1024) {
    $off = 0;
    $len = strlen($tarBytes);
    while ($off + 512 <= $len) {
        $hdr = substr($tarBytes, $off, 512);
        if (trim($hdr, "\0") === '') { break; }
        $name = rtrim(substr($hdr, 0, 100), "\0");
        $prefix = rtrim(substr($hdr, 345, 155), "\0");
        $sizeOctal = trim(substr($hdr, 124, 12), "\0 ");
        $size = (int)octdec($sizeOctal);
        if ($prefix !== '') { $name = $prefix . '/' . $name; }
        $data = substr($tarBytes, $off + 512, $size);
        $tarEntries[$name] = $data;
        $off += 512 + (int)(ceil($size / 512) * 512);
    }
}
test_ok('GPKG ist tar.gz mit data.gramps und Mediendatei', isset($tarEntries['data.gramps'], $tarEntries['scan.jpg']),
    implode(',', array_keys($tarEntries)));
$innerXml = isset($tarEntries['data.gramps']) ? @gzdecode($tarEntries['data.gramps']) : false;
test_ok('data.gramps ist gzip-komprimiertes Gramps-XML mit Medien',
    is_string($innerXml) && strpos($innerXml, '<people') !== false
    && strpos($innerXml, '<objects') !== false && strpos($innerXml, 'src="scan.jpg"') !== false);
@unlink($gpkgPath);
$exportGpkgPhp = (string)file_get_contents(__DIR__ . '/../exportgpkg.php');
$importExportPhp = (string)file_get_contents(__DIR__ . '/../importexport.php');
$exportGedPhp = (string)file_get_contents(__DIR__ . '/../export.php');
test_ok('GPKG-Exportseite geschuetzt und im Menue verlinkt',
    strpos($exportGpkgPhp, 'require_login()') !== false && strpos($exportGpkgPhp, 'privacy') !== false
    && strpos($importExportPhp, 'exportgpkg.php') !== false && strpos($importExportPhp, 'export.php?v=551') !== false);
test_ok('GEDCOM-5.5.1-Export vorhanden', strpos($exportGedPhp, "=== '551'") !== false
    && strpos($exportGedPhp, "'5.5.1'") !== false && strpos($exportGedPhp, 'GEDC') !== false);
test_ok('Medienpfad-Sanitizer verhindert Pfadausbruch',
    gpkg_sanitize_media_path('../evil.jpg') === 'evil.jpg'
    && gpkg_sanitize_media_path('data.gramps') === 'media/data.gramps');

echo "== Verschluesselte Backups und Restore-Assistent ==\n";
setting_set('backup_restore_probe', 'Original "Zitat" & Umlaut äöü');
$backupPw = 'GeheimesBackupPasswort123';
$enc = backup_create($pdo, 'manual', $backupPw);
$encFile = (string)($enc['file'] ?? '');
$encPath = $encFile !== '' ? backup_resolve_path($encFile) : null;
test_ok('Verschluesseltes Backup (.gbak) erstellt', !empty($enc['ok']) && !empty($enc['encrypted'])
    && substr($encFile, -5) === '.gbak' && $encPath !== null && is_file($encPath));
test_ok('Verschluesseltes Backup ist AES-256-Container', $encPath !== null && backup_file_is_encrypted($encPath)
    && substr((string)file_get_contents($encPath), 0, 9) === 'GRAMPSBK1');
$encMeta = $encPath !== null ? backup_read_meta($encPath) : [];
test_ok('Backup-Metadaten markieren Verschluesselung', !empty($encMeta['encrypted'])
    && !empty($encMeta['verify']['ok']));
test_ok('Verschluesseltes Backup ohne Passwort wird abgelehnt',
    empty(backup_verify_archive($encFile)['ok'])
    && strpos(implode(' ', (array)backup_verify_archive($encFile)['errors']), 'Passwort') !== false);
test_ok('Verschluesseltes Backup mit falschem Passwort wird abgelehnt',
    empty(backup_verify_archive($encFile, false, 'FalschesPasswort')['ok']));
test_ok('Verschluesseltes Backup mit richtigem Passwort ist gueltig',
    backup_verify_archive($encFile, false, $backupPw)['ok'] === true);
test_ok('Restore ohne Bestandteile wird abgelehnt',
    empty(backup_restore_archive($encFile, $backupPw, [], $pdo)['ok']));

// Daten aendern und aus verschluesseltem Backup wiederherstellen
file_put_contents($mediaDir . DIRECTORY_SEPARATOR . 'scan.jpg', "Bilddaten-Geändert");
setting_set('backup_restore_probe', 'Geändert');
$rest = backup_restore_archive($encFile, $backupPw, ['database', 'media'], $pdo);
test_ok('Restore aus verschluesseltem Backup erfolgreich', !empty($rest['ok'])
    && (int)($rest['database']['tables'] ?? 0) > 0 && (int)($rest['media'] ?? 0) >= 1,
    json_encode($rest['errors'] ?? []));
test_ok('Datenbank nach Restore wiederhergestellt',
    setting_get('backup_restore_probe', '') === 'Original "Zitat" & Umlaut äöü'
    && $pdo->query("SELECT COUNT(*) FROM people WHERE gramps_id = 'Q4'")->fetchColumn() == 1);
test_ok('Mediendatei nach Restore wiederhergestellt',
    file_get_contents($mediaDir . DIRECTORY_SEPARATOR . 'scan.jpg') === "Bilddaten-Original");
$restBad = backup_restore_archive($encFile, 'Falsch', ['database'], $pdo);
test_ok('Restore mit falschem Passwort scheitert', empty($restBad['ok']) && $restBad['errors'] !== []);
$restorePhp = (string)file_get_contents(__DIR__ . '/../restore.php');
$backupPagePhp = (string)file_get_contents(__DIR__ . '/../includes/backup_page.php');
$backupDlPhp = (string)file_get_contents(__DIR__ . '/../backup_download.php');
test_ok('Restore-Assistent ist nur fuer Admins und nutzt Verifikation',
    strpos($restorePhp, "role'] ?? '') !== 'admin'") !== false && strpos($restorePhp, 'backup_verify_archive') !== false
    && strpos($restorePhp, 'backup_restore_archive') !== false && strpos($restorePhp, 'name="confirm"') !== false);
test_ok('Backup-Oberflaeche bietet Verschluesselung und Restore-Link',
    strpos($backupPagePhp, 'name="backup_password"') !== false && strpos($backupPagePhp, 'restore.php') !== false
    && strpos($backupPagePhp, 'backup_encrypted_badge') !== false
    && strpos($backupDlPhp, 'application/octet-stream') !== false);

echo "== Sprachschluessel und Dateischutz ==\n";
$langs = [];
foreach (['de', 'en', 'it', 'fr', 'es'] as $lg) {
    $file = __DIR__ . '/../lang/' . $lg . '.php';
    $raw = (string)file_get_contents($file);
    $arr = include $file;
    $langs[$lg] = is_array($arr) ? $arr : [];
    test_ok("Sprachdatei $lg ohne BOM/CRLF und vollstaendig", substr($raw, 0, 3) !== "\xEF\xBB\xBF"
        && strpos($raw, "\r\n") !== false);
}
$parity = true;
foreach (['de', 'en', 'it', 'fr', 'es'] as $lg) {
    if (count($langs[$lg]) !== count($langs['de'])) { $parity = false; }
    foreach (['quality.title', 'dna.tab_chromosomes', 'backup.err_decrypt', 'mail.settings_heading',
              'security.title', 'tasks.priority', 'export.gpkg_error', 'map.timeline', 'ocr.heading',
              'restore.title', 'nav.quality'] as $need) {
        if (!isset($langs[$lg][$need]) || $langs[$lg][$need] === '') { $parity = false; }
    }
}
test_ok('Alle fuenf Sprachen haben gleiche Schluessel und neue Erweiterungs-Keys', $parity
    && count($langs['de']) >= 1927);
$reqChecks = [
    __DIR__ . '/../restore.php' => "role'] ?? '') !== 'admin'",
    __DIR__ . '/../security.php' => 'require_login()',
    __DIR__ . '/../quality.php' => 'require_login()',
    __DIR__ . '/../dna_chromosomes.php' => 'require_login()',
    __DIR__ . '/../map_geojson.php' => 'require_login()',
    __DIR__ . '/../place_tree.php' => 'require_login()',
    __DIR__ . '/../exportgpkg.php' => 'require_login()',
    __DIR__ . '/../media.php' => 'ocr_save',
    __DIR__ . '/../tasks.php' => 'tasks_calendar_month',
];
$allFilesOk = true;
foreach ($reqChecks as $file => $needle) {
    if (!is_file($file) || strpos((string)file_get_contents($file), $needle) === false) { $allFilesOk = false; }
}
test_ok('Neue Seiten vorhanden und geschuetzt/verdrahtet', $allFilesOk);

echo "== Version und Build ==\n";
$versionRaw = trim((string)file_get_contents(__DIR__ . '/../VERSION'));
test_ok('VERSION-Datei enthaelt Semver', preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.-]+)?$/', $versionRaw) === 1, $versionRaw);
test_ok('app_version liefert Inhalt der VERSION-Datei', app_version() === $versionRaw);
test_ok('Versionsanzeige in Sidebar, Anmeldeseite und Systemstatus',
    strpos((string)file_get_contents(__DIR__ . '/../includes/header.php'), 'app_version_label()') !== false
    && strpos((string)file_get_contents(__DIR__ . '/../login.php'), 'app_version_label()') !== false
    && strpos((string)file_get_contents(__DIR__ . '/../includes/system_status.php'), 'app_version_label()') !== false);

test_finish();
