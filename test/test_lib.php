<?php
/**
 * Gemeinsame Helfer fuer die automatisierten CLI-Tests (PHP 7.4+).
 *
 * Testskripte, die eine isolierte Datenbank brauchen, setzen VOR dem Laden
 * von includes/functions.php die Umgebungsvariablen:
 *   GRAMPS_TEST_DB_NAME=<zufaelliger Name>  (wird in config.php ausgewertet)
 *   GRAMPS_TEST_MEDIA_DIR=<temporaerer Ordner>
 * und legen die Datenbank danach mit test_create_temp_db() an.
 * Am Ende raeumt test_finish() Datenbank und temporaere Ordner auf.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Nur CLI\n");
}

error_reporting(E_ALL);
ini_set('display_errors', '1');

$GLOBALS['__t_pass'] = 0;
$GLOBALS['__t_fail'] = 0;
$GLOBALS['__t_dbs'] = [];
$GLOBALS['__t_dirs'] = [];

// Fehlerlog-Dateien der Tests nicht im Live-/Repo-Ordner anlegen
$__testLogDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR
    . 'grampsweb_test_logs_' . getmypid() . '_' . bin2hex(random_bytes(3));
putenv('GRAMPS_LOG_DIR=' . $__testLogDir);
putenv('GRAMPS_BACKUP_DIR=' . $__testLogDir . DIRECTORY_SEPARATOR . 'backups');
$GLOBALS['__t_dirs'][] = $__testLogDir;

/** Einzelne Pruefung protokollieren. */
function test_ok(string $name, bool $cond, string $detail = ''): void
{
    if ($cond) {
        $GLOBALS['__t_pass']++;
        echo "  OK    $name\n";
    } else {
        $GLOBALS['__t_fail']++;
        echo "  FAIL  $name" . ($detail !== '' ? "  [$detail]" : '') . "\n";
    }
}

/** Zaehler fuer den Abschluss. */
function test_summary(): int
{
    $p = (int)$GLOBALS['__t_pass'];
    $f = (int)$GLOBALS['__t_fail'];
    echo "\n=============================================\n";
    echo "Ergebnis: $p OK, $f FAIL\n";
    return $f === 0 ? 0 : 1;
}

/** Eindeutiger Name fuer eine temporaere Testdatenbank. */
function test_temp_db_name(string $prefix = 'grampsweb_test'): string
{
    return $prefix . '_' . getmypid() . '_' . bin2hex(random_bytes(3));
}

/** PDO-Verbindung zum MySQL-Server ohne Datenbankauswahl (fuer CREATE/DROP DATABASE). */
function test_admin_pdo(): PDO
{
    $dsn = sprintf('mysql:host=%s;port=%s;charset=%s', DB_HOST, DB_PORT, DB_CHARSET);
    return new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

/**
 * Legt eine temporaere Testdatenbank an (Name muss vorher per
 * GRAMPS_TEST_DB_NAME in config.php gesetzt worden sein) und liefert PDO.
 */
function test_create_temp_db(string $dbName): PDO
{
    $admin = test_admin_pdo();
    $admin->exec('CREATE DATABASE `' . str_replace('`', '', $dbName) . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $GLOBALS['__t_dbs'][] = $dbName;
    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', DB_HOST, DB_PORT, $dbName, DB_CHARSET);
    return new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

/** Schema (sql/schema.sql) + Laufzeit-Schema (ensureSchema) in die Test-DB laden. */
function test_load_schema(PDO $pdo): void
{
    $sql = (string)file_get_contents(__DIR__ . '/../sql/schema.sql');
    $sql = (string)preg_replace('/^\s*--.*$/m', '', $sql);
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
        $pdo->exec($stmt);
    }
    require_once __DIR__ . '/../includes/gramps_import.php';
    $log = [];
    $imp = new GrampsImporter($pdo, false, $log);
    $imp->ensureSchema();
}

/** Legt einen temporaeren Ordner an, der am Ende rekursiv geloescht wird. */
function test_temp_dir(string $prefix = 'grampsweb_test_media'): string
{
    $dir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . $prefix . '_' . getmypid() . '_' . bin2hex(random_bytes(3));
    if (!mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Temp-Ordner konnte nicht angelegt werden: ' . $dir);
    }
    $GLOBALS['__t_dirs'][] = $dir;
    return $dir;
}

function test_rmdir_recursive(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = scandir($dir);
    if (!is_array($items)) {
        return;
    }
    foreach ($items as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $entry;
        if (is_dir($p)) {
            test_rmdir_recursive($p);
        } else {
            @unlink($p);
        }
    }
    @rmdir($dir);
}

/** Aufraeumen: temporaere Datenbanken und Ordner entfernen. */
function test_cleanup(): void
{
    if (!empty($GLOBALS['__t_dbs'])) {
        try {
            $admin = test_admin_pdo();
            foreach ($GLOBALS['__t_dbs'] as $db) {
                $admin->exec('DROP DATABASE IF EXISTS `' . str_replace('`', '', (string)$db) . '`');
            }
        } catch (Throwable $e) {
            fwrite(STDERR, 'WARN Test-DB-Aufraeumen: ' . $e->getMessage() . "\n");
        }
        $GLOBALS['__t_dbs'] = [];
    }
    foreach ($GLOBALS['__t_dirs'] as $dir) {
        test_rmdir_recursive((string)$dir);
    }
    $GLOBALS['__t_dirs'] = [];
}

register_shutdown_function('test_cleanup');

/** Testskript sauber beenden (raeumt auf und setzt Exit-Code). */
function test_finish(): void
{
    $rc = test_summary();
    test_cleanup();
    exit($rc);
}

/** Tabellen-Zeilen zaehlen. */
function test_count(PDO $pdo, string $table, string $where = '', array $params = []): int
{
    $sql = 'SELECT COUNT(*) FROM `' . str_replace('`', '', $table) . '`';
    if ($where !== '') {
        $sql .= ' WHERE ' . $where;
    }
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return (int)$st->fetchColumn();
}

/** Erste Zeile als assoziatives Array oder null. */
function test_row(PDO $pdo, string $sql, array $params = []): ?array
{
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

/** Komplette Test-Datei lesen. */
function test_fixture(string $name): string
{
    return __DIR__ . DIRECTORY_SEPARATOR . $name;
}
