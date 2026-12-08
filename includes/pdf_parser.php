<?php
declare(strict_types=1);

/**
 * Automated Full-Document PDF text extraction, Tesseract OCR preprocessing, and academic metadata parser.
 *
 * Pipeline priority:
 *  1. Python extractor (`algo/pdf_ocr_extract.py`) with fast pdftotext / pypdf / pdfplumber + parallel Tesseract OCR
 *  2. CLI `pdftotext` + `pdftoppm` & `tesseract` OCR fallback
 *  3. Pure-PHP FlateDecode stream parser fallback (for restricted shared hosting without shell_exec)
 */

function pdf_max_text_chars(): int
{
    return defined('MAX_EXTRACTED_TEXT_CHARS') ? (int) MAX_EXTRACTED_TEXT_CHARS : 2000000;
}

function pdf_ocr_max_pages(): int
{
    return defined('OCR_MAX_PAGES') ? (int) OCR_MAX_PAGES : 60;
}

function pdf_unescape_literal(string $str): string
{
    return strtr($str, [
        '\\('  => '(',
        '\\)'  => ')',
        '\\\\' => '\\',
        '\\n'  => "\n",
        '\\r'  => "\n",
        '\\t'  => ' ',
    ]);
}

function pdf_shell_exec_available(): bool
{
    if (!function_exists('shell_exec')) {
        return false;
    }
    $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
    return !in_array('shell_exec', $disabled, true);
}

/**
 * Intelligently splits an author string into individual author names,
 * preserving "Surname, First M." pairs while separating distinct authors.
 *
 * @return string[]
 */
function pdf_split_authors_string(string $raw): array
{
    $text = trim($raw);
    if ($text === '') {
        return [];
    }

    $text = preg_replace('/\s*[;|•]\s*/u', "\n", $text) ?? $text;
    $text = preg_replace('/\s+(?:and|&)\s+/iu', "\n", $text) ?? $text;

    $chunks = [];
    foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $commaParts = array_values(array_filter(array_map('trim', explode(',', $line)), static fn(string $p): bool => $p !== ''));
        $n = count($commaParts);
        if ($n >= 2) {
            $looksLikeSurname = static function (string $part): bool {
                if (str_contains($part, '.')) {
                    return false;
                }
                $w = preg_split('/\s+/', trim($part)) ?: [];
                $wc = count($w);
                if ($wc === 1) {
                    return true;
                }
                if (($wc === 2 || $wc === 3) && preg_match('/^(?:de|del|dela|san|sta\.?|la|las|los|van|von|mac|mc)$/i', $w[0])) {
                    return true;
                }
                return false;
            };

            $isPairs = ($n % 2 === 0);
            if ($isPairs) {
                for ($i = 0; $i < $n; $i += 2) {
                    if (!$looksLikeSurname($commaParts[$i])) {
                        $isPairs = false;
                        break;
                    }
                }
            }
            if ($isPairs) {
                for ($i = 0; $i < $n; $i += 2) {
                    $chunks[] = $commaParts[$i] . ', ' . $commaParts[$i + 1];
                }
            } elseif ($n === 2 && $looksLikeSurname($commaParts[0])) {
                $chunks[] = $commaParts[0] . ', ' . $commaParts[1];
            } else {
                foreach ($commaParts as $cp) {
                    $chunks[] = $cp;
                }
            }
        } else {
            $chunks[] = $line;
        }
    }

    $result = [];
    $seen = [];
    foreach ($chunks as $ch) {
        $clean = trim(preg_replace('/^\s*(?:\d+[\.\)\-]|[\-\*])\s*/', '', $ch) ?? '');
        $clean = trim(preg_replace('/\s+/', ' ', $clean) ?? '', " ,;:-*");
        if ($clean === '' || mb_strlen($clean) < 2) {
            continue;
        }
        $key = mb_strtolower($clean, 'UTF-8');
        if (!isset($seen[$key])) {
            $seen[$key] = true;
            $result[] = $clean;
        }
    }

    return array_slice($result, 0, 12);
}

/**
 * Checks whether a text block looks like Table of Contents, List of Figures/Tables,
 * or non-abstract front-matter noise.
 */
function pdf_is_toc_or_frontmatter_noise(string $block): bool
{
    $trimmed = trim($block);
    if (mb_strlen($trimmed) < 60) {
        return true;
    }
    $sample = mb_substr($trimmed, 0, 600);
    if (preg_match('/\b(?:table\s+of\s+contents|list\s+of\s+figures|list\s+of\s+tables|list\s+of\s+appendices|list\s+of\s+abbreviations|approval\s+sheet|certificate\s+of\s+originality|dedication|acknowledgments?|curriculum\s+vitae|in\s+partial\s+fulfillment\s+of\s+the\s+requirements)\b/i', $sample)) {
        return true;
    }
    if (preg_match('/\.{4,}|(?:\.\s){4,}/', $trimmed)) {
        return true;
    }
    $lines = array_values(array_filter(array_map('trim', explode("\n", $trimmed)), static fn(string $l): bool => $l !== ''));
    if (count($lines) >= 3) {
        $pageNumLines = 0;
        $figLines = 0;
        foreach ($lines as $ln) {
            if (mb_strlen($ln) < 110 && preg_match('/(?:\s+\d{1,4}|\s+[ivxlcdm]{1,6})$/i', $ln)) {
                $pageNumLines++;
            }
            if (preg_match('/^(?:Figure|Fig\.|Table|Appendix)\s+\d+/i', $ln)) {
                $figLines++;
            }
        }
        if (($pageNumLines / count($lines)) >= 0.35 || $figLines >= 2) {
            return true;
        }
    }
    return false;
}

/**
 * Pure-PHP / regex academic metadata parser used as fallback when Python is unavailable.
 */
function parse_academic_metadata(string $text): array
{
    $clean = trim(preg_replace("/\r\n|\r/", "\n", $text) ?? '');
    $lines = array_values(array_filter(array_map('trim', explode("\n", $clean)), static fn(string $l): bool => $l !== ''));

    $title = '';
    $authorsRaw = '';
    $authorsList = [];
    $year = null;
    $program = '';
    $keywords = '';
    $abstract = '';
    $abstractSource = '';

    $programMap = [
        'DCvET' => ['civil engineering technology', 'dcvet'],
        'DCET'  => ['computer engineering technology', 'dcet'],
        'DECET' => ['electronics engineering technology', 'decet'],
        'DEET'  => ['electrical engineering technology', 'deet'],
        'DMET'  => ['mechanical engineering technology', 'dmet'],
        'DOMT'  => ['office management technology', 'domt'],
        'DRET'  => ['railway engineering technology', 'dret'],
        'DIT'   => ['diploma in information technology', 'information technology', 'dit'],
    ];

    foreach (array_slice($lines, 0, 45) as $ln) {
        if ($title === '' && preg_match('/^(?:Title|Study Title|Project Title)\s*[:\-]\s*(.+)$/i', $ln, $m)) {
            $title = trim($m[1]);
        }
        if ($authorsRaw === '' && preg_match('/^(?:Authors?|Researchers?|Proponents?|Submitted\s+by|Presented\s+by|Prepared\s+by)\s*[:\-]\s*(.+)$/i', $ln, $m)) {
            $authorsRaw = trim($m[1]);
            $authorsList = pdf_split_authors_string($authorsRaw);
        }
        if ($program === '' && preg_match('/^(?:Program|Course|Diploma\s+Program)\s*[:\-]\s*(.+)$/i', $ln, $m)) {
            $val = strtolower(trim($m[1]));
            foreach ($programMap as $code => $aliases) {
                if (preg_match('/\b' . preg_quote(strtolower($code), '/') . '\b/', $val)) {
                    $program = $code;
                    break;
                }
                foreach ($aliases as $alias) {
                    if (str_contains($val, $alias)) {
                        $program = $code;
                        break 2;
                    }
                }
            }
        }
        if ($year === null && preg_match('/^(?:Year|Publication\s+Year|Date)\s*[:\-]\s*.*?(\b(?:19\d{2}|20[0-3]\d)\b)/i', $ln, $m)) {
            $year = (int) $m[1];
        }
        if ($keywords === '' && preg_match('/^(?:Keywords?|Index\s+Terms?)\s*[:\-]\s*(.+)$/i', $ln, $m)) {
            $keywords = rtrim(trim($m[1]), '.');
        }
    }

    if ($title === '') {
        $boilerplate = '/^(?:republic of the philippines|polytechnic university of the philippines|office of the|institute of technology|department|a (?:capstone|thesis|research)|presented to|submitted to|in partial fulfillment|manila|sta\.?\s*mesa|program\s*:|authors?\s*:|year\s*:)/i';
        $titleLines = [];
        foreach (array_slice($lines, 0, 22) as $ln) {
            if (preg_match($boilerplate, $ln)) {
                if (!empty($titleLines)) {
                    break;
                }
                continue;
            }
            if (preg_match('/^(?:by|presented by|submitted by|prepared by|researchers?|proponents?)\b/i', $ln)) {
                break;
            }
            if (mb_strlen($ln) >= 6) {
                $titleLines[] = $ln;
                if (mb_strlen(implode(' ', $titleLines)) > 170 || count($titleLines) >= 3) {
                    break;
                }
            }
        }
        if (!empty($titleLines)) {
            $title = trim(implode(' ', $titleLines), " -|:");
        }
    }

    if (empty($authorsList)) {
        $headText = implode("\n", array_slice($lines, 0, 55));
        if (preg_match('/(?:Presented\s+by|Submitted\s+by|Prepared\s+by|Researchers?|Proponents?|By)\s*:?\s*\n+(.+?)(?:\n\s*\n|\n\s*(?:Diploma|Bachelor|Polytechnic|Institute|Adviser|Advisor|October|November|December|January|February|March|April|May|June|July|August|September|20\d{2}|19\d{2}|ABSTRACT|CHAPTER)\b|$)/is', $headText, $bm)) {
            $authorsList = pdf_split_authors_string($bm[1]);
        }
    }

    $hasCommaInAuthor = false;
    foreach ($authorsList as $a) {
        if (str_contains($a, ',')) {
            $hasCommaInAuthor = true;
            break;
        }
    }
    $authors = !empty($authorsList) ? implode($hasCommaInAuthor ? '; ' : ', ', $authorsList) : $authorsRaw;

    if ($program === '') {
        $early = strtolower(mb_substr($clean, 0, 7000));
        foreach ($programMap as $code => $aliases) {
            if (preg_match('/\b' . preg_quote(strtolower($code), '/') . '\b/', $early)) {
                $program = $code;
                break;
            }
            foreach ($aliases as $alias) {
                if (str_contains($early, $alias)) {
                    $program = $code;
                    break 2;
                }
            }
        }
    }

    if ($year === null && preg_match_all('/\b(20[0-3]\d|199\d)\b/', mb_substr($clean, 0, 7000), $ym)) {
        $years = array_filter(array_map('intval', $ym[1]), static fn(int $y): bool => $y >= 1995 && $y <= 2035);
        if (!empty($years)) {
            $year = max($years);
        }
    }

    // Intelligent Abstract -> Summary -> Background of the Study -> Introduction -> Rationale
    $stopBoundary = '(?=\n\s*(?:Keywords?|Index\s+Terms?|CHAPTER\s+[12I]{1,2}\b|TABLE\s+OF\s+CONTENTS|LIST\s+OF\s+(?:FIGURES|TABLES|APPENDICES|ABBREVIATIONS)|ACKNOWLEDGMENT|DEDICATION|APPROVAL\s+SHEET|STATEMENT\s+OF\s+THE\s+PROBLEM|OBJECTIVES\s+OF\s+THE\s+STUDY|SIGNIFICANCE\s+OF\s+THE\s+STUDY|SCOPE\s+AND\s+(?:LIMITATION|DELIMITATION)|METHODOLOGY|REFERENCES|BIBLIOGRAPHY)\b|$)';
    $sectionCandidates = [
        'abstract'     => '/(?:^|\n)\s*ABSTRACT\s*[:\-]?\s*\n+(.+?)' . $stopBoundary . '/is',
        'summary'      => '/(?:^|\n)\s*(?:EXECUTIVE\s+SUMMARY|PROJECT\s+SUMMARY|STUDY\s+SUMMARY)\s*[:\-]?\s*\n+(.+?)' . $stopBoundary . '/is',
        'background'   => '/(?:^|\n)\s*(?:(?:\d+(?:\.\d+)?\s+)?BACKGROUND\s+OF\s+THE\s+STUDY|PROJECT\s+BACKGROUND|CONTEXT\s+AND\s+RATIONALE|PROJECT\s+CONTEXT)\s*[:\-]?\s*\n+(.+?)' . $stopBoundary . '/is',
        'introduction' => '/(?:^|\n)\s*(?:(?:\d+(?:\.\d+)?\s+)?INTRODUCTION)\s*[:\-]?\s*\n+(.+?)' . $stopBoundary . '/is',
        'rationale'    => '/(?:^|\n)\s*(?:(?:\d+(?:\.\d+)?\s+)?(?:RATIONALE|OVERVIEW\s+OF\s+THE\s+STUDY|PROJECT\s+OVERVIEW|STATEMENT\s+OF\s+THE\s+PROBLEM))\s*[:\-]?\s*\n+(.+?)' . $stopBoundary . '/is',
    ];

    foreach ($sectionCandidates as $srcKey => $pattern) {
        if (preg_match_all($pattern, $clean, $matches)) {
            foreach ($matches[1] as $rawBlock) {
                if (pdf_is_toc_or_frontmatter_noise($rawBlock)) {
                    continue;
                }
                $cand = trim(preg_replace('/\s+/', ' ', $rawBlock) ?? '');
                if (mb_strlen($cand) >= 90) {
                    $abstract = $cand;
                    $abstractSource = $srcKey;
                    break 2;
                }
            }
        }
    }

    if ($keywords === '' && preg_match('/(?:Keywords?|Index\s+Terms?)\s*[:\-]\s*([^\n]+)/i', $clean, $km)) {
        $keywords = rtrim(trim($km[1]), '.');
    }

    $missing = [];
    if ($title === '') {
        $missing[] = 'title';
    }
    if (empty($authorsList) && $authors === '') {
        $missing[] = 'authors';
    }
    if ($abstract === '') {
        $missing[] = 'abstract';
    }
    if ($program === '') {
        $missing[] = 'program';
    }
    if ($year === null) {
        $missing[] = 'year';
    }

    return [
        'title'           => mb_substr($title, 0, 255),
        'authors'         => mb_substr($authors, 0, 500),
        'authors_list'    => $authorsList,
        'year'            => $year,
        'program'         => $program,
        'keywords'        => mb_substr($keywords, 0, 500),
        'abstract'        => mb_substr($abstract, 0, 2500),
        'abstract_source' => $abstractSource,
        'missing_fields'  => $missing,
    ];
}

/**
 * Pure-PHP FlateDecode stream text extraction fallback.
 */
function pdf_extract_pure_php(string $filePath): string
{
    $raw = @file_get_contents($filePath);
    if (!is_string($raw) || $raw === '') {
        return '';
    }

    $extracted = [];
    if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $raw, $matches)) {
        foreach ($matches[1] as $stream) {
            $decoded = @gzuncompress($stream);
            if ($decoded === false) {
                $decoded = @gzinflate($stream);
            }
            $chunk = $decoded !== false ? $decoded : $stream;

            if (preg_match_all('/\(((?:\\\\.|[^\\\\()])*)\)\s*Tj/s', $chunk, $tj)) {
                foreach ($tj[1] as $str) {
                    $extracted[] = pdf_unescape_literal($str);
                }
            }
            if (preg_match_all('/\[(.*?)\]\s*TJ/s', $chunk, $tjArr)) {
                foreach ($tjArr[1] as $inner) {
                    if (preg_match_all('/\(((?:\\\\.|[^\\\\()])*)\)/s', $inner, $sub)) {
                        $extracted[] = pdf_unescape_literal(implode('', $sub[1]));
                    }
                }
            }
        }
    }

    $joined = trim(preg_replace('/[ \t]+/', ' ', implode("\n", $extracted)) ?? '');
    $joined = preg_replace('/[^\x0A\x20-\x7E]/', ' ', $joined) ?? '';
    return trim(mb_substr($joined, 0, pdf_max_text_chars()));
}

/**
 * CLI pdftoppm + tesseract OCR fallback when Python helper is unavailable.
 */
function pdf_extract_cli_ocr(string $filePath, ?int $maxPages = null): string
{
    if (!pdf_shell_exec_available()) {
        return '';
    }
    $maxPages = $maxPages ?? pdf_ocr_max_pages();
    $pdftoppm = trim((string) @shell_exec('command -v pdftoppm 2>/dev/null'));
    $tesseract = trim((string) @shell_exec('command -v tesseract 2>/dev/null'));
    if ($pdftoppm === '' || $tesseract === '') {
        return '';
    }

    $tmpDir = sys_get_temp_dir() . '/sl_ocr_' . bin2hex(random_bytes(6));
    if (!@mkdir($tmpDir, 0700, true)) {
        return '';
    }

    $prefix = $tmpDir . '/page';
    @shell_exec(escapeshellarg($pdftoppm) . ' -png -r 160 -f 1 -l ' . $maxPages . ' ' . escapeshellarg($filePath) . ' ' . escapeshellarg($prefix) . ' 2>/dev/null');

    $pages = glob($tmpDir . '/page-*.png') ?: [];
    sort($pages);
    $chunks = [];
    foreach ($pages as $img) {
        $out = @shell_exec(escapeshellarg($tesseract) . ' ' . escapeshellarg($img) . ' stdout --psm 6 2>/dev/null');
        if (is_string($out) && trim($out) !== '') {
            $chunks[] = trim($out);
        }
        @unlink($img);
    }
    @rmdir($tmpDir);

    return trim(mb_substr(implode("\n\n", $chunks), 0, pdf_max_text_chars()));
}

/**
 * Full automated PDF extraction + OCR + academic metadata parser.
 */
function extract_pdf_with_metadata(string $filePath): array
{
    if (!is_file($filePath) || !is_readable($filePath)) {
        return [
            'ok'                    => false,
            'extraction_method'     => 'none',
            'ocr_used'              => false,
            'char_count'            => 0,
            'needs_manual_fallback' => true,
            'metadata'              => parse_academic_metadata(''),
            'text'                  => '',
        ];
    }

    // 1. Primary: Python digital (pdftotext first -> pypdf -> pdfplumber) + parallel Tesseract OCR
    if (pdf_shell_exec_available()) {
        $python = trim((string) @shell_exec('command -v python3 2>/dev/null'));
        $script = dirname(__DIR__) . '/algo/pdf_ocr_extract.py';
        if ($python !== '' && is_file($script)) {
            $cmd = escapeshellarg($python) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($filePath) . ' 2>/dev/null';
            $rawJson = @shell_exec($cmd);
            if (is_string($rawJson) && trim($rawJson) !== '') {
                $decoded = json_decode($rawJson, true);
                if (is_array($decoded) && !empty($decoded['ok'])) {
                    return $decoded;
                }
            }
        }
    }

    // 2. Fallback: CLI pdftotext (ALL pages) -> pure-PHP -> CLI pdftoppm + tesseract OCR
    $text = '';
    $method = 'digital';
    $ocrUsed = false;

    if (pdf_shell_exec_available()) {
        $pdftotext = trim((string) @shell_exec('command -v pdftotext 2>/dev/null'));
        if ($pdftotext !== '') {
            $out = @shell_exec(escapeshellarg($pdftotext) . ' -enc UTF-8 ' . escapeshellarg($filePath) . ' - 2>/dev/null');
            if (is_string($out)) {
                $text = trim($out);
            }
        }
    }

    if ($text === '') {
        $text = pdf_extract_pure_php($filePath);
    }

    $alnumCount = strlen(preg_replace('/[^A-Za-z0-9]/', '', $text) ?? '');
    if ($alnumCount < 80) {
        $ocrText = pdf_extract_cli_ocr($filePath);
        $ocrAlnum = strlen(preg_replace('/[^A-Za-z0-9]/', '', $ocrText) ?? '');
        if ($ocrAlnum > $alnumCount) {
            $text = $ocrText;
            $method = 'ocr';
            $ocrUsed = true;
        } elseif ($alnumCount === 0) {
            $method = 'none';
        }
    }

    $text = mb_substr($text, 0, pdf_max_text_chars());
    $metadata = parse_academic_metadata($text);

    return [
        'ok'                    => true,
        'extraction_method'     => $method,
        'ocr_used'              => $ocrUsed,
        'char_count'            => mb_strlen($text),
        'needs_manual_fallback' => !empty($metadata['missing_fields']) || $method === 'none',
        'metadata'              => $metadata,
        'text'                  => $text,
    ];
}

/**
 * Backwards-compatible flat text extractor for TF-IDF indexing.
 */
function extract_pdf_text(string $filePath): string
{
    $res = extract_pdf_with_metadata($filePath);
    $clean = trim(preg_replace('/\s+/', ' ', (string) ($res['text'] ?? '')) ?? '');
    return mb_substr($clean, 0, pdf_max_text_chars());
}