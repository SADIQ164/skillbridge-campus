<?php
/**
 * SkillBridge Campus - Student Registration
 *
 * Always creates accounts with role = 'Student' and account_status = 'Active'.
 * Validates university email domains against ALLOWED_EMAIL_DOMAIN in .env.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth.php';

require_guest();

$allowedDomains = sb_allowed_email_domains();
$registrationEnabled = $allowedDomains !== [];
$allowedLevels = [
    '100 Level',
    '200 Level',
    '300 Level',
    '400 Level',
    '500 Level',
    'Postgraduate',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_valid_csrf('register.php');

    if (!$registrationEnabled) {
        set_flash('error', 'Student registration is currently unavailable because no university email domain is configured.');
        redirect_to('register.php');
    }

    $fullName = post_string('full_name', 100);
    $studentId = strtoupper(post_string('student_id', 30));
    $email = strtolower(post_string('email', 100));
    $department = post_string('department', 100);
    $level = post_string('level', 20);
    $phone = post_string('phone', 20);
    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    $errors = [];

    if ($fullName === '' || mb_strlen($fullName, 'UTF-8') < 2) {
        $errors[] = 'Full name must be at least 2 characters.';
    }

    if ($studentId === '' || preg_match('/^[A-Za-z0-9\/_-]{3,30}$/', $studentId) !== 1) {
        $errors[] = 'Student ID must be 3–30 characters (letters, numbers, hyphens, underscores, or slashes).';
    }

    if (!is_valid_email($email)) {
        $errors[] = 'Please enter a valid university email address.';
    } elseif (!is_allowed_university_email($email)) {
        $errors[] = 'Registration is restricted to approved university email domains: ' . implode(', ', $allowedDomains) . '.';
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

    if (!is_string($password) || !is_string($confirmPassword)) {
        $errors[] = 'Invalid password input.';
    } else {
        $errors = array_merge($errors, validate_password_strength($password, 6));
        if ($password !== $confirmPassword) {
            $errors[] = 'Password confirmation does not match.';
        }
    }

    if ($errors !== []) {
        set_old_input($_POST);
        set_validation_errors($errors);
        redirect_to('register.php');
    }

    try {
        $userId = db_transaction(static function (mysqli $conn) use ($studentId, $fullName, $email, $password, $phone, $department, $level): int {
            $dupStudent = db_fetch_one(
                $conn,
                'SELECT user_id FROM users WHERE student_id = ? LIMIT 1',
                's',
                [$studentId]
            );
            if ($dupStudent !== null) {
                throw new RuntimeException('DUP_STUDENT_ID');
            }

            $dupEmail = db_fetch_one(
                $conn,
                'SELECT user_id FROM users WHERE email = ? LIMIT 1',
                's',
                [$email]
            );
            if ($dupEmail !== null) {
                throw new RuntimeException('DUP_EMAIL');
            }

            $passwordHash = password_hash($password, PASSWORD_DEFAULT);
            if ($passwordHash === false) {
                throw new RuntimeException('Failed to hash student password.');
            }

            $phoneParam = $phone !== '' ? $phone : null;

            // Role is strictly forced to 'Student' server-side
            $stmt = db_exec(
                $conn,
                "INSERT INTO users (student_id, full_name, email, password_hash, phone, department, level, role, account_status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 'Student', 'Active')",
                'sssssss',
                [$studentId, $fullName, $email, $passwordHash, $phoneParam, $department, $level]
            );
            $stmt->close();

            return (int) $conn->insert_id;
        });

        clear_old_input();
        auth_login_user([
            'user_id' => $userId,
            'role' => 'Student',
            'full_name' => $fullName,
        ]);
        set_flash('success', 'Registration successful! Welcome to ' . APP_NAME . '.');
        redirect_to('/student/dashboard.php');
    } catch (RuntimeException $e) {
        set_old_input($_POST);
        if ($e->getMessage() === 'DUP_STUDENT_ID') {
            set_validation_errors(['That Student ID is already registered.']);
            redirect_to('register.php');
        }
        if ($e->getMessage() === 'DUP_EMAIL') {
            set_validation_errors(['That university email address is already registered.']);
            redirect_to('register.php');
        }
        throw $e;
    } catch (mysqli_sql_exception $e) {
        set_old_input($_POST);
        if ((int) $e->getCode() === 1062) {
            set_validation_errors(['A student account with that Student ID or email already exists.']);
            redirect_to('register.php');
        }
        error_log('[SkillBridge Registration Error] ' . $e->getMessage());
        set_flash('error', 'Registration failed due to a system error. Please try again.');
        redirect_to('register.php');
    }
}

$pageTitle = 'Student Registration';
$activeNav = 'register';
require_once dirname(__DIR__) . '/includes/header.php';
?>

<section class="card form-card">
    <h1 class="card-title">Student Registration</h1>
    <p class="muted">
        Join <?= e(APP_NAME) ?> using your university credentials. Learning is always free, and you do not need to offer a skill to request Open Learning.
    </p>

    <?php if (!$registrationEnabled): ?>
        <div class="alert alert-warning" role="alert">
            <div class="alert-body">
                <strong>Registration Unavailable:</strong> Allowed university email domains have not been configured yet in <code>.env</code> (<code>ALLOWED_EMAIL_DOMAIN</code>).
            </div>
        </div>
    <?php else: ?>
        <form method="post" action="<?= e(app_url('register.php')) ?>" novalidate>
            <?= csrf_field() ?>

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

            <div class="grid grid-2">
                <div class="form-group">
                    <label for="student_id">Student ID Number</label>
                    <input
                        type="text"
                        id="student_id"
                        name="student_id"
                        class="form-control"
                        maxlength="30"
                        required
                        value="<?= e(old('student_id')) ?>"
                    >
                </div>

                <div class="form-group">
                    <label for="level">Academic Level</label>
                    <select id="level" name="level" class="form-control" required>
                        <option value="">Select level...</option>
                        <?php foreach ($allowedLevels as $lvl): ?>
                            <option value="<?= e($lvl) ?>" <?= old('level') === $lvl ? 'selected' : '' ?>>
                                <?= e($lvl) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="form-group">
                <label for="email">University Email Address</label>
                <input
                    type="email"
                    id="email"
                    name="email"
                    class="form-control"
                    maxlength="100"
                    required
                    value="<?= e(old('email')) ?>"
                >
                <small class="form-help">
                    Permitted domain(s): <?= e(implode(', ', $allowedDomains)) ?>
                </small>
            </div>

            <div class="grid grid-2">
                <div class="form-group">
                    <label for="department">Department</label>
                    <input
                        type="text"
                        id="department"
                        name="department"
                        class="form-control"
                        maxlength="100"
                        required
                        value="<?= e(old('department')) ?>"
                    >
                </div>

                <div class="form-group">
                    <label for="phone">Phone Number <span class="muted">(Optional)</span></label>
                    <input
                        type="tel"
                        id="phone"
                        name="phone"
                        class="form-control"
                        maxlength="20"
                        value="<?= e(old('phone')) ?>"
                    >
                </div>
            </div>

            <div class="grid grid-2">
                <div class="form-group">
                    <label for="password">Password</label>
                    <div class="form-control" style="display:flex; margin:0; ">
                        <input type="password" id="password" name="password" style="flex: 1; width: 100%; height: 100%; margin: 0; border:none; background:none; font-size: 1rem; outline:none;" minlength="6" required autocomplete="new-password" >
                         <i class="bx bx-eye-closed"></i>   
                        </div>
                    <small class="form-help">Min. 6 chars with letters and numbers.</small>
                </div>

                <div class="form-group">
                    <label for="confirm_password">Confirm Password</label>
                    <div class="form-control" style="display:flex; margin:0; ">
                        <input type="password" id="confirm_password" name="confirm_password" style="flex: 1; width: 100%; height: 100%; margin: 0; border:none; background:none;font-size: 1rem; outline:none;" minlength="6" required autocomplete="new-password" >
                           <i class="bx bx-eye-closed"></i>
                    </div>
                </div>
            </div>
            <small id="password_copy_status" class="form-help" role="status" aria-live="polite"></small>

                <button type="submit" class="btn btn-primary">Create Student Account</button>
        </form>
        <p class="muted" style="margin-top: 1rem;">
            Already have a student account? <a href="<?= e(app_url('login.php')) ?>">Log in here</a>.
        </p>
    <?php endif; ?>


    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const passwordField = document.getElementById('password');
            const confirmPasswordField = document.getElementById('confirm_password');
            const copyStatus = document.getElementById('password_copy_status');

            if (!passwordField || !confirmPasswordField || !copyStatus) {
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

            const copyMenu = document.createElement('div');
            copyMenu.className = 'password-copy-menu';
            copyMenu.setAttribute('role', 'menu');
            copyMenu.hidden = true;

            const copyMenuItem = document.createElement('button');
            copyMenuItem.type = 'button';
            copyMenuItem.className = 'password-copy-menu-item';
            copyMenuItem.setAttribute('role', 'menuitem');
            copyMenuItem.textContent = 'Copy';
            copyMenu.appendChild(copyMenuItem);

            const pasteMenuItem = document.createElement('button');
            pasteMenuItem.type = 'button';
            pasteMenuItem.className = 'password-copy-menu-item';
            pasteMenuItem.setAttribute('role', 'menuitem');
            pasteMenuItem.textContent = 'Paste';
            copyMenu.appendChild(pasteMenuItem);

            document.body.appendChild(copyMenu);

            let pendingCopyText = '';
            let menuOwner = null;
            let rightClickSelection = null;
            let pendingPasteRange = null;

            const closeCopyMenu = () => {
                copyMenu.hidden = true;
                pendingCopyText = '';
                pendingPasteRange = null;
                menuOwner = null;
            };

            const fallbackCopy = (text) => {
                const temporaryField = document.createElement('textarea');
                temporaryField.value = text;
                temporaryField.setAttribute('readonly', '');
                temporaryField.style.position = 'fixed';
                temporaryField.style.opacity = '0';
                document.body.appendChild(temporaryField);
                temporaryField.select();

                let copied = false;
                try {
                    copied = document.execCommand('copy');
                } finally {
                    temporaryField.remove();
                }

                if (!copied) {
                    throw new Error('Clipboard copy was rejected.');
                }
            };

            const writeClipboard = (text) => {
                try {
                    if (navigator.clipboard && window.isSecureContext) {
                        return navigator.clipboard.writeText(text).catch(() => fallbackCopy(text));
                    }

                    fallbackCopy(text);
                    return Promise.resolve();
                } catch (error) {
                    return Promise.reject(error);
                }
            };

            const reportCopy = (text) => {
                copyStatus.textContent = '';
                writeClipboard(text)
                    .then(() => {
                        copyStatus.textContent = 'copied';
                    })
                    .catch(() => {
                        copyStatus.textContent = 'Copy failed. Your browser did not allow clipboard access.';
                    });
            };

            const pasteFromClipboard = (field, range) => {
                if (!navigator.clipboard || !window.isSecureContext) {
                    copyStatus.textContent = 'Clipboard access is unavailable. Use Ctrl+V or Cmd+V to paste.';
                    return;
                }

                copyStatus.textContent = '';
                try {
                    navigator.clipboard.readText()
                        .then((text) => {
                            if (text === '') {
                                copyStatus.textContent = 'The clipboard is empty.';
                                return;
                            }

                            const start = Math.min(range.start, field.value.length);
                            const end = Math.min(range.end, field.value.length);
                            field.focus();
                            field.setRangeText(text, start, end, 'end');
                            field.dispatchEvent(new Event('input', { bubbles: true }));
                        })
                        .catch(() => {
                            copyStatus.textContent = 'Paste failed. Your browser did not allow clipboard access; use Ctrl+V or Cmd+V.';
                        });
                } catch (error) {
                    copyStatus.textContent = 'Paste failed. Your browser did not allow clipboard access; use Ctrl+V or Cmd+V.';
                }
            };

            const selectedText = (field) => {
                const start = field.selectionStart;
                const end = field.selectionEnd;
                return start !== end ? field.value.slice(start, end) : '';
            };

            [passwordField, confirmPasswordField].forEach((field) => {
                field.addEventListener('pointerdown', (event) => {
                    if (field.type === 'password' && event.button === 2) {
                        rightClickSelection = {
                            start: field.selectionStart,
                            end: field.selectionEnd,
                        };
                    } else {
                        rightClickSelection = null;
                    }
                });

                field.addEventListener('contextmenu', (event) => {
                    if (field.type !== 'password') {
                        return;
                    }

                    const selection = rightClickSelection;
                    rightClickSelection = null;
                    const text = selection !== null && selection.start !== selection.end
                        ? field.value.slice(selection.start, selection.end)
                        : selectedText(field);

                    event.preventDefault();
                    pendingCopyText = text;
                    menuOwner = field;
                    pendingPasteRange = {
                        start: selection !== null && selection.start !== selection.end
                            ? selection.start
                            : field.selectionStart,
                        end: selection !== null && selection.start !== selection.end
                            ? selection.end
                            : field.selectionEnd,
                    };
                    copyMenuItem.disabled = text === '';
                    copyMenu.hidden = false;
                    copyMenu.style.left = Math.max(8, Math.min(event.clientX, window.innerWidth - copyMenu.offsetWidth - 8)) + 'px';
                    copyMenu.style.top = Math.max(8, Math.min(event.clientY, window.innerHeight - copyMenu.offsetHeight - 8)) + 'px';
                    (text !== '' ? copyMenuItem : pasteMenuItem).focus();
                });

                field.addEventListener('keydown', (event) => {
                    const isCopyShortcut = (event.ctrlKey || event.metaKey)
                        && !event.altKey
                        && !event.shiftKey
                        && event.key.toLowerCase() === 'c';
                    if (field.type !== 'password' || !isCopyShortcut) {
                        return;
                    }

                    const text = selectedText(field);
                    if (text === '') {
                        return;
                    }

                    event.preventDefault();
                    closeCopyMenu();
                    reportCopy(text);
                });
            });

            copyMenuItem.addEventListener('click', () => {
                const text = pendingCopyText;
                closeCopyMenu();
                if (text !== '') {
                    reportCopy(text);
                }
            });

            pasteMenuItem.addEventListener('click', () => {
                const field = menuOwner;
                const range = pendingPasteRange;
                closeCopyMenu();
                if (field && range) {
                    pasteFromClipboard(field, range);
                }
            });

            document.addEventListener('pointerdown', (event) => {
                if (!copyMenu.hidden && !copyMenu.contains(event.target)) {
                    closeCopyMenu();
                }
            });

            document.addEventListener('keydown', (event) => {
                if (event.key === 'Escape' && !copyMenu.hidden) {
                    const owner = menuOwner;
                    closeCopyMenu();
                    if (owner) {
                        owner.focus();
                    }
                }
            });

            window.addEventListener('resize', closeCopyMenu);
            window.addEventListener('scroll', closeCopyMenu, true);

            passwordField.nextElementSibling.addEventListener('click', () => togglePasswordVisibility(passwordField));
            confirmPasswordField.nextElementSibling.addEventListener('click', () => togglePasswordVisibility(confirmPasswordField));
        });
    </script>
</section>

<?php
clear_old_input();
require_once dirname(__DIR__) . '/includes/footer.php';
