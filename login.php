<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/rate_limit.php';
require_once __DIR__ . '/includes/verification.php';

scholarlocal_send_no_cache_headers();

$pdo = get_db();
$user = current_user();
$selfRegEnabled = is_setting_enabled('student_self_registration', true);
$verifyRequired = is_setting_enabled('email_verification_required', true);
$mode = (($_GET['mode'] ?? 'login') === 'register' && $selfRegEnabled) ? 'register' : 'login';
$next = safe_redirect_path((string) ($_GET['next'] ?? $_POST['next'] ?? ''), 'index.php');
$message = '';
$messageType = 'error';

if (isset($_GET['notice'])) {
    if ($_GET['notice'] === 'suspended') {
        $message = 'This account has been suspended. Contact the repository office.';
    } elseif ($_GET['notice'] === 'password_reset') {
        $message = 'Your password has been reset. You can now sign in with your new password.';
        $messageType = 'success';
    } elseif ($_GET['notice'] === 'already_verified') {
        $message = 'Your email is already verified. Please sign in with your institutional credentials.';
        $messageType = 'success';
    }
}

// Preserve form inputs across validation errors
$form = [
    'first_name'   => '',
    'middle_name'  => '',
    'last_name'    => '',
    'account_type' => 'student',
    'student_id'   => '',
    'program'      => '',
    'email'        => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    enforce_rate_limit('auth_login', 15, 300, null, false);
    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        $message = 'Session expired. Please refresh and try again.';
    } else {
        $action = (string) ($_POST['action'] ?? 'login');

        if ($action === 'register') {
            if (!$selfRegEnabled) {
                $mode = 'login';
                $message = 'Self-registration is currently disabled by the repository administrator.';
            } else {
                $mode = 'register';
                $form['first_name'] = trim((string) ($_POST['first_name'] ?? ''));
                $form['middle_name'] = trim((string) ($_POST['middle_name'] ?? ''));
                $form['last_name'] = trim((string) ($_POST['last_name'] ?? ''));
                $rawType = strtolower(trim((string) ($_POST['account_type'] ?? 'student')));
                $form['account_type'] = in_array($rawType, ['student', 'faculty'], true) ? $rawType : 'student';
                $form['student_id'] = strtoupper(trim((string) ($_POST['student_id'] ?? '')));
                $form['program'] = (string) ($_POST['program'] ?? '');
                $form['email'] = strtolower(trim((string) ($_POST['email'] ?? '')));
                $password = (string) ($_POST['password'] ?? '');
                $consent = !empty($_POST['privacy_consent']);
                $fullName = format_full_name($form['first_name'], $form['middle_name'], $form['last_name']);

                if (mb_strlen($form['first_name']) < 2 || mb_strlen($form['last_name']) < 2) {
                    $message = 'Enter your first name and last name (at least 2 characters each).';
                } elseif (
                    mb_strlen($form['first_name']) > 60
                    || mb_strlen($form['middle_name']) > 60
                    || mb_strlen($form['last_name']) > 60
                ) {
                    $message = 'First, middle, and last names must each be 60 characters or fewer.';
                } elseif (mb_strlen($form['student_id']) < 5 || mb_strlen($form['student_id']) > 40) {
                    $message = $form['account_type'] === 'faculty'
                        ? 'Enter a valid PUP faculty ID (5 to 40 characters).'
                        : 'Enter a valid PUP student number (5 to 40 characters).';
                } elseif (!array_key_exists($form['program'], ITECH_PROGRAMS)) {
                    $message = 'Select your diploma program.';
                } elseif (!is_valid_pup_email($form['email']) || strlen($form['email']) > 160) {
                    $message = 'Use a valid PUP institutional email address (@iskolarngbayan.pup.edu.ph or @pup.edu.ph).';
                } elseif ($form['account_type'] === 'faculty' && !str_ends_with($form['email'], '@pup.edu.ph')) {
                    $message = 'Faculty self-registration requires a @pup.edu.ph institutional email address.';
                } elseif (strlen($password) < 8 || trim($password) === '') {
                    $message = 'Use a password with at least eight non-space characters.';
                } elseif (strlen($password) > 72) {
                    $message = 'Password must be 72 characters or fewer.';
                } elseif (!$consent) {
                    $message = 'Please accept the Data Privacy Notice to create an account.';
                } elseif ($verifyRequired && !is_mailer_configured()) {
                    $message = 'Email verification is enabled, but the server email delivery settings are not configured yet. Please contact the repository administrator.';
                } else {
                    $dup = $pdo->prepare(
                        'SELECT id, email, student_id, account_status, email_verified, verify_sent_at
                         FROM users
                         WHERE email = ? OR student_id = ?
                         LIMIT 2'
                    );
                    $dup->execute([$form['email'], $form['student_id']]);
                    $matches = $dup->fetchAll();

                    $reusablePendingId = null;
                    $reusablePendingSentAt = 0;
                    if (count($matches) === 1) {
                        $m = $matches[0];
                        if (
                            $m['account_status'] === 'pending'
                            && (int) ($m['email_verified'] ?? 0) === 0
                            && strtolower((string) $m['email']) === $form['email']
                            && strtoupper((string) $m['student_id']) === $form['student_id']
                        ) {
                            $reusablePendingId = (int) $m['id'];
                            $reusablePendingSentAt = (int) ($m['verify_sent_at'] ?? 0);
                        }
                    }

                    if (!empty($matches) && $reusablePendingId === null) {
                        $message = 'An account with that institutional email or student/faculty ID already exists.';
                    } else {
                        $role = $form['account_type']; // Strictly 'student' or 'faculty'
                        $hash = password_hash($password, PASSWORD_BCRYPT);
                        $initialStatus = $verifyRequired ? 'pending' : 'active';
                        $initialVerified = $verifyRequired ? 0 : 1;

                        try {
                            if ($reusablePendingId !== null) {
                                $upd = $pdo->prepare(
                                    'UPDATE users
                                     SET first_name = ?, middle_name = ?, last_name = ?, full_name = ?, program = ?, password_hash = ?, role = ?, account_status = ?, email_verified = ?
                                     WHERE id = ? AND account_status = \'pending\' AND email_verified = 0'
                                );
                                $upd->execute([
                                    $form['first_name'],
                                    $form['middle_name'],
                                    $form['last_name'],
                                    $fullName,
                                    $form['program'],
                                    $hash,
                                    $role,
                                    $initialStatus,
                                    $initialVerified,
                                    $reusablePendingId,
                                ]);
                                $newId = $reusablePendingId;
                                log_audit($newId, 'USER_REGISTRATION_RETRIED', 'user', $newId, "Retried unverified {$role} registration (status={$initialStatus})");
                            } else {
                                $stmt = $pdo->prepare(
                                    'INSERT INTO users (first_name, middle_name, last_name, full_name, student_id, program, email, password_hash, role, account_status, email_verified)
                                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                                );
                                $stmt->execute([
                                    $form['first_name'],
                                    $form['middle_name'],
                                    $form['last_name'],
                                    $fullName,
                                    $form['student_id'],
                                    $form['program'],
                                    $form['email'],
                                    $hash,
                                    $role,
                                    $initialStatus,
                                    $initialVerified,
                                ]);
                                $newId = (int) $pdo->lastInsertId();
                                log_audit($newId, 'USER_REGISTERED', 'user', $newId, "Registered {$role} account (status={$initialStatus})");
                            }

                            if ($verifyRequired) {
                                $cooldownLeft = VERIFY_RESEND_COOLDOWN - (time() - $reusablePendingSentAt);
                                if ($reusablePendingId !== null && $cooldownLeft > 0) {
                                    $_SESSION['pending_verify_user'] = $newId;
                                    $_SESSION['verify_next'] = $next;
                                    header('Location: ' . url('verify.php'));
                                    exit;
                                }
                                $sent = send_verification_code($pdo, [
                                    'id'        => $newId,
                                    'email'     => $form['email'],
                                    'full_name' => $fullName,
                                ]);
                                $_SESSION['pending_verify_user'] = $newId;
                                $_SESSION['verify_next'] = $next;
                                $_SESSION['verify_flash'] = $sent ? 'sent' : 'failed';
                                header('Location: ' . url('verify.php'));
                                exit;
                            }

                            session_regenerate_id(true);
                            rotate_csrf_token();
                            $_SESSION['user_id'] = $newId;
                            $_SESSION['user_role'] = $role;
                            header('Location: ' . url($next));
                            exit;
                        } catch (PDOException $ex) {
                            error_log('[ScholarLocal Register DB Error] ' . $ex->getMessage());
                            $message = 'An account with that email or student/faculty ID already exists.';
                        }
                    }
                }
            }
        } else {
            $form['email'] = strtolower(trim((string) ($_POST['email'] ?? '')));
            $password = (string) ($_POST['password'] ?? '');

            if ($form['email'] === '' || $password === '') {
                $message = 'Enter your institutional email and password.';
            } else {
                enforce_rate_limit('auth_login_email', 10, 300, null, false, $form['email']);

                $stmt = $pdo->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
                $stmt->execute([$form['email']]);
                $found = $stmt->fetch();

                if (!$found) {
                    dummy_password_verify($password);
                    $message = 'The email or password is incorrect.';
                } elseif (!verify_user_password($pdo, $found, $password)) {
                    log_audit((int) $found['id'], 'LOGIN_FAILED', 'user', (int) $found['id'], 'Incorrect password on student/faculty portal');
                    $message = 'The email or password is incorrect.';
                } elseif (
                    $found['account_status'] === 'pending'
                    && (int) ($found['email_verified'] ?? 0) === 0
                    && $verifyRequired
                ) {
                    if (!is_mailer_configured()) {
                        $message = 'Your account requires email verification, but server email delivery settings are not configured yet. Please contact the repository administrator.';
                    } else {
                        $_SESSION['pending_verify_user'] = (int) $found['id'];
                        $_SESSION['verify_next'] = $next;
                        $expired = time() > (int) ($found['verify_expires_at'] ?? 0);
                        $locked = (int) ($found['verify_attempts'] ?? 0) >= VERIFY_MAX_ATTEMPTS;
                        $wrongPurpose = (string) ($found['otp_purpose'] ?? '') !== 'verify_email';
                        $cooldownPassed = (time() - (int) ($found['verify_sent_at'] ?? 0)) >= VERIFY_RESEND_COOLDOWN;
                        if (empty($found['verify_code_hash']) || (($expired || $locked || $wrongPurpose) && $cooldownPassed)) {
                            $sent = send_verification_code($pdo, $found);
                            $_SESSION['verify_flash'] = $sent ? 'sent' : 'failed';
                        }
                        header('Location: ' . url('verify.php'));
                        exit;
                    }
                } elseif ($found['account_status'] !== 'active') {
                    $message = 'This account is ' . (string) $found['account_status'] . '. Contact the repository office.';
                } else {
                    session_regenerate_id(true);
                    rotate_csrf_token();
                    $_SESSION['user_id'] = (int) $found['id'];
                    $_SESSION['user_role'] = $found['role'];
                    log_audit((int) $found['id'], 'USER_LOGIN', 'user', (int) $found['id'], 'Signed in via institutional portal');
                    header('Location: ' . url($next));
                    exit;
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="description" content="Sign in or register for ScholarLocal, the PUP Institute of Technology research repository.">
    <meta name="theme-color" content="#800000">
    <title><?= $mode === 'register' ? 'Register' : 'Sign in' ?> · <?= e(APP_NAME) ?></title>
    <link rel="icon" type="image/svg+xml" href="<?= e(url('assets/images/favicon.svg')) ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Source+Sans+3:wght@400;500;600;700&family=Source+Serif+4:opsz,wght@8..60,600;8..60,700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= e(url('assets/css/style.css?v=' . APP_VERSION)) ?>">
</head>
<body>
<a class="skip-link" href="#main-content">Skip to main content</a>
<main class="auth-main" id="main-content">
    <div class="watermark">
        <img class="seal seal-large" src="<?= e(url('assets/images/scholarlocal-logo.png')) ?>" alt="" aria-hidden="true">
    </div>
    <section class="auth-card<?= $mode === 'register' ? ' auth-card-wide' : '' ?>">
        <a class="auth-brand" href="<?= e(url('index.php')) ?>">
            <img class="seal" src="<?= e(url('assets/images/scholarlocal-logo.png')) ?>" alt="" width="40" height="40">
            <span>
                <strong>ScholarLocal</strong>
                <small>PUP Research Repository</small>
            </span>
        </a>

        <div class="auth-heading">
            <p class="eyebrow maroon">SECURE INSTITUTIONAL ACCESS</p>
            <h1><?= $user ? 'Account active' : ($mode === 'login' ? 'Welcome back' : 'Create your account') ?></h1>
            <p>
                <?= $user
                    ? 'Signed in as ' . e($user['full_name']) . '.'
                    : ($mode === 'login'
                        ? 'Sign in with your PUP institutional email to view full PDFs and track download requests.'
                        : 'Register as a PUP ITECH student or faculty member.') ?>
            </p>
        </div>

        <?php if ($user): ?>
            <div class="signed-in-card">
                <div>
                    <strong><?= e($user['full_name']) ?></strong>
                    <span><?= e($user['student_id']) ?> &middot; <?= e($user['program']) ?> (<?= e(role_label($user['role'])) ?>)</span>
                    <small><?= e($user['email']) ?></small>
                </div>
                <a class="auth-submit" href="<?= e(url('account.php')) ?>">My Account &amp; Settings</a>
                <?php if (is_admin($user)): ?>
                    <a class="auth-submit" href="<?= e(url('admin/index.php')) ?>">Open Admin Dashboard</a>
                <?php endif; ?>
                <form method="post" action="<?= e(url('logout.php')) ?>">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <button class="outline-button" type="submit" style="width:100%;justify-content:center;">Sign out</button>
                </form>
            </div>
        <?php else: ?>
            <form method="post" action="<?= e(url('login.php?mode=' . $mode . ($next !== 'index.php' ? '&next=' . urlencode($next) : ''))) ?>">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="<?= e($mode) ?>">
                <input type="hidden" name="next" value="<?= e($next) ?>">

                <?php if ($mode === 'register'): ?>
                    <div class="role-toggle-group" role="radiogroup" aria-label="Account type">
                        <span class="role-toggle-label">I am signing up as</span>
                        <div class="segmented-toggle" id="signupRoleToggle">
                            <input type="radio" id="roleStudent" name="account_type" value="student" <?= $form['account_type'] === 'student' ? 'checked' : '' ?>>
                            <label for="roleStudent">Student</label>
                            <input type="radio" id="roleFaculty" name="account_type" value="faculty" <?= $form['account_type'] === 'faculty' ? 'checked' : '' ?>>
                            <label for="roleFaculty">Faculty</label>
                        </div>
                    </div>

                    <div class="name-fields-grid">
                        <label>
                            <span>First name</span>
                            <div class="field">
                                <input name="first_name" maxlength="60" autocomplete="given-name" value="<?= e($form['first_name']) ?>" placeholder="Juan" required>
                            </div>
                        </label>
                        <label>
                            <span>Middle name <small class="optional-tag">(optional)</small></span>
                            <div class="field">
                                <input name="middle_name" maxlength="60" autocomplete="additional-name" value="<?= e($form['middle_name']) ?>" placeholder="Mendoza">
                            </div>
                        </label>
                        <label class="name-last">
                            <span>Last name</span>
                            <div class="field">
                                <input name="last_name" maxlength="60" autocomplete="family-name" value="<?= e($form['last_name']) ?>" placeholder="Dela Cruz" required>
                            </div>
                        </label>
                    </div>

                    <label>
                        <span id="signupIdLabel"><?= $form['account_type'] === 'faculty' ? 'Faculty ID' : 'Student Number' ?></span>
                        <div class="field">
                            <input id="signupIdInput" name="student_id" maxlength="40" value="<?= e($form['student_id']) ?>" placeholder="<?= $form['account_type'] === 'faculty' ? 'FAC-00105' : '2024-00000-MN-0' ?>" required>
                        </div>
                    </label>

                    <label>
                        <span>Diploma program</span>
                        <div class="field">
                            <select name="program" required>
                                <option value="" disabled <?= $form['program'] === '' ? 'selected' : '' ?>>Select your program</option>
                                <?php foreach (ITECH_PROGRAMS as $code => $label): ?>
                                    <option value="<?= e($code) ?>" <?= $form['program'] === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </label>
                <?php endif; ?>

                <label>
                    <span>Institutional email</span>
                    <div class="field">
                        <input id="signupEmailInput" name="email" type="email" maxlength="160" autocomplete="email" value="<?= e($form['email']) ?>" placeholder="<?= ($mode === 'register' && $form['account_type'] === 'faculty') ? 'name@pup.edu.ph' : 'name@iskolarngbayan.pup.edu.ph' ?>" required>
                    </div>
                </label>

                <div class="auth-field-group">
                    <div class="label-row">
                        <label for="authPasswordInput">Password</label>
                        <?php if ($mode === 'login'): ?>
                            <a class="inline-forgot-link" href="<?= e(url('forgot-password.php')) ?>">Forgot password?</a>
                        <?php endif; ?>
                    </div>
                    <div class="field">
                        <input id="authPasswordInput" name="password" type="password" minlength="8" maxlength="72" autocomplete="<?= $mode === 'login' ? 'current-password' : 'new-password' ?>" placeholder="At least 8 characters" required>
                        <button type="button" class="toggle-password" aria-label="Show password" aria-pressed="false">
                            <svg class="icon-eye" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/>
                                <circle cx="12" cy="12" r="3"/>
                            </svg>
                            <svg class="icon-eye-off" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:none">
                                <path d="M17.94 17.94A10.9 10.9 0 0 1 12 19c-6.5 0-10-7-10-7a18.5 18.5 0 0 1 5.06-5.94"/>
                                <path d="M9.9 4.24A10.9 10.9 0 0 1 12 5c6.5 0 10 7 10 7a18.5 18.5 0 0 1-2.16 3.19"/>
                                <path d="M1 1l22 22"/>
                            </svg>
                        </button>
                    </div>
                </div>

                <div class="privacy-notice">
                    <div class="privacy-notice-heading">
                        <strong>Data Privacy Notice</strong>
                    </div>
                    <p>
                        In accordance with the Data Privacy Act of 2012 (Republic Act No. 10173), your
                        information is processed only for account verification, repository access, and
                        institutional research services.
                    </p>
                    <?php if ($mode === 'register'): ?>
                        <label class="privacy-consent">
                            <input type="checkbox" name="privacy_consent" value="1" required>
                            <span>I consent to this processing and will use repository documents for legitimate academic purposes.</span>
                        </label>
                    <?php endif; ?>
                </div>

                <?php if ($message !== ''): ?>
                    <p class="form-message <?= e($messageType) ?>" role="<?= $messageType === 'error' ? 'alert' : 'status' ?>"><?= e($message) ?></p>
                <?php endif; ?>

                <button class="auth-submit" type="submit">
                    <?= $mode === 'login' ? 'Sign in to ScholarLocal' : 'Create account' ?>
                </button>
            </form>

            <div class="auth-links">
                <?php if ($mode === 'login' && $selfRegEnabled): ?>
                    <a href="<?= e(url('login.php?mode=register' . ($next !== 'index.php' ? '&next=' . urlencode($next) : ''))) ?>">Register a new account</a>
                    <span>&middot;</span>
                <?php elseif ($mode === 'register'): ?>
                    <a href="<?= e(url('login.php?mode=login' . ($next !== 'index.php' ? '&next=' . urlencode($next) : ''))) ?>">Return to sign in</a>
                    <span>&middot;</span>
                <?php endif; ?>
                <a href="<?= e(url('admin/login.php')) ?>">Librarian &amp; Admin portal</a>
            </div>
        <?php endif; ?>

        <p class="security-note">Student/Faculty sessions and Librarian/Admin access are kept separate.</p>
    </section>
</main>
<script src="<?= e(url('assets/js/app.js?v=' . APP_VERSION)) ?>" defer></script>
</body>
</html>