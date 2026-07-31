<?php
// xlsx-writer.php - A minimal, dependency-free .xlsx (real Excel OOXML)
// generator.
//
// Why this exists: the previous Excel export wrote SpreadsheetML 2003 XML
// content but named it ".xls" - modern Excel's format-sniffing detects that
// mismatch and shows a "file format and extension don't match, could be
// corrupted or unsafe" warning before opening it, which has no place on a
// document handed to a client. An .xlsx file is just a ZIP archive of a few
// small XML parts - this builds that archive directly (ZIP via gzdeflate()
// and crc32(), both PHP core - no ext-zip needed, since it isn't installed
// in this project's Docker image) so the output is a genuine Excel file,
// not something disguised as one.
//
// Deliberately minimal: one worksheet, inline strings (no shared-strings
// table), a handful of cell styles (normal / bold / big-bold / shaded
// table-head), explicit column widths. Good enough for an invoice; not a
// general-purpose spreadsheet library.

class SimpleXLSX {
    // Style indices, matching the cellXfs order built in styleSheetXml().
    public const STYLE_NORMAL = 0;
    public const STYLE_BOLD = 1;
    public const STYLE_HEADER = 2;   // bold, size 14
    public const STYLE_TABLEHEAD = 3; // bold + shaded fill

    private array $rows = [];        // each: array of ['v'=>value,'type'=>'s'|'n','style'=>int]
    private array $colWidths = [];   // 1-indexed column number => width
    private ?array $image = null;    // ['data'=>jpeg bytes,'dispW'=>px,'dispH'=>px]

    public function setColumnWidths(array $widths): void {
        $this->colWidths = $widths;
    }

    // Places a logo image anchored at the top-left of the sheet (cell A1).
    // $jpegData is raw JPEG bytes (see image-helpers.php's load_logo_as_jpeg()
    // for turning any PNG/GIF/WEBP logo into that). $dispW/$dispH are the
    // size to draw it at, in pixels - independent of the source image's
    // actual pixel dimensions, same idea as SimplePDF::drawImage().
    public function setLogo(string $jpegData, int $dispW, int $dispH): void {
        $this->image = ['data' => $jpegData, 'dispW' => $dispW, 'dispH' => $dispH];
    }

    // $cells: list of ['value' => ..., 'type' => 'string'|'number', 'style' => int]
    public function addRow(array $cells): void {
        $this->rows[] = $cells;
    }

    public function addEmptyRow(): void {
        $this->rows[] = [];
    }

    private function colLetter(int $n): string {
        $letters = '';
        while ($n > 0) {
            $rem = ($n - 1) % 26;
            $letters = chr(65 + $rem) . $letters;
            $n = intdiv($n - 1, 26);
        }
        return $letters;
    }

    private function xmlEscape(string $s): string {
        return htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private function contentTypesXml(): string {
        $imageTypes = $this->image
            ? '<Default Extension="jpeg" ContentType="image/jpeg"/>' .
              '<Override PartName="/xl/drawings/drawing1.xml" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/>'
            : '';
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
            '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">' .
            '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>' .
            '<Default Extension="xml" ContentType="application/xml"/>' .
            $imageTypes .
            '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>' .
            '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>' .
            '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>' .
            '</Types>';
    }

    // ---------- Logo drawing parts (only built when setLogo() was called) ----------

    // A oneCellAnchor anchored at A1 with a small inset, sized to
    // dispW/dispH (converted to EMU - English Metric Units, 9525 per pixel
    // at 96dpi - the unit OOXML drawings use for everything).
    private function drawingXml(): string {
        $cx = $this->image['dispW'] * 9525;
        $cy = $this->image['dispH'] * 9525;
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
            '<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">' .
            '<xdr:oneCellAnchor>' .
            '<xdr:from><xdr:col>0</xdr:col><xdr:colOff>19050</xdr:colOff><xdr:row>0</xdr:row><xdr:rowOff>19050</xdr:rowOff></xdr:from>' .
            '<xdr:ext cx="' . $cx . '" cy="' . $cy . '"/>' .
            '<xdr:pic>' .
            '<xdr:nvPicPr><xdr:cNvPr id="2" name="Logo"/><xdr:cNvPicPr><a:picLocks noChangeAspect="1"/></xdr:cNvPicPr></xdr:nvPicPr>' .
            '<xdr:blipFill><a:blip xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" r:embed="rId1"/><a:stretch><a:fillRect/></a:stretch></xdr:blipFill>' .
            '<xdr:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></xdr:spPr>' .
            '</xdr:pic>' .
            '<xdr:clientData/>' .
            '</xdr:oneCellAnchor>' .
            '</xdr:wsDr>';
    }

    private function drawingRelsXml(): string {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
            '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' .
            '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="../media/image1.jpeg"/>' .
            '</Relationships>';
    }

    private function sheetRelsXml(): string {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
            '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' .
            '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/drawing" Target="../drawings/drawing1.xml"/>' .
            '</Relationships>';
    }

    private function rootRelsXml(): string {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
            '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' .
            '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>' .
            '</Relationships>';
    }

    private function workbookXml(): string {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
            '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">' .
            '<sheets><sheet name="Invoice" sheetId="1" r:id="rId1"/></sheets>' .
            '</workbook>';
    }

    private function workbookRelsXml(): string {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
            '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' .
            '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>' .
            '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>' .
            '</Relationships>';
    }

    private function stylesXml(): string {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
            '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' .
            '<fonts count="3">' .
            '<font><sz val="11"/><name val="Calibri"/></font>' .
            '<font><b/><sz val="11"/><name val="Calibri"/></font>' .
            '<font><b/><sz val="14"/><name val="Calibri"/></font>' .
            '</fonts>' .
            '<fills count="3">' .
            '<fill><patternFill patternType="none"/></fill>' .
            '<fill><patternFill patternType="gray125"/></fill>' .
            '<fill><patternFill patternType="solid"><fgColor rgb="FFF1F5F9"/><bgColor indexed="64"/></patternFill></fill>' .
            '</fills>' .
            '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>' .
            '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>' .
            '<cellXfs count="4">' .
            '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>' .
            '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>' .
            '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>' .
            '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>' .
            '</cellXfs>' .
            '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>' .
            '</styleSheet>';
    }

    private function sheetXml(): string {
        $cols = '';
        if ($this->colWidths) {
            $cols = '<cols>';
            foreach ($this->colWidths as $i => $w) {
                $cols .= '<col min="' . $i . '" max="' . $i . '" width="' . $w . '" customWidth="1"/>';
            }
            $cols .= '</cols>';
        }

        $rowsXml = '';
        $rowNum = 0;
        foreach ($this->rows as $cells) {
            $rowNum++;
            $rowsXml .= '<row r="' . $rowNum . '">';
            $colNum = 0;
            foreach ($cells as $cell) {
                $colNum++;
                $ref = $this->colLetter($colNum) . $rowNum;
                $style = $cell['style'] ?? self::STYLE_NORMAL;
                if (($cell['type'] ?? 'string') === 'number') {
                    $v = is_numeric($cell['value']) ? (0 + $cell['value']) : 0;
                    $rowsXml .= '<c r="' . $ref . '" s="' . $style . '"><v>' . $v . '</v></c>';
                } else {
                    $text = $this->xmlEscape((string)($cell['value'] ?? ''));
                    $rowsXml .= '<c r="' . $ref . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">' . $text . '</t></is></c>';
                }
            }
            $rowsXml .= '</row>';
        }

        // r:id namespace only needs declaring when a <drawing> element is
        // actually present, but declaring it unconditionally is harmless.
        $drawingRef = $this->image ? '<drawing r:id="rId1"/>' : '';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
            '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">' .
            $cols .
            '<sheetData>' . $rowsXml . '</sheetData>' .
            $drawingRef .
            '</worksheet>';
    }

    // ---------- Minimal ZIP container (no ext-zip required) ----------
    private function buildZip(array $files): string {
        $localParts = '';
        $centralParts = '';
        $offset = 0;

        foreach ($files as $name => $content) {
            $crc = crc32($content);
            $compressed = gzdeflate($content, 6);
            $uncompressedSize = strlen($content);
            $compressedSize = strlen($compressed);
            $nameLen = strlen($name);

            $localHeader = pack(
                'VvvvvvVVVvv',
                0x04034b50, // local file header signature
                20,         // version needed
                0,          // flags
                8,          // compression method: deflate
                0,          // mod time
                0x21,       // mod date (arbitrary valid value: 1980-01-01)
                $crc,
                $compressedSize,
                $uncompressedSize,
                $nameLen,
                0           // extra field length
            );
            $localParts .= $localHeader . $name . $compressed;

            $centralHeader = pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014b50, // central directory signature
                20,         // version made by
                20,         // version needed
                0,          // flags
                8,          // compression method
                0,          // mod time
                0x21,       // mod date
                $crc,
                $compressedSize,
                $uncompressedSize,
                $nameLen,
                0,          // extra field length
                0,          // comment length
                0,          // disk number start
                0,          // internal file attributes
                0,          // external file attributes
                $offset     // relative offset of local header
            );
            $centralParts .= $centralHeader . $name;

            $offset += strlen($localHeader) + $nameLen + $compressedSize;
        }

        $centralDirOffset = $offset;
        $centralDirSize = strlen($centralParts);
        $count = count($files);

        $endRecord = pack(
            'VvvvvVVv',
            0x06054b50, // end of central directory signature
            0,          // disk number
            0,          // disk with central directory
            $count,     // entries on this disk
            $count,     // total entries
            $centralDirSize,
            $centralDirOffset,
            0           // comment length
        );

        return $localParts . $centralParts . $endRecord;
    }

    public function output(): string {
        $files = [
            '[Content_Types].xml' => $this->contentTypesXml(),
            '_rels/.rels' => $this->rootRelsXml(),
            'xl/workbook.xml' => $this->workbookXml(),
            'xl/_rels/workbook.xml.rels' => $this->workbookRelsXml(),
            'xl/styles.xml' => $this->stylesXml(),
            'xl/worksheets/sheet1.xml' => $this->sheetXml(),
        ];
        if ($this->image) {
            $files['xl/worksheets/_rels/sheet1.xml.rels'] = $this->sheetRelsXml();
            $files['xl/drawings/drawing1.xml'] = $this->drawingXml();
            $files['xl/drawings/_rels/drawing1.xml.rels'] = $this->drawingRelsXml();
            $files['xl/media/image1.jpeg'] = $this->image['data'];
        }
        return $this->buildZip($files);
    }

    public function send(string $filename): void {
        $body = $this->output();
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($body));
        header('Cache-Control: private, max-age=0, must-revalidate');
        echo $body;
    }
}
