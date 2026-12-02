<?php
/**
 * SkillBridge Campus - Student Notifications Center
 *
 * Displays all in-app notifications for requests, sessions, reviews,
 * optional verifications, and administrative notices, with mark-read controls.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

$student = require_student();
$userId = (int) $student['user_id'];
$conn = db();

$filter = get_string('filter', 20);
if (!in_array($filter, ['all', 'unread'], true)) {
    $filter = 'all';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fallback = 'student/notifications.php' . ($filter === 'unread' ? '?filter=unread' : '');
    require_valid_csrf($fallback);
    $action = post_string('action', 30);

    if ($action === 'mark_read') {
        $notificationId = post_int('notification_id');
        if ($notificationId !== null) {
            $stmt = db_exec(
                $conn,
                'UPDATE notifications SET is_read = 1 WHERE notification_id = ? AND user_id = ?',
                'ii',
                [$notificationId, $userId]
            );
            $stmt->close();
        }
        redirect_to($fallback);
    }

    if ($action === 'mark_all_read') {
        $stmt = db_exec(
            $conn,
            'UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0',
            'i',
            [$userId]
        );
        $stmt->close();

        set_flash('success', 'All notifications marked as read.');
        redirect_to($fallback);
    }

    set_flash('error', 'Invalid notification action.');
    redirect_to($fallback);
}

$sql = 'SELECT notification_id, message, notification_type, is_read, created_at
        FROM notifications
        WHERE user_id = ?';
if ($filter === 'unread') {
    $sql .= ' AND is_read = 0';
}
$sql .= ' ORDER BY created_at DESC, notification_id DESC LIMIT 100';

$notifications = db_fetch_all($conn, $sql, 'i', [$userId]);
$unreadTotal = count_unread_notifications($userId);

$pageTitle = 'Notifications';
$activeNav = 'notifications';
require_once dirname(__DIR__, 2) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1>Notifications</h1>
        <p class="muted" style="margin: 0.25rem 0 0;">
            <?= e((string) $unreadTotal) ?> unread notification(s).
        </p>
    </div>

    <div style="display: flex; gap: 0.6rem; flex-wrap: wrap;">
        <a class="btn <?= $filter === 'all' ? 'btn-primary' : 'btn-secondary' ?> btn-sm" href="<?= e(app_url('student/notifications.php?filter=all')) ?>">All</a>
        <a class="btn <?= $filter === 'unread' ? 'btn-primary' : 'btn-secondary' ?> btn-sm" href="<?= e(app_url('student/notifications.php?filter=unread')) ?>">Unread (<?= e((string) $unreadTotal) ?>)</a>
        <?php if ($unreadTotal > 0): ?>
            <form method="post" action="<?= e(app_url('student/notifications.php' . ($filter === 'unread' ? '?filter=unread' : ''))) ?>" class="inline-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="mark_all_read">
                <button type="submit" class="btn btn-secondary btn-sm">Mark All Read</button>
            </form>
        <?php endif; ?>
    </div>
</div>

<?php if ($notifications === []): ?>
    <section class="empty-state">
        <h2 style="margin-top: 0;"><?= $filter === 'unread' ? 'No unread notifications' : 'No notifications yet' ?></h2>
        <p>Updates about your learning requests, scheduled sessions, reviews, and verification status appear here.</p>
        <a class="btn btn-secondary" href="<?= e(app_url('student/dashboard.php')) ?>">Return to Dashboard</a>
    </section>
<?php else: ?>
    <section class="card">
        <div style="display: flex; flex-direction: column; gap: 0.75rem;">
            <?php foreach ($notifications as $notif): ?>
                <?php $isUnread = (int) $notif['is_read'] === 0; ?>
                <article style="display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; padding: 0.85rem 1rem; border: 1px solid var(--border); border-radius: 8px; background: <?= $isUnread ? 'var(--info-bg)' : 'var(--surface-subtle)' ?>;">
                    <div>
                        <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap; margin-bottom: 0.35rem;">
                            <span class="badge <?= $isUnread ? 'badge-info' : '' ?>"><?= e($notif['notification_type']) ?></span>
                            <?php if ($isUnread): ?>
                                <span class="badge badge-warning">Unread</span>
                            <?php endif; ?>
                            <small class="muted"><?= e($notif['created_at']) ?></small>
                        </div>
                        <div style="font-size: 0.95rem;"><?= e($notif['message']) ?></div>
                    </div>

                    <?php if ($isUnread): ?>
                        <form method="post" action="<?= e(app_url('student/notifications.php' . ($filter === 'unread' ? '?filter=unread' : ''))) ?>" class="inline-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="mark_read">
                            <input type="hidden" name="notification_id" value="<?= e((string) $notif['notification_id']) ?>">
                            <button type="submit" class="btn btn-secondary btn-sm">Mark Read</button>
                        </form>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>

<?php
require_once dirname(__DIR__, 2) . '/includes/footer.php';
