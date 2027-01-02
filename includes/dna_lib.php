<?php
/**
 * DNA-Verwaltung: Schema, Validierung, Match-Suche und Berechnung
 * gemeinsamer Vorfahren (PHP 7.4+).
 *
 * Tabellen: dna_tests (Kits/Tests, optional einer Person zugeordnet),
 * dna_matches (Matches je Test, optional einer Person im Baum zugeordnet).
 * Die Berechnung gemeinsamer Vorfahren nutzt die Familienbeziehungen
 * (family_children + families.husband_id/wife_id) und ist auf
 * DNA_MAX_GENERATIONS Generationen begrenzt.
 */
require_once __DIR__ . '/functions.php';

if (!defined('DNA_MAX_GENERATIONS')) {
    define('DNA_MAX_GENERATIONS', 12);
}

/** Legt die DNA-Tabellen an, falls sie fehlen. */
function dna_ensure_schema(?PDO $pdo = null): void
{
    $pdo = $pdo ?? db();
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `dna_tests` (
            `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
            `name` varchar(150) NOT NULL,
            `provider` varchar(30) NOT NULL DEFAULT \'other\',
            `test_type` varchar(20) NOT NULL DEFAULT \'autosomal\',
            `person_id` int(10) unsigned DEFAULT NULL,
            `kit_id` varchar(100) NOT NULL DEFAULT \'\',
            `test_date` date DEFAULT NULL,
            `result_url` varchar(500) NOT NULL DEFAULT \'\',
            `notes` text DEFAULT NULL,
            `created_by` int(10) unsigned NOT NULL DEFAULT 0,
            `created_at` datetime NOT NULL DEFAULT current_timestamp(),
            `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
            PRIMARY KEY (`id`),
            KEY `idx_dna_tests_person` (`person_id`),
            KEY `idx_dna_tests_provider` (`provider`),
            CONSTRAINT `fk_dna_tests_person` FOREIGN KEY (`person_id`) REFERENCES `people` (`id`) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `dna_matches` (
            `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
            `test_id` int(10) unsigned NOT NULL,
            `name` varchar(150) NOT NULL,
            `person_id` int(10) unsigned DEFAULT NULL,
            `shared_cm` decimal(10,2) DEFAULT NULL,
            `longest_cm` decimal(10,2) DEFAULT NULL,
            `segments` int(10) unsigned DEFAULT NULL,
            `relationship` varchar(100) NOT NULL DEFAULT \'\',
            `match_url` varchar(500) NOT NULL DEFAULT \'\',
            `notes` text DEFAULT NULL,
            `shared_with` text DEFAULT NULL,
            `leeds_group` tinyint(3) unsigned DEFAULT NULL,
            `leeds_manual` tinyint(1) NOT NULL DEFAULT 0,
            `created_by` int(10) unsigned NOT NULL DEFAULT 0,
            `created_at` datetime NOT NULL DEFAULT current_timestamp(),
            `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
            PRIMARY KEY (`id`),
            KEY `idx_dna_matches_test` (`test_id`),
            KEY `idx_dna_matches_person` (`person_id`),
            KEY `idx_dna_matches_cm` (`shared_cm`),
            CONSTRAINT `fk_dna_matches_test` FOREIGN KEY (`test_id`) REFERENCES `dna_tests` (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_dna_matches_person` FOREIGN KEY (`person_id`) REFERENCES `people` (`id`) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
    );
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `dna_segments` (
            `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
            `match_id` int(10) unsigned NOT NULL,
            `chromosome` varchar(4) NOT NULL,
            `start_pos` int(10) unsigned NOT NULL DEFAULT 0,
            `end_pos` int(10) unsigned NOT NULL DEFAULT 0,
            `cm` decimal(10,2) DEFAULT NULL,
            `notes` varchar(255) NOT NULL DEFAULT \'\',
            `created_at` datetime NOT NULL DEFAULT current_timestamp(),
            PRIMARY KEY (`id`),
            KEY `idx_dna_segments_match` (`match_id`),
            KEY `idx_dna_segments_chr` (`chromosome`,`start_pos`),
            CONSTRAINT `fk_dna_segments_match` FOREIGN KEY (`match_id`) REFERENCES `dna_matches` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
    );
    // Migration fuer bestehende Installationen: Import-/Leeds-Spalten idempotent ergaenzen.
    try {
        $cols = [];
        foreach ($pdo->query('SHOW COLUMNS FROM dna_matches')->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cols[(string)$c['Field']] = true;
        }
        if (!isset($cols['shared_with'])) {
            $pdo->exec('ALTER TABLE dna_matches ADD COLUMN shared_with TEXT NULL');
        }
        if (!isset($cols['leeds_group'])) {
            $pdo->exec('ALTER TABLE dna_matches ADD COLUMN leeds_group TINYINT(3) UNSIGNED NULL');
        }
        if (!isset($cols['leeds_manual'])) {
            $pdo->exec('ALTER TABLE dna_matches ADD COLUMN leeds_manual TINYINT(1) NOT NULL DEFAULT 0');
        }
    } catch (Throwable $e) {
        // Tabelle fehlt in sehr alten/fremden Umgebungen; CREATE oben deckt Normalfall ab.
    }
}

/** Anbieter-Kuerzel => Anzeigename. */
function dna_providers(): array
{
    return [
        'ancestry'   => 'AncestryDNA',
        'myheritage' => 'MyHeritage DNA',
        'ftdna'      => 'FamilyTreeDNA',
        '23andme'    => '23andMe',
        'gedmatch'   => 'GEDmatch',
        'livingdna'  => 'Living DNA',
        'yfull'      => 'YFull',
        'other'      => L('dna.provider.other'),
    ];
}

function dna_provider_label(string $code): string
{
    $list = dna_providers();
    return $list[$code] ?? $code;
}

/** Testart-Kuerzel => Anzeigename. */
function dna_test_types(): array
{
    return [
        'autosomal' => L('dna.type.autosomal'),
        'y'         => L('dna.type.y'),
        'mtdna'     => L('dna.type.mtdna'),
        'x'         => L('dna.type.x'),
    ];
}

function dna_test_type_label(string $code): string
{
    $list = dna_test_types();
    return $list[$code] ?? $code;
}

/** Person anhand interner ID oder Gramps-ID aufloesen. */
function dna_resolve_person(PDO $pdo, string $raw): ?int
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    if (ctype_digit($raw)) {
        $st = $pdo->prepare('SELECT id FROM people WHERE id = ? LIMIT 1');
        $st->execute([(int)$raw]);
        $id = $st->fetchColumn();
        if ($id !== false) {
            return (int)$id;
        }
    }
    $st = $pdo->prepare('SELECT id FROM people WHERE gramps_id = ? LIMIT 1');
    $st->execute([$raw]);
    $id = $st->fetchColumn();
    return $id !== false ? (int)$id : null;
}

function dna_person_gramps_id(PDO $pdo, ?int $personId): string
{
    if ($personId === null || $personId <= 0) {
        return '';
    }
    $st = $pdo->prepare('SELECT gramps_id FROM people WHERE id = ? LIMIT 1');
    $st->execute([$personId]);
    $gid = $st->fetchColumn();
    return $gid !== false ? (string)$gid : '';
}

function dna_person_name(?array $p): string
{
    if (!$p) {
        return '';
    }
    $n = trim(((string)($p['prefix'] ?? '')) . ' ' . ((string)($p['given_name'] ?? '')) . ' ' . ((string)($p['surname'] ?? '')));
    return $n !== '' ? $n : (string)($p['gramps_id'] ?? '');
}

function dna_fetch_person(PDO $pdo, ?int $personId): ?array
{
    if ($personId === null || $personId <= 0) {
        return null;
    }
    $st = $pdo->prepare(
        'SELECT id, gramps_id, prefix, given_name, surname, birth_date, birth_date_raw,
                death_date, death_date_raw
           FROM people WHERE id = ? LIMIT 1'
    );
    $st->execute([$personId]);
    $row = $st->fetch();
    return $row !== false ? $row : null;
}

function dna_valid_iso_date(string $date): bool
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)) {
        return false;
    }
    return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

function dna_valid_url(string $url): bool
{
    if ($url === '') {
        return true;
    }
    if (strlen($url) > 500 || !preg_match('~^https?://~i', $url)) {
        return false;
    }
    return filter_var($url, FILTER_VALIDATE_URL) !== false;
}

/**
 * Dezimalzahl (Komma oder Punkt) parsen.
 * Rueckgabe: [?float, bool $invalid]
 */
function dna_parse_decimal($raw, float $max = 100000.0): array
{
    $raw = trim((string)$raw);
    if ($raw === '') {
        return [null, false];
    }
    $norm = str_replace(',', '.', $raw);
    if (!is_numeric($norm)) {
        return [null, true];
    }
    $val = (float)$norm;
    if ($val < 0 || $val > $max) {
        return [null, true];
    }
    return [round($val, 2), false];
}

/**
 * Nichtnegative Ganzzahl parsen.
 * Rueckgabe: [?int, bool $invalid]
 */
function dna_parse_int($raw, int $max = 1000000): array
{
    $raw = trim((string)$raw);
    if ($raw === '') {
        return [null, false];
    }
    if (!preg_match('/^\d+$/', $raw)) {
        return [null, true];
    }
    $val = (int)$raw;
    if ($val > $max) {
        return [null, true];
    }
    return [$val, false];
}

/** Formatiert Dezimalwerte fuer Eingabefelder (ohne ueberfluessige Nullen). */
function dna_decimal_input($val): string
{
    if ($val === null || $val === '') {
        return '';
    }
    $s = number_format((float)$val, 2, '.', '');
    return rtrim(rtrim($s, '0'), '.');
}

function dna_format_cm($val): string
{
    if ($val === null || $val === '') {
        return '';
    }
    return number_format((float)$val, 1, ',', '.');
}

function dna_excerpt(?string $text, int $max = 120): string
{
    $text = trim((string)preg_replace('/\s+/u', ' ', (string)$text));
    if ($text === '') {
        return '';
    }
    if (mb_strlen($text) <= $max) {
        return $text;
    }
    return mb_substr($text, 0, max(1, $max - 1)) . '…';
}

/** DNA-Test anlegen/aktualisieren; liefert ['errors' => [...], 'id' => int]. */
function dna_test_save(PDO $pdo, ?int $id, array $input, int $userId): array
{
    $errors = [];
    $name = trim((string)($input['name'] ?? ''));
    if ($name === '') {
        $errors[] = L('dna.err_name');
    } elseif (mb_strlen($name) > 150) {
        $name = mb_substr($name, 0, 150);
    }
    $provider = trim((string)($input['provider'] ?? ''));
    if (!array_key_exists($provider, dna_providers())) {
        $errors[] = L('dna.err_provider');
    }
    $testType = trim((string)($input['test_type'] ?? ''));
    if (!array_key_exists($testType, dna_test_types())) {
        $errors[] = L('dna.err_test_type');
    }
    $personRaw = trim((string)($input['person_id'] ?? ''));
    $personId = dna_resolve_person($pdo, $personRaw);
    if ($personRaw !== '' && $personId === null) {
        $errors[] = L('dna.err_person', $personRaw);
    }
    $kitId = trim((string)($input['kit_id'] ?? ''));
    if (mb_strlen($kitId) > 100) {
        $kitId = mb_substr($kitId, 0, 100);
    }
    $dateRaw = trim((string)($input['test_date'] ?? ''));
    $dateVal = null;
    if ($dateRaw !== '') {
        if (!dna_valid_iso_date($dateRaw)) {
            $errors[] = L('dna.err_date');
        } else {
            $dateVal = $dateRaw;
        }
    }
    $url = trim((string)($input['result_url'] ?? ''));
    if (!dna_valid_url($url)) {
        $errors[] = L('dna.err_url');
    }
    $notes = trim((string)($input['notes'] ?? ''));

    if ($errors) {
        return ['errors' => $errors, 'id' => $id ?? 0];
    }
    if ($id !== null && $id > 0) {
        $st = $pdo->prepare('SELECT id FROM dna_tests WHERE id = ? LIMIT 1');
        $st->execute([$id]);
        if ($st->fetchColumn() === false) {
            return ['errors' => [L('dna.err_test_not_found')], 'id' => 0];
        }
        $pdo->prepare(
            'UPDATE dna_tests
                SET name = ?, provider = ?, test_type = ?, person_id = ?, kit_id = ?,
                    test_date = ?, result_url = ?, notes = ?
              WHERE id = ?'
        )->execute([$name, $provider, $testType, $personId, $kitId, $dateVal, $url, $notes !== '' ? $notes : null, $id]);
        return ['errors' => [], 'id' => $id];
    }
    $pdo->prepare(
        'INSERT INTO dna_tests (name, provider, test_type, person_id, kit_id, test_date, result_url, notes, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$name, $provider, $testType, $personId, $kitId, $dateVal, $url, $notes !== '' ? $notes : null, $userId]);
    return ['errors' => [], 'id' => (int)$pdo->lastInsertId()];
}

/** Match anlegen/aktualisieren; liefert ['errors' => [...], 'id' => int]. */
function dna_match_save(PDO $pdo, ?int $id, array $input, int $userId): array
{
    $errors = [];
    $testId = (int)($input['test_id'] ?? 0);
    $st = $pdo->prepare('SELECT id FROM dna_tests WHERE id = ? LIMIT 1');
    $st->execute([$testId]);
    if ($st->fetchColumn() === false) {
        $errors[] = L('dna.err_test');
    }
    $name = trim((string)($input['name'] ?? ''));
    if ($name === '') {
        $errors[] = L('dna.err_match_name');
    } elseif (mb_strlen($name) > 150) {
        $name = mb_substr($name, 0, 150);
    }
    $personRaw = trim((string)($input['person_id'] ?? ''));
    $personId = dna_resolve_person($pdo, $personRaw);
    if ($personRaw !== '' && $personId === null) {
        $errors[] = L('dna.err_person', $personRaw);
    }
    [$sharedCm, $badCm] = dna_parse_decimal($input['shared_cm'] ?? '', 100000.0);
    if ($badCm) {
        $errors[] = L('dna.err_cm');
    }
    [$longestCm, $badLongest] = dna_parse_decimal($input['longest_cm'] ?? '', 100000.0);
    if ($badLongest) {
        $errors[] = L('dna.err_longest_value');
    } elseif ($longestCm !== null && $sharedCm !== null && $longestCm > $sharedCm) {
        $errors[] = L('dna.err_longest');
    }
    [$segments, $badSeg] = dna_parse_int($input['segments'] ?? '', 1000000);
    if ($badSeg) {
        $errors[] = L('dna.err_segments');
    }
    $relationship = trim((string)($input['relationship'] ?? ''));
    if (mb_strlen($relationship) > 100) {
        $relationship = mb_substr($relationship, 0, 100);
    }
    $url = trim((string)($input['match_url'] ?? ''));
    if (!dna_valid_url($url)) {
        $errors[] = L('dna.err_url');
    }
    $notes = trim((string)($input['notes'] ?? ''));

    if ($errors) {
        return ['errors' => $errors, 'id' => $id ?? 0];
    }
    if ($id !== null && $id > 0) {
        $st = $pdo->prepare('SELECT id FROM dna_matches WHERE id = ? LIMIT 1');
        $st->execute([$id]);
        if ($st->fetchColumn() === false) {
            return ['errors' => [L('dna.err_match_not_found')], 'id' => 0];
        }
        $pdo->prepare(
            'UPDATE dna_matches
                SET test_id = ?, name = ?, person_id = ?, shared_cm = ?, longest_cm = ?,
                    segments = ?, relationship = ?, match_url = ?, notes = ?
              WHERE id = ?'
        )->execute([$testId, $name, $personId, $sharedCm, $longestCm, $segments, $relationship, $url, $notes !== '' ? $notes : null, $id]);
        return ['errors' => [], 'id' => $id];
    }
    $pdo->prepare(
        'INSERT INTO dna_matches (test_id, name, person_id, shared_cm, longest_cm, segments, relationship, match_url, notes, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$testId, $name, $personId, $sharedCm, $longestCm, $segments, $relationship, $url, $notes !== '' ? $notes : null, $userId]);
    return ['errors' => [], 'id' => (int)$pdo->lastInsertId()];
}

/** DNA-Test samt zugehoerigen Matches loeschen. */
function dna_test_delete(PDO $pdo, int $id): bool
{
    if ($id <= 0) {
        return false;
    }
    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }
    try {
        $pdo->prepare('DELETE FROM dna_matches WHERE test_id = ?')->execute([$id]);
        $st = $pdo->prepare('DELETE FROM dna_tests WHERE id = ?');
        $st->execute([$id]);
        $deleted = $st->rowCount() > 0;
        if ($owns) {
            $pdo->commit();
        }
        return $deleted;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function dna_match_delete(PDO $pdo, int $id): bool
{
    if ($id <= 0) {
        return false;
    }
    $st = $pdo->prepare('DELETE FROM dna_matches WHERE id = ?');
    $st->execute([$id]);
    return $st->rowCount() > 0;
}

/** Alle Tests inkl. Personenanzeige, Match-Zahlen. */
function dna_tests_list(PDO $pdo): array
{
    return $pdo->query(
        'SELECT t.*,
                p.gramps_id AS person_gramps_id, p.prefix AS person_prefix,
                p.given_name AS person_given, p.surname AS person_surname,
                (SELECT COUNT(*) FROM dna_matches m WHERE m.test_id = t.id) AS match_count,
                (SELECT COUNT(*) FROM dna_matches m WHERE m.test_id = t.id AND m.person_id IS NOT NULL) AS linked_count
           FROM dna_tests t
           LEFT JOIN people p ON p.id = t.person_id
          ORDER BY t.name, t.id'
    )->fetchAll();
}

function dna_test_by_id(PDO $pdo, int $id): ?array
{
    if ($id <= 0) {
        return null;
    }
    $st = $pdo->prepare('SELECT * FROM dna_tests WHERE id = ? LIMIT 1');
    $st->execute([$id]);
    $row = $st->fetch();
    return $row !== false ? $row : null;
}

function dna_test_match_count(PDO $pdo, int $testId): int
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM dna_matches WHERE test_id = ?');
    $st->execute([$testId]);
    return (int)$st->fetchColumn();
}

/** Match inkl. Test- und Personendaten laden. */
function dna_match_by_id(PDO $pdo, int $id): ?array
{
    if ($id <= 0) {
        return null;
    }
    $st = $pdo->prepare(
        'SELECT m.*, t.name AS test_name, t.provider AS test_provider, t.test_type AS test_type,
                t.person_id AS test_person_id, t.kit_id AS test_kit_id,
                pm.gramps_id AS person_gramps_id, pm.prefix AS person_prefix,
                pm.given_name AS person_given, pm.surname AS person_surname
           FROM dna_matches m
           JOIN dna_tests t ON t.id = m.test_id
           LEFT JOIN people pm ON pm.id = m.person_id
          WHERE m.id = ? LIMIT 1'
    );
    $st->execute([$id]);
    $row = $st->fetch();
    return $row !== false ? $row : null;
}

/** Kennzahlen fuer die Uebersicht. */
function dna_stats(PDO $pdo): array
{
    return [
        'tests'          => (int)$pdo->query('SELECT COUNT(*) FROM dna_tests')->fetchColumn(),
        'tests_linked'   => (int)$pdo->query('SELECT COUNT(*) FROM dna_tests WHERE person_id IS NOT NULL')->fetchColumn(),
        'matches'        => (int)$pdo->query('SELECT COUNT(*) FROM dna_matches')->fetchColumn(),
        'matches_linked' => (int)$pdo->query('SELECT COUNT(*) FROM dna_matches WHERE person_id IS NOT NULL')->fetchColumn(),
    ];
}

/** Match-Filter aus GET/POST lesen und bereinigen. */
function dna_match_filters_from_request(array $src): array
{
    $q = trim((string)($src['q'] ?? ''));
    if (mb_strlen($q) > 100) {
        $q = mb_substr($q, 0, 100);
    }
    $testId = max(0, (int)($src['test_id'] ?? 0));
    $minParsed = dna_parse_decimal($src['min_cm'] ?? '', 100000.0);
    $maxParsed = dna_parse_decimal($src['max_cm'] ?? '', 100000.0);
    $minCm = $minParsed[1] ? null : $minParsed[0];
    $maxCm = $maxParsed[1] ? null : $maxParsed[0];
    if ($minCm !== null && $maxCm !== null && $minCm > $maxCm) {
        $tmp = $minCm;
        $minCm = $maxCm;
        $maxCm = $tmp;
    }
    $linked = (string)($src['linked'] ?? '');
    if (!in_array($linked, ['', '1', '0'], true)) {
        $linked = '';
    }
    $sort = (string)($src['sort'] ?? 'cm_desc');
    if (!in_array($sort, ['cm_desc', 'cm_asc', 'name', 'test', 'newest'], true)) {
        $sort = 'cm_desc';
    }
    return [
        'q'       => $q,
        'test_id' => $testId,
        'min_cm'  => $minCm,
        'max_cm'  => $maxCm,
        'linked'  => $linked,
        'sort'    => $sort,
    ];
}

/** Filter als Query-String (fuer Pagination). */
function dna_match_filters_query(array $f): string
{
    $args = [];
    if ((string)($f['q'] ?? '') !== '') {
        $args['q'] = (string)$f['q'];
    }
    if ((int)($f['test_id'] ?? 0) > 0) {
        $args['test_id'] = (int)$f['test_id'];
    }
    if (($f['min_cm'] ?? null) !== null) {
        $args['min_cm'] = dna_decimal_input($f['min_cm']);
    }
    if (($f['max_cm'] ?? null) !== null) {
        $args['max_cm'] = dna_decimal_input($f['max_cm']);
    }
    if ((string)($f['linked'] ?? '') !== '') {
        $args['linked'] = (string)$f['linked'];
    }
    if ((string)($f['sort'] ?? 'cm_desc') !== 'cm_desc') {
        $args['sort'] = (string)$f['sort'];
    }
    return http_build_query($args);
}

/**
 * Match-Liste durchsuchen/filtern (serverseitig, paginiert).
 * Rueckgabe: rows, total, page, pageCount, perPage
 */
function dna_match_search(PDO $pdo, array $filters, int $page = 1, int $perPage = 25): array
{
    $wheres = ['1 = 1'];
    $params = [];
    $q = (string)($filters['q'] ?? '');
    if ($q !== '') {
        $like = '%' . $q . '%';
        $wheres[] = '(m.name LIKE ? OR m.relationship LIKE ? OR m.notes LIKE ? OR t.name LIKE ? OR t.kit_id LIKE ?'
            . ' OR pm.given_name LIKE ? OR pm.surname LIKE ? OR CONCAT_WS(\' \', pm.given_name, pm.surname) LIKE ?)';
        for ($i = 0; $i < 8; $i++) {
            $params[] = $like;
        }
    }
    if ((int)($filters['test_id'] ?? 0) > 0) {
        $wheres[] = 'm.test_id = ?';
        $params[] = (int)$filters['test_id'];
    }
    if (($filters['min_cm'] ?? null) !== null) {
        $wheres[] = 'm.shared_cm IS NOT NULL AND m.shared_cm >= ?';
        $params[] = (float)$filters['min_cm'];
    }
    if (($filters['max_cm'] ?? null) !== null) {
        $wheres[] = 'm.shared_cm IS NOT NULL AND m.shared_cm <= ?';
        $params[] = (float)$filters['max_cm'];
    }
    $linked = (string)($filters['linked'] ?? '');
    if ($linked === '1') {
        $wheres[] = 'm.person_id IS NOT NULL';
    } elseif ($linked === '0') {
        $wheres[] = 'm.person_id IS NULL';
    }

    $from = ' FROM dna_matches m
              JOIN dna_tests t ON t.id = m.test_id
              LEFT JOIN people pm ON pm.id = m.person_id
              LEFT JOIN people pt ON pt.id = t.person_id
             WHERE ' . implode(' AND ', $wheres);

    $cnt = $pdo->prepare('SELECT COUNT(*)' . $from);
    $cnt->execute($params);
    $total = (int)$cnt->fetchColumn();

    $perPage = max(1, $perPage);
    $pageCount = max(1, (int)ceil($total / $perPage));
    $page = max(1, min($page, $pageCount));
    $offset = ($page - 1) * $perPage;

    $order = 'm.shared_cm IS NULL, m.shared_cm DESC, m.name, m.id';
    $sort = (string)($filters['sort'] ?? 'cm_desc');
    if ($sort === 'cm_asc') {
        $order = 'm.shared_cm IS NULL, m.shared_cm ASC, m.name, m.id';
    } elseif ($sort === 'name') {
        $order = 'm.name, m.id';
    } elseif ($sort === 'test') {
        $order = 't.name, m.shared_cm IS NULL, m.shared_cm DESC, m.name, m.id';
    } elseif ($sort === 'newest') {
        $order = 'm.created_at DESC, m.id DESC';
    }

    $sql = 'SELECT m.*, t.name AS test_name, t.provider AS test_provider, t.test_type AS test_type,
                   t.person_id AS test_person_id, t.kit_id AS test_kit_id,
                   pm.gramps_id AS person_gramps_id, pm.prefix AS person_prefix,
                   pm.given_name AS person_given, pm.surname AS person_surname,
                   pt.gramps_id AS test_person_gramps_id, pt.prefix AS test_person_prefix,
                   pt.given_name AS test_person_given, pt.surname AS test_person_surname'
         . $from . ' ORDER BY ' . $order . ' LIMIT ' . $perPage . ' OFFSET ' . $offset;
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll();

    return [
        'rows'      => $rows,
        'total'     => $total,
        'page'      => $page,
        'pageCount' => $pageCount,
        'perPage'   => $perPage,
    ];
}

/**
 * Ahnen-Karte einer Person: interne Personen-ID => kuerzeste Generationenzahl
 * (0 = die Person selbst, 1 = Eltern, 2 = Grosseltern ...).
 * Die Elternkanten werden pro Request/PDO-Verbindung gecacht.
 */
function dna_ancestor_map(PDO $pdo, int $personId, int $maxDepth = DNA_MAX_GENERATIONS): array
{
    static $edgeCache = [];
    $pdoKey = spl_object_id($pdo);
    if (!isset($edgeCache[$pdoKey])) {
        $edgeCache[$pdoKey] = [];
    }
    $maxDepth = max(1, min(20, $maxDepth));
    if ($personId <= 0) {
        return [];
    }
    $depths = [$personId => 0];
    $frontier = [$personId];
    for ($depth = 1; $depth <= $maxDepth && $frontier !== []; $depth++) {
        $missing = [];
        foreach ($frontier as $fid) {
            if (!isset($edgeCache[$pdoKey][$fid])) {
                $missing[] = $fid;
            }
        }
        if ($missing !== []) {
            foreach ($missing as $mid) {
                $edgeCache[$pdoKey][$mid] = [];
            }
            foreach (array_chunk($missing, 400) as $chunk) {
                $in = implode(',', array_fill(0, count($chunk), '?'));
                $st = $pdo->prepare(
                    'SELECT fc.child_id, f.husband_id, f.wife_id
                       FROM family_children fc
                       JOIN families f ON f.id = fc.family_id
                      WHERE fc.child_id IN (' . $in . ')'
                );
                $st->execute($chunk);
                foreach ($st->fetchAll() as $r) {
                    $cid = (int)$r['child_id'];
                    foreach (['husband_id', 'wife_id'] as $col) {
                        $pid = $r[$col] !== null ? (int)$r[$col] : 0;
                        if ($pid > 0 && $pid !== $cid) {
                            $edgeCache[$pdoKey][$cid][$pid] = true;
                        }
                    }
                }
            }
        }
        $next = [];
        foreach ($frontier as $fid) {
            foreach (array_keys($edgeCache[$pdoKey][$fid] ?? []) as $pid) {
                $pid = (int)$pid;
                if (!isset($depths[$pid])) {
                    $depths[$pid] = $depth;
                    $next[$pid] = true;
                }
            }
        }
        $frontier = array_keys($next);
    }
    return $depths;
}

/** Verwandtschaftsbezeichnung aus den Generationenabstaenden (A = Test, B = Match). */
function dna_relationship_label(int $depthA, int $depthB): string
{
    if ($depthA === 0 && $depthB === 0) {
        return L('dna.rel.same');
    }
    if ($depthA === 0) {
        return L('dna.rel.a_is_ancestor', (string)$depthB);
    }
    if ($depthB === 0) {
        return L('dna.rel.b_is_ancestor', (string)$depthA);
    }
    if ($depthA === 1 && $depthB === 1) {
        return L('dna.rel.siblings');
    }
    if ($depthA === 1 || $depthB === 1) {
        return L('dna.rel.aunt_uncle');
    }
    $min = min($depthA, $depthB);
    $removed = abs($depthA - $depthB);
    if ($removed === 0) {
        return L('dna.rel.cousins', (string)($min - 1));
    }
    return L('dna.rel.cousins_removed', (string)($min - 1), (string)$removed);
}

/**
 * Gemeinsame Vorfahren zweier Personen berechnen.
 * Rueckgabe: same_person, ancestors (sortiert nach Naehe), closest,
 * relationship, min_total, common_count.
 */
function dna_common_ancestors(PDO $pdo, int $personA, int $personB, int $maxDepth = DNA_MAX_GENERATIONS): array
{
    $empty = [
        'same_person'  => false,
        'ancestors'    => [],
        'closest'      => [],
        'relationship' => '',
        'min_total'    => null,
        'common_count' => 0,
    ];
    if ($personA <= 0 || $personB <= 0) {
        return $empty;
    }
    if ($personA === $personB) {
        $empty['same_person'] = true;
        $empty['relationship'] = dna_relationship_label(0, 0);
        return $empty;
    }
    $a = dna_ancestor_map($pdo, $personA, $maxDepth);
    $b = dna_ancestor_map($pdo, $personB, $maxDepth);
    $common = [];
    foreach ($a as $id => $da) {
        if (isset($b[$id])) {
            $common[(int)$id] = [(int)$da, (int)$b[$id]];
        }
    }
    if ($common === []) {
        return $empty;
    }
    $rows = [];
    foreach (array_chunk(array_keys($common), 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $st = $pdo->prepare(
            'SELECT id, gramps_id, prefix, given_name, surname, birth_date, birth_date_raw,
                    death_date, death_date_raw
               FROM people WHERE id IN (' . $in . ')'
        );
        $st->execute($chunk);
        foreach ($st->fetchAll() as $row) {
            $rows[(int)$row['id']] = $row;
        }
    }
    $ancestors = [];
    foreach ($common as $id => $depths) {
        if (!isset($rows[$id])) {
            continue;
        }
        $row = $rows[$id];
        $da = $depths[0];
        $db = $depths[1];
        $ancestors[] = [
            'id'         => $id,
            'gramps_id'  => (string)$row['gramps_id'],
            'name'       => dna_person_name($row),
            'url'        => 'person.php?id=' . $id,
            'birth_date' => $row['birth_date'],
            'death_date' => $row['death_date'],
            'depth_a'    => $da,
            'depth_b'    => $db,
            'total'      => $da + $db,
            'relation'   => dna_relationship_label($da, $db),
        ];
    }
    if ($ancestors === []) {
        return $empty;
    }
    usort($ancestors, static function (array $x, array $y): int {
        return [$x['total'], $x['depth_a'], $x['depth_b'], $x['name']]
           <=> [$y['total'], $y['depth_a'], $y['depth_b'], $y['name']];
    });
    $minTotal = (int)$ancestors[0]['total'];
    $closest = [];
    foreach ($ancestors as $anc) {
        if ((int)$anc['total'] !== $minTotal) {
            break;
        }
        $closest[] = $anc;
    }
    return [
        'same_person'  => false,
        'ancestors'    => $ancestors,
        'closest'      => $closest,
        'relationship' => (string)$closest[0]['relation'],
        'min_total'    => $minTotal,
        'common_count' => count($ancestors),
    ];
}

/** Tab-Leiste fuer die DNA-Seiten. */
function dna_tabs_html(string $activeTab): string
{
    $tabs = [
        'tests'   => ['dna.php', '&#129516;', L('dna.tab_tests')],
        'matches' => ['dna_matches.php', '&#128279;', L('dna.tab_matches')],
        'chromosomes' => ['dna_chromosomes.php', '&#129516;', L('dna.tab_chromosomes')],
    ];
    if (is_editor()) {
        $tabs['import'] = ['dna_import.php', '&#11015;', L('dna.tab_import')];
    }
    $html = '<div class="gw-tabs">';
    foreach ($tabs as $key => $tab) {
        $cls = 'gw-tab' . ($key === $activeTab ? ' active' : '');
        $html .= '<a class="' . $cls . '" href="' . e($tab[0]) . '">' . $tab[1] . ' ' . e($tab[2]) . '</a>';
    }
    return $html . '</div>';
}

/* ============================================================
 * DNA-Segmente, Chromosomenbrowser und Match-Cluster
 * ============================================================ */

/** Gueltige Chromosomen (1-22, X, Y). */
function dna_chromosomes(): array
{
    $out = [];
    for ($i = 1; $i <= 22; $i++) {
        $out[] = (string)$i;
    }
    $out[] = 'X';
    $out[] = 'Y';
    return $out;
}

/** Ungefaehre Chromosomenlaengen (Mbp, GRCh37) fuer die Darstellung. */
function dna_chromosome_lengths(): array
{
    return [
        '1' => 249, '2' => 243, '3' => 198, '4' => 191, '5' => 181,
        '6' => 171, '7' => 159, '8' => 146, '9' => 141, '10' => 136,
        '11' => 135, '12' => 134, '13' => 115, '14' => 107, '15' => 102,
        '16' => 90, '17' => 83, '18' => 80, '19' => 59, '20' => 64,
        '21' => 48, '22' => 51, 'X' => 156, 'Y' => 59,
    ];
}

function dna_segments_for_match(PDO $pdo, int $matchId): array
{
    if ($matchId <= 0) {
        return [];
    }
    dna_ensure_schema($pdo);
    $st = $pdo->prepare(
        "SELECT * FROM dna_segments WHERE match_id = ?
          ORDER BY FIELD(chromosome, '1','2','3','4','5','6','7','8','9','10','11','12','13','14','15','16','17','18','19','20','21','22','X','Y'), start_pos, end_pos"
    );
    $st->execute([$matchId]);
    return $st->fetchAll();
}

function dna_segment_add(PDO $pdo, int $matchId, array $input): array
{
    dna_ensure_schema($pdo);
    $errors = [];
    $match = dna_match_by_id($pdo, $matchId);
    if (!$match) {
        return ['id' => 0, 'errors' => [L('dna.err_not_found')]];
    }
    $chrom = strtoupper(trim((string)($input['chromosome'] ?? '')));
    if (!in_array($chrom, dna_chromosomes(), true)) {
        $errors[] = L('dna.err_chromosome');
    }
    $start = (int)($input['start_pos'] ?? 0);
    $end = (int)($input['end_pos'] ?? 0);
    if ($start <= 0 || $end <= $start || $end > 400000000) {
        $errors[] = L('dna.err_segment_range');
    }
    $cmRaw = trim((string)($input['cm'] ?? ''));
    $cm = null;
    if ($cmRaw !== '') {
        [$cmVal, $cmInvalid] = dna_parse_decimal($cmRaw, 100000.0);
        if ($cmInvalid) {
            $errors[] = L('dna.err_shared_cm');
        } else {
            $cm = $cmVal;
        }
    }
    if ($errors) {
        return ['id' => 0, 'errors' => $errors];
    }
    $st = $pdo->prepare('INSERT INTO dna_segments (match_id, chromosome, start_pos, end_pos, cm, notes) VALUES (?, ?, ?, ?, ?, ?)');
    $st->execute([$matchId, $chrom, $start, $end, $cm, mb_substr(trim((string)($input['notes'] ?? '')), 0, 255)]);
    if (function_exists('app_cache_clear')) {
        app_cache_clear();
    }
    return ['id' => (int)$pdo->lastInsertId(), 'errors' => []];
}

function dna_segment_delete(PDO $pdo, int $segmentId, int $matchId): bool
{
    dna_ensure_schema($pdo);
    $st = $pdo->prepare('DELETE FROM dna_segments WHERE id = ? AND match_id = ?');
    $st->execute([$segmentId, $matchId]);
    if ($st->rowCount() > 0) {
        if (function_exists('app_cache_clear')) {
            app_cache_clear();
        }
        return true;
    }
    return false;
}

/** Segmente aller Matches gruppiert nach Chromosom (optional Test-Filter). */
function dna_chromosome_data(PDO $pdo, int $testId = 0, string $chromosome = ''): array
{
    dna_ensure_schema($pdo);
    $sql = 'SELECT s.*, m.name AS match_name, m.shared_cm, m.person_id AS match_person_id, m.test_id,
                   t.name AS test_name, t.person_id AS test_person_id
              FROM dna_segments s
              JOIN dna_matches m ON m.id = s.match_id
              JOIN dna_tests t ON t.id = m.test_id';
    $where = [];
    $params = [];
    if ($testId > 0) {
        $where[] = 'm.test_id = ?';
        $params[] = $testId;
    }
    $chromosome = strtoupper(trim($chromosome));
    if ($chromosome !== '' && in_array($chromosome, dna_chromosomes(), true)) {
        $where[] = 's.chromosome = ?';
        $params[] = $chromosome;
    }
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= " ORDER BY FIELD(s.chromosome, '1','2','3','4','5','6','7','8','9','10','11','12','13','14','15','16','17','18','19','20','21','22','X','Y'), s.start_pos, s.id";
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $out = [];
    foreach ($st->fetchAll() as $row) {
        $out[(string)$row['chromosome']][] = $row;
    }
    return $out;
}

/**
 * Match-Cluster: gruppiert Matches nach naechstem gemeinsamen Vorfahren
 * (bzw. Nachname/Unzugeordnet), mit Anzahl und cM-Summe.
 */
function dna_match_clusters(PDO $pdo, int $testId = 0): array
{
    dna_ensure_schema($pdo);
    $sql = 'SELECT m.*, t.name AS test_name, t.person_id AS test_person_id
              FROM dna_matches m
              JOIN dna_tests t ON t.id = m.test_id';
    $params = [];
    if ($testId > 0) {
        $sql .= ' WHERE m.test_id = ?';
        $params[] = $testId;
    }
    $sql .= ' ORDER BY m.name, m.id';
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $clusters = [];
    foreach ($st->fetchAll() as $m) {
        $label = '';
        $clusterId = '';
        $type = 'unknown';
        if (!empty($m['person_id']) && !empty($m['test_person_id'])) {
            $common = dna_common_ancestors($pdo, (int)$m['test_person_id'], (int)$m['person_id']);
            if (!empty($common['closest'])) {
                $anc = $common['closest'][0];
                $label = (string)$anc['name'];
                $clusterId = 'anc:' . (int)$anc['id'];
                $type = 'ancestor';
            } elseif (!empty($common['ancestors'])) {
                $anc = $common['ancestors'][0];
                $label = (string)$anc['name'];
                $clusterId = 'anc:' . (int)$anc['id'];
                $type = 'ancestor';
            }
        }
        if ($clusterId === '') {
            $n = trim((string)$m['name']);
            $parts = preg_split('/\s+/', $n) ?: [];
            $surname = count($parts) > 0 ? (string)end($parts) : '';
            if ($surname !== '') {
                $label = L('dna.cluster_name', $surname);
                $clusterId = 'name:' . mb_strtolower($surname);
                $type = 'name';
            } else {
                $label = L('dna.cluster_unassigned');
                $clusterId = 'unknown';
            }
        }
        if (!isset($clusters[$clusterId])) {
            $clusters[$clusterId] = [
                'id' => $clusterId, 'label' => $label, 'type' => $type,
                'count' => 0, 'total_cm' => 0.0, 'matches' => [],
            ];
        }
        $clusters[$clusterId]['count']++;
        $clusters[$clusterId]['total_cm'] += (float)($m['shared_cm'] ?? 0);
        $clusters[$clusterId]['matches'][] = [
            'id' => (int)$m['id'], 'name' => (string)$m['name'],
            'shared_cm' => $m['shared_cm'], 'test_name' => (string)$m['test_name'],
        ];
    }
    usort($clusters, static function (array $a, array $b): int {
        return [$b['count'], $b['total_cm'], $a['label']] <=> [$a['count'], $a['total_cm'], $b['label']];
    });
    return array_values($clusters);
}
/** CSV-Export aller DNA-Segmente (optional nach Test/Chromosom gefiltert). */
function dna_segments_csv(PDO $pdo, int $testId = 0, string $chromosome = ''): string
{
    $byChr = dna_chromosome_data($pdo, $testId, $chromosome);
    $fh = fopen('php://temp', 'w+b');
    if ($fh === false) {
        return '';
    }
    fputcsv($fh, ['test', 'match', 'chromosome', 'start_bp', 'end_bp', 'cm', 'notes'], ';', '"', '');
    foreach ($byChr as $rows) {
        foreach ($rows as $r) {
            fputcsv($fh, [
                (string)$r['test_name'], (string)$r['match_name'], (string)$r['chromosome'],
                (int)$r['start_pos'], (int)$r['end_pos'],
                $r['cm'] !== null ? dna_format_cm($r['cm']) : '', (string)($r['notes'] ?? ''),
            ], ';', '"', '');
        }
    }
    rewind($fh);
    $csv = (string)stream_get_contents($fh);
    fclose($fh);
    return $csv;
}

/** CSV-Export der Match-Cluster. */
function dna_clusters_csv(PDO $pdo, int $testId = 0): string
{
    $clusters = dna_match_clusters($pdo, $testId);
    $fh = fopen('php://temp', 'w+b');
    if ($fh === false) {
        return '';
    }
    fputcsv($fh, ['cluster', 'type', 'matches', 'total_cm', 'members'], ';', '"', '');
    foreach ($clusters as $cl) {
        $names = [];
        foreach ((array)$cl['matches'] as $m) {
            $names[] = (string)$m['name'];
        }
        fputcsv($fh, [
            (string)$cl['label'], (string)$cl['type'], (int)$cl['count'],
            str_replace('.', ',', (string)round((float)$cl['total_cm'], 2)), implode('; ', $names),
        ], ';', '"', '');
    }
    rewind($fh);
    $csv = (string)stream_get_contents($fh);
    fclose($fh);
    return $csv;
}

/**
 * Gemeinsame Matches zu einem Match: gleicher Cluster (gemeinsamer Vorfahre
 * bzw. Nachname) und/oder ueberlappende DNA-Segmente.
 */
function dna_shared_matches(PDO $pdo, int $matchId): array
{
    dna_ensure_schema($pdo);
    $match = dna_match_by_id($pdo, $matchId);
    if (!$match) {
        return [];
    }
    $out = [];
    foreach (dna_match_clusters($pdo, (int)$match['test_id']) as $cl) {
        $contains = false;
        foreach ($cl['matches'] as $m) {
            if ((int)$m['id'] === $matchId) {
                $contains = true;
                break;
            }
        }
        if (!$contains) {
            continue;
        }
        foreach ($cl['matches'] as $m) {
            $mid = (int)$m['id'];
            if ($mid === $matchId) {
                continue;
            }
            if (!isset($out[$mid])) {
                $out[$mid] = [
                    'id' => $mid, 'name' => (string)$m['name'],
                    'shared_cm' => $m['shared_cm'], 'test_name' => (string)$m['test_name'],
                    'reasons' => [],
                ];
            }
            $out[$mid]['reasons'][] = 'cluster:' . (string)$cl['label'];
        }
    }
    try {
        $st = $pdo->prepare(
            'SELECT DISTINCT m.id, m.name, m.shared_cm, t.name AS test_name, s2.chromosome
               FROM dna_segments s1
               JOIN dna_segments s2 ON s2.chromosome = s1.chromosome AND s2.match_id <> s1.match_id
                    AND s2.start_pos < s1.end_pos AND s2.end_pos > s1.start_pos
               JOIN dna_matches m ON m.id = s2.match_id
               JOIN dna_tests t ON t.id = m.test_id
              WHERE s1.match_id = ? AND m.test_id = ?
              ORDER BY m.name, m.id'
        );
        $st->execute([$matchId, (int)$match['test_id']]);
        foreach ($st->fetchAll() as $r) {
            $mid = (int)$r['id'];
            if (!isset($out[$mid])) {
                $out[$mid] = [
                    'id' => $mid, 'name' => (string)$r['name'],
                    'shared_cm' => $r['shared_cm'], 'test_name' => (string)$r['test_name'],
                    'reasons' => [],
                ];
            }
            $reason = 'segment:' . (string)$r['chromosome'];
            if (!in_array($reason, $out[$mid]['reasons'], true)) {
                $out[$mid]['reasons'][] = $reason;
            }
        }
    } catch (Throwable $e) {
        // Segmenttabelle fehlt in alten Installationen
    }
    // Gemeinsame Matches aus CSV-Import (Spalte shared_with), symmetrisch ausgewertet
    try {
        require_once __DIR__ . '/dna_import_lib.php';
        $all = $pdo->prepare('SELECT id, name, shared_cm, shared_with FROM dna_matches WHERE test_id = ?');
        $all->execute([(int)$match['test_id']]);
        $rows = $all->fetchAll();
        $byName = [];
        $selfNorm = function_exists('dna_import_normalize_name')
            ? dna_import_normalize_name((string)$match['name'])
            : mb_strtolower(trim((string)$match['name']));
        foreach ($rows as $r) {
            $nn = function_exists('dna_import_normalize_name')
                ? dna_import_normalize_name((string)$r['name'])
                : mb_strtolower(trim((string)$r['name']));
            if ($nn !== '') {
                $byName[$nn][] = (int)$r['id'];
            }
        }
        $splitNames = static function (string $raw): array {
            if (function_exists('dna_import_split_shared')) {
                return dna_import_split_shared($raw);
            }
            return [];
        };
        $ownNames = $splitNames((string)($match['shared_with'] ?? ''));
        $ownNorm = [];
        foreach ($ownNames as $sn) {
            $ownNorm[] = function_exists('dna_import_normalize_name')
                ? dna_import_normalize_name($sn) : mb_strtolower(trim($sn));
        }
        foreach ($rows as $r) {
            $rid = (int)$r['id'];
            if ($rid === $matchId) {
                continue;
            }
            $otherNorm = function_exists('dna_import_normalize_name')
                ? dna_import_normalize_name((string)$r['name'])
                : mb_strtolower(trim((string)$r['name']));
            $linked = in_array($otherNorm, $ownNorm, true);
            if (!$linked) {
                foreach ($splitNames((string)($r['shared_with'] ?? '')) as $sn) {
                    $sn = function_exists('dna_import_normalize_name')
                        ? dna_import_normalize_name($sn) : mb_strtolower(trim($sn));
                    if ($sn === $selfNorm) {
                        $linked = true;
                        break;
                    }
                }
            }
            if (!$linked) {
                continue;
            }
            if (!isset($out[$rid])) {
                $out[$rid] = [
                    'id' => $rid, 'name' => (string)$r['name'],
                    'shared_cm' => $r['shared_cm'], 'test_name' => (string)$match['test_name'],
                    'reasons' => [],
                ];
            }
            if (!in_array('import', $out[$rid]['reasons'], true)) {
                $out[$rid]['reasons'][] = 'import';
            }
        }
    } catch (Throwable $e) {
        // Spalte shared_with fehlt in alten Installationen
    }
    $list = array_values($out);
    usort($list, static function (array $a, array $b): int {
        return [(float)($b['shared_cm'] ?? 0), $a['name']] <=> [(float)($a['shared_cm'] ?? 0), $b['name']];
    });
    return $list;
}