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

function quality_checks(PDO $pdo, int $limit = 100): array
{
    $checks = [];
    $limit = max(1, $limit);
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
                  ORDER BY birth_date, id LIMIT " . $limit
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

    // 9) Verwaiste Verknuepfungen
    try {
        $refMap = [
            'person' => 'people', 'people' => 'people',
            'family' => 'families', 'families' => 'families',
            'event' => 'events', 'events' => 'events',
            'place' => 'places', 'places' => 'places',
            'source' => 'sources', 'sources' => 'sources',
            'citation' => 'citations', 'citations' => 'citations',
            'repository' => 'repositories', 'repositories' => 'repositories',
            'note' => 'notes', 'notes' => 'notes',
            'media' => 'media',
        ];
        $orphanCount = 0;
        $orphanItems = [];
        $orphanLink = static function (PDO $pdo, string $linkTable, string $refCol, string $idCol) use (&$orphanCount, &$orphanItems, $refMap, $limit): void {
            if (!quality_table_exists($pdo, $linkTable)) {
                return;
            }
            $types = $pdo->query('SELECT DISTINCT `' . $refCol . '` FROM `' . $linkTable . '`')->fetchAll(PDO::FETCH_COLUMN);
            foreach ($types as $rt) {
                $rt = (string)$rt;
                if (!isset($refMap[$rt])) {
                    continue;
                }
                $table = $refMap[$rt];
                if (!quality_table_exists($pdo, $table)) {
                    continue;
                }
                $sql = 'SELECT l.`' . $idCol . '` AS ref_id, l.`' . $refCol . '` AS ref_type
                          FROM `' . $linkTable . '` l
                          LEFT JOIN `' . $table . '` t ON t.id = l.`' . $idCol . '`
                         WHERE t.id IS NULL';
                $n = (int)$pdo->query('SELECT COUNT(*) FROM (' . $sql . ') x')->fetchColumn();
                if ($n <= 0) {
                    continue;
                }
                $orphanCount += $n;
                if (count($orphanItems) < $limit) {
                    $orphanItems[] = [
                        'gramps_id' => '',
                        'title' => L('quality.orphan_in', $linkTable, $rt),
                        'detail' => L('quality.orphan_count', (string)$n, (string)(int)$pdo->query(
                            'SELECT l.`' . $idCol . '` FROM `' . $linkTable . '` l LEFT JOIN `' . $table . '` t ON t.id = l.`' . $idCol . '` WHERE t.id IS NULL LIMIT 1'
                        )->fetchColumn()),
                        'url' => '',
                        'edit' => '',
                    ];
                }
            }
        };
        $orphanLink($pdo, 'tag_links', 'ref_type', 'ref_id');
        $orphanLink($pdo, 'note_links', 'ref_type', 'ref_id');
        $orphanLink($pdo, 'object_objrefs', 'obj_type', 'obj_id');
        if (quality_table_exists($pdo, 'object_objrefs')) {
            $n = (int)$pdo->query('SELECT COUNT(*) FROM object_objrefs o LEFT JOIN media m ON m.id = o.media_id WHERE m.id IS NULL')->fetchColumn();
            if ($n > 0) {
                $orphanCount += $n;
                if (count($orphanItems) < $limit) {
                    $orphanItems[] = [
                        'gramps_id' => '', 'title' => L('quality.orphan_in', 'object_objrefs', 'media'),
                        'detail' => L('quality.orphan_count', (string)$n, '–'), 'url' => '', 'edit' => '',
                    ];
                }
            }
        }
        $linkChecks = [
            ['person_citations', ['person_id' => 'people', 'citation_id' => 'citations']],
            ['event_citations', ['event_id' => 'events', 'citation_id' => 'citations']],
            ['family_citations', ['family_id' => 'families', 'citation_id' => 'citations']],
            ['place_citations', ['place_id' => 'places', 'citation_id' => 'citations']],
            ['name_citations', ['name_id' => 'person_names', 'citation_id' => 'citations']],
            ['childref_citations', ['family_id' => 'families', 'child_id' => 'people', 'citation_id' => 'citations']],
            ['family_children', ['family_id' => 'families', 'child_id' => 'people']],
            ['person_associations', ['person_id' => 'people', 'other_id' => 'people']],
        ];
        foreach ($linkChecks as [$tbl, $cols]) {
            if (!quality_table_exists($pdo, $tbl)) {
                continue;
            }
            foreach ($cols as $col => $target) {
                if (!quality_table_exists($pdo, $target)) {
                    continue;
                }
                $sql = 'SELECT l.`' . $col . '` FROM `' . $tbl . '` l LEFT JOIN `' . $target . '` t ON t.id = l.`' . $col . '` WHERE l.`' . $col . '` IS NOT NULL AND t.id IS NULL';
                $n = (int)$pdo->query('SELECT COUNT(*) FROM (' . $sql . ') x')->fetchColumn();
                if ($n > 0) {
                    $orphanCount += $n;
                    if (count($orphanItems) < $limit) {
                        $first = $pdo->query($sql . ' LIMIT 1')->fetchColumn();
                        $orphanItems[] = [
                            'gramps_id' => '',
                            'title' => L('quality.orphan_in', $tbl, $col),
                            'detail' => L('quality.orphan_count', (string)$n, (string)$first),
                            'url' => '',
                            'edit' => '',
                        ];
                    }
                }
            }
        }
        $add('orphan_links', 'quality.check_orphan_links', 'quality.check_orphan_links_desc',
            $orphanCount, $orphanItems, $orphanCount > 0 ? 'bad' : 'ok');
    } catch (Throwable $e) {
    }

    // 10) Dubletten nach Kategorie (identisch / wahrscheinlich / moeglich)
    try {
        require_once __DIR__ . '/merge_lib.php';
        $catLabels = [
            'identical' => ['quality.check_duplicates_identical', 'quality.check_duplicates_identical_desc'],
            'likely'    => ['quality.check_duplicates_likely', 'quality.check_duplicates_likely_desc'],
            'possible'  => ['quality.check_duplicates_possible', 'quality.check_duplicates_possible_desc'],
        ];
        $typeLabels = ['people' => 'quality.dup_type_people', 'families' => 'quality.dup_type_families', 'places' => 'quality.dup_type_places'];
        foreach ($catLabels as $cat => [$lblKey, $descKey]) {
            $total = 0;
            $items = [];
            foreach ($typeLabels as $type => $typeKey) {
                try {
                    $res = merge_duplicates_page($pdo, $type, 3, 0, $cat);
                    $n = (int)($res['total'] ?? 0);
                } catch (Throwable $e) {
                    $n = 0;
                    $res = ['groups' => []];
                }
                if ($n <= 0) {
                    continue;
                }
                $total += $n;
                $sample = '';
                $groups = (array)($res['groups'] ?? []);
                if ($groups) {
                    $g = $groups[0];
                    $labels = [];
                    foreach ((array)($g['items'] ?? []) as $it) {
                        $labels[] = (string)($it['label'] ?? '');
                    }
                    $sample = ' – ' . implode(', ', array_filter($labels));
                }
                $url = 'duplicates.php?type=' . urlencode($type) . '&category=' . urlencode($cat);
                $items[] = [
                    'gramps_id' => '',
                    'title' => L($typeKey),
                    'detail' => L('quality.duplicate_groups', (string)$n) . $sample,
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
