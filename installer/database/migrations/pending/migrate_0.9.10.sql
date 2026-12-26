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
