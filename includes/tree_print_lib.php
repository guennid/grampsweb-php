<?php
/**
 * Druck-Layout und SVG-Erzeugung für alle Stammbaum-Diagramme
 * (Ahnenkarte, Nachkommenbaum, Sanduhr, Beziehungsdiagramm, Fächer).
 *
 * Alle Koordinaten und Maße sind Millimeter (mm), damit die Ausgabe bei
 * "Tatsächliche Größe / 100 %" exakt gedruckt werden kann. Die Diagramme
 * werden für den Druck als Vektor-SVG neu aufgebaut; die Bildschirmansichten
 * in tree.php bleiben unverändert.
 */
require_once __DIR__ . '/tree_lib.php';

const TP_CARD_W      = 60.0;
const TP_CARD_H      = 15.0;
const TP_PAD         = 4.0;
const TP_GAP_H       = 14.0;   // Generationenabstand waagerecht
const TP_GAP_V       = 16.0;   // Generationenabstand senkrecht
const TP_SIB_GAP     = 6.0;    // Abstand zwischen Geschwister-/Elternteil-Bäumen
const TP_COUPLE_GAP  = 3.0;    // Abstand zwischen Person und Partnern
const TP_FONT_NAME   = 3.3;    // mm (ca. 9,4 pt)
const TP_FONT_DATES  = 2.5;    // mm (ca. 7,1 pt)
const TP_FONT_INIT   = 4.2;
const TP_MAX_CARDS   = 2500;
const TP_MAX_SHEETS  = 100;
const TP_MARGIN      = 8.0;
const TP_BAND_TOP    = 6.0;
const TP_BAND_BOT    = 8.0;
const TP_REL_SCALE   = 0.32;   // px -> mm im Beziehungsdiagramm
const TP_FAN_SCALE   = 0.25;   // px -> mm im Fächerdiagramm
const TP_FAMILY      = 'Arial, Helvetica, sans-serif';

/** Zahl für SVG-Attribute formatieren */
function tp_num(float $v): string
{
    $s = rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    if ($s === '-0' || $s === '') {
        return '0';
    }
    return $s;
}

/** Text für XML/HTML escapen */
function tp_esc(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

/** Geschätzte Textbreite in mm (Arial/Helvetica, ohne GD/Imagick) */
function tp_text_w(string $s, float $fs, bool $bold = false): float
{
    static $narrow = ['i' => 1, 'l' => 1, 'I' => 1, 'j' => 1, '1' => 1, '.' => 1, ',' => 1, '!' => 1, '|' => 1, ':' => 1, ';' => 1, "'" => 1, ' ' => 1, '-' => 1];
    static $wide = ['m' => 1, 'w' => 1, 'M' => 1, 'W' => 1, 'G' => 1, 'O' => 1, 'Q' => 1, 'D' => 1, 'H' => 1, 'N' => 1, 'U' => 1];
    $units = 0.0;
    $chars = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY);
    if ($chars === false) {
        $chars = str_split($s);
    }
    foreach ($chars as $ch) {
        if (isset($narrow[$ch])) {
            $u = 0.30;
        } elseif (isset($wide[$ch])) {
            $u = 0.85;
        } elseif ($ch >= 'A' && $ch <= 'Z') {
            $u = 0.68;
        } elseif ($ch >= '0' && $ch <= '9') {
            $u = 0.56;
        } elseif ($ch === 'ä' || $ch === 'ö' || $ch === 'ü' || $ch === 'Ä' || $ch === 'Ö' || $ch === 'Ü' || $ch === 'ß') {
            $u = 0.56;
        } else {
            $u = 0.52;
        }
        $units += $u;
    }
    return $units * $fs * ($bold ? 1.05 : 1.0);
}

/** Text auf eine Breite kürzen (mit Auslassungszeichen) */
function tp_fit_text(string $s, float $fs, float $maxW, bool $bold = false): string
{
    $s = trim($s);
    if ($s === '' || $maxW <= 0) {
        return '';
    }
    if (tp_text_w($s, $fs, $bold) <= $maxW) {
        return $s;
    }
    $chars = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY);
    if ($chars === false) {
        $chars = str_split($s);
    }
    $n = count($chars);
    for ($len = $n - 1; $len >= 1; $len--) {
        $cand = implode('', array_slice($chars, 0, $len)) . '…';
        if (tp_text_w($cand, $fs, $bold) <= $maxW) {
            return $cand;
        }
    }
    return '…';
}

/** SVG-Text (einzeilig) */
function tp_svg_text(float $x, float $y, string $s, float $fs, string $fill = '#263238', array $opt = []): string
{
    $anchor  = $opt['anchor'] ?? 'start';
    $weight  = $opt['bold'] ?? false;
    $style   = $opt['italic'] ?? false;
    $rotate  = $opt['rotate'] ?? null;
    $attr = 'x="' . tp_num($x) . '" y="' . tp_num($y) . '" font-size="' . tp_num($fs) . '"'
          . ' fill="' . tp_esc($fill) . '" text-anchor="' . tp_esc($anchor) . '"'
          . ($weight ? ' font-weight="bold"' : '')
          . ($style ? ' font-style="italic"' : '');
    if ($rotate !== null) {
        $attr .= ' transform="rotate(' . tp_num($rotate) . ' ' . tp_num($x) . ' ' . tp_num($y) . ')"';
    }
    return '<text ' . $attr . '>' . tp_esc($s) . '</text>';
}

/** Personen-Karte als SVG, Mittelpunkt (cx, cy) in mm */
function tp_card_svg(PDO $pdo, ?array $p, float $cx, float $cy, bool $center = false): string
{
    $x = $cx - TP_CARD_W / 2;
    $y = $cy - TP_CARD_H / 2;
    $w = TP_CARD_W;
    $h = TP_CARD_H;
    $svg = '';

    if (!$p) {
        $svg .= '<rect x="' . tp_num($x) . '" y="' . tp_num($y) . '" width="' . tp_num($w) . '" height="' . tp_num($h) . '"'
              . ' rx="1.5" ry="1.5" fill="#fafafa" stroke="#bdbdbd" stroke-width="0.35" stroke-dasharray="1.4 1.1"/>';
        $svg .= '<circle cx="' . tp_num($x + 7.4) . '" cy="' . tp_num($cy) . '" r="4.3" fill="#eeeeee" stroke="#bdbdbd" stroke-width="0.25"/>';
        $svg .= tp_svg_text($x + 7.4, $cy + 1.5, '?', TP_FONT_INIT * 0.85, '#757575', ['anchor' => 'middle', 'italic' => true]);
        $svg .= tp_svg_text($x + 13.6, $cy + 1.1, tp_fit_text(L('tree.unknown'), TP_FONT_NAME, $w - 16, false), TP_FONT_NAME, '#757575', ['italic' => true]);
        return $svg;
    }

    $living = tree_is_living($p);
    $stroke = $center ? '#1976d2' : ($living ? '#c62828' : '#b0b7c3');
    $sw     = $center ? 0.8 : ($living ? 0.55 : 0.3);
    $svg .= '<rect x="' . tp_num($x) . '" y="' . tp_num($y) . '" width="' . tp_num($w) . '" height="' . tp_num($h) . '"'
          . ' rx="1.5" ry="1.5" fill="#ffffff" stroke="' . $stroke . '" stroke-width="' . tp_num($sw) . '"/>';

    $masked = is_privacy_restricted() && person_is_living($p);
    $initial = $masked ? '?' : mb_strtoupper(mb_substr(trim($p['given_name'] . ' ' . $p['surname']), 0, 1));
    if ($initial === '') {
        $initial = '?';
    }
    $svg .= '<circle cx="' . tp_num($x + 7.4) . '" cy="' . tp_num($cy) . '" r="4.3" fill="#e0e0e0"/>';
    $svg .= tp_svg_text($x + 7.4, $cy + 1.5, $initial, TP_FONT_INIT, '#616161', ['anchor' => 'middle', 'bold' => true]);

    $b = $masked ? '' : ($p['birth_date'] ?: ($p['birth_date_raw'] ?? ''));
    $d = $masked ? '' : ($p['death_date'] ?: ($p['death_date_raw'] ?? ''));
    $lines = [];
    if ($b !== '') {
        $lines[] = '* ' . fmt_date($b);
    }
    if ($d !== '') {
        $lines[] = '† ' . fmt_date($d);
    }
    $tx = $x + 13.6;
    $tw = $w - 13.6 - 2.2;
    $nameCol = $living ? '#c62828' : '#263238';
    if (!$lines) {
        $svg .= tp_svg_text($tx, $cy + 1.2, tp_fit_text(tree_name($p), TP_FONT_NAME, $tw, true), TP_FONT_NAME, $nameCol, ['bold' => true]);
    } elseif (count($lines) === 1) {
        $svg .= tp_svg_text($tx, $cy - 1.0, tp_fit_text(tree_name($p), TP_FONT_NAME, $tw, true), TP_FONT_NAME, $nameCol, ['bold' => true]);
        $svg .= tp_svg_text($tx, $cy + 3.4, tp_fit_text($lines[0], TP_FONT_DATES, $tw, false), TP_FONT_DATES, '#555555');
    } else {
        $svg .= tp_svg_text($tx, $cy - 1.1, tp_fit_text(tree_name($p), TP_FONT_NAME, $tw, true), TP_FONT_NAME, $nameCol, ['bold' => true]);
        $svg .= tp_svg_text($tx, $cy + 2.8, tp_fit_text($lines[0], TP_FONT_DATES, $tw, false), TP_FONT_DATES, '#555555');
        $svg .= tp_svg_text($tx, $cy + 6.3, tp_fit_text($lines[1], TP_FONT_DATES, $tw, false), TP_FONT_DATES, '#555555');
    }
    return $svg;
}

/** Karten-Zähler mit Obergrenze */
function tp_count_card(int &$count): void
{
    $count++;
    if ($count > TP_MAX_CARDS) {
        throw new RuntimeException(L('tree.print.too_many_cards', (string)TP_MAX_CARDS));
    }
}

/** Ahnen-Knoten (rekursiv) im abstrakten Layout (u = Generationenachse, v = Querachse) */
function tp_anc_node(PDO $pdo, ?array $person, int $depth, int $maxGen, array $path, float $ac, float $cc, int &$count): array
{
    $pid     = $person ? (int)$person['id'] : 0;
    $expand  = $pid !== 0 && ($maxGen === 0 || $depth < $maxGen) && !in_array($pid, $path, true);
    [$fatherId, $motherId] = $expand ? tree_parents($pdo, $pid) : [null, null];
    $recurse = $expand && ($fatherId || $motherId);
    tp_count_card($count);

    if (!$recurse) {
        return [
            'cardList' => [$person], 'children' => [],
            'w' => $ac, 'h' => $cc, 'root' => $cc / 2.0, 'coupleCross' => $cc,
        ];
    }
    $newPath = $path;
    $newPath[] = $pid;
    $children = [
        tp_anc_node($pdo, tree_person($pdo, $fatherId ? (int)$fatherId : null), $depth + 1, $maxGen, $newPath, $ac, $cc, $count),
        tp_anc_node($pdo, tree_person($pdo, $motherId ? (int)$motherId : null), $depth + 1, $maxGen, $newPath, $ac, $cc, $count),
    ];
    $total = $children[0]['h'] + $children[1]['h'] + TP_SIB_GAP;
    $h = max($cc, $total);
    $w = $ac + TP_GAP_H + max($children[0]['w'], $children[1]['w']);
    return [
        'cardList' => [$person], 'children' => $children,
        'w' => $w, 'h' => $h, 'root' => $h / 2.0, 'coupleCross' => $cc,
    ];
}

/** Nachkommen-/Sanduhr-Knoten (Person + Partner, Kinder) im abstrakten Layout.
 *  $kind = 'desc' (Nachkommenbaum) oder 'hour' (Nachkommen-Teil der Sanduhr). */
function tp_desc_node(PDO $pdo, ?array $person, int $depth, int $maxGen, array $path, float $ac, float $cc, int &$count, string $kind = 'desc'): array
{
    $pid = $person ? (int)$person['id'] : 0;
    if ($pid === 0) {
        tp_count_card($count);
        return [
            'cardList' => [null], 'children' => [],
            'w' => $ac, 'h' => $cc, 'root' => $cc / 2.0, 'coupleCross' => $cc,
        ];
    }
    $expandCycle = !in_array($pid, $path, true);
    $allowKids   = ($maxGen === 0 || $depth < $maxGen);
    $spouseIds   = [];
    $childIds    = [];
    if ($kind === 'hour') {
        if ($allowKids) {
            [$spouseIds, $childIds] = tree_hour_family($pdo, $pid, true);
            if (!$expandCycle) {
                $spouseIds = [];
            }
        }
    } else {
        if ($allowKids && $expandCycle) {
            [$spouseIds, $childIds] = tree_hour_family($pdo, $pid, true);
        }
    }

    $cardList = [$person];
    tp_count_card($count);
    foreach ($spouseIds as $sid) {
        $sp = tree_person($pdo, (int)$sid);
        if ($sp) {
            $cardList[] = $sp;
            tp_count_card($count);
        }
    }
    $n = count($cardList);
    $coupleCross = $n * $cc + ($n - 1) * TP_COUPLE_GAP;

    $children = [];
    if ($childIds) {
        $newPath = $path;
        $newPath[] = $pid;
        foreach ($childIds as $cid) {
            $children[] = tp_desc_node($pdo, tree_person($pdo, (int)$cid), $depth + 1, $maxGen, $newPath, $ac, $cc, $count, $kind);
        }
    }
    $h = $coupleCross;
    if ($children) {
        $total = 0.0;
        $maxChildW = 0.0;
        foreach ($children as $ch) {
            $total += $ch['h'];
            $maxChildW = max($maxChildW, $ch['w']);
        }
        $total += TP_SIB_GAP * (count($children) - 1);
        $h = max($coupleCross, $total);
        $w = $ac + TP_GAP_H + $maxChildW;
    } else {
        $w = $ac;
    }
    return [
        'cardList' => $cardList, 'children' => $children,
        'w' => $w, 'h' => $h, 'root' => $h / 2.0, 'coupleCross' => $coupleCross,
    ];
}

/** Abstrakte Knoten in Karten/Linien umwandeln (gemeinsam für anc/desc/hour) */
function tp_collect_abs(array $node, float $uOff, float $vOff, float $ac, float $cc, array &$cards, array &$lines, bool $centerThis = false): void
{
    $root = $vOff + $node['root'];
    $start = $root - $node['coupleCross'] / 2.0;
    $uc = $uOff + $ac / 2.0;
    $n = count($node['cardList']);
    foreach ($node['cardList'] as $i => $p) {
        $cards[] = [
            'person' => $p,
            'u' => $uc,
            'v' => $start + $cc / 2.0 + $i * ($cc + TP_COUPLE_GAP),
            'center' => $centerThis && $i === 0,
        ];
    }
    if (!$node['children']) {
        return;
    }
    $children = $node['children'];
    $total = 0.0;
    foreach ($children as $ch) {
        $total += $ch['h'];
    }
    $total += TP_SIB_GAP * (count($children) - 1);
    $cStart = $vOff + ($node['h'] - $total) / 2.0;
    $childU = $uOff + $ac + TP_GAP_H;
    $midU   = $uOff + $ac + TP_GAP_H / 2.0;
    foreach ($children as $ch) {
        $childV = $cStart + $ch['root'];
        $lines[] = ['type' => 'parent', 'pts' => [
            [$uOff + $ac, $root], [$midU, $root], [$midU, $childV], [$childU, $childV],
        ]];
        tp_collect_abs($ch, $childU, $cStart, $ac, $cc, $cards, $lines, false);
        $cStart += $ch['h'] + TP_SIB_GAP;
    }
}

/** Abstrakte (u,v)-Punkte in SVG-mm umrechnen */
function tp_map_pt(string $map, float $u, float $v, float $totalU, float $pad): array
{
    if ($map === 'V') {
        return [$v + $pad, $u + $pad];
    }
    if ($map === 'ANC_V') {
        return [$v + $pad, $totalU - $u + $pad];
    }
    return [$u + $pad, $v + $pad];
}

/** Linie als SVG */
function tp_line_svg(string $type, array $pts): string
{
    $p = [];
    foreach ($pts as $pt) {
        $p[] = tp_num($pt[0]) . ',' . tp_num($pt[1]);
    }
    $color = $type === 'spouse' ? '#c62828' : '#9e9e9e';
    $width = $type === 'spouse' ? '0.55' : '0.45';
    return '<polyline points="' . implode(' ', $p) . '" fill="none" stroke="' . $color . '" stroke-width="' . $width . '" stroke-linejoin="round" stroke-linecap="round"/>';
}

/** Abstrakte Karten/Linien in ein fertiges Diagramm (0-basiert, mit Rand) umsetzen */
function tp_finalize_abs(PDO $pdo, array $cards, array $lines, string $map, float $totalU, float $totalV, float $pad, int $count, string $legend): array
{
    if ($map === 'H') {
        $W = $totalU + 2 * $pad;
        $H = $totalV + 2 * $pad;
    } else {
        $W = $totalV + 2 * $pad;
        $H = $totalU + 2 * $pad;
    }
    $body = '';
    foreach ($lines as $ln) {
        $mp = [];
        foreach ($ln['pts'] as $pt) {
            $mp[] = tp_map_pt($map, $pt[0], $pt[1], $totalU, $pad);
        }
        $body .= tp_line_svg($ln['type'], $mp);
    }
    foreach ($cards as $c) {
        [$cx, $cy] = tp_map_pt($map, $c['u'], $c['v'], $totalU, $pad);
        $body .= tp_card_svg($pdo, $c['person'], $cx, $cy, !empty($c['center']));
    }
    return ['w' => $W, 'h' => $H, 'body' => $body, 'count' => $count, 'legend' => $legend];
}

/** Ahnenkarte (dir = h|v) */
function tp_build_anc(PDO $pdo, array $person, int $gen, string $dir): array
{
    $count = 0;
    $maxGen = $gen === 0 ? 10 : $gen;   // "Alle" endet spätestens bei 10 Generationen
    $ac = $dir === 'v' ? TP_CARD_H : TP_CARD_W;
    $cc = $dir === 'v' ? TP_CARD_W : TP_CARD_H;
    $node = tp_anc_node($pdo, $person, 1, $maxGen, [], $ac, $cc, $count);
    $cards = [];
    $lines = [];
    tp_collect_abs($node, 0.0, 0.0, $ac, $cc, $cards, $lines, true);
    $map = $dir === 'v' ? 'ANC_V' : 'H';
    return tp_finalize_abs($pdo, $cards, $lines, $map, $node['w'], $node['h'], TP_PAD, $count, 'anc');
}

/** Nachkommenbaum (dir = h|v) */
function tp_build_desc(PDO $pdo, array $person, int $gen, string $dir): array
{
    $count = 0;
    $maxGen = $gen === 0 ? 10 : $gen;   // "Alle" endet spätestens bei 10 Generationen
    $ac = $dir === 'v' ? TP_CARD_H : TP_CARD_W;
    $cc = $dir === 'v' ? TP_CARD_W : TP_CARD_H;
    $node = tp_desc_node($pdo, $person, 1, $maxGen, [], $ac, $cc, $count, 'desc');
    $cards = [];
    $lines = [];
    tp_collect_abs($node, 0.0, 0.0, $ac, $cc, $cards, $lines, true);
    $map = $dir === 'v' ? 'V' : 'H';
    return tp_finalize_abs($pdo, $cards, $lines, $map, $node['w'], $node['h'], TP_PAD, $count, 'desc');
}

/** Sanduhr-Diagramm: Ahnen oben, Nachkommen unten, Hauptperson in der Mitte */
function tp_build_hour(PDO $pdo, array $person, int $gen): array
{
    $count = 0;
    $maxGen = $gen === 0 ? 10 : $gen;   // "Alle" endet spätestens bei 10 Generationen
    $ac = TP_CARD_H;
    $cc = TP_CARD_W;
    $mainId = (int)$person['id'];

    $anc = tp_anc_node($pdo, $person, 1, $maxGen, [], $ac, $cc, $count);
    $aCards = [];
    $aLines = [];
    tp_collect_abs($anc, 0.0, 0.0, $ac, $cc, $aCards, $aLines, true);

    $kidNodes = [];
    if ($maxGen >= 2) {
        [, $childIds] = tree_hour_family($pdo, $mainId, true);
        $newPath = [$mainId];
        foreach ($childIds as $cid) {
            $kidNodes[] = tp_desc_node($pdo, tree_person($pdo, (int)$cid), 2, $maxGen, $newPath, $ac, $cc, $count, 'hour');
        }
    }

    $kidsW = 0.0;
    $kidsMaxH = 0.0;
    if ($kidNodes) {
        foreach ($kidNodes as $kn) {
            $kidsW += $kn['h'];
            $kidsMaxH = max($kidsMaxH, $kn['w']);
        }
        $kidsW += TP_SIB_GAP * (count($kidNodes) - 1);
    }

    $combinedW = max($anc['h'], $kidsW, TP_CARD_W);
    $totalH = $anc['w'] + ($kidNodes ? TP_GAP_V + $kidsMaxH : 0.0);
    $shiftAncX = $combinedW / 2.0 - $anc['root'];
    $mainCx = $combinedW / 2.0;
    $mainBottom = $anc['w'];
    $topBase = $anc['w'] + TP_GAP_V;

    // Erst Linien, dann Karten sammeln (Linien liegen unter den Karten)
    $svgLines = '';
    $svgCards = '';
    $cardSvg = function (array $card, float $cx, float $cy) use ($pdo): string {
        return tp_card_svg($pdo, $card['person'], $cx, $cy, !empty($card['center']));
    };

    // Ahnen-Teil
    foreach ($aLines as $ln) {
        $mp = [];
        foreach ($ln['pts'] as $pt) {
            $mp[] = [$pt[1] + $shiftAncX, $mainBottom - $pt[0]];
        }
        $svgLines .= tp_line_svg($ln['type'], $mp);
    }
    foreach ($aCards as $c) {
        $svgCards .= $cardSvg($c, $c['v'] + $shiftAncX, $mainBottom - $c['u']);
    }

    // Nachkommen-Teil
    if ($kidNodes) {
        $kidShiftX = ($combinedW - $kidsW) / 2.0;
        $cStart = 0.0;
        $busY = $mainBottom + TP_GAP_V / 2.0;
        foreach ($kidNodes as $kn) {
            $kCards = [];
            $kLines = [];
            tp_collect_abs($kn, 0.0, 0.0, $ac, $cc, $kCards, $kLines, false);
            $kidTopX = $kidShiftX + $cStart + $kn['root'];
            $svgLines .= tp_line_svg('parent', [
                [$mainCx, $mainBottom], [$mainCx, $busY], [$kidTopX, $busY], [$kidTopX, $topBase],
            ]);
            foreach ($kLines as $ln) {
                $mp = [];
                foreach ($ln['pts'] as $pt) {
                    $mp[] = [$kidShiftX + $cStart + $pt[1], $topBase + $pt[0]];
                }
                $svgLines .= tp_line_svg($ln['type'], $mp);
            }
            foreach ($kCards as $c) {
                $svgCards .= $cardSvg($c, $kidShiftX + $cStart + $c['v'], $topBase + $c['u']);
            }
            $cStart += $kn['h'] + TP_SIB_GAP;
        }
    }

    $pad = TP_PAD;
    $W = $combinedW + 2 * $pad;
    $H = $totalH + 2 * $pad;
    // Alle Koordinaten um den Rand verschieben
    $body = '<g transform="translate(' . tp_num($pad) . ',' . tp_num($pad) . ')">' . $svgLines . $svgCards . '</g>';
    return ['w' => $W, 'h' => $H, 'body' => $body, 'count' => $count, 'legend' => 'hour'];
}

/** Beziehungsdiagramm: Positionen und Linien wie in tree_rel(), in mm umgerechnet */
function tp_build_rel(PDO $pdo, array $person, int $gen): array
{
    $cid = (int)$person['id'];
    $byName = function (array $ids) use ($pdo): array {
        usort($ids, function ($a, $b) use ($pdo) {
            return strcmp(tree_name(tree_person($pdo, (int)$a)), tree_name(tree_person($pdo, (int)$b)));
        });
        return $ids;
    };

    $fams = [];
    $addFam = function (array $row) use (&$fams): void {
        $fams[(int)$row['id']] = $row;
    };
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
    $spouseC = [];
    $gcByChild = [];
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

    $sp = $byName(array_keys($spouseP));
    foreach ($sp as $i => $id) {
        $put($id, $cx + 240, (int)round($cy + ($i - (count($sp) - 1) / 2) * 90));
    }
    if ($fatherId && $motherId) {
        $put((int)$fatherId, $cx - 120, 240);
        $put((int)$motherId, $cx + 120, 240);
    } elseif ($fatherId) {
        $put((int)$fatherId, $cx, 240);
    } elseif ($motherId) {
        $put((int)$motherId, $cx, 240);
    }
    foreach ($sib as $i => $id) {
        $put($id, $cx - 250 - $i * 230, $cy);
    }
    foreach ([[(int)$fatherId, [$cx - 360, $cx - 140]], [(int)$motherId, [$cx + 140, $cx + 360]]] as [$q, $slots]) {
        if (!$q) { continue; }
        foreach (tree_rel_parent_fams($pdo, $q) as $f) {
            foreach ([['husband_id', $slots[0]], ['wife_id', $slots[1]]] as [$key, $x]) {
                $gid = (int)($f[$key] ?? 0);
                if ($gid) { $put($gid, $x, 90); }
            }
        }
    }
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

    $rawLines = [];
    $bandOff = [];
    foreach ($fams as $f) {
        $h = (int)($f['husband_id'] ?? 0);
        $w = (int)($f['wife_id'] ?? 0);
        if ($h && $w && isset($pos[$h], $pos[$w])) {
            $rawLines[] = ['type' => 'spouse', 'pts' => [$pos[$h], $pos[$w]]];
        }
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
        $off = $bandOff[$ay] ?? 0;
        $bandOff[$ay] = $off + 16;
        $by = (int)round(($ay + $kidPts[0][1]) / 2) + $off;
        foreach ($kidPts as $kp) {
            $rawLines[] = ['type' => 'parent', 'pts' => [[$ax, $ay], [$ax, $by], [$kp[0], $by], [$kp[0], $kp[1]]]];
        }
    }

    $scale = TP_REL_SCALE;
    $minX = INF; $minY = INF; $maxX = -INF; $maxY = -INF;
    $mmCards = [];
    foreach ($pos as $id => $xy) {
        $x = $xy[0] * $scale;
        $y = $xy[1] * $scale;
        $minX = min($minX, $x - TP_CARD_W / 2);
        $maxX = max($maxX, $x + TP_CARD_W / 2);
        $minY = min($minY, $y - TP_CARD_H / 2);
        $maxY = max($maxY, $y + TP_CARD_H / 2);
        $mmCards[] = ['id' => (int)$id, 'x' => $x, 'y' => $y];
    }
    $mmLines = [];
    foreach ($rawLines as $ln) {
        $pts = [];
        foreach ($ln['pts'] as $pt) {
            $x = $pt[0] * $scale;
            $y = $pt[1] * $scale;
            $minX = min($minX, $x);
            $maxX = max($maxX, $x);
            $minY = min($minY, $y);
            $maxY = max($maxY, $y);
            $pts[] = [$x, $y];
        }
        $mmLines[] = ['type' => $ln['type'], 'pts' => $pts];
    }
    $pad = TP_PAD;
    $sx = $pad - $minX;
    $sy = $pad - $minY;
    $body = '';
    foreach ($mmLines as $ln) {
        $pts = [];
        foreach ($ln['pts'] as $pt) {
            $pts[] = [$pt[0] + $sx, $pt[1] + $sy];
        }
        $body .= tp_line_svg($ln['type'], $pts);
    }
    foreach ($mmCards as $c) {
        $body .= tp_card_svg($pdo, tree_person($pdo, $c['id']), $c['x'] + $sx, $c['y'] + $sy, $c['id'] === $cid);
    }
    return [
        'w' => ($maxX - $minX) + 2 * $pad,
        'h' => ($maxY - $minY) + 2 * $pad,
        'body' => $body,
        'count' => count($pos),
        'legend' => 'rel',
    ];
}

/** Fächerdiagramm (Ahnenfan) als Druck-SVG in mm */
function tp_build_fan(PDO $pdo, array $person, int $gen): array
{
    $cid = (int)$person['id'];
    if ($gen === 0) {
        $g = 0;
        $cur = [$cid];
        while ($g < 10) {
            $has = false;
            $next = [];
            foreach ($cur as $pid) {
                [$f, $m] = $pid ? tree_parents($pdo, (int)$pid) : [null, null];
                $has = $has || $f !== null || $m !== null;
                $next[] = $f ? (int)$f : 0;
                $next[] = $m ? (int)$m : 0;
            }
            if (!$has) {
                break;
            }
            $g++;
            $cur = $next;
        }
        $gen = max(1, $g);
    } else {
        $gen = max(1, min(10, $gen));
    }

    $sc   = TP_FAN_SCALE;
    $R0   = 70 * $sc;
    $RW   = 62 * $sc;
    $maxR = $R0 + $gen * $RW;
    $bgR  = $maxR + 10 * $sc;
    $pad  = TP_PAD;
    $side = 2 * $bgR + 2 * $pad;
    $cx   = $side / 2.0;
    $cy   = $side / 2.0;

    $pt = function (float $a, float $r) use ($cx, $cy): array {
        $rad = $a * M_PI / 180.0;
        return [$cx - $r * sin($rad), $cy - $r * cos($rad)];
    };

    $body = '';
    $body .= '<circle cx="' . tp_num($cx) . '" cy="' . tp_num($cy) . '" r="' . tp_num($bgR) . '" fill="#fafbfc"/>';

    $wedge = function (int $g, int $k, ?int $pid) use ($R0, $RW, $pdo, $pt, $sc): string {
        $span = 360.0 / (2 ** $g);
        $a1 = $k * $span;
        $a2 = $a1 + $span;
        $rIn  = $R0 + ($g - 1) * $RW + 2 * $sc;
        $rOut = $R0 + $g * $RW - 2 * $sc;
        [$x1, $y1] = $pt($a1, $rOut);
        [$x2, $y2] = $pt($a2, $rOut);
        [$x3, $y3] = $pt($a2, $rIn);
        [$x4, $y4] = $pt($a1, $rIn);
        $large = $span > 180 ? 1 : 0;
        $d = 'M' . tp_num($x1) . ',' . tp_num($y1)
           . 'A' . tp_num($rOut) . ',' . tp_num($rOut) . ' 0 ' . $large . ' 0 ' . tp_num($x2) . ',' . tp_num($y2)
           . 'L' . tp_num($x3) . ',' . tp_num($y3)
           . 'A' . tp_num($rIn) . ',' . tp_num($rIn) . ' 0 ' . $large . ' 1 ' . tp_num($x4) . ',' . tp_num($y4)
           . 'Z';

        $p = $pid ? tree_person($pdo, $pid) : null;
        $am = ($a1 + $a2) / 2.0;
        $midR = ($rIn + $rOut) / 2.0;
        [$tx, $ty] = $pt($am, $midR);
        $rad = $am * M_PI / 180.0;
        $rot = rad2deg(atan2(-cos($rad), -sin($rad)));
        if ($rot > 90) {
            $rot -= 180;
        } elseif ($rot < -90) {
            $rot += 180;
        }
        // Beschriftung liegt längs des Radius (wie am Bildschirm): verfügbar ist
        // die Ringbreite, nicht die Bogenlänge des Sektors.
        $avail = ($rOut - $rIn) * 1.02;
        if ($p) {
            $fill = '#dbe7f3';
            $fs = $g <= 1 ? 13 * $sc : ($g <= 2 ? 12 * $sc : 11 * $sc);
            $label = tp_fit_text(tree_name($p), $fs, $avail, false);
            $col = '#263238';
        } else {
            $fill = '#ececec';
            $label = '';
            $col = '#757575';
            if ($g <= 2) {
                $fs = ($g <= 1 ? 12 : 10) * $sc;
                $label = tp_fit_text(L('tree.unknown'), $fs, $avail, false);
            } else {
                $fs = 11 * $sc;
            }
        }
        $out = '<path d="' . $d . '" fill="' . $fill . '" stroke="#ffffff" stroke-width="0.5" stroke-linejoin="round"/>';
        if ($label !== '' && $label !== '…') {
            $out .= '<text x="' . tp_num($tx) . '" y="' . tp_num($ty) . '" font-size="' . tp_num($fs) . '"'
                  . ' fill="' . $col . '" text-anchor="middle" dominant-baseline="middle"'
                  . ' transform="rotate(' . tp_num(round($rot)) . ' ' . tp_num($tx) . ' ' . tp_num($ty) . ')">'
                  . tp_esc($label) . '</text>';
        }
        return $out;
    };

    $cur = [$cid];
    for ($g = 1; $g <= $gen; $g++) {
        $n = count($cur);
        $nextF = [];
        $nextM = [];
        for ($k = 0; $k < $n; $k++) {
            $pid = $cur[$k];
            [$f, $m] = $pid ? tree_parents($pdo, (int)$pid) : [null, null];
            $body .= $wedge($g, $k, $f ? (int)$f : null);
            $body .= $wedge($g, $k + $n, $m ? (int)$m : null);
            $nextF[] = $f ? (int)$f : 0;
            $nextM[] = $m ? (int)$m : 0;
        }
        $cur = array_merge($nextF, $nextM);
    }

    $rCenter = (70 - 4) * $sc;
    $body .= '<circle cx="' . tp_num($cx) . '" cy="' . tp_num($cy) . '" r="' . tp_num($rCenter) . '" fill="#1976d2"/>';
    if (is_privacy_restricted() && person_is_living($person)) {
        $gn = tp_fit_text(L('privacy.living_person'), 12 * $sc, 2 * $rCenter - 4, true);
        $sn = '';
    } else {
        $gn = tp_fit_text((string)$person['given_name'], 12 * $sc, 2 * $rCenter - 4, true);
        $sn = tp_fit_text((string)$person['surname'], 12 * $sc, 2 * $rCenter - 4, true);
    }
    if ($gn !== '') {
        $body .= '<text x="' . tp_num($cx) . '" y="' . tp_num($cy - 6 * $sc) . '" font-size="' . tp_num(12 * $sc) . '"'
               . ' fill="#ffffff" text-anchor="middle" dominant-baseline="middle" font-weight="bold">' . tp_esc($gn) . '</text>';
    }
    if ($sn !== '') {
        $body .= '<text x="' . tp_num($cx) . '" y="' . tp_num($cy + 10 * $sc) . '" font-size="' . tp_num(12 * $sc) . '"'
               . ' fill="#ffffff" text-anchor="middle" dominant-baseline="middle" font-weight="bold">' . tp_esc($sn) . '</text>';
    }

    return ['w' => $side, 'h' => $side, 'body' => $body, 'count' => 1, 'legend' => 'fan'];
}

/** Papierformate (Hochformat, Breite × Höhe in mm) */
function tp_paper_sizes(): array
{
    return [
        'A4' => [210.0, 297.0],
        'A3' => [297.0, 420.0],
        'A2' => [420.0, 594.0],
        'A1' => [594.0, 841.0],
        'A0' => [841.0, 1189.0],
    ];
}

/** Seitenmaße für Papier + Ausrichtung */
function tp_orient_dims(string $paper, string $orient): array
{
    $sizes = tp_paper_sizes();
    if (!isset($sizes[$paper])) {
        $paper = 'A4';
    }
    [$w, $h] = $sizes[$paper];
    if ($orient === 'landscape') {
        return [$h, $w];
    }
    return [$w, $h];
}

/** Satzspiegel einer Seite: Kopf-/Fußleiste und Kachelbereich in mm */
function tp_sheet_geom(float $pw, float $ph): array
{
    $m = TP_MARGIN;
    return [
        'pw' => $pw, 'ph' => $ph, 'm' => $m,
        'tileX' => $m,
        'tileY' => $m + TP_BAND_TOP,
        'tileW' => $pw - 2 * $m,
        'tileH' => $ph - 2 * $m - TP_BAND_TOP - TP_BAND_BOT,
    ];
}

/** Druckplan für eine feste Ausrichtung berechnen */
function tp_plan_one(array $diag, string $paper, string $orient, string $mode, float $overlap, int $scalePct, ?int $manCols, ?int $manRows): array
{
    [$pw, $ph] = tp_orient_dims($paper, $orient);
    $geom = tp_sheet_geom($pw, $ph);
    $tileW = $geom['tileW'];
    $tileH = $geom['tileH'];
    $dw = max(1.0, (float)$diag['w']);
    $dh = max(1.0, (float)$diag['h']);
    $ptPerMm = 72.0 / 25.4;

    $base = [
        'ok' => true, 'error' => '', 'mode' => $mode, 'paper' => $paper, 'orient' => $orient,
        'pw' => $pw, 'ph' => $ph, 'geom' => $geom, 'scalePct' => $scalePct,
        'overlap' => 0.0, 'cols' => 1, 'rows' => 1, 'sheetCount' => 1,
        'pages' => 1, 'planFirst' => false, 'tiles' => [], 'factor' => 1.0,
        'minFontPt' => 0.0, 'warnSmall' => false, 'tileArea' => $tileW * $tileH,
        'pitchX' => $tileW, 'pitchY' => $tileH,
    ];

    if ($mode === 'fit') {
        $factor = min($tileW / $dw, $tileH / $dh, 1.0);
        if ($factor <= 0.001) {
            $factor = 0.001;
        }
        $vw = $tileW / $factor;
        $vh = $tileH / $factor;
        $offX = ($vw - $dw) / 2.0;
        $offY = ($vh - $dh) / 2.0;
        $minPt = TP_FONT_DATES * $factor * $ptPerMm;
        $base['factor'] = $factor;
        $base['minFontPt'] = $minPt;
        $base['warnSmall'] = $minPt < 7.0;
        $base['tiles'] = [[
            'r' => 1, 'c' => 1, 'idx' => 1,
            'vx' => -$offX, 'vy' => -$offY, 'vw' => $vw, 'vh' => $vh,
        ]];
        return $base;
    }

    // Poster-Modus: Kacheln in fester Größe
    $overlap = max(0.0, min($overlap, $tileW * 0.4, $tileH * 0.4));
    $base['overlap'] = $overlap;
    $pitchX = $tileW - $overlap;
    $pitchY = $tileH - $overlap;

    if ($manCols !== null && $manCols >= 1 && $manRows !== null && $manRows >= 1) {
        $cols = $manCols;
        $rows = $manRows;
        if ($cols * $rows > TP_MAX_SHEETS) {
            $base['ok'] = false;
            $base['error'] = L('tree.print.too_many_sheets', (string)($cols * $rows), (string)TP_MAX_SHEETS);
            return $base;
        }
        $factor = min(($cols * $pitchX + $overlap) / $dw, ($rows * $pitchY + $overlap) / $dh);
    } else {
        $factor = max(0.01, $scalePct / 100.0);
        $wf = $dw * $factor;
        $hf = $dh * $factor;
        $cols = $wf <= $tileW + 1e-6 ? 1 : (int)ceil(($wf - $overlap) / $pitchX - 1e-9);
        $rows = $hf <= $tileH + 1e-6 ? 1 : (int)ceil(($hf - $overlap) / $pitchY - 1e-9);
        $cols = max(1, $cols);
        $rows = max(1, $rows);
        if ($cols * $rows > TP_MAX_SHEETS) {
            $base['ok'] = false;
            $base['error'] = L('tree.print.too_many_sheets', (string)($cols * $rows), (string)TP_MAX_SHEETS);
            return $base;
        }
    }
    if ($factor <= 0.001) {
        $factor = 0.001;
    }
    $tiles = [];
    for ($r = 1; $r <= $rows; $r++) {
        for ($c = 1; $c <= $cols; $c++) {
            $idx = ($r - 1) * $cols + $c;
            $tiles[] = [
                'r' => $r, 'c' => $c, 'idx' => $idx,
                'vx' => ($c - 1) * $pitchX / $factor,
                'vy' => ($r - 1) * $pitchY / $factor,
                'vw' => $tileW / $factor,
                'vh' => $tileH / $factor,
            ];
        }
    }
    $minPt = TP_FONT_DATES * $factor * $ptPerMm;
    $base['factor'] = $factor;
    $base['scalePct'] = (int)round($factor * 100);
    $base['cols'] = $cols;
    $base['rows'] = $rows;
    $base['sheetCount'] = $cols * $rows;
    $base['planFirst'] = $cols * $rows > 1;
    $base['pages'] = $base['sheetCount'] + ($base['planFirst'] ? 1 : 0);
    $base['tiles'] = $tiles;
    $base['minFontPt'] = $minPt;
    $base['warnSmall'] = $minPt < 7.0;
    $base['pitchX'] = $pitchX;
    $base['pitchY'] = $pitchY;
    return $base;
}

/** Druckplan inkl. automatischer Ausrichtungswahl */
function tp_compute_plan(array $diag, string $paper, string $orient, string $mode, float $overlap, int $scalePct, ?int $manCols = null, ?int $manRows = null): array
{
    if ($orient === 'portrait' || $orient === 'landscape') {
        return tp_plan_one($diag, $paper, $orient, $mode, $overlap, $scalePct, $manCols, $manRows);
    }
    $p = tp_plan_one($diag, $paper, 'portrait', $mode, $overlap, $scalePct, $manCols, $manRows);
    $l = tp_plan_one($diag, $paper, 'landscape', $mode, $overlap, $scalePct, $manCols, $manRows);
    if (!$p['ok'] && !$l['ok']) {
        return $p;
    }
    if (!$p['ok']) {
        return $l;
    }
    if (!$l['ok']) {
        return $p;
    }
    if ($mode === 'fit') {
        return $l['factor'] > $p['factor'] + 0.001 ? $l : $p;
    }
    if ($l['sheetCount'] !== $p['sheetCount']) {
        return $l['sheetCount'] < $p['sheetCount'] ? $l : $p;
    }
    if (abs($l['factor'] - $p['factor']) > 0.001 && $manCols === null) {
        return $l['factor'] > $p['factor'] ? $l : $p;
    }
    if (abs($l['tileArea'] - $p['tileArea']) > 0.5) {
        return $l['tileArea'] > $p['tileArea'] ? $l : $p;
    }
    return $p;
}

/** Diagramm-SVG für eine Kachel / Seite */
function tp_diagram_svg(array $diag, array $tile, float $svgW, float $svgH): string
{
    $vb = tp_num($tile['vx']) . ' ' . tp_num($tile['vy']) . ' ' . tp_num($tile['vw']) . ' ' . tp_num($tile['vh']);
    return '<svg xmlns="http://www.w3.org/2000/svg" width="' . tp_num($svgW) . 'mm" height="' . tp_num($svgH) . 'mm"'
         . ' viewBox="' . $vb . '" font-family="' . TP_FAMILY . '" preserveAspectRatio="xMidYMid meet">'
         . $diag['body'] . '</svg>';
}

/** Legende (Kurzform) für Seitenfuß */
function tp_legend_text(string $legend): string
{
    $parts = [L('tree.print.legend_person'), L('tree.print.legend_living'), L('tree.print.legend_unknown')];
    if ($legend === 'rel') {
        $parts[] = L('tree.print.legend_parent_child');
        $parts[] = L('tree.print.legend_partnership');
    } elseif ($legend === 'fan') {
        $parts = [L('tree.print.legend_fan'), L('tree.print.legend_living')];
    }
    return implode(' · ', $parts);
}

/** Nachbarhinweise für eine Kachel */
function tp_neighbor_text(array $plan, int $r, int $c, int $idx): string
{
    if ($plan['mode'] !== 'poster' || $plan['sheetCount'] <= 1) {
        return '';
    }
    $cols = (int)$plan['cols'];
    $rows = (int)$plan['rows'];
    $parts = [];
    if ($r > 1) {
        $parts[] = L('tree.print.neighbor_top', (string)($idx - $cols));
    }
    if ($r < $rows) {
        $parts[] = L('tree.print.neighbor_bottom', (string)($idx + $cols));
    }
    if ($c > 1) {
        $parts[] = L('tree.print.neighbor_left', (string)($idx - 1));
    }
    if ($c < $cols) {
        $parts[] = L('tree.print.neighbor_right', (string)($idx + 1));
    }
    return $parts ? L('tree.print.neighbors', implode(' · ', $parts)) : '';
}

/** Schnittmarken einer Kachel als SVG-Overlay (Seitenkoordinaten in mm) */
function tp_crop_marks_svg(array $geom): string
{
    $x0 = $geom['tileX'];
    $y0 = $geom['tileY'];
    $x1 = $x0 + $geom['tileW'];
    $y1 = $y0 + $geom['tileH'];
    $len = 3.0;
    $gap = 0.6;
    $segs = [
        [$x0 - $len, $y0, $x0 - $gap, $y0], [$x0, $y0 - $len, $x0, $y0 - $gap],
        [$x1 + $gap, $y0, $x1 + $len, $y0], [$x1, $y0 - $len, $x1, $y0 - $gap],
        [$x0 - $len, $y1, $x0 - $gap, $y1], [$x0, $y1 + $gap, $x0, $y1 + $len],
        [$x1 + $gap, $y1, $x1 + $len, $y1], [$x1, $y1 + $gap, $x1, $y1 + $len],
    ];
    $svg = '<svg class="tp-marks" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . tp_num($geom['pw']) . ' ' . tp_num($geom['ph']) . '">';
    foreach ($segs as $s) {
        $svg .= '<line x1="' . tp_num($s[0]) . '" y1="' . tp_num($s[1]) . '" x2="' . tp_num($s[2]) . '" y2="' . tp_num($s[3]) . '" stroke="#555555" stroke-width="0.25"/>';
    }
    return $svg . '</svg>';
}

/** Druckseite (Karte) als HTML: Kopf, Diagramm-SVG, Fuß, ggf. Schnittmarken */
/** CSP-konforme dynamische CSS-Werte als data-Attribut (setzt site.js per CSSOM). */
function tp_css_attr(array $props): string
{
    return ' data-css="' . e(json_encode($props)) . '"';
}

function tp_sheet_html(array $diag, array $plan, array $tile, string $title, int $idx, int $total): string
{
    $geom = $plan['geom'];
    $poster = $plan['mode'] === 'poster';
    $info = $poster
        ? L('tree.print.sheet_info', (string)$tile['r'], (string)$tile['c'], (string)$idx, (string)$total)
        : L('tree.print.sheet_single');
    $titleTxt = tp_fit_text_plain($title, 90);
    $legend = tp_legend_text($diag['legend']);
    $neigh  = tp_neighbor_text($plan, (int)$tile['r'], (int)$tile['c'], $idx);
    $foot2  = trim(implode('  ', array_filter([$neigh, ($poster && $total > 1) ? L('tree.print.cut_hint') : ''])));

    $html  = '<section class="tp-sheet"' . tp_css_attr([
        'width' => tp_num($geom['pw']) . 'mm',
        'height' => tp_num($geom['ph']) . 'mm',
    ]) . '>';
    $html .= '<div class="tp-head"' . tp_css_attr([
        'left' => tp_num($geom['m']) . 'mm',
        'top' => tp_num($geom['m']) . 'mm',
        'width' => tp_num($geom['pw'] - 2 * $geom['m']) . 'mm',
        'height' => tp_num(TP_BAND_TOP) . 'mm',
    ]) . '>'
           . '<span class="tp-head-title">' . e($titleTxt) . '</span>'
           . '<span class="tp-head-info">' . e($info) . '</span></div>';
    $html .= '<div class="tp-art"' . tp_css_attr([
        'left' => tp_num($geom['tileX']) . 'mm',
        'top' => tp_num($geom['tileY']) . 'mm',
        'width' => tp_num($geom['tileW']) . 'mm',
        'height' => tp_num($geom['tileH']) . 'mm',
    ]) . '>'
           . tp_diagram_svg($diag, $tile, $geom['tileW'], $geom['tileH']) . '</div>';
    $html .= '<div class="tp-foot"' . tp_css_attr([
        'left' => tp_num($geom['m']) . 'mm',
        'top' => tp_num($geom['ph'] - $geom['m'] - TP_BAND_BOT) . 'mm',
        'width' => tp_num($geom['pw'] - 2 * $geom['m']) . 'mm',
        'height' => tp_num(TP_BAND_BOT) . 'mm',
    ]) . '>'
           . '<div class="tp-foot-l1">' . e($legend) . '</div>'
           . '<div class="tp-foot-l2">' . e($foot2) . '</div></div>';
    if ($poster && $total > 1) {
        $html .= tp_crop_marks_svg($geom);
    }
    $html .= '</section>';
    return $html;
}

/** Langer Text ohne Umbruch auf Zeichenzahl begrenzen (nur für Kopfzeile) */
function tp_fit_text_plain(string $s, int $maxChars): string
{
    if (mb_strlen($s) <= $maxChars) {
        return $s;
    }
    return mb_substr($s, 0, $maxChars - 1) . '…';
}

/** Klebeplan-/Übersichtsblatt als HTML */
function tp_plan_sheet_html(array $diag, array $plan, string $title, array $metaLines): string
{
    $geom = $plan['geom'];
    $m = $geom['m'];
    $tileX = $geom['tileX'];
    $tileY = $geom['tileY'];
    $tileW = $geom['tileW'];
    $tileH = $geom['tileH'];

    $html  = '<section class="tp-sheet tp-plan-sheet"' . tp_css_attr([
        'width' => tp_num($geom['pw']) . 'mm',
        'height' => tp_num($geom['ph']) . 'mm',
    ]) . '>';
    $html .= '<div class="tp-plan-head"' . tp_css_attr([
        'left' => tp_num($tileX) . 'mm',
        'top' => tp_num($tileY) . 'mm',
        'width' => tp_num($tileW) . 'mm',
    ]) . '>';
    $html .= '<div class="tp-plan-title">' . e(L('tree.print.glue_title')) . '</div>';
    $html .= '<div class="tp-plan-sub">' . e($title) . '</div></div>';

    // Metadatenblock
    $metaTop = $tileY + 17.0;
    $html .= '<div class="tp-plan-meta"' . tp_css_attr([
        'left' => tp_num($tileX) . 'mm',
        'top' => tp_num($metaTop) . 'mm',
        'width' => tp_num($tileW) . 'mm',
    ]) . '>';
    foreach ($metaLines as $ln) {
        $html .= '<div>' . e($ln) . '</div>';
    }
    $html .= '</div>';

    $metaH = 6.0 + 4.4 * count($metaLines);
    $hintH = 7.0;
    $boxTop = $metaTop + $metaH;
    $boxH = max(20.0, $tileY + $tileH - $boxTop - $hintH);
    $boxW = $tileW;

    $factor = (float)$plan['factor'];
    $Wf = $diag['w'] * $factor;
    $Hf = $diag['h'] * $factor;
    $sc = min($boxW / $Wf, $boxH / $Hf);
    $svgW = $Wf * $sc;
    $svgH = $Hf * $sc;
    $svgX = $tileX + ($boxW - $svgW) / 2.0;
    $svgY = $boxTop + ($boxH - $svgH) / 2.0;

    $pitchX = (float)$plan['pitchX'];
    $pitchY = (float)$plan['pitchY'];
    $cols = (int)$plan['cols'];
    $rows = (int)$plan['rows'];
    $fontUser = 4.2 / $sc;      // 4,2 mm auf Papier
    $smallUser = 3.0 / $sc;
    $swUser = 0.35 / $sc;

    $inner = '<g transform="scale(' . tp_num($factor) . ')">' . $diag['body'] . '</g>';
    // Rasterlinien (Kachelgrenzen)
    for ($c = 1; $c < $cols; $c++) {
        $gx = $c * $pitchX;
        $inner .= '<line x1="' . tp_num($gx) . '" y1="0" x2="' . tp_num($gx) . '" y2="' . tp_num($Hf) . '" stroke="#1976d2" stroke-width="' . tp_num($swUser) . '" stroke-dasharray="' . tp_num(2 / $sc) . ' ' . tp_num(1.5 / $sc) . '"/>';
    }
    for ($r = 1; $r < $rows; $r++) {
        $gy = $r * $pitchY;
        $inner .= '<line x1="0" y1="' . tp_num($gy) . '" x2="' . tp_num($Wf) . '" y2="' . tp_num($gy) . '" stroke="#1976d2" stroke-width="' . tp_num($swUser) . '" stroke-dasharray="' . tp_num(2 / $sc) . ' ' . tp_num(1.5 / $sc) . '"/>';
    }
    // Blattnummern in den Kachelmitten
    for ($r = 1; $r <= $rows; $r++) {
        for ($c = 1; $c <= $cols; $c++) {
            $idx = ($r - 1) * $cols + $c;
            $x0 = ($c - 1) * $pitchX;
            $x1 = min($x0 + $geom['tileW'], $Wf);
            $y0 = ($r - 1) * $pitchY;
            $y1 = min($y0 + $geom['tileH'], $Hf);
            $cx = ($x0 + $x1) / 2.0;
            $cy = ($y0 + $y1) / 2.0;
            $lbl = (string)$idx;
            $bw = (strlen($lbl) * 0.62 + 1.4) * $fontUser;
            $bh = $fontUser * 1.5;
            $inner .= '<rect x="' . tp_num($cx - $bw / 2) . '" y="' . tp_num($cy - $bh / 2) . '" width="' . tp_num($bw) . '" height="' . tp_num($bh) . '" rx="' . tp_num(0.6 / $sc) . '" fill="#ffffff" fill-opacity="0.88" stroke="#1976d2" stroke-width="' . tp_num(0.25 / $sc) . '"/>';
            $inner .= '<text x="' . tp_num($cx) . '" y="' . tp_num($cy + 0.1 * $fontUser) . '" font-size="' . tp_num($fontUser) . '" fill="#1976d2" text-anchor="middle" dominant-baseline="middle" font-weight="bold">' . tp_esc($lbl) . '</text>';
        }
    }
    $inner .= '<rect x="' . tp_num($swUser / 2) . '" y="' . tp_num($swUser / 2) . '" width="' . tp_num($Wf - $swUser) . '" height="' . tp_num($Hf - $swUser) . '" fill="none" stroke="#90a4ae" stroke-width="' . tp_num($swUser) . '"/>';

    $vb = '0 0 ' . tp_num($Wf) . ' ' . tp_num($Hf);
    $html .= '<div class="tp-plan-art"' . tp_css_attr([
        'left' => tp_num($svgX) . 'mm',
        'top' => tp_num($svgY) . 'mm',
        'width' => tp_num($svgW) . 'mm',
        'height' => tp_num($svgH) . 'mm',
    ]) . '>'
           . '<svg xmlns="http://www.w3.org/2000/svg" width="' . tp_num($svgW) . 'mm" height="' . tp_num($svgH) . 'mm" viewBox="' . $vb . '" font-family="' . TP_FAMILY . '">'
           . $inner . '</svg></div>';

    $hint = L('tree.print.glue_hint', (string)(int)round((float)$plan['overlap']));
    $html .= '<div class="tp-plan-hint"' . tp_css_attr([
        'left' => tp_num($tileX) . 'mm',
        'top' => tp_num($tileY + $tileH - $hintH) . 'mm',
        'width' => tp_num($tileW) . 'mm',
        'height' => tp_num($hintH - 1) . 'mm',
    ]) . '>' . e($hint) . '</div>';

    $legend = tp_legend_text($diag['legend']);
    $html .= '<div class="tp-foot"' . tp_css_attr([
        'left' => tp_num($m) . 'mm',
        'top' => tp_num($geom['ph'] - $m - TP_BAND_BOT) . 'mm',
        'width' => tp_num($geom['pw'] - 2 * $m) . 'mm',
        'height' => tp_num(TP_BAND_BOT) . 'mm',
    ]) . '>'
           . '<div class="tp-foot-l1">' . e($legend) . '</div>'
           . '<div class="tp-foot-l2">' . e(L('tree.print.cut_hint')) . '</div></div>';
    $html .= '</section>';
    return $html;
}
