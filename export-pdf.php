<?php
// export-pdf.php - Downloads the invoice as a real, native PDF file.
//
// Deliberately NOT the browser's "Print -> Save as PDF" dialog: that route
// stamps the browser's own date/time and page URL onto the document (a
// browser feature, invisible to and uncontrollable by this app), which has
// no place on something handed to a client. This builds actual PDF bytes
// server-side via pdf-writer.php - nothing but the invoice itself ever
// reaches the page.
include 'db.php';
include 'auth.php';
include 'pdf-writer.php';
include 'image-helpers.php';
require_permission('invoices.export');

$id = (int)($_GET['id'] ?? 0);
$stmt = mysqli_prepare($conn, "
    SELECT i.*, c.name, c.email, c.phone, c.address FROM invoices i
    JOIN customers c ON c.id = i.customer_id
    WHERE i.id = ? AND i.deleted = 0");
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
$inv = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
if (!$inv) die('Invoice not found.');

$stmt = mysqli_prepare($conn, "SELECT * FROM invoice_items WHERE invoice_id = ?");
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
$items = mysqli_stmt_get_result($stmt);

[$subtotal, $tax, $total] = invoice_totals($conn, $id, $inv['tax_percent'], $inv['discount']);
$amount_paid = payments_total($conn, $id);
$balance = invoice_balance($conn, $id, $total);
$settings = get_settings($conn);

$pdf = new SimplePDF('A4');
$pdf->addPage();

// ---------- Layout constants ----------
// Columns are laid out as explicit [start, width] blocks with a real gap
// between each one, rather than dividing the page into fractions - TSh
// amounts routinely run to 7-8 digits with thousands separators (e.g.
// "TSh 15,000,000" is ~62pt wide at this font size), and Unit Price /
// Amount both need a wide enough budget that even a large right-aligned
// value can't reach back into the previous column. A slightly larger right
// margin also keeps content clear of the PDF viewer's own scrollbar, which
// otherwise overlaps content sitting flush against the true page edge.
$marginX      = 40;
$rightMarginX = 45;
$pageW        = $pdf->pageWidth();
$rightX       = $pageW - $rightMarginX;        // ~550
$bottomCut    = $pdf->pageHeight() - 70;       // stop drawing rows below this, start a new page

// Description is intentionally NOT sized to typical content - it has to
// stay wide enough for the longest line item anyone ever types, so a short
// one-word description ("Consulting service") always leaves blank space
// before the divider. Qty used to be right-aligned flush against that
// divider, which (combined with that blank space) made the row look
// lopsided - all the numbers bunched hard right with a big gap in front of
// them. Centering Qty in its own column, and giving it a bit more room to
// center within, spreads the row out evenly instead.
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

// ---------- Header: company details (left) + invoice number/status (right) ----------
$y = 50;
$pdf->setFont('B', 16);
$pdf->text($textStartX, $y, $settings['company_name'] ?: 'Company');
$rtext($rightX, $y, 'INVOICE', 16);

$y += 18;
$pdf->setFont('', 9);
if ($settings['company_address']) { $pdf->text($textStartX, $y, $settings['company_address']); }
$rtext($rightX, $y, $inv['invoice_number'], 10);
$y += 13;
$contact = trim(($settings['company_phone'] ?? '') . '   ' . ($settings['company_email'] ?? ''));
if ($contact) { $pdf->text($textStartX, $y, $contact); }
$rtext($rightX, $y, strtoupper($inv['status']), 9);

if ($settings['tin'] || $settings['vrn']) {
    $y += 13;
    $line = trim(($settings['tin'] ? 'TIN: ' . $settings['tin'] : '') . '   ' . ($settings['vrn'] ? 'VRN: ' . $settings['vrn'] : ''));
    $pdf->text($textStartX, $y, $line);
}

$y = max($y + 16, 32 + 40 + 10); // clear the logo's bottom edge too, if it's taller than the text block
$pdf->line($marginX, $y, $rightX, $y, 0.75, [200, 200, 200]);
$y += 22;

// ---------- Bill To (left) + dates (right) ----------
$pdf->setFont('B', 10);
$pdf->text($marginX, $y, 'Bill To');
$rtext($rightX, $y, 'Invoice Date: ' . $inv['invoice_date'], 9);
$y += 14;
$pdf->setFont('', 10);
$pdf->text($marginX, $y, $inv['name']);
if ($inv['due_date']) { $rtext($rightX, $y, 'Due Date: ' . $inv['due_date'], 9); }
$y += 13;
if ($inv['address']) { $pdf->setFont('', 9); $pdf->text($marginX, $y, $inv['address']); }
if ($inv['paid_at']) { $rtext($rightX, $y, 'Paid On: ' . $inv['paid_at'], 9); }
$y += 13;
$contact2 = trim(($inv['phone'] ?? '') . '   ' . ($inv['email'] ?? ''));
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
// items table, so it reads as a real bordered table (matching the Word
// export's <table border="1">) rather than just a shaded header with loose
// rows underneath it.
function draw_table_borders(SimplePDF $pdf, float $marginX, float $rightX, float $d1, float $d2, float $d3, float $top, float $bottom): void {
    $border = [203, 213, 225];
    $pdf->rect($marginX, $top, $rightX - $marginX, $bottom - $top, 'S', $border);
    $pdf->line($d1, $top, $d1, $bottom, 0.5, $border);
    $pdf->line($d2, $top, $d2, $bottom, 0.5, $border);
    $pdf->line($d3, $top, $d3, $bottom, 0.5, $border);
}

// Column divider x-positions, centered in the real gap between each
// column's right-aligned edge and the next column's start (not just the
// midpoint between two right edges - the columns now have actual left
// starts, so this centers the line in the true empty space between them).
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

// ---------- Totals (bottom-right block) ----------
$totalsRows = [];
$totalsRows[] = ['Subtotal', money($subtotal), false];
if ($inv['tax_percent'] > 0) {
    $totalsRows[] = [$settings['tax_label'] . ' (' . ($inv['tax_percent'] + 0) . '%)', money($tax), false];
}
if ($inv['retention_amount'] > 0) {
    $totalsRows[] = ['Retention Held', '-' . money($inv['retention_amount']), false];
} elseif ($inv['discount'] > 0) {
    $totalsRows[] = ['Discount', '-' . money($inv['discount']), false];
}
$totalsRows[] = ['Total', money($total), true];
if ($amount_paid > 0) {
    $totalsRows[] = ['Amount Paid', '-' . money($amount_paid), false];
    $totalsRows[] = ['Balance Due', money($balance), true];
}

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
if (!empty($inv['notes'])) {
    $y += 14;
    if ($y > $bottomCut) { $pdf->addPage(); $y = 50; }
    $pdf->setFont('B', 10);
    $pdf->text($marginX, $y, 'Notes');
    $y += 14;
    $pdf->setFont('', 9);
    foreach ($pdf->wrapText($inv['notes'], $rightX - $marginX, 9) as $line) {
        if ($y > $bottomCut) { $pdf->addPage(); $y = 50; }
        $pdf->text($marginX, $y, $line);
        $y += 12;
    }
}

$pdf->send($inv['invoice_number'] . '.pdf', isset($_GET['download']));
