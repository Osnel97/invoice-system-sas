<?php
// quotations.php - List quotations (pro-forma quotes) with search/filter
include 'db.php';
include 'auth.php';
require_permission('quotations.view');

$filter = $_GET['status'] ?? '';
$search = trim($_GET['q'] ?? '');

$where = [];
$params = [];
$types = '';
if (in_array($filter, ['draft', 'sent', 'accepted', 'declined', 'converted'])) {
    $where[] = "q.status = ?";
    $params[] = $filter;
    $types .= 's';
}
if ($search !== '') {
    $where[] = "(q.quote_number LIKE ? OR c.name LIKE ?)";
    $like = "%$search%";
    $params[] = $like;
    $params[] = $like;
    $types .= 'ss';
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$sql = "
    SELECT q.*, c.name AS customer_name FROM quotations q
    JOIN customers c ON c.id = q.customer_id
    $whereSql
    ORDER BY q.id DESC";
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
    <title>Quotations - Invoice System</title>
    <link rel="stylesheet" href="style.css?v=<?= css_version() ?>">
    <?= theme_style_tag($settings) ?>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="container">
    <div class="topbar">
        <h1>Quotations</h1>
        <?php if (has_permission('quotations.create')): ?><a class="btn" href="create-quotation.php">+ New Quotation</a><?php endif; ?>
    </div>

    <div class="card">
        <form method="get" style="display:flex;gap:10px;margin-bottom:14px">
            <input type="text" name="q" placeholder="Search quote # or customer..." value="<?= e($search) ?>">
            <select name="status" style="width:160px">
                <option value="">All statuses</option>
                <option value="draft" <?= $filter === 'draft' ? 'selected' : '' ?>>Draft</option>
                <option value="sent" <?= $filter === 'sent' ? 'selected' : '' ?>>Sent</option>
                <option value="accepted" <?= $filter === 'accepted' ? 'selected' : '' ?>>Accepted</option>
                <option value="declined" <?= $filter === 'declined' ? 'selected' : '' ?>>Declined</option>
                <option value="converted" <?= $filter === 'converted' ? 'selected' : '' ?>>Converted</option>
            </select>
            <button class="btn secondary" type="submit">Filter</button>
        </form>

        <table>
            <tr><th>#</th><th>Customer</th><th>Date</th><th>Valid Until</th><th>Status</th><th class="text-right">Total</th><th></th></tr>
            <?php $any = false; while ($q = mysqli_fetch_assoc($list)): $any = true;
                [, , $total] = quotation_totals($conn, $q['id'], $q['tax_percent'], $q['discount']); ?>
            <tr>
                <td><?= e($q['quote_number']) ?></td>
                <td><a href="customer.php?id=<?= (int)$q['customer_id'] ?>"><?= e($q['customer_name']) ?></a></td>
                <td><?= e($q['quote_date']) ?></td>
                <td><?= e($q['valid_until'] ?? '-') ?></td>
                <td><span class="badge <?= $q['status'] === 'accepted' || $q['status'] === 'converted' ? 'paid' : ($q['status'] === 'declined' ? 'overdue' : 'unpaid') ?>"><?= e(ucfirst($q['status'])) ?></span></td>
                <td class="text-right"><?= money($total) ?></td>
                <td><a class="btn small secondary" href="quotation-view.php?id=<?= (int)$q['id'] ?>">View</a></td>
            </tr>
            <?php endwhile; if (!$any): ?>
            <tr><td colspan="7" class="muted">No quotations yet.</td></tr>
            <?php endif; ?>
        </table>
    </div>
</div>
</body>
</html>
