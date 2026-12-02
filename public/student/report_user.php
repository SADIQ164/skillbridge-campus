<?php
/**
 * SkillBridge Campus - Report a Student for Misconduct or Policy Violations
 *
 * Allows authenticated students to report another active student account.
 * Self-reports and reports against non-student accounts are blocked.
 * Submitted reports are queued for administrator investigation and notify admins.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/notifications.php';

$student = require_student();
$userId = (int) $student['user_id'];
$conn = db();

$allowedReasons = [
    'No-Show / Repeated Unreliability',
    'Inappropriate Conduct or Harassment',
    'Misleading or Spam Skill Listing',
    'Off-Platform Payment Solicitation',
    'Academic Integrity Violation',
    'Other Safety or Policy Concern',
];

$preselectedUserId = get_int('user_id');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post_int('reported_user_id') !== null) {
    $preselectedUserId = post_int('reported_user_id');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fallback = 'student/report_user.php' . ($preselectedUserId !== null ? '?user_id=' . $preselectedUserId : '');
    require_valid_csrf($fallback);

    $reportedUserId = post_int('reported_user_id');
    $reason = post_string('reason', 100);
    $description = post_string('description', 2000);

    $errors = [];
    if ($reportedUserId === null) {
        $errors[] = 'Please select the student you are reporting.';
    } elseif ($reportedUserId === $userId) {
        $errors[] = 'You cannot submit a report against your own account.';
    }

    if (!in_array($reason, $allowedReasons, true)) {
        $errors[] = 'Please choose a valid reason category.';
    }

    if ($description === '' || mb_strlen($description, 'UTF-8') < 10) {
        $errors[] = 'Please provide at least 10 characters describing what occurred.';
    }

    $rateStatus = rate_limit_check('report_user', 'user:' . $userId, 10, 3600);
    if (!$rateStatus['allowed']) {
        $errors[] = sprintf(
            'You have submitted several reports recently. Please wait %d minute(s) before submitting another.',
            (int) ceil($rateStatus['retry_after'] / 60)
        );
    }

    if ($errors !== []) {
        set_old_input($_POST);
        set_validation_errors($errors);
        redirect_to($fallback);
    }

    try {
        db_transaction(static function (mysqli $conn) use (
            $userId,
            $reportedUserId,
            $reason,
            $description,
            $student
        ): void {
            $targetUser = db_fetch_one(
                $conn,
                "SELECT user_id, full_name, role, account_status
                 FROM users
                 WHERE user_id = ?
                 LIMIT 1",
                'i',
                [$reportedUserId]
            );

            if ($targetUser === null || $targetUser['role'] !== 'Student') {
                throw new RuntimeException('INVALID_TARGET');
            }

            if ((int) $targetUser['user_id'] === $userId) {
                throw new RuntimeException('SELF_REPORT');
            }

            $stmt = db_exec(
                $conn,
                "INSERT INTO user_reports (reporter_id, reported_user_id, reason, description, status)
                 VALUES (?, ?, ?, ?, 'Pending')",
                'iiss',
                [$userId, $reportedUserId, $reason, $description]
            );
            $stmt->close();

            $notifMsg = sprintf(
                '%s submitted a misconduct report (%s) regarding %s.',
                (string) $student['full_name'],
                $reason,
                (string) $targetUser['full_name']
            );
            notify_active_admins(
                $conn,
                $notifMsg,
                'User Report Submitted',
                'New Student Misconduct Report',
                'admin/reports.php?status=Pending'
            );
        });

        rate_limit_record_failure('report_user', 'user:' . $userId, 3600);
        clear_old_input();
        set_flash('success', 'Your report has been submitted to platform administrators for review.');
        redirect_to('student/report_user.php');
    } catch (RuntimeException $e) {
        set_old_input($_POST);
        if ($e->getMessage() === 'SELF_REPORT') {
            set_flash('error', 'You cannot report your own account.');
        } else {
            set_flash('error', 'The selected student account could not be reported.');
        }
        redirect_to($fallback);
    }
}

$reportableStudents = db_fetch_all(
    $conn,
    "SELECT user_id, full_name, department, level
     FROM users
     WHERE role = 'Student'
       AND account_status = 'Active'
       AND user_id <> ?
     ORDER BY full_name ASC",
    'i',
    [$userId]
);

$myReports = db_fetch_all(
    $conn,
    'SELECT ur.report_id, ur.reason, ur.description, ur.status, ur.created_at, ur.updated_at,
            u.full_name AS reported_name
     FROM user_reports ur
     INNER JOIN users u ON u.user_id = ur.reported_user_id
     WHERE ur.reporter_id = ?
     ORDER BY ur.created_at DESC, ur.report_id DESC',
    'i',
    [$userId]
);

$pageTitle = 'Report a User';
$activeNav = 'dashboard';
require_once dirname(__DIR__, 2) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1>Report a User</h1>
        <p class="muted" style="margin: 0.25rem 0 0;">
            Report misconduct, repeated no-shows, or policy violations confidentially to university administrators.
        </p>
    </div>
    <a class="btn btn-secondary" href="<?= e(app_url('student/dashboard.php')) ?>">Back to Dashboard</a>
</div>

<div class="grid grid-2">
    <section class="card">
        <h2 class="card-title">Submit Misconduct Report</h2>
        <form method="post" action="<?= e(app_url('student/report_user.php')) ?>" novalidate>
            <?= csrf_field() ?>

            <div class="form-group">
                <label for="reported_user_id">Student to Report</label>
                <select id="reported_user_id" name="reported_user_id" class="form-control" required>
                    <option value="">Select a student...</option>
                    <?php
                    $selectedTarget = (int) old('reported_user_id', (string) ($preselectedUserId ?? 0));
                    foreach ($reportableStudents as $rs):
                    ?>
                        <option value="<?= e((string) $rs['user_id']) ?>" <?= $selectedTarget === (int) $rs['user_id'] ? 'selected' : '' ?>>
                            <?= e((string) $rs['full_name'] . (!empty($rs['department']) ? ' (' . (string) $rs['department'] . ')' : '')) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label for="reason">Reason Category</label>
                <?php $selectedReason = old('reason'); ?>
                <select id="reason" name="reason" class="form-control" required>
                    <option value="">Select reason...</option>
                    <?php foreach ($allowedReasons as $rOption): ?>
                        <option value="<?= e($rOption) ?>" <?= $selectedReason === $rOption ? 'selected' : '' ?>>
                            <?= e($rOption) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label for="description">Incident Details</label>
                <textarea
                    id="description"
                    name="description"
                    class="form-control"
                    rows="5"
                    maxlength="2000"
                    required
                    placeholder="Include relevant dates, session context, and specific policy concerns..."
                ><?= e(old('description')) ?></textarea>
            </div>

            <button type="submit" class="btn btn-danger">Submit Report</button>
        </form>
    </section>

    <section class="card">
        <h2 class="card-title">My Submitted Reports (<?= e((string) count($myReports)) ?>)</h2>
        <?php if ($myReports === []): ?>
            <div class="empty-state">
                <p style="margin: 0;">You have not submitted any user reports.</p>
            </div>
        <?php else: ?>
            <div style="display: flex; flex-direction: column; gap: 0.75rem;">
                <?php foreach ($myReports as $rep): ?>
                    <?php
                    $repStatus = (string) $rep['status'];
                    $repBadge = match ($repStatus) {
                        'Resolved'     => 'badge-success',
                        'Under Review' => 'badge-info',
                        'Pending'      => 'badge-warning',
                        'Dismissed'    => '',
                        default        => '',
                    };
                    ?>
                    <div style="padding: 0.85rem 0.95rem; border: 1px solid var(--border); border-radius: 8px; background: var(--surface-subtle);">
                        <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.5rem; margin-bottom: 0.35rem;">
                            <strong><?= e($rep['reported_name']) ?></strong>
                            <span class="badge <?= e($repBadge) ?>"><?= e($repStatus) ?></span>
                        </div>
                        <div style="font-size: 0.9rem; margin-bottom: 0.25rem;">
                            <strong>Reason:</strong> <?= e($rep['reason']) ?>
                        </div>
                        <p style="margin: 0 0 0.35rem; font-size: 0.9rem;"><?= e($rep['description']) ?></p>
                        <small class="muted">
                            Submitted: <?= e($rep['created_at']) ?>
                            <?php if (!empty($rep['updated_at'])): ?>
                                &middot; Updated: <?= e($rep['updated_at']) ?>
                            <?php endif; ?>
                        </small>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</div>

<?php
clear_old_input();
require_once dirname(__DIR__, 2) . '/includes/footer.php';
