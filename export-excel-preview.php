<?php
// export-excel-preview.php - Renders the exact same data that
// export-excel.php turns into an .xlsx as a plain HTML table, for the
// preview modal's <iframe>. Browsers have no built-in way to render .xlsx
// bytes inline the way they render PDF or HTML, so this is a second, HTML
// view over identical numbers/rows - the real download still comes from
// export-excel.php's genuine .xlsx writer, untouched by this file.
include 'db.php';
include 'auth.php';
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
<title><?= e($inv['invoice_number']) ?></title>
<style>
    body { font-family: Calibri, Arial, sans-serif; font-size: 13px; color: #1f2430; margin: 14px; line-height: 1.5; }
    /* table-layout:fixed + the <colgroup> below make the 4 columns hold
       their assigned proportions instead of a browser letting "TSh
       1,500,000,000" (one unbreakable run, no spaces to wrap at) force the
       Amount column wider than its header. Forcing those numbers to WRAP
       when the column got tight was worse - a number has no natural break
       point, so "wrap" meant splitting it mid-digit into a vertical stack
       of single characters. The actual fix: give the table a real minimum
       width and let .sheet-scroll scroll it sideways below that, exactly
       like every other table on the site already does in its .card - a
       column staying readable on one line beats it being squeezed to fit. */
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
    <tr><td colspan="4" class="big">INVOICE <?= e($inv['invoice_number']) ?></td></tr>
    <tr><td colspan="4"><?= e($settings['company_name']) ?></td></tr>
    <?php if ($settings['company_address']): ?><tr><td colspan="4"><?= e($settings['company_address']) ?></td></tr><?php endif; ?>
    <?php $contact = trim(($settings['company_phone'] ?? '') . ' - ' . ($settings['company_email'] ?? ''), ' -'); ?>
    <?php if ($contact): ?><tr><td colspan="4"><?= e($contact) ?></td></tr><?php endif; ?>
    <?php if ($settings['tin'] || $settings['vrn']): ?><tr><td colspan="4">TIN: <?= e($settings['tin']) ?>   VRN: <?= e($settings['vrn']) ?></td></tr><?php endif; ?>
    <tr class="blank"><td colspan="4"></td></tr>

    <tr><td colspan="4" class="bold">Bill To</td></tr>
    <tr><td colspan="4"><?= e($inv['name']) ?></td></tr>
    <?php if ($inv['address']): ?><tr><td colspan="4"><?= e($inv['address']) ?></td></tr><?php endif; ?>
    <?php if ($inv['phone']): ?><tr><td colspan="4"><?= e($inv['phone']) ?></td></tr><?php endif; ?>
    <?php if ($inv['email']): ?><tr><td colspan="4"><?= e($inv['email']) ?></td></tr><?php endif; ?>
    <tr class="blank"><td colspan="4"></td></tr>

    <tr><td class="bold">Invoice Date</td><td colspan="3"><?= e($inv['invoice_date']) ?></td></tr>
    <tr><td class="bold">Due Date</td><td colspan="3"><?= e($inv['due_date'] ?? '-') ?></td></tr>
    <tr><td class="bold">Status</td><td colspan="3"><?= e(strtoupper($inv['status'])) ?></td></tr>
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
    <?php if ($inv['tax_percent'] > 0): ?>
    <tr><td></td><td></td><td class="bold"><?= e($settings['tax_label']) ?> (<?= e($inv['tax_percent'] + 0) ?>%)</td><td class="num"><?= money($tax) ?></td></tr>
    <?php endif; ?>
    <?php if ($inv['retention_amount'] > 0): ?>
    <tr><td></td><td></td><td class="bold">Retention Held</td><td class="num">-<?= money($inv['retention_amount']) ?></td></tr>
    <?php elseif ($inv['discount'] > 0): ?>
    <tr><td></td><td></td><td class="bold">Discount</td><td class="num">-<?= money($inv['discount']) ?></td></tr>
    <?php endif; ?>
    <tr><td></td><td></td><td class="bold">Total</td><td class="num"><?= money($total) ?></td></tr>
    <?php if ($amount_paid > 0): ?>
    <tr><td></td><td></td><td class="bold">Amount Paid</td><td class="num">-<?= money($amount_paid) ?></td></tr>
    <tr><td></td><td></td><td class="bold">Balance Due</td><td class="num"><?= money($balance) ?></td></tr>
    <?php endif; ?>

    <?php if (!empty($inv['notes'])): ?>
    <tr class="blank"><td colspan="4"></td></tr>
    <tr><td colspan="4" class="bold">Notes</td></tr>
    <tr><td colspan="4"><?= nl2br(e($inv['notes'])) ?></td></tr>
    <?php endif; ?>
</table>
</div>
</body>
</html>
