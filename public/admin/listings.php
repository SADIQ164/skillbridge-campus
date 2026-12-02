<?php
/**
 * SkillBridge Campus - Administrator Skill Listings Moderation
 *
 * Allows administrators to monitor all student skill listings across categories
 * and suspend or reactivate listings for policy compliance.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/notifications.php';

$admin = require_admin();
$conn = db();

$searchQuery = get_string('q', 100);
$statusFilter = get_string('status', 20);
if (!in_array($statusFilter, ['Active', 'Inactive', 'Suspended'], true)) {
    $statusFilter = '';
}
$categoryFilter = get_int('category_id');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fallback = 'admin/listings.php';
    require_valid_csrf($fallback);
    $action = post_string('action', 30);
    $listingId = post_int('listing_id');

    if ($listingId === null || !in_array($action, ['suspend_listing', 'reactivate_listing'], true)) {
        set_flash('error', 'Invalid listing moderation request.');
        redirect_to($fallback);
    }

    $targetStatus = $action === 'suspend_listing' ? 'Suspended' : 'Active';

    try {
        $skillLabel = '';
        db_transaction(static function (mysqli $conn) use ($listingId, $targetStatus, &$skillLabel): void {
            $listing = db_fetch_one(
                $conn,
                'SELECT ssl_tbl.listing_id, ssl_tbl.user_id, ssl_tbl.status,
                        s.skill_name, s.status AS skill_status, sc.status AS category_status
                 FROM student_skill_listings ssl_tbl
                 INNER JOIN skills s ON s.skill_id = ssl_tbl.skill_id
                 INNER JOIN skill_categories sc ON sc.category_id = s.category_id
                 WHERE ssl_tbl.listing_id = ?
                 LIMIT 1 FOR UPDATE',
                'i',
                [$listingId]
            );

            if ($listing === null) {
                throw new RuntimeException('NOT_FOUND');
            }

            $skillLabel = (string) $listing['skill_name'];

            if ($targetStatus === 'Active' && ($listing['skill_status'] !== 'Active' || $listing['category_status'] !== 'Active')) {
                throw new RuntimeException('CATALOG_INACTIVE');
            }

            $stmt = db_exec(
                $conn,
                'UPDATE student_skill_listings SET status = ? WHERE listing_id = ?',
                'si',
                [$targetStatus, $listingId]
            );
            $stmt->close();

            $notifMsg = $targetStatus === 'Suspended'
                ? sprintf('Your skill listing for "%s" was suspended by an administrator for policy review.', $skillLabel)
                : sprintf('Your skill listing for "%s" has been reactivated by an administrator.', $skillLabel);

            notify_user(
                $conn,
                (int) $listing['user_id'],
                $notifMsg,
                'Listing Moderation Update',
                APP_NAME . ': Skill Listing ' . $targetStatus,
                'student/my_listings.php'
            );
        });

        set_flash('success', sprintf('Listing "%s" updated to %s.', $skillLabel, $targetStatus));
    } catch (RuntimeException $e) {
        if ($e->getMessage() === 'CATALOG_INACTIVE') {
            set_flash('error', 'Cannot activate listing because its catalog skill or category is currently Inactive.');
        } else {
            set_flash('error', 'Skill listing not found.');
        }
    }

    redirect_to($fallback);
}

$categories = db_fetch_all(
    $conn,
    'SELECT category_id, category_name FROM skill_categories ORDER BY category_name ASC'
);

$sql = "SELECT ssl_tbl.listing_id, ssl_tbl.proficiency_level, ssl_tbl.status,
               ssl_tbl.accepts_open_learning, ssl_tbl.accepts_skill_exchange, ssl_tbl.created_at,
               s.skill_name, sc.category_name,
               u.user_id AS provider_id, u.full_name AS provider_name, u.account_status AS provider_status,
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
        WHERE 1 = 1";

$types = '';
$params = [];

if ($searchQuery !== '') {
    $like = '%' . $searchQuery . '%';
    $sql .= ' AND (s.skill_name LIKE ? OR u.full_name LIKE ? OR sc.category_name LIKE ?)';
    $types .= 'sss';
    array_push($params, $like, $like, $like);
}

if ($statusFilter !== '') {
    $sql .= ' AND ssl_tbl.status = ?';
    $types .= 's';
    $params[] = $statusFilter;
}

if ($categoryFilter !== null) {
    $sql .= ' AND sc.category_id = ?';
    $types .= 'i';
    $params[] = $categoryFilter;
}

$sql .= " ORDER BY FIELD(ssl_tbl.status, 'Suspended', 'Active', 'Inactive'), ssl_tbl.created_at DESC";
$listings = db_fetch_all($conn, $sql, $types, $params);

$pageTitle = 'Monitor Skill Listings';
$activeNav = 'admin_listings';
require_once dirname(__DIR__, 2) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1>Monitor Skill Listings</h1>
        <p class="muted" style="margin: 0.25rem 0 0;">
            Review peer skill offerings across the university and suspend or reactivate listings as needed.
        </p>
    </div>
</div>

<section class="card">
    <form method="get" action="<?= e(app_url('admin/listings.php')) ?>" class="grid grid-4" style="align-items: end;">
        <div class="form-group" style="margin-bottom: 0;">
            <label for="q">Search</label>
            <input type="search" id="q" name="q" class="form-control" placeholder="Skill, category, provider..." value="<?= e($searchQuery) ?>">
        </div>

        <div class="form-group" style="margin-bottom: 0;">
            <label for="category_id">Category</label>
            <select id="category_id" name="category_id" class="form-control">
                <option value="">All Categories</option>
                <?php foreach ($categories as $cat): ?>
                    <option value="<?= e((string) $cat['category_id']) ?>" <?= $categoryFilter === (int) $cat['category_id'] ? 'selected' : '' ?>>
                        <?= e($cat['category_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-group" style="margin-bottom: 0;">
            <label for="status">Listing Status</label>
            <select id="status" name="status" class="form-control">
                <option value="">All Statuses</option>
                <?php foreach (['Active', 'Inactive', 'Suspended'] as $st): ?>
                    <option value="<?= e($st) ?>" <?= $statusFilter === $st ? 'selected' : '' ?>><?= e($st) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div style="display: flex; gap: 0.5rem;">
            <button type="submit" class="btn btn-primary">Filter</button>
            <a class="btn btn-secondary" href="<?= e(app_url('admin/listings.php')) ?>">Reset</a>
        </div>
    </form>
</section>

<section class="card">
    <h2 class="card-title">Student Skill Listings (<?= e((string) count($listings)) ?>)</h2>
    <?php if ($listings === []): ?>
        <div class="empty-state">No skill listings match your search filters.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Skill &amp; Category</th>
                        <th>Provider</th>
                        <th>Modes &amp; Verification</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($listings as $item): ?>
                        <?php
                        $lStatus = (string) $item['status'];
                        $badgeClass = match ($lStatus) {
                            'Active'    => 'badge-success',
                            'Inactive'  => 'badge-warning',
                            'Suspended' => 'badge-danger',
                            default     => '',
                        };
                        ?>
                        <tr>
                            <td>
                                <strong><?= e($item['skill_name']) ?></strong>
                                <span class="badge badge-info"><?= e($item['proficiency_level']) ?></span><br>
                                <small class="muted"><?= e($item['category_name']) ?></small>
                            </td>
                            <td>
                                <?= e($item['provider_name']) ?><br>
                                <small class="muted">Account: <?= e($item['provider_status']) ?></small>
                            </td>
                            <td>
                                <?php if ((int) $item['accepts_open_learning'] === 1): ?>
                                    <span class="badge badge-success">Open Learning</span>
                                <?php endif; ?>
                                <?php if ((int) $item['accepts_skill_exchange'] === 1): ?>
                                    <span class="badge badge-warning">Skill Exchange</span>
                                <?php endif; ?>
                                <?php if (($item['latest_verification_status'] ?? '') === 'Approved'): ?>
                                    <span class="badge badge-success">Verified</span>
                                <?php elseif (($item['latest_verification_status'] ?? '') === 'Pending'): ?>
                                    <span class="badge badge-info">Verification Pending</span>
                                <?php endif; ?>
                            </td>
                            <td><span class="badge <?= e($badgeClass) ?>"><?= e($lStatus) ?></span></td>
                            <td>
                                <div style="display: flex; gap: 0.4rem; flex-wrap: wrap;">
                                    <a class="btn btn-secondary btn-sm" href="<?= e(app_url('skill_details.php?id=' . (int) $item['listing_id'])) ?>">Inspect</a>
                                    <?php if ($lStatus !== 'Suspended'): ?>
                                        <form method="post" action="<?= e(app_url('admin/listings.php')) ?>" class="inline-form">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="suspend_listing">
                                            <input type="hidden" name="listing_id" value="<?= e((string) $item['listing_id']) ?>">
                                            <button
                                                type="submit"
                                                class="btn btn-danger btn-sm"
                                                data-confirm="Suspend this skill listing? It will be hidden from students."
                                            >Suspend</button>
                                        </form>
                                    <?php else: ?>
                                        <form method="post" action="<?= e(app_url('admin/listings.php')) ?>" class="inline-form">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="reactivate_listing">
                                            <input type="hidden" name="listing_id" value="<?= e((string) $item['listing_id']) ?>">
                                            <button type="submit" class="btn btn-primary btn-sm">Reactivate</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php
require_once dirname(__DIR__, 2) . '/includes/footer.php';
