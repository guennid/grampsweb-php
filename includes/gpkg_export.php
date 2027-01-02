<?php
/**
 * Gramps-XML-Paket (.gpkg): tar.gz-Archiv mit data.gramps (gzip-komprimiertes
 * Gramps-XML inkl. Medienobjekten) und allen referenzierten Mediendateien.
 * Reine PHP-Implementierung ohne externe Werkzeuge (PHP 7.4+).
 */

require_once __DIR__ . '/xml_export.php';

/** Sicheren relativen Pfad fuer Medien im Paket erzeugen. */
function gpkg_sanitize_media_path(string $fileName, string $grampsId = '', int $mediaId = 0): string
{
    $rel = str_replace('\\', '/', trim($fileName));
    $rel = preg_replace('/[\x00-\x1f\x7f]/', '', $rel);
    $rel = (string)$rel;
    if (preg_match('#^[A-Za-z]:/#', $rel)) {
        $rel = substr($rel, 3);
    }
    $rel = ltrim($rel, '/');
    $parts = explode('/', $rel);
    $safe = [];
    foreach ($parts as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            // Pfadausbruch verhindern: auf Dateinamen zurueckfallen
            $safe = [basename($rel)];
            break;
        }
        $safe[] = $part;
    }
    if (!$safe) {
        $base = $grampsId !== '' ? $grampsId : ('medium-' . $mediaId);
        $safe = ['media', $base . '.bin'];
    }
    $path = implode('/', $safe);
    if (strtolower($path) === 'data.gramps') {
        $path = 'media/' . $path;
    }
    return $path;
}

/** Tar-Header (ustar) fuer eine Datei/einen Ordner erzeugen. */
function gpkg_tar_header(string $name, int $size, int $mtime, string $type = '0'): string
{
    $name = ltrim(str_replace('\\', '/', $name), '/');
    $prefix = '';
    $short = $name;
    if (strlen($name) > 100) {
        $split = -1;
        $len = strlen($name);
        for ($i = 0; $i < $len; $i++) {
            if ($name[$i] === '/' && $i <= 155 && ($len - $i - 1) <= 100 && ($len - $i - 1) > 0) {
                $split = $i;
            }
        }
        if ($split > 0) {
            $prefix = substr($name, 0, $split);
            $short = substr($name, $split + 1);
        } else {
            $short = substr($name, 0, 100);
        }
    }
    $short = str_pad($short, 100, "\0");
    $mode = sprintf('%07o', 0644) . "\0";
    $uid = sprintf('%07o', 0) . "\0";
    $gid = sprintf('%07o', 0) . "\0";
    $sizeField = sprintf('%011o', max(0, $size)) . "\0";
    $mtimeField = sprintf('%011o', max(0, $mtime)) . "\0";
    $h = $short . $mode . $uid . $gid . $sizeField . $mtimeField
        . '        ' . $type . str_repeat("\0", 100)
        . "ustar\0" . '00'
        . str_pad('', 32, "\0") . str_pad('', 32, "\0")
        . str_repeat("\0", 8) . str_repeat("\0", 8)
        . str_pad($prefix, 155, "\0")
        . str_repeat("\0", 12);
    $sum = 0;
    $len = strlen($h);
    for ($i = 0; $i < $len; $i++) {
        $sum += ord($h[$i]);
    }
    $chk = sprintf('%06o', $sum) . "\0 ";
    return substr_replace($h, $chk, 148, 8);
}

/** Datei in den gz-Tar-Stream schreiben (512-Byte-Bloecke). */
function gpkg_tar_write_file($gz, string $entryName, string $sourcePath, ?int $mtime = null): bool
{
    $size = @filesize($sourcePath);
    if ($size === false) {
        return false;
    }
    $in = @fopen($sourcePath, 'rb');
    if ($in === false) {
        return false;
    }
    $mtime = $mtime ?? (int)@filemtime($sourcePath);
    $header = gpkg_tar_header($entryName, (int)$size, $mtime);
    if (@gzwrite($gz, $header) === false) {
        fclose($in);
        return false;
    }
    $written = 0;
    while (!feof($in)) {
        $chunk = fread($in, 262144);
        if ($chunk === false) {
            break;
        }
        if ($chunk === '') {
            continue;
        }
        $n = @gzwrite($gz, $chunk);
        if ($n === false) {
            fclose($in);
            return false;
        }
        $written += strlen($chunk);
    }
    fclose($in);
    $pad = (512 - ($written % 512)) % 512;
    if ($pad > 0 && @gzwrite($gz, str_repeat("\0", $pad)) === false) {
        return false;
    }
    return true;
}

/**
 * .gpkg-Archiv erzeugen.
 * Rueckgabe: ['ok'=>bool, 'file'=>string, 'size'=>int, 'media'=>int, 'skipped_media'=>int,
 *             'xml_bytes'=>int, 'error'=>string]
 */
function gpkg_build_archive(PDO $pdo, string $outPath): array
{
    @set_time_limit(0);
    $out = [
        'ok' => false, 'file' => basename($outPath), 'size' => 0,
        'media' => 0, 'skipped_media' => 0, 'xml_bytes' => 0, 'error' => '',
    ];
    $tmpXml = null;
    $tmpData = null;
    $part = $outPath . '.part-' . bin2hex(random_bytes(5));
    $gz = false;
    try {
        $mediaMap = [];
        $mediaEntries = [];
        $rows = $pdo->query('SELECT id, gramps_id, file_name FROM media ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $seenPaths = [];
        foreach ($rows as $m) {
            $file = trim((string)($m['file_name'] ?? ''));
            if ($file === '') {
                continue;
            }
            $path = media_path($file);
            if ($path === null || !is_file($path)) {
                $out['skipped_media']++;
                continue;
            }
            $entry = gpkg_sanitize_media_path($file, (string)$m['gramps_id'], (int)$m['id']);
            $mediaMap[(int)$m['id']] = $entry;
            if (!isset($seenPaths[$entry])) {
                $seenPaths[$entry] = true;
                $mediaEntries[] = ['entry' => $entry, 'path' => $path];
            }
        }

        // 1) Gramps-XML mit angepassten Medienpfaden schreiben
        $tmpXml = tempnam(sys_get_temp_dir(), 'gwgpkgxml');
        if ($tmpXml === false) {
            throw new RuntimeException('Temp-Datei nicht moeglich.');
        }
        $fh = @fopen($tmpXml, 'wb');
        if ($fh === false) {
            throw new RuntimeException('Temp-Datei nicht schreibbar.');
        }
        grampsweb_export_xml($pdo, true, $fh, $mediaMap);
        fclose($fh);
        $out['xml_bytes'] = (int)@filesize($tmpXml);

        // 2) data.gramps gzip-komprimieren
        $tmpData = tempnam(sys_get_temp_dir(), 'gwgpkgdata');
        if ($tmpData === false) {
            throw new RuntimeException('Temp-Datei nicht moeglich.');
        }
        $in = @fopen($tmpXml, 'rb');
        $gzx = @gzopen($tmpData, 'wb4');
        if ($in === false || $gzx === false) {
            if ($in !== false) {
                fclose($in);
            }
            if ($gzx !== false) {
                gzclose($gzx);
            }
            throw new RuntimeException('data.gramps nicht komprimierbar.');
        }
        while (!feof($in)) {
            $chunk = fread($in, 262144);
            if ($chunk === false) {
                break;
            }
            if ($chunk !== '') {
                gzwrite($gzx, $chunk);
            }
        }
        fclose($in);
        gzclose($gzx);

        // 3) tar.gz schreiben
        $gz = @gzopen($part, 'wb6');
        if ($gz === false) {
            throw new RuntimeException('Archiv nicht schreibbar.');
        }
        if (!gpkg_tar_write_file($gz, 'data.gramps', $tmpData, time())) {
            throw new RuntimeException('data.gramps nicht schreibbar.');
        }
        foreach ($mediaEntries as $me) {
            if (!gpkg_tar_write_file($gz, $me['entry'], $me['path'])) {
                throw new RuntimeException(L('export.gpkg_media_error', $me['entry']));
            }
            $out['media']++;
        }
        gzwrite($gz, str_repeat("\0", 1024));
        gzclose($gz);
        $gz = false;

        if (is_file($outPath)) {
            @unlink($outPath);
        }
        if (!@rename($part, $outPath)) {
            throw new RuntimeException('Archiv nicht speicherbar.');
        }
        $out['ok'] = true;
        $out['size'] = (int)@filesize($outPath);
        $out['file'] = basename($outPath);
        return $out;
    } catch (Throwable $e) {
        $out['error'] = $e->getMessage();
        return $out;
    } finally {
        if ($gz !== false && is_resource($gz)) {
            @gzclose($gz);
        }
        foreach ([$tmpXml, $tmpData, $part] as $tmp) {
            if (is_string($tmp) && $tmp !== '' && is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }
}
