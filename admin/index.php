<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/mailer.php';
require_once dirname(__DIR__) . '/includes/pdf_parser.php';

scholarlocal_send_no_cache_headers();

$admin = require_admin();
$isSuper = is_super_admin($admin);
$pdo = get_db();

$section = (string) ($_GET['section'] ?? 'overview');
$allowedSections = $isSuper
    ? ['overview', 'requests', 'repository', 'users', 'settings', 'audit']
    : ['overview', 'requests', 'repository', 'audit'];
if (!in_array($section, $allowedSections, true)) {
    $section = 'overview';
}

$notice = '';
$noticeType = 'info';
if (isset($_GET['notice'])) {
    $map = [
        'updated'            => ['Download request status updated.', 'info'],
        'saved'              => ['Research study saved and indexed for full-document TF-IDF search.', 'info'],
        'study_updated'      => ['Research study updated and re-indexed.', 'info'],
        'status_updated'     => ['Study review status updated.', 'info'],
        'deleted'            => ['Research study and attached file removed.', 'info'],
        'idf_recalculated'   => ['Global corpus full-text extraction and TF-IDF/IDF statistics recalculated.', 'info'],
        'user_created'       => ['New user account created and activated.', 'info'],
        'user_exists'        => ['An account with that institutional email or ID already exists.', 'error'],
        'user_invalid'       => ['Please complete all required account fields with a valid PUP institutional email and password (8+ characters).', 'error'],
        'user_updated'       => ['User account status updated.', 'info'],
        'user_deleted'       => ['User account permanently deleted from the database. They can now register again as a new user.', 'info'],
        'user_delete_denied' => ['Cannot delete your own account, a missing account, or another Super Admin.', 'error'],
        'user_delete_failed' => ['Could not delete the user account due to a database error. Please try again.', 'error'],
        'user_action_denied' => ['Cannot modify your own account or another Super Admin.', 'error'],
        'settings_updated'   => ['System setting updated.', 'info'],
        'csrf_invalid'       => ['Your session expired. Please try that action again.', 'error'],
        'forbidden'          => ['Super Admin privileges are required for this action.', 'error'],
        'invalid'            => ['Please complete all required fields.', 'error'],
        'pdf_invalid'        => ['Uploaded file is not a valid PDF document.', 'error'],
        'pdf_too_large'      => ['Uploaded PDF exceeds the 20 MB maximum file size.', 'error'],
        'profile_req_approved' => ['Profile correction request approved and user record updated.', 'info'],
        'profile_req_denied'   => ['Profile correction request denied.', 'info'],
        'profile_id_conflict'  => ['Cannot approve request: the requested Student/Employee ID is already in use by another account.', 'error'],
    ];
    if (isset($map[(string) $_GET['notice']])) {
        [$notice, $noticeType] = $map[(string) $_GET['notice']];
    }
}

// Handle Super Admin POST actions (create account, system settings toggle)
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

    if ($postAction === 'create_user') {
        $firstName = trim((string) ($_POST['first_name'] ?? ''));
        $middleName = trim((string) ($_POST['middle_name'] ?? ''));
        $lastName = trim((string) ($_POST['last_name'] ?? ''));
        $studentId = strtoupper(trim((string) ($_POST['student_id'] ?? '')));
        $program = (string) ($_POST['program'] ?? 'STAFF');
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        $role = (string) ($_POST['role'] ?? 'student');

        $allowedRoles = ['student', 'faculty', 'admin', 'super_admin'];
        $allowedPrograms = array_merge(array_keys(ITECH_PROGRAMS), ['STAFF']);

        if (
            mb_strlen($firstName) < 2
            || mb_strlen($lastName) < 2
            || mb_strlen($firstName) > 60
            || mb_strlen($middleName) > 60
            || mb_strlen($lastName) > 60
            || mb_strlen($studentId) < 4
            || mb_strlen($studentId) > 40
            || !in_array($program, $allowedPrograms, true)
            || !in_array($role, $allowedRoles, true)
            || !is_valid_pup_email($email)
            || strlen($email) > 160
            || strlen($password) < 8
            || trim($password) === ''
            || strlen($password) > 72
        ) {
            header('Location: ' . url('admin/index.php?section=users&notice=user_invalid'));
            exit;
        }

        $dup = $pdo->prepare('SELECT id FROM users WHERE email = ? OR secondary_email = ? OR student_id = ? LIMIT 1');
        $dup->execute([$email, $email, $studentId]);
        if ($dup->fetch()) {
            header('Location: ' . url('admin/index.php?section=users&notice=user_exists'));
            exit;
        }

        $fullName = format_full_name($firstName, $middleName, $lastName);
        $hash = password_hash($password, PASSWORD_BCRYPT);

        try {
            $ins = $pdo->prepare(
                'INSERT INTO users (first_name, middle_name, last_name, full_name, student_id, program, email, password_hash, role, account_status, email_verified)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, \'active\', 1)'
            );
            $ins->execute([$firstName, $middleName, $lastName, $fullName, $studentId, $program, $email, $hash, $role]);
            $newId = (int) $pdo->lastInsertId();
            log_audit(
                (int) $admin['id'],
                'ADMIN_USER_CREATED',
                'user',
                $newId,
                sprintf('Created %s account: %s (%s)', role_label($role), $fullName, $email)
            );
            header('Location: ' . url('admin/index.php?section=users&notice=user_created'));
            exit;
        } catch (Throwable $ex) {
            error_log('[ScholarLocal Create User Error] ' . $ex->getMessage());
            header('Location: ' . url('admin/index.php?section=users&notice=user_exists'));
            exit;
        }
    }

    if ($postAction === 'toggle_setting') {
        $settingKey = trim((string) ($_POST['setting_key'] ?? ''));
        $newValue = (string) ($_POST['setting_value'] ?? '');
        if ($settingKey !== '' && $settingKey !== 'schema_version' && set_setting($settingKey, $newValue)) {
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
$pendingProfileRequestsCount = $isSuper
    ? (int) $pdo->query("SELECT COUNT(*) FROM profile_change_requests WHERE status = 'pending'")->fetchColumn()
    : 0;
$profileChangeRequests = ($isSuper && $section === 'users')
    ? $pdo->query(
        "SELECT pr.*, u.full_name AS current_full_name, u.student_id AS current_student_id, u.program AS current_program, u.email AS user_email
         FROM profile_change_requests pr
         JOIN users u ON u.id = pr.user_id
         ORDER BY CASE WHEN pr.status = 'pending' THEN 0 ELSE 1 END, pr.id DESC
         LIMIT 50"
    )->fetchAll()
    : [];

// Exclude multi-megabyte extracted_text from listing queries to prevent OOM on Render
$studies = ($section === 'repository')
    ? $pdo->query('SELECT id, slug, title, authors, year, program, keywords, extraction_method, pdf_filename, file_status, review_status, view_count, created_at, updated_at FROM studies ORDER BY id DESC')->fetchAll()
    : [];
$requests = ($section === 'overview' || $section === 'requests')
    ? $pdo->query(
        'SELECT dr.*, u.full_name, u.student_id, u.program AS requester_program, COALESCE(s.program, u.program) AS study_program
         FROM download_requests dr
         JOIN users u ON u.id = dr.user_id
         LEFT JOIN studies s ON s.id = dr.study_id
         ORDER BY dr.id DESC'
    )->fetchAll()
    : [];
$usersList = ($isSuper && $section === 'users')
    ? $pdo->query('SELECT id, full_name, student_id, program, email, secondary_email, role, account_status, email_verified, created_at FROM users ORDER BY id DESC')->fetchAll()
    : [];

$userRiskMap = [];
$pendingUsersCount = 0;
$suspendedUsersCount = 0;
$flaggedUsersCount = 0;
if (!empty($usersList)) {
    $userIds = array_map(static fn(array $u): int => (int) $u['id'], $usersList);
    $userRiskMap = batch_user_risk_summaries($pdo, $userIds);
    foreach ($usersList as $ul) {
        if ($ul['account_status'] === 'pending') {
            $pendingUsersCount++;
        } elseif ($ul['account_status'] === 'suspended') {
            $suspendedUsersCount++;
        }
        $risk = $userRiskMap[(int) $ul['id']]['risk_level'] ?? 'normal';
        if ($risk !== 'normal') {
            $flaggedUsersCount++;
        }
    }
}

$settings = ($isSuper && $section === 'settings')
    ? $pdo->query("SELECT * FROM system_settings WHERE setting_key != 'schema_version' ORDER BY setting_key ASC")->fetchAll()
    : [];
$auditLogs = [];
if ($section === 'audit') {
    if ($isSuper) {
        $auditLogs = $pdo->query(
            'SELECT a.*, u.full_name, u.email FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id ORDER BY a.id DESC LIMIT 100'
        )->fetchAll();
        if (!empty($auditLogs)) {
            scholarlocal_enrich_log_locations($pdo, $auditLogs, 4);
        }
    } else {
        $auditLogs = $pdo->query(
            "SELECT a.*, u.full_name, u.email
             FROM audit_logs a
             LEFT JOIN users u ON u.id = a.user_id
             WHERE a.target_type IN ('study', 'download_request')
             ORDER BY a.id DESC LIMIT 100"
        )->fetchAll();
    }
}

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
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="description" content="ScholarLocal Repository Administration Dashboard for PUP Institute of Technology.">
    <meta name="theme-color" content="#800000">
    <title>Administration · <?= e(APP_NAME) ?></title>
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
        <div class="access-badge">
            <?= $isSuper ? 'SUPER ADMINISTRATOR' : 'LIBRARIAN' ?>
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
                <a class="<?= $section === 'users' ? 'active' : '' ?>" <?= $section === 'users' ? 'aria-current="page"' : '' ?> href="<?= e(url('admin/index.php?section=users')) ?>">
                    User management
                    <?php if ($pendingProfileRequestsCount > 0): ?>
                        <span class="menu-count"><?= $pendingProfileRequestsCount ?></span>
                    <?php endif; ?>
                </a>
                <a class="<?= $section === 'settings' ? 'active' : '' ?>" <?= $section === 'settings' ? 'aria-current="page"' : '' ?> href="<?= e(url('admin/index.php?section=settings')) ?>">System settings</a>
            <?php endif; ?>
            <a class="<?= $section === 'audit' ? 'active' : '' ?>" <?= $section === 'audit' ? 'aria-current="page"' : '' ?> href="<?= e(url('admin/index.php?section=audit')) ?>">Audit logs</a>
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
                    <p class="eyebrow maroon"><?= $isSuper ? 'SYSTEM GOVERNANCE' : 'LIBRARIAN WORKSPACE' ?></p>
                    <h1><?= e($sectionTitles[$section] ?? ucfirst($section)) ?></h1>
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

        <?php if ($section === 'overview'): ?>
            <div class="admin-welcome">
                <div>
                    <span><?= $isSuper ? 'Institute-wide governance' : "Librarian workspace" ?></span>
                    <h2><?= $isSuper ? 'Manage access with confidence.' : 'Keep PUP ITECH scholarship moving forward.' ?></h2>
                    <p>Review download requests, publish approved studies, and maintain the full-document TF-IDF repository index.</p>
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
                <div class="admin-table-wrap" tabindex="0" role="region" aria-label="Download requests">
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
                                            <small><?= e($req['study_program'] ?? $req['requester_program'] ?? '') ?></small>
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
                                        <td><?= e(scholarlocal_format_manila((string) $req['created_at'], 'M j, Y g:i A')) ?></td>
                                        <td><span class="status <?= e($req['status']) ?>"><?= e($req['status']) ?></span></td>
                                        <td>
                                            <form class="request-actions" method="post" action="<?= e(url('api/download-request.php')) ?>">
                                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                                <input type="hidden" name="action" value="review">
                                                <input type="hidden" name="request_id" value="<?= (int) $req['id'] ?>">
                                                <input type="hidden" name="return_section" value="<?= e($section) ?>">
                                                <?php if ($req['status'] === 'pending'): ?>
                                                    <input class="admin-inline-note" type="text" name="review_note" maxlength="255" placeholder="Optional note" aria-label="Optional review note">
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
                        <p class="eyebrow maroon">FULL-DOCUMENT TF-IDF INDEXING</p>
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
                    <input type="hidden" name="extract_token" id="extractTokenInput" value="">
                    <div class="full pdf-auto-extract-box">
                        <label for="pdfAutoExtractInput">
                            <strong>Full-Text PDF (All-Pages Auto-Extract &amp; Tesseract OCR)</strong>
                            <small><?= $editStudy && !empty($editStudy['pdf_filename']) ? 'Leave empty to keep ' . e($editStudy['pdf_filename']) . ' — or upload a replacement PDF (max 20 MB)' : 'Upload a digital or scanned PDF (max 20 MB). The entire document text is indexed so names and terms anywhere inside the PDF are searchable.' ?></small>
                        </label>
                        <input id="pdfAutoExtractInput" name="pdf_file" type="file" accept="application/pdf">
                        <div class="pdf-extract-status" id="pdfExtractStatus" hidden role="status" aria-live="polite"></div>
                    </div>
                    <label class="full">
                        Study Title
                        <input name="title" type="text" maxlength="255" required value="<?= e($editStudy['title'] ?? '') ?>" placeholder="Full approved capstone or thesis title">
                    </label>
                    <?php
                    $editAuthorsList = !empty($editStudy['authors'])
                        ? pdf_split_authors_string((string) $editStudy['authors'])
                        : [];
                    if (empty($editAuthorsList)) {
                        $editAuthorsList = [''];
                    }
                    ?>
                    <div class="full authors-field-group" id="authorsFieldGroup">
                        <div class="authors-field-head">
                            <span class="field-group-label">Authors <small id="authorsCountBadge">(<?= count(array_filter($editAuthorsList)) ?: 1 ?>)</small></span>
                            <button type="button" class="outline-button authors-add-btn" id="addAuthorBtn">+ Add Author</button>
                        </div>
                        <div class="authors-list" id="authorsList">
                            <?php foreach ($editAuthorsList as $aIdx => $aVal): ?>
                                <div class="author-input-row">
                                    <span class="author-index" aria-hidden="true"><?= $aIdx + 1 ?></span>
                                    <input name="authors[]" type="text" maxlength="120" required value="<?= e($aVal) ?>" placeholder="Author <?= $aIdx + 1 ?> (e.g., Dela Cruz, Juan M.)" aria-label="Author <?= $aIdx + 1 ?>">
                                    <button type="button" class="author-remove-btn" aria-label="Remove author" title="Remove author">&times;</button>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <small class="field-help-note">Uploading a PDF automatically creates one text field per detected author. You can also add or remove authors manually.</small>
                    </div>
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
                        <button class="save-settings" type="submit" data-loading-label="<?= $editStudy ? 'Saving & re-indexing study...' : 'Publishing & indexing study...' ?>"><?= $editStudy ? 'Save Changes & Re-Index' : 'Publish & Index Study' ?></button>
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
                        <button class="outline-button" type="submit" data-loading-label="Re-indexing full PDFs &amp; global IDF...">Re-Index Full PDFs &amp; Global IDF</button>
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
            <!-- Create Account inside Super Admin -->
            <section class="admin-panel">
                <details class="collapsible-panel">
                    <summary class="panel-heading collapsible-summary">
                        <div>
                            <p class="eyebrow maroon">PROVISION ACCOUNT</p>
                            <h2>Create new user, Librarian, or Super Admin</h2>
                        </div>
                        <span class="outline-button">+ Create Account</span>
                    </summary>
                    <form class="admin-form-grid" method="post" action="<?= e(url('admin/index.php?section=users')) ?>" style="margin-top:16px;">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="create_user">

                        <label>
                            First Name
                            <input name="first_name" type="text" maxlength="60" required placeholder="Juan">
                        </label>
                        <label>
                            Middle Name (optional)
                            <input name="middle_name" type="text" maxlength="60" placeholder="Mendoza">
                        </label>
                        <label>
                            Last Name
                            <input name="last_name" type="text" maxlength="60" required placeholder="Dela Cruz">
                        </label>
                        <label>
                            Account Role
                            <select name="role" required>
                                <option value="student">Student</option>
                                <option value="faculty">Faculty</option>
                                <option value="admin">Librarian</option>
                                <option value="super_admin">Super Admin</option>
                            </select>
                        </label>
                        <label>
                            Student / Employee ID
                            <input name="student_id" type="text" maxlength="40" required placeholder="2026-00001-MN-0 or LIB-0003">
                        </label>
                        <label>
                            Program / Unit
                            <select name="program" required>
                                <option value="STAFF">Library / Repository Office</option>
                                <?php foreach (ITECH_PROGRAMS as $code => $label): ?>
                                    <option value="<?= e($code) ?>"><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>
                            PUP Institutional Email
                            <input name="email" type="email" maxlength="160" required placeholder="name@pup.edu.ph or @iskolarngbayan.pup.edu.ph">
                        </label>
                        <label>
                            Temporary Password
                            <input name="password" type="password" minlength="8" required placeholder="At least 8 characters">
                        </label>
                        <div class="full">
                            <button class="save-settings" type="submit">Create &amp; Activate Account</button>
                        </div>
                    </form>
                </details>
            </section>

            <!-- Student / Faculty Profile Correction Requests -->
            <section class="admin-panel">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow maroon">PROFILE CORRECTION QUEUE</p>
                        <h2>Profile &amp; name correction requests (<?= $pendingProfileRequestsCount ?> pending)</h2>
                    </div>
                </div>
                <div class="admin-table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Account</th>
                                <th>Current Details</th>
                                <th>Requested Changes</th>
                                <th>Reason</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($profileChangeRequests)): ?>
                                <tr><td class="empty-table" colspan="6">No profile correction requests have been submitted yet.</td></tr>
                            <?php else: ?>
                                <?php foreach ($profileChangeRequests as $pr): ?>
                                    <?php $reqFull = format_full_name((string) $pr['requested_first_name'], (string) $pr['requested_middle_name'], (string) $pr['requested_last_name']); ?>
                                    <tr>
                                        <td>
                                            <strong><a class="user-inspect-link" href="<?= e(url('admin/user-activity.php?id=' . (int) $pr['user_id'])) ?>"><?= e((string) $pr['current_full_name']) ?></a></strong>
                                            <small><?= e((string) $pr['user_email']) ?></small>
                                        </td>
                                        <td>
                                            <strong><?= e((string) $pr['current_full_name']) ?></strong>
                                            <small><?= e((string) $pr['current_student_id']) ?> &middot; <?= e((string) $pr['current_program']) ?></small>
                                        </td>
                                        <td>
                                            <strong><?= e($reqFull) ?></strong>
                                            <small><?= e((string) $pr['requested_student_id']) ?> &middot; <?= e((string) $pr['requested_program']) ?></small>
                                        </td>
                                        <td>
                                            <?= e((string) $pr['reason']) ?>
                                            <?php if (!empty($pr['review_note'])): ?>
                                                <small>Review note: <?= e((string) $pr['review_note']) ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td><span class="status <?= e((string) $pr['status']) ?>"><?= e((string) $pr['status']) ?></span></td>
                                        <td>
                                            <?php if ($pr['status'] === 'pending'): ?>
                                                <form class="request-actions" method="post" action="<?= e(url('api/profile-change-request.php')) ?>">
                                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                                    <input type="hidden" name="action" value="review">
                                                    <input type="hidden" name="request_id" value="<?= (int) $pr['id'] ?>">
                                                    <input class="admin-inline-note" type="text" name="review_note" maxlength="255" placeholder="Optional note" aria-label="Optional profile review note">
                                                    <button class="approve-action" type="submit" name="decision" value="approved">Approve &amp; Apply</button>
                                                    <button class="deny-action" type="submit" name="decision" value="denied">Deny</button>
                                                </form>
                                            <?php else: ?>
                                                <a class="table-link-btn" href="<?= e(url('admin/user-activity.php?id=' . (int) $pr['user_id'])) ?>">View Profile</a>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- Users Directory (Click user to view Activity Log, Unusual Activity Detection, Role Editor & Actions) -->
            <section class="admin-panel">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow maroon">ACCOUNT DIRECTORY</p>
                        <h2>Users, Librarians &amp; Admins (<?= count($usersList) ?>)</h2>
                    </div>
                </div>
                <p class="settings-help-copy" style="margin-bottom:16px;">
                    Select any account below to inspect their <strong>Activity Log</strong> (IP address, location, device info, timestamps), review <strong>Unusual Activity Alerts</strong>, edit their role with a reason, or suspend/delete the account.
                </p>
                <div class="detail-summary detail-summary-4">
                    <article><strong><?= $activeUsers ?></strong><span>Active accounts</span></article>
                    <article><strong><?= $pendingUsersCount ?></strong><span>Pending verification</span></article>
                    <article><strong><?= $suspendedUsersCount ?></strong><span>Suspended</span></article>
                    <article><strong><?= $flaggedUsersCount ?></strong><span>Activity alerts</span></article>
                </div>
                <div class="admin-table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>User</th>
                                <th>Account ID</th>
                                <th>Program</th>
                                <th>Role</th>
                                <th>Status</th>
                                <th>Activity Health</th>
                                <th>Manage</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($usersList as $u): ?>
                                <?php
                                $uid = (int) $u['id'];
                                $isVerified = (int) ($u['email_verified'] ?? 0) === 1;
                                $riskInfo = $userRiskMap[$uid] ?? ['risk_level' => 'normal', 'alert_count' => 0];
                                $riskLevel = $riskInfo['risk_level'];
                                $activityUrl = url('admin/user-activity.php?id=' . $uid);
                                ?>
                                <tr class="clickable-user-row">
                                    <td>
                                        <strong>
                                            <a class="user-inspect-link" href="<?= e($activityUrl) ?>"><?= e($u['full_name']) ?></a>
                                        </strong>
                                        <small><?= e($u['email']) ?></small>
                                    </td>
                                    <td><?= e($u['student_id']) ?></td>
                                    <td><?= e($u['program'] === 'STAFF' ? 'Library / Office' : $u['program']) ?></td>
                                    <td><span class="role-pill role-<?= e($u['role']) ?>"><?= e(role_label($u['role'])) ?></span></td>
                                    <td>
                                        <span class="status <?= e($u['account_status']) ?>"><?= e($u['account_status']) ?></span>
                                        <?php if (!$isVerified): ?>
                                            <small>Unverified email</small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($riskLevel === 'suspicious'): ?>
                                            <span class="status risk-suspicious">Suspicious (<?= (int) $riskInfo['alert_count'] ?>)</span>
                                        <?php elseif ($riskLevel === 'advisory'): ?>
                                            <span class="status risk-advisory">Advisory (<?= (int) $riskInfo['alert_count'] ?>)</span>
                                        <?php else: ?>
                                            <span class="status approved">Normal</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <a class="table-link-btn" href="<?= e($activityUrl) ?>">Activity &amp; Actions &rsaquo;</a>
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
                        <strong>Email Delivery: Configured (Gmail HTTPS Webhook)</strong> — 6-digit OTP verification, password recovery, and Account Settings OTPs are active.
                    <?php elseif ($mailTransport === 'smtp'): ?>
                        <strong>Email Delivery: Configured (SMTP)</strong> — 6-digit OTP verification, password recovery, and Account Settings OTPs are active.
                    <?php else: ?>
                        <strong>Email Delivery: Not Configured</strong> — Set <code>MAIL_WEBHOOK_URL</code> &amp; <code>MAIL_WEBHOOK_SECRET</code> (recommended on Render) or <code>MAIL_HOST</code>, <code>MAIL_PORT</code>, <code>MAIL_USERNAME</code>, <code>MAIL_PASSWORD</code>, and <code>MAIL_FROM_ADDRESS</code> in Environment Variables.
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

        <?php if ($section === 'audit'): ?>
            <section class="admin-panel">
                <div class="panel-heading">
                    <div>
                        <p class="eyebrow maroon">RBAC &amp; SECURITY TELEMETRY</p>
                        <h2>Recent audit logs (last 100 events)</h2>
                    </div>
                    <form class="audit-export-bar" method="get" action="<?= e(url('api/export-audit.php')) ?>" data-download-form="1">
                        <label class="audit-date-field">
                            <span>From</span>
                            <input type="date" name="date_from" aria-label="Export from date">
                        </label>
                        <label class="audit-date-field">
                            <span>To</span>
                            <input type="date" name="date_to" aria-label="Export to date">
                        </label>
                        <button class="save-settings audit-export-btn" type="submit">
                            <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3v12m-5-5 5 5 5-5M5 21h14"/></svg>
                            Export to Excel (.xlsx)
                        </button>
                    </form>
                </div>
                <div class="admin-table-wrap" tabindex="0" role="region" aria-label="Audit logs">
                    <table>
                        <thead>
                            <tr>
                                <th>Timestamp</th>
                                <th>Actor</th>
                                <th>Action</th>
                                <th>Details</th>
                                <th>IP &amp; Location</th>
                                <th>Device</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($auditLogs)): ?>
                                <tr><td class="empty-table" colspan="6">No audit events recorded yet.</td></tr>
                            <?php else: ?>
                                <?php foreach ($auditLogs as $log): ?>
                                    <tr>
                                        <td><?= e(scholarlocal_format_manila((string) $log['created_at'], 'M j, Y g:i A')) ?></td>
                                        <td>
                                            <?php if (!empty($log['user_id']) && $isSuper): ?>
                                                <strong><a class="user-inspect-link" href="<?= e(url('admin/user-activity.php?id=' . (int) $log['user_id'])) ?>"><?= e($log['full_name'] ?: 'User #' . (int) $log['user_id']) ?></a></strong>
                                            <?php elseif (!empty($log['user_id'])): ?>
                                                <strong><?= e($log['full_name'] ?: 'User #' . (int) $log['user_id']) ?></strong>
                                            <?php else: ?>
                                                <strong>System / Deleted User</strong>
                                            <?php endif; ?>
                                            <?php if (!empty($log['email'])): ?><small><?= e($isSuper ? (string) $log['email'] : mask_email((string) $log['email'])) ?></small><?php endif; ?>
                                        </td>
                                        <td><span class="status"><?= e($log['action']) ?></span></td>
                                        <td>
                                            <?= e($log['details']) ?>
                                            <?php if (!empty($log['target_type'])): ?>
                                                <small><?= e($log['target_type'] . ($log['target_id'] ? ' #' . $log['target_id'] : '')) ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($isSuper): ?>
                                                <strong><?= e($log['ip_address']) ?></strong>
                                                <small><?= e($log['location'] ?? 'Unknown') ?></small>
                                            <?php else: ?>
                                                <small>Restricted</small>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= $isSuper ? e($log['device_info'] ?? 'Unknown Device') : 'Restricted' ?></td>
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

<!-- Native-app mobile bottom navigation bar for Admin Panel -->
<nav class="mobile-bottom-nav admin-bottom-nav" aria-label="Admin mobile navigation">
    <a class="<?= $section === 'overview' ? 'active' : '' ?>" href="<?= e(url('admin/index.php?section=overview')) ?>">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>
        <span>Overview</span>
    </a>
    <a class="<?= $section === 'requests' ? 'active' : '' ?>" href="<?= e(url('admin/index.php?section=requests')) ?>">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9"><path d="M12 3v12m-5-5 5 5 5-5M5 21h14"/></svg>
        <span>Requests</span>
    </a>
    <a class="<?= $section === 'repository' ? 'active' : '' ?>" href="<?= e(url('admin/index.php?section=repository')) ?>">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9"><path d="M4 5.5A2.5 2.5 0 0 1 6.5 3H11v16H6.5A2.5 2.5 0 0 0 4 21.5z"/><path d="M20 5.5A2.5 2.5 0 0 0 17.5 3H13v16h4.5a2.5 2.5 0 0 1 2.5 2.5z"/></svg>
        <span>Studies</span>
    </a>
    <?php if ($isSuper): ?>
        <a class="<?= $section === 'users' ? 'active' : '' ?>" href="<?= e(url('admin/index.php?section=users')) ?>">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9"><circle cx="9" cy="8" r="4"/><path d="M2 21a7 7 0 0 1 14 0"/><circle cx="17" cy="9" r="3"/><path d="M22 21a5 5 0 0 0-5-5"/></svg>
            <span>Users</span>
        </a>
    <?php endif; ?>
    <button type="button" class="mobile-nav-more-btn" data-open-admin-drawer="1">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9"><path d="M3 6h18M3 12h18M3 18h18"/></svg>
        <span>Menu</span>
    </button>
</nav>

<script src="<?= e(url('assets/js/app.js?v=' . APP_VERSION)) ?>" defer></script>
</body>
</html>