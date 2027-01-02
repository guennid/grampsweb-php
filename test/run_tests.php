<?php
/**
 * Zentrale Testausfuehrung (PHP 7.4+):
 *   php test/run_tests.php
 *
 * Fuehrt die isolierten Tests (Import, Medien, CRUD) in eigenen Prozessen
 * mit temporaeren Datenbanken/Medienordnern aus. Ist GRAMPS_TEST_BASE gesetzt
 * (z. B. in der CI mit PHP-Built-in-Server), laeuft zusaetzlich der
 * WebSync-End-to-End-Test. Mit --all wird WebSync auch ohne Env versucht.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Nur CLI\n");
}

$root = __DIR__;
$isolated = [
    'Import-Test' => 'import_test.php',
    'Medien-Test' => 'media_test.php',
    'CRUD-Test'   => 'crud_test.php',
    'Such-/UI-Test' => 'search_ui_test.php',
    'Datenschutz-Test' => 'privacy_test.php',
    'Medien-Galerie-Test' => 'media_gallery_test.php',
    'Fehlerbehandlungs-Test' => 'error_handling_test.php',
    'Karten-Test' => 'map_test.php',
    'DNA-Test' => 'dna_test.php',
    'DNA-Import-/Leeds-Test' => 'dna_import_test.php',
    'WebSync-Queue-Test' => 'websync_queue_test.php',
    'Dubletten-Test' => 'duplicates_test.php',
    'Installer-Test' => 'install_test.php',
    'Sprach-Test' => 'lang_test.php',
    'Backup-/Housekeeping-Test' => 'backup_test.php',
    'Sync-Handles-Test' => 'sync_handles_test.php',
    'Optimierungs-Test' => 'optimizations_test.php',
    'Erweiterungs-Test' => 'extensions_test.php',
];
$runWebsync = getenv('GRAMPS_TEST_BASE') !== false && getenv('GRAMPS_TEST_BASE') !== ''
    || in_array('--all', $argv ?? [], true);
if ($runWebsync) {
    $isolated['WebSync-Test'] = 'websync_test.php';
}

$failed = [];
foreach ($isolated as $label => $script) {
    echo "\n========== $label ($script) ==========\n";
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . DIRECTORY_SEPARATOR . $script) . ' 2>&1';
    passthru($cmd, $code);
    if ($code !== 0) {
        $failed[] = $label;
        echo "!!! $label fehlgeschlagen (Exit-Code $code)\n";
    }
}

echo "\n========== Zusammenfassung ==========\n";
$total = count($isolated);
$ok = $total - count($failed);
echo "$ok/$total Testgruppen erfolgreich\n";
if ($failed) {
    echo 'Fehlgeschlagen: ' . implode(', ', $failed) . "\n";
    exit(1);
}
echo "Alle Tests erfolgreich.\n";
exit(0);
