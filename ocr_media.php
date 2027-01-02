<?php
/**
 * Optionaler OCR-Lauf fuer Bildmedien per CLI (Tesseract).
 * Shared Hosting ohne Tesseract: Texte koennen im Medienformular manuell
 * erfasst werden; die Suche durchsucht beide Quellen.
 *
 * Aufruf:
 *   php ocr_media.php --id=123
 *   php ocr_media.php --all [--force] [--limit=50]
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/ocr_lib.php';

$opts = getopt('', ['id:', 'all', 'force', 'limit:']);
$id = isset($opts['id']) ? (int)$opts['id'] : 0;
$all = isset($opts['all']);
$force = isset($opts['force']);
$limit = isset($opts['limit']) ? max(1, min(500, (int)$opts['limit'])) : 50;

$pdo = db();
media_ensure_ocr_schema($pdo);

if (!ocr_available()) {
    fwrite(STDERR, "OCR nicht verfuegbar: Tesseract-Binary nicht gefunden oder proc_open deaktiviert.\n");
    exit(1);
}

if ($id > 0) {
    $res = ocr_run_media($pdo, $id);
    if (!empty($res['ok'])) {
        echo "Medien-ID $id: OK (" . mb_strlen((string)$res['text']) . " Zeichen)\n";
        exit(0);
    }
    ocr_mark_failed($pdo, $id, (string)$res['error']);
    fwrite(STDERR, "Medien-ID $id: Fehler: " . $res['error'] . "\n");
    exit(1);
}

$conds = ["file_name IS NOT NULL", "file_name <> ''"];
if (!$force) {
    $conds[] = "(ocr_status = '' OR ocr_status IS NULL OR ocr_status = 'failed')";
}
$sql = 'SELECT id, file_name FROM media WHERE ' . implode(' AND ', $conds) . ' ORDER BY id LIMIT ' . $limit;
$rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
if (!$rows) {
    echo "Keine Medien fuer OCR gefunden.\n";
    exit(0);
}
$ok = 0;
$failed = 0;
$skipped = 0;
foreach ($rows as $row) {
    $mid = (int)$row['id'];
    $file = (string)$row['file_name'];
    if (!media_is_image_file($file)) {
        $skipped++;
        continue;
    }
    $res = ocr_run_media($pdo, $mid);
    if (!empty($res['ok'])) {
        $ok++;
        echo "Medien-ID $mid: OK (" . mb_strlen((string)$res['text']) . " Zeichen)\n";
    } else {
        $failed++;
        ocr_mark_failed($pdo, $mid, (string)$res['error']);
        echo "Medien-ID $mid: Fehler: " . $res['error'] . "\n";
    }
}
echo "Fertig: $ok OK, $failed Fehler, $skipped uebersprungen.\n";
exit($failed > 0 && $ok === 0 ? 1 : 0);
