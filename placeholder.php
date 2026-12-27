<?php
/**
 * Platzhalter fuer noch nicht umgesetzte Seiten (Blog, Stammbaum, ...)
 */
require_once __DIR__ . '/includes/functions.php';
require_login();

$titles = [
    'blog'       => L('nav.blog'),
    'tree'       => L('nav.tree'),
    'timeline'   => L('nav.timeline'),
    'map'        => L('nav.map'),
    'dna'        => L('nav.dna'),
    'recent'     => L('nav.history'),
    'bookmarks'  => L('nav.bookmarks'),
    'tasks'      => L('nav.tasks'),
    'reports'    => L('nav.reports'),
    'export'     => L('nav.export'),
    'revisions'  => L('placeholder.revisions'),
];
$p     = $_GET['p'] ?? '';
$title = $titles[$p] ?? L('placeholder.page');
// Der Export haengt jetzt im Menue unter "Import/Export"
$active = ($p === 'export') ? 'importexport' : $p;

$page_title = $title;
include __DIR__ . '/includes/header.php';
?>

<div class="card">
    <h3><?= e($title) ?></h3>
    <?php if (in_array($p, ['reports', 'export', 'map'], true)): ?>
        <p style="color:var(--text-dim);margin:0"><strong><?= e(L('placeholder.not_finished')) ?></strong></p>
    <?php else: ?>
        <p style="color:var(--text-dim);margin:0">
            <?= e(L('placeholder.not_implemented')) ?>
        </p>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>