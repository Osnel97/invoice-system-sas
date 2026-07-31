<?php
// nav.php - shared navigation bar. Included by every page (after auth.php).
// Every link is gated by has_permission() - if your role can't use a
// feature, its nav link doesn't even appear.
$current = basename($_SERVER['PHP_SELF']);
function navlink($file, $label, $current, $alsoActiveFor = []) {
    $active = ($file === $current || in_array($current, $alsoActiveFor)) ? 'class="active"' : '';
    echo "<a href=\"$file\" $active>$label</a>";
}
$me = current_user();
$settings_for_nav = get_settings($conn);
?>
<nav>
    <span class="brand">
        <?php if (!empty($settings_for_nav['logo_path'])): ?>
            <img src="<?= e($settings_for_nav['logo_path']) ?>" alt="" style="height:22px;vertical-align:middle;margin-right:6px">
        <?php endif; ?>
        <?= e($settings_for_nav['company_name'] ?: 'Invoice System') ?>
    </span>
    <button type="button" class="nav-toggle" onclick="document.getElementById('navLinks').classList.toggle('open')" aria-label="Toggle menu">☰</button>
    <div class="nav-links" id="navLinks">
        <?php
        if (has_permission('dashboard.view')) navlink('index.php', 'Dashboard', $current);
        if (has_permission('invoices.view')) navlink('invoices.php', 'Invoices', $current, ['view.php', 'create.php', 'edit.php']);
        if (has_permission('quotations.view')) navlink('quotations.php', 'Quotations', $current, ['create-quotation.php', 'quotation-view.php']);
        if (has_permission('sales.view')) navlink('projects.php', 'Projects', $current, ['project.php', 'new-project.php', 'create-milestone-invoice.php', 'release-retention.php']);
        if (has_permission('customers.view')) navlink('customers.php', 'Customers', $current, ['customer.php']);
        if (has_permission('users.view') || has_permission('users.manage')) navlink('users.php', 'Users', $current);
        if (has_permission('roles.manage')) navlink('roles.php', 'Roles', $current, ['role-edit.php']);
        if (has_permission('audit.view')) navlink('audit-log.php', 'Audit Log', $current);
        if (has_permission('settings.manage')) navlink('settings.php', 'Settings', $current);
        ?>
        <div class="nav-right">
            <a href="profile.php" class="nav-profile" title="View your profile">
                👤 <?= e($me['name']) ?> (<?= e($me['role_name']) ?>)
            </a>
            <a href="change-password.php">Change Password</a>
            <a href="logout.php">Logout</a>
        </div>
    </div>
</nav>
