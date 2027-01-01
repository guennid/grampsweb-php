<?php
/**
 * Monitoring: zentrales Fehlerlog, PHP-/Datenbank-Status, Import-Worker,
 * Medien-Waisen (Dry-Run) und Health-Checks.
 */

/** Legt die Tabelle app_errors bei Bedarf an. */
function app_errors_ensure_schema(?PDO $pdo = null): void
{
    static $done = [];
    $pdo = $pdo ?: db();
    $key = spl_object_id($pdo);
    if (!empty($done[$key])) {
        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `app_errors` (
            `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
            `created_at` datetime NOT NULL DEFAULT current_timestamp(),
            `level` varchar(20) NOT NULL DEFAULT \'error\',
            `source` varchar(100) NOT NULL DEFAULT \'\',
            `message` text NOT NULL,
            `context` text,
            `request_uri` varchar(500) NOT NULL DEFAULT \'\',
            `user_id` int(10) unsigned DEFAULT NULL,
            `ip` varchar(45) NOT NULL DEFAULT \'\',
            `file` varchar(255) NOT NULL DEFAULT \'\',
            `line` int(10) unsigned DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_app_errors_time` (`created_at`),
            KEY `idx_app_errors_level` (`level`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
    );
    $done[$key] = true;
}

/** Geschuetzter Ordner fuer das zentrale Datei-Fehlerlog (mit .htaccess). */
function app_log_dir(): string
{
    static $dir = null;
    if ($dir !== null) {
        return $dir;
    }
    $candidates = [];
    if (defined('APP_LOG_DIR') && APP_LOG_DIR !== '') {
        $candidates[] = APP_LOG_DIR;
    }
    $candidates[] = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'grampsweb-logs';
    foreach ($candidates as $cand) {
        if (!is_dir($cand)) {
            @mkdir($cand, 0775, true);
        }
        if (is_dir($cand) && is_writable($cand)) {
            $ht = $cand . DIRECTORY_SEPARATOR . '.htaccess';
            if (!is_file($ht)) {
                @file_put_contents(
                    $ht,
                    "# Kein direkter Web-Zugriff auf Fehlerlogs\n"
                    . "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
                    . "<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n"
                );
            }
            $dir = rtrim($cand, '/\\');
            return $dir;
        }
    }
    $dir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'grampsweb-logs';
    @mkdir($dir, 0775, true);
    return $dir;
}

/** Datei rotieren, wenn sie mit der neuen Zeile das Limit ueberschreitet. */
function app_log_rotate_file(string $file, int $incomingBytes, ?int $maxBytes = null, ?int $keep = null): void
{
    $maxBytes = $maxBytes ?? (defined('APP_LOG_FILE_MAX_BYTES') ? (int)APP_LOG_FILE_MAX_BYTES : 1048576);
    $keep     = $keep ?? (defined('APP_LOG_FILE_KEEP') ? (int)APP_LOG_FILE_KEEP : 5);
    if (!is_file($file)) {
        return;
    }
    $size = (int)@filesize($file);
    if ($maxBytes <= 0 || $size + $incomingBytes <= $maxBytes) {
        return;
    }
    if ($keep <= 0) {
        @unlink($file);
        return;
    }
    for ($i = $keep; $i >= 1; $i--) {
        $src = $file . '.' . $i;
        if (!is_file($src)) {
            continue;
        }
        if ($i === $keep) {
            @unlink($src);
        } else {
            @rename($src, $file . '.' . ($i + 1));
        }
    }
    @rename($file, $file . '.1');
}

/**
 * Zeile an das rotierende Datei-Fehlerlog anhaengen.
 * Rueckgabe false, wenn die Datei nicht geschrieben werden konnte.
 */
function app_log_file_write(string $line, ?string $file = null, ?int $maxBytes = null, ?int $keep = null): bool
{
    if ($file === null || $file === '') {
        $file = app_log_dir() . DIRECTORY_SEPARATOR . 'error.log';
    }
    $dir = dirname($file);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $line = str_replace(["\r", "\n"], ' ', $line);
    app_log_rotate_file($file, strlen($line) + 1, $maxBytes, $keep);
    return @file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX) !== false;
}

/**
 * Datenbank-Fehlerlog rotieren: alte Eintraege nach Aufbewahrungsfrist
 * entfernen und die Gesamtzahl auf APP_LOG_MAX_ROWS begrenzen.
 */
function app_errors_rotate(PDO $pdo, ?int $maxRows = null, ?int $retentionDays = null): int
{
    $maxRows       = $maxRows ?? (defined('APP_LOG_MAX_ROWS') ? (int)APP_LOG_MAX_ROWS : 2000);
    $retentionDays = $retentionDays ?? (defined('APP_LOG_RETENTION_DAYS') ? (int)APP_LOG_RETENTION_DAYS : 90);
    $deleted = 0;
    try {
        if ($retentionDays > 0) {
            $days = max(1, $retentionDays);
            $st = $pdo->prepare('DELETE FROM app_errors WHERE created_at < DATE_SUB(NOW(), INTERVAL ' . $days . ' DAY)');
            $st->execute();
            $deleted += $st->rowCount();
        }
        if ($maxRows > 0) {
            $count = (int)$pdo->query('SELECT COUNT(*) FROM app_errors')->fetchColumn();
            if ($count > $maxRows) {
                $excess = $count - $maxRows;
                $st = $pdo->exec('DELETE FROM app_errors ORDER BY id ASC LIMIT ' . (int)$excess);
                $deleted += (int)$st;
            }
        }
    } catch (Throwable $e) {
        // Rotation darf das Logging nie stoeren
    }
    return $deleted;
}

/**
 * Zentralen Fehlereintrag schreiben (DB-Log + rotierende Datei). Faellt bei
 * DB-Problemen auf das Datei-/native PHP-Errorlog zurueck und wirft niemals
 * selbst eine Exception.
 */
function app_log(
    string $level,
    string $source,
    string $message,
    array $context = [],
    ?Throwable $e = null,
    ?string $file = null,
    ?int $line = null
): void {
    if (!empty($GLOBALS['app_logging_in_progress'])) {
        return;
    }
    $GLOBALS['app_logging_in_progress'] = true;
    try {
        $level = strtolower(trim($level));
        if (!in_array($level, ['debug', 'info', 'warning', 'error', 'critical'], true)) {
            $level = 'error';
        }
        $source = mb_substr(trim($source) !== '' ? trim($source) : 'app', 0, 100);
        if ($e !== null) {
            if ($file === null || $file === '') {
                $file = $e->getFile();
                $line = $e->getLine();
            }
            $ctx = $context;
            $ctx['exception'] = get_class($e);
            $ctx['exception_file'] = $e->getFile();
            $ctx['exception_line'] = $e->getLine();
            $context = $ctx;
            if ($message === '') {
                $message = get_class($e) . ': ' . $e->getMessage();
            }
        }
        $message = trim($message) !== '' ? trim($message) : '(leere Fehlermeldung)';
        if (mb_strlen($message) > 10000) {
            $message = mb_substr($message, 0, 10000) . '…';
        }
        $logLine = '[' . date('Y-m-d H:i:s') . '] [' . $level . '] [' . $source . '] ' . $message
                 . (($file !== null && $file !== '') ? ' @ ' . $file . ':' . (int)$line : '');
        $fileLogged = app_log_file_write($logLine);
        $ctxJson = null;
        if ($context) {
            $encoded = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $ctxJson = $encoded === false ? null : $encoded;
        }
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
        if (mb_strlen($uri) > 500) {
            $uri = mb_substr($uri, 0, 500);
        }
        $uid = null;
        if (isset($_SESSION['user_id']) && (int)$_SESSION['user_id'] > 0) {
            $uid = (int)$_SESSION['user_id'];
        }
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $file = $file !== null ? mb_substr((string)$file, 0, 255) : '';
        $lineNo = $line !== null && $line > 0 ? (int)$line : null;
        try {
            $pdo = db();
            app_errors_ensure_schema($pdo);
            $st = $pdo->prepare(
                'INSERT INTO app_errors
                    (created_at, level, source, message, context, request_uri, user_id, ip, file, line)
                 VALUES (NOW(), ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([$level, $source, $message, $ctxJson, $uri, $uid, $ip, $file, $lineNo]);
            app_errors_rotate($pdo);
        } catch (Throwable $dbErr) {
            // Fallback ins native PHP-Errorlog, falls auch die Datei nicht schreibbar ist
            if (!$fileLogged) {
                @error_log('[grampsweb] ' . $level . ' [' . $source . '] ' . $message
                    . ($file !== '' ? ' @ ' . $file . ':' . (int)$lineNo : ''));
            }
        }
    } catch (Throwable $ignored) {
        // Logging darf niemals den Request abbrechen
    } finally {
        $GLOBALS['app_logging_in_progress'] = false;
    }
}

/** PHP-Fehlerhandler: protokolliert Warnungen/Fehler zusaetzlich zentral. */
function app_error_handler(int $errno, string $errstr, string $errfile = '', int $errline = 0): bool
{
    if (!(error_reporting() & $errno)) {
        return false; // unterdrueckte Fehler nicht protokollieren
    }
    static $seen = [];
    $map = [
        E_WARNING => 'warning',
        E_USER_WARNING => 'warning',
        E_USER_ERROR => 'error',
        E_RECOVERABLE_ERROR => 'error',
    ];
    if (isset($map[$errno])) {
        $key = $errno . '|' . $errfile . '|' . $errline . '|' . $errstr;
        if (!isset($seen[$key])) {
            $seen[$key] = true;
            app_log($map[$errno], 'php', $errstr, ['errno' => $errno], null, $errfile, $errline);
        }
    }
    // In Produktion wurden Fehler bereits zentral protokolliert und sollen
    // nicht zusaetzlich von PHP ausgegeben/dupliziert werden.
    return app_is_production();
}

/** API-Aufruf (JSON statt HTML-Fehlerseite)? */
function app_is_api_request(): bool
{
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
    return strpos($uri, '/api/') !== false
        || strpos((string)($_SERVER['SCRIPT_NAME'] ?? ''), '/api/') !== false;
}

/** Saubere, generische HTML-Fehlerseite (404/403/500) ohne interne Details. */
function app_error_document(int $status = 500, ?string $title = null, ?string $message = null): string
{
    if ($title === null) {
        if ($status === 404) {
            $title = L('error.title_404');
        } elseif ($status === 403) {
            $title = L('error.title_403');
        } else {
            $title = L('error.title');
        }
    }
    if ($message === null) {
        if ($status === 404) {
            $message = L('error.body_404');
        } elseif ($status === 403) {
            $message = L('error.body_403');
        } else {
            $message = L('error.body');
        }
    }
    $cssFile = dirname(__DIR__) . '/assets/css/style.css';
    $ver = is_file($cssFile) ? (string)filemtime($cssFile) : '1';
    return '<!DOCTYPE html><html lang="' . e(current_lang()) . '"><head><meta charset="utf-8">'
         . '<meta name="viewport" content="width=device-width, initial-scale=1">'
         . '<meta name="robots" content="noindex, nofollow">'
         . '<title>' . e($title) . ' &middot; ' . e(SITE_NAME) . '</title>'
         . '<link rel="stylesheet" href="assets/css/style.css?v=' . e($ver) . '"></head>'
         . '<body class="login-body"><main class="login-card u-text-align-center">'
         . '<p class="mono u-color-text-dim u-margin-0">' . (int)$status . '</p>'
         . '<h1>' . e($title) . '</h1>'
         . '<p class="u-color-text-dim">' . e($message) . '</p>'
         . '<p><a class="btn" href="index.php">' . e(L('error.back_home')) . '</a></p>'
         . '</main></body></html>';
}

/** Unbehandelte Exceptions protokollieren und eine neutrale Antwort senden. */
function app_exception_handler(Throwable $e): void
{
    $GLOBALS['app_exception_handled'] = true;
    app_log('critical', 'php', get_class($e) . ': ' . $e->getMessage(), [], $e);
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
        fwrite(STDERR, 'Uncaught ' . get_class($e) . ': ' . $e->getMessage() . "\n");
        exit(1);
    }
    if (!headers_sent()) {
        http_response_code(500);
        header('X-Robots-Tag: noindex, nofollow');
    }
    if (app_is_api_request()) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['error' => 'Interner Serverfehler']);
        return;
    }
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
    }
    echo app_error_document(500);
}

/** Shutdown-Handler fuer fatale Fehler (E_ERROR, Parse-Fehler usw.). */
function app_shutdown_handler(): void
{
    if (!empty($GLOBALS['app_exception_handled'])) {
        return;
    }
    $err = error_get_last();
    if (!$err) {
        return;
    }
    $fatal = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
    if (!in_array((int)($err['type'] ?? 0), $fatal, true)) {
        return;
    }
    app_log(
        'critical',
        'php',
        'Fatal: ' . (string)($err['message'] ?? '?'),
        ['type' => (int)($err['type'] ?? 0)],
        null,
        (string)($err['file'] ?? ''),
        (int)($err['line'] ?? 0)
    );
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
        return;
    }
    if (!headers_sent()) {
        http_response_code(500);
        header('X-Robots-Tag: noindex, nofollow');
        if (app_is_api_request()) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'Interner Serverfehler']);
        } else {
            header('Content-Type: text/html; charset=utf-8');
            echo app_error_document(500);
        }
    }
}

/** Handler einmalig registrieren (nur fuer Web-Requests, nicht CLI/Tests). */
function app_register_error_handlers(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
        return;
    }
    set_error_handler('app_error_handler');
    set_exception_handler('app_exception_handler');
    register_shutdown_function('app_shutdown_handler');
}

/* ---------------------------------------------------------------- Status */

function monitoring_format_bytes(int $bytes): string
{
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    if ($bytes < 1048576) {
        return number_format($bytes / 1024, 1, ',', '.') . ' KB';
    }
    if ($bytes < 1073741824) {
        return number_format($bytes / 1048576, 2, ',', '.') . ' MB';
    }
    return number_format($bytes / 1073741824, 2, ',', '.') . ' GB';
}

/** PHP-/Server-Informationen und Extensions. */
function monitoring_php_info(): array
{
    $required = ['pdo_mysql', 'mbstring', 'xmlreader', 'zlib', 'json'];
    $optional = ['zip', 'fileinfo', 'openssl', 'curl', 'gd', 'imagick'];
    $loaded = array_map('strtolower', get_loaded_extensions());
    $ext = [];
    foreach (array_merge($required, $optional) as $name) {
        if (!isset($ext[$name])) {
            $ext[$name] = [
                'name' => $name,
                'loaded' => in_array(strtolower($name), $loaded, true),
                'required' => in_array($name, $required, true),
            ];
        }
    }
    return [
        'version' => PHP_VERSION,
        'sapi' => PHP_SAPI,
        'memory_limit' => (string)ini_get('memory_limit'),
        'max_execution_time' => (string)ini_get('max_execution_time'),
        'upload_max_filesize' => (string)ini_get('upload_max_filesize'),
        'post_max_size' => (string)ini_get('post_max_size'),
        'extensions' => array_values($ext),
    ];
}

/** Datenbankgroesse und groesste Tabellen. */
function monitoring_db_size(PDO $pdo): array
{
    $out = ['name' => '', 'total' => 0, 'data' => 0, 'index' => 0, 'tables' => 0, 'top' => [], 'counts' => []];
    try {
        $out['name'] = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
        $row = $pdo->query(
            'SELECT COUNT(*) AS tables,
                    COALESCE(SUM(data_length), 0) AS data_bytes,
                    COALESCE(SUM(index_length), 0) AS index_bytes,
                    COALESCE(SUM(data_length + index_length), 0) AS total_bytes
               FROM information_schema.TABLES
              WHERE TABLE_SCHEMA = DATABASE()'
        )->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $out['tables'] = (int)$row['tables'];
            $out['data'] = (int)$row['data_bytes'];
            $out['index'] = (int)$row['index_bytes'];
            $out['total'] = (int)$row['total_bytes'];
        }
        $st = $pdo->query(
            'SELECT TABLE_NAME, TABLE_ROWS, data_length, index_length,
                    (data_length + index_length) AS total_bytes
               FROM information_schema.TABLES
              WHERE TABLE_SCHEMA = DATABASE()
              ORDER BY total_bytes DESC
              LIMIT 10'
        );
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out['top'][] = [
                'name' => (string)$r['TABLE_NAME'],
                'rows' => (int)$r['TABLE_ROWS'],
                'data' => (int)$r['data_length'],
                'index' => (int)$r['index_length'],
                'total' => (int)$r['total_bytes'],
            ];
        }
        foreach (['people', 'families', 'events', 'places', 'sources', 'citations', 'media', 'users'] as $t) {
            try {
                $out['counts'][$t] = (int)$pdo->query('SELECT COUNT(*) FROM `' . $t . '`')->fetchColumn();
            } catch (Throwable $e) {
                $out['counts'][$t] = null;
            }
        }
    } catch (Throwable $e) {
        $out['error'] = $e->getMessage();
    }
    return $out;
}

/** Import-Jobs, Worker-/Cron-Letztlauf und haengende Jobs. */
function monitoring_jobs_status(PDO $pdo): array
{
    $out = [
        'counts' => ['queued' => 0, 'running' => 0, 'done' => 0, 'failed' => 0],
        'recent' => [],
        'last_run' => setting_get('import_worker_last_run', ''),
        'last_mode' => setting_get('import_worker_last_mode', ''),
        'stale' => 0,
        'error' => '',
    ];
    try {
        $st = $pdo->query('SELECT status, COUNT(*) AS c FROM import_jobs GROUP BY status');
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = (string)$r['status'];
            if (isset($out['counts'][$k])) {
                $out['counts'][$k] = (int)$r['c'];
            }
        }
        $out['stale'] = (int)$pdo->query(
            "SELECT COUNT(*) FROM import_jobs
              WHERE status = 'running' AND heartbeat_at IS NOT NULL
                AND heartbeat_at < DATE_SUB(NOW(), INTERVAL 90 SECOND)"
        )->fetchColumn();
        $st = $pdo->query(
            'SELECT id, filename, status, phase, processed, current_el, error, created_at, started_at, finished_at, heartbeat_at
               FROM import_jobs ORDER BY id DESC LIMIT 10'
        );
        $out['recent'] = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $out['error'] = $e->getMessage();
    }
    return $out;
}

/** Medien-Waisen ermitteln (reiner Dry-Run, keine Veraenderung). */
function monitoring_media_orphans(PDO $pdo): array
{
    try {
        $res = media_cleanup_orphans($pdo, null, ['dry_run' => true]);
        $res['ok'] = empty($res['errors']);
        return $res;
    } catch (Throwable $e) {
        return ['deleted' => 0, 'moved' => 0, 'bytes' => 0, 'files' => [], 'kept' => 0,
                'errors' => [$e->getMessage()], 'backup_dir' => null, 'dry_run' => true, 'ok' => false];
    }
}

/**
 * Medien-Waisen tatsaechlich aufraeumen (Admin-Aktion).
 * $backup=true verschiebt die Dateien zuerst in einen geschuetzten Backup-Ordner
 * unter dem Log-Verzeichnis; sonst werden sie direkt geloescht.
 */
function monitoring_cleanup_media_orphans(PDO $pdo, bool $backup = true): array
{
    $preview = media_cleanup_orphans($pdo, null, ['dry_run' => true]);
    if (empty($preview['files'])) {
        $preview['dry_run'] = false;
        $preview['backup'] = $backup;
        return $preview;
    }
    $opts = [];
    if ($backup) {
        $base = rtrim(app_log_dir(), '/\\') . DIRECTORY_SEPARATOR . 'media-waisen-' . date('Ymd-His');
        $dir = $base;
        $n = 1;
        while (is_dir($dir)) {
            $dir = $base . '-' . $n;
            $n++;
        }
        $opts['backup_dir'] = $dir;
    }
    $res = media_cleanup_orphans($pdo, null, $opts);
    $res['backup'] = $backup;
    return $res;
}

/** Letzte Fehlerlog-Eintraege inkl. Gesamtzahl. */
function monitoring_error_log(PDO $pdo, int $limit = 50): array
{
    app_errors_ensure_schema($pdo);
    $limit = max(1, min(500, $limit));
    $total = (int)$pdo->query('SELECT COUNT(*) FROM app_errors')->fetchColumn();
    $rows = $pdo->query('SELECT * FROM app_errors ORDER BY id DESC LIMIT ' . $limit)->fetchAll(PDO::FETCH_ASSOC);
    return ['total' => $total, 'rows' => $rows];
}

/** Health-Check (ohne sensible Details). */
function monitoring_health_checks(?PDO $pdo = null, ?string $mediaDir = null): array
{
    $checks = ['database' => false, 'schema' => false, 'media_dir' => false];
    try {
        $pdo = $pdo ?: db();
        $pdo->query('SELECT 1');
        $checks['database'] = true;
        $tables = ['people', 'families', 'users', 'media', 'settings'];
        $placeholders = implode(',', array_fill(0, count($tables), '?'));
        $st = $pdo->prepare(
            'SELECT COUNT(DISTINCT TABLE_NAME) FROM information_schema.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . $placeholders . ')'
        );
        $st->execute($tables);
        $checks['schema'] = ((int)$st->fetchColumn()) === count($tables);
    } catch (Throwable $e) {
        $checks['database'] = false;
        $checks['schema'] = false;
    }
    $dir = ($mediaDir !== null && $mediaDir !== '') ? $mediaDir : (function_exists('media_dir') ? media_dir() : '');
    $checks['media_dir'] = $dir !== '' && is_dir($dir) && is_readable($dir);
    $ok = $checks['database'] && $checks['schema'] && $checks['media_dir'];
    return [
        'status' => $ok ? 'ok' : 'error',
        'time' => date('c'),
        'checks' => $checks,
    ];
}

/**
 * Produktionshinweise (HTTPS, Installer, display_errors, APP_ENV, Logordner).
 * $override erlaubt Tests/Simulationen einzelner Werte.
 */
function monitoring_production_checks(?PDO $pdo = null, ?array $override = null): array
{
    $ctx = $override ?? [];
    $https = array_key_exists('https', $ctx) ? (bool)$ctx['https'] : is_https_request();
    $installer = array_key_exists('installer_exists', $ctx)
        ? (bool)$ctx['installer_exists']
        : is_file(dirname(__DIR__) . '/install.php');
    $env = array_key_exists('app_env', $ctx)
        ? (string)$ctx['app_env']
        : (defined('APP_ENV') ? (string)APP_ENV : 'production');
    $displayRaw = array_key_exists('display_errors', $ctx)
        ? (bool)$ctx['display_errors']
        : in_array(strtolower((string)ini_get('display_errors')), ['1', 'on', 'yes', 'true'], true);
    $logDir = app_log_dir();
    $logWritable = array_key_exists('log_writable', $ctx)
        ? (bool)$ctx['log_writable']
        : (is_dir($logDir) && is_writable($logDir));
    $logFile = $logDir . DIRECTORY_SEPARATOR . 'error.log';

    $items = [
        ['key' => 'https',         'ok' => $https,                              'detail' => $https ? 'HTTPS' : 'HTTP'],
        ['key' => 'installer',     'ok' => !$installer,                        'detail' => $installer ? 'install.php' : ''],
        ['key' => 'environment',   'ok' => strtolower($env) === 'production',  'detail' => $env],
        ['key' => 'display_errors','ok' => !$displayRaw,                       'detail' => $displayRaw ? 'On' : 'Off'],
        ['key' => 'log_dir',       'ok' => $logWritable,                       'detail' => $logDir],
    ];
    $ok = true;
    foreach ($items as $it) {
        if (!$it['ok']) {
            $ok = false;
        }
    }
    return [
        'ok' => $ok,
        'items' => $items,
        'log_file' => $logFile,
        'log_size' => is_file($logFile) ? (int)filesize($logFile) : 0,
        'log_retention_days' => defined('APP_LOG_RETENTION_DAYS') ? (int)APP_LOG_RETENTION_DAYS : 90,
        'log_max_rows' => defined('APP_LOG_MAX_ROWS') ? (int)APP_LOG_MAX_ROWS : 2000,
    ];
}

// Handler fuer Web-Requests automatisch registrieren
app_register_error_handlers();
