<?php
/**
 * Optionaler Cron-Einstiegspunkt fuer das naechtliche Backup inkl.
 * Restore-Test und Housekeeping. Auf Shared Hosting ohne Cron uebernimmt
 * der erste Admin-Aufruf des Tages diesen Lauf (Option im Admin-Bereich).
 *
 * Cron-Beispiel (z. B. taeglich 03:00 Uhr):
 *   php /pfad/zur/website/backup_cron.php
 *
 * Ohne --force laeuft der Lauf nur, wenn die Option "Automatisch jede Nacht"
 * aktiviert ist und heute noch kein Lauf stattgefunden hat; --force ignoriert
 * beide Pruefungen.
 */
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/backup_lib.php';

$force = in_array('--force', $argv ?? [], true);
if (!$force) {
    if (setting_get('maintenance_auto', '0') !== '1') {
        echo "Automatische Backups sind deaktiviert.\n";
        exit(0);
    }
    if (setting_get('maintenance_last_auto', '') === date('Y-m-d')) {
        echo "Automatischer Lauf fuer heute bereits erledigt.\n";
        exit(0);
    }
}

$res = backup_run_nightly(db(), 'cron');
if (!empty($res['locked'])) {
    echo "Es laeuft bereits ein Backup-/Housekeeping-Lauf.\n";
    exit(0);
}
setting_set('maintenance_last_auto', date('Y-m-d'));

if (!empty($res['ok'])) {
    $b = $res['backup'] ?? [];
    $h = $res['housekeeping'] ?? [];
    echo 'Backup: ' . (string)($b['file'] ?? '-') . ' (' . monitoring_format_bytes((int)($b['size'] ?? 0)) . ")\n";
    echo 'Restore-Test: ' . (!empty($b['verify']['ok']) ? 'OK' : 'FEHLER') . "\n";
    echo 'Housekeeping: ' . (int)($h['login_attempts'] ?? 0) . ' login_attempts, '
        . (int)($h['import_jobs'] ?? 0) . ' import_jobs, ' . (int)($h['changes'] ?? 0) . " changes archiviert\n";
    try {
        require_once __DIR__ . '/includes/mail_lib.php';
        require_once __DIR__ . '/includes/tasks_lib.php';
        if (mail_config()['enabled']) {
            $q = mail_process_queue(db(), 20);
            echo 'Mail-Queue: ' . (int)$q['sent'] . ' gesendet, ' . (int)$q['failed'] . " fehlgeschlagen\n";
        }
        if (setting_get('task_reminders', '0') === '1') {
            $r = tasks_send_reminders(db(), 3);
            echo 'Aufgaben-Erinnerungen: ' . (int)$r . " eingereiht\n";
        }
    } catch (Throwable $e) {
        echo 'Hinweis: ' . $e->getMessage() . "\n";
    }
    exit(0);
}

echo "Fehler: " . implode('; ', (array)($res['errors'] ?? [$res['error'] ?? 'unbekannt'])) . "\n";
exit(1);
