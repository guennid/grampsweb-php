<?php
/**
 * Generische Listenseite fuer alle Objekttypen.
 * Aufgerufen z. B. als list.php?type=people
 * Unterstuetzt Suche (?q=...) und Blättern (?page=n).
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/detail_helpers.php';
require_once __DIR__ . '/includes/crud_config.php';
require_once __DIR__ . '/includes/trash_lib.php';
require_login();

$types = list_types();
$type  = (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST')
    ? (string)($_POST['type'] ?? 'people')
    : (string)($_GET['type'] ?? 'people');
if (!isset($types[$type])) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $type = 'people';
    } else {
        http_response_code(404);
        $type = 'people';
    }
}
$cfg      = $types[$type];
$canEdit  = is_editor();
// Personen werden nicht mehr in der Liste editiert/geloescht:
// Editieren und Loeschen laufen direkt ueber die Personenseite.
$showActions = $canEdit && $type !== 'people';
$crudPage = crud_types()[$type]['detail'] ?? 'edit.php';
$singleTypeKey = [
    'people'       => 'type.person',
    'families'     => 'type.family',
    'events'       => 'type.event',
    'places'       => 'type.place',
    'sources'      => 'type.source',
    'citations'    => 'type.citation',
    'repositories' => 'type.repository',
    'notes'        => 'type.note',
    'media'        => 'type.media',
][$type] ?? 'type.person';
$q     = trim($_GET['q'] ?? '');
$page  = max(1, (int)($_GET['page'] ?? 1));
$per   = PER_PAGE;
$offset = ($page - 1) * $per;
// tabs=0: eigene Personen-Ansicht ohne Reiter-Leiste der anderen Listentypen
$showTabs = (($_GET['tabs'] ?? '1') !== '0');
$tabsFlag = $showTabs ? '' : '&tabs=0';

// ---------- Massenbearbeitung (POST) ----------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'bulk') {
    require_editor();
    csrf_check();
    $redirect = 'list.php?type=' . urlencode($type);
    $ids = [];
    foreach ((array)($_POST['ids'] ?? []) as $rawId) {
        $vid = (int)$rawId;
        if ($vid > 0) {
            $ids[$vid] = true;
        }
    }
    $ids = array_keys($ids);
    $bulkAction = (string)($_POST['bulk_action'] ?? '');
    if (!$ids) {
        header('Location: ' . $redirect . '&bulk_err=none');
        exit;
    }
    $ctrl = crud_types()[$type] ?? null;
    if (!$ctrl) {
        header('Location: ' . $redirect . '&bulk_err=invalid');
        exit;
    }
    $table = $ctrl['table'];
    $mergeable = in_array($type, ['people', 'families', 'places'], true);
    $privTypes = ['families', 'events', 'citations'];

    if ($bulkAction === 'bulk_merge') {
        if ($mergeable && count($ids) === 2) {
            header('Location: merge.php?type=' . urlencode($type)
                . '&target=' . (int)$ids[0] . '&source=' . (int)$ids[1]);
            exit;
        }
        header('Location: ' . $redirect . '&bulk_err=merge_two');
        exit;
    }

    $done = 0;
    try {
        if ($bulkAction === 'bulk_delete') {
            foreach ($ids as $id) {
                if (trash_delete_object(db(), $type, $id, current_user()) > 0) {
                    $done++;
                }
            }
        } elseif ($bulkAction === 'bulk_tag_add' || $bulkAction === 'bulk_tag_remove') {
            $tagId = (int)($_POST['tag_id'] ?? 0);
            $st = db()->prepare('SELECT id FROM tags WHERE id = ?');
            $st->execute([$tagId]);
            if ($st->fetchColumn() === false) {
                header('Location: ' . $redirect . '&bulk_err=tag');
                exit;
            }
            $refType = trash_singular_type($type);
            foreach ($ids as $id) {
                $st = db()->prepare('SELECT * FROM `' . $table . '` WHERE id = ?');
                $st->execute([$id]);
                $row = $st->fetch();
                if (!$row) {
                    continue;
                }
                if ($bulkAction === 'bulk_tag_add') {
                    $st = db()->prepare('INSERT IGNORE INTO tag_links (tag_id, ref_type, ref_id, ord) VALUES (?, ?, ?, NULL)');
                } else {
                    $st = db()->prepare('DELETE FROM tag_links WHERE tag_id = ? AND ref_type = ? AND ref_id = ?');
                }
                $st->execute([$tagId, $refType, $id]);
                if ($st->rowCount() > 0) {
                    crud_log_change($type, $id, crud_label($type, $row), 'Geändert');
                    $done++;
                }
            }
        } elseif ($bulkAction === 'bulk_priv_on' || $bulkAction === 'bulk_priv_off') {
            if (!in_array($type, $privTypes, true)) {
                header('Location: ' . $redirect . '&bulk_err=invalid');
                exit;
            }
            $newPriv = $bulkAction === 'bulk_priv_on' ? 1 : 0;
            foreach ($ids as $id) {
                $st = db()->prepare('SELECT * FROM `' . $table . '` WHERE id = ?');
                $st->execute([$id]);
                $row = $st->fetch();
                if (!$row) {
                    continue;
                }
                $st = db()->prepare('UPDATE `' . $table . '` SET `priv` = ? WHERE id = ?');
                $st->execute([$newPriv, $id]);
                if ($st->rowCount() > 0) {
                    crud_log_change($type, $id, crud_label($type, $row), 'Geändert');
                    $done++;
                }
            }
        } else {
            header('Location: ' . $redirect . '&bulk_err=invalid');
            exit;
        }
    } catch (Throwable $ex) {
        $_SESSION['bulk_flash'] = ['type' => 'error', 'text' => L('bulk.err_generic', $ex->getMessage())];
        header('Location: ' . $redirect . '&bulk_err=generic');
        exit;
    }
    header('Location: ' . $redirect . '&bulk_done=' . $done);
    exit;
}

$showBulk  = $canEdit;
$canMerge  = $canEdit && in_array($type, ['people', 'families', 'places'], true);
$hasPriv   = in_array($type, ['families', 'events', 'citations'], true);
$allTags   = [];
try {
    $allTags = db()->query('SELECT id, name FROM tags ORDER BY name, id')->fetchAll();
} catch (Throwable $ex) {
    $allTags = [];
}
$bulkFlash = null;
if (!empty($_SESSION['bulk_flash']) && is_array($_SESSION['bulk_flash'])) {
    $bulkFlash = $_SESSION['bulk_flash'];
    unset($_SESSION['bulk_flash']);
}

/** Spaltenwerte je Typ bauen */
function row_cells(string $type, array $r): array
{
    switch ($type) {
        case 'people':
            $rel = $GLOBALS['person_relations'][(int)$r['id']] ?? [];
            $pl  = [];
            foreach ($rel['parents'] ?? [] as $pa) {
                $pl[] = dt_person_link($pa[0], $pa[1]);
            }
            $kl  = [];
            foreach ($rel['children'] ?? [] as $ki) {
                $kl[] = dt_person_link($ki[0], $ki[1]);
            }
            // Initialen fuer den Avatar-Chip in der Namensspalte
            $ini = mb_strtoupper(mb_substr(trim((string)$r['given_name']), 0, 1))
                 . mb_strtoupper(mb_substr(trim((string)$r['surname']), 0, 1));
            if ($ini === '') {
                $ini = '?';
            }
            return [
                'gramps_id' => $r['gramps_id'],
                'name'      => '<span class="avatar-chip">' . e($ini) . '</span>'
                               . '<a class="row-name" href="person.php?id=' . (int)$r['id'] . '">'
                               . e(trim($r['prefix'] . ' ' . $r['given_name'] . ' ' . $r['surname'])) . '</a>',
                'sex'       => e(['M' => L('common.male'), 'F' => L('common.female'), 'U' => L('common.unknown')][$r['sex']] ?? L('common.unknown')),
                'birth'     => fmt_date($r['birth_date']) . ($r['birth_place'] ? '<br><small>' . e($r['birth_place']) . '</small>' : ''),
                'death'     => fmt_date($r['death_date']) . ($r['death_place'] ? '<br><small>' . e($r['death_place']) . '</small>' : ''),
                'parents'   => $pl ? implode(', ', $pl) : '<span class="u-color-text-dim">–</span>',
                'children'  => $kl ? implode(', ', $kl) : '<span class="u-color-text-dim">–</span>',
            ];
        case 'families':
            return [
                'gramps_id' => '<a href="family.php?id=' . (int)$r['id'] . '">' . e($r['gramps_id']) . '</a>',
                'husband'   => isset($r['husband_pk'])
                    ? dt_person_link((int)$r['husband_pk'], $r['husband_name'] ?? '–')
                    : e($r['husband_name'] ?? '–'),
                'wife'      => isset($r['wife_pk'])
                    ? dt_person_link((int)$r['wife_pk'], $r['wife_name'] ?? '–')
                    : e($r['wife_name'] ?? '–'),
                'children'  => (int)($r['child_count'] ?? 0),
                'marriage'  => ($r['marriage_date'] ? fmt_date($r['marriage_date']) : '–')
                               . ($r['marriage_place'] ? '<br><small>' . e($r['marriage_place']) . '</small>' : ''),
            ];
        case 'events':
            $pl = [];
            foreach ($GLOBALS['event_participants'][(int)$r['id']] ?? [] as $pp) {
                $pl[] = dt_person_link($pp[0], $pp[1]);
            }
            return [
                'gramps_id'   => $r['gramps_id'],
                'event_type'  => '<a href="event.php?id=' . (int)$r['id'] . '">' . e($r['event_type']) . '</a>',
                'description' => e($r['description']),
                'date'        => fmt_date($r['date_val']),
                'place'       => e($r['place_name'] ?? '–'),
                'persons'     => $pl ? implode(', ', $pl) : '–',
            ];
        case 'places':
            return [
                'gramps_id'  => $r['gramps_id'],
                'name'       => '<a href="place.php?id=' . (int)$r['id'] . '">' . e($r['name']) . '</a>',
                'place_type' => e($r['place_type']),
                'coords'     => $r['latitude'] !== null
                    ? e(number_format((float)$r['latitude'], 4) . ', ' . number_format((float)$r['longitude'], 4))
                    : '–',
            ];
        case 'sources':
            return [
                'gramps_id'   => $r['gramps_id'],
                'title'       => '<a href="source.php?id=' . (int)$r['id'] . '">' . e($r['title']) . '</a>',
                'author'      => e($r['author']),
                'publication' => e($r['publication']),
            ];
        case 'citations':
            return [
                'gramps_id' => '<a href="citation.php?id=' . (int)$r['id'] . '">' . e($r['gramps_id']) . '</a>',
                'source'    => e($r['source_title'] ?? '–'),
                'page'      => e($r['page']),
                'text'      => e(mb_strimwidth((string)$r['text'], 0, 80, '…')),
            ];
        case 'repositories':
            return [
                'gramps_id' => $r['gramps_id'],
                'name'      => '<a href="repository.php?id=' . (int)$r['id'] . '">' . e($r['name']) . '</a>',
                'repo_type' => e($r['repo_type']),
            ];
        case 'notes':
            return [
                'gramps_id' => '<a href="note.php?id=' . (int)$r['id'] . '">' . e($r['gramps_id']) . '</a>',
                'text'      => e(mb_strimwidth((string)$r['text'], 0, 100, '…')),
                'person'    => e($r['person_name'] ?? '–'),
            ];
        case 'media':
            $hasFile = $r['file_name'] ? media_file_exists($r) : false;
            $thumb = '';
            if (media_is_image($r['mime_type'] ?? null, $r['file_name'] ?? '')
                && $hasFile) {
                $thumb = '<img class="media-thumb u-width-32px u-height-32px" src="' . e(media_url($r['file_name'], true))
                       . '" alt="" loading="lazy" decoding="async" width="32" height="32">';
            }
            return [
                'gramps_id' => $r['gramps_id'],
                'title'     => '<a href="media.php?id=' . (int)$r['id'] . '">' . e($r['title']) . '</a>',
                'desc'      => e(mb_strimwidth((string)$r['description'], 0, 80, '…')),
                'file'      => empty($r['file_name'])
                    ? '<span class="u-color-c62828">' . e(L('list.no_file')) . '</span>'
                    : ($thumb . e($r['file_name'])
                        . ($hasFile ? '' : '<br><small class="u-color-c62828">' . e(L('list.file_missing')) . '</small>')),
                'person'    => !empty($r['person_pk'])
                    ? '<a href="person.php?id=' . (int)$r['person_pk'] . '">' . e(trim((string)$r['person_name'])) . '</a>'
                    : '<span class="u-color-text-dim">–</span>',
            ];
    }
    return [];
}

/** SQL-Bauplaeene: SELECT ... FROM ... mit optionalem JOIN */
$queries = [
    // 'exprs': SQL-Ausdruecke, in denen jedes Suchwort (inkl. Umlaut-Varianten)
    // vorkommen muss - siehe search_like_cond() in functions.php
    'people' => [
        'sql'    => 'SELECT * FROM people',
        'count'  => 'SELECT COUNT(*) FROM people',
        'exprs'  => ['given_name', 'surname', 'gramps_id'],
        'order'  => 'surname, given_name',
    ],
    'families' => [
        'sql'    => 'SELECT f.*,
                        CONCAT(h.prefix," ",h.given_name," ",h.surname) AS husband_name,
                        h.id AS husband_pk,
                        CONCAT(w.prefix," ",w.given_name," ",w.surname) AS wife_name,
                        w.id AS wife_pk,
                        (SELECT COUNT(*) FROM family_children fc WHERE fc.family_id = f.id) AS child_count
                     FROM families f
                     LEFT JOIN people h ON h.id = f.husband_id
                     LEFT JOIN people w ON w.id = f.wife_id',
        'count'  => 'SELECT COUNT(*) FROM families f
                     LEFT JOIN people h ON h.id = f.husband_id
                     LEFT JOIN people w ON w.id = f.wife_id',
        'exprs'  => ['h.given_name', 'h.surname', 'w.given_name', 'w.surname', 'f.gramps_id'],
        'order'  => 'f.gramps_id',
    ],
    'events' => [
        'sql'    => 'SELECT ev.*, p.name AS place_name
                     FROM events ev
                     LEFT JOIN places p ON p.id = ev.place_id',
        'count'  => 'SELECT COUNT(*) FROM events ev',
        'exprs'  => ['ev.description', 'ev.event_type', 'ev.gramps_id'],
        'order'  => 'ev.date_val',
    ],
    'places' => [
        'sql'    => 'SELECT * FROM places',
        'count'  => 'SELECT COUNT(*) FROM places',
        'exprs'  => ['name', 'gramps_id'],
        'order'  => 'name',
    ],
    'sources' => [
        'sql'    => 'SELECT * FROM sources',
        'count'  => 'SELECT COUNT(*) FROM sources',
        'exprs'  => ['title', 'author', 'gramps_id'],
        'order'  => 'gramps_id',
    ],
    'citations' => [
        'sql'    => 'SELECT c.*, s.title AS source_title
                     FROM citations c
                     LEFT JOIN sources s ON s.id = c.source_id',
        'count'  => 'SELECT COUNT(*) FROM citations c',
        'exprs'  => ['c.text', 'c.page', 'c.gramps_id'],
        'order'  => 'c.gramps_id',
    ],
    'repositories' => [
        'sql'    => 'SELECT * FROM repositories',
        'count'  => 'SELECT COUNT(*) FROM repositories',
        'exprs'  => ['name', 'gramps_id'],
        'order'  => 'name',
    ],
    'notes' => [
        'sql'    => 'SELECT n.*, CONCAT(p.given_name," ",p.surname) AS person_name
                     FROM notes n
                     LEFT JOIN people p ON p.id = n.person_id',
        'count'  => 'SELECT COUNT(*) FROM notes n',
        'exprs'  => ['n.text', 'n.gramps_id'],
        'order'  => 'n.gramps_id',
    ],
    'media' => [
        'sql'    => 'SELECT m.*,
                        CONCAT(p.prefix," ",p.given_name," ",p.surname) AS person_name,
                        p.id AS person_pk
                     FROM media m
                     LEFT JOIN people p ON p.id = m.person_id',
        'count'  => 'SELECT COUNT(*) FROM media m',
        'exprs'  => ['m.title', 'm.description', 'm.gramps_id'],
        'order'  => 'm.gramps_id',
    ],
];

/** Sortier-Ausdruecke je Typ: Spaltenschluessel => ORDER BY Ausdruck */
$sortMaps = [
    'people' => [
        'gramps_id' => 'gramps_id',
        'name'      => 'surname, given_name',
        'sex'       => 'sex',
        'birth'     => 'birth_date',
        'death'     => 'death_date',
        // Sortier-Werte werden als LEFT-JOIN-Aggregat berechnet (siehe unten)
        'parents'   => 'sort_parents',
        'children'  => 'sort_children',
    ],
    'families' => [
        'gramps_id' => 'f.gramps_id',
        'husband'   => 'husband_name',
        'wife'      => 'wife_name',
        'children'  => 'child_count',
        'marriage'  => 'f.marriage_date',
    ],
    'events' => [
        'gramps_id'   => 'ev.gramps_id',
        'event_type'  => 'ev.event_type',
        'description' => 'ev.description',
        'date'        => 'ev.date_val',
        'place'       => 'place_name',
        'persons'     => 'person_count',
    ],
    'places' => [
        'gramps_id'  => 'gramps_id',
        'name'       => 'name',
        'place_type' => 'place_type',
        'coords'     => 'latitude',
    ],
    'sources' => [
        'gramps_id'   => 'gramps_id',
        'title'       => 'title',
        'author'      => 'author',
        'publication' => 'publication',
    ],
    'citations' => [
        'gramps_id' => 'c.gramps_id',
        'source'    => 'source_title',
        'page'      => 'c.page',
        'text'      => 'c.text',
    ],
    'repositories' => [
        'gramps_id' => 'gramps_id',
        'name'      => 'name',
        'repo_type' => 'repo_type',
    ],
    'notes' => [
        'gramps_id' => 'n.gramps_id',
        'text'      => 'n.text',
        'person'    => 'person_name',
    ],
    'media' => [
        'gramps_id' => 'm.gramps_id',
        'title'     => 'm.title',
        'desc'      => 'm.description',
        'file'      => 'm.file_name',
        'person'    => 'person_name',
    ],
];

$plan     = $queries[$type];
$sortMap  = $sortMaps[$type] ?? [];
$sort     = (string)($_GET['sort'] ?? '');
$dir      = (($_GET['dir'] ?? '') === 'desc') ? 'desc' : 'asc';
if ($sort !== '' && !isset($sortMap[$sort])) {
    $sort = '';
}

// Sortierung nach aggregierten Werten (Kinderzahl je Person/Familie,
// Teilnehmerzahl je Ereignis): aggregierte Tabelle einmal joinen und die
// Seite in zwei Schritten holen (erst IDs sortieren, dann Zeilen per PK),
// statt korrelierter Subqueries oder einer Sortierung aller Vollzeilen.
if ($type === 'families' && $sort === 'children') {
    $plan['sql'] = 'SELECT f.*,
                        CONCAT(h.prefix," ",h.given_name," ",h.surname) AS husband_name,
                        h.id AS husband_pk,
                        CONCAT(w.prefix," ",w.given_name," ",w.surname) AS wife_name,
                        w.id AS wife_pk,
                        COALESCE(fc.cnt, 0) AS child_count
                     FROM families f
                     LEFT JOIN people h ON h.id = f.husband_id
                     LEFT JOIN people w ON w.id = f.wife_id
                     LEFT JOIN (
                         SELECT family_id, COUNT(*) AS cnt
                           FROM family_children
                          GROUP BY family_id
                     ) fc ON fc.family_id = f.id';
}

$where    = '';
$params   = [];
if ($q !== '') {
    if ($type === 'people') {
        // Personenliste durchsucht zusaetzlich alle alternativen Namen
        // (person_names), damit z.B. auch "Guenter Michael Denz" findet,
        // wer im Datenbestand als "Guent(er) …" bzw. "Guenter …" gespeichert ist.
        // Bei reinen Namen (>= 4 Zeichen) nutzt die Suche den FULLTEXT-Index.
        $ft = search_fulltext_query($q);
        if ($ft !== null) {
            $where  = ' WHERE (MATCH(prefix, given_name, surname) AGAINST (? IN BOOLEAN MODE)'
                    . ' OR id IN (SELECT pn.person_id FROM person_names pn'
                    . ' WHERE MATCH(pn.prefix, pn.given_names, pn.surname) AGAINST (? IN BOOLEAN MODE)))';
            $params = [$ft, $ft];
        } else {
            [$c1, $p1] = search_like_cond($plan['exprs'], $q);
            [$c2, $p2] = search_like_cond(['pn.prefix', 'pn.given_names', 'pn.surname'], $q);
            $where  = ' WHERE ' . $c1 . ' OR id IN (SELECT person_id FROM person_names pn WHERE ' . $c2 . ')';
            $params = array_merge($p1, $p2);
        }
    } else {
        [$c1, $params] = search_like_cond($plan['exprs'], $q);
        $where    = ' WHERE ' . $c1;
    }
}

// DSGVO: Gäste und öffentliche Lese-Links sehen keine lebenden Personen
// und keine Objekte, die mit ihnen verknuepft sind.
if (is_privacy_restricted()) {
    $privCond = '';
    if ($type === 'people') {
        $privCond = 'NOT ' . privacy_living_sql('');
    } elseif ($type === 'families') {
        $privCond = privacy_partner_condition_sql('f.husband_id', 'f.wife_id');
    } elseif ($type === 'events') {
        $privCond = privacy_event_condition_sql('ev.id');
    } elseif ($type === 'citations') {
        $privCond = privacy_citation_condition_sql('c.person_id', 'c.event_id');
    } elseif ($type === 'notes') {
        $privCond = privacy_note_condition_sql('n.id', 'n.person_id');
    } elseif ($type === 'media') {
        $privCond = privacy_media_condition_sql('m.id', 'm.person_id');
    }
    if ($privCond !== '') {
        $where .= ($where === '' ? ' WHERE ' : ' AND ') . $privCond;
    }
}

// Sortierung aus der URL (nur erlaubte Spalten, Richtung nur asc/desc)
$d = $dir === 'desc' ? 'DESC' : 'ASC';
if ($sort !== '' && isset($sortMap[$sort])) {
    $orderBy = implode(', ', array_map(
        static fn(string $p): string => trim($p) . ' ' . $d,
        explode(',', $sortMap[$sort])
    ));
    // Bei Personen mit Sortierung nach Anzahl Kindern/Eltern zusaetzlich
    // stabil nach Name/ID sortieren (sonst ist die Reihenfolge bei
    // Gleichstand zwischen den Seiten nicht deterministisch).
    if ($type === 'people' && ($sort === 'children' || $sort === 'parents')) {
        $orderBy .= ', p.surname ' . $d . ', p.given_name ' . $d . ', p.id ' . $d;
    }
} else {
    $sort    = '';
    $orderBy = $plan['order'];
}

// Gesamtzahl fuer Pagination (ohne SELECT-Ausdruecke/JOINs, die nur der
// Darstellung dienen; vermeidet insbesondere das Aggregieren aller Zeilen)
if ($type === 'families' && $q === '') {
    $countSql = 'SELECT COUNT(*) FROM families f';
} else {
    $countSql = (string)($plan['count'] ?? ('SELECT COUNT(*) FROM (' . $plan['sql'] . ') x'));
}
$countStmt = db()->prepare($countSql . $where);
$countStmt->execute($params);
$total     = (int) $countStmt->fetchColumn();
$pageCount = max(1, (int)ceil($total / $per));
$page      = min($page, $pageCount);
$offset    = ($page - 1) * $per;

// Daten + Seite abwaehlen (Platzhalter werden gebunden, LIMIT mit Integer)
$aggregateSort = in_array($sort, ['children', 'parents', 'persons'], true)
    && (($type === 'people' && in_array($sort, ['children', 'parents'], true))
        || ($type === 'events' && $sort === 'persons'));
if ($aggregateSort) {
    if ($type === 'people' && $sort === 'children') {
        $idFrom = 'FROM people p
                   LEFT JOIN (
                       SELECT pid, SUM(cnt) AS cnt FROM (
                           SELECT f.husband_id AS pid, COUNT(*) AS cnt
                             FROM families f
                             JOIN family_children fc ON fc.family_id = f.id
                            WHERE f.husband_id IS NOT NULL
                            GROUP BY f.husband_id
                           UNION ALL
                           SELECT f.wife_id AS pid, COUNT(*) AS cnt
                             FROM families f
                             JOIN family_children fc ON fc.family_id = f.id
                            WHERE f.wife_id IS NOT NULL
                              AND (f.husband_id IS NULL OR f.husband_id <> f.wife_id)
                            GROUP BY f.wife_id
                       ) u GROUP BY pid
                   ) cc ON cc.pid = p.id';
        $aggExpr = 'COALESCE(cc.cnt, 0)';
        $idOrder = $aggExpr . ' ' . $d . ', p.surname ' . $d . ', p.given_name ' . $d . ', p.id ' . $d;
    } elseif ($type === 'people') {
        $idFrom = 'FROM people p
                   LEFT JOIN (
                       SELECT child_id AS pid, COUNT(*) AS cnt
                         FROM family_children
                        GROUP BY child_id
                   ) pc ON pc.pid = p.id';
        $aggExpr = 'COALESCE(pc.cnt, 0)';
        $idOrder = $aggExpr . ' ' . $d . ', p.surname ' . $d . ', p.given_name ' . $d . ', p.id ' . $d;
    } else {
        $idFrom = 'FROM events ev
                   LEFT JOIN (
                       SELECT event_id, COUNT(*) AS cnt
                         FROM event_participants
                        GROUP BY event_id
                   ) epc ON epc.event_id = ev.id';
        $aggExpr = 'COALESCE(epc.cnt, 0)';
        $idOrder = $aggExpr . ' ' . $d . ', ev.id ' . $d;
    }
    $idStmt = db()->prepare(
        ($type === 'events' ? 'SELECT ev.id ' : 'SELECT p.id ')
        . $idFrom . $where . ' ORDER BY ' . $idOrder
        . ' LIMIT ' . $per . ' OFFSET ' . (int)$offset
    );
    $idStmt->execute($params);
    $pageIds = array_map('intval', $idStmt->fetchAll(PDO::FETCH_COLUMN));
    $rows = [];
    if ($pageIds) {
        $in = implode(',', array_fill(0, count($pageIds), '?'));
        if ($type === 'events') {
            $st = db()->prepare(
                'SELECT ev.*, p.name AS place_name
                   FROM events ev
                   LEFT JOIN places p ON p.id = ev.place_id
                  WHERE ev.id IN (' . $in . ')'
            );
        } else {
            $st = db()->prepare('SELECT * FROM people WHERE id IN (' . $in . ')');
        }
        $st->execute($pageIds);
        $byId = [];
        foreach ($st->fetchAll() as $row) {
            $byId[(int)$row['id']] = $row;
        }
        foreach ($pageIds as $pid) {
            if (isset($byId[$pid])) {
                $rows[] = $byId[$pid];
            }
        }
    }
} else {
    $sql  = $plan['sql'] . $where . ' ORDER BY ' . $orderBy . ' LIMIT ' . $per . ' OFFSET ' . (int)$offset;
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
}

// Ereignisse: beteiligte Personen (event_participants) fuer die Liste nachladen
$GLOBALS['event_participants'] = [];
if ($type === 'events' && $rows) {
    $evIds = array_column($rows, 'id');
    $in    = implode(',', array_fill(0, count($evIds), '?'));
    $pStmt = db()->prepare(
        'SELECT ep.event_id, ep.person_id,
                TRIM(CONCAT_WS(" ", per.given_name, per.surname)) AS pname
         FROM event_participants ep
         JOIN people per ON per.id = ep.person_id
         WHERE ep.event_id IN (' . $in . ')
         ' . (is_privacy_restricted() ? ' AND NOT ' . privacy_living_sql('per') : '') . '
         ORDER BY ep.event_id, ep.person_id'
    );
    $pStmt->execute($evIds);
    foreach ($pStmt->fetchAll() as $p) {
        $GLOBALS['event_participants'][(int)$p['event_id']][] = [(int)$p['person_id'], $p['pname']];
    }
}

// Personen: Eltern (als Kind in einer Familie) und Kinder (als Ehepartner) nachladen
$GLOBALS['person_relations'] = [];
if ($type === 'people' && $rows) {
    $pIds = array_column($rows, 'id');
    $in   = implode(',', array_fill(0, count($pIds), '?'));

    // Eltern: Familien, in denen die Person als Kind steht
    $st = db()->prepare(
        'SELECT fc.child_id,
                fh.id AS pf_id, TRIM(CONCAT_WS(" ", fh.prefix, fh.given_name, fh.surname)) AS pf_name,
                fw.id AS pm_id, TRIM(CONCAT_WS(" ", fw.prefix, fw.given_name, fw.surname)) AS pm_name
         FROM family_children fc
         JOIN families f ON f.id = fc.family_id
         LEFT JOIN people fh ON fh.id = f.husband_id
         LEFT JOIN people fw ON fw.id = f.wife_id
         WHERE fc.child_id IN (' . $in . ')
         ' . (is_privacy_restricted()
              ? ' AND (fh.id IS NULL OR NOT ' . privacy_living_sql('fh') . ')'
              . ' AND (fw.id IS NULL OR NOT ' . privacy_living_sql('fw') . ')' : '') . '
         ORDER BY fc.child_id, f.id'
    );
    $st->execute($pIds);
    foreach ($st->fetchAll() as $row) {
        $cid = (int)$row['child_id'];
        foreach ([[$row['pf_id'], $row['pf_name']], [$row['pm_id'], $row['pm_name']]] as $pa) {
            if ($pa[0] !== null && $pa[0] !== '' && $pa[1] !== '') {
                $GLOBALS['person_relations'][$cid]['parents'][] = [(int)$pa[0], $pa[1]];
            }
        }
    }

    // Kinder: Familien, in denen die Person Ehepartner ist
    $st = db()->prepare(
        'SELECT f.husband_id, f.wife_id,
                fc.child_id, TRIM(CONCAT_WS(" ", c.prefix, c.given_name, c.surname)) AS child_name
         FROM families f
         JOIN family_children fc ON fc.family_id = f.id
         JOIN people c ON c.id = fc.child_id
         WHERE (f.husband_id IN (' . $in . ') OR f.wife_id IN (' . $in . '))
         ' . (is_privacy_restricted() ? ' AND NOT ' . privacy_living_sql('c') : '') . '
         ORDER BY f.id, fc.child_id'
    );
    $st->execute(array_merge($pIds, $pIds));
    foreach ($st->fetchAll() as $row) {
        foreach ([$row['husband_id'], $row['wife_id']] as $pid) {
            if ($pid !== null && $pid !== '') {
                $GLOBALS['person_relations'][(int)$pid]['children'][] = [(int)$row['child_id'], $row['child_name']];
            }
        }
    }
}

$page_title = $cfg['title'];
$active     = $type;
include __DIR__ . '/includes/header.php';
?>

<?php if ($showTabs): ?>
<div class="card u-margin-bottom-16px">
    <div class="gw-tabs">
        <?php foreach ($types as $t => $tc): ?>
            <a class="gw-tab<?= $t === $type ? ' active' : '' ?>"
               href="list.php?type=<?= e($t) ?>"><?= e($tc['title']) ?></a>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<form class="u-display-flex u-gap-8px u-align-items-center u-margin-0-0-14px u-max-width-460px" method="get" action="list.php">
    <input type="hidden" name="type" value="<?= e($type) ?>">
    <?php if (!$showTabs): ?>
        <input type="hidden" name="tabs" value="0">
    <?php endif; ?>
    <input class="u-flex-1 u-padding-9px-12px u-border-1px-solid-border u-border-radius-4px u-font-size-14px" type="text" name="q" value="<?= e($q) ?>" placeholder="<?= e(L('common.search')) ?>"
          >
    <button type="submit" class="btn"><?= e(L('common.search')) ?></button>
</form>

<p class="u-color-text-dim u-margin-top-0">
    <?php if ($q !== ''): ?>
        <?= e(Lp('list.count_for', (int)$total, number_format($total, 0, ',', '.'), $q)) ?>
    <?php else: ?>
        <?= e(Lp('list.count', (int)$total, number_format($total, 0, ',', '.'))) ?>
    <?php endif; ?>
</p>

<div class="page-actions">
    <?php if ($canEdit): ?>
        <a class="btn" href="edit.php?type=<?= e($type) ?>">&#65291; <?= e(L('list.new')) ?></a>
    <?php endif; ?>
    <?php if (!empty($_GET['saved'])): ?>
        <span class="u-color-primary u-font-size-14px">&#10003; <?= e(L('list.saved')) ?></span>
    <?php endif; ?>
    <?php if (!empty($_GET['deleted'])): ?>
        <span class="u-color-c62828 u-font-size-14px">&#10003; <?= e(L('list.deleted')) ?></span>
    <?php endif; ?>
</div>

<?php if (!empty($_GET['bulk_done'])): ?>
    <div class="success-box u-margin-bottom-12px">
        <?= e(L('bulk.done', number_format((int)$_GET['bulk_done'], 0, ',', '.'))) ?>
    </div>
<?php endif; ?>
<?php if (!empty($_GET['bulk_err'])): ?>
    <?php
    $bulkErrKey = [
        'none'      => 'bulk.err_none',
        'merge_two' => 'bulk.err_merge_two',
        'tag'       => 'bulk.err_tag',
        'invalid'   => 'bulk.err_invalid',
        'generic'   => 'bulk.err_generic',
    ][(string)$_GET['bulk_err']] ?? 'bulk.err_invalid';
    ?>
    <div class="error-box u-margin-bottom-12px">
        <?= e($bulkErrKey === 'bulk.err_generic' && $bulkFlash ? $bulkFlash['text'] : L($bulkErrKey)) ?>
    </div>
<?php elseif ($bulkFlash && $bulkFlash['type'] === 'error'): ?>
    <div class="error-box u-margin-bottom-12px"><?= e((string)$bulkFlash['text']) ?></div>
<?php endif; ?>

<?php if ($showBulk): ?>
<form class="u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-center u-margin-0-0-14px" method="post" action="list.php" id="bulk-form"
      data-confirm="<?= e(L('bulk.confirm')) ?>">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="type" value="<?= e($type) ?>">
    <input type="hidden" name="action" value="bulk">
    <label class="u-font-size-13px u-color-text-dim u-display-inline-flex u-align-items-center u-gap-6px">
        <input type="checkbox" id="bulk-all"> <?= e(L('bulk.select_all')) ?>
    </label>
    <select class="u-padding-7px-9px u-border-1px-solid-border u-border-radius-8px u-background-fff u-font-inherit u-font-size-13px" name="bulk_action" id="bulk-action">
        <option value="bulk_delete"><?= e(L('bulk.action_delete')) ?></option>
        <?php if ($allTags): ?>
            <option value="bulk_tag_add"><?= e(L('bulk.action_tag_add')) ?></option>
            <option value="bulk_tag_remove"><?= e(L('bulk.action_tag_remove')) ?></option>
        <?php endif; ?>
        <?php if ($hasPriv): ?>
            <option value="bulk_priv_on"><?= e(L('bulk.action_priv_on')) ?></option>
            <option value="bulk_priv_off"><?= e(L('bulk.action_priv_off')) ?></option>
        <?php endif; ?>
        <?php if ($canMerge): ?>
            <option value="bulk_merge"><?= e(L('bulk.action_merge')) ?></option>
        <?php endif; ?>
    </select>
    <?php if ($allTags): ?>
        <select class="u-padding-7px-9px u-border-1px-solid-border u-border-radius-8px u-background-fff u-font-inherit u-font-size-13px" name="tag_id" id="bulk-tag">
            <?php foreach ($allTags as $tg): ?>
                <option value="<?= (int)$tg['id'] ?>"><?= e((string)$tg['name']) ?></option>
            <?php endforeach; ?>
        </select>
    <?php endif; ?>
    <button type="submit" class="btn btn-sm"><?= e(L('bulk.apply')) ?></button>
</form><?php endif; ?>

<div class="table-wrap">
<table class="data">
    <thead>
        <tr>
            <?php if ($showBulk): ?><th class="u-width-32px"><?= e(L('bulk.col_select')) ?></th><?php endif; ?>
            <?php foreach ($cfg['columns'] as $col => $label): ?>
                <th>
                <?php if (isset($sortMap[$col])):
                    $isActive = ($sort === $col);
                    $nextDir  = ($isActive && $dir === 'asc') ? 'desc' : 'asc';
                    $sortHref = 'list.php?type=' . urlencode($type) . '&sort=' . urlencode($col) . '&dir=' . $nextDir
                              . ($q !== '' ? '&q=' . urlencode($q) : '') . $tabsFlag;
                ?>
                    <a class="u-color-inherit u-text-decoration-none u-white-space-nowrap" href="<?= e($sortHref) ?>" title="<?= e(L('list.sort')) ?>"
                      >
                        <?= e($label) ?>
                        <span class="sort-arrow<?= $isActive ? ' is-active' : '' ?>">
                            <?= $isActive ? ($dir === 'asc' ? '&#9650;' : '&#9660;') : '&#8597;' ?>
                        </span>
                    </a>
                <?php else: ?>
                    <?= e($label) ?>
                <?php endif; ?>
                </th>
            <?php endforeach; ?>
            <?php if ($showActions): ?><th><?= e(L('common.actions')) ?></th><?php endif; ?>
        </tr>
    </thead>
    <tbody>
        <?php if (!$rows): ?>
            <tr><td class="u-color-text-dim" colspan="<?= count($cfg['columns']) + ($showActions ? 1 : 0) + ($showBulk ? 1 : 0) ?>">
                <?= e(L('list.empty')) ?>
            </td></tr>
        <?php endif; ?>
        <?php foreach ($rows as $r):
            $cells = row_cells($type, $r);
        ?>
            <tr>
                <?php if ($showBulk): ?>
                    <td><input type="checkbox" name="ids[]" value="<?= (int)$r['id'] ?>" class="bulk-checkbox" form="bulk-form"></td>
                <?php endif; ?>
                <?php foreach ($cfg['columns'] as $col => $label): ?>
                    <td><?= $cells[$col] ?? '' ?></td>
                <?php endforeach; ?>
                <?php if ($showActions): ?>
                    <td class="u-white-space-nowrap">
                        <a class="btn btn-sm" href="<?= e($crudPage) ?>?id=<?= (int)$r['id'] ?>&edit=1"
                           title="<?= e(L('common.edit')) ?>">&#9998;</a>
                        <form class="u-display-inline" method="post" action="delete.php"
                              data-confirm="<?= e(L('list.confirm_delete', L($singleTypeKey), (string)($r['gramps_id'] ?? ''))) ?>">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="type" value="<?= e($type) ?>">
                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-danger" title="<?= e(L('common.delete')) ?>">&#128465;</button>
                        </form>
                    </td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
    </tbody>
</table>
</div>

<?= pager_nav($page, $pageCount, static function (int $p) use ($type, $sort, $dir, $q, $tabsFlag): string {
    return 'list.php?type=' . urlencode($type) . '&page=' . $p
        . ($sort !== '' ? '&sort=' . urlencode($sort) . '&dir=' . $dir : '')
        . ($q !== '' ? '&q=' . urlencode($q) : '') . $tabsFlag;
}) ?>

<?php include __DIR__ . '/includes/footer.php'; ?>