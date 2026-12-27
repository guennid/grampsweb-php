<?php
/**
 * Einzelner Blogeintrag (?id=<id>).
 * Redakteure sehen Bearbeiten-/Loeschen-Buttons.
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/detail_helpers.php';
require_login();

$post = null;
if (!empty($_GET['id'])) {
    $stmt = db()->prepare('SELECT * FROM blog_posts WHERE id = ?');
    $stmt->execute([(int)$_GET['id']]);
    $post = $stmt->fetch() ?: null;
}
if (!$post) {
    dt_not_found(L('blog.post'), 'blog.php', L('blog.back_to_blog'));
}

// Vorherige / naechste Eintraege (neuer = groesser, aelter = kleiner)
$prev = db()->prepare('SELECT id, title FROM blog_posts WHERE id < ? ORDER BY id DESC LIMIT 1');
$prev->execute([(int)$post['id']]);
$prev = $prev->fetch() ?: null;

$next = db()->prepare('SELECT id, title FROM blog_posts WHERE id > ? ORDER BY id ASC LIMIT 1');
$next->execute([(int)$post['id']]);
$next = $next->fetch() ?: null;

$page_title = L('blog.title_post', $post['title']);
$active     = 'blog';
include __DIR__ . '/includes/header.php';
?>

<?= dt_back_link('blog.php', L('blog.back_to_blog')) ?>

<div class="card">
    <h2 style="margin:0 0 6px"><?= e($post['title']) ?></h2>
    <p style="margin:0 0 16px;font-size:13px;color:var(--text-dim)">
        <?= e(L('common.by')) ?> <?= e($post['author']) ?> &middot; <?= e(fmt_date($post['published_at'])) ?>
    </p>

    <div class="blog-body"><?= e($post['body']) ?></div>

    <?php if (is_editor()): ?>
        <div class="page-actions" style="margin:18px 0 0">
            <a class="btn btn-sm" href="blog_edit.php?id=<?= (int)$post['id'] ?>">&#9998; <?= e(L('common.edit')) ?></a>
            <form method="post" action="blog_edit.php" style="display:inline"
                  onsubmit="return confirm('<?= e(L('blog.confirm_delete')) ?>');">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= (int)$post['id'] ?>">
                <button type="submit" class="btn btn-sm btn-danger">&#128465; <?= e(L('common.delete')) ?></button>
            </form>
        </div>
    <?php endif; ?>
</div>

<nav class="pagination" aria-label="<?= e(L('blog.post_nav')) ?>">
    <?php if ($prev): ?>
        <a href="blog_post.php?id=<?= (int)$prev['id'] ?>">&larr; <?= e($prev['title']) ?></a>
    <?php endif; ?>
    <?php if ($next): ?>
        <a href="blog_post.php?id=<?= (int)$next['id'] ?>"><?= e($next['title']) ?> &rarr;</a>
    <?php endif; ?>
</nav>

<?php include __DIR__ . '/includes/footer.php'; ?>