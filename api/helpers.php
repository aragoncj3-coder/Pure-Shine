<?php
// Shared helpers for auth.php and account.php. Load config.php first.

/* ================= helpers ================= */

function public_user($u) {
    return ['id' => (int)$u['id'], 'name' => $u['name'], 'email' => $u['email'], 'phone' => $u['phone']];
}

function user_by_id($pdo, $id) {
    $st = $pdo->prepare('SELECT * FROM users WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch();
}

function login_as($u) {
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id'];
}

// Philippine mobile numbers: 09171234567, 639171234567 or +639171234567 -> +639171234567
function normalize_phone($raw) {
    $p = preg_replace('/[\s()-]/', '', (string)$raw);
    if (preg_match('/^09\d{9}$/', $p))    { return '+63' . substr($p, 1); }
    if (preg_match('/^639\d{9}$/', $p))   { return '+' . $p; }
    if (preg_match('/^\+639\d{9}$/', $p)) { return $p; }
    return null;
}

// Find a user by email or mobile number. Returns [user or null, normalized key or null]
function find_user($pdo, $identifier) {
    $identifier = trim((string)$identifier);
    if (strpos($identifier, '@') !== false) {
        $key = strtolower($identifier);
        $st  = $pdo->prepare('SELECT * FROM users WHERE email = ?');
    } else {
        $key = normalize_phone($identifier);
        if (!$key) { return [null, null]; }
        $st = $pdo->prepare('SELECT * FROM users WHERE phone = ?');
    }
    $st->execute([$key]);
    return [$st->fetch() ?: null, $key];
}

function valid_password($pw) {
    return strlen($pw) >= 8 && strlen($pw) <= 72;
}

function clean_name($n) {
    $n = trim(preg_replace('/\s+/', ' ', (string)$n));
    return (mb_strlen($n) >= 1 && mb_strlen($n) <= 100) ? $n : null;
}

/* ---------- slow down password guessing ---------- */
function too_many_attempts($pdo, $key, $limit = 8) {
    $st = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE identifier = ? AND attempted_at > (NOW() - INTERVAL 15 MINUTE)');
    $st->execute([substr($key, 0, 255)]);
    return (int)$st->fetchColumn() >= $limit;
}
function record_failure($pdo, $key) {
    $pdo->prepare('INSERT INTO login_attempts (identifier) VALUES (?)')->execute([substr($key, 0, 255)]);
    // Tidy up old rows now and then so the table does not grow forever
    if (random_int(1, 50) === 1) {
        $pdo->exec('DELETE FROM login_attempts WHERE attempted_at < (NOW() - INTERVAL 1 DAY)');
        $pdo->exec('DELETE FROM otp_codes WHERE expires_at < (NOW() - INTERVAL 1 DAY)');
    }
}
function clear_failures($pdo, $key) {
    $pdo->prepare('DELETE FROM login_attempts WHERE identifier = ?')->execute([substr($key, 0, 255)]);
}

/* ---------- one-time codes ---------- */
function code_hash($code, $target, $purpose) {
    return hash('sha256', $code . '|' . $target . '|' . $purpose);
}

function make_code($pdo, $target, $purpose) {
    $st = $pdo->prepare('SELECT COUNT(*) FROM otp_codes WHERE target = ? AND purpose = ? AND created_at > (NOW() - INTERVAL 60 SECOND)');
    $st->execute([$target, $purpose]);
    if ((int)$st->fetchColumn() > 0) {
        throw new RuntimeException('Please wait a minute before asking for a new code.');
    }
    $pdo->prepare('UPDATE otp_codes SET used = 1 WHERE target = ? AND purpose = ? AND used = 0')->execute([$target, $purpose]);

    $code = (string)random_int(100000, 999999);
    $pdo->prepare('INSERT INTO otp_codes (target, purpose, code_hash, expires_at) VALUES (?, ?, ?, NOW() + INTERVAL 10 MINUTE)')
        ->execute([$target, $purpose, code_hash($code, $target, $purpose)]);
    return $code;
}

function check_code($pdo, $target, $purpose, $code) {
    $st = $pdo->prepare('SELECT id, code_hash, attempts FROM otp_codes WHERE target = ? AND purpose = ? AND used = 0 AND expires_at > NOW() ORDER BY id DESC LIMIT 1');
    $st->execute([$target, $purpose]);
    $row = $st->fetch();
    if (!$row || (int)$row['attempts'] >= 5) { return false; }

    $pdo->prepare('UPDATE otp_codes SET attempts = attempts + 1 WHERE id = ?')->execute([$row['id']]);
    if (!hash_equals($row['code_hash'], code_hash($code, $target, $purpose))) { return false; }

    $pdo->prepare('UPDATE otp_codes SET used = 1 WHERE id = ?')->execute([$row['id']]);
    return true;
}

// Sends the code by SMS (mobile) or email. Returns true when it was sent.
function deliver_code($target, $code) {
    $text = "Pure Shine: your code is $code. It expires in 10 minutes. Do not share it with anyone.";

    // Demo mode: nothing is sent, the code is shown on the page instead
    if (demo_mode()) { return true; }

    // Email. PHP's mail() only works if XAMPP's sendmail is set up; for a live shop use PHPMailer with SMTP.
    if (strpos($target, '@') !== false) {
        return @mail($target, 'Your Pure Shine code', $text, 'From: no-reply@pureshine.local');
    }

    // SMS through Semaphore (check Semaphore's documentation for the current format)
    if (SEMAPHORE_API_KEY !== '' && function_exists('curl_init')) {
        $ch = curl_init('https://api.semaphore.co/api/v4/messages');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_POSTFIELDS     => http_build_query([
                'apikey'  => SEMAPHORE_API_KEY,
                'number'  => ltrim($target, '+'),
                'message' => $text,
            ]),
        ]);
        curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $status >= 200 && $status < 300;
    }
    return false;
}

function code_response($target, $code, $extra = []) {
    if (!deliver_code($target, $code)) {
        respond(['ok' => false, 'error' => 'We could not send the code right now. Please try again later.'], 502);
    }
    $out = ['ok' => true] + $extra;
    if (demo_mode()) { $out['dev_code'] = $code; }
    respond($out);
}

/* ---------- Google ---------- */
function verify_google($idToken) {
    if (!function_exists('curl_init')) { return null; }
    $ch = curl_init('https://oauth2.googleapis.com/tokeninfo?id_token=' . urlencode($idToken));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    $out    = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($out === false) { return null; }
    $j = json_decode($out, true);
    return ($status === 200 && is_array($j)) ? $j : false;
}
