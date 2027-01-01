<?php
/**
 * Quellenzitat-Detailseite
 * Aufruf: citation.php?id=<id>  oder  citation.php?gid=<Gramps-ID>
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/detail_helpers.php';
require_login();
require_once __DIR__ . '/includes/crud_form.php';
crud_edit_mode('citations', $_GET['id'] ?? $_GET['gid'] ?? '', 'citation.php');

$citation = null;
if (!empty($_GET['id'])) {
    $citation = dt_fetch(db(), 'citations', ['id' => (int)$_GET['id']]);
} elseif (!empty($_GET['gid'])) {
    $citation = dt_fetch(db(), 'citations', ['gramps_id' => $_GET['gid']]);
}
if (!$citation) {
    dt_not_found(L('type.citation'), 'list.php?type=citations', L('citation.back_to_list'));
}

$cid = (int)$citation['id'];

// DSGVO: Zitate zu lebenden Personen/Ereignissen fuer Gaeste sperren.
if (!privacy_citation_allowed(db(), $citation)) {
    dt_privacy_masked('list.php?type=citations', L('citation.back_to_list'));
}

/** Kleine Hilfsfunktion: Personenname als Link oder '–' */
function citation_person_link(?array $p): string
{
    if (!$p) {
        return '–';
    }
    return dt_person_link((int)$p['id'], trim($p['prefix'] . ' ' . $p['given_name'] . ' ' . $p['surname']));
}

// Quelle
$source = null;
if ($citation['source_id']) {
    $stmt = db()->prepare('SELECT id, title, gramps_id FROM sources WHERE id = ?');
    $stmt->execute([(int)$citation['source_id']]);
    $source = $stmt->fetch() ?: null;
}

// Zugordnete Person (direkt am Zitat)
$directPerson = null;
if ($citation['person_id']) {
    $stmt = db()->prepare('SELECT id, prefix, given_name, surname FROM people WHERE id = ?');
    $stmt->execute([(int)$citation['person_id']]);
    $directPerson = $stmt->fetch() ?: null;
}

// Personen ueber person_citations
$stmt = db()->prepare(
    'SELECT p.id, p.prefix, p.given_name, p.surname, p.birth_date, p.death_date, p.death_date_raw
       FROM person_citations pc
       JOIN people p ON p.id = pc.person_id
      WHERE pc.citation_id = ?
      ORDER BY p.surname, p.given_name'
);
$stmt->execute([$cid]);
$linkedPeople = array_values(array_filter($stmt->fetchAll(), static function (array $p): bool {
    return !is_privacy_restricted() || !person_is_living($p);
}));

// Zugeordnetes Ereignis
$event = null;
if ($citation['event_id']) {
    $stmt = db()->prepare('SELECT id, gramps_id, event_type FROM events WHERE id = ?');
    $stmt->execute([(int)$citation['event_id']]);
    $event = $stmt->fetch() ?: null;
}

// Ereignisse ueber event_citations
$stmt = db()->prepare(
    'SELECT ev.id, ev.gramps_id, ev.event_type
       FROM event_citations ec
       JOIN events ev ON ev.id = ec.event_id
      WHERE ec.citation_id = ?'
    . (is_privacy_restricted() ? ' AND ' . privacy_event_condition_sql('ev.id') : '') . '
      ORDER BY ev.gramps_id'
);
$stmt->execute([$cid]);
$linkedEvents = $stmt->fetchAll();

// Zugeordnetes Medium
$media = null;
if ($citation['media_id']) {
    $stmt = db()->prepare('SELECT id, gramps_id, title, file_name, mime_type FROM media WHERE id = ?');
    $stmt->execute([(int)$citation['media_id']]);
    $media = $stmt->fetch() ?: null;
}

// Notizen, Attribute, URLs, Tags
$stmt = db()->prepare(
    'SELECT n.* FROM note_links nl JOIN notes n ON n.id = nl.note_id
      WHERE nl.ref_type = "citation" AND nl.ref_id = ?
      ORDER BY n.gramps_id'
);
$stmt->execute([$cid]);
$notes = $stmt->fetchAll();

$stmt = db()->prepare("SELECT * FROM attributes WHERE ref_type = 'citation' AND ref_id = ? ORDER BY attr_type");
$stmt->execute([$cid]);
$attrs = $stmt->fetchAll();

$stmt = db()->prepare("SELECT * FROM urls WHERE ref_type = 'citation' AND ref_id = ?");
$stmt->execute([$cid]);
$urls = $stmt->fetchAll();

$stmt = db()->prepare(
    'SELECT t.name, t.color FROM tag_links tl JOIN tags t ON t.id = tl.tag_id
      WHERE tl.ref_type = "citation" AND tl.ref_id = ?'
);
$stmt->execute([$cid]);
$tags = $stmt->fetchAll();

$page_title = L('citation.page_title', $citation['gramps_id']);
$active     = 'citations';
include __DIR__ . '/includes/header.php';
?>

<?= dt_back_link('list.php?type=citations', L('citation.back_to_list')) ?>
<?= crud_saved_note() ?>

<div class="card profile-head">
    <div class="profile-info">
        <?= crud_edit_button('citation.php', (int)$citation['id']) ?>
        <h2 class="u-margin-0-0-4px"><?= e(L('citation.page_title', $citation['gramps_id'])) ?> <?= dt_priv_badge($citation['priv'] ?? 0) ?></h2>
        <p class="u-margin-0-0-10px u-color-text-dim u-font-size-13px">
            <?= $source
                ? L('col.source') . ': <a href="source.php?id=' . (int)$source['id'] . '">' . e($source['title'] ?: $source['gramps_id']) . '</a>'
                : e(L('citation.no_source')) ?>
        </p>

        <?php if ($tags): ?>
            <p class="u-margin-0-0-10px">
                <?php foreach ($tags as $t): ?>
                    <span class="tag-chip" <?= $t['color'] ? 'data-css="' . e(json_encode(['background' => $t['color']])) . '"' : '' ?>><?= e($t['name']) ?></span>
                <?php endforeach; ?>
            </p>
        <?php endif; ?>

        <?= dt_meta_table([
            L('col.page')          => $citation['page'] ? e($citation['page']) : null,
            L('col.date')          => dt_event_date($citation['date_val'], $citation['date_raw']) ?: null,
            L('citation.confidence') => $citation['confidence'] !== null ? e((string)$citation['confidence']) . ' / 4' : null,
        ]) ?>

        <?php if ($citation['text']): ?>
            <h4 class="u-margin-14px-0-6px u-font-size-14px"><?= e(L('citation.text_heading')) ?></h4>
            <p class="u-margin-0 u-white-space-pre-line u-font-size-14px"><?= e($citation['text']) ?></p>
        <?php endif; ?>
    </div>
</div>

<?= dt_media_gallery_section(db(), 'citation', $cid) ?>

<div class="grid">
    <div>
        <?php if ($directPerson || $linkedPeople): ?>
            <div class="card">
                <h3><?= e(L('type.people')) ?> (<?= $directPerson ? 1 + count($linkedPeople) : count($linkedPeople) ?>)</h3>
                <ul class="item-list">
                <?php if ($directPerson): ?>
                    <li><span class="item-main"><span class="item-title"><?= citation_person_link($directPerson) ?></span></span></li>
                <?php endif; ?>
                <?php foreach ($linkedPeople as $p): ?>
                    <li><span class="item-main"><span class="item-title"><?= citation_person_link($p) ?></span></span></li>
                <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if ($event || $linkedEvents): ?>
            <div class="card">
                <h3><?= e(L('type.events')) ?></h3>
                <ul class="item-list">
                <?php if ($event): ?>
                    <li><span class="item-main">
                        <span class="item-title"><a href="event.php?id=<?= (int)$event['id'] ?>"><?= e($event['event_type']) ?></a></span><br>
                        <span class="item-sub"><?= e($event['gramps_id']) ?></span>
                    </span></li>
                <?php endif; ?>
                <?php foreach ($linkedEvents as $ev): ?>
                    <li><span class="item-main">
                        <span class="item-title"><a href="event.php?id=<?= (int)$ev['id'] ?>"><?= e($ev['event_type']) ?></a></span><br>
                        <span class="item-sub"><?= e($ev['gramps_id']) ?></span>
                    </span></li>
                <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if ($media): ?>
            <div class="card">
                <h3><?= e(L('type.media')) ?></h3>
                <p class="u-margin-0">
                    <a href="media.php?id=<?= (int)$media['id'] ?>"><?= e($media['title'] ?: $media['gramps_id']) ?></a>
                    <?php if ($media['file_name']): ?>
                        <br><small class="u-color-text-dim"><?= e($media['file_name']) ?></small>
                    <?php endif; ?>
                </p>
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
            <h3><?= e(L('common.notes_heading', (string)count($notes))) ?></h3>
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