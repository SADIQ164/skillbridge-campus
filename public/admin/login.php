<?php
/**
 * SkillBridge Campus - Dedicated Administrator Login
 *
 * Strictly permits accounts with role = 'Administrator' and account_status = 'Active'.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/auth.php';

require_guest();

$adminBootstrapped = is_admin_bootstrapped();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf('admin/login.php');

    if (!$adminBootstrapped) {
        set_flash('warning', 'No Administrator account exists yet. Complete initial setup first.');
        redirect_to('admin/setup_admin.php');
    }

    $email = strtolower(post_string('email', 100));
    $password = $_POST['password'] ?? '';
    $ip = client_ip_address();

    $ipLimit = rate_limit_check('admin_login_ip', $ip, 10, 900);
    $emailLimit = $email !== ''
        ? rate_limit_check('admin_login_email', $email, 5, 900)
        : ['allowed' => true, 'remaining' => 5, 'retry_after' => 0];

    if (!$ipLimit['allowed'] || !$emailLimit['allowed']) {
        $wait = max($ipLimit['retry_after'], $emailLimit['retry_after']);
        set_old_input(['email' => $email]);
        set_flash('error', sprintf('Too many failed administrator login attempts. Please wait %d minute(s).', (int) ceil($wait / 60)));
        redirect_to('admin/login.php');
    }

    if (!is_valid_email($email) || !is_string($password) || $password === '') {
        rate_limit_record_failure('admin_login_ip', $ip, 900);
        if ($email !== '') {
            rate_limit_record_failure('admin_login_email', $email, 900);
        }
        set_old_input(['email' => $email]);
        set_validation_errors(['Please provide a valid administrator email and password.']);
        redirect_to('admin/login.php');
    }

    $conn = db();
    $user = db_fetch_one(
        $conn,
        'SELECT user_id, full_name, email, password_hash, role, account_status
         FROM users
         WHERE email = ?
         LIMIT 1',
        's',
        [$email]
    );

    if ($user === null || !password_verify($password, (string) $user['password_hash'])) {
        rate_limit_record_failure('admin_login_ip', $ip, 900);
        rate_limit_record_failure('admin_login_email', $email, 900);
        set_old_input(['email' => $email]);
        set_flash('error', 'Invalid administrator credentials.');
        redirect_to('admin/login.php');
    }

    if (($user['role'] ?? '') !== 'Administrator') {
        rate_limit_record_failure('admin_login_ip', $ip, 900);
        set_old_input(['email' => $email]);
        set_flash('error', 'Access denied. Ordinary student accounts cannot access the Administrator console.');
        redirect_to('admin/login.php');
    }

    if (($user['account_status'] ?? '') !== 'Active') {
        set_old_input(['email' => $email]);
        set_flash('error', 'This administrator account is currently ' . strtolower((string) $user['account_status']) . '.');
        redirect_to('admin/login.php');
    }

    if (password_needs_rehash((string) $user['password_hash'], PASSWORD_DEFAULT)) {
        $newHash = password_hash($password, PASSWORD_DEFAULT);
        if ($newHash !== false) {
            $stmt = db_exec(
                $conn,
                'UPDATE users SET password_hash = ? WHERE user_id = ?',
                'si',
                [$newHash, (int) $user['user_id']]
            );
            $stmt->close();
        }
    }

    rate_limit_clear('admin_login_ip', $ip);
    rate_limit_clear('admin_login_email', $email);
    clear_old_input();

    auth_login_user($user);
    set_flash('success', 'Signed in to Administration Console.');
    redirect_to('admin/dashboard.php');
}

$pageTitle = 'Administrator Login';
$activeNav = '';
require_once dirname(__DIR__, 2) . '/includes/header.php';
?>

<section class="card form-card">
    <h1 class="card-title">Administrator Login</h1>
    <p class="muted">Authorized platform administrators only.</p>

    <?php if (!$adminBootstrapped): ?>
        <div class="alert alert-info" role="alert">
            <div class="alert-body">
                No Administrator account has been initialized yet.
                <a href="<?= e(app_url('admin/setup_admin.php')) ?>">Complete initial administrator setup</a>.
            </div>
        </div>
    <?php endif; ?>

    <form method="post" action="<?= e(app_url('admin/login.php')) ?>" novalidate>
        <?= csrf_field() ?>

        <div class="form-group">
            <label for="email">Administrator Email</label>
            <input
                type="email"
                id="email"
                name="email"
                class="form-control"
                maxlength="100"
                required
                autocomplete="email"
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
                required
                autocomplete="current-password"
            >
        </div>

        <button type="submit" class="btn btn-primary">Sign In as Administrator</button>
    </form>
</section>

<?php
clear_old_input();
require_once dirname(__DIR__, 2) . '/includes/footer.php';
