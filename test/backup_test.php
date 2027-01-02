<?php
/**
 * Automatisierter Test fuer Backups und Housekeeping (PHP 7.4+):
 * - Backup-Erstellung (DB-Dump gzip + Medien + Konfiguration, reines PHP-ZIP)
 * - Manifest, Sidecar, ZIP-Eintraege, Ausschluss des .thumbs-Caches
 * - Restore-Test (Integritaetspruefung) inkl. Erkennung beschaedigter Archive
 * - Rotation (neueste N behalten)
 * - Housekeeping: alte login_attempts/import_jobs/changes in Archivtabellen
 * - optionaler naechtlicher Lauf (deaktiviert / einmal pro Tag)
 * - Pfad-/Dateinamen-Schutz
 *
 * Aufruf: php test/backup_test.php
 */
declare(strict_types=1);

require __DIR__ . '/test_lib.php';

$dbName = test_temp_db_name('grampsweb_backup_test');
$mediaDir = test_temp_dir('grampsweb_backup_media');
$backupDir = test_temp_dir('grampsweb_backup_archives');
putenv('GRAMPS_TEST_DB_NAME=' . $dbName);
putenv('GRAMPS_TEST_MEDIA_DIR=' . $mediaDir);
putenv('GRAMPS_BACKUP_DIR=' . $backupDir);

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/backup_lib.php';
require_once __DIR__ . '/../includes/install_lib.php';
require_once __DIR__ . '/../includes/import_jobs.php';
start_session();

$pdo = test_create_temp_db($dbName);
install_apply_schema($pdo, __DIR__ . '/../sql/schema.sql');

$tableCount = (int)$pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
test_ok('Schema enthaelt 60 Tabellen inkl. Archiv- und Modultabellen', $tableCount === 60, 'tables=' . $tableCount);

// Testmedien und Beispiel
file_put_contents($mediaDir . DIRECTORY_SEPARATOR . 'foto eins.jpg', "JPEG-Testdaten\x00\x01\x02");
@mkdir($mediaDir . DIRECTORY_SEPARATOR . 'sub', 0775, true);
file_put_contents($mediaDir . DIRECTORY_SEPARATOR . 'sub' . DIRECTORY_SEPARATOR . 'notiz.txt', 'Notiz mit Umlaut äöü');
@mkdir($mediaDir . DIRECTORY_SEPARATOR . '.thumbs', 0775, true);
file_put_contents($mediaDir . DIRECTORY_SEPARATOR . '.thumbs' . DIRECTORY_SEPARATOR . 'cache.jpg', 'nicht sichern');

$pdo->exec("INSERT INTO settings (skey, svalue) VALUES ('backup_test', 'Wert mit \"Anführungszeichen\" & Umlaut äöü')");
$pdo->exec("INSERT INTO login_attempts (ip, username, attempted_at) VALUES ('127.0.0.1', 'alt', '2020-01-01 10:00:00')");
$pdo->exec("INSERT INTO login_attempts (ip, username, attempted_at) VALUES ('127.0.0.1', 'neu', NOW())");
$pdo->exec("INSERT INTO changes (object_type, object_id, label, changed_by, changed_at) VALUES ('Person', 1, 'Alt', 'test', '2020-01-01 10:00:00')");
$pdo->exec("INSERT INTO changes (object_type, object_id, label, changed_by, changed_at) VALUES ('Person', 2, 'Neu', 'test', NOW())");

$jobOldFile = import_jobs_dir() . DIRECTORY_SEPARATOR . 'backup_test_old_' . bin2hex(random_bytes(4)) . '.gramps';
file_put_contents($jobOldFile, 'alte Importdatei');
$st = $pdo->prepare("INSERT INTO import_jobs (user_id, filename, path, status, created_at, finished_at) VALUES (1, 'alt.gramps', ?, 'done', '2020-01-01 10:00:00', '2020-01-01 10:05:00')");
$st->execute([$jobOldFile]);
$pdo->exec("INSERT INTO import_jobs (user_id, filename, path, status, created_at, finished_at) VALUES (1, 'neu.gramps', '/tmp/neu', 'done', NOW(), NOW())");
$pdo->exec("INSERT INTO import_jobs (user_id, filename, path, status, created_at, finished_at) VALUES (1, 'wartend.gramps', '/tmp/wartend', 'queued', '2020-01-01 10:00:00', NULL)");

echo "== Pfad- und Namensschutz ==\n";
test_ok('Ungueltige Backup-Namen werden abgelehnt',
    backup_valid_name('grampsweb-backup-20270101-120000.zip') === true
    && backup_valid_name('../config.php') === false
    && backup_valid_name('evil.zip') === false
    && backup_resolve_path('../config.php') === null);

test_ok('Schnelles SQL-Quoting entspricht PDO::quote',
    backup_sql_quote("O'Reilly\\Pfad\nZeile\tEnde\0x\x1a") === $pdo->quote("O'Reilly\\Pfad\nZeile\tEnde\0x\x1a"));

echo "== Backup erstellen ==\n";
$res = backup_create($pdo, 'manual');
test_ok('Backup erfolgreich erstellt', !empty($res['ok']) && !empty($res['file']), json_encode($res));
$zipPath = backup_resolve_path((string)($res['file'] ?? ''));
test_ok('Backup-Datei liegt im Backup-Ordner', $zipPath !== null && dirname($zipPath) === $backupDir);
test_ok('Backup-Ordner mit .htaccess geschuetzt', is_file($backupDir . DIRECTORY_SEPARATOR . '.htaccess'));
test_ok('Restore-Test direkt nach Erstellung OK', !empty($res['verify']['ok']),
    json_encode($res['verify']['errors'] ?? []));
$meta = backup_read_meta((string)$zipPath);
test_ok('Sidecar-Metadaten vorhanden', !empty($meta['verify']['ok']) && ($meta['source'] ?? '') === 'manual'
    && (int)($meta['summary']['table_count'] ?? 0) === 60);
test_ok('Medien- und Konfigurationsanzahl plausibel',
    (int)($res['summary']['media_count'] ?? 0) === 2 && (int)($res['summary']['config_count'] ?? 0) >= 2,
    json_encode($res['summary'] ?? []));

$entries = backup_zip_scan((string)$zipPath);
$configEntryOk = isset($entries['manifest.json'], $entries['database.sql.gz'], $entries['config/config.php'],
    $entries['config/.htaccess']);
if (is_file(__DIR__ . '/../config.db.php')) {
    $configEntryOk = $configEntryOk && isset($entries['config/config.db.php']);
}
test_ok('ZIP enthaelt Manifest, SQL-Dump und Konfiguration', $configEntryOk);
test_ok('ZIP enthaelt Medien inkl. Unterordner, ohne .thumbs-Cache',
    isset($entries['assets/media/foto eins.jpg'], $entries['assets/media/sub/notiz.txt'])
    && !isset($entries['assets/media/.thumbs/cache.jpg']));
$manifest = json_decode(backup_zip_read_entry((string)$zipPath, $entries['manifest.json']), true);
test_ok('Manifest nennt 60 Tabellen und SQL-Pruefsummen',
    is_array($manifest) && (int)($manifest['table_count'] ?? 0) === 60
    && strlen((string)($manifest['sql']['sha256'] ?? '')) === 64
    && strlen((string)($manifest['sql']['gz_sha256'] ?? '')) === 64
    && (int)($manifest['media_count'] ?? 0) === 2);
test_ok('Manifest enthaelt SQL-Dump mit Testdaten',
    backup_verify_archive((string)$zipPath)['ok'] === true && !empty($entries['database.sql.gz']));

$tmpSqlGz = tempnam(sys_get_temp_dir(), 'gwtest');
backup_zip_extract_entry((string)$zipPath, $entries['database.sql.gz'], $tmpSqlGz);
$gz = gzopen($tmpSqlGz, 'rb');
$sqlText = '';
if ($gz !== false) {
    while (!gzeof($gz)) {
        $chunk = gzread($gz, 65536);
        if ($chunk === false) { break; }
        $sqlText .= $chunk;
    }
    gzclose($gz);
}
@unlink($tmpSqlGz);
test_ok('SQL-Dump enthaelt Tabellen, Daten und Abschluss',
    strpos($sqlText, '-- Gramps-Web Backup') === 0
    && strpos($sqlText, 'CREATE TABLE `login_attempts`') !== false
    && strpos($sqlText, 'CREATE TABLE `login_attempts_archive`') !== false
    && strpos($sqlText, 'Anführungszeichen') !== false
    && strpos($sqlText, 'Umlaut äöü') !== false
    && strpos($sqlText, '-- Dump complete') !== false);

echo "== Restore-Test ==\n";
$badPath = $backupDir . DIRECTORY_SEPARATOR . 'grampsweb-backup-20200101-010101.zip';
file_put_contents($badPath, 'kein gueltiges ZIP-Archiv');
$badRes = backup_verify_archive($badPath);
test_ok('Beschaedigtes Archiv faellt beim Restore-Test durch', empty($badRes['ok']) && !empty($badRes['errors']));
test_ok('Unbekanntes Backup liefert Fehler', backup_verify_archive('grampsweb-backup-20200101-020202.zip')['ok'] === false);
@unlink($badPath);

// Korrumpierter Eintrag im gueltigen ZIP (Byte in SQL-Datenflaeche kippen)
$corruptPath = $backupDir . DIRECTORY_SEPARATOR . 'grampsweb-backup-20200101-030303.zip';
copy((string)$zipPath, $corruptPath);
$fh = fopen($corruptPath, 'r+b');
if ($fh !== false) {
    $sqlEntry = $entries['database.sql.gz'];
    fseek($fh, (int)$sqlEntry['offset'] + 30 + strlen('database.sql.gz') + 10);
    $byte = fread($fh, 1);
    fseek($fh, (int)$sqlEntry['offset'] + 30 + strlen('database.sql.gz') + 10);
    fwrite($fh, chr((ord($byte) + 1) % 256));
    fclose($fh);
}
$corruptRes = backup_verify_archive($corruptPath);
test_ok('Manipulierter SQL-Eintrag faellt beim Restore-Test durch', empty($corruptRes['ok']));
@unlink($corruptPath);

echo "== Rotation ==\n";
setting_set('backup_keep', '2');
$second = backup_create($pdo, 'manual');
$third = backup_create($pdo, 'manual');
$paths = backup_list_paths();
test_ok('Rotation behaelt die neuesten 2 Backups', !empty($second['ok']) && !empty($third['ok']) && count($paths) === 2,
    'count=' . count($paths));
test_ok('Aeltestes Backup samt Sidecar entfernt',
    !is_file((string)$zipPath) && !is_file((string)$zipPath . '.meta.json')
    && ((int)($third['removed'] ?? 0) >= 1 || (int)($second['removed'] ?? 0) >= 1));
test_ok('Neueste Backups vorhanden', is_file($backupDir . DIRECTORY_SEPARATOR . (string)$third['file']));
$del = backup_delete((string)$third['file']);
$pathsAfterDel = backup_list_paths();
test_ok('Backup loeschen entfernt ZIP + Sidecar',
    !empty($del['ok']) && count($pathsAfterDel) === 1
    && !is_file($backupDir . DIRECTORY_SEPARATOR . (string)$third['file'])
    && !is_file($backupDir . DIRECTORY_SEPARATOR . (string)$third['file'] . '.meta.json'));
test_ok('Loeschen unbekannter/ungueltiger Namen liefert Fehler',
    empty(backup_delete('grampsweb-backup-20200101-000000.zip')['ok'])
    && empty(backup_delete('../config.php')['ok']));

echo "== Housekeeping (Archivtabellen) ==\n";
$hk = housekeeping_run($pdo, ['login_days' => 30, 'jobs_days' => 90, 'changes_days' => 365]);
test_ok('Housekeeping ohne Fehler', !empty($hk['ok']), json_encode($hk['errors'] ?? []));
test_ok('Jeweils 1 alter Eintrag archiviert',
    (int)($hk['login_attempts'] ?? 0) === 1 && (int)($hk['import_jobs'] ?? 0) === 1 && (int)($hk['changes'] ?? 0) === 1,
    json_encode($hk));
test_ok('Alte import_jobs-Tempdatei entfernt', (int)($hk['files_removed'] ?? 0) === 1 && !is_file($jobOldFile));
test_ok('Archive enthalten die verschobenen Datensaetze',
    test_count($pdo, 'login_attempts_archive') === 1 && test_count($pdo, 'import_jobs_archive') === 1
    && test_count($pdo, 'changes_archive') === 1);
test_ok('Aktive Tabellen behalten neue und wartende Eintraege',
    test_count($pdo, 'login_attempts') === 1 && test_count($pdo, 'changes') === 1
    && test_count($pdo, 'import_jobs') === 2);
$arch = test_row($pdo, 'SELECT username, archived_at FROM login_attempts_archive');
test_ok('Archivierter Eintrag hat archived_at', $arch !== null && $arch['username'] === 'alt' && !empty($arch['archived_at']));
$queued = test_row($pdo, "SELECT filename FROM import_jobs WHERE status = 'queued'");
test_ok('Wartender alter Job wird nicht archiviert', $queued !== null && $queued['filename'] === 'wartend.gramps');
$hk2 = housekeeping_run($pdo);
test_ok('Zweiter Housekeeping-Lauf ist idempotent (nichts mehr zu verschieben)',
    !empty($hk2['ok']) && (int)$hk2['login_attempts'] === 0 && (int)$hk2['import_jobs'] === 0 && (int)$hk2['changes'] === 0);

echo "== Automatischer naechtlicher Lauf ==\n";
setting_set('backup_keep', '10');
setting_set('maintenance_auto', '0');
setting_set('maintenance_last_auto', '');
$before = count(backup_list_paths());
$off = backup_schedule_maybe($pdo);
test_ok('Deaktivierte Automatik erstellt kein Backup', $off === null && count(backup_list_paths()) === $before);
setting_set('maintenance_auto', '1');
$autoRes = backup_schedule_maybe($pdo);
test_ok('Aktivierte Automatik erstellt Backup und Housekeeping',
    is_array($autoRes) && !empty($autoRes['ok']) && count(backup_list_paths()) === $before + 1,
    json_encode($autoRes['errors'] ?? []));
test_ok('Automatik vermerkt heutigen Lauf und Backup-Typ auto',
    setting_get('maintenance_last_auto', '') === date('Y-m-d')
    && ($autoRes['backup']['source'] ?? '') === 'auto'
    && !empty($autoRes['housekeeping']['ok']));
$afterOne = count(backup_list_paths());
$again = backup_schedule_maybe($pdo);
test_ok('Zweiter Aufruf am selben Tag erstellt kein weiteres Backup',
    $again === null && count(backup_list_paths()) === $afterOne);

// Sichergestellt: Lock-Datei und .htaccess im Backup-Ordner
test_ok('Keine temporaeren Reste im Backup-Ordner',
    count(glob($backupDir . DIRECTORY_SEPARATOR . '.dump-*') ?: []) === 0
    && count(glob($backupDir . DIRECTORY_SEPARATOR . '.part-*') ?: []) === 0);

test_finish();
