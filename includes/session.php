<?php
/**
 * SkillBridge Campus - Hardened Session Management, Timeout & Flash Helpers
 */

declare(strict_types=1);

require_once __DIR__ . '/security.php';

/**
 * Determine if the current request is served over HTTPS.
 */
function sb_is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443) {
        return true;
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
        return true;
    }
    return false;
}

/**
 * Start a hardened PHP session with strict cookies, inactivity timeout,
 * and periodic session ID rotation.
 */
function start_secure_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    if (headers_sent($file, $line)) {
        error_log(sprintf('[SkillBridge Session] Headers already sent in %s:%d', $file, $line));
        return;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.gc_maxlifetime', (string) SESSION_LIFETIME);

    session_name('SKILLBRIDGE_SESSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => sb_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();

    $now = time();
    $wasAuthenticated = !empty($_SESSION['user_id']);

    // Enforce inactivity timeout
    if (isset($_SESSION['last_activity']) && is_int($_SESSION['last_activity'])) {
        if (($now - $_SESSION['last_activity']) > SESSION_LIFETIME) {
            $_SESSION = [];
            session_regenerate_id(true);
            $_SESSION['created_at'] = $now;
            $_SESSION['last_activity'] = $now;
            if ($wasAuthenticated) {
                set_flash('warning', 'Your session expired due to inactivity. Please log in again.');
            }
            return;
        }
    }

    $_SESSION['last_activity'] = $now;

    // Periodic session ID regeneration every 30 minutes for active sessions
    if (!isset($_SESSION['created_at']) || !is_int($_SESSION['created_at'])) {
        $_SESSION['created_at'] = $now;
    } elseif (($now - $_SESSION['created_at']) > 1800) {
        session_regenerate_id(true);
        $_SESSION['created_at'] = $now;
    }
}

/**
 * Regenerate session ID and rotate CSRF token immediately after authentication.
 */
function regenerate_session_on_login(): void
{
    start_secure_session();
    session_regenerate_id(true);
    $_SESSION['created_at'] = time();
    $_SESSION['last_activity'] = time();
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/**
 * Destroy the active session and clear its cookie cleanly.
 */
function destroy_secure_session(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }

    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            [
                'expires'  => time() - 42000,
                'path'     => $params['path'] ?: '/',
                'domain'   => $params['domain'] ?: '',
                'secure'   => (bool) $params['secure'],
                'httponly' => (bool) $params['httponly'],
                'samesite' => $params['samesite'] ?: 'Lax',
            ]
        );
    }

    session_destroy();
}

/**
 * Store a one-time flash notification in the session.
 * Supported types: success, error, warning, info.
 */
function set_flash(string $type, string $message): void
{
    start_secure_session();
    $allowedTypes = ['success', 'error', 'warning', 'info'];
    $safeType = in_array($type, $allowedTypes, true) ? $type : 'info';

    if (!isset($_SESSION['flash_messages']) || !is_array($_SESSION['flash_messages'])) {
        $_SESSION['flash_messages'] = [];
    }

    $_SESSION['flash_messages'][] = [
        'type'    => $safeType,
        'message' => $message,
    ];
}

/**
 * Retrieve and clear all queued flash notifications.
 *
 * @return array<int, array{type: string, message: string}>
 */
function get_flashes(): array
{
    start_secure_session();
    $messages = $_SESSION['flash_messages'] ?? [];
    unset($_SESSION['flash_messages']);
    return is_array($messages) ? $messages : [];
}

/**
 * Store validation errors for post-redirect-get display.
 *
 * @param array<int, string> $errors
 */
function set_validation_errors(array $errors): void
{
    start_secure_session();
    $_SESSION['validation_errors'] = array_values($errors);
}

/**
 * Retrieve and clear stored validation errors.
 *
 * @return array<int, string>
 */
function get_validation_errors(): array
{
    start_secure_session();
    $errors = $_SESSION['validation_errors'] ?? [];
    unset($_SESSION['validation_errors']);
    return is_array($errors) ? $errors : [];
}

/**
 * Store safe non-sensitive form input values for post-redirect-get repopulation.
 *
 * @param array<string, mixed> $data
 */
function set_old_input(array $data): void
{
    start_secure_session();
    $sensitiveKeys = ['password', 'password_confirm', 'current_password', 'new_password', 'confirm_password', 'bootstrap_key', 'csrf_token'];
    $filtered = [];
    foreach ($data as $key => $val) {
        if (in_array((string) $key, $sensitiveKeys, true) || is_array($val)) {
            continue;
        }
        $filtered[(string) $key] = (string) $val;
    }
    $_SESSION['old_input'] = $filtered;
}

/**
 * Retrieve an old input value (and clear on final read via clear_old_input()).
 */
function old(string $key, string $default = ''): string
{
    $oldData = $_SESSION['old_input'] ?? [];
    if (is_array($oldData) && array_key_exists($key, $oldData)) {
        return (string) $oldData[$key];
    }
    return $default;
}

/**
 * Clear stored old form input after rendering the form.
 */
function clear_old_input(): void
{
    unset($_SESSION['old_input']);
}

start_secure_session();
