<?php
/**
 * SkillBridge Campus - Core Security, Validation, CSRF, Redirect & Rate-Limit Helpers
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/config.php';

/**
 * Escape output safely for HTML contexts to prevent XSS.
 */
function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Sanitize a URL for safe use in href/src attributes (allows only http, https, or root-relative paths).
 */
function safe_url(string $url): string
{
    $trimmed = trim($url);
    if ($trimmed === '') {
        return '#';
    }

    if (str_starts_with($trimmed, '/') && !str_starts_with($trimmed, '//')) {
        return $trimmed;
    }

    if (filter_var($trimmed, FILTER_VALIDATE_URL) !== false) {
        $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));
        if ($scheme === 'http' || $scheme === 'https') {
            return $trimmed;
        }
    }

    return '#';
}

/**
 * Build an application URL relative to APP_URL.
 */
function app_url(string $path = ''): string
{
    $clean = ltrim($path, '/');
    return $clean === '' ? APP_URL : APP_URL . '/' . $clean;
}

/**
 * Check whether a redirect target stays strictly within this application.
 */
function is_safe_redirect(string $target): bool
{
    $trimmed = trim($target);
    if ($trimmed === '' || str_contains($trimmed, "\r") || str_contains($trimmed, "\n")) {
        return false;
    }

    // Relative app path like "student/dashboard.php?tab=1" (no scheme, no protocol-relative //)
    if (!str_contains($trimmed, '://') && !str_starts_with($trimmed, '//')) {
        return true;
    }

    $appParts = parse_url(APP_URL);
    $targetParts = parse_url($trimmed);
    if ($appParts === false || $targetParts === false) {
        return false;
    }

    $sameScheme = strtolower($appParts['scheme'] ?? '') === strtolower($targetParts['scheme'] ?? '');
    $sameHost = strtolower($appParts['host'] ?? '') === strtolower($targetParts['host'] ?? '');
    $samePort = ($appParts['port'] ?? null) === ($targetParts['port'] ?? null);

    $appPath = rtrim($appParts['path'] ?? '', '/');
    $targetPath = $targetParts['path'] ?? '/';
    $withinBase = $appPath === '' || $targetPath === $appPath || str_starts_with($targetPath, $appPath . '/');

    return $sameScheme && $sameHost && $samePort && $withinBase;
}

/**
 * Redirect safely to an application path or validated same-origin URL.
 */
function redirect_to(string $path = 'index.php'): never
{
    $destination = $path;
    if (!str_contains($path, '://')) {
        $destination = app_url($path);
    } elseif (!is_safe_redirect($path)) {
        $destination = app_url('index.php');
    }

    header('Location: ' . $destination, true, 302);
    exit;
}

/**
 * Get or generate the current session's CSRF token.
 */
function csrf_token(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        throw new RuntimeException('Session must be active before generating a CSRF token.');
    }

    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

/**
 * Render a hidden CSRF token input field for HTML forms.
 */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

/**
 * Verify a submitted CSRF token against the session token in constant time.
 */
function csrf_verify(?string $submittedToken): bool
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return false;
    }

    $sessionToken = $_SESSION['csrf_token'] ?? '';
    if (!is_string($sessionToken) || $sessionToken === '' || !is_string($submittedToken) || $submittedToken === '') {
        return false;
    }

    return hash_equals($sessionToken, $submittedToken);
}

/**
 * Enforce POST method and valid CSRF token for state-changing requests.
 */
function require_valid_csrf(?string $redirectFallback = null): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        exit('Method Not Allowed.');
    }

    $token = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : null;
    if (!csrf_verify($token)) {
        if ($redirectFallback !== null && function_exists('set_flash')) {
            set_flash('error', 'Your form session expired or failed security verification. Please try again.');
            redirect_to($redirectFallback);
        }
        http_response_code(403);
        exit('Forbidden: Invalid or missing CSRF security token.');
    }
}

/**
 * Read and sanitize a string from POST data (strips null bytes and trims whitespace).
 */
function post_string(string $key, int $maxLength = 0): string
{
    $raw = $_POST[$key] ?? '';
    if (!is_string($raw)) {
        return '';
    }
    $clean = trim(str_replace("\0", '', $raw));
    if ($maxLength > 0 && mb_strlen($clean, 'UTF-8') > $maxLength) {
        $clean = mb_substr($clean, 0, $maxLength, 'UTF-8');
    }
    return $clean;
}

/**
 * Read and sanitize a string from GET query parameters.
 */
function get_string(string $key, int $maxLength = 0): string
{
    $raw = $_GET[$key] ?? '';
    if (!is_string($raw)) {
        return '';
    }
    $clean = trim(str_replace("\0", '', $raw));
    if ($maxLength > 0 && mb_strlen($clean, 'UTF-8') > $maxLength) {
        $clean = mb_substr($clean, 0, $maxLength, 'UTF-8');
    }
    return $clean;
}

/**
 * Read a positive integer from POST data, or return null if invalid.
 */
function post_int(string $key): ?int
{
    if (!isset($_POST[$key]) || is_array($_POST[$key])) {
        return null;
    }
    $val = filter_var(trim((string) $_POST[$key]), FILTER_VALIDATE_INT);
    return ($val !== false && $val > 0) ? (int) $val : null;
}

/**
 * Read a positive integer from GET query parameters, or return null if invalid.
 */
function get_int(string $key): ?int
{
    if (!isset($_GET[$key]) || is_array($_GET[$key])) {
        return null;
    }
    $val = filter_var(trim((string) $_GET[$key]), FILTER_VALIDATE_INT);
    return ($val !== false && $val > 0) ? (int) $val : null;
}

/**
 * Validate standard email syntax.
 */
function is_valid_email(string $email): bool
{
    return $email !== '' && strlen($email) <= 100 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

/**
 * Validate that an email matches one of the configured ALLOWED_EMAIL_DOMAIN entries.
 */
function is_allowed_university_email(string $email): bool
{
    if (!is_valid_email($email)) {
        return false;
    }

    $allowedDomains = sb_allowed_email_domains();
    if ($allowedDomains === []) {
        return false;
    }

    $atPos = strrpos($email, '@');
    if ($atPos === false) {
        return false;
    }

    $emailDomain = strtolower(substr($email, $atPos + 1));
    return in_array($emailDomain, $allowedDomains, true);
}

/**
 * Validate password complexity rules. Returns an array of error messages (empty if valid).
 *
 * @return array<int, string>
 */
function validate_password_strength(string $password, int $minLength = 8): array
{
    $errors = [];
    if (strlen($password) < $minLength) {
        $errors[] = sprintf('Password must be at least %d characters long.', $minLength);
    }
    if (strlen($password) > 128) {
        $errors[] = 'Password must not exceed 128 characters.';
    }
    if (preg_match('/[A-Za-z]/', $password) !== 1) {
        $errors[] = 'Password must include at least one letter.';
    }
    if (preg_match('/[0-9]/', $password) !== 1) {
        $errors[] = 'Password must include at least one number.';
    }
    return $errors;
}

/**
 * Validate an external HTTP/HTTPS URL (e.g., meeting links).
 */
function is_valid_http_url(string $url): bool
{
    if ($url === '' || strlen($url) > 255) {
        return false;
    }
    if (filter_var($url, FILTER_VALIDATE_URL) === false) {
        return false;
    }
    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
    return $scheme === 'http' || $scheme === 'https';
}

/**
 * Get the client IP address safely for rate limiting.
 */
function client_ip_address(): string
{
    $remote = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    return filter_var($remote, FILTER_VALIDATE_IP) !== false ? $remote : '0.0.0.0';
}

/**
 * Build the file path for a rate-limit bucket inside RATE_LIMIT_STORAGE_PATH.
 */
function rate_limit_file(string $scope, string $identifier): string
{
    $hash = hash('sha256', strtolower($scope) . '|' . strtolower(trim($identifier)));
    return RATE_LIMIT_STORAGE_PATH . DIRECTORY_SEPARATOR . $hash . '.json';
}

/**
 * Check whether an action is currently rate-limited.
 *
 * @return array{allowed: bool, remaining: int, retry_after: int}
 */
function rate_limit_check(string $scope, string $identifier, int $maxAttempts = 5, int $windowSeconds = 900): array
{
    $file = rate_limit_file($scope, $identifier);
    $now = time();

    if (!is_file($file)) {
        return ['allowed' => true, 'remaining' => $maxAttempts, 'retry_after' => 0];
    }

    $fp = fopen($file, 'c+');
    if ($fp === false) {
        return ['allowed' => true, 'remaining' => $maxAttempts, 'retry_after' => 0];
    }

    try {
        if (!flock($fp, LOCK_SH)) {
            return ['allowed' => true, 'remaining' => $maxAttempts, 'retry_after' => 0];
        }
        $raw = stream_get_contents($fp);
        flock($fp, LOCK_UN);
    } finally {
        fclose($fp);
    }

    $attempts = json_decode($raw ?: '[]', true);
    if (!is_array($attempts)) {
        $attempts = [];
    }

    $recent = array_values(array_filter(
        $attempts,
        static fn ($ts): bool => is_int($ts) && ($now - $ts) < $windowSeconds
    ));

    $count = count($recent);
    if ($count >= $maxAttempts) {
        $oldest = min($recent);
        $retryAfter = max(1, $windowSeconds - ($now - $oldest));
        return ['allowed' => false, 'remaining' => 0, 'retry_after' => $retryAfter];
    }

    return [
        'allowed' => true,
        'remaining' => max(0, $maxAttempts - $count),
        'retry_after' => 0,
    ];
}

/**
 * Record a failed attempt in a file-locked rate-limit bucket.
 */
function rate_limit_record_failure(string $scope, string $identifier, int $windowSeconds = 900): void
{
    $file = rate_limit_file($scope, $identifier);
    $now = time();

    $fp = fopen($file, 'c+');
    if ($fp === false) {
        return;
    }

    try {
        if (!flock($fp, LOCK_EX)) {
            return;
        }
        $raw = stream_get_contents($fp);
        $attempts = json_decode($raw ?: '[]', true);
        if (!is_array($attempts)) {
            $attempts = [];
        }

        $recent = array_values(array_filter(
            $attempts,
            static fn ($ts): bool => is_int($ts) && ($now - $ts) < $windowSeconds
        ));
        $recent[] = $now;

        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, (string) json_encode($recent));
        fflush($fp);
        flock($fp, LOCK_UN);
    } finally {
        fclose($fp);
    }
}

/**
 * Clear rate-limit history after a successful authentication.
 */
function rate_limit_clear(string $scope, string $identifier): void
{
    $file = rate_limit_file($scope, $identifier);
    if (is_file($file)) {
        @unlink($file);
    }
}

/**
 * Render an accessible list of validation errors.
 *
 * @param array<int, string> $errors
 */
function render_validation_errors(array $errors): string
{
    if ($errors === []) {
        return '';
    }

    $html = '<div class="alert alert-error" role="alert">';
    $html .= '<strong>Please correct the following:</strong>';
    $html .= '<ul class="alert-list">';
    foreach ($errors as $err) {
        $html .= '<li>' . e($err) . '</li>';
    }
    $html .= '</ul></div>';
    return $html;
}
