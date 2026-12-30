<?php
/**
 * Familiendetail (Ehe-/Partnerschafts-Gruppe)
 * Aufruf: family.php?id=<id>  oder  family.php?gid=<Gramps-ID>
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/detail_helpers.php';
require_login();
require_once __DIR__ . '/includes/crud_form.php';
require_once __DIR__ . '/includes/events_lib.php';
crud_edit_mode('families', $_GET['id'] ?? $_GET['gid'] ?? '', 'family.php');

$family = null;
if (!empty($_GET['id'])) {
    $family = dt_fetch(db(), 'families', ['id' => (int)$_GET['id']]);
} elseif (!empty($_GET['gid'])) {
    $family = dt_fetch(db(), 'families', ['gramps_id' => $_GET['gid']]);
}
if (!$family) {
    dt_not_found(L('type.family'), 'list.php?type=families', L('family.back_to_list'));
}

$fid = (int)$family['id'];

/** Partner-Name (inkl. Link) bauen */
function family_partner(?int $id, string $fallback): string
{
    if (!$id) {
        return e($fallback);
    }
    $stmt = db()->prepare('SELECT prefix, given_name, surname FROM people WHERE id = ?');
    $stmt->execute([$id]);
    $p = $stmt->fetch();
    if (!$p) {
        return e($fallback);
    }
    $name = trim($p['prefix'] . ' ' . $p['given_name'] . ' ' . $p['surname']);
    return dt_person_link($id, $name);
}

$husbandHtml = family_partner($family['husband_id'] ? (int)$family['husband_id'] : null, '–');
$wifeHtml    = family_partner($family['wife_id'] ? (int)$family['wife_id'] : null, '–');

// Kinder
$stmt = db()->prepare(
    'SELECT p.id, p.gramps_id, p.prefix, p.given_name, p.surname, p.sex, fc.priv
       FROM family_children fc
       JOIN people p ON p.id = fc.child_id
      WHERE fc.family_id = ?
      ORDER BY p.surname, p.given_name'
);
$stmt->execute([$fid]);
$children = $stmt->fetchAll();

// Ereignisse der Familie (Heirat, Scheidung, ...)
$stmt = db()->prepare(
    'SELECT ev.*, pl.name AS place_name
       FROM event_families ef
       JOIN events ev ON ev.id = ef.event_id
       LEFT JOIN places pl ON pl.id = ev.place_id
      WHERE ef.family_id = ?
      ORDER BY ev.date_val IS NULL, ev.date_val'
);
$stmt->execute([$fid]);
$famEvents = $stmt->fetchAll();

// Vorausfuellung fuer den Ereignis-Editor (via ?edit_event=<id>)
$editEvent = null;
if (!empty($_GET['edit_event'])) {
    $st = db()->prepare(
        'SELECT e.*, pl.name AS place_name
           FROM events e
           LEFT JOIN places pl ON pl.id = e.place_id
          WHERE e.id = ?'
    );
    $st->execute([(int)$_GET['edit_event']]);
    $editEvent = $st->fetch() ?: null;
}

// ---------- Beziehungs-Aktionen: Partner setzen/leeren, Kinder (an/abmelden) ----------

/** Person aus Freitext-Auswahl aufloesen: interne ID, Gramps-ID oder "I0004 · Name" */
function family_pick_person(string $raw): ?int
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    if (ctype_digit($raw)) {
        $st = db()->prepare('SELECT id FROM people WHERE id = ?');
        $st->execute([(int)$raw]);
        $id = $st->fetchColumn();
        return $id !== false ? (int)$id : null;
    }
    if (preg_match('/^[A-Za-z]+\d+/', $raw, $m)) {
        $st = db()->prepare('SELECT id FROM people WHERE gramps_id = ?');
        $st->execute([$m[0]]);
        $id = $st->fetchColumn();
        return $id !== false ? (int)$id : null;
    }
    // Fallback: eindeutiger Name statt ID (siehe crud_resolve_ref)
    $norm = trim((string)preg_replace('/\s+/u', ' ', $raw));
    if ($norm !== '') {
        $st = db()->prepare(
            "SELECT id FROM people
               WHERE CONCAT_WS(' ', TRIM(COALESCE(prefix, '')), COALESCE(given_name, ''), COALESCE(surname, '')) = ?
                  OR CONCAT_WS(' ', COALESCE(given_name, ''), COALESCE(surname, '')) = ?
               LIMIT 2"
        );
        $st->execute([$norm, $norm]);
        $ids = $st->fetchAll(PDO::FETCH_COLUMN);
        if (count($ids) === 1) {
            return (int)$ids[0];
        }
    }
    return null;
}

$famMsg   = null;
$famError = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['fam_action'] ?? '') !== '') {
    require_editor();
    csrf_check();
    $action = (string)$_POST['fam_action'];
    try {
        if ($action === 'set_partner') {
            $slot = $_POST['slot'] === 'wife' ? 'wife_id' : 'husband_id';
            $pid  = family_pick_person((string)($_POST['person_id'] ?? ''));
            if ($pid === null) {
                throw new RuntimeException(L('common.pick_person'));
            }
            db()->prepare("UPDATE families SET `{$slot}` = ? WHERE id = ?")->execute([$pid, $fid]);
            $famMsg = L('family.partners_updated');
        } elseif ($action === 'clear_partner') {
            $slot = $_POST['slot'] === 'wife' ? 'wife_id' : 'husband_id';
            db()->prepare("UPDATE families SET `{$slot}` = NULL WHERE id = ?")->execute([$fid]);
            $famMsg = L('family.partner_cleared');
        } elseif ($action === 'add_child') {
            $cid = family_pick_person((string)($_POST['child_id'] ?? ''));
            if ($cid === null) {
                throw new RuntimeException(L('common.pick_child'));
            }
            db()->prepare('INSERT IGNORE INTO family_children (family_id, child_id) VALUES (?, ?)')
                ->execute([$fid, $cid]);
            // Zeitstempel der Familie anheben, damit der Sync die Änderung sieht
            db()->prepare('UPDATE families SET updated_at = NOW() WHERE id = ?')->execute([$fid]);
            $famMsg = L('family.child_added');
        } elseif ($action === 'del_child') {
            $cid = (int)($_POST['child_id'] ?? 0);
            db()->prepare('DELETE FROM family_children WHERE family_id = ? AND child_id = ?')
                ->execute([$fid, $cid]);
            db()->prepare('UPDATE families SET updated_at = NOW() WHERE id = ?')->execute([$fid]);
            $famMsg = L('family.child_link_removed');
        }
    } catch (RuntimeException $ex) {
        $famError = $ex->getMessage();
    }
}

// ---------- Ereignis-Aktionen der Familie: anlegen / aendern / entfernen ----------
$fevtMsg   = null;
$fevtError = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['fevt_action'] ?? '') !== '') {
    require_editor();
    csrf_check();
    $action = (string)$_POST['fevt_action'];
    try {
        if ($action === 'save') {
            $eid   = (int)($_POST['event_id'] ?? 0) ?: null;
            $type  = (string)($_POST['event_type'] ?? '');
            $newId = evt_upsert_family_event(
                $fid, $eid, $type,
                (string)($_POST['date_val'] ?? ''),
                (string)($_POST['date_raw'] ?? ''),
                (string)($_POST['place_name'] ?? ''),
                (string)($_POST['description'] ?? '')
            );
            crud_log_change('events', $newId, evt_label(evt_canonical($type)), $eid ? 'Geändert' : 'Angelegt');
            $fevtMsg = $eid ? L('event.updated') : L('event.added');
        } elseif ($action === 'delete') {
            $eid = (int)($_POST['event_id'] ?? 0);
            evt_unlink_family_event($eid, $fid);
            $fevtMsg = L('event.removed_family');
        }
    } catch (RuntimeException $ex) {
        $fevtError = $ex->getMessage();
    }
}

// Alle Personen fuer die Auswahl-Listen
$allPeople = db()->query(
    "SELECT id, gramps_id, prefix, given_name, surname FROM people ORDER BY surname, given_name, prefix"
)->fetchAll();

// Notizen
$stmt = db()->prepare(
    'SELECT n.* FROM note_links nl JOIN notes n ON n.id = nl.note_id
      WHERE nl.ref_type = "family" AND nl.ref_id = ?
      ORDER BY n.gramps_id'
);
$stmt->execute([$fid]);
$notes = $stmt->fetchAll();

// Attribute, URLs, Tags
$stmt = db()->prepare("SELECT * FROM attributes WHERE ref_type = 'family' AND ref_id = ? ORDER BY attr_type");
$stmt->execute([$fid]);
$attrs = $stmt->fetchAll();

$stmt = db()->prepare("SELECT * FROM urls WHERE ref_type = 'family' AND ref_id = ?");
$stmt->execute([$fid]);
$urls = $stmt->fetchAll();

$stmt = db()->prepare(
    'SELECT t.name, t.color FROM tag_links tl JOIN tags t ON t.id = tl.tag_id
      WHERE tl.ref_type = "family" AND tl.ref_id = ?'
);
$stmt->execute([$fid]);
$tags = $stmt->fetchAll();

$page_title = L('family.title', $family['gramps_id']);
$active     = 'families';
include __DIR__ . '/includes/header.php';
?>

<?= dt_back_link('list.php?type=families', L('family.back_to_list')) ?>
<?= bm_button('families', (int)$family['id'], L('bm.label')) ?>
<?= crud_saved_note() ?>

<div class="card profile-head">
    <div class="profile-info">
        <?= crud_edit_button('family.php', (int)$family['id']) ?>
        <h2 style="margin:0 0 4px"><?= e(L('family.title', $family['gramps_id'])) ?> <?= dt_priv_badge($family['priv'] ?? 0) ?></h2>
        <?php if ($tags): ?>
            <p style="margin:0 0 10px">
                <?php foreach ($tags as $t): ?>
                    <span class="tag-chip" <?= $t['color'] ? 'style="background:' . e($t['color']) . '"' : '' ?>><?= e($t['name']) ?></span>
                <?php endforeach; ?>
            </p>
        <?php endif; ?>

        <?= dt_meta_table([
            L('col.husband')           => $husbandHtml,
            L('col.wife')              => $wifeHtml,
            L('common.relationship')   => $family['rel_type'] ? e($family['rel_type']) : null,
            L('col.marriage')          => dt_event_date($family['marriage_date'], $family['marriage_date_raw']) ?: null,
            L('family.marriage_place') => $family['marriage_place'] ? e($family['marriage_place']) : null,
        ]) ?>
    </div>
</div>

<div class="grid">
    <div>
        <!-- ---------- Ereignisse (Heirat, Scheidung, ...) ---------- -->
        <div class="card">
            <h3><?= e(L('type.events')) ?> (<?= count($famEvents) ?>)</h3>
            <?php if ($fevtMsg): ?>
                <p style="margin:0 0 10px;color:var(--primary);font-size:14px">&#10003; <?= e($fevtMsg) ?></p>
            <?php endif; ?>
            <?php if ($fevtError): ?>
                <p style="margin:0 0 10px;color:#c62828;font-size:14px"><?= e($fevtError) ?></p>
            <?php endif; ?>
            <?php if ($famEvents): ?>
                <table class="data">
                    <thead><tr><th><?= e(L('col.type')) ?></th><th><?= e(L('col.date')) ?></th><th><?= e(L('col.place')) ?></th><?php if (is_editor()): ?><th></th><?php endif; ?></tr></thead>
                    <tbody>
                    <?php foreach ($famEvents as $ev): ?>
                        <tr>
                            <td><a href="event.php?id=<?= (int)$ev['id'] ?>"><?= e(evt_label((string)$ev['event_type'])) ?></a></td>
                            <td><?= e(dt_event_date($ev['date_val'], $ev['date_raw'])) ?></td>
                            <td><?= e($ev['place_name'] ?? '–') ?></td>
                            <?php if (is_editor()): ?>
                                <td style="white-space:nowrap;text-align:right">
                                    <a class="btn btn-sm" href="family.php?id=<?= $fid ?>&amp;edit_event=<?= (int)$ev['id'] ?>"><?= e(L('common.edit')) ?></a>
                                    <form method="post" style="display:inline"
                                          onsubmit="return confirm('<?= e(L("event.confirm_delete")) ?>')">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="fevt_action" value="delete">
                                        <input type="hidden" name="event_id" value="<?= (int)$ev['id'] ?>">
                                        <button class="btn btn-sm" style="color:#c62828"><?= e(L('common.delete')) ?></button>
                                    </form>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <p style="color:var(--text-dim);margin:0"><?= e(L('event.none')) ?></p>
            <?php endif; ?>

            <?php if (is_editor()): ?>
                <!-- Ereignis anlegen / bearbeiten -->
                <form method="post" style="margin-top:14px;border-top:1px solid var(--border);padding-top:12px">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="fevt_action" value="save">
                    <input type="hidden" name="event_id" value="<?= $editEvent ? (int)$editEvent['id'] : '' ?>">
                    <datalist id="evt-type-dl">
                        <?php foreach (evt_presets() as $t): ?>
                            <option value="<?= e($t) ?>"></option>
                        <?php endforeach; ?>
                    </datalist>
                    <label style="display:block;font-size:13px;font-weight:600;margin-bottom:6px">
                        <?= $editEvent ? e(L('event.edit_title')) : e(L('event.new_title')) ?>
                    </label>
                    <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
                        <input type="text" name="event_type" list="evt-type-dl" required
                               style="max-width:170px" placeholder="<?= e(L('col.type')) ?>"
                               value="<?= e($editEvent ? evt_label((string)$editEvent['event_type']) : '') ?>">
                        <input type="date" name="date_val" title="<?= e(L('col.date')) ?>"
                               value="<?= e($editEvent['date_val'] ?? '') ?>">
                        <input type="text" name="date_raw" style="max-width:150px"
                               placeholder="<?= e(L('field.date_raw')) ?>"
                               value="<?= e($editEvent['date_raw'] ?? '') ?>">
                        <input type="text" name="place_name" style="max-width:150px"
                               placeholder="<?= e(L('col.place')) ?>"
                               value="<?= e($editEvent['place_name'] ?? '') ?>">
                        <input type="text" name="description" style="max-width:200px"
                               placeholder="<?= e(L('col.description')) ?>"
                               value="<?= e($editEvent['description'] ?? '') ?>">
                        <button class="btn btn-sm"><?= e(L('common.save')) ?></button>
                        <?php if ($editEvent): ?>
                            <a class="btn btn-sm" href="family.php?id=<?= $fid ?>"><?= e(L('common.cancel')) ?></a>
                        <?php endif; ?>
                    </div>
                </form>
            <?php endif; ?>
        </div>

        <?php if ($famMsg): ?>
            <div class="card"><p style="margin:0;color:var(--primary);font-size:14px">&#10003; <?= e($famMsg) ?></p></div>
        <?php endif; ?>
        <?php if ($famError): ?>
            <div class="card"><p style="margin:0;color:#c62828;font-size:14px"><?= e($famError) ?></p></div>
        <?php endif; ?>

        <?php if (is_editor()): ?>
            <datalist id="people-search-dl">
                <?php foreach ($allPeople as $p): ?>
                    <?php // value = reine Gramps-ID (zuverlaessig aufloesbar),
                          //angezeigt wird "ID · Name" ?>
                    <option value="<?= e((string)$p['gramps_id']) ?>"><?= e($p['gramps_id'] . ' · ' . trim($p['prefix'] . ' ' . $p['given_name'] . ' ' . $p['surname'])) ?></option>
                <?php endforeach; ?>
            </datalist>
            <div class="card">
                <h3><?= e(L('family.partners_title')) ?></h3>
                <?php foreach (['husband' => [L('family.husband_slot'), $family['husband_id']], 'wife' => [L('family.wife_slot'), $family['wife_id']]] as $slot => [$label, $curId]):
                    $curName = '';
                    if ($curId) {
                        $st = db()->prepare('SELECT prefix, given_name, surname FROM people WHERE id = ?');
                        $st->execute([$curId]);
                        $p0     = $st->fetch();
                        $curName = $p0 ? trim($p0['prefix'] . ' ' . $p0['given_name'] . ' ' . $p0['surname']) : '?';
                    }
                ?>
                    <form method="post" style="margin:0 0 10px">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="fam_action" value="set_partner">
                        <input type="hidden" name="slot" value="<?= $slot ?>">
                        <label style="display:block;font-size:12px;font-weight:600;color:var(--text-dim);margin-bottom:4px">
                            <?= e($label) ?><?= $curId ? ' (' . e(L('family.current', $curName)) . ')' : ':' ?>
                        </label>
                        <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center">
                            <input type="text" name="person_id" list="people-search-dl"
                                   style="max-width:280px" autocomplete="off"
                                   placeholder="<?= e(L('common.search_name')) ?>">
                            <button class="btn btn-sm"><?= e(L('family.set_partner')) ?></button>
                            <?php if ($curId): ?>
                                <button class="btn btn-sm" name="fam_action" value="clear_partner"
                                        onclick="return confirm('<?= e(L("family.confirm_clear")) ?>')"
                                        style="color:#c62828"><?= e(L('family.clear')) ?></button>
                            <?php endif; ?>
                        </div>
                    </form>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div class="card">
            <h3><?= e(L('col.children')) ?> (<?= count($children) ?>)</h3>
            <?php if ($children): ?>
                <table class="data">
                    <thead><tr><th><?= e(L('col.name')) ?></th><th><?= e(L('col.gender')) ?></th><th>Gramps-ID</th><?php if (is_editor()): ?><th></th><?php endif; ?></tr></thead>
                    <tbody>
                    <?php foreach ($children as $c): ?>
                        <tr>
                            <td><?= dt_person_link((int)$c['id'], trim($c['prefix'] . ' ' . $c['given_name'] . ' ' . $c['surname'])) ?> <?= dt_priv_badge($c['priv'] ?? 0) ?></td>
                            <td><?= e(['M' => L('common.male'), 'F' => L('common.female')][$c['sex']] ?? L('common.unknown')) ?></td>
                            <td><?= e($c['gramps_id']) ?></td>
                            <?php if (is_editor()): ?>
                                <td style="text-align:right">
                                    <form method="post" style="display:inline"
                                          onsubmit="return confirm('<?= e(L("family.confirm_remove_child")) ?>')">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="fam_action" value="del_child">
                                        <input type="hidden" name="child_id" value="<?= (int)$c['id'] ?>">
                                        <button class="btn btn-sm" style="color:#c62828" title="<?= e(L('family.remove_link')) ?>">&#10005;</button>
                                    </form>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <p style="color:var(--text-dim);margin:0"><?= e(L('family.no_children')) ?></p>
            <?php endif; ?>

            <?php if (is_editor()): ?>
                <form method="post" style="margin-top:14px;border-top:1px solid var(--border);padding-top:12px">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="fam_action" value="add_child">
                    <label style="display:block;font-size:13px;font-weight:600;margin-bottom:6px">
                        <?= e(L('family.add_child')) ?>
                    </label>
                    <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
                        <input type="text" name="child_id" list="people-search-dl"
                               style="max-width:280px" autocomplete="off"
                               placeholder="<?= e(L('common.search_name')) ?>">
                        <button class="btn btn-sm"><?= e(L('family.add_child_btn')) ?></button>
                    </div>
                </form>
            <?php endif; ?>
        </div>

        <?php if ($attrs): ?>
            <div class="card">
                <h3><?= e(L('common.attributes')) ?></h3>
                <table class="profile-meta">
                <?php foreach ($attrs as $a): ?>
                    <tr><th><?= e($a['attr_type']) ?></th><td><?= e($a['attr_value']) ?></td></tr>
                <?php endforeach; ?>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <div>
        <?php if ($urls): ?>
            <div class="card">
                <h3><?= e(L('common.weblinks')) ?></h3>
                <ul style="margin:0;padding-left:18px;font-size:13px">
                <?php foreach ($urls as $u): ?>
                    <li><a href="<?= e($u['href']) ?>" target="_blank" rel="noopener"><?= e($u['description'] ?: $u['href']) ?></a>
                        <?php if ($u['link_type']): ?> <small>(<?= e($u['link_type']) ?>)</small><?php endif; ?></li>
                <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <div class="card">
            <h3><?= e(L('type.notes')) ?> (<?= count($notes) ?>)</h3>
            <?php if ($notes): ?>
                <?php foreach ($notes as $n): ?>
                    <div class="note-block">
                        <p style="margin:0;white-space:pre-line"><?= e($n['text']) ?></p>
                        <?php if ($n['note_type'] && $n['note_type'] !== 'Regular'): ?>
                            <p style="margin:6px 0 0;font-size:12px;color:var(--text-dim)"><?= e(L('col.type')) ?>: <?= e($n['note_type']) ?></p>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <p style="color:var(--text-dim);margin:0"><?= e(L('common.no_notes')) ?></p>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>