<?php
// project.php - One client project/contract: milestone schedule, invoicing
// progress, retention.
include 'db.php';
include 'auth.php';
require_permission('sales.view');

$id = (int)($_GET['id'] ?? 0);
$stmt = mysqli_prepare($conn, "
    SELECT p.*, c.name AS customer_name, c.email AS customer_email, c.phone AS customer_phone,
           st.name AS service_type_name
    FROM projects p
    JOIN customers c ON c.id = p.customer_id
    LEFT JOIN service_types st ON st.id = p.service_type_id
    WHERE p.id = ?");
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
$project = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
if (!$project) die('Project not found. <a href="projects.php">Back</a>');

$stmt = mysqli_prepare($conn, "SELECT * FROM milestones WHERE project_id = ? ORDER BY sort_order, id");
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
$milestones = mysqli_stmt_get_result($stmt);

$sum = project_summary($conn, $id);
$all_invoiced = true;
$milestone_rows = [];
while ($m = mysqli_fetch_assoc($milestones)) {
    if ($m['status'] === 'pending') $all_invoiced = false;
    $milestone_rows[] = $m;
}
?>
<?php if (!isset($settings)) $settings = get_settings($conn); ?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($project['title']) ?></title>
    <link rel="stylesheet" href="style.css?v=<?= css_version() ?>">
    <?= theme_style_tag($settings) ?>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="container">
    <div class="topbar">
        <h1><?= e($project['title']) ?></h1>
        <span class="badge <?= $project['status'] === 'completed' ? 'paid' : ($project['status'] === 'cancelled' ? 'overdue' : ($project['status'] === 'quoted' ? 'unpaid' : 'partial')) ?>"><?= e(ucfirst($project['status'])) ?></span>
    </div>
    <p class="muted">
        Client: <a href="customer.php?id=<?= (int)$project['customer_id'] ?>"><?= e($project['customer_name']) ?></a>
        <?php if ($project['customer_phone']): ?> · <?= e($project['customer_phone']) ?><?php endif; ?>
        <?php if ($project['service_type_name']): ?> · <?= e($project['service_type_name']) ?><?php endif; ?>
        <?php if ($project['location']): ?> · 📍 <?= e($project['location']) ?><?php endif; ?>
        <?php if ($project['start_date']): ?> · Start Date: <?= e($project['start_date']) ?><?php endif; ?>
        · Retention: <?= e($project['retention_percent'] + 0) ?>%
    </p>
    <?php $creator_name = user_name_by_id($conn, $project['created_by'] ?? null); ?>
    <?php if ($creator_name): ?>
    <p class="muted" style="font-size:12.5px;margin-top:-10px">Created by <?= e($creator_name) ?> on <?= e(date('M j, Y', strtotime($project['created_at']))) ?></p>
    <?php endif; ?>
    <?php if ($project['description']): ?><p><?= nl2br(e($project['description'])) ?></p><?php endif; ?>

    <div class="stats">
        <div class="stat"><div class="label">Contract Price</div><div class="value"><?= money($sum['contract_price']) ?></div></div>
        <div class="stat"><div class="label">Invoiced</div><div class="value"><?= money($sum['invoiced_total']) ?></div></div>
        <div class="stat"><div class="label">Paid</div><div class="value" style="color:#16a34a"><?= money($sum['paid_total']) ?></div></div>
        <div class="stat"><div class="label">Balance on Contract</div><div class="value" style="color:#dc2626"><?= money($sum['balance_on_contract']) ?></div></div>
        <div class="stat"><div class="label">Retention Held</div><div class="value" style="color:#1e40af"><?= money($sum['retention_held']) ?></div></div>
    </div>

    <div class="card">
        <h2 style="font-size:18px;margin-top:0">Payment Stages</h2>
        <table>
            <tr><th>Stage</th><th class="text-right">%</th><th class="text-right">Amount</th><th>Status</th><th></th></tr>
            <?php foreach ($milestone_rows as $m): ?>
            <tr>
                <td><?= e($m['title']) ?></td>
                <td class="text-right"><?= e($m['percent'] + 0) ?>%</td>
                <td class="text-right"><?= money($m['amount']) ?></td>
                <td><span class="badge <?= $m['status'] === 'paid' ? 'paid' : ($m['status'] === 'invoiced' ? 'partial' : 'unpaid') ?>"><?= e(ucfirst($m['status'])) ?></span></td>
                <td>
                    <?php if ($m['status'] === 'pending' && has_permission('sales.manage')): ?>
                        <a class="btn small success" href="create-milestone-invoice.php?milestone_id=<?= (int)$m['id'] ?>">Create Invoice</a>
                    <?php elseif ($m['invoice_id'] && has_permission('invoices.view')): ?>
                        <a class="btn small secondary" href="view.php?id=<?= (int)$m['invoice_id'] ?>">View Invoice</a>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; if (!$milestone_rows): ?>
            <tr><td colspan="5" class="muted">No payment stages.</td></tr>
            <?php endif; ?>
        </table>
    </div>

    <?php if ($all_invoiced && $sum['retention_held'] > 0 && has_permission('sales.manage')): ?>
    <div class="card">
        <h2 style="font-size:18px;margin-top:0">Retention Release</h2>
        <p class="muted">All stages have been invoiced. <?= money($sum['retention_held']) ?> in retention is being held. Once the client has accepted handover (defects rectified), release it as a final invoice.</p>
        <a class="btn success" href="release-retention.php?project_id=<?= $id ?>" onclick="return confirm('Create a final invoice for the retained amount of <?= money($sum['retention_held']) ?>?')">Release Retention (<?= money($sum['retention_held']) ?>)</a>
    </div>
    <?php endif; ?>

    <p><a href="projects.php">&larr; All Projects</a></p>
</div>
</body>
</html>
