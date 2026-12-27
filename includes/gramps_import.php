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
 * Laeuft einmal durch die Datei und ruft fuer jedes Objekt
 * $callback($elementName, $objArray) auf.
 */
function gramps_stream(string $xmlPath, array $sections, callable $callback): void
{
    // $sections: Sektionsname (z. B. "people") => Objekt-Element (z. B. "person")
    $reader = new XMLReader();
    if (!$reader->open($xmlPath)) {
        throw new RuntimeException('Die XML-Datei konnte nicht geoeffnet werden: ' . $xmlPath);
    }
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
                    $callback($element, xml_element($reader));
                }
            }
        }
    } finally {
        $reader->close();
    }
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
    private array $mediaMap = [];     // alter Dateiname => neuer gespeicherter Name
    private array $parentinLinks = []; // [family_id, person_id] aus <parentin>-Elementen

    public function __construct(PDO $pdo, bool $replace, array &$log)
    {
        $this->pdo     = $pdo;
        $this->replace = $replace;
        $this->log     =& $log;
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
     * Wird von der WebSync-API benutzt: Ein Sync enthaelt nur die geaenderten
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
                $this->map['_' . $r['gramps_id']] = ['type' => $refType, 'id' => (int)$r['id']];
            }
        }
        // Zusaetzlich: beim letzten Sync gesehene Handles (von Gramps selbst
        // vergebene Handles wie "O1abc..." statt "_" + gramps_id).
        try {
            $st = $this->pdo->query('SELECT handle, gramps_id, ref_type FROM sync_handles');
            foreach ($st->fetchAll() as $r) {
                $refType = (string)$r['ref_type'];
                if (!isset($refTables[$refType])) {
                    continue; // unbekannter Typ — ignorieren
                }
                $q = $this->pdo->prepare('SELECT id FROM `' . $refTables[$refType] . '` WHERE gramps_id = ?');
                $q->execute([$r['gramps_id']]);
                $id = $q->fetchColumn();
                if ($id !== false) {
                    $this->map[$r['handle']] = ['type' => $refType, 'id' => (int)$id];
                }
            }
        } catch (Throwable) {
            // Tabelle sync_handles fehlt (alte Installation) — ignorieren
        }
    }

    public function run(string $file, bool $wipe, bool $ensureSchema = true): array
    {
        if ($ensureSchema) {
            $this->logStep('Pruefe Datenbankschema ...');
            $this->ensureSchema();
        }

        if ($wipe) {
            $this->wipeData();
        }

        $this->logStep('Bereite Quelldatei vor ...');
        [$xmlPath, $this->mediaMap, $tmpFiles] = $this->prepareSource($file);

        $this->logStep('Durchlauf 1: Objekte anlegen ...');
        gramps_stream($xmlPath, self::SECTIONS, fn(string $el, array $obj) => $this->pass1($el, $obj));

        $this->logStep('Durchlauf 2: Verknuepfungen aufloesen ...');
        gramps_stream($xmlPath, self::SECTIONS, fn(string $el, array $obj) => $this->pass2($el, $obj));

        $this->logStep('Nacharbeit: Geburts-/Todesdaten ableiten ...');
        $this->postProcess();

        foreach ($tmpFiles as $f) {
            @unlink($f);
        }

        return $this->stats;
    }

    /* ---------------------------------------------------- Vorbereitung */

    /**
     * Liefert [Pfad zur XML-Datei, Medien-Map, temporäre Dateien].
     * .gpkg (ZIP) wird entpackt, gzip wird entpackt, sonst unveraendert.
     */
    private function prepareSource(string $file): array
    {
        $head  = (string)file_get_contents($file, false, null, 0, 4);
        $tmp   = [];

        if (str_starts_with($head, "PK\x03\x04")) {
            // Gramps XML Package (.gpkg = ZIP mit Daten + Medien)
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
            $xmlPath = tempnam(sys_get_temp_dir(), 'gramps') . '.xml';
            file_put_contents($xmlPath, $data);
            $tmp[] = $xmlPath;

            // Medien entpacken
            $mediaDir = __DIR__ . '/../assets/media';
            if (!is_dir($mediaDir)) {
                @mkdir($mediaDir, 0775, true);
            }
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
                $store = $base;
                $n     = 1;
                while (file_exists($mediaDir . '/' . $store)) {
                    $info = pathinfo($base);
                    $store = ($info['filename'] ?? 'media') . '_' . $n . ($info['extension'] ? '.' . $info['extension'] : '');
                    $n++;
                }
                if (file_put_contents($mediaDir . '/' . $store, $content) !== false) {
                    $this->mediaMap[basename(str_replace('\\', '/', $name))] = $store;
                    $count++;
                }
            }
            $zip->close();
            $this->logStep(sprintf('.gpkg entpackt: %d Mediendatei(en) nach assets/media.', $count));
            return [$xmlPath, $this->mediaMap, $tmp];
        }

        if (str_starts_with($head, "\x1f\x8b")) {
            // gzip-komprimiertes .gramps entpacken
            $in  = gzopen($file, 'rb');
            if ($in === false) {
                throw new RuntimeException('Die gzip-Datei konnte nicht geoeffnet werden.');
            }
            $xmlPath = tempnam(sys_get_temp_dir(), 'gramps') . '.xml';
            $tmp[]   = $xmlPath;
            $out = fopen($xmlPath, 'wb');
            while (!gzeof($in)) {
                fwrite($out, gzread($in, 65536));
            }
            fclose($out);
            gzclose($in);
            return [$xmlPath, $this->mediaMap, $tmp];
        }

        return [$file, $this->mediaMap, $tmp];
    }

    private function sanitizeFileName(string $name): string
    {
        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $name);
        return substr((string)$name, 0, 200);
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
        ];
        foreach ($ddl as $sql) {
            $this->pdo->exec($sql);
        }

        // Spalten ergaenzen, die eine alte Installation nicht hat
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
    }

    private function ensureColumn(string $table, string $column, string $definition): void
    {
        $st = $this->pdo->prepare(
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
        $st = $this->pdo->prepare(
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
        $st = $this->pdo->prepare(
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
            'person_names', 'place_alt_names', 'attributes', 'urls', 'tag_links',
            'person_citations', 'event_citations', 'note_links', 'person_associations',
            'family_children', 'event_participants', 'families', 'people',
            'events', 'places', 'citations', 'sources', 'repositories', 'notes',
            'media', 'tags', 'blog_posts', 'changes',
        ];
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($tables as $t) {
            $this->pdo->exec("TRUNCATE TABLE `$t`");
        }
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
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
        $table = self::TABLES[$element];
        $st = $this->pdo->prepare("SELECT id FROM `$table` WHERE gramps_id = ?");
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
            $st = $this->pdo->prepare("DELETE FROM `$t` WHERE ref_type = ? AND ref_id = ?");
            $st->execute([$refType, $id]);
        }
        $this->pdo->prepare("DELETE FROM `$table` WHERE id = ?")->execute([$id]);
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
        $prefix  = $primary !== null ? x_text(x_first($primary, 'prefix'))  : '';

        $st = $this->pdo->prepare(
            'INSERT INTO people (gramps_id, given_name, surname, prefix, sex, updated_at)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $st->execute([$gid, $given, $surname, $prefix, $gender, $this->ts(x_attr($obj, 'change'))]);
        $id = (int)$this->pdo->lastInsertId();
        $this->map[x_attr($obj, 'handle')] = ['type' => 'person', 'id' => $id];
        $this->stats['person']++;

        // Alle Namen speichern (erster = Hauptname)
        $stN = $this->pdo->prepare(
            'INSERT INTO person_names
                (person_id, name_type, given_names, surname, prefix, suffix, family_nick, patronymic, title, is_primary)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($names as $i => $name) {
            $stN->execute([
                $id,
                x_attr($name, 'type'),
                x_text(x_first($name, 'first')),
                x_text(x_first($name, 'surname')),
                x_text(x_first($name, 'prefix')),
                x_text(x_first($name, 'suffix')),
                x_text(x_first($name, 'famnick')),
                x_text(x_first($name, 'patronymic')),
                x_text(x_first($name, 'title')),
                $i === 0 ? 1 : 0,
            ]);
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

        $st = $this->pdo->prepare(
            'INSERT INTO families (gramps_id, rel_type, marriage_date, marriage_date_raw, updated_at)
             VALUES (?, ?, ?, ?, ?)'
        );
        $st->execute([
            $gid, $relType,
            $relDate !== '' ? self::parseDate($relDate) : null,
            $relDate !== '' ? $relDate : null,
            $this->ts(x_attr($obj, 'change')),
        ]);
        $id = (int)$this->pdo->lastInsertId();
        $this->map[x_attr($obj, 'handle')] = ['type' => 'family', 'id' => $id];
        $this->stats['family']++;
    }

    private function insertEvent(array $obj): void
    {
        $gid = x_attr($obj, 'id');
        if ($gid === '' || !$this->claimSlot('event', $gid, x_attr($obj, 'handle'))) {
            return;
        }
        [$date, $raw] = $this->extractDate($obj);
        $st = $this->pdo->prepare(
            'INSERT INTO events (gramps_id, event_type, description, date_val, date_raw, updated_at)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $st->execute([
            $gid,
            x_text(x_first($obj, 'type')),
            x_text(x_first($obj, 'description')),
            $date, $raw !== '' ? $raw : null,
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
        $ptype = x_attr($obj, 'type');
        if ($ptype === '') {
            $ptype = 'Ort';
        }
        $coord = x_first($obj, 'coord');
        $lat   = $coord !== null && x_attr($coord, 'lat') !== '' ? (float)x_attr($coord, 'lat') : null;
        $lng   = $coord !== null && x_attr($coord, 'long') !== '' ? (float)x_attr($coord, 'long') : null;

        $st = $this->pdo->prepare(
            'INSERT INTO places (gramps_id, name, place_type, latitude, longitude, updated_at)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $st->execute([$gid, $name, $ptype, $lat, $lng, $this->ts(x_attr($obj, 'change'))]);
        $id = (int)$this->pdo->lastInsertId();
        $this->map[x_attr($obj, 'handle')] = ['type' => 'place', 'id' => $id];
        $this->stats['place']++;

        // Additional Names (ab dem zweiten pname)
        $pnames = x_all($obj, 'pname');
        $stA = $this->pdo->prepare(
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
        [$date, $raw] = $this->extractDate($obj);
        $conf = trim(x_text(x_first($obj, 'confidence')));
        $st = $this->pdo->prepare(
            'INSERT INTO citations (gramps_id, page, confidence, date_val, date_raw, updated_at)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $st->execute([
            $gid,
            trim(x_text(x_first($obj, 'page'))),
            $conf !== '' && ctype_digit($conf) ? (int)$conf : null,
            $date, $raw !== '' ? $raw : null,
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
        $st = $this->pdo->prepare(
            'INSERT INTO sources (gramps_id, title, author, publication, updated_at)
             VALUES (?, ?, ?, ?, ?)'
        );
        $st->execute([
            $gid,
            x_text(x_first($obj, 'stitle')),
            x_text(x_first($obj, 'sauthor')),
            x_text(x_first($obj, 'spubinfo')),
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
        $st = $this->pdo->prepare(
            'INSERT INTO repositories (gramps_id, name, repo_type, updated_at) VALUES (?, ?, ?, ?)'
        );
        $st->execute([
            $gid,
            x_text(x_first($obj, 'rname')),
            x_text(x_first($obj, 'type')) !== '' ? x_text(x_first($obj, 'type')) : 'Archiv',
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
        $text = x_text(x_first($obj, 'text'));
        $st = $this->pdo->prepare(
            'INSERT INTO notes (gramps_id, note_type, text, updated_at) VALUES (?, ?, ?, ?)'
        );
        $st->execute([$gid, x_attr($obj, 'type'), $text, $this->ts(x_attr($obj, 'change'))]);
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
        $fileName = $base !== '' && isset($this->mediaMap[$base]) ? $this->mediaMap[$base] : ($base !== '' ? $base : null);
        $desc     = $file !== null ? trim(x_attr($file, 'description')) : '';
        $title    = $desc !== '' ? $desc : ($base !== '' ? $base : $gid);
        [$date, $raw] = $this->extractDate($obj);

        $st = $this->pdo->prepare(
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
        $gid = x_attr($obj, 'id');
        if ($gid === '' || !$this->claimSlot('tag', $gid, x_attr($obj, 'handle'))) {
            return;
        }
        $name  = x_text(x_first($obj, 'name'));
        $color = x_attr($obj, 'color');
        if ($color === '') {
            $c = x_first($obj, 'color');
            $color = $c !== null ? x_text($c) : '';
        }
        if ($name === '') {
            $name = $gid;
        }
        $st = $this->pdo->prepare('INSERT INTO tags (gramps_id, name, color) VALUES (?, ?, ?)');
        $st->execute([$gid, $name, $color]);
        $this->map[x_attr($obj, 'handle')] = ['type' => 'tag', 'id' => (int)$this->pdo->lastInsertId()];
        $this->stats['tag']++;
    }

    /* ---------------------------------------------------- Durchlauf 2: Verknuepfungen */

    private function pass2(string $element, array $obj): void
    {
        try {
            $handle = x_attr($obj, 'handle');
            if (!isset($this->map[$handle])) {
                return;
            }
            [$refType, $id] = [$this->map[$handle]['type'], $this->map[$handle]['id']];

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
                    // note, repository, object, tag: nur Notizen/Attribute/URLs
                    $this->linkNotes($refType, $id, $obj);
                    $this->linkUrls($refType, $id, $obj);
                    break;
            }
        } catch (Throwable $t) {
            $this->stats['errors'][] = sprintf('Verknuepfung %s: %s', x_attr($obj, 'id'), $t->getMessage());
        }
    }

    private function resolve(string $handle): ?int
    {
        return $this->map[$handle]['id'] ?? null;
    }

    private function pass2Person(string $refType, int $id, array $obj): void
    {
        // Ereignisbeteiligungen
        $st = $this->pdo->prepare('INSERT IGNORE INTO event_participants (event_id, person_id, role) VALUES (?, ?, ?)');
        // Zitate in Attributen von Ereignisverweisen (Belege fuer Birth/Death etc.)
        $stZ2 = $this->pdo->prepare('INSERT IGNORE INTO person_citations (person_id, citation_id) VALUES (?, ?)');
        foreach (x_all($obj, 'eventref') as $ref) {
            $h = x_attr($ref, 'hlink');
            if (isset($this->map[$h]) && $this->map[$h]['type'] === 'event') {
                $st->execute([$this->map[$h]['id'], $id, x_attr($ref, 'role')]);
            }
            foreach (x_all($ref, 'attribute') as $attr) {
                foreach (x_all($attr, 'citationref') as $cr) {
                    $cid = $this->resolve(x_attr($cr, 'hlink'));
                    if ($cid !== null) {
                        $stZ2->execute([$id, $cid]);
                    }
                }
            }
        }
        // Familie, in der die Person ein KIND ist ("childof"). Die
        // offizielle Kinderliste steht zusaetzlich im families-Element
        // (<childref>) und wird in pass2Family beruecksichtigt; INSERT
        // IGNORE verhindert Dopplungen.
        $stC = $this->pdo->prepare('INSERT IGNORE INTO family_children (family_id, child_id) VALUES (?, ?)');
        foreach (x_all($obj, 'childof') as $ref) {
            $fid = $this->resolve(x_attr($ref, 'hlink'));
            if ($fid !== null) {
                $stC->execute([$fid, $id]);
            }
        }
        // "parentin" heisst NICHT "Kind dieser Familie", sondern verweist auf
        // die Familie, in der die Person ein Elternteil ist (z. B. Charles
        // und Caroline mit parentin auf ihre gemeinsame Familie F0001).
        // Frueher wurde das falsch als Kind-Verknuepfung interpretiert,
        // wodurch Eltern Kinder ihrer eigenen Familie wurden. Wir sammeln
        // die Paare und fuellen in der Nacharbeit nur fehlende Elternangaben.
        foreach (x_all($obj, 'parentin') as $ref) {
            $fid = $this->resolve(x_attr($ref, 'hlink'));
            if ($fid !== null) {
                $this->parentinLinks[] = [$fid, $id];
            }
        }
        // Assoziationen (Zeugen etc.)
        $stA = $this->pdo->prepare('INSERT IGNORE INTO person_associations (person_id, other_id, assoc_type) VALUES (?, ?, ?)');
        foreach (x_all($obj, 'assoc') as $ref) {
            $oid = $this->resolve(x_attr($ref, 'hlink'));
            if ($oid !== null) {
                $stA->execute([$id, $oid, x_attr($ref, 'type')]);
            }
        }
        // Zitate
        $stZ = $this->pdo->prepare('INSERT IGNORE INTO person_citations (person_id, citation_id) VALUES (?, ?)');
        foreach (x_all($obj, 'citationref') as $ref) {
            $cid = $this->resolve(x_attr($ref, 'hlink'));
            if ($cid !== null) {
                $stZ->execute([$id, $cid]);
            }
        }
        // Medien der Person (Galerie)
        $stM = $this->pdo->prepare('UPDATE media SET person_id = ? WHERE id = ? AND person_id IS NULL');
        foreach (x_all($obj, 'objref') as $ref) {
            $mid = $this->resolve(x_attr($ref, 'hlink'));
            if ($mid !== null) {
                $stM->execute([$id, $mid]);
            }
        }
        $this->linkNotes($refType, $id, $obj);
        $this->linkAttributes($refType, $id, $obj, ['attribute']);
        $this->linkUrls($refType, $id, $obj);
    }

    private function pass2Family(string $refType, int $id, array $obj): void
    {
        $st = $this->pdo->prepare('UPDATE families SET husband_id = ? WHERE id = ? AND husband_id IS NULL');
        $f = x_first($obj, 'father');
        if ($f !== null) {
            $hid = $this->resolve(x_attr($f, 'hlink'));
            if ($hid !== null) {
                $st->execute([$hid, $id]);
            }
        }
        $stW = $this->pdo->prepare('UPDATE families SET wife_id = ? WHERE id = ? AND wife_id IS NULL');
        $m = x_first($obj, 'mother');
        if ($m !== null) {
            $wid = $this->resolve(x_attr($m, 'hlink'));
            if ($wid !== null) {
                $stW->execute([$wid, $id]);
            }
        }
        $stC = $this->pdo->prepare('INSERT IGNORE INTO family_children (family_id, child_id) VALUES (?, ?)');
        foreach (x_all($obj, 'childref') as $ref) {
            $cid = $this->resolve(x_attr($ref, 'hlink'));
            if ($cid !== null) {
                $stC->execute([$id, $cid]);
            }
        }
        // Familienereignisse (Heirat etc.): das eventref verweist auf ein
        // Ereignis, nicht auf eine Person. Die Ehe-Daten stehen bereits in
        // families (rel_type, marriage_date); eine Personenbeteiligung gibt
        // es fuer Familienereignisse nicht, daher hier uebersprungen.
        $this->linkNotes($refType, $id, $obj);
        $this->linkAttributes($refType, $id, $obj, ['attribute']);
        $this->linkUrls($refType, $id, $obj);
    }

    private function pass2Event(string $refType, int $id, array $obj): void
    {
        $st = $this->pdo->prepare('UPDATE events SET place_id = ? WHERE id = ? AND place_id IS NULL');
        $p = x_first($obj, 'place');
        if ($p !== null) {
            $pid = $this->resolve(x_attr($p, 'hlink'));
            if ($pid !== null) {
                $st->execute([$pid, $id]);
            }
        }
        $stZ = $this->pdo->prepare('INSERT IGNORE INTO event_citations (event_id, citation_id) VALUES (?, ?)');
        foreach (x_all($obj, 'citationref') as $ref) {
            $cid = $this->resolve(x_attr($ref, 'hlink'));
            if ($cid !== null) {
                $stZ->execute([$id, $cid]);
            }
        }
        $this->linkNotes($refType, $id, $obj);
        $this->linkAttributes($refType, $id, $obj, ['attribute']);
        $this->linkUrls($refType, $id, $obj);
    }

    private function pass2Place(string $refType, int $id, array $obj): void
    {
        // Enclosure (umreitender Ort) – erster Eintrag wins
        $st = $this->pdo->prepare('UPDATE places SET parent_id = ? WHERE id = ? AND parent_id IS NULL');
        foreach (x_all($obj, 'placeref') as $ref) {
            $pid = $this->resolve(x_attr($ref, 'hlink'));
            if ($pid !== null) {
                $st->execute([$pid, $id]);
            }
        }
        $this->linkNotes($refType, $id, $obj);
        $this->linkUrls($refType, $id, $obj);
    }

    private function pass2Citation(string $refType, int $id, array $obj): void
    {
        $st = $this->pdo->prepare('UPDATE citations SET source_id = ? WHERE id = ? AND source_id IS NULL');
        foreach (x_all($obj, 'sourceref') as $ref) {
            $sid = $this->resolve(x_attr($ref, 'hlink'));
            if ($sid !== null) {
                $st->execute([$sid, $id]);
            }
        }
        $stM = $this->pdo->prepare('UPDATE citations SET media_id = ? WHERE id = ? AND media_id IS NULL');
        foreach (x_all($obj, 'objref') as $ref) {
            $mid = $this->resolve(x_attr($ref, 'hlink'));
            if ($mid !== null) {
                $stM->execute([$mid, $id]);
            }
        }
        $this->linkNotes($refType, $id, $obj);
    }

    private function pass2Source(string $refType, int $id, array $obj): void
    {
        $st = $this->pdo->prepare('UPDATE sources SET repository_id = ?, call_number = ?, medium = ? WHERE id = ?');
        foreach (x_all($obj, 'reporef') as $ref) {
            $rid = $this->resolve(x_attr($ref, 'hlink'));
            if ($rid !== null) {
                $st->execute([
                    $rid,
                    x_attr($ref, 'callno'),
                    x_attr($ref, 'medium'),
                    $id,
                ]);
            }
        }
        $this->linkNotes($refType, $id, $obj);
        $this->linkAttributes($refType, $id, $obj, ['srcattribute', 'attribute']);
    }

    /* ---------------------------------------------------- generische Verknuepfungen */

    private function linkTags(string $refType, int $id, array $obj): void
    {
        $st = $this->pdo->prepare('INSERT IGNORE INTO tag_links (tag_id, ref_type, ref_id) VALUES (?, ?, ?)');
        foreach (x_all($obj, 'tagref') as $ref) {
            $tid = $this->resolve(x_attr($ref, 'hlink'));
            if ($tid !== null) {
                $st->execute([$tid, $refType, $id]);
            }
        }
    }

    private function linkNotes(string $refType, int $id, array $obj): void
    {
        $st = $this->pdo->prepare('INSERT IGNORE INTO note_links (note_id, ref_type, ref_id) VALUES (?, ?, ?)');
        $stU = $this->pdo->prepare('UPDATE notes SET person_id = ? WHERE id = ? AND person_id IS NULL');
        foreach (x_all($obj, 'noteref') as $ref) {
            $nid = $this->resolve(x_attr($ref, 'hlink'));
            if ($nid === null) {
                continue;
            }
            $st->execute([$nid, $refType, $id]);
            if ($refType === 'person') {
                $stU->execute([$id, $nid]);   // Zusaetzlich die Spalte notes.person_id pflegen
            }
        }
    }

    private function linkAttributes(string $refType, int $id, array $obj, array $tags): void
    {
        $st = $this->pdo->prepare('INSERT INTO attributes (ref_type, ref_id, attr_type, attr_value) VALUES (?, ?, ?, ?)');
        foreach ($tags as $tag) {
            foreach (x_all($obj, $tag) as $attr) {
                $st->execute([$refType, $id, x_attr($attr, 'type'), (string)$attr['text'] !== '' ? $attr['text'] : x_attr($attr, 'value')]);
            }
        }
    }

    private function linkUrls(string $refType, int $id, array $obj): void
    {
        $st = $this->pdo->prepare('INSERT INTO urls (ref_type, ref_id, href, link_type, description) VALUES (?, ?, ?, ?, ?)');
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
     * Extrahiert aus dateval/datespan eines Knotens [Datum oder null, Originaltext].
     */
    private function extractDate(array $node): array
    {
        $dv = x_first($node, 'dateval');
        if ($dv !== null) {
            $val = trim(x_attr($dv, 'val'));
            $q   = x_attr($dv, 'type');
            if ($q === '') {
                $q = x_attr($dv, 'quality');
            }
            $prefix = self::DATE_PREFIXES[$q] ?? '';
            // Ein mitgelieferter Originaltext ("12. Mai 1865") geht vor dem
            // technisch generierten Wert ("1865-05-12") als Rohdatum.
            $text = trim(x_attr($dv, 'text'));
            return [self::parseDate($val), $text !== '' ? $text : trim($prefix . $val)];
        }
        $ds = x_first($node, 'datespan');
        if ($ds !== null) {
            $start = trim(x_attr($ds, 'start'));
            $stop  = trim(x_attr($ds, 'stop'));
            $text  = trim(x_attr($ds, 'text'));
            return [self::parseDate($start), $text !== '' ? $text : $start . ' – ' . $stop];
        }
        return [null, ''];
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
        if ($this->parentinLinks) {
            $stF = $this->pdo->prepare('SELECT husband_id, wife_id FROM families WHERE id = ?');
            $stP = $this->pdo->prepare('SELECT sex FROM people WHERE id = ?');
            $stH = $this->pdo->prepare('UPDATE families SET husband_id = ? WHERE id = ? AND husband_id IS NULL');
            $stW = $this->pdo->prepare('UPDATE families SET wife_id = ? WHERE id = ? AND wife_id IS NULL');
            foreach ($this->parentinLinks as [$fid, $pid]) {
                $stF->execute([$fid]);
                $fam = $stF->fetch();
                if (!$fam) {
                    continue;
                }
                $stP->execute([$pid]);
                $sex = $stP->fetchColumn();
                if ($sex === 'M' && $fam['husband_id'] === null) {
                    $stH->execute([$pid, $fid]);
                } elseif ($sex === 'F' && $fam['wife_id'] === null) {
                    $stW->execute([$pid, $fid]);
                }
            }
        }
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
    $importer = new GrampsImporter($pdo, $replace, $log);
    return $importer->run($file, $wipe);
}