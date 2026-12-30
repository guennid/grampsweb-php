<?php
/**
 * Gemeinsame Tab-Leiste fuer den Stammbaum-Bereich. Wird von tree.php,
 * timeline.php und lifespans.php eingebunden, damit alle drei Seiten
 * identische Navigations-Buttons haben.
 *
 * Vor dem Include setzen (alle optional):
 *   $tabPid    int   Hauptpersonen-ID; 0/leer = Standardperson wie tree.php
 *   $tabGen    int   Generationstiefe (0-10, 0 = Alle, Standard 4)
 *   $tabView   str   anc|desc|hour|rel|fan (Standard anc)
 *   $tabDir    str   h|v Darstellungsrichtung (Standard h; wird an die
 *                    Ansichts-Tabs weitergereicht, wirkt nur bei anc/desc)
 *   $tabActive str   'tree' | 'timeline' | 'lifespans'
 */
$tabPid    = isset($tabPid) ? (int)$tabPid : 0;
$tabGen    = min(10, max(0, (int)($tabGen ?? 4)));
$tabView   = in_array($tabView ?? '', ['desc', 'hour', 'rel', 'fan'], true) ? $tabView : 'anc';
$tabDir    = ($tabDir ?? 'h') === 'v' ? 'v' : 'h';
$tabActive = $tabActive ?? 'tree';

if ($tabPid <= 0) {
    // Standardperson wie tree.php: Hauptperson, sonst erste Person
    $tabPid = (int)db()->query('SELECT id FROM people WHERE is_main = 1 LIMIT 1')->fetchColumn();
    if ($tabPid <= 0) {
        $tabPid = (int)db()->query('SELECT id FROM people ORDER BY surname, given_name LIMIT 1')->fetchColumn();
    }
}
$idArg = $tabPid > 0 ? 'id=' . $tabPid . '&' : '';
?>
<div class="gw-tabs">
    <a class="gw-tab<?= ($tabActive === 'tree' && $tabView === 'anc') ? ' active' : '' ?>"
       href="tree.php?<?= e($idArg) ?>gen=<?= $tabGen ?>&view=anc&dir=<?= $tabDir ?>">&#127807; <?= e(L('tree.ancestor_chart')) ?></a>
    <a class="gw-tab<?= ($tabActive === 'tree' && $tabView === 'desc') ? ' active' : '' ?>"
       href="tree.php?<?= e($idArg) ?>gen=<?= $tabGen ?>&view=desc&dir=<?= $tabDir ?>">&#127793; <?= e(L('tree.descendant_chart')) ?></a>
    <a class="gw-tab<?= ($tabActive === 'tree' && $tabView === 'hour') ? ' active' : '' ?>"
       href="tree.php?<?= e($idArg) ?>gen=<?= $tabGen ?>&view=hour&dir=<?= $tabDir ?>">&#8987; <?= e(L('tree.hourglass')) ?></a>
    <a class="gw-tab<?= ($tabActive === 'tree' && $tabView === 'rel') ? ' active' : '' ?>"
       href="tree.php?<?= e($idArg) ?>gen=<?= $tabGen ?>&view=rel&dir=<?= $tabDir ?>">&#128279; <?= e(L('tree.relationship_chart')) ?></a>
    <a class="gw-tab<?= ($tabActive === 'tree' && $tabView === 'fan') ? ' active' : '' ?>"
       href="tree.php?<?= e($idArg) ?>gen=<?= $tabGen ?>&view=fan&dir=<?= $tabDir ?>">&#127744; <?= e(L('tree.fan_chart')) ?></a>
    <a class="gw-tab<?= $tabActive === 'timeline' ? ' active' : '' ?>"
       href="timeline.php?<?= e($idArg) ?>gen=<?= $tabGen ?>&view=<?= e($tabView) ?>">&#128337; <?= e(L('nav.timeline')) ?></a>
    <a class="gw-tab<?= $tabActive === 'lifespans' ? ' active' : '' ?>"
       href="lifespans.php?<?= e($idArg) ?>gen=<?= $tabGen ?>&view=<?= e($tabView) ?>">&#128101; <?= e(L('tree.lifespans')) ?></a>
</div>