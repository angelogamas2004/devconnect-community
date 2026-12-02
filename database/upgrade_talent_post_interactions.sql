-- Run this once against an existing DevConnect MySQL/MariaDB database.
-- Adds persistent reactions and comments to talent posts.

CREATE TABLE IF NOT EXISTS talent_post_reactions (
    post_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    reaction_type VARCHAR(16) NOT NULL DEFAULT 'like',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (post_id, user_id),
    KEY idx_talent_post_reactions_user (user_id),
    CONSTRAINT fk_talent_post_reactions_post
        FOREIGN KEY (post_id) REFERENCES talent_posts (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_talent_post_reactions_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @reaction_type_exists = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'talent_post_reactions'
      AND COLUMN_NAME = 'reaction_type'
);

SET @reaction_type_migration = IF(
    @reaction_type_exists = 0,
    'ALTER TABLE talent_post_reactions ADD COLUMN reaction_type VARCHAR(16) NOT NULL DEFAULT ''like'' AFTER user_id',
    'SELECT 1'
);

PREPARE reaction_type_statement FROM @reaction_type_migration;
EXECUTE reaction_type_statement;
DEALLOCATE PREPARE reaction_type_statement;

CREATE TABLE IF NOT EXISTS talent_post_comments (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    post_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    parent_comment_id INT UNSIGNED NULL,
    body VARCHAR(2000) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_talent_post_comments_post_created (post_id, created_at),
    KEY idx_talent_post_comments_parent_created (parent_comment_id, created_at),
    KEY idx_talent_post_comments_user (user_id),
    CONSTRAINT fk_talent_post_comments_post
        FOREIGN KEY (post_id) REFERENCES talent_posts (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_talent_post_comments_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_talent_post_comments_parent
        FOREIGN KEY (parent_comment_id) REFERENCES talent_post_comments (id)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @parent_comment_id_exists = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'talent_post_comments'
      AND COLUMN_NAME = 'parent_comment_id'
);

SET @parent_comment_id_migration = IF(
    @parent_comment_id_exists = 0,
    'ALTER TABLE talent_post_comments ADD COLUMN parent_comment_id INT UNSIGNED NULL AFTER user_id',
    'SELECT 1'
);

PREPARE parent_comment_id_statement FROM @parent_comment_id_migration;
EXECUTE parent_comment_id_statement;
DEALLOCATE PREPARE parent_comment_id_statement;

SET @parent_comment_index_exists = (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'talent_post_comments'
      AND INDEX_NAME = 'idx_talent_post_comments_parent_created'
);

SET @parent_comment_index_migration = IF(
    @parent_comment_index_exists = 0,
    'ALTER TABLE talent_post_comments ADD KEY idx_talent_post_comments_parent_created (parent_comment_id, created_at)',
    'SELECT 1'
);

PREPARE parent_comment_index_statement FROM @parent_comment_index_migration;
EXECUTE parent_comment_index_statement;
DEALLOCATE PREPARE parent_comment_index_statement;

SET @parent_comment_fk_exists = (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE()
      AND TABLE_NAME = 'talent_post_comments'
      AND CONSTRAINT_NAME = 'fk_talent_post_comments_parent'
      AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);

SET @parent_comment_fk_migration = IF(
    @parent_comment_fk_exists = 0,
    'ALTER TABLE talent_post_comments ADD CONSTRAINT fk_talent_post_comments_parent FOREIGN KEY (parent_comment_id) REFERENCES talent_post_comments (id) ON UPDATE CASCADE ON DELETE CASCADE',
    'SELECT 1'
);

PREPARE parent_comment_fk_statement FROM @parent_comment_fk_migration;
EXECUTE parent_comment_fk_statement;
DEALLOCATE PREPARE parent_comment_fk_statement;
