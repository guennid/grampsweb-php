<?php
/**
 * Notiz-Detailseite
 * Aufruf: note.php?id=<id>  oder  note.php?gid=<Gramps-ID>
 *
 * Zeigt den vollstaendigen Notiztext sowie alle Objekte, an die die
 * Notiz gebunden ist (via note_links bzw. notes.person_id).
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/detail_helpers.php';
require_login();
require_once __DIR__ . '/includes/crud_form.php';
crud_edit_mode('notes', $_GET['id'] ?? $_GET['gid'] ?? '', 'note.php');

$note = null;
if (!empty($_GET['id'])) {
    $note = dt_fetch(db(), 'notes', ['id' => (int)$_GET['id']]);
} elseif (!empty($_GET['gid'])) {
    $note = dt_fetch(db(), 'notes', ['gramps_id' => $_GET['gid']]);
}
if (!$note) {
    dt_not_found(L('type.note'), 'list.php?type=notes', L('note.back_to_list'));
}

$nid = (int)$note['id'];

// DSGVO: Notizen zu lebenden Personen fuer Gaeste sperren.
if (!privacy_note_allowed(db(), $nid, $note['person_id'] !== null ? (int)$note['person_id'] : null)) {
    dt_privacy_masked('list.php?type=notes', L('note.back_to_list'));
}

/** Anzeigenamen aller verknuepften Objekte in gebuendelten Abfragen laden */
function note_link_names(PDO $pdo, array $links): array
{
    $spec = [
        'person'     => ['people',       "TRIM(CONCAT_WS(' ', prefix, given_name, surname))"],
        'family'     => ['families',     'gramps_id'],
        'event'      => ['events',       'gramps_id'],
        'place'      => ['places',       'name'],
        'citation'   => ['citations',    'gramps_id'],
        'source'     => ['sources',      'title'],
        'repository' => ['repositories', 'name'],
        'media'      => ['media',        'title'],
        'note'       => ['notes',        'gramps_id'],
    ];
    $groups = [];
    foreach ($links as $l) {
        $t = (string)($l['ref_type'] ?? '');
        $id = (int)($l['ref_id'] ?? 0);
        if (isset($spec[$t]) && $id > 0) {
            $groups[$t][$id] = true;
        }
    }
    $names = [];
    foreach ($groups as $type => $ids) {
        [$table, $expr] = $spec[$type];
        $ids = array_keys($ids);
        $in  = implode(',', array_fill(0, count($ids), '?'));
        $st  = $pdo->prepare("SELECT id, $expr AS label FROM `$table` WHERE id IN ($in)");
        $st->execute($ids);
        foreach ($st->fetchAll() as $row) {
            $names[$type][(int)$row['id']] = (string)$row['label'];
        }
    }
    return $names;
}

/** Zielobjekt einer Notiz-Verknuepfung als Link bauen */
function note_target_link(string $refType, int $refId, ?array $preloaded = null): string
{
    $map = [
        'person'     => ['people',     'person.php',     'type.person'],
        'family'     => ['families',   'family.php',     'type.family'],
        'event'      => ['events',     'event.php',      'type.event'],
        'place'      => ['places',     'place.php',      'type.place'],
        'citation'   => ['citations',  'citation.php',   'type.citation'],
        'source'     => ['sources',    'source.php',     'type.source'],
        'repository' => ['repositories','repository.php','type.repository'],
        'media'      => ['media',      'media.php',      'type.media'],
        'note'       => ['notes',      'note.php',       'type.note'],
    ];
    if (!isset($map[$refType])) {
        return e($refType . ' #' . $refId);
    }
    [$table, $script, $labelKey] = $map[$refType];
    $labelTpl = L($labelKey) . ' %s';

    // Anzeigename je Typ ermitteln (Array-Map statt match, laeuft ab PHP 7.4)
    $nameMap = [
        'person'   => null, // eigener SELECT unten
        'family'   => 'gramps_id',
        'event'    => 'gramps_id',
        'citation' => 'gramps_id',
        'place'    => 'name',
        'repository' => 'name',
        'source'   => 'title',
        'media'    => 'title',
        'note'     => 'gramps_id',
    ];
    $nameCol = $nameMap[$refType] ?? null;

    if ($refType === 'person') {
        if ($preloaded !== null) {
            $name = array_key_exists($refId, $preloaded)
                ? trim((string)$preloaded[$refId])
                : L('type.person') . ' #' . $refId;
        } else {
            $stmt = db()->prepare('SELECT prefix, given_name, surname FROM people WHERE id = ?');
            $stmt->execute([$refId]);
            $row = $stmt->fetch();
            $name = $row ? trim($row['prefix'] . ' ' . $row['given_name'] . ' ' . $row['surname']) : L('type.person') . ' #' . $refId;
        }
    } else {
        if ($preloaded !== null) {
            $val = array_key_exists($refId, $preloaded) ? $preloaded[$refId] : null;
        } else {
            $stmt = db()->prepare("SELECT `{$nameCol}` FROM `{$table}` WHERE id = ?");
            $stmt->execute([$refId]);
            $val = $stmt->fetchColumn();
            if ($val === false) {
                $val = null;
            }
        }
        $name = $val !== null && $val !== ''
            ? sprintf($labelTpl, $val)
            : sprintf($labelTpl, '#' . $refId);
    }

    return '<a href="' . e($script) . '?id=' . $refId . '">' . e($name) . '</a>';
}

// Verknuepfte Objekte via note_links
$stmt = db()->prepare(
    'SELECT ref_type, ref_id FROM note_links WHERE note_id = ? ORDER BY ref_type, ref_id'
);
$stmt->execute([$nid]);
$links = $stmt->fetchAll();
$linkNames = note_link_names(db(), $links);

// Fallback: direkt zugeordnete Person (aeltere Importe / manuelle Daten)
$directPerson = null;
if ($note['person_id']) {
    $stmt = db()->prepare('SELECT id, prefix, given_name, surname FROM people WHERE id = ?');
    $stmt->execute([(int)$note['person_id']]);
    $directPerson = $stmt->fetch() ?: null;
}

// Attribute, URLs, Tags
$stmt = db()->prepare("SELECT * FROM attributes WHERE ref_type = 'note' AND ref_id = ? ORDER BY attr_type");
$stmt->execute([$nid]);
$attrs = $stmt->fetchAll();

$stmt = db()->prepare("SELECT * FROM urls WHERE ref_type = 'note' AND ref_id = ?");
$stmt->execute([$nid]);
$urls = $stmt->fetchAll();

$stmt = db()->prepare(
    'SELECT t.name, t.color FROM tag_links tl JOIN tags t ON t.id = tl.tag_id
      WHERE tl.ref_type = "note" AND tl.ref_id = ?'
);
$stmt->execute([$nid]);
$tags = $stmt->fetchAll();

$page_title = L('type.note') . ' ' . $note['gramps_id'];
$active     = 'notes';
include __DIR__ . '/includes/header.php';
?>

<?= dt_back_link('list.php?type=notes', L('note.back_to_list')) ?>
<?= crud_saved_note() ?>

<div class="card profile-head">
    <div class="profile-info">
        <?= crud_edit_button('note.php', (int)$note['id']) ?>
        <h2 class="u-margin-0-0-4px"><?= e(L('type.note')) ?> <?= e($note['gramps_id']) ?></h2>
        <p class="u-margin-0-0-10px u-color-text-dim u-font-size-13px">
            <?= e($note['gramps_id']) ?>
            <?= $note['note_type'] ? ' · ' . e(L('col.type')) . ': ' . e($note['note_type']) : '' ?>
        </p>

        <?php if ($tags): ?>
            <p class="u-margin-0-0-10px">
                <?php foreach ($tags as $t): ?>
                    <span class="tag-chip" <?= $t['color'] ? 'data-css="' . e(json_encode(['background' => $t['color']])) . '"' : '' ?>><?= e($t['name']) ?></span>
                <?php endforeach; ?>
            </p>
        <?php endif; ?>

        <h4 class="u-margin-14px-0-6px u-font-size-14px"><?= e(L('col.text')) ?></h4>
        <p class="u-margin-0 u-white-space-pre-line u-font-size-14px"><?= e($note['text']) ?></p>
    </div>
</div>

<?= dt_media_gallery_section(db(), 'note', $nid) ?>

<div class="grid">
    <div>
        <?php if ($links || $directPerson): ?>
            <div class="card">
                <h3><?= e(L('note.linked')) ?></h3>
                <ul class="item-list">
                <?php foreach ($links as $l): ?>
                    <li><span class="item-main"><span class="item-title"><?= note_target_link($l['ref_type'], (int)$l['ref_id'], $linkNames[$l['ref_type']] ?? []) ?></span></span></li>
                <?php endforeach; ?>
                <?php if ($directPerson && !in_array('person', array_column($links, 'ref_type'), true)): ?>
                    <li><span class="item-main"><span class="item-title">
                        <?= dt_person_link((int)$directPerson['id'], trim($directPerson['prefix'] . ' ' . $directPerson['given_name'] . ' ' . $directPerson['surname'])) ?>
                    </span></span></li>
                <?php endif; ?>
                </ul>
            </div>
        <?php else: ?>
            <div class="card">
                <h3><?= e(L('note.linked')) ?></h3>
                <p class="u-color-text-dim u-margin-0"><?= e(L('note.no_links')) ?></p>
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
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>