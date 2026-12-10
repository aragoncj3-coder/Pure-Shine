<?php
// Admin API for Pure Shine. Put this file in the same folder as config.php (your api folder).
require 'config.php';
require 'helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['ok' => false, 'error' => 'Use POST.'], 405);
}

$d      = body();
$action = $d['action'] ?? '';

const ORDER_STATUSES = [
    'Waiting for payment check',
    'To be paid on delivery',
    'Payment confirmed',
    'Preparing',
    'Out for delivery',
    'Delivered',
    'Cancelled',
];

function is_admin($pdo) {
    $u = current_user($pdo);
    if (!$u) { return false; }
    try {
        $st = $pdo->prepare('SELECT is_admin FROM users WHERE id = ?');
        $st->execute([$u['id']]);
        return (int)$st->fetchColumn() === 1;
    } catch (PDOException $e) {
        return false; // is_admin column not added yet (run admin.sql)
    }
}

// The page uses this to decide whether to show the dashboard or the "not allowed" message
if ($action === 'me') {
    respond(['ok' => true, 'admin' => is_admin($pdo), 'statuses' => ORDER_STATUSES]);
}

if (!is_admin($pdo)) {
    respond(['ok' => false, 'error' => 'Admins only.'], 403);
}

try {

    /* ---------- dashboard numbers ---------- */
    if ($action === 'stats') {
        $one = function ($sql) use ($pdo) { return $pdo->query($sql)->fetchColumn(); };
        respond(['ok' => true, 'stats' => [
            'orders_today'    => (int)$one("SELECT COUNT(*) FROM orders WHERE DATE(created_at) = CURDATE()"),
            'to_check'        => (int)$one("SELECT COUNT(*) FROM orders WHERE status = 'Waiting for payment check'"),
            'open_orders'     => (int)$one("SELECT COUNT(*) FROM orders WHERE status NOT IN ('Delivered','Cancelled')"),
            'sales'           => (float)$one("SELECT COALESCE(SUM(total),0) FROM orders WHERE status NOT IN ('Cancelled')"),
            'low_stock'       => (int)$one("SELECT COUNT(*) FROM products WHERE stock <= 5"),
            'unread_messages' => (int)$one("SELECT COUNT(*) FROM messages WHERE is_read = 0"),
            'customers'       => (int)$one("SELECT COUNT(*) FROM users WHERE is_admin = 0"),
        ]]);
    }

    /* ---------- orders ---------- */
    if ($action === 'orders') {
        $status = (string)($d['status'] ?? '');
        if ($status !== '' && in_array($status, ORDER_STATUSES, true)) {
            $st = $pdo->prepare('SELECT * FROM orders WHERE status = ? ORDER BY id DESC LIMIT 100');
            $st->execute([$status]);
        } else {
            $st = $pdo->query('SELECT * FROM orders ORDER BY id DESC LIMIT 100');
        }
        $orders  = $st->fetchAll();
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
                'code'     => $o['order_code'],
                'customer' => $o['customer_name'],
                'phone'    => $o['phone'],
                'address'  => $o['address'],
                'payment'  => $o['payment_method'],
                'gcash_ref'=> $o['gcash_ref'],
                'status'   => $o['status'],
                'total'    => (float)$o['total'],
                'date'     => $o['created_at'],
                'items'    => $itemsBy[(int)$o['id']] ?? [],
            ];
        }
        respond(['ok' => true, 'orders' => $out]);
    }

    if ($action === 'order_status') {
        $code   = (string)($d['code'] ?? '');
        $status = (string)($d['status'] ?? '');
        if (!in_array($status, ORDER_STATUSES, true)) { respond(['ok' => false, 'error' => 'Unknown status.'], 422); }

        $pdo->beginTransaction();
        $st = $pdo->prepare('SELECT id, status FROM orders WHERE order_code = ? FOR UPDATE');
        $st->execute([$code]);
        $o = $st->fetch();
        if (!$o) { $pdo->rollBack(); respond(['ok' => false, 'error' => 'Order not found.'], 404); }
        if ($o['status'] === 'Cancelled' && $status !== 'Cancelled') {
            $pdo->rollBack();
            respond(['ok' => false, 'error' => 'A cancelled order cannot be reopened. Stock was already returned.'], 409);
        }

        // Cancelling puts the items back into stock
        if ($status === 'Cancelled' && $o['status'] !== 'Cancelled') {
            $st = $pdo->prepare('SELECT product_id, qty FROM order_items WHERE order_id = ?');
            $st->execute([$o['id']]);
            $give = $pdo->prepare('UPDATE products SET stock = stock + ? WHERE id = ?');
            foreach ($st->fetchAll() as $it) { $give->execute([(int)$it['qty'], (int)$it['product_id']]); }
        }
        $pdo->prepare('UPDATE orders SET status = ? WHERE id = ?')->execute([$status, $o['id']]);
        $pdo->commit();
        respond(['ok' => true]);
    }

    /* ---------- products ---------- */
    if ($action === 'products') {
        $rows = $pdo->query('SELECT id, name, category, price, stock FROM products ORDER BY id')->fetchAll();
        foreach ($rows as &$r) { $r['id'] = (int)$r['id']; $r['price'] = (float)$r['price']; $r['stock'] = (int)$r['stock']; }
        respond(['ok' => true, 'products' => $rows]);
    }

    if ($action === 'product_save') {
        $id    = (int)($d['id'] ?? 0);
        $name  = trim((string)($d['name'] ?? ''));
        $cat   = trim((string)($d['category'] ?? ''));
        $price = $d['price'] ?? '';
        $stock = $d['stock'] ?? '';

        if ($name === '' || mb_strlen($name) > 150) { respond(['ok' => false, 'error' => 'Enter a product name (150 characters at most).'], 422); }
        if ($cat === '' || mb_strlen($cat) > 100)   { respond(['ok' => false, 'error' => 'Enter a category.'], 422); }
        if (!is_numeric($price) || $price < 0)      { respond(['ok' => false, 'error' => 'Enter a valid price.'], 422); }
        if (!is_numeric($stock) || $stock < 0 || (int)$stock != $stock) { respond(['ok' => false, 'error' => 'Stock must be a whole number, 0 or more.'], 422); }

        if ($id) {
            $pdo->prepare('UPDATE products SET name = ?, category = ?, price = ?, stock = ? WHERE id = ?')
                ->execute([$name, $cat, round((float)$price, 2), (int)$stock, $id]);
        } else {
            $pdo->prepare('INSERT INTO products (name, category, price, stock) VALUES (?, ?, ?, ?)')
                ->execute([$name, $cat, round((float)$price, 2), (int)$stock]);
        }
        respond(['ok' => true]);
    }

    if ($action === 'product_delete') {
        $id = (int)($d['id'] ?? 0);
        try {
            $pdo->prepare('DELETE FROM products WHERE id = ?')->execute([$id]);
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            respond(['ok' => false, 'error' => 'This product is in past orders and cannot be deleted. Set its stock to 0 instead.'], 409);
        }
        respond(['ok' => true]);
    }

    /* ---------- contact messages ---------- */
    if ($action === 'messages') {
        $rows = $pdo->query('SELECT id, name, email, message, is_read, created_at FROM messages ORDER BY id DESC LIMIT 100')->fetchAll();
        foreach ($rows as &$r) { $r['id'] = (int)$r['id']; $r['is_read'] = (bool)$r['is_read']; }
        respond(['ok' => true, 'messages' => $rows]);
    }

    if ($action === 'message_read') {
        $pdo->prepare('UPDATE messages SET is_read = ? WHERE id = ?')->execute([!empty($d['read']) ? 1 : 0, (int)($d['id'] ?? 0)]);
        respond(['ok' => true]);
    }

    if ($action === 'message_delete') {
        $pdo->prepare('DELETE FROM messages WHERE id = ?')->execute([(int)($d['id'] ?? 0)]);
        respond(['ok' => true]);
    }

    /* ---------- customers (view only) ---------- */
    if ($action === 'customers') {
        $rows = $pdo->query(
            'SELECT u.id, u.name, u.email, u.phone, u.created_at,
                    (SELECT COUNT(*) FROM orders o WHERE o.user_id = u.id) AS orders
             FROM users u WHERE u.is_admin = 0 ORDER BY u.id DESC LIMIT 200'
        )->fetchAll();
        foreach ($rows as &$r) { $r['id'] = (int)$r['id']; $r['orders'] = (int)$r['orders']; }
        respond(['ok' => true, 'customers' => $rows]);
    }

    respond(['ok' => false, 'error' => 'Unknown action.'], 400);

} catch (PDOException $e) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    error_log('Pure Shine admin failed: ' . $e->getMessage());
    respond(['ok' => false, 'error' => 'Something went wrong. Please try again.'], 500);
}