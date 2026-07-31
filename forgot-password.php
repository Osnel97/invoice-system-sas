<?php
// forgot-password.php - Request a password reset email. Available to admins
// and regular users alike (everyone resets their own password the same way).
// Always shows the same message regardless of whether the email exists -
// this prevents an attacker from using this form to discover valid accounts.
include 'db.php';

$submitted = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    // Light throttle: at most one request every 30 seconds per browser session
    $last = $_SESSION['last_reset_request'] ?? 0;
    if (time() - $last < 30) {
        $submitted = true; // pretend it worked, don't reveal the throttle
    } else {
        $_SESSION['last_reset_request'] = time();
        $email = trim($_POST['email'] ?? '');

        $stmt = mysqli_prepare($conn, "SELECT id, name FROM users WHERE email = ? AND active = 1");
        mysqli_stmt_bind_param($stmt, 's', $email);
        mysqli_stmt_execute($stmt);
        $user = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

        if ($user) {
            $raw_token = create_reset_token($conn, $user['id'], 60);
            $base = (!empty($_SERVER['HTTPS']) ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST']
                . rtrim(str_replace('\\', '/', dirname($_SERVER['PHP_SELF'])), '/');
            $link = $base . '/reset-password.php?token=' . urlencode($raw_token);

            $html = "<p>Hello " . e($user['name']) . ",</p>"
                . "<p>We received a request to reset your Invoice System password. This link is valid for 1 hour:</p>"
                . "<p><a href=\"" . e($link) . "\">" . e($link) . "</a></p>"
                . "<p>If you didn't request this, you can safely ignore this email - your password will not change.</p>";
            send_email($conn, $email, 'Reset your Invoice System password', $html);
            log_audit($conn, 'password_reset_requested', '', $user['id'], $email);
        } else {
            log_audit($conn, 'password_reset_unknown_email', '', null, $email);
        }
        $submitted = true;
    }
}
?>
<?php if (!isset($settings)) $settings = get_settings($conn); ?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Forgot Password - Invoice System</title>
    <link rel="stylesheet" href="style.css?v=<?= css_version() ?>">
    <?= theme_style_tag($settings) ?>
</head>
<body>
<div class="auth-wrap">
    <div class="auth-card">
        <h1 style="font-size:20px;text-align:center">Forgot Password</h1>

        <?php if ($submitted): ?>
            <p style="color:#166534">If an account exists with that email, a reset link has been sent. Check your inbox (and spam folder).</p>
            <p style="text-align:center"><a href="login.php">&larr; Back to sign in</a></p>
        <?php else: ?>
            <p class="muted">Enter your account email and we'll send you a link to reset your password.</p>
            <form method="post">
                <?= csrf_field() ?>
                <label>Email</label>
                <input type="email" name="email" required autofocus>
                <br><br>
                <button class="btn" type="submit" style="width:100%">Send Reset Link</button>
            </form>
            <p class="muted" style="text-align:center;margin-top:14px"><a href="login.php">&larr; Back to sign in</a></p>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
