<?php
/**
 * ProStockXlsx - a small, dependency-free .xlsx (Office Open XML SpreadsheetML) writer.
 *
 * Works on plain PHP 8 shared hosting: no Composer, no ZipArchive. The ZIP container
 * is written by hand using zlib's gzdeflate() + crc32().
 *
 * Supported: multiple sheets, column widths, typed cells (string, number, date, bool),
 * named cell styles (font / fill / border / number format / alignment), frozen header
 * rows, autofilter, and a simple clustered column chart.
 *
 * Safety: cells are NEVER written as formulas. Every string goes into the shared
 * string table, which Excel shows as text and never evaluates, so values such as
 * "=SUM(A1)", "+1", "-2" or "@cmd" stay plain text (no formula injection).
 *
 * Usage:
 *   $x = new ProStockXlsx();
 *   $x->addStyle('head', ['bold' => true, 'fill' => '1E3A8A', 'color' => 'FFFFFF', 'border' => true]);
 *   $s = $x->addSheet('Products');
 *   $x->setColumnWidth($s, 0, 1, 20);           // columns A:B, 0-based
 *   $x->writeRow($s, 0, [['Name', 'head'], ['Price', 'head']]);
 *   $x->writeRow($s, 1, ['Pen', 12.5]);
 *   header(...); echo $x->output();
 */
final class ProStockXlsx
{
    private const MAX_CELL_CHARS = 32767;
    private const EMU_PER_PX = 9525;

    /** @var array<int, array{name:string, rows:array<int, array<int, array{0:string,1:mixed,2:int}>>, cols:array<int, array{0:int,1:int,2:float}>, freezeRows:int, freezeCols:int, filter:?string, charts:array<int, array>}> */
    private array $sheets = [];

    /** @var array<string, int> */
    private array $stringIndex = [];
    /** @var string[] */
    private array $strings = [];
    private int $stringRefs = 0;

    private array $fonts = [];
    private array $fills = [];
    private array $borders = [];
    /** @var array<string, int> custom number formats => id */
    private array $numFmts = [];
    /** @var array<int, array{font:int, fill:int, border:int, numFmt:int, align:?array}> */
    private array $xfs = [];
    /** @var array<string, int> style name => xf index */
    private array $styleNames = [];

    private string $title;
    private string $author;

    private const BUILTIN_FORMATS = [
        'General' => 0, '0' => 1, '0.00' => 2, '#,##0' => 3, '#,##0.00' => 4,
        '0%' => 9, '0.00%' => 10, 'mm-dd-yy' => 14, 'd-mmm-yy' => 15, 'h:mm' => 20, 'm/d/yy h:mm' => 22,
        '@' => 49,
    ];

    public function __construct(string $title = 'ProStock Report', string $author = 'ProStock')
    {
        $this->title = $title;
        $this->author = $author;
        // Defaults required by Excel: font 0, fills 0 (none) and 1 (gray125), border 0, xf 0.
        $this->fonts[] = $this->fontXml(false, 11, null);
        $this->fills[] = '<fill><patternFill patternType="none"/></fill>';
        $this->fills[] = '<fill><patternFill patternType="gray125"/></fill>';
        $this->borders[] = '<border><left/><right/><top/><bottom/><diagonal/></border>';
        $this->xfs[] = ['font' => 0, 'fill' => 0, 'border' => 0, 'numFmt' => 0, 'align' => null];
        $this->styleNames['default'] = 0;
    }

    /* ------------------------------------------------------------------ */
    /* Public API                                                          */
    /* ------------------------------------------------------------------ */

    /**
     * Register a named cell style.
     * Options: bold (bool), size (int), color (hex RRGGBB), fill (hex RRGGBB), border (bool|hex colour),
     *          numFmt (string, e.g. '#,##0', '"₹"#,##0.00', 'yyyy-mm-dd hh:mm'),
     *          align ('left'|'center'|'right'), valign ('top'|'center'|'bottom'), wrap (bool).
     */
    public function addStyle(string $name, array $opt): void
    {
        $fontXml = $this->fontXml(!empty($opt['bold']), (int) ($opt['size'] ?? 11), $opt['color'] ?? null);
        $font = $this->intern($this->fonts, $fontXml);

        $fill = 0;
        if (!empty($opt['fill'])) {
            $rgb = $this->rgb((string) $opt['fill']);
            $fill = $this->intern($this->fills, '<fill><patternFill patternType="solid"><fgColor rgb="' . $rgb . '"/><bgColor indexed="64"/></patternFill></fill>');
        }

        $border = 0;
        if (!empty($opt['border'])) {
            $rgb = $this->rgb(is_string($opt['border']) ? $opt['border'] : 'CBD5E1');
            $side = static fn(string $tag): string => '<' . $tag . ' style="thin"><color rgb="' . $rgb . '"/></' . $tag . '>';
            $border = $this->intern($this->borders, '<border>' . $side('left') . $side('right') . $side('top') . $side('bottom') . '<diagonal/></border>');
        }

        $numFmt = 0;
        if (isset($opt['numFmt']) && $opt['numFmt'] !== '') {
            $code = (string) $opt['numFmt'];
            if (isset(self::BUILTIN_FORMATS[$code])) {
                $numFmt = self::BUILTIN_FORMATS[$code];
            } else {
                if (!isset($this->numFmts[$code])) {
                    $this->numFmts[$code] = 164 + count($this->numFmts);
                }
                $numFmt = $this->numFmts[$code];
            }
        }

        $align = null;
        if (isset($opt['align']) || isset($opt['valign']) || !empty($opt['wrap'])) {
            $align = [
                'h' => in_array($opt['align'] ?? '', ['left', 'center', 'right'], true) ? $opt['align'] : null,
                'v' => in_array($opt['valign'] ?? '', ['top', 'center', 'bottom'], true) ? $opt['valign'] : null,
                'wrap' => !empty($opt['wrap']),
            ];
        }

        $this->xfs[] = ['font' => $font, 'fill' => $fill, 'border' => $border, 'numFmt' => $numFmt, 'align' => $align];
        $this->styleNames[$name] = count($this->xfs) - 1;
    }

    /** Add a worksheet and return its index. The name is made legal and unique. */
    public function addSheet(string $name): int
    {
        $this->sheets[] = [
            'name' => $this->uniqueSheetName($name),
            'rows' => [],
            'cols' => [],
            'freezeRows' => 0,
            'freezeCols' => 0,
            'filter' => null,
            'charts' => [],
        ];
        return count($this->sheets) - 1;
    }

    public function sheetName(int $sheet): string
    {
        return $this->sheets[$sheet]['name'];
    }

    /** Set width (in Excel character units) for 0-based columns $from..$to. */
    public function setColumnWidth(int $sheet, int $from, int $to, float $width): void
    {
        $this->sheets[$sheet]['cols'][] = [max(0, $from), max($from, $to), max(0.0, min(255.0, $width))];
    }

    /**
     * Write one cell. $row/$col are 0-based.
     * Value types: null/'' (empty), int|float (number), string (text), bool, DateTimeInterface (real Excel date).
     * Strings are always text, never formulas.
     */
    public function writeCell(int $sheet, int $row, int $col, mixed $value, string $style = 'default'): void
    {
        if ($row < 0 || $row > 1048575 || $col < 0 || $col > 16383) {
            throw new InvalidArgumentException('Cell out of range');
        }
        $s = $this->styleNames[$style] ?? 0;

        if ($value === null || $value === '') {
            $this->sheets[$sheet]['rows'][$row][$col] = ['e', null, $s];
        } elseif (is_bool($value)) {
            $this->sheets[$sheet]['rows'][$row][$col] = ['b', $value ? '1' : '0', $s];
        } elseif (is_int($value)) {
            $this->sheets[$sheet]['rows'][$row][$col] = ['n', (string) $value, $s];
        } elseif (is_float($value)) {
            if (!is_finite($value)) {
                $this->sheets[$sheet]['rows'][$row][$col] = ['e', null, $s];
            } else {
                $this->sheets[$sheet]['rows'][$row][$col] = ['n', $this->num($value), $s];
            }
        } elseif ($value instanceof DateTimeInterface) {
            $this->sheets[$sheet]['rows'][$row][$col] = ['n', $this->num($this->excelDate($value)), $s];
        } else {
            $this->sheets[$sheet]['rows'][$row][$col] = ['s', $this->sharedString((string) $value), $s];
        }
    }

    /**
     * Write a row starting at column 0 (or $startCol). Each item is either a plain value
     * (uses $defaultStyle) or a [value, styleName] pair.
     */
    public function writeRow(int $sheet, int $row, array $cells, string $defaultStyle = 'default', int $startCol = 0): void
    {
        $col = $startCol;
        foreach ($cells as $cell) {
            if (is_array($cell)) {
                $this->writeCell($sheet, $row, $col, $cell[0] ?? null, (string) ($cell[1] ?? $defaultStyle));
            } else {
                $this->writeCell($sheet, $row, $col, $cell, $defaultStyle);
            }
            $col++;
        }
    }

    /** Freeze the top $rows rows (and optionally the left $cols columns). */
    public function freezePanes(int $sheet, int $rows, int $cols = 0): void
    {
        $this->sheets[$sheet]['freezeRows'] = max(0, $rows);
        $this->sheets[$sheet]['freezeCols'] = max(0, $cols);
    }

    /** Add an autofilter over a 0-based range (header row included). */
    public function autoFilter(int $sheet, int $firstRow, int $firstCol, int $lastRow, int $lastCol): void
    {
        $this->sheets[$sheet]['filter'] = $this->cellRef($firstRow, $firstCol) . ':' . $this->cellRef(max($firstRow, $lastRow), max($firstCol, $lastCol));
    }

    /**
     * Add a clustered column chart.
     * $opt = [
     *   'title' => 'Chart title',
     *   'categories' => [firstRow, lastRow, col],          // 0-based, on the same sheet
     *   'series' => [['name' => 'Stock', 'col' => 3, 'color' => '2563EB'], ...],
     *   'anchor' => [row, col], 'width' => 640, 'height' => 320,   // pixels
     * ]
     */
    public function addColumnChart(int $sheet, array $opt): void
    {
        $this->sheets[$sheet]['charts'][] = $opt;
    }

    /** Build the workbook and return the .xlsx file bytes. */
    public function output(): string
    {
        if (!$this->sheets) {
            $this->addSheet('Sheet1');
        }

        $files = [];
        $sheetCount = count($this->sheets);
        $chartNo = 0;
        $drawingNo = 0;
        $ctOverrides = [];

        foreach ($this->sheets as $i => $sheet) {
            $n = $i + 1;
            $drawingRel = null;
            if ($sheet['charts']) {
                $drawingNo++;
                $drawingRel = 'rId1';
                $files["xl/worksheets/_rels/sheet{$n}.xml.rels"] = $this->relsXml([
                    ['rId1', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/drawing', "../drawings/drawing{$drawingNo}.xml"],
                ]);
                $anchors = '';
                $drawingRels = [];
                foreach ($sheet['charts'] as $k => $chart) {
                    $chartNo++;
                    $rid = 'rId' . ($k + 1);
                    $drawingRels[] = [$rid, 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/chart', "../charts/chart{$chartNo}.xml"];
                    $anchors .= $this->chartAnchorXml($chart, $rid, $k + 2);
                    $files["xl/charts/chart{$chartNo}.xml"] = $this->chartXml($i, $chart, $chartNo);
                    $ctOverrides["/xl/charts/chart{$chartNo}.xml"] = 'application/vnd.openxmlformats-officedocument.drawingml.chart+xml';
                }
                $files["xl/drawings/drawing{$drawingNo}.xml"] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                    . '<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
                    . $anchors . '</xdr:wsDr>';
                $files["xl/drawings/_rels/drawing{$drawingNo}.xml.rels"] = $this->relsXml($drawingRels);
                $ctOverrides["/xl/drawings/drawing{$drawingNo}.xml"] = 'application/vnd.openxmlformats-officedocument.drawing+xml';
            }
            $files["xl/worksheets/sheet{$n}.xml"] = $this->sheetXml($sheet, $i === 0, $drawingRel);
        }

        // Content types
        $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>';
        for ($n = 1; $n <= $sheetCount; $n++) {
            $ct .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }
        foreach ($ctOverrides as $part => $type) {
            $ct .= '<Override PartName="' . $part . '" ContentType="' . $type . '"/>';
        }
        $ct .= '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
            . '</Types>';

        $out = [
            '[Content_Types].xml' => $ct,
            '_rels/.rels' => $this->relsXml([
                ['rId1', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument', 'xl/workbook.xml'],
                ['rId2', 'http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties', 'docProps/core.xml'],
                ['rId3', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties', 'docProps/app.xml'],
            ]),
            'docProps/core.xml' => $this->coreXml(),
            'docProps/app.xml' => $this->appXml(),
            'xl/workbook.xml' => $this->workbookXml(),
            'xl/_rels/workbook.xml.rels' => $this->workbookRelsXml(),
            'xl/styles.xml' => $this->stylesXml(),
            'xl/sharedStrings.xml' => $this->sharedStringsXml(),
        ];

        return $this->zip($out + $files);
    }

    /* ------------------------------------------------------------------ */
    /* XML parts                                                           */
    /* ------------------------------------------------------------------ */

    private function sheetXml(array $sheet, bool $selected, ?string $drawingRel): string
    {
        $maxRow = 0;
        $maxCol = 0;
        $rows = $sheet['rows'];
        ksort($rows);

        $data = '';
        foreach ($rows as $r => $cells) {
            ksort($cells);
            $data .= '<row r="' . ($r + 1) . '">';
            foreach ($cells as $c => [$type, $val, $style]) {
                $ref = $this->cellRef($r, $c);
                $sAttr = $style ? ' s="' . $style . '"' : '';
                if ($type === 'e') {
                    $data .= '<c r="' . $ref . '"' . $sAttr . '/>';
                } elseif ($type === 's') {
                    $data .= '<c r="' . $ref . '"' . $sAttr . ' t="s"><v>' . $val . '</v></c>';
                } elseif ($type === 'b') {
                    $data .= '<c r="' . $ref . '"' . $sAttr . ' t="b"><v>' . $val . '</v></c>';
                } else {
                    $data .= '<c r="' . $ref . '"' . $sAttr . '><v>' . $val . '</v></c>';
                }
                $maxCol = max($maxCol, $c);
            }
            $data .= '</row>';
            $maxRow = max($maxRow, $r);
        }

        $dimension = $rows ? 'A1:' . $this->cellRef($maxRow, $maxCol) : 'A1';

        $fr = $sheet['freezeRows'];
        $fc = $sheet['freezeCols'];
        $view = '<sheetView workbookViewId="0"' . ($selected ? ' tabSelected="1"' : '') . '>';
        if ($fr > 0 || $fc > 0) {
            $topLeft = $this->cellRef($fr, $fc);
            $pane = ($fr > 0 && $fc > 0) ? 'bottomRight' : ($fr > 0 ? 'bottomLeft' : 'topRight');
            $view .= '<pane' . ($fc > 0 ? ' xSplit="' . $fc . '"' : '') . ($fr > 0 ? ' ySplit="' . $fr . '"' : '')
                . ' topLeftCell="' . $topLeft . '" activePane="' . $pane . '" state="frozen"/>'
                . '<selection pane="' . $pane . '" activeCell="' . $topLeft . '" sqref="' . $topLeft . '"/>';
        }
        $view .= '</sheetView>';

        $cols = '';
        if ($sheet['cols']) {
            $cols = '<cols>';
            $defs = $sheet['cols'];
            usort($defs, static fn($a, $b) => $a[0] <=> $b[0]);
            foreach ($defs as [$from, $to, $w]) {
                $cols .= '<col min="' . ($from + 1) . '" max="' . ($to + 1) . '" width="' . $this->num($w) . '" customWidth="1"/>';
            }
            $cols .= '</cols>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<dimension ref="' . $dimension . '"/>'
            . '<sheetViews>' . $view . '</sheetViews>'
            . '<sheetFormatPr defaultRowHeight="15"/>'
            . $cols
            . ($data === '' ? '<sheetData/>' : '<sheetData>' . $data . '</sheetData>')
            . ($sheet['filter'] ? '<autoFilter ref="' . $sheet['filter'] . '"/>' : '')
            . '<pageMargins left="0.7" right="0.7" top="0.75" bottom="0.75" header="0.3" footer="0.3"/>'
            . ($drawingRel ? '<drawing r:id="' . $drawingRel . '"/>' : '')
            . '</worksheet>';
    }

    private function workbookXml(): string
    {
        $sheets = '';
        $names = '';
        foreach ($this->sheets as $i => $sheet) {
            $sheets .= '<sheet name="' . $this->esc($sheet['name']) . '" sheetId="' . ($i + 1) . '" r:id="rId' . ($i + 1) . '"/>';
            if ($sheet['filter']) {
                [$a, $b] = explode(':', $sheet['filter']);
                $names .= '<definedName name="_xlnm._FilterDatabase" localSheetId="' . $i . '" hidden="1">'
                    . $this->esc($this->quoteSheet($sheet['name']) . '!' . $this->absRef($a) . ':' . $this->absRef($b))
                    . '</definedName>';
            }
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<workbookPr/>'
            . '<bookViews><workbookView xWindow="0" yWindow="0" windowWidth="20000" windowHeight="10000" activeTab="0"/></bookViews>'
            . '<sheets>' . $sheets . '</sheets>'
            . ($names !== '' ? '<definedNames>' . $names . '</definedNames>' : '')
            . '<calcPr calcId="124519" fullCalcOnLoad="1"/>'
            . '</workbook>';
    }

    private function workbookRelsXml(): string
    {
        $rels = [];
        $count = count($this->sheets);
        for ($i = 1; $i <= $count; $i++) {
            $rels[] = ['rId' . $i, 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet', 'worksheets/sheet' . $i . '.xml'];
        }
        $rels[] = ['rId' . ($count + 1), 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles', 'styles.xml'];
        $rels[] = ['rId' . ($count + 2), 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings', 'sharedStrings.xml'];
        return $this->relsXml($rels);
    }

    private function stylesXml(): string
    {
        $numFmts = '';
        if ($this->numFmts) {
            $numFmts = '<numFmts count="' . count($this->numFmts) . '">';
            foreach ($this->numFmts as $code => $id) {
                $numFmts .= '<numFmt numFmtId="' . $id . '" formatCode="' . $this->esc((string) $code) . '"/>';
            }
            $numFmts .= '</numFmts>';
        }

        $xfs = '';
        foreach ($this->xfs as $xf) {
            $xfs .= '<xf numFmtId="' . $xf['numFmt'] . '" fontId="' . $xf['font'] . '" fillId="' . $xf['fill'] . '" borderId="' . $xf['border'] . '" xfId="0"'
                . ($xf['numFmt'] ? ' applyNumberFormat="1"' : '')
                . ($xf['font'] ? ' applyFont="1"' : '')
                . ($xf['fill'] ? ' applyFill="1"' : '')
                . ($xf['border'] ? ' applyBorder="1"' : '');
            if ($xf['align']) {
                $a = $xf['align'];
                $xfs .= ' applyAlignment="1"><alignment'
                    . ($a['h'] ? ' horizontal="' . $a['h'] . '"' : '')
                    . ($a['v'] ? ' vertical="' . $a['v'] . '"' : '')
                    . ($a['wrap'] ? ' wrapText="1"' : '')
                    . '/></xf>';
            } else {
                $xfs .= '/>';
            }
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . $numFmts
            . '<fonts count="' . count($this->fonts) . '">' . implode('', $this->fonts) . '</fonts>'
            . '<fills count="' . count($this->fills) . '">' . implode('', $this->fills) . '</fills>'
            . '<borders count="' . count($this->borders) . '">' . implode('', $this->borders) . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="' . count($this->xfs) . '">' . $xfs . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '<dxfs count="0"/><tableStyles count="0" defaultTableStyle="TableStyleMedium9" defaultPivotStyle="PivotStyleLight16"/>'
            . '</styleSheet>';
    }

    private function sharedStringsXml(): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="' . $this->stringRefs . '" uniqueCount="' . count($this->strings) . '">';
        foreach ($this->strings as $s) {
            $xml .= '<si><t xml:space="preserve">' . $s . '</t></si>';
        }
        return $xml . '</sst>';
    }

    private function coreXml(): string
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:dcmitype="http://purl.org/dc/dcmitype/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:title>' . $this->esc($this->title) . '</dc:title>'
            . '<dc:creator>' . $this->esc($this->author) . '</dc:creator>'
            . '<dcterms:created xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:created>'
            . '<dcterms:modified xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:modified>'
            . '</cp:coreProperties>';
    }

    private function appXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties" xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes">'
            . '<Application>ProStock</Application></Properties>';
    }

    private function relsXml(array $rels): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        foreach ($rels as [$id, $type, $target]) {
            $xml .= '<Relationship Id="' . $id . '" Type="' . $type . '" Target="' . $target . '"/>';
        }
        return $xml . '</Relationships>';
    }

    private function chartAnchorXml(array $chart, string $rid, int $shapeId): string
    {
        [$row, $col] = $chart['anchor'] ?? [0, 0];
        $cx = (int) ($chart['width'] ?? 640) * self::EMU_PER_PX;
        $cy = (int) ($chart['height'] ?? 320) * self::EMU_PER_PX;
        return '<xdr:oneCellAnchor>'
            . '<xdr:from><xdr:col>' . (int) $col . '</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>' . (int) $row . '</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:from>'
            . '<xdr:ext cx="' . $cx . '" cy="' . $cy . '"/>'
            . '<xdr:graphicFrame macro="">'
            . '<xdr:nvGraphicFramePr><xdr:cNvPr id="' . $shapeId . '" name="Chart ' . ($shapeId - 1) . '"/><xdr:cNvGraphicFramePr/></xdr:nvGraphicFramePr>'
            . '<xdr:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/></xdr:xfrm>'
            . '<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/chart">'
            . '<c:chart xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" r:id="' . $rid . '"/>'
            . '</a:graphicData></a:graphic>'
            . '</xdr:graphicFrame><xdr:clientData/></xdr:oneCellAnchor>';
    }

    private function chartXml(int $sheetIdx, array $chart, int $chartNo): string
    {
        $sheet = $this->sheets[$sheetIdx];
        $qs = $this->quoteSheet($sheet['name']);
        [$r1, $r2, $catCol] = $chart['categories'];
        $count = max(0, $r2 - $r1 + 1);
        $catAx = 50000000 + $chartNo * 10 + 1;
        $valAx = $catAx + 1;

        // Category cache (text of the category cells)
        $catPts = '';
        for ($i = 0; $i < $count; $i++) {
            $cell = $sheet['rows'][$r1 + $i][$catCol] ?? null;
            $txt = '';
            if ($cell !== null && $cell[0] === 's') {
                $txt = $this->strings[(int) $cell[1]];
            } elseif ($cell !== null && $cell[1] !== null) {
                $txt = $this->esc((string) $cell[1]);
            }
            $catPts .= '<c:pt idx="' . $i . '"><c:v>' . $txt . '</c:v></c:pt>';
        }
        $catRef = $this->esc($qs . '!' . $this->absRef($this->cellRef($r1, $catCol)) . ':' . $this->absRef($this->cellRef($r2, $catCol)));

        $series = '';
        foreach (array_values($chart['series'] ?? []) as $k => $ser) {
            $col = (int) $ser['col'];
            $valPts = '';
            for ($i = 0; $i < $count; $i++) {
                $cell = $sheet['rows'][$r1 + $i][$col] ?? null;
                if ($cell !== null && $cell[0] === 'n') {
                    $valPts .= '<c:pt idx="' . $i . '"><c:v>' . $cell[1] . '</c:v></c:pt>';
                }
            }
            $valRef = $this->esc($qs . '!' . $this->absRef($this->cellRef($r1, $col)) . ':' . $this->absRef($this->cellRef($r2, $col)));
            $series .= '<c:ser><c:idx val="' . $k . '"/><c:order val="' . $k . '"/>'
                . '<c:tx><c:v>' . $this->esc((string) ($ser['name'] ?? ('Series ' . ($k + 1)))) . '</c:v></c:tx>'
                . (!empty($ser['color']) ? '<c:spPr><a:solidFill><a:srgbClr val="' . substr($this->rgb((string) $ser['color']), 2) . '"/></a:solidFill></c:spPr>' : '')
                . '<c:invertIfNegative val="0"/>'
                . '<c:cat><c:strRef><c:f>' . $catRef . '</c:f><c:strCache><c:ptCount val="' . $count . '"/>' . $catPts . '</c:strCache></c:strRef></c:cat>'
                . '<c:val><c:numRef><c:f>' . $valRef . '</c:f><c:numCache><c:formatCode>General</c:formatCode><c:ptCount val="' . $count . '"/>' . $valPts . '</c:numCache></c:numRef></c:val>'
                . '</c:ser>';
        }

        $title = '';
        if (!empty($chart['title'])) {
            $title = '<c:title><c:tx><c:rich><a:bodyPr/><a:lstStyle/><a:p><a:pPr><a:defRPr sz="1400" b="1"/></a:pPr>'
                . '<a:r><a:rPr lang="en-US" sz="1400" b="1"/><a:t>' . $this->esc((string) $chart['title']) . '</a:t></a:r></a:p></c:rich></c:tx>'
                . '<c:overlay val="0"/></c:title><c:autoTitleDeleted val="0"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<c:chartSpace xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<c:roundedCorners val="0"/>'
            . '<c:chart>' . $title
            . '<c:plotArea><c:layout/>'
            . '<c:barChart><c:barDir val="col"/><c:grouping val="clustered"/><c:varyColors val="0"/>' . $series
            . '<c:gapWidth val="150"/><c:axId val="' . $catAx . '"/><c:axId val="' . $valAx . '"/></c:barChart>'
            . '<c:catAx><c:axId val="' . $catAx . '"/><c:scaling><c:orientation val="minMax"/></c:scaling><c:delete val="0"/><c:axPos val="b"/>'
            . '<c:numFmt formatCode="General" sourceLinked="1"/><c:tickLblPos val="nextTo"/><c:crossAx val="' . $valAx . '"/><c:crosses val="autoZero"/>'
            . '<c:auto val="1"/><c:lblAlgn val="ctr"/><c:lblOffset val="100"/><c:noMultiLvlLbl val="0"/></c:catAx>'
            . '<c:valAx><c:axId val="' . $valAx . '"/><c:scaling><c:orientation val="minMax"/></c:scaling><c:delete val="0"/><c:axPos val="l"/><c:majorGridlines/>'
            . '<c:numFmt formatCode="General" sourceLinked="1"/><c:tickLblPos val="nextTo"/><c:crossAx val="' . $catAx . '"/><c:crosses val="autoZero"/>'
            . '<c:crossBetween val="between"/></c:valAx>'
            . '</c:plotArea>'
            . '<c:legend><c:legendPos val="b"/><c:overlay val="0"/></c:legend>'
            . '<c:plotVisOnly val="1"/><c:dispBlanksAs val="gap"/>'
            . '</c:chart></c:chartSpace>';
    }

    /* ------------------------------------------------------------------ */
    /* Helpers                                                             */
    /* ------------------------------------------------------------------ */

    private function fontXml(bool $bold, int $size, ?string $color): string
    {
        $size = max(1, min(409, $size));
        return '<font>' . ($bold ? '<b/>' : '') . '<sz val="' . $size . '"/>'
            . ($color ? '<color rgb="' . $this->rgb($color) . '"/>' : '<color theme="1"/>')
            . '<name val="Calibri"/><family val="2"/>' . ($color ? '' : '<scheme val="minor"/>') . '</font>';
    }

    /** Add $xml to $list if not present; return its index. */
    private function intern(array &$list, string $xml): int
    {
        $idx = array_search($xml, $list, true);
        if ($idx === false) {
            $list[] = $xml;
            return count($list) - 1;
        }
        return (int) $idx;
    }

    /** '#1e3a8a' / '1E3A8A' -> 'FF1E3A8A' (ARGB). Invalid input falls back to black. */
    private function rgb(string $hex): string
    {
        $hex = strtoupper(ltrim(trim($hex), '#'));
        if (preg_match('/^[0-9A-F]{3}$/', $hex)) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        if (!preg_match('/^[0-9A-F]{6}$/', $hex)) {
            $hex = '000000';
        }
        return 'FF' . $hex;
    }

    /** Store a string in the shared-string table (already XML-escaped) and return its index as string. */
    private function sharedString(string $value): string
    {
        $this->stringRefs++;
        $escaped = $this->esc($this->cleanText($value));
        // Excel reads "_xHHHH_" as an escaped character; protect literal occurrences.
        $escaped = preg_replace('/_(x[0-9A-Fa-f]{4}_)/', '_x005F_$1', $escaped) ?? $escaped;
        if (!isset($this->stringIndex[$escaped])) {
            $this->stringIndex[$escaped] = count($this->strings);
            $this->strings[] = $escaped;
        }
        return (string) $this->stringIndex[$escaped];
    }

    /** Make text valid UTF-8, drop characters illegal in XML 1.0, cap at Excel's cell limit. */
    private function cleanText(string $s): string
    {
        if (!mb_check_encoding($s, 'UTF-8')) {
            $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8');
        }
        // XML parsers turn CR/CRLF into LF anyway; do it explicitly so output is predictable.
        $s = str_replace(["\r\n", "\r"], "\n", $s);
        $s = preg_replace('/[^\x{9}\x{A}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $s) ?? '';
        if (mb_strlen($s, 'UTF-8') > self::MAX_CELL_CHARS) {
            $s = mb_substr($s, 0, self::MAX_CELL_CHARS, 'UTF-8');
        }
        return $s;
    }

    private function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Locale-independent number formatting for XML. */
    private function num(float|int $n): string
    {
        if (is_int($n)) {
            return (string) $n;
        }
        if (floor($n) === $n && abs($n) < 1e15) {
            return sprintf('%.0f', $n);
        }
        $s = sprintf('%.15G', $n);
        return str_replace(',', '.', $s);
    }

    /** Excel serial date (1900 date system) from the wall-clock fields of $d. */
    private function excelDate(DateTimeInterface $d): float
    {
        $utc = new DateTimeImmutable($d->format('Y-m-d H:i:s'), new DateTimeZone('UTC'));
        return $utc->getTimestamp() / 86400 + 25569;
    }

    /** 0-based (row, col) -> "A1". */
    public function cellRef(int $row, int $col): string
    {
        $letters = '';
        $n = $col + 1;
        while ($n > 0) {
            $m = ($n - 1) % 26;
            $letters = chr(65 + $m) . $letters;
            $n = intdiv($n - 1, 26);
        }
        return $letters . ($row + 1);
    }

    private function absRef(string $ref): string
    {
        return preg_replace('/^([A-Z]+)(\d+)$/', '\$$1\$$2', $ref) ?? $ref;
    }

    private function quoteSheet(string $name): string
    {
        return "'" . str_replace("'", "''", $name) . "'";
    }

    private function uniqueSheetName(string $name): string
    {
        $name = $this->cleanText($name);
        $name = str_replace(['[', ']', ':', '*', '?', '/', '\\'], ' ', $name);
        $name = preg_replace('/\s+/u', ' ', $name) ?? $name;
        // Max 31 chars; may not start or end with an apostrophe.
        $name = trim(trim(mb_substr(trim(trim($name), "'"), 0, 31, 'UTF-8')), "'");
        if ($name === '' || strcasecmp($name, 'History') === 0) {
            $name = 'Sheet' . (count($this->sheets) + 1);
        }
        $base = $name;
        $candidate = $base;
        $i = 2;
        while ($this->sheetNameTaken($candidate)) {
            $suffix = ' (' . $i++ . ')';
            $candidate = rtrim(mb_substr($base, 0, 31 - strlen($suffix), 'UTF-8')) . $suffix;
        }
        return $candidate;
    }

    private function sheetNameTaken(string $name): bool
    {
        foreach ($this->sheets as $s) {
            if (mb_strtolower($s['name'], 'UTF-8') === mb_strtolower($name, 'UTF-8')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Minimal ZIP writer (PKZIP 2.0, deflate). No ZipArchive needed.
     * @param array<string, string> $files name => contents
     */
    private function zip(array $files): string
    {
        $t = getdate();
        $dosTime = (($t['hours'] & 0x1F) << 11) | (($t['minutes'] & 0x3F) << 5) | (intdiv($t['seconds'], 2) & 0x1F);
        $dosDate = ((max(1980, $t['year']) - 1980) << 9) | ($t['mon'] << 5) | $t['mday'];

        $body = '';
        $central = '';
        $count = 0;
        foreach ($files as $name => $data) {
            $name = (string) $name;
            $crc = crc32($data);
            $deflated = gzdeflate($data, 6);
            if ($deflated === false) {
                throw new RuntimeException('Compression failed');
            }
            $method = 8;
            if (strlen($deflated) >= strlen($data)) {
                $deflated = $data;
                $method = 0;
            }
            $offset = strlen($body);
            // Shared fields: version needed, flags, method, time, date, crc, compressed size, size, name length.
            $common = pack('vvvvvVVVv', 20, 0, $method, $dosTime, $dosDate, $crc, strlen($deflated), strlen($data), strlen($name));

            // Local file header: signature + shared fields + extra length (0) + name + data.
            $body .= pack('V', 0x04034b50) . $common . pack('v', 0) . $name . $deflated;
            // Central directory: signature + version made by + shared fields + extra, comment,
            // disk number, internal attrs, external attrs, local header offset + name.
            $central .= pack('V', 0x02014b50) . pack('v', 20) . $common
                . pack('vvvvVV', 0, 0, 0, 0, 0, $offset) . $name;
            $count++;
        }

        return $body . $central
            . pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen($central), strlen($body), 0);
    }
}
