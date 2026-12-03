<?php

declare(strict_types=1);

require_once __DIR__ . '/db.php';

$resolvedAppRoot = realpath(APP_ROOT);
$privateRootPath = APP_PRIVATE_ROOT;
$expectedProtectedPrivateRoot = APP_ROOT . DIRECTORY_SEPARATOR . '.private';
$isProtectedPrivateRoot = strcasecmp(rtrim($privateRootPath, DIRECTORY_SEPARATOR), $expectedProtectedPrivateRoot) === 0;

if (!private_storage_is_database()) {
    if ($isProtectedPrivateRoot) {
        $protectionFile = $privateRootPath . DIRECTORY_SEPARATOR . '.htaccess';
        $protectionRules = is_file($protectionFile) ? file_get_contents($protectionFile) : false;
        if (
            $protectionRules === false
            || !preg_match('/^\s*Require\s+all\s+denied\s*$/im', $protectionRules)
        ) {
            throw new RuntimeException('The private application directory must have an .htaccess file denying all web access.');
        }
    }

    foreach ([
        APP_PRIVATE_ROOT,
        APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'sessions',
        APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'uploads',
    ] as $privateDirectory) {
        if (!is_dir($privateDirectory) && !mkdir($privateDirectory, 0700, true) && !is_dir($privateDirectory)) {
            throw new RuntimeException('Unable to create a private application data directory.');
        }
    }

    $resolvedPrivateRoot = realpath(APP_PRIVATE_ROOT);
    if (
        $resolvedAppRoot === false
        || $resolvedPrivateRoot === false
        || (
            strpos(strtolower($resolvedPrivateRoot . DIRECTORY_SEPARATOR), strtolower($resolvedAppRoot . DIRECTORY_SEPARATOR)) === 0
            && !$isProtectedPrivateRoot
        )
    ) {
        throw new RuntimeException('APP_PRIVATE_ROOT must be outside the public application directory.');
    }

    $publicUploadDirectory = APP_ROOT . DIRECTORY_SEPARATOR . 'uploads';
    if (is_dir($publicUploadDirectory)) {
        $publicUploadEntries = array_values(array_diff(scandir($publicUploadDirectory), ['.', '..', '.htaccess']));
        if ($publicUploadEntries !== []) {
            $legacyUploadDirectory = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'legacy-uploads';
            if (file_exists($legacyUploadDirectory) || !rename($publicUploadDirectory, $legacyUploadDirectory)) {
                throw new RuntimeException('Unable to move legacy attachments out of the public directory.');
            }
        }
    }
}

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header("Content-Security-Policy: default-src 'self'; script-src 'self' https://cdn.jsdelivr.net; style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; font-src 'self' https://cdn.jsdelivr.net data:; img-src 'self' data:; connect-src 'self' https://cdn.jsdelivr.net; object-src 'none'; base-uri 'self'; frame-ancestors 'none'; form-action 'self'");
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

if (PHP_SAPI !== 'cli') {
    if (session_status() === PHP_SESSION_NONE) {
        if (private_storage_is_database()) {
            session_set_save_handler(new DatabaseSessionHandler(), true);
        } else {
            session_save_path(APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'sessions');
        }
        session_name('DEVCONNECT_SESSID');
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.cookie_samesite', 'Lax');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    if (isset($_SESSION['last_activity']) && time() - (int) $_SESSION['last_activity'] > 1800) {
        session_unset();
        session_destroy();
        session_start();
    }
    $_SESSION['last_activity'] = time();
}

function flash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function get_flash(): ?array
{
    if (!isset($_SESSION['flash'])) {
        return null;
    }

    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);

    return $flash;
}

function current_user(): ?array
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }

    $pdo = get_db();
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([(int) $_SESSION['user_id']]);

    $user = $stmt->fetch();
    if (
        !$user
        || !in_array($user['role'], ['student', 'tf_student', 'admin'], true)
        || (in_array($user['role'], ['student', 'tf_student'], true) && ($user['approval_status'] ?? '') === 'suspended')
    ) {
        unset($_SESSION['user_id'], $_SESSION['role']);
        return null;
    }

    return $user;
}

function is_logged_in(): bool
{
    return current_user() !== null;
}

function require_login(): void
{
    if (!is_logged_in()) {
        flash('danger', 'Please sign in to continue.');
        redirect('login');
    }
}

function require_admin(): void
{
    require_login();
    $user = current_user();
    if (($user['role'] ?? '') !== 'admin') {
        flash('danger', 'You do not have permission to access that page.');
        redirect('dashboard');
    }
}

function redirect(string $page = 'dashboard', array $query = []): void
{
    $scriptName = (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php');
    if (strpos($scriptName, '/') !== 0 || strpos($scriptName, "\r") !== false || strpos($scriptName, "\n") !== false) {
        $scriptName = '/index.php';
    }

    $baseUrl = APP_BASE_URL !== '' ? APP_BASE_URL : '';
    $query = ['page' => $page] + $query;
    $location = htmlspecialchars($baseUrl . $scriptName . '?' . http_build_query($query), ENT_QUOTES, 'UTF-8');
    header('Location: ' . $location);
    exit;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function verify_csrf(string $token): void
{
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $token ?? '')) {
        record_security_alert('csrf_failure', 'Request rejected because its CSRF token was invalid.');
        throw new RuntimeException('Invalid CSRF token.');
    }
}

function rate_limit_exceeded(string $key, int $limit = 5, int $windowSeconds = 60): bool
{
    if ($limit < 1 || $windowSeconds < 1) {
        throw new InvalidArgumentException('Rate-limit settings must be positive.');
    }

    if (private_storage_is_database()) {
        $pdo = get_db();
        $bucketKey = hash('sha256', $key . "\0" . (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
        $now = time();
        $pdo->beginTransaction();
        try {
            $insert = $pdo->prepare(
                'INSERT IGNORE INTO app_rate_limits (bucket_key, attempts, window_started_at)
                 VALUES (?, 0, ?)'
            );
            $insert->execute([$bucketKey, $now]);
            $select = $pdo->prepare(
                'SELECT attempts, window_started_at FROM app_rate_limits WHERE bucket_key = ? FOR UPDATE'
            );
            $select->execute([$bucketKey]);
            $bucket = $select->fetch(PDO::FETCH_ASSOC);
            if (!$bucket) {
                throw new RuntimeException('Unable to read request rate limit data.');
            }

            $attempts = (int) $bucket['attempts'];
            $windowStartedAt = (int) $bucket['window_started_at'];
            if ($windowStartedAt + $windowSeconds <= $now) {
                $attempts = 0;
                $windowStartedAt = $now;
            }
            $isLimited = $attempts >= $limit;
            if (!$isLimited) {
                $attempts++;
            }

            $update = $pdo->prepare(
                'UPDATE app_rate_limits SET attempts = ?, window_started_at = ? WHERE bucket_key = ?'
            );
            $update->execute([$attempts, $windowStartedAt, $bucketKey]);
            $pdo->commit();

            return $isLimited;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    $rateLimitDirectory = APP_PRIVATE_ROOT . DIRECTORY_SEPARATOR . 'rate-limits';
    if (!is_dir($rateLimitDirectory) && !mkdir($rateLimitDirectory, 0700, true) && !is_dir($rateLimitDirectory)) {
        throw new RuntimeException('Unable to initialize request rate limiting.');
    }

    $clientAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $filePath = $rateLimitDirectory . DIRECTORY_SEPARATOR . hash('sha256', $key . "\0" . $clientAddress) . '.json';
    $handle = fopen($filePath, 'c+');
    if ($handle === false) {
        throw new RuntimeException('Unable to initialize request rate limiting.');
    }

    $locked = false;
    try {
        if (!flock($handle, LOCK_EX)) {
            throw new RuntimeException('Unable to lock request rate limit data.');
        }
        $locked = true;

        rewind($handle);
        $contents = stream_get_contents($handle);
        $bucket = $contents === '' ? ['count' => 0, 'time' => time()] : json_decode($contents, true);
        if ($contents !== '' && json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException('Request rate limit data contains invalid JSON.');
        }
        if (!is_array($bucket) || !isset($bucket['count'], $bucket['time']) || !is_numeric($bucket['count']) || !is_numeric($bucket['time'])) {
            throw new RuntimeException('Request rate limit data is invalid.');
        }

        $now = time();
        if ((int) $bucket['time'] + $windowSeconds <= $now) {
            $bucket = ['count' => 0, 'time' => $now];
        }

        $isLimited = (int) $bucket['count'] >= $limit;
        if (!$isLimited) {
            $bucket['count'] = (int) $bucket['count'] + 1;
        }

        rewind($handle);
        $encodedBucket = json_encode($bucket);
        if ($encodedBucket === false) {
            throw new RuntimeException('Unable to encode request rate limit data: ' . json_last_error_msg());
        }
        if (!ftruncate($handle, 0) || fwrite($handle, $encodedBucket) !== strlen($encodedBucket) || !fflush($handle)) {
            throw new RuntimeException('Unable to update request rate limit data.');
        }
        chmod($filePath, 0600);

        return $isLimited;
    } finally {
        if ($locked) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);
    }
}

function admin_user_id(): ?int
{
    $pdo = get_db();
    $stmt = $pdo->prepare('SELECT id FROM users WHERE role = ? ORDER BY id ASC LIMIT 1');
    $stmt->execute(['admin']);
    $row = $stmt->fetch();

    return $row ? (int) $row['id'] : null;
}

function log_audit(?int $userId, string $action, string $details = '', ?string $ipAddress = null): void
{
    $pdo = get_db();
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs (user_id, action, details, ip_address) VALUES (?, ?, ?, ?)'
    );
    $stmt->execute([
        $userId,
        $action,
        $details,
        $ipAddress ?? ($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
    ]);
}

function record_security_alert(string $signature, string $details): void
{
    if (rate_limit_exceeded('security-alert-' . $signature, 1, 600)) {
        return;
    }

    $userId = isset($_SESSION['user_id']) && is_numeric($_SESSION['user_id'])
        ? (int) $_SESSION['user_id']
        : null;
    log_audit($userId, 'security_alert', $signature . ': ' . $details);
}

function detect_suspicious_request(): void
{
    $requestParts = [];
    if (isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI'])) {
        $requestParts[] = $_SERVER['REQUEST_URI'];
    }

    foreach (['page', 'action', 'id', 'user_id', 'tf_student_id', 'conversation_id', 'request_id', 'message_id', 'path', 'download', 'email'] as $field) {
        foreach ([$_GET, $_POST] as $input) {
            if (isset($input[$field]) && is_string($input[$field])) {
                $requestParts[] = $input[$field];
            }
        }
    }

    $requestText = strtolower(implode("\n", $requestParts));
    for ($decodeCount = 0; $decodeCount < 2; $decodeCount++) {
        $requestText = urldecode($requestText);
    }

    $signatures = [
        'sql_injection' => '/\bunion\s+(?:all\s+)?select\b|\b(?:sleep|benchmark)\s*\(|\b(?:information_schema|load_file)\b|\binto\s+(?:out|dump)\s+file\b|(?:\'|")\s*(?:or|and)\s+(?:\'[^\']*\'|"?\d+"?)\s*=\s*(?:\'[^\']*\'|"?\d+"?)|;\s*(?:select|insert|update|delete|drop|alter)\b/i',
        'path_traversal' => '/(?:\.\.[\/\\\\]){1,}|%2e%2e(?:%2f|%5c)/i',
        'script_injection' => '/<\s*script\b|javascript\s*:|on(?:error|load)\s*=/i',
        'sensitive_path_scan' => '/(?:^|[\/\\\\.])(?:\.env|wp-login\.php|phpmyadmin|passwd)(?:$|[\/\\\\?])/i',
    ];

    foreach ($signatures as $signature => $pattern) {
        if (preg_match($pattern, $requestText)) {
            record_security_alert($signature, 'A request matched a suspicious input pattern.');
            return;
        }
    }
}

function create_notification(int $userId, string $message): void
{
    $pdo = get_db();
    $stmt = $pdo->prepare('INSERT INTO notifications (user_id, message) VALUES (?, ?)');
    $stmt->execute([$userId, $message]);
}

function hash_password(string $password): string
{
    $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
    return password_hash($password, $algo);
}
