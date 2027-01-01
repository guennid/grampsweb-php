<?php
/**
 * Saubere Fehlerseite fuer 403/404/500 (auch als Apache-ErrorDocument-Ziel).
 * Aufruf: error.php?code=404 (oder 403/500)
 */
require_once __DIR__ . '/includes/functions.php';

$code = (int)($_GET['code'] ?? 404);
if (!in_array($code, [403, 404, 500], true)) {
    $code = 404;
}
http_response_code($code);
if (!headers_sent()) {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    header('X-Robots-Tag: noindex, nofollow');
}
echo app_error_document($code);
exit;
