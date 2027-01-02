<?php
/**
 * Hilfsfunktionen: Datenbankverbindung, Auth, Render-Helfer.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/cache_lib.php';
require_once __DIR__ . '/perf_lib.php';
require_once __DIR__ . '/derived_lib.php';
require_once __DIR__ . '/security_lib.php';

// Login-Bremse: maximale Fehlversuche je Zeitfenster (Minuten)
const LOGIN_LOCKOUT_MINUTES  = 15;
const LOGIN_MAX_FAILURES_USER = 5;   // pro IP + Benutzername
const LOGIN_MAX_FAILURES_IP   = 20;  // pro IP insgesamt

// ---------------------------------------------------------------------------
// Polyfills: damit der gesamte Code auch unter PHP 7.4 laeuft.
// Unter PHP >= 8.0 existieren die Funktionen nativ -> No-op.
// ---------------------------------------------------------------------------
if (!function_exists('str_contains')) {
    function str_contains(string $haystack, string $needle): bool
    {
        return $needle === '' || strpos($haystack, $needle) !== false;
    }
}
if (!function_exists('str_starts_with')) {
    function str_starts_with(string $haystack, string $prefix): bool
    {
        return strncmp($haystack, $prefix, strlen($prefix)) === 0;
    }
}
if (!function_exists('str_ends_with')) {
    function str_ends_with(string $haystack, string $suffix): bool
    {
        if ($suffix === '') {
            return true;
        }
        return substr($haystack, -strlen($suffix)) === $suffix;
    }
}
if (!function_exists('array_is_list')) {
    function array_is_list(array $array): bool
    {
        $i = 0;
        foreach ($array as $k => $_v) {
            if ($k !== $i) {
                return false;
            }
            $i++;
        }
        return true;
    }
}

/**
 * Betriebsmodus anwenden: In Produktion werden PHP-Fehler nie im Browser
 * angezeigt, sondern zentral protokolliert (display_errors aus,
 * log_errors an). Im Entwicklungsmodus bleiben Fehlermeldungen sichtbar.
 * CLI-Tests behalten ihre eigene display_errors-Einstellung.
 */
function app_apply_runtime_config(?bool $isWeb = null): void
{
    if (!defined('APP_PRODUCTION')) {
        define('APP_PRODUCTION', true);
    }
    $isWeb = $isWeb !== null
        ? $isWeb
        : !in_array(PHP_SAPI, ['cli', 'phpdbg'], true);
    if (APP_PRODUCTION) {
        if ($isWeb) {
            @ini_set('display_errors', '0');
            @ini_set('display_startup_errors', '0');
            @ini_set('html_errors', '0');
        }
        @ini_set('log_errors', '1');
    } elseif ($isWeb) {
        @ini_set('display_errors', '1');
        @ini_set('display_startup_errors', '1');
    }
    @error_reporting(E_ALL);
}

function app_is_production(): bool
{
    return defined('APP_PRODUCTION') ? (bool)APP_PRODUCTION : true;
}

app_apply_runtime_config();

/** PDO-Verbindung (Singleton) */
function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s',
            DB_HOST, DB_PORT, DB_NAME, DB_CHARSET);
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        perf_db_connected($pdo);
    }
    return $pdo;
}

/** Umlaut-tolerante Schreibvarianten eines Wortes (Günter <-> Guenter) */
function name_variants(string $t): array
{
    static $de2ue = ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss'];
    static $ue2de = ['ae' => 'ä', 'oe' => 'ö', 'ue' => 'ü', 'Ae' => 'Ä', 'Oe' => 'Ö', 'Ue' => 'Ü', 'ss' => 'ß'];
    $v = [$t, strtr($t, $de2ue), strtr($t, $ue2de)];
    return array_values(array_unique($v));
}

/**
 * Normalisierter Namensschluessel fuer die Dubletten-Erkennung
 * (gleiche Semantik wie der fruehere SQL-Ausdruck
 * LOWER(TRIM(CONCAT_WS(' ', given_name, surname)))).
 */
function people_name_key(string $givenName, string $surname): string
{
    $key = trim($givenName . ' ' . $surname);
    if ($key === '') {
        return '';
    }
    $key = mb_strtolower($key, 'UTF-8');
    if (mb_strlen($key) > 255) {
        $key = mb_substr($key, 0, 255);
    }
    return $key;
}

/**
 * Sorgt dafuer, dass die Spalte people.name_key samt Index existiert und
 * Bestandsdaten befuellt sind (idempotent, funktioniert auch ohne Cron).
 */
function people_ensure_name_key(?PDO $pdo = null, bool $force = false): void
{
    static $done = [];
    $pdo = $pdo ?? db();
    $key = spl_object_id($pdo);
    if (!$force && !empty($done[$key])) {
        return;
    }
    $st = $pdo->query("SHOW COLUMNS FROM people LIKE 'name_key'");
    if ($st === false || $st->fetch() === false) {
        $pdo->exec("ALTER TABLE people ADD COLUMN name_key VARCHAR(255) NOT NULL DEFAULT ''");
    }
    $st = $pdo->query("SHOW INDEX FROM people WHERE Key_name = 'idx_people_name_key'");
    if ($st === false || $st->fetch() === false) {
        $pdo->exec("ALTER TABLE people ADD INDEX idx_people_name_key (name_key)");
    }
    // Bestandsdaten nur befuellen, wenn wirklich noetig (Indexsuche auf '').
    $st = $pdo->query("SELECT 1 FROM people WHERE name_key = '' AND (given_name <> '' OR surname <> '') LIMIT 1");
    if ($st !== false && $st->fetchColumn() !== false) {
        $pdo->exec(
            "UPDATE people
                SET name_key = LOWER(TRIM(CONCAT_WS(' ', given_name, surname)))
              WHERE name_key = '' AND (given_name <> '' OR surname <> '')"
        );
    }
    $done[$key] = true;
}

/**
 * Legt einen Index idempotent an (z. B. FULLTEXT fuer die Suche).
 * Tabellen-/Indexnamen stammen aus dem Code; die Definition wird unveraendert
 * an ALTER TABLE ADD ... uebergeben.
 */
function db_ensure_index(PDO $pdo, string $table, string $index, string $definition): void
{
    $st = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.STATISTICS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?'
    );
    $st->execute([$table, $index]);
    if ((int)$st->fetchColumn() === 0) {
        $safeTable = str_replace('`', '', $table);
        $pdo->exec('ALTER TABLE `' . $safeTable . '` ADD ' . $definition);
    }
}

/**
 * SQL-Bedingung fuer die Suche: Jedes Suchwort (max. 8) muss in einem der
 * uebergebenen SQL-Ausdruecke vorkommen (Reihenfolge egal); Umlaute werden
 * auch als ae/oe/ue bzw. ue/ae/oe gefunden. Liefert [Bedingung, Parameter].
 */
function search_like_cond(array $exprs, string $q): array
{
    $tokens = preg_split('/\s+/u', trim($q), -1, PREG_SPLIT_NO_EMPTY);
    if (!$tokens) {
        return ['', []];
    }
    $conds  = [];
    $params = [];
    foreach (array_slice($tokens, 0, 8) as $t) {
        $ors = [];
        foreach (name_variants($t) as $v) {
            foreach ($exprs as $ex) {
                $ors[]    = $ex . ' LIKE ?';
                $params[] = '%' . $v . '%';
            }
        }
        $conds[] = '(' . implode(' OR ', $ors) . ')';
    }
    return ['(' . implode(' AND ', $conds) . ')', $params];
}

/**
 * Boolean-Fulltext-Ausdruck fuer die Personensuche oder null, wenn der
 * LIKE-Fallback noetig ist (kurze Tokens < 4 Zeichen, Ziffern wie Gramps-IDs,
 * Sonderzeichen). Jedes Suchwort muss als Wortanfang vorkommen; Umlaut-
 * Varianten werden wie bei search_like_cond() beruecksichtigt.
 * Erwartet FULLTEXT-Indizes auf people(prefix, given_name, surname),
 * person_names(prefix, given_names, surname) sowie auf den weiteren
 * durchsuchbaren Tabellen (siehe search_ensure_indexes()).
 */
function search_fulltext_query(string $q): ?string
{
    $tokens = preg_split('/\s+/u', trim($q), -1, PREG_SPLIT_NO_EMPTY);
    if (!$tokens || count($tokens) > 8) {
        return null;
    }
    $parts = [];
    foreach (array_slice($tokens, 0, 8) as $t) {
        if (mb_strlen($t) < 4 || preg_match('/^\p{L}+$/u', $t) !== 1) {
            return null;
        }
        $variants = [];
        foreach (name_variants($t) as $v) {
            if (preg_match('/^\p{L}+$/u', $v) !== 1) {
                return null;
            }
            $variants[] = $v . '*';
        }
        $parts[] = '+(' . implode(' ', array_unique($variants)) . ')';
    }
    return implode(' ', $parts);
}

/** Laeuft die Seite ueber HTTPS? (fuer das Secure-Flag des Session-Cookies) */
function is_https_request(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443) {
        return true;
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])
        && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
        return true;
    }
    return false;
}

/** Session starten (einmalig) - mit haerteten Cookie-Einstellungen */
function start_session(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        if (!headers_sent()) {
            ini_set('session.use_strict_mode', '1');
            ini_set('session.use_only_cookies', '1');
            ini_set('session.cookie_httponly', '1');
            session_set_cookie_params([
                'lifetime' => 0,
                'path'     => '/',
                'domain'   => '',
                'secure'   => is_https_request(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
        session_start();
    }
}

/** Ist der angemeldet? */
function is_logged_in(): bool
{
    start_session();
    return !empty($_SESSION['user_id']);
}

/** Zugriff nur fuer angemeldete Benutzer (oder gueltigen öffentlichen Lesezugriff) */
function require_login(): void
{
    start_session();
    if (!is_logged_in()) {
        if (share_link_current() !== null && share_script_allowed()) {
            return;
        }
        header('Location: login.php');
        exit;
    }
    // Konten mit erzwungenem Passwortwechsel (z. B. altes admin/admin) duerfen
    // erst nach dem Setzen eines neuen Passworts weiterarbeiten.
    $u = current_user();
    if ($u !== null && !empty($_SESSION['gw_session_token'])) {
        if (!security_session_valid(db(), (int)$u['id'], (string)$_SESSION['gw_session_token'])) {
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $p = session_get_cookie_params();
                setcookie(session_name(), '', time() - 42000,
                    $p['path'], $p['domain'], $p['secure'], $p['httponly']);
            }
            session_destroy();
            header('Location: login.php?expired=1');
            exit;
        }
    }
    if ($u !== null && !empty($u['must_change_password'])) {
        $script = basename(str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '')));
        if ($script !== 'password.php') {
            header('Location: password.php');
            exit;
        }
    }
}

/** Angemeldeter Benutzer (oder null) */
function current_user(): ?array
{
    start_session();
    if (empty($_SESSION['user_id'])) {
        return null;
    }
    static $users = [];
    $sid = (int)$_SESSION['user_id'];
    if (!array_key_exists($sid, $users)) {
        users_ensure_security_schema();
        // SELECT *: funktioniert auch, solange die Sicherheits-Spalten noch nicht angelegt sind.
        $stmt = db()->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$sid]);
        $users[$sid] = $stmt->fetch() ?: null;
    }
    return $users[$sid];
}

/* ---------------------------------------------------- Oeffentliche Lese-Links */

/** Tabelle fuer oeffentliche Lese-Links (mit Ablaufdatum) bei Bedarf anlegen. */
function share_ensure_schema(?PDO $pdo = null): void
{
    static $done = [];
    $pdo = $pdo ?: db();
    $key = spl_object_id($pdo);
    if (!empty($done[$key])) {
        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS share_links (
            id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
            token_hash  CHAR(64) NOT NULL,
            label       VARCHAR(100) NOT NULL DEFAULT \'\',
            expires_at  DATETIME NOT NULL,
            created_by  INT UNSIGNED NOT NULL DEFAULT 0,
            created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            revoked_at  DATETIME NULL,
            last_used_at DATETIME NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_share_token (token_hash),
            KEY idx_share_expires (expires_at),
            KEY idx_share_creator (created_by)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
    );
    $done[$key] = true;
}

function share_token_hash(string $token): string
{
    return hash('sha256', $token);
}

/**
 * Aktueller gueltiger Freigabe-Link aus dem Cookie (oder null).
 * Abgelaufene und widerrufene Links werden server-seitig abgelehnt.
 */
function share_link_current(bool $refresh = false): ?array
{
    static $loaded = false;
    static $link = null;
    if ($loaded && !$refresh) {
        return $link;
    }
    $loaded = true;
    $link = null;
    $token = (string)($_COOKIE['gramps_share'] ?? '');
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    try {
        share_ensure_schema();
        $st = db()->prepare(
            'SELECT * FROM share_links
              WHERE token_hash = ? AND revoked_at IS NULL AND expires_at > ?
              LIMIT 1'
        );
        // Ablauf in PHP-Zeitzone vergleichen (Anlage nutzt ebenfalls date())
        $st->execute([share_token_hash($token), date('Y-m-d H:i:s')]);
        $row = $st->fetch();
        if ($row) {
            $link = $row;
            try {
                db()->prepare('UPDATE share_links SET last_used_at = NOW() WHERE id = ?')
                    ->execute([(int)$row['id']]);
            } catch (Throwable $t) {
                // unkritisch
            }
        }
    } catch (Throwable $t) {
        $link = null;
    }
    return $link;
}

/** Besucht ein nicht angemeldeter Nutzer die App ueber einen gueltigen Lese-Link? */
function is_share_visitor(): bool
{
    return !is_logged_in() && share_link_current() !== null;
}

/** Seiten, die mit einem oeffentlichen Lese-Link aufgerufen werden duerfen. */
function share_script_allowed(): bool
{
    $script = basename(str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '')));
    return in_array($script, [
        'index.php', 'list.php',
        'person.php', 'family.php', 'event.php', 'place.php', 'source.php',
        'citation.php', 'repository.php', 'note.php', 'media.php', 'media_file.php',
        'tree.php', 'tree_print.php', 'search.php', 'search_suggest.php',
        'reports.php', 'timeline.php', 'lifespans.php', 'map.php', 'map_data.php', 'map_geojson.php', 'place_tree.php',
        'lang_switch.php',
    ], true);
}

function share_cookie_clear(): void
{
    if (isset($_COOKIE['gramps_share'])) {
        setcookie('gramps_share', '', [
            'expires'  => time() - 42000,
            'path'     => '/',
            'secure'   => is_https_request(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        unset($_COOKIE['gramps_share']);
    }
    share_link_current(true);
}

/** Absolute Basis-URL der App (ohne abschliessenden Slash). */
function app_base_url(): string
{
    $https = is_https_request();
    $host  = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    $dir   = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/index.php')));
    $dir   = rtrim($dir, '/');
    return ($https ? 'https' : 'http') . '://' . $host . $dir;
}

/* ---------------------------------------------------- DSGVO / lebende Personen */

/** Lebende Person: kein Todesdatum/-text und Geburt unbekannt oder juenger als 110 Jahre. */
function person_is_living(?array $p): bool
{
    if (!$p) {
        return false;
    }
    if (!empty($p['death_date'])) {
        return false;
    }
    if (trim((string)($p['death_date_raw'] ?? '')) !== '') {
        return false;
    }
    $bd = trim((string)($p['birth_date'] ?? ''));
    if ($bd !== '' && preg_match('/^(\d{4})/', $bd, $m)) {
        $by = (int)$m[1];
        if ($by > 0 && $by < ((int)date('Y') - 110)) {
            return false;
        }
    }
    return true;
}

/** SQL-Bedingung, die dieselbe Lebend-Regel wie person_is_living() abbildet. */
function privacy_living_sql(string $alias = 'p'): string
{
    $cutoff = (int)date('Y') - 110;
    $p = $alias !== '' ? $alias . '.' : '';
    return '(' . $p . "death_date IS NULL"
        . ' AND (' . $p . "death_date_raw IS NULL OR " . $p . "death_date_raw = '')"
        . ' AND (' . $p . 'birth_date IS NULL OR ' . $p . "birth_date >= '" . $cutoff . "-01-01'))";
}

/**
 * DSGVO-Einschraenkung: Gäste und öffentliche Lese-Links sehen keine Daten
 * lebender Personen; Redakteure, Administratoren und die Rolle "viewer"
 * (nur lesen, Vollzugriff) sehen alles.
 */
function is_privacy_restricted(): bool
{
    $u = current_user();
    if ($u === null) {
        return true;
    }
    return !in_array((string)($u['role'] ?? ''), ['admin', 'editor', 'viewer'], true);
}

/** Darf der aktuelle Benutzer alle Daten (auch lebende Personen) sehen? */
function can_view_living(): bool
{
    return !is_privacy_restricted();
}

/** Ganze Seite fuer Gäste/öffentliche Links mit DSGVO-Hinweis sperren. */
function privacy_deny_page(string $textKey = 'privacy.area_denied'): void
{
    $page_title = L('privacy.masked_title');
    $active     = '';
    include __DIR__ . '/header.php';
    echo '<div class="card privacy-notice">'
       . '<h2 class="u-margin-top-0">&#128274; ' . e(L('privacy.masked_title')) . '</h2>'
       . '<p class="u-color-text-dim">' . e(L($textKey)) . '</p>'
       . '<p class="u-margin-bottom-0"><a class="btn btn-outline" href="index.php">&larr; ' . e(L('nav.home')) . '</a></p>'
       . '</div>';
    include __DIR__ . '/footer.php';
    exit;
}

/** Anzeigename einer Person unter Beruecksichtigung der DSGVO-Einschraenkung. */
function privacy_person_name(array $p): string
{
    if (is_privacy_restricted() && person_is_living($p)) {
        return L('privacy.living_person');
    }
    $n = trim(((string)($p['prefix'] ?? '')) . ' ' . ((string)($p['given_name'] ?? '')) . ' ' . ((string)($p['surname'] ?? '')));
    return $n !== '' ? $n : (string)($p['gramps_id'] ?? '');
}

/** Darf diese Person dem aktuellen Benutzer angezeigt werden? */
function privacy_person_allowed(?array $p): bool
{
    if (!$p) {
        return false;
    }
    return !is_privacy_restricted() || !person_is_living($p);
}

/** Familien-Bedingung: kein Partner ist lebend (fuer Gaeste/oeffentliche Links). */
function privacy_partner_condition_sql(string $husbandExpr, string $wifeExpr): string
{
    return 'NOT EXISTS (SELECT 1 FROM people pvh WHERE pvh.id = ' . $husbandExpr . ' AND ' . privacy_living_sql('pvh') . ')'
         . ' AND NOT EXISTS (SELECT 1 FROM people pvw WHERE pvw.id = ' . $wifeExpr . ' AND ' . privacy_living_sql('pvw') . ')';
}

/** Ereignis-Bedingung: weder Teilnehmer noch verknuepfte Familie enthalten lebende Personen. */
function privacy_event_condition_sql(string $eventExpr): string
{
    return 'NOT EXISTS (SELECT 1 FROM event_participants epx JOIN people lpx ON lpx.id = epx.person_id'
         . ' WHERE epx.event_id = ' . $eventExpr . ' AND ' . privacy_living_sql('lpx') . ')'
         . ' AND NOT EXISTS (SELECT 1 FROM event_families efx JOIN families fx ON fx.id = efx.family_id'
         . ' WHERE efx.event_id = ' . $eventExpr . ' AND ('
         . 'EXISTS (SELECT 1 FROM people pvh WHERE pvh.id = fx.husband_id AND ' . privacy_living_sql('pvh') . ') OR '
         . 'EXISTS (SELECT 1 FROM people pvw WHERE pvw.id = fx.wife_id AND ' . privacy_living_sql('pvw') . ')))';
}

/** Medien-Bedingung: nicht mit lebenden Personen verknuepft. */
function privacy_media_condition_sql(string $mediaIdExpr, string $personIdExpr = ''): string
{
    $cond = $personIdExpr !== ''
        ? 'NOT EXISTS (SELECT 1 FROM people mpx WHERE mpx.id = ' . $personIdExpr . ' AND ' . privacy_living_sql('mpx') . ')'
        : '1=1';
    $cond .= ' AND NOT EXISTS (SELECT 1 FROM object_objrefs mox JOIN people mop ON mop.id = mox.obj_id'
           . ' WHERE mox.media_id = ' . $mediaIdExpr . ' AND mox.obj_type = \'person\' AND ' . privacy_living_sql('mop') . ')';
    $cond .= ' AND NOT EXISTS (SELECT 1 FROM citations mcx JOIN people mcp ON mcp.id = mcx.person_id'
           . ' WHERE mcx.media_id = ' . $mediaIdExpr . ' AND ' . privacy_living_sql('mcp') . ')';
    return '(' . $cond . ')';
}

/** Zitat-Bedingung: nicht mit lebenden Personen/deren Ereignissen verknuepft. */
function privacy_citation_condition_sql(string $personExpr, string $eventExpr): string
{
    return '(NOT EXISTS (SELECT 1 FROM people cpx WHERE cpx.id = ' . $personExpr . ' AND ' . privacy_living_sql('cpx') . ')'
         . ' AND (' . $eventExpr . ' IS NULL OR ' . privacy_event_condition_sql($eventExpr) . '))';
}

/** Notiz-Bedingung: nicht direkt oder per note_links mit lebenden Personen verknuepft. */
function privacy_note_condition_sql(string $noteIdExpr, string $personExpr = ''): string
{
    $cond = $personExpr !== ''
        ? 'NOT EXISTS (SELECT 1 FROM people npx WHERE npx.id = ' . $personExpr . ' AND ' . privacy_living_sql('npx') . ')'
        : '1=1';
    $cond .= ' AND NOT EXISTS (SELECT 1 FROM note_links nlx JOIN people nlp ON nlp.id = nlx.ref_id'
           . ' WHERE nlx.note_id = ' . $noteIdExpr . ' AND nlx.ref_type = \'person\' AND ' . privacy_living_sql('nlp') . ')';
    return '(' . $cond . ')';
}

/** Einzelpruefungen fuer Detailseiten (Gäste/öffentliche Lese-Links). */
function privacy_event_allowed(PDO $pdo, int $eventId): bool
{
    if (!is_privacy_restricted()) {
        return true;
    }
    $st = $pdo->prepare('SELECT 1 FROM events e WHERE e.id = ? AND ' . privacy_event_condition_sql('e.id'));
    $st->execute([$eventId]);
    return (bool)$st->fetchColumn();
}

function privacy_note_allowed(PDO $pdo, int $noteId, ?int $personId): bool
{
    if (!is_privacy_restricted()) {
        return true;
    }
    $expr = $personId !== null && $personId > 0 ? (string)$personId : 'NULL';
    $st = $pdo->prepare('SELECT 1 FROM notes n WHERE n.id = ? AND ' . privacy_note_condition_sql('n.id', $expr));
    $st->execute([$noteId]);
    return (bool)$st->fetchColumn();
}

function privacy_media_allowed(PDO $pdo, int $mediaId, ?int $personId): bool
{
    if (!is_privacy_restricted()) {
        return true;
    }
    $expr = $personId !== null && $personId > 0 ? (string)$personId : '';
    $st = $pdo->prepare('SELECT 1 FROM media m WHERE m.id = ? AND ' . privacy_media_condition_sql('m.id', $expr));
    $st->execute([$mediaId]);
    return (bool)$st->fetchColumn();
}

function privacy_citation_allowed(PDO $pdo, array $citation): bool
{
    if (!is_privacy_restricted()) {
        return true;
    }
    $st = $pdo->prepare(
        'SELECT 1 FROM citations c WHERE c.id = ? AND '
        . privacy_citation_condition_sql('c.person_id', 'c.event_id')
    );
    $st->execute([(int)$citation['id']]);
    return (bool)$st->fetchColumn();
}

/** Ist eine Mediendatei mit einer lebenden Person verknuepft (fuer Gaeste gesperrt)? */
function privacy_media_file_restricted(string $fileName): bool
{
    if (!is_privacy_restricted() || $fileName === '') {
        return false;
    }
    try {
        $living = privacy_living_sql('p');
        $st = db()->prepare(
            'SELECT 1 FROM media m JOIN people p ON p.id = m.person_id
              WHERE m.file_name = ? AND ' . $living . ' LIMIT 1'
        );
        $st->execute([$fileName]);
        if ($st->fetchColumn()) {
            return true;
        }
        $st = db()->prepare(
            'SELECT 1 FROM object_objrefs o
               JOIN people p ON p.id = o.obj_id
               JOIN media m ON m.id = o.media_id
              WHERE o.obj_type = \'person\' AND m.file_name = ? AND ' . $living . ' LIMIT 1'
        );
        $st->execute([$fileName]);
        if ($st->fetchColumn()) {
            return true;
        }
        $st = db()->prepare(
            'SELECT 1 FROM citations c
               JOIN people p ON p.id = c.person_id
               JOIN media m ON m.id = c.media_id
              WHERE m.file_name = ? AND ' . $living . ' LIMIT 1'
        );
        $st->execute([$fileName]);
        if ($st->fetchColumn()) {
            return true;
        }
    } catch (Throwable $e) {
        // ohne Tabellen/Spalten keine Sperre
    }
    return false;
}

// ---------- Sicherheit: Benutzer-Schema, Login-Bremse, Passwortregeln ----------

/** Legt die Sicherheits-Spalten der Benutzertabelle bei Bedarf an (einmalig). */
function users_ensure_security_schema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        if (setting_get('users_security_schema', '') === '1') {
            return;
        }
        $cols = [];
        foreach (db()->query('SHOW COLUMNS FROM users') as $c) {
            $cols[] = (string)$c['Field'];
        }
        if (!in_array('must_change_password', $cols, true)) {
            db()->exec('ALTER TABLE users ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0');
        }
        if (!in_array('password_changed_at', $cols, true)) {
            db()->exec('ALTER TABLE users ADD COLUMN password_changed_at DATETIME NULL DEFAULT NULL');
        }
        // Bestandsinstallationen mit dem alten Standardkonto admin/admin:
        // Passwortwechsel bei der naechsten Anmeldung erzwingen.
        try {
            $st = db()->query("SELECT id, password_hash FROM users WHERE username = 'admin'");
            foreach ($st->fetchAll() as $row) {
                if (!empty($row['password_hash']) && password_verify('admin', (string)$row['password_hash'])) {
                    db()->prepare('UPDATE users SET must_change_password = 1 WHERE id = ?')
                        ->execute([(int)$row['id']]);
                }
            }
        } catch (Throwable $t) {
            // nicht kritisch
        }
        login_throttle_ensure_table();
        setting_set('users_security_schema', '1');
    } catch (Throwable $t) {
        // Spalten fehlen ggf. weiterhin; die Aufrufer nutzen SELECT * und ?? 0.
    }
}

/** IP-Adresse des Aufrufers (fuer die Login-Bremse) */
function client_ip(): string
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    return $ip !== '' ? substr($ip, 0, 45) : 'unknown';
}

/** Tabelle fuer fehlgeschlagene Anmeldeversuche bei Bedarf anlegen. */
function login_throttle_ensure_table(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        db()->exec(
            'CREATE TABLE IF NOT EXISTS login_attempts ('
            . ' id int(10) unsigned NOT NULL AUTO_INCREMENT,'
            . ' ip varchar(45) NOT NULL,'
            . ' username varchar(100) NOT NULL DEFAULT \'\','
            . ' attempted_at datetime NOT NULL,'
            . ' PRIMARY KEY (id),'
            . ' KEY idx_ip_time (ip, attempted_at),'
            . ' KEY idx_user_time (username, attempted_at)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    } catch (Throwable $t) {
        // Wenn die Tabelle nicht angelegt werden kann, bleibt nur die Pruefung ohne Bremse.
    }
}

/** Normalisierter Benutzerschluessel fuer die Login-Bremse */
function login_throttle_user(string $username): string
{
    return mb_strtolower(trim($username));
}

/**
 * Prueft, ob fuer IP/Benutzer aktuell zu viele Fehlversuche vorliegen.
 * Rueckgabe: verbleibende Sperrzeit in Sekunden oder null (nicht gesperrt).
 */
function login_throttle_check(string $ip, string $username): ?int
{
    login_throttle_ensure_table();
    $user  = login_throttle_user($username);
    $since = date('Y-m-d H:i:s', time() - LOGIN_LOCKOUT_MINUTES * 60);
    $until = 0;
    try {
        if ($user !== '') {
            $st = db()->prepare(
                'SELECT COUNT(*) AS c, MAX(attempted_at) AS last FROM login_attempts
                  WHERE ip = ? AND username = ? AND attempted_at >= ?'
            );
            $st->execute([$ip, $user, $since]);
            $r = $st->fetch();
            if ($r && (int)$r['c'] >= LOGIN_MAX_FAILURES_USER && !empty($r['last'])) {
                $until = max($until, strtotime((string)$r['last']) + LOGIN_LOCKOUT_MINUTES * 60);
            }
        }
        $st = db()->prepare(
            'SELECT COUNT(*) AS c, MAX(attempted_at) AS last FROM login_attempts
              WHERE ip = ? AND attempted_at >= ?'
        );
        $st->execute([$ip, $since]);
        $r = $st->fetch();
        if ($r && (int)$r['c'] >= LOGIN_MAX_FAILURES_IP && !empty($r['last'])) {
            $until = max($until, strtotime((string)$r['last']) + LOGIN_LOCKOUT_MINUTES * 60);
        }
    } catch (Throwable $t) {
        return null;
    }
    $wait = $until - time();
    return $wait > 0 ? $wait : null;
}

/** Fehlgeschlagenen Anmeldeversuch vermerken */
function login_throttle_fail(string $ip, string $username): void
{
    login_throttle_ensure_table();
    try {
        db()->prepare('INSERT INTO login_attempts (ip, username, attempted_at) VALUES (?, ?, ?)')
            ->execute([$ip, login_throttle_user($username), date('Y-m-d H:i:s')]);
        // alte Eintraege gelegentlich aufraeumen
        db()->exec('DELETE FROM login_attempts WHERE attempted_at < ' . (time() - 86400));
    } catch (Throwable $t) {
        // nicht kritisch
    }
}

/** Nach erfolgreicher Anmeldung die Fehlversuche fuer IP + Benutzer zuruecksetzen */
function login_throttle_reset(string $ip, string $username): void
{
    login_throttle_ensure_table();
    try {
        db()->prepare('DELETE FROM login_attempts WHERE ip = ? AND username = ?')
            ->execute([$ip, login_throttle_user($username)]);
    } catch (Throwable $t) {
        // nicht kritisch
    }
}

/** Aktuelle Passwortvorgaben aus den Admin-Einstellungen (mit sinnvollen Defaults). */
function password_policy_settings(): array
{
    $min = (int)setting_get('pw_min_length', '12');
    if ($min < 8 || $min > 128) {
        $min = 12;
    }
    return [
        'min_length'      => $min,
        'require_upper'   => setting_get('pw_require_upper', '1') === '1',
        'require_lower'   => setting_get('pw_require_lower', '1') === '1',
        'require_digit'   => setting_get('pw_require_digit', '1') === '1',
        'require_special' => setting_get('pw_require_special', '1') === '1',
        'forbid_username' => setting_get('pw_forbid_username', '1') === '1',
    ];
}

/** Passwortvorgaben als lesbare Liste (fuer Hinweise in Formularen). */
function password_policy_rules(?array $p = null): array
{
    $p = $p ?? password_policy_settings();
    $rules = [L('pw.rule_length', (string)$p['min_length'])];
    if ($p['require_upper'])   { $rules[] = L('pw.rule_upper'); }
    if ($p['require_lower'])   { $rules[] = L('pw.rule_lower'); }
    if ($p['require_digit'])   { $rules[] = L('pw.rule_digit'); }
    if ($p['require_special']) { $rules[] = L('pw.rule_special'); }
    if ($p['forbid_username']) { $rules[] = L('pw.rule_username'); }
    return $rules;
}

/**
 * Prueft ein neues Passwort gegen die konfigurierten Regeln.
 * Rueckgabe: Liste der verstaendlichen Fehlermeldungen (leer = in Ordnung).
 */
function password_policy_errors(string $password, string $username = ''): array
{
    $p    = password_policy_settings();
    $errs = [];
    $len  = mb_strlen($password);
    if ($len < $p['min_length']) {
        $errs[] = L('pw.err_length', (string)$p['min_length']);
    }
    if ($len > 200) {
        $errs[] = L('pw.err_too_long');
    }
    if ($p['require_upper'] && !preg_match('/\p{Lu}/u', $password)) {
        $errs[] = L('pw.err_upper');
    }
    if ($p['require_lower'] && !preg_match('/\p{Ll}/u', $password)) {
        $errs[] = L('pw.err_lower');
    }
    if ($p['require_digit'] && !preg_match('/\p{Nd}/u', $password)) {
        $errs[] = L('pw.err_digit');
    }
    if ($p['require_special'] && !preg_match('/[^\p{L}\p{N}]/u', $password)) {
        $errs[] = L('pw.err_special');
    }
    $username = trim($username);
    if ($p['forbid_username'] && $username !== '' && mb_stripos($password, $username) !== false) {
        $errs[] = L('pw.err_username');
    }
    $common = ['admin', 'administrator', 'passwort', 'password', '123456', '12345678',
               '123456789', 'qwertz', 'qwerty', 'qwertzuiop', 'letmein', 'willkommen',
               'geheim', 'abc123', 'iloveyou'];
    if (in_array(mb_strtolower($password), $common, true)) {
        $errs[] = L('pw.err_common');
    }
    return $errs;
}

/** HTML-sicher ausgeben */
function e(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

// ---------- Mehrsprachigkeit ----------

/** Verfügbare Sprachen: code => Anzeigename */
function lang_available(): array
{
    return [
        'de' => 'Deutsch',
        'en' => 'English',
        'it' => 'Italiano',
        'fr' => 'Français',
        'es' => 'Español',
    ];
}

/** Dateiname der Länderflagge (ohne Pfad) für eine Sprache, '' falls keine Datei existiert */
function lang_flag_file(string $code): string
{
    $map = ['de' => 'de', 'en' => 'gb', 'it' => 'it', 'fr' => 'fr', 'es' => 'es'];
    $name = $map[$code] ?? $code;
    return is_file(__DIR__ . '/../assets/img/flags/' . $name . '.svg') ? $name . '.svg' : '';
}

/** Datumsformat (PHP date()) je Sprache. */
function lang_date_format(?string $lang = null): string
{
    $lang = $lang ?? current_lang();
    $map = ['de' => 'd.m.Y', 'en' => 'Y-m-d', 'it' => 'd/m/Y', 'fr' => 'd/m/Y', 'es' => 'd/m/Y'];
    return $map[$lang] ?? 'd.m.Y';
}

/** Datum+Uhrzeit-Format (PHP date()) je Sprache. */
function lang_datetime_format(?string $lang = null): string
{
    $lang = $lang ?? current_lang();
    return lang_date_format($lang) . ' H:i';
}

/** Lokalisierte Monatsnamen (1 = Januar ... 12 = Dezember). */
function lang_month_names(?string $lang = null): array
{
    $lang = $lang ?? current_lang();
    $months = [
        'de' => ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'],
        'en' => ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
        'it' => ['gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'],
        'fr' => ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'],
        'es' => ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'],
    ];
    return $months[$lang] ?? $months['de'];
}

/** Lokalisierte Wochentagsnamen (1 = Montag ... 7 = Sonntag). */
function lang_weekday_names(?string $lang = null): array
{
    $lang = $lang ?? current_lang();
    $days = [
        'de' => ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'],
        'en' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'],
        'it' => ['lunedì', 'martedì', 'mercoledì', 'giovedì', 'venerdì', 'sabato', 'domenica'],
        'fr' => ['lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi', 'dimanche'],
        'es' => ['lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado', 'domingo'],
    ];
    return $days[$lang] ?? $days['de'];
}

/** Langes, lokalisiertes Datum (z. B. "15. Januar 2027" / "January 15, 2027" / "15 gennaio 2027" / "15 de enero de 2027"). */
function fmt_date_long(?string $d, bool $withWeekday = false, ?string $lang = null): string
{
    if (!$d || $d === '0000-00-00') {
        return '';
    }
    $ts = strtotime($d);
    if (!$ts) {
        return $d;
    }
    $lang = $lang ?? current_lang();
    $day = (int)date('j', $ts);
    $month = lang_month_names($lang)[(int)date('n', $ts) - 1] ?? date('F', $ts);
    $year = date('Y', $ts);
    switch ($lang) {
        case 'en':
            $out = $month . ' ' . $day . ', ' . $year;
            break;
        case 'de':
            $out = $day . '. ' . $month . ' ' . $year;
            break;
        case 'es':
            $out = $day . ' de ' . $month . ' de ' . $year;
            break;
        case 'it':
        case 'fr':
        default:
            $out = $day . ' ' . $month . ' ' . $year;
            break;
    }
    if ($withWeekday) {
        $wd = (int)date('N', $ts) - 1;
        $dayName = lang_weekday_names($lang)[$wd] ?? '';
        if ($dayName !== '') {
            $out = $dayName . ($lang === 'de' ? ', ' : ($lang === 'en' ? ', ' : ' ')) . $out;
        }
    }
    return $out;
}

/** Lokalisierte Datum+Uhrzeit-Ausgabe. */
function fmt_datetime(?string $dt, bool $seconds = false, ?string $lang = null): string
{
    if (!$dt) {
        return '';
    }
    $ts = strtotime($dt);
    if (!$ts) {
        return $dt;
    }
    $lang = $lang ?? current_lang();
    return date(lang_datetime_format($lang) . ($seconds ? ':s' : ''), $ts);
}

/** Basis-Schluessel mit Pluralformen (.one/.other). */
function lang_plural_bases(): array
{
    return [
        'time.minutes_ago', 'time.hours_ago', 'time.days_ago',
        'dna.results_found', 'dna.segments_count', 'dna.common_found', 'dna.common_more', 'dna.linked_count',
        'search.group_count', 'list.count', 'list.count_for', 'reports.result_count',
    ];
}

/** Pluralform je Sprache: "one"/"other" (Franzoesisch: 0 und 1 sind Einzahl). */
function lang_plural_category(string $lang, int $count): string
{
    if ($lang === 'fr') {
        return ($count === 0 || $count === 1) ? 'one' : 'other';
    }
    return $count === 1 ? 'one' : 'other';
}

/**
 * Uebersetzten Plural holen: sucht key.one/key.other passend zur Sprache,
 * faellt auf key.other, den Basisschluessel und Deutsch zurueck.
 */
function Lp(string $key, int $count, string ...$args): string
{
    return LpLang(current_lang(), $key, $count, ...$args);
}

/** Plural fuer eine explizit angegebene Sprache (fuer Tests/Tools). */
function LpLang(string $lang, string $key, int $count, string ...$args): string
{
    $form = lang_plural_category($lang, $count);
    $dict = lang_dict($lang);
    $de = lang_dict('de');
    $candidates = [$key . '.' . $form, $key . '.other', $key];
    $s = null;
    foreach ($candidates as $cand) {
        if (isset($dict[$cand])) {
            $s = (string)$dict[$cand];
            break;
        }
    }
    if ($s === null) {
        foreach ($candidates as $cand) {
            if (isset($de[$cand])) {
                $s = (string)$de[$cand];
                break;
            }
        }
    }
    if ($s === null) {
        $s = $key;
    }
    $fmtArgs = $args !== [] ? $args : [(string)$count];
    return vsprintf($s, $fmtArgs);
}

/** Platzhalter (%s, %d) einer Zeichenkette sortiert zurueckgeben. */
function lang_placeholder_tokens(string $s): array
{
    preg_match_all('/%(?:\d+\$)?[sd]/', $s, $m);
    $tokens = $m[0] ?? [];
    sort($tokens);
    return $tokens;
}

/**
 * Uebersetzungspruefung: Abdeckung, fehlende Schluessel, Platzhalterfehler
 * und fehlende Pluralformen je Sprache (Basis: Deutsch).
 */
function lang_audit(): array
{
    $base = lang_dict('de');
    $bases = lang_plural_bases();
    $out = [
        'base_count'    => count($base),
        'plural_bases'  => $bases,
        'languages'     => [],
        'ok'            => true,
    ];
    foreach (lang_available() as $code => $name) {
        $dict = lang_dict($code);
        $missing = array_values(array_diff(array_keys($base), array_keys($dict)));
        $extra = array_values(array_diff(array_keys($dict), array_keys($base)));
        $empty = [];
        $phIssues = [];
        foreach ($base as $k => $v) {
            if (!isset($dict[$k])) {
                continue;
            }
            $tr = (string)$dict[$k];
            if (trim($tr) === '') {
                $empty[] = $k;
            }
            $expected = lang_placeholder_tokens((string)$v);
            $actual = lang_placeholder_tokens($tr);
            if ($expected !== $actual) {
                $phIssues[$k] = ['expected' => $expected, 'actual' => $actual];
            }
        }
        $missingPlurals = [];
        foreach ($bases as $b) {
            foreach (['one', 'other'] as $form) {
                if (!isset($dict[$b . '.' . $form])) {
                    $missingPlurals[] = $b . '.' . $form;
                }
            }
        }
        $ok = !$missing && !$extra && !$empty && !$phIssues && !$missingPlurals;
        $out['languages'][$code] = [
            'name'             => $name,
            'code'             => $code,
            'keys'             => count($dict),
            'missing'          => $missing,
            'extra'            => $extra,
            'empty'            => $empty,
            'placeholder_issues' => $phIssues,
            'missing_plurals'  => array_values(array_unique($missingPlurals)),
            'date_format'      => lang_date_format($code),
            'plural_rule'      => lang_plural_category($code, 0) === 'one' ? 'fr' : 'one_other',
            'ok'               => $ok,
        ];
        if (!$ok) {
            $out['ok'] = false;
        }
    }
    return $out;
}

/** Aktuelle Sprache:
 *  Session > gemerkte Benutzersprache (DB) > Cookie > Website-Standardsprache > Deutsch */
function current_lang(): string
{
    static $lang = null;
    if ($lang !== null) {
        return $lang;
    }
    start_session();
    $l = (string)($_SESSION['lang'] ?? '');
    if (!isset(lang_available()[$l])) {
        $u = current_user();
        if ($u !== null) {
            $ul = user_get_lang((int)$u['id']);
            if ($ul !== null && isset(lang_available()[$ul])) {
                $l = $ul;
            }
        }
    }
    if (!isset(lang_available()[$l])) {
        $l = (string)($_COOKIE['lang'] ?? '');
    }
    if (!isset(lang_available()[$l])) {
        $def = setting_get('default_lang', 'de');
        $l = isset(lang_available()[$def]) ? $def : 'de';
    }
    return $lang = $l;
}

/** Gespeicherte Sprache eines Benutzers (oder null; legt die Spalte "lang" bei Bedarf an) */
function user_get_lang(int $uid): ?string
{
    global $_user_lang_cache;
    static $colOk = null;
    if ($colOk === null) {
        try {
            db()->query('SELECT lang FROM users LIMIT 0');
            $colOk = true;
        } catch (Throwable $t) {
            try {
                db()->exec('ALTER TABLE users ADD COLUMN lang VARCHAR(5) NULL DEFAULT NULL');
                $colOk = true;
            } catch (Throwable $t2) {
                $colOk = false;
            }
        }
        $_user_lang_cache = [];
    }
    if ($colOk !== true) {
        return null;
    }
    if (!is_array($_user_lang_cache)) {
        $_user_lang_cache = [];
    }
    if (!array_key_exists($uid, $_user_lang_cache)) {
        $st = db()->prepare('SELECT lang FROM users WHERE id = ?');
        $st->execute([$uid]);
        $v = $st->fetchColumn();
        $_user_lang_cache[$uid] = ($v === false || $v === null || $v === '') ? null : (string)$v;
    }
    return $_user_lang_cache[$uid];
}

/** Sprache eines Benutzers dauerhaft speichern */
function user_save_lang(int $uid, string $l): void
{
    user_get_lang($uid); // Spalte sicherstellen
    global $_user_lang_cache;
    try {
        db()->prepare('UPDATE users SET lang = ? WHERE id = ?')->execute([$l, $uid]);
        if (is_array($_user_lang_cache)) {
            $_user_lang_cache[$uid] = $l;
        }
    } catch (Throwable $t) {
        // nicht kritisch
    }
}

/** Website-Einstellung lesen (Tabelle "settings"; leer/Default, falls Tabelle fehlt) */
function setting_get(string $key, string $default = ''): string
{
    global $_settings_cache;
    if (!is_array($_settings_cache)) {
        $_settings_cache = [];
        try {
            foreach (db()->query('SELECT skey, svalue FROM settings') as $r) {
                $_settings_cache[$r['skey']] = $r['svalue'];
            }
        } catch (Throwable $t) {
            // Tabelle noch nicht vorhanden (z. B. vor der Installation)
        }
    }
    return $_settings_cache[$key] ?? $default;
}

/** Website-Einstellung schreiben (legt die Tabelle bei Bedarf an) */
function setting_set(string $key, string $value): void
{
    db()->exec('CREATE TABLE IF NOT EXISTS settings (skey VARCHAR(64) PRIMARY KEY, svalue TEXT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci');
    db()->prepare('REPLACE INTO settings (skey, svalue) VALUES (?, ?)')->execute([$key, $value]);
    global $_settings_cache;
    $_settings_cache = null;
}

/** Sprachdatei laden (cache) */
function lang_dict(string $l): array
{
    static $dicts = [];
    if (!isset($dicts[$l])) {
        $file = __DIR__ . '/../lang/' . $l . '.php';
        $dicts[$l] = is_file($file) ? (array)require $file : [];
    }
    return $dicts[$l];
}

/** Übersetzten Text holen; %s-Platzhalter werden mit den Argumenten gefüllt.
 *  Fehlt der Schlüssel, wird zuerst Englisch, dann Deutsch versucht, danach der Schlüssel selbst. */
function L(string $key, string ...$args): string
{
    $s = lang_dict(current_lang())[$key] ?? lang_dict('en')[$key] ?? lang_dict('de')[$key] ?? $key;
    return $args ? vsprintf($s, $args) : $s;
}

/** Darf der aktuelle Benutzer Inhalte bearbeiten/pflelegen? */
/** Version der Anwendung aus der Datei VERSION (z. B. 0.9.0-beta.1). */
function app_version(): string
{
    static $version = null;
    if ($version === null) {
        $raw = @file_get_contents(__DIR__ . '/../VERSION');
        $version = $raw !== false ? trim($raw) : '';
        if ($version === '') {
            $version = '0.0.0-dev';
        }
    }
    return $version;
}

/** Build-Nummer aus der im Installationspaket enthaltenen Datei BUILD (leer ohne Paket). */
function app_build(): string
{
    static $build = null;
    if ($build === null) {
        $build = '';
        $raw = @file_get_contents(__DIR__ . '/../BUILD');
        if ($raw !== false) {
            if (preg_match('/^\s*build\s*=\s*([A-Za-z0-9._-]+)/mi', $raw, $m)) {
                $build = $m[1];
            } elseif (preg_match('/^\s*([0-9]+)\s*$/', $raw, $m)) {
                $build = $m[1];
            }
        }
    }
    return $build;
}

/** Anzeigetext fuer Version und Build (lokalisiert). */
function app_version_label(): string
{
    $version = app_version();
    $build = app_build();
    if ($build !== '') {
        return L('app.version_build', $version, $build);
    }
    return L('app.version', $version);
}

function is_editor(): bool
{
    $u = current_user();
    return $u !== null && in_array($u['role'], ['admin', 'editor'], true);
}

/** Zugriff nur fuer Redakteure (admin/editor) */
function require_editor(): void
{
    if (!is_editor()) {
        http_response_code(403);
        echo e(L('common.no_access')) . ' <a href="javascript:history.back()">' . e(L('common.back')) . '</a>';
        exit;
    }
}

/** CSRF-Token (einmalig pro Sitzung) */
function csrf_token(): string
{
    start_session();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/** CSRF-Pruefung fuer POST-Formulare */
function csrf_check(): void
{
    start_session();
    // Verworfenen POST erkennen: Liegt die Datei ueber post_max_size, verwirft
    // PHP den gesamten Request-Body kommentarlos, dann ist $_POST leer.
    if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        http_response_code(413);
        echo e(L('common.post_too_big', (string)ini_get('upload_max_filesize'), (string)ini_get('post_max_size')));
        exit;
    }
    $sent = $_POST['csrf_token'] ?? '';
    if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $sent)) {
        http_response_code(400);
        echo e(L('common.csrf_error'));
        exit;
    }
}

/** Datum in Landesschreibweise formatieren, leer wenn null */
function fmt_date(?string $d, ?string $lang = null): string
{
    if (!$d || $d === '0000-00-00') {
        return '';
    }
    $ts = strtotime($d);
    $lang = $lang ?? current_lang();
    return $ts ? date(lang_date_format($lang), $ts) : $d;
}

/** Relative Zeit ("vor 2 Stunden") */
function fmt_ago(string $datetime): string
{
    $ts   = strtotime($datetime);
    $diff = time() - $ts;
    if ($diff < 60)     return L('time.now');
    if ($diff < 3600) {
        $n = (int)floor($diff / 60);
        return Lp('time.minutes_ago', $n, (string)$n);
    }
    if ($diff < 86400) {
        $n = (int)floor($diff / 3600);
        return Lp('time.hours_ago', $n, (string)$n);
    }
    if ($diff < 604800) {
        $n = (int)floor($diff / 86400);
        return Lp('time.days_ago', $n, (string)$n);
    }
    return date(lang_date_format(current_lang()), $ts);
}

/** Konfiguration aller Listen-Typen (Reihenfolge = Navigation) */
function list_types(): array
{
    return [
        'people' => [
            'title'   => L('type.people'),
            'icon'    => 'person',
            'table'   => 'people',
            'columns' => [
                'gramps_id'  => L('col.id'),
                'name'       => L('col.name'),
                'sex'        => L('col.sex'),
                'birth'      => L('col.birth'),
                'death'      => L('col.death'),
                'parents'    => L('col.parents'),
                'children'   => L('col.children'),
            ],
        ],
        'families' => [
            'title'   => L('type.families'),
            'icon'    => 'family',
            'table'   => 'families',
            'columns' => [
                'gramps_id' => L('col.id'),
                'husband'   => L('col.husband'),
                'wife'      => L('col.wife'),
                'children'  => L('col.children'),
                'marriage'  => L('col.marriage'),
            ],
        ],
        'events' => [
            'title'   => L('type.events'),
            'icon'    => 'event',
            'table'   => 'events',
            'columns' => [
                'gramps_id'  => L('col.id'),
                'event_type' => L('col.type'),
                'description'=> L('col.description'),
                'date'       => L('col.date'),
                'place'      => L('col.place'),
                'persons'    => L('col.persons'),
            ],
        ],
        'places' => [
            'title'   => L('type.places'),
            'icon'    => 'place',
            'table'   => 'places',
            'columns' => [
                'gramps_id'  => L('col.id'),
                'name'       => L('col.name'),
                'place_type' => L('col.type'),
                'coords'     => L('col.coords'),
            ],
        ],
        'sources' => [
            'title'   => L('type.sources'),
            'icon'    => 'source',
            'table'   => 'sources',
            'columns' => [
                'gramps_id'   => L('col.id'),
                'title'       => L('col.title'),
                'author'      => L('col.author'),
                'publication' => L('col.publication'),
            ],
        ],
        'citations' => [
            'title'   => L('type.citations'),
            'icon'    => 'citation',
            'table'   => 'citations',
            'columns' => [
                'gramps_id' => L('col.id'),
                'source'    => L('col.source'),
                'page'      => L('col.page'),
                'text'      => L('col.text'),
            ],
        ],
        'repositories' => [
            'title'   => L('type.repositories'),
            'icon'    => 'repo',
            'table'   => 'repositories',
            'columns' => [
                'gramps_id' => L('col.id'),
                'name'      => L('col.name'),
                'repo_type' => L('col.type'),
            ],
        ],
        'notes' => [
            'title'   => L('type.notes'),
            'icon'    => 'note',
            'table'   => 'notes',
            'columns' => [
                'gramps_id' => L('col.id'),
                'text'      => L('col.text'),
                'person'    => L('col.person'),
            ],
        ],
        'media' => [
            'title'   => L('type.media_plural'),
            'icon'    => 'media',
            'table'   => 'media',
            'columns' => [
                'gramps_id' => L('col.id'),
                'title'     => L('col.title'),
                'desc'      => L('col.description'),
                'file'      => L('col.file'),
                'person'    => L('col.person'),
            ],
        ],
    ];
}

// ---------- Medien / Uploads ----------

/** Absoluter Pfad zum Medienordner (wird bei Bedarf angelegt) */
function media_dir(): string
{
    // Test-/CI-Umgebung kann den Medienordner per Umgebungsvariable umlenken
    // (GRAMPS_TEST_MEDIA_DIR), damit Tests niemals echte Medien beruehren.
    $override = getenv('GRAMPS_TEST_MEDIA_DIR');
    $dir = ($override !== false && $override !== '')
        ? $override
        : __DIR__ . '/../assets/media';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    return rtrim($dir, '/\\');
}

/** Erlaubte Medientypen (Endung => MIME-Typ) */
function media_allowed_types(): array
{
    return [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png'  => 'image/png',
        'gif' => 'image/gif',  'webp' => 'image/webp', 'avif' => 'image/avif', 'bmp' => 'image/bmp',
        'tif' => 'image/tiff', 'tiff' => 'image/tiff', 'pdf'  => 'application/pdf',
    ];

}

/** Ist das Medium eine angezeigbare Bilddatei? */
function media_is_image(?string $mime, ?string $fileName): bool
{
    if ($mime && str_starts_with($mime, 'image/')) {
        return true;
    }
    $ext = strtolower(pathinfo((string)$fileName, PATHINFO_EXTENSION));
    return in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'tif', 'tiff'], true);
}

/** Existiert die Datei des Mediums wirklich im Ordner? */
function media_file_exists(array $media): bool
{
    return !empty($media['file_name'])
        && is_file(media_dir() . '/' . $media['file_name']);
}

/** Prueft einen Medien-Dateinamen: nur reiner Dateiname, kein Pfad, kein "..". */
function media_valid_file_name(string $name): bool
{
    $name = trim($name);
    if ($name === '' || $name === '.' || $name === '..') {
        return false;
    }
    if (strpos($name, '/') !== false || strpos($name, '\\') !== false || strpos($name, "\0") !== false) {
        return false;
    }
    return basename($name) === $name;
}

/**
 * Sicherer Pfad einer Mediendatei im Medienordner (oder null bei ungueltigem Namen).
 * $dir erlaubt einen abweichenden Ordner (z. B. fuer Tests).
 */
function media_path(string $fileName, ?string $dir = null): ?string
{
    if (!media_valid_file_name($fileName)) {
        return null;
    }
    $base = ($dir !== null && $dir !== '') ? rtrim($dir, '/\\') : media_dir();
    return $base . DIRECTORY_SEPARATOR . trim($fileName);
}

/** Konfigurierter Webserver-Offload fuer Mediendateien ('', 'x-sendfile', 'x-accel-redirect'). */
function media_offload_mode(): string
{
    $mode = defined('APP_MEDIA_OFFLOAD') ? strtolower(trim((string)APP_MEDIA_OFFLOAD)) : '';
    if ($mode === 'sendfile' || $mode === 'x-sendfile') {
        return 'x-sendfile';
    }
    if ($mode === 'accel' || $mode === 'x-accel-redirect') {
        return 'x-accel-redirect';
    }
    return '';
}

/**
 * Ziel fuer X-Sendfile/X-Accel-Redirect berechnen oder null (PHP-Fallback):
 * deaktiviert, unbekannter Modus, Datei ausserhalb des Medienordners oder
 * fehlender interner Nginx-Praefix. Der Offload gilt nur fuer Dateien innerhalb
 * von $baseDir (Medienordner inkl. .thumbs/).
 */
function media_offload_target(string $path, string $mode, string $prefix = '', ?string $baseDir = null): ?string
{
    if ($mode !== 'x-sendfile' && $mode !== 'x-accel-redirect') {
        return null;
    }
    $base = rtrim(($baseDir !== null && $baseDir !== '') ? $baseDir : media_dir(), '/\\');
    $baseReal = realpath($base);
    $fullReal = realpath($path);
    if ($baseReal === false || $fullReal === false) {
        return null;
    }
    $baseNorm = rtrim(str_replace('\\', '/', $baseReal), '/');
    $fullNorm = str_replace('\\', '/', $fullReal);
    if ($fullNorm === $baseNorm || strpos($fullNorm, $baseNorm . '/') !== 0) {
        return null;
    }
    if ($mode === 'x-sendfile') {
        return $fullReal;
    }
    $prefix = trim($prefix);
    if ($prefix === '') {
        return null;
    }
    $rel = ltrim(substr($fullNorm, strlen($baseNorm)), '/');
    $segments = array_map('rawurlencode', explode('/', $rel));
    return '/' . trim($prefix, '/') . '/' . implode('/', $segments);
}

/**
 * Header fuer den optionalen Webserver-Offload gemaess Konfiguration oder
 * null, wenn PHP die Datei selbst streamen soll (Fallback).
 * Rueckgabe: ['name' => 'X-Sendfile'|'X-Accel-Redirect', 'value' => string]
 */
function media_offload_header(string $path, ?string $baseDir = null): ?array
{
    $mode = media_offload_mode();
    if ($mode === '') {
        return null;
    }
    $prefix = defined('APP_MEDIA_ACCEL_PREFIX') ? (string)APP_MEDIA_ACCEL_PREFIX : '';
    $target = media_offload_target($path, $mode, $prefix, $baseDir);
    if ($target === null) {
        return null;
    }
    return [
        'name'  => $mode === 'x-sendfile' ? 'X-Sendfile' : 'X-Accel-Redirect',
        'value' => $target,
    ];
}

/**
 * Bereinigt einen Mediendateinamen, ohne Unicode-Buchstaben (Umlaute usw.)
 * zu verlieren. Pfadtrenner und auf Windows ungueltige Zeichen werden
 * ersetzt; fuehrende Punkte und Endpunkte/Leerzeichen entfernt.
 */
function media_sanitize_file_name(string $name): string
{
    $name = str_replace('\\', '/', $name);
    // Windows-Laufwerkspraefix (z. B. C:/ oder a:) plattformunabhaengig entfernen
    $name = (string)preg_replace('#^[A-Za-z]:#', '', $name);
    $name = basename($name);
    $clean = preg_replace('/[\x00-\x1F\x7F<>:"\/\\\\|?*]/u', '_', $name);
    if ($clean === null) {
        // ungueltiges UTF-8: byteweise bereinigen
        $clean = preg_replace('/[\x00-\x1F\x7F<>:"\/\\\\|?*]/', '_', $name);
    }
    $name = (string)$clean;
    $name = trim($name);
    $name = ltrim($name, '.');
    $name = rtrim($name, ". \t\n\r\0\x0B");
    if ($name === '') {
        return 'media';
    }
    // Windows-Geraetenamen vermeiden
    if (preg_match('/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(\.|$)/i', $name)) {
        $name = '_' . $name;
    }
    if (mb_strlen($name) > 200) {
        $ext = pathinfo($name, PATHINFO_EXTENSION);
        $extPart = $ext !== '' ? '.' . $ext : '';
        $base = $ext !== '' ? mb_substr($name, 0, mb_strlen($name) - mb_strlen($extPart)) : $name;
        $name = mb_substr($base, 0, max(1, 200 - mb_strlen($extPart))) . $extPart;
    }
    return $name;
}

/** Maximale Kantenlaenge generierter Vorschaubilder in Pixeln. */
function media_thumb_max(): int
{
    return 480;
}

/** Unterstuetzte Thumbnail-Breiten fuer srcset/responsive Auslieferung. */
function media_thumb_sizes(): array
{
    return [240, 480, 960];
}

/** Thumbnail-Groesse normalisieren (0/ungueltig => Standard 480). */
function media_thumb_size(int $size = 0): int
{
    $sizes = media_thumb_sizes();
    if ($size > 0 && in_array($size, $sizes, true)) {
        return $size;
    }
    return media_thumb_max();
}

/** Imagick-Formatunterstuetzung pruefen (falls Imagick geladen ist). */
function media_imagick_supports(string $format): bool
{
    if (!class_exists('Imagick')) {
        return false;
    }
    try {
        $cls = 'Imagick';
        $list = $cls::queryFormats(strtoupper($format));
        return is_array($list) && count($list) > 0;
    } catch (Throwable $e) {
        return false;
    }
}

/** Wird das gewuenschte Thumbnail-Format von GD/Imagick unterstuetzt? */
function media_thumb_format_supported(string $format): bool
{
    $format = strtolower(trim($format));
    if ($format === '' || $format === 'jpg' || $format === 'jpeg') {
        return media_thumb_supported();
    }
    if ($format === 'webp') {
        $gd = function_exists('imagewebp') && function_exists('imagecreatetruecolor')
            && function_exists('imagecreatefromstring') && function_exists('imagecopyresampled');
        return $gd || media_imagick_supports('WEBP');
    }
    if ($format === 'avif') {
        $gd = function_exists('imageavif') && function_exists('imagecreatetruecolor')
            && function_exists('imagecreatefromstring') && function_exists('imagecopyresampled');
        return $gd || media_imagick_supports('AVIF');
    }
    return false;
}
/** Bilddatei anhand der Endung? */
function media_is_image_file(string $fileName): bool
{
    $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
    return in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'tif', 'tiff'], true);
}

/** Stehen GD oder Imagick fuer Thumbnails zur Verfuegung? */
function media_thumb_supported(): bool
{
    $gd = function_exists('imagecreatetruecolor')
        && function_exists('imagecreatefromstring')
        && function_exists('imagecopyresampled')
        && function_exists('imagejpeg');
    return $gd || class_exists('Imagick');
}

/** Geschuetzter Unterordner fuer Thumbnail-Cache (.thumbs). */
function media_thumb_dir(?string $dir = null): string
{
    $base = ($dir !== null && $dir !== '') ? rtrim($dir, '/\\') : media_dir();
    $thumbDir = $base . DIRECTORY_SEPARATOR . '.thumbs';
    if (!is_dir($thumbDir)) {
        @mkdir($thumbDir, 0775, true);
    }
    return $thumbDir;
}

/**
 * Quell-/Zielpfade fuer das Vorschaubild einer Mediendatei.
 * Der Cache-Dateiname enthaelt Groesse und mtime, damit Ersetzungen
 * automatisch ein neues Thumbnail erzeugen.
 */
function media_thumb_path(string $fileName, ?string $dir = null, int $size = 0, string $format = 'jpg'): ?array
{
    if (!media_valid_file_name($fileName) || !media_is_image_file($fileName)) {
        return null;
    }
    $source = media_path($fileName, $dir);
    if ($source === null || !is_file($source)) {
        return null;
    }
    $max = media_thumb_size($size);
    $format = strtolower(trim($format));
    if (!in_array($format, ['jpg', 'jpeg', 'webp', 'avif'], true)) {
        $format = 'jpg';
    }
    if ($format === 'jpeg') {
        $format = 'jpg';
    }
    $bytes = (int)@filesize($source);
    $mtime = (int)@filemtime($source);
    $key   = md5($fileName . '|' . $bytes . '|' . $mtime . '|' . $max . '|' . $format);
    $thumbDir = media_thumb_dir($dir);
    return [
        'source' => $source,
        'thumb' => $thumbDir . DIRECTORY_SEPARATOR . $key . '.' . $format,
        'size' => $max,
        'format' => $format,
    ];
}

/** Vorschaubild per GD oder Imagick erzeugen (JPEG/WebP/AVIF, max. $max). */
function media_generate_thumbnail(string $source, string $target, int $max = 0, string $format = ''): bool
{
    if (!is_file($source) || !is_dir(dirname($target))) {
        return false;
    }
    $max = $max > 0 ? $max : media_thumb_max();
    $format = strtolower(trim($format));
    if ($format === '') {
        $format = strtolower((string)pathinfo($target, PATHINFO_EXTENSION));
    }
    if ($format === 'jpeg') {
        $format = 'jpg';
    }
    if (!in_array($format, ['jpg', 'webp', 'avif'], true) || !media_thumb_format_supported($format)) {
        return false;
    }
    $tmp = $target . '.tmp' . getmypid();

    if (function_exists('imagecreatetruecolor') && function_exists('imagecreatefromstring')
        && function_exists('imagecopyresampled')) {
        $data = @file_get_contents($source);
        if ($data !== false && $data !== '') {
            $src = @imagecreatefromstring($data);
            if ($src !== false && $src !== null) {
                $w = imagesx($src);
                $h = imagesy($src);
                if ($w > 0 && $h > 0) {
                    $scale = min(1.0, $max / max($w, $h));
                    $nw = max(1, (int)round($w * $scale));
                    $nh = max(1, (int)round($h * $scale));
                    $dst = imagecreatetruecolor($nw, $nh);
                    if ($dst !== false) {
                        $white = imagecolorallocate($dst, 255, 255, 255);
                        imagefilledrectangle($dst, 0, 0, $nw, $nh, $white);
                        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
                        $ok = false;
                        if ($format === 'webp' && function_exists('imagewebp')) {
                            $ok = @imagewebp($dst, $tmp, 82);
                        } elseif ($format === 'avif' && function_exists('imageavif')) {
                            $ok = @imageavif($dst, $tmp, 82);
                        } elseif ($format === 'jpg' && function_exists('imagejpeg')) {
                            $ok = @imagejpeg($dst, $tmp, 82);
                        }
                        if (PHP_VERSION_ID < 80000) {
                            imagedestroy($dst);
                            imagedestroy($src);
                        }
                        if ($ok && is_file($tmp) && (int)@filesize($tmp) > 0) {
                            if (@rename($tmp, $target)) {
                                return true;
                            }
                            @unlink($tmp);
                        } else {
                            @unlink($tmp);
                        }
                    } elseif (PHP_VERSION_ID < 80000) {
                        imagedestroy($src);
                    }
                } elseif (PHP_VERSION_ID < 80000) {
                    imagedestroy($src);
                }
            }
        }
    }

    if (class_exists('Imagick') && media_imagick_supports($format === 'jpg' ? 'JPEG' : $format)) {
        try {
            $cls = 'Imagick';
            $im = new $cls($source);
            if (method_exists($im, 'autoOrient')) {
                $im->autoOrient();
            }
            $im->thumbnailImage($max, $max, true, false);
            $im->setImageBackgroundColor('white');
            $im->setImageFormat($format === 'jpg' ? 'jpeg' : $format);
            $im->setImageCompressionQuality(82);
            $ok = $im->writeImage($tmp);
            $im->clear();
            if ($ok && is_file($tmp) && (int)@filesize($tmp) > 0) {
                if (@rename($tmp, $target)) {
                    return true;
                }
                @unlink($tmp);
            } else {
                @unlink($tmp);
            }
        } catch (Throwable $e) {
            @unlink($tmp);
        }
    }
    return false;
}
/**
 * Datei fuer ?thumb=1 ermitteln: erzeugtes Thumbnail oder Original als
 * Fallback (wenn GD/Imagick fehlt oder die Erzeugung fehlschlaegt).
 * Rueckgabe ['path' => ..., 'thumb' => bool] oder null.
 */
function media_thumb_file(string $fileName, ?string $dir = null, int $size = 0, string $format = 'jpg'): ?array
{
    $format = strtolower(trim($format));
    if (!in_array($format, ['jpg', 'jpeg', 'webp', 'avif'], true)) {
        $format = 'jpg';
    }
    if ($format === 'jpeg') {
        $format = 'jpg';
    }
    if (!media_thumb_format_supported($format)) {
        $format = 'jpg';
    }
    $info = media_thumb_path($fileName, $dir, $size, $format);
    if ($info === null) {
        $source = media_path($fileName, $dir);
        return ($source !== null && is_file($source))
            ? ['path' => $source, 'thumb' => false, 'size' => 0, 'format' => ''] : null;
    }
    if (media_thumb_supported() && media_thumb_format_supported((string)$info['format'])) {
        if (!is_file($info['thumb']) || (int)@filesize($info['thumb']) === 0) {
            media_generate_thumbnail($info['source'], $info['thumb'], (int)$info['size'], (string)$info['format']);
        }
        if (is_file($info['thumb']) && (int)@filesize($info['thumb']) > 0) {
            return ['path' => $info['thumb'], 'thumb' => true, 'size' => (int)$info['size'], 'format' => (string)$info['format']];
        }
    }
    return ['path' => $info['source'], 'thumb' => false, 'size' => 0, 'format' => ''];
}

/** Veraltete Thumbnail-Cache-Dateien aufraeumen. */
function media_cleanup_thumbs(PDO $pdo, string $mediaDir, bool $dry = false): void
{
    if ($dry) {
        return;
    }
    $thumbDir = rtrim($mediaDir, '/\\') . DIRECTORY_SEPARATOR . '.thumbs';
    if (!is_dir($thumbDir)) {
        return;
    }
    try {
        $refs = media_referenced_names($pdo);
    } catch (Throwable $e) {
        return;
    }
    $expected = [];
    foreach (array_keys($refs) as $name) {
        foreach (media_thumb_sizes() as $size) {
            foreach (['jpg', 'webp', 'avif'] as $fmt) {
                $info = media_thumb_path((string)$name, $mediaDir, (int)$size, $fmt);
                if ($info !== null) {
                    $expected[basename($info['thumb'])] = true;
                }
            }
        }
    }
    $entries = @scandir($thumbDir);
    if (!is_array($entries)) {
        return;
    }
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..' || !is_file($thumbDir . DIRECTORY_SEPARATOR . $entry)) {
            continue;
        }
        if (!isset($expected[$entry])) {
            @unlink($thumbDir . DIRECTORY_SEPARATOR . $entry);
        }
    }
}

/** Alle Thumbnail-Varianten (Groessen/Formate) einer Datei entfernen. */
function media_delete_thumbs_for_file(string $fileName, ?string $dir = null): int
{
    $removed = 0;
    foreach (media_thumb_sizes() as $size) {
        foreach (['jpg', 'webp', 'avif'] as $fmt) {
            $info = media_thumb_path($fileName, $dir, (int)$size, $fmt);
            if ($info !== null && is_file($info['thumb'])) {
                if (@unlink($info['thumb'])) {
                    $removed++;
                }
            }
        }
    }
    return $removed;
}

/**
 * Thumbnail-Cache vorwaermen: erzeugt fuer alle Bildmedien die Standard-
 * und Detailgroesse (480 + 960 px, JPEG; zusaetzlich WebP/AVIF falls unterstuetzt).
 * Rueckgabe: images, generated, skipped, failed.
 */
function media_warm_thumbs(PDO $pdo, ?string $dir = null): array
{
    $out = ['images' => 0, 'generated' => 0, 'skipped' => 0, 'failed' => 0];
    try {
        $rows = $pdo->query("SELECT DISTINCT file_name FROM media WHERE file_name IS NOT NULL AND file_name <> ''")->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        return $out;
    }
    $formats = ['jpg'];
    if (media_thumb_format_supported('webp')) {
        $formats[] = 'webp';
    }
    if (media_thumb_format_supported('avif')) {
        $formats[] = 'avif';
    }
    foreach ($rows as $name) {
        $name = trim((string)$name);
        if ($name === '' || !media_is_image_file($name) || media_path($name, $dir) === null) {
            continue;
        }
        $out['images']++;
        foreach ([480, 960] as $size) {
            foreach ($formats as $fmt) {
                $info = media_thumb_path($name, $dir, $size, $fmt);
                if ($info === null) {
                    continue;
                }
                if (is_file($info['thumb']) && (int)@filesize($info['thumb']) > 0) {
                    $out['skipped']++;
                    continue;
                }
                if (media_generate_thumbnail($info['source'], $info['thumb'], $size, $fmt)) {
                    $out['generated']++;
                } else {
                    $out['failed']++;
                }
            }
        }
    }
    return $out;
}
/**
 * URL fuer eine Mediendatei (Auslieferung nur angemeldet ueber media_file.php;
 * assets/media ist per .htaccess gesperrt). $thumb=true liefert das
 * Vorschaubild (bzw. das Original, falls GD/Imagick nicht verfuegbar ist).
 */
function media_url(?string $fileName, bool $thumb = false, int $size = 0, string $format = ''): string
{
    $name = trim((string)$fileName);
    if ($name === '') {
        return '';
    }
    $url = 'media_file.php?name=' . rawurlencode($name) . ($thumb ? '&thumb=1' : '');
    if ($thumb && $size > 0) {
        $url .= '&size=' . media_thumb_size($size);
    }
    if ($thumb && $format !== '' && in_array(strtolower($format), ['jpg', 'webp', 'avif'], true)) {
        $url .= '&format=' . strtolower($format);
    }
    return $url;
}

/** srcset-Attribut fuer ein Medium (Breiten aus media_thumb_sizes()). */
function media_srcset(?string $fileName, string $format = ''): string
{
    $parts = [];
    foreach (media_thumb_sizes() as $w) {
        $parts[] = media_url($fileName, true, (int)$w, $format) . ' ' . (int)$w . 'w';
    }
    return implode(', ', $parts);
}

/** Liefert alle in der media-Tabelle referenzierten Dateinamen (inkl. Basename). */
function media_referenced_names(PDO $pdo): array
{
    $set = [];
    $st  = $pdo->query("SELECT DISTINCT file_name FROM media WHERE file_name IS NOT NULL AND file_name <> ''");
    foreach ($st as $r) {
        $n = trim((string)$r['file_name']);
        if ($n === '') {
            continue;
        }
        $set[$n] = true;
        $base = basename(str_replace('\\', '/', $n));
        if ($base !== '') {
            $set[$base] = true;
        }
    }
    // Mediendateien, die im Papierkorb liegen, bleiben erhalten, bis der
    // Papierkorb-Eintrag endgueltig geloescht wird.
    try {
        $st = $pdo->query("SELECT payload FROM trash WHERE object_type = 'media'");
        foreach ($st as $r) {
            $payload = json_decode((string)$r['payload'], true);
            if (!is_array($payload) || empty($payload['main']) || !is_array($payload['main'])) {
                continue;
            }
            $n = trim((string)($payload['main']['file_name'] ?? ''));
            if ($n === '') {
                continue;
            }
            $set[$n] = true;
            $base = basename(str_replace('\\', '/', $n));
            if ($base !== '') {
                $set[$base] = true;
            }
        }
    } catch (Throwable $e) {
        // Tabelle trash existiert (noch) nicht
    }
    return $set;
}

/**
 * Loescht eine einzelne Mediendatei, sofern kein media-Datensatz und kein
 * Papierkorb-Eintrag mehr darauf verweist.
 * Rueckgabe true, wenn die Datei geloescht wurde.
 */
function media_delete_file_if_unreferenced(PDO $pdo, string $fileName, ?string $dir = null): bool
{
    $name = trim($fileName);
    if (!media_valid_file_name($name) || $name[0] === '.') {
        return false;
    }
    try {
        $refs = media_referenced_names($pdo);
        if (isset($refs[$name])) {
            return false;
        }
    } catch (Throwable $e) {
        return false; // im Zweifel nichts loeschen
    }
    $path = media_path($name, $dir);
    if ($path === null || !is_file($path)) {
        return false;
    }
    media_delete_thumbs_for_file($name, $dir);
    return @unlink($path);
}

/**
 * Entfernt nicht mehr referenzierte Dateien aus dem Medienordner.
 *
 * Optionen:
 *   dry_run    => true: nur ermitteln, nichts veraendern
 *   backup_dir => nicht loeschen, sondern (kollisionsfrei) dorthin verschieben
 *   keep       => zusaetzliche Dateinamen, die behalten werden
 *
 * Rueckgabe: deleted, moved, bytes, files (Liste name/size), kept, errors, backup_dir
 */
function media_cleanup_orphans(PDO $pdo, ?string $dir = null, array $opts = []): array
{
    $dry       = !empty($opts['dry_run']);
    $backupDir = trim((string)($opts['backup_dir'] ?? ''));
    $keep      = [];
    foreach ((array)($opts['keep'] ?? []) as $k) {
        $k = trim((string)$k);
        if ($k !== '') {
            $keep[$k] = true;
        }
    }
    $result = [
        'deleted' => 0, 'moved' => 0, 'bytes' => 0, 'files' => [],
        'kept' => 0, 'errors' => [], 'backup_dir' => $backupDir !== '' ? $backupDir : null,
        'dry_run' => $dry,
    ];

    $mediaDir = ($dir !== null && $dir !== '') ? rtrim($dir, '/\\') : media_dir();
    if (!is_dir($mediaDir)) {
        return $result;
    }
    try {
        $refs = media_referenced_names($pdo);
    } catch (Throwable $e) {
        $result['errors'][] = 'Referenzen konnten nicht gelesen werden: ' . $e->getMessage();
        return $result;
    }
    $items = @scandir($mediaDir);
    if (!is_array($items)) {
        $result['errors'][] = 'Medienordner nicht lesbar.';
        return $result;
    }
    if ($backupDir !== '' && !$dry) {
        if (!is_dir($backupDir) && !@mkdir($backupDir, 0775, true) && !is_dir($backupDir)) {
            $result['errors'][] = 'Sicherungsordner konnte nicht angelegt werden: ' . $backupDir;
            return $result;
        }
    }
    foreach ($items as $name) {
        if ($name === '.' || $name === '..' || $name === '' || $name[0] === '.') {
            continue; // versteckte Dateien wie .gitkeep/.htaccess nie anfassen
        }
        $path = $mediaDir . DIRECTORY_SEPARATOR . $name;
        if (!is_file($path)) {
            continue;
        }
        if (isset($refs[$name]) || isset($keep[$name])) {
            $result['kept']++;
            continue;
        }
        $size = (int)@filesize($path);
        $result['files'][] = ['name' => $name, 'size' => $size];
        $result['bytes'] += $size;
        if ($dry) {
            continue;
        }
        if ($backupDir !== '') {
            $target = rtrim($backupDir, '/\\') . DIRECTORY_SEPARATOR . $name;
            if (file_exists($target)) {
                $info = pathinfo($name);
                $stem = (string)($info['filename'] ?? $name);
                $ext  = isset($info['extension']) && $info['extension'] !== '' ? '.' . $info['extension'] : '';
                $n = 1;
                while (file_exists(rtrim($backupDir, '/\\') . DIRECTORY_SEPARATOR . $stem . '_' . $n . $ext)) {
                    $n++;
                }
                $target = rtrim($backupDir, '/\\') . DIRECTORY_SEPARATOR . $stem . '_' . $n . $ext;
            }
            if (@rename($path, $target) || (@copy($path, $target) && @unlink($path))) {
                $result['moved']++;
            } else {
                $result['errors'][] = $name;
            }
        } else {
            if (@unlink($path)) {
                $result['deleted']++;
            } else {
                $result['errors'][] = $name;
            }
        }
    }
    media_cleanup_thumbs($pdo, $mediaDir, $dry);
    return $result;
}

/** Maximale Dateigroesse fuer Bild-/Medien-Upload in Bytes (Administration) */
function max_image_bytes(): int
{
    $mb = (int)setting_get('max_image_mb', '8');
    if ($mb < 1 || $mb > 500) {
        $mb = 8;
    }
    return $mb * 1024 * 1024;
}

/** Maximale Dateigroesse fuer Bild-/Medien-Upload in MB (fuer Meldungen) */
function max_image_mb(): int
{
    return intdiv(max_image_bytes(), 1024 * 1024);
}

/** Maximale Dateigroesse fuer Import-Dateien in Bytes (Administration) */
function max_import_bytes(): int
{
    $mb = (int)setting_get('max_import_mb', '50');
    if ($mb < 1 || $mb > 500) {
        $mb = 50;
    }
    return $mb * 1024 * 1024;
}

/** Maximale Dateigroesse fuer Import-Dateien in MB (fuer Meldungen) */
function max_import_mb(): int
{
    return intdiv(max_import_bytes(), 1024 * 1024);
}

/**
 * Hochgeladene Mediendatei pruefen und nach assets/media/ uebernehmen.
 * Gibt ['file_name','mime_type','checksum','title'] zurueck oder wirft eine
 * RuntimeException mit deutscher Fehlermeldung.
 */
function media_store_upload(array $file): array
{
    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err !== UPLOAD_ERR_OK) {
        $msgs = [
            UPLOAD_ERR_INI_SIZE   => L('upload.ini_size'),
            UPLOAD_ERR_FORM_SIZE  => L('upload.form_size'),
            UPLOAD_ERR_PARTIAL    => L('upload.partial'),
            UPLOAD_ERR_NO_FILE    => L('upload.no_file'),
            UPLOAD_ERR_NO_TMP_DIR => L('upload.no_tmp'),
        ];
        throw new RuntimeException($msgs[$err] ?? L('upload.error_code', (string)$err));
    }
    if ((int)$file['size'] <= 0) {
        throw new RuntimeException(L('upload.empty'));
    }
    if ((int)$file['size'] > max_image_bytes()) {
        throw new RuntimeException(L('upload.too_big_max', (string)max_image_mb()));
    }

    $allowed = media_allowed_types();
    $ext     = strtolower((string)pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    if (!isset($allowed[$ext])) {
        throw new RuntimeException(L('upload.bad_type', $ext ?: '?', implode(', ', array_keys($allowed))));
    }

    // echten Typ der Bilddatei pruefen (nicht nur Endung)
    if ($ext === 'pdf') {
        $mime = 'application/pdf';
    } else {
        $info = @getimagesize($file['tmp_name']);
        if ($info === false) {
            throw new RuntimeException(L('upload.not_image'));
        }
        $mime = (string)$info['mime'];
    }

    // Sicherer eindeutiger Dateiname (Unicode erhalten, Kollision vermeiden)
    $base = pathinfo((string)$file['name'], PATHINFO_FILENAME);
    $base = media_sanitize_file_name($base);
    $base = trim((string)preg_replace('/\s+/u', '_', trim($base))) ?: 'medium';
    $name = mb_substr($base, 0, 60) . '_' . bin2hex(random_bytes(4)) . '.' . $ext;

    if (!move_uploaded_file($file['tmp_name'], media_dir() . '/' . $name)) {
        throw new RuntimeException(L('upload.save_failed'));
    }
    $thumbInfo = media_thumb_path($name);
    if ($thumbInfo !== null && media_thumb_supported()) {
        media_generate_thumbnail($thumbInfo['source'], $thumbInfo['thumb']);
    }

    return [
        'file_name' => $name,
        'mime_type' => $mime,
        'checksum'  => md5_file(media_dir() . '/' . $name) ?: null,
        'title'     => mb_substr($base, 0, 200),
    ];
}

/** Naechste freie Medien-Gramps-ID (O0000, O0001, ...) */
function media_next_gramps_id(): string
{
    $n = 0;
    $st = db()->query("SELECT MAX(CAST(SUBSTRING(gramps_id, 2) AS UNSIGNED)) AS m
                         FROM media WHERE gramps_id LIKE 'O%'");
    $n = (int)($st->fetch()['m'] ?? 0) + 1;
    $check = db()->prepare('SELECT COUNT(*) AS c FROM media WHERE gramps_id = ?');
    do {
        $gid = 'O' . str_pad((string)$n, 4, '0', STR_PAD_LEFT);
        $n++;
        $check->execute([$gid]);
    } while ((int)$check->fetch()['c'] > 0);
    return $gid;
}

// ---------------- Lesezeichen ----------------

/** bookmarks-Tabelle bei Bedarf anlegen */
function bm_ensure_table(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    db()->exec(
        'CREATE TABLE IF NOT EXISTS bookmarks (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            obj_type VARCHAR(30) NOT NULL,
            obj_id INT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_bookmark (user_id, obj_type, obj_id),
            KEY idx_bm_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
    $done = true;
}

/** Ist das Objekt fuer den aktuellen Benutzer ein Lesezeichen? */
function bm_is_set(string $type, int $id): bool
{
    $u = current_user();
    if ($u === null) {
        return false;
    }
    bm_ensure_table();
    $uid = (int)($u['id'] ?? 0);
    $st  = db()->prepare('SELECT 1 FROM bookmarks WHERE user_id = ? AND obj_type = ? AND obj_id = ?');
    $st->execute([$uid, $type, $id]);
    return (bool)$st->fetchColumn();
}

/** Stern-Button (Schaltfläche zum Setzen/Entfernen) fuer eine Detailseite */
function bm_button(string $type, int $id, string $label = ''): string
{
    $u = current_user();
    if ($u === null) {
        return '';
    }
    $on   = bm_is_set($type, $id);
    $icon = $on ? '&#9733;' : '&#9734;';   // ★ / ☆
    $back = preg_replace('/[^A-Za-z0-9_\-\.\/?=&%]/', '', (string)($_SERVER['REQUEST_URI'] ?? ''));
    $tip  = $on ? L('bm.remove') : L('bm.add');
    return '<form class="u-display-inline" method="post" action="bookmarks.php">'
         . '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">'
         . '<input type="hidden" name="action" value="toggle">'
         . '<input type="hidden" name="obj_type" value="' . e($type) . '">'
         . '<input type="hidden" name="obj_id" value="' . (int)$id . '">'
         . '<input type="hidden" name="back" value="' . e($back) . '">'
         . '<button type="submit" class="btn btn-sm bm-star' . ($on ? ' bm-on' : '') . '"'
         . ' title="' . e($tip) . '" aria-label="' . e($tip) . '">' . $icon
         . ($label !== '' ? ' <span class="u-font-size-13px u-vertical-align-1px">' . e($label) . '</span>' : '')
         . '</button></form>';
}

/** Detailseite + Titel eines Objekttyps (fuer die Lesezeichen-Liste) */
function bm_obj_info(string $type, array $r): ?array
{
    switch ($type) {
        case 'people':
            $n = trim(($r['prefix'] ?? '') . ' ' . ($r['given_name'] ?? '') . ' ' . ($r['surname'] ?? ''));
            return ['person.php?id=' . (int)$r['id'], $n !== '' ? $n : $r['gramps_id'],
                    trim(fmt_date($r['birth_date'] ?? '') . '–' . fmt_date($r['death_date'] ?? ''))];
        case 'families':
            return ['family.php?id=' . (int)$r['id'], 'Familie ' . $r['gramps_id'], ''];
        case 'events':
            return ['event.php?id=' . (int)$r['id'], $r['event_type'] . ' (' . $r['gramps_id'] . ')',
                    fmt_date($r['date_val'] ?? '')];
        case 'places':
            return ['place.php?id=' . (int)$r['id'], $r['name'], $r['place_type'] ?? ''];
        case 'sources':
            return ['source.php?id=' . (int)$r['id'], $r['title'], $r['gramps_id']];
        case 'citations':
            return ['citation.php?id=' . (int)$r['id'], 'Zitat ' . $r['gramps_id'], $r['page'] ?? ''];
        case 'repositories':
            return ['repository.php?id=' . (int)$r['id'], $r['name'], $r['gramps_id']];
        case 'notes':
            return ['note.php?id=' . (int)$r['id'], 'Notiz ' . $r['gramps_id'], ''];
        case 'media':
            return ['media.php?id=' . (int)$r['id'], $r['title'] ?: $r['gramps_id'], $r['gramps_id']];
    }
    return null;
}

/** SQL-Spalten je Typ fuer die Lesezeichen-Abfrage */
function bm_obj_cols(string $type): string
{
    switch ($type) {
        case 'people':       return 'id, gramps_id, prefix, given_name, surname, birth_date, death_date';
        case 'families':     return 'id, gramps_id';
        case 'events':       return 'id, gramps_id, event_type, date_val';
        case 'places':       return 'id, gramps_id, name, place_type';
        case 'sources':      return 'id, gramps_id, title';
        case 'citations':    return 'id, gramps_id, page';
        case 'repositories': return 'id, gramps_id, name';
        case 'notes':        return 'id, gramps_id';
        case 'media':        return 'id, gramps_id, title';
    }
    return 'id';
}

/**
 * Mehrere Objekte (auch verschiedener Typen) in gebuendelten Abfragen laden.
 * $refs: Liste [['type' => 'people', 'id' => 12], ...]
 * Rueckgabe: [type][id] => Datenzeile (fehlende Objekte fehlen im Array).
 */
function bm_fetch_objects(array $refs): array
{
    $types  = list_types();
    $groups = [];
    foreach ($refs as $ref) {
        $t  = (string)($ref['type'] ?? '');
        $id = (int)($ref['id'] ?? 0);
        if ($id > 0 && isset($types[$t])) {
            $groups[$t][$id] = true;
        }
    }
    $out = [];
    foreach ($groups as $t => $ids) {
        $ids  = array_keys($ids);
        $in   = implode(',', array_fill(0, count($ids), '?'));
        $cols = bm_obj_cols($t);
        $stmt = db()->prepare("SELECT $cols FROM {$types[$t]['table']} WHERE id IN ($in)");
        $stmt->execute($ids);
        foreach ($stmt->fetchAll() as $row) {
            $out[$t][(int)$row['id']] = $row;
        }
    }
    return $out;
}

/** Anzeigename eines Benutzers (fuer Aufgaben etc.) */
function user_display_name(int $uid): string
{
    static $cache = [];
    if (!isset($cache[$uid])) {
        $st = db()->prepare('SELECT display_name, username FROM users WHERE id = ?');
        $st->execute([$uid]);
        $u = $st->fetch();
        $cache[$uid] = $u ? ($u['display_name'] ?: $u['username']) : L('common.user_no', (string)$uid);
    }
    return $cache[$uid];
}

/**
 * Lesbarer Name eines geaenderten Objekts (fuer Verlauf / Aenderungen).
 * $objTyp ist der deutsche Typ-Name ("Person", "Familie", ...).
 * Liefert null, wenn das Objekt nicht (mehr) auffindbar ist.
 */
function chg_obj_name(string $objTyp, int $id): ?string
{
    static $cache = [];
    $key = $objTyp . '#' . $id;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    $name = null;
    $pdo  = db();
    switch ($objTyp) {
        case 'Person':
            $st = $pdo->prepare('SELECT given_name, surname FROM people WHERE id = ?');
            $st->execute([$id]);
            if ($p = $st->fetch()) {
                $name = trim($p['given_name'] . ' ' . $p['surname']);
            }
            break;
        case 'Familie':
            $st = $pdo->prepare(
                'SELECT f.gramps_id,
                        ph.given_name AS hn, ph.surname AS hs,
                        pw.given_name AS wn, pw.surname AS ws
                 FROM families f
                 LEFT JOIN people ph ON ph.id = f.husband_id
                 LEFT JOIN people pw ON pw.id = f.wife_id
                 WHERE f.id = ?'
            );
            $st->execute([$id]);
            if ($f = $st->fetch()) {
                $parts = array_values(array_filter([trim($f['hn'] . ' ' . $f['hs']), trim($f['wn'] . ' ' . $f['ws'])]));
                $name  = $parts ? 'Familie: ' . implode(' & ', $parts) : 'Familie ' . $f['gramps_id'];
            }
            break;
        case 'Ereignis':
            $st = $pdo->prepare('SELECT event_type, description FROM events WHERE id = ?');
            $st->execute([$id]);
            if ($e = $st->fetch()) {
                $name = $e['description'] !== '' ? $e['description'] : $e['event_type'];
            }
            break;
        case 'Ort':
        case 'Archiv':
            $table = $objTyp === 'Ort' ? 'places' : 'repositories';
            $st = $pdo->prepare("SELECT name FROM $table WHERE id = ?");
            $st->execute([$id]);
            if ($r = $st->fetch()) {
                $name = $r['name'];
            }
            break;
        case 'Quelle':
        case 'Medium':
            $table = $objTyp === 'Quelle' ? 'sources' : 'media';
            $st = $pdo->prepare("SELECT title, description FROM $table WHERE id = ?");
            $st->execute([$id]);
            if ($r = $st->fetch()) {
                $name = $r['title'] !== '' ? $r['title'] : (string)$r['description'];
                if (mb_strlen($name) > 80) {
                    $name = mb_substr($name, 0, 80) . '…';
                }
            }
            break;
        case 'Notiz':
            $st = $pdo->prepare('SELECT text FROM notes WHERE id = ?');
            $st->execute([$id]);
            if ($r = $st->fetch()) {
                $name = trim(preg_replace('/\s+/u', ' ', (string)$r['text']));
                if (mb_strlen($name) > 80) {
                    $name = mb_substr($name, 0, 80) . '…';
                }
                if ($name === '') {
                    $name = null;
                }
            }
            break;
    }
    return $cache[$key] = ($name !== '' ? $name : null);
}

/* ------------------------------------------------------------- Pagination */

/**
 * Kompakte Seitennavigation wie im Web ueblich:
 * Zurueck/Weiter-Buttons, Seitenfenster (aktuelle Seite +/-2, erste und
 * letzte Seite) mit Auslassungszeichen und Anzeige "Seite X von Y".
 * Bei $pageCount < 2 wird ein leerer String geliefert.
 * $href: callable(int $page): string — baut den Link fuer eine Seite.
 */
function pager_nav(int $page, int $pageCount, callable $href): string
{
    if ($pageCount < 2) {
        return '';
    }
    $page = max(1, min($page, $pageCount));

    $out  = '<nav class="pagination" aria-label="' . e(L('common.page_nav')) . '">';
    if ($page > 1) {
        $out .= '<a href="' . e($href($page - 1)) . '">&laquo; ' . e(L('common.page_prev')) . '</a>';
    }

    // Seitenfenster: erste + letzte Seite und aktuelles +/-2, aufsteigend
    $pages = [1, $pageCount];
    for ($p = $page - 2; $p <= $page + 2; $p++) {
        if ($p >= 1 && $p <= $pageCount) {
            $pages[] = $p;
        }
    }
    sort($pages);
    $pages = array_values(array_unique($pages));

    $prev = 0;
    foreach ($pages as $p) {
        if ($prev > 0 && $p > $prev + 1) {
            $out .= '<span class="page-gap">&hellip;</span>';
        }
        if ($p === $page) {
            $out .= '<span class="current">' . $p . '</span>';
        } else {
            $out .= '<a href="' . e($href($p)) . '">' . $p . '</a>';
        }
        $prev = $p;
    }

    if ($page < $pageCount) {
        $out .= '<a href="' . e($href($page + 1)) . '">' . e(L('common.page_next')) . ' &raquo;</a>';
    }
    $out .= '<span class="page-info">' . e(L('common.page_of', (string)$page, (string)$pageCount)) . '</span>';
    $out .= '</nav>';
    return $out;
}

/* ------------------------------------------------------------- Security-Header */

/* ============================================================
 * sync_handles: WebSync-Handle-Zuordnungen pflegen und aufraeumen
 * ============================================================ */

/** Bekannte ref_type-Werte und zugehoerige Objekttabellen. */
function sync_handles_ref_types(): array
{
    return [
        'person'     => 'people',
        'family'     => 'families',
        'event'      => 'events',
        'place'      => 'places',
        'citation'   => 'citations',
        'source'     => 'sources',
        'repository' => 'repositories',
        'note'       => 'notes',
        'media'      => 'media',
        'tag'        => 'tags',
    ];
}

/** ref_type fuer einen Tabellennamen (z. B. people => person). */
function sync_handles_ref_type_for_table(string $table): string
{
    $map = array_flip(sync_handles_ref_types());
    $key = strtolower(trim($table));
    return isset($map[$key]) ? (string)$map[$key] : '';
}

/** ref_type oder Tabellenname auf einen gueltigen ref_type normalisieren. */
function sync_handles_normalize_ref_type(string $value): string
{
    $v = strtolower(trim($value));
    if ($v === '') {
        return '';
    }
    $types = sync_handles_ref_types();
    if (isset($types[$v])) {
        return $v;
    }
    return sync_handles_ref_type_for_table($v);
}

/**
 * Schema und Index von sync_handles sicherstellen:
 * - kompaktere ref_type-Spalte (VARCHAR(16))
 * - gramps_id mindestens VARCHAR(100) (Events erlauben lange IDs)
 * - deckender Index idx_gid (gramps_id, handle) fuer WebSync-/JSONL-Lookups
 * Idempotent; DDL laeuft nur, wenn etwas fehlt.
 */
function sync_handles_ensure_schema(?PDO $pdo = null, bool $force = false): void
{
    static $done = [];
    $pdo = $pdo ?: db();
    $key = spl_object_id($pdo);
    if (!$force && !empty($done[$key])) {
        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `sync_handles` (
            `handle` varchar(64) NOT NULL,
            `gramps_id` varchar(100) NOT NULL,
            `ref_type` varchar(16) NOT NULL DEFAULT \'\',
            `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
            PRIMARY KEY (`handle`),
            KEY `idx_gid` (`gramps_id`, `handle`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
    );

    $clauses = [];
    $col = $pdo->query("SHOW COLUMNS FROM `sync_handles` LIKE 'gramps_id'")->fetch(PDO::FETCH_ASSOC);
    if ($col && preg_match('/^varchar\((\d+)\)/i', (string)$col['Type'], $m) && (int)$m[1] < 100) {
        $clauses[] = 'MODIFY `gramps_id` VARCHAR(100) NOT NULL';
    }
    $col = $pdo->query("SHOW COLUMNS FROM `sync_handles` LIKE 'ref_type'")->fetch(PDO::FETCH_ASSOC);
    if ($col && preg_match('/^varchar\((\d+)\)/i', (string)$col['Type'], $m) && (int)$m[1] > 16) {
        $maxRef = (int)$pdo->query('SELECT COALESCE(MAX(CHAR_LENGTH(`ref_type`)), 0) FROM `sync_handles`')->fetchColumn();
        if ($maxRef <= 16) {
            $clauses[] = 'MODIFY `ref_type` VARCHAR(16) NOT NULL DEFAULT \'\'';
        }
    }

    $indexRows = $pdo->query('SHOW INDEX FROM `sync_handles`')->fetchAll(PDO::FETCH_ASSOC);
    $byName = [];
    foreach ($indexRows as $r) {
        $byName[(string)$r['Key_name']][(int)$r['Seq_in_index']] = (string)$r['Column_name'];
    }
    $hasCovering = false;
    foreach ($byName as $cols) {
        ksort($cols);
        if (array_values($cols) === ['gramps_id', 'handle']) {
            $hasCovering = true;
            break;
        }
    }
    if (!$hasCovering) {
        if (isset($byName['idx_gid'])) {
            $clauses[] = 'DROP INDEX `idx_gid`';
            $clauses[] = 'ADD INDEX `idx_gid` (`gramps_id`, `handle`)';
        } else {
            $clauses[] = 'ADD INDEX `idx_gid` (`gramps_id`, `handle`)';
        }
    }
    if ($clauses !== []) {
        $pdo->exec('ALTER TABLE `sync_handles` ' . implode(', ', $clauses));
    }
    $done[$key] = true;
}

/** Handle-Zuordnungen fuer eine Menge gramps_ids eines Objekttyps entfernen. */
function sync_handles_delete_many(PDO $pdo, string $typeOrTable, array $grampsIds): int
{
    $gids = [];
    foreach ($grampsIds as $g) {
        $g = (string)$g;
        if ($g !== '') {
            $gids[$g] = true;
        }
    }
    $gids = array_keys($gids);
    if ($gids === []) {
        return 0;
    }
    $refType = sync_handles_normalize_ref_type($typeOrTable);
    $total = 0;
    try {
        foreach (array_chunk($gids, 400) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            if ($refType !== '') {
                $st = $pdo->prepare('DELETE FROM `sync_handles` WHERE `ref_type` = ? AND `gramps_id` IN (' . $in . ')');
                $st->execute(array_merge([$refType], $chunk));
            } else {
                $st = $pdo->prepare('DELETE FROM `sync_handles` WHERE `gramps_id` IN (' . $in . ')');
                $st->execute($chunk);
            }
            $total += $st->rowCount();
        }
    } catch (Throwable $e) {
        return 0;
    }
    return $total;
}

/** Handle-Zuordnung fuer ein einzelnes Objekt entfernen. */
function sync_handles_delete_for_object(PDO $pdo, string $typeOrTable, string $grampsId): int
{
    return sync_handles_delete_many($pdo, $typeOrTable, [$grampsId]);
}

/**
 * Verwaiste, doppelte und unbekannte Handle-Zuordnungen bereinigen.
 * Objekte im Papierkorb werden geschont, damit ein Wiederherstellen das
 * urspruengliche Handle behaelt; endgueltiges Loeschen entfernt es gezielt.
 * Rueckgabe: removed, orphans, duplicates, unknown, empty_kept, by_type, errors.
 */
function sync_handles_cleanup(?PDO $pdo = null): array
{
    $pdo = $pdo ?: db();
    $out = [
        'ok' => true, 'removed' => 0, 'orphans' => 0, 'duplicates' => 0,
        'unknown' => 0, 'empty_kept' => 0, 'by_type' => [], 'errors' => [],
        'ran_at' => date('Y-m-d H:i:s'),
    ];
    if (!$pdo->inTransaction()) {
        try {
            sync_handles_ensure_schema($pdo);
        } catch (Throwable $e) {
            $out['ok'] = false;
            $out['errors'][] = 'schema: ' . $e->getMessage();
            return $out;
        }
    }
    $refTypes = sync_handles_ref_types();
    $hasTrash = false;
    try {
        $pdo->query('SELECT 1 FROM `trash` LIMIT 0');
        $hasTrash = true;
    } catch (Throwable $e) {
        $hasTrash = false;
    }

    foreach ($refTypes as $rt => $table) {
        try {
            $sql = 'DELETE sh FROM `sync_handles` sh
                    LEFT JOIN `' . $table . '` t ON t.`gramps_id` = sh.`gramps_id`
                    WHERE sh.`ref_type` = ? AND sh.`gramps_id` <> \'\' AND t.`gramps_id` IS NULL';
            if ($hasTrash) {
                $sql .= ' AND NOT EXISTS (SELECT 1 FROM `trash` tr
                             WHERE tr.`gramps_id` = sh.`gramps_id` AND tr.`gramps_id` <> \'\')';
            }
            $st = $pdo->prepare($sql);
            $st->execute([$rt]);
            $n = $st->rowCount();
            if ($n > 0) {
                $out['by_type'][$rt] = ($out['by_type'][$rt] ?? 0) + $n;
                $out['orphans'] += $n;
            }
            // ID-lose Objekte (z. B. Events mit gramps_id='') sind ueber
            // gramps_id nicht zuordenbar: Zeilen behalten, solange es
            // mindestens ein solches Objekt in der Tabelle gibt.
            $hasEmpty = (bool)$pdo->query(
                'SELECT 1 FROM `' . $table . '` WHERE `gramps_id` = \'\' LIMIT 1'
            )->fetchColumn();
            if ($hasEmpty) {
                $cnt = (int)$pdo->query(
                    'SELECT COUNT(*) FROM `sync_handles` WHERE `ref_type` = ' . $pdo->quote($rt)
                    . ' AND `gramps_id` = \'\''
                )->fetchColumn();
                $out['empty_kept'] += $cnt;
            } else {
                $st = $pdo->prepare('DELETE FROM `sync_handles` WHERE `ref_type` = ? AND `gramps_id` = \'\'');
                $st->execute([$rt]);
                $n = $st->rowCount();
                if ($n > 0) {
                    $out['by_type'][$rt] = ($out['by_type'][$rt] ?? 0) + $n;
                    $out['orphans'] += $n;
                }
            }
        } catch (Throwable $e) {
            $out['errors'][] = $rt . ': ' . $e->getMessage();
        }
    }

    // Unbekannte/leere ref_type-Werte sind nicht aufloesbar und werden entfernt.
    try {
        $ph = implode(',', array_fill(0, count($refTypes), '?'));
        $st = $pdo->prepare('DELETE FROM `sync_handles` WHERE `ref_type` NOT IN (' . $ph . ')');
        $st->execute(array_keys($refTypes));
        $out['unknown'] = $st->rowCount();
    } catch (Throwable $e) {
        $out['errors'][] = 'unknown: ' . $e->getMessage();
    }

    // Mehrere Handles fuer dieselbe gramps_id: neuestes Handle behalten.
    try {
        $dupGids = $pdo->query(
            'SELECT `gramps_id` FROM `sync_handles` WHERE `gramps_id` <> \'\'
              GROUP BY `gramps_id` HAVING COUNT(*) > 1'
        )->fetchAll(PDO::FETCH_COLUMN);
        if ($dupGids !== []) {
            $del = $pdo->prepare('DELETE FROM `sync_handles` WHERE `handle` = ?');
            foreach ($dupGids as $gid) {
                $st = $pdo->prepare(
                    'SELECT `handle` FROM `sync_handles` WHERE `gramps_id` = ?
                      ORDER BY `updated_at` DESC, `handle` DESC'
                );
                $st->execute([$gid]);
                $handles = $st->fetchAll(PDO::FETCH_COLUMN);
                array_shift($handles);
                foreach ($handles as $h) {
                    $del->execute([(string)$h]);
                    if ($del->rowCount() > 0) {
                        $out['duplicates']++;
                    }
                }
            }
        }
    } catch (Throwable $e) {
        $out['errors'][] = 'duplicates: ' . $e->getMessage();
    }

    $out['removed'] = $out['orphans'] + $out['unknown'] + $out['duplicates'];
    $out['ok'] = $out['errors'] === [];
    return $out;
}

/* ============================================================
 * Startseiten-Caching (Statistik, Jahrestage, Hauptperson, Blog)
 * ============================================================ */

function index_stats_cached(PDO $pdo, bool $restricted): array
{
    $key = 'index:stats:' . ($restricted ? '1' : '0');
    return (array)app_cache_remember($key, 300, static function () use ($pdo, $restricted): array {
        $counts = [];
        foreach (list_types() as $key => $cfg) {
            $countSql = 'SELECT COUNT(*) c FROM ' . $cfg['table'];
            if ($restricted) {
                $cond = '';
                if ($key === 'people') {
                    $cond = 'NOT ' . privacy_living_sql('');
                } elseif ($key === 'families') {
                    $cond = privacy_partner_condition_sql('families.husband_id', 'families.wife_id');
                } elseif ($key === 'events') {
                    $cond = privacy_event_condition_sql('events.id');
                } elseif ($key === 'citations') {
                    $cond = privacy_citation_condition_sql('citations.person_id', 'citations.event_id');
                } elseif ($key === 'notes') {
                    $cond = privacy_note_condition_sql('notes.id', 'notes.person_id');
                } elseif ($key === 'media') {
                    $cond = privacy_media_condition_sql('media.id', 'media.person_id');
                }
                if ($cond !== '') {
                    $countSql .= ' WHERE ' . $cond;
                }
            }
            $counts[$key] = (int)$pdo->query($countSql)->fetch()['c'];
        }
        return $counts;
    });
}

function index_main_person_cached(PDO $pdo, bool $restricted): ?array
{
    $key = 'index:main:' . ($restricted ? '1' : '0');
    $row = app_cache_remember($key, 300, static function () use ($pdo, $restricted): ?array {
        $main = $pdo->query('SELECT * FROM people WHERE is_main = 1 LIMIT 1')->fetch();
        if (!$main) {
            $main = $pdo->query('SELECT * FROM people ORDER BY id LIMIT 1')->fetch();
        }
        if (!$main) {
            return null;
        }
        if ($restricted && person_is_living($main)) {
            return null;
        }
        return $main;
    });
    return is_array($row) ? $row : null;
}

function index_anniversaries_cached(PDO $pdo, bool $restricted, int $month, int $day, int $limit = 100): array
{
    $key = 'index:anniv:' . date('Y-m-d') . ':' . ($restricted ? '1' : '0') . ':' . $month . ':' . $day . ':' . $limit;
    return (array)app_cache_remember($key, 600, static function () use ($pdo, $restricted, $month, $day, $limit): array {
        $where = "((birth_date IS NOT NULL AND MONTH(birth_date) = ? AND DAY(birth_date) = ?)
                OR (death_date IS NOT NULL AND MONTH(death_date) = ? AND DAY(death_date) = ?))";
        if ($restricted) {
            $where .= ' AND NOT ' . privacy_living_sql('');
        }
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM people WHERE ' . $where);
        $stmt->execute([$month, $day, $month, $day]);
        $total = (int)$stmt->fetchColumn();
        $rows = [];
        if ($total > 0) {
            $stmt = $pdo->prepare(
                'SELECT given_name, surname, prefix,
                        birth_date, death_date, birth_place, death_place
                   FROM people
                  WHERE ' . $where . '
                  ORDER BY birth_date
                  LIMIT ' . max(0, (int)$limit)
            );
            $stmt->execute([$month, $day, $month, $day]);
            $rows = $stmt->fetchAll();
        }
        return ['total' => $total, 'rows' => $rows];
    });
}

function index_latest_post_cached(PDO $pdo): ?array
{
    $row = app_cache_remember('index:latest_post', 300, static function () use ($pdo): ?array {
        $r = $pdo->query('SELECT * FROM blog_posts ORDER BY published_at DESC LIMIT 1')->fetch();
        return $r ?: null;
    });
    return is_array($row) ? $row : null;
}

function index_recent_changes_cached(PDO $pdo, bool $restricted): array
{
    if ($restricted) {
        return [];
    }
    return (array)app_cache_remember('index:recent_changes', 120, static function () use ($pdo): array {
        return $pdo->query('SELECT * FROM changes ORDER BY changed_at DESC LIMIT 8')->fetchAll();
    });
}
/** Inline-SVG-Icon aus dem lokalen Sprite (assets/img/icons.svg). */
function ui_icon(string $name, int $size = 18, string $class = 'ui-icon'): string
{
    $name = preg_replace('/[^a-z0-9_-]/', '', strtolower($name));
    if ($name === '') {
        return '';
    }
    return '<svg class="' . e($class) . '" width="' . (int)$size . '" height="' . (int)$size
        . '" aria-hidden="true" focusable="false"><use href="assets/img/icons.svg#i-' . e($name) . '"></use></svg>';
}

/**
 * Setzt die HTTP-Security-Header fuer alle Web-Antworten.
 * Wird beim Laden dieser Datei automatisch aufgerufen (nicht bei CLI).
 * Strikte CSP ohne 'unsafe-inline': Skripte/Styles nur von eigenen Dateien
 * ('self'); Inline-Skripte, Inline-Event-Handler und Inline-Styles sind
 * unzulaessig. Dynamische Styles werden per CSSOM in assets/js/site.js
 * gesetzt, externe Fonts/Frames/Objekte bleiben ausgeschlossen.
 */
function send_security_headers(): void
{
    static $sent = false;
    if ($sent || PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    $sent = true;

    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('X-XSS-Protection: 0');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');

    $csp = "default-src 'self'; "
         . "base-uri 'self'; "
         . "form-action 'self'; "
         . "frame-ancestors 'self'; "
         . "object-src 'none'; "
         . "script-src 'self'; "
         . "script-src-attr 'none'; "
         . "style-src 'self'; "
         . "style-src-attr 'none'; "
         . "font-src 'self' data:; "
         . "img-src 'self' data: blob: https://tile.openstreetmap.org https://*.tile.openstreetmap.org; "
         . "media-src 'self' blob:; "
         . "connect-src 'self'";
    header('Content-Security-Policy: ' . $csp);

    if (function_exists('is_https_request') && is_https_request()) {
        header('Strict-Transport-Security: max-age=31536000');
    }
}

perf_request_start();
send_security_headers();

require_once __DIR__ . '/monitoring_lib.php';
