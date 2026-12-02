<?php
// ------------------------------------------------------------
// Pure Shine settings
// ------------------------------------------------------------
// Database: reads Railway variables, falls back to XAMPP defaults locally
$DB_HOST = getenv('DB_HOST') ?: 'localhost';
$DB_PORT = getenv('DB_PORT') ?: '3306';
$DB_NAME = getenv('DB_NAME') ?: 'pure_shine';
$DB_USER = getenv('DB_USER') ?: 'root';
$DB_PASS = getenv('DB_PASS') !== false ? getenv('DB_PASS') : '';

// Google sign in: paste your OAuth Client ID here (see the setup steps).
// Leave it empty and the Google button will say it is not set up yet.
define('GOOGLE_CLIENT_ID', '');

// true  = demo mode. No SMS or email is sent; the 6-digit code is shown on screen.
// false = real mode. You must set up SMS and email sending first (see deliver_code in auth.php).
define('SMS_DEV_MODE', true);

// Optional: API key from an SMS provider such as Semaphore, for real mobile codes
define('SEMAPHORE_API_KEY', '');
// ------------------------------------------------------------

// Never print PHP warnings into the answers (they would break the page). They go to XAMPP's error log instead.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=utf-8');

session_set_cookie_params([
    'path'     => '/',
    'httponly' => true,
    'samesite' => 'Lax',
    'secure'   => !empty($_SERVER['HTTPS']) || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'),
]);
session_start();

function respond($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data);
    exit;
}

function body() {
    $d = json_decode(file_get_contents('php://input'), true);
    return is_array($d) ? $d : [];
}

try {
    $pdo = new PDO(
        "mysql:host=$DB_HOST;port=$DB_PORT;dbname=$DB_NAME;charset=utf8mb4",
        $DB_USER,
        $DB_PASS,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );
} catch (PDOException $e) {
    respond(['ok' => false, 'error' => 'Cannot connect to the database. Is MySQL running?'], 500);
}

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
