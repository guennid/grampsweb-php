<?php
/**
 * Ereignis-Detailseite
 * Aufruf: event.php?id=<id>  oder  event.php?gid=<Gramps-ID>
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/detail_helpers.php';
require_login();
require_once __DIR__ . '/includes/crud_form.php';
crud_edit_mode('events', $_GET['id'] ?? $_GET['gid'] ?? '', 'event.php');

$event = null;
if (!empty($_GET['id'])) {
    $event = dt_fetch(db(), 'events', ['id' => (int)$_GET['id']]);
} elseif (!empty($_GET['gid'])) {
    $event = dt_fetch(db(), 'events', ['gramps_id' => $_GET['gid']]);
}
if (!$event) {
    dt_not_found(L('type.event'), 'list.php?type=events', L('event.back_to_list'));
}

$eid = (int)$event['id'];

// DSGVO: Ereignisse mit lebenden Teilnehmern/Familien fuer Gaeste sperren.
if (!privacy_event_allowed(db(), $eid)) {
    dt_privacy_masked('list.php?type=events', L('event.back_to_list'));
}

// Ort
$place = null;
if ($event['place_id']) {
    $stmt = db()->prepare('SELECT id, name FROM places WHERE id = ?');
    $stmt->execute([(int)$event['place_id']]);
    $place = $stmt->fetch() ?: null;
}

// Beteiligte Personen
$stmt = db()->prepare(
    'SELECT p.id, p.gramps_id, p.prefix, p.given_name, p.surname, ep.role, ep.priv,
            p.birth_date, p.death_date, p.death_date_raw
       FROM event_participants ep
       JOIN people p ON p.id = ep.person_id
      WHERE ep.event_id = ?
      ORDER BY ep.role, p.surname, p.given_name'
);
$stmt->execute([$eid]);
$participants = $stmt->fetchAll();

// Quellenzitate
$stmt = db()->prepare(
    'SELECT c.*, s.title AS source_title, s.author AS source_author
       FROM event_citations ec
       JOIN citations c ON c.id = ec.citation_id
       LEFT JOIN sources s ON s.id = c.source_id
      WHERE ec.event_id = ?
      ORDER BY c.gramps_id'
);
$stmt->execute([$eid]);
$citations = $stmt->fetchAll();

// Notizen, Attribute, URLs, Tags
$stmt = db()->prepare(
    'SELECT n.* FROM note_links nl JOIN notes n ON n.id = nl.note_id
      WHERE nl.ref_type = "event" AND nl.ref_id = ?
      ORDER BY n.gramps_id'
);
$stmt->execute([$eid]);
$notes = $stmt->fetchAll();

$stmt = db()->prepare("SELECT * FROM attributes WHERE ref_type = 'event' AND ref_id = ? ORDER BY attr_type");
$stmt->execute([$eid]);
$attrs = $stmt->fetchAll();

$stmt = db()->prepare("SELECT * FROM urls WHERE ref_type = 'event' AND ref_id = ?");
$stmt->execute([$eid]);
$urls = $stmt->fetchAll();

$stmt = db()->prepare(
    'SELECT t.name, t.color FROM tag_links tl JOIN tags t ON t.id = tl.tag_id
      WHERE tl.ref_type = "event" AND tl.ref_id = ?'
);
$stmt->execute([$eid]);
$tags = $stmt->fetchAll();

$page_title = L('event.title', $event['event_type']);
$active     = 'events';
include __DIR__ . '/includes/header.php';
?>

<?= dt_back_link('list.php?type=events', L('event.back_to_list')) ?>
<?= crud_saved_note() ?>

<div class="card profile-head">
    <div class="profile-info">
        <?= crud_edit_button('event.php', (int)$event['id']) ?>
        <h2 class="u-margin-0-0-4px"><?= e($event['event_type']) ?> <?= dt_priv_badge($event['priv'] ?? 0) ?></h2>
        <p class="u-margin-0-0-10px u-color-text-dim u-font-size-13px"><?= e($event['gramps_id']) ?></p>

        <?php if ($tags): ?>
            <p class="u-margin-0-0-10px">
                <?php foreach ($tags as $t): ?>
                    <span class="tag-chip" <?= $t['color'] ? 'data-css="' . e(json_encode(['background' => $t['color']])) . '"' : '' ?>><?= e($t['name']) ?></span>
                <?php endforeach; ?>
            </p>
        <?php endif; ?>

        <?= dt_meta_table([
            L('col.date')        => dt_event_date($event['date_val'], $event['date_raw']) ?: null,
            L('col.place')       => $place
                ? '<a href="place.php?id=' . (int)$place['id'] . '">' . e($place['name']) . '</a>'
                : null,
            L('col.description') => $event['description'] ? e($event['description']) : null,
        ]) ?>
    </div>
</div>

<?= dt_media_gallery_section(db(), 'event', $eid) ?>

<div class="grid">
    <div>
        <div class="card">
            <h3><?= e(L('col.persons')) ?> (<?= count($participants) ?>)</h3>
            <?php if ($participants): ?>
                <table class="data">
                    <thead><tr><th><?= e(L('col.person')) ?></th><th><?= e(L('col.role')) ?></th></tr></thead>
                    <tbody>
                    <?php foreach ($participants as $p): ?>
                        <tr>
                            <td><?= dt_person_link((int)$p['id'], trim($p['prefix'] . ' ' . $p['given_name'] . ' ' . $p['surname'])) ?></td>
                            <td><?= e($p['role'] ?: '–') ?> <?= dt_priv_badge($p['priv'] ?? 0) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <p class="u-color-text-dim u-margin-0"><?= e(L('event.no_participants')) ?></p>
            <?php endif; ?>
        </div>

        <div class="card">
            <h3><?= e(L('type.sources')) ?> (<?= count($citations) ?>)</h3>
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
                                <span class="item-sub u-display-block u-margin-top-2px"><?= e(mb_strimwidth($c['text'], 0, 140, '…')) ?></span>
                            <?php endif; ?>
                        </span>
                    </li>
                <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <p class="u-color-text-dim u-margin-0"><?= e(L('common.no_citations')) ?></p>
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
                        <?php if ($n['note_type'] && $n['note_type'] !== 'Regular'): ?>
                            <p class="u-margin-6px-0-0 u-font-size-12px u-color-text-dim"><?= e(L('col.type')) ?>: <?= e($n['note_type']) ?></p>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <p class="u-color-text-dim u-margin-0"><?= e(L('common.no_notes')) ?></p>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>