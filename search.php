<?php
/**
 * Erweiterte Suche ueber alle Objekttypen mit Filtern nach Ort, Zeitraum,
 * Tag und Quelle sowie gespeicherten Suchen je Benutzer.
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/search_lib.php';
require_login();
search_ensure_schema();

$user = current_user();
$uid  = $user !== null ? (int)$user['id'] : 0;
$pdo  = db();

/** Hidden-Felder fuer die aktuellen Filter (fuer Speichern/Loeschen-Formulare). */
function search_hidden_filter_fields(array $f): string
{
    $out = '';
    foreach (['q' => 'q', 'place' => 'place', 'source' => 'source'] as $key => $name) {
        if (($f[$key] ?? '') !== '') {
            $out .= '<input type="hidden" name="' . e($name) . '" value="' . e((string)$f[$key]) . '">';
        }
    }
    if (($f['type'] ?? 'all') !== 'all') {
        $out .= '<input type="hidden" name="type" value="' . e((string)$f['type']) . '">';
    }
    if ((int)($f['tag_id'] ?? 0) > 0) {
        $out .= '<input type="hidden" name="tag_id" value="' . (int)$f['tag_id'] . '">';
    }
    if (($f['year_from'] ?? null) !== null) {
        $out .= '<input type="hidden" name="year_from" value="' . (int)$f['year_from'] . '">';
    }
    if (($f['year_to'] ?? null) !== null) {
        $out .= '<input type="hidden" name="year_to" value="' . (int)$f['year_to'] . '">';
    }
    return $out;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if ($user === null) {
        header('Location: search.php');
        exit;
    }
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $pf = search_filters_from_array($_POST);
    $qs = search_filters_to_query($pf);
    $redirect = 'search.php' . ($qs !== '' ? '?' . $qs : '');
    try {
        if ($action === 'save') {
            $name = trim((string)($_POST['name'] ?? ''));
            if ($name === '') {
                throw new RuntimeException(L('search.err_name'));
            }
            if (mb_strlen($name) > 100) {
                $name = mb_substr($name, 0, 100);
            }
            if (!search_has_criteria($pf)) {
                throw new RuntimeException(L('search.err_no_criteria'));
            }
            $params = search_filters_to_query($pf);
            $st = $pdo->prepare(
                'INSERT INTO saved_searches (user_id, name, params, created_at)
                 VALUES (?, ?, ?, NOW())
                 ON DUPLICATE KEY UPDATE params = VALUES(params), created_at = NOW()'
            );
            $st->execute([$uid, $name, $params]);
            $_SESSION['search_flash'] = ['type' => 'ok', 'text' => L('search.saved_ok', $name)];
        } elseif ($action === 'delete') {
            $id = (int)($_POST['id'] ?? 0);
            $st = $pdo->prepare('DELETE FROM saved_searches WHERE id = ? AND user_id = ?');
            $st->execute([$id, $uid]);
            if ($st->rowCount() > 0) {
                $_SESSION['search_flash'] = ['type' => 'ok', 'text' => L('search.deleted_ok')];
            } else {
                $_SESSION['search_flash'] = ['type' => 'error', 'text' => L('search.err_not_found')];
            }
        } else {
            throw new RuntimeException(L('search.err_action'));
        }
    } catch (RuntimeException $ex) {
        $_SESSION['search_flash'] = ['type' => 'error', 'text' => $ex->getMessage()];
    } catch (Throwable $ex) {
        if (function_exists('app_log')) {
            app_log('error', 'search', 'Gespeicherte Suche fehlgeschlagen: ' . $ex->getMessage(), ['action' => $action], $ex);
        }
        $_SESSION['search_flash'] = ['type' => 'error', 'text' => L('search.err_generic')];
    }
    header('Location: ' . $redirect);
    exit;
}

$flash = null;
if (!empty($_SESSION['search_flash']) && is_array($_SESSION['search_flash'])) {
    $flash = $_SESSION['search_flash'];
    unset($_SESSION['search_flash']);
}

$filters = search_filters_from_array($_GET);
$hasCriteria = search_has_criteria($filters);
$tags = $pdo->query('SELECT id, name FROM tags ORDER BY name, id')->fetchAll();
$savedSearches = [];
if ($uid > 0) {
    $stSaved = $pdo->prepare('SELECT id, name, params, created_at FROM saved_searches WHERE user_id = ? ORDER BY name, id');
    $stSaved->execute([$uid]);
    $savedSearches = $stSaved->fetchAll();
}

$result = null;
$page = max(1, (int)($_GET['page'] ?? 1));
if ($hasCriteria) {
    $isAll = $filters['type'] === 'all';
    $perPage = $isAll ? 8 : 20;
    $result = search_run($pdo, $filters, $perPage, $isAll ? 1 : $page, true);
    $page = max(1, (int)$result['page']);
}

$page_title = L('search.title');
$active     = '';
include __DIR__ . '/includes/header.php';
?>

<div class="card">
    <h2 class="u-margin-0-0-4px u-font-size-18px">&#128269; <?= e(L('search.title')) ?></h2>
    <p class="u-margin-0-0-14px u-font-size-13px u-color-text-dim"><?= e(L('search.intro')) ?></p>

    <?php if ($flash): ?>
        <div class="<?= $flash['type'] === 'ok' ? 'success-box' : 'error-box' ?> u-margin-bottom-12px">
            <?= e((string)$flash['text']) ?>
        </div>
    <?php endif; ?>

    <form method="get" action="search.php" class="search-filters">
        <div class="search-field search-field-wide">
            <label for="search-q"><?= e(L('search.q_label')) ?></label>
            <input type="search" id="search-q" name="q" value="<?= e($filters['q']) ?>" placeholder="<?= e(L('search.q_placeholder')) ?>">
        </div>
        <div class="search-field">
            <label for="search-type"><?= e(L('search.type_label')) ?></label>
            <select id="search-type" name="type">
                <option value="all"><?= e(L('search.type_all')) ?></option>
                <?php foreach (search_type_keys() as $t): ?>
                    <option value="<?= e($t) ?>"<?= $filters['type'] === $t ? ' selected' : '' ?>><?= e(search_type_label($t)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="search-field">
            <label for="search-place"><?= e(L('search.place_label')) ?></label>
            <input type="text" id="search-place" name="place" value="<?= e($filters['place']) ?>" placeholder="<?= e(L('search.place_placeholder')) ?>">
        </div>
        <div class="search-field">
            <label for="search-tag"><?= e(L('search.tag_label')) ?></label>
            <select id="search-tag" name="tag_id">
                <option value=""><?= e(L('search.tag_all')) ?></option>
                <?php foreach ($tags as $tg): ?>
                    <option value="<?= (int)$tg['id'] ?>"<?= (int)$filters['tag_id'] === (int)$tg['id'] ? ' selected' : '' ?>><?= e((string)$tg['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="search-field">
            <label for="search-source"><?= e(L('search.source_label')) ?></label>
            <input type="text" id="search-source" name="source" value="<?= e($filters['source']) ?>" placeholder="<?= e(L('search.source_placeholder')) ?>">
        </div>
        <div class="search-field search-field-year">
            <label for="search-year-from"><?= e(L('search.year_from_label')) ?></label>
            <input type="number" id="search-year-from" name="year_from" value="<?= $filters['year_from'] !== null ? (int)$filters['year_from'] : '' ?>" min="1" max="2200" step="1" placeholder="<?= e(L('search.year_placeholder')) ?>">
        </div>
        <div class="search-field search-field-year">
            <label for="search-year-to"><?= e(L('search.year_to_label')) ?></label>
            <input type="number" id="search-year-to" name="year_to" value="<?= $filters['year_to'] !== null ? (int)$filters['year_to'] : '' ?>" min="1" max="2200" step="1" placeholder="<?= e(L('search.year_placeholder')) ?>">
        </div>
        <div class="search-actions">
            <button type="submit" class="btn"><?= e(L('common.search')) ?></button>
            <a class="btn btn-ghost" href="search.php"><?= e(L('search.reset')) ?></a>
        </div>
    </form>
    <p class="u-margin-10px-0-0 u-font-size-12px u-color-text-dim"><?= e(L('search.filter_hint')) ?></p>
</div>

<?php if ($hasCriteria && $result !== null): ?>
    <div class="card">
        <div class="u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-center u-justify-content-space-between u-margin-bottom-10px">
            <h3 class="u-margin-0">
                <?= e(L('search.results_heading')) ?>
                <span class="u-font-weight-normal u-color-text-dim">(<?= e(number_format((int)$result['total'], 0, ',', '.')) ?>)</span>
            </h3>
            <?php if ($hasCriteria): ?>
                <form class="u-display-flex u-flex-wrap-wrap u-gap-6px u-align-items-center u-margin-0" method="post" action="search.php">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="save">
                    <?= search_hidden_filter_fields($filters) ?>
                    <label for="search-save-name" class="sr-only"><?= e(L('search.save_name_label')) ?></label>
                    <input class="u-padding-7px-9px u-border-1px-solid-border u-border-radius-8px u-font-inherit u-font-size-13px u-width-190px" type="text" id="search-save-name" name="name" maxlength="100" required
                           placeholder="<?= e(L('search.save_name_placeholder')) ?>">
                    <button type="submit" class="btn btn-sm"><?= e(L('search.save_button')) ?></button>
                </form>
            <?php endif; ?>
        </div>

        <?php if (!$result['groups']): ?>
            <p class="u-margin-0 u-color-text-dim u-font-size-13px"><?= e(L('search.no_results')) ?></p>
        <?php else: ?>
            <?php foreach ($result['groups'] as $g): ?>
                <div class="search-group">
                    <h4 class="search-group-title">
                        <?= e($g['label']) ?>
                        <span><?= e(Lp('search.group_count', (int)$g['count'], number_format((int)$g['count'], 0, ',', '.'))) ?></span>
                    </h4>
                    <?php if (!$g['items']): ?>
                        <p class="u-margin-0-0-8px u-color-text-dim u-font-size-13px">
                            <?= e($g['supported'] ? L('search.no_results') : L('search.unsupported_filter')) ?>
                        </p>
                    <?php else: ?>
                        <ul class="search-result-list">
                            <?php foreach ($g['items'] as $it): ?>
                                <li>
                                    <a href="<?= e($it['url']) ?>"><?= e($it['title']) ?></a>
                                    <span class="search-result-meta">
                                        <span class="mono"><?= e($it['gramps_id']) ?></span>
                                        <?php if ($it['meta'] !== ''): ?> · <?= e($it['meta']) ?><?php endif; ?>
                                    </span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            <?php if ($filters['type'] === 'all'): ?>
                <p class="u-margin-8px-0-0 u-font-size-12px u-color-text-dim"><?= e(L('search.all_types_hint')) ?></p>
            <?php else: ?>
                <?= pager_nav($page, (int)$result['pageCount'], static function (int $p) use ($filters): string {
                    $q = search_filters_to_query($filters);
                    return 'search.php?' . ($q !== '' ? $q . '&' : '') . 'page=' . $p;
                }) ?>
            <?php endif; ?>
        <?php endif; ?>
    </div>
<?php elseif (!$hasCriteria): ?>
    <div class="card">
        <p class="u-margin-0 u-color-text-dim u-font-size-13px"><?= e(L('search.empty_hint')) ?></p>
    </div>
<?php endif; ?>

<?php if ($user !== null): ?>
<div class="card">
    <h3 class="u-margin-0-0-10px"><?= e(L('search.saved_heading')) ?></h3>
    <?php if (!$savedSearches): ?>
        <p class="u-margin-0 u-color-text-dim u-font-size-13px"><?= e(L('search.saved_empty')) ?></p>
    <?php else: ?>
        <ul class="search-saved-list">
            <?php foreach ($savedSearches as $s): ?>
                <li>
                    <a href="search.php?<?= e((string)$s['params']) ?>"><?= e((string)$s['name']) ?></a>
                    <span class="search-result-meta">· <?= e(fmt_datetime((string)$s['created_at'])) ?></span>
                    <form class="u-display-inline" method="post" action="search.php"
                          data-confirm="<?= e(L('search.delete_confirm')) ?>">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                        <?= search_hidden_filter_fields($filters) ?>
                        <button type="submit" class="btn btn-sm btn-ghost" title="<?= e(L('search.delete_button')) ?>">&#128465;</button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if ($hasCriteria): ?>
        <p class="u-margin-10px-0-0 u-font-size-12px u-color-text-dim"><?= e(L('search.save_hint')) ?></p>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
