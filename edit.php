<?php
// edit.php - Edit an existing invoice and its line items
include 'db.php';
include 'auth.php';
require_permission('invoices.edit');

$id = (int)($_GET['id'] ?? 0);
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $customer_id = (int)($_POST['customer_id'] ?? 0);
    $invoice_date = $_POST['invoice_date'] ?? date('Y-m-d');
    $due_date = $_POST['due_date'] ?: null;
    $tax_percent = (float)($_POST['tax_percent'] ?? 0);
    $discount = (float)($_POST['discount'] ?? 0);
    $notes = trim($_POST['notes'] ?? '');

    $descs = $_POST['item_desc'] ?? [];
    $qtys = $_POST['item_qty'] ?? [];
    $prices = $_POST['item_price'] ?? [];

    $items = [];
    foreach ($descs as $i => $d) {
        $d = trim($d);
        if ($d !== '') $items[] = [$d, (float)($qtys[$i] ?? 1), (float)($prices[$i] ?? 0)];
    }
    if (!$customer_id) $errors[] = 'Please choose a customer.';
    if (!$items) $errors[] = 'Add at least one line item.';

    if (!valid_date($invoice_date)) {
        $errors[] = 'Enter a valid invoice date.';
    } elseif ($invoice_date > date('Y-m-d')) {
        $errors[] = 'Invoice date cannot be in the future.';
    } elseif ($invoice_date < EARLIEST_ALLOWED_DATE) {
        $errors[] = 'Invoice date is out of range.';
    }
    if ($due_date !== null) {
        if (!valid_date($due_date)) {
            $errors[] = 'Enter a valid due date.';
        } elseif (valid_date($invoice_date) && $due_date < $invoice_date) {
            $errors[] = 'Due date cannot be before the invoice date.';
        } elseif ($due_date > latest_allowed_date()) {
            $errors[] = 'Due date is too far in the future.';
        }
    }

    if (!$errors) {
        $updated_by = current_user()['id'];
        $stmt = mysqli_prepare($conn, "UPDATE invoices SET customer_id=?, invoice_date=?, due_date=?, tax_percent=?, discount=?, notes=?, updated_by=?, updated_at=NOW() WHERE id=? AND deleted = 0");
        mysqli_stmt_bind_param($stmt, 'issddsii', $customer_id, $invoice_date, $due_date, $tax_percent, $discount, $notes, $updated_by, $id);
        mysqli_stmt_execute($stmt);

        $stmt = mysqli_prepare($conn, "DELETE FROM invoice_items WHERE invoice_id=?");
        mysqli_stmt_bind_param($stmt, 'i', $id);
        mysqli_stmt_execute($stmt);

        $stmt = mysqli_prepare($conn, "INSERT INTO invoice_items (invoice_id, description, quantity, unit_price) VALUES (?,?,?,?)");
        foreach ($items as [$d, $q, $p]) {
            mysqli_stmt_bind_param($stmt, 'isdd', $id, $d, $q, $p);
            mysqli_stmt_execute($stmt);
        }

        log_audit($conn, 'invoice_edited', "Edited invoice id $id");
        header("Location: view.php?id=$id");
        exit;
    }
}

$stmt = mysqli_prepare($conn, "SELECT * FROM invoices WHERE id=? AND deleted = 0");
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
$inv = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
if (!$inv) die('Invoice not found. <a href="invoices.php">Back</a>');

$stmt = mysqli_prepare($conn, "SELECT * FROM invoice_items WHERE invoice_id=?");
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
$existing_items = mysqli_stmt_get_result($stmt);

$customers = mysqli_query($conn, "SELECT id, name FROM customers ORDER BY name");
$settings = get_settings($conn);
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Edit <?= e($inv['invoice_number']) ?> - Invoice System</title>
    <link rel="stylesheet" href="style.css?v=<?= css_version() ?>">
    <?= theme_style_tag($settings) ?>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="container">
    <h1>Edit <?= e($inv['invoice_number']) ?></h1>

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
                        <?php while ($c = mysqli_fetch_assoc($customers)): ?>
                        <option value="<?= (int)$c['id'] ?>" <?= $c['id'] == $inv['customer_id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option>
                        <?php endwhile; ?>
                    </select>
                </div>
                <div>
                    <label>Invoice Date</label>
                    <input type="date" id="invoice_date" name="invoice_date" value="<?= e($inv['invoice_date']) ?>"
                        min="<?= EARLIEST_ALLOWED_DATE ?>" max="<?= date('Y-m-d') ?>" required>
                </div>
                <div>
                    <label>Due Date</label>
                    <input type="date" id="due_date" name="due_date" value="<?= e($inv['due_date']) ?>"
                        min="<?= e($inv['invoice_date']) ?>" max="<?= latest_allowed_date() ?>">
                </div>
            </div>
        </div>

        <div class="card">
            <h2 style="font-size:18px;margin-top:0">Line Items</h2>
            <table class="items-table" id="items">
                <tr><th style="width:50%">Description</th><th>Qty</th><th>Unit Price</th><th></th></tr>
                <?php while ($it = mysqli_fetch_assoc($existing_items)): ?>
                <tr>
                    <td><input type="text" name="item_desc[]" value="<?= e($it['description']) ?>"></td>
                    <td><input type="number" name="item_qty[]" value="<?= e($it['quantity'] + 0) ?>" min="0" step="0.01"></td>
                    <td><input type="number" name="item_price[]" value="<?= e($it['unit_price']) ?>" min="0" step="0.01"></td>
                    <td><button type="button" class="btn small danger" onclick="removeRow(this)">✕</button></td>
                </tr>
                <?php endwhile; ?>
            </table>
            <br>
            <button type="button" class="btn secondary" onclick="addRow()">+ Add Item</button>
        </div>

        <div class="card">
            <div class="row">
                <div>
                    <label><?= e($settings['tax_label']) ?> %</label>
                    <input type="number" name="tax_percent" value="<?= e($inv['tax_percent'] + 0) ?>" min="0" step="0.01">
                </div>
                <div>
                    <label>Discount (flat amount)</label>
                    <input type="number" name="discount" value="<?= e($inv['discount'] + 0) ?>" min="0" step="0.01">
                </div>
            </div>
            <label>Notes</label>
            <textarea name="notes" rows="3"><?= e($inv['notes']) ?></textarea>
        </div>

        <button class="btn" type="submit">Save Changes</button>
        <a class="btn secondary" href="view.php?id=<?= $id ?>">Cancel</a>
    </form>
</div>

<script>
(function () {
    const invoiceDate = document.getElementById('invoice_date');
    const dueDate = document.getElementById('due_date');
    if (!invoiceDate || !dueDate) return;
    invoiceDate.addEventListener('change', function () {
        dueDate.min = invoiceDate.value;
        if (dueDate.value && dueDate.value < invoiceDate.value) dueDate.value = invoiceDate.value;
    });
})();

function addRow() {
    const table = document.getElementById('items');
    const row = table.insertRow(-1);
    row.innerHTML = `
        <td><input type="text" name="item_desc[]" placeholder="Service or product"></td>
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
