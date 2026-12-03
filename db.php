<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/private-storage.php';

if (private_storage_is_database() && !in_array('dbfs', stream_get_wrappers(), true)) {
    if (!stream_wrapper_register('dbfs', DatabasePrivateStorageStream::class)) {
        throw new RuntimeException('Unable to register persistent private storage.');
    }
}

function get_db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $privateDatabaseConfig = [];
    $privateDatabaseConfigPath = private_storage_is_database()
        ? null
        : APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'database.php';
    if ($privateDatabaseConfigPath !== null && is_file($privateDatabaseConfigPath)) {
        $loadedConfig = require $privateDatabaseConfigPath;
        if (!is_array($loadedConfig)) {
            throw new RuntimeException('Private database configuration must return an array.');
        }
        $privateDatabaseConfig = $loadedConfig;
    }

    $dsn = $privateDatabaseConfig['dsn'] ?? app_env('DEVCONNECT_DB_DSN', app_env('DB_DSN', DB_DSN));
    $mysqlHost = $privateDatabaseConfig['host'] ?? app_env('DEVCONNECT_DB_HOST', app_env('DB_HOST', DB_HOST));
    $mysqlPort = $privateDatabaseConfig['port'] ?? app_env('DEVCONNECT_DB_PORT', app_env('DB_PORT', DB_PORT));
    $mysqlDatabase = $privateDatabaseConfig['name'] ?? app_env('DEVCONNECT_DB_NAME', app_env('DB_NAME', DB_NAME));
    $username = $privateDatabaseConfig['user'] ?? app_env('DEVCONNECT_DB_USER', app_env('DB_USER', DB_USER));
    $password = $privateDatabaseConfig['pass'] ?? app_env('DEVCONNECT_DB_PASS', app_env('DB_PASS', DB_PASS !== '' ? DB_PASS : null));

    foreach (['dsn' => $dsn, 'host' => $mysqlHost, 'port' => $mysqlPort, 'name' => $mysqlDatabase, 'user' => $username, 'pass' => $password] as $key => $value) {
        if ($value !== null && !is_string($value)) {
            throw new RuntimeException('Private database configuration values must be strings.');
        }
    }

    if ($dsn === null && ($mysqlHost !== null || $mysqlDatabase !== null)) {
        if ($mysqlHost === null || $mysqlDatabase === null) {
            throw new RuntimeException('MySQL host/database configuration is incomplete. Set DB_HOST and DB_NAME (or their DEVCONNECT_DB_* equivalents).');
        }
        if ($username === null || $username === '' || $password === null || $password === '') {
            throw new RuntimeException('MySQL credentials are incomplete. Configure user/pass in the private database.php file or set DB_USER and DB_PASS (or DEVCONNECT_DB_USER and DEVCONNECT_DB_PASS).');
        }

        $dsn = 'mysql:host=' . $mysqlHost
            . ($mysqlPort !== null && $mysqlPort !== '' ? ';port=' . $mysqlPort : '')
            . ';dbname=' . $mysqlDatabase
            . ';charset=utf8mb4';
    }

    if ($dsn !== null && strncasecmp($dsn, 'mysql:', 6) === 0) {
        if ($username === null || $username === '' || $password === null || $password === '') {
            throw new RuntimeException('MySQL credentials are incomplete. Configure user/pass in the private database.php file or set DB_USER and DB_PASS (or DEVCONNECT_DB_USER and DEVCONNECT_DB_PASS).');
        }
    }

    if ($dsn === null && private_storage_is_database()) {
        throw new RuntimeException('MySQL database settings are required when APP_PRIVATE_STORAGE=mysql. Configure DEVCONNECT_DB_DSN or DEVCONNECT_DB_HOST, DEVCONNECT_DB_NAME, DEVCONNECT_DB_USER, and DEVCONNECT_DB_PASS.');
    }

    if ($dsn === null) {
        $privateDirectory = APP_PRIVATE_ROOT;
        if (!is_dir($privateDirectory) && !mkdir($privateDirectory, 0700, true) && !is_dir($privateDirectory)) {
            throw new RuntimeException('Unable to create the private application data directory.');
        }

        $databasePath = $privateDirectory . DIRECTORY_SEPARATOR . 'devconnect.db';
        $legacyDatabasePath = APP_ROOT . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'devconnect.db';
        if (!is_file($databasePath) && is_file($legacyDatabasePath)) {
            $legacyDatabase = new PDO('sqlite:' . $legacyDatabasePath, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            $legacyDatabase->exec('VACUUM INTO ' . $legacyDatabase->quote($databasePath));
            unset($legacyDatabase);
        }

        if (is_file($legacyDatabasePath)) {
            if (!is_file($databasePath)) {
                throw new RuntimeException('The legacy database could not be migrated safely.');
            }

            $backupPath = $privateDirectory . DIRECTORY_SEPARATOR . 'devconnect-legacy-' . bin2hex(random_bytes(8)) . '.db';
            foreach (['', '-wal', '-shm'] as $suffix) {
                $sourcePath = $legacyDatabasePath . $suffix;
                if (is_file($sourcePath) && !rename($sourcePath, $backupPath . $suffix)) {
                    throw new RuntimeException('Unable to move legacy database files out of the public directory.');
                }
            }
        }

        $dsn = 'sqlite:' . $databasePath;
    }

    try {
        $pdoOptions = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 10,
        ];
        if (strncasecmp($dsn, 'mysql:', 6) === 0) {
            $sslCa = app_env('DEVCONNECT_DB_SSL_CA', app_env('DB_SSL_CA'));
            if (private_storage_is_database() && $sslCa === null) {
                throw new RuntimeException('DEVCONNECT_DB_SSL_CA must point to a trusted CA bundle for persistent MySQL storage.');
            }
            if ($sslCa !== null) {
                if (!is_file($sslCa)) {
                    throw new RuntimeException('DEVCONNECT_DB_SSL_CA does not point to a readable CA bundle.');
                }
                $pdoOptions[PDO::MYSQL_ATTR_SSL_CA] = $sslCa;
                $pdoOptions[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
            }
        }

        $pdo = new PDO(
            $dsn,
            $username,
            $password,
            $pdoOptions
        );
        if (strncasecmp($dsn, 'sqlite:', 7) === 0) {
            $pdo->exec('PRAGMA foreign_keys = ON');
        }
    } catch (PDOException $exception) {
        error_log('DevConnect database connection failed: ' . $exception->getMessage());
        throw new RuntimeException('Unable to connect to the database. Check the hosting database settings and confirm the PDO driver is enabled.', 0, $exception);
    }

    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        initialize_database_schema($pdo);
    }

    return $pdo;
}

function initialize_database_schema(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            role TEXT NOT NULL DEFAULT 'student',
            first_name TEXT NOT NULL,
            last_name TEXT NOT NULL,
            email TEXT NOT NULL UNIQUE,
            password_hash TEXT NOT NULL,
            email_verified INTEGER NOT NULL DEFAULT 0,
            approval_status TEXT NOT NULL DEFAULT 'pending',
            college_department TEXT,
            bio TEXT,
            verification_token TEXT,
            reset_token TEXT,
            reset_expires TEXT,
            profile_photo_path TEXT,
            profile_photo_mime TEXT,
            cover_photo_path TEXT,
            cover_photo_mime TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_login TEXT
        )"
    );

    $userColumns = $pdo->query('PRAGMA table_info(users)')->fetchAll(PDO::FETCH_ASSOC);
    $hasApprovalStatus = false;
    $hasCollegeDepartment = false;
    $hasBio = false;
    $hasProfilePhotoPath = false;
    $hasProfilePhotoMime = false;
    $hasCoverPhotoPath = false;
    $hasCoverPhotoMime = false;
    foreach ($userColumns as $column) {
        if (($column['name'] ?? '') === 'approval_status') {
            $hasApprovalStatus = true;
        } elseif (($column['name'] ?? '') === 'college_department') {
            $hasCollegeDepartment = true;
        } elseif (($column['name'] ?? '') === 'bio') {
            $hasBio = true;
        } elseif (($column['name'] ?? '') === 'profile_photo_path') {
            $hasProfilePhotoPath = true;
        } elseif (($column['name'] ?? '') === 'profile_photo_mime') {
            $hasProfilePhotoMime = true;
        } elseif (($column['name'] ?? '') === 'cover_photo_path') {
            $hasCoverPhotoPath = true;
        } elseif (($column['name'] ?? '') === 'cover_photo_mime') {
            $hasCoverPhotoMime = true;
        }
    }
    if (!$hasApprovalStatus) {
        $pdo->exec("ALTER TABLE users ADD COLUMN approval_status TEXT NOT NULL DEFAULT 'pending'");
    }
    if (!$hasCollegeDepartment) {
        $pdo->exec('ALTER TABLE users ADD COLUMN college_department TEXT');
    }
    if (!$hasBio) {
        $pdo->exec('ALTER TABLE users ADD COLUMN bio TEXT');
    }
    if (!$hasProfilePhotoPath) {
        $pdo->exec('ALTER TABLE users ADD COLUMN profile_photo_path TEXT');
    }
    if (!$hasProfilePhotoMime) {
        $pdo->exec('ALTER TABLE users ADD COLUMN profile_photo_mime TEXT');
    }
    if (!$hasCoverPhotoPath) {
        $pdo->exec('ALTER TABLE users ADD COLUMN cover_photo_path TEXT');
    }
    if (!$hasCoverPhotoMime) {
        $pdo->exec('ALTER TABLE users ADD COLUMN cover_photo_mime TEXT');
    }

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS student_friendships (
            user_one_id INTEGER NOT NULL,
            user_two_id INTEGER NOT NULL,
            requested_by INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (user_one_id, user_two_id),
            FOREIGN KEY (user_one_id) REFERENCES users (id) ON UPDATE CASCADE ON DELETE CASCADE,
            FOREIGN KEY (user_two_id) REFERENCES users (id) ON UPDATE CASCADE ON DELETE CASCADE,
            FOREIGN KEY (requested_by) REFERENCES users (id) ON UPDATE CASCADE ON DELETE CASCADE
        )"
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_student_friendships_user_two ON student_friendships (user_two_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_student_friendships_requested_status ON student_friendships (requested_by, status)');
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS hidden_student_friends (
            owner_user_id INTEGER NOT NULL,
            hidden_user_id INTEGER NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (owner_user_id, hidden_user_id),
            FOREIGN KEY (owner_user_id) REFERENCES users (id) ON UPDATE CASCADE ON DELETE CASCADE,
            FOREIGN KEY (hidden_user_id) REFERENCES users (id) ON UPDATE CASCADE ON DELETE CASCADE
        )"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS devconnect_migrations (
            migration_key TEXT PRIMARY KEY,
            applied_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )"
    );
    $initialReview = $pdo->prepare(
        "INSERT OR IGNORE INTO devconnect_migrations (migration_key) VALUES ('tf_student_approval_initial_review')"
    );
    $initialReview->execute();
    if ($initialReview->rowCount() === 1) {
        $pdo->exec("UPDATE users SET approval_status = 'pending' WHERE role = 'tf_student' AND approval_status = 'approved'");
    }

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS conversations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            admin_id INTEGER NOT NULL,
            title TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS messages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            conversation_id INTEGER NOT NULL,
            sender_id INTEGER NOT NULL,
            body TEXT NOT NULL,
            attachment_name TEXT,
            attachment_path TEXT,
            read_at TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )"
    );

    $messageColumns = $pdo->query('PRAGMA table_info(messages)')->fetchAll(PDO::FETCH_ASSOC);
    $hasReadAt = false;
    foreach ($messageColumns as $column) {
        if (($column['name'] ?? '') === 'read_at') {
            $hasReadAt = true;
            break;
        }
    }
    if (!$hasReadAt) {
        $pdo->exec('ALTER TABLE messages ADD COLUMN read_at TEXT');
    }

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS requests (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            title TEXT NOT NULL,
            description TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'submitted',
            priority TEXT NOT NULL DEFAULT 'normal',
            admin_note TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS notifications (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            message TEXT NOT NULL,
            is_read INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS audit_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER,
            action TEXT NOT NULL,
            details TEXT,
            ip_address TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS talent_posts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            title TEXT NOT NULL,
            description TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS talent_post_reactions (
            post_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            reaction_type TEXT NOT NULL DEFAULT 'like',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (post_id, user_id),
            FOREIGN KEY (post_id) REFERENCES talent_posts (id) ON UPDATE CASCADE ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users (id) ON UPDATE CASCADE ON DELETE CASCADE
        )"
    );
    $reactionColumns = $pdo->query('PRAGMA table_info(talent_post_reactions)')->fetchAll(PDO::FETCH_ASSOC);
    $hasReactionType = false;
    foreach ($reactionColumns as $column) {
        if (($column['name'] ?? '') === 'reaction_type') {
            $hasReactionType = true;
            break;
        }
    }
    if (!$hasReactionType) {
        $pdo->exec("ALTER TABLE talent_post_reactions ADD COLUMN reaction_type TEXT NOT NULL DEFAULT 'like'");
    }
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_talent_post_reactions_user ON talent_post_reactions (user_id)');

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS talent_post_comments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            post_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            parent_comment_id INTEGER,
            body TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (post_id) REFERENCES talent_posts (id) ON UPDATE CASCADE ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users (id) ON UPDATE CASCADE ON DELETE CASCADE,
            FOREIGN KEY (parent_comment_id) REFERENCES talent_post_comments (id) ON UPDATE CASCADE ON DELETE CASCADE
        )"
    );
    $commentColumns = $pdo->query('PRAGMA table_info(talent_post_comments)')->fetchAll(PDO::FETCH_ASSOC);
    $hasParentCommentId = false;
    foreach ($commentColumns as $column) {
        if (($column['name'] ?? '') === 'parent_comment_id') {
            $hasParentCommentId = true;
            break;
        }
    }
    if (!$hasParentCommentId) {
        $pdo->exec('ALTER TABLE talent_post_comments ADD COLUMN parent_comment_id INTEGER REFERENCES talent_post_comments (id) ON UPDATE CASCADE ON DELETE CASCADE');
    }
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_talent_post_comments_post_created ON talent_post_comments (post_id, created_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_talent_post_comments_parent_created ON talent_post_comments (parent_comment_id, created_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_talent_post_comments_user ON talent_post_comments (user_id)');

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS community_profiles (
            user_id INTEGER PRIMARY KEY,
            anonymous_name TEXT NOT NULL DEFAULT 'Anonymous Student',
            anonymous_enabled INTEGER NOT NULL DEFAULT 1,
            anonymous_avatar_path TEXT,
            anonymous_avatar_mime TEXT,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users (id) ON UPDATE CASCADE ON DELETE CASCADE
        )"
    );
    $communityProfileColumns = $pdo->query('PRAGMA table_info(community_profiles)')->fetchAll(PDO::FETCH_ASSOC);
    $communityProfileColumnNames = [];
    foreach ($communityProfileColumns as $column) {
        if (isset($column['name'])) {
            $communityProfileColumnNames[] = $column['name'];
        }
    }
    if (!in_array('anonymous_enabled', $communityProfileColumnNames, true)) {
        $pdo->exec('ALTER TABLE community_profiles ADD COLUMN anonymous_enabled INTEGER NOT NULL DEFAULT 1');
    }
    if (!in_array('anonymous_avatar_path', $communityProfileColumnNames, true)) {
        $pdo->exec('ALTER TABLE community_profiles ADD COLUMN anonymous_avatar_path TEXT');
    }
    if (!in_array('anonymous_avatar_mime', $communityProfileColumnNames, true)) {
        $pdo->exec('ALTER TABLE community_profiles ADD COLUMN anonymous_avatar_mime TEXT');
    }
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS community_posts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            content TEXT NOT NULL,
            is_anonymous INTEGER NOT NULL DEFAULT 0,
            display_name_snapshot TEXT NOT NULL,
            image_path TEXT,
            image_mime TEXT,
            video_path TEXT,
            video_mime TEXT,
            visibility TEXT NOT NULL DEFAULT 'public',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            is_removed INTEGER NOT NULL DEFAULT 0,
            FOREIGN KEY (user_id) REFERENCES users (id) ON UPDATE CASCADE ON DELETE CASCADE
        )"
    );
    $communityPostColumns = $pdo->query('PRAGMA table_info(community_posts)')->fetchAll(PDO::FETCH_ASSOC);
    $communityPostColumnNames = [];
    foreach ($communityPostColumns as $column) {
        if (isset($column['name'])) {
            $communityPostColumnNames[] = $column['name'];
        }
    }
    foreach ([
        'image_path' => 'TEXT',
        'image_mime' => 'TEXT',
        'video_path' => 'TEXT',
        'video_mime' => 'TEXT',
        'visibility' => "TEXT NOT NULL DEFAULT 'public'",
    ] as $columnName => $columnDefinition) {
        if (!in_array($columnName, $communityPostColumnNames, true)) {
            $pdo->exec('ALTER TABLE community_posts ADD COLUMN ' . $columnName . ' ' . $columnDefinition);
        }
    }
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_community_posts_created ON community_posts (is_removed, created_at, id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_community_posts_user ON community_posts (user_id, created_at)');
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS community_user_relations (
            owner_user_id INTEGER NOT NULL,
            target_user_id INTEGER NOT NULL,
            relation_type TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (owner_user_id, target_user_id),
            CHECK (relation_type IN ('mute', 'block')),
            FOREIGN KEY (owner_user_id) REFERENCES users (id) ON UPDATE CASCADE ON DELETE CASCADE,
            FOREIGN KEY (target_user_id) REFERENCES users (id) ON UPDATE CASCADE ON DELETE CASCADE
        )"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS community_comments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            post_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            parent_comment_id INTEGER,
            content TEXT NOT NULL,
            is_anonymous INTEGER NOT NULL DEFAULT 0,
            display_name_snapshot TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            is_removed INTEGER NOT NULL DEFAULT 0,
            FOREIGN KEY (post_id) REFERENCES community_posts (id) ON UPDATE CASCADE ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users (id) ON UPDATE CASCADE ON DELETE CASCADE,
            FOREIGN KEY (parent_comment_id) REFERENCES community_comments (id) ON UPDATE CASCADE ON DELETE CASCADE
        )"
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_community_comments_post_created ON community_comments (post_id, created_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_community_comments_parent ON community_comments (parent_comment_id, created_at)');
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS community_post_reactions (
            post_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            reaction_type TEXT NOT NULL DEFAULT 'like',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (post_id, user_id),
            FOREIGN KEY (post_id) REFERENCES community_posts (id) ON UPDATE CASCADE ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users (id) ON UPDATE CASCADE ON DELETE CASCADE
        )"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS community_comment_reactions (
            comment_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            reaction_type TEXT NOT NULL DEFAULT 'like',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (comment_id, user_id),
            FOREIGN KEY (comment_id) REFERENCES community_comments (id) ON UPDATE CASCADE ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users (id) ON UPDATE CASCADE ON DELETE CASCADE
        )"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS community_reports (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            post_id INTEGER,
            comment_id INTEGER,
            reporter_id INTEGER NOT NULL,
            reason TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'open',
            identity_authorized_by INTEGER,
            identity_authorized_at TEXT,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (post_id) REFERENCES community_posts (id) ON UPDATE CASCADE ON DELETE CASCADE,
            FOREIGN KEY (comment_id) REFERENCES community_comments (id) ON UPDATE CASCADE ON DELETE CASCADE,
            FOREIGN KEY (reporter_id) REFERENCES users (id) ON UPDATE CASCADE ON DELETE CASCADE,
            FOREIGN KEY (identity_authorized_by) REFERENCES users (id) ON UPDATE CASCADE ON DELETE SET NULL,
            CHECK ((post_id IS NOT NULL AND comment_id IS NULL) OR (post_id IS NULL AND comment_id IS NOT NULL))
        )"
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_community_reports_status_created ON community_reports (status, created_at)');
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS community_suspensions (
            user_id INTEGER PRIMARY KEY,
            previous_approval_status TEXT NOT NULL,
            reason TEXT NOT NULL,
            suspended_by INTEGER NOT NULL,
            suspended_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users (id) ON UPDATE CASCADE ON DELETE CASCADE,
            FOREIGN KEY (suspended_by) REFERENCES users (id) ON UPDATE CASCADE ON DELETE RESTRICT
        )"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS tf_student_rules (
            user_id INTEGER PRIMARY KEY,
            rules_version INTEGER NOT NULL,
            accepted_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS tf_student_moderation (
            user_id INTEGER PRIMARY KEY,
            warning_count INTEGER NOT NULL DEFAULT 0,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS tf_student_payments (
            user_id INTEGER PRIMARY KEY,
            status TEXT NOT NULL DEFAULT 'pending',
            reference_number TEXT,
            proof_path TEXT NOT NULL,
            proof_mime TEXT NOT NULL,
            admin_note TEXT,
            submitted_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            reviewed_at TEXT,
            reviewed_by INTEGER
        )"
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_tf_student_payments_status ON tf_student_payments (status, submitted_at)');

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS tf_payment_settings (
            id INTEGER PRIMARY KEY,
            recipient_name TEXT NOT NULL DEFAULT '',
            gcash_number TEXT NOT NULL DEFAULT '',
            qr_path TEXT,
            qr_mime TEXT,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )"
    );
    $pdo->exec('INSERT OR IGNORE INTO tf_payment_settings (id) VALUES (1)');

    $legacyAdmin = $pdo->prepare("SELECT id, password_hash FROM users WHERE email = ? AND role = 'admin' LIMIT 1");
    $legacyAdmin->execute(['admin@devconnect.local']);
    $legacyAdminRow = $legacyAdmin->fetch();
    if ($legacyAdminRow && password_verify('admin123', $legacyAdminRow['password_hash'])) {
        $disableLegacyAdmin = $pdo->prepare("UPDATE users SET role = 'disabled', password_hash = ? WHERE id = ?");
        $disableLegacyAdmin->execute([
            password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
            (int) $legacyAdminRow['id'],
        ]);
    }
}
