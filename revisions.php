<?php
/**
 * Änderungen (Änderungsprotokoll wie in Gramps Web): zeigt die changes-Tabelle,
 * gefiltert nach Objekttyp und nach Tagen gruppiert. Beschrieben wird automatisch
 * von der CRUD-Verwaltung (Angelegt/Geändert/Gelöscht), ergänzend mit
 * Demo-Einträgen aus schema.sql.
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
// Objekttyp (DB-Wert) -> uebersetzter Anzeigename fuer die Filter-Tabs
$typeLabels = [
    'Person'   => L('type.person'),
    'Familie'  => L('type.family'),
    'Ereignis' => L('type.event'),
    'Ort'      => L('type.place'),
    'Quelle'   => L('type.source'),
    'Zitat'    => L('type.citation'),
    'Archiv'   => L('type.repository'),
    'Notiz'    => L('type.note'),
    'Medium'   => L('type.media'),
];
// Aktion (erstes Wort) -> Farbe
$actionColors = [
    'Angelegt' => '#2e7d32',
    'Geändert' => '#1565c0',
    'Gelöscht' => '#c62828',
];

// ---------- Filter + Pagination ----------
$typFilter = (string)($_GET['typ'] ?? '');
if (!isset($detailMap[$typFilter])) {
    $typFilter = '';
}
$perPage = 50;
$page    = max(1, (int)($_GET['page'] ?? 1));
$offset  = ($page - 1) * $perPage;

$where  = '';
$params = [];
if ($typFilter !== '') {
    $where    = 'WHERE object_type LIKE ?';
    $params[] = '%' . $typFilter;
}
$stmt = db()->prepare("SELECT COUNT(*) c FROM changes $where");
$stmt->execute($params);
$total  = (int)$stmt->fetch()['c'];
$lastPage = max(1, (int)ceil($total / $perPage));
$page  = min($page, $lastPage);
$offset = ($page - 1) * $perPage;

$stmt = db()->prepare("SELECT * FROM changes $where ORDER BY changed_at DESC LIMIT $perPage OFFSET $offset");
$stmt->execute($params);
$rows = $stmt->fetchAll();

// ---------- Darstellung ----------
$page_title = L('revisions.title');
$active     = 'revisions';
include __DIR__ . '/includes/header.php';
?>

<div class="card">
    <h2 class="u-margin-0-0-4px u-font-size-18px">&#128260; <?= e(L('revisions.title')) ?></h2>
    <p class="u-margin-0-0-12px u-font-size-13px u-color-text-dim">
        <?= e(L('revisions.intro', number_format($total, 0, ',', '.'))) ?>
    </p>

    <!-- Filter nach Objekttyp -->
    <div class="gw-tabs u-margin-bottom-14px">
        <a class="gw-tab<?= $typFilter === '' ? ' active' : '' ?>" href="revisions.php"><?= e(L('common.all')) ?></a>
        <?php foreach ($detailMap as $t => $href): ?>
            <a class="gw-tab<?= $typFilter === $t ? ' active' : '' ?>"
               href="revisions.php?typ=<?= e($t) ?>"><?= e($typeLabels[$t] ?? $t) ?></a>
        <?php endforeach; ?>
    </div>

    <?php if (!$rows): ?>
        <p class="u-color-text-dim u-margin-0">
            <?php if ($typFilter !== ''): ?>
                <?= e(L('revisions.no_results_type', $typeLabels[$typFilter] ?? $typFilter)) ?>
            <?php else: ?>
                <?= e(L('revisions.no_results')) ?>
            <?php endif; ?>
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
                $day   = date('Y-m-d', strtotime($r['changed_at']));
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

        <?php if ($lastPage > 1): ?>
            <p class="u-margin-14px-0-0 u-text-align-center">
                <?php if ($page > 1): ?>
                    <a class="btn btn-sm btn-outline"
                       href="revisions.php?<?= e(http_build_query(['typ' => $typFilter, 'page' => $page - 1])) ?>">&laquo; <?= e(L('common.back')) ?></a>
                <?php endif; ?>
                <span class="u-margin-0-10px u-color-text-dim u-font-size-13px">
                    <?= e(L('revisions.page', (string)$page, (string)$lastPage)) ?>
                </span>
                <?php if ($page < $lastPage): ?>
                    <a class="btn btn-sm btn-outline"
                       href="revisions.php?<?= e(http_build_query(['typ' => $typFilter, 'page' => $page + 1])) ?>"><?= e(L('revisions.next')) ?> &raquo;</a>
                <?php endif; ?>
            </p>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>