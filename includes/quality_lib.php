<?php
/**
 * Datenqualitaetszentrum: Pruefungen fuer fehlende/unplausible Daten,
 * Orte ohne Koordinaten, Personen ohne Quelle, verwaiste Verknuepfungen,
 * Selbstbeziehungen, Dubletten nach Kategorie und inkonsistente
 * abgeleitete Tabellen.
 */

/** Existiert eine Tabelle in der aktuellen Datenbank? */
function quality_table_exists(PDO $pdo, string $table): bool
{
    if (function_exists('derived_table_exists')) {
        return derived_table_exists($pdo, $table);
    }
    static $cache = [];
    $key = spl_object_id($pdo) . ':' . $table;
    if (!array_key_exists($key, $cache)) {
        try {
            $st = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?'
            );
            $st->execute([$table]);
            $cache[$key] = ((int)$st->fetchColumn()) > 0;
        } catch (Throwable $e) {
            $cache[$key] = false;
        }
    }
    return $cache[$key];
}

/**
 * Verwaiste Werte in mehreren Fremdschluessel-Spalten einer Link-Tabelle
 * je Spalte ueber NOT EXISTS zaehlen (nutzt vorhandene Indizes).
 * Rueckgabe: [spalte => ['count'=>int, 'sample'=>mixed]].
 */
function quality_link_column_orphans(PDO $pdo, string $table, array $colTargets): array
{
    if (!preg_match('/^[A-Za-z0-9_]+$/', $table) || !quality_table_exists($pdo, $table)) {
        return [];
    }
    $out = [];
    foreach ($colTargets as $col => $target) {
        $col = (string)$col;
        $target = (string)$target;
        if (!preg_match('/^[A-Za-z0-9_]+$/', $col) || !preg_match('/^[A-Za-z0-9_]+$/', $target)
            || !quality_table_exists($pdo, $target)) {
            continue;
        }
        try {
            $sql = 'SELECT COUNT(*) AS cnt, MIN(l.`' . $col . '`) AS sample'
                . ' FROM `' . $table . '` l'
                . ' WHERE l.`' . $col . '` IS NOT NULL'
                . ' AND NOT EXISTS (SELECT 1 FROM `' . $target . '` t WHERE t.id = l.`' . $col . '`)';
            $r = $pdo->query($sql)->fetch(PDO::FETCH_ASSOC);
            $out[$col] = [
                'count'  => (int)($r['cnt'] ?? 0),
                'sample' => $r['sample'] ?? null,
            ];
        } catch (Throwable $e) {
            // ignorieren
        }
    }
    return $out;
}

/**
 * Schnelle Dubletten-Zaehlung fuer Personen nach Schweregrad (ein Lesezugriff
 * auf die Namensgruppen, ohne Aufbau aller Anzeige-Gruppen).
 * Rueckgabe: ['counts' => [sev => int], 'samples' => [sev => string]].
 */
function quality_people_duplicate_stats(PDO $pdo): array
{
    require_once __DIR__ . '/merge_lib.php';
    $out = [
        'counts' => ['identical' => 0, 'likely' => 0, 'possible' => 0],
        'samples' => ['identical' => '', 'likely' => '', 'possible' => ''],
    ];
    try {
        people_ensure_name_key($pdo);
        // Gleiche Schluesselbasis wie merge_find_duplicate_people_page(); die
        // Namensgruppen werden in einer Abfrage geladen und exakt nach dem
        // zurueckgegebenen Schluessel (nicht nur kollationsgleich) gebildet.
        $keys = $pdo->query(
            "SELECT name_key FROM people WHERE name_key <> '' GROUP BY name_key HAVING COUNT(*) >= 2"
        )->fetchAll(PDO::FETCH_COLUMN);
        $keySet = [];
        foreach ($keys as $k) {
            $keySet[(string)$k] = true;
        }
        if (!$keySet) {
            return $out;
        }
        $sql = "SELECT p.id, p.gramps_id, p.prefix, p.given_name, p.surname, p.sex,
                       p.birth_date, p.birth_place, p.death_date, p.death_place, p.name_key
                  FROM people p
                  JOIN (SELECT name_key FROM people
                         WHERE name_key <> ''
                         GROUP BY name_key HAVING COUNT(*) >= 2) d ON d.name_key = p.name_key";
        $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        $groups = [];
        foreach ($rows as $r) {
            $rk = (string)$r['name_key'];
            if (!isset($keySet[$rk])) {
                continue;
            }
            $groups[$rk][] = $r;
        }
        unset($rows, $keySet);
        foreach ($groups as $members) {
            if (count($members) < 2) {
                continue;
            }
            $sev = merge_people_group_severity($members);
            if (!isset($out['counts'][$sev])) {
                continue;
            }
            $out['counts'][$sev]++;
            if ($out['samples'][$sev] === '') {
                $labels = [];
                foreach (array_slice($members, 0, 3) as $m) {
                    $label = merge_label($pdo, 'people', $m);
                    if ($label !== '') {
                        $labels[] = $label;
                    }
                }
                $out['samples'][$sev] = implode(', ', $labels);
            }
        }
    } catch (Throwable $e) {
        // bei Fehlern leere Statistik -> Aufrufer arbeitet weiter
    }
    return $out;
}

/** Schnelle Dubletten-Zaehlung fuer Familien nach Schweregrad (ohne Anzeige-Items). */
function quality_family_duplicate_stats(PDO $pdo): array
{
    require_once __DIR__ . '/merge_lib.php';
    $out = [
        'counts' => ['identical' => 0, 'likely' => 0, 'possible' => 0],
        'samples' => ['identical' => '', 'likely' => '', 'possible' => ''],
    ];
    try {
        $fams = $pdo->query(
            'SELECT f.id, f.gramps_id, f.husband_id, f.wife_id, f.rel_type,
                    f.marriage_date, f.marriage_place,
                    h.given_name AS h_given, h.surname AS h_surname,
                    w.given_name AS w_given, w.surname AS w_surname
               FROM families f
               LEFT JOIN people h ON h.id = f.husband_id
               LEFT JOIN people w ON w.id = f.wife_id
               ORDER BY f.id'
        )->fetchAll(PDO::FETCH_ASSOC);
        $children = [];
        $chRows = $pdo->query(
            'SELECT fc.family_id, p.given_name, p.surname
               FROM family_children fc
               JOIN people p ON p.id = fc.child_id
               ORDER BY fc.family_id, fc.child_id'
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($chRows as $cr) {
            $children[(int)$cr['family_id']][] = merge_norm_text((string)$cr['given_name'] . ' ' . (string)$cr['surname']);
        }
        $byKey = [];
        foreach ($fams as $f) {
            $hn = merge_norm_text((string)($f['h_given'] ?? '') . ' ' . (string)($f['h_surname'] ?? ''));
            $wn = merge_norm_text((string)($f['w_given'] ?? '') . ' ' . (string)($f['w_surname'] ?? ''));
            $pair = [$hn, $wn];
            sort($pair);
            $pairKey = trim($pair[0] . ' & ' . $pair[1]);
            $childNames = $children[(int)$f['id']] ?? [];
            sort($childNames);
            $childKey = implode('|', $childNames);
            if ($pairKey !== '' && $pairKey !== '&') {
                $key = 'p:' . $pairKey;
            } elseif ($childKey !== '') {
                $key = 'c:' . $childKey;
            } else {
                continue;
            }
            $f['_children'] = $childNames;
            $byKey[$key][] = $f;
        }
        unset($fams, $chRows);
        foreach ($byKey as $members) {
            if (count($members) < 2) {
                continue;
            }
            $pairs = [];
            $childSets = [];
            $marriageDates = [];
            $marriagePlaces = [];
            foreach ($members as $m) {
                $hn = merge_norm_text((string)($m['h_given'] ?? '') . ' ' . (string)($m['h_surname'] ?? ''));
                $wn = merge_norm_text((string)($m['w_given'] ?? '') . ' ' . (string)($m['w_surname'] ?? ''));
                $pair = [$hn, $wn];
                sort($pair);
                $pairs[] = implode(' & ', $pair);
                $childSets[] = implode('|', $m['_children']);
                if (!empty($m['marriage_date'])) {
                    $marriageDates[] = (string)$m['marriage_date'];
                }
                if (!empty($m['marriage_place'])) {
                    $marriagePlaces[] = merge_norm_text((string)$m['marriage_place']);
                }
            }
            $samePair = count(array_unique($pairs)) === 1;
            $sameChildren = count(array_unique($childSets)) === 1;
            if ($samePair && $sameChildren
                && (!$marriageDates || count(array_unique($marriageDates)) === 1)
                && (!$marriagePlaces || count(array_unique($marriagePlaces)) === 1)) {
                $sev = 'identical';
            } elseif ($samePair || ($sameChildren && $childSets[0] !== '')) {
                $sev = 'likely';
            } else {
                $sev = 'possible';
            }
            $out['counts'][$sev]++;
            if ($out['samples'][$sev] === '') {
                $labels = [];
                foreach (array_slice($members, 0, 3) as $m) {
                    $label = merge_label($pdo, 'families', $m);
                    if ($label !== '') {
                        $labels[] = $label;
                    }
                }
                $out['samples'][$sev] = implode(', ', $labels);
            }
        }
    } catch (Throwable $e) {
        // ignorieren
    }
    return $out;
}

/** Gemeinsame ref_type-/obj_type-Zuordnung fuer Verknuepfungspruefungen. */
function quality_ref_map(): array
{
    $map = derived_ref_tables();
    return array_merge($map, [
        'people' => 'people', 'families' => 'families', 'events' => 'events',
        'places' => 'places', 'sources' => 'sources', 'citations' => 'citations',
        'repositories' => 'repositories', 'notes' => 'notes', 'name' => 'person_names',
    ]);
}

/** Link-Tabellen mit Fremdschluessel-Spalten und ihren Zieltabellen. */
function quality_orphan_link_columns(): array
{
    return [
        'person_citations'     => ['person_id' => 'people', 'citation_id' => 'citations'],
        'event_citations'      => ['event_id' => 'events', 'citation_id' => 'citations'],
        'family_citations'     => ['family_id' => 'families', 'citation_id' => 'citations'],
        'place_citations'      => ['place_id' => 'places', 'citation_id' => 'citations'],
        'name_citations'       => ['name_id' => 'person_names', 'citation_id' => 'citations'],
        'childref_citations'   => ['family_id' => 'families', 'child_id' => 'people', 'citation_id' => 'citations'],
        'family_children'      => ['family_id' => 'families', 'child_id' => 'people'],
        'person_associations'  => ['person_id' => 'people', 'other_id' => 'people'],
    ];
}

/** Detailansicht verwaister Verknuepfungen einer Gruppe (Tabelle + Art/Spalte). */
function quality_orphan_detail(PDO $pdo, string $table, string $ref, int $page = 1, int $perPage = 100): array
{
    require_once __DIR__ . '/derived_lib.php';
    $page = max(1, $page);
    $perPage = max(1, min(500, $perPage));
    $out = [
        'ok' => false, 'table' => $table, 'ref' => $ref, 'count' => 0, 'rows' => [],
        'columns' => [], 'page' => 1, 'page_count' => 1, 'per_page' => $perPage,
        'error' => L('quality.orphan_detail_invalid'),
    ];
    if (!preg_match('/^[A-Za-z0-9_]+$/', $table) || $ref === '' || !quality_table_exists($pdo, $table)) {
        return $out;
    }
    $refMap = quality_ref_map();
    $cond = '';
    $params = [];
    $order = '';
    if (in_array($table, ['tag_links', 'note_links'], true)) {
        if (!isset($refMap[$ref]) || !quality_table_exists($pdo, $refMap[$ref])) {
            return $out;
        }
        $target = $refMap[$ref];
        $cond = 'l.ref_type = ? AND NOT EXISTS (SELECT 1 FROM `' . $target . '` t WHERE t.id = l.ref_id)';
        $params = [$ref];
        $order = $table === 'tag_links' ? 'l.tag_id, l.ref_id' : 'l.note_id, l.ref_id';
    } elseif ($table === 'object_objrefs') {
        if ($ref === 'media') {
            $cond = 'l.media_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM media m WHERE m.id = l.media_id)';
            $order = 'l.id';
        } else {
            if (!isset($refMap[$ref]) || !quality_table_exists($pdo, $refMap[$ref])) {
                return $out;
            }
            $target = $refMap[$ref];
            $cond = 'l.obj_type = ? AND NOT EXISTS (SELECT 1 FROM `' . $target . '` t WHERE t.id = l.obj_id)';
            $params = [$ref];
            $order = 'l.id';
        }
    } else {
        $cols = quality_orphan_link_columns();
        if (!isset($cols[$table]) || !isset($cols[$table][$ref])) {
            return $out;
        }
        $target = $cols[$table][$ref];
        if (!quality_table_exists($pdo, $target)) {
            return $out;
        }
        $cond = 'l.`' . $ref . '` IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `' . $target . '` t WHERE t.id = l.`' . $ref . '`)';
        $firstCol = (string)array_key_first($cols[$table]);
        $order = 'l.`' . $firstCol . '`';
    }
    try {
        $st = $pdo->prepare('SELECT COUNT(*) FROM `' . $table . '` l WHERE ' . $cond);
        $st->execute($params);
        $count = (int)$st->fetchColumn();
        $pageCount = max(1, (int)ceil($count / $perPage));
        if ($page > $pageCount) {
            $page = $pageCount;
        }
        $offset = ($page - 1) * $perPage;
        $sql = 'SELECT l.* FROM `' . $table . '` l WHERE ' . $cond . ' ORDER BY ' . $order
            . ' LIMIT ' . $perPage . ' OFFSET ' . $offset;
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $out['ok'] = true;
        $out['count'] = $count;
        $out['rows'] = $rows;
        $out['columns'] = $rows ? array_map('strval', array_keys($rows[0])) : [];
        $out['page'] = $page;
        $out['page_count'] = $pageCount;
        $out['error'] = '';
    } catch (Throwable $e) {
        $out['error'] = L('quality.orphan_detail_invalid');
    }
    return $out;
}

function quality_checks(PDO $pdo, int $limit = 100): array
{
    $checks = [];
    $limit = max(1, $limit);
    require_once __DIR__ . '/derived_lib.php';
    $add = static function (string $key, string $labelKey, string $descKey, int $count, array $items, string $sev = 'warn') use (&$checks): void {
        $checks[$key] = [
            'key' => $key, 'label_key' => $labelKey, 'desc_key' => $descKey,
            'count' => $count, 'items' => $items, 'severity' => $sev,
        ];
    };
    $personName = static function (array $r): string {
        $name = trim((string)($r['prefix'] ?? '') . ' ' . (string)($r['given_name'] ?? '') . ' ' . (string)($r['surname'] ?? ''));
        return $name !== '' ? $name : (string)($r['gramps_id'] ?? '');
    };

    // 1) Personen ohne Geburtsdatum
    try {
        $count = (int)$pdo->query("SELECT COUNT(*) FROM people WHERE birth_date IS NULL AND (birth_date_raw IS NULL OR birth_date_raw = '')")->fetchColumn();
        $items = [];
        if ($count > 0) {
            $rows = $pdo->query(
                "SELECT id, gramps_id, prefix, given_name, surname FROM people
                  WHERE birth_date IS NULL AND (birth_date_raw IS NULL OR birth_date_raw = '')
                  ORDER BY surname, given_name, id LIMIT " . $limit
            )->fetchAll();
            foreach ($rows as $r) {
                $items[] = [
                    'gramps_id' => (string)$r['gramps_id'],
                    'title' => $personName($r),
                    'detail' => L('quality.detail_missing_birth'),
                    'url' => 'person.php?id=' . (int)$r['id'],
                    'edit' => 'edit.php?type=people&id=' . (int)$r['id'],
                ];
            }
        }
        $add('people_no_birth', 'quality.check_no_birth', 'quality.check_no_birth_desc', $count, $items, $count > 0 ? 'warn' : 'ok');
    } catch (Throwable $e) {
    }

    // 2) Personen mit unplausiblem Alter ohne Sterbedatum (>120 Jahre)
    try {
        $count = (int)$pdo->query("SELECT COUNT(*) FROM people WHERE death_date IS NULL AND birth_date IS NOT NULL AND birth_date < DATE_SUB(CURDATE(), INTERVAL 120 YEAR)")->fetchColumn();
        $items = [];
        if ($count > 0) {
            $rows = $pdo->query(
                "SELECT id, gramps_id, prefix, given_name, surname, birth_date FROM people
                  WHERE death_date IS NULL AND birth_date IS NOT NULL AND birth_date < DATE_SUB(CURDATE(), INTERVAL 120 YEAR)
                  ORDER BY birth_date, id LIMIT " . $limit
            )->fetchAll();
            foreach ($rows as $r) {
                $items[] = [
                    'gramps_id' => (string)$r['gramps_id'],
                    'title' => $personName($r),
                    'detail' => L('col.birth') . ': ' . fmt_date((string)$r['birth_date']),
                    'url' => 'person.php?id=' . (int)$r['id'],
                    'edit' => 'edit.php?type=people&id=' . (int)$r['id'],
                ];
            }
        }
        $add('people_old_no_death', 'quality.check_old_no_death', 'quality.check_old_no_death_desc', $count, $items, $count > 0 ? 'warn' : 'ok');
    } catch (Throwable $e) {
    }

    // 3) Unplausible Daten: Sterbedatum vor Geburtsdatum
    try {
        $count = (int)$pdo->query("SELECT COUNT(*) FROM people WHERE birth_date IS NOT NULL AND death_date IS NOT NULL AND death_date < birth_date")->fetchColumn();
        $items = [];
        if ($count > 0) {
            $rows = $pdo->query(
                "SELECT id, gramps_id, prefix, given_name, surname, birth_date, death_date FROM people
                  WHERE birth_date IS NOT NULL AND death_date IS NOT NULL AND death_date < birth_date
                  ORDER BY id LIMIT " . $limit
            )->fetchAll();
            foreach ($rows as $r) {
                $items[] = [
                    'gramps_id' => (string)$r['gramps_id'],
                    'title' => $personName($r),
                    'detail' => fmt_date((string)$r['birth_date']) . ' / ' . fmt_date((string)$r['death_date']),
                    'url' => 'person.php?id=' . (int)$r['id'],
                    'edit' => 'edit.php?type=people&id=' . (int)$r['id'],
                ];
            }
        }
        $add('people_death_before_birth', 'quality.check_death_before_birth', 'quality.check_death_before_birth_desc',
            $count, $items, $count > 0 ? 'bad' : 'ok');
    } catch (Throwable $e) {
    }

    // 4) Personen ohne Quelle
    try {
        $conds = ['NOT EXISTS (SELECT 1 FROM person_citations pc WHERE pc.person_id = p.id)',
                  'NOT EXISTS (SELECT 1 FROM citations c WHERE c.person_id = p.id)'];
        if (quality_table_exists($pdo, 'person_names') && quality_table_exists($pdo, 'name_citations')) {
            $conds[] = 'NOT EXISTS (SELECT 1 FROM person_names pn JOIN name_citations nc ON nc.name_id = pn.id WHERE pn.person_id = p.id)';
        }
        $where = implode(' AND ', $conds);
        $count = (int)$pdo->query('SELECT COUNT(*) FROM people p WHERE ' . $where)->fetchColumn();
        $items = [];
        if ($count > 0) {
            $rows = $pdo->query(
                'SELECT p.id, p.gramps_id, p.prefix, p.given_name, p.surname FROM people p WHERE ' . $where
                . ' ORDER BY p.surname, p.given_name, p.id LIMIT ' . $limit
            )->fetchAll();
            foreach ($rows as $r) {
                $items[] = [
                    'gramps_id' => (string)$r['gramps_id'],
                    'title' => $personName($r),
                    'detail' => L('quality.detail_no_source'),
                    'url' => 'person.php?id=' . (int)$r['id'],
                    'edit' => 'edit.php?type=people&id=' . (int)$r['id'],
                ];
            }
        }
        $add('people_no_source', 'quality.check_no_source', 'quality.check_no_source_desc', $count, $items, $count > 0 ? 'warn' : 'ok');
    } catch (Throwable $e) {
    }

    // 5) Orte ohne Koordinaten
    try {
        $count = (int)$pdo->query("SELECT COUNT(*) FROM places WHERE latitude IS NULL OR longitude IS NULL OR (latitude = 0 AND longitude = 0)")->fetchColumn();
        $items = [];
        if ($count > 0) {
            $rows = $pdo->query(
                "SELECT id, gramps_id, name, place_type FROM places
                  WHERE latitude IS NULL OR longitude IS NULL OR (latitude = 0 AND longitude = 0)
                  ORDER BY name, id LIMIT " . $limit
            )->fetchAll();
            foreach ($rows as $r) {
                $items[] = [
                    'gramps_id' => (string)$r['gramps_id'],
                    'title' => (string)$r['name'],
                    'detail' => (string)($r['place_type'] ?: '–'),
                    'url' => 'place.php?id=' . (int)$r['id'],
                    'edit' => 'edit.php?type=places&id=' . (int)$r['id'],
                ];
            }
        }
        $add('places_no_coords', 'quality.check_places_no_coords', 'quality.check_places_no_coords_desc', $count, $items, $count > 0 ? 'warn' : 'ok');
    } catch (Throwable $e) {
    }

    // 6) Medien ohne Datei / fehlende Datei
    try {
        $rows = $pdo->query("SELECT id, gramps_id, title, file_name FROM media ORDER BY id")->fetchAll();
        $items = [];
        $count = 0;
        foreach ($rows as $r) {
            $file = trim((string)($r['file_name'] ?? ''));
            if ($file === '' || !media_file_exists($r)) {
                $count++;
                if (count($items) < $limit) {
                    $items[] = [
                        'gramps_id' => (string)$r['gramps_id'],
                        'title' => (string)($r['title'] !== '' ? $r['title'] : $r['gramps_id']),
                        'detail' => $file !== '' ? $file : L('media.no_file_set'),
                        'url' => 'media.php?id=' . (int)$r['id'],
                        'edit' => 'edit.php?type=media&id=' . (int)$r['id'],
                    ];
                }
            }
        }
        $add('media_missing_files', 'quality.check_media_missing', 'quality.check_media_missing_desc', $count, $items, $count > 0 ? 'bad' : 'ok');
    } catch (Throwable $e) {
    }

    // 7) Ereignisse mit Datum in der Zukunft
    try {
        $count = (int)$pdo->query("SELECT COUNT(*) FROM events WHERE date_val IS NOT NULL AND date_val > CURDATE()")->fetchColumn();
        $items = [];
        if ($count > 0) {
            $rows = $pdo->query(
                "SELECT id, gramps_id, event_type, description, date_val FROM events
                  WHERE date_val IS NOT NULL AND date_val > CURDATE()
                  ORDER BY date_val DESC, id LIMIT " . $limit
            )->fetchAll();
            foreach ($rows as $r) {
                $items[] = [
                    'gramps_id' => (string)$r['gramps_id'],
                    'title' => (string)($r['description'] !== '' ? $r['description'] : $r['event_type']),
                    'detail' => fmt_date((string)$r['date_val']),
                    'url' => 'event.php?id=' . (int)$r['id'],
                    'edit' => 'edit.php?type=events&id=' . (int)$r['id'],
                ];
            }
        }
        $add('events_future', 'quality.check_events_future', 'quality.check_events_future_desc', $count, $items, $count > 0 ? 'warn' : 'ok');
    } catch (Throwable $e) {
    }

    // 8) Selbstbeziehungen (Familie mit identischen Partnern, Assoziation auf sich selbst)
    try {
        $count = 0;
        $items = [];
        $famRows = $pdo->query(
            "SELECT f.id, f.gramps_id, f.husband_id, p.prefix, p.given_name, p.surname
               FROM families f LEFT JOIN people p ON p.id = f.husband_id
              WHERE f.husband_id IS NOT NULL AND f.husband_id = f.wife_id
              ORDER BY f.id LIMIT " . $limit
        )->fetchAll();
        $count += (int)$pdo->query(
            'SELECT COUNT(*) FROM families WHERE husband_id IS NOT NULL AND husband_id = wife_id'
        )->fetchColumn();
        foreach ($famRows as $r) {
            $items[] = [
                'gramps_id' => (string)$r['gramps_id'],
                'title' => $personName($r) . ' (' . L('type.family') . ')',
                'detail' => L('quality.detail_self_family'),
                'url' => 'family.php?id=' . (int)$r['id'],
                'edit' => 'edit.php?type=families&id=' . (int)$r['id'],
            ];
        }
        if (quality_table_exists($pdo, 'person_associations')) {
            $assocRows = $pdo->query(
                "SELECT a.person_id, a.other_id, a.assoc_type, p.gramps_id, p.prefix, p.given_name, p.surname
                   FROM person_associations a JOIN people p ON p.id = a.person_id
                  WHERE a.person_id = a.other_id
                  ORDER BY a.person_id LIMIT " . $limit
            )->fetchAll();
            $count += (int)$pdo->query('SELECT COUNT(*) FROM person_associations WHERE person_id = other_id')->fetchColumn();
            foreach ($assocRows as $r) {
                $items[] = [
                    'gramps_id' => (string)$r['gramps_id'],
                    'title' => $personName($r) . ' (' . (string)$r['assoc_type'] . ')',
                    'detail' => L('quality.detail_self_association'),
                    'url' => 'person.php?id=' . (int)$r['person_id'],
                    'edit' => 'edit.php?type=people&id=' . (int)$r['person_id'],
                ];
            }
        }
        $items = array_slice($items, 0, $limit);
        $add('self_relations', 'quality.check_self_relations', 'quality.check_self_relations_desc',
            $count, $items, $count > 0 ? 'bad' : 'ok');
    } catch (Throwable $e) {
    }

    // 9) Verwaiste Verknuepfungen (effizient: eine Abfrage je Link-Tabelle)
    try {
        $orphanCount = 0;
        $orphanItems = [];
        $orphanAdd = static function (string $title, int $n, string $sample, string $url = '') use (&$orphanCount, &$orphanItems, $limit): void {
            if ($n <= 0) {
                return;
            }
            $orphanCount += $n;
            if (count($orphanItems) < $limit) {
                $orphanItems[] = [
                    'gramps_id' => '',
                    'title' => $title,
                    'detail' => L('quality.orphan_count', (string)$n, $sample),
                    'url' => $url,
                    'edit' => '',
                ];
            }
        };
        $refMap = quality_ref_map();
        foreach ([
            ['tag_links', 'ref_type', 'ref_id'],
            ['note_links', 'ref_type', 'ref_id'],
            ['object_objrefs', 'obj_type', 'obj_id'],
        ] as [$linkTable, $refCol, $idCol]) {
            $found = derived_link_ref_orphans($pdo, $linkTable, $refCol, $idCol, $refMap);
            foreach ($found as $rt => $info) {
                $n = (int)($info['count'] ?? 0);
                $sample = $info['sample'] !== null ? (string)$info['sample'] : '–';
                $orphanAdd(
                    L('quality.orphan_in', $linkTable, (string)$rt),
                    $n,
                    $sample,
                    'quality_orphans.php?table=' . rawurlencode($linkTable) . '&ref=' . rawurlencode((string)$rt)
                );
            }
        }
        if (quality_table_exists($pdo, 'object_objrefs')) {
            $st = $pdo->query('SELECT COUNT(*) AS cnt, MIN(o.obj_id) AS sample FROM object_objrefs o LEFT JOIN media m ON m.id = o.media_id WHERE m.id IS NULL');
            $r = $st !== false ? $st->fetch(PDO::FETCH_ASSOC) : null;
            $orphanAdd(
                L('quality.orphan_in', 'object_objrefs', 'media'),
                (int)($r['cnt'] ?? 0),
                $r['sample'] !== null && isset($r['sample']) ? (string)$r['sample'] : '–',
                'quality_orphans.php?table=object_objrefs&ref=media'
            );
        }
        foreach (quality_orphan_link_columns() as $tbl => $cols) {
            $found = quality_link_column_orphans($pdo, $tbl, $cols);
            foreach ($found as $col => $info) {
                $n = (int)($info['count'] ?? 0);
                $sample = $info['sample'] !== null ? (string)$info['sample'] : '–';
                $orphanAdd(
                    L('quality.orphan_in', $tbl, (string)$col),
                    $n,
                    $sample,
                    'quality_orphans.php?table=' . rawurlencode($tbl) . '&ref=' . rawurlencode((string)$col)
                );
            }
        }
        $add('orphan_links', 'quality.check_orphan_links', 'quality.check_orphan_links_desc',
            $orphanCount, $orphanItems, $orphanCount > 0 ? 'bad' : 'ok');
    } catch (Throwable $e) {
    }

    // 10) Dubletten nach Kategorie (identisch / wahrscheinlich / moeglich)
    //     Personen/Familien ueber schnelle Ein-Pass-Statistiken, Orte ueber
    //     die vorhandene (sehr schnelle) Orts-Dublettenlogik.
    try {
        require_once __DIR__ . '/merge_lib.php';
        $catLabels = [
            'identical' => ['quality.check_duplicates_identical', 'quality.check_duplicates_identical_desc'],
            'likely'    => ['quality.check_duplicates_likely', 'quality.check_duplicates_likely_desc'],
            'possible'  => ['quality.check_duplicates_possible', 'quality.check_duplicates_possible_desc'],
        ];
        $typeLabels = ['people' => 'quality.dup_type_people', 'families' => 'quality.dup_type_families', 'places' => 'quality.dup_type_places'];
        $dupHits = ['identical' => [], 'likely' => [], 'possible' => []];
        foreach (['people', 'families'] as $type) {
            $stats = $type === 'people'
                ? quality_people_duplicate_stats($pdo)
                : quality_family_duplicate_stats($pdo);
            foreach ($catLabels as $sev => $_lbl) {
                $n = (int)($stats['counts'][$sev] ?? 0);
                if ($n > 0) {
                    $dupHits[$sev][$type] = [
                        'count' => $n,
                        'sample' => (string)($stats['samples'][$sev] ?? ''),
                    ];
                }
            }
        }
        $places = [];
        try {
            $res = merge_duplicates_page($pdo, 'places', 0, 0, '');
            foreach ((array)($res['groups'] ?? []) as $g) {
                $sev = (string)($g['severity'] ?? '');
                if (!isset($dupHits[$sev])) {
                    continue;
                }
                if (!isset($dupHits[$sev]['places'])) {
                    $dupHits[$sev]['places'] = ['count' => 0, 'sample' => ''];
                }
                $dupHits[$sev]['places']['count']++;
                if ($dupHits[$sev]['places']['sample'] === '') {
                    $labels = [];
                    foreach ((array)($g['items'] ?? []) as $it) {
                        $label = (string)($it['label'] ?? '');
                        if ($label !== '') {
                            $labels[] = $label;
                        }
                        if (count($labels) >= 3) {
                            break;
                        }
                    }
                    $dupHits[$sev]['places']['sample'] = implode(', ', $labels);
                }
            }
            unset($res);
        } catch (Throwable $e) {
        }
        foreach ($catLabels as $cat => [$lblKey, $descKey]) {
            $total = 0;
            $items = [];
            foreach ($typeLabels as $type => $typeKey) {
                $n = (int)($dupHits[$cat][$type]['count'] ?? 0);
                if ($n <= 0) {
                    continue;
                }
                $total += $n;
                $sample = (string)($dupHits[$cat][$type]['sample'] ?? '');
                $url = 'duplicates.php?type=' . urlencode($type) . '&category=' . urlencode($cat);
                $items[] = [
                    'gramps_id' => '',
                    'title' => L($typeKey),
                    'detail' => L('quality.duplicate_groups', (string)$n) . ($sample !== '' ? ' – ' . $sample : ''),
                    'url' => $url,
                    'edit' => $url,
                ];
            }
            $add('duplicates_' . $cat, $lblKey, $descKey, $total, $items, $total > 0 ? 'warn' : 'ok');
        }
    } catch (Throwable $e) {
    }

    // 11) Inkonsistenzen der abgeleiteten Tabellen
    try {
        $audit = derived_tables_audit($pdo);
        $items = [];
        foreach ((array)($audit['counts'] ?? []) as $k => $n) {
            if ((int)$n > 0) {
                $items[] = [
                    'gramps_id' => '',
                    'title' => 'derived.' . $k,
                    'detail' => (string)$n,
                    'url' => '',
                    'edit' => '',
                ];
            }
        }
        $add('derived_issues', 'quality.check_derived', 'quality.check_derived_desc', (int)($audit['issues'] ?? 0), $items,
            !empty($audit['ok']) ? 'ok' : 'bad');
    } catch (Throwable $e) {
    }

    return $checks;
}

/** CSV-Export der Qualitaetsbefunde (optional auf einen Check begrenzt). */
function quality_export_csv(PDO $pdo, string $onlyKey = ''): string
{
    $checks = quality_checks($pdo, 5000);
    $fh = fopen('php://temp', 'w+b');
    if ($fh === false) {
        return '';
    }
    fputcsv($fh, ['check', 'gramps_id', 'title', 'detail', 'url'], ';', '"', '');
    foreach ($checks as $key => $chk) {
        if ($onlyKey !== '' && $key !== $onlyKey) {
            continue;
        }
        foreach ($chk['items'] as $it) {
            fputcsv($fh, [$key, $it['gramps_id'], $it['title'], $it['detail'], $it['url']], ';', '"', '');
        }
    }
    rewind($fh);
    $csv = (string)stream_get_contents($fh);
    fclose($fh);
    return $csv;
}

/**
 * Gecachte Qualitaetspruefung fuer die Anzeige (app_cache, Invalidierung
 * ueber app_data_revision()/app_cache_clear()). Der erste Aufruf berechnet
 * frisch, weitere Aufrufe innerhalb der TTL liefern sofort das Ergebnis.
 */
function quality_checks_cached(PDO $pdo, int $limit = 100, int $ttl = 300): array
{
    if (!function_exists('app_cache_remember') || !function_exists('app_data_revision')) {
        return quality_checks($pdo, $limit);
    }
    $limit = max(1, $limit);
    $key = 'quality:checks:v2:' . $limit . ':' . (string)app_data_revision();
    $val = app_cache_remember($key, max(30, min(3600, $ttl)), static function () use ($pdo, $limit): array {
        return quality_checks($pdo, $limit);
    });
    return is_array($val) ? $val : quality_checks($pdo, $limit);
}
