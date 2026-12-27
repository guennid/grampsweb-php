<?php
require __DIR__ . '/../includes/functions.php';
$pdo = db();
foreach ($pdo->query('SHOW TABLES') as $r) {
    $t = array_values($r)[0];
    echo str_pad($t, 28) . $pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn() . "\n";
}
