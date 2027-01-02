<?php
/**
 * GEDCOM-Import: liest eine .ged-Datei (5.5.1 und 7.0) und uebernimmt
 * Personen, Familien, Ereignisse, Orte, Quellen, Zitate, Archive,
 * Notizen und Medien in die Datenbank.
 *
 * Die_version wird aus dem HEADER (GEDC/VERS) ermittelt; der Parser
 * ist versionsunabhaengig und kennt beide Dialekte.
 */

/**
 * Oeffentliche Schnittstelle (analog gramps_import).
 *
 * @param PDO    $pdo
 * @param string $file   Pfad zur hochgeladenen .ged-Datei
 * @param bool   $replace (GEDCOM: wird ignoriert, es werden immer neue IDs vergeben)
 * @param bool   $wipe    Vorher alle genealogischen Daten loeschen
 * @param array  $log     (Referenz) Fortschritts-Log
 */
function gedcom_import(PDO $pdo, string $file, bool $replace, bool $wipe, array &$log): array
{
    $imp = new GedcomImporter($pdo, $wipe, $log);
    return $imp->run($file);
}

class GedcomImporter
{
    private PDO $pdo;
    private bool $wipe;
    /** @var array */
    private array $logRef;

    private array $stats = [
        'person' => 0, 'family' => 0, 'event' => 0, 'place' => 0,
        'citation' => 0, 'source' => 0, 'repository' => 0, 'note' => 0,
        'media' => 0, 'tag' => 0, 'skipped' => 0, 'errors' => [],
    ];

    /** Zaehler pro ID-Praefix fuer neue Gramps-IDs */
    private array $counters = [
        'I' => 0, 'F' => 0, 'E' => 0, 'P' => 0, 'S' => 0,
        'C' => 0, 'N' => 0, 'O' => 0, 'R' => 0,
    ];

    /** xref-String (ohne @) => ['t' => typ, 'id' => DB-ID] */
    private array $xref = [];

    /** Geparster Knotenbaum (Durchlauf 1 und 2 teilen sich die Struktur) */
    private array $nodes = [];

    /** Name => places.id (Duplikate vermeiden) */
    private array $placesByName = [];

    // Gesammelte Datensaetze (Durchlauf 1), Einfuegung in Durchlauf 2
    private array $repos = [];    // ['xref','name']
    private array $sources = [];  // ['xref','title','author','publ','call','repoX']
    private array $notes = [];    // ['xref','text']
    private array $medias = [];   // ['xref','title','file','form','date','raw','personX'?]
    private array $persons = [];  // Rohdatensaetze INDI
    private array $fams = [];     // Rohdatensaetze FAM

    private string $version = 'unbekannt';

    private const TABLE_BY_PREFIX = [
        'I' => 'people', 'F' => 'families', 'E' => 'events', 'P' => 'places',
        'S' => 'sources', 'C' => 'citations', 'N' => 'notes',
        'O' => 'media', 'R' => 'repositories',
    ];

    /** GEDCOM-Monate */
    private const MONTHS = [
        'JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4, 'MAY' => 5, 'JUN' => 6,
        'JUL' => 7, 'AUG' => 8, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12,
    ];

    /** GEDCOM-Tag -> kanonischer (englischer) Gramps-Ereignistyp */
    private const EVENT_CANON = [
        'BIRT' => 'Birth', 'DEAT' => 'Death', 'CHR' => 'Christening', 'BAPM' => 'Baptism',
        'CONF' => 'Confirmation', 'CREM' => 'Cremation', 'BURI' => 'Burial',
        'ADOP' => 'Adopted', 'EMIG' => 'Emigration', 'EMIGR' => 'Emigration',
        'IMMI' => 'Immigration', 'IMMIG' => 'Immigration', 'NATI' => 'Naturalization',
        'RESI' => 'Residence', 'RETI' => 'Retirement', 'OCCU' => 'Occupation',
        'CENS' => 'Census', 'GRAD' => 'Graduation', 'PROB' => 'Probate',
        'WILL' => 'Will', 'RELI' => 'Religion', 'MARR' => 'Marriage',
        'DIV'  => 'Divorce', 'ENGA' => 'Engagement',
    ];

    public function __construct(PDO $pdo, bool $wipe, array &$log)
    {
        $this->pdo   = $pdo;
        $this->wipe  = $wipe;
        $this->logRef = &$log;
    }

    /* ============================================================ Ablauf */

    public function run(string $file): array
    {
        if (!is_file($file)) {
            throw new RuntimeException('Datei nicht gefunden.');
        }
        $content = file_get_contents($file);
        if ($content === false) {
            throw new RuntimeException('Datei kann nicht gelesen werden.');
        }

        // Zeichensatz aus dem HEADER beruecksichtigen
        $content = $this->detectCharset($content);

        [$nodes, $roots] = $this->parseTree($content);
        $this->nodes = $nodes;

        // Durchlauf 1: Sammelrecords
        foreach ($roots as $rid) {
            try {
                $this->collect($nodes, $rid);
            } catch (Throwable $t) {
                $this->addError($t->getMessage());
            }
        }

        $this->logStep(sprintf(
            'GEDCOM %s gelesen: %d Personen, %d Familien, %d Quellen, %d Notizen, %d Medien.',
            $this->version,
            count($this->persons), count($this->fams),
            count($this->sources), count($this->notes), count($this->medias)
        ));

        // TRUNCATEcommitted implizit => wipes vor der Transaktion
        if ($this->wipe) {
            $this->wipeData();
        }
        // Spalte/Index people.name_key vor der Transaktion sicherstellen
        // (DDL wuerde sonst ein implizites Commit ausloesen).
        if (function_exists('people_ensure_name_key')) {
            people_ensure_name_key($this->pdo);
        }

        $this->pdo->beginTransaction();
        try {
            $this->loadPlaces();
            $this->insertRepositories();
            $this->insertSources();
            $this->insertNotes();
            $this->insertMedia();
            $this->insertPersons();
            $this->insertFamilies();
            $this->resolveLinks();
            $this->pdo->commit();
        } catch (Throwable $t) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $t;
        }

        // Ereignisse sind die Quelle der Wahrheit: flache Spalten
        // (birth/death/marriage) daraus neu ableiten, ohne Timestamp-Bump.
        require_once __DIR__ . '/events_lib.php';
        evt_recalc_all(false);

        // Nach Wipe/Import nicht mehr referenzierte Mediendateien aufraeumen.
        if (!$this->pdo->inTransaction()) {
            try {
                $clean = media_cleanup_orphans($this->pdo, media_dir());
                if (!empty($clean['files'])) {
                    $this->logStep(sprintf(
                        'Nicht mehr verwendete Mediendateien entfernt: %d (%s MB).',
                        (int)$clean['deleted'], number_format(((int)$clean['bytes']) / 1048576, 1, ',', '.')
                    ));
                }
            } catch (Throwable $e) {
                $this->logStep('Medien-Aufraeumen fehlgeschlagen: ' . $e->getMessage());
            }
            try {
                $hs = sync_handles_cleanup($this->pdo);
                if ((int)($hs['removed'] ?? 0) > 0) {
                    $this->logStep(sprintf('Veraltete Handle-Zuordnungen entfernt: %d.', (int)$hs['removed']));
                }
            } catch (Throwable $e) {
                $this->logStep('Handle-Bereinigung fehlgeschlagen: ' . $e->getMessage());
            }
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

    /* ============================================================ Parsen */

    /**
     * Zerlegt den Text in einen Knotenbaum.
     * Rueckgabe: [$nodes, $rootIds]
     */
    private function parseTree(string $content): array
    {
        $lines = preg_split("/\r\n|\r|\n/", $content);
        $nodes  = [];
        $stack  = [];   // Ebene => Knoten-ID
        $roots  = [];

        foreach ($lines as $raw) {
            $line = rtrim($raw);
            if (trim($line) === '') {
                continue;
            }
            // Ebene [xref] TAG wert
            if (!preg_match('/^(\d+)\s*(?:@([^@]*)@\s+)?(\S+)(?:\s(.*))?$/', $line, $m)) {
                $this->stats['skipped']++;   // Muellzeile
                continue;
            }
            $lvl  = (int)$m[1];
            $node = [
                'lvl'  => $lvl,
                'xref' => $m[2] ?? '',
                'tag'  => strtoupper($m[3]),
                'val'  => $m[4] ?? '',
                'kids' => [],
            ];
            // Referenzwerte "@x@" in das xref-Feld heben (z. B. "1 FAMC @I1@")
            if ($node['xref'] === '' && preg_match('/^@(.+)@$/u', $node['val'], $mm)) {
                $node['xref'] = $mm[1];
                $node['val']  = '';
            }
            $id = count($nodes);
            $nodes[] = $node;

            if ($lvl === 0) {
                $roots[] = $id;
                $stack = [0 => $id];
            } else {
                $parent = $stack[$lvl - 1] ?? null;
                if ($parent !== null) {
                    $nodes[$parent]['kids'][] = $id;
                } else {
                    $roots[] = $id;   // Ebene ohne Vorgaenger: als Wurzel fangen
                }
                $stack[$lvl] = $id;
                foreach ($stack as $k => $v) {
                    if ($k > $lvl) {
                        unset($stack[$k]);
                    }
                }
            }
        }
        return [$nodes, $roots];
    }

    /** Zeichensatz Konvertierung (HEADER "1 CHAR x") */
    private function detectCharset(string $content): string
    {
        if (preg_match('/^1 CHAR\s+(.+)$/mi', $content, $m)) {
            $char = strtoupper(trim($m[1]));
            $map = [
                'UTF-8' => null, 'UTF8' => null, 'UTF-16' => null,
                'WINDOWS-1252' => 'Windows-1252', 'CP1252' => 'Windows-1252',
                'ASCII' => 'ISO-8859-1', 'ANSEL' => 'ISO-8859-1',
                'ISO 8859-1' => 'ISO-8859-1', 'LATIN-1' => 'ISO-8859-1',
            ];
            if (array_key_exists($char, $map) && $map[$char] !== null
                && function_exists('mb_convert_encoding')) {
                $conv = @mb_convert_encoding($content, 'UTF-8', $map[$char]);
                if ($conv !== false) {
                    return $conv;
                }
            }
        }
        return $content;
    }

    /** Erster Knoten mit Tag (tiefsuche) */
    private function find(array $nodes, int $id, string $tag): ?int
    {
        foreach ($nodes[$id]['kids'] as $kid) {
            if ($nodes[$kid]['tag'] === $tag) {
                return $kid;
            }
            $r = $this->find($nodes, $kid, $tag);
            if ($r !== null) {
                return $r;
            }
        }
        return null;
    }

    /** Wert eines Subdatensatzes (erster Treffer, ohne xref) */
    private function valOf(array $nodes, int $id, string $tag): string
    {
        $k = $this->find($nodes, $id, $tag);
        return $k !== null ? trim($nodes[$k]['val']) : '';
    }

    /** xref-Wert eines Subdatensatzes, z. B. "1 FAMC @I1@" (auch verschachtelt) */
    private function xrefOf(array $nodes, int $id, string $tag): string
    {
        $k = $this->find($nodes, $id, $tag);
        if ($k !== null) {
            if ($nodes[$k]['xref'] !== '') {
                return $nodes[$k]['xref'];
            }
            // Manche Exporte schreiben die Referenz als Wert: "1 REPO @R1@"
            if (preg_match('/^@(.+)@$/', trim($nodes[$k]['val']), $m)) {
                return $m[1];
            }
        }
        return '';
    }

    /** Mehrzeiliger Text: NOTE/TEXT + CONT (Zeilenumbruch) / CONC (ohne) */
    private function textOf(array $nodes, int $id): string
    {
        $base = null;
        $out  = '';
        foreach ($nodes[$id]['kids'] as $kid) {
            $tag = $nodes[$kid]['tag'];
            $val = $nodes[$kid]['val'];
            if ($tag === 'NOTE' || $tag === 'TEXT') {
                if ($base === null) {
                    $base = $val;
                } else {
                    $out .= "\n" . $val;   // weitere TEXT/NOTE-Zeile wie CONT
                }
            } elseif ($tag === 'CONT') {
                $out .= "\n" . $val;
            } elseif ($tag === 'CONC') {
                $out .= $val;
            }
        }
        if ($base === null) {
            return ltrim($out, "\n");
        }
        return $base . $out;
    }

    /** Text eines Inline-NOTE-Knotens (eigener Wert + CONT/CONC-Zeilen) */
    private function inlineText(array $nodes, int $id): string
    {
        $out = $nodes[$id]['val'];
        foreach ($nodes[$id]['kids'] as $k) {
            $t = $nodes[$k]['tag'];
            if ($t === 'CONT') {
                $out .= "\n" . $nodes[$k]['val'];
            } elseif ($t === 'CONC') {
                $out .= $nodes[$k]['val'];
            }
        }
        return $out;
    }

    /* ============================================================ Durchlauf 1: Sammeln */

    private function collect(array $nodes, int $rid): void
    {
        $node = $nodes[$rid];
        $tag  = $node['tag'];
        $xr   = $node['xref'];

        switch ($tag) {
            case 'HEAD':
                // VERS steht unter GEDC; valOf sucht rekursiv
                $this->version = $this->valOf($nodes, $rid, 'VERS') ?: 'unbekannt';
                return;

            case 'REPO':
                $this->repos[] = ['xref' => $xr, 'name' => $this->valOf($nodes, $rid, 'NAME')];
                return;

            case 'SOUR':
                $this->sources[] = [
                    'xref'   => $xr,
                    'title'  => $this->valOf($nodes, $rid, 'TITL') ?: $this->valOf($nodes, $rid, 'NAME'),
                    'author' => $this->valOf($nodes, $rid, 'AUTH'),
                    'publ'   => $this->valOf($nodes, $rid, 'PUBL'),
                    'call'   => $this->valOf($nodes, $rid, 'CALL') ?: $this->valOf($nodes, $rid, 'ABBR'),
                    'repoX'  => $this->xrefOf($nodes, $rid, 'REPO'),
                ];
                return;

            case 'NOTE':
                $this->notes[] = ['xref' => $xr, 'text' => $this->textOf($nodes, $rid)];
                return;

            case 'OBJE':
                $file = $this->valOf($nodes, $rid, 'FILE');
                [$dv, $dr] = $this->parseDate($this->valOf($nodes, $rid, 'DATE'));
                $this->medias[] = [
                    'xref' => $xr,
                    'title' => $this->valOf($nodes, $rid, 'TITL'),
                    'file'  => $file,
                    'form'  => $this->valOf($nodes, $rid, 'FORM'),
                    'date'  => $dv, 'raw' => $dr,
                    'personX' => null,
                ];
                return;

            case 'INDI':
                $this->persons[] = ['xref' => $xr, 'node' => $rid];
                return;

            case 'FAM':
                $this->fams[] = ['xref' => $xr, 'node' => $rid];
                return;

            default:
                $this->stats['skipped']++;   // SUBM, PLAC, TRLR, ...
                return;
        }
    }

    /* ============================================================ IDs */

    private function nextId(string $prefix): string
    {
        $table = self::TABLE_BY_PREFIX[$prefix];
        $st = $this->pdo->prepare("SELECT gramps_id FROM `$table` WHERE gramps_id = ?");
        do {
            $this->counters[$prefix]++;
            $id = $prefix . str_pad((string)$this->counters[$prefix], 4, '0', STR_PAD_LEFT);
            $st->execute([$id]);
            $exists = $st->fetch() !== false;
        } while ($exists);
        return $id;
    }

    /* ============================================================ Daten einfügen */

    private function loadPlaces(): void
    {
        foreach ($this->pdo->query('SELECT id, name FROM places')->fetchAll() as $p) {
            $this->placesByName[mb_strtolower(trim($p['name']))] = (int)$p['id'];
        }
    }

    /** Ort zu Namen holen oder anlegen */
    private function placeId(string $name): ?int
    {
        $name = trim($name);
        if ($name === '') {
            return null;
        }
        $key = mb_strtolower($name);
        if (isset($this->placesByName[$key])) {
            return $this->placesByName[$key];
        }
        $gid = $this->nextId('P');
        $st = $this->pdo->prepare(
            'INSERT INTO places (gramps_id, name, place_type) VALUES (?, ?, ?)'
        );
        $st->execute([$gid, $name, 'Ort']);
        $id = (int)$this->pdo->lastInsertId();
        $this->placesByName[$key] = $id;
        $this->stats['place']++;
        return $id;
    }

    private function insertRepositories(): void
    {
        $st = $this->pdo->prepare('INSERT INTO repositories (gramps_id, name) VALUES (?, ?)');
        foreach ($this->repos as $r) {
            if ($r['name'] === '') {
                continue;
            }
            $gid = $this->nextId('R');
            $st->execute([$gid, $r['name']]);
            $this->xref[$r['xref']] = ['t' => 'repository', 'id' => (int)$this->pdo->lastInsertId()];
            $this->stats['repository']++;
        }
    }

    private function insertSources(): void
    {
        $st = $this->pdo->prepare(
            'INSERT INTO sources (gramps_id, title, author, publication, repository_id, call_number)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        foreach ($this->sources as $s) {
            $repoId = null;
            if ($s['repoX'] !== '' && isset($this->xref[$s['repoX']])) {
                $repoId = $this->xref[$s['repoX']]['id'];
            }
            $gid = $this->nextId('S');
            $st->execute([$gid, $s['title'], $s['author'], $s['publ'], $repoId, $s['call']]);
            $this->xref[$s['xref']] = ['t' => 'source', 'id' => (int)$this->pdo->lastInsertId()];
            $this->stats['source']++;
        }
    }

    private function insertNotes(): void
    {
        $st = $this->pdo->prepare('INSERT INTO notes (gramps_id, text) VALUES (?, ?)');
        foreach ($this->notes as $n) {
            $gid = $this->nextId('N');
            $st->execute([$gid, $n['text']]);
            $this->xref[$n['xref']] = ['t' => 'note', 'id' => (int)$this->pdo->lastInsertId()];
            $this->stats['note']++;
        }
    }

    private function insertMedia(): void
    {
        $st = $this->pdo->prepare(
            'INSERT INTO media (gramps_id, title, description, file_name, mime_type, date_val, date_raw)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($this->medias as $m) {
            $gid = $this->nextId('O');
            $st->execute([
                $gid, $m['title'], null,
                $m['file'] !== '' ? basename(str_replace('\\', '/', $m['file'])) : null,
                $this->mimeFromForm($m['form']),
                $m['date'], $m['raw'],
            ]);
            $this->xref[$m['xref']] = ['t' => 'media', 'id' => (int)$this->pdo->lastInsertId()];
            $this->stats['media']++;
        }
    }

    private function mimeFromForm(string $form): ?string
    {
        $form = strtolower(trim($form));
        static $map = [
            'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
            'gif' => 'image/gif', 'pdf' => 'application/pdf', 'tif' => 'image/tiff',
            'tiff' => 'image/tiff', 'bmp' => 'image/bmp', 'webp' => 'image/webp',
        ];
        return $map[$form] ?? null;
    }

    /* ------------------------------------------------------------ Personen */

    private function insertPersons(): void
    {
        $stP = $this->pdo->prepare(
            'INSERT INTO people (gramps_id, given_name, surname, name_key, prefix, sex,
                birth_date, birth_date_raw, birth_place, death_date, death_date_raw, death_place, photo)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stN = $this->pdo->prepare(
            'INSERT INTO person_names (person_id, name_type, given_names, surname, prefix, suffix, is_primary)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stE = $this->pdo->prepare(
            'INSERT INTO events (gramps_id, event_type, description, date_val, date_raw, place_id)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stEP = $this->pdo->prepare('INSERT INTO event_participants (event_id, person_id, role) VALUES (?, ?, ?)');
        $stC = $this->pdo->prepare(
            'INSERT INTO citations (gramps_id, source_id, person_id, page, text, confidence, date_val, date_raw)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stPC = $this->pdo->prepare('INSERT INTO person_citations (person_id, citation_id) VALUES (?, ?)');
        $stNote = $this->pdo->prepare('INSERT INTO notes (gramps_id, text, person_id) VALUES (?, ?, ?)');

        foreach ($this->persons as $p) {
            try {
                $nodes = $this->nodes;
                $rid   = $p['node'];
                $gid   = $this->nextId('I');

                // ---- Namen ----
                $names = [];
                foreach ($nodes[$rid]['kids'] as $kid) {
                    if ($nodes[$kid]['tag'] !== 'NAME') {
                        continue;
                    }
                    $given = $this->valOf($nodes, $kid, 'GIVN');
                    $surn  = $this->valOf($nodes, $kid, 'SURN');
                    $val   = trim($nodes[$kid]['val']);
                    if ($given === '' && $surn === '' && $val !== '') {
                        // "Given /Surname/"
                        if (preg_match('/^(.*?)\s*\/([^\/]*)\/\s*(.*)$/', $val, $mm)) {
                            $given = trim($mm[1]);
                            $surn  = trim($mm[2]);
                        } else {
                            $given = $val;
                        }
                    }
                    $names[] = [
                        'type'   => $this->valOf($nodes, $kid, 'TYPE'),
                        'given'  => $given,
                        'surn'   => $surn,
                        'prefix' => $this->valOf($nodes, $kid, 'NPFX'),
                        'suffix' => $this->valOf($nodes, $kid, 'NSFX'),
                        'prim'   => in_array($this->valOf($nodes, $kid, 'PRIM'), ['1', 'Y', 'TRUE'], true)
                                 || in_array($this->valOf($nodes, $kid, '_PRIM'), ['1', 'Y', 'TRUE'], true),
                    ];
                }
                if ($names === []) {
                    $names[] = ['type' => '', 'given' => '', 'surn' => '', 'prefix' => '', 'suffix' => '', 'prim' => true];
                }
                $primary = $names[0];
                foreach ($names as $n) {
                    if ($n['prim']) {
                        $primary = $n;
                        break;
                    }
                }

                $sex = strtoupper($this->valOf($nodes, $rid, 'SEX'));
                $sex = in_array($sex, ['M', 'F'], true) ? $sex : 'U';

                $birt = $this->find($nodes, $rid, 'BIRT');
                $deat = $this->find($nodes, $rid, 'DEAT');
                $bd = $birt !== null ? $this->parseDate($this->valOf($nodes, $birt, 'DATE')) : [null, null];
                $dd = $deat !== null ? $this->parseDate($this->valOf($nodes, $deat, 'DATE')) : [null, null];

                $stP->execute([
                    $gid, $primary['given'], $primary['surn'],
                    function_exists('people_name_key') ? people_name_key($primary['given'], $primary['surn']) : mb_strtolower(trim($primary['given'] . ' ' . $primary['surn'])),
                    $primary['prefix'], $sex,
                    $bd[0], $bd[1], $birt !== null ? ($this->valOf($nodes, $birt, 'PLAC') ?: null) : null,
                    $dd[0], $dd[1], $deat !== null ? ($this->valOf($nodes, $deat, 'PLAC') ?: null) : null,
                    null,
                ]);
                $pid = (int)$this->pdo->lastInsertId();
                $this->xref[$p['xref']] = ['t' => 'person', 'id' => $pid];
                $this->stats['person']++;

                $first = true;
                foreach ($names as $n) {
                    $stN->execute([
                        $pid, $n['type'] ?: 'Birth Name', $n['given'], $n['surn'],
                        $n['prefix'], $n['suffix'], ($first || $n['prim']) ? 1 : 0,
                    ]);
                    $first = false;
                }

                // ---- Ereignisse (BIRT/DEAT ebenfalls als Ereignis;
                //      die flachen Spalten leitet evt_recalc_all ab) ----
                foreach ($nodes[$rid]['kids'] as $kid) {
                    $tag = $nodes[$kid]['tag'];
                    if (!isset(self::EVENT_CANON[$tag]) && $tag !== 'EVEN') {
                        continue;
                    }
                    if ($tag === 'MARR') {
                        continue; // Heirat haengt an der Familie
                    }
                    $type = $tag === 'EVEN' ? ($this->valOf($nodes, $kid, 'TYPE') ?: 'Ereignis')
                                            : self::EVENT_CANON[$tag];
                    [$dv, $dr] = $this->parseDate($this->valOf($nodes, $kid, 'DATE'));
                    $placeId = $this->placeId($this->valOf($nodes, $kid, 'PLAC'));
                    $egid = $this->nextId('E');
                    $stE->execute([$egid, $type, '', $dv, $dr, $placeId]);
                    $eid = (int)$this->pdo->lastInsertId();
                    $stEP->execute([$eid, $pid, '']);
                    $this->stats['event']++;
                }

                // ---- Quellenzitate (1 SOUR @x@ + PAGE/TEXT/QUAY/DATE) ----
                foreach ($nodes[$rid]['kids'] as $kid) {
                    if ($nodes[$kid]['tag'] !== 'SOUR' || $nodes[$kid]['xref'] === '') {
                        continue;
                    }
                    $srcX = $nodes[$kid]['xref'];
                    if (!isset($this->xref[$srcX]) || $this->xref[$srcX]['t'] !== 'source') {
                        continue;
                    }
                    $page = $this->valOf($nodes, $kid, 'PAGE');
                    $text = $this->textOf($nodes, $kid);
                    $quay = $this->valOf($nodes, $kid, 'QUAY');
                    [$dv, $dr] = $this->parseDate($this->valOf($nodes, $kid, 'DATE'));
                    $cgid = $this->nextId('C');
                    $stC->execute([
                        $cgid, $this->xref[$srcX]['id'], $pid, $page, $text !== '' ? $text : null,
                        $quay !== '' ? (int)$quay : null, $dv, $dr,
                    ]);
                    $stPC->execute([$pid, (int)$this->pdo->lastInsertId()]);
                    $this->stats['citation']++;
                }

                // ---- Verknuepfungen, die auf andere Datensaetze warten ----
                foreach ($nodes[$rid]['kids'] as $kid) {
                    $tag = $nodes[$kid]['tag'];
                    if ($tag === 'FAMC' && $nodes[$kid]['xref'] !== '') {
                        $this->pendingFamc[$nodes[$kid]['xref']][] = ['person' => $pid];
                    } elseif ($tag === 'NOTE' && $nodes[$kid]['xref'] !== '') {
                        $this->pendingNoteLinks[] = ['noteX' => $nodes[$kid]['xref'], 'type' => 'person', 'id' => $pid];
                    } elseif ($tag === 'NOTE' && trim($nodes[$kid]['val']) !== '') {
                        // Inline-Notiz (kein @xref@): direkt als Notizanlage anlegen
                        $stNote->execute([$this->nextId('N'), $this->inlineText($nodes, $kid), $pid]);
                        $this->stats['note']++;
                    } elseif ($tag === 'ASSN' && $nodes[$kid]['xref'] !== '') {
                        $this->pendingAssn[] = [
                            'person' => $pid, 'otherX' => $nodes[$kid]['xref'],
                            'type' => $this->valOf($nodes, $kid, 'TYPE'),
                        ];
                    } elseif ($tag === 'ATTR') {
                        $this->pendingAttrs[] = [
                            'type' => 'person', 'id' => $pid,
                            'attr' => trim($nodes[$kid]['val']) ?: 'Beschreibung',
                            'value' => $this->valOf($nodes, $kid, 'VALUE'),
                        ];
                    } elseif ($tag === 'OBJE' && $nodes[$kid]['xref'] !== '') {
                        $this->pendingMediaPerson[$nodes[$kid]['xref']] = $pid;
                    }
                }
            } catch (Throwable $t) {
                $this->addError('INDI ' . $p['xref'] . ': ' . $t->getMessage());
            }
        }
    }

    /* ------------------------------------------------------------ Familien */

    private function insertFamilies(): void
    {
        $stF = $this->pdo->prepare(
            'INSERT INTO families (gramps_id, husband_id, wife_id, rel_type,
                marriage_date, marriage_date_raw, marriage_place)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stCh = $this->pdo->prepare(
            'INSERT IGNORE INTO family_children (family_id, child_id) VALUES (?, ?)'
        );
        $stNoteF = $this->pdo->prepare('INSERT INTO notes (gramps_id, text) VALUES (?, ?)');
        $stNlF   = $this->pdo->prepare('INSERT INTO note_links (note_id, ref_type, ref_id) VALUES (?, ?, ?)');
        $stE2    = $this->pdo->prepare(
            'INSERT INTO events (gramps_id, event_type, description, date_val, date_raw, place_id)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stEF    = $this->pdo->prepare('INSERT IGNORE INTO event_families (event_id, family_id) VALUES (?, ?)');

        foreach ($this->fams as $f) {
            try {
                $nodes = $this->nodes;
                $rid   = $f['node'];
                $gid   = $this->nextId('F');

                $husbX = $this->xrefOf($nodes, $rid, 'HUSB');
                $wifeX = $this->xrefOf($nodes, $rid, 'WIFE');
                $husb  = $husbX !== '' && isset($this->xref[$husbX]) ? $this->xref[$husbX]['id'] : null;
                $wife  = $wifeX !== '' && isset($this->xref[$wifeX]) ? $this->xref[$wifeX]['id'] : null;

                $marr = $this->find($nodes, $rid, 'MARR');
                $md = $marr !== null ? $this->parseDate($this->valOf($nodes, $marr, 'DATE')) : [null, null];

                $stF->execute([
                    $gid, $husb, $wife, '',
                    $md[0], $md[1],
                    $marr !== null ? ($this->valOf($nodes, $marr, 'PLAC') ?: null) : null,
                ]);
                $fid = (int)$this->pdo->lastInsertId();
                $this->xref[$f['xref']] = ['t' => 'family', 'id' => $fid];
                $this->stats['family']++;

                // Heirat als Ereignis an der Familie (Gramps-Modell); die
                // flachen marriage_*-Spalten leitet evt_recalc_all() ab.
                if ($marr !== null) {
                    $stE2->execute([
                        $this->nextId('E'), 'Marriage', '', $md[0], $md[1],
                        $this->placeId($this->valOf($nodes, $marr, 'PLAC')),
                    ]);
                    $stEF->execute([(int)$this->pdo->lastInsertId(), $fid]);
                    $this->stats['event']++;
                }

                // Kinder aus CHIL/CHIN
                foreach (['CHIL', 'CHIN'] as $ctag) {
                    foreach ($nodes[$rid]['kids'] as $kid) {
                        if ($nodes[$kid]['tag'] !== $ctag || $nodes[$kid]['xref'] === '') {
                            continue;
                        }
                        if (isset($this->xref[$nodes[$kid]['xref']])) {
                            $stCh->execute([$fid, $this->xref[$nodes[$kid]['xref']]['id']]);
                        }
                    }
                }

                // Notizen / Attribute der Familie
                foreach ($nodes[$rid]['kids'] as $kid) {
                    $tag = $nodes[$kid]['tag'];
                    if ($tag === 'NOTE' && $nodes[$kid]['xref'] !== '') {
                        $this->pendingNoteLinks[] = ['noteX' => $nodes[$kid]['xref'], 'type' => 'family', 'id' => $fid];
                    } elseif ($tag === 'NOTE' && trim($nodes[$kid]['val']) !== '') {
                        // Inline-Notiz (kein @xref@): anlegen und mit der Familie verknuepfen
                        $ngid = $this->nextId('N');
                        $stNoteF->execute([$ngid, $this->inlineText($nodes, $kid)]);
                        $stNlF->execute([(int)$this->pdo->lastInsertId(), 'family', $fid]);
                        $this->stats['note']++;
                    } elseif ($tag === 'ATTR') {
                        $this->pendingAttrs[] = [
                            'type' => 'family', 'id' => $fid,
                            'attr' => trim($nodes[$kid]['val']) ?: 'Beschreibung',
                            'value' => $this->valOf($nodes, $kid, 'VALUE'),
                        ];
                    }
                }
            } catch (Throwable $t) {
                $this->addError('FAM ' . $f['xref'] . ': ' . $t->getMessage());
            }
        }
    }

    /* ------------------------------------------------------------ Verknuepfungen */

    private array $pendingFamc = [];       // famX => [['person'=>id], ...]
    private array $pendingNoteLinks = [];  // [['noteX','type','id'], ...]
    private array $pendingAssn = [];       // [['person','otherX','type'], ...]
    private array $pendingAttrs = [];      // [['type','id','attr','value'], ...]
    private array $pendingMediaPerson = [];// mediaX => person id

    private function resolveLinks(): void
    {
        // FAMC: Kind einer Familie
        $stCh = $this->pdo->prepare('INSERT IGNORE INTO family_children (family_id, child_id) VALUES (?, ?)');
        foreach ($this->pendingFamc as $famX => $rows) {
            if (!isset($this->xref[$famX])) {
                continue;
            }
            foreach ($rows as $r) {
                $stCh->execute([$this->xref[$famX]['id'], $r['person']]);
            }
        }

        // Notiz-Verknuepfungen
        $stNl = $this->pdo->prepare(
            'INSERT IGNORE INTO note_links (note_id, ref_type, ref_id) VALUES (?, ?, ?)'
        );
        foreach ($this->pendingNoteLinks as $l) {
            if (isset($this->xref[$l['noteX']]) && $this->xref[$l['noteX']]['t'] === 'note') {
                $stNl->execute([$this->xref[$l['noteX']]['id'], $l['type'], $l['id']]);
            }
        }

        // Personen-Assoziationen
        $stA = $this->pdo->prepare(
            'INSERT IGNORE INTO person_associations (person_id, other_id, assoc_type) VALUES (?, ?, ?)'
        );
        foreach ($this->pendingAssn as $a) {
            if (isset($this->xref[$a['otherX']]) && $this->xref[$a['otherX']]['t'] === 'person') {
                $stA->execute([$a['person'], $this->xref[$a['otherX']]['id'], $a['type']]);
            }
        }

        // Attribute
        $stAt = $this->pdo->prepare(
            'INSERT INTO attributes (ref_type, ref_id, attr_type, attr_value) VALUES (?, ?, ?, ?)'
        );
        foreach ($this->pendingAttrs as $a) {
            $stAt->execute([$a['type'], $a['id'], $a['attr'], $a['value'] ?: null]);
        }

        // Medien -> Person (+ Foto)
        $stM = $this->pdo->prepare('UPDATE media SET person_id = ? WHERE id = ?');
        $stPhoto = $this->pdo->prepare('UPDATE people SET photo = ? WHERE id = ? AND photo IS NULL');
        foreach ($this->pendingMediaPerson as $mediaX => $pid) {
            if (!isset($this->xref[$mediaX])) {
                continue;
            }
            $stM->execute([$pid, $this->xref[$mediaX]['id']]);
            $st = $this->pdo->prepare('SELECT file_name FROM media WHERE id = ?');
            $st->execute([$this->xref[$mediaX]['id']]);
            $file = $st->fetchColumn();
            if ($file) {
                $stPhoto->execute([$file, $pid]);
            }
        }
    }

    /* ============================================================ Datum */

    /**
     * GEDCOM-Datum -> [ISO-Datum|null, Rohtext|null].
     * Versteht "10 JAN 1836", ABT/BEF/AFT, Bereiche und Freitext.
     */
    private function parseDate(string $t): array
    {
        $t = trim($t);
        if ($t === '') {
            return [null, null];
        }
        $up = strtoupper($t);

        $months = implode('|', array_keys(self::MONTHS));
        // Exaktes Datum: "10 JAN 1836"
        if (preg_match('/^(\d{1,2})\s+(' . $months . ')\s+(\d{1,4})$/u', $up, $m)) {
            $y = str_pad($m[3], 4, '0', STR_PAD_LEFT);
            return [sprintf('%04d-%02d-%02d', $y, self::MONTHS[$m[2]], (int)$m[1]), null];
        }
        // Qualifizierer
        if (preg_match('/^(ABT|EST|CAL|INT|BEF|AFT)\s+(.+)$/u', $up, $m)) {
            $pre = ['ABT' => 'ca. ', 'EST' => 'ca. ', 'CAL' => 'ca. ', 'INT' => 'ca. ',
                    'BEF' => 'vor ', 'AFT' => 'nach '][$m[1]];
            $rest = trim($m[2]);
            if (preg_match('/^(\d{1,2})\s+(' . $months . ')\s+(\d{1,4})$/u', $rest, $m2)) {
                $y = str_pad($m2[3], 4, '0', STR_PAD_LEFT);
                return [sprintf('%04d-%02d-%02d', $y, self::MONTHS[$m2[2]], (int)$m2[1]), $pre . $rest];
            }
            return [null, $pre . $rest];
        }
        // Bereiche / Phrasen / reines Jahr: nur Rohtext
        return [null, $t];
    }

    /* ============================================================ Sonstiges */

    private function wipeData(): void
    {
        $tables = [
            'person_names', 'place_alt_names', 'attributes', 'urls', 'tag_links',
            'person_citations', 'event_citations', 'note_links', 'person_associations',
            'family_children', 'event_participants', 'event_families', 'families', 'people',
            'events', 'places', 'citations', 'sources', 'repositories', 'notes',
            'media', 'tags', 'changes',
        ];
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($tables as $t) {
            $this->pdo->exec("TRUNCATE TABLE `$t`");
        }
        try {
            $this->pdo->exec('TRUNCATE TABLE `sync_handles`');
        } catch (Throwable $e) {
            // Tabelle fehlt in sehr alten Installationen
        }
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        $this->logStep('Vorhandene Daten wurden geloescht.');
    }

    private function addError(string $msg): void
    {
        if (count($this->stats['errors']) < 50) {
            $this->stats['errors'][] = $msg;
        }
    }

    private function logStep(string $msg): void
    {
        $this->logRef[] = $msg;
    }
}