<?php
/**
 * Export aller Medien-Dateien (aus der media-Tabelle) als ZIP-Archiv.
 *
 * Die ZIP-Erzeugung erfolgt in reinem PHP (Store-Methode ohne Kompression,
 * UTF-8-Flag fuer Umlaute in Dateinamen), da die zip-Extension nicht
 * garantiert geladen ist.
 */
require_once __DIR__ . '/includes/functions.php';
require_login();
if (is_privacy_restricted()) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo L('privacy.export_denied');
    exit;
}

$db = db();
$names = [];
foreach ($db->query('SELECT file_name FROM media')->fetchAll() as $r) {
    $n = trim((string)$r['file_name']);
    if ($n !== '' && !isset($names[$n])) {
        $names[$n] = true;
    }
}
$dir = media_dir();
$files = [];
foreach (array_keys($names) as $n) {
    if (is_file($dir . '/' . $n)) {
        $files[] = $n;
    }
}

/* ---------------------------------------------------------- ZIP (Store) */

/** DOS-Datum/-Zeit fuer ein Unix-Timestamp */
function gw_zip_dos(int $ts): array
{
    $t = getdate($ts);
    $date = (($t['year'] - 1980) << 9) | ($t['mon'] << 5) | $t['mday'];
    $time = ($t['hours'] << 11) | ($t['minutes'] << 5) | (int)($t['seconds'] / 2);
    return [$time, $date];
}

/** Baut ein ZIP-Archiv (Methode "store") aus $files im Verzeichnis $dir */
function gw_zip_build(string $dir, array $files): string
{
    $local = '';
    $central = '';
    $offset = 0;
    foreach ($files as $name) {
        $path = $dir . '/' . $name;
        $data = (string)file_get_contents($path);
        $crc = crc32($data);
        $size = strlen($data);
        [$time, $date] = gw_zip_dos((int)filemtime($path));
        $nlen = strlen($name);

        // Local File Header: Signatur, Version 2.0, Flags (UTF-8), Methode 0,
        // Zeit, Datum, CRC, kompr. Groesse, unkompr. Groesse, Namenslaenge, Extra
        $local .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, $time, $date,
                       $crc, $size, $size, $nlen, 0)
                  . $name . $data;

        // Central Directory Header: Signatur, Version erstellt/gebraucht,
        // Flags, Methode, Zeit, Datum, CRC, Groessen, Laengen, Disk/Attribute, Offset
        $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, 0, $time, $date,
                         $crc, $size, $size, $nlen, 0, 0, 0, 0, 0, $offset)
                    . $name;

        $offset += 30 + $nlen + $size;
    }

    $n = count($files);
    // End of Central Directory: Offset = Ende der lokalen Daten (Start des zentralen Verzeichnisses)
    $eocd = pack('VvvvvVVv', 0x06054b50, 0, 0, $n, $n, strlen($central), $offset, 0);

    return $local . $central . $eocd;
}

$zip = gw_zip_build($dir, $files);

if (php_sapi_name() === 'cli') {
    file_put_contents(__DIR__ . '/_export_test.zip', $zip);
    echo count($files) . " Datei(en) ins ZIP geschrieben\n";
    exit;
}

$filename = 'medien-' . date('Y-m-d') . '.zip';
header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . strlen($zip));
echo $zip;