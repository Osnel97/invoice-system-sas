<?php
// db.php - connects to the database and bootstraps security for every page.
// Every other page includes this file at the top, before anything else.

// ---------------------------------------------------------------------
// Don't leak stack traces / file paths to the browser. Log real errors
// server-side, show a generic message to the user. (OWASP A05/A09)
// ---------------------------------------------------------------------
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

set_exception_handler(function (Throwable $e) {
    error_log('Uncaught: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);
    echo '<!DOCTYPE html><html><body style="font-family:sans-serif;padding:40px;text-align:center;color:#334155">'
       . '<h2>Something went wrong</h2><p>The error has been logged. Please try again, or contact your administrator.</p>'
       . '</body></html>';
    exit;
});

// ---------------------------------------------------------------------
// Secure session cookie configuration (must happen BEFORE session_start)
// ---------------------------------------------------------------------
if (session_status() === PHP_SESSION_NONE) {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    session_name('ISESSID'); // don't advertise "this is PHP" via the default PHPSESSID name
    session_set_cookie_params([
        'lifetime' => 0,           // session cookie, dies when browser closes
        'path' => '/',
        'httponly' => true,        // JavaScript can't read the session cookie (mitigates XSS session theft)
        'secure' => $https,        // only sent over HTTPS once you're serving over HTTPS
        'samesite' => 'Lax',       // CSRF mitigation: not sent on cross-site POSTs
    ]);
    session_start();
}

// ---------------------------------------------------------------------
// Security headers - sent on every page
// ---------------------------------------------------------------------
header('X-Content-Type-Options: nosniff');
// frame-ancestors 'self' (not the stricter 'none'): the invoice-preview
// modal in view.php embeds export-pdf.php/export-word.php/export-excel-
// preview.php in an <iframe> on the SAME page/origin - 'none' blocked that
// framing entirely (a same-origin page still counts as an "ancestor").
// X-Frame-Options is kept as SAMEORIGIN (not DENY) to match, for the small
// number of older browsers that only understand the legacy header. Neither
// header permits any OTHER site to frame this app - that protection is
// unchanged.
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; frame-ancestors 'self'");
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

// ---------------------------------------------------------------------
// Database connection
//
// Connects as a dedicated, least-privilege MySQL user (invoice_app) rather
// than root. That account (created by db-security-setup.sql, or by
// docker/db-init/ on first container boot) can only
// SELECT/INSERT/UPDATE/DELETE inside invoice_system - it can't touch other
// databases, alter the schema, create users, or read/write server files.
// This limits the blast radius of any future app-level bug: even in a
// worst case, an attacker inherits this account's very narrow privileges,
// not full database-administrator access.
//
// Every value below can be overridden by an environment variable (set in
// docker-compose.yml's "environment:" block) - if none is set, it falls
// back to the same values used on the plain XAMPP install, so this file
// works unchanged in both places.
//
// Secret key used only to encrypt/decrypt the SMTP password at rest in the
// settings table (see encrypt_secret()/decrypt_secret() in security.php).
// It lives here, next to the DB credentials, never in the database itself -
// a key stored in the same place as the data it protects wouldn't protect
// anything.
// ---------------------------------------------------------------------
define('APP_ENC_KEY', getenv('APP_ENC_KEY') ?: 'sMEfJhOTP8CiuLz1ETxK+N34nMgo/7cjcusiUSBnLQk=');

$db_host = getenv('DB_HOST') ?: 'localhost';
$db_user = getenv('DB_USER') ?: 'invoice_app';
$db_pass = getenv('DB_PASS') ?: 'a=I8rkd*a-q6t7Wn8zJMXp8d';
$db_name = getenv('DB_NAME') ?: 'invoice_system';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
try {
    // In Docker, the database container can take a few seconds longer to
    // finish initializing than the app container on a cold start even with
    // a healthcheck in place - retry briefly instead of failing the very
    // first request after `docker compose up`. This is a no-op loop (one
    // pass, no delay) in the plain XAMPP case, where MySQL is already
    // running before the app is ever requested.
    $attempts = 0;
    while (true) {
        try {
            $conn = mysqli_connect($db_host, $db_user, $db_pass, $db_name);
            break;
        } catch (mysqli_sql_exception $e) {
            $attempts++;
            if ($attempts >= 10) throw $e;
            sleep(2);
        }
    }
    mysqli_set_charset($conn, 'utf8mb4');
} catch (mysqli_sql_exception $e) {
    // Don't leak connection details (host/user) in the error to end users
    error_log('DB connection failed: ' . $e->getMessage());
    die('Could not connect to the database. Please contact your administrator.');
}

require __DIR__ . '/security.php';

// ---------------------------------------------------------------------
// Idle session timeout (only enforced once someone is logged in)
// ---------------------------------------------------------------------
if (!empty($_SESSION['user_id'])) {
    $timeout_minutes = 30;
    $settings_row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT session_timeout_minutes FROM settings WHERE id = 1"));
    if ($settings_row && $settings_row['session_timeout_minutes']) {
        $timeout_minutes = (int)$settings_row['session_timeout_minutes'];
    }
    if (!empty($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > $timeout_minutes * 60) {
        $expired_user = $_SESSION['user_email'] ?? null;
        $_SESSION = [];
        session_destroy();
        session_start();
        if ($expired_user) log_audit($conn, 'session_timeout', '', null, $expired_user);
        header('Location: login.php?timeout=1');
        exit;
    }
    $_SESSION['last_activity'] = time();
}

// Currency used across the app - set for Tanzanian Shillings.
// TSh amounts are conventionally shown without decimal places.
define('CURRENCY', 'TSh ');

// Helper: format money
function money($n) {
    return CURRENCY . number_format((float)$n, 0);
}

// Helper: strict date validity check. Rejects malformed input, not just
// "does this look date-shaped" - DateTime::createFromFormat silently
// accepts things like '2024-13-45' by rolling them over to a different
// real date, so we additionally require the round-tripped value to match
// the original string exactly.
function valid_date($s) {
    if (!$s || !is_string($s)) return false;
    $d = DateTime::createFromFormat('Y-m-d', $s);
    return $d && $d->format('Y-m-d') === $s;
}

// Lowest date the app accepts anywhere a "when did this happen" date is
// entered - not a business rule, just a sanity floor to catch fat-finger
// typos (e.g. a year typed as 0002 or 1901) rather than a real backdated
// entry. Everything from here to today is accepted for issue-type dates.
define('EARLIEST_ALLOWED_DATE', '2000-01-01');

// Highest date the app accepts anywhere a "due by" / "valid until" /
// forward-looking date is entered - same idea as EARLIEST_ALLOWED_DATE but
// for the other end of the range, since those fields have no natural
// upper bound otherwise (a due date, unlike an invoice date, is allowed to
// be in the future). Catches a fat-fingered year (e.g. "9999" instead of
// "2027") rather than a real long payment term. Computed relative to
// today rather than a fixed constant, since "how far in the future is
// still plausible" doesn't change - only "today" does.
function latest_allowed_date() {
    return date('Y-m-d', strtotime('+5 years'));
}

// Helper: shrink an image file in place if it's larger than $max_dimension
// on its longest side, and re-encode it at a reasonable quality/compression
// level. A full-resolution phone photo uploaded as a ~200px logo is pure
// wasted disk and bandwidth - this keeps uploads proportional to how large
// they'll ever actually be displayed. Requires the GD extension; if it's
// not available, this silently does nothing and the original upload is
// kept as-is (never a hard failure over a nice-to-have).
function compress_image_file($path, $mime, $max_dimension = 800) {
    $loaders = [
        'image/png' => 'imagecreatefrompng',
        'image/jpeg' => 'imagecreatefromjpeg',
        'image/gif' => 'imagecreatefromgif',
        'image/webp' => 'imagecreatefromwebp',
    ];
    if (!isset($loaders[$mime]) || !function_exists($loaders[$mime])) return;

    $src = @($loaders[$mime])($path);
    if (!$src) return;

    $width = imagesx($src);
    $height = imagesy($src);
    $scale = min(1, $max_dimension / max($width, $height));

    if ($scale < 1) {
        $new_width = max(1, (int)round($width * $scale));
        $new_height = max(1, (int)round($height * $scale));
        $resized = imagecreatetruecolor($new_width, $new_height);
        imagealphablending($resized, false); // preserve transparency (PNG/GIF/WEBP)
        imagesavealpha($resized, true);
        imagecopyresampled($resized, $src, 0, 0, 0, 0, $new_width, $new_height, $width, $height);
        imagedestroy($src);
        $src = $resized;
    }

    switch ($mime) {
        case 'image/png': imagepng($src, $path, 6); break;
        case 'image/jpeg': imagejpeg($src, $path, 85); break;
        case 'image/gif': imagegif($src, $path); break;
        case 'image/webp': imagewebp($src, $path, 85); break;
    }
    imagedestroy($src);
}

// Helper: a cache-busting value for style.css, based on its own last-modified
// time. Every page links the stylesheet as "style.css?v=<this>" instead of
// a bare "style.css" - without it, browsers (and any CDN/tunnel sitting in
// front, like ngrok) can keep serving a stale cached copy indefinitely after
// a CSS edit, since plain static files here have no cache-control headers
// telling them not to. Bumping the query string the moment the file's mtime
// changes forces a fresh fetch instead of requiring every visitor to
// remember to hard-refresh.
function css_version() {
    $path = __DIR__ . '/style.css';
    return file_exists($path) ? filemtime($path) : time();
}

// Helper: escape output safely
function e($s) {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

// Helper: look up a user's display name by id, for "Created by"/"Last
// edited by" attribution on records. Memoized per-request (static cache) -
// a single view page might ask for the same id (e.g. creator == editor)
// more than once. Returns null for a null/0 id or a since-deleted user
// (created_by/updated_by are ON DELETE SET NULL, so old records just stop
// showing a name rather than breaking).
function user_name_by_id($conn, $id) {
    static $cache = [];
    if (!$id) return null;
    if (array_key_exists($id, $cache)) return $cache[$id];
    $stmt = mysqli_prepare($conn, "SELECT name FROM users WHERE id = ?");
    mysqli_stmt_bind_param($stmt, 'i', $id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    return $cache[$id] = $row ? $row['name'] : null;
}

// Helper: get company branding/settings (single row, id=1).
// Self-heals if the row is missing (e.g. older database.sql already imported).
function get_settings($conn) {
    mysqli_query($conn, "INSERT IGNORE INTO settings (id) VALUES (1)");
    $res = mysqli_query($conn, "SELECT * FROM settings WHERE id = 1");
    $row = mysqli_fetch_assoc($res);
    // smtp_password is stored encrypted at rest (see encrypt_secret() in
    // security.php) - decrypt it here so every caller just sees the real
    // password, same as before. decrypt_secret() safely falls back to
    // treating the value as legacy plaintext if it isn't in the encrypted
    // format yet (e.g. an install that hasn't re-saved SMTP settings since
    // this was added) - it self-heals to encrypted the next time it's saved.
    if ($row && $row['smtp_password'] !== '') {
        $row['smtp_password'] = decrypt_secret($row['smtp_password']);
    }
    return $row;
}

// Helper: outputs <style> CSS custom properties for the company's chosen
// theme colors, so every page can use var(--primary)/var(--secondary).
function theme_style_tag($settings) {
    $primary = preg_match('/^#[0-9a-fA-F]{6}$/', $settings['theme_primary_color'] ?? '') ? $settings['theme_primary_color'] : '#2563eb';
    $secondary = preg_match('/^#[0-9a-fA-F]{6}$/', $settings['theme_secondary_color'] ?? '') ? $settings['theme_secondary_color'] : '#1e293b';
    return "<style>:root{--primary:$primary;--secondary:$secondary;}</style>";
}

// Helper: compute invoice totals (subtotal, tax, total)
function invoice_totals($conn, $invoice_id, $tax_percent, $discount) {
    $stmt = mysqli_prepare($conn, "SELECT SUM(quantity * unit_price) AS sub FROM invoice_items WHERE invoice_id = ?");
    mysqli_stmt_bind_param($stmt, 'i', $invoice_id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    $subtotal = (float)($row['sub'] ?? 0);
    $tax = $subtotal * ((float)$tax_percent / 100);
    $total = $subtotal + $tax - (float)$discount;
    return [$subtotal, $tax, max($total, 0)];
}

// Helper: compute quotation totals (subtotal, tax, total) - same shape as invoice_totals
function quotation_totals($conn, $quotation_id, $tax_percent, $discount) {
    $stmt = mysqli_prepare($conn, "SELECT SUM(quantity * unit_price) AS sub FROM quotation_items WHERE quotation_id = ?");
    mysqli_stmt_bind_param($stmt, 'i', $quotation_id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    $subtotal = (float)($row['sub'] ?? 0);
    $tax = $subtotal * ((float)$tax_percent / 100);
    $total = $subtotal + $tax - (float)$discount;
    return [$subtotal, $tax, max($total, 0)];
}

// Helper: next invoice number like INV-0007
function next_invoice_number($conn) {
    $res = mysqli_query($conn, "SELECT invoice_number FROM invoices ORDER BY id DESC LIMIT 1");
    $row = mysqli_fetch_assoc($res);
    $last = $row ? (int)substr($row['invoice_number'], 4) : 0;
    return 'INV-' . str_pad($last + 1, 4, '0', STR_PAD_LEFT);
}

// Helper: next quotation number like QUO-0007
function next_quote_number($conn) {
    $res = mysqli_query($conn, "SELECT quote_number FROM quotations ORDER BY id DESC LIMIT 1");
    $row = mysqli_fetch_assoc($res);
    $last = $row ? (int)substr($row['quote_number'], 4) : 0;
    return 'QUO-' . str_pad($last + 1, 4, '0', STR_PAD_LEFT);
}

// ---------- Partial payments ----------

function payments_total($conn, $invoice_id) {
    $stmt = mysqli_prepare($conn, "SELECT COALESCE(SUM(amount),0) AS p FROM payments WHERE invoice_id = ? AND deleted = 0");
    mysqli_stmt_bind_param($stmt, 'i', $invoice_id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    return (float)$row['p'];
}

function invoice_balance($conn, $invoice_id, $total) {
    return max(round($total - payments_total($conn, $invoice_id), 2), 0);
}

function sync_invoice_status($conn, $invoice_id) {
    $stmt = mysqli_prepare($conn, "SELECT tax_percent, discount, due_date FROM invoices WHERE id = ? AND deleted = 0");
    mysqli_stmt_bind_param($stmt, 'i', $invoice_id);
    mysqli_stmt_execute($stmt);
    $inv = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    if (!$inv) return;

    [, , $total] = invoice_totals($conn, $invoice_id, $inv['tax_percent'], $inv['discount']);
    $paid = payments_total($conn, $invoice_id);
    $balance = round($total - $paid, 2);

    if ($balance <= 0) {
        $status = 'paid';
    } elseif ($inv['due_date'] && $inv['due_date'] < date('Y-m-d')) {
        $status = 'overdue';
    } elseif ($paid > 0) {
        $status = 'partial';
    } else {
        $status = 'unpaid';
    }

    $paid_at_sql = $status === 'paid' ? 'NOW()' : 'NULL';
    $stmt = mysqli_prepare($conn, "UPDATE invoices SET status = ?, paid_at = $paid_at_sql WHERE id = ?");
    mysqli_stmt_bind_param($stmt, 'si', $status, $invoice_id);
    mysqli_stmt_execute($stmt);
}

// ---------- Projects (client jobs/contracts), milestones, quotations ----------

function project_summary($conn, $project_id) {
    $stmt = mysqli_prepare($conn, "SELECT contract_price FROM projects WHERE id = ?");
    mysqli_stmt_bind_param($stmt, 'i', $project_id);
    mysqli_stmt_execute($stmt);
    $project = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    $contract_price = (float)($project['contract_price'] ?? 0);

    $stmt = mysqli_prepare($conn, "SELECT id FROM invoices WHERE project_id = ? AND deleted = 0");
    mysqli_stmt_bind_param($stmt, 'i', $project_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);

    $invoiced_total = 0;
    $paid_total = 0;
    $retention_held = 0;
    while ($row = mysqli_fetch_assoc($res)) {
        $stmt2 = mysqli_prepare($conn, "SELECT tax_percent, discount, retention_amount FROM invoices WHERE id = ?");
        mysqli_stmt_bind_param($stmt2, 'i', $row['id']);
        mysqli_stmt_execute($stmt2);
        $inv = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt2));
        [, , $total] = invoice_totals($conn, $row['id'], $inv['tax_percent'], $inv['discount']);
        $invoiced_total += $total;
        $paid_total += payments_total($conn, $row['id']);
        $retention_held += (float)$inv['retention_amount'];
    }

    return [
        'contract_price' => $contract_price,
        'invoiced_total' => $invoiced_total,
        'paid_total' => $paid_total,
        'balance_on_contract' => max(round($contract_price - $paid_total, 2), 0),
        'retention_held' => $retention_held,
    ];
}

// Auto-mark overdue: unpaid/partial invoices past their due date
mysqli_query($conn, "UPDATE invoices SET status='overdue' WHERE status IN ('unpaid','partial') AND due_date IS NOT NULL AND due_date < CURDATE() AND deleted = 0");
?>
