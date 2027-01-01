<?php
/**
 * Gespeicherte Stammbaum-Ansichten (je Benutzer) und Hilfsfunktionen fuer
 * Zoom-/Positionseinstellungen der interaktiven Baum-Ansicht.
 */

require_once __DIR__ . '/functions.php';

/** Erzeugt die Tabelle fuer gespeicherte Baum-Ansichten bei Bedarf. */
function tree_view_ensure_schema(?PDO $pdo = null): void
{
    static $done = [];
    $pdo = $pdo ?: db();
    $key = spl_object_id($pdo);
    if (!empty($done[$key])) {
        return;
    }
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `tree_views` (
            `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
            `user_id` int(10) unsigned NOT NULL,
            `name` varchar(100) NOT NULL,
            `params` text NOT NULL,
            `created_at` datetime NOT NULL DEFAULT current_timestamp(),
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_tree_view_user_name` (`user_id`,`name`),
            KEY `idx_tree_view_user` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
    );
    $done[$key] = true;
}

/** Zoomfaktor auf einen sinnvollen Bereich begrenzen. */
function tree_view_clamp_zoom($value): ?float
{
    if ($value === null || $value === '' || !is_numeric($value)) {
        return null;
    }
    $z = (float)$value;
    if (!is_finite($z)) {
        return null;
    }
    return max(0.2, min(3.0, $z));
}

/** Weltkoordinate (Mittelpunkt des Ausschnitts) lesen und begrenzen. */
function tree_view_parse_coord($value): ?float
{
    if ($value === null || $value === '' || !is_numeric($value)) {
        return null;
    }
    $v = (float)$value;
    if (!is_finite($v) || $v < 0 || $v > 500000) {
        return null;
    }
    return $v;
}

/** Ansichtsparameter aus GET/POST bereinigen (Person, Typ, Generationen, Richtung). */
function tree_view_clean_params(array $src): array
{
    $id = max(0, (int)($src['id'] ?? 0));
    $view = (string)($src['view'] ?? '');
    if (!in_array($view, ['anc', 'desc', 'hour', 'rel', 'fan'], true)) {
        $view = 'anc';
    }
    $gen = (int)($src['gen'] ?? 4);
    $gen = $gen === 0 ? 0 : min(10, max(1, $gen));
    $dir = (($src['dir'] ?? '') === 'v') ? 'v' : 'h';
    return ['id' => $id, 'view' => $view, 'gen' => $gen, 'dir' => $dir];
}

/** Vollstaendige Parameter fuer gespeicherte Ansichten (inkl. Zoom/Position). */
function tree_view_build_params(array $src): array
{
    $p = tree_view_clean_params($src);
    $z = tree_view_clamp_zoom($src['zoom'] ?? null);
    if ($z !== null) {
        $p['zoom'] = round($z, 4);
    }
    $cx = tree_view_parse_coord($src['cx'] ?? null);
    if ($cx !== null) {
        $p['cx'] = round($cx, 2);
    }
    $cy = tree_view_parse_coord($src['cy'] ?? null);
    if ($cy !== null) {
        $p['cy'] = round($cy, 2);
    }
    return $p;
}

/** Query-String fuer eine gespeicherte Ansicht. */
function tree_view_query(array $params): string
{
    $p = tree_view_build_params($params);
    // id=0 nicht in die URL schreiben (Standard-Hauptperson verwenden)
    if ($p['id'] <= 0) {
        unset($p['id']);
    }
    return http_build_query($p);
}

/** Gespeicherte Ansichten eines Benutzers laden. */
function tree_views_list(PDO $pdo, int $userId): array
{
    $st = $pdo->prepare('SELECT id, name, params, created_at FROM tree_views WHERE user_id = ? ORDER BY name, id');
    $st->execute([$userId]);
    return $st->fetchAll();
}
