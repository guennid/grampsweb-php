-- ============================================================
-- BEISPIELDATEN (optional)
-- ============================================================
-- Wird vom Installer NICHT mehr geladen: nach der Installation
-- ist die Datenbank absichtlich leer. Manuell einspielbar fuer
-- Demo-Zwecke, z. B.:
--   mysql -u BENUZER -p DATENBANK < sql/sample_data.sql
-- Voraussetzung: sql/schema.sql wurde zuvor eingespielt.
-- ============================================================
-- BEISPIELDATEN
-- ============================================================

-- Personen: Geburtstag/Todestag immer relativ zu heute, damit
-- die Jahrestage auf der Startseite stets Eintraege zeigen.
INSERT INTO people (gramps_id, given_name, surname, prefix, sex, birth_date, birth_place, death_date, death_place, is_main) VALUES
('I0001', 'Aubrey',  'de VERE', 'Sir', 'M', DATE_SUB(CURDATE(), INTERVAL 832 YEAR), 'Oxford, England',          DATE_SUB(CURDATE(), INTERVAL 832 YEAR), NULL, 1),
('I0002', 'Maud',    'De SAINT HILLARY', '', 'F', DATE_SUB(CURDATE(), INTERVAL 833 YEAR), NULL,               DATE_SUB(CURDATE(), INTERVAL 833 YEAR), 'Wayland, Norfolk, England', 0),
('I0003', 'John',    ', John Lackland King of England', '', 'M', DATE_SUB(CURDATE(), INTERVAL 859 YEAR), 'Beaumont Palace, Oxford, England', DATE_SUB(CURDATE(), INTERVAL 806 YEAR), NULL, 0),
('I0004', 'Hedwig',  ', Princess Of Bavaria', '', 'F', DATE_SUB(CURDATE(), INTERVAL 1123 YEAR), NULL,         DATE_SUB(CURDATE(), INTERVAL 1123 YEAR), NULL, 0),
('I0005', 'Heinrich','Tudor', 'König', 'M', DATE_SUB(CURDATE(), INTERVAL 532 YEAR), 'Greenwich, London, England', DATE_SUB(CURDATE(), INTERVAL 507 YEAR), 'Richmond, Surrey, England', 0),
('I0006', 'Elisabeth','Tudor', 'Königin', 'F', DATE_SUB(CURDATE(), INTERVAL 528 YEAR), 'Greenwich, London, England', DATE_SUB(CURDATE(), INTERVAL 463 YEAR), 'London, England', 0),
('I0007', 'Maria',   'Stuart', 'Königin', 'F', DATE_SUB(CURDATE(), INTERVAL 466 YEAR), 'Linlithgow, Schottland', DATE_SUB(CURDATE(), INTERVAL 425 YEAR), 'Peterborough, England', 0),
('I0008', 'Karl',    'I. Stuart', 'König', 'M', DATE_SUB(CURDATE(), INTERVAL 421 YEAR), 'Dunfermline, Schottland', DATE_SUB(CURDATE(), INTERVAL 359 YEAR), 'London, England', 0),
('I0009', 'Anna',    'von Österreich', '', 'F', DATE_SUB(CURDATE(), INTERVAL 468 YEAR), 'Brüssel, Belgien',   DATE_SUB(CURDATE(), INTERVAL 431 YEAR), NULL, 0),
('I0010', 'Philipp', 'von Spanien', '', 'M', DATE_SUB(CURDATE(), INTERVAL 502 YEAR), 'Valladolid, Spanien',   DATE_SUB(CURDATE(), INTERVAL 439 YEAR), 'Brussel, Belgien', 0),
('I0011', 'Friedrich', 'von der Pfalz', '', 'M', DATE_SUB(CURDATE(), INTERVAL 412 YEAR), 'Pfalzfeld, Deutschland', DATE_SUB(CURDATE(), INTERVAL 352 YEAR), NULL, 0),
('I0012', 'Elisabeth', 'von der Pfalz', '', 'F', DATE_SUB(CURDATE(), INTERVAL 408 YEAR), 'Pfalzfeld, Deutschland', DATE_SUB(CURDATE(), INTERVAL 347 YEAR), NULL, 0),
('I0013', 'Sophia',  'von Hannover', '', 'F', DATE_SUB(CURDATE(), INTERVAL 340 YEAR), 'Hannover, Deutschland', DATE_SUB(CURDATE(), INTERVAL 275 YEAR), 'Kensington, London, England', 0),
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
