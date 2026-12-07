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

if (isset($_GET['notice']) && $_GET['notice'] === 'suspended') {
    $message = 'This account has been suspended. Contact the repository office.';
}

// Preserve form inputs across validation errors
$form = [
    'full_name'  => '',
    'student_id' => '',
    'program'    => '',
    'email'      => '',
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
                $form['full_name'] = trim((string) ($_POST['full_name'] ?? ''));
                $form['student_id'] = strtoupper(trim((string) ($_POST['student_id'] ?? '')));
                $form['program'] = (string) ($_POST['program'] ?? '');
                $form['email'] = strtolower(trim((string) ($_POST['email'] ?? '')));
                $password = (string) ($_POST['password'] ?? '');
                $consent = !empty($_POST['privacy_consent']);

                if (mb_strlen($form['full_name']) < 3 || mb_strlen($form['student_id']) < 5) {
                    $message = 'Enter your full name and valid PUP student/faculty ID.';
                } elseif (mb_strlen($form['full_name']) > 120) {
                    $message = 'Full name must be 120 characters or fewer.';
                } elseif (mb_strlen($form['student_id']) > 40) {
                    $message = 'Student/faculty ID must be 40 characters or fewer.';
                } elseif (!array_key_exists($form['program'], ITECH_PROGRAMS)) {
                    $message = 'Select your diploma program.';
                } elseif (!is_valid_pup_email($form['email']) || strlen($form['email']) > 160) {
                    $message = 'Use a valid PUP institutional email address (@iskolarngbayan.pup.edu.ph or @pup.edu.ph).';
                } elseif (strlen($password) < 8) {
                    $message = 'Use a password with at least eight characters.';
                } elseif (!$consent) {
                    $message = 'Please accept the Data Privacy Notice to create an account.';
                } elseif ($verifyRequired && !is_mailer_configured()) {
                    $message = 'Email verification is enabled, but the server email delivery settings are not configured yet. Please contact the repository administrator.';
                } else {
                    $dup = $pdo->prepare(
                        'SELECT id, email, student_id, account_status, email_verified
                         FROM users
                         WHERE email = ? OR student_id = ?
                         LIMIT 2'
                    );
                    $dup->execute([$form['email'], $form['student_id']]);
                    $matches = $dup->fetchAll();

                    $reusablePendingId = null;
                    if (count($matches) === 1) {
                        $m = $matches[0];
                        if (
                            $m['account_status'] === 'pending'
                            && (int) ($m['email_verified'] ?? 0) === 0
                            && strtolower((string) $m['email']) === $form['email']
                            && strtoupper((string) $m['student_id']) === $form['student_id']
                        ) {
                            $reusablePendingId = (int) $m['id'];
                        }
                    }

                    if (!empty($matches) && $reusablePendingId === null) {
                        $message = 'An account with that email or student/faculty ID already exists.';
                    } else {
                        $role = str_ends_with($form['email'], '@pup.edu.ph') ? 'faculty' : 'student';
                        $hash = password_hash($password, PASSWORD_BCRYPT);
                        $initialStatus = $verifyRequired ? 'pending' : 'active';
                        $initialVerified = $verifyRequired ? 0 : 1;

                        try {
                            if ($reusablePendingId !== null) {
                                $upd = $pdo->prepare(
                                    'UPDATE users
                                     SET full_name = ?, program = ?, password_hash = ?, role = ?, account_status = ?, email_verified = ?
                                     WHERE id = ? AND account_status = \'pending\' AND email_verified = 0'
                                );
                                $upd->execute([
                                    $form['full_name'],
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
                                    'INSERT INTO users (full_name, student_id, program, email, password_hash, role, account_status, email_verified) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                                );
                                $stmt->execute([
                                    $form['full_name'],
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
                                $sent = send_verification_code($pdo, [
                                    'id'        => $newId,
                                    'email'     => $form['email'],
                                    'full_name' => $form['full_name'],
                                ]);
                                $_SESSION['pending_verify_user'] = $newId;
                                $_SESSION['verify_next'] = $next;
                                $_SESSION['verify_flash'] = $sent ? 'sent' : 'failed';
                                header('Location: ' . url('verify.php'));
                                exit;
                            }

                            session_regenerate_id(true);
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
                $stmt = $pdo->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
                $stmt->execute([$form['email']]);
                $found = $stmt->fetch();

                if (!$found || !verify_user_password($pdo, $found, $password)) {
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
                        $cooldownPassed = (time() - (int) ($found['verify_sent_at'] ?? 0)) >= VERIFY_RESEND_COOLDOWN;
                        if (empty($found['verify_code_hash']) || (($expired || $locked) && $cooldownPassed)) {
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
                    $_SESSION['user_id'] = (int) $found['id'];
                    $_SESSION['user_role'] = $found['role'];
                    log_audit((int) $found['id'], 'USER_LOGIN', 'user', (int) $found['id'], 'Signed in via student/faculty portal');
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
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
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
    <section class="auth-card">
        <a class="auth-brand" href="<?= e(url('index.php')) ?>">
            <img class="seal" src="<?= e(url('assets/images/scholarlocal-logo.png')) ?>" alt="ScholarLocal logo" width="48" height="48">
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
                        ? 'Sign in to view full PDFs and track download requests.'
                        : 'Register using your PUP institutional credentials.') ?>
            </p>
        </div>

        <?php if ($user): ?>
            <div class="signed-in-card">
                <div>
                    <strong><?= e($user['full_name']) ?></strong>
                    <span><?= e($user['student_id']) ?> &middot; <?= e($user['program']) ?> (<?= e(ucfirst($user['role'])) ?>)</span>
                    <small><?= e($user['email']) ?></small>
                </div>
                <a class="auth-submit" href="<?= e(url('account.php')) ?>">My Account &amp; Download Requests</a>
                <?php if (is_admin($user)): ?>
                    <a class="auth-submit" href="<?= e(url('admin/index.php')) ?>">Open Admin Dashboard</a>
                <?php endif; ?>
                <a class="outline-button" style="justify-content:center;" href="<?= e(url('logout.php?token=' . urlencode(csrf_token()))) ?>">Sign out</a>
            </div>
        <?php else: ?>
            <form method="post" action="<?= e(url('login.php?mode=' . $mode . ($next !== 'index.php' ? '&next=' . urlencode($next) : ''))) ?>">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="<?= e($mode) ?>">
                <input type="hidden" name="next" value="<?= e($next) ?>">

                <?php if ($mode === 'register'): ?>
                    <label>
                        <span>Full name</span>
                        <div class="field">
                            <input name="full_name" maxlength="120" autocomplete="name" value="<?= e($form['full_name']) ?>" placeholder="Juan M. Dela Cruz" required>
                        </div>
                    </label>
                    <label>
                        <span>Student / Faculty ID</span>
                        <div class="field">
                            <input name="student_id" maxlength="40" value="<?= e($form['student_id']) ?>" placeholder="2024-00000-MN-0" required>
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
                        <input name="email" type="email" maxlength="160" autocomplete="email" value="<?= e($form['email']) ?>" placeholder="name@iskolarngbayan.pup.edu.ph" required>
                    </div>
                </label>

                <label>
                    <span>Password</span>
                    <div class="field">
                        <input name="password" type="password" minlength="8" autocomplete="<?= $mode === 'login' ? 'current-password' : 'new-password' ?>" placeholder="At least 8 characters" required>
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
                </label>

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
                    <p class="form-message <?= e($messageType) ?>" role="alert" aria-live="polite"><?= e($message) ?></p>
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
                <a href="<?= e(url('admin/login.php')) ?>">Repository staff portal</a>
            </div>
        <?php endif; ?>

        <p class="security-note">Student sessions and repository staff access are kept separate.</p>
    </section>
</main>

<script>
document.querySelectorAll('.toggle-password').forEach(function (btn) {
    btn.addEventListener('click', function () {
        var input = btn.parentElement.querySelector('input');
        var show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        btn.setAttribute('aria-pressed', show ? 'true' : 'false');
        btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        btn.querySelector('.icon-eye').style.display = show ? 'none' : '';
        btn.querySelector('.icon-eye-off').style.display = show ? '' : 'none';
    });
});
</script>
</body>
</html>