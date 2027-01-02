<?php
/**
 * Gramps-XML-Import: liest eine Gramps-Exportdatei (.gramps / .gpkg / .xml,
 * gzip-komprimiert oder unkomprimiert) und befuellt die MySQL-Tabellen.
 *
 * Oeffentliche Funktion:
 *   gramps_import(PDO $pdo, string $file, bool $replace, bool $wipe, array &$log): array
 *
 * Ablauf:
 *   1. Schema pruefen/ergaenzen (funktioniert auch mit einer alten Installation)
 *   2. Optional: alle Daten loeschen ($wipe)
 *   3. Durchlauf 1: alle Objekte (Personen, Familien, Ereignisse, Orte,
 *      Quellen, Zitate, Archive, Notizen, Medien, Tags) anlegen
 *   4. Durchlauf 2: alle Verknuepfungen aufloesen (Ereignisbeteiligungen,
 *      Eltern-Kind, Orte, Quellen, Notizen, Attribute, URLs, Tags, ...)
 *   5. Nacharbeit: Geburts-/Todesdaten aus den Ereignissen ableiten
 */

require_once __DIR__ . '/functions.php';

/* ------------------------------------------------------------ XML-Helfer */

/** Erstes Kind-Element (oder null) */
function x_first(array $node, string $name): ?array
{
    return $node['children'][$name][0] ?? null;
}

/** Alle Kind-Elemente eines Namens */
function x_all(array $node, string $name): array
{
    return $node['children'][$name] ?? [];
}

/** Attribut eines Elements (String, mit Default) */
function x_attr(array $node, string $name, string $default = ''): string
{
    return (string)($node['attrs'][$name] ?? $default);
}

/** Text eines Elements (getrimmt); null (fehlendes Element) => leerer String */
function x_text(?array $node): string
{
    return $node === null ? '' : trim($node['text']);
}

/**
 * Wandelt das aktuelle XMLReader-Element (inkl. Unterknoten) in ein Array um:
 *   ['attrs' => [...], 'children' => [name => [node,...]], 'text' => '...']
 * Der Reader steht danach auf dem END-Element des Elements.
 */
function xml_element(XMLReader $reader): array
{
    $node    = ['attrs' => [], 'children' => [], 'text' => ''];
    $isEmpty = $reader->isEmptyElement;
    if ($reader->hasAttributes) {
        while ($reader->moveToNextAttribute()) {
            $node['attrs'][$reader->localName] = $reader->value;
        }
    }
    if ($isEmpty) {
        return $node;
    }
    $text = '';
    while ($reader->read()) {
        $t = $reader->nodeType;
        if ($t === XMLReader::END_ELEMENT) {
            break;
        }
        if ($t === XMLReader::TEXT || $t === XMLReader::CDATA || $t === XMLReader::SIGNIFICANT_WHITESPACE) {
            $text .= $reader->value;
            continue;
        }
        if ($t === XMLReader::ELEMENT) {
            // WICHTIG: Name VOR dem Aufruf merken — danach steht der Reader
            // ggf. auf einem Attribut (leere Elemente mit Attributen).
            $name = $reader->localName;
            $child = xml_element($reader);
            $node['children'][$name][] = $child;
        }
        // ENTITY_REFERENCE u. a. werden uebersprungen
    }
    $node['text'] = $text;
    return $node;
}

/**
 * Ueberliest das aktuelle Element (inkl. Unterknoten) ohne es zu
 * materialisieren — fuer das Ueberspringen bereits verarbeiteter Objekte
 * beim Fortsetzen einer Teilscheibe (Slice-Modus).
 */
function xml_skip(XMLReader $reader): void
{
    if ($reader->isEmptyElement) {
        return;
    }
    $depth = $reader->depth;
    while ($reader->read()) {
        if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth) {
            break;
        }
    }
}

/**
 * Laeuft einmal durch die Datei und ruft fuer jedes Objekt
 * $callback($elementName, $objArray) auf.
 * $skip: Anzahl der zuerst gefundenen Objekte, die ohne Callback
 * uebersprungen werden (Fortsetzen einer Teilscheibe).
 */
function gramps_stream(string $xmlPath, array $sections, callable $callback, int $skip = 0): void
{
    // $sections: Sektionsname (z. B. "people") => Objekt-Element (z. B. "person")
    $reader = new XMLReader();
    if (!$reader->open($xmlPath)) {
        throw new RuntimeException('Die XML-Datei konnte nicht geoeffnet werden: ' . $xmlPath);
    }
    $skipped = 0;
    try {
        while ($reader->read()) {
            if ($reader->nodeType !== XMLReader::ELEMENT) {
                continue;
            }
            $section = $reader->localName;
            if (!isset($sections[$section])) {
                continue;
            }
            $element = $sections[$section];
            // Innenbereich der Sektion durchlaufen
            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === $section) {
                    break;
                }
                if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === $element) {
                    if ($skipped < $skip) {
                        $skipped++;
                        xml_skip($reader);
                    } else {
                        $callback($element, xml_element($reader));
                    }
                }
            }
        }
    } finally {
        $reader->close();
    }
}

/** Wirft run(), wenn das Zeitfenster im Slice-Modus erschoepft ist. */
class ImportSliceTimeoutException extends RuntimeException
{
}

/* ------------------------------------------------------------ Importer */

class GrampsImporter
{
    /** Sektionsname => Objekt-Elementname */
    private const SECTIONS = [
        'people'       => 'person',
        'families'     => 'family',
        'events'       => 'event',
        'places'       => 'placeobj',
        'citations'    => 'citation',
        'sources'      => 'source',
        'repositories' => 'repository',
        'notes'        => 'note',
        'objects'      => 'object',
        'tags'         => 'tag',
    ];

    /** Objekt-Element => interner ref_type (fuer generische Verknuepfungstabellen) */
    private const REFTYPES = [
        'person'     => 'person',
        'family'     => 'family',
        'event'      => 'event',
        'placeobj'   => 'place',
        'citation'   => 'citation',
        'source'     => 'source',
        'repository' => 'repository',
        'note'       => 'note',
        'object'     => 'media',
        'tag'        => 'tag',
    ];

    /** Tabellen pro Objekttyp ( fuer Loeschen bei "ersetzen" ) */
    private const TABLES = [
        'person' => 'people', 'family' => 'families', 'event' => 'events',
        'placeobj' => 'places', 'citation' => 'citations', 'source' => 'sources',
        'repository' => 'repositories', 'note' => 'notes', 'object' => 'media',
        'tag' => 'tags',
    ];

    private const DATE_PREFIXES = [
        'about' => 'ca. ', 'before' => 'vor ', 'after' => 'nach ',
        'estimated' => 'ca. ', 'calculated' => 'berechnet ',
        'interpreted' => 'interpretiert ', 'alternate' => 'alternative ',
    ];

    private PDO $pdo;
    private bool $replace;
    private array $log = [];
    private array $stats = [];
    private array $map = [];          // Gramps-Handle => ['type' => ..., 'id' => ...]
    private array $missCache = [];    // Handles, die in der DB nicht gefunden wurden (Negativ-Cache)
    private array $mediaMap = [];     // alter Dateiname => neuer gespeicherter Name
    private array $mediaChecksumIndex = []; // md5 => vorhandene Dateinamen aus media.checksum
    private bool $mediaChecksumIndexLoaded = false;
    private array $mediaMd5Stored = []; // md5 => Dateiname im Medienordner (Dedup)
    private ?string $mediaDirOverride = null; // optionaler Medienordner (Tests)
    private bool $idLessEventSeen = false; // Events ohne gramps_id (id="") sind exakt erlaubt
    private array $stmtCache = [];    // Wiederverwendete Prepared Statements
    private bool $freshWipe = false;  // true direkt nach wipeData() in diesem Prozess
    private array $seenGids = [];     // Bereits im aktuellen Wipe-Lauf angelegte gramps_ids
    private bool $syncHandlesMissing = false; // true, falls Tabelle sync_handles fehlt

    /** Gibt ein gecachtes Prepared Statement zurueck. */
    private function stmt(string $sql): PDOStatement
    {
        return $this->stmtCache[$sql] ??= $this->pdo->prepare($sql);
    }

    public function __construct(PDO $pdo, bool $replace, array &$log, ?string $mediaDir = null)
    {
        $this->pdo             = $pdo;
        $this->replace         = $replace;
        $this->log             =& $log;
        $this->mediaDirOverride = ($mediaDir !== null && $mediaDir !== '') ? rtrim($mediaDir, '/\\') : null;
        $this->stats = [
            'person' => 0, 'family' => 0, 'event' => 0, 'place' => 0,
            'citation' => 0, 'source' => 0, 'repository' => 0, 'note' => 0,
            'media' => 0, 'tag' => 0, 'skipped' => 0, 'errors' => [],
        ];
    }

    /* ---------------------------------------------------- oeffentlicher Einstieg */

    /**
     * Primt die Handle-Map mit allen bereits in der Datenbank vorhandenen
     * Objekten (Handle-Konvention "_" + gramps_id, siehe xml_export.php).
     *
     * ACHTUNG: Nicht mehr produktiv im Einsatz — Import und WebSync loesen
     * Handles lazy auf (siehe lookupHandle()), weil ein Voll-Priming bei
     * grossen Datenbanken (>300k Objekte) das Speicherlimit von PHP
     * sprengt. Die Methode bleibt nur fuer Debug-/Testskripte bestehen.
     *
     * Frueher von der WebSync-API benutzt: Ein Sync enthaelt nur die geaenderten
     * Objekte; Referenzen darauf (z. B. eine Heirat, die auf ein unveraendertes
     * Ereignis zeigt) muessen gegen die vorhandenen Loesungen aufloesen koennen.
     * Beim Durchlauf 1 werden die Eintraege der tatsaechlich importierten
     * Objekte wieder ueberschrieben.
     */
    public function primeExistingHandles(): void
    {
        // interner ref_type => Tabelle (Umkehrung von self::TABLES/REFTYPES)
        $refTables = [];
        foreach (self::REFTYPES as $element => $refType) {
            $refTables[$refType] = self::TABLES[$element];
        }
        foreach ($refTables as $refType => $table) {
            foreach ($this->pdo->query("SELECT id, gramps_id FROM `$table`") as $r) {
                // Objekte ohne gramps_id (z. B. id-lose Events) würden alle auf
                // denselben Schlüssel "_" kollabieren — überspringen.
                if ((string)$r['gramps_id'] === '') {
                    continue;
                }
                $this->map['_' . $r['gramps_id']] = ['type' => $refType, 'id' => (int)$r['id']];
            }
        }
        // Zusaetzlich: beim letzten Sync gesehene Handles (von Gramps selbst
        // vergebene Handles wie "O1abc..." statt "_" + gramps_id).
        // Die Aufloesung erfolgt ueber die gerade aufgebaute Map
        // ('_' + gramps_id => id) — KEINE Einzel-Query pro Handle, sonst
        // bedeutet jeder Sync-Stand ~300k Queries (~30 s+).
        try {
            $st = $this->pdo->query('SELECT handle, gramps_id, ref_type FROM sync_handles');
            foreach ($st->fetchAll() as $r) {
                $refType = (string)$r['ref_type'];
                if (!isset($refTables[$refType])) {
                    continue; // unbekannter Typ — ignorieren
                }
                if ((string)$r['gramps_id'] === '') {
                    continue; // id-loses Objekt — nicht auflösbar
                }
                $entry = $this->map['_' . $r['gramps_id']] ?? null;
                if ($entry !== null && $entry['type'] === $refType) {
                    $this->map[$r['handle']] = ['type' => $refType, 'id' => $entry['id']];
                    // claimSlot speichert Handles OHNE fuehrenden "_"
                    // (str_replace('_','',...)); im XML stehen sie MIT "_"
                    // (handle="_f816...", hlink="_f816..."). Beide Varianten
                    // mappen, sonst loest pass2 echte Gramps-Handles nicht auf.
                    $this->map['_' . $r['handle']] = ['type' => $refType, 'id' => $entry['id']];
                }
            }
        } catch (Throwable $e) {
            // Tabelle sync_handles fehlt (alte Installation) — ignorieren
        }
        // Tags: ihre Handles stehen NICHT in sync_handles, sondern in
        // tags.sync_handle. Ohne diese Ladung kann ein Delta-Sync (in dem
        // das Tag-Objekt selbst nicht im Batch ist) <tagref hlink="..."/>
        // nicht aufloesen und verwirft den Tag-Link stillschweigend —
        // deshalb hier beide Varianten (roh und mit "_"-Praefix) mapen.
        try {
            $st = $this->pdo->query('SELECT id, sync_handle FROM tags');
            foreach ($st->fetchAll() as $r) {
                $h = ltrim((string)$r['sync_handle'], '_');
                if ($h === '') {
                    continue;
                }
                $this->map[$h]      = ['type' => 'tag', 'id' => (int)$r['id']];
                $this->map['_' . $h] = ['type' => 'tag', 'id' => (int)$r['id']];
            }
        } catch (Throwable $e) {
            // Tabelle/Spalte fehlt — ignorieren
        }
    }

    /** Objektanzahl pro Transaktions-Chunk (siehe run()) */
    private const TX_CHUNK = 500;
    /** Objektanzahl pro Recalc-Batch im Slice-Modus */
    private const RECALC_CHUNK = 200;

    /**
     * Teilt eine XML-Datei einmalig in sequenzielle JSON-Chunk-Dateien
     * (je TX_CHUNK Objekte), damit Folgescheiben in O(1) direkt ihre
     * naechste Datei lesen koennen (kein O(N^2) xml_skip() mehr).
     *
     * @return int Anzahl erzeugter Chunk-Dateien
     */
    private function splitXmlToChunks(string $xmlPath, string $chunksDir): int
    {
        if (!is_dir($chunksDir) && !@mkdir($chunksDir, 0775, true) && !is_dir($chunksDir)) {
            throw new RuntimeException('Chunk-Verzeichnis konnte nicht angelegt werden: ' . $chunksDir);
        }
        $state = (object)['buf' => [], 'idx' => 0, 'dir' => $chunksDir];
        $flush = static function () use ($state): void {
            if ($state->buf === []) {
                return;
            }
            $file = sprintf('%s/chunk_%06d.json', $state->dir, $state->idx);
            $json = json_encode($state->buf, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($json === false || @file_put_contents($file, $json) === false) {
                throw new RuntimeException('Chunk-Datei konnte nicht geschrieben werden: ' . $file);
            }
            $state->idx++;
            $state->buf = [];
        };
        gramps_stream($xmlPath, self::SECTIONS, static function (string $el, array $obj) use ($state, $flush): void {
            $state->buf[] = [$el, $obj];
            if (count($state->buf) >= self::TX_CHUNK) {
                $flush();
            }
        });
        $flush();
        return (int)$state->idx;
    }

    /** Liest eine Chunk-Datei (Liste von [element, obj]). */
    private function loadChunk(string $chunksDir, int $idx): array
    {
        $file = sprintf('%s/chunk_%06d.json', $chunksDir, $idx);
        $raw = @file_get_contents($file);
        if ($raw === false) {
            throw new RuntimeException('Chunk-Datei fehlt: ' . $file);
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new RuntimeException('Chunk-Datei beschaedigt: ' . $file);
        }
        return $data;
    }

    /** Entfernt ein Chunk-Verzeichnis samt Inhalt. */
    private function removeChunksDir(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }
        $items = @scandir($dir);
        if (is_array($items)) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                @unlink($dir . DIRECTORY_SEPARATOR . $item);
            }
        }
        @rmdir($dir);
    }

    /**
     * $onProgress: optionaler Callback
     *   $onProgress(string $phase, int $processed, string $el = '', array $counts = [])
     * $el ist das zuletzt verarbeitete Objekt-Element (z. B. 'person'),
     * $counts die Anzahl pro Objekt-Typ (nur Durchlauf 1). Z. B. fuer die
     * Fortschrittsanzeige des Hintergrund-Workers.
     */
    public function run(string $file, bool $wipe, bool $ensureSchema = true, bool $recalcAll = true, ?callable $onProgress = null, ?callable $budget = null, ?array $resume = null): array
    {
        if (!is_file($file)) {
            throw new RuntimeException('Datei nicht gefunden.');
        }
        if ($ensureSchema) {
            $this->logStep('Pruefe Datenbankschema ...');
            $this->ensureSchema();
        }

        if ($wipe) {
            $this->wipeData();
        }

        // Im Slice-Modus die Quelldatei einmalig entpacken und in
        // JSON-Chunk-Dateien zerlegen (O(1) pro Folgescheibe statt O(N^2)
        // xml_skip()). Falls ein aelterer Job nur xml_path hat, weiter
        // unterstuetzen.
        $stage = (string)($resume['stage'] ?? 'pass1');
        $c1 = (array)($resume['counts'] ?? []);
        $chunksDir = (string)($resume['chunks_dir'] ?? '');
        $chunkCount = (int)($resume['chunk_count'] ?? 0);
        $xmlPath = '';
        $resumeXmlPath = '';
        $tmpFiles = [];
        $useChunks = false;

        if ($stage === 'post' || $stage === 'recalc') {
            // Nacharbeit braucht weder XML noch Chunk-Dateien
            if ($chunksDir !== '') {
                $this->removeChunksDir($chunksDir);
            }
        } elseif ($chunksDir !== '' && is_dir($chunksDir)) {
            $useChunks = true;
            $this->logStep('Verwende vorbereitete Chunk-Dateien ...');
            $mapFile = $chunksDir . '/mediamap.json';
            if ($stage === 'pass1' && is_file($mapFile)) {
                $loadedMap = json_decode((string)@file_get_contents($mapFile), true);
                if (is_array($loadedMap)) {
                    $this->mediaMap = $loadedMap;
                }
            }
        } else {
            $cachedXml = (string)($resume['xml_path'] ?? '');
            if ($cachedXml !== '' && is_file($cachedXml)) {
                $this->logStep('Verwende vorbereitete XML-Datei ...');
                $xmlPath = $cachedXml;
                $resumeXmlPath = $cachedXml;
                $mapFile = $cachedXml . '.mediamap.json';
                if (is_file($mapFile)) {
                    $loadedMap = json_decode((string)@file_get_contents($mapFile), true);
                    if (is_array($loadedMap)) {
                        $this->mediaMap = $loadedMap;
                    }
                    $tmpFiles[] = $mapFile;
                }
                if ($cachedXml !== $file) {
                    $tmpFiles[] = $cachedXml;
                }
            } else {
                $this->logStep('Bereite Quelldatei vor ...');
                [$xmlPath, $this->mediaMap, $tmpFiles] = $this->prepareSource($file);
                if ($budget !== null) {
                    // Einmalig in Chunk-Dateien zerlegen; danach koennen alle
                    // temporaeren XML-/Archiv-Dateien sofort weg.
                    $chunksDir = $file . '.chunks';
                    $this->logStep('Zerlege XML in Chunk-Dateien ...');
                    $chunkCount = $this->splitXmlToChunks($xmlPath, $chunksDir);
                    if ($this->mediaMap !== []) {
                        @file_put_contents($chunksDir . '/mediamap.json', json_encode($this->mediaMap, JSON_UNESCAPED_UNICODE));
                    }
                    foreach ($tmpFiles as $f) {
                        @unlink($f);
                    }
                    $tmpFiles = [];
                    $xmlPath = '';
                    $useChunks = true;
                }
            }
        }

        // Transaktionen in Chunks: bei grossem Autocommit (eine/fsync pro
        // Zeile) ist der Import auf Windows/InnoDB extrem langsam. Wir
        // committen alle TX_CHUNK Objekte. Ausnahme: ein Aufrufer (WebSync)
        // hat bereits eine aktive Transaktion — dann bleiben wir autocommit-
        // neutral und ueberlassen alles seiner Transaktion.
        $manageTx = !$this->pdo->inTransaction();

        // Hilfsfunktion fuer den gemeinsamen Slice-Resume-Stand
        $makeResume = static function (string $st, array $extra) use (&$c1, $useChunks, $chunksDir, $chunkCount, $resumeXmlPath): array {
            $r = array_merge(['stage' => $st, 'counts' => $c1], $extra);
            if ($useChunks && $chunksDir !== '') {
                $r['chunks_dir'] = $chunksDir;
                $r['chunk_count'] = $chunkCount;
            } elseif ($resumeXmlPath !== '') {
                $r['xml_path'] = $resumeXmlPath;
            }
            return $r;
        };

        $n1 = (int)($resume['pass1'] ?? 0);
        $n2 = (int)($resume['pass2'] ?? 0);
        $elKey = static fn(string $el): string => ['placeobj' => 'place', 'object' => 'media'][$el] ?? $el;

        if ($stage === 'pass1') {
            $this->logStep('Durchlauf 1: Objekte anlegen ...');
            if ($manageTx) {
                $this->pdo->beginTransaction();
            }
            try {
                if ($useChunks) {
                    $cIdx = (int)($resume['pass1_chunk'] ?? 0);
                    while ($cIdx < $chunkCount) {
                        $items = $this->loadChunk($chunksDir, $cIdx);
                        $lastK = '';
                        foreach ($items as [$el, $obj]) {
                            $this->pass1($el, $obj);
                            $lastK = $elKey($el);
                            $c1[$lastK] = ($c1[$lastK] ?? 0) + 1;
                            $n1++;
                        }
                        $cIdx++;
                        if ($manageTx && $this->pdo->inTransaction()) {
                            $this->pdo->commit();
                            $this->pdo->beginTransaction();
                        }
                        if ($onProgress !== null) {
                            $onProgress('pass1', $n1, $lastK, $c1);
                        }
                        if ($budget !== null && !$budget() && $cIdx < $chunkCount) {
                            throw new ImportSliceTimeoutException('Zeitfenster erschoepft');
                        }
                    }
                } else {
                    gramps_stream($xmlPath, self::SECTIONS, function (string $el, array $obj) use (&$n1, &$c1, $manageTx, $onProgress, $budget, $elKey) {
                        $this->pass1($el, $obj);
                        $k = $elKey($el);
                        $c1[$k] = ($c1[$k] ?? 0) + 1;
                        if (++$n1 % self::TX_CHUNK === 0) {
                            if ($manageTx && $this->pdo->inTransaction()) {
                                $this->pdo->commit();
                                $this->pdo->beginTransaction();
                            }
                            if ($onProgress !== null) {
                                $onProgress('pass1', $n1, $k, $c1);
                            }
                            if ($budget !== null && !$budget()) {
                                throw new ImportSliceTimeoutException('Zeitfenster erschoepft');
                            }
                        }
                    }, $n1);
                }
            } catch (ImportSliceTimeoutException $e) {
                if ($manageTx && $this->pdo->inTransaction()) {
                    $this->pdo->commit();
                }
                $extra = ['pass1' => $n1];
                if ($useChunks) {
                    $extra['pass1_chunk'] = $cIdx;
                }
                return ['partial' => true, 'resume' => $makeResume('pass1', $extra)];
            }
            if ($manageTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
            if ($onProgress !== null) {
                $onProgress('pass1', $n1, '', $c1);
            }
            if ($useChunks) {
                @unlink($chunksDir . '/mediamap.json');
            } elseif ($resumeXmlPath !== '') {
                @unlink($resumeXmlPath . '.mediamap.json');
            }
            $stage = 'pass2';
        }

        if ($stage === 'pass2') {
            // Die Handle-Aufloesung ist lazy + pro Chunk batchweise vorgewaermt
            // (siehe prefetchHandles() / lookupHandle()): dadurch werden pro
            // 500 Objekte nur wenige IN(...)-Queries statt tausender Einzel-
            // abfragen abgesetzt.
            $this->logStep('Durchlauf 2: Verknuepfungen aufloesen ...');
            if ($manageTx) {
                $this->pdo->beginTransaction();
            }
            $batchBuf = [];
            $flushPass2Batch = function () use (&$batchBuf): void {
                if ($batchBuf === []) {
                    return;
                }
                $this->prefetchHandlesForBatch($batchBuf);
                foreach ($batchBuf as [$el, $obj]) {
                    $this->pass2($el, $obj);
                }
                $batchBuf = [];
            };
            try {
                if ($useChunks) {
                    $cIdx2 = (int)($resume['pass2_chunk'] ?? 0);
                    while ($cIdx2 < $chunkCount) {
                        $items = $this->loadChunk($chunksDir, $cIdx2);
                        $this->prefetchHandlesForBatch($items);
                        foreach ($items as [$el, $obj]) {
                            $this->pass2($el, $obj);
                            $n2++;
                        }
                        $cIdx2++;
                        if ($manageTx && $this->pdo->inTransaction()) {
                            $this->pdo->commit();
                            $this->pdo->beginTransaction();
                        }
                        if ($onProgress !== null) {
                            $onProgress('pass2', $n2);
                        }
                        if ($budget !== null && !$budget() && $cIdx2 < $chunkCount) {
                            throw new ImportSliceTimeoutException('Zeitfenster erschoepft');
                        }
                    }
                } else {
                    gramps_stream($xmlPath, self::SECTIONS, function (string $el, array $obj) use (&$n2, &$batchBuf, $flushPass2Batch, $manageTx, $onProgress, $budget) {
                        $batchBuf[] = [$el, $obj];
                        $n2++;
                        if (count($batchBuf) >= self::TX_CHUNK) {
                            $flushPass2Batch();
                            if ($manageTx && $this->pdo->inTransaction()) {
                                $this->pdo->commit();
                                $this->pdo->beginTransaction();
                            }
                            if ($onProgress !== null) {
                                $onProgress('pass2', $n2);
                            }
                            if ($budget !== null && !$budget()) {
                                throw new ImportSliceTimeoutException('Zeitfenster erschoepft');
                            }
                        }
                    }, $n2);
                    $flushPass2Batch();
                }
            } catch (ImportSliceTimeoutException $e) {
                if ($manageTx && $this->pdo->inTransaction()) {
                    $this->pdo->commit();
                }
                $extra = ['pass2' => $n2];
                if ($useChunks) {
                    $extra['pass2_chunk'] = $cIdx2;
                }
                return ['partial' => true, 'resume' => $makeResume('pass2', $extra)];
            }
            if ($manageTx && $this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
            if ($onProgress !== null) {
                $onProgress('pass2', $n2);
            }
            // Chunk-Dateien und XML werden fuer post/recalc nicht mehr benoetigt
            if ($useChunks) {
                $this->removeChunksDir($chunksDir);
                $useChunks = false;
                $chunksDir = '';
            }
            $stage = 'post';
        }

        if ($stage === 'post') {
            $this->logStep('Nacharbeit: Geburts-/Todesdaten ableiten ...');
            if ($onProgress !== null) {
                $onProgress('post', $n2);
            }
            $this->postProcess();
            $stage = 'recalc';
            if ($recalcAll && $budget !== null && !$budget()) {
                return ['partial' => true, 'resume' => [
                    'stage' => 'recalc',
                    'counts' => $c1,
                    'pass1' => $n1,
                    'pass2' => $n2,
                    'recalc_people_after' => 0,
                    'recalc_people_done' => false,
                    'recalc_families_after' => 0,
                    'recalc_done' => 0,
                ]];
            }
        }

        // Ereignisse sind die Quelle der Wahrheit: flache Spalten
        // (birth/death/marriage) daraus neu ableiten, ohne Timestamp-Bump
        // (Import soll keine Sync-Aenderungen ausloesen).
        // $recalcAll=false (Sync-Push): evt_recalc_all ist O(gesamte DB)
        // und laeuft auf einer ZWEITEN Verbindung (db()) — innerhalb der
        // Sync-Transaktion blockiert sie an uncommitteten Zeilen. Der
        // Aufrufer rechnet dann gezielt fuer die Batch-Objekte nach.
        if ($recalcAll) {
            $this->logStep('Nacharbeit: Spalten aus Ereignissen ableiten ...');
            require_once __DIR__ . '/events_lib.php';
            if ($budget === null) {
                if ($onProgress !== null) {
                    $onProgress('recalc', $n2);
                }
                evt_recalc_all(false);
            } else {
                // Slice-Modus: recalc in Batches mit Budget-Pruefung, damit
                // der letzte Request auf Hostern nicht in ein Timeout laeuft.
                $pAfter = (int)($resume['recalc_people_after'] ?? 0);
                $pDone = !empty($resume['recalc_people_done']);
                $fAfter = (int)($resume['recalc_families_after'] ?? 0);
                $rDone = (int)($resume['recalc_done'] ?? 0);

                if (!$pDone) {
                    $stP = $this->stmt('SELECT id FROM people WHERE id > ? ORDER BY id LIMIT ' . self::RECALC_CHUNK);
                    while (true) {
                        $stP->execute([$pAfter]);
                        $ids = $stP->fetchAll(PDO::FETCH_COLUMN);
                        if (!$ids) {
                            $pDone = true;
                            break;
                        }
                        foreach ($ids as $pid) {
                            evt_recalc_person((int)$pid, false);
                            $pAfter = (int)$pid;
                            $rDone++;
                        }
                        if ($onProgress !== null) {
                            $onProgress('recalc', $rDone);
                        }
                        if (!$budget()) {
                            return ['partial' => true, 'resume' => [
                                'stage' => 'recalc',
                                'counts' => $c1,
                                'pass1' => $n1,
                                'pass2' => $n2,
                                'recalc_people_after' => $pAfter,
                                'recalc_people_done' => false,
                                'recalc_families_after' => $fAfter,
                                'recalc_done' => $rDone,
                            ]];
                        }
                    }
                }

                $stF = $this->stmt('SELECT id FROM families WHERE id > ? ORDER BY id LIMIT ' . self::RECALC_CHUNK);
                while (true) {
                    $stF->execute([$fAfter]);
                    $ids = $stF->fetchAll(PDO::FETCH_COLUMN);
                    if (!$ids) {
                        break;
                    }
                    foreach ($ids as $fid) {
                        evt_recalc_family((int)$fid, false);
                        $fAfter = (int)$fid;
                        $rDone++;
                    }
                    if ($onProgress !== null) {
                        $onProgress('recalc', $rDone);
                    }
                    if (!$budget()) {
                        return ['partial' => true, 'resume' => [
                            'stage' => 'recalc',
                            'counts' => $c1,
                            'pass1' => $n1,
                            'pass2' => $n2,
                            'recalc_people_after' => $pAfter,
                            'recalc_people_done' => true,
                            'recalc_families_after' => $fAfter,
                            'recalc_done' => $rDone,
                        ]];
                    }
                }
            }
        }

        foreach ($tmpFiles as $f) {
            @unlink($f);
        }
        if ($chunksDir !== '') {
            $this->removeChunksDir($chunksDir);
        }

        // Nach erfolgreichem Import nicht mehr referenzierte Mediendateien
        // aufraeumen (z. B. nach Wipe/Ersetzen oder Altlasten). Nicht in einer
        // laufenden externen Transaktion (WebSync): dort raeumt der Aufrufer
        // erst nach dem Commit auf.
        if ($manageTx) {
            try {
                $clean = media_cleanup_orphans($this->pdo, $this->mediaDir());
                if (!empty($clean['files'])) {
                    $this->logStep(sprintf(
                        'Nicht mehr verwendete Mediendateien entfernt: %d (%s MB).',
                        (int)$clean['deleted'], number_format(((int)$clean['bytes']) / 1048576, 1, ',', '.')
                    ));
                }
                if (!empty($clean['errors'])) {
                    $this->logStep('Medien-Aufraeumen unvollstaendig: ' . implode(', ', array_slice($clean['errors'], 0, 5)));
                }
            } catch (Throwable $e) {
                $this->logStep('Medien-Aufraeumen fehlgeschlagen: ' . $e->getMessage());
            }
            // Verwaiste/alte Handle-Zuordnungen nach dem Import bereinigen.
            try {
                $hs = sync_handles_cleanup($this->pdo);
                if ((int)($hs['removed'] ?? 0) > 0) {
                    $this->logStep(sprintf('Veraltete Handle-Zuordnungen entfernt: %d.', (int)$hs['removed']));
                }
            } catch (Throwable $e) {
                $this->logStep('Handle-Bereinigung fehlgeschlagen: ' . $e->getMessage());
            }
            // Gebuendelte Pflege der abgeleiteten Tabellen nach dem Import.
            try {
                $ds = derived_tables_rebuild($this->pdo);
                $fixed = array_sum((array)($ds['repaired'] ?? []));
                if ($fixed > 0) {
                    $this->logStep(sprintf('Abgeleitete Tabellen bereinigt: %d Aenderungen.', $fixed));
                }
            } catch (Throwable $e) {
                $this->logStep('Bereinigung abgeleiteter Tabellen fehlgeschlagen: ' . $e->getMessage());
            }
            app_cache_clear();
        }

        return $this->stats;
    }

    /* ---------------------------------------------------- Vorbereitung */

    /**
     * Liefert [Pfad zur XML-Datei, Medien-Map, temporäre Dateien].
     * Verarbeitet alle Gramps-Exportvarianten:
     *  - .gramps     gzip-komprimiertes XML
     *  - .gpkg (alt) ZIP mit XML + Medien
     *  - .gpkg (6.x) gzip-tes tar-Archiv (Python tarfile mit PAX-Headern)
     * gzip-Schichten werden wiederholt entfernt, danach tar bzw. ZIP.
     */
    private function prepareSource(string $file): array
    {
        $head = (string)file_get_contents($file, false, null, 0, 4);
        $tmp  = [];

        if (str_starts_with($head, "PK\x03\x04")) {
            // Gramps XML Package als ZIP (aeltere Exporte)
            $xmlPath = $this->extractZip($file, $tmp);
            return [$xmlPath, $this->mediaMap, $tmp];
        }

        // gzip-Schichten abtragen (aussen wie innen, Sicherheitslimit 4)
        $guard = 0;
        while (str_starts_with($head, "\x1f\x8b") && $guard++ < 4) {
            $file = $this->gunzipTo($file, $tmp);
            $head = (string)file_get_contents($file, false, null, 0, 4);
        }

        // tar-Schicht (Gramps 6 exportiert .gpkg als gzip-tes tar-Archiv)
        if ($this->isTarFile($file)) {
            $xmlPath = $this->extractTar($file, $tmp);
            return [$xmlPath, $this->mediaMap, $tmp];
        }

        return [$file, $this->mediaMap, $tmp];
    }

    /**
     * ZIP-Package entpacken: liefert den XML-Pfad und fuellt mediaMap.
     */
    private function extractZip(string $file, array &$tmp): string
    {
        $zip = new ZipArchive();
        if ($zip->open($file) !== true) {
            throw new RuntimeException('Die .gpkg-Datei konnte nicht geoeffnet werden.');
        }
        $xmlEntry = null;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string)$zip->getNameIndex($i);
            if (preg_match('/\.(gramps|xml)$/i', $name)) {
                $xmlEntry = $name;
                break;
            }
        }
        if ($xmlEntry === null) {
            $zip->close();
            throw new RuntimeException('In der .gpkg-Datei wurde keine .gramps/.xml-Datei gefunden.');
        }
        $data = $zip->getFromName($xmlEntry);
        if ($data === false) {
            $zip->close();
            throw new RuntimeException('Die XML-Datei konnte aus dem Archiv nicht gelesen werden.');
        }
        $rawPath = tempnam(sys_get_temp_dir(), 'gramps');
        $tmp[]   = $rawPath;
        file_put_contents($rawPath, $data);
        $xmlPath = $this->maybeGunzip($rawPath, $tmp);

        // Medien entpacken
        $count = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string)$zip->getNameIndex($i);
            if (preg_match('/\.(gramps|xml)$/i', $name) || str_ends_with($name, '/')) {
                continue;
            }
            $content = $zip->getFromIndex($i);
            if ($content === false || $content === '') {
                continue;
            }
            $base  = $this->sanitizeFileName(basename(str_replace('\\', '/', $name)));
            $tmpFile = tempnam(sys_get_temp_dir(), 'gmedia');
            if ($tmpFile === false) {
                continue;
            }
            if (@file_put_contents($tmpFile, $content) === false) {
                @unlink($tmpFile);
                continue;
            }
            $store = $this->storeMediaTemp($base, $tmpFile, (string)md5($content));
            if ($store !== null) {
                $this->mediaMap[basename(str_replace('\\', '/', $name))] = $store;
                $count++;
            }
        }
        $zip->close();
        $this->logStep(sprintf('.gpkg (ZIP) entpackt: %d Mediendatei(en) nach assets/media.', $count));
        return $xmlPath;
    }

    /**
     * tar-Archiv (Gramps-6-.gpkg) entpacken: liefert den XML-Pfad und
     * fuellt mediaMap. Beruecksichtigt PAX-Header ('x'/'X') fuer lange
     * bzw. UTF-8-Namen und GNU-Longname ('L').
     */
    private function extractTar(string $tarPath, array &$tmp): string
    {
        $fh = fopen($tarPath, 'rb');
        if ($fh === false) {
            throw new RuntimeException('Das tar-Archiv konnte nicht geoeffnet werden.');
        }
        $xmlPath  = null;
        $paxPath  = '';   // path= aus dem letzten PAX-Header (naechster Eintrag)
        $mediaN   = 0;

        try {
            while (true) {
                $header = $this->readExact($fh, 512);
                if ($header === null || strlen($header) < 512
                        || $header === str_repeat("\0", 512)) {
                    break; // Ende des Archivs
                }
                $name     = rtrim(substr($header, 0, 100), "\0");
                $sizeOct  = trim(substr($header, 124, 12));
                $size     = $sizeOct === '' ? 0 : (int)octdec($sizeOct);
                $typeflag = $header[156] ?? ' ';
                $payload  = (int)ceil($size / 512) * 512;

                // PAX-/Global-Header: nur fuer Namen relevant, Payload lesen
                if ($typeflag === 'x' || $typeflag === 'X' || $typeflag === 'g') {
                    $body = $payload > 0 ? (string)$this->readExact($fh, $payload) : '';
                    if ($typeflag !== 'g') {
                        $paxPath = self::paxPathFromHeader($body);
                    }
                    continue;
                }
                if ($typeflag === 'L') { // GNU longname
                    $long = $payload > 0 ? rtrim((string)$this->readExact($fh, $payload), "\0") : '';
                    if ($long !== '') {
                        $name = $long;
                    }
                    continue;
                }
                if ($paxPath !== '') {
                    $name    = $paxPath;
                    $paxPath = '';
                }

                $isData = (bool)preg_match('/\.(gramps|xml)$/i', $name);
                $isDir  = $typeflag === '5' || substr($name, -1) === '/';

                // XML-/Dateneintrag (der erste gewinnt)
                if ($isData && $xmlPath === null) {
                    $xmlPath = tempnam(sys_get_temp_dir(), 'gramps');
                    $tmp[]   = $xmlPath;
                    $out = fopen($xmlPath, 'wb');
                    if ($out === false) {
                        throw new RuntimeException('Temporaere XML-Datei nicht beschreibbar.');
                    }
                    $this->copyPayload($fh, $payload, $size, $out);
                    fclose($out);
                    continue;
                }
                if ($isData || $isDir) {
                    $this->copyPayload($fh, $payload, $size, null); //Payload verwerfen
                    continue;
                }

                // Mediendatei direkt nach assets/media schreiben
                $base = basename(str_replace('\\', '/', $name));
                if ($base === '' || $base === '.' || $base === '..') {
                    $this->copyPayload($fh, $payload, $size, null);
                    continue;
                }
                $safe = $this->sanitizeFileName($base);
                // Erst in eine temporaere Datei streamen, dann (dedupliziert)
                // nach assets/media uebernehmen.
                $tmpFile = tempnam(sys_get_temp_dir(), 'gmedia');
                $out = $tmpFile !== false ? fopen($tmpFile, 'wb') : false;
                if ($out !== false) {
                    $ok = $this->copyPayload($fh, $payload, $size, $out);
                    fclose($out);
                    if ($ok) {
                        $store = $this->storeMediaTemp($safe, $tmpFile, (string)md5_file($tmpFile));
                        if ($store !== null) {
                            $this->mediaMap[$base] = $store;
                            $mediaN++;
                        }
                    } else {
                        @unlink($tmpFile);
                    }
                } else {
                    if ($tmpFile !== false) {
                        @unlink($tmpFile);
                    }
                    $this->copyPayload($fh, $payload, $size, null);
                }
            }
        } finally {
            fclose($fh);
        }

        if ($xmlPath === null) {
            throw new RuntimeException('Im tar-Archiv wurde keine .gramps/.xml-Datei gefunden.');
        }
        // data.gramps ist selbst gzip-komprimiertes XML
        $xmlPath = $this->maybeGunzip($xmlPath, $tmp);
        $this->logStep(sprintf('.gpkg (tar) entpackt: %d Mediendatei(en) nach assets/media.', $mediaN));
        return $xmlPath;
    }

    /**
     * Entpackt die Datei, falls sie gzip ist; liefert den XML-Pfad.
     */
    private function maybeGunzip(string $path, array &$tmp): string
    {
        $head = (string)file_get_contents($path, false, null, 0, 2);
        if ($head !== "\x1f\x8b") {
            return $path;
        }
        return $this->gunzipTo($path, $tmp);
    }

    /**
     * Entpackt gzip nach einer temporaeren Datei (wird in $tmp registriert).
     */
    private function gunzipTo(string $gzPath, array &$tmp): string
    {
        $in = gzopen($gzPath, 'rb');
        if ($in === false) {
            throw new RuntimeException('Die gzip-Datei konnte nicht geoeffnet werden.');
        }
        $outPath = tempnam(sys_get_temp_dir(), 'gramps');
        $tmp[]   = $outPath;
        $out = fopen($outPath, 'wb');
        while (!gzeof($in)) {
            $chunk = gzread($in, 65536);
            if ($chunk === false || $chunk === '') {
                break;
            }
            fwrite($out, $chunk);
        }
        fclose($out);
        gzclose($in);
        return $outPath;
    }

    /**
     * True, wenn die Datei ein (unkomprimiertes) tar-Archiv ist.
     */
    private function isTarFile(string $path): bool
    {
        $magic = (string)file_get_contents($path, false, null, 257, 5);
        return $magic === 'ustar';
    }

    /**
     * Liest $payload Bytes; schreibt die ersten $dataBytes nach $out
     * (oder verwirft alles, wenn $out null ist). Padding bleibt liegen.
     */
    private function copyPayload($fh, int $payload, int $dataBytes, $out): bool
    {
        $remaining = $payload;
        $written   = 0;
        while ($remaining > 0) {
            $chunk = $this->readExact($fh, min(65536, $remaining));
            if ($chunk === null) {
                return false;
            }
            $remaining -= strlen($chunk);
            if ($out !== null && $written < $dataBytes) {
                $take = substr($chunk, 0, $dataBytes - $written);
                fwrite($out, $take);
                $written += strlen($take);
            }
        }
        return true;
    }

    /**
     * Liest genau $len Bytes vom Stream; null bei EOF oder Lesefehler.
     */
    private function readExact($fh, int $len): ?string
    {
        $buf = '';
        while (strlen($buf) < $len) {
            $chunk = fread($fh, $len - strlen($buf));
            if ($chunk === false || $chunk === '') {
                return null;
            }
            $buf .= $chunk;
        }
        return $buf;
    }

    /**
     * extrahiert path= aus der Payload eines PAX-Extended-Headers.
     */
    private static function paxPathFromHeader(string $body): string
    {
        $path = '';
        $len  = strlen($body);
        $pos  = 0;
        while ($pos + 2 < $len) {
            $nl = strpos($body, "\n", $pos);
            if ($nl === false) {
                break;
            }
            $sp     = strpos($body, ' ', $pos);
            $recLen = ($sp !== false && $sp < $nl) ? (int)substr($body, $pos, $sp - $pos) : 0;
            if ($recLen <= 0) {
                break; // unbrauchbar — Abbruch statt Endlosschleife
            }
            // Schluessel-Wert liegt hinter der Laengenzahl: "<len> key=value\n"
            $keyPos = $sp + 1;
            $recEnd = min($nl + 1, $pos + $recLen);
            $kv     = substr($body, $keyPos, max(0, $recEnd - $keyPos - 1));
            if (strncmp($kv, 'path=', 5) === 0) {
                $path = substr($kv, 5);
            }
            $pos += $recLen;
        }
        return $path;
    }

    /**
     * Zielverzeichnis fuer importierte Medien (stellt es ggf. her).
     */
    private function mediaDir(): string
    {
        $dir = $this->mediaDirOverride ?? (__DIR__ . '/../assets/media');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir;
    }

    private function sanitizeFileName(string $name): string
    {
        // Unicode (z. B. Umlaute) erhalten; nur unsichere Zeichen ersetzen
        return media_sanitize_file_name($name);
    }

    /**
     * Laedt vorhandene media.checksum-Werte -> Dateiname als Kandidaten fuer
     * die Deduplizierung. Die Checksumme wird vor der Wiederverwendung immer
     * am tatsaechlichen Dateiinhalt geprueft.
     */
    private function loadMediaChecksumIndex(): void
    {
        if ($this->mediaChecksumIndexLoaded) {
            return;
        }
        $this->mediaChecksumIndexLoaded = true;
        try {
            $st = $this->pdo->query(
                "SELECT file_name, checksum FROM media
                  WHERE file_name IS NOT NULL AND file_name <> ''
                    AND checksum IS NOT NULL AND checksum <> ''"
            );
            foreach ($st as $r) {
                $fn = trim((string)$r['file_name']);
                if ($fn === '' || !media_valid_file_name($fn) || $fn[0] === '.') {
                    continue;
                }
                $cs = strtolower(trim((string)$r['checksum']));
                if ($cs === '') {
                    continue;
                }
                $this->mediaChecksumIndex[$cs][] = $fn;
            }
        } catch (Throwable $e) {
            // Index ist nur eine Optimierung; ohne ihn greift die Dateipruefung.
        }
    }

    /**
     * Uebernimmt eine temporaere Mediendatei nach assets/media.
     *
     * Deduplizierung: Existiert bereits eine Datei mit identischem Inhalt
     * (gleiche MD5, z. B. aus media.checksum oder gleichem Basisnamen),
     * wird diese wiederverwendet statt eine neue _n-Kopie anzulegen.
     * Rueckgabe: gespeicherter Dateiname oder null.
     */
    private function storeMediaTemp(string $base, string $tmpPath, string $md5): ?string
    {
        $dir = $this->mediaDir();
        $md5 = strtolower($md5);

        // 1) Bereits in diesem Import gespeicherte Datei mit gleichem Inhalt
        if (isset($this->mediaMd5Stored[$md5])) {
            @unlink($tmpPath);
            return $this->mediaMd5Stored[$md5];
        }

        // 2) Bestehendes Medium mit gleicher Checksumme (media.checksum)
        $this->loadMediaChecksumIndex();
        if (!empty($this->mediaChecksumIndex[$md5])) {
            foreach ($this->mediaChecksumIndex[$md5] as $candidate) {
                if (!media_valid_file_name($candidate)) {
                    continue;
                }
                $p = $dir . '/' . $candidate;
                if (is_file($p) && @md5_file($p) === $md5) {
                    $this->mediaMd5Stored[$md5] = $candidate;
                    @unlink($tmpPath);
                    return $candidate;
                }
            }
        }

        // 3) Basisnamen und _1.._n pruefen: gleicher Inhalt => wiederverwenden,
        //    erster freier Name => ablegen.
        $info = pathinfo($base);
        $stem = (string)($info['filename'] ?? '');
        if ($stem === '') {
            $stem = 'media';
        }
        $ext = isset($info['extension']) && $info['extension'] !== '' ? '.' . $info['extension'] : '';
        for ($n = 0; $n < 100000; $n++) {
            $name = $n === 0 ? $base : $stem . '_' . $n . $ext;
            $p = $dir . '/' . $name;
            if (is_file($p)) {
                if (@md5_file($p) === $md5) {
                    $this->mediaMd5Stored[$md5] = $name;
                    @unlink($tmpPath);
                    return $name;
                }
                continue;
            }
            if (@rename($tmpPath, $p) || (@copy($tmpPath, $p) && @unlink($tmpPath))) {
                @unlink($tmpPath);
                $this->mediaMd5Stored[$md5] = $name;
                $this->mediaChecksumIndex[$md5][] = $name;
                return $name;
            }
            @unlink($tmpPath);
            return null;
        }
        @unlink($tmpPath);
        return null;
    }

    /* ---------------------------------------------------- Schema */

    /**
     * Schema sicherstellen. Oeffentlich, damit Aufrufer (WebSync-API) es
     * VOR dem Oeffnen einer Transaktion ausfuehren koennen: CREATE/ALTER
     * sind DDL und loesen in MySQL/MariaDB ein implizites Commit aus.
     */
    public function ensureSchema(): void
    {
        $ddl = [
            'CREATE TABLE IF NOT EXISTS person_names (
                id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
                person_id    INT UNSIGNED NOT NULL,
                name_type    VARCHAR(50) NOT NULL DEFAULT \'\',
                given_names  VARCHAR(255) NOT NULL DEFAULT \'\',
                surname      VARCHAR(255) NOT NULL DEFAULT \'\',
                prefix       VARCHAR(50) NOT NULL DEFAULT \'\',
                suffix       VARCHAR(50) NOT NULL DEFAULT \'\',
                family_nick  VARCHAR(100) NOT NULL DEFAULT \'\',
                patronymic   VARCHAR(100) NOT NULL DEFAULT \'\',
                title        VARCHAR(50) NOT NULL DEFAULT \'\',
                is_primary   TINYINT(1) NOT NULL DEFAULT 0,
                PRIMARY KEY (id),
                KEY idx_person (person_id),
                CONSTRAINT fk_pn_person FOREIGN KEY (person_id) REFERENCES people(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            // Mehrere Nachnamen pro Name (Gramps surname_list): jeder Eintrag
            // mit eigenem prefix/connector/prim/derivation. Laesst Gramps das
            // erste <surname>-Element (person_names-Spalten) als Fallback fuer
            // Zeilen ohne Kinder (z. B. GEDCOM-Import) zu.
            'CREATE TABLE IF NOT EXISTS person_name_surnames (
                id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
                name_id      INT UNSIGNED NOT NULL,
                ord          SMALLINT NOT NULL DEFAULT 0,
                surname      VARCHAR(255) NOT NULL DEFAULT \'\',
                prefix       VARCHAR(50) NOT NULL DEFAULT \'\',
                connector    VARCHAR(10) NOT NULL DEFAULT \'\',
                is_primary   TINYINT(1) NOT NULL DEFAULT 1,
                derivation   VARCHAR(50) NOT NULL DEFAULT \'\',
                PRIMARY KEY (id),
                KEY idx_pns_name (name_id),
                CONSTRAINT fk_pns_name FOREIGN KEY (name_id) REFERENCES person_names(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE IF NOT EXISTS place_alt_names (
                id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
                place_id  INT UNSIGNED NOT NULL,
                name      VARCHAR(255) NOT NULL,
                lang      VARCHAR(20) NOT NULL DEFAULT \'\',
                date_raw  VARCHAR(80) NOT NULL DEFAULT \'\',
                PRIMARY KEY (id),
                KEY idx_place (place_id),
                CONSTRAINT fk_pan_place FOREIGN KEY (place_id) REFERENCES places(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE IF NOT EXISTS attributes (
                id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
                ref_type   VARCHAR(20) NOT NULL,
                ref_id     INT UNSIGNED NOT NULL,
                attr_type  VARCHAR(100) NOT NULL DEFAULT \'\',
                attr_value TEXT NULL,
                PRIMARY KEY (id),
                KEY idx_ref (ref_type, ref_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE IF NOT EXISTS urls (
                id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
                ref_type    VARCHAR(20) NOT NULL,
                ref_id      INT UNSIGNED NOT NULL,
                href        VARCHAR(500) NOT NULL,
                link_type   VARCHAR(100) NOT NULL DEFAULT \'\',
                description TEXT NULL,
                PRIMARY KEY (id),
                KEY idx_ref (ref_type, ref_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE IF NOT EXISTS tags (
                id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
                gramps_id VARCHAR(20) NOT NULL,
                name      VARCHAR(100) NOT NULL,
                color     VARCHAR(20) NOT NULL DEFAULT \'\',
                PRIMARY KEY (id),
                UNIQUE KEY uq_gramps_id (gramps_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE IF NOT EXISTS tag_links (
                tag_id   INT UNSIGNED NOT NULL,
                ref_type VARCHAR(20) NOT NULL,
                ref_id   INT UNSIGNED NOT NULL,
                PRIMARY KEY (tag_id, ref_type, ref_id),
                KEY idx_ref (ref_type, ref_id),
                CONSTRAINT fk_tl_tag FOREIGN KEY (tag_id) REFERENCES tags(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE IF NOT EXISTS person_citations (
                person_id   INT UNSIGNED NOT NULL,
                citation_id INT UNSIGNED NOT NULL,
                PRIMARY KEY (person_id, citation_id),
                KEY idx_citation (citation_id),
                CONSTRAINT fk_pc_person FOREIGN KEY (person_id)   REFERENCES people(id)    ON DELETE CASCADE,
                CONSTRAINT fk_pc_cit    FOREIGN KEY (citation_id) REFERENCES citations(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE IF NOT EXISTS event_citations (
                event_id    INT UNSIGNED NOT NULL,
                citation_id INT UNSIGNED NOT NULL,
                PRIMARY KEY (event_id, citation_id),
                KEY idx_citation (citation_id),
                CONSTRAINT fk_ec_event FOREIGN KEY (event_id)    REFERENCES events(id)    ON DELETE CASCADE,
                CONSTRAINT fk_ec_cit   FOREIGN KEY (citation_id) REFERENCES citations(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE IF NOT EXISTS note_links (
                note_id  INT UNSIGNED NOT NULL,
                ref_type VARCHAR(20) NOT NULL,
                ref_id   INT UNSIGNED NOT NULL,
                PRIMARY KEY (note_id, ref_type, ref_id),
                KEY idx_ref (ref_type, ref_id),
                CONSTRAINT fk_nl_note FOREIGN KEY (note_id) REFERENCES notes(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE IF NOT EXISTS person_associations (
                person_id  INT UNSIGNED NOT NULL,
                other_id   INT UNSIGNED NOT NULL,
                assoc_type VARCHAR(50) NOT NULL DEFAULT \'\',
                PRIMARY KEY (person_id, other_id),
                KEY idx_other (other_id),
                CONSTRAINT fk_pa_person FOREIGN KEY (person_id) REFERENCES people(id) ON DELETE CASCADE,
                CONSTRAINT fk_pa_other  FOREIGN KEY (other_id)  REFERENCES people(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE IF NOT EXISTS event_families (
                event_id  INT UNSIGNED NOT NULL,
                family_id INT UNSIGNED NOT NULL,
                PRIMARY KEY (event_id, family_id),
                KEY idx_family (family_id),
                CONSTRAINT fk_ef_event  FOREIGN KEY (event_id)  REFERENCES events(id)   ON DELETE CASCADE,
                CONSTRAINT fk_ef_family FOREIGN KEY (family_id) REFERENCES families(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
        ];
        foreach ($ddl as $sql) {
            $this->pdo->exec($sql);
        }

        // Spalten ergaenzen, die eine alte Installation nicht hat
        $this->ensureColumn('people',    'name_key',        "VARCHAR(255) NOT NULL DEFAULT '' AFTER surname");
        $this->ensureColumn('people',    'birth_date_raw',  "VARCHAR(60) NULL AFTER birth_place");
        $this->ensureColumn('people',    'death_date_raw',  "VARCHAR(60) NULL AFTER death_place");
        $this->ensureColumn('families',  'rel_type',        "VARCHAR(50) NOT NULL DEFAULT '' AFTER wife_id");
        $this->ensureColumn('families',  'marriage_date_raw', "VARCHAR(60) NULL AFTER marriage_date");
        $this->ensureColumn('events',    'date_raw',        "VARCHAR(80) NULL AFTER date_val");
        $this->ensureColumn('places',    'parent_id',       "INT UNSIGNED NULL");
        $this->ensureColumn('sources',   'repository_id',   "INT UNSIGNED NULL");
        $this->ensureColumn('sources',   'call_number',     "VARCHAR(100) NOT NULL DEFAULT ''");
        $this->ensureColumn('sources',   'medium',          "VARCHAR(50) NOT NULL DEFAULT ''");
        $this->ensureColumn('citations', 'media_id',        "INT UNSIGNED NULL");
        $this->ensureColumn('citations', 'confidence',      "TINYINT UNSIGNED NULL");
        $this->ensureColumn('citations', 'date_val',        "DATE NULL");
        $this->ensureColumn('citations', 'date_raw',        "VARCHAR(60) NULL");
        $this->ensureColumn('notes',     'note_type',       "VARCHAR(50) NOT NULL DEFAULT '' AFTER gramps_id");
        $this->ensureColumn('media',     'date_val',        "DATE NULL");
        $this->ensureColumn('media',     'date_raw',        "VARCHAR(60) NULL");

        // Fremdschluessel fuer neue Spalten
        $this->ensureIndex('places', 'idx_parent', 'KEY idx_parent (parent_id)');
        $this->ensureIndex('sources', 'idx_repo', 'KEY idx_repo (repository_id)');
        $this->ensureIndex('citations', 'idx_media', 'KEY idx_media (media_id)');
        $this->ensureFk('places', 'fk_place_parent', 'FOREIGN KEY (parent_id) REFERENCES places(id) ON DELETE SET NULL');
        $this->ensureFk('sources', 'fk_src_repo', 'FOREIGN KEY (repository_id) REFERENCES repositories(id) ON DELETE SET NULL');
        $this->ensureFk('citations', 'fk_cit_media', 'FOREIGN KEY (media_id) REFERENCES media(id) ON DELETE SET NULL');

        // ------------------------------------------------------------
        // Roundtrip-Erweiterungen: Daten, die Gramps exportiert und der
        // Import bisher verworfen hat (Tags, Quellen-Titel, Zitate an
        // Events/Familien/Orten, Namen, Adressen, Reihenfolgen).
        // ------------------------------------------------------------
        $ddl2 = [
            'CREATE TABLE IF NOT EXISTS name_citations (
                id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
                name_id     INT UNSIGNED NOT NULL,
                citation_id INT UNSIGNED NOT NULL,
                ord         INT NULL,
                PRIMARY KEY (id),
                KEY idx_name (name_id),
                KEY idx_citation (citation_id),
                CONSTRAINT fk_nc_name FOREIGN KEY (name_id)     REFERENCES person_names(id) ON DELETE CASCADE,
                CONSTRAINT fk_nc_cit  FOREIGN KEY (citation_id) REFERENCES citations(id)    ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE IF NOT EXISTS family_citations (
                id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
                family_id   INT UNSIGNED NOT NULL,
                citation_id INT UNSIGNED NOT NULL,
                ord         INT NULL,
                PRIMARY KEY (id),
                KEY idx_family (family_id),
                KEY idx_citation (citation_id),
                CONSTRAINT fk_famcit_family FOREIGN KEY (family_id)   REFERENCES families(id)  ON DELETE CASCADE,
                CONSTRAINT fk_famcit_cit    FOREIGN KEY (citation_id) REFERENCES citations(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE IF NOT EXISTS place_citations (
                id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
                place_id    INT UNSIGNED NOT NULL,
                citation_id INT UNSIGNED NOT NULL,
                ord         INT NULL,
                PRIMARY KEY (id),
                KEY idx_place (place_id),
                KEY idx_citation (citation_id),
                CONSTRAINT fk_plc_place FOREIGN KEY (place_id)    REFERENCES places(id)    ON DELETE CASCADE,
                CONSTRAINT fk_plc_cit   FOREIGN KEY (citation_id) REFERENCES citations(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE IF NOT EXISTS source_repositories (
                id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
                source_id INT UNSIGNED NOT NULL,
                repo_id   INT UNSIGNED NOT NULL,
                callno    VARCHAR(100) NOT NULL DEFAULT \'\',
                medium    VARCHAR(50)  NOT NULL DEFAULT \'\',
                ord       INT NULL,
                PRIMARY KEY (id),
                KEY idx_source (source_id),
                CONSTRAINT fk_sr_source FOREIGN KEY (source_id) REFERENCES sources(id)      ON DELETE CASCADE,
                CONSTRAINT fk_sr_repo   FOREIGN KEY (repo_id)   REFERENCES repositories(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE IF NOT EXISTS place_locations (
                id       INT UNSIGNED NOT NULL AUTO_INCREMENT,
                place_id INT UNSIGNED NOT NULL,
                street   VARCHAR(255) NOT NULL DEFAULT \'\',
                locality VARCHAR(100) NOT NULL DEFAULT \'\',
                city     VARCHAR(100) NOT NULL DEFAULT \'\',
                parish   VARCHAR(100) NOT NULL DEFAULT \'\',
                county   VARCHAR(100) NOT NULL DEFAULT \'\',
                state    VARCHAR(100) NOT NULL DEFAULT \'\',
                country  VARCHAR(100) NOT NULL DEFAULT \'\',
                postal   VARCHAR(20)  NOT NULL DEFAULT \'\',
                phone    VARCHAR(50)  NOT NULL DEFAULT \'\',
                ord      INT NULL,
                PRIMARY KEY (id),
                KEY idx_place (place_id),
                CONSTRAINT fk_ploc_place FOREIGN KEY (place_id) REFERENCES places(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            // Alle Enclosure-Verweise eines Ortes in Dokumentreihenfolge
            // (Gramps kann denselben Ort mehrfach referenzieren; der Export
            // braucht die volle Liste, nicht nur places.parent_id).
            'CREATE TABLE IF NOT EXISTS place_parents (
                id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
                place_id        INT UNSIGNED NOT NULL,
                parent_place_id INT UNSIGNED NOT NULL,
                ord             INT NULL,
                PRIMARY KEY (id),
                KEY idx_pp_place (place_id, ord),
                CONSTRAINT fk_pp_place  FOREIGN KEY (place_id)        REFERENCES places(id) ON DELETE CASCADE,
                CONSTRAINT fk_pp_parent FOREIGN KEY (parent_place_id) REFERENCES places(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            // parentin-Verweise einer Person in Dokumentreihenfolge
            // (der Export schreibt parentin in dieser Reihenfolge; die
            // families-Ableitung nach id war eine andere Ordnung).
            'CREATE TABLE IF NOT EXISTS person_parentins (
                id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
                person_id  INT UNSIGNED NOT NULL,
                family_id  INT UNSIGNED NOT NULL,
                ord        INT NULL,
                PRIMARY KEY (id),
                KEY idx_ppi_person (person_id, ord),
                CONSTRAINT fk_ppi_person FOREIGN KEY (person_id) REFERENCES people(id)   ON DELETE CASCADE,
                CONSTRAINT fk_ppi_family FOREIGN KEY (family_id) REFERENCES families(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            // citationref-Kinder innerhalb eines <childref> einer Familie
            // (sehr selten; der Export braucht sie fuer die Verschachtelung).
            'CREATE TABLE IF NOT EXISTS childref_citations (
                id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
                family_id   INT UNSIGNED NOT NULL,
                child_id    INT UNSIGNED NOT NULL,
                citation_id INT UNSIGNED NOT NULL,
                ord         INT NULL,
                PRIMARY KEY (id),
                KEY idx_crc_childref (family_id, child_id, ord),
                CONSTRAINT fk_crc_family   FOREIGN KEY (family_id)   REFERENCES families(id)  ON DELETE CASCADE,
                CONSTRAINT fk_crc_child    FOREIGN KEY (child_id)    REFERENCES people(id)    ON DELETE CASCADE,
                CONSTRAINT fk_crc_citation FOREIGN KEY (citation_id) REFERENCES citations(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            // <objref>-Medienverweise auf Person/Familie/Ereignis/Zitat/Quelle/
            // Ort in Dokumentreihenfolge. Der Desktop-Export schreibt sie an
            // fester Position inside jedes Objekts; der Export braucht die
            // exakte Reihenfolge (media.person_id/citations.media_id reichen
            // dafuer nicht, weil sie keine Ordnung und kein priv koennen).
            'CREATE TABLE IF NOT EXISTS object_objrefs (
                id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
                obj_type  VARCHAR(20) NOT NULL,
                obj_id    INT UNSIGNED NOT NULL,
                media_id  INT UNSIGNED NOT NULL,
                ord       INT NOT NULL DEFAULT 0,
                priv      TINYINT(1) NOT NULL DEFAULT 0,
                PRIMARY KEY (id),
                UNIQUE KEY uq_objref (obj_type, obj_id, ord),
                KEY idx_or_media (media_id),
                CONSTRAINT fk_or_media FOREIGN KEY (media_id) REFERENCES media(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE IF NOT EXISTS trash (
                id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id     INT UNSIGNED NOT NULL DEFAULT 0,
                user_name   VARCHAR(100) NOT NULL DEFAULT \'\',
                object_type VARCHAR(50) NOT NULL,
                object_id   INT UNSIGNED NOT NULL,
                gramps_id   VARCHAR(100) NOT NULL DEFAULT \'\',
                label       VARCHAR(255) NOT NULL DEFAULT \'\',
                payload     MEDIUMTEXT NOT NULL,
                deleted_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_trash_user (user_id, deleted_at),
                KEY idx_trash_type (object_type),
                KEY idx_trash_deleted (deleted_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE IF NOT EXISTS saved_searches (
                id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id    INT UNSIGNED NOT NULL,
                name       VARCHAR(100) NOT NULL,
                params     TEXT NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_saved_search_user_name (user_id, name),
                KEY idx_saved_search_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE IF NOT EXISTS tree_views (
                id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id    INT UNSIGNED NOT NULL,
                name       VARCHAR(100) NOT NULL,
                params     TEXT NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_tree_view_user_name (user_id, name),
                KEY idx_tree_view_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE IF NOT EXISTS app_errors (
                id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
                created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                level       VARCHAR(20) NOT NULL DEFAULT \'error\',
                source      VARCHAR(100) NOT NULL DEFAULT \'\',
                message     TEXT NOT NULL,
                context     TEXT NULL,
                request_uri VARCHAR(500) NOT NULL DEFAULT \'\',
                user_id     INT UNSIGNED NULL,
                ip          VARCHAR(45) NOT NULL DEFAULT \'\',
                file        VARCHAR(255) NOT NULL DEFAULT \'\',
                line        INT UNSIGNED NULL,
                PRIMARY KEY (id),
                KEY idx_app_errors_time (created_at),
                KEY idx_app_errors_level (level)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE IF NOT EXISTS share_links (
                id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
                token_hash  CHAR(64) NOT NULL,
                label       VARCHAR(100) NOT NULL DEFAULT \'\',
                expires_at  DATETIME NOT NULL,
                created_by  INT UNSIGNED NOT NULL DEFAULT 0,
                created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                revoked_at  DATETIME NULL,
                last_used_at DATETIME NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_share_token (token_hash),
                KEY idx_share_expires (expires_at),
                KEY idx_share_creator (created_by)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE IF NOT EXISTS merge_log (
                id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
                user_id           INT UNSIGNED NOT NULL DEFAULT 0,
                user_name         VARCHAR(100) NOT NULL DEFAULT \'\',
                object_type       VARCHAR(20) NOT NULL,
                target_id         INT UNSIGNED NOT NULL,
                target_gramps_id  VARCHAR(100) NOT NULL DEFAULT \'\',
                target_label      VARCHAR(255) NOT NULL DEFAULT \'\',
                source_id         INT UNSIGNED NOT NULL,
                source_gramps_id  VARCHAR(100) NOT NULL DEFAULT \'\',
                source_label      VARCHAR(255) NOT NULL DEFAULT \'\',
                target_before     MEDIUMTEXT NOT NULL,
                target_after      MEDIUMTEXT NOT NULL,
                source_row        MEDIUMTEXT NOT NULL,
                operations        LONGTEXT NOT NULL,
                created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                undone_at         DATETIME NULL,
                undone_by         VARCHAR(100) NOT NULL DEFAULT \'\',
                PRIMARY KEY (id),
                KEY idx_merge_user (user_id, created_at),
                KEY idx_merge_type (object_type),
                KEY idx_merge_target (object_type, target_id),
                KEY idx_merge_source (object_type, source_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
        ];
        foreach ($ddl2 as $sql) {
            $this->pdo->exec($sql);
        }

        // Neue Spalten fuer bestehende Installationen mittragen
        $colDefs = [
            'person_names' => [
                'call',     "VARCHAR(100) NOT NULL DEFAULT ''",
                'nick',     "VARCHAR(255) NOT NULL DEFAULT ''",
                'group_as', "VARCHAR(100) NOT NULL DEFAULT ''",
                // Herkunftsvermerk des Nachnamens (Gramps: <surname derivation="...">)
                'derivation', "VARCHAR(100) NOT NULL DEFAULT ''",
                // Gramps schreibt <surname> auch leer, laesst das Element weg,
                // wenn ueberhaupt kein Nachname-Objekt existiert. Das Flag
                // macht den Unterschied im Export rekonstruierbar.
                'surname_present', 'TINYINT(1) NOT NULL DEFAULT 1',
            ],
            // LDS-Anordination (Temple-Record) einer Person: Typ + Ort flach
            'people' => [
                'lds_ord_type',     "VARCHAR(20) NOT NULL DEFAULT ''",
                'lds_ord_place_id', 'INT UNSIGNED NULL',
            ],
            'tags' => [
                'priority',    'INT NULL',
                'sync_handle', "VARCHAR(32) NOT NULL DEFAULT ''",
                'change_ts',   'BIGINT NULL',
            ],
            'places' => [
                'title',        "VARCHAR(255) NOT NULL DEFAULT ''",
                'loc_street',   "VARCHAR(255) NOT NULL DEFAULT ''",
                'loc_locality', "VARCHAR(100) NOT NULL DEFAULT ''",
                'loc_city',     "VARCHAR(100) NOT NULL DEFAULT ''",
                'loc_parish',   "VARCHAR(100) NOT NULL DEFAULT ''",
                'loc_county',   "VARCHAR(100) NOT NULL DEFAULT ''",
                'loc_state',    "VARCHAR(100) NOT NULL DEFAULT ''",
                'loc_country',  "VARCHAR(100) NOT NULL DEFAULT ''",
                'loc_postal',   "VARCHAR(20)  NOT NULL DEFAULT ''",
                'loc_phone',    "VARCHAR(50)  NOT NULL DEFAULT ''",
            ],
            'sources' => [
                'abbrev', "VARCHAR(255) NOT NULL DEFAULT ''",
            ],
            'citations' => [
                'date_type',    'VARCHAR(10) NULL',
                'date_quality', 'VARCHAR(12) NULL',
                'date_kind',    'VARCHAR(8) NULL',
                // Vertraulichkeits-Flag (Gramps: priv="1"-Attribut)
                'priv',         'TINYINT(1) NOT NULL DEFAULT 0',
            ],
            'events' => [
                'date_type',    'VARCHAR(10) NULL',
                'date_quality', 'VARCHAR(12) NULL',
                'date_kind',    'VARCHAR(8) NULL',
                'priv',         'TINYINT(1) NOT NULL DEFAULT 0',
            ],
            'families' => [
                'priv',         'TINYINT(1) NOT NULL DEFAULT 0',
            ],
            'repositories' => [
                'addr_street',   "VARCHAR(255) NOT NULL DEFAULT ''",
                'addr_locality', "VARCHAR(100) NOT NULL DEFAULT ''",
                'addr_city',     "VARCHAR(100) NOT NULL DEFAULT ''",
                'addr_county',   "VARCHAR(100) NOT NULL DEFAULT ''",
                'addr_state',    "VARCHAR(100) NOT NULL DEFAULT ''",
                'addr_country',  "VARCHAR(100) NOT NULL DEFAULT ''",
                'addr_postal',   "VARCHAR(20)  NOT NULL DEFAULT ''",
                'addr_phone',    "VARCHAR(50)  NOT NULL DEFAULT ''",
                // Gramps schreibt <address> auch leer (nur als Platzhalter);
                // ohne Flag waere das <address>-Element nicht rekonstruierbar.
                'has_address',   'TINYINT(1) NOT NULL DEFAULT 0',
            ],
            'notes' => [
                'format', "VARCHAR(20) NOT NULL DEFAULT ''",
                'styles', 'TEXT NULL',
            ],
            'event_participants' => ['ord', 'INT NULL', 'priv', 'TINYINT(1) NOT NULL DEFAULT 0'],
            'family_children'    => ['ord_childof', 'INT NULL', 'ord_childref', 'INT NULL', 'priv', 'TINYINT(1) NOT NULL DEFAULT 0'],
            'event_families'     => ['ord', 'INT NULL', 'role', "VARCHAR(50) NOT NULL DEFAULT ''"],
            'person_citations'   => ['ord', 'INT NULL'],
            'event_citations'    => ['ord', 'INT NULL'],
            'note_links'         => ['ord', 'INT NULL'],
            'tag_links'          => ['ord', 'INT NULL'],
            'person_associations' => ['ord', 'INT NULL'],
        ];
        foreach ($colDefs as $table => $defs) {
            for ($i = 0; $i < count($defs); $i += 2) {
                $this->ensureColumn($table, $defs[$i], $defs[$i + 1]);
            }
        }
        // FK fuer den LDS-Anordinations-Ort (Spalte wurde soeben angelegt).
        $this->ensureFk('people', 'fk_plo_place', 'FOREIGN KEY (lds_ord_place_id) REFERENCES places (id) ON DELETE SET NULL');

        // Spalten, die nur umgebaut werden muessen (MODIFY ist idempotent)
        $modDefs = [
            // Gramps-6-Tags haben kein id-Attribut => gramps_id darf leer sein
            'ALTER TABLE tags MODIFY gramps_id VARCHAR(20) NULL',
            // Quelltitel koennen laenger sein als varchar(255)
            'ALTER TABLE sources MODIFY title TEXT NOT NULL',
            // Zitat-Seiten koennen laenger sein als varchar(100)
            'ALTER TABLE citations MODIFY page TEXT NOT NULL',
            // Gramps-6-Events koennen URL-artige IDs >20 Zeichen haben
            // (FamilySearch); kuerzeres Feld => Kollisionsverlust beim
            // Handle-Mapping (falsche eventref-Handles im Export).
            'ALTER TABLE events MODIFY gramps_id VARCHAR(100) NOT NULL',
            // Freitexte koennen laenger sein als varchar(255)
            'ALTER TABLE events MODIFY description TEXT NOT NULL',
            'ALTER TABLE citations MODIFY date_raw VARCHAR(255) NULL',
            // Vornamen: GEDCOM-Zitate bis mind. 358 Zeichen im Vornamen-Feld
            'ALTER TABLE person_names MODIFY given_names TEXT NOT NULL',
            // Rolle "viewer" (nur lesen, Vollzugriff inkl. lebender Personen)
            "ALTER TABLE users MODIFY role ENUM('admin','editor','viewer','guest') NOT NULL DEFAULT 'guest'",
        ];
        foreach ($modDefs as $sql) {
            try { $this->pdo->exec($sql); } catch (PDOException $e) { /* schon so */ }
        }
        sync_handles_ensure_schema($this->pdo);

        // Performance-Indizes fuer Listen und Suche (idempotent).
        // FULLTEXT-Indizes beschleunigen die Personensuche (search_fulltext_query()).
        $this->ensureIndex('people', 'idx_people_name', 'KEY idx_people_name (surname, given_name)');
        $this->ensureIndex('people', 'idx_people_name_key', 'KEY idx_people_name_key (name_key)');
        $this->ensureIndex('people', 'idx_people_birth', 'KEY idx_people_birth (birth_date)');
        $this->ensureIndex('people', 'idx_people_death', 'KEY idx_people_death (death_date)');
        $this->ensureIndex('people', 'ft_people_name', 'FULLTEXT KEY ft_people_name (prefix, given_name, surname)');
        $this->ensureIndex('person_names', 'ft_person_names', 'FULLTEXT KEY ft_person_names (prefix, given_names, surname)');
        // Weitere Volltext-Indizes fuer die Suche (Notizen, Zitate, Quellen, Orte, Medien)
        $this->ensureIndex('notes', 'ft_notes_search', 'FULLTEXT KEY ft_notes_search (text, gramps_id, note_type)');
        $this->ensureIndex('citations', 'ft_citations_search', 'FULLTEXT KEY ft_citations_search (page, text, gramps_id, date_raw)');
        $this->ensureIndex('sources', 'ft_sources_search', 'FULLTEXT KEY ft_sources_search (title, author, publication, gramps_id, call_number, abbrev, medium)');
        $this->ensureIndex('places', 'ft_places_search', 'FULLTEXT KEY ft_places_search (name, gramps_id, place_type, title, loc_city, loc_locality, loc_county, loc_state, loc_country, loc_street, loc_postal, loc_phone)');
        $this->ensureIndex('place_alt_names', 'ft_place_alt_names_name', 'FULLTEXT KEY ft_place_alt_names_name (name)');
        $stOcrCol = $this->pdo->query("SHOW COLUMNS FROM media LIKE 'ocr_text'");
        if ($stOcrCol !== false && $stOcrCol->fetch() !== false) {
            $this->ensureIndex('media', 'ft_media_search', 'FULLTEXT KEY ft_media_search (title, description, file_name, gramps_id, ocr_text)');
        }
        $this->ensureIndex('events', 'idx_events_date', 'KEY idx_events_date (date_val)');
        $this->ensureIndex('events', 'idx_events_place_date', 'KEY idx_events_place_date (place_id, date_val)');
        $this->ensureIndex('families', 'idx_families_marriage', 'KEY idx_families_marriage (marriage_date)');
        $this->ensureIndex('places', 'idx_places_name', 'KEY idx_places_name (name)');
        $this->ensureIndex('repositories', 'idx_repositories_name', 'KEY idx_repositories_name (name)');

        // Bestehende Personen ohne Namensschluessel nachtragen (nur falls noetig;
        // nutzt den Index auf name_key, daher im Normalfall ein schneller Leertest).
        $stNk = $this->pdo->query(
            "SELECT 1 FROM people WHERE name_key = '' AND (given_name <> '' OR surname <> '') LIMIT 1"
        );
        if ($stNk !== false && $stNk->fetchColumn() !== false) {
            $this->pdo->exec(
                "UPDATE people
                    SET name_key = LOWER(TRIM(CONCAT_WS(' ', given_name, surname)))
                  WHERE name_key = '' AND (given_name <> '' OR surname <> '')"
            );
        }
    }

    private function ensureColumn(string $table, string $column, string $definition): void
    {
        $st = $this->stmt(
            'SELECT COUNT(*) c FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $st->execute([$table, $column]);
        if ((int)$st->fetch()['c'] === 0) {
            $this->pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
        }
    }

    private function ensureIndex(string $table, string $index, string $definition): void
    {
        $st = $this->stmt(
            'SELECT COUNT(*) c FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?'
        );
        $st->execute([$table, $index]);
        if ((int)$st->fetch()['c'] === 0) {
            $this->pdo->exec("ALTER TABLE `$table` ADD $definition");
        }
    }

    private function ensureFk(string $table, string $name, string $definition): void
    {
        $st = $this->stmt(
            'SELECT COUNT(*) c FROM information_schema.TABLE_CONSTRAINTS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?'
        );
        $st->execute([$table, $name]);
        if ((int)$st->fetch()['c'] === 0) {
            $this->pdo->exec("ALTER TABLE `$table` ADD CONSTRAINT `$name` $definition");
        }
    }

    /* ---------------------------------------------------- Alles loeschen */

    private function wipeData(): void
    {
        $tables = [
            'person_name_surnames', 'person_names', 'place_alt_names', 'attributes', 'urls', 'tag_links',
            'person_citations', 'event_citations', 'note_links', 'person_associations',
            'family_children', 'event_participants', 'event_families', 'families', 'people',
            'events', 'places', 'citations', 'sources', 'repositories', 'notes',
            'media', 'tags', 'blog_posts', 'changes',
            'name_citations', 'family_citations', 'place_citations',
            'source_repositories', 'place_locations',
            'place_parents', 'person_parentins', 'childref_citations',
            'object_objrefs',
        ];
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($tables as $t) {
            $this->pdo->exec("TRUNCATE TABLE `$t`");
        }
        // Beim Komplett-Wipe sind auch alle alten Handle-Zuordnungen hinfaellig.
        try {
            $this->pdo->exec('TRUNCATE TABLE `sync_handles`');
        } catch (Throwable $e) {
            // Tabelle fehlt in sehr alten Installationen
        }
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        // Kontakte der DNA-Verwaltung auf geloeschte Personen loesen (Tabellen optional)
        foreach (['dna_tests', 'dna_matches'] as $dnaTable) {
            try {
                $this->pdo->exec("UPDATE `$dnaTable` SET person_id = NULL WHERE person_id IS NOT NULL");
            } catch (Throwable $e) {
                // Tabelle existiert in aelteren Installationen noch nicht
            }
        }
        $this->freshWipe = true;
        $this->seenGids = [];
        $this->logStep('Vorhandene Daten wurden geloescht.');
    }

    /* ---------------------------------------------------- Ersetzen / Ueberspringen */

    /**
     * Prueft, ob ein Objekt mit dieser Gramps-ID schon existiert.
     * Bei $replace: altes Objekt loeschen (Return true = weiter einfuegen).
     * Sonst: Objekt ueberspringen (Return false); das Handle wird trotzdem
     * auf die bestehende Zeile gemappt, damit Durchlauf 2 Verknuepfungen
     * zu dieser vorhandenen Zeile anlegen kann.
     */
    private function claimSlot(string $element, string $grampsId, string $handle): bool
    {
        // Das im XML enthaltene handle="_<...>"-Attribut aufbewahren, damit
        // der Export spater dieselben Handles schreiben kann und Gramps
        // lokale und remote Objekte zuordnen kann. Nur echte Fremd-Handles
        // speichern (nicht das Konventions-Handle "_" + gramps_id).
        $stored = str_replace('_', '', $handle);
        if (!$this->syncHandlesMissing && $stored !== '') {
            try {
                if ($grampsId !== '' && $stored === $grampsId) {
                    // Neues Objekt nutzt wieder die Konvention "_" + gramps_id:
                    // alte fremde Handle-Zuordnungen derselben gramps_id entfernen.
                    $this->stmt('DELETE FROM sync_handles WHERE gramps_id = ?')->execute([$grampsId]);
                } else {
                    // Aeltere Handles desselben Objekts entfernen und das neue
                    // Handle aufzeichnen, damit pro gramps_id nur ein Handle bleibt.
                    // Bei id-losen Objekten (grampsId='') das Loeschen ueberspringen:
                    // ein DELETE mit gramps_id='' wuerde die Zuordnung anderer
                    // ID-los-Objekte vernichten.
                    $old = $this->stmt('DELETE FROM sync_handles WHERE gramps_id = ? AND handle <> ?');
                    $st = $this->stmt(
                        'INSERT INTO sync_handles (handle, gramps_id, ref_type) VALUES (?, ?, ?)
                         ON DUPLICATE KEY UPDATE gramps_id = VALUES(gramps_id), ref_type = VALUES(ref_type)'
                    );
                    if ($grampsId !== '') {
                        $old->execute([$grampsId, $stored]);
                    }
                    $st->execute([$stored, $grampsId, self::REFTYPES[$element]]);
                }
            } catch (Throwable $e) {
                // Tabelle sync_handles fehlt (alte Installation) — merken
                $this->syncHandlesMissing = true;
            }
        }
        // Direkt nach wipeData() sind alle Objekttabellen leer: solange
        // diese gramps_id im aktuellen Prozess noch nicht gesehen wurde,
        // spart das den SELECT-Roundtrip pro Objekt.
        if ($this->freshWipe && !isset($this->seenGids[$element][$grampsId])) {
            $this->seenGids[$element][$grampsId] = true;
            return true;
        }
        $table = self::TABLES[$element];
        $st = $this->stmt("SELECT id FROM `$table` WHERE gramps_id = ?");
        $st->execute([$grampsId]);
        $row = $st->fetch();
        if ($row === false) {
            return true;   // neu
        }
        if (!$this->replace) {
            $this->stats['skipped']++;
            $this->map[$handle] = ['type' => self::REFTYPES[$element], 'id' => (int)$row['id']];
            return false;  // vorhanden und Ersetzen ist aus
        }
        $this->purgeObject(self::REFTYPES[$element], $table, (int)$row['id']);
        return true;
    }

    /** Objekt + alle generischen Verknuepfungen entfernen (typische Tabellen kaskadieren) */
    private function purgeObject(string $refType, string $table, int $id): void
    {
        foreach (['attributes', 'urls', 'tag_links'] as $t) {
            $st = $this->stmt("DELETE FROM `$t` WHERE ref_type = ? AND ref_id = ?");
            $st->execute([$refType, $id]);
        }
        $this->stmt("DELETE FROM `$table` WHERE id = ?")->execute([$id]);
    }

    /* ---------------------------------------------------- Durchlauf 1: Objekte */

    private function pass1(string $element, array $obj): void
    {
        try {
            switch ($element) {
                case 'person':   $this->insertPerson($obj);   break;
                case 'family':   $this->insertFamily($obj);   break;
                case 'event':    $this->insertEvent($obj);    break;
                case 'placeobj': $this->insertPlace($obj);    break;
                case 'citation': $this->insertCitation($obj); break;
                case 'source':   $this->insertSource($obj);   break;
                case 'repository': $this->insertRepository($obj); break;
                case 'note':     $this->insertNote($obj);     break;
                case 'object':   $this->insertMedia($obj);    break;
                case 'tag':      $this->insertTag($obj);      break;
            }
        } catch (Throwable $t) {
            $this->stats['errors'][] = sprintf('%s %s: %s', $element, x_attr($obj, 'id'), $t->getMessage());
        }
    }

    private function ts(string $change): string
    {
        $t = (int)$change;
        return $t > 0 ? date('Y-m-d H:i:s', $t) : date('Y-m-d H:i:s');
    }

    /**
     * Prefix eines <name>-Elements. Gramps 6 schreibt ihn als Attribut des
     * ersten <surname>-Elements (<surname prefix="von">); das alte
     * <prefix>-Kindelement bleibt Fallback fuer aeltere Exporte.
     */
    private function namePrefix(?array $nameEl): string
    {
        if ($nameEl === null) {
            return '';
        }
        $sur = x_first($nameEl, 'surname');
        if ($sur !== null) {
            $p = trim(x_attr($sur, 'prefix'));
            if ($p !== '') {
                return $p;
            }
        }
        return x_text(x_first($nameEl, 'prefix'));
    }

    private function insertPerson(array $obj): void
    {
        $gid = x_attr($obj, 'id');
        if ($gid === '' || !$this->claimSlot('person', $gid, x_attr($obj, 'handle'))) {
            return;
        }
        $gender = strtoupper(substr(x_text(x_first($obj, 'gender')), 0, 1));
        if (!in_array($gender, ['M', 'F', 'U'], true)) {
            $gender = 'U';
        }
        $names   = x_all($obj, 'name');
        $primary = $names[0] ?? null;
        $given   = $primary !== null ? x_text(x_first($primary, 'first'))   : '';
        $surname = $primary !== null ? x_text(x_first($primary, 'surname')) : '';
        $prefix  = $this->namePrefix($primary);

        $st = $this->stmt(
            'INSERT INTO people (gramps_id, given_name, surname, name_key, prefix, sex, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $st->execute([$gid, $given, $surname, people_name_key($given, $surname), $prefix, $gender, $this->ts(x_attr($obj, 'change'))]);
        $id = (int)$this->pdo->lastInsertId();
        $this->map[x_attr($obj, 'handle')] = ['type' => 'person', 'id' => $id];
        $this->stats['person']++;

        // Alle Namen speichern (erster = Hauptname)
        $stN = $this->stmt(
            'INSERT INTO person_names
                (person_id, name_type, given_names, surname, prefix, suffix, family_nick,
                 patronymic, title, `call`, nick, group_as, derivation, surname_present, is_primary)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stS = $this->stmt(
            'INSERT INTO person_name_surnames
                (name_id, ord, surname, prefix, connector, is_primary, derivation)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($names as $i => $name) {
            $snEl = x_first($name, 'surname');
            $stN->execute([
                $id,
                x_attr($name, 'type'),
                x_text(x_first($name, 'first')),
                x_text($snEl),
                $this->namePrefix($name),
                x_text(x_first($name, 'suffix')),
                x_text(x_first($name, 'familynick')),
                x_text(x_first($name, 'patronymic')),
                x_text(x_first($name, 'title')),
                x_text(x_first($name, 'call')),
                x_text(x_first($name, 'nick')),
                x_text(x_first($name, 'group')),
                $snEl !== null ? x_attr($snEl, 'derivation') : '',
                $snEl !== null ? 1 : 0,
                $i === 0 ? 1 : 0,
            ]);
            // Alle <surname>-Elemente dieses Namens in der Kindtabelle
            // speichern (surname_list kann mehrere Eintraege haben).
            $nameId = (int)$this->pdo->lastInsertId();
            $snOrd = 0;
            foreach (x_all($name, 'surname') as $se) {
                $stS->execute([
                    $nameId,
                    $snOrd,
                    x_text($se),
                    trim(x_attr($se, 'prefix')),
                    trim(x_attr($se, 'connector')),
                    x_attr($se, 'prim') === '0' ? 0 : 1,
                    x_attr($se, 'derivation'),
                ]);
                $snOrd++;
            }
        }
    }

    private function insertFamily(array $obj): void
    {
        $gid = x_attr($obj, 'id');
        if ($gid === '' || !$this->claimSlot('family', $gid, x_attr($obj, 'handle'))) {
            return;
        }
        $rel     = x_first($obj, 'rel');
        $relType = $rel !== null ? x_attr($rel, 'type') : '';
        $relDate = $rel !== null ? trim(x_attr($rel, 'date')) : '';

        $st = $this->stmt(
            'INSERT INTO families (gramps_id, rel_type, marriage_date, marriage_date_raw, priv, updated_at)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $st->execute([
            $gid, $relType,
            $relDate !== '' ? self::parseDate($relDate) : null,
            $relDate !== '' ? $relDate : null,
            x_attr($obj, 'priv') === '1' ? 1 : 0,
            $this->ts(x_attr($obj, 'change')),
        ]);
        $id = (int)$this->pdo->lastInsertId();
        $this->map[x_attr($obj, 'handle')] = ['type' => 'family', 'id' => $id];
        $this->stats['family']++;
    }

    private function insertEvent(array $obj): void
    {
        $gid = x_attr($obj, 'id');
        // Events DUERFEN ohne gramps_id kommen (id=""): die UNIQUE-
        // constraint laesst genau eine solche Zeile zu. Pro Import wird nur
        // das ERSTE id-lose Ereignis angenommen; ein zweites (anderes Objekt
        // mit id="") wuerde die erste Zeile verdraengen —ueberspringen.
        if ($gid === '') {
            if (!empty($this->idLessEventSeen)) {
                $this->stats['skipped']++;
                return;
            }
            $this->idLessEventSeen = true;
        }
        if (!$this->claimSlot('event', $gid, x_attr($obj, 'handle'))) {
            return;
        }
        [$date, $raw, $dType, $dQual, $dKind] = $this->extractDate($obj);
        $st = $this->stmt(
            'INSERT INTO events (gramps_id, event_type, description, date_val, date_raw,
                                 date_type, date_quality, date_kind, priv, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $st->execute([
            $gid,
            x_text(x_first($obj, 'type')),
            x_text(x_first($obj, 'description')),
            $date, $raw !== '' ? $raw : null,
            $dType !== '' ? $dType : null,
            $dQual !== '' ? $dQual : null,
            $dKind !== '' ? $dKind : null,
            x_attr($obj, 'priv') === '1' ? 1 : 0,
            $this->ts(x_attr($obj, 'change')),
        ]);
        $id = (int)$this->pdo->lastInsertId();
        $this->map[x_attr($obj, 'handle')] = ['type' => 'event', 'id' => $id];
        $this->stats['event']++;
    }

    private function insertPlace(array $obj): void
    {
        $gid = x_attr($obj, 'id');
        if ($gid === '' || !$this->claimSlot('placeobj', $gid, x_attr($obj, 'handle'))) {
            return;
        }
        $firstPname = x_first($obj, 'pname');
        $name  = $firstPname !== null ? trim(x_attr($firstPname, 'value')) : '';
        if ($name === '') {
            $name = 'Unbenannter Ort';
        }
        // Gramps schreibt das type-Attribut immer (leer wenn unbekannt).
        // Keinen Default setzen: der Export braucht das Original.
        $ptype = x_attr($obj, 'type');
        $ptitle = trim(x_text(x_first($obj, 'ptitle')));
        $coord = x_first($obj, 'coord');
        $lat   = $coord !== null && x_attr($coord, 'lat') !== '' ? (float)x_attr($coord, 'lat') : null;
        $lng   = $coord !== null && x_attr($coord, 'long') !== '' ? (float)x_attr($coord, 'long') : null;

        $st = $this->stmt(
            'INSERT INTO places (gramps_id, name, place_type, title, latitude, longitude, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $st->execute([$gid, $name, $ptype, $ptitle, $lat, $lng, $this->ts(x_attr($obj, 'change'))]);
        $id = (int)$this->pdo->lastInsertId();
        $this->map[x_attr($obj, 'handle')] = ['type' => 'place', 'id' => $id];
        $this->stats['place']++;

        // Alternate Locations (dump_location: Attribut-Element, mehrfach moeglich)
        $stL = $this->stmt(
            'INSERT INTO place_locations
                (place_id, street, locality, city, parish, county, state, country, postal, phone, ord)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $locOrd = 0;
        foreach (x_all($obj, 'location') as $loc) {
            $locOrd++;
            $stL->execute([
                $id,
                trim(x_attr($loc, 'street')),
                trim(x_attr($loc, 'locality')),
                trim(x_attr($loc, 'city')),
                trim(x_attr($loc, 'parish')),
                trim(x_attr($loc, 'county')),
                trim(x_attr($loc, 'state')),
                trim(x_attr($loc, 'country')),
                trim(x_attr($loc, 'postal')),
                trim(x_attr($loc, 'phone')),
                $locOrd,
            ]);
        }

        // Additional Names (ab dem zweiten pname)
        $pnames = x_all($obj, 'pname');
        $stA = $this->stmt(
            'INSERT INTO place_alt_names (place_id, name, lang, date_raw) VALUES (?, ?, ?, ?)'
        );
        for ($i = 1; $i < count($pnames); $i++) {
            $alt = trim(x_attr($pnames[$i], 'value'));
            if ($alt === '') {
                continue;
            }
            [$d, $raw] = $this->extractDate($pnames[$i]);
            $stA->execute([$id, $alt, x_attr($pnames[$i], 'lang'), $raw]);
        }
    }

    private function insertCitation(array $obj): void
    {
        $gid = x_attr($obj, 'id');
        if ($gid === '' || !$this->claimSlot('citation', $gid, x_attr($obj, 'handle'))) {
            return;
        }
        [$date, $raw, $dType, $dQual, $dKind] = $this->extractDate($obj);
        $conf = trim(x_text(x_first($obj, 'confidence')));
        $st = $this->stmt(
            'INSERT INTO citations (gramps_id, page, confidence, date_val, date_raw,
                                    date_type, date_quality, date_kind, priv, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $st->execute([
            $gid,
            trim(x_text(x_first($obj, 'page'))),
            $conf !== '' && ctype_digit($conf) ? (int)$conf : null,
            $date, $raw !== '' ? $raw : null,
            $dType !== '' ? $dType : null,
            $dQual !== '' ? $dQual : null,
            $dKind !== '' ? $dKind : null,
            x_attr($obj, 'priv') === '1' ? 1 : 0,
            $this->ts(x_attr($obj, 'change')),
        ]);
        $id = (int)$this->pdo->lastInsertId();
        $this->map[x_attr($obj, 'handle')] = ['type' => 'citation', 'id' => $id];
        $this->stats['citation']++;
    }

    private function insertSource(array $obj): void
    {
        $gid = x_attr($obj, 'id');
        if ($gid === '' || !$this->claimSlot('source', $gid, x_attr($obj, 'handle'))) {
            return;
        }
        $st = $this->stmt(
            'INSERT INTO sources (gramps_id, title, author, publication, abbrev, updated_at)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $st->execute([
            $gid,
            x_text(x_first($obj, 'stitle')),
            x_text(x_first($obj, 'sauthor')),
            x_text(x_first($obj, 'spubinfo')),
            x_text(x_first($obj, 'sabbrev')),
            $this->ts(x_attr($obj, 'change')),
        ]);
        $id = (int)$this->pdo->lastInsertId();
        $this->map[x_attr($obj, 'handle')] = ['type' => 'source', 'id' => $id];
        $this->stats['source']++;
    }

    private function insertRepository(array $obj): void
    {
        $gid = x_attr($obj, 'id');
        if ($gid === '' || !$this->claimSlot('repository', $gid, x_attr($obj, 'handle'))) {
            return;
        }
        // Gramps schreibt Typ/Namen nur wenn nicht leer - keinen Default setzen,
        // der Export muss das Original wiedergeben koennen.
        $addr = x_first($obj, 'address');
        // Gramps schreibt <address> auch komplett leer; das Flag merkt sich,
        // dass das Element ueberhaupt existierte (der Export braucht es).
        $hasAddress = $addr !== null ? 1 : 0;
        $st = $this->stmt(
            'INSERT INTO repositories (gramps_id, name, repo_type,
                                       addr_street, addr_locality, addr_city, addr_county,
                                       addr_state, addr_country, addr_postal, addr_phone,
                                       has_address, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $st->execute([
            $gid,
            x_text(x_first($obj, 'rname')),
            x_text(x_first($obj, 'type')),
            $addr !== null ? trim(x_text(x_first($addr, 'street')))   : '',
            $addr !== null ? trim(x_text(x_first($addr, 'locality'))) : '',
            $addr !== null ? trim(x_text(x_first($addr, 'city')))     : '',
            $addr !== null ? trim(x_text(x_first($addr, 'county')))   : '',
            $addr !== null ? trim(x_text(x_first($addr, 'state')))    : '',
            $addr !== null ? trim(x_text(x_first($addr, 'country')))  : '',
            $addr !== null ? trim(x_text(x_first($addr, 'postal')))   : '',
            $addr !== null ? trim(x_text(x_first($addr, 'phone')))    : '',
            $hasAddress,
            $this->ts(x_attr($obj, 'change')),
        ]);
        $id = (int)$this->pdo->lastInsertId();
        $this->map[x_attr($obj, 'handle')] = ['type' => 'repository', 'id' => $id];
        $this->stats['repository']++;
    }

    private function insertNote(array $obj): void
    {
        $gid = x_attr($obj, 'id');
        if ($gid === '' || !$this->claimSlot('note', $gid, x_attr($obj, 'handle'))) {
            return;
        }
        // ROHtext uebernehmen (NICHT trimmen): Gramps schreibt und vergleicht
        // Notentexte inkl. nachgestellter Leerzeichen und Zeilenumbrueche.
        $textNode = x_first($obj, 'text');
        $text = $textNode !== null ? $textNode['text'] : '';
        // format-Attribut (Gramps: 0=fließend, sonst Enum-Wert) und
        // Stil-Elemente (<style name value><range .../></style>) mitnehmen.
        $format = trim(x_attr($obj, 'format'));
        $styles = [];
        foreach (x_all($obj, 'style') as $s) {
            $ranges = [];
            foreach (x_all($s, 'range') as $r) {
                $start = trim(x_attr($r, 'start'));
                $end   = trim(x_attr($r, 'end'));
                if ($start === '' && $end === '') {
                    continue;
                }
                $ranges[] = [$start, $end];
            }
            $styles[] = [
                'name'   => x_attr($s, 'name'),
                'value'  => x_attr($s, 'value'),
                'ranges' => $ranges,
            ];
        }
        $st = $this->stmt(
            'INSERT INTO notes (gramps_id, note_type, text, format, styles, updated_at)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $st->execute([
            $gid, x_attr($obj, 'type'), $text, $format,
            $styles !== null ? json_encode($styles, JSON_UNESCAPED_UNICODE) : null,
            $this->ts(x_attr($obj, 'change')),
        ]);
        $id = (int)$this->pdo->lastInsertId();
        $this->map[x_attr($obj, 'handle')] = ['type' => 'note', 'id' => $id];
        $this->stats['note']++;
    }

    private function insertMedia(array $obj): void
    {
        $gid = x_attr($obj, 'id');
        if ($gid === '' || !$this->claimSlot('object', $gid, x_attr($obj, 'handle'))) {
            return;
        }
        $file     = x_first($obj, 'file');
        $src      = $file !== null ? str_replace('\\', '/', trim(x_attr($file, 'src'))) : '';
        $base     = $src !== '' ? basename($src) : '';
        $fileName = $base !== '' && isset($this->mediaMap[$base])
            ? $this->mediaMap[$base]
            : ($base !== '' ? media_sanitize_file_name($base) : null);
        $desc     = $file !== null ? trim(x_attr($file, 'description')) : '';
        $title    = $desc !== '' ? $desc : ($base !== '' ? $base : $gid);
        [$date, $raw] = $this->extractDate($obj);

        $st = $this->stmt(
            'INSERT INTO media (gramps_id, title, description, file_name, mime_type, checksum, date_val, date_raw, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $st->execute([
            $gid, $title,
            $desc !== '' ? $desc : null,
            $fileName,
            $file !== null && x_attr($file, 'mime') !== '' ? x_attr($file, 'mime') : null,
            $file !== null && x_attr($file, 'checksum') !== '' ? x_attr($file, 'checksum') : null,
            $date, $raw !== '' ? $raw : null,
            $this->ts(x_attr($obj, 'change')),
        ]);
        $id = (int)$this->pdo->lastInsertId();
        $this->map[x_attr($obj, 'handle')] = ['type' => 'media', 'id' => $id];
        $this->stats['media']++;
    }

    private function insertTag(array $obj): void
    {
        // Gramps 6 exportiert Tags ohne id-Attribut: name/color/priority sind
        // Attribute des <tag>-Elements, das Handle steht in handle="@".
        // Aeltere Formate mit Kind-Elementen werden als Fallback gelesen.
        $handle = x_attr($obj, 'handle');
        if ($handle === '') {
            return;
        }
        // sync_handle OHNE "_"-Praefix speichern: der Export haengt den "_"
        // nach der Handle-Konvention wieder an. Wuerde der "_"" mit
        // gespeichert, entstuende beim Export "__handle".
        $syncHandle = ltrim($handle, '_');
        $name  = x_attr($obj, 'name');
        if ($name === '') {
            $name = x_text(x_first($obj, 'name'));
        }
        $color = x_attr($obj, 'color');
        if ($color === '') {
            $c = x_first($obj, 'color');
            $color = $c !== null ? x_text($c) : '';
        }
        $prio = x_attr($obj, 'priority');
        if ($name === '') {
            return;
        }
        $gid = x_attr($obj, 'id');
        $change = (int)x_attr($obj, 'change');
        $changeTs = $change > 0 ? $change : time();

        // Vorhandenen Tag (bei erneutem Upload) ueber das Handle wiederfinden
        $st = $this->stmt('SELECT id FROM tags WHERE sync_handle = ?');
        $st->execute([$syncHandle]);
        $existing = $st->fetchColumn();
        if ($existing !== false) {
            $id = (int)$existing;
            $st = $this->stmt(
                'UPDATE tags SET name = ?, color = ?, priority = ?, change_ts = ? WHERE id = ?'
            );
            $st->execute([$name, $color, $prio !== '' ? (int)$prio : null, $changeTs, $id]);
        } else {
            $st = $this->stmt(
                'INSERT INTO tags (gramps_id, name, color, priority, sync_handle, change_ts)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $st->execute([$gid !== '' ? $gid : null, $name, $color, $prio !== '' ? (int)$prio : null, $syncHandle, $changeTs]);
            $id = (int)$this->pdo->lastInsertId();
        }
        $this->map[$handle] = ['type' => 'tag', 'id' => $id];
        $this->stats['tag']++;
    }

    /* ---------------------------------------------------- Durchlauf 2: Verknuepfungen */

    private function pass2(string $element, array $obj): void
    {
        try {
            $handle = x_attr($obj, 'handle');
            $entry = $this->lookupHandle($handle);
            if ($entry === null) {
                return;
            }
            [$refType, $id] = [$entry['type'], $entry['id']];

            // Tags (bei allen Objekttypen moeglich)
            $this->linkTags($refType, $id, $obj);

            switch ($element) {
                case 'person':   $this->pass2Person($refType, $id, $obj);   break;
                case 'family':   $this->pass2Family($refType, $id, $obj);   break;
                case 'event':    $this->pass2Event($refType, $id, $obj);    break;
                case 'placeobj': $this->pass2Place($refType, $id, $obj);    break;
                case 'citation': $this->pass2Citation($refType, $id, $obj); break;
                case 'source':   $this->pass2Source($refType, $id, $obj);   break;
                default:
                    // note, repository, object, tag: Medien/Notizen/URLs
                    $this->saveObjrefs($refType, $id, $obj);
                    $this->linkNotes($refType, $id, $obj);
                    $this->linkUrls($refType, $id, $obj);
                    break;
            }
        } catch (Throwable $t) {
            $this->stats['errors'][] = sprintf('Verknuepfung %s: %s', x_attr($obj, 'id'), $t->getMessage());
        }
    }

    /**
     * Sammelt alle handle- und hlink-Werte eines XML-Knotens rekursiv.
     */
    private function collectHandles(array $node, array &$out): void
    {
        if (isset($node['attrs']['handle']) && $node['attrs']['handle'] !== '') {
            $out[$node['attrs']['handle']] = true;
        }
        if (isset($node['attrs']['hlink']) && $node['attrs']['hlink'] !== '') {
            $out[$node['attrs']['hlink']] = true;
        }
        if (!empty($node['children'])) {
            foreach ($node['children'] as $list) {
                foreach ($list as $child) {
                    $this->collectHandles($child, $out);
                }
            }
        }
    }

    /**
     * Waermt $this->map fuer einen ganzen pass2-Batch (typisch 500 Objekte)
     * in wenigen IN(...)-Abfragen auf, statt jede Referenz einzeln per
     * dbLookupHandle() nachzuschlagen.
     *
     * @param array $batch Liste von [element, obj]
     */
    private function prefetchHandlesForBatch(array $batch): void
    {
        $all = [];
        foreach ($batch as [, $obj]) {
            $this->collectHandles($obj, $all);
        }
        $missing = [];
        foreach ($all as $h => $_) {
            if ($h !== '' && !isset($this->map[$h]) && !isset($this->missCache[$h])) {
                $missing[] = (string)$h;
            }
        }
        if ($missing !== []) {
            $this->prefetchHandles($missing);
        }
    }

    /**
     * Batch-Aufloesung unbekannter Handles (gleiche 3 Quellen und Prioritaet
     * wie dbLookupHandle(), aber mit IN(...)-Abfragen in 500er-Gruppen).
     *
     * @param string[] $handles
     */
    private function prefetchHandles(array $handles): void
    {
        $refTables = [];
        foreach (self::REFTYPES as $element => $refType) {
            $refTables[$refType] = self::TABLES[$element];
        }

        // Zuordnung stripped -> Liste originaler XML-Handles
        $strippedToOrig = [];
        $unresolved = [];
        foreach ($handles as $h) {
            $s = str_replace('_', '', $h);
            if ($s === '') {
                $this->missCache[$h] = true;
                continue;
            }
            $unresolved[$h] = $s;
            $strippedToOrig[$s][$h] = true;
        }
        if ($unresolved === []) {
            return;
        }

        // 1) sync_handles batchweise pruefen
        if (!$this->syncHandlesMissing) {
            try {
                $byTypeGid = []; // ref_type => [gramps_id => [origHandle => true]]
                $queryKeys = [];
                foreach ($unresolved as $h => $s) {
                    $queryKeys[$h] = true;
                    $queryKeys[$s] = true;
                }
                foreach (array_chunk(array_keys($queryKeys), 500) as $chunk) {
                    $ph = implode(',', array_fill(0, count($chunk), '?'));
                    $st = $this->pdo->prepare("SELECT handle, gramps_id, ref_type FROM sync_handles WHERE handle IN ($ph)");
                    $st->execute($chunk);
                    foreach ($st->fetchAll() as $row) {
                        $gid = (string)$row['gramps_id'];
                        $rt  = (string)$row['ref_type'];
                        if ($gid === '' || !isset($refTables[$rt])) {
                            continue;
                        }
                        $rh = (string)$row['handle'];
                        if (isset($unresolved[$rh])) {
                            $byTypeGid[$rt][$gid][$rh] = true;
                        }
                        if (isset($strippedToOrig[$rh])) {
                            foreach ($strippedToOrig[$rh] as $orig => $_) {
                                if (isset($unresolved[$orig])) {
                                    $byTypeGid[$rt][$gid][$orig] = true;
                                }
                            }
                        }
                    }
                }
                foreach ($byTypeGid as $rt => $gidMap) {
                    $table = $refTables[$rt];
                    foreach (array_chunk(array_keys($gidMap), 500) as $chunk) {
                        $ph = implode(',', array_fill(0, count($chunk), '?'));
                        $st = $this->pdo->prepare("SELECT id, gramps_id FROM `$table` WHERE gramps_id IN ($ph)");
                        $st->execute($chunk);
                        foreach ($st->fetchAll() as $row) {
                            $gid = (string)$row['gramps_id'];
                            $id  = (int)$row['id'];
                            foreach ($gidMap[$gid] ?? [] as $orig => $_) {
                                if (!isset($this->map[$orig])) {
                                    $this->map[$orig] = ['type' => $rt, 'id' => $id];
                                    unset($unresolved[$orig]);
                                }
                            }
                        }
                    }
                }
            } catch (Throwable $e) {
                $this->syncHandlesMissing = true;
            }
        }

        // 2) tags.sync_handle batchweise pruefen
        if ($unresolved !== []) {
            try {
                $tagKeys = [];
                foreach ($unresolved as $h => $s) {
                    $tagKeys[$h] = true;
                    $tagKeys[$s] = true;
                }
                foreach (array_chunk(array_keys($tagKeys), 500) as $chunk) {
                    $ph = implode(',', array_fill(0, count($chunk), '?'));
                    $st = $this->pdo->prepare("SELECT id, sync_handle FROM tags WHERE sync_handle IN ($ph)");
                    $st->execute($chunk);
                    foreach ($st->fetchAll() as $row) {
                        $sh = (string)$row['sync_handle'];
                        $id = (int)$row['id'];
                        if (isset($unresolved[$sh])) {
                            $this->map[$sh] = ['type' => 'tag', 'id' => $id];
                            unset($unresolved[$sh]);
                        }
                        if (isset($strippedToOrig[$sh])) {
                            foreach ($strippedToOrig[$sh] as $orig => $_) {
                                if (isset($unresolved[$orig])) {
                                    $this->map[$orig] = ['type' => 'tag', 'id' => $id];
                                    unset($unresolved[$orig]);
                                }
                            }
                        }
                    }
                }
            } catch (Throwable $e) {
                // Tabelle/Spalte fehlt — weiter mit Konvention
            }
        }

        // 3) Konvention "_" + gramps_id: je Tabelle genau 1 IN(...)-Query
        if ($unresolved !== []) {
            foreach (self::REFTYPES as $element => $refType) {
                if ($unresolved === []) {
                    break;
                }
                $table = self::TABLES[$element];
                $remainingStripped = array_values(array_unique($unresolved));
                foreach (array_chunk($remainingStripped, 500) as $chunk) {
                    $ph = implode(',', array_fill(0, count($chunk), '?'));
                    try {
                        $st = $this->pdo->prepare("SELECT id, gramps_id FROM `$table` WHERE gramps_id IN ($ph)");
                        $st->execute($chunk);
                        foreach ($st->fetchAll() as $row) {
                            $gid = (string)$row['gramps_id'];
                            $id  = (int)$row['id'];
                            foreach ($strippedToOrig[$gid] ?? [] as $orig => $_) {
                                if (isset($unresolved[$orig]) && !isset($this->map[$orig])) {
                                    $this->map[$orig] = ['type' => $refType, 'id' => $id];
                                    unset($unresolved[$orig]);
                                }
                            }
                        }
                    } catch (Throwable $e) {
                        // Tabelle fehlt — ueberspringen
                    }
                }
            }
        }

        // Alles uebrige in den Negativ-Cache
        foreach ($unresolved as $h => $_) {
            $this->missCache[$h] = true;
        }
    }

    /**
     * Lazy Handle-Aufloesung: Schlägt ein Handle in der Map fehl, wird er
     * beim ersten Gebrauch in der Datenbank nachgeschlagen und das Ergebnis
     * in der Map gecacht (Negative Treffer in $missCache).
     *
     * Ersetzt das komplette Priming der Handle-Map (primeExistingHandles):
     * fuer grosse Datenbanken (mehrere hunderttausend Objekte) wuerde ein
     * Voll-Priming die Speichergrenze von PHP sprengen. Geladen wird nur,
     * was ein Durchlauf tatsächlich referenziert — im Slice-Modus ist das
     * pro Scheibe begrenzt.
     */
    private function lookupHandle(string $handle): ?array
    {
        if ($handle === '') {
            return null;
        }
        if (isset($this->map[$handle])) {
            return $this->map[$handle];
        }
        if (isset($this->missCache[$handle])) {
            return null;
        }
        $entry = $this->dbLookupHandle($handle);
        if ($entry === null) {
            $this->missCache[$handle] = true;
            return null;
        }
        $this->map[$handle] = $entry;
        return $entry;
    }

    /**
     * Einzel-Handle-Suche in der Datenbank. Drei Quellen, der Reihe nach:
     * 1. sync_handles — von Gramps vergebene Handles (claimSlot legt sie
     *    OHNE fuehrenden "_" ab, im XML stehen sie MIT "_"; beide
     *    Varianten abfragen). handle ist PRIMARY KEY.
     * 2. tags.sync_handle — Tag-Handles stehen nicht in sync_handles.
     * 3. Konvention "_" + gramps_id (xml_export.php): Der Typ ist am
     *    Handle nicht erkennbar, deshalb alle Objekt-Tabellen in EINER
     *    UNION-Abfrage durchsuchen (je uq_gramps_id-Index).
     */
    private function dbLookupHandle(string $handle): ?array
    {
        $stripped = str_replace('_', '', $handle);
        if ($stripped === '') {
            return null;
        }
        // 1) sync_handles
        try {
            $st = $this->stmt('SELECT gramps_id, ref_type FROM sync_handles WHERE handle IN (?, ?)');
            $st->execute([$handle, $stripped]);
            $row = $st->fetch();
            if ($row !== false && (string)$row['gramps_id'] !== '') {
                $refType = (string)$row['ref_type'];
                $table = null;
                foreach (self::REFTYPES as $element => $rt) {
                    if ($rt === $refType) {
                        $table = self::TABLES[$element];
                        break;
                    }
                }
                if ($table !== null) {
                    $st2 = $this->stmt('SELECT id FROM `' . $table . '` WHERE gramps_id = ?');
                    $st2->execute([$row['gramps_id']]);
                    $id = $st2->fetchColumn();
                    if ($id !== false) {
                        return ['type' => $refType, 'id' => (int)$id];
                    }
                }
            }
        } catch (Throwable $e) {
            // sync_handles fehlt (alte Installation) — Konvention weiter probieren
        }
        // 2) tags
        try {
            $st = $this->stmt('SELECT id FROM tags WHERE sync_handle IN (?, ?)');
            $st->execute([$handle, $stripped]);
            $id = $st->fetchColumn();
            if ($id !== false) {
                return ['type' => 'tag', 'id' => (int)$id];
            }
        } catch (Throwable $e) {
            // Tabelle/Spalte fehlt — ignorieren
        }
        // 3) Konvention "_" + gramps_id
        try {
            $parts = [];
            $params = [];
            foreach (self::REFTYPES as $element => $refType) {
                $parts[] = '(SELECT ? AS t, id FROM `' . self::TABLES[$element] . '` WHERE gramps_id = ?)';
                $params[] = $refType;
                $params[] = $stripped;
            }
            // Hinweis: KEIN "SELECT t, id FROM"-Prefix — jede UNION-Komponente
            // liefert bereits t und id; ein Prefix machte die erste Klammer zur
            // abgeleiteten Tabelle ohne Alias (Syntaxfehler in MariaDB).
            $st = $this->stmt(implode(' UNION ALL ', $parts) . ' LIMIT 1');
            $st->execute($params);
            $row = $st->fetch();
            if ($row !== false) {
                return ['type' => (string)$row['t'], 'id' => (int)$row['id']];
            }
        } catch (Throwable $e) {
            // Objekt-Tabellen fehlen — ignorieren
        }
        return null;
    }

    private function resolve(string $handle): ?int
    {
        return $this->lookupHandle($handle)['id'] ?? null;
    }

    private function pass2Person(string $refType, int $id, array $obj): void
    {
        // Ereignisbeteiligungen (ord = Dokumentreihenfolge fuer den Export;
        // priv = Vertraulichkeits-Flag des eventref-Elements)
        $st = $this->stmt('INSERT IGNORE INTO event_participants (event_id, person_id, role, ord, priv) VALUES (?, ?, ?, ?, ?)');
        // Zitate: ein gemeinsamer Zaehler fuer Personen- und Attribut-Ebene,
        // damit die Export-Reihenfolge der Dokumentreihenfolge entspricht
        $stZ2 = $this->stmt('INSERT IGNORE INTO person_citations (person_id, citation_id, ord) VALUES (?, ?, ?)');
        $citOrd = 0;
        $evOrd = 0;
        foreach (x_all($obj, 'eventref') as $ref) {
            $h = x_attr($ref, 'hlink');
            $ev = $this->lookupHandle($h);
            if ($ev !== null && $ev['type'] === 'event') {
                $evOrd++;
                $st->execute([$ev['id'], $id, x_attr($ref, 'role'), $evOrd, x_attr($ref, 'priv') === '1' ? 1 : 0]);
            }
            foreach (x_all($ref, 'attribute') as $attr) {
                foreach (x_all($attr, 'citationref') as $cr) {
                    $cid = $this->resolve(x_attr($cr, 'hlink'));
                    if ($cid !== null) {
                        $citOrd++;
                        $stZ2->execute([$id, $cid, $citOrd]);
                    }
                }
            }
        }
        // LDS-Anordinationen (Temple-Records): Typ + Ort flach in people.
        $lds = x_all($obj, 'lds_ord');
        if ($lds !== []) {
            $stLO = $this->stmt('UPDATE people SET lds_ord_type = ?, lds_ord_place_id = ? WHERE id = ?');
            foreach ($lds as $lo) {
                $plEl = x_first($lo, 'place');
                $stLO->execute([
                    x_attr($lo, 'type'),
                    $plEl !== null ? $this->resolve(x_attr($plEl, 'hlink')) : null,
                    $id,
                ]);
            }
        }
        // Familie, in der die Person ein KIND ist ("childof"). Die
        // offizielle Kinderliste steht zusaetzlich im families-Element
        // (<childref>) und wird in pass2Family beruecksichtigt; dort wird
        // ord_childof ueberschrieben, falls beide Quellen dieselbe Relation
        // melden. INSERT ... ON DUPLICATE laesst beide Ordnungen zu.
        $stC = $this->stmt(
            'INSERT INTO family_children (family_id, child_id, ord_childof) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE ord_childof = VALUES(ord_childof)'
        );
        $childOrd = 0;
        foreach (x_all($obj, 'childof') as $ref) {
            $fid = $this->resolve(x_attr($ref, 'hlink'));
            if ($fid !== null) {
                $childOrd++;
                $stC->execute([$fid, $id, $childOrd]);
            }
        }
        // "parentin" heisst NICHT "Kind dieser Familie", sondern verweist auf
        // die Familie, in der die Person ein Elternteil ist (z. B. Charles
        // und Caroline mit parentin auf ihre gemeinsame Familie F0001).
        // Frueher wurde das falsch als Kind-Verknuepfung interpretiert,
        // wodurch Eltern Kinder ihrer eigenen Familie wurden. Wir sammeln
        // die Paare und fuellen in der Nacharbeit nur fehlende Elternangaben.
        // Zusaetzlich in person_parentins mit Dokumentreihenfolge speichern:
        // der Export schreibt parentin in genau dieser Ordnung.
        $stP = $this->stmt('INSERT INTO person_parentins (person_id, family_id, ord) VALUES (?, ?, ?)');
        $pinOrd = 0;
        foreach (x_all($obj, 'parentin') as $ref) {
            $fid = $this->resolve(x_attr($ref, 'hlink'));
            if ($fid !== null) {
                $pinOrd++;
                $stP->execute([$id, $fid, $pinOrd]);
            }
        }
        // Assoziationen (Zeugen etc.) - Gramps schreibt <personref rel="...">
        $stA = $this->stmt('INSERT IGNORE INTO person_associations (person_id, other_id, assoc_type, ord) VALUES (?, ?, ?, ?)');
        $assocOrd = 0;
        foreach (x_all($obj, 'personref') as $ref) {
            $oid = $this->resolve(x_attr($ref, 'hlink'));
            if ($oid !== null) {
                $assocOrd++;
                $stA->execute([$id, $oid, x_attr($ref, 'rel'), $assocOrd]);
            }
        }
        // Zitate auf Personenebene
        $stZ = $this->stmt('INSERT IGNORE INTO person_citations (person_id, citation_id, ord) VALUES (?, ?, ?)');
        foreach (x_all($obj, 'citationref') as $ref) {
            $cid = $this->resolve(x_attr($ref, 'hlink'));
            if ($cid !== null) {
                $citOrd++;
                $stZ->execute([$id, $cid, $citOrd]);
            }
        }
        // Namen: Zitate und Notizen an den einzelnen Namen (Reihenfolge wie
        // in insertPerson = id-Aufsteigend)
        $stName = $this->stmt('SELECT id FROM person_names WHERE person_id = ? ORDER BY id');
        $stName->execute([$id]);
        $nameIds = $stName->fetchAll(PDO::FETCH_COLUMN);
        $names = x_all($obj, 'name');
        $stNC = $this->stmt('INSERT INTO name_citations (name_id, citation_id, ord) VALUES (?, ?, ?)');
        foreach ($names as $i => $name) {
            if (!isset($nameIds[$i])) {
                continue;
            }
            $nameId = (int)$nameIds[$i];
            $ncOrd = 0;
            foreach (x_all($name, 'citationref') as $cr) {
                $cid = $this->resolve(x_attr($cr, 'hlink'));
                if ($cid !== null) {
                    $ncOrd++;
                    $stNC->execute([$nameId, $cid, $ncOrd]);
                }
            }
            $this->linkNotes('name', $nameId, $name);
        }
        // Medien der Person (Galerie)
        $stM = $this->stmt('UPDATE media SET person_id = ? WHERE id = ? AND person_id IS NULL');
        foreach (x_all($obj, 'objref') as $ref) {
            $mid = $this->resolve(x_attr($ref, 'hlink'));
            if ($mid !== null) {
                $stM->execute([$id, $mid]);
            }
        }
        $this->saveObjrefs('person', $id, $obj);
        $this->linkNotes($refType, $id, $obj);
        $this->linkAttributes($refType, $id, $obj, ['attribute']);
        $this->linkUrls($refType, $id, $obj);
    }

    private function pass2Family(string $refType, int $id, array $obj): void
    {
        $st = $this->stmt('UPDATE families SET husband_id = ? WHERE id = ? AND husband_id IS NULL');
        $f = x_first($obj, 'father');
        if ($f !== null) {
            $hid = $this->resolve(x_attr($f, 'hlink'));
            if ($hid !== null) {
                $st->execute([$hid, $id]);
            }
        }
        $stW = $this->stmt('UPDATE families SET wife_id = ? WHERE id = ? AND wife_id IS NULL');
        $m = x_first($obj, 'mother');
        if ($m !== null) {
            $wid = $this->resolve(x_attr($m, 'hlink'));
            if ($wid !== null) {
                $stW->execute([$wid, $id]);
            }
        }
        // Kinder: die childof-Verweise der Personen koennten diese Zeilen
        // schon angelegt haben (Durchgang 1 der people-Sektion); dort steht
        // dann ord_childof. Hier ergaenzen wir nur ord_childref. Das priv-
        // Flag steht ausschliesslich auf dem childref-Element und wird
        // hier ueberschrieben.
        $stC = $this->stmt(
            'INSERT INTO family_children (family_id, child_id, ord_childref, priv) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE ord_childref = VALUES(ord_childref), priv = VALUES(priv)'
        );
        $childOrd = 0;
        $stCRC = $this->stmt('INSERT INTO childref_citations (family_id, child_id, citation_id, ord) VALUES (?, ?, ?, ?)');
        foreach (x_all($obj, 'childref') as $ref) {
            $cid = $this->resolve(x_attr($ref, 'hlink'));
            if ($cid !== null) {
                $childOrd++;
                $stC->execute([$id, $cid, $childOrd, x_attr($ref, 'priv') === '1' ? 1 : 0]);
                // Seltene Verschachtelung: citationref-Kinder innerhalb des childref
                $crcOrd = 0;
                foreach (x_all($ref, 'citationref') as $cr) {
                    $crCid = $this->resolve(x_attr($cr, 'hlink'));
                    if ($crCid !== null) {
                        $crcOrd++;
                        $stCRC->execute([$id, $cid, $crCid, $crcOrd]);
                    }
                }
            }
        }
        // Familienereignisse (Heirat etc.): das eventref verweist auf ein
        // Ereignis, nicht auf eine Person. Verknuepfung in event_families
        // uebernehmen; daraus leitet evt_recalc_all() die flachen Spalten ab.
        // role bleibt erhalten (Familienereignisse haben meist "Family").
        $stE = $this->stmt('INSERT IGNORE INTO event_families (event_id, family_id, ord, role) VALUES (?, ?, ?, ?)');
        $evOrd = 0;
        foreach (x_all($obj, 'eventref') as $ref) {
            $h = x_attr($ref, 'hlink');
            $ev = $this->lookupHandle($h);
            if ($ev !== null && $ev['type'] === 'event') {
                $evOrd++;
                $stE->execute([$ev['id'], $id, $evOrd, x_attr($ref, 'role')]);
            }
        }
        // Zitate auf der Familie
        $stZ = $this->stmt('INSERT INTO family_citations (family_id, citation_id, ord) VALUES (?, ?, ?)');
        $citOrd = 0;
        foreach (x_all($obj, 'citationref') as $ref) {
            $cid = $this->resolve(x_attr($ref, 'hlink'));
            if ($cid !== null) {
                $citOrd++;
                $stZ->execute([$id, $cid, $citOrd]);
            }
        }
        $this->saveObjrefs('family', $id, $obj);
        $this->linkNotes($refType, $id, $obj);
        $this->linkAttributes($refType, $id, $obj, ['attribute']);
        $this->linkUrls($refType, $id, $obj);
    }

    private function pass2Event(string $refType, int $id, array $obj): void
    {
        $st = $this->stmt('UPDATE events SET place_id = ? WHERE id = ? AND place_id IS NULL');
        $p = x_first($obj, 'place');
        if ($p !== null) {
            $pid = $this->resolve(x_attr($p, 'hlink'));
            if ($pid !== null) {
                $st->execute([$pid, $id]);
            }
        }
        $stZ = $this->stmt('INSERT IGNORE INTO event_citations (event_id, citation_id, ord) VALUES (?, ?, ?)');
        $citOrd = 0;
        foreach (x_all($obj, 'citationref') as $ref) {
            $cid = $this->resolve(x_attr($ref, 'hlink'));
            if ($cid !== null) {
                $citOrd++;
                $stZ->execute([$id, $cid, $citOrd]);
            }
        }
        $this->saveObjrefs('event', $id, $obj);
        $this->linkNotes($refType, $id, $obj);
        $this->linkAttributes($refType, $id, $obj, ['attribute']);
        $this->linkUrls($refType, $id, $obj);
    }

    private function pass2Place(string $refType, int $id, array $obj): void
    {
        // Enclosure (umreitender Ort) – erster Eintrag wins
        $st = $this->stmt('UPDATE places SET parent_id = ? WHERE id = ? AND parent_id IS NULL');
        foreach (x_all($obj, 'placeref') as $ref) {
            $pid = $this->resolve(x_attr($ref, 'hlink'));
            if ($pid !== null) {
                $st->execute([$pid, $id]);
            }
        }
        // Alle Enclosures in Dokumentreihenfolge speichern (Gramps kann
        // denselben Ort mehrfach referenzieren; der Export schreibt alle).
        $stPP = $this->stmt('INSERT INTO place_parents (place_id, parent_place_id, ord) VALUES (?, ?, ?)');
        $ppOrd = 0;
        foreach (x_all($obj, 'placeref') as $ref) {
            $pid = $this->resolve(x_attr($ref, 'hlink'));
            if ($pid !== null) {
                $ppOrd++;
                $stPP->execute([$id, $pid, $ppOrd]);
            }
        }
        // Zitate auf dem Ort
        $stZ = $this->stmt('INSERT INTO place_citations (place_id, citation_id, ord) VALUES (?, ?, ?)');
        $citOrd = 0;
        foreach (x_all($obj, 'citationref') as $ref) {
            $cid = $this->resolve(x_attr($ref, 'hlink'));
            if ($cid !== null) {
                $citOrd++;
                $stZ->execute([$id, $cid, $citOrd]);
            }
        }
        $this->saveObjrefs('place', $id, $obj);
        $this->linkNotes($refType, $id, $obj);
        $this->linkUrls($refType, $id, $obj);
    }

    private function pass2Citation(string $refType, int $id, array $obj): void
    {
        $st = $this->stmt('UPDATE citations SET source_id = ? WHERE id = ? AND source_id IS NULL');
        foreach (x_all($obj, 'sourceref') as $ref) {
            $sid = $this->resolve(x_attr($ref, 'hlink'));
            if ($sid !== null) {
                $st->execute([$sid, $id]);
            }
        }
        $stM = $this->stmt('UPDATE citations SET media_id = ? WHERE id = ? AND media_id IS NULL');
        foreach (x_all($obj, 'objref') as $ref) {
            $mid = $this->resolve(x_attr($ref, 'hlink'));
            if ($mid !== null) {
                $stM->execute([$mid, $id]);
            }
        }
        $this->saveObjrefs('citation', $id, $obj);
        $this->linkNotes($refType, $id, $obj);
        // Quellen-Attribute des Zitats (srcattribute)
        $this->linkAttributes($refType, $id, $obj, ['srcattribute']);
    }

    private function pass2Source(string $refType, int $id, array $obj): void
    {
        // Alle Repository-Verweise behalten (Quelle kann mehrere Repos
        // referenzieren); die flachen Spalten spiegeln den ersten.
        $stFlat = $this->stmt('UPDATE sources SET repository_id = ?, call_number = ?, medium = ? WHERE id = ? AND repository_id IS NULL');
        $stR = $this->stmt('INSERT INTO source_repositories (source_id, repo_id, callno, medium, ord) VALUES (?, ?, ?, ?, ?)');
        $repOrd = 0;
        foreach (x_all($obj, 'reporef') as $ref) {
            $rid = $this->resolve(x_attr($ref, 'hlink'));
            if ($rid !== null) {
                $repOrd++;
                $callno = x_attr($ref, 'callno');
                $medium = x_attr($ref, 'medium');
                $stR->execute([$id, $rid, $callno, $medium, $repOrd]);
                $stFlat->execute([$rid, $callno, $medium, $id]);
            }
        }
        $this->saveObjrefs('source', $id, $obj);
        $this->linkNotes($refType, $id, $obj);
        $this->linkAttributes($refType, $id, $obj, ['srcattribute', 'attribute']);
    }

    /**
     * <objref>-Medienverweise (person/family/event/citation/source/place)
     * in Dokumentreihenfolge speichern. Die Kind-Elemente von <objref>
     * (region/attribute/citationref/noteref) werden nicht mit erfasst —
     * im aktuellen Bestand kommen sie nicht vor.
     */
    private function saveObjrefs(string $objType, int $id, array $obj): void
    {
        $refs = x_all($obj, 'objref');
        $del = $this->stmt('DELETE FROM object_objrefs WHERE obj_type = ? AND obj_id = ?');
        $del->execute([$objType, $id]);
        if ($refs === []) {
            return;
        }
        $st = $this->stmt(
            'INSERT INTO object_objrefs (obj_type, obj_id, media_id, ord, priv) VALUES (?, ?, ?, ?, ?)'
        );
        $ord = 0;
        foreach ($refs as $ref) {
            $mid = $this->resolve(x_attr($ref, 'hlink'));
            if ($mid === null) {
                continue;
            }
            $st->execute([$objType, $id, $mid, $ord, x_attr($ref, 'priv') === '1' ? 1 : 0]);
            $ord++;
        }
    }

    /* ---------------------------------------------------- generische Verknuepfungen */

    private function linkTags(string $refType, int $id, array $obj): void
    {
        $st = $this->stmt('INSERT IGNORE INTO tag_links (tag_id, ref_type, ref_id, ord) VALUES (?, ?, ?, ?)');
        $ord = 0;
        foreach (x_all($obj, 'tagref') as $ref) {
            $tid = $this->resolve(x_attr($ref, 'hlink'));
            if ($tid !== null) {
                $ord++;
                $st->execute([$tid, $refType, $id, $ord]);
            }
        }
    }

    private function linkNotes(string $refType, int $id, array $obj): void
    {
        $st = $this->stmt('INSERT IGNORE INTO note_links (note_id, ref_type, ref_id, ord) VALUES (?, ?, ?, ?)');
        $stU = $this->stmt('UPDATE notes SET person_id = ? WHERE id = ? AND person_id IS NULL');
        $ord = 0;
        foreach (x_all($obj, 'noteref') as $ref) {
            $nid = $this->resolve(x_attr($ref, 'hlink'));
            if ($nid === null) {
                continue;
            }
            $ord++;
            $st->execute([$nid, $refType, $id, $ord]);
            if ($refType === 'person') {
                $stU->execute([$id, $nid]);   // Zusaetzlich die Spalte notes.person_id pflegen
            }
        }
    }

    private function linkAttributes(string $refType, int $id, array $obj, array $tags): void
    {
        $st = $this->stmt('INSERT INTO attributes (ref_type, ref_id, attr_type, attr_value) VALUES (?, ?, ?, ?)');
        // Notizen, die an ein Attribut haengen (note_links ref_type='attribute')
        $stN = $this->stmt('INSERT IGNORE INTO note_links (note_id, ref_type, ref_id, ord) VALUES (?, ?, ?, ?)');
        foreach ($tags as $tag) {
            foreach (x_all($obj, $tag) as $attr) {
                // Whitespace im Element-Text ist Einrueckung, kein Inhalt:
                // erst trimmen, dann auf das value-Attribut zurueckfallen.
                // Sonst landen reine Einrueckungen als Attributwert in der DB.
                $attrText = trim((string)$attr['text']);
                $st->execute([$refType, $id, x_attr($attr, 'type'), $attrText !== '' ? $attrText : x_attr($attr, 'value')]);
                $attrId = (int)$this->pdo->lastInsertId();
                $ord = 0;
                foreach (x_all($attr, 'noteref') as $nr) {
                    $nid = $this->resolve(x_attr($nr, 'hlink'));
                    if ($nid !== null) {
                        $ord++;
                        $stN->execute([$nid, 'attribute', $attrId, $ord]);
                    }
                }
            }
        }
    }

    private function linkUrls(string $refType, int $id, array $obj): void
    {
        $st = $this->stmt('INSERT INTO urls (ref_type, ref_id, href, link_type, description) VALUES (?, ?, ?, ?, ?)');
        foreach (x_all($obj, 'url') as $url) {
            $href = trim(x_attr($url, 'href'));
            if ($href === '') {
                continue;
            }
            $desc = trim(x_attr($url, 'description'));
            $st->execute([$refType, $id, $href, x_attr($url, 'type'), $desc !== '' ? $desc : null]);
        }
    }

    /* ---------------------------------------------------- Datum */

    /**
     * Extrahiert aus dem Datums-Knoten eines Objekts:
     * [Datum oder null, Originaltext, Typ, Qualitaet, Art].
     * Art ist eine der Auspraegungen val/span/range/str (leer = kein Datum).
     * Typ/Qualitaet bleiben fuer den Export erhalten ("about", "vor" ...),
     * da Gramps keine Textattribute schreibt und der Rohstring allein
     * Typ und Qualitaet nicht unterscheidbar macht.
     */
    private function extractDate(array $node): array
    {
        $dv = x_first($node, 'dateval');
        if ($dv !== null) {
            $val = trim(x_attr($dv, 'val'));
            $type = trim(x_attr($dv, 'type'));
            $qual = trim(x_attr($dv, 'quality'));
            $q = $type !== '' ? $type : $qual;
            $prefix = self::DATE_PREFIXES[$q] ?? '';
            // Ein mitgelieferter Originaltext ("12. Mai 1865") geht vor dem
            // technisch generierten Wert ("1865-05-12") als Rohdatum.
            $text = trim(x_attr($dv, 'text'));
            return [self::parseDate($val), $text !== '' ? $text : trim($prefix . $val), $type, $qual, 'val'];
        }
        $ds = x_first($node, 'datespan');
        if ($ds !== null) {
            $start = trim(x_attr($ds, 'start'));
            $stop  = trim(x_attr($ds, 'stop'));
            $text  = trim(x_attr($ds, 'text'));
            $type  = trim(x_attr($ds, 'type'));
            $qual  = trim(x_attr($ds, 'quality'));
            return [self::parseDate($start), $text !== '' ? $text : $start . ' – ' . $stop, $type, $qual, 'span'];
        }
        $dr = x_first($node, 'daterange');
        if ($dr !== null) {
            $start = trim(x_attr($dr, 'start'));
            $stop  = trim(x_attr($dr, 'stop'));
            $text  = trim(x_attr($dr, 'text'));
            $type  = trim(x_attr($dr, 'type'));
            $qual  = trim(x_attr($dr, 'quality'));
            return [self::parseDate($start), $text !== '' ? $text : $start . ' – ' . $stop, $type, $qual, 'range'];
        }
        $dt = x_first($node, 'datestr');
        if ($dt !== null) {
            // MOD_TEXTONLY: freier Text, kein parsebares Datum
            $val = trim(x_attr($dt, 'val'));
            if ($val === '') {
                $val = trim(x_text($dt));
            }
            return [null, $val, '', '', $val !== '' ? 'str' : ''];
        }
        return [null, '', '', '', ''];
    }

    /** "1901-02-03", "1901-02" oder "1901" -> YYYY-MM-DD oder null */
    private static function parseDate(string $val): ?string
    {
        $val = trim($val);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $val, $m)) {
            return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $val : null;
        }
        if (preg_match('/^(\d{4})-(\d{2})$/', $val, $m) && (int)$m[2] >= 1 && (int)$m[2] <= 12) {
            return $val . '-01';
        }
        if (preg_match('/^(\d{4})$/', $val, $m)) {
            return $m[1] . '-01-01';
        }
        return null;
    }

    /* ---------------------------------------------------- Nacharbeit */

    private function postProcess(): void
    {
        // "parentin"-Paare verwerten: Ist einer Familie trotz elterlicher
        // Verweise kein Elternteil zugeordnet worden, ergaenzen wir die
        // Luecke (nur NULL-Werte, vorhandene Grenzen bleiben unangetastet).
        // Per Bulk-UPDATE statt N+1-Einzelabfragen.
        $this->pdo->exec(
            'UPDATE families f
             JOIN (
                 SELECT pp.family_id, MIN(pp.person_id) AS pid
                 FROM person_parentins pp
                 JOIN people p ON p.id = pp.person_id
                 WHERE p.sex = \'M\'
                 GROUP BY pp.family_id
             ) x ON x.family_id = f.id
             SET f.husband_id = x.pid
             WHERE f.husband_id IS NULL'
        );
        $this->pdo->exec(
            'UPDATE families f
             JOIN (
                 SELECT pp.family_id, MIN(pp.person_id) AS pid
                 FROM person_parentins pp
                 JOIN people p ON p.id = pp.person_id
                 WHERE p.sex = \'F\'
                 GROUP BY pp.family_id
             ) x ON x.family_id = f.id
             SET f.wife_id = x.pid
             WHERE f.wife_id IS NULL'
        );
        // Datenbereinigung: Eine Person kann nicht zugleich Kind und
        // Elternteil derselben Familie sein. Solche Widersprueche koennen
        // aus fehlerhaften Quelldaten stammen (fruehere Importversionen);
        // wir entfernen sie.
        $deleted = $this->pdo->exec(
            'DELETE fc FROM family_children fc
             JOIN families f ON f.id = fc.family_id
             WHERE fc.child_id = f.husband_id OR fc.child_id = f.wife_id'
        );
        if ($deleted > 0) {
            $this->logStep(sprintf(
                'Bereinigung: %d Kinder-Verknuepfungen entfernt, die zugleich Elternteil der jeweiligen Familie sind',
                $deleted
            ));
        }
        // Geburtsdaten aus den Geburtsereignissen ableiten
        $this->pdo->exec(
            'UPDATE people p
             JOIN event_participants ep ON ep.person_id = p.id
             JOIN events e ON e.id = ep.event_id
             LEFT JOIN places pl ON pl.id = e.place_id
             SET p.birth_date = e.date_val,
                 p.birth_date_raw = e.date_raw,
                 p.birth_place = pl.name
             WHERE e.event_type IN (\'Birth\', \'Geburt\')
               AND ep.role IN (\'Primary\', \'\')
               AND p.birth_date IS NULL'
        );
        // Todesdaten aehnlich
        $this->pdo->exec(
            'UPDATE people p
             JOIN event_participants ep ON ep.person_id = p.id
             JOIN events e ON e.id = ep.event_id
             LEFT JOIN places pl ON pl.id = e.place_id
             SET p.death_date = e.date_val,
                 p.death_date_raw = e.date_raw,
                 p.death_place = pl.name
             WHERE e.event_type IN (\'Death\', \'Tod\')
               AND ep.role IN (\'Primary\', \'\')
               AND p.death_date IS NULL'
        );
        // Hauptperson setzen, falls keine definiert ist
        $st = $this->pdo->query('SELECT COUNT(*) c FROM people WHERE is_main = 1');
        if ((int)$st->fetch()['c'] === 0) {
            $this->pdo->exec('UPDATE people SET is_main = 1 ORDER BY id LIMIT 1');
        }
    }

    /* ---------------------------------------------------- Log */

    private function logStep(string $msg): void
    {
        $this->log[] = $msg;
    }
}

/* ------------------------------------------------------------ oeffentliche Funktion */

/**
 * Fuehrt den Import aus und gibt eine Statistik zurueck.
 *
 * @param PDO  $pdo     Datenbankverbindung
 * @param string $file  Pfad zur hochgeladenen Datei (.gramps/.gpkg/.xml)
 * @param bool $replace Existierende Objekte mit gleicher Gramps-ID ersetzen
 * @param bool $wipe    Vorher alle Daten loeschen
 * @param array $log    (Referenz) Fortschritts-Log
 */
function gramps_import(PDO $pdo, string $file, bool $replace, bool $wipe, array &$log): array
{
    // Grossdaten brauchen Speicher proportional zur Bandgroesse:
    // Limit anheben, falls es darunter liegt (XAMPP-Standard ist 512M).
    $cur = ini_get('memory_limit');
    if ($cur !== '' && (int)$cur > -1) {
        $bytes = (int)$cur;
        $unit  = strtolower(substr($cur, -1));
        if ($unit === 'm') { $bytes *= 1024 * 1024; } elseif ($unit === 'k') { $bytes *= 1024; } elseif ($unit === 'g') { $bytes *= 1024 * 1024 * 1024; }
        if ($bytes < 512 * 1024 * 1024) {
            @ini_set('memory_limit', '512M');
        }
    }
    $importer = new GrampsImporter($pdo, $replace, $log);
    return $importer->run($file, $wipe);
}