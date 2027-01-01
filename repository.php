<?php
/**
 * Archiv-/Repository-Detailseite
 * Aufruf: repository.php?id=<id>  oder  repository.php?gid=<Gramps-ID>
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/detail_helpers.php';
require_login();
require_once __DIR__ . '/includes/crud_form.php';
crud_edit_mode('repositories', $_GET['id'] ?? $_GET['gid'] ?? '', 'repository.php');

$repo = null;
if (!empty($_GET['id'])) {
    $repo = dt_fetch(db(), 'repositories', ['id' => (int)$_GET['id']]);
} elseif (!empty($_GET['gid'])) {
    $repo = dt_fetch(db(), 'repositories', ['gramps_id' => $_GET['gid']]);
}
if (!$repo) {
    dt_not_found(L('type.repository'), 'list.php?type=repositories', L('repository.back_to_list'));
}

$rid = (int)$repo['id'];

// Quellen in diesem Archiv
$stmt = db()->prepare(
    'SELECT id, gramps_id, title, author
       FROM sources
      WHERE repository_id = ?
      ORDER BY title'
);
$stmt->execute([$rid]);
$sources = $stmt->fetchAll();

// Notizen, Attribute, URLs, Tags
$stmt = db()->prepare(
    'SELECT n.* FROM note_links nl JOIN notes n ON n.id = nl.note_id
      WHERE nl.ref_type = "repository" AND nl.ref_id = ?
      ORDER BY n.gramps_id'
);
$stmt->execute([$rid]);
$notes = $stmt->fetchAll();

$stmt = db()->prepare("SELECT * FROM attributes WHERE ref_type = 'repository' AND ref_id = ? ORDER BY attr_type");
$stmt->execute([$rid]);
$attrs = $stmt->fetchAll();

$stmt = db()->prepare("SELECT * FROM urls WHERE ref_type = 'repository' AND ref_id = ?");
$stmt->execute([$rid]);
$urls = $stmt->fetchAll();

$stmt = db()->prepare(
    'SELECT t.name, t.color FROM tag_links tl JOIN tags t ON t.id = tl.tag_id
      WHERE tl.ref_type = "repository" AND tl.ref_id = ?'
);
$stmt->execute([$rid]);
$tags = $stmt->fetchAll();

$page_title = L('repository.page_title', $repo['name']);
$active     = 'repositories';
include __DIR__ . '/includes/header.php';
?>

<?= dt_back_link('list.php?type=repositories', L('repository.back_to_list')) ?>
<?= crud_saved_note() ?>

<div class="card profile-head">
    <div class="profile-info">
        <?= crud_edit_button('repository.php', (int)$repo['id']) ?>
        <h2 class="u-margin-0-0-4px"><?= e($repo['name']) ?></h2>
        <p class="u-margin-0-0-10px u-color-text-dim u-font-size-13px"><?= e($repo['gramps_id']) ?></p>

        <?php if ($tags): ?>
            <p class="u-margin-0-0-10px">
                <?php foreach ($tags as $t): ?>
                    <span class="tag-chip" <?= $t['color'] ? 'data-css="' . e(json_encode(['background' => $t['color']])) . '"' : '' ?>><?= e($t['name']) ?></span>
                <?php endforeach; ?>
            </p>
        <?php endif; ?>

        <?= dt_meta_table([
            L('col.type')  => $repo['repo_type'] ? e($repo['repo_type']) : null,
            L('type.sources') => number_format(count($sources), 0, ',', '.') . ' ' . (count($sources) === 1 ? L('type.source') : L('type.sources')),
        ]) ?>
    </div>
</div>

<?= dt_media_gallery_section(db(), 'repository', $rid) ?>

<div class="grid">
    <div>
        <div class="card">
            <h3><?= e(L('repository.sources_heading')) ?> (<?= count($sources) ?>)</h3>
            <?php if ($sources): ?>
                <table class="data">
                    <thead><tr><th><?= e(L('col.title')) ?></th><th><?= e(L('col.author')) ?></th></tr></thead>
                    <tbody>
                    <?php foreach ($sources as $s): ?>
                        <tr>
                            <td><a href="source.php?id=<?= (int)$s['id'] ?>"><?= e($s['title'] ?: $s['gramps_id']) ?></a></td>
                            <td><?= e($s['author'] ?: '–') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <p class="u-color-text-dim u-margin-0"><?= e(L('repository.no_sources')) ?></p>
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