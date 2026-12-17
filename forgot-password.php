<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/rate_limit.php';
require_once __DIR__ . '/includes/verification.php';

scholarlocal_send_no_cache_headers();

$pdo = get_db();
$step = 'request';
$message = '';
$messageType = 'error';
$hasOtpError = false;
$submittedEmail = '';

$resetUserId = (int) ($_SESSION['pw_reset_user_id'] ?? 0);
$resetDeliveryMasked = (string) ($_SESSION['pw_reset_masked'] ?? '');
$resetAccount = null;

if ($resetUserId > 0) {
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$resetUserId]);
    $resetAccount = $stmt->fetch() ?: null;
    if ($resetAccount && (string) ($resetAccount['account_status'] ?? '') !== 'suspended') {
        $step = 'verify';
        if ($resetDeliveryMasked === '') {
            $resetDeliveryMasked = mask_email(get_otp_delivery_email($resetAccount));
        }
    } else {
        unset($_SESSION['pw_reset_user_id'], $_SESSION['pw_reset_masked']);
        $resetUserId = 0;
        $resetAccount = null;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    enforce_rate_limit('auth_forgot_password', 15, 300, null, false);

    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        $message = 'Session expired. Please refresh and try again.';
    } else {
        $action = (string) ($_POST['action'] ?? 'request_otp');

        if ($action === 'cancel') {
            unset($_SESSION['pw_reset_user_id'], $_SESSION['pw_reset_masked']);
            header('Location: ' . url('forgot-password.php'));
            exit;
        }

        if ($action === 'request_otp') {
            $submittedEmail = strtolower(trim((string) ($_POST['email'] ?? '')));

            if ($submittedEmail === '' || !filter_var($submittedEmail, FILTER_VALIDATE_EMAIL)) {
                $message = 'Enter your PUP institutional email address.';
            } elseif (!is_mailer_configured()) {
                $message = 'Email delivery is not configured on the server yet. Please contact the repository administrator.';
            } else {
                enforce_rate_limit('auth_forgot_email', 8, 300, null, false, $submittedEmail);

                // Lookup strictly by institutional email (primary login email)
                $stmt = $pdo->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
                $stmt->execute([$submittedEmail]);
                $found = $stmt->fetch();

                if (!$found) {
                    $message = 'No active account was found for that institutional email address.';
                } elseif ((string) ($found['account_status'] ?? '') === 'suspended') {
                    $message = 'This account is suspended. Please contact the repository administrator.';
                } elseif ((string) ($found['account_status'] ?? '') === 'pending' && (int) ($found['email_verified'] ?? 0) === 0) {
                    $message = 'This account has not completed email verification yet. Please sign in to verify your institutional email first.';
                } else {
                    $wait = VERIFY_RESEND_COOLDOWN - (time() - (int) ($found['verify_sent_at'] ?? 0));
                    $deliveryEmail = get_otp_delivery_email($found);
                    $masked = mask_email($deliveryEmail);

                    if ($wait > 0) {
                        // Only resume the verify step if THIS session already initiated the reset for this account
                        if ($resetUserId === (int) $found['id'] && (string) ($found['otp_purpose'] ?? '') === 'password_reset') {
                            $resetAccount = $found;
                            $resetDeliveryMasked = $masked;
                            $step = 'verify';
                            $message = "A reset code was recently sent to {$masked}. Please check your inbox or wait {$wait}s to resend.";
                            $messageType = 'success';
                        } else {
                            $message = "A verification code was recently sent for this account. Please wait {$wait} seconds before requesting a new code.";
                        }
                    } else {
                        $sent = issue_user_otp($pdo, $found, 'password_reset', $deliveryEmail);
                        if ($sent) {
                            log_audit((int) $found['id'], 'PASSWORD_RESET_OTP_SENT', 'user', (int) $found['id'], "Sent password reset OTP to {$masked}");
                            $_SESSION['pw_reset_user_id'] = (int) $found['id'];
                            $_SESSION['pw_reset_masked'] = $masked;
                            $stmt->execute([$submittedEmail]);
                            $resetAccount = $stmt->fetch() ?: $found;
                            $resetDeliveryMasked = $masked;
                            $step = 'verify';
                            $message = "We sent a 6-digit password reset code to {$masked}.";
                            $messageType = 'success';
                        } else {
                            $message = 'Could not send the reset code right now. Please try again shortly.';
                        }
                    }
                }
            }
        } elseif ($action === 'resend_otp' && $resetAccount) {
            $wait = VERIFY_RESEND_COOLDOWN - (time() - (int) ($resetAccount['verify_sent_at'] ?? 0));
            if ($wait > 0) {
                $message = "Please wait {$wait} seconds before requesting a new code.";
            } elseif (!is_mailer_configured()) {
                $message = 'Email delivery is not configured on the server yet.';
            } else {
                $deliveryEmail = get_otp_delivery_email($resetAccount);
                $masked = mask_email($deliveryEmail);
                if (issue_user_otp($pdo, $resetAccount, 'password_reset', $deliveryEmail)) {
                    $message = "A new 6-digit reset code was sent to {$masked}.";
                    $messageType = 'success';
                    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
                    $stmt->execute([(int) $resetAccount['id']]);
                    $resetAccount = $stmt->fetch() ?: $resetAccount;
                } else {
                    $message = 'We could not send the email. Please try again in a moment.';
                }
            }
        } elseif ($action === 'reset_password' && $resetAccount) {
            $code = preg_replace('/\D/', '', (string) ($_POST['code'] ?? '')) ?? '';
            $newPassword = (string) ($_POST['new_password'] ?? '');
            $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

            if (strlen($code) !== 6) {
                $message = 'Enter the 6-digit verification code sent to your email.';
                $hasOtpError = true;
            } elseif (strlen($newPassword) < 8 || trim($newPassword) === '') {
                $message = 'Your new password must be at least 8 non-space characters long.';
            } elseif (strlen($newPassword) > 72) {
                $message = 'Your new password must be 72 characters or fewer.';
            } elseif ($newPassword !== $confirmPassword) {
                $message = 'New password and confirmation do not match.';
            } else {
                enforce_rate_limit('auth_forgot_verify', 12, 300, null, false, 'u' . (int) $resetAccount['id']);
                $result = verify_user_otp($pdo, (int) $resetAccount['id'], $code, 'password_reset');
                if ($result === 'ok') {
                    $newHash = password_hash($newPassword, PASSWORD_BCRYPT);
                    $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                        ->execute([$newHash, (int) $resetAccount['id']]);
                    log_audit((int) $resetAccount['id'], 'PASSWORD_RESET', 'user', (int) $resetAccount['id'], 'Reset password via 6-digit OTP');

                    $isStaffRole = in_array((string) $resetAccount['role'], ['admin', 'super_admin'], true);
                    unset($_SESSION['pw_reset_user_id'], $_SESSION['pw_reset_masked']);

                    header('Location: ' . url($isStaffRole ? 'admin/login.php?notice=password_reset' : 'login.php?notice=password_reset'));
                    exit;
                }

                $hasOtpError = true;
                $message = match ($result) {
                    'locked'    => 'Too many incorrect attempts. Press “Resend code” to get a new one.',
                    'expired'   => 'This code has expired. Press “Resend code” to get a new one.',
                    'suspended' => 'This account has been suspended. Contact the repository administrator.',
                    default     => 'Incorrect verification code. Please check your email and try again.',
                };

                $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
                $stmt->execute([(int) $resetAccount['id']]);
                $resetAccount = $stmt->fetch() ?: $resetAccount;
            }
        }
    }
}

$expiresIn = $resetAccount ? max(0, (int) ($resetAccount['verify_expires_at'] ?? 0) - time()) : 0;
$resendIn = $resetAccount ? max(0, VERIFY_RESEND_COOLDOWN - (time() - (int) ($resetAccount['verify_sent_at'] ?? 0))) : 0;
$triesLeft = $resetAccount ? max(0, VERIFY_MAX_ATTEMPTS - (int) ($resetAccount['verify_attempts'] ?? 0)) : VERIFY_MAX_ATTEMPTS;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="description" content="Reset your ScholarLocal account password securely using a 6-digit OTP verification code.">
    <meta name="theme-color" content="#800000">
    <title>Forgot Password · <?= e(APP_NAME) ?></title>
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
                <small>Account Recovery</small>
            </span>
        </a>

        <?php if ($step === 'request'): ?>
            <div class="auth-heading">
                <p class="eyebrow maroon">OTP PASSWORD RECOVERY</p>
                <h1>Forgot your password?</h1>
                <p>Enter your PUP institutional email. We will send a 6-digit verification code to your verified recovery email (or your institutional inbox if none is linked).</p>
            </div>

            <form method="post" action="<?= e(url('forgot-password.php')) ?>">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="request_otp">

                <label>
                    <span>Institutional email</span>
                    <div class="field">
                        <input name="email" type="email" maxlength="160" autocomplete="email" value="<?= e($submittedEmail) ?>" placeholder="name@iskolarngbayan.pup.edu.ph" required>
                    </div>
                </label>

                <?php if ($message !== ''): ?>
                    <p class="form-message <?= e($messageType) ?>" role="<?= $messageType === 'error' ? 'alert' : 'status' ?>"><?= e($message) ?></p>
                <?php endif; ?>

                <button class="auth-submit" type="submit">Send 6-digit recovery code</button>
            </form>

            <div class="auth-links">
                <a href="<?= e(url('login.php')) ?>">Back to sign in</a>
                <span>&middot;</span>
                <a href="<?= e(url('admin/login.php')) ?>">Librarian &amp; Admin portal</a>
            </div>
        <?php else: ?>
            <div class="auth-heading">
                <p class="eyebrow maroon">VERIFY &amp; SET NEW PASSWORD</p>
                <h1>Enter recovery code</h1>
                <p>Enter the 6-digit OTP sent to <strong><?= e($resetDeliveryMasked) ?></strong> and choose a new password.</p>
            </div>

            <form method="post" action="<?= e(url('forgot-password.php')) ?>" id="verify-form" data-otp-form="1">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="reset_password">
                <input type="hidden" name="code" id="code">

                <span class="otp-label" id="otp-label">6-digit recovery code</span>
                <div class="otp<?= $hasOtpError ? ' error' : '' ?>" id="otp" role="group" aria-labelledby="otp-label">
                    <?php for ($i = 1; $i <= 6; $i++): ?>
                        <input inputmode="numeric" <?= $i === 1 ? 'maxlength="6" autocomplete="one-time-code" autofocus' : 'maxlength="1"' ?> aria-label="Digit <?= $i ?>">
                    <?php endfor; ?>
                </div>

                <div class="otp-meta">
                    <span id="expiry" data-seconds="<?= $expiresIn ?>"></span>
                    <span><?= $triesLeft ?> attempt<?= $triesLeft === 1 ? '' : 's' ?> left</span>
                </div>

                <div class="auth-field-group">
                    <label for="resetNewPassword">New password</label>
                    <div class="field">
                        <input id="resetNewPassword" name="new_password" type="password" minlength="8" maxlength="72" autocomplete="new-password" placeholder="At least 8 characters" required>
                        <button type="button" class="toggle-password" aria-label="Show password" aria-pressed="false">
                            <svg class="icon-eye" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                            <svg class="icon-eye-off" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:none"><path d="M17.94 17.94A10.9 10.9 0 0 1 12 19c-6.5 0-10-7-10-7a18.5 18.5 0 0 1 5.06-5.94"/><path d="M9.9 4.24A10.9 10.9 0 0 1 12 5c6.5 0 10 7 10 7a18.5 18.5 0 0 1-2.16 3.19"/><path d="M1 1l22 22"/></svg>
                        </button>
                    </div>
                </div>

                <div class="auth-field-group">
                    <label for="resetConfirmPassword">Confirm new password</label>
                    <div class="field">
                        <input id="resetConfirmPassword" name="confirm_password" type="password" minlength="8" maxlength="72" autocomplete="new-password" placeholder="Re-enter new password" required>
                        <button type="button" class="toggle-password" aria-label="Show password" aria-pressed="false">
                            <svg class="icon-eye" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                            <svg class="icon-eye-off" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" style="display:none"><path d="M17.94 17.94A10.9 10.9 0 0 1 12 19c-6.5 0-10-7-10-7a18.5 18.5 0 0 1 5.06-5.94"/><path d="M9.9 4.24A10.9 10.9 0 0 1 12 5c6.5 0 10 7 10 7a18.5 18.5 0 0 1-2.16 3.19"/><path d="M1 1l22 22"/></svg>
                        </button>
                    </div>
                </div>

                <?php if ($message !== ''): ?>
                    <p class="form-message <?= e($messageType) ?>" role="<?= $messageType === 'error' ? 'alert' : 'status' ?>"><?= e($message) ?></p>
                <?php endif; ?>

                <button class="auth-submit" id="verify-btn" type="submit">Reset password</button>
            </form>

            <div class="auth-links">
                <form method="post" action="<?= e(url('forgot-password.php')) ?>" style="display:inline;">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="resend_otp">
                    <button type="submit" id="resend" data-seconds="<?= $resendIn ?>">Resend code</button>
                </form>
                <span>&middot;</span>
                <form method="post" action="<?= e(url('forgot-password.php')) ?>" style="display:inline;">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="cancel">
                    <button type="submit">Use a different email</button>
                </form>
            </div>
        <?php endif; ?>

        <p class="security-note">Protected by 6-digit OTP verification and ISO/IEC 25010 security controls.</p>
    </section>
</main>
<script src="<?= e(url('assets/js/app.js?v=' . APP_VERSION)) ?>" defer></script>
</body>
</html>