<?php
/**
 * Lesezeichen (wie in Gramps Web): vom Benutzer gemerkte Objekte,
 *gruppiert nach Objekttyp. Der Stern-Schalter auf den Detailseiten
 * (z. B. Person) legt/entfernt Einträge über POST action=toggle.
 */
require_once __DIR__ . '/includes/functions.php';
require_login();
bm_ensure_table();

// ---------- Toggle (Stern gedrueckt) ----------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'toggle') {
    csrf_check();
    $uid  = (int)current_user()['id'];
    $type = (string)($_POST['obj_type'] ?? '');
    $oid  = (int)($_POST['obj_id'] ?? 0);
    if (in_array($type, array_keys(list_types()), true)) {
        $st = db()->prepare('SELECT id FROM bookmarks WHERE user_id = ? AND obj_type = ? AND obj_id = ?');
        $st->execute([$uid, $type, $oid]);
        $bmId = $st->fetchColumn();
        if ($bmId) {
            db()->prepare('DELETE FROM bookmarks WHERE id = ?')->execute([(int)$bmId]);
        } else {
            db()->prepare('INSERT INTO bookmarks (user_id, obj_type, obj_id) VALUES (?, ?, ?)')
                ->execute([$uid, $type, $oid]);
        }
    }
    $back = (string)($_POST['back'] ?? 'bookmarks.php');
    if ($back === '' || $back[0] !== '/' || str_contains($back, "\n") || str_contains($back, "\r")) {
        $back = 'bookmarks.php';
    }
    header('Location: ' . $back);
    exit;
}

// ---------- Liste ----------
$uid = (int)current_user()['id'];
$groups = [];
$types  = list_types();
$stmt = db()->prepare('SELECT obj_type, obj_id, created_at FROM bookmarks WHERE user_id = ? ORDER BY created_at DESC');
$stmt->execute([$uid]);
$bmRows = $stmt->fetchAll();
$bmRefs = [];
foreach ($bmRows as $bm) {
    $bmRefs[] = ['type' => (string)$bm['obj_type'], 'id' => (int)$bm['obj_id']];
}
$bmObjects = bm_fetch_objects($bmRefs);
foreach ($bmRows as $bm) {
    $t = (string)$bm['obj_type'];
    if (!isset($types[$t])) {
        continue;   // unbekannt/deinstallierter Typ: ignorieren
    }
    $obj = $bmObjects[$t][(int)$bm['obj_id']] ?? null;
    if (!$obj) {
        continue;   // Objekt inzwischen geloescht
    }
    if ($t === 'people' && is_privacy_restricted() && person_is_living($obj)) {
        continue;
    }
    $info = bm_obj_info($t, $obj);
    if (!$info) {
        continue;
    }
    $groups[$t][] = ['href' => $info[0], 'title' => $info[1], 'sub' => (string)$info[2],
                     'created' => (string)$bm['created_at'], 'obj_id' => (int)$bm['obj_id']];
}

$page_title = L('nav.bookmarks');
$active     = 'bookmarks';
include __DIR__ . '/includes/header.php';
?>

<div class="card">
    <h2 class="u-margin-0-0-4px u-font-size-18px">&#9733; <?= e(L('nav.bookmarks')) ?></h2>
    <p class="u-margin-0-0-14px u-font-size-13px u-color-text-dim">
        <?= e(L('bookmarks.intro')) ?>
    </p>

    <?php $total = array_sum(array_map('count', $groups)); ?>
    <?php if ($total === 0): ?>
        <p class="u-color-text-dim u-margin-0">
            <?= e(L('bookmarks.empty')) ?>
        </p>
    <?php else: ?>
        <?php foreach ($types as $t => $cfg): ?>
            <?php if (empty($groups[$t])) { continue; } ?>
            <h3 class="u-margin-18px-0-6px u-font-size-15px"><?= e($cfg['title']) ?>
                <span class="u-color-text-dim u-font-weight-normal">(<?= count($groups[$t]) ?>)</span></h3>
            <ul class="bm-list">
                <?php foreach ($groups[$t] as $b): ?>
                    <li>
                        <?= bm_button($t, $b['obj_id'], '') ?>
                        <a href="<?= e($b['href']) ?>"><?= e($b['title']) ?></a>
                        <?php if ($b['sub'] !== ''): ?>
                            <span class="u-color-text-dim u-font-size-13px">&mdash; <?= e($b['sub']) ?></span>
                        <?php endif; ?>
                        <span class="u-float-right u-color-text-dim u-font-size-12px">
                            <?= e(L('bookmarks.saved')) ?> <?= e(fmt_ago($b['created'])) ?>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>