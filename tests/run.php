<?php
declare(strict_types=1);

/**
 * ScholarLocal PHP Automated Test Entrypoint
 * Usage: php tests/run.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

error_reporting(E_ALL);

// Use an isolated temporary SQLite database so tests never touch local dev data
$tempDir = rtrim(sys_get_temp_dir(), '/\\');
$sqlitePath = $tempDir . '/scholarlocal_ci_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '.sqlite';
putenv('SCHOLARLOCAL_DB_DRIVER=sqlite');
putenv('SCHOLARLOCAL_SQLITE_PATH=' . $sqlitePath);
$_ENV['SCHOLARLOCAL_DB_DRIVER'] = 'sqlite';
$_ENV['SCHOLARLOCAL_SQLITE_PATH'] = $sqlitePath;

// Start CLI session store cleanly before loading includes/auth.php
if (session_status() === PHP_SESSION_NONE) {
    $_SESSION = [];
}

$root = dirname(__DIR__);
require_once $root . '/includes/security.php';
require_once $root . '/includes/db.php';
require_once $root . '/includes/settings.php';
require_once $root . '/includes/activity.php';
require_once $root . '/includes/auth.php';
require_once $root . '/includes/verification.php';
require_once $root . '/includes/rate_limit.php';
require_once $root . '/includes/tfidf.php';
require_once $root . '/includes/pdf_parser.php';
require_once $root . '/includes/xlsx_exporter.php';

require_once __DIR__ . '/TestRunner.php';
require_once __DIR__ . '/test_security_and_auth.php';
require_once __DIR__ . '/test_tfidf.php';
require_once __DIR__ . '/test_database_and_assets.php';
require_once __DIR__ . '/smoke_http.php';

$runner = new TestSuiteRunner();
echo "=== ScholarLocal Automated PHP Test Suite ===\n";

try {
    register_security_and_auth_tests($runner);
    register_tfidf_tests($runner);
    register_database_and_asset_tests($runner);
    register_http_smoke_tests($runner, $sqlitePath);
} finally {
    foreach ([$sqlitePath, $sqlitePath . '-wal', $sqlitePath . '-shm'] as $f) {
        if (is_file($f)) {
            @unlink($f);
        }
    }
}

echo sprintf(
    "\nSummary: %d/%d passed, %d failed\n",
    $runner->passedCount(),
    $runner->totalCount(),
    $runner->failedCount()
);

$runner->writeGithubStepSummary('PHP Unit, Integration & HTTP Smoke Tests');

exit($runner->failedCount() === 0 ? 0 : 1);
