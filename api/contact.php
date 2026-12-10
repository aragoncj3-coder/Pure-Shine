<?php
require 'config.php';
require 'helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['ok' => false, 'error' => 'Use POST.'], 405);
}

$d       = body();
$name    = trim((string)($d['name'] ?? ''));
$email   = trim((string)($d['email'] ?? ''));
$message = trim((string)($d['message'] ?? ''));

if ($name === '' || $message === '') {
    respond(['ok' => false, 'error' => 'Please fill in your name and message.'], 422);
}
if (mb_strlen($name) > 100 || mb_strlen($email) > 150) {
    respond(['ok' => false, 'error' => 'Your name or email is too long.'], 422);
}
if (mb_strlen($message) > 2000) {
    respond(['ok' => false, 'error' => 'Your message is too long (2000 characters at most).'], 422);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    respond(['ok' => false, 'error' => 'Enter a valid email address.'], 422);
}

// At most 5 messages per visitor every 15 minutes, so the form cannot be used to flood the inbox
$key = 'contact:' . client_ip();
try {
    if (too_many_attempts($pdo, $key, 5)) {
        respond(['ok' => false, 'error' => 'You sent a few messages already. Please try again in 15 minutes.'], 429);
    }
    $pdo->prepare('INSERT INTO messages (name, email, message) VALUES (?, ?, ?)')
        ->execute([$name, $email, $message]);
    record_failure($pdo, $key);
} catch (PDOException $e) {
    error_log('Pure Shine contact failed: ' . $e->getMessage());
    respond(['ok' => false, 'error' => 'Could not save your message. Please try again.'], 500);
}

respond(['ok' => true]);
