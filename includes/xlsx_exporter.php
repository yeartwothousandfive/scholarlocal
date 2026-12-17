<?php
declare(strict_types=1);

/**
 * Pure-PHP OOXML (.xlsx) Excel Workbook Generator for ScholarLocal
 * Zero external dependencies (does not require ZipArchive or Python).
 * Produces properly formatted Microsoft Excel workbooks with:
 *  - PUP Maroon & Gold styled headers, title banner, metadata row, and zebra striping
 *  - Frozen header pane, AutoFilter, wrapped text, thin cell borders, and auto-fitted column widths
 *  - Multi-sheet support (Audit Logs + Summary)
 *  - XML control-character sanitization & spreadsheet formula-injection protection
 */

class ScholarLocalXlsxBuilder
{
    /** @var array<int, array{name: string, title: string, subtitle: string, headers: string[], rows: array<int, array<int, string|int|float>>, col_widths: float[]}> */
    private array $sheets = [];

    /**
     * Adds a worksheet to the workbook.
     *
     * @param string $name Worksheet tab name (max 31 chars)
     * @param string $title Top merged title banner
     * @param string $subtitle Second merged metadata/subtitle row
     * @param string[] $headers Column header labels
     * @param array<int, array<int, string|int|float|null>> $rows Data rows
     * @param float[] $minWidths Optional minimum column widths
     */
    public function addSheet(
        string $name,
        string $title,
        string $subtitle,
        array $headers,
        array $rows,
        array $minWidths = []
    ): void {
        $safeName = preg_replace('/[:\\\\\/?*\[\]]/', ' ', trim($name)) ?: 'Sheet';
        $safeName = mb_substr($safeName, 0, 31, 'UTF-8');

        $colCount = max(1, count($headers));
        $widths = [];
        for ($c = 0; $c < $colCount; $c++) {
            $hLen = mb_strlen((string) ($headers[$c] ?? ''), 'UTF-8');
            $base = isset($minWidths[$c]) ? (float) $minWidths[$c] : max(12.0, $hLen + 4.0);
            $widths[$c] = $base;
        }

        $cleanRows = [];
        foreach ($rows as $row) {
            $cleanRow = [];
            for ($c = 0; $c < $colCount; $c++) {
                $val = $row[$c] ?? '';
                if (is_int($val) || is_float($val)) {
                    $cleanRow[] = $val;
                    $len = strlen((string) $val) + 3;
                } else {
                    $str = self::sanitizeText((string) $val);
                    $cleanRow[] = $str;
                    $len = min(48, mb_strlen($str, 'UTF-8') + 3);
                }
                if ($len > $widths[$c]) {
                    $widths[$c] = min(48.0, (float) $len);
                }
            }
            $cleanRows[] = $cleanRow;
        }

        $this->sheets[] = [
            'name'       => $safeName,
            'title'      => self::sanitizeText($title),
            'subtitle'   => self::sanitizeText($subtitle),
            'headers'    => array_map(static fn($h): string => self::sanitizeText((string) $h), $headers),
            'rows'       => $cleanRows,
            'col_widths' => $widths,
        ];
    }

    /**
     * Generates the binary .xlsx workbook contents.
     */
    public function build(): string
    {
        if (empty($this->sheets)) {
            $this->addSheet('Report', 'ScholarLocal Report', '', ['Message'], [['No data available.']]);
        }

        $entries = [];
        $entries['[Content_Types].xml'] = $this->buildContentTypesXml();
        $entries['_rels/.rels'] = $this->buildRootRelsXml();
        $entries['xl/workbook.xml'] = $this->buildWorkbookXml();
        $entries['xl/_rels/workbook.xml.rels'] = $this->buildWorkbookRelsXml();
        $entries['xl/styles.xml'] = $this->buildStylesXml();

        foreach ($this->sheets as $idx => $sheet) {
            $sheetNum = $idx + 1;
            $entries["xl/worksheets/sheet{$sheetNum}.xml"] = $this->buildWorksheetXml($sheet);
        }

        return self::createZipArchive($entries);
    }

    private static function sanitizeText(string $value): string
    {
        // Scrub invalid UTF-8 bytes before regex so malformed bytes never wipe a cell
        $clean = function_exists('mb_scrub')
            ? mb_scrub($value, 'UTF-8')
            : (iconv('UTF-8', 'UTF-8//IGNORE', $value) ?: $value);
        // Remove XML 1.0 invalid control characters
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $clean) ?? $clean;
        // Prevent CSV/Excel formula injection (including leading whitespace/tabs and leading '-')
        if ($clean !== '' && preg_match('/^[\s\t\r\n]*[=+\-@]/', $clean) === 1) {
            $clean = "'" . $clean;
        }
        return $clean;
    }

    private static function xmlEsc(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function colLetter(int $index): string
    {
        $letter = '';
        $n = $index + 1;
        while ($n > 0) {
            $rem = ($n - 1) % 26;
            $letter = chr(65 + $rem) . $letter;
            $n = intdiv($n - 1, 26);
        }
        return $letter;
    }

    private function buildContentTypesXml(): string
    {
        $sheetOverrides = '';
        foreach ($this->sheets as $idx => $_) {
            $num = $idx + 1;
            $sheetOverrides .= '<Override PartName="/xl/worksheets/sheet' . $num . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . $sheetOverrides
            . '</Types>';
    }

    private function buildRootRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    private function buildWorkbookXml(): string
    {
        $sheetsXml = '';
        foreach ($this->sheets as $idx => $sheet) {
            $num = $idx + 1;
            $sheetsXml .= '<sheet name="' . self::xmlEsc($sheet['name']) . '" sheetId="' . $num . '" r:id="rId' . $num . '"/>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>' . $sheetsXml . '</sheets>'
            . '</workbook>';
    }

    private function buildWorkbookRelsXml(): string
    {
        $rels = '';
        $count = count($this->sheets);
        for ($i = 1; $i <= $count; $i++) {
            $rels .= '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $i . '.xml"/>';
        }
        $styleRid = $count + 1;
        $rels .= '<Relationship Id="rId' . $styleRid . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $rels
            . '</Relationships>';
    }

    /**
     * Styles index map:
     *  0 = Base body (white fill, thin border, wrap, top align)
     *  1 = Title banner (14pt bold white on PUP Maroon #800000)
     *  2 = Subtitle metadata (10pt italic dark maroon on Warm Gold #FDF6E9)
     *  3 = Table header (10.5pt bold white on PUP Maroon #800000, gold bottom border)
     *  4 = Zebra body row (soft cream #FAF7F2, thin border, wrap, top align)
     *  5 = Base numeric/ID cell (white fill, centered, thin border)
     *  6 = Zebra numeric/ID cell (soft cream #FAF7F2, centered, thin border)
     */
    private function buildStylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="4">'
            .   '<font><sz val="10"/><color rgb="FF1D1D20"/><name val="Calibri"/></font>'
            .   '<font><b/><sz val="14"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            .   '<font><i/><sz val="10"/><color rgb="FF4E0713"/><name val="Calibri"/></font>'
            .   '<font><b/><sz val="10.5"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="5">'
            .   '<fill><patternFill patternType="none"/></fill>'
            .   '<fill><patternFill patternType="gray125"/></fill>'
            .   '<fill><patternFill patternType="solid"><fgColor rgb="FF800000"/><bgColor indexed="64"/></patternFill></fill>'
            .   '<fill><patternFill patternType="solid"><fgColor rgb="FFFDF6E9"/><bgColor indexed="64"/></patternFill></fill>'
            .   '<fill><patternFill patternType="solid"><fgColor rgb="FFFAF7F2"/><bgColor indexed="64"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="3">'
            .   '<border><left/><right/><top/><bottom/><diagonal/></border>'
            .   '<border>'
            .     '<left style="thin"><color rgb="FFDAD2C7"/></left>'
            .     '<right style="thin"><color rgb="FFDAD2C7"/></right>'
            .     '<top style="thin"><color rgb="FFDAD2C7"/></top>'
            .     '<bottom style="thin"><color rgb="FFDAD2C7"/></bottom>'
            .     '<diagonal/>'
            .   '</border>'
            .   '<border>'
            .     '<left style="thin"><color rgb="FF650D1B"/></left>'
            .     '<right style="thin"><color rgb="FF650D1B"/></right>'
            .     '<top style="thin"><color rgb="FF650D1B"/></top>'
            .     '<bottom style="medium"><color rgb="FFD4AF37"/></bottom>'
            .     '<diagonal/>'
            .   '</border>'
            . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="7">'
            .   '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="top" wrapText="1"/></xf>'
            .   '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            .   '<xf numFmtId="0" fontId="2" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            .   '<xf numFmtId="0" fontId="3" fillId="2" borderId="2" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
            .   '<xf numFmtId="0" fontId="0" fillId="4" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="top" wrapText="1"/></xf>'
            .   '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="top"/></xf>'
            .   '<xf numFmtId="0" fontId="0" fillId="4" borderId="1" xfId="0" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="top"/></xf>'
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }

    /**
     * @param array{name: string, title: string, subtitle: string, headers: string[], rows: array<int, array<int, string|int|float>>, col_widths: float[]} $sheet
     */
    private function buildWorksheetXml(array $sheet): string
    {
        $colCount = max(1, count($sheet['headers']));
        $lastCol = self::colLetter($colCount - 1);

        // Column definitions
        $colsXml = '<cols>';
        foreach ($sheet['col_widths'] as $idx => $w) {
            $colNum = $idx + 1;
            $colsXml .= '<col min="' . $colNum . '" max="' . $colNum . '" width="' . number_format($w, 2, '.', '') . '" customWidth="1"/>';
        }
        $colsXml .= '</cols>';

        // Rows
        $rowsXml = '';

        // Row 1: Title banner
        $rowsXml .= '<row r="1" ht="28" customHeight="1">'
            . '<c r="A1" t="inlineStr" s="1"><is><t>' . self::xmlEsc($sheet['title']) . '</t></is></c>';
        for ($c = 1; $c < $colCount; $c++) {
            $rowsXml .= '<c r="' . self::colLetter($c) . '1" s="1"/>';
        }
        $rowsXml .= '</row>';

        // Row 2: Subtitle / export metadata
        $rowsXml .= '<row r="2" ht="20" customHeight="1">'
            . '<c r="A2" t="inlineStr" s="2"><is><t>' . self::xmlEsc($sheet['subtitle']) . '</t></is></c>';
        for ($c = 1; $c < $colCount; $c++) {
            $rowsXml .= '<c r="' . self::colLetter($c) . '2" s="2"/>';
        }
        $rowsXml .= '</row>';

        // Row 3: Blank spacer
        $rowsXml .= '<row r="3" ht="8" customHeight="1"/>';

        // Row 4: Table headers
        $rowsXml .= '<row r="4" ht="24" customHeight="1">';
        foreach ($sheet['headers'] as $c => $h) {
            $ref = self::colLetter($c) . '4';
            $rowsXml .= '<c r="' . $ref . '" t="inlineStr" s="3"><is><t>' . self::xmlEsc($h) . '</t></is></c>';
        }
        $rowsXml .= '</row>';

        // Data rows starting at row 5
        $rowNum = 5;
        foreach ($sheet['rows'] as $rIdx => $row) {
            $isZebra = ($rIdx % 2 === 1);
            $rowsXml .= '<row r="' . $rowNum . '">';
            foreach ($row as $c => $val) {
                $ref = self::colLetter($c) . $rowNum;
                if (is_int($val) || is_float($val)) {
                    $styleId = $isZebra ? 6 : 5;
                    $rowsXml .= '<c r="' . $ref . '" s="' . $styleId . '"><v>' . $val . '</v></c>';
                } else {
                    $styleId = $isZebra ? 4 : 0;
                    $rowsXml .= '<c r="' . $ref . '" t="inlineStr" s="' . $styleId . '"><is><t xml:space="preserve">' . self::xmlEsc((string) $val) . '</t></is></c>';
                }
            }
            $rowsXml .= '</row>';
            $rowNum++;
        }

        $lastRow = max(4, $rowNum - 1);
        $mergeXml = '';
        if ($colCount > 1) {
            $mergeXml = '<mergeCells count="2">'
                . '<mergeCell ref="A1:' . $lastCol . '1"/>'
                . '<mergeCell ref="A2:' . $lastCol . '2"/>'
                . '</mergeCells>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="4" topLeftCell="A5" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="19"/>'
            . $colsXml
            . '<sheetData>' . $rowsXml . '</sheetData>'
            . '<autoFilter ref="A4:' . $lastCol . $lastRow . '"/>'
            . $mergeXml
            . '<pageSetup orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
            . '</worksheet>';
    }

    /**
     * Minimal RFC 1951 / PKZIP archive builder (DEFLATE compression via gzdeflate).
     *
     * @param array<string, string> $files Map of archive path => binary content
     */
    private static function createZipArchive(array $files): string
    {
        $data = '';
        $centralDir = '';
        $offset = 0;
        $count = 0;

        $now = getdate();
        $dosTime = (($now['hours'] << 11) | ($now['minutes'] << 5) | ($now['seconds'] >> 1)) & 0xFFFF;
        $dosDate = ((max(0, $now['year'] - 1980) << 9) | ($now['mon'] << 5) | $now['mday']) & 0xFFFF;

        foreach ($files as $name => $content) {
            $uncompLen = strlen($content);
            $crc = crc32($content);
            if ($crc < 0) {
                $crc += 4294967296;
            }

            if (function_exists('gzdeflate')) {
                $compressed = gzdeflate($content, 6);
                $method = 8;
            } else {
                $compressed = $content;
                $method = 0;
            }
            if ($compressed === false) {
                $compressed = $content;
                $method = 0;
            }

            $compLen = strlen($compressed);
            $nameLen = strlen($name);

            // Local file header
            $localHeader = pack(
                'VvvvvvVVVvv',
                0x04034b50,
                20,
                0x0800, // UTF-8 filename flag
                $method,
                $dosTime,
                $dosDate,
                $crc,
                $compLen,
                $uncompLen,
                $nameLen,
                0
            );
            $data .= $localHeader . $name . $compressed;

            // Central directory header
            $centralDir .= pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014b50,
                20,
                20,
                0x0800,
                $method,
                $dosTime,
                $dosDate,
                $crc,
                $compLen,
                $uncompLen,
                $nameLen,
                0,
                0,
                0,
                0,
                32,
                $offset
            ) . $name;

            $offset += strlen($localHeader) + $nameLen + $compLen;
            $count++;
        }

        $cdSize = strlen($centralDir);
        $eocd = pack(
            'VvvvvVVv',
            0x06054b50,
            0,
            0,
            $count,
            $count,
            $cdSize,
            $offset,
            0
        );

        return $data . $centralDir . $eocd;
    }
}