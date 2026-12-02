<?php
/**
 * SkillBridge Campus - Platform Landing Page
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth.php';

$conn = db();
$user = current_user();

// Fetch active categories with counts of currently available active listings
$categories = db_fetch_all(
    $conn,
    "SELECT sc.category_id, sc.category_name, sc.description,
            COUNT(ssl_tbl.listing_id) AS active_listing_count
     FROM skill_categories sc
     LEFT JOIN skills s ON s.category_id = sc.category_id AND s.status = 'Active'
     LEFT JOIN student_skill_listings ssl_tbl ON ssl_tbl.skill_id = s.skill_id AND ssl_tbl.status = 'Active'
     LEFT JOIN users u ON u.user_id = ssl_tbl.user_id AND u.role = 'Student' AND u.account_status = 'Active'
     WHERE sc.status = 'Active'
     GROUP BY sc.category_id, sc.category_name, sc.description
     ORDER BY sc.category_name ASC"
);

// Count total currently requestable listings
$totalRow = db_fetch_one(
    $conn,
    "SELECT COUNT(*) AS cnt
     FROM student_skill_listings ssl_tbl
     INNER JOIN skills s ON s.skill_id = ssl_tbl.skill_id
     INNER JOIN skill_categories sc ON sc.category_id = s.category_id
     INNER JOIN users u ON u.user_id = ssl_tbl.user_id
     WHERE ssl_tbl.status = 'Active'
       AND s.status = 'Active'
       AND sc.status = 'Active'
       AND u.role = 'Student'
       AND u.account_status = 'Active'"
);
$totalActiveListings = $totalRow ? (int) $totalRow['cnt'] : 0;

$pageTitle = 'Home';
$activeNav = 'home';
require_once dirname(__DIR__) . '/includes/header.php';
?>

<section class="card" style="padding: 2rem;">
    <div style="max-width: 780px;">
        <span class="badge badge-success" style="margin-bottom: 0.75rem;">100% Free University Peer Learning</span>
        <h1 style="margin: 0 0 0.75rem; font-size: 2rem; line-height: 1.2;">
            Learn Together. Grow Together. Succeed Together.
        </h1>
        <p class="muted" style="font-size: 1.05rem; margin: 0 0 1.25rem;">
            <?= e(APP_NAME) ?> connects students across campus to share knowledge freely. Request
            <strong>Open Learning</strong> even if you do not have a skill to offer yet, or propose a
            <strong>Skill Exchange</strong> when you want to trade expertise.
        </p>

        <form method="get" action="<?= e(app_url('browse.php')) ?>" style="display: flex; gap: 0.6rem; flex-wrap: wrap; margin-bottom: 1.25rem;">
            <input
                type="search"
                name="q"
                class="form-control"
                style="flex: 1; min-width: 220px;"
                placeholder="Search skills (e.g., Graphic Design, Python, Excel, Public Speaking)..."
                aria-label="Search skills"
            >
            <button type="submit" class="btn btn-primary">Search Skills</button>
        </form>

        <div style="display: flex; gap: 0.65rem; flex-wrap: wrap;">
            <a class="btn btn-primary" href="<?= e(app_url('browse.php')) ?>">
                Browse <?= e((string) $totalActiveListings) ?> Active Skill(s)
            </a>
            <?php if ($user === null): ?>
                <a class="btn btn-secondary" href="<?= e(app_url('register.php')) ?>">Create Student Account</a>
                <a class="btn btn-secondary" href="<?= e(app_url('login.php')) ?>">Student Login</a>
            <?php elseif ($user['role'] === 'Student'): ?>
                <a class="btn btn-secondary" href="<?= e(app_url('student/dashboard.php')) ?>">Go to My Dashboard</a>
                <a class="btn btn-secondary" href="<?= e(app_url('student/listing_form.php')) ?>">Offer a Skill</a>
            <?php else: ?>
                <a class="btn btn-secondary" href="<?= e(app_url('admin/dashboard.php')) ?>">Administration Console</a>
            <?php endif; ?>
        </div>
    </div>
</section>

<section class="grid grid-3" style="margin-bottom: 1.5rem;">
    <article class="card" style="margin-bottom: 0;">
        <h2 class="card-title">Open Learning (No Skill Required)</h2>
        <p class="muted" style="margin: 0;">
            Learn new skills and grow your knowledge, even without a skill to offer.
        </p>
    </article>

    <article class="card" style="margin-bottom: 0;">
        <h2 class="card-title">Optional Skill Exchange</h2>
        <p class="muted" style="margin: 0;">
Share what you know and learn something new through mutual skill exchange. 
        </p>
    </article>

    <article class="card" style="margin-bottom: 0;">
        <h2 class="card-title">Sessions, Reviews &amp; Badges</h2>
        <p class="muted" style="margin: 0;">
            Track your learning journey, Share feedback, and earn badges for your progress.
        </p>
    </article>
</section>

<section class="card">
    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.5rem; margin-bottom: 1rem;">
        <h2 class="card-title" style="margin: 0;">Explore Skill Categories</h2>
        <a href="<?= e(app_url('browse.php')) ?>">View all listings</a>
    </div>

    <?php if ($categories === []): ?>
        <div class="empty-state">No active skill categories are configured yet.</div>
    <?php else: ?>
        <div class="grid grid-3">
            <?php foreach ($categories as $cat): ?>
                <a
                    href="<?= e(app_url('browse.php?category=' . (int) $cat['category_id'])) ?>"
                    style="display: block; padding: 1rem; border: 1px solid var(--border); border-radius: 8px; background: var(--surface-subtle); color: inherit; text-decoration: none;"
                >
                    <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 0.5rem;">
                        <strong><?= e($cat['category_name']) ?></strong>
                        <span class="badge badge-info"><?= e((string) $cat['active_listing_count']) ?></span>
                    </div>
                    <?php if (!empty($cat['description'])): ?>
                        <p class="muted" style="margin: 0.45rem 0 0; font-size: 0.88rem;"><?= e($cat['description']) ?></p>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<?php
require_once dirname(__DIR__) . '/includes/footer.php';
