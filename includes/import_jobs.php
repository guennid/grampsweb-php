<?php
/**
 * Import-Jobs: Tabelle + kleine Helfer fuer den Hintergrund-Import.
 *
 * Grosse Importe laufen nicht mehr im Web-Request, sondern in einem
 * separaten CLI-Prozess (import_worker.php). import.php legt nur noch
 * einen Job an und startet den Worker; die Weboberflaeche pollen
 * import_status.php und bleiben waehrenddessen erreichbar.
 */
require_once __DIR__ . '/functions.php';

/** Tabelle import_jobs bei Bedarf anlegen */
function import_jobs_ensure_schema(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS import_jobs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        filename VARCHAR(255) NOT NULL,
        path VARCHAR(500) NOT NULL,
        replace_flag TINYINT(1) NOT NULL DEFAULT 0,
        wipe_flag TINYINT(1) NOT NULL DEFAULT 0,
        status VARCHAR(20) NOT NULL DEFAULT \'queued\',
        phase VARCHAR(40) NOT NULL DEFAULT \'\',
        processed INT NOT NULL DEFAULT 0,
        result MEDIUMTEXT NULL,
        error TEXT NULL,
        created_at DATETIME NOT NULL,
        started_at DATETIME NULL,
        finished_at DATETIME NULL,
        heartbeat_at DATETIME NULL,
        KEY import_jobs_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

    // Spalten fuer Live-Details (Objekt-Typ-Zaehler, aktuelles Element),
    // nachgereicht fuer bereits installierte Tabellen. Vorab per SHOW COLUMNS
    // pruefen, damit nicht bei jedem Tick fehlschlagende ALTER TABLEs laufen.
    $existingCols = [];
    foreach ($pdo->query('SHOW COLUMNS FROM import_jobs')->fetchAll(PDO::FETCH_COLUMN) as $colName) {
        $existingCols[(string)$colName] = true;
    }
    foreach ([
        'counts'       => 'TEXT NULL',
        'current_el'   => 'VARCHAR(40) NOT NULL DEFAULT \'\'',
        // Wiederaufhaengepunkt fuer den Slice-Modus (Teilscheiben-Import
        // ohne Hintergrundprozesse), siehe import_job_slice().
        'resume_state' => 'TEXT NULL',
    ] as $col => $def) {
        if (!isset($existingCols[$col])) {
            $pdo->exec("ALTER TABLE import_jobs ADD COLUMN $col $def");
        }
    }
}

/**
 * Job-Zeile als Array fuer die JSON-Endpoints (import_status.php und
 * import_tick.php). Enthaelt dekodiertes counts, current_el, stuck-Flag
 * und bei Bedarf das Worker-Log.
 */
function import_job_json(PDO $pdo, int $id): array
{
    $st = $pdo->prepare('SELECT id, filename, status, phase, processed, current_el, counts, error, created_at, started_at, finished_at, heartbeat_at, resume_state FROM import_jobs WHERE id = ?');
    $st->execute([$id]);
    $job = $st->fetch();
    if (!$job) {
        return ['error' => 'unknown'];
    }
    $job['counts']     = json_decode((string)$job['counts'], true) ?: [];
    $job['current_el'] = (string)$job['current_el'];
    // 'stuck' = Job wartet seit >20 s UND es hat noch niemand gearbeitet
    // (kein Slice-Start, kein Heartbeat). Slice-Modus-Jobs mit
    // resume_state laufen bereits und sind nicht "stuck".
    // Auch ein 'running'-Job ohne frischen Heartbeat (Worker tot) zaehlt
    // als haengend, damit das Formular wieder freigegeben wird.
    $stuck = ($job['status'] === 'queued'
            && (time() - strtotime((string)$job['created_at'])) > 20
            && empty($job['resume_state']))
        || ($job['status'] === 'running' && !empty($job['heartbeat_at'])
            && (time() - strtotime((string)$job['heartbeat_at'])) > 90);
    $job['stuck'] = $stuck;
    if ($stuck) {
        $job['worker_log'] = import_worker_log_tail(8);
    }
    return $job;
}

/** Laufender/Wartender Job (max. einer gleichzeitig) oder null */
function import_jobs_active(PDO $pdo): ?array
{
    // Ein 'running'-Job ohne frischen Heartbeat (<90 s) gilt als tot und
    // blockiert kein neues; es wird beim naechsten Tick zurueckgeholt.
    $row = $pdo->query(
        "SELECT id FROM import_jobs
           WHERE status = 'queued'
              OR (status = 'running' AND heartbeat_at IS NOT NULL
                  AND heartbeat_at >= DATE_SUB(NOW(), INTERVAL 90 SECOND))
           ORDER BY id LIMIT 1"
    )->fetch();
    return $row ?: null;
}

/** Verzeichnis fuer hochgeladene Import-Dateien (ausserhalb des Webroots) */
function import_jobs_dir(): string
{
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gramps_import_jobs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
    return $dir;
}

/** Null-Device pro Betriebssystem (unter Linux ist 'NUL' ein echter Datei-Name!) */
function import_worker_null(): string
{
    return PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
}

/**
 * PHP-Binary fuer das Starten des Hintergrund-Workers.
 * Wichtig: unter Apache (mod_php/FCGID) kann PHP_BINARY auf den Webserver-
 * oder php-cgi-Binary zeigen — nur Kandidaten mit "php" im Namen und
 * typische CLI-Pfade werden beruecksichtigt (auch unter Linux/Shared-Hosting).
 */
function import_worker_php(): string
{
    $cands = [PHP_BINARY];
    $bin   = (string)(defined('PHP_BINDIR') ? PHP_BINDIR : '');
    if ($bin !== '') {
        $cands[] = rtrim($bin, '/\\') . DIRECTORY_SEPARATOR . 'php';
    }
    // uebliche Linux/CLI-Pfade (Shared-Hosting)
    $cands[] = '/usr/bin/php';
    $cands[] = '/usr/local/bin/php';
    $cands[] = '/opt/php/bin/php';
    // Windows/XAMPP
    $cands[] = 'C:\\xampp\\php\\php.exe';
    $cands[] = 'C:\\php\\php.exe';
    foreach ($cands as $c) {
        if (is_string($c) && $c !== '' && @is_file($c)
            && str_contains(strtolower(basename($c)), 'php')) {
            return $c;
        }
    }
    return 'php';
}

/** Kleine Diagnose-Log-Datei neben den Import-Jobs (best effort). */
function import_worker_log(string $line): void
{
    $file = import_jobs_dir() . DIRECTORY_SEPARATOR . 'worker.log';
    @file_put_contents($file, date('Y-m-d H:i:s') . '  ' . $line . PHP_EOL,
        FILE_APPEND | LOCK_EX);
}

/** Letzte Zeilen des Worker-Logs ( fuer die Diagnose-Anzeige ). */
function import_worker_log_tail(int $lines = 8): string
{
    $file = import_jobs_dir() . DIRECTORY_SEPARATOR . 'worker.log';
    if (!is_file($file)) {
        return '';
    }
    $all = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    return implode("\n", array_slice($all, -$lines));
}

/**
 * Startet den Worker detached. proc_open zeigt direkt auf das PHP-Binary
 * (ohne Shell); das Kind ueberlebt das Ende des Requests. Auf Hostern,
 * die proc_open sperren, wird notfalls ueber exec() detached gestartet.
 * Returns false nur wenn garantiert kein Startmoeglichkeit besteht.
 */
function import_worker_spawn(int $jobId): bool
{
    $script = __DIR__ . '/../import_worker.php';
    $bin    = import_worker_php();
    $null   = import_worker_null();

    if (!function_exists('proc_open')) {
        import_worker_log("job $jobId: proc_open ist deaktiviert (Shared-Hosting?)");
        return false;
    }
    $cmd  = '"' . $bin . '"' . ' ' . escapeshellarg($script) . ' ' . $jobId;
    $desc = [
        0 => ['file', $null, 'r'],
        1 => ['file', $null, 'w'],
        2 => ['file', $null, 'w'],
    ];
    $proc = @proc_open($cmd, $desc, $pipes);
    if (is_resource($proc)) {
        import_worker_log("job $jobId: Worker gestartet via proc_open ($bin)");
        return true;
    }
    import_worker_log("job $jobId: proc_open fehlgeschlagen");

    // Fallback fuer Hoster ohne proc_open, aber mit exec():
    if (PHP_OS_FAMILY !== 'Windows' && function_exists('exec')) {
        @exec('nohup ' . $cmd . ' > ' . $null . ' 2>&1 &');
        import_worker_log("job $jobId: Start via exec-Fallback (nohup) abgesetzt");
        return true;
    }
    return false;
}