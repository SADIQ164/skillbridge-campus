<?php
/**
 * SkillBridge Campus - Administrator Skill Categories & Skills Catalog Management
 *
 * Administrators can create, view, edit, and deactivate skill categories and
 * catalog skills. Deactivation is used instead of deletion to preserve referential
 * integrity for existing student listings and learning history.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

$admin = require_admin();
$adminId = (int) $admin['user_id'];
$conn = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf('admin/categories.php');
    $action = post_string('action', 40);

    if ($action === 'create_category') {
        $name = post_string('category_name', 100);
        $description = post_string('description', 1000);

        $errors = [];
        if ($name === '' || mb_strlen($name, 'UTF-8') < 2) {
            $errors[] = 'Category name must be at least 2 characters.';
        }

        if ($errors === []) {
            $dup = db_fetch_one(
                $conn,
                'SELECT category_id FROM skill_categories WHERE LOWER(category_name) = LOWER(?) LIMIT 1',
                's',
                [$name]
            );
            if ($dup !== null) {
                $errors[] = 'A skill category with that name already exists.';
            }
        }

        if ($errors !== []) {
            set_old_input($_POST);
            set_validation_errors($errors);
            redirect_to('admin/categories.php');
        }

        try {
            $descParam = $description !== '' ? $description : null;
            $stmt = db_exec(
                $conn,
                "INSERT INTO skill_categories (category_name, description, status) VALUES (?, ?, 'Active')",
                'ss',
                [$name, $descParam]
            );
            $stmt->close();

            clear_old_input();
            set_flash('success', 'Skill category "' . $name . '" created.');
            redirect_to('admin/categories.php');
        } catch (mysqli_sql_exception $e) {
            set_old_input($_POST);
            if ((int) $e->getCode() === 1062) {
                set_validation_errors(['A skill category with that name already exists.']);
            } else {
                error_log('[SkillBridge Category Create Error] ' . $e->getMessage());
                set_flash('error', 'Failed to create skill category.');
            }
            redirect_to('admin/categories.php');
        }
    }

    if ($action === 'update_category') {
        $categoryId = post_int('category_id');
        $name = post_string('category_name', 100);
        $description = post_string('description', 1000);

        $errors = [];
        if ($categoryId === null) {
            $errors[] = 'Invalid category selected.';
        }
        if ($name === '' || mb_strlen($name, 'UTF-8') < 2) {
            $errors[] = 'Category name must be at least 2 characters.';
        }

        if ($errors === []) {
            $existing = db_fetch_one(
                $conn,
                'SELECT category_id FROM skill_categories WHERE category_id = ? LIMIT 1',
                'i',
                [$categoryId]
            );
            if ($existing === null) {
                $errors[] = 'The selected skill category does not exist.';
            } else {
                $dup = db_fetch_one(
                    $conn,
                    'SELECT category_id FROM skill_categories WHERE LOWER(category_name) = LOWER(?) AND category_id <> ? LIMIT 1',
                    'si',
                    [$name, $categoryId]
                );
                if ($dup !== null) {
                    $errors[] = 'Another skill category already uses that name.';
                }
            }
        }

        if ($errors !== []) {
            set_validation_errors($errors);
            redirect_to('admin/categories.php' . ($categoryId ? '?edit_category=' . $categoryId : ''));
        }

        $descParam = $description !== '' ? $description : null;
        $stmt = db_exec(
            $conn,
            'UPDATE skill_categories SET category_name = ?, description = ? WHERE category_id = ?',
            'ssi',
            [$name, $descParam, $categoryId]
        );
        $stmt->close();

        set_flash('success', 'Skill category updated successfully.');
        redirect_to('admin/categories.php');
    }

    if ($action === 'toggle_category_status') {
        $categoryId = post_int('category_id');
        $newStatus = post_string('new_status', 20);

        if ($categoryId === null || !in_array($newStatus, ['Active', 'Inactive'], true)) {
            set_flash('error', 'Invalid category status change request.');
            redirect_to('admin/categories.php');
        }

        $existing = db_fetch_one(
            $conn,
            'SELECT category_id, category_name FROM skill_categories WHERE category_id = ? LIMIT 1',
            'i',
            [$categoryId]
        );
        if ($existing === null) {
            set_flash('error', 'Skill category not found.');
            redirect_to('admin/categories.php');
        }

        $stmt = db_exec(
            $conn,
            'UPDATE skill_categories SET status = ? WHERE category_id = ?',
            'si',
            [$newStatus, $categoryId]
        );
        $stmt->close();

        set_flash(
            'success',
            sprintf('Category "%s" is now %s.', (string) $existing['category_name'], $newStatus)
        );
        redirect_to('admin/categories.php');
    }

    if ($action === 'create_skill') {
        $categoryId = post_int('category_id');
        $skillName = post_string('skill_name', 100);
        $description = post_string('description', 1000);

        $errors = [];
        if ($categoryId === null) {
            $errors[] = 'Please select a category.';
        } else {
            $cat = db_fetch_one(
                $conn,
                'SELECT category_id FROM skill_categories WHERE category_id = ? LIMIT 1',
                'i',
                [$categoryId]
            );
            if ($cat === null) {
                $errors[] = 'Selected category does not exist.';
            }
        }

        if ($skillName === '' || mb_strlen($skillName, 'UTF-8') < 2) {
            $errors[] = 'Skill name must be at least 2 characters.';
        }

        if ($errors === [] && $categoryId !== null) {
            $dup = db_fetch_one(
                $conn,
                'SELECT skill_id FROM skills WHERE category_id = ? AND LOWER(skill_name) = LOWER(?) LIMIT 1',
                'is',
                [$categoryId, $skillName]
            );
            if ($dup !== null) {
                $errors[] = 'That skill name already exists inside the selected category.';
            }
        }

        if ($errors !== []) {
            set_old_input($_POST);
            set_validation_errors($errors);
            redirect_to('admin/categories.php');
        }

        try {
            $descParam = $description !== '' ? $description : null;
            $stmt = db_exec(
                $conn,
                "INSERT INTO skills (category_id, skill_name, description, status) VALUES (?, ?, ?, 'Active')",
                'iss',
                [$categoryId, $skillName, $descParam]
            );
            $stmt->close();

            clear_old_input();
            set_flash('success', 'Skill "' . $skillName . '" added to catalog.');
            redirect_to('admin/categories.php');
        } catch (mysqli_sql_exception $e) {
            set_old_input($_POST);
            if ((int) $e->getCode() === 1062) {
                set_validation_errors(['That skill name already exists inside the selected category.']);
            } else {
                error_log('[SkillBridge Skill Create Error] ' . $e->getMessage());
                set_flash('error', 'Unable to add skill.');
            }
            redirect_to('admin/categories.php');
        }
    }

    if ($action === 'update_skill') {
        $skillId = post_int('skill_id');
        $categoryId = post_int('category_id');
        $skillName = post_string('skill_name', 100);
        $description = post_string('description', 1000);

        $errors = [];
        if ($skillId === null) {
            $errors[] = 'Invalid skill selected.';
        }
        if ($categoryId === null) {
            $errors[] = 'Please select a valid category.';
        }
        if ($skillName === '' || mb_strlen($skillName, 'UTF-8') < 2) {
            $errors[] = 'Skill name must be at least 2 characters.';
        }

        if ($errors === []) {
            $existingSkill = db_fetch_one(
                $conn,
                'SELECT skill_id FROM skills WHERE skill_id = ? LIMIT 1',
                'i',
                [$skillId]
            );
            $existingCat = db_fetch_one(
                $conn,
                'SELECT category_id FROM skill_categories WHERE category_id = ? LIMIT 1',
                'i',
                [$categoryId]
            );

            if ($existingSkill === null) {
                $errors[] = 'Skill record not found.';
            } elseif ($existingCat === null) {
                $errors[] = 'Target category does not exist.';
            } else {
                $dup = db_fetch_one(
                    $conn,
                    'SELECT skill_id FROM skills WHERE category_id = ? AND LOWER(skill_name) = LOWER(?) AND skill_id <> ? LIMIT 1',
                    'isi',
                    [$categoryId, $skillName, $skillId]
                );
                if ($dup !== null) {
                    $errors[] = 'Another skill with that name already exists in the selected category.';
                }
            }
        }

        if ($errors !== []) {
            set_validation_errors($errors);
            redirect_to('admin/categories.php' . ($skillId ? '?edit_skill=' . $skillId : ''));
        }

        $descParam = $description !== '' ? $description : null;
        $stmt = db_exec(
            $conn,
            'UPDATE skills SET category_id = ?, skill_name = ?, description = ? WHERE skill_id = ?',
            'issi',
            [$categoryId, $skillName, $descParam, $skillId]
        );
        $stmt->close();

        set_flash('success', 'Skill "' . $skillName . '" updated.');
        redirect_to('admin/categories.php');
    }

    if ($action === 'toggle_skill_status') {
        $skillId = post_int('skill_id');
        $newStatus = post_string('new_status', 20);

        if ($skillId === null || !in_array($newStatus, ['Active', 'Inactive'], true)) {
            set_flash('error', 'Invalid skill status change request.');
            redirect_to('admin/categories.php');
        }

        $existing = db_fetch_one(
            $conn,
            'SELECT skill_id, skill_name FROM skills WHERE skill_id = ? LIMIT 1',
            'i',
            [$skillId]
        );
        if ($existing === null) {
            set_flash('error', 'Skill not found.');
            redirect_to('admin/categories.php');
        }

        $stmt = db_exec(
            $conn,
            'UPDATE skills SET status = ? WHERE skill_id = ?',
            'si',
            [$newStatus, $skillId]
        );
        $stmt->close();

        set_flash('success', sprintf('Skill "%s" is now %s.', (string) $existing['skill_name'], $newStatus));
        redirect_to('admin/categories.php');
    }

    if ($action === 'mark_skill_request_read') {
        $notificationId = post_int('notification_id');
        if ($notificationId !== null) {
            $stmt = db_exec(
                $conn,
                'UPDATE notifications SET is_read = 1 WHERE notification_id = ? AND user_id = ?',
                'ii',
                [$notificationId, $adminId]
            );
            $stmt->close();
        }
        redirect_to('admin/categories.php');
    }

    set_flash('error', 'Unsupported action requested.');
    redirect_to('admin/categories.php');
}

// Fetch categories with skill & listing counts
$categories = db_fetch_all(
    $conn,
    'SELECT sc.category_id, sc.category_name, sc.description, sc.status,
            COUNT(DISTINCT s.skill_id) AS skill_count,
            COUNT(DISTINCT ssl_tbl.listing_id) AS listing_count
     FROM skill_categories sc
     LEFT JOIN skills s ON s.category_id = sc.category_id
     LEFT JOIN student_skill_listings ssl_tbl ON ssl_tbl.skill_id = s.skill_id
     GROUP BY sc.category_id, sc.category_name, sc.description, sc.status
     ORDER BY sc.category_name ASC'
);

// Fetch all catalog skills with category info and listing count
$skills = db_fetch_all(
    $conn,
    'SELECT s.skill_id, s.category_id, s.skill_name, s.description, s.status,
            sc.category_name, sc.status AS category_status,
            COUNT(ssl_tbl.listing_id) AS listing_count
     FROM skills s
     INNER JOIN skill_categories sc ON sc.category_id = s.category_id
     LEFT JOIN student_skill_listings ssl_tbl ON ssl_tbl.skill_id = s.skill_id
     GROUP BY s.skill_id, s.category_id, s.skill_name, s.description, s.status, sc.category_name, sc.status
     ORDER BY sc.category_name ASC, s.skill_name ASC'
);

// Fetch pending student requests for new skills (stored in notifications)
$skillRequests = db_fetch_all(
    $conn,
    "SELECT notification_id, message, is_read, created_at
     FROM notifications
     WHERE user_id = ? AND notification_type = 'Skill Addition Request'
     ORDER BY is_read ASC, created_at DESC
     LIMIT 10",
    'i',
    [$adminId]
);

$editCategoryId = get_int('edit_category');
$editCategory = null;
if ($editCategoryId !== null) {
    foreach ($categories as $c) {
        if ((int) $c['category_id'] === $editCategoryId) {
            $editCategory = $c;
            break;
        }
    }
}

$editSkillId = get_int('edit_skill');
$editSkill = null;
if ($editSkillId !== null) {
    foreach ($skills as $sk) {
        if ((int) $sk['skill_id'] === $editSkillId) {
            $editSkill = $sk;
            break;
        }
    }
}

$pageTitle = 'Manage Skill Categories & Catalog';
$activeNav = 'admin_categories';
require_once dirname(__DIR__, 2) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1>Skill Categories &amp; Catalog Management</h1>
        <p class="muted" style="margin: 0.25rem 0 0;">
            Create, edit, and deactivate categories and catalog skills. Categories referenced by student listings are deactivated rather than deleted.
        </p>
    </div>
</div>

<?php if ($skillRequests !== []): ?>
    <section class="card">
        <h2 class="card-title">Student Skill &amp; Category Requests</h2>
        <div style="display: flex; flex-direction: column; gap: 0.65rem;">
            <?php foreach ($skillRequests as $req): ?>
                <div style="display: flex; justify-content: space-between; align-items: center; gap: 1rem; padding: 0.75rem 0.9rem; border: 1px solid var(--border); border-radius: 8px; background: <?= (int) $req['is_read'] === 0 ? 'var(--warning-bg)' : 'var(--surface-subtle)' ?>;">
                    <div>
                        <div style="font-size: 0.93rem;"><?= e($req['message']) ?></div>
                        <small class="muted"><?= e($req['created_at']) ?></small>
                    </div>
                    <?php if ((int) $req['is_read'] === 0): ?>
                        <form method="post" action="<?= e(app_url('admin/categories.php')) ?>" class="inline-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="mark_skill_request_read">
                            <input type="hidden" name="notification_id" value="<?= e((string) $req['notification_id']) ?>">
                            <button type="submit" class="btn btn-secondary btn-sm">Mark Reviewed</button>
                        </form>
                    <?php else: ?>
                        <span class="badge">Reviewed</span>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>

<div class="grid grid-2">
    <section class="card">
        <h2 class="card-title"><?= $editCategory ? 'Edit Skill Category' : 'Add Skill Category' ?></h2>
        <form method="post" action="<?= e(app_url('admin/categories.php')) ?>" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="<?= $editCategory ? 'update_category' : 'create_category' ?>">
            <?php if ($editCategory): ?>
                <input type="hidden" name="category_id" value="<?= e((string) $editCategory['category_id']) ?>">
            <?php endif; ?>

            <div class="form-group">
                <label for="category_name">Category Name</label>
                <input
                    type="text"
                    id="category_name"
                    name="category_name"
                    class="form-control"
                    maxlength="100"
                    required
                    value="<?= e($editCategory ? (string) $editCategory['category_name'] : old('category_name')) ?>"
                >
            </div>

            <div class="form-group">
                <label for="category_description">Description <span class="muted">(Optional)</span></label>
                <textarea
                    id="category_description"
                    name="description"
                    class="form-control"
                    rows="3"
                ><?= e($editCategory ? (string) ($editCategory['description'] ?? '') : old('description')) ?></textarea>
            </div>

            <div style="display: flex; gap: 0.6rem; flex-wrap: wrap;">
                <button type="submit" class="btn btn-primary">
                    <?= $editCategory ? 'Save Category Changes' : 'Create Category' ?>
                </button>
                <?php if ($editCategory): ?>
                    <a class="btn btn-secondary" href="<?= e(app_url('admin/categories.php')) ?>">Cancel Edit</a>
                <?php endif; ?>
            </div>
        </form>
    </section>

    <section class="card">
        <h2 class="card-title"><?= $editSkill ? 'Edit Catalog Skill' : 'Add Skill to Category' ?></h2>
        <form method="post" action="<?= e(app_url('admin/categories.php')) ?>" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="<?= $editSkill ? 'update_skill' : 'create_skill' ?>">
            <?php if ($editSkill): ?>
                <input type="hidden" name="skill_id" value="<?= e((string) $editSkill['skill_id']) ?>">
            <?php endif; ?>

            <div class="form-group">
                <label for="skill_category_id">Category</label>
                <select id="skill_category_id" name="category_id" class="form-control" required>
                    <option value="">Select category...</option>
                    <?php
                    $selectedCatId = $editSkill ? (int) $editSkill['category_id'] : (int) old('category_id', '0');
                    foreach ($categories as $cat):
                    ?>
                        <option value="<?= e((string) $cat['category_id']) ?>" <?= $selectedCatId === (int) $cat['category_id'] ? 'selected' : '' ?>>
                            <?= e($cat['category_name']) ?><?= $cat['status'] !== 'Active' ? ' (Inactive)' : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label for="skill_name">Skill Name</label>
                <input
                    type="text"
                    id="skill_name"
                    name="skill_name"
                    class="form-control"
                    maxlength="100"
                    required
                    value="<?= e($editSkill ? (string) $editSkill['skill_name'] : old('skill_name')) ?>"
                >
            </div>

            <div class="form-group">
                <label for="skill_description">Description <span class="muted">(Optional)</span></label>
                <textarea
                    id="skill_description"
                    name="description"
                    class="form-control"
                    rows="3"
                ><?= e($editSkill ? (string) ($editSkill['description'] ?? '') : '') ?></textarea>
            </div>

            <div style="display: flex; gap: 0.6rem; flex-wrap: wrap;">
                <button type="submit" class="btn btn-primary">
                    <?= $editSkill ? 'Save Skill Changes' : 'Add Skill' ?>
                </button>
                <?php if ($editSkill): ?>
                    <a class="btn btn-secondary" href="<?= e(app_url('admin/categories.php')) ?>">Cancel Edit</a>
                <?php endif; ?>
            </div>
        </form>
    </section>
</div>

<section class="card">
    <h2 class="card-title">Existing Skill Categories (<?= e((string) count($categories)) ?>)</h2>
    <?php if ($categories === []): ?>
        <div class="empty-state">No skill categories have been created yet.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Category Name</th>
                        <th>Description</th>
                        <th>Skills</th>
                        <th>Listings</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($categories as $cat): ?>
                        <?php $isActive = $cat['status'] === 'Active'; ?>
                        <tr>
                            <td><strong><?= e($cat['category_name']) ?></strong></td>
                            <td><?= e($cat['description'] ?? '—') ?></td>
                            <td><?= e((string) $cat['skill_count']) ?></td>
                            <td><?= e((string) $cat['listing_count']) ?></td>
                            <td>
                                <span class="badge <?= $isActive ? 'badge-success' : 'badge-warning' ?>">
                                    <?= e($cat['status']) ?>
                                </span>
                            </td>
                            <td>
                                <div style="display: flex; gap: 0.4rem; flex-wrap: wrap;">
                                    <a class="btn btn-secondary btn-sm" href="<?= e(app_url('admin/categories.php?edit_category=' . (int) $cat['category_id'])) ?>">Edit</a>
                                    <form method="post" action="<?= e(app_url('admin/categories.php')) ?>" class="inline-form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="toggle_category_status">
                                        <input type="hidden" name="category_id" value="<?= e((string) $cat['category_id']) ?>">
                                        <input type="hidden" name="new_status" value="<?= $isActive ? 'Inactive' : 'Active' ?>">
                                        <button
                                            type="submit"
                                            class="btn btn-secondary btn-sm"
                                            data-confirm="<?= e($isActive ? 'Deactivate this category? Existing listings will be preserved.' : 'Reactivate this category?') ?>"
                                        >
                                            <?= $isActive ? 'Deactivate' : 'Activate' ?>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<section class="card">
    <h2 class="card-title">Catalog Skills (<?= e((string) count($skills)) ?>)</h2>
    <?php if ($skills === []): ?>
        <div class="empty-state">No skills have been added yet.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Skill</th>
                        <th>Category</th>
                        <th>Listings</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($skills as $sk): ?>
                        <?php $skActive = $sk['status'] === 'Active'; ?>
                        <tr>
                            <td>
                                <strong><?= e($sk['skill_name']) ?></strong>
                                <?php if (!empty($sk['description'])): ?>
                                    <br><small class="muted"><?= e($sk['description']) ?></small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?= e($sk['category_name']) ?>
                                <?php if ($sk['category_status'] !== 'Active'): ?>
                                    <span class="badge badge-warning">Category Inactive</span>
                                <?php endif; ?>
                            </td>
                            <td><?= e((string) $sk['listing_count']) ?></td>
                            <td>
                                <span class="badge <?= $skActive ? 'badge-success' : 'badge-warning' ?>">
                                    <?= e($sk['status']) ?>
                                </span>
                            </td>
                            <td>
                                <div style="display: flex; gap: 0.4rem; flex-wrap: wrap;">
                                    <a class="btn btn-secondary btn-sm" href="<?= e(app_url('admin/categories.php?edit_skill=' . (int) $sk['skill_id'])) ?>">Edit</a>
                                    <form method="post" action="<?= e(app_url('admin/categories.php')) ?>" class="inline-form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="toggle_skill_status">
                                        <input type="hidden" name="skill_id" value="<?= e((string) $sk['skill_id']) ?>">
                                        <input type="hidden" name="new_status" value="<?= $skActive ? 'Inactive' : 'Active' ?>">
                                        <button type="submit" class="btn btn-secondary btn-sm">
                                            <?= $skActive ? 'Deactivate' : 'Activate' ?>
                                        </button>
                                    </form>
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
clear_old_input();
require_once dirname(__DIR__, 2) . '/includes/footer.php';
