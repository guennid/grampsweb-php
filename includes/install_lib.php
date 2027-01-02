<?php
/**
 * Gemeinsame Schema-Installation/Migration fuer den Installer (install.php)
 * und automatisierte Tests.
 *
 * Reihenfolge:
 *  1. sql/schema.sql (55 Basistabellen inkl. Archiv- und Modulspalten, idempotent per CREATE TABLE IF NOT EXISTS)
 *  2. GrampsImporter::ensureSchema() (Laufzeit-Spalten/-Indizes, u. a. people.name_key)
 *  3. Modul-Ensure-Funktionen fuer DNA inkl. Segmente, WebSync, Freigaben,
 *     Papierkorb, Merge, Fehlerlog, Housekeeping/Archive, Sicherheit/2FA,
 *     E-Mail-Warteschlange, Aufgaben und Medien-OCR (zusammen 60 Tabellen)
 *  4. Schema-Verifikation (zentrale Tabellen, neue Spalten + people.name_key samt Index)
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
    // Neue Spalten der Erweiterungen (2FA/Mail, Aufgaben, OCR) verifizieren
    $requiredColumns = [
        'users' => ['email', 'totp_secret', 'totp_enabled', 'totp_recovery'],
        'tasks' => ['priority', 'reminder_sent_at'],
        'media' => ['ocr_text', 'ocr_status', 'ocr_updated_at', 'ocr_error'],
        'dna_matches' => ['shared_with', 'leeds_group', 'leeds_manual'],
    ];
    foreach ($requiredColumns as $table => $cols) {
        $existing = [];
        $colSt = $pdo->query('SHOW COLUMNS FROM `' . $table . '`');
        if ($colSt !== false) {
            foreach ($colSt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $existing[(string)$row['Field']] = true;
            }
        }
        foreach ($cols as $col) {
            if (!isset($existing[$col])) {
                throw new RuntimeException(L('install.schema_incomplete'));
            }
        }
    }
    // FULLTEXT-Indizes der Suche verifizieren (Migration via ensureSchema/OCR)
    $requiredFulltext = [
        'notes' => 'ft_notes_search',
        'citations' => 'ft_citations_search',
        'sources' => 'ft_sources_search',
        'places' => 'ft_places_search',
        'place_alt_names' => 'ft_place_alt_names_name',
        'media' => 'ft_media_search',
    ];
    $ftSt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.STATISTICS
          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?'
    );
    foreach ($requiredFulltext as $table => $index) {
        $ftSt->execute([$table, $index]);
        if ((int)$ftSt->fetchColumn() === 0) {
            throw new RuntimeException(L('install.schema_incomplete'));
        }
    }
}
