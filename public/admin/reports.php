<?php
/**
 * SkillBridge Campus - Administrator Misconduct Reports Investigation
 *
 * Allows Administrators to review student misconduct reports, update status
 * (Pending, Under Review, Resolved, Dismissed), record reviewed_by, admin_notes,
 * and updated_at, and notify reporters of investigation outcomes.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/notifications.php';

$admin = require_admin();
$adminId = (int) $admin['user_id'];
$conn = db();

$statusFilter = get_string('status', 20);
$allowedStatuses = ['Pending', 'Under Review', 'Resolved', 'Dismissed'];
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = '';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fallback = 'admin/reports.php' . ($statusFilter !== '' ? '?status=' . urlencode($statusFilter) : '');
    require_valid_csrf($fallback);

    $reportId = post_int('report_id');
    $newStatus = post_string('status', 20);
    $adminNotes = post_string('admin_notes', 1500);

    if ($reportId === null || !in_array($newStatus, $allowedStatuses, true)) {
        set_flash('error', 'Invalid report status update.');
        redirect_to($fallback);
    }

    $notesParam = $adminNotes !== '' ? $adminNotes : null;

    try {
        db_transaction(static function (mysqli $conn) use (
            $reportId,
            $newStatus,
            $adminId,
            $notesParam
        ): void {
            $report = db_fetch_one(
                $conn,
                'SELECT ur.report_id, ur.reporter_id, ur.reported_user_id, ur.reason, ur.status,
                        reported_u.full_name AS reported_name
                 FROM user_reports ur
                 INNER JOIN users reported_u ON reported_u.user_id = ur.reported_user_id
                 WHERE ur.report_id = ?
                 LIMIT 1 FOR UPDATE',
                'i',
                [$reportId]
            );

            if ($report === null) {
                throw new RuntimeException('NOT_FOUND');
            }

            $stmt = db_exec(
                $conn,
                'UPDATE user_reports
                 SET status = ?,
                     reviewed_by = ?,
                     admin_notes = ?,
                     updated_at = CURRENT_TIMESTAMP
                 WHERE report_id = ?',
                'sisi',
                [$newStatus, $adminId, $notesParam, $reportId]
            );
            $stmt->close();

            if ($newStatus !== $report['status']) {
                $notifMsg = sprintf(
                    'Your misconduct report (#%d regarding %s) status was updated to "%s".',
                    $reportId,
                    (string) $report['reported_name'],
                    $newStatus
                );
                notify_user(
                    $conn,
                    (int) $report['reporter_id'],
                    $notifMsg,
                    'Report Status Updated',
                    APP_NAME . ': User Report #' . $reportId . ' — ' . $newStatus,
                    'student/report_user.php'
                );
            }
        });

        set_flash('success', sprintf('Report #%d updated to %s.', $reportId, $newStatus));
    } catch (RuntimeException $e) {
        set_flash('error', 'User report not found.');
    }

    redirect_to($fallback);
}

$sql = "SELECT ur.report_id, ur.reporter_id, ur.reported_user_id, ur.reason, ur.description,
               ur.status, ur.reviewed_by, ur.admin_notes, ur.created_at, ur.updated_at,
               reporter.full_name AS reporter_name, reporter.email AS reporter_email,
               reported.full_name AS reported_name, reported.email AS reported_email,
               reported.account_status AS reported_account_status,
               reviewer.full_name AS reviewer_name
        FROM user_reports ur
        INNER JOIN users reporter ON reporter.user_id = ur.reporter_id
        INNER JOIN users reported ON reported.user_id = ur.reported_user_id
        LEFT JOIN users reviewer ON reviewer.user_id = ur.reviewed_by";

$types = '';
$params = [];
if ($statusFilter !== '') {
    $sql .= ' WHERE ur.status = ?';
    $types .= 's';
    $params[] = $statusFilter;
}

$sql .= " ORDER BY FIELD(ur.status, 'Pending', 'Under Review', 'Resolved', 'Dismissed'), ur.created_at DESC, ur.report_id DESC";
$reports = db_fetch_all($conn, $sql, $types, $params);

$pageTitle = 'Investigate User Reports';
$activeNav = 'admin_reports';
require_once dirname(__DIR__, 2) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1>User Misconduct Reports</h1>
        <p class="muted" style="margin: 0.25rem 0 0;">
            Investigate student safety and conduct reports, record internal investigation notes, and update case statuses.
        </p>
    </div>
</div>

<section class="card">
    <div style="display: flex; gap: 0.5rem; flex-wrap: wrap;">
        <a class="btn <?= $statusFilter === '' ? 'btn-primary' : 'btn-secondary' ?> btn-sm" href="<?= e(app_url('admin/reports.php')) ?>">All</a>
        <?php foreach ($allowedStatuses as $st): ?>
            <a class="btn <?= $statusFilter === $st ? 'btn-primary' : 'btn-secondary' ?> btn-sm" href="<?= e(app_url('admin/reports.php?status=' . urlencode($st))) ?>">
                <?= e($st) ?>
            </a>
        <?php endforeach; ?>
    </div>
</section>

<?php if ($reports === []): ?>
    <section class="empty-state">
        <h2 style="margin-top: 0;">No user reports found</h2>
        <p>Submitted student misconduct reports will appear here for administrator review.</p>
    </section>
<?php else: ?>
    <div style="display: flex; flex-direction: column; gap: 1rem;">
        <?php foreach ($reports as $rep): ?>
            <?php
            $rId = (int) $rep['report_id'];
            $rStatus = (string) $rep['status'];
            $badgeClass = match ($rStatus) {
                'Resolved'     => 'badge-success',
                'Under Review' => 'badge-info',
                'Pending'      => 'badge-warning',
                'Dismissed'    => '',
                default        => '',
            };
            $formAction = app_url('admin/reports.php' . ($statusFilter !== '' ? '?status=' . urlencode($statusFilter) : ''));
            ?>
            <section class="card" style="margin-bottom: 0;">
                <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 0.75rem; margin-bottom: 0.75rem;">
                    <div>
                        <h2 class="card-title" style="margin-bottom: 0.2rem;">
                            Report #<?= e((string) $rId) ?> &mdash; <?= e($rep['reason']) ?>
                        </h2>
                        <div class="muted" style="font-size: 0.9rem;">
                            Reported Student: <strong><?= e($rep['reported_name']) ?></strong> (<?= e($rep['reported_email']) ?>)
                            &middot; Account: <span class="badge"><?= e($rep['reported_account_status']) ?></span>
                            <br>
                            Reporter: <?= e($rep['reporter_name']) ?> (<?= e($rep['reporter_email']) ?>)
                            &middot; Submitted: <?= e($rep['created_at']) ?>
                        </div>
                    </div>
                    <span class="badge <?= e($badgeClass) ?>"><?= e($rStatus) ?></span>
                </div>

                <p style="margin: 0 0 0.85rem; padding: 0.75rem; border-radius: 8px; background: var(--surface-subtle); border: 1px solid var(--border);">
                    <?= nl2br(e($rep['description'])) ?>
                </p>

                <div style="margin-bottom: 0.85rem;">
                    <a class="btn btn-secondary btn-sm" href="<?= e(app_url('admin/students.php?q=' . urlencode((string) $rep['reported_email']))) ?>">
                        Manage Reported Student Account
                    </a>
                </div>

                <form method="post" action="<?= e($formAction) ?>" style="padding-top: 0.75rem; border-top: 1px solid var(--border);">
                    <?= csrf_field() ?>
                    <input type="hidden" name="report_id" value="<?= e((string) $rId) ?>">

                    <div class="grid grid-2">
                        <div class="form-group">
                            <label for="status_<?= e((string) $rId) ?>">Case Status</label>
                            <select id="status_<?= e((string) $rId) ?>" name="status" class="form-control" required>
                                <?php foreach ($allowedStatuses as $st): ?>
                                    <option value="<?= e($st) ?>" <?= $rStatus === $st ? 'selected' : '' ?>><?= e($st) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label>Last Reviewed</label>
                            <div class="muted" style="padding-top: 0.5rem; font-size: 0.9rem;">
                                <?php if (!empty($rep['reviewer_name'])): ?>
                                    <?= e($rep['reviewer_name']) ?> (<?= e($rep['updated_at'] ?? 'Updated') ?>)
                                <?php else: ?>
                                    Not yet reviewed
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="notes_<?= e((string) $rId) ?>">Internal Administrator Notes</label>
                        <textarea
                            id="notes_<?= e((string) $rId) ?>"
                            name="admin_notes"
                            class="form-control"
                            rows="2"
                            maxlength="1500"
                            placeholder="Record investigation findings, actions taken, or resolution rationale..."
                        ><?= e($rep['admin_notes'] ?? '') ?></textarea>
                    </div>

                    <button type="submit" class="btn btn-primary btn-sm">Save Case Update</button>
                </form>
            </section>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php
require_once dirname(__DIR__, 2) . '/includes/footer.php';
