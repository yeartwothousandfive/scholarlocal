<?php
declare(strict_types=1);

/**
 * Automated PDF text extraction, Tesseract OCR preprocessing, and academic metadata parser.
 *
 * Pipeline priority:
 *  1. Python extractor (`algo/pdf_ocr_extract.py`) with pypdf/pdfplumber/pdftotext + Tesseract OCR (pytesseract + OpenCV)
 *  2. CLI `pdftotext` + `pdftoppm` & `tesseract` OCR fallback
 *  3. Pure-PHP FlateDecode stream parser fallback (for restricted shared hosting without shell_exec)
 */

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
 * Pure-PHP / regex academic metadata parser used as fallback when Python is unavailable.
 *
 * @return array{
 *   title: string,
 *   authors: string,
 *   year: ?int,
 *   program: string,
 *   keywords: string,
 *   abstract: string,
 *   missing_fields: string[]
 * }
 */
function parse_academic_metadata(string $text): array
{
    $clean = trim(preg_replace("/\r\n|\r/", "\n", $text) ?? '');
    $lines = array_values(array_filter(array_map('trim', explode("\n", $clean)), static fn(string $l): bool => $l !== ''));

    $title = '';
    $authors = '';
    $year = null;
    $program = '';
    $keywords = '';
    $abstract = '';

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

    foreach (array_slice($lines, 0, 40) as $ln) {
        if ($title === '' && preg_match('/^(?:Title|Study Title|Project Title)\s*[:\-]\s*(.+)$/i', $ln, $m)) {
            $title = trim($m[1]);
        }
        if ($authors === '' && preg_match('/^(?:Authors?|Researchers?|Submitted\s+by|Presented\s+by)\s*[:\-]\s*(.+)$/i', $ln, $m)) {
            $authors = trim($m[1]);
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

    // Cover-page title heuristic
    if ($title === '') {
        $boilerplate = '/^(?:republic of the philippines|polytechnic university of the philippines|office of the|institute of technology|department|a (?:capstone|thesis|research)|presented to|submitted to|in partial fulfillment|manila|sta\.?\s*mesa|program\s*:|authors?\s*:|year\s*:)/i';
        $titleLines = [];
        foreach (array_slice($lines, 0, 20) as $ln) {
            if (preg_match($boilerplate, $ln)) {
                if (!empty($titleLines)) {
                    break;
                }
                continue;
            }
            if (preg_match('/^(?:by|presented by|submitted by)\b/i', $ln)) {
                break;
            }
            if (mb_strlen($ln) >= 6) {
                $titleLines[] = $ln;
                if (mb_strlen(implode(' ', $titleLines)) > 160 || count($titleLines) >= 3) {
                    break;
                }
            }
        }
        if (!empty($titleLines)) {
            $title = trim(implode(' ', $titleLines), " -|:");
        }
    }

    if ($program === '') {
        $early = strtolower(mb_substr($clean, 0, 6000));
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

    if ($year === null && preg_match_all('/\b(20[0-3]\d|199\d)\b/', mb_substr($clean, 0, 6000), $ym)) {
        $years = array_filter(array_map('intval', $ym[1]), static fn(int $y): bool => $y >= 1995 && $y <= 2035);
        if (!empty($years)) {
            $year = max($years);
        }
    }

    if (preg_match('/(?:^|\n)\s*ABSTRACT\s*[:\-]?\s*\n+(.+?)(?=\n\s*(?:Keywords?|Index\s+Terms?|CHAPTER\s+[1I]|INTRODUCTION|TABLE\s+OF\s+CONTENTS|ACKNOWLEDGMENT)\b|$)/is', $clean, $am)) {
        $abstract = trim(preg_replace('/\s+/', ' ', $am[1]) ?? '');
    }

    if ($keywords === '' && preg_match('/(?:Keywords?|Index\s+Terms?)\s*[:\-]\s*([^\n]+)/i', $clean, $km)) {
        $keywords = rtrim(trim($km[1]), '.');
    }

    $missing = [];
    if ($title === '') {
        $missing[] = 'title';
    }
    if ($authors === '') {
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
        'title'          => mb_substr($title, 0, 255),
        'authors'        => mb_substr($authors, 0, 255),
        'year'           => $year,
        'program'        => $program,
        'keywords'       => mb_substr($keywords, 0, 500),
        'abstract'       => mb_substr($abstract, 0, 2500),
        'missing_fields' => $missing,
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
    return trim(mb_substr($joined, 0, 50000));
}

/**
 * CLI pdftoppm + tesseract OCR fallback when Python helper is unavailable.
 */
function pdf_extract_cli_ocr(string $filePath, int $maxPages = 8): string
{
    if (!pdf_shell_exec_available()) {
        return '';
    }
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
    @shell_exec(escapeshellarg($pdftoppm) . ' -png -r 180 -f 1 -l ' . $maxPages . ' ' . escapeshellarg($filePath) . ' ' . escapeshellarg($prefix) . ' 2>/dev/null');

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

    return trim(mb_substr(implode("\n\n", $chunks), 0, 50000));
}

/**
 * Full automated PDF extraction + OCR + academic metadata parser.
 *
 * @return array{
 *   ok: bool,
 *   extraction_method: string,
 *   ocr_used: bool,
 *   char_count: int,
 *   needs_manual_fallback: bool,
 *   metadata: array<string, mixed>,
 *   text: string
 * }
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

    // 1. Primary: Python digital + Tesseract OCR + OpenCV preprocessing pipeline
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

    // 2. Fallback: CLI pdftotext -> pure-PHP -> CLI pdftoppm + tesseract OCR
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

    $text = mb_substr($text, 0, 50000);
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
    return mb_substr($clean, 0, 50000);
}