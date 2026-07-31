<?php
// export-quotation-excel.php - Downloads the quotation as a real .xlsx
// file, built by xlsx-writer.php. Mirrors export-excel.php (same logo
// embedding, same column widths, same styles) but reads from
// quotations/quotation_items and drops the payments/balance rows since
// quotations don't have payments.
include 'db.php';
include 'auth.php';
include 'xlsx-writer.php';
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

// Helpers to build the small cell arrays SimpleXLSX::addRow() expects.
function str_cell($value, $style = SimpleXLSX::STYLE_NORMAL) {
    return ['value' => $value, 'type' => 'string', 'style' => $style];
}
function num_cell($value, $style = SimpleXLSX::STYLE_NORMAL) {
    return ['value' => $value, 'type' => 'number', 'style' => $style];
}

$xlsx = new SimpleXLSX();
$xlsx->setColumnWidths([1 => 34, 2 => 12, 3 => 18, 4 => 16]);

// Logo (if set): anchored at A1, same reserved-blank-rows approach as
// export-excel.php.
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

$xlsx->addRow([str_cell('QUOTATION ' . $q['quote_number'], SimpleXLSX::STYLE_HEADER)]);
$xlsx->addRow([str_cell($settings['company_name'])]);
if ($settings['company_address']) { $xlsx->addRow([str_cell($settings['company_address'])]); }
$contact = trim(($settings['company_phone'] ?? '') . ' - ' . ($settings['company_email'] ?? ''), ' -');
if ($contact) { $xlsx->addRow([str_cell($contact)]); }
if ($settings['tin'] || $settings['vrn']) {
    $xlsx->addRow([str_cell('TIN: ' . $settings['tin'] . '   VRN: ' . $settings['vrn'])]);
}
$xlsx->addEmptyRow();

$xlsx->addRow([str_cell('Prepared For', SimpleXLSX::STYLE_BOLD)]);
$xlsx->addRow([str_cell($q['name'])]);
if ($q['address']) { $xlsx->addRow([str_cell($q['address'])]); }
if ($q['phone']) { $xlsx->addRow([str_cell($q['phone'])]); }
if ($q['email']) { $xlsx->addRow([str_cell($q['email'])]); }
$xlsx->addEmptyRow();

$xlsx->addRow([str_cell('Quote Date', SimpleXLSX::STYLE_BOLD), str_cell($q['quote_date'])]);
$xlsx->addRow([str_cell('Valid Until', SimpleXLSX::STYLE_BOLD), str_cell($q['valid_until'] ?? '-')]);
$xlsx->addRow([str_cell('Status', SimpleXLSX::STYLE_BOLD), str_cell(strtoupper($q['status']))]);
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
if ($q['tax_percent'] > 0) {
    $label = $settings['tax_label'] . ' (' . ($q['tax_percent'] + 0) . '%)';
    $xlsx->addRow([str_cell(''), str_cell(''), str_cell($label, SimpleXLSX::STYLE_BOLD), num_cell($tax)]);
}
if ($q['discount'] > 0) {
    $xlsx->addRow([str_cell(''), str_cell(''), str_cell('Discount', SimpleXLSX::STYLE_BOLD), num_cell(-$q['discount'])]);
}
$xlsx->addRow([str_cell(''), str_cell(''), str_cell('Total', SimpleXLSX::STYLE_BOLD), num_cell($total)]);

if (!empty($q['notes'])) {
    $xlsx->addEmptyRow();
    $xlsx->addRow([str_cell('Notes', SimpleXLSX::STYLE_BOLD)]);
    $xlsx->addRow([str_cell($q['notes'])]);
}

$xlsx->send($q['quote_number'] . '.xlsx');
