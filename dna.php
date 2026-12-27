<?php
/**
 * DNA wie in Gramps Web: DNA-Tests (Kits) pro Person mit Anbieter,
 * Testtyp und Trefferliste (Matches mit gemeinsamen cM-Werten).
 * Ansehen fuer alle angemeldeten Benutzer, Verwalten nur fuer
 * Redakteure (admin/editor).
 */
require_once __DIR__ . '/includes/functions.php';
require_login();

// ---------- Tabellen sicherstellen ----------
db()->exec(
    'CREATE TABLE IF NOT EXISTS dna_tests (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        gramps_id VARCHAR(20) NOT NULL UNIQUE,
        person_id INT UNSIGNED NOT NULL,
        provider VARCHAR(60) NOT NULL,
        test_type VARCHAR(20) NOT NULL DEFAULT "autosomal",
        kit VARCHAR(50) NULL,
        test_date DATE NULL,
        notes TEXT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_dna_person (person_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
);
db()->exec(
    'CREATE TABLE IF NOT EXISTS dna_matches (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        test_id INT UNSIGNED NOT NULL,
        match_person_id INT UNSIGNED NOT NULL,
        cm DECIMAL(7,2) NOT NULL DEFAULT 0,
        segments SMALLINT UNSIGNED NULL,
        note VARCHAR(255) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_dna_match_test (test_id),
        KEY idx_dna_match_person (match_person_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
);

$testTypes = [
    'autosomal' => L('dna.type.autosomal'),
    'ydna'      => 'Y-DNA',
    'mtdna'     => 'mtDNA',
];

/** Naechste Gramps-ID fuer DNA-Tests (D0001, D0002, ...) */
function dna_next_gramps_id(): string
{
    $stmt = db()->query(
        "SELECT MAX(CAST(SUBSTRING(gramps_id, 2) AS UNSIGNED)) m FROM dna_tests WHERE gramps_id LIKE 'D%'"
    );
    return 'D' . str_pad((string)((int)$stmt->fetchColumn() + 1), 4, '0', STR_PAD_LEFT);
}

/** Anzeigename einer Person (oder null) */
function dna_person_name(int $pid): ?string
{
    static $cache = [];
    if (array_key_exists($pid, $cache)) {
        return $cache[$pid];
    }
    $stmt = db()->prepare('SELECT given_name, surname FROM people WHERE id = ?');
    $stmt->execute([$pid]);
    $p = $stmt->fetch();
    return $cache[$pid] = $p ? trim($p['given_name'] . ' ' . $p['surname']) : null;
}

/** Person aus Gramps-ID (z. B. I0004) oder Datenbank-ID aufloesen */
function dna_resolve_person(string $raw): ?int
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    if (ctype_digit($raw)) {
        $stmt = db()->prepare('SELECT id FROM people WHERE id = ?');
        $stmt->execute([(int)$raw]);
        $id = $stmt->fetchColumn();
        return $id ? (int)$id : null;
    }
    $stmt = db()->prepare('SELECT id FROM people WHERE gramps_id = ?');
    $stmt->execute([$raw]);
    $id = $stmt->fetchColumn();
    return $id ? (int)$id : null;
}

/** DNA-Aenderung im Protokoll festhalten */
function dna_log(string $action, int $testId, string $label): void
{
    $user = current_user();
    db()->prepare('INSERT INTO changes (object_type, object_id, label, changed_by, changed_at)
                   VALUES ("dna", ?, ?, ?, NOW())')
        ->execute([$testId, $action . ': DNA-Test', $user['display_name'] ?: $user['username']]);
}

// ---------- Aktionen (nur Redakteure) ----------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    if (!is_editor()) {
        http_response_code(403);
        exit(e(L('dna.no_access')));
    }
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'create' || $action === 'update') {
        $personId = dna_resolve_person((string)($_POST['person'] ?? ''));
        $provider = trim((string)($_POST['provider'] ?? ''));
        if ($personId && $provider !== '') {
            $type = (string)($_POST['test_type'] ?? 'autosomal');
            if (!isset($testTypes[$type])) {
                $type = 'autosomal';
            }
            $kit  = trim((string)($_POST['kit'] ?? '')) ?: null;
            $date = trim((string)($_POST['test_date'] ?? ''));
            $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : null;
            $notes = trim((string)($_POST['notes'] ?? '')) ?: null;

            if ($action === 'create') {
                db()->prepare('INSERT INTO dna_tests (gramps_id, person_id, provider, test_type, kit, test_date, notes)
                               VALUES (?, ?, ?, ?, ?, ?, ?)')
                    ->execute([dna_next_gramps_id(), $personId, $provider, $type, $kit, $date, $notes]);
                $testId = (int)db()->lastInsertId();
                dna_log('Angelegt', $testId, 'DNA-Test ' . dna_person_name($personId) . ' (' . $provider . ')');
            } elseif (isset($_POST['test_id'])) {
                $testId = (int)$_POST['test_id'];
                db()->prepare('UPDATE dna_tests SET person_id = ?, provider = ?, test_type = ?, kit = ?, test_date = ?, notes = ?
                               WHERE id = ?')
                    ->execute([$personId, $provider, $type, $kit, $date, $notes, $testId]);
                dna_log('Geändert', $testId, 'DNA-Test ' . dna_person_name($personId) . ' (' . $provider . ')');
            }
        }
        header('Location: dna.php');
        exit;
    }

    if ($action === 'delete' && isset($_POST['test_id'])) {
        $testId = (int)$_POST['test_id'];
        db()->prepare('DELETE FROM dna_matches WHERE test_id = ?')->execute([$testId]);
        db()->prepare('DELETE FROM dna_tests WHERE id = ?')->execute([$testId]);
        dna_log('Gelöscht', $testId, 'DNA-Test entfernt');
        header('Location: dna.php');
        exit;
    }

    if ($action === 'match_add' && isset($_POST['test_id'])) {
        $testId = (int)$_POST['test_id'];
        $matchId = dna_resolve_person((string)($_POST['match_person'] ?? ''));
        if ($matchId) {
            $cm = max(0, (float)str_replace(',', '.', (string)($_POST['cm'] ?? '0')));
            $seg = (int)($_POST['segments'] ?? 0);
            $note = trim((string)($_POST['note'] ?? '')) ?: null;
            db()->prepare('INSERT INTO dna_matches (test_id, match_person_id, cm, segments, note)
                           VALUES (?, ?, ?, ?, ?)')
                ->execute([$testId, $matchId, $cm, $seg ?: null, $note]);
        }
        header('Location: dna.php?id=' . $testId);
        exit;
    }

    if ($action === 'match_delete' && isset($_POST['match_id'])) {
        $matchId = (int)$_POST['match_id'];
        $stmt = db()->prepare('SELECT test_id FROM dna_matches WHERE id = ?');
        $stmt->execute([$matchId]);
        $testId = (int)$stmt->fetchColumn();
        db()->prepare('DELETE FROM dna_matches WHERE id = ?')->execute([$matchId]);
        header('Location: dna.php?id=' . $testId);
        exit;
    }
}

// ---------- Daten laden ----------
$editId = isset($_GET['edit']) ? (int)$_GET['edit'] : 0;
$detailId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

$tests = db()->query(
    'SELECT t.*, p.given_name, p.surname, p.gramps_id AS person_gid
       FROM dna_tests t JOIN people p ON p.id = t.person_id
      ORDER BY t.gramps_id'
)->fetchAll();

// Treffer-Zaehler + groesste cM pro Test
$matchStats = [];
foreach (db()->query(
    'SELECT test_id, COUNT(*) c, MAX(cm) mx FROM dna_matches GROUP BY test_id'
)->fetchAll() as $r) {
    $matchStats[(int)$r['test_id']] = ['count' => (int)$r['c'], 'max_cm' => (float)$r['mx']];
}

$detail = null;
$detailMatches = [];
if ($detailId !== 0) {
    foreach ($tests as $t) {
        if ((int)$t['id'] === $detailId) {
            $detail = $t;
            break;
        }
    }
    if ($detail) {
        $stmt = db()->prepare(
            'SELECT m.*, p.given_name, p.surname, p.gramps_id AS person_gid
               FROM dna_matches m JOIN people p ON p.id = m.match_person_id
              WHERE m.test_id = ?
              ORDER BY m.cm DESC, m.id'
        );
        $stmt->execute([$detailId]);
        $detailMatches = $stmt->fetchAll();
    }
}

/** Personen-Link-Zelle */
function dna_person_link(array $row): string
{
    $name = e(trim($row['given_name'] . ' ' . $row['surname']));
    return '<a href="person.php?id=' . (int)$row['person_id'] . '">' . $name . '</a>'
         . ' <span style="color:var(--text-dim);font-size:12px">(' . e($row['person_gid']) . ')</span>';
}

$page_title = L('nav.dna');
$active     = 'dna';
include __DIR__ . '/includes/header.php';
?>

<?php if ($detail): ?>
    <!-- ---------- Detailansicht eines Tests ---------- -->
    <div class="page-actions" style="margin-bottom:14px">
        <a class="btn btn-outline" href="dna.php">&laquo; <?= e(L('dna.back_to_all')) ?></a>
    </div>

    <div class="card" style="margin-bottom:16px">
        <h3 style="margin-top:0"><?= e($detail['gramps_id']) ?> &middot; <?= e($detail['provider']) ?></h3>
        <table class="data" style="max-width:640px">
            <tr><th style="width:200px"><?= e(L('dna.test_person')) ?></th><td><?= dna_person_link($detail) ?></td></tr>
            <tr><th><?= e(L('dna.test_type')) ?></th><td><?= e($testTypes[$detail['test_type']] ?? $detail['test_type']) ?></td></tr>
            <?php if (!empty($detail['kit'])): ?>
                <tr><th><?= e(L('dna.kit_number')) ?></th><td><?= e($detail['kit']) ?></td></tr>
            <?php endif; ?>
            <?php if (!empty($detail['test_date'])): ?>
                <tr><th><?= e(L('dna.test_date')) ?></th><td><?= e(fmt_date($detail['test_date'])) ?></td></tr>
            <?php endif; ?>
            <?php if (!empty($detail['notes'])): ?>
                <tr><th><?= e(L('dna.note')) ?></th><td><?= nl2br(e($detail['notes'])) ?></td></tr>
            <?php endif; ?>
            <tr>
                <th><?= e(L('dna.matches')) ?></th>
                <td><?= e(L('dna.matches_found', (string)count($detailMatches))) ?>
                    <?php if ($detailMatches): ?>
                        &middot; <?= e(L('dna.max_cm', number_format((float)$detailMatches[0]['cm'], 1, ',', '.'))) ?>
                    <?php endif; ?>
                </td>
            </tr>
        </table>
        <?php if (is_editor()): ?>
            <p style="text-align:right;margin-bottom:0">
                <a class="btn btn-sm btn-ghost" href="dna.php?edit=<?= (int)$detail['id'] ?>"><?= e(L('dna.edit_test')) ?></a>
            </p>
        <?php endif; ?>
    </div>

    <div class="table-wrap" style="margin-bottom:16px">
        <table class="data">
            <thead>
            <tr>
                <th><?= e(L('col.person')) ?></th>
                <th><?= e(L('dna.shared_dna')) ?></th>
                <th><?= e(L('dna.segments')) ?></th>
                <th><?= e(L('dna.note')) ?></th>
                <?php if (is_editor()): ?><th><?= e(L('common.actions')) ?></th><?php endif; ?>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($detailMatches as $m): ?>
                <tr>
                    <td><?= dna_person_link($m) ?></td>
                    <td><?= number_format((float)$m['cm'], 1, ',', '.') ?> cM</td>
                    <td><?= $m['segments'] !== null ? (int)$m['segments'] : '&ndash;' ?></td>
                    <td><?= $m['note'] !== null ? e($m['note']) : '&ndash;' ?></td>
                    <?php if (is_editor()): ?>
                        <td style="white-space:nowrap">
                            <form method="post" action="dna.php" style="display:inline"
                                  onsubmit="return confirm('<?= e(L('dna.confirm_delete_match')) ?>')">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="action" value="match_delete">
                                <input type="hidden" name="match_id" value="<?= (int)$m['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-danger" title="<?= e(L('common.delete')) ?>">&#128465;</button>
                            </form>
                        </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            <?php if (!$detailMatches): ?>
                <tr><td colspan="<?= is_editor() ? 5 : 4 ?>" style="color:var(--text-dim)">
                    <?= e(L('dna.no_matches')) ?>
                </td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if (is_editor()): ?>
        <div class="card">
            <h3 style="margin-top:0"><?= e(L('dna.add_match')) ?></h3>
            <form method="post" action="dna.php">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="match_add">
                <input type="hidden" name="test_id" value="<?= (int)$detail['id'] ?>">
                <div class="form-row">
                    <span>
                        <label><?= e(L('col.person')) ?> *</label><br>
                        <input type="text" name="match_person" required style="width:100%"
                               placeholder="<?= e(L('dna.ph_gramps_id')) ?>">
                    </span>
                    <span>
                        <label><?= e(L('dna.shared_dna_cm')) ?></label><br>
                        <input type="text" name="cm" style="width:100%" placeholder="<?= e(L('dna.ph_cm')) ?>">
                    </span>
                    <span>
                        <label><?= e(L('dna.segments')) ?></label><br>
                        <input type="number" name="segments" min="0" style="width:100%">
                    </span>
                </div>
                <p>
                    <label><?= e(L('dna.note')) ?></label><br>
                    <input type="text" name="note" style="width:100%" maxlength="255">
                </p>
                <p style="text-align:right;margin-bottom:0">
                    <button type="submit" class="btn"><?= e(L('dna.save_match')) ?></button>
                </p>
            </form>
        </div>
    <?php endif; ?>

<?php else: ?>
    <!-- ---------- Liste aller DNA-Tests ---------- -->
    <div class="page-actions" style="margin-bottom:14px">
        <span style="color:var(--text-dim);font-size:13px">
            <?= count($tests) === 1
                ? e(L('dna.tests_one', (string)count($tests)))
                : e(L('dna.tests_many', (string)count($tests))) ?>
        </span>
        <?php if (is_editor()): ?>
            <button class="btn" onclick="document.getElementById('new-dna').open = true">&#43; <?= e(L('dna.new_test')) ?></button>
        <?php endif; ?>
    </div>

    <div class="table-wrap">
        <table class="data">
            <thead>
            <tr>
                <th><?= e(L('col.id')) ?></th>
                <th><?= e(L('dna.test_person')) ?></th>
                <th><?= e(L('dna.provider')) ?></th>
                <th><?= e(L('dna.test_type')) ?></th>
                <th><?= e(L('dna.kit')) ?></th>
                <th><?= e(L('dna.matches')) ?></th>
                <th><?= e(L('col.date')) ?></th>
                <th><?= e(L('common.actions')) ?></th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($tests as $t): $st = $matchStats[(int)$t['id']] ?? null; ?>
                <tr>
                    <td><a href="dna.php?id=<?= (int)$t['id'] ?>"><?= e($t['gramps_id']) ?></a></td>
                    <td><?= dna_person_link($t) ?></td>
                    <td><?= e($t['provider']) ?></td>
                    <td><?= e($testTypes[$t['test_type']] ?? $t['test_type']) ?></td>
                    <td><?= !empty($t['kit']) ? e($t['kit']) : '&ndash;' ?></td>
                    <td>
                        <?php if ($st): ?>
                            <a href="dna.php?id=<?= (int)$t['id'] ?>"><?= $st['count'] ?></a>
                            &middot; max <?= number_format($st['max_cm'], 1, ',', '.') ?> cM
                        <?php else: ?>
                            <a href="dna.php?id=<?= (int)$t['id'] ?>">0</a>
                        <?php endif; ?>
                    </td>
                    <td><?= !empty($t['test_date']) ? e(fmt_date($t['test_date'])) : '&ndash;' ?></td>
                    <td style="white-space:nowrap">
                        <a class="btn btn-sm btn-ghost" href="dna.php?id=<?= (int)$t['id'] ?>" title="<?= e(L('dna.details')) ?>">&#128269;</a>
                        <?php if (is_editor()): ?>
                            <a class="btn btn-sm btn-ghost" href="dna.php?edit=<?= (int)$t['id'] ?>" title="<?= e(L('common.edit')) ?>">&#9998;</a>
                            <form method="post" action="dna.php" style="display:inline"
                                  onsubmit="return confirm('<?= e(L('dna.confirm_delete_test')) ?>')">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="test_id" value="<?= (int)$t['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-danger" title="<?= e(L('common.delete')) ?>">&#128465;</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$tests): ?>
                <tr><td colspan="8" style="color:var(--text-dim)">
                    <?= is_editor() ? e(L('dna.empty_editor')) : e(L('dna.empty')) ?>
                </td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<!-- ---------- Dialog: Neuer / Bearbeiten ---------- -->
<?php if (is_editor()): ?>
    <?php $editing = null; ?>
    <?php foreach ($tests as $t): if ((int)$t['id'] === $editId) { $editing = $t; break; } ?>
    <?php endforeach; ?>
    <dialog id="new-dna" class="crud-dialog" <?= $editing ? 'open' : '' ?>>
        <form method="post" action="dna.php">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="<?= $editing ? 'update' : 'create' ?>">
            <?php if ($editing): ?>
                <input type="hidden" name="test_id" value="<?= (int)$editing['id'] ?>">
            <?php endif; ?>
            <h3><?= $editing ? e(L('dna.edit_test_title')) : e(L('dna.new_test')) ?></h3>
            <p>
                <label><?= e(L('dna.test_person')) ?> *</label><br>
                <input type="text" name="person" required style="width:100%"
                       placeholder="<?= e(L('dna.ph_gramps_id')) ?>"
                       value="<?= $editing ? e($editing['person_gid']) : '' ?>">
            </p>
            <p>
                <label><?= e(L('dna.provider')) ?> *</label><br>
                <input type="text" name="provider" required style="width:100%" list="dna-providers"
                       value="<?= $editing ? e($editing['provider']) : '' ?>">
                <datalist id="dna-providers">
                    <option value="AncestryDNA"></option>
                    <option value="23andMe"></option>
                    <option value="MyHeritage"></option>
                    <option value="FamilyTreeDNA"></option>
                    <option value="Living DNA"></option>
                    <option value="GEDmatch"></option>
                </datalist>
            </p>
            <p class="form-row">
                <span>
                    <label><?= e(L('dna.test_type')) ?></label><br>
                    <select name="test_type" style="width:100%">
                        <?php foreach ($testTypes as $tk => $tl): ?>
                            <option value="<?= e($tk) ?>"
                                <?= ($editing ? $editing['test_type'] : 'autosomal') === $tk ? 'selected' : '' ?>>
                                <?= e($tl) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </span>
                <span>
                    <label><?= e(L('dna.kit_number')) ?></label><br>
                    <input type="text" name="kit" style="width:100%"
                           value="<?= $editing ? e((string)$editing['kit']) : '' ?>">
                </span>
            </p>
            <p>
                <label><?= e(L('dna.test_date')) ?></label><br>
                <input type="date" name="test_date"
                       value="<?= $editing ? e((string)$editing['test_date']) : '' ?>">
            </p>
            <p>
                <label><?= e(L('dna.note')) ?></label><br>
                <textarea name="notes" rows="3" style="width:100%"><?= $editing ? e((string)$editing['notes']) : '' ?></textarea>
            </p>
            <p style="text-align:right">
                <button type="button" class="btn btn-ghost" onclick="this.closest('dialog').open = false"><?= e(L('common.cancel')) ?></button>
                <button type="submit" class="btn"><?= $editing ? e(L('common.save')) : e(L('common.add')) ?></button>
            </p>
        </form>
    </dialog>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>