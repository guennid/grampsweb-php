<?php
/**
 * Automatisierter Test fuer Fehlerbehandlung und Produktionsmodus (isoliert, PHP 7.4+):
 * - Produktionsmodus (display_errors aus, APP_ENV)
 * - zentrales Fehlerlog (DB + rotierende Datei), DB- und Datei-Rotation
 * - saubere 403/404/500-Seiten ohne interne Details, Apache-ErrorDocument
 * - Produktionshinweise (HTTPS, Installer, display_errors, APP_ENV, Logordner)
 *
 * Aufruf: php test/error_handling_test.php
 */
declare(strict_types=1);

require __DIR__ . '/test_lib.php';

if (!defined('APP_LOG_MAX_ROWS')) {
    define('APP_LOG_MAX_ROWS', 6);
}
if (!defined('APP_LOG_RETENTION_DAYS')) {
    define('APP_LOG_RETENTION_DAYS', 30);
}

$dbName = test_temp_db_name('grampsweb_error_test');
$mediaDir = test_temp_dir('grampsweb_error_media');
putenv('GRAMPS_TEST_DB_NAME=' . $dbName);
putenv('GRAMPS_TEST_MEDIA_DIR=' . $mediaDir);

require_once __DIR__ . '/../includes/functions.php';

start_session();
$pdo = test_create_temp_db($dbName);
test_load_schema($pdo);

echo "== Produktionsmodus ==\n";
test_ok('Standard ist Produktionsmodus', defined('APP_ENV') && APP_ENV === 'production' && APP_PRODUCTION === true);
$origDisplay = ini_get('display_errors');
app_apply_runtime_config(true);
test_ok('display_errors im Produktionsmodus aus', ini_get('display_errors') === '0');
app_apply_runtime_config(false);
@ini_set('display_errors', (string)$origDisplay);
test_ok('Fehlerlog-Ordner liegt im Test-Temp-Bereich',
    defined('APP_LOG_DIR') && APP_LOG_DIR !== dirname(__DIR__) . DIRECTORY_SEPARATOR . 'logs');

echo "== Zentrales Fehlerlog ==\n";
app_log('warning', 'test', 'Testmeldung Eins');
$row = test_row($pdo, 'SELECT * FROM app_errors ORDER BY id DESC LIMIT 1');
test_ok('DB-Fehlerlog enthaelt Eintrag', $row !== null && $row['message'] === 'Testmeldung Eins'
    && $row['level'] === 'warning' && $row['source'] === 'test');
$logFile = app_log_dir() . DIRECTORY_SEPARATOR . 'error.log';
test_ok('Rotierende Logdatei enthaelt Eintrag', is_file($logFile)
    && str_contains((string)file_get_contents($logFile), 'Testmeldung Eins')
    && str_contains((string)file_get_contents($logFile), '[warning] [test]'));
test_ok('Schutz-.htaccess im Logordner vorhanden', is_file(app_log_dir() . DIRECTORY_SEPARATOR . '.htaccess')
    && str_contains((string)file_get_contents(app_log_dir() . DIRECTORY_SEPARATOR . '.htaccess'), 'Require all denied'));

app_log('error', 'test', 'Mit Exception', [], new RuntimeException('Boom'));
$row = test_row($pdo, 'SELECT * FROM app_errors ORDER BY id DESC LIMIT 1');
test_ok('Exception wird mit Klasse/Kontext protokolliert', $row !== null
    && str_contains((string)$row['context'], 'RuntimeException')
    && str_contains((string)$row['message'], 'Mit Exception'));

$beforeCount = test_count($pdo, 'app_errors');
$handled = app_error_handler(E_USER_WARNING, 'Testwarnung Handler', __FILE__, __LINE__);
test_ok('Fehlerhandler protokolliert Warnung in Produktion', $handled === true
    && test_count($pdo, 'app_errors') === $beforeCount + 1);

echo "== Rotation ==\n";
for ($i = 1; $i <= 8; $i++) {
    app_log('info', 'rotate', 'Meldung ' . $i);
}
$count = test_count($pdo, 'app_errors');
test_ok('DB-Log wird auf APP_LOG_MAX_ROWS begrenzt', $count <= 6 && $count > 0, 'count=' . $count);
test_ok('Neueste Meldung bleibt erhalten',
    test_row($pdo, 'SELECT message FROM app_errors ORDER BY id DESC LIMIT 1')['message'] === 'Meldung 8');
test_ok('Aelteste Meldung wurde entfernt',
    test_count($pdo, 'app_errors', 'message = ?', ['Meldung 1']) === 0);

$pdo->exec("INSERT INTO app_errors (created_at, level, source, message) VALUES (DATE_SUB(NOW(), INTERVAL 40 DAY), 'error', 'old', 'Alter Eintrag')");
app_errors_rotate($pdo);
test_ok('Eintraege aelter als Aufbewahrungsfrist werden entfernt',
    test_count($pdo, 'app_errors', 'message = ?', ['Alter Eintrag']) === 0);

for ($i = 1; $i <= 5; $i++) {
    app_log('info', 'limit', 'Limit ' . $i);
}
app_errors_rotate($pdo, 2, 30);
test_ok('Explizite Rotation behaelt neueste Eintraege',
    test_count($pdo, 'app_errors') === 2
    && test_count($pdo, 'app_errors', 'message = ?', ['Limit 5']) === 1
    && test_count($pdo, 'app_errors', 'message = ?', ['Limit 3']) === 0);

$rotFile = app_log_dir() . DIRECTORY_SEPARATOR . 'rotate-test.log';
$line = str_repeat('X', 60);
$allOk = true;
for ($i = 1; $i <= 5; $i++) {
    $allOk = $allOk && app_log_file_write('Zeile ' . $i . ' ' . $line, $rotFile, 100, 2);
}
test_ok('Datei-Rotation schreibt und rotiert', $allOk && is_file($rotFile)
    && is_file($rotFile . '.1') && is_file($rotFile . '.2') && !is_file($rotFile . '.3'));
$newest = (string)file_get_contents($rotFile);
$older  = (string)file_get_contents($rotFile . '.1');
test_ok('Datei-Rotation behaelt neueste Zeile vorn', str_contains($newest, 'Zeile 5')
    && !str_contains($newest, 'Zeile 1') && str_contains($older, 'Zeile 4'));

echo "== Saubere Fehlerseiten ==\n";
$html404 = app_error_document(404);
test_ok('404-Seite enthaelt Status/Titel/Text',
    str_contains($html404, '>404<') && str_contains($html404, L('error.title_404'))
    && str_contains($html404, L('error.body_404')));
$html403 = app_error_document(403);
test_ok('403-Seite enthaelt Titel/Text',
    str_contains($html403, '>403<') && str_contains($html403, L('error.title_403')));
$html500 = app_error_document(500);
test_ok('500-Seite ist generisch ohne interne Details',
    str_contains($html500, '>500<') && str_contains($html500, L('error.title'))
    && !str_contains($html500, 'Exception') && !str_contains($html500, 'Stack trace')
    && !str_contains($html500, 'Fatal error') && !str_contains($html500, 'RuntimeException'));
test_ok('Fehlerseiten sind CSP-konform (nur externe CSS-Datei, kein Inline-JS/-Style)',
    str_contains($html500, 'assets/css/style.css') && !str_contains($html500, '<script')
    && !str_contains($html500, ' style=') && str_contains($html500, 'noindex, nofollow'));

$root = dirname(__DIR__);
$errTpl = (string)file_get_contents($root . '/error.php');
test_ok('error.php rendert app_error_document fuer 403/404/500',
    str_contains($errTpl, 'app_error_document') && str_contains($errTpl, '[403, 404, 500]')
    && str_contains($errTpl, 'Cache-Control: no-store'));
$ht = (string)file_get_contents($root . '/.htaccess');
test_ok('Root-.htaccess verweist auf saubere Fehlerseiten',
    str_contains($ht, 'ErrorDocument 403 /grampsweb-php/error.php?code=403')
    && str_contains($ht, 'ErrorDocument 404 /grampsweb-php/error.php?code=404')
    && str_contains($ht, 'ErrorDocument 500 /grampsweb-php/error.php?code=500'));

$_SERVER['REQUEST_URI'] = '/grampsweb-php/api/media';
test_ok('API-Requests werden erkannt', app_is_api_request());
$_SERVER['REQUEST_URI'] = '/grampsweb-php/person.php';
test_ok('Normale Seiten werden nicht als API erkannt', !app_is_api_request());

echo "== Produktionshinweise ==\n";
$badCtx = [
    'https' => false, 'installer_exists' => true, 'app_env' => 'development',
    'display_errors' => true, 'log_writable' => false,
];
$bad = monitoring_production_checks($pdo, $badCtx);
test_ok('Alle Probleme werden gemeldet', $bad['ok'] === false && count($bad['items']) === 5);
$allBad = true;
foreach ($bad['items'] as $it) {
    if ($it['ok'] !== false) { $allBad = false; }
}
test_ok('Jeder Problempunkt ist als Warnung markiert', $allBad);

$goodCtx = [
    'https' => true, 'installer_exists' => false, 'app_env' => 'production',
    'display_errors' => false, 'log_writable' => true,
];
$good = monitoring_production_checks($pdo, $goodCtx);
test_ok('Saubere Produktionsumgebung meldet OK', $good['ok'] === true
    && $good['log_retention_days'] === 30 && $good['log_max_rows'] === 6);
$goodKeys = array_column($good['items'], 'key');
test_ok('Hinweise decken HTTPS, Installer, APP_ENV, display_errors, Logordner ab',
    $goodKeys === ['https', 'installer', 'environment', 'display_errors', 'log_dir']);

$statusTpl = (string)file_get_contents($root . '/includes/system_status.php');
test_ok('Systemstatus zeigt Produktionshinweise',
    str_contains($statusTpl, 'monitoring_production_checks') && str_contains($statusTpl, 'sys.prod_heading'));
$installTpl = (string)file_get_contents($root . '/install.php');
test_ok('Installer zeigt Produktivhinweise und noindex',
    str_contains($installTpl, 'install.hint_production') && str_contains($installTpl, 'install.hint_https')
    && str_contains($installTpl, 'install.hint_already_installed') && str_contains($installTpl, 'noindex, nofollow'));

test_finish();
