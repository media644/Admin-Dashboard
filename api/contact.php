<?php
/* The contact form: saves the message with its contact, emails the business, and answers
   the customer (save_inquiry in app/automations.php). */
require __DIR__ . '/../app/api.php';

need_post();
if (!empty($_POST['website'])) json_out(['ok' => true]); // bots fill the hidden field
if (rate_limited('contact', 5, 3600)) fail('Too many messages from this connection. Please email us directly.', 429);

$name = clean($_POST['name'] ?? '', 160);
$email = strtolower(clean($_POST['email'] ?? '', 190));
$message = clean($_POST['message'] ?? '', 5000);
if ($name === '' || !valid_email($email) || $message === '') fail('Enter your name, a valid email and a message.', 422);

save_inquiry([
    'name' => $name,
    'email' => $email,
    'phone' => clean($_POST['phone'] ?? '', 40),
    'service' => clean($_POST['service'] ?? '', 160),
    'message' => $message,
    'ip' => client_ip(),
]);
json_out(['ok' => true]);
