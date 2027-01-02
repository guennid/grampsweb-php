<?php
/**
 * Automatisierter Test fuer die Installer-Schema-Installation (PHP 7.4+):
 * - Frische Installation ueber install_apply_schema() (wie install.php)
 * - 60 Tabellen inkl. DNA-/WebSync-/Freigabe-/Archiv-/Sicherheits-/Mail-Tabellen
 * - people.name_key samt Index
 * - Upgrade-Pfad: fehlende neuere Tabellen/Spalte werden idempotent ergaenzt
 *   und Bestandsdaten (name_key) nachgetragen
 *
 * Aufruf: php test/install_test.php
 */
declare(strict_types=1);

require __DIR__ . '/test_lib.php';

$dbName = test_temp_db_name('grampsweb_install_test');
$mediaDir = test_temp_dir('grampsweb_install_media');
putenv('GRAMPS_TEST_DB_NAME=' . $dbName);
putenv('GRAMPS_TEST_MEDIA_DIR=' . $mediaDir);

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/install_lib.php';

start_session();
$pdo = test_create_temp_db($dbName);

echo "== Frische Installation (wie install.php) ==\n";
install_apply_schema($pdo, __DIR__ . '/../sql/schema.sql');
$count = (int)$pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
test_ok('Schema enthaelt 60 Tabellen', $count === 60, 'tables=' . $count);
$required = [
    'people', 'families', 'events', 'places', 'sources', 'citations', 'repositories', 'notes', 'media',
    'users', 'settings', 'share_links', 'login_attempts', 'app_errors', 'merge_log', 'trash', 'tasks',
    'bookmarks', 'sync_handles', 'sync_tokens', 'sync_tasks', 'sync_conflicts', 'dna_tests', 'dna_matches',
    'dna_segments', 'user_sessions', 'login_history', 'password_resets', 'mail_queue',
];
$ph = implode(',', array_fill(0, count($required), '?'));
$st = $pdo->prepare('SELECT COUNT(DISTINCT TABLE_NAME) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . $ph . ')');
$st->execute($required);
test_ok('Alle zentralen Tabellen inkl. DNA/WebSync vorhanden', (int)$st->fetchColumn() === count($required));
$nkCol = test_row($pdo, "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'people' AND COLUMN_NAME = 'name_key'");
$nkIdx = test_row($pdo, "SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'people' AND INDEX_NAME = 'idx_people_name_key'");
test_ok('people.name_key und Index vorhanden', $nkCol !== null && $nkIdx !== null);
$stSync = test_row($pdo, "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sync_tokens' AND COLUMN_NAME IN ('id','kind','label')");
$userLangCol = test_row($pdo, "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'lang'");
test_ok('users.lang fuer Installer-Sprachwahl vorhanden', $userLangCol !== null);
test_ok('sync_tokens-Migration (id/kind/label)', $stSync !== null && test_count($pdo, 'sync_tokens') === 0);
$syncCols = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sync_tokens' AND COLUMN_NAME IN ('id','kind','label')")->fetchColumn();
test_ok('sync_tokens hat id/kind/label', $syncCols === 3);
test_ok('dna_tests/dna_matches/sync_tasks/sync_conflicts angelegt',
    test_count($pdo, 'dna_tests') === 0 && test_count($pdo, 'dna_matches') === 0
    && test_count($pdo, 'sync_tasks') === 0 && test_count($pdo, 'sync_conflicts') === 0);
$newCols = [
    'users' => ['email', 'totp_secret', 'totp_enabled', 'totp_recovery'],
    'tasks' => ['priority', 'reminder_sent_at'],
    'media' => ['ocr_text', 'ocr_status', 'ocr_updated_at', 'ocr_error'],
];
$colsOk = true;
foreach ($newCols as $tbl => $cols) {
    $have = $pdo->query('SHOW COLUMNS FROM `' . $tbl . '`')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($cols as $col) { if (!in_array($col, $have, true)) { $colsOk = false; } }
}
test_ok('Neue Spalten fuer 2FA/Mail, Aufgaben und OCR vorhanden', $colsOk);
test_ok('Modultabellen dna_segments/user_sessions/login_history/password_resets/mail_queue leer',
    test_count($pdo, 'dna_segments') === 0 && test_count($pdo, 'user_sessions') === 0
    && test_count($pdo, 'login_history') === 0 && test_count($pdo, 'password_resets') === 0
    && test_count($pdo, 'mail_queue') === 0);
install_apply_schema($pdo, __DIR__ . '/../sql/schema.sql');
$count2 = (int)$pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
test_ok('Erneuter Lauf ist idempotent', $count2 === 60);

echo "== Upgrade einer aelteren Installation ==\n";
// Bestandsdaten vor der Migration anlegen; danach neuere Tabellen/Spalte entfernen
$pdo->exec("INSERT INTO people (gramps_id, given_name, surname, sex) VALUES ('LEG1', 'Anna', 'Müller', 'F')");
$pdo->exec('DROP TABLE dna_segments');
$pdo->exec('DROP TABLE dna_matches');
$pdo->exec('DROP TABLE dna_tests');
$pdo->exec('DROP TABLE sync_tasks');
$pdo->exec('DROP TABLE sync_conflicts');
$pdo->exec('ALTER TABLE people DROP INDEX idx_people_name_key, DROP COLUMN name_key');
$oldCount = (int)$pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
test_ok('Altzustand simuliert (55 Tabellen, ohne name_key)', $oldCount === 55, 'tables=' . $oldCount);
install_apply_schema($pdo, __DIR__ . '/../sql/schema.sql');
$upgraded = (int)$pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
test_ok('Upgrade ergaenzt fehlende Tabellen auf 60', $upgraded === 60, 'tables=' . $upgraded);
$nkCol = test_row($pdo, "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'people' AND COLUMN_NAME = 'name_key'");
$nkIdx = test_row($pdo, "SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'people' AND INDEX_NAME = 'idx_people_name_key'");
$legacy = test_row($pdo, "SELECT name_key FROM people WHERE gramps_id = 'LEG1'");
test_ok('Upgrade ergaenzt name_key/Index und backfillt Bestandsdaten',
    $nkCol !== null && $nkIdx !== null && $legacy !== null && $legacy['name_key'] === 'anna müller');

test_finish();
