<?php
/** Erzeugt ein grosses Synthetik-Export-XML (1600 Personen) fuer Slice-Tests. */
$out = __DIR__ . DIRECTORY_SEPARATOR . 'big_export.xml';
$fh  = fopen($out, 'wb');
fwrite($fh, "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n");
fwrite($fh, "<database xmlns=\"http://gramps-project.org/xml/1.7.1/\">\n");
fwrite($fh, "<header><created date=\"2026-12-29T00:00:00+01:00\" version=\"test\"/><creator>test</creator></header>\n");
fwrite($fh, "<people>\n");
for ($i = 0; $i < 1600; $i++) {
    $id = sprintf('I%04d', $i);
    fwrite($fh, "  <person handle=\"_$id\" id=\"$id\" change=\"1798372043\">\n");
    fwrite($fh, "    <gender>M</gender>\n");
    fwrite($fh, "    <name type=\"Birth Name\"><first>P" . $i . "</first><surname>Test</surname></name>\n");
    fwrite($fh, "  </person>\n");
}
fwrite($fh, "</people>\n</database>\n");
fclose($fh);
echo "geschrieben: $out (" . round(filesize($out) / 1024) . " KB)\n";