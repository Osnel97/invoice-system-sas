<?php
// projects.php - Ledger of all client projects/contracts (construction &
// finishing jobs). Rafa is a contractor, so this is the main "who are we
// working for and what's the payment status" list - no unit inventory.
include 'db.php';
include 'auth.php';
require_permission('sales.view');

$sql = "
    SELECT p.*, c.name AS customer_name, st.name AS service_type_name
    FROM projects p
    JOIN customers c ON c.id = p.customer_id
    LEFT JOIN service_types st ON st.id = p.service_type_id
    ORDER BY p.created_at DESC";
$projects = mysqli_query($conn, $sql);
?>
<?php if (!isset($settings)) $settings = get_settings($conn); ?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Projects - Invoice System</title>
    <link rel="stylesheet" href="style.css?v=<?= css_version() ?>">
    <?= theme_style_tag($settings) ?>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="container">
    <div class="topbar">
        <h1>Projects</h1>
        <?php if (has_permission('sales.manage')): ?><a class="btn" href="new-project.php">+ New Project</a><?php endif; ?>
    </div>

    <div class="card">
        <table>
            <tr><th>Project</th><th>Client</th><th>Service</th><th>Start Date</th><th class="text-right">Contract Price</th><th class="text-right">Paid</th><th class="text-right">Balance</th><th>Status</th><th></th></tr>
            <?php $any = false; while ($p = mysqli_fetch_assoc($projects)): $any = true;
                $sum = project_summary($conn, $p['id']); ?>
            <tr>
                <td><?= e($p['title']) ?><?php if ($p['location']): ?><br><span class="muted">📍 <?= e($p['location']) ?></span><?php endif; ?></td>
                <td><a href="customer.php?id=<?= (int)$p['customer_id'] ?>"><?= e($p['customer_name']) ?></a></td>
                <td><?= e($p['service_type_name'] ?? '-') ?></td>
                <td><?= e($p['start_date'] ?? '-') ?></td>
                <td class="text-right"><?= money($sum['contract_price']) ?></td>
                <td class="text-right"><?= money($sum['paid_total']) ?></td>
                <td class="text-right"><?= money($sum['balance_on_contract']) ?></td>
                <td><span class="badge <?= $p['status'] === 'completed' ? 'paid' : ($p['status'] === 'cancelled' ? 'overdue' : ($p['status'] === 'quoted' ? 'unpaid' : 'partial')) ?>"><?= e(ucfirst($p['status'])) ?></span></td>
                <td><a class="btn small secondary" href="project.php?id=<?= (int)$p['id'] ?>">View</a></td>
            </tr>
            <?php endwhile; if (!$any): ?>
            <tr><td colspan="9" class="muted">No projects yet. <?php if (has_permission('sales.manage')): ?><a href="new-project.php">Create the first one</a>.<?php endif; ?></td></tr>
            <?php endif; ?>
        </table>
    </div>
</div>
</body>
</html>
