<?php
/**
 * Forschungsplaner: Aufgaben mit Prioritaet, Frist, Erinnerung, Filtern,
 * Board- und Kalenderansicht. Bearbeiten nur fuer Redakteure (admin/editor).
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/tasks_lib.php';
require_login();
tasks_ensure_schema();

$pdo = db();
$f = tasks_filters_from_array($_GET);
$filterQuery = tasks_filters_query($f);
$redirect = 'tasks.php' . ($filterQuery !== '' ? '?' . $filterQuery : '');

$statusKeys = [
    'open' => ['label' => L('tasks.status.open'), 'color' => '#c62828'],
    'work' => ['label' => L('tasks.status.work'), 'color' => '#ef6c00'],
    'done' => ['label' => L('tasks.status.done'), 'color' => '#2e7d32'],
];
$priorityLabels = tasks_priorities();

// ---------- Aktionen (nur Redakteure) ----------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    if (!is_editor()) {
        http_response_code(403);
        exit(e(L('common.no_access')));
    }
    $uid = (int)current_user()['id'];
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'create' || $action === 'update') {
        $taskId = $action === 'update' ? (int)($_POST['task_id'] ?? 0) : null;
        $res = tasks_save($pdo, $taskId, $_POST, $uid);
        if ($res['errors']) {
            $_SESSION['tasks_error'] = implode(' ', $res['errors']);
        }
        header('Location: ' . $redirect);
        exit;
    }

    if ($action === 'status' && isset($_POST['task_id'])) {
        $newStatus = (string)($_POST['status'] ?? '');
        if (isset($statusKeys[$newStatus])) {
            $pdo->prepare('UPDATE tasks SET status = ? WHERE id = ?')
                ->execute([$newStatus, (int)$_POST['task_id']]);
        }
        header('Location: ' . $redirect);
        exit;
    }

    if ($action === 'delete' && isset($_POST['task_id'])) {
        $pdo->prepare('DELETE FROM tasks WHERE id = ?')->execute([(int)$_POST['task_id']]);
        header('Location: ' . $redirect);
        exit;
    }
}

$flashError = (string)($_SESSION['tasks_error'] ?? '');
unset($_SESSION['tasks_error']);

// ---------- Aufgabe zum Bearbeiten laden ----------
$editTask = null;
$editId = (int)($_GET['edit'] ?? 0);
if ($editId > 0 && is_editor()) {
    $st = $pdo->prepare('SELECT * FROM tasks WHERE id = ?');
    $st->execute([$editId]);
    $editTask = $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

// ---------- Aufgaben laden ----------
$tasks = ['open' => [], 'work' => [], 'done' => []];
$cal = null;
$taskRows = [];
$calRows = [];
if ($f['view'] === 'calendar') {
    $year = (int)substr($f['month'], 0, 4);
    $month = (int)substr($f['month'], 5, 2);
    $cal = tasks_calendar_month($pdo, $year, $month, $f);
    foreach ($cal['by_day'] as $dayRows) {
        foreach ($dayRows as $row) {
            $calRows[] = $row;
        }
    }
    $taskRows = $calRows;
} else {
    $taskRows = tasks_fetch($pdo, $f);
    foreach ($taskRows as $row) {
        $s = isset($statusKeys[$row['status']]) ? $row['status'] : 'open';
        $tasks[$s][] = $row;
    }
}

// Verknuepfte Objekte buendeln
$taskRefs = [];
foreach ($taskRows as $row) {
    if ($row['object_type'] && in_array($row['object_type'], array_keys(list_types()), true)) {
        $taskRefs[] = ['type' => (string)$row['object_type'], 'id' => (int)$row['object_id']];
    }
}
$taskObjects = $taskRefs ? bm_fetch_objects($taskRefs) : [];
$resolveObjLink = static function (array $row) use ($taskObjects): ?array {
    if (!$row['object_type'] || !in_array($row['object_type'], array_keys(list_types()), true)) {
        return null;
    }
    $o = $taskObjects[$row['object_type']][(int)$row['object_id']] ?? null;
    if ($o && !($row['object_type'] === 'people' && is_privacy_restricted() && person_is_living($o))) {
        $info = bm_obj_info($row['object_type'], $o);
        if ($info) {
            return ['href' => $info[0], 'title' => $info[1], 'type' => list_types()[$row['object_type']]['title']];
        }
    }
    return null;
};
if ($f['view'] === 'board') {
    foreach ($tasks as $sk => $rows) {
        foreach ($rows as $i => $row) {
            $tasks[$sk][$i]['objLink'] = $resolveObjLink($row);
        }
    }
}
$calLinks = [];
foreach ($calRows as $row) {
    $calLinks[(int)$row['id']] = $resolveObjLink($row);
}

$totalCount = count($taskRows);
$doneCount = 0;
foreach ($taskRows as $row) {
    if (($row['status'] ?? '') === 'done') {
        $doneCount++;
    }
}

$statuses = tasks_statuses();
$page_title = L('nav.tasks');
$active = 'tasks';
include __DIR__ . '/includes/header.php';
?>

<div class="page-actions u-margin-bottom-14px">
    <span class="u-color-text-dim u-font-size-13px">
        <?= e(L('tasks.count_total', (string)$totalCount)) ?> &middot;
        <?= e(L('tasks.count_done', (string)$doneCount)) ?>
    </span>
    <span class="u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-center">
        <a class="btn btn-sm <?= $f['view'] === 'board' ? '' : 'btn-outline' ?>"
           href="tasks.php?<?= e(http_build_query(array_merge(['view' => 'board'], array_filter(['status' => $f['status'], 'priority' => $f['priority'], 'due' => $f['due'], 'q' => $f['q']], static function ($v) { return $v !== ''; })))) ?>">
            &#9638; <?= e(L('tasks.view_board')) ?>
        </a>
        <a class="btn btn-sm <?= $f['view'] === 'calendar' ? '' : 'btn-outline' ?>"
           href="tasks.php?<?= e(http_build_query(array_merge(['view' => 'calendar', 'month' => $f['month']], array_filter(['status' => $f['status'], 'priority' => $f['priority'], 'due' => $f['due'], 'q' => $f['q']], static function ($v) { return $v !== ''; })))) ?>">
            &#128197; <?= e(L('tasks.view_calendar')) ?>
        </a>
        <?php if (is_editor()): ?>
            <button class="btn" data-open-dialog="new-task">&#43; <?= e(L('tasks.new')) ?></button>
        <?php endif; ?>
    </span>
</div>

<?php if ($flashError !== ''): ?>
    <div class="error-box u-margin-bottom-12px"><?= e($flashError) ?></div>
<?php endif; ?>

<!-- ---------- Filter ---------- -->
<div class="card">
    <form method="get" action="tasks.php" class="u-display-flex u-flex-wrap-wrap u-gap-10px u-align-items-end u-margin-0">
        <?php if ($f['view'] === 'calendar'): ?>
            <input type="hidden" name="view" value="calendar">
            <input type="hidden" name="month" value="<?= e($f['month']) ?>">
        <?php endif; ?>
        <label class="u-display-flex u-flex-direction-column u-gap-4px u-font-size-13px">
            <?= e(L('tasks.filter_status')) ?>
            <select name="status" class="u-padding-6px-8px u-border-1px-solid-border u-border-radius-8px u-font-inherit u-font-size-13px u-background-fff">
                <option value=""><?= e(L('common.all')) ?></option>
                <?php foreach ($statuses as $sk => $sl): ?>
                    <option value="<?= e($sk) ?>"<?= $f['status'] === $sk ? ' selected' : '' ?>><?= e($sl) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="u-display-flex u-flex-direction-column u-gap-4px u-font-size-13px">
            <?= e(L('tasks.filter_priority')) ?>
            <select name="priority" class="u-padding-6px-8px u-border-1px-solid-border u-border-radius-8px u-font-inherit u-font-size-13px u-background-fff">
                <option value=""><?= e(L('common.all')) ?></option>
                <?php foreach ($priorityLabels as $pk => $pl): ?>
                    <option value="<?= e($pk) ?>"<?= $f['priority'] === $pk ? ' selected' : '' ?>><?= e($pl) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="u-display-flex u-flex-direction-column u-gap-4px u-font-size-13px">
            <?= e(L('tasks.filter_due')) ?>
            <select name="due" class="u-padding-6px-8px u-border-1px-solid-border u-border-radius-8px u-font-inherit u-font-size-13px u-background-fff">
                <option value=""><?= e(L('common.all')) ?></option>
                <option value="open"<?= $f['due'] === 'open' ? ' selected' : '' ?>><?= e(L('tasks.due_open')) ?></option>
                <option value="overdue"<?= $f['due'] === 'overdue' ? ' selected' : '' ?>><?= e(L('tasks.due_overdue')) ?></option>
                <option value="soon"<?= $f['due'] === 'soon' ? ' selected' : '' ?>><?= e(L('tasks.due_soon')) ?></option>
            </select>
        </label>
        <label class="u-display-flex u-flex-direction-column u-gap-4px u-font-size-13px">
            <?= e(L('tasks.filter_q')) ?>
            <input type="search" name="q" value="<?= e($f['q']) ?>" placeholder="<?= e(L('tasks.filter_q_placeholder')) ?>"
                   class="u-padding-6px-8px u-border-1px-solid-border u-border-radius-8px u-font-inherit u-font-size-13px u-min-width-180px">
        </label>
        <button type="submit" class="btn btn-sm"><?= e(L('common.filter')) ?></button>
        <a class="btn btn-sm btn-outline" href="tasks.php"><?= e(L('common.reset')) ?></a>
    </form>
</div>

<!-- ---------- Aufgabe bearbeiten ---------- -->
<?php if ($editTask): ?>
<div class="card" id="edit-task">
    <h3 class="u-margin-top-0"><?= e(L('tasks.edit')) ?></h3>
    <form method="post" action="tasks.php">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="update">
        <input type="hidden" name="task_id" value="<?= (int)$editTask['id'] ?>">
        <p>
            <label><?= e(L('col.title')) ?> *</label><br>
            <input class="u-width-100" type="text" name="title" required value="<?= e((string)$editTask['title']) ?>">
        </p>
        <p>
            <label><?= e(L('col.description')) ?></label><br>
            <textarea class="u-width-100" name="description" rows="3"><?= e((string)($editTask['description'] ?? '')) ?></textarea>
        </p>
        <p class="form-row">
            <span>
                <label><?= e(L('col.status')) ?></label><br>
                <select class="u-width-100" name="status">
                    <?php foreach ($statuses as $sk => $sl): ?>
                        <option value="<?= e($sk) ?>"<?= (string)$editTask['status'] === $sk ? ' selected' : '' ?>><?= e($sl) ?></option>
                    <?php endforeach; ?>
                </select>
            </span>
            <span>
                <label><?= e(L('tasks.priority')) ?></label><br>
                <select class="u-width-100" name="priority">
                    <?php foreach ($priorityLabels as $pk => $pl): ?>
                        <option value="<?= e($pk) ?>"<?= (string)($editTask['priority'] ?? 'normal') === $pk ? ' selected' : '' ?>><?= e($pl) ?></option>
                    <?php endforeach; ?>
                </select>
            </span>
            <span>
                <label><?= e(L('tasks.due_date')) ?></label><br>
                <input type="date" name="due_date" value="<?= e((string)($editTask['due_date'] ?? '')) ?>">
            </span>
        </p>
        <p class="form-row">
            <span>
                <label><?= e(L('tasks.object_type')) ?></label><br>
                <select class="u-width-100" name="object_type">
                    <option value=""><?= e(L('tasks.no_object')) ?></option>
                    <?php foreach (list_types() as $t => $cfg): ?>
                        <option value="<?= e($t) ?>"<?= (string)($editTask['object_type'] ?? '') === $t ? ' selected' : '' ?>><?= e($cfg['title']) ?></option>
                    <?php endforeach; ?>
                </select>
            </span>
            <span>
                <label><?= e(L('tasks.object_id')) ?></label><br>
                <input class="u-width-100" type="number" name="object_id" min="1" value="<?= (int)($editTask['object_id'] ?? 0) > 0 ? (int)$editTask['object_id'] : '' ?>">
            </span>
        </p>
        <p class="u-text-align-right">
            <a class="btn btn-ghost" href="<?= e($redirect) ?>"><?= e(L('common.cancel')) ?></a>
            <button type="submit" class="btn"><?= e(L('common.save')) ?></button>
        </p>
    </form>
</div>
<?php endif; ?>

<!-- ---------- Neues Aufgaben-Dialog ---------- -->
<?php if (is_editor()): ?>
<dialog id="new-task" class="crud-dialog">
    <form method="post" action="<?= e($redirect) ?>">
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
                <label><?= e(L('tasks.priority')) ?></label><br>
                <select class="u-width-100" name="priority">
                    <?php foreach ($priorityLabels as $pk => $pl): ?>
                        <option value="<?= e($pk) ?>"<?= $pk === 'normal' ? ' selected' : '' ?>><?= e($pl) ?></option>
                    <?php endforeach; ?>
                </select>
            </span>
            <span>
                <label><?= e(L('tasks.due_date')) ?></label><br>
                <input type="date" name="due_date">
            </span>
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
        <p class="u-text-align-right">
            <button type="button" class="btn btn-ghost" data-close-dialog="1"><?= e(L('common.cancel')) ?></button>
            <button type="submit" class="btn"><?= e(L('tasks.create')) ?></button>
        </p>
    </form>
</dialog>
<?php endif; ?>

<?php if ($f['view'] === 'calendar' && $cal !== null): ?>
<!-- ---------- Kalender ---------- -->
<?php
$weekdays = lang_weekday_names();
$monthNames = lang_month_names();
$prevMonth = date('Y-m', mktime(0, 0, 0, $cal['month'] - 1, 1, $cal['year']));
$nextMonth = date('Y-m', mktime(0, 0, 0, $cal['month'] + 1, 1, $cal['year']));
$calBase = ['view' => 'calendar', 'status' => $f['status'], 'priority' => $f['priority'], 'due' => $f['due'], 'q' => $f['q']];
$calBase = array_filter($calBase, static function ($v) { return $v !== ''; });
$prevUrl = 'tasks.php?' . http_build_query(array_merge($calBase, ['month' => $prevMonth]));
$nextUrl = 'tasks.php?' . http_build_query(array_merge($calBase, ['month' => $nextMonth]));
$today = date('Y-m-d');
?>
<div class="card">
    <div class="u-display-flex u-flex-wrap-wrap u-align-items-center u-justify-content-space-between u-gap-8px u-margin-bottom-12px">
        <h3 class="u-margin-0">&#128197; <?= e($monthNames[$cal['month'] - 1] . ' ' . $cal['year']) ?></h3>
        <span class="u-display-flex u-gap-8px">
            <a class="btn btn-sm btn-outline" href="<?= e($prevUrl) ?>">&laquo; <?= e(L('tasks.prev_month')) ?></a>
            <a class="btn btn-sm btn-outline" href="<?= e($nextUrl) ?>"><?= e(L('tasks.next_month')) ?> &raquo;</a>
        </span>
    </div>
    <div class="table-wrap">
        <table class="task-calendar">
            <thead>
                <tr>
                    <?php foreach ($weekdays as $wd): ?>
                        <th><?= e($wd) ?></th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
            <tr>
            <?php for ($i = 1; $i < $cal['first_weekday']; $i++): ?>
                <td class="task-cal-empty"></td>
            <?php endfor;
            $cell = $cal['first_weekday'] - 1;
            for ($day = 1; $day <= $cal['days_in_month']; $day++):
                $date = sprintf('%04d-%02d-%02d', $cal['year'], $cal['month'], $day);
                $dayTasks = $cal['by_day'][$date] ?? [];
            ?>
                <td class="task-cal-day<?= $date === $today ? ' task-cal-today' : '' ?>">
                    <div class="task-cal-date"><?= $day ?></div>
                    <?php foreach ($dayTasks as $dt):
                        $prio = (string)($dt['priority'] ?? 'normal');
                        $prioClass = $prio === 'high' ? 'stat-bad' : ($prio === 'low' ? 'stat-ok' : 'stat-warn');
                        $done = ($dt['status'] ?? '') === 'done';
                        $editHref = 'tasks.php?' . http_build_query(array_merge($calBase, ['month' => $f['month'], 'edit' => (int)$dt['id']]));
                        $link = $calLinks[(int)$dt['id']] ?? null;
                    ?>
                        <div class="task-cal-item<?= $done ? ' task-cal-done' : '' ?>">
                            <span class="stat-pill <?= $prioClass ?> task-cal-prio" title="<?= e($priorityLabels[$prio] ?? $prio) ?>">!</span>
                            <?php if (is_editor()): ?>
                                <a href="<?= e($editHref) ?>"><?= e((string)$dt['title']) ?></a>
                            <?php else: ?>
                                <span><?= e((string)$dt['title']) ?></span>
                            <?php endif; ?>
                            <?php if ($link): ?>
                                <a class="u-font-size-11px" href="<?= e($link['href']) ?>"><?= e($link['type']) ?></a>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </td>
            <?php $cell++; if ($cell % 7 === 0): ?>
            </tr><tr>
            <?php endif; endfor;
            while ($cell % 7 !== 0): ?>
                <td class="task-cal-empty"></td>
            <?php $cell++; endwhile; ?>
            </tr>
            </tbody>
        </table>
    </div>
    <?php if ((int)$cal['undated'] > 0): ?>
        <p class="u-margin-10px-0-0 u-font-size-13px u-color-text-dim">
            <?= e(L('tasks.calendar_undated', (string)(int)$cal['undated'])) ?>
        </p>
    <?php endif; ?>
</div>
<?php else: ?>
<!-- ---------- Board ---------- -->
<div class="task-board">
    <?php foreach ($statusKeys as $sk => $meta): ?>
        <div class="task-col">
            <div class="task-col-head" data-css="<?= e(json_encode(['border-top-color' => $meta['color']])) ?>">
                <strong><?= e($meta['label']) ?></strong>
                <span class="task-count"><?= count($tasks[$sk]) ?></span>
            </div>

            <?php foreach ($tasks[$sk] as $t):
                $prio = (string)($t['priority'] ?? 'normal');
                $prioClass = $prio === 'high' ? 'stat-bad' : ($prio === 'low' ? 'stat-ok' : 'stat-warn');
                $editHref = 'tasks.php?' . http_build_query(array_merge(array_filter([
                    'status' => $f['status'], 'priority' => $f['priority'], 'due' => $f['due'], 'q' => $f['q'],
                ], static function ($v) { return $v !== ''; }), ['edit' => (int)$t['id']]));
            ?>
                <div class="task-card">
                    <div class="task-title">
                        <span class="stat-pill <?= $prioClass ?> u-font-size-11px"><?= e($priorityLabels[$prio] ?? $prio) ?></span>
                        <?= e($t['title']) ?>
                    </div>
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
                            <?php $overdue = $sk !== 'done' && $t['due_date'] < date('Y-m-d'); ?>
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
                            <a class="btn btn-sm btn-ghost" href="<?= e($editHref) ?>" title="<?= e(L('common.edit')) ?>">&#9998;</a>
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
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
