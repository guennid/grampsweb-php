<?php
/**
 * CSV-Export: exportiert eine Wahl-Entitaet (Personen, Familien, Ereignisse,
 * Orte, Quellen, Zitate, Notizen, Repositories, Medien) als CSV-Datei.
 *
 * Trennzeichen ';' + UTF-8-BOM, damit die Datei direkt in Excel (DE) oeffnet.
 * Aufruf: exportcsv.php?entity=people|families|events|places|sources|
 *          citations|notes|repositories|media
 */
require_once __DIR__ . '/includes/functions.php';
require_login();
if (is_privacy_restricted()) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo L('privacy.export_denied');
    exit;
}

$entities = ['people', 'families', 'events', 'places', 'sources',
             'citations', 'notes', 'repositories'];
$entity = $_GET['entity'] ?? 'people';
if (!in_array($entity, $entities, true)) {
    $entity = 'people';
}

$db = db();

// Namenseintrag-Cache fuer Referenzen
$peopleMap = [];
foreach ($db->query('SELECT id, gramps_id, given_name, surname FROM people')->fetchAll() as $p) {
    $peopleMap[(int)$p['id']] = trim($p['given_name'] . ' ' . $p['surname'])
        . ' (' . $p['gramps_id'] . ')';
}
$nameOf = static fn($id): string => $id ? ($peopleMap[(int)$id] ?? '') : '';

$placeGid = [];
foreach ($db->query('SELECT id, gramps_id FROM places')->fetchAll() as $r) {
    $placeGid[(int)$r['id']] = $r['gramps_id'];
}
$repoGid = [];
foreach ($db->query('SELECT id, gramps_id, name FROM repositories')->fetchAll() as $r) {
    $repoGid[(int)$r['id']] = $r['gramps_id'];
}
$srcGid = [];
foreach ($db->query('SELECT id, gramps_id, title FROM sources')->fetchAll() as $r) {
    $srcGid[(int)$r['id']] = $r['gramps_id'];
}

// Datum: rohes Textdatum bevorzugen, sonst ISO-Wert
$d = static fn(?string $raw, ?string $val): string => trim((string)$raw) !== '' ? (string)$raw : (string)($val ?? '');

$keys = [];   // Sprachschluessel der Spaltenkoepfe
$rows = [];   // Datenzeilen (Werte in Spaltenreihenfolge der Keys)

switch ($entity) {
    case 'families':
        $keys = ['csv.col_id', 'csv.col_husband', 'csv.col_wife', 'csv.col_rel',
                 'csv.col_marriage_date', 'csv.col_children'];
        foreach ($db->query('SELECT * FROM families ORDER BY id')->fetchAll() as $f) {
            $st = $db->prepare('SELECT child_id FROM family_children WHERE family_id = ? ORDER BY child_id');
            $st->execute([$f['id']]);
            $kids = [];
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $cid) {
                $kids[] = $nameOf($cid);
            }
            $rows[] = [$f['gramps_id'], $nameOf($f['husband_id']), $nameOf($f['wife_id']),
                       $f['rel_type'], $f['marriage_date'] ?? '', implode('; ', $kids)];
        }
        break;

    case 'events':
        $keys = ['csv.col_id', 'csv.col_event_type', 'csv.col_desc', 'csv.col_date',
                 'csv.col_place', 'csv.col_participants'];
        foreach ($db->query('SELECT * FROM events ORDER BY id')->fetchAll() as $e) {
            $st = $db->prepare('SELECT person_id, role FROM event_participants WHERE event_id = ? ORDER BY person_id');
            $st->execute([$e['id']]);
            $parts = [];
            foreach ($st->fetchAll() as $r) {
                $parts[] = $nameOf($r['person_id']) . ($r['role'] !== '' ? ' (' . $r['role'] . ')' : '');
            }
            $rows[] = [$e['gramps_id'], $e['event_type'], $e['description'],
                       $d($e['date_raw'], $e['date_val']),
                       isset($placeGid[(int)$e['place_id']]) ? $placeGid[(int)$e['place_id']] : '',
                       implode('; ', $parts)];
        }
        break;

    case 'places':
        $keys = ['csv.col_id', 'csv.col_name', 'csv.col_type', 'csv.col_lat',
                 'csv.col_long', 'csv.col_parent'];
        foreach ($db->query('SELECT * FROM places ORDER BY id')->fetchAll() as $p) {
            $rows[] = [$p['gramps_id'], $p['name'], $p['place_type'],
                       $p['latitude'] ?? '', $p['longitude'] ?? '',
                       $p['parent_id'] && isset($placeGid[(int)$p['parent_id']])
                           ? $placeGid[(int)$p['parent_id']] : ''];
        }
        break;

    case 'sources':
        $keys = ['csv.col_id', 'csv.col_title', 'csv.col_author', 'csv.col_publication',
                 'csv.col_repository', 'csv.col_callno', 'csv.col_medium'];
        foreach ($db->query('SELECT * FROM sources ORDER BY id')->fetchAll() as $s) {
            $rows[] = [$s['gramps_id'], $s['title'], $s['author'], $s['publication'],
                       $s['repository_id'] && isset($repoGid[(int)$s['repository_id']])
                           ? $repoGid[(int)$s['repository_id']] : '',
                       $s['call_number'], $s['medium']];
        }
        break;

    case 'citations':
        $keys = ['csv.col_id', 'csv.col_page', 'csv.col_confidence', 'csv.col_date', 'csv.col_source'];
        foreach ($db->query('SELECT * FROM citations ORDER BY id')->fetchAll() as $c) {
            $rows[] = [$c['gramps_id'], $c['page'], $c['confidence'] ?? '',
                       $d($c['date_raw'], $c['date_val']),
                       $c['source_id'] && isset($srcGid[(int)$c['source_id']])
                           ? $srcGid[(int)$c['source_id']] : ''];
        }
        break;

    case 'notes':
        $keys = ['csv.col_id', 'csv.col_note_type', 'csv.col_text'];
        foreach ($db->query('SELECT * FROM notes ORDER BY id')->fetchAll() as $n) {
            $rows[] = [$n['gramps_id'], $n['note_type'], $n['text']];
        }
        break;

    case 'repositories':
        $keys = ['csv.col_id', 'csv.col_name', 'csv.col_type'];
        foreach ($db->query('SELECT * FROM repositories ORDER BY id')->fetchAll() as $r) {
            $rows[] = [$r['gramps_id'], $r['name'], $r['repo_type']];
        }
        break;

    case 'people':
    default:
        $keys = ['csv.col_id', 'csv.col_given', 'csv.col_surname', 'csv.col_prefix',
                 'csv.col_suffix', 'csv.col_sex', 'csv.col_birth_date', 'csv.col_birth_place',
                 'csv.col_death_date', 'csv.col_death_place'];
        foreach ($db->query('SELECT * FROM people ORDER BY id')->fetchAll() as $p) {
            $rows[] = [$p['gramps_id'], $p['given_name'], $p['surname'], $p['prefix'],
                       $p['suffix'] ?? '', $p['sex'], $d($p['birth_date_raw'], $p['birth_date']),
                       $p['birth_place'], $d($p['death_date_raw'], $p['death_date']),
                       $p['death_place']];
        }
        break;
}

if (php_sapi_name() === 'cli') {
    // fuer Tests: auf Datei schreiben statt in stdout
    $target = __DIR__ . '/_export_test_' . $entity . '.csv';
    $fh = fopen($target, 'w');
} else {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="export-csv-' . $entity . '-' . date('Y-m-d') . '.csv"');
    $fh = fopen('php://output', 'w');
    fwrite($fh, "\xEF\xBB\xBF"); // BOM fuer Excel
}

// Escape-Parameter explizit (PHP 8.4/8.5: Standardwert ist deprecated)
fputcsv($fh, array_map(static fn($k): string => L($k), $keys), ';', '"', '\\');
foreach ($rows as $row) {
    fputcsv($fh, array_map(static fn($v): string => (string)$v, $row), ';', '"', '\\');
}
fclose($fh);
if (php_sapi_name() === 'cli') {
    exit;
}