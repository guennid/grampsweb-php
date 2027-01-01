<?php
/**
 * Verlauf: kompakte Übersicht der zuletzt vorgenommenen Änderungen
 * (wie "recent activity" in Gramps Web). Der vollständige Log mit
 * Filtern und Seitenzahlen liegt auf revisions.php (Änderungen).
 */
require_once __DIR__ . '/includes/functions.php';
require_login();
if (is_privacy_restricted()) {
    privacy_deny_page();
}

// Deutscher Objekttyp-Name -> Detailseite
$detailMap = [
    'Person'    => 'person.php',
    'Familie'   => 'family.php',
    'Ereignis'  => 'event.php',
    'Ort'       => 'place.php',
    'Quelle'    => 'source.php',
    'Zitat'     => 'citation.php',
    'Archiv'    => 'repository.php',
    'Notiz'     => 'note.php',
    'Medium'    => 'media.php',
];
$actionColors = [
    'Angelegt' => '#2e7d32',
    'Geändert' => '#1565c0',
    'Gelöscht' => '#c62828',
];

$limit = 20;
$total = (int)db()->query('SELECT COUNT(*) c FROM changes')->fetch()['c'];
$rows  = db()->query('SELECT * FROM changes ORDER BY changed_at DESC LIMIT ' . $limit)->fetchAll();

$page_title = L('nav.history');
$active     = 'recent';
include __DIR__ . '/includes/header.php';
?>

<div class="card">
    <h2 class="u-margin-0-0-4px u-font-size-18px">&#128337; <?= e(L('nav.history')) ?></h2>
    <p class="u-margin-0-0-14px u-font-size-13px u-color-text-dim">
        <?= e(L('verlauf.intro', number_format(min($total, $limit), 0, ',', '.'), number_format($total, 0, ',', '.'))) ?>
        <?php if ($total > $limit): ?>
            <a href="revisions.php"><?= e(L('verlauf.view_log')) ?> &rarr;</a>
        <?php endif; ?>
    </p>

    <?php if (!$rows): ?>
        <p class="u-color-text-dim u-margin-0">
            <?= e(L('verlauf.empty')) ?>
        </p>
    <?php else: ?>
        <?php
        $currentDay = '';
        $today      = date('Y-m-d');
        $yesterday  = date('Y-m-d', strtotime('-1 day'));
        ?>
        <ul class="chg-list">
            <?php foreach ($rows as $r): ?>
                <?php
                $day      = date('Y-m-d', strtotime($r['changed_at']));
                $dayLabel = $day === $today ? L('common.today')
                          : ($day === $yesterday ? L('common.yesterday') : date('d. F Y', strtotime($r['changed_at'])));
                if ($day !== $currentDay):
                    $currentDay = $day;
                ?>
                    <li class="chg-day"><?= e($dayLabel) ?></li>
                <?php endif; ?>
                <?php
                // "Aktion: Typ" aufteilen
                $ot     = (string)$r['object_type'];
                $action = $ot;
                $objTyp = $ot;
                if (str_contains($ot, ': ')) {
                    [$action, $objTyp] = explode(': ', $ot, 2);
                }
                $color   = $actionColors[$action] ?? '#607d8b';
                $objName = chg_obj_name($objTyp, (int)$r['object_id']);
                ?>
                <li class="chg-item">
                    <span class="chg-zeit"><?= e(date('H:i', strtotime($r['changed_at']))) ?></span>
                    <span class="chg-badge" data-css="<?= e(json_encode(['background' => $color])) ?>"><?= e($action) ?></span>
                    <span class="chg-main">
                        <?php if (isset($detailMap[$objTyp])): ?>
                            <a class="chg-label" href="<?= e($detailMap[$objTyp]) ?>?id=<?= (int)$r['object_id'] ?>">
                                <?= e($objName !== null ? $objName : $r['label']) ?>
                            </a>
                        <?php else: ?>
                            <span class="chg-label"><?= e($objName !== null ? $objName : $r['label']) ?></span>
                        <?php endif; ?>
                        <span class="chg-sub"><?= e($objTyp) ?><?= $objName !== null ? ' · ' . e($r['label']) : '' ?> · <?= e(L('common.by')) ?> <?= e($r['changed_by']) ?></span>
                    </span>
                    <span class="item-time"><?= e(fmt_ago($r['changed_at'])) ?></span>
                </li>
            <?php endforeach; ?>
        </ul>

        <?php if ($total > $limit): ?>
            <p class="u-margin-14px-0-0 u-text-align-center">
                <a class="btn btn-sm btn-outline" href="revisions.php">
                    <?= e(L('verlauf.view_all', number_format($total, 0, ',', '.'))) ?> &rarr;
                </a>
            </p>
        <?php endif; ?>
    <?php endif; ?>
</div>

<!-- Schnellzugriff auf die Objekt-Listen -->
<div class="card">
    <h3 class="u-margin-top-0"><?= e(L('verlauf.quick_links')) ?></h3>
    <p class="u-margin-0 u-display-flex u-flex-wrap-wrap u-gap-8px">
        <a class="btn btn-sm btn-outline" href="list.php?type=people">&#128100; <?= e(L('type.people')) ?></a>
        <a class="btn btn-sm btn-outline" href="list.php?type=families">&#128101; <?= e(L('type.families')) ?></a>
        <a class="btn btn-sm btn-outline" href="list.php?type=events">&#128197; <?= e(L('type.events')) ?></a>
        <a class="btn btn-sm btn-outline" href="list.php?type=places">&#128205; <?= e(L('type.places')) ?></a>
        <a class="btn btn-sm btn-outline" href="timeline.php">&#128337; <?= e(L('nav.timeline')) ?></a>
        <a class="btn btn-sm btn-outline" href="revisions.php">&#128260; <?= e(L('verlauf.changes_log')) ?></a>
    </p>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>