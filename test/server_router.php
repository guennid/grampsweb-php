<?php
/**
 * Router fuer den PHP-Built-in-Server in Tests/CI:
 *   php -S 127.0.0.1:8080 test/server_router.php
 *
 * Leitet /api/... auf api/index.php um (wie Apache mod_rewrite/Verzeichnis),
 * liefert vorhandene Dateien direkt aus und beantwortet Unbekanntes mit 404.
 * Nicht fuer den Produktivbetrieb gedacht; Apache/Nginx nutzen die normalen
 * .htaccess-/Server-Regeln.
 */
declare(strict_types=1);

$uri  = (string)($_SERVER['REQUEST_URI'] ?? '/');
$path = (string)parse_url($uri, PHP_URL_PATH);
$root = realpath(__DIR__ . '/..');

if ($path === '/api' || strpos($path, '/api/') === 0) {
    $_SERVER['SCRIPT_NAME']     = '/api/index.php';
    $_SERVER['SCRIPT_FILENAME'] = $root . '/api/index.php';
    $_SERVER['PHP_SELF']        = '/api/index.php';
    $_SERVER['PATH_INFO']       = substr($path, 4);
    require $root . '/api/index.php';
    return true;
}

$target = realpath($root . '/' . ltrim(rawurldecode($path), '/'));
if ($target !== false && strpos($target, $root) === 0 && is_file($target)) {
    return false; // PHP-Built-in-Server liefert Datei/Skript selbst aus
}

http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo "Not Found\n";
return true;
