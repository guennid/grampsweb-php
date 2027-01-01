<?php
/**
 * Isolierter Test fuer WebSync-Ausbau (PHP 7.4+):
 * - JSON-Lines-Export (Struktur, Handles, Verknuepfungen, Unicode)
 * - Konfliktprotokoll (already_exists, not_found, invalid_item; force)
 * - DB-gestuetzte Aufgabenwarteschlange mit Chunks und Wiederaufnahme
 * - Aufgaben-Format (state/status/progress/result) und Rechte
 *
 * Aufruf: php test/websync_queue_test.php
 */
declare(strict_types=1);

require __DIR__ . '/test_lib.php';

$dbName = test_temp_db_name('grampsweb_wsq_test');
$mediaDir = test_temp_dir('grampsweb_wsq_media');
putenv('GRAMPS_TEST_DB_NAME=' . $dbName);
putenv('GRAMPS_TEST_MEDIA_DIR=' . $mediaDir);

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/websync_api.php';

start_session();
$pdo = test_create_temp_db($dbName);
test_load_schema($pdo);
$tableCount = (int)$pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
test_ok('Schema geladen (52 Tabellen)', $tableCount === 52, 'tables=' . $tableCount);
ws_ensure_schema($pdo);
test_ok('Sync-Tabellen vorhanden',
    (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('sync_tasks','sync_conflicts')")->fetchColumn() === 2);

$uids = [];
foreach (['admin', 'editor', 'viewer', 'guest'] as $role) {
    $pdo->prepare("INSERT INTO users (username, password_hash, display_name, role, must_change_password) VALUES (?, ?, ?, ?, 0)")
        ->execute(['w_' . $role, password_hash('TestPass!2345', PASSWORD_DEFAULT), 'WS ' . $role, $role]);
    $uids[$role] = (int)$pdo->lastInsertId();
}
$editor = ['id' => $uids['editor'], 'username' => 'w_editor', 'display_name' => 'WS editor', 'role' => 'editor'];
$admin  = ['id' => $uids['admin'], 'username' => 'w_admin', 'display_name' => 'WS admin', 'role' => 'admin'];
$viewer = ['id' => $uids['viewer'], 'username' => 'w_viewer', 'display_name' => 'WS viewer', 'role' => 'viewer'];

function noteItem(string $gid, string $text, string $type = 'add', string $cls = 'Note'): array
{
    $h = '_' . $gid;
    $obj = ['gramps_id' => $gid, 'handle' => $h, 'change' => (string)time(), 'type' => '', 'text' => $text];
    return ['type' => $type, '_class' => $cls, 'handle' => $h, 'old' => null, 'new' => $obj];
}

echo "== Konfliktprotokoll ==\n";
$r = ws_apply_transactions($pdo, [noteItem('TST-N1', 'Erste Notiz')], $editor, false);
test_ok('Notiz anlegen ohne Konflikt', ($r['ok'] ?? false) === true && (int)$r['applied'] === 1
    && (int)$r['conflict_count'] === 0 && $r['errors'] === [], json_encode($r));
test_ok('Notiz in DB', test_count($pdo, 'notes', "gramps_id = 'TST-N1'") === 1);

// Add auf vorhandenes Objekt ohne force -> Konflikt, abgelehnt
$r = ws_apply_transactions($pdo, [noteItem('TST-N1', 'Zweite Notiz')], $editor, false);
$row = test_row($pdo, "SELECT text FROM notes WHERE gramps_id = 'TST-N1'");
test_ok('Add auf vorhandenes Objekt ohne force: abgelehnt', ($r['ok'] ?? true) === false
    && (int)$r['applied'] === 0 && (int)$r['conflict_count'] === 1
    && ($r['conflicts'][0]['conflict_type'] ?? '') === 'already_exists'
    && ($r['conflicts'][0]['resolution'] ?? '') === 'rejected'
    && $row !== null && $row['text'] === 'Erste Notiz', json_encode($r));
test_ok('Konflikt dauerhaft protokolliert', test_count($pdo, 'sync_conflicts', "gramps_id = 'TST-N1' AND conflict_type = 'already_exists' AND resolution = 'rejected'") === 1);
test_ok('Abgelehnter Konflikt zaehlt nicht als applied', (int)$r['applied'] === 0 && test_count($pdo, 'notes') === 1);

// Add auf vorhandenes Objekt mit force -> erlaubt + als erzwungen protokolliert
$r = ws_apply_transactions($pdo, [noteItem('TST-N1', 'Ersetzte Notiz')], $editor, true);
$row = test_row($pdo, "SELECT text FROM notes WHERE gramps_id = 'TST-N1'");
test_ok('Add mit force ersetzt und protokolliert', ($r['ok'] ?? false) === true
    && (int)$r['applied'] === 1 && (int)$r['conflict_count'] === 1
    && ($r['conflicts'][0]['conflict_type'] ?? '') === 'already_exists'
    && ($r['conflicts'][0]['resolution'] ?? '') === 'forced'
    && $row !== null && $row['text'] === 'Ersetzte Notiz', json_encode($r));
test_ok('Force-Konflikt in DB protokolliert', test_count($pdo, 'sync_conflicts', "gramps_id = 'TST-N1' AND resolution = 'forced'") === 1);

// Update auf fehlendes Objekt ohne force -> Konflikt abgelehnt; mit force -> legt an
$updMissing = noteItem('TST-N2', 'Fehlt noch');
$updMissing['type'] = 'update';
$r = ws_apply_transactions($pdo, [$updMissing], $editor, false);
test_ok('Update auf fehlendes Objekt ohne force: abgelehnt', ($r['ok'] ?? true) === false
    && (int)$r['conflict_count'] === 1 && ($r['conflicts'][0]['conflict_type'] ?? '') === 'not_found'
    && test_count($pdo, 'notes', "gramps_id = 'TST-N2'") === 0, json_encode($r));
$r = ws_apply_transactions($pdo, [$updMissing], $editor, true);
test_ok('Update auf fehlendes Objekt mit force: angelegt + Protokoll', ($r['ok'] ?? false) === true
    && (int)$r['applied'] === 1 && (int)$r['conflict_count'] === 1
    && ($r['conflicts'][0]['conflict_type'] ?? '') === 'not_found'
    && ($r['conflicts'][0]['resolution'] ?? '') === 'forced'
    && test_count($pdo, 'notes', "gramps_id = 'TST-N2'") === 1, json_encode($r));

// Delete auf fehlendes Objekt ohne/mit force
$delMissing = ['type' => 'delete', '_class' => 'Note', 'handle' => '_TST-N3', 'old' => ['gramps_id' => 'TST-N3', 'handle' => '_TST-N3'], 'new' => null];
$r = ws_apply_transactions($pdo, [$delMissing], $editor, false);
test_ok('Delete auf fehlendes Objekt ohne force: abgelehnt', ($r['ok'] ?? true) === false
    && (int)$r['conflict_count'] === 1 && ($r['conflicts'][0]['conflict_type'] ?? '') === 'not_found', json_encode($r));
$r = ws_apply_transactions($pdo, [$delMissing], $editor, true);
test_ok('Delete auf fehlendes Objekt mit force: als erledigt protokolliert', ($r['ok'] ?? false) === true
    && (int)$r['applied'] === 0 && (int)$r['conflict_count'] === 1
    && ($r['conflicts'][0]['conflict_type'] ?? '') === 'not_found'
    && ($r['conflicts'][0]['resolution'] ?? '') === 'forced', json_encode($r));
test_ok('Konflikt-Batches werden protokolliert', test_count($pdo, 'sync_conflicts', "gramps_id = 'TST-N3' AND resolution = 'forced'") === 1
    && test_count($pdo, 'sync_conflicts', "gramps_id = 'TST-N3'") === 2);

// Ungueltige Elemente
$r = ws_apply_transactions($pdo, [
    'kein array',
    ['type' => 'add', '_class' => 'Unbekannt', 'new' => ['gramps_id' => 'X1']],
    ['type' => 'quatsch', '_class' => 'Note', 'new' => ['gramps_id' => 'TST-N4', 'handle' => '_TST-N4']],
], $editor, true);
test_ok('Ungueltige Elemente: Fehler + invalid_item-Konflikte', ($r['ok'] ?? true) === false
    && count($r['errors']) >= 3 && (int)$r['conflict_count'] >= 3
    && count(array_filter($r['conflicts'], static function (array $c): bool {
        return ($c['conflict_type'] ?? '') === 'invalid_item' && ($c['resolution'] ?? '') === 'rejected';
    })) === 3, json_encode($r));

// Konfliktprotokoll abfragen/filtern
$cl = ws_conflicts_list($pdo, ['limit' => 50]);
test_ok('Konfliktliste gesamt', $cl['total'] >= 7 && count($cl['conflicts']) >= 7
    && isset($cl['conflicts'][0]['id'], $cl['conflicts'][0]['created_at'], $cl['conflicts'][0]['details']));
$cl = ws_conflicts_list($pdo, ['gramps_id' => 'TST-N1', 'conflict_type' => 'already_exists']);
test_ok('Konfliktliste nach gramps_id/Typ filtern', $cl['total'] === 2 && count($cl['conflicts']) === 2
    && in_array('rejected', array_column($cl['conflicts'], 'resolution'), true)
    && in_array('forced', array_column($cl['conflicts'], 'resolution'), true));
$cl = ws_conflicts_list($pdo, ['user_id' => $uids['admin']]);
test_ok('Konfliktliste nach Benutzer filtern', $cl['total'] === 0);
$cl = ws_conflicts_list($pdo, ['user_id' => $uids['editor'], 'limit' => 2]);
test_ok('Konfliktliste Limit', count($cl['conflicts']) === 2 && $cl['total'] >= 5);

echo "== Aufgabenwarteschlange (Chunks + Wiederaufnahme) ==\n";
$items = [];
for ($i = 1; $i <= 45; $i++) {
    $items[] = noteItem(sprintf('TST-Q%02d', $i), 'Queue-Notiz ' . $i);
}
$task = ws_task_create_transactions($pdo, $items, $editor, true);
test_ok('Aufgabe anlegen', $task !== null && (int)$task['total_items'] === 45
    && (int)$task['processed_items'] === 0 && (string)$task['status'] === 'queued'
    && (int)$task['chunk_size'] === WS_TASK_CHUNK_SIZE, json_encode($task));
$tid = (string)($task['id'] ?? '');
$pub = ws_task_public($task);
test_ok('Aufgabenformat (queued/PENDING)', ($pub['state'] ?? '') === 'PENDING' && ($pub['status'] ?? '') === 'queued'
    && ($pub['name'] ?? '') === 'process_transactions' && ($pub['task_id'] ?? '') === $tid
    && (int)($pub['total_items'] ?? 0) === 45 && ($pub['created_at'] ?? '') !== '');

// 1. Abruf: erster Chunk (20)
$t = ws_task_advance($pdo, $tid);
test_ok('Erster Chunk verarbeitet', $t !== null && (string)$t['status'] === 'running'
    && (int)$t['processed_items'] === WS_TASK_CHUNK_SIZE
    && test_count($pdo, 'notes', "gramps_id LIKE 'TST-Q%'") === WS_TASK_CHUNK_SIZE, json_encode($t));
$pub = ws_task_public($t);
test_ok('Aufgabenformat waehrend Verarbeitung (STARTED)', ($pub['state'] ?? '') === 'STARTED'
    && (int)($pub['result_object']['chunks'] ?? 0) === 1
    && (int)($pub['result_object']['applied'] ?? 0) === WS_TASK_CHUNK_SIZE
    && (float)($pub['progress'] ?? 0) > 0 && (float)$pub['progress'] < 100);

// Abbruch simulieren: Client hoert auf zu pollen; Fortschritt bleibt erhalten
$t = ws_task_get($pdo, $tid);
test_ok('Fortschritt bleibt nach Abbruch gespeichert', (int)$t['processed_items'] === WS_TASK_CHUNK_SIZE
    && (string)$t['status'] === 'running');

// Wiederaufnahme: 2. Abruf setzt an gespeichertem Stand fort
$t = ws_task_advance($pdo, $tid);
test_ok('Wiederaufnahme verarbeitet zweiten Chunk', (int)$t['processed_items'] === 2 * WS_TASK_CHUNK_SIZE
    && test_count($pdo, 'notes', "gramps_id LIKE 'TST-Q%'") === 2 * WS_TASK_CHUNK_SIZE, json_encode($t));
$t = ws_task_advance($pdo, $tid);
test_ok('Letzter Chunk schliesst Aufgabe ab', (int)$t['processed_items'] === 45
    && (string)$t['status'] === 'succeeded' && $t['finished_at'] !== null
    && test_count($pdo, 'notes', "gramps_id LIKE 'TST-Q%'") === 45, json_encode($t));
$pub = ws_task_public($t);
test_ok('Aufgabenformat abgeschlossen (SUCCESS)', ($pub['state'] ?? '') === 'SUCCESS'
    && ($pub['status'] ?? '') === 'succeeded' && (float)($pub['progress'] ?? 0) === 100.0
    && ($pub['result_object']['ok'] ?? false) === true
    && (int)($pub['result_object']['applied'] ?? 0) === 45
    && (int)($pub['result_object']['chunks'] ?? 0) === 3);
$t2 = ws_task_advance($pdo, $tid);
test_ok('Abgeschlossene Aufgabe wird nicht erneut verarbeitet', (int)$t2['processed_items'] === 45
    && test_count($pdo, 'notes', "gramps_id LIKE 'TST-Q%'") === 45);
test_ok('Aufgabe in Liste sichtbar und Rechte', count(ws_task_list($pdo, $uids['editor'])) >= 1
    && count(ws_task_list($pdo, $uids['viewer'])) === 0
    && ws_task_allowed($t, $admin) && ws_task_allowed($t, $editor) && !ws_task_allowed($t, $viewer));

// Fehlgeschlagene Aufgabe fortsetzen (processed bleibt erhalten)
$items2 = [];
for ($i = 46; $i <= 70; $i++) {
    $items2[] = noteItem(sprintf('TST-Q%02d', $i), 'Queue-Notiz ' . $i);
}
$task2 = ws_task_create_transactions($pdo, $items2, $editor, true);
$tid2 = (string)$task2['id'];
$t = ws_task_advance($pdo, $tid2);
test_ok('Teilstand vor simuliertem Fehler', (string)$t['status'] === 'running' && (int)$t['processed_items'] === 20
    && test_count($pdo, 'notes', "gramps_id BETWEEN 'TST-Q46' AND 'TST-Q70'") === 20, json_encode($t));
$pdo->prepare("UPDATE sync_tasks SET status = 'failed', error = 'Simulierter Abbruch', info = 'Fehler' WHERE id = ?")->execute([$tid2]);
$t = ws_task_resume($pdo, $tid2);
test_ok('Resume setzt Status zurueck, behaelt Fortschritt', (string)$t['status'] === 'queued'
    && (int)$t['processed_items'] === 20 && $t['error'] === null);
$t = ws_task_advance($pdo, $tid2);
test_ok('Fortsetzung ab Offset 20 verarbeitet Rest', (int)$t['processed_items'] === 25
    && (string)$t['status'] === 'succeeded'
    && test_count($pdo, 'notes', "gramps_id BETWEEN 'TST-Q46' AND 'TST-Q70'") === 25, json_encode($t));

// Aufgabe mit widerspruechlichem Chunk (Konflikt ohne force) laeuft weiter und protokolliert
$task3 = ws_task_create_transactions($pdo, [noteItem('TST-N1', 'Konflikt im Chunk'), noteItem('TST-Q71', 'Neu')], $editor, false);
$tid3 = (string)$task3['id'];
$t = ws_task_advance($pdo, $tid3);
$pub = ws_task_public($t);
test_ok('Konflikt im Task-Chunk protokolliert, Aufgabe abgeschlossen', (string)$t['status'] === 'succeeded'
    && (int)($pub['result_object']['conflict_count'] ?? 0) === 1
    && (int)($pub['result_object']['applied'] ?? 0) === 1
    && test_count($pdo, 'sync_conflicts', 'task_id = ?', [$tid3]) >= 1, json_encode($pub));

echo "== JSON-Lines-Export ==\n";
$change = (string)time();
$pdo->exec("INSERT INTO places (gramps_id, name, place_type, latitude, longitude, title) VALUES ('TST-P1', 'Berlin', 'City', 52.52, 13.405, 'Berlin')");
$pid1 = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO places (gramps_id, name, place_type) VALUES ('TST-P2', 'Potsdam', 'City')");
$pid2 = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO people (gramps_id, given_name, surname, prefix, sex, birth_date, death_date) VALUES ('TST-I1', 'Jürgen', 'Müller', '', 'M', '1900-01-01', '1970-01-01')");
$i1 = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO people (gramps_id, given_name, surname, sex, birth_date, death_date) VALUES ('TST-I2', 'Anna', 'Müller', 'F', '1902-01-01', '1980-01-01')");
$i2 = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO people (gramps_id, given_name, surname, sex, birth_date, death_date) VALUES ('TST-I3', 'Kind', 'Müller', 'U', '1930-01-01', '2000-01-01')");
$i3 = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO families (gramps_id, husband_id, wife_id, rel_type) VALUES ('TST-F1', $i1, $i2, 'Married')");
$fid = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO family_children (family_id, child_id) VALUES ($fid, $i3)");
$pdo->exec("INSERT INTO events (gramps_id, event_type, description, date_val, place_id) VALUES ('TST-E1', 'Birth', 'Geburt in Berlin', '1900-01-01', $pid1)");
$eid = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO event_participants (event_id, person_id, role) VALUES ($eid, $i1, 'Primary')");
// Eigene Desktop-Handles fuer I1/I2/I3 (Handle-Mapping aus sync_handles)
$stH = $pdo->prepare('INSERT INTO sync_handles (handle, gramps_id, ref_type) VALUES (?, ?, ?)');
$stH->execute(['_DESK-I1', 'TST-I1', 'person']);
$stH->execute(['_DESK-I2', 'TST-I2', 'person']);
$stH->execute(['_DESK-I3', 'TST-I3', 'person']);

$jsonl = '';
$lineCount = 0;
$lineCount = ws_jsonl_generate($pdo, static function (string $chunk) use (&$jsonl): void {
    $jsonl .= $chunk;
});
$lines = explode("\n", rtrim($jsonl, "\n"));
test_ok('JSONL: Zeilenanzahl = Objektanzahl', $lineCount === count($lines) && $lineCount >= 52, 'count=' . $lineCount);
$objs = [];
$allValid = true;
foreach ($lines as $ln) {
    $o = json_decode($ln, true);
    if (!is_array($o) || !isset($o['_class'], $o['handle'])) {
        $allValid = false;
        break;
    }
    $objs[] = $o;
}
test_ok('JSONL: jede Zeile ist gueltiges JSON-Objekt', $allValid && !str_starts_with(ltrim($jsonl), '['));
$byClass = [];
foreach ($objs as $o) {
    $byClass[$o['_class']] = ($byClass[$o['_class']] ?? 0) + 1;
}
test_ok('JSONL: Klassen und Mengen', ($byClass['Person'] ?? 0) === 3 && ($byClass['Family'] ?? 0) === 1
    && ($byClass['Place'] ?? 0) === 2 && ($byClass['Event'] ?? 0) === 1
    && ($byClass['Note'] ?? 0) >= 66, json_encode($byClass));
$byGid = [];
foreach ($objs as $o) {
    $byGid[$o['gramps_id']] = $o;
}
$pI1 = $byGid['TST-I1'] ?? [];
test_ok('JSONL: Person mit Handle, Name, Geschlecht und Unicode',
    ($pI1['handle'] ?? '') === '_DESK-I1' && ($pI1['primary_name']['given_name'] ?? '') === 'Jürgen'
    && ($pI1['primary_name']['surname'] ?? '') === 'Müller' && (int)($pI1['gender'] ?? -1) === 1
    && ($pI1['change'] ?? '') !== '' && ($pI1['_class'] ?? '') === 'Person');
$pF1 = $byGid['TST-F1'] ?? [];
test_ok('JSONL: Familie mit Eltern- und Kinder-Handles',
    ($pF1['father'] ?? '') === '_DESK-I1' && ($pF1['mother'] ?? '') === '_DESK-I2'
    && ($pF1['children'] ?? []) === ['_DESK-I3'] && ($pF1['relationship'] ?? '') === 'Married');
$pE1 = $byGid['TST-E1'] ?? [];
test_ok('JSONL: Ereignis mit Ort-Handle und Teilnehmer',
    ($pE1['place'] ?? '') === '_TST-P1' && ($pE1['event_type'] ?? '') === 'Birth'
    && ($pE1['participants'][0]['handle'] ?? '') === '_DESK-I1'
    && ($pE1['participants'][0]['role'] ?? '') === 'Primary');
$pP1 = $byGid['TST-P1'] ?? [];
test_ok('JSONL: Ort mit Koordinaten', abs((float)($pP1['latitude'] ?? 0) - 52.52) < 0.001
    && abs((float)($pP1['longitude'] ?? 0) - 13.405) < 0.001);
$pN1 = $byGid['TST-N1'] ?? [];
test_ok('JSONL: Notiztext enthalten', ($pN1['text'] ?? '') === 'Ersetzte Notiz' || ($pN1['text'] ?? '') === 'Ersetzte Notiz');

echo "== Aufgaben-/Konflikt-Hilfen ==\n";
$sum = ws_tasks_summary($pdo);
test_ok('Summary: Kennzahlen, Aufgaben und Konflikte', $sum['error'] === ''
    && ($sum['counts']['succeeded'] ?? 0) >= 3
    && count($sum['tasks']) >= 3 && $sum['conflict_total'] >= 8 && count($sum['conflicts']) >= 1);
$clDetails = ws_conflicts_list($pdo, ['limit' => 5]);
test_ok('Konflikt-Details werden als Array geliefert', isset($clDetails['conflicts'][0]['details'])
    && is_array($clDetails['conflicts'][0]['details']));

test_finish();
