<?php
/**
 * Medium-Detailseite
 * Aufruf: media.php?id=<id>  oder  media.php?gid=<Gramps-ID>
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/detail_helpers.php';
require_once __DIR__ . '/includes/ocr_lib.php';
media_ensure_ocr_schema();
require_login();
require_once __DIR__ . '/includes/crud_form.php';
crud_edit_mode('media', $_GET['id'] ?? $_GET['gid'] ?? '', 'media.php');

$media = null;
if (!empty($_GET['id'])) {
    $media = dt_fetch(db(), 'media', ['id' => (int)$_GET['id']]);
} elseif (!empty($_GET['gid'])) {
    $media = dt_fetch(db(), 'media', ['gramps_id' => $_GET['gid']]);
}
if (!$media) {
    dt_not_found(L('type.media'), 'list.php?type=media', L('media.back_to_list'));
}

$mid    = (int)$media['id'];
$mediaError = null;
$ocrError = '';

// OCR-Text manuell bearbeiten / OCR starten
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && strncmp((string)($_POST['media_action'] ?? ''), 'ocr_', 4) === 0) {
    require_editor();
    csrf_check();
    $ocrAction = (string)$_POST['media_action'];
    if ($ocrAction === 'ocr_run') {
        $res = ocr_run_media(db(), $mid);
        if (!empty($res['ok'])) {
            header('Location: media.php?id=' . $mid . '&saved=1');
            exit;
        }
        $ocrError = (string)$res['error'];
        ocr_mark_failed(db(), $mid, $ocrError);
        $media['ocr_status'] = 'failed';
        $media['ocr_error'] = $ocrError;
    } elseif ($ocrAction === 'ocr_save') {
        $ocrText = trim((string)($_POST['ocr_text'] ?? ''));
        ocr_save_text(db(), $mid, $ocrText, $ocrText !== '' ? 'manual' : '');
        header('Location: media.php?id=' . $mid . '&saved=1');
        exit;
    } elseif ($ocrAction === 'ocr_clear') {
        ocr_clear(db(), $mid);
        header('Location: media.php?id=' . $mid . '&saved=1');
        exit;
    }
}

// Datei nachliefern, wenn sie fehlt (z.B. nach XML-Import ohne Binardaten)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['media_action'] ?? '') === 'upload_file') {
    require_editor();
    csrf_check();
    try {
        $up = media_store_upload($_FILES['media_file'] ?? []);
        $oldFile = trim((string)($media['file_name'] ?? ''));
        $st = db()->prepare('UPDATE media SET file_name = ?, mime_type = ?, checksum = ? WHERE id = ?');
        $st->execute([$up['file_name'], $up['mime_type'], $up['checksum'], $mid]);
        if ($oldFile !== '' && $oldFile !== $up['file_name']) {
            media_delete_file_if_unreferenced(db(), $oldFile);
        }
        header('Location: media.php?id=' . $mid . '&saved=1');
        exit;
    } catch (RuntimeException $ex) {
        $mediaError = $ex->getMessage();
    }
}

// DSGVO: Medien zu lebenden Personen fuer Gaeste sperren.
if (!privacy_media_allowed(db(), (int)$media['id'], $media['person_id'] !== null ? (int)$media['person_id'] : null)) {
    dt_privacy_masked('list.php?type=media', L('media.back_to_list'));
}

$hasFile  = media_file_exists($media);
$isImage  = $hasFile && media_is_image($media['mime_type'] ?? null, $media['file_name'] ?? null);
$mediaUrl = media_url($media['file_name'] ?? '');
$mediaThumbUrl = media_url($media['file_name'] ?? '', true);

// Zugeordnete Person
$person = null;
if ($media['person_id']) {
    $stmt = db()->prepare('SELECT id, prefix, given_name, surname FROM people WHERE id = ?');
    $stmt->execute([(int)$media['person_id']]);
    $person = $stmt->fetch() ?: null;
}

// Galerie: alle Medien derselben Person (inkl. aktuellem Medium)
$relatedMedia = [];
if ((int)$media['person_id'] > 0) {
    $relatedMedia = dt_object_media(db(), 'person', (int)$media['person_id'], (int)$media['person_id']);
}
$relatedIds = array_map('intval', array_column($relatedMedia, 'id'));
if (!in_array($mid, $relatedIds, true)) {
    $relatedMedia[] = $media;
}

// Zitate, die auf dieses Medium verweisen
$stmt = db()->prepare(
    'SELECT c.*, s.title AS source_title, p.id AS person_pk, p.prefix, p.given_name, p.surname
       FROM citations c
       LEFT JOIN sources s ON s.id = c.source_id
       LEFT JOIN people p  ON p.id = c.person_id
      WHERE c.media_id = ?
      ORDER BY c.gramps_id'
);
$stmt->execute([$mid]);
$citations = $stmt->fetchAll();

// Notizen, Attribute, URLs, Tags
$stmt = db()->prepare(
    'SELECT n.* FROM note_links nl JOIN notes n ON n.id = nl.note_id
      WHERE nl.ref_type = "media" AND nl.ref_id = ?
      ORDER BY n.gramps_id'
);
$stmt->execute([$mid]);
$notes = $stmt->fetchAll();

$stmt = db()->prepare("SELECT * FROM attributes WHERE ref_type = 'media' AND ref_id = ? ORDER BY attr_type");
$stmt->execute([$mid]);
$attrs = $stmt->fetchAll();

$stmt = db()->prepare(
    'SELECT t.name, t.color FROM tag_links tl JOIN tags t ON t.id = tl.tag_id
      WHERE tl.ref_type = "media" AND tl.ref_id = ?'
);
$stmt->execute([$mid]);
$tags = $stmt->fetchAll();

$page_title = L('media.page_title', (string)($media['title'] ?: $media['gramps_id']));
$active     = 'media';
include __DIR__ . '/includes/header.php';
?>

<?= dt_back_link('list.php?type=media', L('media.back_to_list')) ?>
<?= crud_saved_note() ?>

<?php if (!$hasFile): ?>
    <div class="card u-border-color-e6b800 u-background-fffbe6">
        <strong><?= e(L('media.no_file')) ?></strong>
        <?php if ($media['file_name']): ?>
            <p class="u-margin-6px-0-0 u-font-size-14px">
                <?= L('media.file_missing_hint', e($media['file_name'])) ?>
            </p>
        <?php else: ?>
            <p class="u-margin-6px-0-0 u-font-size-14px"><?= e(L('media.no_file_set')) ?></p>
        <?php endif; ?>

        <?php if (is_editor()): ?>
            <?php if ($mediaError): ?>
                <p class="u-margin-10px-0-0 u-color-c62828 u-font-size-14px"><?= e($mediaError) ?></p>
            <?php endif; ?>
            <form class="u-margin-top-10px" method="post" action="media.php?id=<?= $mid ?>" enctype="multipart/form-data" data-dropzone-auto>
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="media_action" value="upload_file">
                <?= dt_upload_dropzone('media_file', '.jpg,.jpeg,.png,.gif,.webp,.bmp,.tif,.tiff,.pdf', true) ?>
                <p class="u-margin-8px-0-0"><button type="submit" class="btn btn-sm"><?= e(L('media.upload')) ?></button></p>
            </form>
        <?php endif; ?>
    </div>
<?php endif; ?>

<div class="card profile-head">
    <?php if ($isImage): ?>
        <a href="<?= e($mediaUrl) ?>" target="_blank" rel="noopener"
           data-lightbox="media" data-gallery="media-detail-<?= $mid ?>"
           data-full="<?= e($mediaUrl) ?>"
           data-title="<?= e($media['title'] ?: L('media.title_default', (string)$media['gramps_id'])) ?>"
           data-desc="<?= e((string)($media['description'] ?? '')) ?>"
           data-detail="media.php?id=<?= $mid ?>">
            <img class="profile-photo u-width-160px u-height-160px" src="<?= e($mediaThumbUrl) ?>"
                 srcset="<?= e(media_srcset($media['file_name'] ?? '')) ?>"
                 sizes="(max-width: 640px) 160px, 320px"
                 alt="<?= e($media['title']) ?>" width="160" height="160"
                 loading="lazy" decoding="async">
        </a>
    <?php else: ?>
        <div class="profile-photo placeholder u-font-size-20px">&#128247;</div>
    <?php endif; ?>

    <div class="profile-info">
        <?= crud_edit_button('media.php', (int)$media['id']) ?>
        <h2 class="u-margin-0-0-4px"><?= e($media['title'] ?: L('media.title_default', $media['gramps_id'])) ?></h2>
        <p class="u-margin-0-0-10px u-color-text-dim u-font-size-13px"><?= e($media['gramps_id']) ?></p>

        <?php if ($tags): ?>
            <p class="u-margin-0-0-10px">
                <?php foreach ($tags as $t): ?>
                    <span class="tag-chip" <?= $t['color'] ? 'data-css="' . e(json_encode(['background' => $t['color']])) . '"' : '' ?>><?= e($t['name']) ?></span>
                <?php endforeach; ?>
            </p>
        <?php endif; ?>

        <?= dt_meta_table([
            L('col.file')        => $hasFile ? '<a href="' . e($mediaUrl) . '" target="_blank" rel="noopener">' . e($media['file_name']) . '</a>' : null,
            L('col.type')          => $media['mime_type'] ? e($media['mime_type']) : null,
            L('col.date')          => dt_event_date($media['date_val'], $media['date_raw']) ?: null,
            L('col.person')        => $person
                ? dt_person_link((int)$person['id'], trim($person['prefix'] . ' ' . $person['given_name'] . ' ' . $person['surname']))
                : null,
            L('media.checksum')    => $media['checksum'] ? '<code class="u-font-size-11px">' . e($media['checksum']) . '</code>' : null,
            L('col.description')   => $media['description'] ? nl2br(e($media['description'])) : null,
        ]) ?>
    </div>
</div>

<?php if (count($relatedMedia) > 1): ?>
    <div class="card media-gallery-section">
        <h3 class="u-margin-top-0"><?= e(L('media.related_heading')) ?> (<?= count($relatedMedia) ?>)</h3>
        <?= dt_media_gallery($relatedMedia, 'media-person-' . (int)$media['person_id']) ?>
    </div>
<?php endif; ?>

<div class="grid">
    <div>
        <div class="card">
            <h3><?= e(L('type.citations')) ?> (<?= count($citations) ?>)</h3>
            <?php if ($citations): ?>
                <table class="data">
                    <thead><tr><th><?= e(L('col.source')) ?></th><th><?= e(L('col.page')) ?></th><th><?= e(L('col.person')) ?></th></tr></thead>
                    <tbody>
                    <?php foreach ($citations as $c): ?>
                        <tr>
                            <td><?= e($c['source_title'] ?: '–') ?></td>
                            <td><?= e($c['page'] ?: '–') ?></td>
                            <td><?= $c['person_pk']
                                    ? dt_person_link((int)$c['person_pk'], trim($c['prefix'] . ' ' . $c['given_name'] . ' ' . $c['surname']))
                                    : '–' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <p class="u-color-text-dim u-margin-0"><?= e(L('media.no_citations')) ?></p>
            <?php endif; ?>
        </div>

        <?php if ($attrs): ?>
            <div class="card">
                <h3><?= e(L('common.attributes')) ?></h3>
                <table class="profile-meta">
                <?php foreach ($attrs as $a): ?>
                    <tr><th><?= e($a['attr_type']) ?></th><td><?= e($a['attr_value']) ?></td></tr>
                <?php endforeach; ?>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <div>
        <div class="card">
            <h3><?= e(L('common.notes_heading', (string)count($notes))) ?></h3>
            <?php if ($notes): ?>
                <?php foreach ($notes as $n): ?>
                    <div class="note-block">
                        <p class="u-margin-0 u-white-space-pre-line"><?= e($n['text']) ?></p>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <p class="u-color-text-dim u-margin-0"><?= e(L('common.no_notes')) ?></p>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="card" id="ocr">
    <h3 class="u-margin-top-0">&#128221; <?= e(L('ocr.heading')) ?></h3>
    <p class="u-margin-0-0-10px u-font-size-13px u-color-text-dim"><?= e(L('ocr.hint')) ?></p>
    <?php
    $ocrStatus = (string)($media['ocr_status'] ?? '');
    $ocrTextVal = (string)($media['ocr_text'] ?? '');
    $ocrStatusLabels = [
        'tesseract' => L('ocr.source_tesseract'),
        'manual'    => L('ocr.source_manual'),
        'failed'    => L('ocr.source_failed'),
    ];
    ?>
    <?php if ($ocrStatus !== ''): ?>
        <p class="u-margin-0-0-8px">
            <span class="stat-pill <?= $ocrStatus === 'failed' ? 'stat-bad' : 'stat-ok' ?>"><?= e($ocrStatusLabels[$ocrStatus] ?? $ocrStatus) ?></span>
            <?php if (!empty($media['ocr_updated_at'])): ?>
                <span class="u-font-size-12px u-color-text-dim"><?= e(fmt_datetime((string)$media['ocr_updated_at'])) ?></span>
            <?php endif; ?>
        </p>
    <?php endif; ?>
    <?php if ($ocrError !== '' || !empty($media['ocr_error'])): ?>
        <div class="error-box u-margin-bottom-10px"><?= e($ocrError !== '' ? $ocrError : (string)$media['ocr_error']) ?></div>
    <?php endif; ?>
    <?php if (is_editor()): ?>
        <form method="post" action="media.php?id=<?= $mid ?>" class="u-margin-0-0-10px">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="media_action" value="ocr_save">
            <label for="ocr_text" class="u-font-size-13px u-color-text-dim"><?= e(L('ocr.text_label')) ?></label>
            <textarea id="ocr_text" name="ocr_text" rows="6" class="u-width-100 u-padding-8px u-border-1px-solid-border u-border-radius-8px u-font-inherit"><?= e($ocrTextVal) ?></textarea>
            <p class="u-margin-8px-0-0 u-display-flex u-flex-wrap-wrap u-gap-8px">
                <button type="submit" class="btn btn-sm"><?= e(L('common.save')) ?></button>
            </p>
        </form>
        <div class="u-display-flex u-flex-wrap-wrap u-gap-8px u-margin-0">
            <?php if ($hasFile && media_is_image_file((string)($media['file_name'] ?? ''))): ?>
                <form method="post" action="media.php?id=<?= $mid ?>" class="u-margin-0">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="media_action" value="ocr_run">
                    <button type="submit" class="btn btn-sm btn-outline">&#128269; <?= e(L('ocr.run_btn')) ?></button>
                </form>
            <?php endif; ?>
            <?php if ($ocrTextVal !== ''): ?>
                <form method="post" action="media.php?id=<?= $mid ?>" class="u-margin-0" data-confirm="<?= e(L('ocr.confirm_clear')) ?>">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="media_action" value="ocr_clear">
                    <button type="submit" class="btn btn-sm btn-outline"><?= e(L('ocr.clear_btn')) ?></button>
                </form>
            <?php endif; ?>
        </div>
        <p class="u-margin-8px-0-0 u-font-size-12px u-color-text-dim"><?= e(L('ocr.run_hint')) ?></p>
    <?php else: ?>
        <?php if ($ocrTextVal !== ''): ?>
            <p class="u-margin-0 u-white-space-pre-line"><?= e($ocrTextVal) ?></p>
        <?php else: ?>
            <p class="u-margin-0 u-color-text-dim u-font-size-13px"><?= e(L('ocr.empty')) ?></p>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>