<?php
// users.php - Create accounts, assign roles, activate/deactivate, trigger
// password reset emails. Requires the users.manage permission.
include 'db.php';
include 'auth.php';
require_permission('users.manage');

$errors = [];
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $role_id = (int)($_POST['role_id'] ?? 0);

        if ($name === '' || $email === '') $errors[] = 'Name and email are required.';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Enter a valid email address.';
        $policy_error = password_policy_error($password);
        if ($policy_error) $errors[] = $policy_error;
        if (!$role_id) $errors[] = 'Choose a role.';

        if (!$errors) {
            $stmt = mysqli_prepare($conn, "SELECT id FROM users WHERE email = ?");
            mysqli_stmt_bind_param($stmt, 's', $email);
            mysqli_stmt_execute($stmt);
            if (mysqli_stmt_get_result($stmt)->num_rows > 0) {
                $errors[] = 'A user with that email already exists.';
            }
        }

        if (!$errors) {
            $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
            $stmt = mysqli_prepare($conn, "INSERT INTO users (name, email, password_hash, role_id, must_change_password) VALUES (?,?,?,?,1)");
            mysqli_stmt_bind_param($stmt, 'sssi', $name, $email, $hash, $role_id);
            mysqli_stmt_execute($stmt);
            log_audit($conn, 'user_created', "Created $email");
            $success = "Account created for $name. They'll be asked to set their own password on first login.";
        }
    } elseif ($action === 'toggle_active') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id !== (int)current_user()['id']) {
            $stmt = mysqli_prepare($conn, "UPDATE users SET active = 1 - active WHERE id = ?");
            mysqli_stmt_bind_param($stmt, 'i', $id);
            mysqli_stmt_execute($stmt);
            log_audit($conn, 'user_activation_toggled', "User id $id");
        } else {
            $errors[] = "You can't deactivate your own account.";
        }
    } elseif ($action === 'change_role') {
        $id = (int)($_POST['id'] ?? 0);
        $role_id = (int)($_POST['role_id'] ?? 0);
        if ($id === (int)current_user()['id']) {
            $errors[] = "You can't change your own role.";
        } elseif ($role_id) {
            $stmt = mysqli_prepare($conn, "UPDATE users SET role_id = ? WHERE id = ?");
            mysqli_stmt_bind_param($stmt, 'ii', $role_id, $id);
            mysqli_stmt_execute($stmt);
            log_audit($conn, 'user_role_changed', "User id $id -> role id $role_id");
            $success = 'Role updated.';
        }
    } elseif ($action === 'send_reset') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = mysqli_prepare($conn, "SELECT id, name, email FROM users WHERE id = ? AND active = 1");
        mysqli_stmt_bind_param($stmt, 'i', $id);
        mysqli_stmt_execute($stmt);
        $target = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        if ($target) {
            $raw_token = create_reset_token($conn, $target['id'], 60);
            $base = (!empty($_SERVER['HTTPS']) ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST']
                . rtrim(str_replace('\\', '/', dirname($_SERVER['PHP_SELF'])), '/');
            $link = $base . '/reset-password.php?token=' . urlencode($raw_token);
            $html = "<p>Hello " . e($target['name']) . ",</p>"
                . "<p>An administrator triggered a password reset for your Invoice System account. This link is valid for 1 hour:</p>"
                . "<p><a href=\"" . e($link) . "\">" . e($link) . "</a></p>";
            send_email($conn, $target['email'], 'Reset your Invoice System password', $html);
            log_audit($conn, 'admin_triggered_reset', "For user id {$target['id']}");
            $success = "Reset link sent to {$target['email']} (if email sending is configured in Settings).";
        }
    }
}

$users = mysqli_query($conn, "
    SELECT u.*, r.name AS role_name FROM users u
    JOIN roles r ON r.id = u.role_id
    ORDER BY u.name");
$roles = mysqli_query($conn, "SELECT id, name FROM roles WHERE deleted = 0 ORDER BY name");
$roles_list = [];
while ($r = mysqli_fetch_assoc($roles)) $roles_list[] = $r;
?>
<?php if (!isset($settings)) $settings = get_settings($conn); ?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Users - Invoice System</title>
    <link rel="stylesheet" href="style.css?v=<?= css_version() ?>">
    <?= theme_style_tag($settings) ?>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="container">
    <div class="topbar">
        <h1>Users</h1>
        <?php if (has_permission('roles.manage')): ?><a class="btn secondary" href="roles.php">Manage Roles</a><?php endif; ?>
    </div>

    <?php foreach ($errors as $err): ?>
        <div class="card" style="border-left:4px solid #dc2626;color:#991b1b"><?= e($err) ?></div>
    <?php endforeach; ?>
    <?php if ($success): ?>
        <div class="card" style="border-left:4px solid #16a34a;color:#166534"><?= e($success) ?></div>
    <?php endif; ?>

    <div class="card">
        <h2 style="font-size:18px;margin-top:0">Add Account</h2>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create">
            <div class="row">
                <div><label>Name *</label><input type="text" name="name" required></div>
                <div><label>Email *</label><input type="email" name="email" required></div>
            </div>
            <div class="row">
                <div>
                    <label>Temporary Password *</label>
                    <input type="password" name="password" minlength="10" required autocomplete="new-password">
                    <p class="muted">At least 10 characters, 3 of: lowercase/uppercase/numbers/symbols. They'll be forced to change it on first login.</p>
                </div>
                <div>
                    <label>Role</label>
                    <select name="role_id" required>
                        <option value="">-- choose role --</option>
                        <?php foreach ($roles_list as $r): ?>
                        <option value="<?= (int)$r['id'] ?>"><?= e($r['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <br>
            <button class="btn" type="submit">Create Account</button>
        </form>
    </div>

    <div class="card">
        <table>
            <tr><th>Name</th><th>Email</th><th>Role</th><th>Status</th><th>Last Login</th><th></th></tr>
            <?php while ($u = mysqli_fetch_assoc($users)): $isMe = $u['id'] == current_user()['id']; ?>
            <tr>
                <td><?= e($u['name']) ?><?= $isMe ? ' <span class="muted">(you)</span>' : '' ?></td>
                <td><?= e($u['email']) ?></td>
                <td>
                    <?php if (!$isMe): ?>
                    <form method="post" style="display:inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="change_role">
                        <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                        <select name="role_id" data-original="<?= (int)$u['role_id'] ?>" onchange="confirmRoleChange(this)" style="width:auto;display:inline-block;padding:4px 6px">
                            <?php foreach ($roles_list as $r): ?>
                            <option value="<?= (int)$r['id'] ?>" <?= $r['id'] == $u['role_id'] ? 'selected' : '' ?>><?= e($r['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                    <?php else: ?>
                        <?= e($u['role_name']) ?>
                    <?php endif; ?>
                </td>
                <td>
                    <span class="badge <?= $u['active'] ? 'paid' : 'overdue' ?>"><?= $u['active'] ? 'Active' : 'Disabled' ?></span>
                    <?php if ($u['locked_until'] && $u['locked_until'] > date('Y-m-d H:i:s')): ?>
                        <span class="badge unpaid">Locked</span>
                    <?php endif; ?>
                </td>
                <td class="muted"><?= $u['last_login_at'] ? e($u['last_login_at']) : 'Never' ?></td>
                <td>
                    <div class="action-buttons">
                        <a class="btn small secondary" href="profile.php?id=<?= (int)$u['id'] ?>">Preview</a>
                        <?php if (!$isMe): ?>
                        <form method="post" onsubmit="return confirm('<?= $u['active'] ? 'Disable' : 'Enable' ?> this account?')">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="toggle_active">
                            <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                            <button class="btn small secondary" type="submit"><?= $u['active'] ? 'Disable' : 'Enable' ?></button>
                        </form>
                        <?php endif; ?>
                        <form method="post" onsubmit="return confirm('Send a password reset link to <?= e($u['email']) ?>?')">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="send_reset">
                            <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                            <button class="btn small" type="submit">Send Reset Link</button>
                        </form>
                    </div>
                </td>
            </tr>
            <?php endwhile; ?>
        </table>
    </div>
</div>
<script>
// Confirms before a role change actually submits - roles control real
// permissions, so a stray/misclicked option shouldn't silently take effect.
// Declining resets the dropdown back to whatever it was before, rather
// than leaving it showing a role that was never actually saved.
function confirmRoleChange(select) {
    var newRole = select.options[select.selectedIndex].text;
    if (confirm('Change this user\'s role to "' + newRole + '"?')) {
        select.form.submit();
    } else {
        select.value = select.getAttribute('data-original');
    }
}
</script>
</body>
</html>
