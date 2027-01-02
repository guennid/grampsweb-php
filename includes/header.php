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
<link rel="preload" as="style" href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>">
<link rel="stylesheet" href="assets/css/style.css?v=<?= filemtime(__DIR__ . '/../assets/css/style.css') ?>">
<link rel="stylesheet" href="assets/css/utilities.css?v=<?= filemtime(__DIR__ . '/../assets/css/utilities.css') ?>">
<?php if (!empty($extra_css)):
    foreach ((array)$extra_css as $cssHref):
        $cssHref = (string)$cssHref;
        $cssDisk = __DIR__ . '/../' . ltrim(preg_replace('/[?#].*$/', '', $cssHref), '/');
        $cssVer  = (strpos($cssHref, '?') === false && is_file($cssDisk)) ? '?v=' . filemtime($cssDisk) : '';
?>
<link rel="stylesheet" href="<?= e($cssHref . $cssVer) ?>">
<?php endforeach; endif; ?>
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
            $shareVisitor = ($user === null && share_link_current() !== null);
            $listKeys     = array_diff(array_keys(list_types()), ['people']); // Personen haben einen eigenen Menüpunkt
            $listIsActive = in_array($active, $listKeys, true);
            $listActive   = $listIsActive ? 'listen' : '';
            $listHref     = $listIsActive
                          ? 'list.php?type=' . urlencode($active)
                          : 'list.php';

            // Menüpunkte als [href, label, key, icon, optionaler aktiver Schlüssel]
            $navGroups = [
                'nav.section.overview' => [
                    ['index.php', L('nav.home'), 'home', ui_icon('home')],
                ],
                'nav.section.research' => [
                    ['tree.php',                    L('nav.tree'),    'tree',   ui_icon('tree')],
                    ['list.php?type=people&tabs=0', L('type.people'), 'people', ui_icon('people')],
                    ['map.php',                     L('nav.map'),     'map',    ui_icon('map')],
                    [$listHref,                     L('nav.lists'),   'listen', ui_icon('list'), $listActive],
                ],
                'nav.section.plan' => [
                    ['reports.php', L('nav.reports'), 'reports', ui_icon('reports')],
                ],
                'nav.section.manage' => [],
            ];
            if (!is_privacy_restricted()) {
                // DNA-Daten sind genetische Daten: nur fuer admin/editor/viewer
                $navGroups['nav.section.research'][] = ['dna.php', L('nav.dna'), 'dna', ui_icon('dna')];
            }

            if (!$shareVisitor) {
                $navGroups['nav.section.overview'][] = ['blog.php', L('nav.blog'), 'blog', ui_icon('blog')];
                if (!is_privacy_restricted()) {
                    $navGroups['nav.section.plan'][] = ['verlauf.php', L('nav.history'), 'recent', ui_icon('history')];
                }
                $navGroups['nav.section.plan'][] = ['bookmarks.php', L('nav.bookmarks'), 'bookmarks', ui_icon('bookmarks')];
                $navGroups['nav.section.plan'][] = ['tasks.php', L('nav.tasks'), 'tasks', ui_icon('tasks')];
                if (!is_privacy_restricted()) {
                    $navGroups['nav.section.plan'][] = ['quality.php', L('nav.quality'), 'quality', ui_icon('reports')];
                    $navGroups['nav.section.manage'][] = ['importexport.php', L('nav.import_export'), 'importexport', ui_icon('importexport')];
                }
                $navGroups['nav.section.manage'][] = ['trash.php', L('nav.trash'), 'trash', ui_icon('trash')];
                if (($user['role'] ?? '') === 'admin') {
                    $navGroups['nav.section.manage'][] = ['admin.php', L('nav.administration'), 'admin', ui_icon('admin')];
                }
            }

            foreach ($navGroups as $headingKey => $items) {
                if (!$items) {
                    continue;
                }
                echo '<div class="section">' . e(L($headingKey)) . '</div>';
                foreach ($items as $item) {
                    nav_link($item[0], $item[1], $item[2], $item[4] ?? $active, $item[3]);
                }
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
                         decoding="async" data-hide-on-error="1">
                <?php else: ?>
                    <img id="lang-flag" class="lang-flag u-display-none" src="" width="18" height="12" alt="" decoding="async">
                <?php endif; ?>
                <select class="lang-select" aria-label="<?= e(L('nav.language')) ?>"
                        data-lang-switch="1" data-flag="lang-flag" data-back="<?= e($backEnc) ?>">
                    <?php foreach (lang_available() as $code => $name): ?>
                        <option value="<?= e($code) ?>"<?= $code === $curLang ? ' selected' : '' ?>><?= e($name) ?></option>
                    <?php endforeach; ?>
                </select>
            </span>
        </div>
        <div class="sidebar-footer sidebar-user">
            <?php if ($user !== null): ?>
                <?= e(L('common.logged_in_as')) ?> <strong><?= e($user['display_name'] ?: $user['username']) ?></strong><br>
                <a href="security.php"><?= e(L('security.menu')) ?></a> &middot;
                <a href="password.php"><?= e(L('common.change_password')) ?></a> &middot;
                <a href="logout.php"><?= e(L('common.logout')) ?></a>
            <?php else: ?>
                &#128274; <strong><?= e(L('privacy.share_access')) ?></strong><br>
                <?php $shareLink = share_link_current(); ?>
                <?php if ($shareLink !== null): ?>
                    <?= e(L('privacy.share_valid_until', fmt_datetime((string)$shareLink['expires_at']))) ?><br>
                <?php endif; ?>
                <a href="login.php"><?= e(L('common.login')) ?></a>
            <?php endif; ?>
        </div>
        <div class="sidebar-footer sidebar-version">
            <span class="app-version"><?= e(app_version_label()) ?></span>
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
        <?php if ($user === null && ($shareLinkBanner = share_link_current()) !== null): ?>
            <div class="card u-margin-bottom-12px u-font-size-13px privacy-share-banner">
                &#128274; <?= e(L('privacy.share_banner', fmt_datetime((string)$shareLinkBanner['expires_at']))) ?>
            </div>
        <?php elseif ($user !== null && is_privacy_restricted()): ?>
            <div class="card u-margin-bottom-12px u-font-size-13px privacy-share-banner">
                &#128274; <?= e(L('privacy.guest_banner')) ?>
            </div>
        <?php endif; ?>
