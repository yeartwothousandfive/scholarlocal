<?php
declare(strict_types=1);

/**
 * Unit & integration tests for ScholarLocal's full-document TF-IDF & Cosine Similarity engine.
 */

function register_tfidf_tests(TestSuiteRunner $runner): void
{
    $runner->setSuite('TF-IDF Search');

    $runner->test('token normalization preserves root e on nodes/files/devices and stems sibilant -es', static function (): void {
        TestSuiteRunner::assertSame('node', tfidf_normalize_token('nodes'));
        TestSuiteRunner::assertSame('file', tfidf_normalize_token('files'));
        TestSuiteRunner::assertSame('device', tfidf_normalize_token('devices'));
        TestSuiteRunner::assertSame('class', tfidf_normalize_token('classes'));
        TestSuiteRunner::assertSame('watch', tfidf_normalize_token('watches'));
        TestSuiteRunner::assertSame('study', tfidf_normalize_token('studies'));
        TestSuiteRunner::assertSame('monitor', tfidf_normalize_token('monitoring'));
        TestSuiteRunner::assertSame('process', tfidf_normalize_token('process'), 'Words ending in -ss must not lose trailing s.');
    });

    $runner->test('tokenization filters stopwords, lowercases text, and builds bigrams', static function (): void {
        $tokens = tfidf_tokenize('The Smart Monitoring System for Urban Hydroponics', true, true);
        TestSuiteRunner::assertTrue(in_array('smart', $tokens, true), 'Tokens should be lowercased.');
        TestSuiteRunner::assertTrue(in_array('monitor', $tokens, true), 'Gerund should be normalized.');
        TestSuiteRunner::assertTrue(in_array('hydroponic', $tokens, true), 'Plural should be normalized.');
        TestSuiteRunner::assertTrue(in_array('urban_hydroponic', $tokens, true), 'Adjacent unigrams should form bigrams.');
        TestSuiteRunner::assertFalse(in_array('the', $tokens, true), 'Base stopwords should be filtered.');
        TestSuiteRunner::assertFalse(in_array('for', $tokens, true), 'Base stopwords should be filtered.');
    });

    $runner->test('per-field weighted TF weights title higher than body without cross-field bigrams', static function (): void {
        $study = [
            'title'          => 'Quantum Microgrid',
            'authors'        => 'Dela Cruz',
            'keywords'       => '',
            'abstract'       => '',
            'program'        => 'DEET',
            'extracted_text' => 'Telemetry baseline telemetry baseline',
        ];
        $res = tfidf_document_weighted_tf($study);
        $tf = $res['tf'];

        TestSuiteRunner::assertTrue(isset($tf['quantum'], $tf['baseline']), 'Both title and body tokens should be present.');
        TestSuiteRunner::assertGreaterThan($tf['baseline'], $tf['quantum'], 'Title token (4x) should have higher TF weight than single-occurrence body token.');
        TestSuiteRunner::assertFalse(isset($tf['microgrid_dela']), 'Must not emit cross-field boundary bigrams.');
    });

    $runner->test('cosine similarity handles identical, orthogonal, and empty vectors', static function (): void {
        $vec = ['solar' => 1.5, 'microgrid' => 2.0];
        $same = tfidf_cosine_similarity($vec, $vec);
        TestSuiteRunner::assertTrue(abs($same - 1.0) < 0.0001, 'Identical vectors must have cosine similarity 1.0.');
        TestSuiteRunner::assertSame(0.0, tfidf_cosine_similarity($vec, ['hydroponic' => 1.0]));
        TestSuiteRunner::assertSame(0.0, tfidf_cosine_similarity([], $vec));
    });

    $runner->test('fulltext match enforces word boundaries and graduated field hierarchy', static function (): void {
        $railwayStudy = [
            'title'          => 'Automated Railway Track Defect Detection',
            'authors'        => 'Cruz, Mikaela',
            'keywords'       => 'Railway Safety, CNN',
            'abstract'       => 'Drainage and rail ballast monitoring.',
            'program'        => 'DRET',
            'extracted_text' => 'Trackside camera detects railway drainage anomalies.',
        ];
        // "ai" must NOT match inside "rAIlway" or "drAInage"
        $falseHit = tfidf_evaluate_fulltext_match($railwayStudy, 'ai');
        TestSuiteRunner::assertSame(0.0, $falseHit['phrase_score'], 'Short query "ai" must not false-match inside "railway" or "drainage".');

        $titleHit = tfidf_evaluate_fulltext_match($railwayStudy, 'Railway Track');
        $authorHit = tfidf_evaluate_fulltext_match($railwayStudy, 'Mikaela');
        $abstractHit = tfidf_evaluate_fulltext_match($railwayStudy, 'ballast');
        $bodyHit = tfidf_evaluate_fulltext_match($railwayStudy, 'Trackside camera');

        TestSuiteRunner::assertSame(0.40, $titleHit['phrase_score']);
        TestSuiteRunner::assertSame(0.32, $authorHit['phrase_score']);
        TestSuiteRunner::assertSame(0.24, $abstractHit['phrase_score']);
        TestSuiteRunner::assertSame(0.16, $bodyHit['phrase_score']);
        TestSuiteRunner::assertSame('full_text', $bodyHit['source']);
        TestSuiteRunner::assertStringContains('Trackside camera', $bodyHit['snippet']);
    });

    $runner->test('tfidf_rank_studies ranks relevant title/author matches first and handles edge queries', static function (): void {
        $corpus = [
            [
                'id'             => 1,
                'title'          => 'Barangay Health Awareness Web Portal',
                'authors'        => 'Dela Cruz, Juan',
                'keywords'       => 'health, web, barangay',
                'abstract'       => 'Shares health advisories for local residents.',
                'program'        => 'DIT',
                'extracted_text' => 'Community clinic web portal.',
            ],
            [
                'id'             => 2,
                'title'          => 'Inventory Tracking for Campus Supply Office',
                'authors'        => 'Santos, Maria',
                'keywords'       => 'inventory, supply',
                'abstract'       => 'Tracks office equipment and consumables.',
                'program'        => 'DOMT',
                'extracted_text' => 'References the barangay health work by Dela Cruz, Juan.',
            ],
        ];

        $ranked = tfidf_rank_studies($corpus, 'Dela Cruz');
        TestSuiteRunner::assertCount(2, $ranked);
        TestSuiteRunner::assertSame(1, $ranked[0]['id'], 'Author-matched study should outrank body-only citation.');
        TestSuiteRunner::assertGreaterThan($ranked[1]['score'], $ranked[0]['score']);

        TestSuiteRunner::assertCount(0, tfidf_rank_studies($corpus, '   '), 'Whitespace query should return empty list.');
        TestSuiteRunner::assertCount(0, tfidf_rank_studies([], 'health'), 'Empty corpus should return empty list.');
    });

    $runner->test('database-backed TF-IDF corpus rebuild, indexed search, incremental update, and related studies', static function (): void {
        $pdo = get_db();
        $stats = tfidf_recalculate_corpus($pdo, false);
        TestSuiteRunner::assertGreaterThan(0, $stats['documents'], 'Seeded DB should index approved studies.');
        TestSuiteRunner::assertGreaterThan(10, $stats['vocabulary'], 'Corpus IDF should contain vocabulary terms.');

        $ranked = tfidf_rank_studies_indexed($pdo, 'TF-IDF Cosine Similarity');
        TestSuiteRunner::assertGreaterThan(0, count($ranked), 'Indexed search should return matches.');
        TestSuiteRunner::assertSame(1, (int) $ranked[0]['id'], 'ScholarLocal TF-IDF study should rank #1.');

        // Filter subset test
        $filtered = tfidf_rank_studies_indexed($pdo, 'hydroponics', [2]);
        TestSuiteRunner::assertCount(1, $filtered);
        TestSuiteRunner::assertSame(2, (int) $filtered[0]['id']);

        // Empty candidate subset returns empty immediately
        TestSuiteRunner::assertCount(0, tfidf_rank_studies_indexed($pdo, 'hydroponics', []));

        // Related studies lookup
        $related = tfidf_related_studies_indexed($pdo, 1, 3);
        TestSuiteRunner::assertTrue(count($related) <= 3, 'Related studies must respect limit.');
        foreach ($related as $rel) {
            TestSuiteRunner::assertFalse((int) $rel['study']['id'] === 1, 'Related studies must exclude target study itself.');
        }

        // Incremental index + remove lifecycle on temporary study
        $slug = 'ci-temp-study-' . bin2hex(random_bytes(4));
        $pdo->prepare(
            "INSERT INTO studies (slug, title, authors, year, program, abstract, keywords, extracted_text, file_status, review_status)
             VALUES (?, 'UniqueZirconiumQuantumTelemetry Probe', 'Test Author', 2026, 'DIT', 'Measures zirconium telemetry.', 'zirconium, probe', 'zirconium telemetry details', 'metadata-only', 'approved')"
        )->execute([$slug]);
        $tempId = (int) $pdo->lastInsertId();

        try {
            $studyRow = $pdo->query("SELECT * FROM studies WHERE id = {$tempId}")->fetch();
            tfidf_index_study($pdo, $studyRow);

            $found = tfidf_rank_studies_indexed($pdo, 'UniqueZirconiumQuantumTelemetry');
            TestSuiteRunner::assertCount(1, $found, 'Incrementally indexed study should be immediately searchable.');
            TestSuiteRunner::assertSame($tempId, (int) $found[0]['id']);

            tfidf_remove_study_index($pdo, $tempId);
            $afterRemove = $pdo->query("SELECT COUNT(*) FROM study_vectors WHERE study_id = {$tempId}")->fetchColumn();
            TestSuiteRunner::assertSame(0, (int) $afterRemove, 'Removed study vector should be deleted.');
        } finally {
            $pdo->prepare('DELETE FROM studies WHERE id = ?')->execute([$tempId]);
        }
    });
}
