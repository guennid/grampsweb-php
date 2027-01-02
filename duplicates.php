<?php
/**
 * Dublettenzentrale: findet doppelte Personen, Familien und Orte und
 * fuehrt ueber merge.php zusammen. Zeigt den Merge-Verlauf mit Undo.
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/merge_lib.php';
require_once __DIR__ . '/includes/events_lib.php';
require_login();
if (is_privacy_restricted()) {
    privacy_deny_page();
}
merge_ensure_schema();

$user    = current_user();
$canEdit = is_editor();
$types   = merge_types();
$type    = (string)($_GET['type'] ?? 'people');
if (!isset($types[$type])) {
    $type = 'people';
}
$category = merge_normalize_duplicate_category((string)($_GET['category'] ?? ''));

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'undo') {
    require_editor();
    csrf_check();
    try {
        merge_undo(db(), (int)($_POST['id'] ?? 0), $user);
        $_SESSION['merge_flash'] = ['type' => 'ok', 'text' => L('merge.undo_done')];
    } catch (RuntimeException $ex) {
        $_SESSION['merge_flash'] = ['type' => 'error', 'text' => $ex->getMessage()];
    } catch (Throwable $ex) {
        $_SESSION['merge_flash'] = ['type' => 'error', 'text' => L('merge.err_generic', $ex->getMessage())];
    }
    $backType = isset($types[$_POST['type'] ?? '']) ? (string)$_POST['type'] : $type;
    $backCat = merge_normalize_duplicate_category((string)($_POST['category'] ?? ''));
    header('Location: duplicates.php?type=' . urlencode($backType)
        . ($backCat !== '' ? '&category=' . urlencode($backCat) : ''));
    exit;
}

$flash = null;
if (!empty($_SESSION['merge_flash']) && is_array($_SESSION['merge_flash'])) {
    $flash = $_SESSION['merge_flash'];
    unset($_SESSION['merge_flash']);
}

$pdo         = db();
$perPage     = max(1, (int)PER_PAGE);
$page        = max(1, (int)($_GET['page'] ?? 1));
$offset      = ($page - 1) * $perPage;
$dupPage     = merge_duplicates_page($pdo, $type, $perPage, $offset, $category);
$totalGroups = (int)$dupPage['total'];
$pageCount   = max(1, (int)ceil($totalGroups / $perPage));
if ($page > $pageCount) {
    $page   = $pageCount;
    $offset = ($page - 1) * $perPage;
    $dupPage = merge_duplicates_page($pdo, $type, $perPage, $offset, $category);
}
$visible = $dupPage['groups'];
$personContext = [];
if ($type === 'people' && $visible) {
    $dupPersonIds = [];
    foreach ($visible as $g) {
        foreach ((array)($g['items'] ?? []) as $it) {
            $dpid = (int)($it['id'] ?? 0);
            if ($dpid > 0) {
                $dupPersonIds[$dpid] = true;
            }
        }
    }
    if ($dupPersonIds) {
        $personContext = merge_people_context($pdo, array_keys($dupPersonIds));
    }
}

$st = db()->prepare('SELECT * FROM merge_log WHERE object_type = ? ORDER BY id DESC LIMIT 50');
$st->execute([$type]);
$history = $st->fetchAll();

$sevClass = [
    'identical' => 'sev-identical',
    'likely'    => 'sev-likely',
    'possible'  => 'sev-possible',
];

$page_title = L('nav.duplicates');
$active     = 'duplicates';
include __DIR__ . '/includes/header.php';
?>

<div class="card">
    <h2 class="u-margin-0-0-4px u-font-size-18px">&#128269; <?= e(L('nav.duplicates')) ?></h2>
    <p class="u-margin-0-0-14px u-font-size-13px u-color-text-dim"><?= e(L('duplicates.intro')) ?></p>
    <p class="u-margin-0-0-12px u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-center">
        <a class="btn btn-sm btn-outline" href="quality.php">&larr; <?= e(L('nav.quality')) ?></a>
    </p>

    <?php if ($flash): ?>
        <div class="<?= $flash['type'] === 'ok' ? 'success-box' : 'error-box' ?> u-margin-bottom-12px">
            <?= e((string)$flash['text']) ?>
        </div>
    <?php endif; ?>

    <div class="gw-tabs u-margin-bottom-10px">
        <?php foreach ($types as $t => $cfg):
            $typeHref = 'duplicates.php?type=' . urlencode((string)$t)
                . ($category !== '' ? '&category=' . urlencode($category) : '');
        ?>
            <a class="gw-tab<?= $t === $type ? ' active' : '' ?>" href="<?= e($typeHref) ?>">
                <?= e($cfg['label']) ?>
            </a>
        <?php endforeach; ?>
    </div>

    <?php
    $categoryOptions = ['' => L('duplicates.filter_all')];
    foreach (merge_duplicate_categories() as $cat) {
        $categoryOptions[$cat] = L('merge.severity_' . $cat);
    }
    ?>
    <form method="get" action="duplicates.php"
          class="u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-center u-margin-0-0-14px">
        <input type="hidden" name="type" value="<?= e($type) ?>">
        <label for="duplicates-category" class="u-font-size-13px u-color-text-dim"><?= e(L('duplicates.filter_label')) ?>:</label>
        <select id="duplicates-category" name="category"
                class="u-padding-6px-8px u-border-1px-solid-border u-border-radius-8px u-font-inherit u-font-size-13px u-background-fff"
                data-auto-submit="1">
            <?php foreach ($categoryOptions as $cat => $catLabel): ?>
                <option value="<?= e($cat === '' ? 'all' : $cat) ?>"<?= $category === $cat ? ' selected' : '' ?>>
                    <?= e($catLabel) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <noscript><button type="submit" class="btn btn-sm"><?= e(L('duplicates.filter_apply')) ?></button></noscript>
    </form>

    <p class="u-margin-0-0-12px u-color-text-dim u-font-size-13px">
        <?= e(L('duplicates.group_count', number_format($totalGroups, 0, ',', '.'))) ?>
    </p>

    <?php if (!$visible): ?>
        <p class="u-color-text-dim u-margin-0"><?= e(L('duplicates.empty')) ?></p>
    <?php else: ?>
        <?php foreach ($visible as $gi => $g):
            $sev = (string)$g['severity'];
            $items = $g['items'];
        ?>
            <div class="family-block u-padding-14px-0">
                <div class="u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-center u-margin-bottom-8px">
                    <span class="sev-badge <?= e($sevClass[$sev] ?? $sevClass['possible']) ?>">
                        <?= e(L('merge.severity_' . $sev)) ?>
                    </span>
                    <?php if (!empty($g['reasons'])): ?>
                        <span class="u-color-text-dim u-font-size-12px"><?= e(implode(' · ', $g['reasons'])) ?></span>
                    <?php endif; ?>
                </div>
                <div class="table-wrap u-margin-bottom-8px">
                    <table class="data">
                        <thead>
                            <tr>
                                <th><?= e(L('crud.gramps_id')) ?></th>
                                <th><?= e(L('duplicates.col_object')) ?></th>
                                <th><?= e(L('duplicates.col_details')) ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($items as $it): ?>
                                <tr>
                                    <td><a href="<?= e($types[$type]['detail']) ?>?id=<?= (int)$it['id'] ?>"><?= e($it['gramps_id']) ?></a></td>
                                    <td><?= e($it['label']) ?></td>
                                    <td>
                                        <?= e($it['meta']) ?>
                                        <?php if ($type === 'people'):
                                            $ctx = $personContext[(int)$it['id']] ?? ['parents' => [], 'children' => [], 'events' => []];
                                        ?>
                                            <div class="dup-context-summary">
                                                <?= e(L('duplicates.context_summary',
                                                    (string)count($ctx['parents']),
                                                    (string)count($ctx['children']),
                                                    (string)count($ctx['events']))) ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($type === 'people' && count($items) >= 2): ?>
                    <details class="dup-compare">
                        <summary><?= e(L('duplicates.compare_btn')) ?></summary>
                        <div class="table-wrap u-margin-top-8px">
                            <table class="data dup-compare-table">
                                <thead>
                                    <tr>
                                        <th><?= e(L('duplicates.compare_col')) ?></th>
                                        <?php foreach ($items as $it): ?>
                                            <th>
                                                <?= e((string)$it['label']) ?><br>
                                                <span class="u-font-size-11px u-color-text-dim"><?= e((string)$it['gramps_id']) ?></span>
                                            </th>
                                        <?php endforeach; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ([
                                        ['key' => 'parents', 'label' => L('duplicates.context_parents')],
                                        ['key' => 'children', 'label' => L('duplicates.context_children')],
                                    ] as $row): ?>
                                        <tr>
                                            <th><?= e($row['label']) ?></th>
                                            <?php foreach ($items as $it):
                                                $ctx = $personContext[(int)$it['id']] ?? ['parents' => [], 'children' => [], 'events' => []];
                                                $list = (array)($ctx[$row['key']] ?? []);
                                            ?>
                                                <td>
                                                    <?php if (!$list): ?>
                                                        <span class="u-color-text-dim u-font-size-12px"><?= e(L('duplicates.context_none')) ?></span>
                                                    <?php else: ?>
                                                        <ul class="dup-compare-list">
                                                            <?php foreach ($list as $rel): ?>
                                                                <li>
                                                                    <a href="person.php?id=<?= (int)$rel['id'] ?>"><?= e((string)$rel['name']) ?></a>
                                                                    <span class="u-color-text-dim u-font-size-11px"><?= e((string)$rel['gramps_id']) ?></span>
                                                                </li>
                                                            <?php endforeach; ?>
                                                        </ul>
                                                    <?php endif; ?>
                                                </td>
                                            <?php endforeach; ?>
                                        </tr>
                                    <?php endforeach; ?>
                                    <tr>
                                        <th><?= e(L('duplicates.context_events')) ?></th>
                                        <?php foreach ($items as $it):
                                            $ctx = $personContext[(int)$it['id']] ?? ['parents' => [], 'children' => [], 'events' => []];
                                            $list = (array)($ctx['events'] ?? []);
                                        ?>
                                            <td>
                                                <?php if (!$list): ?>
                                                    <span class="u-color-text-dim u-font-size-12px"><?= e(L('duplicates.context_none')) ?></span>
                                                <?php else: ?>
                                                    <ul class="dup-compare-list dup-compare-events">
                                                        <?php foreach ($list as $ev):
                                                            $evDate = $ev['date_val'] !== null ? fmt_date((string)$ev['date_val']) : (string)$ev['date_raw'];
                                                            $evMeta = trim(implode(' · ', array_filter([$evDate, (string)$ev['place_name']])));
                                                        ?>
                                                            <li>
                                                                <a href="event.php?id=<?= (int)$ev['id'] ?>"><?= e(evt_label((string)$ev['event_type']) . ' (' . (string)$ev['gramps_id'] . ')') ?></a>
                                                                <?php if ($evMeta !== ''): ?>
                                                                    <span class="u-color-text-dim u-font-size-11px">· <?= e($evMeta) ?></span>
                                                                <?php endif; ?>
                                                                <?php if ((string)$ev['description'] !== ''): ?>
                                                                    <br><span class="u-font-size-11px"><?= e(mb_strimwidth((string)$ev['description'], 0, 100, '…')) ?></span>
                                                                <?php endif; ?>
                                                            </li>
                                                        <?php endforeach; ?>
                                                    </ul>
                                                <?php endif; ?>
                                            </td>
                                        <?php endforeach; ?>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </details>
                <?php endif; ?>
                <?php if ($canEdit && count($items) >= 2): ?>
                    <form class="u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-center u-margin-0" method="get" action="merge.php">
                        <input type="hidden" name="type" value="<?= e($type) ?>">
                        <label class="u-font-size-13px u-color-text-dim">
                            <?= e(L('merge.target')) ?>
                            <select class="u-padding-6px-8px u-border-1px-solid-border u-border-radius-8px u-font-inherit u-font-size-13px u-background-fff" name="target">
                                <?php foreach ($items as $ii => $it): ?>
                                    <option value="<?= (int)$it['id'] ?>"><?= e($it['gramps_id'] . ' – ' . $it['label']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label class="u-font-size-13px u-color-text-dim">
                            <?= e(L('merge.source')) ?>
                            <select class="u-padding-6px-8px u-border-1px-solid-border u-border-radius-8px u-font-inherit u-font-size-13px u-background-fff" name="source">
                                <?php foreach ($items as $ii => $it): ?>
                                    <option value="<?= (int)$it['id'] ?>"<?= $ii === 1 ? ' selected' : '' ?>><?= e($it['gramps_id'] . ' – ' . $it['label']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <button type="submit" class="btn btn-sm"><?= e(L('duplicates.start_merge')) ?></button>
                    </form>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>

        <?= pager_nav($page, $pageCount, static function (int $p) use ($type, $category): string {
            return 'duplicates.php?type=' . urlencode($type)
                . ($category !== '' ? '&category=' . urlencode($category) : '')
                . '&page=' . $p;
        }) ?>
    <?php endif; ?>
</div>

<div class="card">
    <h3 class="u-margin-0-0-10px u-font-size-16px"><?= e(L('duplicates.history')) ?></h3>
    <?php if (!$history): ?>
        <p class="u-margin-0 u-color-text-dim u-font-size-13px"><?= e(L('duplicates.history_empty')) ?></p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data">
                <thead>
                    <tr>
                        <th><?= e(L('duplicates.col_date')) ?></th>
                        <th><?= e(L('duplicates.col_user')) ?></th>
                        <th><?= e(L('merge.target')) ?></th>
                        <th><?= e(L('merge.source')) ?></th>
                        <th><?= e(L('duplicates.col_status')) ?></th>
                        <th><?= e(L('common.actions')) ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($history as $h): ?>
                        <?php $canUndo = $canEdit && empty($h['undone_at']) && merge_can_undo($h, $user); ?>
                        <tr>
                            <td><?= e(fmt_date((string)$h['created_at'])) ?></td>
                            <td><?= e((string)$h['user_name']) ?></td>
                            <td><?= e((string)$h['target_label']) ?> <small class="u-color-text-dim">(<?= e((string)$h['target_gramps_id']) ?>)</small></td>
                            <td><?= e((string)$h['source_label']) ?> <small class="u-color-text-dim">(<?= e((string)$h['source_gramps_id']) ?>)</small></td>
                            <td>
                                <?php if (!empty($h['undone_at'])): ?>
                                    <span class="u-color-text-dim"><?= e(L('duplicates.status_undone')) ?><?= $h['undone_by'] ? ' (' . e((string)$h['undone_by']) . ')' : '' ?></span>
                                <?php else: ?>
                                    <span class="u-color-primary"><?= e(L('duplicates.status_merged')) ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="u-white-space-nowrap">
                                <?php if ($canUndo): ?>
                                    <form class="u-display-inline" method="post" action="duplicates.php"
                                          data-confirm="<?= e(L('merge.undo_confirm')) ?>">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                        <input type="hidden" name="action" value="undo">
                                        <input type="hidden" name="id" value="<?= (int)$h['id'] ?>">
                                        <input type="hidden" name="type" value="<?= e($type) ?>">
                                        <input type="hidden" name="category" value="<?= e($category) ?>">
                                        <button type="submit" class="btn btn-sm"><?= e(L('merge.undo')) ?></button>
                                    </form>
                                <?php else: ?>
                                    <span class="u-color-text-dim">–</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
