<?php
/**
 * Dubletten-Erkennung und Merge-Assistent fuer Personen, Familien und Orte.
 *
 * Ein Merge ist transaktional und vollstaendig umkehrbar:
 *  - Das Zielobjekt wird auf die je Feld gewaehlten Werte aktualisiert.
 *  - Verknuepfungen der Quelle werden auf das Ziel umgehaengt; doppelte
 *    Verknuepfungen werden entfernt und im Operationsprotokoll gesichert.
 *  - Quelle, Ziel-Vorher/Nachher-Zustand und alle Einzeloperationen landen
 *    in `merge_log`. Ein Undo stellt alles exakt wieder her, sofern das
 *    Ziel seit dem Merge nicht veraendert wurde und die verschobenen
 *    Zeilen noch unveraendert auf das Ziel zeigen.
 */

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/crud_config.php';

/** Objekttypen, die zusammengefuehrt werden koennen. */
function merge_types(): array
{
    return [
        'people'   => ['table' => 'people',   'detail' => 'person.php',   'label' => L('type.person')],
        'families' => ['table' => 'families', 'detail' => 'family.php',   'label' => L('type.family')],
        'places'   => ['table' => 'places',   'detail' => 'place.php',    'label' => L('type.place')],
    ];
}

/** Legt die Merge-Protokolltabelle bei Bedarf an. */
function merge_ensure_schema(?PDO $pdo = null): void
{
    static $done = [];
    $pdo = $pdo ?: db();
    $key = spl_object_id($pdo);
    if (!empty($done[$key])) {
        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `merge_log` (
            `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
            `user_id` int(10) unsigned NOT NULL DEFAULT 0,
            `user_name` varchar(100) NOT NULL DEFAULT \'\',
            `object_type` varchar(20) NOT NULL,
            `target_id` int(10) unsigned NOT NULL,
            `target_gramps_id` varchar(100) NOT NULL DEFAULT \'\',
            `target_label` varchar(255) NOT NULL DEFAULT \'\',
            `source_id` int(10) unsigned NOT NULL,
            `source_gramps_id` varchar(100) NOT NULL DEFAULT \'\',
            `source_label` varchar(255) NOT NULL DEFAULT \'\',
            `target_before` mediumtext NOT NULL,
            `target_after` mediumtext NOT NULL,
            `source_row` mediumtext NOT NULL,
            `operations` longtext NOT NULL,
            `created_at` datetime NOT NULL DEFAULT current_timestamp(),
            `undone_at` datetime DEFAULT NULL,
            `undone_by` varchar(100) NOT NULL DEFAULT \'\',
            PRIMARY KEY (`id`),
            KEY `idx_merge_user` (`user_id`,`created_at`),
            KEY `idx_merge_type` (`object_type`),
            KEY `idx_merge_target` (`object_type`,`target_id`),
            KEY `idx_merge_source` (`object_type`,`source_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
    );
    people_ensure_name_key($pdo);
    $done[$key] = true;
}

/** Anzeigename des Benutzers (fuer Protokoll). */
function merge_user_name(array $user): string
{
    $name = trim((string)($user['display_name'] ?? ''));
    if ($name === '') {
        $name = trim((string)($user['username'] ?? ''));
    }
    return $name !== '' ? $name : 'System';
}

function merge_values_equal($a, $b): bool
{
    if ($a === null || $b === null) {
        return $a === $b;
    }
    return (string)$a === (string)$b;
}

function merge_sql_ident(string $name): string
{
    if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
        throw new RuntimeException('Ungueltiger SQL-Bezeichner: ' . $name);
    }
    return '`' . $name . '`';
}

/** Spalten der Tabelle (Name => null-erlaubt) gecacht je Verbindung. */
function merge_table_cols(PDO $pdo, string $table): array
{
    static $cache = [];
    $key = spl_object_id($pdo) . "\0" . $table;
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $st = $pdo->prepare(
        'SELECT COLUMN_NAME, IS_NULLABLE FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION'
    );
    $st->execute([$table]);
    $cols = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $cols[$r['COLUMN_NAME']] = strtoupper((string)$r['IS_NULLABLE']) === 'YES';
    }
    $cache[$key] = $cols;
    return $cols;
}

function merge_table_has_col(PDO $pdo, string $table, string $col): bool
{
    $cols = merge_table_cols($pdo, $table);
    return array_key_exists($col, $cols);
}

/** Primaerschluessel-Spalten einer Tabelle. */
function merge_pk_cols(PDO $pdo, string $table): array
{
    static $cache = [];
    $key = spl_object_id($pdo) . "\0" . $table;
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $st = $pdo->prepare(
        "SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = 'PRIMARY'
          ORDER BY ORDINAL_POSITION"
    );
    $st->execute([$table]);
    $cache[$key] = array_values($st->fetchAll(PDO::FETCH_COLUMN));
    return $cache[$key];
}

/** Felddefinitionen je Typ: Spalte => Sprachschluessel (nur fachliche Felder). */
function merge_field_defs(string $type): array
{
    $defs = [
        'people' => [
            'given_name'       => 'field.given_name',
            'surname'          => 'field.surname',
            'prefix'           => 'field.prefix',
            'sex'              => 'col.sex',
            'birth_date'       => 'field.birth_date',
            'birth_date_raw'   => 'field.birth_date_raw',
            'birth_place'      => 'field.birth_place',
            'death_date'       => 'field.death_date',
            'death_date_raw'   => 'field.death_date_raw',
            'death_place'      => 'field.death_place',
            'is_main'          => 'field.is_main',
            'photo'            => 'merge.field.photo',
            'lds_ord_type'     => 'merge.field.lds_ord_type',
            'lds_ord_place_id' => 'merge.field.lds_ord_place_id',
        ],
        'families' => [
            'husband_id'         => 'field.husband_id',
            'wife_id'            => 'field.wife_id',
            'rel_type'           => 'field.rel_type',
            'marriage_date'      => 'merge.field.marriage_date',
            'marriage_date_raw'  => 'field.marriage_date_raw',
            'marriage_place'     => 'merge.field.marriage_place',
            'priv'               => 'priv.label',
        ],
        'places' => [
            'name'         => 'col.name',
            'place_type'   => 'field.place_type',
            'latitude'     => 'field.latitude',
            'longitude'    => 'field.longitude',
            'parent_id'    => 'field.parent_id',
            'title'        => 'col.title',
            'loc_street'   => 'merge.field.loc_street',
            'loc_locality' => 'merge.field.loc_locality',
            'loc_city'     => 'merge.field.loc_city',
            'loc_parish'   => 'merge.field.loc_parish',
            'loc_county'   => 'merge.field.loc_county',
            'loc_state'    => 'merge.field.loc_state',
            'loc_country'  => 'merge.field.loc_country',
            'loc_postal'   => 'merge.field.loc_postal',
            'loc_phone'    => 'merge.field.loc_phone',
        ],
    ];
    return $defs[$type] ?? [];
}

/** Verfuegbare Felder (nur tatsaechlich vorhandene Spalten). */
function merge_fields(PDO $pdo, string $type): array
{
    $types = merge_types();
    if (!isset($types[$type])) {
        return [];
    }
    $table = $types[$type]['table'];
    $cols = merge_table_cols($pdo, $table);
    $out = [];
    foreach (merge_field_defs($type) as $col => $labelKey) {
        if (array_key_exists($col, $cols)) {
            $out[$col] = L($labelKey);
        }
    }
    return $out;
}

/** Anzeige eines Feldwertes fuer die Vergleichstabelle. */
function merge_display_value(PDO $pdo, string $type, string $col, $val): string
{
    if ($val === null || $val === '') {
        return '–';
    }
    if ($col === 'sex') {
        $map = ['M' => L('common.male'), 'F' => L('common.female'), 'U' => L('common.unknown')];
        return $map[(string)$val] ?? (string)$val;
    }
    if ($col === 'is_main' || $col === 'priv') {
        return ((int)$val) ? L('common.yes') : L('common.no');
    }
    if ($col === 'husband_id' || $col === 'wife_id') {
        $st = $pdo->prepare('SELECT gramps_id, given_name, surname, prefix FROM people WHERE id = ?');
        $st->execute([(int)$val]);
        $r = $st->fetch();
        if ($r) {
            return trim($r['gramps_id'] . ' – ' . trim($r['prefix'] . ' ' . $r['given_name'] . ' ' . $r['surname']));
        }
        return '#' . (int)$val;
    }
    if ($col === 'parent_id' || $col === 'lds_ord_place_id') {
        $st = $pdo->prepare('SELECT gramps_id, name FROM places WHERE id = ?');
        $st->execute([(int)$val]);
        $r = $st->fetch();
        if ($r) {
            return trim($r['gramps_id'] . ' – ' . $r['name']);
        }
        return '#' . (int)$val;
    }
    if (in_array($col, ['birth_date', 'death_date', 'marriage_date'], true)) {
        return fmt_date((string)$val) ?: (string)$val;
    }
    if ($col === 'birth_date_raw' || $col === 'death_date_raw' || $col === 'marriage_date_raw') {
        return (string)$val;
    }
    return (string)$val;
}

/** Beschriftung eines Objekts fuer Verlauf/Protokoll. */
function merge_label(PDO $pdo, string $type, array $row): string
{
    if ($type === 'people') {
        $n = trim(($row['prefix'] ?? '') . ' ' . ($row['given_name'] ?? '') . ' ' . ($row['surname'] ?? ''));
        return $n !== '' ? $n : (string)($row['gramps_id'] ?? '');
    }
    if ($type === 'families') {
        return L('family.title', (string)($row['gramps_id'] ?? ''));
    }
    if ($type === 'places') {
        return (string)($row['name'] ?? '') ?: (string)($row['gramps_id'] ?? '');
    }
    return (string)($row['gramps_id'] ?? '');
}

/** Kurzinfo fuer die Dublettenliste. */
function merge_item_meta(string $type, array $row): string
{
    if ($type === 'people') {
        $parts = [];
        if (!empty($row['birth_date'])) {
            $parts[] = L('col.birth') . ': ' . fmt_date((string)$row['birth_date']);
        }
        if (!empty($row['birth_place'])) {
            $parts[] = (string)$row['birth_place'];
        }
        if (!empty($row['death_date'])) {
            $parts[] = L('col.death') . ': ' . fmt_date((string)$row['death_date']);
        }
        return implode(' · ', $parts);
    }
    if ($type === 'families') {
        $parts = [];
        if (!empty($row['marriage_date'])) {
            $parts[] = L('col.marriage') . ': ' . fmt_date((string)$row['marriage_date']);
        }
        if (!empty($row['marriage_place'])) {
            $parts[] = (string)$row['marriage_place'];
        }
        return implode(' · ', $parts);
    }
    if ($type === 'places') {
        $parts = [];
        if (!empty($row['place_type'])) {
            $parts[] = (string)$row['place_type'];
        }
        if ($row['latitude'] !== null && $row['longitude'] !== null) {
            $parts[] = number_format((float)$row['latitude'], 4) . ', ' . number_format((float)$row['longitude'], 4);
        }
        return implode(' · ', $parts);
    }
    return '';
}

/**
 * Kontext fuer Personen-Dubletten: Eltern, Kinder und Ereignisse je Person
 * gebuendelt (keine N+1-Abfragen). Rueckgabe: [person_id => [parents, children, events]].
 */
function merge_people_context(PDO $pdo, array $personIds): array
{
    $ids = [];
    foreach ($personIds as $pid) {
        $pid = (int)$pid;
        if ($pid > 0) {
            $ids[$pid] = true;
        }
    }
    $ids = array_keys($ids);
    $out = [];
    foreach ($ids as $pid) {
        $out[(int)$pid] = ['parents' => [], 'children' => [], 'events' => []];
    }
    if (!$ids) {
        return $out;
    }
    $nameOf = static function (array $r): string {
        $n = trim((string)($r['prefix'] ?? '') . ' ' . (string)($r['given_name'] ?? '') . ' ' . (string)($r['surname'] ?? ''));
        return $n !== '' ? $n : (string)($r['gramps_id'] ?? '');
    };

    // Eltern (ueber family_children -> families -> husband/wife)
    try {
        foreach (array_chunk($ids, 400) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $sql = 'SELECT DISTINCT fc.child_id, p.id, p.gramps_id, p.prefix, p.given_name, p.surname
                      FROM family_children fc
                      JOIN families f ON f.id = fc.family_id
                      JOIN people p ON (p.id = f.husband_id OR p.id = f.wife_id)
                     WHERE fc.child_id IN (' . $in . ')
                     ORDER BY fc.child_id, p.surname, p.given_name, p.id';
            $st = $pdo->prepare($sql);
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $cid = (int)$r['child_id'];
                if (!isset($out[$cid])) {
                    continue;
                }
                $pid = (int)$r['id'];
                if (!isset($out[$cid]['parents'][$pid])) {
                    $out[$cid]['parents'][$pid] = [
                        'id' => $pid, 'gramps_id' => (string)$r['gramps_id'],
                        'name' => $nameOf($r), 'url' => 'person.php?id=' . $pid,
                    ];
                }
            }
        }
        foreach ($out as $pid => $ctx) {
            $out[$pid]['parents'] = array_values($ctx['parents']);
        }
    } catch (Throwable $e) {
    }

    // Kinder (ueber families.husband_id/wife_id -> family_children -> child)
    try {
        $idSet = array_fill_keys($ids, true);
        $families = [];
        foreach (array_chunk($ids, 400) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $st = $pdo->prepare(
                'SELECT id, husband_id, wife_id FROM families
                  WHERE husband_id IN (' . $in . ') OR wife_id IN (' . $in . ')'
            );
            $st->execute(array_merge($chunk, $chunk));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $f) {
                $families[(int)$f['id']] = [(int)$f['husband_id'], (int)$f['wife_id']];
            }
        }
        if ($families) {
            $famIds = array_keys($families);
            foreach (array_chunk($famIds, 400) as $chunk) {
                $in = implode(',', array_fill(0, count($chunk), '?'));
                $st = $pdo->prepare(
                    'SELECT fc.family_id, p.id, p.gramps_id, p.prefix, p.given_name, p.surname
                       FROM family_children fc
                       JOIN people p ON p.id = fc.child_id
                      WHERE fc.family_id IN (' . $in . ')
                      ORDER BY fc.family_id, p.birth_date IS NULL, p.birth_date, p.surname, p.given_name, p.id'
                );
                $st->execute($chunk);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $fid = (int)$r['family_id'];
                    $childId = (int)$r['id'];
                    foreach ((array)($families[$fid] ?? []) as $parentId) {
                        if ($parentId <= 0 || !isset($idSet[$parentId]) || !isset($out[$parentId])) {
                            continue;
                        }
                        if (!isset($out[$parentId]['children'][$childId])) {
                            $out[$parentId]['children'][$childId] = [
                                'id' => $childId, 'gramps_id' => (string)$r['gramps_id'],
                                'name' => $nameOf($r), 'url' => 'person.php?id=' . $childId,
                            ];
                        }
                    }
                }
            }
        }
        foreach ($out as $pid => $ctx) {
            $out[$pid]['children'] = array_values($ctx['children']);
        }
    } catch (Throwable $e) {
    }

    // Ereignisse: Teilnahmen der Person + Familienereignisse (Ehe/Lebensgemeinschaft)
    try {
        $addEvent = static function (int $pid, array $r) use (&$out): void {
            if (!isset($out[$pid])) {
                return;
            }
            $eid = (int)$r['id'];
            if (isset($out[$pid]['events'][$eid])) {
                return;
            }
            $out[$pid]['events'][$eid] = [
                'id' => $eid, 'gramps_id' => (string)$r['gramps_id'],
                'event_type' => (string)$r['event_type'],
                'description' => trim((string)($r['description'] ?? '')),
                'date_val' => $r['date_val'] !== null ? (string)$r['date_val'] : null,
                'date_raw' => (string)($r['date_raw'] ?? ''),
                'place_name' => trim((string)($r['place_name'] ?? '')),
            ];
        };
        foreach (array_chunk($ids, 400) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $st = $pdo->prepare(
                'SELECT ep.person_id, e.id, e.gramps_id, e.event_type, e.description,
                        e.date_val, e.date_raw, pl.name AS place_name
                   FROM event_participants ep
                   JOIN events e ON e.id = ep.event_id
                   LEFT JOIN places pl ON pl.id = e.place_id
                  WHERE ep.person_id IN (' . $in . ')
                  ORDER BY e.date_val IS NULL, e.date_val, e.id'
            );
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $addEvent((int)$r['person_id'], $r);
            }
            $st = $pdo->prepare(
                'SELECT f.husband_id, f.wife_id, e.id, e.gramps_id, e.event_type, e.description,
                        e.date_val, e.date_raw, pl.name AS place_name
                   FROM families f
                   JOIN event_families ef ON ef.family_id = f.id
                   JOIN events e ON e.id = ef.event_id
                   LEFT JOIN places pl ON pl.id = e.place_id
                  WHERE f.husband_id IN (' . $in . ') OR f.wife_id IN (' . $in . ')
                  ORDER BY e.date_val IS NULL, e.date_val, e.id'
            );
            $st->execute(array_merge($chunk, $chunk));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $hid = (int)$r['husband_id'];
                $wid = (int)$r['wife_id'];
                if ($hid > 0) {
                    $addEvent($hid, $r);
                }
                if ($wid > 0) {
                    $addEvent($wid, $r);
                }
            }
        }
        foreach ($out as $pid => $ctx) {
            $events = array_values($ctx['events']);
            usort($events, static function (array $a, array $b): int {
                $ad = (string)($a['date_val'] ?? '');
                $bd = (string)($b['date_val'] ?? '');
                if ($ad === '' && $bd !== '') { return 1; }
                if ($ad !== '' && $bd === '') { return -1; }
                return [$ad, (int)$a['id']] <=> [$bd, (int)$b['id']];
            });
            $out[$pid]['events'] = $events;
        }
    } catch (Throwable $e) {
    }
    return $out;
}

/** Zeile suchen ueber Spaltenbedingungen (null-sicher via <=>). */
function merge_find_row(PDO $pdo, string $table, array $cond, array $exclude = []): ?array
{
    $where = [];
    $params = [];
    foreach ($cond as $c => $v) {
        $where[] = merge_sql_ident($c) . ' <=> ?';
        $params[] = $v;
    }
    foreach ($exclude as $c => $v) {
        $where[] = 'NOT (' . merge_sql_ident($c) . ' <=> ?)';
        $params[] = $v;
    }
    $sql = 'SELECT * FROM ' . merge_sql_ident($table) . ' WHERE ' . implode(' AND ', $where) . ' LIMIT 1';
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/* ============================================================
 * Deduplizierung: Operationen fuer den Plan aufbauen
 * ============================================================ */

/** UPDATE-Operation planen (PK-Werte werden fuer Undo mitgespeichert). */
function merge_op_update(array &$ops, PDO $pdo, string $table, array $row, string $col, $to): void
{
    if (!array_key_exists($col, $row)) {
        return;
    }
    $from = $row[$col];
    if (merge_values_equal($from, $to)) {
        return;
    }
    $pkCols = merge_pk_cols($pdo, $table);
    $oldPk = [];
    $newPk = [];
    foreach ($pkCols as $k) {
        $oldPk[$k] = $row[$k] ?? null;
        $newPk[$k] = ($k === $col) ? $to : ($row[$k] ?? null);
    }
    $ops[] = [
        'op'     => 'update',
        'table'  => $table,
        'col'    => $col,
        'from'   => $from,
        'to'     => $to,
        'old_pk' => $oldPk,
        'new_pk' => $newPk,
    ];
}

/** DELETE-Operation (Duplikat entfernen) planen; Zeile wird fuers Undo gesichert. */
function merge_op_delete(array &$ops, PDO $pdo, string $table, array $row): void
{
    $pkCols = merge_pk_cols($pdo, $table);
    if (!$pkCols) {
        return;
    }
    $ops[] = ['op' => 'delete', 'table' => $table, 'row' => $row];
}

/** Lose Verknuepfungen (Attribute, URLs, Tags, Notizen, Objrefs, Lesezeichen, Aufgaben). */
function merge_plan_loose(PDO $pdo, array &$ops, string $type, int $tid, int $sid, array &$warnings): void
{
    $single = [
        'people' => 'person', 'families' => 'family', 'places' => 'place',
        'events' => 'event', 'sources' => 'source', 'citations' => 'citation',
        'repositories' => 'repository', 'notes' => 'note', 'media' => 'media',
    ][$type] ?? $type;

    // attributes
    foreach ($pdo->query('SELECT * FROM attributes WHERE ref_type = ' . $pdo->quote($single)
        . ' AND ref_id = ' . $sid . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $dup = merge_find_row($pdo, 'attributes', [
            'ref_type' => $single, 'ref_id' => $tid,
            'attr_type' => $row['attr_type'], 'attr_value' => $row['attr_value'],
        ]);
        if ($dup) {
            merge_op_delete($ops, $pdo, 'attributes', $row);
        } else {
            merge_op_update($ops, $pdo, 'attributes', $row, 'ref_id', $tid);
        }
    }
    // urls
    foreach ($pdo->query('SELECT * FROM urls WHERE ref_type = ' . $pdo->quote($single)
        . ' AND ref_id = ' . $sid . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $dup = merge_find_row($pdo, 'urls', [
            'ref_type' => $single, 'ref_id' => $tid,
            'href' => $row['href'], 'link_type' => $row['link_type'],
        ]);
        if ($dup) {
            merge_op_delete($ops, $pdo, 'urls', $row);
        } else {
            merge_op_update($ops, $pdo, 'urls', $row, 'ref_id', $tid);
        }
    }
    // tag_links (PK tag_id, ref_type, ref_id)
    foreach ($pdo->query('SELECT * FROM tag_links WHERE ref_type = ' . $pdo->quote($single)
        . ' AND ref_id = ' . $sid . ' ORDER BY tag_id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $dup = merge_find_row($pdo, 'tag_links', ['tag_id' => $row['tag_id'], 'ref_type' => $single, 'ref_id' => $tid]);
        if ($dup) {
            merge_op_delete($ops, $pdo, 'tag_links', $row);
        } else {
            merge_op_update($ops, $pdo, 'tag_links', $row, 'ref_id', $tid);
        }
    }
    // note_links (PK note_id, ref_type, ref_id)
    foreach ($pdo->query('SELECT * FROM note_links WHERE ref_type = ' . $pdo->quote($single)
        . ' AND ref_id = ' . $sid . ' ORDER BY note_id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $dup = merge_find_row($pdo, 'note_links', ['note_id' => $row['note_id'], 'ref_type' => $single, 'ref_id' => $tid]);
        if ($dup) {
            merge_op_delete($ops, $pdo, 'note_links', $row);
        } else {
            merge_op_update($ops, $pdo, 'note_links', $row, 'ref_id', $tid);
        }
    }
    // object_objrefs: gleiche Medien zusammenfuehren, sonst mit freier ord umhaengen
    $targetRefs = $pdo->query('SELECT * FROM object_objrefs WHERE obj_type = ' . $pdo->quote($single)
        . ' AND obj_id = ' . $tid . ' ORDER BY ord, id')->fetchAll(PDO::FETCH_ASSOC);
    $srcRefs = $pdo->query('SELECT * FROM object_objrefs WHERE obj_type = ' . $pdo->quote($single)
        . ' AND obj_id = ' . $sid . ' ORDER BY ord, id')->fetchAll(PDO::FETCH_ASSOC);
    $mediaSeen = [];
    $maxOrd = -1;
    foreach ($targetRefs as $tr) {
        $mediaSeen[(int)$tr['media_id']] = true;
        $maxOrd = max($maxOrd, (int)$tr['ord']);
    }
    foreach ($srcRefs as $sr) {
        $maxOrd = max($maxOrd, (int)$sr['ord']);
    }
    foreach ($srcRefs as $sr) {
        $mid = (int)$sr['media_id'];
        if (isset($mediaSeen[$mid])) {
            merge_op_delete($ops, $pdo, 'object_objrefs', $sr);
            continue;
        }
        $mediaSeen[$mid] = true;
        $maxOrd++;
        if ((int)$sr['ord'] !== $maxOrd) {
            merge_op_update($ops, $pdo, 'object_objrefs', $sr, 'ord', $maxOrd);
        }
        merge_op_update($ops, $pdo, 'object_objrefs', $sr, 'obj_id', $tid);
    }
    // bookmarks (unique user_id, obj_type, obj_id)
    foreach ($pdo->query('SELECT * FROM bookmarks WHERE obj_type = ' . $pdo->quote($type)
        . ' AND obj_id = ' . $sid . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $dup = merge_find_row($pdo, 'bookmarks', [
            'user_id' => $row['user_id'], 'obj_type' => $type, 'obj_id' => $tid,
        ]);
        if ($dup) {
            merge_op_delete($ops, $pdo, 'bookmarks', $row);
        } else {
            merge_op_update($ops, $pdo, 'bookmarks', $row, 'obj_id', $tid);
        }
    }
    // tasks (object_type/object_id optional)
    foreach ($pdo->query('SELECT * FROM tasks WHERE object_type = ' . $pdo->quote($type)
        . ' AND object_id = ' . $sid . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        merge_op_update($ops, $pdo, 'tasks', $row, 'object_id', $tid);
    }
    // WebSync-Handle der Quell-Gramps-ID entfernen (fuer Undo mitgesichert)
    $gid = '';
    if ($type === 'people' || $type === 'families' || $type === 'places') {
        $st = $pdo->prepare('SELECT gramps_id FROM ' . merge_sql_ident(merge_types()[$type]['table']) . ' WHERE id = ?');
        $st->execute([$sid]);
        $gid = (string)$st->fetchColumn();
    }
    if ($gid !== '') {
        $st = $pdo->prepare('SELECT * FROM sync_handles WHERE gramps_id = ?');
        $st->execute([$gid]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            merge_op_delete($ops, $pdo, 'sync_handles', $row);
        }
    }
}

/* ============================================================
 * Merge-Plan je Objekttyp
 * ============================================================ */

function merge_plan_people(PDO $pdo, array $trow, array $srow, array $targetNew, array &$ops, array &$warnings): void
{
    $tid = (int)$trow['id'];
    $sid = (int)$srow['id'];

    // person_names: alle Namen der Quelle uebernehmen (als Alternativnamen)
    $tNamesStmt = $pdo->prepare('SELECT * FROM person_names WHERE person_id = ? ORDER BY is_primary DESC, id');
    $tNamesStmt->execute([$tid]);
    $tNames = $tNamesStmt->fetchAll(PDO::FETCH_ASSOC);
    $sNamesStmt = $pdo->prepare('SELECT * FROM person_names WHERE person_id = ? ORDER BY is_primary DESC, id');
    $sNamesStmt->execute([$sid]);
    $sNames = $sNamesStmt->fetchAll(PDO::FETCH_ASSOC);

    $targetPrimary = null;
    foreach ($tNames as $tn) {
        if ((int)$tn['is_primary'] === 1) {
            $targetPrimary = $tn;
            break;
        }
    }
    if ($targetPrimary === null && $tNames) {
        $targetPrimary = $tNames[0];
    }
    $targetHasPrimary = $targetPrimary !== null;

    foreach ($sNames as $sn) {
        merge_op_update($ops, $pdo, 'person_names', $sn, 'person_id', $tid);
        if ($targetHasPrimary && (int)$sn['is_primary'] === 1) {
            merge_op_update($ops, $pdo, 'person_names', $sn, 'is_primary', 0);
        }
    }

    // Primaeren Namensdatensatz an die gewaehlten Personenfelder anpassen
    $primaryRow = $targetPrimary;
    if (!$primaryRow && $sNames) {
        $primaryRow = $sNames[0];
    }
    if ($primaryRow) {
        $map = [
            'given_name' => 'given_names',
            'surname'    => 'surname',
            'prefix'     => 'prefix',
        ];
        foreach ($map as $pcol => $ncol) {
            if (array_key_exists($pcol, $targetNew)) {
                $newVal = (string)$targetNew[$pcol];
                if (!merge_values_equal($primaryRow[$ncol] ?? '', $newVal)) {
                    merge_op_update($ops, $pdo, 'person_names', $primaryRow, $ncol, $newVal);
                    $primaryRow[$ncol] = $newVal;
                }
            }
        }
        if (!$targetHasPrimary) {
            merge_op_update($ops, $pdo, 'person_names', $primaryRow, 'is_primary', 1);
        }
    }

    // Einfache 1:n-Verweise auf Person umhaengen
    foreach ([
        ['citations', 'person_id'],
        ['media', 'person_id'],
        ['notes', 'person_id'],
    ] as $def) {
        list($table, $col) = $def;
        $st = $pdo->prepare('SELECT * FROM ' . merge_sql_ident($table) . ' WHERE ' . merge_sql_ident($col) . ' = ? ORDER BY id');
        $st->execute([$sid]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            merge_op_update($ops, $pdo, $table, $row, $col, $tid);
        }
    }

    // person_parentins: doppelte Familienzuordnung vermeiden
    $st = $pdo->prepare('SELECT * FROM person_parentins WHERE person_id = ? ORDER BY id');
    $st->execute([$sid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $dup = merge_find_row($pdo, 'person_parentins', ['person_id' => $tid, 'family_id' => $row['family_id']]);
        if ($dup) {
            merge_op_delete($ops, $pdo, 'person_parentins', $row);
        } else {
            merge_op_update($ops, $pdo, 'person_parentins', $row, 'person_id', $tid);
        }
    }

    // childref_citations
    $st = $pdo->prepare('SELECT * FROM childref_citations WHERE child_id = ? ORDER BY id');
    $st->execute([$sid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $dup = merge_find_row($pdo, 'childref_citations', [
            'family_id' => $row['family_id'], 'child_id' => $tid, 'citation_id' => $row['citation_id'],
        ]);
        if ($dup) {
            merge_op_delete($ops, $pdo, 'childref_citations', $row);
        } else {
            merge_op_update($ops, $pdo, 'childref_citations', $row, 'child_id', $tid);
        }
    }

    // person_citations (PK person_id, citation_id)
    $st = $pdo->prepare('SELECT * FROM person_citations WHERE person_id = ?');
    $st->execute([$sid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $dup = merge_find_row($pdo, 'person_citations', ['person_id' => $tid, 'citation_id' => $row['citation_id']]);
        if ($dup) {
            merge_op_delete($ops, $pdo, 'person_citations', $row);
        } else {
            merge_op_update($ops, $pdo, 'person_citations', $row, 'person_id', $tid);
        }
    }

    // event_participants (PK event_id, person_id)
    $st = $pdo->prepare('SELECT * FROM event_participants WHERE person_id = ?');
    $st->execute([$sid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $dup = merge_find_row($pdo, 'event_participants', ['event_id' => $row['event_id'], 'person_id' => $tid]);
        if ($dup) {
            merge_op_delete($ops, $pdo, 'event_participants', $row);
        } else {
            merge_op_update($ops, $pdo, 'event_participants', $row, 'person_id', $tid);
        }
    }

    // family_children (PK family_id, child_id)
    $st = $pdo->prepare('SELECT * FROM family_children WHERE child_id = ?');
    $st->execute([$sid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $dup = merge_find_row($pdo, 'family_children', ['family_id' => $row['family_id'], 'child_id' => $tid]);
        if ($dup) {
            merge_op_delete($ops, $pdo, 'family_children', $row);
        } else {
            merge_op_update($ops, $pdo, 'family_children', $row, 'child_id', $tid);
        }
    }

    // families.husband_id / wife_id
    $st = $pdo->prepare('SELECT * FROM families WHERE husband_id = ? OR wife_id = ? ORDER BY id');
    $st->execute([$sid, $sid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $h = $row['husband_id'];
        $w = $row['wife_id'];
        if ($h !== null && (int)$h === $sid) {
            $to = ($w !== null && (int)$w === $tid) ? null : $tid;
            if ($to === null) {
                $warnings[] = L('merge.warn_self_marriage', (string)$row['gramps_id']);
            }
            merge_op_update($ops, $pdo, 'families', $row, 'husband_id', $to);
        }
        if ($w !== null && (int)$w === $sid) {
            $toW = ($h !== null && ((int)$h === $tid || (int)$h === $sid)) ? null : $tid;
            if ($toW === null) {
                $warnings[] = L('merge.warn_self_marriage', (string)$row['gramps_id']);
            }
            merge_op_update($ops, $pdo, 'families', $row, 'wife_id', $toW);
        }
    }

    // person_associations (PK person_id, other_id)
    $st = $pdo->prepare('SELECT * FROM person_associations WHERE person_id = ? OR other_id = ? ORDER BY person_id, other_id');
    $st->execute([$sid, $sid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $p = (int)$row['person_id'];
        $o = (int)$row['other_id'];
        if (($p === $sid && $o === $sid) || ($p === $sid && $o === $tid) || ($p === $tid && $o === $sid)) {
            merge_op_delete($ops, $pdo, 'person_associations', $row);
        } elseif ($p === $sid) {
            $dup = merge_find_row($pdo, 'person_associations', ['person_id' => $tid, 'other_id' => $o]);
            if ($dup) {
                merge_op_delete($ops, $pdo, 'person_associations', $row);
            } else {
                merge_op_update($ops, $pdo, 'person_associations', $row, 'person_id', $tid);
            }
        } elseif ($o === $sid) {
            $dup = merge_find_row($pdo, 'person_associations', ['person_id' => $p, 'other_id' => $tid]);
            if ($dup) {
                merge_op_delete($ops, $pdo, 'person_associations', $row);
            } else {
                merge_op_update($ops, $pdo, 'person_associations', $row, 'other_id', $tid);
            }
        }
    }

    // Hauptperson: nur eine darf is_main=1 haben (Quelle wird ohnehin geloescht)
    if (!empty($targetNew['is_main'])) {
        $st = $pdo->prepare('SELECT * FROM people WHERE is_main = 1 AND id NOT IN (?, ?)');
        $st->execute([$tid, $sid]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            merge_op_update($ops, $pdo, 'people', $row, 'is_main', 0);
        }
    }

    // Lose Verknuepfungen
    merge_plan_loose($pdo, $ops, 'people', $tid, $sid, $warnings);
}

function merge_plan_families(PDO $pdo, array $trow, array $srow, array $targetNew, array &$ops, array &$warnings): void
{
    $tid = (int)$trow['id'];
    $sid = (int)$srow['id'];

    // family_children (PK family_id, child_id)
    $st = $pdo->prepare('SELECT * FROM family_children WHERE family_id = ?');
    $st->execute([$sid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $dup = merge_find_row($pdo, 'family_children', ['family_id' => $tid, 'child_id' => $row['child_id']]);
        if ($dup) {
            merge_op_delete($ops, $pdo, 'family_children', $row);
        } else {
            merge_op_update($ops, $pdo, 'family_children', $row, 'family_id', $tid);
        }
    }

    // family_citations
    $st = $pdo->prepare('SELECT * FROM family_citations WHERE family_id = ?');
    $st->execute([$sid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $dup = merge_find_row($pdo, 'family_citations', ['family_id' => $tid, 'citation_id' => $row['citation_id']]);
        if ($dup) {
            merge_op_delete($ops, $pdo, 'family_citations', $row);
        } else {
            merge_op_update($ops, $pdo, 'family_citations', $row, 'family_id', $tid);
        }
    }

    // event_families (PK event_id, family_id)
    $st = $pdo->prepare('SELECT * FROM event_families WHERE family_id = ?');
    $st->execute([$sid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $dup = merge_find_row($pdo, 'event_families', ['event_id' => $row['event_id'], 'family_id' => $tid]);
        if ($dup) {
            merge_op_delete($ops, $pdo, 'event_families', $row);
        } else {
            merge_op_update($ops, $pdo, 'event_families', $row, 'family_id', $tid);
        }
    }

    // person_parentins
    $st = $pdo->prepare('SELECT * FROM person_parentins WHERE family_id = ?');
    $st->execute([$sid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $dup = merge_find_row($pdo, 'person_parentins', ['person_id' => $row['person_id'], 'family_id' => $tid]);
        if ($dup) {
            merge_op_delete($ops, $pdo, 'person_parentins', $row);
        } else {
            merge_op_update($ops, $pdo, 'person_parentins', $row, 'family_id', $tid);
        }
    }

    // childref_citations
    $st = $pdo->prepare('SELECT * FROM childref_citations WHERE family_id = ?');
    $st->execute([$sid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $dup = merge_find_row($pdo, 'childref_citations', [
            'family_id' => $tid, 'child_id' => $row['child_id'], 'citation_id' => $row['citation_id'],
        ]);
        if ($dup) {
            merge_op_delete($ops, $pdo, 'childref_citations', $row);
        } else {
            merge_op_update($ops, $pdo, 'childref_citations', $row, 'family_id', $tid);
        }
    }

    merge_plan_loose($pdo, $ops, 'families', $tid, $sid, $warnings);
}

function merge_plan_places(PDO $pdo, array $trow, array $srow, array $targetNew, array &$ops, array &$warnings): void
{
    $tid = (int)$trow['id'];
    $sid = (int)$srow['id'];

    // events.place_id
    foreach ([['events', 'place_id'], ['people', 'lds_ord_place_id']] as $def) {
        list($table, $col) = $def;
        if (!merge_table_has_col($pdo, $table, $col)) {
            continue;
        }
        $st = $pdo->prepare('SELECT * FROM ' . merge_sql_ident($table) . ' WHERE ' . merge_sql_ident($col) . ' = ? ORDER BY id');
        $st->execute([$sid]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            merge_op_update($ops, $pdo, $table, $row, $col, $tid);
        }
    }

    // places.parent_id (nicht das Ziel selbst anfassen - das regelt die Feldwahl)
    $st = $pdo->prepare('SELECT * FROM places WHERE parent_id = ? AND id <> ? ORDER BY id');
    $st->execute([$sid, $tid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        merge_op_update($ops, $pdo, 'places', $row, 'parent_id', $tid);
    }

    // place_parents (zwei FKs auf places)
    $st = $pdo->prepare('SELECT * FROM place_parents WHERE place_id = ? OR parent_place_id = ? ORDER BY id');
    $st->execute([$sid, $sid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $p = (int)$row['place_id'];
        $pp = (int)$row['parent_place_id'];
        if ($p === $sid) {
            if ($pp === $sid || $pp === $tid) {
                merge_op_delete($ops, $pdo, 'place_parents', $row);
                continue;
            }
            $dup = merge_find_row($pdo, 'place_parents', ['place_id' => $tid, 'parent_place_id' => $pp]);
            if ($dup) {
                merge_op_delete($ops, $pdo, 'place_parents', $row);
            } else {
                merge_op_update($ops, $pdo, 'place_parents', $row, 'place_id', $tid);
            }
        } elseif ($pp === $sid) {
            if ($p === $tid) {
                merge_op_delete($ops, $pdo, 'place_parents', $row);
                continue;
            }
            $dup = merge_find_row($pdo, 'place_parents', ['place_id' => $p, 'parent_place_id' => $tid]);
            if ($dup) {
                merge_op_delete($ops, $pdo, 'place_parents', $row);
            } else {
                merge_op_update($ops, $pdo, 'place_parents', $row, 'parent_place_id', $tid);
            }
        }
    }

    // place_alt_names
    $st = $pdo->prepare('SELECT * FROM place_alt_names WHERE place_id = ? ORDER BY id');
    $st->execute([$sid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $dup = merge_find_row($pdo, 'place_alt_names', [
            'place_id' => $tid, 'name' => $row['name'], 'lang' => $row['lang'], 'date_raw' => $row['date_raw'],
        ]);
        if ($dup) {
            merge_op_delete($ops, $pdo, 'place_alt_names', $row);
        } else {
            merge_op_update($ops, $pdo, 'place_alt_names', $row, 'place_id', $tid);
        }
    }

    // place_locations
    $st = $pdo->prepare('SELECT * FROM place_locations WHERE place_id = ? ORDER BY id');
    $st->execute([$sid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        merge_op_update($ops, $pdo, 'place_locations', $row, 'place_id', $tid);
    }

    // place_citations
    $st = $pdo->prepare('SELECT * FROM place_citations WHERE place_id = ? ORDER BY id');
    $st->execute([$sid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $dup = merge_find_row($pdo, 'place_citations', ['place_id' => $tid, 'citation_id' => $row['citation_id']]);
        if ($dup) {
            merge_op_delete($ops, $pdo, 'place_citations', $row);
        } else {
            merge_op_update($ops, $pdo, 'place_citations', $row, 'place_id', $tid);
        }
    }

    merge_plan_loose($pdo, $ops, 'places', $tid, $sid, $warnings);
}

/**
 * Kompletten Merge-Plan (nur lesend) erstellen.
 * Rueckgabe: target_before, target_after (wird erst bei execute gefuellt),
 * source_row, target_new, target_changes, ops, warnings, counts.
 */
function merge_build_plan(PDO $pdo, string $type, int $targetId, int $sourceId, array $choices): array
{
    $types = merge_types();
    if (!isset($types[$type])) {
        throw new RuntimeException(L('merge.err_type'));
    }
    if ($targetId <= 0 || $sourceId <= 0 || $targetId === $sourceId) {
        throw new RuntimeException(L('merge.err_same'));
    }
    merge_ensure_schema($pdo);
    $table = $types[$type]['table'];
    $trow = merge_fetch_row($pdo, $table, $targetId);
    $srow = merge_fetch_row($pdo, $table, $sourceId);
    if (!$trow || !$srow) {
        throw new RuntimeException(L('merge.err_missing'));
    }

    $fields = merge_fields($pdo, $type);
    $targetNew = [];
    foreach ($fields as $col => $label) {
        $pick = (string)($choices[$col] ?? 'target');
        if ($pick !== 'source') {
            $pick = 'target';
        }
        $val = $pick === 'source' ? ($srow[$col] ?? null) : ($trow[$col] ?? null);
        if ($type === 'places' && $col === 'parent_id' && $val !== null && $val !== '') {
            if ((int)$val === $sourceId || (int)$val === $targetId) {
                $val = null;
            }
        }
        $targetNew[$col] = $val;
    }

    $targetChanges = [];
    foreach ($fields as $col => $label) {
        if (!merge_values_equal($trow[$col] ?? null, $targetNew[$col] ?? null)) {
            $targetChanges[$col] = $targetNew[$col];
        }
    }
    if ($type === 'people' && merge_table_has_col($pdo, 'people', 'name_key')) {
        $nk = people_name_key((string)($targetNew['given_name'] ?? ''), (string)($targetNew['surname'] ?? ''));
        if (!merge_values_equal($trow['name_key'] ?? null, $nk)) {
            $targetChanges['name_key'] = $nk;
        }
    }

    $ops = [];
    $warnings = [];
    if ($type === 'people') {
        merge_plan_people($pdo, $trow, $srow, $targetNew, $ops, $warnings);
    } elseif ($type === 'families') {
        merge_plan_families($pdo, $trow, $srow, $targetNew, $ops, $warnings);
    } elseif ($type === 'places') {
        merge_plan_places($pdo, $trow, $srow, $targetNew, $ops, $warnings);
    }

    $updates = 0;
    $deletes = 0;
    foreach ($ops as $op) {
        if (($op['op'] ?? '') === 'update') {
            $updates++;
        } elseif (($op['op'] ?? '') === 'delete') {
            $deletes++;
        }
    }

    return [
        'type'           => $type,
        'table'          => $table,
        'target_id'      => $targetId,
        'source_id'      => $sourceId,
        'target_before'  => $trow,
        'source_row'     => $srow,
        'target_new'     => $targetNew,
        'target_changes' => $targetChanges,
        'ops'            => $ops,
        'warnings'       => $warnings,
        'counts'         => ['updates' => $updates, 'deletes' => $deletes],
    ];
}

function merge_fetch_row(PDO $pdo, string $table, int $id): ?array
{
    $st = $pdo->prepare('SELECT * FROM ' . merge_sql_ident($table) . ' WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/** Operation ausfuehren (Plan-Seite). */
function merge_apply_op(PDO $pdo, array $op): void
{
    $table = (string)$op['table'];
    merge_sql_ident($table);
    if ($op['op'] === 'delete') {
        $row = (array)$op['row'];
        $pkCols = merge_pk_cols($pdo, $table);
        $where = [];
        $params = [];
        foreach ($pkCols as $pc) {
            $where[] = merge_sql_ident($pc) . ' <=> ?';
            $params[] = $row[$pc] ?? null;
        }
        $sql = 'DELETE FROM ' . merge_sql_ident($table) . ' WHERE ' . implode(' AND ', $where);
        $st = $pdo->prepare($sql);
        $st->execute($params);
        if ($st->rowCount() !== 1) {
            throw new RuntimeException(L('merge.err_changed_during'));
        }
        return;
    }
    // update
    $col = (string)$op['col'];
    merge_sql_ident($col);
    $set = merge_sql_ident($col) . ' = ?';
    if ($col !== 'updated_at' && merge_table_has_col($pdo, $table, 'updated_at')) {
        $set .= ', `updated_at` = `updated_at`';
    }
    $where = [];
    $params = [$op['to']];
    foreach ((array)$op['old_pk'] as $pc => $pv) {
        $where[] = merge_sql_ident((string)$pc) . ' <=> ?';
        $params[] = $pv;
    }
    $where[] = merge_sql_ident($col) . ' <=> ?';
    $params[] = $op['from'];
    $sql = 'UPDATE ' . merge_sql_ident($table) . ' SET ' . $set . ' WHERE ' . implode(' AND ', $where);
    $st = $pdo->prepare($sql);
    $st->execute($params);
    if ($st->rowCount() !== 1) {
        throw new RuntimeException(L('merge.err_changed_during'));
    }
}

/** Operation rueckgaengig machen (Undo-Seite). */
function merge_revert_op(PDO $pdo, array $op): void
{
    $table = (string)$op['table'];
    merge_sql_ident($table);
    if ($op['op'] === 'delete') {
        $row = (array)$op['row'];
        $cols = array_keys($row);
        $sql = 'INSERT INTO ' . merge_sql_ident($table) . ' (`' . implode('`,`', $cols) . '`) VALUES ('
             . implode(',', array_fill(0, count($cols), '?')) . ')';
        $st = $pdo->prepare($sql);
        $st->execute(array_values($row));
        return;
    }
    $col = (string)$op['col'];
    merge_sql_ident($col);
    $set = merge_sql_ident($col) . ' = ?';
    if ($col !== 'updated_at' && merge_table_has_col($pdo, $table, 'updated_at')) {
        $set .= ', `updated_at` = `updated_at`';
    }
    $where = [];
    $params = [$op['from']];
    foreach ((array)$op['new_pk'] as $pc => $pv) {
        $where[] = merge_sql_ident((string)$pc) . ' <=> ?';
        $params[] = $pv;
    }
    $where[] = merge_sql_ident($col) . ' <=> ?';
    $params[] = $op['to'];
    $sql = 'UPDATE ' . merge_sql_ident($table) . ' SET ' . $set . ' WHERE ' . implode(' AND ', $where);
    $st = $pdo->prepare($sql);
    $st->execute($params);
    if ($st->rowCount() !== 1) {
        throw new RuntimeException(L('merge.err_undo_conflict'));
    }
}

/** Merge ausfuehren und Protokoll anlegen. Rueckgabe: merge_log-ID. */
function merge_execute(PDO $pdo, string $type, int $targetId, int $sourceId, array $choices, array $user): int
{
    $plan = merge_build_plan($pdo, $type, $targetId, $sourceId, $choices);
    $table = $plan['table'];
    $targetBefore = $plan['target_before'];
    $sourceRow = $plan['source_row'];
    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        // Ziel aktualisieren (Felder + updated_at)
        $sets = [];
        $params = [];
        foreach ($plan['target_changes'] as $col => $val) {
            merge_sql_ident($col);
            $sets[] = merge_sql_ident($col) . ' = ?';
            $params[] = $val;
        }
        if (merge_table_has_col($pdo, $table, 'updated_at')) {
            $sets[] = '`updated_at` = NOW()';
        }
        if ($sets) {
            $params[] = $targetId;
            $st = $pdo->prepare(
                'UPDATE ' . merge_sql_ident($table) . ' SET ' . implode(', ', $sets) . ' WHERE id = ?'
            );
            $st->execute($params);
        }
        foreach ($plan['ops'] as $op) {
            merge_apply_op($pdo, $op);
        }
        $st = $pdo->prepare('DELETE FROM ' . merge_sql_ident($table) . ' WHERE id = ?');
        $st->execute([$sourceId]);
        if ($st->rowCount() !== 1) {
            throw new RuntimeException(L('merge.err_changed_during'));
        }
        $targetAfter = merge_fetch_row($pdo, $table, $targetId);
        if (!$targetAfter) {
            throw new RuntimeException(L('merge.err_changed_during'));
        }

        $userName = merge_user_name($user);
        $st = $pdo->prepare(
            'INSERT INTO merge_log
                (user_id, user_name, object_type, target_id, target_gramps_id, target_label,
                 source_id, source_gramps_id, source_label,
                 target_before, target_after, source_row, operations, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
        );
        $st->execute([
            max(0, (int)($user['id'] ?? 0)),
            $userName,
            $type,
            $targetId,
            (string)($targetBefore['gramps_id'] ?? ''),
            mb_substr(merge_label($pdo, $type, $targetBefore), 0, 255),
            $sourceId,
            (string)($sourceRow['gramps_id'] ?? ''),
            mb_substr(merge_label($pdo, $type, $sourceRow), 0, 255),
            json_encode($targetBefore, JSON_UNESCAPED_UNICODE),
            json_encode($targetAfter, JSON_UNESCAPED_UNICODE),
            json_encode($sourceRow, JSON_UNESCAPED_UNICODE),
            json_encode($plan['ops'], JSON_UNESCAPED_UNICODE),
        ]);
        $mergeId = (int)$pdo->lastInsertId();
        merge_log_change(
            $pdo, $type, $targetId, merge_label($pdo, $type, $targetBefore),
            'Zusammengeführt', $userName
        );

        if ($ownTx) {
            $pdo->commit();
        }
        try { derived_tables_prune_orphans($pdo); } catch (Throwable $e) { /* Bereinigung darf Merge nicht kippen */ }
        app_cache_clear();
        return $mergeId;
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw new RuntimeException($e->getMessage(), 0, $e);
    }
}

/** Darf der Benutzer diesen Merge rueckgaengig machen? */
function merge_can_undo(array $entry, array $user): bool
{
    $role = (string)($user['role'] ?? '');
    if ($role === 'admin') {
        return true;
    }
    return $role === 'editor' && (int)($user['id'] ?? 0) > 0
        && (int)$user['id'] === (int)($entry['user_id'] ?? -1);
}

/** Merge rueckgaengig machen. Stellt Ziel, Quelle und alle Verknuepfungen exakt wieder her. */
function merge_undo(PDO $pdo, int $mergeId, array $user): void
{
    merge_ensure_schema($pdo);
    $st = $pdo->prepare('SELECT * FROM merge_log WHERE id = ?');
    $st->execute([$mergeId]);
    $entry = $st->fetch(PDO::FETCH_ASSOC);
    if (!$entry) {
        throw new RuntimeException(L('merge.err_not_found'));
    }
    if (!empty($entry['undone_at'])) {
        throw new RuntimeException(L('merge.err_already_undone'));
    }
    $role = (string)($user['role'] ?? '');
    if ($role !== 'admin' && !($role === 'editor' && (int)($user['id'] ?? 0) === (int)$entry['user_id'])) {
        throw new RuntimeException(L('merge.err_undo_access'));
    }
    $types = merge_types();
    $type = (string)$entry['object_type'];
    if (!isset($types[$type])) {
        throw new RuntimeException(L('merge.err_type'));
    }
    $table = $types[$type]['table'];
    $targetBefore = json_decode((string)$entry['target_before'], true);
    $targetAfter  = json_decode((string)$entry['target_after'], true);
    $sourceRow    = json_decode((string)$entry['source_row'], true);
    $ops          = json_decode((string)$entry['operations'], true);
    if (!is_array($targetBefore) || !is_array($targetAfter) || !is_array($sourceRow) || !is_array($ops)) {
        throw new RuntimeException(L('merge.err_corrupt'));
    }

    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        // Ziel unveraendert seit dem Merge?
        $current = merge_fetch_row($pdo, $table, (int)$entry['target_id']);
        if (!$current) {
            throw new RuntimeException(L('merge.err_target_changed'));
        }
        foreach ($targetAfter as $col => $val) {
            if (!merge_values_equal($current[$col] ?? null, $val)) {
                throw new RuntimeException(L('merge.err_target_changed'));
            }
        }
        // Quell-IDs muessen wieder frei sein
        $st = $pdo->prepare(
            'SELECT 1 FROM ' . merge_sql_ident($table) . ' WHERE id = ? OR gramps_id = ? LIMIT 1'
        );
        $st->execute([(int)$entry['source_id'], (string)$entry['source_gramps_id']]);
        if ($st->fetchColumn() !== false) {
            throw new RuntimeException(L('merge.err_source_conflict'));
        }

        // Quelle zuerst wieder anlegen (damit FK-Referenzen beim Ziel-Restore gueltig sind)
        $cols = array_keys($sourceRow);
        $st = $pdo->prepare(
            'INSERT INTO ' . merge_sql_ident($table) . ' (`' . implode('`,`', $cols) . '`) VALUES ('
            . implode(',', array_fill(0, count($cols), '?')) . ')'
        );
        $st->execute(array_values($sourceRow));

        // Ziel auf Vorher-Zustand zuruecksetzen
        $sets = [];
        $params = [];
        foreach ($targetBefore as $col => $val) {
            merge_sql_ident($col);
            $sets[] = merge_sql_ident($col) . ' = ?';
            $params[] = $val;
        }
        $params[] = (int)$entry['target_id'];
        $st = $pdo->prepare(
            'UPDATE ' . merge_sql_ident($table) . ' SET ' . implode(', ', $sets) . ' WHERE id = ?'
        );
        $st->execute($params);
        $check = merge_fetch_row($pdo, $table, (int)$entry['target_id']);
        if (!$check) {
            throw new RuntimeException(L('merge.err_undo_conflict'));
        }

        // Operationen in umgekehrter Reihenfolge rueckgaengig machen
        foreach (array_reverse($ops) as $op) {
            merge_revert_op($pdo, $op);
        }
        // Aeltere Merge-Logs kennen name_key noch nicht: nach dem Restore neu setzen.
        if ($type === 'people' && merge_table_has_col($pdo, 'people', 'name_key')) {
            $fixRows = $pdo->prepare('SELECT id, given_name, surname FROM people WHERE id IN (?, ?)');
            $fixRows->execute([(int)$entry['target_id'], (int)$entry['source_id']]);
            $fixNk = $pdo->prepare('UPDATE people SET name_key = ? WHERE id = ?');
            foreach ($fixRows->fetchAll(PDO::FETCH_ASSOC) as $pr) {
                $fixNk->execute([people_name_key((string)$pr['given_name'], (string)$pr['surname']), (int)$pr['id']]);
            }
        }

        $userName = merge_user_name($user);
        $st = $pdo->prepare(
            'UPDATE merge_log SET undone_at = NOW(), undone_by = ? WHERE id = ? AND undone_at IS NULL'
        );
        $st->execute([$userName, $mergeId]);
        if ($st->rowCount() !== 1) {
            throw new RuntimeException(L('merge.err_already_undone'));
        }
        merge_log_change(
            $pdo, $type, (int)$entry['target_id'], (string)$entry['target_label'],
            'Merge rückgängig', $userName
        );

        if ($ownTx) {
            $pdo->commit();
        }
        try { derived_tables_prune_orphans($pdo); } catch (Throwable $e) { /* Bereinigung darf Undo nicht kippen */ }
        app_cache_clear();
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw new RuntimeException($e->getMessage(), 0, $e);
    }
}

function merge_log_change(PDO $pdo, string $type, int $objectId, string $label, string $action, string $changedBy): void
{
    try {
        $types = crud_types();
        $typeLabel = $types[$type]['label'] ?? $type;
        $st = $pdo->prepare(
            'INSERT INTO changes (object_type, object_id, label, changed_by, changed_at)
             VALUES (?, ?, ?, ?, NOW())'
        );
        $st->execute([$action . ': ' . $typeLabel, $objectId, $label, $changedBy]);
    } catch (Throwable $e) {
        // Protokoll ist nicht kritisch
    }
}

/* ============================================================
 * Dubletten-Erkennung
 * ============================================================ */

/** Normalisierter Vergleichstext (Kleinschreibung, Leerraum zusammenfassen). */
function merge_norm_text(string $s): string
{
    $s = mb_strtolower(trim($s));
    $s = preg_replace('/\s+/u', ' ', $s);
    return (string)$s;
}

/** Verfuegbare Dubletten-Kategorien (Schweregrade) fuer den Filter. */
function merge_duplicate_categories(): array
{
    return ['identical', 'likely', 'possible'];
}

/** Kategorie-Filter normalisieren (unbekannt/leer = alle). */
function merge_normalize_duplicate_category(string $category): string
{
    return in_array($category, merge_duplicate_categories(), true) ? $category : '';
}

/** Schweregrad einer Personengruppe (Name bereits ueber name_key gruppiert). */
function merge_people_group_severity(array $members): string
{
    $collect = static function (string $field, bool $normalize = false) use ($members): array {
        $vals = [];
        foreach ($members as $m) {
            $v = (string)($m[$field] ?? '');
            if ($normalize) {
                $v = merge_norm_text($v);
            }
            if ($v !== '') {
                $vals[$v] = true;
            }
        }
        return array_keys($vals);
    };
    $birthDates = $collect('birth_date');
    $deathDates = $collect('death_date');
    $birthPlaces = $collect('birth_place', true);
    $deathPlaces = $collect('death_place', true);
    $norm = static function ($m) {
        return merge_norm_text(trim(($m['prefix'] ?? '') . '|' . ($m['given_name'] ?? '') . '|'
            . ($m['surname'] ?? '') . '|' . ($m['sex'] ?? '') . '|'
            . ($m['birth_date'] ?? '') . '|' . ($m['birth_place'] ?? '') . '|'
            . ($m['death_date'] ?? '') . '|' . ($m['death_place'] ?? '')));
    };
    $keysNorm = array_unique(array_map($norm, $members));
    if (count($keysNorm) === 1) {
        return 'identical';
    }
    if (count($birthDates) === 1 || count($deathDates) === 1
        || count($birthPlaces) === 1 || count($deathPlaces) === 1) {
        return 'likely';
    }
    return 'possible';
}

/** Personenzeilen fuer eine Liste von name_key-Werten laden (gruppiert). */
function merge_people_rows_for_keys(PDO $pdo, array $keys): array
{
    $rowsByKey = [];
    foreach (array_chunk($keys, 400) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $st = $pdo->prepare(
            'SELECT id, gramps_id, prefix, given_name, surname, sex,
                    birth_date, birth_place, death_date, death_place, name_key
               FROM people
              WHERE name_key IN (' . $in . ')
              ORDER BY name_key, birth_date, id'
        );
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rowsByKey[(string)$r['name_key']][] = $r;
        }
    }
    return $rowsByKey;
}

/**
 * Dubletten einer Objektart ermitteln.
 * Rueckgabe: Liste von Gruppen:
 *   ['severity' => identical|likely|possible, 'reasons' => [...], 'items' => [[id, gramps_id, label, meta], ...]]
 */
/**
 * Dubletten einer Objektart ermitteln (kompatibel: alle Gruppen).
 * Fuer die Anzeige paginierter Seiten merge_duplicates_page() nutzen.
 */
function merge_find_duplicates(PDO $pdo, string $type, string $category = ''): array
{
    $res = merge_duplicates_page($pdo, $type, 0, 0, $category);
    return $res['groups'];
}

/**
 * Dubletten seitenweise ermitteln.
 * Rueckgabe: ['groups' => [...], 'total' => Gesamtzahl der Gruppen].
 * $limit <= 0 liefert alle Gruppen (Altverhalten).
 * $category filtert auf identisch/wahrscheinlich/moeglich (leer = alle).
 */
function merge_duplicates_page(PDO $pdo, string $type, int $limit = 0, int $offset = 0, string $category = ''): array
{
    if ($type === 'people') {
        return merge_find_duplicate_people_page($pdo, $limit, $offset, $category);
    }
    if ($type === 'families') {
        return merge_find_duplicate_families_page($pdo, $limit, $offset, $category);
    }
    if ($type === 'places') {
        return merge_find_duplicate_places_page($pdo, $limit, $offset, $category);
    }
    return ['groups' => [], 'total' => 0];
}

/**
 * Personen-Dubletten ueber den indexierten Namensschluessel (people.name_key).
 * Es werden nur die Gruppen der angefragten Seite geladen und aufbereitet;
 * bei gesetztem Kategorie-Filter werden zur korrekten Seitenzahl zuerst die
 * Schweregrade aller Namensgruppen ermittelt.
 */
function merge_find_duplicate_people_page(PDO $pdo, int $limit = 0, int $offset = 0, string $category = ''): array
{
    people_ensure_name_key($pdo);
    $category = merge_normalize_duplicate_category($category);
    $baseKeysSql = "SELECT name_key FROM people
             WHERE name_key <> ''
             GROUP BY name_key
            HAVING COUNT(*) >= 2
             ORDER BY name_key";

    if ($category === '') {
        $total = (int)$pdo->query(
            "SELECT COUNT(*) FROM (
                SELECT name_key FROM people
                 WHERE name_key <> ''
                 GROUP BY name_key
                HAVING COUNT(*) >= 2
             ) d"
        )->fetchColumn();
        if ($total === 0) {
            return ['groups' => [], 'total' => 0];
        }
        $sql = $baseKeysSql;
        if ($limit > 0) {
            $sql .= ' LIMIT ' . max(1, (int)$limit) . ' OFFSET ' . max(0, (int)$offset);
        }
        $keys = $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN);
    } else {
        $allKeys = $pdo->query($baseKeysSql)->fetchAll(PDO::FETCH_COLUMN);
        $matched = [];
        foreach (array_chunk($allKeys, 400) as $chunk) {
            $rowsChunk = merge_people_rows_for_keys($pdo, $chunk);
            foreach ($chunk as $key) {
                $members = $rowsChunk[(string)$key] ?? [];
                if (count($members) >= 2 && merge_people_group_severity($members) === $category) {
                    $matched[] = (string)$key;
                }
            }
        }
        $total = count($matched);
        if ($total === 0) {
            return ['groups' => [], 'total' => 0];
        }
        $keys = $limit > 0
            ? array_slice($matched, max(0, (int)$offset), max(1, (int)$limit))
            : $matched;
    }
    if (!$keys) {
        return ['groups' => [], 'total' => $total];
    }

    $rowsByKey = merge_people_rows_for_keys($pdo, $keys);

    $groups = [];
    foreach ($keys as $key) {
        $members = $rowsByKey[(string)$key] ?? [];
        if (count($members) < 2) {
            continue;
        }
        $reasons = [];
        $birthDates = array_values(array_unique(array_filter(array_map(static function ($m) {
            return (string)($m['birth_date'] ?? '');
        }, $members))));
        $deathDates = array_values(array_unique(array_filter(array_map(static function ($m) {
            return (string)($m['death_date'] ?? '');
        }, $members))));
        $birthPlaces = array_values(array_unique(array_filter(array_map(static function ($m) {
            return merge_norm_text((string)($m['birth_place'] ?? ''));
        }, $members))));
        $deathPlaces = array_values(array_unique(array_filter(array_map(static function ($m) {
            return merge_norm_text((string)($m['death_place'] ?? ''));
        }, $members))));
        $sexes = array_values(array_unique(array_filter(array_map(static function ($m) {
            return (string)($m['sex'] ?? '');
        }, $members))));

        if (count($birthDates) === 1) {
            $reasons[] = L('merge.reason_same_birth');
        }
        if (count($deathDates) === 1) {
            $reasons[] = L('merge.reason_same_death');
        }
        if (count($birthPlaces) === 1) {
            $reasons[] = L('merge.reason_same_birth_place');
        }
        if (count($deathPlaces) === 1) {
            $reasons[] = L('merge.reason_same_death_place');
        }
        if (count($sexes) === 1) {
            $reasons[] = L('merge.reason_same_sex');
        }

        $severity = merge_people_group_severity($members);
        $items = [];
        foreach ($members as $m) {
            $items[] = [
                'id'        => (int)$m['id'],
                'gramps_id' => (string)$m['gramps_id'],
                'label'     => merge_label($pdo, 'people', $m),
                'meta'      => merge_item_meta('people', $m),
            ];
        }
        $groups[] = ['severity' => $severity, 'reasons' => $reasons, 'items' => $items];
    }
    usort($groups, static function ($a, $b) {
        $order = ['identical' => 0, 'likely' => 1, 'possible' => 2];
        return ($order[$a['severity']] ?? 9) <=> ($order[$b['severity']] ?? 9);
    });
    return ['groups' => $groups, 'total' => $total];
}

function merge_find_duplicate_families_page(PDO $pdo, int $limit = 0, int $offset = 0, string $category = ''): array
{
    $category = merge_normalize_duplicate_category($category);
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
    $skeleton = [];
    foreach ($byKey as $members) {
        if (count($members) < 2) {
            continue;
        }
        $reasons = [];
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
        if ($samePair) {
            $reasons[] = L('merge.reason_same_spouses');
        }
        if ($sameChildren && $childSets[0] !== '') {
            $reasons[] = L('merge.reason_same_children');
        }
        if ($marriageDates && count(array_unique($marriageDates)) === 1) {
            $reasons[] = L('merge.reason_same_marriage_date');
        }
        if ($marriagePlaces && count(array_unique($marriagePlaces)) === 1) {
            $reasons[] = L('merge.reason_same_marriage_place');
        }
        if ($samePair && $sameChildren
            && (!$marriageDates || count(array_unique($marriageDates)) === 1)
            && (!$marriagePlaces || count(array_unique($marriagePlaces)) === 1)) {
            $severity = 'identical';
        } elseif ($samePair || ($sameChildren && $childSets[0] !== '')) {
            $severity = 'likely';
        } else {
            $severity = 'possible';
        }
        $skeleton[] = ['severity' => $severity, 'reasons' => $reasons, 'members' => $members];
    }
    if ($category !== '') {
        $skeleton = array_values(array_filter($skeleton, static function ($g) use ($category) {
            return $g['severity'] === $category;
        }));
    }
    usort($skeleton, static function ($a, $b) {
        $order = ['identical' => 0, 'likely' => 1, 'possible' => 2];
        return ($order[$a['severity']] ?? 9) <=> ($order[$b['severity']] ?? 9);
    });
    $total = count($skeleton);
    if ($total === 0) {
        return ['groups' => [], 'total' => 0];
    }
    $slice = $limit > 0
        ? array_slice($skeleton, max(0, $offset), max(1, $limit))
        : $skeleton;
    $groups = [];
    foreach ($slice as $g) {
        $items = [];
        foreach ($g['members'] as $m) {
            $items[] = [
                'id'        => (int)$m['id'],
                'gramps_id' => (string)$m['gramps_id'],
                'label'     => merge_label($pdo, 'families', $m),
                'meta'      => merge_item_meta('families', $m),
            ];
        }
        $groups[] = ['severity' => $g['severity'], 'reasons' => $g['reasons'], 'items' => $items];
    }
    return ['groups' => $groups, 'total' => $total];
}

function merge_find_duplicate_places_page(PDO $pdo, int $limit = 0, int $offset = 0, string $category = ''): array
{
    $category = merge_normalize_duplicate_category($category);
    $places = $pdo->query(
        'SELECT id, gramps_id, name, place_type, latitude, longitude, parent_id FROM places ORDER BY id'
    )->fetchAll(PDO::FETCH_ASSOC);
    $alt = [];
    $altRows = $pdo->query('SELECT place_id, name FROM place_alt_names ORDER BY place_id, id')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($altRows as $ar) {
        $alt[(int)$ar['place_id']][] = (string)$ar['name'];
    }
    $byId = [];
    foreach ($places as $p) {
        $p['_alt'] = $alt[(int)$p['id']] ?? [];
        $byId[(int)$p['id']] = $p;
    }
    // Union-Find ueber gemeinsame normalisierte Namen (Haupt- oder Alternativname)
    $parent = [];
    $find = function (int $x) use (&$parent, &$find): int {
        if (!isset($parent[$x])) {
            $parent[$x] = $x;
        }
        return $parent[$x] === $x ? $x : ($parent[$x] = $find($parent[$x]));
    };
    $union = function (int $a, int $b) use (&$parent, $find): void {
        $ra = $find($a);
        $rb = $find($b);
        if ($ra !== $rb) {
            $parent[$rb] = $ra;
        }
    };
    $nameMap = [];
    foreach ($byId as $pid => $p) {
        $names = array_merge([(string)$p['name']], $p['_alt']);
        foreach ($names as $nm) {
            $norm = merge_norm_text((string)$nm);
            if ($norm === '') {
                continue;
            }
            if (isset($nameMap[$norm])) {
                $union($nameMap[$norm], $pid);
            } else {
                $nameMap[$norm] = $pid;
            }
        }
    }
    $grouped = [];
    foreach ($byId as $pid => $p) {
        $root = $find($pid);
        $grouped[$root][] = $p;
    }
    $skeleton = [];
    foreach ($grouped as $members) {
        if (count($members) < 2) {
            continue;
        }
        $reasons = [];
        $names = array_values(array_unique(array_map(static function ($m) {
            return merge_norm_text((string)$m['name']);
        }, $members)));
        if (count($names) === 1) {
            $reasons[] = L('merge.reason_same_name');
        } else {
            $reasons[] = L('merge.reason_alt_name');
        }
        $types = array_values(array_unique(array_filter(array_map(static function ($m) {
            return merge_norm_text((string)($m['place_type'] ?? ''));
        }, $members))));
        if (count($types) === 1 && $types[0] !== '') {
            $reasons[] = L('merge.reason_same_type');
        }
        $parents = array_values(array_unique(array_map(static function ($m) {
            return (string)($m['parent_id'] ?? '');
        }, $members)));
        if (count($parents) === 1 && $parents[0] !== '') {
            $reasons[] = L('merge.reason_same_parent');
        }
        $closeCoords = false;
        $withCoords = array_values(array_filter($members, static function ($m) {
            return $m['latitude'] !== null && $m['longitude'] !== null;
        }));
        if (count($withCoords) >= 2) {
            $closeCoords = true;
            $lat0 = (float)$withCoords[0]['latitude'];
            $lng0 = (float)$withCoords[0]['longitude'];
            foreach ($withCoords as $m) {
                if (abs((float)$m['latitude'] - $lat0) > 0.02 || abs((float)$m['longitude'] - $lng0) > 0.02) {
                    $closeCoords = false;
                    break;
                }
            }
            if ($closeCoords) {
                $reasons[] = L('merge.reason_same_coords');
            }
        }
        $sameName = count($names) === 1;
        if ($sameName && count($types) <= 1 && count($parents) <= 1 && ($closeCoords || count($withCoords) === 0)) {
            if (count(array_unique(array_map(static function ($m) {
                return ($m['latitude'] ?? '') . '|' . ($m['longitude'] ?? '');
            }, $members))) === 1) {
                $severity = 'identical';
            } else {
                $severity = 'likely';
            }
        } elseif ($sameName && (count($types) === 1 || $closeCoords || count($parents) === 1)) {
            $severity = 'likely';
        } else {
            $severity = 'possible';
        }
        $skeleton[] = ['severity' => $severity, 'reasons' => $reasons, 'members' => $members];
    }
    if ($category !== '') {
        $skeleton = array_values(array_filter($skeleton, static function ($g) use ($category) {
            return $g['severity'] === $category;
        }));
    }
    usort($skeleton, static function ($a, $b) {
        $order = ['identical' => 0, 'likely' => 1, 'possible' => 2];
        return ($order[$a['severity']] ?? 9) <=> ($order[$b['severity']] ?? 9);
    });
    $total = count($skeleton);
    if ($total === 0) {
        return ['groups' => [], 'total' => 0];
    }
    $slice = $limit > 0
        ? array_slice($skeleton, max(0, $offset), max(1, $limit))
        : $skeleton;
    $groups = [];
    foreach ($slice as $g) {
        $items = [];
        foreach ($g['members'] as $m) {
            $items[] = [
                'id'        => (int)$m['id'],
                'gramps_id' => (string)$m['gramps_id'],
                'label'     => merge_label($pdo, 'places', $m),
                'meta'      => merge_item_meta('places', $m),
            ];
        }
        $groups[] = ['severity' => $g['severity'], 'reasons' => $g['reasons'], 'items' => $items];
    }
    return ['groups' => $groups, 'total' => $total];
}
