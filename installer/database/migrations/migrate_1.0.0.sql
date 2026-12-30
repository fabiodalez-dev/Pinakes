-- Multi-volume sets sold with one ISBN (issue #427).
--
-- libri.isbn_set holds the ISBN/EAN of the whole set and is shared by its
-- volumes, so it is NOT unique. isbn10, isbn13 and ean keep their UNIQUE keys
-- and still name one record each. The column starts NULL: a library without
-- such sets sees no difference, and search_index needs no rebuild.
--
-- Idempotent: every statement is guarded by INFORMATION_SCHEMA.

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'libri' AND COLUMN_NAME = 'isbn_set');
SET @sql = IF(@col_exists = 0, 'ALTER TABLE `libri` ADD COLUMN `isbn_set` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT ''ISBN/EAN of the whole set, shared by its volumes (not unique)'' AFTER `ean`', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'libri' AND INDEX_NAME = 'idx_libri_isbn_set');
SET @sql = IF(@idx_exists = 0, 'ALTER TABLE `libri` ADD KEY `idx_libri_isbn_set` (`isbn_set`)', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Private reading history.
CREATE TABLE IF NOT EXISTS `curated_paths` (
  `id` int NOT NULL AUTO_INCREMENT,
  `title` varchar(160) NOT NULL,
  `introduction` text NOT NULL,
  `entries` text NOT NULL,
  `revision` int unsigned NOT NULL DEFAULT 1,
  `published` tinyint NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_paths_published` (`published`,`title`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `series_reviews` (
  `id` int NOT NULL AUTO_INCREMENT,
  `collana_id` int NOT NULL,
  `series_key` varchar(32) NOT NULL,
  `work_key` varchar(32) NOT NULL,
  `title` varchar(500) NOT NULL,
  `position_label` varchar(50) NOT NULL,
  `decision` enum('missing','other','ignore') NOT NULL,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_series_review` (`collana_id`,`series_key`,`work_key`),
  CONSTRAINT `series_review_fk` FOREIGN KEY (`collana_id`) REFERENCES `collane` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `enrichment_progress` (
  `utente_id` int NOT NULL,
  `target` varchar(24) NOT NULL,
  `libro_id` int NOT NULL,
  `result` text NOT NULL,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`utente_id`,`target`,`libro_id`),
  CONSTRAINT `enrichment_reader_fk` FOREIGN KEY (`utente_id`) REFERENCES `utenti` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `reader_items` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `utente_id` int NOT NULL,
  `kind` enum('search','list','quote') NOT NULL,
  `label` varchar(160) NOT NULL,
  `libro_id` int DEFAULT NULL,
  `value_text` text NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_reader_items` (`utente_id`,`kind`,`id`),
  CONSTRAINT `reader_items_user_fk` FOREIGN KEY (`utente_id`) REFERENCES `utenti` (`id`) ON DELETE CASCADE,
  CONSTRAINT `reader_items_book_fk` FOREIGN KEY (`libro_id`) REFERENCES `libri` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `reader_journal` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `utente_id` int NOT NULL,
  `libro_id` int NOT NULL,
  `session_no` int unsigned NOT NULL DEFAULT 1,
  `state` enum('next','reading','finished','stopped') NOT NULL,
  `unit` enum('pages','minutes','percent') NOT NULL,
  `progress` int unsigned DEFAULT NULL,
  `note` text DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `reader_book_session` (`utente_id`,`libro_id`,`session_no`),
  KEY `reader_recent` (`utente_id`,`updated_at`),
  CONSTRAINT `journal_reader_fk` FOREIGN KEY (`utente_id`) REFERENCES `utenti` (`id`) ON DELETE CASCADE,
  CONSTRAINT `journal_book_fk` FOREIGN KEY (`libro_id`) REFERENCES `libri` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Public publisher descriptions and thumbnails.
CREATE TABLE IF NOT EXISTS `publisher_profiles` (
  `editore_id` int NOT NULL,
  `public_description` text NOT NULL,
  `logo_png` mediumtext DEFAULT NULL,
  PRIMARY KEY (`editore_id`),
  CONSTRAINT `publisher_profile_fk` FOREIGN KEY (`editore_id`) REFERENCES `editori` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `media_details` (
  `libro_id` int NOT NULL,
  `profile` char(1) NOT NULL,
  `fields_json` mediumtext NOT NULL,
  PRIMARY KEY (`libro_id`),
  CONSTRAINT `media_details_book_fk` FOREIGN KEY (`libro_id`) REFERENCES `libri` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Offer Russian on upgrades without changing existing language choices or custom dictionaries.
INSERT INTO `languages` (`code`, `name`, `native_name`, `flag_emoji`, `is_default`, `is_active`, `translation_file`, `total_keys`, `translated_keys`, `completion_percentage`) VALUES
('ru_RU', 'Russian', 'Русский', '🇷🇺', 0, 0, 'locale/ru_RU.json', 9739, 9739, 100.00)
ON DUPLICATE KEY UPDATE code = code;
