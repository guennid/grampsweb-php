<?php
/**
 * Gramps-XML-Export (Download/CLI): Duenner Wrapper um die Funktion
 * grampsweb_export_xml() aus includes/xml_export.php.
 *
 * ?media=1  : Medienobjekte und ihre Referenzen mitexportieren
 * Default   : reiner Datenaustausch ohne Medien
 *
 * Die Ausgabe deckt sich mit dem Vokabular von includes/gramps_import.php
 * und kann daher sowohl mit unserem Importer als auch mit Gramps selbst
 * wieder eingelesen werden.
 *
 * Der Export laeuft ueber eine Temp-Datei (Streaming): grosse Baeue
 * erzeugen sonst eine XML-Zeilen-Millionensammlung im Speicher -> OOM.
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/xml_export.php';
require_login();
if (is_privacy_restricted()) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo L('privacy.export_denied');
    exit;
}

$withMedia = (($_GET['media'] ?? '0') === '1');

// ------------------------------------------------------------------
 // Export in Temp-Datei schreiben (speicherschonend)
// ------------------------------------------------------------------
$tmpPath = tempnam(sys_get_temp_dir(), 'gwxml');
$fh = fopen($tmpPath, 'wb');
if ($fh === false) {
    http_response_code(500);
    echo 'Temp-Datei nicht oeffenbar.';
    exit;
}
grampsweb_export_xml(db(), $withMedia, $fh);
fclose($fh);

if (php_sapi_name() === 'cli') {
    rename($tmpPath, __DIR__ . '/_export_test' . ($withMedia ? '_media' : '') . '.xml');
    exit;
}

$filename = 'gramps-export' . ($withMedia ? '-media' : '') . '-' . date('Y-m-d') . '.xml';
header('Content-Type: application/xml; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . (string)filesize($tmpPath));

$in = fopen($tmpPath, 'rb');
while (!feof($in)) {
    $chunk = fread($in, 262144);
    if ($chunk !== false && $chunk !== '') {
        echo $chunk;
        flush();
    }
}
fclose($in);
unlink($tmpPath);