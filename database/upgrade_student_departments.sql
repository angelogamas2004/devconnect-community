-- Run this once against an existing MySQL/MariaDB DevConnect database
-- to store the college or department selected during registration.

SET @college_department_exists = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'users'
      AND COLUMN_NAME = 'college_department'
);

SET @college_department_migration = IF(
    @college_department_exists = 0,
    'ALTER TABLE users ADD COLUMN college_department VARCHAR(120) NULL',
    'SELECT 1'
);

PREPARE college_department_statement FROM @college_department_migration;
EXECUTE college_department_statement;
DEALLOCATE PREPARE college_department_statement;
