<?php
/**
 * Sprachumschalter: setzt die Sprache (Session + Cookie, fuer angemeldete
 * Benutzer zusaetzlich dauerhaft in der DB) und leitet zurueck.
 */
require_once __DIR__ . '/includes/functions.php';
start_session();

$l = (string)($_GET['l'] ?? '');
if (isset(lang_available()[$l])) {
    $_SESSION['lang'] = $l;
    setcookie('lang', $l, time() + 60 * 60 * 24 * 365, '/', '', !empty($_SERVER['HTTPS']), true);
    // fuer angemeldete Benutzer dauerhaft merken
    if (!empty($_SESSION['user_id'])) {
        user_save_lang((int)$_SESSION['user_id'], $l);
    }
}

// Ziel: uebergebenes "back"-URL (nur lokale Seiten) oder HTTP_REFERER oder Startseite
$back = (string)($_GET['back'] ?? '');
if ($back === '' || !preg_match('~^[A-Za-z0-9_\-./?=&%#]+$~', $back) || str_contains($back, '//')) {
    $ref = (string)($_SERVER['HTTP_REFERER'] ?? '');
    $back = ($ref !== '' && str_contains($ref, (string)($_SERVER['HTTP_HOST'] ?? '___')))
        ? $ref
        : 'index.php';
}
header('Location: ' . $back);
exit;