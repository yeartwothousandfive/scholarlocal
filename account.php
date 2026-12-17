<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/rate_limit.php';
require_once __DIR__ . '/includes/verification.php';

scholarlocal_send_no_cache_headers();

$user = require_login('login.php?next=account.php');
$pdo = get_db();

$settingsMessage = '';
$settingsMessageType = 'error';
$activeTab = (string) ($_GET['tab'] ?? 'settings');
if (!in_array($activeTab, ['settings', 'requests'], true)) {
    $activeTab = 'settings';
}

if (isset($_GET['profile_req'])) {
    $prMap = [
        'submitted' => ['Your profile correction request has been submitted for Super Admin review.', 'success'],
        'exists'    => ['You already have a pending profile correction request awaiting Super Admin review.', 'error'],
        'unchanged' => ['No changes were detected compared to your current profile details.', 'error'],
        'id_taken'  => ['That Student/Employee ID is already assigned to another account.', 'error'],
        'invalid'   => ['Please complete all required profile fields and provide a reason (at least 8 characters).', 'error'],
    ];
    if (isset($prMap[(string) $_GET['profile_req']])) {
        [$settingsMessage, $settingsMessageType] = $prMap[(string) $_GET['profile_req']];
    }
}

// Fetch full user row for OTP metadata & password verification
$uStmt = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
$uStmt->execute([(int) $user['id']]);
$fullUser = $uStmt->fetch() ?: $user;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    enforce_rate_limit('account_settings', 20, 300, $user, false);
    $activeTab = 'settings';

    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        $settingsMessage = 'Your session expired. Please refresh and try again.';
    } else {
        $action = (string) ($_POST['action'] ?? '');

        if ($action === 'send_secondary_otp') {
            $newSecondary = strtolower(trim((string) ($_POST['secondary_email'] ?? '')));
            $currentPassword = (string) ($_POST['current_password'] ?? '');

            if (!verify_user_password($pdo, $fullUser, $currentPassword)) {
                $settingsMessage = 'Please enter your current password to add or update your secondary recovery email.';
            } elseif ($newSecondary === '' || !filter_var($newSecondary, FILTER_VALIDATE_EMAIL) || strlen($newSecondary) > 160) {
                $settingsMessage = 'Enter a valid secondary email address (e.g., Gmail, Outlook, Yahoo).';
            } elseif ($newSecondary === strtolower((string) $fullUser['email'])) {
                $settingsMessage = 'Your secondary email must be different from your primary PUP institutional email.';
            } elseif (!is_mailer_configured()) {
                $settingsMessage = 'Email delivery is not configured on the server yet. Please contact the repository administrator.';
            } else {
                // Ensure the secondary email is not already another user's primary or secondary email
                $dupStmt = $pdo->prepare('SELECT id FROM users WHERE (email = ? OR secondary_email = ?) AND id != ? LIMIT 1');
                $dupStmt->execute([$newSecondary, $newSecondary, (int) $user['id']]);
                if ($dupStmt->fetch()) {
                    $settingsMessage = 'That email address is already linked to another ScholarLocal account.';
                } else {
                    $wait = VERIFY_RESEND_COOLDOWN - (time() - (int) ($fullUser['verify_sent_at'] ?? 0));
                    if ($wait > 0) {
                        $settingsMessage = "Please wait {$wait} seconds before requesting another verification code.";
                    } else {
                        $sent = issue_user_otp($pdo, $fullUser, 'secondary_email', $newSecondary);
                        if ($sent) {
                            $pdo->prepare('UPDATE users SET pending_secondary_email = ? WHERE id = ?')
                                ->execute([$newSecondary, (int) $user['id']]);
                            log_audit((int) $user['id'], 'SECONDARY_EMAIL_OTP_SENT', 'user', (int) $user['id'], 'Requested OTP for secondary email ' . mask_email($newSecondary));
                            $settingsMessage = 'A 6-digit verification code was sent to ' . mask_email($newSecondary) . '. Enter it below to save your recovery email.';
                            $settingsMessageType = 'success';
                        } else {
                            $settingsMessage = 'We could not send the verification code to that address. Please check the email and try again.';
                        }
                    }
                }
            }
        } elseif ($action === 'confirm_secondary_otp') {
            $code = preg_replace('/\D/', '', (string) ($_POST['otp_code'] ?? '')) ?? '';
            $pendingSec = strtolower(trim((string) ($fullUser['pending_secondary_email'] ?? '')));

            if ($pendingSec === '') {
                $settingsMessage = 'No pending secondary email change found. Request a new code first.';
            } elseif (strlen($code) !== 6) {
                $settingsMessage = 'Enter the 6-digit verification code sent to ' . mask_email($pendingSec) . '.';
            } else {
                $dupStmt = $pdo->prepare('SELECT id FROM users WHERE (email = ? OR secondary_email = ?) AND id != ? LIMIT 1');
                $dupStmt->execute([$pendingSec, $pendingSec, (int) $user['id']]);
                if ($dupStmt->fetch()) {
                    $settingsMessage = 'That email address is already linked to another ScholarLocal account.';
                } else {
                    $res = verify_user_otp($pdo, (int) $user['id'], $code, 'secondary_email');
                    if ($res === 'ok') {
                        $pdo->prepare('UPDATE users SET secondary_email = ?, secondary_email_verified = 1, pending_secondary_email = NULL WHERE id = ?')
                            ->execute([$pendingSec, (int) $user['id']]);
                        log_audit((int) $user['id'], 'SECONDARY_EMAIL_UPDATED', 'user', (int) $user['id'], 'Linked verified recovery email ' . mask_email($pendingSec));
                        $settingsMessage = 'Secondary recovery email verified and saved. It will be used for OTP codes and password recovery only (never sign-in).';
                        $settingsMessageType = 'success';
                    } else {
                        $settingsMessage = match ($res) {
                            'locked'  => 'Too many incorrect attempts. Request a new verification code.',
                            'expired' => 'That verification code has expired. Please request a new one.',
                            default   => 'Incorrect verification code. Please check your inbox and try again.',
                        };
                    }
                }
            }
        } elseif ($action === 'send_remove_secondary_otp') {
            if (empty($fullUser['secondary_email'])) {
                $settingsMessage = 'No secondary email is currently linked.';
            } elseif (!is_mailer_configured()) {
                $settingsMessage = 'Email delivery is not configured on the server yet.';
            } else {
                // Always deliver removal OTP to the primary institutional email to prevent self-lockout
                $delivery = strtolower(trim((string) $fullUser['email']));
                $wait = VERIFY_RESEND_COOLDOWN - (time() - (int) ($fullUser['verify_sent_at'] ?? 0));
                if ($wait > 0) {
                    $settingsMessage = "Please wait {$wait} seconds before requesting another code.";
                } elseif (issue_user_otp($pdo, $fullUser, 'remove_secondary_email', $delivery)) {
                    $settingsMessage = 'A 6-digit confirmation code was sent to your institutional email (' . mask_email($delivery) . '). Enter it below to remove your secondary email.';
                    $settingsMessageType = 'success';
                } else {
                    $settingsMessage = 'Could not send the confirmation code. Please try again shortly.';
                }
            }
        } elseif ($action === 'confirm_remove_secondary_otp') {
            $code = preg_replace('/\D/', '', (string) ($_POST['otp_code'] ?? '')) ?? '';
            if (strlen($code) !== 6) {
                $settingsMessage = 'Enter the 6-digit confirmation code.';
            } else {
                $res = verify_user_otp($pdo, (int) $user['id'], $code, 'remove_secondary_email');
                if ($res === 'ok') {
                    $pdo->prepare('UPDATE users SET secondary_email = NULL, secondary_email_verified = 0, pending_secondary_email = NULL WHERE id = ?')
                        ->execute([(int) $user['id']]);
                    log_audit((int) $user['id'], 'SECONDARY_EMAIL_REMOVED', 'user', (int) $user['id'], 'Removed secondary recovery email');
                    $settingsMessage = 'Secondary recovery email removed. Future OTP codes will be sent to your PUP institutional email.';
                    $settingsMessageType = 'success';
                } else {
                    $settingsMessage = match ($res) {
                        'locked'  => 'Too many incorrect attempts. Request a new code.',
                        'expired' => 'That confirmation code has expired. Request a new one.',
                        default   => 'Incorrect confirmation code.',
                    };
                }
            }
        } elseif ($action === 'send_password_otp') {
            if (!is_mailer_configured()) {
                $settingsMessage = 'Email delivery is not configured on the server yet. Please contact the repository administrator.';
            } else {
                $delivery = get_otp_delivery_email($fullUser);
                $wait = VERIFY_RESEND_COOLDOWN - (time() - (int) ($fullUser['verify_sent_at'] ?? 0));
                if ($wait > 0) {
                    $settingsMessage = "Please wait {$wait} seconds before requesting another security code.";
                } elseif (issue_user_otp($pdo, $fullUser, 'change_password', $delivery)) {
                    log_audit((int) $user['id'], 'PASSWORD_CHANGE_OTP_SENT', 'user', (int) $user['id'], 'Sent password change OTP to ' . mask_email($delivery));
                    $settingsMessage = 'A 6-digit security code was sent to ' . mask_email($delivery) . '. Enter it along with your password fields below.';
                    $settingsMessageType = 'success';
                } else {
                    $settingsMessage = 'Could not send the security code. Please try again in a moment.';
                }
            }
        } elseif ($action === 'change_password') {
            $currentPassword = (string) ($_POST['current_password'] ?? '');
            $newPassword = (string) ($_POST['new_password'] ?? '');
            $confirmPassword = (string) ($_POST['confirm_password'] ?? '');
            $code = preg_replace('/\D/', '', (string) ($_POST['otp_code'] ?? '')) ?? '';

            if (!verify_user_password($pdo, $fullUser, $currentPassword)) {
                $settingsMessage = 'Your current password is incorrect.';
            } elseif (strlen($newPassword) < 8 || trim($newPassword) === '') {
                $settingsMessage = 'Your new password must be at least 8 non-space characters long.';
            } elseif (strlen($newPassword) > 72) {
                $settingsMessage = 'Your new password must be 72 characters or fewer.';
            } elseif ($newPassword !== $confirmPassword) {
                $settingsMessage = 'New password and confirmation do not match.';
            } elseif (strlen($code) !== 6) {
                $settingsMessage = 'Enter the 6-digit OTP code sent to your email before saving your new password.';
            } else {
                $res = verify_user_otp($pdo, (int) $user['id'], $code, 'change_password');
                if ($res === 'ok') {
                    $newHash = password_hash($newPassword, PASSWORD_BCRYPT);
                    $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                        ->execute([$newHash, (int) $user['id']]);
                    session_regenerate_id(true);
                    rotate_csrf_token();
                    log_audit((int) $user['id'], 'PASSWORD_CHANGED', 'user', (int) $user['id'], 'Changed password with 6-digit OTP verification');
                    $settingsMessage = 'Your password has been updated securely.';
                    $settingsMessageType = 'success';
                } else {
                    $settingsMessage = match ($res) {
                        'locked'  => 'Too many incorrect OTP attempts. Request a new security code.',
                        'expired' => 'Your OTP code has expired or was not requested yet. Click “Send 6-digit OTP” first.',
                        default   => 'Incorrect OTP code. Please check your email and try again.',
                    };
                }
            }
        }
    }

    // Reload fresh user state
    $user = current_user(true) ?? $user;
    $uStmt->execute([(int) $user['id']]);
    $fullUser = $uStmt->fetch() ?: $user;
}

$stmt = $pdo->prepare(
    'SELECT dr.*, s.program AS study_program, s.year AS study_year, s.file_status, s.review_status
     FROM download_requests dr
     LEFT JOIN studies s ON s.id = dr.study_id
     WHERE dr.user_id = ?
     ORDER BY dr.id DESC'
);
$stmt->execute([(int) $user['id']]);
$myRequests = $stmt->fetchAll();

$prStmt = $pdo->prepare(
    'SELECT * FROM profile_change_requests WHERE user_id = ? ORDER BY id DESC LIMIT 10'
);
$prStmt->execute([(int) $user['id']]);
$myProfileRequests = $prStmt->fetchAll();
$hasPendingProfileReq = false;
foreach ($myProfileRequests as $prRow) {
    if (($prRow['status'] ?? '') === 'pending') {
        $hasPendingProfileReq = true;
        break;
    }
}

$pendingCount = 0;
$approvedCount = 0;
$deniedCount = 0;
foreach ($myRequests as $r) {
    if ($r['status'] === 'pending') {
        $pendingCount++;
    } elseif ($r['status'] === 'approved') {
        $approvedCount++;
    } elseif ($r['status'] === 'denied') {
        $deniedCount++;
    }
}

$otpPurpose = (string) ($fullUser['otp_purpose'] ?? '');
$otpActive = !empty($fullUser['verify_code_hash']) && time() <= (int) ($fullUser['verify_expires_at'] ?? 0);
$otpDeliveryTarget = mask_email(get_otp_delivery_email($fullUser));
$hasSecondary = !empty($fullUser['secondary_email']) && (int) ($fullUser['secondary_email_verified'] ?? 0) === 1;
$pendingSecondary = (string) ($fullUser['pending_secondary_email'] ?? '');

$pageTitle = 'Account Settings & Requests · ' . APP_NAME;
$activeNav = 'account';
require __DIR__ . '/includes/header.php';
?>
<main class="page-main" id="main-content">
    <section class="page-banner">
        <div class="content-wrap">
            <p class="eyebrow">INSTITUTIONAL ACCOUNT &middot; <?= e(strtoupper(role_label($user['role']))) ?></p>
            <h1><?= e($user['full_name']) ?></h1>
        </div>
    </section>

    <div class="content-wrap account-layout">
        <aside class="account-profile-card">
            <p class="eyebrow maroon">PROFILE DETAILS</p>
            <h2>Account overview</h2>
            <dl class="account-meta-list">
                <div>
                    <dt>ID Number</dt>
                    <dd><?= e($user['student_id']) ?></dd>
                </div>
                <div>
                    <dt>Program / Unit</dt>
                    <dd><?= e(ITECH_PROGRAMS[$user['program']] ?? $user['program']) ?></dd>
                </div>
                <div>
                    <dt>Institutional Email (Sign-in)</dt>
                    <dd><?= e($user['email']) ?></dd>
                </div>
                <div>
                    <dt>Secondary Recovery Email</dt>
                    <dd>
                        <?php if ($hasSecondary): ?>
                            <?= e((string) $fullUser['secondary_email']) ?>
                            <span class="status approved" style="margin-left:6px;">verified</span>
                        <?php else: ?>
                            <span style="color:var(--ink-500);font-weight:400;">Not configured</span>
                        <?php endif; ?>
                    </dd>
                </div>
                <div>
                    <dt>Role</dt>
                    <dd><?= e(role_label($user['role'])) ?></dd>
                </div>
            </dl>
            <div class="account-actions">
                <?php if (is_admin($user)): ?>
                    <a class="auth-submit" href="<?= e(url('admin/index.php')) ?>">Open Admin Dashboard</a>
                <?php endif; ?>
                <form method="post" action="<?= e(url('logout.php')) ?>">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <button class="outline-button" type="submit" style="width:100%;justify-content:center;">Sign out</button>
                </form>
            </div>
        </aside>

        <div class="account-main-column">
            <nav class="account-tabs" aria-label="Account sections">
                <a class="account-tab <?= $activeTab === 'settings' ? 'active' : '' ?>" href="<?= e(url('account.php?tab=settings')) ?>"<?= $activeTab === 'settings' ? ' aria-current="page"' : '' ?>>Account Settings &amp; Security</a>
                <a class="account-tab <?= $activeTab === 'requests' ? 'active' : '' ?>" href="<?= e(url('account.php?tab=requests')) ?>"<?= $activeTab === 'requests' ? ' aria-current="page"' : '' ?>>Download Requests (<?= count($myRequests) ?>)</a>
            </nav>

            <?php if ($settingsMessage !== ''): ?>
                <div class="admin-notice <?= $settingsMessageType === 'success' ? 'success' : 'error' ?>" role="<?= $settingsMessageType === 'success' ? 'status' : 'alert' ?>" style="margin-top:0;margin-bottom:18px;">
                    <?= e($settingsMessage) ?>
                </div>
            <?php endif; ?>

            <?php if ($activeTab === 'settings'): ?>
                <!-- Request Profile / Name Correction Card -->
                <section class="account-requests-panel" style="margin-bottom:22px;">
                    <div class="panel-heading">
                        <div>
                            <p class="eyebrow maroon">PROFILE CORRECTION</p>
                            <h2>Request name or profile details update</h2>
                        </div>
                        <?php if ($hasPendingProfileReq): ?>
                            <span class="status pending">Request pending</span>
                        <?php endif; ?>
                    </div>
                    <p class="settings-help-copy">
                        Need to correct a misspelled name, Student/Employee ID, or Diploma Program? Submit a request below and the <strong>Super Administrator</strong> will review and update your official profile record.
                    </p>

                    <form class="admin-form-grid" method="post" action="<?= e(url('api/profile-change-request.php')) ?>">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="create">
                        <label>
                            First Name
                            <input name="requested_first_name" type="text" maxlength="60" required value="<?= e((string) ($fullUser['first_name'] ?? '')) ?>" placeholder="First name">
                        </label>
                        <label>
                            Middle Name (optional)
                            <input name="requested_middle_name" type="text" maxlength="60" value="<?= e((string) ($fullUser['middle_name'] ?? '')) ?>" placeholder="Middle name">
                        </label>
                        <label>
                            Last Name
                            <input name="requested_last_name" type="text" maxlength="60" required value="<?= e((string) ($fullUser['last_name'] ?? '')) ?>" placeholder="Last name">
                        </label>
                        <label>
                            Student / Employee ID
                            <input name="requested_student_id" type="text" maxlength="40" required value="<?= e((string) ($fullUser['student_id'] ?? '')) ?>" placeholder="2024-00000-MN-0">
                        </label>
                        <label class="full">
                            Diploma Program / Unit
                            <select name="requested_program" required>
                                <?php if (($fullUser['program'] ?? '') === 'STAFF' || is_admin($fullUser)): ?>
                                    <option value="STAFF" <?= (($fullUser['program'] ?? '') === 'STAFF') ? 'selected' : '' ?>>Library / Repository Office</option>
                                <?php endif; ?>
                                <?php foreach (ITECH_PROGRAMS as $code => $label): ?>
                                    <option value="<?= e($code) ?>" <?= (($fullUser['program'] ?? '') === $code) ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label class="full">
                            Reason for Correction (required)
                            <textarea name="reason" minlength="8" maxlength="500" required placeholder="e.g., Typo in last name during registration; official PUP registration card shows..."></textarea>
                        </label>
                        <div class="full">
                            <button class="save-settings" type="submit" <?= $hasPendingProfileReq ? 'disabled' : '' ?> data-loading-label="Submitting request...">
                                <?= $hasPendingProfileReq ? 'Correction Request Pending Review' : 'Submit Profile Correction Request' ?>
                            </button>
                        </div>
                    </form>

                    <?php if (!empty($myProfileRequests)): ?>
                        <div style="margin-top:20px;">
                            <h3 class="subpanel-title">My profile correction requests</h3>
                            <div class="admin-table-wrap" tabindex="0" role="region" aria-label="Profile correction requests">
                                <table>
                                    <thead>
                                        <tr>
                                            <th>Requested Details</th>
                                            <th>Reason &amp; Note</th>
                                            <th>Submitted</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($myProfileRequests as $pr): ?>
                                            <tr>
                                                <td>
                                                    <strong><?= e(format_full_name((string) $pr['requested_first_name'], (string) $pr['requested_middle_name'], (string) $pr['requested_last_name'])) ?></strong>
                                                    <small><?= e((string) $pr['requested_student_id']) ?> &middot; <?= e((string) $pr['requested_program']) ?></small>
                                                </td>
                                                <td>
                                                    <?= e((string) $pr['reason']) ?>
                                                    <?php if (!empty($pr['review_note'])): ?>
                                                        <small>Super Admin note: <?= e((string) $pr['review_note']) ?></small>
                                                    <?php endif; ?>
                                                </td>
                                                <td><?= e(date('M j, Y', strtotime((string) $pr['created_at']))) ?></td>
                                                <td><span class="status <?= e((string) $pr['status']) ?>"><?= e((string) $pr['status']) ?></span></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    <?php endif; ?>
                </section>

                <!-- Secondary Recovery Email Card -->
                <section class="account-requests-panel" style="margin-bottom:22px;">
                    <div class="panel-heading">
                        <div>
                            <p class="eyebrow maroon">RECOVERY &amp; OTP CODES</p>
                            <h2>Secondary recovery email</h2>
                        </div>
                    </div>
                    <p class="settings-help-copy">
                        Link any personal email (such as Gmail, Outlook, or Yahoo) to receive <strong>OTP verification codes and password recovery links</strong>.
                        Your secondary email <strong>cannot be used to sign in</strong> — your PUP institutional email (<code><?= e($user['email']) ?></code>) always remains your sign-in address.
                    </p>

                    <form class="settings-form-stack" method="post" action="<?= e(url('account.php?tab=settings')) ?>">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="send_secondary_otp">
                        <label for="secondaryCurrentPassword">
                            <span>Current password (required for security)</span>
                            <input id="secondaryCurrentPassword" name="current_password" type="password" maxlength="72" autocomplete="current-password" placeholder="Enter your current password" required>
                        </label>
                        <div class="settings-field-group">
                            <label for="secondaryEmailInput"><?= $hasSecondary ? 'New secondary email address' : 'Secondary email address' ?></label>
                            <div class="inline-action-row">
                                <input id="secondaryEmailInput" name="secondary_email" type="email" maxlength="160" value="<?= e($pendingSecondary ?: ($hasSecondary ? (string) $fullUser['secondary_email'] : '')) ?>" placeholder="yourname@gmail.com" required>
                                <button class="save-settings" type="submit">Send 6-digit OTP</button>
                            </div>
                        </div>
                    </form>

                    <?php if ($pendingSecondary !== '' && $otpActive && $otpPurpose === 'secondary_email'): ?>
                        <form class="otp-confirm-box" method="post" action="<?= e(url('account.php?tab=settings')) ?>">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="action" value="confirm_secondary_otp">
                            <p><strong>Verify <?= e(mask_email($pendingSecondary)) ?></strong> &mdash; enter the 6-digit code we sent to confirm this recovery email.</p>
                            <div class="inline-action-row">
                                <input name="otp_code" type="text" inputmode="numeric" pattern="\d{6}" maxlength="6" placeholder="000000" required aria-label="6-digit OTP code">
                                <button class="save-settings" type="submit">Verify &amp; Save Email</button>
                            </div>
                        </form>
                    <?php endif; ?>

                    <?php if ($hasSecondary): ?>
                        <div class="secondary-remove-block">
                            <form method="post" action="<?= e(url('account.php?tab=settings')) ?>">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="action" value="send_remove_secondary_otp">
                                <button class="outline-button" type="submit">Remove secondary email (requires OTP)</button>
                            </form>
                            <?php if ($otpActive && $otpPurpose === 'remove_secondary_email'): ?>
                                <form class="otp-confirm-box" method="post" action="<?= e(url('account.php?tab=settings')) ?>" style="margin-top:12px;">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="confirm_remove_secondary_otp">
                                    <p>Enter the 6-digit code sent to your institutional email (<strong><?= e(mask_email((string) $fullUser['email'])) ?></strong>) to confirm removal:</p>
                                    <div class="inline-action-row">
                                        <input name="otp_code" type="text" inputmode="numeric" pattern="\d{6}" maxlength="6" placeholder="000000" aria-label="6-digit removal confirmation code" required>
                                        <button class="deny-action-btn" type="submit">Confirm Removal</button>
                                    </div>
                                </form>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </section>

                <!-- Change Password Card (OTP Required) -->
                <section class="account-requests-panel">
                    <div class="panel-heading">
                        <div>
                            <p class="eyebrow maroon">ACCOUNT SECURITY</p>
                            <h2>Change password</h2>
                        </div>
                        <form method="post" action="<?= e(url('account.php?tab=settings')) ?>">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="action" value="send_password_otp">
                            <button class="outline-button" type="submit">Send 6-digit OTP</button>
                        </form>
                    </div>
                    <p class="settings-help-copy">
                        Password changes require a 6-digit OTP code sent to <strong><?= e($otpDeliveryTarget) ?></strong><?= $hasSecondary ? ' (your verified recovery email)' : ' (your institutional email)' ?>. Click <strong>Send 6-digit OTP</strong> first, then complete the form below.
                    </p>

                    <form class="admin-form-grid" method="post" action="<?= e(url('account.php?tab=settings')) ?>">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="change_password">
                        <label class="full">
                            Current Password
                            <input name="current_password" type="password" autocomplete="current-password" placeholder="Enter your current password" required>
                        </label>
                        <label>
                            New Password
                            <input name="new_password" type="password" minlength="8" autocomplete="new-password" placeholder="At least 8 characters" required>
                        </label>
                        <label>
                            Confirm New Password
                            <input name="confirm_password" type="password" minlength="8" autocomplete="new-password" placeholder="Re-enter new password" required>
                        </label>
                        <label class="full">
                            6-Digit OTP Verification Code
                            <input name="otp_code" type="text" inputmode="numeric" pattern="\d{6}" maxlength="6" placeholder="Enter 6-digit OTP from <?= e($otpDeliveryTarget) ?>" required>
                        </label>
                        <div class="full">
                            <button class="save-settings" type="submit">Update Password</button>
                        </div>
                    </form>
                </section>
            <?php else: ?>
                <section class="account-requests-panel">
                    <div class="panel-heading">
                        <div>
                            <p class="eyebrow maroon">CONTROLLED PDF ACCESS</p>
                            <h2>My download requests</h2>
                        </div>
                    </div>

                    <div class="detail-summary">
                        <article><strong><?= $pendingCount ?></strong><span>Pending review</span></article>
                        <article><strong><?= $approvedCount ?></strong><span>Approved</span></article>
                        <article><strong><?= $deniedCount ?></strong><span>Denied</span></article>
                    </div>

                    <div class="admin-table-wrap" tabindex="0" role="region" aria-label="My download requests">
                        <table>
                            <thead>
                                <tr>
                                    <th>Study</th>
                                    <th>Purpose</th>
                                    <th>Requested</th>
                                    <th>Status</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($myRequests)): ?>
                                    <tr>
                                        <td class="empty-table" colspan="5">
                                            You have not requested any PDF downloads yet.
                                            <a href="<?= e(url('browse.php')) ?>" style="color:var(--maroon-800);font-weight:700;">Browse studies</a>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($myRequests as $req): ?>
                                        <tr>
                                            <td>
                                                <strong><a href="<?= e(url('study.php?id=' . (int) $req['study_id'])) ?>"><?= e($req['study_title']) ?></a></strong>
                                                <small><?= e($req['study_program'] ?? '') ?><?= !empty($req['study_year']) ? ' · ' . (int) $req['study_year'] : '' ?></small>
                                            </td>
                                            <td>
                                                <?= e($req['purpose']) ?>
                                                <?php if (!empty($req['review_note'])): ?>
                                                    <small>Librarian note: <?= e($req['review_note']) ?></small>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= e(date('M j, Y', strtotime((string) $req['created_at']))) ?></td>
                                            <td><span class="status <?= e($req['status']) ?>"><?= e($req['status']) ?></span></td>
                                            <td>
                                                <?php if ($req['status'] === 'approved' && ($req['file_status'] ?? '') === 'available' && ($req['review_status'] ?? '') === 'approved'): ?>
                                                    <a class="outline-button download-request-button approved" href="<?= e(url('api/download-pdf.php?study_id=' . (int) $req['study_id'])) ?>">Download PDF</a>
                                                <?php else: ?>
                                                    <a class="outline-button" href="<?= e(url('study.php?id=' . (int) $req['study_id'])) ?>">View study</a>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
            <?php endif; ?>
        </div>
    </div>
</main>
<?php require __DIR__ . '/includes/footer.php'; ?>