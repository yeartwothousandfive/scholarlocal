<?php
declare(strict_types=1);

/**
 * Admin AJAX endpoint: Automatically extracts text (digital or parallel Tesseract OCR)
 * and academic metadata from an uploaded PDF without manual typing.
 * Caches extracted text briefly by SHA-256 token so `api/study-save.php` does not
 * re-run PDF/OCR extraction a second time when publishing.
 */
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/rate_limit.php';
require_once dirname(__DIR__) . '/includes/pdf_parser.php';

@set_time_limit(240);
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

enforce_rate_limit('extract_pdf', 20, 300, $admin, true);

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

// Magic-byte & MIME PDF check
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
if (function_exists('mime_content_type')) {
    $mime = (string) (@mime_content_type($tmpPath) ?: '');
    if ($mime !== '' && !str_contains($mime, 'pdf') && $mime !== 'application/octet-stream') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Uploaded file MIME type is not a valid PDF document.']);
        exit;
    }
}

$tStart = microtime(true);
$result = extract_pdf_with_metadata($tmpPath);
$elapsedMs = round((microtime(true) - $tStart) * 1000, 1);
$meta = $result['metadata'] ?? [];

// Normalize program code against ITECH_PROGRAMS
$program = (string) ($meta['program'] ?? '');
if (!array_key_exists($program, ITECH_PROGRAMS)) {
    $program = '';
}

$authorsList = isset($meta['authors_list']) && is_array($meta['authors_list'])
    ? array_values(array_filter(array_map('trim', $meta['authors_list']), static fn(string $a): bool => $a !== ''))
    : pdf_split_authors_string((string) ($meta['authors'] ?? ''));

// Cache extracted full text inside app-private uploads/.extract_cache (0700/0600, blocked by .htaccess)
$extractToken = '';
try {
    $cacheDir = UPLOAD_DIR . '/.extract_cache';
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0700, true);
    }
    // Cleanup stale cache files (> 1 hour old)
    foreach (glob($cacheDir . '/sl_extract_*.json') ?: [] as $oldCache) {
        if ((time() - (@filemtime($oldCache) ?: 0)) > 3600) {
            @unlink($oldCache);
        }
    }
    $sha256 = @hash_file('sha256', $tmpPath) ?: '';
    if ($sha256 !== '' && is_dir($cacheDir) && is_writable($cacheDir)) {
        $extractToken = bin2hex(random_bytes(16));
        $cachePath = $cacheDir . '/sl_extract_' . $extractToken . '.json';
        $payload = json_encode([
            'sha256'            => $sha256,
            'user_id'           => (int) $admin['id'],
            'extraction_method' => (string) ($result['extraction_method'] ?? 'digital'),
            'text'              => (string) ($result['text'] ?? ''),
            'metadata'          => $meta,
            'created_at'        => time(),
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($payload !== false && @file_put_contents($cachePath, $payload, LOCK_EX) !== false) {
            @chmod($cachePath, 0600);
        } else {
            $extractToken = '';
        }
    }
} catch (Throwable $ignore) {
    $extractToken = '';
}

log_audit(
    (int) $admin['id'],
    'PDF_AUTO_EXTRACTED',
    'study',
    null,
    sprintf('Method=%s, chars=%d, authors=%d, time=%.1fms', (string) ($result['extraction_method'] ?? 'none'), (int) ($result['char_count'] ?? 0), count($authorsList), $elapsedMs)
);

echo json_encode([
    'ok'                    => true,
    'extraction_method'     => $result['extraction_method'] ?? 'none',
    'ocr_used'              => (bool) ($result['ocr_used'] ?? false),
    'char_count'            => (int) ($result['char_count'] ?? 0),
    'elapsed_ms'            => $elapsedMs,
    'extract_token'         => $extractToken,
    'needs_manual_fallback' => (bool) ($result['needs_manual_fallback'] ?? true),
    'metadata'              => [
        'title'           => (string) ($meta['title'] ?? ''),
        'authors'         => (string) ($meta['authors'] ?? ''),
        'authors_list'    => $authorsList,
        'year'            => $meta['year'] ?? null,
        'program'         => $program,
        'keywords'        => (string) ($meta['keywords'] ?? ''),
        'abstract'        => (string) ($meta['abstract'] ?? ''),
        'abstract_source' => (string) ($meta['abstract_source'] ?? ''),
        'missing_fields'  => $meta['missing_fields'] ?? [],
    ],
    'text_preview'          => mb_substr((string) ($result['text'] ?? ''), 0, 600),
], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);