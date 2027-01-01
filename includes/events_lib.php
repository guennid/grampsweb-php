<?php
/**
 * Ereignis-Bibliothek.
 *
 * Ereignisse sind die einzige Quelle der Wahrheit fuer Geburt, Tod und
 * Heirat. Die flachen birth/death/marriage-Spalten in people und families
 * sind nur ein automatisch abgeleiteter Cache fuer
 * Anzeige und Suche und werden von hier aus nachgefuehrt.
 *
 * Kanonische Ereignistypen sind die englischen Gramps-XML-Strings
 * ("Birth", "Death", "Marriage", ...), damit der Gramps-Export sie als
 * Standardtype erkennt und nicht als Custom-Typ importiert. Die UI zeigt
 * deutsche Labels (evt_label) und uebersetzt beim Speichern zurueck
 * (evt_canonical).
 */

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/crud_config.php';

/** Kanonischer (englischer) Typ => deutsches UI-Label */
function evt_labels(): array
{
    return [
        // Lebensereignisse
        'Birth'              => 'Geburt',
        'Christening'        => 'Taufe',
        'Baptism'            => 'Taufe',
        'Death'              => 'Tod',
        'Stillbirth'         => 'Totgeburt',
        'Burial'             => 'Beerdigung',
        'Cremation'          => 'Einäscherung',
        'Adopted'            => 'Adoption',
        // Familienereignisse
        'Engagement'         => 'Verlobung',
        'Marriage'           => 'Heirat',
        'Divorce'            => 'Scheidung',
        'Annulment'          => 'Eheaufhebung',
        'Marriage Settlement'    => 'Versorgungsvertrag',
        'Marriage License'       => 'Lizenz',
        'Marriage Contract'      => 'Ehevertrag',
        'Marriage Banns'         => 'Kirchliches Aufgebot',
        'Divorce Filing'         => 'Scheidungsantrag',
        'Alternate Marriage'     => 'Alternative Heirat',
        // Religiöse Ereignisse
        'Confirmation'       => 'Konfirmation',
        'First Communion'    => 'Erstkommunion',
        'Blessing'           => 'Segen',
        'Bar Mitzvah'        => 'Bar Mitzwa',
        'Bas Mitzvah'        => 'Bas Mitzwa',
        'Religion'           => 'Religion',
        // Berufliche Ereignisse
        'Occupation'         => 'Beruf',
        'Retirement'         => 'Pensionierung',
        'Elected'            => 'Gewählt worden',
        'Military Service'   => 'Militärdienst',
        'Ordination'         => 'Weihe',
        // Akademische Ereignisse
        'Education'          => 'Ausbildung',
        'Degree'             => 'Akademischer Grad',
        'Graduation'         => 'Abschluss',
        // Reisen
        'Emigration'         => 'Auswanderung',
        'Immigration'        => 'Einwanderung',
        'Naturalization'     => 'Einbürgerung',
        // Rechtliche Ereignisse
        'Probate'            => 'Probateröffnung',
        'Will'               => 'Testament',
        // Wohnorte
        'Residence'          => 'Wohnort',
        'Census'             => 'Volkszählung',
        'Property'           => 'Besitz',
        // Sonstige
        'Cause Of Death'         => 'Todesursache',
        'Medical Information'    => 'Medizinische Angaben',
        'Nobility Title'         => 'Adelstitel',
        'Number of Marriages'    => 'Anzahl der Ehen',
    ];
}

/** Deutsches Label (oder Originaltext) eines kanonischen Typs */
function evt_label(string $type): string
{
    $labels = evt_labels();
    return $labels[$type] ?? $type;
}

/**
 * UI-Eingabe auf kanonischen Typ normalisieren. Deutsche Labels und
 * gross/klein geschriebene englische Namen werden auf den Gramps-Standard
 * gebracht; unbekannter Freitext bleibt unveraendert (Custom-Typ).
 */
function evt_canonical(string $input): string
{
    $input = trim($input);
    if ($input === '') {
        return '';
    }
    $lookup = [];
    foreach (evt_labels() as $canon => $de) {
        // Englische Namen zuerst, damit sie gegen deutsche Labels gewinnen
        $lookup[mb_strtolower($canon)] = $canon;
    }
    foreach (evt_labels() as $canon => $de) {
        $key = mb_strtolower($de);
        if (!isset($lookup[$key])) {
            $lookup[$key] = $canon; // erster gewinnt (Christening vor Baptism)
        }
    }
    return $lookup[mb_strtolower($input)] ?? $input;
}

/** Auswahl fuer das Typ-Datenfeld (deutsche Labels) */
function evt_presets(): array
{
    $out = [];
    foreach (evt_labels() as $de) {
        if (!in_array($de, $out, true)) {
            $out[] = $de;
        }
    }
    return $out;
}

/** Ort nach Name finden oder neu anlegen; null bei leerem Namen */
function evt_place_resolve(string $name): ?int
{
    $name = trim($name);
    if ($name === '') {
        return null;
    }
    $st = db()->prepare('SELECT id FROM places WHERE name = ? LIMIT 1');
    $st->execute([$name]);
    $found = $st->fetchColumn();
    if ($found) {
        return (int)$found;
    }
    db()->prepare('INSERT INTO places (gramps_id, name) VALUES (?, ?)')
        ->execute([crud_next_gramps_id(db(), 'places'), $name]);
    return (int)db()->lastInsertId();
}

/** Datumswert pruefen (yyyy-mm-dd) und zurueckgeben; sonst null */
function evt_date_norm(string $val): ?string
{
    $val = trim($val);
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $val) ? $val : null;
}

/**
 * Abgeleitete Spalten people.birth_* / death_* aus den Ereignissen
 * nachfuehren. Existiert kein passendes Ereignis, bleiben die Spalten
 * unveraendert (Altdaten-Schutz). $bump = true hebt den Zeitstempel der
 * Person bewusst an (Sync), $bump = false haelt ihn bei (Import).
 */
function evt_recalc_person(int $pid, bool $bump = true): void
{
    $kinds = [
        'Birth' => ['birth_date', 'birth_date_raw', 'birth_place'],
        'Death' => ['death_date', 'death_date_raw', 'death_place'],
    ];
    foreach ($kinds as $canonical => [$dateCol, $rawCol, $placeCol]) {
        $st = db()->prepare(
            'SELECT e.date_val, e.date_raw, pl.name AS place_name
               FROM event_participants ep
               JOIN events e ON e.id = ep.event_id
               LEFT JOIN places pl ON pl.id = e.place_id
              WHERE ep.person_id = ?
                AND e.event_type IN (?, ?)
              ORDER BY (ep.role = ?) DESC, e.id ASC
              LIMIT 1'
        );
        $st->execute([$pid, $canonical, $canonical === 'Birth' ? 'Geburt' : 'Tod', 'Primary']);
        $row = $st->fetch();
        if (!$row) {
            continue; // kein Ereignis: Altdaten nicht anfassen
        }
        $stamp = $bump ? ', updated_at = NOW()' : ', updated_at = updated_at';
        db()->prepare(
            "UPDATE people SET `{$dateCol}` = ?, `{$rawCol}` = ?, `{$placeCol}` = ?{$stamp} WHERE id = ?"
        )->execute([$row['date_val'], $row['date_raw'], $row['place_name'], $pid]);
    }
}

/**
 * Abgeleitete Spalten families.marriage_* aus dem an die Familie
 * haengenden Heiratsereignis nachfuehren. Ohne Heiratsereignis bleiben
 * die Spalten unveraendert (Altdaten-Schutz).
 */
function evt_recalc_family(int $fid, bool $bump = true): void
{
    $st = db()->prepare(
        'SELECT e.date_val, e.date_raw, pl.name AS place_name
           FROM event_families ef
           JOIN events e ON e.id = ef.event_id
           LEFT JOIN places pl ON pl.id = e.place_id
          WHERE ef.family_id = ?
            AND e.event_type IN (?, ?)
          ORDER BY e.id ASC
          LIMIT 1'
    );
    $st->execute([$fid, 'Marriage', 'Heirat']);
    $row = $st->fetch();
    if (!$row) {
        return;
    }
    $stamp = $bump ? ', updated_at = NOW()' : ', updated_at = updated_at';
    db()->prepare(
        "UPDATE families SET marriage_date = ?, marriage_date_raw = ?, marriage_place = ?{$stamp} WHERE id = ?"
    )->execute([$row['date_val'], $row['date_raw'], $row['place_name'], $fid]);
}

/**
 * Ereignis einer Person zuordnen (anlegen oder ändern) und die abgeleiteten
 * Personenspalten nachfuehren. Rueckgabe: die Ereignis-ID.
 */
function evt_upsert_person_event(
    int $pid, ?int $eventId, string $type, string $dateVal, string $dateRaw,
    string $placeName, string $description
): int {
    $type = evt_canonical($type);
    if ($type === '') {
        throw new RuntimeException(L('event.type_required'));
    }
    $placeId = evt_place_resolve($placeName);
    $dateVal = evt_date_norm($dateVal);
    $dateRaw = trim($dateRaw) !== '' ? trim($dateRaw) : null;
    $desc    = trim($description);

    if ($eventId !== null && $eventId > 0) {
        db()->prepare(
            'UPDATE events SET event_type = ?, description = ?, date_val = ?, date_raw = ?, place_id = ?
              WHERE id = ?'
        )->execute([$type, $desc, $dateVal, $dateRaw, $placeId, $eventId]);
        db()->prepare('INSERT IGNORE INTO event_participants (event_id, person_id, role) VALUES (?, ?, ?)')
            ->execute([$eventId, $pid, 'Primary']);
    } else {
        db()->prepare(
            'INSERT INTO events (gramps_id, event_type, description, date_val, date_raw, place_id)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([crud_next_gramps_id(db(), 'events'), $type, $desc, $dateVal, $dateRaw, $placeId]);
        $eventId = (int)db()->lastInsertId();
        db()->prepare('INSERT IGNORE INTO event_participants (event_id, person_id, role) VALUES (?, ?, ?)')
            ->execute([$eventId, $pid, 'Primary']);
    }
    evt_recalc_person($pid, true);
    return $eventId;
}

/**
 * Ereignis einer Familie zuordnen (anlegen oder ändern) und die
 * abgeleiteten Familienspalten nachfuehren. Rueckgabe: die Ereignis-ID.
 */
function evt_upsert_family_event(
    int $fid, ?int $eventId, string $type, string $dateVal, string $dateRaw,
    string $placeName, string $description
): int {
    $type = evt_canonical($type);
    if ($type === '') {
        throw new RuntimeException(L('event.type_required'));
    }
    $placeId = evt_place_resolve($placeName);
    $dateVal = evt_date_norm($dateVal);
    $dateRaw = trim($dateRaw) !== '' ? trim($dateRaw) : null;
    $desc    = trim($description);

    if ($eventId !== null && $eventId > 0) {
        db()->prepare(
            'UPDATE events SET event_type = ?, description = ?, date_val = ?, date_raw = ?, place_id = ?
              WHERE id = ?'
        )->execute([$type, $desc, $dateVal, $dateRaw, $placeId, $eventId]);
        db()->prepare('INSERT IGNORE INTO event_families (event_id, family_id) VALUES (?, ?)')
            ->execute([$eventId, $fid]);
    } else {
        db()->prepare(
            'INSERT INTO events (gramps_id, event_type, description, date_val, date_raw, place_id)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([crud_next_gramps_id(db(), 'events'), $type, $desc, $dateVal, $dateRaw, $placeId]);
        $eventId = (int)db()->lastInsertId();
        db()->prepare('INSERT IGNORE INTO event_families (event_id, family_id) VALUES (?, ?)')
            ->execute([$eventId, $fid]);
    }
    evt_recalc_family($fid, true);
    return $eventId;
}

/** Ereignis von einer Person gelöst werden; verwaiste Ereignisse löschen sich selbst */
function evt_unlink_person_event(int $eventId, int $pid): void
{
    db()->prepare('DELETE FROM event_participants WHERE event_id = ? AND person_id = ?')
        ->execute([$eventId, $pid]);
    evt_delete_if_orphan($eventId);
    evt_recalc_person($pid, true);
}

/** Ereignis von einer Familie gelöst werden; verwaiste Ereignisse löschen sich selbst */
function evt_unlink_family_event(int $eventId, int $fid): void
{
    db()->prepare('DELETE FROM event_families WHERE event_id = ? AND family_id = ?')
        ->execute([$eventId, $fid]);
    evt_delete_if_orphan($eventId);
    evt_recalc_family($fid, true);
}

/** Ein Ereignis ohne Personen-, Familien- und Zitatzuordnung löschen */
function evt_delete_if_orphan(int $eventId): void
{
    foreach (
        [
            'SELECT COUNT(*) FROM event_participants WHERE event_id = ?',
            'SELECT COUNT(*) FROM event_families WHERE event_id = ?',
            'SELECT COUNT(*) FROM event_citations WHERE event_id = ?',
        ] as $sql
    ) {
        $st = db()->prepare($sql);
        $st->execute([$eventId]);
        if ((int)$st->fetchColumn() > 0) {
            return; // noch verknüpft: behalten
        }
    }
    // Verwaistes Ereignis in den Papierkorb des handelnden Benutzers verschieben
    require_once __DIR__ . '/trash_lib.php';
    $user = function_exists('current_user') ? current_user() : null;
    trash_delete_object(db(), 'events', $eventId, $user);
}

/** Alle abgeleiteten Spalten neu berechnen (Import/Migration); $bump=false hält Zeitstempel */
function evt_recalc_all(bool $bump = false): void
{
    foreach (db()->query('SELECT id FROM people')->fetchAll() as $r) {
        evt_recalc_person((int)$r['id'], $bump);
    }
    foreach (db()->query('SELECT id FROM families')->fetchAll() as $r) {
        evt_recalc_family((int)$r['id'], $bump);
    }
}