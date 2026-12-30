<?php
/**
 * Regressionstest fuer den Slice-Modus (Hoster ohne Hintergrundprozesse):
 * Erzeugt ein Synthetik-XML mit Familien und Ereignissen — mehr als TX_CHUNK
 * Objekte, damit import_job_slice() mehrmals laufen muss.
 * Argument 'conv': Handles nach Konvention "_" + gramps_id (wie xml_export.php);
 * ohne Argument: echte Gramps-Handles (="_"+hex, wie ein echter Gramps-Export).
 *
 *vor dem Fix: Jede Scheibe ist ein frischer Prozess; die Handle-Map aus
 * Durchlauf 1 fehlt in spaeteren Scheiben => pass2 verknuepfte NICHTS.
 * Nach dem Fix: pass2 lost jeden Handle lazy in der DB auf (lookupHandle),
 * unabhaengig davon, in welchem Prozess Durchlauf 1 lief.
 *
 * Geprueft werden: family_children, families.husband_id/wife_id,
 * event_participants, event_families. Am Ende wird alles wieder geloescht.
 */
require __DIR__ . '/../includes/functions.php';
require __DIR__ . '/../includes/import_jobs.php';
require __DIR__ . '/../includes/import_job_run.php';

$pdo = db();
import_jobs_ensure_schema($pdo);

/* ---------------------------------------------------- Testdatei erzeugen */
$NP = 600;   // Personen: 0..299 Eltern, 300..599 Kinder
$NF = 150;   // Familien
$NE = 750;   // Ereignisse: 600 Geburt + 150 Heirat

$hex = static fn(string $s): string => substr(md5($s), 0, 20);
// Modus 'conv': Handles nach Konvention "_" + gramps_id (wie xml_export.php),
// sonst echte Gramps-Handles (="_"+hex, wie ein echter Gramps-Export).
$conv = in_array('conv', $argv ?? [], true);
$handleP = static fn(int $i): string => $conv ? '_SLI' . sprintf('%04d', $i) : '_' . $hex("slperson$i");
$handleF = static fn(int $i): string => $conv ? '_SLF' . sprintf('%04d', $i) : '_' . $hex("slfam$i");
$handleE = static fn(int $i): string => $conv ? '_SLE' . sprintf('%04d', $i) : '_' . $hex("slevt$i");

$xml = __DIR__ . DIRECTORY_SEPARATOR . 'slice_links.xml';
$fh = fopen($xml, 'wb');
fwrite($fh, "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n");
fwrite($fh, "<database xmlns=\"http://gramps-project.org/xml/1.7.1/\">\n");
fwrite($fh, "<header><created date=\"2026-12-29T00:00:00+01:00\" version=\"test\"/><creator>test</creator></header>\n");
fwrite($fh, "<people>\n");
for ($i = 0; $i < $NP; $i++) {
    $gid = sprintf('SLI%04d', $i);
    $evBirth = $i;                    // Geburt 0..599
    fwrite($fh, "  <person handle=\"" . $handleP($i) . "\" id=\"$gid\" change=\"1798372043\">\n");
    fwrite($fh, "    <gender>" . ($i % 2 === 0 ? 'M' : 'F') . "</gender>\n");
    fwrite($fh, "    <name type=\"Birth Name\"><first>P$i</first><surname>Test</surname></name>\n");
    fwrite($fh, "    <eventref hlink=\"" . $handleE($evBirth) . "\" role=\"Birth\"/>\n");
    if ($i >= 300) {
        fwrite($fh, "    <childof hlink=\"" . $handleF($i - 300) . "\"/>\n");
    }
    fwrite($fh, "  </person>\n");
}
fwrite($fh, "</people>\n<families>\n");
for ($f = 0; $f < $NF; $f++) {
    $gid = sprintf('SLF%04d', $f);
    fwrite($fh, "  <family handle=\"" . $handleF($f) . "\" id=\"$gid\" change=\"1798372043\">\n");
    fwrite($fh, "    <father hlink=\"" . $handleP(2 * $f) . "\"/>\n");
    fwrite($fh, "    <mother hlink=\"" . $handleP(2 * $f + 1) . "\"/>\n");
    fwrite($fh, "    <childref hlink=\"" . $handleP(300 + $f) . "\"/>\n");
    fwrite($fh, "    <eventref hlink=\"" . $handleE(600 + $f) . "\" role=\"Marriage\"/>\n");
    fwrite($fh, "  </family>\n");
}
fwrite($fh, "</families>\n<events>\n");
for ($e = 0; $e < $NE; $e++) {
    $gid = sprintf('SLE%04d', $e);
    $type = $e < 600 ? 'birth' : 'marriage';
    fwrite($fh, "  <event handle=\"" . $handleE($e) . "\" id=\"$gid\" change=\"1798372043\">\n");
    fwrite($fh, "    <type>$type</type>\n");
    fwrite($fh, "    <dateval val=\"1900-01-01\"/>\n");
    fwrite($fh, "  </event>\n");
}
fwrite($fh, "</events>\n</database>\n");
fclose($fh);
echo "Testdatei: $xml (" . round(filesize($xml) / 1024) . " KB, " . ($NP + $NF + $NE) . " Objekte)\n";

/* ---------------------------------------------------- Job anlegen + Scheiben */
$dst = import_jobs_dir() . DIRECTORY_SEPARATOR . 'slice_links_test.xml';
copy($xml, $dst);

$pdo->prepare("INSERT INTO import_jobs (user_id, filename, path, replace_flag, wipe_flag, status, phase, processed, created_at) VALUES (?,?,?,?,?, 'queued', '', 0, NOW())")
    ->execute([1, 'slice_links_test.xml', $dst, 0, 0]);
$jobId = (int)$pdo->lastInsertId();
echo "Job $jobId angelegt (replace=0, wipe=0)\n";

$slices = 0;
for ($i = 0; $i < 30; $i++) {
    $st = $pdo->prepare('SELECT * FROM import_jobs WHERE id = ?');
    $st->execute([$jobId]);
    $job = $st->fetch();
    if ($job['status'] !== 'queued' && $job['status'] !== 'running') {
        break;
    }
    import_job_slice($job, 0); // Budget 0 => Abbruch am ersten Chunk-Rand (500 Objekte)
    $slices++;
    $st->execute([$jobId]);
    $job = $st->fetch();
    echo "  Scheibe $i: status={$job['status']} phase={$job['phase']} processed={$job['processed']}\n";
}
echo "Scheiben: $slices, final: {$job['status']}\n";
if ($job['status'] === 'failed') {
    echo "FEHLER: {$job['error']}\n";
    exit(1);
}
if ($job['status'] !== 'done') {
    echo "FEHLER: Job nach 30 Scheiben nicht fertig\n";
    exit(1);
}

/* ---------------------------------------------------- Verknuepfungen pruefen */
$q = static fn(string $sql) => (int)$pdo->query($sql)->fetchColumn();
$slP = "SELECT id FROM people WHERE gramps_id LIKE 'SLI%'";
$slF = "SELECT id FROM families WHERE gramps_id LIKE 'SLF%'";
$slE = "SELECT id FROM events WHERE gramps_id LIKE 'SLE%'";

$nPeople   = $q("SELECT COUNT(*) FROM people WHERE gramps_id LIKE 'SLI%'");
$nFams     = $q("SELECT COUNT(*) FROM families WHERE gramps_id LIKE 'SLF%'");
$nEvents   = $q("SELECT COUNT(*) FROM events WHERE gramps_id LIKE 'SLE%'");
$nChildren = $q("SELECT COUNT(*) FROM family_children WHERE family_id IN ($slF) AND child_id IN ($slP)");
$nParents  = $q("SELECT COUNT(*) FROM families WHERE gramps_id LIKE 'SLF%' AND husband_id IS NOT NULL AND wife_id IS NOT NULL");
$nPartic   = $q("SELECT COUNT(*) FROM event_participants WHERE event_id IN ($slE) AND person_id IN ($slP)");
$nEvFam    = $q("SELECT COUNT(*) FROM event_families WHERE event_id IN ($slE) AND family_id IN ($slF)");

$checks = [
    'personen'          => [$nPeople,   $NP],
    'familien'          => [$nFams,     $NF],
    'ereignisse'        => [$nEvents,   $NE],
    'family_children'   => [$nChildren, $NF],
    'Eltern je Familie' => [$nParents,  $NF],
    'event_participants'=> [$nPartic,   $NP],
    'event_families'    => [$nEvFam,    $NF],
];
$ok = true;
foreach ($checks as $name => [$got, $want]) {
    $mark = $got === $want ? 'OK ' : 'FEHLER';
    if ($got !== $want) { $ok = false; }
    echo "  $mark $name: $got / erwartet $want\n";
}

/* ---------------------------------------------------- Aufraeumen */
$pdo->exec("DELETE fc FROM family_children fc
            JOIN families f ON f.id = fc.family_id WHERE f.gramps_id LIKE 'SLF%'");
$pdo->exec("DELETE fc FROM family_children fc
            JOIN people p ON p.id = fc.child_id WHERE p.gramps_id LIKE 'SLI%'");
$pdo->exec("DELETE ep FROM event_participants ep
            JOIN events e ON e.id = ep.event_id WHERE e.gramps_id LIKE 'SLE%'");
$pdo->exec("DELETE ef FROM event_families ef
            JOIN events e ON e.id = ef.event_id WHERE e.gramps_id LIKE 'SLE%'");
$pdo->exec("DELETE pp FROM person_parentins pp
            JOIN people p ON p.id = pp.person_id WHERE p.gramps_id LIKE 'SLI%'");
$pdo->exec("DELETE FROM families WHERE gramps_id LIKE 'SLF%'");
$pdo->exec("DELETE FROM events WHERE gramps_id LIKE 'SLE%'");
$pdo->exec("DELETE FROM people WHERE gramps_id LIKE 'SLI%'");
$pdo->exec("DELETE FROM sync_handles WHERE gramps_id LIKE 'SL%'");
$pdo->exec("DELETE FROM import_jobs WHERE id = $jobId");
@unlink($dst);
@unlink($xml);
echo $ok ? "ERGEBNIS: OK\n" : "ERGEBNIS: NICHT OK\n";
exit($ok ? 0 : 1);