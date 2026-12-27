<?php
/**
 * Objekttyp-Editor: Anlegen neuer Objekte (und Fallback zum Bearbeiten).
 * Zugriff nur fuer Redakteure (admin/editor).
 *
 * Typisches Anlegen:  edit.php?type=people
 * Bestehende Objekte werden direkt auf ihrer Detailseite bearbeitet
 * (z. B. person.php?id=5&edit=1) – diese Seite dient dann als Ausweichziel.
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/detail_helpers.php';
require_once __DIR__ . '/includes/crud_form.php';
require_login();
require_editor();

$types = crud_types();
$type  = $_GET['type'] ?? $_POST['type'] ?? '';
if (!isset($types[$type])) {
    http_response_code(404);
    $type = 'people';
}
$cfg   = $types[$type];
$id    = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
$isNew = $id <= 0;
$row   = null;
$errors = [];
$values = [];

if (!$isNew) {
    $stmt = db()->prepare("SELECT * FROM `{$cfg['table']}` WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        dt_not_found($cfg['label'], 'list.php?type=' . urlencode($type), L('edit.back_to_list'));
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    [$errors, $data, $values] = crud_build_data($type);
    if (!$errors) {
        $newId = crud_store($type, $isNew ? null : $row, $data);
        header('Location: ' . $cfg['detail'] . '?id=' . $newId . '&saved=1');
        exit;
    }
} else {
    $values = $row ?? [];
}

$cancelHref = $isNew ? 'list.php?type=' . urlencode($type) : $cfg['detail'] . '?id=' . $id;

$page_title = $isNew
    ? L('edit.page_title_new', $cfg['label'])
    : L('edit.page_title_edit', $cfg['label']);
$active     = $type;
include __DIR__ . '/includes/header.php';

echo dt_back_link($isNew ? 'list.php?type=' . urlencode($type) : $cfg['detail'] . '?id=' . $id,
                  $isNew ? L('edit.back_to_list') : L('edit.back_to_detail'));

echo crud_form_html(
    $type,
    $isNew ? null : $row,
    $values,
    $errors,
    'edit.php?type=' . urlencode($type) . ($isNew ? '' : '&id=' . $id),
    ['csrf_token' => csrf_token(), 'type' => $type] + ($isNew ? [] : ['id' => $id]),
    $isNew ? L('edit.create', $cfg['label']) : L('common.save'),
    $cancelHref
);

include __DIR__ . '/includes/footer.php';