<?php
/**
 * Testet den Slice-Modus: Job anlegen und import_job_slice() mit Budget 0
 * so oft aufrufen, bis der Job fertig ist. Erwartung: mehrere Scheiben
 * (Resume ueber resume_state), am Ende 1600 Personen in der DB.
 */
require __DIR__ . '/../includes/functions.php';
require __DIR__ . '/../includes/import_jobs.php';
require __DIR__ . '/../includes/import_job_run.php';

$pdo = db();
import_jobs_ensure_schema($pdo);

$src = __DIR__ . DIRECTORY_SEPARATOR . 'big_export.xml';
if (!is_file($src)) {
    echo "big_export.xml fehlt — erst make_big.php ausfuehren\n";
    exit(1);
}
$dst = import_jobs_dir() . DIRECTORY_SEPARATOR . 'slice_test.xml';
copy($src, $dst);

$pdo->prepare("INSERT INTO import_jobs (user_id, filename, path, replace_flag, wipe_flag, status, phase, processed, created_at) VALUES (?,?,?,?,?, 'queued', '', 0, NOW())")
    ->execute([1, 'slice_test.xml', $dst, 0, 1]);
$jobId = (int)$pdo->lastInsertId();
echo "Job $jobId angelegt\n";

$slices = 0;
for ($i = 0; $i < 30; $i++) {
    $st = $pdo->prepare('SELECT * FROM import_jobs WHERE id = ?');
    $st->execute([$jobId]);
    $job = $st->fetch();
    if ($job['status'] !== 'queued' && $job['status'] !== 'running') {
        break;
    }
    // Budget 0: jeder Slice wirft am ersten Chunk-Rand => max. 500 Objekte
    import_job_slice($job, 0);
    $slices++;
    $st->execute([$jobId]);
    $job = $st->fetch();
    echo "Tick $i: status={$job['status']} phase={$job['phase']} processed={$job['processed']} resume=" . ($job['resume_state'] ?: '-') . "\n";
}

echo "Scheiben: $slices\n";
echo "final: {$job['status']}\n";
if ($job['status'] === 'failed') {
    echo "FEHLER: {$job['error']}\n";
    exit(1);
}
$res = json_decode((string)$job['result'], true) ?: [];
echo "result person=" . ($res['person'] ?? '?') . "\n";
$n = (int)$pdo->query('SELECT COUNT(*) FROM people')->fetchColumn();
echo "DB people: $n\n";
@unlink($dst);
echo ($job['status'] === 'done' && $n === 1600 && ($res['person'] ?? 0) === 1600 ? "OK\n" : " NICHT OK\n");