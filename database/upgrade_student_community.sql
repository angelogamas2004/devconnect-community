-- Run this once against an existing DevConnect database.

SET @read_at_exists = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'messages'
      AND COLUMN_NAME = 'read_at'
);

SET @read_at_migration = IF(
    @read_at_exists = 0,
    'ALTER TABLE messages ADD COLUMN read_at DATETIME NULL',
    'SELECT 1'  
);

PREPARE read_at_statement FROM @read_at_migration;
EXECUTE read_at_statement;
DEALLOCATE PREPARE read_at_statement;

CREATE TABLE IF NOT EXISTS talent_posts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    title VARCHAR(160) NOT NULL,
    description TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_talent_posts_created (created_at),
    KEY idx_talent_posts_user_created (user_id, created_at),
    CONSTRAINT fk_talent_posts_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
