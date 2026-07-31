<?php
// invoices.php - Full invoice list with status filter and search
include 'db.php';
include 'auth.php';
require_permission('invoices.view');

$filter = $_GET['status'] ?? '';
$search = trim($_GET['q'] ?? '');

$where = ['i.deleted = 0'];
$params = [];
$types = '';
if (in_array($filter, ['paid', 'unpaid', 'partial', 'overdue'])) {
    $where[] = "i.status = ?";
    $params[] = $filter;
    $types .= 's';
}
if ($search !== '') {
    $where[] = "(i.invoice_number LIKE ? OR c.name LIKE ?)";
    $like = "%$search%";
    $params[] = $like;
    $params[] = $like;
    $types .= 'ss';
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$sql = "
    SELECT i.*, c.name AS customer_name FROM invoices i
    JOIN customers c ON c.id = i.customer_id
    $whereSql
    ORDER BY i.id DESC";
$stmt = mysqli_prepare($conn, $sql);
if ($params) mysqli_stmt_bind_param($stmt, $types, ...$params);
mysqli_stmt_execute($stmt);
$list = mysqli_stmt_get_result($stmt);
?>
<?php if (!isset($settings)) $settings = get_settings($conn); ?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Invoices - Invoice System</title>
    <link rel="stylesheet" href="style.css?v=<?= css_version() ?>">
    <?= theme_style_tag($settings) ?>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="container">
    <div class="topbar">
        <h1>Invoices</h1>
        <?php if (has_permission('invoices.create')): ?><a class="btn" href="create.php">+ New Invoice</a><?php endif; ?>
    </div>

    <div class="card">
        <form method="get" style="display:flex;gap:10px;margin-bottom:14px">
            <input type="text" name="q" placeholder="Search invoice # or customer..." value="<?= e($search) ?>">
            <select name="status" style="width:160px">
                <option value="">All statuses</option>
                <option value="unpaid" <?= $filter === 'unpaid' ? 'selected' : '' ?>>Unpaid</option>
                <option value="partial" <?= $filter === 'partial' ? 'selected' : '' ?>>Partial</option>
                <option value="paid" <?= $filter === 'paid' ? 'selected' : '' ?>>Paid</option>
                <option value="overdue" <?= $filter === 'overdue' ? 'selected' : '' ?>>Overdue</option>
            </select>
            <button class="btn secondary" type="submit">Filter</button>
        </form>

        <table>
            <tr><th>#</th><th>Customer</th><th>Date</th><th>Due</th><th>Status</th><th class="text-right">Total</th><th class="text-right">Balance</th><th>Actions</th></tr>
            <?php $any = false; while ($inv = mysqli_fetch_assoc($list)): $any = true;
                [, , $total] = invoice_totals($conn, $inv['id'], $inv['tax_percent'], $inv['discount']);
                $balance = invoice_balance($conn, $inv['id'], $total); ?>
            <tr>
                <td><?= e($inv['invoice_number']) ?></td>
                <td><a href="customer.php?id=<?= (int)$inv['customer_id'] ?>"><?= e($inv['customer_name']) ?></a></td>
                <td><?= e($inv['invoice_date']) ?></td>
                <td><?= e($inv['due_date'] ?? '-') ?></td>
                <td><span class="badge <?= e($inv['status']) ?>"><?= e(ucfirst($inv['status'])) ?></span></td>
                <td class="text-right"><?= money($total) ?></td>
                <td class="text-right"><?= $balance > 0 ? money($balance) : '-' ?></td>
                <td>
                    <a class="btn small secondary" href="view.php?id=<?= (int)$inv['id'] ?>">View</a>
                    <?php if ($balance > 0 && has_permission('payments.record')): ?>
                        <a class="btn small success" href="mark.php?id=<?= (int)$inv['id'] ?>&to=paid&csrf=<?= urlencode(csrf_token()) ?>" onclick="return confirm('Settle the full remaining balance of <?= money($balance) ?> now?')">Settle</a>
                    <?php elseif ($balance <= 0 && has_permission('payments.delete')): ?>
                        <a class="btn small secondary" href="mark.php?id=<?= (int)$inv['id'] ?>&to=unpaid&csrf=<?= urlencode(csrf_token()) ?>" onclick="return confirm('Clear all payments and reset to unpaid?')">Undo</a>
                    <?php endif; ?>
                    <?php if (has_permission('invoices.delete')): ?>
                    <a class="btn small danger" href="delete.php?id=<?= (int)$inv['id'] ?>&csrf=<?= urlencode(csrf_token()) ?>" onclick="return confirm('Delete this invoice? It will be hidden from the app, but the record is kept (not permanently erased).')">Delete</a>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endwhile; if (!$any): ?>
            <tr><td colspan="8" class="muted">No invoices found.</td></tr>
            <?php endif; ?>
        </table>
    </div>
</div>
</body>
</html>
