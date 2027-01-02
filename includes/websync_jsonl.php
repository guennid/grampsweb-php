<?php
/**
 * WebSync JSON-Lines-Export (PHP 7.4+).
 *
 * Schreibt einen Gramps-aehnlichen JSONL-Stream: eine JSON-Zeile pro Objekt
 * mit `_class`, `handle`, `gramps_id`, `change` und den Feldern der Tabelle
 * (plus wichtigen Verknuepfungen wie Eltern/Kindern, Ort, Teilnehmern).
 * Der Export laeuft endlos-aehnlich in kleinen Schluesselwort-Bloecken
 * (Keyset-Pagination ueber id) und damit mit konstantem Speicherbedarf.
 */

/** Normalisiert einen Handle auf die XML-/Plugin-Konvention "_" + Handle. */
function ws_jsonl_handle(string $handle): string
{
    $h = ltrim(trim($handle), '_');
    return $h !== '' ? '_' . $h : '';
}

/** Handles fuer eine Menge gramps_ids aus sync_handles nachschlagen. */
function ws_jsonl_gid_handles(PDO $pdo, array $gids): array
{
    $gids = array_values(array_unique(array_filter(array_map('strval', $gids), static function (string $g): bool {
        return $g !== '';
    })));
    $out = [];
    foreach (array_chunk($gids, 400) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        try {
            $st = $pdo->prepare('SELECT gramps_id, handle FROM sync_handles WHERE gramps_id IN (' . $in . ')');
            $st->execute($chunk);
            foreach ($st->fetchAll() as $r) {
                $gid = (string)$r['gramps_id'];
                if (!isset($out[$gid])) {
                    $out[$gid] = ws_jsonl_handle((string)$r['handle']);
                }
            }
        } catch (Throwable $e) {
            // sync_handles fehlt in sehr alten Installationen
        }
    }
    return $out;
}

/** Handles fuer interne Tabellen-IDs nachschlagen (Tabelle ist fest verdrahtet). */
function ws_jsonl_id_handles(PDO $pdo, string $table, array $ids): array
{
    $allowed = ['people', 'families', 'events', 'places', 'sources', 'citations', 'repositories', 'notes', 'media', 'tags'];
    if (!in_array($table, $allowed, true)) {
        return [];
    }
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    $out = [];
    foreach (array_chunk($ids, 400) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        try {
            $st = $pdo->prepare(
                'SELECT t.id, t.gramps_id,
                        (SELECT sh.handle FROM sync_handles sh WHERE sh.gramps_id = t.gramps_id LIMIT 1) AS sync_h
                   FROM `' . $table . '` t
                  WHERE t.id IN (' . $in . ')'
            );
            $st->execute($chunk);
            foreach ($st->fetchAll() as $r) {
                $raw = (string)($r['sync_h'] ?? '');
                if ($raw === '') {
                    $raw = (string)($r['gramps_id'] ?? '');
                }
                $out[(int)$r['id']] = ws_jsonl_handle($raw);
            }
        } catch (Throwable $e) {
            // ignorieren
        }
    }
    return $out;
}

/** Gemeinsame JSONL-Basiszeile aus einer Tabellenzeile bauen. */
function ws_jsonl_base(array $row, string $class, string $handle): array
{
    $gid = (string)($row['gramps_id'] ?? '');
    $ts = (string)($row['updated_at'] ?? ($row['created_at'] ?? ''));
    $change = $ts !== '' ? (string)strtotime($ts) : (string)time();
    $obj = [
        '_class'   => $class,
        'handle'   => $handle,
        'gramps_id'=> $gid,
        'change'   => $change,
    ];
    foreach ($row as $k => $v) {
        if ($k === 'id' || $k === 'gramps_id' || $k === 'handle') {
            continue;
        }
        $obj[$k] = $v;
    }
    return $obj;
}

/** Einen Block Zeilen fuer den JSONL-Export laden (optional auf gramps_id gefiltert). */
function ws_jsonl_fetch_rows(PDO $pdo, string $table, ?string $onlyGid, int $last, int $chunkSize): array
{
    $allowed = ['tags', 'repositories', 'sources', 'notes', 'media', 'citations', 'places', 'events', 'people', 'families'];
    if (!in_array($table, $allowed, true)) {
        return [];
    }
    $limit = max(1, (int)$chunkSize);
    if ($onlyGid !== null) {
        $st = $pdo->prepare('SELECT * FROM `' . $table . '` WHERE gramps_id = ? AND id > ? ORDER BY id LIMIT ' . $limit);
        $st->execute([$onlyGid, $last]);
    } else {
        $st = $pdo->prepare('SELECT * FROM `' . $table . '` WHERE id > ? ORDER BY id LIMIT ' . $limit);
        $st->execute([$last]);
    }
    return $st->fetchAll();
}

/**
 * JSONL-Daten erzeugen und ueber $emit (chunkweise Text) ausgeben.
 * Rueckgabe: Anzahl geschriebener Objektzeilen.
 */
function ws_jsonl_generate(PDO $pdo, callable $emit, array $filters = []): int
{
    $onlyGid = trim((string)($filters['gramps_id'] ?? ''));
    if ($onlyGid === '') {
        $onlyGid = null;
    }
    $prevMode = $pdo->getAttribute(PDO::ATTR_DEFAULT_FETCH_MODE);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
        $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
    }
    $buffer = '';
    $count = 0;
    $flush = static function () use (&$buffer, $emit): void {
        if ($buffer !== '') {
            $emit($buffer);
            $buffer = '';
        }
    };
    $add = static function (array $obj) use (&$buffer, &$count, $flags, $flush): void {
        $json = json_encode($obj, $flags);
        if (!is_string($json)) {
            $json = '{}';
        }
        $buffer .= $json . "\n";
        $count++;
        if (strlen($buffer) >= 65536) {
            $flush();
        }
    };

    $chunkSize = 500;

    // ---- Tags -----------------------------------------------------------
    $last = 0;
    while (true) {
        $rows = ws_jsonl_fetch_rows($pdo, 'tags', $onlyGid, $last, $chunkSize);
        if (!$rows) {
            break;
        }
        $gids = [];
        foreach ($rows as $r) {
            $gids[] = (string)($r['gramps_id'] ?? '');
        }
        $hm = ws_jsonl_gid_handles($pdo, $gids);
        foreach ($rows as $r) {
            $last = max($last, (int)$r['id']);
            $gid = (string)($r['gramps_id'] ?? '');
            $raw = (string)($r['sync_handle'] ?? '');
            if ($raw === '') {
                $raw = $hm[$gid] ?? $gid;
            }
            $add(ws_jsonl_base($r, 'Tag', ws_jsonl_handle($raw)));
        }
    }

    // ---- Einfache Klassen ohne zusaetzliche Verknuepfungen --------------
    foreach ([
        ['Repository', 'repositories'],
        ['Source', 'sources'],
        ['Note', 'notes'],
        ['Media', 'media'],
    ] as [$class, $table]) {
        $last = 0;
        while (true) {
            $rows = ws_jsonl_fetch_rows($pdo, (string)$table, $onlyGid, $last, $chunkSize);
            if (!$rows) {
                break;
            }
            $gids = [];
            foreach ($rows as $r) {
                $gids[] = (string)($r['gramps_id'] ?? '');
            }
            $hm = ws_jsonl_gid_handles($pdo, $gids);
            foreach ($rows as $r) {
                $last = max($last, (int)$r['id']);
                $gid = (string)($r['gramps_id'] ?? '');
                $add(ws_jsonl_base($r, $class, $hm[$gid] ?? ws_jsonl_handle($gid)));
            }
        }
    }

    // ---- Citations (mit Quellen-Handle) ---------------------------------
    $last = 0;
    while (true) {
        $rows = ws_jsonl_fetch_rows($pdo, 'citations', $onlyGid, $last, $chunkSize);
        if (!$rows) {
            break;
        }
        $gids = [];
        $srcIds = [];
        foreach ($rows as $r) {
            $gids[] = (string)($r['gramps_id'] ?? '');
            if (!empty($r['source_id'])) {
                $srcIds[] = (int)$r['source_id'];
            }
        }
        $hm = ws_jsonl_gid_handles($pdo, $gids);
        $srcH = ws_jsonl_id_handles($pdo, 'sources', $srcIds);
        foreach ($rows as $r) {
            $last = max($last, (int)$r['id']);
            $gid = (string)($r['gramps_id'] ?? '');
            $obj = ws_jsonl_base($r, 'Citation', $hm[$gid] ?? ws_jsonl_handle($gid));
            $obj['source'] = !empty($r['source_id']) ? ($srcH[(int)$r['source_id']] ?? '') : '';
            $add($obj);
        }
    }

    // ---- Places (mit Eltern-Handle und Alternativnamen) ------------------
    $last = 0;
    while (true) {
        $rows = ws_jsonl_fetch_rows($pdo, 'places', $onlyGid, $last, $chunkSize);
        if (!$rows) {
            break;
        }
        $gids = [];
        $parentIds = [];
        $pids = [];
        foreach ($rows as $r) {
            $gids[] = (string)($r['gramps_id'] ?? '');
            $pids[] = (int)$r['id'];
            if (!empty($r['parent_id'])) {
                $parentIds[] = (int)$r['parent_id'];
            }
        }
        $hm = ws_jsonl_gid_handles($pdo, $gids);
        $parentH = ws_jsonl_id_handles($pdo, 'places', $parentIds);
        $alt = [];
        if ($pids !== []) {
            $in = implode(',', array_fill(0, count($pids), '?'));
            $sa = $pdo->prepare('SELECT place_id, name, lang FROM place_alt_names WHERE place_id IN (' . $in . ') ORDER BY id');
            $sa->execute($pids);
            foreach ($sa->fetchAll() as $a) {
                $alt[(int)$a['place_id']][] = ['name' => (string)$a['name'], 'lang' => (string)$a['lang']];
            }
        }
        foreach ($rows as $r) {
            $last = max($last, (int)$r['id']);
            $gid = (string)($r['gramps_id'] ?? '');
            $obj = ws_jsonl_base($r, 'Place', $hm[$gid] ?? ws_jsonl_handle($gid));
            $obj['parent'] = !empty($r['parent_id']) ? ($parentH[(int)$r['parent_id']] ?? '') : '';
            $obj['alt_names'] = $alt[(int)$r['id']] ?? [];
            $add($obj);
        }
    }

    // ---- Events (mit Ort und Teilnehmern) --------------------------------
    $last = 0;
    while (true) {
        $rows = ws_jsonl_fetch_rows($pdo, 'events', $onlyGid, $last, $chunkSize);
        if (!$rows) {
            break;
        }
        $gids = [];
        $placeIds = [];
        $eids = [];
        foreach ($rows as $r) {
            $gids[] = (string)($r['gramps_id'] ?? '');
            $eids[] = (int)$r['id'];
            if (!empty($r['place_id'])) {
                $placeIds[] = (int)$r['place_id'];
            }
        }
        $hm = ws_jsonl_gid_handles($pdo, $gids);
        $placeH = ws_jsonl_id_handles($pdo, 'places', $placeIds);
        $parts = [];
        $pPersonIds = [];
        if ($eids !== []) {
            $in = implode(',', array_fill(0, count($eids), '?'));
            $sp = $pdo->prepare('SELECT event_id, person_id, role FROM event_participants WHERE event_id IN (' . $in . ') ORDER BY event_id, ord, person_id');
            $sp->execute($eids);
            $prows = $sp->fetchAll();
            foreach ($prows as $pr) {
                $pPersonIds[] = (int)$pr['person_id'];
            }
            $pH = ws_jsonl_id_handles($pdo, 'people', $pPersonIds);
            foreach ($prows as $pr) {
                $parts[(int)$pr['event_id']][] = [
                    'handle' => $pH[(int)$pr['person_id']] ?? '',
                    'role'   => (string)$pr['role'],
                ];
            }
        }
        foreach ($rows as $r) {
            $last = max($last, (int)$r['id']);
            $gid = (string)($r['gramps_id'] ?? '');
            $obj = ws_jsonl_base($r, 'Event', $hm[$gid] ?? ws_jsonl_handle($gid));
            $obj['place'] = !empty($r['place_id']) ? ($placeH[(int)$r['place_id']] ?? '') : '';
            $obj['participants'] = $parts[(int)$r['id']] ?? [];
            $add($obj);
        }
    }

    // ---- People (mit Namen und Geschlecht) ------------------------------
    $last = 0;
    while (true) {
        $rows = ws_jsonl_fetch_rows($pdo, 'people', $onlyGid, $last, $chunkSize);
        if (!$rows) {
            break;
        }
        $gids = [];
        $pids = [];
        foreach ($rows as $r) {
            $gids[] = (string)($r['gramps_id'] ?? '');
            $pids[] = (int)$r['id'];
        }
        $hm = ws_jsonl_gid_handles($pdo, $gids);
        $names = [];
        if ($pids !== []) {
            $in = implode(',', array_fill(0, count($pids), '?'));
            $sn = $pdo->prepare('SELECT person_id, name_type, prefix, given_names, surname, is_primary FROM person_names WHERE person_id IN (' . $in . ') ORDER BY person_id, is_primary DESC, id');
            $sn->execute($pids);
            foreach ($sn->fetchAll() as $nr) {
                $names[(int)$nr['person_id']][] = [
                    'type'       => (string)$nr['name_type'],
                    'prefix'     => (string)$nr['prefix'],
                    'given_name' => (string)$nr['given_names'],
                    'surname'    => (string)$nr['surname'],
                    'is_primary' => (int)$nr['is_primary'] === 1,
                ];
            }
        }
        foreach ($rows as $r) {
            $last = max($last, (int)$r['id']);
            $gid = (string)($r['gramps_id'] ?? '');
            $obj = ws_jsonl_base($r, 'Person', $hm[$gid] ?? ws_jsonl_handle($gid));
            $sex = (string)($r['sex'] ?? 'U');
            $obj['gender'] = $sex === 'M' ? 1 : ($sex === 'F' ? 0 : 2);
            $obj['primary_name'] = [
                'prefix'     => (string)($r['prefix'] ?? ''),
                'given_name' => (string)($r['given_name'] ?? ''),
                'surname'    => (string)($r['surname'] ?? ''),
            ];
            $obj['person_names'] = $names[(int)$r['id']] ?? [];
            $add($obj);
        }
    }

    // ---- Families (mit Eltern- und Kindern-Handles) ---------------------
    $last = 0;
    while (true) {
        $rows = ws_jsonl_fetch_rows($pdo, 'families', $onlyGid, $last, $chunkSize);
        if (!$rows) {
            break;
        }
        $gids = [];
        $personIds = [];
        $fids = [];
        foreach ($rows as $r) {
            $gids[] = (string)($r['gramps_id'] ?? '');
            $fids[] = (int)$r['id'];
            if (!empty($r['husband_id'])) {
                $personIds[] = (int)$r['husband_id'];
            }
            if (!empty($r['wife_id'])) {
                $personIds[] = (int)$r['wife_id'];
            }
        }
        $childrenIds = [];
        $childRows = [];
        if ($fids !== []) {
            $in = implode(',', array_fill(0, count($fids), '?'));
            $sc = $pdo->prepare('SELECT family_id, child_id FROM family_children WHERE family_id IN (' . $in . ') ORDER BY family_id, ord_childref, child_id');
            $sc->execute($fids);
            $childRows = $sc->fetchAll();
            foreach ($childRows as $cr) {
                $childrenIds[] = (int)$cr['child_id'];
                $personIds[] = (int)$cr['child_id'];
            }
        }
        $hm = ws_jsonl_gid_handles($pdo, $gids);
        $personH = ws_jsonl_id_handles($pdo, 'people', $personIds);
        $children = [];
        foreach ($childRows as $cr) {
            $children[(int)$cr['family_id']][] = $personH[(int)$cr['child_id']] ?? '';
        }
        foreach ($rows as $r) {
            $last = max($last, (int)$r['id']);
            $gid = (string)($r['gramps_id'] ?? '');
            $obj = ws_jsonl_base($r, 'Family', $hm[$gid] ?? ws_jsonl_handle($gid));
            $obj['father'] = !empty($r['husband_id']) ? ($personH[(int)$r['husband_id']] ?? '') : '';
            $obj['mother'] = !empty($r['wife_id']) ? ($personH[(int)$r['wife_id']] ?? '') : '';
            $obj['relationship'] = (string)($r['rel_type'] ?? '');
            $obj['children'] = $children[(int)$r['id']] ?? [];
            $add($obj);
        }
    }

    $flush();
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, $prevMode);
    return $count;
}

/** POST /exporters/ndjson/file - eigenen JSONL-Export anstossen (liefert file_name). */
function ws_jsonl_export_start(PDO $pdo): void
{
    $name = 'grampsweb-export-' . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.jsonl';
    $base = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/api/index.php'))), '/');
    ws_out(200, [
        'file_name' => $name,
        'file_type' => '.jsonl',
        'url'       => $base . '/exporters/ndjson/file/processed/' . $name,
    ]);
}

/** JSONL an den Client streamen (optional gzip). */
function ws_jsonl_stream(PDO $pdo, bool $gzip = false, string $downloadName = '', array $filters = []): void
{
    if ($gzip && !function_exists('deflate_init')) {
        $gzip = false;
    }
    $defaultName = $gzip ? 'grampsweb-export.jsonl.gz' : 'grampsweb-export.jsonl';
    $name = $downloadName !== '' ? $downloadName : $defaultName;
    $etag = '"' . md5(app_data_revision() . '|jsonl|' . ($gzip ? '1' : '0') . '|' . $name . '|' . json_encode($filters)) . '"';
    $ifNoneMatch = trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
    if ($ifNoneMatch !== '' && ($ifNoneMatch === $etag || $ifNoneMatch === '*'
        || strpos($ifNoneMatch, $etag) !== false)) {
        if (!headers_sent()) {
            http_response_code(304);
            header('ETag: ' . $etag);
            header('Cache-Control: private, no-cache');
        }
        return;
    }
    if (!headers_sent()) {
        header('Content-Type: ' . ($gzip ? 'application/gzip' : 'application/x-ndjson; charset=utf-8'));
        header('Content-Disposition: attachment; filename="' . str_replace('"', '', $name) . '"');
        header('ETag: ' . $etag);
        header('Cache-Control: private, no-cache');
        header('X-Content-Type-Options: nosniff');
    }
    $ctx = null;
    if ($gzip) {
        $ctx = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);
        if ($ctx === false) {
            $ctx = null;
        }
    }
    $emit = static function (string $text) use (&$ctx, $gzip): void {
        if ($gzip && $ctx !== null) {
            $comp = deflate_add($ctx, $text, ZLIB_NO_FLUSH);
            if (is_string($comp) && $comp !== '') {
                echo $comp;
            }
            return;
        }
        echo $text;
        if (function_exists('flush')) {
            flush();
        }
    };
    ws_jsonl_generate($pdo, $emit, $filters);
    if ($gzip && $ctx !== null) {
        $final = deflate_add($ctx, '', ZLIB_FINISH);
        if (is_string($final) && $final !== '') {
            echo $final;
        }
    }
}
