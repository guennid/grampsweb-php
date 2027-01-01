<?php
/**
 * Zeitleiste (wie in Gramps Web): farbige Marker auf einer Jahresachse.
 * Gezeigt werden NUR die Ereignisse der Personen, die in der gewaehlten
 * Stammbaum-Ansicht sichtbar sind (Hauptperson + dort dargestellte Ahnen
 * bzw. Abstammung). Kontext kommt vom Stammbaum: ?id=&gen=&view=
 * Ohne Parameter gilt dieselbe Default-Person wie in tree.php.
 * Klick auf einen Marker oeffnet die Ereignis-Detailseite.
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

// ---------------- Stammbaum-Kontext (wie tree.php) ----------------

require_once __DIR__ . '/includes/tree_scope.php';

$tlGen     = min(10, max(0, (int)($_GET['gen'] ?? 4)));
$tlViewArg = (string)($_GET['view'] ?? '');
$tlView    = in_array($tlViewArg, ['desc', 'hour', 'rel', 'fan'], true) ? $tlViewArg : 'anc';

// ---------------- Ereignisse des sichtbaren Bereichs ----------------

// Personensuche wie in tree.php: ?q liefert eine Trefferliste (bis 20);
// ohne ?id gilt der erste Treffer als Hauptperson.
$tlQ      = trim((string)($_GET['q'] ?? ''));
$tlSearch = [];
$tlPidArg = (int)($_GET['id'] ?? 0);
if ($tlQ !== '') {
    $stmt = db()->prepare(
        'SELECT id, prefix, given_name, surname, birth_date
           FROM people
          WHERE CONCAT(prefix," ",given_name," ",surname) LIKE ?'
        . (is_privacy_restricted() ? ' AND NOT ' . privacy_living_sql('') : '') . '
          ORDER BY surname, given_name LIMIT 20'
    );
    $stmt->execute(['%' . $tlQ . '%']);
    $tlSearch = $stmt->fetchAll();
    if ($tlPidArg <= 0 && $tlSearch) {
        $tlPidArg = (int)$tlSearch[0]['id'];
    }
}
$mainPerson = tl_main_person(db(), $tlPidArg);
$scopeIds   = $mainPerson ? tl_scope_ids(db(), (int)$mainPerson['id'], $tlView, $tlGen) : [];

$events = [];
if ($scopeIds) {
    $inP = implode(',', array_map('intval', $scopeIds));   // IDs sind intval-gesichert
    $events = db()->query(
        "SELECT e.id, e.event_type, e.description, e.date_val, e.date_raw, e.place_id,
                p.name AS place_name
           FROM events e
      LEFT JOIN places p ON p.id = e.place_id
          WHERE e.id IN (SELECT event_id FROM event_participants WHERE person_id IN ($inP))"
          . (is_privacy_restricted() ? ' AND ' . privacy_event_condition_sql('e.id') : '') . "
       ORDER BY e.date_val IS NULL, e.date_val, e.id"
    )->fetchAll();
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
$active     = 'tree'; // Zeitleiste gehoert zum Stammbaum-Bereich (Sidebar-Markierung)
include __DIR__ . '/includes/header.php';
?>

<!-- Auswahlleiste (Position wie in tree.php: Suche oberhalb der Tabs) -->
<div class="card">
    <!-- Personensuche: Klick auf einen Treffer wechselt den Kontext -->
    <form class="u-display-flex u-gap-10px u-flex-wrap-wrap u-align-items-flex-end" method="get" action="timeline.php">
        <div class="field u-flex-1 u-min-width-220px u-margin-0">
            <label class="u-display-block u-font-size-13px u-color-text-dim u-margin-bottom-4px" for="q"><?= e(L('tree.search_person')) ?></label>
            <input class="u-width-100 u-box-sizing-border-box u-padding-9px-12px u-border-1px-solid-border u-border-radius-4px u-font-size-14px" type="text" id="q" name="q" value="<?= e($tlQ) ?>" placeholder="<?= e(L('tree.enter_name')) ?>"
                  >
        </div>
        <div class="field u-margin-0">
            <label class="u-display-block u-font-size-13px u-color-text-dim u-margin-bottom-4px" for="gen"><?= e(L('tree.generations')) ?></label>
            <select class="u-padding-9px-12px u-border-1px-solid-border u-border-radius-4px u-font-size-14px" id="gen" name="gen">
                <?php for ($g = 1; $g <= 10; $g++): ?>
                    <option value="<?= $g ?>" <?= $g === $tlGen ? 'selected' : '' ?>><?= $g ?></option>
                <?php endfor; ?>
                <option value="0" <?= $tlGen === 0 ? 'selected' : '' ?>><?= e(L('common.all')) ?></option>
            </select>
        </div>
        <?php if ($mainPerson): ?>
            <input type="hidden" name="id" value="<?= (int)$mainPerson['id'] ?>">
        <?php endif; ?>
        <input type="hidden" name="view" value="<?= e($tlView) ?>">
        <div class="u-margin-0">
            <button type="submit" class="btn"><?= e(L('tree.show')) ?></button>
        </div>
    </form>
    <?php if ($tlSearch): ?>
        <div class="u-margin-top-12px u-border-top-1px-solid-border u-padding-top-10px">
            <p class="u-margin-0-0-6px u-font-size-13px u-color-text-dim"><?= e(L('tree.hits_hint')) ?></p>
            <ul class="item-list u-margin-0">
            <?php foreach ($tlSearch as $r): ?>
                <li><span class="item-main">
                    <span class="item-title">
                        <a href="timeline.php?id=<?= (int)$r['id'] ?>&gen=<?= $tlGen ?>&view=<?= e($tlView) ?>"><?= e(trim(($r['prefix'] ?? '') . ' ' . $r['given_name'] . ' ' . $r['surname'])) ?></a>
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
    $tabGen    = $tlGen;
    $tabView   = $tlView;
    $tabActive = 'timeline';
    include __DIR__ . '/includes/tree_tabs.php';
    ?>
    <h2 class="u-margin-0-0-4px u-font-size-18px"><?= e(L('nav.timeline')) ?></h2>
    <?php if ($mainPerson):
        $tlViewKeys = ['anc'  => 'tree.ancestor_chart', 'desc' => 'tree.descendant_chart',
                       'hour' => 'tree.hourglass',      'rel'  => 'tree.relationship_chart',
                       'fan'  => 'tree.fan_chart'];
        $tlName = trim((string)($mainPerson['prefix'] ?? '') . ' ' . (string)($mainPerson['given_name'] ?? '')
                     . ' ' . (string)($mainPerson['surname'] ?? ''));
    ?>
        <p class="u-margin-0-0-6px u-font-size-13px u-color-text-dim">
            <?= e(L('timeline.scope')) ?>:
            <strong><a href="person.php?id=<?= (int)$mainPerson['id'] ?>"><?= e($tlName !== '' ? $tlName : '?') ?></a></strong>
            &middot; <?= e(L($tlViewKeys[$tlView])) ?>
            &middot; <?= count($scopeIds) ?> <?= e(L('timeline.persons')) ?>
        </p>
    <?php endif; ?>
    <p class="u-margin-0-0-10px u-font-size-13px u-color-text-dim">
        <?= e(L('timeline.intro')) ?>
        <?php if ($skipped): ?>
            <?= e(L('timeline.skipped', (string)$skipped)) ?>
        <?php endif; ?>
    </p>
    <p class="u-margin-0-0-16px u-font-size-12px u-color-text-dim">
        <?php foreach ($legend as $lbl => $li): ?>
            <span class="ev-chip" data-css="<?= e(json_encode(['background' => $li['color']])) ?>"></span> <?= e($lbl) ?> (<?= $li['n'] ?>)
            &nbsp;&nbsp;
        <?php endforeach; ?>
    </p>

    <?php if (!$mapped): ?>
        <p class="u-color-text-dim u-margin-0"><?= e(L('timeline.empty')) ?></p>
    <?php else:
        $laneH = 26;                    // Höhe je Stapel-Ebene in Pixel
        $axisH = 34;                    // Höhe des Achsenbereichs
        $plotH = $lanes * $laneH + $axisH;
    ?>
        <div class="tl-plot" data-css="<?= e(json_encode(['height' => $plotH . 'px'])) ?>">
            <?php foreach ($ticks as $t): ?>
                <div class="tl-vline" data-css="<?= e(json_encode(['left' => round($frac($t) * 100, 2) . '%'])) ?>"></div>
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
                   data-css="<?= e(json_encode(['left' => round($frac($m['year']) * 100, 2) . '%', 'top' => $top . 'px'])) ?>"
                   title="<?= e($tip) ?>">
                    <span class="ev-stem" data-css="<?= e(json_encode(['height' => ($plotH - $axisH - $top - 9) . 'px'])) ?>"></span>
                    <span class="ev-dot" data-css="<?= e(json_encode(['background' => $m['color']])) ?>"></span>
                </a>
            <?php endforeach; ?>

            <div class="ev-axis u-bottom-0">
                <?php foreach ($ticks as $t): ?>
                    <span class="tl-tick" data-css="<?= e(json_encode(['left' => round($frac($t) * 100, 2) . '%'])) ?>"><?= $t ?></span>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
