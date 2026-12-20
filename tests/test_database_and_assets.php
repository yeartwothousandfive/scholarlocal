<?php
declare(strict_types=1);

/**
 * Integration tests for SQLite schema/migrations, rate limiting, XLSX exporter,
 * PDF parser, bundled seed PDFs, and CLI scripts.
 */

function register_database_and_asset_tests(TestSuiteRunner $runner): void
{
    $runner->setSuite('Database & Assets');

    $runner->test('SQLite schema initializes cleanly and migrations are idempotent', static function (): void {
        $pdo = get_db();
        ensure_sqlite_migrations($pdo);

        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['users', 'studies', 'download_requests', 'audit_logs', 'role_change_logs', 'system_settings', 'study_vectors', 'corpus_idf', 'rate_limits', 'profile_change_requests', 'ip_geo_cache'] as $requiredTable) {
            TestSuiteRunner::assertTrue(in_array($requiredTable, $tables, true), "Missing table: {$requiredTable}");
        }

        $studyCount = (int) $pdo->query('SELECT COUNT(*) FROM studies')->fetchColumn();
        TestSuiteRunner::assertGreaterThan(6, $studyCount, 'Seeded database should have sample studies.');

        // Verify legacy SEED: password rows exist in clean seed
        $seedCount = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE password_hash LIKE 'SEED:%'")->fetchColumn();
        TestSuiteRunner::assertGreaterThan(0, $seedCount, 'Seeded users should preserve SEED: rows.');
    });

    $runner->test('backfill_split_names splits 1-word, 2-word, and multi-word legacy names', static function (): void {
        $pdo = get_db();
        $suffix = bin2hex(random_bytes(3));
        $ins = $pdo->prepare(
            "INSERT INTO users (first_name, middle_name, last_name, full_name, student_id, program, email, password_hash, role, account_status, email_verified)
             VALUES ('', '', '', ?, ?, 'DIT', ?, 'hash', 'student', 'active', 1)"
        );
        $ids = [];
        try {
            $ins->execute(['Mononym', "BF-1-{$suffix}", "bf1.{$suffix}@iskolarngbayan.pup.edu.ph"]);
            $ids[] = (int) $pdo->lastInsertId();
            $ins->execute(['Maria Santos', "BF-2-{$suffix}", "bf2.{$suffix}@iskolarngbayan.pup.edu.ph"]);
            $ids[] = (int) $pdo->lastInsertId();
            $ins->execute(['Juan Miguel Dela Cruz', "BF-3-{$suffix}", "bf3.{$suffix}@iskolarngbayan.pup.edu.ph"]);
            $ids[] = (int) $pdo->lastInsertId();

            backfill_split_names($pdo);

            $r1 = $pdo->query("SELECT first_name, middle_name, last_name FROM users WHERE id = {$ids[0]}")->fetch();
            $r2 = $pdo->query("SELECT first_name, middle_name, last_name FROM users WHERE id = {$ids[1]}")->fetch();
            $r3 = $pdo->query("SELECT first_name, middle_name, last_name FROM users WHERE id = {$ids[2]}")->fetch();

            TestSuiteRunner::assertSame('Mononym', $r1['first_name']);
            TestSuiteRunner::assertSame('', $r1['last_name']);
            TestSuiteRunner::assertSame('Maria', $r2['first_name']);
            TestSuiteRunner::assertSame('Santos', $r2['last_name']);
            TestSuiteRunner::assertSame('Juan', $r3['first_name']);
            TestSuiteRunner::assertSame('Miguel Dela', $r3['middle_name']);
            TestSuiteRunner::assertSame('Cruz', $r3['last_name']);
        } finally {
            foreach ($ids as $id) {
                $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
            }
        }
    });

    $runner->test('rate limiter atomically increments hits within window', static function (): void {
        $pdo = get_db();
        $action = 'ci_rate_test_' . bin2hex(random_bytes(3));
        $scope = 'ci-scope@pup.edu.ph';

        // 3 allowed calls (limit = 5)
        enforce_rate_limit($action, 5, 60, null, true, $scope);
        enforce_rate_limit($action, 5, 60, null, true, $scope);
        enforce_rate_limit($action, 5, 60, null, true, $scope);

        $bucketKey = hash('sha256', "{$action}|scope:" . strtolower($scope));
        $stmt = $pdo->prepare('SELECT hits FROM rate_limits WHERE bucket_key = ?');
        $stmt->execute([$bucketKey]);
        $hits = (int) $stmt->fetchColumn();
        TestSuiteRunner::assertSame(3, $hits, 'Rate limiter should track exact atomic hit count.');

        $pdo->prepare('DELETE FROM rate_limits WHERE bucket_key = ?')->execute([$bucketKey]);
    });

    $runner->test('ScholarLocalXlsxBuilder produces valid OOXML workbook and neutralizes formula injection', static function (): void {
        $builder = new ScholarLocalXlsxBuilder();
        $builder->addSheet(
            'Audit:Logs/2026',
            'ScholarLocal Audit Export',
            'Generated for CI Verification',
            ['ID', 'Actor', 'Payload'],
            [
                [1, 'Admin', '=CMD|\' /C calc\'!A0'],
                [2, 'User', '  +1+1'],
                [3, 'User', '-2+3'],
                [4, 'User', '@SUM(A1:A2)'],
                [5, 'Normal', "Clean text\x07with control char"],
            ]
        );
        $xlsxBinary = $builder->build();
        TestSuiteRunner::assertTrue(str_starts_with($xlsxBinary, "PK\x03\x04"), 'XLSX output must start with PKZIP signature.');

        $tmpFile = tempnam(sys_get_temp_dir(), 'sl_xlsx_');
        TestSuiteRunner::assertTrue(is_string($tmpFile), 'Should create temp file for XLSX inspection.');
        file_put_contents($tmpFile, $xlsxBinary);

        try {
            $zip = new ZipArchive();
            TestSuiteRunner::assertSame(true, $zip->open($tmpFile), 'ZipArchive should open generated XLSX cleanly.');

            $requiredEntries = [
                '[Content_Types].xml',
                '_rels/.rels',
                'xl/workbook.xml',
                'xl/_rels/workbook.xml.rels',
                'xl/styles.xml',
                'xl/worksheets/sheet1.xml',
            ];
            foreach ($requiredEntries as $entry) {
                $xml = $zip->getFromName($entry);
                TestSuiteRunner::assertTrue(is_string($xml) && $xml !== '', "Missing XLSX entry: {$entry}");
                $dom = new DOMDocument();
                TestSuiteRunner::assertTrue(@$dom->loadXML($xml), "Invalid XML in {$entry}");
            }

            $sheetXml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
            $sheetDom = new DOMDocument();
            TestSuiteRunner::assertTrue(@$sheetDom->loadXML($sheetXml), 'Worksheet XML must parse cleanly.');
            $cellTexts = [];
            foreach ($sheetDom->getElementsByTagName('t') as $node) {
                $cellTexts[] = $node->textContent;
            }
            $joinedCells = implode("\n", $cellTexts);
            TestSuiteRunner::assertStringContains("'=CMD|", $joinedCells, 'Leading = formula must be neutralized.');
            TestSuiteRunner::assertStringContains("'  +1+1", $joinedCells, 'Leading whitespace + formula must be neutralized.');
            TestSuiteRunner::assertStringContains("'-2+3", $joinedCells, 'Leading - formula must be neutralized.');
            TestSuiteRunner::assertStringContains("'@SUM(A1:A2)", $joinedCells, 'Leading @ formula must be neutralized.');
            TestSuiteRunner::assertStringNotContains("\x07", $joinedCells, 'Control characters must be stripped.');
            $zip->close();
        } finally {
            @unlink($tmpFile);
        }

        // Empty builder fallback
        $emptyBuilder = new ScholarLocalXlsxBuilder();
        $emptyXlsx = $emptyBuilder->build();
        TestSuiteRunner::assertTrue(str_starts_with($emptyXlsx, "PK\x03\x04"), 'Empty XLSX builder should produce fallback sheet.');
    });

    $runner->test('bundled seed PDFs exist on disk and have valid %PDF header', static function (): void {
        $pdo = get_db();
        $rows = $pdo->query("SELECT id, pdf_filename FROM studies WHERE file_status = 'available' AND pdf_filename IS NOT NULL")->fetchAll();
        TestSuiteRunner::assertGreaterThan(0, count($rows), 'Seed DB should reference bundled PDFs.');

        foreach ($rows as $row) {
            $path = UPLOAD_DIR . '/' . basename((string) $row['pdf_filename']);
            TestSuiteRunner::assertTrue(is_file($path), "Bundled PDF missing: {$row['pdf_filename']}");
            $header = file_get_contents($path, false, null, 0, 5);
            TestSuiteRunner::assertSame('%PDF-', $header, "Invalid PDF header in {$row['pdf_filename']}");
        }
    });

    $runner->test('PDF author splitter and bundled PDF extraction handle valid and missing files', static function (): void {
        $authors = pdf_split_authors_string('Baldomero, Kier Justine D., Carlos, Sebastian Paul S.');
        TestSuiteRunner::assertCount(2, $authors);
        TestSuiteRunner::assertSame('Baldomero, Kier Justine D.', $authors[0]);
        TestSuiteRunner::assertSame('Carlos, Sebastian Paul S.', $authors[1]);

        $missing = extract_pdf_with_metadata(UPLOAD_DIR . '/does-not-exist-ci.pdf');
        TestSuiteRunner::assertFalse((bool) ($missing['ok'] ?? true), 'Missing PDF must return ok=false.');

        $samplePdf = UPLOAD_DIR . '/study-01-scholarlocal-tfidf.pdf';
        $pureText = pdf_extract_pure_php($samplePdf);
        TestSuiteRunner::assertGreaterThan(20, strlen($pureText), 'Pure-PHP PDF extractor should read bundled PDF.');

        $parsed = extract_pdf_with_metadata($samplePdf);
        TestSuiteRunner::assertTrue((bool) ($parsed['ok'] ?? false), 'Bundled PDF extraction should return ok=true.');
        TestSuiteRunner::assertTrue(is_array($parsed['metadata'] ?? null), 'Bundled PDF extraction should include metadata array.');
        $hasPdftotext = trim((string) @shell_exec('command -v pdftotext 2>/dev/null')) !== '';
        if ($hasPdftotext) {
            TestSuiteRunner::assertGreaterThan(20, strlen((string) ($parsed['text'] ?? '')), 'Bundled PDF should yield readable text when pdftotext is installed.');
        }
    });

    $runner->test('CLI scripts/recalculate_idf.php executes cleanly', static function (): void {
        $script = escapeshellarg(dirname(__DIR__) . '/scripts/recalculate_idf.php');
        $phpBin = escapeshellarg(PHP_BINARY);
        $output = [];
        $code = 0;
        exec("{$phpBin} {$script} 2>&1", $output, $code);
        $joined = implode("\n", $output);
        TestSuiteRunner::assertSame(0, $code, "recalculate_idf.php failed: {$joined}");
        TestSuiteRunner::assertStringContains('recalculation complete', $joined);
    });
}
