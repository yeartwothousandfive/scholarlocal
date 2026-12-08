<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/pdf_parser.php';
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

/**
 * Validates that an uploaded file is a genuine PDF via magic bytes and MIME type.
 */
function is_valid_pdf_upload(string $tmpPath): bool
{
    $fh = @fopen($tmpPath, 'rb');
    if ($fh === false) {
        return false;
    }
    $header = fread($fh, 5);
    fclose($fh);
    if ($header !== '%PDF-') {
        return false;
    }
    if (function_exists('mime_content_type')) {
        $mime = (string) (@mime_content_type($tmpPath) ?: '');
        if ($mime !== '' && !str_contains($mime, 'pdf') && $mime !== 'application/octet-stream') {
            return false;
        }
    }
    return true;
}

/**
 * Formats an array or string of author names cleanly for database storage.
 */
function format_submitted_authors(mixed $rawAuthors): string
{
    if (is_array($rawAuthors)) {
        $cleanList = [];
        $seen = [];
        foreach ($rawAuthors as $entry) {
            $name = trim(preg_replace('/\s+/', ' ', (string) $entry) ?? '');
            if ($name === '') {
                continue;
            }
            $key = mb_strtolower($name, 'UTF-8');
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $cleanList[] = $name;
            }
        }
        if (empty($cleanList)) {
            return '';
        }
        $hasComma = false;
        foreach ($cleanList as $n) {
            if (str_contains($n, ',')) {
                $hasComma = true;
                break;
            }
        }
        return implode($hasComma ? '; ' : ', ', $cleanList);
    }

    return trim((string) $rawAuthors);
}

$pdo = get_db();
$studyId = (int) ($_POST['study_id'] ?? 0);
$title = trim((string) ($_POST['title'] ?? ''));
$authors = format_submitted_authors($_POST['authors'] ?? '');
$yearRaw = trim((string) ($_POST['year'] ?? ''));
$year = $yearRaw !== '' ? (int) $yearRaw : (int) date('Y');
$program = (string) ($_POST['program'] ?? '');
$abstract = trim((string) ($_POST['abstract'] ?? ''));
$keywords = trim((string) ($_POST['keywords'] ?? ''));
$requestedStatus = (string) ($_POST['review_status'] ?? '');
$extractToken = preg_replace('/[^a-f0-9]/', '', strtolower((string) ($_POST['extract_token'] ?? ''))) ?? '';

$existing = null;
if ($studyId > 0) {
    $exStmt = $pdo->prepare('SELECT * FROM studies WHERE id = ? LIMIT 1');
    $exStmt->execute([$studyId]);
    $existing = $exStmt->fetch() ?: null;
    if (!$existing) {
        header('Location: ' . url('admin/index.php?section=repository&notice=invalid'));
        exit;
    }
}

$pdfFilename = $existing ? $existing['pdf_filename'] : null;
$fileStatus = $existing ? (string) $existing['file_status'] : 'metadata-only';
$extractedText = $existing ? (string) ($existing['extracted_text'] ?? '') : '';
$extractionMethod = $existing ? (string) ($existing['extraction_method'] ?? 'manual') : 'manual';
$uploadedTmpDest = null;

// Validate PDF upload if a file was submitted
if (isset($_FILES['pdf_file']) && (int) ($_FILES['pdf_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
    $uploadErr = (int) ($_FILES['pdf_file']['error'] ?? UPLOAD_ERR_OK);
    $editSuffix = $studyId > 0 ? '&edit=' . $studyId : '';

    if ($uploadErr === UPLOAD_ERR_INI_SIZE || $uploadErr === UPLOAD_ERR_FORM_SIZE) {
        header('Location: ' . url('admin/index.php?section=repository' . $editSuffix . '&notice=pdf_too_large'));
        exit;
    }
    if ($uploadErr !== UPLOAD_ERR_OK || empty($_FILES['pdf_file']['tmp_name']) || !is_uploaded_file($_FILES['pdf_file']['tmp_name'])) {
        header('Location: ' . url('admin/index.php?section=repository' . $editSuffix . '&notice=pdf_invalid'));
        exit;
    }

    $fileSize = (int) ($_FILES['pdf_file']['size'] ?? 0);
    if ($fileSize <= 0 || $fileSize > MAX_PDF_SIZE_BYTES) {
        header('Location: ' . url('admin/index.php?section=repository' . $editSuffix . '&notice=pdf_too_large'));
        exit;
    }

    if (!is_valid_pdf_upload($_FILES['pdf_file']['tmp_name'])) {
        header('Location: ' . url('admin/index.php?section=repository' . $editSuffix . '&notice=pdf_invalid'));
        exit;
    }

    // Reuse cached extraction from api/extract-pdf.php if SHA-256 matches (avoids double extraction/OCR)
    $parsed = null;
    if (strlen($extractToken) === 32) {
        $cachePath = sys_get_temp_dir() . '/sl_extract_' . $extractToken . '.json';
        if (is_file($cachePath) && is_readable($cachePath)) {
            $cachedRaw = @file_get_contents($cachePath);
            $cached = is_string($cachedRaw) ? json_decode($cachedRaw, true) : null;
            $sha256 = @hash_file('sha256', $_FILES['pdf_file']['tmp_name']) ?: '';
            if (
                is_array($cached)
                && !empty($cached['sha256'])
                && $sha256 !== ''
                && hash_equals((string) $cached['sha256'], $sha256)
                && (int) ($cached['user_id'] ?? 0) === (int) $admin['id']
            ) {
                $parsed = [
                    'ok'                => true,
                    'extraction_method' => (string) ($cached['extraction_method'] ?? 'digital'),
                    'text'              => (string) ($cached['text'] ?? ''),
                    'metadata'          => is_array($cached['metadata'] ?? null) ? $cached['metadata'] : [],
                ];
            }
            @unlink($cachePath);
        }
    }

    if ($parsed === null) {
        // Run automated full-document digital + Tesseract OCR extraction & metadata parsing
        $parsed = extract_pdf_with_metadata($_FILES['pdf_file']['tmp_name']);
    }

    $extractedText = trim(preg_replace('/\s+/', ' ', (string) ($parsed['text'] ?? '')) ?? '');
    $maxChars = defined('MAX_EXTRACTED_TEXT_CHARS') ? (int) MAX_EXTRACTED_TEXT_CHARS : 2000000;
    $extractedText = mb_substr($extractedText, 0, $maxChars, 'UTF-8');
    $extractionMethod = (string) ($parsed['extraction_method'] ?? 'manual');
    $meta = $parsed['metadata'] ?? [];

    if ($title === '' && !empty($meta['title'])) {
        $title = (string) $meta['title'];
    }
    if ($authors === '' && !empty($meta['authors'])) {
        $authors = (string) $meta['authors'];
    }
    if ($abstract === '' && !empty($meta['abstract'])) {
        $abstract = (string) $meta['abstract'];
    }
    if ($keywords === '' && !empty($meta['keywords'])) {
        $keywords = (string) $meta['keywords'];
    }
    if ($program === '' && !empty($meta['program']) && array_key_exists((string) $meta['program'], ITECH_PROGRAMS)) {
        $program = (string) $meta['program'];
    }
    if ($yearRaw === '' && !empty($meta['year'])) {
        $year = (int) $meta['year'];
    }

    $uploadedTmpDest = $_FILES['pdf_file']['tmp_name'];
}

if (!in_array($extractionMethod, ['digital', 'ocr', 'manual', 'none'], true)) {
    $extractionMethod = 'manual';
}

$title = mb_substr($title, 0, 255);
$authors = mb_substr($authors, 0, 500);
$keywords = mb_substr($keywords, 0, 500);

if ($program === '') {
    $program = 'DIT';
}

if ($title === '' || $authors === '' || $abstract === '' || !array_key_exists($program, ITECH_PROGRAMS)) {
    $editSuffix = $studyId > 0 ? '&edit=' . $studyId : '';
    header('Location: ' . url('admin/index.php?section=repository' . $editSuffix . '&notice=invalid'));
    exit;
}

$slugBase = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '-', $title) ?? 'study', '-'));
$slug = $existing
    ? (string) $existing['slug']
    : (substr($slugBase ?: 'study', 0, 120) . '-' . substr(bin2hex(random_bytes(3)), 0, 6));

if ($uploadedTmpDest !== null) {
    if (!is_dir(UPLOAD_DIR)) {
        mkdir(UPLOAD_DIR, 0755, true);
    }
    $oldPath = ($existing && !empty($existing['pdf_filename']))
        ? UPLOAD_DIR . '/' . basename((string) $existing['pdf_filename'])
        : null;
    $pdfFilename = $slug . '.pdf';
    $dest = UPLOAD_DIR . '/' . $pdfFilename;
    if (!move_uploaded_file($uploadedTmpDest, $dest)) {
        $editSuffix = $studyId > 0 ? '&edit=' . $studyId : '';
        header('Location: ' . url('admin/index.php?section=repository' . $editSuffix . '&notice=pdf_invalid'));
        exit;
    }
    if ($oldPath !== null && $oldPath !== $dest && is_file($oldPath) && is_writable($oldPath)) {
        @unlink($oldPath);
    }
    $fileStatus = 'available';
}

$reviewRequired = is_setting_enabled('submission_review_required', true);
if (in_array($requestedStatus, ['approved', 'pending', 'revision'], true)) {
    $reviewStatus = (!is_super_admin($admin) && $reviewRequired && $studyId === 0) ? 'pending' : $requestedStatus;
} else {
    $reviewStatus = (!is_super_admin($admin) && $reviewRequired && $studyId === 0) ? 'pending' : 'approved';
}

$clampedYear = max(1904, min(2100, $year));

if ($existing) {
    $stmt = $pdo->prepare(
        'UPDATE studies
         SET title = ?, authors = ?, year = ?, program = ?, abstract = ?, keywords = ?, extracted_text = ?, extraction_method = ?, pdf_filename = ?, file_status = ?, review_status = ?, updated_at = CURRENT_TIMESTAMP
         WHERE id = ?'
    );
    $stmt->execute([
        $title,
        $authors,
        $clampedYear,
        $program,
        $abstract,
        $keywords,
        $extractedText,
        $extractionMethod,
        $pdfFilename,
        $fileStatus,
        $reviewStatus,
        $studyId,
    ]);
    $savedRow = [
        'id'             => $studyId,
        'title'          => $title,
        'authors'        => $authors,
        'program'        => $program,
        'abstract'       => $abstract,
        'keywords'       => $keywords,
        'extracted_text' => $extractedText,
        'review_status'  => $reviewStatus,
    ];
    try {
        tfidf_index_study($pdo, $savedRow);
    } catch (Throwable $ex) {
        error_log('[ScholarLocal Index Error] Study #' . $studyId . ': ' . $ex->getMessage());
    }
    log_audit((int) $admin['id'], 'STUDY_UPDATED', 'study', $studyId, "Updated {$title} (method={$extractionMethod})");
    header('Location: ' . url('admin/index.php?section=repository&notice=study_updated'));
    exit;
}

$stmt = $pdo->prepare(
    'INSERT INTO studies (slug, title, authors, year, department, program, abstract, keywords, extracted_text, extraction_method, pdf_filename, file_status, review_status, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
$stmt->execute([
    $slug,
    $title,
    $authors,
    $clampedYear,
    'PUP Institute of Technology',
    $program,
    $abstract,
    $keywords,
    $extractedText,
    $extractionMethod,
    $pdfFilename,
    $fileStatus,
    $reviewStatus,
    (int) $admin['id'],
]);

$newId = (int) $pdo->lastInsertId();
$savedRow = [
    'id'             => $newId,
    'title'          => $title,
    'authors'        => $authors,
    'program'        => $program,
    'abstract'       => $abstract,
    'keywords'       => $keywords,
    'extracted_text' => $extractedText,
    'review_status'  => $reviewStatus,
];
try {
    tfidf_index_study($pdo, $savedRow);
} catch (Throwable $ex) {
    error_log('[ScholarLocal Index Error] Study #' . $newId . ': ' . $ex->getMessage());
}
log_audit((int) $admin['id'], 'STUDY_CREATED', 'study', $newId, "Published {$title} ({$reviewStatus}, method={$extractionMethod})");

header('Location: ' . url('admin/index.php?section=repository&notice=saved'));
exit;