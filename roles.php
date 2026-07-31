<?php
// roles.php - List roles, create new ones, delete custom (non-system) roles.
// Editing a role's permissions happens on role-edit.php.
include 'db.php';
include 'auth.php';
require_permission('roles.manage');

$errors = [];
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        $name = trim($_POST['name'] ?? '');
        $description = trim($_POST['description'] ?? '');
        if ($name === '') {
            $errors[] = 'Role name is required.';
        } else {
            // Check against ALL rows (including soft-deleted ones), not just
            // active ones - roles.name has a UNIQUE database constraint, so
            // a deleted row with this name would still block the INSERT.
            // Simplest correct behavior: treat the name as taken either way.
            $stmt = mysqli_prepare($conn, "SELECT id FROM roles WHERE name = ?");
            mysqli_stmt_bind_param($stmt, 's', $name);
            mysqli_stmt_execute($stmt);
            if (mysqli_stmt_get_result($stmt)->num_rows > 0) {
                $errors[] = 'A role with that name already exists.';
            } else {
                $stmt = mysqli_prepare($conn, "INSERT INTO roles (name, description) VALUES (?,?)");
                mysqli_stmt_bind_param($stmt, 'ss', $name, $description);
                mysqli_stmt_execute($stmt);
                $new_id = mysqli_insert_id($conn);
                log_audit($conn, 'role_created', "Role: $name");
                header("Location: role-edit.php?id=$new_id&created=1");
                exit;
            }
        }
    } elseif ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = mysqli_prepare($conn, "SELECT name, is_system FROM roles WHERE id = ? AND deleted = 0");
        mysqli_stmt_bind_param($stmt, 'i', $id);
        mysqli_stmt_execute($stmt);
        $role = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

        if (!$role) {
            $errors[] = 'Role not found.';
        } elseif ($role['is_system']) {
            $errors[] = 'Built-in roles cannot be deleted.';
        } else {
            $stmt = mysqli_prepare($conn, "SELECT COUNT(*) c FROM users WHERE role_id = ?");
            mysqli_stmt_bind_param($stmt, 'i', $id);
            mysqli_stmt_execute($stmt);
            $in_use = (int)mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['c'];
            if ($in_use > 0) {
                $errors[] = "Can't delete \"{$role['name']}\" - $in_use user(s) still have this role. Reassign them first.";
            } else {
                // Soft delete: flag it, never remove the row (or its
                // historical role_permissions - they stay for audit context).
                $stmt = mysqli_prepare($conn, "UPDATE roles SET deleted = 1 WHERE id = ?");
                mysqli_stmt_bind_param($stmt, 'i', $id);
                mysqli_stmt_execute($stmt);
                log_audit($conn, 'role_deleted', "Role: {$role['name']}");
                $success = "Role \"{$role['name']}\" deleted.";
            }
        }
    }
}

$roles = mysqli_query($conn, "
    SELECT r.*, COUNT(DISTINCT rp.permission_id) AS perm_count, COUNT(DISTINCT u.id) AS user_count
    FROM roles r
    LEFT JOIN role_permissions rp ON rp.role_id = r.id
    LEFT JOIN users u ON u.role_id = r.id
    WHERE r.deleted = 0
    GROUP BY r.id
    ORDER BY r.is_system DESC, r.name");
?>
<?php if (!isset($settings)) $settings = get_settings($conn); ?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Roles &amp; Permissions - Invoice System</title>
    <link rel="stylesheet" href="style.css?v=<?= css_version() ?>">
    <?= theme_style_tag($settings) ?>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="container">
    <h1>Roles &amp; Permissions</h1>

    <?php foreach ($errors as $err): ?>
        <div class="card" style="border-left:4px solid #dc2626;color:#991b1b"><?= e($err) ?></div>
    <?php endforeach; ?>
    <?php if ($success): ?>
        <div class="card" style="border-left:4px solid #16a34a;color:#166534"><?= e($success) ?></div>
    <?php endif; ?>

    <div class="card">
        <h2 style="font-size:18px;margin-top:0">Add Role</h2>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create">
            <div class="row">
                <div><label>Role Name *</label><input type="text" name="name" placeholder="e.g. Site Supervisor" required></div>
                <div><label>Description</label><input type="text" name="description" placeholder="What is this role for?"></div>
            </div>
            <br>
            <button class="btn" type="submit">Create Role &amp; Choose Permissions</button>
        </form>
    </div>

    <div class="card">
        <table>
            <tr><th>Role</th><th>Description</th><th class="text-right">Permissions</th><th class="text-right">Users</th><th></th></tr>
            <?php while ($r = mysqli_fetch_assoc($roles)): ?>
            <tr>
                <td><?= e($r['name']) ?> <?php if ($r['is_system']): ?><span class="badge unpaid">Built-in</span><?php endif; ?></td>
                <td class="muted"><?= e($r['description']) ?></td>
                <td class="text-right"><?= (int)$r['perm_count'] ?></td>
                <td class="text-right"><?= (int)$r['user_count'] ?></td>
                <td>
                    <a class="btn small secondary" href="role-edit.php?id=<?= (int)$r['id'] ?>">Edit Permissions</a>
                    <?php if (!$r['is_system']): ?>
                    <form method="post" style="display:inline" onsubmit="return confirm('Delete the role \'<?= e($r['name']) ?>\'?')">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                        <button class="btn small danger" type="submit">Delete</button>
                    </form>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endwhile; ?>
        </table>
    </div>
</div>
</body>
</html>
