<?php
/**
 * Gemeinsame Hilfsfunktionen fuer die Detailseiten
 * (Familie, Ereignis, Ort, Quelle, Medium, Person).
 *
 * Namen sind mit "dt_" prefixt, damit sie nicht mit lokalen Funktionen
 * in einzelnen Seiten kollidieren.
 */

/** HTML-sicheren Link auf eine Person */
function dt_person_link(int $id, string $name): string
{
    return '<a href="person.php?id=' . $id . '">' . e($name) . '</a>';
}

/** Datum anzeigen: kalibriertes Datum oder Original-Text */
function dt_event_date(?string $val, ?string $raw): string
{
    if ($val) {
        return fmt_date($val);
    }
    return ($raw !== null && $raw !== '') ? $raw : '';
}

/**
 * Eindeutiger 404-Block fuer eine nicht gefundene Objektart.
 * $label  z. B. "Familie";  $back_href/$back_label zurueck zur Liste.
 */
function dt_not_found(string $label, string $back_href, string $back_label): void
{
    http_response_code(404);
    $page_title = L('common.not_found');
    $active     = '';
    include __DIR__ . '/header.php';
    echo '<div class="card"><h3>' . e(L('detail.not_found', $label)) . '</h3>'
       . '<p class="u-margin-0 u-color-text-dim">' . e(L('person.not_found_hint'))
       . ' <a href="' . e($back_href) . '">' . e($back_label) . '</a></p></div>';
    include __DIR__ . '/footer.php';
    exit;
}

/**
 * Lädt eine Zeile aus einer Tabelle per id oder gramps_id.
 * Rueckgabe: array|null
 */
function dt_fetch(PDO $pdo, string $table, array $keys): ?array
{
    // $keys ist ['id' => mixed] oder ['gramps_id' => mixed]
    $col  = array_key_first($keys);
    $val  = $keys[$col];
    $stmt = $pdo->prepare("SELECT * FROM `{$table}` WHERE `{$col}` = ?");
    $stmt->execute([$val]);
    return $stmt->fetch() ?: null;
}

/**
 * Zeigt eine Liste von Schluessel-Wert-Paaren als Meta-Tabelle.
 * $rows ist ein ass. Array  =>  ueberschriften => wert (bereits HTML).
 */
function dt_meta_table(array $rows): string
{
    $rows = array_filter($rows, static fn($v) => $v !== null && $v !== '');
    if (!$rows) {
        return '';
    }
    $html = '<table class="profile-meta">';
    foreach ($rows as $label => $value) {
        $html .= '<tr><th>' . e($label) . '</th><td>' . $value . '</td></tr>';
    }
    return $html . '</table>';
}

/**
 * Baut einen "Zurueck zur Liste"-Link als String.
 */
function dt_back_link(string $href, string $label): string
{
    return '<p class="u-margin-top-0"><a href="' . e($href) . '">&larr; ' . e($label) . '</a></p>';
}

/**
 * Vertraulichkeits-Badge fuer in Gramps als privat markierte Datensaetze
 * (priv="1" im Gramps-XML). Leerer String, wenn nicht privat.
 */
function dt_priv_badge($priv = 0): string
{
    if ((int)$priv !== 1) {
        return '';
    }
    return '<span class="priv-chip" title="' . e(L('priv.hint')) . '">&#128274; ' . e(L('priv.label')) . '</span>';
}

/** Gesperrte Detailseite fuer Gäste/öffentliche Lese-Links (DSGVO: lebende Person). */
function dt_privacy_masked(string $backHref, string $backLabel): void
{
    $page_title = L('privacy.masked_title');
    $active     = '';
    include __DIR__ . '/header.php';
    echo '<div class="card privacy-notice">'
       . '<h2 class="u-margin-top-0">&#128274; ' . e(L('privacy.masked_title')) . '</h2>'
       . '<p class="u-color-text-dim">' . e(L('privacy.masked_text')) . '</p>'
       . '<p class="u-margin-bottom-0"><a class="btn btn-outline" href="' . e($backHref) . '">&larr; '
       . e($backLabel) . '</a></p></div>';
    include __DIR__ . '/footer.php';
    exit;
}