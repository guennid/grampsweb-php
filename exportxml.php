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
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/xml_export.php';
require_login();

$withMedia = (($_GET['media'] ?? '0') === '1');
$content = grampsweb_export_xml(db(), $withMedia);

// ------------------------------------------------------------------
// Ausgabe
// ------------------------------------------------------------------
if (php_sapi_name() === 'cli') {
    file_put_contents(
        __DIR__ . '/_export_test' . ($withMedia ? '_media' : '') . '.xml',
        $content
    );
    exit;
}

$filename = 'gramps-export' . ($withMedia ? '-media' : '') . '-' . date('Y-m-d') . '.xml';
header('Content-Type: application/xml; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . strlen($content));
echo $content;