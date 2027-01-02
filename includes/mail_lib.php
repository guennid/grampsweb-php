<?php
/**
 * E-Mail: SMTP-Konfiguration, Warteschlange mit Wiederholversuchen,
 * Benachrichtigungen (Passwort-Reset, Registrierung, Backup-Fehler, Aufgaben).
 */

function mail_config(): array
{
    return [
        'enabled'  => setting_get('mail_enabled', '0') === '1',
        'host'     => trim(setting_get('smtp_host', '')),
        'port'     => max(1, min(65535, (int)setting_get('smtp_port', '587'))),
        'user'     => trim(setting_get('smtp_user', '')),
        'pass'     => (string)setting_get('smtp_pass', ''),
        'secure'   => (string)setting_get('smtp_secure', 'tls'),
        'from'     => trim(setting_get('mail_from', '')),
        'from_name' => trim(setting_get('mail_from_name', SITE_NAME)),
    ];
}

function mail_ensure_schema(?PDO $pdo = null): void
{
    static $done = [];
    $pdo = $pdo ?: db();
    $key = spl_object_id($pdo);
    if (!empty($done[$key])) {
        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `mail_queue` (
            `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
            `to_email` varchar(255) NOT NULL,
            `subject` varchar(255) NOT NULL,
            `body` mediumtext NOT NULL,
            `kind` varchar(40) NOT NULL DEFAULT \'\',
            `status` varchar(20) NOT NULL DEFAULT \'queued\',
            `attempts` int(10) unsigned NOT NULL DEFAULT 0,
            `error` text NULL,
            `created_at` datetime NOT NULL DEFAULT current_timestamp(),
            `sent_at` datetime DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_mail_status` (`status`,`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
    );
    $done[$key] = true;
}

function mail_valid_email(string $email): bool
{
    return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

function mail_queue_add(PDO $pdo, string $to, string $subject, string $body, string $kind = ''): int
{
    $to = trim($to);
    if (!mail_valid_email($to)) {
        return 0;
    }
    mail_ensure_schema($pdo);
    $st = $pdo->prepare(
        'INSERT INTO mail_queue (to_email, subject, body, kind, status, attempts, created_at)
         VALUES (?, ?, ?, ?, \'queued\', 0, NOW())'
    );
    $st->execute([$to, mb_substr($subject, 0, 255), $body, mb_substr($kind, 0, 40)]);
    return (int)$pdo->lastInsertId();
}

function mail_smtp_read($fp): string
{
    $out = '';
    while (($line = fgets($fp, 1024)) !== false) {
        $out .= $line;
        if (strlen($line) >= 4 && $line[3] === ' ') {
            break;
        }
    }
    return $out;
}

function mail_smtp_cmd($fp, string $cmd, array $expect, string $label = ''): array
{
    fwrite($fp, $cmd . "\r\n");
    $resp = mail_smtp_read($fp);
    $code = (int)substr(ltrim($resp), 0, 3);
    if (!in_array($code, $expect, true)) {
        return [false, $label . ': ' . trim($resp)];
    }
    return [true, $resp];
}

/** E-Mail per SMTP senden. Rueckgabe ['ok'=>bool,'error'=>string]. */
function mail_smtp_send(array $cfg, string $to, string $subject, string $body): array
{
    if (empty($cfg['enabled'])) {
        return ['ok' => false, 'error' => L('mail.err_disabled')];
    }
    if (trim((string)$cfg['host']) === '' || trim((string)$cfg['from']) === '') {
        return ['ok' => false, 'error' => L('mail.err_config')];
    }
    if (!mail_valid_email($to) || !mail_valid_email((string)$cfg['from'])) {
        return ['ok' => false, 'error' => L('mail.err_address')];
    }
    $secure = strtolower((string)$cfg['secure']);
    $transport = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $cfg['host'] . ':' . (int)$cfg['port'];
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
    $errno = 0;
    $errstr = '';
    $fp = @stream_socket_client($transport, $errno, $errstr, 12, STREAM_CLIENT_CONNECT, $ctx);
    if ($fp === false) {
        return ['ok' => false, 'error' => L('mail.err_connect', (string)$errstr)];
    }
    stream_set_timeout($fp, 12);
    try {
        $resp = mail_smtp_read($fp);
        if ((int)substr(ltrim($resp), 0, 3) !== 220) {
            return ['ok' => false, 'error' => 'Greeting: ' . trim($resp)];
        }
        $helo = 'EHLO ' . (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
        [$ok, $msg] = mail_smtp_cmd($fp, $helo, [250], 'EHLO');
        if (!$ok) {
            [$ok, $msg] = mail_smtp_cmd($fp, 'HELO localhost', [250], 'HELO');
            if (!$ok) {
                return ['ok' => false, 'error' => $msg];
            }
        }
        if ($secure === 'tls') {
            [$ok, $msg] = mail_smtp_cmd($fp, 'STARTTLS', [220], 'STARTTLS');
            if (!$ok) {
                return ['ok' => false, 'error' => $msg];
            }
            if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                return ['ok' => false, 'error' => L('mail.err_tls')];
            }
            [$ok, $msg] = mail_smtp_cmd($fp, $helo, [250], 'EHLO');
            if (!$ok) {
                return ['ok' => false, 'error' => $msg];
            }
        }
        if ((string)$cfg['user'] !== '') {
            [$ok, $msg] = mail_smtp_cmd($fp, 'AUTH LOGIN', [334], 'AUTH');
            if (!$ok) {
                return ['ok' => false, 'error' => $msg];
            }
            [$ok, $msg] = mail_smtp_cmd($fp, base64_encode((string)$cfg['user']), [334], 'AUTH user');
            if (!$ok) {
                return ['ok' => false, 'error' => $msg];
            }
            [$ok, $msg] = mail_smtp_cmd($fp, base64_encode((string)$cfg['pass']), [235], 'AUTH pass');
            if (!$ok) {
                return ['ok' => false, 'error' => $msg];
            }
        }
        [$ok, $msg] = mail_smtp_cmd($fp, 'MAIL FROM:<' . $cfg['from'] . '>', [250], 'MAIL FROM');
        if (!$ok) {
            return ['ok' => false, 'error' => $msg];
        }
        [$ok, $msg] = mail_smtp_cmd($fp, 'RCPT TO:<' . $to . '>', [250, 251], 'RCPT TO');
        if (!$ok) {
            return ['ok' => false, 'error' => $msg];
        }
        [$ok, $msg] = mail_smtp_cmd($fp, 'DATA', [354], 'DATA');
        if (!$ok) {
            return ['ok' => false, 'error' => $msg];
        }
        $fromName = trim((string)($cfg['from_name'] ?? ''));
        $fromHeader = $fromName !== ''
            ? '=?UTF-8?B?' . base64_encode($fromName) . '?= <' . $cfg['from'] . '>'
            : '<' . $cfg['from'] . '>';
        $headers = [
            'Date: ' . date('r'),
            'From: ' . $fromHeader,
            'To: <' . $to . '>',
            'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            'Message-ID: <' . bin2hex(random_bytes(8)) . '@' . (string)($_SERVER['HTTP_HOST'] ?? 'localhost') . '>',
        ];
        $data = implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($body), 76, "\r\n");
        $lines = preg_split('/\r\n/', $data);
        $wire = '';
        foreach ($lines as $line) {
            $wire .= (strncmp((string)$line, '.', 1) === 0 ? '.' : '') . $line . "\r\n";
        }
        $wire .= ".\r\n";
        fwrite($fp, $wire);
        $resp = mail_smtp_read($fp);
        if ((int)substr(ltrim($resp), 0, 3) !== 250) {
            return ['ok' => false, 'error' => 'DATA: ' . trim($resp)];
        }
        @mail_smtp_cmd($fp, 'QUIT', [221], 'QUIT');
        return ['ok' => true, 'error' => ''];
    } finally {
        fclose($fp);
    }
}

function mail_process_queue(PDO $pdo, int $limit = 20): array
{
    mail_ensure_schema($pdo);
    $out = ['processed' => 0, 'sent' => 0, 'failed' => 0, 'queued' => 0, 'error' => ''];
    $cfg = mail_config();
    if (!$cfg['enabled']) {
        $out['error'] = L('mail.err_disabled');
        return $out;
    }
    $limit = max(1, min(100, $limit));
    $rows = $pdo->query(
        "SELECT * FROM mail_queue WHERE status = 'queued' AND attempts < 3 ORDER BY id LIMIT " . $limit
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $out['processed']++;
        $res = mail_smtp_send($cfg, (string)$row['to_email'], (string)$row['subject'], (string)$row['body']);
        if (!empty($res['ok'])) {
            $out['sent']++;
            $pdo->prepare("UPDATE mail_queue SET status = 'sent', attempts = attempts + 1, error = NULL, sent_at = NOW() WHERE id = ?")
                ->execute([(int)$row['id']]);
        } else {
            $attempts = (int)$row['attempts'] + 1;
            $status = $attempts >= 3 ? 'failed' : 'queued';
            if ($status === 'failed') {
                $out['failed']++;
            } else {
                $out['queued']++;
            }
            $pdo->prepare('UPDATE mail_queue SET status = ?, attempts = attempts + 1, error = ? WHERE id = ?')
                ->execute([$status, mb_substr((string)($res['error'] ?? '?'), 0, 1000), (int)$row['id']]);
        }
    }
    return $out;
}

function mail_notify_admins(PDO $pdo, string $subject, string $body, string $kind = 'admin'): int
{
    try {
        mail_ensure_schema($pdo);
        require_once __DIR__ . '/security_lib.php';
        security_ensure_schema($pdo);
        if (!mail_config()['enabled']) {
            return 0;
        }
        $rows = $pdo->query("SELECT email FROM users WHERE role = 'admin' AND email IS NOT NULL AND email <> ''")->fetchAll(PDO::FETCH_COLUMN);
        $n = 0;
        foreach (array_unique($rows) as $email) {
            if (mail_queue_add($pdo, (string)$email, $subject, $body, $kind) > 0) {
                $n++;
            }
        }
        return $n;
    } catch (Throwable $e) {
        return 0;
    }
}

function mail_send_password_reset(PDO $pdo, array $user, string $token): bool
{
    require_once __DIR__ . '/security_lib.php';
    security_ensure_schema($pdo);
    $email = trim((string)($user['email'] ?? ''));
    if ($email === '') {
        return false;
    }
    $base = rtrim(app_base_url(), '/');
    $link = $base . '/reset_password.php?uid=' . (int)$user['id'] . '&token=' . rawurlencode($token);
    $body = L('mail.reset_body', (string)($user['display_name'] ?? $user['username'] ?? ''), $link);
    return mail_queue_add($pdo, $email, L('mail.reset_subject'), $body, 'password_reset') > 0;
}

function mail_queue_list(PDO $pdo, int $limit = 50): array
{
    mail_ensure_schema($pdo);
    $limit = max(1, min(200, $limit));
    return $pdo->query('SELECT * FROM mail_queue ORDER BY id DESC LIMIT ' . $limit)->fetchAll(PDO::FETCH_ASSOC);
}
