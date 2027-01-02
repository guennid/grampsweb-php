<?php
/**
 * DNA-Match-CSV-Import und Leeds-Method-Cluster (PHP 7.4+).
 *
 * - CSV-Parser mit Encoding-/Trennzeichen-Erkennung und Spaltenzuordnung
 *   (AncestryDNA, MyHeritage, FTDNA, 23andMe, GEDmatch, generisches CSV)
 * - Vorschau mit Validierung, Duplikatpruefung und automatischer
 *   Personenzuordnung ueber vorhandene Matches bzw. eindeutige Namen im Baum
 * - Import in dna_matches inkl. optionaler Spalte "shared_with"
 * - Leeds-Methode: bis zu vier Cluster aus gemeinsamen Matches (Import) und
 *   ueberlappenden DNA-Segmenten, mit manuellen Korrekturen und CSV-Export
 */
require_once __DIR__ . '/dna_lib.php';

if (!defined('DNA_IMPORT_MAX_BYTES')) {
    define('DNA_IMPORT_MAX_BYTES', 5 * 1024 * 1024);
}
if (!defined('DNA_IMPORT_MAX_ROWS')) {
    define('DNA_IMPORT_MAX_ROWS', 20000);
}
if (!defined('DNA_LEEDS_MIN_CM')) {
    define('DNA_LEEDS_MIN_CM', 90.0);
}
if (!defined('DNA_LEEDS_MAX_CM')) {
    define('DNA_LEEDS_MAX_CM', 400.0);
}

/* ============================================================
 * CSV-Parser und Spaltenzuordnung
 * ============================================================ */

/** Zielspalten des Imports (Schluessel => lokalisierte Bezeichnung). */
function dna_import_fields(): array
{
    return [
        'name'         => L('dna.import_field_name'),
        'shared_cm'    => L('dna.field_shared_cm'),
        'longest_cm'   => L('dna.field_longest_cm'),
        'segments'     => L('dna.field_segments'),
        'relationship' => L('dna.field_relationship'),
        'match_url'    => L('dna.field_match_url'),
        'notes'        => L('dna.field_notes'),
        'shared_with'  => L('dna.import_field_shared'),
    ];
}

/** UTF-8 (BOM), UTF-16 (BOM) oder Windows-1252 nach UTF-8 wandeln, BOM entfernen. */
function dna_csv_decode(string $raw): string
{
    if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) {
        $raw = substr($raw, 3);
    } elseif (strncmp($raw, "\xFF\xFE", 2) === 0) {
        $raw = (string)mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE');
    } elseif (strncmp($raw, "\xFE\xFF", 2) === 0) {
        $raw = (string)mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE');
    }
    if (!mb_check_encoding($raw, 'UTF-8')) {
        $raw = (string)mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
    }
    // Verbliebene BOM-Zeichen am Anfang entfernen (z. B. doppelt kodiert)
    return (string)preg_replace('/^\xEF\xBB\xBF/', '', $raw);
}

/** Trennzeichen anhand der ersten Zeilen erkennen (Komma, Semikolon, Tab, Pipe). */
function dna_csv_detect_delimiter(string $content): string
{
    $sample = substr($content, 0, 8192);
    $lines = preg_split('/\r\n|\n|\r/', $sample) ?: [];
    $lines = array_slice(array_filter($lines, static function (string $l): bool {
        return trim($l) !== '';
    }), 0, 5);
    $best = ',';
    $bestScore = -1;
    foreach ([',', ';', "\t", '|'] as $cand) {
        $score = 0;
        foreach ($lines as $line) {
            $inQuotes = false;
            $len = strlen($line);
            $count = 0;
            for ($i = 0; $i < $len; $i++) {
                $ch = $line[$i];
                if ($ch === '"') {
                    $inQuotes = !$inQuotes;
                } elseif (!$inQuotes && $ch === $cand) {
                    $count++;
                }
            }
            $score += $count;
        }
        if ($score > $bestScore) {
            $bestScore = $score;
            $best = $cand;
        }
    }
    return $best;
}

/**
 * CSV-Inhalt parsen.
 * Rueckgabe: ['ok'=>bool, 'error'=>string, 'delimiter'=>string, 'headers'=>string[], 'rows'=>string[][]]
 */
function dna_csv_parse(string $content, string $delimiter = 'auto'): array
{
    $out = ['ok' => false, 'error' => '', 'delimiter' => $delimiter, 'headers' => [], 'rows' => []];
    if (trim($content) === '') {
        $out['error'] = L('dna.import_err_empty');
        return $out;
    }
    $content = dna_csv_decode($content);
    if ($delimiter === '' || $delimiter === 'auto' || $delimiter === '0') {
        $delimiter = dna_csv_detect_delimiter($content);
    }
    if (!in_array($delimiter, [',', ';', "\t", '|'], true)) {
        $delimiter = ',';
    }
    $out['delimiter'] = $delimiter;
    $fh = fopen('php://temp', 'w+b');
    if ($fh === false) {
        $out['error'] = L('dna.import_err_read');
        return $out;
    }
    fwrite($fh, $content);
    rewind($fh);
    $headers = [];
    $rows = [];
    $lineNo = 0;
    while (($rec = fgetcsv($fh, 0, $delimiter, '"', '')) !== false) {
        if ($rec === [null]) {
            continue;
        }
        $rec = array_map(static function ($v): string {
            return trim((string)($v ?? ''));
        }, $rec);
        $nonEmpty = false;
        foreach ($rec as $cell) {
            if ($cell !== '') {
                $nonEmpty = true;
                break;
            }
        }
        if (!$nonEmpty) {
            continue;
        }
        if ($lineNo === 0) {
            if (isset($rec[0])) {
                $rec[0] = (string)preg_replace('/^\xEF\xBB\xBF/', '', $rec[0]);
            }
            $seen = [];
            foreach ($rec as $i => &$h) {
                if ($h === '') {
                    $h = L('dna.import_col_n', (string)($i + 1));
                }
                $base = $h;
                $n = 2;
                while (isset($seen[mb_strtolower($h)])) {
                    $h = $base . ' ' . $n;
                    $n++;
                }
                $seen[mb_strtolower($h)] = true;
            }
            unset($h);
            $headers = $rec;
        } else {
            if (count($rows) >= DNA_IMPORT_MAX_ROWS) {
                fclose($fh);
                $out['error'] = L('dna.import_err_rows', (string)DNA_IMPORT_MAX_ROWS);
                return $out;
            }
            if (count($rec) < count($headers)) {
                $rec = array_pad($rec, count($headers), '');
            } elseif (count($rec) > count($headers)) {
                $rec = array_slice($rec, 0, count($headers));
            }
            $rows[] = $rec;
        }
        $lineNo++;
    }
    fclose($fh);
    if (!$headers) {
        $out['error'] = L('dna.import_err_empty');
        return $out;
    }
    $out['headers'] = $headers;
    $out['rows'] = $rows;
    $out['ok'] = true;
    return $out;
}

function dna_csv_normalize_header(string $h): string
{
    $h = strtolower(trim($h));
    $h = str_replace(['ä', 'ö', 'ü', 'ß'], ['ae', 'oe', 'ue', 'ss'], $h);
    $h = (string)preg_replace('/[^a-z0-9]+/', ' ', $h);
    return trim($h);
}

/** Header-Aliase typischer Anbieter-Exporte (normalisiert). */
function dna_csv_header_aliases(): array
{
    return [
        'name' => [
            'match name', 'name', 'relative', 'relative name', 'display name', 'match',
            'full name', 'profile name', 'kit name', 'alias', 'contact name',
        ],
        'shared_cm' => [
            'shared dna', 'shared dna cm', 'shared cm', 'shared centimorgans',
            'shared centimorgans cm', 'total shared cm', 'total shared dna cm',
            'shared dna total cm', 'centimorgans shared', 'cm shared', 'shared cms',
            'shared total cm',
        ],
        'longest_cm' => [
            'longest segment', 'longest segment cm', 'largest segment', 'largest segment cm',
            'longest block', 'longest block cm', 'longest matching segment', 'longest cm',
            'longest shared segment',
        ],
        'segments' => [
            'shared segments', 'shared segment', 'segments', 'number of shared segments',
            'shared segments count', 'matching segments', 'total shared segments',
            'segments shared',
        ],
        'relationship' => [
            'relationship', 'predicted relationship', 'relationship range',
            'suggested relationship', 'estimated relationship', 'relationship estimate',
            'family relationship',
        ],
        'match_url' => [
            'match url', 'profile url', 'url', 'link', 'profile link', 'match link',
        ],
        'notes' => ['notes', 'note', 'comment', 'comments', 'remarks'],
        'shared_with' => [
            'shared matches', 'shared match', 'shared with', 'in common with',
            'shared matches list', 'mutual matches', 'shared match names',
        ],
    ];
}

/** Automatische Spaltenzuordnung anhand der Kopfzeile. */
function dna_csv_auto_mapping(array $headers): array
{
    $normHeaders = [];
    foreach ($headers as $i => $h) {
        $normHeaders[$i] = dna_csv_normalize_header((string)$h);
    }
    $aliases = dna_csv_header_aliases();
    $used = [];
    $mapping = [];
    foreach (array_keys(dna_import_fields()) as $field) {
        $mapping[$field] = null;
        $cands = $aliases[$field] ?? [];
        foreach ($cands as $alias) {
            $found = null;
            foreach ($normHeaders as $i => $nh) {
                if ($nh === $alias && !isset($used[$i])) {
                    $found = $i;
                    break;
                }
            }
            if ($found !== null) {
                $mapping[$field] = $found;
                $used[$found] = true;
                break;
            }
        }
    }
    if ($mapping['name'] === null && $normHeaders) {
        foreach ($normHeaders as $i => $nh) {
            if ($nh !== '' && !isset($used[$i])) {
                $mapping['name'] = $i;
                break;
            }
        }
    }
    return $mapping;
}

/** Mapping aus Formulardaten validieren. Rueckgabe: ['ok','errors','mapping']. */
function dna_import_validate_mapping(array $src, int $headerCount): array
{
    $errors = [];
    $mapping = [];
    $fields = array_keys(dna_import_fields());
    foreach ($fields as $field) {
        $raw = $src['map_' . $field] ?? '';
        $mapping[$field] = null;
        if ($raw === '' || $raw === null) {
            continue;
        }
        if (!is_string($raw) && !is_int($raw)) {
            $errors[] = L('dna.import_err_mapping');
            continue;
        }
        $idx = (int)$raw;
        if ($idx < 0 || $idx >= $headerCount) {
            $errors[] = L('dna.import_err_mapping');
            continue;
        }
        $mapping[$field] = $idx;
    }
    if ($mapping['name'] === null) {
        $errors[] = L('dna.import_err_mapping');
    }
    return ['ok' => $errors === [], 'errors' => array_values(array_unique($errors)), 'mapping' => $mapping];
}

/* ============================================================
 * Normalisierung, Validierung, Duplikate, Zuordnung
 * ============================================================ */

function dna_import_normalize_name(string $name): string
{
    $name = str_replace(["\xC2\xA0", "\xE2\x80\xAF"], ' ', $name);
    $name = trim((string)preg_replace('/^\xEF\xBB\xBF/', '', $name));
    $name = trim((string)preg_replace('/\s+/u', ' ', $name));
    return mb_strtolower($name, 'UTF-8');
}

/** cM-Wert aus CSV-Zelle parsen (erlaubt "245,5 cM", "1.234,5", "245.5"). */
function dna_import_parse_amount($raw): array
{
    $raw = trim(str_replace(["\xC2\xA0", "\xE2\x80\xAF"], ' ', (string)$raw));
    if ($raw === '') {
        return [null, false];
    }
    $raw = (string)preg_replace('/\s*(?:c\s*m|centimorgans?)\s*$/iu', '', $raw);
    $raw = str_replace(' ', '', trim($raw));
    if ($raw === '') {
        return [null, false];
    }
    $lastComma = strrpos($raw, ',');
    $lastDot = strrpos($raw, '.');
    if ($lastComma !== false && $lastDot !== false) {
        if ($lastComma > $lastDot) {
            $raw = str_replace('.', '', $raw);
            $raw = str_replace(',', '.', $raw);
        } else {
            $raw = str_replace(',', '', $raw);
        }
    } elseif ($lastComma !== false) {
        $raw = str_replace(',', '.', $raw);
    }
    if (!is_numeric($raw)) {
        return [null, true];
    }
    $val = (float)$raw;
    if ($val < 0 || $val > 100000) {
        return [null, true];
    }
    return [round($val, 2), false];
}

/** Ganzzahl (z. B. Segmentanzahl) aus CSV-Zelle parsen. */
function dna_import_parse_count($raw): array
{
    $raw = trim((string)$raw);
    if ($raw === '') {
        return [null, false];
    }
    $raw = (string)preg_replace('/\s+/u', '', $raw);
    if (!preg_match('/^\d+$/', $raw) || (int)$raw > 1000000) {
        return [null, true];
    }
    return [(int)$raw, false];
}

/** Shared-Match-Namen aus einer Zelle (ueber ; , | oder Zeilenumbruch getrennt). */
function dna_import_split_shared(string $raw, string $selfName = ''): array
{
    $raw = trim($raw);
    if ($raw === '') {
        return [];
    }
    $selfNorm = dna_import_normalize_name($selfName);
    $out = [];
    $parts = preg_split('/\s*[;,|\r\n]+\s*/u', $raw) ?: [];
    foreach ($parts as $p) {
        $p = trim((string)preg_replace('/\s+/u', ' ', $p));
        if ($p === '' || preg_match('/^\d+$/', $p)) {
            continue;
        }
        $norm = dna_import_normalize_name($p);
        if ($norm === '' || $norm === $selfNorm) {
            continue;
        }
        $out[$norm] = mb_substr($p, 0, 150);
    }
    return array_slice(array_values($out), 0, 200);
}

function dna_import_cm_key($cm): string
{
    if ($cm === null || $cm === '') {
        return '';
    }
    if (is_string($cm)) {
        $cm = trim($cm);
        if ($cm === '') {
            return '';
        }
        if (strpos($cm, ',') !== false || preg_match('/[a-z%]/i', $cm)) {
            [$parsed, $bad] = dna_import_parse_amount($cm);
            if ($bad || $parsed === null) {
                return '';
            }
            $cm = $parsed;
        }
    }
    return number_format((float)$cm, 2, '.', '');
}

function dna_import_dup_key(string $name, $sharedCm): string
{
    return dna_import_normalize_name($name) . '|' . dna_import_cm_key($sharedCm);
}

/** Eindeutige Personen fuer normalisierte Namen im Baum nachschlagen. */
function dna_import_person_index(PDO $pdo, array $normNames): array
{
    $names = array_values(array_unique(array_filter($normNames, static function ($n): bool {
        return is_string($n) && $n !== '';
    })));
    $out = [];
    foreach (array_chunk($names, 200) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        try {
            $st = $pdo->prepare(
                'SELECT id, gramps_id, prefix, given_name, surname, name_key
                   FROM people WHERE name_key IN (' . $ph . ')'
            );
            $st->execute($chunk);
        } catch (Throwable $e) {
            return $out;
        }
        foreach ($st->fetchAll() as $row) {
            $nn = dna_import_normalize_name((string)($row['given_name'] ?? '') . ' ' . (string)($row['surname'] ?? ''));
            if ($nn === '') {
                $nn = dna_import_normalize_name((string)($row['name_key'] ?? ''));
            }
            if ($nn === '') {
                continue;
            }
            $pid = (int)$row['id'];
            $pname = dna_person_name($row);
            $gid = trim((string)($row['gramps_id'] ?? ''));
            $label = $pname . ($gid !== '' ? ' (' . $gid . ')' : '');
            $out[$nn][$pid] = $label;
        }
    }
    $res = [];
    foreach ($out as $nn => $ids) {
        $res[$nn] = [];
        foreach ($ids as $pid => $label) {
            $res[$nn][] = ['id' => (int)$pid, 'label' => (string)$label];
        }
    }
    return $res;
}

/**
 * Vorschau: Zeilen validieren, Duplikate (Datei + DB) erkennen und
 * automatische Personenzuordnung berechnen.
 */
function dna_import_preview(PDO $pdo, int $testId, array $headers, array $rows, array $mapping): array
{
    $summary = [
        'total' => count($rows), 'new' => 0, 'duplicates' => 0,
        'duplicate_db' => 0, 'duplicate_file' => 0, 'invalid' => 0,
        'assigned' => 0, 'ambiguous' => 0,
    ];
    $result = ['ok' => true, 'rows' => [], 'summary' => $summary];
    $test = dna_test_by_id($pdo, $testId);
    if (!$test) {
        return ['ok' => false, 'rows' => [], 'summary' => $summary, 'error' => L('dna.err_test')];
    }

    $existingByKey = [];
    $sameTestByName = [];
    $st = $pdo->prepare('SELECT id, name, shared_cm, person_id FROM dna_matches WHERE test_id = ?');
    $st->execute([$testId]);
    foreach ($st->fetchAll() as $r) {
        $name = (string)$r['name'];
        $existingByKey[dna_import_dup_key($name, $r['shared_cm'])] = (int)$r['id'];
        $nn = dna_import_normalize_name($name);
        if ($r['person_id'] !== null) {
            $sameTestByName[$nn][(int)$r['person_id']] = true;
        }
    }
    $allAssignedByName = [];
    try {
        foreach ($pdo->query('SELECT name, person_id FROM dna_matches WHERE person_id IS NOT NULL') as $r) {
            $allAssignedByName[dna_import_normalize_name((string)$r['name'])][(int)$r['person_id']] = true;
        }
    } catch (Throwable $e) {
        $allAssignedByName = [];
    }

    $cell = static function (array $row, $idx): string {
        if ($idx === null || $idx === '' || !is_int($idx) && !ctype_digit((string)$idx)) {
            return '';
        }
        return trim((string)($row[(int)$idx] ?? ''));
    };

    $parsed = [];
    $validNames = [];
    $seenFile = [];
    foreach ($rows as $i => $row) {
        $errors = [];
        $name = $cell($row, $mapping['name'] ?? null);
        if ($name === '') {
            $errors[] = L('dna.err_match_name');
        } elseif (mb_strlen($name) > 150) {
            $name = mb_substr($name, 0, 150);
        }
        $sharedRaw = $cell($row, $mapping['shared_cm'] ?? null);
        [$sharedCm, $badCm] = dna_import_parse_amount($sharedRaw);
        if ($badCm) {
            $errors[] = L('dna.err_cm');
        }
        $longestRaw = $cell($row, $mapping['longest_cm'] ?? null);
        [$longestCm, $badLongest] = dna_import_parse_amount($longestRaw);
        if ($badLongest) {
            $errors[] = L('dna.err_longest_value');
        } elseif ($longestCm !== null && $sharedCm !== null && $longestCm > $sharedCm) {
            $errors[] = L('dna.err_longest');
        }
        $segRaw = $cell($row, $mapping['segments'] ?? null);
        [$segments, $badSeg] = dna_import_parse_count($segRaw);
        if ($badSeg) {
            $errors[] = L('dna.err_segments');
        }
        $relationship = $cell($row, $mapping['relationship'] ?? null);
        if (mb_strlen($relationship) > 100) {
            $relationship = mb_substr($relationship, 0, 100);
        }
        $url = $cell($row, $mapping['match_url'] ?? null);
        if (!dna_valid_url($url)) {
            $errors[] = L('dna.err_url');
        }
        $notes = $cell($row, $mapping['notes'] ?? null);
        $sharedRawList = $cell($row, $mapping['shared_with'] ?? null);
        $sharedNames = dna_import_split_shared($sharedRawList, $name);

        $normName = dna_import_normalize_name($name);
        $dupKey = $normName !== '' ? dna_import_dup_key($name, $sharedCm) : '';
        $status = $errors ? 'invalid' : 'new';
        $dupOf = null;
        if ($status === 'new') {
            if (isset($existingByKey[$dupKey])) {
                $status = 'duplicate_db';
                $dupOf = $existingByKey[$dupKey];
            } elseif (isset($seenFile[$dupKey])) {
                $status = 'duplicate_file';
            } else {
                $seenFile[$dupKey] = true;
            }
            $validNames[] = $normName;
        }
        $parsed[] = [
            'line' => $i + 2,
            'name' => $name,
            'norm_name' => $normName,
            'shared_cm' => $sharedCm,
            'longest_cm' => $longestCm,
            'segments' => $segments,
            'relationship' => $relationship,
            'match_url' => $url,
            'notes' => $notes,
            'shared_with' => $sharedNames ? implode('; ', $sharedNames) : null,
            'shared_names' => $sharedNames,
            'status' => $status,
            'errors' => $errors,
            'duplicate_of' => $dupOf,
            'person_id' => null,
            'person_label' => '',
            'assignment' => 'none',
            'assign_count' => 0,
        ];
    }

    $peopleByName = dna_import_person_index($pdo, $validNames);
    foreach ($parsed as &$p) {
        if (!$p['name']) {
            continue;
        }
        $nn = $p['norm_name'];
        $personId = null;
        $label = '';
        $assignment = 'none';
        $count = 0;
        $candidates = [];
        if (isset($sameTestByName[$nn])) {
            $candidates = array_keys($sameTestByName[$nn]);
        } elseif (isset($allAssignedByName[$nn])) {
            $candidates = array_keys($allAssignedByName[$nn]);
        } elseif (isset($peopleByName[$nn])) {
            foreach ($peopleByName[$nn] as $cand) {
                $candidates[] = (int)$cand['id'];
            }
        }
        $candidates = array_values(array_unique($candidates));
        if (count($candidates) === 1) {
            $personId = $candidates[0];
            if (isset($sameTestByName[$nn]) || isset($allAssignedByName[$nn])) {
                $assignment = 'existing';
                if (isset($allAssignedByName[$nn][$personId])) {
                    $label = (string)$personId;
                    // Anzeige aus Personenindex, falls vorhanden; sonst ID
                    if (isset($peopleByName[$nn])) {
                        foreach ($peopleByName[$nn] as $cand) {
                            if ((int)$cand['id'] === $personId) {
                                $label = (string)$cand['label'];
                            }
                        }
                    }
                    if ($label === (string)$personId) {
                        $label = L('dna.col_person') . ' #' . $personId;
                    }
                } else {
                    $label = L('dna.col_person') . ' #' . $personId;
                }
            } else {
                $assignment = 'name';
                foreach ($peopleByName[$nn] as $cand) {
                    if ((int)$cand['id'] === $personId) {
                        $label = (string)$cand['label'];
                    }
                }
            }
        } elseif (count($candidates) > 1) {
            $assignment = 'ambiguous';
            $count = count($candidates);
        }
        $p['person_id'] = $personId;
        $p['person_label'] = $label;
        $p['assignment'] = $assignment;
        $p['assign_count'] = $count;
    }
    unset($p);
    // Zusammenfassung unabhaengig von der Zuordnung ueber alle Zeilen zaehlen
    $summary = [
        'total' => count($parsed), 'new' => 0, 'duplicates' => 0,
        'duplicate_db' => 0, 'duplicate_file' => 0, 'invalid' => 0,
        'assigned' => 0, 'ambiguous' => 0,
    ];
    foreach ($parsed as $p) {
        if ($p['status'] === 'invalid') {
            $summary['invalid']++;
        } elseif ($p['status'] === 'duplicate_db' || $p['status'] === 'duplicate_file') {
            $summary['duplicates']++;
            if ($p['status'] === 'duplicate_db') {
                $summary['duplicate_db']++;
            } else {
                $summary['duplicate_file']++;
            }
        } else {
            $summary['new']++;
            if ($p['person_id'] !== null) {
                $summary['assigned']++;
            }
            if ($p['assignment'] === 'ambiguous') {
                $summary['ambiguous']++;
            }
        }
    }
    $result['rows'] = $parsed;
    $result['summary'] = $summary;
    return $result;
}

/**
 * Neue Matches importieren (Duplikate und ungueltige Zeilen werden
 * uebersprungen). Zuordnung/Validierung laeuft ueber dna_import_preview().
 */
function dna_import_execute(PDO $pdo, int $testId, int $userId, array $headers, array $rows, array $mapping, bool $autoAssign = true): array
{
    $preview = dna_import_preview($pdo, $testId, $headers, $rows, $mapping);
    if (empty($preview['ok'])) {
        return ['ok' => false, 'error' => (string)($preview['error'] ?? L('dna.err_test')),
            'inserted' => 0, 'skipped' => 0, 'invalid' => 0, 'assigned' => 0, 'leeds' => null];
    }
    $sum = $preview['summary'];
    $inserted = 0;
    $assigned = 0;
    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }
    try {
        $ins = $pdo->prepare(
            'INSERT INTO dna_matches
                (test_id, name, person_id, shared_cm, longest_cm, segments, relationship, match_url, notes, shared_with, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($preview['rows'] as $row) {
            if (($row['status'] ?? '') !== 'new') {
                continue;
            }
            $personId = ($autoAssign && !empty($row['person_id'])) ? (int)$row['person_id'] : null;
            $ins->execute([
                $testId,
                (string)$row['name'],
                $personId,
                $row['shared_cm'],
                $row['longest_cm'],
                $row['segments'],
                (string)$row['relationship'],
                (string)$row['match_url'],
                ((string)$row['notes'] !== '') ? (string)$row['notes'] : null,
                ($row['shared_with'] !== null && $row['shared_with'] !== '') ? (string)$row['shared_with'] : null,
                $userId,
            ]);
            $inserted++;
            if ($personId !== null) {
                $assigned++;
            }
        }
        if ($owns) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    $leeds = null;
    if ($inserted > 0) {
        try {
            $leeds = dna_leeds_recompute($pdo, $testId);
        } catch (Throwable $e) {
            $leeds = null;
        }
        if (function_exists('app_cache_clear')) {
            app_cache_clear();
        }
    }
    return [
        'ok' => true, 'error' => '', 'inserted' => $inserted,
        'skipped' => (int)$sum['duplicates'], 'invalid' => (int)$sum['invalid'],
        'assigned' => $assigned, 'leeds' => $leeds,
    ];
}

/* ============================================================
 * Leeds-Methode: Cluster aus gemeinsamen Matches / Segmenten
 * ============================================================ */

/** Adjazenzgraph der Matches eines Tests (gemeinsame Matches + ueberlappende Segmente). */
function dna_leeds_adjacency(PDO $pdo, int $testId): array
{
    dna_ensure_schema($pdo);
    $graph = ['matches' => [], 'adj' => [], 'edges' => []];
    if ($testId <= 0) {
        return $graph;
    }
    $st = $pdo->prepare(
        'SELECT id, test_id, name, shared_cm, person_id, shared_with, leeds_group, leeds_manual
           FROM dna_matches WHERE test_id = ?
          ORDER BY shared_cm IS NULL, shared_cm DESC, name, id'
    );
    $st->execute([$testId]);
    $byName = [];
    foreach ($st->fetchAll() as $m) {
        $id = (int)$m['id'];
        $m['id'] = $id;
        $graph['matches'][$id] = $m;
        $graph['adj'][$id] = [];
        $nn = dna_import_normalize_name((string)$m['name']);
        if ($nn !== '') {
            $byName[$nn][] = $id;
        }
    }
    $addEdge = static function (int $a, int $b, string $source) use (&$graph): void {
        if ($a <= 0 || $b <= 0 || $a === $b) {
            return;
        }
        $graph['adj'][$a][$b] = true;
        $graph['adj'][$b][$a] = true;
        $key = $a < $b ? $a . '|' . $b : $b . '|' . $a;
        if (!isset($graph['edges'][$key])) {
            $graph['edges'][$key] = ['a' => min($a, $b), 'b' => max($a, $b), 'sources' => []];
        }
        $graph['edges'][$key]['sources'][$source] = true;
    };
    foreach ($graph['matches'] as $id => $m) {
        $raw = trim((string)($m['shared_with'] ?? ''));
        if ($raw === '') {
            continue;
        }
        foreach (dna_import_split_shared($raw, (string)$m['name']) as $sharedName) {
            $nn = dna_import_normalize_name($sharedName);
            if (!isset($byName[$nn])) {
                continue;
            }
            foreach ($byName[$nn] as $otherId) {
                $addEdge((int)$id, (int)$otherId, 'import');
            }
        }
    }
    // Ueberlappende Segmente innerhalb desselben Tests (Sweep je Chromosom)
    try {
        $segSt = $pdo->prepare(
            'SELECT s.match_id, s.chromosome, s.start_pos, s.end_pos
               FROM dna_segments s
               JOIN dna_matches m ON m.id = s.match_id
              WHERE m.test_id = ?
              ORDER BY s.chromosome, s.start_pos, s.end_pos, s.match_id'
        );
        $segSt->execute([$testId]);
        $active = [];
        $curChr = null;
        foreach ($segSt->fetchAll() as $seg) {
            $chr = (string)$seg['chromosome'];
            $start = (int)$seg['start_pos'];
            $end = (int)$seg['end_pos'];
            $mid = (int)$seg['match_id'];
            if ($chr !== $curChr) {
                $curChr = $chr;
                $active = [];
            }
            $keep = [];
            foreach ($active as $a) {
                if ((int)$a['end_pos'] > $start) {
                    $keep[] = $a;
                    if ((int)$a['match_id'] !== $mid && (int)$a['start_pos'] < $end) {
                        $addEdge($mid, (int)$a['match_id'], 'segment');
                    }
                }
            }
            $keep[] = ['match_id' => $mid, 'start_pos' => $start, 'end_pos' => $end];
            $active = $keep;
        }
    } catch (Throwable $e) {
        // Ohne Segmente bleibt die CSV-/Namensbasis erhalten.
    }
    return $graph;
}

/**
 * Leeds-Gruppen (1-4) berechnen und speichern. Manuelle Zuordnungen
 * (leeds_manual=1) bleiben unveraendert; automatische werden neu vergeben.
 */
function dna_leeds_recompute(PDO $pdo, int $testId, float $minCm = DNA_LEEDS_MIN_CM, float $maxCm = DNA_LEEDS_MAX_CM): array
{
    if ($testId <= 0) {
        return ['ok' => false, 'assigned' => 0, 'unassigned' => 0, 'manual' => 0, 'auto' => 0, 'groups' => []];
    }
    $graph = dna_leeds_adjacency($pdo, $testId);
    $matches = $graph['matches'];
    $group = [];
    $manual = 0;
    foreach ($matches as $id => $m) {
        if ((int)($m['leeds_manual'] ?? 0) === 1 && in_array((int)($m['leeds_group'] ?? 0), [1, 2, 3, 4], true)) {
            $group[(int)$id] = (int)$m['leeds_group'];
            $manual++;
        }
    }
    $nextGroup = 1;
    $auto = 0;
    foreach ($matches as $id => $m) {
        if ($nextGroup > 4) {
            break;
        }
        $id = (int)$id;
        if (isset($group[$id])) {
            continue;
        }
        $cm = $m['shared_cm'] !== null ? (float)$m['shared_cm'] : null;
        if ($cm === null || $cm < $minCm || $cm > $maxCm) {
            continue;
        }
        $queue = [$id];
        $seen = [$id => true];
        $head = 0;
        while ($head < count($queue)) {
            $cur = (int)$queue[$head++];
            foreach (array_keys($graph['adj'][$cur] ?? []) as $nb) {
                $nb = (int)$nb;
                if (isset($seen[$nb]) || isset($group[$nb]) || !isset($matches[$nb])) {
                    continue;
                }
                $seen[$nb] = true;
                $queue[] = $nb;
            }
        }
        foreach ($seen as $sid => $_v) {
            $group[(int)$sid] = $nextGroup;
        }
        $auto += count($seen);
        $nextGroup++;
    }
    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }
    try {
        $upd = $pdo->prepare('UPDATE dna_matches SET leeds_group = ?, leeds_manual = 0 WHERE id = ? AND test_id = ? AND leeds_manual = 0');
        foreach ($matches as $id => $m) {
            if ((int)($m['leeds_manual'] ?? 0) === 1) {
                continue;
            }
            $id = (int)$id;
            $upd->execute([isset($group[$id]) ? (int)$group[$id] : null, $id, $testId]);
        }
        if ($owns) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    $counts = [1 => 0, 2 => 0, 3 => 0, 4 => 0];
    $assigned = 0;
    foreach ($matches as $id => $m) {
        $g = $group[(int)$id] ?? null;
        if ($g !== null) {
            $counts[$g]++;
            $assigned++;
        }
    }
    return [
        'ok' => true, 'assigned' => $assigned, 'unassigned' => count($matches) - $assigned,
        'manual' => $manual, 'auto' => $auto, 'groups' => $counts,
    ];
}

/** Leeds-Gruppen eines Tests aus den gespeicherten Spalten aufbereiten. */
function dna_leeds_view(PDO $pdo, int $testId): array
{
    $out = ['ok' => false, 'groups' => [], 'matches' => [], 'assigned' => 0, 'unassigned' => 0, 'manual' => 0];
    if ($testId <= 0) {
        return $out;
    }
    dna_ensure_schema($pdo);
    $st = $pdo->prepare(
        'SELECT id, name, shared_cm, person_id, leeds_group, leeds_manual
           FROM dna_matches WHERE test_id = ?
          ORDER BY leeds_group IS NULL, leeds_group, shared_cm IS NULL, shared_cm DESC, name, id'
    );
    $st->execute([$testId]);
    $groups = [];
    for ($g = 1; $g <= 4; $g++) {
        $groups[$g] = ['group' => $g, 'count' => 0, 'total_cm' => 0.0, 'matches' => []];
    }
    $all = [];
    foreach ($st->fetchAll() as $m) {
        $g = (int)($m['leeds_group'] ?? 0);
        $row = [
            'id' => (int)$m['id'], 'name' => (string)$m['name'],
            'shared_cm' => $m['shared_cm'], 'person_id' => $m['person_id'] !== null ? (int)$m['person_id'] : null,
            'leeds_group' => ($g >= 1 && $g <= 4) ? $g : null,
            'leeds_manual' => (int)($m['leeds_manual'] ?? 0) === 1 ? 1 : 0,
        ];
        $all[] = $row;
        if ($row['leeds_group'] !== null) {
            $groups[$row['leeds_group']]['matches'][] = $row;
            $groups[$row['leeds_group']]['count']++;
            $groups[$row['leeds_group']]['total_cm'] += (float)($row['shared_cm'] ?? 0);
            $out['assigned']++;
            if ($row['leeds_manual'] === 1) {
                $out['manual']++;
            }
        } else {
            $out['unassigned']++;
        }
    }
    $out['ok'] = true;
    $out['groups'] = $groups;
    $out['matches'] = $all;
    return $out;
}

/** Manuelle Leeds-Gruppe setzen (1-4) oder auf automatisch (null) zuruecksetzen. */
function dna_leeds_set_manual(PDO $pdo, int $matchId, $groupRaw): array
{
    dna_ensure_schema($pdo);
    $id = $matchId;
    if ($id <= 0) {
        return ['ok' => false, 'test_id' => 0, 'group' => null];
    }
    $st = $pdo->prepare('SELECT test_id FROM dna_matches WHERE id = ? LIMIT 1');
    $st->execute([$id]);
    $testId = $st->fetchColumn();
    if ($testId === false) {
        return ['ok' => false, 'test_id' => 0, 'group' => null];
    }
    $g = null;
    $raw = trim((string)$groupRaw);
    if ($raw !== '' && $raw !== '0') {
        if (!in_array($raw, ['1', '2', '3', '4'], true)) {
            return ['ok' => false, 'test_id' => (int)$testId, 'group' => null];
        }
        $g = (int)$raw;
    }
    $pdo->prepare('UPDATE dna_matches SET leeds_group = ?, leeds_manual = ? WHERE id = ?')
        ->execute([$g, $g !== null ? 1 : 0, $id]);
    if (function_exists('app_cache_clear')) {
        app_cache_clear();
    }
    return ['ok' => true, 'test_id' => (int)$testId, 'group' => $g];
}

/** Leeds-Gruppen als CSV exportieren (optional fuer einen Test). */
function dna_leeds_csv(PDO $pdo, int $testId = 0): string
{
    dna_ensure_schema($pdo);
    if ($testId > 0) {
        $st = $pdo->prepare('SELECT id, name FROM dna_tests WHERE id = ?');
        $st->execute([$testId]);
        $tests = $st->fetchAll();
    } else {
        $tests = $pdo->query('SELECT id, name FROM dna_tests ORDER BY name, id')->fetchAll();
    }
    $fh = fopen('php://temp', 'w+b');
    if ($fh === false) {
        return '';
    }
    fputcsv($fh, ['test', 'leeds_group', 'source', 'match', 'shared_cm'], ';', '"', '');
    foreach ($tests as $t) {
        $tid = (int)$t['id'];
        $mst = $pdo->prepare(
            'SELECT name, shared_cm, leeds_group, leeds_manual FROM dna_matches
              WHERE test_id = ? AND leeds_group IS NOT NULL
              ORDER BY leeds_group, shared_cm IS NULL, shared_cm DESC, name, id'
        );
        $mst->execute([$tid]);
        foreach ($mst->fetchAll() as $m) {
            fputcsv($fh, [
                (string)$t['name'], (int)$m['leeds_group'],
                ((int)($m['leeds_manual'] ?? 0) === 1 ? 'manual' : 'auto'),
                (string)$m['name'],
                ($m['shared_cm'] !== null ? dna_format_cm($m['shared_cm']) : ''),
            ], ';', '"', '');
        }
    }
    rewind($fh);
    $csv = (string)stream_get_contents($fh);
    fclose($fh);
    return $csv;
}

/** Gemeinsame-Match-Kanten (Import + Segmente) als CSV exportieren. */
function dna_shared_edges_csv(PDO $pdo, int $testId = 0): string
{
    dna_ensure_schema($pdo);
    if ($testId > 0) {
        $st = $pdo->prepare('SELECT id, name FROM dna_tests WHERE id = ?');
        $st->execute([$testId]);
        $tests = $st->fetchAll();
    } else {
        $tests = $pdo->query('SELECT id, name FROM dna_tests ORDER BY name, id')->fetchAll();
    }
    $fh = fopen('php://temp', 'w+b');
    if ($fh === false) {
        return '';
    }
    fputcsv($fh, ['test', 'match', 'shared_match', 'sources'], ';', '"', '');
    foreach ($tests as $t) {
        $tid = (int)$t['id'];
        $graph = dna_leeds_adjacency($pdo, $tid);
        foreach ($graph['edges'] as $e) {
            $a = $graph['matches'][$e['a']]['name'] ?? ('#' . $e['a']);
            $b = $graph['matches'][$e['b']]['name'] ?? ('#' . $e['b']);
            $srcs = array_keys((array)$e['sources']);
            sort($srcs);
            fputcsv($fh, [(string)$t['name'], (string)$a, (string)$b, implode(',', $srcs)], ';', '"', '');
        }
    }
    rewind($fh);
    $csv = (string)stream_get_contents($fh);
    fclose($fh);
    return $csv;
}
