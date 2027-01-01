<?php
/**
 * GEDCOM-7.0-Export: schreibt alle Daten der Datenbank als .ged-Datei.
 * Enthaelt Personen, Familien, Quellen, Archive, Notizen und Medien.
 */
require_once __DIR__ . '/includes/functions.php';
require_login();
if (is_privacy_restricted()) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo L('privacy.export_denied');
    exit;
}

// GEDCOM-Version: ?v=551 fuer 5.5.1, sonst 7.0 (Standard)
$gedVersion = (($_GET['v'] ?? '') === '551') ? '551' : '7';

// ------------------------------------------------------------------
// Hilfsfunktionen
// ------------------------------------------------------------------

/** GEDCOM-Monate (englisch, Pflicht nach Spezifikation) */
const GED_MONTHS = ['JAN','FEB','MAR','APR','MAY','JUN','JUL','AUG','SEP','OCT','NOV','DEC'];

/** ISO-Datum -> "10 JAN 1836"; Rohdatum mit ca./vor/nach -> ABT/BEF/AFT */
function ged_date(?string $val, ?string $raw): string
{
    if ($val && $val !== '0000-00-00') {
        $ts = strtotime($val);
        if ($ts) {
            return date('j', $ts) . ' ' . GED_MONTHS[(int)date('n', $ts) - 1] . ' ' . date('Y', $ts);
        }
    }
    if ($raw) {
        $r = trim($raw);
        if (preg_match('/^(ca\.?|um|about|circa)\s+(.+)$/iu', $r, $m)) {
            return 'ABT ' . $m[2];
        }
        if (preg_match('/^(vor|before)\s+(.+)$/iu', $r, $m)) {
            return 'BEF ' . $m[2];
        }
        if (preg_match('/^(nach|after)\s+(.+)$/iu', $r, $m)) {
            return 'AFT ' . $m[2];
        }
        return $r;
    }
    return '';
}

/** Deutscher/englischer Ereignistyp -> GEDCOM-Tag */
function ged_event_tag(string $type): string
{
    static $map = [
        'geburt' => 'BIRT', 'birth' => 'BIRT',
        'tod' => 'DEAT', 'death' => 'DEAT', 'died' => 'DEAT',
        'heirat' => 'MARR', 'marriage' => 'MARR', 'married' => 'MARR',
        'taufe' => 'CHR', 'baptism' => 'CHR', 'christening' => 'CHR',
        'einscherung' => 'EVEN', 'urne' => 'CREM', 'cremation' => 'CREM',
        'einwoergerung' => 'IMMI', 'immigration' => 'IMMI',
        'auswanderung' => 'EMIG', 'emigration' => 'EMIG',
        'beruf' => 'OCCU', 'occupation' => 'OCCU',
    ];
    $key = mb_strtolower(trim($type));
    return $map[$key] ?? 'EVEN';
}

/** Mehrzeilige Texte als VALUE + CONT-Zeilen */
function ged_text_lines(string $text, int $contLevel): array
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $parts = explode("\n", $text);
    $out = [];
    $first = true;
    foreach ($parts as $p) {
        if ($first) {
            $out[] = $p;
            $first = false;
        } else {
            $out[] = $contLevel . ' CONT ' . $p;
        }
    }
    return $out;
}

// ------------------------------------------------------------------
// Daten laden
// ------------------------------------------------------------------
$db  = db();
$lines = [];
$add = function (string $l) use (&$lines): void { $lines[] = $l; };

// Index der Referenzen
$personById = [];
foreach ($db->query('SELECT * FROM people')->fetchAll() as $p) {
    $personById[(int)$p['id']] = $p;
}
$famByPerson = [];   // person_id => ['child'=>[], 'spouse'=>[]]
foreach ($db->query('SELECT * FROM families')->fetchAll() as $f) {
    if ($f['husband_id']) { $famByPerson[(int)$f['husband_id']]['spouse'][] = $f; }
    if ($f['wife_id'])     { $famByPerson[(int)$f['wife_id']]['spouse'][] = $f; }
}
$childFams = [];     // person_id => families
$st = $db->query('SELECT family_id, child_id FROM family_children');
foreach ($st->fetchAll() as $r) { $childFams[(int)$r['child_id']][] = (int)$r['family_id']; }

$namesByPerson = [];
$st = $db->query('SELECT * FROM person_names ORDER BY id');
foreach ($st->fetchAll() as $r) { $namesByPerson[(int)$r['person_id']][] = $r; }

$notesByPerson = [];   // notes.person_id
foreach ($db->query('SELECT * FROM notes')->fetchAll() as $n) {
    if ($n['person_id']) { $notesByPerson[(int)$n['person_id']][] = $n; }
}
$notesByRef = [];      // note_links
$st = $db->query('SELECT * FROM note_links');
foreach ($st->fetchAll() as $r) { $notesByRef[$r['ref_type'] . ':' . (int)$r['ref_id']][] = (int)$r['note_id']; }
$noteById = [];
foreach ($db->query('SELECT * FROM notes')->fetchAll() as $n) { $noteById[(int)$n['id']] = $n; }

$citsByPerson = [];    // citation_id pro Person (person_citations oder citations.person_id)
$st = $db->query('SELECT person_id, citation_id FROM person_citations');
foreach ($st->fetchAll() as $r) { $citsByPerson[(int)$r['person_id']][] = (int)$r['citation_id']; }
$st = $db->query('SELECT id, person_id FROM citations WHERE person_id IS NOT NULL');
foreach ($st->fetchAll() as $r) {
    if (!in_array((int)$r['id'], $citsByPerson[(int)$r['person_id']] ?? [], true)) {
        $citsByPerson[(int)$r['person_id']][] = (int)$r['id'];
    }
}
$citById = [];
foreach ($db->query('SELECT * FROM citations')->fetchAll() as $c) { $citById[(int)$c['id']] = $c; }

$mediaByPerson = [];
$st = $db->query('SELECT * FROM media WHERE person_id IS NOT NULL');
foreach ($st->fetchAll() as $r) { $mediaByPerson[(int)$r['person_id']][] = $r; }

$attrsByRef = [];
$st = $db->query('SELECT * FROM attributes');
foreach ($st->fetchAll() as $r) { $attrsByRef[$r['ref_type'] . ':' . (int)$r['ref_id']][] = $r; }

$assocs = [];
$st = $db->query('SELECT * FROM person_associations');
foreach ($st->fetchAll() as $r) { $assocs[(int)$r['person_id']][] = $r; }

$eventsByPerson = [];
$st = $db->query('SELECT * FROM events');
$places = [];
foreach ($db->query('SELECT * FROM places')->fetchAll() as $p) { $places[(int)$p['id']] = $p; }
$st = $db->query('SELECT * FROM event_participants');
$parts = [];
foreach ($st->fetchAll() as $r) { $parts[(int)$r['event_id']][] = (int)$r['person_id']; }
foreach ($db->query('SELECT * FROM events')->fetchAll() as $ev) {
    foreach ($parts[(int)$ev['id']] ?? [] as $pid) {
        $eventsByPerson[$pid][] = $ev;
    }
}

// ------------------------------------------------------------------
// HEAD
// ------------------------------------------------------------------
$add('0 HEAD');
$add('1 SOUR GrampsWeb-PHP');
$add('1 DEST ANY');
$add('1 GEDC');
$add('2 VERS ' . ($gedVersion === '551' ? '5.5.1' : '7.0'));
$add('2 FORM LINEAGE-LINKED');
$add('1 CHAR UTF-8');

// ------------------------------------------------------------------
// REPO- und SOUR-Datensaetze
// ------------------------------------------------------------------
foreach ($db->query('SELECT * FROM repositories ORDER BY id')->fetchAll() as $r) {
    $add('0 @' . $r['gramps_id'] . '@ REPO');
    $add('1 NAME ' . $r['name']);
}
foreach ($db->query('SELECT * FROM sources ORDER BY id')->fetchAll() as $s) {
    $add('0 @' . $s['gramps_id'] . '@ SOUR');
    if ($s['title'])       { $add('1 TITL ' . $s['title']); }
    if ($s['author'])      { $add('1 AUTH ' . $s['author']); }
    if ($s['publication']) { $add('1 PUBL ' . $s['publication']); }
    if ($s['repository_id']) {
        $repo = $db->prepare('SELECT gramps_id FROM repositories WHERE id = ?');
        $repo->execute([$s['repository_id']]);
        $rg = $repo->fetchColumn();
        if ($rg) { $add('2 REPO @' . $rg . '@'); }
    }
    if ($s['call_number']) { $add('3 CALL ' . $s['call_number']); }
}

// ------------------------------------------------------------------
// NOTE- und OBJE-Datensaetze
// ------------------------------------------------------------------
foreach ($db->query('SELECT * FROM notes ORDER BY id')->fetchAll() as $n) {
    $add('0 @' . $n['gramps_id'] . '@ NOTE');
    foreach (ged_text_lines($n['text'], 1) as $i => $t) {
        $add($i === 0 ? ('1 NOTE ' . $t) : ('1 CONT ' . $t));
    }
}
foreach ($db->query('SELECT * FROM media ORDER BY id')->fetchAll() as $m) {
    $add('0 @' . $m['gramps_id'] . '@ OBJE');
    if ($gedVersion === '551') {
        // 5.5.1: TITL ist Unterebene von FILE (Ebene 2)
        if ($m['file_name']) {
            $add('1 FILE ' . $m['file_name']);
            $ext = strtolower(pathinfo($m['file_name'], PATHINFO_EXTENSION));
            if ($ext) { $add('2 FORM ' . $ext); }
            if ($m['title']) { $add('2 TITL ' . $m['title']); }
        }
    } else {
        if ($m['title']) { $add('1 TITL ' . $m['title']); }
        if ($m['file_name']) {
            $add('1 FILE ' . $m['file_name']);
            $ext = strtolower(pathinfo($m['file_name'], PATHINFO_EXTENSION));
            if ($ext) { $add('2 FORM ' . $ext); }
        }
    }
}

// ------------------------------------------------------------------
// INDI
// ------------------------------------------------------------------
foreach ($db->query('SELECT * FROM people ORDER BY id')->fetchAll() as $p) {
    $pid = (int)$p['id'];
    $add('0 @' . $p['gramps_id'] . '@ INDI');

    // Namen (mehrfache aus person_names, sonst Hauptname)
    $pn = $namesByPerson[$pid] ?? [];
    if (!$pn) {
        $pn = [[
            'given_names' => $p['given_name'], 'surname' => $p['surname'],
            'prefix' => $p['prefix'], 'suffix' => '', 'name_type' => 'Birth Name',
        ]];
    }
    foreach ($pn as $n) {
        $given = trim($n['given_names']);
        $surn  = trim($n['surname']);
        $val   = trim($given . ($surn !== '' ? ' /' . $surn . '/' : ''));
        $add('1 NAME ' . ($val !== '' ? $val : $n['name_type']));
        if ($n['prefix']) { $add('2 NPFX ' . $n['prefix']); }
        if ($given)       { $add('2 GIVN ' . $given); }
        if ($surn)        { $add('2 SURN ' . $surn); }
        if ($n['suffix']) { $add('2 NSFX ' . $n['suffix']); }
    }

    if ($p['sex'] && $p['sex'] !== 'U') { $add('1 SEX ' . $p['sex']); }

    // Geburt/Tod aus Personenfeldern
    $bd = ged_date($p['birth_date'], $p['birth_date_raw']);
    if ($bd || $p['birth_place']) {
        $add('1 BIRT');
        if ($bd) { $add('2 DATE ' . $bd); }
        if ($p['birth_place']) { $add('2 PLAC ' . $p['birth_place']); }
    }
    $dd = ged_date($p['death_date'], $p['death_date_raw']);
    if ($dd || $p['death_place']) {
        $add('1 DEAT');
        if ($dd) { $add('2 DATE ' . $dd); }
        if ($p['death_place']) { $add('2 PLAC ' . $p['death_place']); }
    }

    // Weitere Ereignisse (Geburt/Tod/Heirat sind ueber Felder abgedeckt)
    foreach ($eventsByPerson[$pid] ?? [] as $ev) {
        $tag = ged_event_tag($ev['event_type']);
        if (in_array($tag, ['BIRT', 'DEAT', 'MARR'], true)) { continue; }
        $add('1 ' . $tag);
        if ($tag === 'EVEN' && $ev['event_type']) { $add('2 TYPE ' . $ev['event_type']); }
        $ed = ged_date($ev['date_val'], $ev['date_raw']);
        if ($ed) { $add('2 DATE ' . $ed); }
        if ($ev['place_id'] && isset($places[(int)$ev['place_id']])) {
            $add('2 PLAC ' . $places[(int)$ev['place_id']]['name']);
        }
    }

    // Familien
    foreach ($childFams[$pid] ?? [] as $fid) {
        $f = $db->query('SELECT gramps_id FROM families WHERE id = ' . (int)$fid)->fetch();
        if ($f) { $add('1 FAMC @' . $f['gramps_id'] . '@'); }
    }
    foreach ($famByPerson[$pid]['spouse'] ?? [] as $f) {
        $add('1 FAMS @' . $f['gramps_id'] . '@');
    }

    // Assoziationen
    foreach ($assocs[$pid] ?? [] as $a) {
        $other = $personById[(int)$a['other_id']] ?? null;
        if ($other) {
            $add('1 ASSN @' . $other['gramps_id'] . '@');
            if ($a['assoc_type']) { $add('2 TYPE ' . $a['assoc_type']); }
        }
    }

    // Attribute
    foreach ($attrsByRef['person:' . $pid] ?? [] as $a) {
        $add('1 ATTR ' . ($a['attr_type'] ?: 'Description'));
        if ($a['attr_value']) { $add('2 VALUE ' . $a['attr_value']); }
    }

    // Notizen
    $noteIds = array_merge(
        array_column($notesByPerson[$pid] ?? [], 'id'),
        $notesByRef['person:' . $pid] ?? []
    );
    foreach (array_unique($noteIds) as $nid) {
        if (isset($noteById[(int)$nid])) { $add('1 NOTE @' . $noteById[(int)$nid]['gramps_id'] . '@'); }
    }

    // Quellenzitate
    foreach ($citsByPerson[$pid] ?? [] as $cid) {
        $c = $citById[(int)$cid] ?? null;
        if (!$c || !$c['source_id']) { continue; }
        $src = $db->query('SELECT gramps_id FROM sources WHERE id = ' . (int)$c['source_id'])->fetch();
        if (!$src) { continue; }
        $add('1 SOUR @' . $src['gramps_id'] . '@');
        if ($c['page']) { $add('2 PAGE ' . $c['page']); }
        if ($c['text']) { $add('2 TEXT ' . $c['text']); }
    }

    // Medien
    foreach ($mediaByPerson[$pid] ?? [] as $m) {
        $add('1 OBJE @' . $m['gramps_id'] . '@');
    }
}

// ------------------------------------------------------------------
// FAM
// ------------------------------------------------------------------
foreach ($db->query('SELECT * FROM families ORDER BY id')->fetchAll() as $f) {
    $fid = (int)$f['id'];
    $add('0 @' . $f['gramps_id'] . '@ FAM');
    if ($f['husband_id']) { $add('1 HUSB @' . $personById[(int)$f['husband_id']]['gramps_id'] . '@'); }
    if ($f['wife_id'])     { $add('1 WIFE @' . $personById[(int)$f['wife_id']]['gramps_id'] . '@'); }
    $md = ged_date($f['marriage_date'], $f['marriage_date_raw'] ?? null);
    if ($md || $f['marriage_place']) {
        $add('1 MARR');
        if ($md) { $add('2 DATE ' . $md); }
        if ($f['marriage_place']) { $add('2 PLAC ' . $f['marriage_place']); }
    }
    $st = $db->prepare('SELECT child_id FROM family_children WHERE family_id = ? ORDER BY child_id');
    $st->execute([$fid]);
    foreach ($st->fetchAll() as $r) {
        $ch = $personById[(int)$r['child_id']] ?? null;
        if ($ch) { $add('1 CHIL @' . $ch['gramps_id'] . '@'); }
    }
    foreach ($attrsByRef['family:' . $fid] ?? [] as $a) {
        $add('1 ATTR ' . ($a['attr_type'] ?: 'Description'));
        if ($a['attr_value']) { $add('2 VALUE ' . $a['attr_value']); }
    }
    foreach ($notesByRef['family:' . $fid] ?? [] as $nid) {
        if (isset($noteById[(int)$nid])) { $add('1 NOTE @' . $noteById[(int)$nid]['gramps_id'] . '@'); }
    }
}

// ------------------------------------------------------------------
// TRLR + Ausgabe
// ------------------------------------------------------------------
$add('0 TRLR');

$content = implode("\r\n", $lines) . "\r\n";

if (php_sapi_name() === 'cli') {
    file_put_contents(__DIR__ . '/_export_test' . ($gedVersion === '551' ? '_551' : '_7') . '.ged', $content);
    exit;
}

$filename = 'export' . ($gedVersion === '551' ? '-5.5.1' : '') . '-' . date('Y-m-d') . '.ged';
header('Content-Type: application/x-gedcom; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . strlen($content));
echo $content;