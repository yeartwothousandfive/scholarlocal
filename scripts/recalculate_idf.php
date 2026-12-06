<?php
declare(strict_types=1);

/**
 * Off-peak batch recalculation script for ScholarLocal TF-IDF & Global Corpus IDF.
 * Usage: php scripts/recalculate_idf.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/tfidf.php';

$pdo = get_db();
$stats = tfidf_recalculate_corpus($pdo);

echo sprintf(
    "[ScholarLocal] Batch TF-IDF/IDF recalculation complete: %d documents, %d vocabulary terms, %.2f ms\n",
    $stats['documents'],
    $stats['vocabulary'],
    $stats['elapsed_ms']
);