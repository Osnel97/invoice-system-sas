<?php
// customer.php - One customer's details and full invoice history. Also
// handles editing the customer's own contact details (name/email/phone/
// address) - customers.php's list page only ever handled creating new
// ones, so there was previously no way to fix a typo or update a phone
// number without going straight to the database.
include 'db.php';
include 'auth.php';
require_permission('customers.view');

$id = (int)($_GET['id'] ?? 0);
$errors = [];
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_permission('customers.manage');
    verify_csrf();
    $name = trim($_POST['name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $address = trim($_POST['address'] ?? '');

    if ($name === '') $errors[] = 'Name is required.';

    if (!$errors) {
        $updated_by = current_user()['id'];
        $stmt = mysqli_prepare($conn, "UPDATE customers SET name=?, email=?, phone=?, address=?, updated_by=?, updated_at=NOW() WHERE id=?");
        mysqli_stmt_bind_param($stmt, 'ssssii', $name, $email, $phone, $address, $updated_by, $id);
        mysqli_stmt_execute($stmt);
        log_audit($conn, 'customer_edited', "Edited customer id $id");
        $success = 'Customer details updated.';
    }
}

$stmt = mysqli_prepare($conn, "SELECT * FROM customers WHERE id=?");
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
$cust = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
if (!$cust) die('Customer not found. <a href="customers.php">Back</a>');

$stmt = mysqli_prepare($conn, "SELECT * FROM invoices WHERE customer_id=? AND deleted = 0 ORDER BY id DESC");
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
$history = mysqli_stmt_get_result($stmt);

$total_billed = 0; $total_owed = 0;
$rows = [];
while ($inv = mysqli_fetch_assoc($history)) {
    [, , $t] = invoice_totals($conn, $inv['id'], $inv['tax_percent'], $inv['discount']);
    $bal = invoice_balance($conn, $inv['id'], $t);
    $inv['total'] = $t;
    $inv['balance'] = $bal;
    $total_billed += $t;
    $total_owed += $bal;
    $rows[] = $inv;
}
?>
<?php if (!isset($settings)) $settings = get_settings($conn); ?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($cust['name']) ?> - Invoice System</title>
    <link rel="stylesheet" href="style.css?v=<?= css_version() ?>">
    <?= theme_style_tag($settings) ?>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="container">
    <div class="topbar">
        <h1><?= e($cust['name']) ?></h1>
        <div style="display:flex;gap:8px">
            <?php if (has_permission('customers.manage')): ?><button class="btn secondary" type="button" onclick="document.getElementById('editCustomer').classList.toggle('open')">✎ Edit Details</button><?php endif; ?>
            <?php if (has_permission('invoices.create')): ?><a class="btn" href="create.php">+ New Invoice</a><?php endif; ?>
        </div>
    </div>

    <?php foreach ($errors as $err): ?>
        <div class="card" style="border-left:4px solid #dc2626;color:#991b1b"><?= e($err) ?></div>
    <?php endforeach; ?>
    <?php if ($success): ?>
        <div class="card" style="border-left:4px solid #16a34a;color:#166534"><?= e($success) ?></div>
    <?php endif; ?>

    <div class="stats">
        <div class="stat"><div class="label">Total Billed</div><div class="value"><?= money($total_billed) ?></div></div>
        <div class="stat"><div class="label">Outstanding</div><div class="value" style="color:#dc2626"><?= money($total_owed) ?></div></div>
        <div class="stat"><div class="label">Invoices</div><div class="value"><?= count($rows) ?></div></div>
    </div>

    <?php if (has_permission('customers.manage')): ?>
    <div class="card toggle-panel<?= $errors ? ' open' : '' ?>" id="editCustomer">
        <h2 style="font-size:18px;margin-top:0">Edit Customer Details</h2>
        <form method="post">
            <?= csrf_field() ?>
            <div class="row">
                <div><label>Name *</label><input type="text" name="name" value="<?= e($cust['name']) ?>" required></div>
                <div><label>Email</label><input type="email" name="email" value="<?= e($cust['email']) ?>"></div>
            </div>
            <div class="row">
                <div><label>Phone</label><input type="text" name="phone" value="<?= e($cust['phone']) ?>"></div>
                <div><label>Address</label><input type="text" name="address" value="<?= e($cust['address']) ?>"></div>
            </div>
            <br>
            <button class="btn" type="submit">Save Changes</button>
            <button class="btn secondary" type="button" onclick="document.getElementById('editCustomer').classList.remove('open')">Cancel</button>
        </form>
    </div>
    <?php endif; ?>

    <div class="card">
        <div class="muted">
            <?php if ($cust['email']): ?>📧 <?= e($cust['email']) ?> &nbsp; <?php endif; ?>
            <?php if ($cust['phone']): ?>📞 <?= e($cust['phone']) ?> &nbsp; <?php endif; ?>
            <?php if ($cust['address']): ?>📍 <?= e($cust['address']) ?><?php endif; ?>
        </div>
        <?php
        $added_by = user_name_by_id($conn, $cust['created_by'] ?? null);
        $edited_by = user_name_by_id($conn, $cust['updated_by'] ?? null);
        ?>
        <?php if ($added_by || $edited_by): ?>
        <div class="muted" style="font-size:12.5px;margin-top:8px">
            <?php if ($added_by): ?>Added by <?= e($added_by) ?> on <?= e(date('M j, Y', strtotime($cust['created_at']))) ?><?php endif; ?>
            <?php if ($edited_by): ?><?= $added_by ? ' &middot; ' : '' ?>Last edited by <?= e($edited_by) ?> on <?= e(date('M j, Y g:i A', strtotime($cust['updated_at']))) ?><?php endif; ?>
        </div>
        <?php endif; ?>
    </div>

    <div class="card">
        <h2 style="font-size:18px;margin-top:0">Invoice History</h2>
        <table>
            <tr><th>#</th><th>Date</th><th>Due</th><th>Status</th><th class="text-right">Total</th><th class="text-right">Balance</th><th></th></tr>
            <?php foreach ($rows as $inv): ?>
            <tr>
                <td><?= e($inv['invoice_number']) ?></td>
                <td><?= e($inv['invoice_date']) ?></td>
                <td><?= e($inv['due_date'] ?? '-') ?></td>
                <td><span class="badge <?= e($inv['status']) ?>"><?= e(ucfirst($inv['status'])) ?></span></td>
                <td class="text-right"><?= money($inv['total']) ?></td>
                <td class="text-right"><?= $inv['balance'] > 0 ? money($inv['balance']) : '-' ?></td>
                <td><a class="btn small secondary" href="view.php?id=<?= (int)$inv['id'] ?>">View</a></td>
            </tr>
            <?php endforeach; if (!$rows): ?>
            <tr><td colspan="7" class="muted">No invoices yet.</td></tr>
            <?php endif; ?>
        </table>
    </div>

    <p><a href="customers.php">&larr; Back to customers</a></p>
</div>
</body>
</html>
