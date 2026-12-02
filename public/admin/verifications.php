<?php
/**
 * SkillBridge Campus - Administrator Skill Verification Review Queue
 *
 * Allows Administrators to inspect verification evidence securely via admin/evidence.php,
 * approve or reject Pending verification requests with remarks, and record reviewed_by
 * and verification_date. Latest verification record determines the listing's Verified badge.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/notifications.php';

$admin = require_admin();
$adminId = (int) $admin['user_id'];
$conn = db();

$statusFilter = get_string('status', 20);
if (!in_array($statusFilter, ['Pending', 'Approved', 'Rejected'], true)) {
    $statusFilter = '';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fallback = 'admin/verifications.php' . ($statusFilter !== '' ? '?status=' . urlencode($statusFilter) : '');
    require_valid_csrf($fallback);

    $action = post_string('action', 30);
    $verificationId = post_int('verification_id');
    $remarks = post_string('remarks', 1000);

    if ($verificationId === null || !in_array($action, ['approve_verification', 'reject_verification'], true)) {
        set_flash('error', 'Invalid verification review action.');
        redirect_to($fallback);
    }

    $isApprove = $action === 'approve_verification';
    if (!$isApprove && mb_strlen($remarks, 'UTF-8') < 5) {
        set_validation_errors(['Please enter remarks (at least 5 characters) explaining why the verification submission was rejected.']);
        redirect_to($fallback);
    }

    $targetStatus = $isApprove ? 'Approved' : 'Rejected';
    $remarksParam = $remarks !== '' ? $remarks : null;

    try {
        db_transaction(static function (mysqli $conn) use (
            $verificationId,
            $adminId,
            $targetStatus,
            $remarksParam,
            $isApprove
        ): void {
            $ver = db_fetch_one(
                $conn,
                'SELECT sv.verification_id, sv.listing_id, sv.status,
                        ssl_tbl.user_id AS student_id, s.skill_name
                 FROM skill_verifications sv
                 INNER JOIN student_skill_listings ssl_tbl ON ssl_tbl.listing_id = sv.listing_id
                 INNER JOIN skills s ON s.skill_id = ssl_tbl.skill_id
                 WHERE sv.verification_id = ?
                 LIMIT 1 FOR UPDATE',
                'i',
                [$verificationId]
            );

            if ($ver === null) {
                throw new RuntimeException('NOT_FOUND');
            }
            if ($ver['status'] !== 'Pending') {
                throw new RuntimeException('ALREADY_REVIEWED');
            }

            $stmt = db_exec(
                $conn,
                'UPDATE skill_verifications
                 SET status = ?,
                     reviewed_by = ?,
                     verification_date = CURRENT_TIMESTAMP,
                     remarks = ?
                 WHERE verification_id = ?',
                'sisi',
                [$targetStatus, $adminId, $remarksParam, $verificationId]
            );
            $stmt->close();

            $notifMsg = $isApprove
                ? sprintf(
                    'Your verification request for "%s" has been Approved! Your listing now displays the Verified badge.%s',
                    (string) $ver['skill_name'],
                    $remarksParam !== null ? ' Remarks: ' . $remarksParam : ''
                )
                : sprintf(
                    'Your verification request for "%s" was Rejected. Remarks: %s. Your listing remains active, and you may upload updated evidence anytime.',
                    (string) $ver['skill_name'],
                    (string) $remarksParam
                );

            notify_user(
                $conn,
                (int) $ver['student_id'],
                $notifMsg,
                'Verification ' . $targetStatus,
                APP_NAME . ': Skill Verification ' . $targetStatus . ' — ' . (string) $ver['skill_name'],
                'student/verification_request.php?listing_id=' . (int) $ver['listing_id']
            );
        });

        set_flash('success', sprintf('Verification #%d has been %s.', $verificationId, $targetStatus));
    } catch (RuntimeException $e) {
        if ($e->getMessage() === 'ALREADY_REVIEWED') {
            set_flash('warning', 'This verification submission has already been reviewed.');
        } else {
            set_flash('error', 'Verification record not found.');
        }
    }

    redirect_to($fallback);
}

$sql = "SELECT sv.verification_id, sv.listing_id, sv.status, sv.evidence_path,
               sv.evidence_notes, sv.verification_date, sv.remarks, sv.created_at,
               s.skill_name, sc.category_name, ssl_tbl.proficiency_level,
               stu.user_id AS student_id, stu.full_name AS student_name, stu.email AS student_email,
               rev.full_name AS reviewer_name
        FROM skill_verifications sv
        INNER JOIN student_skill_listings ssl_tbl ON ssl_tbl.listing_id = sv.listing_id
        INNER JOIN skills s ON s.skill_id = ssl_tbl.skill_id
        INNER JOIN skill_categories sc ON sc.category_id = s.category_id
        INNER JOIN users stu ON stu.user_id = ssl_tbl.user_id
        LEFT JOIN users rev ON rev.user_id = sv.reviewed_by";

$types = '';
$params = [];
if ($statusFilter !== '') {
    $sql .= ' WHERE sv.status = ?';
    $types .= 's';
    $params[] = $statusFilter;
}

$sql .= " ORDER BY FIELD(sv.status, 'Pending', 'Approved', 'Rejected'), sv.created_at DESC, sv.verification_id DESC";
$verifications = db_fetch_all($conn, $sql, $types, $params);

$pageTitle = 'Review Skill Verifications';
$activeNav = 'admin_verifications';
require_once dirname(__DIR__, 2) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1>Skill Verification Review</h1>
        <p class="muted" style="margin: 0.25rem 0 0;">
            Inspect private verification evidence submitted by students and approve or reject verification badges.
        </p>
    </div>
</div>

<section class="card">
    <div style="display: flex; gap: 0.5rem; flex-wrap: wrap;">
        <a class="btn <?= $statusFilter === '' ? 'btn-primary' : 'btn-secondary' ?> btn-sm" href="<?= e(app_url('admin/verifications.php')) ?>">All</a>
        <a class="btn <?= $statusFilter === 'Pending' ? 'btn-primary' : 'btn-secondary' ?> btn-sm" href="<?= e(app_url('admin/verifications.php?status=Pending')) ?>">Pending</a>
        <a class="btn <?= $statusFilter === 'Approved' ? 'btn-primary' : 'btn-secondary' ?> btn-sm" href="<?= e(app_url('admin/verifications.php?status=Approved')) ?>">Approved</a>
        <a class="btn <?= $statusFilter === 'Rejected' ? 'btn-primary' : 'btn-secondary' ?> btn-sm" href="<?= e(app_url('admin/verifications.php?status=Rejected')) ?>">Rejected</a>
    </div>
</section>

<?php if ($verifications === []): ?>
    <section class="empty-state">
        <h2 style="margin-top: 0;">No verification records found</h2>
        <p>Submitted optional skill verification requests will appear here for review.</p>
    </section>
<?php else: ?>
    <div style="display: flex; flex-direction: column; gap: 1rem;">
        <?php foreach ($verifications as $ver): ?>
            <?php
            $vId = (int) $ver['verification_id'];
            $vStatus = (string) $ver['status'];
            $badgeClass = match ($vStatus) {
                'Approved' => 'badge-success',
                'Pending'  => 'badge-warning',
                'Rejected' => 'badge-danger',
                default    => '',
            };
            $formAction = app_url('admin/verifications.php' . ($statusFilter !== '' ? '?status=' . urlencode($statusFilter) : ''));
            ?>
            <section class="card" style="margin-bottom: 0;">
                <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 0.75rem; margin-bottom: 0.75rem;">
                    <div>
                        <h2 class="card-title" style="margin-bottom: 0.2rem;">
                            #<?= e((string) $vId) ?> &mdash; <?= e($ver['skill_name']) ?>
                            <span class="badge badge-info"><?= e($ver['proficiency_level']) ?></span>
                        </h2>
                        <div class="muted" style="font-size: 0.9rem;">
                            Student: <strong><?= e($ver['student_name']) ?></strong> (<?= e($ver['student_email']) ?>)
                            &middot; Category: <?= e($ver['category_name']) ?>
                            &middot; Submitted: <?= e($ver['created_at']) ?>
                        </div>
                    </div>
                    <span class="badge <?= e($badgeClass) ?>"><?= e($vStatus) ?></span>
                </div>

                <?php if (!empty($ver['evidence_notes'])): ?>
                    <p style="margin: 0 0 0.75rem;">
                        <strong>Student Notes:</strong> <?= e($ver['evidence_notes']) ?>
                    </p>
                <?php endif; ?>

                <div style="display: flex; gap: 0.5rem; flex-wrap: wrap; margin-bottom: 0.85rem;">
                    <a
                        class="btn btn-secondary btn-sm"
                        href="<?= e(app_url('admin/evidence.php?verification_id=' . $vId)) ?>"
                        target="_blank"
                        rel="noopener noreferrer"
                    >View Private Evidence</a>
                    <a
                        class="btn btn-secondary btn-sm"
                        href="<?= e(app_url('admin/evidence.php?verification_id=' . $vId . '&download=1')) ?>"
                    >Download Evidence</a>
                    <a
                        class="btn btn-secondary btn-sm"
                        href="<?= e(app_url('skill_details.php?id=' . (int) $ver['listing_id'])) ?>"
                    >Inspect Listing</a>
                </div>

                <?php if ($vStatus === 'Pending'): ?>
                    <form method="post" action="<?= e($formAction) ?>" style="padding-top: 0.75rem; border-top: 1px solid var(--border);">
                        <?= csrf_field() ?>
                        <input type="hidden" name="verification_id" value="<?= e((string) $vId) ?>">

                        <div class="form-group">
                            <label for="remarks_<?= e((string) $vId) ?>">
                                Review Remarks <span class="muted">(Optional for approval; required for rejection)</span>
                            </label>
                            <textarea
                                id="remarks_<?= e((string) $vId) ?>"
                                name="remarks"
                                class="form-control"
                                rows="2"
                                maxlength="1000"
                                placeholder="Enter decision notes or feedback for the student..."
                            ></textarea>
                        </div>

                        <div style="display: flex; gap: 0.6rem; flex-wrap: wrap;">
                            <button type="submit" name="action" value="approve_verification" class="btn btn-primary btn-sm">
                                Approve Verification
                            </button>
                            <button
                                type="submit"
                                name="action"
                                value="reject_verification"
                                class="btn btn-danger btn-sm"
                                data-confirm="Reject this skill verification submission?"
                            >
                                Reject Verification
                            </button>
                        </div>
                    </form>
                <?php else: ?>
                    <div style="padding-top: 0.65rem; border-top: 1px solid var(--border); font-size: 0.9rem;">
                        <strong>Reviewed by:</strong> <?= e($ver['reviewer_name'] ?? 'Administrator') ?>
                        <?php if (!empty($ver['verification_date'])): ?>
                            on <?= e($ver['verification_date']) ?>
                        <?php endif; ?>
                        <?php if (!empty($ver['remarks'])): ?>
                            <div style="margin-top: 0.25rem;"><strong>Remarks:</strong> <?= e($ver['remarks']) ?></div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </section>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php
require_once dirname(__DIR__, 2) . '/includes/footer.php';
