<?php
// export-excel.php - Downloads the invoice as a real .xlsx file, built by
// xlsx-writer.php (a minimal, dependency-free OOXML/ZIP writer). The
// previous version wrote SpreadsheetML XML named ".xls", which modern
// Excel flags as a format/extension mismatch before opening. This is a
// genuine .xlsx, so there's nothing to flag.
include 'db.php';
include 'auth.php';
include 'xlsx-writer.php';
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

// Helpers to build the small cell arrays SimpleXLSX::addRow() expects.
function str_cell($value, $style = SimpleXLSX::STYLE_NORMAL) {
    return ['value' => $value, 'type' => 'string', 'style' => $style];
}
function num_cell($value, $style = SimpleXLSX::STYLE_NORMAL) {
    return ['value' => $value, 'type' => 'number', 'style' => $style];
}

$xlsx = new SimpleXLSX();
$xlsx->setColumnWidths([1 => 34, 2 => 12, 3 => 18, 4 => 16]);

// Logo (if set): anchored at A1 by the writer, so a few blank rows are
// reserved up top first to leave it room instead of getting text drawn
// straight through it - Excel images float above cells rather than living
// inside one, so there's no way to "wrap" text around it precisely.
if ($settings['logo_path'] && file_exists(__DIR__ . '/' . $settings['logo_path'])) {
    $logo = load_logo_as_jpeg(__DIR__ . '/' . $settings['logo_path']);
    if ($logo) {
        $dispH = 48;
        $dispW = min(160, (int)round($dispH * ($logo['w'] / max(1, $logo['h']))));
        $xlsx->setLogo($logo['data'], $dispW, $dispH);
        $xlsx->addEmptyRow();
        $xlsx->addEmptyRow();
        $xlsx->addEmptyRow();
    }
}

$xlsx->addRow([str_cell('INVOICE ' . $inv['invoice_number'], SimpleXLSX::STYLE_HEADER)]);
$xlsx->addRow([str_cell($settings['company_name'])]);
if ($settings['company_address']) { $xlsx->addRow([str_cell($settings['company_address'])]); }
$contact = trim(($settings['company_phone'] ?? '') . ' - ' . ($settings['company_email'] ?? ''), ' -');
if ($contact) { $xlsx->addRow([str_cell($contact)]); }
if ($settings['tin'] || $settings['vrn']) {
    $xlsx->addRow([str_cell('TIN: ' . $settings['tin'] . '   VRN: ' . $settings['vrn'])]);
}
$xlsx->addEmptyRow();

$xlsx->addRow([str_cell('Bill To', SimpleXLSX::STYLE_BOLD)]);
$xlsx->addRow([str_cell($inv['name'])]);
if ($inv['address']) { $xlsx->addRow([str_cell($inv['address'])]); }
if ($inv['phone']) { $xlsx->addRow([str_cell($inv['phone'])]); }
if ($inv['email']) { $xlsx->addRow([str_cell($inv['email'])]); }
$xlsx->addEmptyRow();

$xlsx->addRow([str_cell('Invoice Date', SimpleXLSX::STYLE_BOLD), str_cell($inv['invoice_date'])]);
$xlsx->addRow([str_cell('Due Date', SimpleXLSX::STYLE_BOLD), str_cell($inv['due_date'] ?? '-')]);
$xlsx->addRow([str_cell('Status', SimpleXLSX::STYLE_BOLD), str_cell(strtoupper($inv['status']))]);
$xlsx->addEmptyRow();

$xlsx->addRow([
    str_cell('Description', SimpleXLSX::STYLE_TABLEHEAD),
    str_cell('Qty', SimpleXLSX::STYLE_TABLEHEAD),
    str_cell('Unit Price', SimpleXLSX::STYLE_TABLEHEAD),
    str_cell('Amount', SimpleXLSX::STYLE_TABLEHEAD),
]);
while ($it = mysqli_fetch_assoc($items)) {
    $xlsx->addRow([
        str_cell($it['description']),
        num_cell($it['quantity'] + 0),
        num_cell($it['unit_price'] + 0),
        num_cell($it['quantity'] * $it['unit_price']),
    ]);
}
$xlsx->addEmptyRow();

$xlsx->addRow([str_cell(''), str_cell(''), str_cell('Subtotal', SimpleXLSX::STYLE_BOLD), num_cell($subtotal)]);
if ($inv['tax_percent'] > 0) {
    $label = $settings['tax_label'] . ' (' . ($inv['tax_percent'] + 0) . '%)';
    $xlsx->addRow([str_cell(''), str_cell(''), str_cell($label, SimpleXLSX::STYLE_BOLD), num_cell($tax)]);
}
if ($inv['retention_amount'] > 0) {
    $xlsx->addRow([str_cell(''), str_cell(''), str_cell('Retention Held', SimpleXLSX::STYLE_BOLD), num_cell(-$inv['retention_amount'])]);
} elseif ($inv['discount'] > 0) {
    $xlsx->addRow([str_cell(''), str_cell(''), str_cell('Discount', SimpleXLSX::STYLE_BOLD), num_cell(-$inv['discount'])]);
}
$xlsx->addRow([str_cell(''), str_cell(''), str_cell('Total', SimpleXLSX::STYLE_BOLD), num_cell($total)]);
if ($amount_paid > 0) {
    $xlsx->addRow([str_cell(''), str_cell(''), str_cell('Amount Paid', SimpleXLSX::STYLE_BOLD), num_cell(-$amount_paid)]);
    $xlsx->addRow([str_cell(''), str_cell(''), str_cell('Balance Due', SimpleXLSX::STYLE_BOLD), num_cell($balance)]);
}

if (!empty($inv['notes'])) {
    $xlsx->addEmptyRow();
    $xlsx->addRow([str_cell('Notes', SimpleXLSX::STYLE_BOLD)]);
    $xlsx->addRow([str_cell($inv['notes'])]);
}

$xlsx->send($inv['invoice_number'] . '.xlsx');
