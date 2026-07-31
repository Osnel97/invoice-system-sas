<?php
// pdf-writer.php - A minimal, dependency-free PDF generator.
//
// Why this exists: the browser's "Print -> Save as PDF" dialog stamps its
// own date/time and page URL onto the output (a browser feature, not
// something a webpage can control), which isn't appropriate for a document
// handed to a client. This writes real PDF bytes directly - no browser
// involved at all, so there's nothing for a browser to stamp - the same
// "no external library" approach already used for the Word/Excel exports,
// just applied to the PDF format's own text-based object structure instead
// of HTML or SpreadsheetML.
//
// Deliberately minimal: standard (non-embedded) Helvetica/Helvetica-Bold
// fonts only, single-color text/lines/rects, Latin-1-range text only
// (covers English and Swahili business content). Good enough for an
// invoice; not a general-purpose PDF library.

class SimplePDF {
    private float $pageWidth;
    private float $pageHeight;
    private array $pages = [];       // each: ['content' => string]
    private string $currentContent = '';
    private string $currentFont = 'F1';
    private float $currentFontSize = 10;
    private bool $hasPage = false;
    private array $images = [];      // 'Im1' => ['data' => jpeg bytes, 'w' => px, 'h' => px]

    public function __construct(string $size = 'A4') {
        // Point sizes (1/72 inch)
        if ($size === 'A4') {
            $this->pageWidth = 595.28;
            $this->pageHeight = 841.89;
        } else { // Letter
            $this->pageWidth = 612.0;
            $this->pageHeight = 792.0;
        }
    }

    public function pageWidth(): float { return $this->pageWidth; }
    public function pageHeight(): float { return $this->pageHeight; }

    public function addPage(): void {
        if ($this->hasPage) {
            $this->pages[] = $this->currentContent;
        }
        $this->currentContent = '';
        $this->hasPage = true;
    }

    public function setFont(string $style = '', float $size = 10): void {
        $this->currentFont = ($style === 'B') ? 'F2' : 'F1';
        $this->currentFontSize = $size;
    }

    // x, y measured from the TOP-LEFT of the page (more natural for laying
    // out a document top-down) - converted to PDF's bottom-left origin here.
    //
    // Always explicitly sets the fill color (default black) before drawing.
    // PDF's fill color is one shared piece of graphics state used by BOTH
    // shape fills (rect with style 'F') and text - without resetting it
    // here, text drawn after any filled rectangle (like the table header
    // background) would silently inherit that rectangle's color instead of
    // being black, which is exactly what made every row wash out gray.
    public function text(float $x, float $y, string $str, array $rgb = [0, 0, 0]): void {
        $pdfY = $this->pageHeight - $y;
        $escaped = $this->escapeText($str);
        $this->currentContent .= sprintf(
            "%s rg BT /%s %s Tf 1 0 0 1 %s %s Tm (%s) Tj ET\n",
            $this->colorParts($rgb),
            $this->currentFont,
            $this->num($this->currentFontSize),
            $this->num($x),
            $this->num($pdfY),
            $escaped
        );
    }

    public function line(float $x1, float $y1, float $x2, float $y2, float $width = 0.75, array $rgb = [0, 0, 0]): void {
        $this->currentContent .= sprintf(
            "%s w %s RG %s %s m %s %s l S\n",
            $this->num($width),
            $this->colorParts($rgb),
            $this->num($x1), $this->num($this->pageHeight - $y1),
            $this->num($x2), $this->num($this->pageHeight - $y2)
        );
    }

    // x, y = top-left corner of the rectangle, w/h = width/height.
    // style: 'S' stroke, 'F' fill, 'FD' fill then stroke.
    public function rect(float $x, float $y, float $w, float $h, string $style = 'S', array $rgb = [0, 0, 0]): void {
        $pdfY = $this->pageHeight - $y - $h;
        $colors = $this->colorParts($rgb);
        if ($style === 'F') {
            $this->currentContent .= "$colors rg\n";
            $op = 'f';
        } elseif ($style === 'FD') {
            $this->currentContent .= "$colors rg $colors RG\n";
            $op = 'B';
        } else {
            $this->currentContent .= "$colors RG\n";
            $op = 'S';
        }
        $this->currentContent .= sprintf(
            "%s %s %s %s re %s\n",
            $this->num($x), $this->num($pdfY), $this->num($w), $this->num($h), $op
        );
    }

    // Registers raw JPEG bytes (already encoded - see export-pdf.php's use
    // of GD to normalize PNG/GIF/WEBP logos to JPEG first) as an image
    // resource, returning a name to pass to drawImage(). JPEG specifically
    // because PDF can embed it byte-for-byte via /Filter /DCTDecode with no
    // re-encoding - PNG would need its own filtered/deflated pixel data
    // decoded by hand, which isn't worth it for a logo image.
    public function addImage(string $jpegData, int $pxWidth, int $pxHeight): string {
        $name = 'Im' . (count($this->images) + 1);
        $this->images[$name] = ['data' => $jpegData, 'w' => $pxWidth, 'h' => $pxHeight];
        return $name;
    }

    // x, y = top-left corner (page coordinates, like text()/rect()); w/h =
    // the size to draw it at in points (independent of the image's actual
    // pixel dimensions).
    public function drawImage(string $name, float $x, float $y, float $w, float $h): void {
        $pdfY = $this->pageHeight - $y - $h;
        $this->currentContent .= sprintf(
            "q %s 0 0 %s %s %s cm /%s Do Q\n",
            $this->num($w), $this->num($h), $this->num($x), $this->num($pdfY), $name
        );
    }

    // Rough per-character width estimate for standard Helvetica, as a
    // fraction of the font size - accurate widths need the font's AFM
    // metrics, which isn't worth vendoring for one wrapping helper.
    private function charWidth(string $ch): float {
        if (strpos('MWmw', $ch) !== false) return 0.83;
        if (strpos("iIljt.,:;!'|fr ", $ch) !== false) return 0.30;
        if (ctype_upper($ch)) return 0.68;
        return 0.52;
    }

    public function stringWidth(string $text, float $size): float {
        $w = 0.0;
        $len = strlen($text);
        for ($i = 0; $i < $len; $i++) $w += $this->charWidth($text[$i]);
        return $w * $size;
    }

    // Splits text into lines that fit within $maxWidth at $size.
    public function wrapText(string $text, float $maxWidth, float $size): array {
        $words = preg_split('/\s+/', trim($text));
        $lines = [];
        $cur = '';
        foreach ($words as $word) {
            $test = $cur === '' ? $word : $cur . ' ' . $word;
            if ($this->stringWidth($test, $size) > $maxWidth && $cur !== '') {
                $lines[] = $cur;
                $cur = $word;
            } else {
                $cur = $test;
            }
        }
        if ($cur !== '') $lines[] = $cur;
        return $lines ?: [''];
    }

    private function colorParts(array $rgb): string {
        [$r, $g, $b] = $rgb;
        return sprintf('%s %s %s', $this->num($r / 255), $this->num($g / 255), $this->num($b / 255));
    }

    private function num(float $n): string {
        // Trim trailing zeros so the content stream stays compact/valid.
        return rtrim(rtrim(number_format($n, 3, '.', ''), '0'), '.') ?: '0';
    }

    // PDF's standard fonts only support single-byte (WinAnsi/Latin-1)
    // text - convert from the app's UTF-8 and escape the three characters
    // that are special inside a PDF literal string. Uses mbstring (already
    // required by this app) rather than ext-iconv, which isn't installed
    // in the project's Docker image.
    private function escapeText(string $str): string {
        $converted = @mb_convert_encoding($str, 'Windows-1252', 'UTF-8');
        if (!is_string($converted) || $converted === '') $converted = $str;
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $converted);
    }

    // Builds the full PDF byte string.
    public function output(): string {
        if ($this->hasPage) {
            $this->pages[] = $this->currentContent;
        }
        $pageCount = count($this->pages);
        if ($pageCount === 0) {
            $this->pages[] = '';
            $pageCount = 1;
        }

        $objects = [];   // 1-indexed by object number, values = object body (without "N 0 obj"/"endobj")
        $objects[1] = "<< /Type /Catalog /Pages 2 0 R >>";

        $kids = [];
        // Object 3 = Helvetica, 4 = Helvetica-Bold
        $objects[3] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>";
        $objects[4] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>";

        $nextObj = 5;

        // Image XObjects (if any) get their own objects, referenced by
        // name from every page's /Resources - simplest to just make every
        // image available on every page rather than tracking per-page use.
        $imageObjNums = [];
        foreach ($this->images as $name => $img) {
            $imgObjNum = $nextObj++;
            $imageObjNums[$name] = $imgObjNum;
            $objects[$imgObjNum] =
                "<< /Type /XObject /Subtype /Image /Width " . $img['w'] . " /Height " . $img['h']
                . " /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($img['data'])
                . " >>\nstream\n" . $img['data'] . "\nendstream";
        }
        $xobjectDict = '';
        foreach ($imageObjNums as $name => $num) {
            $xobjectDict .= "/$name $num 0 R ";
        }

        foreach ($this->pages as $content) {
            $pageObjNum = $nextObj++;
            $contentObjNum = $nextObj++;
            $kids[] = "$pageObjNum 0 R";

            $resources = "/Font << /F1 3 0 R /F2 4 0 R >>";
            if ($xobjectDict !== '') {
                $resources .= " /XObject << $xobjectDict>>";
            }

            $objects[$pageObjNum] =
                "<< /Type /Page /Parent 2 0 R "
                . "/MediaBox [0 0 " . $this->num($this->pageWidth) . " " . $this->num($this->pageHeight) . "] "
                . "/Resources << $resources >> "
                . "/Contents $contentObjNum 0 R >>";

            $stream = $content;
            $objects[$contentObjNum] =
                "<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "endstream";
        }

        $objects[2] = "<< /Type /Pages /Kids [" . implode(' ', $kids) . "] /Count " . count($kids) . " >>";

        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [0 => 0];
        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($pdf);
            $pdf .= "$num 0 obj\n$body\nendobj\n";
        }

        $xrefStart = strlen($pdf);
        $maxObj = max(array_keys($objects));
        $pdf .= "xref\n0 " . ($maxObj + 1) . "\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i <= $maxObj; $i++) {
            $off = $offsets[$i] ?? 0;
            $pdf .= sprintf("%010d 00000 n \n", $off);
        }
        $pdf .= "trailer\n<< /Size " . ($maxObj + 1) . " /Root 1 0 R >>\nstartxref\n$xrefStart\n%%EOF";

        return $pdf;
    }

    // Sends the right headers and streams the PDF. "inline" by default so
    // it can be shown live in the preview modal's <iframe> (or a browser
    // tab) - pass $attachment = true for the modal's actual "Download"
    // button, which needs a real Save-As instead of another preview.
    public function send(string $filename, bool $attachment = false): void {
        $body = $this->output();
        $disposition = $attachment ? 'attachment' : 'inline';
        header('Content-Type: application/pdf');
        header('Content-Disposition: ' . $disposition . '; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($body));
        header('Cache-Control: private, max-age=0, must-revalidate');
        echo $body;
    }
}
