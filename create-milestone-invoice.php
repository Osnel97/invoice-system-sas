<?php
// create-milestone-invoice.php - Turns one pending milestone into a real
// invoice. Retention (project.retention_percent) is withheld from the
// amount invoiced now, using the invoice's existing discount field, and
// also recorded in retention_amount for reporting on the contract.
include 'db.php';
include 'auth.php';
require_permission('sales.manage');

$milestone_id = (int)($_GET['milestone_id'] ?? $_POST['milestone_id'] ?? 0);
$stmt = mysqli_prepare($conn, "
    SELECT m.*, p.retention_percent, p.customer_id, p.id AS project_id, p.title AS project_title
    FROM milestones m
    JOIN projects p ON p.id = m.project_id
    WHERE m.id = ?");
mysqli_stmt_bind_param($stmt, 'i', $milestone_id);
mysqli_stmt_execute($stmt);
$m = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
if (!$m) die('Milestone not found. <a href="projects.php">Back</a>');
if ($m['status'] !== 'pending') die('This stage has already been invoiced. <a href="project.php?id=' . (int)$m['project_id'] . '">Back to project</a>');

$settings = get_settings($conn);
$retention_amount = round($m['amount'] * $m['retention_percent'] / 100, 2);
$net_now = $m['amount'] - $retention_amount;
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $due_date = $_POST['due_date'] ?: null;
    $tax_percent = (float)($_POST['tax_percent'] ?? 0);
    $notes = trim($_POST['notes'] ?? '');

    // This invoice is always dated today (CURDATE() below), so the due
    // date - if given - can't be before today either.
    if ($due_date !== null) {
        if (!valid_date($due_date)) {
            $errors[] = 'Enter a valid due date.';
        } elseif ($due_date < date('Y-m-d')) {
            $errors[] = "Due date can't be before today (this invoice is dated today).";
        } elseif ($due_date > latest_allowed_date()) {
            $errors[] = 'Due date is too far in the future.';
        }
    }

    if (!$errors) {
        $num = next_invoice_number($conn);
        $uid = current_user()['id'];
        $stmt = mysqli_prepare($conn, "
            INSERT INTO invoices (invoice_number, customer_id, invoice_date, due_date, tax_percent, discount, retention_amount, notes, project_id, milestone_id, created_by)
            VALUES (?,?,CURDATE(),?,?,?,?,?,?,?,?)");
        mysqli_stmt_bind_param($stmt, 'sisdddsiii', $num, $m['customer_id'], $due_date, $tax_percent, $retention_amount, $retention_amount, $notes, $m['project_id'], $milestone_id, $uid);
        mysqli_stmt_execute($stmt);
        $invoice_id = mysqli_insert_id($conn);

        $desc = $m['project_title'] . ' - ' . $m['title'] . ' (' . ($m['percent'] + 0) . '% of contract)';
        $stmt = mysqli_prepare($conn, "INSERT INTO invoice_items (invoice_id, description, quantity, unit_price) VALUES (?,?,1,?)");
        mysqli_stmt_bind_param($stmt, 'isd', $invoice_id, $desc, $m['amount']);
        mysqli_stmt_execute($stmt);

        $stmt = mysqli_prepare($conn, "UPDATE milestones SET status='invoiced', invoice_id=? WHERE id=?");
        mysqli_stmt_bind_param($stmt, 'ii', $invoice_id, $milestone_id);
        mysqli_stmt_execute($stmt);

        header("Location: view.php?id=$invoice_id");
        exit;
    }
}
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Create Invoice - <?= e($m['title']) ?></title>
    <link rel="stylesheet" href="style.css?v=<?= css_version() ?>">
    <?= theme_style_tag($settings) ?>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="container">
    <h1>Create Invoice for: <?= e($m['title']) ?></h1>
    <p class="muted"><?= e($m['project_title']) ?></p>

    <?php foreach ($errors as $err): ?>
        <div class="card" style="border-left:4px solid #dc2626;color:#991b1b"><?= e($err) ?></div>
    <?php endforeach; ?>

    <div class="card">
        <table style="margin-bottom:0">
            <tr><td>Stage Amount (<?= e($m['percent'] + 0) ?>% of contract)</td><td class="text-right"><?= money($m['amount']) ?></td></tr>
            <?php if ($retention_amount > 0): ?>
            <tr><td>Retention Held (<?= e($m['retention_percent'] + 0) ?>%)</td><td class="text-right">-<?= money($retention_amount) ?></td></tr>
            <tr style="font-weight:bold"><td>Net Payable Now</td><td class="text-right"><?= money($net_now) ?></td></tr>
            <?php endif; ?>
        </table>
    </div>

    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="milestone_id" value="<?= $milestone_id ?>">
        <div class="card">
            <div class="row">
                <div>
                    <label>Due Date</label>
                    <input type="date" name="due_date" value="<?= date('Y-m-d', strtotime('+14 days')) ?>" min="<?= date('Y-m-d') ?>" max="<?= latest_allowed_date() ?>">
                </div>
                <div>
                    <label><?= e($settings['tax_label']) ?> %</label>
                    <input type="number" name="tax_percent" value="<?= e($settings['default_tax_percent'] + 0) ?>" min="0" step="0.01">
                </div>
            </div>
            <label>Notes (shown on invoice)</label>
            <textarea name="notes" rows="2" placeholder="e.g. Payment details, bank account"></textarea>
        </div>
        <button class="btn" type="submit">Create Invoice</button>
        <a class="btn secondary" href="project.php?id=<?= (int)$m['project_id'] ?>">Cancel</a>
    </form>
</div>
</body>
</html>
