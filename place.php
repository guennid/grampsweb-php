<?php
/**
 * Ort-Detailseite
 * Aufruf: place.php?id=<id>  oder  place.php?gid=<Gramps-ID>
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/detail_helpers.php';
require_login();
require_once __DIR__ . '/includes/crud_form.php';
crud_edit_mode('places', $_GET['id'] ?? $_GET['gid'] ?? '', 'place.php');

$place = null;
if (!empty($_GET['id'])) {
    $place = dt_fetch(db(), 'places', ['id' => (int)$_GET['id']]);
} elseif (!empty($_GET['gid'])) {
    $place = dt_fetch(db(), 'places', ['gramps_id' => $_GET['gid']]);
}
if (!$place) {
    dt_not_found(L('type.place'), 'list.php?type=places', L('place.back_to_list'));
}

$pid = (int)$place['id'];

// Übergeordneter Ort (Enclosure-Elternteil)
$parent = null;
if ($place['parent_id']) {
    $stmt = db()->prepare('SELECT id, name FROM places WHERE id = ?');
    $stmt->execute([(int)$place['parent_id']]);
    $parent = $stmt->fetch() ?: null;
}

// Untergeordnete Orte (Einschließungen)
$stmt = db()->prepare(
    'SELECT id, gramps_id, name, place_type FROM places WHERE parent_id = ? ORDER BY name'
);
$stmt->execute([$pid]);
$children = $stmt->fetchAll();

// Alternative Namen
$stmt = db()->prepare(
    'SELECT name, lang, date_raw FROM place_alt_names WHERE place_id = ? ORDER BY name'
);
$stmt->execute([$pid]);
$altNames = $stmt->fetchAll();

// Ereignisse an diesem Ort
$stmt = db()->prepare(
    'SELECT ev.id, ev.gramps_id, ev.event_type, ev.date_val, ev.date_raw
       FROM events ev
      WHERE ev.place_id = ?'
    . (is_privacy_restricted() ? ' AND ' . privacy_event_condition_sql('ev.id') : '') . '
      ORDER BY ev.date_val IS NULL, ev.date_val'
);
$stmt->execute([$pid]);
$events = $stmt->fetchAll();

// Personen mit Ereignis an diesem Ort
$stmt = db()->prepare(
    'SELECT DISTINCT p.id, p.gramps_id, p.prefix, p.given_name, p.surname
       FROM event_participants ep
       JOIN events ev ON ev.id = ep.event_id
       JOIN people p  ON p.id = ep.person_id
      WHERE ev.place_id = ?'
    . (is_privacy_restricted() ? ' AND NOT ' . privacy_living_sql('p') : '') . '
      ORDER BY p.surname, p.given_name'
);
$stmt->execute([$pid]);
$people = $stmt->fetchAll();

// Notizen, Attribute, URLs, Tags
$stmt = db()->prepare(
    'SELECT n.* FROM note_links nl JOIN notes n ON n.id = nl.note_id
      WHERE nl.ref_type = "place" AND nl.ref_id = ?
      ORDER BY n.gramps_id'
);
$stmt->execute([$pid]);
$notes = $stmt->fetchAll();

$stmt = db()->prepare("SELECT * FROM attributes WHERE ref_type = 'place' AND ref_id = ? ORDER BY attr_type");
$stmt->execute([$pid]);
$attrs = $stmt->fetchAll();

$stmt = db()->prepare("SELECT * FROM urls WHERE ref_type = 'place' AND ref_id = ?");
$stmt->execute([$pid]);
$urls = $stmt->fetchAll();

$stmt = db()->prepare(
    'SELECT t.name, t.color FROM tag_links tl JOIN tags t ON t.id = tl.tag_id
      WHERE tl.ref_type = "place" AND tl.ref_id = ?'
);
$stmt->execute([$pid]);
$tags = $stmt->fetchAll();

// Kartenlink (OpenStreetMap)
$mapLink = '';
if ($place['latitude'] !== null && $place['longitude'] !== null) {
    $lat = number_format((float)$place['latitude'], 6);
    $lon = number_format((float)$place['longitude'], 6);
    $mapLink = '<a href="https://www.openstreetmap.org/?mlat=' . $lat . '&amp;mlon=' . $lon . '#map=14/' . $lat . '/' . $lon
             . '" target="_blank" rel="noopener">' . e(L('place.show_map')) . '</a>';
}

$page_title = $place['name'];
$active     = 'places';
include __DIR__ . '/includes/header.php';
?>

<?= dt_back_link('list.php?type=places', L('place.back_to_list')) ?>
<?= crud_saved_note() ?>

<div class="card profile-head">
    <div class="profile-info">
        <?= crud_edit_button('place.php', (int)$place['id']) ?>
        <h2 class="u-margin-0-0-4px"><?= e($place['name']) ?></h2>
        <p class="u-margin-0-0-10px u-color-text-dim u-font-size-13px"><?= e($place['gramps_id']) ?></p>

        <?php if ($tags): ?>
            <p class="u-margin-0-0-10px">
                <?php foreach ($tags as $t): ?>
                    <span class="tag-chip" <?= $t['color'] ? 'data-css="' . e(json_encode(['background' => $t['color']])) . '"' : '' ?>><?= e($t['name']) ?></span>
                <?php endforeach; ?>
            </p>
        <?php endif; ?>

        <?= dt_meta_table([
            L('col.type')      => $place['place_type'] ? e($place['place_type']) : null,
            L('place.parent')  => $parent
                ? '<a href="place.php?id=' . (int)$parent['id'] . '">' . e($parent['name']) . '</a>'
                : null,
            L('col.coords')    => $place['latitude'] !== null
                ? e(number_format((float)$place['latitude'], 5) . ', ' . number_format((float)$place['longitude'], 5)) . ($mapLink ? ' · ' . $mapLink : '')
                : null,
        ]) ?>

        <?php if ($altNames): ?>
            <h4 class="u-margin-14px-0-6px u-font-size-14px"><?= e(L('place.alt_names')) ?></h4>
            <ul class="u-margin-0 u-padding-left-18px u-font-size-13px">
            <?php foreach ($altNames as $an): ?>
                <li>
                    <?= e($an['name']) ?>
                    <?= $an['lang'] ? ' <small>(' . e($an['lang']) . ')</small>' : '' ?>
                    <?= $an['date_raw'] ? ' <small>(' . e($an['date_raw']) . ')</small>' : '' ?>
                </li>
            <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
</div>

<?= dt_media_gallery_section(db(), 'place', $pid) ?>

<div class="grid">
    <div>
        <div class="card">
            <h3><?= e(L('place.events_here')) ?> (<?= count($events) ?>)</h3>
            <?php if ($events): ?>
                <table class="data">
                    <thead><tr><th><?= e(L('col.type')) ?></th><th><?= e(L('col.date')) ?></th></tr></thead>
                    <tbody>
                    <?php foreach ($events as $ev): ?>
                        <tr>
                            <td><a href="event.php?id=<?= (int)$ev['id'] ?>"><?= e($ev['event_type']) ?></a></td>
                            <td><?= e(dt_event_date($ev['date_val'], $ev['date_raw'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <p class="u-color-text-dim u-margin-0"><?= e(L('event.none')) ?></p>
            <?php endif; ?>
        </div>

        <?php if ($people): ?>
            <div class="card">
                <h3><?= e(L('place.people_here')) ?> (<?= count($people) ?>)</h3>
                <ul class="item-list">
                <?php foreach ($people as $p): ?>
                    <li>
                        <span class="item-main">
                            <span class="item-title"><?= dt_person_link((int)$p['id'], trim($p['prefix'] . ' ' . $p['given_name'] . ' ' . $p['surname'])) ?></span><br>
                            <span class="item-sub"><?= e($p['gramps_id']) ?></span>
                        </span>
                    </li>
                <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if ($children): ?>
            <div class="card">
                <h3><?= e(L('place.enclosing')) ?> (<?= count($children) ?>)</h3>
                <ul class="item-list">
                <?php foreach ($children as $c): ?>
                    <li>
                        <span class="item-main">
                            <span class="item-title"><a href="place.php?id=<?= (int)$c['id'] ?>"><?= e($c['name']) ?></a></span><br>
                            <span class="item-sub"><?= e($c['place_type']) ?></span>
                        </span>
                    </li>
                <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
    </div>

    <div>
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

        <?php if ($urls): ?>
            <div class="card">
                <h3><?= e(L('common.weblinks')) ?></h3>
                <ul class="u-margin-0 u-padding-left-18px u-font-size-13px">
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
                        <p class="u-margin-0 u-white-space-pre-line"><?= e($n['text']) ?></p>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <p class="u-color-text-dim u-margin-0"><?= e(L('common.no_notes')) ?></p>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>