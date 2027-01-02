<?php
/**
 * Gramps-Paket-Export (.gpkg): Gramps-XML + alle Medien als tar.gz.
 * Aufruf: exportgpkg.php
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/gpkg_export.php';
require_login();
if (is_privacy_restricted()) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo L('privacy.export_denied');
    exit;
}

$tmpPath = tempnam(sys_get_temp_dir(), 'gwgpkg');
if ($tmpPath === false) {
    http_response_code(500);
    echo L('export.gpkg_error');
    exit;
}
@unlink($tmpPath);
$res = gpkg_build_archive(db(), $tmpPath);
if (empty($res['ok'])) {
    if (php_sapi_name() === 'cli') {
        fwrite(STDERR, 'GPKG-Fehler: ' . (string)$res['error'] . "\n");
        exit(1);
    }
    @unlink($tmpPath);
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo L('export.gpkg_error') . ' ' . $res['error'];
    exit;
}

if (php_sapi_name() === 'cli') {
    @rename($tmpPath, __DIR__ . '/_export_test.gpkg');
    exit(0);
}

$filename = 'gramps-paket-' . date('Y-m-d') . '.gpkg';
header('Content-Type: application/gzip');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . (string)filesize($tmpPath));
header('X-Content-Type-Options: nosniff');
$in = fopen($tmpPath, 'rb');
if ($in !== false) {
    while (!feof($in)) {
        $chunk = fread($in, 262144);
        if ($chunk !== false && $chunk !== '') {
            echo $chunk;
            flush();
        }
    }
    fclose($in);
}
@unlink($tmpPath);
exit;
