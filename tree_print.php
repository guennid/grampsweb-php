<?php
/**
 * Druckansicht für alle Stammbaum-Diagramme (Ahnenkarte, Nachkommenbaum,
 * Sanduhr, Beziehungsdiagramm, Fächerdiagramm).
 *
 * Die Diagramme werden als Vektor-SVG in Millimetern neu aufgebaut und
 * können als Einzelseite (fit) oder als Poster aus Kacheln (poster)
 * gedruckt bzw. im Browser als PDF gespeichert werden.
 *
 * Aufruf: tree_print.php?id=<person>&view=anc|desc|hour|rel|fan&gen=1..10|0
 *         &dir=h|v&mode=fit|poster&paper=A4..A0&orient=auto|portrait|landscape
 *         &overlap=0|10|15|20&scale=100|125|150&tiles=auto|manual&cols=&rows=
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/detail_helpers.php';
require_once __DIR__ . '/includes/tree_print_lib.php';
require_login();

$genArg = (int)($_GET['gen'] ?? 4);
$gen    = $genArg === 0 ? 0 : min(10, max(1, $genArg));

$viewArg  = (string)($_GET['view'] ?? '');
$treeView = in_array($viewArg, ['desc', 'hour', 'rel', 'fan'], true) ? $viewArg : 'anc';

$treeDir = (($_GET['dir'] ?? 'h') === 'v') ? 'v' : 'h';
if (!in_array($treeView, ['anc', 'desc'], true)) {
    $treeDir = 'h';
}

$mode = (($_GET['mode'] ?? '') === 'poster') ? 'poster' : 'fit';

$paperSizes = tp_paper_sizes();
$paper = strtoupper((string)($_GET['paper'] ?? 'A4'));
if (!isset($paperSizes[$paper])) {
    $paper = 'A4';
}

$orient = (string)($_GET['orient'] ?? 'auto');
if (!in_array($orient, ['auto', 'portrait', 'landscape'], true)) {
    $orient = 'auto';
}

$overlapArg = (int)($_GET['overlap'] ?? 10);
$overlap = in_array($overlapArg, [0, 10, 15, 20], true) ? (float)$overlapArg : 10.0;

$scaleArg = (int)($_GET['scale'] ?? 100);
$scalePct = in_array($scaleArg, [100, 125, 150], true) ? $scaleArg : 100;

$tilesMode = (($_GET['tiles'] ?? 'auto') === 'manual') ? 'manual' : 'auto';
$manCols = null;
$manRows = null;
if ($mode === 'poster' && $tilesMode === 'manual') {
    $manCols = max(1, min(20, (int)($_GET['cols'] ?? 2)));
    $manRows = max(1, min(20, (int)($_GET['rows'] ?? 2)));
}

// ---------------- Hauptperson bestimmen (wie tree.php) ----------------
$person = null;
if (!empty($_GET['id'])) {
    $person = tree_person(db(), (int)$_GET['id']);
} elseif (!empty($_GET['gid'])) {
    $st = db()->prepare('SELECT id FROM people WHERE gramps_id = ?');
    $st->execute([$_GET['gid']]);
    $pid = $st->fetchColumn();
    $person = $pid ? tree_person(db(), (int)$pid) : null;
}
if (!$person && !empty($_GET['q'])) {
    $hits   = tree_search(db(), (string)$_GET['q'], 1);
    $person = $hits ? tree_person(db(), (int)$hits[0]['id']) : null;
}
if (!$person) {
    $person = tree_person(db(), (int)db()->query('SELECT id FROM people WHERE is_main = 1 LIMIT 1')->fetchColumn());
    if (!$person) {
        $pid = db()->query('SELECT id FROM people ORDER BY surname, given_name LIMIT 1')->fetchColumn();
        $person = $pid ? tree_person(db(), (int)$pid) : null;
    }
}

$viewLabels = [
    'anc'  => L('tree.ancestor_chart'),
    'desc' => L('tree.descendant_chart'),
    'hour' => L('tree.hourglass'),
    'rel'  => L('tree.relationship_chart'),
    'fan'  => L('tree.fan_chart'),
];
$viewLabel = $viewLabels[$treeView] ?? $viewLabels['anc'];

$diag  = null;
$plan  = null;
$error = '';
if ($person) {
    try {
        switch ($treeView) {
            case 'desc': $diag = tp_build_desc(db(), $person, $gen, $treeDir); break;
            case 'hour': $diag = tp_build_hour(db(), $person, $gen); break;
            case 'rel':  $diag = tp_build_rel(db(), $person, $gen); break;
            case 'fan':  $diag = tp_build_fan(db(), $person, $gen); break;
            default:     $diag = tp_build_anc(db(), $person, $gen, $treeDir); break;
        }
    } catch (RuntimeException $ex) {
        $error = $ex->getMessage();
    }
    if ($diag !== null && $error === '') {
        $plan = tp_compute_plan($diag, $paper, $orient, $mode, $overlap, $scalePct, $manCols, $manRows);
        if (!$plan['ok']) {
            $error = $plan['error'];
        }
    }
}

$title = $viewLabel . ' – ' . ($person ? tree_name($person) . ' (' . $person['gramps_id'] . ')' : '');
$ptFmt = function (float $v): string {
    return number_format($v, 1, current_lang() === 'de' ? ',' : '.', '');
};
$numFmt = function (float $v): string {
    return number_format($v, 0, current_lang() === 'de' ? ',' : '.', '');
};
$orientLabel = function (string $o): string {
    return $o === 'landscape' ? L('tree.print.orient_landscape') : L('tree.print.orient_portrait');
};

$pw = 210.0;
$ph = 297.0;
if ($plan !== null && $plan['ok']) {
    $pw = (float)$plan['pw'];
    $ph = (float)$plan['ph'];
}

// Basis-URL für Formular/Buttons
$selfBase = 'tree_print.php';
$backUrl  = 'tree.php?id=' . ($person ? (int)$person['id'] : 0)
          . '&gen=' . $gen . '&view=' . rawurlencode($treeView) . '&dir=' . rawurlencode($treeDir);

$genLabel = $gen === 0 ? L('common.all') : (string)$gen;
$dirLabel = '';
if (in_array($treeView, ['anc', 'desc'], true)) {
    if ($treeDir === 'v') {
        $dirLabel = $treeView === 'anc' ? L('tree.dir_ub') : L('tree.dir_ot');
    } else {
        $dirLabel = L('tree.dir_lr');
    }
}

// Abhängigkeiten der Formularfelder: Nur wirksame Felder sind bedienbar.
//   fit:           nur Modus, Papier, Ausrichtung
//   poster+auto:   zusätzlich Überlappung, Maßstab, Kacheln (Spalten/Reihen aus)
//   poster+manual: zusätzlich Überlappung, Kacheln, Spalten/Reihen (Maßstab aus)
$posterOn = $mode === 'poster';
$scaleOn  = $posterOn && $tilesMode === 'auto';
$gridOn   = $posterOn && $tilesMode === 'manual';
$formState = !$posterOn ? 'fit' : ($tilesMode === 'manual' ? 'poster-manual' : 'poster-auto');

$fs = function (bool $on, string $tipOn, string $tipOff) : array {
    return [
        'class'    => 'tp-field' . ($on ? '' : ' tp-off'),
        'disabled' => $on ? '' : ' disabled',
        'title'    => e($on ? $tipOn : $tipOff),
        'tip_on'   => e($tipOn),
        'tip_off'  => e($tipOff),
    ];
};
$fOverlap = $fs($posterOn, L('tree.print.tip_overlap'), L('tree.print.tip_inactive_general'));
$fScale   = $fs($scaleOn, L('tree.print.tip_scale'), L('tree.print.tip_inactive_scale'));
$fTiles   = $fs($posterOn, L('tree.print.tip_tiles'), L('tree.print.tip_inactive_general'));
$fCols    = $fs($gridOn, L('tree.print.tip_cols_rows'), L('tree.print.tip_inactive_tiles'));
$fRows    = $fs($gridOn, L('tree.print.tip_cols_rows'), L('tree.print.tip_inactive_tiles'));
?>
<!DOCTYPE html>
<html lang="<?= e(current_lang()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title !== '' ? $title : L('tree.print.heading')) ?></title>
<style>
@page { size: <?= tp_num($pw) ?>mm <?= tp_num($ph) ?>mm; margin: 0; }
* { box-sizing: border-box; }
html, body { margin: 0; padding: 0; }
body { font-family: Arial, Helvetica, sans-serif; background: #eef1f5; color: #263238; }
.tp-bar { background: #fff; border-bottom: 1px solid #d0d7e2; padding: 12px 16px; }
.tp-bar h1 { margin: 0 0 10px; font-size: 18px; }
.tp-bar form { display: flex; flex-direction: column; gap: 8px; margin: 0; }
.tp-bar label { display: block; font-size: 12px; color: #546e7a; margin-bottom: 3px; }
.tp-bar select, .tp-bar input[type=number] {
    padding: 6px 8px; border: 1px solid #c5cdd8; border-radius: 4px;
    font-size: 13px; background: #fff; color: #263238;
}
.tp-bar input[type=number] { width: 72px; }
.tp-bar select:disabled, .tp-bar input:disabled {
    background: #f1f3f5; color: #90a4ae; border-color: #dde3e9; cursor: not-allowed;
}
.tp-groups { display: flex; flex-wrap: wrap; gap: 10px 22px; align-items: flex-end; }
.tp-group { min-width: 0; }
.tp-group-title {
    font-size: 11px; font-weight: bold; text-transform: uppercase; letter-spacing: .04em;
    color: #90a4ae; margin-bottom: 5px;
}
.tp-group-row { display: flex; flex-wrap: wrap; gap: 10px 14px; align-items: flex-end; }
.tp-field.tp-off label { color: #b0bec5; }
.tp-field.tp-off { cursor: not-allowed; }
.tp-poster.tp-off .tp-group-title { color: #cfd8dc; }
.tp-apply { margin-left: auto; }
.tp-note {
    display: none; font-size: 12px; line-height: 1.45; color: #546e7a;
    background: #f7f9fb; border-left: 3px solid #90caf9; padding: 5px 9px; border-radius: 0 3px 3px 0;
}
.tp-note.is-on { display: block; }
.tp-actions { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; margin-top: 10px; }
.btn {
    display: inline-block; padding: 8px 14px; border-radius: 4px; border: 1px solid #1976d2;
    background: #1976d2; color: #fff; font-size: 13px; cursor: pointer; text-decoration: none;
    font-family: inherit;
}
.btn:hover { background: #1565c0; }
.btn-secondary { background: #fff; color: #1976d2; }
.btn-secondary:hover { background: #e3f2fd; }
.tp-info { margin-top: 8px; font-size: 13px; color: #37474f; display: flex; flex-wrap: wrap; gap: 4px 16px; }
.tp-warn {
    background: #fff8e1; border: 1px solid #ffd54f; color: #6d4c00;
    padding: 8px 10px; border-radius: 4px; margin-top: 8px; font-size: 13px;
}
.tp-error {
    background: #ffebee; border: 1px solid #ef9a9a; color: #b71c1c;
    padding: 10px 12px; border-radius: 4px; margin-top: 8px; font-size: 13px;
}
.tp-hint { margin-top: 6px; font-size: 12px; color: #546e7a; line-height: 1.4; }
.tp-pages { padding: 14px; display: flex; flex-direction: column; align-items: center; gap: 14px; }
.tp-sheet {
    position: relative; overflow: hidden; background: #fff; flex: none;
    box-shadow: 0 2px 10px rgba(0, 0, 0, .18);
    page-break-after: always; break-after: page;
    -webkit-print-color-adjust: exact; print-color-adjust: exact;
}
.tp-sheet:last-child { page-break-after: auto; break-after: auto; }
.tp-head {
    position: absolute; display: flex; justify-content: space-between; align-items: center;
    gap: 6mm; font-size: 3.2mm; line-height: 1; color: #37474f;
    white-space: nowrap; overflow: hidden;
}
.tp-head-title { overflow: hidden; text-overflow: ellipsis; font-weight: bold; }
.tp-head-info { flex: none; color: #1976d2; font-weight: bold; }
.tp-art { position: absolute; }
.tp-art svg, .tp-plan-art svg { display: block; width: 100%; height: 100%; }
.tp-foot {
    position: absolute; display: flex; flex-direction: column; justify-content: center;
    gap: 0.8mm; font-size: 2.8mm; line-height: 1.15; color: #455a64;
    white-space: nowrap; overflow: hidden;
    border-top: 0.2mm solid #cfd8dc; padding-top: 0.8mm;
}
.tp-foot-l1, .tp-foot-l2 { overflow: hidden; text-overflow: ellipsis; }
.tp-foot-l2 { color: #546e7a; }
.tp-marks { position: absolute; left: 0; top: 0; width: 100%; height: 100%; pointer-events: none; }
.tp-plan-head { position: absolute; }
.tp-plan-title { font-size: 6mm; font-weight: bold; color: #1976d2; line-height: 1.1; }
.tp-plan-sub { font-size: 3.6mm; color: #37474f; margin-top: 1.5mm; line-height: 1.2; }
.tp-plan-meta { position: absolute; font-size: 3.2mm; line-height: 1.4; color: #37474f; }
.tp-plan-art { position: absolute; }
.tp-plan-hint {
    position: absolute; font-size: 2.8mm; line-height: 1.3; color: #546e7a;
    display: flex; align-items: center;
}
@media print {
    html, body { background: #fff; }
    .no-print { display: none !important; }
    .tp-pages { padding: 0; margin: 0; display: block; }
    .tp-sheet { box-shadow: none; margin: 0; }
    .tp-marks { display: block; }
}
</style>
</head>
<body>

<div class="tp-bar no-print">
    <h1><?= e(L('tree.print.heading')) ?></h1>
    <form method="get" action="<?= e($selfBase) ?>" id="tp-form">
        <?php if ($person): ?>
            <input type="hidden" name="id" value="<?= (int)$person['id'] ?>">
        <?php endif; ?>
        <input type="hidden" name="view" value="<?= e($treeView) ?>">
        <input type="hidden" name="gen" value="<?= (int)$gen ?>">
        <input type="hidden" name="dir" value="<?= e($treeDir) ?>">

        <div class="tp-groups">
            <div class="tp-group">
                <div class="tp-group-title"><?= e(L('tree.print.group_general')) ?></div>
                <div class="tp-group-row">
                    <div class="tp-field">
                        <label for="mode" title="<?= e(L('tree.print.tip_mode')) ?>"><?= e(L('tree.print.mode')) ?></label>
                        <select id="mode" name="mode" title="<?= e(L('tree.print.tip_mode')) ?>">
                            <option value="fit" <?= $mode === 'fit' ? 'selected' : '' ?>><?= e(L('tree.print.mode_fit')) ?></option>
                            <option value="poster" <?= $mode === 'poster' ? 'selected' : '' ?>><?= e(L('tree.print.mode_poster')) ?></option>
                        </select>
                    </div>
                    <div class="tp-field">
                        <label for="paper" title="<?= e(L('tree.print.tip_paper')) ?>"><?= e(L('tree.print.paper')) ?></label>
                        <select id="paper" name="paper" title="<?= e(L('tree.print.tip_paper')) ?>">
                            <?php foreach (array_keys($paperSizes) as $pk): ?>
                                <?php $largePaper = in_array($pk, ['A2', 'A1', 'A0'], true); ?>
                                <option value="<?= e($pk) ?>" <?= $pk === $paper ? 'selected' : '' ?>><?= e($pk) ?> (<?= (int)$paperSizes[$pk][0] ?> × <?= (int)$paperSizes[$pk][1] ?> mm<?= $largePaper ? ' · ' . e(L('tree.print.paper_plotter')) : '' ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="tp-field">
                        <label for="orient" title="<?= e(L('tree.print.tip_orient')) ?>"><?= e(L('tree.print.orient')) ?></label>
                        <select id="orient" name="orient" title="<?= e(L('tree.print.tip_orient')) ?>">
                            <option value="auto" <?= $orient === 'auto' ? 'selected' : '' ?>><?= e(L('tree.print.orient_auto')) ?></option>
                            <option value="portrait" <?= $orient === 'portrait' ? 'selected' : '' ?>><?= e(L('tree.print.orient_portrait')) ?></option>
                            <option value="landscape" <?= $orient === 'landscape' ? 'selected' : '' ?>><?= e(L('tree.print.orient_landscape')) ?></option>
                        </select>
                    </div>
                </div>
            </div>

            <div class="tp-group tp-poster<?= $posterOn ? '' : ' tp-off' ?>" id="tp-poster-group">
                <div class="tp-group-title"><?= e(L('tree.print.group_poster')) ?></div>
                <div class="tp-group-row">
                    <div class="<?= $fOverlap['class'] ?>" data-tp-when="poster">
                        <label for="overlap" title="<?= $fOverlap['title'] ?>"><?= e(L('tree.print.overlap')) ?></label>
                        <select id="overlap" name="overlap" title="<?= $fOverlap['title'] ?>" data-tp-tip-on="<?= $fOverlap['tip_on'] ?>" data-tp-tip-off="<?= $fOverlap['tip_off'] ?>"<?= $fOverlap['disabled'] ?>>
                            <?php foreach ([0, 10, 15, 20] as $ov): ?>
                                <option value="<?= $ov ?>" <?= (int)$overlap === $ov ? 'selected' : '' ?>><?= $ov === 0 ? e(L('tree.print.overlap_none')) : $ov . ' mm' ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="<?= $fScale['class'] ?>" data-tp-when="poster-auto">
                        <label for="scale" title="<?= $fScale['title'] ?>"><?= e(L('tree.print.scale')) ?></label>
                        <select id="scale" name="scale" title="<?= $fScale['title'] ?>" data-tp-tip-on="<?= $fScale['tip_on'] ?>" data-tp-tip-off="<?= $fScale['tip_off'] ?>"<?= $fScale['disabled'] ?>>
                            <?php foreach ([100, 125, 150] as $sc): ?>
                                <option value="<?= $sc ?>" <?= $scalePct === $sc ? 'selected' : '' ?>><?= $sc ?> %</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="<?= $fTiles['class'] ?>" data-tp-when="poster">
                        <label for="tiles" title="<?= $fTiles['title'] ?>"><?= e(L('tree.print.tiles')) ?></label>
                        <select id="tiles" name="tiles" title="<?= $fTiles['title'] ?>" data-tp-tip-on="<?= $fTiles['tip_on'] ?>" data-tp-tip-off="<?= $fTiles['tip_off'] ?>"<?= $fTiles['disabled'] ?>>
                            <option value="auto" <?= $tilesMode === 'auto' ? 'selected' : '' ?>><?= e(L('tree.print.tiles_auto')) ?></option>
                            <option value="manual" <?= $tilesMode === 'manual' ? 'selected' : '' ?>><?= e(L('tree.print.tiles_manual')) ?></option>
                        </select>
                    </div>
                    <div class="<?= $fCols['class'] ?>" data-tp-when="poster-manual">
                        <label for="cols" title="<?= $fCols['title'] ?>"><?= e(L('tree.print.cols')) ?></label>
                        <input type="number" id="cols" name="cols" min="1" max="20" value="<?= (int)($manCols ?? 2) ?>" title="<?= $fCols['title'] ?>" data-tp-tip-on="<?= $fCols['tip_on'] ?>" data-tp-tip-off="<?= $fCols['tip_off'] ?>"<?= $fCols['disabled'] ?>>
                    </div>
                    <div class="<?= $fRows['class'] ?>" data-tp-when="poster-manual">
                        <label for="rows" title="<?= $fRows['title'] ?>"><?= e(L('tree.print.rows')) ?></label>
                        <input type="number" id="rows" name="rows" min="1" max="20" value="<?= (int)($manRows ?? 2) ?>" title="<?= $fRows['title'] ?>" data-tp-tip-on="<?= $fRows['tip_on'] ?>" data-tp-tip-off="<?= $fRows['tip_off'] ?>"<?= $fRows['disabled'] ?>>
                    </div>
                </div>
            </div>

            <div class="tp-group tp-apply">
                <div class="tp-group-row">
                    <button type="submit" class="btn btn-secondary"><?= e(L('tree.print.apply')) ?></button>
                </div>
            </div>
        </div>

        <div class="tp-note<?= $formState === 'fit' ? ' is-on' : '' ?>" data-tp-note="fit"><?= e(L('tree.print.note_fit')) ?></div>
        <div class="tp-note<?= $formState === 'poster-auto' ? ' is-on' : '' ?>" data-tp-note="poster-auto"><?= e(L('tree.print.note_poster_auto')) ?></div>
        <div class="tp-note<?= $formState === 'poster-manual' ? ' is-on' : '' ?>" data-tp-note="poster-manual"><?= e(L('tree.print.note_poster_manual')) ?></div>
    </form>
    <script>
    (function () {
        var form = document.getElementById('tp-form');
        if (!form) { return; }
        var mode = document.getElementById('mode');
        var tiles = document.getElementById('tiles');
        if (!mode || !tiles) { return; }
        var fields = form.querySelectorAll('[data-tp-when]');
        var notes = form.querySelectorAll('[data-tp-note]');
        var posterGroup = document.getElementById('tp-poster-group');
        function active(need, state) {
            if (need === 'poster') { return state !== 'fit'; }
            if (need === 'poster-auto') { return state === 'poster-auto'; }
            if (need === 'poster-manual') { return state === 'poster-manual'; }
            return true;
        }
        function sync() {
            var state = mode.value === 'poster' ? (tiles.value === 'manual' ? 'poster-manual' : 'poster-auto') : 'fit';
            for (var i = 0; i < fields.length; i++) {
                var el = fields[i];
                var on = active(el.getAttribute('data-tp-when'), state);
                el.classList.toggle('tp-off', !on);
                var ctrls = el.querySelectorAll('select, input');
                for (var j = 0; j < ctrls.length; j++) {
                    var ctl = ctrls[j];
                    ctl.disabled = !on;
                    var tip = on ? ctl.getAttribute('data-tp-tip-on') : ctl.getAttribute('data-tp-tip-off');
                    if (tip !== null) { ctl.title = tip; }
                }
                var lbl = el.querySelector('label');
                if (lbl && ctrls.length) { lbl.title = ctrls[0].title; }
            }
            for (var k = 0; k < notes.length; k++) {
                notes[k].classList.toggle('is-on', notes[k].getAttribute('data-tp-note') === state);
            }
            if (posterGroup) { posterGroup.classList.toggle('tp-off', state === 'fit'); }
        }
        mode.addEventListener('change', sync);
        tiles.addEventListener('change', sync);
        sync();
    })();
    </script>

    <div class="tp-actions">
        <?php if ($plan !== null && $plan['ok']): ?>
            <button type="button" class="btn" onclick="window.print()"><?= e(L('tree.print.button')) ?></button>
        <?php endif; ?>
        <a class="btn btn-secondary" href="<?= e($backUrl) ?>">&larr; <?= e(L('tree.print.back')) ?></a>
        <span class="tp-info" style="margin-top:0">
            <span><?= e($viewLabel) ?><?= $person ? ' · ' . e(tree_name($person)) : '' ?></span>
            <span><?= e(L('tree.print.context_gen', $genLabel)) ?></span>
            <?php if ($dirLabel !== ''): ?><span><?= e(L('tree.print.context_dir', $dirLabel)) ?></span><?php endif; ?>
        </span>
    </div>

    <?php if ($plan !== null && $plan['ok']): ?>
        <div class="tp-info">
            <span><?= e(L('tree.print.info_scale', (string)(int)round($plan['factor'] * 100), $ptFmt((float)$plan['minFontPt']))) ?></span>
            <span><?= e(L('tree.print.info_size', $numFmt($diag['w'] * $plan['factor']), $numFmt($diag['h'] * $plan['factor']), $numFmt($plan['pw']), $numFmt($plan['ph']), $orientLabel($plan['orient']))) ?></span>
            <?php if ($plan['mode'] === 'poster'): ?>
                <span><?= e($plan['sheetCount'] > 1 ? L('tree.print.info_sheets', (string)$plan['sheetCount'], (string)$plan['cols'], (string)$plan['rows']) : L('tree.print.info_single')) ?></span>
                <?php if ($plan['planFirst']): ?>
                    <span><?= e(L('tree.print.info_pages', (string)$plan['pages'], '1')) ?></span>
                <?php endif; ?>
            <?php else: ?>
                <span><?= e(L('tree.print.info_single')) ?></span>
            <?php endif; ?>
        </div>
        <?php if ($plan['warnSmall']): ?>
            <div class="tp-warn"><?= e(L('tree.print.warn_small', $ptFmt((float)$plan['minFontPt']))) ?></div>
        <?php endif; ?>
        <div class="tp-hint"><?= e(L('tree.print.hint_print')) ?></div>
        <?php if ($plan['mode'] === 'poster' && $plan['sheetCount'] > 1): ?>
            <div class="tp-hint"><?= e(L('tree.print.hint_bleed')) ?></div>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="tp-error"><?= e($error) ?></div>
    <?php endif; ?>
    <?php if (!$person): ?>
        <div class="tp-error"><?= e(L('tree.no_person_found')) ?></div>
    <?php endif; ?>
</div>

<?php if ($plan !== null && $plan['ok'] && $diag !== null && $person): ?>
<div class="tp-pages">
<?php
$metaLines = [
    L('tree.print.glue_person', tree_name($person), $person['gramps_id']),
    L('tree.print.glue_view', $viewLabel, $genLabel),
    L('tree.print.glue_grid', (string)$plan['cols'], (string)$plan['rows'], (string)$plan['sheetCount'], (string)(int)round((float)$plan['overlap'])),
    L('tree.print.glue_size', $numFmt($diag['w'] * $plan['factor']), $numFmt($diag['h'] * $plan['factor']), (string)(int)round($plan['factor'] * 100), $paper, $orientLabel($plan['orient'])),
];
if ($plan['planFirst']) {
    echo tp_plan_sheet_html($diag, $plan, $title, $metaLines);
}
$total = (int)$plan['sheetCount'];
foreach ($plan['tiles'] as $tile) {
    echo tp_sheet_html($diag, $plan, $tile, $title, (int)$tile['idx'], $total);
}
?>
</div>
<?php endif; ?>

</body>
</html>
