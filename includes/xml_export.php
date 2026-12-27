<?php
/**
 * Gramps-XML-Export als Funktion: schreibt die Datenbank im
 * Gramps-XML-Format (Schema http://gramps-project.org/xml/1.7.1/).
 *
 * Wird von exportxml.php (Download/CLI) und von der WebSync-API
 * (includes/websync_api.php, Endpoint /exporters/gramps/file) genutzt.
 *
 * Die Ausgabe deckt sich mit dem Vokabular von includes/gramps_import.php
 * und kann daher sowohl mit unserem Importer als auch mit Gramps selbst
 * wieder eingelesen werden.
 *
 * Handle-Konvention: handle = "_" + gramps_id (z. B. "_I0001").
 */

/**
 * Erzeugt den kompletten Gramps-XML-Export als String.
 *
 * @param PDO  $db        Datenbankverbindung
 * @param bool $withMedia Medienobjekte und -referenzen mitexportieren
 */
function grampsweb_export_xml(PDO $db, bool $withMedia = false): string
{
    // ------------------------------------------------------------------
    // Hilfsfunktionen
    // ------------------------------------------------------------------
    $x = static fn($s): string => htmlspecialchars((string)$s, ENT_QUOTES | ENT_XML1, 'UTF-8');
    $handle = static fn(string $gid): string => '_' . $gid;
    $ts = static function (?string $dt): string {
        $t = $dt ? strtotime($dt) : 0;
        return (string)($t > 0 ? $t : time());
    };

    $lines = [];
    $add = static function (string $l) use (&$lines): void { $lines[] = $l; };

    // Datum: date_raw mit deutschem Praefix uebersetzen (ca./vor/nach),
    // sonst date_val bzw. date_raw als Wert.
    $xmlDate = static function (?string $dateVal, ?string $dateRaw): ?array {
        $raw = trim((string)$dateRaw);
        if ($raw !== '') {
            if (str_starts_with($raw, 'ca. ')) {
                return ['val' => trim(substr($raw, 4)), 'type' => 'about'];
            }
            if (str_starts_with($raw, 'vor ')) {
                return ['val' => trim(substr($raw, 4)), 'type' => 'before'];
            }
            if (str_starts_with($raw, 'nach ')) {
                return ['val' => trim(substr($raw, 5)), 'type' => 'after'];
            }
            return ['val' => $raw !== '' && $dateVal ? $dateVal : $raw, 'type' => ''];
        }
        if ($dateVal) {
            return ['val' => $dateVal, 'type' => ''];
        }
        return null;
    };

    $addDateval = static function (?array $d) use ($add, $x): void {
        if ($d === null) {
            return;
        }
        $attr = 'val="' . $x($d['val']) . '"';
        if ($d['type'] !== '') {
            $attr .= ' type="' . $x($d['type']) . '"';
        }
        $add('  <dateval ' . $attr . '/>');
    };

    // ------------------------------------------------------------------
    // Kopf
    // ------------------------------------------------------------------
    $add('<?xml version="1.0" encoding="UTF-8"?>');
    $add('<database xmlns="http://gramps-project.org/xml/1.7.1/">');
    $add('<header>');
    $add('  <created date="' . date('c') . '" version="GrampsWeb-PHP"/>');
    $add('  <creator>GrampsWeb-PHP</creator>');
    $add('</header>');

    // ------------------------------------------------------------------
    // ORTE
    // ------------------------------------------------------------------
    $altNames = [];
    foreach ($db->query('SELECT * FROM place_alt_names')->fetchAll() as $a) {
        $altNames[(int)$a['place_id']][] = $a;
    }
    $add('<places>');
    foreach ($db->query('SELECT * FROM places ORDER BY id')->fetchAll() as $p) {
        $add('  <placeobj handle="' . $x($handle($p['gramps_id'])) . '" id="' . $x($p['gramps_id'])
            . '" change="' . $ts($p['updated_at']) . '"'
            . ($p['place_type'] !== '' ? ' type="' . $x($p['place_type']) . '"' : '') . '>');
        $add('    <pname value="' . $x($p['name']) . '"/>');
        foreach ($altNames[(int)$p['id']] ?? [] as $a) {
            $add('    <pname value="' . $x($a['name']) . '"'
                . ($a['lang'] !== '' ? ' lang="' . $x($a['lang']) . '"' : '') . '/>');
        }
        if ($p['latitude'] !== null && $p['longitude'] !== null) {
            $add('    <coord lat="' . $x($p['latitude']) . '" long="' . $x($p['longitude']) . '"/>');
        }
        if ($p['parent_id']) {
            $st = $db->prepare('SELECT gramps_id FROM places WHERE id = ?');
            $st->execute([$p['parent_id']]);
            // Ergebnis einmal cachen: fetchColumn() darf nicht doppelt
            // aufgerufen werden (zweiter Lauf liefert false -> hlink="_").
            $parentGid = $st->fetchColumn();
            if ($parentGid) {
                $add('    <placeref hlink="' . $x($handle((string)$parentGid)) . '"/>');
            }
        }
        $add('  </placeobj>');
    }
    $add('</places>');

    // ------------------------------------------------------------------
    // ID -> gramps_id Zuordnungen (fuer spaetere Referenzen)
    // ------------------------------------------------------------------
    $placeGid = [];
    foreach ($db->query('SELECT id, gramps_id FROM places')->fetchAll() as $r) {
        $placeGid[(int)$r['id']] = $r['gramps_id'];
    }
    $srcGid = [];
    foreach ($db->query('SELECT id, gramps_id FROM sources')->fetchAll() as $r) {
        $srcGid[(int)$r['id']] = $r['gramps_id'];
    }
    $objGid = [];
    foreach ($db->query('SELECT id, gramps_id FROM media')->fetchAll() as $r) {
        $objGid[(int)$r['id']] = $r['gramps_id'];
    }

    // ------------------------------------------------------------------
    // EREIGNISSE
    // ------------------------------------------------------------------
    $add('<events>');
    foreach ($db->query('SELECT * FROM events ORDER BY id')->fetchAll() as $e) {
        $add('  <event handle="' . $x($handle($e['gramps_id'])) . '" id="' . $x($e['gramps_id'])
            . '" change="' . $ts($e['updated_at']) . '">');
        if ($e['event_type'] !== '') {
            $add('    <type>' . $x($e['event_type']) . '</type>');
        }
        if ($e['description'] !== '') {
            $add('    <description>' . $x($e['description']) . '</description>');
        }
        $addDateval($xmlDate($e['date_val'], $e['date_raw']));
        if ($e['place_id'] && isset($placeGid[(int)$e['place_id']])) {
            $add('    <place hlink="' . $x($handle($placeGid[(int)$e['place_id']])) . '"/>');
        }
        $add('  </event>');
    }
    $add('</events>');

    // ------------------------------------------------------------------
    // REPOSITORIES und QUELLEN
    // ------------------------------------------------------------------
    $add('<repositories>');
    foreach ($db->query('SELECT * FROM repositories ORDER BY id')->fetchAll() as $r) {
        $add('  <repository handle="' . $x($handle($r['gramps_id'])) . '" id="' . $x($r['gramps_id'])
            . '" change="' . $ts($r['updated_at']) . '">');
        $add('    <rname>' . $x($r['name']) . '</rname>');
        if ($r['repo_type'] !== '') {
            $add('    <type>' . $x($r['repo_type']) . '</type>');
        }
        $add('  </repository>');
    }
    $add('</repositories>');

    $add('<sources>');
    foreach ($db->query('SELECT * FROM sources ORDER BY id')->fetchAll() as $s) {
        $add('  <source handle="' . $x($handle($s['gramps_id'])) . '" id="' . $x($s['gramps_id'])
            . '" change="' . $ts($s['updated_at']) . '">');
        if ($s['title'] !== '')       { $add('    <stitle>' . $x($s['title']) . '</stitle>'); }
        if ($s['author'] !== '')      { $add('    <sauthor>' . $x($s['author']) . '</sauthor>'); }
        if ($s['publication'] !== '') { $add('    <spubinfo>' . $x($s['publication']) . '</spubinfo>'); }
        if ($s['repository_id']) {
            $st = $db->prepare('SELECT gramps_id FROM repositories WHERE id = ?');
            $st->execute([$s['repository_id']]);
            $rg = $st->fetchColumn();
            if ($rg) {
                $add('    <reporef hlink="' . $x($handle((string)$rg)) . '"'
                    . ($s['call_number'] !== '' ? ' callno="' . $x($s['call_number']) . '"' : '')
                    . ($s['medium'] !== '' ? ' medium="' . $x($s['medium']) . '"' : '') . '/>');
            }
        }
        $add('  </source>');
    }
    $add('</sources>');

    // ------------------------------------------------------------------
    // ZITATE
    // ------------------------------------------------------------------
    $add('<citations>');
    foreach ($db->query('SELECT * FROM citations ORDER BY id')->fetchAll() as $c) {
        $add('  <citation handle="' . $x($handle($c['gramps_id'])) . '" id="' . $x($c['gramps_id'])
            . '" change="' . $ts($c['updated_at']) . '">');
        if ($c['page'] !== '') { $add('    <page>' . $x($c['page']) . '</page>'); }
        if ($c['confidence'] !== null) { $add('    <confidence>' . $x($c['confidence']) . '</confidence>'); }
        $addDateval($xmlDate($c['date_val'], $c['date_raw']));
        if ($c['source_id'] && isset($srcGid[(int)$c['source_id']])) {
            $add('    <sourceref hlink="' . $x($handle($srcGid[(int)$c['source_id']])) . '"/>');
        }
        if ($withMedia && $c['media_id'] && isset($objGid[(int)$c['media_id']])) {
            $add('    <objref hlink="' . $x($handle($objGid[(int)$c['media_id']])) . '"/>');
        }
        $add('  </citation>');
    }
    $add('</citations>');

    // ------------------------------------------------------------------
    // NOTIZEN
    // ------------------------------------------------------------------
    $add('<notes>');
    foreach ($db->query('SELECT * FROM notes ORDER BY id')->fetchAll() as $n) {
        $add('  <note handle="' . $x($handle($n['gramps_id'])) . '" id="' . $x($n['gramps_id'])
            . '" change="' . $ts($n['updated_at']) . '"'
            . ($n['note_type'] !== '' ? ' type="' . $x($n['note_type']) . '"' : '') . '>');
        $add('    <text>' . $x($n['text']) . '</text>');
        $add('  </note>');
    }
    $add('</notes>');

    // ------------------------------------------------------------------
    // MEDIEN (optional)
    // ------------------------------------------------------------------
    if ($withMedia) {
        $add('<objects>');
        foreach ($db->query('SELECT * FROM media ORDER BY id')->fetchAll() as $m) {
            $add('  <object handle="' . $x($handle($m['gramps_id'])) . '" id="' . $x($m['gramps_id'])
                . '" change="' . $ts($m['updated_at']) . '">');
            if ($m['file_name']) {
                $add('    <file src="' . $x($m['file_name']) . '"'
                    . ($m['mime_type'] ? ' mime="' . $x($m['mime_type']) . '"' : '')
                    . ' description="' . $x($m['title'] !== '' ? $m['title'] : $m['file_name']) . '"'
                    . ($m['checksum'] ? ' checksum="' . $x($m['checksum']) . '"' : '') . '/>');
            }
            $addDateval($xmlDate($m['date_val'], $m['date_raw']));
            $add('  </object>');
        }
        $add('</objects>');
    }

    // ------------------------------------------------------------------
    // SCHLAGWORTE
    // ------------------------------------------------------------------
    $tagLinks = [];
    foreach ($db->query('SELECT * FROM tag_links')->fetchAll() as $t) {
        $tagLinks[$t['ref_type'] . ':' . $t['ref_id']][] = $t['tag_id'];
    }
    $add('<tags>');
    foreach ($db->query('SELECT * FROM tags ORDER BY id')->fetchAll() as $t) {
        $add('  <tag handle="' . $x($handle($t['gramps_id'])) . '" id="' . $x($t['gramps_id']) . '"'
            . ($t['color'] !== '' ? ' color="' . $x($t['color']) . '"' : '') . '>');
        $add('    <name>' . $x($t['name']) . '</name>');
        $add('  </tag>');
    }
    $add('</tags>');

    // ------------------------------------------------------------------
    // PERSONEN
    // ------------------------------------------------------------------
    $namesByPerson = [];
    foreach ($db->query('SELECT * FROM person_names ORDER BY person_id, id')->fetchAll() as $n) {
        $namesByPerson[(int)$n['person_id']][] = $n;
    }
    $evByPerson = [];
    foreach ($db->query('SELECT * FROM event_participants')->fetchAll() as $r) {
        $evByPerson[(int)$r['person_id']][] = $r;
    }
    $childOf = [];
    foreach ($db->query('SELECT * FROM family_children')->fetchAll() as $r) {
        $childOf[(int)$r['child_id']][] = $r['family_id'];
    }
    $parentOf = [];
    foreach ($db->query('SELECT id, husband_id, wife_id FROM families')->fetchAll() as $f) {
        if ($f['husband_id']) { $parentOf[(int)$f['husband_id']][] = $f['id']; }
        if ($f['wife_id'])    { $parentOf[(int)$f['wife_id']][] = $f['id']; }
    }
    $citByPerson = [];
    foreach ($db->query('SELECT * FROM person_citations')->fetchAll() as $r) {
        $citByPerson[(int)$r['person_id']][] = $r['citation_id'];
    }
    $mediaByPerson = [];
    if ($withMedia) {
        foreach ($db->query('SELECT id, person_id FROM media WHERE person_id IS NOT NULL')->fetchAll() as $r) {
            $mediaByPerson[(int)$r['person_id']][] = (int)$r['id'];
        }
    }
    $noteLinksPerson = [];
    foreach ($db->query("SELECT * FROM note_links WHERE ref_type = 'person'")->fetchAll() as $r) {
        $noteLinksPerson[(int)$r['ref_id']][] = $r['note_id'];
    }
    $assocs = [];
    foreach ($db->query('SELECT * FROM person_associations')->fetchAll() as $r) {
        $assocs[(int)$r['person_id']][] = $r;
    }
    $attrsByPerson = [];
    foreach ($db->query("SELECT * FROM attributes WHERE ref_type = 'person'")->fetchAll() as $r) {
        $attrsByPerson[(int)$r['ref_id']][] = $r;
    }
    $urlsByPerson = [];
    foreach ($db->query("SELECT * FROM urls WHERE ref_type = 'person'")->fetchAll() as $r) {
        $urlsByPerson[(int)$r['ref_id']][] = $r;
    }
    $gidById = [];
    foreach ($db->query('SELECT id, gramps_id FROM people')->fetchAll() as $r) {
        $gidById[(int)$r['id']] = $r['gramps_id'];
    }
    $famGid = [];
    foreach ($db->query('SELECT id, gramps_id FROM families')->fetchAll() as $r) {
        $famGid[(int)$r['id']] = $r['gramps_id'];
    }
    $evtGid = [];
    foreach ($db->query('SELECT id, gramps_id FROM events')->fetchAll() as $r) {
        $evtGid[(int)$r['id']] = $r['gramps_id'];
    }
    $citGid = [];
    foreach ($db->query('SELECT id, gramps_id FROM citations')->fetchAll() as $r) {
        $citGid[(int)$r['id']] = $r['gramps_id'];
    }
    $noteGid = [];
    foreach ($db->query('SELECT id, gramps_id FROM notes')->fetchAll() as $r) {
        $noteGid[(int)$r['id']] = $r['gramps_id'];
    }
    $objGid = [];
    if ($withMedia) {
        foreach ($db->query('SELECT id, gramps_id FROM media')->fetchAll() as $r) {
            $objGid[(int)$r['id']] = $r['gramps_id'];
        }
    }

    $add('<people>');
    foreach ($db->query('SELECT * FROM people ORDER BY id')->fetchAll() as $p) {
        $pid = (int)$p['id'];
        $add('  <person handle="' . $x($handle($p['gramps_id'])) . '" id="' . $x($p['gramps_id'])
            . '" change="' . $ts($p['updated_at']) . '">');
        $add('    <gender>' . $x($p['sex']) . '</gender>');

        // Namen: person_names, sonst Hauptdaten
        $names = $namesByPerson[$pid] ?? [];
        if (!$names) {
            $names = [[
                'name_type' => 'Birth Name', 'given_names' => $p['given_name'], 'surname' => $p['surname'],
                'prefix' => $p['prefix'], 'suffix' => '', 'family_nick' => '', 'patronymic' => '', 'title' => '',
            ]];
        }
        foreach ($names as $n) {
            $add('    <name type="' . $x($n['name_type'] !== '' ? $n['name_type'] : 'Birth Name') . '">');
            if ($n['given_names'] !== '') { $add('      <first>' . $x($n['given_names']) . '</first>'); }
            if ($n['surname'] !== '')     { $add('      <surname>' . $x($n['surname']) . '</surname>'); }
            if ($n['prefix'] !== '')      { $add('      <prefix>' . $x($n['prefix']) . '</prefix>'); }
            if ($n['suffix'] !== '')      { $add('      <suffix>' . $x($n['suffix']) . '</suffix>'); }
            if ($n['family_nick'] !== '') { $add('      <famnick>' . $x($n['family_nick']) . '</famnick>'); }
            if ($n['patronymic'] !== '')  { $add('      <patronymic>' . $x($n['patronymic']) . '</patronymic>'); }
            if ($n['title'] !== '')       { $add('      <title>' . $x($n['title']) . '</title>'); }
            $add('    </name>');
        }

        foreach ($evByPerson[$pid] ?? [] as $r) {
            if (isset($evtGid[(int)$r['event_id']])) {
                $add('    <eventref hlink="' . $x($handle($evtGid[(int)$r['event_id']])) . '"'
                    . ($r['role'] !== '' ? ' role="' . $x($r['role']) . '"' : '') . '/>');
            }
        }
        foreach ($childOf[$pid] ?? [] as $fid) {
            if (isset($famGid[$fid])) {
                $add('    <childof hlink="' . $x($handle($famGid[$fid])) . '"/>');
            }
        }
        foreach ($parentOf[$pid] ?? [] as $fid) {
            if (isset($famGid[$fid])) {
                $add('    <parentin hlink="' . $x($handle($famGid[$fid])) . '"/>');
            }
        }
        foreach ($citByPerson[$pid] ?? [] as $cid) {
            if (isset($citGid[$cid])) {
                $add('    <citationref hlink="' . $x($handle($citGid[$cid])) . '"/>');
            }
        }
        foreach ($mediaByPerson[$pid] ?? [] as $mid) {
            if (isset($objGid[$mid])) {
                $add('    <objref hlink="' . $x($handle($objGid[$mid])) . '"/>');
            }
        }
        foreach ($noteLinksPerson[$pid] ?? [] as $nid) {
            if (isset($noteGid[$nid])) {
                $add('    <noteref hlink="' . $x($handle($noteGid[$nid])) . '"/>');
            }
        }
        foreach ($assocs[$pid] ?? [] as $a) {
            if (isset($gidById[(int)$a['other_id']])) {
                $add('    <assoc hlink="' . $x($handle($gidById[(int)$a['other_id']])) . '"'
                    . ($a['assoc_type'] !== '' ? ' type="' . $x($a['assoc_type']) . '"' : '') . '/>');
            }
        }
        foreach ($attrsByPerson[$pid] ?? [] as $a) {
            $add('    <attribute type="' . $x($a['attr_type']) . '"'
                . ($a['attr_value'] !== null ? ' value="' . $x($a['attr_value']) . '"' : '') . '/>');
        }
        foreach ($urlsByPerson[$pid] ?? [] as $u) {
            $add('    <url href="' . $x($u['href']) . '"'
                . ($u['link_type'] !== '' ? ' type="' . $x($u['link_type']) . '"' : '')
                . ($u['description'] !== null ? ' description="' . $x($u['description']) . '"' : '') . '/>');
        }
        $add('  </person>');
    }
    $add('</people>');

    // ------------------------------------------------------------------
    // FAMILIEN
    // ------------------------------------------------------------------
    $add('<families>');
    foreach ($db->query('SELECT * FROM families ORDER BY id')->fetchAll() as $f) {
        $fid = (int)$f['id'];
        $add('  <family handle="' . $x($handle($f['gramps_id'])) . '" id="' . $x($f['gramps_id'])
            . '" change="' . $ts($f['updated_at']) . '">');
        if ($f['rel_type'] !== '' || $f['marriage_date']) {
            $add('    <rel type="' . $x($f['rel_type']) . '"'
                . ($f['marriage_date'] ? ' date="' . $x($f['marriage_date']) . '"' : '') . '/>');
        }
        if ($f['husband_id'] && isset($gidById[(int)$f['husband_id']])) {
            $add('    <father hlink="' . $x($handle($gidById[(int)$f['husband_id']])) . '"/>');
        }
        if ($f['wife_id'] && isset($gidById[(int)$f['wife_id']])) {
            $add('    <mother hlink="' . $x($handle($gidById[(int)$f['wife_id']])) . '"/>');
        }
        $st = $db->prepare('SELECT child_id FROM family_children WHERE family_id = ? ORDER BY child_id');
        $st->execute([$fid]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $cid) {
            if (isset($gidById[(int)$cid])) {
                $add('    <childref hlink="' . $x($handle($gidById[(int)$cid])) . '"/>');
            }
        }
        $add('  </family>');
    }
    $add('</families>');

    $add('</database>');

    return implode("\n", $lines) . "\n";
}