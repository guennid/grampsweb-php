<?php
/**
 * Datenbank-Konfiguration fuer den Gramps-Web-Nachbau.
 * Werte an deine Umgebung anpassen (z. B. XAMPP-Standard).
 */
define('DB_HOST', '127.0.0.1');
define('DB_PORT', '3306');
define('DB_NAME', 'grampsweb');
define('DB_USER', 'root');
define('DB_PASS', '');          // XAMPP-Standard: leer
define('DB_CHARSET', 'utf8mb4');

define('SITE_NAME', 'Gramps Web');
define('PER_PAGE', 20);         // Eintraege pro Seite auf den Listenseiten

date_default_timezone_set('Europe/Berlin');