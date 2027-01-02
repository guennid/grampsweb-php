<?php
/**
 * Allgemeine Konfiguration fuer den Gramps-Web-Nachbau.
 *
 * Die Datenbank-Verbindungsdaten (DB_HOST, DB_PORT, DB_NAME, DB_USER,
 * DB_PASS, DB_CHARSET) liegen in der eigenen Datei config.db.php und
 * werden vom Installationsassistenten (install.php) geschrieben.
 * Falls diese Datei (noch) fehlt, greifen die XAMPP-Standardwerte.
 */
// Test-/CI-Umgebung: optionale Datenbank-Overrides per Umgebungsvariablen
// (GRAMPS_TEST_DB_NAME, GRAMPS_TEST_DB_HOST, GRAMPS_TEST_DB_PORT,
//  GRAMPS_TEST_DB_USER, GRAMPS_TEST_DB_PASS). Im Normalbetrieb ungesetzt.
$testDbName = getenv('GRAMPS_TEST_DB_NAME');
if (!defined('DB_NAME') && $testDbName !== false && $testDbName !== '') {
    $env = static function (string $key, string $default): string {
        $v = getenv($key);
        return ($v === false || $v === '') ? $default : (string)$v;
    };
    define('DB_HOST', $env('GRAMPS_TEST_DB_HOST', '127.0.0.1'));
    define('DB_PORT', $env('GRAMPS_TEST_DB_PORT', '3306'));
    define('DB_NAME', (string)$testDbName);
    define('DB_USER', $env('GRAMPS_TEST_DB_USER', 'root'));
    $testDbPass = getenv('GRAMPS_TEST_DB_PASS');
    define('DB_PASS', $testDbPass === false ? '' : (string)$testDbPass);
    define('DB_CHARSET', 'utf8mb4');
} elseif (is_file(__DIR__ . '/config.db.php')) {
    require_once __DIR__ . '/config.db.php';
}
if (!defined('DB_HOST'))    { define('DB_HOST', '127.0.0.1'); }
if (!defined('DB_PORT'))    { define('DB_PORT', '3306'); }
if (!defined('DB_NAME'))    { define('DB_NAME', 'grampsweb'); }
if (!defined('DB_USER'))    { define('DB_USER', 'root'); }
if (!defined('DB_PASS'))    { define('DB_PASS', ''); }
if (!defined('DB_CHARSET')) { define('DB_CHARSET', 'utf8mb4'); }

define('SITE_NAME', 'Gramps Web');
define('PER_PAGE', 20);         // Eintraege pro Seite auf den Listenseiten

// Betriebsmodus: 'production' (Standard) oder 'development'
// (per Umgebungsvariable GRAMPS_APP_ENV ueberschreibbar).
if (!defined('APP_ENV')) {
    $appEnvRaw = getenv('GRAMPS_APP_ENV');
    define('APP_ENV', ($appEnvRaw !== false && $appEnvRaw !== '') ? strtolower((string)$appEnvRaw) : 'production');
}
if (!defined('APP_PRODUCTION')) {
    define('APP_PRODUCTION', APP_ENV !== 'development' && APP_ENV !== 'dev');
}
// Zentrales Fehlerlog: Aufbewahrung/Rotation (DB + Fallback-Datei)
if (!defined('APP_LOG_RETENTION_DAYS')) { define('APP_LOG_RETENTION_DAYS', 90); }
if (!defined('APP_LOG_MAX_ROWS'))       { define('APP_LOG_MAX_ROWS', 2000); }
if (!defined('APP_LOG_FILE_MAX_BYTES')) { define('APP_LOG_FILE_MAX_BYTES', 1048576); } // 1 MB
if (!defined('APP_LOG_FILE_KEEP'))      { define('APP_LOG_FILE_KEEP', 5); }
if (!defined('APP_LOG_DIR')) {
    $appLogDirEnv = getenv('GRAMPS_LOG_DIR');
    define('APP_LOG_DIR', ($appLogDirEnv !== false && $appLogDirEnv !== '')
        ? rtrim((string)$appLogDirEnv, '/\\')
        : __DIR__ . '/logs');
}
// Geschuetzter Backup-Ordner (Datenbank-Dump, Medien, Konfiguration als ZIP)
// Geschuetzter Cache-Ordner (Dateicache fuer Startseite, Baum, Statistiken, Exporte)
if (!defined('APP_CACHE_DIR')) {
    $appCacheDirEnv = getenv('GRAMPS_CACHE_DIR');
    define('APP_CACHE_DIR', ($appCacheDirEnv !== false && trim((string)$appCacheDirEnv) !== '')
        ? rtrim((string)$appCacheDirEnv, '/\\')
        : APP_LOG_DIR . '/cache');
}
if (!defined('APP_BACKUP_DIR')) {
    $appBackupDirEnv = getenv('GRAMPS_BACKUP_DIR');
    define('APP_BACKUP_DIR', ($appBackupDirEnv !== false && trim((string)$appBackupDirEnv) !== '')
        ? rtrim((string)$appBackupDirEnv, '/\\')
        : APP_LOG_DIR . '/backups');
}

// Optionale Webserver-Uebernahme fuer Mediendateien:
//   ''                 = PHP-Fallback (Standard, unveraendert)
//   'x-sendfile'       = Apache mod_xsendfile (X-Sendfile: /absoluter/pfad)
//   'x-accel-redirect' = nginx X-Accel-Redirect (benoetigt APP_MEDIA_ACCEL_PREFIX)
// Per Umgebungsvariablen GRAMPS_MEDIA_OFFLOAD / GRAMPS_MEDIA_ACCEL_PREFIX
// oder direkt per define() in config.db.php ueberschreibbar.
if (!defined('APP_MEDIA_OFFLOAD')) {
    $appMediaOffload = getenv('GRAMPS_MEDIA_OFFLOAD');
    define('APP_MEDIA_OFFLOAD', ($appMediaOffload !== false && trim((string)$appMediaOffload) !== '')
        ? strtolower(trim((string)$appMediaOffload)) : '');
}
if (!defined('APP_MEDIA_ACCEL_PREFIX')) {
    $appMediaAccelPrefix = getenv('GRAMPS_MEDIA_ACCEL_PREFIX');
    define('APP_MEDIA_ACCEL_PREFIX', ($appMediaAccelPrefix !== false && trim((string)$appMediaAccelPrefix) !== '')
        ? trim((string)$appMediaAccelPrefix) : '');
}

date_default_timezone_set('Europe/Berlin');