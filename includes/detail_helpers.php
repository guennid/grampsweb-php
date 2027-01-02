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

/**
 * Medien eines Objekts laden: direkte Zuordnung (media.person_id bei Personen),
 * Gramps-objrefs (object_objrefs) und bei Zitaten citations.media_id.
 * Fuer Gaeste/oeffentliche Links werden Medien lebender Personen gefiltert.
 */
function dt_object_media(PDO $pdo, string $objectType, int $objectId, ?int $personId = null): array
{
    if ($objectId <= 0) {
        return [];
    }
    require_once __DIR__ . '/ocr_lib.php';
    media_ensure_ocr_schema($pdo);
    $params = [$objectType, $objectId];
    $where  = '(o.obj_type = ? AND o.obj_id = ?';
    if ($personId !== null && $personId > 0) {
        $where .= ' OR m.person_id = ?';
        $params[] = $personId;
    }
    if ($objectType === 'citation') {
        $where .= ' OR m.id = (SELECT c.media_id FROM citations c WHERE c.id = ?)';
        $params[] = $objectId;
    }
    $where .= ')';
    if (is_privacy_restricted()) {
        $where .= ' AND ' . privacy_media_condition_sql('m.id', 'm.person_id');
    }
    try {
        $st = $pdo->prepare(
            'SELECT DISTINCT m.* FROM media m
               LEFT JOIN object_objrefs o ON o.media_id = m.id
              WHERE ' . $where . '
              ORDER BY m.gramps_id, m.id'
        );
        $st->execute($params);
        return $st->fetchAll();
    } catch (Throwable $e) {
        return [];
    }
}

/** Galerie-Markup fuer Medien (Fallback-Links auf media.php, Lightbox per JS). */
function dt_media_gallery(array $items, string $galleryId = 'media-gallery', bool $withDelete = false): string
{
    if (!$items) {
        return '';
    }
    $html = '<div class="media-gallery" data-media-gallery="' . e($galleryId) . '">';
    foreach ($items as $m) {
        $id    = (int)($m['id'] ?? 0);
        $file  = trim((string)($m['file_name'] ?? ''));
        $gid   = (string)($m['gramps_id'] ?? '');
        $title = trim((string)($m['title'] ?? ''));
        if ($title === '') {
            $title = L('media.title_default', $gid);
        }
        $desc  = trim((string)($m['description'] ?? ''));
        $ocrRaw = trim((string)preg_replace('/\s+/u', ' ', (string)($m['ocr_text'] ?? '')));
        $ocrSnippet = $ocrRaw !== '' ? mb_strimwidth($ocrRaw, 0, 140, '…') : '';
        $lightboxDesc = $desc;
        if ($ocrSnippet !== '') {
            $lightboxDesc .= ($lightboxDesc !== '' ? ' · ' : '') . L('ocr.gallery_prefix') . ': ' . $ocrSnippet;
        }
        $has   = $file !== '' && media_file_exists($m);
        $isImg = $has && media_is_image($m['mime_type'] ?? null, $file);
        $detailUrl = 'media.php?id=' . $id;
        $html .= '<figure class="media-gallery-card' . ($isImg ? '' : ' media-gallery-file') . '">';
        if ($isImg) {
            $sources = '';
            foreach (['webp', 'avif'] as $fmt) {
                if (media_thumb_format_supported($fmt)) {
                    $sources .= '<source type="image/' . e($fmt) . '" srcset="'
                        . e(media_srcset($file, $fmt)) . '" sizes="(max-width: 640px) 50vw, 240px">';
                }
            }
            $html .= '<a class="media-gallery-link" href="' . e($detailUrl) . '"'
                   . ' data-lightbox="media" data-gallery="' . e($galleryId) . '"'
                   . ' data-full="' . e(media_url($file)) . '"'
                   . ' data-title="' . e($title) . '"'
                   . ' data-desc="' . e($lightboxDesc) . '"'
                   . ' data-detail="' . e($detailUrl) . '">'
                   . '<picture>' . $sources
                   . '<img class="media-gallery-img" src="' . e(media_url($file, true)) . '"'
                   . ' srcset="' . e(media_srcset($file)) . '" sizes="(max-width: 640px) 50vw, 240px"'
                   . ' alt="' . e($title) . '" width="240" height="180"'
                   . ' loading="lazy" decoding="async"></picture></a>';
        } else {
            $ext  = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            $icon = ($ext === 'pdf') ? '&#128196;' : ($has ? '&#128206;' : '&#9888;');
            $html .= '<a class="media-gallery-doc" href="' . e($detailUrl) . '">'
                   . '<span class="media-gallery-icon" aria-hidden="true">' . $icon . '</span>'
                   . '<span class="media-gallery-title">' . e($title) . '</span>'
                   . '<span class="media-gallery-desc">'
                   . e($has ? ($ext === 'pdf' ? L('media.file_pdf') : $file) : L('media.file_missing'))
                   . '</span></a>';
        }
        if ($isImg) {
            $html .= '<figcaption class="media-gallery-caption">'
                   . '<a class="media-gallery-title" href="' . e($detailUrl) . '">' . e($title) . '</a>'
                   . ($desc !== '' ? '<span class="media-gallery-desc">' . e($desc) . '</span>' : '')
                   . ($ocrSnippet !== '' ? '<span class="media-gallery-desc media-gallery-ocr">' . e(L('ocr.gallery_prefix') . ': ' . $ocrSnippet) . '</span>' : '')
                   . '</figcaption>';
        }
        if ($withDelete && $id > 0) {
            $html .= '<form class="media-gallery-delete" method="post"'
                   . ' data-confirm="' . e(L('list.confirm_delete', L('type.media'), $gid)) . '">'
                   . '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">'
                   . '<input type="hidden" name="item_action" value="delete">'
                   . '<input type="hidden" name="item_type" value="media">'
                   . '<input type="hidden" name="item_id" value="' . $id . '">'
                   . '<button type="submit" class="btn btn-sm btn-danger btn-icon" title="' . e(L('common.delete')) . '">&#128465;</button>'
                   . '</form>';
        }
        $html .= '</figure>';
    }
    return $html . '</div>';
}

/** Komplette Galerie-Karte fuer eine Detailseite (leer, wenn keine Medien). */
function dt_media_gallery_section(PDO $pdo, string $objectType, int $objectId, ?int $personId = null, string $heading = ''): string
{
    $items = dt_object_media($pdo, $objectType, $objectId, $personId);
    if (!$items) {
        return '';
    }
    if ($heading === '') {
        $heading = L('media.gallery_heading');
    }
    return '<div class="card media-gallery-section">'
         . '<h3 class="u-margin-top-0">' . e($heading) . ' (' . count($items) . ')</h3>'
         . dt_media_gallery($items, $objectType . '-' . $objectId)
         . '</div>';
}

/** Drag-&-Drop-Upload-Feld (progressives Enhancement, normales Dateifeld bleibt). */
function dt_upload_dropzone(string $inputName = 'media_file', string $accept = '.jpg,.jpeg,.png,.gif,.webp,.bmp,.tif,.tiff,.pdf', bool $required = true): string
{
    return '<label class="media-dropzone" data-dropzone data-selected-tpl="' . e(L('media.dropzone_selected')) . '">'
         . '<input class="media-dropzone-input" type="file" name="' . e($inputName) . '" accept="' . e($accept) . '"'
         . ($required ? ' required' : '') . '>'
         . '<span class="media-dropzone-icon" aria-hidden="true">&#128228;</span>'
         . '<span class="media-dropzone-text">' . e(L('media.dropzone_hint')) . '</span>'
         . '<span class="media-dropzone-name" data-dropzone-name></span>'
         . '</label>';
}