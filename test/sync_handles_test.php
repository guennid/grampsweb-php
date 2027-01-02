<?php
/**
 * Automatisierter Test fuer sync_handles-Optimierung (PHP 7.4+):
 * - Schema/Index-Migration (ref_type VARCHAR(16), deckender Index gramps_id+handle)
 * - Bereinigung verwaister, doppelter und unbekannter Handle-Zuordnungen
 * - Schutz von Papierkorb-Objekten und ID-losen Events
 * - gezielte Bereinigung nach Loeschen (Papierkorb-Purge), WebSync-Delete und Import
 *
 * Aufruf: php test/sync_handles_test.php
 */
declare(strict_types=1);

require __DIR__ . '/test_lib.php';

$dbName = test_temp_db_name('grampsweb_sync_handles_test');
$mediaDir = test_temp_dir('grampsweb_sync_handles_media');
putenv('GRAMPS_TEST_DB_NAME=' . $dbName);
putenv('GRAMPS_TEST_MEDIA_DIR=' . $mediaDir);

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/trash_lib.php';
require_once __DIR__ . '/../includes/gramps_import.php';
require_once __DIR__ . '/../includes/websync_api.php';
require_once __DIR__ . '/../includes/merge_lib.php';

start_session();
$pdo = test_create_temp_db($dbName);
test_load_schema($pdo);

echo "== Schema und Migration ==\n";
$col = test_row($pdo, "SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sync_handles' AND COLUMN_NAME = 'ref_type'");
test_ok('ref_type ist kompakter VARCHAR(16)', $col !== null && strtolower((string)$col['COLUMN_TYPE']) === 'varchar(16)');
$idx = [];
foreach ($pdo->query('SHOW INDEX FROM sync_handles')->fetchAll(PDO::FETCH_ASSOC) as $r) {
    if ((string)$r['Key_name'] === 'idx_gid') {
        $idx[(int)$r['Seq_in_index']] = (string)$r['Column_name'];
    }
}
ksort($idx);
$idx = array_values($idx);
test_ok('idx_gid ist deckend (gramps_id, handle)', $idx === ['gramps_id', 'handle'], implode(',', $idx));

// Altzustand simulieren und Migration pruefen
$pdo->exec("ALTER TABLE sync_handles DROP INDEX idx_gid, ADD INDEX idx_gid (gramps_id), MODIFY ref_type VARCHAR(20) NOT NULL DEFAULT ''");
$pdo->exec("INSERT INTO sync_handles (handle, gramps_id, ref_type) VALUES ('oldh', 'X1', 'person')");
sync_handles_ensure_schema($pdo, true);
$col = test_row($pdo, "SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sync_handles' AND COLUMN_NAME = 'ref_type'");
$idx = [];
foreach ($pdo->query('SHOW INDEX FROM sync_handles')->fetchAll(PDO::FETCH_ASSOC) as $r) {
    if ((string)$r['Key_name'] === 'idx_gid') {
        $idx[(int)$r['Seq_in_index']] = (string)$r['Column_name'];
    }
}
ksort($idx);
$idx = array_values($idx);
test_ok('Migration verdichtet ref_type und erweitert idx_gid',
    $col !== null && strtolower((string)$col['COLUMN_TYPE']) === 'varchar(16)' && $idx === ['gramps_id', 'handle']);
sync_handles_ensure_schema($pdo, true);
test_ok('Schema-Migration ist idempotent', true);
$pdo->exec('DROP TABLE sync_handles');
sync_handles_ensure_schema($pdo, true);
$tbl = test_row($pdo, "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sync_handles'");
$idx = [];
foreach ($pdo->query('SHOW INDEX FROM sync_handles')->fetchAll(PDO::FETCH_ASSOC) as $r) {
    if ((string)$r['Key_name'] === 'idx_gid') {
        $idx[(int)$r['Seq_in_index']] = (string)$r['Column_name'];
    }
}
ksort($idx);
$idx = array_values($idx);
test_ok('Fehlende Tabelle wird mit neuem Schema angelegt', $tbl !== null && $idx === ['gramps_id', 'handle']);

echo "== Bereinigung verwaister/doppelter Zuordnungen ==\n";
$pdo->exec("INSERT INTO people (gramps_id, given_name, surname, sex) VALUES ('SH-P1', 'Anna', 'Test', 'F'), ('SH-P2', 'Berta', 'Test', 'F')");
$pdo->exec("INSERT INTO events (gramps_id, description) VALUES ('SH-E1', 'Ereignis')");
$pdo->exec("INSERT INTO events (gramps_id, description) VALUES ('', 'ID-loses Ereignis')");
$pdo->exec("INSERT INTO trash (user_id, user_name, object_type, object_id, gramps_id, label, payload)
    VALUES (0, 'Test', 'people', 9999, 'SH-P3', 'Im Papierkorb', '{}')");
$ins = $pdo->prepare('INSERT INTO sync_handles (handle, gramps_id, ref_type, updated_at) VALUES (?, ?, ?, ?)');
$rows = [
    ['h_p1', 'SH-P1', 'person', '2026-01-01 10:00:00'],
    ['h_dup_old', 'SH-P2', 'person', '2020-01-01 10:00:00'],
    ['h_dup_new', 'SH-P2', 'person', '2026-01-01 10:00:00'],
    ['h_e1', 'SH-E1', 'event', '2026-01-01 10:00:00'],
    ['h_empty', '', 'event', '2026-01-01 10:00:00'],
    ['h_trash', 'SH-P3', 'person', '2026-01-01 10:00:00'],
    ['h_orph_p', 'SH-NOPE', 'person', '2026-01-01 10:00:00'],
    ['h_orph_e', 'SH-MISSING', 'event', '2026-01-01 10:00:00'],
    ['h_orph_m', 'SH-MISSING', 'media', '2026-01-01 10:00:00'],
    ['h_unknown_exists', 'SH-P1', 'bogus', '2026-01-01 10:00:00'],
    ['h_unknown_orphan', 'SH-NOPE2', 'weird', '2026-01-01 10:00:00'],
];
foreach ($rows as $r) {
    $ins->execute($r);
}
$res = sync_handles_cleanup($pdo);
test_ok('Bereinigung ohne Fehler', !empty($res['ok']) && $res['errors'] === [], json_encode($res['errors'] ?? []));
test_ok('Zaehler: 3 Waisen, 1 doppelt, 2 unbekannt entfernt (gesamt 6)',
    (int)$res['orphans'] === 3 && (int)$res['duplicates'] === 1 && (int)$res['unknown'] === 2
    && (int)$res['removed'] === 6, json_encode($res));
$left = $pdo->query('SELECT handle FROM sync_handles ORDER BY handle')->fetchAll(PDO::FETCH_COLUMN);
test_ok('Gueltige, Papierkorb- und ID-los-Handles bleiben',
    $left === ['h_dup_new', 'h_e1', 'h_empty', 'h_p1', 'h_trash'], implode(',', $left));
test_ok('Juengstes Handle bei Dublette behalten', test_row($pdo, "SELECT handle FROM sync_handles WHERE gramps_id = 'SH-P2'")['handle'] === 'h_dup_new');
test_ok('ID-loses Event-Handle gezaehlt', (int)$res['empty_kept'] === 1);
$res2 = sync_handles_cleanup($pdo);
test_ok('Zweite Bereinigung aendert nichts', !empty($res2['ok']) && (int)$res2['removed'] === 0);

echo "== Indexnutzung fuer WebSync-Lookups ==\n";
$pdo->query('ANALYZE TABLE sync_handles')->fetchAll(PDO::FETCH_NUM);
$st = $pdo->query("EXPLAIN SELECT gramps_id, handle FROM sync_handles WHERE gramps_id = 'SH-P1'");
$ex = $st->fetch(PDO::FETCH_ASSOC);
$st->closeCursor();
test_ok('Lookup nach gramps_id nutzt idx_gid', is_array($ex) && (string)($ex['key'] ?? '') === 'idx_gid', json_encode($ex));
$st = $pdo->query("EXPLAIN SELECT handle FROM sync_handles WHERE handle = 'h_p1'");
$ex2 = $st->fetch(PDO::FETCH_ASSOC);
$st->closeCursor();
test_ok('Lookup nach handle nutzt PRIMARY', is_array($ex2) && (string)($ex2['key'] ?? '') === 'PRIMARY', json_encode($ex2));

echo "== Gezielte Bereinigung ==\n";
$del = sync_handles_delete_for_object($pdo, 'people', 'SH-P3');
test_ok('sync_handles_delete_for_object entfernt Handle',
    $del === 1 && test_row($pdo, "SELECT handle FROM sync_handles WHERE handle = 'h_trash'") === null);
test_ok('Loeschen mit leerer gramps_id aendert nichts', sync_handles_delete_for_object($pdo, 'event', '') === 0);
test_ok('sync_handles_delete_many entfernt mehrere Handles',
    sync_handles_delete_many($pdo, 'events', ['SH-E1']) === 1
    && test_row($pdo, "SELECT handle FROM sync_handles WHERE handle = 'h_e1'") === null
    && test_row($pdo, "SELECT handle FROM sync_handles WHERE handle = 'h_empty'") !== null);

echo "== Merge und Undo ==\n";
$pdo->exec("INSERT INTO people (gramps_id, given_name, surname, sex, name_key) VALUES ('MRG-T', 'Merge', 'Ziel', 'M', 'merge ziel')");
$mrgT = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO people (gramps_id, given_name, surname, sex, name_key) VALUES ('MRG-S', 'Merge', 'Ziel', 'M', 'merge ziel')");
$mrgS = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO sync_handles (handle, gramps_id, ref_type) VALUES ('h_merge_t', 'MRG-T', 'person'), ('h_merge_s', 'MRG-S', 'person')");
$mergeId = merge_execute($pdo, 'people', $mrgT, $mrgS, ['given_name' => 'target', 'surname' => 'target'],
    ['id' => 1, 'username' => 'tester', 'display_name' => 'Tester', 'role' => 'admin']);
test_ok('Merge entfernt Handle der Quelle und behaelt Ziel-Handle',
    $mergeId > 0
    && test_row($pdo, "SELECT handle FROM sync_handles WHERE gramps_id = 'MRG-T'") !== null
    && test_row($pdo, "SELECT handle FROM sync_handles WHERE gramps_id = 'MRG-S'") === null);
merge_undo($pdo, $mergeId, ['id' => 1, 'username' => 'tester', 'display_name' => 'Tester', 'role' => 'admin']);
test_ok('Merge-Undo stellt Quell-Handle wieder her',
    test_row($pdo, "SELECT handle FROM sync_handles WHERE gramps_id = 'MRG-S' AND handle = 'h_merge_s'") !== null);

echo "== Papierkorb: Handle bis zum endgueltigen Loeschen ==\n";
$pdo->exec("INSERT INTO people (gramps_id, given_name, surname, sex) VALUES ('SH-TRASH', 'Clara', 'Test', 'F')");
$pid = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO sync_handles (handle, gramps_id, ref_type) VALUES ('h_trash2', 'SH-TRASH', 'person')");
$user = ['id' => 1, 'username' => 'tester', 'display_name' => 'Tester', 'role' => 'admin'];
$tid = trash_delete_object($pdo, 'people', $pid, $user);
test_ok('Papierkorb-Eintrag angelegt, Handle bleibt erhalten',
    $tid > 0 && test_row($pdo, "SELECT handle FROM sync_handles WHERE handle = 'h_trash2'") !== null);
$clean = sync_handles_cleanup($pdo);
test_ok('Bereinigung schont Papierkorb-Handle',
    !empty($clean['ok']) && test_row($pdo, "SELECT handle FROM sync_handles WHERE handle = 'h_trash2'") !== null);
trash_purge($pdo, $tid, $user);
test_ok('Endgueltiges Loeschen entfernt Handle',
    test_row($pdo, "SELECT handle FROM sync_handles WHERE handle = 'h_trash2'") === null);

echo "== WebSync-Delete ==\n";
$pdo->exec("INSERT INTO people (gramps_id, given_name, surname, sex) VALUES ('WS-DEL1', 'Dora', 'Test', 'F')");
$pdo->exec("INSERT INTO sync_handles (handle, gramps_id, ref_type) VALUES ('h_ws_del', 'WS-DEL1', 'person')");
$wsRes = ws_apply_transactions($pdo, [[
    '_class' => 'Person', 'type' => 'delete', 'gramps_id' => 'WS-DEL1', 'handle' => '_h_ws_del',
]], ['id' => 1, 'username' => 'tester', 'role' => 'admin']);
test_ok('WebSync-Delete erfolgreich', !empty($wsRes['ok']), json_encode($wsRes));
test_ok('WebSync-Delete entfernt Objekt und Handle',
    test_row($pdo, "SELECT id FROM people WHERE gramps_id = 'WS-DEL1'") === null
    && test_row($pdo, "SELECT handle FROM sync_handles WHERE handle = 'h_ws_del'") === null);
$wsRes2 = ws_apply_transactions($pdo, [[
    '_class' => 'Person', 'type' => 'delete', 'gramps_id' => 'WS-GONE', 'handle' => '_h_ws_gone',
]], ['id' => 1, 'username' => 'tester', 'role' => 'admin'], true);
test_ok('WebSync-Force-Delete eines fehlenden Objekts raeumt Handle auf', !empty($wsRes2['ok']) && test_row($pdo, "SELECT handle FROM sync_handles WHERE handle = 'h_ws_gone'") === null);

echo "== Import ==\n";
$pdo->exec("INSERT INTO sync_handles (handle, gramps_id, ref_type) VALUES ('h_old_orphan', 'OLD-ORPHAN', 'person')");
$pdo->exec("INSERT INTO sync_handles (handle, gramps_id, ref_type) VALUES ('h_old_valid', 'WS-DEL1', 'person')");
$log = [];
$imp = gramps_import($pdo, __DIR__ . '/periodical.gramps', false, true, $log);
test_ok('Gramps-Import mit Wipe erfolgreich', !empty($imp) && !isset($imp['error']), json_encode($imp['errors'] ?? []));
test_ok('Wipe entfernt alte Handle-Zuordnungen',
    test_row($pdo, "SELECT handle FROM sync_handles WHERE handle IN ('h_old_orphan','h_old_valid')") === null);
$impCount = test_count($pdo, 'sync_handles');
test_ok('Import legt Handle-Zuordnungen an (foreign Handles)', $impCount > 0, 'count=' . $impCount);
$afterImp = sync_handles_cleanup($pdo);
test_ok('Nach Import keine verwaisten Handles', !empty($afterImp['ok']) && (int)$afterImp['removed'] === 0, json_encode($afterImp));
$pdo->exec("INSERT INTO sync_handles (handle, gramps_id, ref_type) VALUES ('h_post_import_orphan', 'NO-SUCH', 'person')");
$log2 = [];
$imp2 = gramps_import($pdo, __DIR__ . '/periodical.gramps', false, false, $log2);
test_ok('Import ohne Wipe bereinigt verwaiste Handle-Zuordnung am Ende',
    test_row($pdo, "SELECT handle FROM sync_handles WHERE handle = 'h_post_import_orphan'") === null,
    json_encode($log2));

test_finish();
