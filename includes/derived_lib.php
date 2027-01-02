<?php
/**
 * Konsistenzpruefung und gebuendelte Reparatur abgeleiteter Tabellen:
 * person_names, person_name_surnames, note_links, tag_links, event_participants.
 */

/** ref_type => Zieltabelle fuer generische Verknuepfungen (note_links/tag_links). */
function derived_ref_tables(): array
{
    return [
        'person'     => 'people',
        'family'     => 'families',
        'event'      => 'events',
        'place'      => 'places',
        'citation'   => 'citations',
        'source'     => 'sources',
        'repository' => 'repositories',
        'note'       => 'notes',
        'media'      => 'media',
        'tag'        => 'tags',
        'attribute'  => 'attributes',
    ];
}

/** Prueft die abgeleiteten Tabellen auf fehlende/orphaned Verknuepfungen. */
function derived_tables_audit(PDO $pdo): array
{
    $c = [
        'person_names_missing' => 0,
        'person_names_orphans' => 0,
        'person_names_no_primary' => 0,
        'person_name_surnames_orphans' => 0,
        'person_name_surnames_missing' => 0,
        'event_participants_orphans' => 0,
        'note_links_orphans' => 0,
        'tag_links_orphans' => 0,
    ];
    $safe = static function (callable $fn): int {
        try {
            return (int)$fn();
        } catch (Throwable $e) {
            return 0;
        }
    };
    $c['person_names_missing'] = $safe(static function () use ($pdo): int {
        return (int)$pdo->query(
            'SELECT COUNT(*) FROM people p
              LEFT JOIN person_names pn ON pn.person_id = p.id
             WHERE pn.id IS NULL'
        )->fetchColumn();
    });
    $c['person_names_orphans'] = $safe(static function () use ($pdo): int {
        return (int)$pdo->query(
            'SELECT COUNT(*) FROM person_names pn
              LEFT JOIN people p ON p.id = pn.person_id
             WHERE p.id IS NULL'
        )->fetchColumn();
    });
    $c['person_names_no_primary'] = $safe(static function () use ($pdo): int {
        return (int)$pdo->query(
            'SELECT COUNT(*) FROM (
                SELECT person_id FROM person_names
                 GROUP BY person_id
                HAVING SUM(is_primary = 1) = 0
             ) d'
        )->fetchColumn();
    });
    $c['person_name_surnames_orphans'] = $safe(static function () use ($pdo): int {
        return (int)$pdo->query(
            'SELECT COUNT(*) FROM person_name_surnames s
              LEFT JOIN person_names pn ON pn.id = s.name_id
             WHERE pn.id IS NULL'
        )->fetchColumn();
    });
    $c['person_name_surnames_missing'] = $safe(static function () use ($pdo): int {
        return (int)$pdo->query(
            "SELECT COUNT(*) FROM person_names pn
              LEFT JOIN person_name_surnames s ON s.name_id = pn.id
             WHERE pn.is_primary = 1 AND pn.surname <> '' AND s.id IS NULL"
        )->fetchColumn();
    });
    $c['event_participants_orphans'] = $safe(static function () use ($pdo): int {
        $a = (int)$pdo->query(
            'SELECT COUNT(*) FROM event_participants ep
              LEFT JOIN events e ON e.id = ep.event_id WHERE e.id IS NULL'
        )->fetchColumn();
        $b = (int)$pdo->query(
            'SELECT COUNT(*) FROM event_participants ep
              LEFT JOIN people p ON p.id = ep.person_id WHERE p.id IS NULL'
        )->fetchColumn();
        return $a + $b;
    });
    $noteOrphans = $safe(static function () use ($pdo): int {
        return (int)$pdo->query(
            'SELECT COUNT(*) FROM note_links l
              LEFT JOIN notes n ON n.id = l.note_id WHERE n.id IS NULL'
        )->fetchColumn();
    });
    foreach (derived_ref_tables() as $rt => $table) {
        $noteOrphans += $safe(static function () use ($pdo, $rt, $table): int {
            $st = $pdo->prepare(
                'SELECT COUNT(*) FROM note_links l
                  LEFT JOIN `' . $table . '` t ON t.id = l.ref_id
                 WHERE l.ref_type = ? AND t.id IS NULL'
            );
            $st->execute([$rt]);
            return (int)$st->fetchColumn();
        });
    }
    $c['note_links_orphans'] = $noteOrphans;

    $tagOrphans = $safe(static function () use ($pdo): int {
        return (int)$pdo->query(
            'SELECT COUNT(*) FROM tag_links l
              LEFT JOIN tags t ON t.id = l.tag_id WHERE t.id IS NULL'
        )->fetchColumn();
    });
    foreach (derived_ref_tables() as $rt => $table) {
        $tagOrphans += $safe(static function () use ($pdo, $rt, $table): int {
            $st = $pdo->prepare(
                'SELECT COUNT(*) FROM tag_links l
                  LEFT JOIN `' . $table . '` t ON t.id = l.ref_id
                 WHERE l.ref_type = ? AND t.id IS NULL'
            );
            $st->execute([$rt]);
            return (int)$st->fetchColumn();
        });
    }
    $c['tag_links_orphans'] = $tagOrphans;
    $issues = array_sum($c);
    return ['ok' => $issues === 0, 'issues' => $issues, 'counts' => $c];
}

/**
 * Gebuendelte Orphan-Bereinigung (nur Loeschen, ohne Neuaufbau) - fuer den
 * Abschluss von Merge/Import gedacht; set-basierte DELETEs statt Einzelzeilen.
 */
function derived_tables_prune_orphans(PDO $pdo): array
{
    $out = [
        'note_links_deleted' => 0, 'tag_links_deleted' => 0,
        'event_participants_deleted' => 0, 'person_name_surnames_deleted' => 0,
        'person_names_deleted' => 0,
    ];
    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $run = static function (string $sql) use ($pdo): int {
            $n = $pdo->exec($sql);
            return $n === false ? 0 : (int)$n;
        };
        $out['note_links_deleted'] += $run(
            'DELETE l FROM note_links l LEFT JOIN notes n ON n.id = l.note_id WHERE n.id IS NULL'
        );
        $out['tag_links_deleted'] += $run(
            'DELETE l FROM tag_links l LEFT JOIN tags t ON t.id = l.tag_id WHERE t.id IS NULL'
        );
        foreach (derived_ref_tables() as $rt => $table) {
            $st = $pdo->prepare(
                'DELETE l FROM note_links l LEFT JOIN `' . $table . '` t ON t.id = l.ref_id
                 WHERE l.ref_type = ? AND t.id IS NULL'
            );
            $st->execute([$rt]);
            $out['note_links_deleted'] += $st->rowCount();
            $st = $pdo->prepare(
                'DELETE l FROM tag_links l LEFT JOIN `' . $table . '` t ON t.id = l.ref_id
                 WHERE l.ref_type = ? AND t.id IS NULL'
            );
            $st->execute([$rt]);
            $out['tag_links_deleted'] += $st->rowCount();
        }
        $out['event_participants_deleted'] += $run(
            'DELETE ep FROM event_participants ep LEFT JOIN events e ON e.id = ep.event_id WHERE e.id IS NULL'
        );
        $out['event_participants_deleted'] += $run(
            'DELETE ep FROM event_participants ep LEFT JOIN people p ON p.id = ep.person_id WHERE p.id IS NULL'
        );
        $out['person_name_surnames_deleted'] += $run(
            'DELETE s FROM person_name_surnames s LEFT JOIN person_names pn ON pn.id = s.name_id WHERE pn.id IS NULL'
        );
        $out['person_names_deleted'] += $run(
            'DELETE pn FROM person_names pn LEFT JOIN people p ON p.id = pn.person_id WHERE p.id IS NULL'
        );
        if ($ownTx) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return $out;
}

/**
 * Repariert die abgeleiteten Tabellen gebuendelt (set-basierte DELETEs/INSERTs):
 * entfernt Orphans, legt fehlende Primaernamen an, setzt fehlende is_primary-
 * Flags und fehlende Primaer-Nachnamen. Bestehende Alternativnamen bleiben
 * unangetastet.
 */
function derived_tables_rebuild(PDO $pdo): array
{
    $before = derived_tables_audit($pdo);
    $r = [
        'note_links_deleted' => 0,
        'tag_links_deleted' => 0,
        'event_participants_deleted' => 0,
        'person_names_deleted' => 0,
        'person_name_surnames_deleted' => 0,
        'person_names_added' => 0,
        'person_names_primary_fixed' => 0,
        'person_name_surnames_added' => 0,
    ];
    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $run = static function (string $sql) use ($pdo): int {
            $n = $pdo->exec($sql);
            return $n === false ? 0 : (int)$n;
        };
        // Generische Verknuepfungen: fehlende Notiz/Tag oder fehlendes Zielobjekt.
        $r['note_links_deleted'] += $run(
            'DELETE l FROM note_links l LEFT JOIN notes n ON n.id = l.note_id WHERE n.id IS NULL'
        );
        $r['tag_links_deleted'] += $run(
            'DELETE l FROM tag_links l LEFT JOIN tags t ON t.id = l.tag_id WHERE t.id IS NULL'
        );
        foreach (derived_ref_tables() as $rt => $table) {
            $st = $pdo->prepare(
                'DELETE l FROM note_links l
                  LEFT JOIN `' . $table . '` t ON t.id = l.ref_id
                 WHERE l.ref_type = ? AND t.id IS NULL'
            );
            $st->execute([$rt]);
            $r['note_links_deleted'] += $st->rowCount();
            $st = $pdo->prepare(
                'DELETE l FROM tag_links l
                  LEFT JOIN `' . $table . '` t ON t.id = l.ref_id
                 WHERE l.ref_type = ? AND t.id IS NULL'
            );
            $st->execute([$rt]);
            $r['tag_links_deleted'] += $st->rowCount();
        }
        $r['event_participants_deleted'] += $run(
            'DELETE ep FROM event_participants ep
              LEFT JOIN events e ON e.id = ep.event_id WHERE e.id IS NULL'
        );
        $r['event_participants_deleted'] += $run(
            'DELETE ep FROM event_participants ep
              LEFT JOIN people p ON p.id = ep.person_id WHERE p.id IS NULL'
        );
        $r['person_name_surnames_deleted'] += $run(
            'DELETE s FROM person_name_surnames s
              LEFT JOIN person_names pn ON pn.id = s.name_id WHERE pn.id IS NULL'
        );
        $r['person_names_deleted'] += $run(
            'DELETE pn FROM person_names pn
              LEFT JOIN people p ON p.id = pn.person_id WHERE p.id IS NULL'
        );

        // Fehlende Primaernamen aus people anlegen.
        $r['person_names_added'] += $run(
            "INSERT INTO person_names (person_id, name_type, given_names, surname, prefix, is_primary)
             SELECT p.id, 'Birth', p.given_name, p.surname, p.prefix, 1
               FROM people p
               LEFT JOIN person_names pn ON pn.person_id = p.id
              WHERE pn.id IS NULL"
        );
        // Personen mit Namen, aber ohne is_primary=1: ersten Namen markieren.
        $fixRows = $pdo->query(
            'SELECT MIN(id) AS id FROM person_names
              GROUP BY person_id
             HAVING SUM(is_primary = 1) = 0'
        )->fetchAll(PDO::FETCH_COLUMN);
        if ($fixRows) {
            $st = $pdo->prepare('UPDATE person_names SET is_primary = 1 WHERE id = ?');
            foreach ($fixRows as $nid) {
                $st->execute([(int)$nid]);
                $r['person_names_primary_fixed'] += $st->rowCount();
            }
        }
        // Fehlenden Primaer-Nachnamen fuer Primaernamen ergaenzen.
        $r['person_name_surnames_added'] += $run(
            "INSERT INTO person_name_surnames (name_id, ord, surname, prefix, is_primary, derivation)
             SELECT pn.id, 0, pn.surname, pn.prefix, 1, ''
               FROM person_names pn
               LEFT JOIN person_name_surnames s ON s.name_id = pn.id
              WHERE pn.is_primary = 1 AND pn.surname <> '' AND s.id IS NULL"
        );
        if ($ownTx) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    if (function_exists('app_cache_clear')) {
        app_cache_clear();
    }
    $after = derived_tables_audit($pdo);
    return ['ok' => $after['ok'], 'repaired' => $r, 'before' => $before, 'after' => $after];
}
