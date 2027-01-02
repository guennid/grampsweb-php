<?php
/**
 * Geschuetzte Auslieferung von Mediendateien aus assets/media/.
 *
 * assets/media/ ist per .htaccess gesperrt; Dateien werden nur fuer
 * angemeldete Benutzer ueber diesen Endpunkt gestreamt. Unterstuetzt
 * ETag/Last-Modified (304), Cache-Header und HTTP-Range (206/416).
 *
 * Aufruf: media_file.php?name=<dateiname>
 */
require_once __DIR__ . '/includes/functions.php';
require_login();

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    http_response_code(405);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Method Not Allowed';
    exit;
}

$name = (string)($_GET['name'] ?? '');
if ($name === '' || !media_valid_file_name($name) || $name[0] === '.') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Datei nicht gefunden';
    exit;
}
$path = media_path($name);
if ($path === null || !is_file($path) || !is_readable($path)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Datei nicht gefunden';
    exit;
}
if (privacy_media_file_restricted($name)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Datei nicht gefunden';
    exit;
}

$serveName = $name;
$wantThumb = (($_GET['thumb'] ?? '') === '1');
$thumbSize = (int)($_GET['size'] ?? 0);
$thumbFormat = preg_replace('/[^a-z]/', '', strtolower((string)($_GET['format'] ?? '')));
if ($wantThumb && media_is_image_file($name)) {
    $tf = media_thumb_file($name, null, $thumbSize, $thumbFormat !== '' ? $thumbFormat : 'jpg');
    if ($tf !== null && $tf['thumb']) {
        $path = $tf['path'];
        $thumbFormat = (string)($tf['format'] ?? 'jpg');
        $thumbSize = (int)($tf['size'] ?? 0);
        $serveName = pathinfo($name, PATHINFO_FILENAME) . '.' . $thumbFormat;
    }
}

$size  = (int)filesize($path);
$mtime = (int)filemtime($path);
$etag  = '"' . md5($serveName . '|' . $size . '|' . $mtime . '|' . ($wantThumb ? 't' : 'o')
    . '|' . $thumbSize . '|' . $thumbFormat) . '"';
$lastModified = gmdate('D, d M Y H:i:s', $mtime) . ' GMT';

// Nur bekannte Bild-/PDF-Typen inline ausliefern; alles andere als Download
$allowed = media_allowed_types();
$ext = strtolower(pathinfo($serveName, PATHINFO_EXTENSION));
$inline = isset($allowed[$ext]);
$mime = $inline ? $allowed[$ext] : 'application/octet-stream';

header('Content-Type: ' . $mime);
header('X-Content-Type-Options: nosniff');
header('Accept-Ranges: bytes');
header('Cache-Control: private, max-age=86400, must-revalidate');
header('ETag: ' . $etag);
header('Last-Modified: ' . $lastModified);
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment')
    . "; filename*=UTF-8''" . rawurlencode($serveName));

// Bedingte Anfragen (304)
$ifNoneMatch = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
if ($ifNoneMatch !== '' && ($ifNoneMatch === $etag || $ifNoneMatch === '*' || strpos($ifNoneMatch, $etag) !== false)) {
    http_response_code(304);
    header_remove('Content-Disposition');
    exit;
}
$ifModifiedSince = trim((string)($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? ''));
if ($ifNoneMatch === '' && $ifModifiedSince !== '') {
    $ims = strtotime($ifModifiedSince);
    if ($ims !== false && $ims >= $mtime) {
        http_response_code(304);
        header_remove('Content-Disposition');
        exit;
    }
}

// Range-Anfrage (nur ein Bereich; alles andere wird als Vollantwort behandelt)
$start = 0;
$end   = $size > 0 ? $size - 1 : 0;
$status = 200;
$rangeHeader = trim((string)($_SERVER['HTTP_RANGE'] ?? ''));
if ($rangeHeader !== '' && $size > 0 && strpos($rangeHeader, ',') === false) {
    if (preg_match('/^bytes=(\d*)-(\d*)$/', $rangeHeader, $m)) {
        $rStart = $m[1];
        $rEnd   = $m[2];
        if ($rStart === '' && $rEnd === '') {
            // ungueltig: ignorieren
        } elseif ($rStart === '') {
            // Suffix-Bereich: letzte N Bytes
            $suffix = (int)$rEnd;
            if ($suffix > 0) {
                $start = max(0, $size - $suffix);
                $end = $size - 1;
                $status = 206;
            }
        } else {
            $start = (int)$rStart;
            $end = $rEnd === '' ? $size - 1 : (int)$rEnd;
            if ($start >= $size || $start > $end) {
                http_response_code(416);
                header('Content-Range: bytes */' . $size);
                header_remove('Content-Disposition');
                header('Content-Length: 0');
                exit;
            }
            if ($end >= $size) {
                $end = $size - 1;
            }
            $status = 206;
        }
    }
}

http_response_code($status);
if ($status === 206) {
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
    header('Content-Length: ' . ($end - $start + 1));
} else {
    header('Content-Length: ' . $size);
}

if ($method === 'HEAD') {
    exit;
}

// Session-Lock vor dem Streamen freigeben, damit parallele Medienabrufe
// desselben Benutzers nicht auf den Abschluss des ersten Downloads warten.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

// Optional: Webserver uebernimmt die Auslieferung (X-Sendfile / X-Accel-Redirect).
// Nur vollstaendige GET-Antworten (Status 200); Range-Requests (206) streamt PHP.
if ($method === 'GET' && $status === 200) {
    $offload = media_offload_header($path);
    if ($offload !== null) {
        header_remove('Content-Length');
        header($offload['name'] . ': ' . $offload['value']);
        exit;
    }
}

$fh = fopen($path, 'rb');
if ($fh === false) {
    exit;
}
if ($start > 0) {
    fseek($fh, $start);
}
$remaining = $end - $start + 1;
while ($remaining > 0 && !feof($fh)) {
    $chunk = fread($fh, min(8192, $remaining));
    if ($chunk === false || $chunk === '') {
        break;
    }
    echo $chunk;
    $remaining -= strlen($chunk);
}
fclose($fh);
