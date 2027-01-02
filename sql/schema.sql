-- ============================================================
-- Gramps-Web-Nachbau in PHP/MySQL - Datenbankschema
-- Stand: live-Dump der Arbeitsdatenbank (latest).
-- Wird von install.php applied; zusaetzlich laeuft danach
-- GrampsImporter::ensureSchema() (Quelle der Wahrheit fuer
-- Import-/Sync-Detailspalten).
-- ============================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ------------------------------------------------------------
-- attributes
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `attributes` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `ref_type` varchar(20) NOT NULL,
  `ref_id` int(10) unsigned NOT NULL,
  `attr_type` varchar(100) NOT NULL DEFAULT '',
  `attr_value` text,
  PRIMARY KEY (`id`),
  KEY `idx_ref` (`ref_type`,`ref_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- blog_posts
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `blog_posts` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(255) NOT NULL,
  `body` text,
  `author` varchar(100) NOT NULL DEFAULT 'Redaktion',
  `published_at` date NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- bookmarks
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `bookmarks` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `obj_type` varchar(30) NOT NULL,
  `obj_id` int(10) unsigned NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_bookmark` (`user_id`,`obj_type`,`obj_id`),
  KEY `idx_bm_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- changes
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `changes` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `object_type` varchar(50) NOT NULL,
  `object_id` int(10) unsigned NOT NULL,
  `label` varchar(255) NOT NULL DEFAULT '',
  `changed_by` varchar(100) NOT NULL DEFAULT 'System',
  `changed_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_changed` (`changed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- childref_citations
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `childref_citations` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `family_id` int(10) unsigned NOT NULL,
  `child_id` int(10) unsigned NOT NULL,
  `citation_id` int(10) unsigned NOT NULL,
  `ord` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_crc_childref` (`family_id`,`child_id`,`ord`),
  KEY `fk_crc_child` (`child_id`),
  KEY `fk_crc_citation` (`citation_id`),
  CONSTRAINT `fk_crc_child` FOREIGN KEY (`child_id`) REFERENCES `people` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_crc_citation` FOREIGN KEY (`citation_id`) REFERENCES `citations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_crc_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- citations
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `citations` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `gramps_id` varchar(20) NOT NULL,
  `source_id` int(10) unsigned DEFAULT NULL,
  `person_id` int(10) unsigned DEFAULT NULL,
  `event_id` int(10) unsigned DEFAULT NULL,
  `media_id` int(10) unsigned DEFAULT NULL,
  `page` text NOT NULL,
  `text` text,
  `confidence` tinyint(3) unsigned DEFAULT NULL,
  `date_val` date DEFAULT NULL,
  `date_raw` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `date_type` varchar(10) DEFAULT NULL,
  `date_quality` varchar(12) DEFAULT NULL,
  `date_kind` varchar(8) DEFAULT NULL,
  `priv` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gramps_id` (`gramps_id`),
  KEY `idx_source` (`source_id`),
  KEY `idx_media` (`media_id`),
  KEY `fk_cit_person` (`person_id`),
  KEY `fk_cit_event` (`event_id`),
  CONSTRAINT `fk_cit_event` FOREIGN KEY (`event_id`) REFERENCES `events` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_cit_media` FOREIGN KEY (`media_id`) REFERENCES `media` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_cit_person` FOREIGN KEY (`person_id`) REFERENCES `people` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_cit_source` FOREIGN KEY (`source_id`) REFERENCES `sources` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- event_citations
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `event_citations` (
  `event_id` int(10) unsigned NOT NULL,
  `citation_id` int(10) unsigned NOT NULL,
  `ord` int(11) DEFAULT NULL,
  PRIMARY KEY (`event_id`,`citation_id`),
  KEY `idx_citation` (`citation_id`),
  CONSTRAINT `fk_ec_cit` FOREIGN KEY (`citation_id`) REFERENCES `citations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ec_event` FOREIGN KEY (`event_id`) REFERENCES `events` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- event_families
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `event_families` (
  `event_id` int(10) unsigned NOT NULL,
  `family_id` int(10) unsigned NOT NULL,
  `ord` int(11) DEFAULT NULL,
  `role` varchar(50) NOT NULL DEFAULT '',
  PRIMARY KEY (`event_id`,`family_id`),
  KEY `idx_family` (`family_id`),
  CONSTRAINT `fk_ef_event` FOREIGN KEY (`event_id`) REFERENCES `events` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ef_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- event_participants
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `event_participants` (
  `event_id` int(10) unsigned NOT NULL,
  `person_id` int(10) unsigned NOT NULL,
  `role` varchar(50) NOT NULL DEFAULT '',
  `ord` int(11) DEFAULT NULL,
  `priv` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`event_id`,`person_id`),
  KEY `idx_person` (`person_id`),
  CONSTRAINT `fk_ep_event` FOREIGN KEY (`event_id`) REFERENCES `events` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ep_person` FOREIGN KEY (`person_id`) REFERENCES `people` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- events
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `events` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `gramps_id` varchar(100) NOT NULL,
  `event_type` varchar(50) NOT NULL DEFAULT 'Unbekannt',
  `description` text NOT NULL,
  `date_val` date DEFAULT NULL,
  `date_raw` varchar(80) DEFAULT NULL,
  `place_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `date_type` varchar(10) DEFAULT NULL,
  `date_quality` varchar(12) DEFAULT NULL,
  `date_kind` varchar(8) DEFAULT NULL,
  `priv` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gramps_id` (`gramps_id`),
  KEY `idx_place` (`place_id`),
  KEY `idx_events_date` (`date_val`),
  KEY `idx_events_place_date` (`place_id`,`date_val`),
  CONSTRAINT `fk_evt_place` FOREIGN KEY (`place_id`) REFERENCES `places` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- families
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `families` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `gramps_id` varchar(20) NOT NULL,
  `husband_id` int(10) unsigned DEFAULT NULL,
  `wife_id` int(10) unsigned DEFAULT NULL,
  `rel_type` varchar(50) NOT NULL DEFAULT '',
  `marriage_date` date DEFAULT NULL,
  `marriage_date_raw` varchar(60) DEFAULT NULL,
  `marriage_place` varchar(150) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `priv` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gramps_id` (`gramps_id`),
  KEY `idx_husband` (`husband_id`),
  KEY `idx_wife` (`wife_id`),
  KEY `idx_families_marriage` (`marriage_date`),
  CONSTRAINT `fk_fam_husband` FOREIGN KEY (`husband_id`) REFERENCES `people` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_fam_wife` FOREIGN KEY (`wife_id`) REFERENCES `people` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- family_children
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `family_children` (
  `family_id` int(10) unsigned NOT NULL,
  `child_id` int(10) unsigned NOT NULL,
  `ord_childof` int(11) DEFAULT NULL,
  `ord_childref` int(11) DEFAULT NULL,
  `priv` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`family_id`,`child_id`),
  KEY `idx_child` (`child_id`),
  CONSTRAINT `fk_fc_child` FOREIGN KEY (`child_id`) REFERENCES `people` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_fc_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- family_citations
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `family_citations` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `family_id` int(10) unsigned NOT NULL,
  `citation_id` int(10) unsigned NOT NULL,
  `ord` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_family` (`family_id`),
  KEY `idx_citation` (`citation_id`),
  CONSTRAINT `fk_famcit_cit` FOREIGN KEY (`citation_id`) REFERENCES `citations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_famcit_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- import_jobs
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `import_jobs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `filename` varchar(255) NOT NULL,
  `path` varchar(500) NOT NULL,
  `replace_flag` tinyint(1) NOT NULL DEFAULT 0,
  `wipe_flag` tinyint(1) NOT NULL DEFAULT 0,
  `status` varchar(20) NOT NULL DEFAULT 'queued',
  `phase` varchar(40) NOT NULL DEFAULT '',
  `processed` int(11) NOT NULL DEFAULT 0,
  `result` mediumtext,
  `error` text,
  `created_at` datetime NOT NULL,
  `started_at` datetime DEFAULT NULL,
  `finished_at` datetime DEFAULT NULL,
  `heartbeat_at` datetime DEFAULT NULL,
  `counts` text,
  `current_el` varchar(40) NOT NULL DEFAULT '',
  `resume_state` text,
  PRIMARY KEY (`id`),
  KEY `import_jobs_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- media
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `media` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `gramps_id` varchar(20) NOT NULL,
  `title` varchar(255) NOT NULL DEFAULT '',
  `description` text,
  `file_name` varchar(255) DEFAULT NULL,
  `mime_type` varchar(100) DEFAULT NULL,
  `checksum` varchar(64) DEFAULT NULL,
  `date_val` date DEFAULT NULL,
  `date_raw` varchar(60) DEFAULT NULL,
  `person_id` int(10) unsigned DEFAULT NULL,
  `ocr_text` mediumtext DEFAULT NULL,
  `ocr_status` varchar(20) NOT NULL DEFAULT '',
  `ocr_updated_at` datetime DEFAULT NULL,
  `ocr_error` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gramps_id` (`gramps_id`),
  KEY `idx_person` (`person_id`),
  CONSTRAINT `fk_media_person` FOREIGN KEY (`person_id`) REFERENCES `people` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- name_citations
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `name_citations` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name_id` int(10) unsigned NOT NULL,
  `citation_id` int(10) unsigned NOT NULL,
  `ord` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_name` (`name_id`),
  KEY `idx_citation` (`citation_id`),
  CONSTRAINT `fk_nc_cit` FOREIGN KEY (`citation_id`) REFERENCES `citations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_nc_name` FOREIGN KEY (`name_id`) REFERENCES `person_names` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- note_links
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `note_links` (
  `note_id` int(10) unsigned NOT NULL,
  `ref_type` varchar(20) NOT NULL,
  `ref_id` int(10) unsigned NOT NULL,
  `ord` int(11) DEFAULT NULL,
  PRIMARY KEY (`note_id`,`ref_type`,`ref_id`),
  KEY `idx_ref` (`ref_type`,`ref_id`),
  CONSTRAINT `fk_nl_note` FOREIGN KEY (`note_id`) REFERENCES `notes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- notes
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `notes` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `gramps_id` varchar(20) NOT NULL,
  `note_type` varchar(50) NOT NULL DEFAULT '',
  `text` text NOT NULL,
  `person_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `format` varchar(20) NOT NULL DEFAULT '',
  `styles` text,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gramps_id` (`gramps_id`),
  KEY `idx_person` (`person_id`),
  CONSTRAINT `fk_note_person` FOREIGN KEY (`person_id`) REFERENCES `people` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- object_objrefs
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `object_objrefs` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `obj_type` varchar(20) NOT NULL,
  `obj_id` int(10) unsigned NOT NULL,
  `media_id` int(10) unsigned NOT NULL,
  `ord` int(11) NOT NULL DEFAULT 0,
  `priv` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_objref` (`obj_type`,`obj_id`,`ord`),
  KEY `idx_or_media` (`media_id`),
  CONSTRAINT `fk_or_media` FOREIGN KEY (`media_id`) REFERENCES `media` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- people
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `people` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `gramps_id` varchar(20) NOT NULL,
  `given_name` varchar(100) NOT NULL DEFAULT '',
  `surname` varchar(100) NOT NULL DEFAULT '',
  `name_key` varchar(255) NOT NULL DEFAULT '',
  `prefix` varchar(50) NOT NULL DEFAULT '',
  `sex` enum('M','F','U') NOT NULL DEFAULT 'U',
  `birth_date` date DEFAULT NULL,
  `birth_date_raw` varchar(60) DEFAULT NULL,
  `birth_place` varchar(150) DEFAULT NULL,
  `death_date` date DEFAULT NULL,
  `death_date_raw` varchar(60) DEFAULT NULL,
  `death_place` varchar(150) DEFAULT NULL,
  `is_main` tinyint(1) NOT NULL DEFAULT 0,
  `photo` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `lds_ord_type` varchar(20) NOT NULL DEFAULT '',
  `lds_ord_place_id` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gramps_id` (`gramps_id`),
  KEY `idx_surname` (`surname`),
  KEY `idx_people_name` (`surname`,`given_name`),
  KEY `idx_people_name_key` (`name_key`),
  KEY `idx_people_birth` (`birth_date`),
  KEY `idx_people_death` (`death_date`),
  FULLTEXT KEY `ft_people_name` (`prefix`,`given_name`,`surname`),
  KEY `fk_plo_place` (`lds_ord_place_id`),
  CONSTRAINT `fk_plo_place` FOREIGN KEY (`lds_ord_place_id`) REFERENCES `places` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- person_associations
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `person_associations` (
  `person_id` int(10) unsigned NOT NULL,
  `other_id` int(10) unsigned NOT NULL,
  `assoc_type` varchar(50) NOT NULL DEFAULT '',
  `ord` int(11) DEFAULT NULL,
  PRIMARY KEY (`person_id`,`other_id`),
  KEY `idx_other` (`other_id`),
  CONSTRAINT `fk_pa_other` FOREIGN KEY (`other_id`) REFERENCES `people` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pa_person` FOREIGN KEY (`person_id`) REFERENCES `people` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- person_citations
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `person_citations` (
  `person_id` int(10) unsigned NOT NULL,
  `citation_id` int(10) unsigned NOT NULL,
  `ord` int(11) DEFAULT NULL,
  PRIMARY KEY (`person_id`,`citation_id`),
  KEY `idx_citation` (`citation_id`),
  CONSTRAINT `fk_pc_cit` FOREIGN KEY (`citation_id`) REFERENCES `citations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pc_person` FOREIGN KEY (`person_id`) REFERENCES `people` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- person_name_surnames
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `person_name_surnames` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name_id` int(10) unsigned NOT NULL,
  `ord` smallint(6) NOT NULL DEFAULT 0,
  `surname` varchar(255) NOT NULL DEFAULT '',
  `prefix` varchar(50) NOT NULL DEFAULT '',
  `connector` varchar(10) NOT NULL DEFAULT '',
  `is_primary` tinyint(1) NOT NULL DEFAULT 1,
  `derivation` varchar(50) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `idx_pns_name` (`name_id`),
  CONSTRAINT `fk_pns_name` FOREIGN KEY (`name_id`) REFERENCES `person_names` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- person_names
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `person_names` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `person_id` int(10) unsigned NOT NULL,
  `name_type` varchar(50) NOT NULL DEFAULT '',
  `given_names` text NOT NULL,
  `surname` varchar(255) NOT NULL DEFAULT '',
  `prefix` varchar(50) NOT NULL DEFAULT '',
  `suffix` varchar(50) NOT NULL DEFAULT '',
  `family_nick` varchar(100) NOT NULL DEFAULT '',
  `patronymic` varchar(100) NOT NULL DEFAULT '',
  `title` varchar(50) NOT NULL DEFAULT '',
  `is_primary` tinyint(1) NOT NULL DEFAULT 0,
  `call` varchar(100) NOT NULL DEFAULT '',
  `nick` varchar(255) NOT NULL DEFAULT '',
  `group_as` varchar(100) NOT NULL DEFAULT '',
  `derivation` varchar(100) NOT NULL DEFAULT '',
  `surname_present` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `idx_person` (`person_id`),
  FULLTEXT KEY `ft_person_names` (`prefix`,`given_names`,`surname`),
  CONSTRAINT `fk_pn_person` FOREIGN KEY (`person_id`) REFERENCES `people` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- person_parentins
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `person_parentins` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `person_id` int(10) unsigned NOT NULL,
  `family_id` int(10) unsigned NOT NULL,
  `ord` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ppi_person` (`person_id`,`ord`),
  KEY `fk_ppi_family` (`family_id`),
  CONSTRAINT `fk_ppi_family` FOREIGN KEY (`family_id`) REFERENCES `families` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ppi_person` FOREIGN KEY (`person_id`) REFERENCES `people` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- place_alt_names
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `place_alt_names` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `place_id` int(10) unsigned NOT NULL,
  `name` varchar(255) NOT NULL,
  `lang` varchar(20) NOT NULL DEFAULT '',
  `date_raw` varchar(80) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `idx_place` (`place_id`),
  CONSTRAINT `fk_pan_place` FOREIGN KEY (`place_id`) REFERENCES `places` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- place_citations
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `place_citations` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `place_id` int(10) unsigned NOT NULL,
  `citation_id` int(10) unsigned NOT NULL,
  `ord` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_place` (`place_id`),
  KEY `idx_citation` (`citation_id`),
  CONSTRAINT `fk_plc_cit` FOREIGN KEY (`citation_id`) REFERENCES `citations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_plc_place` FOREIGN KEY (`place_id`) REFERENCES `places` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- place_locations
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `place_locations` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `place_id` int(10) unsigned NOT NULL,
  `street` varchar(255) NOT NULL DEFAULT '',
  `locality` varchar(100) NOT NULL DEFAULT '',
  `city` varchar(100) NOT NULL DEFAULT '',
  `parish` varchar(100) NOT NULL DEFAULT '',
  `county` varchar(100) NOT NULL DEFAULT '',
  `state` varchar(100) NOT NULL DEFAULT '',
  `country` varchar(100) NOT NULL DEFAULT '',
  `postal` varchar(20) NOT NULL DEFAULT '',
  `phone` varchar(50) NOT NULL DEFAULT '',
  `ord` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_place` (`place_id`),
  CONSTRAINT `fk_ploc_place` FOREIGN KEY (`place_id`) REFERENCES `places` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- place_parents
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `place_parents` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `place_id` int(10) unsigned NOT NULL,
  `parent_place_id` int(10) unsigned NOT NULL,
  `ord` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_pp_place` (`place_id`,`ord`),
  KEY `fk_pp_parent` (`parent_place_id`),
  CONSTRAINT `fk_pp_parent` FOREIGN KEY (`parent_place_id`) REFERENCES `places` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pp_place` FOREIGN KEY (`place_id`) REFERENCES `places` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- places
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `places` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `gramps_id` varchar(20) NOT NULL,
  `name` varchar(150) NOT NULL,
  `place_type` varchar(50) NOT NULL DEFAULT 'Ort',
  `latitude` decimal(9,6) DEFAULT NULL,
  `longitude` decimal(9,6) DEFAULT NULL,
  `parent_id` int(10) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `title` varchar(255) NOT NULL DEFAULT '',
  `loc_street` varchar(255) NOT NULL DEFAULT '',
  `loc_locality` varchar(100) NOT NULL DEFAULT '',
  `loc_city` varchar(100) NOT NULL DEFAULT '',
  `loc_parish` varchar(100) NOT NULL DEFAULT '',
  `loc_county` varchar(100) NOT NULL DEFAULT '',
  `loc_state` varchar(100) NOT NULL DEFAULT '',
  `loc_country` varchar(100) NOT NULL DEFAULT '',
  `loc_postal` varchar(20) NOT NULL DEFAULT '',
  `loc_phone` varchar(50) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gramps_id` (`gramps_id`),
  KEY `idx_parent` (`parent_id`),
  KEY `idx_places_name` (`name`),
  CONSTRAINT `fk_place_parent` FOREIGN KEY (`parent_id`) REFERENCES `places` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- repositories
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `repositories` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `gramps_id` varchar(20) NOT NULL,
  `name` varchar(150) NOT NULL,
  `repo_type` varchar(50) NOT NULL DEFAULT 'Archiv',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `addr_street` varchar(255) NOT NULL DEFAULT '',
  `addr_locality` varchar(100) NOT NULL DEFAULT '',
  `addr_city` varchar(100) NOT NULL DEFAULT '',
  `addr_county` varchar(100) NOT NULL DEFAULT '',
  `addr_state` varchar(100) NOT NULL DEFAULT '',
  `addr_country` varchar(100) NOT NULL DEFAULT '',
  `addr_postal` varchar(20) NOT NULL DEFAULT '',
  `addr_phone` varchar(50) NOT NULL DEFAULT '',
  `has_address` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gramps_id` (`gramps_id`),
  KEY `idx_repositories_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- settings
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `settings` (
  `skey` varchar(64) NOT NULL,
  `svalue` text NOT NULL,
  PRIMARY KEY (`skey`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- source_repositories
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `source_repositories` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `source_id` int(10) unsigned NOT NULL,
  `repo_id` int(10) unsigned NOT NULL,
  `callno` varchar(100) NOT NULL DEFAULT '',
  `medium` varchar(50) NOT NULL DEFAULT '',
  `ord` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_source` (`source_id`),
  KEY `fk_sr_repo` (`repo_id`),
  CONSTRAINT `fk_sr_repo` FOREIGN KEY (`repo_id`) REFERENCES `repositories` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sr_source` FOREIGN KEY (`source_id`) REFERENCES `sources` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- sources
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sources` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `gramps_id` varchar(20) NOT NULL,
  `title` text NOT NULL,
  `author` varchar(150) NOT NULL DEFAULT '',
  `publication` varchar(255) NOT NULL DEFAULT '',
  `repository_id` int(10) unsigned DEFAULT NULL,
  `call_number` varchar(100) NOT NULL DEFAULT '',
  `medium` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `abbrev` varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gramps_id` (`gramps_id`),
  KEY `idx_repo` (`repository_id`),
  CONSTRAINT `fk_src_repo` FOREIGN KEY (`repository_id`) REFERENCES `repositories` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- sync_handles
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sync_handles` (
  `handle` varchar(64) NOT NULL,
  `gramps_id` varchar(100) NOT NULL,
  `ref_type` varchar(16) NOT NULL DEFAULT '',
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`handle`),
  KEY `idx_gid` (`gramps_id`,`handle`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- sync_tokens
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sync_tokens` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `token` varchar(512) NOT NULL,
  `label` varchar(100) NOT NULL DEFAULT '',
  `kind` varchar(16) NOT NULL DEFAULT 'access',
  `user_id` int(10) unsigned NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `expires_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_token` (`token`),
  KEY `idx_user` (`user_id`),
  CONSTRAINT `fk_st_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- sync_tasks (WebSync-Aufgabenwarteschlange, rein DB-gesteuert)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sync_tasks` (
  `id` varchar(36) NOT NULL,
  `type` varchar(32) NOT NULL DEFAULT 'transactions',
  `name` varchar(64) NOT NULL DEFAULT 'process_transactions',
  `status` varchar(16) NOT NULL DEFAULT 'queued',
  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
  `payload` longtext NOT NULL,
  `total_items` int(10) unsigned NOT NULL DEFAULT 0,
  `processed_items` int(10) unsigned NOT NULL DEFAULT 0,
  `chunk_size` int(10) unsigned NOT NULL DEFAULT 25,
  `force_flag` tinyint(1) NOT NULL DEFAULT 0,
  `result` longtext DEFAULT NULL,
  `error` text DEFAULT NULL,
  `info` varchar(255) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `started_at` datetime DEFAULT NULL,
  `finished_at` datetime DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_sync_tasks_user` (`user_id`),
  KEY `idx_sync_tasks_status` (`status`),
  KEY `idx_sync_tasks_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- sync_conflicts (WebSync-Konfliktprotokoll)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `sync_conflicts` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `task_id` varchar(36) NOT NULL DEFAULT '',
  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
  `object_class` varchar(40) NOT NULL DEFAULT '',
  `gramps_id` varchar(100) NOT NULL DEFAULT '',
  `handle` varchar(64) NOT NULL DEFAULT '',
  `conflict_type` varchar(40) NOT NULL,
  `resolution` varchar(20) NOT NULL DEFAULT 'rejected',
  `message` text DEFAULT NULL,
  `details` longtext DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_sync_conflicts_task` (`task_id`),
  KEY `idx_sync_conflicts_user` (`user_id`),
  KEY `idx_sync_conflicts_created` (`created_at`),
  KEY `idx_sync_conflicts_gid` (`gramps_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- tag_links
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tag_links` (
  `tag_id` int(10) unsigned NOT NULL,
  `ref_type` varchar(20) NOT NULL,
  `ref_id` int(10) unsigned NOT NULL,
  `ord` int(11) DEFAULT NULL,
  PRIMARY KEY (`tag_id`,`ref_type`,`ref_id`),
  KEY `idx_ref` (`ref_type`,`ref_id`),
  CONSTRAINT `fk_tl_tag` FOREIGN KEY (`tag_id`) REFERENCES `tags` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- tags
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tags` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `gramps_id` varchar(20) DEFAULT NULL,
  `name` varchar(100) NOT NULL,
  `color` varchar(20) NOT NULL DEFAULT '',
  `priority` int(11) DEFAULT NULL,
  `sync_handle` varchar(32) NOT NULL DEFAULT '',
  `change_ts` bigint(20) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_gramps_id` (`gramps_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- tasks
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tasks` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(200) NOT NULL,
  `description` text,
  `status` varchar(20) NOT NULL DEFAULT 'open',
  `priority` varchar(10) NOT NULL DEFAULT 'normal',
  `object_type` varchar(30) DEFAULT NULL,
  `object_id` int(10) unsigned DEFAULT NULL,
  `due_date` date DEFAULT NULL,
  `reminder_sent_at` datetime DEFAULT NULL,
  `created_by` int(10) unsigned NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_task_status` (`status`),
  KEY `idx_task_due` (`due_date`),
  KEY `idx_task_priority` (`priority`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- urls
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `urls` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `ref_type` varchar(20) NOT NULL,
  `ref_id` int(10) unsigned NOT NULL,
  `href` varchar(500) NOT NULL,
  `link_type` varchar(100) NOT NULL DEFAULT '',
  `description` text,
  PRIMARY KEY (`id`),
  KEY `idx_ref` (`ref_type`,`ref_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- trash (Papierkorb: geloeschte Objekte je Benutzer)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `trash` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
  `user_name` varchar(100) NOT NULL DEFAULT '',
  `object_type` varchar(50) NOT NULL,
  `object_id` int(10) unsigned NOT NULL,
  `gramps_id` varchar(100) NOT NULL DEFAULT '',
  `label` varchar(255) NOT NULL DEFAULT '',
  `payload` mediumtext NOT NULL,
  `deleted_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_trash_user` (`user_id`,`deleted_at`),
  KEY `idx_trash_type` (`object_type`),
  KEY `idx_trash_deleted` (`deleted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- app_errors (zentrales Fehlerlog)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `app_errors` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `level` varchar(20) NOT NULL DEFAULT 'error',
  `source` varchar(100) NOT NULL DEFAULT '',
  `message` text NOT NULL,
  `context` text,
  `request_uri` varchar(500) NOT NULL DEFAULT '',
  `user_id` int(10) unsigned DEFAULT NULL,
  `ip` varchar(45) NOT NULL DEFAULT '',
  `file` varchar(255) NOT NULL DEFAULT '',
  `line` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_app_errors_time` (`created_at`),
  KEY `idx_app_errors_level` (`level`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- merge_log (Merge-Protokoll fuer vollstaendiges Rueckgaengigmachen)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `merge_log` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL DEFAULT 0,
  `user_name` varchar(100) NOT NULL DEFAULT '',
  `object_type` varchar(20) NOT NULL,
  `target_id` int(10) unsigned NOT NULL,
  `target_gramps_id` varchar(100) NOT NULL DEFAULT '',
  `target_label` varchar(255) NOT NULL DEFAULT '',
  `source_id` int(10) unsigned NOT NULL,
  `source_gramps_id` varchar(100) NOT NULL DEFAULT '',
  `source_label` varchar(255) NOT NULL DEFAULT '',
  `target_before` mediumtext NOT NULL,
  `target_after` mediumtext NOT NULL,
  `source_row` mediumtext NOT NULL,
  `operations` longtext NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `undone_at` datetime DEFAULT NULL,
  `undone_by` varchar(100) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `idx_merge_user` (`user_id`,`created_at`),
  KEY `idx_merge_type` (`object_type`),
  KEY `idx_merge_target` (`object_type`,`target_id`),
  KEY `idx_merge_source` (`object_type`,`source_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- tree_views (gespeicherte Stammbaum-Ansichten je Benutzer)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tree_views` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `name` varchar(100) NOT NULL,
  `params` text NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_tree_view_user_name` (`user_id`,`name`),
  KEY `idx_tree_view_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- saved_searches (gespeicherte Suchen je Benutzer)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `saved_searches` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `name` varchar(100) NOT NULL,
  `params` text NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_saved_search_user_name` (`user_id`,`name`),
  KEY `idx_saved_search_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- users
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `users` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `username` varchar(100) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `display_name` varchar(100) NOT NULL DEFAULT '',
  `email` varchar(255) DEFAULT NULL,
  `role` enum('admin','editor','viewer','guest') NOT NULL DEFAULT 'guest',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `lang` varchar(5) DEFAULT NULL,
  `must_change_password` tinyint(1) NOT NULL DEFAULT 0,
  `password_changed_at` datetime DEFAULT NULL,
  `totp_secret` varchar(64) DEFAULT NULL,
  `totp_enabled` tinyint(1) NOT NULL DEFAULT 0,
  `totp_recovery` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- share_links (oeffentliche Lese-Links mit Ablaufdatum)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `share_links` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `token_hash` char(64) NOT NULL,
  `label` varchar(100) NOT NULL DEFAULT '',
  `expires_at` datetime NOT NULL,
  `created_by` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `revoked_at` datetime DEFAULT NULL,
  `last_used_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_share_token` (`token_hash`),
  KEY `idx_share_expires` (`expires_at`),
  KEY `idx_share_creator` (`created_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- login_attempts (Login-Bremse: fehlgeschlagene Anmeldeversuche)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `login_attempts` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `ip` varchar(45) NOT NULL,
  `username` varchar(100) NOT NULL DEFAULT '',
  `attempted_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ip_time` (`ip`,`attempted_at`),
  KEY `idx_user_time` (`username`,`attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- dna_tests (DNA-Tests/Kits; optional einer Person zugeordnet)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `dna_tests` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(150) NOT NULL,
  `provider` varchar(30) NOT NULL DEFAULT 'other',
  `test_type` varchar(20) NOT NULL DEFAULT 'autosomal',
  `person_id` int(10) unsigned DEFAULT NULL,
  `kit_id` varchar(100) NOT NULL DEFAULT '',
  `test_date` date DEFAULT NULL,
  `result_url` varchar(500) NOT NULL DEFAULT '',
  `notes` text DEFAULT NULL,
  `created_by` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_dna_tests_person` (`person_id`),
  KEY `idx_dna_tests_provider` (`provider`),
  CONSTRAINT `fk_dna_tests_person` FOREIGN KEY (`person_id`) REFERENCES `people` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- dna_matches (genetische Matches je DNA-Test, optional Person im Baum)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `dna_matches` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `test_id` int(10) unsigned NOT NULL,
  `name` varchar(150) NOT NULL,
  `person_id` int(10) unsigned DEFAULT NULL,
  `shared_cm` decimal(10,2) DEFAULT NULL,
  `longest_cm` decimal(10,2) DEFAULT NULL,
  `segments` int(10) unsigned DEFAULT NULL,
  `relationship` varchar(100) NOT NULL DEFAULT '',
  `match_url` varchar(500) NOT NULL DEFAULT '',
  `notes` text DEFAULT NULL,
  `shared_with` text DEFAULT NULL,
  `leeds_group` tinyint(3) unsigned DEFAULT NULL,
  `leeds_manual` tinyint(1) NOT NULL DEFAULT 0,
  `created_by` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_dna_matches_test` (`test_id`),
  KEY `idx_dna_matches_person` (`person_id`),
  KEY `idx_dna_matches_cm` (`shared_cm`),
  CONSTRAINT `fk_dna_matches_test` FOREIGN KEY (`test_id`) REFERENCES `dna_tests` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_dna_matches_person` FOREIGN KEY (`person_id`) REFERENCES `people` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------
-- Archivtabellen (Housekeeping: alte login_attempts/import_jobs/changes)
-- ------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `login_attempts_archive` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `ip` varchar(45) NOT NULL,
  `username` varchar(100) NOT NULL DEFAULT '',
  `attempted_at` datetime NOT NULL,
  `archived_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_la_archive_attempted` (`attempted_at`),
  KEY `idx_la_archive_archived` (`archived_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `changes_archive` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `object_type` varchar(50) NOT NULL,
  `object_id` int(10) unsigned NOT NULL,
  `label` varchar(255) NOT NULL DEFAULT '',
  `changed_by` varchar(100) NOT NULL DEFAULT 'System',
  `changed_at` datetime NOT NULL,
  `archived_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_changes_archive_changed` (`changed_at`),
  KEY `idx_changes_archive_archived` (`archived_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `import_jobs_archive` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `filename` varchar(255) NOT NULL,
  `path` varchar(500) NOT NULL,
  `replace_flag` tinyint(1) NOT NULL DEFAULT 0,
  `wipe_flag` tinyint(1) NOT NULL DEFAULT 0,
  `status` varchar(20) NOT NULL DEFAULT 'queued',
  `phase` varchar(40) NOT NULL DEFAULT '',
  `processed` int(11) NOT NULL DEFAULT 0,
  `result` mediumtext,
  `error` text,
  `created_at` datetime NOT NULL,
  `started_at` datetime DEFAULT NULL,
  `finished_at` datetime DEFAULT NULL,
  `heartbeat_at` datetime DEFAULT NULL,
  `counts` text,
  `current_el` varchar(40) NOT NULL DEFAULT '',
  `resume_state` text,
  `archived_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_import_jobs_archive_status` (`status`),
  KEY `idx_import_jobs_archive_archived` (`archived_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
