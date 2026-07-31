<?php
// export-quotation-pdf.php - Downloads the quotation as a real, native PDF
// file. Mirrors export-pdf.php's layout (same column widths, same table
// borders, same logo handling) so quotations and invoices look consistent
// side by side - the only differences are the "QUOTATION" header label,
// quote_number/quote_date/valid_until fields, the status badge, and no
// payments/balance section (quotations don't have payments).
include 'db.php';
include 'auth.php';
include 'pdf-writer.php';
include 'image-helpers.php';
require_permission('quotations.export');

$id = (int)($_GET['id'] ?? 0);
$stmt = mysqli_prepare($conn, "
    SELECT q.*, c.name, c.email, c.phone, c.address FROM quotations q
    JOIN customers c ON c.id = q.customer_id
    WHERE q.id = ?");
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
$q = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
if (!$q) die('Quotation not found.');

$stmt = mysqli_prepare($conn, "SELECT * FROM quotation_items WHERE quotation_id = ?");
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
$items = mysqli_stmt_get_result($stmt);

[$subtotal, $tax, $total] = quotation_totals($conn, $id, $q['tax_percent'], $q['discount']);
$settings = get_settings($conn);

$pdf = new SimplePDF('A4');
$pdf->addPage();

// ---------- Layout constants (identical to export-pdf.php) ----------
$marginX      = 40;
$rightMarginX = 45;
$pageW        = $pdf->pageWidth();
$rightX       = $pageW - $rightMarginX;        // ~550
$bottomCut    = $pdf->pageHeight() - 70;       // stop drawing rows below this, start a new page

// Description is intentionally NOT sized to typical content - it has to
// stay wide enough for the longest line item anyone ever types, so a short
// one-word description always leaves blank space before the divider. Qty
// used to be right-aligned flush against that divider, which (combined
// with that blank space) made the row look lopsided - all the numbers
// bunched hard right with a big gap in front of them. Centering Qty in its
// own column, and giving it a bit more room to center within, spreads the
// row out evenly instead - mirrors export-pdf.php's identical fix.
$colGap    = 14;
$colDescX  = $marginX + 5;
$colDescW  = 190;                              // Description: 45 -> 235
$qtyColX   = $colDescX + $colDescW + $colGap;  // Qty:         249 -> 304
$qtyColW   = 55;
$colQtyR   = $qtyColX + $qtyColW;
$qtyCenterX = $qtyColX + ($qtyColW / 2);
$priceColX = $colQtyR + $colGap;               // Unit Price:  318 -> 428
$priceColW = 110;
$colPriceR = $priceColX + $priceColW;
$colAmtR   = $rightX;                          // Amount:      442 -> ~550

// Right-align a text string ending at $rightEdge.
$rtext = function (float $rightEdge, float $y, string $str, float $size) use ($pdf) {
    $x = $rightEdge - $pdf->stringWidth($str, $size);
    $pdf->text($x, $y, $str);
};

// Center a text string on $centerX.
$ctext = function (float $centerX, float $y, string $str, float $size) use ($pdf) {
    $x = $centerX - ($pdf->stringWidth($str, $size) / 2);
    $pdf->text($x, $y, $str);
};

// ---------- Logo (if set) ----------
$textStartX = $marginX;
if ($settings['logo_path'] && file_exists(__DIR__ . '/' . $settings['logo_path'])) {
    $logo = load_logo_as_jpeg(__DIR__ . '/' . $settings['logo_path']);
    if ($logo) {
        $logoH = 40;
        $logoW = min(130, $logoH * ($logo['w'] / max(1, $logo['h'])));
        $xobj = $pdf->addImage($logo['data'], $logo['w'], $logo['h']);
        $pdf->drawImage($xobj, $marginX, 32, $logoW, $logoH);
        $textStartX = $marginX + $logoW + 14;
    }
}

// ---------- Header: company details (left) + quotation number/status (right) ----------
$y = 50;
$pdf->setFont('B', 16);
$pdf->text($textStartX, $y, $settings['company_name'] ?: 'Company');
$rtext($rightX, $y, 'QUOTATION', 16);

$y += 18;
$pdf->setFont('', 9);
if ($settings['company_address']) { $pdf->text($textStartX, $y, $settings['company_address']); }
$rtext($rightX, $y, $q['quote_number'], 10);
$y += 13;
$contact = trim(($settings['company_phone'] ?? '') . '   ' . ($settings['company_email'] ?? ''));
if ($contact) { $pdf->text($textStartX, $y, $contact); }
$rtext($rightX, $y, strtoupper($q['status']), 9);

if ($settings['tin'] || $settings['vrn']) {
    $y += 13;
    $line = trim(($settings['tin'] ? 'TIN: ' . $settings['tin'] : '') . '   ' . ($settings['vrn'] ? 'VRN: ' . $settings['vrn'] : ''));
    $pdf->text($textStartX, $y, $line);
}

$y = max($y + 16, 32 + 40 + 10); // clear the logo's bottom edge too, if it's taller than the text block
$pdf->line($marginX, $y, $rightX, $y, 0.75, [200, 200, 200]);
$y += 22;

// ---------- Prepared For (left) + dates (right) ----------
$pdf->setFont('B', 10);
$pdf->text($marginX, $y, 'Prepared For');
$rtext($rightX, $y, 'Quote Date: ' . $q['quote_date'], 9);
$y += 14;
$pdf->setFont('', 10);
$pdf->text($marginX, $y, $q['name']);
if ($q['valid_until']) { $rtext($rightX, $y, 'Valid Until: ' . $q['valid_until'], 9); }
$y += 13;
if ($q['address']) { $pdf->setFont('', 9); $pdf->text($marginX, $y, $q['address']); }
$y += 13;
$contact2 = trim(($q['phone'] ?? '') . '   ' . ($q['email'] ?? ''));
if ($contact2) { $pdf->setFont('', 9); $pdf->text($marginX, $y, $contact2); }

$y += 26;

// ---------- Items table ----------
function draw_table_header(SimplePDF $pdf, float $marginX, float $rightX, float $qtyCenterX, float $colPriceR, float $colAmtR, float $y): void {
    $pdf->rect($marginX, $y, $rightX - $marginX, 20, 'F', [241, 245, 249]);
    $pdf->setFont('B', 9);
    $pdf->text($marginX + 5, $y + 14, 'Description');
    $labelC = function ($centerX, $label) use ($pdf, $y) {
        $x = $centerX - ($pdf->stringWidth($label, 9) / 2);
        $pdf->text($x, $y + 14, $label);
    };
    $labelR = function ($rightEdge, $label) use ($pdf, $y) {
        $x = $rightEdge - $pdf->stringWidth($label, 9);
        $pdf->text($x, $y + 14, $label);
    };
    $labelC($qtyCenterX, 'Qty');
    $labelR($colPriceR, 'Unit Price');
    $labelR($colAmtR, 'Amount');
}

// Draws the outer box + column divider lines for one page's worth of the
// items table, matching export-pdf.php's bordered-table treatment.
function draw_table_borders(SimplePDF $pdf, float $marginX, float $rightX, float $d1, float $d2, float $d3, float $top, float $bottom): void {
    $border = [203, 213, 225];
    $pdf->rect($marginX, $top, $rightX - $marginX, $bottom - $top, 'S', $border);
    $pdf->line($d1, $top, $d1, $bottom, 0.5, $border);
    $pdf->line($d2, $top, $d2, $bottom, 0.5, $border);
    $pdf->line($d3, $top, $d3, $bottom, 0.5, $border);
}

$divDescQty  = $colDescX + $colDescW + ($colGap / 2);
$divQtyPrice = $colQtyR + ($colGap / 2);
$divPriceAmt = $colPriceR + ($colGap / 2);

$tableTop = $y;
draw_table_header($pdf, $marginX, $rightX, $qtyCenterX, $colPriceR, $colAmtR, $y);
$y += 24;

while ($it = mysqli_fetch_assoc($items)) {
    $descLines = $pdf->wrapText((string)$it['description'], $colDescW, 9);
    $rowH = max(16, count($descLines) * 12 + 4);

    if ($y + $rowH > $bottomCut) {
        draw_table_borders($pdf, $marginX, $rightX, $divDescQty, $divQtyPrice, $divPriceAmt, $tableTop, $y);
        $pdf->addPage();
        $y = 50;
        $tableTop = $y;
        draw_table_header($pdf, $marginX, $rightX, $qtyCenterX, $colPriceR, $colAmtR, $y);
        $y += 24;
    }

    $pdf->setFont('', 9);
    $lineY = $y;
    foreach ($descLines as $line) {
        $pdf->text($colDescX, $lineY, $line);
        $lineY += 12;
    }
    $ctext($qtyCenterX, $y, (string)($it['quantity'] + 0), 9);
    $rtext($colPriceR, $y, money($it['unit_price']), 9);
    $rtext($colAmtR, $y, money($it['quantity'] * $it['unit_price']), 9);

    $y += $rowH;
    $pdf->line($marginX, $y - 4, $rightX, $y - 4, 0.5, [230, 230, 230]);
}

draw_table_borders($pdf, $marginX, $rightX, $divDescQty, $divQtyPrice, $divPriceAmt, $tableTop, $y - 4);

$y += 14;

// ---------- Totals (bottom-right block) - no payments/balance for quotations ----------
$totalsRows = [];
$totalsRows[] = ['Subtotal', money($subtotal), false];
if ($q['tax_percent'] > 0) {
    $totalsRows[] = [$settings['tax_label'] . ' (' . ($q['tax_percent'] + 0) . '%)', money($tax), false];
}
if ($q['discount'] > 0) {
    $totalsRows[] = ['Discount', '-' . money($q['discount']), false];
}
$totalsRows[] = ['Total', money($total), true];

$totalsHeight = count($totalsRows) * 16 + 10;
if ($y + $totalsHeight > $bottomCut) {
    $pdf->addPage();
    $y = 50;
}

foreach ($totalsRows as [$label, $value, $bold]) {
    $pdf->setFont($bold ? 'B' : '', 10);
    $rtext($colPriceR, $y, $label, 10);
    $rtext($colAmtR, $y, $value, 10);
    $y += 16;
}

// ---------- Notes ----------
if (!empty($q['notes'])) {
    $y += 14;
    if ($y > $bottomCut) { $pdf->addPage(); $y = 50; }
    $pdf->setFont('B', 10);
    $pdf->text($marginX, $y, 'Notes');
    $y += 14;
    $pdf->setFont('', 9);
    foreach ($pdf->wrapText($q['notes'], $rightX - $marginX, 9) as $line) {
        if ($y > $bottomCut) { $pdf->addPage(); $y = 50; }
        $pdf->text($marginX, $y, $line);
        $y += 12;
    }
}

$pdf->send($q['quote_number'] . '.pdf', isset($_GET['download']));
