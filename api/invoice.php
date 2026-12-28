<?php
/* A customer's invoice as a PDF: ?ref=CDI-XXXXXX&t=token (&n=INV-2026-0001 for an
   older one, &download=1 to save it instead of opening it). */
require __DIR__ . '/../app/api.php';

if (rate_limited('invoice', 60, 600)) fail('Too many requests. Wait a minute and try again.', 429);
$b = booking_by_ref((string) ($_GET['ref'] ?? ''), (string) ($_GET['t'] ?? ''));
if (!$b) fail('We couldn\'t find that booking. Check the link in your email.', 404);
$n = strtoupper(clean($_GET['n'] ?? '', 30));
$inv = $n !== '' ? row('SELECT * FROM invoices WHERE booking_id = ? AND number = ?', [(int) $b['id'], $n]) : current_invoice($b);
if (!$inv) fail('There is no invoice for this booking yet.', 404);

invoice_seen($inv);

header('Content-Type: application/pdf');
header('Content-Disposition: ' . (empty($_GET['download']) ? 'inline' : 'attachment') . '; filename="' . $inv['number'] . '.pdf"');
header('Cache-Control: private, no-store');
echo invoice_pdf($inv, $b);
