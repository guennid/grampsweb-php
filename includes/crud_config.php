<?php
/**
 * Konfiguration fuer die generische Bearbeitung (Anlegen/Aendern/Loeschen).
 *
 * Ein Feld Typ:
 *   text | textarea | date | number | select | checkbox | ref
 *   - ref = Verweis auf ein anderes Objekt; der Benutzer gibt die
 *     Gramps-ID ein (z. B. I0004) und sie wird beim Speichern aufgeloest.
 *
 * Feldschluessel = Datenbankspalte.
 */

/** Alle bearbeitbaren Objekttypen */
function crud_types(): array
{
    return [
        'people' => [
            'table'  => 'people',
            'prefix' => 'I',
            'label'  => L('type.person'),
            'detail' => 'person.php',
            'fields' => [
                'given_name' => ['label' => L('field.given_name'), 'type' => 'text', 'required' => true],
                'surname'    => ['label' => L('field.surname'), 'type' => 'text', 'required' => true],
                'prefix'     => ['label' => L('field.prefix'), 'type' => 'text'],
                'sex'        => ['label' => L('col.gender'), 'type' => 'select',
                                 'options' => ['U' => L('common.unknown'), 'M' => L('common.male'), 'F' => L('common.female')]],
                // Geburt/Tod werden als Ereignisse auf der Personenseite gepflegt
                // (people.birth_*/death_* sind nur abgeleiteter Cache).
                'is_main'    => ['label' => L('field.is_main'), 'type' => 'checkbox'],
            ],
        ],
        'families' => [
            'table'  => 'families',
            'prefix' => 'F',
            'label'  => L('type.family'),
            'detail' => 'family.php',
            'fields' => [
                'husband_id' => ['label' => L('field.husband_id'), 'type' => 'ref', 'ref' => 'people',
                                 'hint' => L('field.husband_id.hint')],
                'wife_id'   => ['label' => L('field.wife_id'), 'type' => 'ref', 'ref' => 'people',
                                'hint' => L('field.wife_id.hint')],
                'rel_type'  => ['label' => L('field.rel_type'), 'type' => 'text',
                                'hint' => L('field.rel_type.hint')],
                'priv'      => ['label' => L('priv.label'), 'type' => 'checkbox'],
                // Heirat wird als Ereignis auf der Familienseite gepflegt
                // (families.marriage_* ist nur abgeleiteter Cache).
            ],
        ],
        'events' => [
            'table'  => 'events',
            'prefix' => 'E',
            'label'  => L('type.event'),
            'detail' => 'event.php',
            'fields' => [
                'event_type'  => ['label' => L('field.event_type'), 'type' => 'text', 'required' => true,
                                  'hint' => L('field.event_type.hint')],
                'description' => ['label' => L('col.description'), 'type' => 'text'],
                'date_val'    => ['label' => L('col.date'), 'type' => 'date'],
                'date_raw'    => ['label' => L('field.date_raw'), 'type' => 'text'],
                'place_id'    => ['label' => L('col.place'), 'type' => 'ref', 'ref' => 'places',
                                  'hint' => L('field.place_id.hint')],
                'priv'        => ['label' => L('priv.label'), 'type' => 'checkbox'],
            ],
        ],
        'places' => [
            'table'  => 'places',
            'prefix' => 'P',
            'label'  => L('type.place'),
            'detail' => 'place.php',
            'fields' => [
                'name'       => ['label' => L('col.name'), 'type' => 'text', 'required' => true],
                'place_type' => ['label' => L('field.place_type'), 'type' => 'text',
                                 'hint' => L('field.place_type.hint')],
                'latitude'   => ['label' => L('field.latitude'), 'type' => 'number'],
                'longitude'  => ['label' => L('field.longitude'), 'type' => 'number'],
                'parent_id'  => ['label' => L('field.parent_id'), 'type' => 'ref', 'ref' => 'places',
                                 'hint' => L('field.parent_id.hint')],
            ],
        ],
        'sources' => [
            'table'  => 'sources',
            'prefix' => 'S',
            'label'  => L('type.source'),
            'detail' => 'source.php',
            'fields' => [
                'title'         => ['label' => L('col.title'), 'type' => 'text', 'required' => true],
                'author'        => ['label' => L('col.author'), 'type' => 'text'],
                'publication'   => ['label' => L('field.publication'), 'type' => 'text'],
                'repository_id' => ['label' => L('type.repository'), 'type' => 'ref', 'ref' => 'repositories',
                                    'hint' => L('field.repository_id.hint')],
                'call_number'   => ['label' => L('field.call_number'), 'type' => 'text'],
                'medium'        => ['label' => L('type.media'), 'type' => 'text',
                                    'hint' => L('field.medium.hint')],
            ],
        ],
        'citations' => [
            'table'  => 'citations',
            'prefix' => 'C',
            'label'  => L('type.citation'),
            'detail' => 'citation.php',
            'fields' => [
                'source_id'  => ['label' => L('col.source'), 'type' => 'ref', 'ref' => 'sources',
                                 'hint' => L('field.source_id.hint')],
                'person_id'  => ['label' => L('field.person_id'), 'type' => 'ref', 'ref' => 'people',
                                 'hint' => L('field.person_id.hint')],
                'event_id'   => ['label' => L('field.event_id'), 'type' => 'ref', 'ref' => 'events',
                                 'hint' => L('field.event_id.hint')],
                'media_id'   => ['label' => L('field.media_id'), 'type' => 'ref', 'ref' => 'media',
                                 'hint' => L('field.media_id.hint')],
                'page'       => ['label' => L('col.page'), 'type' => 'text'],
                'text'       => ['label' => L('field.text'), 'type' => 'textarea'],
                'confidence' => ['label' => L('field.confidence'), 'type' => 'number'],
                'date_val'   => ['label' => L('col.date'), 'type' => 'date'],
                'date_raw'   => ['label' => L('field.date_raw'), 'type' => 'text'],
                'priv'       => ['label' => L('priv.label'), 'type' => 'checkbox'],
            ],
        ],
        'repositories' => [
            'table'  => 'repositories',
            'prefix' => 'R',
            'label'  => L('type.repository'),
            'detail' => 'repository.php',
            'fields' => [
                'name'      => ['label' => L('col.name'), 'type' => 'text', 'required' => true],
                'repo_type' => ['label' => L('field.repo_type'), 'type' => 'text',
                                'hint' => L('field.repo_type.hint')],
            ],
        ],
        'notes' => [
            'table'  => 'notes',
            'prefix' => 'N',
            'label'  => L('type.note'),
            'detail' => 'note.php',
            'fields' => [
                'note_type' => ['label' => L('field.note_type'), 'type' => 'text'],
                'text'      => ['label' => L('col.text'), 'type' => 'textarea', 'required' => true],
                'person_id' => ['label' => L('field.person_id'), 'type' => 'ref', 'ref' => 'people',
                                'hint' => L('field.person_id.hint')],
            ],
        ],
        'media' => [
            'table'  => 'media',
            'prefix' => 'O',
            'label'  => L('type.media'),
            'detail' => 'media.php',
            'fields' => [
                'title'       => ['label' => L('col.title'), 'type' => 'text'],
                'description' => ['label' => L('col.description'), 'type' => 'textarea'],
                'file_name'   => ['label' => L('field.file_name'), 'type' => 'text',
                                  'hint' => L('field.file_name.hint')],
                'mime_type'   => ['label' => L('field.mime_type'), 'type' => 'text',
                                  'hint' => L('field.mime_type.hint')],
                'checksum'    => ['label' => L('field.checksum'), 'type' => 'text'],
                'date_val'    => ['label' => L('col.date'), 'type' => 'date'],
                'date_raw'    => ['label' => L('field.date_raw'), 'type' => 'text'],
                'person_id'   => ['label' => L('field.person_id'), 'type' => 'ref', 'ref' => 'people',
                                  'hint' => L('field.person_id.hint')],
            ],
        ],
    ];
}

/** Anzeigename eines Objekts (fuer Aenderungsprotokoll und Titel) */
function crud_label(string $type, array $row): string
{
    switch ($type) {
        case 'people':
            return trim($row['prefix'] . ' ' . $row['given_name'] . ' ' . $row['surname']) ?: ($row['gramps_id'] ?? '');
        case 'families':
            return L('family.title', $row['gramps_id'] ?? '');
        case 'events':
            return ($row['event_type'] ?? '') . ($row['description'] ? ' – ' . $row['description'] : '');
        case 'places':
        case 'repositories':
            return $row['name'] ?? '';
        case 'sources':
        case 'media':
            return $row['title'] ?: ($row['gramps_id'] ?? '');
        case 'citations':
        case 'notes':
            return strtoupper(substr($type, 0, 1)) . ' ' . ($row['gramps_id'] ?? '');
    }
    return $row['gramps_id'] ?? '';
}

/** Gramps-ID -> interner ID-Wert aufloesen; null wenn leer/undefiniert */
function crud_resolve_ref(PDO $pdo, string $refType, string $value): ?int
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    $types = crud_types();
    if (!isset($types[$refType])) {
        return null;
    }
    $table = $types[$refType]['table'];
    // Autocomplete-Auswahl "I0004 · Max Mustermann": nur der ID-Teil zaehlt
    if (!ctype_digit($value) && preg_match('/^[A-Za-z]+\d+/', $value, $m)) {
        $value = $m[0];
    }
    // Auch eine reine interne ID akzeptieren
    if (ctype_digit($value)) {
        $stmt = $pdo->prepare("SELECT id FROM `{$table}` WHERE id = ?");
        $stmt->execute([(int)$value]);
        $id = $stmt->fetchColumn();
        return $id !== false ? (int)$id : null;
    }
    $stmt = $pdo->prepare("SELECT id FROM `{$table}` WHERE gramps_id = ?");
    $stmt->execute([$value]);
    $id = $stmt->fetchColumn();
    if ($id !== false) {
        return (int)$id;
    }
    // Fallback: eindeutiger Name statt ID (z.B. bei freier Eingabe oder
    // aelteren Auswahlguthaben "I0004 · Max Mustermann")
    if ($table === 'people') {
        $norm = trim((string)preg_replace('/\s+/u', ' ', $value));
        if ($norm !== '') {
            $st = $pdo->prepare(
                "SELECT id FROM people
                   WHERE CONCAT_WS(' ', TRIM(COALESCE(prefix, '')), COALESCE(given_name, ''), COALESCE(surname, '')) = ?
                      OR CONCAT_WS(' ', COALESCE(given_name, ''), COALESCE(surname, '')) = ?
                   LIMIT 2"
            );
            $st->execute([$norm, $norm]);
            $ids = $st->fetchAll(PDO::FETCH_COLUMN);
            if (count($ids) === 1) {
                return (int)$ids[0];
            }
        }
    }
    return null;
}

/** Naechste freie Gramps-ID fuer einen Typ erzeugen (z. B. I0042) */
function crud_next_gramps_id(PDO $pdo, string $type): string
{
    $types  = crud_types();
    $table  = $types[$type]['table'];
    $prefix = $types[$type]['prefix'];
    $stmt   = $pdo->query(
        "SELECT MAX(CAST(SUBSTRING(gramps_id, " . (strlen($prefix) + 1) . ") AS UNSIGNED)) m
           FROM `{$table}` WHERE gramps_id LIKE '" . $prefix . "%'"
    );
    $max = (int)$stmt->fetchColumn();
    return $prefix . str_pad((string)($max + 1), 4, '0', STR_PAD_LEFT);
}

/** Aenderung im Protokoll (changes-Tabelle) festhalten */
function crud_log_change(string $type, int $objectId, string $label, string $action): void
{
    $user = current_user();
    $stmt = db()->prepare(
        'INSERT INTO changes (object_type, object_id, label, changed_by, changed_at)
         VALUES (?, ?, ?, ?, NOW())'
    );
    $stmt->execute([
        $action . ': ' . crud_types()[$type]['label'],
        $objectId,
        $label,
        $user['display_name'] ?: $user['username'],
    ]);
}