<?php
/**
 * SkillBridge Campus - Student's Own Skill Listings
 *
 * Allows students to view, edit, deactivate, and reactivate their own
 * skill listings. Suspended listings cannot be reactivated by the student.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

$student = require_student();
$userId = (int) $student['user_id'];
$conn = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf('student/my_listings.php');
    $action = post_string('action', 30);
    $listingId = post_int('listing_id');

    if ($listingId === null || !in_array($action, ['deactivate', 'reactivate'], true)) {
        set_flash('error', 'Invalid listing action requested.');
        redirect_to('student/my_listings.php');
    }

    $listing = db_fetch_one(
        $conn,
        'SELECT ssl_tbl.listing_id, ssl_tbl.status, s.skill_name, s.status AS skill_status, sc.status AS category_status
         FROM student_skill_listings ssl_tbl
         INNER JOIN skills s ON s.skill_id = ssl_tbl.skill_id
         INNER JOIN skill_categories sc ON sc.category_id = s.category_id
         WHERE ssl_tbl.listing_id = ? AND ssl_tbl.user_id = ?
         LIMIT 1',
        'ii',
        [$listingId, $userId]
    );

    if ($listing === null) {
        set_flash('error', 'Skill listing not found or you do not have permission to modify it.');
        redirect_to('student/my_listings.php');
    }

    if ($listing['status'] === 'Suspended') {
        set_flash('error', 'This listing was suspended by an administrator and cannot be modified or reactivated.');
        redirect_to('student/my_listings.php');
    }

    if ($action === 'deactivate') {
        if ($listing['status'] === 'Inactive') {
            set_flash('info', 'This listing is already inactive.');
            redirect_to('student/my_listings.php');
        }

        $stmt = db_exec(
            $conn,
            "UPDATE student_skill_listings SET status = 'Inactive' WHERE listing_id = ? AND user_id = ?",
            'ii',
            [$listingId, $userId]
        );
        $stmt->close();

        set_flash('success', 'Listing "' . (string) $listing['skill_name'] . '" has been deactivated. It will no longer receive new learning requests.');
        redirect_to('student/my_listings.php');
    }

    if ($action === 'reactivate') {
        if ($listing['status'] === 'Active') {
            set_flash('info', 'This listing is already active.');
            redirect_to('student/my_listings.php');
        }

        if ($listing['skill_status'] !== 'Active' || $listing['category_status'] !== 'Active') {
            set_flash('error', 'This skill or its category is currently inactive in the platform catalog and cannot be reactivated.');
            redirect_to('student/my_listings.php');
        }

        $stmt = db_exec(
            $conn,
            "UPDATE student_skill_listings SET status = 'Active' WHERE listing_id = ? AND user_id = ?",
            'ii',
            [$listingId, $userId]
        );
        $stmt->close();

        set_flash('success', 'Listing "' . (string) $listing['skill_name'] . '" has been reactivated and is now visible to learners.');
        redirect_to('student/my_listings.php');
    }
}

$listings = db_fetch_all(
    $conn,
    'SELECT ssl_tbl.listing_id, ssl_tbl.proficiency_level, ssl_tbl.description, ssl_tbl.availability,
            ssl_tbl.accepts_open_learning, ssl_tbl.accepts_skill_exchange, ssl_tbl.status, ssl_tbl.created_at,
            s.skill_name, sc.category_name,
            (
                SELECT sv.status
                FROM skill_verifications sv
                WHERE sv.listing_id = ssl_tbl.listing_id
                ORDER BY sv.verification_id DESC
                LIMIT 1
            ) AS latest_verification_status
     FROM student_skill_listings ssl_tbl
     INNER JOIN skills s ON s.skill_id = ssl_tbl.skill_id
     INNER JOIN skill_categories sc ON sc.category_id = s.category_id
     WHERE ssl_tbl.user_id = ?
     ORDER BY FIELD(ssl_tbl.status, "Active", "Inactive", "Suspended"), s.skill_name ASC',
    'i',
    [$userId]
);

$pageTitle = 'My Skill Listings';
$activeNav = 'my_listings';
require_once dirname(__DIR__, 2) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1>My Skills</h1>
        <p class="muted" style="margin: 0.25rem 0 0;">
            Manage skills you can teach.
        </p>
    </div>
    <div style="display: flex; gap: 0.6rem; flex-wrap: wrap;">
        <a class="btn btn-primary" href="<?= e(app_url('student/listing_form.php')) ?>">Add Skill</a>
        <a class="btn btn-secondary" href="<?= e(app_url('student/request_skill.php')) ?>">Request Missing Skill</a>
    </div>
</div>

<?php if ($listings === []): ?>
    <section class="empty-state">
        <h2 style="margin-top: 0;">You have no skill listings yet</h2>
        <p>
            Offering a skill is completely optional—you can still browse and submit <strong>Open Learning</strong> requests anytime.
            If you have a skill to share with peers, add your first listing below.
        </p>
        <div style="display: flex; justify-content: center; gap: 0.6rem; flex-wrap: wrap;">
            <a class="btn btn-primary" href="<?= e(app_url('student/listing_form.php')) ?>">Create Skill Listing</a>
            <a class="btn btn-secondary" href="<?= e(app_url('browse.php')) ?>">Browse Skills to Learn</a>
        </div>
    </section>
<?php else: ?>
    <div class="grid grid-2">
        <?php foreach ($listings as $item): ?>
            <?php
            $status = (string) $item['status'];
            $verStatus = $item['latest_verification_status'] ?? null;
            $statusBadgeClass = $status === 'Active' ? 'badge-success' : ($status === 'Inactive' ? 'badge-warning' : 'badge-danger');
            ?>
            <article class="card" style="margin-bottom: 0;">
                <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 0.6rem; margin-bottom: 0.5rem;">
                    <div>
                        <h2 style="margin: 0; font-size: 1.15rem;"><?= e($item['skill_name']) ?></h2>
                        <small class="muted"><?= e($item['category_name']) ?></small>
                    </div>
                    <div style="display: flex; gap: 0.35rem; flex-wrap: wrap;">
                        <span class="badge <?= e($statusBadgeClass) ?>"><?= e($status) ?></span>
                        <span class="badge badge-info"><?= e($item['proficiency_level']) ?></span>
                    </div>
                </div>

                <?php if (!empty($item['description'])): ?>
                    <p style="margin: 0.5rem 0; font-size: 0.94rem;"><?= e($item['description']) ?></p>
                <?php else: ?>
                    <p class="muted" style="margin: 0.5rem 0; font-size: 0.9rem;">No description provided.</p>
                <?php endif; ?>

                <div style="font-size: 0.88rem; margin: 0.5rem 0;">
                    <strong>Availability:</strong>
                    <?= !empty($item['availability']) ? e($item['availability']) : '<span class="muted">Flexible / Not specified</span>' ?>
                </div>

                <div style="display: flex; gap: 0.4rem; flex-wrap: wrap; margin: 0.65rem 0;">
                    <?php if ((int) $item['accepts_open_learning'] === 1): ?>
                        <span class="badge badge-success">Accepts Open Learning</span>
                    <?php endif; ?>
                    <?php if ((int) $item['accepts_skill_exchange'] === 1): ?>
                        <span class="badge badge-warning">Accepts Skill Exchange</span>
                    <?php endif; ?>

                    <?php if ($verStatus === 'Approved'): ?>
                        <span class="badge badge-success">Verified</span>
                    <?php elseif ($verStatus === 'Pending'): ?>
                        <span class="badge badge-info">Verification Pending</span>
                    <?php elseif ($verStatus === 'Rejected'): ?>
                        <span class="badge badge-danger">Verification Rejected</span>
                    <?php else: ?>
                        <span class="badge">Unverified (Optional)</span>
                    <?php endif; ?>
                </div>

                <div style="display: flex; gap: 0.5rem; flex-wrap: wrap; padding-top: 0.65rem; border-top: 1px solid var(--border);">
                    <?php if ($status !== 'Suspended'): ?>
                        <a class="btn btn-secondary btn-sm" href="<?= e(app_url('student/listing_form.php?id=' . (int) $item['listing_id'])) ?>">Edit</a>
                    <?php endif; ?>

                    <?php if ($status === 'Active'): ?>
                        <form method="post" action="<?= e(app_url('student/my_listings.php')) ?>" class="inline-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="deactivate">
                            <input type="hidden" name="listing_id" value="<?= e((string) $item['listing_id']) ?>">
                            <button
                                type="submit"
                                class="btn btn-secondary btn-sm"
                                data-confirm="Deactivate this listing? You can reactivate it later."
                            >Deactivate</button>
                        </form>
                    <?php elseif ($status === 'Inactive'): ?>
                        <form method="post" action="<?= e(app_url('student/my_listings.php')) ?>" class="inline-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="reactivate">
                            <input type="hidden" name="listing_id" value="<?= e((string) $item['listing_id']) ?>">
                            <button type="submit" class="btn btn-primary btn-sm">Reactivate</button>
                        </form>
                    <?php endif; ?>

                    <?php if ($status === 'Active'): ?>
                        <a class="btn btn-secondary btn-sm" href="<?= e(app_url('student/verification_request.php?listing_id=' . (int) $item['listing_id'])) ?>">
                            <?= $verStatus === 'Approved' ? 'Verification History' : 'Request Verification' ?>
                        </a>
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php
require_once dirname(__DIR__, 2) . '/includes/footer.php';
