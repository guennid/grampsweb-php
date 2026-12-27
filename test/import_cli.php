<?php
/**
 * CLI-Test: fuehrt den Gramps-Import gegen eine Testdatei aus.
 * Aufruf: php test/import_cli.php [datei]
 */
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/gramps_import.php';

$file   = $argv[1] ?? __DIR__ . '/ingalls.xml';
$replace = ($argv[2] ?? 'true') !== 'false';
if (!file_exists($file)) {
    fwrite(STDERR, "Datei nicht gefunden: $file\n");
    exit(1);
}

try {
    $pdo = db();
    echo "DB verbunden: " . DB_NAME . "\n";
} catch (Throwable $t) {
    fwrite(STDERR, "DB-Fehler: " . $t->getMessage() . "\n");
    exit(1);
}

$log = [];
try {
    $stats = gramps_import($pdo, $file, $replace, false, $log);
    echo "--- Log ---\n";
    foreach ($log as $l) {
        echo $l . "\n";
    }
    echo "--- Statistik ---\n";
    foreach ($stats as $k => $v) {
        if (is_array($v)) {
            echo "$k: " . count($v) . "\n";
            foreach ($v as $e) {
                echo "   ! $e\n";
            }
        } else {
            echo "$k: $v\n";
        }
    }
} catch (Throwable $t) {
    fwrite(STDERR, "Import fehlgeschlagen: " . $t->getMessage() . "\n" . $t->getTraceAsString() . "\n");
    exit(1);
}