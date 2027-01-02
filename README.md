# Gramps-Web-Nachbau in PHP + MySQL

Ein PHP/MySQL-Nachbau der Weboberfläche von [Gramps Web](https://demo.grampsweb.org/)
(Startseite, Listen, Detailseiten, Stammbaum, Import/Export und WebSync).
Bewusst ohne Framework: reines PHP mit PDO, damit es auf jedem beliebigen
Webspace oder mit XAMPP/LAMP läuft.

## Umgesetzter Umfang (Stand: Januar 2027)

| Bereich | Status |
|---|---|
| Login / Logout / Passwort ändern (Sitzung mit gehärteten Cookies, `password_hash`) | ✅ |
| Registrierung (standardmäßig deaktiviert, im Admin-Bereich freischaltbar) | ✅ `register.php` |
| Startseite (Hauptperson, Jahrestage, zuletzt geändert, Blog, Statistik) | ✅ |
| Listen mit Suche, Sortierung und Blättern: Personen, Familien, Ereignisse, Orte, Quellen, Zitate, Archive, Notizen, Medien | ✅ `list.php?type=…` |
| **Erweiterte Suche & globale Suche (Strg+K):** alle 9 Objekttypen, Filter nach Ort, Zeitraum, Tag und Quelle, gespeicherte Suchen je Benutzer; **FULLTEXT-Suche** für Personennamen, Notizen, Zitate, Quellen, Orte und Medien-OCR (Prefix, Umlaut-Varianten) | ✅ `search.php`, `search_suggest.php`, `includes/search_lib.php` |
| **Performance in Listen/Detailseiten:** zusätzliche Indizes (Namen, Daten, Orte), aggregierte Sortierungen ohne korrelierte Subqueries, gebündelte Abfragen statt N+1, Lazy-Loading (`loading="lazy"`, `decoding="async"`) mit festen Bildmaßen | ✅ `list.php`, `note.php`, `family.php`, `bookmarks.php`, `tasks.php`, `includes/search_lib.php` |
| Detailseiten für alle 9 Objekttypen inkl. Verknüpfungen, Medien, Quellen, Notizen, Attributen und Tags | ✅ `person.php`, `family.php`, `event.php`, `place.php`, `source.php`, `media.php`, `citation.php`, `repository.php`, `note.php` |
| Bearbeiten/Anlegen/Löschen aller Objekttypen (nur Redakteure/Admins), Änderungsprotokoll | ✅ `edit.php`, `delete.php`, `includes/crud_form.php` |
| **Papierkorb** je Benutzer; Admins sehen und verwalten alle Benutzer (Filter, Wiederherstellen, endgültig löschen) | ✅ `trash.php`, `includes/trash_lib.php` |
| **Dubletten & Merge** für Personen/Familien/Orte: Vergleich, Feldwahl, Vorschau, vollständiges Rückgängigmachen, Merge-Verlauf; je Dubletten-Gruppe eine aufklappbare Vergleichstabelle mit Eltern, Kindern und allen Ereignissen aller Personen nebeneinander (gebündelt geladen); Einstieg über das Datenqualitätszentrum (`quality.php`) | ✅ `duplicates.php`, `merge.php`, `includes/merge_lib.php` |
| **Massenbearbeitung** in Listen: Löschen in den Papierkorb, Tags, Privat-Status, Zusammenführen | ✅ `list.php` |
| Blog (Übersicht, Eintragsseite, Anlegen/Bearbeiten/Löschen für Redakteure) | ✅ `blog.php`, `blog_post.php`, `blog_edit.php` |
| Verlauf und Änderungsprotokoll | ✅ `verlauf.php`, `revisions.php` |
| Lesezeichen und **Forschungsplaner/Aufgaben** (Priorität, Frist, Erinnerung, Objektverknüpfung zu Personen/Familien/Orten/Quellen, Filter, Kalender- und Board-Ansicht) | ✅ `bookmarks.php`, `tasks.php`, `includes/tasks_lib.php` |
| **Berichte und PDF-Vorlagen:** gruppierte Übersicht mit wichtigen Berichten (Ahnentafel, Nachkommenliste, Familienblatt, Ortsverzeichnis, Inventarbericht, Deckblatt) sowie weiteren Berichten (Personenblatt, Quellenverzeichnis) und Prüfberichten (ohne Eltern, über 100 ohne Sterbedatum, doppelte/identische Personen); HTML-, Druck- und PDF-Ausgabe | ✅ `reports.php`, `includes/reports_lib.php` |
| Stammbaum: Ahnenkarte, Nachkommenbaum, Sanduhr-, Beziehungs- und Fächerdiagramm; 0–10 Generationen; horizontale/vertikale Richtung | ✅ `tree.php` |
| **Interaktive Stammbaum-Bedienung:** Zoom/Pan per Maus, Touch und Tastatur, Vollbildmodus, Mini-Karte, gespeicherte Ansichten je Benutzer und letzte Position | ✅ `tree.php`, `assets/js/tree.js`, `includes/tree_view_lib.php` |
| Zeitleiste und Lebensdauern (kombiniert mit der gewählten Stammbaum-Ansicht) | ✅ `timeline.php`, `lifespans.php` |
| Druckfunktion für alle Diagramme: A4–A0, Einzelseite (fit) oder Poster-Kacheln, Browserdruck/PDF | ✅ `tree_print.php` |
| **Gramps-XML-Import** (`.gramps`, `.gpkg`, `.xml`) und **GEDCOM-Import** (`.ged` 5.5.1/7.0) | ✅ (siehe unten) |
| **Medien-Import mit Deduplizierung** und automatischem Aufräumen verwaister Dateien | ✅ (siehe unten) |
| **Medien-Galerie & Vorschaubilder:** Thumbnails via GD/Imagick (Fallback: Originaldatei), Lightbox-Galerie auf Personen- und Detailseiten, Drag-&-Drop-Upload | ✅ `media_file.php`, `includes/detail_helpers.php`, `assets/js/media.js` |
| **Export:** Gramps XML, Gramps-XML-Paket (`.gpkg` mit Medien, reines PHP-tar.gz), GEDCOM 7.0 und 5.5.1, CSV je Objekttyp, Medien-ZIP | ✅ `exportxml.php`, `exportgpkg.php`, `export.php`, `exportcsv.php`, `exportmedia.php` |
| **Gramps-WebSync-API** (Desktop-Plugin „Gramps Web Sync“, kompatibel zu Gramps 6.0) | ✅ (siehe unten) |
| **Rollen und Datenschutz:** `admin`, `editor`, `viewer` (nur lesen, alle Daten inkl. lebender Personen), `guest` (nur lesen; Daten lebender Personen und verknüpfte Objekte ausgeblendet); optional öffentliche Lese-Links mit Ablaufdatum und Widerruf | ✅ `admin.php`, `share.php`, `includes/share_page.php` |
| Administration: Benutzerverwaltung, Standardsprache, Upload-/Importgrenzen, Registrierung, Passwortregeln | ✅ `admin.php` |
| **Monitoring & Systemstatus:** zentrales Fehlerlog, PHP/Extensions, DB-Größe, Import-Worker/Cron-Status, Medien-Waisen prüfen/aufräumen (optional mit Backup), Health-Endpunkt | ✅ `admin.php?section=system`, `health.php`, `includes/monitoring_lib.php` |
| **Backups & Housekeeping:** manuelles Vollbackup per Button (DB-Dump als gzip, `assets/media`, Konfiguration als geschütztes ZIP); optional **AES-256-GCM-verschlüsselt mit Passwort** (`.gbak`); Download nur für Admins per POST-Button (CSRF); Restore-Test (Integritätsprüfung); **geführtes Restore-Assistent** (`restore.php`) für Datenbank, Medien und Konfiguration inkl. Sicherheitsbackup; Rotation; optionale nächtliche Automatik (auch ohne Cron beim ersten Admin-Aufruf des Tages oder per `backup_cron.php`); Housekeeping verschiebt alte `login_attempts`/`import_jobs`/`changes` in Archivtabellen | ✅ `includes/backup_lib.php`, `includes/backup_page.php`, `restore.php`, `backup_download.php`, `backup_cron.php` |
| **Performance, Cache & Wartung:** Dateicache/APCu für Startseite, Baum und Statistiken (Invalidierung bei CRUD/Import/Merge/Trash/Sync), responsive Thumbnails (`240/480/960`, WebP/AVIF, `srcset`), Query-/Zeit-Monitor und Benchmark-Suite, WebSync-Export-Cache + ETag/304, bedingte Skripte + SVG-Icon-Sprite, Housekeeping mit Session-/Temp-/DB-Wartung, Rebuild-/Konsistenzwerkzeug für abgeleitete Tabellen | ✅ `includes/cache_lib.php`, `includes/derived_lib.php`, `includes/perf_lib.php`, `includes/maintenance_lib.php`, `maintenance_rebuild.php`, `benchmark.php` |
| **Fehlerbehandlung & Produktionsmodus:** `display_errors` in Produktion aus, zentrales Fehlerlog (DB + rotierende Datei), saubere 403/404/500-Seiten, HTTPS-/Installer-Hinweise im Systemstatus und Installer | ✅ `error.php`, `.htaccess`, `includes/monitoring_lib.php`, `config.php` |
| **Automatisierte Tests & CI:** `php -l` über alle Dateien, PHPStan (Level 3), isolierte Tests für Import (Gramps/GEDCOM), Medien-Dedup/Cleanup, CRUD/Papierkorb und WebSync; GitHub-Actions-Matrix PHP 7.4/8.2/8.3/8.4/8.5 mit MariaDB, Deprecations sichtbar (E_ALL) und Composer-Plattformprüfung | ✅ `test/`, `composer.json`, `phpstan.neon`, `.github/workflows/ci.yml` |
| **Sprachen Deutsch / Englisch / Italienisch / Französisch / Spanisch** (umschaltbar, Standardsprache im Admin-Bereich); sprachabhängige Datums- und Pluralformate | ✅ `lang/de.php`, `lang/en.php`, `lang/it.php`, `lang/fr.php`, `lang/es.php`, `includes/functions.php` |
| **Übersetzungsverwaltung:** Admin-Reiter „Übersetzungen“ mit Schlüsselabdeckung, fehlenden/überzähligen Schlüsseln, Platzhalter- und Pluralprüfung je Sprache; `lang_audit()` | ✅ `admin.php?section=sprachen`, `includes/lang_page.php` |
| **Modernes UI & Barrierefreiheit:** helles Designsystem mit Systemschriften, Sticky-Topbar, mobile Off-Canvas-Navigation, Skip-Link, Fokus-Indikatoren, Dialog-Fokusfallen, Touch-Ziele und `prefers-reduced-motion` | ✅ `assets/css/style.css`, `assets/js/ui.js`, `includes/header.php` |
| **Interaktive Landkarte:** Orte und Ereignisse mit Koordinaten auf OpenStreetMap (Leaflet + MarkerCluster, lokal eingebunden), Cluster, Filter nach Zeitraum, Ereignis- und Ortstyp, **Person/Stammbaum** (Personenauswahl mit Umfang Vorfahren + Nachkommen, nur Vorfahren, nur Nachkommen oder nähere Familie), Popups mit Links zu Ort, Ereignis und Personen (DSGVO-gefiltert für Gäste); **Bewegungen als Linien, Zeitachse/Playback, Heatmap, hierarchische Ortsansicht (`place_tree.php`) und GeoJSON-Export (`map_geojson.php`)** | ✅ `map.php`, `map_data.php`, `map_geojson.php`, `place_tree.php`, `includes/map_lib.php`, `assets/js/map.js` |
| **DNA-Verwaltung:** DNA-Tests (Anbieter, Testart, Kit-ID, Testdatum, Link, Notizen) und genetische Matches mit Zuordnung zu Personen im Baum; gemeinsame Vorfahren werden automatisch aus dem Stammbaum berechnet (Verwandtschaftsgrad, Generationenabstand); Match-Liste mit Suche und Filtern nach Test, Zuordnung, cM-Bereich und Sortierung; **DNA-Segmente je Match, Chromosomenbrowser, Match-Cluster (gemeinsamer Vorfahre/Nachname), gemeinsame Matches (Cluster/überlappende Segmente), Filter nach Test/Chromosom und CSV-Export; CSV-Import typischer Anbieter-Exporte (AncestryDNA, MyHeritage, FTDNA, 23andMe, GEDmatch) mit Spaltenzuordnung, Vorschau, Duplikatprüfung und automatischer Personenzuordnung; Leeds-Methode mit bis zu vier Gruppen, manuellen Korrekturen und Shared-Matches-Export**; nur für `admin`/`editor`/`viewer`, für Gäste und Lese-Links gesperrt | ✅ `dna.php`, `dna_test_edit.php`, `dna_matches.php`, `dna_match_edit.php`, `dna_chromosomes.php`, `dna_import.php`, `includes/dna_lib.php`, `includes/dna_import_lib.php` |
| **Datenqualitätszentrum:** zentrale Prüfungen (fehlende Geburtsdaten, unplausibles Alter, Tod vor Geburt, Personen ohne Quelle, Orte ohne Koordinaten, Medien ohne Datei, Ereignisse in der Zukunft, Selbstbeziehungen, verwaiste Verknüpfungen, Dubletten nach Kategorie identisch/wahrscheinlich/möglich, inkonsistente abgeleitete Tabellen), Filter je Prüfung, CSV-Export und Direktlinks zum Ansehen/Korrigieren | ✅ `quality.php`, `includes/quality_lib.php` |
| **E-Mail & Benachrichtigungen:** SMTP-Konfiguration im Admin (STARTTLS/SSL, Testmail), Warteschlange mit bis zu drei Wiederholversuchen, Passwort-Reset per E-Mail-Link (`forgot_password.php`, `reset_password.php`), Registrierungs-/Freigabehinweise und Backup-Fehlerbenachrichtigungen an Admins, optionale Aufgaben-Erinnerungen | ✅ `includes/mail_lib.php`, `includes/mail_page.php`, `forgot_password.php`, `reset_password.php` |
| **Kontosicherheit:** optionale TOTP-Zwei-Faktor-Anmeldung (RFC 6238, Wiederherstellungscodes), aktive Sitzungen anzeigen/beenden, Login-Historie, E-Mail-Verwaltung | ✅ `security.php`, `includes/security_lib.php` |
| **Medien-OCR & Volltextsuche:** OCR-Text je Medium (optional per Tesseract-CLI oder manuell), OCR-Status/Fehler, Durchsuchbarkeit in der Medien-Suche, Anzeige in Galerie und Detailseite, Fallback ohne OCR-Dienst | ✅ `includes/ocr_lib.php`, `ocr_media.php`, `media.php`, `includes/search_lib.php` |

## Installation (z. B. mit XAMPP unter Windows)

1. **Voraussetzungen:** PHP ≥ 7.4 (Polyfills für PHP 8-Funktionen sind in
   `includes/functions.php` enthalten; CI-getestet unter PHP 7.4 sowie PHP 8.2–8.5)
   sowie MySQL/MariaDB (z. B. XAMPP). Benötigte PHP-Erweiterungen:
   `pdo_mysql`, `zlib`; für `.gpkg`-ZIP-Pakete zusätzlich `zip`, für
   GEDCOM/XML `xmlreader`. Optional `gd` oder `imagick` für serverseitige
   Vorschaubilder (ohne diese Erweiterungen wird die Originaldatei ausgeliefert).
2. Projektordner (diesen Ordner) nach `C:\xampp\htdocs\grampsweb-php` kopieren.
3. Ggf. Zugangsdaten in **`config.php`** anpassen (Standard: `root` ohne Passwort).
4. Im Browser **`http://localhost/grampsweb-php/install.php`** aufrufen.
   Das Skript legt Datenbank, alle **60 Tabellen** (Basisschema + Modul-
   Migrationen inkl. DNA-Segmente, Sicherheit/2FA, E-Mail-Warteschlange,
   Aufgaben und Medien-OCR) und das **Administratorkonto** an (Benutzername,
   Passwort und optional E-Mail-Adresse werden selbst gewählt; kein
   Standardkonto `admin/admin`). Das Passwort muss die Passwortvorgaben
   erfüllen (Standard: mind. 12 Zeichen, Groß-/Kleinbuchstaben, Ziffer,
   Sonderzeichen; im Admin-Bereich änderbar). Die optionale E-Mail-Adresse
   ermöglicht später den Passwort-Reset und kann auch nachträglich unter
   **Sicherheit** oder in der Benutzerverwaltung gesetzt werden.
5. Für den Produktiveinsatz **`install.php` löschen** oder per Webserver sperren
   (für die Paket-Installation bleibt der Assistent Bestandteil des Pakets) und
   sich über `login.php` anmelden.
6. Optional: `sql/sample_data.sql` per MySQL-Client/phpMyAdmin einspielen
   (Demo-Personen mit Jahrestagen relativ zu heute). Der Installer lädt diese
   Datei absichtlich **nicht** – eine frische Installation ist leer.
   Der Installer bietet die Sprachwahl Deutsch, Englisch, Italienisch,
   Französisch und Spanisch; die gewählte Sprache wird Standardsprache der
   Website und für das neu angelegte Administratorkonto gespeichert.

**Beta-Installationspaket (bei jedem Push):** Der GitHub-Actions-Workflow
`.github/workflows/release.yml` erstellt nach jedem erfolgreichen CI-Lauf auf
`main` (und bei manuellem Start) ein Installations-ZIP ohne
Test-/Entwicklungsdateien (`test/`, `.github/`, Composer/PHPStan usw.).
Download im GitHub-Release **„Beta“** (Prerelease):
`grampsweb-php-beta.zip` (immer die neueste Beta) sowie die versionierte Datei
`grampsweb-php-<VERSION>-build.<BUILD>.zip`, jeweils mit `.sha256`; zusätzlich
bleibt das ZIP 30 Tage als Actions-Artifact verfügbar. Das Archiv entpackt sich
in den Ordner `grampsweb-php/` mit `install.php`, `config.php`,
`sql/schema.sql`, Medien-/Log-Schutzdateien und der vollständigen Anwendung.

**Versionierung:** Die Anwendungsversion steht zentral in `VERSION`
(aktuell Beta `0.9.0-beta.1`) und wird nur bei Bedarf manuell erhöht
(SemVer, z. B. `0.9.0-beta.2` oder `1.0.0`). Die **Build-Nummer** wird vom
Paket-Workflow automatisch pro Lauf hochgezählt (GitHub-Run-Nummer) und als
`BUILD` ins Installationspaket geschrieben. Version und Build werden in der
Seitenleiste (Fußbereich), auf der Anmeldeseite und im Systemstatus
(`admin.php?section=system`) angezeigt. In einer reinen Git-/Live-Installation
ohne `BUILD`-Datei wird nur die Version angezeigt.

**Schema:** Der Installer (`includes/install_lib.php`, `install_apply_schema()`) spielt
`sql/schema.sql` (55 Basistabellen) ein und ergänzt danach über
`GrampsImporter::ensureSchema()` sowie die Modul-Migrationen (`dna_ensure_schema()`,
`ws_ensure_schema()`, `share_ensure_schema()`, `trash_ensure_schema()`,
`merge_ensure_schema()`, `app_errors_ensure_schema()`, `housekeeping_ensure_schema()`,
`security_ensure_schema()`, `mail_ensure_schema()`, `tasks_ensure_schema()`,
`media_ensure_ocr_schema()`) alle Laufzeit-Tabellen, Spalten und Indizes. Eine
frische Installation enthält damit 60 Tabellen (u. a. `saved_searches`, `tree_views`,
`dna_tests`, `dna_matches`, **`dna_segments`**, `sync_tasks`, `sync_conflicts`,
`share_links`, **`user_sessions`**, **`login_history`**, **`password_resets`**,
**`mail_queue`** sowie Archivtabellen), `people.name_key` samt Index, Rolle `viewer`
im `users`-Enum, FULLTEXT-Indizes `ft_people_name`/`ft_person_names` sowie `ft_notes_search`/`ft_citations_search`/`ft_sources_search`/`ft_places_search`/`ft_place_alt_names_name`/`ft_media_search` und die neuen
Spalten für Aufgabenpriorität/-erinnerung, E-Mail/2FA am Benutzer sowie OCR am
Medium. Anschließend prüft der Installer die zentralen Tabellen und
`people.name_key` samt Index. Bestehende Installationen werden beim erneuten
Installer-Lauf, Import oder bei der ersten Nutzung der jeweiligen Seite idempotent
migriert. `sql/.htaccess` und `includes/.htaccess` sperren den direkten Web-Zugriff
auf SQL-Skripte bzw. Include-Dateien.

**Sicherheit:**

- Fehlgeschlagene Anmeldungen werden begrenzt (5 Versuche pro IP+Benutzer bzw.
  20 pro IP in 15 Minuten, auch für die WebSync-API).
- **2FA, Sitzungen, Passwort-Reset:** Optionale TOTP-Zwei-Faktor-Anmeldung
  (RFC 6238, 6-stellig, 30 s, mit Einmal-Wiederherstellungscodes) unter
  `security.php`; aktive Sitzungen werden mit Token-Hash in `user_sessions`
  geführt und lassen sich einzeln oder komplett beenden; Login-Versuche stehen
  in `login_history`. Passwort-Reset-Links werden nur als SHA-256-Hash mit
  1 Stunde Gültigkeit gespeichert (`password_resets`) und beenden alle
  Sitzungen. E-Mail-Versand ist standardmäßig aus und wird im Admin-Reiter
  **E-Mail** konfiguriert.
- Bestehende Konten mit dem alten Standardpasswort `admin/admin` sowie vom
  Administrator angelegte/zurückgesetzte Konten müssen ihr Passwort bei der
  nächsten Anmeldung über `password.php` ändern.
- Neue Registrierungen sind standardmäßig deaktiviert (Admin → Einstellungen).
- Formulare sind CSRF-geschützt; Rollen: `admin`, `editor`, `viewer` und
  `guest`. **Redakteur/Administrator** dürfen pflegen; **Betrachter (`viewer`)**
  hat nur Lesezugriff, sieht aber alle Daten einschließlich lebender Personen;
  **Gast (`guest`)** hat nur Lesezugriff und sieht gemäß DSGVO keine Daten
  lebender Personen. Als lebend gilt, wer kein Todesdatum/-text hat und
  unbekannt oder jünger als 110 Jahre alt ist. Für Gäste werden lebende
  Personen aus Listen/Suche/Bäumen/Berichten ausgeblendet, Detailseiten
  maskiert und verknüpfte Ereignisse/Notizen/Medien/Zitate verborgen;
  Export- und WebSync-Zugriff sind für Gäste gesperrt.
- **Öffentliche Lese-Links:** Administratoren können unter
  **Administration → Freigaben** zeitlich befristete Lese-Links erstellen,
  widerrufen oder löschen. Der Link (`share.php?t=…`) setzt ein HttpOnly-Cookie
  und erlaubt ausschließlich die schreibgeschützten Lese-Seiten; Ablauf und
  Widerruf werden serverseitig geprüft, lebende Personen bleiben wie bei Gästen
  ausgeblendet. Der Token wird nur einmal angezeigt und nur als SHA-256-Hash
  gespeichert.
- `test/` enthält nur Entwicklungs-/Testskripte und Testdaten und gehört nicht
  in den Live-Webroot; im Git-Repo schützt `test/.htaccess` vor direktem
  Web-Zugriff.
- **HTTP-Security-Header** werden zentral in `includes/functions.php` gesetzt
  (Content-Security-Policy, X-Content-Type-Options, X-Frame-Options,
  Referrer-Policy, Permissions-Policy; HSTS bei HTTPS). Die CSP ist strikt
  ohne `unsafe-inline`: `script-src 'self'`, `style-src 'self'`,
  `script-src-attr 'none'`, `style-src-attr 'none'`; Inline-Skripte,
  Inline-Event-Handler und Inline-Styles sind entfernt. Styles laufen als
  Utility-/Semantik-Klassen oder dynamisch per CSSOM (`data-css`,
  `assets/js/site.js`), Druck-Layouts als externe CSS-Dateien. Externe
  Skripte, Schriften, Frames und Objekte bleiben blockiert; für die Landkarte
  erlaubt `img-src` ausschließlich die OpenStreetMap-Kachelserver
  (`https://tile.openstreetmap.org`, `https://*.tile.openstreetmap.org`).
- **Interaktive Landkarte:** `map.php` zeigt Orte und Ereignisse mit
  Koordinaten auf OpenStreetMap über lokal eingebundene Bibliotheken
  (`assets/vendor/leaflet/`: Leaflet 1.9.4 und Leaflet.markercluster 1.5.3,
  keine CDN-Abhängigkeit). Die Marker werden als JSON von `map_data.php`
  geladen (`includes/map_lib.php`), nach Zeitraum (Jahr von/bis), Ereignistyp,
  Ortstyp und optional **Person/Stammbaum** gefiltert und je Ebene geclustert.
  Für den Stammbaumfilter wird eine Person über die Personenauswahl (Name oder
  Gramps-ID) gewählt und der Umfang (Vorfahren + Nachkommen, nur Vorfahren, nur
  Nachkommen oder nähere Familie) bestimmt; Ereignisse, Orte, Heatmap und
  Bewegungen beschränken sich dann auf die Personen dieses Stammbaums (bei
  Gästen zusätzlich datenschutzgefiltert). Die aktuelle Hauptperson wird als
  Schnellwahl angeboten. Popups verlinken auf Ort, Ereignis und beteiligte
  Personen; Gäste sehen nur Ereignisse ohne lebende Personen. Orte ohne Koordinaten erscheinen nicht; Koordinaten werden in den
  Ortsdetails gepflegt. Pro Abfrage werden höchstens 5000 Ereignisse geladen
  (`MAP_EVENT_LIMIT`), bei mehr erscheint ein Hinweis auf die Filter.
  **Erweiterungen:** Bewegungen zwischen chronologischen Ereignisorten je
  Person als Linien, Heatmap der Ereignisdichte je Ort, Zeitachse mit
  Playback (Slider + Abspielen/Pause), hierarchische Ortsansicht unter
  `place_tree.php` (aus `places.parent_id`) und GeoJSON-Export unter
  `map_geojson.php` (`?download=1`) mit Orten, Ereignissen und Bewegungen.
  Die Kacheln kommen direkt vom OpenStreetMap-Kachelserver; die übrige
  Anwendung bleibt frei von externen Ressourcen.
- **DNA-Verwaltung:** `dna.php` listet DNA-Tests (Anbieter, Testart, Kit-ID,
  Testdatum, Ergebnis-Link, Notizen), `dna_matches.php` die genetischen Matches
  mit Suche und Filtern (Test, Zuordnung, cM-Bereich, Sortierung) sowie
  Pagination. Tests und Matches werden in `dna_test_edit.php` bzw.
  `dna_match_edit.php` erfasst und optional per Personen-Picker einer Person im
  Baum zugeordnet (`dna_tests.person_id`, `dna_matches.person_id`). Für jede
  Match-Zeile mit beidseitiger Zuordnung berechnet `includes/dna_lib.php` über
  die Familienbeziehungen (`family_children`/`families`, max. 12 Generationen)
  die gemeinsamen Vorfahren, den Generationenabstand und eine
  Verwandtschaftsbezeichnung (z. B. Geschwister, Cousins 1. Grades,
  Generation(en) entfernt). **Erweiterungen:** DNA-Segmente je Match
  (Chromosom, Start/Ende in bp, cM, Notiz) werden direkt in
  `dna_match_edit.php` gepflegt. `dna_chromosomes.php` zeigt den
  Chromosomenbrowser mit Filter nach Test und Chromosom, Match-Cluster nach
  gemeinsamem Vorfahren bzw. Nachname, gemeinsame Matches (Cluster,
  überlappende Segmente oder CSV-Shared-Matches) und CSV-Export für Segmente,
  Cluster, Leeds-Gruppen und gemeinsame Matches.
  **CSV-Import (`dna_import.php`, Redakteure/Admins):** typische Exporte von
  AncestryDNA, MyHeritage, FTDNA, 23andMe und GEDmatch (Komma/Semikolon/Tab/
  Pipe, UTF-8/UTF-16/Windows-1252) werden eingelesen; die Spaltenzuordnung
  (Match-Name, cM, längstes Segment, Segmente, Beziehung, URL, Notizen,
  optionale Shared-Matches-Namen) wird automatisch erkannt und kann vor der
  Vorschau angepasst werden. Die Vorschau validiert jede Zeile, erkennt
  Duplikate innerhalb der Datei und gegenüber vorhandenen Matches desselben
  Tests und ordnet Matches automatisch einer Person zu (frühere Zuordnung mit
  gleichem Namen oder eindeutiger Name im Baum; mehrdeutige Namen bleiben
  offen). Der Import überspringt Duplikate/Fehler und ist wiederholbar
  (idempotent); Shared-Matches-Namen werden in `dna_matches.shared_with`
  gespeichert. **Leeds-Methode:** `dna_chromosomes.php` gruppiert Matches mit
  90–400 cM anhand gemeinsamer Matches (Import) und überlappender Segmente in
  bis zu vier Gruppen (`leeds_group`/`leeds_manual`), inklusive manueller
  Zuordnung/Korrektur und Neuberechnung unter Erhalt manueller Gruppen.
  DNA-Daten sind genetische Daten und damit nur für `admin`, `editor` und
  `viewer` sichtbar; Gäste und öffentliche Lese-Links haben keinen Zugriff.
  Tabellen: `dna_tests`, `dna_matches` (inkl. Import-/Leeds-Spalten),
  `dna_segments` (Anlage über `sql/schema.sql` bzw. `dna_ensure_schema()`).
- **Produktionsmodus & Fehlerbehandlung:** `APP_ENV` ist standardmäßig
  `production` (per `GRAMPS_APP_ENV` bzw. Konstante änderbar); dann werden
  `display_errors`/`display_startup_errors` auf `Off` gesetzt und Fehler
  zentral protokolliert. Das Fehlerlog liegt in `app_errors` (Rotation nach
  90 Tagen bzw. 2000 Einträgen) und zusätzlich als rotierende Datei unter
  `logs/error.log` (1 MB, 5 Backups; per `.htaccess` gesperrt). Saubere
  Fehlerseiten liefert `error.php` (403/404/500) über die Root-`.htaccess`
  (`ErrorDocument`) sowie die zentralen Handler; im
  **Systemstatus** zeigt „Produktionshinweise“ fehlendes HTTPS, vorhandenes
  `install.php`, aktives `display_errors`, Entwicklungsmodus oder nicht
  beschreibbaren Logordner an. `install.php` selbst warnt vor erneuter
  Installation und vor HTTP-Betrieb.
- **Dokumentation:** `docs/DEPLOYMENT.md` (Installation, HTTPS/CSP, Cron,
  Backups, Updates, WebSync-Fehlersuche) und `docs/CODING_STANDARDS.md`
  (PHP-7.4-Basis, PHP-8.5-Bereitschaft, Sicherheits-/CSP-Regeln, i18n,
  Tests); `docs/.htaccess` sperrt den direkten Web-Zugriff.
- **Medienzugriff:** `assets/media/` (inkl. Thumbnail-Cache `.thumbs/`) ist per
  `.htaccess` direkt gesperrt; die Auslieferung erfolgt nur für angemeldete
  Benutzer (bzw. gültige Lese-Links) über `media_file.php` mit
  Cache-/ETag-Headern und HTTP-Range-Unterstützung (206/416). Unbekannte
  Dateitypen werden nur als Download ausgeliefert; Vorschaubilder werden über
  `media_file.php?name=…&thumb=1` bedient. Optional kann die Dateiauslieferung
  nach der Rechteprüfung vom Webserver übernommen werden: `APP_MEDIA_OFFLOAD`
  (`GRAMPS_MEDIA_OFFLOAD`) = `x-sendfile` (Apache `mod_xsendfile`) oder
  `x-accel-redirect` (nginx, zusätzlich `APP_MEDIA_ACCEL_PREFIX` /
  `GRAMPS_MEDIA_ACCEL_PREFIX`, z. B. `/_media/`); ohne Konfiguration bleibt der
  PHP-Fallback aktiv. Range-Requests (206) streamt weiterhin PHP.

## Betrieb, Deployment und Coding-Standards

- **Betrieb/Deployment:** `docs/DEPLOYMENT.md` beschreibt Voraussetzungen,
  Installation, HTTPS und strikte CSP, Cron/Import-Worker, Health-Endpunkt,
  Backups/Restore-Tests, Housekeeping, Updates und die WebSync-Fehlersuche.
- **Coding-Standards:** `docs/CODING_STANDARDS.md` dokumentiert die
  PHP-7.4-Basis, PHP-8.5-Bereitschaft (u. a. explizite `fputcsv`-Escape-
  Parameter, keine implizit nullable Parameter, keine dynamischen
  Properties/entfernten Funktionen), Escaping/CSRF/PDO-Regeln, i18n-Pflicht,
  die CSP-konforme Trennung von HTML/CSS/JS (`site.js`, `data-css`) und
  Test-/Aufräumregeln.
- **Code-Hygiene:** `placeholder.php` und die zugehörigen Sprachschlüssel
  wurden entfernt; statische Inline-Styles sind in `assets/css/utilities.css`
  gebündelt, Inline-Skripte/-Styles liegen in `assets/js/` bzw.
  `assets/css/`, Inline-Event-Handler wurden durch `data-*`-Attribute
  ersetzt.

## Gramps-XML- und GEDCOM-Import

Nach der Anmeldung den Menüpunkt **Verwaltung → Import/Export** öffnen
(`importexport.php`; der Import selbst ist Administratoren vorbehalten).
Große Importe laufen als Hintergrund-Job (`import_jobs`-Tabelle) mit
Fortschrittsanzeige; auf Hostern ohne Hintergrundprozesse kann
`php import_worker_cron.php` (z. B. minütlich per Cron) den ältesten
wartenden Job übernehmen.

**Unterstützte Formate**

- `.gramps` – gzip-komprimiertes Gramps-XML (wird automatisch entpackt)
- `.gpkg` – Gramps XML Package (ZIP oder tar/tar.gz): enthält zusätzlich die
  Mediendateien, die nach `assets/media/` entpackt und verknüpft werden
- `.xml` – unkomprimiertes Gramps-XML
- `.ged` – GEDCOM 5.5.1 oder 7.0 (Personen, Familien, Ereignisse, Orte,
  Quellen, Zitate, Archive, Notizen und Medien)

**Was übernommen wird** (alle Objekte und Querverweise):

- Personen (inkl. aller Namen, Geschlecht, Attribute, URLs, Assoziationen/Zeugen)
- Familien (Ehe-Beziehung, Ehedatum, Eltern, Kinder, Familienereignisse)
- Ereignisse (Typ, Datum inkl. Qualitätsangabe wie *ca./vor/nach*, Beschreibung, Ort)
- Orte (Typ, Koordinaten, alternative Namen, Einschließungen/Enclosures)
- Quellen (Titel, Autor, Veröffentlichung, Archiv + Aufrufnummer/Signatur)
- Zitate (Seite, Datum, Vertrauensstufe, Quellen-/Medienbezug)
- Archive, Notizen (inkl. Typ und Verknüpfung zu Personen), Medien, Tags
- Geburts-/Todesdaten werden aus den Geburts-/Todesereignissen abgeleitet

**Optionen im Formular**

- *Vorhandene Objekte ersetzen*: gleiche Gramps-IDs werden neu angelegt
- *Vorher alle Daten löschen*: komplette Bestandslöschung (Benutzerkonten bleiben erhalten)

**Medien: Vorschaubilder, Galerie und Upload**

- **Thumbnails:** `media_url($datei, true)` liefert `media_file.php?name=…&thumb=1`.
  Sind **GD** oder **Imagick** verfügbar, erzeugt der Server beim ersten Abruf ein
  JPEG-Vorschaubild (max. 480 px) im geschützten Cache-Ordner `.thumbs/` unter
  `assets/media/`; Dateiname enthält Größe/mtime, Ersetzungen erzeugen automatisch
  ein neues Thumbnail. Fehlt GD/Imagick oder schlägt die Erzeugung fehl, wird
  transparent die Originaldatei ausgeliefert (gleiche URL/Logik). Alte
  Cache-Dateien räumt `media_cleanup_thumbs()` beim Medien-Cleanup auf;
  `media_delete_file_if_unreferenced()` löscht das zugehörige Thumbnail mit.
- **Galerie & Lightbox:** Personen- und Detailseiten zeigen verknüpfte Medien
  (`media.person_id`, `object_objrefs`, bei Zitaten `citations.media_id`) als
  Karten-Galerie. Ein Klick öffnet die Lightbox (`assets/js/media.js`) mit
  Titeln, Beschreibung, Vor/Zurück, Tastatursteuerung (Pfeiltasten/Esc) und Links
  auf Detailseite/Original; ohne JavaScript führen die Karten zur Detailseite.
  Die Medienseite zeigt zusätzlich weitere Medien derselben Person.
- **Drag-&-Drop-Upload:** Die Upload-Formulare auf der Personen- und Medienseite
  nutzen `dt_upload_dropzone()`: Datei per Drag & Drop in die Zone ziehen oder
  auswählen; beim Ablegen wird das Formular automatisch abgeschickt (Fallback:
  normaler Datei-Dialog + Button). Erlaubte Typen/Größen gelten unverändert.

**Medien: Deduplizierung und Aufräumen**

- Beim Entpacken eines `.gpkg`-Pakets wird jede Mediendatei zuerst in eine
  temporäre Datei geschrieben und per MD5 verglichen. Gleiche Inhalte werden
  wiederverwendet – aus demselben Import, über eine vorhandene `media.checksum`
  oder über gleiche Basisnamen bzw. `_1`, `_2`, …-Kandidaten. Es entstehen
  keine unnötigen `_n`-Kopien; mehrere `media`-Zeilen dürfen auf dieselbe
  Datei zeigen.
- Nach erfolgreichem Import (Ersetzen/Löschen) sowie nach dem Löschen eines
  Mediums, bei Dateiname-Änderung, beim Upload-Ersetzen und nach
  WebSync-Transaktionen werden nicht mehr referenzierte Dateien aus
  `assets/media/` entfernt. Versteckte Dateien (z. B. `.gitkeep`, `.htaccess`)
  werden nie angefasst; bei Pfadunstimmigkeiten oder DB-Fehlern wird nichts
  gelöscht.
- Für manuelle Bereinigung steht `media_cleanup_orphans(PDO $pdo, ?string $dir = null, array $opts = [])`
  in `includes/functions.php` bereit: `dry_run => true` liefert nur eine Liste,
  `backup_dir => '…'` verschiebt Waisen kollisionsfrei in einen Sicherungsordner
  statt sie zu löschen; `keep => [...]` schont zusätzliche Dateinamen.

**Einschränkungen:** LDS-/Steinmetz-Ordinationen werden nicht importiert;
Zitate, die in Attributen von *Familienereignissen* verschachtelt sind, werden
übersprungen (bei Personenereignissen werden sie übernommen); Medien aus einem
einfachen `.gramps`/`.xml`-Export sind nicht enthalten (die Dateien liegen
nur im `.gpkg`-Paket). Beim GEDCOM-Import werden immer neue IDs vergeben
(die Option „Ersetzen“ wird dort ignoriert).

**Kommandozeilen-Test:** `php test/import_cli.php test/ingalls.gramps [true|false]`
führt den Import ohne Browser aus und zeigt Statistik + Fehler (zweiter
Parameter: bestehende Objekte ersetzen ja/nein).

**Bestandsinstallationen:** `ensureSchema()` des Importers passt das
Datenbankschema beim ersten Import bzw. WebSync-Zugriff automatisch an (neue
Spalten/Tabellen). Bei einer frischen Installation genügt `install.php` –
`sql/schema.sql` + `ensureSchema()` decken das vollständige Schema ab.

Zum Testen liegen im Git-Repo unter `test/` zwei echte Gramps-Beispieldaten
(`ingalls.gramps`, `periodical.gramps`) sowie die weiteren Testskripte
(`test/.htaccess` sperrt den Web-Zugriff).

## Stammbaum und Druck

`tree.php` zeigt fünf Ansichten, jeweils mit 0–10 Generationen (0 = alle
bekannten), Richtung horizontal/vertikal und Personensuche:

- **Ahnenkarte** (`view=anc`)
- **Nachkommenbaum** (`view=desc`)
- **Sanduhr-Diagramm** (`view=hour`)
- **Beziehungsdiagramm** (`view=rel`)
- **Fächerdiagramm** (`view=fan`)

Dazu kommen die Tabs **Zeitleiste** (`timeline.php`) und **Lebensdauern**
(`lifespans.php`), die die sichtbaren Personen der gewählten Ansicht
auswerten. Unbekannte Vorfahren werden gestrichelt/grau dargestellt.

Der **Drucken**-Knopf öffnet `tree_print.php` mit Vektor-Diagramm (SVG) für
alle fünf Ansichten:

- Papierformate **A4, A3, A2, A1, A0** (A2–A0 für Plotter bzw. „Als PDF speichern“)
- **Ein Seite (fit)**: Diagramm maximal in Originalgröße auf ein Blatt eingepasst
- **Poster**: Kacheln zum Kleben mit einstellbarer Überlappung (0/10/15/20 mm),
  Maßstab (100/125/150 %) und automatischem oder manuellem Raster
  (Spalten × Reihen, max. 20 je Richtung), inklusive Klebeplan
- Schutzgrenzen: höchstens 100 Blätter und 2500 Karten pro Diagramm
- Druck über den Browserdialog („Tatsächliche Größe / 100 %“) oder als PDF

### Interaktive Bedienung

Die Bildschirm-Ansicht (`tree.php`) bietet eine eigene Steuerleiste über dem
Diagramm:

- **Zoom und Verschieben:** Ziehen mit der Maus oder einem Finger verschiebt
  den Baum; `Strg`/`Cmd` + Mausrad, zwei Finger (Pinch) oder die Schaltflächen
  `−`/`+` zoomen (20 % bis 300 %). Die Prozentanzeige setzt auf 100 % zurück,
  **Einpassen** zeigt das ganze Diagramm im Ausschnitt. Mit fokussiertem
  Diagramm verschieben Pfeiltasten, `+`/`−` zoomen, `0` setzt zurück, `F`
  schaltet den Vollbildmodus und `M` die Mini-Karte um.
- **Vollbildmodus:** über die Vollbild-API des Browsers (mit Fallback als
  bildschirmfüllende Ansicht, falls die API nicht verfügbar oder erlaubt ist);
  `Esc` beendet den Modus.
- **Mini-Karte:** zeigt die gesamte Baumstruktur mit Markierung des sichtbaren
  Ausschnitts; Klicken oder Ziehen auf der Mini-Karte verschiebt den Baum.
  Sie lässt sich ein- und ausblenden.
- **Letzte Position:** Zoom und Mittelpunkt werden je Baum (Person, Ansicht,
  Generationen, Richtung) im `localStorage` gespeichert und beim nächsten
  Aufruf wiederhergestellt.
- **Gespeicherte Ansichten:** Die aktuelle Kombination aus Person, Ansicht,
  Generationen, Richtung, Zoom und Position lässt sich in der Steuerleiste
  unter einem Namen speichern (Tabelle `tree_views`, je Benutzer; gleicher Name
  überschreibt). Gespeicherte Ansichten erscheinen als Chips über dem Diagramm,
  werden per Klick geladen und lassen sich mit `×` löschen (CSRF-geschützt).

## Dateistruktur

```
grampsweb-php/
├── config.php              # Einstellungen (DB-Werte in config.db.php)
├── composer.json / composer.lock # Dev-Abhaengigkeit PHPStan (platform PHP 7.4)
├── phpstan.neon            # PHPStan-Konfiguration (Level 3, inkl. FPDF-Scan)
├── .github/workflows/ci.yml # CI-Matrix PHP 7.4/8.2/8.3/8.4/8.5 + MariaDB (Lint, PHPStan, Tests, Composer-Plattform)
├── install.php             # Einmaliger Installer (danach löschen!)
├── login.php / logout.php  # Anmeldung
├── forgot_password.php / reset_password.php # Passwort-Reset per E-Mail
├── security.php            # Kontosicherheit (E-Mail, TOTP-2FA, Sitzungen, Login-Historie)
├── error.php               # Saubere 403/404/500-Fehlerseite (ErrorDocument-Ziel)
├── .htaccess               # ErrorDocument 403/404/500, Options -Indexes
├── share.php               # Einstieg für öffentliche Lese-Links (Token, Ablauf, Cookie)
├── register.php            # Registrierung (wenn freigeschaltet)
├── password.php            # Passwort ändern
├── index.php               # Startseite
├── list.php                # Generische Listenseite (?type=people etc.)
├── people_search.php       # Autocomplete-Endpunkt für Personensuche
├── search.php              # Erweiterte Suche (Filter + gespeicherte Suchen)
├── search_suggest.php      # JSON-Endpunkt der globalen Suche (Strg+K)
├── person.php              # Personenprofil (?id=… oder ?gid=…)
├── family.php              # Familiendetail
├── event.php               # Ereignis-Detail
├── place.php               # Ort-Detail
├── source.php              # Quelle-Detail
├── media.php               # Medium-Detail (inkl. Datei-Upload/Ersetzen)
├── media_file.php          # Geschützte Auslieferung von Mediendateien (Login, Range, Cache)
├── citation.php            # Quellenzitat-Detail
├── repository.php          # Archiv-/Repository-Detail
├── note.php                # Notiz-Detail
├── blog.php / blog_post.php / blog_edit.php
├── tree.php                # Stammbaum (5 Ansichten, 0–10 Generationen)
├── tree_print.php          # Druckansicht (fit/Poster, A4–A0)
├── tree_print_css.php       # Dynamische @page-Regel für den Stammbaum-Druck
├── timeline.php            # Zeitleiste
├── lifespans.php           # Lebensdauern
├── map.php                 # Interaktive Landkarte (Leaflet/OpenStreetMap, Filter, Zeitachse, Heatmap)
├── map_data.php            # JSON-Marker, Bewegungen und Heatmap für die Landkarte
├── map_geojson.php         # GeoJSON-Export der Kartendaten (Orte/Ereignisse/Bewegungen)
├── place_tree.php          # Hierarchische Ortsansicht (places.parent_id)
├── quality.php             # Datenqualitätszentrum (Prüfungen, Filter, CSV, Korrekturlink)
├── quality_orphans.php     # Detailansicht verwaister Verknüpfungen (Zeilen je Gruppe, paginiert)
├── dna.php                 # DNA-Tests (Übersicht und Liste)
├── dna_test_edit.php       # DNA-Test anlegen/bearbeiten/löschen
├── dna_matches.php         # Match-Liste mit Suche, Filtern, gemeinsamen Vorfahren
├── dna_match_edit.php      # Match anlegen/bearbeiten/löschen + Vorfahren, Segmente, gemeinsame Matches
├── dna_chromosomes.php     # Chromosomenbrowser, Match-Cluster, Leeds-Gruppen, CSV-Exporte
├── dna_import.php          # DNA-Match-CSV-Import mit Mapping, Vorschau, Duplikatpruefung
├── edit.php                # Objekt anlegen (?type=…)
├── delete.php              # Objekt in den Papierkorb verschieben (POST + CSRF)
├── trash.php               # Papierkorb (je Benutzer; Admin mit Benutzerfilter)
├── duplicates.php          # Dublettenzentrale + Merge-Verlauf/Undo
├── merge.php               # Merge-Assistent (Feldwahl, Vorschau, Bestätigung)
├── importexport.php        # Import/Export-Hub
├── import.php / import_status.php / import_tick.php
├── import_worker.php / import_worker_cron.php
├── exportxml.php / exportgpkg.php / export.php / exportcsv.php / exportmedia.php
├── restore.php             # Geführter Restore-Assistent (Admin: Prüfung, DB/Medien/Konfiguration)
├── admin.php               # Administration (Einstellungen, Benutzer, Freigaben, Übersetzungen, E-Mail, Systemstatus inkl. Backups)
├── backup_download.php     # Admin-Download eines Backups (nur POST + CSRF; .zip/.gbak)
├── backup_cron.php         # Optionaler Cron-Einstiegspunkt für Backup + Housekeeping + Mail/Erinnerungen (CLI)
├── maintenance_rebuild.php # CLI: Audit/Rebuild abgeleiteter Tabellen, DB-Wartung, Session-/Temp-Hygiene, Thumbnails
├── benchmark.php           # CLI: wiederholbare Performance-Messläufe (Zeit/Queries/Speicher)
├── health.php              # Health-Endpunkt (JSON, 200/503, ohne Login)
├── users.php               # Alte Adresse → admin.php
├── reports.php             # Berichte (Druck/PDF)
├── tasks.php / bookmarks.php # Forschungsplaner/Aufgaben (Priorität, Frist, Erinnerung, Filter, Kalender) und Lesezeichen
├── ocr_media.php           # CLI: optionaler OCR-Lauf (Tesseract) für Bildmedien
├── verlauf.php / revisions.php
├── lang_switch.php         # Sprachumschaltung
├── docs/                   # Betriebs- und Coding-Doku (docs/.htaccess sperrt Webzugriff)
├── api/
│   └── index.php           # WebSync-API-Router (siehe unten)
├── includes/
│   ├── functions.php       # DB, Session, Auth, Helfer, Medien-Helfer
│   ├── install_lib.php     # Installer-Schema/Migration (schema.sql + Modul-Ensures + Prüfung)
│   ├── monitoring_lib.php  # Fehlerlog, Error-Handler, Systemstatus-Helfer, Health
│   ├── detail_helpers.php  # Gemeinsame Helfer für die Detailseiten
│   ├── crud_config.php     # Feld-Konfiguration für die Objekt-Bearbeitung
│   ├── crud_form.php       # Gemeinsame Bearbeitungs-/Speicherlogik
│   ├── trash_lib.php       # Papierkorb: Schnappschuss, Wiederherstellen, Leeren
│   ├── merge_lib.php       # Dublettenfindung, Merge-Plan/-Ausführung, vollständiges Undo
│   ├── gramps_import.php   # Gramps-XML-/GPKG-Import inkl. Medien-Dedup
│   ├── gedcom_import.php   # GEDCOM-5.5.1/7.0-Import
│   ├── xml_export.php      # Gramps-XML-Export (optional mit Medienpfad-Zuordnung für .gpkg)
│   ├── events_lib.php      # Ereignis-Bibliothek (Geburt/Tod-Ableitung)
│   ├── tree_lib.php        # Gemeinsame Baum-Datenfunktionen
│   ├── tree_view_lib.php   # Gespeicherte Baum-Ansichten, Zoom-/Positionshelfer
│   ├── tree_print_lib.php  # Druck-Layout, Papierformate, Kacheln
│   ├── tree_scope.php      # Sichtbare Personen je Baum-Ansicht
│   ├── tree_tabs.php       # Navigations-Tabs im Stammbaum-Bereich
│   ├── import_form.php / import_job_card.php / import_job_run.php / import_jobs.php
│   ├── websync_api.php     # WebSync-API: Auth, Export, Medien, Transaktionen
│   ├── websync_tasks.php   # WebSync-Aufgabenwarteschlange + Konfliktprotokoll
│   ├── websync_jsonl.php   # JSON-Lines-Export (Streaming, optional gzip)
│   ├── header.php / footer.php
│   ├── users_page.php      # Benutzerverwaltung (Rollen inkl. viewer/guest)
│   ├── share_page.php      # Verwaltung öffentlicher Lese-Links (Freigaben)
│   ├── search_lib.php      # Suchabfragen, Filter, Typauflösung, Schema
│   ├── reports_lib.php     # Berichtskatalog, Berichte, HTML-/Druck-/PDF-Ausgabe
│   ├── map_lib.php         # Kartenfilter, Marker/Bewegungen/Heatmap/Ortshierarchie/GeoJSON (DSGVO-gefiltert)
│   ├── dna_lib.php         # DNA-Schema/Validierung, Segmente, Chromosomen, Cluster, gemeinsame Matches
│   ├── quality_lib.php     # Qualitätsprüfungen, Dubletten-Kategorien, CSV-Export
│   ├── security_lib.php    # TOTP (RFC 6238), Sitzungen/Login-Historie, Passwort-Reset-Tokens
│   ├── mail_lib.php        # SMTP-Versand, Warteschlange mit Wiederholversuchen, Benachrichtigungen
│   ├── mail_page.php       # Admin-Karte E-Mail/SMTP/Warteschlange/Aufgaben-Erinnerungen
│   ├── tasks_lib.php       # Aufgaben (Priorität, Frist, Erinnerungen, Filter, Kalender) + Schema
│   ├── ocr_lib.php         # Medien-OCR (Tesseract optional, manueller Text, Status/Fehler)
│   ├── gpkg_export.php     # Gramps-Paket-Export (.gpkg tar.gz: data.gramps + Medien)
│   ├── lang_page.php       # Admin-Seite Übersetzungen (Abdeckung, Platzhalter, Datums-/Pluralregeln)
│   ├── backup_lib.php      # Backup (DB-Dump/Medien/Konfiguration, AES-256-GCM/.gbak), Restore-Test/-Assistent, Rotation, Housekeeping, Automatik
│   ├── backup_page.php     # Admin-Karte Backups & Housekeeping (Buttons, Verschlüsselung, Restore-Link, Einstellungen)
│   ├── cache_lib.php       # Dateicache/APCu, Datenrevision für ETags, Cache-Aufräumen
│   ├── derived_lib.php     # Audit/Rebuild/prune für person_names, Links, event_participants
│   ├── perf_lib.php        # Entwicklungsmodus: Request-/Query-/Speicher-Messung
│   ├── maintenance_lib.php # Session-/Import-Temp-Hygiene, wöchentliche ANALYZE/OPTIMIZE-Wartung
│   ├── system_status.php   # Admin-Seite Systemstatus/Monitoring
│   ├── fpdf.php            # PDF-Bibliothek für Berichte
│   └── .htaccess           # Sperrt direkten Web-Zugriff auf Includes
├── logs/                   # Laufzeit-Fehlerlog (error.log + Rotation; .htaccess schützt)
├── lang/                   # Sprachdateien de/en/it/fr/es (2023 Schlüssel je Sprache, UTF-8 ohne BOM, CRLF)
├── assets/img/flags/       # Sprachflaggen (de, gb, it, fr, es)
├── assets/css/style.css    # Designsystem (Tokens, moderne Optik, Mobile, A11y)
├── assets/css/utilities.css # Utility-Klassen (Ersatz statischer Inline-Styles)
├── assets/css/tree-print.css / report-print.css (+ -landscape) # Druck-Layouts
├── assets/js/site.js       # CSP-konforme UI-Helfer (data-confirm/-dialog/-css …)
├── assets/js/import-job.js # Live-Fortschritt Import-Job
├── assets/js/tree-print.js # Steuerung Stammbaum-Druck
├── assets/js/ui.js         # Mobile-Navigation + Dialog-Fokusfallen
├── assets/js/search.js     # Globale Suche (Strg+K, Pfeiltasten, Debounce)
├── assets/js/tree.js       # Baum-Zoom/Pan, Vollbild, Mini-Karte, Position
├── assets/js/media.js      # Medien-Lightbox und Drag-&-Drop-Upload
├── assets/js/map.js        # Leaflet-Karte: Cluster, Popups, Layer, Bewegungen, Heatmap, Zeitachse/Playback
├── assets/vendor/leaflet/  # Leaflet 1.9.4 + MarkerCluster 1.5.3 (lokal)
├── assets/media/           # Hochgeladene/entpackte Medien (+ .gitkeep, .htaccess)
├── test/                   # Tests/Testdaten (nur im Repo; test/.htaccess sperrt Webzugriff)
│   ├── test_lib.php        # Isolierte Temp-DB/Medienordner, Assertions, Cleanup
│   ├── import_test.php     # Gramps-XML/-GPKG- und GEDCOM-Import
│   ├── media_test.php      # Dateinamen, Dedup (.gpkg/media.checksum), Cleanup/Papierkorb
│   ├── crud_test.php       # CRUD, Validierung, Referenzen, Papierkorb/Wiederherstellen
│   ├── search_ui_test.php  # FULLTEXT-Suche, Indizes, Lazy-Loading
│   ├── privacy_test.php    # Rolle viewer, DSGVO-Maskierung, öffentliche Lese-Links
│   ├── media_gallery_test.php # Thumbnails (GD/Fallback), Galerie-Markup, Dropzone
│   ├── error_handling_test.php # Produktionsmodus, Logrotation, Fehlerseiten, Hinweise
│   ├── map_test.php        # Kartenfilter, Marker, DSGVO, Leaflet-Assets/CSP
│   ├── dna_test.php        # DNA-Tests/Matches, gemeinsame Vorfahren, Filter, Zugriffsschutz
│   ├── dna_import_test.php # DNA-CSV-Import (Anbieter, Mapping, Vorschau, Duplikate, Zuordnung), Leeds-Cluster
│   ├── websync_test.php    # WebSync-API End-to-End (HTTP + DB, inkl. JSONL/Queue/Konflikte)
│   ├── websync_queue_test.php # WebSync JSONL, Konfliktprotokoll, Queue/Resume (isoliert)
│   ├── duplicates_test.php    # name_key-Migration, Dubletten-Pagination/Kategorie-Filter, Merge/Undo
│   ├── install_test.php       # Installer-Schema (60 Tabellen inkl. Module/Spalten), Upgrade/Migration, name_key
│   ├── lang_test.php          # Sprachen/Parität, Platzhalter, Pluralformen, Datumsformate, Admin-Werkzeug
│   ├── backup_test.php        # Backup/ZIP, Restore-Test, Rotation, Housekeeping-Archive, Automatik
│   ├── extensions_test.php    # Datenqualität, DNA-Segmente/Cluster, verschlüsselte Backups/Restore, Mail/Reset, 2FA/Sitzungen, Aufgaben, GPKG/GEDCOM 5.5.1, Karte, OCR
│   ├── sync_handles_test.php  # sync_handles-Migration/Index, Waisenbereinigung, Merge/Trash/WebSync/Import
│   ├── optimizations_test.php # Cache/Invalidierung, Derived-Rebuild, responsive Medien, Perf, Wartung, Frontend, ETag
│   ├── lint.php / run_tests.php / ci_setup_db.php / server_router.php
│   └── ingalls.gramps / periodical.gramps / ... (Fixtures)

└── sql/
    ├── schema.sql          # Basisschema (55 Tabellen inkl. neuer Spalten; Installer/Module ergänzen auf 60)
    ├── sample_data.sql     # Optionale Beispieldaten (nicht vom Installer geladen)
    └── .htaccess           # Sperrt direkten Web-Zugriff auf SQL-Dateien
```

## Optionally: kurze URLs wie im Original

Eine `.htaccess` (Apache, `mod_rewrite`) kann z. B. `list.php?type=people`
auf `people` umbiegen. Unter XAMPP ist `mod_rewrite` meist aktiv; bei Bedarf
einfach eine `.htaccess` mit

```
RewriteEngine On
RewriteRule ^people$        list.php?type=people        [L,QSA]
RewriteRule ^families$      list.php?type=families      [L,QSA]
...
```

anlegen.

## Erweiterte Suche und globale Suche (Strg+K)

- **Globale Suche:** `Strg+K` (bzw. `Cmd+K` am Mac) oder der Suchknopf in der
  Kopfzeile öffnet einen Dialog über der aktuellen Seite. Bereits ab zwei
  Zeichen sucht `search_suggest.php` asynchron über alle 9 Objekttypen und
  zeigt bis zu 4 Treffer je Typ gruppiert an. Pfeiltasten wählen ein Ergebnis,
  `Enter` öffnet es, `Esc` schließt den Dialog. Über „Erweiterte Suche“ geht es
  mit dem Begriff direkt in die Vollsuche.
- **Erweiterte Suche** (`search.php`): durchsucht Personen, Familien, Ereignisse,
  Orte, Quellen, Zitate, Archive, Notizen und Medien (Textsuche über Namen,
  Gramps-IDs, Beschreibungen usw. inkl. Umlaut-Varianten) und kombinierbar mit
  Filtern. Personennamen mit mindestens 4 Buchstaben je Suchwort nutzen den
  FULLTEXT-Index (Wortanfang, Umlaut-Varianten wie `Guenter`/`Günter` und
  `Boettcher`/`Böttcher`); kurze Begriffe, Gramps-IDs, Sonderzeichen und die
  übrigen Objekttypen verwenden weiterhin die LIKE-Suche. Die Suche nach
  Partnernamen bei Familien ist als IN-Subquery formuliert und vermeidet
  korrelierte Vollscans. Filter:
  - **Ort** (Ortsname/Gramps-ID; für Personen, Familien, Ereignisse und Orte)
  - **Zeitraum** (Jahr von/bis; für Personen, Familien, Ereignisse, Zitate und
    Medien)
  - **Tag** (für alle Objekttypen mit Tags)
  - **Quelle** (Titel/Autor/Gramps-ID; für alle mit Quellen verknüpften Objekte)
  In der Gesamtansicht werden bis zu 8 Treffer je Typ angezeigt; bei Auswahl
  eines Objekttyps werden alle Treffer seitenweise geblättert. Nicht anwendbare
  Filterkombinationen werden für den jeweiligen Typ mit Hinweis übersprungen.
- **Gespeicherte Suchen** (Tabelle `saved_searches`): Jede Filterkombination
  lässt sich im Ergebnisbereich unter einem Namen speichern (gleicher Name
  überschreibt die eigene Suche), über die Liste „Gespeicherte Suchen“ per Klick
  wieder laden und löschen. Die Suchen gehören jeweils dem angemeldeten
  Benutzer; alle Aktionen sind CSRF-geschützt.

## Bearbeitung der Gramps-Objekte

In jeder Liste (`list.php?type=…`) sehen angemeldete Redakteure (Rolle
`admin` oder `editor`) einen **„＋ Neu“**-Button sowie pro Zeile
**Bearbeiten (✎)** und **Löschen (🗑)**. Gäste haben nur Lesezugriff.

**Bearbeiten direkt auf der Detailseite:** Jede Detailseite (Person, Familie,
Ereignis, Ort, Medium, Zitat, Quelle, Archiv, Notiz) hat oben rechts einen
**„✎ Bearbeiten“**-Knopf. Das Formular erscheint dann direkt auf dieser Seite –
im gleichen Design (Karte + Metadata-Tabelle), nicht mehr auf der alten
einfachen Eingabemaske. Nach dem Speichern kommt man automatisch zurück zur
Detailseite mit Hinweis „✓ Änderungen gespeichert“. `edit.php` bleibt nur noch
zum **Anlegen** neuer Objekte übrig („＋ Neu“ in den Listen).

- **Anlegen:** Die Gramps-ID wird automatisch vergeben (z. B. `I0042`, `F0007`,
  `E0015`, `P0031`, `S0009`, `C0003`, `R0002`, `N0005`, `O0004`).
- **Feldtypen:** Text, Datum, Zahl, Auswahlliste, Checkbox und
  **Referenzen** – bei Verweisen (z. B. Ort eines Ereignisses, Partner einer
  Familie) wird die **Gramps-ID** des Zielobjekts eingegeben (z. B. `I0004`);
  beim Speichern wird sie geprüft und aufgelöst.
- **Löschen:** mit Sicherheitsabfrage; referenzierende Objekte werden über
  foreign keys bereinigt (Kinder-Verbindungen einer Familie entfallen, zugeordnete
  Personen/Orte werden auf „leer“ gesetzt). Nicht mehr referenzierte
  Mediendateien werden dabei aus `assets/media/` entfernt.
- **Protokoll:** Jede Änderung (Angelegt/Geändert/Gelöscht) landet in der
  Tabelle `changes` und erscheint damit auch auf der Startseite
  („Zuletzt geändert“) sowie unter `verlauf.php`/`revisions.php`.
- **Hauptperson:** wird beim Setzen automatisch von anderen Personen entfernt.

## Berichte und PDF-Vorlagen

Die Berichtsübersicht (`reports.php`) gliedert alle Berichte für schnellen
Zugriff:

- **Wichtige Berichte** (direkt als Karten sichtbar):
  - **Ahnentafel** (`report=ancestor`): Vorfahren mit Kekulé-Nummern,
    Geburts-/Sterbedaten und Orten, 1–8 Generationen.
  - **Nachkommenliste** (`report=descendant`): nummerierte Nachkommen mit
    Generationen, Partnern und Lebensdaten, 1–6 Generationen.
  - **Familienblatt** (`report=family_group`): Eltern, Familienereignisse und
    Kinder einer Familie.
  - **Ortsverzeichnis** (`report=place_index`): alle Orte mit Typ,
    Verwaltungsangaben, Koordinaten sowie Ereignis- und Personenzahl
    (filterbar).
  - **Inventarbericht** (`report=inventory`): Objektbestand, Geschlechter,
    Geburts-/Sterbejahresspannen, häufigste Nachnamen und Ereignistypen,
    Medienbestand (Dateien, fehlende Dateien, Größe).
  - **Deckblatt** (`report=cover`): frei gestaltbares Deckblatt mit Titel,
    Untertitel, Autor/in und Hinweis.
- **Weitere Berichte & Prüfberichte** (aufklappbarer Bereich, nach Kategorien
  gruppiert): **Personenblatt** (`report=person`: Stammdaten, Ereignisse,
  Familien, Quellen), **Quellenverzeichnis** (`report=source_index`: Quellen
  mit Autor, Publikation, Archiv und Zitate, filterbar) sowie die
  Datenqualitätsberichte „Personen ohne Eltern“, „Personen über 100 Jahre ohne
  Sterbedatum“, „Mögliche doppelte Personen“ und „Garantiert doppelte
  Personen“.
- **Personen- und Familienauswahl:** Personenberichte nutzen die
  Personensuche (Name oder Gramps-ID); das Familienblatt akzeptiert die
  Familien-Gramps-ID. Personen- und Familienseiten verlinken direkt zu
  Ahnentafel, Nachkommenliste, Personenblatt bzw. Familienblatt.
- **Ausgabe:** Jeder Bericht ist als interaktive HTML-Seite verfügbar; über
  **Drucken** öffnet sich eine eigenständige Druckansicht (A4, Querformat bei
  breiten Tabellen), über **Als PDF exportieren** wird eine PDF mit FPDF
  erzeugt. Filter- und Personenauswahl bleiben in den Export-Links erhalten.

## Papierkorb

Beim Löschen eines Objekts (`delete.php` sowie die Löschaktionen auf
Personen- und Familienseiten) wird das Objekt nicht sofort entfernt, sondern
als Schnappschuss in der Tabelle `trash` abgelegt:

- **Pro Benutzer:** Jeder angemeldete Benutzer sieht unter **Papierkorb**
  (`trash.php`) nur die von ihm selbst gelöschten Objekte und kann sie
  wiederherstellen oder endgültig löschen.
- **Für Administratoren:** Admins sehen über den Filter „Alle Benutzer“ bzw.
  je Benutzer sämtliche Papierkorb-Einträge und können fremde Einträge
  wiederherstellen oder endgültig löschen.
- **Vollständige Sicherung:** Gesichert werden das Objekt selbst, kaskadierend
  gelöschte Unterdaten (z. B. Namen, Familien-Verknüpfungen, Zitate),
  Verknüpfungen, die durch `ON DELETE SET NULL` gelöst würden, sowie lose
  Verknüpfungen (Attribute, URLs, Tags, Notiz-Links, Objrefs, Lesezeichen).
- **Wiederherstellen:** Erfolgt mit der ursprünglichen internen ID und
  Gramps-ID. Existiert bereits ein Objekt mit dieser ID oder Gramps-ID, wird
  nicht wiederhergestellt und eine Meldung angezeigt.
- **Medien:** Die Mediendatei bleibt erhalten, solange der Eintrag im
  Papierkorb liegt (auch der Waisen-Cleanup schützt sie). Erst beim endgültigen
  Löschen wird die Datei entfernt, sofern kein anderer Datensatz sie nutzt.
- **Leeren:** „Papierkorb leeren“ löscht die eigenen Einträge; Admins können
  den gefilterten Benutzer oder mit „Alle Benutzer“ den gesamten Papierkorb
  endgültig leeren.

## Dubletten und Zusammenführen

Die **Dublettenzentrale** (`duplicates.php`) findet mögliche doppelte Personen,
Familien und Orte (normalisierte Namen, Daten/Orte, Partner/Kinder,
Alternativnamen, Koordinaten), sortiert sie nach *identisch / wahrscheinlich /
möglich* mit Begründung und bietet ein **Auswahlmenü für die Dubletten-Kategorie**
(Alle / Identisch / Wahrscheinlich / Möglich, mit automatischem Absenden; inkl.
Seitenzahlen der gefilterten Treffer; Auswahl bleibt beim Objekttyp- und
Seitenwechsel erhalten). Redakteure und Admins öffnen von dort oder über die
Listen-Auswahl den **Merge-Assistenten** (`merge.php`):

- **Feldwahl:** Jedes fachliche Feld ist einzeln wählbar (Vorbelegung: Ziel
  gewinnt); Beziehungen und lose Verknüpfungen (Ereignisse, Familien, Zitate,
  Notizen, Medien, Attribute, URLs, Tags, Lesezeichen, Aufgaben, Objrefs) werden
  vereinigt und Duplikate bereinigt. Bei Personen bleiben abweichende Namen als
  Alternativnamen erhalten.
- **Vorschau:** Zeigt vor dem Ausführen die Anzahl umgehängter/entfernter
  Verknüpfungen, geänderte Felder und Warnungen (z. B. Selbst-Ehe).
- **Protokoll und Undo:** Jeder Merge landet mit Vorher-/Nachher-Zustand,
  Quellzeile und Operationsprotokoll in `merge_log`. Über den Merge-Verlauf
  kann der Ersteller oder ein Admin die Zusammenführung **vollständig
  rückgängig machen** (Ziel und Quelle samt aller Verknüpfungen exakt wie
  vorher). Das ist nur möglich, solange das Ziel seit dem Merge unverändert ist
  und die Quell-IDs frei sind; sonst wird mit klarer Meldung abgebrochen.
- **WebSync:** Die Quell-Gramps-ID wird aus `sync_handles` entfernt und beim
  Undo wiederhergestellt; `updated_at` des Ziels wird angepasst.

## Massenbearbeitung

In den Listen (`list.php`) stehen Redakteuren und Admins Auswahl-Checkboxen
(„Alle auf dieser Seite“) und eine Aktionsleiste zur Verfügung:

- **Löschen (Papierkorb):** verschiebt alle ausgewählten Objekte in den eigenen
  Papierkorb (einzeln protokolliert, wiederherstellbar).
- **Tag hinzufügen / entfernen** (für alle Objekttypen mit Tags).
- **Privat setzen / entfernen** (Familien, Ereignisse, Zitate).
- **Zusammenführen:** bei genau zwei ausgewählten Personen/Familien/Orten wird
  direkt der Merge-Assistent geöffnet.

## Monitoring und Systemstatus

- **Zentrales Fehlerlog** (`app_errors`): PHP-Warnungen/-Fehler, unbehandelte
  Exceptions, fatale Fehler sowie fehlgeschlagene Import- und
  WebSync-Transaktionen werden mit Zeit, Quelle, Meldung, Request, Benutzer,
  IP und Datei/Zeile gespeichert. Unbehandelte Exceptions liefern eine
  neutrale Fehlerseite (bzw. JSON bei API-Aufrufen).
- **Admin → Systemstatus** (`admin.php?section=system`): PHP-Version und
  geladene/fehlende Erweiterungen, Datenbankgröße inkl. größter Tabellen und
  Bestandszahlen, Import-Worker-/Cron-Status (letzter Lauf, wartende/laufende/
  fehlgeschlagene Jobs, Heartbeat-Warnung), Medien-Waisen mit **„Waisen
  löschen“**-Button (Standard: vorherige Verschiebung in einen geschützten
  Backup-Ordner `logs/media-waisen-…`; Backup-Option abwählbar für direktes
  Löschen; CSRF-geschützt mit Bestätigungsdialog) sowie das Fehlerlog mit
  „Fehlerlog leeren“.
- **Cron-/Worker-Vermerk:** `import_worker_cron.php` und `import_worker.php`
  schreiben `import_worker_last_run` / `import_worker_last_mode` in `settings`.
- **Health-Endpunkt:** `GET health.php` liefert ohne Login JSON
  (`status: ok|error`, `checks.database`, `checks.schema`, `checks.media_dir`)
  mit HTTP **200** bzw. **503** und `Cache-Control: no-store`.

## Gramps-WebSync-API

Das offizielle **Gramps-Web-Sync-Addon** kann einen Gramps-Desktop-Baum mit
dieser Anwendung synchronisieren (Gramps → *Addons → WebSync*). Die API
liegt unter `api/index.php` und ist mit dem Plugin-Protokoll kompatibel
(Gramps 6.0 / Gramps Web API v3).

| Endpunkt | Methode | Zweck |
|---|---|---|
| `token/` | POST | Anmeldung mit Benutzername/Passwort → JWT |
| `token/sync/` | POST | Sync-Token gegen Access-Token tauschen |
| `metadata/` | GET | Server-Metadaten (API-Version, Task-Queue, Baumname) |
| `exporters/gramps/file` | POST / GET | Export anstoßen  `{"file_name": .}`; GET lädt direkt |
| `exporters/gramps/file/processed/{name}` | GET | Export-Datei laden (gzip) |
| `exporters/jsonl/file` | POST / GET | liefert absichtlich 404: das Gramps-WebSync-Plugin fällt dadurch auf den Gramps-XML-Export zurück (es erwartet unter `jsonl` native Gramps-JSON-Objekte) |
| `exporters/ndjson/file` | POST / GET | eigener JSON-Lines-Export: anstoßen (`file_name`, `url`) bzw. direkt streamen (`?compress=1` für gzip, `?gramps_id=` Filter) |
| `exporters/ndjson/file/processed/{name}` | GET | JSONL-Datei streamen (eine JSON-Zeile je Objekt; optional gzip) |
| `media/` | GET | Medienliste (`?filemissing=1`) |
| `media/{handle}/file` | GET / PUT | Datei laden/hochladen (Token auch per `?jwt=`) |
| `transactions/` | POST | Gramps-JSON-Transaktionen anwenden (`?force=1`; `?background=1` legt sehr große Batches als Aufgabe an → 202) |
| `transactions/conflicts` | GET | Konfliktprotokoll abfragen (Admin/Editor; Filter `task_id`, `gramps_id`, `conflict_type`, `limit`) |
| `tasks/` | GET | Eigene WebSync-Aufgaben (Admin: alle) |
| `tasks/{id}` | GET / POST | Aufgabe abfragen und nächsten Chunk verarbeiten (GET) bzw. fortsetzen (POST) |
| `tasks/{id}/resume/` | POST | Fehlgeschlagene/abgebrochene Aufgabe am gespeicherten Fortschritt fortsetzen |
| `users/-/access-tokens/sync/tokens/` | POST | Sync-Token (Geräteschlüssel) anlegen |
| `users/-/access-tokens/sync/tokens/{id}/` | DELETE | Sync-Token widerrufen |

**Plugin-Einrichtung:** In Gramps *Addons → WebSync* die Server-URL eintragen,
z. B. `https://localhost/grampsweb-php/api/` (bei selbstsigniertem Zertifikat
zuvor in den Windows-Wurzelspeicher übernehmen, sonst meldet Gramps
„Verbindung fehlgeschlagen“) sowie Benutzername und Passwort. Das Plugin
misst dann den Bestand ab, lädt den Export, überträgt fehlende Medien und
wendet Änderungen in beide Richtungen an. Nach erfolgreichen Transaktionen
mit Medienbezug werden nicht mehr referenzierte Dateien aus `assets/media/`
aufgeräumt; beim Ersetzen einer Mediendatei per Upload wird die alte Datei
entfernt, sofern sie nicht mehr referenziert ist.

**JSON-Lines, Aufgabenwarteschlange und Konfliktprotokoll (shared-hosting-tauglich):**

- **JSON-Lines-Export:** Der eigene, schlanke JSONL-Export liegt unter `exporters/ndjson/file`
  (`POST` liefert `file_name`/`url`, `GET processed/{name}` streamt die Datei, optional
  `?compress=1` für gzip und `?gramps_id=` als Filter). Er streamt mit konstantem Speicherbedarf
  (Keyset-Pagination) eine JSON-Zeile je Objekt mit `_class`, `handle`, `gramps_id`, `change`
  sowie Tabellenfeldern und wichtigen Verknüpfungen (Personen mit Namen/Geschlecht, Familien
  mit Eltern-/Kinder-Handles, Ereignisse mit Ort und Teilnehmern, Orte mit Eltern-Handle/
  Alternativnamen, Zitate mit Quellen-Handle). **Wichtig für das Gramps-WebSync-Plugin:** Die
  aktuelle Plugin-Version (Gramps 6.1) fragt `exporters/jsonl/file` ab und erwartet dort native
  Gramps-JSON-Objekte (`object_to_string`). Diese liefert der schlanke Export nicht; deshalb
  antwortet `exporters/jsonl/file` bewusst mit 404, worauf das Plugin automatisch auf den
  vollständigen Gramps-XML-Export zurückfällt (wie bisher, inkl. Medien und IDs).
- **Asynchrone Aufgabenwarteschlange ohne Cron/exec:** Sehr große Transaktionen
  (`?background=1` und mehr als `WS_ASYNC_THRESHOLD` = 50 Elemente) werden in `sync_tasks`
  gespeichert und mit HTTP **202** plus `{"task":{"id":...,"href":".../tasks/{id}"}}`
  beantwortet. Jeder `GET /api/tasks/{id}` verarbeitet kooperativ den nächsten Chunk
  (`WS_TASK_CHUNK_SIZE` = 20 Elemente) in einer eigenen DB-Transaktion; kein Hintergrundprozess,
  kein Cron und kein `exec` nötig (funktioniert auf Shared Hosting). Kleine Batches bleiben
  synchron (HTTP 200), damit bestehende Plugins/Clients unverändert weiterlaufen.
- **Wiederaufnahme nach Abbruch:** Der Fortschritt (`processed_items`, kumuliertes Ergebnis) wird
  zusammen mit jedem Chunk in derselben Transaktion gespeichert; bricht ein Request ab, setzt der
  nächste Abruf am gespeicherten Stand fort (Lock per MySQL `GET_LOCK`, das beim Verbindungsende
  automatisch frei wird). Fehlgeschlagene Aufgaben lassen sich per `POST /api/tasks/{id}/resume`
  oder `POST /api/tasks/{id}` am erhaltenen Offset fortsetzen.
- **Konfliktprotokoll:** Abweichungen vom Serverstand (`already_exists`, `not_found`,
  `invalid_item`) werden dauerhaft in `sync_conflicts` protokolliert (Objekt, Gramps-ID, Handle,
  Typ, Auflösung `rejected`/`forced`, Meldung, Details, Aufgabe, Benutzer, Zeit). Ohne `force=1`
  werden Konflikte abgelehnt (`ok=false`, Eintrag in `errors`); mit `force=1` (wie vom Plugin
  gesendet) werden sie angewendet und als `forced` protokolliert. Abfrage über
  `GET /api/transactions/conflicts`; der Admin-Systemstatus zeigt Aufgaben und letzte Konflikte.
  Die Tabellen `sync_tasks` und `sync_conflicts` legt `ws_ensure_schema()` automatisch an
  (zusätzlich in `sql/schema.sql`).

**Hinweise:**

- **Geschlecht und Medienverweise:** Das Plugin liefert das Geschlecht mit den
  Gramps-Konstanten `0` = weiblich, `1` = männlich, `2` = unbekannt; der
  Importer speichert daraus `F`/`M`/`U` in `people.sex`. `media_list`
  (Medienverweise) wird bei Personen, Familien, Ereignissen, Orten, Quellen,
  Zitaten und Archiven als `<objref>` übernommen; `ws_reconcile()` pflegt die
  Medienverweise (`object_objrefs`) bei ID-Wechseln und Löschungen mit.
- Die Access-Tokens sind JWTs mit `exp`-/`permissions`-Claims und werden
  serverseitig in der Tabelle `sync_tokens` geführt (gleitende Gültigkeit,
  30 Tage). Das Signiergeheimnis wird beim ersten Bedarf automatisch in
  `includes/websync_jwt.key` erzeugt und gehört **nicht** in Weitergaben.
- Rollen: `admin` und `editor` dürfen über die API auch schreiben,
  alle anderen sind lesend (Schreibversuche → 403).
- **HTTPS:** Die API läuft unter XAMPP standardmäßig auch über HTTP; für
  `https://localhost/...` muss das Apache-Zertifikat gültig sein und im
  Vertrauen des Clients liegen (Python/Gramps prüfen es gegen den
  Windows-Wurzelspeicher).
- **Tests:**
  - `php test/websync_test.php` — End-to-End-Prüfungen (HTTP + DB-Zustand inkl.
    JSONL-Export, Konfliktprotokoll, Aufgabenwarteschlange/Resume; legt Testobjekte
    mit Präfix `TST-` an und räumt sie am Ende auf)
  - `php test/websync_queue_test.php` — isolierter Test (Temp-DB) für JSONL-Struktur,
    Konfliktregeln, Chunk-Verarbeitung und Wiederaufnahme
  - `python test/plugin_sim.py` — simuliert die exakte Anfrage-Reihenfolge
    des Plugins inklusive TLS-Verifizierung; erwartet ein Admin-Testkonto
    `ws_pytest` (Passwort `PyTest!234`) in der Datenbank

## Performance und Medien

- **Datenbank-Indizes:** `people(surname, given_name)`, Geburts-/Sterbedaten,
  `events(date_val)` und `events(place_id, date_val)`,
  `families(marriage_date)`, `places(name)`, `repositories(name)` sowie
  FULLTEXT-Indizes auf `people(prefix, given_name, surname)`,
  `person_names(prefix, given_names, surname)`, `notes(text, gramps_id, note_type)`,
  `citations(page, text, gramps_id, date_raw)`,
  `sources(title, author, publication, gramps_id, call_number, abbrev, medium)`,
  `places(name, gramps_id, place_type, title, loc_*)`,
  `place_alt_names(name)` und `media(title, description, file_name, gramps_id, ocr_text)`
  (`GrampsImporter::ensureSchema()`, `search_ensure_indexes()`; Altinstallationen
  migrieren sich beim ersten Suchaufruf automatisch). Suchbegriffe mit Wörtern ab
  4 Buchstaben nutzen FULLTEXT (Prefix + Umlaut-Varianten), kurze Begriffe,
  Gramps-IDs und Sonderzeichen weiterhin LIKE.
- **Dubletten:** Die Personendubletten laufen über den indexierten Namensschlüssel
  `people.name_key` (Migration/Backfill automatisch über `people_ensure_name_key()`
  bzw. `GrampsImporter::ensureSchema()`, Pflege bei CRUD, Import und Merge/Undo). Die
  Dublettenseite lädt und berechnet nur die sichtbare Seite (20 Gruppen) samt
  Gesamtzahl; statt ~17.900 Personenzeilen werden pro Aufruf nur die Zeilen der
  sichtbaren Gruppen geladen (Familien und Orte ebenfalls seitenweise).
- **Listen:** Die Gesamtzahl wird ohne Darstellungs-JOINs/Ausdrücke berechnet.
  Sortierungen nach Kinderzahl bzw. Ereignisteilnehmern aggregieren einmal und
  holen nur die Seiteneinträge (erst IDs sortieren, dann Zeilen per Primärschlüssel);
  Familien-Sortierung nach Kindern nutzt eine aggregierte Tabelle.
- **N+1 beseitigt:** Detailseiten laden Notiz-Verknüpfungen (`note.php`) und
  Familienpartner (`family.php`) gebündelt; Lesezeichen (`bookmarks.php`) und
  Aufgaben (`tasks.php`) nutzen `bm_fetch_objects()`; Baum-Avatare werden in
  `tree_photo()` einmalig für alle Personen geladen.
- **Medien und Layout:** Medienbilder, Avatare und Thumbnails tragen
  `loading="lazy"`, `decoding="async"` sowie feste `width`/`height`-Attribute
  passend zu den CSS-Größen (`.profile-photo` 96/160 px, `.media-thumb` 32/40 px,
  Galerie-Karten 240×180 px, Baum-Avatare 38/46 px); kleine Sprachflaggen
  bleiben ohne Lazy-Loading, haben aber feste Maße und `decoding="async"`.
  Galerie-Vorschaubilder werden als 480-px-JPEG über `media_file.php?thumb=1`
  geliefert (Fallback Original); der `.thumbs/`-Cache liegt geschützt unter
  `assets/media/`.

## Fehlerbehandlung und Produktionsmodus

- **Betriebsmodus:** `config.php` definiert `APP_ENV` (Standard `production`,
  per Umgebungsvariable `GRAMPS_APP_ENV=development` für lokale Entwicklung).
  In Produktion setzt der Bootstrap `display_errors=0`,
  `display_startup_errors=0` und `log_errors=1`; PHP-Fehler werden nie an
  Besucher ausgeliefert.
- **Zentrales Fehlerlog:** `app_log()` schreibt in die Tabelle `app_errors`
  (Admin → Systemstatus) **und** in die rotierende Datei `logs/error.log`
  (max. 1 MB je Datei, 5 Backups; Pfad per `GRAMPS_LOG_DIR` änderbar). Die
  DB-Einträge werden automatisch nach `APP_LOG_RETENTION_DAYS` (90) Tagen bzw.
  auf `APP_LOG_MAX_ROWS` (2000) Einträge begrenzt (`app_errors_rotate()`).
  `logs/` ist per `.htaccess` gesperrt.
- **Saubere Fehlerseiten:** `error.php?code=403|404|500` rendert eine
  generische, gestaltete Fehlerseite ohne interne Meldungen/Stacktraces
  (`app_error_document()`); die Root-`.htaccess` verweist per `ErrorDocument`
  darauf (Pfad `/grampsweb-php/` bei anderem Unterordner anpassen).
  Unbehandelte Exceptions/Fatals liefern eine 500-Seite bzw. im API-Pfad JSON.
- **Produktionshinweise:** `monitoring_production_checks()` prüft HTTPS,
  vorhandenes `install.php`, `APP_ENV`, `display_errors` und Schreibbarkeit des
  Logordners und zeigt das Ergebnis im Systemstatus. `install.php` selbst
  warnt bei bereits abgeschlossener Installation und bei HTTP-Betrieb.

## Mehrsprachigkeit und Übersetzungen

- **Sprachen:** Deutsch (`de`), Englisch (`en`), Italienisch (`it`), Französisch (`fr`)
  und Spanisch (`es`); umschaltbar über den Sprachumschalter im Kopfbereich
  (`lang_switch.php`, Session/Cookie sowie dauerhaft am Benutzerkonto), die
  Standardsprache wird im Admin-Bereich festgelegt. Jede Sprachdatei enthält
  dieselben 2023 Schlüssel (UTF-8 ohne BOM, CRLF).
- **Fallback:** `L()` sucht den Schlüssel in der aktuellen Sprache, danach auf
  Englisch, dann auf Deutsch und gibt zuletzt den Schlüssel selbst aus. Fehlende
  Übersetzungen fallen nicht auf leere Texte zurück.
- **Pluralformen:** `Lp('schluessel', $anzahl, ...)` wählt zwischen
  `schluessel.one` und `schluessel.other` (Deutsch/Englisch/Italienisch/Spanisch:
  Einzahl nur bei 1; Französisch: 0 und 1 sind Einzahl). Gepflegte Pluralbasen:
  Zeitangaben (`time.*_ago`), DNA-Treffer/Segmente/Vorfahren, Suchtreffer,
  Listenzähler und Berichtszähler.
- **Datums- und Zeitformate:** `fmt_date()`/`fmt_datetime()` nutzen je Sprache
  `lang_date_format()` (DE `d.m.Y`, EN `Y-m-d`, IT/FR/ES `d/m/Y`);
  `fmt_date_long()` liefert lange Datumsangaben mit lokalisierten Monats- und
  Wochentagsnamen (z. B. „15. Januar 2027“, „January 15, 2027“,
  „15 gennaio 2027“, „15 janvier 2027“, „15 de enero de 2027“). Weitere
  Helfer: `lang_month_names()`, `lang_weekday_names()`, `lang_datetime_format()`.
- **Werkzeug für Übersetzungen:** `lang_audit()` prüft je Sprache fehlende,
  überzählige und leere Schlüssel, Platzhalterabweichungen (`%s`/`%d`) sowie
  fehlende Pluralformen. Die Admin-Seite **Administration → Übersetzungen**
  (`admin.php?section=sprachen`, `includes/lang_page.php`) zeigt eine Übersicht
  mit Schlüsselzahl, Datumsformat, Pluralregel und Beispieldaten sowie die
  konkreten Fehlerschlüssel. `test/lang_test.php` automatisiert dieselben
  Prüfungen inkl. Parität, HTML-Auszeichnungen, Datumsformaten und Pluralregeln.
- **Neue UI-Texte:** Schlüssel zuerst in `lang/de.php` und `lang/en.php`
  ergänzen, danach in `lang/it.php`, `lang/fr.php` und `lang/es.php` nachtragen;
  `%s`/`%d`-Platzhalter und HTML-Auszeichnungen (`<strong>`, `<code>`, …)
  unverändert übernehmen. Neue Schlüssel für die Admin-Übersicht werden in
  allen fünf Dateien gepflegt.

## Backups und Housekeeping

- **Manuelles Backup:** In **Administration → Systemstatus** erstellt die
  Schaltfläche „Backup jetzt erstellen“ ein vollständiges Archiv
  `grampsweb-backup-JJJJMMTT-HHMMSS.zip` mit Datenbank-Dump (`database.sql.gz`),
  allen Dateien aus `assets/media/` (ohne `.thumbs`-Cache), der Konfiguration
  (`config.php`, `config.db.php`, `.htaccess`, `includes/websync_jwt.key`, sofern
  vorhanden) und einem `manifest.json` mit Größen und SHA-256-Prüfsummen.
  Die ZIP-Erzeugung läuft in reinem PHP (Store-Methode, keine zip-Extension
  nötig); der Dump wird tabellenweise per unbuffered SELECT gestreamt und in
  INSERT-Blöcken (500 Zeilen) mit schnellem eigenem SQL-Escaping gzip-komprimiert
  geschrieben. Der Restore-Test liest den gzip-Dump chunkweise (ohne Zeilen-
  Schleife) und prüft weiterhin Header, Tabellenliste, Abschlussmarke sowie
  SHA-256. Live-Messung: Vollbackup 17,4 s → 6,8 s (Dump 15,9 s → ca. 4–5 s,
  Scan/Restore-Test 13,0 s → 0,5 s).
- **Geschützte Ablage & Download:** Backups liegen standardmäßig unter
  `logs/backups/` (per `.htaccess` gesperrt, konfigurierbar über
  `APP_BACKUP_DIR` bzw. `GRAMPS_BACKUP_DIR`). Der Download ist nur für
  angemeldete Administratoren über den Button in der Backup-Liste möglich
  (`backup_download.php`, POST mit CSRF-Token); jede Backup-Datei kann dort
  auch einzeln gelöscht oder erneut geprüft werden.
- **Restore-Test:** Jedes Backup wird nach der Erstellung automatisch geprüft
  („Restore-Test“): ZIP-Struktur und Manifest, vollständiges Entpacken und
  Prüfen des SQL-Dumps (Header, Tabellenliste, Abschlussmarke, SHA-256),
  Konfigurations- und Medien-Prüfsummen sowie Tabellenanzahl. Der Test
  verändert die Datenbank nicht und kann in der Liste jederzeit per Button
  wiederholt werden.
- **Rotation:** Nach jedem Backup werden nur die neuesten `backup_keep`
  Archive behalten (Standard 7, einstellbar 1–60); ältere ZIPs und
  Sidecar-Dateien werden entfernt.
- **Housekeeping:** Die Schaltfläche „Housekeeping jetzt ausführen“ verschiebt
  alte Einträge in die Archivtabellen `login_attempts_archive`,
  `import_jobs_archive` und `changes_archive` (Standardgrenzen: 30 / 90 / 365
  Tage, einstellbar). Bei `import_jobs` werden nur abgeschlossene oder
  fehlgeschlagene Jobs verschoben; wartende/laufende bleiben erhalten.
  Zugehörige temporäre Importdateien werden nach dem Verschieben entfernt.
  Zusätzlich bereinigt das Housekeeping verwaiste/doppelte `sync_handles`-Zuordnungen
  (Papierkorb-Objekte und ID-lose Events werden geschont); die Tabelle nutzt einen
  deckenden Index `(gramps_id, handle)` und eine kompakte `ref_type`-Spalte.
- **Optionale Automatik:** Die Checkbox „Automatisch jede Nacht (Backup +
  Housekeeping + Restore-Test)“ ist standardmäßig **aus**. Ist sie aktiv,
  läuft der Lauf einmal pro Kalendertag: ohne Cron beim ersten Admin-Aufruf
  des Tages, mit Cron über `php backup_cron.php` (optional `--force`).
  Backups werden nie ungefragt heruntergeladen oder veröffentlicht.

## Erweiterungen: Qualität, Kommunikation, Sicherheit, OCR

- **Datenqualitätszentrum (`quality.php`, `includes/quality_lib.php`):** Prüfungen
  für fehlende Geburtsdaten, unplausibles Alter ohne Sterbedatum, Sterbedatum vor
  Geburt, Personen ohne Quelle, Orte ohne Koordinaten, Medien ohne Datei,
  Ereignisse in der Zukunft, Selbstbeziehungen (Familie/Assoziation), verwaiste
  Verknüpfungen (Tags, Notizen, Objrefs, Zitat-/Kinder-/Assoziations-Tabellen),
  Dubletten nach Kategorie (identisch/wahrscheinlich/möglich, mit Direktlink
  zur Dublettenzentrale `duplicates.php`) und inkonsistente abgeleitete Tabellen.
  Verwaiste Verknüpfungen lassen sich je Gruppe in `quality_orphans.php`
  seitenweise im Detail ansehen (konkrete Verknüpfungszeilen mit Tabellenspalten).
  Jede Prüfung lässt sich filtern, als CSV exportieren und verlinkt auf Detail-/
  Korrekturseiten. Die Ergebnisse werden im App-Cache (Schlüssel mit
  Datenrevision, TTL 5 Minuten) vorgehalten und bei Datenänderungen invalidiert;
  die Dublettenzentrale ist über die Links in den Dublettenbefunden erreichbar
  und daher nicht mehr separat im Hauptmenü oder als eigener Button verlinkt.
- **E-Mail und Benachrichtigungen (`includes/mail_lib.php`,
  `includes/mail_page.php`):** Admin-Reiter **E-Mail** mit SMTP-Konfiguration
  (Server, Port, STARTTLS/SSL/keine, Benutzer, Passwort, Absender, Testmail),
  Warteschlange (`mail_queue`) mit bis zu drei Versuchen, manuellem Verarbeiten
  und erneutem Einreihen fehlgeschlagener Nachrichten. Passwort-Reset über
  `forgot_password.php`/`reset_password.php`, Hinweise bei Registrierung und
  Rollenfreigabe, Admin-Benachrichtigung bei fehlgeschlagenen automatischen
  Backup-/Housekeeping-Läufen und optionale Aufgaben-Erinnerungen. Die
  Warteschlange wird bei Admin-Aufrufen (gedrosselt), per `backup_cron.php`
  und über die Buttons verarbeitet; ohne SMTP-Aktivierung bleibt alles lokal.
- **Kontosicherheit (`security.php`, `includes/security_lib.php`):**
  E-Mail-Adresse, TOTP-Einrichtung mit Geheimnis/otpauth-Link und
  Wiederherstellungscodes, Deaktivierung mit Passwortbestätigung, Liste aktiver
  Sitzungen mit Einzel-/Sammelwiderruf und Login-Historie (Admins können alle
  Einträge einblenden). Login-Token und Passwort-Reset-Tokens werden nur als
  SHA-256-Hash gespeichert; Sitzungen können serverseitig widerrufen werden.
- **Forschungsplaner (`tasks.php`, `includes/tasks_lib.php`):** Aufgaben mit
  Priorität (hoch/normal/niedrig), Frist, optionalem Erinnerungsdatum und
  Verknüpfung zu beliebigen Objekttypen; Filter nach Status, Priorität, Frist
  (offen/überfällig/in 7 Tagen) und Suche; Board- und Monatskalender-Ansicht
  mit Navigation, Bearbeiten, Statuswechsel und Erinnerungsversand.
- **Export:** `exportgpkg.php` erzeugt ein Gramps-Paket (`.gpkg`, gzip-tar) mit
  gzip-komprimiertem `data.gramps` und allen vorhandenen Mediendateien; die
  Medienpfade im XML werden auf sichere relative Paketpfade abgebildet.
  `export.php?v=551` liefert GEDCOM 5.5.1; beide Exporte stehen im
  Import/Export-Menü.
- **Medien-OCR:** `media.php` zeigt OCR-Status/Text und erlaubt Redakteuren
  manuelles Erfassen oder den Aufruf von Tesseract (sofern `proc_open` und
  Binary verfügbar; sonst klarer Hinweis). `ocr_media.php --all` bzw.
  `--id=N` verarbeitet Bilder per CLI, `--force` auch bereits bearbeitete.
  OCR-Text wird in der Medien-Suche durchsucht und in Galerie-Karten als
  Auszug angezeigt; Fehler werden je Medium gespeichert, ohne Text zu verlieren.
- **Verschlüsselte Backups & Restore:** Backups können optional mit Passwort
  erstellt werden (`grampsweb-backup-…​.gbak`, AES-256-GCM mit
  PBKDF2-SHA256, 100.000 Iterationen, Magic/Salt/IV/Tag-Container). Der
  Restore-Assistent (`restore.php`) prüft das Archiv (inkl. Passwort), zeigt
  Tabellen-/Medien-/Konfigurationsumfang, stellt ausgewählte Bestandteile
  wieder her und kann vorher automatisch ein Sicherheitsbackup anlegen.

## Performance, Cache und Wartung

- **Cache:** `includes/cache_lib.php` nutzt APCu (falls verfügbar) oder einen
  Dateicache unter `APP_CACHE_DIR` (Standard `logs/cache`, per `GRAMPS_CACHE_DIR`
  änderbar, eigener `.htaccess`-Schutz). Gecacht werden Startseiten-Daten
  (Hauptperson, Jahrestage, Statistikzähler, letzter Blogbeitrag, letzte
  Änderungen), das gerenderte Baum-HTML (Person/Ansicht/Generationen/Sprache/
  Datenschutz) und der Gramps-XML-Export. `app_cache_clear()` leert den Cache
  und erhöht die Datenrevision (`app_data_revision()`); aufgerufen nach CRUD,
  Blog-Änderungen, Papierkorb, Merge/Undo, Import, WebSync-Transaktionen und
  Uploads.
- **Responsive Medien:** Thumbnails werden in 240/480/960 px erzeugt; WebP und
  AVIF kommen automatisch dazu, wenn GD/Imagick es unterstützen. Galerien und
  Medienseite nutzen `srcset`/`sizes` (mit `<picture>`/WebP/AVIF-Quellen, wenn
  verfügbar), `media_file.php` akzeptiert `size`/`format` (ETag inklusive
  Variante), `media_warm_thumbs()` wärmt den Cache vor, `media_cleanup_thumbs()`
  entfernt veraltete Varianten. Für die Auslieferung kann optional der Webserver
  per `X-Sendfile`/`X-Accel-Redirect` übernehmen (siehe Medienzugriff); die
  Session wird vor dem Streamen freigegeben, damit parallele Downloads nicht
  blockieren.
- **Performance-Monitoring & Benchmark:** Im Entwicklungsmodus (`APP_ENV=development`
  oder `GRAMPS_PERF=1`) liefert der Footer einen HTML-Kommentar mit Dauer,
  Query-Anzahl und Speicher; `php benchmark.php [--json] [--repeat=N]` misst
  Startseiten-Cache, Suche (inkl. FULLTEXT-Fälle `search_ft_notes`,
  `search_ft_citations`, `search_ft_sources`, `search_ft_places`,
  `search_ft_media`), Baum-Suche, Dublettenseite, JSONL-Sample,
  Derived-Audit und DB-Ping. Optional `GRAMPS_BENCH_BUDGET_MS` für Exit-Code 1
  bei Überschreitung.
- **WebSync:** Gramps-XML-Export wird pro Datenrevision gecacht und liefert
  `ETag`/304 bei `If-None-Match`; JSONL-Export und Medien-Download setzen
  ebenfalls `ETag`/304. Chunk-Größen sind über `GRAMPS_WS_CHUNK_SIZE` und
  `GRAMPS_WS_ASYNC_THRESHOLD` tune-bar (JSONL-Chunk 500).
- **Abgeleitete Tabellen:** `derived_tables_audit()` prüft `person_names`,
  `person_name_surnames`, `note_links`, `tag_links` und `event_participants`;
  `derived_tables_rebuild()` repariert gebündelt (fehlende Primaernamen/-nachnamen,
  Primärflags, Orphans), `derived_tables_prune_orphans()` wird nach Merge/Import
  und im Housekeeping genutzt. CLI: `php maintenance_rebuild.php --audit|--rebuild`.
- **DB-Wartung & Hygiene:** Das Housekeeping (Button/Nachtlauf) bereinigt
  zusätzlich abgelaufene PHP-Sessions, alte nicht aktive Import-Temp-Dateien
  (`import_jobs_dir()`, 7 Tage), verwaiste derived-Verknüpfungen und führt
  wöchentlich `ANALYZE`/`OPTIMIZE TABLE` aus (fragmentierte Tabellen; `--force`
  im CLI erzwingt alles). Einzelbefehle:
  `php maintenance_rebuild.php --db-maintenance|--sessions|--temp-cleanup|--warm-thumbs|--all`.
- **Frontend:** Jede Seite lädt nur die benötigten Skripte (`site.js`, `ui.js`,
  `search.js` immer; `people-picker`, `tree`, `import-job`, `media` nur auf den
  passenden Seiten bzw. per `$extra_js`), alle mit `defer`; CSS wird per
  `preload` angeboten; Navigations-/Such-Icons kommen aus dem lokalen
  SVG-Sprite `assets/img/icons.svg` (`ui_icon()`).

## Tests und CI

Die automatisierte Testsuite liegt unter `test/` (nur im Git-Repo, nicht in der
Live-Webroot; `test/.htaccess` sperrt den Web-Zugriff).

```bash
composer install                 # Dev-Abhaengigkeit PHPStan
php test/lint.php                # php -l ueber alle Projektdateien
vendor/bin/phpstan analyse       # statische Analyse (Level 3)
php test/run_tests.php           # Isolierte Tests (+ WebSync, wenn GRAMPS_TEST_BASE gesetzt)
php test/websync_test.php        # WebSync End-to-End gegen laufenden Server
```

- **Isolierte Tests:** `import_test.php` (Gramps `.gramps`/`.gpkg`, Ersetzen/Wipe,
  GEDCOM 5.5.1, Basisschema mit 55 Tabellen), `media_test.php` (Umlaute/Dateinamen,
  GPKG-Deduplizierung gleicher Bytes, Cleanup mit Dry-Run/Backup/`keep`/Papierkorb-
  Schutz), `crud_test.php` (Validierung, Anlegen/Bearbeiten/Loeschen,
  Referenzaufloesung, `person_names`-Spiegelung, Protokoll, Papierkorb-Restore),
  `search_ui_test.php` (FULLTEXT-Indizes und Personensuche inkl.
  Umlaut-Varianten, LIKE-Fallback, Familiensuche ohne korreliertes `EXISTS`,
  gebuendeltes Laden mit `bm_fetch_objects()`, Lazy-Loading-Attribute) und
  `privacy_test.php` (Rolle `viewer`, DSGVO-Maskierung für Gäste, Lebend-Regel
  in PHP/SQL, Sichtbarkeit verknüpfter Objekte, Mediendatei-Sperre sowie
  Gültigkeit, Widerruf und Ablauf öffentlicher Lese-Links) und
  `media_gallery_test.php` (Thumbnail-Erzeugung via GD bzw. Original-Fallback,
  Thumbnail-Cleanup, Galerie-Markup/Lightbox-Attribute, DSGVO-Filter für
  Medien, Drag-&-Drop-Markup; mit `php -d extension=gd test/media_gallery_test.php`
  wird der GD-Pfad lokal mitgetestet) sowie `error_handling_test.php`
  (Produktionsmodus/display_errors, DB- und Datei-Logrotation, saubere
  403/404/500-Seiten, ErrorDocument, Produktionshinweise), `websync_queue_test.php`
  (JSONL-Export, Konfliktprotokoll, Aufgabenwarteschlange mit Chunks und Wiederaufnahme),
  `duplicates_test.php` (name_key-Migration/Index, Pflege bei CRUD/Import/Merge/Undo,
  paginierte Person-/Familien-/Orts-Dubletten), `install_test.php` (frische Installation
  mit 60 Tabellen, Upgrade älterer Stände, name_key-Backfill), `map_test.php`
  (Kartenfilter/-marker, DSGVO, Leaflet/CSP), `dna_test.php` (DNA-Tests und
  Matches, Validierung, Personenauflösung, gemeinsame Vorfahren, Suche/Filter/
  Pagination, Zugriffsschutz), `dna_import_test.php` (CSV-Parser/Encoding,
  Anbieter-Spaltenzuordnung für Ancestry/MyHeritage/FTDNA/23andMe/GEDmatch,
  Vorschau mit Duplikatprüfung und automatischer Zuordnung, idempotenter
  Import, Leeds-Gruppen inkl. manueller Korrektur und CSV-Exporte),
  `lang_test.php` (fünf Sprachen mit Parität,
  Platzhalter-/HTML-Prüfung, Pluralformen inkl. französischer 0/1-Regel,
  Datums-/Monatsformate, Admin-Werkzeug, Flaggen, UTF-8/CRLF) und
  `backup_test.php` (Backup-ZIP mit DB-Dump/Medien/Konfiguration, Manifest,
  Restore-Test inkl. Erkennung manipulierter Archive, Rotation,
  Housekeeping-Archivtabellen, optionaler nächtlicher Lauf), `extensions_test.php`
  (Datenqualität, DNA-Segmente/Cluster, verschlüsselte Backups + Restore,
  E-Mail-Warteschlange/Passwort-Reset, TOTP/Sitzungen/Login-Historie,
  Forschungsplaner, GPKG/GEDCOM 5.5.1, Karten-Migration/Heatmap/Ortshierarchie/
  GeoJSON, Medien-OCR inkl. Suche/Galerie), `sync_handles_test.php`
  (Handle-Migration/Index, Waisenbereinigung, Papierkorb-/Merge-/WebSync-/
  Import-Bereinigung) und `optimizations_test.php` (Cache/Invalidierung,
  Derived-Rebuild, responsive Medien, Performance-Messung, Session-/Temp-/
  DB-Wartung, bedingte Skripte/SVG-Sprite, WebSync-ETag).
  Sie legen temporaere Datenbanken und Medienordner an und raeumen sie am Ende
  vollstaendig auf; Live-Daten und `assets/media/` werden nie beruehrt.
- **Testkonfiguration:** Fuer CI/Testlaeufe werden `GRAMPS_TEST_DB_NAME`,
  `GRAMPS_TEST_DB_HOST/PORT/USER/PASS` und `GRAMPS_TEST_MEDIA_DIR` ausgewertet
  (`config.php`, `media_dir()`); im Normalbetrieb bleiben sie ungesetzt.
  `GRAMPS_TEST_BASE` setzt die Server-Basis-URL fuer den WebSync-Test
  (Standard: `http://localhost/grampsweb-php/`).
- **GitHub Actions (`.github/workflows/ci.yml`):** Matrix **PHP 7.4 und 8.2–8.5**
  mit MariaDB 10.6; Ablauf: Composer-Validierung (`composer validate`,
  `composer check-platform-reqs --lock`), Composer-Install (Lock mit Platform
  PHP 7.4), `php test/lint.php`, PHPStan (2.2+), Testdatenbank via
  `test/ci_setup_db.php`, PHP-Built-in-Server mit `test/server_router.php`,
  danach `php test/run_tests.php` inklusive WebSync-Test. PHP läuft in der CI
  mit `error_reporting=E_ALL` und `display_errors=On`, damit Deprecations in
  PHP 8.3/8.4/8.5 sichtbar sind.
- Weitere manuelle Tests: `php test/import_cli.php test/ingalls.gramps` und
  `python test/plugin_sim.py` (Plugin-Simulation mit TLS, Testkonto `ws_pytest`).

## Nächste Schritte (Vorschlag)

1. ~~Gramps-Web-API-Kompatibilität~~ ✅ erledigt (siehe Abschnitt oben)
2. ~~Druckfunktion für Stammbaum-Diagramme~~ ✅ erledigt (`tree_print.php`)
3. ~~Medien-Deduplizierung und Aufräumen verwaister Dateien~~ ✅ erledigt
4. ~~Landkarte und DNA-Verwaltung~~ ✅ erledigt (`map.php`, `dna.php`)
5. Offene optionale Erweiterungen:
   - JSON-Lines-Export (`exporters/ndjson/file`)
   - Hintergrund-Task-Verarbeitung für sehr große WebSync-Transaktionen
   - `test/` und `install.php` in Produktivumgebungen absichern bzw. entfernen
