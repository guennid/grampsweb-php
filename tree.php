<?php
/**
 * Stammbaum (Ahnenkarte / Nachkommenbaum)
 * Aufruf: tree.php?id=<person>  oder  tree.php?gid=<Gramps-ID>
 *         tree.php?gen=1..10 oder 0 (Alle — bis zum letzten bekannten
 *         Ahnen/Nachkommen) (Anzahl Generationen, Standard 4)
 *         tree.php?view=anc|desc|hour|rel|fan (Ahnen, Nachkommen, Sanduhr, Beziehung)
 *         tree.php?dir=h|v (Darstellungsrichtung, nur für anc/desc sinnvoll:
 *         h = links→rechts, v = Ahnenkarte unten→oben bzw. Nachkommen oben→unten)
 *         tree.php?q=<Suchbegriff> (Personensuche zur Auswahl)
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/detail_helpers.php';
require_login();

/** Generationen: 1..10 oder 0 = Alle. Bei 0 endet die Rekursion, wenn
 *  keine bekannten Eltern/Kinder mehr folgen ($path verhindert Zyklen). */
$genArg = (int)($_GET['gen'] ?? 4);
$gen    = $genArg === 0 ? 0 : min(10, max(1, $genArg));

/** Ansichts-Typ: 'anc' = Ahnenkarte, 'desc' = Nachkommenbaum, 'hour' = Sanduhr-Diagramm, 'rel' = Beziehungsdiagramm */
$viewArg = (string)($_GET['view'] ?? '');
$treeView = in_array($viewArg, ['desc', 'hour', 'rel', 'fan'], true) ? $viewArg : 'anc';

/** Darstellungsrichtung: 'h' = waagerecht (links → rechts), 'v' = senkrecht.
 *  Sinnvoll nur bei Ahnenkarte ('v' = unten → oben) und Nachkommenbaum
 *  ('v' = oben → unten); alle anderen Ansichten bleiben waagerecht. */
$treeDir = (($_GET['dir'] ?? '') === 'v') ? 'v' : 'h';
$dirClass = ($treeDir === 'v' && in_array($treeView, ['anc', 'desc'], true))
    ? ($treeView === 'anc' ? ' gw-anc-v' : ' gw-desc-v')
    : '';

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
    [$cond, $params] = search_like_cond(['CONCAT_WS(" ", pn.prefix, pn.given_names, pn.surname)'], $q);
    if ($cond === '') {
        return [];
    }
    $stmt = $pdo->prepare(
        'SELECT DISTINCT p.id, p.prefix, p.given_name, p.surname, p.birth_date
           FROM person_names pn
           JOIN people p ON p.id = pn.person_id
          WHERE ' . $cond . '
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
    $b = $p['birth_date'] ?: ($p['birth_date_raw'] ?? '');
    $d = $p['death_date'] ?: ($p['death_date_raw'] ?? '');
    if ($b === '' && $d === '') {
        return '';
    }
    return ($b !== '' ? fmt_date($b) : '?') . '–' . ($d !== '' ? fmt_date($d) : '?');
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
    static $cache = [];
    $id = (int)$p['id'];
    if (array_key_exists($id, $cache)) {
        return $cache[$id];
    }
    $stmt = $pdo->prepare(
        "SELECT file_name FROM media
          WHERE person_id = ? AND mime_type LIKE 'image/%'
          ORDER BY gramps_id LIMIT 1"
    );
    $stmt->execute([$id]);
    $f = $stmt->fetchColumn();
    return $cache[$id] = ($f && is_file(__DIR__ . '/assets/media/' . $f)) ? (string)$f : null;
}

/** Personen-Karte im Gramps-Web-Stil: Avatar + Name + * / †-Datumszeilen.
 *  Klick auf die Karte macht die Person zur Hauptperson der Ahnenkarte
 *  (wie im Original); das kleine Symbol rechts öffnet das Profil. */
function tree_card(PDO $pdo, ?array $p, bool $center, bool $chev, int $gen): string
{
    global $treeView, $treeDir;
    if (!$p) {
        return '<div class="gw-card gw-unknown">'
             . '<div class="gw-avatar">?</div>'
             . '<div class="gw-cardinfo"><div class="gw-name">' . e(L('tree.unknown')) . '</div></div>'
             . '</div>';
    }
    $photo = tree_photo($pdo, $p);
    $initial = mb_strtoupper(mb_substr(trim($p['given_name'] . ' ' . $p['surname']), 0, 1));
    $avatar = $photo !== null
        ? '<div class="gw-avatar"><img src="assets/media/' . e($photo) . '" alt=""></div>'
        : '<div class="gw-avatar">' . e($initial !== '' ? $initial : '?') . '</div>';

    $b = $p['birth_date'] ?: ($p['birth_date_raw'] ?? '');
    $d = $p['death_date'] ?: ($p['death_date_raw'] ?? '');
    $dates = '';
    if ($b !== '') {
        $dates .= '<div class="gw-dates">* ' . e(fmt_date($b)) . '</div>';
    }
    if ($d !== '') {
        $dates .= '<div class="gw-dates">&dagger; ' . e(fmt_date($d)) . '</div>';
    }

    $cls = 'gw-card'
         . (tree_is_living($p) ? ' gw-living' : '')
         . ($center ? ' gw-center' : '');
    $pid = (int)$p['id'];
    $name = e(tree_name($p));

    return '<div class="' . $cls . '">'
         . '<a class="gw-main" href="tree.php?id=' . $pid . '&gen=' . $gen . '&view=' . e($treeView) . '&dir=' . e($treeDir) . '"'
         .   ' title="' . e(L('tree.show_main', tree_name($p))) . '">'
         .   $avatar
         .   '<div class="gw-cardinfo">'
         .     '<div class="gw-name">' . $name . '</div>'
         .     $dates
         .   '</div>'
         .   ($chev ? '<span class="gw-chev">&rsaquo;</span>' : '')
         . '</a>'
         . '<a class="gw-profile" href="person.php?id=' . $pid . '" title="' . e(L('tree.open_profile')) . '"'
         .   ' aria-label="' . e(L('tree.open_profile_of', tree_name($p))) . '">&#128100;</a>'
         . '</div>';
}

/** Ein Ahnen-Knoten (rekursiv: rechts die Eltern, deren Ahnen, ...) */
function tree_box(PDO $pdo, ?array $person, int $depth, int $maxGen, array $path): string
{
    $pid     = $person ? (int)$person['id'] : 0;
    $recurse = $pid !== 0 && ($maxGen === 0 || $depth < $maxGen) && !in_array($pid, $path, true);
    [$fatherId, $motherId] = $recurse ? tree_parents($pdo, $pid) : [null, null];
    $recurse = $recurse && ($fatherId || $motherId);

    $card = tree_card($pdo, $person, $depth === 1, $recurse, $maxGen);

    if (!$recurse) {
        return '<div class="gw-node">' . $card . '</div>';
    }

    $newPath = $path;
    $newPath[] = $pid;

    return '<div class="gw-node">' . $card
        . '<div class="gw-branch">'
        . '<div class="gw-parent">' . tree_box($pdo, tree_person($pdo, $fatherId), $depth + 1, $maxGen, $newPath) . '</div>'
        . '<div class="gw-parent">' . tree_box($pdo, tree_person($pdo, $motherId), $depth + 1, $maxGen, $newPath) . '</div>'
        . '</div>'
        . '</div>';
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

/** Ein Nachkommen-Knoten (Nachkommenbaum, horizontal wie in Gramps Web):
 *  Person + Partner untereinander, die Kinder verzweigen nach rechts. */
function tree_desc_box(PDO $pdo, ?array $person, int $depth, int $maxGen, array $path): string
{
    $pid = $person ? (int)$person['id'] : 0;
    if ($pid === 0) {
        return '<div class="gw-node">' . tree_card($pdo, null, false, false, $maxGen) . '</div>';
    }
    $recurse = ($maxGen === 0 || $depth < $maxGen) && !in_array($pid, $path, true);

    // Partner und Kinder aus allen eigenen Familien sammeln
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
    $spouses  = array_keys($spouses);
    $childIds = array_keys($childIds);

    $card = tree_card($pdo, $person, $depth === 1, (bool)$childIds, $maxGen);

    // Personenblock: die Person + ihre Partner (untereinander, wie im Original)
    $couple = '<div class="gw-couple">' . $card;
    foreach ($spouses as $sid) {
        $couple .= tree_card($pdo, tree_person($pdo, $sid), false, false, $maxGen);
    }
    $couple .= '</div>';

    if (!$childIds) {
        return '<div class="gw-node">' . $couple . '</div>';
    }

    $newPath = $path;
    $newPath[] = $pid;

    // Kinder verzweigen waagerecht nach rechts
    $branch = '';
    foreach ($childIds as $cid) {
        $branch .= '<div class="gw-parent">'
                 . tree_desc_box($pdo, tree_person($pdo, $cid), $depth + 1, $maxGen, $newPath)
                 . '</div>';
    }

    return '<div class="gw-node">' . $couple
        . '<div class="gw-branch">' . $branch . '</div>'
        . '</div>';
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

/** Sanduhr-Diagramm, Ahnen-Teil (rekursiv nach oben): liefert die Ahnen
 *  über der Person, deren Karte steht am Ende (zentrale Person). */
function tree_hour_anc(PDO $pdo, ?array $person, int $depth, int $maxGen, array $path): string
{
    $pid     = $person ? (int)$person['id'] : 0;
    $recurse = $pid !== 0 && ($maxGen === 0 || $depth < $maxGen) && !in_array($pid, $path, true);
    [$fatherId, $motherId] = $recurse ? tree_parents($pdo, $pid) : [null, null];
    $hasParents = (bool)($fatherId || $motherId);
    $card = tree_card($pdo, $person, $depth === 1, false, $maxGen);

    if (!$hasParents) {
        return '<div class="hg-node">' . $card . '</div>';
    }
    $newPath = $path;
    $newPath[] = $pid;

    return '<div class="hg-node">'
        . '<div class="hg-up">'
        . '<div class="hg-parent">' . tree_hour_anc($pdo, tree_person($pdo, $fatherId), $depth + 1, $maxGen, $newPath) . '</div>'
        . '<div class="hg-parent">' . tree_hour_anc($pdo, tree_person($pdo, $motherId), $depth + 1, $maxGen, $newPath) . '</div>'
        . '</div>'
        . '<div class="hg-stem"></div>'
        . '<div class="hg-here">' . $card . '</div>'
        . '</div>';
}

/** Sanduhr-Diagramm, Nachkommen-Teil eines Kindes: Kind + Partner,
 *  darunter dessen Kinder (Generationen wachsen nach unten). */
function tree_hour_desc(PDO $pdo, ?array $person, int $depth, int $maxGen, array $path): string
{
    $pid = $person ? (int)$person['id'] : 0;
    if ($pid === 0) {
        return '<div class="hg-node">' . tree_card($pdo, null, false, false, $maxGen) . '</div>';
    }
    [$spouses, $childIds] = tree_hour_family($pdo, $pid, ($maxGen === 0 || $depth < $maxGen) && !in_array($pid, $path, true));

    $couple = '<div class="hg-couple">' . tree_card($pdo, $person, false, false, $maxGen);
    foreach ($spouses as $sid) {
        $couple .= tree_card($pdo, tree_person($pdo, $sid), false, false, $maxGen);
    }
    $couple .= '</div>';

    return '<div class="hg-node">' . $couple . tree_hour_kids($pdo, $person, $depth, $maxGen, $path) . '</div>';
}

/** Sanduhr-Diagramm: Kinderblock einer Person (nach unten), inkl. Stem */
function tree_hour_kids(PDO $pdo, ?array $person, int $depth, int $maxGen, array $path): string
{
    $pid = $person ? (int)$person['id'] : 0;
    if ($pid === 0 || ($maxGen !== 0 && $depth >= $maxGen)) {
        return '';
    }
    [, $childIds] = tree_hour_family($pdo, $pid, true);
    if (!$childIds) {
        return '';
    }
    $newPath = $path;
    $newPath[] = $pid;

    $html = '<div class="hg-stem"></div><div class="hg-down">';
    foreach ($childIds as $cid) {
        $html .= '<div class="hg-kid">'
               . tree_hour_desc($pdo, tree_person($pdo, $cid), $depth + 1, $maxGen, $newPath)
               . '</div>';
    }
    return $html . '</div>';
}

/** Sanduhr-Diagramm: zentrale Person, Ahnen oben, Nachkommen unten */
function tree_hour(PDO $pdo, ?array $person, int $maxGen): string
{
    if (!$person) {
        return '<div class="hg">' . tree_hour_anc($pdo, null, 1, $maxGen, []) . '</div>';
    }
    return '<div class="hg">'
        . tree_hour_anc($pdo, $person, 1, $maxGen, [])
        . tree_hour_kids($pdo, $person, 1, $maxGen, [])
        . '</div>';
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

/** Beziehungsdiagramm: zentrale Person, Verwandte als Karten um sie herum,
 *  Linien als SVG (grau = Eltern-Kind, rot = Partnerschaft).
 *  Layout: Eltern oben, Geschwister links, Partner rechts,
 *  Kinder unten, Enkel ganz unten, Großeltern oben außen. */
function tree_rel(PDO $pdo, ?array $person, int $gen): string
{
    if (!$person) {
        return '<div style="text-align:center;padding:30px">' . tree_card($pdo, null, false, false, $gen) . '</div>';
    }
    $cid = (int)$person['id'];

    /** Namen für die Anordnung (alphabetisch) */
    $byName = function (array $ids) use ($pdo): array {
        usort($ids, fn($a, $b) => strcmp(tree_name(tree_person($pdo, $a)), tree_name(tree_person($pdo, $b))));
        return $ids;
    };

    // ---- Familienzeilen sammeln (dedupliziert) ----
    $fams = [];
    $addFam = function (array $row) use (&$fams): void { $fams[(int)$row['id']] = $row; };
    foreach (tree_families($pdo, $cid) as $f) {
        $addFam($f);
    }
    foreach (tree_rel_parent_fams($pdo, $cid) as $f) {
        $addFam($f);
    }
    [$fatherId, $motherId] = tree_parents($pdo, $cid);
    foreach (array_filter([(int)$fatherId, (int)$motherId]) as $q) {
        foreach (tree_rel_parent_fams($pdo, $q) as $f) {
            $addFam($f);
        }
    }
    $childP = [];
    foreach (tree_families($pdo, $cid) as $f) {
        foreach (tree_children($pdo, (int)$f['id']) as $ch) {
            $childP[$ch] = true;
        }
    }
    foreach (array_keys($childP) as $ch) {
        foreach (tree_families($pdo, (int)$ch) as $f) {
            $addFam($f);
        }
    }

    // ---- Rollen ermitteln ----
    $spouseP = [];
    foreach (tree_families($pdo, $cid) as $f) {
        $h = (int)($f['husband_id'] ?? 0);
        $w = (int)($f['wife_id'] ?? 0);
        if ($h === $cid && $w) { $spouseP[$w] = true; }
        if ($w === $cid && $h) { $spouseP[$h] = true; }
    }
    $sibling = [];
    foreach (tree_rel_parent_fams($pdo, $cid) as $f) {
        foreach (tree_children($pdo, (int)$f['id']) as $ch) {
            if ($ch !== $cid) { $sibling[$ch] = true; }
        }
    }
    $spouseC = [];   // Kind => dessen Partner
    $gcByChild = []; // Kind => Enkel
    foreach (array_keys($childP) as $ch) {
        foreach (tree_families($pdo, (int)$ch) as $f) {
            $h = (int)($f['husband_id'] ?? 0);
            $w = (int)($f['wife_id'] ?? 0);
            if ($h === $ch && $w) { $spouseC[$ch] = $w; }
            if ($w === $ch && $h) { $spouseC[$ch] = $h; }
            foreach (tree_children($pdo, (int)$f['id']) as $g) {
                $gcByChild[$ch][] = $g;
            }
        }
    }

    // ---- Positionen vergeben (kompakt, zeilenweise wie in Gramps Web) ----
    // Reihen: Großeltern y=90, Eltern y=240, Mitte y=390, Kinder y=560,
    // Enkel y=710. Paare stehen direkt beieinander.
    $cy = 390;
    $kids = $byName(array_keys($childP));
    $sib  = $byName(array_keys($sibling));
    $kidsTotal = 0;
    foreach ($kids as $ch) {
        $kidsTotal += isset($spouseC[$ch]) ? 460 : 250;
    }
    $leftReq = $sib ? 250 + (count($sib) - 1) * 230 + 105 + 40 : 0;
    $W  = max(1300, $kidsTotal + 640, $leftReq * 2);
    $cx = (int)($W / 2);
    $H  = 790;

    $pos = [$cid => [$cx, $cy]];
    $put = function (int $id, int $x, int $y) use (&$pos): void {
        if (!isset($pos[$id])) { $pos[$id] = [$x, $y]; }
    };

    // Partner direkt rechts neben der Person (bei mehreren gestapelt)
    $sp = $byName(array_keys($spouseP));
    foreach ($sp as $i => $id) {
        $put($id, $cx + 240, (int)round($cy + ($i - (count($sp) - 1) / 2) * 90));
    }
    // Eltern oben, als Paar mittig über der Person
    if ($fatherId && $motherId) {
        $put((int)$fatherId, $cx - 120, 240);
        $put((int)$motherId, $cx + 120, 240);
    } elseif ($fatherId) {
        $put((int)$fatherId, $cx, 240);
    } elseif ($motherId) {
        $put((int)$motherId, $cx, 240);
    }
    // Geschwister links neben der Person
    foreach ($sib as $i => $id) {
        $put($id, $cx - 250 - $i * 230, $cy);
    }
    // Großeltern ganz oben: Vaterseite links, Mutterseite rechts
    foreach ([[ (int)$fatherId, [$cx - 360, $cx - 140] ], [ (int)$motherId, [$cx + 140, $cx + 360] ]] as [$q, $slots]) {
        if (!$q) { continue; }
        foreach (tree_rel_parent_fams($pdo, $q) as $f) {
            foreach ([['husband_id', $slots[0]], ['wife_id', $slots[1]]] as [$key, $x]) {
                $gid = (int)($f[$key] ?? 0);
                if ($gid) { $put($gid, $x, 90); }
            }
        }
    }
    // Kinder + Partner unten: Paare als Duo (Slot 460px), Singles 250px
    $xCur = $cx - (int)round($kidsTotal / 2);
    foreach ($kids as $ch) {
        $hasSp = isset($spouseC[$ch]);
        $slotW = $hasSp ? 460 : 250;
        $slotC = $xCur + (int)round($slotW / 2);
        $xCur += $slotW;
        if ($hasSp) {
            $put($ch, $slotC - 115, 560);
            $put($spouseC[$ch], $slotC + 115, 560);
        } else {
            $put($ch, $slotC, 560);
        }
        $gcs = $byName($gcByChild[$ch] ?? []);
        foreach ($gcs as $j => $g) {
            $put($g, $slotC + (int)round(($j - (count($gcs) - 1) / 2) * 250), 710);
        }
    }
    // Hinweis: Entfernte Verwandte (z.B. Geschwister der Eltern) werden bewusst
    // NICHT mehr über einen Hilfring um die Mitte platziert — das führte zu
    // überlagerten Karten und vielen sich kreuzenden Linien.

    // ---- Verbindungen: orthogonale Linien pro Familie (wie in Gramps Web) ----
    // Vom Mittelpunkt des Elternpaars senkrecht auf einen Quer-Bus, dann
    // senkrecht auf das jeweilige Kind — keine sich kreuzenden Diagonalen.
    $svg = '<svg class="gw-relsvg" width="' . $W . '" height="' . $H . '" aria-hidden="true">';
    $bandOff = [];
    foreach ($fams as $f) {
        $h = (int)($f['husband_id'] ?? 0);
        $w = (int)($f['wife_id'] ?? 0);
        // Partnerschaftslinie (rot) zwischen Partnern
        if ($h && $w && isset($pos[$h], $pos[$w])) {
            [$x1, $y1] = $pos[$h];
            [$x2, $y2] = $pos[$w];
            $svg .= '<line x1="' . $x1 . '" y1="' . $y1 . '" x2="' . $x2 . '" y2="' . $y2 . '" class="rel-spouse"/>';
        }
        // Ankerpunkt: Mittelpunkt der bekannten Partner
        $anchor = [];
        foreach ([$h, $w] as $v) {
            if ($v && isset($pos[$v])) { $anchor[] = $pos[$v]; }
        }
        if (!$anchor) { continue; }
        $ax = (int)round(array_sum(array_column($anchor, 0)) / count($anchor));
        $ay = (int)round(array_sum(array_column($anchor, 1)) / count($anchor));
        $kidPts = [];
        foreach (tree_children($pdo, (int)$f['id']) as $ch) {
            if (isset($pos[$ch])) { $kidPts[] = $pos[$ch]; }
        }
        if (!$kidPts) { continue; }
        // Quer-Bus zwischen Elternreihe und Kinderreihe; Familien in derselben
        // Bandhöhe leicht versetzen, damit sich Linien nicht decken
        $off  = $bandOff[$ay] ?? 0;
        $bandOff[$ay] = $off + 16;
        $by   = (int)round(($ay + $kidPts[0][1]) / 2) + $off;
        foreach ($kidPts as [$kx, $ky]) {
            $svg .= '<polyline points="' . $ax . ',' . $ay . ' ' . $ax . ',' . $by . ' '
                  . $kx . ',' . $by . ' ' . $kx . ',' . $ky . '" class="rel-parent"/>';
        }
    }
    $svg .= '</svg>';

    $nodesHtml = '';
    foreach ($pos as $id => [$x, $y]) {
        $nodesHtml .= '<div class="gw-relnode" style="left:' . $x . 'px;top:' . $y . 'px">'
                    . tree_card($pdo, tree_person($pdo, $id), $id === $cid, false, $gen)
                    . '</div>';
    }

    return '<div class="gw-rel" style="width:' . $W . 'px;height:' . $H . 'px">' . $svg . $nodesHtml . '</div>';
}

/** Fächerdiagramm (Ahnenfan): zentrale Person in der Mitte, Vorfahren als
 *  Sektoren in konzentrischen Ringen — Vaterseite links, Mutterseite rechts.
 *  Jede Generation verdoppelt die Anzahl der Sektoren; Klick öffnet die Person.
 *  Unbekannte Ahnen: grauer Sektor ohne Link (wie in Gramps Web). */
function tree_fan(PDO $pdo, ?array $person, int $gen): string
{
    if (!$person) {
        return '<div style="text-align:center;padding:30px">' . tree_card($pdo, null, false, false, $gen) . '</div>';
    }
    $cid = (int)$person['id'];
    if ($gen === 0) {
        // "Alle": So viele Ringe, wie mindestens einen bekannten Ahnen
        // enthalten — geometrisch begrenzt auf 10 (360° / 2^G Sektoren).
        $gen = 0;
        $cur = [$cid];
        while ($gen < 10) {
            $has  = false;
            $next = [];
            foreach ($cur as $pid) {
                [$f, $m] = $pid ? tree_parents($pdo, $pid) : [null, null];
                $has  = $has || $f !== null || $m !== null;
                $next[] = $f ?: 0;
                $next[] = $m ?: 0;
            }
            if (!$has) {
                break;
            }
            $gen++;
            $cur = $next;
        }
        if ($gen < 1) {
            $gen = 1;
        }
    } else {
        $gen = max(1, min(10, $gen));
    }

    $R0   = 70;                 // Radius des Mittelkreises
    $RW   = 62;                 // Breite eines Ahnenrings
    $maxR = $R0 + $gen * $RW;
    $S    = (int)(2 * ($maxR + 22));
    $cx   = (int)($S / 2);
    $cy   = (int)($S / 2);

    /** Punkt am Bogen: Winkel in Grad gegen den Uhrzeigersinn ab 12 Uhr
     *  (also zur Vaterseite hin links), Radius in Pixeln. */
    $pt = function (float $a, float $r) use ($cx, $cy): array {
        $rad = $a * M_PI / 180.0;
        return [round($cx - $r * sin($rad)), round($cy - $r * cos($rad))];
    };

    /** Namen auf die Sektorenbreite kürzen */
    $cut = function (string $s, int $n): string {
        $s = trim($s);
        if (function_exists('mb_strlen') && mb_strlen($s) > $n) {
            return mb_substr($s, 0, $n - 1) . '...';
        }
        return strlen($s) > $n ? substr($s, 0, $n - 1) . '...' : $s;
    };

    /** Sektor für einen Ahnen-Slot: $g = Generation (1..), $k = Slot-Index,
     *  $pid = Person oder null (unbekannt). */
    $wedge = function (int $g, int $k, ?int $pid) use ($R0, $RW, $pdo, $pt, $cut, $gen): string {
        $span = 360 / (2 ** $g);
        $a1   = $k * $span;
        $a2   = $a1 + $span;
        $rIn  = $R0 + ($g - 1) * $RW + 2;
        $rOut = $R0 + $g * $RW - 2;
        [$x1, $y1] = $pt($a1, $rOut);
        [$x2, $y2] = $pt($a2, $rOut);
        [$x3, $y3] = $pt($a2, $rIn);
        [$x4, $y4] = $pt($a1, $rIn);
        $large = $span > 180 ? 1 : 0;
        $d = 'M' . $x1 . ',' . $y1
           . 'A' . $rOut . ',' . $rOut . ' 0 ' . $large . ' 0 ' . $x2 . ',' . $y2
           . 'L' . $x3 . ',' . $y3
           . 'A' . $rIn . ',' . $rIn . ' 0 ' . $large . ' 1 ' . $x4 . ',' . $y4
           . 'Z';

        $p = $pid ? tree_person($pdo, $pid) : null;
        // Beschriftung längs der Winkelhalbierenden (gedreht, nicht kopfüber)
        $am = ($a1 + $a2) / 2;
        [$tx, $ty] = $pt($am, ($rIn + $rOut) / 2);
        $rad = $am * M_PI / 180.0;
        $rot = rad2deg(atan2(-cos($rad), -sin($rad)));
        if ($rot > 90) {
            $rot -= 180;
        } elseif ($rot < -90) {
            $rot += 180;
        }
        if ($p) {
            $label = $cut(tree_name($p), 9);
            $info  = tree_name($p) . ' · ' . tree_lifespan($p) . ' — ' . L('tree.generation', (string)$g);
            $href  = 'tree.php?id=' . $pid . '&gen=' . $gen . '&view=fan';
            $cls   = 'seg-known';
            $fs    = $g <= 1 ? 13 : ($g <= 2 ? 12 : 11);
        } else {
            $label = $g <= 2 ? L('tree.unknown') : '';
            $info  = L('tree.unknown_ancestor', (string)$g);
            $href  = null;
            $cls   = 'seg-unknown';
            $fs    = $g <= 1 ? 12 : 10;
        }
        $lbl = $label === '' ? ''
             : '<text x="' . $tx . '" y="' . $ty . '" text-anchor="middle" dominant-baseline="middle"'
             . ' font-size="' . $fs . '" transform="rotate(' . round($rot) . ' ' . $tx . ' ' . $ty . ')">'
             . e($label) . '</text>';
        $inner = '<g><title>' . e($info) . '</title>'
               . '<path class="seg ' . $cls . '" d="' . $d . '"/>' . $lbl . '</g>';
        return $href ? '<a href="' . e($href) . '">' . $inner . '</a>' : $inner;
    };

    // Hintergrund + Sektoren Generation für Generation
    $svg = '<svg class="gw-fan" width="' . $S . '" height="' . $S . '" role="img" aria-label="' . e(L('tree.fan_chart')) . '">'
         . '<circle cx="' . $cx . '" cy="' . $cy . '" r="' . ($maxR + 10) . '" fill="#fafbfc"/>';
    $cur = [$cid];
    for ($g = 1; $g <= $gen; $g++) {
        $n = count($cur);
        $nextF = [];
        $nextM = [];
        for ($k = 0; $k < $n; $k++) {
            $pid = $cur[$k];
            [$f, $m] = $pid ? tree_parents($pdo, $pid) : [null, null];
            $svg   .= $wedge($g, $k, $f ? (int)$f : null);          // Vaterseite links
            $svg   .= $wedge($g, $k + $n, $m ? (int)$m : null);     // Mutterseite: rechter Bogen
            $nextF[] = $f ? (int)$f : 0;
            $nextM[] = $m ? (int)$m : 0;
        }
        $cur = array_merge($nextF, $nextM);
    }

    // Mittelkreis mit der Hauptperson (verlinkt auf das Profil)
    $svg .= '<a href="person.php?id=' . $cid . '">'
          . '<circle class="seg seg-center" cx="' . $cx . '" cy="' . $cy . '" r="' . ($R0 - 4) . '"/>'
          . '<text class="fan-center" x="' . $cx . '" y="' . ($cy - 6) . '" text-anchor="middle" dominant-baseline="middle" font-size="12" font-weight="bold">'
          . e($cut((string)$person['given_name'], 13)) . '</text>'
          . '<text class="fan-center" x="' . $cx . '" y="' . ($cy + 10) . '" text-anchor="middle" dominant-baseline="middle" font-size="12" font-weight="bold">'
          . e($cut((string)$person['surname'], 13)) . '</text>'
          . '</a>';

    return $svg . '</svg>';
}
// ---------------- Hauptperson bestimmen ----------------
$person = null;
if (!empty($_GET['id'])) {
    $person = tree_person(db(), (int)$_GET['id']);
} elseif (!empty($_GET['gid'])) {
    $stmt = db()->prepare('SELECT id FROM people WHERE gramps_id = ?');
    $stmt->execute([$_GET['gid']]);
    $pid = $stmt->fetchColumn();
    $person = $pid ? tree_person(db(), (int)$pid) : null;
}
if (!$person && !empty($_GET['q'])) {
    $hits   = tree_search(db(), (string)$_GET['q'], 1);
    $person = $hits ? tree_person(db(), (int)$hits[0]['id']) : null;
}
if (!$person) {
    // Standard: Hauptperson, sonst erste Person alphabetisch
    $person = tree_person(db(), (int)db()->query('SELECT id FROM people WHERE is_main = 1 LIMIT 1')->fetchColumn());
    if (!$person) {
        $pid = db()->query('SELECT id FROM people ORDER BY surname, given_name LIMIT 1')->fetchColumn();
        $person = $pid ? tree_person(db(), (int)$pid) : null;
    }
}

// ---------------- Verlauf: "eine Stufe höher" ----------------
// Merkt sich die zuletzt angeklickten Hauptpersonen in der Session, damit man
// mehrere Schritte zurück springen kann (wie der Zurück-Knopf im Original).
if (!empty($_GET['back']) && !empty($_SESSION['tree_hist'])) {
    $prevId = (int)array_pop($_SESSION['tree_hist']);
    $prev   = tree_person(db(), $prevId);
    if ($prev) {
        $person = $prev;
    }
}
if ($person) {
    $curId = (int)$person['id'];
    $last  = (int)($_SESSION['tree_main'] ?? 0);
    if (empty($_GET['back']) && $last !== 0 && $last !== $curId) {
        $_SESSION['tree_hist'][] = $last;
        $_SESSION['tree_hist']   = array_slice($_SESSION['tree_hist'], -25);
    }
    $_SESSION['tree_main'] = $curId;
}
$backPerson = null;
if (!empty($_SESSION['tree_hist'])) {
    $backPerson = tree_person(db(), (int)end($_SESSION['tree_hist']));
}

// Suchergebnisse zur Personenauswahl
$searchResults = [];
if (!empty($_GET['q'])) {
    $searchResults = tree_search(db(), (string)$_GET['q'], 20);
}

$page_title = L('nav.tree');
$active     = 'tree';
include __DIR__ . '/includes/header.php';
?>

<!-- Auswahlleiste -->
<div class="card">
    <form method="get" action="tree.php" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
        <div class="field" style="flex:1;min-width:220px;margin:0">
            <label for="q" style="display:block;font-size:13px;color:var(--text-dim);margin-bottom:4px"><?= e(L('tree.search_person')) ?></label>
            <input type="text" id="q" name="q" value="<?= e($_GET['q'] ?? '') ?>" placeholder="<?= e(L('tree.enter_name')) ?>"
                   style="width:100%;box-sizing:border-box;padding:9px 12px;border:1px solid var(--border);border-radius:4px;font-size:14px">
        </div>
        <div class="field" style="margin:0">
            <label for="gen" style="display:block;font-size:13px;color:var(--text-dim);margin-bottom:4px"><?= e(L('tree.generations')) ?></label>
            <select id="gen" name="gen" style="padding:9px 12px;border:1px solid var(--border);border-radius:4px;font-size:14px">
                <?php for ($g = 1; $g <= 10; $g++): ?>
                    <option value="<?= $g ?>" <?= $g === $gen ? 'selected' : '' ?>><?= $g ?></option>
                <?php endfor; ?>
                <option value="0" <?= $gen === 0 ? 'selected' : '' ?>><?= e(L('common.all')) ?></option>
            </select>
        </div>
        <?php if (in_array($treeView, ['anc', 'desc'], true)): ?>
            <div class="field" style="margin:0">
                <label for="dir" style="display:block;font-size:13px;color:var(--text-dim);margin-bottom:4px"><?= e(L('tree.direction')) ?></label>
                <select id="dir" name="dir" style="padding:9px 12px;border:1px solid var(--border);border-radius:4px;font-size:14px">
                    <option value="h" <?= $treeDir === 'h' ? 'selected' : '' ?>><?= e(L('tree.dir_lr')) ?></option>
                    <option value="v" <?= $treeDir === 'v' ? 'selected' : '' ?>><?= e($treeView === 'anc' ? L('tree.dir_ub') : L('tree.dir_ot')) ?></option>
                </select>
            </div>
        <?php endif; ?>
        <div style="margin:0">
            <?php if ($person): ?>
                <input type="hidden" name="id" value="<?= (int)$person['id'] ?>">
            <?php endif; ?>
            <input type="hidden" name="view" value="<?= e($treeView) ?>">
            <button type="submit" class="btn"><?= e(L('tree.show')) ?></button>
        </div>
    </form>

    <?php if ($searchResults): ?>
        <div style="margin-top:12px;border-top:1px solid var(--border);padding-top:10px">
            <p style="margin:0 0 6px;font-size:13px;color:var(--text-dim)"><?= e(L('tree.hits_hint')) ?></p>
            <ul class="item-list" style="margin:0">
            <?php foreach ($searchResults as $r): ?>
                <li><span class="item-main">
                    <span class="item-title">
                        <a href="tree.php?id=<?= (int)$r['id'] ?>&gen=<?= $gen ?>&view=<?= $treeView ?>&dir=<?= $treeDir ?>"><?= e(tree_name($r)) ?></a>
                    </span>
                    <?php if ($r['birth_date']): ?>
                        <span class="item-sub">* <?= e(fmt_date($r['birth_date'])) ?></span>
                    <?php endif; ?>
                </span></li>
            <?php endforeach; ?>
            </ul>
        </div>
    <?php elseif (!empty($_GET['q'])): ?>
        <div style="margin-top:12px;border-top:1px solid var(--border);padding-top:10px">
            <p style="margin:0;font-size:13px;color:var(--text-dim)"><?= e(L('tree.no_hits', (string)$_GET['q'])) ?></p>
        </div>
    <?php endif; ?>
</div>

<!-- Die Karte im Stil von Gramps Web -->
<?php if ($person): ?>
    <?php $cPhoto = tree_photo(db(), $person); ?>
    <div class="card">
        <?php
        $tabPid    = (int)$person['id'];
        $tabGen    = $gen;
        $tabView   = $treeView;
        $tabDir    = $treeDir;
        $tabActive = 'tree';
        include __DIR__ . '/includes/tree_tabs.php';
        ?>

        <div class="gw-toolbar">
            <div class="gw-avatar gw-avatar-lg">
                <?php if ($cPhoto !== null): ?>
                    <img src="assets/media/<?= e($cPhoto) ?>" alt="">
                <?php else: ?>
                    <?= e(mb_strtoupper(mb_substr(trim($person['given_name'] . ' ' . $person['surname']), 0, 1)) ?: '?') ?>
                <?php endif; ?>
            </div>
            <div>
                <div class="gw-hname"><a href="person.php?id=<?= (int)$person['id'] ?>"><?= e(tree_name($person)) ?></a></div>
                <div class="gw-hid"><?= e($person['gramps_id']) ?></div>
            </div>
        </div>

        <?php if ($backPerson): ?>
            <div class="gw-backbar">
                <a class="btn btn-sm" href="tree.php?back=1&gen=<?= $gen ?>&view=<?= $treeView ?>&dir=<?= $treeDir ?>">&#8679; <?= e(L('tree.higher_level')) ?></a>
                <span class="gw-backinfo"><?= e(L('tree.back_to', tree_name($backPerson))) ?></span>
            </div>
        <?php endif; ?>

        <div class="gw-scroll<?= $dirClass ?>">
            <?php
            switch ($treeView) {
                case 'desc': echo tree_desc_box(db(), $person, 1, $gen, []); break;
                case 'hour': echo tree_hour(db(), $person, $gen); break;
                case 'rel':  echo tree_rel(db(), $person, $gen); break;
                case 'fan':  echo tree_fan(db(), $person, $gen); break;
                default:     echo tree_box(db(), $person, 1, $gen, []); break;
            }
            ?>
        </div>

        <p style="margin:14px 0 0;font-size:12px;color:var(--text-dim)">
            <?= e(L('tree.legend')) ?>:
            <span style="display:inline-block;width:12px;height:12px;background:#fff;border:1px solid var(--border);vertical-align:-1px"></span> <?= e(L('type.person')) ?>
            &nbsp; <span style="display:inline-block;width:12px;height:12px;background:#fff;border:1px solid #c62828;vertical-align:-1px"></span> <span style="color:#c62828"><?= e(L('tree.living_person')) ?></span> (<?= e(L('tree.no_death_date')) ?>)
            &nbsp; <span style="display:inline-block;width:12px;height:12px;background:#fafafa;border:1px dashed #bdbdbd;vertical-align:-1px"></span> <?= e(L('tree.unknown')) ?>
            <?php if ($treeView === 'desc'): ?>
            &nbsp; <?= e($treeDir === 'v' ? L('tree.legend_desc_v') : L('tree.legend_desc')) ?>
            <?php elseif ($treeView === 'hour'): ?>
            &nbsp; <?= e(L('tree.legend_hour')) ?>
            <?php elseif ($treeView === 'rel'): ?>
            &nbsp; <?= e(L('tree.legend_rel')) ?> — <span style="color:#9e9e9e"><?= e(L('tree.legend_gray_line')) ?></span> = <?= e(L('tree.legend_parent_child')) ?>, <span style="color:#c62828"><?= e(L('tree.legend_red_line')) ?></span> = <?= e(L('tree.legend_partnership')) ?>
            <?php elseif ($treeView === 'fan'): ?>
            &nbsp; <?= e(L('tree.legend_fan')) ?>
            <?php else: ?>
            &nbsp; &rsaquo; = <?= e(L('tree.legend_more_ancestors')) ?>
            <?php endif; ?>
            — <?= e(L('tree.legend_click_hint')) ?>
            — <?= e(L('tree.legend_drag_hint')) ?>
        </p>
    </div>
<?php else: ?>
    <?php
    // Frischinstallation (noch keine Personen) oder Suche ohne Treffer:
    // Die Tab-Leiste bleibt sichtbar, damit die Seite nicht tot wirkt.
    $tabPid    = 0;
    $tabGen    = $gen;
    $tabView   = $treeView;
    $tabDir    = $treeDir;
    $tabActive = 'tree';
    $dbEmpty   = ((int)db()->query('SELECT COUNT(*) FROM people')->fetchColumn()) === 0;
    include __DIR__ . '/includes/tree_tabs.php';
    ?>
    <div class="card">
        <?php if ($dbEmpty): ?>
            <h2 style="margin:0 0 8px;font-size:18px"><?= e(L('nav.tree')) ?></h2>
            <p style="color:var(--text-dim);margin:0 0 14px"><?= e(L('tree.empty')) ?></p>
            <p style="margin:0">
                <a class="btn" href="edit.php?type=people"><?= e(L('tree.empty_new')) ?></a>
                &nbsp;
                <a class="btn" href="import.php"><?= e(L('nav.import')) ?></a>
            </p>
        <?php else: ?>
            <p style="color:var(--text-dim);margin:0"><?= e(L('tree.no_person_found')) ?></p>
        <?php endif; ?>
    </div>
<?php endif; ?>

<script>
/* Baum per Maus verschieben: Maustaste gedrueckt halten und ziehen.
   Ein Klick ohne Bewegung bleibt ein normaler Linksklick auf die Karten. */
(function () {
    var sc = document.querySelector('.gw-scroll');
    if (!sc) return;
    var active = false, moved = false, sx = 0, sy = 0, sl = 0, st = 0;
    sc.addEventListener('pointerdown', function (e) {
        if (e.pointerType !== 'mouse' || e.button !== 0) return;
        active = true; moved = false;
        sx = e.clientX; sy = e.clientY; sl = sc.scrollLeft; st = sc.scrollTop;
        e.preventDefault();
    });
    document.addEventListener('pointermove', function (e) {
        if (!active) return;
        var dx = e.clientX - sx, dy = e.clientY - sy;
        if (!moved && Math.abs(dx) + Math.abs(dy) > 4) { moved = true; sc.classList.add('grabbing'); }
        if (moved) { e.preventDefault(); sc.scrollLeft = sl - dx; sc.scrollTop = st - dy; }
    });
    function end() { active = false; sc.classList.remove('grabbing'); }
    document.addEventListener('pointerup', end);
    document.addEventListener('pointercancel', end);
    /* Nach dem Ziehen keinen Link ausloesen */
    sc.addEventListener('click', function (e) {
        if (moved) { e.preventDefault(); e.stopPropagation(); moved = false; }
    }, true);

    /* Diagramme sind oft breiter als der Viewport: beim Laden die Hauptperson
       horizontal zentrieren, damit nicht links leerer Raum steht. */
    var main = sc.querySelector('.gw-relnode') || sc.querySelector('.hg > .hg-node > .hg-here');
    if (main && sc.scrollWidth > sc.clientWidth) {
        var want = main.getBoundingClientRect().left + sc.scrollLeft - (sc.clientWidth - main.offsetWidth) / 2;
        sc.scrollLeft = Math.max(0, Math.round(want));
    }
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>