<?php
require 'config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['ok' => false, 'error' => 'Use POST.'], 405);
}

$d       = body();
$name    = trim($d['name'] ?? '');
$phone   = trim($d['phone'] ?? '');
$address = trim($d['address'] ?? '');
$method  = $d['method'] ?? '';
$ref     = preg_replace('/\s+/', '', $d['ref'] ?? '');
$items   = $d['items'] ?? [];

if ($name === '' || $phone === '' || $address === '') {
    respond(['ok' => false, 'error' => 'Please fill in your name, mobile number and address.'], 422);
}
if (!preg_match('/^[0-9+\s-]{10,15}$/', $phone)) {
    respond(['ok' => false, 'error' => 'Enter a valid mobile number.'], 422);
}
if (!in_array($method, ['GCash', 'Cash on Delivery'], true)) {
    respond(['ok' => false, 'error' => 'Choose a payment method.'], 422);
}
if ($method === 'GCash' && !preg_match('/^[0-9]{10,16}$/', $ref)) {
    respond(['ok' => false, 'error' => 'Enter the reference number from your GCash receipt (numbers only).'], 422);
}
if (!is_array($items) || count($items) === 0) {
    respond(['ok' => false, 'error' => 'Your cart is empty.'], 422);
}

// Merge repeated products so the same item cannot be counted twice
$wanted = [];
foreach ($items as $it) {
    $id  = (int)($it['id'] ?? 0);
    $qty = (int)($it['qty'] ?? 0);
    if ($id < 1 || $qty < 1) {
        respond(['ok' => false, 'error' => 'Invalid item in your cart.'], 422);
    }
    $wanted[$id] = ($wanted[$id] ?? 0) + $qty;
}

// Link the order to the logged in customer, if there is one
$user   = current_user($pdo);
$userId = $user ? (int)$user['id'] : null;

try {
    $pdo->beginTransaction();

    // Prices and stock come from the database, never from the browser
    $select = $pdo->prepare('SELECT id, name, price, stock FROM products WHERE id = ? FOR UPDATE');
    $total  = 0;
    $lines  = [];

    foreach ($wanted as $id => $qty) {
        $select->execute([$id]);
        $p = $select->fetch();
        if (!$p) {
            throw new RuntimeException('A product in your cart no longer exists.');
        }
        if ((int)$p['stock'] < $qty) {
            throw new RuntimeException('Not enough stock for ' . $p['name'] . '. Only ' . (int)$p['stock'] . ' left.');
        }
        $total  += $p['price'] * $qty;
        $lines[] = [$p, $qty];
    }

    $code   = 'PS-' . random_int(100000, 999999);
    $status = ($method === 'GCash') ? 'Waiting for payment check' : 'To be paid on delivery';

    $pdo->prepare(
        'INSERT INTO orders (order_code, customer_name, phone, address, payment_method, gcash_ref, status, total, user_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$code, $name, $phone, $address, $method, $method === 'GCash' ? $ref : null, $status, $total, $userId]);
    $orderId = (int)$pdo->lastInsertId();

    $addItem   = $pdo->prepare('INSERT INTO order_items (order_id, product_id, product_name, price, qty) VALUES (?, ?, ?, ?, ?)');
    $takeStock = $pdo->prepare('UPDATE products SET stock = stock - ? WHERE id = ?');

    foreach ($lines as [$p, $qty]) {
        $addItem->execute([$orderId, $p['id'], $p['name'], $p['price'], $qty]);
        $takeStock->execute([$qty, $p['id']]);
    }

    $pdo->commit();
    respond(['ok' => true, 'order_code' => $code, 'total' => (float)$total, 'status' => $status]);

} catch (PDOException $e) {
    // Caught first because PDOException is a kind of RuntimeException; never show database details
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    respond(['ok' => false, 'error' => 'Could not save your order. Did you import auth.sql in phpMyAdmin?'], 500);
} catch (RuntimeException $e) {
    $pdo->rollBack();
    respond(['ok' => false, 'error' => $e->getMessage()], 409);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    respond(['ok' => false, 'error' => 'Could not save your order. Please try again.'], 500);
}
