-- Run once against an existing MySQL/MariaDB DevConnect database.

SET @cover_photo_path_exists = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'users'
      AND COLUMN_NAME = 'cover_photo_path'
);
SET @cover_photo_path_migration = IF(
    @cover_photo_path_exists = 0,
    'ALTER TABLE users ADD COLUMN cover_photo_path VARCHAR(255) NULL',
    'SELECT 1'
);
PREPARE cover_photo_path_statement FROM @cover_photo_path_migration;
EXECUTE cover_photo_path_statement;
DEALLOCATE PREPARE cover_photo_path_statement;

SET @cover_photo_mime_exists = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'users'
      AND COLUMN_NAME = 'cover_photo_mime'
);
SET @cover_photo_mime_migration = IF(
    @cover_photo_mime_exists = 0,
    'ALTER TABLE users ADD COLUMN cover_photo_mime VARCHAR(40) NULL',
    'SELECT 1'
);
PREPARE cover_photo_mime_statement FROM @cover_photo_mime_migration;
EXECUTE cover_photo_mime_statement;
DEALLOCATE PREPARE cover_photo_mime_statement;
