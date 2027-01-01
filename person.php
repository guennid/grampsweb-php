<?php
/**
 * Personenprofil (Detailansicht)
 * Aufruf: person.php?id=<id>  oder  person.php?gid=<Gramps-ID>
 *
 * Zeigt alle an das Objekt gebundenen Daten:
 * Namen, Geschlecht, Geburt/Tod (inkl. Original-Datumstext),
 * Ereignisse, Familien (als Partner + als Kind), Notizen,
 * Quellenzitate, Medien, Attribute, URLs, Tags und Verbindungen.
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/detail_helpers.php';
require_login();
require_once __DIR__ . '/includes/crud_form.php';
require_once __DIR__ . '/includes/events_lib.php';
require_once __DIR__ . '/includes/trash_lib.php';
crud_edit_mode('people', $_GET['id'] ?? $_GET['gid'] ?? '', 'person.php');

// ---------- Person ermitteln ----------
$person = null;
if (!empty($_GET['id'])) {
    $stmt = db()->prepare('SELECT * FROM people WHERE id = ?');
    $stmt->execute([(int)$_GET['id']]);
    $person = $stmt->fetch() ?: null;
} elseif (!empty($_GET['gid'])) {
    $stmt = db()->prepare('SELECT * FROM people WHERE gramps_id = ?');
    $stmt->execute([$_GET['gid']]);
    $person = $stmt->fetch() ?: null;
}

if (!$person) {
    http_response_code(404);
    $page_title = L('common.not_found');
    $active     = 'people';
    include __DIR__ . '/includes/header.php';
    echo '<div class="card"><h3>' . e(L('person.not_found')) . '</h3>'
       . '<p class="u-margin-0 u-color-text-dim">' . e(L('person.not_found_hint'))
       . ' <a href="list.php?type=people">' . e(L('person.back_to_list')) . '</a></p></div>';
    include __DIR__ . '/includes/footer.php';
    exit;
}

$pid = (int)$person['id'];

// DSGVO: Gäste und öffentliche Lese-Links sehen lebende Personen nicht.
if (!privacy_person_allowed($person)) {
    dt_privacy_masked('list.php?type=people', L('person.back_to_list'));
}

// ---------- Medien-Aktionen: hochladen / verknuepfen / entfernen ----------
$mediaMsg    = null;
$mediaError  = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['media_action'] ?? '') !== '') {
    require_editor();
    csrf_check();
    $action = (string)$_POST['media_action'];
    try {
        if ($action === 'upload') {
            $up    = media_store_upload($_FILES['media_file'] ?? []);
            $title = trim((string)($_POST['media_title'] ?? '')) !== ''
                ? trim((string)$_POST['media_title'])
                : $up['title'];
            $st = db()->prepare(
                'INSERT INTO media (gramps_id, title, file_name, mime_type, checksum, person_id)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                media_next_gramps_id(), $title,
                $up['file_name'], $up['mime_type'], $up['checksum'], $pid,
            ]);
            $mediaMsg = L('person.media_uploaded');
        } elseif ($action === 'link') {
            $mid = (int)($_POST['media_id'] ?? 0);
            $st  = db()->prepare('UPDATE media SET person_id = ? WHERE id = ?');
            $st->execute([$pid, $mid]);
            $mediaMsg = L('person.media_linked');
        } elseif ($action === 'unlink') {
            $mid = (int)($_POST['media_id'] ?? 0);
            $st  = db()->prepare('UPDATE media SET person_id = NULL WHERE id = ? AND person_id = ?');
            $st->execute([$mid, $pid]);
            $mediaMsg = L('person.media_unlinked');
        }
    } catch (RuntimeException $ex) {
        $mediaError = $ex->getMessage();
    }
}

// ---------- Beziehungs-Aktionen: Familien / Kinder / Verbindungen ----------
$relMsg   = null;
$relError = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['rel_action'] ?? '') !== '') {
    require_editor();
    csrf_check();
    $action = (string)$_POST['rel_action'];

    /** Prueft, ob die Person Elternteil der Familie ist */
    $ownFamily = function (int $fid) use ($pid): bool {
        $st = db()->prepare('SELECT id FROM families WHERE id = ? AND (husband_id = ? OR wife_id = ?)');
        $st->execute([$fid, $pid, $pid]);
        return (bool)$st->fetch();
    };

    try {
        if ($action === 'new_family') {
            $partnerId = crud_resolve_ref(db(), 'people', (string)($_POST['partner_id'] ?? ''));
            if ($partnerId === null || $partnerId === $pid) {
                throw new RuntimeException(L('common.pick_person'));
            }
            $relType = trim((string)($_POST['rel_type'] ?? ''));
            $mDate   = trim((string)($_POST['marriage_date'] ?? '')) ?: null;
            $mPlace  = trim((string)($_POST['marriage_place'] ?? '')) ?: null;
            // Selbst wird nach Geschlecht als Partner 1/2 gefuehrt
            $husbandId = $person['sex'] === 'F' ? $partnerId : $pid;
            $wifeId    = $person['sex'] === 'F' ? $pid      : $partnerId;
            $gid = crud_next_gramps_id(db(), 'families');
            $st  = db()->prepare(
                'INSERT INTO families (gramps_id, husband_id, wife_id, rel_type)
                 VALUES (?, ?, ?, ?)'
            );
            $st->execute([$gid, $husbandId, $wifeId, $relType]);
            $newFid = (int)db()->lastInsertId();
            crud_log_change('families', $newFid, $gid, 'Angelegt');
            // Heirat als Ereignis an der Familie anfassen (Gramps-Modell);
            // families.marriage_* wird daraus abgeleitet
            if ($mDate !== null || $mPlace !== null) {
                evt_upsert_family_event($newFid, null, 'Heirat', (string)$mDate, '', (string)$mPlace, '');
            }
            $relMsg = L('family.created', $gid);
        } elseif ($action === 'new_parents') {
            // Eltern festlegen (Gramps: Beziehungen > Eltern hinzufuegen):
            // neue Familie anlegen, Person als Kind einfuegen.
            $fatherId = crud_resolve_ref(db(), 'people', (string)($_POST['father_id'] ?? ''));
            $motherId = crud_resolve_ref(db(), 'people', (string)($_POST['mother_id'] ?? ''));
            if ($fatherId === $pid || $motherId === $pid) {
                throw new RuntimeException(L('common.pick_person'));
            }
            if ($fatherId !== null && $fatherId === $motherId) {
                throw new RuntimeException(L('person.parents_required'));
            }
            if ($fatherId === null && $motherId === null) {
                throw new RuntimeException(L('person.parents_required'));
            }
            // Optional (Gramps: Eltern zuweisen): vorhandene Kind-Verlinkung loesen
            if (!empty($_POST['replace_parents'])) {
                $st = db()->prepare('SELECT family_id FROM family_children WHERE child_id = ?');
                $st->execute([$pid]);
                $oldFids = array_column($st->fetchAll(), 'family_id');
                if ($oldFids) {
                    $in = implode(',', array_fill(0, count($oldFids), '?'));
                    db()->prepare("DELETE FROM family_children WHERE child_id = ? AND family_id IN ($in)")
                        ->execute(array_merge([$pid], $oldFids));
                    db()->prepare("UPDATE families SET updated_at = NOW() WHERE id IN ($in)")
                        ->execute($oldFids);
                }
            }
            $gid = crud_next_gramps_id(db(), 'families');
            $st  = db()->prepare(
                'INSERT INTO families (gramps_id, husband_id, wife_id) VALUES (?, ?, ?)'
            );
            $st->execute([$gid, $fatherId, $motherId]);
            $newFid = (int)db()->lastInsertId();
            db()->prepare('INSERT INTO family_children (family_id, child_id) VALUES (?, ?)')
                ->execute([$newFid, $pid]);
            $touch = array_values(array_unique(array_filter([$pid, $fatherId, $motherId])));
            $in    = implode(',', array_fill(0, count($touch), '?'));
            db()->prepare("UPDATE people SET updated_at = NOW() WHERE id IN ($in)")->execute($touch);
            crud_log_change('families', $newFid, $gid, 'Angelegt');
            $relMsg = L('family.created', $gid);
        } elseif ($action === 'del_family') {
            $fid = (int)($_POST['family_id'] ?? 0);
            if (!$ownFamily($fid)) {
                throw new RuntimeException(L('person.family_not_owned'));
            }
            trash_delete_object(db(), 'families', $fid, current_user());
            $relMsg = L('family.deleted');
        } elseif ($action === 'add_child') {
            $fid     = (int)($_POST['family_id'] ?? 0);
            $childId = crud_resolve_ref(db(), 'people', (string)($_POST['child_id'] ?? ''));
            if (!$ownFamily($fid)) {
                throw new RuntimeException(L('family.unknown'));
            }
            if ($childId === null || $childId === $pid) {
                throw new RuntimeException(L('common.pick_person'));
            }
            $st = db()->prepare('INSERT IGNORE INTO family_children (family_id, child_id) VALUES (?, ?)');
            $st->execute([$fid, $childId]);
            // Zeitstempel der Familie anheben, damit der Sync die Änderung sieht
            db()->prepare('UPDATE families SET updated_at = NOW() WHERE id = ?')->execute([$fid]);
            $relMsg = $st->rowCount() > 0
                ? L('family.child_added')
                : L('family.child_exists');
        } elseif ($action === 'del_child') {
            $fid     = (int)($_POST['family_id'] ?? 0);
            $childId = (int)($_POST['child_id'] ?? 0);
            if (!$ownFamily($fid)) {
                throw new RuntimeException(L('family.unknown'));
            }
            db()->prepare('DELETE FROM family_children WHERE family_id = ? AND child_id = ?')
                ->execute([$fid, $childId]);
            db()->prepare('UPDATE families SET updated_at = NOW() WHERE id = ?')->execute([$fid]);
            $relMsg = L('family.child_link_removed');
        } elseif ($action === 'leave_family') {
            $fid = (int)($_POST['family_id'] ?? 0);
            db()->prepare('DELETE FROM family_children WHERE family_id = ? AND child_id = ?')
                ->execute([$fid, $pid]);
            db()->prepare('UPDATE families SET updated_at = NOW() WHERE id = ?')->execute([$fid]);
            $relMsg = L('person.left_family');
        } elseif ($action === 'new_assoc') {
            $otherId = crud_resolve_ref(db(), 'people', (string)($_POST['other_id'] ?? ''));
            $type    = trim((string)($_POST['assoc_type'] ?? ''));
            if ($otherId === null || $otherId === $pid) {
                throw new RuntimeException(L('common.pick_person'));
            }
            $st = db()->prepare(
                'INSERT IGNORE INTO person_associations (person_id, other_id, assoc_type) VALUES (?, ?, ?)'
            );
            $st->execute([$pid, $otherId, $type]);
            if ($st->rowCount() === 0) {
                // Verbindung existiert schon (andere Richtung) - Typ aktualisieren
                db()->prepare(
                    'UPDATE person_associations SET assoc_type = ?
                      WHERE (person_id = ? AND other_id = ?) OR (person_id = ? AND other_id = ?)'
                )->execute([$type, $pid, $otherId, $otherId, $pid]);
            }
            // Zeitstempel beider Personen anheben, damit der Sync die Änderung sieht
            db()->prepare('UPDATE people SET updated_at = NOW() WHERE id IN (?, ?)')
                ->execute([$pid, $otherId]);
            $relMsg = L('person.assoc_created');
        } elseif ($action === 'del_assoc') {
            $otherId = (int)($_POST['other_id'] ?? 0);
            db()->prepare(
                'DELETE FROM person_associations
                  WHERE (person_id = ? AND other_id = ?) OR (person_id = ? AND other_id = ?)'
            )->execute([$pid, $otherId, $otherId, $pid]);
            db()->prepare('UPDATE people SET updated_at = NOW() WHERE id IN (?, ?)')
                ->execute([$pid, $otherId]);
            $relMsg = L('person.assoc_deleted');
        }
    } catch (RuntimeException $ex) {
        $relError = $ex->getMessage();
    }
}

// ---------- Ereignis-Aktionen: anlegen / aendern / entfernen ----------
// ---------- Lokales Loeschen: Notizen/Quellenzitate/Medien (bleibt auf der Person) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['item_action'] ?? '') === 'delete') {
    require_editor();
    csrf_check();
    $itemType = (string)($_POST['item_type'] ?? '');
    $itemId   = (int)($_POST['item_id'] ?? 0);
    if (in_array($itemType, ['notes', 'citations', 'media'], true) && $itemId > 0) {
        $trashId = trash_delete_object(db(), $itemType, $itemId, current_user());
        if ($trashId > 0) {
            db()->prepare('UPDATE people SET updated_at = NOW() WHERE id = ?')->execute([$pid]);
        }
    }
    header('Location: person.php?id=' . $pid . '&deleted=1');
    exit;
}

$evtMsg   = null;
$evtError = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['event_action'] ?? '') !== '') {
    require_editor();
    csrf_check();
    $action = (string)$_POST['event_action'];
    try {
        if ($action === 'save') {
            $eid   = (int)($_POST['event_id'] ?? 0) ?: null;
            $type  = (string)($_POST['event_type'] ?? '');
            $newId = evt_upsert_person_event(
                $pid, $eid, $type,
                (string)($_POST['date_val'] ?? ''),
                (string)($_POST['date_raw'] ?? ''),
                (string)($_POST['place_name'] ?? ''),
                (string)($_POST['description'] ?? '')
            );
            crud_log_change('events', $newId, evt_label(evt_canonical($type)), $eid ? 'Geändert' : 'Angelegt');
            $evtMsg = $eid ? L('event.updated') : L('event.added');
        } elseif ($action === 'delete') {
            $eid = (int)($_POST['event_id'] ?? 0);
            evt_unlink_person_event($eid, $pid);
            $evtMsg = L('event.removed');
        }
    } catch (RuntimeException $ex) {
        $evtError = $ex->getMessage();
    }
}

// ---------- Notiz- und Quellen-Aktionen: direkt zur Person anlegen ----------
$refMsg   = null;
$refError = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ref_action'] ?? '') !== '') {
    require_editor();
    csrf_check();
    $action = (string)$_POST['ref_action'];
    try {
        if ($action === 'new_note') {
            $text = trim((string)($_POST['note_text'] ?? ''));
            if ($text === '') {
                throw new RuntimeException(L('person.note_text_required'));
            }
            $gid = crud_next_gramps_id(db(), 'notes');
            db()->prepare('INSERT INTO notes (gramps_id, text, person_id) VALUES (?, ?, ?)')
                ->execute([$gid, $text, $pid]);
            $noteId = (int)db()->lastInsertId();
            db()->prepare('UPDATE people SET updated_at = NOW() WHERE id = ?')->execute([$pid]);
            crud_log_change('notes', $noteId, $gid, 'Angelegt');
            $refMsg = L('person.note_added');
        } elseif ($action === 'new_citation') {
            $title = trim((string)($_POST['src_title'] ?? ''));
            if ($title === '') {
                throw new RuntimeException(L('person.src_title_required'));
            }
            // Quelle mit gleichem Titel wiederverwenden, sonst neu anlegen
            $st = db()->prepare('SELECT id FROM sources WHERE title = ? ORDER BY id LIMIT 1');
            $st->execute([$title]);
            $srcId = $st->fetchColumn();
            if ($srcId === false) {
                $sgid = crud_next_gramps_id(db(), 'sources');
                db()->prepare(
                    'INSERT INTO sources (gramps_id, title, author, publication) VALUES (?, ?, ?, ?)'
                )->execute([
                    $sgid, $title,
                    trim((string)($_POST['src_author'] ?? '')),
                    trim((string)($_POST['src_publication'] ?? '')),
                ]);
                $srcId = (int)db()->lastInsertId();
                crud_log_change('sources', $srcId, $sgid, 'Angelegt');
            }
            $cgid = crud_next_gramps_id(db(), 'citations');
            $citText = trim((string)($_POST['cit_text'] ?? ''));
            db()->prepare(
                'INSERT INTO citations (gramps_id, source_id, person_id, page, text) VALUES (?, ?, ?, ?, ?)'
            )->execute([
                $cgid, (int)$srcId, $pid,
                trim((string)($_POST['cit_page'] ?? '')),
                $citText !== '' ? $citText : null,
            ]);
            $citId = (int)db()->lastInsertId();
            db()->prepare('INSERT INTO person_citations (person_id, citation_id) VALUES (?, ?)')
                ->execute([$pid, $citId]);
            db()->prepare('UPDATE people SET updated_at = NOW() WHERE id = ?')->execute([$pid]);
            crud_log_change('citations', $citId, $cgid, 'Angelegt');
            $refMsg = L('person.citation_added');
        }
    } catch (RuntimeException $ex) {
        $refError = $ex->getMessage();
    }
}

/** Anzeigename: bevorzugt primärer Name aus person_names, sonst people-Spalten */
function person_name(array $p): string
{
    static $names = [];
    if (!isset($names[$p['id']])) {
        $stmt = db()->prepare(
            'SELECT prefix, given_names, surname FROM person_names
              WHERE person_id = ? ORDER BY is_primary DESC, surname, given_names LIMIT 1'
        );
        $stmt->execute([$p['id']]);
        $names[$p['id']] = $stmt->fetch() ?: null;
    }
    $n = $names[$p['id']];
    if ($n) {
        return trim(($n['prefix'] ?? '') . ' ' . ($n['given_names'] ?? '') . ' ' . ($n['surname'] ?? ''));
    }
    return trim(($p['prefix'] ?? '') . ' ' . ($p['given_name'] ?? '') . ' ' . ($p['surname'] ?? ''));
}

$displayName = person_name($person);
$sexLabel    = ['M' => L('common.male'), 'F' => L('common.female'), 'U' => L('common.unknown')][$person['sex']] ?? L('common.unknown');

/** Datum anzeigen: kalibriertes Datum oder Original-Text */
function fmt_event_date(?string $val, ?string $raw): string
{
    if ($val) {
        return fmt_date($val);
    }
    return $raw !== null && $raw !== '' ? $raw : '';
}

/** Personenname als Link */
function person_link(int $id, string $name): string
{
    return '<a href="person.php?id=' . $id . '">' . e($name) . '</a>';
}

// ---------- Ereignisse ----------
$stmt = db()->prepare(
    'SELECT ev.*, ep.role, ep.priv AS ep_priv, p.name AS place_name
       FROM event_participants ep
       JOIN events ev ON ev.id = ep.event_id
       LEFT JOIN places p ON p.id = ev.place_id
      WHERE ep.person_id = ?'
    . (is_privacy_restricted() ? ' AND ' . privacy_event_condition_sql('ev.id') : '') . '
      ORDER BY ev.date_val IS NULL, ev.date_val'
);
$stmt->execute([$pid]);
$events = $stmt->fetchAll();

// Vorausfuellung fuer den Ereignis-Editor (via ?edit_event=<id>).
// Nach erfolgreichem Speichern NICHT erneut vorbelegen: Das Formular
// postet auf dieselbe URL (inkl. ?edit_event), sonst bliebe der Dialog offen.
$evtJustSaved = (($_POST['event_action'] ?? '') === 'save') && ($evtError === null);
$editEvent = null;
if (is_editor() && !empty($_GET['edit_event']) && !$evtJustSaved) {
    $st = db()->prepare(
        'SELECT e.*, pl.name AS place_name
           FROM events e
           LEFT JOIN places pl ON pl.id = e.place_id
          WHERE e.id = ?'
    );
    $st->execute([(int)$_GET['edit_event']]);
    $editEvent = $st->fetch() ?: null;
}

// ---------- Familien: als Partner (Ehemann/Ehefrau) ----------
$stmt = db()->prepare(
    "SELECT f.*,
            CONCAT(h.prefix,' ',h.given_name,' ',h.surname) AS husband_name, h.id AS husband_pk,
            h.birth_date AS husband_birth_date, h.death_date AS husband_death_date, h.death_date_raw AS husband_death_raw,
            CONCAT(w.prefix,' ',w.given_name,' ',w.surname) AS wife_name,    w.id AS wife_pk,
            w.birth_date AS wife_birth_date, w.death_date AS wife_death_date, w.death_date_raw AS wife_death_raw
       FROM families f
       LEFT JOIN people h ON h.id = f.husband_id
       LEFT JOIN people w ON w.id = f.wife_id
      WHERE f.husband_id = ? OR f.wife_id = ?
      ORDER BY f.marriage_date"
);
$stmt->execute([$pid, $pid]);
$ownFamilies = $stmt->fetchAll();

// Kinder jeder eigenen Familie
$childrenByFamily = [];
if ($ownFamilies) {
    $ids = array_column($ownFamilies, 'id');
    $in  = implode(',', array_fill(0, count($ids), '?'));
    $stmt = db()->prepare(
        "SELECT fc.family_id, fc.priv, p.id, p.gramps_id, p.given_name, p.surname, p.prefix, p.sex,
                p.birth_date, p.death_date, p.death_date_raw
           FROM family_children fc
           JOIN people p ON p.id = fc.child_id
          WHERE fc.family_id IN ($in)
          ORDER BY p.surname, p.given_name"
    );
    $stmt->execute($ids);
    foreach ($stmt->fetchAll() as $c) {
        if (!privacy_person_allowed($c)) {
            continue;
        }
        $childrenByFamily[$c['family_id']][] = $c;
    }
}

// ---------- Familien: als Kind ----------
$stmt = db()->prepare(
    "SELECT f.id, f.gramps_id, f.rel_type, f.marriage_date,
            CONCAT(h.prefix,' ',h.given_name,' ',h.surname) AS husband_name,
            h.birth_date AS husband_birth_date, h.death_date AS husband_death_date, h.death_date_raw AS husband_death_raw,
            CONCAT(w.prefix,' ',w.given_name,' ',w.surname) AS wife_name,
            w.birth_date AS wife_birth_date, w.death_date AS wife_death_date, w.death_date_raw AS wife_death_raw
       FROM family_children fc
       JOIN families f ON f.id = fc.family_id
       LEFT JOIN people h ON h.id = f.husband_id
       LEFT JOIN people w ON w.id = f.wife_id
      WHERE fc.child_id = ?
      ORDER BY f.marriage_date"
);
$stmt->execute([$pid]);
$childFamilies = $stmt->fetchAll();

// ---------- Notizen ----------
$stmt = db()->prepare(
    'SELECT n.* FROM note_links nl
       JOIN notes n ON n.id = nl.note_id
      WHERE nl.ref_type = "person" AND nl.ref_id = ?
      UNION
      SELECT n.* FROM notes n WHERE n.person_id = ?
      ORDER BY gramps_id'
);
$stmt->execute([$pid, $pid]);
$notes = $stmt->fetchAll();

// ---------- Quellenzitate ----------
$stmt = db()->prepare(
    'SELECT c.*, s.title AS source_title, s.author AS source_author
       FROM person_citations pc
       JOIN citations c ON c.id = pc.citation_id
       LEFT JOIN sources s ON s.id = c.source_id
      WHERE pc.person_id = ?
      ORDER BY c.gramps_id'
);
$stmt->execute([$pid]);
$citations = $stmt->fetchAll();

// ---------- Medien ----------
$stmt = db()->prepare('SELECT * FROM media WHERE person_id = ? ORDER BY gramps_id');
$stmt->execute([$pid]);
$media = $stmt->fetchAll();
$photo = null;
foreach ($media as $m) {
    if ($m['file_name'] && str_starts_with((string)$m['mime_type'], 'image/')) {
        $photo = $m;
        break;
    }
}

// Noch nicht zugeordnete Medien (fuer "vorhandenes Medium verknuepfen")
$freeMedia = db()->query('SELECT id, gramps_id, title FROM media WHERE person_id IS NULL ORDER BY gramps_id')->fetchAll();

// ---------- Attribute, URLs, Tags ----------
$stmt = db()->prepare("SELECT * FROM attributes WHERE ref_type = 'person' AND ref_id = ? ORDER BY attr_type");
$stmt->execute([$pid]);
$attrs = $stmt->fetchAll();

$stmt = db()->prepare("SELECT * FROM urls WHERE ref_type = 'person' AND ref_id = ?");
$stmt->execute([$pid]);
$urls = $stmt->fetchAll();

$stmt = db()->prepare(
    'SELECT t.name, t.color FROM tag_links tl JOIN tags t ON t.id = tl.tag_id
      WHERE tl.ref_type = "person" AND tl.ref_id = ?'
);
$stmt->execute([$pid]);
$tags = $stmt->fetchAll();

// ---------- Verbindungen zu anderen Personen ----------
$stmt = db()->prepare(
    'SELECT pa.assoc_type, o.id, o.gramps_id, o.given_name, o.surname, o.prefix,
            o.birth_date, o.death_date, o.death_date_raw
       FROM person_associations pa
       JOIN people o ON o.id = pa.other_id
      WHERE pa.person_id = ?
      UNION
      SELECT pa.assoc_type, o.id, o.gramps_id, o.given_name, o.surname, o.prefix,
             o.birth_date, o.death_date, o.death_date_raw
       FROM person_associations pa
       JOIN people o ON o.id = pa.person_id
      WHERE pa.other_id = ?
      ORDER BY surname, given_name'
);
$stmt->execute([$pid, $pid]);
$associations = array_values(array_filter($stmt->fetchAll(), static function (array $a): bool {
    return !is_privacy_restricted() || !person_is_living($a);
}));

$page_title = $displayName;
$active     = 'people';
include __DIR__ . '/includes/header.php';
?>

<p class="u-margin-top-0"><a href="list.php?type=people">&larr; <?= e(L('person.back_to_list')) ?></a>
    &nbsp;&middot;&nbsp; <a href="tree.php?id=<?= (int)$person['id'] ?>"><?= e(L('person.show_in_tree')) ?></a>
    &nbsp;&middot;&nbsp; <a href="reports.php?report=ancestor&amp;person=<?= e((string)$person['gramps_id']) ?>"><?= e(L('reports.ancestor')) ?></a>
    &nbsp;&middot;&nbsp; <a href="reports.php?report=descendant&amp;person=<?= e((string)$person['gramps_id']) ?>"><?= e(L('reports.descendant')) ?></a>
    &nbsp;&middot;&nbsp; <a href="reports.php?report=person&amp;person=<?= e((string)$person['gramps_id']) ?>"><?= e(L('reports.person_report')) ?></a>
    &nbsp;&middot;&nbsp; <?= bm_button('people', (int)$person['id'], L('bm.label')) ?></p>

<?= crud_saved_note() ?>

<!-- ---------- Kopf: Foto + Name + Stammdaten ---------- -->
<div class="card profile-head">
    <?php if ($photo && is_file(__DIR__ . '/assets/media/' . $photo['file_name'])): ?>
        <img class="profile-photo" src="<?= e(media_url($photo['file_name'])) ?>" alt="<?= e($photo['title']) ?>"
             width="96" height="96" loading="lazy" decoding="async">
    <?php else: ?>
        <div class="profile-photo placeholder"><?= e(mb_strtoupper(mb_substr($displayName !== '' ? $displayName : '?', 0, 1))) ?></div>
    <?php endif; ?>

    <div class="profile-info">
        <?php if (is_editor()): ?>
            <div class="u-display-flex u-justify-content-flex-end u-align-items-center u-gap-6px u-margin-bottom-6px">
                <button class="btn btn-sm" type="button"
                        data-open-dialog="add-menu">
                    &#43; <?= e(L('common.add')) ?>
                </button>
                <a class="btn btn-sm btn-icon" href="person.php?id=<?= (int)$person['id'] ?>&edit=1"
                   title="<?= e(L('crud.edit_entry')) ?>">&#9998;</a>
                <form class="u-display-inline" method="post" action="delete.php"
                      data-confirm="<?= e(L('list.confirm_delete', L('type.person'), (string)$person['gramps_id'])) ?>">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="type" value="people">
                    <input type="hidden" name="id" value="<?= (int)$person['id'] ?>">
                    <button type="submit" class="btn btn-sm btn-danger btn-icon"
                            title="<?= e(L('common.delete')) ?>"><svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg></button>
                </form>
            </div>
        <?php endif; ?>
        <h2 class="u-margin-0-0-4px"><?= e($displayName) ?></h2>
        <p class="u-margin-0-0-10px u-color-text-dim u-font-size-13px">
            <?= e($person['gramps_id']) ?> &middot; <?= e($sexLabel) ?>
            <?php if ($person['is_main']): ?> &middot; <strong><?= e(L('person.main')) ?></strong><?php endif; ?>
        </p>

        <?php if ($tags): ?>
            <p class="u-margin-0-0-10px">
                <?php foreach ($tags as $t): ?>
                    <span class="tag-chip" <?= $t['color'] ? 'data-css="' . e(json_encode(['background' => $t['color']])) . '"' : '' ?>>
                        <?= e($t['name']) ?>
                    </span>
                <?php endforeach; ?>
            </p>
        <?php endif; ?>

        <table class="profile-meta">
            <?php if ($person['birth_date'] || $person['birth_date_raw'] || $person['birth_place']): ?>
                <tr>
                    <th><?= e(L('col.birth')) ?></th>
                    <td>
                        <?= e(fmt_event_date($person['birth_date'], $person['birth_date_raw'])) ?>
                        <?= $person['birth_place'] ? '<br><small>' . e($person['birth_place']) . '</small>' : '' ?>
                    </td>
                </tr>
            <?php endif; ?>
            <?php if ($person['death_date'] || $person['death_date_raw'] || $person['death_place']): ?>
                <tr>
                    <th><?= e(L('col.death')) ?></th>
                    <td>
                        <?= e(fmt_event_date($person['death_date'], $person['death_date_raw'])) ?>
                        <?= $person['death_place'] ? '<br><small>' . e($person['death_place']) . '</small>' : '' ?>
                    </td>
                </tr>
            <?php endif; ?>
        </table>
    </div>
</div>

<?php if (!empty($_GET['deleted'])): ?>
    <p class="u-margin-0-0-10px u-color-primary u-font-size-14px">&#10003; <?= e(L('list.deleted')) ?></p>
<?php endif; ?>
<div class="grid">
    <div>
        <!-- ---------- Ereignisse ---------- -->
        <div class="card">
            <h3 class="u-margin-0"><?= e(L('type.events')) ?> (<?= count($events) ?>)</h3>
            <?php if ($evtMsg): ?>
                <p class="u-margin-0-0-10px u-color-primary u-font-size-14px">&#10003; <?= e($evtMsg) ?></p>
            <?php endif; ?>
            <?php if ($evtError): ?>
                <p class="u-margin-0-0-10px u-color-c62828 u-font-size-14px"><?= e($evtError) ?></p>
            <?php endif; ?>
            <?php if ($events): ?>
                <table class="data">
                    <thead><tr><th><?= e(L('col.type')) ?></th><th><?= e(L('col.date')) ?></th><th><?= e(L('col.place')) ?></th><?php if (is_editor()): ?><th></th><?php endif; ?></tr></thead>
                    <tbody>
                    <?php foreach ($events as $ev): ?>
                        <tr>
                            <td><a href="event.php?id=<?= (int)$ev['id'] ?>"><?= e(evt_label((string)$ev['event_type'])) ?></a> <?= dt_priv_badge((int)$ev['priv'] === 1 || (int)($ev['ep_priv'] ?? 0) === 1 ? 1 : 0) ?></td>
                            <td><?= e(fmt_event_date($ev['date_val'], $ev['date_raw'])) ?></td>
                            <td><?= e($ev['place_name'] ?? '–') ?></td>
                            <?php if (is_editor()): ?>
                                <td class="u-white-space-nowrap">
                                    <div class="u-display-flex u-gap-6px u-justify-content-flex-end u-align-items-center">
                                        <a class="btn btn-sm btn-icon" title="<?= e(L('crud.edit_entry')) ?>"
                                           href="person.php?id=<?= $pid ?>&amp;edit_event=<?= (int)$ev['id'] ?>">&#9998;</a>
                                        <form class="u-display-inline" method="post"
                                              data-confirm="<?= e(L("event.confirm_delete")) ?>">
                                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                            <input type="hidden" name="event_action" value="delete">
                                            <input type="hidden" name="event_id" value="<?= (int)$ev['id'] ?>">
                                            <button class="btn btn-sm btn-danger btn-icon"
                                                    title="<?= e(L('common.delete')) ?>"><svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg></button>
                                        </form>
                                    </div>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <p class="u-color-text-dim u-margin-0"><?= e(L('event.none')) ?></p>
            <?php endif; ?>
        </div>

        <!-- ---------- Familien ---------- -->
        <div class="card">
            <h3 class="u-margin-0"><?= e(L('type.families')) ?></h3>

            <?php if ($relMsg): ?>
                <p class="u-margin-0-0-10px u-color-primary u-font-size-14px">&#10003; <?= e($relMsg) ?></p>
            <?php endif; ?>
            <?php if ($relError): ?>
                <p class="u-margin-0-0-10px u-color-c62828 u-font-size-14px"><?= e($relError) ?></p>
            <?php endif; ?>

            <?php if ($ownFamilies): ?>
                <h4 class="u-margin-8px-0-6px u-font-size-14px"><?= e(L('person.own_families')) ?></h4>
                <?php foreach ($ownFamilies as $f):
                    $isHusband = ((int)$f['husband_pk'] === $pid);
                    $spouseName = $isHusband ? ($f['wife_name'] ?: '–') : ($f['husband_name'] ?: '–');
                    $spouseId   = $isHusband ? $f['wife_pk'] : $f['husband_pk'];
                    if (is_privacy_restricted() && $spouseId) {
                        $spouseData = $isHusband
                            ? ['birth_date' => $f['wife_birth_date'] ?? null, 'death_date' => $f['wife_death_date'] ?? null, 'death_date_raw' => $f['wife_death_raw'] ?? null]
                            : ['birth_date' => $f['husband_birth_date'] ?? null, 'death_date' => $f['husband_death_date'] ?? null, 'death_date_raw' => $f['husband_death_raw'] ?? null];
                        if (person_is_living($spouseData)) {
                            continue;
                        }
                    }
                ?>
                    <div class="family-block">
                        <p class="u-margin-0">
                            <?= $spouseId ? person_link((int)$spouseId, trim($spouseName)) : e(trim($spouseName)) ?>
                            <?php if ($f['rel_type']): ?> <small>(<?= e($f['rel_type']) ?>)</small><?php endif; ?>
                            <?php $md = fmt_event_date($f['marriage_date'], $f['marriage_date_raw'] ?? null); ?>
                            <?= $md ? ' · ' . e(L('col.marriage')) . ': ' . e($md) : '' ?>
                            <?= $f['marriage_place'] ? ' ' . e(L('person.in_place')) . ' ' . e($f['marriage_place']) : '' ?>
                        </p>
                        <?php if (is_editor()): ?>
                            <div class="u-margin-4px-0-0 u-display-flex u-gap-6px u-align-items-center">
                                <a class="btn btn-sm btn-icon" title="<?= e(L('family.edit')) ?>"
                                   href="family.php?id=<?= (int)$f['id'] ?>&amp;edit=1">&#9998;</a>
                                <form class="u-display-inline" method="post"
                                      data-confirm="<?= e(L("family.confirm_delete")) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="rel_action" value="del_family">
                                    <input type="hidden" name="family_id" value="<?= (int)$f['id'] ?>">
                                    <button class="btn btn-sm btn-danger btn-icon"
                                            title="<?= e(L('family.delete')) ?>"><svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg></button>
                                </form>
                            </div>
                        <?php endif; ?>
                        <?php $kids = $childrenByFamily[$f['id']] ?? []; ?>
                        <?php if ($kids): ?>
                            <div class="u-margin-4px-0-0 u-font-size-13px u-color-text-dim">
                                <?= e(L('col.children')) ?>:
                                <?php foreach ($kids as $k): ?>
                                    <span class="u-white-space-nowrap">
                                        <?= person_link((int)$k['id'], trim($k['prefix'] . ' ' . $k['given_name'] . ' ' . $k['surname'])) ?>
                                        <?= dt_priv_badge($k['priv'] ?? 0) ?>
                                        <?php if (is_editor()): ?>
                                            <form class="u-display-inline" method="post"
                                                  data-confirm="<?= e(L("family.confirm_remove_child")) ?>">
                                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                                <input type="hidden" name="rel_action" value="del_child">
                                                <input type="hidden" name="family_id" value="<?= (int)$f['id'] ?>">
                                                <input type="hidden" name="child_id" value="<?= (int)$k['id'] ?>">
                                                <button class="u-border-none u-background-none u-color-c62828 u-cursor-pointer u-padding-0 u-font-size-13px" title="<?= e(L('family.remove_link')) ?>"
                                                       >&#10005;</button>
                                            </form>
                                        <?php endif; ?>
                                    </span>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                        <?php if (is_editor()): ?>
                            <form class="u-margin-6px-0-0 u-display-flex u-flex-wrap-wrap u-gap-6px u-align-items-center" method="post">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="rel_action" value="add_child">
                                <input type="hidden" name="family_id" value="<?= (int)$f['id'] ?>">
                                <input class="u-max-width-280px" type="text" name="child_id" data-people-picker="1"
                                       autocomplete="off"
                                       placeholder="<?= e(L('person.search_child')) ?>">
                                <button class="btn btn-sm"><?= e(L('family.add_child_btn')) ?></button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>

            <?php if ($childFamilies): ?>
                <h4 class="u-margin-12px-0-6px u-font-size-14px"><?= e(L('person.parent_family')) ?></h4>
                <?php foreach ($childFamilies as $f):
                    $hLiving = is_privacy_restricted() && person_is_living([
                        'birth_date' => $f['husband_birth_date'] ?? null,
                        'death_date' => $f['husband_death_date'] ?? null,
                        'death_date_raw' => $f['husband_death_raw'] ?? null,
                    ]);
                    $wLiving = is_privacy_restricted() && person_is_living([
                        'birth_date' => $f['wife_birth_date'] ?? null,
                        'death_date' => $f['wife_death_date'] ?? null,
                        'death_date_raw' => $f['wife_death_raw'] ?? null,
                    ]);
                    $hName = $hLiving ? L('privacy.living_person') : trim((string)$f['husband_name']);
                    $wName = $wLiving ? L('privacy.living_person') : trim((string)$f['wife_name']);
                ?>
                    <div class="family-block">
                        <p class="u-margin-0 u-font-size-14px">
                            <?= $hName !== '' ? e($hName) : '–' ?>
                            &amp;
                            <?= $wName !== '' ? e($wName) : '–' ?>
                            <?php if (!$hLiving && !$wLiving && $f['rel_type']): ?> <small>(<?= e($f['rel_type']) ?>)</small><?php endif; ?>
                        </p>
                        <?php if (is_editor()): ?>
                            <div class="u-margin-4px-0-0 u-display-flex u-gap-6px u-align-items-center">
                                <a class="btn btn-sm btn-icon" title="<?= e(L('family.edit')) ?>"
                                   href="family.php?id=<?= (int)$f['id'] ?>&amp;edit=1">&#9998;</a>
                                <form class="u-display-inline" method="post"
                                      data-confirm="<?= e(L("person.confirm_leave_family")) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="rel_action" value="leave_family">
                                    <input type="hidden" name="family_id" value="<?= (int)$f['id'] ?>">
                                    <button class="btn btn-sm"><?= e(L('person.leave_family')) ?></button>
                                </form>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>

            <?php if (!$ownFamilies && !$childFamilies): ?>
                <p class="u-color-text-dim u-margin-0"><?= e(L('person.no_families')) ?></p>
            <?php endif; ?>
        </div>

        <!-- ---------- Verbindungen ---------- -->
        <?php if ($associations): ?>
            <div class="card">
                <h3 class="u-margin-0"><?= e(L('person.associations')) ?></h3>
                <?php if ($associations): ?>
                    <ul class="item-list">
                    <?php foreach ($associations as $a): ?>
                        <li>
                            <span class="item-main">
                                <span class="item-title"><?= person_link((int)$a['id'], trim($a['prefix'] . ' ' . $a['given_name'] . ' ' . $a['surname'])) ?></span><br>
                                <span class="item-sub"><?= e($a['assoc_type'] ?: L('common.relationship')) ?></span>
                            </span>
                            <?php if (is_editor()): ?>
                                <form class="u-display-inline" method="post"
                                      data-confirm="<?= e(L("person.confirm_delete_assoc")) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="rel_action" value="del_assoc">
                                    <input type="hidden" name="other_id" value="<?= (int)$a['id'] ?>">
                                    <button class="btn btn-sm u-color-c62828"><?= e(L('common.remove')) ?></button>
                                </form>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p class="u-color-text-dim u-margin-0"><?= e(L('person.no_associations')) ?></p>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>

    <div>
        <!-- ---------- Medien ---------- -->
        <div class="card">
            <h3 class="u-margin-0"><?= e(L('type.media_plural')) ?> (<?= count($media) ?>)</h3>

            <?php if ($mediaMsg): ?>
                <p class="u-margin-0-0-10px u-color-primary u-font-size-14px">&#10003; <?= e($mediaMsg) ?></p>
            <?php endif; ?>
            <?php if ($mediaError): ?>
                <p class="u-margin-0-0-10px u-color-c62828 u-font-size-14px"><?= e($mediaError) ?></p>
            <?php endif; ?>

            <?php if ($media): ?>
                <ul class="item-list">
                <?php foreach ($media as $m):
                    $mIsImg = media_is_image($m['mime_type'] ?? null, $m['file_name'] ?? null);
                    $mHas   = media_file_exists($m);
                ?>
                    <li>
                        <?php if ($mIsImg && $mHas): ?>
                            <a href="media.php?id=<?= (int)$m['id'] ?>">
                                <img class="media-thumb" src="<?= e(media_url($m['file_name'])) ?>"
                                     alt="<?= e($m['title']) ?>" width="40" height="40"
                                     loading="lazy" decoding="async">
                            </a>
                        <?php endif; ?>
                        <span class="item-main">
                            <span class="item-title">
                                <a href="media.php?id=<?= (int)$m['id'] ?>"><?= e($m['title'] ?: $m['gramps_id']) ?></a>
                            </span><br>
                            <?php if ($m['description']): ?>
                                <span class="item-sub"><?= e(mb_strimwidth($m['description'], 0, 90, '…')) ?></span>
                            <?php elseif (!$mHas && !empty($m['file_name'])): ?>
                                <span class="item-sub u-color-c62828"><?= e(L('person.media_file_missing')) ?></span>
                            <?php endif; ?>
                        </span>
                        <?php if (is_editor()): ?>
                            <form class="u-margin-0" method="post"
                                  data-confirm="<?= e(L('list.confirm_delete', L('type.media'), (string)$m['gramps_id'])) ?>">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="item_action" value="delete">
                                <input type="hidden" name="item_type" value="media">
                                <input type="hidden" name="item_id" value="<?= (int)$m['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-danger btn-icon"
                                        title="<?= e(L('common.delete')) ?>"><svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg></button>
                            </form>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <p class="u-color-text-dim u-margin-0"><?= e(L('person.no_media')) ?></p>
            <?php endif; ?>
        </div>

        <!-- ---------- Notizen ---------- -->
        <div class="card">
            <h3 class="u-margin-0"><?= e(L('type.notes')) ?> (<?= count($notes) ?>)</h3>

            <?php if ($refMsg !== null && ($_POST['ref_action'] ?? '') === 'new_note'): ?>
                <p class="u-margin-10px-0-0 u-color-primary u-font-size-14px">&#10003; <?= e($refMsg) ?></p>
            <?php endif; ?>
            <?php if ($refError !== null && ($_POST['ref_action'] ?? '') === 'new_note'): ?>
                <p class="u-margin-10px-0-0 u-color-c62828 u-font-size-14px"><?= e($refError) ?></p>
            <?php endif; ?>

            <?php if ($notes): ?>
                <?php foreach ($notes as $n): ?>
                    <div class="note-block">
                        <p class="u-margin-0 u-white-space-pre-line"><?= e($n['text']) ?></p>
                        <?php if ($n['note_type'] && $n['note_type'] !== 'Regular'): ?>
                            <p class="u-margin-6px-0-0 u-font-size-12px u-color-text-dim"><?= e(L('col.type')) ?>: <?= e($n['note_type']) ?></p>
                        <?php endif; ?>
                        <?php if (is_editor()): ?>
                            <div class="u-margin-6px-0-0 u-display-flex u-gap-6px u-align-items-center">
                                <a class="btn btn-sm btn-icon" title="<?= e(L('crud.edit_entry')) ?>"
                                   href="note.php?id=<?= (int)$n['id'] ?>&amp;edit=1">&#9998;</a>
                                <form class="u-display-inline" method="post"
                                      data-confirm="<?= e(L('list.confirm_delete', L('type.note'), (string)$n['gramps_id'])) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="item_action" value="delete">
                                    <input type="hidden" name="item_type" value="notes">
                                    <input type="hidden" name="item_id" value="<?= (int)$n['id'] ?>">
                                    <button class="btn btn-sm btn-danger btn-icon"
                                            title="<?= e(L('common.delete')) ?>"><svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg></button>
                                </form>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <p class="u-color-text-dim u-margin-10px-0-0"><?= e(L('common.no_notes')) ?></p>
            <?php endif; ?>
        </div>

        <!-- ---------- Quellenzitate ---------- -->
        <div class="card">
            <h3 class="u-margin-0"><?= e(L('type.sources')) ?> (<?= count($citations) ?>)</h3>

            <?php if ($refMsg !== null && ($_POST['ref_action'] ?? '') === 'new_citation'): ?>
                <p class="u-margin-0-0-10px u-color-primary u-font-size-14px">&#10003; <?= e($refMsg) ?></p>
            <?php endif; ?>
            <?php if ($refError !== null && ($_POST['ref_action'] ?? '') === 'new_citation'): ?>
                <p class="u-margin-0-0-10px u-color-c62828 u-font-size-14px"><?= e($refError) ?></p>
            <?php endif; ?>

            <?php if ($citations): ?>
                <ul class="item-list">
                <?php foreach ($citations as $c): ?>
                    <li>
                        <span class="item-main">
                            <span class="item-title"><?= e($c['source_title'] ?: L('type.source') . ' ' . $c['gramps_id']) ?></span><br>
                            <span class="item-sub">
                                <?= e($c['source_author'] ?? '') ?>
                                <?= $c['page'] ? ' · ' . e(L('fmt.page')) . ' ' . e($c['page']) : '' ?>
                                <?= $c['date_raw'] ? ' · ' . e($c['date_raw']) : '' ?>
                            </span>
                            <?php if ($c['text']): ?>
                                <span class="item-sub u-display-block u-margin-top-2px"><?= e(mb_strimwidth($c['text'], 0, 120, '…')) ?></span>
                            <?php endif; ?>
                        </span>
                        <?php if (is_editor()): ?>
                            <span class="u-display-flex u-gap-6px u-align-items-center">
                                <a class="btn btn-sm btn-icon" title="<?= e(L('crud.edit_entry')) ?>"
                                   href="citation.php?id=<?= (int)$c['id'] ?>&amp;edit=1">&#9998;</a>
                                <form class="u-display-inline" method="post"
                                      data-confirm="<?= e(L('list.confirm_delete', L('type.citation'), (string)$c['gramps_id'])) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="item_action" value="delete">
                                    <input type="hidden" name="item_type" value="citations">
                                    <input type="hidden" name="item_id" value="<?= (int)$c['id'] ?>">
                                    <button class="btn btn-sm btn-danger btn-icon"
                                            title="<?= e(L('common.delete')) ?>"><svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/></svg></button>
                                </form>
                            </span>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <p class="u-color-text-dim u-margin-0"><?= e(L('common.no_citations')) ?></p>
            <?php endif; ?>
        </div>

        <!-- ---------- Attribute & URLs ---------- -->
        <?php if ($attrs || $urls): ?>
            <div class="card">
                <h3><?= e(L('person.more_info')) ?></h3>
                <?php if ($attrs): ?>
                    <table class="profile-meta">
                    <?php foreach ($attrs as $a): ?>
                        <tr><th><?= e($a['attr_type']) ?></th><td><?= e($a['attr_value']) ?></td></tr>
                    <?php endforeach; ?>
                    </table>
                <?php endif; ?>
                <?php if ($urls): ?>
                    <ul class="u-margin-10px-0-0 u-padding-left-18px u-font-size-13px">
                    <?php foreach ($urls as $u): ?>
                        <li>
                            <a href="<?= e($u['href']) ?>" target="_blank" rel="noopener"><?= e($u['description'] ?: $u['href']) ?></a>
                            <?php if ($u['link_type']): ?> <small>(<?= e($u['link_type']) ?>)</small><?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php if (is_editor()): ?>
<!-- ---------- Auswahldialog: Was moechten Sie hinzufuegen? ---------- -->
<dialog id="add-menu" class="crud-dialog">
    <h3><?= e(L('person.add_what')) ?></h3>
    <div class="u-display-flex u-flex-direction-column u-gap-8px u-min-width-260px">
        <button type="button" class="btn btn-outline" data-open-dialog="new-event"><?= e(L('event.new_title')) ?></button>
        <button type="button" class="btn btn-outline" data-open-dialog="new-family"><?= e(L('family.new_title')) ?></button>
        <button type="button" class="btn btn-outline" data-open-dialog="new-parents"><?= e(L('person.new_parents')) ?></button>
        <button type="button" class="btn btn-outline" data-open-dialog="new-assoc"><?= e(L('person.new_assoc_title')) ?></button>
        <button type="button" class="btn btn-outline" data-open-dialog="new-note"><?= e(L('person.new_note')) ?></button>
        <button type="button" class="btn btn-outline" data-open-dialog="new-citation"><?= e(L('person.new_citation')) ?></button>
        <button type="button" class="btn btn-outline" data-open-dialog="new-media"><?= e(L('person.upload_media')) ?></button>
    </div>
    <p class="u-text-align-right u-margin-bottom-0">
        <button type="button" class="btn btn-ghost" data-close-dialog="1"><?= e(L('common.cancel')) ?></button>
    </p>
</dialog>

<!-- ---------- Notiz-Dialog (bei Eingabefehler offen halten) ---------- -->
<dialog id="new-note" class="crud-dialog"
        <?= ($refError !== null && ($_POST['ref_action'] ?? '') === 'new_note') ? 'open' : '' ?>>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="ref_action" value="new_note">
        <h3><?= e(L('person.new_note')) ?></h3>
        <p>
            <textarea class="u-width-100 u-box-sizing-border-box" name="note_text" rows="5" required
                      placeholder="<?= e(L('person.note_placeholder')) ?>"></textarea>
        </p>
        <p class="u-text-align-right u-margin-bottom-0">
            <button type="button" class="btn btn-ghost" data-close-dialog="1"><?= e(L('common.cancel')) ?></button>
            <button type="submit" class="btn"><?= e(L('common.save')) ?></button>
        </p>
    </form>
</dialog>

<!-- ---------- Quellenzitat-Dialog ---------- -->
<dialog id="new-citation" class="crud-dialog"
        <?= ($refError !== null && ($_POST['ref_action'] ?? '') === 'new_citation') ? 'open' : '' ?>>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="ref_action" value="new_citation">
        <h3><?= e(L('person.new_citation')) ?></h3>
        <div class="u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-center">
            <input class="u-flex-2 u-min-width-180px" type="text" name="src_title" required
                   placeholder="<?= e(L('col.title')) ?> *">
            <input class="u-flex-1 u-min-width-130px" type="text" name="src_author"
                   placeholder="<?= e(L('col.author')) ?>">
            <input class="u-flex-1 u-min-width-130px" type="text" name="src_publication"
                   placeholder="<?= e(L('col.publication')) ?>">
            <input class="u-max-width-90px" type="text" name="cit_page"
                   placeholder="<?= e(L('col.page')) ?>">
        </div>
        <textarea class="u-width-100 u-box-sizing-border-box u-margin-top-8px" name="cit_text" rows="2"
                  placeholder="<?= e(L('col.text')) ?>"></textarea>
        <p class="u-margin-6px-0-8px u-font-size-12px u-color-text-dim"><?= e(L('person.src_hint')) ?></p>
        <p class="u-text-align-right u-margin-bottom-0">
            <button type="button" class="btn btn-ghost" data-close-dialog="1"><?= e(L('common.cancel')) ?></button>
            <button type="submit" class="btn"><?= e(L('common.save')) ?></button>
        </p>
    </form>
</dialog>

<!-- ---------- Ereignis-Dialog (auch fuer Bearbeiten via edit_event) ---------- -->
<dialog id="new-event" class="crud-dialog"
        <?= (($evtError !== null) || ($editEvent !== null)) ? 'open' : '' ?>>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="event_action" value="save">
        <input type="hidden" name="event_id" value="<?= $editEvent ? (int)$editEvent['id'] : '' ?>">
        <datalist id="evt-type-dl">
            <?php foreach (evt_presets() as $t): ?>
                <option value="<?= e($t) ?>"></option>
            <?php endforeach; ?>
        </datalist>
        <h3 data-new-title="<?= e(L('event.new_title')) ?>"><?= $editEvent ? e(L('event.edit_title')) : e(L('event.new_title')) ?></h3>
        <div class="u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-center">
            <input class="u-max-width-170px" type="text" name="event_type" list="evt-type-dl" required autocomplete="off"
                   placeholder="<?= e(L('col.type')) ?>"
                   value="<?= $editEvent ? e(evt_label((string)$editEvent['event_type'])) : '' ?>">
            <input type="date" name="date_val" title="<?= e(L('col.date')) ?>"
                   value="<?= e($editEvent['date_val'] ?? '') ?>">
            <input class="u-max-width-150px" type="text" name="date_raw"
                   placeholder="<?= e(L('field.date_raw')) ?>"
                   value="<?= e($editEvent['date_raw'] ?? '') ?>">
            <input class="u-max-width-150px" type="text" name="place_name"
                   placeholder="<?= e(L('col.place')) ?>"
                   value="<?= e($editEvent['place_name'] ?? '') ?>">
            <input class="u-max-width-200px" type="text" name="description"
                   placeholder="<?= e(L('col.description')) ?>"
                   value="<?= e($editEvent['description'] ?? '') ?>">
        </div>
        <p class="u-text-align-right u-margin-bottom-0">
            <button type="button" class="btn btn-ghost" data-close-dialog="1"><?= e(L('common.cancel')) ?></button>
            <button type="submit" class="btn"><?= e(L('common.save')) ?></button>
        </p>
    </form>
</dialog>

<!-- ---------- Familie / Partnerschaft-Dialog ---------- -->
<dialog id="new-family" class="crud-dialog"
        <?= ($relError !== null && ($_POST['rel_action'] ?? '') === 'new_family') ? 'open' : '' ?>>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="rel_action" value="new_family">
        <h3><?= e(L('family.new_title')) ?></h3>
        <div class="u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-center">
            <input class="u-max-width-280px" type="text" name="partner_id" data-people-picker="1"
                   autocomplete="off"
                   placeholder="<?= e(L('person.search_partner')) ?>">
            <input class="u-max-width-170px" type="text" name="rel_type" placeholder="<?= e(L('person.rel_type_placeholder')) ?>">
            <input type="date" name="marriage_date" title="<?= e(L('person.marriage_date')) ?>">
            <input class="u-max-width-170px" type="text" name="marriage_place" placeholder="<?= e(L('person.marriage_place')) ?>">
        </div>
        <p class="u-text-align-right u-margin-bottom-0">
            <button type="button" class="btn btn-ghost" data-close-dialog="1"><?= e(L('common.cancel')) ?></button>
            <button type="submit" class="btn"><?= e(L('family.create')) ?></button>
        </p>
    </form>
</dialog>

<!-- ---------- Eltern-Dialog (Vater/Mutter waehlen) ---------- -->
<dialog id="new-parents" class="crud-dialog"
        <?= ($relError !== null && ($_POST['rel_action'] ?? '') === 'new_parents') ? 'open' : '' ?>>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="rel_action" value="new_parents">
        <h3><?= e(L('person.new_parents')) ?></h3>
        <div class="u-display-flex u-flex-direction-column u-gap-8px">
            <input class="u-max-width-280px" type="text" name="father_id" data-people-picker="1" autocomplete="off"
                   placeholder="<?= e(L('person.father')) ?> *">
            <input class="u-max-width-280px" type="text" name="mother_id" data-people-picker="1" autocomplete="off"
                   placeholder="<?= e(L('person.mother')) ?>">
            <label class="u-font-size-13px u-display-flex u-gap-6px u-align-items-center">
                <input type="checkbox" name="replace_parents" value="1">
                <?= e(L('person.parents_replace')) ?>
            </label>
        </div>
        <p class="u-margin-8px-0 u-font-size-12px u-color-text-dim"><?= e(L('person.parents_hint')) ?></p>
        <p class="u-text-align-right u-margin-bottom-0">
            <button type="button" class="btn btn-ghost" data-close-dialog="1"><?= e(L('common.cancel')) ?></button>
            <button type="submit" class="btn"><?= e(L('common.save')) ?></button>
        </p>
    </form>
</dialog>

<!-- ---------- Verbindungs-Dialog ---------- -->
<dialog id="new-assoc" class="crud-dialog"
        <?= ($relError !== null && ($_POST['rel_action'] ?? '') === 'new_assoc') ? 'open' : '' ?>>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="rel_action" value="new_assoc">
        <h3><?= e(L('person.new_assoc_title')) ?></h3>
        <div class="u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-center">
            <input class="u-max-width-280px" type="text" name="other_id" data-people-picker="1"
                   autocomplete="off"
                   placeholder="<?= e(L('person.search_person')) ?>">
            <input class="u-max-width-200px" type="text" name="assoc_type" placeholder="<?= e(L('person.assoc_type_placeholder')) ?>">
        </div>
        <p class="u-text-align-right u-margin-bottom-0">
            <button type="button" class="btn btn-ghost" data-close-dialog="1"><?= e(L('common.cancel')) ?></button>
            <button type="submit" class="btn"><?= e(L('person.create_assoc')) ?></button>
        </p>
    </form>
</dialog>

<!-- ---------- Medien-Dialog (Hochladen und Verknuepfen) ---------- -->
<dialog id="new-media" class="crud-dialog"
        <?= ($mediaError !== null && ($_POST['media_action'] ?? '') !== 'unlink') ? 'open' : '' ?>>
    <h3><?= e(L('person.upload_media')) ?></h3>
    <form method="post" action="person.php?id=<?= $pid ?>" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="media_action" value="upload">
        <div class="u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-center">
            <input class="u-font-size-13px u-flex-1 u-min-width-180px" type="file" name="media_file" accept=".jpg,.jpeg,.png,.gif,.webp,.bmp,.tif,.tiff,.pdf"
                  >
            <input class="u-font-size-13px u-padding-6px-8px u-border-1px-solid-border u-border-radius-6px u-flex-1 u-min-width-140px" type="text" name="media_title" placeholder="<?= e(L('common.title_optional')) ?>"
                  >
        </div>
        <small class="u-color-text-dim u-font-size-12px"><?= e(L('person.upload_hint')) ?></small>
        <p class="u-text-align-right u-margin-10px-0-0">
            <button type="submit" class="btn"><?= e(L('common.upload')) ?></button>
        </p>
    </form>
    <?php if ($freeMedia): ?>
        <hr class="u-border-none u-border-top-1px-solid-border u-margin-14px-0">
        <form method="post" action="person.php?id=<?= $pid ?>">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="media_action" value="link">
            <div class="u-display-flex u-gap-8px u-align-items-center u-flex-wrap-wrap">
                <select class="u-font-size-13px u-padding-6px-8px u-border-1px-solid-border u-border-radius-6px u-flex-1 u-min-width-180px" name="media_id">
                    <option value=""><?= e(L('person.choose_media')) ?></option>
                    <?php foreach ($freeMedia as $fm): ?>
                        <option value="<?= (int)$fm['id'] ?>">
                            <?= e($fm['gramps_id'] . ' · ' . ($fm['title'] ?: L('common.no_title'))) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <p class="u-text-align-right u-margin-10px-0-0">
                <button type="submit" class="btn btn-outline"><?= e(L('common.link')) ?></button>
            </p>
        </form>
    <?php endif; ?>
    <p class="u-text-align-right u-margin-bottom-0">
        <button type="button" class="btn btn-ghost" data-close-dialog="1"><?= e(L('common.cancel')) ?></button>
    </p>
</dialog>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>