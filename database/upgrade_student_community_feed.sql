-- Run once against an existing DevConnect MySQL/MariaDB database.

CREATE TABLE IF NOT EXISTS community_profiles (
    user_id INT UNSIGNED NOT NULL,
    anonymous_name VARCHAR(40) NOT NULL DEFAULT 'Anonymous Student',
    anonymous_enabled TINYINT(1) NOT NULL DEFAULT 1,
    anonymous_avatar_path VARCHAR(80) NULL,
    anonymous_avatar_mime VARCHAR(40) NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id),
    CONSTRAINT fk_community_profiles_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_posts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    content TEXT NOT NULL,
    is_anonymous TINYINT(1) NOT NULL DEFAULT 0,
    display_name_snapshot VARCHAR(255) NOT NULL,
    image_path VARCHAR(80) NULL,
    image_mime VARCHAR(40) NULL,
    video_path VARCHAR(80) NULL,
    video_mime VARCHAR(40) NULL,
    visibility VARCHAR(12) NOT NULL DEFAULT 'public',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    is_removed TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_community_posts_created (is_removed, created_at, id),
    KEY idx_community_posts_user (user_id, created_at),
    CONSTRAINT fk_community_posts_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_user_relations (
    owner_user_id INT UNSIGNED NOT NULL,
    target_user_id INT UNSIGNED NOT NULL,
    relation_type VARCHAR(8) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (owner_user_id, target_user_id),
    CONSTRAINT fk_community_relations_owner
        FOREIGN KEY (owner_user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_community_relations_target
        FOREIGN KEY (target_user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_comments (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    post_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    parent_comment_id INT UNSIGNED NULL,
    content TEXT NOT NULL,
    is_anonymous TINYINT(1) NOT NULL DEFAULT 0,
    display_name_snapshot VARCHAR(255) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    is_removed TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY idx_community_comments_post_created (post_id, created_at),
    KEY idx_community_comments_parent (parent_comment_id, created_at),
    CONSTRAINT fk_community_comments_post
        FOREIGN KEY (post_id) REFERENCES community_posts (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_community_comments_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_community_comments_parent
        FOREIGN KEY (parent_comment_id) REFERENCES community_comments (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_post_reactions (
    post_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    reaction_type VARCHAR(16) NOT NULL DEFAULT 'like',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (post_id, user_id),
    CONSTRAINT fk_community_post_reactions_post
        FOREIGN KEY (post_id) REFERENCES community_posts (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_community_post_reactions_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_comment_reactions (
    comment_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    reaction_type VARCHAR(16) NOT NULL DEFAULT 'like',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (comment_id, user_id),
    CONSTRAINT fk_community_comment_reactions_comment
        FOREIGN KEY (comment_id) REFERENCES community_comments (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_community_comment_reactions_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_reports (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    post_id INT UNSIGNED NULL,
    comment_id INT UNSIGNED NULL,
    reporter_id INT UNSIGNED NOT NULL,
    reason VARCHAR(500) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'open',
    identity_authorized_by INT UNSIGNED NULL,
    identity_authorized_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_community_reports_status_created (status, created_at),
    CONSTRAINT fk_community_reports_post
        FOREIGN KEY (post_id) REFERENCES community_posts (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_community_reports_comment
        FOREIGN KEY (comment_id) REFERENCES community_comments (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_community_reports_reporter
        FOREIGN KEY (reporter_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_community_reports_authorizer
        FOREIGN KEY (identity_authorized_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_suspensions (
    user_id INT UNSIGNED NOT NULL,
    previous_approval_status VARCHAR(20) NOT NULL,
    reason VARCHAR(500) NOT NULL,
    suspended_by INT UNSIGNED NOT NULL,
    suspended_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id),
    CONSTRAINT fk_community_suspensions_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_community_suspensions_admin
        FOREIGN KEY (suspended_by) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @anonymous_avatar_path_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'community_profiles'
      AND COLUMN_NAME = 'anonymous_avatar_path'
);
SET @anonymous_avatar_path_migration = IF(
    @anonymous_avatar_path_exists = 0,
    'ALTER TABLE community_profiles ADD COLUMN anonymous_avatar_path VARCHAR(80) NULL',
    'SELECT 1'
);
PREPARE anonymous_avatar_path_statement FROM @anonymous_avatar_path_migration;
EXECUTE anonymous_avatar_path_statement;
DEALLOCATE PREPARE anonymous_avatar_path_statement;

SET @anonymous_avatar_mime_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'community_profiles'
      AND COLUMN_NAME = 'anonymous_avatar_mime'
);
SET @anonymous_avatar_mime_migration = IF(
    @anonymous_avatar_mime_exists = 0,
    'ALTER TABLE community_profiles ADD COLUMN anonymous_avatar_mime VARCHAR(40) NULL',
    'SELECT 1'
);
PREPARE anonymous_avatar_mime_statement FROM @anonymous_avatar_mime_migration;
EXECUTE anonymous_avatar_mime_statement;
DEALLOCATE PREPARE anonymous_avatar_mime_statement;

SET @community_video_path_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'community_posts'
      AND COLUMN_NAME = 'video_path'
);
SET @community_video_path_migration = IF(
    @community_video_path_exists = 0,
    'ALTER TABLE community_posts ADD COLUMN video_path VARCHAR(80) NULL',
    'SELECT 1'
);
PREPARE community_video_path_statement FROM @community_video_path_migration;
EXECUTE community_video_path_statement;
DEALLOCATE PREPARE community_video_path_statement;

SET @community_video_mime_exists = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'community_posts'
      AND COLUMN_NAME = 'video_mime'
);
SET @community_video_mime_migration = IF(
    @community_video_mime_exists = 0,
    'ALTER TABLE community_posts ADD COLUMN video_mime VARCHAR(40) NULL',
    'SELECT 1'
);
PREPARE community_video_mime_statement FROM @community_video_mime_migration;
EXECUTE community_video_mime_statement;
DEALLOCATE PREPARE community_video_mime_statement;
