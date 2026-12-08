<?php
declare(strict_types=1);

/**
 * Full-Document Graduated TF-IDF, Cosine Similarity & Phrase/Name Search Engine for ScholarLocal
 *
 * Field TF Weights (per-field weighted tokenization without artificial cross-field bigrams):
 *   Title          = 4.0x
 *   Authors        = 2.5x
 *   Keywords       = 2.5x
 *   Abstract       = 1.5x
 *   Program        = 1.0x
 *   Full PDF Body  = 1.0x
 *
 * Graduated Phrase / Name Boosts:
 *   Exact match in Title              = +0.40
 *   Exact match in Authors / Keywords = +0.32
 *   Exact match in Abstract           = +0.24
 *   All query words in Metadata       = +0.18
 *   Exact match in Full PDF Body      = +0.16
 *   All query words in Full PDF Body  = +0.10
 *   Partial words in PDF Body only    = up to +0.06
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

const FIELD_TF_WEIGHTS = [
    'title'          => 4.0,
    'authors'        => 2.5,
    'keywords'       => 2.5,
    'abstract'       => 1.5,
    'program'        => 1.0,
    'extracted_text' => 1.0,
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
 * Compute per-field weighted normalized TF map for a study record.
 * Tokenizes each field separately to apply exact field weights (Title 4x, Authors/Keywords 2.5x,
 * Abstract 1.5x, Program/Body 1x) without introducing cross-field boundary bigrams.
 *
 * @return array{tf: array<string, float>, token_count: int}
 */
function tfidf_document_weighted_tf(array $study, bool $useDomainStopWords = true): array
{
    $keywords = is_array($study['keywords'] ?? null)
        ? implode(' ', $study['keywords'])
        : (string) ($study['keywords'] ?? '');

    $fields = [
        'title'          => (string) ($study['title'] ?? ''),
        'authors'        => (string) ($study['authors'] ?? ''),
        'keywords'       => $keywords,
        'abstract'       => (string) ($study['abstract'] ?? ''),
        'program'        => (string) ($study['program'] ?? ''),
        'extracted_text' => (string) ($study['extracted_text'] ?? ''),
    ];

    $weightedCounts = [];
    $totalWeight = 0.0;
    $rawTokenCount = 0;

    foreach ($fields as $fieldName => $text) {
        if (trim($text) === '') {
            continue;
        }
        $weight = FIELD_TF_WEIGHTS[$fieldName] ?? 1.0;
        if ($fieldName === 'extracted_text') {
            // Keep 100% of body unigrams (every word/name stays searchable),
            // and keep body bigrams appearing >= 2 times to prevent corpus_idf bloat.
            $unigrams = tfidf_tokenize($text, false, $useDomainStopWords);
            $uCount = count($unigrams);
            $rawTokenCount += $uCount;
            foreach ($unigrams as $u) {
                $weightedCounts[$u] = ($weightedCounts[$u] ?? 0.0) + $weight;
                $totalWeight += $weight;
            }
            if ($uCount >= 2) {
                $bigramCounts = [];
                for ($i = 0; $i < $uCount - 1; $i++) {
                    $bg = $unigrams[$i] . '_' . $unigrams[$i + 1];
                    $bigramCounts[$bg] = ($bigramCounts[$bg] ?? 0) + 1;
                }
                foreach ($bigramCounts as $bg => $cnt) {
                    if ($cnt >= 2) {
                        $rawTokenCount += $cnt;
                        $weightedCounts[$bg] = ($weightedCounts[$bg] ?? 0.0) + ($cnt * $weight);
                        $totalWeight += ($cnt * $weight);
                    }
                }
            }
        } else {
            $tokens = tfidf_tokenize($text, true, $useDomainStopWords);
            $rawTokenCount += count($tokens);
            foreach ($tokens as $tok) {
                $weightedCounts[$tok] = ($weightedCounts[$tok] ?? 0.0) + $weight;
                $totalWeight += $weight;
            }
        }
    }

    if ($totalWeight <= 0.0) {
        return ['tf' => [], 'token_count' => 0];
    }

    $tf = [];
    foreach ($weightedCounts as $tok => $wCount) {
        $tf[(string) $tok] = $wCount / $totalWeight;
    }

    return [
        'tf'          => $tf,
        'token_count' => $rawTokenCount,
    ];
}

/**
 * Backward-compatible helper returning unique/flat token list for a study.
 * @return string[]
 */
function tfidf_document_tokens(array $study, bool $useDomainStopWords = true): array
{
    $weighted = tfidf_document_weighted_tf($study, $useDomainStopWords);
    return array_keys($weighted['tf']);
}

/**
 * Compute smoothed IDF map across precomputed TF maps or token lists.
 * @param array<int, array<string, float>|string[]> $docItems
 * @return array<string, float>
 */
function tfidf_build_idf(array $docItems): array
{
    $docCount = count($docItems);
    $df = [];

    foreach ($docItems as $item) {
        $unique = array_is_list($item) ? array_unique($item) : array_keys($item);
        foreach ($unique as $token) {
            $tokStr = (string) $token;
            $df[$tokStr] = ($df[$tokStr] ?? 0) + 1;
        }
    }

    $idf = [];
    foreach ($df as $token => $freq) {
        $idf[$token] = log(($docCount + 1) / ($freq + 1)) + 1.0;
    }
    return $idf;
}

/**
 * Vectorize a token list OR precomputed TF map into TF-IDF weights.
 * @param array<string, float>|string[] $tokensOrTf
 * @param array<string, float> $idf
 * @return array<string, float>
 */
function tfidf_vectorize(array $tokensOrTf, array $idf): array
{
    if (empty($tokensOrTf)) {
        return [];
    }

    $vector = [];
    if (!array_is_list($tokensOrTf)) {
        foreach ($tokensOrTf as $token => $tfVal) {
            if (isset($idf[$token])) {
                $vector[$token] = (float) $tfVal * $idf[$token];
            }
        }
        return $vector;
    }

    $length = max(count($tokensOrTf), 1);
    $counts = array_count_values($tokensOrTf);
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
 * Evaluates graduated per-field exact phrase and multi-word matches across Title,
 * Authors/Keywords, Abstract, and Full PDF Body, returning a context snippet when matched in the body.
 *
 * @return array{source: string, snippet: string, phrase_score: float}
 */
function tfidf_evaluate_fulltext_match(array $study, string $query): array
{
    $cleanQuery = trim(preg_replace('/\s+/', ' ', $query) ?? '');
    if ($cleanQuery === '') {
        return ['source' => 'none', 'snippet' => '', 'phrase_score' => 0.0];
    }

    $foldedQuery = tfidf_fold_ascii($cleanQuery);
    $queryWords = array_values(array_filter(
        preg_split('/[^a-z0-9]+/', $foldedQuery, -1, PREG_SPLIT_NO_EMPTY) ?: [],
        static fn(string $w): bool => strlen($w) >= 2
    ));

    $foldedTitle = tfidf_fold_ascii((string) ($study['title'] ?? ''));
    $foldedAuthorsKeywords = tfidf_fold_ascii(
        (string) ($study['authors'] ?? '') . ' ' . (string) ($study['keywords'] ?? '')
    );
    $foldedAbstract = tfidf_fold_ascii((string) ($study['abstract'] ?? ''));
    $foldedMeta = trim($foldedTitle . ' ' . $foldedAuthorsKeywords . ' ' . $foldedAbstract);

    $bodyText = trim((string) ($study['extracted_text'] ?? ''));
    $foldedBody = $bodyText !== '' ? tfidf_fold_ascii($bodyText) : '';

    $titleExact = ($foldedQuery !== '' && str_contains($foldedTitle, $foldedQuery));
    $authorKwExact = ($foldedQuery !== '' && str_contains($foldedAuthorsKeywords, $foldedQuery));
    $abstractExact = ($foldedQuery !== '' && str_contains($foldedAbstract, $foldedQuery));
    $bodyExact = ($foldedBody !== '' && $foldedQuery !== '' && str_contains($foldedBody, $foldedQuery));

    $metaWordHits = 0;
    $bodyWordHits = 0;
    $totalWords = count($queryWords);
    foreach ($queryWords as $w) {
        if (str_contains($foldedMeta, $w)) {
            $metaWordHits++;
        }
        if ($foldedBody !== '' && str_contains($foldedBody, $w)) {
            $bodyWordHits++;
        }
    }

    $metaAllWords = ($totalWords > 0 && $metaWordHits === $totalWords);
    $bodyAllWords = ($totalWords > 0 && $bodyWordHits === $totalWords);

    // Graduated hierarchy: Title > Authors/Keywords > Abstract > All Meta > Body Exact > Body All > Body Partial
    $phraseScore = 0.0;
    $source = 'none';
    $snippet = '';

    if ($titleExact) {
        $phraseScore = 0.40;
        $source = 'metadata';
    } elseif ($authorKwExact) {
        $phraseScore = 0.32;
        $source = 'metadata';
    } elseif ($abstractExact) {
        $phraseScore = 0.24;
        $source = 'metadata';
    } elseif ($metaAllWords && $totalWords >= 2) {
        $phraseScore = 0.18;
        $source = 'metadata';
    } elseif ($bodyExact) {
        $phraseScore = 0.16;
        $source = 'full_text';
    } elseif ($bodyAllWords) {
        $phraseScore = 0.10;
        $source = 'full_text';
    } elseif ($bodyWordHits > 0 && $metaWordHits === 0) {
        $phraseScore = round(0.06 * ($bodyWordHits / max(1, $totalWords)), 4);
        $source = 'full_text';
    }

    // Build highlighted context snippet whenever the PDF body matched and title/authors/keywords didn't already exact-match
    if ($bodyText !== '' && ($source === 'full_text' || (!$titleExact && !$authorKwExact && ($bodyExact || $bodyAllWords)))) {
        $pos = false;
        if ($bodyExact) {
            $pos = mb_stripos($bodyText, $cleanQuery, 0, 'UTF-8');
            if ($pos === false) {
                $pos = strpos($foldedBody, $foldedQuery);
            }
        }
        if ($pos === false && !empty($queryWords)) {
            $sortedWords = $queryWords;
            usort($sortedWords, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
            foreach ($sortedWords as $w) {
                $p = mb_stripos($bodyText, $w, 0, 'UTF-8');
                if ($p !== false) {
                    $pos = $p;
                    break;
                }
            }
        }
        if ($pos !== false) {
            $start = max(0, (int) $pos - 85);
            $rawSlice = mb_substr($bodyText, $start, 220, 'UTF-8');
            $rawSlice = trim(preg_replace('/\s+/', ' ', $rawSlice) ?? '');
            if ($start > 0) {
                $rawSlice = '…' . ltrim($rawSlice);
            }
            if ($start + 220 < mb_strlen($bodyText, 'UTF-8')) {
                $rawSlice = rtrim($rawSlice) . '…';
            }
            $snippet = $rawSlice;
        }
    }

    return [
        'source'       => $source,
        'snippet'      => $snippet,
        'phrase_score' => $phraseScore,
    ];
}

/**
 * Ensures full PDF text is extracted for studies that have an uploaded PDF on disk
 * but only stubbed/short extracted_text.
 */
function tfidf_hydrate_missing_pdf_text(PDO $pdo, array &$studies): void
{
    if (!function_exists('extract_pdf_with_metadata')) {
        $parserPath = __DIR__ . '/pdf_parser.php';
        if (is_file($parserPath)) {
            require_once $parserPath;
        }
    }
    if (!function_exists('extract_pdf_with_metadata')) {
        return;
    }

    $upd = $pdo->prepare('UPDATE studies SET extracted_text = ?, extraction_method = ? WHERE id = ?');
    foreach ($studies as &$study) {
        $existingLen = mb_strlen(trim((string) ($study['extracted_text'] ?? '')), 'UTF-8');
        $pdfFile = (string) ($study['pdf_filename'] ?? '');
        if ($existingLen >= 400 || $pdfFile === '' || ($study['file_status'] ?? '') !== 'available') {
            continue;
        }
        $fullPath = UPLOAD_DIR . '/' . basename($pdfFile);
        if (!is_file($fullPath) || !is_readable($fullPath)) {
            continue;
        }
        $parsed = extract_pdf_with_metadata($fullPath);
        $newText = trim(preg_replace('/\s+/', ' ', (string) ($parsed['text'] ?? '')) ?? '');
        if (mb_strlen($newText, 'UTF-8') > $existingLen) {
            $maxChars = defined('MAX_EXTRACTED_TEXT_CHARS') ? (int) MAX_EXTRACTED_TEXT_CHARS : 2000000;
            $newText = mb_substr($newText, 0, $maxChars, 'UTF-8');
            $method = (string) ($parsed['extraction_method'] ?? 'digital');
            if (!in_array($method, ['digital', 'ocr', 'manual', 'none'], true)) {
                $method = 'digital';
            }
            $study['extracted_text'] = $newText;
            $study['extraction_method'] = $method;
            try {
                $upd->execute([$newText, $method, (int) $study['id']]);
            } catch (Throwable $ex) {
                // Non-fatal hydration update
            }
        }
    }
    unset($study);
}

/**
 * Rank candidate studies against a search query using graduated per-field TF-IDF + Cosine Similarity
 * combined with graduated full-document phrase/name matching.
 *
 * @param array<int, array<string, mixed>> $studies
 * @param array<int, array<string, mixed>>|null $corpusStudies
 * @return array<int, array{id: int|string, score: float, match_source: string, match_snippet: string}>
 */
function tfidf_rank_studies(array $studies, string $query, ?array $corpusStudies = null): array
{
    $query = trim($query);
    if ($query === '' || empty($studies)) {
        return [];
    }

    $useDomainStopWords = true;
    $queryTokens = tfidf_tokenize($query, true, true);
    if (empty($queryTokens)) {
        $useDomainStopWords = false;
        $queryTokens = tfidf_tokenize($query, true, false);
    }

    $idf = [];
    $queryVector = [];
    if (!empty($queryTokens)) {
        $idfSource = ($corpusStudies !== null && !empty($corpusStudies)) ? $corpusStudies : $studies;
        $corpusTfMaps = [];
        foreach ($idfSource as $idx => $doc) {
            $corpusTfMaps[$idx] = tfidf_document_weighted_tf($doc, $useDomainStopWords)['tf'];
        }
        $idf = tfidf_build_idf($corpusTfMaps);
        $queryVector = tfidf_vectorize($queryTokens, $idf);
    }

    $results = [];
    foreach ($studies as $study) {
        $cosineScore = 0.0;
        if (!empty($queryVector)) {
            $docTf = tfidf_document_weighted_tf($study, $useDomainStopWords)['tf'];
            $docVector = tfidf_vectorize($docTf, $idf);
            $cosineScore = tfidf_cosine_similarity($queryVector, $docVector);
        }

        $ft = tfidf_evaluate_fulltext_match($study, $query);
        $combinedScore = min(1.0, $cosineScore + $ft['phrase_score']);

        if ($combinedScore > 0.0) {
            $results[] = [
                'id'            => $study['id'],
                'score'         => round($combinedScore, 4),
                'match_source'  => $ft['source'] !== 'none' ? $ft['source'] : 'metadata',
                'match_snippet' => $ft['snippet'],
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

    $tfMaps = [];
    $targetIdx = null;
    foreach ($studies as $idx => $study) {
        $tfMaps[$idx] = tfidf_document_weighted_tf($study)['tf'];
        if ((string) $study['id'] === (string) $targetId) {
            $targetIdx = $idx;
        }
    }

    if ($targetIdx === null) {
        return [];
    }

    $idf = tfidf_build_idf($tfMaps);
    $targetVector = tfidf_vectorize($tfMaps[$targetIdx], $idf);

    $matches = [];
    foreach ($studies as $idx => $study) {
        if ($idx === $targetIdx) {
            continue;
        }
        $candidateVector = tfidf_vectorize($tfMaps[$idx], $idf);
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
 * Compute raw normalized Term Frequency (TF) map for a flat token array.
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
 * Full batch recalculation of per-document weighted TF vectors and global corpus IDF statistics.
 * Automatically hydrates full PDF text for any studies with attached PDFs whose text is missing/stubbed.
 *
 * @return array{documents: int, vocabulary: int, elapsed_ms: float}
 */
/**
 * Batch-fetches existing DF values for a list of tokens in chunks (avoids N+1 queries).
 *
 * @param string[] $tokens
 * @return array<string, int>
 */
function tfidf_batch_fetch_df(PDO $pdo, array $tokens, int $chunkSize = 300): array
{
    $result = [];
    $unique = array_values(array_unique(array_map('strval', $tokens)));
    foreach (array_chunk($unique, $chunkSize) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '?'));
        $stmt = $pdo->prepare("SELECT token, df FROM corpus_idf WHERE token IN ({$placeholders})");
        $stmt->execute($chunk);
        foreach ($stmt->fetchAll() as $row) {
            $result[(string) $row['token']] = (int) $row['df'];
        }
    }
    return $result;
}

/**
 * Batch-upserts (token, df, idf) rows into corpus_idf in multi-row chunks.
 *
 * @param array<int, array{0: string, 1: int, 2: float}> $rows
 */
function tfidf_batch_upsert_idf(PDO $pdo, array $rows, int $chunkSize = 300): void
{
    if (empty($rows)) {
        return;
    }
    foreach (array_chunk($rows, $chunkSize) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '(?, ?, ?)'));
        $params = [];
        foreach ($chunk as $r) {
            $params[] = (string) $r[0];
            $params[] = (int) $r[1];
            $params[] = (float) $r[2];
        }
        if (DB_DRIVER === 'sqlite') {
            $sql = "INSERT OR REPLACE INTO corpus_idf (token, df, idf) VALUES {$placeholders}";
        } else {
            $sql = "INSERT INTO corpus_idf (token, df, idf) VALUES {$placeholders}
                    ON DUPLICATE KEY UPDATE df = VALUES(df), idf = VALUES(idf), updated_at = CURRENT_TIMESTAMP";
        }
        $pdo->prepare($sql)->execute($params);
    }
}

/**
 * Batch-deletes tokens from corpus_idf in chunks.
 *
 * @param string[] $tokens
 */
function tfidf_batch_delete_idf(PDO $pdo, array $tokens, int $chunkSize = 300): void
{
    if (empty($tokens)) {
        return;
    }
    $unique = array_values(array_unique(array_map('strval', $tokens)));
    foreach (array_chunk($unique, $chunkSize) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '?'));
        $pdo->prepare("DELETE FROM corpus_idf WHERE token IN ({$placeholders})")->execute($chunk);
    }
}

function tfidf_recalculate_corpus(PDO $pdo): array
{
    @set_time_limit(300);
    $start = microtime(true);
    $studies = $pdo->query(
        "SELECT id, title, authors, year, program, abstract, keywords, extracted_text, pdf_filename, file_status
         FROM studies WHERE review_status = 'approved'"
    )->fetchAll();

    tfidf_hydrate_missing_pdf_text($pdo, $studies);

    $docCount = count($studies);
    $df = [];
    $tfById = [];

    foreach ($studies as $study) {
        $sid = (int) $study['id'];
        $weighted = tfidf_document_weighted_tf($study, true);
        $tfById[$sid] = ['count' => $weighted['token_count'], 'tf' => $weighted['tf']];
        foreach (array_keys($weighted['tf']) as $token) {
            $tokStr = (string) $token;
            if (strlen($tokStr) <= 128) {
                $df[$tokStr] = ($df[$tokStr] ?? 0) + 1;
            }
        }
    }

    $idfRows = [];
    foreach ($df as $token => $freq) {
        $idfRows[] = [(string) $token, (int) $freq, log(($docCount + 1) / ($freq + 1)) + 1.0];
    }

    $pdo->beginTransaction();
    try {
        $pdo->exec('DELETE FROM study_vectors');
        $pdo->exec('DELETE FROM corpus_idf');

        $insVec = $pdo->prepare('INSERT INTO study_vectors (study_id, token_count, tf_json) VALUES (?, ?, ?)');
        foreach ($tfById as $sid => $info) {
            $insVec->execute([$sid, $info['count'], json_encode($info['tf'], JSON_UNESCAPED_UNICODE)]);
        }

        tfidf_batch_upsert_idf($pdo, $idfRows, 300);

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
 * Incrementally update a single study's weighted TF vector and global corpus IDF statistics
 * using batched SQL queries inside a transaction (50x-200x faster on remote MySQL/TiDB).
 */
function tfidf_index_study(PDO $pdo, array $study): void
{
    @set_time_limit(300);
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

    $weighted = tfidf_document_weighted_tf($study, true);
    $newTf = $weighted['tf'];
    $newTokenKeys = array_values(array_filter(
        array_map('strval', array_keys($newTf)),
        static fn(string $t): bool => strlen($t) <= 128
    ));

    $removed = array_values(array_diff($oldTokens, $newTokenKeys));
    $added = array_values(array_diff($newTokenKeys, $oldTokens));
    $affected = array_merge($removed, $added);

    $docCount = max(1, (int) $pdo->query("SELECT COUNT(*) FROM studies WHERE review_status = 'approved'")->fetchColumn());
    $existingDf = !empty($affected) ? tfidf_batch_fetch_df($pdo, $affected, 300) : [];

    $toDelete = [];
    $toUpsert = [];

    foreach ($removed as $tok) {
        if (!isset($existingDf[$tok])) {
            continue;
        }
        $newDf = $existingDf[$tok] - 1;
        if ($newDf <= 0) {
            $toDelete[] = $tok;
        } else {
            $toUpsert[] = [$tok, $newDf, log(($docCount + 1) / ($newDf + 1)) + 1.0];
        }
    }

    foreach ($added as $tok) {
        $newDf = ($existingDf[$tok] ?? 0) + 1;
        $toUpsert[] = [$tok, $newDf, log(($docCount + 1) / ($newDf + 1)) + 1.0];
    }

    $startedTx = !$pdo->inTransaction();
    if ($startedTx) {
        $pdo->beginTransaction();
    }
    try {
        $upsertVec = DB_DRIVER === 'sqlite'
            ? 'INSERT OR REPLACE INTO study_vectors (study_id, token_count, tf_json, updated_at) VALUES (?, ?, ?, CURRENT_TIMESTAMP)'
            : 'REPLACE INTO study_vectors (study_id, token_count, tf_json, updated_at) VALUES (?, ?, ?, CURRENT_TIMESTAMP)';
        $pdo->prepare($upsertVec)->execute([$sid, $weighted['token_count'], json_encode($newTf, JSON_UNESCAPED_UNICODE)]);

        tfidf_batch_delete_idf($pdo, $toDelete, 300);
        tfidf_batch_upsert_idf($pdo, $toUpsert, 300);

        if ($startedTx) {
            $pdo->commit();
        }
    } catch (Throwable $ex) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $ex;
    }
}

/**
 * Remove a study from the TF vector index and batch-update affected global DF & IDF values.
 */
function tfidf_remove_study_index(PDO $pdo, int $studyId): void
{
    $stmt = $pdo->prepare('SELECT tf_json FROM study_vectors WHERE study_id = ? LIMIT 1');
    $stmt->execute([$studyId]);
    $row = $stmt->fetch();
    if (!$row) {
        return;
    }
    $oldTokens = array_map('strval', array_keys(json_decode((string) $row['tf_json'], true) ?: []));

    $docCount = max(0, (int) $pdo->query("SELECT COUNT(*) FROM studies WHERE review_status = 'approved' AND id != " . (int) $studyId)->fetchColumn());
    $existingDf = !empty($oldTokens) ? tfidf_batch_fetch_df($pdo, $oldTokens, 300) : [];

    $toDelete = [];
    $toUpsert = [];
    foreach ($oldTokens as $tok) {
        if (!isset($existingDf[$tok])) {
            continue;
        }
        $newDf = $existingDf[$tok] - 1;
        if ($newDf <= 0) {
            $toDelete[] = $tok;
        } else {
            $toUpsert[] = [$tok, $newDf, log(($docCount + 1) / ($newDf + 1)) + 1.0];
        }
    }

    $startedTx = !$pdo->inTransaction();
    if ($startedTx) {
        $pdo->beginTransaction();
    }
    try {
        $pdo->prepare('DELETE FROM study_vectors WHERE study_id = ?')->execute([$studyId]);
        tfidf_batch_delete_idf($pdo, $toDelete, 300);
        tfidf_batch_upsert_idf($pdo, $toUpsert, 300);
        if ($startedTx) {
            $pdo->commit();
        }
    } catch (Throwable $ex) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $ex;
    }
}

/**
 * Fast indexed full-document TF-IDF + Cosine Similarity search with graduated per-field
 * phrase/name boosts and context snippet extraction.
 *
 * @param int[]|null $candidateIds Optional filter subset (e.g., from program/year/author filters)
 * @return array<int, array{id: int, score: float, match_source: string, match_snippet: string}>
 */
function tfidf_rank_studies_indexed(PDO $pdo, string $query, ?array $candidateIds = null): array
{
    $query = trim($query);
    if ($query === '') {
        return [];
    }

    if ($candidateIds !== null && empty($candidateIds)) {
        return [];
    }

    // Seed or sync precomputed index if empty or missing approved studies
    $vecCount = (int) $pdo->query('SELECT COUNT(*) FROM study_vectors')->fetchColumn();
    $idfCount = (int) $pdo->query('SELECT COUNT(*) FROM corpus_idf')->fetchColumn();
    $approvedCount = (int) $pdo->query("SELECT COUNT(*) FROM studies WHERE review_status = 'approved'")->fetchColumn();
    if ($approvedCount > 0 && ($vecCount < $approvedCount || $idfCount === 0)) {
        tfidf_recalculate_corpus($pdo);
    }

    $queryTokens = tfidf_tokenize($query, true, true);
    if (empty($queryTokens)) {
        $all = $pdo->query("SELECT id, title, authors, program, abstract, keywords, extracted_text FROM studies WHERE review_status = 'approved'")->fetchAll();
        $filtered = $candidateIds !== null
            ? array_values(array_filter($all, static fn(array $s): bool => in_array((int) $s['id'], $candidateIds, true)))
            : $all;
        return tfidf_rank_studies($filtered, $query, $all);
    }

    // 1. Compute TF-IDF cosine similarity over precomputed per-field weighted vectors
    $cosineScores = [];
    $uniqueQ = array_values(array_unique($queryTokens));
    $placeholders = implode(',', array_fill(0, count($uniqueQ), '?'));
    $idfStmt = $pdo->prepare("SELECT token, idf FROM corpus_idf WHERE token IN ({$placeholders})");
    $idfStmt->execute($uniqueQ);
    $queryIdf = [];
    foreach ($idfStmt->fetchAll() as $row) {
        $queryIdf[(string) $row['token']] = (float) $row['idf'];
    }

    if (!empty($queryIdf)) {
        $queryVector = tfidf_vectorize($queryTokens, $queryIdf);
        $queryMag = 0.0;
        foreach ($queryVector as $val) {
            $queryMag += $val * $val;
        }
        $queryMag = sqrt($queryMag);

        if ($queryMag > 0.0) {
            $allIdf = [];
            foreach ($pdo->query('SELECT token, idf FROM corpus_idf')->fetchAll() as $row) {
                $allIdf[(string) $row['token']] = (float) $row['idf'];
            }

            if ($candidateIds !== null) {
                $idPlaceholders = implode(',', array_fill(0, count($candidateIds), '?'));
                $vecStmt = $pdo->prepare("SELECT study_id, tf_json FROM study_vectors WHERE study_id IN ({$idPlaceholders})");
                $vecStmt->execute(array_values($candidateIds));
                $vecRows = $vecStmt->fetchAll();
            } else {
                $vecRows = $pdo->query('SELECT study_id, tf_json FROM study_vectors')->fetchAll();
            }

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
                    $cosineScores[(int) $row['study_id']] = $dot / ($queryMag * sqrt($docMagSq));
                }
            }
        }
    }

    // 2. Full-document graduated phrase/name scan across Title, Authors/Keywords, Abstract & Full PDF Text
    if ($candidateIds !== null) {
        $idPlaceholders = implode(',', array_fill(0, count($candidateIds), '?'));
        $sStmt = $pdo->prepare(
            "SELECT id, title, authors, keywords, abstract, extracted_text
             FROM studies WHERE review_status = 'approved' AND id IN ({$idPlaceholders})"
        );
        $sStmt->execute(array_values($candidateIds));
        $candidateRows = $sStmt->fetchAll();
    } else {
        $candidateRows = $pdo->query(
            "SELECT id, title, authors, keywords, abstract, extracted_text
             FROM studies WHERE review_status = 'approved'"
        )->fetchAll();
    }

    $results = [];
    foreach ($candidateRows as $study) {
        $sid = (int) $study['id'];
        $cos = $cosineScores[$sid] ?? 0.0;
        $ft = tfidf_evaluate_fulltext_match($study, $query);
        $combined = min(1.0, $cos + $ft['phrase_score']);

        if ($combined > 0.0) {
            $results[] = [
                'id'            => $sid,
                'score'         => round($combined, 4),
                'match_source'  => $ft['source'] !== 'none' ? $ft['source'] : 'metadata',
                'match_snippet' => $ft['snippet'],
            ];
        }
    }

    usort($results, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
    return $results;
}