<?php
// Order tracking. A customer finds an order with its number plus the mobile number used at checkout.
// A logged in customer can open their own orders without typing the mobile number.
require 'config.php';
require 'helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['ok' => false, 'error' => 'Use POST.'], 405);
}

$d    = body();
$code = strtoupper(preg_replace('/\s+/', '', (string)($d['code'] ?? '')));
if (preg_match('/^\d{6}$/', $code)) { $code = 'PS-' . $code; }
if (!preg_match('/^PS-\d{6}$/', $code)) {
    respond(['ok' => false, 'error' => 'Enter your order number, like PS-123456.'], 422);
}

// Last 10 digits of a phone number, so 0917 123 4567 and +63 917 123 4567 match
function last10($raw) {
    return substr(preg_replace('/\D/', '', (string)$raw), -10);
}

// Where the order is in its journey: 0 placed, 1 preparing, 2 out for delivery, 3 delivered, -1 cancelled
function track_step($status) {
    if (preg_match('/cancel/i', $status))                          { return -1; }
    if (preg_match('/waiting|to be paid/i', $status))              { return 0; }
    if (preg_match('/out for delivery|on the way|shipped/i', $status)) { return 2; }
    if (preg_match('/delivered|completed/i', $status))             { return 3; }
    if (preg_match('/prepar|confirm|paid|packed/i', $status))      { return 1; }
    return 0;
}

function track_message($step, $status, $method) {
    if ($step === -1) { return 'This order was cancelled. Send us a message if you have any questions.'; }
    if ($step === 0)  {
        return $method === 'GCash'
            ? 'We received your order and we are checking your GCash payment.'
            : 'We received your order. Please prepare the exact amount for delivery.';
    }
    if ($step === 1)  { return 'We are getting your order ready.'; }
    if ($step === 2)  { return 'Your order is on its way. Keep your phone nearby so the rider can reach you.'; }
    return 'Your order was delivered. Thank you for shopping at Pure Shine!';
}

// Limit tries per visitor address and per order, so one order's mobile number cannot be guessed
$ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
$throttleIp    = 'trk-ip:' . substr($ip, 0, 45);
$throttleOrder = 'trk-order:' . $code;

try {
    if (too_many_attempts($pdo, $throttleIp) || too_many_attempts($pdo, $throttleOrder)) {
        respond(['ok' => false, 'error' => 'Too many tries. Please wait 15 minutes and try again.'], 429);
    }

    $st = $pdo->prepare('SELECT id, order_code, customer_name, phone, address, payment_method, status, total, created_at, user_id FROM orders WHERE order_code = ?');
    $st->execute([$code]);
    $o = $st->fetch();

    $user  = current_user($pdo);
    $owner = $o && $user && $o['user_id'] !== null && (int)$o['user_id'] === (int)$user['id'];

    $given   = last10($d['phone'] ?? '');
    $phoneOk = $o && strlen($given) === 10 && hash_equals(last10($o['phone']), $given);

    if (!$o || !($owner || $phoneOk)) {
        record_failure($pdo, $throttleIp);
        record_failure($pdo, $throttleOrder);
        respond(['ok' => false, 'error' => 'We could not find that order. Check the order number and the mobile number you used at checkout.'], 404);
    }

    $st = $pdo->prepare('SELECT product_name, price, qty FROM order_items WHERE order_id = ?');
    $st->execute([(int)$o['id']]);
    $items = [];
    foreach ($st->fetchAll() as $it) {
        $items[] = ['name' => $it['product_name'], 'price' => (float)$it['price'], 'qty' => (int)$it['qty']];
    }

    $step = track_step($o['status']);
    respond([
        'ok'      => true,
        'order'   => [
            'code'    => $o['order_code'],
            'status'  => $o['status'],
            'step'    => $step,
            'message' => track_message($step, $o['status'], $o['payment_method']),
            'payment' => $o['payment_method'],
            'total'   => (float)$o['total'],
            'date'    => $o['created_at'],
            'name'    => $o['customer_name'],
            'address' => $o['address'],
            'items'   => $items,
        ],
    ]);

} catch (PDOException $e) {
    respond(['ok' => false, 'error' => 'Database error. Did you import auth.sql in phpMyAdmin?'], 500);
} catch (RuntimeException $e) {
    respond(['ok' => false, 'error' => $e->getMessage()], 429);
}
