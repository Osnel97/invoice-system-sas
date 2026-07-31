<?php
// export-quotation-word.php - Downloads the quotation as a real .doc file.
// Mirrors export-word.php exactly (same HTML-as-.doc trick, same
// preview=1 Content-Type toggle for the modal iframe) but reads from
// quotations/quotation_items and drops the payments/balance rows since
// quotations don't have payments.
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

// Logo needs to be embedded as a data: URI since Word won't reach a relative path
$logo_tag = '';
if ($settings['logo_path'] && file_exists(__DIR__ . '/' . $settings['logo_path'])) {
    $data = base64_encode(file_get_contents(__DIR__ . '/' . $settings['logo_path']));
    $mime = mime_content_type(__DIR__ . '/' . $settings['logo_path']);
    $logo_tag = '<img src="data:' . $mime . ';base64,' . $data . '" style="max-height:70px;max-width:200px" />';
}

// Preview mode serves this as plain text/html so the browser actually
// renders it in the modal's <iframe> - see export-word.php for the full
// reasoning (application/vnd.ms-word has no inline viewer).
$is_preview = isset($_GET['preview']);
if ($is_preview) {
    header('Content-Type: text/html; charset=utf-8');
} else {
    header('Content-Type: application/vnd.ms-word; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $q['quote_number'] . '.doc"');
}
?>
<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word" xmlns="http://www.w3.org/TR/REC-html40">
<head><meta charset="utf-8"><title><?= e($q['quote_number']) ?></title></head>
<body style="font-family:Calibri,Arial,sans-serif">
    <table width="100%" style="margin-bottom:20px">
        <tr>
            <td><?= $logo_tag ?></td>
            <td align="right">
                <div style="font-size:22px;font-weight:bold">QUOTATION</div>
                <div><?= e($q['quote_number']) ?></div>
                <div><?= e(strtoupper($q['status'])) ?></div>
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
                <strong>Prepared For</strong><br>
                <?= e($q['name']) ?><br>
                <?= e($q['address']) ?><br>
                <?= e($q['phone']) ?><br>
                <?= e($q['email']) ?>
            </td>
            <td valign="top" align="right">
                Quote Date: <?= e($q['quote_date']) ?><br>
                <?php if ($q['valid_until']): ?>Valid Until: <?= e($q['valid_until']) ?><?php endif; ?>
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
        <?php if ($q['tax_percent'] > 0): ?>
        <tr><td><?= e($settings['tax_label']) ?> (<?= e($q['tax_percent'] + 0) ?>%)</td><td align="right"><?= money($tax) ?></td></tr>
        <?php endif; ?>
        <?php if ($q['discount'] > 0): ?>
        <tr><td>Discount</td><td align="right">-<?= money($q['discount']) ?></td></tr>
        <?php endif; ?>
        <tr style="font-weight:bold"><td>Total</td><td align="right"><?= money($total) ?></td></tr>
    </table>

    <?php if ($q['notes']): ?>
    <br style="clear:both"><br>
    <p><strong>Notes</strong><br><?= nl2br(e($q['notes'])) ?></p>
    <?php endif; ?>
</body>
</html>
