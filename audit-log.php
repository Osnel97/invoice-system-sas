<?php
// audit-log.php - Security audit log viewer (OWASP A09: Security Logging
// and Monitoring). Read-only - every state-changing action in the app calls
// log_audit() at the point it happens; this page just displays the trail.
include 'db.php';
include 'auth.php';
require_permission('audit.view');

$page = max(1, (int)($_GET['page'] ?? 1));
$per_page = 50;
$offset = ($page - 1) * $per_page;

$search = trim($_GET['q'] ?? '');
$where = '';
$params = [];
$types = '';
if ($search !== '') {
    $where = "WHERE action LIKE ? OR user_email LIKE ? OR details LIKE ? OR ip_address LIKE ?";
    $like = "%$search%";
    $params = [$like, $like, $like, $like];
    $types = 'ssss';
}

$count_sql = "SELECT COUNT(*) c FROM audit_log $where";
$stmt = mysqli_prepare($conn, $count_sql);
if ($params) mysqli_stmt_bind_param($stmt, $types, ...$params);
mysqli_stmt_execute($stmt);
$total = (int)mysqli_fetch_assoc(mysqli_stmt_get_result($stmt))['c'];
$total_pages = max(1, ceil($total / $per_page));

$sql = "SELECT * FROM audit_log $where ORDER BY id DESC LIMIT ? OFFSET ?";
$stmt = mysqli_prepare($conn, $sql);
$all_params = array_merge($params, [$per_page, $offset]);
$all_types = $types . 'ii';
mysqli_stmt_bind_param($stmt, $all_types, ...$all_params);
mysqli_stmt_execute($stmt);
$rows = mysqli_stmt_get_result($stmt);
?>
<?php if (!isset($settings)) $settings = get_settings($conn); ?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Audit Log - Invoice System</title>
    <link rel="stylesheet" href="style.css?v=<?= css_version() ?>">
    <?= theme_style_tag($settings) ?>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="container">
    <h1>Security Audit Log</h1>
    <p class="muted">Every login, permission denial, and state-changing action is recorded here for security review.</p>

    <div class="card">
        <form method="get" style="display:flex;gap:10px;margin-bottom:14px">
            <input type="text" name="q" placeholder="Search action, email, IP, details..." value="<?= e($search) ?>">
            <button class="btn secondary" type="submit">Search</button>
            <?php if ($search): ?><a class="btn secondary" href="audit-log.php">Clear</a><?php endif; ?>
        </form>

        <table>
            <tr><th>When</th><th>User</th><th>Action</th><th>Details</th><th>IP</th></tr>
            <?php $any = false; while ($r = mysqli_fetch_assoc($rows)): $any = true; ?>
            <tr>
                <td class="muted"><?= e($r['created_at']) ?></td>
                <td><?= e($r['user_email'] ?: '-') ?></td>
                <td><span class="badge unpaid"><?= e($r['action']) ?></span></td>
                <td class="muted"><?= e($r['details']) ?></td>
                <td class="muted"><?= e($r['ip_address']) ?></td>
            </tr>
            <?php endwhile; if (!$any): ?>
            <tr><td colspan="5" class="muted">No audit entries found.</td></tr>
            <?php endif; ?>
        </table>

        <?php if ($total_pages > 1): ?>
        <div class="topbar" style="margin-top:14px">
            <span class="muted">Page <?= $page ?> of <?= $total_pages ?> (<?= $total ?> entries)</span>
            <div>
                <?php if ($page > 1): ?><a class="btn small secondary" href="?page=<?= $page - 1 ?>&q=<?= urlencode($search) ?>">&larr; Newer</a><?php endif; ?>
                <?php if ($page < $total_pages): ?><a class="btn small secondary" href="?page=<?= $page + 1 ?>&q=<?= urlencode($search) ?>">Older &rarr;</a><?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
