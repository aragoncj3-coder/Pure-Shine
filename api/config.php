<?php
// ------------------------------------------------------------
// Pure Shine settings
// ------------------------------------------------------------
// Database. XAMPP defaults are used on your computer; on Railway these come from environment variables.
$DB_HOST = getenv('MYSQLHOST') ?: 'localhost';
$DB_PORT = getenv('MYSQLPORT') ?: '3306';
$DB_NAME = getenv('MYSQLDATABASE') ?: 'pure_shine';
$DB_USER = getenv('MYSQLUSER') ?: 'root';
$DB_PASS = getenv('MYSQLPASSWORD') ?: '';

// Google sign in: paste your OAuth Client ID here, or set the GOOGLE_CLIENT_ID environment variable.
define('GOOGLE_CLIENT_ID', getenv('GOOGLE_CLIENT_ID') ?: '');

// true  = demo mode. No SMS or email is sent; the 6-digit code is shown on screen.
//         Demo codes are ONLY shown when the site is opened from localhost (your own computer).
//         On a public website they stay hidden, because anyone could read them and take over accounts.
//         To test on a public site anyway, set the environment variable ALLOW_DEMO_CODES=1 (then remove it).
// false = real mode. You must set up SMS (Semaphore key below) and email sending first.
define('SMS_DEV_MODE', getenv('SMS_DEV_MODE') === false ? true : filter_var(getenv('SMS_DEV_MODE'), FILTER_VALIDATE_BOOLEAN));

// Optional: API key from an SMS provider such as Semaphore, for real mobile codes
define('SEMAPHORE_API_KEY', getenv('SEMAPHORE_API_KEY') ?: '');
// ------------------------------------------------------------

// Never print PHP warnings into the answers (they would break the page). They go to the error log instead.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

$isHttps = !empty($_SERVER['HTTPS']) || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
session_set_cookie_params([
    'path'     => '/',
    'httponly' => true,
    'samesite' => 'Lax',
    'secure'   => $isHttps,
]);
session_start();

function respond($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data);
    exit;
}

// The JSON the browser sent. Requiring the JSON content type also blocks simple cross-site form posts.
function body() {
    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') === false) {
        respond(['ok' => false, 'error' => 'Send the request as JSON.'], 415);
    }
    $d = json_decode(file_get_contents('php://input'), true);
    return is_array($d) ? $d : [];
}

// The visitor's address. Behind Railway's proxy the real address is in X-Forwarded-For.
function client_ip() {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    if ((getenv('TRUST_PROXY') || getenv('RAILWAY_ENVIRONMENT')) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $first = trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
        if (filter_var($first, FILTER_VALIDATE_IP)) { $ip = $first; }
    }
    return substr($ip, 0, 45);
}

// True when the page is opened from your own computer
function is_local_request() {
    $host = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
    return in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true) || substr($host, -6) === '.local';
}

// Demo mode with codes shown on screen: only on localhost, unless ALLOW_DEMO_CODES=1
function demo_mode() {
    return SMS_DEV_MODE && (is_local_request() || getenv('ALLOW_DEMO_CODES') === '1');
}

/* ---------- database ---------- */
function db_connect($host, $port, $name, $user, $pass) {
    $dsn = "mysql:host=$host;port=$port;" . ($name !== null ? "dbname=$name;" : '') . 'charset=utf8mb4';
    return new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}

try {
    try {
        $pdo = db_connect($DB_HOST, $DB_PORT, $DB_NAME, $DB_USER, $DB_PASS);
    } catch (PDOException $e) {
        // Error 1049 = the database does not exist yet (fresh XAMPP). Create it.
        if (($e->errorInfo[1] ?? 0) == 1049 && preg_match('/^[A-Za-z0-9_]+$/', $DB_NAME)) {
            $tmp = db_connect($DB_HOST, $DB_PORT, null, $DB_USER, $DB_PASS);
            $tmp->exec("CREATE DATABASE IF NOT EXISTS `$DB_NAME` CHARACTER SET utf8mb4");
            $pdo = db_connect($DB_HOST, $DB_PORT, $DB_NAME, $DB_USER, $DB_PASS);
        } else {
            throw $e;
        }
    }
} catch (PDOException $e) {
    error_log('Pure Shine DB connection failed: ' . $e->getMessage());
    respond(['ok' => false, 'error' => 'Cannot connect to the database. Is MySQL running?'], 500);
}

// Create any missing tables (and the starter products) the first time the site runs
function ensure_schema($pdo) {
    $need = ['users', 'login_attempts', 'otp_codes', 'user_addresses', 'products', 'orders', 'order_items', 'messages'];
    $in   = implode(',', array_fill(0, count($need), '?'));
    $st   = $pdo->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ($in)");
    $st->execute($need);
    $haveAll = (int)$st->fetchColumn() === count($need);

    if (!$haveAll) {
        $sql = @file_get_contents(__DIR__ . '/schema.sql');
        if ($sql === false) { return; }
        $parts = explode('-- @@SEED@@', $sql, 2);
        $pdo->exec($parts[0]);
        if (isset($parts[1]) && (int)$pdo->query('SELECT COUNT(*) FROM products')->fetchColumn() === 0) {
            $pdo->exec($parts[1]);
        }
    }

    // Older databases may be missing the admin flag
    $st = $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'is_admin'");
    if ((int)$st->fetchColumn() === 0) {
        $pdo->exec('ALTER TABLE users ADD COLUMN is_admin TINYINT(1) NOT NULL DEFAULT 0');
    }
}
try { ensure_schema($pdo); } catch (PDOException $e) { error_log('Pure Shine schema setup failed: ' . $e->getMessage()); }

// The logged in customer, or null
function current_user($pdo) {
    if (empty($_SESSION['uid'])) { return null; }
    try {
        $st = $pdo->prepare('SELECT id, name, email, phone FROM users WHERE id = ?');
        $st->execute([$_SESSION['uid']]);
        return $st->fetch() ?: null;
    } catch (PDOException $e) {
        return null; // users table not created yet
    }
}
