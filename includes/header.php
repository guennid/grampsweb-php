<?php
/**
 * Gemeinsamer Seitenkopf: Seitenleiste + Kopfleiste.
 * Erwartet: $page_title (string), $active (string, optional)
 */
require_once __DIR__ . '/functions.php';
require_login();

$page_title = $page_title ?? SITE_NAME;
$active     = $active ?? '';
$user       = current_user();

/** Navigationspunkt ausgeben */
function nav_link(string $href, string $label, string $key, string $active, string $icon = ''): void
{
    $isActive = ($key === $active);
    echo '<a href="' . e($href) . '"' . ($isActive ? ' class="active" aria-current="page"' : '') . '>';
    if ($icon !== '') {
        echo '<span aria-hidden="true">' . $icon . '</span>';
    }
    echo '<span class="nav-label">' . e($label) . '</span></a>';
}
?>
<!DOCTYPE html>
<html lang="<?= e(current_lang()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($page_title) ?> &middot; <?= e(SITE_NAME) ?></title>
<link rel="stylesheet" href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>">
</head>
<body>
<a class="skip-link" href="#main-content"><?= e(L('a11y.skip_to_content')) ?></a>
<div class="sidebar-overlay" id="sidebar-overlay" hidden></div>
<div class="layout">

    <!-- Seitenleiste -->
    <aside class="sidebar" id="sidebar">
        <div class="brand">
            <a class="brand-link" href="index.php">
                <span class="logo" aria-hidden="true">&#127795;</span>
                <span class="brand-name"><?= e(SITE_NAME) ?></span>
            </a>
            <button type="button" class="sidebar-close" id="sidebar-close" aria-label="<?= e(L('nav.close_menu')) ?>">&times;</button>
        </div>
        <nav aria-label="<?= e(L('nav.menu')) ?>">
            <?php
            nav_link('index.php',      L('nav.home'), 'home',      $active, '&#127968;');
            nav_link('blog.php',                  L('nav.blog'), 'blog',       $active, '&#128221;');
            nav_link('tree.php',                  L('nav.tree'), 'tree',       $active, '&#127795;');
            nav_link('list.php?type=people&tabs=0', L('type.people'), 'people', $active, '&#128100;');
            ?>
            <?php
            $listKeys    = array_diff(array_keys(list_types()), ['people']); // Personen haben einen eigenen Menüpunkt
            $listActive  = in_array($active, $listKeys, true) ? 'listen' : '';
            $listHref    = in_array($active, $listKeys, true)
                         ? 'list.php?type=' . urlencode($active)
                         : 'list.php';
            nav_link($listHref, L('nav.lists'), 'listen', $listActive, '&#128209;');
            ?>
            <div class="section"><?= e(L('nav.administration')) ?></div>
            <?php
            nav_link('verlauf.php',    L('nav.history'), 'recent',    $active, '&#128337;');
            nav_link('bookmarks.php', L('nav.bookmarks'), 'bookmarks', $active, '&#128278;');
            nav_link('tasks.php', L('nav.tasks'), 'tasks',     $active, '&#128203;');
            nav_link('reports.php', L('nav.reports'), 'reports',   $active, '&#128202;');
            nav_link('duplicates.php', L('nav.duplicates'), 'duplicates', $active, '&#128269;');
            nav_link('importexport.php', L('nav.import_export'), 'importexport', $active, '&#128260;');
            nav_link('trash.php', L('nav.trash'), 'trash', $active, '&#128465;');
            if (($user['role'] ?? '') === 'admin') {
                nav_link('admin.php', L('nav.administration'), 'admin', $active, '&#9881;');
            }
            ?>
        </nav>
        <div class="sidebar-footer sidebar-lang">
            <?php
            $backUrl  = preg_replace('/[^A-Za-z0-9_\-\.\/?=&%#]/', '', (string)($_SERVER['REQUEST_URI'] ?? 'index.php'));
            $backEnc  = rawurlencode((string)$backUrl);
            $curLang  = current_lang();
            $curFlag  = lang_flag_file($curLang);
            ?>
            <span class="lang-picker">
                <?php if ($curFlag !== ''): ?>
                    <img id="lang-flag" class="lang-flag" src="assets/img/flags/<?= e($curFlag) ?>" width="18" height="12" alt=""
                         onerror="this.style.display='none'">
                <?php else: ?>
                    <img id="lang-flag" class="lang-flag" src="" alt="" style="display:none">
                <?php endif; ?>
                <select class="lang-select" aria-label="<?= e(L('nav.language')) ?>"
                        onchange="var i=document.getElementById('lang-flag'),f={'de':'de','en':'gb'};var n=(f[this.value]||this.value);i.src='assets/img/flags/'+n+'.svg';location.href='lang_switch.php?l='+encodeURIComponent(this.value)+'&back=<?= e($backEnc) ?>'">
                    <?php foreach (lang_available() as $code => $name): ?>
                        <option value="<?= e($code) ?>"<?= $code === $curLang ? ' selected' : '' ?>><?= e($name) ?></option>
                    <?php endforeach; ?>
                </select>
            </span>
        </div>
        <div class="sidebar-footer sidebar-user">
            <?= e(L('common.logged_in_as')) ?> <strong><?= e($user['display_name'] ?: $user['username']) ?></strong><br>
            <a href="password.php"><?= e(L('common.change_password')) ?></a> &middot;
            <a href="logout.php"><?= e(L('common.logout')) ?></a>
        </div>
    </aside>

    <!-- Hauptbereich -->
    <div class="main">
        <header class="topbar">
            <button type="button" class="menu-toggle" id="menu-toggle" aria-controls="sidebar" aria-expanded="false"
                    aria-label="<?= e(L('nav.open_menu')) ?>"><span aria-hidden="true">&#9776;</span></button>
            <h1><?= e($page_title) ?></h1>
            <button type="button" class="topbar-search-btn" id="global-search-trigger"
                    aria-label="<?= e(L('search.trigger')) ?>" aria-haspopup="dialog" aria-controls="global-search">
                <span aria-hidden="true">&#128269;</span>
                <span class="topbar-search-label"><?= e(L('search.trigger')) ?></span>
                <kbd><?= e(L('search.shortcut')) ?></kbd>
            </button>
        </header>
        <main class="content" id="main-content" tabindex="-1">
