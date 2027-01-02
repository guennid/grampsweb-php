<?php
/**
 * WebSync-Aufgabenwarteschlange und Konfliktprotokoll (PHP 7.4+).
 *
 * Die Warteschlange ist rein Datenbank- und HTTP-gesteuert und benoetigt
 * weder Cron noch exec/Shell:
 *  - POST /api/transactions/?background=1 legt fuer sehr grosse Batches
 *    eine Aufgabe in `sync_tasks` an (HTTP 202).
 *  - Jeder GET /api/tasks/{id} verarbeitet (kooperativ) den naechsten
 *    Chunk und liefert den Aufgabenstatus. Nach einem Abbruch setzt der
 *    naechste Aufruf am gespeicherten `processed_items`-Stand fort.
 *  - Konflikte landen dauerhaft in `sync_conflicts` (Konfliktprotokoll).
 */

if (!defined('WS_ASYNC_THRESHOLD')) {
    $wsThrEnv = getenv('GRAMPS_WS_ASYNC_THRESHOLD');
    define('WS_ASYNC_THRESHOLD', ($wsThrEnv !== false && ctype_digit((string)$wsThrEnv) && (int)$wsThrEnv > 0)
        ? (int)$wsThrEnv : 50); // ab mehr Elementen asynchron bei background=1
}
if (!defined('WS_TASK_CHUNK_SIZE')) {
    $wsChunkEnv = getenv('GRAMPS_WS_CHUNK_SIZE');
    define('WS_TASK_CHUNK_SIZE', ($wsChunkEnv !== false && ctype_digit((string)$wsChunkEnv) && (int)$wsChunkEnv > 0)
        ? (int)$wsChunkEnv : 20); // Elemente je Verarbeitungsschritt
}
if (!defined('WS_TASK_RETENTION_DAYS')) {
    define('WS_TASK_RETENTION_DAYS', 14);
}

/** UUID v4 fuer Aufgaben-IDs (kompatibel zum Gramps-Web-API-Task-Format). */
function ws_task_uuid(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

/** Alte abgeschlossene Aufgaben aufraeumen (keine Pflicht, laeuft gelegentlich mit). */
function ws_tasks_gc(PDO $pdo): void
{
    try {
        $days = max(1, (int)WS_TASK_RETENTION_DAYS);
        $pdo->exec(
            "DELETE FROM sync_tasks
              WHERE status IN ('succeeded', 'failed')
                AND COALESCE(finished_at, updated_at) < DATE_SUB(NOW(), INTERVAL " . $days . ' DAY)'
        );
    } catch (Throwable $e) {
        // Aufraeumen darf den Sync nicht stoeren
    }
}

/** Konflikt-Eintrag fuer das Protokoll bauen. */
function ws_conflict_make(
    string $objectClass,
    string $grampsId,
    string $handle,
    string $type,
    string $resolution,
    string $message,
    ?array $details = null
): array {
    return [
        'object_class'  => $objectClass,
        'gramps_id'     => $grampsId,
        'handle'        => $handle,
        'conflict_type' => $type,
        'resolution'    => $resolution,
        'message'       => $message,
        'details'       => $details,
    ];
}

/**
 * Konflikte in `sync_conflicts` schreiben.
 * Wird innerhalb der Transaktion von ws_apply_transactions aufgerufen,
 * damit Konfliktprotokoll und Datenbankaenderung atomar committet werden.
 */
function ws_conflicts_insert_batch(PDO $pdo, array $conflicts, int $userId, string $taskId): array
{
    if ($conflicts === []) {
        return [];
    }
    $st = $pdo->prepare(
        'INSERT INTO sync_conflicts
            (task_id, user_id, object_class, gramps_id, handle, conflict_type, resolution, message, details)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $out = [];
    foreach ($conflicts as $c) {
        if (!is_array($c)) {
            continue;
        }
        $details = '';
        if (isset($c['details']) && is_array($c['details'])) {
            $enc = json_encode($c['details'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $details = is_string($enc) ? $enc : '';
            if (strlen($details) > 16000) {
                $details = substr($details, 0, 16000);
            }
        }
        $st->execute([
            $taskId,
            $userId,
            (string)($c['object_class'] ?? ''),
            (string)($c['gramps_id'] ?? ''),
            (string)($c['handle'] ?? ''),
            (string)($c['conflict_type'] ?? ''),
            (string)($c['resolution'] ?? 'rejected'),
            (string)($c['message'] ?? ''),
            $details,
        ]);
        $c['id'] = (int)$pdo->lastInsertId();
        $c['task_id'] = $taskId;
        $c['user_id'] = $userId;
        $out[] = $c;
    }
    return $out;
}

/** Konfliktzeile fuer die API/Ausgabe aufbereiten. */
function ws_conflict_public(array $r): array
{
    $details = null;
    if (isset($r['details']) && (string)$r['details'] !== '') {
        $dec = json_decode((string)$r['details'], true);
        $details = is_array($dec) ? $dec : (string)$r['details'];
    }
    return [
        'id'            => (int)$r['id'],
        'task_id'       => (string)($r['task_id'] ?? ''),
        'user_id'       => (int)($r['user_id'] ?? 0),
        'username'      => (string)($r['username'] ?? ''),
        'object_class'  => (string)($r['object_class'] ?? ''),
        'gramps_id'     => (string)($r['gramps_id'] ?? ''),
        'handle'        => (string)($r['handle'] ?? ''),
        'conflict_type' => (string)($r['conflict_type'] ?? ''),
        'resolution'    => (string)($r['resolution'] ?? ''),
        'message'       => (string)($r['message'] ?? ''),
        'details'       => $details,
        'created_at'    => (string)($r['created_at'] ?? ''),
    ];
}

/**
 * Konfliktprotokoll abfragen.
 * $filters: limit (1..200), task_id, user_id, gramps_id, conflict_type
 */
function ws_conflicts_list(PDO $pdo, array $filters = []): array
{
    $where = ['1 = 1'];
    $params = [];
    if ((string)($filters['task_id'] ?? '') !== '') {
        $where[] = 'c.task_id = ?';
        $params[] = (string)$filters['task_id'];
    }
    if (isset($filters['user_id']) && (int)$filters['user_id'] > 0) {
        $where[] = 'c.user_id = ?';
        $params[] = (int)$filters['user_id'];
    }
    if ((string)($filters['gramps_id'] ?? '') !== '') {
        $where[] = 'c.gramps_id = ?';
        $params[] = (string)$filters['gramps_id'];
    }
    if ((string)($filters['conflict_type'] ?? '') !== '') {
        $where[] = 'c.conflict_type = ?';
        $params[] = (string)$filters['conflict_type'];
    }
    $limit = max(1, min(200, (int)($filters['limit'] ?? 50)));
    $whereSql = implode(' AND ', $where);

    $cnt = $pdo->prepare('SELECT COUNT(*) FROM sync_conflicts c WHERE ' . $whereSql);
    $cnt->execute($params);
    $total = (int)$cnt->fetchColumn();

    $sql = 'SELECT c.*, u.username
              FROM sync_conflicts c
              LEFT JOIN users u ON u.id = c.user_id
             WHERE ' . $whereSql . '
             ORDER BY c.id DESC
             LIMIT ' . $limit;
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $rows = [];
    foreach ($st->fetchAll() as $r) {
        $rows[] = ws_conflict_public($r);
    }
    return ['conflicts' => $rows, 'total' => $total];
}

/** Aufgabe anlegen (Transaktionen) - gibt die gespeicherte Zeile zurueck. */
function ws_task_create_transactions(PDO $pdo, array $items, array $user, bool $force): ?array
{
    $payload = json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($payload)) {
        return null;
    }
    ws_tasks_gc($pdo);
    $id = ws_task_uuid();
    $chunk = max(1, (int)WS_TASK_CHUNK_SIZE);
    $pdo->prepare(
        'INSERT INTO sync_tasks
            (id, type, name, status, user_id, payload, total_items, processed_items, chunk_size, force_flag, info)
         VALUES (?, \'transactions\', \'process_transactions\', \'queued\', ?, ?, ?, 0, ?, ?, ?)'
    )->execute([
        $id,
        (int)$user['id'],
        $payload,
        count($items),
        $chunk,
        $force ? 1 : 0,
        'In Warteschlange',
    ]);
    return ws_task_get($pdo, $id);
}

function ws_task_get(PDO $pdo, string $id): ?array
{
    if ($id === '') {
        return null;
    }
    $st = $pdo->prepare(
        'SELECT t.*, u.username, u.display_name
           FROM sync_tasks t
           LEFT JOIN users u ON u.id = t.user_id
          WHERE t.id = ? LIMIT 1'
    );
    $st->execute([$id]);
    $row = $st->fetch();
    return $row !== false ? $row : null;
}

/** Aufgabenliste (neueste zuerst). */
function ws_task_list(PDO $pdo, ?int $userId = null, int $limit = 100): array
{
    $limit = max(1, min(200, $limit));
    $sql = 'SELECT t.*, u.username, u.display_name
              FROM sync_tasks t
              LEFT JOIN users u ON u.id = t.user_id';
    $params = [];
    if ($userId !== null) {
        $sql .= ' WHERE t.user_id = ?';
        $params[] = $userId;
    }
    $sql .= ' ORDER BY t.created_at DESC, t.id DESC LIMIT ' . $limit;
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll();
}

/** Aufgabe im Gramps-Web-API-Task-Format ausgeben. */
function ws_task_public(array $task): array
{
    $status = (string)($task['status'] ?? 'queued');
    $stateMap = [
        'queued'    => 'PENDING',
        'running'   => 'STARTED',
        'succeeded' => 'SUCCESS',
        'failed'    => 'FAILURE',
    ];
    $state = $stateMap[$status] ?? 'PENDING';
    $result = null;
    if (isset($task['result']) && $task['result'] !== null && (string)$task['result'] !== '') {
        $dec = json_decode((string)$task['result'], true);
        if (is_array($dec)) {
            $result = $dec;
        }
    }
    $total = (int)($task['total_items'] ?? 0);
    $processed = (int)($task['processed_items'] ?? 0);
    $progress = $total > 0 ? round(min(100, $processed / $total * 100), 1) : ($status === 'succeeded' ? 100.0 : 0.0);
    $created = (string)($task['created_at'] ?? '');
    $createdIso = $created !== '' ? date('c', strtotime($created)) : null;
    $resultEnc = $result !== null
        ? json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
        : null;
    $info = (string)($task['info'] ?? '');
    if (($task['error'] ?? '') !== null && (string)$task['error'] !== '') {
        $info = 'Fehler: ' . (string)$task['error'];
    }
    return [
        'task_id'        => (string)($task['id'] ?? ''),
        'name'           => (string)($task['name'] ?? 'process_transactions'),
        'state'          => $state,
        'status'         => $status,
        'info'           => $info,
        'progress'       => $progress,
        'processed_items'=> $processed,
        'total_items'    => $total,
        'chunks'         => (int)($result['chunks'] ?? 0),
        'result'         => $resultEnc,
        'result_object'  => $result,
        'error'          => $task['error'] !== null && (string)$task['error'] !== '' ? (string)$task['error'] : null,
        'created_at'     => $createdIso,
        'started_at'     => !empty($task['started_at']) ? date('c', strtotime((string)$task['started_at'])) : null,
        'finished_at'    => !empty($task['finished_at']) ? date('c', strtotime((string)$task['finished_at'])) : null,
        'user_id'        => (string)($task['user_id'] ?? ''),
        'user_name'      => (string)($task['username'] ?? ($task['display_name'] ?? '')),
    ];
}

/** Darf der Benutzer die Aufgabe sehen/bedienen? */
function ws_task_allowed(array $task, array $user): bool
{
    if ((string)($user['role'] ?? '') === 'admin') {
        return true;
    }
    return (int)($task['user_id'] ?? 0) === (int)($user['id'] ?? -1);
}

/**
 * Naechsten Chunk einer Aufgabe verarbeiten (kooperativ, ohne Cron/exec).
 * Gibt die aktuelle Aufgabenzeile zurueck. Bei parallelen Aufrufen wird
 * per MySQL-GET_LOCK nur ein Verarbeiter zugelassen; ein abgebrochener
 * Request gibt den Lock automatisch mit der Verbindung frei.
 */
function ws_task_advance(PDO $pdo, string $id): ?array
{
    $task = ws_task_get($pdo, $id);
    if ($task === null) {
        return null;
    }
    $status = (string)$task['status'];
    if ($status === 'succeeded' || $status === 'failed') {
        return $task;
    }

    $lockName = 'ws_task_' . substr($id, 0, 55);
    $gotLock = false;
    try {
        $st = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $st->execute([$lockName]);
        $gotLock = (int)$st->fetchColumn() === 1;
    } catch (Throwable $e) {
        $gotLock = false;
    }
    if (!$gotLock) {
        return $task;
    }

    try {
        // Nach dem Lock frisch laden (anderer Request koennte fortgeschritten sein)
        $task = ws_task_get($pdo, $id);
        if ($task === null) {
            return null;
        }
        $status = (string)$task['status'];
        if ($status === 'succeeded' || $status === 'failed') {
            return $task;
        }
        $payload = json_decode((string)$task['payload'], true);
        $items = is_array($payload) ? $payload : [];
        $total = count($items);
        $offset = (int)$task['processed_items'];
        $chunkSize = max(1, min(200, (int)($task['chunk_size'] ?: WS_TASK_CHUNK_SIZE)));

        if ($offset >= $total || $total === 0) {
            $prev = [];
            if ($task['result'] !== null && (string)$task['result'] !== '') {
                $dec = json_decode((string)$task['result'], true);
                if (is_array($dec)) {
                    $prev = $dec;
                }
            }
            $result = [
                'ok'             => true,
                'applied'        => (int)($prev['applied'] ?? 0),
                'errors'         => (array)($prev['errors'] ?? []),
                'conflict_count' => (int)($prev['conflict_count'] ?? 0),
                'chunks'         => (int)($prev['chunks'] ?? 0),
            ];
            $json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $pdo->prepare(
                'UPDATE sync_tasks
                    SET status = \'succeeded\', result = ?, error = NULL, info = ?,
                        started_at = COALESCE(started_at, NOW()), finished_at = NOW(), updated_at = NOW()
                  WHERE id = ?'
            )->execute([$json !== false ? $json : '{}', 'Abgeschlossen', $id]);
            return ws_task_get($pdo, $id);
        }

        $us = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
        $us->execute([(int)$task['user_id']]);
        $user = $us->fetch();
        if ($user === false) {
            $pdo->prepare(
                'UPDATE sync_tasks SET status = \'failed\', error = ?, info = ?, finished_at = NOW(), updated_at = NOW() WHERE id = ?'
            )->execute(['Benutzer der Aufgabe nicht gefunden', 'Fehler', $id]);
            return ws_task_get($pdo, $id);
        }

        $chunk = array_slice($items, $offset, $chunkSize);
        $newOffset = $offset + count($chunk);
        $isFinal = $newOffset >= $total;
        $force = (int)$task['force_flag'] === 1;
        $cum = [
            'ok'             => true,
            'applied'        => 0,
            'errors'         => [],
            'conflict_count' => 0,
            'chunks'         => 0,
        ];
        if ($task['result'] !== null && (string)$task['result'] !== '') {
            $prev = json_decode((string)$task['result'], true);
            if (is_array($prev)) {
                $cum['applied'] = (int)($prev['applied'] ?? 0);
                $cum['errors'] = is_array($prev['errors'] ?? null) ? $prev['errors'] : [];
                $cum['conflict_count'] = (int)($prev['conflict_count'] ?? 0);
                $cum['chunks'] = (int)($prev['chunks'] ?? 0);
            }
        }

        $onCommit = static function (array $chunkSummary) use ($pdo, $id, &$cum, $newOffset, $total, $isFinal): void {
            $cum['applied'] += (int)($chunkSummary['applied'] ?? 0);
            $newErrors = is_array($chunkSummary['errors'] ?? null) ? $chunkSummary['errors'] : [];
            foreach ($newErrors as $err) {
                if (count($cum['errors']) >= 100) {
                    break;
                }
                $cum['errors'][] = (string)$err;
            }
            $cum['conflict_count'] += (int)($chunkSummary['conflict_count'] ?? 0);
            $cum['chunks']++;
            $cum['ok'] = $cum['ok'] && ($chunkSummary['ok'] ?? true);
            $status = $isFinal ? 'succeeded' : 'running';
            $info = $isFinal ? 'Abgeschlossen' : ('Verarbeite ' . $newOffset . '/' . $total . ' Elemente');
            $json = json_encode($cum, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($json === false) {
                $json = '{}';
            }
            $finishedSql = $isFinal ? 'NOW()' : 'NULL';
            $pdo->prepare(
                'UPDATE sync_tasks
                    SET processed_items = ?, status = ?, result = ?, error = NULL, info = ?,
                        started_at = COALESCE(started_at, NOW()), finished_at = ' . $finishedSql . ',
                        updated_at = NOW()
                  WHERE id = ?'
            )->execute([$newOffset, $status, $json, $info, $id]);
        };

        $exc = null;
        try {
            $res = ws_apply_transactions($pdo, $chunk, $user, $force, $id, $onCommit);
        } catch (Throwable $e) {
            $res = ['error' => $e->getMessage()];
            $exc = $e;
        }
        if (isset($res['error'])) {
            $errMsg = (string)$res['error'];
            if (function_exists('app_log')) {
                app_log('error', 'websync', 'WebSync-Aufgabe fehlgeschlagen: ' . $errMsg, [
                    'task_id' => $id,
                    'offset'  => $offset,
                    'chunk'   => count($chunk),
                ], $exc);
            }
            $pdo->prepare(
                'UPDATE sync_tasks SET status = \'failed\', error = ?, info = ?, finished_at = NOW(), updated_at = NOW() WHERE id = ?'
            )->execute([$errMsg, 'Fehler', $id]);
        }
        return ws_task_get($pdo, $id);
    } finally {
        if ($gotLock) {
            try {
                $st = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                $st->execute([$lockName]);
            } catch (Throwable $e) {
                // Verbindungsende gibt den Lock ohnehin frei
            }
        }
    }
}

/**
 * Aufgabe nach einem Fehler/Abbruch fortsetzen (Status zurueck auf queued,
 * processed_items bleibt erhalten, naechster GET /tasks/{id} macht weiter).
 */
function ws_task_resume(PDO $pdo, string $id): ?array
{
    $task = ws_task_get($pdo, $id);
    if ($task === null) {
        return null;
    }
    if ((string)$task['status'] === 'succeeded') {
        return $task;
    }
    $pdo->prepare(
        'UPDATE sync_tasks
            SET status = \'queued\', error = NULL, info = ?, finished_at = NULL, updated_at = NOW()
          WHERE id = ?'
    )->execute(['Fortsetzung angefordert', $id]);
    return ws_task_get($pdo, $id);
}

/** Kennzahlen und letzte Eintraege fuer den Admin-Systemstatus. */
function ws_tasks_summary(PDO $pdo): array
{
    $out = [
        'counts'    => ['queued' => 0, 'running' => 0, 'succeeded' => 0, 'failed' => 0],
        'tasks'     => [],
        'conflicts' => [],
        'conflict_total' => 0,
        'error'     => '',
    ];
    try {
        foreach ($pdo->query('SELECT status, COUNT(*) AS c FROM sync_tasks GROUP BY status') as $r) {
            $s = (string)$r['status'];
            if (isset($out['counts'][$s])) {
                $out['counts'][$s] = (int)$r['c'];
            }
        }
        $out['tasks'] = ws_task_list($pdo, null, 10);
        $cl = ws_conflicts_list($pdo, ['limit' => 10]);
        $out['conflicts'] = $cl['conflicts'];
        $out['conflict_total'] = $cl['total'];
    } catch (Throwable $e) {
        $out['error'] = $e->getMessage();
    }
    return $out;
}
