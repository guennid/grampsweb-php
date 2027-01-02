# Deployment und Betrieb

Diese Anleitung beschreibt Installation, Aktualisierung, Absicherung und
laufenden Betrieb des Gramps-Web-Nachbaus (PHP/MySQL).

## 1. Voraussetzungen

- **PHP 7.4 bis 8.5** (CI-getestet mit PHP 7.4 und 8.2–8.5; die Codebasis bleibt PHP-7.4-kompatibel)
  ausgelegt, Polyfills für `str_contains`, `str_starts_with`, `str_ends_with`
  stehen in `includes/functions.php`).
  Benötigte Erweiterungen: `pdo_mysql`, `mbstring`, `zlib`, `fileinfo`
  (Medien-Upload), `xmlreader` (XML/GEDCOM-Import); `zip` nur für `.gpkg`-Pakete.
  Optional `gd` oder `imagick` für Vorschaubilder (sonst Original-Fallback).
- **MySQL/MariaDB** (getestet mit MariaDB 10.4 unter XAMPP). Empfehlung für
  Produktion: eigenes Datenbankkonto mit Rechten nur auf die App-Datenbank.
- **Webserver** mit PHP-Unterstützung (Apache/XAMPP oder vergleichbar).
  `.htaccess`-Dateien schützen `includes/`, `sql/`, `test/`, `docs/` und
  `assets/media/`; bei Nginx müssen entsprechende `location`-Sperren gesetzt
  werden.
- Schreibrechte des Webserver-Benutzers auf `assets/media/` und (falls
  vorhanden) `includes/` für `websync_jwt.key`; `config.db.php` nur lesbar.

## 2. Installation

1. Projektordner in das Webroot kopieren (z. B. `C:\xampp\htdocs\grampsweb-php`).
2. Optional `config.db.php` anpassen (Vorlage wird vom Installer erzeugt:
   `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`).
3. `install.php` im Browser aufrufen, Datenbank und Admin-Konto anlegen
   (Passwortregeln: mind. 12 Zeichen, Groß-/Kleinbuchstaben, Ziffer,
   Sonderzeichen; im Admin-Bereich änderbar).
4. **Nach der Installation `install.php` löschen oder per Webserver sperren.**
   Für die Paket-Installation bleibt der Assistent Bestandteil des Pakets.
5. Optional `sql/sample_data.sql` einspielen (Demo-Daten, nicht vom Installer
   geladen).
6. Anmelden über `login.php`; unter **Verwaltung → Import/Export** Daten
   importieren.

**Paket-Installation (Beta):** Fertige Installations-ZIPs stellt der
GitHub-Actions-Workflow `.github/workflows/release.yml` nach jedem
erfolgreichen CI-Lauf auf `main` im Release **„Beta“** bereit
(`grampsweb-php-beta.zip` sowie versionierte Dateien mit Build-Nummer und
`.sha256`-Prüfsummen). Die Version steht in `VERSION`, die Build-Nummer wird
automatisch vergeben; beide werden in der Seitenleiste, auf der Anmeldeseite
und im Systemstatus angezeigt.

Das Basisschema umfasst 55 Tabellen (`sql/schema.sql`); der Installer führt über
`includes/install_lib.php` (`install_apply_schema()`) zusätzlich `GrampsImporter::ensureSchema()`
und die Modul-Migrationen (`dna_ensure_schema()`, `ws_ensure_schema()`,
`share_ensure_schema()`, `trash_ensure_schema()`, `merge_ensure_schema()`,
`app_errors_ensure_schema()`, `housekeeping_ensure_schema()`, `security_ensure_schema()`,
`mail_ensure_schema()`, `tasks_ensure_schema()`, `media_ensure_ocr_schema()`) aus,
sodass eine frische Installation 60 Tabellen enthält. Geprüft werden die zentralen
Tabellen, die neuen Spalten (Benutzer-E-Mail/2FA, Aufgabenpriorität/-erinnerung,
Medien-OCR) sowie `people.name_key` samt Index. Die DNA-Tabellen (`dna_tests`,
`dna_matches`, `dna_segments`), Sicherheits-/Mail-Tabellen (`user_sessions`,
`login_history`, `password_resets`, `mail_queue`) und WebSync-Tabellen
(`sync_tasks`, `sync_conflicts`) werden auch in bestehenden Installationen idempotent
angelegt; `person_id` der DNA-Tabellen wird beim Löschen einer Person auf `NULL`
gesetzt (Papierkorb-Restore stellt die Verknüpfung wieder her). Der Installer kann
optional eine E-Mail-Adresse für das Administratorkonto erfassen (für Passwort-Reset).
Die Spalte `people.name_key` samt Index `idx_people_name_key` und Backfill legt
`people_ensure_name_key()` automatisch an (aufgerufen von der Dublettenseite,
beim Import und beim Bearbeiten von Personen).

## 3. Webserver, HTTPS und Sicherheitsheader

- Die App setzt zentrale Header in `includes/functions.php`:
  `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`,
  `Permissions-Policy`, `X-XSS-Protection: 0` sowie eine **strikte CSP ohne
  `unsafe-inline`**:
  `script-src 'self'`, `style-src 'self'`, `script-src-attr 'none'`,
  `style-src-attr 'none'`, `object-src 'none'`, `frame-ancestors 'self'`.
  Inline-Skripte, Inline-Event-Handler und Inline-Styles sind damit unzulässig;
  dynamische Styles laufen über `data-css` + `assets/js/site.js` (CSSOM).
  Für die interaktive Landkarte erlaubt `img-src` zusätzlich ausschließlich die
  OpenStreetMap-Kachelserver (`https://tile.openstreetmap.org` und
  `https://*.tile.openstreetmap.org`); Leaflet und MarkerCluster liegen lokal
  unter `assets/vendor/leaflet/` (keine CDN-Abhängigkeit). Beim Aufruf der
  Karte lädt der Browser Kacheln direkt von OpenStreetMap. Soll das vermieden
  werden, kann der Tile-Layer in `assets/js/map.js` auf einen eigenen
  Tile-Server umgestellt und `img-src` in `includes/functions.php` angepasst
  werden.
- **HTTPS** wird dringend empfohlen (HSTS wird bei HTTPS automatisch gesetzt).
  Bei Reverse Proxy `X-Forwarded-Proto: https` durchreichen; Session-Cookies
  erhalten dann automatisch das `Secure`-Flag.
- **Medien** liegen in `assets/media/` und sind per `.htaccess` gesperrt;
  Auslieferung nur angemeldet (bzw. über gültige Lese-Links) über
  `media_file.php` (Cache/ETag/Range). Vorschaubilder werden bei aktivem GD
  oder Imagick nach `.thumbs/` gecacht; ohne Erweiterung wird die Originaldatei
  ausgeliefert. Der Ordner `.thumbs/` wird wie die Medien gesichert und von
  `media_cleanup_orphans()` mit aufgeräumt.
  **Optionaler Webserver-Offload:** Nach der Rechteprüfung kann Apache/nginx
  die Bytes selbst senden (PHP-Fallback bleibt Standard). In `config.db.php`
  oder per Umgebungsvariable setzen:
  - Apache `mod_xsendfile`: `APP_MEDIA_OFFLOAD` / `GRAMPS_MEDIA_OFFLOAD` =
    `x-sendfile` (Header `X-Sendfile: /absoluter/pfad`). Apache-Konfiguration:
    `XSendFile On`, `XSendFilePath /pfad/zu/grampsweb-php/assets/media`.
  - nginx: `APP_MEDIA_OFFLOAD` / `GRAMPS_MEDIA_OFFLOAD` =
    `x-accel-redirect` und `APP_MEDIA_ACCEL_PREFIX` /
    `GRAMPS_MEDIA_ACCEL_PREFIX` = `/_media/` (interner URI-Prefix). Dazu in
    nginx einen **internen** Location-Block anlegen:
    `location ^~ /_media/ { internal; alias /pfad/zu/grampsweb-php/assets/media/; }`.
  Ohne Konfiguration oder bei fehlender Voraussetzung (z. B. leerer Nginx-
  Präfix, Datei außerhalb von `assets/media/`) streamt `media_file.php` wie
  bisher per PHP. Range-Requests (HTTP 206) werden immer von PHP bedient.
  Der Offload muss nach Konfigurationsänderung mit einem Medienabruf geprüft
  werden; `assets/media/` bleibt in jedem Fall direkt gesperrt.
- **Geschützte Bereiche:** Die DNA-Verwaltung (`dna.php` und Folgeseiten)
  enthält genetische Daten und ist nur für `admin`, `editor` und `viewer`
  sichtbar; Gäste und öffentliche Lese-Links haben keinen Zugriff.
- **Produktionsmodus:** `APP_ENV=production` ist Standard (optional
  `GRAMPS_APP_ENV=development` nur lokal). Damit bleiben `display_errors` und
  `display_startup_errors` aus; Fehler landen zentral in `app_errors` und in
  der rotierenden Datei `logs/error.log` (max. 1 MB, 5 Backups; DB-Rotation
  nach 90 Tagen bzw. 2000 Einträgen). Der Ordner `logs/` muss für den
  Webserver beschreibbar und per `.htaccess` gesperrt sein; abweichender Pfad
  über `GRAMPS_LOG_DIR`.
- **Saubere Fehlerseiten:** Die Root-`.htaccess` setzt
  `ErrorDocument 403/404/500` auf `error.php?code=…`; bei einem anderen
  Unterordner als `/grampsweb-php/` die Pfade in `.htaccess` anpassen.
  Alternativ können Sie die `ErrorDocument`-Zeilen in die Serverkonfiguration
  übernehmen. Unbehandelte Fehler liefern eine generische 500-Seite (API: JSON).
- **Produktions-Checkliste:** Nach der Installation `install.php` löschen bzw.
  sperren, HTTPS mit Weiterleitung von HTTP aktivieren (HSTS setzt die App
  automatisch), `APP_ENV=production` belassen und im Admin-Systemstatus unter
  „Produktionshinweise“ alle Punkte auf OK prüfen.
- Keine externen Fonts, Skripte oder CDNs einbinden (CSP und Datenschutz);
  einzige Ausnahme sind die OpenStreetMap-Kartenkacheln der Landkarte.

## 4. Cron und Hintergrundprozesse

- **Import-Worker:** Auf Shared Hosting ohne Hintergrundprozesse minütlich per
  Cron aufrufen:
  ```
  * * * * * php /pfad/zu/grampsweb-php/import_worker_cron.php
  ```
  Der Worker übernimmt den ältesten wartenden Import-Job; `import_worker.php`
  kann alternativ direkt gestartet werden. Beide schreiben
  `import_worker_last_run` und `import_worker_last_mode` in `settings`.
- **Status prüfen:** `admin.php?section=system` zeigt wartende/laufende/
  fehlgeschlagene Jobs, Worker-Heartbeat, PHP/Extensions, DB-Größe,
  Medien-Waisen (Prüfung mit „Waisen löschen“-Button; optional vorherige
  Verschiebung in einen geschützten Backup-Ordner unter `logs/media-waisen-…`)
  und das Fehlerlog (`app_errors`).
- **WebSync ohne Cron/exec (shared-hosting-tauglich):** Die WebSync-Aufgaben-
  warteschlange (`sync_tasks`) wird rein über HTTP-Abrufe kooperativ abgearbeitet:
  Große Transaktionen mit `background=1` liefern HTTP 202 mit Task-Referenz; jeder
  `GET /api/tasks/{id}` verarbeitet den nächsten Chunk (20 Elemente) in eigener
  DB-Transaktion und setzt nach einem Abbruch am gespeicherten Fortschritt fort.
  Fehlgeschlagene Aufgaben lassen sich per `POST /api/tasks/{id}/resume` fortsetzen.
  Der eigene JSON-Lines-Export streamt unter `/exporters/ndjson/file` ohne Cron und ohne
  dauerhafte Exportdateien; `/exporters/jsonl/file` antwortet absichtlich mit 404, damit das
  Gramps-WebSync-Plugin auf den vollständigen Gramps-XML-Export zurückfällt (es erwartet unter
  `jsonl` native Gramps-JSON-Objekte).
  Konflikte landen im Protokoll `sync_conflicts` (API `GET /api/transactions/conflicts`).
- **Health-Endpunkt:** `GET health.php` liefert ohne Login JSON mit
  `status: ok|error`, `checks.database`, `checks.schema`, `checks.media_dir`
  und HTTP 200 bzw. 503 – ideal für Monitoring/Uptime-Checks.

## 5. Backups und Housekeeping

- **Nächtliches Backup:** `mysqldump` der Datenbank + `assets/media/` +
  `config.db.php` (und ggf. `includes/websync_jwt.key` für bestehende
  WebSync-Tokens). Backups versionieren/rotieren (z. B. 7 täglich, 4 wöchentlich,
  6 monatlich) und regelmäßig einen **Restore-Test** durchführen.
- **Housekeeping:** alte `login_attempts`, abgeschlossene `import_jobs`,
  `changes`-Einträge und `app_errors` bei Bedarf archivieren/leeren
  (Fehlerlog-Leeren im Admin-Systemstatus; Papierkorb endgültig leeren).
  Abgeschlossene WebSync-Aufgaben (`sync_tasks`) werden nach 14 Tagen automatisch
  aufgeräumt; das Konfliktprotokoll (`sync_conflicts`) bleibt für die Nachvoll-
  ziehung erhalten und kann bei Bedarf geleert werden.
- **Medien-Waisen:** Im Systemstatus prüfen und über **„Waisen löschen“**
  aufräumen (Standard mit Backup-Verschiebung nach `logs/media-waisen-…`,
  optional direkt); manuelles Aufräumen über `media_cleanup_orphans(PDO $pdo, ?string $dir = null, array $opts = [])`
  mit `dry_run`, `backup_dir` oder `keep` – vorher Backup.

## 6. Aktualisierung (Deployment)

1. Backup erstellen (siehe oben).
2. Neue Dateien einspielen; `config.db.php` und `assets/media/` nicht
   überschreiben.
3. Schema-Änderungen laufen idempotent über `GrampsImporter::ensureSchema()`
   (z. B. beim ersten Import/WebSync). Alternativ `install.php` bzw. die
   Schema-Migration erneut ausführen.
4. `php test/lint.php`, `vendor/bin/phpstan analyse` und
   `php test/run_tests.php` ausführen (siehe `docs/CODING_STANDARDS.md`);
   `GET health.php` prüfen, unter `admin.php?section=system`
   Fehlerlog/Medien prüfen.
5. `test/` gehört nicht in die Live-Webroot; im Repo schützt `test/.htaccess`
   den Zugriff. `install.php` nach der Installation entfernen/sperren.

## 7. Betriebshinweise und Tuning

- **PHP/DB tunen:** OPcache aktivieren, InnoDB-Bufferpool auf 25-50 % des RAM
  setzen, Slow-Query-Log bei Bedarf einschalten. Nach Updates einmal
  `GrampsImporter::ensureSchema()` (z. B. über einen Import oder `install.php`)
  laufen lassen, damit neue Performance- und FULLTEXT-Indizes angelegt werden;
  die Suchindizes (`ft_notes_search`, `ft_citations_search`, `ft_sources_search`,
  `ft_places_search`, `ft_place_alt_names_name`, `ft_media_search`) werden
  zusätzlich beim ersten Suchaufruf automatisch ergänzt. Auf MariaDB/MySQL
  unterstützt InnoDB FULLTEXT standardmäßig ab 3 Zeichen Tokengröße (die App
  nutzt FULLTEXT für reine Buchstaben-Tokens ab 4 Zeichen; kurze Begriffe,
  Gramps-IDs und Sonderzeichen nutzen weiterhin LIKE).
- **Upload-/Importgrenzen:** `upload_max_filesize`, `post_max_size`,
  `max_execution_time` und `memory_limit` in `php.ini` passend wählen; die App
  zeigt die Grenzen im Import-/Upload-Bereich an.
- **Medienordner:** keine ausführbaren Skripte in `assets/media/` ablegen;
  `.htaccess` dort nicht entfernen.
- **Rollen und DSGVO:** `viewer` darf nur lesen und sieht alle Daten;
  `guest` sieht keine Daten lebender Personen (kein Export, kein WebSync).
  Öffentliche Lese-Links werden unter **Administration → Freigaben** mit
  Ablaufdatum erstellt, nur als SHA-256-Hash gespeichert und können jederzeit
  widerrufen werden; sie sind wie Gäste schreibgeschützt und maskiert.
- **Sprachen:** Deutsch, Englisch, Italienisch, Französisch und Spanisch;
  Standardsprache im Admin-Bereich (`admin.php?section=einstellungen`) wählbar.
  Der Installer (`install.php`) bietet dieselbe Sprachwahl bereits im ersten
  Schritt an, übernimmt die gewählte Sprache als Website-Standardsprache und
  speichert sie am neu angelegten Administratorkonto (`users.lang`).
  Neue UI-Texte immer in allen fünf Sprachdateien (`lang/de.php`, `lang/en.php`,
  `lang/it.php`, `lang/fr.php`, `lang/es.php`) pflegen; Platzhalter (`%s`/`%d`)
  und HTML-Auszeichnungen unverändert übernehmen. Die Admin-Übersicht
  **Administration → Übersetzungen** (`admin.php?section=sprachen`) prüft
  Abdeckung, fehlende/überzählige Schlüssel, Platzhalter, Pluralformen sowie
  Datums-/Pluralregeln je Sprache; `php test/lang_test.php` automatisiert dies.
  Datums- und Pluralformate werden zentral in `includes/functions.php`
  (`fmt_date`, `fmt_datetime`, `fmt_date_long`, `Lp`) verwaltet.
- **Übersetzungen aktualisieren:** Nach dem Bearbeiten einer Sprachdatei
  `php -l lang/<code>.php` und `php test/lang_test.php` ausführen und die
  Datei in die Live-Webroot synchronisieren. Fehlende Schlüssel werden zur
  Laufzeit über Englisch/Deutsch aufgefangen; die Admin-Seite zeigt sie an.
- **Backups und Housekeeping:** In `admin.php?section=system` (Karte
  „Backups und Housekeeping“) erstellt der Button „Backup jetzt erstellen“
  ein vollständiges Backup aus Datenbank-Dump (`database.sql.gz`, reiner
  PHP-Dump ohne `exec`/`mysqldump`), `assets/media/` (ohne `.thumbs`) und
  Konfiguration (`config.php`, `config.db.php`, `.htaccess`,
  `includes/websync_jwt.key`, falls vorhanden) als ZIP mit `manifest.json`
  und SHA-256-Prüfsummen. Die Dateien liegen geschützt unter
  `logs/backups/` (`APP_BACKUP_DIR` bzw. `GRAMPS_BACKUP_DIR` änderbar; eigener
  `.htaccess`-Schutz) und werden **nur** über den Admin-Button in der
  Backup-Liste heruntergeladen (`backup_download.php`, POST + CSRF, nur
  Rolle `admin`). Es gibt keinen öffentlichen Direktlink.
- **Restore-Test:** Nach jeder Erstellung und per Button „Restore-Test“ wird
  das Archiv geprüft: ZIP-Struktur, Manifest, vollständiges Entpacken und
  Validieren des SQL-Dumps (Header, Tabellenliste, Abschlussmarke, SHA-256),
  Konfigurations-/Medien-Prüfsummen und Tabellenanzahl – ohne die Datenbank
  zu verändern. Für einen echten Restore das ZIP entpacken,
  `database.sql.gz` mit `gunzip` entpacken und z. B. per
  `mysql -u USER -p DBNAME < database.sql` in eine leere Datenbank
  importieren sowie `assets/media/` und die Konfigurationsdateien
  zurückkopieren.
- **Rotation und Automatik:** Pro Lauf werden nur die neuesten `backup_keep`
  Backups behalten (Standard 7, 1–60 im Admin-Bereich einstellbar). Die
  Option „Automatisch jede Nacht (Backup + Housekeeping + Restore-Test)“ ist
  standardmäßig deaktiviert. Aktiviert läuft sie ohne Cron einmal pro Tag
  beim ersten Admin-Aufruf (GET), alternativ per Cron:
  `php /pfad/zur/website/backup_cron.php` (beachtet die Option und den
  Tagesvermerk; `--force` erzwingt einen Lauf). Der Lauf setzt
  `set_time_limit(0)`; bei sehr großen Datenbanken genügend PHP-Laufzeit
  und Speicherplatz im Backup-Ordner vorsehen.
- **Cache und Wartung:** Dateicache liegt geschützt unter `logs/cache/`
  (`APP_CACHE_DIR` bzw. `GRAMPS_CACHE_DIR`); er wird bei Datenänderungen
  automatisch geleert. `/tmp`-/Session-Hygiene, Import-Temp-Bereinigung,
  wöchentliche `ANALYZE`/`OPTIMIZE`-Wartung sowie die Reparatur abgeleiteter
  Tabellen sind über das Housekeeping und das CLI-Werkzeug
  `php maintenance_rebuild.php [--audit|--rebuild|--db-maintenance|--sessions|--temp-cleanup|--warm-thumbs|--all] [--json]`
  verfügbar. Performance-Messläufe: `php benchmark.php --json [--repeat=3]`
  (optional `GRAMPS_BENCH_BUDGET_MS`). Im Entwicklungsmodus
  (`APP_ENV=development` oder `GRAMPS_PERF=1`) zeigt der Footer einen
  HTML-Kommentar mit Dauer/Queries/Speicher; in Produktion ist das aus.
- **Housekeeping:** „Housekeeping jetzt ausführen“ (bzw. der nächtliche Lauf)
  verschiebt alte Einträge in die Archivtabellen `login_attempts_archive`,
  `import_jobs_archive` und `changes_archive` (Standard: 30 / 90 / 365 Tage,
  einstellbar; Schema enthält 60 Tabellen inkl. Modultabellen). Bei `import_jobs` werden nur
  status `done`/`failed` verschoben; wartende/laufende Jobs bleiben erhalten,
  zugehörige Temp-Dateien in `import_jobs_dir()` werden entfernt. Die
  Archivtabellen sind Teil des DB-Dumps und werden mitgesichert.

## 8. Fehlersuche WebSync

- **Geschlecht:** Das Plugin sendet Gramps-Konstanten `0` = weiblich,
  `1` = männlich, `2` = unbekannt; der Server speichert `F`/`M`/`U`.
- **Medienverweise:** `media_list` wird bei Personen, Familien, Ereignissen,
  Orten, Quellen, Zitaten und Archiven übertragen (`object_objrefs`).
- **Logs:** Fehlgeschlagene Sync-Transaktionen landen in `app_errors` und im
  Admin-Systemstatus. Tokens werden in `sync_tokens` verwaltet; das
  Signiergeheimnis liegt in `includes/websync_jwt.key` (nicht weitergeben).
- **Tests:** Automatisierte Suite und CI siehe `docs/CODING_STANDARDS.md`
  (`php test/lint.php`, `vendor/bin/phpstan analyse`,
  `php test/run_tests.php`). Der WebSync-Test (`test/websync_test.php`) prüft
  HTTP + DB-Zustand, nutzt `GRAMPS_TEST_BASE` (Standard:
  `http://localhost/grampsweb-php/`) und räumt seine `TST-`Objekte selbst auf.
  Für Testläufe können `GRAMPS_TEST_DB_*` und `GRAMPS_TEST_MEDIA_DIR` gesetzt
  werden; im Normalbetrieb bleiben diese Variablen ungesetzt.
  `python test/plugin_sim.py` simuliert das Plugin (Testkonto `ws_pytest`).
