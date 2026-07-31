<?php
// new-project.php - Record a new client project/contract with a milestone
// (stage) payment schedule. This is the core of construction milestone
// billing - each stage becomes its own invoice later (project.php).
include 'db.php';
include 'auth.php';
require_permission('sales.manage');

$settings = get_settings($conn);
$errors = [];

$customers = mysqli_query($conn, "SELECT id, name FROM customers ORDER BY name");
$service_types = mysqli_query($conn, "SELECT id, name FROM service_types WHERE deleted = 0 ORDER BY sort_order, name");
$service_types_list = mysqli_fetch_all($service_types, MYSQLI_ASSOC);

// Stage templates (Settings -> Payment Stage Templates), offered as a
// one-click fill for the payment schedule below.
$templates = [];
$tmpl_res = mysqli_query($conn, "SELECT * FROM stage_templates WHERE deleted = 0 ORDER BY name");
while ($t = mysqli_fetch_assoc($tmpl_res)) {
    $stmt = mysqli_prepare($conn, "SELECT title, percent FROM stage_template_items WHERE template_id = ? ORDER BY sort_order, id");
    mysqli_stmt_bind_param($stmt, 'i', $t['id']);
    mysqli_stmt_execute($stmt);
    $t['items'] = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
    $templates[] = $t;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $customer_id = (int)($_POST['customer_id'] ?? 0);
    $service_type_id = (int)($_POST['service_type_id'] ?? 0) ?: null;
    $title = trim($_POST['title'] ?? '');
    $location = trim($_POST['location'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $contract_price = (float)($_POST['contract_price'] ?? 0);
    $retention_percent = (float)($_POST['retention_percent'] ?? 0);
    $start_date = $_POST['start_date'] ?? date('Y-m-d');

    $titles = $_POST['stage_title'] ?? [];
    $percents = $_POST['stage_percent'] ?? [];

    if (!$customer_id) $errors[] = 'Please choose a client.';
    if ($title === '') $errors[] = 'Enter a project title.';
    if ($contract_price <= 0) $errors[] = 'Enter a contract price greater than zero.';

    // Start date: unlike invoice/quote dates, legitimately backdated (job
    // already underway) or postdated (scheduled to start later) - just
    // guard against fat-finger typos, not real business dates.
    if (!valid_date($start_date)) {
        $errors[] = 'Enter a valid start date.';
    } elseif ($start_date < EARLIEST_ALLOWED_DATE) {
        $errors[] = 'Start date is out of range.';
    } elseif ($start_date > latest_allowed_date()) {
        $errors[] = 'Start date is too far in the future.';
    }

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
    if (!$stages) $errors[] = 'Add at least one payment stage.';
    if ($stages && abs($percent_sum - 100) > 0.5) $errors[] = "Stage percentages must add up to 100% (currently " . round($percent_sum, 2) . "%).";

    if (!$errors) {
        $stmt = mysqli_prepare($conn, "INSERT INTO projects (customer_id, service_type_id, title, location, description, contract_price, retention_percent, start_date, created_by) VALUES (?,?,?,?,?,?,?,?,?)");
        $uid = current_user()['id'];
        mysqli_stmt_bind_param($stmt, 'iisssddsi', $customer_id, $service_type_id, $title, $location, $description, $contract_price, $retention_percent, $start_date, $uid);
        mysqli_stmt_execute($stmt);
        $project_id = mysqli_insert_id($conn);

        $stmt = mysqli_prepare($conn, "INSERT INTO milestones (project_id, title, percent, amount, sort_order) VALUES (?,?,?,?,?)");
        foreach ($stages as $i => [$stitle, $pct]) {
            $amount = round($contract_price * $pct / 100, 2);
            mysqli_stmt_bind_param($stmt, 'isddi', $project_id, $stitle, $pct, $amount, $i);
            mysqli_stmt_execute($stmt);
        }

        header("Location: project.php?id=$project_id");
        exit;
    }
}
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>New Project - Invoice System</title>
    <link rel="stylesheet" href="style.css?v=<?= css_version() ?>">
    <?= theme_style_tag($settings) ?>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="container">
    <h1>New Project</h1>

    <?php foreach ($errors as $err): ?>
        <div class="card" style="border-left:4px solid #dc2626;color:#991b1b"><?= e($err) ?></div>
    <?php endforeach; ?>

    <form method="post">
        <?= csrf_field() ?>
        <div class="card">
            <div class="row">
                <div>
                    <label>Client</label>
                    <select name="customer_id" required>
                        <option value="">-- choose client --</option>
                        <?php while ($c = mysqli_fetch_assoc($customers)): ?>
                        <option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option>
                        <?php endwhile; ?>
                    </select>
                    <p class="muted">Client not listed? <a href="customers.php" target="_blank">Add them first</a>, then come back.</p>
                </div>
                <div>
                    <label>Service Type</label>
                    <select name="service_type_id">
                        <option value="">-- none --</option>
                        <?php foreach ($service_types_list as $st): ?>
                        <option value="<?= (int)$st['id'] ?>"><?= e($st['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p class="muted">Manage the list in <a href="settings.php#service-types">Settings</a>.</p>
                </div>
                <div>
                    <label>Start Date</label>
                    <input type="date" name="start_date" value="<?= date('Y-m-d') ?>"
                        min="<?= EARLIEST_ALLOWED_DATE ?>" max="<?= latest_allowed_date() ?>" required>
                </div>
            </div>
            <div class="row">
                <div>
                    <label>Project Title</label>
                    <input type="text" name="title" placeholder="e.g. Gypsum Ceiling - Mikocheni Residence" required>
                </div>
                <div>
                    <label>Location</label>
                    <input type="text" name="location" placeholder="e.g. Mikocheni, Dar es Salaam">
                </div>
            </div>
            <label>Description</label>
            <textarea name="description" rows="2" placeholder="Scope of work"></textarea>
            <div class="row">
                <div>
                    <label>Contract Price (TSh)</label>
                    <input type="number" name="contract_price" id="contract_price" min="0" step="1" required onchange="recalc()">
                </div>
                <div style="max-width:260px">
                    <label>Retention % (withheld until handover)</label>
                    <input type="number" name="retention_percent" value="<?= e($settings['default_retention_percent'] + 0) ?>" min="0" max="100" step="0.01">
                </div>
            </div>
        </div>

        <div class="card">
            <div class="topbar">
                <h2 style="font-size:18px;margin:0">Payment Stages</h2>
                <?php if ($templates): ?>
                <div style="display:flex;gap:8px;align-items:center">
                    <select id="tmplPicker" style="width:220px">
                        <?php foreach ($templates as $t): ?>
                        <option value="<?= (int)$t['id'] ?>"><?= e($t['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="button" class="btn secondary small" onclick="useTemplate()">Use Template</button>
                </div>
                <?php endif; ?>
            </div>
            <table class="items-table" id="stages">
                <tr><th style="width:45%">Stage</th><th>%</th><th class="text-right">Amount</th><th></th></tr>
                <tr>
                    <td><input type="text" name="stage_title[]" placeholder="e.g. Mobilization / Deposit" oninput="recalc()"></td>
                    <td><input type="number" name="stage_percent[]" min="0" max="100" step="0.01" oninput="recalc()"></td>
                    <td class="text-right stage-amount"><?= money(0) ?></td>
                    <td><button type="button" class="btn small danger" onclick="removeRow(this)">✕</button></td>
                </tr>
            </table>
            <p class="muted">Total: <span id="pctTotal">0</span>% (must add up to 100%)</p>
            <button type="button" class="btn secondary" onclick="addRow()">+ Add Stage</button>
        </div>

        <button class="btn" type="submit">Create Project &amp; Schedule</button>
        <a class="btn secondary" href="projects.php">Cancel</a>
    </form>
</div>

<script>
const CURRENCY = <?= json_encode(CURRENCY) ?>;
const STAGE_TEMPLATES = <?= json_encode(array_column($templates, 'items', 'id')) ?>;
function fmt(n) { return CURRENCY + Math.round(n).toLocaleString('en-US'); }

function addRow() {
    const table = document.getElementById('stages');
    const row = table.insertRow(-1);
    row.innerHTML = `
        <td><input type="text" name="stage_title[]" oninput="recalc()"></td>
        <td><input type="number" name="stage_percent[]" min="0" max="100" step="0.01" oninput="recalc()"></td>
        <td class="text-right stage-amount">${fmt(0)}</td>
        <td><button type="button" class="btn small danger" onclick="removeRow(this)">✕</button></td>`;
}
function removeRow(btn) {
    const rows = document.querySelectorAll('#stages tr').length;
    if (rows > 2) { btn.closest('tr').remove(); recalc(); }
}
function useTemplate() {
    const picker = document.getElementById('tmplPicker');
    if (!picker) return;
    const items = STAGE_TEMPLATES[picker.value] || [];
    const table = document.getElementById('stages');
    while (table.rows.length > 1) table.deleteRow(1);
    items.forEach(({title, percent}) => {
        const row = table.insertRow(-1);
        row.innerHTML = `
            <td><input type="text" name="stage_title[]" value="${title}" oninput="recalc()"></td>
            <td><input type="number" name="stage_percent[]" value="${percent}" min="0" max="100" step="0.01" oninput="recalc()"></td>
            <td class="text-right stage-amount">${fmt(0)}</td>
            <td><button type="button" class="btn small danger" onclick="removeRow(this)">✕</button></td>`;
    });
    recalc();
}
function recalc() {
    const price = parseFloat(document.getElementById('contract_price').value) || 0;
    let total = 0;
    document.querySelectorAll('#stages tr').forEach((row, i) => {
        if (i === 0) return;
        const pctInput = row.querySelector('input[name="stage_percent[]"]');
        const amountCell = row.querySelector('.stage-amount');
        const pct = parseFloat(pctInput.value) || 0;
        total += pct;
        amountCell.textContent = fmt(price * pct / 100);
    });
    document.getElementById('pctTotal').textContent = Math.round(total * 100) / 100;
}
</script>
</body>
</html>
