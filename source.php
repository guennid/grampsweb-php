<?php
/**
 * Quell-Detailseite
 * Aufruf: source.php?id=<id>  oder  source.php?gid=<Gramps-ID>
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/detail_helpers.php';
require_login();
require_once __DIR__ . '/includes/crud_form.php';
crud_edit_mode('sources', $_GET['id'] ?? $_GET['gid'] ?? '', 'source.php');

$source = null;
if (!empty($_GET['id'])) {
    $source = dt_fetch(db(), 'sources', ['id' => (int)$_GET['id']]);
} elseif (!empty($_GET['gid'])) {
    $source = dt_fetch(db(), 'sources', ['gramps_id' => $_GET['gid']]);
}
if (!$source) {
    dt_not_found(L('type.source'), 'list.php?type=sources', L('source.back_to_list'));
}

$sid = (int)$source['id'];

// Archiv / Repository
$repo = null;
if ($source['repository_id']) {
    $stmt = db()->prepare('SELECT id, name FROM repositories WHERE id = ?');
    $stmt->execute([(int)$source['repository_id']]);
    $repo = $stmt->fetch() ?: null;
}

// Zitate, die auf diese Quelle verweisen (mit zugeordneter Person)
$stmt = db()->prepare(
    'SELECT c.*, p.id AS person_pk, p.prefix, p.given_name, p.surname
       FROM citations c
       LEFT JOIN people p ON p.id = c.person_id
      WHERE c.source_id = ?'
    . (is_privacy_restricted() ? ' AND ' . privacy_citation_condition_sql('c.person_id', 'c.event_id') : '') . '
      ORDER BY c.gramps_id'
);
$stmt->execute([$sid]);
$citations = $stmt->fetchAll();

// Notizen, Attribute, URLs, Tags
$stmt = db()->prepare(
    'SELECT n.* FROM note_links nl JOIN notes n ON n.id = nl.note_id
      WHERE nl.ref_type = "source" AND nl.ref_id = ?
      ORDER BY n.gramps_id'
);
$stmt->execute([$sid]);
$notes = $stmt->fetchAll();

$stmt = db()->prepare("SELECT * FROM attributes WHERE ref_type = 'source' AND ref_id = ? ORDER BY attr_type");
$stmt->execute([$sid]);
$attrs = $stmt->fetchAll();

$stmt = db()->prepare("SELECT * FROM urls WHERE ref_type = 'source' AND ref_id = ?");
$stmt->execute([$sid]);
$urls = $stmt->fetchAll();

$stmt = db()->prepare(
    'SELECT t.name, t.color FROM tag_links tl JOIN tags t ON t.id = tl.tag_id
      WHERE tl.ref_type = "source" AND tl.ref_id = ?'
);
$stmt->execute([$sid]);
$tags = $stmt->fetchAll();

$page_title = L('source.page_title', (string)($source['title'] ?: $source['gramps_id']));
$active     = 'sources';
include __DIR__ . '/includes/header.php';
?>

<?= dt_back_link('list.php?type=sources', L('source.back_to_list')) ?>
<?= crud_saved_note() ?>

<div class="card profile-head">
    <div class="profile-info">
        <?= crud_edit_button('source.php', (int)$source['id']) ?>
        <h2 class="u-margin-0-0-4px"><?= e($source['title'] ?: L('source.title_default', $source['gramps_id'])) ?></h2>
        <p class="u-margin-0-0-10px u-color-text-dim u-font-size-13px"><?= e($source['gramps_id']) ?></p>

        <?php if ($tags): ?>
            <p class="u-margin-0-0-10px">
                <?php foreach ($tags as $t): ?>
                    <span class="tag-chip" <?= $t['color'] ? 'data-css="' . e(json_encode(['background' => $t['color']])) . '"' : '' ?>><?= e($t['name']) ?></span>
                <?php endforeach; ?>
            </p>
        <?php endif; ?>

        <?= dt_meta_table([
            L('col.author')    => $source['author'] ? e($source['author']) : null,
            L('col.publication')=> $source['publication'] ? e($source['publication']) : null,
            L('type.repository') => $repo ? e($repo['name']) : null,
            L('source.call_number') => $source['call_number'] ? e($source['call_number']) : null,
            L('type.media')    => $source['medium'] ? e($source['medium']) : null,
        ]) ?>
    </div>
</div>

<?= dt_media_gallery_section(db(), 'source', $sid) ?>

<div class="grid">
    <div>
        <div class="card">
            <h3><?= e(L('type.citations')) ?> (<?= count($citations) ?>)</h3>
            <?php if ($citations): ?>
                <table class="data">
                    <thead><tr><th><?= e(L('col.page')) ?></th><th><?= e(L('col.date')) ?></th><th><?= e(L('col.person')) ?></th><th><?= e(L('col.text')) ?></th></tr></thead>
                    <tbody>
                    <?php foreach ($citations as $c): ?>
                        <tr>
                            <td><?= e($c['page'] ?: '–') ?></td>
                            <td><?= e(dt_event_date($c['date_val'], $c['date_raw'])) ?></td>
                            <td><?= $c['person_pk']
                                    ? dt_person_link((int)$c['person_pk'], trim($c['prefix'] . ' ' . $c['given_name'] . ' ' . $c['surname']))
                                    : '–' ?></td>
                            <td><?= e(mb_strimwidth((string)$c['text'], 0, 120, '…')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <p class="u-color-text-dim u-margin-0"><?= e(L('source.no_citations')) ?></p>
            <?php endif; ?>
        </div>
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