<?php
/**
 * Einfacher, shared-hosting-tauglicher Cache (APCu falls verfuegbar, sonst
 * Dateicache im geschuetzten Cache-Ordner). Cache-Schluessel werden pro
 * Datenbank getrennt; app_cache_clear() leert alles und erhoeht die
 * Datenrevision (u. a. fuer ETags von WebSync-Exporten).
 */

function app_cache_dir(): string
{
    static $dir = null;
    if ($dir !== null) {
        return $dir;
    }
    $env = getenv('GRAMPS_CACHE_DIR');
    if ($env !== false && trim((string)$env) !== '') {
        $base = rtrim((string)$env, '/\\');
    } elseif (defined('APP_CACHE_DIR') && APP_CACHE_DIR !== '') {
        $base = rtrim((string)APP_CACHE_DIR, '/\\');
    } else {
        $base = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'grampsweb-cache';
    }
    if (!is_dir($base)) {
        @mkdir($base, 0775, true);
    }
    if (is_dir($base) && is_writable($base)) {
        $ht = $base . DIRECTORY_SEPARATOR . '.htaccess';
        if (!is_file($ht)) {
            @file_put_contents(
                $ht,
                "# Kein direkter Web-Zugriff auf den Cache\n"
                . "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n"
            );
        }
        return $dir = $base;
    }
    $fallback = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'grampsweb-cache';
    if (!is_dir($fallback)) {
        @mkdir($fallback, 0775, true);
    }
    return $dir = $fallback;
}

function app_cache_apcu_enabled(): bool
{
    return function_exists('apcu_fetch') && function_exists('apcu_store')
        && function_exists('apcu_delete') && (bool)ini_get('apc.enabled');
}

function app_cache_mem_key(string $key): string
{
    $db = defined('DB_NAME') ? (string)DB_NAME : 'db';
    return 'grampsweb:' . $db . ':' . $key;
}

function app_cache_file(string $key): string
{
    $db = defined('DB_NAME') ? (string)DB_NAME : 'db';
    return app_cache_dir() . DIRECTORY_SEPARATOR . md5($db . '|' . $key) . '.cache';
}

/**
 * Cache-Wert lesen. $found gibt an, ob ein gueltiger Eintrag existierte.
 */
function app_cache_get(string $key, ?bool &$found = null)
{
    if (!isset($GLOBALS['_app_cache_memo']) || !is_array($GLOBALS['_app_cache_memo'])) {
        $GLOBALS['_app_cache_memo'] = [];
    }
    $memo = &$GLOBALS['_app_cache_memo'];
    $found = false;
    if (array_key_exists($key, $memo)) {
        $found = true;
        return $memo[$key];
    }
    if (app_cache_apcu_enabled()) {
        $ok = false;
        $val = apcu_fetch(app_cache_mem_key($key), $ok);
        if ($ok) {
            $memo[$key] = $val;
            $found = true;
            return $val;
        }
    }
    $file = app_cache_file($key);
    if (!is_file($file)) {
        return null;
    }
    $raw = @file_get_contents($file);
    if ($raw === false || $raw === '') {
        return null;
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || !array_key_exists('v', $data)) {
        @unlink($file);
        return null;
    }
    if ((int)($data['e'] ?? 0) > 0 && (int)$data['e'] < time()) {
        @unlink($file);
        return null;
    }
    $memo[$key] = $data['v'];
    $found = true;
    return $data['v'];
}

function app_cache_set(string $key, $value, int $ttl = 300): void
{
    if (!isset($GLOBALS['_app_cache_memo']) || !is_array($GLOBALS['_app_cache_memo'])) {
        $GLOBALS['_app_cache_memo'] = [];
    }
    $ttl = max(1, $ttl);
    $GLOBALS['_app_cache_memo'][$key] = $value;
    if (app_cache_apcu_enabled()) {
        @apcu_store(app_cache_mem_key($key), $value, $ttl);
    }
    $file = app_cache_file($key);
    $json = json_encode(['e' => time() + $ttl, 'v' => $value], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return;
    }
    $tmp = $file . '.tmp' . getmypid() . '_' . bin2hex(random_bytes(3));
    if (@file_put_contents($tmp, $json, LOCK_EX) !== false) {
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
        }
    }
}

/** Wert aus dem Cache holen oder per Callback erzeugen und ablegen. */
function app_cache_remember(string $key, int $ttl, callable $producer)
{
    $found = false;
    $val = app_cache_get($key, $found);
    if ($found) {
        return $val;
    }
    $val = $producer();
    app_cache_set($key, $val, $ttl);
    return $val;
}

/** Datenrevision (aendert sich bei app_cache_clear) fuer ETags/Exporte. */
function app_data_revision(bool $bump = false): string
{
    $file = app_cache_dir() . DIRECTORY_SEPARATOR . 'revision.txt';
    if ($bump || !is_file($file)) {
        $rev = date('YmdHis') . '-' . bin2hex(random_bytes(4));
        @file_put_contents($file, $rev, LOCK_EX);
        return $rev;
    }
    $rev = trim((string)@file_get_contents($file));
    if ($rev === '') {
        return app_data_revision(true);
    }
    return $rev;
}

/**
 * Cache leeren und Datenrevision erhoehen (nach CRUD/Import/Merge/Trash/Sync).
 */
function app_cache_clear(): void
{
    $GLOBALS['_app_cache_memo'] = [];
    if (app_cache_apcu_enabled()) {
        if (function_exists('apcu_clear_cache')) {
            @apcu_clear_cache();
        }
    }
    $dir = app_cache_dir();
    $items = @scandir($dir);
    if (is_array($items)) {
        foreach ($items as $it) {
            if ($it === '.' || $it === '..' || $it === '.htaccess' || $it === 'revision.txt') {
                continue;
            }
            $p = $dir . DIRECTORY_SEPARATOR . $it;
            if (is_file($p)) {
                @unlink($p);
            }
        }
    }
    app_data_revision(true);
    $GLOBALS['_app_cache_memo'] = [];
}

/** Alte Cache-Dateien (z. B. Exporte) nach Alter entfernen; .htaccess/revision bleiben. */
function app_cache_cleanup(int $maxAgeSeconds = 86400): int
{
    $dir = app_cache_dir();
    $removed = 0;
    $cutoff = time() - max(60, $maxAgeSeconds);
    $items = @scandir($dir);
    if (!is_array($items)) {
        return 0;
    }
    foreach ($items as $it) {
        if ($it === '.' || $it === '..' || $it === '.htaccess' || $it === 'revision.txt') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $it;
        if (is_file($p) && (int)@filemtime($p) < $cutoff) {
            if (@unlink($p)) {
                $removed++;
            }
        }
    }
    return $removed;
}
