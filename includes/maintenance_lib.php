<?php
/**
 * Wartung/Hygiene: abgelaufene PHP-Sessions, Temp-Dateien der Import-Jobs,
 * woechentliche DB-Wartung (ANALYZE/OPTIMIZE) sowie Verknuepfung mit dem
 * Housekeeping. Alle Funktionen sind auch einzeln (CLI/Wartung) nutzbar.
 */

/** Abgelaufene PHP-Session-Dateien aufraeumen (nur Datei-Handler). */
function maintenance_cleanup_sessions(?string $dir = null, ?int $maxLifetime = null): array
{
    $out = ['dir' => '', 'removed' => 0, 'kept' => 0, 'skipped' => false];
    if ($dir === null) {
        $handler = (string)session_module_name();
        if ($handler !== '' && $handler !== 'files') {
            $out['skipped'] = true;
            return $out;
        }
        $dir = (string)session_save_path();
        if (strpos($dir, ';') !== false) {
            $parts = explode(';', $dir);
            $dir = (string)end($parts);
        }
        if (trim($dir) === '') {
            $dir = sys_get_temp_dir();
        }
    }
    $dir = rtrim($dir, '/\\');
    $out['dir'] = $dir;
    if (!is_dir($dir) || !is_readable($dir)) {
        $out['skipped'] = true;
        return $out;
    }
    if ($maxLifetime === null || $maxLifetime <= 0) {
        $maxLifetime = (int)ini_get('session.gc_maxlifetime');
        if ($maxLifetime <= 0) {
            $maxLifetime = 1440;
        }
    }
    $cutoff = time() - $maxLifetime;
    $items = @scandir($dir);
    if (!is_array($items)) {
        $out['skipped'] = true;
        return $out;
    }
    foreach ($items as $it) {
        if (strpos($it, 'sess_') !== 0) {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $it;
        if (!is_file($p)) {
            continue;
        }
        if ((int)@filemtime($p) < $cutoff) {
            if (@unlink($p)) {
                $out['removed']++;
            }
        } else {
            $out['kept']++;
        }
    }
    return $out;
}

function maintenance_rmdir_recursive(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = @scandir($dir);
    if (is_array($items)) {
        foreach ($items as $it) {
            if ($it === '.' || $it === '..') {
                continue;
            }
            $p = $dir . DIRECTORY_SEPARATOR . $it;
            if (is_dir($p) && !is_link($p)) {
                maintenance_rmdir_recursive($p);
            } else {
                @unlink($p);
            }
        }
    }
    @rmdir($dir);
}

/**
 * Alte, nicht mehr aktive Temp-Dateien/Ordner in import_jobs_dir() entfernen.
 * Dateien aktiver Jobs (queued/running) bleiben unangetastet, worker.log
 * wird nie geloescht.
 */
function maintenance_cleanup_import_temp(?string $dir = null, int $maxAgeSeconds = 604800, ?PDO $pdo = null): array
{
    $out = ['dir' => '', 'removed' => 0, 'bytes' => 0, 'errors' => []];
    if ($dir === null) {
        if (!function_exists('import_jobs_dir')) {
            require_once __DIR__ . '/import_jobs.php';
        }
        try {
            $dir = import_jobs_dir();
        } catch (Throwable $e) {
            $out['errors'][] = $e->getMessage();
            return $out;
        }
    }
    $dir = rtrim($dir, '/\\');
    $out['dir'] = $dir;
    if (!is_dir($dir)) {
        return $out;
    }
    $active = [];
    if ($pdo instanceof PDO) {
        try {
            foreach ($pdo->query("SELECT path FROM import_jobs WHERE status IN ('queued', 'running')")->fetchAll(PDO::FETCH_COLUMN) as $p) {
                $p = trim((string)$p);
                if ($p === '') {
                    continue;
                }
                $active[$p] = true;
                $rp = realpath($p);
                if ($rp !== false) {
                    $active[$rp] = true;
                }
                $active[$p . '.chunks'] = true;
                $active[$rp !== false ? $rp . '.chunks' : $p . '.chunks'] = true;
            }
        } catch (Throwable $e) {
            // import_jobs-Tabelle fehlt: dann vorsichtig nur nach Alter aufraeumen
        }
    }
    $cutoff = time() - max(60, $maxAgeSeconds);
    $items = @scandir($dir);
    if (!is_array($items)) {
        $out['errors'][] = 'Import-Temp-Ordner nicht lesbar: ' . $dir;
        return $out;
    }
    foreach ($items as $it) {
        if ($it === '.' || $it === '..' || $it === 'worker.log') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $it;
        $rp = realpath($p);
        if (isset($active[$p]) || ($rp !== false && isset($active[$rp]))
            || isset($active[$p . '.chunks'])) {
            continue;
        }
        $mtime = (int)@filemtime($p);
        if ($mtime >= $cutoff) {
            continue;
        }
        if (is_dir($p)) {
            $bytes = 0;
            $it2 = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($p, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($it2 as $f) {
                $bytes += (int)@filesize($f->getPathname());
            }
            maintenance_rmdir_recursive($p);
            if (!is_dir($p)) {
                $out['removed']++;
                $out['bytes'] += $bytes;
            } else {
                $out['errors'][] = $it;
            }
        } elseif (is_file($p)) {
            $bytes = (int)@filesize($p);
            if (@unlink($p)) {
                $out['removed']++;
                $out['bytes'] += $bytes;
            } else {
                $out['errors'][] = $it;
            }
        }
    }
    return $out;
}

/**
 * Woechentliche DB-Wartung: ANALYZE TABLE fuer alle Basistabellen,
 * OPTIMIZE TABLE fuer fragmentierte Kern-Tabellen (oder alle bei $force).
 * Wird ueber das Housekeeping woechentlich angestossen.
 */
function maintenance_db_maintenance(PDO $pdo, bool $force = false, bool $optimize = true, ?array $tables = null): array
{
    $out = [
        'ran' => false, 'analyzed' => 0, 'optimized' => 0,
        'errors' => [], 'ran_at' => date('Y-m-d H:i:s'),
    ];
    if (!$force) {
        $last = trim(setting_get('db_maintenance_last', ''));
        if ($last !== '') {
            $ts = strtotime($last);
            if ($ts !== false && time() - $ts < 7 * 86400) {
                return $out;
            }
        }
    }
    $out['ran'] = true;
    $tableList = $tables;
    if ($tableList === null) {
        try {
            $tableList = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            $out['errors'][] = $e->getMessage();
            return $out;
        }
    }
    $fragmentation = [];
    try {
        foreach ($pdo->query(
            'SELECT TABLE_NAME, data_free FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
        )->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $fragmentation[(string)$r['TABLE_NAME']] = (int)$r['data_free'];
        }
    } catch (Throwable $e) {
        // ohne information_schema nur bei force optimieren
    }
    foreach ($tableList as $t) {
        $t = (string)$t;
        if ($t === '' || !preg_match('/^[A-Za-z0-9_]+$/', $t)) {
            continue;
        }
        try {
            $pdo->query('ANALYZE TABLE `' . $t . '`')->fetchAll(PDO::FETCH_NUM);
            $out['analyzed']++;
        } catch (Throwable $e) {
            $out['errors'][] = 'ANALYZE ' . $t . ': ' . $e->getMessage();
            continue;
        }
        if ($optimize) {
            $free = $fragmentation[$t] ?? 0;
            if ($force || $free > 1048576) {
                try {
                    $pdo->query('OPTIMIZE TABLE `' . $t . '`')->fetchAll(PDO::FETCH_NUM);
                    $out['optimized']++;
                } catch (Throwable $e) {
                    $out['errors'][] = 'OPTIMIZE ' . $t . ': ' . $e->getMessage();
                }
            }
        }
    }
    setting_set('db_maintenance_last', date('Y-m-d H:i:s'));
    setting_set('db_maintenance_last_result', json_encode([
        'analyzed' => $out['analyzed'], 'optimized' => $out['optimized'], 'errors' => count($out['errors']),
    ]));
    return $out;
}
