<?php
/**
 * Aufgaben (Task-Board wie in Gramps Web): Aufgaben in den Spalten
 * Offen / In Bearbeitung / Erledigt, optional mit Objekt verknuepft.
 * Bearbeiten nur fuer Redakteure (admin/editor).
 */
require_once __DIR__ . '/includes/functions.php';
require_login();

// ---------- Tabelle sicherstellen ----------
db()->exec(
    'CREATE TABLE IF NOT EXISTS tasks (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(200) NOT NULL,
        description TEXT NULL,
        status VARCHAR(20) NOT NULL DEFAULT "open",
        object_type VARCHAR(30) NULL,
        object_id INT UNSIGNED NULL,
        due_date DATE NULL,
        created_by INT UNSIGNED NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_task_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
);

$statusKeys = [
    'open'   => ['label' => L('tasks.status.open'),  'color' => '#c62828'],
    'work'   => ['label' => L('tasks.status.work'),  'color' => '#ef6c00'],
    'done'   => ['label' => L('tasks.status.done'),  'color' => '#2e7d32'],
];

// ---------- Aktionen (nur Redakteure) ----------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if (!is_editor()) {
        http_response_code(403);
        exit(e(L('common.no_access')));
    }
    $uid = (int)current_user()['id'];

    if ($action === 'create') {
        $title = trim((string)($_POST['title'] ?? ''));
        if ($title !== '') {
            $type = (string)($_POST['object_type'] ?? '');
            if (!in_array($type, array_keys(list_types()), true)) {
                $type = null;
            }
            $oid  = $type ? (int)($_POST['object_id'] ?? 0) : null;
            $due  = trim((string)($_POST['due_date'] ?? ''));
            $due  = preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) ? $due : null;
            db()->prepare('INSERT INTO tasks (title, description, status, object_type, object_id, due_date, created_by)
                           VALUES (?, ?, "open", ?, ?, ?, ?)')
                ->execute([$title, trim((string)($_POST['description'] ?? '')) ?: null, $type, $oid ?: null, $due, $uid]);
        }
        header('Location: tasks.php');
        exit;
    }

    if ($action === 'status' && isset($_POST['task_id'])) {
        $newStatus = (string)($_POST['status'] ?? '');
        if (isset($statusKeys[$newStatus])) {
            db()->prepare('UPDATE tasks SET status = ? WHERE id = ?')
                ->execute([$newStatus, (int)$_POST['task_id']]);
        }
        header('Location: tasks.php');
        exit;
    }

    if ($action === 'delete' && isset($_POST['task_id'])) {
        db()->prepare('DELETE FROM tasks WHERE id = ?')->execute([(int)$_POST['task_id']]);
        header('Location: tasks.php');
        exit;
    }
}

// ---------- Aufgaben laden ----------
$tasks = ['open' => [], 'work' => [], 'done' => []];
$taskRows = db()->query('SELECT * FROM tasks ORDER BY due_date IS NULL, due_date, id DESC')->fetchAll();
$taskRefs = [];
foreach ($taskRows as $row) {
    if ($row['object_type'] && in_array($row['object_type'], array_keys(list_types()), true)) {
        $taskRefs[] = ['type' => (string)$row['object_type'], 'id' => (int)$row['object_id']];
    }
}
$taskObjects = bm_fetch_objects($taskRefs);
foreach ($taskRows as $row) {
    $s = isset($statusKeys[$row['status']]) ? $row['status'] : 'open';
    // Verknuepftes Objekt aufloesen
    $objLink = null;
    if ($row['object_type'] && in_array($row['object_type'], array_keys(list_types()), true)) {
        $o = $taskObjects[$row['object_type']][(int)$row['object_id']] ?? null;
        if ($o && !($row['object_type'] === 'people' && is_privacy_restricted() && person_is_living($o))) {
            $info = bm_obj_info($row['object_type'], $o);
            if ($info) {
                $objLink = ['href' => $info[0], 'title' => $info[1], 'type' => list_types()[$row['object_type']]['title']];
            }
        }
    }
    $tasks[$s][] = $row + ['objLink' => $objLink];
}

$page_title = L('nav.tasks');
$active     = 'tasks';
include __DIR__ . '/includes/header.php';
?>

<div class="page-actions u-margin-bottom-14px">
    <span class="u-color-text-dim u-font-size-13px">
        <?php
        $sumTotal = array_sum(array_map('count', $tasks));
        echo e(L('tasks.count_total', (string)$sumTotal)) . ' &middot; '
             . e(L('tasks.count_done', (string)count($tasks['done'])));
        ?>
    </span>
    <?php if (is_editor()): ?>
        <button class="btn" data-open-dialog="new-task">&#43; <?= e(L('tasks.new')) ?></button>
    <?php endif; ?>
</div>

<!-- ---------- Neues Aufgaben-Dialog ---------- -->
<?php if (is_editor()): ?>
<dialog id="new-task" class="crud-dialog">
    <form method="post" action="tasks.php">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="create">
        <h3><?= e(L('tasks.new')) ?></h3>
        <p>
            <label><?= e(L('col.title')) ?> *</label><br>
            <input class="u-width-100" type="text" name="title" required>
        </p>
        <p>
            <label><?= e(L('col.description')) ?></label><br>
            <textarea class="u-width-100" name="description" rows="3"></textarea>
        </p>
        <p class="form-row">
            <span>
                <label><?= e(L('tasks.object_type')) ?></label><br>
                <select class="u-width-100" name="object_type">
                    <option value=""><?= e(L('tasks.no_object')) ?></option>
                    <?php foreach (list_types() as $t => $cfg): ?>
                        <option value="<?= e($t) ?>"><?= e($cfg['title']) ?></option>
                    <?php endforeach; ?>
                </select>
            </span>
            <span>
                <label><?= e(L('tasks.object_id')) ?></label><br>
                <input class="u-width-100" type="number" name="object_id" min="1">
            </span>
        </p>
        <p>
            <label><?= e(L('tasks.due_date')) ?></label><br>
            <input type="date" name="due_date">
        </p>
        <p class="u-text-align-right">
            <button type="button" class="btn btn-ghost" data-close-dialog="1"><?= e(L('common.cancel')) ?></button>
            <button type="submit" class="btn"><?= e(L('tasks.create')) ?></button>
        </p>
    </form>
</dialog>
<?php endif; ?>

<!-- ---------- Board ---------- -->
<div class="task-board">
    <?php foreach ($statusKeys as $sk => $meta): ?>
        <div class="task-col">
            <div class="task-col-head" data-css="<?= e(json_encode(['border-top-color' => $meta['color']])) ?>">
                <strong><?= e($meta['label']) ?></strong>
                <span class="task-count"><?= count($tasks[$sk]) ?></span>
            </div>

            <?php foreach ($tasks[$sk] as $t): ?>
                <div class="task-card">
                    <div class="task-title"><?= e($t['title']) ?></div>
                    <?php if (!empty($t['description'])): ?>
                        <div class="task-desc"><?= nl2br(e($t['description'])) ?></div>
                    <?php endif; ?>
                    <div class="task-meta">
                        <?php if ($t['objLink']): ?>
                            <span class="tag-chip">
                                <?= e($t['objLink']['type']) ?>:
                                <a href="<?= e($t['objLink']['href']) ?>"><?= e($t['objLink']['title']) ?></a>
                            </span>
                        <?php endif; ?>
                        <?php if ($t['due_date']): ?>
                            <?php
                            $overdue = $sk !== 'done' && $t['due_date'] < date('Y-m-d');
                            ?>
                            <span class="<?= $overdue ? 'task-overdue' : 'u-color-text-dim' ?>">
                                &#128197; <?= e(fmt_date($t['due_date'])) ?><?= $overdue ? ' (' . e(L('tasks.overdue')) . ')' : '' ?>
                            </span>
                        <?php endif; ?>
                        <span class="u-color-text-dim">
                            <?= e(L('common.by')) ?> <?= e(user_display_name((int)$t['created_by'])) ?>
                        </span>
                    </div>
                    <?php if (is_editor()): ?>
                        <div class="task-actions">
                            <form method="post" action="tasks.php">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="action" value="status">
                                <input type="hidden" name="task_id" value="<?= (int)$t['id'] ?>">
                                <?php if ($sk !== 'open'): ?>
                                    <button type="submit" name="status" value="<?= $sk === 'done' ? 'work' : 'open' ?>"
                                            class="btn btn-sm btn-ghost" title="<?= e(L('tasks.move_back')) ?>">&laquo;</button>
                                <?php endif; ?>
                                <?php if ($sk !== 'done'): ?>
                                    <button type="submit" name="status" value="<?= $sk === 'open' ? 'work' : 'done' ?>"
                                            class="btn btn-sm btn-ghost" title="<?= e(L('tasks.move_forward')) ?>">&raquo;</button>
                                <?php endif; ?>
                            </form>
                            <form method="post" action="tasks.php" data-confirm="<?= e(L('tasks.confirm_delete')) ?>">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="task_id" value="<?= (int)$t['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-danger" title="<?= e(L('common.delete')) ?>">&#128465;</button>
                            </form>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>

            <?php if (empty($tasks[$sk])): ?>
                <div class="task-empty"><?= e(L('tasks.empty')) ?></div>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>