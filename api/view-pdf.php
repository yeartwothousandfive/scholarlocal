<?php
declare(strict_types=1);

/**
 * RBAC-protected inline PDF streamer for the study.php protected PDF.js viewer.
 * Requires any active authenticated PUP ITECH session (student, faculty, or admin)
 * and enforces strict per-authenticated-session rate-limiting.
 */
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/rate_limit.php';

$user = current_user();
if (!$user) {
    http_response_code(401);
    exit('Authentication required to view repository PDFs.');
}

enforce_rate_limit('view_pdf', 40, 60, $user, false);

$studyId = (int) ($_GET['study_id'] ?? 0);
if ($studyId <= 0) {
    http_response_code(400);
    exit('Invalid study ID.');
}

$pdo = get_db();
if (is_admin($user)) {
    $stmt = $pdo->prepare('SELECT * FROM studies WHERE id = ? LIMIT 1');
} else {
    $stmt = $pdo->prepare("SELECT * FROM studies WHERE id = ? AND review_status = 'approved' LIMIT 1");
}
$stmt->execute([$studyId]);
$study = $stmt->fetch();

if (!$study || empty($study['pdf_filename']) || $study['file_status'] !== 'available') {
    http_response_code(404);
    exit('The requested PDF is not available.');
}

$safeFile = basename((string) $study['pdf_filename']);
$filePath = UPLOAD_DIR . '/' . $safeFile;

if (!is_file($filePath) || !is_readable($filePath)) {
    http_response_code(404);
    exit('PDF file not found on server storage.');
}

log_audit((int) $user['id'], 'PDF_VIEWED', 'study', $studyId, "Viewed inline {$safeFile}");

if (ob_get_level() > 0) {
    ob_end_clean();
}

$cleanHeaderName = preg_replace('/[^a-zA-Z0-9._-]/', '_', $safeFile) ?: 'document.pdf';
header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="' . $cleanHeaderName . '"');
header('Content-Length: ' . (string) filesize($filePath));
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');

readfile($filePath);
exit;