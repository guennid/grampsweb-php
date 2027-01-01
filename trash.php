<?php
/**
 * Papierkorb: geloeschte Objekte wiederherstellen oder endgueltig loeschen.
 *
 * Jeder Benutzer sieht seinen eigenen Papierkorb. Administratoren sehen
 * zusaetzlich alle Benutzer und koennen nach Benutzer filtern.
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/crud_config.php';
require_once __DIR__ . '/includes/trash_lib.php';
require_login();
trash_ensure_schema();

$user    = current_user();
$isAdmin = ($user['role'] ?? '') === 'admin';
$uid     = (int)($user['id'] ?? 0);

/** Filterwert aus GET/POST lesen und validieren. */
function trash_filter_value($raw, bool $isAdmin): string
{
    if (!$isAdmin) {
        return 'all';
    }
    $raw = trim((string)$raw);
    if ($raw === 'all' || $raw === '') {
        return 'all';
    }
    return ctype_digit($raw) && (int)$raw > 0 ? (string)(int)$raw : 'all';
}

$filterValue = trash_filter_value($_POST['filter_user'] ?? $_GET['user'] ?? 'all', $isAdmin);
$ownerId     = $isAdmin
    ? ($filterValue === 'all' ? null : (int)$filterValue)
    : $uid; // Nicht-Admins sehen ausschliesslich den eigenen Papierkorb

$filterQs = ($isAdmin && $filterValue !== 'all') ? ('?user=' . $filterValue) : '';
$redirect = 'trash.php' . $filterQs;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'restore' || $action === 'delete') {
            $tid = (int)($_POST['id'] ?? 0);
            if ($tid <= 0) {
                throw new RuntimeException(L('trash.err_invalid'));
            }
            $entry = trash_fetch_entry(db(), $tid);
            $label = $entry ? (string)$entry['label'] : '';
            if ($action === 'restore') {
                trash_restore(db(), $tid, $user);
                $msg = L('trash.restored', $label !== '' ? $label : '#' . $tid);
                $_SESSION['trash_flash'] = ['type' => 'ok', 'text' => $msg];
            } else {
                trash_purge(db(), $tid, $user);
                $msg = L('trash.deleted_one', $label !== '' ? $label : '#' . $tid);
                $_SESSION['trash_flash'] = ['type' => 'ok', 'text' => $msg];
            }
        } elseif ($action === 'empty') {
            $emptyOwner = $isAdmin
                ? ($filterValue === 'all' ? null : (int)$filterValue)
                : $uid;
            $count = trash_empty(db(), $user, $emptyOwner);
            $_SESSION['trash_flash'] = [
                'type' => 'ok',
                'text' => L('trash.emptied', number_format($count, 0, ',', '.')),
            ];
        } else {
            throw new RuntimeException(L('trash.err_invalid'));
        }
    } catch (RuntimeException $ex) {
        $_SESSION['trash_flash'] = ['type' => 'error', 'text' => $ex->getMessage()];
    } catch (Throwable $ex) {
        $_SESSION['trash_flash'] = ['type' => 'error', 'text' => L('trash.err_generic', $ex->getMessage())];
    }
    header('Location: ' . $redirect);
    exit;
}

$flash = null;
if (!empty($_SESSION['trash_flash']) && is_array($_SESSION['trash_flash'])) {
    $flash = $_SESSION['trash_flash'];
    unset($_SESSION['trash_flash']);
}

// Benutzerliste fuer Admin-Filter (inkl. Eintraege geloeschter Benutzer)
$userOptions = [];
$userCounts  = [];
if ($isAdmin) {
    $users = db()->query('SELECT id, username, display_name FROM users ORDER BY username, id')->fetchAll();
    foreach ($users as $u) {
        $nm = trim((string)$u['display_name']);
        $userOptions[(int)$u['id']] = $nm !== '' ? $nm : (string)$u['username'];
    }
    $cntRows = db()->query(
        'SELECT user_id, MAX(user_name) AS name, COUNT(*) AS cnt FROM trash GROUP BY user_id'
    )->fetchAll();
    foreach ($cntRows as $cr) {
        $cid = (int)$cr['user_id'];
        if (!isset($userOptions[$cid])) {
            $userOptions[$cid] = (string)$cr['name'];
        }
        $userCounts[$cid] = (int)$cr['cnt'];
    }
}

$where  = $ownerId !== null ? 'WHERE t.user_id = ?' : '';
$params = $ownerId !== null ? [$ownerId] : [];

$cntStmt = db()->prepare('SELECT COUNT(*) FROM trash t ' . $where);
$cntStmt->execute($params);
$total = (int)$cntStmt->fetchColumn();

$perPage   = max(1, (int)PER_PAGE);
$page      = max(1, (int)($_GET['page'] ?? 1));
$pageCount = max(1, (int)ceil($total / $perPage));
if ($page > $pageCount) {
    $page = $pageCount;
}
$offset = ($page - 1) * $perPage;

$listStmt = db()->prepare(
    'SELECT t.* FROM trash t ' . $where . ' ORDER BY t.deleted_at DESC, t.id DESC LIMIT ' . $perPage . ' OFFSET ' . $offset
);
$listStmt->execute($params);
$entries = $listStmt->fetchAll();

$types = crud_types();
$page_title = L('nav.trash');
$active     = 'trash';
include __DIR__ . '/includes/header.php';
?>

<div class="card">
    <h2 class="u-margin-0-0-4px u-font-size-18px">&#128465; <?= e(L('nav.trash')) ?></h2>
    <p class="u-margin-0-0-14px u-font-size-13px u-color-text-dim">
        <?= e(L('trash.intro')) ?>
        <?php if ($isAdmin): ?>
            <br><?= e(L('trash.intro_admin')) ?>
        <?php endif; ?>
    </p>

    <?php if ($flash): ?>
        <div class="<?= $flash['type'] === 'ok' ? 'success-box' : 'error-box' ?> u-margin-bottom-12px">
            <?= e((string)$flash['text']) ?>
        </div>
    <?php endif; ?>

    <div class="u-display-flex u-flex-wrap-wrap u-gap-10px u-align-items-center u-justify-content-space-between u-margin-bottom-14px">
        <div class="u-display-flex u-flex-wrap-wrap u-gap-10px u-align-items-center">
            <?php if ($isAdmin): ?>
                <form class="u-display-flex u-gap-8px u-align-items-center u-margin-0" method="get" action="trash.php">
                    <label class="u-font-size-13px u-color-text-dim" for="trash-user"><?= e(L('trash.filter_user')) ?></label>
                    <select class="u-padding-8px-10px u-border-1px-solid-border u-border-radius-8px u-background-fff u-font-inherit u-font-size-14px" id="trash-user" name="user" data-auto-submit="1"
                           >
                        <option value="all"<?= $filterValue === 'all' ? ' selected' : '' ?>><?= e(L('trash.filter_all')) ?></option>
                        <?php foreach ($userOptions as $oid => $oname): ?>
                            <?php $ocnt = $userCounts[$oid] ?? 0; ?>
                            <option value="<?= (int)$oid ?>"<?= $filterValue === (string)$oid ? ' selected' : '' ?>>
                                <?= e($oname) ?> (<?= (int)$ocnt ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <noscript><button type="submit" class="btn btn-sm"><?= e(L('common.search')) ?></button></noscript>
                </form>
            <?php endif; ?>
            <span class="u-color-text-dim u-font-size-13px">
                <?= e(L('trash.count', number_format($total, 0, ',', '.'))) ?>
            </span>
        </div>

        <?php if ($total > 0): ?>
            <form class="u-margin-0" method="post" action="trash.php"
                  data-confirm="<?= e(L('trash.empty_confirm')) ?>">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="empty">
                <input type="hidden" name="filter_user" value="<?= e($filterValue) ?>">
                <button type="submit" class="btn btn-sm btn-danger">&#128465; <?= e(L('trash.empty_button')) ?></button>
            </form>
        <?php endif; ?>
    </div>

    <?php if (!$entries): ?>
        <p class="u-color-text-dim u-margin-0"><?= e(L('trash.empty')) ?></p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data">
                <thead>
                    <tr>
                        <th><?= e(L('trash.col_type')) ?></th>
                        <th><?= e(L('trash.col_object')) ?></th>
                        <th><?= e(L('trash.col_deleted_by')) ?></th>
                        <th><?= e(L('trash.col_deleted_at')) ?></th>
                        <th><?= e(L('common.actions')) ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($entries as $en):
                        $etype = (string)$en['object_type'];
                        $tlabel = $types[$etype]['label'] ?? $etype;
                        $elabel = trim((string)$en['label']);
                        if ($elabel === '') {
                            $elabel = (string)$en['gramps_id'];
                        }
                        $ts = strtotime((string)$en['deleted_at']);
                        $exact = $ts ? fmt_datetime(date('Y-m-d H:i:s', $ts)) : (string)$en['deleted_at'];
                    ?>
                        <tr>
                            <td><?= e($tlabel) ?></td>
                            <td>
                                <?= e($elabel) ?>
                                <?php if ((string)$en['gramps_id'] !== ''): ?>
                                    <br><small class="u-color-text-dim"><?= e((string)$en['gramps_id']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td><?= e((string)$en['user_name']) ?></td>
                            <td title="<?= e($exact) ?>"><?= e(fmt_ago((string)$en['deleted_at'])) ?></td>
                            <td class="u-white-space-nowrap">
                                <form class="u-display-inline" method="post" action="trash.php">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="restore">
                                    <input type="hidden" name="id" value="<?= (int)$en['id'] ?>">
                                    <input type="hidden" name="filter_user" value="<?= e($filterValue) ?>">
                                    <button type="submit" class="btn btn-sm"><?= e(L('trash.restore')) ?></button>
                                </form>
                                <form class="u-display-inline" method="post" action="trash.php"
                                      data-confirm="<?= e(L('trash.delete_confirm')) ?>">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= (int)$en['id'] ?>">
                                    <input type="hidden" name="filter_user" value="<?= e($filterValue) ?>">
                                    <button type="submit" class="btn btn-sm btn-danger"><?= e(L('trash.delete_permanent')) ?></button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?= pager_nav($page, $pageCount, static function (int $p) use ($filterValue, $isAdmin): string {
            return 'trash.php?page=' . $p
                . ($isAdmin && $filterValue !== 'all' ? '&user=' . rawurlencode($filterValue) : '');
        }) ?>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
