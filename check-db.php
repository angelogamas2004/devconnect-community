<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/db.php';

try {
    $pdo = get_db();
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $requiredTables = [
        'users',
        'conversations',
        'messages',
        'requests',
        'notifications',
        'audit_logs',
        'talent_posts',
        'talent_post_reactions',
        'talent_post_comments',
        'tf_student_rules',
        'tf_student_payments',
        'tf_payment_settings',
        'student_friendships',
        'hidden_student_friends',
    ];

    foreach ($requiredTables as $table) {
        $pdo->query("SELECT 1 FROM `{$table}` LIMIT 0");
    }
    $pdo->query('SELECT read_at FROM messages LIMIT 0');
    $pdo->query('SELECT approval_status FROM users LIMIT 0');
    $pdo->query('SELECT college_department FROM users LIMIT 0');
    $pdo->query('SELECT bio FROM users LIMIT 0');
    $pdo->query('SELECT profile_photo_path, profile_photo_mime FROM users LIMIT 0');
    $pdo->query('SELECT cover_photo_path, cover_photo_mime FROM users LIMIT 0');
    $pdo->query('SELECT reaction_type FROM talent_post_reactions LIMIT 0');
    $pdo->query('SELECT user_one_id, user_two_id, requested_by, status FROM student_friendships LIMIT 0');

    if ($driver === 'mysql') {
        $databaseName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    } else {
        $databaseRow = $pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC);
        $databaseName = basename((string) ($databaseRow['file'] ?? 'SQLite'));
    }

    fwrite(STDOUT, "Database connection: OK\n");
    fwrite(STDOUT, "Driver: {$driver}\n");
    fwrite(STDOUT, "Database: {$databaseName}\n");
    fwrite(STDOUT, "Required tables, message read tracking, TF-student approval, registration departments, posting-payment setup, profile and cover photos, student bios, friend requests, and typed talent-post reactions/comments: OK\n");
} catch (Throwable $exception) {
    error_log('DevConnect database health check failed: ' . $exception->getMessage());
    fwrite(STDERR, "Database check failed. Confirm the DB credentials, PDO driver, and imported schema.\n");
    exit(1);
}
