<?php
/**
 * WebSync-API End-to-End-Test.
 *
 * Laeuft gegen die unter Apache eingebaute Kopie:
 *     http://localhost/grampsweb-php/api/
 * und prueft nach jedem Schritt sowohl die HTTP-Antworten als auch
 * den Datenbankzustand. Testobjekte bekommen gramps_ids mit dem
 * Praefix "TST-" und werden am Ende vollstaendig entfernt.
 *
 * Aufruf:  C:\xampp\php\php.exe test\websync_test.php
 */

declare(strict_types=1);

error_reporting(E_ALL);
require __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/functions.php'; // Polyfills fuer PHP 7.4 (str_contains usw.)

// Basis-URL konfigurierbar (CI: PHP-Built-in-Server, lokal: Apache/XAMPP)
$testBase = getenv('GRAMPS_TEST_BASE');
if ($testBase === false || trim((string)$testBase) === '') {
    $testBase = 'http://localhost/grampsweb-php/';
}
define('BASE', rtrim((string)$testBase, '/') . '/api/');
define('TESTUSER', 'ws_test');
define('TESTPASS', 'ws_test_pass');
define('GUESTUSER', 'ws_test_guest');
define('VIEWERUSER', 'ws_test_viewer');

$pass = 0;
$fail = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "  OK    $name\n";
    } else {
        $fail++;
        echo "  FAIL  $name" . ($detail !== '' ? "  [$detail]" : '') . "\n";
    }
}

/** HTTP-Request mit JSON-Body */
function http(string $method, string $url, ?array $body = null, array $headers = []): array
{
    $ch = curl_init($url);
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method];
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE);
        $headers[] = 'Content-Type: application/json';
    }
    if ($headers !== []) {
        $opts[CURLOPT_HTTPHEADER] = $headers;
    }
    curl_setopt_array($ch, $opts);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err  = curl_error($ch);
    if (PHP_VERSION_ID < 80000) {
        curl_close($ch);
    }
    return [
        'code' => $code,
        'body' => $resp === false ? $err : (string)$resp,
        'json' => json_decode((string)$resp, true),
    ];
}

/** HTTP-Request mit rohem Binär-Body (PUT) */
function http_raw(string $method, string $url, string $bytes, array $headers = []): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_POSTFIELDS     => $bytes,
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if (PHP_VERSION_ID < 80000) {
        curl_close($ch);
    }
    return ['code' => $code, 'body' => $resp === false ? '' : (string)$resp];
}

function auth(string $token): array
{
    return ['Authorization: Bearer ' . $token];
}

$pdo = new PDO(
    'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET,
    DB_USER,
    DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

/* --- Vorreinigung: Verwaiste aus Altdaten bereinigen ------------------- */
// Fruehere App-/Test-Laeufe haben mit deaktivierten FK-Checks geloescht
// und Verwaiste in Verknuepfungstabellen hinterlassen (z. B. eine
// family_children-Zeile einer geloeschten Familie). Diese wuerden den
// abschliessenden Verwaist-Check faelschlich schlagen lassen, daher
// jetzt herausraeumen.
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
$repairs = [
    'DELETE FROM family_children WHERE family_id NOT IN (SELECT id FROM families) OR child_id NOT IN (SELECT id FROM people)',
    'DELETE FROM event_participants WHERE event_id NOT IN (SELECT id FROM events) OR person_id NOT IN (SELECT id FROM people)',
    'DELETE FROM person_names WHERE person_id NOT IN (SELECT id FROM people)',
    'DELETE FROM person_citations WHERE person_id NOT IN (SELECT id FROM people) OR citation_id NOT IN (SELECT id FROM citations)',
    'DELETE FROM event_citations WHERE event_id NOT IN (SELECT id FROM events) OR citation_id NOT IN (SELECT id FROM citations)',
    'DELETE FROM person_associations WHERE person_id NOT IN (SELECT id FROM people) OR other_id NOT IN (SELECT id FROM people)',
    'DELETE FROM place_alt_names WHERE place_id NOT IN (SELECT id FROM places)',
    'DELETE FROM tag_links WHERE tag_id NOT IN (SELECT id FROM tags)',
    'DELETE FROM note_links WHERE note_id NOT IN (SELECT id FROM notes)',
];
$repaired = 0;
foreach ($repairs as $sql) {
    $repaired += $pdo->exec($sql);
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
if ($repaired > 0) {
    echo "Hinweis: $repaired Verwaiste aus Altdaten bereinigt.\n";
}

$uploadedFiles = [];   // zum Aufraeumen
$token = '';
$guestToken = '';
$viewerToken = '';
$syncAccess = '';

function q(PDO $pdo, string $sql, array $args = [])
{
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return $st->fetch();
}

function all(PDO $pdo, string $sql, array $args = []): array
{
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return $st->fetchAll();
}

/* ================================================================ Setup */

echo "== Setup ==\n";
$pdo->prepare(
    'INSERT INTO users (username, password_hash, display_name, role)
     VALUES (?, ?, ?, ?)
     ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash), role = VALUES(role)'
)->execute([TESTUSER, password_hash(TESTPASS, PASSWORD_DEFAULT), 'WebSync Test', 'admin']);
$pdo->prepare(
    'INSERT INTO users (username, password_hash, display_name, role)
     VALUES (?, ?, ?, ?)
     ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash), role = VALUES(role)'
)->execute([GUESTUSER, password_hash(TESTPASS, PASSWORD_DEFAULT), 'WebSync Gast', 'guest']);
$pdo->prepare(
    'INSERT INTO users (username, password_hash, display_name, role)
     VALUES (?, ?, ?, ?)
     ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash), role = VALUES(role)'
)->execute([VIEWERUSER, password_hash(TESTPASS, PASSWORD_DEFAULT), 'WebSync Viewer', 'viewer']);
echo "  Testbenutzer angelegt.\n";

/* ================================================================ 1) Token */

echo "== 1) Token-Auth ==\n";
$r = http('POST', BASE . 'token', ['username' => TESTUSER, 'password' => 'falsch']);
check('falsches Passwort -> 401', $r['code'] === 401, "Code {$r['code']}");

$r = http('POST', BASE . 'token', ['username' => TESTUSER, 'password' => TESTPASS]);
check('gültige Zugangsdaten -> 200', $r['code'] === 200, "Code {$r['code']} body={$r['body']}");
$token = (string)($r['json']['access_token'] ?? '');
check('access_token vorhanden', $token !== '');

$r = http('POST', BASE . 'token', ['username' => GUESTUSER, 'password' => TESTPASS]);
check('Gast-Login im WebSync-API verweigert -> 403', $r['code'] === 403, "Code {$r['code']}");
$guestToken = '';
$r = http('POST', BASE . 'token', ['username' => VIEWERUSER, 'password' => TESTPASS]);
$viewerToken = (string)($r['json']['access_token'] ?? '');
check('Viewer-Token erhalten (nur lesen)', $r['code'] === 200 && $viewerToken !== '', "Code {$r['code']}");

/* JWT-Struktur: das Plugin (Gramps 6.0) dekodiert exp und permissions */
$jparts = explode('.', $token);
check('Token ist ein JWT (3 Teile)', count($jparts) === 3, 'Teile: ' . count($jparts));
$jpayload = is_array($jparts) && count($jparts) === 3
    ? json_decode(base64_decode(strtr($jparts[1], '-_', '+/')), true) : [];
check('JWT-Payload: exp in der Zukunft', ($jpayload['exp'] ?? 0) > time());
check('JWT-Payload: permissions mit ViewPrivate',
    in_array('ViewPrivate', (array)($jpayload['permissions'] ?? []), true));
$vparts = explode('.', $viewerToken);
$vp = count($vparts) === 3
    ? json_decode(base64_decode(strtr($vparts[1], '-_', '+/')), true) : [];
check('Viewer-JWT: nur ViewPrivate', (array)($vp['permissions'] ?? []) === ['ViewPrivate']);

$r = http('GET', BASE . 'metadata');
check('metadata ohne Token -> 401', $r['code'] === 401, "Code {$r['code']}");

$r = http('GET', BASE . 'metadata', null, auth($token));
check('metadata mit Token -> 200', $r['code'] === 200);
check('metadata locale.lang = de', ($r['json']['locale']['lang'] ?? '') === 'de');
/* Neue Plugin-Anforderungen (Gramps 6.0): API-Major 3, Task-Queue, Baumname */
check('metadata gramps_webapi.version = 3.x',
    str_starts_with((string)($r['json']['gramps_webapi']['version'] ?? ''), '3'),
    (string)($r['json']['gramps_webapi']['version'] ?? ''));
check('metadata server.task_queue = true',
    ($r['json']['server']['task_queue'] ?? null) === true);
check('metadata database.name vorhanden',
    (string)($r['json']['database']['name'] ?? '') !== '');

$r = http('GET', BASE . 'gibtsnicht', null, auth($token));
check('unbekannter Endpunkt -> 404', $r['code'] === 404);

$r = http('GET', BASE . 'metadata?jwt=' . $token);
check('metadata per ?jwt= -> 200', $r['code'] === 200, "Code {$r['code']}");

/* ================================================================ 2) Hinzufuegen */

echo "== 2) Transaktionen: Hinzufuegen ==\n";
$change = (string)time();

$tagT1 = ['gramps_id' => 'TST-T1', 'handle' => '_TST-T1', 'change' => $change,
          'name' => 'Testtag', 'color' => 0xFF0000];
$noteN1 = ['gramps_id' => 'TST-N1', 'handle' => '_TST-N1', 'change' => $change,
           'type' => '', 'text' => 'Eine Testnotiz'];
$placeP1 = ['gramps_id' => 'TST-P1', 'handle' => '_TST-P1', 'change' => $change,
            'title' => 'Berlin', 'place_type' => 'City',
            'alt_names' => [['value' => 'Berlyn', 'lang' => 'en']],
            'lat' => 52.52, 'long' => 13.405,
            'placeref_list' => [], 'note_list' => [], 'urls' => [], 'tag_list' => []];
$eventE1 = ['gramps_id' => 'TST-E1', 'handle' => '_TST-E1', 'change' => $change,
            'type' => 'Birth', 'description' => 'Geburt in Berlin',
            'date' => ['text' => '12. Mai 1865', 'dateval' => [12, 5, 1865, 1865, 0, 0, 0, 0],
                       'quality' => 0, 'modifier' => 0],
            'place' => '_TST-P1',
            'citation_list' => [], 'note_list' => [], 'attribute_list' => [], 'tag_list' => []];
$eventE2 = ['gramps_id' => 'TST-E2', 'handle' => '_TST-E2', 'change' => $change,
            'type' => 'Marriage', 'description' => '',
            'date' => ['text' => '1890', 'dateval' => [0, 0, 1890, 1890, 0, 0, 0, 0],
                       'quality' => 0, 'modifier' => 0],
            'place' => '', 'citation_list' => [], 'note_list' => [],
            'attribute_list' => [], 'tag_list' => []];
$personI1 = ['gramps_id' => 'TST-I1', 'handle' => '_TST-I1', 'change' => $change,
             'gender' => 1,
             'primary_name' => ['first_name' => 'Max', 'surname' => 'Mustermann',
                                'type' => 'Birth Name'],
             'alternate_names' => [],
             'event_ref_list' => [['ref' => '_TST-E1', 'role' => 'Primary']],
             'family_list' => [], 'parent_family_list' => [],
             'person_ref_list' => [['ref' => '_TST-I2', 'rel' => 'Witness']],
             'citation_list' => [], 'media_list' => [],
             'note_list' => ['_TST-N1'],
             'attribute_list' => [['type' => 'Occupation', 'value' => 'Schlosser']],
             'urls' => [['href' => 'https://example.org/max', 'description' => 'Profil']],
             'tag_list' => ['_TST-T1'], 'privacy' => 0];
$personI2 = ['gramps_id' => 'TST-I2', 'handle' => '_TST-I2', 'change' => $change,
             'gender' => 0,
             'primary_name' => ['first_name' => 'Erika', 'surname' => 'Muster',
                                'type' => 'Birth Name'],
             'alternate_names' => [], 'event_ref_list' => [], 'family_list' => [],
             'parent_family_list' => [], 'person_ref_list' => [], 'citation_list' => [],
             'media_list' => [], 'note_list' => [], 'attribute_list' => [],
             'urls' => [], 'tag_list' => [], 'privacy' => 0];
// Dritte Person: wird im Update-Batch als zusaetzliches Kind von F1
// ergaenzt. I2 kann dafuer nicht gewaehlt werden, weil I2 schon Vater
// von F1 ist und der Importer solche Widersprueche (Kind = Elternteil)
// bereinigt.
$personI3 = ['gramps_id' => 'TST-I3', 'handle' => '_TST-I3', 'change' => $change,
             'gender' => 2,
             'primary_name' => ['first_name' => 'Clara', 'surname' => 'Beispiel',
                                'type' => 'Birth Name'],
             'alternate_names' => [], 'event_ref_list' => [], 'family_list' => [],
             'parent_family_list' => [], 'person_ref_list' => [], 'citation_list' => [],
             'media_list' => [], 'note_list' => [], 'attribute_list' => [],
             'urls' => [], 'tag_list' => [], 'privacy' => 0];
$familyF1 = ['gramps_id' => 'TST-F1', 'handle' => '_TST-F1', 'change' => $change,
             'event_ref_list' => [['ref' => '_TST-E2']],
             'father_handle' => '_TST-I2', 'mother_handle' => '',
             'child_ref_list' => ['_TST-I1'],
             'note_list' => [], 'attribute_list' => [], 'urls' => [], 'tag_list' => []];

$items = [
    ['type' => 'add', '_class' => 'Tag', 'handle' => '_TST-T1', 'old' => null, 'new' => $tagT1],
    ['type' => 'add', '_class' => 'Note', 'handle' => '_TST-N1', 'old' => null, 'new' => $noteN1],
    ['type' => 'add', '_class' => 'Place', 'handle' => '_TST-P1', 'old' => null, 'new' => $placeP1],
    ['type' => 'add', '_class' => 'Event', 'handle' => '_TST-E1', 'old' => null, 'new' => $eventE1],
    ['type' => 'add', '_class' => 'Event', 'handle' => '_TST-E2', 'old' => null, 'new' => $eventE2],
    ['type' => 'add', '_class' => 'Person', 'handle' => '_TST-I1', 'old' => null, 'new' => $personI1],
    ['type' => 'add', '_class' => 'Person', 'handle' => '_TST-I2', 'old' => null, 'new' => $personI2],
    ['type' => 'add', '_class' => 'Person', 'handle' => '_TST-I3', 'old' => null, 'new' => $personI3],
    ['type' => 'add', '_class' => 'Family', 'handle' => '_TST-F1', 'old' => null, 'new' => $familyF1],
];

$r = http('POST', BASE . 'transactions?force=1', $items, auth($token));
check('transaktionen -> 200', $r['code'] === 200, "Code {$r['code']} body={$r['body']}");
check('keine Fehler gemeldet', empty($r['json']['errors']), json_encode($r['json']['errors'] ?? []));

$i1 = q($pdo, "SELECT * FROM people WHERE gramps_id = 'TST-I1'");
$i2 = q($pdo, "SELECT * FROM people WHERE gramps_id = 'TST-I2'");
$i3 = q($pdo, "SELECT * FROM people WHERE gramps_id = 'TST-I3'");
$f1 = q($pdo, "SELECT * FROM families WHERE gramps_id = 'TST-F1'");
$e1 = q($pdo, "SELECT * FROM events WHERE gramps_id = 'TST-E1'");
$p1 = q($pdo, "SELECT * FROM places WHERE gramps_id = 'TST-P1'");
$t1 = q($pdo, "SELECT * FROM tags WHERE gramps_id = 'TST-T1'");
$n1 = q($pdo, "SELECT * FROM notes WHERE gramps_id = 'TST-N1'");

check('Person I1 eingefuegt', $i1 !== false && $i1['given_name'] === 'Max' && $i1['surname'] === 'Mustermann');
check('Geschlecht M uebernommen', ($i1['sex'] ?? '') === 'M');
check('Person I2 eingefuegt', $i2 !== false && $i2['sex'] === 'F');
check('Person I3 eingefuegt', $i3 !== false && $i3['given_name'] === 'Clara');
check('Geschlecht U (Gramps 2) uebernommen', ($i3['sex'] ?? '') === 'U');
check('Familie F1 eingefuegt', $f1 !== false);
check('Ereignis E1 eingefuegt', $e1 !== false && $e1['event_type'] === 'Birth');
check('E1 Datum 1865-05-12', ($e1['date_val'] ?? '') === '1865-05-12', var_export($e1['date_val'] ?? null, true));
check('E1 Rohdatum "12. Mai 1865"', ($e1['date_raw'] ?? '') === '12. Mai 1865');
check('E1 Ort verknuepft', $e1 !== false && $p1 !== false && (int)$e1['place_id'] === (int)$p1['id']);
check('Ort P1 Titel Berlin', $p1 !== false && $p1['name'] === 'Berlin');
check('Ort P1 Typ City', ($p1['place_type'] ?? '') === 'City');
check('Ort P1 Koordinaten', abs((float)$p1['latitude'] - 52.52) < 0.001 && abs((float)$p1['longitude'] - 13.405) < 0.001);
check('Alternative Ortsnamen', (int)q($pdo, 'SELECT COUNT(*) c FROM place_alt_names WHERE place_id = ?', [$p1['id']])['c'] >= 1);
check('Tag T1 eingefuegt', $t1 !== false && $t1['name'] === 'Testtag');
check('Notiz N1 eingefuegt', $n1 !== false && str_contains((string)$n1['text'], 'Testnotiz'));

$pn = q($pdo, 'SELECT * FROM person_names WHERE person_id = ? ORDER BY is_primary DESC LIMIT 1', [$i1['id']]);
check('Personenname in person_names', $pn !== false && $pn['given_names'] === 'Max' && $pn['surname'] === 'Mustermann');

$ep = q($pdo, 'SELECT * FROM event_participants WHERE event_id = ? AND person_id = ?', [$e1['id'], $i1['id']]);
check('E1-Teilnahme I1 (Primary)', $ep !== false && ($ep['role'] ?? '') === 'Primary');

check('F1 Vater = I2', $f1 !== false && $i2 !== false && (int)$f1['husband_id'] === (int)$i2['id']);
$fc = q($pdo, 'SELECT * FROM family_children WHERE family_id = ? AND child_id = ?', [$f1['id'], $i1['id']]);
check('F1 Kind = I1', $fc !== false);
check('F1 Heiratsdatum 1890', $f1 !== false && ($f1['marriage_date'] ?? '') === '1890-01-01',
    var_export($f1['marriage_date'] ?? null, true));

$assoc = q($pdo, 'SELECT * FROM person_associations WHERE person_id = ? AND other_id = ?', [$i1['id'], $i2['id']]);
check('Assoziation I1->I2 (Witness)', $assoc !== false);

$attr = q($pdo, "SELECT * FROM attributes WHERE ref_type = 'person' AND ref_id = ? AND attr_type = 'Occupation'", [$i1['id']]);
check('Attribut Occupation', $attr !== false && $attr['attr_value'] === 'Schlosser');
$url = q($pdo, "SELECT * FROM urls WHERE ref_type = 'person' AND ref_id = ?", [$i1['id']]);
check('URL uebernommen', $url !== false && $url['href'] === 'https://example.org/max');

$tl = q($pdo, 'SELECT * FROM tag_links WHERE tag_id = ? AND ref_type = ? AND ref_id = ?', [$t1['id'], 'person', $i1['id']]);
check('Tag-Link T1->I1', $tl !== false);
$nl = q($pdo, 'SELECT * FROM note_links WHERE note_id = ? AND ref_type = ? AND ref_id = ?', [$n1['id'], 'person', $i1['id']]);
check('Notiz-Link N1->I1', $nl !== false);

/* ================================================================ 3) Gast darf nicht aendern */

echo "== 3) Rollen ==\n";
$r = http('POST', BASE . 'transactions?force=1', $items, auth($viewerToken));
check('Viewer (nur lesen) bei Transaktionen -> 403', $r['code'] === 403, "Code {$r['code']}");
$r = http('POST', BASE . 'transactions?force=1', $items);
check('Transaktionen ohne Token -> 401', $r['code'] === 401, "Code {$r['code']}");

/* ================================================================ 4) Aktualisieren (IDs aendern sich!) */

echo "== 4) Transaktionen: Aktualisieren ==\n";
$oldI1 = (int)$i1['id'];
$oldF1 = (int)$f1['id'];

$personI1b = $personI1;
$personI1b['primary_name']['surname'] = 'Meyer-Neu';
$personI1b['change'] = (string)(time() + 10);
$familyF1b = $familyF1;
// I3 statt I2: I2 ist Vater von F1, und Kind = Elternteil derselben
// Familie bereinigt der Importer (siehe Kommentar bei $personI3).
$familyF1b['child_ref_list'] = ['_TST-I1', '_TST-I3'];
$familyF1b['change'] = (string)(time() + 10);

$r = http('POST', BASE . 'transactions?force=1', [
    ['type' => 'update', '_class' => 'Person', 'handle' => '_TST-I1',
     'old' => $personI1, 'new' => $personI1b],
    ['type' => 'update', '_class' => 'Family', 'handle' => '_TST-F1',
     'old' => $familyF1, 'new' => $familyF1b],
], auth($token));
check('update-transaktionen -> 200', $r['code'] === 200, "Code {$r['code']} body={$r['body']}");
check('keine Fehler gemeldet', empty($r['json']['errors']), json_encode($r['json']['errors'] ?? []));

$i1n = q($pdo, "SELECT * FROM people WHERE gramps_id = 'TST-I1'");
$f1n = q($pdo, "SELECT * FROM families WHERE gramps_id = 'TST-F1'");
check('I1 ersetzt (neue ID)', $i1n !== false && (int)$i1n['id'] !== $oldI1);
check('F1 ersetzt (neue ID)', $f1n !== false && (int)$f1n['id'] !== $oldF1);
check('neuer Nachname Meyer-Neu', ($i1n['surname'] ?? '') === 'Meyer-Neu');

$check1 = q($pdo, 'SELECT COUNT(*) c FROM people WHERE id = ?', [$oldI1]);
check('alte I1-Zeile weg', (int)$check1['c'] === 0);

$pn2 = q($pdo, 'SELECT * FROM person_names WHERE person_id = ?', [$i1n['id']]);
check('person_names zur neuen ID', $pn2 !== false && $pn2['surname'] === 'Meyer-Neu');
$pnOld = (int)q($pdo, 'SELECT COUNT(*) c FROM person_names WHERE person_id = ?', [$oldI1])['c'];
check('keine person_names-Verwaiste', $pnOld === 0, "Anzahl $pnOld");

$ep2 = q($pdo, 'SELECT * FROM event_participants WHERE event_id = ? AND person_id = ?', [$e1['id'], $i1n['id']]);
check('E1-Teilnahme zeigt auf neue I1-ID', $ep2 !== false);
$epOld = (int)q($pdo, 'SELECT COUNT(*) c FROM event_participants WHERE person_id = ?', [$oldI1])['c'];
check('keine event_participants-Verwaiste', $epOld === 0, "Anzahl $epOld");

$fc2 = q($pdo, 'SELECT COUNT(*) c FROM family_children WHERE family_id = ? AND child_id = ?', [$f1n['id'], $i1n['id']]);
check('F1-Kind I1 zur neuen ID', (int)$fc2['c'] === 1);
$fc2b = q($pdo, 'SELECT COUNT(*) c FROM family_children WHERE family_id = ? AND child_id = ?', [$f1n['id'], $i3['id']]);
check('F1-Kind I3 ergaenzt', (int)$fc2b['c'] === 1);
$fcOld = (int)q($pdo, 'SELECT COUNT(*) c FROM family_children WHERE family_id = ?', [$oldF1])['c'];
check('keine family_children-Verwaiste', $fcOld === 0, "Anzahl $fcOld");

$assoc2 = q($pdo, 'SELECT * FROM person_associations WHERE person_id = ? AND other_id = ?', [$i1n['id'], $i2['id']]);
check('Assoziation umgemappt auf neue ID', $assoc2 !== false);
$assocOld = (int)q($pdo, 'SELECT COUNT(*) c FROM person_associations WHERE person_id = ? OR other_id = ?', [$oldI1, $oldI1])['c'];
check('keine Assoziations-Verwaiste', $assocOld === 0, "Anzahl $assocOld");

$tl2 = q($pdo, 'SELECT COUNT(*) c FROM tag_links WHERE tag_id = ? AND ref_type = ? AND ref_id = ?', [$t1['id'], 'person', $i1n['id']]);
check('Tag-Link zur neuen ID', (int)$tl2['c'] === 1);
$tlOld = (int)q($pdo, "SELECT COUNT(*) c FROM tag_links WHERE ref_type = 'person' AND ref_id = ?", [$oldI1])['c'];
check('keine Tag-Link-Verwaiste', $tlOld === 0, "Anzahl $tlOld");

$nl2 = q($pdo, 'SELECT COUNT(*) c FROM note_links WHERE note_id = ? AND ref_type = ? AND ref_id = ?', [$n1['id'], 'person', $i1n['id']]);
check('Notiz-Link zur neuen ID', (int)$nl2['c'] === 1);
// ref_type-Filter noetig: ref_id ist pro Tabelle autoinkrementiert, eine
// Citation/Note/etc. kann dieselbe Zahl tragen — ohne Filter zaehlt der
// Check unverwandte Zeilen (falsch-Positive).
$nlOld = (int)q($pdo, "SELECT COUNT(*) c FROM note_links WHERE ref_type = 'person' AND ref_id = ?", [$oldI1])['c'];
check('keine Notiz-Link-Verwaiste', $nlOld === 0, "Anzahl $nlOld");

$attr2 = q($pdo, "SELECT COUNT(*) c FROM attributes WHERE ref_type = 'person' AND ref_id = ?", [$i1n['id']]);
check('Attribut zur neuen ID', (int)$attr2['c'] === 1);
$attrOld = (int)q($pdo, "SELECT COUNT(*) c FROM attributes WHERE ref_type = 'person' AND ref_id = ?", [$oldI1])['c'];
check('keine Attribut-Verwaiste', $attrOld === 0, "Anzahl $attrOld");

check('F1 Heiratsdatum bleibt 1890', ($f1n['marriage_date'] ?? '') === '1890-01-01');

/* ================================================================ 5) Medien */

echo "== 5) Medien ==\n";
$r = http('POST', BASE . 'transactions?force=1', [
    ['type' => 'add', '_class' => 'Object', 'handle' => '_TST-O1', 'old' => null,
     'new' => ['gramps_id' => 'TST-O1', 'handle' => '_TST-O1', 'change' => $change,
               'path' => 'testfoto.jpg', 'desc' => 'Testfoto', 'mime' => 'image/jpeg',
               'checksum' => '', 'date' => null, 'note_list' => [],
               'attribute_list' => [], 'tag_list' => [], 'privacy' => 0]],
], auth($token));
check('Medium O1 angelegt', $r['code'] === 200, "Code {$r['code']}");

$r = http('GET', BASE . 'media?filemissing=1', null, auth($token));
$missing = is_array($r['json']) ? $r['json'] : [];
$found = false;
foreach ($missing as $m) {
    if (($m['gramps_id'] ?? '') === 'TST-O1') {
        $found = true;
        check('fehlendes Medium hat handle-Feld', ($m['handle'] ?? '') === '_TST-O1');
    }
}
check('O1 in missing-Liste', $found);

$jpegBytes = random_bytes(2048);
// gültiges JPEG-Start-Signal voranstellen, damit finfo image/jpeg erkennt
$jpegBytes = "\xFF\xD8\xFF\xE0" . substr($jpegBytes, 4);

$r = http_raw('PUT', BASE . 'media/_TST-O1/file', $jpegBytes, auth($token));
check('Upload -> 200', $r['code'] === 200, "Code {$r['code']} body={$r['body']}");

$o1 = q($pdo, "SELECT * FROM media WHERE gramps_id = 'TST-O1'");
check('Checksumme in DB aktualisiert', $o1 !== false && $o1['checksum'] === md5($jpegBytes));
check('Dateiname uebernommen', ($o1['file_name'] ?? '') === 'testfoto.jpg');
$uploadedFiles[] = media_dir_htdocs() . '/' . (string)$o1['file_name'];

$r = http('GET', BASE . 'media?filemissing=1', null, auth($token));
$stillMissing = false;
foreach ((array)$r['json'] as $m) {
    if (($m['gramps_id'] ?? '') === 'TST-O1') {
        $stillMissing = true;
    }
}
check('O1 nicht mehr in missing-Liste', !$stillMissing);

$r = http_raw('PUT', BASE . 'media/_TST-O1/file', $jpegBytes, auth($token));
check('zweiter Upload ohne Flag -> 409', $r['code'] === 409, "Code {$r['code']}");

// Ereignis-Update mit media_list: muss als object_objrefs gespeichert werden
$eventE1m = $eventE1;
$eventE1m['media_list'] = [['ref' => '_TST-O1']];
$r = http('POST', BASE . 'transactions?force=1', [
    ['type' => 'update', '_class' => 'Event', 'handle' => '_TST-E1', 'old' => $eventE1, 'new' => $eventE1m],
], auth($token));
check('Event-Update mit media_list -> 200', $r['code'] === 200, "Code {$r['code']} body={$r['body']}");
check('Event-Update ohne Fehler', empty($r['json']['errors']), json_encode($r['json']['errors'] ?? []));
$e1m = q($pdo, "SELECT * FROM events WHERE gramps_id = 'TST-E1'");
$eor = q($pdo, 'SELECT COUNT(*) c FROM object_objrefs WHERE obj_type = ? AND obj_id = ? AND media_id = ?',
    ['event', $e1m['id'] ?? 0, $o1['id']]);
check('E1 Medienverweis in object_objrefs', $e1m !== false && (int)$eor['c'] === 1, 'count ' . ($eor['c'] ?? '?'));
$orphObj = (int)q($pdo, "SELECT COUNT(*) c FROM object_objrefs WHERE obj_type = 'event' AND obj_id = ?", [$e1['id']])['c'];
check('keine verwaisten Event-Objrefs nach ID-Wechsel', $orphObj === 0, "Anzahl $orphObj");
$r = http('GET', BASE . 'exporters/gramps/file', null, auth($token));
$xml = @gzdecode($r['body']);
if ($xml !== false) {
    $evPart = '';
    if (preg_match('#<event\b[^>]*id="TST-E1".*?</event>#s', $xml, $mm)) {
        $evPart = $mm[0];
    }
    check('XML-Export enthaelt objref am Ereignis TST-E1', str_contains($evPart, '<objref '), substr($evPart, 0, 400));
}

$r = http_raw('PUT', BASE . 'media/_TST-O1/file?uploadmissing=1', $jpegBytes, auth($token));
check('Upload mit uploadmissing=1 -> 200', $r['code'] === 200, "Code {$r['code']}");

$r = http('GET', BASE . 'media/_TST-O1/file?jwt=' . $token);
check('Download per ?jwt= -> 200', $r['code'] === 200, "Code {$r['code']}");
check('Download-Bytes identisch', $r['body'] === $jpegBytes,
    'length ' . strlen($r['body']) . ' vs ' . strlen($jpegBytes));

$r = http('GET', BASE . 'media/_TST-UNBEKANNT/file?jwt=' . $token);
check('Download unbekanntes Medium -> 404', $r['code'] === 404);

/* ================================================================ 6) Export */

echo "== 6) XML-Export ==\n";
$r = http('GET', BASE . 'exporters/gramps/file', null, auth($token));
check('Export -> 200', $r['code'] === 200, "Code {$r['code']}");
$xml = @gzdecode($r['body']);
check('Export ist gz-kodiert', $xml !== false);
if ($xml !== false) {
    check('XML enthaelt Person TST-I1', str_contains($xml, 'id="TST-I1"'));
    check('XML enthaelt neuer Nachname', str_contains($xml, 'Meyer-Neu'));
    check('XML enthaelt Familie TST-F1', str_contains($xml, 'id="TST-F1"'));
    check('XML enthaelt Ereignis TST-E1', str_contains($xml, 'id="TST-E1"'));
    check('XML enthaelt Ort TST-P1', str_contains($xml, 'id="TST-P1"'));
    check('XML enthaelt Medium TST-O1', str_contains($xml, 'id="TST-O1"'));
    // Gramps-6-Export schreibt Tags ohne id-Attribut (nur handle/change/name/
    // color/priority) — geprueft wird daher ueber den Namen.
    check('XML enthaelt Tag TST-T1', str_contains($xml, 'name="Testtag"'));
}

/* ================================================================ 6b) Plugin-Protokoll */

echo "== 6b) Plugin-Export-Protokoll + Sync-Tokens ==\n";

/* Neues Plugin: POST liefert file_name, Datei kommt per GET .../processed/{name} */
$r = http('POST', BASE . 'exporters/gramps/file', [], auth($token));
check('POST export -> 200', $r['code'] === 200, "Code {$r['code']}");
$fname = (string)($r['json']['file_name'] ?? '');
check('Antwort enthaelt file_name', $fname !== '' && str_ends_with($fname, '.gramps'));
$r = http('GET', BASE . 'exporters/gramps/file/processed/' . rawurlencode($fname), null, auth($token));
check('GET processed/{name} -> 200', $r['code'] === 200, "Code {$r['code']}");
$xml2 = @gzdecode($r['body']);
check('processed-Datei ist gzip-XML', $xml2 !== false && str_contains($xml2, '<database '));
/* Plugin-Fallback: Gramps 6.1 erwartet unter exporters/jsonl/file native Gramps-JSON-Objekte;
   unser schlanker JSON-Lines-Export liegt unter exporters/ndjson/file. */
$r = http('POST', BASE . 'exporters/jsonl/file', [], auth($token));
check('POST exporters/jsonl/file -> 404 (Plugin-Fallback auf Gramps-XML)', $r['code'] === 404, 'Code ' . $r['code']);

/* Eigener JSON-Lines-Export (ndjson): POST -> file_name (.jsonl), GET processed -> JSONL (optional gzip) */
$r = http('POST', BASE . 'exporters/ndjson/file', [], auth($token));
check('POST jsonl-Export -> 200', $r['code'] === 200, "Code {$r['code']} body={$r['body']}");
$jname = (string)($r['json'] ['file_name'] ?? '');
check('jsonl-Antwort enthaelt file_name .jsonl und url',
    $jname !== '' && str_ends_with($jname, '.jsonl')
    && str_contains((string)($r['json']['url'] ?? ''), '/exporters/ndjson/file/processed/'));
// Auf Testobjekt filtern (?gramps_id=), damit der Live-Baum nicht komplett
// durch den Test-Client geladen werden muss (der Voll-Export wird isoliert getestet).
$r = http('GET', BASE . 'exporters/ndjson/file/processed/' . rawurlencode($jname) . '?gramps_id=TST-I1', null, auth($token));
$o1 = json_decode(trim((string)$r['body']), true);
check('GET jsonl processed (Filter gramps_id) -> 200 Person', $r['code'] === 200 && is_array($o1)
    && ($o1['_class'] ?? '') === 'Person' && ($o1['gramps_id'] ?? '') === 'TST-I1'
    && ($o1['handle'] ?? '') === '_TST-I1'
    && ($o1['primary_name']['surname'] ?? '') === 'Meyer-Neu'
    && strpos(trim((string)$r['body']), "\n") === false, 'Code ' . $r['code'] . ' body=' . substr((string)$r['body'], 0, 200));
$r = http('GET', BASE . 'exporters/ndjson/file/processed/' . rawurlencode($jname) . '?gramps_id=TST-F1&compress=1', null, auth($token));
$jsonlGz = @gzdecode((string)$r['body']);
$oFam = $jsonlGz !== false ? json_decode(trim($jsonlGz), true) : null;
check('jsonl processed gzip -> 200 und dekomprimierbar (Familie)', $r['code'] === 200 && $jsonlGz !== false
    && is_array($oFam) && ($oFam['_class'] ?? '') === 'Family'
    && in_array('_TST-I1', (array)($oFam['children'] ?? []), true)
    && ($oFam['father'] ?? '') === '_TST-I2', 'Code ' . $r['code']);
$r = http('GET', BASE . 'exporters/ndjson/file/processed/' . rawurlencode($jname) . '?gramps_id=TST-E1', null, auth($token));
$oEv = json_decode(trim((string)$r['body']), true);
check('jsonl processed Ereignis mit Ort-Handle', $r['code'] === 200 && is_array($oEv)
    && ($oEv['_class'] ?? '') === 'Event' && ($oEv['place'] ?? '') === '_TST-P1', 'Code ' . $r['code']);
$r = http('GET', BASE . 'exporters/ndjson/file?gramps_id=TST-P1', null, auth($token));
$oPl = json_decode(trim((string)$r['body']), true);
check('GET jsonl direkt -> 200 JSONL (Ort)', $r['code'] === 200 && is_array($oPl)
    && ($oPl['_class'] ?? '') === 'Place' && ($oPl['gramps_id'] ?? '') === 'TST-P1', 'Code ' . $r['code']);

/* Sync-Tokens (Geraeteschluessel): erstellen, tauschen, widerrufen */
$r = http('POST', BASE . 'users/-/access-tokens/sync/tokens', ['label' => 'Testgeraet'], auth($token));
check('Sync-Token erstellt -> 201', $r['code'] === 201, "Code {$r['code']} body={$r['body']}");
$syncTok = (string)($r['json']['token'] ?? '');
$syncId  = (int)($r['json']['id'] ?? 0);
check('Sync-Token + id vorhanden', $syncTok !== '' && $syncId > 0);

$r = http('POST', BASE . 'token/sync', ['token' => $syncTok]);
check('token/sync Tausch -> 200', $r['code'] === 200, "Code {$r['code']}");
$syncAccess = (string)($r['json']['access_token'] ?? '');
check('Access-Token ausgetauscht', $syncAccess !== '');
if ($syncAccess !== '') {
    $r = http('GET', BASE . 'metadata', null, auth($syncAccess));
    check('ausgetauschter Token funktioniert', $r['code'] === 200, "Code {$r['code']}");
}

$r = http('DELETE', BASE . 'users/-/access-tokens/sync/tokens/' . $syncId, null, auth($token));
check('Sync-Token widerrufen -> 200', $r['code'] === 200, "Code {$r['code']}");
$r = http('POST', BASE . 'token/sync', ['token' => $syncTok]);
check('widerrufener Token -> 401', $r['code'] === 401, "Code {$r['code']}");
$r = http('POST', BASE . 'token/sync', ['token' => 'schwab_sinn']);
check('unbekannter Sync-Token -> 401', $r['code'] === 401, "Code {$r['code']}");

/* ================================================================ 6c) Konflikte, Queue, Resume */

echo "== 6c) Konfliktprotokoll, Aufgabenwarteschlange, Wiederaufnahme ==\n";
$r = http('POST', BASE . 'transactions', [
    ['type' => 'add', '_class' => 'Note', 'handle' => '_TST-N1', 'old' => null, 'new' => $noteN1],
], auth($token));
check('Doppeltes Add ohne force -> Konflikt (ok=false)', $r['code'] === 200
    && ($r['json']['ok'] ?? true) === false
    && (int)($r['json']['conflict_count'] ?? 0) === 1
    && (($r['json']['conflicts'][0]['conflict_type'] ?? '') === 'already_exists')
    && (($r['json']['conflicts'][0]['resolution'] ?? '') === 'rejected'), json_encode($r['json']));
$r = http('GET', BASE . 'transactions/conflicts?gramps_id=TST-N1', null, auth($token));
check('Konfliktprotokoll per API abfragbar', $r['code'] === 200 && (int)($r['json']['total'] ?? 0) >= 1
    && (($r['json']['conflicts'][0]['gramps_id'] ?? '') === 'TST-N1'), json_encode($r['json']));
$r = http('GET', BASE . 'transactions/conflicts', null, auth($viewerToken));
check('Viewer darf Konfliktprotokoll nicht lesen -> 403', $r['code'] === 403, 'Code ' . $r['code']);

$queueItems = [];
for ($qi = 1; $qi <= 55; $qi++) {
    $qg = sprintf('TST-Q%02d', $qi);
    $queueItems[] = [
        'type' => 'add', '_class' => 'Note', 'handle' => '_' . $qg, 'old' => null,
        'new' => ['gramps_id' => $qg, 'handle' => '_' . $qg, 'change' => $change, 'type' => '', 'text' => 'Warteschlangen-Notiz ' . $qi],
    ];
}
$r = http('POST', BASE . 'transactions?force=1&background=1', $queueItems, auth($viewerToken));
check('Viewer darf keine Hintergrund-Aufgabe anlegen -> 403', $r['code'] === 403, 'Code ' . $r['code']);
$r = http('POST', BASE . 'transactions?force=1&background=1', $queueItems, auth($token));
check('Grosse Transaktion background=1 -> 202 mit Task-Referenz', $r['code'] === 202
    && is_array($r['json']['task'] ?? null) && ($r['json']['task']['id'] ?? '') !== ''
    && str_contains((string)($r['json']['task']['href'] ?? ''), '/tasks/'), json_encode($r['json']));
$taskId = (string)($r['json']['task']['id'] ?? '');
$trow = q($pdo, 'SELECT * FROM sync_tasks WHERE id = ?', [$taskId]);
check('Aufgabe in DB gespeichert (queued, 55 Elemente)', $trow !== false && $trow['status'] === 'queued'
    && (int)$trow['total_items'] === 55);
$r = http('GET', BASE . 'tasks/' . rawurlencode($taskId), null, auth($token));
check('GET task -> 200 STARTED nach erstem Chunk', $r['code'] === 200 && ($r['json']['task_id'] ?? '') === $taskId
    && ($r['json']['state'] ?? '') === 'STARTED' && ($r['json']['status'] ?? '') === 'running'
    && (int)($r['json']['processed_items'] ?? 0) === 20 && (int)($r['json']['total_items'] ?? 0) === 55,
    json_encode($r['json']));
check('Erster Chunk: 20 Notizen angelegt',
    (int)q($pdo, "SELECT COUNT(*) c FROM notes WHERE gramps_id LIKE 'TST-Q%'")['c'] === 20);
$trow = q($pdo, 'SELECT * FROM sync_tasks WHERE id = ?', [$taskId]);
check('Abbruch: Fortschritt bleibt in DB erhalten', $trow !== false
    && (int)$trow['processed_items'] === 20 && $trow['status'] === 'running');
$r = http('GET', BASE . 'tasks/' . rawurlencode($taskId), null, auth($token));
check('Wiederaufnahme: zweiter Chunk', $r['code'] === 200 && (int)($r['json']['processed_items'] ?? 0) === 40,
    json_encode($r['json']));
$done = null;
for ($poll = 0; $poll < 8; $poll++) {
    $r = http('GET', BASE . 'tasks/' . rawurlencode($taskId), null, auth($token));
    if ($r['code'] === 200 && ($r['json']['state'] ?? '') === 'SUCCESS') {
        $done = $r['json'];
        break;
    }
}
check('Aufgabe erfolgreich abgeschlossen (SUCCESS)', $done !== null && ($done['status'] ?? '') === 'succeeded'
    && (int)($done['processed_items'] ?? 0) === 55 && (float)($done['progress'] ?? 0) === 100.0
    && (int)($done['result_object']['applied'] ?? 0) === 55 && (int)($done['result_object']['chunks'] ?? 0) === 3,
    json_encode($done));
check('Alle 55 Queue-Notizen in DB',
    (int)q($pdo, "SELECT COUNT(*) c FROM notes WHERE gramps_id LIKE 'TST-Q%'")['c'] === 55);
$r = http('GET', BASE . 'tasks/' . rawurlencode($taskId), null, auth($viewerToken));
check('Fremde Aufgabe (Viewer) -> 403', $r['code'] === 403, 'Code ' . $r['code']);
$r = http('GET', BASE . 'tasks', null, auth($token));
check('Aufgabenliste enthaelt Aufgabe', $r['code'] === 200 && is_array($r['json'])
    && in_array($taskId, array_column($r['json'], 'task_id'), true), json_encode($r['json']));
$pdo->prepare("UPDATE sync_tasks SET status = 'failed', error = 'Simulierter Fehler', processed_items = 40, result = NULL WHERE id = ?")
    ->execute([$taskId]);
$r = http('POST', BASE . 'tasks/' . rawurlencode($taskId) . '/resume', [], auth($token));
check('POST task/resume -> 200 queued ab Offset 40', $r['code'] === 200 && ($r['json']['status'] ?? '') === 'queued'
    && (int)($r['json']['processed_items'] ?? 0) === 40, json_encode($r['json']));
$r = http('GET', BASE . 'tasks/' . rawurlencode($taskId), null, auth($token));
check('Fortsetzung ab Offset 40 -> erfolgreich', $r['code'] === 200 && ($r['json']['state'] ?? '') === 'SUCCESS'
    && (int)($r['json']['processed_items'] ?? 0) === 55, json_encode($r['json']));

/* ================================================================ 7) Loeschen */

echo "== 7) Transaktionen: Loeschen ==\n";
$r = http('POST', BASE . 'transactions?force=1', [
    ['type' => 'delete', '_class' => 'Tag', 'handle' => '_TST-T1', 'old' => $tagT1, 'new' => null],
    ['type' => 'delete', '_class' => 'Note', 'handle' => '_TST-N1', 'old' => $noteN1, 'new' => null],
], auth($token));
check('delete T1/N1 -> 200', $r['code'] === 200, "Code {$r['code']}");

$tlDel = (int)q($pdo, 'SELECT COUNT(*) c FROM tag_links WHERE tag_id = ?', [$t1['id']])['c'];
check('Tag-Links nach Loeschung weg', $tlDel === 0, "Anzahl $tlDel");
$nlDel = (int)q($pdo, 'SELECT COUNT(*) c FROM note_links WHERE note_id = ?', [$n1['id']])['c'];
check('Notiz-Links nach Loeschung weg', $nlDel === 0, "Anzahl $nlDel");

// Queue-Testnotizen (TST-Q01..Q55) wieder loeschen
$qDelItems = [];
for ($qi = 1; $qi <= 55; $qi++) {
    $qg = sprintf('TST-Q%02d', $qi);
    $qDelItems[] = ['type' => 'delete', '_class' => 'Note', 'handle' => '_' . $qg,
        'old' => ['gramps_id' => $qg, 'handle' => '_' . $qg], 'new' => null];
}
$r = http('POST', BASE . 'transactions?force=1', $qDelItems, auth($token));
check('Queue-Notizen geloescht -> 200', $r['code'] === 200 && empty($r['json']['errors']),
    json_encode($r['json']['errors'] ?? $r['json']));

$i1f = q($pdo, "SELECT * FROM people WHERE gramps_id = 'TST-I1'");
$r = http('POST', BASE . 'transactions?force=1', [
    ['type' => 'delete', '_class' => 'Person', 'handle' => '_TST-I1', 'old' => $personI1b, 'new' => null],
    ['type' => 'delete', '_class' => 'Person', 'handle' => '_TST-I2', 'old' => $personI2, 'new' => null],
    ['type' => 'delete', '_class' => 'Person', 'handle' => '_TST-I3', 'old' => $personI3, 'new' => null],
    ['type' => 'delete', '_class' => 'Family', 'handle' => '_TST-F1', 'old' => $familyF1b, 'new' => null],
    ['type' => 'delete', '_class' => 'Event', 'handle' => '_TST-E1', 'old' => $eventE1, 'new' => null],
    ['type' => 'delete', '_class' => 'Event', 'handle' => '_TST-E2', 'old' => $eventE2, 'new' => null],
    ['type' => 'delete', '_class' => 'Place', 'handle' => '_TST-P1', 'old' => $placeP1, 'new' => null],
    ['type' => 'delete', '_class' => 'Object', 'handle' => '_TST-O1', 'old' => null, 'new' => null],
], auth($token));
check('delete Restobjekte -> 200', $r['code'] === 200, "Code {$r['code']}");
check('keine Fehler gemeldet', empty($r['json']['errors']), json_encode($r['json']['errors'] ?? []));

$rest = 0;
foreach (['people', 'families', 'events', 'places', 'notes', 'tags', 'media'] as $tbl) {
    $rest += (int)q($pdo, "SELECT COUNT(*) c FROM `$tbl` WHERE gramps_id LIKE 'TST-%'")['c'];
}
check('alle TST-Objekte geloescht', $rest === 0, "Rest: $rest");

$orphanJ = 0;
$orphanJ += (int)q($pdo, 'SELECT COUNT(*) c FROM family_children WHERE child_id IS NULL OR family_id NOT IN (SELECT id FROM families)')['c'];
check('keine Verwaiste in family_children', $orphanJ === 0, "Anzahl $orphanJ");

/* ================================================================ Aufraeumen */

echo "== Aufraeumen ==\n";
// Testobjekte sicherheitshalber per SQL entfernen (falls etwas uebrig blieb)
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
// alle Zeilen mit ref_id aus Testobjekten
$testIds = [];
foreach (['people' => 'person', 'families' => 'family', 'events' => 'event',
          'places' => 'place', 'notes' => 'note', 'tags' => 'tag', 'media' => 'media',
          'citations' => 'citation', 'sources' => 'source', 'repositories' => 'repository'] as $tbl => $rt) {
    foreach (all($pdo, "SELECT id FROM `$tbl` WHERE gramps_id LIKE 'TST-%'") as $row) {
        $testIds[] = [(int)$row['id'], $rt];
    }
}
// Verknuepfungs- und Joins-Tabellen pro Objekttyp (enge Zuordnung, damit
// eine Tag-ID nie eine Personen-Verknuepfung loescht). FK-Checks sind aus,
// es gibt also keine Kaskaden - ohne diese Loeschungen blieben nach dem
// Test Verwaiste zurueck.
$junctionsByType = [
    'person' => [
        ['family_children', 'child_id'],
        ['event_participants', 'person_id'],
        ['person_names', 'person_id'],
        ['person_citations', 'person_id'],
        ['person_associations', 'person_id'],
        ['person_associations', 'other_id'],
    ],
    'family' => [['family_children', 'family_id']],
    'event'  => [['event_participants', 'event_id'], ['event_citations', 'event_id']],
    'place'  => [['place_alt_names', 'place_id']],
    'tag'    => [['tag_links', 'tag_id']],
    'note'   => [['note_links', 'note_id']],
];
foreach ($testIds as [$id, $rt]) {
    foreach ($junctionsByType[$rt] ?? [] as [$tbl, $col]) {
        $pdo->exec("DELETE FROM `$tbl` WHERE `$col` = $id");
    }
    // polymorphe Referenzen (Notiz/Attribut/URL am Objekt haengend)
    $pdo->exec("DELETE FROM note_links WHERE ref_type = '$rt' AND ref_id = $id");
    $pdo->exec("DELETE FROM attributes WHERE ref_type = '$rt' AND ref_id = $id");
    $pdo->exec("DELETE FROM urls WHERE ref_type = '$rt' AND ref_id = $id");
    $pdo->exec("DELETE FROM object_objrefs WHERE obj_type = '$rt' AND obj_id = $id");
}
foreach (all($pdo, "SELECT id FROM media WHERE gramps_id LIKE 'TST-%'") as $mrow) {
    $pdo->exec('DELETE FROM object_objrefs WHERE media_id = ' . (int)$mrow['id']);
}
foreach (['people', 'families', 'events', 'places', 'notes', 'tags', 'media',
          'citations', 'sources', 'repositories'] as $tbl) {
    $pdo->exec("DELETE FROM `$tbl` WHERE gramps_id LIKE 'TST-%'");
}
$pdo->exec("DELETE FROM sync_handles WHERE gramps_id LIKE 'TST-%'");
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
foreach ([$token, $guestToken, $viewerToken, $syncAccess] as $tk) {
    if ($tk !== '') {
        $pdo->prepare('DELETE FROM sync_tokens WHERE token = ?')->execute([$tk]);
    }
}
$st = $pdo->prepare('DELETE FROM sync_conflicts WHERE user_id IN (SELECT id FROM users WHERE username IN (?, ?, ?))');
$st->execute([TESTUSER, GUESTUSER, VIEWERUSER]);
$st = $pdo->prepare('DELETE FROM sync_tasks WHERE user_id IN (SELECT id FROM users WHERE username IN (?, ?, ?))');
$st->execute([TESTUSER, GUESTUSER, VIEWERUSER]);
$st = $pdo->prepare('DELETE FROM users WHERE username IN (?, ?, ?)');
$st->execute([TESTUSER, GUESTUSER, VIEWERUSER]);
foreach ($uploadedFiles as $f) {
    if (is_file($f)) {
        @unlink($f);
    }
}
echo "  Aufgeraeumt.\n";

/* ================================================================ Ergebnis */

echo "\n=============================================\n";
echo "Ergebnis: $pass OK, $fail FAIL\n";
exit($fail === 0 ? 0 : 1);

/** Mediathek-Ordner der Apache-Kopie (fuer Aufraeumen) */
function media_dir_htdocs(): string
{
    $env = getenv('GRAMPS_TEST_MEDIA_DIR');
    if ($env !== false && trim((string)$env) !== '') {
        return rtrim((string)$env, '/\\');
    }
    return 'C:/xampp/htdocs/grampsweb-php/assets/media';
}