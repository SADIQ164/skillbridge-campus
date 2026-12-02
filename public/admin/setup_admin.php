<?php
/**
 * SkillBridge Campus - One-Time Initial Administrator Setup
 *
 * Protected by ADMIN_BOOTSTRAP_KEY from .env.
 * Permanently locks itself once the first Administrator account exists.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

$alreadyBootstrapped = is_admin_bootstrapped();
$validBootstrapConfig = sb_is_valid_bootstrap_key();
$ip = client_ip_address();

if ($alreadyBootstrapped) {
    http_response_code(403);
    $pageTitle = 'Setup Locked';
    $activeNav = '';
    require_once dirname(__DIR__, 2) . '/includes/header.php';
    ?>
    <section class="card form-card">
        <h1 class="card-title">Initial Administrator Setup Locked</h1>
        <div class="alert alert-warning" role="alert">
            <div class="alert-body">
                An Administrator account already exists. For security reasons, initial bootstrap setup has been permanently disabled.
            </div>
        </div>
        <p class="muted">
            Authorized administrators can manage accounts from the administration console.
        </p>
        <a class="btn btn-primary" href="<?= e(app_url('admin/login.php')) ?>">Go to Administrator Login</a>
    </section>
    <?php
    require_once dirname(__DIR__, 2) . '/includes/footer.php';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf('admin/setup_admin.php');

    if (!$validBootstrapConfig) {
        set_flash('error', 'Administrator setup is unavailable until a valid ADMIN_BOOTSTRAP_KEY (at least 24 non-placeholder characters) is configured in .env.');
        redirect_to('admin/setup_admin.php');
    }

    $rateCheck = rate_limit_check('admin_bootstrap', $ip, 5, 900);
    if (!$rateCheck['allowed']) {
        set_flash('error', sprintf('Too many invalid bootstrap attempts. Please wait %d second(s) before trying again.', $rateCheck['retry_after']));
        redirect_to('admin/setup_admin.php');
    }

    $bootstrapKey = post_string('bootstrap_key', 255);
    $fullName = post_string('full_name', 100);
    $email = strtolower(post_string('email', 100));
    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    $errors = [];

    if ($bootstrapKey === '' || !hash_equals(ADMIN_BOOTSTRAP_KEY, $bootstrapKey)) {
        rate_limit_record_failure('admin_bootstrap', $ip, 900);
        $errors[] = 'Invalid administrator bootstrap key.';
    }

    if ($fullName === '' || mb_strlen($fullName, 'UTF-8') < 2) {
        $errors[] = 'Full name must be at least 2 characters.';
    }

    if (!is_valid_email($email)) {
        $errors[] = 'Please provide a valid email address.';
    }

    if (!is_string($password) || !is_string($confirmPassword)) {
        $errors[] = 'Invalid password input.';
    } else {
        $errors = array_merge($errors, validate_password_strength($password));
        if ($password !== $confirmPassword) {
            $errors[] = 'Password confirmation does not match.';
        }
    }

    if ($errors !== []) {
        set_old_input($_POST);
        set_validation_errors($errors);
        redirect_to('admin/setup_admin.php');
    }

    try {
        db_transaction(static function (mysqli $conn) use ($fullName, $email, $password): void {
            // Lock and re-check inside transaction to prevent concurrent race creation
            $existingAdmin = db_fetch_one(
                $conn,
                "SELECT user_id FROM users WHERE role = 'Administrator' LIMIT 1 FOR UPDATE"
            );
            if ($existingAdmin !== null) {
                throw new RuntimeException('ADMIN_ALREADY_EXISTS');
            }

            $existingEmail = db_fetch_one(
                $conn,
                'SELECT user_id FROM users WHERE email = ? LIMIT 1',
                's',
                [$email]
            );
            if ($existingEmail !== null) {
                throw new RuntimeException('EMAIL_EXISTS');
            }

            $passwordHash = password_hash($password, PASSWORD_DEFAULT);
            if ($passwordHash === false) {
                throw new RuntimeException('Failed to hash administrator password.');
            }

            $stmt = db_exec(
                $conn,
                "INSERT INTO users (student_id, full_name, email, password_hash, phone, department, level, role, account_status)
                 VALUES (NULL, ?, ?, ?, NULL, NULL, NULL, 'Administrator', 'Active')",
                'sss',
                [$fullName, $email, $passwordHash]
            );
            $stmt->close();
        });

        rate_limit_clear('admin_bootstrap', $ip);
        clear_old_input();
        set_flash('success', 'Initial Administrator account created successfully. Setup is now permanently locked. Please log in.');
        redirect_to('admin/login.php');
    } catch (RuntimeException $e) {
        if ($e->getMessage() === 'ADMIN_ALREADY_EXISTS') {
            set_flash('error', 'An Administrator account already exists. Setup has been disabled.');
            redirect_to('admin/setup_admin.php');
        }
        if ($e->getMessage() === 'EMAIL_EXISTS') {
            set_old_input($_POST);
            set_validation_errors(['That email address is already registered.']);
            redirect_to('admin/setup_admin.php');
        }
        throw $e;
    } catch (mysqli_sql_exception $e) {
        if ((int) $e->getCode() === 1062) {
            set_old_input($_POST);
            set_validation_errors(['That email address is already registered.']);
            redirect_to('admin/setup_admin.php');
        }
        error_log('[SkillBridge Admin Setup Error] ' . $e->getMessage());
        set_flash('error', 'Unable to complete administrator setup due to a database error.');
        redirect_to('admin/setup_admin.php');
    }
}

$pageTitle = 'Initial Administrator Setup';
$activeNav = '';
require_once dirname(__DIR__, 2) . '/includes/header.php';
?>

<section class="card form-card">
    <h1 class="card-title">Initial Administrator Setup</h1>
    <p class="muted">
        Create the first platform Administrator account. This one-time setup page automatically locks permanently once an Administrator exists.
    </p>

    <?php if (!$validBootstrapConfig): ?>
        <div class="alert alert-error" role="alert">
            <div class="alert-body">
                <strong>Setup Disabled:</strong> Configure a secure, non-placeholder <code>ADMIN_BOOTSTRAP_KEY</code> (at least 24 characters) in your <code>.env</code> file before creating the initial Administrator.
            </div>
        </div>
    <?php else: ?>
        <form method="post" action="<?= e(app_url('admin/setup_admin.php')) ?>" novalidate>
            <?= csrf_field() ?>

            <div class="form-group">
                <label for="bootstrap_key">Administrator Bootstrap Key</label>
                <input
                    type="password"
                    id="bootstrap_key"
                    name="bootstrap_key"
                    class="form-control"
                    required
                    autocomplete="off"
                >
                <small class="form-help">Enter the secret <code>ADMIN_BOOTSTRAP_KEY</code> configured in <code>.env</code>.</small>
            </div>

            <div class="form-group">
                <label for="full_name">Full Name</label>
                <input
                    type="text"
                    id="full_name"
                    name="full_name"
                    class="form-control"
                    maxlength="100"
                    required
                    value="<?= e(old('full_name')) ?>"
                >
            </div>

            <div class="form-group">
                <label for="email">Administrator Email</label>
                <input
                    type="email"
                    id="email"
                    name="email"
                    class="form-control"
                    maxlength="100"
                    required
                    value="<?= e(old('email')) ?>"
                >
            </div>

            <div class="form-group">
                <label for="password">Password</label>
                <input
                    type="password"
                    id="password"
                    name="password"
                    class="form-control"
                    minlength="8"
                    required
                    autocomplete="new-password"
                >
                <small class="form-help">Minimum 8 characters, including at least one letter and one number.</small>
            </div>

            <div class="form-group">
                <label for="confirm_password">Confirm Password</label>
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

            <button type="submit" class="btn btn-primary">Create Initial Administrator</button>
        </form>
    <?php endif; ?>
</section>

<?php
clear_old_input();
require_once dirname(__DIR__, 2) . '/includes/footer.php';
