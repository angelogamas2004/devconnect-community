<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/init.php';

$email = strtolower(trim((string) getenv('ADMIN_EMAIL')));
$password = (string) getenv('ADMIN_PASSWORD');

if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255 || strlen($password) < 16) {
    fwrite(STDERR, "Set ADMIN_EMAIL to a valid email and ADMIN_PASSWORD to a password of at least 16 characters.\n");
    exit(1);
}

$pdo = get_db();
$existing = $pdo->prepare('SELECT id, role FROM users WHERE email = ? LIMIT 1');
$existing->execute([$email]);
$existingAccount = $existing->fetch();
if ($existingAccount && $existingAccount['role'] === 'admin') {
    fwrite(STDERR, "An administrator with that email already exists.\n");
    exit(1);
}

$passwordHash = hash_password($password);
if ($existingAccount) {
    if ($existingAccount['role'] !== 'disabled') {
        fwrite(STDERR, "That email belongs to an active non-administrator account.\n");
        exit(1);
    }

    $restoreAdmin = $pdo->prepare(
        "UPDATE users SET role = 'admin', password_hash = ?, email_verified = 1, verification_token = NULL WHERE id = ?"
    );
    $restoreAdmin->execute([$passwordHash, (int) $existingAccount['id']]);
} else {
    $createAdmin = $pdo->prepare(
        'INSERT INTO users (role, first_name, last_name, email, password_hash, email_verified, verification_token, created_at) VALUES (?, ?, ?, ?, ?, 1, NULL, CURRENT_TIMESTAMP)'
    );
    $createAdmin->execute([
        'admin',
        'System',
        'Administrator',
        $email,
        $passwordHash,
    ]);
}

fwrite(STDOUT, "Administrator account provisioned for {$email}.\n");
