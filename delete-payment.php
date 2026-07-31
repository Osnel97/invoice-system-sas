<?php
// delete-payment.php - ADMIN ONLY. Removes a payment record (e.g. it was
// entered by mistake) and recalculates the invoice's status.
include 'db.php';
include 'auth.php';
require_permission('payments.delete');
verify_csrf();

$payment_id = (int)($_GET['id'] ?? 0);
$invoice_id = 0;

if ($payment_id) {
    $stmt = mysqli_prepare($conn, "SELECT invoice_id FROM payments WHERE id = ? AND deleted = 0");
    mysqli_stmt_bind_param($stmt, 'i', $payment_id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

    if ($row) {
        $invoice_id = (int)$row['invoice_id'];
        // Soft delete: flag it, never remove the row.
        $stmt = mysqli_prepare($conn, "UPDATE payments SET deleted = 1 WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'i', $payment_id);
        mysqli_stmt_execute($stmt);
        log_audit($conn, 'payment_deleted', "Payment id: $payment_id (invoice $invoice_id)");
        sync_invoice_status($conn, $invoice_id);
    }
}

header('Location: view.php?id=' . $invoice_id);
exit;
