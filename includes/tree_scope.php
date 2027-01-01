<?php
/**
 * Gemeinsamer Personen-Scope fuer Zeitleiste und Lebensdauern:
 * die Menge der Personen, die zu einer Hauptperson in den gewaehlten
 * Generationen gehoeren — abhaengig von der Stammbaum-Ansicht (anc, desc,
 * hour, rel, fan). Gesteuert ueber die Tab-Parameter ?id=&gen=&view=;
 * gen=0 bedeutet "alle Generationen".
 *
 * Wird von timeline.php und lifespans.php eingebunden. Die Funktionen
 * heizen tl_* (timeline), damit bestehende Tests funktionieren.
 */

/** Hauptperson: ?id, sonst derselbe Default wie tree.php (is_main, dann erste Person) */
function tl_main_person(PDO $pdo, int $pid): ?array
{
    $cols = 'id, prefix, given_name, surname, birth_date, death_date, death_date_raw';
    $priv = is_privacy_restricted() ? ' AND NOT ' . privacy_living_sql('') : '';
    if ($pid > 0) {
        $stmt = $pdo->prepare("SELECT $cols FROM people WHERE id = ?$priv");
        $stmt->execute([$pid]);
        $row = $stmt->fetch();
        if ($row) {
            return $row;
        }
    }
    $pid = (int)$pdo->query("SELECT id FROM people WHERE is_main = 1$priv LIMIT 1")->fetchColumn();
    if (!$pid) {
        $pid = (int)$pdo->query("SELECT id FROM people WHERE 1=1$priv ORDER BY surname, given_name LIMIT 1")->fetchColumn();
    }
    if (!$pid) {
        return null;
    }
    $stmt = $pdo->prepare("SELECT $cols FROM people WHERE id = ?$priv");
    $stmt->execute([$pid]);
    return $stmt->fetch() ?: null;
}

/** Eltern eines Kindes (family_children -> families), wie tree_parents() in tree.php */
function tl_parents(PDO $pdo, int $childId): array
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

/** Familien, in denen eine Person Elternteil ist */
function tl_families(PDO $pdo, int $personId): array
{
    static $cache = [];
    if (isset($cache[$personId])) {
        return $cache[$personId];
    }
    $stmt = $pdo->prepare('SELECT id, husband_id, wife_id FROM families
                            WHERE husband_id = ? OR wife_id = ? ORDER BY id');
    $stmt->execute([$personId, $personId]);
    return $cache[$personId] = $stmt->fetchAll();
}

/** Kinder einer Familie */
function tl_children(PDO $pdo, int $familyId): array
{
    static $cache = [];
    if (isset($cache[$familyId])) {
        return $cache[$familyId];
    }
    $stmt = $pdo->prepare('SELECT child_id FROM family_children WHERE family_id = ?');
    $stmt->execute([$familyId]);
    return $cache[$familyId] = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/** IDs der Personen, die in der gewaehlten Stammbaum-Ansicht dargestellt werden.
 *  Zyklensicher ueber $seen; Partner werden mitgezählt, aber nicht weiterverfolgt.
 *  $gen = 0 bedeutet: alle Generationen. */
function tl_scope_ids(PDO $pdo, int $pid, string $view, int $gen): array
{
    $seen = [];
    $lim  = static fn(int $d): bool => $gen === 0 || $d < $gen;

    // Ahnen bis $gen Generationen (Ahnenkarte, Kreisdiagramm, Sanduhr oben)
    $walkAnc = function (int $p, int $d) use (&$walkAnc, &$seen, $pdo, $lim): void {
        if ($p <= 0 || isset($seen[$p])) {
            return;
        }
        $seen[$p] = true;
        if ($lim($d)) {
            [$f, $m] = tl_parents($pdo, $p);
            $walkAnc((int)$f, $d + 1);
            $walkAnc((int)$m, $d + 1);
        }
    };

    // Abkoemmlinge + Partner bis $gen Generationen (Nachkommenbaum, Sanduhr unten)
    $walkDesc = function (int $p, int $d, bool $force = false) use (&$walkDesc, &$seen, $pdo, $lim): void {
        if ($p <= 0 || (!$force && isset($seen[$p]))) {
            return;
        }
        $seen[$p] = true;
        foreach (tl_families($pdo, $p) as $f) {
            foreach (['husband_id', 'wife_id'] as $col) {
                if (!empty($f[$col]) && (int)$f[$col] !== $p) {
                    $seen[(int)$f[$col]] = true;   // Partner gehoert zur Ansicht
                }
            }
            if ($lim($d)) {
                foreach (tl_children($pdo, (int)$f['id']) as $c) {
                    $walkDesc($c, $d + 1);
                }
            }
        }
    };

    if ($view === 'rel') {
        // Beziehungsdiagramm: Hauptperson, Familie, Eltern, Grosseltern,
        // Geschwister (Naeherung an tree_rel, das je nach Daten mehr zeigt)
        $seen[$pid] = true;
        foreach (tl_families($pdo, $pid) as $f) {
            foreach (['husband_id', 'wife_id'] as $col) {
                if (!empty($f[$col]) && (int)$f[$col] !== $pid) {
                    $seen[(int)$f[$col]] = true;
                }
            }
            foreach (tl_children($pdo, (int)$f['id']) as $c) {
                $seen[$c] = true;
            }
        }
        [$f1, $m1] = tl_parents($pdo, $pid);
        foreach (array_filter([(int)$f1, (int)$m1]) as $par) {
            $seen[$par] = true;
            [$gf, $gm] = tl_parents($pdo, $par);
            foreach (array_filter([(int)$gf, (int)$gm]) as $gp) {
                $seen[$gp] = true;
            }
            foreach (tl_families($pdo, $par) as $f) {          // Geschwister / Halbgeschwister
                foreach (tl_children($pdo, (int)$f['id']) as $c) {
                    $seen[$c] = true;
                }
            }
        }
        return array_keys($seen);
    }

    if ($view === 'desc') {
        $walkDesc($pid, 0);
    } else {
        $walkAnc($pid, 0);                       // anc, fan, hour
        if ($view === 'hour') {
            $walkDesc($pid, 0, true);            // force: Person ist ueber Ahnen schon bekannt
        }
    }
    return array_keys($seen);
}