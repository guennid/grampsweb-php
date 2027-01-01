<?php
/**
 * Gemeinsame Datenfunktionen für Stammbaum-Ansichten (Bildschirm und Druck).
 * Werden von tree.php und tree_print.php/tree_print_lib.php genutzt.
 */
require_once __DIR__ . '/functions.php';

/** Eltern eines Kindes ermitteln (Vater, Mutter); bevorzugt die Familie
 *  mit den meisten-eltern-Angaben. */
function tree_parents(PDO $pdo, int $childId): array
{
    static $cache = [];
    if (isset($cache[$childId])) {
        return $cache[$childId];
    }
    $stmt = $pdo->prepare(
        'SELECT f.husband_id, f.wife_id
           FROM family_children fc
           JOIN families f ON f.id = fc.family_id
          WHERE fc.child_id = ?'
    );
    $stmt->execute([$childId]);
    $best = [null, null];
    $bestScore = -1;
    foreach ($stmt->fetchAll() as $row) {
        $score = (int)($row['husband_id'] !== null) + (int)($row['wife_id'] !== null);
        if ($score > $bestScore) {
            $bestScore = $score;
            $best = [$row['husband_id'] ? (int)$row['husband_id'] : null,
                     $row['wife_id']   ? (int)$row['wife_id']   : null];
        }
    }
    return $cache[$childId] = $best;
}

/** Personendaten (für die Karte) laden */
function tree_person(PDO $pdo, ?int $id): ?array
{
    if (!$id) {
        return null;
    }
    static $cache = [];
    if (isset($cache[$id])) {
        return $cache[$id];
    }
    $stmt = $pdo->prepare(
        'SELECT id, gramps_id, given_name, surname, prefix, sex, birth_date, birth_date_raw, death_date, death_date_raw
           FROM people WHERE id = ?'
    );
    $stmt->execute([$id]);
    $row = $stmt->fetch() ?: null;
    return $cache[$id] = $row;
}

/** Kurzname einer Person */
function tree_name(?array $p): string
{
    if (!$p) {
        return L('tree.unknown');
    }
    if (is_privacy_restricted() && person_is_living($p)) {
        return L('privacy.living_person');
    }
    $n = trim($p['prefix'] . ' ' . $p['given_name'] . ' ' . $p['surname']);
    return $n !== '' ? $n : $p['gramps_id'];
}

/**
 * Namenssuche über alle Namen einer Person (auch alternative Namen in
 * person_names). Jedes Suchwort muss irgendwo im Namen vorkommen (Reihenfolge
 * egal), Umlaute werden auch als ae/oe/ue bzw. ue/ae/oe gefunden.
 * Die gemeinsame Suchlogik kommt aus search_like_cond() (functions.php).
 */
function tree_search(PDO $pdo, string $q, int $limit = 20): array
{
    $ft = search_fulltext_query($q);
    if ($ft !== null) {
        $cond   = 'MATCH(pn.prefix, pn.given_names, pn.surname) AGAINST (? IN BOOLEAN MODE)';
        $params = [$ft];
    } else {
        [$cond, $params] = search_like_cond(['pn.prefix', 'pn.given_names', 'pn.surname'], $q);
    }
    if ($cond === '') {
        return [];
    }
    $stmt = $pdo->prepare(
        'SELECT DISTINCT p.id, p.prefix, p.given_name, p.surname, p.birth_date
           FROM person_names pn
           JOIN people p ON p.id = pn.person_id
          WHERE ' . $cond
          . (is_privacy_restricted() ? ' AND NOT ' . privacy_living_sql('p') : '') . '
          ORDER BY p.surname, p.given_name
          LIMIT ' . (int)$limit
    );
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/** Lebensdaten als Untertitel */
function tree_lifespan(?array $p): string
{
    if (!$p) {
        return '';
    }
    if (is_privacy_restricted() && person_is_living($p)) {
        return '';
    }
    $b = $p['birth_date'] ?: ($p['birth_date_raw'] ?? '');
    $d = $p['death_date'] ?: ($p['death_date_raw'] ?? '');
    if ($b === '' && $d === '') {
        return '';
    }
    return ($b !== '' ? fmt_date($b) : '?') . '-' . ($d !== '' ? fmt_date($d) : '?');
}

/** Lebende Person: es ist kein Todesdatum (und kein Todestext) bekannt */
function tree_is_living(?array $p): bool
{
    return $p !== null
        && empty($p['death_date'])
        && empty($p['death_date_raw'] ?? '');
}

/** Erstes Bild-Medium einer Person (wie im Original: runder Avatar) */
function tree_photo(PDO $pdo, ?array $p): ?string
{
    if (!$p) {
        return null;
    }
    if (is_privacy_restricted() && person_is_living($p)) {
        return null;
    }
    static $cache = null;
    $id = (int)$p['id'];
    if ($cache === null) {
        // Einmalig alle Bild-Medien laden statt einer Query pro Baumknoten.
        $cache = [];
        $stmt = $pdo->query(
            "SELECT person_id, file_name FROM media
              WHERE person_id IS NOT NULL AND mime_type LIKE 'image/%'
              ORDER BY gramps_id"
        );
        foreach ($stmt->fetchAll() as $m) {
            $pid = (int)$m['person_id'];
            if (array_key_exists($pid, $cache)) {
                continue; // erstes Bild je Person zaehlt (wie ORDER BY gramps_id LIMIT 1)
            }
            $f = (string)$m['file_name'];
            $cache[$pid] = ($f !== '' && is_file(__DIR__ . '/../assets/media/' . $f)) ? $f : null;
        }
    }
    return $cache[$id] ?? null;
}

/** Familien einer Person (als Ehemann oder Ehefrau), inkl. Partner-IDs */
function tree_families(PDO $pdo, int $personId): array
{
    static $cache = [];
    if (isset($cache[$personId])) {
        return $cache[$personId];
    }
    $stmt = $pdo->prepare(
        'SELECT id, husband_id, wife_id FROM families
          WHERE husband_id = ? OR wife_id = ?
          ORDER BY (marriage_date IS NULL OR marriage_date = ""), marriage_date, id'
    );
    $stmt->execute([$personId, $personId]);
    return $cache[$personId] = $stmt->fetchAll();
}

/** Kinder einer Familie (nach Geburtsdatum, Unbekannte danach alphabetisch) */
function tree_children(PDO $pdo, int $familyId): array
{
    static $cache = [];
    if (isset($cache[$familyId])) {
        return $cache[$familyId];
    }
    $stmt = $pdo->prepare(
        'SELECT p.id FROM family_children fc
          JOIN people p ON p.id = fc.child_id
          WHERE fc.family_id = ?
          ORDER BY (p.birth_date IS NULL OR p.birth_date = ""), p.birth_date, p.surname, p.given_name'
    );
    $stmt->execute([$familyId]);
    return $cache[$familyId] = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/** Partner + Kinder-IDs einer Person (für Nachkommen-Ansichten) */
function tree_hour_family(PDO $pdo, int $pid, bool $recurse): array
{
    $spouses = [];
    $childIds = [];
    if ($recurse) {
        foreach (tree_families($pdo, $pid) as $f) {
            $spouseId = (int)$f['husband_id'] === $pid
                ? (int)($f['wife_id'] ?? 0)
                : (int)($f['husband_id'] ?? 0);
            if ($spouseId && $spouseId !== $pid) {
                $spouses[$spouseId] = true;
            }
            foreach (tree_children($pdo, (int)$f['id']) as $cid) {
                if ($cid !== $pid) {
                    $childIds[$cid] = true;
                }
            }
        }
    }
    return [array_keys($spouses), array_keys($childIds)];
}

/** Familien, in denen eine Person KIND ist (families-Zeilen) */
function tree_rel_parent_fams(PDO $pdo, int $pid): array
{
    static $cache = [];
    if (isset($cache[$pid])) {
        return $cache[$pid];
    }
    $stmt = $pdo->prepare(
        'SELECT f.id, f.husband_id, f.wife_id
           FROM family_children fc
           JOIN families f ON f.id = fc.family_id
          WHERE fc.child_id = ? ORDER BY f.id'
    );
    $stmt->execute([$pid]);
    return $cache[$pid] = $stmt->fetchAll();
}
