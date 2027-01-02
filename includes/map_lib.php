<?php
/**
 * Daten- und Filterlogik fuer die interaktive Karte (Orte/Ereignisse mit
 * Koordinaten auf OpenStreetMap/Leaflet).
 *
 * - map_filters_from_request(): GET-Filter (Zeitraum, Ereignis-/Ortstyp)
 * - map_available_filters():   auswaehlbare Typen/Jahre fuer die Filterleiste
 * - map_build_data():          Marker-Daten (DSGVO-gefiltert fuer Gaeste/Links)
 */

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/events_lib.php';

/** Maximale Anzahl Ereignis-Marker je Kartenabfrage. */
if (!defined('MAP_EVENT_LIMIT')) {
    define('MAP_EVENT_LIMIT', 5000);
}

function map_parse_year($raw): ?int
{
    $raw = trim((string)$raw);
    if ($raw === '' || !preg_match('/^\d{1,4}$/', $raw)) {
        return null;
    }
    $year = (int)$raw;
    return ($year >= 1 && $year <= 2200) ? $year : null;
}

/** Filter aus GET/POST lesen und bereinigen. */
function map_filters_from_request(array $src): array
{
    $yearFrom = map_parse_year($src['year_from'] ?? '');
    $yearTo   = map_parse_year($src['year_to'] ?? '');
    if ($yearFrom !== null && $yearTo !== null && $yearFrom > $yearTo) {
        $tmp = $yearFrom;
        $yearFrom = $yearTo;
        $yearTo = $tmp;
    }
    $eventType = trim((string)($src['event_type'] ?? ''));
    if (mb_strlen($eventType) > 100) {
        $eventType = mb_substr($eventType, 0, 100);
    }
    $placeType = trim((string)($src['place_type'] ?? ''));
    if (mb_strlen($placeType) > 100) {
        $placeType = mb_substr($placeType, 0, 100);
    }
    $person = trim((string)($src['person'] ?? ''));
    if (mb_strlen($person) > 100) {
        $person = mb_substr($person, 0, 100);
    }
    $treeScope = trim((string)($src['tree_scope'] ?? ''));
    if (!in_array($treeScope, ['hour', 'anc', 'desc', 'rel'], true)) {
        $treeScope = '';
    }
    return [
        'year_from'  => $yearFrom,
        'year_to'    => $yearTo,
        'event_type' => $eventType,
        'place_type' => $placeType,
        'person'     => $person,
        'tree_scope' => $treeScope,
    ];
}

function map_filters_active(array $filters): bool
{
    return ($filters['year_from'] ?? null) !== null
        || ($filters['year_to'] ?? null) !== null
        || (string)($filters['event_type'] ?? '') !== ''
        || (string)($filters['place_type'] ?? '') !== ''
        || (string)($filters['person'] ?? '') !== '';
}

/** Auswahlmoeglichkeiten fuer den Stammbaum-Umfang auf der Karte. */
function map_tree_views(): array
{
    return [
        'hour' => L('map.tree_scope_hour'),
        'anc'  => L('map.tree_scope_anc'),
        'desc' => L('map.tree_scope_desc'),
        'rel'  => L('map.tree_scope_rel'),
    ];
}

/** Person fuer den Kartenfilter per Gramps-ID, interner ID oder Namenssuche aufloesen. */
function map_resolve_person(PDO $pdo, string $q): ?array
{
    $q = trim($q);
    if ($q === '') {
        return null;
    }
    $priv = is_privacy_restricted() ? ' AND NOT ' . privacy_living_sql('') : '';
    $cols = 'id, gramps_id, prefix, given_name, surname';
    $id = false;
    try {
        $st = $pdo->prepare('SELECT ' . $cols . ' FROM people WHERE gramps_id = ?' . $priv . ' LIMIT 1');
        $st->execute([strtoupper($q)]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $row['id'] = (int)$row['id'];
            $row['name'] = privacy_person_name($row);
            return $row;
        }
        if (ctype_digit($q)) {
            $st = $pdo->prepare('SELECT ' . $cols . ' FROM people WHERE id = ?' . $priv . ' LIMIT 1');
            $st->execute([(int)$q]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $row['id'] = (int)$row['id'];
                $row['name'] = privacy_person_name($row);
                return $row;
            }
        }
        [$cond, $params] = search_like_cond(['given_name', 'surname', 'prefix', 'gramps_id'], $q);
        if ($cond !== '') {
            $st = $pdo->prepare('SELECT ' . $cols . ' FROM people WHERE ' . $cond . $priv
                . ' ORDER BY surname, given_name, id LIMIT 1');
            $st->execute($params);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $row['id'] = (int)$row['id'];
                $row['name'] = privacy_person_name($row);
                return $row;
            }
        }
    } catch (Throwable $e) {
        return null;
    }
    return null;
}

/** Personen-IDs fuer datenschutzbeschraenkte Besucher auf sichtbare Personen begrenzen. */
function map_privacy_filter_ids(PDO $pdo, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function ($v) { return $v > 0; })));
    if (!is_privacy_restricted()) {
        return $ids;
    }
    $out = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        try {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $st = $pdo->prepare('SELECT id FROM people WHERE id IN (' . $in . ') AND NOT ' . privacy_living_sql(''));
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $out[] = (int)$id;
            }
        } catch (Throwable $e) {
            // im Zweifel keine Personen freigeben
        }
    }
    return array_values(array_unique($out));
}

/** Stammbaum-Filter auswerten: ['active'=>bool,'invalid'=>bool,'person'=>?array,'ids'=>int[],'view'=>string]. */
function map_tree_filter(PDO $pdo, array $filters): array
{
    $out = [
        'active' => false, 'invalid' => false, 'person' => null, 'ids' => [],
        'view' => '', 'view_label' => '',
    ];
    $raw = trim((string)($filters['person'] ?? ''));
    if ($raw === '') {
        return $out;
    }
    $out['active'] = true;
    $person = map_resolve_person($pdo, $raw);
    if (!$person) {
        $out['invalid'] = true;
        return $out;
    }
    $views = map_tree_views();
    $view = (string)($filters['tree_scope'] ?? '');
    if (!isset($views[$view])) {
        $view = 'hour';
    }
    require_once __DIR__ . '/tree_scope.php';
    $ids = tl_scope_ids($pdo, (int)$person['id'], $view, 0);
    $ids = map_privacy_filter_ids($pdo, $ids);
    $out['person'] = [
        'id' => (int)$person['id'],
        'gramps_id' => (string)$person['gramps_id'],
        'name' => (string)($person['name'] ?? ''),
    ];
    $out['ids'] = $ids;
    $out['view'] = $view;
    $out['view_label'] = (string)$views[$view];
    return $out;
}

/** Sichere SQL-IN-Liste aus positiven Ganzzahl-IDs bauen. */
function map_id_in_list(array $ids): string
{
    $clean = [];
    foreach ($ids as $id) {
        $id = (int)$id;
        if ($id > 0) {
            $clean[] = $id;
        }
    }
    return $clean ? implode(',', array_unique($clean)) : '0';
}

/** Koordinaten plausibel? */
function map_valid_coords($lat, $lng): bool
{
    if (!is_numeric($lat) || !is_numeric($lng)) {
        return false;
    }
    $lat = (float)$lat;
    $lng = (float)$lng;
    return $lat >= -90.0 && $lat <= 90.0 && $lng >= -180.0 && $lng <= 180.0
        && !($lat == 0.0 && $lng == 0.0);
}

/** Ereignis-Jahr aus date_val ziehen. */
function map_event_year(?string $dateVal): ?int
{
    $dateVal = trim((string)$dateVal);
    if ($dateVal !== '' && preg_match('/^(\d{4})/', $dateVal, $m)) {
        $y = (int)$m[1];
        return ($y >= 1 && $y <= 2200) ? $y : null;
    }
    return null;
}

/** Auswaehlbare Filterwerte (Typen/Jahre) fuer die Karten-Oberflaeche. */
function map_available_filters(PDO $pdo): array
{
    $out = [
        'event_types' => [],
        'place_types' => [],
        'year_min'    => null,
        'year_max'    => null,
        'place_count' => 0,
        'event_count' => 0,
    ];
    $coordPlace = 'p.latitude IS NOT NULL AND p.longitude IS NOT NULL';
    $privEvent = is_privacy_restricted() ? ' AND ' . privacy_event_condition_sql('e.id') : '';

    try {
        $out['place_count'] = (int)$pdo->query(
            'SELECT COUNT(*) FROM places p WHERE ' . $coordPlace
        )->fetchColumn();
        $out['event_count'] = (int)$pdo->query(
            'SELECT COUNT(*) FROM events e JOIN places p ON p.id = e.place_id
              WHERE ' . $coordPlace . $privEvent
        )->fetchColumn();

        $types = $pdo->query(
            'SELECT DISTINCT e.event_type FROM events e
               JOIN places p ON p.id = e.place_id
              WHERE ' . $coordPlace . " AND e.event_type <> ''" . $privEvent . '
              ORDER BY e.event_type'
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach ($types as $type) {
            $out['event_types'][] = [
                'value' => (string)$type,
                'label' => evt_label((string)$type),
            ];
        }

        $out['place_types'] = array_map('strval', $pdo->query(
            'SELECT DISTINCT p.place_type FROM places p
              WHERE ' . $coordPlace . " AND p.place_type <> ''
              ORDER BY p.place_type"
        )->fetchAll(PDO::FETCH_COLUMN));

        $range = $pdo->query(
            'SELECT MIN(YEAR(e.date_val)) AS mn, MAX(YEAR(e.date_val)) AS mx
               FROM events e JOIN places p ON p.id = e.place_id
              WHERE ' . $coordPlace . ' AND e.date_val IS NOT NULL' . $privEvent
        )->fetch(PDO::FETCH_ASSOC);
        if ($range && $range['mn'] !== null) {
            $out['year_min'] = (int)$range['mn'];
            $out['year_max'] = (int)$range['mx'];
        }
    } catch (Throwable $e) {
        // Tabellen fehlen o. ae. -> leere Filter
    }
    return $out;
}

/**
 * Marker-Daten fuer die Karte aufbauen.
 * Rueckgabe: ['filters', 'places', 'events', 'counts', 'truncated', 'limit']
 */
function map_build_data(PDO $pdo, array $filters): array
{
    $restricted = is_privacy_restricted();
    $tree = map_tree_filter($pdo, $filters);
    $treeActive = !empty($tree['active']);
    $treeIds = (array)($tree['ids'] ?? []);
    $treeIn = map_id_in_list($treeIds);
    $treeCond = '1=0';
    if ($treeActive && empty($tree['invalid']) && $treeIds) {
        $treeCond = '(EXISTS (SELECT 1 FROM event_participants ep WHERE ep.event_id = e.id'
            . ' AND ep.person_id IN (' . $treeIn . '))'
            . ' OR EXISTS (SELECT 1 FROM event_families ef JOIN families f ON f.id = ef.family_id'
            . ' WHERE ef.event_id = e.id AND (f.husband_id IN (' . $treeIn . ') OR f.wife_id IN (' . $treeIn . '))))';
    }
    $eventConds = ['p.latitude IS NOT NULL', 'p.longitude IS NOT NULL'];
    $eventParams = [];
    if ($filters['event_type'] !== '') {
        $eventConds[] = 'e.event_type = ?';
        $eventParams[] = $filters['event_type'];
    }
    if ($filters['year_from'] !== null) {
        $eventConds[] = 'YEAR(e.date_val) >= ?';
        $eventParams[] = (int)$filters['year_from'];
    }
    if ($filters['year_to'] !== null) {
        $eventConds[] = 'YEAR(e.date_val) <= ?';
        $eventParams[] = (int)$filters['year_to'];
    }
    if ($filters['place_type'] !== '') {
        $eventConds[] = 'p.place_type = ?';
        $eventParams[] = $filters['place_type'];
    }
    if ($treeActive) {
        $eventConds[] = $treeCond;
    }
    if ($restricted) {
        $eventConds[] = privacy_event_condition_sql('e.id');
    }

    $eventRows = [];
    try {
        $limit = (int)MAP_EVENT_LIMIT;
        $sql = 'SELECT e.id, e.gramps_id, e.event_type, e.description, e.date_val, e.date_raw,
                       p.id AS place_id, p.gramps_id AS place_gramps_id, p.name AS place_name,
                       p.place_type, p.latitude, p.longitude
                  FROM events e
                  JOIN places p ON p.id = e.place_id
                 WHERE ' . implode(' AND ', $eventConds) . '
                 ORDER BY e.date_val IS NULL, e.date_val, e.id
                 LIMIT ' . ($limit + 1);
        $st = $pdo->prepare($sql);
        $st->execute($eventParams);
        $eventRows = $st->fetchAll();
    } catch (Throwable $e) {
        $eventRows = [];
    }
    $truncated = count($eventRows) > (int)MAP_EVENT_LIMIT;
    if ($truncated) {
        $eventRows = array_slice($eventRows, 0, (int)MAP_EVENT_LIMIT);
    }

    // Beteiligte Personen gebuendelt laden (DSGVO: keine lebenden Personen fuer Gaeste)
    $participants = [];
    $eventIds = array_map('intval', array_column($eventRows, 'id'));
    if ($eventIds) {
        foreach (array_chunk($eventIds, 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            try {
                $sqlP = 'SELECT ep.event_id, p.id, p.gramps_id, p.prefix, p.given_name, p.surname
                           FROM event_participants ep
                           JOIN people p ON p.id = ep.person_id
                          WHERE ep.event_id IN (' . $in . ')';
                if ($restricted) {
                    $sqlP .= ' AND NOT ' . privacy_living_sql('p');
                }
                if ($treeActive) {
                    $sqlP .= ' AND p.id IN (' . $treeIn . ')';
                }
                $sqlP .= ' ORDER BY p.surname, p.given_name, p.id';
                $stP = $pdo->prepare($sqlP);
                $stP->execute($chunk);
                foreach ($stP->fetchAll() as $p) {
                    $participants[(int)$p['event_id']][] = [
                        'id'    => (int)$p['id'],
                        'name'  => privacy_person_name($p),
                        'url'   => 'person.php?id=' . (int)$p['id'],
                    ];
                }
            } catch (Throwable $e) {
                // ohne Teilnehmer weitermachen
            }
        }
    }

    $events = [];
    $countByPlace = [];
    foreach ($eventRows as $r) {
        if (!map_valid_coords($r['latitude'], $r['longitude'])) {
            continue;
        }
        $eid = (int)$r['id'];
        $pid = (int)$r['place_id'];
        $dateText = '';
        if (!empty($r['date_val'])) {
            $dateText = fmt_date((string)$r['date_val']);
        } elseif (!empty($r['date_raw'])) {
            $dateText = (string)$r['date_raw'];
        }
        $events[] = [
            'id'           => $eid,
            'gramps_id'    => (string)$r['gramps_id'],
            'type'         => (string)$r['event_type'],
            'type_label'   => evt_label((string)$r['event_type']),
            'date'         => $dateText,
            'year'         => map_event_year($r['date_val'] !== null ? (string)$r['date_val'] : null),
            'description'  => trim((string)$r['description']),
            'place_id'     => $pid,
            'place_name'   => trim((string)$r['place_name']),
            'place_url'    => 'place.php?id=' . $pid,
            'lat'          => (float)$r['latitude'],
            'lng'          => (float)$r['longitude'],
            'url'          => 'event.php?id=' . $eid,
            'persons'      => $participants[$eid] ?? [],
        ];
        $countByPlace[$pid] = ($countByPlace[$pid] ?? 0) + 1;
    }

    // Orte mit Koordinaten; bei aktivem Zeitraum-/Ereignistyp-Filter nur Orte mit passenden Ereignissen
    $placeConds = ['p.latitude IS NOT NULL', 'p.longitude IS NOT NULL'];
    $placeParams = [];
    if ($filters['place_type'] !== '') {
        $placeConds[] = 'p.place_type = ?';
        $placeParams[] = $filters['place_type'];
    }
    $filterEvents = $filters['year_from'] !== null || $filters['year_to'] !== null
        || $filters['event_type'] !== '' || $treeActive;
    if ($filterEvents) {
        $subConds = [];
        $subParams = [];
        if ($filters['event_type'] !== '') {
            $subConds[] = 'e.event_type = ?';
            $subParams[] = $filters['event_type'];
        }
        if ($filters['year_from'] !== null) {
            $subConds[] = 'YEAR(e.date_val) >= ?';
            $subParams[] = (int)$filters['year_from'];
        }
        if ($filters['year_to'] !== null) {
            $subConds[] = 'YEAR(e.date_val) <= ?';
            $subParams[] = (int)$filters['year_to'];
        }
        if ($treeActive) {
            $subConds[] = $treeCond;
        }
        if ($restricted) {
            $subConds[] = privacy_event_condition_sql('e.id');
        }
        $placeConds[] = 'EXISTS (SELECT 1 FROM events e WHERE e.place_id = p.id'
            . ($subConds ? ' AND ' . implode(' AND ', $subConds) : '') . ')';
        $placeParams = array_merge($placeParams, $subParams);
    }

    $placeRows = [];
    try {
        $sqlPl = 'SELECT p.id, p.gramps_id, p.name, p.place_type, p.latitude, p.longitude
                    FROM places p
                   WHERE ' . implode(' AND ', $placeConds) . '
                   ORDER BY p.name, p.id';
        $stPl = $pdo->prepare($sqlPl);
        $stPl->execute($placeParams);
        $placeRows = $stPl->fetchAll();
    } catch (Throwable $e) {
        $placeRows = [];
    }

    $places = [];
    foreach ($placeRows as $r) {
        if (!map_valid_coords($r['latitude'], $r['longitude'])) {
            continue;
        }
        $pid = (int)$r['id'];
        $places[] = [
            'id'          => $pid,
            'gramps_id'   => (string)$r['gramps_id'],
            'name'        => trim((string)$r['name']),
            'type'        => trim((string)$r['place_type']),
            'lat'         => (float)$r['latitude'],
            'lng'         => (float)$r['longitude'],
            'event_count' => $countByPlace[$pid] ?? 0,
            'url'         => 'place.php?id=' . $pid,
        ];
    }

    // Bewegungen: Ereignisorte je Person chronologisch verbinden
    $personEvents = [];
    $yearMin = null;
    $yearMax = null;
    foreach ($events as $ev) {
        if ($ev['year'] !== null) {
            $yearMin = $yearMin === null ? (int)$ev['year'] : min($yearMin, (int)$ev['year']);
            $yearMax = $yearMax === null ? (int)$ev['year'] : max($yearMax, (int)$ev['year']);
        }
        if ($ev['year'] === null) {
            continue;
        }
        foreach ((array)$ev['persons'] as $per) {
            $pid = (int)($per['id'] ?? 0);
            if ($pid <= 0) {
                continue;
            }
            $personEvents[$pid][] = [
                'id' => $ev['id'], 'year' => (int)$ev['year'],
                'lat' => (float)$ev['lat'], 'lng' => (float)$ev['lng'],
                'place_name' => (string)$ev['place_name'],
                'type_label' => (string)$ev['type_label'],
                'person_name' => (string)($per['name'] ?? ''),
                'person_url' => (string)($per['url'] ?? ''),
            ];
        }
    }
    $movements = [];
    $movementsTruncated = false;
    $movementLimit = 3000;
    foreach ($personEvents as $pid => $pevs) {
        usort($pevs, static function (array $a, array $b): int {
            return [$a['year'], $a['id']] <=> [$b['year'], $b['id']];
        });
        $prev = null;
        foreach ($pevs as $cur) {
            if ($prev !== null) {
                $same = abs($prev['lat'] - $cur['lat']) < 0.000001
                    && abs($prev['lng'] - $cur['lng']) < 0.000001;
                if (!$same) {
                    if (count($movements) >= $movementLimit) {
                        $movementsTruncated = true;
                        break 2;
                    }
                    $movements[] = [
                        'person_id'   => (int)$pid,
                        'person_name' => (string)$cur['person_name'],
                        'person_url'  => (string)$cur['person_url'],
                        'from_lat'    => (float)$prev['lat'],
                        'from_lng'    => (float)$prev['lng'],
                        'to_lat'      => (float)$cur['lat'],
                        'to_lng'      => (float)$cur['lng'],
                        'from_name'   => (string)$prev['place_name'],
                        'to_name'     => (string)$cur['place_name'],
                        'from_year'   => (int)$prev['year'],
                        'to_year'     => (int)$cur['year'],
                        'year'        => (int)$cur['year'],
                        'label'       => (string)$prev['type_label'] . ' → ' . (string)$cur['type_label'],
                    ];
                }
            }
            $prev = $cur;
        }
    }

    // Heatmap-Punkte: Ereignisdichte je Ort
    $heat = [];
    foreach ($places as $pl) {
        if ((int)$pl['event_count'] > 0) {
            $heat[] = [
                'lat' => (float)$pl['lat'], 'lng' => (float)$pl['lng'],
                'count' => (int)$pl['event_count'],
                'name' => (string)$pl['name'], 'url' => (string)$pl['url'],
            ];
        }
    }
    usort($heat, static function (array $a, array $b): int {
        return [$b['count'], $a['name']] <=> [$a['count'], $b['name']];
    });

    return [
        'filters'   => $filters,
        'places'    => $places,
        'events'    => $events,
        'movements' => $movements,
        'heat'      => $heat,
        'year_min'  => $yearMin,
        'year_max'  => $yearMax,
        'counts'    => [
            'places' => count($places), 'events' => count($events),
            'movements' => count($movements), 'heat' => count($heat),
        ],
        'truncated' => $truncated,
        'movements_truncated' => $movementsTruncated,
        'tree' => [
            'active' => $treeActive, 'invalid' => !empty($tree['invalid']),
            'person' => $tree['person'], 'view' => (string)$tree['view'],
            'count' => count($treeIds),
        ],
        'limit'     => (int)MAP_EVENT_LIMIT,
    ];
}

/** Hierarchische Ortsliste (parent_id) als Baum aufbauen. */
function map_place_hierarchy(PDO $pdo): array
{
    $rows = [];
    try {
        $rows = $pdo->query(
            'SELECT id, gramps_id, name, place_type, latitude, longitude, parent_id
               FROM places ORDER BY name, id'
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
    $byId = [];
    foreach ($rows as $r) {
        $byId[(int)$r['id']] = [
            'id' => (int)$r['id'], 'gramps_id' => (string)$r['gramps_id'],
            'name' => (string)$r['name'], 'place_type' => (string)($r['place_type'] ?? ''),
            'lat' => $r['latitude'] !== null ? (float)$r['latitude'] : null,
            'lng' => $r['longitude'] !== null ? (float)$r['longitude'] : null,
            'parent_id' => (int)($r['parent_id'] ?? 0),
            'children' => [],
        ];
    }
    $children = [];
    $roots = [];
    foreach ($byId as $id => $node) {
        $parent = (int)$node['parent_id'];
        if ($parent > 0 && $parent !== $id && isset($byId[$parent])) {
            $children[$parent][] = $id;
        } else {
            $roots[] = $id;
        }
    }
    $visited = [];
    $build = static function (int $id, int $depth = 0) use (&$build, &$byId, &$children, &$visited): array {
        $node = $byId[$id];
        $node['children'] = [];
        $visited[$id] = true;
        if ($depth < 50 && !empty($children[$id])) {
            foreach ($children[$id] as $cid) {
                if (isset($byId[$cid]) && !isset($visited[$cid])) {
                    $node['children'][] = $build($cid, $depth + 1);
                }
            }
        }
        return $node;
    };
    $tree = [];
    foreach ($roots as $rid) {
        if (!isset($visited[$rid])) {
            $tree[] = $build($rid);
        }
    }
    // Zyklen ohne Wurzel als eigene Wurzeln ausgeben
    foreach ($byId as $id => $node) {
        if (!isset($visited[$id])) {
            $tree[] = $build($id);
        }
    }
    return $tree;
}

/** GeoJSON-FeatureCollection fuer Orte, Ereignisse und Bewegungen. */
function map_build_geojson(PDO $pdo, array $filters): array
{
    $data = map_build_data($pdo, $filters);
    $features = [];
    foreach ($data['places'] as $pl) {
        $features[] = [
            'type' => 'Feature',
            'geometry' => ['type' => 'Point', 'coordinates' => [$pl['lng'], $pl['lat']]],
            'properties' => [
                'kind' => 'place', 'id' => $pl['id'], 'gramps_id' => $pl['gramps_id'],
                'name' => $pl['name'], 'type' => $pl['type'],
                'event_count' => $pl['event_count'], 'url' => $pl['url'],
            ],
        ];
    }
    foreach ($data['events'] as $ev) {
        $features[] = [
            'type' => 'Feature',
            'geometry' => ['type' => 'Point', 'coordinates' => [$ev['lng'], $ev['lat']]],
            'properties' => [
                'kind' => 'event', 'id' => $ev['id'], 'gramps_id' => $ev['gramps_id'],
                'type' => $ev['type'], 'type_label' => $ev['type_label'],
                'date' => $ev['date'], 'year' => $ev['year'],
                'description' => $ev['description'], 'place_id' => $ev['place_id'],
                'place_name' => $ev['place_name'], 'place_url' => $ev['place_url'],
                'url' => $ev['url'],
            ],
        ];
    }
    foreach ((array)($data['movements'] ?? []) as $mv) {
        $features[] = [
            'type' => 'Feature',
            'geometry' => [
                'type' => 'LineString',
                'coordinates' => [[$mv['from_lng'], $mv['from_lat']], [$mv['to_lng'], $mv['to_lat']]],
            ],
            'properties' => [
                'kind' => 'movement', 'person_id' => $mv['person_id'],
                'person_name' => $mv['person_name'], 'person_url' => $mv['person_url'],
                'from_name' => $mv['from_name'], 'to_name' => $mv['to_name'],
                'from_year' => $mv['from_year'], 'to_year' => $mv['to_year'],
                'year' => $mv['year'], 'label' => $mv['label'],
            ],
        ];
    }
    return [
        'type' => 'FeatureCollection',
        'features' => $features,
        'properties' => [
            'filters' => $data['filters'],
            'year_min' => $data['year_min'], 'year_max' => $data['year_max'],
            'counts' => $data['counts'],
        ],
    ];
}
