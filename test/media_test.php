<?php
/**
 * Automatisierter Medien-Test (isoliert, PHP 7.4+):
 * - Dateinamen-Bereinigung (Umlaute erhalten, unsichere Zeichen ersetzen)
 * - Deduplizierung beim .gpkg-Import (gleiche Bytes => eine Datei, mehrere Medien)
 * - Medien-Cleanup: Dry-Run, Backup-Verschiebung, Loeschen, keep, Papierkorb-Schutz
 * - media_delete_file_if_unreferenced
 *
 * Aufruf: php test/media_test.php
 */
declare(strict_types=1);

require __DIR__ . '/test_lib.php';

$dbName = test_temp_db_name('grampsweb_media_test');
$mediaDir = test_temp_dir('grampsweb_media_files');
putenv('GRAMPS_TEST_DB_NAME=' . $dbName);
putenv('GRAMPS_TEST_MEDIA_DIR=' . $mediaDir);

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/gramps_import.php';
require_once __DIR__ . '/../includes/crud_form.php';
require_once __DIR__ . '/../includes/trash_lib.php';

start_session();
$pdo = test_create_temp_db($dbName);
test_load_schema($pdo);

/* ---------------------------------------------------------------- Dateinamen */
echo "== Dateinamen ==\n";
test_ok('Umlaute und Leerzeichen bleiben erhalten',
    media_sanitize_file_name('BÖTTCHER Martha 1875.jpg') === 'BÖTTCHER Martha 1875.jpg');
test_ok('Ungueltige Zeichen werden ersetzt',
    media_sanitize_file_name('a:b*c?d"e<f>g|h.jpg') === 'b_c_d_e_f_g_h.jpg');
test_ok('Fuehrende Punkte/Leerzeichen werden entfernt',
    media_sanitize_file_name('  ..test.png  ') === 'test.png');
test_ok('Pfadtrenner werden auf Basename reduziert',
    media_sanitize_file_name('../../etc/passwd.png') === 'passwd.png');
test_ok('media_valid_file_name lehnt Pfade ab',
    !media_valid_file_name('../x.png') && !media_valid_file_name('a/b.png') && media_valid_file_name('BÖTTCHER.jpg'));

/* ---------------------------------------------------------------- .gpkg-Dedup */
echo "== GPKG-Import und Deduplizierung ==\n";

/** Minimales tar-Archiv (ustar-Header) mit Dateien => gzip (.gpkg) bauen. */
function test_build_tar_gz(array $files): string
{
    $tar = '';
    foreach ($files as $name => $content) {
        $size = strlen($content);
        $header = str_pad($name, 100, "\0");
        $header = str_pad($header, 100 + 8, "\0");
        $header = substr($header, 0, 100) . "0000644\0" . "0000000\0" . "0000000\0"
                . sprintf('%011o', $size) . "\0" . sprintf('%011o', 0) . "\0"
                . str_repeat(' ', 8) . '0' . str_repeat("\0", 100)
                . "ustar\0" . "00";
        $header = str_pad($header, 512, "\0");
        $tar .= $header . $content . str_repeat("\0", (512 - ($size % 512)) % 512);
    }
    $tar .= str_repeat("\0", 1024);
    return (string)gzencode($tar, 9);
}

$jpg = "\xFF\xD8\xFF\xE0" . str_repeat('A', 512) . "\xFF\xD9";
$jpgMd5 = md5($jpg);
$xml1 = '<?xml version="1.0" encoding="UTF-8"?>
<database xmlns="http://gramps-project.org/xml/1.7.1/">
  <header><created date="2024-01-10" version="5.1.6"/></header>
  <objects>
    <object handle="_o1" change="1700000000" id="O0001">
      <file src="photo.jpg" mime="image/jpeg" description="Foto" checksum="' . $jpgMd5 . '"/>
    </object>
    <object handle="_o2" change="1700000000" id="O0002">
      <file src="copy.jpg" mime="image/jpeg" description="Kopie"/>
    </object>
  </objects>
</database>';
$pkgDir = test_temp_dir('grampsweb_media_pkgs');
$pkg1 = $pkgDir . '/dup1.gpkg';
file_put_contents($pkg1, test_build_tar_gz([
    'data.gramps' => $xml1,
    'media/photo.jpg' => $jpg,
    'media/copy.jpg' => $jpg,
]));
$log = [];
$imp = new GrampsImporter($pdo, false, $log, $mediaDir);
$stats = $imp->run($pkg1, false);
test_ok('GPKG-Import ohne Fehler', empty($stats['errors']), json_encode($stats['errors'] ?? []));
test_ok('2 Medien-Datensaetze importiert', (int)($stats['media'] ?? 0) === 2 && test_count($pdo, 'media') === 2);
$m1 = test_row($pdo, "SELECT * FROM media WHERE gramps_id = 'O0001'");
$m2 = test_row($pdo, "SELECT * FROM media WHERE gramps_id = 'O0002'");
test_ok('Gleicher Inhalt wird auf eine Datei dedupliziert', $m1 !== null && $m2 !== null
    && $m1['file_name'] === 'photo.jpg' && $m2['file_name'] === $m1['file_name']);
test_ok('Nur eine physische Datei im Medienordner', is_file($mediaDir . '/photo.jpg') && !is_file($mediaDir . '/copy.jpg'));

// Zweites Paket: neue Datei mit gleichem Inhalt (Dedup ueber media.checksum)
$xml2 = '<?xml version="1.0" encoding="UTF-8"?>
<database xmlns="http://gramps-project.org/xml/1.7.1/">
  <header><created date="2024-01-10" version="5.1.6"/></header>
  <objects>
    <object handle="_o3" change="1700000000" id="O0003">
      <file src="other.jpg" mime="image/jpeg" description="Andere Datei"/>
    </object>
  </objects>
</database>';
$pkg2 = $pkgDir . '/dup2.gpkg';
file_put_contents($pkg2, test_build_tar_gz([
    'data.gramps' => $xml2,
    'media/other.jpg' => $jpg,
]));
$log = [];
$imp2 = new GrampsImporter($pdo, true, $log, $mediaDir);
$stats2 = $imp2->run($pkg2, false);
test_ok('Zweiter GPKG-Import ohne Fehler', empty($stats2['errors']), json_encode($stats2['errors'] ?? []));
$m3 = test_row($pdo, "SELECT * FROM media WHERE gramps_id = 'O0003'");
test_ok('Dedup ueber media.checksum nutzt bestehende Datei', $m3 !== null && $m3['file_name'] === 'photo.jpg'
    && !is_file($mediaDir . '/other.jpg'));
unlink($pkg1);
unlink($pkg2);

/* ---------------------------------------------------------------- Cleanup */
echo "== Medien-Cleanup ==\n";
$dir = test_temp_dir('grampsweb_cleanup_files');
// Test-DB Medien leeren und kontrollierte Dateien anlegen
$pdo->exec('DELETE FROM media');
$pdo->exec('DELETE FROM trash');
file_put_contents($dir . '/.gitkeep', '');
file_put_contents($dir . '/.htaccess', 'deny');
file_put_contents($dir . '/keep.png', 'KEEP');
file_put_contents($dir . '/orphan.png', 'ORPHAN');
file_put_contents($dir . '/backup.png', 'BACKUP');
file_put_contents($dir . '/extra.bin', 'EXTRA');
file_put_contents($dir . '/in_trash.png', 'TRASH');
$pdo->prepare("INSERT INTO media (gramps_id, title, file_name, mime_type, checksum, updated_at) VALUES ('O0100', 'Keep', 'keep.png', 'image/png', ?, NOW())")
    ->execute([md5('KEEP')]);
$trashMediaId = (int)$pdo->query("SELECT id FROM media WHERE gramps_id = 'O0100'")->fetchColumn();
// Zweites Medium in den Papierkorb legen (Datei muss geschuetzt bleiben)
$pdo->prepare("INSERT INTO media (gramps_id, title, file_name, mime_type, checksum, updated_at) VALUES ('O0101', 'Trash', 'in_trash.png', 'image/png', ?, NOW())")
    ->execute([md5('TRASH')]);
$trashObjId = (int)$pdo->lastInsertId();
$tUser = ['id' => 1, 'username' => 'tester', 'display_name' => 'Tester', 'role' => 'admin'];
$tid = trash_delete_object($pdo, 'media', $trashObjId, $tUser);
test_ok('Medium in Papierkorb verschoben', $tid > 0 && test_count($pdo, 'trash') === 1);

$dry = media_cleanup_orphans($pdo, $dir, ['dry_run' => true]);
$dryNames = array_map(static function (array $f): string { return $f['name']; }, $dry['files']);
sort($dryNames);
test_ok('Dry-Run findet nur verwaiste Dateien', $dryNames === ['backup.png', 'extra.bin', 'orphan.png']
    && (int)$dry['deleted'] === 0 && is_file($dir . '/orphan.png'), implode(',', $dryNames));
test_ok('Dry-Run schuetzt referenzierte, Papierkorb- und versteckte Dateien',
    is_file($dir . '/keep.png') && is_file($dir . '/in_trash.png') && is_file($dir . '/.gitkeep'));

$backupDir = $dir . '_backup';
mkdir($backupDir, 0775, true);
file_put_contents($backupDir . '/backup.png', 'ALT');
$moved = media_cleanup_orphans($pdo, $dir, ['backup_dir' => $backupDir]);
test_ok('Backup-Verschiebung verschiebt Waisen kollisionsfrei',
    (int)$moved['moved'] === 3 && is_file($backupDir . '/backup.png') && is_file($backupDir . '/backup_1.png')
    && is_file($backupDir . '/orphan.png') && is_file($backupDir . '/extra.bin')
    && !is_file($dir . '/orphan.png'), json_encode($moved));
test_ok('Referenzierte und Papierkorb-Dateien bleiben beim Backup erhalten',
    is_file($dir . '/keep.png') && is_file($dir . '/in_trash.png'));

// Delete-Modus mit keep
file_put_contents($dir . '/orphan2.png', 'ORPHAN2');
file_put_contents($dir . '/keepfile.png', 'KEEPFILE');
$del = media_cleanup_orphans($pdo, $dir, ['keep' => ['keepfile.png']]);
test_ok('Cleanup loescht Waisen und beachtet keep',
    (int)$del['deleted'] === 1 && !is_file($dir . '/orphan2.png') && is_file($dir . '/keepfile.png')
    && is_file($dir . '/keep.png') && is_file($dir . '/in_trash.png'), json_encode($del));

test_ok('media_delete_file_if_unreferenced schuetzt referenzierte Datei',
    media_delete_file_if_unreferenced($pdo, 'keep.png', $dir) === false && is_file($dir . '/keep.png'));
file_put_contents($dir . '/single.png', 'SINGLE');
test_ok('media_delete_file_if_unreferenced loescht unbenutzte Datei',
    media_delete_file_if_unreferenced($pdo, 'single.png', $dir) === true && !is_file($dir . '/single.png'));
test_ok('media_delete_file_if_unreferenced lehnt ungueltige Namen ab',
    media_delete_file_if_unreferenced($pdo, '../keep.png', $dir) === false);

// Papierkorb endgueltig leeren loescht die Mediendatei
trash_purge($pdo, $tid, $tUser, $dir);
test_ok('Papierkorb-Leeren loescht Mediendatei', !is_file($dir . '/in_trash.png') && test_count($pdo, 'trash') === 0);
test_rmdir_recursive($backupDir);

echo "== Admin-Aktion: Medien-Waisen aufraeumen ==\n";
file_put_contents($mediaDir . '/ui_orphan.png', 'ORPHAN_UI');
$uiMoved = monitoring_cleanup_media_orphans($pdo, true);
$uiBackup = (string)($uiMoved['backup_dir'] ?? '');
test_ok('Backup-Verschiebung ueber Admin-Funktion',
    (int)$uiMoved['moved'] >= 1 && !is_file($mediaDir . '/ui_orphan.png')
    && $uiBackup !== '' && is_file($uiBackup . DIRECTORY_SEPARATOR . 'ui_orphan.png')
    && str_starts_with(str_replace('\\', '/', $uiBackup), str_replace('\\', '/', app_log_dir())));
if ($uiBackup !== '' && is_dir($uiBackup)) {
    test_rmdir_recursive($uiBackup);
}
file_put_contents($mediaDir . '/ui_orphan2.png', 'ORPHAN_UI2');
$uiDeleted = monitoring_cleanup_media_orphans($pdo, false);
test_ok('Direktes Loeschen ueber Admin-Funktion',
    (int)$uiDeleted['deleted'] >= 1 && !is_file($mediaDir . '/ui_orphan2.png'));
$uiNone = monitoring_cleanup_media_orphans($pdo, true);
test_ok('Ohne Waisen entsteht kein Backup und nichts wird geloescht',
    (int)$uiNone['moved'] === 0 && (int)$uiNone['deleted'] === 0 && empty($uiNone['backup_dir']));

test_finish();
