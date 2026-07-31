<?php
// quotation-view.php - Print-friendly quotation. Convert to Invoice once
// the client accepts.
include 'db.php';
include 'auth.php';
require_permission('quotations.view');

$id = (int)($_GET['id'] ?? 0);
$stmt = mysqli_prepare($conn, "
    SELECT q.*, c.name, c.email, c.phone, c.address FROM quotations q
    JOIN customers c ON c.id = q.customer_id
    WHERE q.id = ?");
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
$q = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
if (!$q) die('Quotation not found. <a href="quotations.php">Back</a>');

$stmt = mysqli_prepare($conn, "SELECT * FROM quotation_items WHERE quotation_id = ?");
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
$items = mysqli_stmt_get_result($stmt);

[$subtotal, $tax, $total] = quotation_totals($conn, $id, $q['tax_percent'], $q['discount']);
$settings = get_settings($conn);
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($q['quote_number']) ?> - Quotation</title>
    <link rel="stylesheet" href="style.css?v=<?= css_version() ?>">
    <?= theme_style_tag($settings) ?>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="container">
    <div class="topbar no-print">
        <h1><?= e($q['quote_number']) ?></h1>
        <div class="export-menu">
            <?php if (has_permission('quotations.export')): ?>
            <button class="btn" type="button" onclick="document.getElementById('exportMenu').classList.toggle('open')">⬇ Export ▾</button>
            <div id="exportMenu" class="export-dropdown">
                <button type="button" onclick="openExportPreview('pdf')">📄 PDF (.pdf)</button>
                <button type="button" onclick="openExportPreview('word')">📝 Word (.doc)</button>
                <button type="button" onclick="openExportPreview('excel')">📊 Excel (.xlsx)</button>
                <button type="button" onclick="window.print()">🖨 Print (browser)</button>
            </div>
            <?php else: ?>
            <button class="btn" type="button" onclick="window.print()">🖨 Print / Save PDF</button>
            <?php endif; ?>
            <?php if (has_permission('quotations.manage')): ?>
                <?php if ($q['status'] === 'draft'): ?>
                    <a class="btn secondary" href="update-quotation-status.php?id=<?= $id ?>&to=sent&csrf=<?= urlencode(csrf_token()) ?>">Mark Sent</a>
                <?php endif; ?>
                <?php if (in_array($q['status'], ['draft', 'sent'])): ?>
                    <a class="btn success" href="update-quotation-status.php?id=<?= $id ?>&to=accepted&csrf=<?= urlencode(csrf_token()) ?>" onclick="return confirm('Mark this quotation as accepted by the client?')">Mark Accepted</a>
                    <a class="btn danger" href="update-quotation-status.php?id=<?= $id ?>&to=declined&csrf=<?= urlencode(csrf_token()) ?>" onclick="return confirm('Mark this quotation as declined?')">Mark Declined</a>
                <?php endif; ?>
                <?php if ($q['status'] !== 'converted'): ?>
                    <a class="btn" style="background:#7c3aed" href="convert-quotation.php?id=<?= $id ?>&csrf=<?= urlencode(csrf_token()) ?>" onclick="return confirm('Convert this quotation into a real invoice?')">Convert to Invoice</a>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($q['status'] === 'converted' && has_permission('invoices.view')): ?>
                <a class="btn secondary" href="view.php?id=<?= (int)$q['converted_invoice_id'] ?>">View Invoice</a>
            <?php endif; ?>
        </div>
    </div>

    <?php $creator_name = user_name_by_id($conn, $q['created_by'] ?? null); ?>
    <?php if ($creator_name): ?>
    <p class="muted no-print" style="margin-top:-6px;font-size:12.5px">Created by <?= e($creator_name) ?> on <?= e(date('M j, Y', strtotime($q['created_at']))) ?></p>
    <?php endif; ?>

    <div class="card">
        <div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:20px">
            <div style="display:flex;gap:14px;align-items:flex-start">
                <?php if ($settings['logo_path']): ?>
                    <img src="<?= e($settings['logo_path']) ?>" alt="Logo" style="max-height:64px;max-width:180px">
                <?php endif; ?>
                <div>
                    <h2 style="margin:0 0 4px;font-size:22px"><?= e($settings['company_name']) ?></h2>
                    <div class="muted">
                        <?= e($settings['company_address']) ?><br>
                        <?= e($settings['company_phone']) ?> · <?= e($settings['company_email']) ?>
                        <?php if ($settings['tin'] || $settings['vrn']): ?><br>
                        <?php if ($settings['tin']): ?>TIN: <?= e($settings['tin']) ?><?php endif; ?>
                        <?php if ($settings['vrn']): ?> &nbsp; VRN: <?= e($settings['vrn']) ?><?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <div style="text-align:right">
                <div style="font-size:26px;font-weight:bold;letter-spacing:1px">QUOTATION</div>
                <div><?= e($q['quote_number']) ?></div>
                <span class="badge <?= $q['status'] === 'accepted' || $q['status'] === 'converted' ? 'paid' : ($q['status'] === 'declined' ? 'overdue' : 'unpaid') ?>"><?= e(strtoupper($q['status'])) ?></span>
            </div>
        </div>

        <hr style="border:none;border-top:1px solid #e2e8f0;margin:20px 0">

        <div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:20px">
            <div>
                <div class="muted" style="text-transform:uppercase;font-size:12px">Prepared For</div>
                <strong><?= e($q['name']) ?></strong><br>
                <?php if ($q['address']): ?><?= e($q['address']) ?><br><?php endif; ?>
                <?php if ($q['phone']): ?><?= e($q['phone']) ?><br><?php endif; ?>
                <?php if ($q['email']): ?><?= e($q['email']) ?><?php endif; ?>
            </div>
            <div style="text-align:right">
                <div><span class="muted">Quote Date:</span> <?= e($q['quote_date']) ?></div>
                <?php if ($q['valid_until']): ?><div><span class="muted">Valid Until:</span> <?= e($q['valid_until']) ?></div><?php endif; ?>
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
                <?php if ($q['tax_percent'] > 0): ?>
                <tr><td><?= e($settings['tax_label']) ?> (<?= e($q['tax_percent'] + 0) ?>%)</td><td class="text-right"><?= money($tax) ?></td></tr>
                <?php endif; ?>
                <?php if ($q['discount'] > 0): ?>
                <tr><td>Discount</td><td class="text-right">-<?= money($q['discount']) ?></td></tr>
                <?php endif; ?>
                <tr style="font-weight:bold;font-size:17px"><td>Total</td><td class="text-right"><?= money($total) ?></td></tr>
            </table>
        </div>

        <?php if ($q['notes']): ?>
        <div style="margin-top:20px">
            <div class="muted" style="text-transform:uppercase;font-size:12px">Notes</div>
            <?= nl2br(e($q['notes'])) ?>
        </div>
        <?php endif; ?>
    </div>

    <p class="no-print"><a href="quotations.php">&larr; Back to quotations</a></p>
</div>

<?php if (has_permission('quotations.export')): ?>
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

// Same in-page preview modal as view.php's invoice export menu - PDF and
// Word preview their real content, Excel previews the same quotation data
// as a styled HTML table since browsers can't render .xlsx bytes inline.
const EXPORT_TARGETS = {
    pdf:   { title: 'PDF Preview - <?= addslashes($q['quote_number']) ?>', preview: 'export-quotation-pdf.php?id=<?= $id ?>', download: 'export-quotation-pdf.php?id=<?= $id ?>&download=1' },
    word:  { title: 'Word Preview - <?= addslashes($q['quote_number']) ?>', preview: 'export-quotation-word.php?id=<?= $id ?>&preview=1', download: 'export-quotation-word.php?id=<?= $id ?>' },
    excel: { title: 'Excel Preview - <?= addslashes($q['quote_number']) ?>', preview: 'export-quotation-excel-preview.php?id=<?= $id ?>', download: 'export-quotation-excel.php?id=<?= $id ?>' },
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
<?php endif; ?>
</body>
</html>
