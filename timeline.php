<?php
/**
 * Zeitleiste (wie in Gramps Web): alle Ereignisse des Stammbaums als farbige
 * Marker auf einer Jahresachse — Geburt, Tod, Heirat, Census usw. Mehrere
 * Ereignisse im selben Jahr werden übereinander gestapelt ("Lanes").
 * Klick auf einen Marker öffnet die Ereignis-Detailseite.
 */
require_once __DIR__ . '/includes/functions.php';
require_login();

/** Jahr aus einem Datumsfeld ziehen (funktioniert auch mit „ca. 1865“) */
function tl_year($v): ?int
{
    if (!$v || !preg_match('/\b(\d{3,4})\b/', (string)$v, $m)) {
        return null;
    }
    $y = (int)$m[1];
    return ($y >= 1000 && $y <= 2100) ? $y : null;
}

/** Ereignistypen: englischer Gramps-Typ => [Anzeigename, Farbe] */
$TYPES = [
    'birth'          => [L('col.birth'),       '#2e7d32'],
    'death'          => [L('col.death'),       '#455a64'],
    'marriage'       => [L('col.marriage'),    '#c2185b'],
    'baptism'        => [L('type.baptism'),    '#0288d1'],
    'christening'    => [L('type.baptism'),    '#0288d1'],
    'census'         => [L('type.census'),     '#f9a825'],
    'occupation'     => [L('type.occupation'), '#8e24aa'],
    'retirement'     => [L('type.retirement'), '#8e24aa'],
    'emigration'     => [L('type.emigration'), '#00838f'],
    'immigration'    => [L('type.immigration'),'#00838f'],
    'residence'      => [L('type.residence'),  '#5d4037'],
    'burial'         => [L('type.burial'),     '#37474f'],
    'cremation'      => [L('type.cremation'),  '#37474f'],
    'graduation'     => [L('type.graduation'), '#0288d1'],
];

$events = db()->query(
    'SELECT e.id, e.event_type, e.description, e.date_val, e.date_raw, e.place_id,
            p.name AS place_name
       FROM events e
  LEFT JOIN places p ON p.id = e.place_id
      ORDER BY e.date_val IS NULL, e.date_val, e.id'
)->fetchAll();

// Beteiligte Personen je Ereignis
$parts = [];
if ($events) {
    $ids = array_map(fn($e) => (int)$e['id'], $events);
    $in  = implode(',', $ids);
    $stmt = db()->query(
        "SELECT ep.event_id,
                GROUP_CONCAT(TRIM(CONCAT_WS(' ', NULLIF(pe.prefix,''), pe.given_name, pe.surname))
                             ORDER BY pe.surname SEPARATOR ', ') AS names
           FROM event_participants ep
           JOIN people pe ON pe.id = ep.person_id
          WHERE ep.event_id IN ($in)
          GROUP BY ep.event_id"
    );
    foreach ($stmt->fetchAll() as $row) {
        $parts[(int)$row['event_id']] = $row['names'];
    }
}

// Ereignisse mit Jahr aufbereiten
$mapped = [];
$skipped = 0;
foreach ($events as $e) {
    $year = tl_year($e['date_val'] ?: ($e['date_raw'] ?? ''));
    if ($year === null) { $skipped++; continue; }
    $key  = mb_strtolower(trim((string)$e['event_type']));
    $info = $TYPES[$key] ?? [trim((string)$e['event_type']) ?: L('type.event'), '#9e9e9e'];
    $mapped[] = [
        'id'    => (int)$e['id'],
        'year'  => $year,
        'label' => $info[0],
        'color' => $info[1],
        'type'  => (string)$e['event_type'],
        'date'  => fmt_date($e['date_val'] ?: ($e['date_raw'] ?? '')),
        'place' => (string)($e['place_name'] ?? ''),
        'names' => (string)($parts[(int)$e['id']] ?? ''),
        'desc'  => (string)($e['description'] ?? ''),
    ];
}

// Jahresbereich + Achse
$y0 = null; $y1 = null;
foreach ($mapped as $m) {
    if ($y0 === null || $m['year'] < $y0) { $y0 = $m['year']; }
    if ($y1 === null || $m['year'] > $y1) { $y1 = $m['year']; }
}
if ($y0 === null) { $y0 = (int)date('Y') - 100; $y1 = (int)date('Y'); }
$pad  = max(2, (int)round(max(1, $y1 - $y0) * 0.04));
$y0  -= $pad; $y1 += $pad;
$span = max(1, $y1 - $y0);
$frac = fn(int $y): float => max(0, min(1, ($y - $y0) / $span));

$step  = $span > 160 ? 25 : ($span > 80 ? 20 : ($span > 40 ? 10 : 5));
$ticks = [];
for ($t = (int)floor($y0 / $step) * $step; $t <= $y1; $t += $step) {
    if ($t >= $y0 && $t <= $y1) { $ticks[] = $t; }
}

// Marker in "Lanes" stapeln, damit sich Marker kaum überlappen
$gap   = max(2, (int)round($span / 30));   // Mindestabstand in Jahren zwischen zwei Layern
$laneOf = [];
$lastIn = [];
foreach ($mapped as $i => $m) {
    $lane = 0;
    while (isset($lastIn[$lane]) && $m['year'] - $lastIn[$lane] < $gap) {
        $lane++;
    }
    $laneOf[$i] = $lane;
    $lastIn[$lane] = $m['year'];
}
$lanes = $laneOf ? max($laneOf) + 1 : 1;

// Legende: vorkommende Typen zählen
$legend = [];
foreach ($mapped as $m) {
    $legend[$m['label']] ??= ['color' => $m['color'], 'n' => 0];
    $legend[$m['label']]['n']++;
}

$page_title = L('nav.timeline');
$active     = 'timeline';
include __DIR__ . '/includes/header.php';
?>

<div class="card">
    <h2 style="margin:0 0 4px;font-size:18px"><?= e(L('nav.timeline')) ?></h2>
    <p style="margin:0 0 10px;font-size:13px;color:var(--text-dim)">
        <?= e(L('timeline.intro')) ?>
        <?php if ($skipped): ?>
            <?= e(L('timeline.skipped', (string)$skipped)) ?>
        <?php endif; ?>
    </p>
    <p style="margin:0 0 16px;font-size:12px;color:var(--text-dim)">
        <?php foreach ($legend as $lbl => $li): ?>
            <span class="ev-chip" style="background:<?= $li['color'] ?>"></span> <?= e($lbl) ?> (<?= $li['n'] ?>)
            &nbsp;&nbsp;
        <?php endforeach; ?>
    </p>

    <?php if (!$mapped): ?>
        <p style="color:var(--text-dim);margin:0"><?= e(L('timeline.empty')) ?></p>
    <?php else:
        $laneH = 26;                    // Höhe je Stapel-Ebene in Pixel
        $axisH = 34;                    // Höhe des Achsenbereichs
        $plotH = $lanes * $laneH + $axisH;
    ?>
        <div class="tl-plot" style="position:relative;height:<?= $plotH ?>px">
            <?php foreach ($ticks as $t): ?>
                <div class="tl-vline" style="left:<?= round($frac($t) * 100, 2) ?>%"></div>
            <?php endforeach; ?>

            <?php foreach ($mapped as $i => $m):
                $lane = $laneOf[$i];
                $top  = ($lanes - 1 - $lane) * $laneH;          // Ebene 0 oben
                $tip  = $m['label'] . ' — ' . $m['date'];
                if ($m['names'] !== '') { $tip .= "\n" . $m['names']; }
                if ($m['place'] !== '') { $tip .= ' · ' . $m['place']; }
                if ($m['desc']  !== '') { $tip .= "\n" . $m['desc']; }
            ?>
                <a class="ev-mark" href="event.php?id=<?= $m['id'] ?>"
                   style="left:<?= round($frac($m['year']) * 100, 2) ?>%;top:<?= $top ?>px"
                   title="<?= e($tip) ?>">
                    <span class="ev-stem" style="height:<?= $plotH - $axisH - $top - 9 ?>px"></span>
                    <span class="ev-dot" style="background:<?= $m['color'] ?>"></span>
                </a>
            <?php endforeach; ?>

            <div class="ev-axis" style="bottom:0">
                <?php foreach ($ticks as $t): ?>
                    <span class="tl-tick" style="left:<?= round($frac($t) * 100, 2) ?>%"><?= $t ?></span>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>