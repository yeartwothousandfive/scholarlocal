<?php
declare(strict_types=1);

/**
 * Admin study lifecycle actions: update review_status (approved/pending/revision),
 * delete study, or trigger batch TF-IDF/IDF recalculation.
 */
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/tfidf.php';

@set_time_limit(300);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method Not Allowed');
}

$admin = require_admin();
if (!verify_csrf($_POST['csrf_token'] ?? '')) {
    http_response_code(403);
    exit('Invalid CSRF token.');
}

$pdo = get_db();
$action = (string) ($_POST['action'] ?? '');

if ($action === 'recalculate_idf') {
    $stats = tfidf_recalculate_corpus($pdo);
    log_audit(
        (int) $admin['id'],
        'CORPUS_IDF_RECALCULATED',
        'system',
        null,
        sprintf('Docs=%d, Vocab=%d, Time=%.2fms', $stats['documents'], $stats['vocabulary'], $stats['elapsed_ms'])
    );
    header('Location: ' . url('admin/index.php?section=repository&notice=idf_recalculated'));
    exit;
}

$studyId = (int) ($_POST['study_id'] ?? 0);

if ($studyId <= 0) {
    header('Location: ' . url('admin/index.php?section=repository&notice=invalid'));
    exit;
}

$stmt = $pdo->prepare('SELECT * FROM studies WHERE id = ? LIMIT 1');
$stmt->execute([$studyId]);
$study = $stmt->fetch();

if (!$study) {
    header('Location: ' . url('admin/index.php?section=repository&notice=invalid'));
    exit;
}

if ($action === 'set_status') {
    $newStatus = (string) ($_POST['review_status'] ?? '');
    if (!in_array($newStatus, ['approved', 'pending', 'revision'], true)) {
        header('Location: ' . url('admin/index.php?section=repository&notice=invalid'));
        exit;
    }

    $upd = $pdo->prepare('UPDATE studies SET review_status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
    $upd->execute([$newStatus, $studyId]);

    $study['review_status'] = $newStatus;
    try {
        tfidf_index_study($pdo, $study);
    } catch (Throwable $ex) {
        error_log('[ScholarLocal Status Reindex Error] ' . $ex->getMessage());
    }

    log_audit((int) $admin['id'], 'STUDY_STATUS_' . strtoupper($newStatus), 'study', $studyId, "Updated status for {$study['title']}");
    header('Location: ' . url('admin/index.ph<?php
declare(strict_types=1);

/**
 * Admin study lifecycle actions: update review_status (approved/pending/revision),
 * delete study, or trigger batch TF-IDF/IDF recalculation.
 */
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/tfidf.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method Not Allowed');
}

$admin = require_admin();
if (!verify_csrf($_POST['csrf_token'] ?? '')) {
    http_response_code(403);
    exit('Invalid CSRF token.');
}

$pdo = get_db();
$action = (string) ($_POST['action'] ?? '');

if ($action === 'recalculate_idf') {
    $stats = tfidf_recalculate_corpus($pdo);
    log_audit(
        (int) $admin['id'],
        'CORPUS_IDF_RECALCULATED',
        'system',
        null,
        sprintf('Docs=%d, Vocab=%d, Time=%.2fms', $stats['documents'], $stats['vocabulary'], $stats['elapsed_ms'])
    );
    header('Location: ' . url('admin/index.php?section=repository&notice=idf_recalculated'));
    exit;
}

$studyId = (int) ($_POST['study_id'] ?? 0);

if ($studyId <= 0) {
    header('Location: ' . url('admin/index.php?section=repository&notice=invalid'));
    exit;
}

$stmt = $pdo->prepare('SELECT * FROM studies WHERE id = ? LIMIT 1');
$stmt->execute([$studyId]);
$study = $stmt->fetch();

if (!$study) {
    header('Location: ' . url('admin/index.php?section=repository&notice=invalid'));
    exit;
}

if ($action === 'set_status') {
    $newStatus = (string) ($_POST['review_status'] ?? '');
    if (!in_array($newStatus, ['approved', 'pending', 'revision'], true)) {
        header('Location: ' . url('admin/index.php?section=repository&notice=invalid'));
        exit;
    }

    $upd = $pdo->prepare('UPDATE studies SET review_status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?');
    $upd->execute([$newStatus, $studyId]);

    $study['review_status'] = $newStatus;
    tfidf_index_study($pdo, $study);

    log_audit((int) $admin['id'], 'STUDY_STATUS_' . strtoupper($newStatus), 'study', $studyId, "Updated status for {$study['title']}");
    header('Location: ' . url('admin/index.php?section=repository&notice=status_updated'));
    exit;
}

if ($action === 'delete') {
    if (!empty($study['pdf_filename'])) {
        $safeFile = basename((string) $study['pdf_filename']);
        $filePath = UPLOAD_DIR . '/' . $safeFile;
        if (is_file($filePath) && is_writable($filePath)) {
            @unlink($filePath);
        }
    }

    tfidf_remove_study_index($pdo, $studyId);
    $del = $pdo->prepare('DELETE FROM studies WHERE id = ?');
    $del->execute([$studyId]);

    log_audit((int) $admin['id'], 'STUDY_DELETED', 'study', $studyId, "Deleted {$study['title']}");
    header('Location: ' . url('admin/index.php?section=repository&notice=deleted'));
    exit;
}

http_response_code(400);
exit('Unknown action.');p?section=repository&notice=status_updated'));
    exit;
}

if ($action === 'delete') {
    if (!empty($study['pdf_filename'])) {
        $safeFile = basename((string) $study['pdf_filename']);
        $filePath = UPLOAD_DIR . '/' . $safeFile;
        if (is_file($filePath) && is_writable($filePath)) {
            @unlink($filePath);
        }
    }

    try {
        tfidf_remove_study_index($pdo, $studyId);
    } catch (Throwable $ex) {
        error_log('[ScholarLocal Delete Reindex Error] ' . $ex->getMessage());
    }
    $del = $pdo->prepare('DELETE FROM studies WHERE id = ?');
    $del->execute([$studyId]);

    log_audit((int) $admin['id'], 'STUDY_DELETED', 'study', $studyId, "Deleted {$study['title']}");
    header('Location: ' . url('admin/index.php?section=repository&notice=deleted'));
    exit;
}

http_response_code(400);
exit('Unknown action.');