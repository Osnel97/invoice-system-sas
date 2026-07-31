<?php
// security.php - Shared security helpers: CSRF protection, password policy,
// account lockout, audit logging, and a dependency-free SMTP mailer for
// password reset emails. Included by db.php on every page.

// ---------------------------------------------------------------------
// CSRF protection
// Every state-changing form includes a hidden csrf token (csrf_field()).
// Every state-changing GET action link appends ?csrf=... too, since this
// app uses plain links for quick actions (mark paid, delete, etc.) - those
// count as state-changing requests and need the same protection.
// ---------------------------------------------------------------------

function csrf_token() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field() {
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

// Call at the top of every script that changes state (POST handlers, and
// GET action endpoints like mark.php/delete.php). Dies with 403 on failure
// rather than silently continuing.
function verify_csrf() {
    $sent = $_POST['csrf'] ?? $_GET['csrf'] ?? '';
    $valid = !empty($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], (string)$sent);
    if (!$valid) {
        http_response_code(403);
        die('Security check failed (invalid or expired form token). Please go back, refresh the page, and try again.');
    }
}

// ---------------------------------------------------------------------
// Secret encryption at rest (currently used only for smtp_password).
// AES-256-GCM using APP_ENC_KEY (defined in db.php, kept out of the
// database). Encrypted values are tagged with an "enc:" prefix so
// decrypt_secret() can tell them apart from any pre-existing plaintext
// value and fall back gracefully instead of returning garbage.
// ---------------------------------------------------------------------

function encrypt_secret($plaintext) {
    if ($plaintext === '' || $plaintext === null) return '';
    $key = base64_decode(APP_ENC_KEY);
    $iv = random_bytes(12);
    $tag = '';
    $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if ($ciphertext === false) return ''; // encryption failure - never fall back to storing plaintext
    return 'enc:' . base64_encode($iv . $tag . $ciphertext);
}

function decrypt_secret($stored) {
    if ($stored === '' || $stored === null) return '';
    if (strpos($stored, 'enc:') !== 0) {
        // Not in our encrypted format - either empty or a legacy plaintext
        // value saved before encryption was added. Return as-is; it will
        // be encrypted properly the next time it's saved.
        return $stored;
    }
    $raw = base64_decode(substr($stored, 4));
    if ($raw === false || strlen($raw) < 29) return '';
    $iv = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $ciphertext = substr($raw, 28);
    $key = base64_decode(APP_ENC_KEY);
    $plain = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return $plain !== false ? $plain : '';
}

// ---------------------------------------------------------------------
// Password policy
// ---------------------------------------------------------------------

// Returns '' if the password is acceptable, or an error message if not.
function password_policy_error($password) {
    if (strlen($password) < 10) {
        return 'Password must be at least 10 characters long.';
    }
    $classes = 0;
    if (preg_match('/[a-z]/', $password)) $classes++;
    if (preg_match('/[A-Z]/', $password)) $classes++;
    if (preg_match('/[0-9]/', $password)) $classes++;
    if (preg_match('/[^a-zA-Z0-9]/', $password)) $classes++;
    if ($classes < 3) {
        return 'Password must include at least 3 of: lowercase letters, uppercase letters, numbers, symbols.';
    }
    // Block a short list of the most common weak passwords outright
    $common = ['password', '12345678', 'qwertyui', 'password1', 'letmein12', 'admin1234'];
    if (in_array(strtolower($password), $common, true)) {
        return 'That password is too common. Please choose something less predictable.';
    }
    return '';
}

// ---------------------------------------------------------------------
// Account lockout (brute-force login protection)
// ---------------------------------------------------------------------

define('MAX_FAILED_LOGINS', 5);
define('LOCKOUT_MINUTES', 15);

function record_failed_login($conn, $user_id) {
    $stmt = mysqli_prepare($conn, "UPDATE users SET failed_login_attempts = failed_login_attempts + 1 WHERE id = ?");
    mysqli_stmt_bind_param($stmt, 'i', $user_id);
    mysqli_stmt_execute($stmt);

    $stmt = mysqli_prepare($conn, "SELECT failed_login_attempts FROM users WHERE id = ?");
    mysqli_stmt_bind_param($stmt, 'i', $user_id);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));

    if ($row && (int)$row['failed_login_attempts'] >= MAX_FAILED_LOGINS) {
        $stmt = mysqli_prepare($conn, "UPDATE users SET locked_until = DATE_ADD(NOW(), INTERVAL ? MINUTE) WHERE id = ?");
        $mins = LOCKOUT_MINUTES;
        mysqli_stmt_bind_param($stmt, 'ii', $mins, $user_id);
        mysqli_stmt_execute($stmt);
    }
}

// Writes one line per failed login attempt to a plain-text file (blocked
// from web access by the root .htaccess, which already denies .log
// files). This exists purely so a server-level tool like fail2ban can tail
// it and ban an IP after too many failures - the account lockout above
// only protects one account at a time, not the login endpoint as a whole
// against someone trying many different emails from one IP.
function log_failed_login_attempt($ip) {
    $line = date('Y-m-d H:i:s') . " FAILED_LOGIN ip=$ip" . PHP_EOL;
    @file_put_contents(__DIR__ . '/auth-failures.log', $line, FILE_APPEND | LOCK_EX);
}

function record_successful_login($conn, $user_id) {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $stmt = mysqli_prepare($conn, "UPDATE users SET failed_login_attempts = 0, locked_until = NULL, last_login_at = NOW(), last_login_ip = ? WHERE id = ?");
    mysqli_stmt_bind_param($stmt, 'si', $ip, $user_id);
    mysqli_stmt_execute($stmt);
}

// ---------------------------------------------------------------------
// Audit log
// ---------------------------------------------------------------------

function log_audit($conn, $action, $details = '', $user_id = null, $user_email = null) {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    if ($user_id === null && !empty($_SESSION['user_id'])) $user_id = $_SESSION['user_id'];
    if ($user_email === null && !empty($_SESSION['user_email'])) $user_email = $_SESSION['user_email'];
    $stmt = mysqli_prepare($conn, "INSERT INTO audit_log (user_id, user_email, action, details, ip_address) VALUES (?,?,?,?,?)");
    mysqli_stmt_bind_param($stmt, 'issss', $user_id, $user_email, $action, $details, $ip);
    mysqli_stmt_execute($stmt);
}

// ---------------------------------------------------------------------
// Password reset tokens
// ---------------------------------------------------------------------

// Creates a reset token, stores only its SHA-256 hash, returns the raw
// token (the raw value goes in the emailed link and nowhere else).
function create_reset_token($conn, $user_id, $ttl_minutes = 60) {
    $raw = bin2hex(random_bytes(32));
    $hash = hash('sha256', $raw);
    $stmt = mysqli_prepare($conn, "INSERT INTO password_reset_tokens (user_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL ? MINUTE))");
    mysqli_stmt_bind_param($stmt, 'isi', $user_id, $hash, $ttl_minutes);
    mysqli_stmt_execute($stmt);
    return $raw;
}

// Returns the user_id for a valid, unused, unexpired token - or null.
function verify_reset_token($conn, $raw_token) {
    $hash = hash('sha256', (string)$raw_token);
    $stmt = mysqli_prepare($conn, "SELECT id, user_id FROM password_reset_tokens WHERE token_hash = ? AND used = 0 AND expires_at > NOW()");
    mysqli_stmt_bind_param($stmt, 's', $hash);
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    return $row ?: null;
}

function consume_reset_token($conn, $token_id) {
    $stmt = mysqli_prepare($conn, "UPDATE password_reset_tokens SET used = 1 WHERE id = ?");
    mysqli_stmt_bind_param($stmt, 'i', $token_id);
    mysqli_stmt_execute($stmt);
}

// ---------------------------------------------------------------------
// Mailer - minimal dependency-free SMTP client.
// Reads SMTP settings from the settings table. If smtp_host is empty,
// sending is skipped (logged, not fatal) - lets you build/test everything
// else before wiring up real email credentials.
// ---------------------------------------------------------------------

function send_email($conn, $to_email, $subject, $html_body) {
    $settings = get_settings($conn);

    if (empty($settings['smtp_host'])) {
        log_audit($conn, 'email_skipped', "No SMTP configured. Would have sent: $subject to $to_email");
        return false;
    }

    try {
        return smtp_send($settings, $to_email, $subject, $html_body);
    } catch (Throwable $e) {
        log_audit($conn, 'email_failed', substr($e->getMessage(), 0, 400) . " (to: $to_email)");
        return false;
    }
}

function smtp_send($settings, $to_email, $subject, $html_body) {
    $host = $settings['smtp_host'];
    $port = (int)$settings['smtp_port'] ?: 587;
    $enc = $settings['smtp_encryption'] ?: 'tls';
    $user = $settings['smtp_username'];
    $pass = $settings['smtp_password'];
    $from_email = $settings['smtp_from_email'] ?: $user;
    $from_name = $settings['smtp_from_name'] ?: $settings['company_name'];

    $transport = ($enc === 'ssl') ? 'ssl://' : '';
    $sock = @stream_socket_client("$transport$host:$port", $errno, $errstr, 10);
    if (!$sock) throw new Exception("Could not connect to SMTP server: $errstr");
    stream_set_timeout($sock, 10);

    $expect = function ($sock, $code) {
        $resp = '';
        while ($line = fgets($sock, 515)) {
            $resp .= $line;
            if (isset($line[3]) && $line[3] === ' ') break;
        }
        if (substr($resp, 0, 3) !== (string)$code) throw new Exception("SMTP error, expected $code, got: $resp");
        return $resp;
    };
    $send = function ($sock, $cmd) { fwrite($sock, $cmd . "\r\n"); };

    fgets($sock, 515); // banner
    $send($sock, "EHLO localhost"); $expect($sock, 250);

    if ($enc === 'tls') {
        $send($sock, "STARTTLS"); $expect($sock, 220);
        if (!stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            throw new Exception('STARTTLS negotiation failed');
        }
        $send($sock, "EHLO localhost"); $expect($sock, 250);
    }

    if ($user !== '') {
        $send($sock, "AUTH LOGIN"); $expect($sock, 334);
        $send($sock, base64_encode($user)); $expect($sock, 334);
        $send($sock, base64_encode($pass)); $expect($sock, 235);
    }

    $send($sock, "MAIL FROM:<$from_email>"); $expect($sock, 250);
    $send($sock, "RCPT TO:<$to_email>"); $expect($sock, 250);
    $send($sock, "DATA"); $expect($sock, 354);

    $safe_body = str_replace("\n.", "\n..", $html_body); // dot-stuffing
    $headers = "From: " . mb_encode_mimeheader($from_name) . " <$from_email>\r\n"
        . "To: <$to_email>\r\n"
        . "Subject: " . mb_encode_mimeheader($subject) . "\r\n"
        . "MIME-Version: 1.0\r\n"
        . "Content-Type: text/html; charset=UTF-8\r\n";
    $send($sock, $headers . "\r\n" . $safe_body . "\r\n.");
    $expect($sock, 250);

    $send($sock, "QUIT");
    fclose($sock);
    return true;
}
?>
