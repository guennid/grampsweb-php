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
    $cls = ($key === $active) ? ' class="active"' : '';
    echo '<a href="' . e($href) . '"' . $cls . '>';
    if ($icon !== '') {
        echo '<span aria-hidden="true">' . $icon . '</span>';
    }
    echo e($label) . '</a>';
}
?>
<!DOCTYPE html>
<html lang="<?= current_lang() ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($page_title) ?> &middot; <?= e(SITE_NAME) ?></title>
<link rel="stylesheet" href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>">
</head>
<body>
<div class="layout">

    <!-- Seitenleiste -->
    <aside class="sidebar">
        <div class="brand"><span class="logo">&#127795;</span> Gramps Web</div>
        <nav aria-label="<?= e(L('nav.menu')) ?>">
            <?php
            nav_link('index.php',      L('nav.home'), 'home',      $active, '&#127968;');
            nav_link('blog.php',                  L('nav.blog'), 'blog',       $active, '&#128221;');
            nav_link('tree.php',                  L('nav.tree'), 'tree',       $active, '&#127795;');
            nav_link('timeline.php',              L('nav.timeline'), 'timeline',   $active, '&#128337;');
            nav_link('placeholder.php?p=map',        L('nav.map'), 'map',        $active, '&#128506;');
            nav_link('dna.php',                  L('nav.dna'), 'dna',        $active, '&#129516;');
            ?>
            <?php
            $listKeys    = array_keys(list_types());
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
            nav_link('importexport.php', L('nav.import_export'), 'importexport', $active, '&#128260;');
            if (($user['role'] ?? '') === 'admin') {
                nav_link('admin.php', L('nav.administration'), 'admin', $active, '&#9881;');
            }
            ?>
        </nav>
        <div class="sidebar-footer" style="padding-bottom:0">
            <?php
            $backUrl  = preg_replace('/[^A-Za-z0-9_\-\.\/?=&%#]/', '', (string)($_SERVER['REQUEST_URI'] ?? 'index.php'));
            $backEnc  = rawurlencode((string)$backUrl);
            $curLang  = current_lang();
            $curFlag  = lang_flag_file($curLang);
            $selStyle = 'background:rgba(255,255,255,.08);color:inherit;border:1px solid rgba(255,255,255,.25);border-radius:4px;padding:2px 4px;font-size:12px;max-width:110px';
            ?>
            <span style="display:inline-flex;align-items:center;gap:6px">
                <?php if ($curFlag !== ''): ?>
                    <img id="lang-flag" src="assets/img/flags/<?= e($curFlag) ?>" width="18" height="12" alt=""
                         onerror="this.style.display='none'"
                         style="border:1px solid rgba(255,255,255,.35);border-radius:2px">
                <?php else: ?>
                    <img id="lang-flag" src="" alt="" style="display:none">
                <?php endif; ?>
                <select aria-label="<?= e(L('nav.language')) ?>" style="<?= $selStyle ?>"
                        onchange="var i=document.getElementById('lang-flag'),f={'de':'de','en':'gb'};var n=(f[this.value]||this.value);i.src='assets/img/flags/'+n+'.svg';location.href='lang_switch.php?l='+encodeURIComponent(this.value)+'&back=<?= e($backEnc) ?>'">
                    <?php foreach (lang_available() as $code => $name): ?>
                        <option value="<?= e($code) ?>"<?= $code === $curLang ? ' selected' : '' ?>><?= e($name) ?></option>
                    <?php endforeach; ?>
                </select>
            </span>
        </div>
        <div class="sidebar-footer">
            <?= e(L('common.logged_in_as')) ?> <strong><?= e($user['display_name'] ?: $user['username']) ?></strong><br>
            <a href="logout.php"><?= e(L('common.logout')) ?></a>
        </div>
    </aside>

    <!-- Hauptbereich -->
    <div class="main">
        <header class="topbar">
            <h1><?= e($page_title) ?></h1>
            <form class="search" method="get" action="<?= e($_SERVER['SCRIPT_NAME']) ?>">
                <?php if (!empty($_GET['type'])): ?>
                    <input type="hidden" name="type" value="<?= e($_GET['type']) ?>">
                <?php endif; ?>
                <input type="text" name="q" placeholder="<?= e(L('common.search')) ?>" value="<?= e($_GET['q'] ?? '') ?>">
                <span aria-hidden="true">&#128269;</span>
            </form>
        </header>
        <main class="content">
