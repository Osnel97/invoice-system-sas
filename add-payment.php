<?php
// add-payment.php - Records one installment payment against an invoice.
// After saving, the invoice's status (unpaid/partial/paid/overdue) is
// recalculated automatically from the total paid so far.
include 'db.php';
include 'auth.php';
require_permission('payments.record');
verify_csrf();

$id = (int)($_POST['invoice_id'] ?? 0);
$amount = (float)($_POST['amount'] ?? 0);
$paid_on = $_POST['paid_on'] ?? date('Y-m-d');
$method = trim($_POST['method'] ?? '');
$note = trim($_POST['note'] ?? '');

$stmt = mysqli_prepare($conn, "SELECT tax_percent, discount, invoice_date FROM invoices WHERE id = ? AND deleted = 0");
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
$inv = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

if (!$inv) {
    die('Invoice not found.');
}

[, , $total] = invoice_totals($conn, $id, $inv['tax_percent'], $inv['discount']);
$balance = invoice_balance($conn, $id, $total);

$error = '';
if ($amount <= 0) {
    $error = 'Enter a payment amount greater than zero.';
} elseif ($amount > $balance + 0.01) {
    $error = 'That amount is more than the balance due (' . money($balance) . ').';
} elseif (!valid_date($paid_on)) {
    $error = 'Enter a valid payment date.';
} elseif ($paid_on > date('Y-m-d')) {
    $error = "Payment date can't be in the future.";
} elseif ($paid_on < $inv['invoice_date']) {
    $error = "Payment date can't be before the invoice date (" . $inv['invoice_date'] . ").";
}

if ($error) {
    $_SESSION['payment_error'] = $error;
} else {
    $recorded_by = current_user()['id'];
    $stmt = mysqli_prepare($conn, "INSERT INTO payments (invoice_id, amount, paid_on, method, note, recorded_by) VALUES (?,?,?,?,?,?)");
    mysqli_stmt_bind_param($stmt, 'idsssi', $id, $amount, $paid_on, $method, $note, $recorded_by);
    mysqli_stmt_execute($stmt);
    sync_invoice_status($conn, $id);
}

header("Location: view.php?id=$id");
exit;
