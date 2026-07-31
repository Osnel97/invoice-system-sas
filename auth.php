<?php
// auth.php - Include this AFTER db.php on every page that requires login.
// Redirects to login.php if nobody is signed in. Provides current_user(),
// has_permission()/require_permission() - every backend endpoint and every
// nav link/button in the app is gated through these, based on the signed-in
// user's role and that role's granted permissions (set in Settings -> Roles).

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

// A forced password change (new account, or after a reset) blocks every
// other page until it's done.
$__page = basename($_SERVER['PHP_SELF']);
if (!empty($_SESSION['must_change_password']) && !in_array($__page, ['change-password.php', 'logout.php'], true)) {
    header('Location: change-password.php?forced=1');
    exit;
}

// Re-check on every request that the account is still active and its role
// still exists. Without this, deactivating a user (or deleting their role)
// wouldn't take effect until their session naturally expired - a stale
// session could keep working for up to session_timeout_minutes. (OWASP A01)
$__stmt = mysqli_prepare($conn, "SELECT active FROM users WHERE id = ? AND role_id IS NOT NULL");
mysqli_stmt_bind_param($__stmt, 'i', $_SESSION['user_id']);
mysqli_stmt_execute($__stmt);
$__row = mysqli_fetch_assoc(mysqli_stmt_get_result($__stmt));
if (!$__row || !$__row['active']) {
    $_SESSION = [];
    session_destroy();
    header('Location: login.php');
    exit;
}
unset($__stmt, $__row);

function current_user() {
    return [
        'id' => $_SESSION['user_id'],
        'name' => $_SESSION['user_name'],
        'email' => $_SESSION['user_email'],
        'role_id' => $_SESSION['role_id'] ?? null,
        'role_name' => $_SESSION['role_name'] ?? '',
    ];
}

// Permissions are looked up fresh from the database on every page load
// (not cached in the session) so that a role/permission change made by an
// admin takes effect for already-logged-in users on their very next click.
function user_permissions() {
    global $conn;
    static $perms = null;
    if ($perms !== null) return $perms;

    $role_id = $_SESSION['role_id'] ?? 0;
    $stmt = mysqli_prepare($conn, "
        SELECT p.perm_key FROM role_permissions rp
        JOIN permissions p ON p.id = rp.permission_id
        WHERE rp.role_id = ?");
    mysqli_stmt_bind_param($stmt, 'i', $role_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $perms = [];
    while ($row = mysqli_fetch_assoc($res)) $perms[] = $row['perm_key'];
    return $perms;
}

function has_permission($key) {
    return in_array($key, user_permissions(), true);
}

// Call at the top of any page/endpoint that requires a specific permission.
function require_permission($key) {
    if (!has_permission($key)) {
        global $conn;
        log_audit($conn, 'access_denied', "Missing permission: $key on " . ($_SERVER['PHP_SELF'] ?? ''));
        http_response_code(403);
        die('<div style="font-family:sans-serif;max-width:520px;margin:60px auto;text-align:center;color:#334155">'
            . '<h2>Access Denied</h2><p>Your role does not have permission to do that.</p>'
            . '<p><a href="index.php">Back to dashboard</a></p></div>');
    }
}
?>
