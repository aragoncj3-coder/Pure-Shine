<?php
require 'config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['ok' => false, 'error' => 'Use POST.'], 405);
}

// Only logged in customers can place an order
$user = current_user($pdo);
if (!$user) {
    respond(['ok' => false, 'error' => 'Please log in to place an order.', 'login' => true], 401);
}

$d       = body();
$name    = trim((string)($d['name'] ?? ''));
$phone   = trim((string)($d['phone'] ?? ''));
$address = trim((string)($d['address'] ?? ''));
$method  = $d['method'] ?? '';
$items   = $d['items'] ?? [];

if ($name === '' || $phone === '' || $address === '') {
    respond(['ok' => false, 'error' => 'Please fill in your name, mobile number and address.'], 422);
}
if (mb_strlen($name) > 100 || mb_strlen($address) > 500) {
    respond(['ok' => false, 'error' => 'Your name or address is too long.'], 422);
}
if (!preg_match('/^[0-9+\s-]{10,15}$/', $phone)) {
    respond(['ok' => false, 'error' => 'Enter a valid mobile number.'], 422);
}
if (!in_array($method, ['GCash', 'Cash on Delivery'], true)) {
    respond(['ok' => false, 'error' => 'Choose a payment method.'], 422);
}
if (!is_array($items) || count($items) === 0 || count($items) > 100) {
    respond(['ok' => false, 'error' => 'Your cart is empty.'], 422);
}

// Merge repeated products so the same item cannot be counted twice
$wanted = [];
foreach ($items as $it) {
    $id  = (int)($it['id'] ?? 0);
    $qty = (int)($it['qty'] ?? 0);
    if ($id < 1 || $qty < 1 || $qty > 1000) {
        respond(['ok' => false, 'error' => 'Invalid item in your cart.'], 422);
    }
    $wanted[$id] = ($wanted[$id] ?? 0) + $qty;
}
ksort($wanted); // always lock products in the same order, so two orders cannot block each other

$userId = (int)$user['id'];

try {
    $pdo->beginTransaction();

    // Prices and stock come from the database, never from the browser
    $select = $pdo->prepare('SELECT id, name, price, stock FROM products WHERE id = ? FOR UPDATE');
    $cents  = 0; // add up in whole centavos so the total is never off by a cent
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
        $cents  += (int)round(((float)$p['price']) * 100) * $qty;
        $lines[] = [$p, $qty];
    }
    $total = $cents / 100;

    // A short random order number; try again in the rare case it already exists
    $exists = $pdo->prepare('SELECT 1 FROM orders WHERE order_code = ?');
    $code = '';
    for ($try = 0; $try < 10; $try++) {
        $code = 'PS-' . random_int(100000, 999999);
        $exists->execute([$code]);
        if (!$exists->fetchColumn()) { break; }
        $code = '';
    }
    if ($code === '') { throw new RuntimeException('Could not create an order number. Please try again.'); }

    $status = ($method === 'GCash') ? 'Waiting for payment check' : 'To be paid on delivery';

    $pdo->prepare(
        'INSERT INTO orders (order_code, customer_name, phone, address, payment_method, gcash_ref, status, total, user_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([$code, $name, $phone, $address, $method, null, $status, number_format($total, 2, '.', ''), $userId]);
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
    error_log('Pure Shine order failed: ' . $e->getMessage());
    respond(['ok' => false, 'error' => 'Could not save your order. Please try again.'], 500);
} catch (RuntimeException $e) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    respond(['ok' => false, 'error' => $e->getMessage()], 409);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    error_log('Pure Shine order failed: ' . $e->getMessage());
    respond(['ok' => false, 'error' => 'Could not save your order. Please try again.'], 500);
}
