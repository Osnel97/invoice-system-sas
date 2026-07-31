<?php
// convert-quotation.php - Turns an accepted quotation into a real invoice,
// copying its line items, tax, discount, and notes.
include 'db.php';
include 'auth.php';
require_permission('quotations.manage');
verify_csrf();

$id = (int)($_GET['id'] ?? 0);
$stmt = mysqli_prepare($conn, "SELECT * FROM quotations WHERE id = ?");
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
$q = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
if (!$q) die('Quotation not found.');
if ($q['status'] === 'converted') {
    header('Location: view.php?id=' . (int)$q['converted_invoice_id']);
    exit;
}

$stmt = mysqli_prepare($conn, "SELECT * FROM quotation_items WHERE quotation_id = ?");
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
$items = mysqli_stmt_get_result($stmt);

$num = next_invoice_number($conn);
$uid = current_user()['id'];
$due_date = date('Y-m-d', strtotime('+14 days'));
$stmt = mysqli_prepare($conn, "
    INSERT INTO invoices (invoice_number, customer_id, invoice_date, due_date, tax_percent, discount, notes, created_by)
    VALUES (?,?,CURDATE(),?,?,?,?,?)");
mysqli_stmt_bind_param($stmt, 'sisddsi', $num, $q['customer_id'], $due_date, $q['tax_percent'], $q['discount'], $q['notes'], $uid);
mysqli_stmt_execute($stmt);
$invoice_id = mysqli_insert_id($conn);

$stmt = mysqli_prepare($conn, "INSERT INTO invoice_items (invoice_id, description, quantity, unit_price) VALUES (?,?,?,?)");
while ($it = mysqli_fetch_assoc($items)) {
    mysqli_stmt_bind_param($stmt, 'isdd', $invoice_id, $it['description'], $it['quantity'], $it['unit_price']);
    mysqli_stmt_execute($stmt);
}

$stmt = mysqli_prepare($conn, "UPDATE quotations SET status='converted', converted_invoice_id=? WHERE id=?");
mysqli_stmt_bind_param($stmt, 'ii', $invoice_id, $id);
mysqli_stmt_execute($stmt);

header("Location: view.php?id=$invoice_id");
exit;
