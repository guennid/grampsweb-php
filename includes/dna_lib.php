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
    ];
    $html = '<div class="gw-tabs">';
    foreach ($tabs as $key => $tab) {
        $cls = 'gw-tab' . ($key === $activeTab ? ' active' : '');
        $html .= '<a class="' . $cls . '" href="' . e($tab[0]) . '">' . $tab[1] . ' ' . e($tab[2]) . '</a>';
    }
    return $html . '</div>';
}
