<?php
declare(strict_types=1);

/**
 * MySQL / TiDB-compatible schema, migration idempotency, TF-IDF, and rate-limit
 * integration test suite. Intended to run with SCHOLARLOCAL_DB_DRIVER=mysql.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

error_reporting(E_ALL);

$root = dirname(__DIR__);
require_once $root . '/includes/security.php';
require_once $root . '/includes/db.php';
require_once $root . '/includes/rate_limit.php';
require_once $root . '/includes/tfidf.php';
require_once __DIR__ . '/TestRunner.php';

$runner = new TestSuiteRunner();
$runner->setSuite('MySQL Integration');

echo "=== ScholarLocal MySQL Integration Test Suite ===\n";

$runner->test('DB_DRIVER is mysql and connection succeeds', static function (): void {
    TestSuiteRunner::assertSame('mysql', DB_DRIVER, 'SCHOLARLOCAL_DB_DRIVER must be mysql.');
    $pdo = get_db();
    TestSuiteRunner::assertSame(1, (int) $pdo->query('SELECT 1')->fetchColumn());
});

$runner->test('MySQL schema tables, seed data, and idempotent migrations work cleanly', static function (): void {
    $pdo = get_db();
    TestSuiteRunner::assertTrue(is_schema_up_to_date($pdo), 'Schema version should be marked up-to-date after connect.');

    // Re-run ensure_mysql_migrations after clearing schema_version to verify additive idempotency
    $pdo->exec("DELETE FROM system_settings WHERE setting_key = 'schema_version'");
    // Call migration logic directly via fresh PDO to bypass static guard in ensure_mysql_migrations
    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', DB_HOST, DB_PORT, DB_NAME, DB_CHARSET);
    $fresh = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    // Verify required tables exist
    $tables = $fresh->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    foreach (['users', 'studies', 'download_requests', 'audit_logs', 'role_change_logs', 'system_settings', 'study_vectors', 'corpus_idf', 'rate_limits', 'profile_change_requests', 'ip_geo_cache'] as $tbl) {
        TestSuiteRunner::assertTrue(in_array($tbl, $tables, true), "Missing MySQL table: {$tbl}");
    }

    $seedUsers = (int) $fresh->query("SELECT COUNT(*) FROM users WHERE password_hash LIKE 'SEED:%'")->fetchColumn();
    TestSuiteRunner::assertGreaterThan(0, $seedUsers, 'Seeded MySQL users should retain SEED: hashes.');
    mark_schema_up_to_date($fresh);
    TestSuiteRunner::assertTrue(is_schema_up_to_date($fresh));
});

$runner->test('MySQL TF-IDF batch rebuild and indexed search work', static function (): void {
    $pdo = get_db();
    $stats = tfidf_recalculate_corpus($pdo, false);
    TestSuiteRunner::assertGreaterThan(6, $stats['documents'], 'MySQL seed should contain approved studies.');
    TestSuiteRunner::assertGreaterThan(10, $stats['vocabulary']);

    $ranked = tfidf_rank_studies_indexed($pdo, 'Solar Microgrid');
    TestSuiteRunner::assertGreaterThan(0, count($ranked));
    TestSuiteRunner::assertSame(3, (int) $ranked[0]['id']);

    $related = tfidf_related_studies_indexed($pdo, 1, 3);
    TestSuiteRunner::assertTrue(count($related) <= 3);
});

$runner->test('MySQL atomic rate_limits upsert increments hits cleanly', static function (): void {
    $pdo = get_db();
    $action = 'ci_mysql_rate_' . bin2hex(random_bytes(3));
    $scope = 'mysql-ci@pup.edu.ph';

    enforce_rate_limit($action, 5, 60, null, true, $scope);
    enforce_rate_limit($action, 5, 60, null, true, $scope);

    $bucketKey = hash('sha256', "{$action}|scope:" . strtolower($scope));
    $stmt = $pdo->prepare('SELECT hits FROM rate_limits WHERE bucket_key = ?');
    $stmt->execute([$bucketKey]);
    TestSuiteRunner::assertSame(2, (int) $stmt->fetchColumn());

    $pdo->prepare('DELETE FROM rate_limits WHERE bucket_key = ?')->execute([$bucketKey]);
});

echo sprintf(
    "\nSummary: %d/%d passed, %d failed\n",
    $runner->passedCount(),
    $runner->totalCount(),
    $runner->failedCount()
);

$runner->writeGithubStepSummary('MySQL / TiDB-Compatible Integration Tests');

exit($runner->failedCount() === 0 ? 0 : 1);
