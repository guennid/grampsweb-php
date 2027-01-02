<?php
/**
 * Wartungs-/Rebuild-Skript (CLI) fuer abgeleitete Tabellen und Hygiene.
 *
 * Aufruf:
 *   php maintenance_rebuild.php --audit           (Standard)
 *   php maintenance_rebuild.php --rebuild         (person_names/... reparieren)
 *   php maintenance_rebuild.php --db-maintenance  (ANALYZE/OPTIMIZE, --force)
 *   php maintenance_rebuild.php --sessions        (abgelaufene PHP-Sessions)
 *   php maintenance_rebuild.php --temp-cleanup    (alte Import-Temp-Dateien)
 *   php maintenance_rebuild.php --warm-thumbs     (Thumbnail-Cache vorwaermen)
 *   php maintenance_rebuild.php --all             (Rebuild + Wartung + Hygiene)
 * Optionen: --force (DB-Wartung erzwingen), --json
 */
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/maintenance_lib.php';
require_once __DIR__ . '/includes/backup_lib.php';

$args = array_slice($argv ?? [], 1);
$has = static function (string $flag) use ($args): bool {
    return in_array($flag, $args, true);
};
$force = $has('--force');
$json = $has('--json');
$all = $has('--all');
$cmd = '--audit';
foreach (['--rebuild', '--db-maintenance', '--sessions', '--temp-cleanup', '--warm-thumbs'] as $flag) {
    if ($has($flag)) {
        $cmd = $flag;
        break;
    }
}

$result = ['command' => $all ? '--all' : $cmd];
$exit = 0;
try {
    $pdo = db();
    if ($all || $cmd === '--audit') {
        $result['audit_before'] = derived_tables_audit($pdo);
    }
    if ($all || $cmd === '--rebuild') {
        $result['rebuild'] = derived_tables_rebuild($pdo);
        $result['audit_after'] = derived_tables_audit($pdo);
    }
    if ($all || $cmd === '--db-maintenance') {
        $result['db_maintenance'] = maintenance_db_maintenance($pdo, $all || $force, true);
        if (!empty($result['db_maintenance']['errors'])) {
            $exit = 1;
        }
    }
    if ($all || $cmd === '--sessions') {
        $result['sessions'] = maintenance_cleanup_sessions();
    }
    if ($all || $cmd === '--temp-cleanup') {
        $result['temp_cleanup'] = maintenance_cleanup_import_temp(null, 7 * 86400, $pdo);
    }
    if ($all || $cmd === '--warm-thumbs') {
        $result['warm_thumbs'] = media_warm_thumbs($pdo);
    }
    $result['ok'] = $exit === 0;
} catch (Throwable $e) {
    $result['ok'] = false;
    $result['error'] = $e->getMessage();
    $exit = 1;
}

if ($json) {
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
} else {
    foreach ($result as $k => $v) {
        echo $k . ': ' . (is_scalar($v) ? (string)$v : json_encode($v, JSON_UNESCAPED_UNICODE)) . "\n";
    }
}
exit($exit);
