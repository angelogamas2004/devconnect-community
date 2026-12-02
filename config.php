<?php

declare(strict_types=1);

/**
 * DevConnect database connection and site-wide paths.
 * Keep database passwords in the private config file or server environment.
 */

if (!defined('APP_ROOT')) {
    define('APP_ROOT', __DIR__);
}

$requestHost = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
$requestHost = preg_replace('/:\d+$/', '', $requestHost) ?? $requestHost;
$forwardedProto = strtolower(trim(explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
$isProduction = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || $forwardedProto === 'https';

if (!defined('IS_PRODUCTION')) {
    define('IS_PRODUCTION', $isProduction);
}

$configuredValue = static function (string $devconnectKey, string $standardKey, ?string $default = null): ?string {
    foreach ([$devconnectKey, $standardKey] as $key) {
        $value = getenv($key);
        if ($value !== false && $value !== '') {
            return $value;
        }
    }

    return $default;
};

if (!defined('DB_HOST')) {
    define('DB_HOST', $configuredValue('DEVCONNECT_DB_HOST', 'DB_HOST'));
}
if (!defined('DB_PORT')) {
    define('DB_PORT', $configuredValue('DEVCONNECT_DB_PORT', 'DB_PORT'));
}
if (!defined('DB_NAME')) {
    define('DB_NAME', $configuredValue('DEVCONNECT_DB_NAME', 'DB_NAME'));
}
if (!defined('DB_USER')) {
    define('DB_USER', $configuredValue('DEVCONNECT_DB_USER', 'DB_USER'));
}
if (!defined('DB_PASS')) {
    define('DB_PASS', $configuredValue('DEVCONNECT_DB_PASS', 'DB_PASS', '') ?? '');
}
if (!defined('DB_DSN')) {
    define('DB_DSN', $configuredValue('DEVCONNECT_DB_DSN', 'DB_DSN'));
}

$configuredBaseUrl = getenv('DEVCONNECT_BASE_URL');
if (!defined('APP_BASE_URL')) {
    define(
        'APP_BASE_URL',
        rtrim(
            $configuredBaseUrl !== false && $configuredBaseUrl !== ''
                ? $configuredBaseUrl
                : '',
            '/'
        )
    );
}
if (!defined('BASE_URL')) {
    define('BASE_URL', APP_BASE_URL);
}
if (!defined('BASE_PATH')) {
    define('BASE_PATH', APP_ROOT);
}

$configuredPrivateRoot = getenv('APP_PRIVATE_ROOT');
$privateStorageDriver = getenv('APP_PRIVATE_STORAGE');
$privateStorageDriver = $privateStorageDriver === false || $privateStorageDriver === ''
    ? 'filesystem'
    : strtolower($privateStorageDriver);
if (!in_array($privateStorageDriver, ['filesystem', 'mysql'], true)) {
    throw new RuntimeException('APP_PRIVATE_STORAGE must be either filesystem or mysql.');
}
if (!defined('APP_PRIVATE_STORAGE_DRIVER')) {
    define('APP_PRIVATE_STORAGE_DRIVER', $privateStorageDriver);
}
$documentRoot = (string) ($_SERVER['DOCUMENT_ROOT'] ?? '');
$resolvedDocumentRoot = $documentRoot !== '' ? realpath($documentRoot) : false;
$resolvedAppRoot = realpath(APP_ROOT);
$defaultPrivateParent = dirname(dirname(__DIR__));

if ($resolvedDocumentRoot !== false && $resolvedAppRoot !== false) {
    $documentRootPrefix = rtrim($resolvedDocumentRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    $appRootWithSeparator = rtrim($resolvedAppRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if (strpos(strtolower($appRootWithSeparator), strtolower($documentRootPrefix)) === 0) {
        $defaultPrivateParent = dirname($resolvedDocumentRoot);
    }
}

if (!defined('APP_PRIVATE_ROOT')) {
    $defaultPrivateRoot = $defaultPrivateParent . DIRECTORY_SEPARATOR . 'IT_support_private';
    if ($privateStorageDriver === 'mysql') {
        $defaultPrivateRoot = 'dbfs://private';
    } elseif ($isProduction) {
        $defaultPrivateRoot = APP_ROOT . DIRECTORY_SEPARATOR . '.private';
    }

    define(
        'APP_PRIVATE_ROOT',
        $configuredPrivateRoot !== false && $configuredPrivateRoot !== ''
            ? $configuredPrivateRoot
            : $defaultPrivateRoot
    );
}

date_default_timezone_set('UTC');

function app_env(string $key, $default = null)
{
    $value = getenv($key);
    if ($value === false || $value === null || $value === '') {
        return $default;
    }

    return $value;
}

function app_base_path(): string
{
    $scriptName = (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php');
    if (strpos($scriptName, '/') !== 0 || strpos($scriptName, "\r") !== false || strpos($scriptName, "\n") !== false) {
        return '';
    }

    $directory = str_replace('\\', '/', dirname($scriptName));
    return $directory === '/' || $directory === '.' ? '' : '/' . trim($directory, '/');
}
