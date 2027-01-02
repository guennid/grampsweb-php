<?php
/**
 * Medien-OCR: optionaler Tesseract-Aufruf (proc_open) mit Fallback auf
 * manuell erfassten/transkribierten Text. Der Text wird in media.ocr_text
 * gespeichert und von der Medien-Suche durchsucht.
 */

function media_ensure_ocr_schema(?PDO $pdo = null): void
{
    static $done = [];
    $pdo = $pdo ?: db();
    $key = spl_object_id($pdo);
    if (!empty($done[$key])) {
        return;
    }
    try {
        $cols = [];
        foreach ($pdo->query('SHOW COLUMNS FROM media')->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cols[(string)$c['Field']] = true;
        }
        if (!isset($cols['ocr_text'])) {
            $pdo->exec('ALTER TABLE media ADD COLUMN ocr_text MEDIUMTEXT NULL');
        }
        if (!isset($cols['ocr_status'])) {
            $pdo->exec("ALTER TABLE media ADD COLUMN ocr_status VARCHAR(20) NOT NULL DEFAULT ''");
        }
        if (!isset($cols['ocr_updated_at'])) {
            $pdo->exec('ALTER TABLE media ADD COLUMN ocr_updated_at DATETIME NULL');
        }
        if (!isset($cols['ocr_error'])) {
            $pdo->exec('ALTER TABLE media ADD COLUMN ocr_error VARCHAR(255) NULL');
        }
        if (function_exists('db_ensure_index')) {
            db_ensure_index($pdo, 'media', 'ft_media_search',
                'FULLTEXT KEY ft_media_search (title, description, file_name, gramps_id, ocr_text)');
        }
    } catch (Throwable $e) {
        // Tabelle fehlt in sehr alten Installationen
    }
    $done[$key] = true;
}

function ocr_tesseract_binary(): string
{
    $env = getenv('GRAMPS_TESSERACT');
    $bin = trim(setting_get('ocr_tesseract_path', ''));
    if ($bin === '' && $env !== false && trim((string)$env) !== '') {
        $bin = trim((string)$env);
    }
    if ($bin === '') {
        $bin = 'tesseract';
    }
    return $bin;
}

/** Ist ein OCR-Aufruf moeglich (proc_open erlaubt und Binary auffindbar)? */
function ocr_available(): bool
{
    if (!function_exists('proc_open')) {
        return false;
    }
    $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
    if (in_array('proc_open', $disabled, true)) {
        return false;
    }
    $bin = ocr_tesseract_binary();
    if (strpos($bin, '/') !== false || strpos($bin, '\\') !== false) {
        return @is_file($bin) && @is_executable($bin);
    }
    $path = (string)getenv('PATH');
    foreach (explode(PATH_SEPARATOR, $path) as $dir) {
        $dir = rtrim($dir, '/\\');
        if ($dir === '') {
            continue;
        }
        foreach (['', '.exe', '.cmd', '.bat'] as $ext) {
            if (@is_file($dir . DIRECTORY_SEPARATOR . $bin . $ext)) {
                return true;
            }
        }
    }
    return false;
}

/**
 * OCR fuer ein Bildmedium ausfuehren. Rueckgabe ['ok'=>bool,'text'=>string,'error'=>string]
 */
function ocr_run_media(PDO $pdo, int $mediaId): array
{
    media_ensure_ocr_schema($pdo);
    $st = $pdo->prepare('SELECT * FROM media WHERE id = ?');
    $st->execute([$mediaId]);
    $m = $st->fetch(PDO::FETCH_ASSOC);
    if (!$m) {
        return ['ok' => false, 'text' => '', 'error' => L('media.file_missing')];
    }
    $file = trim((string)($m['file_name'] ?? ''));
    $path = $file !== '' ? media_path($file) : null;
    if ($path === null || !is_file($path)) {
        return ['ok' => false, 'text' => '', 'error' => L('media.file_missing_short')];
    }
    if (!media_is_image_file($file)) {
        return ['ok' => false, 'text' => '', 'error' => L('ocr.err_unsupported')];
    }
    if (!ocr_available()) {
        return ['ok' => false, 'text' => '', 'error' => L('ocr.err_unavailable')];
    }
    $bin = ocr_tesseract_binary();
    $lang = trim(setting_get('ocr_lang', 'deu+eng'));
    if ($lang === '') {
        $lang = 'deu+eng';
    }
    $cmd = escapeshellarg($bin) . ' ' . escapeshellarg($path) . ' stdout -l ' . escapeshellarg($lang);
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = @proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($proc)) {
        return ['ok' => false, 'text' => '', 'error' => L('ocr.err_unavailable')];
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    $text = trim((string)$stdout);
    if ($code !== 0 && $text === '') {
        return ['ok' => false, 'text' => '', 'error' => L('ocr.err_failed', trim((string)$stderr) ?: ('Exit ' . $code))];
    }
    ocr_save_text($pdo, $mediaId, $text, 'tesseract');
    return ['ok' => true, 'text' => $text, 'error' => ''];
}

function ocr_save_text(PDO $pdo, int $mediaId, string $text, string $source = 'manual'): void
{
    media_ensure_ocr_schema($pdo);
    $text = trim($text);
    $status = $text === '' ? '' : mb_substr($source !== '' ? $source : 'manual', 0, 20);
    $st = $pdo->prepare('UPDATE media SET ocr_text = ?, ocr_status = ?, ocr_error = NULL, ocr_updated_at = NOW() WHERE id = ?');
    $st->execute([$text !== '' ? $text : null, $status, $mediaId]);
    if (function_exists('app_cache_clear')) {
        app_cache_clear();
    }
}

function ocr_clear(PDO $pdo, int $mediaId): void
{
    ocr_save_text($pdo, $mediaId, '', '');
}

/** Fehlgeschlagenen OCR-Lauf vermerken (bestehender Text bleibt erhalten). */
function ocr_mark_failed(PDO $pdo, int $mediaId, string $error): void
{
    media_ensure_ocr_schema($pdo);
    try {
        $st = $pdo->prepare("UPDATE media SET ocr_status = 'failed', ocr_error = ?, ocr_updated_at = NOW() WHERE id = ?");
        $st->execute([mb_substr(trim($error), 0, 255), $mediaId]);
    } catch (Throwable $e) {
        // Statusspalte fehlt in sehr alten Installationen
    }
}
