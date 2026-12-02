<?php
/**
 * SkillBridge Campus - Browse & Search Available Skills
 *
 * Strictly hides Inactive and Suspended listings, inactive skills/categories,
 * and non-Active student accounts. Unverified listings remain fully discoverable.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth.php';

$conn = db();
$viewer = current_user();
$viewerId = $viewer !== null ? (int) $viewer['user_id'] : null;

$query = get_string('q', 100);
$categoryId = get_int('category');
$mode = get_string('mode', 20);
$proficiency = get_string('level', 30);

if (!in_array($mode, ['', 'open', 'exchange'], true)) {
    $mode = '';
}
if (!in_array($proficiency, ['', 'Beginner', 'Intermediate', 'Advanced'], true)) {
    $proficiency = '';
}

$categories = db_fetch_all(
    $conn,
    "SELECT category_id, category_name
     FROM skill_categories
     WHERE status = 'Active'
     ORDER BY category_name ASC"
);

$sql = "SELECT ssl_tbl.listing_id, ssl_tbl.user_id, ssl_tbl.proficiency_level,
               ssl_tbl.description, ssl_tbl.availability,
               ssl_tbl.accepts_open_learning, ssl_tbl.accepts_skill_exchange,
               ssl_tbl.created_at,
               s.skill_name, sc.category_id, sc.category_name,
               u.full_name AS provider_name, u.department AS provider_department, u.level AS provider_level,
               (
                   SELECT sv.status
                   FROM skill_verifications sv
                   WHERE sv.listing_id = ssl_tbl.listing_id
                   ORDER BY sv.verification_id DESC
                   LIMIT 1
               ) AS latest_verification_status,
               (
                   SELECT ROUND(AVG(r.rating), 1)
                   FROM reviews r
                   WHERE r.recipient_id = u.user_id
               ) AS provider_avg_rating,
               (
                   SELECT COUNT(*)
                   FROM reviews r
                   WHERE r.recipient_id = u.user_id
               ) AS provider_review_count
        FROM student_skill_listings ssl_tbl
        INNER JOIN skills s ON s.skill_id = ssl_tbl.skill_id
        INNER JOIN skill_categories sc ON sc.category_id = s.category_id
        INNER JOIN users u ON u.user_id = ssl_tbl.user_id
        WHERE ssl_tbl.status = 'Active'
          AND s.status = 'Active'
          AND sc.status = 'Active'
          AND u.role = 'Student'
          AND u.account_status = 'Active'";

$types = '';
$params = [];

if ($query !== '') {
    $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query);
    $like = '%' . $escaped . '%';
    $sql .= ' AND (s.skill_name LIKE ? OR sc.category_name LIKE ? OR ssl_tbl.description LIKE ?)';
    $types .= 'sss';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

if ($categoryId !== null) {
    $sql .= ' AND sc.category_id = ?';
    $types .= 'i';
    $params[] = $categoryId;
}

if ($mode === 'open') {
    $sql .= ' AND ssl_tbl.accepts_open_learning = 1';
} elseif ($mode === 'exchange') {
    $sql .= ' AND ssl_tbl.accepts_skill_exchange = 1';
}

if ($proficiency !== '') {
    $sql .= ' AND ssl_tbl.proficiency_level = ?';
    $types .= 's';
    $params[] = $proficiency;
}

$sql .= ' ORDER BY ssl_tbl.created_at DESC, ssl_tbl.listing_id DESC';

$listings = db_fetch_all($conn, $sql, $types, $params);

$pageTitle = 'Browse Skills';
$activeNav = 'browse';
require_once dirname(__DIR__) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1>Browse Available Skills</h1>
        <p class="muted" style="margin: 0.25rem 0 0;">
            Discover skills offered by fellow students.
        </p>
    </div>
    <?php if (is_student()): ?>
        <a class="btn btn-secondary" href="<?= e(app_url('student/listing_form.php')) ?>">Offer Your Skill</a>
    <?php endif; ?>
</div>

<section class="card">
    <form method="get" action="<?= e(app_url('browse.php')) ?>" class="grid grid-4" style="align-items: end;">
        <div class="form-group" style="margin-bottom: 0;">
            <label for="q">Search Skill or Keyword</label>
            <input
                type="search"
                id="q"
                name="q"
                class="form-control"
                maxlength="100"
                placeholder="e.g., Python, Design, Excel..."
                value="<?= e($query) ?>"
            >
        </div>

        <div class="form-group" style="margin-bottom: 0;">
            <label for="category">Category</label>
            <select id="category" name="category" class="form-control">
                <option value="">All Categories</option>
                <?php foreach ($categories as $cat): ?>
                    <option value="<?= e((string) $cat['category_id']) ?>" <?= $categoryId === (int) $cat['category_id'] ? 'selected' : '' ?>>
                        <?= e($cat['category_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-group" style="margin-bottom: 0;">
            <label for="mode">Learning Arrangement</label>
            <select id="mode" name="mode" class="form-control">
                <option value="">Any Arrangement</option>
                <option value="open" <?= $mode === 'open' ? 'selected' : '' ?>>Open Learning (No Skill Required)</option>
                <option value="exchange" <?= $mode === 'exchange' ? 'selected' : '' ?>>Skill Exchange</option>
            </select>
        </div>

        <div style="display: flex; gap: 0.5rem; align-items: end;">
            <div class="form-group" style="margin-bottom: 0; flex: 1;">
                <label for="level">Proficiency</label>
                <select id="level" name="level" class="form-control">
                    <option value="">Any Level</option>
                    <option value="Beginner" <?= $proficiency === 'Beginner' ? 'selected' : '' ?>>Beginner</option>
                    <option value="Intermediate" <?= $proficiency === 'Intermediate' ? 'selected' : '' ?>>Intermediate</option>
                    <option value="Advanced" <?= $proficiency === 'Advanced' ? 'selected' : '' ?>>Advanced</option>
                </select>
            </div>
            <button type="submit" class="btn btn-primary">Filter</button>
            <?php if ($query !== '' || $categoryId !== null || $mode !== '' || $proficiency !== ''): ?>
                <a class="btn btn-secondary" href="<?= e(app_url('browse.php')) ?>">Reset</a>
            <?php endif; ?>
        </div>
    </form>
</section>

<p class="muted" style="margin-bottom: 1rem;">
    Showing <strong><?= e((string) count($listings)) ?></strong> active skill listing(s).
</p>

<?php if ($listings === []): ?>
    <section class="empty-state">
        <h2 style="margin-top: 0;">No matching active skills found</h2>
        <p>Try clearing your filters or searching with a broader keyword.</p>
        <a class="btn btn-secondary" href="<?= e(app_url('browse.php')) ?>">Show All Active Skills</a>
    </section>
<?php else: ?>
    <div class="grid grid-2">
        <?php foreach ($listings as $item): ?>
            <?php
            $isOwnListing = $viewerId !== null && $viewerId === (int) $item['user_id'];
            $isVerified = ($item['latest_verification_status'] ?? '') === 'Approved';
            $reviewCount = (int) ($item['provider_review_count'] ?? 0);
            ?>
            <article class="card" style="margin-bottom: 0; display: flex; flex-direction: column; justify-content: space-between;">
                <div>
                    <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 0.5rem; margin-bottom: 0.5rem;">
                        <div>
                            <h2 style="margin: 0; font-size: 1.15rem;">
                                <a href="<?= e(app_url('skill_details.php?id=' . (int) $item['listing_id'])) ?>">
                                    <?= e($item['skill_name']) ?>
                                </a>
                            </h2>
                            <small class="muted"><?= e($item['category_name']) ?></small>
                        </div>
                        <div style="display: flex; gap: 0.35rem; flex-wrap: wrap;">
                            <span class="badge badge-info"><?= e($item['proficiency_level']) ?></span>
                            <?php if ($isVerified): ?>
                                <span class="badge badge-success">Verified</span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <p style="margin: 0.5rem 0; font-size: 0.93rem;">
                        <?php
                        $desc = (string) ($item['description'] ?? '');
                        if ($desc === '') {
                            echo '<span class="muted">No description provided by the provider.</span>';
                        } else {
                            echo e(mb_strlen($desc, 'UTF-8') > 160 ? mb_substr($desc, 0, 157, 'UTF-8') . '...' : $desc);
                        }
                        ?>
                    </p>

                    <div style="font-size: 0.88rem; margin: 0.5rem 0;">
                        <strong>Provider:</strong>
                        <a href="<?= e(app_url('provider_profile.php?id=' . (int) $item['user_id'])) ?>">
                            <?= e($item['provider_name']) ?>
                        </a>
                        <?php if (!empty($item['provider_department'])): ?>
                            <span class="muted">(<?= e($item['provider_department']) ?>)</span>
                        <?php endif; ?>
                        <?php if ($reviewCount > 0): ?>
                            &middot; <span class="badge badge-success"><?= e((string) $item['provider_avg_rating']) ?>/5 (<?= e((string) $reviewCount) ?>)</span>
                        <?php endif; ?>
                    </div>

                    <div style="display: flex; gap: 0.4rem; flex-wrap: wrap; margin: 0.65rem 0;">
                        <?php if ((int) $item['accepts_open_learning'] === 1): ?>
                            <span class="badge badge-success">Open Learning</span>
                        <?php endif; ?>
                        <?php if ((int) $item['accepts_skill_exchange'] === 1): ?>
                            <span class="badge badge-warning">Skill Exchange</span>
                        <?php endif; ?>
                        <?php if ($isOwnListing): ?>
                            <span class="badge">Your Listing</span>
                        <?php endif; ?>
                    </div>
                </div>

                <div style="display: flex; gap: 0.5rem; flex-wrap: wrap; padding-top: 0.7rem; border-top: 1px solid var(--border);">
                    <a class="btn btn-secondary btn-sm" href="<?= e(app_url('skill_details.php?id=' . (int) $item['listing_id'])) ?>">View Details</a>
                    <?php if ($isOwnListing): ?>
                        <a class="btn btn-secondary btn-sm" href="<?= e(app_url('student/listing_form.php?id=' . (int) $item['listing_id'])) ?>">Edit Listing</a>
                    <?php elseif (!is_admin()): ?>
                        <a class="btn btn-primary btn-sm" href="<?= e(app_url('student/request_create.php?listing_id=' . (int) $item['listing_id'])) ?>">Request Learning</a>
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php
require_once dirname(__DIR__) . '/includes/footer.php';
