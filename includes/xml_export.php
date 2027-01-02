<?php
/**
 * Gramps-XML-Export als Funktion: schreibt die Datenbank im
 * Gramps-XML-Format (Schema http://gramps-project.org/xml/1.7.1/).
 *
 * Wird von exportxml.php (Download/CLI) und von der WebSync-API
 * (includes/websync_api.php, Endpoint /exporters/gramps/file) genutzt.
 *
 * Die Ausgabe folgt exakt der Reihenfolge und Schreibweise von
 * Gramps 6.0.8 (plugins/export/exportxml.py):
 *  - Element-Reihenfolge pro Objekt wie in write_person/write_family/...
 *  - write_line-Semantik: Element nur bei nicht-leerem Wert; ausgenommen
 *    stitle, confidence, gender, event-type und note-type (immer).
 *  - Datums-Art (val/span/range/str), Typ und Qualitaet werden aus den
 *    Spalten date_kind/date_type/date_quality rekonstruiert.
 *  - Tags im Gramps-6-Format (nur Attribute, self-closing, ohne id).
 *
 * Handle-Konvention: Gramps schreibt im XML handle="_" + Handle (der "_"
 * kommt beim Import wieder weg). Fuer Objekte, deren Desktop-Handle in
 * sync_handles aufgezeichnet ist (Sync-Upload oder Import), wird dieses
 * verwendet; sonst faellt der Export auf "_" + gramps_id zurueck.
 */

function grampsweb_export_xml(PDO $db, bool $withMedia = false, $out = null, array $mediaPathMap = []): string
{
    // Die Verknuepfungs-Maps (Tags, Notizen, Zitate, Attribute) brauchen
    // Speicher; grossere Baeume sonst nicht schaffen.
    @ini_set('memory_limit', '768M');

    // Zeilen doppelt (numerisch + Assoziativ) halten nur die Haelfte des
    // Speichers, wenn wir ausschliesslich Assoziativ abfragen.
    $prevMode = $db->getAttribute(PDO::ATTR_DEFAULT_FETCH_MODE);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    // ------------------------------------------------------------------
    // Hilfsfunktionen
    // ------------------------------------------------------------------
    $x = static fn($s): string => htmlspecialchars((string)$s, ENT_QUOTES | ENT_XML1, 'UTF-8');

    // Gespeicherte Desktop-Handles (gramps_id => Handle, ohne "_"-Praefix).
    $handleMap = [];
    try {
        foreach ($db->query('SELECT gramps_id, handle FROM sync_handles') as $r) {
            $h = str_replace('_', '', (string)$r['handle']);
            if ($h !== '') {
                $handleMap[(string)$r['gramps_id']] = $h;
            }
        }
    } catch (PDOException $e) {
        // Tabelle fehlt (sehr alte Installation) — Fallback unten greifen.
    }
    $handle = static function (string $gid) use ($handleMap): string {
        return '_' . ($handleMap[$gid] ?? $gid);
    };
    $ts = static function (?string $dt): string {
        $t = $dt ? strtotime($dt) : 0;
        return (string)($t > 0 ? $t : time());
    };

    $lines = [];
    $add = static function (string $l) use (&$lines, $out): void {
        if ($out !== null) {
            fwrite($out, $l . "\n");
        } else {
            $lines[] = $l;
        }
    };

    // ------------------------------------------------------------------
    // Datum: schreibt dateval / datespan / daterange / datestr genau so,
    // wie es Gramps 6 tut. Der Import hat aus dem Dateobjekt Typ
    // (about/before/after/...), Qualitaet (estimated/calculated) und Art
    // (val/span/range/str) getrennt gespeichert.
    // ------------------------------------------------------------------
    $writeDate = static function (
        ?string $dateVal,
        ?string $dateRaw,
        ?string $dType = null,
        ?string $dQuality = null,
        ?string $dKind = null
    ) use ($add, $x): void {
        $raw  = trim((string)$dateRaw);
        $type = trim((string)$dType);
        $qual = trim((string)$dQuality);
        $kind = trim((string)$dKind);

        if ($raw === '' && $dateVal === null && $kind === '') {
            return;
        }
        // Altbestand ohne kind-Spalte: Art aus den Werten ableiten.
        if ($kind === '') {
            if ($dateVal !== null
                && ($raw === '' || preg_match('/^(ca\. |vor |nach |berechnet |interpretiert |alternative )?\?*\d/', $raw))) {
                $kind = 'val';
            } elseif (strpos($raw, ' – ') !== false) {
                $kind = 'span';
            } elseif ($raw !== '') {
                $kind = 'str';
            }
        }

        $qAttr = ($qual === 'estimated' || $qual === 'calculated')
            ? ' quality="' . $x($qual) . '"'
            : '';
        $tAttr = $type !== '' ? ' type="' . $x($type) . '"' : '';

        if ($kind === 'val') {
            $val = $raw;
            // Vom Import gesetzten Textprefix wieder entfernen, damit
            // Gramps den Wert korrekt neu prefixt. Nur wenn der Rest wie
            // ein ISO-Wert beginnt ("1865", "1865-05", "?1865").
            $prefixes = [
                'ca. ', 'vor ', 'nach ', 'berechnet ', 'interpretiert ', 'alternative ',
            ];
            foreach ($prefixes as $p) {
                $plen = strlen($p);
                if (strncmp($val, $p, $plen) === 0
                    && preg_match('/^\?*\d/', substr($val, $plen))) {
                    $val = trim(substr($val, $plen));
                    break;
                }
            }
            if ($val === '' && $dateVal !== null) {
                $val = (string)$dateVal;
            }
            if ($val === '') {
                return;
            }
            $add('  <dateval val="' . $x($val) . '"' . $tAttr . $qAttr . '/>');
            return;
        }
        if ($kind === 'span' || $kind === 'range') {
            $parts = explode(' – ', $raw, 2);
            $start = trim($parts[0]);
            $stop  = isset($parts[1]) ? trim($parts[1]) : '';
            if ($start === '' && $dateVal !== null) {
                $start = (string)$dateVal;
            }
            $tag = $kind === 'span' ? 'datespan' : 'daterange';
            $add('  <' . $tag . ' start="' . $x($start) . '" stop="' . $x($stop) . '"' . $tAttr . $qAttr . '/>');
            return;
        }
        // str (MOD_TEXTONLY)
        if ($raw !== '') {
            $add('  <datestr val="' . $x($raw) . '"/>');
        }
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
    // ID -> gramps_id und ID -> Handle Zuordnungen (für Referenzen)
    // ------------------------------------------------------------------
    $gid = [
        'person' => [], 'family' => [], 'event' => [], 'place' => [],
        'repository' => [], 'source' => [], 'citation' => [], 'note' => [], 'object' => [],
    ];
    foreach (['people' => 'person', 'families' => 'family', 'events' => 'event',
              'places' => 'place', 'repositories' => 'repository', 'sources' => 'source',
              'citations' => 'citation', 'notes' => 'note', 'media' => 'object'] as $tbl => $typ) {
        foreach ($db->query("SELECT id, gramps_id FROM $tbl")->fetchAll() as $r) {
            $gid[$typ][(int)$r['id']] = (string)$r['gramps_id'];
        }
    }
    $hFor = static function (string $type, $id) use ($gid, $handle): ?string {
        $id = (int)$id;
        return isset($gid[$type][$id]) ? $handle($gid[$type][$id]) : null;
    };

    // Tags: Gramps-6-Handles aus sync_handle (gramps_id kann leer sein).
    $tagHandleById = [];
    foreach ($db->query('SELECT id, gramps_id, sync_handle, change_ts FROM tags')->fetchAll() as $t) {
        $h = (string)$t['sync_handle'];
        if ($h === '') {
            $h = (string)$t['gramps_id'];
        }
        // Altbestand kann sync_handle mit "_"-Praefix enthalten; $handle()
        // haengt den "_" selbst an. Sonst entstuende "__handle".
        $h = ltrim($h, '_');
        if ($h !== '') {
            $tagHandleById[(int)$t['id']] = [
                'handle' => $handle($h),
                'change' => $t['change_ts'] !== null ? (string)$t['change_ts'] : (string)time(),
            ];
        }
    }

    // ------------------------------------------------------------------
    // Verknuepfungs-Maps (Reihenfolge = Dokumentreihenfolge via ord)
    // ------------------------------------------------------------------
    $tagByRef = [];
    foreach ($db->query('SELECT ref_type, ref_id, tag_id FROM tag_links ORDER BY ref_type, ref_id, ord, tag_id')->fetchAll() as $r) {
        $tagByRef[$r['ref_type'] . ':' . $r['ref_id']][] = (int)$r['tag_id'];
    }
    $noteByRef = [];
    foreach ($db->query('SELECT ref_type, ref_id, note_id FROM note_links ORDER BY ref_type, ref_id, ord, note_id')->fetchAll() as $r) {
        $noteByRef[$r['ref_type'] . ':' . $r['ref_id']][] = (int)$r['note_id'];
    }
    $citByPerson = [];
    foreach ($db->query('SELECT person_id, citation_id FROM person_citations ORDER BY person_id, ord, citation_id')->fetchAll() as $r) {
        $citByPerson[(int)$r['person_id']][] = (int)$r['citation_id'];
    }
    $nameCits = [];
    foreach ($db->query('SELECT name_id, citation_id FROM name_citations ORDER BY name_id, ord, citation_id')->fetchAll() as $r) {
        $nameCits[(int)$r['name_id']][] = (int)$r['citation_id'];
    }
    $famCits = [];
    foreach ($db->query('SELECT family_id, citation_id FROM family_citations ORDER BY family_id, ord, citation_id')->fetchAll() as $r) {
        $famCits[(int)$r['family_id']][] = (int)$r['citation_id'];
    }
    $plcCits = [];
    foreach ($db->query('SELECT place_id, citation_id FROM place_citations ORDER BY place_id, ord, citation_id')->fetchAll() as $r) {
        $plcCits[(int)$r['place_id']][] = (int)$r['citation_id'];
    }
    $evtCits = [];
    foreach ($db->query('SELECT event_id, citation_id FROM event_citations ORDER BY event_id, ord, citation_id')->fetchAll() as $r) {
        $evtCits[(int)$r['event_id']][] = (int)$r['citation_id'];
    }
    // citationref-Kinder innerhalb eines <childref> (sehr selten).
    $childrefCits = [];
    try {
        foreach ($db->query('SELECT family_id, child_id, citation_id FROM childref_citations ORDER BY family_id, child_id, ord, id')->fetchAll() as $r) {
            $childrefCits[(int)$r['family_id']][(int)$r['child_id']][] = (int)$r['citation_id'];
        }
    } catch (PDOException $e) {
        // Tabelle fehlt (Daten vor dem zugehoerigen Import) — Fallback unten.
    }
    $srcRepos = [];
    foreach ($db->query('SELECT source_id, repo_id, callno, medium FROM source_repositories ORDER BY source_id, ord, id')->fetchAll() as $r) {
        $srcRepos[(int)$r['source_id']][] = $r;
    }
    $placeLocs = [];
    foreach ($db->query('SELECT place_id, street, locality, city, parish, county, state, country, postal, phone FROM place_locations ORDER BY place_id, ord, id')->fetchAll() as $r) {
        $placeLocs[(int)$r['place_id']][] = $r;
    }
    // Enclosures in Dokumentreihenfolge (mehrfach moeglich, sogar doppelt).
    $placeParents = [];
    try {
        foreach ($db->query('SELECT place_id, parent_place_id FROM place_parents ORDER BY place_id, ord, id')->fetchAll() as $r) {
            $placeParents[(int)$r['place_id']][] = (int)$r['parent_place_id'];
        }
    } catch (PDOException $e) {
        // Tabelle fehlt (Daten vor dem zugehoerigen Import) — Fallback unten.
    }
    // parentin-Verweise in Dokumentreihenfolge (der Desktop exportiert sie
    // in der Reihenfolge des Dokuments, nicht nach Familien-id).
    $personParentins = [];
    try {
        foreach ($db->query('SELECT person_id, family_id FROM person_parentins ORDER BY person_id, ord, id')->fetchAll() as $r) {
            $personParentins[(int)$r['person_id']][] = (int)$r['family_id'];
        }
    } catch (PDOException $e) {
        // Tabelle fehlt (Daten vor dem zugehoerigen Import) — Fallback unten.
    }
    $evByPerson = [];
    foreach ($db->query('SELECT person_id, event_id, role, priv FROM event_participants ORDER BY person_id, ord, event_id')->fetchAll() as $r) {
        $evByPerson[(int)$r['person_id']][] = $r;
    }
    $evFam = [];
    foreach ($db->query('SELECT family_id, event_id, role FROM event_families ORDER BY family_id, ord, event_id')->fetchAll() as $r) {
        $evFam[(int)$r['family_id']][] = $r;
    }
    $childOf = [];
    foreach ($db->query('SELECT child_id, family_id FROM family_children ORDER BY child_id, ord_childof, family_id')->fetchAll() as $r) {
        $childOf[(int)$r['child_id']][] = (int)$r['family_id'];
    }
    $famChildren = [];
    foreach ($db->query('SELECT family_id, child_id, priv FROM family_children ORDER BY family_id, ord_childref, child_id')->fetchAll() as $r) {
        $famChildren[(int)$r['family_id']][] = ['child_id' => (int)$r['child_id'], 'priv' => (int)$r['priv']];
    }
    $parentOf = [];
    foreach ($db->query('SELECT id, husband_id, wife_id FROM families ORDER BY id')->fetchAll() as $f) {
        if ($f['husband_id']) { $parentOf[(int)$f['husband_id']][] = (int)$f['id']; }
        if ($f['wife_id'])    { $parentOf[(int)$f['wife_id']][] = (int)$f['id']; }
    }
    $assocs = [];
    foreach ($db->query('SELECT person_id, other_id, assoc_type FROM person_associations ORDER BY person_id, ord, other_id')->fetchAll() as $r) {
        $assocs[(int)$r['person_id']][] = $r;
    }
    $attrsByRef = [];
    foreach ($db->query('SELECT id, ref_type, ref_id, attr_type, attr_value FROM attributes ORDER BY ref_type, ref_id, id')->fetchAll() as $r) {
        $attrsByRef[$r['ref_type'] . ':' . $r['ref_id']][] = $r;
    }
    $urlsByRef = [];
    foreach ($db->query('SELECT ref_type, ref_id, href, link_type, description FROM urls ORDER BY ref_type, ref_id, id')->fetchAll() as $r) {
        $urlsByRef[$r['ref_type'] . ':' . $r['ref_id']][] = $r;
    }
    $namesByPerson = [];
    foreach ($db->query('SELECT * FROM person_names ORDER BY person_id, is_primary DESC, id')->fetchAll() as $n) {
        $namesByPerson[(int)$n['person_id']][] = $n;
    }
    // Mehrere Nachnamen pro Name (surname_list); leer = Fallback auf
    // person_names-Spalten (single surname).
    $surnamesByName = [];
    foreach ($db->query('SELECT * FROM person_name_surnames ORDER BY name_id, ord, id')->fetchAll() as $sn) {
        $surnamesByName[(int)$sn['name_id']][] = $sn;
    }
    $altNames = [];
    foreach ($db->query('SELECT * FROM place_alt_names ORDER BY place_id, id')->fetchAll() as $a) {
        $altNames[(int)$a['place_id']][] = $a;
    }
    $mediaByPerson = [];
    if ($withMedia) {
        foreach ($db->query('SELECT id, person_id FROM media WHERE person_id IS NOT NULL')->fetchAll() as $r) {
            $mediaByPerson[(int)$r['person_id']][] = (int)$r['id'];
        }
    }
    // <objref>-Medienverweise in Dokumentreihenfolge (object_objrefs). Die
    // Tabelle kann in einer sehr alten Installation fehlen; dann greifen die
    // Fallbacks (media.person_id / citations.media_id).
    $objrefs = [];
    try {
        foreach ($db->query('SELECT obj_type, obj_id, media_id, priv FROM object_objrefs ORDER BY obj_type, obj_id, ord, id')->fetchAll() as $r) {
            $objrefs[$r['obj_type'] . ':' . (int)$r['obj_id']][] = [
                'media_id' => (int)$r['media_id'],
                'priv'     => (int)$r['priv'],
            ];
        }
    } catch (PDOException $e) {
        // Tabelle existiert nicht — Fallbacks unten uebernehmen.
    }

    // ------------------------------------------------------------------
    // Kleine Ausgabehelfer
    // ------------------------------------------------------------------
    $emitTagRefs = static function (string $key) use ($tagByRef, $tagHandleById, $add, $x): void {
        foreach ($tagByRef[$key] ?? [] as $tid) {
            if (isset($tagHandleById[$tid])) {
                $add('    <tagref hlink="' . $x($tagHandleById[$tid]['handle']) . '"/>');
            }
        }
    };
    $emitNoteRefs = static function (string $key) use ($noteByRef, $gid, $handle, $add, $x): void {
        foreach ($noteByRef[$key] ?? [] as $nid) {
            $h = isset($gid['note'][$nid]) ? $handle($gid['note'][$nid]) : null;
            if ($h !== null) {
                $add('    <noteref hlink="' . $x($h) . '"/>');
            }
        }
    };
    $emitCitRefs = static function (array $list, array $gidCit, $handle, $add, $x): void {
        foreach ($list as $cid) {
            if (isset($gidCit[$cid])) {
                $add('    <citationref hlink="' . $x($handle($gidCit[$cid])) . '"/>');
            }
        }
    };
    // <objref> ausgeben fuer alle Objekttypen. $fallback = Alt-Verlinkung
    // (media.person_id / citations.media_id) fuer alte Datenbankzustaende,
    // in denen object_objrefs noch leer ist.
    $emitObjRefs = static function (string $key, array $fallback, $hFor, $add, $x, bool $withMedia) use ($objrefs): void {
        if (!$withMedia) {
            return;
        }
        $list = $objrefs[$key] ?? [];
        if ($list === []) {
            $list = array_map(
                static fn($mid): array => ['media_id' => (int)$mid, 'priv' => 0],
                $fallback
            );
        }
        foreach ($list as $o) {
            $mh = $hFor('object', $o['media_id']);
            if ($mh !== null) {
                $add('    <objref hlink="' . $x($mh) . '"'
                    . ($o['priv'] === 1 ? ' priv="1"' : '') . '/>');
            }
        }
    };
    // Attribute (person/family/event): <attribute type value/> bzw. mit
    // noteref-Kindern. value-Attribut immer setzen (Gramps tut das auch).
    $emitAttrs = static function (string $key, array $noteByRef, array $gidNote, $handle, $add, $x) use ($attrsByRef): void {
        foreach ($attrsByRef[$key] ?? [] as $a) {
            $val = $a['attr_value'] !== null ? (string)$a['attr_value'] : '';
            $open = '    <attribute type="' . $x($a['attr_type']) . '" value="' . $x($val) . '"';
            $aNotes = $noteByRef['attribute:' . (int)$a['id']] ?? [];
            if ($aNotes === []) {
                $add($open . '/>');
            } else {
                $add($open . '>');
                foreach ($aNotes as $nid) {
                    if (isset($gidNote[$nid])) {
                        $add('      <noteref hlink="' . $x($handle($gidNote[$nid])) . '"/>');
                    }
                }
                $add('    </attribute>');
            }
        }
    };
    $emitUrls = static function (string $key, array $urlsByRef, $add, $x): void {
        foreach ($urlsByRef[$key] ?? [] as $u) {
            $add('    <url href="' . $x($u['href']) . '"'
                . ($u['link_type'] !== '' ? ' type="' . $x($u['link_type']) . '"' : '')
                . ($u['description'] !== null && $u['description'] !== '' ? ' description="' . $x($u['description']) . '"' : '')
                . '/>');
        }
    };

    // ------------------------------------------------------------------
    // SCHLAGWORTE (Gramps 6: nur Attribute, self-closing, ohne id)
    // ------------------------------------------------------------------
    $add('<tags>');
    foreach ($db->query('SELECT id, name, color, priority, sync_handle, gramps_id, change_ts FROM tags ORDER BY id')->fetchAll() as $t) {
        if (!isset($tagHandleById[(int)$t['id']])) {
            continue;
        }
        $info = $tagHandleById[(int)$t['id']];
        $add('  <tag handle="' . $x($info['handle']) . '"'
            . ' change="' . $x($info['change']) . '"'
            . ' name="' . $x($t['name']) . '"'
            . ' color="' . $x($t['color']) . '"'
            . ' priority="' . (int)($t['priority'] ?? 0) . '"/>');
    }
    $add('</tags>');

    // ------------------------------------------------------------------
    // ORTE
    // ------------------------------------------------------------------
    $add('<places>');
    foreach ($db->query('SELECT * FROM places ORDER BY id')->fetchAll() as $p) {
        $pid = (int)$p['id'];
        // type-Attribut IMMER schreiben (auch leer) — so macht es Gramps.
        $add('  <placeobj handle="' . $x($handle($p['gramps_id'])) . '" id="' . $x($p['gramps_id'])
            . '" change="' . $ts($p['updated_at']) . '"'
            . ' type="' . $x($p['place_type']) . '">');
        if ($p['title'] !== '') {
            $add('    <ptitle>' . $x($p['title']) . '</ptitle>');
        }
        $add('    <pname value="' . $x($p['name']) . '"/>');
        foreach ($altNames[$pid] ?? [] as $a) {
            if ($a['date_raw'] !== '') {
                $add('    <pname value="' . $x($a['name']) . '"'
                    . ($a['lang'] !== '' ? ' lang="' . $x($a['lang']) . '"' : '') . '>');
                $writeDate(null, $a['date_raw']);
                $add('    </pname>');
            } else {
                $add('    <pname value="' . $x($a['name']) . '"'
                    . ($a['lang'] !== '' ? ' lang="' . $x($a['lang']) . '"' : '') . '/>');
            }
        }
        if (($p['latitude'] !== null && $p['latitude'] !== '')
            || ($p['longitude'] !== null && $p['longitude'] !== '')) {
            $add('    <coord long="' . $x($p['longitude']) . '" lat="' . $x($p['latitude']) . '"/>');
        }
        $prefs = $placeParents[$pid] ?? [];
        if ($prefs === [] && $p['parent_id']) {
            $prefs = [(int)$p['parent_id']];
        }
        foreach ($prefs as $ppid) {
            $ph = $hFor('place', $ppid);
            if ($ph !== null) {
                $add('    <placeref hlink="' . $x($ph) . '"/>');
            }
        }
        foreach ($placeLocs[$pid] ?? [] as $loc) {
            $attrs = [];
            foreach (['street', 'locality', 'city', 'parish', 'county', 'state', 'country', 'postal', 'phone'] as $f) {
                if ($loc[$f] !== '') {
                    $attrs[] = $f . '="' . $x($loc[$f]) . '"';
                }
            }
            $add('    <location' . ($attrs !== '' ? ' ' . implode(' ', $attrs) : '') . '/>');
        }
        $emitObjRefs('place:' . $pid, [], $hFor, $add, $x, $withMedia);
        $emitUrls('place:' . $pid, $urlsByRef, $add, $x);
        $emitNoteRefs('place:' . $pid);
        $emitCitRefs($plcCits[$pid] ?? [], $gid['citation'], $handle, $add, $x);
        $emitTagRefs('place:' . $pid);
        $add('  </placeobj>');
    }
    $add('</places>');

    // ------------------------------------------------------------------
    // EREIGNISSE
    // ------------------------------------------------------------------
    $add('<events>');
    foreach ($db->query('SELECT * FROM events ORDER BY id')->fetchAll() as $e) {
        $eid = (int)$e['id'];
        $add('  <event handle="' . $x($handle($e['gramps_id'])) . '" id="' . $x($e['gramps_id'])
            . '" change="' . $ts($e['updated_at']) . '"'
            . (isset($e['priv']) && (int)$e['priv'] === 1 ? ' priv="1"' : '') . '>');
        // type-Element IMMER schreiben (Gramps tut das ebenfalls).
        $add('    <type>' . $x($e['event_type']) . '</type>');
        $writeDate($e['date_val'], $e['date_raw'], $e['date_type'] ?? null, $e['date_quality'] ?? null, $e['date_kind'] ?? null);
        if ($e['place_id']) {
            $ph = $hFor('place', $e['place_id']);
            if ($ph !== null) {
                $add('    <place hlink="' . $x($ph) . '"/>');
            }
        }
        if ($e['description'] !== '') {
            $add('    <description>' . $x($e['description']) . '</description>');
        }
        $emitAttrs('event:' . $eid, $noteByRef, $gid['note'], $handle, $add, $x);
        $emitNoteRefs('event:' . $eid);
        $emitCitRefs($evtCits[$eid] ?? [], $gid['citation'], $handle, $add, $x);
        $emitObjRefs('event:' . $eid, [], $hFor, $add, $x, $withMedia);
        $emitTagRefs('event:' . $eid);
        $add('  </event>');
    }
    $add('</events>');

    // ------------------------------------------------------------------
    // REPOSITORIES
    // ------------------------------------------------------------------
    $add('<repositories>');
    foreach ($db->query('SELECT * FROM repositories ORDER BY id')->fetchAll() as $r) {
        $rid = (int)$r['id'];
        $add('  <repository handle="' . $x($handle($r['gramps_id'])) . '" id="' . $x($r['gramps_id'])
            . '" change="' . $ts($r['updated_at']) . '">');
        // rname und type nur bei nicht-leerem Wert (write_line-Semantik).
        if ($r['name'] !== '') {
            $add('    <rname>' . $x($r['name']) . '</rname>');
        }
        if ($r['repo_type'] !== '') {
            $add('    <type>' . $x($r['repo_type']) . '</type>');
        }
        $addrFields = ['street', 'locality', 'city', 'county', 'state', 'country', 'postal', 'phone'];
        // has_address markiert ein leeres <address>-Element (Gramps schreibt
        // das auch); ohne Felder allein nicht rekonstruierbar.
        $hasAddr = isset($r['has_address']) && (int)$r['has_address'] === 1;
        if (!$hasAddr) {
            foreach ($addrFields as $f) {
                if ($r['addr_' . $f] !== '') {
                    $hasAddr = true;
                    break;
                }
            }
        }
        if ($hasAddr) {
            $add('    <address>');
            foreach ($addrFields as $f) {
                if ($r['addr_' . $f] !== '') {
                    $add('      <' . $f . '>' . $x($r['addr_' . $f]) . '</' . $f . '>');
                }
            }
            $add('    </address>');
        }
        $emitUrls('repository:' . $rid, $urlsByRef, $add, $x);
        $emitNoteRefs('repository:' . $rid);
        $emitObjRefs('repository:' . $rid, [], $hFor, $add, $x, $withMedia);
        $emitTagRefs('repository:' . $rid);
        $add('  </repository>');
    }
    $add('</repositories>');

    // ------------------------------------------------------------------
    // QUELLEN
    // ------------------------------------------------------------------
    $add('<sources>');
    foreach ($db->query('SELECT * FROM sources ORDER BY id')->fetchAll() as $s) {
        $sid = (int)$s['id'];
        $add('  <source handle="' . $x($handle($s['gramps_id'])) . '" id="' . $x($s['gramps_id'])
            . '" change="' . $ts($s['updated_at']) . '">');
        // stitle IMMER schreiben (write_force_line), auch wenn leer.
        $add('    <stitle>' . $x($s['title']) . '</stitle>');
        if ($s['author'] !== '')      { $add('    <sauthor>' . $x($s['author']) . '</sauthor>'); }
        if ($s['publication'] !== '') { $add('    <spubinfo>' . $x($s['publication']) . '</spubinfo>'); }
        if ($s['abbrev'] !== '')      { $add('    <sabbrev>' . $x($s['abbrev']) . '</sabbrev>'); }
        $emitNoteRefs('source:' . $sid);
        $emitObjRefs('source:' . $sid, [], $hFor, $add, $x, $withMedia);
        // srcattribute: self-closing, value-Attribut immer.
        foreach ($attrsByRef['source:' . $sid] ?? [] as $a) {
            $val = $a['attr_value'] !== null ? (string)$a['attr_value'] : '';
            $add('    <srcattribute type="' . $x($a['attr_type']) . '" value="' . $x($val) . '"/>');
        }
        // reporefs: alle Verweise in Dokumentreihenfolge.
        foreach ($srcRepos[$sid] ?? [] as $rr) {
            $rh = $hFor('repository', $rr['repo_id']);
            if ($rh !== null) {
                $add('    <reporef hlink="' . $x($rh) . '"'
                    . ($rr['callno'] !== '' ? ' callno="' . $x($rr['callno']) . '"' : '')
                    . ($rr['medium'] !== '' ? ' medium="' . $x($rr['medium']) . '"' : '')
                    . '/>');
            }
        }
        $emitTagRefs('source:' . $sid);
        $add('  </source>');
    }
    $add('</sources>');

    // ------------------------------------------------------------------
    // ZITATE
    // ------------------------------------------------------------------
    $add('<citations>');
    foreach ($db->query('SELECT * FROM citations ORDER BY id')->fetchAll() as $c) {
        $cid = (int)$c['id'];
        $add('  <citation handle="' . $x($handle($c['gramps_id'])) . '" id="' . $x($c['gramps_id'])
            . '" change="' . $ts($c['updated_at']) . '"'
            . (isset($c['priv']) && (int)$c['priv'] === 1 ? ' priv="1"' : '') . '>');
        $writeDate($c['date_val'], $c['date_raw'], $c['date_type'] ?? null, $c['date_quality'] ?? null, $c['date_kind'] ?? null);
        if ($c['page'] !== '') { $add('    <page>' . $x($c['page']) . '</page>'); }
        // confidence IMMER schreiben (write_line_always).
        $add('    <confidence>' . (int)($c['confidence'] ?? 0) . '</confidence>');
        $emitNoteRefs('citation:' . $cid);
        $emitObjRefs('citation:' . $cid, $c['media_id'] ? [(int)$c['media_id']] : [], $hFor, $add, $x, $withMedia);
        foreach ($attrsByRef['citation:' . $cid] ?? [] as $a) {
            $val = $a['attr_value'] !== null ? (string)$a['attr_value'] : '';
            $add('    <srcattribute type="' . $x($a['attr_type']) . '" value="' . $x($val) . '"/>');
        }
        if ($c['source_id']) {
            $sh = $hFor('source', $c['source_id']);
            if ($sh !== null) {
                $add('    <sourceref hlink="' . $x($sh) . '"/>');
            }
        }
        $emitTagRefs('citation:' . $cid);
        $add('  </citation>');
    }
    $add('</citations>');

    // ------------------------------------------------------------------
    // NOTIZEN
    // ------------------------------------------------------------------
    $add('<notes>');
    foreach ($db->query('SELECT * FROM notes ORDER BY id')->fetchAll() as $n) {
        $nid = (int)$n['id'];
        // type-Attribut IMMER setzen ("General" = NoteType._DEFAULT).
        $noteType = $n['note_type'] !== '' ? $n['note_type'] : 'General';
        $add('  <note handle="' . $x($handle($n['gramps_id'])) . '" id="' . $x($n['gramps_id'])
            . '" change="' . $ts($n['updated_at']) . '"'
            . ' type="' . $x($noteType) . '"'
            . ($n['format'] !== '' ? ' format="' . $x($n['format']) . '"' : '')
            . '>');
        if ($n['text'] !== '') {
            $add('    <text>' . $x($n['text']) . '</text>');
        }
        // Styles: JSON [{name, value, ranges:[[start,end]]}]
        if (!empty($n['styles'])) {
            $styles = json_decode((string)$n['styles'], true);
            if (is_array($styles)) {
                foreach ($styles as $st) {
                    $name = (string)($st['name'] ?? '');
                    $value = isset($st['value']) ? (string)$st['value'] : '';
                    $add('    <style name="' . $x($name) . '"'
                        . ($value !== '' ? ' value="' . $x($value) . '"' : '') . '>');
                    foreach ($st['ranges'] ?? [] as $range) {
                        $add('      <range start="' . (int)($range[0] ?? 0) . '" end="' . (int)($range[1] ?? 0) . '"/>');
                    }
                    $add('    </style>');
                }
            }
        }
        $emitTagRefs('note:' . $nid);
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
                $srcName = isset($mediaPathMap[(int)$m['id']])
                    ? (string)$mediaPathMap[(int)$m['id']]
                    : (string)$m['file_name'];
                $add('    <file src="' . $x($srcName) . '"'
                    . ($m['mime_type'] ? ' mime="' . $x($m['mime_type']) . '"' : '')
                    . ' description="' . $x($m['title'] !== '' ? $m['title'] : $m['file_name']) . '"'
                    . ($m['checksum'] ? ' checksum="' . $x($m['checksum']) . '"' : '') . '/>');
            }
            $writeDate($m['date_val'], $m['date_raw']);
            $emitNoteRefs('media:' . $m['id']);
            $emitTagRefs('media:' . $m['id']);
            $add('  </object>');
        }
        $add('</objects>');
    }

    // ------------------------------------------------------------------
    // PERSONEN
    // ------------------------------------------------------------------
    $add('<people>');
    foreach ($db->query('SELECT * FROM people ORDER BY id')->fetchAll() as $p) {
        $pid = (int)$p['id'];
        $add('  <person handle="' . $x($handle($p['gramps_id'])) . '" id="' . $x($p['gramps_id'])
            . '" change="' . $ts($p['updated_at']) . '">');
        $add('    <gender>' . $x($p['sex'] !== '' ? $p['sex'] : 'U') . '</gender>');

        // Namen: erster Eintrag ist der Primaername, rest bekommt alt="1".
        $names = $namesByPerson[$pid] ?? [];
        if (!$names) {
            $names = [[
                'id' => 0, 'name_type' => 'Birth Name', 'given_names' => $p['given_name'],
                'surname' => $p['surname'], 'prefix' => $p['prefix'], 'suffix' => '',
                'family_nick' => '', 'patronymic' => '', 'title' => '', 'call' => '',
                'nick' => '', 'group_as' => '',
            ]];
        }
        foreach ($names as $idx => $n) {
            $altAttr = $idx > 0 ? ' alt="1"' : '';
            $add('    <name' . $altAttr
                . ($n['name_type'] !== '' ? ' type="' . $x($n['name_type']) . '"' : '')
                . '>');
            if ($n['given_names'] !== '') { $add('      <first>' . $x($n['given_names']) . '</first>'); }
            if ($n['call'] !== '')        { $add('      <call>' . $x($n['call']) . '</call>'); }
            // surname-Element(e): Gramps kann mehrere Nachnamen pro Name
            // haben (surname_list), jeder mit eigenem prefix/connector/
            // derivation. Die Kindtabelle person_name_surnames liefert alle
            // Eintraege; ohne Zeilen faellt der Export auf die
            // person_names-Spalten zurueck (single surname). Gramps schreibt
            // das Element auch leer, wenn zum Namen ein Nachname-Objekt
            // gehoert (surname_present).
            $snRows = $surnamesByName[(int)$n['id']] ?? [];
            if ($snRows !== []) {
                // Defensive Bereinigung: exakte Dubletten (z. B. aus alten
                // Importresten) nicht mehrfach als surname_list exportieren.
                $seenSn = [];
                $uniqueSn = [];
                foreach ($snRows as $sr) {
                    $snKey = implode("\0", [
                        (string)($sr['ord'] ?? ''), (string)($sr['surname'] ?? ''),
                        (string)($sr['prefix'] ?? ''), (string)($sr['connector'] ?? ''),
                        (int)($sr['is_primary'] ?? 0), (string)($sr['derivation'] ?? ''),
                    ]);
                    if (isset($seenSn[$snKey])) {
                        continue;
                    }
                    $seenSn[$snKey] = true;
                    $uniqueSn[] = $sr;
                }
                foreach ($uniqueSn as $sr) {
                    $a = '';
                    if ($sr['prefix'] !== '')      { $a .= ' prefix="' . $x($sr['prefix']) . '"'; }
                    if (!(int)$sr['is_primary'])   { $a .= ' prim="0"'; }
                    if ($sr['connector'] !== '')   { $a .= ' connector="' . $x($sr['connector']) . '"'; }
                    if ($sr['derivation'] !== '')  { $a .= ' derivation="' . $x($sr['derivation']) . '"'; }
                    $add('      <surname' . $a . '>' . $x($sr['surname']) . '</surname>');
                }
            } else {
                $prefAttr = (isset($n['prefix']) && $n['prefix'] !== '')
                    ? ' prefix="' . $x($n['prefix']) . '"'
                    : '';
                $derivAttr = (isset($n['derivation']) && $n['derivation'] !== '')
                    ? ' derivation="' . $x($n['derivation']) . '"'
                    : '';
                $snPresent = !isset($n['surname_present']) || (int)$n['surname_present'] === 1;
                if ($snPresent || $n['surname'] !== '' || $prefAttr !== '' || $derivAttr !== '') {
                    $add('      <surname' . $prefAttr . $derivAttr . '>' . $x($n['surname']) . '</surname>');
                }
            }
            if ($n['suffix'] !== '')      { $add('      <suffix>' . $x($n['suffix']) . '</suffix>'); }
            if ($n['title'] !== '')       { $add('      <title>' . $x($n['title']) . '</title>'); }
            if ($n['nick'] !== '')        { $add('      <nick>' . $x($n['nick']) . '</nick>'); }
            if ($n['family_nick'] !== '') { $add('      <familynick>' . $x($n['family_nick']) . '</familynick>'); }
            if ($n['group_as'] !== '')    { $add('      <group>' . $x($n['group_as']) . '</group>'); }
            // Notizen und Zitate, die an diesem Namen haengen.
            $nameKey = 'name:' . (int)$n['id'];
            foreach ($noteByRef[$nameKey] ?? [] as $nid2) {
                $nh = isset($gid['note'][$nid2]) ? $handle($gid['note'][$nid2]) : null;
                if ($nh !== null) {
                    $add('      <noteref hlink="' . $x($nh) . '"/>');
                }
            }
            foreach ($nameCits[(int)$n['id']] ?? [] as $cid) {
                if (isset($gid['citation'][$cid])) {
                    $add('      <citationref hlink="' . $x($handle($gid['citation'][$cid])) . '"/>');
                }
            }
            $add('    </name>');
        }

        foreach ($evByPerson[$pid] ?? [] as $r) {
            $eh = $hFor('event', $r['event_id']);
            if ($eh !== null) {
                // Attribtreihenfolge wie der Desktop-Export: hlink, priv, role.
                $add('    <eventref hlink="' . $x($eh) . '"'
                    . ((int)$r['priv'] === 1 ? ' priv="1"' : '')
                    . ($r['role'] !== '' ? ' role="' . $x($r['role']) . '"' : '') . '/>');
            }
        }
        // LDS-Anordination (Desktop setzt sie nach den eventrefs, vor den
        // Attributen).
        if (isset($p['lds_ord_type']) && $p['lds_ord_type'] !== '') {
            $add('    <lds_ord type="' . $x($p['lds_ord_type']) . '">');
            if ($p['lds_ord_place_id']) {
                $lph = $hFor('place', (int)$p['lds_ord_place_id']);
                if ($lph !== null) {
                    $add('      <place hlink="' . $x($lph) . '"/>');
                }
            }
            $add('    </lds_ord>');
        }
        $emitObjRefs('person:' . $pid, $mediaByPerson[$pid] ?? [], $hFor, $add, $x, $withMedia);
        $emitAttrs('person:' . $pid, $noteByRef, $gid['note'], $handle, $add, $x);
        $emitUrls('person:' . $pid, $urlsByRef, $add, $x);
        foreach ($childOf[$pid] ?? [] as $fid) {
            $fh = $hFor('family', $fid);
            if ($fh !== null) {
                $add('    <childof hlink="' . $x($fh) . '"/>');
            }
        }
        $pins = $personParentins[$pid] ?? [];
        if ($pins === []) {
            // Fallback fuer Daten ohne person_parentins: aus den Familien
            // ableiten (Ordnung weicht dann vom Desktop-Export ab).
            $pins = $parentOf[$pid] ?? [];
        }
        foreach ($pins as $fid) {
            $fh = $hFor('family', $fid);
            if ($fh !== null) {
                $add('    <parentin hlink="' . $x($fh) . '"/>');
            }
        }
        // Assoziationen: Gramps 6 schreibt <personref rel="..."> (rel immer).
        foreach ($assocs[$pid] ?? [] as $a) {
            $oh = $hFor('person', $a['other_id']);
            if ($oh !== null) {
                $add('    <personref hlink="' . $x($oh) . '" rel="' . $x($a['assoc_type']) . '"/>');
            }
        }
        $emitNoteRefs('person:' . $pid);
        $emitCitRefs($citByPerson[$pid] ?? [], $gid['citation'], $handle, $add, $x);
        $emitTagRefs('person:' . $pid);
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
            . '" change="' . $ts($f['updated_at']) . '"'
            . (isset($f['priv']) && (int)$f['priv'] === 1 ? ' priv="1"' : '') . '>');
        // <rel> traegt bei Gramps 6 kein Datum (Heirat ist ein Ereignis).
        if ($f['rel_type'] !== '') {
            $add('    <rel type="' . $x($f['rel_type']) . '"/>');
        }
        if ($f['husband_id']) {
            $hh = $hFor('person', $f['husband_id']);
            if ($hh !== null) {
                $add('    <father hlink="' . $x($hh) . '"/>');
            }
        }
        if ($f['wife_id']) {
            $wh = $hFor('person', $f['wife_id']);
            if ($wh !== null) {
                $add('    <mother hlink="' . $x($wh) . '"/>');
            }
        }
        // Familienereignisse (Heirat etc.) — role aus der Datenbank.
        foreach ($evFam[$fid] ?? [] as $r) {
            $eh = $hFor('event', $r['event_id']);
            if ($eh !== null) {
                $add('    <eventref hlink="' . $x($eh) . '"'
                    . ($r['role'] !== '' ? ' role="' . $x($r['role']) . '"' : '') . '/>');
            }
        }
        $emitObjRefs('family:' . $fid, [], $hFor, $add, $x, $withMedia);
        foreach ($famChildren[$fid] ?? [] as $child) {
            $childId = $child['child_id'];
            $ch = $hFor('person', $childId);
            if ($ch !== null) {
                // Attriburreihenfolge wie der Desktop-Export: hlink, priv.
                $privAttr = $child['priv'] === 1 ? ' priv="1"' : '';
                $crcs = $childrefCits[$fid][(int)$childId] ?? [];
                if ($crcs === []) {
                    $add('    <childref hlink="' . $x($ch) . '"' . $privAttr . '/>');
                } else {
                    // Seltene Verschachtelung: citationref-Kinder im childref
                    $add('    <childref hlink="' . $x($ch) . '"' . $privAttr . '>');
                    foreach ($crcs as $crcid) {
                        if (isset($gid['citation'][$crcid])) {
                            $add('      <citationref hlink="' . $x($handle($gid['citation'][$crcid])) . '"/>');
                        }
                    }
                    $add('    </childref>');
                }
            }
        }
        $emitAttrs('family:' . $fid, $noteByRef, $gid['note'], $handle, $add, $x);
        $emitNoteRefs('family:' . $fid);
        $emitCitRefs($famCits[$fid] ?? [], $gid['citation'], $handle, $add, $x);
        $emitTagRefs('family:' . $fid);
        $add('  </family>');
    }
    $add('</families>');

    $add('</database>');

    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, (int)$prevMode);

    if ($out !== null) {
        return '';
    }
    return implode("\n", $lines) . "\n";
}