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
$cfg = $types[$type];

// Label fuer das Protokoll noch lesen (vor dem Loeschen)
$stmt = db()->prepare("SELECT * FROM `{$cfg['table']}` WHERE id = ?");
$stmt->execute([$id]);
$row = $stmt->fetch();

if ($row) {
    db()->prepare("DELETE FROM `{$cfg['table']}` WHERE id = ?")->execute([$id]);
    // Medien: zugehoerige Datei entfernen, sofern kein anderer Datensatz sie nutzt
    if ($type === 'media' && !empty($row['file_name'])) {
        media_delete_file_if_unreferenced(db(), (string)$row['file_name']);
    }
    crud_log_change($type, $id, crud_label($type, $row), 'Geloescht');
}

header('Location: list.php?type=' . urlencode($type) . '&deleted=1');
exit;