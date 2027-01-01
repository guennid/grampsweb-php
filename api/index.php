<?php
/**
 * WebSync-API Router — Basis: /grampsweb-php/api/
 *
 * Endpunkte (Kompatibel zum Gramps-Plugin "Gramps WebSync"):
 *   POST token/                      Anmeldung -> access_token (JWT)
 *   POST token/sync/                 Sync-Token -> access_token tauschen
 *   GET  metadata/                   Server-Metadaten
 *   GET  exporters/gramps/file       Gramps-XML-Export direkt (gzip)
 *   POST exporters/gramps/file       Export anstossen -> {"file_name": ...}
 *   GET  exporters/gramps/file/processed/{name}   Export-Datei laden
 *   GET  media/                      Medienliste (?filemissing=1)
 *   GET  media/{handle}/file         Datei laden (Token per ?jwt=)
 *   PUT  media/{handle}/file         Datei hochladen (roh)
 *   POST transactions/               Gramps-JSON-Transaktionen anwenden
 *   POST users/-/access-tokens/sync/tokens/        Sync-Token erstellen
 *   DELETE users/-/access-tokens/sync/tokens/{id}/ Sync-Token widerrufen
 *
 * Authentifizierung: "Authorization: Bearer <token>" oder "?jwt=<token>".
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/websync_api.php';

$pdo    = db();
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

/* ------------------------------------------------------------ Pfad ermitteln */

$path = '';
if (!empty($_SERVER['PATH_INFO'])) {
    $path = (string)$_SERVER['PATH_INFO'];
} elseif (!empty($_SERVER['REQUEST_URI'])) {
    $uri  = (string)parse_url((string)$_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $base = rtrim((string)dirname((string)($_SERVER['SCRIPT_NAME'] ?? '')), '/\\');
    if ($base !== '' && str_starts_with($uri, $base)) {
        $path = substr($uri, strlen($base));
    } else {
        $path = $uri;
    }
}
$segments = array_values(array_filter(explode('/', $path), static fn($s) => $s !== ''));
$route    = implode('/', $segments);

/* ------------------------------------------------------------ CORS/preflight */

if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/* ------------------------------------------------------------ Routen */

switch ($route) {

    /* ---- Anmeldung (ohne Token) ---- */
    case 'token':
        if ($method !== 'POST') {
            ws_out(405, ['error' => 'Nur POST erlaubt']);
            return;
        }
        ws_token($pdo);
        return;

    case 'token/sync':
        if ($method !== 'POST') {
            ws_out(405, ['error' => 'Nur POST erlaubt']);
            return;
        }
        ws_token_sync($pdo);
        return;

    default:
        break;
}

/* ---- Alles darunter erfordert gueltigen Token ---- */

$user = ws_auth($pdo);
if ($user === null) {
    ws_out(401, ['error' => 'Nicht angemeldet oder Token abgelaufen']);
    return;
}

switch ($route) {

    case 'metadata':
        if ($method !== 'GET') {
            ws_out(405, ['error' => 'Nur GET erlaubt']);
            return;
        }
        ws_metadata();
        return;

    case 'exporters/gramps/file':
        if ($method === 'GET') {
            // Direkter Download (aeltere Clients / eigene Tests)
            ws_export($pdo);
            return;
        }
        if ($method === 'POST') {
            // Plugin-Protokoll: Antwort {"file_name": ...}, Datei kommt per
            // GET .../file/processed/{name}
            ws_export_start($pdo);
            return;
        }
        ws_out(405, ['error' => 'Nur GET oder POST erlaubt']);
        return;

    case 'exporters/jsonl/file':
        // Das Gramps-WebSync-Plugin (Gramps 6.1) erwartet unter "jsonl"
        // native Gramps-JSON-Objekte. Unser schlanker JSON-Lines-Export
        // liegt unter exporters/ndjson/file; hier bewusst 404, damit das
        // Plugin automatisch auf den vollstaendigen Gramps-XML-Export
        // zurueckfaellt (bisheriges, kompatibles Verhalten).
        ws_out(404, ['error' => 'Kein nativer Gramps-JSONL-Exporter; bitte exporters/gramps/file oder exporters/ndjson/file nutzen']);
        return;

    case 'exporters/ndjson/file':
        if ($method === 'GET') {
            // Direkter JSON-Lines-Download (optional ?compress=1, ?gramps_id=)
            ws_jsonl_stream($pdo, ws_bool_query('compress'), 'grampsweb-export.jsonl', [
                'gramps_id' => (string)($_GET['gramps_id'] ?? ''),
            ]);
            return;
        }
        if ($method === 'POST') {
            // Eigener JSON-Lines-Export: {"file_name": ...}, Datei per processed/{name}
            ws_jsonl_export_start($pdo);
            return;
        }
        ws_out(405, ['error' => 'Nur GET oder POST erlaubt']);
        return;

    case 'users/-/access-tokens/sync/tokens':
        if ($method !== 'POST') {
            ws_out(405, ['error' => 'Nur POST erlaubt']);
            return;
        }
        ws_sync_token_create($pdo, $user);
        return;

    case 'media':
        if ($method !== 'GET') {
            ws_out(405, ['error' => 'Nur GET erlaubt']);
            return;
        }
        ws_media_list($pdo);
        return;

    case 'transactions':
        if ($method !== 'POST') {
            ws_out(405, ['error' => 'Nur POST erlaubt']);
            return;
        }
        ws_transactions($pdo, $user);
        return;

    case 'transactions/conflicts':
        if ($method !== 'GET') {
            ws_out(405, ['error' => 'Nur GET erlaubt']);
            return;
        }
        if (!in_array((string)($user['role'] ?? ''), ['admin', 'editor'], true)) {
            ws_out(403, ['error' => 'Kein Zugriff auf das Konfliktprotokoll']);
            return;
        }
        $cf = [
            'limit'         => min(200, max(1, (int)($_GET['limit'] ?? 50))),
            'task_id'       => trim((string)($_GET['task_id'] ?? '')),
            'gramps_id'     => trim((string)($_GET['gramps_id'] ?? '')),
            'conflict_type' => trim((string)($_GET['conflict_type'] ?? '')),
        ];
        if ((string)($user['role'] ?? '') !== 'admin') {
            $cf['user_id'] = (int)$user['id'];
        }
        ws_out(200, ws_conflicts_list($pdo, $cf));
        return;

    case 'tasks':
        if ($method !== 'GET') {
            ws_out(405, ['error' => 'Nur GET erlaubt']);
            return;
        }
        $limit = max(1, min(200, (int)($_GET['limit'] ?? 100)));
        $rows = ws_task_list(
            $pdo,
            (string)($user['role'] ?? '') === 'admin' ? null : (int)$user['id'],
            $limit
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = ws_task_public($row);
        }
        ws_out(200, $out);
        return;
}

/* ---- exporters/gramps/file/processed/{name} ---- */

if (count($segments) === 5 && $segments[0] === 'exporters' && $segments[1] === 'gramps'
    && $segments[2] === 'file' && $segments[3] === 'processed'
    && preg_match('/^[A-Za-z0-9_.\-]{1,128}$/', $segments[4])) {
    if ($method !== 'GET') {
        ws_out(405, ['error' => 'Nur GET erlaubt']);
        return;
    }
    // Zustandlos: Datei wird neu erzeugt, der Name wird nur protokolliert.
    ws_export($pdo);
    return;
}

/* ---- exporters/ndjson/file/processed/{name} ---- */

if (count($segments) === 5 && $segments[0] === 'exporters' && $segments[1] === 'ndjson'
    && $segments[2] === 'file' && $segments[3] === 'processed'
    && preg_match('/^[A-Za-z0-9_.\-]{1,128}$/', $segments[4])) {
    if ($method !== 'GET') {
        ws_out(405, ['error' => 'Nur GET erlaubt']);
        return;
    }
    $gzip = ws_bool_query('compress') || str_ends_with(strtolower($segments[4]), '.gz');
    ws_jsonl_stream($pdo, $gzip, $segments[4], [
        'gramps_id' => (string)($_GET['gramps_id'] ?? ''),
    ]);
    return;
}

/* ---- tasks/{id} und tasks/{id}/resume ---- */

if (count($segments) === 2 && $segments[0] === 'tasks') {
    $taskId = $segments[1];
    if (!preg_match('/^[A-Za-z0-9\-]{8,64}$/', $taskId)) {
        ws_out(400, ['error' => 'Ungueltige Aufgaben-ID']);
        return;
    }
    $task = ws_task_get($pdo, $taskId);
    if ($task === null) {
        ws_out(404, ['error' => 'Aufgabe nicht gefunden']);
        return;
    }
    if (!ws_task_allowed($task, $user)) {
        ws_out(403, ['error' => 'Kein Zugriff auf diese Aufgabe']);
        return;
    }
    if ($method === 'GET') {
        // Kooperatives Abarbeiten: jeder Abruf verarbeitet den naechsten
        // Chunk (ohne Cron/exec); bei Abbruch setzt der naechste Abruf am
        // gespeicherten Fortschritt fort.
        if (in_array((string)$task['status'], ['queued', 'running'], true)) {
            $task = ws_task_advance($pdo, $taskId);
            if ($task === null) {
                ws_out(404, ['error' => 'Aufgabe nicht gefunden']);
                return;
            }
        }
        ws_out(200, ws_task_public($task));
        return;
    }
    if ($method === 'POST') {
        $task = ws_task_resume($pdo, $taskId);
        if ($task === null) {
            ws_out(404, ['error' => 'Aufgabe nicht gefunden']);
            return;
        }
        ws_out(200, ws_task_public($task));
        return;
    }
    ws_out(405, ['error' => 'Nur GET oder POST erlaubt']);
    return;
}

if (count($segments) === 3 && $segments[0] === 'tasks' && $segments[2] === 'resume') {
    $taskId = $segments[1];
    if (!preg_match('/^[A-Za-z0-9\-]{8,64}$/', $taskId)) {
        ws_out(400, ['error' => 'Ungueltige Aufgaben-ID']);
        return;
    }
    if ($method !== 'POST') {
        ws_out(405, ['error' => 'Nur POST erlaubt']);
        return;
    }
    $task = ws_task_get($pdo, $taskId);
    if ($task === null) {
        ws_out(404, ['error' => 'Aufgabe nicht gefunden']);
        return;
    }
    if (!ws_task_allowed($task, $user)) {
        ws_out(403, ['error' => 'Kein Zugriff auf diese Aufgabe']);
        return;
    }
    $task = ws_task_resume($pdo, $taskId);
    if ($task === null) {
        ws_out(404, ['error' => 'Aufgabe nicht gefunden']);
        return;
    }
    ws_out(200, ws_task_public($task));
    return;
}

/* ---- users/-/access-tokens/sync/tokens/{id} ---- */

if (count($segments) === 6 && $segments[0] === 'users' && $segments[1] === '-'
    && $segments[2] === 'access-tokens' && $segments[3] === 'sync'
    && $segments[4] === 'tokens' && ctype_digit($segments[5])) {
    if ($method !== 'DELETE') {
        ws_out(405, ['error' => 'Nur DELETE erlaubt']);
        return;
    }
    ws_sync_token_revoke($pdo, $user, $segments[5]);
    return;
}

/* ---- media/{handle}/file ---- */

if (count($segments) === 3 && $segments[0] === 'media' && $segments[2] === 'file') {
    $handle = $segments[1];
    if (!preg_match('/^[A-Za-z0-9_.\-]{1,64}$/', $handle)) {
        ws_out(400, ['error' => 'Ungueltiger Handle']);
        return;
    }
    if ($method === 'GET') {
        ws_media_download($pdo, $handle);
        return;
    }
    if ($method === 'PUT') {
        ws_media_upload($pdo, $handle);
        return;
    }
    ws_out(405, ['error' => 'Nur GET oder PUT erlaubt']);
    return;
}

ws_out(404, ['error' => 'Unbekannter Endpunkt: /' . ltrim($route, '/')]);