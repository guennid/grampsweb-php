<?php
/**
 * Startseite - Nachbau der Gramps-Web-Startseite:
 * Hauptperson, Jahrestage, zuletzt geaenderte Objekte,
 * neuester Blogeintrag und Statistik.
 */
require_once __DIR__ . '/includes/functions.php';
require_login();

// --- Hauptperson ---------------------------------------------------
$main = db()->query(
    'SELECT * FROM people WHERE is_main = 1 LIMIT 1'
)->fetch()
   ?? db()->query('SELECT * FROM people ORDER BY id LIMIT 1')->fetch();

// --- Jahrestage: heute Geburtstag oder Todestag ---------------------
// Performance: MONTH()/DAY() statt DATE_FORMAT() pro Zeile und Ausgabe
// auf die ersten 100 Eintraege begrenzt (am 01.01. sind es ~9.700).
$today_md    = date('m-d');
$today_month = (int)date('n');
$today_day   = (int)date('j');
$anniv_where = "(birth_date IS NOT NULL AND MONTH(birth_date) = ? AND DAY(birth_date) = ?)
             OR (death_date IS NOT NULL AND MONTH(death_date) = ? AND DAY(death_date) = ?)";
$anniv_limit = 100;
$stmt = db()->prepare('SELECT COUNT(*) FROM people WHERE ' . $anniv_where);
$stmt->execute([$today_month, $today_day, $today_month, $today_day]);
$anniv_total = (int)$stmt->fetchColumn();
$anniversaries = [];
if ($anniv_total > 0) {
    $stmt = db()->prepare(
        'SELECT given_name, surname, prefix,
                birth_date, death_date, birth_place, death_place
           FROM people
          WHERE ' . $anniv_where . '
          ORDER BY birth_date
          LIMIT ' . $anniv_limit
    );
    $stmt->execute([$today_month, $today_day, $today_month, $today_day]);
    $anniversaries = $stmt->fetchAll();
}

// --- Zuletzt geaenderte Objekte -------------------------------------
$recent = db()->query(
    'SELECT * FROM changes ORDER BY changed_at DESC LIMIT 8'
)->fetchAll();

// --- Neuester Blogeintrag -------------------------------------------
$latest_post = db()->query(
    'SELECT * FROM blog_posts ORDER BY published_at DESC LIMIT 1'
)->fetch();

// --- Statistik -------------------------------------------------------
$stats = [];
foreach (list_types() as $key => $cfg) {
    $stats[$key] = [
        'label' => $cfg['title'],
        'count' => (int) db()->query('SELECT COUNT(*) c FROM ' . $cfg['table'])->fetch()['c'],
    ];
}

$page_title = L('nav.home');
$active     = 'home';
include __DIR__ . '/includes/header.php';
?>

<div class="card">
    <h3><?= e(L('index.welcome')) ?></h3>
    <p style="margin:0;color:var(--text-dim)">
        <?= e(L('index.intro')) ?>
        <strong><?= e(current_user()['display_name'] ?: current_user()['username']) ?></strong>.
    </p>
</div>

<div class="grid">

    <!-- Hauptperson -->
    <div class="card">
        <h3><?= e(L('index.main_person')) ?></h3>
        <?php if ($main): ?>
            <p style="margin:0 0 4px;font-size:17px;font-weight:500">
                <?= e(trim($main['prefix'] . ' ' . $main['given_name'] . ' ' . $main['surname'])) ?>
            </p>
            <p style="margin:0;color:var(--text-dim);font-size:13px">
                <?php if ($main['birth_date']): ?>
                    <?= e(L('col.birth')) ?>: <?= e(fmt_date($main['birth_date'])) ?>
                    <?= $main['birth_place'] ? ' · ' . e($main['birth_place']) : '' ?><br>
                <?php endif; ?>
                <?php if ($main['death_date']): ?>
                    <?= e(L('col.death')) ?>: <?= e(fmt_date($main['death_date'])) ?>
                    <?= $main['death_place'] ? ' · ' . e($main['death_place']) : '' ?>
                <?php endif; ?>
            </p>
            <p style="margin:12px 0 0">
                <a class="btn btn-outline" href="list.php?type=people"><?= e(L('index.view_people')) ?></a>
            </p>
        <?php else: ?>
            <p style="color:var(--text-dim)"><?= e(L('index.no_main')) ?></p>
        <?php endif; ?>
    </div>

    <!-- Jahrestage -->
    <div class="card">
        <h3><?= e(L('index.anniversaries')) ?></h3>
        <?php if ($anniversaries): ?>
            <ul class="item-list">
            <?php foreach ($anniversaries as $a):
                $name = trim($a['prefix'] . ' ' . $a['given_name'] . ' ' . $a['surname']);
                $is_bday = $a['birth_date'] && date('m-d', strtotime($a['birth_date'])) === $today_md;
                $years = (int)date('Y') - (int)date('Y', strtotime($is_bday ? $a['birth_date'] : $a['death_date']));
            ?>
                <li>
                    <span class="badge"><?= $years ?></span>
                    <span class="item-main">
                        <span class="item-title"><?= e($is_bday ? L('col.birth') : L('col.death')) ?> - <?= e($name) ?></span><br>
                        <span class="item-sub">
                            <?= e(L('index.years_ago', (string)$years)) ?>
                            (<?= e(fmt_date($is_bday ? $a['birth_date'] : $a['death_date'])) ?>)
                            <?= $is_bday && $a['birth_place'] ? ' · ' . e($a['birth_place']) : '' ?>
                            <?= !$is_bday && $a['death_place'] ? ' · ' . e($a['death_place']) : '' ?>
                        </span>
                    </span>
                </li>
            <?php endforeach; ?>
            </ul>
            <?php if ($anniv_total > count($anniversaries)): ?>
                <p class="item-sub" style="margin:8px 0 0">
                    <?= e(L('index.anniversaries_more', number_format($anniv_total - count($anniversaries), 0, ',', '.'))) ?>
                </p>
            <?php endif; ?>
        <?php else: ?>
            <p style="color:var(--text-dim)"><?= e(L('index.no_anniversaries')) ?></p>
        <?php endif; ?>
    </div>

    <!-- Zuletzt geaenderte Objekte -->
    <div class="card">
        <h3><?= e(L('index.recent_changes')) ?></h3>
        <?php if ($recent): ?>
            <ul class="item-list">
            <?php foreach ($recent as $r): ?>
                <li>
                    <span class="item-main">
                        <span class="item-title"><?= e($r['object_type']) ?>: <?= e($r['label']) ?></span><br>
                        <span class="item-sub"><?= e(L('index.changed_by')) ?> <?= e($r['changed_by']) ?></span>
                    </span>
                    <span class="item-time"><?= e(fmt_ago($r['changed_at'])) ?></span>
                </li>
            <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p style="color:var(--text-dim)"><?= e(L('index.no_changes')) ?></p>
        <?php endif; ?>
    </div>

    <!-- Neuester Blogeintrag + Statistik -->
    <div>
        <div class="card">
            <h3><?= e(L('index.latest_blog')) ?></h3>
            <?php if ($latest_post): ?>
                <p style="margin:0;font-weight:500">
                    <a href="blog_post.php?id=<?= (int)$latest_post['id'] ?>"><?= e($latest_post['title']) ?></a>
                </p>
                <p style="margin:4px 0 0;font-size:12px;color:var(--text-dim)">
                    <?= e(date(L('index.date_long'), strtotime($latest_post['published_at']))) ?>
                </p>
            <?php else: ?>
                <p style="color:var(--text-dim)"><?= e(L('index.no_blog')) ?></p>
            <?php endif; ?>
        </div>

        <div class="card">
            <h3><?= e(L('index.statistics')) ?></h3>
            <table class="stats">
                <?php foreach ($stats as $key => $row): ?>
                    <tr>
                        <td><a href="list.php?type=<?= e($key) ?>"><?= e($row['label']) ?></a></td>
                        <td class="num"><?= number_format($row['count'], 0, ',', '.') ?></td>
                    </tr>
                <?php endforeach; ?>
            </table>
        </div>
    </div>

</div>

<?php include __DIR__ . '/includes/footer.php'; ?>