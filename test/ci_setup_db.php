<?php
/**
 * CI-/Testdatenbank vorbereiten: legt die per GRAMPS_TEST_DB_NAME
 * konfigurierte Datenbank neu an und laedt sql/schema.sql + ensureSchema().
 * Wird von der GitHub-Actions-CI vor dem PHP-Built-in-Server aufgerufen.
 * Aufruf: php test/ci_setup_db.php
 */
declare(strict_types=1);

require __DIR__ . '/test_lib.php';
require __DIR__ . '/../config.php';

$dbName = getenv('GRAMPS_TEST_DB_NAME');
if ($dbName === false || trim((string)$dbName) === '') {
    fwrite(STDERR, "GRAMPS_TEST_DB_NAME ist nicht gesetzt.\n");
    exit(1);
}
require __DIR__ . '/../includes/functions.php';
require __DIR__ . '/../includes/install_lib.php';

// Auf Datenbank-Verfuegbarkeit warten (CI-Service startet evtl. leicht verzoegert)
$admin = null;
for ($i = 0; $i < 40; $i++) {
    try {
        $admin = test_admin_pdo();
        break;
    } catch (Throwable $e) {
        usleep(500000);
    }
}
if ($admin === null) {
    fwrite(STDERR, "Keine Verbindung zu MySQL (DB_HOST=" . DB_HOST . ':' . DB_PORT . ").\n");
    exit(1);
}
$safe = str_replace('`', '', (string)$dbName);
$admin->exec("DROP DATABASE IF EXISTS `$safe`");
$admin->exec("CREATE DATABASE `$safe` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', DB_HOST, DB_PORT, $safe, DB_CHARSET);
$pdo = new PDO($dsn, DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
install_apply_schema($pdo, __DIR__ . '/../sql/schema.sql');
$tables = (int)$pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
echo "Testdatenbank '$safe' vorbereitet ($tables Tabellen).\n";
exit($tables === 60 ? 0 : 1);
