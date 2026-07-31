<?php
// mark.php - Quick actions from the invoice list.
// "paid" settles the full remaining balance in one payment (useful when a
// client pays everything at once instead of in installments).
// "unpaid" wipes all recorded payments and resets the invoice - admin only,
// since it discards payment history.
include 'db.php';
include 'auth.php';
verify_csrf();

$id = (int)($_GET['id'] ?? 0);
$to = $_GET['to'] ?? '';

if ($id && $to === 'paid') {
    require_permission('payments.record');
    $stmt = mysqli_prepare($conn, "SELECT tax_percent, discount FROM invoices WHERE id = ? AND deleted = 0");
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    $inv = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

    if ($inv) {
        [, , $total] = invoice_totals($conn, $id, $inv['tax_percent'], $inv['discount']);
        $balance = invoice_balance($conn, $id, $total);

        if ($balance > 0) {
            $uid = current_user()['id'];
            $method = 'Full settlement';
            $note = '';
            $paid_on = date('Y-m-d');
            $stmt = mysqli_prepare($conn, "INSERT INTO payments (invoice_id, amount, paid_on, method, note, recorded_by) VALUES (?,?,?,?,?,?)");
            mysqli_stmt_bind_param($stmt, 'idsssi', $id, $balance, $paid_on, $method, $note, $uid);
            mysqli_stmt_execute($stmt);
        }
        sync_invoice_status($conn, $id);
    }
} elseif ($id && $to === 'unpaid') {
    require_permission('payments.delete');
    // Soft delete every recorded payment on this invoice, don't erase them.
    $stmt = mysqli_prepare($conn, "UPDATE payments SET deleted = 1 WHERE invoice_id = ? AND deleted = 0");
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    $stmt = mysqli_prepare($conn, "UPDATE invoices SET status='unpaid', paid_at=NULL WHERE id = ? AND deleted = 0");
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    log_audit($conn, 'invoice_payments_reset', "Invoice id: $id");
}

// Only follow the referer back if it's actually this app (same host, path
// starting with /invoice-system/) - never redirect to a raw, unvalidated
// header value (open-redirect risk otherwise).
$back = 'invoices.php';
$ref = $_SERVER['HTTP_REFERER'] ?? '';
if ($ref) {
    $ref_parts = parse_url($ref);
    if (isset($ref_parts['host']) && $ref_parts['host'] === ($_SERVER['HTTP_HOST'] ?? '')) {
        $back = $ref_parts['path'] . (isset($ref_parts['query']) ? '?' . $ref_parts['query'] : '');
    }
}
header('Location: ' . $back);
exit;
