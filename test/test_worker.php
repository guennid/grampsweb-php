<?php
require __DIR__ . '/../includes/functions.php';
require __DIR__ . '/../includes/import_jobs.php';
require __DIR__ . '/../includes/import_job_run.php';
$pdo = db();
$src = __DIR__ . '/our_export.xml';
$dst = import_jobs_dir() . DIRECTORY_SEPARATOR . 'worker_test.xml';
copy($src, $dst);
$pdo->prepare("INSERT INTO import_jobs (user_id, filename, path, replace_flag, wipe_flag, status, phase, processed, created_at) VALUES (?,?,?,?,?, 'queued', '', 0, NOW())")
    ->execute([1, 'worker_test.xml', $dst, 0, 0]);
$jobId = (int)$pdo->lastInsertId();
import_job_run($pdo->query('SELECT * FROM import_jobs WHERE id=' . $jobId)->fetch());
$st = $pdo->prepare('SELECT status, phase, processed, result FROM import_jobs WHERE id = ?');
$st->execute([$jobId]);
$j = $st->fetch();
$res = json_decode((string)$j['result'], true) ?: [];
echo "status={$j['status']} phase={$j['phase']} processed={$j['processed']} person=" . ($res['person'] ?? '?') . "\n";
@unlink($dst);
echo ($j['status'] === 'done' ? "OK\n" : "FEHLER: {$j['error']}\n");
