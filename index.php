<?php
// index.php - Dashboard with quick stats and recent invoices
include 'db.php';
include 'auth.php';
require_permission('dashboard.view');

$settings = get_settings($conn);
$widgets = array_map('trim', explode(',', $settings['dashboard_widgets'] ?? ''));
function w($key, $widgets) { return in_array($key, $widgets, true); }

// Stats
$counts = ['paid' => 0, 'unpaid' => 0, 'partial' => 0, 'overdue' => 0];
$res = mysqli_query($conn, "SELECT status, COUNT(*) c FROM invoices WHERE deleted = 0 GROUP BY status");
while ($r = mysqli_fetch_assoc($res)) $counts[$r['status']] = $r['c'];

// Total outstanding = sum of what's still owed on unpaid/partial/overdue invoices
$res = mysqli_query($conn, "
    SELECT i.id, i.tax_percent, i.discount FROM invoices i WHERE i.status IN ('unpaid','partial','overdue') AND i.deleted = 0");
$outstanding = 0;
while ($r = mysqli_fetch_assoc($res)) {
    [, , $total] = invoice_totals($conn, $r['id'], $r['tax_percent'], $r['discount']);
    $outstanding += invoice_balance($conn, $r['id'], $total);
}

// Project stats: active/completed contracts + retention currently held
$active_projects = mysqli_query($conn, "SELECT COUNT(*) c FROM projects WHERE status = 'active'");
$active_projects_count = (int)mysqli_fetch_assoc($active_projects)['c'];

$completed_projects = mysqli_query($conn, "SELECT COUNT(*) c FROM projects WHERE status = 'completed'");
$completed_projects_count = (int)mysqli_fetch_assoc($completed_projects)['c'];

$res = mysqli_query($conn, "SELECT COALESCE(SUM(retention_amount),0) r FROM invoices WHERE deleted = 0");
$retention_held_total = (float)mysqli_fetch_assoc($res)['r'];

// Recent invoices (only if this role can see invoices at all)
$recent = has_permission('invoices.view') ? mysqli_query($conn, "
    SELECT i.*, c.name AS customer_name FROM invoices i
    JOIN customers c ON c.id = i.customer_id
    WHERE i.deleted = 0
    ORDER BY i.id DESC LIMIT 8") : null;
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Dashboard - Invoice System</title>
    <link rel="stylesheet" href="style.css?v=<?= css_version() ?>">
    <?= theme_style_tag($settings) ?>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="container">
    <h1>Dashboard</h1>

    <div class="stats">
        <?php if (w('outstanding', $widgets)): ?><div class="stat"><div class="label">Outstanding</div><div class="value"><?= money($outstanding) ?></div></div><?php endif; ?>
        <?php if (w('unpaid', $widgets)): ?><div class="stat"><div class="label">Unpaid</div><div class="value"><?= (int)$counts['unpaid'] ?></div></div><?php endif; ?>
        <?php if (w('partial', $widgets)): ?><div class="stat"><div class="label">Partial</div><div class="value" style="color:#1e40af"><?= (int)$counts['partial'] ?></div></div><?php endif; ?>
        <?php if (w('overdue', $widgets)): ?><div class="stat"><div class="label">Overdue</div><div class="value" style="color:#dc2626"><?= (int)$counts['overdue'] ?></div></div><?php endif; ?>
        <?php if (w('paid', $widgets)): ?><div class="stat"><div class="label">Paid</div><div class="value" style="color:#16a34a"><?= (int)$counts['paid'] ?></div></div><?php endif; ?>
    </div>

    <div class="stats">
        <?php if (w('active_projects', $widgets)): ?><div class="stat"><div class="label">Active Projects</div><div class="value" style="color:#1e40af"><?= $active_projects_count ?></div></div><?php endif; ?>
        <?php if (w('completed_projects', $widgets)): ?><div class="stat"><div class="label">Completed Projects</div><div class="value" style="color:#16a34a"><?= $completed_projects_count ?></div></div><?php endif; ?>
        <?php if (w('retention_held', $widgets)): ?><div class="stat"><div class="label">Retention Held</div><div class="value" style="color:#1e40af"><?= money($retention_held_total) ?></div></div><?php endif; ?>
    </div>

    <?php if ($recent): ?>
    <div class="card">
        <div class="topbar">
            <h2 style="margin:0;font-size:18px">Recent Invoices</h2>
            <?php if (has_permission('invoices.create')): ?><a class="btn" href="create.php">+ New Invoice</a><?php endif; ?>
        </div>
        <table>
            <tr><th>#</th><th>Customer</th><th>Date</th><th>Status</th><th class="text-right">Total</th><th></th></tr>
            <?php while ($inv = mysqli_fetch_assoc($recent)):
                [, , $total] = invoice_totals($conn, $inv['id'], $inv['tax_percent'], $inv['discount']); ?>
            <tr>
                <td><?= e($inv['invoice_number']) ?></td>
                <td><?= e($inv['customer_name']) ?></td>
                <td><?= e($inv['invoice_date']) ?></td>
                <td><span class="badge <?= e($inv['status']) ?>"><?= e(ucfirst($inv['status'])) ?></span></td>
                <td class="text-right"><?= money($total) ?></td>
                <td><a class="btn small secondary" href="view.php?id=<?= (int)$inv['id'] ?>">View</a></td>
            </tr>
            <?php endwhile; ?>
        </table>
    </div>
    <?php endif; ?>
</div>
</body>
</html>
