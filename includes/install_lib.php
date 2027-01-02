<?php
/**
 * Gemeinsame Schema-Installation/Migration fuer den Installer (install.php)
 * und automatisierte Tests.
 *
 * Reihenfolge:
 *  1. sql/schema.sql (alle 55 Tabellen inkl. Archivtabellen, idempotent per CREATE TABLE IF NOT EXISTS)
 *  2. GrampsImporter::ensureSchema() (Laufzeit-Spalten/-Indizes, u. a. people.name_key)
 *  3. Modul-Ensure-Funktionen fuer DNA, WebSync, Freigaben, Papierkorb, Merge, Fehlerlog
 *  4. Schema-Verifikation (zentrale Tabellen + people.name_key samt Index)
 */
require_once __DIR__ . '/functions.php';

function install_apply_schema(PDO $pdo, string $schemaFile): void
{
    $sql = @file_get_contents($schemaFile);
    if ($sql === false) {
        throw new RuntimeException(L('install.schema_unreadable'));
    }
    // Einzelne Anweisungen ausfuehren (Kommentare/Leerzeilen entfernen)
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    if ($sql === null) {
        throw new RuntimeException(L('install.schema_unreadable'));
    }
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
        $pdo->exec($statement);
    }

    // Laufzeit-Schema ergaenzen (Quelle der Wahrheit fuer Spalten/Indizes)
    require_once __DIR__ . '/gramps_import.php';
    $installLog = [];
    (new GrampsImporter($pdo, false, $installLog))->ensureSchema();

    // Modul-Tabellen/Migrationen, die nicht in GrampsImporter::ensureSchema() liegen
    require_once __DIR__ . '/dna_lib.php';
    dna_ensure_schema($pdo);
    require_once __DIR__ . '/websync_api.php';
    ws_ensure_schema($pdo);
    share_ensure_schema($pdo);
    require_once __DIR__ . '/trash_lib.php';
    trash_ensure_schema($pdo);
    require_once __DIR__ . '/merge_lib.php';
    merge_ensure_schema($pdo);
    app_errors_ensure_schema($pdo);
    require_once __DIR__ . '/backup_lib.php';
    housekeeping_ensure_schema($pdo);
    require_once __DIR__ . '/security_lib.php';
    security_ensure_schema($pdo);
    require_once __DIR__ . '/mail_lib.php';
    mail_ensure_schema($pdo);
    require_once __DIR__ . '/tasks_lib.php';
    tasks_ensure_schema($pdo);
    require_once __DIR__ . '/ocr_lib.php';
    media_ensure_ocr_schema($pdo);

    // Verifikation: zentrale Tabellen inkl. der neueren Module muessen vorhanden sein
    $required = [
        'people', 'families', 'events', 'places', 'sources', 'citations',
        'repositories', 'notes', 'media', 'users', 'settings',
        'share_links', 'login_attempts', 'app_errors', 'merge_log', 'trash',
        'tasks', 'bookmarks', 'sync_handles', 'sync_tokens', 'sync_tasks',
        'sync_conflicts', 'dna_tests', 'dna_matches',
        'login_attempts_archive', 'import_jobs_archive', 'changes_archive',
        'dna_segments', 'user_sessions', 'login_history', 'password_resets', 'mail_queue',
    ];
    $placeholders = implode(',', array_fill(0, count($required), '?'));
    $st = $pdo->prepare(
        'SELECT COUNT(DISTINCT TABLE_NAME) FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (' . $placeholders . ')'
    );
    $st->execute($required);
    if ((int)$st->fetchColumn() !== count($required)) {
        throw new RuntimeException(L('install.schema_incomplete'));
    }
    $nkCol = $pdo->query("SHOW COLUMNS FROM people LIKE 'name_key'");
    $nkIdx = $pdo->query("SHOW INDEX FROM people WHERE Key_name = 'idx_people_name_key'");
    if ($nkCol === false || $nkCol->fetch() === false || $nkIdx === false || $nkIdx->fetch() === false) {
        throw new RuntimeException(L('install.schema_incomplete'));
    }
}
