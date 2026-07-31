<?php
// view.php - Print-friendly invoice view.
// The Print button uses the browser's print dialog, where the user
// can also choose "Save as PDF" to download a PDF copy.
include 'db.php';
include 'auth.php';
require_permission('invoices.view');

$id = (int)($_GET['id'] ?? 0);
$stmt = mysqli_prepare($conn, "
    SELECT i.*, c.name, c.email, c.phone, c.address FROM invoices i
    JOIN customers c ON c.id = i.customer_id
    WHERE i.id = ? AND i.deleted = 0");
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
$inv = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
if (!$inv) die('Invoice not found. <a href="invoices.php">Back</a>');

$stmt = mysqli_prepare($conn, "SELECT * FROM invoice_items WHERE invoice_id = ?");
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
$items = mysqli_stmt_get_result($stmt);

[$subtotal, $tax, $total] = invoice_totals($conn, $id, $inv['tax_percent'], $inv['discount']);

// Payments made so far, and what's still owed
$stmt = mysqli_prepare($conn, "SELECT p.*, u.name AS recorded_by_name FROM payments p LEFT JOIN users u ON u.id = p.recorded_by WHERE p.invoice_id = ? AND p.deleted = 0 ORDER BY p.paid_on, p.id");
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
$payments = mysqli_stmt_get_result($stmt);
$amount_paid = payments_total($conn, $id);
$balance = invoice_balance($conn, $id, $total);

$payment_error = $_SESSION['payment_error'] ?? '';
unset($_SESSION['payment_error']);

// Company branding comes from Settings (admin-editable) instead of hardcoded values
$settings = get_settings($conn);
$business_name = $settings['company_name'];
$business_address = $settings['company_address'];
$business_phone = $settings['company_phone'];
$business_email = $settings['company_email'];
$logo = $settings['logo_path'];

// If this invoice is a construction milestone payment, show that context
$sale_context = null;
if ($inv['project_id']) {
    $stmt = mysqli_prepare($conn, "
        SELECT p.title AS project_name, m.title AS milestone_title, m.percent AS milestone_percent
        FROM projects p
        LEFT JOIN milestones m ON m.id = ?
        WHERE p.id = ?");
    mysqli_stmt_bind_param($stmt, 'ii', $inv['milestone_id'], $inv['project_id']);
    mysqli_stmt_execute($stmt);
    $sale_context = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
}
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($inv['invoice_number']) ?> - Invoice</title>
    <link rel="stylesheet" href="style.css?v=<?= css_version() ?>">
    <?= theme_style_tag($settings) ?>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="container">
    <div class="topbar no-print">
        <h1><?= e($inv['invoice_number']) ?></h1>
        <div class="export-menu">
            <?php if (has_permission('invoices.export')): ?>
            <button class="btn" type="button" onclick="document.getElementById('exportMenu').classList.toggle('open')">⬇ Export ▾</button>
            <div id="exportMenu" class="export-dropdown">
                <button type="button" onclick="openExportPreview('pdf')">📄 PDF (.pdf)</button>
                <button type="button" onclick="openExportPreview('word')">📝 Word (.doc)</button>
                <button type="button" onclick="openExportPreview('excel')">📊 Excel (.xlsx)</button>
                <button type="button" onclick="window.print()">🖨 Print (browser)</button>
            </div>
            <?php endif; ?>
            <?php if (has_permission('invoices.edit')): ?><a class="btn secondary" href="edit.php?id=<?= $id ?>">Edit</a><?php endif; ?>
            <?php if ($balance > 0 && has_permission('payments.record')): ?>
                <a class="btn success" href="mark.php?id=<?= $id ?>&to=paid&csrf=<?= urlencode(csrf_token()) ?>" onclick="return confirm('Settle the full remaining balance of <?= money($balance) ?> now?')">Settle Full Balance</a>
            <?php elseif ($balance <= 0 && has_permission('payments.delete')): ?>
                <a class="btn secondary" href="mark.php?id=<?= $id ?>&to=unpaid&csrf=<?= urlencode(csrf_token()) ?>" onclick="return confirm('This clears ALL recorded payments for this invoice and resets it to unpaid. Continue?')">Undo (clear payments)</a>
            <?php endif; ?>
        </div>
    </div>

    <?php
    // Internal staff attribution - who created/last edited this invoice.
    // Deliberately no-print: a client viewing/printing this has no reason
    // to see which of your staff members touched the record.
    $creator_name = user_name_by_id($conn, $inv['created_by'] ?? null);
    $editor_name = user_name_by_id($conn, $inv['updated_by'] ?? null);
    ?>
    <?php if ($creator_name || $editor_name): ?>
    <p class="muted no-print" style="margin-top:-6px;font-size:12.5px">
        <?php if ($creator_name): ?>Created by <?= e($creator_name) ?> on <?= e(date('M j, Y', strtotime($inv['created_at']))) ?><?php endif; ?>
        <?php if ($editor_name): ?><?= $creator_name ? ' &middot; ' : '' ?>Last edited by <?= e($editor_name) ?> on <?= e(date('M j, Y g:i A', strtotime($inv['updated_at']))) ?><?php endif; ?>
    </p>
    <?php endif; ?>

    <div class="card">
        <div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:20px">
            <div style="display:flex;gap:14px;align-items:flex-start">
                <?php if ($logo): ?>
                    <img src="<?= e($logo) ?>" alt="Logo" style="max-height:64px;max-width:180px">
                <?php endif; ?>
                <div>
                    <h2 style="margin:0 0 4px;font-size:22px"><?= e($business_name) ?></h2>
                    <div class="muted">
                        <?= e($business_address) ?><br>
                        <?= e($business_phone) ?> · <?= e($business_email) ?>
                        <?php if ($settings['tin'] || $settings['vrn']): ?><br>
                        <?php if ($settings['tin']): ?>TIN: <?= e($settings['tin']) ?><?php endif; ?>
                        <?php if ($settings['vrn']): ?> &nbsp; VRN: <?= e($settings['vrn']) ?><?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <div style="text-align:right">
                <div style="font-size:26px;font-weight:bold;letter-spacing:1px">INVOICE</div>
                <div><?= e($inv['invoice_number']) ?></div>
                <span class="badge <?= e($inv['status']) ?>"><?= e(strtoupper($inv['status'])) ?></span>
            </div>
        </div>

        <?php if ($sale_context): ?>
        <div style="background:#eff6ff;border-radius:6px;padding:10px 14px;margin-top:16px;font-size:14px">
            🏗 <strong><?= e($sale_context['project_name']) ?></strong>
            <?php if ($sale_context['milestone_title']): ?> — Stage: <?= e($sale_context['milestone_title']) ?> (<?= e($sale_context['milestone_percent'] + 0) ?>% of contract)<?php endif; ?>
            <a href="project.php?id=<?= (int)$inv['project_id'] ?>" class="no-print" style="margin-left:8px">View Contract</a>
        </div>
        <?php endif; ?>

        <hr style="border:none;border-top:1px solid #e2e8f0;margin:20px 0">

        <div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:20px">
            <div>
                <div class="muted" style="text-transform:uppercase;font-size:12px">Bill To</div>
                <strong><?= e($inv['name']) ?></strong><br>
                <?php if ($inv['address']): ?><?= e($inv['address']) ?><br><?php endif; ?>
                <?php if ($inv['phone']): ?><?= e($inv['phone']) ?><br><?php endif; ?>
                <?php if ($inv['email']): ?><?= e($inv['email']) ?><?php endif; ?>
            </div>
            <div style="text-align:right">
                <div><span class="muted">Invoice Date:</span> <?= e($inv['invoice_date']) ?></div>
                <?php if ($inv['due_date']): ?><div><span class="muted">Due Date:</span> <?= e($inv['due_date']) ?></div><?php endif; ?>
                <?php if ($inv['paid_at']): ?><div><span class="muted">Paid On:</span> <?= e($inv['paid_at']) ?></div><?php endif; ?>
            </div>
        </div>

        <br>

        <table>
            <tr><th>Description</th><th class="text-right">Qty</th><th class="text-right">Unit Price</th><th class="text-right">Amount</th></tr>
            <?php while ($it = mysqli_fetch_assoc($items)): ?>
            <tr>
                <td><?= e($it['description']) ?></td>
                <td class="text-right"><?= e($it['quantity'] + 0) ?></td>
                <td class="text-right"><?= money($it['unit_price']) ?></td>
                <td class="text-right"><?= money($it['quantity'] * $it['unit_price']) ?></td>
            </tr>
            <?php endwhile; ?>
        </table>

        <div style="display:flex;justify-content:flex-end;margin-top:16px">
            <table style="width:280px">
                <tr><td>Subtotal</td><td class="text-right"><?= money($subtotal) ?></td></tr>
                <?php if ($inv['tax_percent'] > 0): ?>
                <tr><td><?= e($settings['tax_label']) ?> (<?= e($inv['tax_percent'] + 0) ?>%)</td><td class="text-right"><?= money($tax) ?></td></tr>
                <?php endif; ?>
                <?php if ($inv['retention_amount'] > 0): ?>
                <tr style="color:#1e40af"><td>Retention Held</td><td class="text-right">-<?= money($inv['retention_amount']) ?></td></tr>
                <?php elseif ($inv['discount'] > 0): ?>
                <tr><td>Discount</td><td class="text-right">-<?= money($inv['discount']) ?></td></tr>
                <?php endif; ?>
                <tr style="font-weight:bold;font-size:17px"><td>Total</td><td class="text-right"><?= money($total) ?></td></tr>
                <?php if ($amount_paid > 0): ?>
                <tr style="color:#166534"><td>Amount Paid</td><td class="text-right">-<?= money($amount_paid) ?></td></tr>
                <tr style="font-weight:bold;font-size:17px;<?= $balance > 0 ? 'color:#991b1b' : 'color:#166534' ?>"><td>Balance Due</td><td class="text-right"><?= money($balance) ?></td></tr>
                <?php endif; ?>
            </table>
        </div>

        <?php if ($inv['notes']): ?>
        <div style="margin-top:20px">
            <div class="muted" style="text-transform:uppercase;font-size:12px">Notes</div>
            <?= nl2br(e($inv['notes'])) ?>
        </div>
        <?php endif; ?>
    </div>

    <div class="card no-print">
        <h2 style="font-size:18px;margin-top:0">Payments</h2>

        <?php if ($payment_error): ?>
            <div style="border-left:4px solid #dc2626;color:#991b1b;padding:8px 12px;margin-bottom:14px"><?= e($payment_error) ?></div>
        <?php endif; ?>

        <table>
            <tr><th>Date</th><th>Amount</th><th>Method</th><th>Note</th><th>Recorded By</th><th></th></tr>
            <?php $any_payment = false; while ($p = mysqli_fetch_assoc($payments)): $any_payment = true; ?>
            <tr>
                <td><?= e($p['paid_on']) ?></td>
                <td><?= money($p['amount']) ?></td>
                <td><?= e($p['method'] ?: '-') ?></td>
                <td><?= e($p['note'] ?: '-') ?></td>
                <td><?= e($p['recorded_by_name'] ?: '-') ?></td>
                <td>
                    <?php if (has_permission('payments.delete')): ?>
                    <a class="btn small danger" href="delete-payment.php?id=<?= (int)$p['id'] ?>&csrf=<?= urlencode(csrf_token()) ?>" onclick="return confirm('Remove this payment record? This will recalculate the invoice balance.')">Remove</a>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endwhile; if (!$any_payment): ?>
            <tr><td colspan="6" class="muted">No payments recorded yet.</td></tr>
            <?php endif; ?>
        </table>

        <?php if ($balance > 0 && has_permission('payments.record')): ?>
        <hr style="border:none;border-top:1px solid #e2e8f0;margin:20px 0">
        <h3 style="font-size:15px">Record a Payment <span class="muted">(balance due: <?= money($balance) ?>)</span></h3>
        <form method="post" action="add-payment.php">
            <?= csrf_field() ?>
            <input type="hidden" name="invoice_id" value="<?= $id ?>">
            <div class="row">
                <div>
                    <label>Amount</label>
                    <input type="number" name="amount" value="<?= e($balance) ?>" min="0.01" max="<?= e($balance) ?>" step="0.01" required>
                </div>
                <div>
                    <label>Date</label>
                    <input type="date" name="paid_on" value="<?= date('Y-m-d') ?>"
                        min="<?= e($inv['invoice_date']) ?>" max="<?= date('Y-m-d') ?>" required>
                </div>
                <div>
                    <label>Method</label>
                    <select name="method">
                        <option value="Cash">Cash</option>
                        <option value="Bank Transfer">Bank Transfer</option>
                        <option value="Card">Card</option>
                        <option value="Mobile Money">Mobile Money</option>
                        <option value="Other">Other</option>
                    </select>
                </div>
            </div>
            <label>Note (optional)</label>
            <input type="text" name="note" placeholder="e.g. First installment">
            <br><br>
            <button class="btn success" type="submit">Record Payment</button>
        </form>
        <?php else: ?>
        <p class="muted" style="margin-top:14px">This invoice is fully paid.</p>
        <?php endif; ?>
    </div>

    <p class="no-print"><a href="invoices.php">&larr; Back to invoices</a></p>
</div>

<div id="previewOverlay" class="preview-overlay no-print">
    <div class="preview-modal">
        <div class="preview-modal-head">
            <span id="previewModalTitle">Preview</span>
            <button type="button" class="preview-modal-x" onclick="closeExportPreview()">&times;</button>
        </div>
        <div class="preview-modal-body">
            <iframe id="previewModalFrame" title="Document preview"></iframe>
        </div>
        <div class="preview-modal-foot">
            <a id="previewModalDownload" class="btn" href="#">⬇ Download</a>
            <button type="button" class="btn secondary" onclick="closeExportPreview()">Close</button>
        </div>
    </div>
</div>

<script>
// Close the export dropdown when clicking outside it
document.addEventListener('click', function(e) {
    const menu = document.getElementById('exportMenu');
    if (!menu) return;
    if (!e.target.closest('.export-menu')) menu.classList.remove('open');
});

// Shows PDF/Word/Excel in an in-page modal instead of opening a new tab or
// downloading straight away. PDF and Word preview their real content
// (PDF via the browser's native inline viewer, Word because it's just
// HTML under the hood); Excel previews the same invoice data as a styled
// HTML table, since browsers can't render .xlsx bytes directly - the
// Download button in the footer always fetches the genuine file.
const EXPORT_TARGETS = {
    pdf:   { title: 'PDF Preview - <?= addslashes($inv['invoice_number']) ?>', preview: 'export-pdf.php?id=<?= $id ?>', download: 'export-pdf.php?id=<?= $id ?>&download=1' },
    word:  { title: 'Word Preview - <?= addslashes($inv['invoice_number']) ?>', preview: 'export-word.php?id=<?= $id ?>&preview=1', download: 'export-word.php?id=<?= $id ?>' },
    excel: { title: 'Excel Preview - <?= addslashes($inv['invoice_number']) ?>', preview: 'export-excel-preview.php?id=<?= $id ?>', download: 'export-excel.php?id=<?= $id ?>' },
};

function openExportPreview(format) {
    const cfg = EXPORT_TARGETS[format];
    if (!cfg) return;
    document.getElementById('exportMenu').classList.remove('open');
    document.getElementById('previewModalTitle').textContent = cfg.title;
    document.getElementById('previewModalFrame').src = cfg.preview;
    document.getElementById('previewModalDownload').href = cfg.download;
    document.getElementById('previewOverlay').classList.add('open');
    document.body.style.overflow = 'hidden';
}

function closeExportPreview() {
    document.getElementById('previewOverlay').classList.remove('open');
    document.getElementById('previewModalFrame').src = '';
    document.body.style.overflow = '';
}

document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') closeExportPreview();
});
</script>
</body>
</html>
