<?php
declare(strict_types=1);

/**
 * Admin AJAX endpoint: Automatically extracts text (digital or Tesseract OCR)
 * and academic metadata from an uploaded PDF without manual typing.
 */
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/pdf_parser.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method Not Allowed']);
    exit;
}

$admin = current_user();
if (!$admin || !is_admin($admin)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Administrator access required.']);
    exit;
}

if (!verify_csrf($_POST['csrf_token'] ?? '')) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Invalid CSRF token.']);
    exit;
}

if (!isset($_FILES['pdf_file']) || (int) ($_FILES['pdf_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Please select a PDF file to extract.']);
    exit;
}

$uploadErr = (int) ($_FILES['pdf_file']['error'] ?? UPLOAD_ERR_OK);
if ($uploadErr === UPLOAD_ERR_INI_SIZE || $uploadErr === UPLOAD_ERR_FORM_SIZE) {
    http_response_code(413);
    echo json_encode(['ok' => false, 'error' => 'Uploaded PDF exceeds the 20 MB maximum file size.']);
    exit;
}

$tmpPath = (string) ($_FILES['pdf_file']['tmp_name'] ?? '');
$fileSize = (int) ($_FILES['pdf_file']['size'] ?? 0);
if ($uploadErr !== UPLOAD_ERR_OK || $tmpPath === '' || !is_uploaded_file($tmpPath) || $fileSize <= 0 || $fileSize > MAX_PDF_SIZE_BYTES) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid or oversized PDF upload.']);
    exit;
}

// Magic-byte PDF check
$fh = @fopen($tmpPath, 'rb');
$header = $fh ? fread($fh, 5) : '';
if ($fh) {
    fclose($fh);
}
if ($header !== '%PDF-') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Uploaded file is not a valid PDF document.']);
    exit;
}

$result = extract_pdf_with_metadata($tmpPath);
$meta = $result['metadata'] ?? [];

// Normalize program code against ITECH_PROGRAMS
$program = (string) ($meta['program'] ?? '');
if (!array_key_exists($program, ITECH_PROGRAMS)) {
    $program = '';
}

log_audit(
    (int) $admin['id'],
    'PDF_AUTO_EXTRACTED',
    'study',
    null,
    sprintf('Method=%s, chars=%d', (string) ($result['extraction_method'] ?? 'none'), (int) ($result['char_count'] ?? 0))
);

echo json_encode([
    'ok'                    => true,
    'extraction_method'     => $result['extraction_method'] ?? 'none',
    'ocr_used'              => (bool) ($result['ocr_used'] ?? false),
    'char_count'            => (int) ($result['char_count'] ?? 0),
    'needs_manual_fallback' => (bool) ($result['needs_manual_fallback'] ?? true),
    'metadata'              => [
        'title'          => (string) ($meta['title'] ?? ''),
        'authors'        => (string) ($meta['authors'] ?? ''),
        'year'           => $meta['year'] ?? null,
        'program'        => $program,
        'keywords'       => (string) ($meta['keywords'] ?? ''),
        'abstract'       => (string) ($meta['abstract'] ?? ''),
        'missing_fields' => $meta['missing_fields'] ?? [],
    ],
    'text_preview'          => mb_substr((string) ($result['text'] ?? ''), 0, 600),
], JSON_UNESCAPED_UNICODE);