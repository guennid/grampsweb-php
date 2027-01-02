<?php
/**
 * Backup-Download: nur fuer angemeldete Administratoren, nur per POST-Button
 * mit CSRF-Token. Die Backup-Dateien liegen geschuetzt im Backup-Ordner und
 * sind nie direkt per URL erreichbar.
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/backup_lib.php';
require_login();

if ((current_user()['role'] ?? '') !== 'admin') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo L('backup.err_forbidden');
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: text/plain; charset=utf-8');
    echo L('backup.err_forbidden');
    exit;
}
csrf_check();

$file = (string)($_POST['file'] ?? '');
$path = backup_resolve_path($file);
if ($path === null) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo L('backup.err_not_found');
    exit;
}

while (ob_get_level() > 0) {
    @ob_end_clean();
}
$name = basename($path);
$size = (int)filesize($path);
$isEncrypted = substr($name, -5) === '.gbak';
header('Content-Type: ' . ($isEncrypted ? 'application/octet-stream' : 'application/zip'));
header('Content-Disposition: attachment; filename="' . $name . '"');
header('Content-Length: ' . $size);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');
header('Pragma: no-cache');
readfile($path);
exit;
