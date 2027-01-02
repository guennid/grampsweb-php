<?php
/**
 * Globale Suche und erweiterte Suche mit Filtern (Ort, Zeitraum, Tag, Quelle)
 * sowie gespeicherten Suchen.
 */

require_once __DIR__ . '/functions.php';

/** Erzeugt Tabelle/Indizes fuer Suche und gespeicherte Suchen bei Bedarf. */
function search_ensure_schema(?PDO $pdo = null): void
{
    static $done = [];
    $pdo = $pdo ?: db();
    $key = spl_object_id($pdo);
    if (!empty($done[$key])) {
        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `saved_searches` (
            `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
            `user_id` int(10) unsigned NOT NULL,
            `name` varchar(100) NOT NULL,
            `params` text NOT NULL,
            `created_at` datetime NOT NULL DEFAULT current_timestamp(),
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_saved_search_user_name` (`user_id`,`name`),
            KEY `idx_saved_search_user` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
    );
    search_ensure_indexes($pdo);
    $done[$key] = true;
}

/**
 * FULLTEXT-Indizes fuer die Suche ausserhalb der Personennamen (idempotent):
 * Notizen, Zitate, Quellen, Orte + Alternativnamen sowie Medien inkl. OCR-Text.
 * Bestehende Installationen werden beim ersten Suchaufruf automatisch migriert.
 */
function search_ensure_indexes(PDO $pdo): void
{
    // Medien-OCR-Spalten sicherstellen, bevor ocr_text im Index verwendet wird.
    require_once __DIR__ . '/ocr_lib.php';
    media_ensure_ocr_schema($pdo);

    $indexes = [
        ['notes', 'ft_notes_search', 'FULLTEXT KEY ft_notes_search (text, gramps_id, note_type)'],
        ['citations', 'ft_citations_search', 'FULLTEXT KEY ft_citations_search (page, text, gramps_id, date_raw)'],
        ['sources', 'ft_sources_search', 'FULLTEXT KEY ft_sources_search (title, author, publication, gramps_id, call_number, abbrev, medium)'],
        ['places', 'ft_places_search', 'FULLTEXT KEY ft_places_search (name, gramps_id, place_type, title, loc_city, loc_locality, loc_county, loc_state, loc_country, loc_street, loc_postal, loc_phone)'],
        ['place_alt_names', 'ft_place_alt_names_name', 'FULLTEXT KEY ft_place_alt_names_name (name)'],
        ['media', 'ft_media_search', 'FULLTEXT KEY ft_media_search (title, description, file_name, gramps_id, ocr_text)'],
    ];
    foreach ($indexes as $idx) {
        db_ensure_index($pdo, $idx[0], $idx[1], $idx[2]);
    }
}

/** Alle durchsuchbaren Objekttypen in Anzeige-Reihenfolge. */
function search_type_keys(): array
{
    return ['people', 'families', 'events', 'places', 'sources', 'citations', 'repositories', 'notes', 'media'];
}

/** Typ-Label aus list_types(). */
function search_type_label(string $type): string
{
    $lt = list_types();
    return (string)($lt[$type]['title'] ?? $type);
}

/** Ref-Typ (Singular) fuer tag_links & Co. */
function search_ref_type(string $type): string
{
    $map = [
        'people' => 'person', 'families' => 'family', 'events' => 'event',
        'places' => 'place', 'sources' => 'source', 'citations' => 'citation',
        'repositories' => 'repository', 'notes' => 'note', 'media' => 'media',
    ];
    return $map[$type] ?? $type;
}

/** Filter aus GET/POST lesen und bereinigen. */
function search_filters_from_array(array $src): array
{
    $type = (string)($src['type'] ?? 'all');
    if ($type !== 'all' && !in_array($type, search_type_keys(), true)) {
        $type = 'all';
    }
    $q      = trim((string)($src['q'] ?? ''));
    $place  = trim((string)($src['place'] ?? ''));
    $source = trim((string)($src['source'] ?? ''));
    $tagId  = (int)($src['tag_id'] ?? 0);
    $yfRaw  = trim((string)($src['year_from'] ?? ''));
    $ytRaw  = trim((string)($src['year_to'] ?? ''));
    $yearFrom = preg_match('/^\d{1,4}$/', $yfRaw) ? (int)$yfRaw : null;
    $yearTo   = preg_match('/^\d{1,4}$/', $ytRaw) ? (int)$ytRaw : null;
    if ($yearFrom !== null && ($yearFrom < 1 || $yearFrom > 2200)) {
        $yearFrom = null;
    }
    if ($yearTo !== null && ($yearTo < 1 || $yearTo > 2200)) {
        $yearTo = null;
    }
    if ($yearFrom !== null && $yearTo !== null && $yearFrom > $yearTo) {
        $tmp = $yearFrom;
        $yearFrom = $yearTo;
        $yearTo = $tmp;
    }
    return [
        'q' => $q, 'type' => $type, 'place' => $place, 'source' => $source,
        'tag_id' => $tagId > 0 ? $tagId : 0,
        'year_from' => $yearFrom, 'year_to' => $yearTo,
    ];
}

function search_has_criteria(array $f): bool
{
    return ($f['q'] ?? '') !== '' || ($f['place'] ?? '') !== '' || ($f['source'] ?? '') !== ''
        || (int)($f['tag_id'] ?? 0) > 0 || ($f['year_from'] ?? null) !== null || ($f['year_to'] ?? null) !== null;
}

/** Filter als Query-String (fuer gespeicherte Suchen / Links). */
function search_filters_to_query(array $f): string
{
    $q = [];
    if (($f['type'] ?? 'all') !== 'all') $q['type'] = $f['type'];
    if (($f['q'] ?? '') !== '') $q['q'] = $f['q'];
    if (($f['place'] ?? '') !== '') $q['place'] = $f['place'];
    if (($f['source'] ?? '') !== '') $q['source'] = $f['source'];
    if ((int)($f['tag_id'] ?? 0) > 0) $q['tag_id'] = (int)$f['tag_id'];
    if (($f['year_from'] ?? null) !== null) $q['year_from'] = $f['year_from'];
    if (($f['year_to'] ?? null) !== null) $q['year_to'] = $f['year_to'];
    return http_build_query($q);
}

/** Passende Orts-IDs fuer einen Ortstext (Name, Gramps-ID, Ortsteile, Alternativnamen). */
function search_resolve_place_ids(PDO $pdo, string $text): array
{
    $text = trim($text);
    if ($text === '') {
        return [];
    }
    $ids = [];
    [$cond, $params] = search_like_cond(
        ['name', 'gramps_id', 'title', 'place_type', 'loc_city', 'loc_locality', 'loc_county', 'loc_state', 'loc_country', 'loc_street'],
        $text
    );
    if ($cond !== '') {
        $st = $pdo->prepare('SELECT id FROM places WHERE ' . $cond . ' LIMIT 2000');
        $st->execute($params);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $ids[(int)$id] = true;
        }
    }
    [$c2, $p2] = search_like_cond(['name'], $text);
    if ($c2 !== '') {
        $st = $pdo->prepare('SELECT DISTINCT place_id FROM place_alt_names WHERE ' . $c2 . ' LIMIT 2000');
        $st->execute($p2);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $ids[(int)$id] = true;
        }
    }
    return array_keys($ids);
}

/** Passende Quellen-IDs fuer einen Quelltext (Titel, Autor, Gramps-ID ...). */
function search_resolve_source_ids(PDO $pdo, string $text): array
{
    $text = trim($text);
    if ($text === '') {
        return [];
    }
    [$cond, $params] = search_like_cond(
        ['title', 'author', 'publication', 'gramps_id', 'call_number', 'abbrev', 'medium'],
        $text
    );
    if ($cond === '') {
        return [];
    }
    $st = $pdo->prepare('SELECT id FROM sources WHERE ' . $cond . ' LIMIT 2000');
    $st->execute($params);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/** Jahres-Bedingung ueber eine oder mehrere Datumsspalten. */
function search_year_condition(array $cols, ?int $from, ?int $to, array &$params): string
{
    if ($from === null && $to === null) {
        return '';
    }
    $ors = [];
    foreach ($cols as $col) {
        $parts = ["$col IS NOT NULL"];
        if ($from !== null) {
            $parts[] = "YEAR($col) >= ?";
            $params[] = $from;
        }
        if ($to !== null) {
            $parts[] = "YEAR($col) <= ?";
            $params[] = $to;
        }
        $ors[] = '(' . implode(' AND ', $parts) . ')';
    }
    return '(' . implode(' OR ', $ors) . ')';
}

/** Platzhalter-Liste + Parameter fuer IN (...) zurueckgeben. */
function search_in_clause(array $ids, array &$params): string
{
    if (!$ids) {
        return '';
    }
    foreach ($ids as $id) {
        $params[] = (int)$id;
    }
    return implode(',', array_fill(0, count($ids), '?'));
}

/**
 * SQL-Bausteine fuer einen Objekttyp unter den aktuellen Filtern bauen.
 * Rueckgabe: ['select'=>..., 'from'=>..., 'conditions'=>[], 'params'=>[], 'supported'=>bool]
 */
function search_build_type_query(string $type, array $f, array $placeIds, array $sourceIds): array
{
    $q = (string)$f['q'];
    $conds = [];
    $params = [];
    $supported = true;
    $select = '';
    $from = '';

    if ($type === 'people') {
        $select = 'p.id, p.gramps_id, p.prefix, p.given_name, p.surname, p.birth_date, p.death_date';
        $from   = 'FROM people p';
        if ($q !== '') {
            $ft = search_fulltext_query($q);
            if ($ft !== null) {
                $conds[] = "((MATCH(p.prefix, p.given_name, p.surname) AGAINST (? IN BOOLEAN MODE))
                    OR p.id IN (SELECT pn.person_id FROM person_names pn WHERE MATCH(pn.prefix, pn.given_names, pn.surname) AGAINST (? IN BOOLEAN MODE)))";
                $params[] = $ft;
                $params[] = $ft;
            } else {
                [$c1, $p1] = search_like_cond(['p.given_name', 'p.surname', 'p.prefix', 'p.gramps_id'], $q);
                [$c2, $p2] = search_like_cond(['pn.given_names', 'pn.surname', 'pn.prefix'], $q);
                $conds[] = "(($c1) OR p.id IN (SELECT pn.person_id FROM person_names pn WHERE $c2))";
                $params = array_merge($params, $p1, $p2);
            }
        }
        if ($f['place'] !== '') {
            if (!$placeIds) {
                $conds[] = '1=0';
            } else {
                $in = search_in_clause($placeIds, $params);
                $sql = "p.id IN (SELECT ep.person_id FROM event_participants ep JOIN events e ON e.id = ep.event_id WHERE e.place_id IN ($in))";
                [$cp, $pp] = search_like_cond(['p.birth_place', 'p.death_place'], $f['place']);
                if ($cp !== '') {
                    $sql = "($sql OR $cp)";
                    $params = array_merge($params, $pp);
                }
                $conds[] = $sql;
            }
        }
        if ($f['year_from'] !== null || $f['year_to'] !== null) {
            $yc = search_year_condition(['p.birth_date', 'p.death_date'], $f['year_from'], $f['year_to'], $params);
            if ($yc !== '') $conds[] = $yc;
        }
        if ((int)$f['tag_id'] > 0) {
            $conds[] = "EXISTS (SELECT 1 FROM tag_links tl WHERE tl.ref_type = 'person' AND tl.ref_id = p.id AND tl.tag_id = ?)";
            $params[] = (int)$f['tag_id'];
        }
        if ($f['source'] !== '') {
            if (!$sourceIds) {
                $conds[] = '1=0';
            } else {
                $in1 = search_in_clause($sourceIds, $params);
                $in2 = search_in_clause($sourceIds, $params);
                $in3 = search_in_clause($sourceIds, $params);
                $conds[] = "(p.id IN (SELECT pc.person_id FROM person_citations pc JOIN citations sc ON sc.id = pc.citation_id WHERE sc.source_id IN ($in1))
                    OR p.id IN (SELECT sc.person_id FROM citations sc WHERE sc.person_id IS NOT NULL AND sc.source_id IN ($in2))
                    OR p.id IN (SELECT pn.person_id FROM name_citations nc JOIN person_names pn ON pn.id = nc.name_id JOIN citations sc ON sc.id = nc.citation_id WHERE sc.source_id IN ($in3)))";
            }
        }
    } elseif ($type === 'families') {
        $select = 'f.id, f.gramps_id, f.marriage_date, f.marriage_place,
            (SELECT TRIM(CONCAT_WS(" ", hp.prefix, hp.given_name, hp.surname)) FROM people hp WHERE hp.id = f.husband_id) AS husband_name,
            (SELECT TRIM(CONCAT_WS(" ", wp.prefix, wp.given_name, wp.surname)) FROM people wp WHERE wp.id = f.wife_id) AS wife_name';
        $from = 'FROM families f';
        if ($q !== '') {
            [$c1, $p1] = search_like_cond(['f.gramps_id', 'f.rel_type', 'f.marriage_place'], $q);
            // Partnernamen als eigene IN-Subquery statt korreliertem EXISTS mit
            // OR auf sp.id: vermeidet Full-Scans von people je Familie (Slow-Log).
            $ft = search_fulltext_query($q);
            if ($ft !== null) {
                $pc = 'MATCH(prefix, given_name, surname) AGAINST (? IN BOOLEAN MODE)';
                $pp = [$ft];
            } else {
                [$pc, $pp] = search_like_cond(['given_name', 'surname', 'prefix'], $q);
            }
            $conds[] = "(($c1) OR f.husband_id IN (SELECT id FROM people WHERE $pc)"
                . " OR f.wife_id IN (SELECT id FROM people WHERE $pc))";
            $params = array_merge($params, $p1, $pp, $pp);
        }
        if ($f['place'] !== '') {
            if (!$placeIds) {
                $conds[] = '1=0';
            } else {
                $in = search_in_clause($placeIds, $params);
                $sql = "f.id IN (SELECT ef.family_id FROM event_families ef JOIN events e ON e.id = ef.event_id WHERE e.place_id IN ($in))";
                [$cp, $pp] = search_like_cond(['f.marriage_place'], $f['place']);
                if ($cp !== '') {
                    $sql = "($sql OR $cp)";
                    $params = array_merge($params, $pp);
                }
                $conds[] = $sql;
            }
        }
        if ($f['year_from'] !== null || $f['year_to'] !== null) {
            $yc = search_year_condition(['f.marriage_date'], $f['year_from'], $f['year_to'], $params);
            if ($yc !== '') $conds[] = $yc;
        }
        if ((int)$f['tag_id'] > 0) {
            $conds[] = "EXISTS (SELECT 1 FROM tag_links tl WHERE tl.ref_type = 'family' AND tl.ref_id = f.id AND tl.tag_id = ?)";
            $params[] = (int)$f['tag_id'];
        }
        if ($f['source'] !== '') {
            if (!$sourceIds) {
                $conds[] = '1=0';
            } else {
                $in1 = search_in_clause($sourceIds, $params);
                $in2 = search_in_clause($sourceIds, $params);
                $conds[] = "(f.id IN (SELECT fc.family_id FROM family_citations fc JOIN citations c ON c.id = fc.citation_id WHERE c.source_id IN ($in1))
                    OR f.id IN (SELECT fr.family_id FROM childref_citations fr JOIN citations c ON c.id = fr.citation_id WHERE c.source_id IN ($in2)))";
            }
        }
    } elseif ($type === 'events') {
        $select = 'e.id, e.gramps_id, e.event_type, e.description, e.date_val, e.date_raw,
            (SELECT p.name FROM places p WHERE p.id = e.place_id) AS place_name';
        $from = 'FROM events e';
        if ($q !== '') {
            [$c1, $p1] = search_like_cond(['e.event_type', 'e.description', 'e.gramps_id', 'e.date_raw'], $q);
            [$c2, $p2] = search_like_cond(['pl.name', 'pl.gramps_id'], $q);
            $conds[] = "(($c1) OR EXISTS (SELECT 1 FROM places pl WHERE pl.id = e.place_id AND $c2))";
            $params = array_merge($params, $p1, $p2);
        }
        if ($f['place'] !== '') {
            if (!$placeIds) {
                $conds[] = '1=0';
            } else {
                $in = search_in_clause($placeIds, $params);
                $conds[] = "e.place_id IN ($in)";
            }
        }
        if ($f['year_from'] !== null || $f['year_to'] !== null) {
            $yc = search_year_condition(['e.date_val'], $f['year_from'], $f['year_to'], $params);
            if ($yc !== '') $conds[] = $yc;
        }
        if ((int)$f['tag_id'] > 0) {
            $conds[] = "EXISTS (SELECT 1 FROM tag_links tl WHERE tl.ref_type = 'event' AND tl.ref_id = e.id AND tl.tag_id = ?)";
            $params[] = (int)$f['tag_id'];
        }
        if ($f['source'] !== '') {
            if (!$sourceIds) {
                $conds[] = '1=0';
            } else {
                $in1 = search_in_clause($sourceIds, $params);
                $in2 = search_in_clause($sourceIds, $params);
                $conds[] = "(e.id IN (SELECT ec.event_id FROM event_citations ec JOIN citations c ON c.id = ec.citation_id WHERE c.source_id IN ($in1))
                    OR e.id IN (SELECT c.event_id FROM citations c WHERE c.event_id IS NOT NULL AND c.source_id IN ($in2)))";
            }
        }
    } elseif ($type === 'places') {
        $select = 'p.id, p.gramps_id, p.name, p.place_type, p.loc_city, p.loc_country';
        $from = 'FROM places p';
        if ($q !== '') {
            $ft = search_fulltext_query($q);
            if ($ft !== null) {
                $conds[] = "(MATCH(p.name, p.gramps_id, p.place_type, p.title, p.loc_city, p.loc_locality, p.loc_county, p.loc_state, p.loc_country, p.loc_street, p.loc_postal, p.loc_phone) AGAINST (? IN BOOLEAN MODE)
                    OR p.id IN (SELECT pa.place_id FROM place_alt_names pa WHERE MATCH(pa.name) AGAINST (? IN BOOLEAN MODE)))";
                $params[] = $ft;
                $params[] = $ft;
            } else {
                [$c1, $p1] = search_like_cond(['p.name', 'p.gramps_id', 'p.place_type', 'p.title', 'p.loc_city', 'p.loc_locality', 'p.loc_county', 'p.loc_state', 'p.loc_country', 'p.loc_street', 'p.loc_postal', 'p.loc_phone'], $q);
                [$c2, $p2] = search_like_cond(['pa.name'], $q);
                $conds[] = "(($c1) OR EXISTS (SELECT 1 FROM place_alt_names pa WHERE pa.place_id = p.id AND $c2))";
                $params = array_merge($params, $p1, $p2);
            }
        }
        if ($f['place'] !== '') {
            if (!$placeIds) {
                $conds[] = '1=0';
            } else {
                $in = search_in_clause($placeIds, $params);
                $conds[] = "p.id IN ($in)";
            }
        }
        if ($f['year_from'] !== null || $f['year_to'] !== null) {
            $supported = false;
            $conds[] = '1=0';
        }
        if ((int)$f['tag_id'] > 0) {
            $conds[] = "EXISTS (SELECT 1 FROM tag_links tl WHERE tl.ref_type = 'place' AND tl.ref_id = p.id AND tl.tag_id = ?)";
            $params[] = (int)$f['tag_id'];
        }
        if ($f['source'] !== '') {
            if (!$sourceIds) {
                $conds[] = '1=0';
            } else {
                $in1 = search_in_clause($sourceIds, $params);
                $conds[] = "p.id IN (SELECT pc.place_id FROM place_citations pc JOIN citations c ON c.id = pc.citation_id WHERE c.source_id IN ($in1))";
            }
        }
    } elseif ($type === 'sources') {
        $select = 's.id, s.gramps_id, s.title, s.author, s.publication';
        $from = 'FROM sources s';
        if ($q !== '') {
            $ft = search_fulltext_query($q);
            if ($ft !== null) {
                $conds[] = 'MATCH(s.title, s.author, s.publication, s.gramps_id, s.call_number, s.abbrev, s.medium) AGAINST (? IN BOOLEAN MODE)';
                $params[] = $ft;
            } else {
                [$c1, $p1] = search_like_cond(['s.title', 's.author', 's.publication', 's.gramps_id', 's.call_number', 's.abbrev', 's.medium'], $q);
                $conds[] = $c1;
                $params = array_merge($params, $p1);
            }
        }
        if ($f['place'] !== '') {
            $supported = false;
            $conds[] = '1=0';
        }
        if ($f['year_from'] !== null || $f['year_to'] !== null) {
            $supported = false;
            $conds[] = '1=0';
        }
        if ((int)$f['tag_id'] > 0) {
            $conds[] = "EXISTS (SELECT 1 FROM tag_links tl WHERE tl.ref_type = 'source' AND tl.ref_id = s.id AND tl.tag_id = ?)";
            $params[] = (int)$f['tag_id'];
        }
        if ($f['source'] !== '') {
            if (!$sourceIds) {
                $conds[] = '1=0';
            } else {
                $in = search_in_clause($sourceIds, $params);
                $conds[] = "s.id IN ($in)";
            }
        }
    } elseif ($type === 'citations') {
        $select = 'c.id, c.gramps_id, c.page, c.text, c.date_val,
            (SELECT s.title FROM sources s WHERE s.id = c.source_id) AS source_title';
        $from = 'FROM citations c';
        if ($q !== '') {
            $ft = search_fulltext_query($q);
            if ($ft !== null) {
                $conds[] = "(MATCH(c.page, c.text, c.gramps_id, c.date_raw) AGAINST (? IN BOOLEAN MODE)
                    OR c.source_id IN (SELECT s.id FROM sources s WHERE MATCH(s.title, s.author, s.publication, s.gramps_id, s.call_number, s.abbrev, s.medium) AGAINST (? IN BOOLEAN MODE)))";
                $params[] = $ft;
                $params[] = $ft;
            } else {
                [$c1, $p1] = search_like_cond(['c.page', 'c.text', 'c.gramps_id', 'c.date_raw'], $q);
                [$c2, $p2] = search_like_cond(['s.title', 's.author', 's.gramps_id'], $q);
                $conds[] = "(($c1) OR EXISTS (SELECT 1 FROM sources s WHERE s.id = c.source_id AND $c2))";
                $params = array_merge($params, $p1, $p2);
            }
        }
        if ($f['place'] !== '') {
            if (!$placeIds) {
                $conds[] = '1=0';
            } else {
                $in = search_in_clause($placeIds, $params);
                $conds[] = "c.event_id IN (SELECT e.id FROM events e WHERE e.place_id IN ($in))";
            }
        }
        if ($f['year_from'] !== null || $f['year_to'] !== null) {
            $yc = search_year_condition(['c.date_val'], $f['year_from'], $f['year_to'], $params);
            if ($yc !== '') $conds[] = $yc;
        }
        if ((int)$f['tag_id'] > 0) {
            $conds[] = "EXISTS (SELECT 1 FROM tag_links tl WHERE tl.ref_type = 'citation' AND tl.ref_id = c.id AND tl.tag_id = ?)";
            $params[] = (int)$f['tag_id'];
        }
        if ($f['source'] !== '') {
            if (!$sourceIds) {
                $conds[] = '1=0';
            } else {
                $in = search_in_clause($sourceIds, $params);
                $conds[] = "c.source_id IN ($in)";
            }
        }
    } elseif ($type === 'repositories') {
        $select = 'r.id, r.gramps_id, r.name, r.repo_type, r.addr_city, r.addr_street';
        $from = 'FROM repositories r';
        if ($q !== '') {
            [$c1, $p1] = search_like_cond(['r.name', 'r.gramps_id', 'r.repo_type', 'r.addr_city', 'r.addr_street', 'r.addr_county', 'r.addr_state', 'r.addr_country', 'r.addr_postal', 'r.addr_phone'], $q);
            $conds[] = $c1;
            $params = array_merge($params, $p1);
        }
        if ($f['place'] !== '') {
            $supported = false;
            $conds[] = '1=0';
        }
        if ($f['year_from'] !== null || $f['year_to'] !== null) {
            $supported = false;
            $conds[] = '1=0';
        }
        if ((int)$f['tag_id'] > 0) {
            $conds[] = "EXISTS (SELECT 1 FROM tag_links tl WHERE tl.ref_type = 'repository' AND tl.ref_id = r.id AND tl.tag_id = ?)";
            $params[] = (int)$f['tag_id'];
        }
        if ($f['source'] !== '') {
            if (!$sourceIds) {
                $conds[] = '1=0';
            } else {
                $in1 = search_in_clause($sourceIds, $params);
                $in2 = search_in_clause($sourceIds, $params);
                $conds[] = "(r.id IN (SELECT s.repository_id FROM sources s WHERE s.repository_id IS NOT NULL AND s.id IN ($in1))
                    OR r.id IN (SELECT sr.repo_id FROM source_repositories sr WHERE sr.source_id IN ($in2)))";
            }
        }
    } elseif ($type === 'notes') {
        $select = 'n.id, n.gramps_id, n.note_type, n.text';
        $from = 'FROM notes n';
        if ($q !== '') {
            $ft = search_fulltext_query($q);
            if ($ft !== null) {
                $conds[] = 'MATCH(n.text, n.gramps_id, n.note_type) AGAINST (? IN BOOLEAN MODE)';
                $params[] = $ft;
            } else {
                [$c1, $p1] = search_like_cond(['n.text', 'n.gramps_id', 'n.note_type'], $q);
                $conds[] = $c1;
                $params = array_merge($params, $p1);
            }
        }
        if ($f['place'] !== '') {
            $supported = false;
            $conds[] = '1=0';
        }
        if ($f['year_from'] !== null || $f['year_to'] !== null) {
            $supported = false;
            $conds[] = '1=0';
        }
        if ((int)$f['tag_id'] > 0) {
            $conds[] = "EXISTS (SELECT 1 FROM tag_links tl WHERE tl.ref_type = 'note' AND tl.ref_id = n.id AND tl.tag_id = ?)";
            $params[] = (int)$f['tag_id'];
        }
        if ($f['source'] !== '') {
            if (!$sourceIds) {
                $conds[] = '1=0';
            } else {
                $in = search_in_clause($sourceIds, $params);
                $conds[] = "n.id IN (SELECT nl.note_id FROM note_links nl WHERE nl.ref_type = 'source' AND nl.ref_id IN ($in))";
            }
        }
    } elseif ($type === 'media') {
        $select = 'm.id, m.gramps_id, m.title, m.description, m.file_name, m.date_val, m.ocr_text';
        $from = 'FROM media m';
        if ($q !== '') {
            $ft = search_fulltext_query($q);
            if ($ft !== null) {
                $conds[] = 'MATCH(m.title, m.description, m.file_name, m.gramps_id, m.ocr_text) AGAINST (? IN BOOLEAN MODE)';
                $params[] = $ft;
            } else {
                [$c1, $p1] = search_like_cond(['m.title', 'm.description', 'm.file_name', 'm.gramps_id', 'm.ocr_text'], $q);
                $conds[] = $c1;
                $params = array_merge($params, $p1);
            }
        }
        if ($f['place'] !== '') {
            $supported = false;
            $conds[] = '1=0';
        }
        if ($f['year_from'] !== null || $f['year_to'] !== null) {
            $yc = search_year_condition(['m.date_val'], $f['year_from'], $f['year_to'], $params);
            if ($yc !== '') $conds[] = $yc;
        }
        if ((int)$f['tag_id'] > 0) {
            $conds[] = "EXISTS (SELECT 1 FROM tag_links tl WHERE tl.ref_type = 'media' AND tl.ref_id = m.id AND tl.tag_id = ?)";
            $params[] = (int)$f['tag_id'];
        }
        if ($f['source'] !== '') {
            if (!$sourceIds) {
                $conds[] = '1=0';
            } else {
                $in = search_in_clause($sourceIds, $params);
                $conds[] = "m.id IN (SELECT c.media_id FROM citations c WHERE c.media_id IS NOT NULL AND c.source_id IN ($in))";
            }
        }
    } else {
        return ['select' => '', 'from' => '', 'conditions' => [], 'params' => [], 'supported' => false];
    }

    // DSGVO: Gäste und öffentliche Lese-Links sehen keine lebenden Personen
    // und keine Objekte, die mit ihnen verknuepft sind.
    if (is_privacy_restricted()) {
        if ($type === 'people') {
            $conds[] = 'NOT ' . privacy_living_sql('p');
        } elseif ($type === 'families') {
            $conds[] = privacy_partner_condition_sql('f.husband_id', 'f.wife_id');
        } elseif ($type === 'events') {
            $conds[] = privacy_event_condition_sql('e.id');
        } elseif ($type === 'citations') {
            $conds[] = privacy_citation_condition_sql('c.person_id', 'c.event_id');
        } elseif ($type === 'notes') {
            $conds[] = privacy_note_condition_sql('n.id', 'n.person_id');
        } elseif ($type === 'media') {
            $conds[] = privacy_media_condition_sql('m.id', 'm.person_id');
        }
    }

    return [
        'select' => $select,
        'from' => $from,
        'conditions' => $conds,
        'params' => $params,
        'supported' => $supported,
    ];
}

/** Ein Suchergebnis-Array fuer die Anzeige aufbereiten. */
function search_format_item(string $type, array $row): array
{
    $id = (int)$row['id'];
    $gid = (string)($row['gramps_id'] ?? '');
    $base = ['id' => $id, 'gramps_id' => $gid, 'type' => $type];
    switch ($type) {
        case 'people':
            $name = trim(((string)($row['prefix'] ?? '')) . ' ' . ((string)($row['given_name'] ?? '')) . ' ' . ((string)($row['surname'] ?? '')));
            $meta = [];
            if (!empty($row['birth_date'])) $meta[] = L('col.birth') . ': ' . fmt_date((string)$row['birth_date']);
            if (!empty($row['death_date'])) $meta[] = L('col.death') . ': ' . fmt_date((string)$row['death_date']);
            $base['url'] = 'person.php?id=' . $id;
            $base['title'] = $name !== '' ? $name : $gid;
            $base['meta'] = implode(' · ', $meta);
            break;
        case 'families':
            $h = trim((string)($row['husband_name'] ?? ''));
            $w = trim((string)($row['wife_name'] ?? ''));
            $name = trim(($h !== '' ? $h : '–') . ' & ' . ($w !== '' ? $w : '–'));
            $meta = [];
            if (!empty($row['marriage_date'])) $meta[] = L('col.marriage') . ': ' . fmt_date((string)$row['marriage_date']);
            if (!empty($row['marriage_place'])) $meta[] = (string)$row['marriage_place'];
            $base['url'] = 'family.php?id=' . $id;
            $base['title'] = $name;
            $base['meta'] = implode(' · ', $meta);
            break;
        case 'events':
            $et = (string)($row['event_type'] ?? '');
            $desc = trim((string)($row['description'] ?? ''));
            $base['url'] = 'event.php?id=' . $id;
            $base['title'] = $et . ($desc !== '' ? ' – ' . $desc : '');
            $meta = [];
            if (!empty($row['date_val'])) $meta[] = fmt_date((string)$row['date_val']);
            elseif (!empty($row['date_raw'])) $meta[] = (string)$row['date_raw'];
            if (!empty($row['place_name'])) $meta[] = (string)$row['place_name'];
            $base['meta'] = implode(' · ', $meta);
            break;
        case 'places':
            $base['url'] = 'place.php?id=' . $id;
            $base['title'] = (string)($row['name'] ?? $gid);
            $meta = [];
            if (!empty($row['place_type'])) $meta[] = (string)$row['place_type'];
            if (!empty($row['loc_city'])) $meta[] = (string)$row['loc_city'];
            if (!empty($row['loc_country'])) $meta[] = (string)$row['loc_country'];
            $base['meta'] = implode(' · ', $meta);
            break;
        case 'sources':
            $base['url'] = 'source.php?id=' . $id;
            $base['title'] = (string)($row['title'] ?? $gid);
            $meta = [];
            if (!empty($row['author'])) $meta[] = (string)$row['author'];
            if (!empty($row['publication'])) $meta[] = (string)$row['publication'];
            $base['meta'] = implode(' · ', $meta);
            break;
        case 'citations':
            $base['url'] = 'citation.php?id=' . $id;
            $srcTitle = trim((string)($row['source_title'] ?? ''));
            $page = trim((string)($row['page'] ?? ''));
            $base['title'] = ($srcTitle !== '' ? $srcTitle : $gid) . ($page !== '' ? ' – ' . $page : '');
            $meta = [];
            if (!empty($row['date_val'])) $meta[] = fmt_date((string)$row['date_val']);
            if (!empty($row['text'])) $meta[] = mb_strimwidth((string)$row['text'], 0, 80, '…');
            $base['meta'] = implode(' · ', $meta);
            break;
        case 'repositories':
            $base['url'] = 'repository.php?id=' . $id;
            $base['title'] = (string)($row['name'] ?? $gid);
            $meta = [];
            if (!empty($row['repo_type'])) $meta[] = (string)$row['repo_type'];
            if (!empty($row['addr_city'])) $meta[] = (string)$row['addr_city'];
            $base['meta'] = implode(' · ', $meta);
            break;
        case 'notes':
            $txt = trim(preg_replace('/\s+/u', ' ', (string)($row['text'] ?? '')));
            $base['url'] = 'note.php?id=' . $id;
            $base['title'] = $txt !== '' ? mb_strimwidth($txt, 0, 100, '…') : $gid;
            $meta = [];
            if (!empty($row['note_type'])) $meta[] = (string)$row['note_type'];
            $base['meta'] = implode(' · ', $meta);
            break;
        case 'media':
            $base['url'] = 'media.php?id=' . $id;
            $base['title'] = (string)(($row['title'] ?? '') !== '' ? $row['title'] : ($row['file_name'] ?? $gid));
            $meta = [];
            if (!empty($row['file_name'])) $meta[] = (string)$row['file_name'];
            if (!empty($row['date_val'])) $meta[] = fmt_date((string)$row['date_val']);
            $ocr = trim((string)preg_replace('/\s+/u', ' ', (string)($row['ocr_text'] ?? '')));
            if ($ocr !== '') {
                $meta[] = L('ocr.search_snippet') . ': ' . mb_strimwidth($ocr, 0, 70, '…');
            }
            $base['meta'] = implode(' · ', $meta);
            break;
    }
    return $base;
}

/**
 * Suche ausfuehren.
 * $perType: Treffer pro Typ; $page: Seitennummer (nur bei konkretem Typ relevant).
 * Rueckgabe: ['groups' => [ [type,label,items,count] ], 'total' => int, 'page' => int, 'pageCount' => int]
 */
function search_run(PDO $pdo, array $filters, int $perType = 10, int $page = 1, bool $withCounts = false): array
{
    $out = ['groups' => [], 'total' => 0, 'page' => max(1, $page), 'pageCount' => 1, 'type' => $filters['type']];
    if (!search_has_criteria($filters)) {
        return $out;
    }
    // Indizes/Tabellen sicherstellen (z. B. fuer CLI/Benchmark oder Altinstallationen)
    search_ensure_schema($pdo);
    $placeIds  = $filters['place'] !== '' ? search_resolve_place_ids($pdo, $filters['place']) : [];
    $sourceIds = $filters['source'] !== '' ? search_resolve_source_ids($pdo, $filters['source']) : [];
    $types = $filters['type'] === 'all' ? search_type_keys() : [$filters['type']];
    if (in_array('media', $types, true)) {
        require_once __DIR__ . '/ocr_lib.php';
        media_ensure_ocr_schema($pdo);
    }
    $perType = max(1, min(100, $perType));
    $page = max(1, $page);
    $total = 0;
    $pageCount = 1;

    foreach ($types as $type) {
        $qinfo = search_build_type_query($type, $filters, $placeIds, $sourceIds);
        if (!$qinfo['supported'] && $filters['type'] === 'all') {
            continue;
        }
        $where = $qinfo['conditions'] ? (' WHERE ' . implode(' AND ', $qinfo['conditions'])) : '';
        $count = null;
        if ($withCounts) {
            if (!$qinfo['supported']) {
                $count = 0;
            } else {
                $st = $pdo->prepare('SELECT COUNT(*) ' . $qinfo['from'] . $where);
                $st->execute($qinfo['params']);
                $count = (int)$st->fetchColumn();
            }
        }
        $isSelected = $filters['type'] !== 'all';
        if ($isSelected && $count !== null) {
            $pageCount = max(1, (int)ceil($count / $perType));
            if ($page > $pageCount) {
                $page = $pageCount;
                $out['page'] = $page;
            }
        }
        if ($isSelected && $count === 0) {
            $out['groups'][] = ['type' => $type, 'label' => search_type_label($type), 'items' => [], 'count' => 0, 'supported' => $qinfo['supported']];
            continue;
        }
        if (!$isSelected && $count === 0) {
            // Gesamtansicht blendet leere Gruppen ohnehin aus -> zweite Query sparen
            continue;
        }
        if (!$qinfo['supported']) {
            if ($isSelected) {
                $out['groups'][] = ['type' => $type, 'label' => search_type_label($type), 'items' => [], 'count' => 0, 'supported' => false];
            }
            continue;
        }
        $sql = 'SELECT ' . $qinfo['select'] . ' ' . $qinfo['from'] . $where
             . ' LIMIT ' . (int)$perType . ' OFFSET ' . (int)(($page - 1) * $perType);
        $st = $pdo->prepare($sql);
        $st->execute($qinfo['params']);
        $items = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $items[] = search_format_item($type, $row);
        }
        if ($filters['type'] === 'all' && $count === null) {
            // Fuer die Gesamtansicht zaehlen wir nicht extra; Trefferzahl = angezeigte Treffer
            $count = count($items);
        }
        $total += (int)($count ?? count($items));
        if ($items || $isSelected) {
            $out['groups'][] = [
                'type' => $type, 'label' => search_type_label($type),
                'items' => $items, 'count' => (int)($count ?? count($items)),
                'supported' => true,
            ];
        }
    }
    if ($filters['type'] === 'all') {
        $out['total'] = $total;
        $out['pageCount'] = 1;
    } else {
        $out['total'] = $total;
        $out['pageCount'] = $pageCount;
    }
    return $out;
}
