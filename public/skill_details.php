<?php
/**
 * SkillBridge Campus - Skill Listing Details
 *
 * Displays full listing details, provider summary, latest-record Verified badge,
 * accepted arrangements, and learning request actions.
 * Inactive or Suspended listings are never shown as available for new requests.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth.php';

$listingId = get_int('id');
if ($listingId === null) {
    set_flash('error', 'No skill listing was specified.');
    redirect_to('browse.php');
}

$conn = db();
$viewer = current_user();
$viewerId = $viewer !== null ? (int) $viewer['user_id'] : null;

$listing = db_fetch_one(
    $conn,
    "SELECT ssl_tbl.listing_id, ssl_tbl.user_id, ssl_tbl.skill_id, ssl_tbl.proficiency_level,
            ssl_tbl.description, ssl_tbl.availability,
            ssl_tbl.accepts_open_learning, ssl_tbl.accepts_skill_exchange,
            ssl_tbl.status, ssl_tbl.created_at,
            s.skill_name, s.description AS skill_catalog_description, s.status AS skill_status,
            sc.category_id, sc.category_name, sc.status AS category_status,
            u.full_name AS provider_name, u.department AS provider_department,
            u.level AS provider_level, u.account_status AS provider_status,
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
     INNER JOIN users u ON u.user_id = ssl_tbl.user_id
     WHERE ssl_tbl.listing_id = ? AND u.role = 'Student'
     LIMIT 1",
    'i',
    [$listingId]
);

$isAvailable = $listing !== null
    && $listing['status'] === 'Active'
    && $listing['skill_status'] === 'Active'
    && $listing['category_status'] === 'Active'
    && $listing['provider_status'] === 'Active';

$isOwner = $listing !== null && $viewerId !== null && $viewerId === (int) $listing['user_id'];
$canInspectUnavailable = $isOwner || is_admin();

if ($listing === null || (!$isAvailable && !$canInspectUnavailable)) {
    http_response_code(404);
    $pageTitle = 'Skill Listing Unavailable';
    $activeNav = 'browse';
    require_once dirname(__DIR__) . '/includes/header.php';
    ?>
    <section class="empty-state">
        <h1>Skill Listing Unavailable</h1>
        <p>This skill listing does not exist or is no longer active for learning requests.</p>
        <a class="btn btn-primary" href="<?= e(app_url('browse.php')) ?>">Browse Active Skills</a>
    </section>
    <?php
    require_once dirname(__DIR__) . '/includes/footer.php';
    exit;
}

$providerId = (int) $listing['user_id'];
$isVerified = ($listing['latest_verification_status'] ?? '') === 'Approved';

// Check if logged-in student already has an active request on this listing
$existingActiveRequest = null;
if ($viewerId !== null && is_student() && !$isOwner) {
    $existingActiveRequest = db_fetch_one(
        $conn,
        "SELECT request_id, request_type, status, request_date
         FROM learning_requests
         WHERE requester_id = ?
           AND listing_id = ?
           AND status IN ('Pending', 'Accepted', 'In Progress')
         LIMIT 1",
        'ii',
        [$viewerId, $listingId]
    );
}

// Provider rating summary and reviews specific to this skill
$ratingSummary = db_fetch_one(
    $conn,
    'SELECT COUNT(*) AS review_count, ROUND(AVG(rating), 2) AS avg_rating
     FROM reviews
     WHERE recipient_id = ?',
    'i',
    [$providerId]
);

$skillReviews = db_fetch_all(
    $conn,
    'SELECT r.rating, r.comment, r.created_at, reviewer.full_name AS reviewer_name, ls.session_date
     FROM reviews r
     INNER JOIN users reviewer ON reviewer.user_id = r.reviewer_id
     INNER JOIN learning_sessions ls ON ls.session_id = r.session_id
     INNER JOIN learning_requests lr ON lr.request_id = ls.request_id
     WHERE lr.listing_id = ? AND r.recipient_id = ?
     ORDER BY r.created_at DESC, r.review_id DESC
     LIMIT 8',
    'ii',
    [$listingId, $providerId]
);

$pageTitle = (string) $listing['skill_name'];
$activeNav = 'browse';
require_once dirname(__DIR__) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
            <h1 style="margin: 0;"><?= e($listing['skill_name']) ?></h1>
            <span class="badge badge-info"><?= e($listing['proficiency_level']) ?></span>
            <?php if ($isVerified): ?>
                <span class="badge badge-success">Verified Skill</span>
            <?php endif; ?>
        </div>
        <p class="muted" style="margin: 0.3rem 0 0;">
            Category: <?= e($listing['category_name']) ?>
        </p>
    </div>

    <a class="btn btn-secondary" href="<?= e(app_url('browse.php')) ?>">Back to Browse Skills</a>
</div>

<?php if (!$isAvailable): ?>
    <div class="alert alert-warning" role="alert">
        <div class="alert-body">
            <strong>Unavailable for New Requests:</strong> This listing is currently not active (Listing status: <?= e($listing['status']) ?>).
        </div>
    </div>
<?php endif; ?>

<div class="grid grid-2">
    <section class="card">
        <h2 class="card-title">About This Skill Offering</h2>

        <?php if (!empty($listing['description'])): ?>
            <p><?= nl2br(e($listing['description'])) ?></p>
        <?php elseif (!empty($listing['skill_catalog_description'])): ?>
            <p class="muted"><?= e($listing['skill_catalog_description']) ?></p>
        <?php else: ?>
            <p class="muted">No additional description provided by the provider.</p>
        <?php endif; ?>

        <div style="margin: 1rem 0; display: grid; gap: 0.45rem; font-size: 0.94rem;">
            <div>
                <strong>Availability:</strong>
                <?= !empty($listing['availability']) ? e($listing['availability']) : '<span class="muted">Discuss schedule after acceptance</span>' ?>
            </div>
            <div>
                <strong>Verification:</strong>
                <?php if ($isVerified): ?>
                    <span class="badge badge-success">Verified by Administrator</span>
                <?php else: ?>
                    <span class="muted">Unverified (Verification is optional; listing is active)</span>
                <?php endif; ?>
            </div>
            <div>
                <strong>Accepted Arrangements:</strong>
                <?php if ((int) $listing['accepts_open_learning'] === 1): ?>
                    <span class="badge badge-success">Open Learning (Free, No Skill Needed)</span>
                <?php endif; ?>
                <?php if ((int) $listing['accepts_skill_exchange'] === 1): ?>
                    <span class="badge badge-warning">Skill Exchange</span>
                <?php endif; ?>
            </div>
        </div>

        <div style="padding-top: 0.85rem; border-top: 1px solid var(--border); display: flex; gap: 0.6rem; flex-wrap: wrap;">
            <?php if ($isOwner): ?>
                <a class="btn btn-secondary" href="<?= e(app_url('student/listing_form.php?id=' . $listingId)) ?>">Edit My Listing</a>
                <a class="btn btn-secondary" href="<?= e(app_url('student/verification_request.php?listing_id=' . $listingId)) ?>">Skill Verification</a>
            <?php elseif (is_admin()): ?>
                <a class="btn btn-secondary" href="<?= e(app_url('admin/listings.php')) ?>">Manage in Admin Console</a>
            <?php elseif (!$isAvailable): ?>
                <span class="muted">This listing cannot accept new requests right now.</span>
            <?php elseif ($viewer === null): ?>
                <a class="btn btn-primary" href="<?= e(app_url('login.php')) ?>">Log in to Request Learning</a>
                <a class="btn btn-secondary" href="<?= e(app_url('register.php')) ?>">Register Free</a>
            <?php elseif ($existingActiveRequest !== null): ?>
                <div class="alert alert-info" style="width: 100%; margin-bottom: 0;">
                    <div class="alert-body">
                        You already have an active <strong><?= e($existingActiveRequest['request_type']) ?></strong> request
                        (Status: <strong><?= e($existingActiveRequest['status']) ?></strong>).
                        <a href="<?= e(app_url('student/outgoing_requests.php')) ?>">View Outgoing Requests</a>
                    </div>
                </div>
            <?php else: ?>
                <a class="btn btn-primary" href="<?= e(app_url('student/request_create.php?listing_id=' . $listingId)) ?>">
                    Request Learning
                </a>
            <?php endif; ?>
        </div>
    </section>

    <section class="card">
        <h2 class="card-title">Skill Provider</h2>
        <p style="margin: 0 0 0.4rem;">
            <strong style="font-size: 1.1rem;"><?= e($listing['provider_name']) ?></strong>
        </p>
        <p class="muted" style="margin: 0 0 0.85rem;">
            <?= e($listing['provider_department'] ?? 'University Student') ?>
            <?php if (!empty($listing['provider_level'])): ?>
                &middot; <?= e($listing['provider_level']) ?>
            <?php endif; ?>
        </p>

        <div style="margin-bottom: 1rem;">
            <strong>Overall Peer Rating:</strong>
            <?php if ($ratingSummary && (int) $ratingSummary['review_count'] > 0): ?>
                <span class="badge badge-success"><?= e((string) $ratingSummary['avg_rating']) ?> / 5</span>
                <span class="muted">(<?= e((string) $ratingSummary['review_count']) ?> review(s))</span>
            <?php else: ?>
                <span class="muted">No reviews yet</span>
            <?php endif; ?>
        </div>

        <div style="display: flex; gap: 0.5rem; flex-wrap: wrap;">
            <a class="btn btn-secondary btn-sm" href="<?= e(app_url('provider_profile.php?id=' . $providerId)) ?>">View Full Provider Profile</a>
            <?php if (is_student() && !$isOwner): ?>
                <a class="btn btn-secondary btn-sm" href="<?= e(app_url('student/report_user.php?user_id=' . $providerId)) ?>">Report User</a>
            <?php endif; ?>
        </div>
    </section>
</div>

<section class="card">
    <h2 class="card-title">Reviews for This Skill Listing</h2>
    <?php if ($skillReviews === []): ?>
        <div class="empty-state">
            <p style="margin: 0;">No completed-session reviews for this skill yet.</p>
        </div>
    <?php else: ?>
        <div style="display: flex; flex-direction: column; gap: 0.75rem;">
            <?php foreach ($skillReviews as $rev): ?>
                <div style="padding: 0.85rem 1rem; border: 1px solid var(--border); border-radius: 8px; background: var(--surface-subtle);">
                    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.5rem; margin-bottom: 0.35rem;">
                        <div>
                            <strong><?= e($rev['reviewer_name']) ?></strong>
                            <span class="muted"> &middot; Session on <?= e($rev['session_date']) ?></span>
                        </div>
                        <span class="badge badge-success"><?= e((string) $rev['rating']) ?> / 5</span>
                    </div>
                    <?php if (!empty($rev['comment'])): ?>
                        <p style="margin: 0;"><?= e($rev['comment']) ?></p>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<?php
require_once dirname(__DIR__) . '/includes/footer.php';
