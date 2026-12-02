<?php
/**
 * SkillBridge Campus - Authentication & Role-Based Access Control (RBAC) Helpers
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';
require_once __DIR__ . '/session.php';

/**
 * Return the currently authenticated user row from MySQL, verifying that the
 * account still exists and has account_status = 'Active'.
 *
 * @return array<string, mixed>|null
 */
function current_user(bool $refresh = false): ?array
{
    static $cachedUser = null;
    static $loaded = false;

    if ($loaded && !$refresh) {
        return $cachedUser;
    }

    $userId = $_SESSION['user_id'] ?? null;
    if (!is_int($userId) || $userId <= 0) {
        $cachedUser = null;
        $loaded = true;
        return null;
    }

    $conn = db();
    $user = db_fetch_one(
        $conn,
        'SELECT user_id, student_id, full_name, email, phone, department, level, role, account_status, created_at
         FROM users
         WHERE user_id = ?
         LIMIT 1',
        'i',
        [$userId]
    );

    if ($user === null || ($user['account_status'] ?? '') !== 'Active') {
        unset($_SESSION['user_id'], $_SESSION['user_role'], $_SESSION['user_name']);
        $cachedUser = null;
        $loaded = true;

        if ($user !== null) {
            set_flash('error', 'Your account is currently ' . strtolower((string) $user['account_status']) . '. Please contact an administrator.');
        }
        return null;
    }

    $_SESSION['user_role'] = $user['role'];
    $_SESSION['user_name'] = $user['full_name'];
    $cachedUser = $user;
    $loaded = true;

    return $cachedUser;
}

/**
 * Check if a user is currently logged in with an Active account.
 */
function is_logged_in(): bool
{
    return current_user() !== null;
}

/**
 * Return the authenticated user's ID or null.
 */
function current_user_id(): ?int
{
    $user = current_user();
    return $user !== null ? (int) $user['user_id'] : null;
}

/**
 * Return the authenticated user's role ('Student' or 'Administrator') or null.
 */
function current_user_role(): ?string
{
    $user = current_user();
    return $user !== null ? (string) $user['role'] : null;
}

/**
 * Check if the authenticated user is a Student.
 */
function is_student(): bool
{
    return current_user_role() === 'Student';
}

/**
 * Check if the authenticated user is an Administrator.
 */
function is_admin(): bool
{
    return current_user_role() === 'Administrator';
}

/**
 * Establish an authenticated session for a verified user record.
 *
 * @param array<string, mixed> $user
 */
function auth_login_user(array $user): void
{
    regenerate_session_on_login();
    $_SESSION['user_id'] = (int) $user['user_id'];
    $_SESSION['user_role'] = (string) $user['role'];
    $_SESSION['user_name'] = (string) $user['full_name'];
    current_user(true);
}

/**
 * Log out the current user and end their session cleanly.
 */
function auth_logout_user(): void
{
    destroy_secure_session();
    start_secure_session();
}

/**
 * Require an authenticated user (Student or Administrator).
 *
 * @return array<string, mixed>
 */
function require_login(string $loginPath = 'login.php'): array
{
    $user = current_user();
    if ($user === null) {
        set_flash('warning', 'Please log in to access this page.');
        redirect_to($loginPath);
    }
    return $user;
}

/**
 * Require an authenticated, Active Student account.
 *
 * @return array<string, mixed>
 */
function require_student(): array
{
    $user = require_login('login.php');
    if (($user['role'] ?? '') !== 'Student') {
        http_response_code(403);
        set_flash('error', 'Access denied. This section is restricted to student accounts.');
        redirect_to('admin/dashboard.php');
    }
    return $user;
}

/**
 * Require an authenticated, Active Administrator account.
 *
 * @return array<string, mixed>
 */
function require_admin(): array
{
    $user = current_user();
    if ($user === null) {
        set_flash('warning', 'Administrator authentication is required.');
        redirect_to('admin/login.php');
    }
    if (($user['role'] ?? '') !== 'Administrator') {
        http_response_code(403);
        set_flash('error', 'Access denied. Administrator authorization is required.');
        redirect_to('student/dashboard.php');
    }
    return $user;
}

/**
 * Redirect already-authenticated users away from guest-only pages (login/register).
 */
function require_guest(): void
{
    $user = current_user();
    if ($user !== null) {
        if (($user['role'] ?? '') === 'Administrator') {
            redirect_to('admin/dashboard.php');
        }
        redirect_to('student/dashboard.php');
    }
}

/**
 * Return whether at least one Administrator account exists in the database.
 */
function is_admin_bootstrapped(): bool
{
    $conn = db();
    $row = db_fetch_one(
        $conn,
        "SELECT user_id FROM users WHERE role = 'Administrator' LIMIT 1"
    );
    return $row !== null;
}

/**
 * Count unread in-app notifications for the specified user.
 */
function count_unread_notifications(int $userId): int
{
    $conn = db();
    $row = db_fetch_one(
        $conn,
        'SELECT COUNT(*) AS unread_count FROM notifications WHERE user_id = ? AND is_read = 0',
        'i',
        [$userId]
    );
    return $row !== null ? (int) $row['unread_count'] : 0;
}
