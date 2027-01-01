# Gramps-Web-Nachbau in PHP + MySQL

Ein PHP/MySQL-Nachbau der Weboberfläche von [Gramps Web](https://demo.grampsweb.org/)
(Startseite + Login + Listen). Bewusst ohne Framework: reines PHP mit PDO,
damit es auf jedem beliebigen Webspace oder mit XAMPP/LAMP läuft.

## Umgesetzter Umfang (Stand: erste Iteration)

| Bereich | Status |
|---|---|
| Login / Logout (Sitzung, `password_hash`) | ✅ |
| Startseite (Hauptperson, Jahrestage, zuletzt geändert, Blog, Statistik) | ✅ |
| Listen: Personen, Familien, Ereignisse, Orte, Quellen, Zitate, Archive, Notizen, Medien | ✅ (mit Suche + Blättern) |
| **Gramps-XML-Import** (.gramps/.gpkg/.xml → Datenbank) | ✅ (siehe unten) |
| **Personenprofil** (Detailansicht: Ereignisse, Familien, Notizen, Quellen, Medien, Attribute, Tags) | ✅ `person.php?id=…` |
| **Detailseiten Familie / Ereignis / Ort / Quelle / Medium** | ✅ `family.php`, `event.php`, `place.php`, `source.php`, `media.php` |
| **Detailseiten Zitat / Archiv / Notiz** | ✅ `citation.php`, `repository.php`, `note.php` |
| **Blog** (Übersicht, Eintragsseite, Anlegen/Bearbeiten/Löschen für Redakteure) | ✅ `blog.php`, `blog_post.php`, `blog_edit.php` |
| **Stammbaum** (Ahnenkarte im Stil von Gramps Web: Karten mit Avatar/Foto, `*`/`†`-Datumszeilen, elbow-Verbindungslinien, Eltern untereinander; 2–5 Generationen, Personensuche) | ✅ `tree.php?id=…` |
| **Bearbeitung** (Anlegen/Ändern/Löschen aller 9 Objekttypen, nur Redakteure) | ✅ `edit.php`, `delete.php` |
| Zeitleiste, Landkarte, DNA, Berichte, Export, … | ⏳ Platzhalter |
| **Gramps-WebSync-API** (Desktop-Plugin „Gramps Web Sync", kompatibel zu Gramps 6.0) | ✅ (siehe unten) |

## Installation (z. B. mit XAMPP unter Windows)

1. **Voraussetzungen:** PHP ≥ 8.0 und MySQL/MariaDB (z. B. XAMPP).
2. Projektordner (diesen Ordner) nach `C:\xampp\htdocs\grampsweb-php` kopieren.
3. Ggf. Zugangsdaten in **`config.php`** anpassen (Standard: `root` ohne Passwort).
4. Im Browser **`http://localhost/grampsweb-php/install.php`** aufrufen.
   Das Skript legt Datenbank und Tabellen an und fragt dabei nach Benutzername
   und Passwort für das **Administratorkonto** (ein Standardkonto `admin/admin`
   wird nicht mehr angelegt). Das Passwort muss die Passwortvorgaben erfüllen
   (Standard: mind. 12 Zeichen, Groß-/Kleinbuchstaben, Ziffer, Sonderzeichen;
   im Admin-Bereich änderbar).
5. Danach **`install.php` löschen** und sich über `login.php` anmelden.

**Sicherheit:** Fehlgeschlagene Anmeldungen werden begrenzt (5 Versuche pro
IP+Benutzer bzw. 20 pro IP in 15 Minuten, auch für die WebSync-API). Bestehende
Konten mit dem alten Standardpasswort `admin/admin` sowie vom Administrator
angelegte/zurückgesetzte Konten müssen ihr Passwort bei der nächsten Anmeldung
über `password.php` ändern. Neue Registrierungen sind standardmäßig deaktiviert
(Admin → Einstellungen).

Die Beispieldaten enthalten Personen mit Geburtstagen/-tagen relativ zum
heutigen Datum, damit der Abschnitt „Jahrestage" auf der Startseite immer
gefüllt ist.

## Gramps-XML-Import

Nach der Anmeldung den Menüpunkt **Verwaltung → Importieren** öffnen
(`import.php`, nur für Administratoren) und eine Exportdatei aus Gramps
(*Artikelbaum → Exportieren → Gramps XML Family Tree*) hochladen.

**Unterstützte Formate**

- `.gramps` – gzip-komprimiertes Gramps-XML (wird automatisch entpackt)
- `.gpkg` – Gramps XML Package (ZIP): enthält zusätzlich die Mediendateien,
  die nach `assets/media/` entpackt und verknüpft werden
- `.xml` – unkomprimiertes Gramps-XML

**Was übernommen wird** (alle Objekte und Querverweise):

- Personen (inkl. aller Namen, Geschlecht, Attributes, URLs, Assoziationen/Zeugen)
- Familien (Ehe-Beziehung, Ehedatum, Eltern, Kinder, Familienereignisse)
- Ereignisse (Typ, Datum inkl. Qualitätsangabe wie *ca./vor/nach*, Beschreibung, Ort)
- Orte (Typ, Koordinaten, alternative Namen, Einschließungen/Enclosures)
- Quellen (Titel, Autor, Veröffentlichung, Archiv + Aufrufnummer/Signatur)
- Zitate (Seite, Datum, Vertrauensstufe, Quellen-/Medienbezug)
- Archive, Notizen (inkl. Typ und Verknüpfung zu Personen), Medien, Tags
- Geburts-/Todesdaten werden aus den Geburt-/Todesereignissen abgeleitet

**Optionen im Formular**

- *Vorhandene Objekte ersetzen*: gleiche Gramps-IDs werden neu angelegt
- *Vorher alle Daten löschen*: komplette Bestandsloschung (Benutzerkonten bleiben erhalten)

**Einschränkungen:** LDS-/Steinmetz-Ordinationen werden nicht importiert;
Zitate, die in Attributen von *Familienereignissen* verschachtelt sind, werden
übersprungen (bei Personenereignissen werden sie übernommen); Medien aus einem
einfachen `.gramps`/`.xml`-Export sind nicht enthalten (die Dateien liegen
nur im `.gpkg`-Paket).

**Kommandozeilen-Test:** `php test/import_cli.php test/ingalls.gramps [true|false]`
führt den Import ohne Browser aus und zeigt Statistik + Fehler (zweiter
Parameter: bestehende Objekte ersetzen ja/nein).

**Bestandsinstallationen:** `import.php` passt das Datenbankschema beim
ersten Import automatisch an (neue Spalten/Tabellen). Bei einer frischen
Installation genügt `install.php` – `sql/schema.sql` enthält bereits alles.

Zum Testen liegen im Ordner `test/` zwei echte Gramps-Beispieldaten
(`ingalls.gramps`, `periodical.gramps`).

## Dateistruktur

```
grampsweb-php/
├── config.php              # Datenbank-Zugang + Einstellungen
├── install.php             # Einmaliger Installer (danach löschen!)
├── login.php / logout.php  # Anmeldung
├── index.php               # Startseite
├── list.php                # Generische Listenseite (?type=people etc.)
├── person.php              # Personenprofil (?id=… oder ?gid=…)
├── family.php              # Familiendetail
├── event.php               # Ereignis-Detail
├── place.php               # Ort-Detail
├── source.php              # Quelle-Detail
├── media.php               # Medium-Detail
├── citation.php            # Quellenzitat-Detail
├── repository.php          # Archiv-/Repository-Detail
├── note.php                # Notiz-Detail
├── blog.php                # Blog-Übersicht
├── blog_post.php           # Einzelner Blogeintrag
├── blog_edit.php           # Eintrag anlegen/bearbeiten/löschen (nur Redakteure)
├── tree.php                # Stammbaum / Ahnenkarte (?id=…, ?gen=2–5)
├── edit.php                # Objekt anlegen/bearbeiten (?type=…&id=…)
├── delete.php              # Objekt löschen (POST + CSRF)
├── import.php              # Gramps-XML-Import (nur Admin)
├── placeholder.php         # Für noch nicht umgesetzte Menüpunkte
├── api/
│   └── index.php           # WebSync-API-Router (siehe unten)
├── includes/
│   ├── functions.php       # DB, Session, Hilfsfunktionen, List-Definitionen
│   ├── detail_helpers.php  # Gemeinsame Helfer für die Detailseiten
│   ├── crud_config.php     # Feld-Konfiguration für die Objekt-Bearbeitung
│   ├── gramps_import.php   # Gramps-XML-Parser/-Importer
│   ├── websync_api.php     # WebSync-API: Auth, Export, Medien, Transaktionen
│   ├── xml_export.php      # Gramps-XML-Export (für exportxml.php + Websync)
│   ├── header.php          # Seitenleiste + Kopfleiste
│   └── footer.php
├── assets/css/style.css    # Design (an Material Design angelehnt)
└── sql/schema.sql          # Schema + Beispieldaten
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
zum **Anlegen** neuer Objekte übrig (⍴ „＋ Neu“ in den Listen).

- **Anlegen:** Die Gramps-ID wird automatisch vergeben (z. B. `I0042`, `F0007`,
  `E0015`, `P0031`, `S0009`, `C0003`, `R0002`, `N0005`, `O0004`).
- **Feldtypen:** Text, Datum, Zahl, Auswahlliste, Checkbox und
  **Referenzen** – bei Verweisen (z. B. Ort eines Ereignisses, Partner einer
  Familie) wird die **Gramps-ID** des Zielobjekts eingegeben (z. B. `I0004`);
  beim Speichern wird sie geprüft und aufgelöst.
- **Löschen:** mit Sicherheitsabfrage; referenzierende Objekte werden über
  foreign keys bereinigt (Kinder-Verbindungen einer Familie entfallen, zugeordnete
  Personen/Orte werden auf „leer“ gesetzt).
- **Protokoll:** Jede Änderung (Angelegt/Geändert/Geloescht) landet in der
  Tabelle `changes` und erscheint damit auch auf der Startseite
  („Zuletzt geändert“).
- **Hauptperson:** wird beim Setzen automatisch von anderen Personen entfernt.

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
| `exporters/gramps/file` | POST / GET | Export anstoßen → `{"file_name": …}`; GET lädt direkt |
| `exporters/gramps/file/processed/{name}` | GET | Export-Datei laden (gzip) |
| `media/` | GET | Medienliste (`?filemissing=1`) |
| `media/{handle}/file` | GET / PUT | Datei laden/hochladen (Token auch per `?jwt=`) |
| `transactions/` | POST | Gramps-JSON-Transaktionen anwenden |
| `users/-/access-tokens/sync/tokens/` | POST | Sync-Token (Geräteschlüssel) anlegen |
| `users/-/access-tokens/sync/tokens/{id}/` | DELETE | Sync-Token widerrufen |

**Plugin-Einrichtung:** In Gramps *Addons → WebSync* die Server-URL eintragen,
z. B. `https://localhost/grampsweb-php/api/` (bei selbstsigniertem Zertifikat
zuvor in den Windows-Wurzelspeicher übernehmen, sonst meldet Gramps
„Verbindung fehlgeschlagen") sowie Benutzername und Passwort. Das Plugin
misst dann den Bestand ab, lädt den Export, überträgt fehlende Medien und
wendet Änderungen in beide Richtungen an.

**Hinweise:**

- Die Access-Tokens sind JWTs mit `exp`-/`permissions`-Claims und werden
  serverseitig in der Tabelle `sync_tokens` geführt (gleitende Gültigkeit,
  30 Tage). Das Signiergeheimnis wird beim ersten Bedarf automatisch in
  `includes/websync_jwt.key` erzeugt und gehört **nicht** in Weitergaben.
- Rollen: `admin` und `editor` dürfen über die API auch schreiben,
  alle anderen sind Lesend (Schreibversuche → 403).
- **HTTPS:** Die API läuft unter XAMPP standardmäßig auch über HTTP; für
  `https://localhost/...` muss das Apache-Zertifikat gültig sein und im
  Vertrauen des Clients liegen (Python/Gramps prüfen es gegen den
  Windows-Wurzelspeicher).
- **Tests:**
  - `php test/websync_test.php` — End-to-End-Prüfungen (HTTP + DB-Zustand)
  - `python test/plugin_sim.py` — simuliert die exakte Anfrage-Reihenfolge
    des Plugins inklusive TLS-Verifizierung; dazu vorher
    `php test/tmp_user.php create` (legt einen Testbenutzer an,
    danach `php test/tmp_user.php delete`)

## Nächste Schritte (Vorschlag)

1. ~~Gramps-Web-API-Kompatibilität~~ ✅ erledigt (siehe Abschnitt oben)
2. optionale Verbesserungen: JSON-Lines-Export (`exporters/jsonl/file`),
   Hintergrund-Task-Verarbeitung für sehr große Transaktionen