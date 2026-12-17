<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth.php';

scholarlocal_send_no_cache_headers();

$admin = require_admin();
if (!is_super_admin($admin)) {
    header('Location: ' . url('admin/index.php?section=overview&notice=forbidden'));
    exit;
}

$pdo = get_db();
$targetUserId = (int) ($_GET['id'] ?? $_POST['user_id'] ?? 0);
if ($targetUserId <= 0) {
    header('Location: ' . url('admin/index.php?section=users&notice=invalid'));
    exit;
}

$uStmt = $pdo->prepare(
    'SELECT id, first_name, middle_name, last_name, full_name, student_id, program, email,
            secondary_email, secondary_email_verified, role, account_status, email_verified,
            anomaly_ignored_before_id, anomaly_ignored_at, created_at
     FROM users WHERE id = ? LIMIT 1'
);
$uStmt->execute([$targetUserId]);
$targetUser = $uStmt->fetch();

if (!$targetUser) {
    header('Location: ' . url('admin/index.php?section=users&notice=invalid'));
    exit;
}

$isSelf = ((int) $targetUser['id'] === (int) $admin['id']);
$isTargetSuper = ((string) $targetUser['role'] === 'super_admin');

$notice = '';
$noticeType = 'info';
if (isset($_GET['notice'])) {
    $map = [
        'role_updated'       => ['User role updated and reason recorded in the audit trail.', 'info'],
        'role_reason_needed' => ['Please provide a reason (at least 5 characters) when changing a user’s role.', 'error'],
        'role_unchanged'     => ['The selected role is the same as the user’s current role.', 'error'],
        'user_updated'       => ['User account status updated.', 'info'],
        'profile_updated'    => ['User profile details updated and logged in the audit trail.', 'info'],
        'profile_conflict'   => ['Cannot update profile: that institutional email or Student/Employee ID is already used by another account.', 'error'],
        'profile_invalid'    => ['Please complete all required profile fields with a valid PUP institutional email.', 'error'],
        'action_denied'      => ['You cannot perform this action on your own account or another Super Admin.', 'error'],
        'reports_ignored'    => ['Current unusual activity reports have been ignored and cleared for this account.', 'info'],
        'reports_reset'      => ['Ignored anomaly report filter cleared. All recent logs are now being evaluated.', 'info'],
        'delete_failed'      => ['Could not delete the user account due to a database error. Please try again.', 'error'],
        'csrf_invalid'       => ['Your session expired. Please try again.', 'error'],
        'invalid'            => ['Invalid request parameters.', 'error'],
    ];
    if (isset($map[(string) $_GET['notice']])) {
        [$notice, $noticeType] = $map[(string) $_GET['notice']];
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        header('Location: ' . url('admin/user-activity.php?id=' . $targetUserId . '&notice=csrf_invalid'));
        exit;
    }

    $postAction = (string) ($_POST['action'] ?? '');

    if ($postAction === 'ignore_reports') {
        $maxStmt = $pdo->prepare(
            "SELECT COALESCE(MAX(id), 0) FROM audit_logs WHERE user_id = ? OR (target_type = 'user' AND target_id = ?)"
        );
        $maxStmt->execute([$targetUserId, $targetUserId]);
        $maxLogId = (int) $maxStmt->fetchColumn();

        $pdo->prepare(
            'UPDATE users SET anomaly_ignored_before_id = ?, anomaly_ignored_at = CURRENT_TIMESTAMP WHERE id = ?'
        )->execute([$maxLogId, $targetUserId]);

        log_audit(
            (int) $admin['id'],
            'ANOMALY_REPORTS_IGNORED',
            'user',
            $targetUserId,
            sprintf('Dismissed unusual activity reports up to audit log #%d for %s', $maxLogId, (string) $targetUser['full_name'])
        );
        header('Location: ' . url('admin/user-activity.php?id=' . $targetUserId . '&notice=reports_ignored'));
        exit;
    }

    if ($postAction === 'reset_ignored_reports') {
        $pdo->prepare(
            'UPDATE users SET anomaly_ignored_before_id = 0, anomaly_ignored_at = NULL WHERE id = ?'
        )->execute([$targetUserId]);

        log_audit(
            (int) $admin['id'],
            'ANOMALY_REPORTS_RESET',
            'user',
            $targetUserId,
            sprintf('Re-enabled evaluation of previously ignored anomaly reports for %s', (string) $targetUser['full_name'])
        );
        header('Location: ' . url('admin/user-activity.php?id=' . $targetUserId . '&notice=reports_reset'));
        exit;
    }

    if ($postAction === 'edit_profile') {
        if ($isTargetSuper && !$isSelf) {
            header('Location: ' . url('admin/user-activity.php?id=' . $targetUserId . '&notice=action_denied'));
            exit;
        }
        $newFirst = trim((string) ($_POST['first_name'] ?? ''));
        $newMiddle = trim((string) ($_POST['middle_name'] ?? ''));
        $newLast = trim((string) ($_POST['last_name'] ?? ''));
        $newStudentId = strtoupper(trim((string) ($_POST['student_id'] ?? '')));
        $newProgram = trim((string) ($_POST['program'] ?? ''));
        $newEmail = strtolower(trim((string) ($_POST['email'] ?? '')));
        $editReason = mb_substr(trim((string) ($_POST['edit_reason'] ?? '')), 0, 300);

        $allowedPrograms = array_merge(array_keys(ITECH_PROGRAMS), ['STAFF']);

        if (
            mb_strlen($newFirst) < 2 || mb_strlen($newFirst) > 60
            || mb_strlen($newMiddle) > 60
            || mb_strlen($newLast) < 2 || mb_strlen($newLast) > 60
            || mb_strlen($newStudentId) < 4 || mb_strlen($newStudentId) > 40
            || !in_array($newProgram, $allowedPrograms, true)
            || !is_valid_pup_email($newEmail) || strlen($newEmail) > 160
        ) {
            header('Location: ' . url('admin/user-activity.php?id=' . $targetUserId . '&notice=profile_invalid'));
            exit;
        }

        $dup = $pdo->prepare('SELECT id FROM users WHERE (email = ? OR secondary_email = ? OR student_id = ?) AND id != ? LIMIT 1');
        $dup->execute([$newEmail, $newEmail, $newStudentId, $targetUserId]);
        if ($dup->fetch()) {
            header('Location: ' . url('admin/user-activity.php?id=' . $targetUserId . '&notice=profile_conflict'));
            exit;
        }

        $newFull = format_full_name($newFirst, $newMiddle, $newLast);
        $pdo->prepare(
            'UPDATE users SET first_name = ?, middle_name = ?, last_name = ?, full_name = ?, student_id = ?, program = ?, email = ? WHERE id = ?'
        )->execute([$newFirst, $newMiddle, $newLast, $newFull, $newStudentId, $newProgram, $newEmail, $targetUserId]);

        $changesSummary = sprintf(
            'Updated profile: %s (%s, %s, %s)%s',
            $newFull,
            $newStudentId,
            $newProgram,
            $newEmail,
            $editReason !== '' ? ' | Reason: ' . $editReason : ''
        );
        log_audit((int) $admin['id'], 'USER_PROFILE_UPDATED', 'user', $targetUserId, $changesSummary);
        header('Location: ' . url('admin/user-activity.php?id=' . $targetUserId . '&notice=profile_updated'));
        exit;
    }

    if ($postAction === 'change_role') {
        $newRole = (string) ($_POST['new_role'] ?? '');
        $reason = trim((string) ($_POST['reason'] ?? ''));
        $allowedRoles = ['student', 'faculty', 'admin', 'super_admin'];

        if ($isSelf) {
            header('Location: ' . url('admin/user-activity.php?id=' . $targetUserId . '&notice=action_denied'));
            exit;
        }
        if (!in_array($newRole, $allowedRoles, true)) {
            header('Location: ' . url('admin/user-activity.php?id=' . $targetUserId . '&notice=invalid'));
            exit;
        }
        if ($newRole === (string) $targetUser['role']) {
            header('Location: ' . url('admin/user-activity.php?id=' . $targetUserId . '&notice=role_unchanged'));
            exit;
        }
        if (mb_strlen($reason) < 5) {
            header('Location: ' . url('admin/user-activity.php?id=' . $targetUserId . '&notice=role_reason_needed'));
            exit;
        }

        $oldRole = (string) $targetUser['role'];
        $cleanReason = mb_substr($reason, 0, 500);

        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$newRole, $targetUserId]);
            $pdo->prepare(
                'INSERT INTO role_change_logs (user_id, changed_by, old_role, new_role, reason) VALUES (?, ?, ?, ?, ?)'
            )->execute([$targetUserId, (int) $admin['id'], $oldRole, $newRole, $cleanReason]);
            $pdo->commit();
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[ScholarLocal Role Change Error] ' . $ex->getMessage());
            header('Location: ' . url('admin/user-activity.php?id=' . $targetUserId . '&notice=invalid'));
            exit;
        }

        log_audit(
            (int) $admin['id'],
            'USER_ROLE_CHANGED',
            'user',
            $targetUserId,
            sprintf('%s -> %s | Reason: %s', role_label($oldRole), role_label($newRole), $cleanReason)
        );
        header('Location: ' . url('admin/user-activity.php?id=' . $targetUserId . '&notice=role_updated'));
        exit;
    }

    if ($postAction === 'toggle_user') {
        $newStatus = (string) ($_POST['account_status'] ?? '');
        $statusReason = mb_substr(trim((string) ($_POST['status_reason'] ?? '')), 0, 300);

        if ($isSelf || $isTargetSuper || !in_array($newStatus, ['active', 'suspended'], true)) {
            header('Location: ' . url('admin/user-activity.php?id=' . $targetUserId . '&notice=action_denied'));
            exit;
        }

        if ($newStatus === 'active') {
            $pdo->prepare(
                'UPDATE users SET account_status = ?, email_verified = 1, verify_code_hash = NULL, verify_expires_at = NULL, verify_sent_at = NULL, verify_attempts = 0, otp_purpose = NULL WHERE id = ?'
            )->execute([$newStatus, $targetUserId]);
        } else {
            $pdo->prepare('UPDATE users SET account_status = ? WHERE id = ?')->execute([$newStatus, $targetUserId]);
        }

        $detailMsg = $statusReason !== '' ? 'Reason: ' . $statusReason : 'Status changed by Super Admin';
        log_audit((int) $admin['id'], 'USER_STATUS_' . strtoupper($newStatus), 'user', $targetUserId, $detailMsg);
        header('Location: ' . url('admin/user-activity.php?id=' . $targetUserId . '&notice=user_updated'));
        exit;
    }

    if ($postAction === 'delete_user') {
        if ($isSelf || $isTargetSuper) {
            header('Location: ' . url('admin/user-activity.php?id=' . $targetUserId . '&notice=action_denied'));
            exit;
        }

        $deletedRows = 0;
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM download_requests WHERE user_id = ?')->execute([$targetUserId]);
            $pdo->prepare('DELETE FROM role_change_logs WHERE user_id = ?')->execute([$targetUserId]);
            $pdo->prepare('UPDATE role_change_logs SET changed_by = NULL WHERE changed_by = ?')->execute([$targetUserId]);
            $pdo->prepare('DELETE FROM profile_change_requests WHERE user_id = ?')->execute([$targetUserId]);
            $pdo->prepare('UPDATE profile_change_requests SET reviewed_by = NULL WHERE reviewed_by = ?')->execute([$targetUserId]);
            $pdo->prepare('UPDATE studies SET created_by = NULL WHERE created_by = ?')->execute([$targetUserId]);
            $pdo->prepare('UPDATE download_requests SET reviewed_by = NULL WHERE reviewed_by = ?')->execute([$targetUserId]);
            $pdo->prepare('UPDATE audit_logs SET user_id = NULL WHERE user_id = ?')->execute([$targetUserId]);
            $delStmt = $pdo->prepare('DELETE FROM users WHERE id = ?');
            $delStmt->execute([$targetUserId]);
            $deletedRows = $delStmt->rowCount();
            $pdo->commit();
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[ScholarLocal Delete User Error] ' . $ex->getMessage());
            header('Location: ' . url('admin/user-activity.php?id=' . $targetUserId . '&notice=delete_failed'));
            exit;
        }

        if ($deletedRows === 0) {
            header('Location: ' . url('admin/user-activity.php?id=' . $targetUserId . '&notice=delete_failed'));
            exit;
        }

        // Pseudonymize deleted user PII in audit log per RA 10173 data minimization
        log_audit(
            (int) $admin['id'],
            'USER_DELETED',
            'user',
            $targetUserId,
            sprintf(
                'Deleted %s account #%d (%s)',
                role_label((string) $targetUser['role']),
                $targetUserId,
                mask_email((string) $targetUser['email'])
            )
        );
        header('Location: ' . url('admin/index.php?section=users&notice=user_deleted'));
        exit;
    }

    header('Location: ' . url('admin/user-activity.php?id=' . $targetUserId . '&notice=invalid'));
    exit;
}

$pendingRequests = (int) $pdo->query("SELECT COUNT(*) FROM download_requests WHERE status = 'pending'")->fetchColumn();
$ignoredBeforeId = (int) ($targetUser['anomaly_ignored_before_id'] ?? 0);
$ignoredAt = (string) ($targetUser['anomaly_ignored_at'] ?? '');
$activityLogs = fetch_user_activity_logs($pdo, $targetUserId, 120);
scholarlocal_enrich_log_locations($pdo, $activityLogs, 8);
$anomalyReport = analyze_user_unusual_activity($activityLogs, $targetUserId, $ignoredBeforeId);

$rcStmt = $pdo->prepare(
    'SELECT r.*, a.full_name AS actor_name
     FROM role_change_logs r
     LEFT JOIN users a ON a.id = r.changed_by
     WHERE r.user_id = ?
     ORDER BY r.id DESC
     LIMIT 20'
);
$rcStmt->execute([$targetUserId]);
$roleHistory = $rcStmt->fetchAll();

$riskLevel = $anomalyReport['risk_level'];
$riskLabel = match ($riskLevel) {
    'suspicious' => 'Suspicious Activity Detected',
    'advisory'   => 'Advisory — Unusual Pattern',
    default      => 'Normal Activity',
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="description" content="User activity log, unusual activity detection, and account governance in ScholarLocal.">
    <meta name="theme-color" content="#800000">
    <title><?= e($targetUser['full_name']) ?> · User Activity · <?= e(APP_NAME) ?></title>
    <link rel="icon" type="image/svg+xml" href="<?= e(url('assets/images/favicon.svg')) ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Source+Sans+3:wght@400;500;600;700&family=Source+Serif+4:opsz,wght@8..60,600;8..60,700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= e(url('assets/css/style.css?v=' . APP_VERSION)) ?>">
</head>
<body class="has-admin-mobile-nav">
<a class="skip-link" href="#main-content">Skip to main content</a>
<div class="admin-drawer-backdrop" id="adminDrawerBackdrop" hidden></div>
<main class="admin-shell">
    <aside class="admin-sidebar" id="adminSidebar" aria-label="Administration sidebar">
        <div class="admin-sidebar-top">
            <a class="admin-brand" href="<?= e(url('index.php')) ?>">
                <img class="seal" src="<?= e(url('assets/images/scholarlocal-logo.png')) ?>" alt="" width="40" height="40">
                <span>
                    <strong>ScholarLocal</strong>
                    <small>Repository Administration</small>
                </span>
            </a>
            <button type="button" class="admin-drawer-close" id="adminDrawerClose" aria-label="Close navigation menu">&times;</button>
        </div>
        <div class="access-badge">SUPER ADMINISTRATOR</div>
        <nav class="admin-menu" aria-label="Administration">
            <a href="<?= e(url('admin/index.php?section=overview')) ?>">Overview</a>
            <a href="<?= e(url('admin/index.php?section=requests')) ?>">
                Download requests
                <?php if ($pendingRequests > 0): ?>
                    <span class="menu-count"><?= $pendingRequests ?></span>
                <?php endif; ?>
            </a>
            <a href="<?= e(url('admin/index.php?section=repository')) ?>">Repository &amp; Upload</a>
            <a class="active" aria-current="page" href="<?= e(url('admin/index.php?section=users')) ?>">User management</a>
            <a href="<?= e(url('admin/index.php?section=settings')) ?>">System settings</a>
            <a href="<?= e(url('admin/index.php?section=audit')) ?>">Audit logs</a>
            <a href="<?= e(url('account.php')) ?>">Account settings</a>
        </nav>
        <form method="post" action="<?= e(url('logout.php')) ?>">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <button class="admin-signout" type="submit" style="width:100%;text-align:left;cursor:pointer;">Sign out</button>
        </form>
    </aside>

    <section class="admin-content" id="main-content">
        <header class="admin-topbar">
            <div class="admin-topbar-left">
                <button type="button" class="admin-menu-toggle" id="adminDrawerOpen" aria-label="Open navigation menu" aria-controls="adminSidebar" aria-expanded="false">
                    <svg aria-hidden="true" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M3 6h18M3 12h18M3 18h18"/></svg>
                </button>
                <div>
                    <p class="eyebrow maroon"><a href="<?= e(url('admin/index.php?section=users')) ?>" style="text-decoration:none;">&larr; BACK TO USER MANAGEMENT</a></p>
                    <h1><?= e($targetUser['full_name']) ?></h1>
                </div>
            </div>
            <a class="admin-profile" href="<?= e(url('account.php')) ?>" title="Account Settings">
                <span>
                    <strong><?= e($admin['full_name']) ?></strong>
                    <small><?= e(role_label($admin['role'])) ?></small>
                </span>
                <div><?= e(strtoupper(mb_substr($admin['full_name'], 0, 2, 'UTF-8'))) ?></div>
            </a>
        </header>

        <?php if ($notice !== ''): ?>
            <div class="admin-notice <?= e($noticeType) ?>" role="status" aria-live="polite"><?= e($notice) ?></div>
        <?php endif; ?>

        <!-- User Summary + Unusual Activity Detection Banner -->
        <section class="admin-panel">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow maroon">ACCOUNT PROFILE &amp; SECURITY HEALTH</p>
                    <h2>Account overview</h2>
                </div>
                <span class="status <?= $riskLevel === 'suspicious' ? 'risk-suspicious' : ($riskLevel === 'advisory' ? 'risk-advisory' : 'approved') ?>">
                    <?= e($riskLabel) ?>
                </span>
            </div>

            <div class="user-profile-grid">
                <div>
                    <small>Full Name</small>
                    <strong><?= e($targetUser['full_name']) ?></strong>
                </div>
                <div>
                    <small>Account ID</small>
                    <strong><?= e($targetUser['student_id']) ?></strong>
                </div>
                <div>
                    <small>Role</small>
                    <strong><span class="role-pill role-<?= e($targetUser['role']) ?>"><?= e(role_label($targetUser['role'])) ?></span></strong>
                </div>
                <div>
                    <small>Program / Unit</small>
                    <strong><?= e($targetUser['program'] === 'STAFF' ? 'Library / Repository Office' : (ITECH_PROGRAMS[$targetUser['program']] ?? $targetUser['program'])) ?></strong>
                </div>
                <div>
                    <small>Institutional Email</small>
                    <strong><?= e($targetUser['email']) ?></strong>
                </div>
                <div>
                    <small>Secondary Recovery Email</small>
                    <strong>
                        <?= !empty($targetUser['secondary_email']) && (int) ($targetUser['secondary_email_verified'] ?? 0) === 1
                            ? e((string) $targetUser['secondary_email'])
                            : 'Not configured' ?>
                    </strong>
                </div>
                <div>
                    <small>Account Status</small>
                    <strong><span class="status <?= e($targetUser['account_status']) ?>"><?= e($targetUser['account_status']) ?></span></strong>
                </div>
                <div>
                    <small>Registered On</small>
                    <strong><?= e(date('M j, Y', strtotime((string) $targetUser['created_at']))) ?></strong>
                </div>
            </div>

            <!-- Unusual Activity Detection Findings -->
            <div class="anomaly-box anomaly-<?= e($riskLevel) ?>">
                <div class="anomaly-box-head">
                    <strong>Unusual Activity Detection</strong>
                    <div class="anomaly-box-actions">
                        <span>Risk Score: <?= (int) $anomalyReport['score'] ?>/100</span>
                        <?php if (!empty($anomalyReport['alerts'])): ?>
                            <form method="post" action="<?= e(url('admin/user-activity.php?id=' . $targetUserId)) ?>" data-confirm="Ignore and clear all current unusual activity alerts for <?= e($targetUser['full_name']) ?>? New suspicious activity after this point will still be flagged automatically." data-confirm-title="Ignore Unusual Activity Reports" data-confirm-label="Ignore Reports">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="action" value="ignore_reports">
                                <input type="hidden" name="user_id" value="<?= $targetUserId ?>">
                                <button type="submit" class="ignore-reports-btn">Ignore Reports</button>
                            </form>
                        <?php elseif ($ignoredBeforeId > 0): ?>
                            <form method="post" action="<?= e(url('admin/user-activity.php?id=' . $targetUserId)) ?>">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="action" value="reset_ignored_reports">
                                <input type="hidden" name="user_id" value="<?= $targetUserId ?>">
                                <button type="submit" class="reevaluate-reports-btn">Re-evaluate Logs</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if (empty($anomalyReport['alerts'])): ?>
                    <p>No unusual login patterns, rapid IP switches, brute-force attempts, or abnormal PDF scraping detected for this account.</p>
                    <?php if ($ignoredBeforeId > 0): ?>
                        <p class="anomaly-dismissed-note">
                            Prior anomaly alerts were ignored<?= $ignoredAt !== '' ? ' on ' . e(date('M j, Y g:i A', strtotime($ignoredAt))) : '' ?>. Any new suspicious activity will still trigger alerts automatically.
                        </p>
                    <?php endif; ?>
                <?php else: ?>
                    <ul class="anomaly-alert-list">
                        <?php foreach ($anomalyReport['alerts'] as $alert): ?>
                            <li class="sev-<?= e($alert['severity']) ?>">
                                <strong><?= e($alert['title']) ?></strong>
                                <span><?= e($alert['detail']) ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </section>

        <!-- Super Admin Direct Profile Editor -->
        <section class="admin-panel">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow maroon">PROFILE ADMINISTRATION</p>
                    <h2>Edit user profile details</h2>
                </div>
            </div>
            <p class="settings-help-copy">
                Super Administrators can directly correct a user&rsquo;s name, Student/Employee ID, Diploma Program, or PUP institutional email. Every change is recorded in the audit trail.
            </p>
            <form class="admin-form-grid" method="post" action="<?= e(url('admin/user-activity.php?id=' . $targetUserId)) ?>">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="edit_profile">
                <input type="hidden" name="user_id" value="<?= $targetUserId ?>">

                <label>
                    First Name
                    <input name="first_name" type="text" maxlength="60" required value="<?= e((string) ($targetUser['first_name'] ?? '')) ?>">
                </label>
                <label>
                    Middle Name (optional)
                    <input name="middle_name" type="text" maxlength="60" value="<?= e((string) ($targetUser['middle_name'] ?? '')) ?>">
                </label>
                <label>
                    Last Name
                    <input name="last_name" type="text" maxlength="60" required value="<?= e((string) ($targetUser['last_name'] ?? '')) ?>">
                </label>
                <label>
                    Student / Employee ID
                    <input name="student_id" type="text" maxlength="40" required value="<?= e((string) ($targetUser['student_id'] ?? '')) ?>">
                </label>
                <label>
                    Diploma Program / Unit
                    <select name="program" required>
                        <option value="STAFF" <?= (($targetUser['program'] ?? '') === 'STAFF') ? 'selected' : '' ?>>Library / Repository Office</option>
                        <?php foreach (ITECH_PROGRAMS as $code => $label): ?>
                            <option value="<?= e($code) ?>" <?= (($targetUser['program'] ?? '') === $code) ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>
                    PUP Institutional Email
                    <input name="email" type="email" maxlength="160" required value="<?= e((string) ($targetUser['email'] ?? '')) ?>">
                </label>
                <label class="full">
                    Reason / Note (optional)
                    <input name="edit_reason" type="text" maxlength="300" placeholder="e.g., Corrected spelling per student correction request">
                </label>
                <div class="full">
                    <button class="save-settings" type="submit" data-loading-label="Saving profile changes...">Save Profile Changes</button>
                </div>
            </form>
        </section>

        <!-- Consolidated Account Actions (Role Change with Reason, Suspend/Activate, Delete) -->
        <section class="admin-panel">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow maroon">GOVERNANCE &amp; ACTIONS</p>
                    <h2>Manage role &amp; account status</h2>
                </div>
            </div>

            <?php if ($isSelf): ?>
                <p class="settings-help-copy">You are viewing your own Super Admin account. Role changes, suspension, and deletion are disabled on your own session for safety.</p>
            <?php else: ?>
                <div class="user-governance-grid">
                    <!-- Change Role with Mandatory Reason -->
                    <form class="governance-card" method="post" action="<?= e(url('admin/user-activity.php?id=' . $targetUserId)) ?>">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="change_role">
                        <input type="hidden" name="user_id" value="<?= $targetUserId ?>">
                        <h3>Change User Role</h3>
                        <p>Promote or reassign this account (e.g., Student &harr; Faculty &harr; Librarian &harr; Super Admin). A reason is required for the ISO/IEC 25010 audit trail.</p>
                        <label>
                            New Role
                            <select name="new_role" required>
                                <option value="student" <?= $targetUser['role'] === 'student' ? 'selected' : '' ?>>Student</option>
                                <option value="faculty" <?= $targetUser['role'] === 'faculty' ? 'selected' : '' ?>>Faculty</option>
                                <option value="admin" <?= $targetUser['role'] === 'admin' ? 'selected' : '' ?>>Librarian</option>
                                <option value="super_admin" <?= $targetUser['role'] === 'super_admin' ? 'selected' : '' ?>>Super Admin</option>
                            </select>
                        </label>
                        <label>
                            Reason for Role Change (required)
                            <textarea name="reason" minlength="5" maxlength="500" required placeholder="e.g., Assigned as PUP ITECH Repository Librarian per Memo #2026-14..."></textarea>
                        </label>
                        <button class="save-settings" type="submit">Update Role</button>
                    </form>

                    <!-- Suspend / Activate & Permanent Delete -->
                    <div class="governance-card">
                        <h3>Account Status &amp; Removal</h3>
                        <?php if ($isTargetSuper): ?>
                            <p>Fellow Super Admin accounts cannot be suspended or deleted directly. Change their role first if administrative reassignment is required.</p>
                        <?php else: ?>
                            <p>Suspend access immediately if suspicious activity is detected, reactivate a pending/suspended account, or permanently delete the account.</p>
                            <form method="post" action="<?= e(url('admin/user-activity.php?id=' . $targetUserId)) ?>" class="status-action-form">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="action" value="toggle_user">
                                <input type="hidden" name="user_id" value="<?= $targetUserId ?>">
                                <input type="hidden" name="account_status" value="<?= $targetUser['account_status'] === 'active' ? 'suspended' : 'active' ?>">
                                <label>
                                    Optional Reason / Note
                                    <input name="status_reason" type="text" maxlength="300" placeholder="e.g., Suspended due to suspicious login activity">
                                </label>
                                <button class="<?= $targetUser['account_status'] === 'active' ? 'deny-action-btn' : 'approve-action-btn' ?>" type="submit">
                                    <?= $targetUser['account_status'] === 'active' ? 'Suspend Account' : 'Activate Account' ?>
                                </button>
                            </form>

                            <hr class="subtle-divider">

                            <form method="post" action="<?= e(url('admin/user-activity.php?id=' . $targetUserId)) ?>" data-confirm="Permanently delete <?= e($targetUser['full_name']) ?> (<?= e($targetUser['email']) ?>) from the database? Their profile, download requests, and credentials will be removed so they can register again as new.">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="action" value="delete_user">
                                <input type="hidden" name="user_id" value="<?= $targetUserId ?>">
                                <button class="sl-confirm-danger" type="submit" style="width:100%;">Permanently Delete Account</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php if (!empty($roleHistory)): ?>
                <div style="margin-top:22px;">
                    <h3 class="subpanel-title">Role Change History</h3>
                    <div class="admin-table-wrap" tabindex="0" role="region" aria-label="Role change history">
                        <table>
                            <thead>
                                <tr>
                                    <th>Date &amp; Time</th>
                                    <th>Change</th>
                                    <th>Reason</th>
                                    <th>Changed By</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($roleHistory as $rh): ?>
                                    <tr>
                                        <td><?= e(scholarlocal_format_manila((string) $rh['created_at'], 'M j, Y g:i A')) ?></td>
                                        <td><strong><?= e(role_label((string) $rh['old_role'])) ?> &rarr; <?= e(role_label((string) $rh['new_role'])) ?></strong></td>
                                        <td><?= e((string) $rh['reason']) ?></td>
                                        <td><?= e((string) ($rh['actor_name'] ?: 'Super Admin')) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        </section>

        <!-- Detailed User Activity Log (IP, Location, Device Info, Date & Time) -->
        <section class="admin-panel">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow maroon">FORENSIC TELEMETRY</p>
                    <h2>User activity log (<?= count($activityLogs) ?> recent events)</h2>
                </div>
                <a class="outline-button" href="<?= e(url('api/export-audit.php?user_id=' . $targetUserId)) ?>" data-download-link="1">
                    <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12m-5-5 5 5 5-5M5 21h14"/></svg>
                    Export to Excel (.xlsx)
                </a>
            </div>
            <div class="admin-table-wrap" tabindex="0" role="region" aria-label="User activity log">
                <table>
                    <thead>
                        <tr>
                            <th>Date &amp; Time</th>
                            <th>Action</th>
                            <th>Details</th>
                            <th>IP Address</th>
                            <th>Location</th>
                            <th>Device Info</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($activityLogs)): ?>
                            <tr><td class="empty-table" colspan="6">No activity has been recorded for this user yet.</td></tr>
                        <?php else: ?>
                            <?php foreach ($activityLogs as $log): ?>
                                <?php $flagMsg = $anomalyReport['flagged_log_ids'][(int) $log['id']] ?? ''; ?>
                                <tr class="<?= $flagMsg !== '' ? 'flagged-log-row' : '' ?>">
                                    <td><?= e(scholarlocal_format_manila((string) $log['created_at'], 'M j, Y g:i A')) ?></td>
                                    <td>
                                        <span class="status <?= $flagMsg !== '' ? 'risk-suspicious' : '' ?>"><?= e($log['action']) ?></span>
                                        <?php if ($flagMsg !== ''): ?>
                                            <small class="flag-reason"><?= e($flagMsg) ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= e($log['details'] !== '' ? $log['details'] : '—') ?></td>
                                    <td><code><?= e($log['ip_address']) ?></code></td>
                                    <td><?= e($log['location'] ?? 'Unknown') ?></td>
                                    <td><?= e($log['device_info'] ?? 'Unknown Device') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </section>
</main>

<!-- Native-app mobile bottom navigation bar -->
<nav class="mobile-bottom-nav admin-bottom-nav" aria-label="Admin mobile navigation">
    <a href="<?= e(url('admin/index.php?section=overview')) ?>">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>
        <span>Overview</span>
    </a>
    <a href="<?= e(url('admin/index.php?section=requests')) ?>">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9"><path d="M12 3v12m-5-5 5 5 5-5M5 21h14"/></svg>
        <span>Requests</span>
    </a>
    <a href="<?= e(url('admin/index.php?section=repository')) ?>">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9"><path d="M4 5.5A2.5 2.5 0 0 1 6.5 3H11v16H6.5A2.5 2.5 0 0 0 4 21.5z"/><path d="M20 5.5A2.5 2.5 0 0 0 17.5 3H13v16h4.5a2.5 2.5 0 0 1 2.5 2.5z"/></svg>
        <span>Studies</span>
    </a>
    <a class="active" href="<?= e(url('admin/index.php?section=users')) ?>">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9"><circle cx="9" cy="8" r="4"/><path d="M2 21a7 7 0 0 1 14 0"/><circle cx="17" cy="9" r="3"/><path d="M22 21a5 5 0 0 0-5-5"/></svg>
        <span>Users</span>
    </a>
    <button type="button" class="mobile-nav-more-btn" data-open-admin-drawer="1">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9"><path d="M3 6h18M3 12h18M3 18h18"/></svg>
        <span>Menu</span>
    </button>
</nav>

<script src="<?= e(url('assets/js/app.js?v=' . APP_VERSION)) ?>" defer></script>
</body>
</html>