# Coding-Standards und PHP-8.5-Bereitschaft

## 1. PHP-Version und Kompatibilität

- Zielbasis ist **PHP 7.4**; CI-getestet wird mit PHP 7.4 sowie PHP 8.2–8.5. Keine
  PHP-8-only-Syntax (`match`, Named Arguments, Union Types, `?->`, Enums,
  Readonly Properties, Constructor Promotion) verwenden. Polyfills für
  `str_contains`, `str_starts_with`, `str_ends_with` stehen in
  `includes/functions.php`.
- Typen immer explizit nullable schreiben (`?string $x = null`), nie implizit
  nullable – PHP 8.4+ deprecated das. Geprüft per Tokenizer: keine impliziten
  nullable Parameter.
- Keine dynamischen Properties: Klassen deklarieren alle Eigenschaften
  explizit (geprüft für `GrampsImporter`, `GedcomImporter` und übrige Klassen).
- Keine entfernten/deprecated Funktionen: kein `strftime`, `each`,
  `create_function`, `utf8_encode/decode`, `money_format`, `mysql_*`,
  `ereg*`, `${var}`-Interpolation. `fputcsv()` wird mit explizitem
  Escape-Parameter (`';', '"', '\\'`) aufgerufen (PHP 8.4/8.5-konform).
- **PHP-8.5-Bereitschaft:** `php -l` über alle Dateien, Tokenizer-Scan auf
  o. g. Muster, Laufzeittests mit `error_reporting(E_ALL)` und ohne
  Warnungen/Deprecations. Kein `curl_close()` in der Live-App; falls künftig
  verwendet, auf PHP-8.5-Deprecation achten.
- Neue PHP-Funktionen nur nutzen, wenn ein Polyfill in `includes/functions.php`
  existiert.

## 2. Sicherheit

- **Ausgabe:** Alle dynamischen Texte mit `e()` (HTML-escaped) ausgeben;
  Attribute mit doppelten Anführungszeichen und `e()`.
- **SQL:** Ausschließlich PDO-Prepared-Statements mit Platzhaltern; Tabellen-
  und Spaltennamen nur aus festen Whitelists.
- **Authentifizierung/Rollen:** `require_login()` auf allen Seiten,
  `require_editor()`/`is_editor()` für Schreibaktionen, `csrf_check()` für alle
  POST-Formulare; CSRF-Token mit `csrf_token()`. Rollen: `admin`, `editor`,
  `viewer` (nur lesen, Vollzugriff auf alle Daten) und `guest` (nur lesen,
  DSGVO-eingeschränkt). Für Gast-/Freigabe-Ansichten `is_privacy_restricted()`
  verwenden und neue Abfragen mit `privacy_living_sql()` bzw. den
  `privacy_*_condition_sql()`-Helfern filtern; Personennamen über
  `privacy_person_name()` ausgeben.
- **Öffentliche Lese-Links:** Nur über `share.php` mit gehashtem Token
  (`share_token_hash()`), Ablaufdatum und Widerruf; die Whitelist in
  `share_script_allowed()` begrenzt den Zugriff auf schreibgeschützte Seiten.
  Lese-Links erhalten niemals Schreibrechte und behandeln Besucher wie Gäste.
- **CSP ohne `unsafe-inline`:**
  - Keine `<script>`-Blöcke, keine `style="..."`-Attribute, keine
    `<style>`-Blöcke und keine Inline-Event-Handler (`onclick`, `onsubmit`,
    `onchange`, `onerror` …) in Templates.
  - Skripte als Dateien unter `assets/js/` mit `defer` einbinden; Verhalten
    über `data-*`-Attribute steuern (`assets/js/site.js`):
    `data-confirm`, `data-open-dialog`, `data-close-dialog`,
    `data-action="print"`, `data-auto-print`, `data-lang-preview`,
    `data-lang-switch`, `data-auto-submit`, `data-export-choice`,
    `data-hide-on-error`, `data-css`.
  - Dynamische CSS-Werte (Farben, Positionen, Größen) als JSON in `data-css`
    ausgeben (`e(json_encode([...]))`) und per CSSOM in `site.js` setzen.
  - Statische Styles als Utility-Klassen (`assets/css/utilities.css`) oder
    semantische Klassen in `assets/css/style.css`; Druck-Layouts in
    `assets/css/tree-print.css`, `assets/css/report-print.css`; dynamische
    `@page`-Größe über `tree_print_css.php`.
  - Keine externen Skripte, Styles, Fonts oder Frames (CSP `'self'`).
- **Dateirechte:** `config.db.php`, `includes/websync_jwt.key` und Backups
  schützen; `.htaccess` in `includes/`, `sql/`, `docs/`, `test/` und
  `assets/media/` nicht entfernen.
- **Medien:** Dateinamen mit `media_sanitize_file_name()` bereinigen;
  Auslieferung ausschließlich über `media_file.php` (auch Thumbnails via
  `?thumb=1`, Fallback Original ohne GD/Imagick). Galerien über
  `dt_media_gallery()`/`dt_media_gallery_section()`, Uploads über
  `dt_upload_dropzone()` mit progressivem Drag-&-Drop; Thumbnail-Cache liegt in
  `.thumbs/` unter `assets/media/` und wird über `media_url($datei, true)`
  referenziert.
- **Fehlerbehandlung/Produktionsmodus:** Fehler nie direkt ausgeben; zentral
  über `app_log()` protokollieren (DB `app_errors` + rotierende Datei
  `logs/error.log`). `APP_ENV=production` (Standard) setzt `display_errors` aus;
  für Entwicklung `GRAMPS_APP_ENV=development` verwenden. Besucher sehen nur
  generische Seiten aus `app_error_document()` (403/404/500, `error.php`);
  keine Exception-Texte, Dateipfade oder Stacktraces in Antworten. Rotation
  nicht umgehen: `APP_LOG_RETENTION_DAYS`, `APP_LOG_MAX_ROWS`,
  `APP_LOG_FILE_MAX_BYTES`, `APP_LOG_FILE_KEEP` und `GRAMPS_LOG_DIR` beachten.

## 3. Datenbank und Schema

- Jede Schemaänderung doppelt pflegen: `sql/schema.sql` **und**
  `GrampsImporter::ensureSchema()`. DDL idempotent halten
  (`CREATE TABLE IF NOT EXISTS`, Spaltenprüfung vor `ALTER TABLE`).
- Laufzeit-`ensureSchema()`-Aufrufe nur außerhalb laufender Transaktionen
  (DDL committet implizit).
- Bezeichner: Tabellen/Spalten `snake_case`, Indizes `idx_*`, Unique-Keys
  `uq_*`, Foreign Keys `fk_*`, FULLTEXT-Indizes `ft_*`.
- Performance-Indizes und FULLTEXT-Indizes (`ft_people_name` auf
  `people(prefix, given_name, surname)`, `ft_person_names` auf
  `person_names(prefix, given_names, surname)` sowie `ft_notes_search`,
  `ft_citations_search`, `ft_sources_search`, `ft_places_search`,
  `ft_place_alt_names_name`, `ft_media_search`) über `ensureIndex()` in
  `GrampsImporter::ensureSchema()` und `search_ensure_indexes()` pflegen.
  Die FULLTEXT-Bedingung (`search_fulltext_query()`) nur für reine
  Buchstaben-Tokens ab 4 Zeichen verwenden; kurze Begriffe, Gramps-IDs und
  Sonderzeichen fallen auf `search_like_cond()` zurück. Bei neuen FULLTEXT-
  Indizes immer die Spaltenliste im `MATCH(...)` exakt gleich halten.
- Keine `db()`-Aufrufe in Funktionen, die mit einer abweichenden PDO-Instanz
  arbeiten sollen (z. B. Import/WebSync/Tests).

## 4. Internationalisierung

- Jeder neue UI-Text in **allen fünf** Sprachdateien `lang/de.php`,
  `lang/en.php`, `lang/it.php`, `lang/fr.php` und `lang/es.php`; UTF-8 ohne BOM,
  CRLF-Zeilenenden, identische Schlüssel in gleicher Reihenfolge (2023 Schlüssel).
- Ausgabe im PHP-Code über `L('schluessel', ...)`; Platzhalter mit `%s`/`%d` und
  `vsprintf`-sicheren Argumenten. Platzhalter und HTML-Auszeichnungen
  (`<strong>`, `<code>`, `&rarr;` …) müssen in allen Übersetzungen unverändert
  erhalten bleiben. Fallback-Kette in `L()`: aktuelle Sprache → Englisch →
  Deutsch → Schlüssel.
- **Pluralformen:** `Lp('basis', $anzahl, ...)` mit Schlüsseln `basis.one` und
  `basis.other` verwenden (nicht selbst „1/2“-Texte zusammenbauen). Regeln über
  `lang_plural_category()`: Deutsch/Englisch/Italienisch/Spanisch trennen bei 1,
  Französisch behandelt 0 und 1 als Einzahl. Neue Pluralbasen in
  `lang_plural_bases()` und in allen fünf Sprachdateien ergänzen.
- **Datums-/Zeitausgabe:** keine hartkodierten Formate wie `date('d.m.Y')` in
  Templates; stattdessen `fmt_date()`, `fmt_datetime()`, `fmt_date_long()`
  (bzw. `lang_date_format()`/`lang_datetime_format()`) und Monats-/Wochentagsnamen
  aus `lang_month_names()`/`lang_weekday_names()` nutzen. Neue Formate nur
  zentral in `lang_date_format()` ergänzen.
- **Prüfung:** `lang_audit()` bzw. `test/lang_test.php` prüft Parität, leere
  Schlüssel, Platzhalter und Pluralformen; Admin-Übersicht:
  `admin.php?section=sprachen` (`includes/lang_page.php`).
- Keine fest codierten deutschen Texte in neuen Templates (außer technische
  Bezeichner/SQL).

## 5. CSS und JavaScript

- Design-Tokens aus `assets/css/style.css` (`--primary`, `--text-dim`,
  `--border`, …) verwenden; Systemschriften, keine Google Fonts.
- Wiederkehrende Styles als semantische Klassen; einmalige/statische
  Inline-Styles sind als Utility-Klassen in `assets/css/utilities.css`
  gebündelt (`!important`, um das frühere Inline-Verhalten zu erhalten).
- JavaScript progressiv und ohne Inline-Code; DOM-Zugriffe über IDs/`data-*`,
  keine `innerHTML`-Eingaben ohne Escaping.
- Barrierefreiheit: Labels, `aria-*`, Fokusführung in Dialogen, Touch-Ziele
  ≥ 44 px, `prefers-reduced-motion` respektieren.
- Medienbilder erhalten `loading="lazy"`, `decoding="async"` und feste
  `width`/`height`-Attribute passend zur CSS-Größe (gegen Layout-Verschiebungen);
  kleine UI-Symbole wie Sprachflaggen bleiben ohne Lazy-Loading, haben aber
  feste Maße.

## 6. Tests und Qualitätssicherung

- Vor jedem Commit: `php test/lint.php` (entspricht `php -l` über alle
  PHP-Dateien), `node --check` über geänderte JS-Dateien, CSS-Klammern prüfen,
  Sprachschlüssel-Parität prüfen.
- **PHPStan (Level 3):** `composer install` und
  `vendor/bin/phpstan analyse --no-progress` (Konfiguration `phpstan.neon`,
  Dev-Abhängigkeit `phpstan/phpstan` 2.2+ mit Plattform PHP 7.4.33).
- **Automatisierte Tests** (`test/run_tests.php`):
  - `import_test.php`: Gramps-XML/-GPKG (ingalls/periodical), Ersetzen/Wipe,
    GEDCOM-5.5.1-Import, Basisschema (55 Tabellen)
  - `media_test.php`: Dateinamen/Umlaute, GPKG-Dedup (gleiche Bytes über
    Dateiname und `media.checksum`), Cleanup (Dry-Run, Backup, Löschen, keep,
    Papierkorb-Schutz), `media_delete_file_if_unreferenced`
  - `crud_test.php`: Validierung, Anlegen/Bearbeiten/Löschen aller
    Objekttypen, Referenzauflösung, `person_names`-Spiegelung,
    Änderungsprotokoll, Papierkorb/Wiederherstellen/endgültig Löschen
  - `dna_import_test.php`: DNA-Match-CSV-Import (Anbieter-Exporte, Spaltenzuordnung,
    Vorschau, Duplikatprüfung, automatische Zuordnung) und Leeds-Method-Cluster
    inkl. manueller Korrektur und CSV-Export
  - `search_ui_test.php`: FULLTEXT-Indizes (Personen, Notizen, Zitate, Quellen,
    Orte, Medien-OCR) und Suche inkl. Umlaut-Varianten, LIKE-Fallback,
    Familiensuche ohne korreliertes `EXISTS`,
    gebündeltes Laden (`bm_fetch_objects`), Lazy-Loading-Attribute
  - `privacy_test.php`: Rolle `viewer`, Lebend-Regel (PHP + SQL), Sichtbarkeit
    von Personen/Familien/Ereignissen/Notizen/Medien/Zitaten für Gäste,
    Mediendatei-Sperre, Gültigkeit/Widerruf/Ablauf öffentlicher Lese-Links
  - `media_gallery_test.php`: Thumbnails via GD oder Original-Fallback,
    Thumbnail-Cleanup, `dt_object_media` inkl. DSGVO-Filter, Galerie- und
    Lightbox-Markup, Drag-&-Drop-Dropzone (GD-Pfad lokal mit
    `php -d extension=gd test/media_gallery_test.php` prüfbar)
  - `error_handling_test.php`: Produktionsmodus (`display_errors` aus),
    DB-/Datei-Logrotation, saubere 403/404/500-Seiten, Apache-ErrorDocument,
    Produktionshinweise
  - `map_test.php`: Kartenfilter (Zeitraum, Ereignis-/Ortstyp),
    Koordinatenprüfung, Marker-Daten mit Orts-/Ereignis-/Personenlinks,
    DSGVO-Filter für Gäste, Leaflet-/MarkerCluster-Assets und CSP-Freigabe
  - `dna_test.php`: DNA-Tests/Matches inkl. Validierung und Personenauflösung,
    gemeinsame Vorfahren (Geschwister, Cousins, entfernte Grade, direkte
    Linie, Generationsgrenze), Match-Suche/Filter/Sortierung/Pagination,
    Rollen-/Datenschutzschutz und CSP-konforme Oberfläche
  - `install_test.php`: Installer-Schema (`install_apply_schema()`) mit 60 Tabellen
    inkl. DNA-/WebSync-/Freigabe-/Sicherheits-/Mail-Tabellen und neuer Spalten
    (2FA/E-Mail, Aufgaben-Priorität/-Erinnerung, OCR), `people.name_key`,
    Upgrade älterer Stände (fehlende Tabellen/Spalte werden idempotent ergänzt und backfillt)
  - `extensions_test.php`: Datenqualitätszentrum, DNA-Segmente/Chromosomen/Cluster,
    verschlüsselte Backups + Restore, E-Mail-Warteschlange/Passwort-Reset,
    TOTP/Sitzungen/Login-Historie, Forschungsplaner, GPKG-/GEDCOM-5.5.1-Export,
    Karten-Bewegungen/Heatmap/Ortshierarchie/GeoJSON, Medien-OCR inkl. Suche/Galerie
  - `duplicates_test.php`: `people.name_key`-Migration/Index/Backfill, Pflege bei
    CRUD/Import/Merge/Undo, paginierte Dubletten (Personen/Familien/Orte) und
    unveränderte Schweregrade/Gründe
  - `websync_queue_test.php`: WebSync JSONL-Export (Struktur/Handles/Unicode),
    Konfliktprotokoll (already_exists/not_found/invalid_item, force), Aufgaben-
    warteschlange mit Chunks, Fortschritt und Wiederaufnahme
  - `websync_test.php`: WebSync-API End-to-End (HTTP + DB inkl. JSONL, Konflikte,
    Hintergrund-Aufgaben und Resume, räumt `TST-`Objekte selbst auf)
  - `lang_test.php`: fünf Sprachen (DE/EN/IT/FR/ES), Schlüsselparität,
    Platzhalter-/HTML-Prüfung, Pluralformen inkl. französischer 0/1-Regel,
    Datums-/Monats-/Wochentagsformate, (`fmt_date`, `fmt_datetime`,
    `fmt_date_long`), `lang_audit()`, Admin-Reiter „Übersetzungen“, Flaggen und
    UTF-8/CRLF-Prüfung
  - `backup_test.php`: Backup-ZIP (Store, reines PHP) mit DB-Dump gzip, Medien
    und Konfiguration, Manifest/Sidecar, Restore-Test inkl. Erkennung
    beschädigter/manipulierter Archive, Rotation, Housekeeping in die
    Archivtabellen (`login_attempts_archive`, `import_jobs_archive`,
    `changes_archive`), optionaler nächtlicher Lauf (deaktiviert / einmal pro Tag)
  - `sync_handles_test.php`: `sync_handles`-Migration (`ref_type` VARCHAR(16),
    deckender Index `idx_gid (gramps_id, handle)`), Waisen-/Duplikat-/Unbekannt-
    Bereinigung, Papierkorb- und ID-los-Schutz, Merge/Undo, WebSync-Delete,
    Import-Wipe und Import-Abschlussbereinigung
  - `optimizations_test.php`: Dateicache/Invalidierung (`app_cache_*`,
    Datenrevision), `derived_tables_*` Audit/Rebuild/Prune, responsive
    Thumbnails/srcset, `perf_measure`, Session-/Import-Temp-/DB-Wartung,
    bedingte Skripte/SVG-Sprite, WebSync-ETag/Export-Cache
- **Cache/abgeleitete Daten:** Schreibende Operationen (CRUD, Blog, Papierkorb,
  Merge/Undo, Import, WebSync, Uploads) rufen `app_cache_clear()` auf; neue
  Schreibpfade müssen das ebenfalls tun. Abgeleitete Tabellen nie per
  Einzelzeilen-Reparatur umbauen – `derived_tables_*` (set-basiert) nutzen.
  `maintenance_rebuild.php --audit` sollte nach Datenimporten 0 Befunde liefern.
- **Frontend-Ressourcen:** Skripte nur bedingt im Footer laden (Map in
  `includes/footer.php`, `$extra_js` für Sonderfälle); alle Skripte `defer`,
  keine Inline-Skripte/-Styles (CSP). Icons über `ui_icon()`/SVG-Sprite.
- **Backups/Secrets:** Backups enthalten `config.db.php` und ggf.
  `includes/websync_jwt.key` und dürfen niemals öffentlich erreichbar sein.
  Ablage nur im geschützten Backup-Ordner (`logs/backups/`, `.htaccess`-Deny);
  Download ausschließlich über `backup_download.php` (Rolle `admin`, POST,
  CSRF). Backup-Erstellung und Housekeeping nie in `exec`/Shell auslagern
  (Shared-Hosting-tauglich); Dumps streamen statt komplett in den Speicher
  laden. Neue Backups immer mit Restore-Test (Integritätsprüfung) abschließen.
  - Die isolierten Tests legen temporäre Datenbanken und Medienordner an
    (Umgebungsvariablen `GRAMPS_TEST_DB_*` und `GRAMPS_TEST_MEDIA_DIR`) und
    löschen sie am Ende wieder; sie berühren nie den Live-Bestand.
- **CI (GitHub Actions, `.github/workflows/ci.yml`):** Matrix PHP 7.4 und
  8.2–8.5 mit MariaDB 10.6; Schritte: Composer-Validierung
  (`composer validate`, `composer check-platform-reqs --lock`), Composer-Install,
  `php test/lint.php`, PHPStan, `test/ci_setup_db.php`, PHP-Built-in-Server mit
  `test/server_router.php`, `php test/run_tests.php`. PHP läuft mit
  `error_reporting=E_ALL` und `display_errors=On`, damit Deprecations sichtbar
  sind. Die Test-Basis-URL wird
  über `GRAMPS_TEST_BASE` gesetzt (lokal Standard: Apache unter
  `http://localhost/grampsweb-php/`).
- Weitere manuelle Tests: `python test/plugin_sim.py` (Plugin-Simulation mit
  TLS, Testkonto `ws_pytest`), `php test/import_cli.php test/ingalls.gramps`.
- Browser-/CSP-Prüfung: Seiten mit strikter CSP ohne Konsolenfehler laden,
  dynamische `data-css`-Werte und Dialoge prüfen, Testkonten/-daten danach
  entfernen.
- Testdaten in der Live-Datenbank nur mit Präfix `TST-` anlegen und
  vollständig aufräumen; `test/` bleibt außerhalb der Live-Webroot.
