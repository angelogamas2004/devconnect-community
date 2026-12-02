-- Run this against an existing DevConnect database to enable TF-student approval.
-- Existing TF-student accounts require a one-time admin review.
-- New TF-student registrations are pending. Safe to run more than once.

SET @approval_status_exists = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'users'
      AND COLUMN_NAME = 'approval_status'
);

SET @approval_status_migration = IF(
    @approval_status_exists = 0,
    'ALTER TABLE users ADD COLUMN approval_status VARCHAR(20) NOT NULL DEFAULT ''pending''',
    'SELECT 1'
);

PREPARE approval_status_statement FROM @approval_status_migration;
EXECUTE approval_status_statement;
DEALLOCATE PREPARE approval_status_statement;

CREATE TABLE IF NOT EXISTS devconnect_migrations (
    migration_key VARCHAR(100) NOT NULL,
    applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (migration_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

START TRANSACTION;

INSERT IGNORE INTO devconnect_migrations (migration_key)
VALUES ('tf_student_approval_initial_review');

SET @run_tf_student_review = ROW_COUNT();
SET @tf_student_review_migration = IF(
    @run_tf_student_review = 1,
    'UPDATE users SET approval_status = ''pending'' WHERE role = ''tf_student'' AND approval_status = ''approved''',
    'SELECT 1'
);

PREPARE tf_student_review_statement FROM @tf_student_review_migration;
EXECUTE tf_student_review_statement;
DEALLOCATE PREPARE tf_student_review_statement;

COMMIT;
