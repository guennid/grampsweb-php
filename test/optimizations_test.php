<?php
/**
 * Automatisierter Test fuer die Optimierungen 4-10:
 * - Cache (Datei/APCu) + Index-Cache + Invalidierung
 * - abgeleitete Tabellen: Audit, Rebuild, gebuendelte Orphan-Bereinigung
 * - responsive Medien: Groessen, srcset, Formate, Warmup
 * - Performance-Messung (Query-Zaehler/Zeit)
 * - Wartung: Sessions, Import-Temp, DB-Wartung
 * - Frontend: bedingte Skripte, SVG-Sprite, Preload
 * - WebSync: Export-Cache/ETag-Grundlagen
 *
 * Aufruf: php test/optimizations_test.php
 */
declare(strict_types=1);

require __DIR__ . '/test_lib.php';

$dbName = test_temp_db_name('grampsweb_opt_test');
$mediaDir = test_temp_dir('grampsweb_opt_media');
$cacheDir = test_temp_dir('grampsweb_opt_cache');
$sessDir = test_temp_dir('grampsweb_opt_sessions');
$tempDir = test_temp_dir('grampsweb_opt_importtemp');
$logDir = test_temp_dir('grampsweb_opt_logs');
$backupDir = test_temp_dir('grampsweb_opt_backups');
putenv('GRAMPS_TEST_DB_NAME=' . $dbName);
putenv('GRAMPS_TEST_MEDIA_DIR=' . $mediaDir);
putenv('GRAMPS_CACHE_DIR=' . $cacheDir);
putenv('GRAMPS_LOG_DIR=' . $logDir);
putenv('GRAMPS_BACKUP_DIR=' . $backupDir);

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/detail_helpers.php';
require_once __DIR__ . '/../includes/crud_form.php';
require_once __DIR__ . '/../includes/maintenance_lib.php';
require_once __DIR__ . '/../includes/backup_lib.php';
require_once __DIR__ . '/../includes/websync_api.php';

start_session();
$pdo = test_create_temp_db($dbName);
test_load_schema($pdo);

echo "== Cache und Invalidierung ==\n";
$rev0 = app_data_revision();
test_ok('Cache-Verzeichnis und .htaccess werden angelegt',
    is_dir($cacheDir) && is_file($cacheDir . '/.htaccess'));
app_cache_set('unit:key', ['a' => 1, 'b' => 'äöü'], 60);
$found = false;
$val = app_cache_get('unit:key', $found);
test_ok('Cache set/get erhaelt Werte (inkl. Unicode)', $found === true && $val === ['a' => 1, 'b' => 'äöü']);
$calls = 0;
$r1 = app_cache_remember('unit:remember', 60, static function () use (&$calls) { $calls++; return 42; });
$r2 = app_cache_remember('unit:remember', 60, static function () use (&$calls) { $calls++; return 99; });
test_ok('app_cache_remember fuehrt Produzenten nur einmal aus', $r1 === 42 && $r2 === 42 && $calls === 1);
$counts0 = index_stats_cached($pdo, false);
test_ok('Index-Statistik initial 0', (int)($counts0['people'] ?? -1) === 0);
$pdo->exec("INSERT INTO people (gramps_id, given_name, surname, sex) VALUES ('CACHE1', 'Cache', 'Test', 'U')");
$counts = index_stats_cached($pdo, false);
test_ok('Index-Statistik wird gecacht (alter Stand trotz DB-Aenderung)',
    (int)($counts['people'] ?? -1) === 0);
$rev1 = app_data_revision();
app_cache_clear();
$rev2 = app_data_revision();
$counts2 = index_stats_cached($pdo, false);
test_ok('app_cache_clear leert Cache und erhoeht Revision',
    $rev2 !== $rev1 && (int)($counts2['people'] ?? -1) === 1);
// Invalidierung durch CRUD
$pdo->prepare("INSERT INTO users (username, password_hash, display_name, role, must_change_password) VALUES ('opt_user', ?, 'Opt', 'admin', 0)")
    ->execute([password_hash('TestPass!2345', PASSWORD_DEFAULT)]);
$_SESSION['user_id'] = (int)$pdo->lastInsertId();
$revBeforeCrud = app_data_revision();
crud_store('people', null, ['given_name' => 'Neu', 'surname' => 'Person', 'prefix' => '', 'sex' => 'U']);
test_ok('CRUD speichert und invalidiert den Cache', app_data_revision() !== $revBeforeCrud);
$a = index_anniversaries_cached($pdo, false, 1, 1, 100);
test_ok('Jahrestage-Cache liefert Struktur', isset($a['total'], $a['rows']) && is_array($a['rows']));

echo "== Abgeleitete Tabellen ==\n";
$pdo->exec('DELETE FROM note_links');
$pdo->exec('DELETE FROM tag_links');
$pdo->exec('DELETE FROM event_participants');
$pdo->exec('DELETE FROM person_name_surnames');
$pdo->exec('DELETE FROM person_names');
$pdo->exec('DELETE FROM people WHERE gramps_id LIKE "OPT-%"');
$pdo->exec("SET FOREIGN_KEY_CHECKS=0");
$pdo->exec("INSERT INTO people (gramps_id, given_name, surname, sex) VALUES ('OPT-P1', 'Anna', 'Muster', 'F'), ('OPT-P2', 'Berta', 'Muster', 'F')");
$p1 = (int)$pdo->lastInsertId();
$p2 = $p1 + 1;
$pdo->exec("INSERT INTO notes (gramps_id, text) VALUES ('OPT-N1', 'Notiz')");
$n1 = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO tags (gramps_id, name) VALUES ('OPT-T1', 'Tag')");
$t1 = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO events (gramps_id, description) VALUES ('OPT-E1', 'Ereignis')");
$e1 = (int)$pdo->lastInsertId();
// P1 hat keinen person_names-Eintrag; P2 hat einen Primaernamen + Alternativnamen
$pdo->exec("INSERT INTO person_names (person_id, given_names, surname, is_primary) VALUES ($p2, 'Berta', 'Muster', 1), ($p2, 'Berti', 'Alt', 0)");
$pnPrimary = (int)$pdo->lastInsertId() - 1;
// Absichtlich kaputte/verwaiste Verknuepfungen und fehlender Primaernachname
$pdo->exec("INSERT INTO note_links (note_id, ref_type, ref_id) VALUES ($n1, 'person', 999999)");
$pdo->exec("INSERT INTO note_links (note_id, ref_type, ref_id) VALUES ($n1, 'person', $p1)");
$pdo->exec("INSERT INTO tag_links (tag_id, ref_type, ref_id) VALUES ($t1, 'person', 999999)");
$pdo->exec("INSERT INTO tag_links (tag_id, ref_type, ref_id) VALUES ($t1, 'person', $p1)");
$pdo->exec("INSERT INTO event_participants (event_id, person_id, role, ord, priv) VALUES ($e1, 999999, '', 0, 0)");
$pdo->exec("INSERT INTO event_participants (event_id, person_id, role, ord, priv) VALUES ($e1, $p1, '', 0, 0)");
$pdo->exec("SET FOREIGN_KEY_CHECKS=1");
$auditBefore = derived_tables_audit($pdo);
test_ok('Audit erkennt fehlende/verwaiste Verknuepfungen',
    !$auditBefore['ok'] && $auditBefore['issues'] > 0
    && ($auditBefore['counts']['person_names_missing'] ?? 0) >= 1
    && ($auditBefore['counts']['note_links_orphans'] ?? 0) >= 1
    && ($auditBefore['counts']['tag_links_orphans'] ?? 0) >= 1
    && ($auditBefore['counts']['event_participants_orphans'] ?? 0) >= 1
    && ($auditBefore['counts']['person_name_surnames_missing'] ?? 0) >= 1,
    json_encode($auditBefore['counts']));
$rebuild = derived_tables_rebuild($pdo);
$auditAfter = derived_tables_audit($pdo);
test_ok('Rebuild beseitigt alle Audit-Befunde', !empty($rebuild['ok']) && $auditAfter['ok']
    && $auditAfter['issues'] === 0, json_encode($auditAfter['counts']));
test_ok('Rebuild legt fehlenden Primaernamen samt Nachname an',
    test_count($pdo, 'person_names', "person_id = $p1 AND is_primary = 1") === 1
    && test_count($pdo, 'person_name_surnames', "name_id = " . (int)$pdo->query("SELECT id FROM person_names WHERE person_id = $p1 AND is_primary = 1")->fetchColumn()) === 1);
test_ok('Rebuild erhaelt vorhandene Alternativnamen',
    test_count($pdo, 'person_names', "person_id = $p2") === 2
    && test_count($pdo, 'person_names', "person_id = $p2 AND given_names = 'Berti' AND is_primary = 0") === 1);
test_ok('Rebuild entfernt verwaiste Links und behaelt gueltige',
    test_count($pdo, 'note_links') === 1 && test_count($pdo, 'tag_links') === 1
    && test_count($pdo, 'event_participants') === 1);
// Gebuendelte Orphan-Bereinigung (z. B. nach Merge) erneut testen
$pdo->exec("INSERT INTO note_links (note_id, ref_type, ref_id) VALUES ($n1, 'person', 888888)");
$prn = derived_tables_prune_orphans($pdo);
test_ok('derived_tables_prune_orphans entfernt neue Waisen gebuendelt',
    (int)($prn['note_links_deleted'] ?? 0) === 1 && test_count($pdo, 'note_links') === 1);

echo "== Responsive Medien ==\n";
test_ok('Thumbnail-Groessen und Normalisierung',
    media_thumb_sizes() === [240, 480, 960] && media_thumb_size(0) === 480
    && media_thumb_size(240) === 240 && media_thumb_size(960) === 960 && media_thumb_size(123) === 480);
$png = (string)base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAFgwJ/lWQ8WQAAAABJRU5ErkJggg==');
file_put_contents($mediaDir . '/resp.png', $png);
$tp = media_thumb_path('resp.png', null, 240, 'jpg');
test_ok('Thumbnail-Pfad enthaelt Groesse und Format', $tp !== null && (int)$tp['size'] === 240
    && $tp['format'] === 'jpg' && substr((string)$tp['thumb'], -4) === '.jpg');
$url240 = media_url('resp.png', true, 240, 'webp');
test_ok('media_url mit Groesse/Format', $url240 === 'media_file.php?name=resp.png&thumb=1&size=240&format=webp');
$ss = media_srcset('resp.png');
test_ok('media_srcset enthaelt alle Breiten', strpos($ss, 'size=240') !== false
    && strpos($ss, 'size=480') !== false && strpos($ss, 'size=960') !== false
    && strpos($ss, ' 240w') !== false && strpos($ss, ' 960w') !== false);
$tf = media_thumb_file('resp.png', null, 240, 'jpg');
test_ok('media_thumb_file faellt ohne GD/Imagick auf Original zurueck',
    media_thumb_supported() || ($tf !== null && $tf['thumb'] === false && $tf['path'] === media_path('resp.png')));
$pdo->exec("INSERT INTO media (gramps_id, title, file_name, mime_type) VALUES ('OPT-O1', 'Bild', 'resp.png', 'image/png')");
$m = $pdo->query("SELECT * FROM media WHERE gramps_id = 'OPT-O1'")->fetch();
$gallery = dt_media_gallery([$m], 'opt-test');
test_ok('Galerie nutzt srcset/sizes und behaelt Thumbnail-Fallback',
    strpos($gallery, 'srcset="') !== false && strpos($gallery, 'sizes="') !== false
    && strpos($gallery, 'src="media_file.php?name=resp.png&amp;thumb=1"') !== false);
$warm = media_warm_thumbs($pdo);
test_ok('media_warm_thumbs liefert Statistik', isset($warm['images'], $warm['generated'], $warm['skipped'], $warm['failed'])
    && (int)$warm['images'] >= 1);
$mediaFileSrc = (string)file_get_contents(__DIR__ . '/../media_file.php');
test_ok('media_file unterstuetzt size/format und ETag mit Variante',
    strpos($mediaFileSrc, "\$_GET['size']") !== false && strpos($mediaFileSrc, "\$_GET['format']") !== false
    && strpos($mediaFileSrc, 'media_thumb_file($name, null, $thumbSize') !== false);

echo "== Performance-Messung ==\n";
$measure = perf_measure($pdo, static function () use ($pdo) { return (int)$pdo->query('SELECT 1')->fetchColumn(); });
test_ok('perf_measure misst Zeit, Queries und Ergebnis',
    $measure['ms'] >= 0 && $measure['result'] === 1
    && ($measure['queries'] === null || $measure['queries'] >= 1), json_encode($measure));
$bench = (string)file_get_contents(__DIR__ . '/../benchmark.php');
test_ok('Benchmark-Skript deckt zentrale Operationen ab',
    str_contains($bench, 'index_stats') && str_contains($bench, 'search_run')
    && str_contains($bench, 'duplicates_people') && str_contains($bench, 'jsonl_sample')
    && str_contains($bench, 'GRAMPS_BENCH_BUDGET_MS'));

echo "== Wartung und Hygiene ==\n";
file_put_contents($sessDir . '/sess_alt', 'x');
file_put_contents($sessDir . '/sess_neu', 'y');
touch($sessDir . '/sess_alt', time() - 7200);
touch($sessDir . '/sess_neu', time());
file_put_contents($sessDir . '/andere_datei', 'bleibt');
$sres = maintenance_cleanup_sessions($sessDir, 3600);
test_ok('Alte Session-Dateien werden entfernt, neue und fremde bleiben',
    (int)$sres['removed'] === 1 && !is_file($sessDir . '/sess_alt')
    && is_file($sessDir . '/sess_neu') && is_file($sessDir . '/andere_datei'));

$oldFile = $tempDir . '/alt.gramps';
$newFile = $tempDir . '/neu.gramps';
$activeFile = $tempDir . '/aktiv.gramps';
file_put_contents($oldFile, 'alt');
file_put_contents($newFile, 'neu');
file_put_contents($activeFile, 'aktiv');
touch($oldFile, time() - 10000);
touch($activeFile, time() - 10000);
@mkdir($tempDir . '/alt.chunks', 0775, true);
file_put_contents($tempDir . '/alt.chunks/part.xml', 'x');
touch($tempDir . '/alt.chunks', time() - 10000);
$pdo->exec("INSERT INTO import_jobs (user_id, filename, path, status, created_at) VALUES (1, 'aktiv.gramps', "
    . $pdo->quote($activeFile) . ", 'queued', NOW())");
$tres = maintenance_cleanup_import_temp($tempDir, 3600, $pdo);
test_ok('Import-Temp: alte Dateien/Ordner weg, neue und aktive bleiben',
    is_file($newFile) && is_file($activeFile) && !is_file($oldFile) && !is_dir($tempDir . '/alt.chunks')
    && (int)$tres['removed'] === 2, json_encode($tres));

$dbm = maintenance_db_maintenance($pdo, true, true, ['people', 'settings']);
test_ok('DB-Wartung fuehrt ANALYZE/OPTIMIZE aus und merkt sich den Lauf',
    !empty($dbm['ran']) && (int)$dbm['analyzed'] === 2 && (int)$dbm['optimized'] === 2
    && $dbm['errors'] === [] && setting_get('db_maintenance_last', '') !== '');
$dbm2 = maintenance_db_maintenance($pdo, false, true, ['people']);
test_ok('DB-Wartung laeuft innerhalb von 7 Tagen nicht erneut', empty($dbm2['ran']));

echo "== Frontend ==\n";
$footer = (string)file_get_contents(__DIR__ . '/../includes/footer.php');
$header = (string)file_get_contents(__DIR__ . '/../includes/header.php');
$sprite = (string)file_get_contents(__DIR__ . '/../assets/img/icons.svg');
$css = (string)file_get_contents(__DIR__ . '/../assets/css/style.css');
test_ok('Footer laedt Skripte bedingt (Map enthaelt alle Skripte)',
    str_contains($footer, '$pageJs = [') && str_contains($footer, "'assets/js/media.js'")
    && str_contains($footer, "'assets/js/tree.js'") && str_contains($footer, 'needs_media_js')
    && str_contains($footer, 'perf_enabled'));
test_ok('Header preloadet CSS und nutzt SVG-Sprite statt Emoji-Nav-Icons',
    str_contains($header, 'rel="preload" as="style"') && str_contains($header, "ui_icon('home')")
    && str_contains($header, "ui_icon('tree')") && !str_contains($header, '&#127968;'));
test_ok('SVG-Sprite und CSS-Klasse vorhanden',
    str_contains($sprite, 'id="i-home"') && str_contains($sprite, 'id="i-search"')
    && str_contains($css, '.ui-icon {'));
$mediaPage = (string)file_get_contents(__DIR__ . '/../media.php');
test_ok('Medienseite nutzt srcset', str_contains($mediaPage, 'media_srcset('));

echo "== WebSync-Cache/ETag ==\n";
$rev = app_data_revision();
$exp1 = $cacheDir . '/ws-export-' . preg_replace('/[^A-Za-z0-9_\-]/', '', $rev) . '.gz';
$h1 = fopen($exp1, 'wb'); fwrite($h1, 'gz'); fclose($h1);
$pdo->exec("UPDATE settings SET svalue = svalue WHERE 1=0");
app_cache_clear();
test_ok('Datenrevision aendert sich und Cache leert Exportdateien',
    app_data_revision() !== $rev && !is_file($exp1));
$wsSrc = (string)file_get_contents(__DIR__ . '/../includes/websync_api.php');
$jsonlSrc = (string)file_get_contents(__DIR__ . '/../includes/websync_jsonl.php');
test_ok('WebSync nutzt ETag/If-None-Match und Export-Cache',
    str_contains($wsSrc, "HTTP_IF_NONE_MATCH") && str_contains($wsSrc, 'ws-export-')
    && str_contains($wsSrc, 'ETag: ') && str_contains($jsonlSrc, 'HTTP_IF_NONE_MATCH')
    && str_contains($jsonlSrc, "'chunkSize = 500'") === false && str_contains($jsonlSrc, '$chunkSize = 500'));
$tasksSrc = (string)file_get_contents(__DIR__ . '/../includes/websync_tasks.php');
test_ok('WebSync-Chunkgroessen sind per Env konfigurierbar',
    str_contains($tasksSrc, 'GRAMPS_WS_CHUNK_SIZE') && str_contains($tasksSrc, 'GRAMPS_WS_ASYNC_THRESHOLD'));

echo "== CLI-Skripte ==\n";
$maint = (string)file_get_contents(__DIR__ . '/../maintenance_rebuild.php');
test_ok('Wartungsskript bietet Audit/Rebuild/Wartung/Hygiene',
    str_contains($maint, '--audit') && str_contains($maint, '--rebuild')
    && str_contains($maint, '--db-maintenance') && str_contains($maint, '--warm-thumbs'));

echo "== CI-Matrix, Composer-Plattform und Benchmark ==\n";
$ciYaml = (string)file_get_contents(__DIR__ . '/../.github/workflows/ci.yml');
test_ok('CI-Matrix testet PHP 7.4, 8.2, 8.3, 8.4 und 8.5',
    preg_match("/php:\s*\[\s*'7\.4'\s*,\s*'8\.2'\s*,\s*'8\.3'\s*,\s*'8\.4'\s*,\s*'8\.5'\s*\]/", $ciYaml) === 1);
test_ok('CI macht Deprecations sichtbar (E_ALL, display_errors=On)',
    str_contains($ciYaml, 'error_reporting=E_ALL') && str_contains($ciYaml, 'display_errors=On'));
test_ok('CI prueft Composer-Validierung und Plattformanforderungen',
    str_contains($ciYaml, 'composer validate') && str_contains($ciYaml, 'composer check-platform-reqs'));
$composerJson = json_decode((string)file_get_contents(__DIR__ . '/../composer.json'), true);
test_ok('Composer-Plattform bleibt auf PHP 7.4.33 fixiert',
    is_array($composerJson) && (string)($composerJson['config']['platform']['php'] ?? '') === '7.4.33');
test_ok('Benchmark deckt FULLTEXT-Suche ab',
    str_contains($bench, 'search_ft_notes') && str_contains($bench, 'search_ft_citations')
    && str_contains($bench, 'search_ft_sources') && str_contains($bench, 'search_ft_places')
    && str_contains($bench, 'search_ft_media'));

test_finish();
