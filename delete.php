<?php
/**
 * Objekt loeschen (POST only, CSRF-geschuetzt).
 * Zugriff nur fuer Redakteure (admin/editor).
 *
 * Aufruf: delete.php  (per POST-Formular aus Liste/Detailseite)
 *   POST: type, id, csrf_token
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/detail_helpers.php';
require_once __DIR__ . '/includes/crud_config.php';
require_once __DIR__ . '/includes/trash_lib.php';
require_login();
require_editor();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit(L('delete.post_only'));
}
csrf_check();

$types = crud_types();
$type  = $_POST['type'] ?? '';
$id    = (int)($_POST['id'] ?? 0);

if (!isset($types[$type]) || $id <= 0) {
    http_response_code(400);
    exit(L('delete.invalid_input'));
}

try {
    // Objekt in den Papierkorb des angemeldeten Benutzers verschieben
    // (inkl. Schnappschuss, Protokolleintrag und Schutz der Mediendatei).
    trash_delete_object(db(), $type, $id, current_user());
} catch (Throwable $ex) {
    http_response_code(500);
    exit(e(L('trash.err_delete', $ex->getMessage())));
}

header('Location: list.php?type=' . urlencode($type) . '&deleted=1');
exit;