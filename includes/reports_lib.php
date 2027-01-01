<?php
/**
 * Berichte und PDF-Vorlagen: Katalog, Datenaufbereitung und gemeinsame
 * HTML-/Druck-/PDF-Ausgabe.
 *
 * Ein Bericht wird als Dokument mit Bloecken aufgebaut:
 *   ['title'=>, 'subtitle'=>, 'meta'=>[], 'landscape'=>bool, 'no_header'=>bool, 'blocks'=>[]]
 * Blocktypen: heading, text, small, kv, table, cover, pagebreak.
 */

require_once __DIR__ . '/functions.php';

/** Berichtskatalog fuer das gruppierte Menue. */
function report_catalog(): array
{
    return [
        'people' => [
            'label' => L('reports.cat_people'),
            'reports' => [
                'ancestor' => [
                    'label' => L('reports.ancestor'), 'desc' => L('reports.ancestor_desc'),
                    'icon' => '&#127795;', 'important' => true, 'needs' => 'person', 'new' => true,
                ],
                'descendant' => [
                    'label' => L('reports.descendant'), 'desc' => L('reports.descendant_desc'),
                    'icon' => '&#128101;', 'important' => true, 'needs' => 'person', 'new' => true,
                ],
                'family_group' => [
                    'label' => L('reports.family_group'), 'desc' => L('reports.family_group_desc'),
                    'icon' => '&#128106;', 'important' => true, 'needs' => 'family', 'new' => true,
                ],
                'person' => [
                    'label' => L('reports.person_report'), 'desc' => L('reports.person_report_desc'),
                    'icon' => '&#128100;', 'important' => false, 'needs' => 'person', 'new' => true,
                ],
            ],
        ],
        'inventory' => [
            'label' => L('reports.cat_inventory'),
            'reports' => [
                'place_index' => [
                    'label' => L('reports.place_index'), 'desc' => L('reports.place_index_desc'),
                    'icon' => '&#128205;', 'important' => true, 'needs' => '', 'new' => true,
                ],
                'inventory' => [
                    'label' => L('reports.inventory'), 'desc' => L('reports.inventory_desc'),
                    'icon' => '&#128202;', 'important' => true, 'needs' => '', 'new' => true,
                ],
                'cover' => [
                    'label' => L('reports.cover'), 'desc' => L('reports.cover_desc'),
                    'icon' => '&#128196;', 'important' => true, 'needs' => '', 'new' => true,
                ],
                'source_index' => [
                    'label' => L('reports.source_index'), 'desc' => L('reports.source_index_desc'),
                    'icon' => '&#128218;', 'important' => false, 'needs' => '', 'new' => true,
                ],
            ],
        ],
        'quality' => [
            'label' => L('reports.cat_quality'),
            'reports' => [
                'no_parents' => [
                    'label' => L('reports.no_parents'), 'desc' => L('reports.no_parents_desc'),
                    'icon' => '&#128269;', 'important' => false, 'needs' => '', 'new' => false,
                ],
                'old_no_death' => [
                    'label' => L('reports.old_no_death'), 'desc' => L('reports.old_no_death_desc'),
                    'icon' => '&#9203;', 'important' => false, 'needs' => '', 'new' => false,
                ],
                'dup_names' => [
                    'label' => L('reports.dup_names'), 'desc' => L('reports.dup_names_desc'),
                    'icon' => '&#128101;', 'important' => false, 'needs' => '', 'new' => false,
                ],
                'dup_exact' => [
                    'label' => L('reports.dup_exact'), 'desc' => L('reports.dup_exact_desc'),
                    'icon' => '&#9989;', 'important' => false, 'needs' => '', 'new' => false,
                ],
            ],
        ],
    ];
}

/** IDs der Berichte, die ueber den Dokument-Renderer laufen. */
function report_new_types(): array
{
    return ['ancestor', 'descendant', 'family_group', 'person', 'place_index', 'source_index', 'inventory', 'cover'];
}

/** Katalogeintrag suchen. */
function report_catalog_entry(string $id): ?array
{
    foreach (report_catalog() as $cat) {
        if (isset($cat['reports'][$id])) {
            return $cat['reports'][$id];
        }
    }
    return null;
}

/* ================================================================== */
/*  Datenhelfer                                                        */
/* ================================================================== */

function report_person_row(PDO $pdo, int $id): ?array
{
    static $cache = [];
    if (isset($cache[$id])) {
        return $cache[$id];
    }
    $st = $pdo->prepare(
        'SELECT id, gramps_id, given_name, surname, prefix, sex,
                birth_date, birth_date_raw, birth_place,
                death_date, death_date_raw, death_place
           FROM people WHERE id = ?'
    );
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row !== false && is_privacy_restricted() && person_is_living($row)) {
        $row = false;
    }
    return $cache[$id] = ($row !== false ? $row : null);
}

function report_name(array $p): string
{
    $n = trim(($p['prefix'] ?? '') . ' ' . ($p['given_name'] ?? '') . ' ' . ($p['surname'] ?? ''));
    return $n !== '' ? $n : (string)($p['gramps_id'] ?? '');
}

function report_date_text($date, $raw = ''): string
{
    $d = trim((string)$date);
    if ($d !== '' && $d !== '0000-00-00') {
        return fmt_date($d);
    }
    return trim((string)$raw);
}

function report_birth_text(array $p): string
{
    return report_date_text($p['birth_date'] ?? '', $p['birth_date_raw'] ?? '');
}

function report_death_text(array $p): string
{
    return report_date_text($p['death_date'] ?? '', $p['death_date_raw'] ?? '');
}

/** "Geburtsdatum, Geburtsort · Sterbedatum, Sterbeort" */
function report_vital(array $p): string
{
    $parts = [];
    $b = report_birth_text($p);
    $bp = trim((string)($p['birth_place'] ?? ''));
    if ($b !== '' || $bp !== '') {
        $parts[] = '* ' . trim($b . ($bp !== '' ? ($b !== '' ? ', ' : '') . $bp : ''));
    }
    $d = report_death_text($p);
    $dp = trim((string)($p['death_place'] ?? ''));
    if ($d !== '' || $dp !== '') {
        $parts[] = '† ' . trim($d . ($dp !== '' ? ($d !== '' ? ', ' : '') . $dp : ''));
    }
    return implode(' · ', $parts);
}

/** Person per Gramps-ID, interne ID oder Namenssuche aufloesen; leer = Hauptperson. */
function report_resolve_person(PDO $pdo, string $q): ?array
{
    $q = trim($q);
    $priv = is_privacy_restricted() ? ' AND NOT ' . privacy_living_sql('') : '';
    if ($q !== '') {
        $st = $pdo->prepare('SELECT id FROM people WHERE gramps_id = ?' . $priv . ' LIMIT 1');
        $st->execute([strtoupper($q)]);
        $id = $st->fetchColumn();
        if ($id === false && ctype_digit($q)) {
            $st = $pdo->prepare('SELECT id FROM people WHERE id = ?' . $priv . ' LIMIT 1');
            $st->execute([(int)$q]);
            $id = $st->fetchColumn();
        }
        if ($id === false) {
            [$cond, $params] = search_like_cond(['given_name', 'surname', 'prefix', 'gramps_id'], $q);
            if ($cond !== '') {
                $st = $pdo->prepare('SELECT id FROM people WHERE ' . $cond . $priv . ' ORDER BY surname, given_name, id LIMIT 1');
                $st->execute($params);
                $id = $st->fetchColumn();
            }
        }
        return ($id !== false && $id !== null) ? report_person_row($pdo, (int)$id) : null;
    }
    $id = $pdo->query('SELECT id FROM people WHERE is_main = 1' . $priv . ' LIMIT 1')->fetchColumn();
    if ($id === false) {
        $id = $pdo->query('SELECT id FROM people WHERE 1=1' . $priv . ' ORDER BY surname, given_name, id LIMIT 1')->fetchColumn();
    }
    return ($id !== false && $id !== null) ? report_person_row($pdo, (int)$id) : null;
}

/** Familie per Gramps-ID oder interne ID; leer = erste Familie der Fallback-Person bzw. erste Familie. */
function report_resolve_family(PDO $pdo, string $q, int $fallbackPersonId = 0): ?array
{
    $q = trim($q);
    $priv = is_privacy_restricted()
        ? ' AND ' . privacy_partner_condition_sql('families.husband_id', 'families.wife_id')
        : '';
    if ($q !== '') {
        $st = $pdo->prepare('SELECT * FROM families WHERE gramps_id = ?' . $priv . ' LIMIT 1');
        $st->execute([strtoupper($q)]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) {
            return $row;
        }
        if (ctype_digit($q)) {
            $st = $pdo->prepare('SELECT * FROM families WHERE id = ?' . $priv . ' LIMIT 1');
            $st->execute([(int)$q]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row !== false) {
                return $row;
            }
        }
        return null;
    }
    if ($fallbackPersonId > 0) {
        $st = $pdo->prepare(
            'SELECT * FROM families WHERE (husband_id = ? OR wife_id = ?)' . $priv . '
              ORDER BY (marriage_date IS NULL OR marriage_date = ""), marriage_date, id LIMIT 1'
        );
        $st->execute([$fallbackPersonId, $fallbackPersonId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) {
            return $row;
        }
    }
    $row = $pdo->query('SELECT * FROM families WHERE 1=1' . $priv . ' ORDER BY gramps_id, id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    return $row !== false ? $row : null;
}

function report_parents(PDO $pdo, int $childId): array
{
    static $cache = [];
    if (isset($cache[$childId])) {
        return $cache[$childId];
    }
    $st = $pdo->prepare(
        'SELECT f.husband_id, f.wife_id
           FROM family_children fc JOIN families f ON f.id = fc.family_id
          WHERE fc.child_id = ?'
    );
    $st->execute([$childId]);
    $best = [null, null];
    $bestScore = -1;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $score = (int)($row['husband_id'] !== null) + (int)($row['wife_id'] !== null);
        if ($score > $bestScore) {
            $bestScore = $score;
            $best = [
                $row['husband_id'] ? (int)$row['husband_id'] : null,
                $row['wife_id'] ? (int)$row['wife_id'] : null,
            ];
        }
    }
    return $cache[$childId] = $best;
}

function report_families_of(PDO $pdo, int $personId): array
{
    $st = $pdo->prepare(
        'SELECT * FROM families WHERE husband_id = ? OR wife_id = ?
          ORDER BY (marriage_date IS NULL OR marriage_date = ""), marriage_date, id'
    );
    $st->execute([$personId, $personId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function report_children_of(PDO $pdo, int $familyId): array
{
    $st = $pdo->prepare(
        'SELECT p.id, p.gramps_id, p.given_name, p.surname, p.prefix, p.sex,
                p.birth_date, p.birth_date_raw, p.birth_place,
                p.death_date, p.death_date_raw, p.death_place
           FROM family_children fc JOIN people p ON p.id = fc.child_id
          WHERE fc.family_id = ?'
        . (is_privacy_restricted() ? ' AND NOT ' . privacy_living_sql('p') : '') . '
          ORDER BY (p.birth_date IS NULL OR p.birth_date = ""), p.birth_date,
                   p.surname, p.given_name, p.id'
    );
    $st->execute([$familyId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function report_person_events(PDO $pdo, int $personId): array
{
    $st = $pdo->prepare(
        'SELECT e.event_type, e.description, e.date_val, e.date_raw, pl.name AS place_name,
                ep.role
           FROM event_participants ep
           JOIN events e ON e.id = ep.event_id
           LEFT JOIN places pl ON pl.id = e.place_id
          WHERE ep.person_id = ?'
        . (is_privacy_restricted() ? ' AND ' . privacy_event_condition_sql('e.id') : '') . '
          ORDER BY (e.date_val IS NULL OR e.date_val = ""), e.date_val, ep.ord, e.id'
    );
    $st->execute([$personId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function report_family_events(PDO $pdo, int $familyId): array
{
    $st = $pdo->prepare(
        'SELECT e.event_type, e.description, e.date_val, e.date_raw, pl.name AS place_name
           FROM event_families ef
           JOIN events e ON e.id = ef.event_id
           LEFT JOIN places pl ON pl.id = e.place_id
          WHERE ef.family_id = ?'
        . (is_privacy_restricted() ? ' AND ' . privacy_event_condition_sql('e.id') : '') . '
          ORDER BY ef.ord, (e.date_val IS NULL OR e.date_val = ""), e.date_val, e.id'
    );
    $st->execute([$familyId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Dokumentkopf-Hilfe. */
function report_doc(string $title, string $subtitle, array $blocks, array $opts = []): array
{
    return [
        'title' => $title,
        'subtitle' => $subtitle,
        'meta' => $opts['meta'] ?? [L('reports.created_on', fmt_date(date('Y-m-d')))],
        'landscape' => !empty($opts['landscape']),
        'no_header' => !empty($opts['no_header']),
        'blocks' => $blocks,
    ];
}

/* ================================================================== */
/*  Berichte                                                           */
/* ================================================================== */

/** Ahnentafel (Kekule-Nummern) mit bis zu 8 Generationen. */
function report_build_ancestor(PDO $pdo, array $person, int $maxGen = 5): array
{
    $gen = max(1, min(8, $maxGen));
    $current = [1 => $person];
    $blocks = [];
    $known = 0;
    for ($g = 1; $g <= $gen; $g++) {
        $start = 1 << ($g - 1);
        $end = $start * 2;
        $rows = [];
        $hasAny = false;
        for ($i = $start; $i < $end; $i++) {
            $p = $current[$i] ?? null;
            if ($p) {
                $known++;
                $hasAny = true;
            }
            $rows[] = [
                (string)$i,
                $p ? report_name($p) : '—',
                $p ? report_birth_text($p) : '',
                $p ? trim((string)($p['birth_place'] ?? '')) : '',
                $p ? report_death_text($p) : '',
                $p ? trim((string)($p['death_place'] ?? '')) : '',
                $p ? (string)$p['gramps_id'] : '',
            ];
        }
        $blocks[] = ['type' => 'heading', 'text' => L('reports.generation_n', (string)$g)];
        if (!$hasAny && $g > 1) {
            $blocks[] = ['type' => 'small', 'text' => L('reports.no_entries')];
            break;
        }
        $blocks[] = [
            'type' => 'table',
            'headers' => [L('reports.col_nr'), L('col.name'), L('col.birth'), L('reports.col_place'),
                          L('col.death'), L('reports.col_place'), L('col.id')],
            'widths' => [7, 30, 15, 18, 15, 18, 10],
            'rows' => $rows,
            'empty' => L('reports.no_entries'),
        ];
        if ($g < $gen) {
            $next = [];
            foreach ($current as $idx => $cp) {
                if (!$cp) {
                    $next[$idx * 2] = null;
                    $next[$idx * 2 + 1] = null;
                    continue;
                }
                [$fid, $mid] = report_parents($pdo, (int)$cp['id']);
                $next[$idx * 2] = $fid ? report_person_row($pdo, $fid) : null;
                $next[$idx * 2 + 1] = $mid ? report_person_row($pdo, $mid) : null;
            }
            $current = $next;
        }
    }
    $blocks[] = ['type' => 'small', 'text' => L('reports.ancestor_known', (string)$known, (string)((1 << $gen) - 1))];
    return report_doc(
        L('reports.ancestor'),
        L('reports.ancestor_sub', report_name($person), (string)$person['gramps_id']),
        $blocks,
        ['landscape' => true]
    );
}

/** Nachkommenliste (nummerierte Gliederung, inkl. Partner). */
function report_build_descendant(PDO $pdo, array $root, int $maxGen = 4): array
{
    $gens = max(1, min(6, $maxGen));
    $rows = [];
    $walk = function (array $p, int $depth, string $number, array $path) use (&$walk, &$rows, $pdo, $gens) {
        $spouseNames = [];
        $childIds = [];
        foreach (report_families_of($pdo, (int)$p['id']) as $f) {
            $spouseId = (int)$f['husband_id'] === (int)$p['id'] ? (int)($f['wife_id'] ?? 0) : (int)($f['husband_id'] ?? 0);
            if ($spouseId > 0 && $spouseId !== (int)$p['id']) {
                $sp = report_person_row($pdo, $spouseId);
                if ($sp) {
                    $spouseNames[$spouseId] = report_name($sp);
                }
            }
            foreach (report_children_of($pdo, (int)$f['id']) as $ch) {
                $cid = (int)$ch['id'];
                if ($cid !== (int)$p['id']) {
                    $childIds[$cid] = $ch;
                }
            }
        }
        $name = report_name($p);
        if ($spouseNames) {
            $name .= ' & ' . implode(', ', array_values(array_unique($spouseNames)));
        }
        $rows[] = [
            (string)$depth, $number, $name,
            report_birth_text($p), trim((string)($p['birth_place'] ?? '')),
            report_death_text($p), trim((string)($p['death_place'] ?? '')),
            (string)$p['gramps_id'],
        ];
        if ($depth >= $gens) {
            return;
        }
        $children = array_values($childIds);
        usort($children, function ($a, $b) {
            $ba = (string)($a['birth_date'] ?? '');
            $bb = (string)($b['birth_date'] ?? '');
            if ($ba !== $bb) {
                if ($ba === '') return 1;
                if ($bb === '') return -1;
                return strcmp($ba, $bb);
            }
            return strcmp(report_name($a), report_name($b));
        });
        $newPath = $path;
        $newPath[] = (int)$p['id'];
        foreach ($children as $i => $ch) {
            $cid = (int)$ch['id'];
            if (in_array($cid, $newPath, true)) {
                continue;
            }
            $walk($ch, $depth + 1, $number . '.' . ($i + 1), $newPath);
        }
    };
    $walk($root, 1, '1', []);
    $blocks = [[
        'type' => 'table',
        'headers' => [L('reports.col_gen'), L('reports.col_number'), L('col.name'),
                      L('col.birth'), L('reports.col_place'), L('col.death'), L('reports.col_place'), L('col.id')],
        'widths' => [6, 9, 28, 14, 16, 14, 16, 9],
        'rows' => $rows,
        'empty' => L('reports.no_entries'),
    ]];
    return report_doc(
        L('reports.descendant'),
        L('reports.descendant_sub', report_name($root), (string)$root['gramps_id']),
        $blocks,
        ['landscape' => true]
    );
}

/** Familienblatt: Eltern, Familienereignisse, Kinder. */
function report_build_family_group(PDO $pdo, array $family): array
{
    $h = $family['husband_id'] ? report_person_row($pdo, (int)$family['husband_id']) : null;
    $w = $family['wife_id'] ? report_person_row($pdo, (int)$family['wife_id']) : null;
    $blocks = [];

    $parentRows = [];
    if ($h) {
        $parentRows[] = [L('reports.father'), report_name($h) . ' (' . $h['gramps_id'] . ')', report_vital($h)];
    }
    if ($w) {
        $parentRows[] = [L('reports.mother'), report_name($w) . ' (' . $w['gramps_id'] . ')', report_vital($w)];
    }
    $blocks[] = ['type' => 'heading', 'text' => L('reports.person_parents')];
    $blocks[] = [
        'type' => 'table',
        'headers' => [L('reports.col_role'), L('col.name'), L('reports.life_data')],
        'widths' => [16, 38, 46],
        'rows' => $parentRows,
        'empty' => L('reports.no_entries'),
    ];

    $evRows = [];
    $hasMarriage = false;
    foreach (report_family_events($pdo, (int)$family['id']) as $ev) {
        $type = (string)($ev['event_type'] ?? '');
        if (stripos($type, 'marriage') !== false) {
            $hasMarriage = true;
        }
        $evRows[] = [
            $type,
            report_date_text($ev['date_val'] ?? '', $ev['date_raw'] ?? ''),
            trim((string)($ev['place_name'] ?? '')),
            trim((string)($ev['description'] ?? '')),
        ];
    }
    $hideMarriage = is_privacy_restricted()
        && (($family['husband_id'] && !$h) || ($family['wife_id'] && !$w));
    if (!$hasMarriage && !$hideMarriage && trim((string)($family['marriage_date'] ?? '')) !== '') {
        array_unshift($evRows, [
            L('reports.marriage'),
            report_date_text($family['marriage_date'] ?? '', $family['marriage_date_raw'] ?? ''),
            trim((string)($family['marriage_place'] ?? '')),
            '',
        ]);
    }
    $blocks[] = ['type' => 'heading', 'text' => L('reports.family_events')];
    $blocks[] = [
        'type' => 'table',
        'headers' => [L('reports.col_event'), L('reports.col_date'), L('reports.col_place'), L('reports.col_description')],
        'widths' => [20, 18, 28, 34],
        'rows' => $evRows,
        'empty' => L('reports.no_entries'),
    ];

    $childRows = [];
    foreach (report_children_of($pdo, (int)$family['id']) as $i => $ch) {
        $childRows[] = [
            (string)($i + 1),
            report_name($ch),
            report_birth_text($ch),
            trim((string)($ch['birth_place'] ?? '')),
            report_death_text($ch),
            trim((string)($ch['death_place'] ?? '')),
            (string)$ch['gramps_id'],
        ];
    }
    $blocks[] = ['type' => 'heading', 'text' => L('reports.children')];
    $blocks[] = [
        'type' => 'table',
        'headers' => [L('reports.col_nr'), L('col.name'), L('col.birth'), L('reports.col_place'),
                      L('col.death'), L('reports.col_place'), L('col.id')],
        'widths' => [7, 30, 15, 18, 15, 18, 10],
        'rows' => $childRows,
        'empty' => L('reports.no_entries'),
    ];
    return report_doc(
        L('reports.family_group'),
        L('reports.family_group_sub', (string)$family['gramps_id']),
        $blocks
    );
}

/** Personenblatt: Stammdaten, Ereignisse, Familien, Quellen. */
function report_build_person(PDO $pdo, array $p): array
{
    $pid = (int)$p['id'];
    $blocks = [];

    [$fid, $mid] = report_parents($pdo, $pid);
    $father = $fid ? report_person_row($pdo, $fid) : null;
    $mother = $mid ? report_person_row($pdo, $mid) : null;

    $sexMap = ['F' => L('reports.sex_f'), 'M' => L('reports.sex_m'), 'U' => L('reports.sex_u')];
    $kv = [
        [L('col.name'), report_name($p)],
        [L('col.id'), (string)$p['gramps_id']],
        [L('reports.sex'), $sexMap[(string)$p['sex']] ?? L('reports.sex_u')],
        [L('col.birth'), trim(report_birth_text($p) . (trim((string)($p['birth_place'] ?? '')) !== '' ? ', ' . $p['birth_place'] : ''))],
        [L('col.death'), trim(report_death_text($p) . (trim((string)($p['death_place'] ?? '')) !== '' ? ', ' . $p['death_place'] : ''))],
        [L('reports.father'), $father ? report_name($father) . ' (' . $father['gramps_id'] . ')' : '—'],
        [L('reports.mother'), $mother ? report_name($mother) . ' (' . $mother['gramps_id'] . ')' : '—'],
    ];
    $blocks[] = ['type' => 'heading', 'text' => L('reports.person_data')];
    $blocks[] = ['type' => 'kv', 'rows' => $kv];

    $evRows = [];
    foreach (report_person_events($pdo, $pid) as $ev) {
        $evRows[] = [
            (string)($ev['event_type'] ?? ''),
            (string)($ev['role'] ?? ''),
            report_date_text($ev['date_val'] ?? '', $ev['date_raw'] ?? ''),
            trim((string)($ev['place_name'] ?? '')),
            trim((string)($ev['description'] ?? '')),
        ];
    }
    $blocks[] = ['type' => 'heading', 'text' => L('reports.person_events')];
    $blocks[] = [
        'type' => 'table',
        'headers' => [L('reports.col_event'), L('reports.col_role'), L('reports.col_date'),
                      L('reports.col_place'), L('reports.col_description')],
        'widths' => [18, 15, 18, 24, 25],
        'rows' => $evRows,
        'empty' => L('reports.no_entries'),
    ];

    $famRows = [];
    foreach (report_families_of($pdo, $pid) as $f) {
        $spouseId = (int)$f['husband_id'] === $pid ? (int)($f['wife_id'] ?? 0) : (int)($f['husband_id'] ?? 0);
        $sp = $spouseId ? report_person_row($pdo, $spouseId) : null;
        if (is_privacy_restricted() && $spouseId > 0 && $sp === null) {
            continue; // lebender Partner: Familie nicht anzeigen
        }
        $kids = report_children_of($pdo, (int)$f['id']);
        $famRows[] = [
            $sp ? report_name($sp) . ' (' . $sp['gramps_id'] . ')' : '—',
            report_date_text($f['marriage_date'] ?? '', $f['marriage_date_raw'] ?? ''),
            trim((string)($f['marriage_place'] ?? '')),
            (string)count($kids),
        ];
    }
    $blocks[] = ['type' => 'heading', 'text' => L('reports.person_families')];
    $blocks[] = [
        'type' => 'table',
        'headers' => [L('reports.spouse'), L('reports.marriage'), L('reports.col_place'), L('reports.children')],
        'widths' => [30, 18, 28, 14],
        'rows' => $famRows,
        'empty' => L('reports.no_entries'),
    ];

    $srcSt = $pdo->prepare(
        'SELECT DISTINCT s.gramps_id, s.title, s.author, c.page
           FROM sources s
           JOIN citations c ON c.source_id = s.id
           LEFT JOIN person_citations pc ON pc.citation_id = c.id
          WHERE pc.person_id = ? OR c.person_id = ?
          ORDER BY s.title, c.page'
    );
    $srcSt->execute([$pid, $pid]);
    $srcRows = [];
    foreach ($srcSt->fetchAll(PDO::FETCH_ASSOC) as $sr) {
        $srcRows[] = [
            (string)$sr['gramps_id'],
            (string)$sr['title'],
            (string)$sr['author'],
            (string)($sr['page'] ?? ''),
        ];
    }
    $blocks[] = ['type' => 'heading', 'text' => L('reports.person_sources')];
    $blocks[] = [
        'type' => 'table',
        'headers' => [L('col.id'), L('reports.col_title'), L('reports.col_author'), L('reports.page')],
        'widths' => [12, 40, 26, 22],
        'rows' => $srcRows,
        'empty' => L('reports.no_entries'),
    ];

    return report_doc(
        L('reports.person_report'),
        L('reports.person_sub', report_name($p), (string)$p['gramps_id']),
        $blocks
    );
}

/** Ortsverzeichnis mit Ereignis-/Personenzahlen und Koordinaten. */
function report_build_place_index(PDO $pdo, string $q = ''): array
{
    $where = '';
    $params = [];
    $q = trim($q);
    if ($q !== '') {
        [$cond, $params] = search_like_cond(
            ['p.name', 'p.gramps_id', 'p.place_type', 'p.loc_city', 'p.loc_locality',
             'p.loc_county', 'p.loc_state', 'p.loc_country', 'p.loc_street'],
            $q
        );
        if ($cond !== '') {
            $where = ' WHERE ' . $cond;
        }
    }
    $sql =
        'SELECT p.id, p.gramps_id, p.name, p.place_type, p.loc_city, p.loc_locality,
                p.loc_county, p.loc_state, p.loc_country, p.latitude, p.longitude,
                COALESCE(e.cnt, 0) AS event_count, COALESCE(ep.cnt, 0) AS person_count
           FROM places p
           LEFT JOIN (SELECT place_id, COUNT(*) cnt FROM events WHERE place_id IS NOT NULL GROUP BY place_id) e
                  ON e.place_id = p.id
           LEFT JOIN (SELECT e2.place_id, COUNT(DISTINCT ep2.person_id) cnt
                        FROM events e2 JOIN event_participants ep2 ON ep2.event_id = e2.id
                       WHERE e2.place_id IS NOT NULL GROUP BY e2.place_id) ep
                  ON ep.place_id = p.id'
        . $where .
        ' ORDER BY p.name, p.place_type, p.gramps_id';
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $rows = [];
    $withGeo = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $locParts = [];
        foreach (['loc_locality', 'loc_city', 'loc_county', 'loc_state', 'loc_country'] as $k) {
            $v = trim((string)($r[$k] ?? ''));
            if ($v !== '' && !in_array($v, $locParts, true)) {
                $locParts[] = $v;
            }
        }
        $geo = '';
        if ($r['latitude'] !== null && $r['longitude'] !== null) {
            $withGeo++;
            $geo = number_format((float)$r['latitude'], 4, '.', '') . ', ' . number_format((float)$r['longitude'], 4, '.', '');
        }
        $rows[] = [
            (string)$r['name'],
            (string)($r['place_type'] ?? ''),
            implode(', ', $locParts),
            $geo,
            (string)(int)$r['event_count'],
            (string)(int)$r['person_count'],
            (string)$r['gramps_id'],
        ];
    }
    $blocks = [
        ['type' => 'small', 'text' => L('reports.place_count', (string)count($rows)) . ' · ' . L('reports.place_geo_count', (string)$withGeo)],
        [
            'type' => 'table',
            'headers' => [L('reports.col_place'), L('reports.col_type'), L('reports.col_location'),
                          L('reports.col_coords'), L('reports.col_events'), L('reports.col_persons'), L('col.id')],
            'widths' => [28, 13, 30, 18, 10, 10, 10],
            'rows' => $rows,
            'empty' => L('reports.no_entries'),
        ],
    ];
    return report_doc(
        L('reports.place_index'),
        $q !== '' ? L('reports.filter_sub', $q) : L('reports.place_index_sub'),
        $blocks,
        ['landscape' => true]
    );
}

/** Quellenverzeichnis mit Archiv und Zitationszahl. */
function report_build_source_index(PDO $pdo, string $q = ''): array
{
    $where = '';
    $params = [];
    $q = trim($q);
    if ($q !== '') {
        [$cond, $params] = search_like_cond(
            ['s.title', 's.author', 's.publication', 's.gramps_id', 's.abbrev', 'r.name'],
            $q
        );
        if ($cond !== '') {
            $where = ' WHERE ' . $cond;
        }
    }
    $sql =
        'SELECT s.gramps_id, s.title, s.author, s.publication,
                COALESCE(r.name, "") AS repo_name, COALESCE(c.cnt, 0) AS cit_count
           FROM sources s
           LEFT JOIN repositories r ON r.id = s.repository_id
           LEFT JOIN (SELECT source_id, COUNT(*) cnt FROM citations GROUP BY source_id) c
                  ON c.source_id = s.id'
        . $where .
        ' ORDER BY s.title, s.gramps_id';
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[] = [
            (string)$r['gramps_id'],
            (string)$r['title'],
            (string)$r['author'],
            (string)$r['publication'],
            (string)$r['repo_name'],
            (string)(int)$r['cit_count'],
        ];
    }
    $blocks = [
        ['type' => 'small', 'text' => L('reports.source_count', (string)count($rows))],
        [
            'type' => 'table',
            'headers' => [L('col.id'), L('reports.col_title'), L('reports.col_author'),
                          L('reports.col_publication'), L('reports.col_repository'), L('reports.col_citations')],
            'widths' => [10, 34, 22, 28, 26, 10],
            'rows' => $rows,
            'empty' => L('reports.no_entries'),
        ],
    ];
    return report_doc(
        L('reports.source_index'),
        $q !== '' ? L('reports.filter_sub', $q) : L('reports.source_index_sub'),
        $blocks,
        ['landscape' => true]
    );
}

/** Inventarbericht: Bestand, Geschlechter, Jahresspannen, Top-Nachnamen/Ereignisse, Medien. */
function report_build_inventory(PDO $pdo): array
{
    $blocks = [];
    $restricted = is_privacy_restricted();
    $countWhere = static function (string $type, string $table) use ($restricted): string {
        if (!$restricted) {
            return '';
        }
        if ($type === 'people') return ' WHERE NOT ' . privacy_living_sql('');
        if ($type === 'families') return ' WHERE ' . privacy_partner_condition_sql($table . '.husband_id', $table . '.wife_id');
        if ($type === 'events') return ' WHERE ' . privacy_event_condition_sql($table . '.id');
        if ($type === 'citations') return ' WHERE ' . privacy_citation_condition_sql($table . '.person_id', $table . '.event_id');
        if ($type === 'notes') return ' WHERE ' . privacy_note_condition_sql($table . '.id', $table . '.person_id');
        if ($type === 'media') return ' WHERE ' . privacy_media_condition_sql($table . '.id', $table . '.person_id');
        return '';
    };
    $countMap = [
        'people' => 'type.people', 'families' => 'type.families', 'events' => 'type.events',
        'places' => 'type.places', 'sources' => 'type.sources', 'citations' => 'type.citations',
        'repositories' => 'type.repositories', 'notes' => 'type.notes', 'media' => 'type.media',
        'tags' => 'type.tags',
    ];
    $counts = [];
    foreach ($countMap as $tbl => $labelKey) {
        $sql = 'SELECT COUNT(*) FROM ' . $tbl . $countWhere($tbl, $tbl);
        $counts[L($labelKey)] = (int)$pdo->query($sql)->fetchColumn();
    }
    $invRows = [];
    foreach ($counts as $label => $cnt) {
        $invRows[] = [(string)$label, number_format($cnt, 0, ',', '.')];
    }
    $blocks[] = ['type' => 'heading', 'text' => L('reports.inventory_overview')];
    $blocks[] = [
        'type' => 'table',
        'headers' => [L('reports.col_object'), L('reports.col_count')],
        'widths' => [60, 30],
        'rows' => $invRows,
        'empty' => L('reports.no_entries'),
    ];

    $sexCounts = ['F' => 0, 'M' => 0, 'U' => 0];
    $sexSql = 'SELECT sex, COUNT(*) c FROM people'
        . ($restricted ? ' WHERE NOT ' . privacy_living_sql('') : '') . ' GROUP BY sex';
    foreach ($pdo->query($sexSql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $k = (string)($r['sex'] ?? 'U');
        if (!isset($sexCounts[$k])) {
            $k = 'U';
        }
        $sexCounts[$k] += (int)$r['c'];
    }
    $yr = static function (string $col) use ($pdo, $restricted): string {
        $r = $pdo->query(
            "SELECT MIN(YEAR($col)) mn, MAX(YEAR($col)) mx FROM people
              WHERE $col IS NOT NULL AND $col <> '' AND $col > '1000-01-01'"
            . ($restricted ? ' AND NOT ' . privacy_living_sql('') : '')
        )->fetch(PDO::FETCH_ASSOC);
        if (!$r || $r['mn'] === null || $r['mx'] === null) {
            return '—';
        }
        return (string)$r['mn'] . ' – ' . (string)$r['mx'];
    };
    $blocks[] = ['type' => 'heading', 'text' => L('reports.inventory_persons')];
    $blocks[] = [
        'type' => 'kv',
        'rows' => [
            [L('reports.sex_f'), (string)$sexCounts['F']],
            [L('reports.sex_m'), (string)$sexCounts['M']],
            [L('reports.sex_u'), (string)$sexCounts['U']],
            [L('reports.inventory_birth_years'), $yr('birth_date')],
            [L('reports.inventory_death_years'), $yr('death_date')],
            [L('reports.inventory_places_geo'), (string)(int)$pdo->query('SELECT COUNT(*) FROM places WHERE latitude IS NOT NULL AND longitude IS NOT NULL')->fetchColumn()],
        ],
    ];

    $surnameRows = [];
    $surnameSql = "SELECT surname, COUNT(*) c FROM people WHERE surname <> ''"
        . ($restricted ? ' AND NOT ' . privacy_living_sql('') : '')
        . ' GROUP BY surname ORDER BY c DESC, surname LIMIT 15';
    foreach ($pdo->query($surnameSql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $surnameRows[] = [(string)$r['surname'], number_format((int)$r['c'], 0, ',', '.')];
    }
    $blocks[] = ['type' => 'heading', 'text' => L('reports.inventory_top_surnames')];
    $blocks[] = [
        'type' => 'table',
        'headers' => [L('col.name'), L('reports.col_count')],
        'widths' => [60, 30],
        'rows' => $surnameRows,
        'empty' => L('reports.no_entries'),
    ];

    $eventRows = [];
    $eventSql = "SELECT event_type, COUNT(*) c FROM events WHERE event_type <> ''"
        . ($restricted ? ' AND ' . privacy_event_condition_sql('events.id') : '')
        . ' GROUP BY event_type ORDER BY c DESC, event_type LIMIT 15';
    foreach ($pdo->query($eventSql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $eventRows[] = [(string)$r['event_type'], number_format((int)$r['c'], 0, ',', '.')];
    }
    $blocks[] = ['type' => 'heading', 'text' => L('reports.inventory_top_events')];
    $blocks[] = [
        'type' => 'table',
        'headers' => [L('reports.col_event'), L('reports.col_count')],
        'widths' => [60, 30],
        'rows' => $eventRows,
        'empty' => L('reports.no_entries'),
    ];

    // Medien: Datensaetze, Dateien im Medienordner, fehlende Dateien, Groesse
    $mediaSql = 'SELECT file_name FROM media'
        . ($restricted ? ' WHERE ' . privacy_media_condition_sql('media.id', 'media.person_id') : '');
    $mediaRows = $pdo->query($mediaSql)->fetchAll(PDO::FETCH_COLUMN);
    $fileCount = 0;
    $totalBytes = 0;
    $dir = media_dir();
    if (is_dir($dir)) {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || $entry[0] === '.') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_file($path)) {
                $fileCount++;
                $totalBytes += (int)filesize($path);
            }
        }
    }
    $missing = 0;
    foreach ($mediaRows as $fn) {
        $fn = trim((string)$fn);
        if ($fn !== '' && !is_file($dir . DIRECTORY_SEPARATOR . $fn)) {
            $missing++;
        }
    }
    $mb = $totalBytes / (1024 * 1024);
    $blocks[] = ['type' => 'heading', 'text' => L('reports.inventory_media')];
    $blocks[] = [
        'type' => 'kv',
        'rows' => [
            [L('type.media'), (string)count($mediaRows)],
            [L('reports.inventory_files'), (string)$fileCount],
            [L('reports.inventory_missing_files'), (string)$missing],
            [L('reports.inventory_size'), number_format($mb, 2, ',', '.') . ' MB'],
        ],
    ];
    return report_doc(L('reports.inventory'), L('reports.inventory_sub'), $blocks);
}

/** Deckblatt mit frei waehlbaren Texten. */
function report_build_cover(array $q): array
{
    $user = current_user();
    $defaultAuthor = $user ? trim((string)($user['display_name'] ?? $user['username'] ?? '')) : '';
    $title = trim((string)($q['cover_title'] ?? ''));
    $subtitle = trim((string)($q['cover_subtitle'] ?? ''));
    $author = trim((string)($q['cover_author'] ?? ''));
    $note = trim((string)($q['cover_note'] ?? ''));
    if ($title === '') {
        $title = L('reports.cover_default_title');
    }
    if ($subtitle === '') {
        $subtitle = defined('SITE_NAME') ? SITE_NAME : 'Gramps Web';
    }
    if ($author === '') {
        $author = $defaultAuthor;
    }
    $blocks = [[
        'type' => 'cover',
        'title' => $title,
        'subtitle' => $subtitle,
        'author' => $author,
        'date' => fmt_date(date('Y-m-d')),
        'note' => $note,
    ]];
    return report_doc(L('reports.cover'), '', $blocks, ['no_header' => true]);
}

/** Dokument fuer einen neuen Bericht anhand GET-Parametern bauen. */
function report_build_document(PDO $pdo, string $report, array $q): array
{
    switch ($report) {
        case 'ancestor':
            $p = report_resolve_person($pdo, (string)($q['person'] ?? ''));
            if (!$p) {
                return report_doc(L('reports.ancestor'), L('reports.no_person'), [
                    ['type' => 'small', 'text' => L('reports.no_person_hint')],
                ]);
            }
            $gen = (int)($q['gen'] ?? 5);
            return report_build_ancestor($pdo, $p, $gen);
        case 'descendant':
            $p = report_resolve_person($pdo, (string)($q['person'] ?? ''));
            if (!$p) {
                return report_doc(L('reports.descendant'), L('reports.no_person'), [
                    ['type' => 'small', 'text' => L('reports.no_person_hint')],
                ]);
            }
            $gen = (int)($q['gen'] ?? 4);
            return report_build_descendant($pdo, $p, $gen);
        case 'family_group':
            $base = report_resolve_person($pdo, '');
            $fam = report_resolve_family($pdo, (string)($q['family'] ?? ''), $base ? (int)$base['id'] : 0);
            if (!$fam) {
                return report_doc(L('reports.family_group'), L('reports.no_family'), [
                    ['type' => 'small', 'text' => L('reports.no_family_hint')],
                ]);
            }
            return report_build_family_group($pdo, $fam);
        case 'person':
            $p = report_resolve_person($pdo, (string)($q['person'] ?? ''));
            if (!$p) {
                return report_doc(L('reports.person_report'), L('reports.no_person'), [
                    ['type' => 'small', 'text' => L('reports.no_person_hint')],
                ]);
            }
            return report_build_person($pdo, $p);
        case 'place_index':
            return report_build_place_index($pdo, (string)($q['q'] ?? ''));
        case 'source_index':
            return report_build_source_index($pdo, (string)($q['q'] ?? ''));
        case 'inventory':
            return report_build_inventory($pdo);
        case 'cover':
            return report_build_cover($q);
    }
    return report_doc(L('reports.title'), '', [['type' => 'small', 'text' => L('reports.no_entries')]]);
}

/* ================================================================== */
/*  Ausgabe: HTML, Druck, PDF                                         */
/* ================================================================== */

/** HTML-Blocks fuer die interaktive Seite und die Druckansicht. */
function report_render_blocks_html(array $doc): string
{
    $out = '';
    if (empty($doc['no_header'])) {
        $out .= '<h2 class="report-title">' . e((string)$doc['title']) . '</h2>';
        if (!empty($doc['subtitle'])) {
            $out .= '<p class="report-subtitle">' . e((string)$doc['subtitle']) . '</p>';
        }
        if (!empty($doc['meta'])) {
            $out .= '<p class="report-meta">' . e(implode(' · ', (array)$doc['meta'])) . '</p>';
        }
    }
    foreach ((array)$doc['blocks'] as $b) {
        $type = (string)($b['type'] ?? '');
        if ($type === 'heading') {
            $out .= '<h3 class="report-heading">' . e((string)$b['text']) . '</h3>';
        } elseif ($type === 'text') {
            $out .= '<p class="report-text">' . nl2br(e((string)$b['text'])) . '</p>';
        } elseif ($type === 'small') {
            $out .= '<p class="report-meta">' . e((string)$b['text']) . '</p>';
        } elseif ($type === 'kv') {
            $out .= '<table class="report-kv"><tbody>';
            foreach ((array)$b['rows'] as $row) {
                $out .= '<tr><th scope="row">' . e((string)$row[0]) . '</th><td>'
                      . nl2br(e((string)$row[1])) . '</td></tr>';
            }
            $out .= '</tbody></table>';
        } elseif ($type === 'table') {
            $rows = (array)($b['rows'] ?? []);
            if (!$rows) {
                $out .= '<p class="report-meta">' . e((string)($b['empty'] ?? L('reports.no_entries'))) . '</p>';
                continue;
            }
            $out .= '<div class="table-wrap"><table class="data report-table"><thead><tr>';
            foreach ((array)$b['headers'] as $h) {
                $out .= '<th>' . e((string)$h) . '</th>';
            }
            $out .= '</tr></thead><tbody>';
            foreach ($rows as $row) {
                $out .= '<tr>';
                foreach ($row as $cell) {
                    $out .= '<td>' . nl2br(e((string)$cell)) . '</td>';
                }
                $out .= '</tr>';
            }
            $out .= '</tbody></table></div>';
        } elseif ($type === 'cover') {
            $out .= '<div class="report-cover">';
            $out .= '<div class="report-cover-title">' . e((string)$b['title']) . '</div>';
            if (!empty($b['subtitle'])) {
                $out .= '<div class="report-cover-subtitle">' . e((string)$b['subtitle']) . '</div>';
            }
            $out .= '<div class="report-cover-rule"></div>';
            if (!empty($b['author'])) {
                $out .= '<div class="report-cover-author">' . e((string)$b['author']) . '</div>';
            }
            if (!empty($b['date'])) {
                $out .= '<div class="report-cover-date">' . e((string)$b['date']) . '</div>';
            }
            if (!empty($b['note'])) {
                $out .= '<div class="report-cover-note">' . nl2br(e((string)$b['note'])) . '</div>';
            }
            $out .= '</div>';
        } elseif ($type === 'pagebreak') {
            $out .= '<div class="report-pagebreak"></div>';
        }
    }
    return $out;
}

/** PDF-tauglicher Text (FPDF-Kernschriften nutzen Windows-1252). */
function report_pdf_str(string $s): string
{
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    if (function_exists('iconv')) {
        $r = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $s);
        if ($r !== false) {
            return $r;
        }
    }
    $r = @mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
    return is_string($r) ? $r : $s;
}

/** PDF-Dokument erzeugen und als Binaerstring liefern. */
function report_render_pdf(array $doc): string
{
    require_once __DIR__ . '/fpdf.php';
    $landscape = !empty($doc['landscape']);
    $pdf = new FPDF($landscape ? 'L' : 'P', 'mm', 'A4');
    $pdf->SetAutoPageBreak(true, 15);
    $pdf->SetMargins(15, 15, 15);
    $pageW = $landscape ? 297 : 210;
    $pageH = $landscape ? 210 : 297;
    $contentW = $pageW - 30;
    $marginX = 15;

    $pdf->AddPage();
    if (empty($doc['no_header'])) {
        $pdf->SetFont('Helvetica', 'B', 16);
        $pdf->Cell(0, 8, report_pdf_str((string)$doc['title']), 0, 1);
        if (!empty($doc['subtitle'])) {
            $pdf->SetFont('Helvetica', '', 11);
            $pdf->Cell(0, 6, report_pdf_str((string)$doc['subtitle']), 0, 1);
        }
        if (!empty($doc['meta'])) {
            $pdf->SetFont('Helvetica', '', 8.5);
            $pdf->SetTextColor(90, 100, 110);
            $pdf->Cell(0, 5, report_pdf_str(implode(' · ', (array)$doc['meta'])), 0, 1);
            $pdf->SetTextColor(0, 0, 0);
        }
        $pdf->Ln(2);
        $pdf->SetDrawColor(180, 190, 188);
        $pdf->Line($marginX, $pdf->GetY(), $pageW - 15, $pdf->GetY());
        $pdf->Ln(3);
    }

    $drawTableHeader = function (array $headers, array $widths) use ($pdf) {
        $pdf->SetFont('Helvetica', 'B', 8);
        $pdf->SetFillColor(232, 242, 240);
        $pdf->SetTextColor(15, 76, 70);
        foreach ($headers as $i => $h) {
            $pdf->Cell($widths[$i], 6.5, report_pdf_str((string)$h), 1, 0, 'L', true);
        }
        $pdf->Ln();
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetFont('Helvetica', '', 8);
    };

    foreach ((array)$doc['blocks'] as $b) {
        $type = (string)($b['type'] ?? '');
        if ($type === 'heading') {
            if ($pdf->GetY() + 12 > $pageH - 15) {
                $pdf->AddPage();
            }
            $pdf->Ln(2);
            $pdf->SetFont('Helvetica', 'B', 11);
            $pdf->Cell(0, 6.5, report_pdf_str((string)$b['text']), 0, 1);
            $pdf->SetFont('Helvetica', '', 9);
        } elseif ($type === 'text') {
            $pdf->SetFont('Helvetica', '', 9.5);
            $pdf->MultiCell($contentW, 5, report_pdf_str((string)$b['text']));
            $pdf->Ln(1);
        } elseif ($type === 'small') {
            $pdf->SetFont('Helvetica', '', 8.5);
            $pdf->SetTextColor(90, 100, 110);
            $pdf->MultiCell($contentW, 4.5, report_pdf_str((string)$b['text']));
            $pdf->SetTextColor(0, 0, 0);
        } elseif ($type === 'kv') {
            $labelW = 52;
            $valW = $contentW - $labelW;
            foreach ((array)$b['rows'] as $row) {
                if ($pdf->GetY() + 7 > $pageH - 15) {
                    $pdf->AddPage();
                }
                $y = $pdf->GetY();
                $pdf->SetFont('Helvetica', 'B', 9);
                $pdf->MultiCell($labelW, 5, report_pdf_str((string)$row[0]));
                $yAfterLabel = $pdf->GetY();
                $pdf->SetXY($marginX + $labelW, $y);
                $pdf->SetFont('Helvetica', '', 9);
                $pdf->MultiCell($valW, 5, report_pdf_str((string)$row[1]));
                $yAfterVal = $pdf->GetY();
                $pdf->SetY(max($yAfterLabel, $yAfterVal));
                $pdf->SetX($marginX);
            }
            $pdf->Ln(2);
        } elseif ($type === 'table') {
            $rows = (array)($b['rows'] ?? []);
            $headers = (array)($b['headers'] ?? []);
            if (!$rows) {
                $pdf->SetFont('Helvetica', '', 9);
                $pdf->MultiCell($contentW, 5, report_pdf_str((string)($b['empty'] ?? L('reports.no_entries'))));
                $pdf->Ln(1);
                continue;
            }
            $nCols = max(1, count($headers));
            $weights = isset($b['widths']) && count((array)$b['widths']) === $nCols
                ? array_map('floatval', (array)$b['widths'])
                : array_fill(0, $nCols, 1.0);
            $sum = array_sum($weights) ?: 1.0;
            $widths = [];
            foreach ($weights as $w) {
                $widths[] = max(6.0, $contentW * ($w / $sum));
            }
            $scale = $contentW / array_sum($widths);
            foreach ($widths as &$w) {
                $w *= $scale;
            }
            unset($w);
            if ($pdf->GetY() + 14 > $pageH - 15) {
                $pdf->AddPage();
            }
            $drawTableHeader($headers, $widths);
            foreach ($rows as $row) {
                if ($pdf->GetY() + 6.5 > $pageH - 15) {
                    $pdf->AddPage();
                    $drawTableHeader($headers, $widths);
                }
                foreach (array_values($row) as $i => $cell) {
                    $w = $widths[$i] ?? (end($widths));
                    $max = max(4, (int)floor(($w - 1.5) / 1.75));
                    $text = str_replace("\n", ' ', (string)$cell);
                    $pdf->Cell($w, 6, report_pdf_str(mb_strimwidth($text, 0, $max, '...')), 1, 0, 'L');
                }
                $pdf->Ln();
            }
            $pdf->Ln(1.5);
        } elseif ($type === 'cover') {
            if (empty($doc['no_header']) && $pdf->GetY() > 30) {
                $pdf->AddPage();
            }
            $pdf->SetY($pageH * 0.30);
            $pdf->SetFont('Helvetica', 'B', 28);
            $pdf->MultiCell($contentW, 13, report_pdf_str((string)$b['title']), 0, 'C');
            if (!empty($b['subtitle'])) {
                $pdf->Ln(2);
                $pdf->SetFont('Helvetica', '', 15);
                $pdf->SetTextColor(60, 72, 82);
                $pdf->MultiCell($contentW, 8, report_pdf_str((string)$b['subtitle']), 0, 'C');
                $pdf->SetTextColor(0, 0, 0);
            }
            $y = $pdf->GetY() + 5;
            $pdf->SetDrawColor(15, 118, 110);
            $pdf->SetLineWidth(0.6);
            $pdf->Line($pageW / 2 - 40, $y, $pageW / 2 + 40, $y);
            $pdf->SetLineWidth(0.2);
            if (!empty($b['author'])) {
                $pdf->SetY($y + 8);
                $pdf->SetFont('Helvetica', '', 12);
                $pdf->Cell(0, 7, report_pdf_str((string)$b['author']), 0, 1, 'C');
            }
            if (!empty($b['date'])) {
                $pdf->SetFont('Helvetica', '', 10);
                $pdf->SetTextColor(90, 100, 110);
                $pdf->Cell(0, 6, report_pdf_str((string)$b['date']), 0, 1, 'C');
                $pdf->SetTextColor(0, 0, 0);
            }
            if (!empty($b['note'])) {
                $pdf->Ln(10);
                $pdf->SetFont('Helvetica', '', 10);
                $pdf->SetX($marginX + $contentW * 0.15);
                $pdf->MultiCell($contentW * 0.7, 5.5, report_pdf_str((string)$b['note']), 0, 'C');
            }
        } elseif ($type === 'pagebreak') {
            $pdf->AddPage();
        }
    }
    return $pdf->Output('bericht-' . preg_replace('/[^a-z0-9_]/i', '', (string)($doc['file_key'] ?? 'bericht')) . '.pdf', 'S');
}

/** Eigenstaendige Druckseite fuer neue Berichte. */
function report_render_print_page(array $doc, string $backUrl, string $title): string
{
    $body = report_render_blocks_html($doc);
    $land = !empty($doc['landscape']);
    return '<!doctype html>
<html lang="' . e(current_lang()) . '">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>' . e($title) . '</title>
<link rel="stylesheet" href="assets/css/report-print.css">' . ($land ? '<link rel="stylesheet" href="assets/css/report-print-landscape.css">' : '') . '
</head>
<body data-auto-print="1">
' . $body . '
<div class="no-print">
    <button type="button" data-action="print">' . e(L('reports.print')) . '</button>
    <a href="' . e($backUrl) . '">&larr; ' . e(L('reports.back_to_report')) . '</a>
</div>
<script src="assets/js/site.js" defer></script>
</body>
</html>';
}

/** Optionsformular fuer neue Berichte. */
function report_render_options_form(PDO $pdo, string $report, array $q): string
{
    $html = '<form method="get" action="reports.php" class="report-options">';
    $html .= '<input type="hidden" name="report" value="' . e($report) . '">';
    $html .= '<label class="sr-only" for="report-options-main">' . e(L('reports.options')) . '</label>';
    if (in_array($report, ['ancestor', 'descendant', 'person'], true)) {
        $p = report_resolve_person($pdo, (string)($q['person'] ?? ''));
        $gid = $p ? (string)$p['gramps_id'] : (string)($q['person'] ?? '');
        $html .= '<div class="report-opt"><label for="report-options-main">' . e(L('reports.pick_person')) . '</label>'
               . '<input type="text" id="report-options-main" name="person" value="' . e($gid) . '" data-people-picker="1" autocomplete="off" placeholder="' . e(L('reports.pick_person_hint')) . '"></div>';
        if ($report === 'ancestor' || $report === 'descendant') {
            $defGen = $report === 'ancestor' ? 5 : 4;
            $gen = (int)($q['gen'] ?? $defGen);
            if ($report === 'ancestor') {
                $gen = max(1, min(8, $gen));
            } else {
                $gen = max(1, min(6, $gen));
            }
            $html .= '<div class="report-opt"><label for="report-options-gen">' . e(L('reports.generations')) . '</label><select id="report-options-gen" name="gen">';
            $max = $report === 'ancestor' ? 8 : 6;
            for ($i = 1; $i <= $max; $i++) {
                $html .= '<option value="' . $i . '"' . ($i === $gen ? ' selected' : '') . '>' . $i . '</option>';
            }
            $html .= '</select></div>';
        }
    } elseif ($report === 'family_group') {
        $base = report_resolve_person($pdo, '');
        $f = report_resolve_family($pdo, (string)($q['family'] ?? ''), $base ? (int)$base['id'] : 0);
        $gid = $f ? (string)$f['gramps_id'] : (string)($q['family'] ?? '');
        $html .= '<div class="report-opt"><label for="report-options-main">' . e(L('reports.pick_family')) . '</label>'
               . '<input type="text" id="report-options-main" name="family" value="' . e($gid) . '" placeholder="' . e(L('reports.pick_family_hint')) . '"></div>';
    } elseif ($report === 'place_index' || $report === 'source_index') {
        $html .= '<div class="report-opt"><label for="report-options-main">' . e(L('reports.filter_label')) . '</label>'
               . '<input type="text" id="report-options-main" name="q" value="' . e((string)($q['q'] ?? '')) . '" placeholder="' . e(L('reports.filter_placeholder')) . '"></div>';
    } elseif ($report === 'cover') {
        $cTitle = (string)($q['cover_title'] ?? '');
        $cSub = (string)($q['cover_subtitle'] ?? '');
        $cAuthor = (string)($q['cover_author'] ?? '');
        $cNote = (string)($q['cover_note'] ?? '');
        $html .= '<div class="report-opt"><label for="report-cover-title">' . e(L('reports.cover_title')) . '</label>'
               . '<input type="text" id="report-cover-title" name="cover_title" value="' . e($cTitle) . '" placeholder="' . e(L('reports.cover_default_title')) . '"></div>'
               . '<div class="report-opt"><label for="report-cover-subtitle">' . e(L('reports.cover_subtitle')) . '</label>'
               . '<input type="text" id="report-cover-subtitle" name="cover_subtitle" value="' . e($cSub) . '"></div>'
               . '<div class="report-opt"><label for="report-cover-author">' . e(L('reports.cover_author')) . '</label>'
               . '<input type="text" id="report-cover-author" name="cover_author" value="' . e($cAuthor) . '"></div>'
               . '<div class="report-opt report-opt-wide"><label for="report-cover-note">' . e(L('reports.cover_note')) . '</label>'
               . '<textarea id="report-cover-note" name="cover_note" rows="2">' . e($cNote) . '</textarea></div>';
    }
    $html .= '<div class="report-opt report-opt-btn"><button type="submit" class="btn btn-sm">' . e(L('reports.show')) . '</button></div>';
    $html .= '</form>';
    return $html;
}
