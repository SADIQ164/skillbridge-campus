<?php
/**
 * SkillBridge Campus - Create / Edit Student Skill Listing
 *
 * Enforces UNIQUE(user_id, skill_id): if a student selects a skill for which
 * they already have a deactivated (Inactive) listing, it reactivates and
 * updates that listing in place rather than failing or creating duplicates.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

$student = require_student();
$userId = (int) $student['user_id'];
$conn = db();

$allowedProficiencies = ['Beginner', 'Intermediate', 'Advanced'];

$listingId = get_int('id');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && post_int('listing_id') !== null) {
    $listingId = post_int('listing_id');
}

$editingListing = null;
if ($listingId !== null) {
    $editingListing = db_fetch_one(
        $conn,
        'SELECT ssl_tbl.*, s.skill_name, sc.category_name
         FROM student_skill_listings ssl_tbl
         INNER JOIN skills s ON s.skill_id = ssl_tbl.skill_id
         INNER JOIN skill_categories sc ON sc.category_id = s.category_id
         WHERE ssl_tbl.listing_id = ? AND ssl_tbl.user_id = ?
         LIMIT 1',
        'ii',
        [$listingId, $userId]
    );

    if ($editingListing === null) {
        set_flash('error', 'Skill listing not found or access denied.');
        redirect_to('student/my_listings.php');
    }

    if ($editingListing['status'] === 'Suspended') {
        set_flash('error', 'Suspended skill listings cannot be edited or reactivated. Please contact an administrator.');
        redirect_to('student/my_listings.php');
    }
}

// Fetch active catalog skills under active categories
$catalogSkills = db_fetch_all(
    $conn,
    "SELECT s.skill_id, s.skill_name, sc.category_id, sc.category_name
     FROM skills s
     INNER JOIN skill_categories sc ON sc.category_id = s.category_id
     WHERE s.status = 'Active' AND sc.status = 'Active'
     ORDER BY sc.category_name ASC, s.skill_name ASC"
);

// Map existing listings for this student by skill_id to guide UX and reactivation
$existingBySkill = [];
$ownRows = db_fetch_all(
    $conn,
    'SELECT listing_id, skill_id, status FROM student_skill_listings WHERE user_id = ?',
    'i',
    [$userId]
);
foreach ($ownRows as $r) {
    $existingBySkill[(int) $r['skill_id']] = $r;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $redirectSelf = $editingListing ? 'student/listing_form.php?id=' . (int) $editingListing['listing_id'] : 'student/listing_form.php';
    require_valid_csrf($redirectSelf);

    $skillId = $editingListing ? (int) $editingListing['skill_id'] : post_int('skill_id');
    $proficiency = post_string('proficiency_level', 30);
    $description = post_string('description', 2000);
    $availability = post_string('availability', 100);
    $acceptsOpen = isset($_POST['accepts_open_learning']) ? 1 : 0;
    $acceptsExchange = isset($_POST['accepts_skill_exchange']) ? 1 : 0;
    $reactivateOnSave = isset($_POST['reactivate_listing']) ? 1 : 0;

    $errors = [];

    if ($skillId === null) {
        $errors[] = 'Please select an existing skill from the catalog.';
    } elseif ($editingListing === null) {
        $validSkill = db_fetch_one(
            $conn,
            "SELECT s.skill_id
             FROM skills s
             INNER JOIN skill_categories sc ON sc.category_id = s.category_id
             WHERE s.skill_id = ? AND s.status = 'Active' AND sc.status = 'Active'
             LIMIT 1",
            'i',
            [$skillId]
        );
        if ($validSkill === null) {
            $errors[] = 'The selected skill is not currently available in an active category.';
        }
    }

    if (!in_array($proficiency, $allowedProficiencies, true)) {
        $errors[] = 'Please select a valid proficiency level (Beginner, Intermediate, or Advanced).';
    }

    if ($acceptsOpen === 0 && $acceptsExchange === 0) {
        $errors[] = 'Every skill listing must accept at least one learning arrangement (Open Learning, Skill Exchange, or both).';
    }

    if ($errors !== []) {
        set_old_input($_POST);
        set_validation_errors($errors);
        redirect_to($redirectSelf);
    }

    $descParam = $description !== '' ? $description : null;
    $availParam = $availability !== '' ? $availability : null;

    if ($editingListing !== null) {
        $targetStatus = ($editingListing['status'] === 'Inactive' && $reactivateOnSave === 1)
            ? 'Active'
            : (string) $editingListing['status'];

        $stmt = db_exec(
            $conn,
            'UPDATE student_skill_listings
             SET proficiency_level = ?, description = ?, availability = ?,
                 accepts_open_learning = ?, accepts_skill_exchange = ?, status = ?
             WHERE listing_id = ? AND user_id = ?',
            'sssiisii',
            [$proficiency, $descParam, $availParam, $acceptsOpen, $acceptsExchange, $targetStatus, (int) $editingListing['listing_id'], $userId]
        );
        $stmt->close();

        clear_old_input();
        set_flash(
            'success',
            $targetStatus === 'Active' && $editingListing['status'] === 'Inactive'
                ? 'Skill listing updated and reactivated.'
                : 'Skill listing updated successfully.'
        );
        redirect_to('student/my_listings.php');
    }

    // Create mode: check existing row for (user_id, skill_id) inside transaction
    try {
        $outcome = db_transaction(static function (mysqli $conn) use (
            $userId,
            $skillId,
            $proficiency,
            $descParam,
            $availParam,
            $acceptsOpen,
            $acceptsExchange
        ): string {
            $existing = db_fetch_one(
                $conn,
                'SELECT listing_id, status FROM student_skill_listings WHERE user_id = ? AND skill_id = ? LIMIT 1 FOR UPDATE',
                'ii',
                [$userId, $skillId]
            );

            if ($existing !== null) {
                if ($existing['status'] === 'Active') {
                    throw new RuntimeException('ALREADY_ACTIVE');
                }
                if ($existing['status'] === 'Suspended') {
                    throw new RuntimeException('SUSPENDED');
                }

                // Reactivate existing Inactive listing in place instead of creating a duplicate
                $stmt = db_exec(
                    $conn,
                    "UPDATE student_skill_listings
                     SET proficiency_level = ?, description = ?, availability = ?,
                         accepts_open_learning = ?, accepts_skill_exchange = ?, status = 'Active'
                     WHERE listing_id = ? AND user_id = ?",
                    'sssiiii',
                    [$proficiency, $descParam, $availParam, $acceptsOpen, $acceptsExchange, (int) $existing['listing_id'], $userId]
                );
                $stmt->close();
                return 'reactivated';
            }

            $stmt = db_exec(
                $conn,
                "INSERT INTO student_skill_listings
                    (user_id, skill_id, proficiency_level, description, availability, accepts_open_learning, accepts_skill_exchange, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 'Active')",
                'iisssii',
                [$userId, $skillId, $proficiency, $descParam, $availParam, $acceptsOpen, $acceptsExchange]
            );
            $stmt->close();
            return 'created';
        });

        clear_old_input();
        set_flash(
            'success',
            $outcome === 'reactivated'
                ? 'Your previously deactivated listing for this skill has been reactivated with your updated details.'
                : 'Your skill listing has been created and is now active.'
        );
        redirect_to('student/my_listings.php');
    } catch (RuntimeException $e) {
        set_old_input($_POST);
        if ($e->getMessage() === 'ALREADY_ACTIVE') {
            set_validation_errors(['You already have an active listing for this skill. Edit your existing listing from My Skill Listings instead.']);
            redirect_to('student/listing_form.php');
        }
        if ($e->getMessage() === 'SUSPENDED') {
            set_validation_errors(['Your listing for this skill is currently suspended by an administrator and cannot be reactivated.']);
            redirect_to('student/listing_form.php');
        }
        throw $e;
    } catch (mysqli_sql_exception $e) {
        set_old_input($_POST);
        if ((int) $e->getCode() === 1062) {
            set_validation_errors(['You already have a listing for this skill.']);
            redirect_to('student/listing_form.php');
        }
        error_log('[SkillBridge Listing Save Error] ' . $e->getMessage());
        set_flash('error', 'Unable to save skill listing due to a database error.');
        redirect_to('student/listing_form.php');
    }
}

$pageTitle = $editingListing ? 'Edit Skill Listing' : 'Create Skill Listing';
$activeNav = 'my_listings';
require_once dirname(__DIR__, 2) . '/includes/header.php';

$formSkillId = $editingListing ? (int) $editingListing['skill_id'] : (int) old('skill_id', '0');
$formProficiency = old('proficiency_level', $editingListing ? (string) $editingListing['proficiency_level'] : 'Intermediate');
$formDescription = old('description', $editingListing ? (string) ($editingListing['description'] ?? '') : '');
$formAvailability = old('availability', $editingListing ? (string) ($editingListing['availability'] ?? '') : '');
$formOpen = $editingListing ? ((int) $editingListing['accepts_open_learning'] === 1) : true;
$formExchange = $editingListing ? ((int) $editingListing['accepts_skill_exchange'] === 1) : false;
?>

<section class="card form-card">
    <h1 class="card-title"><?= $editingListing ? 'Edit Skill Listing' : 'Offer a Skill' ?></h1>
    <p class="muted">
        Share a skill with fellow students. Choose whether you accept Open Learning, Skill Exchange, or both.
    </p>

    <?php if ($editingListing === null && $catalogSkills === []): ?>
        <div class="alert alert-warning" role="alert">
            <div class="alert-body">
                No active skills are available in the catalog yet.
                <a href="<?= e(app_url('student/request_skill.php')) ?>">Request an administrator to add a skill</a>.
            </div>
        </div>
    <?php else: ?>
        <form method="post" action="<?= e(app_url('student/listing_form.php')) ?>" novalidate>
            <?= csrf_field() ?>
            <?php if ($editingListing): ?>
                <input type="hidden" name="listing_id" value="<?= e((string) $editingListing['listing_id']) ?>">
            <?php endif; ?>

            <?php if ($editingListing): ?>
                <div class="form-group">
                    <label>Skill</label>
                    <input
                        type="text"
                        class="form-control"
                        value="<?= e((string) $editingListing['category_name'] . ' — ' . (string) $editingListing['skill_name']) ?>"
                        disabled
                    >
                </div>
            <?php else: ?>
                <div class="form-group">
                    <label for="skill_id">Select Skill</label>
                    <select id="skill_id" name="skill_id" class="form-control" required>
                        <option value="">Choose a skill...</option>
                        <?php
                        $currentCategory = '';
                        foreach ($catalogSkills as $sk):
                            if ($currentCategory !== $sk['category_name']):
                                if ($currentCategory !== '') {
                                    echo '</optgroup>';
                                }
                                $currentCategory = (string) $sk['category_name'];
                                echo '<optgroup label="' . e($currentCategory) . '">';
                            endif;
                            $sId = (int) $sk['skill_id'];
                            $existing = $existingBySkill[$sId] ?? null;
                            $suffix = '';
                            $disabledAttr = '';
                            if ($existing !== null) {
                                if ($existing['status'] === 'Active') {
                                    $suffix = ' (Already Active)';
                                    $disabledAttr = 'disabled';
                                } elseif ($existing['status'] === 'Inactive') {
                                    $suffix = ' (Inactive — will reactivate)';
                                } else {
                                    $suffix = ' (Suspended)';
                                    $disabledAttr = 'disabled';
                                }
                            }
                        ?>
                            <option value="<?= e((string) $sId) ?>" <?= $formSkillId === $sId ? 'selected' : '' ?> <?= $disabledAttr ?>>
                                <?= e((string) $sk['skill_name'] . $suffix) ?>
                            </option>
                        <?php endforeach; ?>
                        <?php if ($currentCategory !== '') { echo '</optgroup>'; } ?>
                    </select>
                    <small class="form-help">
                        Can't find your skill? <a href="<?= e(app_url('student/request_skill.php')) ?>">Request an administrator to add it</a>.
                    </small>
                </div>
            <?php endif; ?>

            <div class="form-group">
                <label for="proficiency_level">Your Proficiency Level</label>
                <select id="proficiency_level" name="proficiency_level" class="form-control" required>
                    <?php foreach ($allowedProficiencies as $lvl): ?>
                        <option value="<?= e($lvl) ?>" <?= $formProficiency === $lvl ? 'selected' : '' ?>>
                            <?= e($lvl) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label for="description">What You Will Teach <span class="muted">(Optional)</span></label>
                <textarea
                    id="description"
                    name="description"
                    class="form-control"
                    rows="4"
                    maxlength="2000"
                ><?= e($formDescription) ?></textarea>
            </div>

            <div class="form-group">
                <label for="availability">Availability <span class="muted">(Optional)</span></label>
                <input
                    type="text"
                    id="availability"
                    name="availability"
                    class="form-control"
                    maxlength="100"
                    placeholder="e.g., Tue/Thu 4:00 PM - 6:00 PM or Weekends"
                    value="<?= e($formAvailability) ?>"
                >
            </div>

            <div class="form-group">
                <label>Accepted Learning Arrangements <span class="muted">(Select at least one)</span></label>
                <label class="checkbox-row">
                    <input type="checkbox" name="accepts_open_learning" value="1" <?= $formOpen ? 'checked' : '' ?>>
                    <span><strong>Open Learning</strong> — Learners can request without offering a skill in return</span>
                </label>
                <label class="checkbox-row">
                    <input type="checkbox" name="accepts_skill_exchange" value="1" <?= $formExchange ? 'checked' : '' ?>>
                    <span><strong>Skill Exchange</strong> — Learners can offer one of their skills in return</span>
                </label>
            </div>

            <?php if ($editingListing && $editingListing['status'] === 'Inactive'): ?>
                <div class="form-group">
                    <label class="checkbox-row">
                        <input type="checkbox" name="reactivate_listing" value="1" checked>
                        <span>Reactivate this listing immediately when saving</span>
                    </label>
                </div>
            <?php endif; ?>

            <div style="display: flex; gap: 0.6rem; flex-wrap: wrap;">
                <button type="submit" class="btn btn-primary">
                    <?= $editingListing ? 'Save Changes' : 'Publish Skill Listing' ?>
                </button>
                <a class="btn btn-secondary" href="<?= e(app_url('student/my_listings.php')) ?>">Cancel</a>
            </div>
        </form>
    <?php endif; ?>
</section>

<?php
clear_old_input();
require_once dirname(__DIR__, 2) . '/includes/footer.php';
