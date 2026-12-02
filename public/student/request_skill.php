<?php
/**
 * SkillBridge Campus - Student Request for New Catalog Skill
 *
 * Students cannot directly create categories or catalog skills. If a skill
 * they wish to teach is missing, they can request it under an existing
 * category or suggest a new category for administrator review.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/notifications.php';

$student = require_student();
$conn = db();

$activeCategories = db_fetch_all(
    $conn,
    "SELECT category_id, category_name
     FROM skill_categories
     WHERE status = 'Active'
     ORDER BY category_name ASC"
);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf('student/request_skill.php');

    $categoryId = post_int('category_id');
    $suggestedCategoryName = post_string('suggested_category', 100);
    $skillName = post_string('skill_name', 100);
    $notes = post_string('notes', 500);

    $errors = [];
    $selectedCategory = null;

    if ($categoryId !== null && $suggestedCategoryName !== '') {
        $errors[] = 'Choose an existing category or suggest a new one, not both.';
    } elseif ($categoryId === null && $suggestedCategoryName === '') {
        $errors[] = 'Choose an existing category or enter a suggested category name.';
    } elseif ($categoryId !== null) {
        $selectedCategory = db_fetch_one(
            $conn,
            "SELECT category_id, category_name FROM skill_categories WHERE category_id = ? AND status = 'Active' LIMIT 1",
            'i',
            [$categoryId]
        );
        if ($selectedCategory === null) {
            $errors[] = 'The selected skill category is invalid or inactive.';
        }
    } else {
        if (mb_strlen($suggestedCategoryName, 'UTF-8') < 2) {
            $errors[] = 'Suggested category name must be at least 2 characters.';
        }
    }

    if ($skillName === '' || mb_strlen($skillName, 'UTF-8') < 2) {
        $errors[] = 'Suggested skill name must be at least 2 characters.';
    }

    if ($errors === [] && $selectedCategory !== null) {
        $existingSkill = db_fetch_one(
            $conn,
            'SELECT skill_id, status FROM skills WHERE category_id = ? AND LOWER(skill_name) = LOWER(?) LIMIT 1',
            'is',
            [$categoryId, $skillName]
        );
        if ($existingSkill !== null && $existingSkill['status'] === 'Active') {
            $errors[] = 'This skill already exists in "' . (string) $selectedCategory['category_name'] . '". You can select it directly when creating a skill listing.';
        }
    }

    if ($errors !== []) {
        set_old_input($_POST);
        set_validation_errors($errors);
        redirect_to('student/request_skill.php');
    }

    $admins = db_fetch_all(
        $conn,
        "SELECT user_id FROM users WHERE role = 'Administrator' AND account_status = 'Active'"
    );

    if ($admins === []) {
        set_flash('warning', 'No active administrators are available to receive your request right now. Please try again later.');
        redirect_to('student/request_skill.php');
    }

    $categoryType = $selectedCategory !== null ? 'existing category' : 'suggested category';
    $categoryName = $selectedCategory !== null
        ? (string) $selectedCategory['category_name']
        : $suggestedCategoryName;
    $message = sprintf(
        'Skill addition requested by %s (%s): "%s" under %s "%s".%s',
        (string) $student['full_name'],
        (string) ($student['student_id'] ?? 'Student'),
        $skillName,
        $categoryType,
        $categoryName,
        $notes !== '' ? ' Details: ' . $notes : ''
    );

    db_transaction(static function (mysqli $conn) use ($message, $skillName): void {
        notify_active_admins(
            $conn,
            $message,
            'Skill Addition Request',
            'New Skill/Category Request: ' . $skillName,
            'admin/categories.php'
        );
    });

    clear_old_input();
    set_flash('success', 'Your request to add "' . $skillName . '" has been sent to the platform administrators.');
    redirect_to('student/dashboard.php');
}

$pageTitle = 'Request New Skill';
$activeNav = 'my_listings';
require_once dirname(__DIR__, 2) . '/includes/header.php';
?>

<section class="card form-card">
    <h1 class="card-title">Request a New Skill</h1>
    <p class="muted">
        If the skill you want to offer is not listed yet, request it under an existing category or suggest a new category. An administrator will review your request.
    </p>

    <?php if ($activeCategories === []): ?>
        <div class="alert alert-warning" role="alert">
            <div class="alert-body">No active categories are available. You can still suggest a category below.</div>
        </div>
    <?php endif; ?>

    <form method="post" action="<?= e(app_url('student/request_skill.php')) ?>" novalidate>
        <?= csrf_field() ?>

        <div class="form-group">
            <label for="category_id">Existing Skill Category <span class="muted">(Optional)</span></label>
            <select id="category_id" name="category_id" class="form-control">
                <option value="">Select an existing category...</option>
                <?php foreach ($activeCategories as $cat): ?>
                    <option value="<?= e((string) $cat['category_id']) ?>" <?= old('category_id') === (string) $cat['category_id'] ? 'selected' : '' ?>>
                        <?= e($cat['category_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-group">
            <label for="suggested_category">Or Suggest a New Category</label>
            <input
                type="text"
                id="suggested_category"
                name="suggested_category"
                class="form-control"
                maxlength="100"
                value="<?= e(old('suggested_category')) ?>"
            >
            <small class="form-help">Choose an existing category above or enter a new category name, not both.</small>
        </div>

        <div class="form-group">
            <label for="skill_name">Suggested Skill Name</label>
            <input
                type="text"
                id="skill_name"
                name="skill_name"
                class="form-control"
                maxlength="100"
                required
                value="<?= e(old('skill_name')) ?>"
            >
        </div>

        <div class="form-group">
            <label for="notes">Brief Description or Context <span class="muted">(Optional)</span></label>
            <textarea
                id="notes"
                name="notes"
                class="form-control"
                rows="3"
                maxlength="500"
            ><?= e(old('notes')) ?></textarea>
        </div>

        <div style="display: flex; gap: 0.6rem; flex-wrap: wrap;">
            <button type="submit" class="btn btn-primary">Send Request to Administrators</button>
            <a class="btn btn-secondary" href="<?= e(app_url('student/dashboard.php')) ?>">Back to Dashboard</a>
        </div>
    </form>
</section>

<?php
clear_old_input();
require_once dirname(__DIR__, 2) . '/includes/footer.php';
