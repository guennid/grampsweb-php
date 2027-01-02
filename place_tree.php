<?php
/**
 * Hierarchische Ortsansicht: Baum aus places.parent_id mit Links zu Orten.
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/map_lib.php';
require_login();

$tree = map_place_hierarchy(db());
$countNodes = static function (array $nodes) use (&$countNodes): int {
    $n = 0;
    foreach ($nodes as $node) {
        $n++;
        if (!empty($node['children'])) {
            $n += $countNodes($node['children']);
        }
    }
    return $n;
};
$totalPlaces = $countNodes($tree);
$renderNodes = static function (array $nodes) use (&$renderNodes): void {
    echo '<ul class="place-tree">';
    foreach ($nodes as $node) {
        $hasCoords = $node['lat'] !== null && $node['lng'] !== null;
        echo '<li class="place-tree-item">';
        echo '<a href="place.php?id=' . (int)$node['id'] . '"><strong>' . e((string)$node['name']) . '</strong></a>';
        if ((string)$node['place_type'] !== '') {
            echo ' <span class="u-font-size-12px u-color-text-dim">(' . e((string)$node['place_type']) . ')</span>';
        }
        if ($hasCoords) {
            echo ' <span class="u-font-size-11px u-color-text-dim">' . e(number_format((float)$node['lat'], 4, ',', '.')) . ', '
                . e(number_format((float)$node['lng'], 4, ',', '.')) . '</span>';
        } else {
            echo ' <span class="stat-pill stat-warn u-font-size-11px">' . e(L('quality.check_places_no_coords')) . '</span>';
        }
        if (!empty($node['children'])) {
            $renderNodes($node['children']);
        }
        echo '</li>';
    }
    echo '</ul>';
};

$page_title = L('map.place_tree_title');
$active = 'map';
include __DIR__ . '/includes/header.php';
?>
<div class="card">
    <h2 class="u-margin-0-0-4px u-font-size-18px">&#127795; <?= e(L('map.place_tree_title')) ?></h2>
    <p class="u-margin-0-0-10px u-font-size-13px u-color-text-dim"><?= e(L('map.place_tree_intro')) ?></p>
    <p class="u-margin-0 u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-center">
        <a class="btn btn-sm btn-outline" href="map.php">&larr; <?= e(L('nav.map')) ?></a>
        <span class="u-font-size-12px u-color-text-dim"><?= e(L('map.place_tree_count', (string)$totalPlaces)) ?></span>
    </p>
</div>

<div class="card">
    <?php if (!$tree): ?>
        <p class="u-margin-0 u-color-text-dim u-font-size-13px"><?= e(L('map.place_tree_empty')) ?></p>
    <?php else: ?>
        <div class="place-tree-wrap">
            <?php $renderNodes($tree); ?>
        </div>
    <?php endif; ?>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
