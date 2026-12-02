<?php
/**
 * SkillBridge Campus - Administrator Student Account Management & Authorized Admin Creation
 *
 * Allows authenticated Administrators to search/filter student accounts,
 * change student account statuses (Active, Inactive, Suspended), and create
 * additional authorized Administrator accounts.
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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $fallback = 'admin/students.php';
    require_valid_csrf($fallback);
    $action = post_string('action', 40);

    if ($action === 'update_student_status') {
        $targetUserId = post_int('user_id');
        $newStatus = post_string('new_status', 20);
        $reasonNote = post_string('status_note', 400);

        if ($targetUserId === null || !in_array($newStatus, ['Active', 'Inactive', 'Suspended'], true)) {
            set_flash('error', 'Invalid student account status action.');
            redirect_to($fallback);
        }

        try {
            $updatedName = '';
            db_transaction(static function (mysqli $conn) use (
                $targetUserId,
                $newStatus,
                $reasonNote,
                &$updatedName
            ): void {
                $studentRow = db_fetch_one(
                    $conn,
                    "SELECT user_id, full_name, email, role, account_status
                     FROM users
                     WHERE user_id = ? AND role = 'Student'
                     LIMIT 1 FOR UPDATE",
                    'i',
                    [$targetUserId]
                );

                if ($studentRow === null) {
                    throw new RuntimeException('STUDENT_NOT_FOUND');
                }

                $updatedName = (string) $studentRow['full_name'];
                if ($studentRow['account_status'] === $newStatus) {
                    throw new RuntimeException('NO_CHANGE');
                }

                $stmt = db_exec(
                    $conn,
                    'UPDATE users SET account_status = ? WHERE user_id = ?',
                    'si',
                    [$newStatus, $targetUserId]
                );
                $stmt->close();

                $notifMsg = sprintf(
                    'Your %s account status has been updated to %s by an administrator.%s',
                    APP_NAME,
                    $newStatus,
                    $reasonNote !== '' ? ' Note: ' . $reasonNote : ''
                );
     notify_user(
                    $conn,
                    $targetUserId,
                    $notifMsg,
                    'Account Status Updated',
                    APP_NAME . ': Account Status Updated to ' . $newStatus,
                    'login.php',
                    true,
                    true
);
            });

            set_flash('success', sprintf('Student "%s" status updated to %s.', $updatedName, $newStatus));
        } catch (RuntimeException $e) {
            if ($e->getMessage() === 'NO_CHANGE') {
                set_flash('info', 'Student account already has that status.');
            } else {
                set_flash('error', 'Student account not found or cannot be modified.');
            }
        }
        redirect_to($fallback);
    }

    if ($action === 'create_admin') {
        $fullName = post_string('full_name', 100);
        $email = strtolower(post_string('email', 100));
        $phone = post_string('phone', 20);
        $password = $_POST['password'] ?? '';
        $confirm = $_POST['password_confirm'] ?? '';

        $errors = [];
        if ($fullName === '' || mb_strlen($fullName, 'UTF-8') < 2) {
            $errors[] = 'Administrator full name must be at least 2 characters.';
        }

        if (!is_valid_email($email)) {
            $errors[] = 'Please enter a valid email address.';
        } elseif (sb_allowed_email_domains() !== [] && !is_allowed_university_email($email)) {
            $errors[] = 'Administrator email must belong to an allowed university domain: ' . implode(', ', sb_allowed_email_domains());
        }

        if (!is_string($password) || !is_string($confirm)) {
            $errors[] = 'Invalid password input.';
        } else {
            foreach (validate_password_strength($password) as $pwErr) {
                $errors[] = $pwErr;
            }
            if ($password !== $confirm) {
                $errors[] = 'Password confirmation does not match.';
            }
        }

        if ($errors === []) {
            $dup = db_fetch_one($conn, 'SELECT user_id FROM users WHERE email = ? LIMIT 1', 's', [$email]);
            if ($dup !== null) {
                $errors[] = 'An account with that email address already exists.';
            }
        }

        if ($errors !== []) {
            set_old_input(['full_name' => $fullName, 'email' => $email, 'phone' => $phone]);
            set_validation_errors($errors);
            redirect_to($fallback);
        }

        try {
            $hash = password_hash((string) $password, PASSWORD_DEFAULT);
            $phoneParam = $phone !== '' ? $phone : null;

            $stmt = db_exec(
                $conn,
                "INSERT INTO users (student_id, full_name, email, password_hash, phone, department, level, role, account_status)
                 VALUES (NULL, ?, ?, ?, ?, NULL, NULL, 'Administrator', 'Active')",
                'ssss',
                [$fullName, $email, $hash, $phoneParam]
            );
            $stmt->close();

            clear_old_input();
            set_flash('success', 'Authorized Administrator account created for ' . $fullName . '.');
        } catch (mysqli_sql_exception $e) {
            set_old_input(['full_name' => $fullName, 'email' => $email, 'phone' => $phone]);
            if ((int) $e->getCode() === 1062) {
                set_validation_errors(['An account with that email address already exists.']);
            } else {
                error_log('[SkillBridge Admin Create Error] ' . $e->getMessage());
                set_flash('error', 'Failed to create administrator account.');
            }
        }
        redirect_to($fallback);
    }

    set_flash('error', 'Unsupported administrator action.');
    redirect_to($fallback);
}

$sql = "SELECT u.user_id, u.student_id, u.full_name, u.email, u.phone, u.department, u.level,
               u.account_status, u.created_at,
               (SELECT COUNT(*) FROM student_skill_listings ssl_tbl WHERE ssl_tbl.user_id = u.user_id) AS listing_count,
               (SELECT COUNT(*) FROM user_reports ur WHERE ur.reported_user_id = u.user_id) AS report_count
        FROM users u
        WHERE u.role = 'Student'";

$types = '';
$params = [];

if ($searchQuery !== '') {
    $like = '%' . $searchQuery . '%';
    $sql .= ' AND (u.full_name LIKE ? OR u.email LIKE ? OR u.student_id LIKE ? OR u.department LIKE ?)';
    $types .= 'ssss';
    array_push($params, $like, $like, $like, $like);
}

if ($statusFilter !== '') {
    $sql .= ' AND u.account_status = ?';
    $types .= 's';
    $params[] = $statusFilter;
}

$sql .= " ORDER BY FIELD(u.account_status, 'Suspended', 'Inactive', 'Active'), u.created_at DESC";
$students = db_fetch_all($conn, $sql, $types, $params);

$administrators = db_fetch_all(
    $conn,
    "SELECT user_id, full_name, email, account_status, created_at
     FROM users
     WHERE role = 'Administrator'
     ORDER BY created_at ASC"
);

$pageTitle = 'Manage Students & Administrators';
$activeNav = 'admin_students';
require_once dirname(__DIR__, 2) . '/includes/header.php';
?>

<div class="page-header">
    <div>
        <h1>Student &amp; Administrator Accounts</h1>
        <p class="muted" style="margin: 0.25rem 0 0;">
            Monitor registered university students, manage account status (Active, Inactive, Suspended), and provision authorized administrators.
        </p>
    </div>
</div>

<section class="card">
    <form method="get" action="<?= e(app_url('admin/students.php')) ?>" class="grid grid-3" style="align-items: end;">
        <div class="form-group" style="margin-bottom: 0;">
            <label for="q">Search Students</label>
            <input type="search" id="q" name="q" class="form-control" placeholder="Name, email, student ID, department..." value="<?= e($searchQuery) ?>">
        </div>

        <div class="form-group" style="margin-bottom: 0;">
            <label for="status">Account Status</label>
            <select id="status" name="status" class="form-control">
                <option value="">All Statuses</option>
                <?php foreach (['Active', 'Inactive', 'Suspended'] as $st): ?>
                    <option value="<?= e($st) ?>" <?= $statusFilter === $st ? 'selected' : '' ?>><?= e($st) ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <div style="display: flex; gap: 0.5rem;">
            <button type="submit" class="btn btn-primary">Filter</button>
            <a class="btn btn-secondary" href="<?= e(app_url('admin/students.php')) ?>">Reset</a>
        </div>
    </form>
</section>

<section class="card">
    <h2 class="card-title">Registered Students (<?= e((string) count($students)) ?>)</h2>
    <?php if ($students === []): ?>
        <div class="empty-state">No student accounts match your filter criteria.</div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Student</th>
                        <th>Academic Info</th>
                        <th>Activity</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($students as $st): ?>
                        <?php
                        $accStatus = (string) $st['account_status'];
                        $badgeClass = match ($accStatus) {
                            'Active'    => 'badge-success',
                            'Inactive'  => 'badge-warning',
                            'Suspended' => 'badge-danger',
                            default     => '',
                        };
                        ?>
                        <tr>
                            <td>
                                <strong><?= e($st['full_name']) ?></strong><br>
                                <small class="muted"><?= e($st['email']) ?></small><br>
                                <small class="muted">ID: <?= e($st['student_id'] ?? 'N/A') ?></small>
                            </td>
                            <td>
                                <?= e($st['department'] ?? '—') ?><br>
                                <small class="muted"><?= e($st['level'] ?? '—') ?></small>
                            </td>
                            <td>
                                <small><?= e((string) $st['listing_count']) ?> listing(s)</small><br>
                                <small class="muted"><?= e((string) $st['report_count']) ?> report(s) received</small>
                            </td>
                            <td><span class="badge <?= e($badgeClass) ?>"><?= e($accStatus) ?></span></td>
                            <td>
                                <div style="display: flex; gap: 0.4rem; flex-wrap: wrap;">
                                    <?php if ($accStatus !== 'Active'): ?>
                                        <form method="post" action="<?= e(app_url('admin/students.php')) ?>" class="inline-form">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="update_student_status">
                                            <input type="hidden" name="user_id" value="<?= e((string) $st['user_id']) ?>">
                                            <input type="hidden" name="new_status" value="Active">
                                            <button type="submit" class="btn btn-primary btn-sm">Activate</button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if ($accStatus !== 'Suspended'): ?>
                                        <form method="post" action="<?= e(app_url('admin/students.php')) ?>" class="inline-form">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="update_student_status">
                                            <input type="hidden" name="user_id" value="<?= e((string) $st['user_id']) ?>">
                                            <input type="hidden" name="new_status" value="Suspended">
                                            <button
                                                type="submit"
                                                class="btn btn-danger btn-sm"
                                                data-confirm="Suspend this student account? They will immediately lose access."
                                            >Suspend</button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if ($accStatus === 'Active'): ?>
                                        <form method="post" action="<?= e(app_url('admin/students.php')) ?>" class="inline-form">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="update_student_status">
                                            <input type="hidden" name="user_id" value="<?= e((string) $st['user_id']) ?>">
                                            <input type="hidden" name="new_status" value="Inactive">
                                            <button type="submit" class="btn btn-secondary btn-sm">Deactivate</button>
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

<div class="grid grid-2">
    <section class="card">
        <h2 class="card-title">Create Authorized Administrator</h2>
        <p class="muted" style="font-size: 0.9rem;">
            Only existing authenticated Administrators can provision additional Administrator accounts.
        </p>
        <form method="post" action="<?= e(app_url('admin/students.php')) ?>" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create_admin">

            <div class="form-group">
                <label for="admin_full_name">Full Name</label>
                <input type="text" id="admin_full_name" name="full_name" class="form-control" maxlength="100" required value="<?= e(old('full_name')) ?>">
            </div>

            <div class="form-group">
                <label for="admin_email">University Email</label>
                <input type="email" id="admin_email" name="email" class="form-control" maxlength="100" required value="<?= e(old('email')) ?>">
            </div>

            <div class="form-group">
                <label for="admin_phone">Phone <span class="muted">(Optional)</span></label>
                <input type="text" id="admin_phone" name="phone" class="form-control" maxlength="20" value="<?= e(old('phone')) ?>">
            </div>

            <div class="grid grid-2">
                <div class="form-group">
                    <label for="admin_password">Password</label>
                    <input type="password" id="admin_password" name="password" class="form-control" minlength="8" required>
                </div>
                <div class="form-group">
                    <label for="admin_password_confirm">Confirm Password</label>
                    <input type="password" id="admin_password_confirm" name="password_confirm" class="form-control" minlength="8" required>
                </div>
            </div>

            <button type="submit" class="btn btn-primary">Create Administrator Account</button>
        </form>
    </section>

    <section class="card">
        <h2 class="card-title">Current Administrators (<?= e((string) count($administrators)) ?>)</h2>
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Email</th>
                        <th>Status</th>
                        <th>Created</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($administrators as $adm): ?>
                        <tr>
                            <td><strong><?= e($adm['full_name']) ?></strong></td>
                            <td><?= e($adm['email']) ?></td>
                            <td><span class="badge badge-success"><?= e($adm['account_status']) ?></span></td>
                            <td><small class="muted"><?= e($adm['created_at']) ?></small></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

<?php
clear_old_input();
require_once dirname(__DIR__, 2) . '/includes/footer.php';
