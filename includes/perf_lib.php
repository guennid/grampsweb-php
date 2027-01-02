<?php
/**
 * Leichtgewichtiges Performance-Monitoring (nur Entwicklungsmodus bzw.
 * GRAMPS_PERF=1): Request-Dauer, Speicherbedarf und MySQL-Query-Zaehler.
 * In Produktion sind alle Funktionen No-ops (keine Header/Ausgaben/Queries).
 */

function perf_enabled(): bool
{
    static $enabled = null;
    if ($enabled !== null) {
        return $enabled;
    }
    $env = getenv('GRAMPS_PERF');
    $enabled = ($env === '1' || $env === 'true')
        || (defined('APP_ENV') && in_array(strtolower((string)APP_ENV), ['development', 'dev'], true))
        || (defined('APP_PERF') && APP_PERF);
    if (!$enabled && isset($_SERVER['HTTP_X_GRAMPS_PERF']) && (string)$_SERVER['HTTP_X_GRAMPS_PERF'] === '1'
        && function_exists('is_editor') && is_editor()) {
        // Nicht oeffentlich aktivierbar; nur fuer angemeldete Redakteure/Admins.
        $enabled = true;
    }
    return $enabled;
}

function perf_request_start(): void
{
    if (!perf_enabled()) {
        return;
    }
    if (!isset($GLOBALS['_perf_start'])) {
        $GLOBALS['_perf_start'] = microtime(true);
        $GLOBALS['_perf_mem_start'] = memory_get_usage(true);
    }
}

/** Session-Query-Zaehler (Questions) der aktuellen MySQL-Verbindung. */
function perf_session_questions(PDO $pdo): ?int
{
    try {
        $st = $pdo->query("SHOW SESSION STATUS LIKE 'Questions'");
        $row = $st ? $st->fetch(PDO::FETCH_NUM) : false;
        if ($st) {
            $st->closeCursor();
        }
        return (is_array($row) && isset($row[1])) ? (int)$row[1] : null;
    } catch (Throwable $e) {
        return null;
    }
}

/** Wird von db() nach dem ersten Verbindungsaufbau aufgerufen. */
function perf_db_connected(PDO $pdo): void
{
    if (!perf_enabled()) {
        return;
    }
    perf_request_start();
    if (!isset($GLOBALS['_perf_q_base'])) {
        $GLOBALS['_perf_q_base'] = perf_session_questions($pdo);
    }
}

/** Request-Statistik fuer Entwicklungsmodus/Debug-Kommentar. */
function perf_request_finish(?PDO $pdo = null): array
{
    if (!perf_enabled()) {
        return ['enabled' => false];
    }
    $start = (float)($GLOBALS['_perf_start'] ?? microtime(true));
    $mem0 = (int)($GLOBALS['_perf_mem_start'] ?? 0);
    $queries = null;
    try {
        $pdo = $pdo ?: (function_exists('db') ? db() : null);
        if ($pdo instanceof PDO && isset($GLOBALS['_perf_q_base']) && $GLOBALS['_perf_q_base'] !== null) {
            $now = perf_session_questions($pdo);
            if ($now !== null) {
                // Der abschliessende Status-Query zaehlt selbst mit.
                $queries = max(0, $now - (int)$GLOBALS['_perf_q_base'] - 1);
            }
        }
    } catch (Throwable $e) {
        $queries = null;
    }
    return [
        'enabled' => true,
        'time_ms' => round((microtime(true) - $start) * 1000, 1),
        'queries' => $queries,
        'memory_mb' => round((memory_get_peak_usage(true)) / 1048576, 2),
        'memory_delta_mb' => $mem0 > 0 ? round((memory_get_usage(true) - $mem0) / 1048576, 2) : 0.0,
    ];
}

/** Callback mit Zeit-/Query-/Speichermessung ausfuehren (fuer Benchmarks/Tests). */
function perf_measure(PDO $pdo, callable $fn): array
{
    $t0 = microtime(true);
    $q0 = perf_session_questions($pdo);
    $m0 = memory_get_usage(true);
    $result = $fn();
    $q1 = perf_session_questions($pdo);
    $ms = round((microtime(true) - $t0) * 1000, 2);
    $queries = ($q0 !== null && $q1 !== null) ? max(0, $q1 - $q0 - 1) : null;
    return [
        'ms' => $ms,
        'queries' => $queries,
        'memory_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
        'alloc_mb' => round(max(0, memory_get_usage(true) - $m0) / 1048576, 2),
        'result' => $result,
    ];
}
