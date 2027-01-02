<?php
/**
 * Interaktive Landkarte: Orte und Ereignisse mit Koordinaten auf
 * OpenStreetMap (Leaflet + MarkerCluster), Filter nach Zeitraum/Typ.
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/map_lib.php';
require_login();

$filters   = map_filters_from_request($_GET);
$available = map_available_filters(db());
$tree      = map_tree_filter(db(), $filters);
$mainPerson = null;
try {
    $privMain = is_privacy_restricted() ? ' AND NOT ' . privacy_living_sql('p') : '';
    $stMain = db()->query('SELECT p.id, p.gramps_id, p.prefix, p.given_name, p.surname
                             FROM people p WHERE p.is_main = 1' . $privMain . ' LIMIT 1');
    $mainPerson = $stMain ? ($stMain->fetch(PDO::FETCH_ASSOC) ?: null) : null;
} catch (Throwable $e) {
    $mainPerson = null;
}
$baseParams = array_filter([
    'year_from' => $filters['year_from'], 'year_to' => $filters['year_to'],
    'event_type' => $filters['event_type'], 'place_type' => $filters['place_type'],
], static function ($v) { return $v !== null && $v !== ''; });
$eventTypes = $available['event_types'];
if ($filters['event_type'] !== ''
    && !in_array($filters['event_type'], array_column($eventTypes, 'value'), true)) {
    $eventTypes[] = [
        'value' => $filters['event_type'],
        'label' => evt_label($filters['event_type']),
    ];
}
$placeTypes = $available['place_types'];
if ($filters['place_type'] !== '' && !in_array($filters['place_type'], $placeTypes, true)) {
    $placeTypes[] = $filters['place_type'];
}

$geoParams = array_filter([
    'year_from' => $filters['year_from'], 'year_to' => $filters['year_to'],
    'event_type' => $filters['event_type'], 'place_type' => $filters['place_type'],
    'person' => $filters['person'], 'tree_scope' => $filters['tree_scope'],
], static function ($v) { return $v !== null && $v !== ''; });
$geoParams['download'] = '1';
$geoUrl = 'map_geojson.php?' . http_build_query($geoParams);
$hasTimeline = $available['year_min'] !== null && $available['year_max'] !== null;

$page_title = L('map.title');
$active     = 'map';
$extra_css  = [
    'assets/vendor/leaflet/leaflet.css',
    'assets/vendor/leaflet/MarkerCluster.css',
    'assets/vendor/leaflet/MarkerCluster.Default.css',
];
include __DIR__ . '/includes/header.php';
?>

<div class="card map-filter-card">
    <h2 class="u-margin-0-0-4px u-font-size-18px">&#128506; <?= e(L('map.title')) ?></h2>
    <p class="u-margin-0-0-12px u-font-size-13px u-color-text-dim"><?= e(L('map.intro')) ?></p>

    <?php if ($available['place_count'] === 0 && $available['event_count'] === 0): ?>
        <div class="card u-border-color-e6b800 u-background-fffbe6 u-margin-0-0-12px u-font-size-13px">
            &#8505; <?= e(L('map.no_coords')) ?>
        </div>
    <?php endif; ?>

    <form method="get" action="map.php" class="map-filters">
        <div class="map-filter-field">
            <label for="map-year-from"><?= e(L('map.year_from')) ?></label>
            <input type="number" id="map-year-from" name="year_from" min="1" max="2200" step="1"
                   value="<?= $filters['year_from'] !== null ? (int)$filters['year_from'] : '' ?>"
                   placeholder="<?= $available['year_min'] !== null ? (int)$available['year_min'] : '' ?>">
        </div>
        <div class="map-filter-field">
            <label for="map-year-to"><?= e(L('map.year_to')) ?></label>
            <input type="number" id="map-year-to" name="year_to" min="1" max="2200" step="1"
                   value="<?= $filters['year_to'] !== null ? (int)$filters['year_to'] : '' ?>"
                   placeholder="<?= $available['year_max'] !== null ? (int)$available['year_max'] : '' ?>">
        </div>
        <div class="map-filter-field">
            <label for="map-event-type"><?= e(L('map.event_type')) ?></label>
            <select id="map-event-type" name="event_type">
                <option value=""><?= e(L('map.all_types')) ?></option>
                <?php foreach ($eventTypes as $et): ?>
                    <option value="<?= e($et['value']) ?>"<?= $filters['event_type'] === $et['value'] ? ' selected' : '' ?>>
                        <?= e($et['label']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="map-filter-field">
            <label for="map-place-type"><?= e(L('map.place_type')) ?></label>
            <select id="map-place-type" name="place_type">
                <option value=""><?= e(L('map.all_types')) ?></option>
                <?php foreach ($placeTypes as $pt): ?>
                    <option value="<?= e($pt) ?>"<?= $filters['place_type'] === $pt ? ' selected' : '' ?>>
                        <?= e($pt) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="map-filter-field">
            <label for="map-person"><?= e(L('map.person_filter')) ?></label>
            <input type="text" id="map-person" name="person" value="<?= e($filters['person']) ?>"
                   data-people-picker="1" autocomplete="off"
                   placeholder="<?= e(L('map.person_filter_placeholder')) ?>">
        </div>
        <div class="map-filter-field">
            <label for="map-tree-scope"><?= e(L('map.tree_scope')) ?></label>
            <select id="map-tree-scope" name="tree_scope">
                <?php $selectedScope = $filters['tree_scope'] !== '' ? $filters['tree_scope'] : 'hour'; ?>
                <?php foreach (map_tree_views() as $scopeKey => $scopeLabel): ?>
                    <option value="<?= e($scopeKey) ?>"<?= $selectedScope === $scopeKey ? ' selected' : '' ?>><?= e($scopeLabel) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="map-filter-actions">
            <button type="submit" class="btn"><?= e(L('map.apply')) ?></button>
            <a class="btn btn-outline" href="map.php"><?= e(L('map.reset')) ?></a>
        </div>
    </form>
    <?php if ($tree['active'] && $tree['invalid']): ?>
        <div class="error-box u-margin-top-10px"><?= e(L('map.person_not_found')) ?></div>
    <?php elseif ($tree['active'] && !empty($tree['person'])): ?>
        <p class="u-margin-10px-0-0 u-font-size-13px">
            <span class="stat-pill stat-ok"><?= e(L('map.tree_filter_info', (string)$tree['person']['name'], (string)count($tree['ids']))) ?></span>
        </p>
    <?php endif; ?>
    <?php if ($mainPerson): ?>
        <p class="u-margin-8px-0-0 u-font-size-12px u-color-text-dim">
            <?= e(L('index.main_person')) ?>:
            <a href="map.php?<?= e(http_build_query(array_merge($baseParams, ['person' => (string)$mainPerson['gramps_id'], 'tree_scope' => 'hour']))) ?>"><?= e(privacy_person_name($mainPerson)) ?></a>
        </p>
    <?php endif; ?>
</div>

<div class="card map-card">
    <div class="map-toolbar">
        <span id="map-count" class="u-font-size-13px u-color-text-dim" aria-live="polite"></span>
        <span class="u-display-flex u-flex-wrap-wrap u-gap-8px u-align-items-center">
            <a class="btn btn-sm btn-outline" href="place_tree.php">&#127795; <?= e(L('map.place_tree_link')) ?></a>
            <a class="btn btn-sm btn-outline" href="<?= e($geoUrl) ?>">&#11015; <?= e(L('map.geojson_export')) ?></a>
        </span>
    </div>
    <?php if ($hasTimeline): ?>
    <div class="map-playback" id="map-playback">
        <button type="button" class="btn btn-sm" id="map-play-btn" aria-label="<?= e(L('map.play')) ?>">&#9654; <span id="map-play-label"><?= e(L('map.play')) ?></span></button>
        <input type="range" id="map-year-slider" min="<?= (int)$available['year_min'] ?>" max="<?= (int)$available['year_max'] ?>"
               value="<?= (int)$available['year_max'] ?>" step="1" aria-label="<?= e(L('map.timeline')) ?>">
        <span id="map-year-label" class="u-font-size-13px u-color-text-dim u-white-space-nowrap"><?= e(L('map.timeline')) ?>: <?= (int)$available['year_max'] ?></span>
    </div>
    <?php endif; ?>
    <div id="map" class="gw-map" role="application" aria-label="<?= e(L('map.map_aria')) ?>"
         data-map-url="map_data.php"
         data-count-tpl="<?= e(L('map.count')) ?>"
         data-count-tpl-filtered="<?= e(L('map.count_filtered')) ?>"
         data-label-places="<?= e(L('map.layer_places')) ?>"
         data-label-events="<?= e(L('map.layer_events')) ?>"
         data-label-year="<?= e(L('map.popup_year')) ?>"
         data-msg-loading="<?= e(L('map.loading')) ?>"
         data-msg-error="<?= e(L('map.error')) ?>"
         data-msg-empty="<?= e(L('map.empty')) ?>"
         data-msg-truncated="<?= e(L('map.truncated')) ?>"
         data-layer-places="<?= e(L('map.layer_places')) ?>"
         data-layer-events="<?= e(L('map.layer_events')) ?>"
         data-layer-movements="<?= e(L('map.layer_movements')) ?>"
         data-layer-heat="<?= e(L('map.layer_heat')) ?>"
         data-label-movement="<?= e(L('map.popup_movement')) ?>"
         data-label-from="<?= e(L('map.popup_from')) ?>"
         data-label-to="<?= e(L('map.popup_to')) ?>"
         data-label-play="<?= e(L('map.play')) ?>"
         data-label-pause="<?= e(L('map.pause')) ?>"
         data-label-timeline="<?= e(L('map.timeline')) ?>"
         data-year-min="<?= $available['year_min'] !== null ? (int)$available['year_min'] : '' ?>"
         data-year-max="<?= $available['year_max'] !== null ? (int)$available['year_max'] : '' ?>"
         data-count-tpl-movements="<?= e(L('map.count_movements')) ?>"
         data-msg-movements-truncated="<?= e(L('map.movements_truncated')) ?>"
         data-label-place="<?= e(L('map.popup_place')) ?>"
         data-label-event="<?= e(L('map.popup_event')) ?>"
         data-label-persons="<?= e(L('map.popup_persons')) ?>"
         data-label-type="<?= e(L('map.popup_type')) ?>"
         data-label-date="<?= e(L('map.popup_date')) ?>"
         data-label-events="<?= e(L('map.popup_events')) ?>"
         data-label-open-place="<?= e(L('map.open_place')) ?>"
         data-label-open-event="<?= e(L('map.open_event')) ?>"
         data-osm-label="<?= e(L('map.osm_label')) ?>"></div>
    <p id="map-status" class="map-status u-font-size-13px u-color-text-dim" role="status"><?= e(L('map.loading')) ?></p>
    <noscript><p class="u-color-c62828 u-font-size-13px"><?= e(L('map.noscript')) ?></p></noscript>
</div>

<script src="assets/vendor/leaflet/leaflet.js" defer></script>
<script src="assets/vendor/leaflet/leaflet.markercluster.js" defer></script>
<script src="assets/js/map.js?v=<?= (int)@filemtime(__DIR__ . '/assets/js/map.js') ?>" defer></script>

<?php include __DIR__ . '/includes/footer.php'; ?>
