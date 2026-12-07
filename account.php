<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

scholarlocal_send_no_cache_headers();

$user = require_login('login.php?next=account.php');
$pdo = get_db();

$stmt = $pdo->prepare(
    'SELECT dr.*, s.program AS study_program, s.year AS study_year, s.file_status
     FROM download_requests dr
     LEFT JOIN studies s ON s.id = dr.study_id
     WHERE dr.user_id = ?
     ORDER BY dr.id DESC'
);
$stmt->execute([(int) $user['id']]);
$myRequests = $stmt->fetchAll();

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

$pageTitle = 'My Account & Requests · ' . APP_NAME;
$activeNav = 'account';
require __DIR__ . '/includes/header.php';
?>
<main class="page-main" id="main-content">
    <section class="page-banner">
        <div class="content-wrap">
            <p class="eyebrow">INSTITUTIONAL ACCOUNT</p>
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
                    <dt>Email</dt>
                    <dd><?= e($user['email']) ?></dd>
                </div>
                <div>
                    <dt>Role</dt>
                    <dd><?= e(ucfirst(str_replace('_', ' ', $user['role']))) ?></dd>
                </div>
            </dl>
            <div class="account-actions">
                <?php if (is_admin($user)): ?>
                    <a class="auth-submit" href="<?= e(url('admin/index.php')) ?>">Open Admin Dashboard</a>
                <?php endif; ?>
                <a class="outline-button" style="justify-content:center;" href="<?= e(url('logout.php?token=' . urlencode(csrf_token()))) ?>">Sign out</a>
            </div>
        </aside>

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

            <div class="admin-table-wrap">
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
                                            <small>Admin note: <?= e($req['review_note']) ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= e(date('M j, Y', strtotime((string) $req['created_at']))) ?></td>
                                    <td><span class="status <?= e($req['status']) ?>"><?= e($req['status']) ?></span></td>
                                    <td>
                                        <?php if ($req['status'] === 'approved' && ($req['file_status'] ?? '') === 'available'): ?>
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
    </div>
</main>
<?php require __DIR__ . '/includes/footer.php'; ?>