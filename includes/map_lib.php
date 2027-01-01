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
    return [
        'year_from'  => $yearFrom,
        'year_to'    => $yearTo,
        'event_type' => $eventType,
        'place_type' => $placeType,
    ];
}

function map_filters_active(array $filters): bool
{
    return ($filters['year_from'] ?? null) !== null
        || ($filters['year_to'] ?? null) !== null
        || (string)($filters['event_type'] ?? '') !== ''
        || (string)($filters['place_type'] ?? '') !== '';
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
        || $filters['event_type'] !== '';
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

    return [
        'filters'   => $filters,
        'places'    => $places,
        'events'    => $events,
        'counts'    => ['places' => count($places), 'events' => count($events)],
        'truncated' => $truncated,
        'limit'     => (int)MAP_EVENT_LIMIT,
    ];
}
