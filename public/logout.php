<?php
/**
 * SkillBridge Campus - CSRF-Protected Logout Endpoint (POST only)
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth.php';

require_valid_csrf('index.php');

$role = current_user_role();
auth_logout_user();
set_flash('success', 'You have been logged out securely.');

if ($role === 'Administrator') {
    redirect_to('admin/login.php');
}

redirect_to('login.php');
