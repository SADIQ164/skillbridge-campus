<?php
/**
 * SkillBridge Campus - Administrator Dashboard
 *
 * Provides platform-wide statistics, moderation queues for skill verifications
 * and user reports, and administrator notifications.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

$admin = require_admin();
$adminId = (int) $admin['user_id'];
$conn = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf('admin/dashboard.php');
    $action = post_string('action', 30);

    if ($action === 'mark_read') {
        $notificationId = post_int('notification_id');
        if ($notificationId !== null) {
            $stmt = db_exec(
                $conn,
                'UPDATE notifications SET is_read = 1 WHERE notification_id = ? AND user_id = ?',
                'ii',
                [$notificationId, $adminId]
            );
            $stmt->close();
        }
        redirect_to('admin/dashboard.php');
    }

    if ($action === 'mark_all_read') {
        $stmt = db_exec(
            $conn,
            'UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0',
            'i',
            [$adminId]
        );
        $stmt->close();
        set_flash('success', 'All administrator alerts marked as read.');
        redirect_to('admin/dashboard.php');
    }

    redirect_to('admin/dashboard.php');
}

$studentStats = db_fetch_one(
    $conn,
    "SELECT COUNT(*) AS total_students,
            SUM(CASE WHEN account_status = 'Active' THEN 1 ELSE 0 END) AS active_students,
            SUM(CASE WHEN account_status = 'Suspended' THEN 1 ELSE 0 END) AS suspended_students
     FROM users
     WHERE role = 'Student'"
);

$catalogStats = db_fetch_one(
    $conn,
    "SELECT (SELECT COUNT(*) FROM skill_categories WHERE status = 'Active') AS active_categories,
            (SELECT COUNT(*) FROM skills WHERE status = 'Active') AS active_skills,
            (SELECT COUNT(*) FROM student_skill_listings WHERE status = 'Active') AS active_listings,
            (SELECT COUNT(*) FROM student_skill_listings WHERE status = 'Suspended') AS suspended_listings"
);

$learningStats = db_fetch_one(
    $conn,
    "SELECT (SELECT COUNT(*) FROM learning_requests WHERE status IN ('Pending', 'Accepted', 'In Progress')) AS active_requests,
            (SELECT COUNT(*) FROM learning_requests WHERE status = 'Completed') AS completed_requests,
            (SELECT COUNT(*) FROM learning_sessions WHERE session_status IN ('Scheduled', 'In Progress')) AS active_sessions,
            (SELECT COUNT(*) FROM learning_sessions WHERE session_status = 'Completed') AS completed_sessions"
);

$moderationStats = db_fetch_one(
    $conn,
    "SELECT (SELECT COUNT(*) FROM skill_verifications WHERE status = 'Pending') AS pending_verifications,
            (SELECT COUNT(*) FROM user_reports WHERE status IN ('Pending', 'Under Review')) AS open_reports"
);

$pendingVerifications = db_fetch_all(
    $conn,
    "SELECT sv.verification_id, sv.listing_id, sv.created_at,
            s.skill_name, u.full_name AS student_name
     FROM skill_verifications sv
     INNER JOIN student_skill_listings ssl_tbl ON ssl_tbl.listing_id = sv.listing_id
     INNER JOIN skills s ON s.skill_id = ssl_tbl.skill_id
     INNER JOIN users u ON u.user_id = ssl_tbl.user_id
     WHERE sv.status = 'Pending'
     ORDER BY sv.created_at ASC, sv.verification_id ASC
     LIMIT 5"
);

$openReports = db_fetch_all(
    $conn,
    "SELECT ur.report_id, ur.reason, ur.status, ur.created_at,
            rep.full_name AS reported_name
     FROM user_reports ur
     INNER JOIN users rep ON rep.user_id = ur.reported_user_id
     WHERE ur.status IN ('Pending', 'Under Review')
     ORDER BY FIELD(ur.status, 'Pending', 'Under Review'), ur.created_at ASC
     LIMIT 5"
);

$adminAlerts = db_fetch_all(
    $conn,
    'SELECT notification_id, message, notification_type, is_read, created_at
     FROM notifications
     WHERE user_id = ?
     ORDER BY is_read ASC, created_at DESC, notification_id DESC
     LIMIT 8',
    'i',
    [$adminId]
);

$unreadAlertsCount = count_unread_notifications($adminId);

$pageTitle = 'Admin Dashboard';
$activeNav = 'admin_dashboard';
require_once dirname(__DIR__, 2) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1>Administration Dashboard</h1>
        <p class="muted" style="margin: 0.25rem 0 0;">
            Signed in as <?= e($admin['full_name']) ?> &middot; Mail Mode: <strong><?= e(strtoupper(MAIL_MODE)) ?></strong>
        </p>
    </div>
    <div style="display: flex; gap: 0.6rem; flex-wrap: wrap;">
        <a class="btn btn-primary btn-sm" href="<?= e(app_url('admin/verifications.php?status=Pending')) ?>">
            Review Verifications (<?= e((string) ($moderationStats['pending_verifications'] ?? 0)) ?>)
        </a>
        <a class="btn btn-secondary btn-sm" href="<?= e(app_url('admin/reports.php?status=Pending')) ?>">
            Investigate Reports (<?= e((string) ($moderationStats['open_reports'] ?? 0)) ?>)
        </a>
    </div>
</div>

<section class="grid grid-4" aria-label="Platform statistics" style="margin-bottom: 1.5rem;">
    <div class="stat-card">
        <div class="stat-label">Students</div>
        <div class="stat-value"><?= e((string) ($studentStats['total_students'] ?? 0)) ?></div>
        <span class="muted" style="font-size: 0.84rem;">
            <?= e((string) ($studentStats['active_students'] ?? 0)) ?> active &middot; <?= e((string) ($studentStats['suspended_students'] ?? 0)) ?> suspended
        </span>
    </div>

    <div class="stat-card">
        <div class="stat-label">Catalog &amp; Offerings</div>
        <div class="stat-value"><?= e((string) ($catalogStats['active_listings'] ?? 0)) ?></div>
        <span class="muted" style="font-size: 0.84rem;">
            <?= e((string) ($catalogStats['active_categories'] ?? 0)) ?> categories &middot; <?= e((string) ($catalogStats['active_skills'] ?? 0)) ?> skills
        </span>
    </div>

    <div class="stat-card">
        <div class="stat-label">Learning Activity</div>
        <div class="stat-value"><?= e((string) ($learningStats['completed_sessions'] ?? 0)) ?></div>
        <span class="muted" style="font-size: 0.84rem;">
            completed sessions &middot; <?= e((string) ($learningStats['active_requests'] ?? 0)) ?> active requests
        </span>
    </div>

    <div class="stat-card">
        <div class="stat-label">Moderation Queue</div>
        <div class="stat-value">
            <?= e((string) (((int) ($moderationStats['pending_verifications'] ?? 0)) + ((int) ($moderationStats['open_reports'] ?? 0)))) ?>
        </div>
        <span class="muted" style="font-size: 0.84rem;">
            <?= e((string) ($moderationStats['pending_verifications'] ?? 0)) ?> verifications &middot; <?= e((string) ($moderationStats['open_reports'] ?? 0)) ?> open reports
        </span>
    </div>
</section>

<div class="grid grid-2">
    <section class="card">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.85rem;">
            <h2 class="card-title" style="margin: 0;">Pending Skill Verifications</h2>
            <a href="<?= e(app_url('admin/verifications.php?status=Pending')) ?>" style="font-size: 0.9rem;">View queue</a>
        </div>
        <?php if ($pendingVerifications === []): ?>
            <div class="empty-state">No pending verification requests.</div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Skill</th>
                            <th>Student</th>
                            <th>Submitted</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($pendingVerifications as $pv): ?>
                            <tr>
                                <td><strong><?= e($pv['skill_name']) ?></strong></td>
                                <td><?= e($pv['student_name']) ?></td>
                                <td><small class="muted"><?= e($pv['created_at']) ?></small></td>
                                <td><a class="btn btn-primary btn-sm" href="<?= e(app_url('admin/verifications.php?status=Pending')) ?>">Review</a></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <section class="card">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.85rem;">
            <h2 class="card-title" style="margin: 0;">Open Misconduct Reports</h2>
            <a href="<?= e(app_url('admin/reports.php')) ?>" style="font-size: 0.9rem;">View all</a>
        </div>
        <?php if ($openReports === []): ?>
            <div class="empty-state">No open user reports.</div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Reported Student</th>
                            <th>Reason</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($openReports as $rep): ?>
                            <tr>
                                <td><strong><?= e($rep['reported_name']) ?></strong></td>
                                <td><?= e($rep['reason']) ?></td>
                                <td><span class="badge badge-warning"><?= e($rep['status']) ?></span></td>
                                <td><a class="btn btn-primary btn-sm" href="<?= e(app_url('admin/reports.php')) ?>">Inspect</a></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</div>

<section class="card">
    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.5rem; margin-bottom: 0.85rem;">
        <h2 class="card-title" style="margin: 0;">
            Administrator Notifications
            <?php if ($unreadAlertsCount > 0): ?>
                <span class="badge badge-warning"><?= e((string) $unreadAlertsCount) ?> unread</span>
            <?php endif; ?>
        </h2>
        <?php if ($unreadAlertsCount > 0): ?>
            <form method="post" action="<?= e(app_url('admin/dashboard.php')) ?>" class="inline-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="mark_all_read">
                <button type="submit" class="btn btn-secondary btn-sm">Mark All Read</button>
            </form>
        <?php endif; ?>
    </div>

    <?php if ($adminAlerts === []): ?>
        <div class="empty-state">No administrator notifications yet.</div>
    <?php else: ?>
        <div style="display: flex; flex-direction: column; gap: 0.6rem;">
            <?php foreach ($adminAlerts as $alert): ?>
                <?php $unread = (int) $alert['is_read'] === 0; ?>
                <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; padding: 0.75rem 0.9rem; border: 1px solid var(--border); border-radius: 8px; background: <?= $unread ? 'var(--warning-bg)' : 'var(--surface-subtle)' ?>;">
                    <div>
                        <span class="badge <?= $unread ? 'badge-warning' : '' ?>"><?= e($alert['notification_type']) ?></span>
                        <small class="muted" style="margin-left: 0.4rem;"><?= e($alert['created_at']) ?></small>
                        <div style="margin-top: 0.3rem; font-size: 0.93rem;"><?= e($alert['message']) ?></div>
                    </div>
                    <?php if ($unread): ?>
                        <form method="post" action="<?= e(app_url('admin/dashboard.php')) ?>" class="inline-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="mark_read">
                            <input type="hidden" name="notification_id" value="<?= e((string) $alert['notification_id']) ?>">
                            <button type="submit" class="btn btn-secondary btn-sm">Mark Read</button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<?php
require_once dirname(__DIR__, 2) . '/includes/footer.php';
