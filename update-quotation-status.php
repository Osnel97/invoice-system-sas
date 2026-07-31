<?php
// update-quotation-status.php - Quick status change from the quotation view
include 'db.php';
include 'auth.php';
require_permission('quotations.manage');
verify_csrf();

$id = (int)($_GET['id'] ?? 0);
$to = $_GET['to'] ?? '';

if ($id && in_array($to, ['draft', 'sent', 'accepted', 'declined'])) {
    $stmt = mysqli_prepare($conn, "UPDATE quotations SET status = ? WHERE id = ? AND status != 'converted'");
    mysqli_stmt_bind_param($stmt, 'si', $to, $id);
    mysqli_stmt_execute($stmt);
}

header("Location: quotation-view.php?id=$id");
exit;
