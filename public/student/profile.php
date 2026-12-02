<?php
/**
 * SkillBridge Campus - Student Profile & Password Management
 *
 * Strictly scoped to the authenticated student's own user_id from $_SESSION.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

$student = require_student();
$userId = (int) $student['user_id'];

$allowedLevels = [
    '100 Level',
    '200 Level',
    '300 Level',
    '400 Level',
    '500 Level',
    'Postgraduate',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf('student/profile.php');
    $action = post_string('action', 30);

    if ($action === 'update_profile') {
        $fullName = post_string('full_name', 100);
        $department = post_string('department', 100);
        $level = post_string('level', 20);
        $phone = post_string('phone', 20);

        $errors = [];
        if ($fullName === '' || mb_strlen($fullName, 'UTF-8') < 2) {
            $errors[] = 'Full name must be at least 2 characters.';
        }
        if ($department === '' || mb_strlen($department, 'UTF-8') < 2) {
            $errors[] = 'Department is required.';
        }
        if (!in_array($level, $allowedLevels, true)) {
            $errors[] = 'Please select a valid academic level.';
        }
        if ($phone !== '' && preg_match('/^[0-9+\-\s()]{6,20}$/', $phone) !== 1) {
            $errors[] = 'Phone number format is invalid.';
        }

        if ($errors !== []) {
            set_old_input($_POST);
            set_validation_errors($errors);
            redirect_to('student/profile.php');
        }

        $conn = db();
        $phoneParam = $phone !== '' ? $phone : null;
        $stmt = db_exec(
            $conn,
            "UPDATE users
             SET full_name = ?, department = ?, level = ?, phone = ?
             WHERE user_id = ? AND role = 'Student'",
            'ssssi',
            [$fullName, $department, $level, $phoneParam, $userId]
        );
        $stmt->close();

        clear_old_input();
        current_user(true);
        set_flash('success', 'Your profile details have been updated.');
        redirect_to('student/profile.php');
    }

    if ($action === 'change_password') {
        $currentPassword = $_POST['current_password'] ?? '';
        $newPassword = $_POST['new_password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';

        $errors = [];
        if (!is_string($currentPassword) || $currentPassword === '') {
            $errors[] = 'Current password is required.';
        }
        if (!is_string($newPassword) || !is_string($confirmPassword)) {
            $errors[] = 'Invalid password input.';
        } else {
            $errors = array_merge($errors, validate_password_strength($newPassword));
            if ($newPassword !== $confirmPassword) {
                $errors[] = 'New password confirmation does not match.';
            }
            if (is_string($currentPassword) && $currentPassword !== '' && $newPassword === $currentPassword) {
                $errors[] = 'New password must be different from your current password.';
            }
        }

        $conn = db();
        if ($errors === []) {
            $authRow = db_fetch_one(
                $conn,
                'SELECT password_hash FROM users WHERE user_id = ? LIMIT 1',
                'i',
                [$userId]
            );
            if ($authRow === null || !password_verify($currentPassword, (string) $authRow['password_hash'])) {
                $errors[] = 'Current password is incorrect.';
            }
        }

        if ($errors !== []) {
            set_validation_errors($errors);
            redirect_to('student/profile.php');
        }

        $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
        if ($newHash === false) {
            set_flash('error', 'Unable to process password update. Please try again.');
            redirect_to('student/profile.php');
        }

        $stmt = db_exec(
            $conn,
            'UPDATE users SET password_hash = ? WHERE user_id = ?',
            'si',
            [$newHash, $userId]
        );
        $stmt->close();

        regenerate_session_on_login();
        set_flash('success', 'Your password has been changed securely.');
        redirect_to('student/profile.php');
    }

    set_flash('error', 'Invalid profile action requested.');
    redirect_to('student/profile.php');
}

// Compute student's received rating summary
$conn = db();
$ratingSummary = db_fetch_one(
    $conn,
    'SELECT COUNT(*) AS review_count, ROUND(AVG(rating), 2) AS avg_rating
     FROM reviews
     WHERE recipient_id = ?',
    'i',
    [$userId]
);

$pageTitle = 'My Profile';
$activeNav = 'profile';
require_once dirname(__DIR__, 2) . '/includes/header.php';

$formFullName = old('full_name', (string) $student['full_name']);
$formDepartment = old('department', (string) ($student['department'] ?? ''));
$formLevel = old('level', (string) ($student['level'] ?? ''));
$formPhone = old('phone', (string) ($student['phone'] ?? ''));
?>

<div class="page-header">
    <div>
        <h1>My Account &amp; Profile</h1>
        <p class="muted" style="margin: 0.25rem 0 0;">Manage your student details, public profile preview, and password.</p>
    </div>
    <a class="btn btn-secondary" href="<?= e(app_url('provider_profile.php?id=' . $userId)) ?>">View Public Profile</a>
</div>

<div class="grid grid-2">
    <section class="card">
        <h2 class="card-title">Personal &amp; Academic Details</h2>

        <div class="card" style="background: var(--surface-subtle); box-shadow: none; padding: 0.9rem 1rem; margin-bottom: 1rem;">
            <div style="display: grid; gap: 0.35rem; font-size: 0.92rem;">
                <div><strong>Student ID:</strong> <?= e($student['student_id']) ?></div>
                <div><strong>University Email:</strong> <?= e($student['email']) ?></div>
                <div><strong>Account Status:</strong> <span class="badge badge-success"><?= e($student['account_status']) ?></span></div>
                <div>
                    <strong>Reputation:</strong>
                    <?php if ($ratingSummary && (int) $ratingSummary['review_count'] > 0): ?>
                        <?= e((string) $ratingSummary['avg_rating']) ?> / 5 (<?= e((string) $ratingSummary['review_count']) ?> review(s))
                    <?php else: ?>
                        <span class="muted">No reviews received yet</span>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <form method="post" action="<?= e(app_url('student/profile.php')) ?>" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="update_profile">

            <div class="form-group">
                <label for="full_name">Full Name</label>
                <input
                    type="text"
                    id="full_name"
                    name="full_name"
                    class="form-control"
                    maxlength="100"
                    required
                    value="<?= e($formFullName) ?>"
                >
            </div>

            <div class="form-group">
                <label for="department">Department</label>
                <input
                    type="text"
                    id="department"
                    name="department"
                    class="form-control"
                    maxlength="100"
                    required
                    value="<?= e($formDepartment) ?>"
                >
            </div>

            <div class="form-group">
                <label for="level">Academic Level</label>
                <select id="level" name="level" class="form-control" required>
                    <option value="">Select level...</option>
                    <?php foreach ($allowedLevels as $lvl): ?>
                        <option value="<?= e($lvl) ?>" <?= $formLevel === $lvl ? 'selected' : '' ?>>
                            <?= e($lvl) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="form-group">
                <label for="phone">Phone Number <span class="muted">(Optional, kept private)</span></label>
                <input
                    type="tel"
                    id="phone"
                    name="phone"
                    class="form-control"
                    maxlength="20"
                    value="<?= e($formPhone) ?>"
                >
            </div>

            <button type="submit" class="btn btn-primary">Save Profile Changes</button>
        </form>
    </section>

    <section class="card">
        <h2 class="card-title">Change Password</h2>
        <p class="muted" style="font-size: 0.92rem;">
            Confirm your current password before setting a new password. Minimum 8 characters with letters and numbers.
        </p>

        <form method="post" action="<?= e(app_url('student/profile.php')) ?>" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="change_password">

            <div class="form-group">
                <label for="current_password">Current Password</label>
                <input
                    type="password"
                    id="current_password"
                    name="current_password"
                    class="form-control"
                    required
                    autocomplete="current-password"
                >
            </div>

            <div class="form-group">
                <label for="new_password">New Password</label>
                <input
                    type="password"
                    id="new_password"
                    name="new_password"
                    class="form-control"
                    minlength="8"
                    required
                    autocomplete="new-password"
                >
            </div>

            <div class="form-group">
                <label for="confirm_password">Confirm New Password</label>
                <input
                    type="password"
                    id="confirm_password"
                    name="confirm_password"
                    class="form-control"
                    minlength="8"
                    required
                    autocomplete="new-password"
                >
            </div>

            <button type="submit" class="btn btn-primary">Update Password</button>
        </form>
    </section>
</div>

<?php
clear_old_input();
require_once dirname(__DIR__, 2) . '/includes/footer.php';
