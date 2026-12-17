<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/rate_limit.php';

scholarlocal_send_no_cache_headers();

$user = current_user();
if ($user && is_admin($user)) {
    header('Location: ' . url('admin/index.php'));
    exit;
}

$pdo = get_db();
$message = '';
$messageType = 'error';
$submittedEmail = '';

if (isset($_GET['notice']) && $_GET['notice'] === 'password_reset') {
    $message = 'Your password has been reset. You can now sign in with your new password.';
    $messageType = 'success';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    enforce_rate_limit('admin_login', 15, 300, null, false);
    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        $message = 'Session expired. Please refresh and try again.';
    } else {
        $submittedEmail = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');

        if ($submittedEmail !== '') {
            enforce_rate_limit('admin_login_email', 10, 300, null, false, $submittedEmail);
        }

        $stmt = $pdo->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
        $stmt->execute([$submittedEmail]);
        $found = $stmt->fetch();

        if (!$found) {
            dummy_password_verify($password);
            $message = 'Invalid Librarian or Super Admin credentials.';
        } elseif (!verify_user_password($pdo, $found, $password)) {
            log_audit((int) $found['id'], 'ADMIN_LOGIN_FAILED', 'user', (int) $found['id'], 'Incorrect password on Librarian/Admin portal');
            $message = 'Invalid Librarian or Super Admin credentials.';
        } elseif (!in_array($found['role'], ['admin', 'super_admin'], true)) {
            log_audit((int) $found['id'], 'ADMIN_LOGIN_DENIED', 'user', (int) $found['id'], 'Non-admin role attempted Librarian/Admin portal login');
            $message = 'Invalid Librarian or Super Admin credentials.';
        } elseif ($found['account_status'] !== 'active') {
            $message = 'This account is ' . (string) $found['account_status'] . '.';
        } else {
            session_regenerate_id(true);
            rotate_csrf_token();
            $_SESSION['user_id'] = (int) $found['id'];
            $_SESSION['user_role'] = $found['role'];
            log_audit((int) $found['id'], 'ADMIN_LOGIN', 'user', (int) $found['id'], 'Signed in via Librarian & Admin portal');
            header('Location: ' . url('admin/index.php'));
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="description" content="Librarian and Super Administrator sign-in portal for ScholarLocal PUP ITECH repository.">
    <meta name="theme-color" content="#800000">
    <title>Librarian &amp; Admin Portal · <?= e(APP_NAME) ?></title>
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
            <img class="seal" src="<?= e(url('assets/images/scholarlocal-logo.png')) ?>" alt="" width="40" height="40">
            <span>
                <strong>ScholarLocal</strong>
                <small>Librarian &amp; Admin Portal</small>
            </span>
        </a>

        <div class="auth-heading">
            <p class="eyebrow maroon">ROLE-BASED ACCESS CONTROL</p>
            <h1>Librarian &amp; Admin sign in</h1>
            <p>Authorized PUP ITECH Librarians and Super Administrators only.</p>
        </div>

        <form method="post" action="<?= e(url('admin/login.php')) ?>">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <label>
                <span>Institutional email</span>
                <div class="field">
                    <input name="email" type="email" autocomplete="email" value="<?= e($submittedEmail) ?>" placeholder="repo.admin@pup.edu.ph" required>
                </div>
            </label>
            <div class="auth-field-group">
                <div class="label-row">
                    <label for="adminPasswordInput">Password</label>
                    <a class="inline-forgot-link" href="<?= e(url('forgot-password.php')) ?>">Forgot password?</a>
                </div>
                <div class="field">
                    <input id="adminPasswordInput" name="password" type="password" maxlength="72" autocomplete="current-password" placeholder="Enter password" required>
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

            <?php if ($message !== ''): ?>
                <p class="form-message <?= e($messageType) ?>" role="<?= $messageType === 'error' ? 'alert' : 'status' ?>"><?= e($message) ?></p>
            <?php endif; ?>

            <button class="auth-submit" type="submit">Sign in to Admin Dashboard</button>
        </form>

        <div class="auth-links">
            <a href="<?= e(url('login.php')) ?>">Student &amp; Faculty login</a>
            <span>&middot;</span>
            <a href="<?= e(url('index.php')) ?>">Return to repository</a>
        </div>
    </section>
</main>
<script src="<?= e(url('assets/js/app.js?v=' . APP_VERSION)) ?>" defer></script>
</body>
</html>