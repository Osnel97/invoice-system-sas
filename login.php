<?php
// login.php - Sign in page.
// There is no "create the first admin account" flow here anymore - the
// first login is always seeded directly in the database (see
// insert-admin.sql). An unauthenticated account-creation screen is a
// security liability, so it's been removed entirely.
include 'db.php';

if (!empty($_SESSION['user_id'])) {
    header('Location: index.php');
    exit;
}

$error = '';
if (!empty($_GET['timeout'])) $error = 'You were signed out after a period of inactivity. Please sign in again.';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    $stmt = mysqli_prepare($conn, "
        SELECT u.*, r.name AS role_name FROM users u
        JOIN roles r ON r.id = u.role_id
        WHERE u.email = ?");
    mysqli_stmt_bind_param($stmt, 's', $email);
    mysqli_stmt_execute($stmt);
    $user = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

    if ($user && $user['locked_until'] && $user['locked_until'] > date('Y-m-d H:i:s')) {
        $error = 'Too many failed attempts. This account is temporarily locked - please try again in a few minutes, or use "Forgot password".';
        log_audit($conn, 'login_blocked_locked', '', $user['id'], $email);
    } elseif (!$user || !$user['active']) {
        // Same generic message whether the account doesn't exist or is deactivated -
        // don't let an attacker distinguish the two.
        $error = 'Incorrect email or password.';
        if ($user) log_audit($conn, 'login_failed_inactive', '', $user['id'], $email);
        else log_audit($conn, 'login_failed_unknown_email', '', null, $email);
    } elseif (!password_verify($password, $user['password_hash'])) {
        $error = 'Incorrect email or password.';
        record_failed_login($conn, $user['id']);
        log_audit($conn, 'login_failed_bad_password', '', $user['id'], $email);
    } else {
        // Success
        session_regenerate_id(true);
        unset($_SESSION['csrf_token']); // rotate CSRF token on privilege change too
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['user_name'] = $user['name'];
        $_SESSION['user_email'] = $user['email'];
        $_SESSION['role_id'] = $user['role_id'];
        $_SESSION['role_name'] = $user['role_name'];
        $_SESSION['must_change_password'] = (bool)$user['must_change_password'];
        $_SESSION['last_activity'] = time();

        record_successful_login($conn, $user['id']);
        log_audit($conn, 'login_success', '', $user['id'], $email);

        header('Location: index.php');
        exit;
    }

    // Account lockout (in security.php) only throttles repeated attempts
    // against ONE account. It does nothing to stop someone trying many
    // different emails from the same IP. That's a server-level job, not an
    // application one - this writes a plain-text line a tool like fail2ban
    // can watch, so the IP itself gets banned after too many failures
    // regardless of which account it's aimed at. See the deployment guide
    // for the matching fail2ban filter/jail.
    if ($error) {
        log_failed_login_attempt($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    }
}
?>
<?php if (!isset($settings)) $settings = get_settings($conn); ?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign In - Invoice System</title>
    <link rel="stylesheet" href="style.css?v=<?= css_version() ?>">
    <?= theme_style_tag($settings) ?>
</head>
<body>
<div class="auth-wrap">
    <div class="auth-card">
        <?php if (!empty($settings['logo_path'])): ?>
            <img src="<?= e($settings['logo_path']) ?>" alt="" style="max-height:48px;display:block;margin:0 auto 12px">
        <?php endif; ?>
        <h1 style="font-size:20px;text-align:center"><?= e($settings['company_name'] ?: 'Invoice System') ?></h1>

        <?php if ($error): ?>
            <div style="border-left:4px solid #dc2626;color:#991b1b;padding:8px 12px;margin-bottom:10px;border-radius:6px;background:#fef2f2"><?= e($error) ?></div>
        <?php endif; ?>

        <form method="post">
            <?= csrf_field() ?>
            <label>Email</label>
            <input type="email" name="email" required autofocus autocomplete="username">

            <label>Password</label>
            <div class="pw-wrap">
                <input type="password" name="password" id="loginPassword" required autocomplete="current-password">
                <button type="button" class="pw-toggle" onclick="toggleLoginPassword(this)" aria-label="Show password" title="Show password">👁</button>
            </div>

            <br>
            <button class="btn" type="submit" style="width:100%">Sign In</button>
        </form>
        <script>
        function toggleLoginPassword(btn) {
            const input = document.getElementById('loginPassword');
            const showing = input.type === 'text';
            input.type = showing ? 'password' : 'text';
            btn.textContent = showing ? '👁' : '🙈';
            btn.title = showing ? 'Show password' : 'Hide password';
        }
        </script>
        <p class="muted" style="text-align:center;margin-top:14px"><a href="forgot-password.php">Forgot your password?</a></p>
    </div>
</div>
</body>
</html>
