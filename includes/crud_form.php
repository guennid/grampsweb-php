<?php
/**
 * Gemeinsame Bearbeitungsschicht fuer Gramps-Objekte.
 *
 * - crud_build_data():  POST-Werte validieren und fuer die DB aufbereiten
 * - crud_store():       Anlegen/Aendern inkl. Protokoll
 * - crud_form_html():   Formular im Look der Detailseiten (profile-meta-Tabelle)
 * - crud_edit_mode():   Bearbeitungsmodus direkt auf einer Detailseite
 *                       (?edit=1 bzw. POST) – rendert die Seite im
 *                       Detail-Design und beendet die Ausgabe.
 * - crud_edit_button(): Kleinbutton "Bearbeiten" fuer Detailseiten-Koepfe
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/detail_helpers.php';
require_once __DIR__ . '/crud_config.php';

/** POST-Werte bauen + validieren. Rueckgabe: [errors, data, values] */
function crud_build_data(string $type): array
{
    $cfg    = crud_types()[$type];
    $post   = $_POST;
    $errors = [];
    $data   = [];

    foreach ($cfg['fields'] as $col => $def) {
        $t = $def['type'];

        if ($t === 'checkbox') {
            $data[$col] = !empty($post[$col]) ? 1 : 0;
            continue;
        }

        $val = trim((string)($post[$col] ?? ''));

        if (!empty($def['required']) && $val === '') {
            $errors[] = L('crud.err_required', $def['label']);
        }

        if ($t === 'ref') {
            if ($val === '') {
                $data[$col] = null;
            } else {
                $resolved = crud_resolve_ref(db(), $def['ref'], $val);
                if ($resolved === null) {
                    $errors[] = L('crud.err_ref', $def['label'], $val);
                    $data[$col] = null;
                } else {
                    $data[$col] = $resolved;
                }
            }
            continue;
        }

        if ($t === 'date') {
            $data[$col] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $val) ? $val : null;
            continue;
        }

        if ($t === 'number') {
            if ($val !== '' && !is_numeric($val)) {
                $errors[] = L('crud.err_number', $def['label']);
                $data[$col] = null;
            } else {
                $data[$col] = $val === '' ? null : (float)$val;
            }
            continue;
        }

        $data[$col] = $val;
    }

    return [$errors, $data, $post];
}

/**
 * Primaere person_names-Zeile einer Person (gleiche Reihenfolge wie die
 * Namensanzeige in person.php). null, wenn die Person keine Namenlaufe hat.
 */
function crud_primary_name(int $pid): ?array
{
    $stmt = db()->prepare(
        'SELECT * FROM person_names
          WHERE person_id = ?
          ORDER BY is_primary DESC, surname, given_names
          LIMIT 1'
    );
    $stmt->execute([$pid]);
    return $stmt->fetch() ?: null;
}

/**
 * Namensfelder einer Person in die primaere person_names-Zeile spiegeln.
 * Anzeige und Gramps-Export lesen die person_names-Zeilen zuerst; ohne
 * dieses Update bliebe nach einer Bearbeitung der alte Name stehen
 * (und wuerde so auch per Sync uebertragen).
 */
function crud_sync_primary_name(int $pid, array $data): void
{
    $row = crud_primary_name($pid);
    if ($row === null) {
        // Neu angelegte Person: primaere person_names-Zeile anlegen, damit
        // Anzeige, Export und WebSync den Namen sehen.
        if (!array_key_exists('given_name', $data) && !array_key_exists('surname', $data)
            && !array_key_exists('prefix', $data)) {
            return;
        }
        db()->prepare(
            'INSERT INTO person_names (person_id, name_type, given_names, surname, prefix, is_primary)
             VALUES (?, ?, ?, ?, ?, 1)'
        )->execute([
            $pid,
            'Birth Name',
            (string)($data['given_name'] ?? ''),
            (string)($data['surname'] ?? ''),
            (string)($data['prefix'] ?? ''),
        ]);
        return;
    }
    $map = ['given_name' => 'given_names', 'surname' => 'surname', 'prefix' => 'prefix'];
    $sets = [];
    $params = [];
    foreach ($map as $col => $nCol) {
        if (array_key_exists($col, $data)) {
            $sets[]   = "`{$nCol}` = ?";
            $params[] = (string)$data[$col];
        }
    }
    if (!$sets) {
        return;
    }
    $params[] = (int)$row['id'];
    db()->prepare('UPDATE person_names SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
}

/** Objekt speichern (neu: $row = null). Rueckgabe: die Objekt-ID */
function crud_store(string $type, ?array $row, array $data): int
{
    $cfg = crud_types()[$type];

    // Normalisierten Namensschluessel fuer die Dubletten-Erkennung pflegen.
    if ($type === 'people') {
        people_ensure_name_key();
        $given = array_key_exists('given_name', $data)
            ? (string)$data['given_name']
            : (string)($row['given_name'] ?? '');
        $surname = array_key_exists('surname', $data)
            ? (string)$data['surname']
            : (string)($row['surname'] ?? '');
        $data['name_key'] = people_name_key($given, $surname);
    }

    if ($row === null) {
        $data['gramps_id'] = crud_next_gramps_id(db(), $type);
        $cols = array_keys($data);
        $sql  = 'INSERT INTO `' . $cfg['table'] . '` (`' . implode('`, `', $cols) . '`)
                 VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')';
        db()->prepare($sql)->execute(array_values($data));
        $newId = (int)db()->lastInsertId();
        crud_log_change($type, $newId, crud_label($type, $data), 'Angelegt');
    } else {
        $sets   = [];
        $params = [];
        foreach ($data as $col => $val) {
            if ($col === 'gramps_id') {
                continue; // IDs bleiben stabil
            }
            $sets[]   = "`{$col}` = ?";
            $params[] = $val;
        }
        $params[] = (int)$row['id'];
        db()->prepare('UPDATE `' . $cfg['table'] . '` SET ' . implode(', ', $sets) . ' WHERE id = ?')
            ->execute($params);
        $newId = (int)$row['id'];
        // Medien: alte Datei entfernen, wenn der Dateiname geaendert wurde und
        // kein anderer Datensatz mehr darauf verweist.
        if ($type === 'media') {
            $oldFile = trim((string)($row['file_name'] ?? ''));
            $newFile = array_key_exists('file_name', $data) ? trim((string)$data['file_name']) : $oldFile;
            if ($oldFile !== '' && $oldFile !== $newFile) {
                media_delete_file_if_unreferenced(db(), $oldFile);
            }
        }
        crud_log_change($type, $newId, crud_label($type, array_merge($row, $data)), 'Geändert');
    }

    // Person: Namensfelder in die primaere person_names-Zeile spiegeln,
    // damit Anzeige, Export und Sync den neuen Namen sehen.
    // Geburt/Tod/Heirat laufen als Ereignisse (events_lib) - die flachen
    // Personen-/Familienspalten sind nur abgeleiteter Cache.
    if ($type === 'people') {
        crud_sync_primary_name($newId, $data);
    }

    // Ereignis geaendert: abgeleitete Spalten der verknuepften
    // Personen/Familien nachfuehren, damit export und Sync stimmen
    if ($type === 'events') {
        require_once __DIR__ . '/events_lib.php';
        $st = db()->prepare('SELECT person_id FROM event_participants WHERE event_id = ?');
        $st->execute([$newId]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $pid) {
            evt_recalc_person((int)$pid, true);
        }
        $st = db()->prepare('SELECT family_id FROM event_families WHERE event_id = ?');
        $st->execute([$newId]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $fid) {
            evt_recalc_family((int)$fid, true);
        }
    }

    // Hauptperson: nur eine darf markiert sein
    if ($type === 'people' && !empty($data['is_main'])) {
        db()->prepare('UPDATE people SET is_main = 0 WHERE id <> ?')->execute([$newId]);
        db()->prepare('UPDATE people SET is_main = 1 WHERE id = ?')->execute([$newId]);
    }

    app_cache_clear();
    return $newId;
}

/** Referenzwert (interne ID oder Gramps-ID) als Gramps-ID fuer das Formular */
function crud_ref_display(string $refType, $val): string
{
    if ($val === null || $val === '') {
        return '';
    }
    $val = (string)$val;
    if (ctype_digit($val)) {
        $types = crud_types();
        if (!isset($types[$refType])) {
            return '';
        }
        $stmt = db()->prepare('SELECT gramps_id FROM `' . $types[$refType]['table'] . '` WHERE id = ?');
        $stmt->execute([(int)$val]);
        $gid = $stmt->fetchColumn();
        return $gid !== false ? (string)$gid : '';
    }
    return $val; // bereits eine Gramps-ID (z. B. nach Eingabefehler)
}

/**
 * Autocomplete-Unterlage fuer Referenzfelder: datalist mit
 * "G0004 · Anzeigename"-Eintraegen, damit man bei der Auswahl
 * nach Namen suchen kann (statt nur nach Gramps-IDs).
 */
function crud_ref_datalist(string $refType, string $listId): string
{
    static $cache = [];
    $types = crud_types();
    if (!isset($types[$refType])) {
        return '';
    }
    $key = $refType;
    if (!isset($cache[$key])) {
        $table = $types[$refType]['table'];
        $nameMap = [
            'people'       => "TRIM(CONCAT_WS(' ', prefix, given_name, surname))",
            'places'       => 'name',
            'repositories' => 'name',
            'sources'      => "COALESCE(NULLIF(title, ''), author)",
            'events'       => "COALESCE(NULLIF(CONCAT_WS(' – ', NULLIF(event_type, ''), COALESCE(date_raw, DATE_FORMAT(date_val, '%d.%m.%Y'))), ''), '')",
            'media'        => "COALESCE(NULLIF(title, ''), file_name)",
        ];
        $nameSql = $nameMap[$refType] ?? null;
        if ($nameSql === null) {
            $cache[$key] = [];
        } else {
            $rows = db()->query(
                "SELECT gramps_id, {$nameSql} AS nm FROM `{$table}` ORDER BY nm LIMIT 5000"
            )->fetchAll();
            $cache[$key] = $rows;
        }
    }
    $html = '<datalist id="' . e($listId) . '">';
    foreach ($cache[$key] as $r) {
        $val = trim(((string)$r['gramps_id']) . ' · ' . (string)($r['nm'] ?? ''));
        $html .= '<option value="' . e($val) . '"></option>';
    }
    return $html . '</datalist>';
}

/**
 * Bearbeitungsformular im Detail-Design.
 * $actionHref  Zielt des Formulars (z. B. "note.php?id=5" oder "edit.php?type=notes")
 * $hidden      zusaetzliche Hidden-Felder (csrf etc.)
 */
function crud_form_html(string $type, ?array $row, array $values, array $errors,
                        string $actionHref, array $hidden, string $submitLabel, string $cancelHref): string
{
    $cfg   = crud_types()[$type];
    $isNew = $row === null;
    $title = $isNew ? L('edit.create', $cfg['label'])
                    : L('edit.page_title_edit', $cfg['label'] . ' ' . ($row['gramps_id'] ?? ''));

    $html  = '<div class="card profile-head">';
    $html .= '    <div class="profile-info">';
    $html .= '        <h2 class="u-margin-0-0-4px">' . e($title) . '</h2>';
    if (!$isNew) {
        $html .= '        <p class="u-margin-0-0-6px u-color-text-dim u-font-size-13px">'
              .  e(L('crud.gramps_id')) . ': ' . e($row['gramps_id'] ?? '') . '</p>';
    }

    if ($errors) {
        $html .= '        <div class="u-border-left-4px-solid-c62828 u-padding-6px-12px u-margin-10px-0 u-background-fff5f5">';
        foreach ($errors as $err) {
            $html .= '<p class="u-margin-0-0-4px u-color-c62828 u-font-size-13px">' . e($err) . '</p>';
        }
        $html .= '        </div>';
    }

    $html .= '        <form method="post" action="' . e($actionHref) . '">';
    foreach ($hidden as $hName => $hVal) {
        $html .= '<input type="hidden" name="' . e($hName) . '" value="' . e((string)$hVal) . '">';
    }

    $html .= '            <table class="profile-meta form-table">';
    foreach ($cfg['fields'] as $col => $def) {
        $t = $def['type'];

        // Wert fuer das Formular ermitteln
        if ($t === 'checkbox') {
            $checked = array_key_exists($col, $values)
                ? (bool)$values[$col]
                : (bool)($row[$col] ?? false);
            $input = '<label class="u-display-flex u-align-items-center u-gap-8px u-font-size-14px">'
                   . '<input type="checkbox" name="' . e($col) . '" value="1"' . ($checked ? ' checked' : '') . '>'
                   . e($def['label']) . '</label>';
        } elseif ($t === 'ref') {
            $raw   = $values[$col] ?? ($row[$col] ?? null);
            $listId = 'refdl-' . e($col);
            $input = '<input class="u-max-width-280px" type="text" name="' . e($col) . '" value="' . e(crud_ref_display($def['ref'], $raw)) . '"'
                   . ' list="' . $listId . '"'
                   . ' placeholder="' . e(L('crud.ref_placeholder', crud_types()[$def['ref']]['prefix'] ?? '')) . '">'
                   . crud_ref_datalist($def['ref'], 'refdl-' . $col);
            if (!empty($def['hint'])) {
                $input .= '<span class="hint">' . e($def['hint']) . '</span>';
            }
        } else {
            $val = (string)($values[$col] ?? ($row[$col] ?? ''));
            if ($t === 'date') {
                $val   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $val) ? $val : '';
                $input = '<input class="u-max-width-200px" type="date" name="' . e($col) . '" value="' . e($val) . '">';
            } elseif ($t === 'textarea') {
                $input = '<textarea name="' . e($col) . '" rows="6">' . e($val) . '</textarea>';
            } elseif ($t === 'select') {
                $input = '<select class="u-max-width-280px" name="' . e($col) . '">';
                foreach ($def['options'] as $ov => $ol) {
                    $sel = ((string)($values[$col] ?? ($row[$col] ?? '')) === (string)$ov) ? ' selected' : '';
                    $input .= '<option value="' . e($ov) . '"' . $sel . '>' . e($ol) . '</option>';
                }
                $input .= '</select>';
            } else {
                $input = '<input type="text" name="' . e($col) . '" value="' . e($val) . '"'
                       . (!empty($def['required']) ? ' required' : '') . '>';
            }
            if (!empty($def['hint'])) {
                $input .= '<span class="hint">' . e($def['hint']) . '</span>';
            }
        }

        $html .= '<tr><th>' . e($def['label']) . ($t !== 'checkbox' && !empty($def['required']) ? ' *' : '') . '</th>'
              .  '<td>' . $input . '</td></tr>';
    }
    $html .= '        </table>';

    $html .= '            <p class="u-margin-16px-0-0 u-display-flex u-gap-8px">'
          .      '<button type="submit" class="btn">' . e($submitLabel) . '</button>'
          .      '<a class="btn btn-outline" href="' . e($cancelHref) . '">' . e(L('common.cancel')) . '</a>'
          .      '</p>';
    $html .= '        </form>';
    $html .= '    </div>';
    $html .= '</div>';

    return $html;
}

/**
 * Bearbeitungsmodus auf einer Detailseite.
 * Aktiv bei ?edit=1 oder POST mit passendem crud_type – nur fuer Redakteure.
 * $script  z. B. "note.php" ( fuer Ruecklinks + Weiterleitung)
 * Rendert die Bearbeitungsansicht im Detail-Design und beendet das Skript.
 */
function crud_edit_mode(string $type, $idOrGid, string $script): void
{
    if (!is_editor()) {
        return;
    }
    $isPost = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['crud_type'] ?? '') === $type;
    if (!$isPost && empty($_GET['edit'])) {
        return;
    }

    $cfg = crud_types()[$type];
    if (is_numeric($idOrGid) && (int)$idOrGid > 0) {
        $col = 'id';
        $val = (int)$idOrGid;
    } elseif (is_string($idOrGid) && $idOrGid !== '') {
        $col = 'gramps_id';
        $val = $idOrGid;
    } else {
        return; // ohne gueltige ID laesst die Detailseite den 404 zeigen
    }

    $stmt = db()->prepare("SELECT * FROM `{$cfg['table']}` WHERE `{$col}` = ?");
    $stmt->execute([$val]);
    $row = $stmt->fetch() ?: null;
    if (!$row) {
        return;
    }

    $detailHref = $script . '?id=' . (int)$row['id'];
    $errors     = [];

    if ($isPost) {
        csrf_check();
        [$errors, $data, $values] = crud_build_data($type);
        if (!$errors) {
            crud_store($type, $row, $data);
            header('Location: ' . $detailHref . '&saved=1');
            exit;
        }
    } else {
        $values = $row;
        // Person: Formular mit dem angezeigten (primaeren) Namen befuellen,
        // nicht mit ggf. abweichenden people-Spalten
        if ($type === 'people') {
            $pn = crud_primary_name((int)$row['id']);
            if ($pn) {
                $values['given_name'] = $pn['given_names'];
                $values['surname']    = $pn['surname'];
                $values['prefix']     = $pn['prefix'];
            }
        }
    }

    $page_title = L('edit.page_title_edit', $cfg['label'] . ' ' . ($row['gramps_id'] ?? ''));
    $active     = $type;
    include __DIR__ . '/header.php';

    echo dt_back_link($detailHref, L('edit.back_to_detail'));
    echo crud_form_html(
        $type,
        $row,
        $values,
        $errors,
        $script . '?id=' . (int)$row['id'] . '&edit=1',
        ['csrf_token' => csrf_token(), 'crud_type' => $type],
        L('common.save'),
        $detailHref
    );
    if (!empty($_GET['saved'])) {
        echo '<p class="u-color-primary u-font-size-14px">&#10003; ' . e(L('crud.saved')) . '</p>';
    }

    include __DIR__ . '/footer.php';
    exit;
}

/** Kleiner "Bearbeiten"-Button fuer den Kopf einer Detailseite */
function crud_edit_button(string $script, int $id): string
{
    if (!is_editor()) {
        return '';
    }
    return '<a class="btn btn-sm edit-float" href="' . e($script) . '?id=' . $id . '&edit=1"'
         . ' title="' . e(L('crud.edit_entry')) . '">&#9998; ' . e(L('common.edit')) . '</a>';
}

/** Kleine "Gespeichert"-Meldung auf Detailseiten nach ?saved=1 */
function crud_saved_note(): string
{
    return isset($_GET['saved'])
        ? '<p class="u-margin-0-0-12px u-color-primary u-font-size-14px">&#10003; ' . e(L('crud.saved_changes')) . '</p>'
        : '';
}