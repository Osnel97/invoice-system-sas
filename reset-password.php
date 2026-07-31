<?php
// reset-password.php - Consumes a password reset token (from the emailed
// link) and lets the user set a new password.
include 'db.php';

$token = $_GET['token'] ?? $_POST['token'] ?? '';
$token_row = $token ? verify_reset_token($conn, $token) : null;
$errors = [];
$success = false;

if (!$token_row) {
    // Invalid, already used, or expired
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $new = $_POST['new_password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';

    if ($new !== $confirm) $errors[] = "New password and confirmation don't match.";
    $policy_error = password_policy_error($new);
    if ($policy_error) $errors[] = $policy_error;

    if (!$errors) {
        $hash = password_hash($new, PASSWORD_BCRYPT, ['cost' => 12]);
        $stmt = mysqli_prepare($conn, "
            UPDATE users SET password_hash = ?, must_change_password = 0, password_changed_at = NOW(),
                failed_login_attempts = 0, locked_until = NULL
            WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'si', $hash, $token_row['user_id']);
        mysqli_stmt_execute($stmt);
        consume_reset_token($conn, $token_row['id']);
        log_audit($conn, 'password_reset_completed', '', $token_row['user_id']);
        $success = true;
    }
}
?>
<?php if (!isset($settings)) $settings = get_settings($conn); ?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Reset Password - Invoice System</title>
    <link rel="stylesheet" href="style.css?v=<?= css_version() ?>">
    <?= theme_style_tag($settings) ?>
</head>
<body>
<div class="auth-wrap">
    <div class="auth-card">
        <h1 style="font-size:20px;text-align:center">Reset Password</h1>

        <?php if ($success): ?>
            <p style="color:#166534">Your password has been reset. You can now sign in.</p>
            <p style="text-align:center"><a class="btn" href="login.php">Sign In</a></p>
        <?php elseif (!$token_row): ?>
            <p style="color:#991b1b">This reset link is invalid or has expired.</p>
            <p style="text-align:center"><a href="forgot-password.php">Request a new one</a></p>
        <?php else: ?>
            <?php foreach ($errors as $err): ?>
                <div style="border-left:4px solid #dc2626;color:#991b1b;padding:8px 12px;margin-bottom:10px"><?= e($err) ?></div>
            <?php endforeach; ?>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="token" value="<?= e($token) ?>">
                <label>New Password</label>
                <input type="password" name="new_password" required autocomplete="new-password" minlength="10">
                <p class="muted">At least 10 characters, with at least 3 of: lowercase, uppercase, numbers, symbols.</p>
                <label>Confirm New Password</label>
                <input type="password" name="confirm_password" required autocomplete="new-password">
                <br><br>
                <button class="btn" type="submit" style="width:100%">Reset Password</button>
            </form>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
