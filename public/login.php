<?php
/**
 * SkillBridge Campus - Student Login
 *
 * Implements CSRF protection, rate limiting, password_verify(),
 * account status enforcement, role separation, and secure sessions.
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
        set_flash('error', sprintf(
            'Too many failed login attempts. Please try again in %d minute(s).',
            (int) ceil($wait / 60)
        ));
        redirect_to('login.php');
    }

    if (!is_valid_email($email) || !is_string($password) || $password === '') {
        rate_limit_record_failure('student_login_ip', $ip, 900);

        if ($email !== '') {
            rate_limit_record_failure('student_login_email', $email, 900);
        }

        set_old_input(['email' => $email]);
        set_validation_errors([
            'Please enter a valid university email address and password.'
        ]);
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
        set_flash(
            'error',
            'Administrator accounts must sign in through the dedicated Administrator Login page.'
        );
        redirect_to('login.php');
    }

    if (($user['account_status'] ?? '') !== 'Active') {
        set_old_input(['email' => $email]);

        set_flash(
            'error',
            'Your student account is currently ' .
            strtolower((string) $user['account_status']) .
            ' and cannot be accessed.'
        );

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

<style>
/* =========================================
   SKILLBRIDGE STUDENT LOGIN
   Styles are scoped to this page only.
========================================= */

.sb-login-page {
    width: 100%;
    max-width: 1050px;
    margin: 45px auto;
    padding: 20px;
}

.sb-login-card {
    display: grid;
    grid-template-columns: 1fr 1fr;
    background: #ffffff;
    border: 1px solid #e5eaf1;
    border-radius: 22px;
    overflow: hidden;
    box-shadow: 0 18px 55px rgba(20, 61, 115, 0.10);
    min-height: 570px;
}

/* Left branding panel */

.sb-login-brand {
    position: relative;
    display: flex;
    flex-direction: column;
    justify-content: center;
    padding: 55px 45px;
    background: linear-gradient(145deg, #143d73, #0c2850);
    color: #ffffff;
    overflow: hidden;
}

.sb-login-brand::before,
.sb-login-brand::after {
    content: "";
    position: absolute;
    border: 1px solid rgba(255,255,255,0.10);
    border-radius: 50%;
    pointer-events: none;
}

.sb-login-brand::before {
    width: 300px;
    height: 300px;
    right: -130px;
    top: -100px;
}

.sb-login-brand::after {
    width: 220px;
    height: 220px;
    left: -120px;
    bottom: -90px;
}

.sb-brand-content {
    position: relative;
    z-index: 1;
}

.sb-brand-mark {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 55px;
    height: 55px;
    margin-bottom: 35px;
    border-radius: 15px;
    background: #ffffff;
    color: #143d73;
    font-size: 25px;
    font-weight: 800;
}

.sb-brand-name {
    margin: 0 0 12px;
    color: #ffffff;
    font-size: 29px;
    font-weight: 800;
    letter-spacing: -0.8px;
}

.sb-brand-heading {
    margin: 0 0 18px;
    color: #ffffff;
    font-size: 34px;
    line-height: 1.25;
    font-weight: 750;
}

.sb-brand-description {
    max-width: 380px;
    color: rgba(255,255,255,0.78);
    font-size: 15px;
    line-height: 1.8;
}

.sb-brand-features {
    display: grid;
    gap: 16px;
    margin-top: 35px;
}

.sb-brand-feature {
    display: flex;
    align-items: center;
    gap: 12px;
    color: rgba(255,255,255,0.92);
    font-size: 14px;
}

.sb-feature-check {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    width: 25px;
    height: 25px;
    border-radius: 50%;
    background: rgba(255,255,255,0.16);
    color: #ffffff;
    font-weight: 700;
}

/* Right login form */

.sb-login-form-panel {
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 55px 45px;
}

.sb-login-form-content {
    width: 100%;
    max-width: 390px;
}

.sb-login-eyebrow {
    display: inline-block;
    margin-bottom: 12px;
    color: #1d63dc;
    font-size: 12px;
    font-weight: 800;
    letter-spacing: 1.5px;
    text-transform: uppercase;
}

.sb-login-title {
    margin: 0 0 10px;
    color: #162235;
    font-size: 31px;
    line-height: 1.3;
    font-weight: 800;
}

.sb-login-subtitle {
    margin: 0 0 32px;
    color: #66758b;
    font-size: 14px;
    line-height: 1.7;
}

.sb-login-field {
    margin-bottom: 22px;
}

.sb-login-label {
    display: block;
    margin-bottom: 9px;
    color: #24334a;
    font-size: 13px;
    font-weight: 700;
}

.sb-login-input-wrap {
    position: relative;
}

.sb-login-input {
    display: block;
    width: 100%;
    min-height: 52px;
    padding: 13px 15px;
    border: 1px solid #dce3ee;
    border-radius: 10px;
    outline: none;
    background: #ffffff;
    color: #162235;
    font-family: inherit;
    font-size: 14px;
    transition: border-color 0.2s, box-shadow 0.2s;
    box-sizing: border-box;
}

.sb-login-input:focus {
    border-color: #1d63dc;
    box-shadow: 0 0 0 4px rgba(29,99,220,0.10);
}

.sb-login-input::placeholder {
    color: #9aa6b6;
}

.sb-password-input {
    padding-right: 75px;
}

.sb-password-toggle {
    position: absolute;
    top: 50%;
    right: 13px;
    transform: translateY(-50%);
    border: none;
    padding: 7px;
    background: transparent;
    color: #1d63dc;
    font-family: inherit;
    font-size: 12px;
    font-weight: 700;
    cursor: pointer;
}

.sb-password-toggle:hover {
    color: #143d73;
}

.sb-login-submit {
    display: block;
    width: 100%;
    min-height: 52px;
    margin-top: 8px;
    border: none;
    border-radius: 10px;
    background: #143d73;
    color: #ffffff;
    font-family: inherit;
    font-size: 15px;
    font-weight: 700;
    cursor: pointer;
    transition: background 0.2s, transform 0.2s, box-shadow 0.2s;
}

.sb-login-submit:hover {
    background: #1d63dc;
    transform: translateY(-1px);
    box-shadow: 0 8px 20px rgba(20,61,115,0.18);
}

.sb-login-submit:focus-visible,
.sb-password-toggle:focus-visible {
    outline: 3px solid rgba(29,99,220,0.35);
    outline-offset: 3px;
}

.sb-login-register {
    margin: 27px 0 0;
    text-align: center;
    color: #66758b;
    font-size: 13px;
}

.sb-login-register a {
    color: #1d63dc;
    font-weight: 700;
    text-decoration: none;
}

.sb-login-register a:hover {
    text-decoration: underline;
}

.sb-login-bottom-note {
    margin-top: 32px;
    padding-top: 20px;
    border-top: 1px solid #edf0f5;
    color: #8a96a8;
    font-size: 11px;
    line-height: 1.6;
    text-align: center;
}

/* Responsive layout */

@media (max-width: 760px) {
    .sb-login-page {
        margin: 20px auto;
        padding: 12px;
    }

    .sb-login-card {
        grid-template-columns: 1fr;
        min-height: auto;
        border-radius: 16px;
    }

    .sb-login-brand {
        padding: 32px 27px;
    }

    .sb-brand-mark {
        width: 45px;
        height: 45px;
        margin-bottom: 20px;
        font-size: 21px;
    }

    .sb-brand-name {
        font-size: 23px;
    }

    .sb-brand-heading {
        font-size: 27px;
    }

    .sb-brand-description {
        font-size: 13px;
    }

    .sb-brand-features {
        gap: 10px;
        margin-top: 20px;
    }

    .sb-login-form-panel {
        padding: 35px 25px;
    }

    .sb-login-title {
        font-size: 27px;
    }
}

@media (max-width: 380px) {
    .sb-login-form-panel {
        padding: 30px 18px;
    }

    .sb-login-brand {
        padding: 28px 20px;
    }
}
</style>

<section class="sb-login-page">
    <div class="sb-login-card">

        <!-- Branding panel -->
        <div class="sb-login-brand">
            <div class="sb-brand-content">

                <div class="sb-brand-mark" aria-hidden="true">S</div>

                <p class="sb-brand-name">SkillBridge Campus</p>

                <h2 class="sb-brand-heading">
                    Discover.<br>
                    Connect.<br>
                    Grow.
                </h2>

                <p class="sb-brand-description">
                    Your university community is full of knowledge.
                    Connect with fellow students, share your abilities,
                    and learn something new.
                </p>

                <div class="sb-brand-features">
                    <div class="sb-brand-feature">
                        <span class="sb-feature-check" aria-hidden="true">✓</span>
                        Discover new skills
                    </div>

                    <div class="sb-brand-feature">
                        <span class="sb-feature-check" aria-hidden="true">✓</span>
                        Learn from fellow students
                    </div>

                    <div class="sb-brand-feature">
                        <span class="sb-feature-check" aria-hidden="true">✓</span>
                        Share what you know
                    </div>
                </div>

            </div>
        </div>

        <!-- Login form panel -->
        <div class="sb-login-form-panel">
            <div class="sb-login-form-content">

                <span class="sb-login-eyebrow">Student Portal</span>

                <h1 class="sb-login-title">Welcome back!</h1>

                <p class="sb-login-subtitle">
                    Sign in to your account and continue your learning journey.
                </p>

                <form
                    method="post"
                    action="<?= e(app_url('login.php')) ?>"
                    novalidate
                >
                    <?= csrf_field() ?>

                    <div class="sb-login-field">
                        <label class="sb-login-label" for="email">
                            University Email Address
                        </label>

                        <input
                            type="email"
                            id="email"
                            name="email"
                            class="sb-login-input"
                            maxlength="100"
                            placeholder="Enter your university email"
                            required
                            autocomplete="email"
                            value="<?= e(old('email')) ?>"
                        >
                    </div>

                    <div class="sb-login-field">
                        <label class="sb-login-label" for="password">
                            Password
                        </label>

                        <div class="sb-login-input-wrap">
                            <input
                                type="password"
                                id="password"
                                name="password"
                                class="sb-login-input sb-password-input"
                                placeholder="Enter your password"
                                required
                                autocomplete="current-password"
                            >

                            <button
                                type="button"
                                class="sb-password-toggle"
                                id="passwordToggle"
                                aria-label="Show password"
                                aria-controls="password"
                                aria-pressed="false"
                            >
                                Show
                            </button>
                        </div>
                    </div>

                    <button type="submit" class="sb-login-submit">
                        Sign In to Your Account
                    </button>
                </form>

                <p class="sb-login-register">
                    New student?
                    <a href="<?= e(app_url('register.php')) ?>">
                        Create a free account
                    </a>
                </p>

                <div class="sb-login-bottom-note">
                    SkillBridge Campus · Learn together, grow together.
                </div>

            </div>
        </div>

    </div>
</section>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const passwordField = document.getElementById('password');
    const passwordToggle = document.getElementById('passwordToggle');

    if (!passwordField || !passwordToggle) {
        return;
    }

    passwordToggle.addEventListener('click', function () {
        const isPasswordHidden = passwordField.type === 'password';

        passwordField.type = isPasswordHidden ? 'text' : 'password';

        passwordToggle.textContent = isPasswordHidden ? 'Hide' : 'Show';

        passwordToggle.setAttribute(
            'aria-label',
            isPasswordHidden ? 'Hide password' : 'Show password'
        );

        passwordToggle.setAttribute(
            'aria-pressed',
            isPasswordHidden ? 'true' : 'false'
        );
    });
});
</script>

<?php
clear_old_input();
require_once dirname(__DIR__) . '/includes/footer.php';
?>
