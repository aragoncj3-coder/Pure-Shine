<?php
require 'config.php';

$rows = $pdo->query('SELECT id, name, category, price, stock FROM products ORDER BY id')->fetchAll();

$out = [];
foreach ($rows as $r) {
    $out[] = [
        'id'    => (int)$r['id'],
        'name'  => $r['name'],
        'cat'   => $r['category'],
        'price' => (float)$r['price'],
        'stock' => (int)$r['stock'],
    ];
}
respond($out);