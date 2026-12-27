<?php
/**
 * Lebensdauern — Balkendiagramm je Person von der Geburt bis zum Tod
 * (wie das Lifespans-Diagramm in Gramps Web).
 * Blau = verstorben, Grün = lebend, halbtransparent = Geburtsjahr geschätzt.
 */
require_once __DIR__ . '/includes/functions.php';
require_login();

/** Jahr aus einem Datumsfeld ziehen (funktioniert auch mit „ca. 1865“) */
function ls_year($v): ?int
{
    if (!$v || !preg_match('/\b(\d{3,4})\b/', (string)$v, $m)) {
        return null;
    }
    $y = (int)$m[1];
    return ($y >= 1000 && $y <= 2100) ? $y : null;
}

$rows = db()->query(
    'SELECT id, gramps_id, prefix, given_name, surname,
            birth_date, birth_date_raw, death_date, death_date_raw
       FROM people
      ORDER BY surname, given_name'
)->fetchAll();

$thisYear = (int)date('Y');
$people   = [];
foreach ($rows as $r) {
    $b = ls_year($r['birth_date'] ?: ($r['birth_date_raw'] ?? ''));
    $d = ls_year($r['death_date'] ?: ($r['death_date_raw'] ?? ''));
    $living = empty($r['death_date']) && empty($r['death_date_raw']);
    $name   = trim(($r['prefix'] ?? '') . ' ' . $r['given_name'] . ' ' . $r['surname']);
    $people[] = [
        'id'   => (int)$r['id'],
        'name' => $name !== '' ? $name : (string)$r['gramps_id'],
        'b'    => $b,
        'd'    => $d,
        'living' => $living,
        'btxt' => fmt_date($r['birth_date'] ?: ($r['birth_date_raw'] ?? '')),
        'dtxt' => fmt_date($r['death_date'] ?: ($r['death_date_raw'] ?? '')),
    ];
}
// nach Geburtsjahr sortieren, ohne Daten ans Ende
usort($people, function ($a, $b) {
    return [($a['b'] ?? PHP_INT_MAX), $a['name']] <=> [($b['b'] ?? PHP_INT_MAX), $b['name']];
});

// Gesamtbereich aus den Daten ableiten
$minB = null; $maxE = null;
foreach ($people as $p) {
    if ($p['b'] !== null && ($minB === null || $p['b'] < $minB)) { $minB = $p['b']; }
    $e = $p['d'] ?? ($p['living'] ? $thisYear : null);
    if ($e !== null && ($maxE === null || $e > $maxE)) { $maxE = $e; }
}
if ($minB === null) { $minB = $thisYear - 100; }
if ($maxE === null) { $maxE = $thisYear; }
$pad  = max(2, (int)round(($maxE - $minB) * 0.03));
$y0   = $minB - $pad;
$y1   = max($minB + 1, $maxE + $pad);
$span = $y1 - $y0;
$frac = fn(int $y): float => max(0, min(1, ($y - $y0) / $span));

// Jahresachsen-Beschriftung: sinnvolle Teilung wählen
$step  = $span > 160 ? 25 : ($span > 80 ? 20 : ($span > 40 ? 10 : 5));
$ticks = [];
for ($t = (int)floor($y0 / $step) * $step; $t <= $y1; $t += $step) {
    if ($t >= $y0 && $t <= $y1) { $ticks[] = $t; }
}

$page_title = L('lifespans.title');
$active     = 'timeline';
include __DIR__ . '/includes/header.php';
?>

<div class="card">
    <div class="gw-tabs" style="margin-bottom:10px">
        <a class="gw-tab" href="tree.php">&#127807; <?= e(L('tree.ancestor_chart')) ?></a>
        <a class="gw-tab" href="tree.php?view=desc">&#127793; <?= e(L('tree.descendant_chart')) ?></a>
        <a class="gw-tab" href="tree.php?view=hour">&#8987; <?= e(L('tree.hourglass')) ?></a>
        <a class="gw-tab" href="tree.php?view=rel">&#128279; <?= e(L('tree.relationship_chart')) ?></a>
        <a class="gw-tab" href="tree.php?view=fan">&#127744; <?= e(L('tree.fan_chart')) ?></a>
        <a class="gw-tab" href="timeline.php">&#128337; <?= e(L('nav.timeline')) ?></a>
        <a class="gw-tab active" href="lifespans.php">&#128101; <?= e(L('lifespans.title')) ?></a>
    </div>
    <h2 style="margin:0 0 4px;font-size:18px"><?= e(L('lifespans.title')) ?></h2>
    <p style="margin:0 0 14px;font-size:13px;color:var(--text-dim)">
        <?= e(L('lifespans.intro')) ?>
        &nbsp;
        <span class="tl-chip tl-chip-dead"></span> <?= e(L('lifespans.dead')) ?>
        &nbsp; <span class="tl-chip tl-chip-living"></span> <?= e(L('lifespans.living')) ?>
        &nbsp; <span class="tl-chip tl-chip-est"></span> <?= e(L('lifespans.est')) ?>
    </p>

    <?php if (!$people): ?>
        <p style="color:var(--text-dim);margin:0"><?= e(L('lifespans.empty')) ?></p>
    <?php else: ?>
    <div class="tl-wrap">
        <div class="tl-plot">
            <?php foreach ($ticks as $t): ?>
                <div class="tl-vline" style="left:calc(220px + (100% - 220px) * <?= $frac($t) ?>)"></div>
            <?php endforeach; ?>

            <div class="tl-axis">
                <div class="tl-name"><strong><?= e(L('col.name')) ?></strong></div>
                <div class="tl-track">
                    <?php foreach ($ticks as $t): ?>
                        <span class="tl-tick" style="left:<?= round($frac($t) * 100, 2) ?>%"><?= $t ?></span>
                    <?php endforeach; ?>
                </div>
            </div>

            <?php foreach ($people as $p): ?>
                <?php
                $hasDates = $p['b'] !== null || $p['d'] !== null || $p['living'];
                if ($p['b'] !== null) {
                    $start = $p['b'];
                    $est   = false;
                } elseif ($p['d'] !== null) {
                    $start = max($y0, $p['d'] - 30);   // 30 Jahre Lebenserwartung als Schätzung
                    $est   = true;
                } elseif ($p['living']) {
                    $start = max($y0, $thisYear - 30);
                    $est   = true;
                } else {
                    $start = $y0;
                    $est   = false;
                }
                $end = $p['d'] ?? ($p['living'] ? $thisYear : null);
                $f1  = $frac($start);
                $f2  = $end !== null ? $frac($end) : null;
                ?>
                <div class="tl-row">
                    <div class="tl-name" title="<?= e($p['name']) ?>">
                        <a href="person.php?id=<?= $p['id'] ?>"><?= e($p['name']) ?></a>
                    </div>
                    <div class="tl-track">
                        <?php if ($f2 !== null && $f2 > $f1): ?>
                            <div class="tl-bar<?= $p['living'] ? ' tl-living' : '' ?><?= $est ? ' tl-est' : '' ?>"
                                 style="left:<?= round($f1 * 100, 2) ?>%;width:<?= max(0.4, round(($f2 - $f1) * 100, 2)) ?>%"
                                 title="<?= e($p['name'] . ' — ' . ($p['btxt'] ?: '?') . '–' . ($p['dtxt'] ?: ($p['living'] ? L('lifespans.living') : '?'))) ?>">
                            </div>
                            <?php if (($f2 - $f1) > 0.14): ?>
                                <span class="tl-years" style="left:<?= round($f1 * 100, 2) ?>%;width:<?= round(($f2 - $f1) * 100, 2) ?>%">
                                    <?= ($p['b'] ?? '?') . '–' . ($p['d'] ?? ($p['living'] ? e(L('lifespans.today')) : '?')) ?>
                                </span>
                            <?php endif; ?>
                        <?php elseif (!$hasDates): ?>
                            <span class="tl-none"><?= e(L('lifespans.no_data')) ?></span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>