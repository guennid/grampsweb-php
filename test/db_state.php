<?php
require __DIR__ . '/../config.php';
$pdo = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET,
    DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

echo "families: ";
foreach ($pdo->query('SELECT id, gramps_id FROM families ORDER BY id') as $r) {
    echo "{$r['id']}({$r['gramps_id']}) ";
}
echo "\npeople (id, gramps_id): ";
foreach ($pdo->query('SELECT id, gramps_id FROM people ORDER BY id') as $r) {
    echo "{$r['id']}({$r['gramps_id']}) ";
}
echo "\nfamily_children: ";
foreach ($pdo->query('SELECT family_id, child_id FROM family_children ORDER BY family_id, child_id') as $r) {
    echo "({$r['family_id']},{$r['child_id']}) ";
}
echo "\nVerwaiste family_children:\n";
foreach ($pdo->query('SELECT fc.family_id, fc.child_id FROM family_children fc
                      WHERE fc.family_id NOT IN (SELECT id FROM families) OR fc.child_id NOT IN (SELECT id FROM people)') as $r) {
    echo "  ({$r['family_id']},{$r['child_id']})\n";
}
echo "TST-Reste: ";
foreach (['people', 'families', 'events', 'places', 'notes', 'tags', 'media'] as $t) {
    $c = (int)$pdo->query("SELECT COUNT(*) FROM `$t` WHERE gramps_id LIKE 'TST-%'")->fetchColumn();
    if ($c > 0) {
        echo "$t=$c ";
    }
}
echo "\n";