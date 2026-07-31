<?php
// settings.php - Company branding, tax/construction defaults, SMTP, theme
// colors, dynamic service types, stage templates, and dashboard widgets.
// Every mutating action requires the settings.manage permission (checked
// once for the whole page) and a valid CSRF token.
include 'db.php';
include 'auth.php';
require_permission('settings.manage');

$errors = [];
$success = '';
$settings = get_settings($conn);
$action = $_POST['action'] ?? $_GET['action'] ?? '';
$is_post = $_SERVER['REQUEST_METHOD'] === 'POST';

// Every action below changes state, so every one of them (POST or GET
// action link) must pass CSRF verification before touching the database.
if ($is_post || in_array($action, ['delete_service_type', 'delete_stage_template'], true)) {
    verify_csrf();
}

// ---------------------------------------------------------------------
// Action: save company details + logo
// ---------------------------------------------------------------------
if ($is_post && $action === 'company') {
    $company_name = trim($_POST['company_name'] ?? '');
    $company_address = trim($_POST['company_address'] ?? '');
    $company_phone = trim($_POST['company_phone'] ?? '');
    $company_email = trim($_POST['company_email'] ?? '');
    $default_tax_percent = (float)($_POST['default_tax_percent'] ?? 0);
    $default_retention_percent = (float)($_POST['default_retention_percent'] ?? 0);
    $tax_label = trim($_POST['tax_label'] ?? 'VAT') ?: 'VAT';
    $tin = trim($_POST['tin'] ?? '');
    $vrn = trim($_POST['vrn'] ?? '');

    if ($company_name === '') $errors[] = 'Company name is required.';

    $logo_path = $settings['logo_path']; // keep existing unless a new file is uploaded

    if (!empty($_FILES['logo']['name'])) {
        $file = $_FILES['logo'];

        if ($file['error'] !== UPLOAD_ERR_OK) {
            $errors[] = 'Logo upload failed. Please try again.';
        } elseif ($file['size'] > 2 * 1024 * 1024) {
            $errors[] = 'Logo must be smaller than 2MB.';
        } else {
            $info = @getimagesize($file['tmp_name']);
            $allowed = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp'];
            if (!$info || !isset($allowed[$info['mime']])) {
                $errors[] = 'Logo must be a PNG, JPG, GIF, or WEBP image.';
            } else {
                $ext = $allowed[$info['mime']];
                $new_path = 'uploads/company-logo.' . $ext;
                if ($logo_path && $logo_path !== $new_path && file_exists(__DIR__ . '/' . $logo_path)) {
                    @unlink(__DIR__ . '/' . $logo_path);
                }
                if (move_uploaded_file($file['tmp_name'], __DIR__ . '/' . $new_path)) {
                    $logo_path = $new_path;
                    // Shrink to a sane max size - a logo is only ever shown
                    // at ~200px tall, no need to store/serve a full-size photo.
                    compress_image_file(__DIR__ . '/' . $new_path, $info['mime'], 800);
                } else {
                    $errors[] = 'Could not save the uploaded logo.';
                }
            }
        }
    }

    if (!$errors) {
        $stmt = mysqli_prepare($conn, "
            UPDATE settings SET company_name=?, company_address=?, company_phone=?, company_email=?, logo_path=?,
                default_tax_percent=?, default_retention_percent=?, tax_label=?, tin=?, vrn=?
            WHERE id = 1");
        mysqli_stmt_bind_param($stmt, 'sssssddsss', $company_name, $company_address, $company_phone, $company_email, $logo_path,
            $default_tax_percent, $default_retention_percent, $tax_label, $tin, $vrn);
        mysqli_stmt_execute($stmt);
        $success = 'Company details saved.';
        log_audit($conn, 'settings.company_updated');
        $settings = get_settings($conn);
    }
}

// ---------------------------------------------------------------------
// Action: save theme colors
// ---------------------------------------------------------------------
if ($is_post && $action === 'theme') {
    $primary = $_POST['theme_primary_color'] ?? '#2563eb';
    $secondary = $_POST['theme_secondary_color'] ?? '#1e293b';
    if (!preg_match('/^#[0-9a-fA-F]{6}$/', $primary)) $errors[] = 'Primary color must be a valid hex color (e.g. #2563eb).';
    if (!preg_match('/^#[0-9a-fA-F]{6}$/', $secondary)) $errors[] = 'Secondary color must be a valid hex color.';
    if (!$errors) {
        $stmt = mysqli_prepare($conn, "UPDATE settings SET theme_primary_color=?, theme_secondary_color=? WHERE id=1");
        mysqli_stmt_bind_param($stmt, 'ss', $primary, $secondary);
        mysqli_stmt_execute($stmt);
        $success = 'Theme colors saved.';
        log_audit($conn, 'settings.theme_updated');
        $settings = get_settings($conn);
    }
}

// ---------------------------------------------------------------------
// Action: save SMTP (email) settings
// ---------------------------------------------------------------------
if ($is_post && $action === 'smtp') {
    $smtp_host = trim($_POST['smtp_host'] ?? '');
    $smtp_port = (int)($_POST['smtp_port'] ?? 587);
    $smtp_encryption = in_array($_POST['smtp_encryption'] ?? '', ['none', 'ssl', 'tls'], true) ? $_POST['smtp_encryption'] : 'tls';
    $smtp_username = trim($_POST['smtp_username'] ?? '');
    $smtp_from_email = trim($_POST['smtp_from_email'] ?? '');
    $smtp_from_name = trim($_POST['smtp_from_name'] ?? '');
    // Password field: only overwrite if the admin typed a new one (the
    // current value is never echoed back into the input for security).
    // $settings['smtp_password'] here is already decrypted (get_settings()
    // does that transparently) - re-encrypt before it goes back to the
    // database so it's never stored in plaintext.
    $smtp_password = $settings['smtp_password'];
    if (trim($_POST['smtp_password'] ?? '') !== '') {
        $smtp_password = trim($_POST['smtp_password']);
    }
    $smtp_password_enc = encrypt_secret($smtp_password);

    $stmt = mysqli_prepare($conn, "
        UPDATE settings SET smtp_host=?, smtp_port=?, smtp_encryption=?, smtp_username=?, smtp_password=?, smtp_from_email=?, smtp_from_name=?
        WHERE id=1");
    mysqli_stmt_bind_param($stmt, 'sisssss', $smtp_host, $smtp_port, $smtp_encryption, $smtp_username, $smtp_password_enc, $smtp_from_email, $smtp_from_name);
    mysqli_stmt_execute($stmt);
    $success = 'Email (SMTP) settings saved.';
    log_audit($conn, 'settings.smtp_updated');
    $settings = get_settings($conn);
}

// ---------------------------------------------------------------------
// Action: save dashboard widget selection
// ---------------------------------------------------------------------
$all_widgets = [
    'outstanding' => 'Outstanding balance', 'unpaid' => 'Unpaid count', 'partial' => 'Partial count',
    'overdue' => 'Overdue count', 'paid' => 'Paid count', 'active_projects' => 'Active projects',
    'completed_projects' => 'Completed projects', 'retention_held' => 'Retention held',
];
if ($is_post && $action === 'dashboard_widgets') {
    $chosen = array_intersect($_POST['widgets'] ?? [], array_keys($all_widgets));
    $csv = implode(',', $chosen);
    $stmt = mysqli_prepare($conn, "UPDATE settings SET dashboard_widgets=? WHERE id=1");
    mysqli_stmt_bind_param($stmt, 's', $csv);
    mysqli_stmt_execute($stmt);
    $success = 'Dashboard widgets saved.';
    log_audit($conn, 'settings.dashboard_widgets_updated');
    $settings = get_settings($conn);
}

// ---------------------------------------------------------------------
// Action: service types (add / delete)
// ---------------------------------------------------------------------
if ($is_post && $action === 'add_service_type') {
    $name = trim($_POST['service_type_name'] ?? '');
    if ($name === '') {
        $errors[] = 'Enter a service type name.';
    } else {
        // name has a UNIQUE constraint, and a previously "deleted" (soft
        // delete) row with this name still physically exists - check for
        // it first. If found, revive it instead of trying to insert a
        // duplicate (which would either fail or, with INSERT IGNORE,
        // silently do nothing while claiming success).
        $stmt = mysqli_prepare($conn, "SELECT id, deleted FROM service_types WHERE name = ?");
        mysqli_stmt_bind_param($stmt, 's', $name);
        mysqli_stmt_execute($stmt);
        $existing = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

        $stmt = mysqli_prepare($conn, "SELECT COALESCE(MAX(sort_order),0)+1 FROM service_types WHERE deleted = 0");
        mysqli_stmt_execute($stmt);
        $next_order = (int)mysqli_fetch_row(mysqli_stmt_get_result($stmt))[0];

        if ($existing && !$existing['deleted']) {
            $errors[] = 'That service type already exists.';
        } elseif ($existing && $existing['deleted']) {
            $stmt = mysqli_prepare($conn, "UPDATE service_types SET deleted = 0, sort_order = ? WHERE id = ?");
            mysqli_stmt_bind_param($stmt, 'ii', $next_order, $existing['id']);
            mysqli_stmt_execute($stmt);
            $success = 'Service type added.';
            log_audit($conn, 'settings.service_type_added', $name);
        } else {
            $stmt = mysqli_prepare($conn, "INSERT INTO service_types (name, sort_order) VALUES (?, ?)");
            mysqli_stmt_bind_param($stmt, 'si', $name, $next_order);
            mysqli_stmt_execute($stmt);
            $success = 'Service type added.';
            log_audit($conn, 'settings.service_type_added', $name);
        }
    }
}
if ($action === 'delete_service_type') {
    $uid = (int)($_GET['id'] ?? 0);
    if ($uid) {
        // Soft delete: hidden from pickers, but any project/quotation that
        // already references this service type keeps showing its name.
        $stmt = mysqli_prepare($conn, "UPDATE service_types SET deleted = 1 WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'i', $uid);
        mysqli_stmt_execute($stmt);
        log_audit($conn, 'settings.service_type_deleted', (string)$uid);
    }
    header('Location: settings.php#service-types');
    exit;
}

// ---------------------------------------------------------------------
// Action: stage templates (add / delete)
// ---------------------------------------------------------------------
if ($is_post && $action === 'add_stage_template') {
    $name = trim($_POST['template_name'] ?? '');
    $titles = $_POST['stage_title'] ?? [];
    $percents = $_POST['stage_percent'] ?? [];

    $stages = [];
    $percent_sum = 0;
    foreach ($titles as $i => $t) {
        $t = trim($t);
        $pct = (float)($percents[$i] ?? 0);
        if ($t !== '' && $pct > 0) {
            $stages[] = [$t, $pct];
            $percent_sum += $pct;
        }
    }
    if ($name === '') $errors[] = 'Enter a template name.';
    if (!$stages) $errors[] = 'Add at least one stage.';
    if ($stages && abs($percent_sum - 100) > 0.5) $errors[] = "Stage percentages must add up to 100% (currently " . round($percent_sum, 2) . "%).";

    if (!$errors) {
        $stmt = mysqli_prepare($conn, "INSERT INTO stage_templates (name) VALUES (?)");
        mysqli_stmt_bind_param($stmt, 's', $name);
        mysqli_stmt_execute($stmt);
        $template_id = mysqli_insert_id($conn);
        $stmt = mysqli_prepare($conn, "INSERT INTO stage_template_items (template_id, title, percent, sort_order) VALUES (?,?,?,?)");
        foreach ($stages as $i => [$title, $pct]) {
            mysqli_stmt_bind_param($stmt, 'isdi', $template_id, $title, $pct, $i);
            mysqli_stmt_execute($stmt);
        }
        $success = 'Stage template added.';
        log_audit($conn, 'settings.stage_template_added', $name);
    }
}
if ($action === 'delete_stage_template') {
    $tid = (int)($_GET['id'] ?? 0);
    if ($tid) {
        // Soft delete: hidden from the one-click-fill list, items untouched.
        $stmt = mysqli_prepare($conn, "UPDATE stage_templates SET deleted = 1 WHERE id = ?");
        mysqli_stmt_bind_param($stmt, 'i', $tid);
        mysqli_stmt_execute($stmt);
        log_audit($conn, 'settings.stage_template_deleted', (string)$tid);
    }
    header('Location: settings.php#stage-templates');
    exit;
}

// ---------------------------------------------------------------------
// Data for display
// ---------------------------------------------------------------------
$service_types = mysqli_query($conn, "SELECT * FROM service_types WHERE deleted = 0 ORDER BY sort_order, name");
$templates_res = mysqli_query($conn, "SELECT * FROM stage_templates WHERE deleted = 0 ORDER BY name");
$templates = [];
while ($t = mysqli_fetch_assoc($templates_res)) {
    $stmt = mysqli_prepare($conn, "SELECT * FROM stage_template_items WHERE template_id = ? ORDER BY sort_order, id");
    mysqli_stmt_bind_param($stmt, 'i', $t['id']);
    mysqli_stmt_execute($stmt);
    $t['items'] = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    $templates[] = $t;
}
$active_widgets = array_map('trim', explode(',', $settings['dashboard_widgets'] ?? ''));
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Settings - Invoice System</title>
    <link rel="stylesheet" href="style.css?v=<?= css_version() ?>">
    <?= theme_style_tag($settings) ?>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="container">
    <h1>Settings</h1>

    <?php foreach ($errors as $err): ?>
        <div class="card" style="border-left:4px solid #dc2626;color:#991b1b"><?= e($err) ?></div>
    <?php endforeach; ?>
    <?php if ($success): ?>
        <div class="card" style="border-left:4px solid #16a34a;color:#166534"><?= e($success) ?></div>
    <?php endif; ?>

    <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="action" value="company">
        <?= csrf_field() ?>
        <div class="card">
            <h2 style="font-size:18px;margin-top:0">Company Logo</h2>
            <?php if ($settings['logo_path']): ?>
                <img src="<?= e($settings['logo_path']) ?>?v=<?= time() ?>" alt="Current logo" style="max-height:80px;max-width:240px;display:block;margin-bottom:12px;border:1px solid #e2e8f0;border-radius:6px;padding:8px">
            <?php else: ?>
                <p class="muted">No logo uploaded yet. Invoices will show your company name only.</p>
            <?php endif; ?>
            <label>Upload / Replace Logo</label>
            <input type="file" name="logo" accept="image/png,image/jpeg,image/gif,image/webp">
            <p class="muted">PNG, JPG, GIF, or WEBP. Max 2MB. Appears at the top of every printed invoice.</p>
        </div>

        <div class="card">
            <h2 style="font-size:18px;margin-top:0">Company Details</h2>
            <p class="muted">Shown on every invoice when printed, exported to PDF, Word, or Excel.</p>
            <label>Company Name *</label>
            <input type="text" name="company_name" value="<?= e($settings['company_name']) ?>" required>

            <label>Address</label>
            <input type="text" name="company_address" value="<?= e($settings['company_address']) ?>">

            <div class="row">
                <div>
                    <label>Phone</label>
                    <input type="text" name="company_phone" value="<?= e($settings['company_phone']) ?>">
                </div>
                <div>
                    <label>Email</label>
                    <input type="email" name="company_email" value="<?= e($settings['company_email']) ?>">
                </div>
            </div>
        </div>

        <div class="card">
            <h2 style="font-size:18px;margin-top:0">Tax &amp; Construction Details</h2>
            <p class="muted">TIN/VRN print on every invoice and quotation for TRA compliance.</p>
            <div class="row">
                <div>
                    <label>TIN (Taxpayer ID Number)</label>
                    <input type="text" name="tin" value="<?= e($settings['tin']) ?>" placeholder="e.g. 123-456-789">
                </div>
                <div>
                    <label>VRN (VAT Registration Number)</label>
                    <input type="text" name="vrn" value="<?= e($settings['vrn']) ?>" placeholder="e.g. 40-123456-A">
                </div>
            </div>
            <div class="row">
                <div>
                    <label>Tax Label</label>
                    <input type="text" name="tax_label" value="<?= e($settings['tax_label']) ?>" placeholder="VAT">
                    <p class="muted">Shown on invoices instead of the generic word "Tax".</p>
                </div>
                <div>
                    <label>Default Tax % for new invoices</label>
                    <input type="number" name="default_tax_percent" value="<?= e($settings['default_tax_percent'] + 0) ?>" min="0" step="0.01">
                </div>
                <div>
                    <label>Default Retention % for new contracts</label>
                    <input type="number" name="default_retention_percent" value="<?= e($settings['default_retention_percent'] + 0) ?>" min="0" step="0.01">
                    <p class="muted">% withheld from each milestone until handover.</p>
                </div>
            </div>
        </div>

        <button class="btn" type="submit">Save Company Settings</button>
    </form>

    <div class="card">
        <h2 style="font-size:18px;margin-top:0">Brand Theme</h2>
        <p class="muted">Pick your company's brand colors. Applied across the whole system.</p>
        <form method="post">
            <input type="hidden" name="action" value="theme">
            <?= csrf_field() ?>
            <div class="row">
                <div>
                    <label>Primary Color</label>
                    <input type="color" name="theme_primary_color" value="<?= e($settings['theme_primary_color'] ?: '#2563eb') ?>" style="height:44px;width:100px;padding:4px">
                </div>
                <div>
                    <label>Secondary Color</label>
                    <input type="color" name="theme_secondary_color" value="<?= e($settings['theme_secondary_color'] ?: '#1e293b') ?>" style="height:44px;width:100px;padding:4px">
                </div>
            </div>
            <br>
            <button class="btn" type="submit">Save Theme</button>
        </form>
    </div>

    <div class="card">
        <h2 style="font-size:18px;margin-top:0">Email (SMTP) Settings</h2>
        <p class="muted">Used to send password reset emails. Leave the host blank to disable sending (nothing will error - reset links just won't be emailed until this is configured).</p>
        <form method="post">
            <input type="hidden" name="action" value="smtp">
            <?= csrf_field() ?>
            <div class="row">
                <div>
                    <label>SMTP Host</label>
                    <input type="text" name="smtp_host" value="<?= e($settings['smtp_host']) ?>" placeholder="smtp.gmail.com">
                </div>
                <div>
                    <label>Port</label>
                    <input type="number" name="smtp_port" value="<?= e($settings['smtp_port'] ?: 587) ?>">
                </div>
                <div>
                    <label>Encryption</label>
                    <select name="smtp_encryption">
                        <option value="tls" <?= $settings['smtp_encryption'] === 'tls' ? 'selected' : '' ?>>TLS (STARTTLS)</option>
                        <option value="ssl" <?= $settings['smtp_encryption'] === 'ssl' ? 'selected' : '' ?>>SSL</option>
                        <option value="none" <?= $settings['smtp_encryption'] === 'none' ? 'selected' : '' ?>>None</option>
                    </select>
                </div>
            </div>
            <div class="row">
                <div>
                    <label>SMTP Username</label>
                    <input type="text" name="smtp_username" value="<?= e($settings['smtp_username']) ?>">
                </div>
                <div>
                    <label>SMTP Password</label>
                    <input type="password" name="smtp_password" value="" placeholder="<?= $settings['smtp_password'] ? '•••••••• (unchanged)' : '' ?>">
                </div>
            </div>
            <div class="row">
                <div>
                    <label>From Email</label>
                    <input type="email" name="smtp_from_email" value="<?= e($settings['smtp_from_email']) ?>" placeholder="no-reply@yourcompany.co.tz">
                </div>
                <div>
                    <label>From Name</label>
                    <input type="text" name="smtp_from_name" value="<?= e($settings['smtp_from_name']) ?>" placeholder="<?= e($settings['company_name']) ?>">
                </div>
            </div>
            <br>
            <button class="btn" type="submit">Save Email Settings</button>
        </form>
    </div>

    <div class="card">
        <h2 style="font-size:18px;margin-top:0">Dashboard Widgets</h2>
        <p class="muted">Choose which stat cards appear on the dashboard.</p>
        <form method="post">
            <input type="hidden" name="action" value="dashboard_widgets">
            <?= csrf_field() ?>
            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:8px">
                <?php foreach ($all_widgets as $key => $label): ?>
                <label style="font-weight:normal;display:flex;align-items:center;gap:6px">
                    <input type="checkbox" name="widgets[]" value="<?= e($key) ?>" <?= in_array($key, $active_widgets, true) ? 'checked' : '' ?> style="width:auto">
                    <?= e($label) ?>
                </label>
                <?php endforeach; ?>
            </div>
            <br>
            <button class="btn" type="submit">Save Widgets</button>
        </form>
    </div>

    <div class="card" id="service-types">
        <h2 style="font-size:18px;margin-top:0">Service Types</h2>
        <p class="muted">Options offered when creating a project or quotation (Building Construction, Gypsum & Ceiling, Electrical, ...). Add or remove to match the services you offer.</p>
        <table style="max-width:420px">
            <?php mysqli_data_seek($service_types, 0); while ($st = mysqli_fetch_assoc($service_types)): ?>
            <tr>
                <td><?= e($st['name']) ?></td>
                <td style="text-align:right">
                    <a class="btn small danger" href="settings.php?action=delete_service_type&id=<?= (int)$st['id'] ?>&csrf=<?= urlencode(csrf_token()) ?>#service-types" onclick="return confirm('Remove service type &quot;<?= e($st['name']) ?>&quot;?')">Remove</a>
                </td>
            </tr>
            <?php endwhile; ?>
        </table>
        <br>
        <form method="post" style="display:flex;gap:10px;max-width:420px">
            <input type="hidden" name="action" value="add_service_type">
            <?= csrf_field() ?>
            <input type="text" name="service_type_name" placeholder="e.g. Roofing" required>
            <button class="btn secondary" type="submit">Add</button>
        </form>
    </div>

    <div class="card" id="stage-templates">
        <h2 style="font-size:18px;margin-top:0">Payment Stage Templates</h2>
        <p class="muted">Reusable milestone schedules offered as a one-click fill when creating a new project.</p>

        <?php foreach ($templates as $t): ?>
        <div style="border:1px solid #e2e8f0;border-radius:8px;padding:12px;margin-bottom:12px">
            <div class="topbar" style="margin-bottom:6px">
                <strong><?= e($t['name']) ?></strong>
                <a class="btn small danger" href="settings.php?action=delete_stage_template&id=<?= (int)$t['id'] ?>&csrf=<?= urlencode(csrf_token()) ?>#stage-templates" onclick="return confirm('Delete template &quot;<?= e($t['name']) ?>&quot;?')">Delete</a>
            </div>
            <div class="muted">
                <?php foreach ($t['items'] as $it): ?>
                    <?= e($it['title']) ?> (<?= e($it['percent'] + 0) ?>%)<?= $it !== end($t['items']) ? ' · ' : '' ?>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endforeach; ?>
        <?php if (!$templates): ?><p class="muted">No stage templates yet.</p><?php endif; ?>

        <h3 style="font-size:15px">Add Template</h3>
        <form method="post">
            <input type="hidden" name="action" value="add_stage_template">
            <?= csrf_field() ?>
            <label>Template Name</label>
            <input type="text" name="template_name" placeholder="e.g. Standard 4-Stage" required style="max-width:320px">
            <br><br>
            <table class="items-table" id="tmpl-stages">
                <tr><th style="width:50%">Stage</th><th>%</th><th></th></tr>
                <tr>
                    <td><input type="text" name="stage_title[]" placeholder="e.g. Foundation"></td>
                    <td><input type="number" name="stage_percent[]" min="0" max="100" step="0.01"></td>
                    <td><button type="button" class="btn small danger" onclick="removeTmplRow(this)">✕</button></td>
                </tr>
            </table>
            <br>
            <button type="button" class="btn secondary small" onclick="addTmplRow()">+ Add Stage</button>
            <br><br>
            <button class="btn" type="submit">Save Template</button>
        </form>
    </div>
</div>

<script>
function addTmplRow() {
    const table = document.getElementById('tmpl-stages');
    const row = table.insertRow(-1);
    row.innerHTML = `
        <td><input type="text" name="stage_title[]"></td>
        <td><input type="number" name="stage_percent[]" min="0" max="100" step="0.01"></td>
        <td><button type="button" class="btn small danger" onclick="removeTmplRow(this)">✕</button></td>`;
}
function removeTmplRow(btn) {
    const rows = document.querySelectorAll('#tmpl-stages tr').length;
    if (rows > 2) btn.closest('tr').remove();
}
</script>
</body>
</html>
