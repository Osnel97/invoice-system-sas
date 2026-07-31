<?php
// customers.php - List customers and add new ones
include 'db.php';
include 'auth.php';
require_permission('customers.view');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_permission('customers.manage');
    verify_csrf();
    $name = trim($_POST['name'] ?? '');
    if ($name !== '') {
        $email = trim($_POST['email'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $created_by = current_user()['id'];
        $stmt = mysqli_prepare($conn, "INSERT INTO customers (name, email, phone, address, created_by) VALUES (?,?,?,?,?)");
        mysqli_stmt_bind_param($stmt, 'ssssi', $name, $email, $phone, $address, $created_by);
        mysqli_stmt_execute($stmt);
        log_audit($conn, 'customer_created', "Created customer: $name");
    }
    header('Location: customers.php');
    exit;
}

$list = mysqli_query($conn, "
    SELECT c.*, COUNT(i.id) AS invoice_count
    FROM customers c
    LEFT JOIN invoices i ON i.customer_id = c.id
    GROUP BY c.id
    ORDER BY c.name");
?>
<?php if (!isset($settings)) $settings = get_settings($conn); ?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Customers - Invoice System</title>
    <link rel="stylesheet" href="style.css?v=<?= css_version() ?>">
    <?= theme_style_tag($settings) ?>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="container">
    <h1>Customers</h1>

    <?php if (has_permission('customers.manage')): ?>
    <div class="card">
        <h2 style="font-size:18px;margin-top:0">Add Customer</h2>
        <form method="post">
            <?= csrf_field() ?>
            <div class="row">
                <div><label>Name *</label><input type="text" name="name" required></div>
                <div><label>Email</label><input type="email" name="email"></div>
            </div>
            <div class="row">
                <div><label>Phone</label><input type="text" name="phone"></div>
                <div><label>Address</label><input type="text" name="address"></div>
            </div>
            <br>
            <button class="btn" type="submit">Add Customer</button>
        </form>
    </div>
    <?php endif; ?>

    <div class="card">
        <table>
            <tr><th>Name</th><th>Email</th><th>Phone</th><th>Invoices</th><th></th></tr>
            <?php while ($c = mysqli_fetch_assoc($list)): ?>
            <tr>
                <td><?= e($c['name']) ?></td>
                <td><?= e($c['email']) ?></td>
                <td><?= e($c['phone']) ?></td>
                <td><?= (int)$c['invoice_count'] ?></td>
                <td><a class="btn small secondary" href="customer.php?id=<?= (int)$c['id'] ?>">History</a></td>
            </tr>
            <?php endwhile; ?>
        </table>
    </div>
</div>
</body>
</html>
