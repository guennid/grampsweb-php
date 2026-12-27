<?php
/**
 * Blog-Uebersicht: alle Blogeintraege, neueste zuerst.
 * Unterstuetzt Blättern (?page=n). Redakteure sehen den "Neuer Eintrag"-Button.
 */
require_once __DIR__ . '/includes/functions.php';
require_login();

$per    = 10;
$page   = max(1, (int)($_GET['page'] ?? 1));
$offset = ($page - 1) * $per;

$total = (int) db()->query('SELECT COUNT(*) c FROM blog_posts')->fetch()['c'];
$pageCount = max(1, (int)ceil($total / $per));
$page      = min($page, $pageCount);
$offset    = ($page - 1) * $per;

$stmt = db()->prepare(
    'SELECT id, title, body, author, published_at
       FROM blog_posts
      ORDER BY published_at DESC, id DESC
      LIMIT :lim OFFSET :off'
);
$stmt->bindValue(':lim', $per, PDO::PARAM_INT);
$stmt->bindValue(':off', $offset, PDO::PARAM_INT);
$stmt->execute();
$posts = $stmt->fetchAll();

$page_title = L('nav.blog');
$active     = 'blog';
include __DIR__ . '/includes/header.php';
?>

<div class="page-actions">
    <?php if (is_editor()): ?>
        <a class="btn" href="blog_edit.php">&#9998; <?= e(L('blog.new')) ?></a>
    <?php endif; ?>
</div>

<?php if (!empty($_GET['deleted'])): ?>
    <div class="card" style="border-left:4px solid var(--primary);margin-bottom:16px">
        <p style="margin:0;font-size:14px"><?= e(L('blog.deleted')) ?></p>
    </div>
<?php endif; ?>

<div class="card">
    <?php if ($posts): ?>
        <?php foreach ($posts as $p): ?>
            <div class="blog-teaser">
                <p style="margin:0;font-size:17px;font-weight:500">
                    <a href="blog_post.php?id=<?= (int)$p['id'] ?>"><?= e($p['title']) ?></a>
                </p>
                <p class="item-meta">
                    <?= e(L('common.by')) ?> <?= e($p['author']) ?> &middot; <?= e(fmt_date($p['published_at'])) ?>
                </p>
                <p class="excerpt"><?= e(mb_strimwidth((string)$p['body'], 0, 220, '…')) ?></p>
            </div>
        <?php endforeach; ?>
    <?php else: ?>
        <p style="color:var(--text-dim);margin:0"><?= e(L('blog.empty')) ?></p>
    <?php endif; ?>
</div>

<?php if ($pageCount > 1): ?>
<nav class="pagination" aria-label="<?= e(L('common.page_nav')) ?>">
    <?php for ($p = 1; $p <= $pageCount; $p++):
        $href = 'blog.php?page=' . $p;
        if ($p === $page): ?>
        <span class="current"><?= $p ?></span>
    <?php else: ?>
        <a href="<?= e($href) ?>"><?= $p ?></a>
    <?php endif;
    endfor; ?>
</nav>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>