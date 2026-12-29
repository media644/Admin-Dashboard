<?php
/* A customer's own agreement as a PDF: ?ref=CDI-XXXXXX&t=token (&download=1 to save it).
   Signed by both, or with the customer's signature while the booking isn't confirmed. */
require __DIR__ . '/../app/api.php';

if (rate_limited('agreement', 60, 600)) fail('Too many requests. Wait a minute and try again.', 429);
$b = booking_by_ref((string) ($_GET['ref'] ?? ''), (string) ($_GET['t'] ?? ''));
if (!$b) fail('We couldn\'t find that booking. Check the link in your email.', 404);
$a = agreement_of($b);
$file = $a && in_array($a['status'], ['client_signed', 'signed'], true) ? (agreement_files((int) $a['id'])[0] ?? null) : null;
if (!$file) fail('There is no signed agreement for this booking yet.', 404);

header('Content-Type: ' . $file[1]);
header('Content-Length: ' . strlen($file[2]));
header('Content-Disposition: ' . (empty($_GET['download']) ? 'inline' : 'attachment') . '; filename="' . $file[0] . '"');
header('Cache-Control: private, no-store');
echo $file[2];
