<?php
/**
 * SkillBridge Campus - Public-Safe Student / Skill Provider Profile
 *
 * Exposes only non-sensitive campus profile information, active skill listings
 * (with latest-record Verified badges), and received reviews.
 * Never exposes password_hash, private contact info, or internal reports.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth.php';

$providerId = get_int('id');
if ($providerId === null) {
    set_flash('error', 'No student profile was specified.');
    redirect_to('browse.php');
}

$conn = db();
$provider = db_fetch_one(
    $conn,
    "SELECT user_id, full_name, department, level, created_at
     FROM users
     WHERE user_id = ? AND role = 'Student' AND account_status = 'Active'
     LIMIT 1",
    'i',
    [$providerId]
);

if ($provider === null) {
    http_response_code(404);
    $pageTitle = 'Profile Not Found';
    $activeNav = 'browse';
    require_once dirname(__DIR__) . '/includes/header.php';
    ?>
    <section class="empty-state">
        <h1>Student Profile Unavailable</h1>
        <p>This student profile could not be found or is no longer active.</p>
        <a class="btn btn-primary" href="<?= e(app_url('browse.php')) ?>">Back to Browse Skills</a>
    </section>
    <?php
    require_once dirname(__DIR__) . '/includes/footer.php';
    exit;
}

// Active skill listings + latest verification status
$listings = db_fetch_all(
    $conn,
    "SELECT ssl_tbl.listing_id, ssl_tbl.proficiency_level, ssl_tbl.description,
            ssl_tbl.availability, ssl_tbl.accepts_open_learning, ssl_tbl.accepts_skill_exchange,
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
       AND ssl_tbl.status = 'Active'
       AND s.status = 'Active'
       AND sc.status = 'Active'
     ORDER BY s.skill_name ASC",
    'i',
    [$providerId]
);

// Aggregate rating and recent reviews received
$ratingSummary = db_fetch_one(
    $conn,
    'SELECT COUNT(*) AS review_count, ROUND(AVG(rating), 2) AS avg_rating
     FROM reviews
     WHERE recipient_id = ?',
    'i',
    [$providerId]
);

$reviews = db_fetch_all(
    $conn,
    'SELECT r.rating, r.comment, r.created_at,
            reviewer.full_name AS reviewer_name,
            s.skill_name,
            ls.session_date
     FROM reviews r
     INNER JOIN users reviewer ON reviewer.user_id = r.reviewer_id
     INNER JOIN learning_sessions ls ON ls.session_id = r.session_id
     INNER JOIN learning_requests lr ON lr.request_id = ls.request_id
     INNER JOIN student_skill_listings ssl_req ON ssl_req.listing_id = lr.listing_id
     INNER JOIN skills s ON s.skill_id = ssl_req.skill_id
     WHERE r.recipient_id = ?
     ORDER BY r.created_at DESC, r.review_id DESC
     LIMIT 10',
    'i',
    [$providerId]
);

$viewer = current_user();
$isOwnProfile = $viewer !== null && (int) $viewer['user_id'] === $providerId;

$pageTitle = (string) $provider['full_name'];
$activeNav = 'browse';
require_once dirname(__DIR__) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1><?= e($provider['full_name']) ?></h1>
        <p class="muted" style="margin: 0.25rem 0 0;">
            <?= e($provider['department'] ?? 'University Student') ?>
            <?php if (!empty($provider['level'])): ?>
                &middot; <?= e($provider['level']) ?>
            <?php endif; ?>
            &middot; Member since <?= e(date('M Y', strtotime((string) $provider['created_at']))) ?>
        </p>
    </div>

    <div style="display: flex; gap: 0.6rem; flex-wrap: wrap;">
        <?php if ($isOwnProfile): ?>
            <a class="btn btn-primary" href="<?= e(app_url('student/profile.php')) ?>">Edit My Profile</a>
        <?php elseif (is_student()): ?>
            <a class="btn btn-secondary btn-sm" href="<?= e(app_url('student/report_user.php?user_id=' . $providerId)) ?>">Report User</a>
        <?php endif; ?>
        <a class="btn btn-secondary" href="<?= e(app_url('browse.php')) ?>">Browse All Skills</a>
    </div>
</div>

<section class="card">
    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.5rem;">
        <div>
            <strong>Peer Rating:</strong>
            <?php if ($ratingSummary && (int) $ratingSummary['review_count'] > 0): ?>
                <span class="badge badge-success">
                    <?= e((string) $ratingSummary['avg_rating']) ?> / 5
                </span>
                <span class="muted">(<?= e((string) $ratingSummary['review_count']) ?> review(s))</span>
            <?php else: ?>
                <span class="muted">No reviews yet</span>
            <?php endif; ?>
        </div>
        <div>
            <strong>Active Offered Skills:</strong> <?= e((string) count($listings)) ?>
        </div>
    </div>
</section>

<section style="margin-bottom: 1.5rem;">
    <h2 class="card-title">Active Skill Offerings</h2>
    <?php if ($listings === []): ?>
        <div class="empty-state">
            <p style="margin: 0;">This student does not have any active skill offerings listed right now.</p>
        </div>
    <?php else: ?>
        <div class="grid grid-2">
            <?php foreach ($listings as $item): ?>
                <?php $isVerified = ($item['latest_verification_status'] ?? '') === 'Approved'; ?>
                <article class="card" style="margin-bottom: 0;">
                    <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 0.5rem; margin-bottom: 0.5rem;">
                        <div>
                            <h3 style="margin: 0; font-size: 1.1rem;"><?= e($item['skill_name']) ?></h3>
                            <small class="muted"><?= e($item['category_name']) ?></small>
                        </div>
                        <div style="display: flex; gap: 0.35rem; flex-wrap: wrap;">
                            <span class="badge badge-info"><?= e($item['proficiency_level']) ?></span>
                            <?php if ($isVerified): ?>
                                <span class="badge badge-success">Verified</span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if (!empty($item['description'])): ?>
                        <p style="margin: 0.5rem 0; font-size: 0.94rem;"><?= e($item['description']) ?></p>
                    <?php endif; ?>

                    <?php if (!empty($item['availability'])): ?>
                        <p class="muted" style="margin: 0.4rem 0; font-size: 0.88rem;">
                            <strong>Availability:</strong> <?= e($item['availability']) ?>
                        </p>
                    <?php endif; ?>

                    <div style="display: flex; gap: 0.4rem; flex-wrap: wrap; margin: 0.75rem 0;">
                        <?php if ((int) $item['accepts_open_learning'] === 1): ?>
                            <span class="badge badge-success">Open Learning</span>
                        <?php endif; ?>
                        <?php if ((int) $item['accepts_skill_exchange'] === 1): ?>
                            <span class="badge badge-warning">Skill Exchange</span>
                        <?php endif; ?>
                    </div>

                    <div style="display: flex; gap: 0.5rem; flex-wrap: wrap;">
                        <a class="btn btn-secondary btn-sm" href="<?= e(app_url('skill_details.php?id=' . (int) $item['listing_id'])) ?>">View Details</a>
                        <?php if (!$isOwnProfile): ?>
                            <a class="btn btn-primary btn-sm" href="<?= e(app_url('student/request_create.php?listing_id=' . (int) $item['listing_id'])) ?>">Request Learning</a>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<section class="card">
    <h2 class="card-title">Recent Reviews</h2>
    <?php if ($reviews === []): ?>
        <div class="empty-state">
            <p style="margin: 0;">No session reviews received yet.</p>
        </div>
    <?php else: ?>
        <div style="display: flex; flex-direction: column; gap: 0.75rem;">
            <?php foreach ($reviews as $rev): ?>
                <div style="padding: 0.85rem 1rem; border: 1px solid var(--border); border-radius: 8px; background: var(--surface-subtle);">
                    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.5rem; margin-bottom: 0.35rem;">
                        <div>
                            <strong><?= e($rev['reviewer_name']) ?></strong>
                            <span class="muted"> &middot; <?= e($rev['skill_name']) ?> (<?= e($rev['session_date']) ?>)</span>
                        </div>
                        <span class="badge badge-success"><?= e((string) $rev['rating']) ?> / 5</span>
                    </div>
                    <?php if (!empty($rev['comment'])): ?>
                        <p style="margin: 0; font-size: 0.94rem;"><?= e($rev['comment']) ?></p>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<?php
require_once dirname(__DIR__) . '/includes/footer.php';
