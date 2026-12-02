<?php
require 'config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['ok' => false, 'error' => 'Use POST.'], 405);
}

$d       = body();
$name    = trim($d['name'] ?? '');
$email   = trim($d['email'] ?? '');
$message = trim($d['message'] ?? '');

if ($name === '' || $message === '') {
    respond(['ok' => false, 'error' => 'Please fill in your name and message.'], 422);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    respond(['ok' => false, 'error' => 'Enter a valid email address.'], 422);
}

$pdo->prepare('INSERT INTO messages (name, email, message) VALUES (?, ?, ?)')
    ->execute([$name, $email, $message]);

respond(['ok' => true]);