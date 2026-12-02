-- Run this once against an existing MySQL/MariaDB DevConnect database
-- to enable student biographies and friend requests.

SET @bio_exists = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'users'
      AND COLUMN_NAME = 'bio'
);

SET @bio_migration = IF(
    @bio_exists = 0,
    'ALTER TABLE users ADD COLUMN bio TEXT NULL',
    'SELECT 1'
);

PREPARE bio_statement FROM @bio_migration;
EXECUTE bio_statement;
DEALLOCATE PREPARE bio_statement;

CREATE TABLE IF NOT EXISTS student_friendships (
    user_one_id INT UNSIGNED NOT NULL,
    user_two_id INT UNSIGNED NOT NULL,
    requested_by INT UNSIGNED NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_one_id, user_two_id),
    KEY idx_student_friendships_user_two (user_two_id),
    KEY idx_student_friendships_requested_status (requested_by, status),
    CONSTRAINT fk_student_friendships_user_one FOREIGN KEY (user_one_id) REFERENCES users (id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_student_friendships_user_two FOREIGN KEY (user_two_id) REFERENCES users (id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_student_friendships_requested_by FOREIGN KEY (requested_by) REFERENCES users (id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hidden_student_friends (
    owner_user_id INT UNSIGNED NOT NULL,
    hidden_user_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (owner_user_id, hidden_user_id),
    CONSTRAINT fk_hidden_student_friends_owner FOREIGN KEY (owner_user_id) REFERENCES users (id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_hidden_student_friends_hidden FOREIGN KEY (hidden_user_id) REFERENCES users (id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
