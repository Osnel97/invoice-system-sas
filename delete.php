<?php
// delete.php - "Delete" an invoice. Admin only.
// Soft delete only: the row is flagged deleted=1, never removed. Nothing in
// this app permanently destroys business data - an admin with direct
// database access can always un-flag it if a deletion was a mistake.
include 'db.php';
include 'auth.php';
require_permission('invoices.delete');
verify_csrf();

$id = (int)($_GET['id'] ?? 0);
if ($id) {
    $stmt = mysqli_prepare($conn, "UPDATE invoices SET deleted = 1 WHERE id = ?");
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    log_audit($conn, 'invoice_deleted', "Invoice id: $id");
}
header('Location: invoices.php');
exit;
