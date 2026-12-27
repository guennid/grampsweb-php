<?php
/**
 * WebSync-API — kompatibel zum Gramps-Plugin "Gramps WebSync"
 * (https://github.com/gramps-project/gramps-webapi).
 *
 * Das Plugin (grampswebsync) synchronisiert einen lokalen Gramps-Baum mit
 * diesem Server. Endpunkte (Basis-URL: .../grampsweb-php/api):
 *
 *   POST /token/                     {"username","password"} -> {"access_token"}
 *   GET  /metadata/                  Server-/Sprachinformationen
 *   GET  /exporters/gramps/file      kompletter Gramps-XML-Export (gzip)
 *   GET  /media/?filemissing=1       Medienliste (JSON-Array mit gramps_id+handle)
 *   GET  /media/{handle}/file        Mediendatei herunterladen (Token per ?jwt=)
 *   PUT  /media/{handle}/file        Mediendatei hochladen (roh; 409 = existiert)
 *   POST /transactions/?force=1      Gramps-JSON-Änderungen anwenden
 *
 * Authentifizierung: HTTP-Header "Authorization: Bearer <token>" oder
 * Query-Parameter "jwt=<token>" (das Plugin braucht beides).
 *
 * Handle-Konvention: wie im Export handle = "_" + gramps_id. vom Plugin
 * selbst vergebene Handles (z. B. "O1abc..") werden in der Tabelle
 * sync_handles mitgeschrieben, damit Medien danach noch auffindbar sind.
 *
 * Wichtig fuer die Transaktions-Verarbeitung: Der bestehende Importer
 * ersetzt Objekte per "DELETE + INSERT" (neue auto-increment-IDs!).
 * Damit Verweise unveraenderter Objekte nicht kaputtgehen, laeuft der
 * Import mit FOREIGN_KEY_CHECKS=0 und ws_reconcile() repariert danach
 * alle Fremdtoeschluessel (alt -> neu) bzw. emuliert Kaskade/SET NULL.
 */

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/gramps_import.php';
require_once __DIR__ . '/xml_export.php';

/** Gueltigkeit eines Sync-Tokens in Sekunden (gleitend) */
const WS_TOKEN_TTL = 2592000; // 30 Tage

/* ================================================================== */
/*  Allgemeines                                                        */
/* ================================================================== */

/** JSON-Antwort senden und beenden */
function ws_out(int $status, array $payload): void
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

/** Request-Body als JSON-Array lesen; null bei Ungueltigem */
function ws_json_body(): ?array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

/** XML- escapen */
function ws_x($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

/* ================================================================== */
/*  JWT (das Gramps-WebSync-Plugin dekodiert seine Tokens selbst)      */
/* ================================================================== */

/**
 * Geheimnis fuer JWT-Signaturen.
 *
 * Wird beim ersten Bedarf erzeugt und in includes/websync_jwt.key abgelegt.
 * Das Plugin prueft die Signatur nicht (es dekodiert nur die Payload);
 * die eigentliche Anmeldung erfolgt ueber den Token-Eintrag in sync_tokens.
 */
function ws_jwt_secret(): string
{
    static $secret = null;
    if ($secret !== null) {
        return $secret;
    }
    $file = __DIR__ . '/websync_jwt.key';
    if (is_file($file)) {
        $s = trim((string)file_get_contents($file));
        if ($s !== '') {
            $secret = $s;
            return $secret;
        }
    }
    $secret = bin2hex(random_bytes(32));
    @file_put_contents($file, $secret, LOCK_EX);
    return $secret;
}

/** base64-URL-Codierung ohne Padding */
function ws_b64u(string $bin): string
{
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

/** Minimal-JWT (HS256) erzeugen */
function ws_jwt(array $claims): string
{
    $header  = ws_b64u(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_UNESCAPED_SLASHES));
    $payload = ws_b64u(json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    $sig     = ws_b64u(hash_hmac('sha256', $header . '.' . $payload, ws_jwt_secret(), true));
    return $header . '.' . $payload . '.' . $sig;
}

/**
 * Berechtigungen einer Rolle als Claims fuer das Plugin.
 *
 * Das Plugin verlangt mindestens "ViewPrivate", um ueberhaupt syncen zu
 * koennen; Schreibrechte werden serverseitig zusaetzlich an der Rolle
 * geprueft (siehe ws_apply_transactions).
 */
function ws_permissions_for_role(string $role): array
{
    if ($role === 'admin') {
        return ['ViewPrivate', 'ModifyPrivate', 'ModifyShared', 'ModifyOwner',
            'DeletePrivate', 'DeleteShared', 'DeleteOwner'];
    }
    return ['ViewPrivate'];
}

/** Sync-Tabellen anlegen (idempotent) */
function ws_ensure_schema(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS sync_tokens (
            id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
            token       VARCHAR(512) NOT NULL,
            label       VARCHAR(100) NOT NULL DEFAULT \'\',
            kind        VARCHAR(16) NOT NULL DEFAULT \'access\',
            user_id     INT UNSIGNED NOT NULL,
            created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            expires_at  DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_token (token),
            KEY idx_user (user_id),
            CONSTRAINT fk_st_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
    // Migration fuer Bestands-Tabellen: JWTs sind laenger als 64 Zeichen;
    // id/label/kind werden fuer die Sync-Token-Endpunkte des Plugins benoetigt.
    $st = $pdo->prepare(
        'SELECT CHARACTER_MAXIMUM_LENGTH AS len
           FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'sync_tokens\'
            AND COLUMN_NAME = \'token\''
    );
    $st->execute();
    $row = $st->fetch();
    if ($row !== false && (int)$row['len'] < 512) {
        $pdo->exec(
            'ALTER TABLE sync_tokens
                DROP PRIMARY KEY,
                ADD COLUMN id INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST,
                ADD PRIMARY KEY (id),
                ADD UNIQUE KEY uq_token (token),
                MODIFY token VARCHAR(512) NOT NULL,
                ADD COLUMN label VARCHAR(100) NOT NULL DEFAULT \'\' AFTER token,
                ADD COLUMN kind VARCHAR(16) NOT NULL DEFAULT \'access\' AFTER label'
        );
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS sync_handles (
            handle      VARCHAR(64) NOT NULL,
            gramps_id   VARCHAR(20) NOT NULL,
            ref_type    VARCHAR(20) NOT NULL DEFAULT \'\',
            updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (handle),
            KEY idx_gid (gramps_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
}

/** Token aus Authorization-Header oder ?jwt= lesen */
function ws_bearer_token(): ?string
{
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (preg_match('/^Bearer\s+(\S+)/i', (string)$h, $m)) {
        return $m[1];
    }
    if (!empty($_GET['jwt']) && is_string($_GET['jwt'])) {
        return $_GET['jwt'];
    }
    return null;
}

/**
 * Angemeldeten Benutzer zum Token ermitteln (oder null).
 * Gueltige Tokens werden gleitend verlaengert.
 */
function ws_auth(PDO $pdo): ?array
{
    ws_ensure_schema($pdo);
    $tok = ws_bearer_token();
    if ($tok === null || $tok === '') {
        return null;
    }
    $st = $pdo->prepare(
        'SELECT u.id, u.username, u.display_name, u.role, u.lang, t.expires_at
           FROM sync_tokens t JOIN users u ON u.id = t.user_id
          WHERE t.token = ?'
    );
    $st->execute([$tok]);
    $u = $st->fetch();
    if ($u === false) {
        return null;
    }
    if (strtotime((string)$u['expires_at']) < time()) {
        return null; // abgelaufen
    }
    $pdo->prepare('UPDATE sync_tokens SET expires_at = ? WHERE token = ?')
        ->execute([date('Y-m-d H:i:s', time() + WS_TOKEN_TTL), $tok]);
    return $u;
}

/* ================================================================== */
/*  Endpunkt: POST /token/                                             */
/* ================================================================== */

function ws_token(PDO $pdo): void
{
    ws_ensure_schema($pdo);
    $data = ws_json_body();
    if ($data === null) {
        ws_out(400, ['error' => 'Ungueltige JSON-Daten']);
        return;
    }
    $username = trim((string)($data['username'] ?? ''));
    $password = (string)($data['password'] ?? '');
    if ($username === '' || $password === '') {
        ws_out(400, ['error' => 'Benutzername und Passwort erforderlich']);
        return;
    }
    $st = $pdo->prepare('SELECT id, password_hash FROM users WHERE username = ?');
    $st->execute([$username]);
    $u = $st->fetch();
    if ($u === false || !password_verify($password, (string)$u['password_hash'])) {
        ws_out(401, ['error' => 'Zugang verweigert']);
        return;
    }
    // JWT statt reinem Zufallswert: das Plugin (Gramps 6.0) dekodiert
    // "exp" und "permissions" direkt aus dem Token.
    $token = ws_jwt([
        'iss'         => 'grampsweb-php',
        'sub'         => (string)$u['id'],
        'username'    => $username,
        'iat'         => time(),
        'exp'         => time() + WS_TOKEN_TTL,
        'permissions' => ws_permissions_for_role((string)($u['role'] ?? 'guest')),
        'kind'        => 'access',
    ]);
    $pdo->prepare(
        'INSERT INTO sync_tokens (token, user_id, expires_at, kind) VALUES (?, ?, ?, \'access\')'
    )->execute([$token, (int)$u['id'], date('Y-m-d H:i:s', time() + WS_TOKEN_TTL)]);
    $pdo->exec('DELETE FROM sync_tokens WHERE expires_at < NOW()');
    ws_out(200, ['access_token' => $token, 'token_type' => 'Bearer']);
}

/* ================================================================== */
/*  Endpunkt: GET /metadata/                                           */
/* ================================================================== */

function ws_metadata(): void
{
    ws_out(200, [
        'locale' => ['lang' => 'de'],
        // Gramps-Web-API-Version: Das Plugin (Gramps 6.0) erwartet Major 3
        // und lehnt Server mit anderer Hauptversion beim Verbinden ab.
        'gramps_webapi' => ['version' => '3.0.0'],
        // Remote-Name des Baums (im Plugin-Dialog sichtbar).
        'database'      => ['name' => 'GrampsWeb-PHP'],
        // Das Plugin verlangt eine Task-Queue und sendet Transaktionen
        // mit background=1; ohne diese Angabe verweigert es die Verbindung.
        // Wir wenden Transaktionen synchron an und antworten mit 200 —
        // das Plugin ueberwacht dann einfach nicht (nur bei 202).
        'server'        => ['task_queue' => true, 'name' => 'GrampsWeb-PHP'],
        // Abwaertskompatabilitaet (aeltere Clients / eigene Tests):
        'gramps_version' => '5.2.2',
        'version'        => '1.0',
    ]);
}

/* ================================================================== */
/*  Endpunkt: GET /exporters/gramps/file                               */
/* ================================================================== */

function ws_export(PDO $pdo): void
{
    $xml = grampsweb_export_xml($pdo, true); // inkl. Medienobjekte
    if (!headers_sent()) {
        header('Content-Type: application/gzip');
        header('Content-Disposition: attachment; filename="grampsweb.gramps"');
    }
    echo gzencode($xml, 6);
}

/**
 * POST /exporters/gramps/file — Export "anstossen".
 *
 * Das Plugin (Gramps 6.0) erwartet eine JSON-Antwort mit "file_name"
 * (kein "task"-Schluessel!) und laedt die Datei danach von
 * GET /exporters/gramps/file/processed/{file_name}. Die Datei wird
 * zustandslos bei jedem Aufruf neu erzeugt; der Name ist deshalb
 * beliebig, dient aber der Protokollierung/Kennzeichnung.
 */
function ws_export_start(PDO $pdo): void
{
    $name = 'grampsweb-export-' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.gramps';
    ws_out(200, ['file_name' => $name]);
}

/* ================================================================== */
/*  Endpunkte: Sync-Tokens (Geraeteschluessel des Plugins)             */
/* ================================================================== */

/**
 * POST /users/-/access-tokens/sync/tokens/ — Sync-Token erstellen.
 *
 * Das Plugin legt fuer jeden Rechner, der sich mit Passwort anmeldet,
 * ein eigenes Sync-Token an und nutzt danach dieses statt des Passworts.
 * Bei 404 faellt das Plugin zurueck auf das Passwort (altes Verhalten).
 */
function ws_sync_token_create(PDO $pdo, array $user): void
{
    $data  = ws_json_body() ?? [];
    $label = mb_substr(trim((string)($data['label'] ?? '')), 0, 100);
    if ($label === '') {
        $label = 'Gramps Web Sync';
    }
    // Begrenzung wie bei Gramps Web API: max. 20 Sync-Tokens pro Benutzer.
    $st = $pdo->prepare(
        "SELECT COUNT(*) AS c FROM sync_tokens
          WHERE user_id = ? AND kind = 'sync' AND expires_at > NOW()"
    );
    $st->execute([(int)$user['id']]);
    if ((int)$st->fetch()['c'] >= 20) {
        ws_out(422, ['error' => 'Maximale Anzahl Sync-Tokens erreicht']);
        return;
    }
    $token = ws_jwt([
        'iss'      => 'grampsweb-php',
        'sub'      => (string)$user['id'],
        'username' => (string)$user['username'],
        'iat'      => time(),
        'exp'      => time() + WS_TOKEN_TTL,
        'label'    => $label,
        'kind'     => 'sync',
    ]);
    $pdo->prepare(
        'INSERT INTO sync_tokens (token, label, kind, user_id, expires_at)
         VALUES (?, ?, \'sync\', ?, ?)'
    )->execute([$token, $label, (int)$user['id'], date('Y-m-d H:i:s', time() + WS_TOKEN_TTL)]);
    ws_out(201, ['id' => (int)$pdo->lastInsertId(), 'token' => $token, 'label' => $label]);
}

/**
 * DELETE /users/-/access-tokens/sync/tokens/{id}/ — Sync-Token widerrufen.
 *
 * Das Plugin raeumt alte Tokens des eigenen Geraetes auf.
 */
function ws_sync_token_revoke(PDO $pdo, array $user, string $id): void
{
    if (!ctype_digit($id)) {
        ws_out(400, ['error' => 'Ungueltige Token-ID']);
        return;
    }
    $st = $pdo->prepare(
        "DELETE FROM sync_tokens WHERE id = ? AND user_id = ? AND kind = 'sync'"
    );
    $st->execute([(int)$id, (int)$user['id']]);
    if ($st->rowCount() === 0) {
        ws_out(404, ['error' => 'Token nicht gefunden']);
        return;
    }
    ws_out(200, ['ok' => true]);
}

/**
 * POST /token/sync/ — Sync-Token gegen Access-Token tauschen.
 *
 * Ohne Passwort-Anmeldung: Das Plugin sendet das gespeicherte
 * Geraete-Token zurueck und bekommt einen frischen JWT.
 */
function ws_token_sync(PDO $pdo): void
{
    ws_ensure_schema($pdo);
    $data = ws_json_body();
    $tok  = trim((string)($data['token'] ?? ''));
    if ($tok === '') {
        ws_out(400, ['error' => 'Sync-Token fehlt']);
        return;
    }
    $st = $pdo->prepare(
        'SELECT t.user_id, t.expires_at, u.id AS uid, u.username, u.display_name, u.role
           FROM sync_tokens t JOIN users u ON u.id = t.user_id
          WHERE t.token = ? AND t.kind = \'sync\''
    );
    $st->execute([$tok]);
    $row = $st->fetch();
    if ($row === false || strtotime((string)$row['expires_at']) < time()) {
        ws_out(401, ['error' => 'Sync-Token ungueltig oder abgelaufen']);
        return;
    }
    $access = ws_jwt([
        'iss'         => 'grampsweb-php',
        'sub'         => (string)$row['uid'],
        'username'    => (string)$row['username'],
        'iat'         => time(),
        'exp'         => time() + WS_TOKEN_TTL,
        'permissions' => ws_permissions_for_role((string)$row['role']),
        'kind'        => 'access',
    ]);
    $pdo->prepare(
        'INSERT INTO sync_tokens (token, user_id, expires_at, kind) VALUES (?, ?, ?, \'access\')'
    )->execute([$access, (int)$row['uid'], date('Y-m-d H:i:s', time() + WS_TOKEN_TTL)]);
    ws_out(200, ['access_token' => $access, 'token_type' => 'Bearer']);
}

/* ================================================================== */
/*  Endpunkte: /media/                                                 */
/* ================================================================== */

/** Medium zu einem Handle finden ("_gid" oder in sync_handles aufgezeichnet) */
function ws_media_resolve(PDO $pdo, string $handle): ?array
{
    $gid = ltrim($handle, '_');
    if ($gid !== '' && preg_match('/^[A-Za-z0-9_.\-]+$/', $gid)) {
        $st = $pdo->prepare('SELECT * FROM media WHERE gramps_id = ?');
        $st->execute([$gid]);
        $m = $st->fetch();
        if ($m !== false) {
            return $m;
        }
    }
    // Fallback: beim letzten Sync aufgezeichneter Handle
    $st = $pdo->prepare('SELECT gramps_id FROM sync_handles WHERE handle = ?');
    $st->execute([$handle]);
    $gid2 = $st->fetchColumn();
    if ($gid2 !== false) {
        $st = $pdo->prepare('SELECT * FROM media WHERE gramps_id = ?');
        $st->execute([$gid2]);
        $m = $st->fetch();
        if ($m !== false) {
            return $m;
        }
    }
    return null;
}

/** GET /media/?filemissing=1 — Liste aller (fehlenden) Medien */
function ws_media_list(PDO $pdo): void
{
    $onlyMissing = isset($_GET['filemissing']);
    $out = [];
    foreach ($pdo->query('SELECT * FROM media ORDER BY id') as $m) {
        if ($onlyMissing && media_file_exists($m)) {
            continue;
        }
        $out[] = [
            'gramps_id' => $m['gramps_id'],
            'handle'    => '_' . $m['gramps_id'],
            'checksum'  => $m['checksum'],
            'file_name' => $m['file_name'],
            'mime'      => $m['mime_type'],
            'desc'      => $m['description'] ?? $m['title'],
            'path'      => $m['file_name'],
        ];
    }
    ws_out(200, $out);
}

/** GET /media/{handle}/file — Datei herunterladen */
function ws_media_download(PDO $pdo, string $handle): void
{
    $m = ws_media_resolve($pdo, $handle);
    if ($m === null) {
        ws_out(404, ['error' => 'Medium nicht gefunden']);
        return;
    }
    if (!media_file_exists($m)) {
        ws_out(404, ['error' => 'Datei fehlt auf dem Server']);
        return;
    }
    $path = media_dir() . '/' . $m['file_name'];
    if (!headers_sent()) {
        header('Content-Type: ' . ($m['mime_type'] !== '' && $m['mime_type'] !== null
            ? $m['mime_type'] : 'application/octet-stream'));
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: inline; filename="' . rawurlencode((string)$m['file_name']) . '"');
    }
    readfile($path);
}

/** PUT /media/{handle}/file — Datei hochladen (roher Body) */
function ws_media_upload(PDO $pdo, string $handle): void
{
    $m = ws_media_resolve($pdo, $handle);
    if ($m === null) {
        ws_out(404, ['error' => 'Medium nicht gefunden']);
        return;
    }
    $bytes = file_get_contents('php://input');
    if ($bytes === false || $bytes === '') {
        ws_out(400, ['error' => 'Leerer Upload']);
        return;
    }
    $allowOverwrite = isset($_GET['uploadmissing']);
    if (media_file_exists($m) && !$allowOverwrite) {
        ws_out(409, ['error' => 'Datei existiert bereits']);
        return;
    }
    // Dateinamen bestimmen: vorhandener Eintrag, sonst aus gramps_id ableiten
    $name = trim((string)$m['file_name']);
    if ($name === '') {
        $ext = ws_ext_from_mime((string)$m['mime_type']);
        $name = $m['gramps_id'] . ($ext !== '' ? '.' . $ext : '');
    }
    $name = basename($name);
    $dir  = media_dir();
    $path = $dir . '/' . $name;
    // Kollisionsvermeidung (nur wenn die Datei bereits einem anderen Medium gehoert)
    if (file_exists($path)) {
        $st = $pdo->prepare('SELECT id FROM media WHERE file_name = ? AND id <> ?');
        $st->execute([$name, (int)$m['id']]);
        if ($st->fetch() !== false) {
            $info = pathinfo($name);
            $base = $info['filename'] ?? $name;
            $ext  = isset($info['extension']) ? '.' . $info['extension'] : '';
            $n = 2;
            while (file_exists($dir . '/' . $base . '-' . $n . $ext)) {
                $n++;
            }
            $name = $base . '-' . $n . $ext;
            $path = $dir . '/' . $name;
        }
    }
    if (file_put_contents($path, $bytes) === false) {
        ws_out(500, ['error' => 'Datei konnte nicht geschrieben werden']);
        return;
    }
    $st = $pdo->prepare(
        'UPDATE media SET file_name = ?, checksum = ?,
                mime_type = COALESCE(NULLIF(mime_type, \'\'), ?),
                updated_at = NOW()
          WHERE id = ?'
    );
    $st->execute([
        $name,
        md5($bytes),
        (string)$m['mime_type'] !== '' ? (string)$m['mime_type'] : ws_mime_from_bytes($bytes),
        (int)$m['id'],
    ]);
    ws_out(200, ['ok' => true, 'file_name' => $name]);
}

/** Endung aus MIME-Typ (fuer Dateinamen bei Uploads) */
function ws_ext_from_mime(string $mime): string
{
    static $map = null;
    if ($map === null) {
        $map = array_flip(media_allowed_types());
    }
    return $map[$mime] ?? '';
}

/** MIME-Typ aus Datei-Bytes raten (fuer Uploads ohne Angabe) */
function ws_mime_from_bytes(string $bytes): ?string
{
    $fi = new finfo(FILEINFO_MIME_TYPE);
    $mime = $fi ? $fi->buffer($bytes) : false;
    return is_string($mime) && $mime !== '' ? $mime : null;
}

/* ================================================================== */
/*  Endpunkt: POST /transactions/                                      */
/* ================================================================== */

function ws_transactions(PDO $pdo, array $user): void
{
    $data = ws_json_body();
    if ($data === null) {
        ws_out(400, ['error' => 'Ungueltige JSON-Daten']);
        return;
    }
    // Das Plugin schickt ein Array von Transaktionsobjekten.
    $items = array_is_list($data) ? $data : (isset($data['transactions']) && is_array($data['transactions'])
        ? $data['transactions'] : null);
    if ($items === null) {
        ws_out(400, ['error' => 'Erwartet wurde ein JSON-Array von Transaktionen']);
        return;
    }
    $result = ws_apply_transactions($pdo, $items, $user);
    if (($result['error'] ?? '') === 'forbidden') {
        ws_out(403, ['error' => 'Dieser Benutzer darf keine Daten aendern']);
        return;
    }
    ws_out(200, $result);
}

/**
 * Transaktionen anwenden.
 *
 * @param array $items Liste von {type: add|update|delete, _class, handle, old, new}
 * @param array $user  Angemeldeter Benutzer (Rollenpruefung)
 */
function ws_apply_transactions(PDO $pdo, array $items, array $user): array
{
    if (!in_array((string)$user['role'], ['admin', 'editor'], true)) {
        return ['error' => 'forbidden'];
    }

    $map = ws_class_map();
    $errors = [];

    // --- ID-Schnappschuss vor der Aenderung -------------------------
    $oldIds = [];
    foreach ($map as $info) {
        foreach ($pdo->query('SELECT gramps_id, id FROM `' . $info['table'] . '`') as $r) {
            $oldIds[$info['table']][$r['gramps_id']] = (int)$r['id'];
        }
    }

    // --- Ereignisse aus dem Batch vorab erfassen (fuer Familien-Heirat) --
    $batchEvents = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $class = ws_normalize_class((string)($item['_class'] ?? ''));
        if ($class !== 'event' || ($item['type'] ?? '') === 'delete') {
            continue;
        }
        $obj = $item['new'] ?? $item['old'] ?? null;
        if (!is_array($obj)) {
            continue;
        }
        [$gid] = ws_ids($obj);
        if ($gid !== '') {
            $batchEvents[$gid] = [
                'type' => ws_event_type($obj),
                'date' => ws_date_text($obj['date'] ?? null),
            ];
        }
    }

    // --- Items sammeln ----------------------------------------------
    $buckets = [];        // Section-Name =>Xml[]
    $deletes = [];        // Tabelle => gramps_id[]
    $handlePairs = [];    // [handle, gramps_id, ref_type]

    foreach ($items as $i => $item) {
        if (!is_array($item)) {
            $errors[] = "Item $i: kein Objekt";
            continue;
        }
        $class = ws_normalize_class((string)($item['_class'] ?? ''));
        if (!isset($map[$class])) {
            $errors[] = "Item $i: unbekannte Klasse '" . (string)($item['_class'] ?? '') . "'";
            continue;
        }
        $info = $map[$class];
        $type = (string)($item['type'] ?? '');
        $obj  = $item['new'] ?? $item['old'] ?? null;
        if (!is_array($obj)) {
            // Ein Delete kann ohne Objektdaten kommen (der Client kennt dann
            // nur Handle/Gramps-ID) — dann die Angaben des Items selbst
            // verwenden, statt das Item als Fehler zu behandeln.
            $obj = [];
            if ($type === 'delete') {
                $h = trim((string)($item['handle'] ?? ''));
                $g = trim((string)($item['gramps_id'] ?? ''));
                if ($h !== '' || $g !== '') {
                    $obj = ['handle' => $h, 'gramps_id' => $g];
                }
            }
        }
        if (!is_array($obj)) {
            $errors[] = "Item $i: keine Objektdaten";
            continue;
        }
        $handle = trim((string)($obj['handle'] ?? $item['handle'] ?? ''));
        [$gid] = ws_ids($obj);
        if ($gid === '' && $handle !== '') {
            $gid = ltrim($handle, '_');
        }
        if ($gid === '') {
            $gid = trim((string)($item['gramps_id'] ?? ''));
        }
        if ($gid === '') {
            $errors[] = "Item $i: weder gramps_id noch Handle";
            continue;
        }
        if ($handle === '') {
            $handle = '_' . $gid;
        }
        $handlePairs[] = [$handle, $gid, $info['ref']];

        if ($type === 'delete') {
            $deletes[$info['table']][] = $gid;
            continue;
        }
        if ($type !== 'add' && $type !== 'update') {
            $errors[] = "Item $i: unbekannter Typ '$type'";
            continue;
        }
        $xml = ws_to_xml($class, $obj, $pdo, $batchEvents);
        if ($xml === null) {
            $errors[] = "Item $i (" . $class . ' ' . $gid . '): konnte nicht konvertiert werden';
            continue;
        }
        $buckets[$info['section']][] = $xml;
    }

    if (empty($buckets) && empty($deletes) && empty($handlePairs)) {
        return ['ok' => true, 'applied' => 0, 'errors' => []];
    }

    // --- Temporaere XML-Datei schreiben ------------------------------
    $tmp = tempnam(sys_get_temp_dir(), 'wsync') . '.xml';
    $f = fopen($tmp, 'w');
    if ($f === false) {
        return ['error' => 'Temporaere Datei konnte nicht angelegt werden'];
    }
    fwrite($f, "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n");
    fwrite($f, "<database xmlns=\"http://gramps-project.org/xml/1.7.1/\">\n");
    fwrite($f, "<header><created date=\"" . date('c') . "\" version=\"GrampsWeb-PHP-Sync\"/><creator>GrampsWeb-PHP-Sync</creator></header>\n");
    $sectionOrder = ['places', 'events', 'repositories', 'sources', 'citations',
                     'notes', 'objects', 'tags', 'people', 'families'];
    foreach ($sectionOrder as $sec) {
        if (empty($buckets[$sec])) {
            continue;
        }
        fwrite($f, '<' . $sec . ">\n");
        fwrite($f, implode("\n", $buckets[$sec]) . "\n");
        fwrite($f, '</' . $sec . ">\n");
    }
    fwrite($f, "</database>\n");
    fclose($f);

    // --- Import mit reparierter Referenzpflege ------------------------
    $log = [];

    // Schema + Handle-Map VOR der Transaktion vorbereiten: ensureSchema
    // führt DDL aus (CREATE TABLE IF NOT EXISTS, ALTER TABLE) und DDL
    // loest in MySQL/MariaDB ein implizites Commit aus — innerhalb der
    // Transaktion wuerde das den gesamten Sync-Block unwiederufbar
    // machen (und am Ende einen Commit-Fehler provozieren).
    $importer = null;
    if (!empty($buckets)) {
        try {
            $importer = new GrampsImporter($pdo, true, $log);
            $importer->ensureSchema();
            $importer->primeExistingHandles();
        } catch (Throwable $t) {
            return ['error' => 'Sync-Vorbereitung fehlgeschlagen: ' . $t->getMessage()];
        }
    }

    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $pdo->beginTransaction();

        // Loeschungen zuerst (mit FK-Checks aus, damit Referenzen fuer
        // ws_reconcile erhalten bleiben und sauber nachgebildet werden)
        foreach ($deletes as $table => $gids) {
            $in = implode(',', array_fill(0, count($gids), '?'));
            $pdo->prepare('DELETE FROM `' . $table . '` WHERE gramps_id IN (' . $in . ')')
                ->execute($gids);
        }

        if ($importer !== null) {
            $importer->run($tmp, false, false); // Schema ist schon sichergestellt
        }

        ws_reconcile($pdo, $oldIds, $deletes);

        // Gesehene Handles aufzeichnen (fuer Medien-Zuordnung beim naechsten Sync)
        if (!empty($handlePairs)) {
            $st = $pdo->prepare(
                'INSERT INTO sync_handles (handle, gramps_id, ref_type) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE gramps_id = VALUES(gramps_id), ref_type = VALUES(ref_type)'
            );
            foreach ($handlePairs as [$h, $g, $t]) {
                $st->execute([$h, $g, $t]);
            }
        }

        $pdo->commit();
    } catch (Throwable $t) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['error' => 'Sync fehlgeschlagen: ' . $t->getMessage()];
    } finally {
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        @unlink($tmp);
    }

    $applied = array_sum(array_map('count', $buckets)) + array_sum(array_map('count', $deletes));
    $importErrors = $log['errors'] ?? [];
    return [
        'ok'      => true,
        'applied' => $applied,
        'errors'  => array_merge($errors, is_array($importErrors) ? $importErrors : []),
    ];
}

/* ================================================================== */
/*  Referenz-Reparatur nach dem Import                                 */
/* ================================================================== */

/**
 * Da der Importer Objekte per DELETE+INSERT ersetzt (neue IDs) und der
 * Import mit FOREIGN_KEY_CHECKS=0 laeuft, muessen alle Verweise nachgezogen
 * werden:
 *   - geaenderte Objekte:  alt -> neu  (Einfachspalten UPDATE,
 *                          Verknuepfungstabellen INSERT IGNORE + DELETE)
 *   - geloeschte Objekte:  Kaskade (zeilen loeschen) bzw. SET NULL
 */
function ws_reconcile(PDO $pdo, array $oldIds, array $deleted): void
{
    // --- neue IDs snapshots -----------------------------------------
    $newIds = [];
    foreach (array_keys($oldIds) as $t) {
        foreach ($pdo->query('SELECT gramps_id, id FROM `' . $t . '`') as $r) {
            $newIds[$t][$r['gramps_id']] = (int)$r['id'];
        }
    }

    // Einfach-Fremdtoechter: [Quelltabelle, Zieltabelle, Spalte]
    $plainFks = [
        ['people', 'families', 'husband_id'],
        ['people', 'families', 'wife_id'],
        ['people', 'citations', 'person_id'],
        ['people', 'notes', 'person_id'],
        ['people', 'media', 'person_id'],
        ['events', 'citations', 'event_id'],
        ['places', 'events', 'place_id'],
        ['places', 'places', 'parent_id'],
        ['sources', 'citations', 'source_id'],
        ['media', 'citations', 'media_id'],
        ['repositories', 'sources', 'repository_id'],
    ];

    // Verknuepfungstabellen pro Quelltabelle:
    // [Tabelle, Spalte A, Spalte B oder null, extra-Spalten fuer INSERT IGNORE]
    $junctions = [
        'people' => [
            ['person_names', 'person_id', null, ''],
            ['family_children', 'child_id', null, 'family_id'],
            ['event_participants', 'person_id', null, 'event_id,role'],
            ['person_citations', 'person_id', null, ''],
            ['person_associations', 'person_id', 'other_id', 'assoc_type'],
        ],
        'families' => [
            ['family_children', 'family_id', null, 'child_id'],
        ],
        'events' => [
            ['event_participants', 'event_id', null, 'person_id,role'],
            ['event_citations', 'event_id', null, 'citation_id'],
        ],
        'citations' => [
            ['person_citations', 'citation_id', null, ''],
            ['event_citations', 'citation_id', null, ''],
        ],
        'notes' => [
            ['note_links', 'note_id', null, 'ref_type,ref_id'],
        ],
        'tags' => [
            ['tag_links', 'tag_id', null, 'ref_type,ref_id'],
        ],
        'places' => [
            ['place_alt_names', 'place_id', null, ''],
        ],
    ];

    // Generische Verknuepfungstabellen (ref_type, ref_id zeigen aufs Objekt)
    $linkTables = ['note_links', 'tag_links', 'attributes', 'urls'];
    $refTypes = [
        'people' => 'person', 'families' => 'family', 'events' => 'event',
        'places' => 'place', 'citations' => 'citation', 'sources' => 'source',
        'repositories' => 'repository', 'notes' => 'note', 'media' => 'media',
        'tags' => 'tag',
    ];

    // --- 1) geaenderte Objekte: Referenzen alt -> neu ----------------
    foreach ($oldIds as $t => $olds) {
        // Einfachspalten
        foreach ($plainFks as [$src, $dst, $col]) {
            if ($src !== $t) {
                continue;
            }
            foreach ($olds as $gid => $oldId) {
                $newId = $newIds[$t][$gid] ?? null;
                if ($newId === null || $newId === $oldId) {
                    continue;
                }
                $pdo->prepare("UPDATE `$dst` SET `$col` = ? WHERE `$col` = ?")
                    ->execute([$newId, $oldId]);
            }
        }
        // Verknuepfungstabellen
        foreach ($junctions[$t] ?? [] as [$jt, $colA, $colB]) {
            foreach ($olds as $gid => $oldId) {
                $newId = $newIds[$t][$gid] ?? null;
                if ($newId === null || $newId === $oldId) {
                    continue;
                }
                if (in_array($jt, ['person_names', 'place_alt_names'], true)) {
                    // Der Import hat diese Zeilen fuer die neue ID bereits neu
                    // angelegt — Altzeilen sind Verwaiste und werden geloescht.
                    $pdo->prepare("DELETE FROM `$jt` WHERE `$colA` = ?")->execute([$oldId]);
                    continue;
                }
                // Zeilen mit neuer ID duplizieren (INSERT IGNORE faengt Kollisionen
                // mit Zeilen, die Durchlauf 2 schon angelegt hat), dann Altzeilen loeschen
                if ($colB === null) {
                    $all = ws_junction_columns($pdo, $jt);
                    $sel = [];
                    foreach ($all as $c) {
                        $sel[] = $c === $colA ? '?' : "`$c`";
                    }
                    $pdo->prepare(
                        "INSERT IGNORE INTO `$jt` (" . implode(', ', $all) . ') SELECT '
                        . implode(', ', $sel) . " FROM `$jt` WHERE `$colA` = ?"
                    )->execute([$newId, $oldId]);
                } else {
                    // Zwei Spalten koennen die Quelltabelle zeigen (z. B. Assoziationen):
                    // beide Spalten einzeln per CASE ummappen
                    $all   = ws_junction_columns($pdo, $jt);
                    $sel   = [];
                    $binds = [];
                    foreach ($all as $c) {
                        if ($c === $colA || $c === $colB) {
                            $sel[]   = "CASE WHEN `$c` = ? THEN ? ELSE `$c` END";
                            $binds[] = $oldId;
                            $binds[] = $newId;
                        } else {
                            $sel[] = "`$c`";
                        }
                    }
                    $binds[] = $oldId;
                    $binds[] = $oldId;
                    $pdo->prepare(
                        "INSERT IGNORE INTO `$jt` (" . implode(', ', $all) . ') SELECT '
                        . implode(', ', $sel) . " FROM `$jt` WHERE `$colA` = ? OR `$colB` = ?"
                    )->execute($binds);
                }
                $pdo->prepare("DELETE FROM `$jt` WHERE `$colA` = ?")->execute([$oldId]);
                if ($colB !== null) {
                    $pdo->prepare("DELETE FROM `$jt` WHERE `$colB` = ?")->execute([$oldId]);
                }
            }
        }
        // Generische Verknuepfungstabellen (Objekt selbst ist referenziert)
        $rt = $refTypes[$t] ?? null;
        if ($rt !== null) {
            foreach ($olds as $gid => $oldId) {
                if (!isset($newIds[$t][$gid])) {
                    continue; // geloescht — wird unten behandelt
                }
                foreach ($linkTables as $lt) {
                    $pdo->prepare("DELETE FROM `$lt` WHERE ref_type = ? AND ref_id = ?")
                        ->execute([$rt, $oldId]);
                }
            }
        }
    }

    // --- 2) geloeschte Objekte: Kaskade / SET NULL nachbilden --------
    foreach ($deleted as $t => $gids) {
        if (empty($gids)) {
            continue;
        }
        // Wichtig: Die Zeilen sind schon geloescht — die numerischen IDs
        // stammen aus dem Snapshot $oldIds (vor den Loeschungen).
        $ids = [];
        foreach ($gids as $gid) {
            if (isset($oldIds[$t][$gid])) {
                $ids[] = $oldIds[$t][$gid];
            }
        }
        if (empty($ids)) {
            continue;
        }
        $gids = $ids; // ab hier: numerische IDs
        $in = implode(',', array_fill(0, count($gids), '?'));
        // Einfachspalten auf NULL
        foreach ($plainFks as [$src, $dst, $col]) {
            if ($src !== $t) {
                continue;
            }
            $pdo->prepare("UPDATE `$dst` SET `$col` = NULL WHERE `$col` IN ($in)")
                ->execute($gids);
        }
        // Verknuepfungstabellen: Zeilen loeschen (wie ON DELETE CASCADE)
        foreach ($junctions[$t] ?? [] as [$jt, $colA, $colB]) {
            $pdo->prepare("DELETE FROM `$jt` WHERE `$colA` IN ($in)")->execute($gids);
            if ($colB !== null) {
                $pdo->prepare("DELETE FROM `$jt` WHERE `$colB` IN ($in)")->execute($gids);
            }
        }
        // Generische Verknuepfungen (purgeObject lief hier nicht)
        $rt = $refTypes[$t] ?? null;
        if ($rt !== null) {
            foreach ($linkTables as $lt) {
                $pdo->prepare("DELETE FROM `$lt` WHERE ref_type = ? AND ref_id IN ($in)")
                    ->execute(array_merge([$rt], $gids));
            }
        }
    }
}

/** Spaltennamen einer Tabelle (fuer INSERT-SELECT-Reparatur) */
function ws_junction_columns(PDO $pdo, string $table): array
{
    static $cache = [];
    if (!isset($cache[$table])) {
        $cache[$table] = array_map(
            'strval',
            $pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN)
        );
    }
    return $cache[$table];
}

/* ================================================================== */
/*  JSON -> Gramps-XML Konvertierung                                   */
/* ================================================================== */

/** Klasse-Name normalisieren (Alias -> kanonisch) */
function ws_normalize_class(string $class): string
{
    $class = strtolower(trim($class));
    return match ($class) {
        'placeobj'  => 'place',
        'media', 'mediaobject' => 'object',
        default     => $class,
    };
}

/**
 * Klasse => [interne Tabelle, XML-Section, Objekt-Element, interner ref_type]
 * (ref_type wie in gramps_import.php: 'place' fuer places, 'media' fuer media)
 */
function ws_class_map(): array
{
    return [
        'person'     => ['table' => 'people',       'section' => 'people',       'element' => 'person',     'ref' => 'person'],
        'family'     => ['table' => 'families',     'section' => 'families',     'element' => 'family',     'ref' => 'family'],
        'event'      => ['table' => 'events',       'section' => 'events',       'element' => 'event',      'ref' => 'event'],
        'place'      => ['table' => 'places',       'section' => 'places',       'element' => 'placeobj',   'ref' => 'place'],
        'citation'   => ['table' => 'citations',    'section' => 'citations',    'element' => 'citation',   'ref' => 'citation'],
        'source'     => ['table' => 'sources',      'section' => 'sources',      'element' => 'source',     'ref' => 'source'],
        'repository' => ['table' => 'repositories', 'section' => 'repositories', 'element' => 'repository', 'ref' => 'repository'],
        'note'       => ['table' => 'notes',        'section' => 'notes',        'element' => 'note',       'ref' => 'note'],
        'object'     => ['table' => 'media',        'section' => 'objects',      'element' => 'object',     'ref' => 'media'],
        'tag'        => ['table' => 'tags',         'section' => 'tags',         'element' => 'tag',        'ref' => 'tag'],
    ];
}

/** [gramps_id, handle, change] aus einem JSON-Objekt holen */
function ws_ids(array $o): array
{
    $gid    = trim((string)($o['gramps_id'] ?? ''));
    $handle = trim((string)($o['handle'] ?? ''));
    if ($gid === '' && $handle !== '') {
        $gid = ltrim($handle, '_');
    }
    if ($gid === '') {
        return ['', '', 0];
    }
    if ($handle === '') {
        $handle = '_' . $gid;
    }
    return [$gid, $handle, (int)($o['change'] ?? 0)];
}

/** GrampsType (dict|int|string) -> Anzeigetext */
function ws_gtype($v): string
{
    if (is_string($v)) {
        return trim($v);
    }
    if (is_array($v)) {
        foreach (['string', 'value'] as $k) {
            if (isset($v[$k]) && (is_string($v[$k]) || is_numeric($v[$k]))) {
                return trim((string)$v[$k]);
            }
        }
        return '';
    }
    if (is_int($v)) {
        return (string)$v;
    }
    return '';
}

/** Nachnamen aus primary_name/alternate_names (mehrere Schema-Varianten) */
function ws_surname(array $n): string
{
    if (isset($n['surname']) && is_string($n['surname'])) {
        return $n['surname'];
    }
    foreach ((array)($n['surname_list'] ?? []) as $s) {
        if (is_string($s) && $s !== '') {
            return $s;
        }
        if (is_array($s)) {
            foreach (['surname', 'value', 'string'] as $k) {
                if (isset($s[$k]) && is_string($s[$k]) && $s[$k] !== '') {
                    return $s[$k];
                }
            }
        }
    }
    return '';
}

/** <name>-Element aus Gramps-Namen */
function ws_name_xml(array $n): string
{
    $type = ws_gtype($n['type'] ?? '');
    if ($type === '') {
        $type = 'Birth Name';
    }
    $L = [];
    $L[] = '    <name type="' . ws_x($type) . '">';
    $L[] = '      <first>' . ws_x($n['first_name'] ?? '') . '</first>';
    $L[] = '      <surname>' . ws_x(ws_surname($n)) . '</surname>';
    // prefix ist in Gramps 6 deprecated, kommt in alten Instanzen aber vor
    $prefix = '';
    if (isset($n['prefix']) && is_string($n['prefix'])) {
        $prefix = $n['prefix'];
    } elseif (isset($n['prefix_list'][0])) {
        $p = $n['prefix_list'][0];
        $prefix = is_string($p) ? $p : (string)($p['value'] ?? $p['string'] ?? '');
    }
    if ($prefix !== '') {
        $L[] = '      <prefix>' . ws_x($prefix) . '</prefix>';
    }
    if (!empty($n['suffix']) && is_string($n['suffix'])) {
        $L[] = '      <suffix>' . ws_x($n['suffix']) . '</suffix>';
    }
    if (!empty($n['famnick']) && is_string($n['famnick'])) {
        $L[] = '      <famnick>' . ws_x($n['famnick']) . '</famnick>';
    }
    if (!empty($n['patronymic']) && is_string($n['patronymic'])) {
        $L[] = '      <patronymic>' . ws_x($n['patronymic']) . '</patronymic>';
    }
    if (!empty($n['title']) && is_string($n['title'])) {
        $L[] = '      <title>' . ws_x($n['title']) . '</title>';
    }
    $L[] = '    </name>';
    return implode("\n", $L);
}

/** Handle-Liste aus ref-Listen (Strings oder ['ref' => ...]) */
function ws_reflist($list): array
{
    $out = [];
    foreach ((array)$list as $it) {
        if (is_string($it) && $it !== '') {
            $out[] = $it;
        } elseif (is_array($it) && !empty($it['ref']) && is_string($it['ref']) && $it['ref'] !== '') {
            $out[] = $it['ref'];
        }
    }
    return array_values(array_unique($out));
}

/** Simple <element hlink=".."/>-Zeilen fuer eine Handle-Liste */
function ws_refs(string $element, $list, string $extraAttr = ''): string
{
    $L = [];
    foreach (ws_reflist($list) as $h) {
        $L[] = '    <' . $element . ' hlink="' . ws_x($h) . '"' . $extraAttr . '/>';
    }
    return implode("\n", $L);
}

/** <attribute type value/>-Zeilen */
function ws_attributes_xml($list): string
{
    $L = [];
    foreach ((array)$list as $a) {
        if (!is_array($a)) {
            continue;
        }
        $type = ws_gtype($a['type'] ?? '');
        $val  = isset($a['value']) && (is_string($a['value']) || is_numeric($a['value']))
            ? (string)$a['value'] : '';
        if ($type === '' && $val === '') {
            continue;
        }
        $L[] = '    <attribute type="' . ws_x($type) . '" value="' . ws_x($val) . '"/>';
    }
    return implode("\n", $L);
}

/** <url href type description/>-Zeilen */
function ws_urls_xml($list): string
{
    $L = [];
    foreach ((array)$list as $u) {
        if (!is_array($u)) {
            continue;
        }
        $href = trim((string)($u['href'] ?? ''));
        if ($href === '') {
            continue;
        }
        $type = ws_gtype($u['type'] ?? '');
        $desc = isset($u['description']) && is_string($u['description']) ? $u['description']
              : (isset($u['desc']) && is_string($u['desc']) ? $u['desc'] : '');
        $extra = '';
        if ($type !== '') {
            $extra .= ' type="' . ws_x($type) . '"';
        }
        if ($desc !== '') {
            $extra .= ' description="' . ws_x($desc) . '"';
        }
        $L[] = '    <url href="' . ws_x($href) . '"' . $extra . '/>';
    }
    return implode("\n", $L);
}

/** Datum (Gramps-Date-JSON) als Anzeigetext; sonst aus dateval rekonstruiert */
function ws_date_text($d): string
{
    if (is_string($d)) {
        return trim($d);
    }
    if (!is_array($d)) {
        return '';
    }
    $dv   = is_array($d['dateval'] ?? null) ? $d['dateval'] : [];
    $mod  = (int)($d['modifier'] ?? 0);
    // 'text' bzw. 'string' — je nachdem, was der Client mitschickt
    $text = trim((string)($d['text'] ?? $d['string'] ?? ''));
    // Positionen im dateval: 0=Tag, 1=Monat, 2=Jahr; 4..6 = Range-Anfang
    $day = (int)($dv[0] ?? 0);
    $mon = (int)($dv[1] ?? 0);
    $yr  = (int)($dv[2] ?? 0);
    $mk = static function (int $d, int $m, int $y): string {
        if ($y <= 0) {
            return '';
        }
        if ($d > 0 && $m > 0) {
            return sprintf('%04d-%02d-%02d', $y, $m, $d);
        }
        if ($m > 0) {
            return sprintf('%04d-%02d', $y, $m);
        }
        return sprintf('%04d', $y);
    };
    if (($mod === 4 || $mod === 5) && count($dv) >= 7) { // RANGE / SPAN
        $s = $mk((int)$dv[4], (int)$dv[5], (int)$dv[6]);
        $e = $mk($day, $mon, $yr);
        if ($s !== '' && $e !== '') {
            return $s . ' – ' . $e;
        }
    }
    $val = $mk($day, $mon, $yr);
    if ($val !== '') {
        $prefix = match ($mod) {
            1 => 'vor ', 2 => 'nach ', 3 => 'ca. ',
            default => '',
        };
        return $prefix . $val;
    }
    return $text;
}

/** <dateval .../> oder <datespan .../> aus Gramps-Date-JSON */
function ws_dateval_xml($d): string
{
    if (is_string($d)) {
        $d = ['text' => $d];
    }
    if (!is_array($d)) {
        return '';
    }
    $dv   = is_array($d['dateval'] ?? null) ? $d['dateval'] : [];
    $mod  = (int)($d['modifier'] ?? 0);
    $qual = (int)($d['quality'] ?? 0);
    // 'text' bzw. 'string' — je nachdem, was der Client mitschickt
    $text = trim((string)($d['text'] ?? $d['string'] ?? ''));
    $day  = (int)($dv[0] ?? 0);
    $mon  = (int)($dv[1] ?? 0);
    $yr   = (int)($dv[2] ?? 0);
    $mk = static function (int $d, int $m, int $y): string {
        if ($y <= 0) {
            return '';
        }
        if ($d > 0 && $m > 0) {
            return sprintf('%04d-%02d-%02d', $y, $m, $d);
        }
        if ($m > 0) {
            return sprintf('%04d-%02d', $y, $m);
        }
        return sprintf('%04d', $y);
    };
    // Zeitraum (MOD_RANGE=4, MOD_SPAN=5): Anfang in den Positionen 4..6
    if (($mod === 4 || $mod === 5) && count($dv) >= 7) {
        $s = $mk((int)$dv[4], (int)$dv[5], (int)$dv[6]);
        $e = $mk($day, $mon, $yr);
        if ($s !== '' && $e !== '') {
            $raw = $s . ' – ' . $e;
            $attr = ($text !== '' && $text !== $raw) ? ' text="' . ws_x($text) . '"' : '';
            return '    <datespan start="' . ws_x($s) . '" stop="' . ws_x($e) . '"' . $attr . '/>';
        }
    }
    // Text-only-Datum (MOD_TEXTONLY=6)
    if ($mod === 6 || (empty($dv) && $text !== '')) {
        return $text !== '' ? '    <dateval val="' . ws_x($text) . '"/>' : '';
    }
    $val = $mk($day, $mon, $yr);
    if ($val === '') {
        return $text !== '' ? '    <dateval val="' . ws_x($text) . '"/>' : '';
    }
    $type = match ($mod) {
        1 => 'before', 2 => 'after', 3 => 'about',
        default => '',
    };
    if ($type === '' && ($qual & 1) !== 0) {
        $type = 'estimated'; // QUAL_ESTIMATED
    }
    // Lesbaren Originaltext als Attribut mitgeben (z. B. "12. Mai 1865"),
    // damit der Import ihn als Rohdatum uebernehmen kann.
    $attr = ($text !== '' && $text !== $val) ? ' text="' . ws_x($text) . '"' : '';
    if ($type !== '') {
        $attr .= ' type="' . $type . '"';
    }
    return '    <dateval val="' . ws_x($val) . '"' . $attr . '/>';
}

/** Beleg-Schwellenwert (Gramps confidence) als Ganzzahl */
function ws_confidence_xml($v): string
{
    if (is_int($v)) {
        return (string)$v;
    }
    if (is_numeric($v)) {
        return (string)(int)$v;
    }
    $s = strtolower(ws_gtype($v));
    return match (true) {
        str_contains($s, 'very low')   => '0',
        str_contains($s, 'low')        => '1',
        str_contains($s, 'very high')  => '4',
        str_contains($s, 'high')       => '3',
        default                        => '2', // normal
    };
}

/** Tag-Farbe (int oder String) als #rrggbb */
function ws_tag_color($v): string
{
    if (is_string($v) && $v !== '') {
        return $v;
    }
    if (is_int($v) && $v > 0) {
        return sprintf('#%06X', $v & 0xFFFFFF);
    }
    return '';
}

/** Ereignistyp aus event-JSON (type-Feld, sonst Attribut "Event Type") */
function ws_event_type(array $o): string
{
    $type = ws_gtype($o['type'] ?? '');
    if ($type !== '') {
        return $type;
    }
    foreach ((array)($o['attribute_list'] ?? []) as $a) {
        if (is_array($a) && ws_gtype($a['type'] ?? '') === 'Event Type') {
            $v = isset($a['value']) && (is_string($a['value']) || is_numeric($a['value']))
                ? trim((string)$a['value']) : '';
            if ($v !== '') {
                return $v;
            }
        }
    }
    return '';
}

/** StyledText (dict mit "string") oder String -> Text */
function ws_textval($v): string
{
    if (is_string($v)) {
        return $v;
    }
    if (is_array($v)) {
        return (string)($v['string'] ?? '');
    }
    return '';
}

/** JSON-Objekt -> Gramps-XML-Element; null wenn nicht konvertierbar */
function ws_to_xml(string $class, array $o, PDO $pdo, array $batchEvents): ?string
{
    return match ($class) {
        'person'     => ws_xml_person($o),
        'family'     => ws_xml_family($o, $pdo, $batchEvents),
        'event'      => ws_xml_event($o),
        'place'      => ws_xml_place($o),
        'citation'   => ws_xml_citation($o),
        'source'     => ws_xml_source($o),
        'repository' => ws_xml_repository($o),
        'note'       => ws_xml_note($o),
        'object'     => ws_xml_object($o),
        'tag'        => ws_xml_tag($o),
        default      => null,
    };
}

function ws_xml_person(array $o): ?string
{
    [$gid, $handle, $change] = ws_ids($o);
    if ($gid === '') {
        return null;
    }
    $L = [];
    $L[] = '  <person handle="' . ws_x($handle) . '" id="' . ws_x($gid) . '" change="' . $change . '">';
    // Geschlecht
    $g  = $o['gender'] ?? null;
    $gs = 'U';
    if (is_int($g)) {
        $gs = match ($g) { 1 => 'M', 2 => 'F', default => 'U' };
    } else {
        $s = strtoupper(ws_gtype($g));
        $gs = str_starts_with($s, 'M') ? 'M' : (str_starts_with($s, 'F') ? 'F' : 'U');
    }
    $L[] = '    <gender>' . $gs . '</gender>';
    if (isset($o['primary_name']) && is_array($o['primary_name'])) {
        $L[] = ws_name_xml($o['primary_name']);
    }
    foreach ((array)($o['alternate_names'] ?? []) as $n) {
        if (is_array($n)) {
            $L[] = ws_name_xml($n);
        }
    }
    foreach ((array)($o['event_ref_list'] ?? []) as $er) {
        if (!is_array($er) || trim((string)($er['ref'] ?? '')) === '') {
            continue;
        }
        $role = ws_gtype($er['role'] ?? '');
        $L[] = '    <eventref hlink="' . ws_x($er['ref']) . '"'
             . ($role !== '' ? ' role="' . ws_x($role) . '"' : '') . '/>';
    }
    $L[] = ws_refs('childof', $o['family_list'] ?? []);
    $L[] = ws_refs('parentin', $o['parent_family_list'] ?? []);
    foreach ((array)($o['person_ref_list'] ?? []) as $pr) {
        if (!is_array($pr) || trim((string)($pr['ref'] ?? '')) === '') {
            continue;
        }
        $rel = ws_gtype($pr['rel'] ?? '');
        $L[] = '    <assoc hlink="' . ws_x($pr['ref']) . '"'
             . ($rel !== '' ? ' type="' . ws_x($rel) . '"' : '') . '/>';
    }
    $L[] = ws_refs('citationref', $o['citation_list'] ?? []);
    $L[] = ws_refs('objref', $o['media_list'] ?? []);
    $L[] = ws_refs('noteref', $o['note_list'] ?? []);
    $L[] = ws_attributes_xml($o['attribute_list'] ?? []);
    $L[] = ws_urls_xml($o['urls'] ?? []);
    $L[] = ws_refs('tagref', $o['tag_list'] ?? []);
    $L[] = '  </person>';
    return implode("\n", array_filter($L, static fn($s) => $s !== ''));
}

function ws_xml_family(array $o, PDO $pdo, array $batchEvents): ?string
{
    [$gid, $handle, $change] = ws_ids($o);
    if ($gid === '') {
        return null;
    }
    $L = [];
    $L[] = '  <family handle="' . ws_x($handle) . '" id="' . ws_x($gid) . '" change="' . $change . '">';
    // Heirat: erstes Ereignis, das sich aufloesen laesst (Batch oder Datenbank)
    foreach ((array)($o['event_ref_list'] ?? []) as $er) {
        $h = is_array($er) ? trim((string)($er['ref'] ?? '')) : '';
        if ($h === '') {
            continue;
        }
        $evGid = ltrim($h, '_');
        if (isset($batchEvents[$evGid])) {
            $ev = $batchEvents[$evGid];
        } else {
            $st = $pdo->prepare('SELECT event_type, date_raw, date_val FROM events WHERE gramps_id = ?');
            $st->execute([$evGid]);
            $row = $st->fetch();
            $ev = $row !== false ? [
                'type' => (string)$row['event_type'],
                'date' => trim((string)(($row['date_raw'] ?? '') !== '' ? $row['date_raw'] : (string)($row['date_val'] ?? ''))),
            ] : null;
        }
        if ($ev !== null) {
            $L[] = '    <rel type="' . ws_x($ev['type']) . '"'
                 . ($ev['date'] !== '' ? ' date="' . ws_x($ev['date']) . '"' : '') . '/>';
            break;
        }
    }
    if (trim((string)($o['father_handle'] ?? '')) !== '') {
        $L[] = '    <father hlink="' . ws_x($o['father_handle']) . '"/>';
    }
    if (trim((string)($o['mother_handle'] ?? '')) !== '') {
        $L[] = '    <mother hlink="' . ws_x($o['mother_handle']) . '"/>';
    }
    $L[] = ws_refs('childref', $o['child_ref_list'] ?? []);
    $L[] = ws_refs('noteref', $o['note_list'] ?? []);
    $L[] = ws_attributes_xml($o['attribute_list'] ?? []);
    $L[] = ws_urls_xml($o['urls'] ?? []);
    $L[] = ws_refs('tagref', $o['tag_list'] ?? []);
    $L[] = '  </family>';
    return implode("\n", array_filter($L, static fn($s) => $s !== ''));
}

function ws_xml_event(array $o): ?string
{
    [$gid, $handle, $change] = ws_ids($o);
    if ($gid === '') {
        return null;
    }
    $L = [];
    $L[] = '  <event handle="' . ws_x($handle) . '" id="' . ws_x($gid) . '" change="' . $change . '">';
    $type = ws_event_type($o);
    if ($type !== '') {
        $L[] = '    <type>' . ws_x($type) . '</type>';
    }
    $L[] = ws_dateval_xml($o['date'] ?? null);
    $desc = ws_textval($o['description'] ?? '');
    if ($desc !== '') {
        $L[] = '    <description>' . ws_x($desc) . '</description>';
    }
    if (trim((string)($o['place'] ?? '')) !== '') {
        $L[] = '    <place hlink="' . ws_x($o['place']) . '"/>';
    }
    $L[] = ws_refs('citationref', $o['citation_list'] ?? []);
    $L[] = ws_refs('noteref', $o['note_list'] ?? []);
    $L[] = ws_attributes_xml($o['attribute_list'] ?? []);
    $L[] = ws_refs('tagref', $o['tag_list'] ?? []);
    $L[] = '  </event>';
    return implode("\n", array_filter($L, static fn($s) => $s !== ''));
}

function ws_xml_place(array $o): ?string
{
    [$gid, $handle, $change] = ws_ids($o);
    if ($gid === '') {
        return null;
    }
    $ptype = ws_gtype($o['place_type'] ?? '');
    $L = [];
    $L[] = '  <placeobj handle="' . ws_x($handle) . '" id="' . ws_x($gid) . '" change="' . $change . '"'
         . ($ptype !== '' ? ' type="' . ws_x($ptype) . '"' : '') . '>';
    $title = trim((string)($o['title'] ?? ''));
    $L[] = '    <pname value="' . ws_x($title) . '"/>';
    foreach ((array)($o['alt_names'] ?? []) as $an) {
        if (!is_array($an)) {
            continue;
        }
        $v = trim((string)($an['value'] ?? $an['name'] ?? $an['title'] ?? ''));
        if ($v === '') {
            continue;
        }
        $lang = trim((string)($an['lang'] ?? $an['date'] ?? ''));
        $L[] = '    <pname value="' . ws_x($v) . '"' . ($lang !== '' && !isset($an['date']) ? ' lang="' . ws_x($lang) . '"' : '') . '/>';
    }
    $lat = $o['lat'] ?? null;
    $lon = $o['long'] ?? null;
    if (is_numeric($lat) && is_numeric($lon)) {
        $L[] = '    <coord lat="' . ws_x($lat) . '" long="' . ws_x($lon) . '"/>';
    }
    $L[] = ws_refs('placeref', $o['placeref_list'] ?? []);
    $L[] = ws_refs('noteref', $o['note_list'] ?? []);
    $L[] = ws_urls_xml($o['urls'] ?? []);
    $L[] = ws_refs('tagref', $o['tag_list'] ?? []);
    $L[] = '  </placeobj>';
    return implode("\n", array_filter($L, static fn($s) => $s !== ''));
}

function ws_xml_citation(array $o): ?string
{
    [$gid, $handle, $change] = ws_ids($o);
    if ($gid === '') {
        return null;
    }
    $L = [];
    $L[] = '  <citation handle="' . ws_x($handle) . '" id="' . ws_x($gid) . '" change="' . $change . '">';
    $page = trim((string)($o['page'] ?? ''));
    if ($page !== '') {
        $L[] = '    <page>' . ws_x($page) . '</page>';
    }
    if (isset($o['confidence'])) {
        $L[] = '    <confidence>' . ws_confidence_xml($o['confidence']) . '</confidence>';
    }
    $L[] = ws_dateval_xml($o['date'] ?? null);
    if (trim((string)($o['source_handle'] ?? '')) !== '') {
        $L[] = '    <sourceref hlink="' . ws_x($o['source_handle']) . '"/>';
    }
    $L[] = ws_refs('objref', $o['media_list'] ?? []);
    $L[] = ws_refs('noteref', $o['note_list'] ?? []);
    $L[] = ws_attributes_xml($o['attribute_list'] ?? []);
    $L[] = ws_refs('tagref', $o['tag_list'] ?? []);
    $L[] = '  </citation>';
    return implode("\n", array_filter($L, static fn($s) => $s !== ''));
}

function ws_xml_source(array $o): ?string
{
    [$gid, $handle, $change] = ws_ids($o);
    if ($gid === '') {
        return null;
    }
    $L = [];
    $L[] = '  <source handle="' . ws_x($handle) . '" id="' . ws_x($gid) . '" change="' . $change . '">';
    $L[] = '    <stitle>' . ws_x($o['title'] ?? '') . '</stitle>';
    $L[] = '    <sauthor>' . ws_x($o['author'] ?? '') . '</sauthor>';
    $L[] = '    <spubinfo>' . ws_x($o['pubinfo'] ?? '') . '</spubinfo>';
    foreach ((array)($o['reporef_list'] ?? []) as $rr) {
        if (!is_array($rr) || trim((string)($rr['ref'] ?? '')) === '') {
            continue;
        }
        $call = trim((string)($rr['call_number'] ?? ''));
        $L[] = '    <reporef hlink="' . ws_x($rr['ref']) . '"'
             . ($call !== '' ? ' callno="' . ws_x($call) . '"' : '') . '/>';
    }
    $L[] = ws_refs('citationref', $o['citation_list'] ?? []);
    $L[] = ws_refs('noteref', $o['note_list'] ?? []);
    $L[] = ws_attributes_xml($o['attribute_list'] ?? []);
    $L[] = ws_refs('tagref', $o['tag_list'] ?? []);
    $L[] = '  </source>';
    return implode("\n", array_filter($L, static fn($s) => $s !== ''));
}

function ws_xml_repository(array $o): ?string
{
    [$gid, $handle, $change] = ws_ids($o);
    if ($gid === '') {
        return null;
    }
    $L = [];
    $L[] = '  <repository handle="' . ws_x($handle) . '" id="' . ws_x($gid) . '" change="' . $change . '">';
    $L[] = '    <rname>' . ws_x($o['name'] ?? '') . '</rname>';
    $type = ws_gtype($o['type'] ?? '');
    if ($type !== '') {
        $L[] = '    <type>' . ws_x($type) . '</type>';
    }
    $L[] = ws_refs('noteref', $o['note_list'] ?? []);
    $L[] = ws_urls_xml($o['urls'] ?? []);
    $L[] = ws_refs('tagref', $o['tag_list'] ?? []);
    $L[] = '  </repository>';
    return implode("\n", array_filter($L, static fn($s) => $s !== ''));
}

function ws_xml_note(array $o): ?string
{
    [$gid, $handle, $change] = ws_ids($o);
    if ($gid === '') {
        return null;
    }
    $L = [];
    $type = ws_gtype($o['type'] ?? '');
    $L[] = '  <note handle="' . ws_x($handle) . '" id="' . ws_x($gid) . '" change="' . $change . '"'
         . ($type !== '' ? ' type="' . ws_x($type) . '"' : '') . '>';
    $L[] = '    <text>' . ws_x(ws_textval($o['text'] ?? '')) . '</text>';
    $L[] = '  </note>';
    return implode("\n", $L);
}

function ws_xml_object(array $o): ?string
{
    [$gid, $handle, $change] = ws_ids($o);
    if ($gid === '') {
        return null;
    }
    $L = [];
    $L[] = '  <object handle="' . ws_x($handle) . '" id="' . ws_x($gid) . '" change="' . $change . '">';
    $path = trim((string)($o['path'] ?? ''));
    $desc = trim((string)($o['desc'] ?? ''));
    $mime = trim((string)($o['mime'] ?? ''));
    $chk  = trim((string)($o['checksum'] ?? ''));
    if ($path !== '' || $desc !== '' || $mime !== '' || $chk !== '') {
        $L[] = '    <file src="' . ws_x($path) . '"'
             . ($mime !== '' ? ' mime="' . ws_x($mime) . '"' : '')
             . ($desc !== '' ? ' description="' . ws_x($desc) . '"' : '')
             . ($chk !== '' ? ' checksum="' . ws_x($chk) . '"' : '')
             . '/>';
    }
    $L[] = ws_dateval_xml($o['date'] ?? null);
    $L[] = ws_refs('noteref', $o['note_list'] ?? []);
    $L[] = ws_attributes_xml($o['attribute_list'] ?? []);
    $L[] = ws_refs('tagref', $o['tag_list'] ?? []);
    $L[] = '  </object>';
    return implode("\n", array_filter($L, static fn($s) => $s !== ''));
}

function ws_xml_tag(array $o): ?string
{
    [$gid, $handle, $change] = ws_ids($o);
    if ($gid === '') {
        return null;
    }
    $color = ws_tag_color($o['color'] ?? '');
    $L = [];
    $L[] = '  <tag handle="' . ws_x($handle) . '" id="' . ws_x($gid) . '" change="' . $change . '"'
         . ($color !== '' ? ' color="' . ws_x($color) . '"' : '') . '>';
    $L[] = '    <name>' . ws_x($o['name'] ?? $gid) . '</name>';
    $L[] = '  </tag>';
    return implode("\n", $L);
}