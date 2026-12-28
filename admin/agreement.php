<?php
/* A signed agreement as a PDF, for the admin only: ?id=12. */
require __DIR__ . '/../app/admin.php';
require_admin();

$file = agreement_pdf_signed((int) ($_GET['id'] ?? 0));
if (!$file) { http_response_code(404); admin_head('Not found', 'orders'); echo '<p>There is no signed copy yet. <a class="text-link" href="orders.php">Back to orders</a></p>'; admin_foot(); exit; }

header('Content-Type: ' . $file[1]);
header('Content-Length: ' . strlen($file[2]));
header('Content-Disposition: ' . (empty($_GET['view']) ? 'attachment' : 'inline') . '; filename="' . $file[0] . '"');
header('Cache-Control: private, no-store');
echo $file[2];
