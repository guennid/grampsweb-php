-- ============================================================
-- Gramps-Web-Nachbau in PHP/MySQL - Datenbankschema
-- Enthaelt auch Beispieldaten (Datumswerte relativ zu CURDATE(),
-- damit die "Jahrestage"-Ansicht der Startseite immer fuellt).
-- ============================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ------------------------------------------------------------
-- Benutzer (Login)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    username      VARCHAR(100) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    display_name  VARCHAR(100) NOT NULL DEFAULT '',
    role          ENUM('admin','editor','guest') NOT NULL DEFAULT 'guest',
    lang          VARCHAR(5) NULL DEFAULT NULL,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_username (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------------------------------------------
-- Personen
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS people (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    gramps_id   VARCHAR(20)  NOT NULL,
    given_name  VARCHAR(100) NOT NULL DEFAULT '',
    surname     VARCHAR(100) NOT NULL DEFAULT '',
    prefix      VARCHAR(50)  NOT NULL DEFAULT '',
    sex         ENUM('M','F','U') NOT NULL DEFAULT 'U',
    birth_date  DATE NULL,
    birth_date_raw VARCHAR(60) NULL,      -- Original-Datumstext aus Gramps ("ca. 1865" etc.)
    birth_place VARCHAR(150) NULL,
    death_date  DATE NULL,
    death_date_raw VARCHAR(60) NULL,
    death_place VARCHAR(150) NULL,
    is_main     TINYINT(1) NOT NULL DEFAULT 0,   -- "Hauptperson"
    photo       VARCHAR(255) NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_gramps_id (gramps_id),
    KEY idx_surname (surname)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------------------------------------------
-- Familien (Eltern-Kind-Beziehungen)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS families (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    gramps_id  VARCHAR(20) NOT NULL,
    husband_id INT UNSIGNED NULL,
    wife_id    INT UNSIGNED NULL,
    rel_type   VARCHAR(50) NOT NULL DEFAULT '',   -- z. B. "Married", "Unmarried"
    marriage_date DATE NULL,
    marriage_date_raw VARCHAR(60) NULL,
    marriage_place VARCHAR(150) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_gramps_id (gramps_id),
    KEY idx_husband (husband_id),
    KEY idx_wife (wife_id),
    CONSTRAINT fk_fam_husband FOREIGN KEY (husband_id) REFERENCES people(id) ON DELETE SET NULL,
    CONSTRAINT fk_fam_wife    FOREIGN KEY (wife_id)    REFERENCES people(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Kinder einer Familie
CREATE TABLE IF NOT EXISTS family_children (
    family_id INT UNSIGNED NOT NULL,
    child_id  INT UNSIGNED NOT NULL,
    PRIMARY KEY (family_id, child_id),
    KEY idx_child (child_id),
    CONSTRAINT fk_fc_family FOREIGN KEY (family_id) REFERENCES families(id) ON DELETE CASCADE,
    CONSTRAINT fk_fc_child  FOREIGN KEY (child_id)  REFERENCES people(id)   ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------------------------------------------
-- Orte (muessen vor den Ereignissen erstellt werden)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS places (
    id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
    gramps_id VARCHAR(20) NOT NULL,
    name      VARCHAR(150) NOT NULL,
    place_type VARCHAR(50) NOT NULL DEFAULT 'Ort',
    latitude  DECIMAL(9,6) NULL,
    longitude DECIMAL(9,6) NULL,
    parent_id INT UNSIGNED NULL,        -- umbreitender Ort (Enclosure)
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_gramps_id (gramps_id),
    KEY idx_parent (parent_id),
    CONSTRAINT fk_place_parent FOREIGN KEY (parent_id) REFERENCES places(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------------------------------------------
-- Ereignisse
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS events (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    gramps_id   VARCHAR(20) NOT NULL,
    event_type  VARCHAR(50) NOT NULL DEFAULT 'Unbekannt',  -- Geburt, Taufe, Tod ...
    description VARCHAR(255) NOT NULL DEFAULT '',
    date_val    DATE NULL,
    date_raw    VARCHAR(80) NULL,       -- Original-Datumstext ("ca. 1865", Zeitraum ...)
    place_id    INT UNSIGNED NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_gramps_id (gramps_id),
    KEY idx_place (place_id),
    CONSTRAINT fk_evt_place FOREIGN KEY (place_id) REFERENCES places(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Wer war an welchem Ereignis beteiligt
CREATE TABLE IF NOT EXISTS event_participants (
    event_id INT UNSIGNED NOT NULL,
    person_id INT UNSIGNED NOT NULL,
    role     VARCHAR(50) NOT NULL DEFAULT '',
    PRIMARY KEY (event_id, person_id),
    KEY idx_person (person_id),
    CONSTRAINT fk_ep_event  FOREIGN KEY (event_id)  REFERENCES events(id) ON DELETE CASCADE,
    CONSTRAINT fk_ep_person FOREIGN KEY (person_id) REFERENCES people(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------------------------------------------
-- Quellen
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS sources (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    gramps_id   VARCHAR(20) NOT NULL,
    title       VARCHAR(255) NOT NULL DEFAULT '',
    author      VARCHAR(150) NOT NULL DEFAULT '',
    publication VARCHAR(255) NOT NULL DEFAULT '',
    repository_id INT UNSIGNED NULL,
    call_number VARCHAR(100) NOT NULL DEFAULT '',
    medium      VARCHAR(50) NOT NULL DEFAULT '',
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_gramps_id (gramps_id),
    KEY idx_repo (repository_id),
    CONSTRAINT fk_src_repo FOREIGN KEY (repository_id) REFERENCES repositories(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------------------------------------------
-- Quellenzitate
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS citations (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    gramps_id  VARCHAR(20) NOT NULL,
    source_id  INT UNSIGNED NULL,
    person_id  INT UNSIGNED NULL,
    event_id   INT UNSIGNED NULL,
    media_id   INT UNSIGNED NULL,
    page       VARCHAR(100) NOT NULL DEFAULT '',
    text       TEXT NULL,
    confidence TINYINT UNSIGNED NULL,
    date_val   DATE NULL,
    date_raw   VARCHAR(60) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_gramps_id (gramps_id),
    KEY idx_source (source_id),
    KEY idx_media (media_id),
    CONSTRAINT fk_cit_source FOREIGN KEY (source_id) REFERENCES sources(id) ON DELETE SET NULL,
    CONSTRAINT fk_cit_person FOREIGN KEY (person_id) REFERENCES people(id)  ON DELETE SET NULL,
    CONSTRAINT fk_cit_event  FOREIGN KEY (event_id)  REFERENCES events(id)  ON DELETE SET NULL,
    CONSTRAINT fk_cit_media  FOREIGN KEY (media_id)  REFERENCES media(id)   ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------------------------------------------
-- Archive (Sammlungen / Repositories)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS repositories (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    gramps_id  VARCHAR(20) NOT NULL,
    name       VARCHAR(150) NOT NULL,
    repo_type  VARCHAR(50) NOT NULL DEFAULT 'Archiv',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_gramps_id (gramps_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------------------------------------------
-- Notizen
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS notes (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    gramps_id  VARCHAR(20) NOT NULL,
    note_type  VARCHAR(50) NOT NULL DEFAULT '',
    text       TEXT NOT NULL,
    person_id  INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_gramps_id (gramps_id),
    KEY idx_person (person_id),
    CONSTRAINT fk_note_person FOREIGN KEY (person_id) REFERENCES people(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------------------------------------------
-- Medien
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS media (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    gramps_id   VARCHAR(20) NOT NULL,
    title       VARCHAR(255) NOT NULL DEFAULT '',
    description TEXT NULL,
    file_name   VARCHAR(255) NULL,
    mime_type   VARCHAR(100) NULL,
    checksum    VARCHAR(64) NULL,
    date_val    DATE NULL,
    date_raw    VARCHAR(60) NULL,
    person_id   INT UNSIGNED NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_gramps_id (gramps_id),
    KEY idx_person (person_id),
    CONSTRAINT fk_media_person FOREIGN KEY (person_id) REFERENCES people(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------------------------------------------
-- Blog-Eintraege
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS blog_posts (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    title      VARCHAR(255) NOT NULL,
    body       TEXT NULL,
    author     VARCHAR(100) NOT NULL DEFAULT 'Redaktion',
    published_at DATE NOT NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------------------------------------------
-- Anderungsprotokoll ("Zuletzt geaenderte Objekte" / "Aenderungen")
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS changes (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    object_type VARCHAR(50) NOT NULL,          -- Person, Familie, Ereignis ...
    object_id   INT UNSIGNED NOT NULL,
    label       VARCHAR(255) NOT NULL DEFAULT '',
    changed_by  VARCHAR(100) NOT NULL DEFAULT 'System',
    changed_at  DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_changed (changed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------------------------------------------
-- Zusaetzliche Tabellen fuer den Gramps-XML-Import
-- ------------------------------------------------------------

-- Mehrere Namen pro Person (Geburtsname, EheName, ...)
CREATE TABLE IF NOT EXISTS person_names (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    person_id    INT UNSIGNED NOT NULL,
    name_type    VARCHAR(50) NOT NULL DEFAULT '',
    given_names  VARCHAR(255) NOT NULL DEFAULT '',
    surname      VARCHAR(255) NOT NULL DEFAULT '',
    prefix       VARCHAR(50) NOT NULL DEFAULT '',
    suffix       VARCHAR(50) NOT NULL DEFAULT '',
    family_nick  VARCHAR(100) NOT NULL DEFAULT '',
    patronymic   VARCHAR(100) NOT NULL DEFAULT '',
    title        VARCHAR(50) NOT NULL DEFAULT '',
    is_primary   TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_person (person_id),
    CONSTRAINT fk_pn_person FOREIGN KEY (person_id) REFERENCES people(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Alternative Ortsnamen
CREATE TABLE IF NOT EXISTS place_alt_names (
    id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
    place_id  INT UNSIGNED NOT NULL,
    name      VARCHAR(255) NOT NULL,
    lang      VARCHAR(20) NOT NULL DEFAULT '',
    date_raw  VARCHAR(80) NOT NULL DEFAULT '',
    PRIMARY KEY (id),
    KEY idx_place (place_id),
    CONSTRAINT fk_pan_place FOREIGN KEY (place_id) REFERENCES places(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Generische Attribute (Person, Familie, Ereignis, Quelle, Zitat, ...)
CREATE TABLE IF NOT EXISTS attributes (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    ref_type   VARCHAR(20) NOT NULL,   -- person|family|event|place|source|citation|repository|media|note
    ref_id     INT UNSIGNED NOT NULL,
    attr_type  VARCHAR(100) NOT NULL DEFAULT '',
    attr_value TEXT NULL,
    PRIMARY KEY (id),
    KEY idx_ref (ref_type, ref_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- URLs / Weblinks zu Objekten
CREATE TABLE IF NOT EXISTS urls (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    ref_type    VARCHAR(20) NOT NULL,
    ref_id      INT UNSIGNED NOT NULL,
    href        VARCHAR(500) NOT NULL,
    link_type   VARCHAR(100) NOT NULL DEFAULT '',
    description TEXT NULL,
    PRIMARY KEY (id),
    KEY idx_ref (ref_type, ref_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Schlagwoerter (Tags) und ihre Zuordnungen
CREATE TABLE IF NOT EXISTS tags (
    id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
    gramps_id VARCHAR(20) NOT NULL,
    name      VARCHAR(100) NOT NULL,
    color     VARCHAR(20) NOT NULL DEFAULT '',
    PRIMARY KEY (id),
    UNIQUE KEY uq_gramps_id (gramps_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS tag_links (
    tag_id   INT UNSIGNED NOT NULL,
    ref_type VARCHAR(20) NOT NULL,
    ref_id   INT UNSIGNED NOT NULL,
    PRIMARY KEY (tag_id, ref_type, ref_id),
    KEY idx_ref (ref_type, ref_id),
    CONSTRAINT fk_tl_tag FOREIGN KEY (tag_id) REFERENCES tags(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Quellenzitate an Personen / Ereignisse gebunden
CREATE TABLE IF NOT EXISTS person_citations (
    person_id   INT UNSIGNED NOT NULL,
    citation_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (person_id, citation_id),
    KEY idx_citation (citation_id),
    CONSTRAINT fk_pc_person FOREIGN KEY (person_id)   REFERENCES people(id)    ON DELETE CASCADE,
    CONSTRAINT fk_pc_cit    FOREIGN KEY (citation_id) REFERENCES citations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS event_citations (
    event_id    INT UNSIGNED NOT NULL,
    citation_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (event_id, citation_id),
    KEY idx_citation (citation_id),
    CONSTRAINT fk_ec_event FOREIGN KEY (event_id)    REFERENCES events(id)    ON DELETE CASCADE,
    CONSTRAINT fk_ec_cit   FOREIGN KEY (citation_id) REFERENCES citations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Notizen an beliebige Objekttypen gebunden
CREATE TABLE IF NOT EXISTS note_links (
    note_id  INT UNSIGNED NOT NULL,
    ref_type VARCHAR(20) NOT NULL,
    ref_id   INT UNSIGNED NOT NULL,
    PRIMARY KEY (note_id, ref_type, ref_id),
    KEY idx_ref (ref_type, ref_id),
    CONSTRAINT fk_nl_note FOREIGN KEY (note_id) REFERENCES notes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Personen-Assoziationen (Zeugen, Nachbarn, ...)
CREATE TABLE IF NOT EXISTS person_associations (
    person_id  INT UNSIGNED NOT NULL,
    other_id   INT UNSIGNED NOT NULL,
    assoc_type VARCHAR(50) NOT NULL DEFAULT '',
    PRIMARY KEY (person_id, other_id),
    KEY idx_other (other_id),
    CONSTRAINT fk_pa_person FOREIGN KEY (person_id) REFERENCES people(id) ON DELETE CASCADE,
    CONSTRAINT fk_pa_other  FOREIGN KEY (other_id)  REFERENCES people(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET FOREIGN_KEY_CHECKS = 1;

-- ============================================================
-- BEISPIELDATEN
-- ============================================================

-- Personen: Geburtstag/Todestag immer relativ zu heute, damit
-- die Jahrestage auf der Startseite stets Eintraege zeigen.
INSERT INTO people (gramps_id, given_name, surname, prefix, sex, birth_date, birth_place, death_date, death_place, is_main) VALUES
('I0001', 'Aubrey',  'de VERE', 'Sir', 'M', DATE_SUB(CURDATE(), INTERVAL 832 YEAR), 'Oxford, England',          DATE_SUB(CURDATE(), INTERVAL 832 YEAR), NULL, 1),
('I0002', 'Maud',    'De SAINT HILLARY', NULL, 'F', DATE_SUB(CURDATE(), INTERVAL 833 YEAR), NULL,               DATE_SUB(CURDATE(), INTERVAL 833 YEAR), 'Wayland, Norfolk, England', 0),
('I0003', 'John',    ', John Lackland King of England', NULL, 'M', DATE_SUB(CURDATE(), INTERVAL 859 YEAR), 'Beaumont Palace, Oxford, England', DATE_SUB(CURDATE(), INTERVAL 806 YEAR), NULL, 0),
('I0004', 'Hedwig',  ', Princess Of Bavaria', NULL, 'F', DATE_SUB(CURDATE(), INTERVAL 1123 YEAR), NULL,         DATE_SUB(CURDATE(), INTERVAL 1123 YEAR), NULL, 0),
('I0005', 'Heinrich','Tudor', 'König', 'M', DATE_SUB(CURDATE(), INTERVAL 532 YEAR), 'Greenwich, London, England', DATE_SUB(CURDATE(), INTERVAL 507 YEAR), 'Richmond, Surrey, England', 0),
('I0006', 'Elisabeth','Tudor', 'Königin', 'F', DATE_SUB(CURDATE(), INTERVAL 528 YEAR), 'Greenwich, London, England', DATE_SUB(CURDATE(), INTERVAL 463 YEAR), 'London, England', 0),
('I0007', 'Maria',   'Stuart', 'Königin', 'F', DATE_SUB(CURDATE(), INTERVAL 466 YEAR), 'Linlithgow, Schottland', DATE_SUB(CURDATE(), INTERVAL 425 YEAR), 'Peterborough, England', 0),
('I0008', 'Karl',    'I. Stuart', 'König', 'M', DATE_SUB(CURDATE(), INTERVAL 421 YEAR), 'Dunfermline, Schottland', DATE_SUB(CURDATE(), INTERVAL 359 YEAR), 'London, England', 0),
('I0009', 'Anna',    'von Österreich', NULL, 'F', DATE_SUB(CURDATE(), INTERVAL 468 YEAR), 'Brüssel, Belgien',   DATE_SUB(CURDATE(), INTERVAL 431 YEAR), NULL, 0),
('I0010', 'Philipp', 'von Spanien', NULL, 'M', DATE_SUB(CURDATE(), INTERVAL 502 YEAR), 'Valladolid, Spanien',   DATE_SUB(CURDATE(), INTERVAL 439 YEAR), 'Brussel, Belgien', 0),
('I0011', 'Friedrich', 'von der Pfalz', NULL, 'M', DATE_SUB(CURDATE(), INTERVAL 412 YEAR), 'Pfalzfeld, Deutschland', DATE_SUB(CURDATE(), INTERVAL 352 YEAR), NULL, 0),
('I0012', 'Elisabeth', 'von der Pfalz', NULL, 'F', DATE_SUB(CURDATE(), INTERVAL 408 YEAR), 'Pfalzfeld, Deutschland', DATE_SUB(CURDATE(), INTERVAL 347 YEAR), NULL, 0),
('I0013', 'Sophia',  'von Hannover', NULL, 'F', DATE_SUB(CURDATE(), INTERVAL 340 YEAR), 'Hannover, Deutschland', DATE_SUB(CURDATE(), INTERVAL 275 YEAR), 'Kensington, London, England', 0),
('I0014', 'Georg',   'II.', 'König', 'M', DATE_SUB(CURDATE(), INTERVAL 332 YEAR), 'Wolfenbüttel, Deutschland', DATE_SUB(CURDATE(), INTERVAL 268 YEAR), 'Kensington, London, England', 0),
('I0015', 'Christian', 'IV.', 'König', 'M', DATE_SUB(CURDATE(), INTERVAL 452 YEAR), 'Flensborg, Daenemark',    DATE_SUB(CURDATE(), INTERVAL 387 YEAR), 'Vor Frue Kloster, Daenemark', 0);

-- Hauptperson auf I0001 setzen
UPDATE people SET is_main = 1 WHERE gramps_id = 'I0001';

-- Familien
INSERT INTO families (gramps_id, husband_id, wife_id, marriage_date, marriage_place) VALUES
('F0001', (SELECT id FROM people WHERE gramps_id='I0005'), (SELECT id FROM people WHERE gramps_id='I0006'), DATE_SUB(CURDATE(), INTERVAL 520 YEAR), 'Greenwich, London, England'),
('F0002', (SELECT id FROM people WHERE gramps_id='I0003'), (SELECT id FROM people WHERE gramps_id='I0002'), DATE_SUB(CURDATE(), INTERVAL 800 YEAR), 'London, England'),
('F0003', (SELECT id FROM people WHERE gramps_id='I0010'), (SELECT id FROM people WHERE gramps_id='I0009'), DATE_SUB(CURDATE(), INTERVAL 440 YEAR), 'Brüssel, Belgien'),
('F0004', (SELECT id FROM people WHERE gramps_id='I0011'), (SELECT id FROM people WHERE gramps_id='I0012'), DATE_SUB(CURDATE(), INTERVAL 390 YEAR), 'Heidelberg, Deutschland'),
('F0005', (SELECT id FROM people WHERE gramps_id='I0014'), (SELECT id FROM people WHERE gramps_id='I0013'), DATE_SUB(CURDATE(), INTERVAL 300 YEAR), 'Hannover, Deutschland');

-- Kinder
INSERT INTO family_children (family_id, child_id) VALUES
(1, (SELECT id FROM people WHERE gramps_id='I0007')),
(2, (SELECT id FROM people WHERE gramps_id='I0001')),
(3, (SELECT id FROM people WHERE gramps_id='I0008')),
(5, (SELECT id FROM people WHERE gramps_id='I0014'));

-- Orte
INSERT INTO places (gramps_id, name, place_type, latitude, longitude) VALUES
('P0001', 'Oxford, England',            'Ort',       51.752000, -1.257700),
('P0002', 'Wayland, Norfolk, England',  'Ort',       52.730000,  0.960000),
('P0003', 'Beaumont Palace, Oxford, England', 'Gebäude', 51.752000, -1.257700),
('P0004', 'Greenwich, London, England', 'Ort',       51.482600,  0.007700),
('P0005', 'London, England',            'Ort',       51.507400, -0.127800),
('P0006', 'Brüssel, Belgien',           'Ort',       50.850300,  4.351700),
('P0007', 'Hannover, Deutschland',      'Ort',       52.375900,  9.732000),
('P0008', 'Heidelberg, Deutschland',    'Ort',       49.398800,  8.672400);

-- Ereignisse
INSERT INTO events (gramps_id, event_type, description, date_val, place_id) VALUES
('E0001', 'Geburt', 'Geburt von Heinrich Tudor',   DATE_SUB(CURDATE(), INTERVAL 532 YEAR), (SELECT id FROM places WHERE gramps_id='P0004')),
('E0002', 'Geburt', 'Geburt von Elisabeth Tudor',  DATE_SUB(CURDATE(), INTERVAL 528 YEAR), (SELECT id FROM places WHERE gramps_id='P0004')),
('E0003', 'Tod',    'Tod von Elisabeth I.',        DATE_SUB(CURDATE(), INTERVAL 463 YEAR), (SELECT id FROM places WHERE gramps_id='P0005')),
('E0004', 'Heirat', 'Heirat von Maria Stuart',     DATE_SUB(CURDATE(), INTERVAL 300 YEAR), (SELECT id FROM places WHERE gramps_id='P0007')),
('E0005', 'Tod',    'Tod von Karl I. Stuart',      DATE_SUB(CURDATE(), INTERVAL 359 YEAR), (SELECT id FROM places WHERE gramps_id='P0005'));

INSERT INTO event_participants (event_id, person_id, role) VALUES
(1, (SELECT id FROM people WHERE gramps_id='I0005'), 'Familie'),
(2, (SELECT id FROM people WHERE gramps_id='I0006'), 'Familie'),
(3, (SELECT id FROM people WHERE gramps_id='I0006'), 'Familie'),
(4, (SELECT id FROM people WHERE gramps_id='I0013'), 'Familie'),
(5, (SELECT id FROM people WHERE gramps_id='I0008'), 'Familie');

-- Quellen
INSERT INTO sources (gramps_id, title, author, publication) VALUES
('S0001', 'The Complete Peerage', 'G. E. Cokayne', 'London: 1910-1959'),
('S0002', 'Genealogics - Leo van de Pas', 'Leo van de Pas', 'Online-Datenbank'),
('S0003', 'Geschichte Englands', 'Various', 'Stuttgart: Klett, 1998');

-- Zitate
INSERT INTO citations (gramps_id, source_id, person_id, page, text) VALUES
('C0001', (SELECT id FROM sources WHERE gramps_id='S0001'), (SELECT id FROM people WHERE gramps_id='I0005'), 'S. 112', 'Stammtafel der Tudors'),
('C0002', (SELECT id FROM sources WHERE gramps_id='S0002'), (SELECT id FROM people WHERE gramps_id='I0007'), 'Eintrag 4482', 'Verifiziert durch Leo van de Pas'),
('C0003', (SELECT id FROM sources WHERE gramps_id='S0003'), (SELECT id FROM people WHERE gramps_id='I0008'), 'Kap. 12', 'Herkunft aus dem Haus Stuart');

-- Archive
INSERT INTO repositories (gramps_id, name, repo_type) VALUES
('R0001', 'British Library', 'Archiv'),
('R0002', 'Genealogics', 'Online-Plattform');

-- Notizen
INSERT INTO notes (gramps_id, text, person_id) VALUES
('N0001', 'Heinrich VII. begründete die Tudor-Dynastie nach dem Ende der Rosenkriege.', (SELECT id FROM people WHERE gramps_id='I0005')),
('N0002', 'Elisabeth I. blieb zeitlebens unverheiratet ("Die Jungfrau Königin").', (SELECT id FROM people WHERE gramps_id='I0006')),
('N0003', 'Maria Stuart wurde 1587 auf Anordnung von Elisabeth I. hingerichtet.', (SELECT id FROM people WHERE gramps_id='I0007')),
('N0004', 'Karl I. wurde nach dem englischen Bürgerkrieg hingerichtet.', (SELECT id FROM people WHERE gramps_id='I0008'));

-- Medien (Platzhalter, keine echten Dateien)
INSERT INTO media (gramps_id, title, description, file_name, mime_type, person_id) VALUES
('O0001', ' Heinrich VII.', 'Porträt von Heinrich VII.', 'henrich7.jpg', 'image/jpeg', (SELECT id FROM people WHERE gramps_id='I0005')),
('O0002', 'Elisabeth I.', 'Porträt von Elisabeth I.', 'elisabeth1.jpg', 'image/jpeg', (SELECT id FROM people WHERE gramps_id='I0006')),
('O0003', 'Maria Stuart', 'Porträt von Maria Stuart', 'maria-stuart.jpg', 'image/jpeg', (SELECT id FROM people WHERE gramps_id='I0007')),
('O0004', 'Karte der Britischen Inseln', 'Historische Karte', 'british-isles.jpg', 'image/jpeg', NULL);

-- Blog
INSERT INTO blog_posts (title, body, author, published_at) VALUES
('The Lasting Legacy of Queen Elizabeth II', 'Ein Rückblick auf das Vermögen von Queen Elizabeth II und ihre Bedeutung für das Commonwealth.', 'Redaktion', DATE_SUB(CURDATE(), INTERVAL 160 DAY)),
('Neue Funktionen in Gramps Web', 'Überblick über die neuesten Funktionen: Familiengraphen, Aufgabenboard und Heatmap.', 'Redaktion', DATE_SUB(CURDATE(), INTERVAL 300 DAY)),
('Tipps für die Ahnenforschung', 'Wie man mit Gramps Desktop und Gramps Web effective zusammenarbeitet.', 'Redaktion', DATE_SUB(CURDATE(), INTERVAL 400 DAY));

-- Änderungsprotokoll (relativ zu jetzt)
INSERT INTO changes (object_type, object_id, label, changed_by, changed_at) VALUES
('Person',  (SELECT id FROM people WHERE gramps_id='I0013'), 'Sophia von Hannover', 'DemoBenutzer', DATE_SUB(NOW(), INTERVAL 2 HOUR)),
('Person',  (SELECT id FROM people WHERE gramps_id='I0014'), 'Georg II.', 'DemoBenutzer', DATE_SUB(NOW(), INTERVAL 8 HOUR)),
('Familie', (SELECT id FROM families WHERE gramps_id='F0005'), 'F0005', 'DemoBenutzer', DATE_SUB(NOW(), INTERVAL 8 HOUR)),
('Ereignis',(SELECT id FROM events WHERE gramps_id='E0004'), 'Heirat 1714', 'DemoBenutzer', DATE_SUB(NOW(), INTERVAL 8 HOUR)),
('Notiz',   (SELECT id FROM notes WHERE gramps_id='N0004'), 'N0004', 'DemoBenutzer', DATE_SUB(NOW(), INTERVAL 8 HOUR)),
('Medium',  (SELECT id FROM media WHERE gramps_id='O0003'), 'Maria Stuart', 'DemoBenutzer', DATE_SUB(NOW(), INTERVAL 8 HOUR));

-- ------------------------------------------------------------
-- Bookmarks (Stern-Markierungen der Benutzer)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS bookmarks (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  obj_type VARCHAR(30) NOT NULL,
  obj_id INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_bookmark (user_id, obj_type, obj_id),
  KEY idx_bm_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS tasks (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(200) NOT NULL,
  description TEXT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'open',
  object_type VARCHAR(30) NULL,
  object_id INT UNSIGNED NULL,
  due_date DATE NULL,
  created_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_task_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- DNA (Tests/Kits pro Person und deren Treffer, wie in Gramps Web)
CREATE TABLE IF NOT EXISTS dna_tests (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  gramps_id VARCHAR(20) NOT NULL UNIQUE,
  person_id INT UNSIGNED NOT NULL,
  provider VARCHAR(60) NOT NULL,
  test_type VARCHAR(20) NOT NULL DEFAULT 'autosomal',
  kit VARCHAR(50) NULL,
  test_date DATE NULL,
  notes TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_dna_person (person_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dna_matches (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  test_id INT UNSIGNED NOT NULL,
  match_person_id INT UNSIGNED NOT NULL,
  cm DECIMAL(7,2) NOT NULL DEFAULT 0,
  segments SMALLINT UNSIGNED NULL,
  note VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_dna_match_test (test_id),
  KEY idx_dna_match_person (match_person_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS settings (
  skey VARCHAR(64) PRIMARY KEY,
  svalue TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;
