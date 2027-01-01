<?php
/**
 * Lebensdauern — Balkendiagramm von der Geburt bis zum Tod
 * (wie das Lifespans-Diagramm in Gramps Web).
 * Bezogen auf EINE Person: gezeigt werden nur die Balken der Personen,
 * die in der gewaehlten Stammbaum-Ansicht mit den gewaehlten Generationen
 * sichtbar sind (Kontext: ?id=&gen=&view=, wie in tree.php/timeline.php).
 * Blau = verstorben, Grün = lebend, halbtransparent = Geburtsjahr geschätzt.
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/tree_scope.php';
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
       FROM people'
    . (is_privacy_restricted() ? ' WHERE NOT ' . privacy_living_sql('') : '') . '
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

// Personen-Scope wie in timeline.php: Hauptperson + Verwandte bis $lsGen
// Generationen (je nach Stammbaum-Ansicht). ?q waehlt die Hauptperson ueber
// die Trefferliste; ohne ?id gilt die Default-Person wie in tree.php.
$lsGen     = min(10, max(0, (int)($_GET['gen'] ?? 4)));
$lsViewArg = (string)($_GET['view'] ?? '');
$lsView    = in_array($lsViewArg, ['desc', 'hour', 'rel', 'fan'], true) ? $lsViewArg : 'anc';

$lsQ      = trim((string)($_GET['q'] ?? ''));
$lsSearch = [];
$lsPidArg = (int)($_GET['id'] ?? 0);
if ($lsQ !== '') {
    $stmt = db()->prepare(
        'SELECT id, prefix, given_name, surname, birth_date
           FROM people
          WHERE CONCAT(prefix," ",given_name," ",surname) LIKE ?'
        . (is_privacy_restricted() ? ' AND NOT ' . privacy_living_sql('') : '') . '
          ORDER BY surname, given_name LIMIT 20'
    );
    $stmt->execute(['%' . $lsQ . '%']);
    $lsSearch = $stmt->fetchAll();
    if ($lsPidArg <= 0 && $lsSearch) {
        $lsPidArg = (int)$lsSearch[0]['id'];
    }
}
$mainPerson = tl_main_person(db(), $lsPidArg);
$scopeIds   = $mainPerson ? tl_scope_ids(db(), (int)$mainPerson['id'], $lsView, $lsGen) : [];
$people     = $scopeIds
    ? array_values(array_filter($people, fn($p) => in_array($p['id'], $scopeIds, true)))
    : [];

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
$active     = 'tree'; // Lebensspannen gehoeren zum Stammbaum-Bereich (Sidebar-Markierung)
include __DIR__ . '/includes/header.php';
?>

<!-- Auswahlleiste (Position wie in tree.php: Suche oberhalb der Tabs) -->
<div class="card">
    <!-- Personensuche + Generationen wie in tree.php/timeline.php -->
    <form class="u-display-flex u-gap-10px u-flex-wrap-wrap u-align-items-flex-end" method="get" action="lifespans.php">
        <div class="field u-flex-1 u-min-width-220px u-margin-0">
            <label class="u-display-block u-font-size-13px u-color-text-dim u-margin-bottom-4px" for="q"><?= e(L('tree.search_person')) ?></label>
            <input class="u-width-100 u-box-sizing-border-box u-padding-9px-12px u-border-1px-solid-border u-border-radius-4px u-font-size-14px" type="text" id="q" name="q" value="<?= e($lsQ) ?>" placeholder="<?= e(L('tree.enter_name')) ?>"
                  >
        </div>
        <div class="field u-margin-0">
            <label class="u-display-block u-font-size-13px u-color-text-dim u-margin-bottom-4px" for="gen"><?= e(L('tree.generations')) ?></label>
            <select class="u-padding-9px-12px u-border-1px-solid-border u-border-radius-4px u-font-size-14px" id="gen" name="gen">
                <?php for ($g = 1; $g <= 10; $g++): ?>
                    <option value="<?= $g ?>" <?= $g === $lsGen ? 'selected' : '' ?>><?= $g ?></option>
                <?php endfor; ?>
                <option value="0" <?= $lsGen === 0 ? 'selected' : '' ?>><?= e(L('common.all')) ?></option>
            </select>
        </div>
        <?php if ($mainPerson): ?>
            <input type="hidden" name="id" value="<?= (int)$mainPerson['id'] ?>">
        <?php endif; ?>
        <input type="hidden" name="view" value="<?= e($lsView) ?>">
        <div class="u-margin-0">
            <button type="submit" class="btn"><?= e(L('tree.show')) ?></button>
        </div>
    </form>
    <?php if ($lsSearch): ?>
        <div class="u-margin-top-12px u-border-top-1px-solid-border u-padding-top-10px">
            <p class="u-margin-0-0-6px u-font-size-13px u-color-text-dim"><?= e(L('tree.hits_hint')) ?></p>
            <ul class="item-list u-margin-0">
            <?php foreach ($lsSearch as $r): ?>
                <li><span class="item-main">
                    <span class="item-title">
                        <a href="lifespans.php?id=<?= (int)$r['id'] ?>&gen=<?= $lsGen ?>&view=<?= e($lsView) ?>"><?= e(trim(($r['prefix'] ?? '') . ' ' . $r['given_name'] . ' ' . $r['surname'])) ?></a>
                    </span>
                    <?php if ($r['birth_date']): ?>
                        <span class="item-sub">* <?= e(fmt_date($r['birth_date'])) ?></span>
                    <?php endif; ?>
                </span></li>
            <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>
</div>

<div class="card">
    <?php
    $tabPid    = $mainPerson ? (int)$mainPerson['id'] : 0;
    $tabGen    = $lsGen;
    $tabView   = $lsView;
    $tabActive = 'lifespans';
    include __DIR__ . '/includes/tree_tabs.php';
    ?>
    <h2 class="u-margin-0-0-4px u-font-size-18px"><?= e(L('lifespans.title')) ?></h2>
    <?php if ($mainPerson):
        $lsViewKeys = ['anc'  => 'tree.ancestor_chart', 'desc' => 'tree.descendant_chart',
                       'hour' => 'tree.hourglass',      'rel'  => 'tree.relationship_chart',
                       'fan'  => 'tree.fan_chart'];
        $lsName = trim((string)($mainPerson['prefix'] ?? '') . ' ' . (string)($mainPerson['given_name'] ?? '')
                     . ' ' . (string)($mainPerson['surname'] ?? ''));
    ?>
        <p class="u-margin-0-0-6px u-font-size-13px u-color-text-dim">
            <?= e(L('lifespans.scope')) ?>:
            <strong><a href="person.php?id=<?= (int)$mainPerson['id'] ?>"><?= e($lsName !== '' ? $lsName : '?') ?></a></strong>
            &middot; <?= e(L($lsViewKeys[$lsView])) ?>
            &middot; <?= count($scopeIds) ?> <?= e(L('timeline.persons')) ?>
        </p>
    <?php endif; ?>
    <p class="u-margin-0-0-14px u-font-size-13px u-color-text-dim">
        <?= e(L('lifespans.intro')) ?>
        &nbsp;
        <span class="tl-chip tl-chip-dead"></span> <?= e(L('lifespans.dead')) ?>
        &nbsp; <span class="tl-chip tl-chip-living"></span> <?= e(L('lifespans.living')) ?>
        &nbsp; <span class="tl-chip tl-chip-est"></span> <?= e(L('lifespans.est')) ?>
    </p>

    <?php if (!$people): ?>
        <p class="u-color-text-dim u-margin-0">
            <?php if ($lsQ !== ''): ?>
                <?= e(L('lifespans.no_match', $lsQ)) ?>
                &nbsp;<a href="lifespans.php"><?= e(L('lifespans.reset')) ?></a>
            <?php else: ?>
                <?= e(L('lifespans.empty')) ?>
            <?php endif; ?>
        </p>
    <?php else: ?>
    <div class="tl-wrap">
        <div class="tl-plot">
            <?php foreach ($ticks as $t): ?>
                <div class="tl-vline" data-css="<?= e(json_encode(['left' => 'calc(220px + (100% - 220px) * ' . $frac($t) . ')'])) ?>"></div>
            <?php endforeach; ?>

            <div class="tl-axis">
                <div class="tl-name"><strong><?= e(L('col.name')) ?></strong></div>
                <div class="tl-track">
                    <?php foreach ($ticks as $t): ?>
                        <span class="tl-tick" data-css="<?= e(json_encode(['left' => round($frac($t) * 100, 2) . '%'])) ?>"><?= $t ?></span>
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
                                 data-css="<?= e(json_encode(['left' => round($f1 * 100, 2) . '%', 'width' => max(0.4, round(($f2 - $f1) * 100, 2)) . '%'])) ?>"
                                 title="<?= e($p['name'] . ' – ' . ($p['btxt'] ?: '?') . '–' . ($p['dtxt'] ?: ($p['living'] ? L('lifespans.living') : '?'))) ?>">
                            </div>
                            <?php if (($f2 - $f1) > 0.14): ?>
                                <span class="tl-years" data-css="<?= e(json_encode(['left' => round($f1 * 100, 2) . '%', 'width' => round(($f2 - $f1) * 100, 2) . '%'])) ?>">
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