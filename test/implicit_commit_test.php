<?php
// Mikro-Test: Löst CREATE TABLE IF NOT EXISTS (Existing) ein implizites Commit aus?
require __DIR__ . '/../config.php';
$pdo = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET,
    DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

echo "Vorher inTransaction: " . var_export($pdo->inTransaction(), true) . "\n";
$pdo->beginTransaction();
echo "Nach beginTransaction: " . var_export($pdo->inTransaction(), true) . "\n";

// 1) CREATE TABLE IF NOT EXISTS auf vorhandene Tabelle
$pdo->exec('CREATE TABLE IF NOT EXISTS tags (
    id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
    gramps_id VARCHAR(20) NOT NULL,
    name      VARCHAR(100) NOT NULL,
    color     VARCHAR(20) NOT NULL DEFAULT \'\',
    PRIMARY KEY (id),
    UNIQUE KEY uq_gramps_id (gramps_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
echo "Nach CREATE TABLE IF NOT EXISTS (vorhanden): " . var_export($pdo->inTransaction(), true) . "\n";

// 2) SHOW TABLES / information_schema
$pdo->query('SHOW TABLES')->fetchAll();
echo "Nach SHOW TABLES: " . var_export($pdo->inTransaction(), true) . "\n";

// 3) INSERT
$pdo->exec("INSERT INTO tags (gramps_id, name) VALUES ('ZZ-TEST-IMPLICIT', 'xx')");
echo "Nach INSERT: " . var_export($pdo->inTransaction(), true) . "\n";

// 4) ALTER TABLE auf vorhandene Spalte (muss NICHT ausgefuehrt werden — nur DDL-Wirkung testen)
//    (ueberspringen: wuerde Schema aendern)

try {
    $pdo->commit();
    echo "Commit: OK\n";
} catch (Throwable $t) {
    echo "Commit FEHLER: " . $t->getMessage() . "\n";
}
$pdo->exec("DELETE FROM tags WHERE gramps_id = 'ZZ-TEST-IMPLICIT'");
echo "MySQL-Version: " . $pdo->query('SELECT VERSION()')->fetchColumn() . "\n";