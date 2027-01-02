<?php
/**
 * Stammbaum (Ahnenkarte / Nachkommenbaum)
 * Aufruf: tree.php?id=<person>  oder  tree.php?gid=<Gramps-ID>
 *         tree.php?gen=1..10 oder 0 (Alle â€” bis zum letzten bekannten
 *         Ahnen/Nachkommen) (Anzahl Generationen, Standard 4)
 *         tree.php?view=anc|desc|hour|rel|fan (Ahnen, Nachkommen, Sanduhr, Beziehung)
 *         tree.php?dir=h|v (Darstellungsrichtung, nur fÃ¼r anc/desc sinnvoll:
 *         h = linksâ†’rechts, v = Ahnenkarte untenâ†’oben bzw. Nachkommen obenâ†’unten)
 *         tree.php?q=<Suchbegriff> (Personensuche zur Auswahl)
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/detail_helpers.php';
require_once __DIR__ . '/includes/tree_lib.php';
require_once __DIR__ . '/includes/tree_view_lib.php';
require_login();
tree_view_ensure_schema();

/** Generationen: 1..10 oder 0 = Alle. Bei 0 endet die Rekursion, wenn
 *  keine bekannten Eltern/Kinder mehr folgen ($path verhindert Zyklen). */
$genArg = (int)($_GET['gen'] ?? 4);
$gen    = $genArg === 0 ? 0 : min(10, max(1, $genArg));

/** Ansichts-Typ: 'anc' = Ahnenkarte, 'desc' = Nachkommenbaum, 'hour' = Sanduhr-Diagramm, 'rel' = Beziehungsdiagramm */
$viewArg = (string)($_GET['view'] ?? '');
$treeView = in_array($viewArg, ['desc', 'hour', 'rel', 'fan'], true) ? $viewArg : 'anc';

/** Darstellungsrichtung: 'h' = waagerecht (links â†’ rechts), 'v' = senkrecht.
 *  Sinnvoll nur bei Ahnenkarte ('v' = unten â†’ oben) und Nachkommenbaum
 *  ('v' = oben â†’ unten); alle anderen Ansichten bleiben waagerecht. */
$treeDir = (($_GET['dir'] ?? '') === 'v') ? 'v' : 'h';
$dirClass = ($treeDir === 'v' && in_array($treeView, ['anc', 'desc'], true))
    ? ($treeView === 'anc' ? ' gw-anc-v' : ' gw-desc-v')
    : '';

/** Personen-Karte im Gramps-Web-Stil: Avatar + Name + * / â€ -Datumszeilen.
 *  Klick auf die Karte macht die Person zur Hauptperson der Ahnenkarte
 *  (wie im Original); das kleine Symbol rechts Ã¶ffnet das Profil. */
function tree_card(PDO $pdo, ?array $p, bool $center, bool $chev, int $gen): string
{
    global $treeView, $treeDir;
    if (!$p) {
        return '<div class="gw-card gw-unknown">'
             . '<div class="gw-avatar">?</div>'
             . '<div class="gw-cardinfo"><div class="gw-name">' . e(L('tree.unknown')) . '</div></div>'
             . '</div>';
    }
    $masked  = is_privacy_restricted() && person_is_living($p);
    $photo   = $masked ? null : tree_photo($pdo, $p);
    $initial = $masked ? '?' : mb_strtoupper(mb_substr(trim($p['given_name'] . ' ' . $p['surname']), 0, 1));
    $avatar = $photo !== null
        ? '<div class="gw-avatar"><img src="' . e(media_url($photo, true)) . '" alt="" width="38" height="38" loading="lazy" decoding="async"></div>'
        : '<div class="gw-avatar">' . e($initial !== '' ? $initial : '?') . '</div>';

    $b = $masked ? '' : ($p['birth_date'] ?: ($p['birth_date_raw'] ?? ''));
    $d = $masked ? '' : ($p['death_date'] ?: ($p['death_date_raw'] ?? ''));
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
         . ($masked ? '' : '<a class="gw-profile" href="person.php?id=' . $pid . '" title="' . e(L('tree.open_profile')) . '"'
         .   ' aria-label="' . e(L('tree.open_profile_of', tree_name($p))) . '">&#128100;</a>')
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

/** Sanduhr-Diagramm, Ahnen-Teil (rekursiv nach oben): liefert die Ahnen
 *  Ã¼ber der Person, deren Karte steht am Ende (zentrale Person). */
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

/** Beziehungsdiagramm: zentrale Person, Verwandte als Karten um sie herum,
 *  Linien als SVG (grau = Eltern-Kind, rot = Partnerschaft).
 *  Layout: Eltern oben, Geschwister links, Partner rechts,
 *  Kinder unten, Enkel ganz unten, GroÃŸeltern oben auÃŸen. */
function tree_rel(PDO $pdo, ?array $person, int $gen): string
{
    if (!$person) {
        return '<div class="u-text-align-center u-padding-30px">' . tree_card($pdo, null, false, false, $gen) . '</div>';
    }
    $cid = (int)$person['id'];

    /** Namen fÃ¼r die Anordnung (alphabetisch) */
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
    // Reihen: GroÃŸeltern y=90, Eltern y=240, Mitte y=390, Kinder y=560,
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
    // Eltern oben, als Paar mittig Ã¼ber der Person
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
    // GroÃŸeltern ganz oben: Vaterseite links, Mutterseite rechts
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
    // NICHT mehr Ã¼ber einen Hilfring um die Mitte platziert â€” das fÃ¼hrte zu
    // Ã¼berlagerten Karten und vielen sich kreuzenden Linien.

    // ---- Verbindungen: orthogonale Linien pro Familie (wie in Gramps Web) ----
    // Vom Mittelpunkt des Elternpaars senkrecht auf einen Quer-Bus, dann
    // senkrecht auf das jeweilige Kind â€” keine sich kreuzenden Diagonalen.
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
        // BandhÃ¶he leicht versetzen, damit sich Linien nicht decken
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
        $nodesHtml .= '<div class="gw-relnode" data-css="'
                    . e(json_encode(['left' => $x . 'px', 'top' => $y . 'px'])) . '">'
                    . tree_card($pdo, tree_person($pdo, $id), $id === $cid, false, $gen)
                    . '</div>';
    }

    return '<div class="gw-rel" data-css="'
         . e(json_encode(['width' => $W . 'px', 'height' => $H . 'px'])) . '">'
         . $svg . $nodesHtml . '</div>';
}

/** FÃ¤cherdiagramm (Ahnenfan): zentrale Person in der Mitte, Vorfahren als
 *  Sektoren in konzentrischen Ringen â€” Vaterseite links, Mutterseite rechts.
 *  Jede Generation verdoppelt die Anzahl der Sektoren; Klick Ã¶ffnet die Person.
 *  Unbekannte Ahnen: grauer Sektor ohne Link (wie in Gramps Web). */
function tree_fan(PDO $pdo, ?array $person, int $gen): string
{
    if (!$person) {
        return '<div class="u-text-align-center u-padding-30px">' . tree_card($pdo, null, false, false, $gen) . '</div>';
    }
    $cid = (int)$person['id'];
    if ($gen === 0) {
        // "Alle": So viele Ringe, wie mindestens einen bekannten Ahnen
        // enthalten â€” geometrisch begrenzt auf 10 (360Â° / 2^G Sektoren).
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

    /** Namen auf die Sektorenbreite kÃ¼rzen */
    $cut = function (string $s, int $n): string {
        $s = trim($s);
        if (function_exists('mb_strlen') && mb_strlen($s) > $n) {
            return mb_substr($s, 0, $n - 1) . '...';
        }
        return strlen($s) > $n ? substr($s, 0, $n - 1) . '...' : $s;
    };

    /** Sektor fÃ¼r einen Ahnen-Slot: $g = Generation (1..), $k = Slot-Index,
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
        // Beschriftung lÃ¤ngs der Winkelhalbierenden (gedreht, nicht kopfÃ¼ber)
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
            $info  = tree_name($p) . ' Â· ' . tree_lifespan($p) . ' â€” ' . L('tree.generation', (string)$g);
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

    // Hintergrund + Sektoren Generation fÃ¼r Generation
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

// ---------------- Verlauf: "eine Stufe hÃ¶her" ----------------
// Merkt sich die zuletzt angeklickten Hauptpersonen in der Session, damit man
// mehrere Schritte zurÃ¼ck springen kann (wie der ZurÃ¼ck-Knopf im Original).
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

// ---------------- Gespeicherte Ansichten (speichern / loeschen) ----------------
$pdo = db();
$userNow = current_user();
$uid = $userNow !== null ? (int)($userNow['id'] ?? 0) : 0;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $uid > 0) {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $isDelete = ($action === 'delete_view');
    $retSrc = $isDelete
        ? ['id' => $_POST['r_id'] ?? 0, 'view' => $_POST['r_view'] ?? 'anc',
           'gen' => $_POST['r_gen'] ?? 4, 'dir' => $_POST['r_dir'] ?? 'h']
        : $_POST;
    $baseParams = tree_view_clean_params($retSrc);
    $baseQs = tree_view_query($baseParams);
    $redirect = 'tree.php' . ($baseQs !== '' ? '?' . $baseQs : '');
    try {
        if ($action === 'save_view') {
            $name = trim((string)($_POST['view_name'] ?? ''));
            if ($name === '') {
                throw new RuntimeException(L('tree.view_err_name'));
            }
            if (mb_strlen($name) > 100) {
                $name = mb_substr($name, 0, 100);
            }
            $params = tree_view_build_params($_POST);
            $qs = tree_view_query($params);
            $st = $pdo->prepare(
                'INSERT INTO tree_views (user_id, name, params, created_at)
                 VALUES (?, ?, ?, NOW())
                 ON DUPLICATE KEY UPDATE params = VALUES(params), created_at = NOW()'
            );
            $st->execute([$uid, $name, $qs]);
            $_SESSION['tree_flash'] = ['type' => 'ok', 'text' => L('tree.view_saved', $name)];
            $redirect = 'tree.php' . ($qs !== '' ? '?' . $qs : '');
        } elseif ($action === 'delete_view') {
            $vid = (int)($_POST['id'] ?? 0);
            $st = $pdo->prepare('DELETE FROM tree_views WHERE id = ? AND user_id = ?');
            $st->execute([$vid, $uid]);
            $_SESSION['tree_flash'] = $st->rowCount() > 0
                ? ['type' => 'ok', 'text' => L('tree.view_deleted')]
                : ['type' => 'error', 'text' => L('tree.view_err_not_found')];
        } else {
            throw new RuntimeException(L('tree.view_err_action'));
        }
    } catch (RuntimeException $ex) {
        $_SESSION['tree_flash'] = ['type' => 'error', 'text' => $ex->getMessage()];
    } catch (Throwable $ex) {
        if (function_exists('app_log')) {
            app_log('error', 'tree', 'Gespeicherte Baum-Ansicht fehlgeschlagen: ' . $ex->getMessage(), ['action' => $action], $ex);
        }
        $_SESSION['tree_flash'] = ['type' => 'error', 'text' => L('tree.view_err_generic')];
    }
    header('Location: ' . $redirect);
    exit;
}

$viewFlash = null;
if (!empty($_SESSION['tree_flash']) && is_array($_SESSION['tree_flash'])) {
    $viewFlash = $_SESSION['tree_flash'];
    unset($_SESSION['tree_flash']);
}
$savedViews = $uid > 0 ? tree_views_list($pdo, $uid) : [];
$initZoom = tree_view_clamp_zoom($_GET['zoom'] ?? null);
$initCx   = tree_view_parse_coord($_GET['cx'] ?? null);
$initCy   = tree_view_parse_coord($_GET['cy'] ?? null);

// Baum-HTML kurzzeitig cachen (gleiche Person/Ansicht/Sprache/Privatsphaere);
// invalidiert bei Datenänderungen ueber app_cache_clear().
$treeHtml = '';
if ($person) {
    $treeCacheKey = 'tree:html:' . md5(implode('|', [
        (int)$person['id'], $treeView, $treeDir, (int)$gen,
        current_lang(), is_privacy_restricted() ? '1' : '0', is_share_visitor() ? '1' : '0',
    ]));
    $treeHtml = (string)app_cache_remember($treeCacheKey, 300, static function () use ($person, $gen, $treeView) {
        ob_start();
        switch ($treeView) {
            case 'desc': echo tree_desc_box(db(), $person, 1, $gen, []); break;
            case 'hour': echo tree_hour(db(), $person, $gen); break;
            case 'rel':  echo tree_rel(db(), $person, $gen); break;
            case 'fan':  echo tree_fan(db(), $person, $gen); break;
            default:     echo tree_box(db(), $person, 1, $gen, []); break;
        }
        return (string)ob_get_clean();
    });
}

$page_title = L('nav.tree');
$active     = 'tree';
include __DIR__ . '/includes/header.php';
?>

<!-- Auswahlleiste -->
<div class="card">
    <form class="u-display-flex u-gap-10px u-flex-wrap-wrap u-align-items-flex-end" method="get" action="tree.php">
        <div class="field u-flex-1 u-min-width-220px u-margin-0">
            <label class="u-display-block u-font-size-13px u-color-text-dim u-margin-bottom-4px" for="q"><?= e(L('tree.search_person')) ?></label>
            <input class="u-width-100 u-box-sizing-border-box u-padding-9px-12px u-border-1px-solid-border u-border-radius-4px u-font-size-14px" type="text" id="q" name="q" value="<?= e($_GET['q'] ?? '') ?>" placeholder="<?= e(L('tree.enter_name')) ?>"
                  >
        </div>
        <div class="field u-margin-0">
            <label class="u-display-block u-font-size-13px u-color-text-dim u-margin-bottom-4px" for="gen"><?= e(L('tree.generations')) ?></label>
            <select class="u-padding-9px-12px u-border-1px-solid-border u-border-radius-4px u-font-size-14px" id="gen" name="gen">
                <?php for ($g = 1; $g <= 10; $g++): ?>
                    <option value="<?= $g ?>" <?= $g === $gen ? 'selected' : '' ?>><?= $g ?></option>
                <?php endfor; ?>
                <option value="0" <?= $gen === 0 ? 'selected' : '' ?>><?= e(L('common.all')) ?></option>
            </select>
        </div>
        <?php if (in_array($treeView, ['anc', 'desc'], true)): ?>
            <div class="field u-margin-0">
                <label class="u-display-block u-font-size-13px u-color-text-dim u-margin-bottom-4px" for="dir"><?= e(L('tree.direction')) ?></label>
                <select class="u-padding-9px-12px u-border-1px-solid-border u-border-radius-4px u-font-size-14px" id="dir" name="dir">
                    <option value="h" <?= $treeDir === 'h' ? 'selected' : '' ?>><?= e(L('tree.dir_lr')) ?></option>
                    <option value="v" <?= $treeDir === 'v' ? 'selected' : '' ?>><?= e($treeView === 'anc' ? L('tree.dir_ub') : L('tree.dir_ot')) ?></option>
                </select>
            </div>
        <?php endif; ?>
        <div class="u-margin-0">
            <?php if ($person): ?>
                <input type="hidden" name="id" value="<?= (int)$person['id'] ?>">
            <?php endif; ?>
            <input type="hidden" name="view" value="<?= e($treeView) ?>">
            <button type="submit" class="btn"><?= e(L('tree.show')) ?></button>
        </div>
    </form>

    <?php if ($searchResults): ?>
        <div class="u-margin-top-12px u-border-top-1px-solid-border u-padding-top-10px">
            <p class="u-margin-0-0-6px u-font-size-13px u-color-text-dim"><?= e(L('tree.hits_hint')) ?></p>
            <ul class="item-list u-margin-0">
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
        <div class="u-margin-top-12px u-border-top-1px-solid-border u-padding-top-10px">
            <p class="u-margin-0 u-font-size-13px u-color-text-dim"><?= e(L('tree.no_hits', (string)$_GET['q'])) ?></p>
        </div>
    <?php endif; ?>
</div>

<!-- Die Karte im Stil von Gramps Web -->
<?php if ($person): ?>
    <?php
    $personMasked = is_privacy_restricted() && person_is_living($person);
    $cPhoto = $personMasked ? null : tree_photo(db(), $person);
    ?>
    <div class="card">
        <?php
        $tabPid    = (int)$person['id'];
        $tabGen    = $gen;
        $tabView   = $treeView;
        $tabDir    = $treeDir;
        $tabActive = 'tree';
        include __DIR__ . '/includes/tree_tabs.php';
        ?>

        <?php if ($viewFlash): ?>
            <div class="<?= $viewFlash['type'] === 'ok' ? 'success-box' : 'error-box' ?> u-margin-bottom-12px">
                <?= e((string)$viewFlash['text']) ?>
            </div>
        <?php endif; ?>

        <div class="gw-toolbar">
            <div class="gw-avatar gw-avatar-lg">
                <?php if ($cPhoto !== null): ?>
                    <img src="<?= e(media_url($cPhoto, true)) ?>" alt="" width="46" height="46" loading="lazy" decoding="async">
                <?php else: ?>
                    <?= e($personMasked ? '?' : (mb_strtoupper(mb_substr(trim($person['given_name'] . ' ' . $person['surname']), 0, 1)) ?: '?')) ?>
                <?php endif; ?>
            </div>
            <div>
                <div class="gw-hname">
                    <?php if ($personMasked): ?>
                        <?= e(tree_name($person)) ?>
                    <?php else: ?>
                        <a href="person.php?id=<?= (int)$person['id'] ?>"><?= e(tree_name($person)) ?></a>
                    <?php endif; ?>
                </div>
                <div class="gw-hid"><?= $personMasked ? '&ndash;' : e($person['gramps_id']) ?></div>
            </div>
            <a class="btn btn-sm u-margin-left-auto" href="tree_print.php?id=<?= (int)$person['id'] ?>&view=<?= e($treeView) ?>&gen=<?= $gen ?>&dir=<?= e($treeDir) ?>">&#128424; <?= e(L('tree.print.button')) ?></a>
        </div>

        <?php if ($backPerson): ?>
            <div class="gw-backbar">
                <a class="btn btn-sm" href="tree.php?back=1&gen=<?= $gen ?>&view=<?= $treeView ?>&dir=<?= $treeDir ?>">&#8679; <?= e(L('tree.higher_level')) ?></a>
                <span class="gw-backinfo"><?= e(L('tree.back_to', tree_name($backPerson))) ?></span>
            </div>
        <?php endif; ?>

        <div class="gw-viewer" id="gw-viewer"
             data-tree-key="tree-<?= (int)$person['id'] ?>-<?= e($treeView) ?>-<?= (int)$gen ?>-<?= e($treeDir) ?>"
             data-init-zoom="<?= $initZoom !== null ? e((string)$initZoom) : '' ?>"
             data-init-cx="<?= $initCx !== null ? e((string)$initCx) : '' ?>"
             data-init-cy="<?= $initCy !== null ? e((string)$initCy) : '' ?>">
            <div class="gw-viewbar" role="toolbar" aria-label="<?= e(L('tree.viewer_toolbar')) ?>">
                <div class="gw-viewbtns">
                    <button type="button" class="gw-vbtn" id="gw-zoom-out" aria-label="<?= e(L('tree.zoom_out')) ?>" title="<?= e(L('tree.zoom_out')) ?>">&minus;</button>
                    <button type="button" class="gw-vbtn gw-vzoom" id="gw-zoom-reset" aria-label="<?= e(L('tree.zoom_reset')) ?>" title="<?= e(L('tree.zoom_reset')) ?>">100%</button>
                    <button type="button" class="gw-vbtn" id="gw-zoom-in" aria-label="<?= e(L('tree.zoom_in')) ?>" title="<?= e(L('tree.zoom_in')) ?>">+</button>
                    <button type="button" class="gw-vbtn" id="gw-fit" title="<?= e(L('tree.fit')) ?>"><?= e(L('tree.fit')) ?></button>
                    <button type="button" class="gw-vbtn" id="gw-fullscreen" aria-pressed="false"
                            data-label-enter="<?= e(L('tree.fullscreen')) ?>" data-label-exit="<?= e(L('tree.fullscreen_exit')) ?>"
                            title="<?= e(L('tree.fullscreen')) ?>">&#x26F6; <span><?= e(L('tree.fullscreen')) ?></span></button>
                    <button type="button" class="gw-vbtn" id="gw-minimap-toggle" aria-pressed="true"
                            data-label-hide="<?= e(L('tree.minimap_hide')) ?>" data-label-show="<?= e(L('tree.minimap_show')) ?>"
                            title="<?= e(L('tree.minimap_hide')) ?>"><?= e(L('tree.minimap')) ?></button>
                </div>
                <?php if ($uid > 0): ?>
                <form method="post" action="tree.php" class="gw-saveview" id="gw-saveview-form">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="save_view">
                    <input type="hidden" name="id" value="<?= (int)$person['id'] ?>">
                    <input type="hidden" name="view" value="<?= e($treeView) ?>">
                    <input type="hidden" name="gen" value="<?= (int)$gen ?>">
                    <input type="hidden" name="dir" value="<?= e($treeDir) ?>">
                    <input type="hidden" name="zoom" id="gw-save-zoom" value="">
                    <input type="hidden" name="cx" id="gw-save-cx" value="">
                    <input type="hidden" name="cy" id="gw-save-cy" value="">
                    <label for="gw-save-view-name" class="sr-only"><?= e(L('tree.save_view_label')) ?></label>
                    <input type="text" id="gw-save-view-name" name="view_name" maxlength="100" required
                           placeholder="<?= e(L('tree.save_view_placeholder')) ?>">
                    <button type="submit" class="btn btn-sm"><?= e(L('tree.save_view_button')) ?></button>
                </form>
                <?php endif; ?>
            </div>
            <?php if ($savedViews): ?>
            <div class="gw-views" aria-label="<?= e(L('tree.saved_views')) ?>">
                <span class="gw-views-label"><?= e(L('tree.saved_views')) ?>:</span>
                <?php foreach ($savedViews as $sv): ?>
                    <span class="gw-viewchip-wrap">
                        <a class="gw-viewchip" href="tree.php?<?= e((string)$sv['params']) ?>"
                           title="<?= e(L('tree.load_view', (string)$sv['name'])) ?>"><?= e((string)$sv['name']) ?></a>
                        <form class="u-display-inline" method="post" action="tree.php"
                              data-confirm="<?= e(L('tree.view_delete_confirm')) ?>">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="action" value="delete_view">
                            <input type="hidden" name="id" value="<?= (int)$sv['id'] ?>">
                            <input type="hidden" name="r_id" value="<?= (int)$person['id'] ?>">
                            <input type="hidden" name="r_view" value="<?= e($treeView) ?>">
                            <input type="hidden" name="r_gen" value="<?= (int)$gen ?>">
                            <input type="hidden" name="r_dir" value="<?= e($treeDir) ?>">
                            <button type="submit" class="gw-viewdel" aria-label="<?= e(L('tree.view_delete_button')) ?>"
                                    title="<?= e(L('tree.view_delete_button')) ?>">&times;</button>
                        </form>
                    </span>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <div class="gw-stage">
                <div class="gw-scroll<?= $dirClass ?>" id="gw-scroll" tabindex="0" role="application"
                     aria-label="<?= e(L('tree.viewer_label')) ?>">
                    <div class="gw-canvas" id="gw-canvas">
                        <div class="gw-content" id="gw-content">
                            <?= $treeHtml ?>
                        </div>
                    </div>
                </div>
                <div class="gw-minimap" id="gw-minimap" role="group" aria-label="<?= e(L('tree.minimap_aria')) ?>">
                    <canvas id="gw-minimap-canvas" width="180" height="120" aria-hidden="true"></canvas>
                </div>
            </div>
            <p class="gw-viewhint"><?= e(L('tree.controls_hint')) ?></p>
        </div>

        <p class="u-margin-14px-0-0 u-font-size-12px u-color-text-dim">
            <?= e(L('tree.legend')) ?>:
            <span class="u-display-inline-block u-width-12px u-height-12px u-background-fff u-border-1px-solid-border u-vertical-align-1px-b9bf81"></span> <?= e(L('type.person')) ?>
            &nbsp; <span class="u-display-inline-block u-width-12px u-height-12px u-background-fff u-border-1px-solid-c62828 u-vertical-align-1px-b9bf81"></span> <span class="u-color-c62828"><?= e(L('tree.living_person')) ?></span> (<?= e(L('tree.no_death_date')) ?>)
            &nbsp; <span class="u-display-inline-block u-width-12px u-height-12px u-background-fafafa u-border-1px-dashed-bdbdbd u-vertical-align-1px-b9bf81"></span> <?= e(L('tree.unknown')) ?>
            <?php if ($treeView === 'desc'): ?>
            &nbsp; <?= e($treeDir === 'v' ? L('tree.legend_desc_v') : L('tree.legend_desc')) ?>
            <?php elseif ($treeView === 'hour'): ?>
            &nbsp; <?= e(L('tree.legend_hour')) ?>
            <?php elseif ($treeView === 'rel'): ?>
            &nbsp; <?= e(L('tree.legend_rel')) ?> â€” <span class="u-color-9e9e9e"><?= e(L('tree.legend_gray_line')) ?></span> = <?= e(L('tree.legend_parent_child')) ?>, <span class="u-color-c62828"><?= e(L('tree.legend_red_line')) ?></span> = <?= e(L('tree.legend_partnership')) ?>
            <?php elseif ($treeView === 'fan'): ?>
            &nbsp; <?= e(L('tree.legend_fan')) ?>
            <?php else: ?>
            &nbsp; &rsaquo; = <?= e(L('tree.legend_more_ancestors')) ?>
            <?php endif; ?>
            â€” <?= e(L('tree.legend_click_hint')) ?>
            â€” <?= e(L('tree.legend_drag_hint')) ?>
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
            <h2 class="u-margin-0-0-8px u-font-size-18px"><?= e(L('nav.tree')) ?></h2>
            <p class="u-color-text-dim u-margin-0-0-14px"><?= e(L('tree.empty')) ?></p>
            <p class="u-margin-0">
                <a class="btn" href="edit.php?type=people"><?= e(L('tree.empty_new')) ?></a>
                &nbsp;
                <a class="btn" href="import.php"><?= e(L('nav.import')) ?></a>
            </p>
        <?php else: ?>
            <p class="u-color-text-dim u-margin-0"><?= e(L('tree.no_person_found')) ?></p>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>