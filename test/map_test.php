<?php
/**
 * Automatisierter Test fuer die interaktive Karte (isoliert, PHP 7.4+):
 * - Filter-Parsing, Koordinatenpruefung, Verfuegbare Filter
 * - Marker-Daten (Orte/Ereignisse), Zeitraum-/Typ-Filter, Personenlinks
 * - DSGVO-Filter fuer Gaeste (Ereignisse lebender Personen ausgeblendet)
 * - Leaflet-/MarkerCluster-Assets, CSP-Tile-Freigabe, Seiten-/JS-Markup
 *
 * Aufruf: php test/map_test.php
 */
declare(strict_types=1);

require __DIR__ . '/test_lib.php';

$dbName = test_temp_db_name('grampsweb_map_test');
$mediaDir = test_temp_dir('grampsweb_map_media');
putenv('GRAMPS_TEST_DB_NAME=' . $dbName);
putenv('GRAMPS_TEST_MEDIA_DIR=' . $mediaDir);

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/map_lib.php';

start_session();
$pdo = test_create_temp_db($dbName);
test_load_schema($pdo);

echo "== Filter und Koordinaten ==\n";
$f = map_filters_from_request([]);
test_ok('Leere Filter', $f['year_from'] === null && $f['year_to'] === null
    && $f['event_type'] === '' && $f['place_type'] === '');
$f = map_filters_from_request(['year_from' => '1930', 'year_to' => '1900', 'event_type' => ' Marriage ', 'place_type' => 'City']);
test_ok('Jahre werden getauscht, Typen getrimmt', $f['year_from'] === 1900 && $f['year_to'] === 1930
    && $f['event_type'] === 'Marriage' && $f['place_type'] === 'City');
$f = map_filters_from_request(['year_from' => 'abc', 'year_to' => '9999']);
test_ok('Ungueltige Jahre werden ignoriert', $f['year_from'] === null && $f['year_to'] === null);
test_ok('Koordinatenpruefung', map_valid_coords('52.52', '13.405')
    && !map_valid_coords('95', '10') && !map_valid_coords('0', '0') && !map_valid_coords('x', 'y'));

echo "== Testdaten ==\n";
$pdo->exec(
    "INSERT INTO places (gramps_id, name, place_type, latitude, longitude) VALUES
     ('P2001', 'Berlin', 'City', 52.520000, 13.405000),
     ('P2002', 'München', 'City', 48.137000, 11.575000),
     ('P2003', 'Dorf', 'Village', 50.000000, 10.000000),
     ('P2004', 'Ungültig', 'City', 95.000000, 10.000000),
     ('P2005', 'Ohne Koordinaten', 'City', NULL, NULL)"
);
$p1 = (int)$pdo->query("SELECT id FROM places WHERE gramps_id = 'P2001'")->fetchColumn();
$p2 = (int)$pdo->query("SELECT id FROM places WHERE gramps_id = 'P2002'")->fetchColumn();
$p3 = (int)$pdo->query("SELECT id FROM places WHERE gramps_id = 'P2003'")->fetchColumn();
$p5 = (int)$pdo->query("SELECT id FROM places WHERE gramps_id = 'P2005'")->fetchColumn();

$pdo->exec(
    "INSERT INTO people (gramps_id, given_name, surname, birth_date, death_date) VALUES
     ('I3001', 'Karl', 'Alt', '1900-01-01', '1970-01-01'),
     ('I3002', 'Anna', 'Alt', '1905-01-01', '1980-01-01'),
     ('I3003', 'Lena', 'Lebend', '2000-01-01', NULL)"
);
$karl = (int)$pdo->query("SELECT id FROM people WHERE gramps_id = 'I3001'")->fetchColumn();
$anna = (int)$pdo->query("SELECT id FROM people WHERE gramps_id = 'I3002'")->fetchColumn();
$lena = (int)$pdo->query("SELECT id FROM people WHERE gramps_id = 'I3003'")->fetchColumn();

$pdo->exec(
    "INSERT INTO events (gramps_id, event_type, description, date_val, place_id) VALUES
     ('E3001', 'Birth', 'Geburt Karl', '1900-01-01', $p1),
     ('E3002', 'Death', 'Tod Karl', '1970-01-01', $p1),
     ('E3003', 'Marriage', 'Heirat', '1925-05-05', $p2),
     ('E3004', 'Birth', 'Geburt Lena', '2000-01-01', $p1),
     ('E3005', 'Census', 'Volkszählung', '1910-01-01', $p3),
     ('E3006', 'Residence', 'Wohnsitz ohne Datum', NULL, $p2),
     ('E3007', 'Birth', 'Ort ohne Koordinaten', '1950-01-01', $p5)"
);
$ev = [];
foreach ($pdo->query('SELECT gramps_id, id FROM events') as $r) {
    $ev[$r['gramps_id']] = (int)$r['id'];
}
$pdo->exec("INSERT INTO event_participants (event_id, person_id, role) VALUES
    ({$ev['E3001']}, $karl, 'Primary'),
    ({$ev['E3002']}, $karl, 'Primary'),
    ({$ev['E3003']}, $karl, 'Primary'),
    ({$ev['E3003']}, $anna, 'Primary'),
    ({$ev['E3004']}, $lena, 'Primary'),
    ({$ev['E3005']}, $anna, 'Primary'),
    ({$ev['E3006']}, $karl, 'Primary'),
    ({$ev['E3007']}, $karl, 'Primary')");

$pdo->prepare("INSERT INTO users (username, password_hash, display_name, role, must_change_password) VALUES (?, ?, 'Viewer', 'viewer', 0)")
    ->execute(['m_viewer', password_hash('TestPass!2345', PASSWORD_DEFAULT)]);
$viewerId = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO users (username, password_hash, display_name, role, must_change_password) VALUES (?, ?, 'Guest', 'guest', 0)")
    ->execute(['m_guest', password_hash('TestPass!2345', PASSWORD_DEFAULT)]);
$guestId = (int)$pdo->lastInsertId();

echo "== Verfuegbare Filter und Daten (Viewer) ==\n";
$_SESSION['user_id'] = $viewerId;
$avail = map_available_filters($pdo);
$etValues = array_column($avail['event_types'], 'value');
test_ok('Verfuegbare Ereignistypen mit Koordinaten', $etValues === ['Birth', 'Census', 'Death', 'Marriage', 'Residence']);
test_ok('Verfuegbare Ortstypen', $avail['place_types'] === ['City', 'Village']);
test_ok('Jahresbereich der Ereignisse', $avail['year_min'] === 1900 && $avail['year_max'] === 2000);
test_ok('Zaehler in den Filtern', $avail['place_count'] === 4 && $avail['event_count'] === 6);

$data = map_build_data($pdo, map_filters_from_request([]));
test_ok('Alle gueltigen Orte als Marker', $data['counts']['places'] === 3);
test_ok('Alle Ereignisse mit gueltigen Koordinaten', $data['counts']['events'] === 6);
$byGid = [];
foreach ($data['places'] as $pl) { $byGid[$pl['gramps_id']] = $pl; }
test_ok('Ortsmarker enthaelt Link und Ereigniszahl',
    isset($byGid['P2001'], $byGid['P2002'], $byGid['P2003'])
    && $byGid['P2001']['url'] === 'place.php?id=' . $p1
    && $byGid['P2001']['event_count'] === 3
    && $byGid['P2002']['event_count'] === 2
    && $byGid['P2003']['event_count'] === 1
    && abs($byGid['P2001']['lat'] - 52.52) < 0.0001);
$evByGid = [];
foreach ($data['events'] as $e) { $evByGid[$e['gramps_id']] = $e; }
test_ok('Ereignismarker enthaelt Typ, Datum, Ort und Links',
    isset($evByGid['E3001'])
    && $evByGid['E3001']['type_label'] !== ''
    && $evByGid['E3001']['date'] !== ''
    && $evByGid['E3001']['place_name'] === 'Berlin'
    && $evByGid['E3001']['url'] === 'event.php?id=' . $ev['E3001']
    && $evByGid['E3001']['place_url'] === 'place.php?id=' . $p1);
test_ok('Ereignismarker enthaelt Personenlink',
    count($evByGid['E3001']['persons']) === 1
    && $evByGid['E3001']['persons'][0]['name'] === 'Karl Alt'
    && $evByGid['E3001']['persons'][0]['url'] === 'person.php?id=' . $karl);
test_ok('Ereignis ohne Datum bleibt ohne Jahresfilter sichtbar',
    isset($evByGid['E3006']) && $evByGid['E3006']['date'] === '');

echo "== Filter ==\n";
$f = map_filters_from_request(['year_from' => 1900, 'year_to' => 1930]);
$d1 = map_build_data($pdo, $f);
$g1 = array_column($d1['events'], 'gramps_id');
sort($g1);
test_ok('Zeitraumfilter 1900-1930', $g1 === ['E3001', 'E3003', 'E3005'], implode(',', $g1));
test_ok('Orte werden auf passende Ereignisorte begrenzt', $d1['counts']['places'] === 3);
$f = map_filters_from_request(['event_type' => 'Marriage']);
$d2 = map_build_data($pdo, $f);
test_ok('Ereignistyp-Filter', $d2['counts']['events'] === 1 && $d2['events'][0]['gramps_id'] === 'E3003'
    && $d2['counts']['places'] === 1 && $d2['places'][0]['gramps_id'] === 'P2002');
$f = map_filters_from_request(['place_type' => 'Village']);
$d3 = map_build_data($pdo, $f);
test_ok('Ortstyp-Filter', $d3['counts']['events'] === 1 && $d3['events'][0]['gramps_id'] === 'E3005'
    && $d3['counts']['places'] === 1 && $d3['places'][0]['gramps_id'] === 'P2003');
$f = map_filters_from_request(['year_from' => 1900, 'year_to' => 1970, 'event_type' => 'Death']);
$d4 = map_build_data($pdo, $f);
test_ok('Kombinierter Zeitraum-/Typ-Filter', $d4['counts']['events'] === 1
    && $d4['events'][0]['gramps_id'] === 'E3002' && $d4['counts']['places'] === 1);
$f = map_filters_from_request(['year_from' => 1950, 'year_to' => 1960]);
$d5 = map_build_data($pdo, $f);
test_ok('Zeitraum ohne Treffer', $d5['counts']['events'] === 0 && $d5['counts']['places'] === 0);
$json = json_encode($data, JSON_UNESCAPED_UNICODE);
test_ok('Marker-Daten sind gueltiges JSON', is_string($json) && json_decode($json, true) !== null);

echo "== DSGVO fuer Gaeste ==\n";
$_SESSION['user_id'] = $guestId;
$availG = map_available_filters($pdo);
test_ok('Gast: Ereignis mit lebender Person nicht gezaehlt', $availG['event_count'] === 5);
$dg = map_build_data($pdo, map_filters_from_request([]));
test_ok('Gast: Ereignis einer lebenden Person ausgeblendet', $dg['counts']['events'] === 5);
$gg = array_column($dg['events'], 'gramps_id');
test_ok('Gast: lebendes Ereignis E3004 fehlt', !in_array('E3004', $gg, true) && in_array('E3001', $gg, true));
$p1Guest = null;
foreach ($dg['places'] as $pl) { if ($pl['gramps_id'] === 'P2001') { $p1Guest = $pl; } }
test_ok('Gast: Ortszaehler beruecksichtigt ausgeblendetes Ereignis', $p1Guest !== null && $p1Guest['event_count'] === 2);
$df = map_build_data($pdo, map_filters_from_request(['event_type' => 'Birth']));
test_ok('Gast: Filter Birth zeigt nur verstorbenes Ereignis', $df['counts']['events'] === 1
    && $df['events'][0]['gramps_id'] === 'E3001');

echo "== Seiten, Assets und CSP ==\n";
$root = dirname(__DIR__);
$mapPhp = (string)file_get_contents($root . '/map.php');
$dataPhp = (string)file_get_contents($root . '/map_data.php');
$mapJs = (string)file_get_contents($root . '/assets/js/map.js');
test_ok('map.php bindet Leaflet/MarkerCluster/Map-JS lokal ein',
    str_contains($mapPhp, 'assets/vendor/leaflet/leaflet.js')
    && str_contains($mapPhp, 'assets/vendor/leaflet/leaflet.markercluster.js')
    && str_contains($mapPhp, 'assets/js/map.js')
    && str_contains($mapPhp, 'assets/vendor/leaflet/leaflet.css'));
test_ok('map.php enthaelt Filter und Kartencontainer',
    str_contains($mapPhp, 'name="year_from"') && str_contains($mapPhp, 'name="year_to"')
    && str_contains($mapPhp, 'name="event_type"') && str_contains($mapPhp, 'name="place_type"')
    && str_contains($mapPhp, 'id="map"') && str_contains($mapPhp, 'data-map-url="map_data.php"'));
test_ok('map.php/map_data.php sind login- und freigabefaehig',
    str_contains($mapPhp, 'require_login()') && str_contains($dataPhp, 'require_login()'));
test_ok('map.js nutzt MarkerCluster und OSM-Tiles',
    str_contains($mapJs, 'markerClusterGroup') && str_contains($mapJs, 'tile.openstreetmap.org')
    && str_contains($mapJs, 'bindPopup'));
$funcPhp = (string)file_get_contents($root . '/includes/functions.php');
test_ok('CSP erlaubt OpenStreetMap-Tiles',
    str_contains($funcPhp, "img-src 'self' data: blob: https://tile.openstreetmap.org"));
$header = (string)file_get_contents($root . '/includes/header.php');
test_ok('Navigation enthaelt Kartenlink', str_contains($header, "['map.php'") && str_contains($header, "L('nav.map')"));
$_SERVER['SCRIPT_NAME'] = '/grampsweb-php/map.php';
test_ok('Lese-Link darf Karte oeffnen', share_script_allowed());
$_SERVER['SCRIPT_NAME'] = '/grampsweb-php/map_data.php';
test_ok('Lese-Link darf Kartendaten laden', share_script_allowed());
foreach (['leaflet.js', 'leaflet.css', 'leaflet.markercluster.js', 'MarkerCluster.css', 'MarkerCluster.Default.css'] as $asset) {
    test_ok('Vendor-Asset vorhanden: ' . $asset, is_file($root . '/assets/vendor/leaflet/' . $asset)
        && filesize($root . '/assets/vendor/leaflet/' . $asset) > 100);
}
$css = (string)file_get_contents($root . '/assets/css/style.css');
test_ok('CSS fuer Karte/Marker vorhanden', str_contains($css, '.gw-map {') && str_contains($css, '.map-marker-pin'));

test_finish();
