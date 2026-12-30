<?php
/**
 * Gramps-Import: liest eine Gramps-Exportdatei (.gramps/.gpkg/.xml)
 * und uebernimmt alle Daten in die Datenbank. Nur fuer Admins.
 */
require_once __DIR__ . '/includes/functions.php';
require_login();
require_once __DIR__ . '/includes/import_jobs.php';

$user = current_user();
if (($user['role'] ?? '') !== 'admin') {
    http_response_code(403);
    die(e(L('import.no_access')));
}

// --- CSRF-Schutz ------------------------------------------------------
start_session();
if (empty($_SESSION['csrf_import'])) {
    $_SESSION['csrf_import'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['csrf_import'];

// Gewaehlter Job (?job=ID) fuer die Statusansicht; ohne Angabe wird ein
// laufender/wartender Import automatisch angezeigt, damit der aktuelle
// Status auch nach Verlassen und Zurueckkehren auf die Seite sichtbar ist.
$job = null;
import_jobs_ensure_schema(db());
$active = import_jobs_active(db());
if (isset($_GET['job'])) {
    $st = db()->prepare('SELECT * FROM import_jobs WHERE id = ?');
    $st->execute([(int)$_GET['job']]);
    $job = $st->fetch() ?: null;
} elseif ($active) {
    $st = db()->prepare('SELECT * FROM import_jobs WHERE id = ?');
    $st->execute([(int)$active['id']]);
    $job = $st->fetch() ?: null;
}

$error   = null;
$replace = false;
$wipe    = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Verworfenen POST erkennen: Liegt die Datei ueber post_max_size, verwirft
    // PHP den gesamten Request-Body, dann wäre die CSRF-Meldung irrefuehrend.
    if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $error = L('import.post_too_big', (string)ini_get('upload_max_filesize'), (string)ini_get('post_max_size'));
    } elseif (!hash_equals($csrf, $_POST['csrf'] ?? '')) {
        $error = L('import.csrf_error');
    } elseif (empty($_FILES['file']['name']) || (int)$_FILES['file']['error'] === UPLOAD_ERR_NO_FILE) {
        $error = L('import.no_file');
    } elseif ((int)$_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        $error = L('import.upload_error', (string)(int)$_FILES['file']['error']);
    } else {
        $replace = !empty($_POST['replace']);
        $wipe    = !empty($_POST['wipe']);

        // Nur erlaubte Endungen zulassen
        $ext = strtolower(pathinfo($_FILES['file']['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['gramps', 'gpkg', 'xml', 'gz', 'ged'], true)) {
            $error = L('import.bad_ext', $ext);
        } elseif ((int)$_FILES['file']['size'] > max_import_bytes()) {
            $error = L('import.too_big', (string)max_import_mb());
        } else {
            // Import als Hintergrund-Job: Datei verschieben, Job anlegen,
            // Worker starten. Der Request endet sofort, die Webseite bleibt
            // waehrend des (ggf. grossen) Imports erreichbar.
            import_jobs_ensure_schema(db());
            if (import_jobs_active(db())) {
                $error = L('import.job_running');
            } else {
                $base   = preg_replace('/[^A-Za-z0-9_.-]/', '_', (string)$_FILES['file']['name']);
                $target = import_jobs_dir() . DIRECTORY_SEPARATOR . bin2hex(random_bytes(6)) . '_' . $base;
                if (!move_uploaded_file($_FILES['file']['tmp_name'], $target)) {
                    $error = L('import.upload_error', (string)0);
                } else {
                    $st = db()->prepare(
                        'INSERT INTO import_jobs (user_id, filename, path, replace_flag, wipe_flag, status, created_at)
                         VALUES (?, ?, ?, ?, ?, \'queued\', NOW())'
                    );
                    $st->execute([
                        (int)$user['id'],
                        (string)$_FILES['file']['name'],
                        $target,
                        $replace ? 1 : 0,
                        $wipe ? 1 : 0,
                    ]);
                    $jobId   = (int)db()->lastInsertId();
                    $spawned = import_worker_spawn($jobId);
                    unset($_SESSION['csrf_import']);
                    $_SESSION['csrf_import'] = bin2hex(random_bytes(16));
                    header('Location: import.php?job=' . $jobId . ($spawned ? '' : '&stuck=1'));
                    exit;
                }
            }
        }
    }
}

$page_title = L('import.title');
$active     = 'importexport';
include __DIR__ . '/includes/header.php';
?>

<div class="card">
    <h3><?= e(L('import.heading')) ?></h3>
    <p style="margin:0;color:var(--text-dim)">
        <?= L('import.help') ?>
    </p>
</div>

<?php if ($error !== null): ?>
    <div class="card" style="border-left:4px solid #d33">
        <strong><?= e(L('import.error_label')) ?></strong> <?= e($error) ?>
    </div>
<?php endif; ?>

<?php include __DIR__ . '/includes/import_job_card.php'; ?>

<?php if ($active === null): ?>
<div class="card">
    <?php include __DIR__ . '/includes/import_form.php'; ?>
</div>

<div class="card">
    <h3><?= e(L('import.hints')) ?></h3>
    <ul style="margin:0;padding-left:18px;color:var(--text-dim);font-size:13px">
        <li><?= e(L('import.hint1')) ?></li>
        <li><?= e(L('import.hint2')) ?></li>
        <li><?= L('import.hint3') ?></li>
        <li><?= L('import.hint4') ?></li>
        <li><?= L('import.hint5') ?></li>
        <li><?= L('import.hint6') ?></li>
    </ul>
</div>

<?php
$recent = db()->query('SELECT id, filename, status, processed, created_at FROM import_jobs ORDER BY id DESC LIMIT 10')->fetchAll();
?>
<?php if ($recent): ?>
<div class="card">
    <h3><?= e(L('import.recent')) ?></h3>
    <table class="stats">
        <?php foreach ($recent as $r): ?>
            <tr>
                <td><a href="import.php?job=<?= (int)$r['id'] ?>"><?= e($r['filename']) ?></a></td>
                <td><?= e(L('import.status.' . (string)$r['status'])) ?></td>
                <td class="num"><?= number_format((int)$r['processed'], 0, ',', '.') ?></td>
                <td><?= e($r['created_at']) ?></td>
            </tr>
        <?php endforeach; ?>
    </table>
</div>
<?php endif; ?>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>