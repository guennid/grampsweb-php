<?php
/**
 * Einstiegspunkt fuer oeffentliche Lese-Links (share_links).
 * Prueft Token, Ablauf und Widerruf, setzt ein HttpOnly-Cookie und leitet
 * in die schreibgeschuetzte, DSGVO-eingeschraenkte Ansicht weiter.
 *
 * Aufruf: share.php?t=<token>
 */
require_once __DIR__ . '/includes/functions.php';
start_session();

function share_error_page(string $title, string $text, int $status): void
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    $css = 'assets/css/style.css?v=' . (is_file(__DIR__ . '/assets/css/style.css') ? filemtime(__DIR__ . '/assets/css/style.css') : '1');
    echo '<!DOCTYPE html><html lang="' . e(current_lang()) . '"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<title>' . e($title) . ' &middot; ' . e(SITE_NAME) . '</title>'
       . '<link rel="stylesheet" href="' . e($css) . '"></head><body>'
       . '<main class="content u-max-width-640px u-margin-40px-auto">'
       . '<div class="card privacy-notice">'
       . '<h2 class="u-margin-top-0">&#128274; ' . e($title) . '</h2>'
       . '<p class="u-color-text-dim">' . e($text) . '</p>'
       . '<p class="u-margin-bottom-0"><a class="btn btn-outline" href="login.php">' . e(L('common.login')) . '</a></p>'
       . '</div></main></body></html>';
    exit;
}

$token = (string)($_GET['t'] ?? '');
if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
    share_error_page(L('privacy.share_invalid_title'), L('privacy.share_invalid_text'), 404);
}

$row = null;
try {
    share_ensure_schema();
    $st = db()->prepare('SELECT * FROM share_links WHERE token_hash = ? LIMIT 1');
    $st->execute([share_token_hash($token)]);
    $row = $st->fetch() ?: null;
} catch (Throwable $ex) {
    $row = null;
}
if (!$row || !empty($row['revoked_at'])) {
    share_error_page(L('privacy.share_invalid_title'), L('privacy.share_invalid_text'), 403);
}
$expTs = strtotime((string)$row['expires_at']);
if ($expTs === false || $expTs <= time()) {
    share_cookie_clear();
    share_error_page(L('privacy.share_expired_title'), L('privacy.share_expired_text'), 410);
}

// Cookie laeuft spaetestens mit Ablauf des Links (und max. 30 Tage) ab.
setcookie('gramps_share', $token, [
    'expires'  => min($expTs, time() + 30 * 86400),
    'path'     => '/',
    'secure'   => is_https_request(),
    'httponly' => true,
    'samesite' => 'Lax',
]);
try {
    db()->prepare('UPDATE share_links SET last_used_at = NOW() WHERE id = ?')->execute([(int)$row['id']]);
} catch (Throwable $ex) {
    // unkritisch
}
header('Location: index.php');
exit;
