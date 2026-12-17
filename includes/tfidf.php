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
    'study', 'research', 'based', 'philippines',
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
    // Only strip '-es' after sibilants (classes, boxes, watches) so words like nodes/files/devices/databases
    // fall through cleanly to '-s' removal instead of losing their root 'e'.
    if ($len > 4 && preg_match('/(ss|sh|ch|x|z)es$/', $token) === 1) {
        return substr($token, 0, -2);
    }
    if ($len > 3 && str_ends_with($token, 's') && !str_ends_with($token, 'ss')) {
        return substr($token, 0, -1);
    }
    return $token;
}

/**
 * Tokenize text into normalized unigrams and bigrams.
 * Checks stop words both before and after normalization so singular/plural forms stay aligned.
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
        $norm = tfidf_normalize_token($part);
        if (strlen($norm) <= 1 || isset($stopMap[$norm])) {
            continue;
        }
        $unigrams[] = $norm;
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
    $queryWords = array_values(array_unique(array_filter(
        preg_split('/[^a-z0-9]+/', $foldedQuery, -1, PREG_SPLIT_NO_EMPTY) ?: [],
        static fn(string $w): bool => strlen($w) >= 2
    )));
    if (count($queryWords) > 16) {
        $queryWords = array_slice($queryWords, 0, 16);
    }

    $kwStr = is_array($study['keywords'] ?? null)
        ? implode(' ', $study['keywords'])
        : (string) ($study['keywords'] ?? '');

    $foldedTitle = tfidf_fold_ascii((string) ($study['title'] ?? ''));
    $foldedAuthorsKeywords = tfidf_fold_ascii(
        (string) ($study['authors'] ?? '') . ' ' . $kwStr . ' ' . (string) ($study['program'] ?? '')
    );
    $foldedAbstract = tfidf_fold_ascii((string) ($study['abstract'] ?? ''));
    $foldedMeta = trim($foldedTitle . ' ' . $foldedAuthorsKeywords . ' ' . $foldedAbstract);

    $bodyText = trim((string) ($study['extracted_text'] ?? ''));
    $foldedBody = $bodyText !== '' ? tfidf_fold_ascii($bodyText) : '';

    // Enforce word boundaries so short queries like "ai" do not false-match "rAIlway" or "drAInage"
    $hasWordBoundary = static function (string $haystack, string $needle): bool {
        if ($haystack === '' || $needle === '') {
            return false;
        }
        if (!str_contains($haystack, $needle)) {
            return false;
        }
        return preg_match('/(?<![a-z0-9])' . preg_quote($needle, '/') . '(?![a-z0-9])/', $haystack) === 1;
    };

    $titleExact = $hasWordBoundary($foldedTitle, $foldedQuery);
    $authorKwExact = $hasWordBoundary($foldedAuthorsKeywords, $foldedQuery);
    $abstractExact = $hasWordBoundary($foldedAbstract, $foldedQuery);
    $bodyExact = $hasWordBoundary($foldedBody, $foldedQuery);

    $metaWordHits = 0;
    $bodyWordHits = 0;
    $totalWords = count($queryWords);
    foreach ($queryWords as $w) {
        if ($hasWordBoundary($foldedMeta, $w)) {
            $metaWordHits++;
        }
        if ($foldedBody !== '' && $hasWordBoundary($foldedBody, $w)) {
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

    // Build highlighted context snippet using consistent UTF-8 character coordinates & word-boundary snapping
    if ($bodyText !== '' && ($source === 'full_text' || (!$titleExact && !$authorKwExact && ($bodyExact || $bodyAllWords)))) {
        $snippetSourceText = $bodyText;
        $pos = false;
        if ($bodyExact) {
            if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($cleanQuery, '/') . '(?![\p{L}\p{N}])/iu', $bodyText, $m, PREG_OFFSET_CAPTURE) === 1) {
                $pos = mb_strlen(substr($bodyText, 0, (int) $m[0][1]), 'UTF-8');
            } else {
                // Fallback to folded coordinate space if diacritics differ (keeps offset & text aligned)
                $foldedPos = strpos($foldedBody, $foldedQuery);
                if ($foldedPos !== false) {
                    $snippetSourceText = $foldedBody;
                    $pos = $foldedPos;
                }
            }
        }
        if ($pos === false && !empty($queryWords)) {
            $sortedWords = $queryWords;
            usort($sortedWords, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
            foreach ($sortedWords as $w) {
                if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/iu', $bodyText, $m, PREG_OFFSET_CAPTURE) === 1) {
                    $pos = mb_strlen(substr($bodyText, 0, (int) $m[0][1]), 'UTF-8');
                    break;
                }
            }
        }
        if ($pos !== false) {
            $totalLen = mb_strlen($snippetSourceText, 'UTF-8');
            $start = max(0, (int) $pos - 85);
            $rawSlice = mb_substr($snippetSourceText, $start, 220, 'UTF-8');
            $rawSlice = trim(preg_replace('/\s+/', ' ', $rawSlice) ?? '');
            // Trim partial leading/trailing word fragments cleanly
            if ($start > 0 && preg_match('/^\S+\s+(.+)$/u', $rawSlice, $trimLead) === 1) {
                $rawSlice = $trimLead[1];
            }
            if ($start + 220 < $totalLen && preg_match('/^(.+)\s+\S+$/u', $rawSlice, $trimTrail) === 1) {
                $rawSlice = $trimTrail[1];
            }
            if ($start > 0) {
                $rawSlice = '…' . ltrim($rawSlice);
            }
            if ($start + 220 < $totalLen) {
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
    $tfByStudyId = [];
    if (!empty($queryTokens)) {
        $idfSource = ($corpusStudies !== null && !empty($corpusStudies)) ? $corpusStudies : $studies;
        $corpusTfMaps = [];
        foreach ($idfSource as $idx => $doc) {
            $tf = tfidf_document_weighted_tf($doc, $useDomainStopWords)['tf'];
            $corpusTfMaps[$idx] = $tf;
            if (isset($doc['id'])) {
                $tfByStudyId[(string) $doc['id']] = $tf;
            }
        }
        $idf = tfidf_build_idf($corpusTfMaps);
        $queryVector = tfidf_vectorize($queryTokens, $idf);
    }

    $results = [];
    foreach ($studies as $study) {
        $cosineScore = 0.0;
        if (!empty($queryVector)) {
            $sidKey = isset($study['id']) ? (string) $study['id'] : '';
            $docTf = ($sidKey !== '' && isset($tfByStudyId[$sidKey]))
                ? $tfByStudyId[$sidKey]
                : tfidf_document_weighted_tf($study, $useDomainStopWords)['tf'];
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
 * Memory-safe indexed related-studies lookup for study.php.
 * Uses precomputed study_vectors + exact on-the-fly IDF from (N, df) without loading
 * multi-megabyte extracted_text columns into PHP RAM.
 *
 * @return array<int, array{study: array<string, mixed>, score: float}>
 */
function tfidf_related_studies_indexed(PDO $pdo, int $targetId, int $limit = 3): array
{
    if ($targetId <= 0 || $limit <= 0) {
        return [];
    }

    $tStmt = $pdo->prepare('SELECT tf_json FROM study_vectors WHERE study_id = ? LIMIT 1');
    $tStmt->execute([$targetId]);
    $targetJson = $tStmt->fetchColumn();
    if (!is_string($targetJson) || $targetJson === '') {
        // Lightweight metadata-only fallback if vector isn't built yet
        $metaRows = $pdo->query(
            "SELECT id, title, authors, program, year, keywords, abstract
             FROM studies WHERE review_status = 'approved'"
        )->fetchAll();
        return tfidf_related_studies($metaRows, $targetId, $limit);
    }

    $targetTf = json_decode($targetJson, true);
    if (!is_array($targetTf) || empty($targetTf)) {
        return [];
    }

    $docCount = max(1, (int) $pdo->query("SELECT COUNT(*) FROM studies WHERE review_status = 'approved'")->fetchColumn());
    $dfMap = [];
    foreach ($pdo->query('SELECT token, df FROM corpus_idf')->fetchAll() as $row) {
        $dfMap[(string) $row['token']] = (int) $row['df'];
    }
    $idfOf = static function (string $tok) use ($dfMap, $docCount): float {
        $df = $dfMap[$tok] ?? 0;
        return log(($docCount + 1) / ($df + 1)) + 1.0;
    };

    $targetVec = [];
    $targetMagSq = 0.0;
    foreach ($targetTf as $tok => $tfVal) {
        $w = (float) $tfVal * $idfOf((string) $tok);
        if ($w > 0.0) {
            $targetVec[(string) $tok] = $w;
            $targetMagSq += $w * $w;
        }
    }
    if ($targetMagSq <= 0.0) {
        return [];
    }
    $targetMag = sqrt($targetMagSq);

    $scored = [];
    $vecStmt = $pdo->prepare(
        "SELECT sv.study_id, sv.tf_json
         FROM study_vectors sv
         JOIN studies s ON s.id = sv.study_id
         WHERE s.review_status = 'approved' AND sv.study_id != ?"
    );
    $vecStmt->execute([$targetId]);
    while ($row = $vecStmt->fetch()) {
        $candTf = json_decode((string) $row['tf_json'], true);
        if (!is_array($candTf) || empty($candTf)) {
            continue;
        }
        $dot = 0.0;
        $candMagSq = 0.0;
        foreach ($candTf as $tok => $tfVal) {
            $tokStr = (string) $tok;
            $w = (float) $tfVal * $idfOf($tokStr);
            $candMagSq += $w * $w;
            if (isset($targetVec[$tokStr])) {
                $dot += $targetVec[$tokStr] * $w;
            }
        }
        if ($dot > 0.0 && $candMagSq > 0.0) {
            $scored[(int) $row['study_id']] = round($dot / ($targetMag * sqrt($candMagSq)), 4);
        }
    }

    if (empty($scored)) {
        return [];
    }
    arsort($scored);
    $topIds = array_slice(array_keys($scored), 0, $limit);
    $placeholders = implode(',', array_fill(0, count($topIds), '?'));
    $sStmt = $pdo->prepare(
        "SELECT id, title, authors, program, year, keywords, abstract
         FROM studies WHERE id IN ({$placeholders})"
    );
    $sStmt->execute($topIds);
    $byId = [];
    foreach ($sStmt->fetchAll() as $sRow) {
        $byId[(int) $sRow['id']] = $sRow;
    }

    $matches = [];
    foreach ($topIds as $sid) {
        if (isset($byId[$sid])) {
            $matches[] = [
                'study' => $byId[$sid],
                'score' => $scored[$sid],
            ];
        }
    }
    return $matches;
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

function tfidf_recalculate_corpus(PDO $pdo, bool $hydratePdfs = true): array
{
    if (PHP_SAPI !== 'cli') {
        @set_time_limit(300);
    }
    $start = microtime(true);

    // Advisory lock prevents concurrent public/admin requests from running overlapping rebuilds
    $lockPath = sys_get_temp_dir() . '/scholarlocal_tfidf_rebuild.lock';
    $lockHandle = @fopen($lockPath, 'c');
    if ($lockHandle !== false && !@flock($lockHandle, LOCK_EX | LOCK_NB)) {
        @fclose($lockHandle);
        return [
            'documents'  => 0,
            'vocabulary' => 0,
            'elapsed_ms' => 0.0,
            'skipped'    => true,
        ];
    }

    try {
        $studies = $pdo->query(
            "SELECT id, title, authors, year, program, abstract, keywords, extracted_text, pdf_filename, file_status
             FROM studies WHERE review_status = 'approved'"
        )->fetchAll();

        if ($hydratePdfs) {
            tfidf_hydrate_missing_pdf_text($pdo, $studies);
        }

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
    } finally {
        if ($lockHandle !== false) {
            @flock($lockHandle, LOCK_UN);
            @fclose($lockHandle);
        }
    }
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

    // Seed precomputed index if completely empty (never trigger heavy OCR synchronously from public search)
    $approvedCount = (int) $pdo->query("SELECT COUNT(*) FROM studies WHERE review_status = 'approved'")->fetchColumn();
    if ($approvedCount === 0) {
        return [];
    }
    $vecCount = (int) $pdo->query('SELECT COUNT(*) FROM study_vectors')->fetchColumn();
    $idfCount = (int) $pdo->query('SELECT COUNT(*) FROM corpus_idf')->fetchColumn();
    if ($vecCount === 0 || $idfCount === 0) {
        tfidf_recalculate_corpus($pdo, false);
    }

    $queryTokens = tfidf_tokenize($query, true, true);
    if (empty($queryTokens)) {
        // Lightweight metadata-only fallback for pure stop-word queries (avoids loading all PDFs into RAM)
        $all = $pdo->query("SELECT id, title, authors, program, abstract, keywords FROM studies WHERE review_status = 'approved'")->fetchAll();
        $filtered = $candidateIds !== null
            ? array_values(array_filter($all, static fn(array $s): bool => in_array((int) $s['id'], $candidateIds, true)))
            : $all;
        return tfidf_rank_studies($filtered, $query, $all);
    }

    // 1. Compute exact TF-IDF cosine similarity using live (N, df) so IDF never drifts as corpus grows
    $cosineScores = [];
    $uniqueQ = array_slice(array_values(array_unique($queryTokens)), 0, 32);

    $dfMap = [];
    foreach ($pdo->query('SELECT token, df FROM corpus_idf')->fetchAll() as $row) {
        $dfMap[(string) $row['token']] = (int) $row['df'];
    }
    $idfOf = static function (string $tok) use ($dfMap, $approvedCount): float {
        $df = $dfMap[$tok] ?? 0;
        return log(($approvedCount + 1) / ($df + 1)) + 1.0;
    };

    $queryIdf = [];
    foreach ($uniqueQ as $qTok) {
        if (isset($dfMap[$qTok])) {
            $queryIdf[$qTok] = $idfOf($qTok);
        }
    }

    if (!empty($queryIdf)) {
        $queryVector = tfidf_vectorize($queryTokens, $queryIdf);
        $queryMag = 0.0;
        foreach ($queryVector as $val) {
            $queryMag += $val * $val;
        }
        $queryMag = sqrt($queryMag);

        if ($queryMag > 0.0) {
            $scoreVecRows = static function (array $rows) use (&$cosineScores, $queryVector, $queryMag, $idfOf): void {
                foreach ($rows as $row) {
                    $tfMap = json_decode((string) $row['tf_json'], true);
                    if (!is_array($tfMap) || empty($tfMap)) {
                        continue;
                    }
                    $dot = 0.0;
                    $docMagSq = 0.0;
                    foreach ($tfMap as $tok => $tfVal) {
                        $tokStr = (string) $tok;
                        $w = (float) $tfVal * $idfOf($tokStr);
                        $docMagSq += $w * $w;
                        if (isset($queryVector[$tokStr])) {
                            $dot += $queryVector[$tokStr] * $w;
                        }
                    }
                    if ($dot > 0.0 && $docMagSq > 0.0) {
                        $cosineScores[(int) $row['study_id']] = $dot / ($queryMag * sqrt($docMagSq));
                    }
                }
            };

            if ($candidateIds !== null) {
                foreach (array_chunk(array_values(array_map('intval', $candidateIds)), 200) as $chunk) {
                    $idPlaceholders = implode(',', array_fill(0, count($chunk), '?'));
                    $vecStmt = $pdo->prepare("SELECT study_id, tf_json FROM study_vectors WHERE study_id IN ({$idPlaceholders})");
                    $vecStmt->execute($chunk);
                    $scoreVecRows($vecStmt->fetchAll());
                }
            } else {
                $vecStmt = $pdo->query('SELECT study_id, tf_json FROM study_vectors');
                while ($row = $vecStmt->fetch()) {
                    $scoreVecRows([$row]);
                }
            }
        }
    }

    // 2. Scan lightweight metadata first (NEVER load full extracted_text for the entire corpus into RAM)
    $metaRows = [];
    if ($candidateIds !== null) {
        foreach (array_chunk(array_values(array_map('intval', $candidateIds)), 200) as $chunk) {
            $idPlaceholders = implode(',', array_fill(0, count($chunk), '?'));
            $sStmt = $pdo->prepare(
                "SELECT id, title, authors, program, keywords, abstract
                 FROM studies WHERE review_status = 'approved' AND id IN ({$idPlaceholders})"
            );
            $sStmt->execute($chunk);
            foreach ($sStmt->fetchAll() as $r) {
                $metaRows[(int) $r['id']] = $r;
            }
        }
    } else {
        $sStmt = $pdo->query(
            "SELECT id, title, authors, program, keywords, abstract
             FROM studies WHERE review_status = 'approved'"
        );
        foreach ($sStmt->fetchAll() as $r) {
            $metaRows[(int) $r['id']] = $r;
        }
    }

    // Score metadata + cosine similarity to find top candidates before hydrating extracted_text
    $provisional = [];
    foreach ($metaRows as $sid => $study) {
        $cos = $cosineScores[$sid] ?? 0.0;
        $metaFt = tfidf_evaluate_fulltext_match($study, $query);
        $score = min(1.0, $cos + $metaFt['phrase_score']);
        if ($score > 0.0) {
            $provisional[$sid] = [
                'score'   => $score,
                'cos'     => $cos,
                'meta_ft' => $metaFt,
            ];
        }
    }

    // 3. Hydrate extracted_text ONLY for the top 30 ranked candidates (prevents Render 512 MB OOM)
    uasort($provisional, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
    $topIdsForSnippets = array_slice(array_keys($provisional), 0, 30);
    $bodyById = [];
    if (!empty($topIdsForSnippets)) {
        $placeholders = implode(',', array_fill(0, count($topIdsForSnippets), '?'));
        $bStmt = $pdo->prepare("SELECT id, extracted_text FROM studies WHERE id IN ({$placeholders})");
        $bStmt->execute($topIdsForSnippets);
        foreach ($bStmt->fetchAll() as $bRow) {
            $bodyById[(int) $bRow['id']] = (string) ($bRow['extracted_text'] ?? '');
        }
    }

    $results = [];
    foreach ($provisional as $sid => $info) {
        $study = $metaRows[$sid];
        $cos = $info['cos'];
        if (isset($bodyById[$sid]) && $bodyById[$sid] !== '') {
            $study['extracted_text'] = $bodyById[$sid];
            $ft = tfidf_evaluate_fulltext_match($study, $query);
        } else {
            $ft = $info['meta_ft'];
        }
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