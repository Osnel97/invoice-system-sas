<?php
// change-password.php - Self-service password change. Also the page
// everyone is redirected to when must_change_password is set (new accounts
// and after a password reset), so this page must NOT require any other
// permission beyond being logged in.
include 'db.php';
include 'auth.php';

$forced = !empty($_GET['forced']);
$errors = [];
$success = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $current = $_POST['current_password'] ?? '';
    $new = $_POST['new_password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';

    $stmt = mysqli_prepare($conn, "SELECT password_hash FROM users WHERE id = ?");
    mysqli_stmt_bind_param($stmt, 'i', $_SESSION['user_id']);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

    if (!$row || !password_verify($current, $row['password_hash'])) {
        $errors[] = 'Your current password is incorrect.';
    }
    if ($new !== $confirm) {
        $errors[] = "New password and confirmation don't match.";
    }
    $policy_error = password_policy_error($new);
    if ($policy_error) $errors[] = $policy_error;

    if (!$errors) {
        $hash = password_hash($new, PASSWORD_BCRYPT, ['cost' => 12]);
        $stmt = mysqli_prepare($conn, "UPDATE users SET password_hash = ?, must_change_password = 0, password_changed_at = NOW() WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'si', $hash, $_SESSION['user_id']);
        mysqli_stmt_execute($stmt);

        log_audit($conn, 'password_changed', 'Self-service change', $_SESSION['user_id']);

        session_regenerate_id(true);
        $_SESSION['must_change_password'] = false;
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
    <title>Change Password - Invoice System</title>
    <link rel="stylesheet" href="style.css?v=<?= css_version() ?>">
    <?= theme_style_tag($settings) ?>
</head>
<body>
<?php if (!$forced) include 'nav.php'; ?>
<div class="container" style="max-width:460px">
    <h1>Change Password</h1>

    <?php if ($forced && !$success): ?>
        <div class="card" style="border-left:4px solid #1e40af;color:#1e3a8a">You must set a new password before continuing.</div>
    <?php endif; ?>

    <?php if ($success): ?>
        <div class="card">
            <p style="color:#166534">Your password has been changed.</p>
            <a class="btn" href="index.php">Continue to Dashboard</a>
        </div>
    <?php else: ?>
        <?php foreach ($errors as $err): ?>
            <div class="card" style="border-left:4px solid #dc2626;color:#991b1b"><?= e($err) ?></div>
        <?php endforeach; ?>

        <div class="card">
            <form method="post">
                <?= csrf_field() ?>
                <label>Current Password</label>
                <input type="password" name="current_password" required autocomplete="current-password">

                <label>New Password</label>
                <input type="password" name="new_password" required autocomplete="new-password" minlength="10">
                <p class="muted">At least 10 characters, with at least 3 of: lowercase, uppercase, numbers, symbols.</p>

                <label>Confirm New Password</label>
                <input type="password" name="confirm_password" required autocomplete="new-password">

                <br><br>
                <button class="btn" type="submit">Change Password</button>
                <?php if (!$forced): ?><a class="btn secondary" href="index.php">Cancel</a><?php endif; ?>
            </form>
        </div>
    <?php endif; ?>
</div>
</body>
</html>
