<?php
/**
 * Automatisierter Test fuer Medien-Galerie, Thumbnails und Drag-&-Drop (isoliert, PHP 7.4+):
 * - media_url mit/ohne thumb=1, Thumbnail-Erzeugung via GD/Imagick oder Fallback
 * - Thumbnail-Loeschung/Aufraeumen
 * - dt_object_media (Person, object_objrefs, Zitat) inkl. DSGVO-Filter
 * - dt_media_gallery / dt_media_gallery_section / dt_upload_dropzone
 * - Lightbox-/Dropzone-Markup in Footer/JS/Templates
 *
 * Aufruf: php test/media_gallery_test.php
 * (Mit "php -d extension=gd test/media_gallery_test.php" wird der GD-Pfad getestet.)
 */
declare(strict_types=1);

require __DIR__ . '/test_lib.php';

$dbName = test_temp_db_name('grampsweb_gallery_test');
$mediaDir = test_temp_dir('grampsweb_gallery_media');
putenv('GRAMPS_TEST_DB_NAME=' . $dbName);
putenv('GRAMPS_TEST_MEDIA_DIR=' . $mediaDir);

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/detail_helpers.php';

start_session();
$pdo = test_create_temp_db($dbName);
test_load_schema($pdo);

echo "== URLs und Bilddateien ==\n";
test_ok('media_url ohne Thumbnail', media_url('Bild Ö.png') === 'media_file.php?name=' . rawurlencode('Bild Ö.png'));
test_ok('media_url mit thumb=1',
    media_url('Bild Ö.png', true) === 'media_file.php?name=' . rawurlencode('Bild Ö.png') . '&thumb=1');

echo "== Webserver-Offload (X-Sendfile / X-Accel-Redirect) ==\n";
$offFile = $mediaDir . '/offload test ü.png';
file_put_contents($offFile, 'x');
$offBase = media_dir();
$offExpect = (string)realpath($offFile);
test_ok('Offload-Modus ohne Konfiguration deaktiviert', media_offload_mode() === ''
    && media_offload_header($offFile) === null);
test_ok('X-Sendfile liefert absoluten Dateipfad',
    media_offload_target($offFile, 'x-sendfile', '', $offBase) === $offExpect);
test_ok('X-Accel-Redirect liefert URI mit Praefix und URL-Kodierung',
    media_offload_target($offFile, 'x-accel-redirect', '/_media/', $offBase)
        === '/_media/' . rawurlencode('offload test ü.png'));
test_ok('X-Accel-Redirect ohne Praefix faellt auf PHP zurueck',
    media_offload_target($offFile, 'x-accel-redirect', '', $offBase) === null);
test_ok('Unbekannter Modus faellt auf PHP zurueck',
    media_offload_target($offFile, 'php', '', $offBase) === null);
$outside = sys_get_temp_dir() . '/gramps_offload_outside_' . getmypid() . '.txt';
file_put_contents($outside, 'x');
test_ok('Offload lehnt Dateien ausserhalb des Medienordners ab',
    media_offload_target($outside, 'x-sendfile', '', $offBase) === null);
@unlink($outside);
@unlink($offFile);
$mediaFileSrc = (string)file_get_contents(__DIR__ . '/../media_file.php');
test_ok('media_file nutzt Offload nur bei GET 200 und gibt Session frei',
    str_contains($mediaFileSrc, "\$method === 'GET' && \$status === 200")
    && str_contains($mediaFileSrc, 'media_offload_header($path)')
    && str_contains($mediaFileSrc, 'session_write_close()')
    && str_contains($mediaFileSrc, "header_remove('Content-Length')"));

$src = $mediaDir . '/gross.png';
if (function_exists('imagecreatetruecolor')) {
    $im = imagecreatetruecolor(800, 400);
    $bg = imagecolorallocate($im, 40, 120, 200);
    imagefilledrectangle($im, 0, 0, 799, 399, $bg);
    imagepng($im, $src);
    if (PHP_VERSION_ID < 80000) {
        imagedestroy($im);
    }
} else {
    // 1x1-PNG als gueltige Bilddatei fuer den Fallback-Test
    file_put_contents($src, (string)base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAFgwJ/lWQ8WQAAAABJRU5ErkJggg=='));
}
test_ok('Testbild angelegt', is_file($src));

echo "== Thumbnails ==\n";
if (media_thumb_supported() && function_exists('imagecreatetruecolor')) {
    $tf = media_thumb_file('gross.png');
    test_ok('Thumbnail wird erzeugt', $tf !== null && $tf['thumb'] === true && is_file($tf['path']));
    $info = $tf ? @getimagesize($tf['path']) : false;
    test_ok('Thumbnail passt in max. 480 px', is_array($info) && $info[0] > 0 && $info[1] > 0
        && $info[0] <= 480 && $info[1] <= 480, is_array($info) ? ($info[0] . 'x' . $info[1]) : 'kein Bild');
    $tp = media_thumb_path('gross.png');
    test_ok('Thumbnail liegt im geschuetzten .thumbs-Ordner',
        $tp !== null && basename(dirname((string)$tp['thumb'])) === '.thumbs' && is_file((string)$tp['thumb']));
    test_ok('Unreferenzierte Datei samt Thumbnail geloescht',
        media_delete_file_if_unreferenced($pdo, 'gross.png')
        && !is_file($src) && $tp !== null && !is_file((string)$tp['thumb']));
} else {
    $tf = media_thumb_file('gross.png');
    test_ok('Fallback auf Original ohne GD/Imagick',
        $tf !== null && $tf['thumb'] === false && $tf['path'] === media_path('gross.png'));
    test_ok('Unreferenzierte Originaldatei geloescht',
        media_delete_file_if_unreferenced($pdo, 'gross.png') && !is_file($src));
}

file_put_contents($mediaDir . '/doc.pdf', "%PDF-1.4\n%%EOF\n");
$pdf = media_thumb_file('doc.pdf');
test_ok('Nicht-Bild liefert Originaldatei', $pdf !== null && $pdf['thumb'] === false
    && $pdf['path'] === media_path('doc.pdf'));
unlink($mediaDir . '/doc.pdf');

@mkdir($mediaDir . '/.thumbs', 0775, true);
file_put_contents($mediaDir . '/.thumbs/stray.jpg', 'alt');
media_cleanup_thumbs($pdo, $mediaDir);
test_ok('Veraltete Thumbnail-Cache-Dateien werden entfernt', !is_file($mediaDir . '/.thumbs/stray.jpg'));

echo "== Testdaten fuer Galerie ==\n";
$pdo->exec(
    "INSERT INTO people (gramps_id, given_name, surname, birth_date, death_date) VALUES
     ('I2001', 'Karl', 'Alt', '1900-01-01', '1970-01-01'),
     ('I2002', 'Lena', 'Lebend', '2000-01-01', NULL)"
);
$deadId = (int)$pdo->query("SELECT id FROM people WHERE gramps_id = 'I2001'")->fetchColumn();
$liveId = (int)$pdo->query("SELECT id FROM people WHERE gramps_id = 'I2002'")->fetchColumn();
$pdo->exec("INSERT INTO events (gramps_id, event_type, description) VALUES ('E2001', 'Birth', 'Geburt')");
$eventId = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO citations (gramps_id, page, text) VALUES ('C2001', '1', 'Zitat')");
$citId = (int)$pdo->lastInsertId();

// 1x1-PNG-Dateien fuer die Galerie
$png = (string)base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAFgwJ/lWQ8WQAAAABJRU5ErkJggg==');
file_put_contents($mediaDir . '/pic_dead.png', $png);
file_put_contents($mediaDir . '/pic_live.png', $png);
$pdo->exec("INSERT INTO media (gramps_id, title, description, file_name, mime_type, person_id) VALUES ('O2001', 'Bild Karl', 'Desc', 'pic_dead.png', 'image/png', $deadId)");
$mDead = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO media (gramps_id, title, description, file_name, mime_type, person_id) VALUES ('O2002', 'Bild Lena', '', 'pic_live.png', 'image/png', $liveId)");
$mLive = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO media (gramps_id, title, file_name, mime_type, person_id) VALUES ('O2003', 'Ereignisbild', 'pic_dead.png', 'image/png', NULL)");
$mEvent = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO media (gramps_id, title, file_name, mime_type, person_id) VALUES ('O2004', 'Zitatbild', 'pic_live.png', 'image/png', NULL)");
$mCit = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO object_objrefs (obj_type, obj_id, media_id, ord, priv) VALUES ('event', $eventId, $mEvent, 0, 0)");
$pdo->exec("UPDATE citations SET media_id = $mCit WHERE id = $citId");

$pdo->prepare("INSERT INTO users (username, password_hash, display_name, role, must_change_password) VALUES (?, ?, ?, ?, 0)")
    ->execute(['g_viewer', password_hash('TestPass!2345', PASSWORD_DEFAULT), 'Viewer', 'viewer']);
$viewerId = (int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO users (username, password_hash, display_name, role, must_change_password) VALUES (?, ?, ?, ?, 0)")
    ->execute(['g_guest', password_hash('TestPass!2345', PASSWORD_DEFAULT), 'Guest', 'guest']);
$guestId = (int)$pdo->lastInsertId();

echo "== Objekt-Medien und DSGVO ==\n";
$_SESSION['user_id'] = $viewerId;
$personMedia = dt_object_media($pdo, 'person', $deadId, $deadId);
test_ok('Viewer: Personenmedien geladen', count($personMedia) === 1 && (int)$personMedia[0]['id'] === $mDead);
$eventMedia = dt_object_media($pdo, 'event', $eventId);
test_ok('Viewer: Medien per object_objrefs geladen', count($eventMedia) === 1 && (int)$eventMedia[0]['id'] === $mEvent);
$citMedia = dt_object_media($pdo, 'citation', $citId);
test_ok('Viewer: Medien per citations.media_id geladen', count($citMedia) === 1 && (int)$citMedia[0]['id'] === $mCit);
$noMedia = dt_object_media($pdo, 'place', 999999);
test_ok('Leere Medienliste ohne Treffer', $noMedia === []);

$_SESSION['user_id'] = $guestId;
$guestPerson = dt_object_media($pdo, 'person', $liveId, $liveId);
test_ok('Gast: Medium einer lebenden Person ausgeblendet', $guestPerson === []);
$guestDead = dt_object_media($pdo, 'person', $deadId, $deadId);
test_ok('Gast: Medium einer verstorbenen Person sichtbar', count($guestDead) === 1);
$guestEvent = dt_object_media($pdo, 'event', $eventId);
test_ok('Gast: Ereignismedium ohne Personenbezug sichtbar', count($guestEvent) === 1);
// Zitat-Medium ist mit keiner Person verknuepft (nur Datei) -> sichtbar
$guestCit = dt_object_media($pdo, 'citation', $citId);
test_ok('Gast: Zitatmedium ohne Lebendbezug sichtbar', count($guestCit) === 1);

echo "== Galerie-Markup ==\n";
$_SESSION['user_id'] = $viewerId;
$mediaRow = test_row($pdo, 'SELECT * FROM media WHERE id = ?', [$mDead]);
$html = dt_media_gallery([$mediaRow], 'test-galerie', true);
test_ok('Galerie enthaelt Lightbox-Attribute',
    str_contains($html, 'data-lightbox="media"') && str_contains($html, 'data-gallery="test-galerie"')
    && str_contains($html, 'data-full="media_file.php?name=pic_dead.png"'));
test_ok('Galerie nutzt Thumbnail-URL',
    str_contains($html, 'src="media_file.php?name=pic_dead.png&amp;thumb=1"'));
test_ok('Galerie-Thumbnails laden lazy mit festen Maßen',
    str_contains($html, 'loading="lazy"') && str_contains($html, 'decoding="async"')
    && str_contains($html, 'width="240"') && str_contains($html, 'height="180"'));
test_ok('Galerie zeigt Titel/Beschreibung und Loeschformular',
    str_contains($html, 'Bild Karl') && str_contains($html, 'Desc')
    && str_contains($html, 'item_action" value="delete"'));

$pdfRow = ['id' => 999, 'gramps_id' => 'O9999', 'title' => 'Dokument', 'description' => '',
    'file_name' => 'missing.pdf', 'mime_type' => 'application/pdf'];
$fileHtml = dt_media_gallery([$pdfRow], 'test-datei');
test_ok('Nicht-Bild/fehlende Datei erscheint als Datei-Karte', str_contains($fileHtml, 'media-gallery-file')
    && str_contains($fileHtml, 'Dokument') && !str_contains($fileHtml, 'data-lightbox'));

$sectionEvent = dt_media_gallery_section($pdo, 'event', $eventId);
test_ok('Galerie-Karte fuer Detailseite mit objrefs', str_contains($sectionEvent, 'media-gallery-section')
    && str_contains($sectionEvent, 'Ereignisbild'));
test_ok('Galerie-Karte leer bei fehlenden Medien', dt_media_gallery_section($pdo, 'place', 999999) === '');

echo "== Drag-&-Drop und Templates ==\n";
$dz = dt_upload_dropzone('media_file');
test_ok('Dropzone-Markup vorhanden', str_contains($dz, 'data-dropzone')
    && str_contains($dz, 'type="file"') && str_contains($dz, 'name="media_file"')
    && str_contains($dz, 'accept=".jpg') && str_contains($dz, 'data-dropzone-name'));

$root = dirname(__DIR__);
$footer = (string)file_get_contents($root . '/includes/footer.php');
test_ok('Lightbox-Dialog im Footer', str_contains($footer, 'id="media-lightbox"')
    && str_contains($footer, 'assets/js/media.js'));
$js = (string)file_get_contents($root . '/assets/js/media.js');
test_ok('Media-JS behandelt Lightbox und Dropzone',
    str_contains($js, 'data-lightbox') && str_contains($js, 'data-dropzone'));
$person = (string)file_get_contents($root . '/person.php');
$media = (string)file_get_contents($root . '/media.php');
test_ok('Personenseite nutzt Galerie + Dropzone',
    str_contains($person, 'dt_media_gallery(') && str_contains($person, 'dt_upload_dropzone('));
test_ok('Medienseite nutzt Galerie + Dropzone',
    str_contains($media, 'dt_media_gallery(') && str_contains($media, 'dt_upload_dropzone(')
    && str_contains($media, 'mediaThumbUrl'));
foreach (['family.php' => "'family'", 'event.php' => "'event'", 'place.php' => "'place'",
          'source.php' => "'source'", 'citation.php' => "'citation'",
          'repository.php' => "'repository'", 'note.php' => "'note'"] as $file => $type) {
    $srcTpl = (string)file_get_contents($root . '/' . $file);
    test_ok("$file bindet Galerie-Karte ein", str_contains($srcTpl, "dt_media_gallery_section(db(), $type"));
}
$css = (string)file_get_contents($root . '/assets/css/style.css');
test_ok('CSS fuer Galerie/Lightbox/Dropzone vorhanden',
    str_contains($css, '.media-gallery {') && str_contains($css, '.media-lightbox {')
    && str_contains($css, '.media-dropzone {'));

test_finish();
