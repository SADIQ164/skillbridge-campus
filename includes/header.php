<?php
/**
 * SkillBridge Campus - Shared Responsive HTML5 Header & Role-Aware Navigation
 *
 * Optional variables supported before including this file:
 * - $pageTitle (string): Page title prefix.
 * - $activeNav (string): Identifier for highlighting the active nav link.
 */

declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$authUser = current_user();
$authRole = $authUser['role'] ?? null;
$unreadCount = $authUser !== null ? count_unread_notifications((int) $authUser['user_id']) : 0;
$flashes = get_flashes();
$validationErrors = get_validation_errors();
$resolvedTitle = isset($pageTitle) && trim((string) $pageTitle) !== ''
    ? trim((string) $pageTitle) . ' | ' . APP_NAME
    : APP_NAME;
$currentNav = isset($activeNav) ? (string) $activeNav : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($resolvedTitle) ?></title>
    <link rel="stylesheet" href="<?= e(app_url('css/style.css')) ?>">
    <!-- Basic Icons -->
<link href="https://cdn.boxicons.com/3.0.8/fonts/basic/boxicons.min.css" rel="stylesheet">
<!-- Filled Icons -->
<link href="https://cdn.boxicons.com/3.0.8/fonts/filled/boxicons-filled.min.css" rel="stylesheet">
<!-- Brand Icons -->
<link href="https://cdn.boxicons.com/3.0.8/fonts/brands/boxicons-brands.min.css" rel="stylesheet">
</head>
<body>
<a class="skip-link" href="#main-content">Skip to main content</a>

<header class="site-header">
    <div class="container header-inner">
        <a class="brand" href="<?= e(app_url($authRole === 'Administrator' ? 'admin/dashboard.php' : ($authRole === 'Student' ? 'student/dashboard.php' : 'index.php'))) ?>">
            <span class="brand-mark" aria-hidden="true">SB</span>
            <span class="brand-text">
                <strong><?= e(APP_NAME) ?></strong>
                <small><?= $authRole === 'Administrator' ? 'Administration Console' : 'Campus Peer Learning' ?></small>
            </span>
        </a>

        <button
            type="button"
            class="nav-toggle"
            id="nav-toggle"
            aria-expanded="false"
            aria-controls="primary-nav"
            aria-label="Toggle navigation menu"
        >
            <span></span>
            <span></span>
            <span></span>
        </button>

        <nav class="primary-nav" id="primary-nav" aria-label="Primary Navigation">
            <?php if ($authRole === 'Administrator'): ?>
                <ul class="nav-list">
                    <li><a class="<?= $currentNav === 'admin_dashboard' ? 'is-active' : '' ?>" href="<?= e(app_url('admin/dashboard.php')) ?>">Dashboard</a></li>
                    <li><a class="<?= $currentNav === 'admin_students' ? 'is-active' : '' ?>" href="<?= e(app_url('admin/students.php')) ?>">Students</a></li>
                    <li><a class="<?= $currentNav === 'admin_categories' ? 'is-active' : '' ?>" href="<?= e(app_url('admin/categories.php')) ?>">Categories</a></li>
                    <li><a class="<?= $currentNav === 'admin_listings' ? 'is-active' : '' ?>" href="<?= e(app_url('admin/listings.php')) ?>">Listings</a></li>
                    <li><a class="<?= $currentNav === 'admin_verifications' ? 'is-active' : '' ?>" href="<?= e(app_url('admin/verifications.php')) ?>">Verifications</a></li>
                    <li><a class="<?= $currentNav === 'admin_learning' ? 'is-active' : '' ?>" href="<?= e(app_url('admin/learning_monitor.php')) ?>">Activity</a></li>
                    <li><a class="<?= $currentNav === 'admin_reports' ? 'is-active' : '' ?>" href="<?= e(app_url('admin/reports.php')) ?>">Reports</a></li>
                </ul>
                <div class="nav-actions">
                    <span class="user-badge" title="Signed in as Administrator"><?= e($authUser['full_name']) ?> (Admin)</span>
                    <form method="post" action="<?= e(app_url('logout.php')) ?>" class="inline-form">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-outline btn-sm">Logout</button>
                    </form>
                </div>

            <?php elseif ($authRole === 'Student'): ?>
                <ul class="nav-list">
                    <li><a class="<?= $currentNav === 'dashboard' ? 'is-active' : '' ?>" href="<?= e(app_url('student/dashboard.php')) ?>">Dashboard</a></li>
                    <li><a class="<?= $currentNav === 'browse' ? 'is-active' : '' ?>" href="<?= e(app_url('browse.php')) ?>">Browse Skills</a></li>
                    <li><a class="<?= $currentNav === 'my_listings' ? 'is-active' : '' ?>" href="<?= e(app_url('student/my_listings.php')) ?>">My Skills</a></li>
                    <li><a class="<?= $currentNav === 'outgoing_requests' ? 'is-active' : '' ?>" href="<?= e(app_url('student/outgoing_requests.php')) ?>">My Requests</a></li>
                    <li><a class="<?= $currentNav === 'incoming_requests' ? 'is-active' : '' ?>" href="<?= e(app_url('student/incoming_requests.php')) ?>">Incoming</a></li>
                    <li><a class="<?= $currentNav === 'sessions' ? 'is-active' : '' ?>" href="<?= e(app_url('student/sessions.php')) ?>">Sessions</a></li>
                    <li>
                        <a class="<?= $currentNav === 'notifications' ? 'is-active' : '' ?>" href="<?= e(app_url('student/notifications.php')) ?>">
                            Alerts
                            <?php if ($unreadCount > 0): ?>
                                <span class="count-pill" aria-label="<?= e((string) $unreadCount) ?> unread notifications"><?= e((string) $unreadCount) ?></span>
                            <?php endif; ?>
                        </a>
                    </li>
                    <li><a class="<?= $currentNav === 'profile' ? 'is-active' : '' ?>" href="<?= e(app_url('student/profile.php')) ?>">Profile</a></li>
                </ul>
                <div class="nav-actions">
                    <span class="user-badge"><?= e($authUser['full_name']) ?></span>
                    <form method="post" action="<?= e(app_url('logout.php')) ?>" class="inline-form">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-outline btn-sm"><i class="bx bx-arrow-out-right-square-half"></i>Logout</button>
                    </form>
                </div>

            <?php else: ?>
                <ul class="nav-list">
                    <li><a class="<?= $currentNav === 'home' ? 'is-active' : '' ?>" href="<?= e(app_url('index.php')) ?>">Home</a></li>
                    <li><a class="<?= $currentNav === 'browse' ? 'is-active' : '' ?>" href="<?= e(app_url('browse.php')) ?>">Browse Skills</a></li>
                </ul>
                <div class="nav-actions">
                    <a class="btn btn-outline btn-sm <?= $currentNav === 'login' ? 'is-active' : '' ?>" href="<?= e(app_url('login.php')) ?>">Student Login</a>
                    <a class="btn btn-primary btn-sm <?= $currentNav === 'register' ? 'is-active' : '' ?>" href="<?= e(app_url('register.php')) ?>">Register</a>
                </div>
            <?php endif; ?>
        </nav>
    </div>
</header>

<main id="main-content" class="site-main">
    <div class="container">
        <?php if ($flashes !== []): ?>
            <div class="flash-stack" aria-live="polite">
                <?php foreach ($flashes as $flash): ?>
                    <div class="alert alert-<?= e($flash['type']) ?>" role="alert">
                        <div class="alert-body"><?= e($flash['message']) ?></div>
                        <button type="button" class="alert-close" aria-label="Dismiss message">&times;</button>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($validationErrors !== []): ?>
            <?= render_validation_errors($validationErrors) ?>
        <?php endif; ?>
