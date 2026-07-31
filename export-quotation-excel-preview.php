<?php
// export-quotation-excel-preview.php - Renders the exact same data that
// export-quotation-excel.php turns into an .xlsx as a plain HTML table,
// for the preview modal's <iframe>. Mirrors export-excel-preview.php's
// fixed-column/scroll-wrapper treatment (never word-break numbers - see
// that file's comment for why) but for quotations, with no payments/
// balance rows.
include 'db.php';
include 'auth.php';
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

$logo_tag = '';
if ($settings['logo_path'] && file_exists(__DIR__ . '/' . $settings['logo_path'])) {
    $data = base64_encode(file_get_contents(__DIR__ . '/' . $settings['logo_path']));
    $mime = mime_content_type(__DIR__ . '/' . $settings['logo_path']);
    $logo_tag = '<img src="data:' . $mime . ';base64,' . $data . '" style="max-height:48px;max-width:160px;display:block;margin-bottom:8px" />';
}

header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title><?= e($q['quote_number']) ?></title>
<style>
    body { font-family: Calibri, Arial, sans-serif; font-size: 13px; color: #1f2430; margin: 14px; line-height: 1.5; }
    .sheet-scroll { overflow-x: auto; }
    table.sheet { border-collapse: collapse; width: 100%; min-width: 640px; table-layout: fixed; }
    table.sheet td { border: 1px solid #d6dbe3; padding: 8px; vertical-align: top; }
    .bold { font-weight: bold; }
    .big { font-weight: bold; font-size: 17px; }
    .tablehead { font-weight: bold; background: #f1f5f9; }
    .num { text-align: right; white-space: nowrap; }
    .blank td { border: none; padding: 3px; }
</style>
</head>
<body>
<?= $logo_tag ?>
<div class="sheet-scroll">
<table class="sheet">
    <colgroup>
        <col style="width:40%">
        <col style="width:10%">
        <col style="width:24%">
        <col style="width:26%">
    </colgroup>
    <tr><td colspan="4" class="big">QUOTATION <?= e($q['quote_number']) ?></td></tr>
    <tr><td colspan="4"><?= e($settings['company_name']) ?></td></tr>
    <?php if ($settings['company_address']): ?><tr><td colspan="4"><?= e($settings['company_address']) ?></td></tr><?php endif; ?>
    <?php $contact = trim(($settings['company_phone'] ?? '') . ' - ' . ($settings['company_email'] ?? ''), ' -'); ?>
    <?php if ($contact): ?><tr><td colspan="4"><?= e($contact) ?></td></tr><?php endif; ?>
    <?php if ($settings['tin'] || $settings['vrn']): ?><tr><td colspan="4">TIN: <?= e($settings['tin']) ?>   VRN: <?= e($settings['vrn']) ?></td></tr><?php endif; ?>
    <tr class="blank"><td colspan="4"></td></tr>

    <tr><td colspan="4" class="bold">Prepared For</td></tr>
    <tr><td colspan="4"><?= e($q['name']) ?></td></tr>
    <?php if ($q['address']): ?><tr><td colspan="4"><?= e($q['address']) ?></td></tr><?php endif; ?>
    <?php if ($q['phone']): ?><tr><td colspan="4"><?= e($q['phone']) ?></td></tr><?php endif; ?>
    <?php if ($q['email']): ?><tr><td colspan="4"><?= e($q['email']) ?></td></tr><?php endif; ?>
    <tr class="blank"><td colspan="4"></td></tr>

    <tr><td class="bold">Quote Date</td><td colspan="3"><?= e($q['quote_date']) ?></td></tr>
    <tr><td class="bold">Valid Until</td><td colspan="3"><?= e($q['valid_until'] ?? '-') ?></td></tr>
    <tr><td class="bold">Status</td><td colspan="3"><?= e(strtoupper($q['status'])) ?></td></tr>
    <tr class="blank"><td colspan="4"></td></tr>

    <tr>
        <td class="tablehead">Description</td>
        <td class="tablehead num">Qty</td>
        <td class="tablehead num">Unit Price</td>
        <td class="tablehead num">Amount</td>
    </tr>
    <?php while ($it = mysqli_fetch_assoc($items)): ?>
    <tr>
        <td><?= e($it['description']) ?></td>
        <td class="num"><?= e($it['quantity'] + 0) ?></td>
        <td class="num"><?= money($it['unit_price']) ?></td>
        <td class="num"><?= money($it['quantity'] * $it['unit_price']) ?></td>
    </tr>
    <?php endwhile; ?>
    <tr class="blank"><td colspan="4"></td></tr>

    <tr><td></td><td></td><td class="bold">Subtotal</td><td class="num"><?= money($subtotal) ?></td></tr>
    <?php if ($q['tax_percent'] > 0): ?>
    <tr><td></td><td></td><td class="bold"><?= e($settings['tax_label']) ?> (<?= e($q['tax_percent'] + 0) ?>%)</td><td class="num"><?= money($tax) ?></td></tr>
    <?php endif; ?>
    <?php if ($q['discount'] > 0): ?>
    <tr><td></td><td></td><td class="bold">Discount</td><td class="num">-<?= money($q['discount']) ?></td></tr>
    <?php endif; ?>
    <tr><td></td><td></td><td class="bold">Total</td><td class="num"><?= money($total) ?></td></tr>

    <?php if (!empty($q['notes'])): ?>
    <tr class="blank"><td colspan="4"></td></tr>
    <tr><td colspan="4" class="bold">Notes</td></tr>
    <tr><td colspan="4"><?= nl2br(e($q['notes'])) ?></td></tr>
    <?php endif; ?>
</table>
</div>
</body>
</html>
