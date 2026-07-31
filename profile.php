<?php
// profile.php - A user's full profile: identity, role, the permissions
// that role grants, and (if visible) their recent activity.
// Viewing your OWN profile only requires being logged in (auth.php already
// enforces that for every page). Viewing someone ELSE's profile requires
// users.view or users.manage - same bar as being able to see them in the
// Users list at all.
include 'db.php';
include 'auth.php';

$me = current_user();
$id = (int)($_GET['id'] ?? $me['id']);
$is_self = ($id === (int)$me['id']);

if (!$is_self && !has_permission('users.view') && !has_permission('users.manage')) {
    log_audit($conn, 'access_denied', "Missing permission: users.view/users.manage on profile.php (id=$id)");
    http_response_code(403);
    die('<div style="font-family:sans-serif;max-width:520px;margin:60px auto;text-align:center;color:#334155">'
        . '<h2>Access Denied</h2><p>Your role does not have permission to view other users\' profiles.</p>'
        . '<p><a href="index.php">Back to dashboard</a></p></div>');
}

$stmt = mysqli_prepare($conn, "
    SELECT u.*, r.id AS role_id, r.name AS role_name, r.description AS role_description
    FROM users u JOIN roles r ON r.id = u.role_id
    WHERE u.id = ?");
mysqli_stmt_bind_param($stmt, 'i', $id);
mysqli_stmt_execute($stmt);
$user = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
if (!$user) die('User not found. <a href="users.php">Back</a>');

$stmt = mysqli_prepare($conn, "
    SELECT p.* FROM permissions p
    JOIN role_permissions rp ON rp.permission_id = p.id
    WHERE rp.role_id = ?
    ORDER BY p.category, p.label");
mysqli_stmt_bind_param($stmt, 'i', $user['role_id']);
mysqli_stmt_execute($stmt);
$by_category = [];
$res = mysqli_stmt_get_result($stmt);
while ($p = mysqli_fetch_assoc($res)) $by_category[$p['category']][] = $p;

// Recent activity: only shown if you're looking at your own profile (you
// can always see your own actions) or you already have audit.view - this
// page doesn't grant any visibility audit.view wouldn't already give.
$activity = [];
if ($is_self || has_permission('audit.view')) {
    $stmt = mysqli_prepare($conn, "SELECT * FROM audit_log WHERE user_id = ? ORDER BY id DESC LIMIT 10");
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($res)) $activity[] = $row;
}
?>
<?php if (!isset($settings)) $settings = get_settings($conn); ?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($user['name']) ?> - Profile</title>
    <link rel="stylesheet" href="style.css?v=<?= css_version() ?>">
    <?= theme_style_tag($settings) ?>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="container">
    <div class="topbar">
        <h1><?= e($user['name']) ?><?= $is_self ? ' <span class="muted" style="font-size:15px;font-weight:normal">(you)</span>' : '' ?></h1>
        <?php if (!$is_self && has_permission('users.manage')): ?><a class="btn secondary" href="users.php">&larr; Back to Users</a><?php endif; ?>
    </div>

    <div class="card">
        <div class="row">
            <div>
                <div class="muted" style="text-transform:uppercase;font-size:12px">Email</div>
                <div><?= e($user['email']) ?></div>
            </div>
            <div>
                <div class="muted" style="text-transform:uppercase;font-size:12px">Role</div>
                <div><?= e($user['role_name']) ?><?php if ($user['role_description']): ?> <span class="muted">- <?= e($user['role_description']) ?></span><?php endif; ?></div>
            </div>
            <div>
                <div class="muted" style="text-transform:uppercase;font-size:12px">Status</div>
                <div>
                    <span class="badge <?= $user['active'] ? 'paid' : 'overdue' ?>"><?= $user['active'] ? 'Active' : 'Disabled' ?></span>
                    <?php if ($user['locked_until'] && $user['locked_until'] > date('Y-m-d H:i:s')): ?><span class="badge unpaid">Locked</span><?php endif; ?>
                </div>
            </div>
        </div>
        <br>
        <div class="row">
            <div>
                <div class="muted" style="text-transform:uppercase;font-size:12px">Member Since</div>
                <div><?= e(date('M j, Y', strtotime($user['created_at']))) ?></div>
            </div>
            <div>
                <div class="muted" style="text-transform:uppercase;font-size:12px">Last Login</div>
                <div><?= $user['last_login_at'] ? e(date('M j, Y g:i A', strtotime($user['last_login_at']))) : 'Never' ?><?php if ($user['last_login_ip']): ?> <span class="muted">(<?= e($user['last_login_ip']) ?>)</span><?php endif; ?></div>
            </div>
            <div>
                <?php if ($is_self): ?>
                <a class="btn small secondary" href="change-password.php">Change Password</a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="card">
        <h2 style="font-size:18px;margin-top:0">Permissions</h2>
        <p class="muted">Everything <?= $is_self ? 'you can' : e($user['name']) . ' can' ?> do, granted via the <?= e($user['role_name']) ?> role.</p>
        <?php if (!$by_category): ?>
            <p class="muted">No permissions granted.</p>
        <?php endif; ?>
        <?php foreach ($by_category as $category => $perms): ?>
            <h3 style="font-size:13px;text-transform:uppercase;color:#64748b;margin:16px 0 6px"><?= e($category) ?></h3>
            <div class="row" style="flex-wrap:wrap">
                <?php foreach ($perms as $p): ?>
                <span class="badge paid" style="font-weight:normal"><?= e($p['label']) ?></span>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
    </div>

    <?php if ($activity): ?>
    <div class="card">
        <h2 style="font-size:18px;margin-top:0">Recent Activity</h2>
        <table>
            <tr><th>When</th><th>Action</th><th>Details</th></tr>
            <?php foreach ($activity as $a): ?>
            <tr>
                <td class="muted"><?= e($a['created_at']) ?></td>
                <td><span class="badge unpaid"><?= e($a['action']) ?></span></td>
                <td class="muted"><?= e($a['details']) ?></td>
            </tr>
            <?php endforeach; ?>
        </table>
        <?php if (has_permission('audit.view')): ?>
        <p style="margin-top:10px"><a href="audit-log.php?q=<?= urlencode($user['email']) ?>">View full history in Audit Log &rarr;</a></p>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>
</body>
</html>
