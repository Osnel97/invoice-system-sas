<?php
// release-retention.php - Creates a final invoice for the accumulated
// retention held on a project, once the client accepts handover.
include 'db.php';
include 'auth.php';
require_permission('sales.manage');

$project_id = (int)($_GET['project_id'] ?? $_POST['project_id'] ?? 0);
$stmt = mysqli_prepare($conn, "SELECT * FROM projects WHERE id = ?");
mysqli_stmt_bind_param($stmt, 'i', $project_id);
mysqli_stmt_execute($stmt);
$project = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
if (!$project) die('Project not found. <a href="projects.php">Back</a>');

$sum = project_summary($conn, $project_id);
if ($sum['retention_held'] <= 0) die('No retention is currently held on this project. <a href="project.php?id=' . $project_id . '">Back</a>');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $num = next_invoice_number($conn);
    $uid = current_user()['id'];
    $due_date = date('Y-m-d', strtotime('+7 days'));
    $stmt = mysqli_prepare($conn, "
        INSERT INTO invoices (invoice_number, customer_id, invoice_date, due_date, tax_percent, discount, retention_amount, notes, project_id, created_by)
        VALUES (?,?,CURDATE(),?,0,0,0,?,?,?)");
    $notes = 'Final retention release upon handover acceptance.';
    mysqli_stmt_bind_param($stmt, 'sisssi', $num, $project['customer_id'], $due_date, $notes, $project_id, $uid);
    mysqli_stmt_execute($stmt);
    $invoice_id = mysqli_insert_id($conn);

    $desc = $project['title'] . ' - Retention Release';
    $amount = $sum['retention_held'];
    $stmt = mysqli_prepare($conn, "INSERT INTO invoice_items (invoice_id, description, quantity, unit_price) VALUES (?,?,1,?)");
    mysqli_stmt_bind_param($stmt, 'isd', $invoice_id, $desc, $amount);
    mysqli_stmt_execute($stmt);

    $stmt = mysqli_prepare($conn, "UPDATE projects SET status='completed' WHERE id=?");
    mysqli_stmt_bind_param($stmt, 'i', $project_id);
    mysqli_stmt_execute($stmt);

    header("Location: view.php?id=$invoice_id");
    exit;
}
?>
<?php if (!isset($settings)) $settings = get_settings($conn); ?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Release Retention - Invoice System</title>
    <link rel="stylesheet" href="style.css?v=<?= css_version() ?>">
    <?= theme_style_tag($settings) ?>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="container">
    <h1>Release Retention</h1>
    <p class="muted"><?= e($project['title']) ?></p>

    <div class="card">
        <p>This creates a final invoice for the full retention amount held on this project, and marks it as <strong>completed</strong>.</p>
        <table style="margin-bottom:0">
            <tr style="font-weight:bold;font-size:17px"><td>Retention to Release</td><td class="text-right"><?= money($sum['retention_held']) ?></td></tr>
        </table>
    </div>

    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="project_id" value="<?= $project_id ?>">
        <button class="btn success" type="submit">Confirm &amp; Create Final Invoice</button>
        <a class="btn secondary" href="project.php?id=<?= $project_id ?>">Cancel</a>
    </form>
</div>
</body>
</html>
