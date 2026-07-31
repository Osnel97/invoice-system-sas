<?php
// export-word.php - Downloads the invoice as a real .doc file.
// Word opens HTML documents fine when served with a .doc name and the
// right MIME type - no external library needed.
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

// Logo needs to be embedded as a data: URI since Word won't reach a relative path
$logo_tag = '';
if ($settings['logo_path'] && file_exists(__DIR__ . '/' . $settings['logo_path'])) {
    $data = base64_encode(file_get_contents(__DIR__ . '/' . $settings['logo_path']));
    $mime = mime_content_type(__DIR__ . '/' . $settings['logo_path']);
    $logo_tag = '<img src="data:' . $mime . ';base64,' . $data . '" style="max-height:70px;max-width:200px" />';
}

// Preview mode serves this as plain text/html so the browser actually
// renders it in the modal's <iframe> - "application/vnd.ms-word" has no
// inline viewer (there's nothing that knows how to display that MIME type
// the way there is for a PDF), so the iframe was just rendering blank.
// The real download keeps the Word-specific type/disposition so Windows
// hands it to Word instead of a browser.
$is_preview = isset($_GET['preview']);
if ($is_preview) {
    header('Content-Type: text/html; charset=utf-8');
} else {
    header('Content-Type: application/vnd.ms-word; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $inv['invoice_number'] . '.doc"');
}
?>
<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word" xmlns="http://www.w3.org/TR/REC-html40">
<head><meta charset="utf-8"><title><?= e($inv['invoice_number']) ?></title></head>
<body style="font-family:Calibri,Arial,sans-serif">
    <table width="100%" style="margin-bottom:20px">
        <tr>
            <td><?= $logo_tag ?></td>
            <td align="right">
                <div style="font-size:22px;font-weight:bold">INVOICE</div>
                <div><?= e($inv['invoice_number']) ?></div>
                <div><?= e(strtoupper($inv['status'])) ?></div>
            </td>
        </tr>
    </table>

    <h2 style="margin:0 0 4px"><?= e($settings['company_name']) ?></h2>
    <p style="color:#555;margin-top:0">
        <?= e($settings['company_address']) ?><br>
        <?= e($settings['company_phone']) ?> · <?= e($settings['company_email']) ?>
        <?php if ($settings['tin'] || $settings['vrn']): ?><br>
        <?php if ($settings['tin']): ?>TIN: <?= e($settings['tin']) ?><?php endif; ?>
        <?php if ($settings['vrn']): ?> &nbsp; VRN: <?= e($settings['vrn']) ?><?php endif; ?>
        <?php endif; ?>
    </p>
    <hr>

    <table width="100%">
        <tr>
            <td valign="top">
                <strong>Bill To</strong><br>
                <?= e($inv['name']) ?><br>
                <?= e($inv['address']) ?><br>
                <?= e($inv['phone']) ?><br>
                <?= e($inv['email']) ?>
            </td>
            <td valign="top" align="right">
                Invoice Date: <?= e($inv['invoice_date']) ?><br>
                <?php if ($inv['due_date']): ?>Due Date: <?= e($inv['due_date']) ?><br><?php endif; ?>
                <?php if ($inv['paid_at']): ?>Paid On: <?= e($inv['paid_at']) ?><?php endif; ?>
            </td>
        </tr>
    </table>

    <br>
    <table width="100%" border="1" cellpadding="8" cellspacing="0" style="border-collapse:collapse;border-color:#ddd">
        <tr style="background:#f1f5f9">
            <th align="left">Description</th><th align="right">Qty</th><th align="right">Unit Price</th><th align="right">Amount</th>
        </tr>
        <?php while ($it = mysqli_fetch_assoc($items)): ?>
        <tr>
            <td><?= e($it['description']) ?></td>
            <td align="right"><?= e($it['quantity'] + 0) ?></td>
            <td align="right"><?= money($it['unit_price']) ?></td>
            <td align="right"><?= money($it['quantity'] * $it['unit_price']) ?></td>
        </tr>
        <?php endwhile; ?>
    </table>

    <table width="280" align="right" style="margin-top:16px">
        <tr><td>Subtotal</td><td align="right"><?= money($subtotal) ?></td></tr>
        <?php if ($inv['tax_percent'] > 0): ?>
        <tr><td><?= e($settings['tax_label']) ?> (<?= e($inv['tax_percent'] + 0) ?>%)</td><td align="right"><?= money($tax) ?></td></tr>
        <?php endif; ?>
        <?php if ($inv['retention_amount'] > 0): ?>
        <tr><td>Retention Held</td><td align="right">-<?= money($inv['retention_amount']) ?></td></tr>
        <?php elseif ($inv['discount'] > 0): ?>
        <tr><td>Discount</td><td align="right">-<?= money($inv['discount']) ?></td></tr>
        <?php endif; ?>
        <tr style="font-weight:bold"><td>Total</td><td align="right"><?= money($total) ?></td></tr>
        <?php if ($amount_paid > 0): ?>
        <tr><td>Amount Paid</td><td align="right">-<?= money($amount_paid) ?></td></tr>
        <tr style="font-weight:bold"><td>Balance Due</td><td align="right"><?= money($balance) ?></td></tr>
        <?php endif; ?>
    </table>

    <?php if ($inv['notes']): ?>
    <br style="clear:both"><br>
    <p><strong>Notes</strong><br><?= nl2br(e($inv['notes'])) ?></p>
    <?php endif; ?>
</body>
</html>
