-- Run this once against an existing DevConnect MySQL/MariaDB database.
-- Adds persistent TF-student posting warnings and supports the three-warning lock.

CREATE TABLE IF NOT EXISTS tf_student_moderation (
    user_id INT UNSIGNED NOT NULL,
    warning_count INT UNSIGNED NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id),
    KEY idx_tf_student_moderation_warnings (warning_count),
    CONSTRAINT fk_tf_student_moderation_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
