<?php
/**
 * Wiederholbare Benchmark-Suite (CLI, PHP 7.4+):
 * misst Dauer, MySQL-Query-Anzahl und Speicher fuer zentrale Operationen.
 *
 * Aufruf:
 *   php benchmark.php [--json] [--repeat=3] [--only=db_ping,index_stats,...]
 *   optional: GRAMPS_BENCH_BUDGET_MS=<ms> (Exit-Code 1 bei Ueberschreitung)
 */
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/search_lib.php';
require_once __DIR__ . '/includes/tree_lib.php';
require_once __DIR__ . '/includes/merge_lib.php';
require_once __DIR__ . '/includes/websync_jsonl.php';

$json = in_array('--json', $argv ?? [], true);
$repeat = 1;
$only = null;
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (strpos($arg, '--repeat=') === 0) {
        $repeat = max(1, min(20, (int)substr($arg, 9)));
    } elseif (strpos($arg, '--only=') === 0) {
        $only = array_values(array_filter(array_map('trim', explode(',', substr($arg, 7)))));
    }
}

$pdo = db();
$firstGid = '';
try {
    $firstGid = (string)$pdo->query("SELECT gramps_id FROM people WHERE gramps_id <> '' LIMIT 1")->fetchColumn();
} catch (Throwable $e) {
    $firstGid = '';
}

$cases = [
    'db_ping' => static function () use ($pdo) {
        return (int)$pdo->query('SELECT 1')->fetchColumn();
    },
    'index_stats' => static function () use ($pdo) {
        return count(index_stats_cached($pdo, false));
    },
    'index_anniversaries' => static function () use ($pdo) {
        return (int)index_anniversaries_cached($pdo, false, (int)date('n'), (int)date('j'), 100)['total'];
    },
    'search_run' => static function () use ($pdo) {
        $f = search_filters_from_array(['q' => 'a']);
        $r = search_run($pdo, $f, 5, 1, true);
        return (int)($r['total'] ?? 0);
    },
    'search_ft_notes' => static function () use ($pdo) {
        $f = search_filters_from_array(['q' => 'Personen', 'type' => 'notes']);
        return (int)(search_run($pdo, $f, 10, 1, true)['total'] ?? 0);
    },
    'search_ft_citations' => static function () use ($pdo) {
        $f = search_filters_from_array(['q' => 'Personen', 'type' => 'citations']);
        return (int)(search_run($pdo, $f, 10, 1, true)['total'] ?? 0);
    },
    'search_ft_sources' => static function () use ($pdo) {
        $f = search_filters_from_array(['q' => 'Personen', 'type' => 'sources']);
        return (int)(search_run($pdo, $f, 10, 1, true)['total'] ?? 0);
    },
    'search_ft_places' => static function () use ($pdo) {
        $f = search_filters_from_array(['q' => 'Berlin', 'type' => 'places']);
        return (int)(search_run($pdo, $f, 10, 1, true)['total'] ?? 0);
    },
    'search_ft_media' => static function () use ($pdo) {
        $f = search_filters_from_array(['q' => 'Taufeintrag', 'type' => 'media']);
        return (int)(search_run($pdo, $f, 10, 1, true)['total'] ?? 0);
    },
    'tree_search' => static function () use ($pdo) {
        return count(tree_search($pdo, 'a', 20));
    },
    'duplicates_people' => static function () use ($pdo) {
        return (int)(merge_duplicates_page($pdo, 'people', 20, 0)['total'] ?? 0);
    },
    'jsonl_sample' => static function () use ($pdo, $firstGid) {
        if ($firstGid === '') {
            return 0;
        }
        return ws_jsonl_generate($pdo, static function (string $chunk): void {}, ['gramps_id' => $firstGid]);
    },
    'derived_audit' => static function () use ($pdo) {
        return (int)derived_tables_audit($pdo)['issues'];
    },
];

$results = [];
$overBudget = false;
$budget = getenv('GRAMPS_BENCH_BUDGET_MS');
$budgetMs = ($budget !== false && is_numeric($budget) && (float)$budget > 0) ? (float)$budget : 0.0;
foreach ($cases as $name => $fn) {
    if ($only !== null && !in_array($name, $only, true)) {
        continue;
    }
    $runs = [];
    foreach (range(1, $repeat) as $_) {
        $r = perf_measure($pdo, $fn);
        $runs[] = ['ms' => $r['ms'], 'queries' => $r['queries'], 'memory_mb' => $r['memory_mb']];
    }
    $ms = array_column($runs, 'ms');
    $queries = array_column($runs, 'queries');
    $avg = [
        'ms' => round(array_sum($ms) / count($ms), 2),
        'min_ms' => min($ms),
        'max_ms' => max($ms),
        'queries' => $queries,
        'runs' => count($runs),
    ];
    if ($budgetMs > 0 && $avg['ms'] > $budgetMs) {
        $overBudget = true;
    }
    $results[$name] = $avg;
}

$out = [
    'ok' => !$overBudget,
    'budget_ms' => $budgetMs > 0 ? $budgetMs : null,
    'repeat' => $repeat,
    'cases' => $results,
];
if ($json) {
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
} else {
    printf("%-20s %10s %10s %10s %10s\n", 'case', 'avg_ms', 'min_ms', 'max_ms', 'queries');
    foreach ($results as $name => $r) {
        $q = array_unique(array_map(static function ($v) { return $v === null ? '?' : (string)$v; }, $r['queries']));
        printf("%-20s %10.2f %10.2f %10.2f %10s\n", $name, $r['ms'], $r['min_ms'], $r['max_ms'], implode('/', $q));
    }
}
exit($overBudget ? 1 : 0);
