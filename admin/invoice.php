<?php
/* An invoice as a PDF, for the admin: ?id=12 (&download=1 to save it). */
require __DIR__ . '/../app/admin.php';
require_admin();

$inv = invoice_by_id((int) ($_GET['id'] ?? 0));
$b = $inv ? booking_by_id((int) $inv['booking_id']) : null;
if (!$inv || !$b) { http_response_code(404); admin_head('Not found', 'invoices'); echo '<p>That invoice doesn\'t exist. <a class="text-link" href="invoices.php">Back to invoices</a></p>'; admin_foot(); exit; }

header('Content-Type: application/pdf');
header('Content-Disposition: ' . (empty($_GET['download']) ? 'inline' : 'attachment') . '; filename="' . $inv['number'] . '.pdf"');
header('Cache-Control: private, no-store');
echo invoice_pdf($inv, $b);
