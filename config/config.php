<?php
/**
 * SkillBridge Campus - Centralized Application Configuration
 *
 * Loads environment variables from ../.env, validates runtime configuration,
 * enforces private storage boundaries outside public/, and ensures writable
 * storage directories.
 */

declare(strict_types=1);

if (!defined('SB_ROOT')) {
    define('SB_ROOT', dirname(__DIR__));
}

if (!defined('SB_PUBLIC_PATH')) {
    define('SB_PUBLIC_PATH', SB_ROOT . DIRECTORY_SEPARATOR . 'public');
}

if (!defined('SB_STORAGE_PATH')) {
    define('SB_STORAGE_PATH', SB_ROOT . DIRECTORY_SEPARATOR . 'storage');
}

/**
 * Parse a .env file into $_ENV / $_SERVER without external dependencies.
 */
function sb_load_env(string $envFile): void
{
    if (!is_file($envFile) || !is_readable($envFile)) {
        return;
    }

    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return;
    }

    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }

        $eqPos = strpos($trimmed, '=');
        if ($eqPos === false) {
            continue;
        }

        $key = trim(substr($trimmed, 0, $eqPos));
        $val = trim(substr($trimmed, $eqPos + 1));

        if ($key === '') {
            continue;
        }

        if (
            (str_starts_with($val, '"') && str_ends_with($val, '"') && strlen($val) >= 2) ||
            (str_starts_with($val, "'") && str_ends_with($val, "'") && strlen($val) >= 2)
        ) {
            $val = substr($val, 1, -1);
        }

        if (!array_key_exists($key, $_ENV)) {
            $_ENV[$key] = $val;
        }
        if (!array_key_exists($key, $_SERVER)) {
            $_SERVER[$key] = $val;
        }
    }
}

/**
 * Retrieve an environment variable with a default fallback.
 */
function sb_env(string $key, string $default = ''): string
{
    if (array_key_exists($key, $_ENV) && $_ENV[$key] !== '') {
        return (string) $_ENV[$key];
    }
    $val = getenv($key);
    if ($val !== false && $val !== '') {
        return (string) $val;
    }
    return $default;
}

/**
 * Normalize a filesystem path for reliable prefix comparisons.
 */
function sb_normalize_path(string $path): string
{
    $resolved = realpath($path);
    $target = $resolved !== false ? $resolved : $path;
    $normalized = str_replace('\\', '/', $target);
    return rtrim($normalized, '/');
}

sb_load_env(SB_ROOT . DIRECTORY_SEPARATOR . '.env');

// ----------------------------------------------------------------------------
// 1. Validate & Define Core Environment Settings
// ----------------------------------------------------------------------------
$appEnv = strtolower(trim(sb_env('APP_ENV', 'development')));
if (!in_array($appEnv, ['development', 'testing', 'production'], true)) {
    throw new RuntimeException('Invalid APP_ENV value. Expected development, testing, or production.');
}

$appTimezone = trim(sb_env('APP_TIMEZONE', 'UTC'));
if (!in_array($appTimezone, timezone_identifiers_list(), true)) {
    throw new RuntimeException('Invalid APP_TIMEZONE value in configuration.');
}
date_default_timezone_set($appTimezone);

$appUrl = rtrim(trim(sb_env('APP_URL', 'http://localhost/skillbridge-campus/public')), '/');
if ($appUrl === '' || filter_var($appUrl, FILTER_VALIDATE_URL) === false) {
    throw new RuntimeException('Invalid APP_URL value in configuration.');
}

define('APP_NAME', sb_env('APP_NAME', 'SkillBridge Campus'));
define('APP_ENV', $appEnv);
define('APP_URL', $appUrl);
define('APP_TIMEZONE', $appTimezone);

// ----------------------------------------------------------------------------
// 2. Validate & Define Database Settings
// ----------------------------------------------------------------------------
$dbHost = trim(sb_env('DB_HOST', '127.0.0.1'));
$dbPort = (int) sb_env('DB_PORT', '3306');
$dbName = trim(sb_env('DB_NAME', 'skillbridge_campus'));
$dbUser = trim(sb_env('DB_USER', 'root'));
$dbPass = sb_env('DB_PASS', '');

if ($dbHost === '' || $dbName === '' || $dbUser === '' || $dbPort < 1 || $dbPort > 65535) {
    throw new RuntimeException('Invalid database configuration in environment settings.');
}

define('DB_HOST', $dbHost);
define('DB_PORT', $dbPort);
define('DB_NAME', $dbName);
define('DB_USER', $dbUser);
define('DB_PASS', $dbPass);

// ----------------------------------------------------------------------------
// 3. University Email Domains (Empty by default; must be configured explicitly)
// ----------------------------------------------------------------------------
define('ALLOWED_EMAIL_DOMAIN', trim(sb_env('ALLOWED_EMAIL_DOMAIN', '')));

// ----------------------------------------------------------------------------
// 4. Administrator Bootstrap Key & Session / Upload Limits
// ----------------------------------------------------------------------------
define('ADMIN_BOOTSTRAP_KEY', trim(sb_env('ADMIN_BOOTSTRAP_KEY', '')));

$sessionLifetime = (int) sb_env('SESSION_LIFETIME', '3600');
if ($sessionLifetime < 300) {
    throw new RuntimeException('SESSION_LIFETIME must be at least 300 seconds.');
}
define('SESSION_LIFETIME', $sessionLifetime);

$maxUploadBytes = (int) sb_env('MAX_UPLOAD_BYTES', '5242880');
if ($maxUploadBytes < 102400 || $maxUploadBytes > 26214400) {
    throw new RuntimeException('MAX_UPLOAD_BYTES must be between 102400 (100 KB) and 26214400 (25 MB).');
}
define('MAX_UPLOAD_BYTES', $maxUploadBytes);

// ----------------------------------------------------------------------------
// 5. Validate Private Storage Paths (Must Remain Outside public/ Web Root)
// ----------------------------------------------------------------------------
$customVerificationPath = trim(sb_env('VERIFICATION_STORAGE_PATH', ''));
$verificationPath = $customVerificationPath !== ''
    ? rtrim($customVerificationPath, '/\\')
    : SB_STORAGE_PATH . DIRECTORY_SEPARATOR . 'verifications';

define('VERIFICATION_STORAGE_PATH', $verificationPath);
define('RATE_LIMIT_STORAGE_PATH', SB_STORAGE_PATH . DIRECTORY_SEPARATOR . 'rate_limits');
define('MAIL_LOG_STORAGE_PATH', SB_STORAGE_PATH . DIRECTORY_SEPARATOR . 'mail_logs');
define('APP_LOG_PATH', SB_STORAGE_PATH . DIRECTORY_SEPARATOR . 'logs');

// ----------------------------------------------------------------------------
// 6. Validate Email / PHPMailer Settings
// ----------------------------------------------------------------------------
$mailMode = strtolower(trim(sb_env('MAIL_MODE', 'dev')));
if (!in_array($mailMode, ['dev', 'smtp'], true)) {
    throw new RuntimeException('Invalid MAIL_MODE value. Expected "dev" or "smtp".');
}

$smtpHost = trim(sb_env('SMTP_HOST', ''));
$smtpPort = (int) sb_env('SMTP_PORT', '587');
$smtpEncryption = strtolower(trim(sb_env('SMTP_ENCRYPTION', 'tls')));
$smtpUser = trim(sb_env('SMTP_USER', ''));
$smtpPass = sb_env('SMTP_PASS', '');
$smtpFromEmail = trim(sb_env('SMTP_FROM_EMAIL', 'noreply@example.edu'));
$smtpFromName = trim(sb_env('SMTP_FROM_NAME', APP_NAME));

if (!in_array($smtpEncryption, ['', 'none', 'tls', 'ssl'], true)) {
    throw new RuntimeException('Invalid SMTP_ENCRYPTION value. Expected tls, ssl, none, or empty.');
}

if ($smtpPort < 1 || $smtpPort > 65535) {
    throw new RuntimeException('SMTP_PORT must be between 1 and 65535.');
}

if ($smtpFromEmail !== '' && filter_var($smtpFromEmail, FILTER_VALIDATE_EMAIL) === false) {
    throw new RuntimeException('Invalid SMTP_FROM_EMAIL address.');
}

if ($mailMode === 'smtp') {
    if ($smtpHost === '' || $smtpFromEmail === '') {
        throw new RuntimeException('SMTP_HOST and SMTP_FROM_EMAIL are required when MAIL_MODE is "smtp".');
    }
}

define('MAIL_MODE', $mailMode);
define('SMTP_HOST', $smtpHost);
define('SMTP_PORT', $smtpPort);
define('SMTP_ENCRYPTION', $smtpEncryption);
define('SMTP_USER', $smtpUser);
define('SMTP_PASS', $smtpPass);
define('SMTP_FROM_EMAIL', $smtpFromEmail);
define('SMTP_FROM_NAME', $smtpFromName !== '' ? $smtpFromName : APP_NAME);

// ----------------------------------------------------------------------------
// 7. Helper Functions & Storage Validation
// ----------------------------------------------------------------------------

/**
 * Return the parsed list of allowed lowercase university email domains.
 *
 * @return array<int, string>
 */
function sb_allowed_email_domains(): array
{
    if (ALLOWED_EMAIL_DOMAIN === '') {
        return [];
    }

    $raw = explode(',', ALLOWED_EMAIL_DOMAIN);
    $domains = [];
    foreach ($raw as $item) {
        $clean = strtolower(ltrim(trim($item), '@'));
        if ($clean !== '') {
            $domains[] = $clean;
        }
    }
    return array_values(array_unique($domains));
}

/**
 * Validate that the administrator bootstrap key is configured and not a placeholder.
 */
function sb_is_valid_bootstrap_key(?string $key = null): bool
{
    $candidate = trim($key ?? ADMIN_BOOTSTRAP_KEY);
    if ($candidate === '' || strlen($candidate) < 24) {
        return false;
    }

    $upper = strtoupper($candidate);
    $blockedPlaceholders = [
        'CHANGE_ME_TO_A_SECURE_RANDOM_BOOTSTRAP_KEY',
        'REPLACE_WITH_SECURE_RANDOM_BOOTSTRAP_KEY',
        'YOUR_BOOTSTRAP_KEY',
        'BOOTSTRAP_KEY',
        'SECRET',
        'ADMIN123',
    ];

    if (in_array($upper, $blockedPlaceholders, true)) {
        return false;
    }

    if (str_starts_with($upper, 'CHANGE_ME') || str_starts_with($upper, 'REPLACE_WITH')) {
        return false;
    }

    return true;
}

/**
 * Throw if the administrator bootstrap key is missing or still a placeholder.
 */
function sb_assert_valid_bootstrap_key(): void
{
    if (!sb_is_valid_bootstrap_key()) {
        throw new RuntimeException(
            'ADMIN_BOOTSTRAP_KEY is missing, too short (minimum 24 characters), or still set to a placeholder in .env.'
        );
    }
}

/**
 * Ensure private storage directories exist, remain outside public/, and are writable.
 */
function sb_initialize_storage_and_logging(): void
{
    $publicNorm = sb_normalize_path(SB_PUBLIC_PATH);

    $dirs = [
        'VERIFICATION_STORAGE_PATH' => VERIFICATION_STORAGE_PATH,
        'RATE_LIMIT_STORAGE_PATH'   => RATE_LIMIT_STORAGE_PATH,
        'MAIL_LOG_STORAGE_PATH'     => MAIL_LOG_STORAGE_PATH,
        'APP_LOG_PATH'              => APP_LOG_PATH,
    ];

    foreach ($dirs as $label => $dir) {
        $preNorm = sb_normalize_path($dir);
        if ($preNorm === $publicNorm || str_starts_with($preNorm . '/', $publicNorm . '/')) {
            throw new RuntimeException(
                sprintf('Security violation: %s (%s) must be located outside the public/ web root.', $label, $dir)
            );
        }

        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException(sprintf('Unable to create required storage directory (%s): %s', $label, $dir));
        }

        $dirNorm = sb_normalize_path($dir);
        if ($dirNorm === $publicNorm || str_starts_with($dirNorm . '/', $publicNorm . '/')) {
            throw new RuntimeException(
                sprintf('Security violation: %s (%s) must be located outside the public/ web root.', $label, $dir)
            );
        }

        if (!is_writable($dir)) {
            throw new RuntimeException(sprintf('Required storage directory is not writable (%s): %s', $label, $dir));
        }
    }

    ini_set('log_errors', '1');
    ini_set('error_log', APP_LOG_PATH . DIRECTORY_SEPARATOR . 'php_errors.log');
    if (APP_ENV === 'production') {
        ini_set('display_errors', '0');
        error_reporting(E_ALL & ~E_DEPRECATED & ~E_STRICT);
    } else {
        ini_set('display_errors', '1');
        error_reporting(E_ALL);
    }
}

sb_initialize_storage_and_logging();
