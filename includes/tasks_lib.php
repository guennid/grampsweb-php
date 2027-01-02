<?php
/**
 * Forschungsplaner: Aufgaben mit Prioritaet, Frist, Filtern und Kalender.
 */

function tasks_ensure_schema(?PDO $pdo = null): void
{
    static $done = [];
    $pdo = $pdo ?: db();
    $key = spl_object_id($pdo);
    if (!empty($done[$key])) {
        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `tasks` (
            `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
            `title` varchar(200) NOT NULL,
            `description` text,
            `status` varchar(20) NOT NULL DEFAULT \'open\',
            `priority` varchar(10) NOT NULL DEFAULT \'normal\',
            `object_type` varchar(30) DEFAULT NULL,
            `object_id` int(10) unsigned DEFAULT NULL,
            `due_date` date DEFAULT NULL,
            `reminder_sent_at` datetime DEFAULT NULL,
            `created_by` int(10) unsigned NOT NULL,
            `created_at` datetime NOT NULL DEFAULT current_timestamp(),
            `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
            PRIMARY KEY (`id`),
            KEY `idx_task_status` (`status`),
            KEY `idx_task_due` (`due_date`),
            KEY `idx_task_priority` (`priority`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
    );
    $cols = [];
    foreach ($pdo->query('SHOW COLUMNS FROM tasks')->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $cols[(string)$c['Field']] = true;
    }
    if (!isset($cols['priority'])) {
        $pdo->exec("ALTER TABLE tasks ADD COLUMN priority VARCHAR(10) NOT NULL DEFAULT 'normal' AFTER status");
        $pdo->exec('ALTER TABLE tasks ADD KEY idx_task_priority (priority)');
    }
    if (!isset($cols['reminder_sent_at'])) {
        $pdo->exec('ALTER TABLE tasks ADD COLUMN reminder_sent_at DATETIME NULL AFTER due_date');
    }
    $done[$key] = true;
}

function tasks_priorities(): array
{
    return [
        'low'    => L('tasks.priority_low'),
        'normal' => L('tasks.priority_normal'),
        'high'   => L('tasks.priority_high'),
    ];
}

function tasks_statuses(): array
{
    return [
        'open' => L('tasks.status.open'),
        'work' => L('tasks.status.work'),
        'done' => L('tasks.status.done'),
    ];
}

/** Filter aus GET/POST lesen und validieren. */
function tasks_filters_from_array(array $src): array
{
    $statuses = tasks_statuses();
    $prios = tasks_priorities();
    $status = (string)($src['status'] ?? '');
    if ($status !== '' && !isset($statuses[$status])) {
        $status = '';
    }
    $priority = (string)($src['priority'] ?? '');
    if ($priority !== '' && !isset($prios[$priority])) {
        $priority = '';
    }
    $due = (string)($src['due'] ?? '');
    if (!in_array($due, ['', 'overdue', 'soon', 'open'], true)) {
        $due = '';
    }
    $view = (string)($src['view'] ?? 'board') === 'calendar' ? 'calendar' : 'board';
    $month = (string)($src['month'] ?? date('Y-m'));
    if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
        $month = date('Y-m');
    }
    $q = trim((string)($src['q'] ?? ''));
    return [
        'status' => $status, 'priority' => $priority, 'due' => $due,
        'view' => $view, 'month' => $month, 'q' => mb_substr($q, 0, 100),
    ];
}

function tasks_filters_query(array $f): string
{
    $q = [];
    if ($f['status'] !== '') $q['status'] = $f['status'];
    if ($f['priority'] !== '') $q['priority'] = $f['priority'];
    if ($f['due'] !== '') $q['due'] = $f['due'];
    if ($f['view'] !== 'board') $q['view'] = $f['view'];
    if ($f['month'] !== date('Y-m')) $q['month'] = $f['month'];
    if ($f['q'] !== '') $q['q'] = $f['q'];
    return http_build_query($q);
}

/** Aufgaben inkl. Filter laden (nach Prioritaet, Frist, ID). */
function tasks_fetch(PDO $pdo, array $f = []): array
{
    tasks_ensure_schema($pdo);
    $conds = [];
    $params = [];
    if (!empty($f['status'])) {
        $conds[] = 'status = ?';
        $params[] = $f['status'];
    }
    if (!empty($f['priority'])) {
        $conds[] = 'priority = ?';
        $params[] = $f['priority'];
    }
    if (!empty($f['q'])) {
        $conds[] = '(title LIKE ? OR description LIKE ?)';
        $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $f['q']) . '%';
        $params[] = $like;
        $params[] = $like;
    }
    if (!empty($f['due'])) {
        $today = date('Y-m-d');
        if ($f['due'] === 'overdue') {
            $conds[] = "status <> 'done' AND due_date IS NOT NULL AND due_date < ?";
            $params[] = $today;
        } elseif ($f['due'] === 'soon') {
            $conds[] = "status <> 'done' AND due_date IS NOT NULL AND due_date >= ? AND due_date <= ?";
            $params[] = $today;
            $params[] = date('Y-m-d', time() + 7 * 86400);
        } elseif ($f['due'] === 'open') {
            $conds[] = "status <> 'done'";
        }
    }
    $sql = 'SELECT * FROM tasks' . ($conds ? ' WHERE ' . implode(' AND ', $conds) : '')
        . " ORDER BY FIELD(priority, 'high', 'normal', 'low'), due_date IS NULL, due_date, id DESC";
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Monatsraster fuer den Aufgabenkalender. */
function tasks_calendar_month(PDO $pdo, int $year, int $month, array $f = []): array
{
    tasks_ensure_schema($pdo);
    $year = max(1970, min(2200, $year));
    $month = max(1, min(12, $month));
    $start = sprintf('%04d-%02d-01', $year, $month);
    $daysInMonth = (int)date('t', strtotime($start));
    $end = sprintf('%04d-%02d-%02d', $year, $month, $daysInMonth);
    $conds = ['due_date IS NOT NULL', 'due_date BETWEEN ? AND ?'];
    $params = [$start, $end];
    if (!empty($f['status'])) {
        $conds[] = 'status = ?';
        $params[] = $f['status'];
    }
    if (!empty($f['priority'])) {
        $conds[] = 'priority = ?';
        $params[] = $f['priority'];
    }
    if (!empty($f['q'])) {
        $conds[] = '(title LIKE ? OR description LIKE ?)';
        $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $f['q']) . '%';
        $params[] = $like;
        $params[] = $like;
    }
    if (!empty($f['due'])) {
        $today = date('Y-m-d');
        if ($f['due'] === 'overdue') {
            $conds[] = "status <> 'done' AND due_date < ?";
            $params[] = $today;
        } elseif ($f['due'] === 'soon') {
            $conds[] = 'due_date >= ? AND due_date <= ?';
            $params[] = $today;
            $params[] = date('Y-m-d', time() + 7 * 86400);
        } elseif ($f['due'] === 'open') {
            $conds[] = "status <> 'done'";
        }
    }
    $st = $pdo->prepare('SELECT * FROM tasks WHERE ' . implode(' AND ', $conds) . " ORDER BY FIELD(priority, 'high', 'normal', 'low'), due_date, id");
    $st->execute($params);
    $byDay = [];
    $undated = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $byDay[(string)$row['due_date']][] = $row;
    }
    // Aufgaben ohne Frist separat zaehlen (nicht im Monatsraster)
    $u = $pdo->query("SELECT COUNT(*) FROM tasks WHERE due_date IS NULL" . (!empty($f['status']) ? ' AND status = ' . $pdo->quote((string)$f['status']) : ''))->fetchColumn();
    $undated = (int)$u;
    return [
        'year' => $year, 'month' => $month, 'start' => $start, 'end' => $end,
        'days_in_month' => $daysInMonth,
        'first_weekday' => (int)date('N', strtotime($start)), // 1=Mo..7=So
        'by_day' => $byDay,
        'undated' => $undated,
    ];
}

/** Aufgabe anlegen/aktualisieren; Rueckgabe ['id'=>int,'errors'=>[]] */
function tasks_save(PDO $pdo, ?int $id, array $input, int $userId): array
{
    tasks_ensure_schema($pdo);
    $errors = [];
    $title = trim((string)($input['title'] ?? ''));
    if ($title === '') {
        $errors[] = L('tasks.err_title');
    } elseif (mb_strlen($title) > 200) {
        $title = mb_substr($title, 0, 200);
    }
    $desc = trim((string)($input['description'] ?? ''));
    $status = (string)($input['status'] ?? 'open');
    if (!isset(tasks_statuses()[$status])) {
        $status = 'open';
    }
    $priority = (string)($input['priority'] ?? 'normal');
    if (!isset(tasks_priorities()[$priority])) {
        $priority = 'normal';
    }
    $type = (string)($input['object_type'] ?? '');
    if ($type !== '' && !in_array($type, array_keys(list_types()), true)) {
        $type = '';
    }
    $oid = $type !== '' ? (int)($input['object_id'] ?? 0) : 0;
    $due = trim((string)($input['due_date'] ?? ''));
    if ($due !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $due)) {
        $due = '';
    }
    if ($errors !== []) {
        return ['id' => (int)$id, 'errors' => $errors];
    }
    if ($id !== null && $id > 0) {
        $old = $pdo->prepare('SELECT * FROM tasks WHERE id = ?');
        $old->execute([$id]);
        $oldRow = $old->fetch(PDO::FETCH_ASSOC);
        if (!$oldRow) {
            return ['id' => 0, 'errors' => [L('tasks.err_not_found')]];
        }
        $reminder = (!empty($oldRow['due_date']) && (string)$oldRow['due_date'] !== $due) ? null : $oldRow['reminder_sent_at'];
        $pdo->prepare(
            'UPDATE tasks SET title = ?, description = ?, status = ?, priority = ?, object_type = ?, object_id = ?, due_date = ?, reminder_sent_at = ? WHERE id = ?'
        )->execute([
            $title, $desc !== '' ? $desc : null, $status, $priority,
            $type !== '' ? $type : null, $oid > 0 ? $oid : null,
            $due !== '' ? $due : null, $reminder, $id,
        ]);
        return ['id' => $id, 'errors' => []];
    }
    $pdo->prepare(
        'INSERT INTO tasks (title, description, status, priority, object_type, object_id, due_date, reminder_sent_at, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, NULL, ?)'
    )->execute([
        $title, $desc !== '' ? $desc : null, $status, $priority,
        $type !== '' ? $type : null, $oid > 0 ? $oid : null,
        $due !== '' ? $due : null, $userId,
    ]);
    return ['id' => (int)$pdo->lastInsertId(), 'errors' => []];
}

/** Faellige Aufgaben-Erinnerungen in die Mail-Queue stellen (max. 1 pro Tag/Aufgabe). */
function tasks_send_reminders(PDO $pdo, int $days = 3): int
{
    tasks_ensure_schema($pdo);
    if (!function_exists('mail_queue_add') || !function_exists('mail_config')) {
        require_once __DIR__ . '/mail_lib.php';
    }
    require_once __DIR__ . '/security_lib.php';
    security_ensure_schema($pdo);
    mail_ensure_schema($pdo);
    if (!mail_config()['enabled']) {
        return 0;
    }
    $days = max(0, min(30, $days));
    $today = date('Y-m-d');
    $until = date('Y-m-d', time() + $days * 86400);
    $st = $pdo->prepare(
        "SELECT t.*, u.email, u.display_name, u.username
           FROM tasks t
           JOIN users u ON u.id = t.created_by
          WHERE t.status <> 'done' AND t.due_date IS NOT NULL AND t.due_date BETWEEN ? AND ?
            AND (t.reminder_sent_at IS NULL OR t.reminder_sent_at < ?)
            AND u.email IS NOT NULL AND u.email <> ''"
    );
    $st->execute([$today, $until, $today . ' 00:00:00']);
    $queued = 0;
    $upd = $pdo->prepare('UPDATE tasks SET reminder_sent_at = NOW() WHERE id = ?');
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $body = L('mail.task_reminder_body', (string)$row['title'], (string)$row['due_date'], (string)($row['description'] ?? ''));
        if (mail_queue_add($pdo, (string)$row['email'], L('mail.task_reminder_subject', (string)$row['title']), $body, 'task_reminder') > 0) {
            $upd->execute([(int)$row['id']]);
            $queued++;
        }
    }
    return $queued;
}
