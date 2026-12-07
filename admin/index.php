<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/mailer.php';

scholarlocal_send_no_cache_headers();

$admin = require_admin();
$isSuper = is_super_admin($admin);
$pdo = get_db();

$section = (string) ($_GET['section'] ?? 'overview');
$allowedSections = $isSuper
    ? ['overview', 'requests', 'repository', 'users', 'settings', 'audit']
    : ['overview', 'requests', 'repository'];
if (!in_array($section, $allowedSections, true)) {
    $section = 'overview';
}

$notice = '';
$noticeType = 'info';
if (isset($_GET['notice'])) {
    $map = [
        'updated'            => ['Download request status updated.', 'info'],
        'saved'              => ['Research study saved and indexed for TF-IDF search.', 'info'],
        'study_updated'      => ['Research study updated and re-indexed.', 'info'],
        'status_updated'     => ['Study review status updated.', 'info'],
        'deleted'            => ['Research study and attached file removed.', 'info'],
        'idf_recalculated'   => ['Global corpus TF-IDF vectors and IDF statistics recalculated.', 'info'],
        'user_updated'       => ['User account status updated.', 'info'],
        'user_deleted'       => ['User account permanently deleted from the database. They can now register again as a new user.', 'info'],
        'user_delete_denied' => ['Cannot delete your own account, a missing account, or another super administrator.', 'error'],
        'user_delete_failed' => ['Could not delete the user account due to a database error. Please try again.', 'error'],
        'user_action_denied' => ['Cannot modify your own account or another super administrator.', 'error'],
        'settings_updated'   => ['System setting updated.', 'info'],
        'csrf_invalid'       => ['Your session expired. Please try that action again.', 'error'],
        'forbidden'          => ['Super administrator privileges are required for this action.', 'error'],
        'invalid'            => ['Please complete all required fields.', 'error'],
        'pdf_invalid'        => ['Uploaded file is not a valid PDF document.', 'error'],
        'pdf_too_large'      => ['Uploaded PDF exceeds the 20 MB maximum file size.', 'error'],
    ];
    if (isset($map[(string) $_GET['notice']])) {
        [$notice, $noticeType] = $map[(string) $_GET['notice']];
    }
}

// Handle Super Admin POST actions (user status toggle, permanent user deletion & system settings toggle)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$isSuper) {
        header('Location: ' . url('admin/index.php?section=overview&notice=forbidden'));
        exit;
    }
    if (!verify_csrf($_POST['csrf_token'] ?? '')) {
        header('Location: ' . url('admin/index.php?section=' . urlencode($section) . '&notice=csrf_invalid'));
        exit;
    }

    $postAction = (string) ($_POST['action'] ?? '');

    if ($postAction === 'toggle_user') {
        $targetUserId = (int) ($_POST['user_id'] ?? 0);
        $newStatus = (string) ($_POST['account_status'] ?? '');
        if ($targetUserId <= 0 || $targetUserId === (int) $admin['id'] || !in_array($newStatus, ['active', 'suspended'], true)) {
            header('Location: ' . url('admin/index.php?section=users&notice=user_action_denied'));
            exit;
        }

        $uStmt = $pdo->prepare('SELECT id, role FROM users WHERE id = ? LIMIT 1');
        $uStmt->execute([$targetUserId]);
        $targetUser = $uStmt->fetch();

        if (!$targetUser || $targetUser['role'] === 'super_admin') {
            header('Location: ' . url('admin/index.php?section=users&notice=user_action_denied'));
            exit;
        }

        if ($newStatus === 'active') {
            // Activating a pending/suspended user also marks their email as admin-verified and clears OTP state
            $pdo->prepare('UPDATE users SET account_status = ?, email_verified = 1, verify_code_hash = NULL, verify_expires_at = NULL, verify_sent_at = NULL, verify_attempts = 0 WHERE id = ?')
                ->execute([$newStatus, $targetUserId]);
        } else {
            $pdo->prepare('UPDATE users SET account_status = ? WHERE id = ?')->execute([$newStatus, $targetUserId]);
        }

        log_audit((int) $admin['id'], 'USER_STATUS_' . strtoupper($newStatus), 'user', $targetUserId);
        header('Location: ' . url('admin/index.php?section=users&notice=user_updated'));
        exit;
    }

    if ($postAction === 'delete_user') {
        $targetUserId = (int) ($_POST['user_id'] ?? 0);
        if ($targetUserId <= 0 || $targetUserId === (int) $admin['id']) {
            header('Location: ' . url('admin/index.php?section=users&notice=user_delete_denied'));
            exit;
        }

        $uStmt = $pdo->prepare('SELECT id, full_name, student_id, email, role FROM users WHERE id = ? LIMIT 1');
        $uStmt->execute([$targetUserId]);
        $targetUser = $uStmt->fetch();

        if (!$targetUser || $targetUser['role'] === 'super_admin') {
            header('Location: ' . url('admin/index.php?section=users&notice=user_delete_denied'));
            exit;
        }

        $deletedRows = 0;
        $pdo->beginTransaction();
        try {
            // Remove dependent download requests and unlink authored/reviewed/audit records
            $pdo->prepare('DELETE FROM download_requests WHERE user_id = ?')->execute([$targetUserId]);
            $pdo->prepare('UPDATE studies SET created_by = NULL WHERE created_by = ?')->execute([$targetUserId]);
            $pdo->prepare('UPDATE download_requests SET reviewed_by = NULL WHERE reviewed_by = ?')->execute([$targetUserId]);
            $pdo->prepare('UPDATE audit_logs SET user_id = NULL WHERE user_id = ?')->execute([$targetUserId]);
            // Permanently delete the user record (full_name, student_id, email, password_hash, verification tokens)
            $delStmt = $pdo->prepare('DELETE FROM users WHERE id = ?');
            $delStmt->execute([$targetUserId]);
            $deletedRows = $delStmt->rowCount();
            $pdo->commit();
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[ScholarLocal Delete User Error] ' . $ex->getMessage());
            header('Location: ' . url('admin/index.php?section=users&notice=user_delete_failed'));
            exit;
        }

        if ($deletedRows === 0) {
            header('Location: ' . url('admin/index.php?section=users&notice=user_delete_failed'));
            exit;
        }

        log_audit(
            (int) $admin['id'],
            'USER_DELETED',
            'user',
            $targetUserId,
            sprintf(
                'Deleted %s account: %s (%s, %s)',
                (string) $targetUser['role'],
                (string) $targetUser['full_name'],
                (string) $targetUser['email'],
                (string) $targetUser['student_id']
            )
        );
        header('Location: ' . url('admin/index.php?section=users&notice=user_deleted'));
        exit;
    }

    if ($postAction === 'toggle_setting') {
        $settingKey = trim((string) ($_POST['setting_key'] ?? ''));
        $newValue = (string) ($_POST['setting_value'] ?? '');
        if ($settingKey !== '' && set_setting($settingKey, $newValue)) {
            log_audit((int) $admin['id'], 'SETTING_UPDATED', 'system_setting', null, "{$settingKey} => {$newValue}");
            header('Location: ' . url('admin/index.php?section=settings&notice=settings_updated'));
            exit;
        }
        header('Location: ' . url('admin/index.php?section=settings&notice=invalid'));
        exit;
    }

    header('Location: ' . url('admin/index.php?section=' . urlencode($section) . '&notice=invalid'));
    exit;
}

// Optional study edit mode in Repository tab
$editStudy = null;
if ($section === 'repository' && !empty($_GET['edit'])) {
    $editId = (int) $_GET['edit'];
    if ($editId > 0) {
        $eStmt = $pdo->prepare('SELECT * FROM studies WHERE id = ? LIMIT 1');
        $eStmt->execute([$editId]);
        $editStudy = $eStmt->fetch() ?: null;
    }
}

$totalStudies = (int) $pdo->query('SELECT COUNT(*) FROM studies')->fetchColumn();
$availablePdfs = (int) $pdo->query("SELECT COUNT(*) FROM studies WHERE file_status = 'available'")->fetchColumn();
$pendingRequests = (int) $pdo->query("SELECT COUNT(*) FROM download_requests WHERE status = 'pending'")->fetchColumn();
$approvedRequests = (int) $pdo->query("SELECT COUNT(*) FROM download_requests WHERE status = 'approved'")->fetchColumn();
$deniedRequests = (int) $pdo->query("SELECT COUNT(*) FROM download_requests WHERE status = 'denied'")->fetchColumn();
$activeUsers = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE account_status = 'active'")->fetchColumn();

$studies = ($section === 'repository')
    ? $pdo->query('SELECT * FROM studies ORDER BY id DESC')->fetchAll()
    : [];
$requests = ($section === 'overview' || $section === 'requests')
    ? $pdo->query(
        'SELECT dr.*, u.full_name, u.student_id, u.program FROM download_requests dr JOIN users u ON u.id = dr.user_id ORDER BY dr.id DESC'
    )->fetchAll()
    : [];
$usersList = ($isSuper && $section === 'users')
    ? $pdo->query('SELECT id, full_name, student_id, program, email, role, account_status, email_verified, created_at FROM users ORDER BY id DESC')->fetchAll()
    : [];
$pendingUsersCount = 0;
$suspendedUsersCount = 0;
foreach ($usersList as $ul) {
    if ($ul['account_status'] === 'pending') {
        $pendingUsersCount++;
    } elseif ($ul['account_status'] === 'suspended') {
        $suspendedUsersCount++;
    }
}
$settings = ($isSuper && $section === 'settings')
    ? $pdo->query('SELECT * FROM system_settings ORDER BY setting_key ASC')->fetchAll()
    : [];
$auditLogs = ($isSuper && $section === 'audit')
    ? $pdo->query(
        'SELECT a.*, u.full_name, u.email FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id ORDER BY a.id DESC LIMIT 100'
    )->fetchAll()
    : [];

$mailTransport = get_mailer_transport();
$smtpConfigured = $mailTransport !== 'none';

$sectionTitles = [
    'overview'   => 'Overview',
    'requests'   => 'Download Requests',
    'repository' => 'Repository & Upload',
    'users'      => 'User Management',
    'settings'   => 'System Settings',
    'audit'      => 'Security Audit Logs',
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="ScholarLocal Repository Administration Dashboard for PUP Institute of Technology.">
    <meta name="theme-color" content="#800000">
    <title>Administration · <?= e(APP_NAME) ?></title>
    <link rel="icon" type="image/svg+xml" href="<?= e(url('assets/images/favicon.svg')) ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Source+Sans+3:wght@400;500;600;700&family=Source+Serif+4:opsz,wght@8..60,600;8..60,700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= e(url('assets/css/style.css?v=' . APP_VERSION)) ?>">
</head>
<body>
<a class="skip-link" href="#main-content">Skip to main content</a>
<main class="admin-shell">
    <aside class="admin-sidebar">
        <a class="admin-brand" href="<?= e(url('index.php')) ?>">
            <img class="seal" src="<?= e(url('assets/images/scholarlocal-logo.png')) ?>" alt="ScholarLocal logo" width="48" height="48">
            <span>
                <strong>ScholarLocal</strong>
                <small>Repository Administration</small>
            </span>
        </a>
        <div class="access-badge">
            <?= $isSuper ? 'SUPER ADMINISTRATOR' : 'CONTENT ADMINISTRATOR' ?>
        </div>
        <nav class="admin-menu" aria-label="Administration">
            <a class="<?= $section === 'overview' ? 'active' : '' ?>" <?= $section === 'overview' ? 'aria-current="page"' : '' ?> href="<?= e(url('admin/index.php?section=overview')) ?>">Overview</a>
            <a class="<?= $section === 'requests' ? 'active' : '' ?>" <?= $section === 'requests' ? 'aria-current="page"' : '' ?> href="<?= e(url('admin/index.php?section=requests')) ?>">
                Download requests
                <?php if ($pendingRequests > 0): ?>
                    <span class="menu-count"><?= $pendingRequests ?></span>
                <?php endif; ?>
            </a>
            <a class="<?= $section === 'repository' ? 'active' : '' ?>" <?= $section === 'repository' ? 'aria-current="page"' : '' ?> href="<?= e(url('admin/index.php?section=repository')) ?>">Repository &amp; Upload</a>
            <?php if ($isSuper): ?>
                <a class="<?= $section === 'users' ? 'active' : '' ?>" <?= $section === 'users' ? 'aria-current="page"' : '' ?> href="<?= e(url('admin/index.php?section=users')) ?>">User management</a>
                <a class="<?= $section === 'settings' ? 'active' : '' ?>" <?= $section === 'settings' ? 'aria-current="page"' : '' ?> href="<?= e(url('admin/index.php?section=settings')) ?>">System settings</a>
                <a class="<?= $section === 'audit' ? 'active' : '' ?>" <?= $section === 'audit' ? 'aria-current="page"' : '' ?> href="<?= e(url('admin/index.php?section=audit')) ?>">Audit logs</a>
            <?php endif; ?>
        </nav>
        <a class="admin-signout" href="<?= e(url('logout.php?token=' . urlencode(csrf_token()))) ?>">Sign out</a>
    </aside>

    <section class="admin-content" id="main-content">
        <header class="admin-topbar">
            <div>
                <p class="eyebrow maroon"><?= $isSuper ? 'SYSTEM GOVERNANCE' : 'REPOSITORY MANAGEMENT' ?></p>
                <h1><?= e($sectionTitles[$section] ?? ucfirst($section)) ?></h1>
            </div>
            <div class="admin-profile">
                <span>
                    <strong><?= e($admin['full_name']) ?></strong>
                    <small><?= $isSuper ? 'Super Admin' : 'Content Admin' ?></small>
                </span>
                <div><?= e(strtoupper(substr($admin['full_name'], 0, 2))) ?></div>
            </div>
        </header>

        <?php if ($notice !== ''): ?>
            <div class="admin-notice <?= e($noticeType) ?>" role="status" aria-live="polite"><?= e($notice) ?></div>
        <?php endif; ?>

        <?php if ($section === 'overview'): ?>
            <div class="admin-welcome">
                <div>
                    <span><?= $isSuper ? 'Institute-wide access' : "Today's workspace" ?></span>
                    <h2><?= $isSuper ? 'Manage access with confidence.' : 'Keep PUP ITECH scholarship moving forward.' ?></h2>
                    <p>Review download requests, publish approved studies, and maintain the TF-IDF repository index.</p>
                </div>
                <a href="<?= e(url('admin/index.php?section=repository')) ?>">Add new study</a>
            </div>

            <div class="admin-stats">
                <article>
                    <span>Published studies</span>
                    <strong><?= $totalStudies ?></strong>
                    <small><?= $availablePdfs ?> with PDFs</small>
                </article>
                <article>
                    <span>Download requests</span>
                    <strong><?= $pendingRequests ?></strong>
                    <small>Awaiting review</small>
                </article>
                <article>
                    <span>Approved downloads</span>
                    <strong><?= $approvedRequests ?></strong>
                    <small>Granted access</small>
                </article>
                <article>
                    <span>Active accounts</span>
                    <strong><?= $activeUsers ?></strong>
                    <small>Verified PUP users</small>
                </article>
            </div>
        <?php endif; ?>

        <?php if ($section === 'overview' || $section === 'requests'): ?>
            <section class="admin-panel">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow maroon">CONTROLLED PDF ACCESS</p>
                        <h2>Download requests</h2>
                    </div>
                </div>
                <div class="detail-summary">
                    <article><strong><?= $pendingRequests ?></strong><span>Awaiting review</span></article>
                    <article><strong><?= $approvedRequests ?></strong><span>Approved requests</span></article>
                    <article><strong><?= $deniedRequests ?></strong><span>Denied requests</span></article>
                </div>
                <div class="admin-table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Requested document</th>
                                <th>Requester</th>
                                <th>Purpose &amp; Note</th>
                                <th>Requested</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($requests)): ?>
                                <tr><td class="empty-table" colspan="6">No PDF download requests have been submitted yet.</td></tr>
                            <?php else: ?>
                                <?php foreach ($requests as $req): ?>
                                    <tr>
                                        <td>
                                            <strong><?= e($req['study_title']) ?></strong>
                                            <small><?= e($req['program']) ?></small>
                                        </td>
                                        <td>
                                            <strong><?= e($req['full_name']) ?></strong>
                                            <small><?= e($req['student_id']) ?></small>
                                        </td>
                                        <td>
                                            <?= e($req['purpose']) ?>
                                            <?php if (!empty($req['review_note'])): ?>
                                                <small>Review note: <?= e($req['review_note']) ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= e(date('M j, Y g:i A', strtotime((string) $req['created_at']))) ?></td>
                                        <td><span class="status <?= e($req['status']) ?>"><?= e($req['status']) ?></span></td>
                                        <td>
                                            <form class="request-actions" method="post" action="<?= e(url('api/download-request.php')) ?>">
                                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                                <input type="hidden" name="action" value="review">
                                                <input type="hidden" name="request_id" value="<?= (int) $req['id'] ?>">
                                                <input type="hidden" name="return_section" value="<?= e($section) ?>">
                                                <?php if ($req['status'] === 'pending'): ?>
                                                    <input class="admin-inline-note" type="text" name="review_note" maxlength="255" placeholder="Optional note">
                                                    <button class="approve-action" type="submit" name="status" value="approved">Approve</button>
                                                    <button class="deny-action" type="submit" name="status" value="denied">Deny</button>
                                                <?php else: ?>
                                                    <button type="submit" name="status" value="pending">Reopen</button>
                                                <?php endif; ?>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($section === 'repository'): ?>
            <section class="admin-panel">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow maroon">AUTOMATED TF-IDF INDEXING</p>
                        <h2><?= $editStudy ? 'Edit research study' : 'Publish new research study' ?></h2>
                    </div>
                    <?php if ($editStudy): ?>
                        <a class="outline-button" href="<?= e(url('admin/index.php?section=repository')) ?>">Cancel edit</a>
                    <?php endif; ?>
                </div>
                <form class="admin-form-grid" id="adminStudyForm" method="post" action="<?= e(url('api/study-save.php')) ?>" enctype="multipart/form-data" data-extract-url="<?= e(url('api/extract-pdf.php')) ?>">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <?php if ($editStudy): ?>
                        <input type="hidden" name="study_id" value="<?= (int) $editStudy['id'] ?>">
                    <?php endif; ?>
                    <div class="full pdf-auto-extract-box">
                        <label for="pdfAutoExtractInput">
                            <strong>Full-Text PDF (Auto-Extract Metadata &amp; Tesseract OCR)</strong>
                            <small><?= $editStudy && !empty($editStudy['pdf_filename']) ? 'Leave empty to keep ' . e($editStudy['pdf_filename']) . ' — or upload a replacement PDF (max 20 MB)' : 'Upload a digital or scanned PDF (max 20 MB) to automatically run OCR and fill Title, Authors, Program, Year, Keywords, and Abstract. Manual entry serves as fallback.' ?></small>
                        </label>
                        <input id="pdfAutoExtractInput" name="pdf_file" type="file" accept="application/pdf">
                        <div class="pdf-extract-status" id="pdfExtractStatus" hidden role="status" aria-live="polite"></div>
                    </div>
                    <label class="full">
                        Study Title
                        <input name="title" type="text" maxlength="255" required value="<?= e($editStudy['title'] ?? '') ?>" placeholder="Full approved capstone or thesis title">
                    </label>
                    <label>
                        Authors
                        <input name="authors" type="text" maxlength="255" required value="<?= e($editStudy['authors'] ?? '') ?>" placeholder="Surname, First M., ...">
                    </label>
                    <label>
                        Diploma Program
                        <select name="program" required>
                            <?php foreach (ITECH_PROGRAMS as $code => $label): ?>
                                <option value="<?= e($code) ?>" <?= (($editStudy['program'] ?? '') === $code) ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>
                        Publication Year
                        <input name="year" type="number" min="1904" max="2100" value="<?= (int) ($editStudy['year'] ?? date('Y')) ?>" required>
                    </label>
                    <label>
                        Review Status
                        <select name="review_status">
                            <?php $curStatus = (string) ($editStudy['review_status'] ?? 'approved'); ?>
                            <option value="approved" <?= $curStatus === 'approved' ? 'selected' : '' ?>>Approved (Public)</option>
                            <option value="pending" <?= $curStatus === 'pending' ? 'selected' : '' ?>>Pending Review</option>
                            <option value="revision" <?= $curStatus === 'revision' ? 'selected' : '' ?>>Needs Revision</option>
                        </select>
                    </label>
                    <label class="full">
                        Keywords (comma-separated)
                        <input name="keywords" type="text" maxlength="500" value="<?= e($editStudy['keywords'] ?? '') ?>" placeholder="TF-IDF, IoT, Machine Learning">
                    </label>
                    <label class="full">
                        Abstract
                        <textarea name="abstract" required placeholder="Enter the study abstract for TF-IDF indexing and preview..."><?= e($editStudy['abstract'] ?? '') ?></textarea>
                    </label>
                    <div class="full">
                        <button class="save-settings" type="submit"><?= $editStudy ? 'Save Changes & Re-Index' : 'Publish & Index Study' ?></button>
                    </div>
                </form>
            </section>

            <section class="admin-panel">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow maroon">PUBLISHED COLLECTION</p>
                        <h2>Repository records (<?= count($studies) ?>)</h2>
                    </div>
                    <form method="post" action="<?= e(url('api/study-action.php')) ?>">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="recalculate_idf">
                        <button class="outline-button" type="submit">Recalculate Global IDF</button>
                    </form>
                </div>
                <div class="admin-table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Repository record</th>
                                <th>Program</th>
                                <th>Year</th>
                                <th>Review</th>
                                <th>File</th>
                                <th>Views</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($studies as $s): ?>
                                <tr>
                                    <td>
                                        <strong><a href="<?= e(url('study.php?id=' . (int) $s['id'])) ?>"><?= e($s['title']) ?></a></strong>
                                        <small><?= e($s['authors']) ?></small>
                                    </td>
                                    <td><?= e($s['program']) ?></td>
                                    <td><?= (int) $s['year'] ?></td>
                                    <td><span class="status <?= e($s['review_status']) ?>"><?= e($s['review_status']) ?></span></td>
                                    <td><span class="status <?= e($s['file_status']) ?>"><?= e($s['file_status']) ?></span><?php if (!empty($s['extraction_method']) && $s['file_status'] === 'available'): ?> <small><?= e(strtoupper((string) $s['extraction_method'])) ?></small><?php endif; ?></td>
                                    <td><?= (int) $s['view_count'] ?></td>
                                    <td>
                                        <div class="request-actions">
                                            <a class="table-link-btn" href="<?= e(url('admin/index.php?section=repository&edit=' . (int) $s['id'])) ?>">Edit</a>
                                            <?php if ($s['review_status'] !== 'approved'): ?>
                                                <form method="post" action="<?= e(url('api/study-action.php')) ?>">
                                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                                    <input type="hidden" name="action" value="set_status">
                                                    <input type="hidden" name="study_id" value="<?= (int) $s['id'] ?>">
                                                    <input type="hidden" name="review_status" value="approved">
                                                    <button class="approve-action" type="submit">Approve</button>
                                                </form>
                                            <?php endif; ?>
                                            <form method="post" action="<?= e(url('api/study-action.php')) ?>" data-confirm="Delete this study and any attached PDF?">
                                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="study_id" value="<?= (int) $s['id'] ?>">
                                                <button class="deny-action" type="submit">Delete</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($isSuper && $section === 'users'): ?>
            <section class="admin-panel">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow maroon">ACCOUNT DIRECTORY</p>
                        <h2>Institute user &amp; staff accounts (<?= count($usersList) ?>)</h2>
                    </div>
                </div>
                <div class="detail-summary">
                    <article><strong><?= $activeUsers ?></strong><span>Active accounts</span></article>
                    <article><strong><?= $pendingUsersCount ?></strong><span>Pending verification</span></article>
                    <article><strong><?= $suspendedUsersCount ?></strong><span>Suspended</span></article>
                </div>
                <div class="admin-table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>User</th>
                                <th>Account ID</th>
                                <th>Program</th>
                                <th>Role</th>
                                <th>Verification</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($usersList as $u): ?>
                                <?php $isVerified = (int) ($u['email_verified'] ?? 0) === 1; ?>
                                <tr>
                                    <td>
                                        <strong><?= e($u['full_name']) ?></strong>
                                        <small><?= e($u['email']) ?></small>
                                    </td>
                                    <td><?= e($u['student_id']) ?></td>
                                    <td><?= e($u['program']) ?></td>
                                    <td><?= e(ucfirst(str_replace('_', ' ', $u['role']))) ?></td>
                                    <td><span class="status <?= $isVerified ? 'approved' : 'pending' ?>"><?= $isVerified ? 'verified' : 'unverified' ?></span></td>
                                    <td><span class="status <?= e($u['account_status']) ?>"><?= e($u['account_status']) ?></span></td>
                                    <td>
                                        <?php if ((int) $u['id'] === (int) $admin['id']): ?>
                                            <span>Current</span>
                                        <?php elseif ($u['role'] === 'super_admin'): ?>
                                            <span>Protected</span>
                                        <?php else: ?>
                                            <div class="request-actions">
                                                <form method="post" action="<?= e(url('admin/index.php?section=users')) ?>">
                                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                                    <input type="hidden" name="action" value="toggle_user">
                                                    <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
                                                    <input type="hidden" name="account_status" value="<?= $u['account_status'] === 'active' ? 'suspended' : 'active' ?>">
                                                    <button class="<?= $u['account_status'] === 'active' ? 'deny-action' : 'approve-action' ?>" type="submit"><?= $u['account_status'] === 'active' ? 'Suspend' : 'Activate' ?></button>
                                                </form>
                                                <form method="post" action="<?= e(url('admin/index.php?section=users')) ?>" data-confirm="Permanently delete <?= e($u['full_name']) ?> (<?= e($u['email']) ?>) from the database? Their name, email, student ID, password, and download requests will be removed so they can register again as new.">
                                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                                    <input type="hidden" name="action" value="delete_user">
                                                    <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
                                                    <button class="deny-action" type="submit">Delete</button>
                                                </form>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($isSuper && $section === 'settings'): ?>
            <section class="admin-panel">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow maroon">REPOSITORY CONFIGURATION</p>
                        <h2>System settings</h2>
                    </div>
                </div>
                <div class="smtp-status-banner <?= $smtpConfigured ? 'ok' : 'warn' ?>" role="status">
                    <?php if ($mailTransport === 'webhook'): ?>
                        <strong>Email Delivery: Configured (Gmail HTTPS Webhook)</strong> — 6-digit OTP email verification is ready for live registration.
                    <?php elseif ($mailTransport === 'smtp'): ?>
                        <strong>Email Delivery: Configured (SMTP)</strong> — 6-digit OTP email verification is ready for live registration.
                    <?php else: ?>
                        <strong>Email Delivery: Not Configured</strong> — Set <code>MAIL_WEBHOOK_URL</code> &amp; <code>MAIL_WEBHOOK_SECRET</code> (recommended on Render) or <code>MAIL_HOST</code>, <code>MAIL_PORT</code>, <code>MAIL_USERNAME</code>, <code>MAIL_PASSWORD</code>, and <code>MAIL_FROM_ADDRESS</code> in Environment Variables (or disable <em>Email Verification Required</em> below for testing).
                    <?php endif; ?>
                </div>
                <div class="settings-list">
                    <?php foreach ($settings as $set): ?>
                        <?php $isEnabled = strtolower((string) $set['setting_value']) === 'enabled'; ?>
                        <div class="setting-row">
                            <div>
                                <strong><?= e(ucwords(str_replace('_', ' ', $set['setting_key']))) ?></strong>
                                <small><?= e($set['description']) ?></small>
                            </div>
                            <form class="setting-toggle-form" method="post" action="<?= e(url('admin/index.php?section=settings')) ?>">
                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                <input type="hidden" name="action" value="toggle_setting">
                                <input type="hidden" name="setting_key" value="<?= e($set['setting_key']) ?>">
                                <input type="hidden" name="setting_value" value="<?= $isEnabled ? 'disabled' : 'enabled' ?>">
                                <span class="status <?= $isEnabled ? 'enabled' : 'suspended' ?>"><?= e($set['setting_value']) ?></span>
                                <button class="<?= $isEnabled ? 'deny-action' : 'approve-action' ?>" type="submit">
                                    <?= $isEnabled ? 'Disable' : 'Enable' ?>
                                </button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($isSuper && $section === 'audit'): ?>
            <section class="admin-panel">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow maroon">RBAC &amp; SECURITY TELEMETRY</p>
                        <h2>Recent audit logs (last 100 events)</h2>
                    </div>
                </div>
                <div class="admin-table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Timestamp</th>
                                <th>Actor</th>
                                <th>Action</th>
                                <th>Target</th>
                                <th>Details</th>
                                <th>IP</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($auditLogs)): ?>
                                <tr><td class="empty-table" colspan="6">No audit events recorded yet.</td></tr>
                            <?php else: ?>
                                <?php foreach ($auditLogs as $log): ?>
                                    <tr>
                                        <td><?= e(date('M j, Y g:i A', strtotime((string) $log['created_at']))) ?></td>
                                        <td>
                                            <strong><?= e($log['full_name'] ?: 'System / Deleted User') ?></strong>
                                            <?php if (!empty($log['email'])): ?><small><?= e($log['email']) ?></small><?php endif; ?>
                                        </td>
                                        <td><span class="status"><?= e($log['action']) ?></span></td>
                                        <td><?= e($log['target_type'] . ($log['target_id'] ? ' #' . $log['target_id'] : '')) ?></td>
                                        <td><?= e($log['details']) ?></td>
                                        <td><?= e($log['ip_address']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endif; ?>
    </section>
</main>
<script src="<?= e(url('assets/js/app.js?v=' . APP_VERSION)) ?>" defer></script>
</body>
</html>