<?php
/**
 * Blogeintrag anlegen / bearbeiten / loeschen.
 * Zugriff nur fuer Redakteure (admin/editor).
 *
 * GET  blog_edit.php          -> neues Formular
 * GET  blog_edit.php?id=N     -> Formular zum Bearbeiten von Eintrag N
 * POST action=save            -> Eintrag anlegen oder aktualisieren
 * POST action=delete&id=N     -> Eintrag loeschen
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/detail_helpers.php';
require_login();
require_editor();

$existing = null;

// ---------------- POST verarbeiten (vor jeder Ausgabe) ----------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            $stmt = db()->prepare('DELETE FROM blog_posts WHERE id = ?');
            $stmt->execute([$id]);
            app_cache_clear();
        }
        header('Location: blog.php?deleted=1');
        exit;
    }

    if ($action === 'save') {
        $id           = (int)($_POST['id'] ?? 0);
        $title        = trim((string)($_POST['title'] ?? ''));
        $body         = trim((string)($_POST['body'] ?? ''));
        $author       = trim((string)($_POST['author'] ?? ''));
        $published_at = (string)($_POST['published_at'] ?? '');

        // Pflichtfelder pruefen
        $errors = [];
        if ($title === '') {
            $errors[] = L('blog.err_title');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $published_at)) {
            $errors[] = L('blog.err_date');
        }
        if ($author === '') {
            $user = current_user();
            $author = $user['display_name'] ?: $user['username'];
        }

        if (!$errors) {
            if ($id > 0) {
                $stmt = db()->prepare(
                    'UPDATE blog_posts SET title = ?, body = ?, author = ?, published_at = ? WHERE id = ?'
                );
                $stmt->execute([$title, $body, $author, $published_at, $id]);
                app_cache_clear();
                header('Location: blog_post.php?id=' . $id);
            } else {
                $stmt = db()->prepare(
                    'INSERT INTO blog_posts (title, body, author, published_at) VALUES (?, ?, ?, ?)'
                );
                $stmt->execute([$title, $body, $author, $published_at]);
                app_cache_clear();
                header('Location: blog_post.php?id=' . (int) db()->lastInsertId());
            }
            exit;
        }
        // Fehler: Formular erneut anzeigen (Werte behalten)
        $existing = [
            'id' => $id,
            'title' => $title,
            'body' => $body,
            'author' => $author,
            'published_at' => $published_at,
        ];
    }
}

// ---------------- GET: Eintrag fuer Bearbeitung laden ----------------
if ($existing === null && $_SERVER['REQUEST_METHOD'] === 'GET' && !empty($_GET['id'])) {
    $stmt = db()->prepare('SELECT * FROM blog_posts WHERE id = ?');
    $stmt->execute([(int)$_GET['id']]);
    $existing = $stmt->fetch() ?: null;
}

$page_title = $existing ? L('blog.edit_title') : L('blog.new_title');
$active     = 'blog';
include __DIR__ . '/includes/header.php';
?>

<?= dt_back_link($existing ? 'blog_post.php?id=' . (int)$existing['id'] : 'blog.php',
                 $existing ? L('blog.back_to_post') : L('blog.back_to_blog')) ?>

<?php if (!empty($errors)): ?>
    <div class="card u-border-left-4px-solid-c62828">
        <?php foreach ($errors as $err): ?>
            <p class="u-margin-0-0-4px u-color-c62828 u-font-size-14px"><?= e($err) ?></p>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<div class="card form-card u-max-width-720px">
    <h3><?= $existing ? e(L('blog.form_edit')) : e(L('blog.form_new')) ?></h3>

    <form method="post" action="blog_edit.php">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="save">
        <?php if (!empty($existing['id'])): ?>
            <input type="hidden" name="id" value="<?= (int)$existing['id'] ?>">
        <?php endif; ?>

        <div class="field">
            <label for="title"><?= e(L('col.title')) ?> *</label>
            <input type="text" id="title" name="title" required
                   value="<?= e($existing['title'] ?? '') ?>">
        </div>

        <div class="field">
            <label for="author"><?= e(L('col.author')) ?></label>
            <input type="text" id="author" name="author"
                   value="<?= e($existing['author'] ?? (current_user()['display_name'] ?: current_user()['username'])) ?>">
        </div>

        <div class="field">
            <label for="published_at"><?= e(L('blog.published_at')) ?> *</label>
            <input type="date" id="published_at" name="published_at" required
                   value="<?= e($existing['published_at'] ?? date('Y-m-d')) ?>">
        </div>

        <div class="field">
            <label for="body"><?= e(L('col.text')) ?></label>
            <textarea id="body" name="body"><?= e($existing['body'] ?? '') ?></textarea>
        </div>

        <div class="page-actions u-margin-0">
            <button type="submit" class="btn"><?= $existing ? e(L('common.save')) : e(L('blog.create')) ?></button>
            <a class="btn btn-outline" href="<?= $existing ? 'blog_post.php?id=' . (int)$existing['id'] : 'blog.php' ?>"><?= e(L('common.cancel')) ?></a>
        </div>
    </form>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>