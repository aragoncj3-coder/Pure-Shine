<?php
require 'config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['ok' => false, 'error' => 'Use POST.'], 405);
}

$d      = body();
$action = $d['action'] ?? '';

require 'helpers.php';

/* ================= actions ================= */

if ($action === 'config') {
    respond(['ok' => true, 'google_client_id' => GOOGLE_CLIENT_ID, 'demo' => demo_mode()]);
}

if ($action === 'me') {
    $u = current_user($pdo);
    if (!$u) { respond(['ok' => true, 'user' => null]); }
    $out = public_user($u);

    // The default delivery address, so checkout can fill itself in
    try {
        $st = $pdo->prepare('SELECT line1, barangay, city, province, postal FROM user_addresses WHERE user_id = ? ORDER BY is_default DESC, id ASC LIMIT 1');
        $st->execute([$u['id']]);
        if ($row = $st->fetch()) {
            $parts = array_filter([$row['line1'], 'Brgy. ' . $row['barangay'], $row['city'], $row['province'], $row['postal']]);
            $out['address'] = implode(', ', $parts);
        }
    } catch (PDOException $e) { /* account.sql not imported yet */ }

    respond(['ok' => true, 'user' => $out]);
}

if ($action === 'logout') {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
    respond(['ok' => true]);
}

try {

    /* ---------- sign up with email ---------- */
    if ($action === 'signup') {
        $name  = clean_name($d['name'] ?? '');
        $email = strtolower(trim($d['email'] ?? ''));
        $pw    = (string)($d['password'] ?? '');

        if (!$name)                                    { respond(['ok' => false, 'error' => 'Enter your name.'], 422); }
        if (strlen($email) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL)) { respond(['ok' => false, 'error' => 'Enter a valid email address.'], 422); }
        if (!valid_password($pw))                      { respond(['ok' => false, 'error' => 'Your password must be 8 to 72 characters long.'], 422); }

        $st = $pdo->prepare('SELECT id FROM users WHERE email = ?');
        $st->execute([$email]);
        if ($st->fetch()) { respond(['ok' => false, 'error' => 'An account with that email already exists. Try logging in.'], 409); }

        $pdo->prepare('INSERT INTO users (name, email, password_hash) VALUES (?, ?, ?)')
            ->execute([$name, $email, password_hash($pw, PASSWORD_DEFAULT)]);
        $u = user_by_id($pdo, (int)$pdo->lastInsertId());
        login_as($u);
        respond(['ok' => true, 'user' => public_user($u)]);
    }

    /* ---------- sign up with mobile number: step 1, send a code ---------- */
    if ($action === 'phone_start') {
        $name  = clean_name($d['name'] ?? '');
        $phone = normalize_phone($d['phone'] ?? '');
        $pw    = (string)($d['password'] ?? '');

        if (!$name)               { respond(['ok' => false, 'error' => 'Enter your name.'], 422); }
        if (!$phone)              { respond(['ok' => false, 'error' => 'Enter a valid Philippine mobile number, like 0917 123 4567.'], 422); }
        if (!valid_password($pw)) { respond(['ok' => false, 'error' => 'Your password must be 8 to 72 characters long.'], 422); }

        $st = $pdo->prepare('SELECT id FROM users WHERE phone = ?');
        $st->execute([$phone]);
        if ($st->fetch()) { respond(['ok' => false, 'error' => 'That mobile number already has an account. Try logging in.'], 409); }

        $_SESSION['pending_signup'] = ['name' => $name, 'phone' => $phone, 'hash' => password_hash($pw, PASSWORD_DEFAULT)];
        $code = make_code($pdo, $phone, 'signup');
        code_response($phone, $code, ['phone' => $phone]);
    }

    /* ---------- sign up with mobile number: step 2, check the code ---------- */
    if ($action === 'phone_verify') {
        $p = $_SESSION['pending_signup'] ?? null;
        if (!$p) { respond(['ok' => false, 'error' => 'Your sign up expired. Please start again.'], 400); }

        $code = preg_replace('/\D/', '', (string)($d['code'] ?? ''));
        if (!check_code($pdo, $p['phone'], 'signup', $code)) {
            respond(['ok' => false, 'error' => 'That code is wrong or has expired.'], 401);
        }

        $pdo->prepare('INSERT INTO users (name, phone, password_hash, phone_verified) VALUES (?, ?, ?, 1)')
            ->execute([$p['name'], $p['phone'], $p['hash']]);
        $u = user_by_id($pdo, (int)$pdo->lastInsertId());
        unset($_SESSION['pending_signup']);
        login_as($u);
        respond(['ok' => true, 'user' => public_user($u)]);
    }

    /* ---------- log in with email or mobile number ---------- */
    if ($action === 'login') {
        $id = trim($d['identifier'] ?? '');
        $pw = (string)($d['password'] ?? '');
        if ($id === '' || $pw === '') { respond(['ok' => false, 'error' => 'Enter your email or mobile number and your password.'], 422); }

        [$u, $key] = find_user($pdo, $id);
        $ip       = client_ip();
        // One limit per account + visitor, one per visitor overall. Typing someone else's email wrong
        // from your own device cannot lock that person out.
        $throttle   = 'login:' . ($key ?: strtolower($id)) . '|' . $ip;
        $throttleIp = 'login-ip:' . $ip;
        if (too_many_attempts($pdo, $throttle) || too_many_attempts($pdo, $throttleIp, 30)) {
            respond(['ok' => false, 'error' => 'Too many tries. Please wait 15 minutes, or reset your password.'], 429);
        }

        if (!$u || !$u['password_hash'] || !password_verify($pw, $u['password_hash'])) {
            record_failure($pdo, $throttle);
            record_failure($pdo, $throttleIp);
            respond(['ok' => false, 'error' => 'Wrong email, mobile number or password. If you signed up with Google, use the Google button.'], 401);
        }

        clear_failures($pdo, $throttle);
        login_as($u);
        respond(['ok' => true, 'user' => public_user($u)]);
    }

    /* ---------- Google ---------- */
    if ($action === 'google') {
        if (GOOGLE_CLIENT_ID === '') {
            respond(['ok' => false, 'error' => 'Google sign in is not set up yet.'], 400);
        }
        $info = verify_google((string)($d['credential'] ?? ''));
        if ($info === null) { respond(['ok' => false, 'error' => 'Could not reach Google to check your sign in. Please try again.'], 502); }

        $verified = ($info['email_verified'] ?? '') === 'true' || ($info['email_verified'] ?? false) === true;
        $issuerOk = in_array($info['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true);
        if (!$info || ($info['aud'] ?? '') !== GOOGLE_CLIENT_ID || !$issuerOk || !$verified || empty($info['sub']) || empty($info['email'])) {
            respond(['ok' => false, 'error' => 'Google sign in failed. Please try again.'], 401);
        }

        $sub   = $info['sub'];
        $email = strtolower($info['email']);
        $name  = clean_name($info['name'] ?? '') ?: strstr($email, '@', true);

        $st = $pdo->prepare('SELECT * FROM users WHERE google_id = ?');
        $st->execute([$sub]);
        $u = $st->fetch();

        if (!$u) {
            $st = $pdo->prepare('SELECT * FROM users WHERE email = ?');
            $st->execute([$email]);
            $u = $st->fetch();
            if ($u) {
                $pdo->prepare('UPDATE users SET google_id = ? WHERE id = ?')->execute([$sub, $u['id']]);
            } else {
                $pdo->prepare('INSERT INTO users (name, email, google_id) VALUES (?, ?, ?)')->execute([$name, $email, $sub]);
                $u = user_by_id($pdo, (int)$pdo->lastInsertId());
            }
        }
        login_as($u);
        respond(['ok' => true, 'user' => public_user($u)]);
    }

    /* ---------- forgot password: step 1, send a code ---------- */
    if ($action === 'forgot_start') {
        [$u, $key] = find_user($pdo, $d['identifier'] ?? '');
        if (!$key) { respond(['ok' => false, 'error' => 'Enter the email or mobile number you signed up with.'], 422); }

        $generic = ['message' => 'If an account matches that, we sent a 6-digit code. It expires in 10 minutes.'];

        // Limit requests per visitor so this cannot be used to flood someone with codes
        $ipKey = 'forgot-ip:' . client_ip();
        if (too_many_attempts($pdo, $ipKey, 10)) {
            respond(['ok' => false, 'error' => 'Too many tries. Please wait 15 minutes and try again.'], 429);
        }
        record_failure($pdo, $ipKey);

        $out = ['ok' => true] + $generic;
        if (!$u) {
            // Same answer whether or not the account exists, so nobody can check who has an account
            if (demo_mode()) { $out['demo_note'] = 'Demo mode: no account matches that, so no code was made.'; }
            respond($out);
        }

        try {
            $code = make_code($pdo, $key, 'reset');
            if (!deliver_code($key, $code)) { error_log('Pure Shine: could not deliver reset code'); }
            elseif (demo_mode()) { $out['dev_code'] = $code; }
        } catch (RuntimeException $e) {
            // Asked again within a minute: still the same generic answer
        }
        respond($out);
    }

    /* ---------- forgot password: step 2, set a new password ---------- */
    if ($action === 'forgot_reset') {
        [$u, $key] = find_user($pdo, $d['identifier'] ?? '');
        $pw   = (string)($d['password'] ?? '');
        $code = preg_replace('/\D/', '', (string)($d['code'] ?? ''));

        if (!valid_password($pw)) { respond(['ok' => false, 'error' => 'Your new password must be 8 to 72 characters long.'], 422); }

        $guessKey = 'reset:' . ($key ?: 'none') . '|' . client_ip();
        $acctKey  = 'reset-acct:' . ($key ?: 'none');
        if (too_many_attempts($pdo, $guessKey) || too_many_attempts($pdo, $acctKey, 15)) {
            respond(['ok' => false, 'error' => 'Too many tries. Please wait 15 minutes and try again.'], 429);
        }
        if (!$u || !check_code($pdo, $key, 'reset', $code)) {
            record_failure($pdo, $guessKey);
            record_failure($pdo, $acctKey);
            respond(['ok' => false, 'error' => 'That code is wrong or has expired.'], 401);
        }

        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($pw, PASSWORD_DEFAULT), $u['id']]);
        clear_failures($pdo, $guessKey);
        clear_failures($pdo, $acctKey);
        clear_failures($pdo, 'pw:' . (int)$u['id']);
        respond(['ok' => true]);
    }

    respond(['ok' => false, 'error' => 'Unknown action.'], 400);

} catch (PDOException $e) {
    // PDOException must be caught before RuntimeException, because it is a kind of RuntimeException
    if ($e->getCode() === '23000') {
        respond(['ok' => false, 'error' => 'That account already exists. Try logging in.'], 409);
    }
    respond(['ok' => false, 'error' => 'Database error. Did you import auth.sql in phpMyAdmin?'], 500);
} catch (RuntimeException $e) {
    respond(['ok' => false, 'error' => $e->getMessage()], 429);
}
