<?php
require 'config.php';
require 'helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['ok' => false, 'error' => 'Use POST.'], 405);
}

$user = current_user($pdo);
if (!$user) {
    respond(['ok' => false, 'error' => 'Please log in first.', 'login' => true], 401);
}
$uid    = (int)$user['id'];
$d      = body();
$action = $d['action'] ?? '';

/* ================= helpers ================= */

function list_addresses($pdo, $uid) {
    $st = $pdo->prepare('SELECT * FROM user_addresses WHERE user_id = ? ORDER BY is_default DESC, id ASC');
    $st->execute([$uid]);
    $out = [];
    foreach ($st->fetchAll() as $a) {
        $out[] = [
            'id'         => (int)$a['id'],
            'label'      => $a['label'],
            'recipient'  => $a['recipient'],
            'phone'      => $a['phone'],
            'line1'      => $a['line1'],
            'barangay'   => $a['barangay'],
            'city'       => $a['city'],
            'province'   => $a['province'],
            'postal'     => $a['postal'],
            'notes'      => $a['notes'],
            'lat'        => $a['lat'] !== null ? (float)$a['lat'] : null,
            'lng'        => $a['lng'] !== null ? (float)$a['lng'] : null,
            'is_default' => (bool)$a['is_default'],
        ];
    }
    return $out;
}

function text_field($d, $key, $max) {
    $v = trim(preg_replace('/\s+/', ' ', (string)($d[$key] ?? '')));
    return mb_strlen($v) <= $max ? $v : null;
}

try {

    /* ---------- load everything the page needs ---------- */
    if ($action === 'load') {
        $u = user_by_id($pdo, $uid);
        respond([
            'ok' => true,
            'user' => [
                'name'           => $u['name'],
                'email'          => $u['email'],
                'phone'          => $u['phone'],
                'phone_verified' => (bool)$u['phone_verified'],
                'has_password'   => !empty($u['password_hash']),
                'has_google'     => !empty($u['google_id']),
                'since'          => $u['created_at'],
            ],
            'addresses' => list_addresses($pdo, $uid),
        ]);
    }

    /* ---------- name and email ---------- */
    if ($action === 'profile_save') {
        $u     = user_by_id($pdo, $uid);
        $name  = clean_name($d['name'] ?? '');
        $email = strtolower(trim($d['email'] ?? ''));

        if (!$name) { respond(['ok' => false, 'error' => 'Enter your name.'], 422); }
        if ($email === '' && empty($u['phone'])) {
            respond(['ok' => false, 'error' => 'Keep at least an email or a mobile number on your account.'], 422);
        }
        if ($email !== '' && (strlen($email) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
            respond(['ok' => false, 'error' => 'Enter a valid email address.'], 422);
        }

        $changedEmail = ($email !== strtolower((string)$u['email']));
        if ($changedEmail) {
            // Changing the email needs the current password (if the account has one)
            if (!empty($u['password_hash'])) {
                $key = 'pw:' . $uid;
                if (too_many_attempts($pdo, $key)) { respond(['ok' => false, 'error' => 'Too many tries. Please wait 15 minutes.'], 429); }
                if (!password_verify((string)($d['password'] ?? ''), $u['password_hash'])) {
                    record_failure($pdo, $key);
                    respond(['ok' => false, 'error' => 'Enter your current password to change your email.'], 401);
                }
                clear_failures($pdo, $key);
            }
            if ($email !== '') {
                $st = $pdo->prepare('SELECT id FROM users WHERE email = ? AND id <> ?');
                $st->execute([$email, $uid]);
                if ($st->fetch()) { respond(['ok' => false, 'error' => 'Another account already uses that email.'], 409); }
            }
        }

        $pdo->prepare('UPDATE users SET name = ?, email = ? WHERE id = ?')
            ->execute([$name, $email === '' ? null : $email, $uid]);
        respond(['ok' => true, 'name' => $name, 'email' => $email === '' ? null : $email]);
    }

    /* ---------- change mobile number: step 1, send a code to the new number ---------- */
    if ($action === 'phone_change_start') {
        $phone = normalize_phone($d['phone'] ?? '');
        if (!$phone) { respond(['ok' => false, 'error' => 'Enter a valid Philippine mobile number, like 0917 123 4567.'], 422); }

        $st = $pdo->prepare('SELECT id FROM users WHERE phone = ? AND id <> ?');
        $st->execute([$phone, $uid]);
        if ($st->fetch()) { respond(['ok' => false, 'error' => 'Another account already uses that mobile number.'], 409); }

        $_SESSION['pending_phone'] = $phone;
        $code = make_code($pdo, $phone, 'phonechg');
        code_response($phone, $code, ['phone' => $phone]);
    }

    /* ---------- change mobile number: step 2, check the code ---------- */
    if ($action === 'phone_change_verify') {
        $phone = $_SESSION['pending_phone'] ?? null;
        if (!$phone) { respond(['ok' => false, 'error' => 'That request expired. Please start again.'], 400); }

        $code = preg_replace('/\D/', '', (string)($d['code'] ?? ''));
        if (!check_code($pdo, $phone, 'phonechg', $code)) {
            respond(['ok' => false, 'error' => 'That code is wrong or has expired.'], 401);
        }
        $st = $pdo->prepare('SELECT id FROM users WHERE phone = ? AND id <> ?');
        $st->execute([$phone, $uid]);
        if ($st->fetch()) { respond(['ok' => false, 'error' => 'Another account already uses that mobile number.'], 409); }
        $pdo->prepare('UPDATE users SET phone = ?, phone_verified = 1 WHERE id = ?')->execute([$phone, $uid]);
        unset($_SESSION['pending_phone']);
        respond(['ok' => true, 'phone' => $phone]);
    }

    /* ---------- change or set the password ---------- */
    if ($action === 'password_save') {
        $u   = user_by_id($pdo, $uid);
        $new = (string)($d['password'] ?? '');
        if (!valid_password($new)) { respond(['ok' => false, 'error' => 'Your new password must be 8 to 72 characters long.'], 422); }

        if (!empty($u['password_hash'])) {
            $key = 'pw:' . $uid;
            if (too_many_attempts($pdo, $key)) { respond(['ok' => false, 'error' => 'Too many tries. Please wait 15 minutes.'], 429); }
            if (!password_verify((string)($d['current'] ?? ''), $u['password_hash'])) {
                record_failure($pdo, $key);
                respond(['ok' => false, 'error' => 'Your current password is wrong.'], 401);
            }
            clear_failures($pdo, $key);
        }

        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $uid]);
        session_regenerate_id(true);
        respond(['ok' => true]);
    }

    /* ---------- delivery addresses ---------- */
    if ($action === 'address_save') {
        $id        = (int)($d['id'] ?? 0);
        $label     = in_array($d['label'] ?? '', ['Home', 'Work', 'Other'], true) ? $d['label'] : 'Other';
        $recipient = clean_name($d['recipient'] ?? '');
        $phone     = normalize_phone($d['phone'] ?? '');
        $line1     = text_field($d, 'line1', 150);
        $barangay  = text_field($d, 'barangay', 100);
        $city      = text_field($d, 'city', 100);
        $province  = text_field($d, 'province', 100);
        $postal    = text_field($d, 'postal', 10);
        $notes     = text_field($d, 'notes', 200);

        if (!$recipient) { respond(['ok' => false, 'error' => 'Enter the name of the person who will receive the order.'], 422); }
        if (!$phone)     { respond(['ok' => false, 'error' => 'Enter a valid Philippine mobile number for the rider to call.'], 422); }
        if (!$line1)     { respond(['ok' => false, 'error' => 'Enter the house number and street.'], 422); }
        if (!$barangay)  { respond(['ok' => false, 'error' => 'Enter your barangay.'], 422); }
        if (!$city)      { respond(['ok' => false, 'error' => 'Enter your city or municipality.'], 422); }
        if (!$province)  { respond(['ok' => false, 'error' => 'Enter your province.'], 422); }
        if ($postal === null || ($postal !== '' && !preg_match('/^\d{4}$/', $postal))) {
            respond(['ok' => false, 'error' => 'The postal code should be 4 digits.'], 422);
        }
        if ($notes === null) { respond(['ok' => false, 'error' => 'Delivery notes are too long (200 characters at most).'], 422); }

        // Optional map pin
        $lat = $lng = null;
        if (isset($d['lat'], $d['lng']) && $d['lat'] !== '' && $d['lng'] !== '') {
            $la = (float)$d['lat']; $ln = (float)$d['lng'];
            if ($la >= -90 && $la <= 90 && $ln >= -180 && $ln <= 180) { $lat = round($la, 6); $lng = round($ln, 6); }
        }

        $st = $pdo->prepare('SELECT COUNT(*) FROM user_addresses WHERE user_id = ?');
        $st->execute([$uid]);
        $count = (int)$st->fetchColumn();

        $existing = null;
        if ($id) {
            $st = $pdo->prepare('SELECT * FROM user_addresses WHERE id = ? AND user_id = ?');
            $st->execute([$id, $uid]);
            $existing = $st->fetch();
            if (!$existing) { respond(['ok' => false, 'error' => 'That address was not found.'], 404); }
        } elseif ($count >= 5) {
            respond(['ok' => false, 'error' => 'You can save up to 5 addresses. Delete one to add another.'], 409);
        }

        $makeDefault = !empty($d['is_default']) || (!$id && $count === 0);

        $pdo->beginTransaction();
        if ($makeDefault) {
            $pdo->prepare('UPDATE user_addresses SET is_default = 0 WHERE user_id = ?')->execute([$uid]);
        }
        $isDefault = $makeDefault ? 1 : ($existing ? (int)$existing['is_default'] : 0);
        $values = [$label, $recipient, $phone, $line1, $barangay, $city, $province, $postal === '' ? null : $postal, $notes === '' ? null : $notes, $lat, $lng, $isDefault];

        if ($existing) {
            $pdo->prepare('UPDATE user_addresses SET label=?, recipient=?, phone=?, line1=?, barangay=?, city=?, province=?, postal=?, notes=?, lat=?, lng=?, is_default=? WHERE id=? AND user_id=?')
                ->execute(array_merge($values, [$id, $uid]));
        } else {
            $pdo->prepare('INSERT INTO user_addresses (label, recipient, phone, line1, barangay, city, province, postal, notes, lat, lng, is_default, user_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute(array_merge($values, [$uid]));
        }
        $pdo->commit();
        respond(['ok' => true, 'addresses' => list_addresses($pdo, $uid)]);
    }

    if ($action === 'address_default') {
        $id = (int)($d['id'] ?? 0);
        $st = $pdo->prepare('SELECT id FROM user_addresses WHERE id = ? AND user_id = ?');
        $st->execute([$id, $uid]);
        if (!$st->fetch()) { respond(['ok' => false, 'error' => 'That address was not found.'], 404); }

        $pdo->beginTransaction();
        $pdo->prepare('UPDATE user_addresses SET is_default = 0 WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('UPDATE user_addresses SET is_default = 1 WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
        $pdo->commit();
        respond(['ok' => true, 'addresses' => list_addresses($pdo, $uid)]);
    }

    if ($action === 'address_delete') {
        $id = (int)($d['id'] ?? 0);
        $pdo->prepare('DELETE FROM user_addresses WHERE id = ? AND user_id = ?')->execute([$id, $uid]);

        // If the default was deleted, make the oldest remaining address the default
        $st = $pdo->prepare('SELECT COUNT(*) FROM user_addresses WHERE user_id = ? AND is_default = 1');
        $st->execute([$uid]);
        if ((int)$st->fetchColumn() === 0) {
            $pdo->prepare('UPDATE user_addresses SET is_default = 1 WHERE user_id = ? ORDER BY id ASC LIMIT 1')->execute([$uid]);
        }
        respond(['ok' => true, 'addresses' => list_addresses($pdo, $uid)]);
    }

    /* ---------- order history ---------- */
    if ($action === 'orders') {
        $st = $pdo->prepare('SELECT id, order_code, status, payment_method, total, created_at FROM orders WHERE user_id = ? ORDER BY id DESC LIMIT 20');
        $st->execute([$uid]);
        $orders = $st->fetchAll();

        $itemsBy = [];
        if ($orders) {
            $ids = array_map(function ($o) { return (int)$o['id']; }, $orders);
            $in  = implode(',', array_fill(0, count($ids), '?'));
            $st  = $pdo->prepare("SELECT order_id, product_name, price, qty FROM order_items WHERE order_id IN ($in)");
            $st->execute($ids);
            foreach ($st->fetchAll() as $it) {
                $itemsBy[(int)$it['order_id']][] = ['name' => $it['product_name'], 'price' => (float)$it['price'], 'qty' => (int)$it['qty']];
            }
        }

        $out = [];
        foreach ($orders as $o) {
            $out[] = [
                'code'    => $o['order_code'],
                'status'  => $o['status'],
                'payment' => $o['payment_method'],
                'total'   => (float)$o['total'],
                'date'    => $o['created_at'],
                'items'   => $itemsBy[(int)$o['id']] ?? [],
            ];
        }
        respond(['ok' => true, 'orders' => $out]);
    }

    /* ---------- delete the account ---------- */
    if ($action === 'delete_account') {
        $u = user_by_id($pdo, $uid);
        if (strtoupper(trim((string)($d['confirm'] ?? ''))) !== 'DELETE') {
            respond(['ok' => false, 'error' => 'Type DELETE to confirm.'], 422);
        }
        if (!empty($u['password_hash'])) {
            $key = 'pw:' . $uid;
            if (too_many_attempts($pdo, $key)) { respond(['ok' => false, 'error' => 'Too many tries. Please wait 15 minutes.'], 429); }
            if (!password_verify((string)($d['password'] ?? ''), $u['password_hash'])) {
                record_failure($pdo, $key);
                respond(['ok' => false, 'error' => 'Your password is wrong.'], 401);
            }
            clear_failures($pdo, $key);
        }

        $pdo->beginTransaction();
        foreach (array_filter([$u['email'], $u['phone']]) as $target) {
            $pdo->prepare('DELETE FROM otp_codes WHERE target = ?')->execute([$target]);
        }
        // Past orders stay in the shop's records, but are no longer linked to a person
        $pdo->prepare('UPDATE orders SET user_id = NULL WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM user_addresses WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
        $pdo->commit();
        clear_failures($pdo, 'pw:' . $uid);

        $_SESSION = [];
        session_destroy();
        respond(['ok' => true]);
    }

    respond(['ok' => false, 'error' => 'Unknown action.'], 400);

} catch (PDOException $e) {
    // PDOException must be caught before RuntimeException, because it is a kind of RuntimeException
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    if ($e->getCode() === '23000') {
        respond(['ok' => false, 'error' => 'Another account already uses that.'], 409);
    }
    error_log('Pure Shine account failed: ' . $e->getMessage());
    respond(['ok' => false, 'error' => 'Something went wrong. Please try again.'], 500);
} catch (RuntimeException $e) {
    respond(['ok' => false, 'error' => $e->getMessage()], 429);
}
