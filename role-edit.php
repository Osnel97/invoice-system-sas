<?php
// role-edit.php - Rename a role and choose exactly which permissions it
// grants, grouped by category. The Administrator role is protected: it
// always has every permission, so nobody can accidentally lock everyone
// (including themselves) out of the roles/settings screens.
include 'db.php';
include 'auth.php';
require_permission('roles.manage');

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$stmt = mysqli_prepare($conn, "SELECT * FROM roles WHERE id = ? AND deleted = 0");
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
$role = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
if (!$role) die('Role not found. <a href="roles.php">Back</a>');

$is_locked = (bool)$role['is_system']; // Administrator
$errors = [];
$success = !empty($_GET['created']) ? 'Role created. Choose its permissions below.' : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $name = trim($_POST['name'] ?? '');
    $description = trim($_POST['description'] ?? '');
    if ($name === '') $errors[] = 'Role name is required.';

    if (!$errors) {
        $stmt = mysqli_prepare($conn, "UPDATE roles SET name = ?, description = ? WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'ssi', $name, $description, $id);
        mysqli_stmt_execute($stmt);

        if (!$is_locked) {
            $selected = array_map('intval', $_POST['permissions'] ?? []);
            mysqli_begin_transaction($conn);
            $stmt = mysqli_prepare($conn, "DELETE FROM role_permissions WHERE role_id = ?");
            mysqli_stmt_bind_param($stmt, 'i', $id);
            mysqli_stmt_execute($stmt);

            $stmt = mysqli_prepare($conn, "INSERT INTO role_permissions (role_id, permission_id) VALUES (?,?)");
            foreach ($selected as $perm_id) {
                mysqli_stmt_bind_param($stmt, 'ii', $id, $perm_id);
                mysqli_stmt_execute($stmt);
            }
            mysqli_commit($conn);
        }

        log_audit($conn, 'role_updated', "Role: $name");
        $success = 'Role saved.';
        $role['name'] = $name;
        $role['description'] = $description;
    }
}

$permissions = mysqli_query($conn, "SELECT * FROM permissions ORDER BY category, label");
$by_category = [];
while ($p = mysqli_fetch_assoc($permissions)) $by_category[$p['category']][] = $p;

$stmt = mysqli_prepare($conn, "SELECT permission_id FROM role_permissions WHERE role_id = ?");
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
$granted = [];
$res = mysqli_stmt_get_result($stmt);
while ($row = mysqli_fetch_assoc($res)) $granted[(int)$row['permission_id']] = true;
?>
<?php if (!isset($settings)) $settings = get_settings($conn); ?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Edit Role - Invoice System</title>
    <link rel="stylesheet" href="style.css?v=<?= css_version() ?>">
    <?= theme_style_tag($settings) ?>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="container">
    <h1>Edit Role: <?= e($role['name']) ?></h1>

    <?php foreach ($errors as $err): ?>
        <div class="card" style="border-left:4px solid #dc2626;color:#991b1b"><?= e($err) ?></div>
    <?php endforeach; ?>
    <?php if ($success): ?>
        <div class="card" style="border-left:4px solid #16a34a;color:#166534"><?= e($success) ?></div>
    <?php endif; ?>

    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= $id ?>">

        <div class="card">
            <div class="row">
                <div><label>Role Name</label><input type="text" name="name" value="<?= e($role['name']) ?>" <?= $is_locked ? 'readonly' : 'required' ?>></div>
                <div><label>Description</label><input type="text" name="description" value="<?= e($role['description']) ?>"></div>
            </div>
        </div>

        <div class="card">
            <h2 style="font-size:18px;margin-top:0">Permissions</h2>
            <?php if ($is_locked): ?>
                <p class="muted">The Administrator role always has every permission - this can't be restricted, so nobody (including you) can accidentally get locked out of managing the system.</p>
            <?php endif; ?>
            <?php foreach ($by_category as $category => $perms): ?>
                <h3 style="font-size:13px;text-transform:uppercase;color:#64748b;margin:16px 0 6px"><?= e($category) ?></h3>
                <?php foreach ($perms as $p): ?>
                <label style="font-weight:normal;display:flex;align-items:center;gap:8px;margin:4px 0">
                    <input type="checkbox" name="permissions[]" value="<?= (int)$p['id'] ?>" style="width:auto"
                        <?= isset($granted[$p['id']]) || $is_locked ? 'checked' : '' ?> <?= $is_locked ? 'disabled' : '' ?>>
                    <?= e($p['label']) ?> <span class="muted">(<?= e($p['perm_key']) ?>)</span>
                </label>
                <?php endforeach; ?>
            <?php endforeach; ?>
        </div>

        <button class="btn" type="submit">Save Role</button>
        <a class="btn secondary" href="roles.php">Back to Roles</a>
    </form>
</div>
</body>
</html>
