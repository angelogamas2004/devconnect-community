-- Run this once against an existing MySQL/MariaDB DevConnect database
-- to add private TF-student profile photo metadata.

SET @profile_photo_path_exists = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'users'
      AND COLUMN_NAME = 'profile_photo_path'
);

SET @profile_photo_path_migration = IF(
    @profile_photo_path_exists = 0,
    'ALTER TABLE users ADD COLUMN profile_photo_path VARCHAR(255) NULL',
    'SELECT 1'
);

PREPARE profile_photo_path_statement FROM @profile_photo_path_migration;
EXECUTE profile_photo_path_statement;
DEALLOCATE PREPARE profile_photo_path_statement;

SET @profile_photo_mime_exists = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'users'
      AND COLUMN_NAME = 'profile_photo_mime'
);

SET @profile_photo_mime_migration = IF(
    @profile_photo_mime_exists = 0,
    'ALTER TABLE users ADD COLUMN profile_photo_mime VARCHAR(40) NULL',
    'SELECT 1'
);

PREPARE profile_photo_mime_statement FROM @profile_photo_mime_migration;
EXECUTE profile_photo_mime_statement;
DEALLOCATE PREPARE profile_photo_mime_statement;
