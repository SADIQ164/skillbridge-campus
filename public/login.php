<?php
/**
 * SkillBridge Campus - Student Login
 *
 * Implements CSRF protection, rate limiting, password_verify(), account status
 * enforcement, role separation, and session ID regeneration on login.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth.php';

require_guest();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf('login.php');

    $email = strtolower(post_string('email', 100));
    $password = $_POST['password'] ?? '';
    $ip = client_ip_address();

    $ipLimit = rate_limit_check('student_login_ip', $ip, 10, 900);
    $emailLimit = $email !== ''
        ? rate_limit_check('student_login_email', $email, 5, 900)
        : ['allowed' => true, 'remaining' => 5, 'retry_after' => 0];

    if (!$ipLimit['allowed'] || !$emailLimit['allowed']) {
        $wait = max($ipLimit['retry_after'], $emailLimit['retry_after']);
        set_old_input(['email' => $email]);
        set_flash('error', sprintf('Too many failed login attempts. Please try again in %d minute(s).', (int) ceil($wait / 60)));
        redirect_to('login.php');
    }

    if (!is_valid_email($email) || !is_string($password) || $password === '') {
        rate_limit_record_failure('student_login_ip', $ip, 900);
        if ($email !== '') {
            rate_limit_record_failure('student_login_email', $email, 900);
        }
        set_old_input(['email' => $email]);
        set_validation_errors(['Please enter a valid university email address and password.']);
        redirect_to('login.php');
    }

    $conn = db();
    $user = db_fetch_one(
        $conn,
        'SELECT user_id, student_id, full_name, email, password_hash, role, account_status
         FROM users
         WHERE email = ?
         LIMIT 1',
        's',
        [$email]
    );

    if ($user === null || !password_verify($password, (string) $user['password_hash'])) {
        rate_limit_record_failure('student_login_ip', $ip, 900);
        rate_limit_record_failure('student_login_email', $email, 900);
        set_old_input(['email' => $email]);
        set_flash('error', 'Invalid email address or password.');
        redirect_to('login.php');
    }

    if (($user['role'] ?? '') !== 'Student') {
        rate_limit_record_failure('student_login_ip', $ip, 900);
        set_old_input(['email' => $email]);
        set_flash('error', 'Administrator accounts must sign in through the dedicated Administrator Login page.');
        redirect_to('login.php');
    }

    if (($user['account_status'] ?? '') !== 'Active') {
        set_old_input(['email' => $email]);
        set_flash('error', 'Your student account is currently ' . strtolower((string) $user['account_status']) . ' and cannot be accessed.');
        redirect_to('login.php');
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

    rate_limit_clear('student_login_ip', $ip);
    rate_limit_clear('student_login_email', $email);
    clear_old_input();

    auth_login_user($user);
    set_flash('success', 'Welcome back, ' . (string) $user['full_name'] . '!');
    redirect_to('student/dashboard.php');
}

$pageTitle = 'Student Login';
$activeNav = 'login';
require_once dirname(__DIR__) . '/includes/header.php';
?>

<section class="card form-card">
    <h1 class="card-title">Student Login</h1>
    <p class="muted">Sign in with your university email address to discover skills, request learning sessions, or manage your offerings.</p>

    <form method="post" action="<?= e(app_url('login.php')) ?>" novalidate>
        <?= csrf_field() ?>

        <div class="form-group">
            <label for="email">University Email Address</label>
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
            <div class="form-control" style="display:flex; margin:0;">
                <input type="password" id="password" name="password" required autocomplete="current-password"  style="flex: 1; width: 100%; height: 100%; margin: 0; border:none; border-color: var(--accent); background:none; font-size: 1rem; outline:none;">
                <i class="bx bx-eye-closed" id="eye"></i>
            </div>
        </div>

        <button type="submit" class="btn btn-primary">Log In</button>
    </form>

    <p class="muted" style="margin-top: 1rem;">
        New student? <a href="<?= e(app_url('register.php')) ?>">Create a free account</a>.
    </p>
    <script>
       document.addEventListener('DOMContentLoaded', function () {
            const passwordField = document.getElementById('password');
            if (!passwordField) {
                return;
            }

            const togglePasswordVisibility = (field) => {
                const icon = field.nextElementSibling;
                if (field.type === 'password') {
                    field.type = 'text';
                    icon.classList.remove('bx-eye-closed');
                    icon.classList.add('bx-eye');
                } else {
                    field.type = 'password';
                    icon.classList.remove('bx-eye');
                    icon.classList.add('bx-eye-closed');
                }
            };

             passwordField.nextElementSibling.addEventListener('click', () => togglePasswordVisibility(passwordField));

});


    </script>
</section>

<?php
clear_old_input();
require_once dirname(__DIR__) . '/includes/footer.php';
