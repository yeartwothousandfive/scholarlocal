<?php
declare(strict_types=1);

/**
 * ScholarLocal Configuration
 * PUP Institute of Technology Research Repository
 */

define('APP_NAME', 'ScholarLocal');
define('APP_SUBTITLE', 'PUP Institute of Technology');
define('APP_VERSION', '1.1.1');

// Dynamically detect base URL path so the app works at domain root OR any subfolder
$envBase = getenv('SCHOLARLOCAL_BASE_URL');
if ($envBase !== false) {
    $basePath = rtrim($envBase, '/');
} else {
    $basePath = '';
    $appRoot = realpath(dirname(__DIR__));
    $docRoot = isset($_SERVER['DOCUMENT_ROOT']) ? realpath((string) $_SERVER['DOCUMENT_ROOT']) : false;

    if ($appRoot !== false && $docRoot !== false) {
        $normApp = str_replace('\\', '/', $appRoot);
        $normDoc = rtrim(str_replace('\\', '/', $docRoot), '/');
        if ($normDoc !== '' && str_starts_with($normApp, $normDoc)) {
            $rel = substr($normApp, strlen($normDoc));
            $basePath = rtrim($rel, '/');
        }
    } elseif (!empty($_SERVER['SCRIPT_NAME'])) {
        // Fallback for PHP built-in server or environments without DOCUMENT_ROOT
        $scriptDir = str_replace('\\', '/', dirname((string) $_SERVER['SCRIPT_NAME']));
        if (preg_match('#^(.*)/(admin|api)$#', $scriptDir, $m)) {
            $basePath = rtrim($m[1], '/');
        } else {
            $basePath = rtrim($scriptDir, '/');
        }
        if ($basePath === '/' || $basePath === '.') {
            $basePath = '';
        }
    }
}
define('BASE_URL', $basePath);

// Database configuration: 'sqlite' (zero-config default) or 'mysql' (recommended for cPanel/Hostinger/XAMPP)
define('DB_DRIVER', getenv('SCHOLARLOCAL_DB_DRIVER') ?: 'sqlite');

// MySQL / MariaDB credentials
define('DB_HOST', getenv('SCHOLARLOCAL_DB_HOST') ?: '127.0.0.1');
define('DB_PORT', getenv('SCHOLARLOCAL_DB_PORT') ?: '3306');
define('DB_NAME', getenv('SCHOLARLOCAL_DB_NAME') ?: 'scholarlocal_db');
define('DB_USER', getenv('SCHOLARLOCAL_DB_USER') ?: 'root');
define('DB_PASS', getenv('SCHOLARLOCAL_DB_PASS') ?: '');
define('DB_CHARSET', 'utf8mb4');

// SQLite path (used when DB_DRIVER === 'sqlite')
define('SQLITE_PATH', dirname(__DIR__) . '/database/scholarlocal.sqlite');

// Storage paths
define('UPLOAD_DIR', dirname(__DIR__) . '/uploads/studies');
define('MAX_PDF_SIZE_BYTES', 20 * 1024 * 1024); // 20 MB per proposal spec

// Allowed institutional email domains for student/faculty registration
define('ALLOWED_EMAIL_DOMAINS', ['@iskolarngbayan.pup.edu.ph', '@pup.edu.ph']);

// PUP ITECH Diploma Programs
define('ITECH_PROGRAMS', [
    'DIT'   => 'Diploma in Information Technology (DIT)',
    'DCvET' => 'Diploma in Civil Engineering Technology (DCvET)',
    'DCET'  => 'Diploma in Computer Engineering Technology (DCET)',
    'DEET'  => 'Diploma in Electrical Engineering Technology (DEET)',
    'DECET' => 'Diploma in Electronics Engineering Technology (DECET)',
    'DMET'  => 'Diploma in Mechanical Engineering Technology (DMET)',
    'DOMT'  => 'Diploma in Office Management Technology (DOMT)',
    'DRET'  => 'Diploma in Railway Engineering Technology (DRET)',
]);

date_default_timezone_set('Asia/Manila');