<?php
/* The contact form: saves the message for the admin and emails the business. */
require __DIR__ . '/../app/api.php';

need_post();
if (!empty($_POST['website'])) json_out(['ok' => true]); // bots fill the hidden field
if (rate_limited('contact', 5, 3600)) fail('Too many messages from this connection. Please email us directly.', 429);

$name = clean($_POST['name'] ?? '', 160);
$email = strtolower(clean($_POST['email'] ?? '', 190));
$message = clean($_POST['message'] ?? '', 5000);
if ($name === '' || !valid_email($email) || $message === '') fail('Enter your name, a valid email and a message.', 422);

$data = [
    'name' => $name,
    'email' => $email,
    'phone' => clean($_POST['phone'] ?? '', 40),
    'service' => clean($_POST['service'] ?? '', 160),
    'message' => $message,
    'status' => 'new',
    'ip' => client_ip(),
    'created_at' => now_utc(),
];
$id = insert('inquiries', $data);

$title = 'Website inquiry' . ($data['service'] ? ': ' . $data['service'] : '');
$rows = ['From' => $name, 'Email' => $email, 'Phone' => $data['phone'] ?: 'Not given', 'Service' => $data['service'] ?: 'Not given', 'Message' => $message];
$button = ['Open in admin', app_url('admin/inquiries.php?id=' . $id)];
send_mail((string) setting('notify_email', setting('email')), $title, email_text($title, ['A message came in through the contact form. Reply to this email to answer.'], $rows, $button), email_html($title, ['A message came in through the contact form. Reply to this email to answer.'], $rows, $button), $email);

json_out(['ok' => true]);
