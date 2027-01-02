<?php
/**
 * Sicherheit: TOTP-Zwei-Faktor-Authentifizierung, Passwort-Reset-Tokens,
 * aktive Sitzungen und Login-Historie.
 */

function security_ensure_schema(?PDO $pdo = null): void
{
    static $done = [];
    $pdo = $pdo ?: db();
    $key = spl_object_id($pdo);
    if (!empty($done[$key])) {
        return;
    }
    $cols = [];
    try {
        foreach ($pdo->query('SHOW COLUMNS FROM users')->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cols[(string)$c['Field']] = true;
        }
    } catch (Throwable $e) {
        return;
    }
    $add = [
        'email'         => 'VARCHAR(255) DEFAULT NULL',
        'totp_secret'   => 'VARCHAR(64) DEFAULT NULL',
        'totp_enabled'  => 'TINYINT(1) NOT NULL DEFAULT 0',
        'totp_recovery' => 'TEXT NULL',
    ];
    foreach ($add as $col => $def) {
        if (!isset($cols[$col])) {
            try {
                $pdo->exec('ALTER TABLE users ADD COLUMN `' . $col . '` ' . $def);
            } catch (Throwable $e) {
                // Spalte existiert bereits / keine Rechte
            }
        }
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `user_sessions` (
            `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
            `token_hash` char(64) NOT NULL,
            `user_id` int(10) unsigned NOT NULL,
            `ip` varchar(45) NOT NULL DEFAULT \'\',
            `user_agent` varchar(255) NOT NULL DEFAULT \'\',
            `created_at` datetime NOT NULL DEFAULT current_timestamp(),
            `last_seen_at` datetime NOT NULL DEFAULT current_timestamp(),
            `expires_at` datetime NOT NULL,
            `revoked_at` datetime DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_session_token` (`token_hash`),
            KEY `idx_session_user` (`user_id`,`revoked_at`),
            KEY `idx_session_expires` (`expires_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `login_history` (
            `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
            `user_id` int(10) unsigned DEFAULT NULL,
            `username` varchar(100) NOT NULL DEFAULT \'\',
            `ip` varchar(45) NOT NULL DEFAULT \'\',
            `user_agent` varchar(255) NOT NULL DEFAULT \'\',
            `success` tinyint(1) NOT NULL DEFAULT 0,
            `created_at` datetime NOT NULL DEFAULT current_timestamp(),
            PRIMARY KEY (`id`),
            KEY `idx_login_user` (`user_id`,`created_at`),
            KEY `idx_login_time` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `password_resets` (
            `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
            `user_id` int(10) unsigned NOT NULL,
            `token_hash` char(64) NOT NULL,
            `expires_at` datetime NOT NULL,
            `used_at` datetime DEFAULT NULL,
            `created_at` datetime NOT NULL DEFAULT current_timestamp(),
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_reset_token` (`token_hash`),
            KEY `idx_reset_user` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
    );
    $done[$key] = true;
}

/* ------------------------------------------------------------ TOTP */

function security_base32_encode(string $data): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    $len = strlen($data);
    for ($i = 0; $i < $len; $i++) {
        $bits .= str_pad(decbin(ord($data[$i])), 8, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        $out .= $alphabet[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
    }
    return $out;
}

function security_base32_decode(string $b32): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $b32 = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $b32));
    $bits = '';
    $len = strlen($b32);
    for ($i = 0; $i < $len; $i++) {
        $pos = strpos($alphabet, $b32[$i]);
        if ($pos === false) {
            continue;
        }
        $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) {
            $out .= chr(bindec($byte));
        }
    }
    return $out;
}

function security_totp_secret(): string
{
    return security_base32_encode(random_bytes(20));
}

/** TOTP-Code (RFC 6238, SHA1, 30 s, 6 Ziffern). */
function security_totp_code(string $secret, ?int $timeSlice = null, int $digits = 6): string
{
    $timeSlice = $timeSlice ?? (int)floor(time() / 30);
    $key = security_base32_decode($secret);
    if ($key === '') {
        return '';
    }
    $counter = max(0, $timeSlice);
    // TOTP nutzt einen 8 Byte grossen, vorzeichenlosen Zaehler (Big Endian).
    $hash = hash_hmac('sha1', pack('N2', 0, $counter), $key, true);
    $offset = ord($hash[19]) & 0x0F;
    $value = ((ord($hash[$offset]) & 0x7F) << 24)
        | ((ord($hash[$offset + 1]) & 0xFF) << 16)
        | ((ord($hash[$offset + 2]) & 0xFF) << 8)
        | (ord($hash[$offset + 3]) & 0xFF);
    $mod = (int)pow(10, max(4, min(10, $digits)));
    return str_pad((string)($value % $mod), $digits, '0', STR_PAD_LEFT);
}

function security_totp_verify(string $secret, string $code, int $window = 1): bool
{
    $code = preg_replace('/\s+/', '', (string)$code);
    if (!preg_match('/^\d{6,8}$/', $code)) {
        return false;
    }
    $slice = (int)floor(time() / 30);
    for ($i = -$window; $i <= $window; $i++) {
        $expect = security_totp_code($secret, $slice + $i, strlen($code));
        if ($expect !== '' && hash_equals($expect, $code)) {
            return true;
        }
    }
    return false;
}

function security_totp_uri(string $username, string $secret, string $issuer = 'Gramps Web'): string
{
    $label = rawurlencode($issuer . ':' . $username);
    return 'otpauth://totp/' . $label . '?secret=' . rawurlencode($secret)
        . '&issuer=' . rawurlencode($issuer) . '&algorithm=SHA1&digits=6&period=30';
}

function security_recovery_codes_generate(): array
{
    $codes = [];
    for ($i = 0; $i < 8; $i++) {
        $raw = strtoupper(bin2hex(random_bytes(4)));
        $codes[] = substr($raw, 0, 4) . '-' . substr($raw, 4, 4);
    }
    return $codes;
}

function security_recovery_store(array $codes): string
{
    $hashes = [];
    foreach ($codes as $c) {
        $hashes[] = hash('sha256', strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$c)));
    }
    return (string)json_encode($hashes);
}

function security_recovery_consume(PDO $pdo, int $userId, string $code): bool
{
    security_ensure_schema($pdo);
    $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
    if ($code === '') {
        return false;
    }
    $st = $pdo->prepare('SELECT totp_recovery FROM users WHERE id = ?');
    $st->execute([$userId]);
    $raw = (string)$st->fetchColumn();
    $hashes = json_decode($raw, true);
    if (!is_array($hashes) || !$hashes) {
        return false;
    }
    $needle = hash('sha256', $code);
    $idx = array_search($needle, $hashes, true);
    if ($idx === false) {
        return false;
    }
    unset($hashes[$idx]);
    $pdo->prepare('UPDATE users SET totp_recovery = ? WHERE id = ?')
        ->execute([json_encode(array_values($hashes)), $userId]);
    return true;
}

/* ------------------------------------------------------------ Sitzungen/Login-Historie */

function security_session_start(PDO $pdo, int $userId, ?string $ip = null, ?string $ua = null): string
{
    security_ensure_schema($pdo);
    $token = bin2hex(random_bytes(32));
    $ip = $ip ?? (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $ua = mb_substr($ua ?? (string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    $pdo->prepare(
        'INSERT INTO user_sessions (token_hash, user_id, ip, user_agent, created_at, last_seen_at, expires_at)
         VALUES (?, ?, ?, ?, NOW(), NOW(), DATE_ADD(NOW(), INTERVAL 30 DAY))'
    )->execute([hash('sha256', $token), $userId, $ip, $ua]);
    return $token;
}

/** Aktive Sitzung pruefen (nur wenn eine Sitzungs-ID in der Session liegt). */
function security_session_valid(PDO $pdo, int $userId, string $token): bool
{
    if ($token === '') {
        return true;
    }
    try {
        security_ensure_schema($pdo);
        $hash = hash('sha256', $token);
        $st = $pdo->prepare(
            'SELECT id, last_seen_at FROM user_sessions
              WHERE token_hash = ? AND user_id = ? AND revoked_at IS NULL AND expires_at > NOW() LIMIT 1'
        );
        $st->execute([$hash, $userId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        if (strtotime((string)$row['last_seen_at']) < time() - 300) {
            $pdo->prepare('UPDATE user_sessions SET last_seen_at = NOW() WHERE id = ?')
                ->execute([(int)$row['id']]);
        }
        return true;
    } catch (Throwable $e) {
        return true; // im Zweifel nicht aussperren (alte Installationen)
    }
}

function security_session_revoke_token(PDO $pdo, string $token): void
{
    if ($token === '') {
        return;
    }
    try {
        $pdo->prepare('UPDATE user_sessions SET revoked_at = NOW() WHERE token_hash = ? AND revoked_at IS NULL')
            ->execute([hash('sha256', $token)]);
    } catch (Throwable $e) {
        // Tabelle fehlt in alten Installationen
    }
}

function security_user_sessions(PDO $pdo, int $userId): array
{
    security_ensure_schema($pdo);
    $st = $pdo->prepare(
        'SELECT * FROM user_sessions
          WHERE user_id = ? AND revoked_at IS NULL AND expires_at > NOW()
          ORDER BY last_seen_at DESC, id DESC'
    );
    $st->execute([$userId]);
    return $st->fetchAll();
}

function security_session_revoke_id(PDO $pdo, int $sessionId, int $userId): bool
{
    security_ensure_schema($pdo);
    $st = $pdo->prepare('UPDATE user_sessions SET revoked_at = NOW() WHERE id = ? AND user_id = ? AND revoked_at IS NULL');
    $st->execute([$sessionId, $userId]);
    return $st->rowCount() > 0;
}

function security_sessions_revoke_all(PDO $pdo, int $userId, string $keepToken = ''): int
{
    security_ensure_schema($pdo);
    if ($keepToken !== '') {
        $st = $pdo->prepare(
            'UPDATE user_sessions SET revoked_at = NOW()
              WHERE user_id = ? AND revoked_at IS NULL AND token_hash <> ?'
        );
        $st->execute([$userId, hash('sha256', $keepToken)]);
    } else {
        $st = $pdo->prepare('UPDATE user_sessions SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL');
        $st->execute([$userId]);
    }
    return $st->rowCount();
}

function security_record_login(?PDO $pdo, ?int $userId, string $username, bool $success): void
{
    try {
        $pdo = $pdo ?: db();
        security_ensure_schema($pdo);
        $pdo->prepare(
            'INSERT INTO login_history (user_id, username, ip, user_agent, success, created_at)
             VALUES (?, ?, ?, ?, ?, NOW())'
        )->execute([
            $userId,
            mb_substr($username, 0, 100),
            (string)($_SERVER['REMOTE_ADDR'] ?? ''),
            mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
            $success ? 1 : 0,
        ]);
    } catch (Throwable $e) {
        // Historie darf Login nicht blockieren
    }
}

function security_login_history(PDO $pdo, ?int $userId = null, int $limit = 30): array
{
    security_ensure_schema($pdo);
    $limit = max(1, min(200, $limit));
    if ($userId !== null) {
        $st = $pdo->prepare('SELECT * FROM login_history WHERE user_id = ? ORDER BY id DESC LIMIT ' . $limit);
        $st->execute([$userId]);
    } else {
        $st = $pdo->query('SELECT * FROM login_history ORDER BY id DESC LIMIT ' . $limit);
    }
    return $st->fetchAll();
}

/* ------------------------------------------------------------ Passwort-Reset */

function password_reset_create(PDO $pdo, int $userId): string
{
    security_ensure_schema($pdo);
    $token = bin2hex(random_bytes(32));
    $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')
        ->execute([$userId]);
    $pdo->prepare(
        'INSERT INTO password_resets (user_id, token_hash, expires_at, created_at)
         VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR), NOW())'
    )->execute([$userId, hash('sha256', $token)]);
    return $token;
}

function password_reset_find(PDO $pdo, int $userId, string $token): ?array
{
    security_ensure_schema($pdo);
    if ($userId <= 0 || strlen($token) < 32) {
        return null;
    }
    $st = $pdo->prepare(
        'SELECT * FROM password_resets
          WHERE user_id = ? AND token_hash = ? AND used_at IS NULL AND expires_at > NOW() LIMIT 1'
    );
    $st->execute([$userId, hash('sha256', $token)]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function password_reset_consume(PDO $pdo, int $userId, string $token, string $passwordHash): bool
{
    $row = password_reset_find($pdo, $userId, $token);
    if (!$row) {
        return false;
    }
    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }
    try {
        $st = $pdo->prepare(
            'UPDATE password_resets SET used_at = NOW() WHERE id = ? AND used_at IS NULL'
        );
        $st->execute([(int)$row['id']]);
        if ($st->rowCount() !== 1) {
            if ($ownTx) {
                $pdo->rollBack();
            }
            return false;
        }
        $pdo->prepare(
            'UPDATE users SET password_hash = ?, must_change_password = 0, password_changed_at = NOW() WHERE id = ?'
        )->execute([$passwordHash, $userId]);
        $pdo->prepare(
            'UPDATE user_sessions SET revoked_at = NOW() WHERE user_id = ? AND revoked_at IS NULL'
        )->execute([$userId]);
        if ($ownTx) {
            $pdo->commit();
        }
        return true;
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
