<?php
// create-quotation.php - Create a pro-forma quotation. Mirrors create.php,
// but produces a quotation instead of an invoice - nothing is owed until
// it's converted (convert-quotation.php).
include 'db.php';
include 'auth.php';
require_permission('quotations.create');

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $customer_id = (int)($_POST['customer_id'] ?? 0);
    $service_type_id = (int)($_POST['service_type_id'] ?? 0) ?: null;
    $quote_date = $_POST['quote_date'] ?? date('Y-m-d');
    $valid_until = $_POST['valid_until'] ?: null;
    $tax_percent = (float)($_POST['tax_percent'] ?? 0);
    $discount = (float)($_POST['discount'] ?? 0);
    $notes = trim($_POST['notes'] ?? '');

    $descs = $_POST['item_desc'] ?? [];
    $qtys = $_POST['item_qty'] ?? [];
    $prices = $_POST['item_price'] ?? [];

    if (!$customer_id) $errors[] = 'Please choose a customer.';

    if (!valid_date($quote_date)) {
        $errors[] = 'Enter a valid quote date.';
    } elseif ($quote_date > date('Y-m-d')) {
        $errors[] = 'Quote date cannot be in the future.';
    } elseif ($quote_date < EARLIEST_ALLOWED_DATE) {
        $errors[] = 'Quote date is out of range.';
    }
    if ($valid_until !== null) {
        if (!valid_date($valid_until)) {
            $errors[] = 'Enter a valid "valid until" date.';
        } elseif (valid_date($quote_date) && $valid_until < $quote_date) {
            $errors[] = '"Valid until" cannot be before the quote date.';
        } elseif ($valid_until > latest_allowed_date()) {
            $errors[] = '"Valid until" date is too far in the future.';
        }
    }

    $items = [];
    foreach ($descs as $i => $d) {
        $d = trim($d);
        if ($d !== '') $items[] = [$d, (float)($qtys[$i] ?? 1), (float)($prices[$i] ?? 0)];
    }
    if (!$items) $errors[] = 'Add at least one line item.';

    if (!$errors) {
        $num = next_quote_number($conn);
        $uid = current_user()['id'];
        $stmt = mysqli_prepare($conn, "INSERT INTO quotations (quote_number, customer_id, service_type_id, quote_date, valid_until, tax_percent, discount, notes, created_by) VALUES (?,?,?,?,?,?,?,?,?)");
        mysqli_stmt_bind_param($stmt, 'siissddsi', $num, $customer_id, $service_type_id, $quote_date, $valid_until, $tax_percent, $discount, $notes, $uid);
        mysqli_stmt_execute($stmt);
        $quotation_id = mysqli_insert_id($conn);

        $stmt = mysqli_prepare($conn, "INSERT INTO quotation_items (quotation_id, description, quantity, unit_price) VALUES (?,?,?,?)");
        foreach ($items as [$d, $q, $p]) {
            mysqli_stmt_bind_param($stmt, 'isdd', $quotation_id, $d, $q, $p);
            mysqli_stmt_execute($stmt);
        }

        header("Location: quotation-view.php?id=$quotation_id");
        exit;
    }
}

$customers = mysqli_query($conn, "SELECT id, name FROM customers ORDER BY name");
$service_types = mysqli_query($conn, "SELECT id, name FROM service_types WHERE deleted = 0 ORDER BY sort_order, name");
$settings = get_settings($conn);
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>New Quotation - Invoice System</title>
    <link rel="stylesheet" href="style.css?v=<?= css_version() ?>">
    <?= theme_style_tag($settings) ?>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="container">
    <h1>New Quotation</h1>

    <?php foreach ($errors as $err): ?>
        <div class="card" style="border-left:4px solid #dc2626;color:#991b1b"><?= e($err) ?></div>
    <?php endforeach; ?>

    <form method="post">
        <?= csrf_field() ?>
        <div class="card">
            <div class="row">
                <div>
                    <label>Customer</label>
                    <select name="customer_id" required>
                        <option value="">-- choose customer --</option>
                        <?php while ($c = mysqli_fetch_assoc($customers)): ?>
                        <option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option>
                        <?php endwhile; ?>
                    </select>
                </div>
                <div>
                    <label>Service Type (optional)</label>
                    <select name="service_type_id">
                        <option value="">-- none --</option>
                        <?php while ($st = mysqli_fetch_assoc($service_types)): ?>
                        <option value="<?= (int)$st['id'] ?>"><?= e($st['name']) ?></option>
                        <?php endwhile; ?>
                    </select>
                </div>
            </div>
            <div class="row">
                <div>
                    <label>Quote Date</label>
                    <input type="date" id="quote_date" name="quote_date" value="<?= date('Y-m-d') ?>"
                        min="<?= EARLIEST_ALLOWED_DATE ?>" max="<?= date('Y-m-d') ?>" required>
                </div>
                <div>
                    <label>Valid Until</label>
                    <input type="date" id="valid_until" name="valid_until" value="<?= date('Y-m-d', strtotime('+14 days')) ?>"
                        min="<?= date('Y-m-d') ?>" max="<?= latest_allowed_date() ?>">
                </div>
            </div>
        </div>

        <div class="card">
            <h2 style="font-size:18px;margin-top:0">Line Items</h2>
            <table class="items-table" id="items">
                <tr><th style="width:50%">Description</th><th>Qty</th><th>Unit Price</th><th></th></tr>
                <tr>
                    <td><input type="text" name="item_desc[]" placeholder="e.g. Gypsum Ceiling Installation - Living Room"></td>
                    <td><input type="number" name="item_qty[]" value="1" min="0" step="0.01"></td>
                    <td><input type="number" name="item_price[]" value="0" min="0" step="0.01"></td>
                    <td><button type="button" class="btn small danger" onclick="removeRow(this)">✕</button></td>
                </tr>
            </table>
            <br>
            <button type="button" class="btn secondary" onclick="addRow()">+ Add Item</button>
        </div>

        <div class="card">
            <div class="row">
                <div>
                    <label><?= e($settings['tax_label']) ?> %</label>
                    <input type="number" name="tax_percent" value="<?= e($settings['default_tax_percent'] + 0) ?>" min="0" step="0.01">
                </div>
                <div>
                    <label>Discount (flat amount)</label>
                    <input type="number" name="discount" value="0" min="0" step="0.01">
                </div>
            </div>
            <label>Notes</label>
            <textarea name="notes" rows="3" placeholder="Terms, validity, what's included..."></textarea>
        </div>

        <button class="btn" type="submit">Save Quotation</button>
        <a class="btn secondary" href="quotations.php">Cancel</a>
    </form>
</div>

<script>
(function () {
    const quoteDate = document.getElementById('quote_date');
    const validUntil = document.getElementById('valid_until');
    if (!quoteDate || !validUntil) return;
    quoteDate.addEventListener('change', function () {
        validUntil.min = quoteDate.value;
        if (validUntil.value && validUntil.value < quoteDate.value) validUntil.value = quoteDate.value;
    });
})();

function addRow() {
    const table = document.getElementById('items');
    const row = table.insertRow(-1);
    row.innerHTML = `
        <td><input type="text" name="item_desc[]"></td>
        <td><input type="number" name="item_qty[]" value="1" min="0" step="0.01"></td>
        <td><input type="number" name="item_price[]" value="0" min="0" step="0.01"></td>
        <td><button type="button" class="btn small danger" onclick="removeRow(this)">✕</button></td>`;
}
function removeRow(btn) {
    const rows = document.querySelectorAll('#items tr').length;
    if (rows > 2) btn.closest('tr').remove();
}
</script>
</body>
</html>
