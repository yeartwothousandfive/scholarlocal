<?php
declare(strict_types=1);

/**
 * Profile Details Correction Request API
 * - Students / Faculty / Librarians can submit a correction request for Super Admin review.
 * - Super Admins can approve (applying changes directly to `users`) or deny with a review note.
 */

require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/rate_limit.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method Not Allowed');
}

$user = require_login();
if (!verify_csrf($_POST['csrf_token'] ?? '')) {
    http_response_code(403);
    exit('Invalid CSRF token.');
}

$pdo = get_db();
$action = (string) ($_POST['action'] ?? 'create');

if ($action === 'create') {
    enforce_rate_limit('profile_change_request', 10, 300, $user, false);

    $firstName = trim((string) ($_POST['requested_first_name'] ?? ''));
    $middleName = trim((string) ($_POST['requested_middle_name'] ?? ''));
    $lastName = trim((string) ($_POST['requested_last_name'] ?? ''));
    $studentId = strtoupper(trim((string) ($_POST['requested_student_id'] ?? '')));
    $program = trim((string) ($_POST['requested_program'] ?? ''));
    $reason = trim((string) ($_POST['reason'] ?? ''));

    $allowedPrograms = array_keys(ITECH_PROGRAMS);
    if (($user['program'] ?? '') === 'STAFF' || is_admin($user)) {
        $allowedPrograms[] = 'STAFF';
    }

    if (
        mb_strlen($firstName) < 2 || mb_strlen($firstName) > 60
        || mb_strlen($middleName) > 60
        || mb_strlen($lastName) < 2 || mb_strlen($lastName) > 60
        || mb_strlen($studentId) < 4 || mb_strlen($studentId) > 40
        || !in_array($program, $allowedPrograms, true)
        || mb_strlen($reason) < 8 || mb_strlen($reason) > 500
    ) {
        header('Location: ' . url('account.php?tab=settings&profile_req=invalid'));
        exit;
    }

    // Check if anything actually changed compared to current profile
    $same = (
        $firstName === trim((string) ($user['first_name'] ?? ''))
        && $middleName === trim((string) ($user['middle_name'] ?? ''))
        && $lastName === trim((string) ($user['last_name'] ?? ''))
        && $studentId === strtoupper(trim((string) ($user['student_id'] ?? '')))
        && $program === (string) ($user['program'] ?? '')
    );
    if ($same) {
        header('Location: ' . url('account.php?tab=settings&profile_req=unchanged'));
        exit;
    }

    // Prevent duplicate pending requests from the same user
    $dupPending = $pdo->prepare("SELECT id FROM profile_change_requests WHERE user_id = ? AND status = 'pending' LIMIT 1");
    $dupPending->execute([(int) $user['id']]);
    if ($dupPending->fetch()) {
        header('Location: ' . url('account.php?tab=settings&profile_req=exists'));
        exit;
    }

    // Check if requested student_id is already owned by a different user
    if ($studentId !== strtoupper(trim((string) ($user['student_id'] ?? '')))) {
        $idCheck = $pdo->prepare('SELECT id FROM users WHERE student_id = ? AND id != ? LIMIT 1');
        $idCheck->execute([$studentId, (int) $user['id']]);
        if ($idCheck->fetch()) {
            header('Location: ' . url('account.php?tab=settings&profile_req=id_taken'));
            exit;
        }
    }

    $ins = $pdo->prepare(
        'INSERT INTO profile_change_requests
         (user_id, requested_first_name, requested_middle_name, requested_last_name, requested_student_id, requested_program, reason, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, \'pending\')'
    );
    $ins->execute([
        (int) $user['id'],
        $firstName,
        $middleName,
        $lastName,
        $studentId,
        $program,
        $reason,
    ]);
    $reqId = (int) $pdo->lastInsertId();

    $reqFull = format_full_name($firstName, $middleName, $lastName);
    log_audit(
        (int) $user['id'],
        'PROFILE_CHANGE_REQUESTED',
        'user',
        (int) $user['id'],
        sprintf('Requested profile update #%d: %s (%s, %s) | Reason: %s', $reqId, $reqFull, $studentId, $program, mb_substr($reason, 0, 200))
    );

    header('Location: ' . url('account.php?tab=settings&profile_req=submitted'));
    exit;
}

if ($action === 'review') {
    if (!is_super_admin($user)) {
        header('Location: ' . url('admin/index.php?section=overview&notice=forbidden'));
        exit;
    }

    $requestId = (int) ($_POST['request_id'] ?? 0);
    $decision = (string) ($_POST['decision'] ?? '');
    $reviewNote = mb_substr(trim((string) ($_POST['review_note'] ?? '')), 0, 500);

    if ($requestId <= 0 || !in_array($decision, ['approved', 'denied'], true)) {
        header('Location: ' . url('admin/index.php?section=users&notice=invalid'));
        exit;
    }

    $rStmt = $pdo->prepare('SELECT * FROM profile_change_requests WHERE id = ? LIMIT 1');
    $rStmt->execute([$requestId]);
    $req = $rStmt->fetch();
    if (!$req || $req['status'] !== 'pending') {
        header('Location: ' . url('admin/index.php?section=users&notice=invalid'));
        exit;
    }

    $targetUserId = (int) $req['user_id'];

    if ($decision === 'denied') {
        $upd = $pdo->prepare(
            "UPDATE profile_change_requests SET status = 'denied', review_note = ?, reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP WHERE id = ? AND status = 'pending'"
        );
        $upd->execute([$reviewNote !== '' ? $reviewNote : null, (int) $user['id'], $requestId]);

        if ($upd->rowCount() > 0) {
            log_audit(
                (int) $user['id'],
                'PROFILE_CHANGE_DENIED',
                'user',
                $targetUserId,
                sprintf('Denied profile correction request #%d%s', $requestId, $reviewNote !== '' ? ' | Note: ' . $reviewNote : '')
            );
        }
        header('Location: ' . url('admin/index.php?section=users&notice=profile_req_denied'));
        exit;
    }

    // Approve & apply changes atomically
    $newFirst = trim((string) $req['requested_first_name']);
    $newMiddle = trim((string) $req['requested_middle_name']);
    $newLast = trim((string) $req['requested_last_name']);
    $newFull = format_full_name($newFirst, $newMiddle, $newLast);
    $newStudentId = strtoupper(trim((string) $req['requested_student_id']));
    $newProgram = trim((string) $req['requested_program']);

    $allowedPrograms = array_merge(array_keys(ITECH_PROGRAMS), ['STAFF']);
    if (mb_strlen($newFirst) < 2 || mb_strlen($newLast) < 2 || mb_strlen($newStudentId) < 4 || !in_array($newProgram, $allowedPrograms, true)) {
        header('Location: ' . url('admin/index.php?section=users&notice=invalid'));
        exit;
    }

    $pdo->beginTransaction();
    try {
        // Re-verify student_id uniqueness inside the transaction
        $dupId = $pdo->prepare('SELECT id FROM users WHERE student_id = ? AND id != ? LIMIT 1');
        $dupId->execute([$newStudentId, $targetUserId]);
        if ($dupId->fetch()) {
            $pdo->rollBack();
            header('Location: ' . url('admin/index.php?section=users&notice=profile_id_conflict'));
            exit;
        }

        $updReq = $pdo->prepare(
            "UPDATE profile_change_requests SET status = 'approved', review_note = ?, reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP WHERE id = ? AND status = 'pending'"
        );
        $updReq->execute([$reviewNote !== '' ? $reviewNote : null, (int) $user['id'], $requestId]);
        if ($updReq->rowCount() === 0) {
            $pdo->rollBack();
            header('Location: ' . url('admin/index.php?section=users&notice=invalid'));
            exit;
        }

        $pdo->prepare(
            'UPDATE users SET first_name = ?, middle_name = ?, last_name = ?, full_name = ?, student_id = ?, program = ? WHERE id = ?'
        )->execute([$newFirst, $newMiddle, $newLast, $newFull, $newStudentId, $newProgram, $targetUserId]);

        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[ScholarLocal Profile Request Approve Error] ' . $ex->getMessage());
        header('Location: ' . url('admin/index.php?section=users&notice=invalid'));
        exit;
    }

    log_audit(
        (int) $user['id'],
        'PROFILE_CHANGE_APPROVED',
        'user',
        $targetUserId,
        sprintf('Approved & applied profile correction #%d: %s (%s, %s)', $requestId, $newFull, $newStudentId, $newProgram)
    );

    header('Location: ' . url('admin/index.php?section=users&notice=profile_req_approved'));
    exit;
}

http_response_code(400);
exit('Unknown action.');