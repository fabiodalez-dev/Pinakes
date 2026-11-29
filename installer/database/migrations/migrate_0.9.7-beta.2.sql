-- Pinakes 0.9.7-beta.2: store exception years for imported recurring closures.
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'calendario_chiusure' AND COLUMN_NAME = 'eccezioni_annuali');
SET @sql = IF(@col_exists = 0, 'ALTER TABLE calendario_chiusure ADD COLUMN eccezioni_annuali text COLLATE utf8mb4_unicode_ci AFTER ricorrente_annuale', 'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
