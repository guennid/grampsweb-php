<?php
// Temporaerer Benutzer fuer die Python-Plugin-Simulation (plugin_sim.py).
// Aufruf: php tmp_user.php create|delete
require_once __DIR__ . '/../config.php';

$action = $argv[1] ?? 'create';
$pdo = new PDO(
    'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET,
    DB_USER,
    DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
if ($action === 'create') {
    $pdo->prepare(
        'INSERT INTO users (username, password_hash, display_name, role)
         VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash), role = VALUES(role)'
    )->execute(['ws_pytest', password_hash('PyTest!234', PASSWORD_DEFAULT), 'Py-Test', 'admin']);
    echo "Benutzer ws_pytest angelegt\n";
} else {
    $n = $pdo->exec('DELETE FROM users WHERE username = \'ws_pytest\'');
    echo "Benutzer ws_pytest geloescht ($n)\n";
}