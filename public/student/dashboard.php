<?php
/**
 * SkillBridge Campus - Student Dashboard
 *
 * Displays summary counts and recent activity for the logged-in student.
 * Students with zero skill listings can still browse and request Open Learning freely.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

$student = require_student();
$userId = (int) $student['user_id'];
$conn = db();

// 1. Active skill listings owned by this student
$listingsRow = db_fetch_one(
    $conn,
    "SELECT COUNT(*) AS cnt
     FROM student_skill_listings
     WHERE user_id = ? AND status = 'Active'",
    'i',
    [$userId]
);
$activeListingsCount = $listingsRow ? (int) $listingsRow['cnt'] : 0;

// 2. Pending requests (outgoing + incoming combined, plus individual breakdown)
$pendingOutgoingRow = db_fetch_one(
    $conn,
    "SELECT COUNT(*) AS cnt
     FROM learning_requests
     WHERE requester_id = ? AND status = 'Pending'",
    'i',
    [$userId]
);
$pendingOutgoingCount = $pendingOutgoingRow ? (int) $pendingOutgoingRow['cnt'] : 0;

$pendingIncomingRow = db_fetch_one(
    $conn,
    "SELECT COUNT(*) AS cnt
     FROM learning_requests lr
     INNER JOIN student_skill_listings ssl_req ON ssl_req.listing_id = lr.listing_id
     WHERE ssl_req.user_id = ? AND lr.status = 'Pending'",
    'i',
    [$userId]
);
$pendingIncomingCount = $pendingIncomingRow ? (int) $pendingIncomingRow['cnt'] : 0;
$pendingTotalCount = $pendingOutgoingCount + $pendingIncomingCount;

// 3. Accepted / In Progress learning arrangements (as learner or provider)
$activeArrangementsRow = db_fetch_one(
    $conn,
    "SELECT COUNT(*) AS cnt
     FROM learning_requests lr
     INNER JOIN student_skill_listings ssl_req ON ssl_req.listing_id = lr.listing_id
     WHERE (lr.requester_id = ? OR ssl_req.user_id = ?)
       AND lr.status IN ('Accepted', 'In Progress')",
    'ii',
    [$userId, $userId]
);
$activeArrangementsCount = $activeArrangementsRow ? (int) $activeArrangementsRow['cnt'] : 0;

// 4. Upcoming sessions count & list
$upcomingSessionsRow = db_fetch_one(
    $conn,
    "SELECT COUNT(*) AS cnt
     FROM learning_sessions ls
     INNER JOIN learning_requests lr ON lr.request_id = ls.request_id
     INNER JOIN student_skill_listings ssl_req ON ssl_req.listing_id = lr.listing_id
     WHERE (lr.requester_id = ? OR ssl_req.user_id = ?)
       AND ls.session_status IN ('Scheduled', 'In Progress')
       AND ls.session_date >= CURDATE()",
    'ii',
    [$userId, $userId]
);
$upcomingSessionsCount = $upcomingSessionsRow ? (int) $upcomingSessionsRow['cnt'] : 0;

$upcomingSessions = db_fetch_all(
    $conn,
    "SELECT ls.session_id, ls.request_id, ls.session_date, ls.start_time, ls.end_time,
            ls.session_mode, ls.session_status, s.skill_name,
            CASE WHEN lr.requester_id = ? THEN 'Learner' ELSE 'Provider' END AS my_role,
            CASE WHEN lr.requester_id = ? THEN provider_u.full_name ELSE requester_u.full_name END AS partner_name
     FROM learning_sessions ls
     INNER JOIN learning_requests lr ON lr.request_id = ls.request_id
     INNER JOIN student_skill_listings ssl_req ON ssl_req.listing_id = lr.listing_id
     INNER JOIN skills s ON s.skill_id = ssl_req.skill_id
     INNER JOIN users provider_u ON provider_u.user_id = ssl_req.user_id
     INNER JOIN users requester_u ON requester_u.user_id = lr.requester_id
     WHERE (lr.requester_id = ? OR ssl_req.user_id = ?)
       AND ls.session_status IN ('Scheduled', 'In Progress')
     ORDER BY ls.session_date ASC, ls.start_time ASC
     LIMIT 5",
    'iiii',
    [$userId, $userId, $userId, $userId]
);

// 5. Unread notifications count & recent notifications
$unreadNotificationsCount = count_unread_notifications($userId);
$recentNotifications = db_fetch_all(
    $conn,
    'SELECT notification_id, message, notification_type, is_read, created_at
     FROM notifications
     WHERE user_id = ?
     ORDER BY created_at DESC, notification_id DESC
     LIMIT 5',
    'i',
    [$userId]
);

$pageTitle = 'Student Dashboard';
$activeNav = 'dashboard';
require_once dirname(__DIR__, 2) . '/includes/header.php';
?>

<div class="main-header">
    <div>
        <h1>Welcome, <?= e($student['full_name']) ?></h1>
        <p class="muted" style="margin: 0.25rem 0 0;">
            <?= e($student['department']) ?> &middot; <?= e($student['level']) ?>
        </p>
    </div>
    <div style="display: flex; gap: 0.6rem; flex-wrap: wrap;">
        <a class="btn btn-primary" href="<?= e(app_url('browse.php')) ?>">Browse Skills (Open Learning)</a>
        <a class="btn btn-secondary" href="<?= e(app_url('student/listing_form.php')) ?>">Offer a Skill</a>
    </div>
</div>

<section class="grid grid-4" aria-label="Activity summary" style="margin-bottom: 1.5rem;">
    <div class="stat-card">
        <div class="stat-label">Active Skill Listings</div>
        <div class="stat-value"><?= e((string) $activeListingsCount) ?></div>
        <a href="<?= e(app_url('student/my_listings.php')) ?>" style="font-size: 0.85rem;">Manage listings</a>
    </div>

    <div class="stat-card">
        <div class="stat-label">Pending Requests</div>
        <div class="stat-value"><?= e((string) $pendingTotalCount) ?></div>
        <span class="muted" style="font-size: 0.84rem;">
            <?= e((string) $pendingOutgoingCount) ?> outgoing &middot; <?= e((string) $pendingIncomingCount) ?> incoming
        </span>
    </div>

    <div class="stat-card">
        <div class="stat-label">Active Arrangements</div>
        <div class="stat-value"><?= e((string) $activeArrangementsCount) ?></div>
        <span class="muted" style="font-size: 0.84rem;">Accepted or In Progress</span>
    </div>

    <div class="stat-card">
        <div class="stat-label">Upcoming Sessions</div>
        <div class="stat-value"><?= e((string) $upcomingSessionsCount) ?></div>
        <a href="<?= e(app_url('student/sessions.php')) ?>" style="font-size: 0.85rem;">
            View sessions &middot; <?= e((string) $unreadNotificationsCount) ?> unread alert(s)
        </a>
    </div>
</section>

<?php if ($activeListingsCount === 0): ?>
    <section class="alert alert-info" role="note">
        <div class="alert-body">
            <strong>Learning without offering a skill?</strong> You do not need any skill listing to learn on <?= e(APP_NAME) ?>.
            Browse available skills and submit an <strong>Open Learning</strong> request anytime, or create a skill listing later if you decide to teach.
        </div>
    </section>
<?php endif; ?>

<div class="grid grid-2">
    <section class="card">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.85rem;">
            
            <h2 class="card-title" style="margin: 0;">
                <i class="bx bx-reading" style="font-size: 1.7rem; vertical-align: middle; margin-right: 0.35rem;"></i>
                Upcoming Learning Sessions
            </h2>
            <a href="<?= e(app_url('student/sessions.php')) ?>" style="font-size: 0.9rem;">View all</a>
        </div>

        <?php if ($upcomingSessions === []): ?>
            <div class="empty-state">
                <p style="margin: 0 0 0.75rem;">No scheduled learning sessions yet.</p>
                <a class="btn btn-secondary btn-sm" href="<?= e(app_url('browse.php')) ?>">Discover Skills to Learn</a>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Skill</th>
                            <th>Partner</th>
                            <th>Date &amp; Time</th>
                            <th>Mode</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($upcomingSessions as $sess): ?>
                            <tr>
                                <td>
                                    <strong><?= e($sess['skill_name']) ?></strong><br>
                                    <span class="badge"><?= e($sess['my_role']) ?></span>
                                </td>
                                <td><?= e($sess['partner_name']) ?></td>
                                <td>
                                    <?= e($sess['session_date']) ?><br>
                                    <small class="muted">
                                        <?= e(substr((string) $sess['start_time'], 0, 5)) ?>&ndash;<?= e(substr((string) $sess['end_time'], 0, 5)) ?>
                                    </small>
                                </td>
                                <td>
                                    <span class="badge badge-info"><?= e($sess['session_mode']) ?></span>
                                </td>
                                <td>
                                    <a class="btn btn-secondary btn-sm" href="<?= e(app_url('student/session_details.php?id=' . (int) $sess['session_id'])) ?>">Manage</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <section class="card">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.85rem;">
            <h2 class="card-title" style="margin: 0;">
                <i class="bx bx-bell" style="font-size: 1.4rem; vertical-align: middle; margin-right: 0.35rem;"></i>
                Recent Notifications
                <?php if ($unreadNotificationsCount > 0): ?>
                    <span class="badge badge-warning"><?= e((string) $unreadNotificationsCount) ?> unread</span>
                <?php endif; ?>
            </h2>
            <a href="<?= e(app_url('student/notifications.php')) ?>" style="font-size: 0.9rem;">View all</a>
        </div>

        <?php if ($recentNotifications === []): ?>
            <div class="empty-state">
                <p style="margin: 0;">No notifications yet.</p>
            </div>
        <?php else: ?>
            <ul style="list-style: none; padding: 0; margin: 0; display: flex; flex-direction: column; gap: 0.65rem;">
                <?php foreach ($recentNotifications as $notif): ?>
                    <li style="padding: 0.7rem 0.85rem; border: 1px solid var(--border); border-radius: 8px; background: <?= (int) $notif['is_read'] === 0 ? 'var(--info-bg)' : 'var(--surface-subtle)' ?>;">
                        <div style="display: flex; justify-content: space-between; gap: 0.5rem; margin-bottom: 0.25rem;">
                            <span class="badge"><?= e($notif['notification_type']) ?></span>
                            <small class="muted"><?= e($notif['created_at']) ?></small>
                        </div>
                        <div style="font-size: 0.92rem;"><?= e($notif['message']) ?></div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</div>

<section class="card">
    <h2 class="card-title">Quick Navigation</h2>
    <div style="display: flex; gap: 0.75rem; flex-wrap: wrap;">
        <a class="btn btn-secondary btn-sm" href="<?= e(app_url('student/outgoing_requests.php')) ?>">Outgoing Requests (<?= e((string) $pendingOutgoingCount) ?> pending)</a>
        <a class="btn btn-secondary btn-sm" href="<?= e(app_url('student/incoming_requests.php')) ?>">Incoming Requests (<?= e((string) $pendingIncomingCount) ?> pending)</a>
        <a class="btn btn-secondary btn-sm" href="<?= e(app_url('student/my_listings.php')) ?>">My Skill Listings</a>
        <a class="btn btn-secondary btn-sm" href="<?= e(app_url('student/profile.php')) ?>">Edit Profile &amp; Password</a>
        <a class="btn btn-secondary btn-sm" href="<?= e(app_url('student/report_user.php')) ?>">Report a User</a>
    </div>
</section>

<?php
require_once dirname(__DIR__, 2) . '/includes/footer.php';
