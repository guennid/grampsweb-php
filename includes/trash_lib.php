<?php
/**
 * Papierkorb fuer geloeschte Gramps-Objekte.
 *
 * Beim Loeschen wird das Objekt samt kaskadierter Unterdaten und
 * Verknuepfungen als JSON-Schnappschuss in der Tabelle `trash` abgelegt.
 * Jeder Benutzer sieht und verwaltet seinen eigenen Papierkorb; Admins
 * sehen und verwalten die Papierkoerbe aller Benutzer.
 *
 * Wiederherstellen legt das Objekt mit seiner urspruenglichen internen ID
 * und Gramps-ID wieder an, damit externe Verweise (z. B. Notiz-/Tag-Links)
 * wieder zusammenfinden. Existiert die ID oder Gramps-ID bereits, wird
 * nicht wiederhergestellt.
 */

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/crud_config.php';

/** Legt die Papierkorb-Tabelle bei Bedarf an. */
function trash_ensure_schema(?PDO $pdo = null): void
{
    static $done = [];
    $pdo = $pdo ?: db();
    $key = spl_object_id($pdo);
    if (!empty($done[$key])) {
        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `trash` (
            `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
            `user_id` int(10) unsigned NOT NULL DEFAULT 0,
            `user_name` varchar(100) NOT NULL DEFAULT \'\',
            `object_type` varchar(50) NOT NULL,
            `object_id` int(10) unsigned NOT NULL,
            `gramps_id` varchar(100) NOT NULL DEFAULT \'\',
            `label` varchar(255) NOT NULL DEFAULT \'\',
            `payload` mediumtext NOT NULL,
            `deleted_at` datetime NOT NULL DEFAULT current_timestamp(),
            PRIMARY KEY (`id`),
            KEY `idx_trash_user` (`user_id`,`deleted_at`),
            KEY `idx_trash_type` (`object_type`),
            KEY `idx_trash_deleted` (`deleted_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
    );
    $done[$key] = true;
}

/** Singular-Schluessel fuer ref_type/obj_type-Tabellen (z. B. people -> person). */
function trash_singular_type(string $type): string
{
    $map = [
        'people'       => 'person',
        'families'     => 'family',
        'events'       => 'event',
        'places'       => 'place',
        'sources'      => 'source',
        'citations'    => 'citation',
        'repositories' => 'repository',
        'notes'        => 'note',
        'media'        => 'media',
    ];
    return $map[$type] ?? $type;
}

/** Anzeigename des handelnden Benutzers fuer das Aenderungsprotokoll. */
function trash_user_name(array $user): string
{
    $name = trim((string)($user['display_name'] ?? ''));
    if ($name === '') {
        $name = trim((string)($user['username'] ?? ''));
    }
    return $name !== '' ? $name : 'System';
}

/** Darf der Benutzer diesen Papierkorb-Eintrag verwalten? */
function trash_can_manage(array $entry, array $user): bool
{
    if (($user['role'] ?? '') === 'admin') {
        return true;
    }
    $uid = (int)($user['id'] ?? 0);
    return $uid > 0 && $uid === (int)($entry['user_id'] ?? -1);
}

/** Aenderungseintrag direkt ueber die uebergebene PDO-Verbindung schreiben. */
function trash_log_change(PDO $pdo, string $type, int $objectId, string $label, string $action, string $changedBy): void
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
        // Protokoll ist nicht kritisch fuer die eigentliche Aktion
    }
}

/** Fremdschluessel-Metadaten aus information_schema (gecacht je Verbindung). */
function trash_fk_map(PDO $pdo): array
{
    static $cache = [];
    $key = spl_object_id($pdo);
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    $sql = "SELECT k.TABLE_NAME AS child_table,
                   k.COLUMN_NAME AS child_col,
                   k.REFERENCED_TABLE_NAME AS parent_table,
                   k.REFERENCED_COLUMN_NAME AS parent_col,
                   r.DELETE_RULE AS delete_rule,
                   k.CONSTRAINT_NAME AS cname
              FROM information_schema.KEY_COLUMN_USAGE k
              JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
               AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
               AND r.TABLE_NAME = k.TABLE_NAME
             WHERE k.TABLE_SCHEMA = DATABASE()
               AND k.REFERENCED_TABLE_NAME IS NOT NULL
             ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION";
    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

    $groups = [];
    foreach ($rows as $r) {
        $gkey = $r['child_table'] . "\0" . $r['cname'];
        if (!isset($groups[$gkey])) {
            $groups[$gkey] = [
                'child_table' => $r['child_table'],
                'parent_table' => $r['parent_table'],
                'rule' => strtoupper((string)$r['delete_rule']),
                'child_cols' => [],
                'parent_cols' => [],
            ];
        }
        $groups[$gkey]['child_cols'][] = $r['child_col'];
        $groups[$gkey]['parent_cols'][] = $r['parent_col'];
    }
    $byParent = [];
    $byChild  = [];
    foreach ($groups as $g) {
        $byParent[$g['parent_table']][] = $g;
        $byChild[$g['child_table']][] = $g;
    }
    $cache[$key] = ['byParent' => $byParent, 'byChild' => $byChild];
    return $cache[$key];
}

/** Spalten der Primaerschluessel einer Tabelle. */
function trash_pk_cols(PDO $pdo, string $table): array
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

/** Spalteninfo (Name => IS_NULLABLE) einer Tabelle. */
function trash_table_columns(PDO $pdo, string $table): array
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

/** Tabellen-/Spaltenname fuer SQL absichern. */
function trash_sql_ident(string $name): string
{
    if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
        throw new RuntimeException('Ungueltiger SQL-Bezeichner: ' . $name);
    }
    return '`' . $name . '`';
}

/**
 * Zeilen einer Kindtabelle holen, deren Fremdschluesselspalten zu den
 * uebergebenen Elternzeilen passen.
 */
function trash_fetch_child_rows(PDO $pdo, string $childTable, array $childCols, array $parentCols, array $parentRows): array
{
    $tuples = [];
    foreach ($parentRows as $prow) {
        $vals = [];
        $ok = true;
        foreach ($parentCols as $pc) {
            if (!array_key_exists($pc, $prow) || $prow[$pc] === null) {
                $ok = false;
                break;
            }
            $vals[] = $prow[$pc];
        }
        if ($ok) {
            $tuples[json_encode($vals)] = $vals;
        }
    }
    if (!$tuples) {
        return [];
    }
    $ct = trash_sql_ident($childTable);
    $params = [];
    if (count($childCols) === 1) {
        $c = trash_sql_ident($childCols[0]);
        $ph = [];
        foreach ($tuples as $vals) {
            $ph[] = '?';
            $params[] = $vals[0];
        }
        $sql = "SELECT * FROM $ct WHERE $c IN (" . implode(',', $ph) . ')';
    } else {
        $colsSql = implode(', ', array_map('trash_sql_ident', $childCols));
        $rowPh = [];
        foreach ($tuples as $vals) {
            $rowPh[] = '(' . implode(',', array_fill(0, count($vals), '?')) . ')';
            foreach ($vals as $v) {
                $params[] = $v;
            }
        }
        $sql = "SELECT * FROM $ct WHERE ($colsSql) IN (" . implode(',', $rowPh) . ')';
    }
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Schnappschuss eines Objekts vor dem Loeschen erzeugen.
 * Rueckgabe null, wenn das Objekt nicht existiert.
 */
function trash_snapshot(PDO $pdo, string $type, int $id): ?array
{
    $types = crud_types();
    if (!isset($types[$type])) {
        throw new RuntimeException('Unbekannter Objekttyp: ' . $type);
    }
    $table = $types[$type]['table'];
    $st = $pdo->prepare('SELECT * FROM ' . trash_sql_ident($table) . ' WHERE id = ?');
    $st->execute([$id]);
    $main = $st->fetch(PDO::FETCH_ASSOC);
    if (!$main) {
        return null;
    }

    $payload = [
        'version'  => 1,
        'type'     => $type,
        'table'    => $table,
        'main'     => $main,
        'cascades' => [],
        'setnulls' => [],
        'loose'    => [],
    ];

    $fkMap = trash_fk_map($pdo);
    $byParent = $fkMap['byParent'];

    // 1) Kaskadierend geloeschte Unterdaten (rekursiv, Eltern vor Kindern)
    $seen = [];
    $cascadeIndex = [];
    $cascadeTables = [];
    $queue = [[$table, [$main]]];
    while ($queue) {
        $item = array_shift($queue);
        $ptable = $item[0];
        $prows  = $item[1];
        foreach (($byParent[$ptable] ?? []) as $fk) {
            if ($fk['rule'] !== 'CASCADE') {
                continue;
            }
            $child = $fk['child_table'];
            $rows = trash_fetch_child_rows($pdo, $child, $fk['child_cols'], $fk['parent_cols'], $prows);
            $newRows = [];
            foreach ($rows as $r) {
                $fp = json_encode($r);
                if ($fp === false) {
                    continue;
                }
                if (isset($seen[$child][$fp])) {
                    continue;
                }
                $seen[$child][$fp] = true;
                $newRows[] = $r;
            }
            if (!$newRows) {
                continue;
            }
            $cascadeTables[$child] = true;
            if (!isset($cascadeIndex[$child])) {
                $cascadeIndex[$child] = count($payload['cascades']);
                $payload['cascades'][] = ['table' => $child, 'rows' => []];
            }
            $idx = $cascadeIndex[$child];
            foreach ($newRows as $r) {
                $payload['cascades'][$idx]['rows'][] = $r;
            }
            $queue[] = [$child, $newRows];
        }
    }

    // 2) Fremdschluessel mit ON DELETE SET NULL: alte Verknuepfungen merken
    foreach (($byParent[$table] ?? []) as $fk) {
        if ($fk['rule'] !== 'SET NULL' || count($fk['child_cols']) !== 1) {
            continue;
        }
        $child = $fk['child_table'];
        if (isset($cascadeTables[$child])) {
            continue; // Zeilen werden ohnehin kaskadierend geloescht/gesichert
        }
        $pk = trash_pk_cols($pdo, $child);
        if (!$pk) {
            continue;
        }
        $parentCol = $fk['parent_cols'][0];
        if (!array_key_exists($parentCol, $main) || $main[$parentCol] === null) {
            continue;
        }
        $childCol = $fk['child_cols'][0];
        $cols = array_values(array_unique(array_merge($pk, [$childCol])));
        $colsSql = implode(', ', array_map('trash_sql_ident', $cols));
        $sql = 'SELECT ' . $colsSql . ' FROM ' . trash_sql_ident($child)
             . ' WHERE ' . trash_sql_ident($childCol) . ' = ?';
        $st = $pdo->prepare($sql);
        $st->execute([$main[$parentCol]]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if ($rows) {
            $payload['setnulls'][] = [
                'table' => $child,
                'pk'    => $pk,
                'col'   => $childCol,
                'rows'  => $rows,
            ];
        }
    }

    // 3) Lose Verknuepfungen ohne Fremdschluessel (Attribute, URLs, Tags,
    //    Notiz-Links, Medien-Objrefs, Lesezeichen)
    $singular = trash_singular_type($type);
    $looseDefs = [
        ['attributes',     'ref_type', 'ref_id', $singular],
        ['urls',           'ref_type', 'ref_id', $singular],
        ['tag_links',      'ref_type', 'ref_id', $singular],
        ['note_links',     'ref_type', 'ref_id', $singular],
        ['object_objrefs', 'obj_type', 'obj_id', $singular],
        ['bookmarks',      'obj_type', 'obj_id', $type],
    ];
    foreach ($looseDefs as $def) {
        list($ltable, $typeCol, $idCol, $typeVal) = $def;
        try {
            $sql = 'SELECT * FROM ' . trash_sql_ident($ltable)
                 . ' WHERE ' . trash_sql_ident($typeCol) . ' = ? AND ' . trash_sql_ident($idCol) . ' = ?';
            $st = $pdo->prepare($sql);
            $st->execute([$typeVal, $id]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            if ($rows) {
                $payload['loose'][] = ['table' => $ltable, 'rows' => $rows];
            }
        } catch (Throwable $e) {
            // Tabelle existiert in alten Installationen evtl. nicht
        }
    }

    return $payload;
}

/** Lose Verknuepfungen eines Objekts entfernen (z. B. beim endgueltigen Loeschen). */
function trash_delete_loose_refs(PDO $pdo, string $type, int $id): void
{
    $singular = trash_singular_type($type);
    $looseDefs = [
        ['attributes',     'ref_type', 'ref_id', $singular],
        ['urls',           'ref_type', 'ref_id', $singular],
        ['tag_links',      'ref_type', 'ref_id', $singular],
        ['note_links',     'ref_type', 'ref_id', $singular],
        ['object_objrefs', 'obj_type', 'obj_id', $singular],
        ['bookmarks',      'obj_type', 'obj_id', $type],
    ];
    foreach ($looseDefs as $def) {
        list($ltable, $typeCol, $idCol, $typeVal) = $def;
        try {
            $sql = 'DELETE FROM ' . trash_sql_ident($ltable)
                 . ' WHERE ' . trash_sql_ident($typeCol) . ' = ? AND ' . trash_sql_ident($idCol) . ' = ?';
            $st = $pdo->prepare($sql);
            $st->execute([$typeVal, $id]);
        } catch (Throwable $e) {
            // Tabelle fehlt: nichts zu tun
        }
    }
}

/** Zeile mit allen Spalten (oder INSERT IGNORE) einfuegen. */
function trash_insert_row(PDO $pdo, string $table, array $row, bool $ignore = false): void
{
    if (!$row) {
        return;
    }
    $cols = array_keys($row);
    $colsSql = implode(', ', array_map('trash_sql_ident', $cols));
    $ph = implode(', ', array_fill(0, count($cols), '?'));
    $sql = ($ignore ? 'INSERT IGNORE INTO ' : 'INSERT INTO ') . trash_sql_ident($table)
         . ' (' . $colsSql . ') VALUES (' . $ph . ')';
    $pdo->prepare($sql)->execute(array_values($row));
}

/**
 * Optionale Fremdschluessel der Hauptzeile leeren, wenn das Zielobjekt
 * nicht mehr existiert (wirft sonst beim Wiederherstellen einen FK-Fehler).
 */
function trash_null_missing_refs(PDO $pdo, string $table, array $row): array
{
    $fkMap = trash_fk_map($pdo);
    $colsInfo = trash_table_columns($pdo, $table);
    foreach (($fkMap['byChild'][$table] ?? []) as $fk) {
        if (count($fk['child_cols']) !== 1) {
            continue;
        }
        $col = $fk['child_cols'][0];
        if (!array_key_exists($col, $row) || $row[$col] === null || $row[$col] === '') {
            continue;
        }
        $refTable = $fk['parent_table'];
        $refCol = $fk['parent_cols'][0];
        try {
            $st = $pdo->prepare(
                'SELECT 1 FROM ' . trash_sql_ident($refTable)
                . ' WHERE ' . trash_sql_ident($refCol) . ' = ? LIMIT 1'
            );
            $st->execute([$row[$col]]);
            if ($st->fetchColumn() !== false) {
                continue;
            }
        } catch (Throwable $e) {
            continue;
        }
        if (!empty($colsInfo[$col])) {
            $row[$col] = null;
        }
    }
    return $row;
}

/** Papierkorb-Eintrag anhand der ID laden. */
function trash_fetch_entry(PDO $pdo, int $trashId): ?array
{
    $st = $pdo->prepare('SELECT * FROM trash WHERE id = ?');
    $st->execute([$trashId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Objekt in den Papierkorb verschieben.
 * Rueckgabe: ID des Papierkorb-Eintrags (0, wenn das Objekt nicht existiert).
 */
function trash_delete_object(PDO $pdo, string $type, int $id, ?array $user = null): int
{
    $types = crud_types();
    if (!isset($types[$type]) || $id <= 0) {
        return 0;
    }
    if ($user === null) {
        $user = ['id' => 0, 'username' => 'System', 'display_name' => 'System', 'role' => ''];
    }
    trash_ensure_schema($pdo);
    $table = $types[$type]['table'];
    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $payload = trash_snapshot($pdo, $type, $id);
        if ($payload === null) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return 0;
        }
        $main = $payload['main'];
        $label = crud_label($type, $main);
        $grampsId = (string)($main['gramps_id'] ?? '');

        $pdo->prepare('DELETE FROM ' . trash_sql_ident($table) . ' WHERE id = ?')->execute([$id]);
        trash_delete_loose_refs($pdo, $type, $id);

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new RuntimeException('Schnappschuss konnte nicht serialisiert werden.');
        }
        $st = $pdo->prepare(
            'INSERT INTO trash (user_id, user_name, object_type, object_id, gramps_id, label, payload, deleted_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW())'
        );
        $st->execute([
            max(0, (int)($user['id'] ?? 0)),
            trash_user_name($user),
            $type,
            $id,
            $grampsId,
            mb_substr($label, 0, 255),
            $json,
        ]);
        $trashId = (int)$pdo->lastInsertId();
        trash_log_change($pdo, $type, $id, $label, 'Geloescht', trash_user_name($user));

        if ($ownTx) {
            $pdo->commit();
        }
        app_cache_clear();
        return $trashId;
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw new RuntimeException($e->getMessage(), 0, $e);
    }
}

/**
 * Papierkorb-Eintrag wiederherstellen.
 * Wirft RuntimeException bei fehlendem Zugriff, Konflikt oder Fehlern.
 */
function trash_restore(PDO $pdo, int $trashId, array $user): void
{
    trash_ensure_schema($pdo);
    $entry = trash_fetch_entry($pdo, $trashId);
    if (!$entry) {
        throw new RuntimeException(L('trash.err_not_found'));
    }
    if (!trash_can_manage($entry, $user)) {
        throw new RuntimeException(L('trash.err_access'));
    }
    $type = (string)$entry['object_type'];
    $types = crud_types();
    if (!isset($types[$type])) {
        throw new RuntimeException(L('trash.err_corrupt'));
    }
    $table = $types[$type]['table'];
    $payload = json_decode((string)$entry['payload'], true);
    if (!is_array($payload) || empty($payload['main']) || !is_array($payload['main'])) {
        throw new RuntimeException(L('trash.err_corrupt'));
    }

    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $main = $payload['main'];
        $mainId = (int)($main['id'] ?? 0);
        $grampsId = (string)($main['gramps_id'] ?? '');

        // Konflikt: gleiche interne ID oder gleiche Gramps-ID existiert bereits
        $st = $pdo->prepare(
            'SELECT 1 FROM ' . trash_sql_ident($table) . ' WHERE id = ? OR gramps_id = ? LIMIT 1'
        );
        $st->execute([$mainId, $grampsId]);
        if ($st->fetchColumn() !== false) {
            throw new RuntimeException(L('trash.err_conflict'));
        }

        $main = trash_null_missing_refs($pdo, $table, $main);
        trash_insert_row($pdo, $table, $main, false);

        // Kaskadierte Unterdaten in gespeicherter Reihenfolge (Eltern vor Kindern)
        foreach (($payload['cascades'] ?? []) as $grp) {
            if (empty($grp['table']) || empty($grp['rows']) || !is_array($grp['rows'])) {
                continue;
            }
            $ctable = (string)$grp['table'];
            trash_sql_ident($ctable); // validieren
            foreach ($grp['rows'] as $row) {
                if (is_array($row)) {
                    trash_insert_row($pdo, $ctable, $row, true);
                }
            }
        }

        // Lose Verknuepfungen
        foreach (($payload['loose'] ?? []) as $grp) {
            if (empty($grp['table']) || empty($grp['rows']) || !is_array($grp['rows'])) {
                continue;
            }
            $ltable = (string)$grp['table'];
            trash_sql_ident($ltable);
            foreach ($grp['rows'] as $row) {
                if (is_array($row)) {
                    trash_insert_row($pdo, $ltable, $row, true);
                }
            }
        }

        // Zuvor durch ON DELETE SET NULL geloeste Verknuepfungen wiederherstellen,
        // sofern die Spalte noch leer ist.
        foreach (($payload['setnulls'] ?? []) as $sn) {
            if (empty($sn['table']) || empty($sn['col']) || empty($sn['pk']) || empty($sn['rows'])) {
                continue;
            }
            $stable = (string)$sn['table'];
            $col = (string)$sn['col'];
            $pkCols = (array)$sn['pk'];
            $setSql = trash_sql_ident($col) . ' = ?';
            $where = [trash_sql_ident($col) . ' IS NULL'];
            foreach ($pkCols as $pc) {
                $where[] = trash_sql_ident((string)$pc) . ' = ?';
            }
            $sql = 'UPDATE ' . trash_sql_ident($stable) . ' SET ' . $setSql
                 . ' WHERE ' . implode(' AND ', $where);
            $upd = $pdo->prepare($sql);
            foreach ($sn['rows'] as $row) {
                if (!is_array($row) || !array_key_exists($col, $row)) {
                    continue;
                }
                $params = [$row[$col]];
                $ok = true;
                foreach ($pkCols as $pc) {
                    if (!array_key_exists((string)$pc, $row)) {
                        $ok = false;
                        break;
                    }
                    $params[] = $row[(string)$pc];
                }
                if (!$ok) {
                    continue;
                }
                try {
                    $upd->execute($params);
                } catch (Throwable $e) {
                    // Verknuepfung nicht mehr herstellbar (z. B. Ziel fehlt) - ignorieren
                }
            }
        }

        $pdo->prepare('DELETE FROM trash WHERE id = ?')->execute([$trashId]);
        trash_log_change(
            $pdo, $type, (int)($main['id'] ?? $mainId),
            crud_label($type, $main), 'Wiederhergestellt', trash_user_name($user)
        );

        if ($ownTx) {
            $pdo->commit();
        }
        app_cache_clear();
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw new RuntimeException($e->getMessage(), 0, $e);
    }
}

/**
 * Papierkorb-Eintrag endgueltig loeschen (inkl. Medien-Datei, falls frei).
 */
function trash_purge(PDO $pdo, int $trashId, array $user, ?string $mediaDir = null): void
{
    trash_ensure_schema($pdo);
    $entry = trash_fetch_entry($pdo, $trashId);
    if (!$entry) {
        throw new RuntimeException(L('trash.err_not_found'));
    }
    if (!trash_can_manage($entry, $user)) {
        throw new RuntimeException(L('trash.err_access'));
    }
    $type = (string)$entry['object_type'];
    $objectId = (int)$entry['object_id'];
    $label = (string)$entry['label'];
    $mediaFile = '';
    $payload = json_decode((string)$entry['payload'], true);
    if (is_array($payload) && isset($payload['main']) && is_array($payload['main'])) {
        if ($type === 'media') {
            $mediaFile = trim((string)($payload['main']['file_name'] ?? ''));
        }
    }

    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $pdo->prepare('DELETE FROM trash WHERE id = ?')->execute([$trashId]);
        if (isset(crud_types()[$type])) {
            trash_delete_loose_refs($pdo, $type, $objectId);
        }
        // Endgueltig geloeschtes Objekt: verwaiste WebSync-Handle-Zuordnung entfernen.
        $gid = (string)($entry['gramps_id'] ?? '');
        if ($gid === '' && is_array($payload) && isset($payload['main']) && is_array($payload['main'])) {
            $gid = (string)($payload['main']['gramps_id'] ?? '');
        }
        if ($gid !== '') {
            sync_handles_delete_for_object($pdo, $type, $gid);
        }
        trash_log_change($pdo, $type, $objectId, $label, 'Endgueltig geloescht', trash_user_name($user));
        if ($ownTx) {
            $pdo->commit();
        }
        app_cache_clear();
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw new RuntimeException($e->getMessage(), 0, $e);
    }

    // Medien-Datei erst nach erfolgreichem Entfernen des Eintrags loeschen;
    // andere aktive Medien oder Papierkorb-Eintraege schuetzen die Datei.
    if ($mediaFile !== '') {
        media_delete_file_if_unreferenced($pdo, $mediaFile, $mediaDir);
    }
}

/**
 * Papierkorb leeren. Fuer Nicht-Admins wird immer der eigene Papierkorb
 * geleert; Admins koennen optional auf einen Benutzer einschraenken.
 * Rueckgabe: Anzahl endgueltig geloeschter Eintraege.
 */
function trash_empty(PDO $pdo, array $user, ?int $ownerId = null, ?string $mediaDir = null): int
{
    trash_ensure_schema($pdo);
    $isAdmin = ($user['role'] ?? '') === 'admin';
    $uid = (int)($user['id'] ?? 0);
    if (!$isAdmin) {
        $ownerId = $uid;
    }
    if ($ownerId !== null) {
        $st = $pdo->prepare('SELECT id FROM trash WHERE user_id = ? ORDER BY id');
        $st->execute([$ownerId]);
    } else {
        $st = $pdo->query('SELECT id FROM trash ORDER BY id');
    }
    $ids = $st->fetchAll(PDO::FETCH_COLUMN);
    $count = 0;
    foreach ($ids as $tid) {
        trash_purge($pdo, (int)$tid, $user, $mediaDir);
        $count++;
    }
    return $count;
}
