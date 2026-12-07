<?php
declare(strict_types=1);

/**
 * TF-IDF and Cosine Similarity Engine for ScholarLocal
 * Supports diacritic folding, stop-word removal, suffix normalization/stemming, and unigrams + bigrams.
 */

const BASE_STOP_WORDS = [
    'a', 'an', 'and', 'are', 'as', 'at', 'be', 'by', 'for', 'from',
    'has', 'have', 'in', 'into', 'is', 'it', 'its', 'of', 'on', 'or',
    'that', 'the', 'their', 'this', 'to', 'using', 'was', 'were', 'with',
];

const DOMAIN_STOP_WORDS = [
    'study', 'research', 'system', 'based', 'pup', 'itech', 'philippines',
];

const STOP_WORDS = [
    ...BASE_STOP_WORDS,
    ...DOMAIN_STOP_WORDS,
];

function tfidf_fold_ascii(string $text): string
{
    $lower = mb_strtolower($text, 'UTF-8');
    if (function_exists('iconv')) {
        $trans = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $lower);
        if (is_string($trans) && $trans !== '') {
            return $trans;
        }
    }
    return $lower;
}

function tfidf_normalize_token(string $token): string
{
    $len = strlen($token);
    if ($len > 5 && str_ends_with($token, 'ies')) {
        return substr($token, 0, -3) . 'y';
    }
    if ($len > 5 && str_ends_with($token, 'ing')) {
        return substr($token, 0, -3);
    }
    if ($len > 4 && str_ends_with($token, 'ed')) {
        return substr($token, 0, -2);
    }
    if ($len > 4 && str_ends_with($token, 'es')) {
        return substr($token, 0, -2);
    }
    if ($len > 3 && str_ends_with($token, 's') && !str_ends_with($token, 'ss')) {
        return substr($token, 0, -1);
    }
    return $token;
}

/**
 * Tokenize text into normalized unigrams and bigrams.
 * @return string[]
 */
function tfidf_tokenize(string $text, bool $includeBigrams = true, bool $useDomainStopWords = true): array
{
    static $fullStopMap = null;
    static $baseStopMap = null;
    if ($fullStopMap === null) {
        $fullStopMap = array_flip(STOP_WORDS);
        $baseStopMap = array_flip(BASE_STOP_WORDS);
    }
    $stopMap = $useDomainStopWords ? $fullStopMap : $baseStopMap;

    $folded = tfidf_fold_ascii($text);
    $parts = preg_split('/[^a-z0-9]+/', $folded, -1, PREG_SPLIT_NO_EMPTY);
    if (!$parts) {
        return [];
    }

    $unigrams = [];
    foreach ($parts as $part) {
        if (strlen($part) <= 1 || isset($stopMap[$part])) {
            continue;
        }
        $unigrams[] = tfidf_normalize_token($part);
    }

    if (!$includeBigrams || count($unigrams) < 2) {
        return $unigrams;
    }

    $tokens = $unigrams;
    $count = count($unigrams);
    for ($i = 0; $i < $count - 1; $i++) {
        $tokens[] = $unigrams[$i] . '_' . $unigrams[$i + 1];
    }
    return $tokens;
}

/**
 * Build weighted token list for a study record.
 * @return string[]
 */
function tfidf_document_tokens(array $study, bool $useDomainStopWords = true): array
{
    $keywords = is_array($study['keywords'] ?? null)
        ? implode(' ', $study['keywords'])
        : (string) ($study['keywords'] ?? '');

    $weightedText = implode(' ', [
        $study['title'] ?? '',
        $study['title'] ?? '',
        $study['title'] ?? '',
        $keywords,
        $keywords,
        $study['abstract'] ?? '',
        $study['authors'] ?? '',
        $study['program'] ?? '',
        $study['extracted_text'] ?? '',
    ]);

    return tfidf_tokenize($weightedText, true, $useDomainStopWords);
}

/**
 * Compute smoothed IDF map across all token sets.
 * @param array<int, string[]> $tokenSets
 * @return array<string, float>
 */
function tfidf_build_idf(array $tokenSets): array
{
    $docCount = count($tokenSets);
    $df = [];

    foreach ($tokenSets as $tokens) {
        $unique = array_unique($tokens);
        foreach ($unique as $token) {
            $df[$token] = ($df[$token] ?? 0) + 1;
        }
    }

    $idf = [];
    foreach ($df as $token => $freq) {
        $idf[$token] = log(($docCount + 1) / ($freq + 1)) + 1.0;
    }
    return $idf;
}

/**
 * Vectorize a token list into TF-IDF weights.
 * @param string[] $tokens
 * @param array<string, float> $idf
 * @return array<string, float>
 */
function tfidf_vectorize(array $tokens, array $idf): array
{
    $length = max(count($tokens), 1);
    $counts = array_count_values($tokens);
    $vector = [];

    foreach ($counts as $token => $count) {
        if (isset($idf[$token])) {
            $vector[$token] = ($count / $length) * $idf[$token];
        }
    }
    return $vector;
}

/**
 * Cosine similarity between two sparse TF-IDF vectors in [0.0, 1.0].
 * @param array<string, float> $left
 * @param array<string, float> $right
 */
function tfidf_cosine_similarity(array $left, array $right): float
{
    if (empty($left) || empty($right)) {
        return 0.0;
    }

    $dot = 0.0;
    $leftMag = 0.0;
    $rightMag = 0.0;

    foreach ($left as $token => $val) {
        $leftMag += $val * $val;
        if (isset($right[$token])) {
            $dot += $val * $right[$token];
        }
    }

    foreach ($right as $val) {
        $rightMag += $val * $val;
    }

    if ($leftMag <= 0.0 || $rightMag <= 0.0) {
        return 0.0;
    }

    return $dot / (sqrt($leftMag) * sqrt($rightMag));
}

/**
 * Rank candidate studies against a search query using TF-IDF and Cosine Similarity.
 * Optional $corpusStudies allows computing global IDF across the entire archive even when metadata filters narrow $studies.
 *
 * @param array<int, array<string, mixed>> $studies
 * @param array<int, array<string, mixed>>|null $corpusStudies
 * @return array<int, array{id: int|string, score: float}>
 */
function tfidf_rank_studies(array $studies, string $query, ?array $corpusStudies = null): array
{
    $query = trim($query);
    if ($query === '' || empty($studies)) {
        return [];
    }

    $useDomainStopWords = true;
    $queryTokens = tfidf_tokenize($query, true, true);
    // Fallback: if the user searched only domain stopwords (e.g. "PUP ITECH" or "research system"), retry without domain stopwords
    if (empty($queryTokens)) {
        $useDomainStopWords = false;
        $queryTokens = tfidf_tokenize($query, true, false);
        if (empty($queryTokens)) {
            return [];
        }
    }

    $idfSource = ($corpusStudies !== null && !empty($corpusStudies)) ? $corpusStudies : $studies;
    $corpusTokenSets = [];
    foreach ($idfSource as $idx => $doc) {
        $corpusTokenSets[$idx] = tfidf_document_tokens($doc, $useDomainStopWords);
    }
    $idf = tfidf_build_idf($corpusTokenSets);

    $queryVector = tfidf_vectorize($queryTokens, $idf);
    if (empty($queryVector)) {
        return [];
    }

    $results = [];
    foreach ($studies as $study) {
        $docTokens = tfidf_document_tokens($study, $useDomainStopWords);
        $docVector = tfidf_vectorize($docTokens, $idf);
        $score = tfidf_cosine_similarity($queryVector, $docVector);
        if ($score > 0.0) {
            $results[] = [
                'id'    => $study['id'],
                'score' => round($score, 4),
            ];
        }
    }

    usort($results, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
    return $results;
}

/**
 * Find top N related studies for a target study using Cosine Similarity.
 * @param array<int, array<string, mixed>> $studies
 * @return array<int, array{study: array<string, mixed>, score: float}>
 */
function tfidf_related_studies(array $studies, int|string $targetId, int $limit = 3): array
{
    if (count($studies) < 2) {
        return [];
    }

    $tokenSets = [];
    $targetIdx = null;
    foreach ($studies as $idx => $study) {
        $tokenSets[$idx] = tfidf_document_tokens($study);
        if ((string) $study['id'] === (string) $targetId) {
            $targetIdx = $idx;
        }
    }

    if ($targetIdx === null) {
        return [];
    }

    $idf = tfidf_build_idf($tokenSets);
    $targetVector = tfidf_vectorize($tokenSets[$targetIdx], $idf);

    $matches = [];
    foreach ($studies as $idx => $study) {
        if ($idx === $targetIdx) {
            continue;
        }
        $candidateVector = tfidf_vectorize($tokenSets[$idx], $idf);
        $score = tfidf_cosine_similarity($targetVector, $candidateVector);
        if ($score > 0.0) {
            $matches[] = [
                'study' => $study,
                'score' => round($score, 4),
            ];
        }
    }

    usort($matches, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
    return array_slice($matches, 0, $limit);
}

/**
 * Compute raw normalized Term Frequency (TF) map for a token array.
 *
 * @param string[] $tokens
 * @return array<string, float>
 */
function tfidf_compute_tf(array $tokens): array
{
    $length = max(count($tokens), 1);
    $counts = array_count_values($tokens);
    $tf = [];
    foreach ($counts as $token => $count) {
        $tf[(string) $token] = $count / $length;
    }
    return $tf;
}

/**
 * Full batch recalculation of per-document TF vectors and global corpus IDF statistics.
 * Designed for off-peak scheduled runs (`scripts/recalculate_idf.php`) and Admin re-index actions.
 *
 * @return array{documents: int, vocabulary: int, elapsed_ms: float}
 */
function tfidf_recalculate_corpus(PDO $pdo): array
{
    $start = microtime(true);
    $studies = $pdo->query("SELECT id, title, authors, year, program, abstract, keywords, extracted_text FROM studies WHERE review_status = 'approved'")->fetchAll();

    $docCount = count($studies);
    $df = [];
    $tfById = [];

    foreach ($studies as $study) {
        $sid = (int) $study['id'];
        $tokens = tfidf_document_tokens($study, true);
        $tf = tfidf_compute_tf($tokens);
        $tfById[$sid] = ['count' => count($tokens), 'tf' => $tf];
        foreach (array_keys($tf) as $token) {
            $df[$token] = ($df[$token] ?? 0) + 1;
        }
    }

    $pdo->beginTransaction();
    try {
        $pdo->exec('DELETE FROM study_vectors');
        $pdo->exec('DELETE FROM corpus_idf');

        $insVec = $pdo->prepare('INSERT INTO study_vectors (study_id, token_count, tf_json) VALUES (?, ?, ?)');
        foreach ($tfById as $sid => $info) {
            $insVec->execute([$sid, $info['count'], json_encode($info['tf'], JSON_UNESCAPED_UNICODE)]);
        }

        $insIdf = $pdo->prepare('INSERT INTO corpus_idf (token, df, idf) VALUES (?, ?, ?)');
        foreach ($df as $token => $freq) {
            $idfVal = log(($docCount + 1) / ($freq + 1)) + 1.0;
            $insIdf->execute([(string) $token, $freq, $idfVal]);
        }

        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $ex;
    }

    return [
        'documents'  => $docCount,
        'vocabulary' => count($df),
        'elapsed_ms' => round((microtime(true) - $start) * 1000, 2),
    ];
}

/**
 * Incrementally update a single study's TF vector and global corpus IDF statistics.
 */
function tfidf_index_study(PDO $pdo, array $study): void
{
    $sid = (int) ($study['id'] ?? 0);
    if ($sid <= 0) {
        return;
    }

    if (($study['review_status'] ?? 'approved') !== 'approved') {
        tfidf_remove_study_index($pdo, $sid);
        return;
    }

    $oldVecStmt = $pdo->prepare('SELECT tf_json FROM study_vectors WHERE study_id = ? LIMIT 1');
    $oldVecStmt->execute([$sid]);
    $oldRow = $oldVecStmt->fetch();
    $oldTokens = $oldRow ? array_keys(json_decode((string) $oldRow['tf_json'], true) ?: []) : [];

    $newTokens = tfidf_document_tokens($study, true);
    $newTf = tfidf_compute_tf($newTokens);
    $newTokenKeys = array_keys($newTf);

    $removed = array_diff($oldTokens, $newTokenKeys);
    $added = array_diff($newTokenKeys, $oldTokens);

    $docCount = (int) $pdo->query("SELECT COUNT(*) FROM studies WHERE review_status = 'approved'")->fetchColumn();

    $upsertVec = DB_DRIVER === 'sqlite'
        ? 'INSERT OR REPLACE INTO study_vectors (study_id, token_count, tf_json, updated_at) VALUES (?, ?, ?, CURRENT_TIMESTAMP)'
        : 'REPLACE INTO study_vectors (study_id, token_count, tf_json, updated_at) VALUES (?, ?, ?, CURRENT_TIMESTAMP)';
    $pdo->prepare($upsertVec)->execute([$sid, count($newTokens), json_encode($newTf, JSON_UNESCAPED_UNICODE)]);

    $selIdf = $pdo->prepare('SELECT df FROM corpus_idf WHERE token = ? LIMIT 1');
    $upsertIdf = DB_DRIVER === 'sqlite'
        ? 'INSERT OR REPLACE INTO corpus_idf (token, df, idf, updated_at) VALUES (?, ?, ?, CURRENT_TIMESTAMP)'
        : 'REPLACE INTO corpus_idf (token, df, idf, updated_at) VALUES (?, ?, ?, CURRENT_TIMESTAMP)';
    $updIdfStmt = $pdo->prepare($upsertIdf);
    $delIdfStmt = $pdo->prepare('DELETE FROM corpus_idf WHERE token = ?');

    // Incremental DF & IDF adjustment for removed tokens
    foreach ($removed as $tok) {
        $tokStr = (string) $tok;
        $selIdf->execute([$tokStr]);
        $cur = $selIdf->fetch();
        if (!$cur) {
            continue;
        }
        $newDf = (int) $cur['df'] - 1;
        if ($newDf <= 0) {
            $delIdfStmt->execute([$tokStr]);
        } else {
            $idfVal = log(($docCount + 1) / ($newDf + 1)) + 1.0;
            $updIdfStmt->execute([$tokStr, $newDf, $idfVal]);
        }
    }

    // Incremental DF & IDF adjustment for added tokens
    foreach ($added as $tok) {
        $tokStr = (string) $tok;
        $selIdf->execute([$tokStr]);
        $cur = $selIdf->fetch();
        $newDf = ($cur ? (int) $cur['df'] : 0) + 1;
        $idfVal = log(($docCount + 1) / ($newDf + 1)) + 1.0;
        $updIdfStmt->execute([$tokStr, $newDf, $idfVal]);
    }
}

/**
 * Remove a study from the TF vector index and decrement/recalculate affected global DF & IDF values.
 */
function tfidf_remove_study_index(PDO $pdo, int $studyId): void
{
    $stmt = $pdo->prepare('SELECT tf_json FROM study_vectors WHERE study_id = ? LIMIT 1');
    $stmt->execute([$studyId]);
    $row = $stmt->fetch();
    if (!$row) {
        return;
    }
    $oldTokens = array_keys(json_decode((string) $row['tf_json'], true) ?: []);
    $pdo->prepare('DELETE FROM study_vectors WHERE study_id = ?')->execute([$studyId]);

    $docCount = max(0, (int) $pdo->query("SELECT COUNT(*) FROM studies WHERE review_status = 'approved' AND id != " . (int) $studyId)->fetchColumn());
    $selIdf = $pdo->prepare('SELECT df FROM corpus_idf WHERE token = ? LIMIT 1');
    $updIdf = $pdo->prepare('UPDATE corpus_idf SET df = ?, idf = ?, updated_at = CURRENT_TIMESTAMP WHERE token = ?');
    $delIdf = $pdo->prepare('DELETE FROM corpus_idf WHERE token = ?');

    foreach ($oldTokens as $tok) {
        $tokStr = (string) $tok;
        $selIdf->execute([$tokStr]);
        $cur = $selIdf->fetch();
        if (!$cur) {
            continue;
        }
        $newDf = (int) $cur['df'] - 1;
        if ($newDf <= 0) {
            $delIdf->execute([$tokStr]);
        } else {
            $idfVal = log(($docCount + 1) / ($newDf + 1)) + 1.0;
            $updIdf->execute([$newDf, $idfVal, $tokStr]);
        }
    }
}

/**
 * Fast indexed TF-IDF + Cosine Similarity search using precomputed study_vectors and corpus_idf.
 *
 * @param int[]|null $candidateIds Optional filter subset (e.g., from program/year/author filters)
 * @return array<int, array{id: int, score: float}>
 */
function tfidf_rank_studies_indexed(PDO $pdo, string $query, ?array $candidateIds = null): array
{
    $query = trim($query);
    if ($query === '') {
        return [];
    }

    $queryTokens = tfidf_tokenize($query, true, true);
    if (empty($queryTokens)) {
        // Fallback for domain-stopword-only queries (e.g. "PUP ITECH")
        $all = $pdo->query("SELECT id, title, authors, program, abstract, keywords, extracted_text FROM studies WHERE review_status = 'approved'")->fetchAll();
        $filtered = $candidateIds !== null
            ? array_values(array_filter($all, static fn(array $s): bool => in_array((int) $s['id'], $candidateIds, true)))
            : $all;
        return tfidf_rank_studies($filtered, $query, $all);
    }

    // Seed precomputed index on first run if study_vectors or corpus_idf is empty
    $vecCount = (int) $pdo->query('SELECT COUNT(*) FROM study_vectors')->fetchColumn();
    $idfCount = (int) $pdo->query('SELECT COUNT(*) FROM corpus_idf')->fetchColumn();
    if ($vecCount === 0 || $idfCount === 0) {
        $approvedCount = (int) $pdo->query("SELECT COUNT(*) FROM studies WHERE review_status = 'approved'")->fetchColumn();
        if ($approvedCount > 0) {
            tfidf_recalculate_corpus($pdo);
        }
    }

    // Load IDF only for query tokens
    $uniqueQ = array_values(array_unique($queryTokens));
    $placeholders = implode(',', array_fill(0, count($uniqueQ), '?'));
    $idfStmt = $pdo->prepare("SELECT token, idf FROM corpus_idf WHERE token IN ({$placeholders})");
    $idfStmt->execute($uniqueQ);
    $queryIdf = [];
    foreach ($idfStmt->fetchAll() as $row) {
        $queryIdf[(string) $row['token']] = (float) $row['idf'];
    }
    if (empty($queryIdf)) {
        return [];
    }

    $queryVector = tfidf_vectorize($queryTokens, $queryIdf);
    if (empty($queryVector)) {
        return [];
    }

    // Load full IDF map for document vector magnitudes
    $allIdf = [];
    foreach ($pdo->query('SELECT token, idf FROM corpus_idf')->fetchAll() as $row) {
        $allIdf[(string) $row['token']] = (float) $row['idf'];
    }

    if ($candidateIds !== null) {
        if (empty($candidateIds)) {
            return [];
        }
        $idPlaceholders = implode(',', array_fill(0, count($candidateIds), '?'));
        $vecStmt = $pdo->prepare("SELECT study_id, tf_json FROM study_vectors WHERE study_id IN ({$idPlaceholders})");
        $vecStmt->execute(array_values($candidateIds));
        $vecRows = $vecStmt->fetchAll();
    } else {
        $vecRows = $pdo->query('SELECT study_id, tf_json FROM study_vectors')->fetchAll();
    }

    $queryMag = 0.0;
    foreach ($queryVector as $val) {
        $queryMag += $val * $val;
    }
    $queryMag = sqrt($queryMag);
    if ($queryMag <= 0.0) {
        return [];
    }

    $results = [];
    foreach ($vecRows as $row) {
        $tfMap = json_decode((string) $row['tf_json'], true);
        if (!is_array($tfMap) || empty($tfMap)) {
            continue;
        }
        $dot = 0.0;
        $docMagSq = 0.0;
        foreach ($tfMap as $tok => $tfVal) {
            $w = (float) $tfVal * ($allIdf[$tok] ?? 1.0);
            $docMagSq += $w * $w;
            if (isset($queryVector[$tok])) {
                $dot += $queryVector[$tok] * $w;
            }
        }
        if ($dot > 0.0 && $docMagSq > 0.0) {
            $score = $dot / ($queryMag * sqrt($docMagSq));
            $results[] = [
                'id'    => (int) $row['study_id'],
                'score' => round($score, 4),
            ];
        }
    }

    usort($results, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
    return $results;
}