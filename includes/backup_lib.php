<?php
/**
 * Backups und Housekeeping:
 *  - Vollbackup (Datenbank-Dump als gzip + assets/media + Konfiguration) als
 *    reines PHP-ZIP (Store-Methode, keine zip-Extension noetig)
 *  - Restore-Test (Integritaetspruefung: ZIP, Manifest, SQL-Dump, Medien- und
 *    Konfigurations-Prüfsummen, ohne die Datenbank zu veraendern)
 *  - Rotation (die neuesten N Backups behalten)
 *  - Housekeeping: alte login_attempts-/import_jobs-/changes-Eintraege in
 *    Archivtabellen verschieben (nichts wird geloescht)
 *  - optionaler naechtlicher Lauf (ohne Cron beim ersten Admin-Aufruf des
 *    Tages oder per backup_cron.php)
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/maintenance_lib.php';

/* ------------------------------------------------------------ Pfade/Helfer */

/**
 * PDO-Attribut fuer gepufferte/ungepufferte Abfragen. Ab PHP 8.5 ist die
 * Konstante PDO::MYSQL_ATTR_USE_BUFFERED_QUERY deprecated; Pdo\Mysql wird
 * bevorzugt, auf PHP 7.4-8.4 bleibt die klassische PDO-Konstante aktiv.
 */
function backup_pdo_buffered_attr(): int
{
    if (defined('Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY')) {
        return (int)constant('Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY');
    }
    return (int)PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;
}

/** Geschuetzter Backup-Ordner (Umgebung GRAMPS_BACKUP_DIR hat Vorrang). */
function backup_dir(): string
{
    $env = getenv('GRAMPS_BACKUP_DIR');
    if ($env !== false && trim((string)$env) !== '') {
        return rtrim((string)$env, '/\\');
    }
    if (defined('APP_BACKUP_DIR') && APP_BACKUP_DIR !== '') {
        return rtrim((string)APP_BACKUP_DIR, '/\\');
    }
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'backups';
}

/** Ordner anlegen (inkl. .htaccess-Sperre) und Schreibbarkeit pruefen. */
function backup_ensure_dir(?string $dir = null): string
{
    $dir = $dir !== null && $dir !== '' ? rtrim($dir, '/\\') : backup_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException(L('backup.err_dir', $dir));
    }
    if (!is_writable($dir)) {
        throw new RuntimeException(L('backup.err_dir', $dir));
    }
    $ht = $dir . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($ht)) {
        @file_put_contents(
            $ht,
            "# Kein direkter Web-Zugriff auf Backups\n"
            . "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n"
        );
    }
    return $dir;
}

/** Einstellung als Ganzzahl mit Grenzen lesen. */
function backup_setting_int(string $key, int $default, int $min, int $max): int
{
    $raw = trim(setting_get($key, (string)$default));
    if ($raw === '' || !preg_match('/^\d+$/', $raw)) {
        return $default;
    }
    $n = (int)$raw;
    return max($min, min($max, $n));
}

/** Dateinamen-Muster fuer Backups (keine Pfade, keine Sonderzeichen). */
function backup_valid_name(string $name): bool
{
    return preg_match('/^grampsweb-backup-\d{8}-\d{6}(?:-\d+)?\.(?:zip|gbak)$/', $name) === 1;
}

const BACKUP_ENC_MAGIC = 'GRAMPSBK1';

/** Ist die Datei ein verschluesselter Backup-Container (.gbak)? */
function backup_file_is_encrypted(string $path): bool
{
    if (!is_file($path)) {
        return false;
    }
    $fh = @fopen($path, 'rb');
    if ($fh === false) {
        return false;
    }
    $head = (string)fread($fh, strlen(BACKUP_ENC_MAGIC));
    fclose($fh);
    return $head === BACKUP_ENC_MAGIC;
}

/**
 * Datei mit Passwort AES-256-GCM verschluesseln (PBKDF2-SHA256).
 * Container: Magic(9) + Salt(16) + IV(12) + Tag(16) + Ciphertext.
 */
function backup_encrypt_file(string $src, string $dest, string $password): void
{
    if (!function_exists('openssl_encrypt')) {
        throw new RuntimeException(L('backup.err_openssl'));
    }
    $plain = @file_get_contents($src);
    if ($plain === false) {
        throw new RuntimeException(L('backup.err_read', $src));
    }
    $salt = random_bytes(16);
    $iv = random_bytes(12);
    $key = hash_pbkdf2('sha256', $password, $salt, 100000, 32, true);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, BACKUP_ENC_MAGIC, 16);
    if ($cipher === false || strlen($tag) !== 16) {
        throw new RuntimeException(L('backup.err_encrypt'));
    }
    $out = BACKUP_ENC_MAGIC . $salt . $iv . $tag . $cipher;
    if (@file_put_contents($dest, $out, LOCK_EX) === false) {
        throw new RuntimeException(L('backup.err_write'));
    }
}

/** Verschluesselte Backup-Datei entschluesseln und in Temp-ZIP schreiben. */
function backup_decrypt_to_temp(string $src, string $password): string
{
    if (!function_exists('openssl_decrypt')) {
        throw new RuntimeException(L('backup.err_openssl'));
    }
    $raw = @file_get_contents($src);
    if ($raw === false) {
        throw new RuntimeException(L('backup.err_read', $src));
    }
    $magicLen = strlen(BACKUP_ENC_MAGIC);
    if (strlen($raw) < $magicLen + 16 + 12 + 16 || substr($raw, 0, $magicLen) !== BACKUP_ENC_MAGIC) {
        throw new RuntimeException(L('backup.err_decrypt'));
    }
    $salt = substr($raw, $magicLen, 16);
    $iv = substr($raw, $magicLen + 16, 12);
    $tag = substr($raw, $magicLen + 28, 16);
    $cipher = substr($raw, $magicLen + 44);
    $key = hash_pbkdf2('sha256', $password, $salt, 100000, 32, true);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, BACKUP_ENC_MAGIC);
    if ($plain === false) {
        throw new RuntimeException(L('backup.err_decrypt'));
    }
    $tmp = tempnam(sys_get_temp_dir(), 'gwdec');
    if ($tmp === false || @file_put_contents($tmp, $plain, LOCK_EX) === false) {
        if ($tmp !== false) {
            @unlink($tmp);
        }
        throw new RuntimeException(L('backup.err_write'));
    }
    return $tmp;
}

/** Pfad zu einem Backup im Backup-Ordner aufloesen (oder null). */
function backup_resolve_path(string $name, ?string $dir = null): ?string
{
    $name = basename($name);
    if ($name === '' || !backup_valid_name($name)) {
        return null;
    }
    $dir = $dir !== null && $dir !== '' ? rtrim($dir, '/\\') : backup_dir();
    $path = $dir . DIRECTORY_SEPARATOR . $name;
    return is_file($path) ? $path : null;
}

function backup_meta_path(string $zipPath): string
{
    return $zipPath . '.meta.json';
}

function backup_read_meta(string $zipPath): array
{
    $file = backup_meta_path($zipPath);
    if (!is_file($file)) {
        return [];
    }
    $d = json_decode((string)@file_get_contents($file), true);
    return is_array($d) ? $d : [];
}

function backup_write_meta(string $zipPath, array $meta): void
{
    $json = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if ($json !== false) {
        @file_put_contents(backup_meta_path($zipPath), $json, LOCK_EX);
    }
}

/** Neuen eindeutigen Backup-Dateinamen im Ordner erzeugen. */
function backup_new_name(string $dir, bool $encrypted = false): string
{
    $ext = $encrypted ? '.gbak' : '.zip';
    $base = 'grampsweb-backup-' . date('Ymd-His');
    $name = $base . $ext;
    $n = 2;
    while (file_exists($dir . DIRECTORY_SEPARATOR . $name)
        || file_exists($dir . DIRECTORY_SEPARATOR . $name . '.meta.json')) {
        $name = $base . '-' . $n . $ext;
        $n++;
    }
    return $name;
}

/** Backup-Dateien im Ordner, neueste zuerst. */
function backup_list_paths(?string $dir = null): array
{
    $dir = $dir !== null && $dir !== '' ? rtrim($dir, '/\\') : backup_dir();
    if (!is_dir($dir)) {
        return [];
    }
    $out = [];
    $items = @scandir($dir);
    if (!is_array($items)) {
        return [];
    }
    foreach ($items as $it) {
        if (backup_valid_name($it) && is_file($dir . DIRECTORY_SEPARATOR . $it)) {
            $out[] = $dir . DIRECTORY_SEPARATOR . $it;
        }
    }
    usort($out, static function (string $a, string $b): int {
        $ka = backup_name_sort_key(basename($a));
        $kb = backup_name_sort_key(basename($b));
        if ($ka !== $kb) {
            return strcmp($kb, $ka);
        }
        return strcmp(basename($b), basename($a));
    });
    return $out;
}

/** Chronologischer Sortierschluessel aus dem Backup-Dateinamen. */
function backup_name_sort_key(string $name): string
{
    if (preg_match('/^grampsweb-backup-(\d{8})-(\d{6})(?:-(\d+))?\.zip$/', $name, $m)) {
        return $m[1] . $m[2] . sprintf('%010d', (int)($m[3] ?? 1));
    }
    return '0';
}

/** Backups fuer die Admin-Anzeige (inkl. Sidecar-Metadaten). */
function backup_list(?string $dir = null): array
{
    $out = [];
    foreach (backup_list_paths($dir) as $path) {
        $meta = backup_read_meta($path);
        $name = basename($path);
        $out[] = [
            'name'       => $name,
            'size'       => (int)@filesize($path),
            'mtime'      => (int)@filemtime($path),
            'created_at' => (string)($meta['created_at'] ?? date('c', (int)@filemtime($path))),
            'source'     => (string)($meta['source'] ?? 'manual'),
            'summary'    => is_array($meta['summary'] ?? null) ? $meta['summary'] : [],
            'verify'     => is_array($meta['verify'] ?? null) ? $meta['verify'] : null,
        ];
    }
    return $out;
}

/** Backup loeschen (ZIP + Sidecar). */
function backup_delete(string $name, ?string $dir = null): array
{
    $path = backup_resolve_path($name, $dir);
    if ($path === null) {
        return ['ok' => false, 'error' => L('backup.err_not_found')];
    }
    $okZip = @unlink($path);
    if (!$okZip) {
        return ['ok' => false, 'error' => L('backup.err_delete')];
    }
    $meta = backup_meta_path($path);
    if (is_file($meta)) {
        @unlink($meta);
    }
    return ['ok' => true, 'file' => basename($path)];
}

/** Rotation: nur die neuesten $keep Backups behalten. */
function backup_rotate(int $keep, ?string $dir = null): int
{
    $keep = max(1, $keep);
    $paths = backup_list_paths($dir);
    $removed = 0;
    foreach (array_slice($paths, $keep) as $old) {
        if (@unlink($old)) {
            $removed++;
            $meta = backup_meta_path($old);
            if (is_file($meta)) {
                @unlink($meta);
            }
        }
    }
    return $removed;
}

/* ------------------------------------------------------------ Sperre */

/**
 * Exklusiven Maintenance-Lock ausfuehren. Gibt Ergebnis des Callbacks oder
 * ['ok' => false, 'error' => ...] zurueck, wenn bereits ein Lauf aktiv ist.
 */
function backup_with_lock(callable $fn): array
{
    try {
        $dir = backup_ensure_dir();
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage(), 'locked' => false];
    }
    $lockPath = $dir . DIRECTORY_SEPARATOR . '.maintenance.lock';
    $lock = @fopen($lockPath, 'c');
    if ($lock === false) {
        return ['ok' => false, 'error' => L('backup.err_lock'), 'locked' => false];
    }
    if (!@flock($lock, LOCK_EX | LOCK_NB)) {
        @fclose($lock);
        return ['ok' => false, 'error' => L('backup.err_busy'), 'locked' => true];
    }
    try {
        return $fn($dir);
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage(), 'locked' => false];
    } finally {
        @flock($lock, LOCK_UN);
        @fclose($lock);
    }
}

/* ------------------------------------------------------------ ZIP (Store) */

function backup_zip_fwrite($fh, string $data): void
{
    $len = strlen($data);
    $off = 0;
    while ($off < $len) {
        $n = @fwrite($fh, $off === 0 ? $data : substr($data, $off));
        if ($n === false || $n <= 0) {
            throw new RuntimeException(L('backup.err_write'));
        }
        $off += $n;
    }
}

function backup_zip_dos(int $ts): array
{
    $t = getdate($ts);
    $year = max(1980, (int)$t['year']);
    $date = (($year - 1980) << 9) | ((int)$t['mon'] << 5) | (int)$t['mday'];
    $time = ((int)$t['hours'] << 11) | ((int)$t['minutes'] << 5) | (int)(((int)$t['seconds']) / 2);
    return [$time, $date];
}

function backup_zip_open(string $path): array
{
    $fh = @fopen($path, 'wb');
    if ($fh === false) {
        throw new RuntimeException(L('backup.err_write'));
    }
    return ['fh' => $fh, 'entries' => [], 'offset' => 0];
}

function backup_zip_add_string(array &$w, string $name, string $data, ?int $mtime = null): void
{
    $crc = (int)hexdec((string)hash('crc32b', $data));
    $size = strlen($data);
    $name = str_replace('\\', '/', $name);
    $nlen = strlen($name);
    if ($size > 0xFFFFFFFF) {
        throw new RuntimeException(L('backup.err_zip'));
    }
    [$time, $date] = backup_zip_dos($mtime ?? time());
    $offset = $w['offset'];
    $local = pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, $time, $date, $crc, $size, $size, $nlen, 0) . $name;
    backup_zip_fwrite($w['fh'], $local);
    if ($size > 0) {
        backup_zip_fwrite($w['fh'], $data);
    }
    $w['entries'][] = ['name' => $name, 'crc' => $crc, 'size' => $size, 'offset' => $offset, 'time' => $time, 'date' => $date];
    $w['offset'] = $offset + strlen($local) + $size;
}

function backup_zip_add_file(array &$w, string $name, string $sourcePath): void
{
    if (!is_file($sourcePath) || !is_readable($sourcePath)) {
        throw new RuntimeException(L('backup.err_read', $sourcePath));
    }
    $size = (int)filesize($sourcePath);
    if ($size > 0xFFFFFFFF) {
        throw new RuntimeException(L('backup.err_zip'));
    }
    $crcHex = hash_file('crc32b', $sourcePath);
    if ($crcHex === false) {
        throw new RuntimeException(L('backup.err_read', $sourcePath));
    }
    $crc = (int)hexdec((string)$crcHex);
    $name = str_replace('\\', '/', $name);
    $nlen = strlen($name);
    [$time, $date] = backup_zip_dos((int)@filemtime($sourcePath));
    $src = @fopen($sourcePath, 'rb');
    if ($src === false) {
        throw new RuntimeException(L('backup.err_read', $sourcePath));
    }
    try {
        $offset = $w['offset'];
        $local = pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, $time, $date, $crc, $size, $size, $nlen, 0) . $name;
        backup_zip_fwrite($w['fh'], $local);
        $written = 0;
        while (!feof($src)) {
            $chunk = fread($src, 1048576);
            if ($chunk === false) {
                throw new RuntimeException(L('backup.err_read', $sourcePath));
            }
            if ($chunk === '') {
                break;
            }
            backup_zip_fwrite($w['fh'], $chunk);
            $written += strlen($chunk);
        }
        if ($written !== $size) {
            throw new RuntimeException(L('backup.err_read', $sourcePath));
        }
        $w['entries'][] = ['name' => $name, 'crc' => $crc, 'size' => $size, 'offset' => $offset, 'time' => $time, 'date' => $date];
        $w['offset'] = $offset + strlen($local) + $size;
    } finally {
        @fclose($src);
    }
}

function backup_zip_close(array &$w): void
{
    $central = '';
    $count = 0;
    foreach ($w['entries'] as $e) {
        $name = $e['name'];
        $nlen = strlen($name);
        $central .= pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014b50, 20, 20, 0x0800, 0, $e['time'], $e['date'],
            $e['crc'], $e['size'], $e['size'], $nlen, 0, 0, 0, 0, 0, $e['offset']
        ) . $name;
        $count++;
    }
    $cdOffset = $w['offset'];
    backup_zip_fwrite($w['fh'], $central);
    $eocd = pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen($central), $cdOffset, 0);
    backup_zip_fwrite($w['fh'], $eocd);
    @fclose($w['fh']);
    $w['fh'] = null;
}

/** Zentrales Verzeichnis eines (Store-)ZIP-Archivs lesen. */
function backup_zip_scan(string $path): array
{
    $size = @filesize($path);
    if ($size === false || $size < 22) {
        throw new RuntimeException(L('backup.err_zip'));
    }
    $fh = @fopen($path, 'rb');
    if ($fh === false) {
        throw new RuntimeException(L('backup.err_read', $path));
    }
    try {
        $tailLen = min($size, 65557);
        fseek($fh, $size - $tailLen);
        $tail = (string)fread($fh, $tailLen);
        $pos = strrpos($tail, "\x50\x4b\x05\x06");
        if ($pos === false || strlen($tail) - $pos < 22) {
            throw new RuntimeException(L('backup.err_zip'));
        }
        $eocd = unpack(
            'vdisk/vcd_disk/ventries_disk/ventries/Vcd_size/Vcd_offset/vcomment_len',
            substr($tail, $pos + 4, 18)
        );
        if (!is_array($eocd)) {
            throw new RuntimeException(L('backup.err_zip'));
        }
        $count = (int)$eocd['entries'];
        $cdOffset = (int)$eocd['cd_offset'];
        if ($count < 0 || $cdOffset < 0 || $cdOffset >= $size) {
            throw new RuntimeException(L('backup.err_zip'));
        }
        fseek($fh, $cdOffset);
        $entries = [];
        for ($i = 0; $i < $count; $i++) {
            $hdr = (string)fread($fh, 46);
            if (strlen($hdr) < 46) {
                throw new RuntimeException(L('backup.err_zip'));
            }
            $u = unpack(
                'Vsig/vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcomp/Vuncomp/vnlen/velen/vclen/vdisk/viattr/Vext/Voffset',
                $hdr
            );
            if (!is_array($u) || (int)$u['sig'] !== 0x02014b50) {
                throw new RuntimeException(L('backup.err_zip'));
            }
            $name = (string)fread($fh, (int)$u['nlen']);
            if ((int)$u['elen'] > 0) {
                fseek($fh, (int)$u['elen'], SEEK_CUR);
            }
            if ((int)$u['clen'] > 0) {
                fseek($fh, (int)$u['clen'], SEEK_CUR);
            }
            $entries[$name] = [
                'name'   => $name,
                'method' => (int)$u['method'],
                'crc'    => (int)$u['crc'],
                'size'   => (int)$u['uncomp'],
                'comp'   => (int)$u['comp'],
                'offset' => (int)$u['offset'],
            ];
        }
        return $entries;
    } finally {
        @fclose($fh);
    }
}

/** Eintrag (Store-Methode) als String lesen (nur fuer kleine Dateien). */
function backup_zip_read_entry(string $path, array $entry, int $maxBytes = 1048576): string
{
    if ((int)$entry['method'] !== 0) {
        throw new RuntimeException(L('backup.err_zip'));
    }
    if ((int)$entry['size'] > $maxBytes) {
        throw new RuntimeException(L('backup.err_zip'));
    }
    $src = @fopen($path, 'rb');
    if ($src === false) {
        throw new RuntimeException(L('backup.err_read', $path));
    }
    try {
        fseek($src, (int)$entry['offset']);
        $hdr = (string)fread($src, 30);
        if (strlen($hdr) < 30) {
            throw new RuntimeException(L('backup.err_zip'));
        }
        $u = unpack('Vsig/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcomp/Vuncomp/vnlen/velen', $hdr);
        if (!is_array($u) || (int)$u['sig'] !== 0x04034b50) {
            throw new RuntimeException(L('backup.err_zip'));
        }
        $dataStart = (int)$entry['offset'] + 30 + (int)$u['nlen'] + (int)$u['elen'];
        fseek($src, $dataStart);
        $data = (string)fread($src, (int)$entry['size']);
        if (strlen($data) !== (int)$entry['size']) {
            throw new RuntimeException(L('backup.err_zip'));
        }
        return $data;
    } finally {
        @fclose($src);
    }
}

/** Eintrag (Store) in einen Temp-Dateistream kopieren. */
function backup_zip_extract_entry(string $path, array $entry, string $destFile): void
{
    if ((int)$entry['method'] !== 0) {
        throw new RuntimeException(L('backup.err_zip'));
    }
    $src = @fopen($path, 'rb');
    $dst = @fopen($destFile, 'wb');
    if ($src === false || $dst === false) {
        if ($src !== false) { @fclose($src); }
        if ($dst !== false) { @fclose($dst); }
        throw new RuntimeException(L('backup.err_read', $destFile));
    }
    try {
        fseek($src, (int)$entry['offset']);
        $hdr = (string)fread($src, 30);
        if (strlen($hdr) < 30) {
            throw new RuntimeException(L('backup.err_zip'));
        }
        $u = unpack('Vsig/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcomp/Vuncomp/vnlen/velen', $hdr);
        if (!is_array($u) || (int)$u['sig'] !== 0x04034b50) {
            throw new RuntimeException(L('backup.err_zip'));
        }
        fseek($src, (int)$entry['offset'] + 30 + (int)$u['nlen'] + (int)$u['elen']);
        $remaining = (int)$entry['size'];
        while ($remaining > 0) {
            $chunk = fread($src, min(1048576, $remaining));
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException(L('backup.err_zip'));
            }
            backup_zip_fwrite($dst, $chunk);
            $remaining -= strlen($chunk);
        }
    } finally {
        @fclose($src);
        @fclose($dst);
    }
}

/** SHA-256 eines ZIP-Eintrags (Store) streamend berechnen. */
function backup_zip_hash_entry(string $path, array $entry): string
{
    if ((int)$entry['method'] !== 0) {
        throw new RuntimeException(L('backup.err_zip'));
    }
    $src = @fopen($path, 'rb');
    if ($src === false) {
        throw new RuntimeException(L('backup.err_read', $path));
    }
    try {
        fseek($src, (int)$entry['offset']);
        $hdr = (string)fread($src, 30);
        if (strlen($hdr) < 30) {
            throw new RuntimeException(L('backup.err_zip'));
        }
        $u = unpack('Vsig/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcomp/Vuncomp/vnlen/velen', $hdr);
        if (!is_array($u) || (int)$u['sig'] !== 0x04034b50) {
            throw new RuntimeException(L('backup.err_zip'));
        }
        fseek($src, (int)$entry['offset'] + 30 + (int)$u['nlen'] + (int)$u['elen']);
        $ctx = hash_init('sha256');
        $remaining = (int)$entry['size'];
        while ($remaining > 0) {
            $chunk = fread($src, min(1048576, $remaining));
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException(L('backup.err_zip'));
            }
            hash_update($ctx, $chunk);
            $remaining -= strlen($chunk);
        }
        return hash_final($ctx);
    } finally {
        @fclose($src);
    }
}

/* ------------------------------------------------------------ DB-Dump */

function backup_sql_ident(string $name): string
{
    return '`' . str_replace('`', '``', $name) . '`';
}

/** Schnelles SQL-String-Quoting ohne PDO-Aufruf (ermöglicht Streaming). */
function backup_sql_quote(string $v): string
{
    return "'" . strtr($v, [
        '\\' => '\\\\',
        "'" => "\\'",
        "\0" => '\\0',
        "\n" => '\\n',
        "\r" => '\\r',
        "\x1a" => '\\Z',
    ]) . "'";
}

/**
 * Datenbank als gzip-komprimiertes SQL-Dumpfile schreiben (streaming).
 *
 * Die Tabellen werden einzeln per unbuffered SELECT gelesen und in Blöcken als
 * INSERT geschrieben. Das ist deutlich schneller als Keyset-Paging mit vielen
 * Einzelabfragen (besonders bei Tabellen mit zusammengesetztem Primärschlüssel)
 * und benötigt trotzdem nur wenig Speicher. Fällt unbuffered aus, wird buffered
 * gestreamt (fetch statt fetchAll).
 * Rueckgabe: tables => [[name, rows], ...], size, sha256, gz_size, gz_sha256
 */
function backup_dump_database(PDO $pdo, string $gzPath): array
{
    $gz = @gzopen($gzPath, 'wb4');
    if ($gz === false) {
        throw new RuntimeException(L('backup.err_write'));
    }
    $hash = hash_init('sha256');
    $plainSize = 0;
    $write = static function (string $s) use ($gz, $hash, &$plainSize): void {
        if ($s === '') {
            return;
        }
        hash_update($hash, $s);
        $plainSize += strlen($s);
        $off = 0;
        $len = strlen($s);
        while ($off < $len) {
            $n = @gzwrite($gz, $off === 0 ? $s : substr($s, $off));
            if ($n === false || $n <= 0) {
                throw new RuntimeException(L('backup.err_dump'));
            }
            $off += $n;
        }
    };
    $useUnbuffered = false;
    $bufferedAttr = backup_pdo_buffered_attr();
    try {
        $dbName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
        $write("-- Gramps-Web Backup\n");
        $write("-- Created: " . date('Y-m-d H:i:s') . "\n");
        $write("-- Database: " . $dbName . "\n");
        $write("-- Format: 1\n\n");
        $write("SET NAMES utf8mb4;\n");
        $write("SET FOREIGN_KEY_CHECKS=0;\n");
        $write("SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");

        $tableRows = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM);
        $tables = [];
        foreach ($tableRows as $tr) {
            $tables[] = (string)$tr[0];
        }
        sort($tables, SORT_STRING);
        $manifestTables = [];
        $batchSize = 500;
        if (defined('Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY') || defined('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY')) {
            try {
                $pdo->setAttribute($bufferedAttr, false);
                $useUnbuffered = true;
            } catch (Throwable $e) {
                $useUnbuffered = false;
            }
        }
        foreach ($tables as $table) {
            $qTable = backup_sql_ident($table);
            $createSt = $pdo->query('SHOW CREATE TABLE ' . $qTable);
            $createRow = $createSt !== false ? $createSt->fetch(PDO::FETCH_NUM) : false;
            if ($createSt instanceof PDOStatement) {
                try {
                    $createSt->closeCursor();
                } catch (Throwable $e) {
                    // ignorieren
                }
            }
            if (!is_array($createRow) || !isset($createRow[1])) {
                throw new RuntimeException(L('backup.err_dump'));
            }
            $write("-- Table: " . $table . "\n");
            $write('DROP TABLE IF EXISTS ' . $qTable . ";\n");
            $write((string)$createRow[1] . ";\n");

            $cols = null;
            $totalRows = 0;
            $valsSql = [];
            $st = null;
            try {
                $st = $pdo->query('SELECT * FROM ' . $qTable);
                if ($st !== false) {
                    while (($r = $st->fetch(PDO::FETCH_ASSOC)) !== false) {
                        if ($cols === null) {
                            $cols = array_keys($r);
                        }
                        $vals = [];
                        foreach ($cols as $c) {
                            $v = $r[$c] ?? null;
                            $vals[] = $v === null ? 'NULL' : backup_sql_quote((string)$v);
                        }
                        $valsSql[] = '(' . implode(',', $vals) . ')';
                        $totalRows++;
                        if (count($valsSql) === $batchSize) {
                            $write('INSERT INTO ' . $qTable . ' ('
                                . implode(', ', array_map('backup_sql_ident', $cols)) . ") VALUES\n"
                                . implode(",\n", $valsSql) . ";\n");
                            $valsSql = [];
                        }
                    }
                }
                if ($valsSql !== [] && $cols !== null) {
                    $write('INSERT INTO ' . $qTable . ' ('
                        . implode(', ', array_map('backup_sql_ident', $cols)) . ") VALUES\n"
                        . implode(",\n", $valsSql) . ";\n");
                }
            } finally {
                if ($st instanceof PDOStatement) {
                    try {
                        $st->closeCursor();
                    } catch (Throwable $e) {
                        // Cursor schließen darf den Dump nicht abbrechen
                    }
                }
            }
            $manifestTables[] = ['name' => $table, 'rows' => $totalRows];
            $write("\n");
        }
        $write("SET FOREIGN_KEY_CHECKS=1;\n");
        $write("-- Dump complete\n");
        $sha256 = hash_final($hash);
    } finally {
        if ($useUnbuffered) {
            try {
                $pdo->setAttribute($bufferedAttr, true);
            } catch (Throwable $e) {
                // ignorieren
            }
        }
        @gzclose($gz);
    }
    return [
        'tables'   => $manifestTables,
        'size'     => $plainSize,
        'sha256'   => $sha256,
        'gz_size'  => (int)@filesize($gzPath),
        'gz_sha256' => (string)@hash_file('sha256', $gzPath),
    ];
}

/* ------------------------------------------------------------ Backup/Verify */

/** Rekursiv Medien-Dateien scannen (ohne .thumbs-Cache). */
function backup_scan_media_dir(string $root, string $prefix = ''): array
{
    $out = [];
    $items = @scandir($root);
    if (!is_array($items)) {
        return $out;
    }
    foreach ($items as $it) {
        if ($it === '.' || $it === '..' || $it === '.thumbs') {
            continue;
        }
        $path = $root . DIRECTORY_SEPARATOR . $it;
        $rel = ($prefix === '' ? '' : $prefix . '/') . $it;
        if (is_dir($path)) {
            if (is_link($path)) {
                continue;
            }
            $out = array_merge($out, backup_scan_media_dir($path, $rel));
        } elseif (is_file($path)) {
            $out[] = ['name' => $rel, 'path' => $path, 'size' => (int)filesize($path), 'sha256' => (string)hash_file('sha256', $path)];
        }
    }
    return $out;
}

function backup_collect_media(): array
{
    $dir = media_dir();
    $files = backup_scan_media_dir($dir);
    usort($files, static function ($a, $b) {
        return strcmp((string)$a['name'], (string)$b['name']);
    });
    return $files;
}

function backup_collect_config(): array
{
    $root = dirname(__DIR__);
    $candidates = ['config.php', 'config.db.php', '.htaccess', 'includes/websync_jwt.key'];
    $out = [];
    foreach ($candidates as $rel) {
        $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        if (is_file($path) && is_readable($path)) {
            $out[] = [
                'name'   => $rel,
                'entry'  => 'config/' . $rel,
                'path'   => $path,
                'size'   => (int)filesize($path),
                'sha256' => (string)hash_file('sha256', $path),
            ];
        }
    }
    return $out;
}

/** Backup erstellen (mit Lock). */
function backup_create(?PDO $pdo = null, string $source = 'manual', string $password = ''): array
{
    $pdo = $pdo ?: db();
    return backup_with_lock(static function (string $dir) use ($pdo, $source, $password): array {
        return backup_create_unlocked($pdo, $source, $dir, $password);
    });
}

function backup_create_unlocked(PDO $pdo, string $source, string $dir, string $password = ''): array
{
    @set_time_limit(0);
    $tmpDump = $dir . DIRECTORY_SEPARATOR . '.dump-' . bin2hex(random_bytes(6)) . '.sql.gz';
    $tmpZip  = $dir . DIRECTORY_SEPARATOR . '.part-' . bin2hex(random_bytes(6)) . '.zip';
    $tmpEnc  = null;
    $final   = null;
    try {
        $dump = backup_dump_database($pdo, $tmpDump);
        $media = backup_collect_media();
        $conf = backup_collect_config();

        $manifestMedia = [];
        foreach ($media as $m) {
            $manifestMedia[] = [
                'name'   => (string)$m['name'],
                'entry'  => 'assets/media/' . str_replace('\\', '/', (string)$m['name']),
                'size'   => (int)$m['size'],
                'sha256' => (string)$m['sha256'],
            ];
        }
        $manifestConf = [];
        foreach ($conf as $c) {
            $manifestConf[] = [
                'name'   => (string)$c['name'],
                'entry'  => (string)$c['entry'],
                'size'   => (int)$c['size'],
                'sha256' => (string)$c['sha256'],
            ];
        }
        $manifest = [
            'format'      => 1,
            'app'         => defined('SITE_NAME') ? SITE_NAME : 'Gramps Web',
            'created_at'  => date('c'),
            'source'      => $source,
            'db_name'     => (string)$pdo->query('SELECT DATABASE()')->fetchColumn(),
            'php_version' => PHP_VERSION,
            'table_count' => count($dump['tables']),
            'tables'      => $dump['tables'],
            'sql'         => [
                'entry'     => 'database.sql.gz',
                'size'      => (int)$dump['size'],
                'sha256'    => (string)$dump['sha256'],
                'gz_size'   => (int)$dump['gz_size'],
                'gz_sha256' => (string)$dump['gz_sha256'],
            ],
            'media_count' => count($manifestMedia),
            'media'       => $manifestMedia,
            'config'      => $manifestConf,
        ];
        $manifestJson = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($manifestJson === false) {
            throw new RuntimeException(L('backup.err_zip'));
        }

        $w = backup_zip_open($tmpZip);
        try {
            backup_zip_add_string($w, 'manifest.json', $manifestJson);
            backup_zip_add_file($w, 'database.sql.gz', $tmpDump);
            foreach ($conf as $c) {
                backup_zip_add_file($w, (string)$c['entry'], (string)$c['path']);
            }
            foreach ($media as $m) {
                backup_zip_add_file($w, 'assets/media/' . str_replace('\\', '/', (string)$m['name']), (string)$m['path']);
            }
        } catch (Throwable $e) {
            if (!empty($w['fh'])) {
                @fclose($w['fh']);
            }
            throw $e;
        }
        backup_zip_close($w);

        $encrypted = $password !== '';
        $name = backup_new_name($dir, $encrypted);
        $final = $dir . DIRECTORY_SEPARATOR . $name;
        if ($encrypted) {
            $tmpEnc = $dir . DIRECTORY_SEPARATOR . '.enc-' . bin2hex(random_bytes(6)) . '.gbak';
            backup_encrypt_file($tmpZip, $tmpEnc, $password);
            if (!@rename($tmpEnc, $final)) {
                throw new RuntimeException(L('backup.err_write'));
            }
            $tmpEnc = null;
            @unlink($tmpZip);
            $tmpZip = null;
        } else {
            if (!@rename($tmpZip, $final)) {
                throw new RuntimeException(L('backup.err_write'));
            }
            $tmpZip = null;
        }

        $size = (int)@filesize($final);
        $meta = [
            'format'     => 1,
            'file'       => $name,
            'created_at' => (string)$manifest['created_at'],
            'source'     => $source,
            'encrypted'  => $encrypted,
            'size'       => $size,
            'sha256'     => (string)@hash_file('sha256', $final),
            'summary'    => [
                'db_name'      => (string)$manifest['db_name'],
                'table_count'  => (int)$manifest['table_count'],
                'media_count'  => (int)$manifest['media_count'],
                'config_count' => count($manifestConf),
                'sql_size'     => (int)$dump['size'],
                'sql_gz_size'  => (int)$dump['gz_size'],
            ],
        ];
        backup_write_meta($final, $meta);

        $verify = backup_verify_archive($final, true, $password);
        $keep = backup_setting_int('backup_keep', 7, 1, 60);
        $removed = backup_rotate($keep, $dir);
        setting_set('backup_last_run', date('Y-m-d H:i:s'));
        setting_set('backup_last_source', $source);

        return [
            'ok'        => true,
            'file'      => $name,
            'size'      => $size,
            'source'    => $source,
            'encrypted' => $encrypted,
            'summary'   => $meta['summary'],
            'verify'    => $verify,
            'removed'   => $removed,
        ];
    } finally {
        if ($tmpDump !== null && is_file($tmpDump)) {
            @unlink($tmpDump);
        }
        if ($tmpZip !== null && is_file($tmpZip)) {
            @unlink($tmpZip);
        }
        if ($tmpEnc !== null && is_file($tmpEnc)) {
            @unlink($tmpEnc);
        }
    }
}

/** SQL-Dumpdatei (.sql.gz) streamend pruefen (chunkweise, ohne Zeilen-Schleife). */
function backup_scan_sql_gz(string $gzPath): array
{
    $gz = @gzopen($gzPath, 'rb');
    if ($gz === false) {
        throw new RuntimeException(L('backup.err_read', $gzPath));
    }
    $ctx = hash_init('sha256');
    $size = 0;
    $tables = [];
    $header = false;
    $complete = false;
    $process = static function (string $text) use (&$tables, &$header, &$complete): void {
        if (!$header && strpos($text, '-- Gramps-Web Backup') !== false
            && preg_match('/^-- Gramps-Web Backup/m', $text)) {
            $header = true;
        }
        if (!$complete && strpos($text, '-- Dump complete') !== false
            && preg_match('/^-- Dump complete/m', $text)) {
            $complete = true;
        }
        if (strpos($text, 'CREATE TABLE `') !== false
            && preg_match_all('/^CREATE TABLE `((?:[^`]|``)+)`/m', $text, $m)) {
            foreach ($m[1] as $name) {
                $tables[] = str_replace('``', '`', $name);
            }
        }
    };
    $carry = '';
    try {
        while (!gzeof($gz)) {
            $chunk = @gzread($gz, 1048576);
            if ($chunk === false) {
                throw new RuntimeException(L('backup.err_read', $gzPath));
            }
            if ($chunk === '') {
                break;
            }
            hash_update($ctx, $chunk);
            $size += strlen($chunk);
            $data = $carry . $chunk;
            $cut = strrpos($data, "\n");
            if ($cut === false) {
                $carry = $data;
                continue;
            }
            $ready = substr($data, 0, $cut);
            $carry = substr($data, $cut + 1);
            $process($ready);
        }
        if ($carry !== '') {
            $process(rtrim($carry, "\r"));
        }
    } finally {
        @gzclose($gz);
    }
    return [
        'tables'   => $tables,
        'header'   => $header,
        'complete' => $complete,
        'size'     => $size,
        'sha256'   => hash_final($ctx),
    ];
}

/**
 * Restore-Test: Archiv, Manifest, SQL-Dump (vollstaendig entpackt/gehasht und
 * auf Tabellen/Trailer geprueft), Konfiguration und Medien-Pruefsummen.
 * Veraendert die Datenbank nicht.
 */
function backup_verify_archive(string $nameOrPath, bool $writeMeta = true, string $password = ''): array
{
    @set_time_limit(0);
    $checkedAt = date('Y-m-d H:i:s');
    $result = [
        'ok'         => false,
        'checked_at' => $checkedAt,
        'errors'     => [],
        'tables'     => 0,
        'media'      => 0,
        'config'     => 0,
        'sql_bytes'  => 0,
        'encrypted'  => false,
    ];
    $originalPath = is_file($nameOrPath) ? $nameOrPath : backup_resolve_path($nameOrPath);
    if ($originalPath === null || !is_file($originalPath)) {
        $result['errors'][] = L('backup.err_not_found');
        return $result;
    }
    $path = $originalPath;
    $tmpDec = null;
    if (backup_file_is_encrypted($originalPath)) {
        $result['encrypted'] = true;
        if ($password === '') {
            $result['errors'][] = L('backup.err_password_required');
            return $result;
        }
        try {
            $tmpDec = backup_decrypt_to_temp($originalPath, $password);
            $path = $tmpDec;
        } catch (Throwable $e) {
            $result['errors'][] = $e->getMessage();
            if ($writeMeta) {
                backup_meta_store_verify($originalPath, $result);
            }
            return $result;
        }
    }
    $tmpSql = null;
    try {
        $entries = backup_zip_scan($path);
        if (!isset($entries['manifest.json'])) {
            throw new RuntimeException(L('backup.err_manifest'));
        }
        $manifestJson = backup_zip_read_entry($path, $entries['manifest.json'], 4 * 1048576);
        $manifest = json_decode($manifestJson, true);
        if (!is_array($manifest) || (int)($manifest['format'] ?? 0) !== 1) {
            throw new RuntimeException(L('backup.err_manifest'));
        }
        $sqlInfo = is_array($manifest['sql'] ?? null) ? $manifest['sql'] : [];
        $sqlEntry = (string)($sqlInfo['entry'] ?? 'database.sql.gz');
        if (!isset($entries[$sqlEntry])) {
            throw new RuntimeException(L('backup.err_sql_missing'));
        }
        $tmpSql = tempnam(sys_get_temp_dir(), 'gwverify');
        if ($tmpSql === false) {
            throw new RuntimeException(L('backup.err_write'));
        }
        backup_zip_extract_entry($path, $entries[$sqlEntry], $tmpSql);
        if ((int)@filesize($tmpSql) !== (int)($sqlInfo['gz_size'] ?? -1)) {
            throw new RuntimeException(L('backup.err_sql_size'));
        }
        if ((string)@hash_file('sha256', $tmpSql) !== (string)($sqlInfo['gz_sha256'] ?? '')) {
            throw new RuntimeException(L('backup.err_checksum'));
        }
        $scan = backup_scan_sql_gz($tmpSql);
        if (!$scan['header'] || !$scan['complete']) {
            throw new RuntimeException(L('backup.err_sql_incomplete'));
        }
        if ((int)$scan['size'] !== (int)($sqlInfo['size'] ?? -1)
            || (string)$scan['sha256'] !== (string)($sqlInfo['sha256'] ?? '')) {
            throw new RuntimeException(L('backup.err_checksum'));
        }
        $manifestTables = [];
        foreach ((array)($manifest['tables'] ?? []) as $t) {
            if (is_array($t) && isset($t['name'])) {
                $manifestTables[] = (string)$t['name'];
            } elseif (is_string($t)) {
                $manifestTables[] = $t;
            }
        }
        $dumpTables = $scan['tables'];
        sort($manifestTables);
        sort($dumpTables);
        if ($manifestTables !== $dumpTables || count($dumpTables) !== (int)($manifest['table_count'] ?? -1)) {
            throw new RuntimeException(L('backup.err_table_mismatch'));
        }
        $result['tables'] = count($dumpTables);
        $result['sql_bytes'] = (int)$scan['size'];

        foreach ((array)($manifest['config'] ?? []) as $c) {
            $entryName = (string)($c['entry'] ?? '');
            if ($entryName === '' || !isset($entries[$entryName])) {
                throw new RuntimeException(L('backup.err_missing_entry', $entryName));
            }
            if ((int)$entries[$entryName]['size'] !== (int)($c['size'] ?? -1)
                || backup_zip_hash_entry($path, $entries[$entryName]) !== (string)($c['sha256'] ?? '')) {
                throw new RuntimeException(L('backup.err_checksum'));
            }
            $result['config']++;
        }
        foreach ((array)($manifest['media'] ?? []) as $m) {
            $entryName = (string)($m['entry'] ?? '');
            if ($entryName === '' || !isset($entries[$entryName])) {
                throw new RuntimeException(L('backup.err_missing_entry', $entryName));
            }
            if ((int)$entries[$entryName]['size'] !== (int)($m['size'] ?? -1)
                || backup_zip_hash_entry($path, $entries[$entryName]) !== (string)($m['sha256'] ?? '')) {
                throw new RuntimeException(L('backup.err_checksum'));
            }
            $result['media']++;
        }
        if (count((array)($manifest['media'] ?? [])) !== (int)($manifest['media_count'] ?? -1)) {
            throw new RuntimeException(L('backup.err_checksum'));
        }
        $result['ok'] = true;
    } catch (Throwable $e) {
        $result['errors'][] = $e->getMessage();
    } finally {
        if ($tmpSql !== null && is_file($tmpSql)) {
            @unlink($tmpSql);
        }
        if ($tmpDec !== null && is_file($tmpDec)) {
            @unlink($tmpDec);
        }
    }
    if ($writeMeta) {
        backup_meta_store_verify($originalPath, $result);
    }
    return $result;
}

/** Ergebnis des Restore-Tests in die Sidecar-Metadaten schreiben. */
function backup_meta_store_verify(string $path, array $result): void
{
    $meta = backup_read_meta($path);
    if (!$meta) {
        $meta = ['format' => 1, 'file' => basename($path), 'created_at' => date('c', (int)@filemtime($path))];
    }
    $meta['verify'] = [
        'ok'         => !empty($result['ok']),
        'checked_at' => (string)($result['checked_at'] ?? date('Y-m-d H:i:s')),
        'errors'     => (array)($result['errors'] ?? []),
        'tables'     => (int)($result['tables'] ?? 0),
        'media'      => (int)($result['media'] ?? 0),
        'config'     => (int)($result['config'] ?? 0),
        'sql_bytes'  => (int)($result['sql_bytes'] ?? 0),
    ];
    backup_write_meta($path, $meta);
}

/* ------------------------------------------------------------ Housekeeping */

function housekeeping_ensure_schema(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `login_attempts_archive` (
            `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
            `ip` varchar(45) NOT NULL,
            `username` varchar(100) NOT NULL DEFAULT '',
            `attempted_at` datetime NOT NULL,
            `archived_at` datetime NOT NULL DEFAULT current_timestamp(),
            PRIMARY KEY (`id`),
            KEY `idx_la_archive_attempted` (`attempted_at`),
            KEY `idx_la_archive_archived` (`archived_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `changes_archive` (
            `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
            `object_type` varchar(50) NOT NULL,
            `object_id` int(10) unsigned NOT NULL,
            `label` varchar(255) NOT NULL DEFAULT '',
            `changed_by` varchar(100) NOT NULL DEFAULT 'System',
            `changed_at` datetime NOT NULL,
            `archived_at` datetime NOT NULL DEFAULT current_timestamp(),
            PRIMARY KEY (`id`),
            KEY `idx_changes_archive_changed` (`changed_at`),
            KEY `idx_changes_archive_archived` (`archived_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
    );
    require_once __DIR__ . '/import_jobs.php';
    import_jobs_ensure_schema($pdo);
    $pdo->exec('CREATE TABLE IF NOT EXISTS `import_jobs_archive` LIKE `import_jobs`');
    $cols = [];
    foreach ($pdo->query('SHOW COLUMNS FROM `import_jobs_archive`')->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $cols[(string)$c['Field']] = true;
    }
    if (!isset($cols['archived_at'])) {
        $pdo->exec('ALTER TABLE `import_jobs_archive` ADD COLUMN `archived_at` datetime NOT NULL DEFAULT current_timestamp()');
    }
}

/** Housekeeping ausfuehren (mit Lock). */
function housekeeping_run(?PDO $pdo = null, array $opts = []): array
{
    $pdo = $pdo ?: db();
    return backup_with_lock(static function (string $dir) use ($pdo, $opts): array {
        return housekeeping_run_unlocked($pdo, $opts);
    });
}

function housekeeping_run_unlocked(PDO $pdo, array $opts = []): array
{
    @set_time_limit(0);
    $now = date('Y-m-d H:i:s');
    $loginDays   = isset($opts['login_days']) ? (int)$opts['login_days'] : backup_setting_int('housekeeping_login_days', 30, 1, 3650);
    $jobsDays    = isset($opts['jobs_days']) ? (int)$opts['jobs_days'] : backup_setting_int('housekeeping_jobs_days', 90, 1, 3650);
    $changesDays = isset($opts['changes_days']) ? (int)$opts['changes_days'] : backup_setting_int('housekeeping_changes_days', 365, 1, 3650);
    $out = [
        'ok' => true, 'login_attempts' => 0, 'import_jobs' => 0, 'changes' => 0,
        'files_removed' => 0, 'errors' => [], 'ran_at' => $now,
    ];
    housekeeping_ensure_schema($pdo);

    // login_attempts
    try {
        $cutoff = date('Y-m-d H:i:s', time() - $loginDays * 86400);
        $pdo->beginTransaction();
        $st = $pdo->prepare('INSERT IGNORE INTO login_attempts_archive (id, ip, username, attempted_at, archived_at)
            SELECT id, ip, username, attempted_at, ? FROM login_attempts WHERE attempted_at < ?');
        $st->execute([$now, $cutoff]);
        $out['login_attempts'] = $st->rowCount();
        $st = $pdo->prepare('DELETE FROM login_attempts WHERE attempted_at < ?');
        $st->execute([$cutoff]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        $out['errors'][] = 'login_attempts: ' . $e->getMessage();
    }

    // changes
    try {
        $cutoff = date('Y-m-d H:i:s', time() - $changesDays * 86400);
        $pdo->beginTransaction();
        $st = $pdo->prepare('INSERT IGNORE INTO changes_archive (id, object_type, object_id, label, changed_by, changed_at, archived_at)
            SELECT id, object_type, object_id, label, changed_by, changed_at, ? FROM changes WHERE changed_at < ?');
        $st->execute([$now, $cutoff]);
        $out['changes'] = $st->rowCount();
        $st = $pdo->prepare('DELETE FROM changes WHERE changed_at < ?');
        $st->execute([$cutoff]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        $out['errors'][] = 'changes: ' . $e->getMessage();
    }

    // import_jobs (nur abgeschlossene/fehlgeschlagene alte Jobs)
    try {
        $cutoff = date('Y-m-d H:i:s', time() - $jobsDays * 86400);
        $where = "status IN ('done', 'failed') AND COALESCE(finished_at, created_at) < ?";
        $st = $pdo->prepare('SELECT id, path FROM import_jobs WHERE ' . $where);
        $st->execute([$cutoff]);
        $oldJobs = $st->fetchAll(PDO::FETCH_ASSOC);
        $cols = [];
        foreach ($pdo->query('SHOW COLUMNS FROM `import_jobs`')->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cols[] = (string)$c['Field'];
        }
        $colSql = implode(', ', array_map('backup_sql_ident', $cols));
        $pdo->beginTransaction();
        $st = $pdo->prepare('INSERT IGNORE INTO import_jobs_archive (' . $colSql . ', `archived_at`)
            SELECT ' . $colSql . ', ? FROM import_jobs WHERE ' . $where);
        $st->execute(array_merge([$now], [$cutoff]));
        $out['import_jobs'] = $st->rowCount();
        $st = $pdo->prepare('DELETE FROM import_jobs WHERE ' . $where);
        $st->execute([$cutoff]);
        $pdo->commit();

        if ($oldJobs) {
            require_once __DIR__ . '/import_jobs.php';
            $baseReal = realpath(import_jobs_dir());
            if ($baseReal !== false) {
                foreach ($oldJobs as $job) {
                    $p = trim((string)($job['path'] ?? ''));
                    if ($p === '') {
                        continue;
                    }
                    $rp = realpath($p);
                    if ($rp !== false && is_file($rp)
                        && strpos($rp, $baseReal . DIRECTORY_SEPARATOR) === 0) {
                        if (@unlink($rp)) {
                            $out['files_removed']++;
                        }
                    }
                }
            }
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        $out['errors'][] = 'import_jobs: ' . $e->getMessage();
    }

    // Verwaiste/alte WebSync-Handle-Zuordnungen bereinigen.
    $out['sync_handles'] = 0;
    try {
        $hs = sync_handles_cleanup($pdo);
        if (!empty($hs['ok']) || !empty($hs['removed'])) {
            $out['sync_handles'] = (int)($hs['removed'] ?? 0);
        }
        if (empty($hs['ok'])) {
            foreach ((array)($hs['errors'] ?? []) as $err) {
                $out['errors'][] = 'sync_handles: ' . $err;
            }
        }
    } catch (Throwable $e) {
        $out['errors'][] = 'sync_handles: ' . $e->getMessage();
    }

    // Wartung/Hygiene: Sessions, Import-Temp, abgeleitete Tabellen, DB-Statistiken.
    $out['sessions_removed'] = 0;
    $out['import_temp_removed'] = 0;
    $out['derived_orphans_removed'] = 0;
    $out['derived_issues'] = 0;
    $out['db_analyzed'] = 0;
    $out['db_optimized'] = 0;
    try {
        $sess = maintenance_cleanup_sessions();
        $out['sessions_removed'] = (int)($sess['removed'] ?? 0);
    } catch (Throwable $e) {
        // Session-Reinigung darf Housekeeping nicht abbrechen
    }
    try {
        $tmp = maintenance_cleanup_import_temp(null, 7 * 86400, $pdo);
        $out['import_temp_removed'] = (int)($tmp['removed'] ?? 0);
        foreach ((array)($tmp['errors'] ?? []) as $err) {
            $out['errors'][] = 'import_temp: ' . $err;
        }
    } catch (Throwable $e) {
        $out['errors'][] = 'import_temp: ' . $e->getMessage();
    }
    try {
        $prn = derived_tables_prune_orphans($pdo);
        $out['derived_orphans_removed'] = array_sum(array_map('intval', $prn));
        $aud = derived_tables_audit($pdo);
        $out['derived_issues'] = (int)($aud['issues'] ?? 0);
    } catch (Throwable $e) {
        $out['errors'][] = 'derived: ' . $e->getMessage();
    }
    try {
        $dbm = maintenance_db_maintenance($pdo, false, true);
        $out['db_analyzed'] = (int)($dbm['analyzed'] ?? 0);
        $out['db_optimized'] = (int)($dbm['optimized'] ?? 0);
        foreach ((array)($dbm['errors'] ?? []) as $err) {
            $out['errors'][] = 'db_maintenance: ' . $err;
        }
    } catch (Throwable $e) {
        $out['errors'][] = 'db_maintenance: ' . $e->getMessage();
    }
    try {
        app_cache_cleanup(86400);
    } catch (Throwable $e) {
        // Cache-Aufraeumen ist optional
    }

    $out['ok'] = $out['errors'] === [];
    setting_set('housekeeping_last_run', $now);
    setting_set('housekeeping_last_result', json_encode([
        'login_attempts' => $out['login_attempts'],
        'import_jobs' => $out['import_jobs'],
        'changes' => $out['changes'],
        'sync_handles' => $out['sync_handles'],
        'files_removed' => $out['files_removed'],
        'sessions_removed' => $out['sessions_removed'],
        'import_temp_removed' => $out['import_temp_removed'],
        'derived_orphans_removed' => $out['derived_orphans_removed'],
        'derived_issues' => $out['derived_issues'],
        'db_analyzed' => $out['db_analyzed'],
        'db_optimized' => $out['db_optimized'],
        'errors' => $out['errors'],
    ], JSON_UNESCAPED_UNICODE));
    return $out;
}

/* ------------------------------------------------------------ Automatik */

/** Kompletter naechtlicher Lauf: Backup + Restore-Test + Housekeeping (mit Lock). */
function backup_run_nightly(?PDO $pdo = null, string $source = 'auto'): array
{
    $pdo = $pdo ?: db();
    return backup_with_lock(static function (string $dir) use ($pdo, $source): array {
        $res = ['ok' => true, 'backup' => null, 'housekeeping' => null, 'errors' => []];
        try {
            $res['backup'] = backup_create_unlocked($pdo, $source, $dir);
            if (empty($res['backup']['ok'])) {
                $res['ok'] = false;
                $res['errors'][] = 'backup: ' . (string)($res['backup']['error'] ?? '?');
            } elseif (!empty($res['backup']['verify']['ok']) === false) {
                $res['ok'] = false;
                $res['errors'][] = 'restore-test: ' . implode('; ', (array)($res['backup']['verify']['errors'] ?? []));
            }
        } catch (Throwable $e) {
            $res['ok'] = false;
            $res['errors'][] = 'backup: ' . $e->getMessage();
        }
        try {
            $res['housekeeping'] = housekeeping_run_unlocked($pdo);
            if (empty($res['housekeeping']['ok'])) {
                $res['ok'] = false;
                foreach ((array)$res['housekeeping']['errors'] as $err) {
                    $res['errors'][] = 'housekeeping: ' . $err;
                }
            }
        } catch (Throwable $e) {
            $res['ok'] = false;
            $res['errors'][] = 'housekeeping: ' . $e->getMessage();
        }
        if ($res['ok']) {
            setting_set('maintenance_last_auto_run', date('Y-m-d H:i:s'));
            setting_set('maintenance_last_auto_error', '');
        } else {
            setting_set('maintenance_last_auto_error', implode('; ', $res['errors']));
            app_log('error', 'backup', 'Automatischer Backup-/Housekeeping-Lauf fehlgeschlagen: ' . implode('; ', $res['errors']));
            try {
                require_once __DIR__ . '/mail_lib.php';
                if (mail_config()['enabled']) {
                    mail_notify_admins($pdo, L('mail.backup_error_subject', SITE_NAME),
                        L('mail.backup_error_body', SITE_NAME, implode('; ', $res['errors'])), 'backup_error');
                    mail_process_queue($pdo, 5);
                }
            } catch (Throwable $e) {
                // Benachrichtigung darf den Lauf nicht weiter stoeren
            }
        }
        return $res;
    });
}

/**
 * Optionaler naechtlicher Lauf ohne Cron: einmal pro Kalendertag beim ersten
 * Admin-Aufruf. Ohne aktivierte Option passiert nichts.
 */
function backup_schedule_maybe(?PDO $pdo = null): ?array
{
    if (setting_get('maintenance_auto', '0') !== '1') {
        return null;
    }
    $today = date('Y-m-d');
    if (setting_get('maintenance_last_auto', '') === $today) {
        return null;
    }
    $pdo = $pdo ?: db();
    $res = backup_run_nightly($pdo, 'auto');
    setting_set('maintenance_last_auto', $today);
    if (!empty($res['locked'])) {
        return $res;
    }
    return $res;
}

/** Seiten-Helfer: Backup-Ordner samt .htaccess anlegen. */
function backup_ui_dir(): string
{
    try {
        return backup_ensure_dir();
    } catch (Throwable $e) {
        return backup_dir();
    }
}

/* ------------------------------------------------------------ Restore-Assistent */

/**
 * SQL-Dump (gzip) einspielen: Tabellen werden wie im Dump neu angelegt und
 * befuellt. Kommentare und String-Literale werden beim Trennen der Befehle
 * respektiert; FOREIGN_KEY_CHECKS wird am Ende wieder aktiviert.
 */
function backup_restore_sql_gz(PDO $pdo, string $gzPath): array
{
    @set_time_limit(0);
    $gz = @gzopen($gzPath, 'rb');
    if ($gz === false) {
        throw new RuntimeException(L('backup.err_read', $gzPath));
    }
    $statements = 0;
    $tables = 0;
    $exec = static function (string $stmt) use ($pdo, &$statements, &$tables): void {
        $sql = trim($stmt);
        if ($sql === '') {
            return;
        }
        try {
            $pdo->exec($sql);
        } catch (Throwable $e) {
            throw new RuntimeException(L('backup.err_restore_sql', $e->getMessage()));
        }
        $statements++;
        if (preg_match('/^CREATE\s+TABLE\b/i', $sql)) {
            $tables++;
        }
    };
    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        $stmt = '';
        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;
        $escapeNext = false;
        while (!gzeof($gz)) {
            $line = gzgets($gz, 262144);
            if ($line === false) {
                break;
            }
            $len = strlen($line);
            if (!$inSingle && !$inDouble && !$inBacktick && $stmt === '') {
                $trim = ltrim($line);
                if ($trim === '' || strncmp($trim, '--', 2) === 0 || strncmp($trim, '#', 1) === 0) {
                    continue;
                }
            }
            for ($i = 0; $i < $len; $i++) {
                $ch = $line[$i];
                if ($escapeNext) {
                    $stmt .= $ch;
                    $escapeNext = false;
                    continue;
                }
                if ($inSingle || $inDouble) {
                    $quote = $inSingle ? "'" : '"';
                    if ($ch === '\\') {
                        $stmt .= $ch;
                        $escapeNext = true;
                        continue;
                    }
                    if ($ch === $quote) {
                        if ($i + 1 < $len && $line[$i + 1] === $quote) {
                            $stmt .= $ch . $line[$i + 1];
                            $i++;
                            continue;
                        }
                        $inSingle = false;
                        $inDouble = false;
                        $stmt .= $ch;
                        continue;
                    }
                    $stmt .= $ch;
                    continue;
                }
                if ($inBacktick) {
                    if ($ch === '`') {
                        if ($i + 1 < $len && $line[$i + 1] === '`') {
                            $stmt .= '``';
                            $i++;
                            continue;
                        }
                        $inBacktick = false;
                    }
                    $stmt .= $ch;
                    continue;
                }
                if ($ch === '-' && $i + 2 < $len && $line[$i + 1] === '-'
                    && ($line[$i + 2] === ' ' || $line[$i + 2] === "\t" || $line[$i + 2] === "\r" || $line[$i + 2] === "\n")) {
                    break; // Kommentar bis Zeilenende
                }
                if ($ch === '#') {
                    break;
                }
                if ($ch === "'") {
                    $inSingle = true;
                    $stmt .= $ch;
                    continue;
                }
                if ($ch === '"') {
                    $inDouble = true;
                    $stmt .= $ch;
                    continue;
                }
                if ($ch === '`') {
                    $inBacktick = true;
                    $stmt .= $ch;
                    continue;
                }
                if ($ch === ';') {
                    $exec($stmt);
                    $stmt = '';
                    continue;
                }
                $stmt .= $ch;
            }
        }
        $exec($stmt);
    } finally {
        @gzclose($gz);
        try {
            $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        } catch (Throwable $e) {
            // ignorieren
        }
    }
    return ['statements' => $statements, 'tables' => $tables];
}

/**
 * Gefuehrter Restore: prueft das Archiv (inkl. Passwort bei .gbak) und stellt
 * ausgewaehlte Bestandteile wieder her.
 * $parts: Teilmenge aus ['database', 'media', 'config'].
 * Rueckgabe: ['ok'=>bool, 'errors'=>[], 'verify'=>[], 'database'=>[], 'media'=>int, 'config'=>int]
 */
function backup_restore_archive(string $nameOrPath, string $password = '', array $parts = ['database'], ?PDO $pdo = null): array
{
    @set_time_limit(0);
    $pdo = $pdo ?: db();
    $allowed = ['database', 'media', 'config'];
    $parts = array_values(array_intersect($allowed, array_map('strval', $parts)));
    $out = [
        'ok' => false, 'errors' => [], 'verify' => [],
        'database' => ['statements' => 0, 'tables' => 0],
        'media' => 0, 'config' => 0,
    ];
    if (!$parts) {
        $out['errors'][] = L('backup.err_restore_parts');
        return $out;
    }
    $original = is_file($nameOrPath) ? $nameOrPath : backup_resolve_path($nameOrPath);
    if ($original === null || !is_file($original)) {
        $out['errors'][] = L('backup.err_not_found');
        return $out;
    }
    $verify = backup_verify_archive($original, false, $password);
    $out['verify'] = $verify;
    if (empty($verify['ok'])) {
        $out['errors'] = array_merge($out['errors'], (array)($verify['errors'] ?? [L('backup.err_invalid')]));
        return $out;
    }
    $work = $original;
    $tmpDec = null;
    $tmpSql = null;
    try {
        if (backup_file_is_encrypted($original)) {
            $tmpDec = backup_decrypt_to_temp($original, $password);
            $work = $tmpDec;
        }
        $entries = backup_zip_scan($work);
        $manifest = json_decode(backup_zip_read_entry($work, $entries['manifest.json'], 4 * 1048576), true);
        if (!is_array($manifest)) {
            throw new RuntimeException(L('backup.err_manifest'));
        }
        if (in_array('database', $parts, true)) {
            $sqlInfo = is_array($manifest['sql'] ?? null) ? $manifest['sql'] : [];
            $sqlEntry = (string)($sqlInfo['entry'] ?? 'database.sql.gz');
            if (!isset($entries[$sqlEntry])) {
                throw new RuntimeException(L('backup.err_sql_missing'));
            }
            $tmpSql = tempnam(sys_get_temp_dir(), 'gwrestore');
            if ($tmpSql === false) {
                throw new RuntimeException(L('backup.err_write'));
            }
            backup_zip_extract_entry($work, $entries[$sqlEntry], $tmpSql);
            $run = backup_restore_sql_gz($pdo, $tmpSql);
            $out['database'] = $run;
        }
        if (in_array('media', $parts, true)) {
            $root = rtrim(media_dir(), '/\\');
            if (!is_dir($root) && !@mkdir($root, 0775, true) && !is_dir($root)) {
                throw new RuntimeException(L('backup.err_restore_media'));
            }
            foreach ((array)($manifest['media'] ?? []) as $m) {
                $entryName = (string)($m['entry'] ?? '');
                $prefix = 'assets/media/';
                if ($entryName === '' || strncmp($entryName, $prefix, strlen($prefix)) !== 0 || !isset($entries[$entryName])) {
                    continue;
                }
                $rel = str_replace('\\', '/', substr($entryName, strlen($prefix)));
                if ($rel === '' || strpos($rel, "\0") !== false || preg_match('#(^|/)\.\.(/|$)#', $rel)
                    || strpos($rel, '/') === 0) {
                    continue;
                }
                $target = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                $dir = dirname($target);
                if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                    continue;
                }
                $tmpFile = $target . '.restore-' . bin2hex(random_bytes(4));
                backup_zip_extract_entry($work, $entries[$entryName], $tmpFile);
                if (!@rename($tmpFile, $target)) {
                    @unlink($tmpFile);
                    throw new RuntimeException(L('backup.err_restore_media'));
                }
                $out['media']++;
            }
        }
        if (in_array('config', $parts, true)) {
            $siteRoot = dirname(__DIR__);
            $allowedConfig = ['config.php', 'config.db.php', '.htaccess', 'includes/websync_jwt.key'];
            foreach ((array)($manifest['config'] ?? []) as $c) {
                $entryName = (string)($c['entry'] ?? '');
                $prefix = 'config/';
                if ($entryName === '' || strncmp($entryName, $prefix, strlen($prefix)) !== 0 || !isset($entries[$entryName])) {
                    continue;
                }
                $rel = substr($entryName, strlen($prefix));
                if (!in_array($rel, $allowedConfig, true)) {
                    continue;
                }
                $target = $siteRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                $dir = dirname($target);
                if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                    continue;
                }
                $tmpFile = $target . '.restore-' . bin2hex(random_bytes(4));
                backup_zip_extract_entry($work, $entries[$entryName], $tmpFile);
                if (!@rename($tmpFile, $target)) {
                    @unlink($tmpFile);
                    throw new RuntimeException(L('backup.err_restore_config'));
                }
                $out['config']++;
            }
        }
        $out['ok'] = true;
        try {
            if (function_exists('app_cache_clear')) {
                app_cache_clear();
            }
        } catch (Throwable $e) {
            // Cache darf Restore nicht scheitern lassen
        }
    } catch (Throwable $e) {
        $out['errors'][] = $e->getMessage();
        $out['ok'] = false;
    } finally {
        if ($tmpSql !== null && is_file($tmpSql)) {
            @unlink($tmpSql);
        }
        if ($tmpDec !== null && is_file($tmpDec)) {
            @unlink($tmpDec);
        }
    }
    return $out;
}